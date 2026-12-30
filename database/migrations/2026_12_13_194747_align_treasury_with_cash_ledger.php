<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Modules\Accounting\Actions\PostManualTreasuryEntryAction;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\CashTreasuryMirror;

/**
 * Rebuilds the treasury log as a mirror of account 1010 (الخزنة الرئيسية),
 * with the journal as the source of truth (decided 2026-12-13):
 *
 * 1. Backs up every treasury row (treasury_entries_backup_cash_mirror).
 * 2. Links manual vouchers that were posted to the journal to their entry.
 * 3. Removes every other row: card/transfer movements that never touched
 *    1010, auto rows that get rebuilt below, and legacy manual vouchers
 *    with no journal entry (logged, kept in the backup).
 * 4. Mirrors every journal entry on 1010 into the treasury, in date order.
 * 5. Fails unless treasury balance = 1010 ledger balance.
 *
 * The tables are MyISAM on the server (no rollback): the backup is taken
 * once and kept across re-runs, and down() restores it.
 */
return new class extends Migration
{
    private const BACKUP = 'treasury_entries_backup_cash_mirror';

    public function up(): void
    {
        $mirror = app(CashTreasuryMirror::class);

        if ($mirror->cashAccountId() === null) {
            return;
        }

        if (! Schema::hasTable(self::BACKUP)) {
            DB::statement('CREATE TABLE '.self::BACKUP.' AS SELECT * FROM treasury_entries');
        }

        $before = $mirror->compare();

        $this->linkPostedVouchers();
        $this->logLegacyVouchers();

        DB::table('treasury_entries')->whereNull('journal_entry_id')->delete();

        $this->mirrorCashEntries($mirror);

        $after = $mirror->compare();

        Log::info('align_treasury_with_cash_ledger', ['before' => $before, 'after' => $after]);

        if ($after['difference'] !== 0.0) {
            throw new RuntimeException(sprintf(
                'Treasury %.2f still differs from 1010 ledger %.2f by %.2f.',
                $after['treasury'], $after['ledger'], $after['difference'],
            ));
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::BACKUP)) {
            return;
        }

        DB::table('treasury_entries')->delete();
        DB::statement('INSERT INTO treasury_entries SELECT * FROM '.self::BACKUP);
        DB::table('treasury_entries')->update(['journal_entry_id' => null]);
        Schema::drop(self::BACKUP);
    }

    /**
     * Receipt/payment vouchers posted since 2026-12-09 carry their journal
     * entry's idempotency key `treasury_entry:{id}`.
     */
    private function linkPostedVouchers(): void
    {
        $prefix = PostManualTreasuryEntryAction::KEY_PREFIX.':';

        DB::table('journal_entries')
            ->where('idempotency_key', 'like', $prefix.'%')
            ->get(['id', 'idempotency_key'])
            ->each(function (object $entry) use ($prefix): void {
                DB::table('treasury_entries')
                    ->where('id', substr($entry->idempotency_key, strlen($prefix)))
                    ->whereNull('journal_entry_id')
                    ->update(['journal_entry_id' => $entry->id]);
            });
    }

    private function logLegacyVouchers(): void
    {
        $legacy = DB::table('treasury_entries')
            ->where('source', 'manual')
            ->whereNull('journal_entry_id')
            ->get(['id', 'type', 'amount', 'date', 'description']);

        if ($legacy->isEmpty()) {
            return;
        }

        Log::warning('align_treasury_with_cash_ledger: legacy manual vouchers with no journal entry removed from the treasury (kept in '.self::BACKUP.')', [
            'count' => $legacy->count(),
            'net' => round($legacy->sum(fn (object $row): float => $row->type === 'in' ? (float) $row->amount : -(float) $row->amount), 2),
            'rows' => $legacy->map(fn (object $row): string => "{$row->date} {$row->type} {$row->amount} — {$row->id}")->all(),
        ]);
    }

    private function mirrorCashEntries(CashTreasuryMirror $mirror): void
    {
        $cashId = $mirror->cashAccountId();
        $bookingSources = [JournalSource::BOOKING->value, JournalSource::AUTO_BOOKING->value];

        $bookingIds = DB::table('bookings')
            ->whereIn('file_no', DB::table('journal_entries')
                ->whereIn('source', $bookingSources)
                ->where(fn ($q) => $q->where('debit_account_id', $cashId)->orWhere('credit_account_id', $cashId))
                ->select('reference'))
            ->pluck('id', 'file_no');

        JournalEntry::query()
            ->where(fn ($q) => $q->where('debit_account_id', $cashId)->orWhere('credit_account_id', $cashId))
            ->orderBy('date')
            ->orderBy('created_at')
            ->orderBy('id')
            ->cursor()
            ->each(function (JournalEntry $entry) use ($mirror, $bookingIds, $bookingSources): void {
                $bookingId = in_array($entry->source?->value, $bookingSources, true)
                    ? $bookingIds->get($entry->reference)
                    : null;

                $mirror->mirror($entry, $bookingId);
            });
    }
};
