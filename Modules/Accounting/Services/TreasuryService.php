<?php

namespace Modules\Accounting\Services;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Actions\PostManualTreasuryEntryAction;
use Modules\Accounting\Actions\ReverseTreasuryEntryAction;
use Modules\Accounting\Enums\Subledger;
use Modules\Accounting\Enums\TreasuryType;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\TreasuryEntry;
use Modules\Accounting\Repositories\Contracts\TreasuryRepositoryInterface;
use Modules\Doctor\Actions\ApplyTreasuryVoucherToDoctorDuesAction;
use Modules\Doctor\Models\Doctor;

class TreasuryService
{
    public function __construct(
        private readonly TreasuryRepositoryInterface $treasuryRepository,
        private readonly ReverseTreasuryEntryAction $reverseAction,
        private readonly PostManualTreasuryEntryAction $postManualEntry,
        private readonly ApplyTreasuryVoucherToDoctorDuesAction $applyToDoctorDues,
        private readonly MonthlySettlementService $monthlySettlement,
    ) {}

    public function list(array $filters = [], int $perPage = 30): LengthAwarePaginator
    {
        return $this->treasuryRepository->paginate($filters, $perPage);
    }

    public function record(array $data): TreasuryEntry
    {
        return $this->treasuryRepository->create([
            ...$data,
            'created_by' => auth()->id(),
        ]);
    }

    /**
     * Record a manual treasury movement (receipt/payment voucher or plain
     * manual entry) and post it to the journal against its chosen account.
     *
     * @param  array{type: string, description: string, amount: float|int|string, date: string, account_id: string, reference_no?: ?string, beneficiary?: ?string}  $data
     */
    public function recordManual(array $data): TreasuryEntry
    {
        $this->assertRecordable($data);

        return DB::transaction(function () use ($data): TreasuryEntry {
            $entry = $this->record([...$data, 'source' => 'manual']);

            // Every voucher has its journal entry: a row on the treasury alone
            // would leave the treasury and the 1010 ledger apart.
            if ($this->postManualEntry->execute($entry) === null) {
                throw ValidationException::withMessages([
                    'account_id' => 'لازم تختار الحساب المقابل للسند.',
                ]);
            }

            // A payment voucher on a doctor's account is taken off that doctor's dues.
            $this->applyToDoctorDues->execute($entry);

            return $entry;
        });
    }

    public function findOrFail(string $id): TreasuryEntry
    {
        return $this->treasuryRepository->findOrFail($id);
    }

    /**
     * Edit a manual treasury entry: reverses the original and its journal
     * entry (archive preserved) and records a fresh, posted entry.
     *
     * @throws ValidationException if the entry isn't an editable manual entry.
     */
    public function update(string $id, array $data): TreasuryEntry
    {
        $entry = $this->assertEditable($id);

        // Everything is checked before the original is reversed: the ledger
        // tables don't roll back.
        $this->assertRecordable($data, replacing: $entry);

        return DB::transaction(function () use ($entry, $data): TreasuryEntry {
            $this->reverseManual($entry);

            return $this->recordManual($data);
        });
    }

    /**
     * Delete a manual treasury entry: reverses it and its journal entry via
     * offsetting entries instead of removing the row.
     *
     * @throws ValidationException if the entry isn't an editable manual entry.
     */
    public function delete(string $id): void
    {
        $entry = $this->assertEditable($id);

        DB::transaction(fn () => $this->reverseManual($entry));
    }

    /**
     * A voucher posted to the journal is reversed there — the reversal's
     * treasury row comes from CashTreasuryMirror. A legacy row with no
     * journal entry is offset on the treasury alone. A doctor payout the
     * voucher settled is cancelled with it, giving the dues back.
     */
    private function reverseManual(TreasuryEntry $entry): void
    {
        $this->applyToDoctorDues->release($entry);

        if ($entry->journal_entry_id !== null) {
            $this->postManualEntry->reverse($entry);

            return;
        }

        $this->reverseAction->execute($entry);
    }

