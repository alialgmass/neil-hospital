<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Links each treasury row to the 1010 journal entry it mirrors, so the
 * treasury screen is a 1:1 view of the cash account (الخزنة الرئيسية).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('treasury_entries', function (Blueprint $table): void {
            $table->char('journal_entry_id', 26)->nullable()->after('booking_id');
            $table->unique('journal_entry_id', 'treasury_entries_journal_entry_id_unique');
        });
    }

    public function down(): void
    {
        Schema::table('treasury_entries', function (Blueprint $table): void {
            $table->dropUnique('treasury_entries_journal_entry_id_unique');
            $table->dropColumn('journal_entry_id');
        });
    }
};
