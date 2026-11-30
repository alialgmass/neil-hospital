<?php

namespace Modules\Doctor\Actions;

use Modules\Accounting\Actions\AutoPostDoctorDuesAction;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\JournalService;
use Modules\Booking\Enums\PayMethod;
use Modules\Booking\Enums\PayStatus;
use Modules\Booking\Models\Booking;
use Modules\Booking\States\CancelledState;
use Modules\Doctor\Enums\DebtEntryType;
use Modules\Doctor\Enums\EntitlementStatus;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Models\DoctorDebtSettlement;
use Modules\Doctor\Models\DoctorEntitlement;
use Modules\Doctor\Services\DoctorClaimsService;

/**
 * Re-aligns the doctor-dues accrual (Dr 51xx / Cr 2010) posted for a booking's
 * payments with the booking's current price/paid amount — used when a booking
 * is edited after payment.
 *
 * The target is the doctor's share of the whole paid amount, computed exactly
 * like PayBookingController does for payments (as a single first payment),
 * minus any old doctor debt already settled out of this booking's share.
 * When the posted dues differ, they are reversed and the target is reposted.
 */
class SyncBookingDoctorDuesAction
{
    public function __construct(
        private readonly DoctorClaimsService $doctorClaimsService,
        private readonly AutoPostDoctorDuesAction $autoPostDoctorDues,
        private readonly JournalService $journalService,
    ) {}

    /**
     * Re-align every paid cash booking of a doctor with their current fee
     * setup. The claims screen always computes shares from the live fees, so
     * after a fee change the ledger must follow — otherwise the doctor is paid
     * dues that were never accrued and their payable account turns debit.
     * Insurance / contract bookings are settled through persisted entitlements.
     */
    public function resyncForDoctor(string $doctorId): void
    {
        Booking::where('doctor_id', $doctorId)
            ->where('paid_amount', '>', 0)
            ->whereNotIn('pay_method', [PayMethod::Insurance->value, PayMethod::Contract->value])
            ->where('status', '!=', CancelledState::$name)
            ->chunkById(200, fn ($bookings) => $bookings->each(fn (Booking $booking) => $this->execute($booking)));
    }

    public function execute(Booking $booking): void
    {
        if (DoctorEntitlement::where('booking_id', $booking->id)
            ->where('status', EntitlementStatus::Settled)
            ->exists()) {
            return;
        }

        if ($this->isUncollectedCase($booking)) {
            $this->syncUncollectedDebt($booking);

            return;
        }

        if (! $booking->canAccrueDoctorDues() || $booking->defersDoctorDuesUntilCompletion()) {
            return;
        }

        $duesEntries = JournalEntry::where('reference', $booking->file_no)
            ->where('source', JournalSource::DOCTOR_SHIFT->value)
            ->where('idempotency_key', 'like', "doctor_dues:{$booking->file_no}:%");

        $liveEntries = (clone $duesEntries)
            ->whereNull('reversed_at')
            ->whereNull('reversal_of_id')
            ->get();

        $doctor = $booking->doctor_id ? Doctor::find($booking->doctor_id) : null;
        $target = $this->targetDues($booking, $doctor);
        $posted = round((float) $liveEntries->sum('amount'), 2);

        if ($target === $posted) {
            return;
        }

        $date = today()->toDateString();

        foreach ($liveEntries as $entry) {
            $this->journalService->reverse(
                entry: $entry,
                reversalSource: JournalSource::DOCTOR_SHIFT,
                reference: $booking->file_no,
                description: "عكس نصيب الطبيب — تعديل سعر حجز: {$booking->file_no}",
                date: $date,
            );
        }

        if ($doctor === null || $target <= 0) {
            return;
        }

        $this->autoPostDoctorDues->execute(
            dept: $booking->dept,
            amount: $target,
            doctorId: $doctor->id,
            doctorName: $doctor->name,
            reference: $booking->file_no,
            date: $date,
            idempotencyKey: "doctor_dues:{$booking->file_no}:adjust:".(clone $duesEntries)->count().":{$target}",
        );
    }

    /**
     * A cash case where nothing was collected and the doctor carries the
     * hospital's cut as debt instead of earning dues: either closed out by a
     * zero-payment write-off, or still open with debt already incurred at
     * creation (see CreateBookingAction::recordDoctorDebtIfUnpaid()).
     */
    private function isUncollectedCase(Booking $booking): bool
    {
        if ((float) $booking->paid_amount > 0
            || $booking->doctor_id === null
            || $this->doctorClaimsService->isInsuranceCase($booking)) {
            return false;
        }

        return $booking->pay_status === PayStatus::Paid
            || DoctorDebtSettlement::where('booking_id', $booking->id)
                ->where('type', DebtEntryType::Incurred->value)
                ->exists();
    }

    /**
     * The debt depends on figures that can arrive after the write-off — a
     * surgery's supplies are recorded once it is performed — so it is
     * recomputed here rather than frozen at the moment of the write-off.
     */
    private function syncUncollectedDebt(Booking $booking): void
    {
        Doctor::find($booking->doctor_id)
            ?->syncDebtForBooking($booking->id, $this->doctorClaimsService->debtForZeroPayment($booking));
    }

    private function targetDues(Booking $booking, ?Doctor $doctor): float
    {
        $paid = (float) $booking->paid_amount;

        if ($doctor === null || $paid <= 0) {
            return 0.0;
        }

        $share = $this->doctorClaimsService->computeShareForPayment($doctor, $booking, $paid, true);

        $settledDebt = (float) DoctorDebtSettlement::where('booking_id', $booking->id)
            ->where('doctor_id', $doctor->id)
            ->where('type', DebtEntryType::Settled->value)
            ->sum('amount');

        return max(0.0, round($share - $settledDebt, 2));
    }
}
