<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * request_id: one id per opened pay form, unique — a double-submitted form
 * records the payout once.
 * deleted_at: a cancelled payout is reversed (journal + treasury) and kept
 * as history instead of being removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dr_payments', function (Blueprint $table) {
            if (! Schema::hasColumn('dr_payments', 'request_id')) {
                $table->string('request_id', 64)->nullable()->unique('dr_payments_request_id_unique');
            }

            if (! Schema::hasColumn('dr_payments', 'deleted_at')) {
                $table->softDeletes();
                $table->foreignId('cancelled_by')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('dr_payments', function (Blueprint $table) {
            $table->dropUnique('dr_payments_request_id_unique');
            $table->dropColumn(['request_id', 'deleted_at', 'cancelled_by']);
        });
    }
};
