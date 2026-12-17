<?php

namespace Tests\Feature\Inventory;

use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\StockPermit;
use Modules\Inventory\Support\LensStockTakeSheet;
use Modules\Inventory\Support\StoreStockTakeSheet;
use Tests\TestCase;

class ApplyStockTakeSheetsCommandTest extends TestCase
{
    use RefreshDatabase;
    use StoreTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AccountsSeeder::class);
    }

    private function onHandQuantity(bool $lenses): float
    {
        $hasPowers = fn ($query) => $query->where('has_powers', true);

        return (float) InventoryItem::query()
            ->where('is_active', true)
            ->when(
                $lenses,
                fn ($query) => $query->whereHas('product.category', $hasPowers),
                fn ($query) => $query->whereDoesntHave('product.category', $hasPowers),
            )
            ->sum('quantity');
    }

    public function test_dry_run_writes_nothing(): void
    {
        $line = $this->stockLine($this->lensProduct(['name' => 'عدسة لينة']), 3, 350, ['power' => 21]);

        $this->artisan('inventory:apply-stock-take', ['--dry-run' => true])
            ->expectsOutputToContain('[dry run] Nothing was written.')
            ->assertSuccessful();

        $this->assertSame(0, StockPermit::count());
        $this->assertSame(1, InventoryItem::count());
        $this->assertEquals(3, (float) $line->fresh()->quantity);
    }

    public function test_declining_the_confirmation_writes_nothing(): void
    {
        $this->artisan('inventory:apply-stock-take')
            ->expectsConfirmation('Back up the database first. Apply the sheets now?', 'no')
            ->assertFailed();

        $this->assertSame(0, StockPermit::count());
    }

    public function test_force_makes_the_stock_match_both_sheets_and_a_rerun_changes_nothing(): void
    {
        $oldLens = $this->stockLine($this->lensProduct(['name' => 'عدسة لينة']), 3, 350, ['power' => 21]);
        $oldDrop = $this->stockLine($this->dropProduct(['name' => 'صنف قديم']), 4, 25);

        $this->artisan('inventory:apply-stock-take', ['--force' => true])
            ->expectsOutputToContain('Store sheet: applied')
            ->expectsOutputToContain('Lens sheet: applied')
            ->assertSuccessful();

        $this->assertEquals(collect(LensStockTakeSheet::ROWS)->sum('qty'), $this->onHandQuantity(lenses: true));
        $this->assertEquals(collect(StoreStockTakeSheet::ROWS)->sum('qty'), $this->onHandQuantity(lenses: false));
        $this->assertEquals(0, (float) $oldLens->fresh()->quantity);
        $this->assertEquals(0, (float) $oldDrop->fresh()->quantity);

        $permits = StockPermit::count();

        $this->artisan('inventory:apply-stock-take', ['--force' => true])
            ->expectsOutputToContain('Store sheet: already matching')
            ->expectsOutputToContain('Lens sheet: already matching')
            ->assertSuccessful();

        $this->assertSame($permits, StockPermit::count());
    }

    public function test_lenses_only_leaves_other_stock_alone(): void
    {
        $drop = $this->stockLine($this->dropProduct(), 7, 10);

        $this->artisan('inventory:apply-stock-take', ['--sheet' => 'lenses', '--force' => true])
            ->assertSuccessful();

        $this->assertEquals(7, (float) $drop->fresh()->quantity);
        $this->assertEquals(collect(LensStockTakeSheet::ROWS)->sum('qty'), $this->onHandQuantity(lenses: true));
    }

    public function test_an_unknown_sheet_option_is_rejected(): void
    {
        $this->artisan('inventory:apply-stock-take', ['--sheet' => 'other'])->assertExitCode(2);
    }
}
