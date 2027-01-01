<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 5050 — تكلفة مستلزمات مباعة للمرضى. The cost of an item sold to a patient
 * (a lens, a drug) is the match of revenue 4210, not a surgery supply, so it
 * gets its own account under 5000 instead of landing on 5010.
 */
return new class extends Migration
{
    private const CODE = '5050';

    public function up(): void
    {
        if (DB::table('accounts')->where('code', self::CODE)->exists()) {
            return;
        }

        DB::table('accounts')->insert([
            'id' => (string) Str::ulid(),
            'code' => self::CODE,
            'name' => 'تكلفة مستلزمات مباعة للمرضى',
            'group' => 'expenses',
            'nature' => 'debit',
            'parent_id' => DB::table('accounts')->where('code', '5000')->value('id'),
            'balance' => 0,
            'is_active' => true,
            'is_postable' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Removes 5050 only while nothing has been posted to it.
     */
    public function down(): void
    {
        $accountId = DB::table('accounts')->where('code', self::CODE)->value('id');

        if ($accountId === null) {
            return;
        }

        $hasLines = DB::table('journal_entries')
            ->where('debit_account_id', $accountId)
            ->orWhere('credit_account_id', $accountId)
            ->exists();

        if (! $hasLines) {
            DB::table('accounts')->where('id', $accountId)->delete();
        }
    }
};
