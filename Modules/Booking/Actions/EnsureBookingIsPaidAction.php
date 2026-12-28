<?php

namespace Modules\Booking\Actions;

use Illuminate\Validation\ValidationException;
use Modules\Booking\Models\Booking;

/**
 * A booking is completed only once its payment was taken on the pay screen:
 * an amount, or 0 to close it out on the doctor.
 */
class EnsureBookingIsPaidAction
{
    /**
     * @throws ValidationException
     */
    public function execute(Booking $booking): void
    {
        if ($booking->isAwaitingPayment()) {
            throw ValidationException::withMessages([
                'status' => 'لا يمكن إكمال الحجز قبل الدفع. سجّل الدفعة أولاً، أو سجّل دفعة صفر لو المبلغ على الطبيب.',
            ]);
        }
    }
}
