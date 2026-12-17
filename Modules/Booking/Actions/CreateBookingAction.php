<?php

namespace Modules\Booking\Actions;

use App\Enums\Department;
use App\Services\ActivityLogService;
use Modules\Accounting\Actions\AutoPostBookingPaymentAction;
use Modules\Accounting\Actions\AutoPostDevelopmentFeeAction;
use Modules\Accounting\Actions\AutoPostInsuranceClaimAction;
use Modules\Booking\DTOs\BookingData;
use Modules\Booking\Enums\PayStatus;
use Modules\Booking\Models\Booking;
use Modules\Booking\Services\BookingService;
use Modules\Doctor\Actions\SyncBookingDoctorDuesAction;
use Modules\Doctor\Actions\SyncDoctorEntitlementAction;
use Modules\Insurance\Models\InsuranceClaim;
use Modules\Insurance\Models\PatientCashEntry;
use Modules\Insurance\Models\PriceList;
use Modules\Insurance\States\DraftState;
use Modules\Surgery\DTOs\SurgeryData;
use Modules\Surgery\Services\SurgeryService;

class CreateBookingAction
{
    public function __construct(
        private readonly BookingService $bookingService,
        private readonly SurgeryService $surgeryService,
        private readonly AutoPostBookingPaymentAction $autoPost,
        private readonly AutoPostDevelopmentFeeAction $autoPostDevelopmentFee,
        private readonly ActivityLogService $activityLog,
        private readonly SyncDoctorEntitlementAction $syncDoctorEntitlement,
        private readonly AutoPostInsuranceClaimAction $autoPostInsuranceClaim,
        private readonly SyncBookingDoctorDuesAction $syncBookingDoctorDues,
    ) {}

    public function execute(BookingData $data, int $createdBy): Booking
    {
        $booking = $this->bookingService->create($data, $createdBy);

        if ($data->insCompanyId) {
            $patientShare = max(0, $data->price - $data->discount - $data->insAmount);

            $hasContractPrice = PriceList::query()->where('ins_company_id', $data->insCompanyId)->where('is_active', true)->whereHas('items', fn ($query) => $query->where('service_id', $data->serviceId))->exists();
            $hasAnyContract = PriceList::query()->where('ins_company_id', $data->insCompanyId)->where('is_active', true)->exists();

            if ($hasAnyContract && ! $hasContractPrice) {
                PatientCashEntry::create([
                    'booking_id' => $booking->id, 'insurance_company_id' => $data->insCompanyId,
                    'description' => "خدمة غير مغطاة: {$booking->service_name}", 'department' => $booking->dept->value,
                    'amount' => max(0, $data->price - $data->discount), 'entry_date' => $booking->visit_date,
                    'status' => 'due',
                ]);
            } else {
                $claim = InsuranceClaim::create([
                    'booking_id' => $booking->id,
                    'insurance_company_id' => $data->insCompanyId,
                    'service_id' => $data->serviceId,
                    'patient_name' => $data->patientName,
                    'file_no' => $booking->file_no,
                    'service_name' => $data->serviceName ?? '',
                    'invoice_amount' => $data->price,
                    'discount' => $data->discount,
                    'insurance_share' => $data->insAmount,
                    'patient_share' => $patientShare,
                    'approved_amount' => 0,
                    'paid_amount' => 0,
                    'status' => DraftState::class,
                    'service_date' => $data->visitDate,
                    'claim_date' => today()->toDateString(),
                    'created_by' => $createdBy,
                ]);

                // Guide §2.3 (1أ): insurance revenue + receivable on the service
                // day — before the doctor's same-day cash fee below, which
                // requires it.
                $this->autoPostInsuranceClaim->recognize($claim);
            }
        }

        if (in_array($data->dept, [Department::Surgery, Department::Lasik])) {
            $this->surgeryService->schedule(new SurgeryData(
                bookingId: $booking->id,
                dept: $data->dept,
                orBedId: $data->bedId,
                surgeonId: $data->doctorId,
                eye: $data->eyeSide,
                procedure: $data->serviceName,
            ));
        }

        // Automatic Accounting Entry — for whatever was collected at the
        // desk, in full or as a first instalment.
        $isCollected = (float) $booking->paid_amount > 0;

        if ($isCollected) {
            $this->autoPost->execute($booking);
            $this->autoPostDevelopmentFee->execute($booking);
        }

        // Automatic doctor entitlement for insurance / contract deals
        $this->syncDoctorEntitlement->execute($booking);

        // A booking collected in full at creation never goes through the pay
        // screen, so its doctor's share (e.g. a clinic doctor's 50%) must be
        // accrued here — otherwise the doctor is later paid from the till
        // with no matching accrual and his account turns debit.
        if ($isCollected || $booking->pay_status === PayStatus::Paid) {
            $this->syncBookingDoctorDues->execute($booking->fresh());
        }

        $this->activityLog->log(
            action: 'created',
            module: 'booking',
            recordId: $booking->id,
            description: "حجز جديد: {$booking->patient_name} — {$booking->file_no}",
            newValues: $booking->toArray(),
        );

        return $booking;
    }
}
