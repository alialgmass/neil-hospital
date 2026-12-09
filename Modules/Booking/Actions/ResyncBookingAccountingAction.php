<?php

namespace Modules\Booking\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Accounting\Actions\AutoPostBookingPaymentAction;
use Modules\Accounting\Actions\AutoPostDevelopmentFeeAction;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\JournalEntry;
use Modules\Booking\Models\Booking;
use Modules\Booking\States\CancelledState;
use Modules\Doctor\Actions\SyncBookingDoctorDuesAction;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Services\DoctorClaimsService;

/**
 * Re-aligns everything a booking's amounts drive with its current figures —
 * the collected revenue and till and the doctor's dues — after the booking was edited (or by the
 * `bookings:resync-accounting` repair). Every step is idempotent: run twice,
 * the second run posts nothing.
 *
 * Bookings whose payment was never posted (historical imports) keep their
 * history: nothing is back-posted for them unless this very edit is the one
 * that first records money collected.
 *
 * The doctor's debt needs nothing here: it is computed from the booking in
 * its period's claims (DoctorClaimsService::isWrittenOff()).
 */
class ResyncBookingAccountingAction
{
    public function __construct(
        private readonly AutoPostBookingPaymentAction $autoPostBookingPayment,
        private readonly AutoPostDevelopmentFeeAction $autoPostDevelopmentFee,
        private readonly SyncBookingDoctorDuesAction $syncBookingDoctorDues,
    ) {}

    /**
     * @param  bool  $isFirstCollection  The edit turned an unpaid booking into a collected one.
     */
    public function execute(Booking $booking, bool $isFirstCollection = false): void
    {
        if ($booking->status instanceof CancelledState) {
            return;
        }

        DB::transaction(function () use ($booking, $isFirstCollection): void {
            $this->syncRevenue($booking, $isFirstCollection);

            if ($this->hasPostedRevenue($booking) || $this->hasPostedDoctorDues($booking)) {
                $this->syncBookingDoctorDues->execute($booking->fresh());
            }
        });
    }

    private function syncRevenue(Booking $booking, bool $isFirstCollection): void
    {
        if ($this->hasPostedRevenue($booking)) {
            $this->autoPostBookingPayment->syncToPaidAmount($booking);

            return;
        }

        if ($isFirstCollection && (float) $booking->paid_amount > 0) {
            $this->autoPostBookingPayment->execute($booking);
            $this->autoPostDevelopmentFee->execute($booking);
        }
    }

    private function hasPostedRevenue(Booking $booking): bool
    {
        return AutoPostDevelopmentFeeAction::excludeFromRevenue(JournalEntry::whereIn('source', [
            JournalSource::BOOKING->value,
            JournalSource::AUTO_BOOKING->value,
        ]))->where('reference', $booking->file_no)->exists();
    }

    private function hasPostedDoctorDues(Booking $booking): bool
    {
        return JournalEntry::where('reference', $booking->file_no)
            ->where('source', JournalSource::DOCTOR_SHIFT->value)
            ->where('idempotency_key', 'like', "doctor_dues:{$booking->file_no}:%")
            ->exists();
    }
}
