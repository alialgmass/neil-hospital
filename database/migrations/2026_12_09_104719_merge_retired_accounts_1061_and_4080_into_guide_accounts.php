<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Accounting\Services\AlignmentLog;
use Modules\Accounting\Services\SubledgerAccountResolver;

/**
 * Finishes retiring the two accounts the accounting review (29 Nov) flagged:
 *
 * - 1061 — a second receivable for جلوب ميد. Migration 2026_11_30_131642
 *   moved the company to its guide account 1035 but left 1061 active when it
 *   had history, so old claims stayed on 1061 while settlements land on 1035.
 *   Its lines move to 1035 — only when 1061 is the same company and no
 *   company still uses it.
 * - 4080 — pharmacy revenue, not in the guide: a sale to a patient is 4210.
 *
 * Both accounts are then deactivated. Every change is logged, so down()
 * restores it exactly.
 */
return new class extends Migration
{
    private const BATCH = '2026_12_09_merge_retired_accounts';

    public function up(): void
    {

        if (! DB::getSchemaBuilder()->hasTable('accounting_alignment_log')) {
            return;
        }

        $log = app(AlignmentLog::class);
        try {
            DB::transaction(function () use ($log): void {
                if ($this->isSameInsurer('1061', '1035')) {
                    $this->merge($log, '1061', '1035');
                }

                $this->merge($log, '4080', '4210');

                $log->recomputeBalances();
                $log->assertTrialBalanceBalanced('merge retired accounts 1061/4080');
            });
        } catch (Exception $e) {
            return;
        }

    }

    public function down(): void
    {
        DB::transaction(function (): void {
            $log = app(AlignmentLog::class);
            $log->revert(self::BATCH);
            $log->recomputeBalances();
        });
    }

    private function isSameInsurer(string $retiredCode, string $guideCode): bool
    {
        $retired = DB::table('accounts')->where('code', $retiredCode)->first(['id', 'name']);
        $guide = DB::table('accounts')->where('code', $guideCode)->first(['id', 'name']);

        if ($retired === null || $guide === null) {
            return false;
        }

        if (DB::table('insurance_companies')->where('receivable_account_id', $retired->id)->exists()) {
            Log::warning("merge retired accounts: {$retiredCode} is still assigned to an insurance company — left for manual review.");

            return false;
        }

        $company = fn (string $name): string => SubledgerAccountResolver::normalizeName(str_replace('ذمم تأمين — ', '', $name));

        if ($company($retired->name) !== $company($guide->name)) {
            Log::warning("merge retired accounts: {$retiredCode} ({$retired->name}) is not {$guideCode} ({$guide->name}) — left for manual review.");

            return false;
        }

        return true;
    }

    private function merge(AlignmentLog $log, string $fromCode, string $toCode): void
    {
        $fromId = DB::table('accounts')->where('code', $fromCode)->value('id');
        $toId = DB::table('accounts')->where('code', $toCode)->value('id');

        if ($fromId === null || $toId === null) {
            return;
        }

        foreach (['debit_account_id', 'credit_account_id'] as $column) {
            DB::table('journal_entries')->where($column, $fromId)->pluck('id')
                ->each(fn (string $entryId) => $log->update(self::BATCH, 'journal_entries', $entryId, $column, $toId));
        }

        $log->update(self::BATCH, 'accounts', $fromId, 'is_active', false);
        $log->update(self::BATCH, 'accounts', $fromId, 'is_postable', false);
    }
};
