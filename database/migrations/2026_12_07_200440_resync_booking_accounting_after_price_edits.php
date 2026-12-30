<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

/**
 * Data repair: bookings whose price was edited before an edit re-synced the
 * ledger carry revenue, doctor's dues and doctor's debt computed on their old
 * amounts. `bookings:resync-accounting` re-aligns every booking with its
 * current price / collected amount; it is idempotent, so re-running this
 * migration posts nothing new. Preview first with
 * `php artisan bookings:resync-accounting --dry-run`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Artisan::call('bookings:resync-accounting');

        Log::info('bookings:resync-accounting (migration)', ['output' => Artisan::output()]);
    }

    public function down(): void
    {
        // A ledger repair — the reversals it posted are themselves the audit trail.
    }
};
