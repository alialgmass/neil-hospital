<?php

namespace Modules\Booking\Actions;

use App\Enums\Department;
use App\Services\ActivityLogService;
use BackedEnum;
use Illuminate\Database\QueryException;
use Modules\Accounting\Actions\AutoPostInsuranceClaimAction;
use Modules\Booking\DTOs\BookingData;
use Modules\Booking\Enums\PayStatus;
use Modules\Booking\Models\Booking;
use Modules\Booking\Services\BookingService;
use Modules\Doctor\Actions\SyncDoctorEntitlementAction;
use Modules\Insurance\Models\InsuranceClaim;
use Modules\Insurance\States\DraftState;
use Modules\Surgery\Actions\ScheduleSurgeryAction;
use Modules\Surgery\DTOs\SurgeryData;

class UpdateBookingAction
{
    public function __construct(
        private readonly BookingService $bookingService,
        private readonly ScheduleSurgeryAction $scheduleSurgery,
        private readonly ActivityLogService $activityLog,
        private readonly SyncDoctorEntitlementAction $syncDoctorEntitlement,
        private readonly AutoPostInsuranceClaimAction $autoPostInsuranceClaim,
        private readonly ResyncBookingAccountingAction $resyncBookingAccounting,
    ) {}

    public function execute(string $id, BookingData $data): Booking
    {
        $old = $this->bookingService->findOrFail($id);

        $booking = $this->bookingService->update($id, $data);

        $this->syncInsuranceClaim($booking, $old, $data);

        $this->syncDoctorEntitlement->execute($booking);

        if (in_array($data->dept, [Department::Surgery, Department::Lasik])) {
            $this->scheduleSurgery->execute(new SurgeryData(
                bookingId: $booking->id,
                dept: $data->dept,
                orBedId: $data->bedId,
                surgeonId: $data->doctorId,
                eye: $data->eyeSide,
            ));
        }

        if ($this->changesAccountedAmounts($old, $booking)) {
            $this->resyncBookingAccounting->execute(
                $booking,
                isFirstCollection: $old->pay_status === PayStatus::Unpaid && (float) $booking->paid_amount > 0,
                previous: $old,
            );
        }

        $this->activityLog->log(
            action: 'updated',
            module: 'booking',
            recordId: $booking->id,
            description: "تعديل حجز: {$booking->patient_name} — {$booking->file_no}",
            oldValues: $old->toArray(),
            newValues: $booking->toArray(),
        );

        return $booking;
    }

    /**
     * The edit touched something the revenue, the doctor's dues or the
     * doctor's debt are computed from.
     */
    private function changesAccountedAmounts(Booking $old, Booking $booking): bool
    {
        foreach (['price', 'discount', 'ins_amount', 'paid_amount'] as $amount) {
            if (round((float) $old->{$amount}, 2) !== round((float) $booking->{$amount}, 2)) {
                return true;
            }
        }

        return $old->pay_status !== $booking->pay_status
            || $old->pay_method !== $booking->pay_method
            || $old->dept !== $booking->dept
            || (string) $old->doctor_id !== (string) $booking->doctor_id
            || (string) $old->service_id !== (string) $booking->service_id
            || $this->eyeSideValue($old) !== $this->eyeSideValue($booking)
            || $old->visit_date?->toDateString() !== $booking->visit_date?->toDateString();
    }

    /** The eye side drives the laser/lasik center price, hence the doctor's share. */
    private function eyeSideValue(Booking $booking): ?string
    {
        $eyeSide = $booking->eye_side;

        return $eyeSide instanceof BackedEnum ? (string) $eyeSide->value : ($eyeSide !== null ? (string) $eyeSide : null);
    }

    /**
     * Keep the booking's insurance claim in sync with edits.
     * - No claim yet and a company is now set → create one (mirrors CreateBookingAction).
     * - A claim already exists and is still a draft → refresh it in place so a changed
     *   company or amount doesn't leave a stale claim behind.
     * - A claim exists but has already moved past draft (submitted/approved/paid) → leave
     *   it untouched; it's already part of the insurance workflow and must not be
     *   silently rewritten.
     */
    private function syncInsuranceClaim(Booking $booking, Booking $old, BookingData $data): void
    {
        if (! $data->insCompanyId) {
            return;
        }

        $patientShare = max(0, $data->price - $data->discount - $data->insAmount);

        $claimAttributes = [
            'insurance_company_id' => $data->insCompanyId,
            'service_id' => $data->serviceId,
            'patient_name' => $data->patientName,
            'file_no' => $booking->file_no,
            'service_name' => $data->serviceName ?? '',
            'invoice_amount' => $data->price,
            'discount' => $data->discount,
            'insurance_share' => $data->insAmount,
            'patient_share' => $patientShare,
            'service_date' => $data->visitDate,
        ];

        $claim = InsuranceClaim::where('booking_id', $booking->id)->first();

        if (! $claim) {
            try {
                $claim = InsuranceClaim::create([
                    ...$claimAttributes,
                    'booking_id' => $booking->id,
                    'approved_amount' => 0,
                    'paid_amount' => 0,
                    'status' => DraftState::class,
                    'claim_date' => today()->toDateString(),
                    'created_by' => $old->created_by,
                ]);

                $this->autoPostInsuranceClaim->recognize($claim);
            } catch (QueryException $e) {
                // A concurrent request already created the claim (unique booking_id
                // constraint) — nothing to do, it'll pick up this data on the next edit.
                // Any other DB failure should still surface.
                if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
                    throw $e;
                }
            }

            return;
        }

        if ($claim->status->equals(DraftState::class)) {
            $claim->update($claimAttributes);

            // Re-sync the service-day recognition to the edited amount / company / dept.
            $this->autoPostInsuranceClaim->recognize($claim->refresh());
        }
    }
}
