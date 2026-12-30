<?php

namespace Modules\Booking\Actions;

use Illuminate\Validation\ValidationException;
use Modules\Booking\Models\Booking;
use Modules\Doctor\Enums\DelegationStatus;
use Modules\Doctor\Models\BookingDoctorDelegation;
use Modules\Doctor\Rules\InsuranceDoctorFeeIsSet;
use Modules\Doctor\Services\DoctorClaimsService;
use Modules\Insurance\Services\InsuranceRevenueService;

/**
 * A booking is completed only once its payment was taken on the pay screen:
 * an amount, or 0 to close it out on the doctor. An insurance case that owes
 * a doctor their fee also needs the revenue that fee is paid out of.
 */
class EnsureBookingIsPaidAction
{
    public function __construct(
        private readonly InsuranceRevenueService $insuranceRevenue,
        private readonly DoctorClaimsService $doctorClaims,
    ) {}

    /**
     * @throws ValidationException
     */
    public function execute(Booking $booking): void
    {
        $blocker = $this->blockerFor($booking);

        if ($blocker !== null) {
            throw ValidationException::withMessages(['status' => $blocker]);
        }
    }

    /** Why the booking can't be completed yet, or null when it can. */
    public function blockerFor(Booking $booking): ?string
    {
        if ($booking->isAwaitingPayment()) {
            return 'لا يمكن إكمال الحجز قبل الدفع. سجّل الدفعة أولاً، أو سجّل دفعة صفر لو المبلغ على الطبيب.';
        }

        return $booking->isInsurance() && $this->owesDoctorFeeOnCompletion($booking)
            ? $this->insuranceRevenue->completionBlocker($booking)
            : null;
    }

    private function owesDoctorFeeOnCompletion(Booking $booking): bool
    {
        $owesPrimaryDoctor = filled($booking->doctor_id)
            && filled($booking->service_id)
            && ! $this->doctorClaims->isDuesDeferredUntilClaimSettled($booking)
            && InsuranceDoctorFeeIsSet::hasFee($booking->doctor_id, $booking->service_id);

        return $owesPrimaryDoctor || BookingDoctorDelegation::where('booking_id', $booking->id)
            ->where('status', '!=', DelegationStatus::Void)
            ->where('amount', '>', 0)
            ->exists();
    }
}
