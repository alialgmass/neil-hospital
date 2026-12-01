<?php

namespace Modules\Booking\Actions;

use App\Enums\Department;
use App\Services\ActivityLogService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Actions\AutoPostBookingPaymentAction;
use Modules\Accounting\Actions\AutoPostInsuranceClaimAction;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\JournalEntry;
use Modules\Booking\DTOs\BookingData;
use Modules\Booking\Enums\PayStatus;
use Modules\Booking\Models\Booking;
use Modules\Booking\Services\BookingService;
use Modules\Doctor\Actions\SyncBookingDoctorDebtAction;
use Modules\Doctor\Actions\SyncBookingDoctorDuesAction;
use Modules\Doctor\Actions\SyncDoctorEntitlementAction;
use Modules\Doctor\Enums\DebtEntryType;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Models\DoctorDebtSettlement;
use Modules\Doctor\Services\DoctorClaimsService;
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
        private readonly AutoPostBookingPaymentAction $autoPost,
        private readonly SyncDoctorEntitlementAction $syncDoctorEntitlement,
        private readonly SyncBookingDoctorDuesAction $syncBookingDoctorDues,
        private readonly AutoPostInsuranceClaimAction $autoPostInsuranceClaim,
        private readonly DoctorClaimsService $doctorClaimsService,
        private readonly SyncBookingDoctorDebtAction $syncBookingDoctorDebt,
    ) {}

    public function execute(string $id, BookingData $data): Booking
    {
        $old = $this->bookingService->findOrFail($id);

        $booking = $this->bookingService->update($id, $data);

        $this->releaseDoctorDebtNoLongerOwed($booking);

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

        if ($this->isPostPaymentAmountEdit($old, $booking)) {
            $this->syncPaymentAccounting($booking);
        } elseif ($old->pay_status !== PayStatus::Paid && $booking->pay_status === PayStatus::Paid) {
            // Auto-post accounting entries when payment is first confirmed
            $this->autoPost->execute($booking);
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
     * A booking created as unpaid cash books its uncollected amount as doctor
     * debt. If the edit turns it into an insurance/contract case, or the
     * insurer's share now covers what was outstanding, that amount is the
     * insurer's receivable (settled through the claim), not the doctor's
     * liability — so the debt booked against this booking is released.
     */
    private function releaseDoctorDebtNoLongerOwed(Booking $booking): void
    {
        $stillOwed = $this->doctorClaimsService->debtForZeroPayment($booking) > 0;

        if ($stillOwed) {
            return;
        }

        DoctorDebtSettlement::where('booking_id', $booking->id)
            ->where('type', DebtEntryType::Incurred->value)
            ->pluck('doctor_id')
            ->unique()
            ->each(function (string|int $doctorId) use ($booking): void {
                $doctor = Doctor::find($doctorId);

                if ($doctor) {
                    $this->syncBookingDoctorDebt->release($booking, $doctor);
                }
            });
    }

    /**
     * The booking had already been paid (partially or fully) and this edit
     * changed its price or collected amount.
     */
    private function isPostPaymentAmountEdit(Booking $old, Booking $booking): bool
    {
        if ($old->pay_status === PayStatus::Unpaid) {
            return false;
        }

        return round((float) $old->price, 2) !== round((float) $booking->price, 2)
            || round((float) $old->paid_amount, 2) !== round((float) $booking->paid_amount, 2);
    }

    /**
     * Re-align revenue/treasury and the doctor's dues with the edited amounts.
     * Skipped for bookings whose payment was never posted (historical data).
     */
    private function syncPaymentAccounting(Booking $booking): void
    {
        $hasPostedRevenue = JournalEntry::whereIn('source', [
            JournalSource::BOOKING->value,
            JournalSource::AUTO_BOOKING->value,
        ])->where('reference', $booking->file_no)->exists();

        if (! $hasPostedRevenue) {
            return;
        }

        DB::transaction(function () use ($booking) {
            $this->autoPost->syncToPaidAmount($booking);
            $this->syncBookingDoctorDues->execute($booking);
        });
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
