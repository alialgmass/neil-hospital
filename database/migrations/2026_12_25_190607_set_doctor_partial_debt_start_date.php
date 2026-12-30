<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\Doctor\Services\DoctorClaimsService;

/**
 * Marks when a partial payment started leaving the rest of the case's cost on
 * the doctor. Periods paid out before this moment are closed: their partly
 * collected cases keep the figures they were paid on.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->insertOrIgnore([
            'key' => DoctorClaimsService::PARTIAL_DEBT_START_SETTING,
            'value' => now()->toDateTimeString(),
            'group' => 'accounting',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->where('key', DoctorClaimsService::PARTIAL_DEBT_START_SETTING)->delete();
    }
};
