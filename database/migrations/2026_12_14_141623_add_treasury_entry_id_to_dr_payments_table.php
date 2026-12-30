<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Links a doctor payout to the treasury payment voucher it came from: a
 * voucher posted against a doctor's payable account is taken off the
 * doctor's dues, and is cancelled only from the treasury screen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dr_payments', function (Blueprint $table): void {
            $table->char('treasury_entry_id', 26)->nullable()->after('request_id');
            $table->index('treasury_entry_id', 'dr_payments_treasury_entry_id_index');
        });
    }

    public function down(): void
    {
        Schema::table('dr_payments', function (Blueprint $table): void {
            $table->dropIndex('dr_payments_treasury_entry_id_index');
            $table->dropColumn('treasury_entry_id');
        });
    }
};
