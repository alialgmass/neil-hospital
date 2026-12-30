<?php

namespace Modules\Booking\Actions;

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
use Modules\Insurance\Services\InsuranceCoverageService;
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
        private readonly InsuranceCoverageService $insuranceCoverage,
    ) {}

    public function execute(BookingData $data, int $createdBy): Booking
    {
        $isUncovered = $this->insuranceCoverage->isUncovered($data->insCompanyId, $data->serviceId);

        // The company pays nothing of a service it does not cover: a share
        // left on it would make the pay screen ask the patient for the rest only.
        if ($isUncovered) {
            $data = $data->withoutInsurerShare();
        }

        $booking = $this->bookingService->create($data, $createdBy);

        if ($data->insCompanyId) {
            $patientShare = max(0, $data->price - $data->discount - $data->insAmount);

            if ($isUncovered) {
                $this->insuranceCoverage->syncCashDue($booking);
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

        if ($data->dept->isOperation()) {
            $this->surgeryService->schedule(SurgeryData::fromBooking($booking, $data->bedId));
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
