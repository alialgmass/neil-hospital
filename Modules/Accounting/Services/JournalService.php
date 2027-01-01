<?php

namespace Modules\Accounting\Services;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Enums\AccountCode;
use Modules\Accounting\Enums\AccountNature;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Enums\Subledger;
use Modules\Accounting\Exceptions\AccountingException;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Repositories\Contracts\JournalRepositoryInterface;

class JournalService
{
    public function __construct(
        private readonly JournalRepositoryInterface $journalRepository,
        private readonly AccountResolver $accountResolver,
        private readonly CashTreasuryMirror $cashTreasuryMirror,
        private readonly MonthlySettlementService $monthlySettlement,
    ) {}

    public function list(array $filters = [], int $perPage = 30): LengthAwarePaginator
    {
        return $this->journalRepository->paginate($filters, $perPage);
    }

    public function totalAmount(array $filters = []): float
    {
        return (float) JournalEntry::query()
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('date', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('date', '<=', $v))
            ->when($filters['source'] ?? null, fn ($q, $v) => $q->where('source', $v))
            ->when($filters['cost_center'] ?? null, fn ($q, $v) => $q->where('cost_center', $v))
            ->sum('amount');
    }

    /**
     * Post a journal entry.
     *
     * Validates:
     * - amount > 0
     * - debit_account_id !== credit_account_id
     * - both accounts exist, are active, and are postable (not parent/summary accounts)
     *
     * If `idempotency_key` is present and an entry with that key already
     * exists, the existing entry is returned unchanged (no-op) instead of
     * creating a duplicate.
     *
     * Nothing is ever posted into a closed month: a hand-dated entry (manual
     * or treasury voucher) is refused, anything the system posts — reversals
     * included — is dated in the open month instead.
     *
     * @throws AccountingException|ValidationException
     */
    public function record(array $data): JournalEntry
    {
        if (! empty($data['idempotency_key'])) {
            $existing = JournalEntry::where('idempotency_key', $data['idempotency_key'])->first();

            if ($existing) {
                return $existing;
            }
        }

        $amount = (float) ($data['amount'] ?? 0);

        if ($amount <= 0) {
            throw new AccountingException('Journal entry amount must be greater than zero.');
        }

        if (($data['debit_account_id'] ?? null) === ($data['credit_account_id'] ?? null)) {
            throw new AccountingException('Debit and credit accounts cannot be the same account.');
        }

        $debit = $this->accountResolver->mustBePostableAndActive($data['debit_account_id']);
        $credit = $this->accountResolver->mustBePostableAndActive($data['credit_account_id']);

        $source = $data['source'] ?? JournalSource::MANUAL;
        $source = $source instanceof JournalSource ? $source : JournalSource::tryFrom((string) $source);

        if ($source !== JournalSource::REVERSAL && empty($data['reversal_of_id'])) {
            $this->guardInventoryRelief($debit, $credit);
            $this->guardInsuranceDoctorFees($debit, $source);
            $this->guardDoctorPayables($debit, $credit, $source);
        }

        $data = $this->keepOutOfClosedMonths($data, $source);

        // Whoever wrote the بيان, a long one is shortened — MySQL refuses the
        // entry otherwise, half way through a cancellation.
        $data['description'] = JournalNarration::fit((string) ($data['description'] ?? ''));

        // Not journal columns: they only shape the entry's treasury row.
        $bookingId = $data['booking_id'] ?? null;
        $treasuryEntryId = $data['treasury_entry_id'] ?? null;
        unset($data['booking_id'], $data['treasury_entry_id']);

        try {
            return DB::transaction(function () use ($data, $bookingId, $treasuryEntryId) {
                $entry = $this->journalRepository->create([
                    ...$data,
                    'created_by' => auth()->id(),
                ]);

                $this->adjustBalance($data['debit_account_id'], (float) $data['amount'], AccountNature::Debit);
                $this->adjustBalance($data['credit_account_id'], (float) $data['amount'], AccountNature::Credit);

                if ($treasuryEntryId !== null) {
                    $this->cashTreasuryMirror->link($entry, $treasuryEntryId);
                } else {
                    $this->cashTreasuryMirror->mirror($entry, $bookingId);
                }

                return $entry;
            });
        } catch (QueryException $e) {
            // Unique idempotency_key race: another concurrent request won — return that entry.
            if (! empty($data['idempotency_key']) && str_contains($e->getMessage(), 'idempotency_key')) {
                return JournalEntry::where('idempotency_key', $data['idempotency_key'])->firstOrFail();
            }

            throw $e;
        }
    }

    /**
     * Reverse a previously-posted journal entry using its ORIGINAL amount
     * and accounts (never recalculated). No-ops if the entry has already
     * been reversed (double-reversal guard).
     */
    public function reverse(
        JournalEntry $entry,
        JournalSource $reversalSource,
        string $reference,
        ?string $description = null,
        ?string $date = null,
    ): ?JournalEntry {
        if ($entry->reversed_at !== null) {
            return null;
        }

        return DB::transaction(function () use ($entry, $reversalSource, $reference, $description, $date) {
            // Re-lock/check inside the transaction to close the race window.
            $fresh = JournalEntry::whereKey($entry->id)->lockForUpdate()->first();

            if (! $fresh || $fresh->reversed_at !== null) {
                return null;
            }

            $reversal = $this->record([
                'date' => $date ?? today()->toDateString(),
                'description' => $description ?? JournalNarration::make('عكس قيد', [
                    'المبلغ' => JournalNarration::money($fresh->amount),
                    'تاريخ القيد الأصلي' => $fresh->date?->toDateString(),
                    'المرجع الأصلي' => $fresh->reference,
                    'البيان الأصلي' => $fresh->description,
                ]),
                'debit_account_id' => $fresh->credit_account_id,
                'credit_account_id' => $fresh->debit_account_id,
                'amount' => (float) $fresh->amount,
                'source' => $reversalSource,
                'reference' => $reference,
                'reversal_of_id' => $fresh->id,
                'cost_center' => $fresh->cost_center,
            ]);

            $fresh->update(['reversed_at' => now()]);

            return $reversal;
        });
    }

