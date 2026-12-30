<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Accounting\Services\AlignmentLog;

/**
 * Removes 4220 "إيرادات متنوعة" and what was posted to it: the stock-count
 * surpluses there were added by mistake, so their entries are deleted (both
 * sides — the inventory account drops by the same value) and then the account
 * itself. Stock quantities are not touched.
 *
 * Anything else found on the account (a manual entry, a treasury voucher…) is
 * real money: the migration stops before changing anything. Every deleted row
 * is kept in the alignment log, so down() restores it exactly.
 */
return new class extends Migration
{
    private const BATCH = '2026_12_20_retire_misc_revenue_4220';

    private const SURPLUS_KEY_PREFIXES = ['stock_adjustment:', 'stock_take:'];

    public function up(): void
    {
        if (! Schema::hasTable('accounting_alignment_log')) {
            return;
        }

        $miscId = DB::table('accounts')->where('code', '4220')->value('id');

        if ($miscId === null) {
            return;
        }

        $entries = DB::table('journal_entries')
            ->where(fn ($query) => $query->where('debit_account_id', $miscId)->orWhere('credit_account_id', $miscId))
            ->get(['id', 'idempotency_key', 'reversal_of_id', 'description']);

        // Checked before the first write: production tables are MyISAM, a
        // failure half-way would not roll back.
        $this->assertOnlySurpluses($entries);
        $this->assertNotReferenced($miscId);

        $log = app(AlignmentLog::class);

        DB::transaction(function () use ($log, $miscId, $entries): void {
            // Reversals first: they reference the entry they reverse.
            foreach ($entries->sortByDesc(fn (object $entry): bool => $entry->reversal_of_id !== null) as $entry) {
                $log->delete(self::BATCH, 'journal_entries', $entry->id);
            }

            foreach (DB::table('services')->where('revenue_account_id', $miscId)->pluck('id') as $serviceId) {
                $log->update(self::BATCH, 'services', $serviceId, 'revenue_account_id', null);
            }

            $log->delete(self::BATCH, 'accounts', $miscId);

            $log->recomputeBalances();
            $log->assertTrialBalanceBalanced('retire misc revenue 4220');
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            $log = app(AlignmentLog::class);
            $log->revert(self::BATCH);
            $log->recomputeBalances();
        });
    }

    /** @param  Collection<int, object>  $entries */
    private function assertOnlySurpluses(Collection $entries): void
    {
        $surplusIds = $entries
            ->filter(fn (object $entry): bool => str($entry->idempotency_key)->startsWith(self::SURPLUS_KEY_PREFIXES))
            ->pluck('id');

        $others = $entries->reject(fn (object $entry): bool => $surplusIds->contains($entry->id)
            || ($entry->reversal_of_id !== null && $surplusIds->contains($entry->reversal_of_id)));

        if ($others->isNotEmpty()) {
            throw new RuntimeException('retire 4220: entries that are not stock surpluses must be moved to another account first: '
                .$others->map(fn (object $entry): string => "{$entry->id} ({$entry->description})")->implode(', '));
        }
    }

    private function assertNotReferenced(string $miscId): void
    {
        $references = ['treasury_entries' => 'account_id', 'allocation_rules' => 'source_account_id', 'accounts' => 'parent_id'];

        foreach ($references as $table => $column) {
            if (DB::table($table)->where($column, $miscId)->exists()) {
                throw new RuntimeException("retire 4220: the account is still used by {$table}.{$column}.");
            }
        }
    }
};
