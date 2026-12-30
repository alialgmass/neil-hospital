<?php

namespace Modules\Accounting\Services;

use Illuminate\Support\Facades\DB;
use Modules\Accounting\Enums\AccountCode;
use Modules\Accounting\Enums\TreasuryType;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Models\TreasuryEntry;

/**
 * Keeps the treasury log a 1:1 view of account 1010 (الخزنة الرئيسية):
 * every journal entry that debits or credits 1010 gets exactly one treasury
 * row (in when 1010 is debited, out when it is credited), and nothing else
 * does — card/transfer movements live on 1020 only.
 *
 * Called by JournalService::record() for every posted entry, so no action
 * writes cash movements to the treasury by hand.
 */
class CashTreasuryMirror
{
    public function cashAccountId(): ?string
    {
        return Account::where('code', AccountCode::CASH->value)->value('id');
    }

    /**
     * Record the treasury row for a 1010 journal entry. Idempotent per entry;
     * no-op for entries that don't touch 1010.
     */
    public function mirror(JournalEntry $entry, ?string $bookingId = null): ?TreasuryEntry
    {
        $cashId = $this->cashAccountId();

        if ($cashId === null || ! in_array($cashId, [$entry->debit_account_id, $entry->credit_account_id], true)) {
            return null;
        }

        $existing = TreasuryEntry::where('journal_entry_id', $entry->id)->first();

        if ($existing !== null) {
            return $existing;
        }

        return DB::transaction(function () use ($entry, $cashId, $bookingId): TreasuryEntry {
            $original = $entry->reversal_of_id !== null
                ? TreasuryEntry::where('journal_entry_id', $entry->reversal_of_id)->first()
                : null;

            $row = TreasuryEntry::create([
                'type' => $entry->debit_account_id === $cashId ? TreasuryType::In : TreasuryType::Out,
                'description' => $entry->description,
                'amount' => $entry->amount,
                'date' => $entry->date->toDateString(),
                'reference_no' => $entry->reference,
                'source' => $entry->source?->value,
                'booking_id' => $bookingId ?? $original?->booking_id,
                'reversal_of_id' => $original?->id,
                'journal_entry_id' => $entry->id,
                'created_by' => $entry->created_by,
            ]);

            if ($original !== null && $original->reversed_at === null) {
                $original->update(['reversed_at' => now()]);
            }

            return $row;
        });
    }

    /**
     * Link an already-recorded treasury row (a manual voucher) to the journal
     * entry posted for it, instead of mirroring a second row.
     */
    public function link(JournalEntry $entry, string $treasuryEntryId): void
    {
        TreasuryEntry::whereKey($treasuryEntryId)
            ->whereNull('journal_entry_id')
            ->update(['journal_entry_id' => $entry->id]);
    }

    /**
     * Treasury balance (in − out) and the 1010 ledger balance (Σdr − Σcr),
     * optionally up to a date.
     *
     * @return array{treasury: float, ledger: float, difference: float}
     */
    public function compare(?string $upToDate = null): array
    {
        $cashId = $this->cashAccountId();

        $treasury = (float) TreasuryEntry::query()
            ->when($upToDate, fn ($q, $v) => $q->whereDate('date', '<=', $v))
            ->selectRaw("COALESCE(SUM(CASE WHEN type = 'in' THEN amount ELSE -amount END), 0) as net")
            ->value('net');

        $ledger = $cashId === null ? 0.0 : (float) JournalEntry::query()
            ->when($upToDate, fn ($q, $v) => $q->whereDate('date', '<=', $v))
            ->where(fn ($q) => $q->where('debit_account_id', $cashId)->orWhere('credit_account_id', $cashId))
            ->selectRaw('COALESCE(SUM(CASE WHEN debit_account_id = ? THEN amount ELSE -amount END), 0) as net', [$cashId])
            ->value('net');

        return [
            'treasury' => round($treasury, 2),
            'ledger' => round($ledger, 2),
            'difference' => round($treasury - $ledger, 2),
        ];
    }
}
