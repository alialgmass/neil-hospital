<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

/**
 * Data repair: cancelling or deleting a booking never released the debt its
 * creation had put on the doctor (an unpaid cash booking books its cost as
 * doctor debt), so doctors carried debt for cases that no longer exist.
 * `bookings:resync-accounting` now releases the debt of cancelled bookings
 * and of deleted ones; it is idempotent, so re-running posts nothing new.
 */
return new class extends Migration
{
    public function up(): void
    {
        Artisan::call('bookings:resync-accounting');

        Log::info('bookings:resync-accounting (cancelled / deleted bookings debt)', ['output' => Artisan::output()]);
    }

    public function down(): void
    {
        // A ledger repair — the reversals it posted are themselves the audit trail.
    }
};
