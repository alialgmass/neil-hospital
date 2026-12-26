<?php

namespace Modules\Doctor\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Modules\Accounting\Actions\AutoPostDoctorDuesAction;
use Modules\Accounting\Enums\AccountCode;
use Modules\Accounting\Enums\CostCenter;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\AccountResolver;
use Modules\Accounting\Services\JournalNarration;
use Modules\Accounting\Services\JournalService;
use Modules\Booking\Enums\PayMethod;
use Modules\Booking\Models\Booking;
use Modules\Booking\States\CancelledState;
use Modules\Doctor\Enums\EntitlementStatus;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Models\DoctorEntitlement;
use Modules\Doctor\Services\DoctorClaimsService;

/**
 * Re-aligns the doctor-dues accrual (Dr 51xx / Cr 2010) posted for a booking's
 * payments with the booking's current price/paid amount — used when a booking
 * is edited after payment.
 *
 * The target is the doctor's share of the whole paid amount, computed exactly
 * like PayBookingController does for payments (as a single first payment),
 * in full. When the posted dues differ, they are reversed and the target is
 * reposted. What the case puts on the doctor (SyncDoctorDebtAction) and the
 * supplies sold to them out of their share (4070) are kept in step with it.
 */
class SyncBookingDoctorDuesAction
{
    public const SUPPLIES_KEY_PREFIX = 'supplies_sale';

    public function __construct(
        private readonly DoctorClaimsService $doctorClaimsService,
        private readonly AutoPostDoctorDuesAction $autoPostDoctorDues,
        private readonly JournalService $journalService,
        private readonly SyncDoctorDebtAction $syncDoctorDebt,
        private readonly AccountResolver $accountResolver,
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

    /**
     * Re-align every case of a service after its fees changed: paid cash
     * cases re-post their dues, and pending insurance/contract entitlements
     * are re-priced. Settled cases are never touched.
     */
    public function resyncForService(string $serviceId): void
    {
        $syncEntitlement = app(SyncDoctorEntitlementAction::class);

        Booking::where('service_id', $serviceId)
            ->whereNotNull('doctor_id')
            ->where('status', '!=', CancelledState::$name)
            ->whereDoesntHave('doctorEntitlement', fn (Builder $query) => $query->where('status', EntitlementStatus::Settled))
            ->chunkById(200, fn ($bookings) => $bookings->each(function (Booking $booking) use ($syncEntitlement): void {
                if ($booking->pay_method?->isThirdParty()) {
                    $syncEntitlement->execute($booking);

                    return;
                }

                if ((float) $booking->paid_amount > 0 || $this->doctorClaimsService->isWrittenOff($booking)) {
                    $this->execute($booking);
                }
            }));
    }

    /**
     * Re-price a doctor's pending insurance/contract entitlements after their
     * fees changed. Settled ones stay as paid.
     */
    public function resyncPendingEntitlementsForDoctor(string $doctorId): void
    {
        $syncEntitlement = app(SyncDoctorEntitlementAction::class);

        Booking::where('doctor_id', $doctorId)
            ->whereIn('pay_method', [PayMethod::Insurance->value, PayMethod::Contract->value])
            ->where('status', '!=', CancelledState::$name)
            ->whereDoesntHave('doctorEntitlement', fn (Builder $query) => $query->where('status', EntitlementStatus::Settled))
            ->chunkById(200, fn ($bookings) => $bookings->each(fn (Booking $booking) => $syncEntitlement->execute($booking)));
    }

    public function execute(Booking $booking): void
    {
        $this->syncDoctorDebt->execute($booking);

        if (DoctorEntitlement::where('booking_id', $booking->id)
            ->where('status', EntitlementStatus::Settled)
            ->exists()) {
            return;
        }

        if (! $booking->canAccrueDoctorDues() || $booking->defersDoctorDuesUntilCompletion()) {
            return;
        }

        $duesEntries = $this->duesEntries($booking);
        $liveEntries = $this->liveDuesEntries($booking);

        $doctor = $booking->doctor_id ? Doctor::find($booking->doctor_id) : null;
        $this->syncSuppliesSale($booking, $doctor);

        $target = $this->targetDues($booking, $doctor);
        $posted = round((float) $liveEntries->sum('amount'), 2);

        if ($target === $posted && ! $this->isPostedToAnotherDoctor($liveEntries, $doctor)) {
            return;
        }

        // On the visit date, like the dues PayBookingController posts, so a
        // period's doctor statement shows the case's corrected dues.
        $date = $booking->visit_date?->toDateString() ?? today()->toDateString();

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
     * The supplies of a surgery are sold to its doctor: they come off the
     * doctor's share, so the share accrued is already net of them. Recording
     * the sale (Dr doctor fees / Cr 4070) shows the full fee as an expense
     * and the supplies as revenue — neither the doctor's payable nor the net
     * profit changes.
     */
    private function syncSuppliesSale(Booking $booking, ?Doctor $doctor): void
    {
        $target = $doctor !== null ? $this->doctorClaimsService->suppliesWithheld($booking) : 0.0;
        $entries = $this->suppliesSaleEntries($booking);
        $live = (clone $entries)->whereNull('reversed_at')->get();

        if (round((float) $live->sum('amount'), 2) === $target) {
            return;
        }

        foreach ($live as $entry) {
            $this->journalService->reverse(
                entry: $entry,
                reversalSource: JournalSource::DOCTOR_SHIFT,
                reference: $booking->file_no,
                description: "عكس بيع مستلزمات لطبيب العملية — ملف: {$booking->file_no}",
                date: $entry->date->toDateString(),
            );
        }

        if ($target <= 0) {
            return;
        }

        $this->journalService->record([
            'date' => $booking->visit_date?->toDateString() ?? today()->toDateString(),
            'description' => JournalNarration::make('بيع مستلزمات لطبيب العملية (مخصومة من نصيبه)', [
                'الطبيب' => $doctor->name,
                'ملف' => $booking->file_no,
                'المريض' => $booking->patient_name,
                'المبلغ' => JournalNarration::money($target),
            ]),
            'debit_account_id' => $this->accountResolver->id(AccountCode::doctorExpenseCode($booking->dept)),
            'credit_account_id' => $this->accountResolver->id(AccountCode::SUPPLIES_SALE_REVENUE),
            'amount' => $target,
            'source' => JournalSource::DOCTOR_SHIFT,
            'reference' => $booking->file_no,
            'idempotency_key' => self::SUPPLIES_KEY_PREFIX.":{$booking->file_no}:".(clone $entries)->count().":{$target}",
            'cost_center' => CostCenter::forDepartment($booking->dept),
        ]);
    }

    /** @return Builder<JournalEntry> */
    private function suppliesSaleEntries(Booking $booking): Builder
    {
        return JournalEntry::where('reference', $booking->file_no)
            ->where('idempotency_key', 'like', self::SUPPLIES_KEY_PREFIX.":{$booking->file_no}:%");
    }

    /**
     * What execute() would align a cash booking's dues to, without writing:
     * null when the booking's dues are not accrued through this action.
     *
     * @return array{posted: float, target: float, misposted: bool, supplies_posted: float, supplies_target: float}|null
     */
    public function preview(Booking $booking): ?array
    {
        $isSettled = DoctorEntitlement::where('booking_id', $booking->id)
            ->where('status', EntitlementStatus::Settled)
            ->exists();

        if ($isSettled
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
            'supplies_posted' => round((float) $this->suppliesSaleEntries($booking)->whereNull('reversed_at')->sum('amount'), 2),
            'supplies_target' => $doctor !== null ? $this->doctorClaimsService->suppliesWithheld($booking) : 0.0,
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
