<?php

namespace Modules\Doctor\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Enums\Subledger;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\SubledgerAccountResolver;
use Modules\Booking\Models\Booking;
use Modules\Doctor\Actions\SyncDoctorDebtAction;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Models\DoctorPayment;

/**
 * Compares, per doctor, what the doctor-claims screen shows (dues computed
 * live from the bookings, minus DoctorPayment rows) with what the doctor's
 * payable sub-ledger account holds in the journal, and names every booking,
 * payout and voucher behind a difference. Read-only.
 *
 * The ledger's lines on the payable account fall into three kinds:
 *  - accrual: the booking's dues (DOCTOR_SHIFT / INSURANCE_DOCTOR_PAYMENT,
 *    and their reversals), referenced by the booking's file number;
 *  - debt: what the doctor's uncollected cases cost (doctor_debt_deduction);
 *  - payout: everything else (doctor payments, treasury vouchers, manual entries).
 * Opening balances are reported apart and left out of the comparison.
 */
class DoctorLedgerAuditService
{
    private const ACCRUAL_SOURCES = [
        JournalSource::DOCTOR_SHIFT,
        JournalSource::INSURANCE_DOCTOR_PAYMENT,
    ];

    public function __construct(
        private readonly DoctorClaimsService $doctorClaimsService,
    ) {}

    /**
     * The first day the doctor dues were posted to the ledger: before it,
     * cases were never accrued and the comparison means nothing.
     */
    public function ledgerStartDate(): ?string
    {
        $date = JournalEntry::whereIn('source', array_map(fn (JournalSource $source) => $source->value, self::ACCRUAL_SOURCES))->min('date');

        return $date ? substr((string) $date, 0, 10) : null;
    }

    /**
     * @return array{
     *     doctor: array{id: string, name: string, account_code: string|null},
     *     screen_dues: float, not_yet_posted: float, ledger_dues: float, dues_gap: float,
     *     screen_paid: float, ledger_paid: float, paid_gap: float,
     *     opening_balance: float,
     *     booking_gaps: list<array{file_no: string, screen: float, ledger: float, gap: float}>,
     *     payouts_outside_payments: list<array{journal_entry_id: string, date: string, amount: float, source: string, reference: string|null, description: string|null}>,
     *     payments_without_ledger: list<array{payment_id: string, paid_at: string, amount: float}>,
     *     duplicate_payments: list<array{payment_ids: list<string>, paid_at: string, amount: float}>,
     *     insurance_zero_share: list<array{booking_id: string, file_no: string, patient_name: string|null, date: string}>,
     *     duplicate_accounts: list<array{account_id: string, code: string, name: string, balance: float}>,
     * }
     */
    public function audit(Doctor $doctor, ?string $from, ?string $to): array
    {
        $claims = $this->doctorClaimsService->calculateClaims($doctor->id, $from, $to);
        $accountId = $doctor->payable_account_id;
        $lines = $accountId ? $this->classifiedLines($accountId, $from, $to) : collect();

        $accrualByFile = $lines->where('kind', 'accrual')->groupBy('reference')->map(fn (Collection $group) => round($group->sum('credit'), 2));
        $debtByFile = $lines->where('kind', 'debt')->groupBy('reference')->map(fn (Collection $group) => round($group->sum('credit'), 2));
        $ledgerDues = round($accrualByFile->sum() + $debtByFile->sum(), 2);
        $ledgerPaid = round(-$lines->where('kind', 'payout')->sum('credit'), 2);

        $screenByFile = collect($claims['rows'])->groupBy('file_no')->map(fn (Collection $group) => round($group->sum('dr_share'), 2));

        $screenDebtByFile = collect($claims['rows'])
            ->groupBy('file_no')
            ->map(fn (Collection $group) => -round($group->sum(fn (array $row): float => (float) ($row['debt_incurred'] ?? 0)), 2))
            ->filter();

        // Cases the screen already counts but the ledger only accrues later
        // (cash not collected yet, surgery or insurance not completed) are
        // not a difference: they are set apart and kept out of the gap.
        $notYetPosted = $this->notYetPosted($screenByFile, $accrualByFile);
        $screenByFile = $screenByFile->except($notYetPosted->keys()->all());
        $screenDues = round((float) $claims['total_claims'] - $notYetPosted->sum(), 2);

        return [
            'doctor' => [
                'id' => $doctor->id,
                'name' => $doctor->name,
                'account_code' => $accountId ? DB::table('accounts')->where('id', $accountId)->value('code') : null,
            ],
            'screen_dues' => $screenDues,
            'not_yet_posted' => round($notYetPosted->sum(), 2),
            'ledger_dues' => $ledgerDues,
            'dues_gap' => round($ledgerDues - $screenDues, 2),
            'screen_paid' => round((float) $claims['paid_amount'], 2),
            'ledger_paid' => $ledgerPaid,
            'paid_gap' => round($ledgerPaid - (float) $claims['paid_amount'], 2),
            'opening_balance' => round($lines->where('kind', 'opening')->sum('credit'), 2),
            'booking_gaps' => $this->bookingGaps(
                $this->sumByFile($screenByFile, $screenDebtByFile),
                $this->sumByFile($accrualByFile, $debtByFile),
            ),
            'payouts_outside_payments' => $this->payoutsOutsidePayments($lines),
            'payments_without_ledger' => $this->paymentsWithoutLedger($doctor, $from, $to),
            'duplicate_payments' => $this->duplicatePayments($doctor, $from, $to),
            'insurance_zero_share' => collect($claims['rows'])
                ->filter(fn (array $row) => $row['is_insurance'] && ! isset($row['role']) && (float) $row['dr_share'] <= 0)
                ->map(fn (array $row) => [
                    'booking_id' => $row['booking_id'],
                    'file_no' => $row['file_no'],
                    'patient_name' => $row['patient_name'],
                    'date' => substr((string) $row['date'], 0, 10),
                ])->values()->all(),
            'duplicate_accounts' => $this->duplicateAccounts($doctor),
        ];
    }