    /** Returns only leaf (postable) accounts — no parent/summary accounts. */
    public function accounts(): Collection
    {
        return Account::where('is_postable', true)
            ->where('is_active', true)
            ->whereDoesntHave('children')
            ->orderBy('code')
            ->get();
    }

    /**
     * Delete a manual journal entry — via a reversing entry (offsetting
     * debit/credit, archive preserved), not a hard delete. Entries posted by
     * the system (booking/purchase/etc.) can't be deleted from here — they
     * must be reversed from their originating screen so upstream records
     * (bookings, invoices, ...) stay consistent.
     *
     * @throws ValidationException if the entry isn't an editable manual entry.
     */
    public function delete(string $id): void
    {
        $entry = $this->journalRepository->findOrFail($id);

        if ($entry->source !== JournalSource::MANUAL || $entry->reversal_of_id !== null) {
            throw ValidationException::withMessages([
                'source' => 'هذا القيد مرتبط بمعاملة أخرى — يجب حذفه/عكسه من شاشتها الأصلية.',
            ]);
        }

        if ($entry->reversed_at !== null) {
            throw ValidationException::withMessages([
                'source' => 'هذا القيد معكوس بالفعل.',
            ]);
        }

        $this->reverse(
            entry: $entry,
            reversalSource: JournalSource::REVERSAL,
            reference: $entry->reference ?? "REV-{$entry->id}",
        );
    }

    /**
     * Inventory (1051–1053) may only be relieved against: a consumption cost
     * account (5010–5040, or the operating-supplies expense for non-medical
     * stock), another inventory account (transfer), or — for a return to a
     * supplier — the supplier's sub-ledger / cash / bank. Stock never leaves
     * the books without its cost being recorded.
     *
     * @throws AccountingException
     */
    private function guardInventoryRelief(Account $debit, Account $credit): void
    {
        if (! in_array($credit->code, AccountCode::inventoryCodes(), true)) {
            return;
        }

        $allowed = [
            ...AccountCode::consumptionCostCodes(),
            ...AccountCode::inventoryCodes(),
            AccountCode::CASH->value,
            AccountCode::BANK->value,
        ];

        $supplierMasterId = Account::where('code', AccountCode::SUPPLIER_PAYABLE->value)->value('id');

        if (in_array($debit->code, $allowed, true) || ($supplierMasterId && $debit->parent_id === $supplierMasterId)) {
            return;
        }

        throw new AccountingException("لا يجوز تخفيض المخزون ({$credit->code}) إلا مقابل حساب تكلفة (5010–5050) أو مرتجع لمورد — الحساب المدين {$debit->code} غير مسموح.");
    }

    /**
     * 5130 (insurance doctor fees) is only ever debited by the insurance
     * cycle's same-day cash payment (AutoPostInsuranceDoctorCashPaymentAction),
     * which itself requires the case's insurance revenue (4110–4150) first.
     *
     * @throws AccountingException
     */
    /**
     * A doctor's payable account moves only with their dues and payouts
     * (bookings, doctor payments, treasury vouchers): a hand-written journal
     * entry there changes the ledger without the doctor-claims screen ever
     * seeing it.
     *
     * @throws AccountingException
     */
    private function guardDoctorPayables(Account $debit, Account $credit, ?JournalSource $source): void
    {
        if ($source !== JournalSource::MANUAL) {
            return;
        }

        $doctorMasterId = Account::where('code', Subledger::Doctor->masterCode()->value)->value('id');

        if ($doctorMasterId !== null && in_array($doctorMasterId, [$debit->parent_id, $credit->parent_id], true)) {
            throw new AccountingException('لا يمكن عمل قيد يدوي على حساب طبيب — الصرف للطبيب من شاشة مدفوعات الأطباء أو سند خزنة على حسابه.');
        }
    }

    private function guardInsuranceDoctorFees(Account $debit, ?JournalSource $source): void
    {
        if ($debit->code === AccountCode::INSURANCE_DOCTOR_FEES->value && $source !== JournalSource::INSURANCE_DOCTOR_PAYMENT) {
            throw new AccountingException('أتعاب أطباء التأمين (5130) تُرحّل فقط من دورة التأمين بعد إثبات إيراد المطالبة.');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function keepOutOfClosedMonths(array $data, ?JournalSource $source): array
    {
        $date = Carbon::parse($data['date'])->toDateString();

        if (! $this->monthlySettlement->isDateLocked($date)) {
            return $data;
        }

        if (empty($data['reversal_of_id']) && in_array($source, [JournalSource::MANUAL, JournalSource::TREASURY_MANUAL], true)) {
            $this->monthlySettlement->assertDateOpen($date);
        }

        return [
            ...$data,
            'date' => $this->monthlySettlement->openPostingDate($date),
            'description' => JournalNarration::append((string) ($data['description'] ?? ''), "يخص {$date} (شهر مقفل)"),
        ];
    }

    private function adjustBalance(string $accountId, float $amount, AccountNature $side): void
    {
        $account = Account::select('id', 'nature')->findOrFail($accountId);
        $adjustment = ($account->nature === $side) ? $amount : -$amount;
        DB::table('accounts')->where('id', $accountId)->increment('balance', $adjustment);
    }
}
