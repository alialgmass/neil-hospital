<?php

namespace Modules\Booking\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Accounting\Actions\AutoPostBookingPaymentAction;
use Modules\Accounting\Actions\AutoPostDevelopmentFeeAction;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\JournalEntry;
use Modules\Booking\Enums\PayMethod;
use Modules\Booking\Enums\PayStatus;
use Modules\Booking\Models\Booking;
use Modules\Booking\States\CancelledState;
use Modules\Doctor\Actions\SyncBookingDoctorDebtAction;
use Modules\Doctor\Actions\SyncBookingDoctorDuesAction;
use Modules\Doctor\Enums\DebtEntryType;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Models\DoctorDebtSettlement;
use Modules\Doctor\Services\DoctorClaimsService;

/**
 * Re-aligns everything a booking's amounts drive with its current figures —
 * the collected revenue and till, the doctor's debt for an uncollected case
 * and the doctor's dues — after the booking was edited (or by the
 * `bookings:resync-accounting` repair). Every step is idempotent: run twice,
 * the second run posts nothing.
 *
 * Bookings whose payment was never posted (historical imports) keep their
 * history: nothing is back-posted for them unless this very edit is the one
 * that first records money collected.
 */
class ResyncBookingAccountingAction
{
    public function __construct(
        private readonly AutoPostBookingPaymentAction $autoPostBookingPayment,
        private readonly AutoPostDevelopmentFeeAction $autoPostDevelopmentFee,
        private readonly SyncBookingDoctorDuesAction $syncBookingDoctorDues,
        private readonly SyncBookingDoctorDebtAction $syncBookingDoctorDebt,
        private readonly DoctorClaimsService $doctorClaimsService,
    ) {}

    /**
     * @param  bool  $isFirstCollection  The edit turned an unpaid booking into a collected one.
     */
    public function execute(Booking $booking, bool $isFirstCollection = false): void
    {
        if ($booking->status instanceof CancelledState) {
            DB::transaction(fn () => $this->syncBookingDoctorDebt->releaseAll($booking));

            return;
        }

        DB::transaction(function () use ($booking, $isFirstCollection): void {
            $this->syncRevenue($booking, $isFirstCollection);
            $this->syncDoctorDebt($booking);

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

    /**
     * The debt a doctor carries for an uncollected cash case follows the
     * case's current figures: restated when the price changes, released once
     * the booking is collected in full or stops being the doctor's loss
     * (insurance, another doctor, nothing left owed).
     */
    private function syncDoctorDebt(Booking $booking): void
    {
        $debtorIds = DoctorDebtSettlement::where('booking_id', $booking->id)
            ->where('type', DebtEntryType::Incurred->value)
            ->pluck('doctor_id')
            ->map(fn (mixed $doctorId): string => (string) $doctorId)
            ->unique();

        foreach ($debtorIds as $doctorId) {
            if ($doctorId !== (string) $booking->doctor_id) {
                $this->releaseDebt($booking, $doctorId);
            }
        }

        if (! $booking->doctor_id) {
            return;
        }

        // Only cases already carrying debt (moving to the new doctor when the
        // doctor changed), or closed out uncollected (written off), are
        // restated — an old unpaid booking that never booked debt is not
        // handed one by an edit.
        $carriesDebt = $debtorIds->isNotEmpty();
        $isWrittenOff = $booking->pay_status === PayStatus::Paid
            && (float) $booking->paid_amount <= 0
            && $booking->pay_method === PayMethod::Cash;

        if (! $carriesDebt && ! $isWrittenOff) {
            return;
        }

        $isCollectedInFull = $booking->pay_status === PayStatus::Paid && (float) $booking->paid_amount > 0;

        if ($isCollectedInFull || $this->doctorClaimsService->debtForZeroPayment($booking) <= 0) {
            if ($debtorIds->contains((string) $booking->doctor_id)) {
                $this->releaseDebt($booking, (string) $booking->doctor_id);
            }

            return;
        }

        $this->syncBookingDoctorDebt->execute($booking);
    }

    private function releaseDebt(Booking $booking, string $doctorId): void
    {
        $doctor = Doctor::find($doctorId);

        if ($doctor) {
            $this->syncBookingDoctorDebt->release($booking, $doctor);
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