    /**
     * Every line on the payable account in the period, signed as a credit
     * (positive = owed to the doctor), tagged with its kind. Accrual and debt
     * lines are dated by their booking's visit date, like the claims screen.
     *
     * @return Collection<int, array{id: string, date: string, credit: float, kind: string, source: string, reference: string|null, description: string|null, reversal_of_id: string|null}>
     */
    private function classifiedLines(string $accountId, ?string $from, ?string $to): Collection
    {
        $entries = JournalEntry::query()
            ->where(fn ($query) => $query->where('debit_account_id', $accountId)->orWhere('credit_account_id', $accountId))
            ->get();

        $originals = JournalEntry::whereIn('id', $entries->pluck('reversal_of_id')->filter()->unique())->get()->keyBy('id');

        // A reversal carries its original's booking: cancellations reference
        // it as "REV-<file no>", so the original's own reference is used.
        $referenceOf = fn (JournalEntry $entry): ?string => $originals->get($entry->reversal_of_id)?->reference ?? $entry->reference;

        $visitDates = DB::table('bookings')
            ->whereIn('file_no', $entries->map($referenceOf)->filter()->unique())
            ->pluck('visit_date', 'file_no');

        return $entries
            ->map(function (JournalEntry $entry) use ($accountId, $originals, $visitDates, $referenceOf): array {
                $kind = $this->kindOf($originals->get($entry->reversal_of_id) ?? $entry);
                $reference = $referenceOf($entry);
                $date = in_array($kind, ['accrual', 'debt'], true) && $visitDates->has($reference)
                    ? substr((string) $visitDates[$reference], 0, 10)
                    : $entry->date->toDateString();
                $amount = (float) $entry->amount;

                return [
                    'id' => $entry->id,
                    'date' => $date,
                    'credit' => $entry->credit_account_id === $accountId ? $amount : -$amount,
                    'kind' => $kind,
                    'source' => $entry->source->value,
                    'reference' => $reference,
                    'description' => $entry->description,
                    'reversal_of_id' => $entry->reversal_of_id,
                ];
            })
            ->filter(fn (array $line) => (! $from || $line['date'] >= $from) && (! $to || $line['date'] <= $to))
            ->values();
    }

