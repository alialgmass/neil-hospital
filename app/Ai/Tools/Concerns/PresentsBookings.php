<?php

namespace App\Ai\Tools\Concerns;

use Modules\Booking\Models\Booking;

/**
 * One compact, label-first shape for bookings across the assistant tools.
 * Money fields are included only for users allowed to see booking prices.
 */
trait PresentsBookings
{
    protected function canSeePrices(): bool
    {
        return auth()->user()?->can('booking.view_prices') === true;
    }

    /**
     * @return array<string, mixed>
     */
    protected function bookingRow(Booking $booking, bool $withAmounts): array
    {
        $row = [
            'id' => $booking->id,
            'file_no' => $booking->file_no,
            'patient_name' => $booking->patient_name,
            'visit_date' => $booking->visit_date?->toDateString(),
            'visit_time' => $booking->visit_time,
            'department' => $booking->dept?->label(),
            'service' => $booking->service_name,
            'doctor' => $booking->relationLoaded('doctor') ? $booking->doctor?->name : null,
            'status' => $booking->status?->label(),
            'pay_status' => $booking->pay_status?->label(),
            'pay_method' => $booking->pay_method?->label(),
        ];

        if ($withAmounts) {
            $row += $this->bookingAmounts($booking);
        }

        return $row;
    }

    /**
     * @return array{price: float, discount: float, ins_amount: float, paid_amount: float, remaining: float}
     */
    protected function bookingAmounts(Booking $booking): array
    {
        $price = (float) $booking->price;
        $discount = (float) $booking->discount;
        $insAmount = (float) $booking->ins_amount;
        $paid = (float) $booking->paid_amount;

        return [
            'price' => $price,
            'discount' => $discount,
            'ins_amount' => $insAmount,
            'paid_amount' => $paid,
            'remaining' => round(max(0.0, $price - $discount - $insAmount - $paid), 2),
        ];
    }
}