    /**
     * Treasury movement statement with a running balance, sourced from
     * treasury_entries — a 1:1 mirror of the 1010 ledger (CashTreasuryMirror).
     */
    public function statement(?string $from = null, ?string $to = null): array
    {
        $openingBalance = $from
            ? $this->treasuryRepository->balance(Carbon::parse($from)->subDay()->toDateString())['balance']
            : 0.0;

        $rows = TreasuryEntry::query()
            ->when($from, fn ($q, $v) => $q->whereDate('date', '>=', $v))
            ->when($to, fn ($q, $v) => $q->whereDate('date', '<=', $v))
            ->orderBy('date')
            ->orderBy('created_at')
            ->get();

        $runningBalance = (float) $openingBalance;

        $statement = $rows->map(function (TreasuryEntry $entry) use (&$runningBalance) {
            $in = $entry->type === TreasuryType::In ? (float) $entry->amount : 0.0;
            $out = $entry->type === TreasuryType::Out ? (float) $entry->amount : 0.0;
            $runningBalance += $in - $out;

            return [
                'date' => $entry->date->toDateString(),
                'description' => $entry->description,
                'in' => $in,
                'out' => $out,
                'balance' => $runningBalance,
                'reference' => $entry->reference_no,
            ];
        });

        return [
            'opening_balance' => (float) $openingBalance,
            'statement' => $statement->toArray(),
        ];
    }

    public function balance(?string $upToDate = null): array
    {
        return $this->treasuryRepository->balance($upToDate);
    }

    public function todayNet(): float
    {
        $in = TreasuryEntry::where('type', TreasuryType::In)->whereDate('date', today())->sum('amount');
        $out = TreasuryEntry::where('type', TreasuryType::Out)->whereDate('date', today())->sum('amount');

        return (float) ($in - $out);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  TreasuryEntry|null  $replacing  the voucher being edited
     *
     * @throws ValidationException
     */
    private function assertRecordable(array $data, ?TreasuryEntry $replacing = null): void
    {
        $this->monthlySettlement->assertDateOpen(Carbon::parse($data['date'])->toDateString());
        $this->assertNotAnUnlinkedDoctorAccount($data['account_id'] ?? null);

        if (! empty($data['account_id']) && TreasuryType::tryFrom((string) $data['type']) === TreasuryType::Out) {
            $this->applyToDoctorDues->assertWithinDues($data['account_id'], (float) $data['amount'], $replacing);
        }
    }

    /**
     * A voucher on a doctor sub-ledger account that no doctor is linked to
     * (a duplicate guide account such as 2211) pays the doctor without ever
     * reaching their dues: it must go on the doctor's own account.
     *
     * @throws ValidationException
     */
    private function assertNotAnUnlinkedDoctorAccount(?string $accountId): void
    {
        if ($accountId === null) {
            return;
        }

        $doctorMasterId = Account::where('code', Subledger::Doctor->masterCode()->value)->value('id');
        $isDoctorAccount = Account::whereKey($accountId)->where('parent_id', $doctorMasterId)->exists();

        if ($isDoctorAccount && ! Doctor::where('payable_account_id', $accountId)->exists()) {
            throw ValidationException::withMessages([
                'account_id' => 'الحساب ده مش مربوط بأي طبيب — اختار حساب الطبيب المربوط بيه، أو اصرف من مدفوعات الأطباء.',
            ]);
        }
    }

    /**
     * @throws ValidationException
     */
    private function assertEditable(string $id): TreasuryEntry
    {
        $entry = $this->treasuryRepository->findOrFail($id);

        if ($entry->source !== 'manual' || $entry->reversal_of_id !== null) {
            throw ValidationException::withMessages([
                'source' => 'هذه الحركة مرتبطة بمعاملة أخرى (حجز/فاتورة/عكس قيد) — يجب تعديلها أو حذفها من شاشتها الأصلية.',
            ]);
        }

        if ($entry->reversed_at !== null) {
            throw ValidationException::withMessages([
                'source' => 'هذه الحركة معكوسة بالفعل.',
            ]);
        }

        return $entry;
    }
}
