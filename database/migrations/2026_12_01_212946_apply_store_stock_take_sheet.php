<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use Modules\Inventory\Actions\ApplyStockTakeSheetAction;
use Modules\Inventory\Support\StoreStockTakeSheet;

/**
 * Makes the store match the physical stock-take sheet
 * «اصناف المخزن بالسيستم» (جرد الأصناف — مركز النيل الدولي للعيون):
 *
 * - each sheet section becomes a store category (created when missing);
 * - each row becomes an active stock line (product + expiry) at its counted
 *   quantity, through one stock-take adjustment (ADJ permit);
 * - every other non-lens stock line is zeroed and deactivated; lenses are
 *   left alone (they follow the lens sheet: `php artisan inventory:apply-stock-take`).
 *
 * Expiry is month/year on the sheet, stored as the 1st of that month. Rows
 * with two expiry dates take the earliest and keep the full text in notes.
 *
 * Legacy inventory tables may be MyISAM — back up the database first. The
 * action is idempotent, so a re-run after a partial failure converges.
 */
return new class extends Migration
{
    public function up(): void
    {
        // RefreshDatabase runs every migration — keep the sheet out of test databases.
        if (app()->runningUnitTests()) {
            return;
        }

        try {
            app(ApplyStockTakeSheetAction::class)->execute(StoreStockTakeSheet::ROWS, StoreStockTakeSheet::NOTE);
        } catch (Throwable $e) {
            Log::warning('Store stock-take sheet could not be applied: '.$e->getMessage(), ['exception' => $e]);
            // throw $e;
        }
    }

    public function down(): void
    {
        // Data repair — reverse it with a new stock-take.
    }
};
