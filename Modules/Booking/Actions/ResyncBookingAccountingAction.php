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
use Modules\Doctor\Actions\SyncDoctorDebtAction;
use Modules\Doctor\Models\Doctor;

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
 * The doctor's debt on an uncollected case follows with their dues
 * (SyncDoctorDebtAction).
 */
class ResyncBookingAccountingAction
{
    public function __construct(
        private readonly AutoPostBookingPaymentAction $autoPostBookingPayment,
        private readonly AutoPostDevelopmentFeeAction $autoPostDevelopmentFee,
        private readonly SyncBookingDoctorDuesAction $syncBookingDoctorDues,
        private readonly SyncDoctorDebtAction $syncDoctorDebt,
    ) {}

    /**
     * @param  bool  $isFirstCollection  The edit turned an unpaid booking into a collected one.
     * @param  Booking|null  $previous  The booking as it was before the edit.
     */
    public function execute(Booking $booking, bool $isFirstCollection = false, ?Booking $previous = null): void
    {
        if ($booking->status instanceof CancelledState) {
            return;
        }

        DB::transaction(function () use ($booking, $isFirstCollection, $previous): void {
            $this->syncRevenue($booking, $isFirstCollection, $previous);

            if ($this->hasPostedRevenue($booking) || $this->hasPostedDoctorDues($booking)) {
                $this->syncBookingDoctorDues->execute($booking->fresh());

                return;
            }

            $this->syncDoctorDebt->execute($booking->fresh());
        });
    }

    private function syncRevenue(Booking $booking, bool $isFirstCollection, ?Booking $previous): void
    {
        if ($this->hasPostedRevenue($booking)) {
            $this->autoPostBookingPayment->syncToPaidAmount($booking, $previous);

            if ($previous !== null) {
                $this->syncDevelopmentFee($booking, $previous);
            }

            return;
        }

        if ($isFirstCollection && (float) $booking->paid_amount > 0) {
            $this->autoPostBookingPayment->execute($booking);
            $this->autoPostDevelopmentFee->execute($booking);
        }
    }

    /**
     * The fund's fee belongs to the cash service collected on the visit date:
     * it follows an edit of any of them. A top-up paid by another method
     * leaves the fee taken from the first payment where it is.
     */
    private function syncDevelopmentFee(Booking $booking, Booking $previous): void
    {
        $isDateChanged = $previous->visit_date?->toDateString() !== $booking->visit_date?->toDateString();
        $isServiceChanged = (string) $previous->service_id !== (string) $booking->service_id || $previous->dept !== $booking->dept;
        $isMethodCorrected = $previous->pay_method !== $booking->pay_method
            && (float) $booking->paid_amount <= (float) $previous->paid_amount;

        if (! $isDateChanged && ! $isServiceChanged && ! $isMethodCorrected) {
            return;
        }

        $this->autoPostDevelopmentFee->resync($booking, $isDateChanged);

        if ((float) $booking->paid_amount > 0 && ($isServiceChanged || $isMethodCorrected)) {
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