    /**
     * @param  Collection<string, float>  $dues
     * @param  Collection<string, float>  $debts  negative amounts
     * @return Collection<string, float>
     */
    private function sumByFile(Collection $dues, Collection $debts): Collection
    {
        return $dues->keys()
            ->merge($debts->keys())
            ->unique()
            ->mapWithKeys(fn (string $fileNo): array => [
                $fileNo => round((float) ($dues[$fileNo] ?? 0) + (float) ($debts[$fileNo] ?? 0), 2),
            ]);
    }

    private function kindOf(JournalEntry $entry): string
    {
        if ($entry->source === JournalSource::OPENING_BALANCE) {
            return 'opening';
        }

        if (str_starts_with((string) $entry->idempotency_key, SyncDoctorDebtAction::KEY_PREFIX.':')) {
            return 'debt';
        }

        if (in_array($entry->source, self::ACCRUAL_SOURCES, true)) {
            return 'accrual';
        }

        return 'payout';
    }

    /**
     * The screen's cases with nothing in the ledger yet because the ledger
     * accrues them later: cash cases nothing was collected on, surgeries not
     * completed, insurance cases not completed.
     *
     * @param  Collection<string, float>  $screenByFile
     * @param  Collection<string, float>  $accrualByFile
     * @return Collection<string, float>
     */
    private function notYetPosted(Collection $screenByFile, Collection $accrualByFile): Collection
    {
        $candidates = $screenByFile->filter(fn (float $share, string $fileNo) => $share > 0 && abs((float) ($accrualByFile[$fileNo] ?? 0)) < 0.01);

        $pending = Booking::whereIn('file_no', $candidates->keys())
            ->get()
            ->filter(fn (Booking $booking) => ! $booking->canAccrueDoctorDues()
                || $booking->defersDoctorDuesUntilCompletion()
                || (! $booking->isInsurance() && (float) $booking->paid_amount <= 0))
            ->pluck('file_no')
            ->all();

        return $candidates->only($pending);
    }

    /**
     * @param  Collection<string, float>  $screenByFile
     * @param  Collection<string, float>  $accrualByFile
     * @return list<array{file_no: string, screen: float, ledger: float, gap: float}>
     */
    private function bookingGaps(Collection $screenByFile, Collection $accrualByFile): array
    {
        return $screenByFile->keys()
            ->merge($accrualByFile->keys())
            ->unique()
            ->map(fn (string $fileNo) => [
                'file_no' => $fileNo,
                'screen' => (float) ($screenByFile[$fileNo] ?? 0),
                'ledger' => (float) ($accrualByFile[$fileNo] ?? 0),
                'gap' => round((float) ($accrualByFile[$fileNo] ?? 0) - (float) ($screenByFile[$fileNo] ?? 0), 2),
            ])
            ->filter(fn (array $row) => abs($row['gap']) >= 0.01)
            ->sortBy('file_no')
            ->values()
            ->all();
    }

    /**
     * Payout lines that are no doctor payment's own entry: a treasury voucher
     * that never became a payout, or a manual journal entry.
     *
     * @param  Collection<int, array<string, mixed>>  $lines
     * @return list<array{journal_entry_id: string, date: string, amount: float, source: string, reference: string|null, description: string|null}>
     */
    private function payoutsOutsidePayments(Collection $lines): array
    {
        $payouts = $lines->where('kind', 'payout');

        $voucherJournalIds = DB::table('treasury_entries')
            ->whereIn('journal_entry_id', $payouts->pluck('id'))
            ->whereIn('id', DoctorPayment::whereNotNull('treasury_entry_id')->select('treasury_entry_id'))
            ->pluck('journal_entry_id')
            ->all();

        $originalKeys = JournalEntry::whereIn('id', $payouts->pluck('reversal_of_id')->filter())->pluck('idempotency_key', 'id');
        $ownKeys = JournalEntry::whereIn('id', $payouts->pluck('id'))->pluck('idempotency_key', 'id');

        return $payouts
            ->reject(function (array $line) use ($voucherJournalIds, $originalKeys, $ownKeys): bool {
                $key = (string) ($line['reversal_of_id'] ? ($originalKeys[$line['reversal_of_id']] ?? '') : ($ownKeys[$line['id']] ?? ''));

                return str_starts_with($key, 'doctor_payment:')
                    || in_array($line['id'], $voucherJournalIds, true)
                    || in_array($line['reversal_of_id'], $voucherJournalIds, true);
            })
            ->map(fn (array $line) => [
                'journal_entry_id' => $line['id'],
                'date' => $line['date'],
                'amount' => round(-$line['credit'], 2),
                'source' => $line['source'],
                'reference' => $line['reference'],
                'description' => $line['description'],
            ])
            ->values()
            ->all();
    }

