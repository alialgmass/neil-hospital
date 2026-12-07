<?php

namespace Modules\Doctor\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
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
 * in full: debt settled out of it lives in the ledger on its own
 * (SyncBookingDoctorDebtAction), so it is never netted off the dues.
 * When the posted dues differ, they are reversed and the target is reposted.
 */
class SyncBookingDoctorDuesAction
{
    public function __construct(
        private readonly DoctorClaimsService $doctorClaimsService,
        private readonly AutoPostDoctorDuesAction $autoPostDoctorDues,
        private readonly JournalService $journalService,
        private readonly SyncBookingDoctorDebtAction $syncBookingDoctorDebt,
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

        $duesEntries = $this->duesEntries($booking);
        $liveEntries = $this->liveDuesEntries($booking);

        $doctor = $booking->doctor_id ? Doctor::find($booking->doctor_id) : null;
        $target = $this->targetDues($booking, $doctor);
        $posted = round((float) $liveEntries->sum('amount'), 2);

        if ($target === $posted && ! $this->isPostedToAnotherDoctor($liveEntries, $doctor)) {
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
        $this->syncBookingDoctorDebt->execute($booking);
    }

    /**
     * What execute() would align a cash booking's dues to, without writing:
     * null when the booking's dues are not accrued through this action.
     *
     * @return array{posted: float, target: float, misposted: bool}|null
     */
    public function preview(Booking $booking): ?array
    {
        $isSettled = DoctorEntitlement::where('booking_id', $booking->id)
            ->where('status', EntitlementStatus::Settled)
            ->exists();

        if ($isSettled
            || $this->isUncollectedCase($booking)
            || ! $booking->canAccrueDoctorDues()
            || $booking->defersDoctorDuesUntilCompletion()) {
            return null;
        }

        $doctor = $booking->doctor_id ? Doctor::find($booking->doctor_id) : null;

        $liveEntries = $this->liveDuesEntries($booking);

        return [
            'posted' => round((float) $liveEntries->sum('amount'), 2),
            'target' => $this->targetDues($booking, $doctor),
            'misposted' => $this->isPostedToAnotherDoctor($liveEntries, $doctor),
        ];
    }

    /**
     * The booking's doctor was changed after its dues were accrued: they sit
     * in the former doctor's payable account.
     *
     * @param  Collection<int, JournalEntry>  $liveEntries
     */
    private function isPostedToAnotherDoctor(Collection $liveEntries, ?Doctor $doctor): bool
    {
        if ($doctor === null || $liveEntries->isEmpty()) {
            return false;
        }

        // Read, never resolved: resolving creates a missing account, and the
        // preview must not write. A doctor with no account yet holds none of them.
        $payableId = $doctor->payable_account_id;

        return $liveEntries->contains(fn (JournalEntry $entry): bool => (string) $entry->credit_account_id !== (string) $payableId);
    }

    /** @return Builder<JournalEntry> */
    private function duesEntries(Booking $booking): Builder
    {
        return JournalEntry::where('reference', $booking->file_no)
            ->where('source', JournalSource::DOCTOR_SHIFT->value)
            ->where('idempotency_key', 'like', "doctor_dues:{$booking->file_no}:%");
    }

    /** @return Collection<int, JournalEntry> */
    private function liveDuesEntries(Booking $booking): Collection
    {
        return $this->duesEntries($booking)
            ->whereNull('reversed_at')
            ->whereNull('reversal_of_id')
            ->get();
    }

    private function targetDues(Booking $booking, ?Doctor $doctor): float
    {
        $paid = (float) $booking->paid_amount;

        if ($doctor === null || $paid <= 0) {
            return 0.0;
        }

        return max(0.0, round($this->doctorClaimsService->computeShareForPayment($doctor, $booking, $paid, true), 2));
    }
}
