<?php

namespace Modules\Doctor\Actions;

use Modules\Accounting\Actions\AutoPostDoctorDuesAction;
use Modules\Accounting\Actions\AutoPostInsuranceDoctorCashPaymentAction;
use Modules\Accounting\Models\JournalEntry;
use Modules\Booking\Models\Booking;
use Modules\Doctor\Enums\DelegationStatus;
use Modules\Doctor\Enums\EntitlementSource;
use Modules\Doctor\Models\BookingDoctorDelegation;
use Modules\Doctor\Models\Doctor;
use Modules\Insurance\Services\InsuranceRevenueService;

/**
 * Insurance/contract counterpart of PostDelegatedDoctorDuesForPaymentAction:
 * cash bookings pay a delegated/anesthesia doctor at the first cash
 * payment, but insurance/contract bookings never reach that flow — like
 * the primary doctor's entitlement (SyncDoctorEntitlementAction), their fee
 * accrues when the case is completed.
 *
 * A line is accrued exactly once, judged by its live journal entry rather
 * than its status: a payout can settle a line before it was ever accrued.
 */
class SyncDelegatedDoctorEntitlementAccrualAction
{
    public function __construct(
        private readonly AutoPostDoctorDuesAction $autoPostDoctorDues,
        private readonly AutoPostInsuranceDoctorCashPaymentAction $autoPostInsuranceDoctorCash,
        private readonly InsuranceRevenueService $insuranceRevenue,
    ) {}

    public function execute(Booking $booking): void
    {
        $source = EntitlementSource::fromPayMethod($booking->pay_method);

        if ($source === null) {
            // Cash/card — settled at payment time instead, see
            // PostDelegatedDoctorDuesForPaymentAction.
            return;
        }

        if (! $booking->canAccrueDoctorDues()) {
            return;
        }

        $delegations = BookingDoctorDelegation::where('booking_id', $booking->id)
            ->where('status', '!=', DelegationStatus::Void)
            ->get();

        foreach ($delegations as $delegation) {
            $doctor = Doctor::find($delegation->doctor_id);
            $amount = (float) $delegation->amount;

            if (! $doctor || $amount <= 0) {
                continue;
            }

            if ($delegation->liveAccruals()->exists()) {
                $delegation->update(['status' => DelegationStatus::Settled]);

                continue;
            }

            // Prefixed "doctor_delegation_entitlement" (not "doctor_entitlement")
            // so SyncDoctorEntitlementAction::reverseAccrual()'s LIKE match on
            // the primary doctor's own keys never sweeps these up too.
            $key = "doctor_delegation_entitlement:{$source->value}:{$delegation->id}";
            $earlierPostings = JournalEntry::where('idempotency_key', 'like', "{$key}%")->count();
            $key .= $earlierPostings > 0 ? ":r{$earlierPostings}" : '';

            if ($source === EntitlementSource::Insurance && ! $this->insuranceRevenue->isFundedByPatient($booking)) {
                $this->autoPostInsuranceDoctorCash->execute(
                    amount: $amount,
                    doctorId: $doctor->id,
                    doctorName: $doctor->name,
                    reference: $booking->file_no,
                    date: $booking->visit_date?->toDateString(),
                    idempotencyKey: $key,
                );
            } else {
                $this->autoPostDoctorDues->execute(
                    dept: $booking->dept,
                    amount: $amount,
                    doctorId: $doctor->id,
                    doctorName: $doctor->name,
                    reference: $booking->file_no,
                    date: $booking->visit_date?->toDateString(),
                    idempotencyKey: $key,
                );
            }

            $delegation->update(['status' => DelegationStatus::Settled]);
        }
    }
}
