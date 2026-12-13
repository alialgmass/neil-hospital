<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Enums\AccountCode;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Services\AlignmentLog;

/**
 * Re-points the cost side of every item sale already posted (Dr 5010 / 5030
 * / 5040 — Cr inventory) to 5050 تكلفة مستلزمات مباعة للمرضى, and the
 * reversal of each such line to match. Revenue, inventory and amounts are
 * untouched. Every change is logged, so down() restores it exactly.
 */
return new class extends Migration
{
    private const BATCH = '2026_12_13_move_item_sale_cost_to_5050';

    public function up(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('accounting_alignment_log')) {
            return;
        }

        $saleCostId = DB::table('accounts')->where('code', AccountCode::PATIENT_SUPPLIES_SALE_COST->value)->value('id');

        if ($saleCostId === null) {
            return;
        }

        $inventoryIds = DB::table('accounts')->whereIn('code', AccountCode::inventoryCodes())->pluck('id')->all();
        $log = app(AlignmentLog::class);

        DB::transaction(function () use ($log, $saleCostId, $inventoryIds): void {
            $saleCostEntryIds = DB::table('journal_entries')
                ->where('source', JournalSource::ITEM_SALE->value)
                ->whereIn('credit_account_id', $inventoryIds)
                ->where('debit_account_id', '!=', $saleCostId)
                ->pluck('id');

            foreach ($saleCostEntryIds as $entryId) {
                $log->update(self::BATCH, 'journal_entries', $entryId, 'debit_account_id', $saleCostId);
            }

            DB::table('journal_entries')
                ->whereIn('reversal_of_id', $saleCostEntryIds)
                ->whereIn('debit_account_id', $inventoryIds)
                ->pluck('id')
                ->each(fn (string $reversalId) => $log->update(self::BATCH, 'journal_entries', $reversalId, 'credit_account_id', $saleCostId));

            $log->recomputeBalances();
            $log->assertTrialBalanceBalanced('move item sale cost to 5050');
        });
    }

    public function down(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('accounting_alignment_log')) {
            return;
        }

        DB::transaction(function (): void {
            $log = app(AlignmentLog::class);
            $log->revert(self::BATCH);
            $log->recomputeBalances();
        });
    }
};
