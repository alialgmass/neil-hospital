<?php

namespace Modules\Doctor\Actions;

use App\Enums\Department;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Modules\Accounting\Enums\AccountCode;
use Modules\Accounting\Enums\CostCenter;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\AccountResolver;
use Modules\Accounting\Services\BookingRevenueAccount;
use Modules\Accounting\Services\JournalNarration;
use Modules\Accounting\Services\JournalService;
use Modules\Accounting\Services\SubledgerAccountResolver;
use Modules\Booking\Models\Booking;
use Modules\Booking\States\CancelledState;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Models\DoctorPayment;
use Modules\Doctor\Services\DoctorClaimsService;

/**
 * Keeps the ledger entry of a doctor's debt on a case in step with the case:
 * Dr the doctor's payable / Cr what the uncollected case cost (the
 * department's revenue; for surgery the supplies sold (4070) and the
 * delegated fees).
 *
 * The debt itself is never stored — DoctorClaimsService computes it from the
 * booking — and it is booked as soon as it arises, so the doctor's account
 * always shows what the claims screen shows. Every payment or edit reverses
 * the old entry and posts what is left; a settled or cancelled case leaves
 * none. Idempotent: a case already in line posts nothing.
 */
class SyncDoctorDebtAction
{
    public const KEY_PREFIX = 'doctor_debt_deduction';

    public function __construct(
        private readonly DoctorClaimsService $doctorClaimsService,
        private readonly JournalService $journalService,
        private readonly SubledgerAccountResolver $subledgers,
        private readonly AccountResolver $accountResolver,
        private readonly BookingRevenueAccount $bookingRevenueAccount,
    ) {}

    public function execute(Booking $booking): void
    {
        $doctor = $booking->doctor_id ? Doctor::find($booking->doctor_id) : null;
        $this->sync($booking, $doctor, $this->target($booking, $doctor));
    }

    /** The booking is being deleted: its debt goes with it. */
    public function release(Booking $booking): void
    {
        $this->sync($booking, null, 0.0);
    }

    /**
     * Book the debt of the period being paid out that never reached the
     * ledger (cases from before debts were booked as they arise).
     */
    public function executeForPeriod(DoctorPayment $payment): void
    {
        foreach ($this->debtBookings($payment->doctor_id, $payment->period_from?->toDateString(), $payment->period_to?->toDateString()) as $booking) {
            $this->execute($booking);
        }
    }

    /**
     * The period's debt not yet in the journal: what a payout for the period
     * would still post. A zero-amount payout is allowed only when this is
     * above zero.
     */
    public function unpostedDebt(string $doctorId, ?string $from, ?string $to): float
    {
        $doctor = Doctor::find($doctorId);

        return round($this->debtBookings($doctorId, $from, $to)
            ->sum(fn (Booking $booking): float => max(0.0, $this->target($booking, $doctor) - $this->postedAmount($booking))), 2);
    }

    /**
     * What execute() would align the case's debt to, without writing.
     *
     * @return array{posted: float, target: float}
     */
    public function preview(Booking $booking): array
    {
        return [
            'posted' => $this->postedAmount($booking),
            'target' => $this->target($booking, $booking->doctor_id ? Doctor::find($booking->doctor_id) : null),
        ];
    }

    private function target(Booking $booking, ?Doctor $doctor): float
    {
        if ($doctor === null || $booking->status instanceof CancelledState) {
            return 0.0;
        }

        return $this->doctorClaimsService->caseFigures($doctor, $booking)['debt'];
    }

    /** @return Collection<int, Booking> */
    private function debtBookings(string $doctorId, ?string $from, ?string $to): Collection
    {
        $bookingIds = collect($this->doctorClaimsService->calculateClaims($doctorId, $from, $to)['rows'])
            ->filter(fn (array $row): bool => ($row['debt_incurred'] ?? 0) > 0)
            ->pluck('booking_id');

        return Booking::whereIn('id', $bookingIds)->orderBy('visit_date')->get();
    }

    private function postedAmount(Booking $booking): float
    {
        return round((float) $this->liveEntries($booking)->sum('amount'), 2);
    }

