<?php

namespace Modules\Booking\Observers;

use Illuminate\Support\Facades\Log;
use Modules\Accounting\Actions\AutoPostBookingPaymentAction;
use Modules\Booking\Actions\ResyncBookingAccountingAction;
use Modules\Booking\Models\Booking;
use Modules\Booking\States\CancelledState;
use Modules\Doctor\Actions\PostDelegatedDoctorDuesForPaymentAction;
use Modules\Doctor\Actions\SyncDoctorEntitlementAction;
use Modules\Doctor\Models\DoctorEntitlement;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Keeps a booking's ledger in step with the booking whatever screen changed
 * it (operations, the assistant, fee distribution…), not only the screens
 * that re-post it themselves.
 *
 * The re-post runs once, after the request, command or job has finished
 * (deferred, one per booking): by then every screen has done its own
 * posting, and every step of the re-post is idempotent, so a booking that is
 * already in line posts nothing.
 */
class BookingAccountingObserver
{
    /** Booking fields the posted revenue and doctor dues are built from. */
    public const ACCOUNTING_FIELDS = [
        'price', 'discount', 'ins_amount', 'paid_amount', 'pay_method',
        'doctor_id', 'service_id', 'dept', 'status', 'eye_side', 'visit_date',
    ];

    public function updated(Booking $booking): void
    {
        if ($booking->wasChanged(self::ACCOUNTING_FIELDS)) {
            self::scheduleResync($booking->id);
        }
    }

    public static function scheduleResync(string $bookingId): void
    {
        defer(fn () => app(self::class)->resync($bookingId), "booking-accounting:{$bookingId}");
    }

    public function resync(string $bookingId): void
    {
        $booking = Booking::find($bookingId);

        if ($booking === null || $booking->status instanceof CancelledState) {
            return;
        }

        try {
            app(ResyncBookingAccountingAction::class)->execute($booking);

            if ($booking->pay_method?->isThirdParty() || DoctorEntitlement::where('booking_id', $booking->id)->exists()) {
                app(SyncDoctorEntitlementAction::class)->execute($booking->fresh());
            }

            // Money collected but never posted (historical imports) stays
            // out of the ledger, and so do the delegated fees on it.
            if ((float) $booking->paid_amount <= 0 || app(AutoPostBookingPaymentAction::class)->hasLiveRevenue($booking)) {
                app(PostDelegatedDoctorDuesForPaymentAction::class)->execute($booking->fresh());
            }
        } catch (Throwable $e) {
            // Runs after the response: nobody sees the error, so it is logged
            // for accounting:audit-doctors / bookings:resync-accounting to pick up.
            Log::error("Booking accounting re-sync failed for {$booking->file_no}: {$e->getMessage()}", ['booking_id' => $booking->id]);
        }
    }
}
