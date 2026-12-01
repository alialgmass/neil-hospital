<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Doctor\Actions\SyncBookingDoctorDuesAction;

/**
 * The development-fund fee comes off the collected amount BEFORE the doctor's
 * share is computed (it is still carved out of revenue into 2080). Re-align
 * every doctor's posted dues with that rule.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sync = app(SyncBookingDoctorDuesAction::class);

        foreach (DB::table('doctors')->pluck('id') as $doctorId) {
            try {
                DB::transaction(fn () => $sync->resyncForDoctor($doctorId));
            } catch (Throwable $e) {
                Log::warning("dev fund netting: doctor dues for {$doctorId} failed — {$e->getMessage()}");
            }
        }
    }

    public function down(): void
    {
        // Data repair — nothing to roll back.
    }
};