    /** @return Builder<JournalEntry> */
    private function entries(Booking $booking): Builder
    {
        return JournalEntry::where('reference', $booking->file_no)
            ->where('source', JournalSource::DOCTOR_PAYMENT->value)
            ->where('idempotency_key', 'like', self::KEY_PREFIX.":{$booking->file_no}:%");
    }

    /** @return Collection<int, JournalEntry> */
    private function liveEntries(Booking $booking): Collection
    {
        return $this->entries($booking)->whereNull('reversed_at')->whereNull('reversal_of_id')->get();
    }

    private function sync(Booking $booking, ?Doctor $doctor, float $target): void
    {
        $live = $this->liveEntries($booking);

        if ($live->isEmpty() && $target <= 0) {
            return;
        }

        $components = $this->components($booking, $target);

        if ($this->isAligned($live, $components, $doctor)) {
            return;
        }

        // On the visit date, like the case's dues, so a period's statement
        // and the ledger agree on where the debt belongs.
        $date = $booking->visit_date?->toDateString() ?? today()->toDateString();

        foreach ($live as $entry) {
            $this->journalService->reverse(
                entry: $entry,
                reversalSource: JournalSource::DOCTOR_PAYMENT,
                reference: $booking->file_no,
                description: "عكس مديونية طبيب — ملف: {$booking->file_no}",
                date: $entry->date->toDateString(),
            );
        }

        if ($doctor === null || $components === []) {
            return;
        }

        $payableId = $this->subledgers->forDoctor($doctor->id);
        $round = $this->entries($booking)->count();

        foreach ($components as $creditAccountId => $amount) {
            $this->journalService->record([
                'date' => $date,
                'description' => JournalNarration::make('مديونية على الطبيب — تكلفة حالة لم تُحصَّل', [
                    'الطبيب' => $doctor->name,
                    'ملف' => $booking->file_no,
                    'المريض' => $booking->patient_name,
                    'الخدمة' => $booking->service_name,
                    'القسم' => $booking->dept,
                    'المحصّل' => JournalNarration::money($booking->paid_amount),
                    'المبلغ' => JournalNarration::money($amount),
                ]),
                'debit_account_id' => $payableId,
                'credit_account_id' => $creditAccountId,
                'amount' => $amount,
                'source' => JournalSource::DOCTOR_PAYMENT,
                'reference' => $booking->file_no,
                'idempotency_key' => self::KEY_PREFIX.":{$booking->file_no}:{$round}:{$creditAccountId}:{$amount}",
                'cost_center' => CostCenter::forDepartment($booking->dept),
            ]);
        }
    }

    /**
     * The live entries are exactly the components, on this doctor's account.
     *
     * @param  Collection<int, JournalEntry>  $live
     * @param  array<string, float>  $components
     */
    private function isAligned(Collection $live, array $components, ?Doctor $doctor): bool
    {
        $posted = $live->groupBy('credit_account_id')
            ->map(fn (Collection $entries): float => round((float) $entries->sum('amount'), 2))
            ->all();

        ksort($posted);
        ksort($components);

        return $posted === $components
            && $live->every(fn (JournalEntry $entry): bool => $entry->debit_account_id === $doctor?->payable_account_id);
    }

    /**
     * What the uncollected case cost, by credit account. Whatever was
     * collected covered the supplies first (SurgerySuppliesStrategy), then
     * the delegated fees.
     *
     * @return array<string, float>
     */
    private function components(Booking $booking, float $amount): array
    {
        if ($amount <= 0) {
            return [];
        }

        if ($booking->dept !== Department::Surgery) {
            return [$this->bookingRevenueAccount->idFor($booking) => $amount];
        }

        $supplies = round(min($amount, $this->doctorClaimsService->uncollectedSupplies($booking)), 2);
        $delegated = round($amount - $supplies, 2);

        return array_filter([
            $this->accountResolver->id(AccountCode::SUPPLIES_SALE_REVENUE) => $supplies,
            $this->accountResolver->id(AccountCode::doctorExpenseCode($booking->dept)) => $delegated,
        ], fn (float $value): bool => $value > 0);
    }
}