    /**
     * Payouts the screen counts that never reached the ledger: no journal
     * entry of their own and no treasury voucher behind them.
     *
     * @return list<array{payment_id: string, paid_at: string, amount: float}>
     */
    private function paymentsWithoutLedger(Doctor $doctor, ?string $from, ?string $to): array
    {
        $payments = $this->doctorClaimsService->paymentsForPeriod($doctor->id, $from, $to)->get();
        $posted = JournalEntry::whereIn('idempotency_key', $payments->map(fn (DoctorPayment $payment) => "doctor_payment:{$payment->id}"))
            ->pluck('idempotency_key')
            ->all();

        return $payments
            ->filter(fn (DoctorPayment $payment) => $payment->treasury_entry_id === null
                && ! in_array("doctor_payment:{$payment->id}", $posted, true))
            ->map(fn (DoctorPayment $payment) => [
                'payment_id' => $payment->id,
                'paid_at' => $payment->paid_at->toDateString(),
                'amount' => (float) $payment->amount,
            ])
            ->values()
            ->all();
    }

    /**
     * Payouts of the same amount to the same doctor on the same day.
     *
     * @return list<array{payment_ids: list<string>, paid_at: string, amount: float}>
     */
    private function duplicatePayments(Doctor $doctor, ?string $from, ?string $to): array
    {
        return $this->doctorClaimsService->paymentsForPeriod($doctor->id, $from, $to)
            ->orderBy('created_at')
            ->get()
            ->groupBy(fn (DoctorPayment $payment) => $payment->paid_at->toDateString().'|'.number_format((float) $payment->amount, 2, '.', ''))
            ->filter(fn (Collection $group) => $group->count() > 1)
            ->map(fn (Collection $group) => [
                'payment_ids' => $group->pluck('id')->all(),
                'paid_at' => $group->first()->paid_at->toDateString(),
                'amount' => (float) $group->first()->amount,
            ])
            ->values()
            ->all();
    }

    /**
     * Other doctor sub-ledger accounts carrying this doctor's name, e.g. the
     * guide's "2211 خالد عبد العظيم محمد" next to the doctor's own 2239.
     *
     * @return list<array{account_id: string, code: string, name: string, balance: float}>
     */
    private function duplicateAccounts(Doctor $doctor): array
    {
        $name = SubledgerAccountResolver::normalizeName($doctor->name);
        $masterId = DB::table('accounts')->where('code', Subledger::Doctor->masterCode()->value)->value('id');

        if ($name === '' || $masterId === null) {
            return [];
        }

        return DB::table('accounts')
            ->where('parent_id', $masterId)
            ->where('id', '!=', (string) $doctor->payable_account_id)
            ->get(['id', 'code', 'name'])
            ->filter(function (object $account) use ($name): bool {
                $other = SubledgerAccountResolver::normalizeName((string) $account->name);

                return $other !== '' && (str_starts_with($other, $name) || str_starts_with($name, $other));
            })
            ->map(fn (object $account) => [
                'account_id' => $account->id,
                'code' => (string) $account->code,
                'name' => (string) $account->name,
                'balance' => round(
                    (float) JournalEntry::where('credit_account_id', $account->id)->sum('amount')
                    - (float) JournalEntry::where('debit_account_id', $account->id)->sum('amount'),
                    2,
                ),
            ])
            ->values()
            ->all();
    }
}
