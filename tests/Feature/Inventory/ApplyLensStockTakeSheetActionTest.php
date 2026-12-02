<?php

namespace Tests\Feature\Inventory;

use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Models\JournalEntry;
use Modules\Inventory\Actions\ApplyLensStockTakeSheetAction;
use Modules\Inventory\Enums\StockMovementType;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\InventoryProduct;
use Modules\Inventory\Models\LensType;
use Modules\Inventory\Models\StockMovement;
use Modules\Inventory\Models\StockPermit;
use Tests\TestCase;

class ApplyLensStockTakeSheetActionTest extends TestCase
{
    use RefreshDatabase;
    use StoreTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AccountsSeeder::class);
    }

    private function apply(array $rows): ?StockPermit
    {
        return app(ApplyLensStockTakeSheetAction::class)->execute($rows, 'جرد عدسات تجريبي');
    }

    private function lensTypeId(string $name): string
    {
        return LensType::where('name', $name)->firstOrFail()->id;
    }

    public function test_row_lands_on_the_brand_product_priced_at_the_lens_type_average(): void
    {
        $generic = $this->lensProduct(['name' => 'عدسة لينة']);
        $this->stockLine($generic, 2, 300, ['power' => 5, 'sell_price' => 700]);
        $this->stockLine($generic, 1, 400, ['power' => 6, 'sell_price' => 700]);
        $brand = $this->lensProduct(['name' => 'اكرى فولد']);

        $this->apply([
            ['lens_type' => 'لينة', 'brand' => 'اكري فولد', 'power' => 4, 'qty' => 5, 'expiry_date' => '2029-05-01'],
        ]);

        $line = InventoryItem::where('product_id', $brand->id)->sole();
        $this->assertEquals(4, (float) $line->power);
        $this->assertEquals(5, (float) $line->quantity);
        $this->assertSame('2029-05-01', $line->expiry_date->toDateString());
        $this->assertEquals(350, (float) $line->unit_cost);
        $this->assertEquals(700, (float) $line->sell_price);
        $this->assertTrue($line->is_active);
        $this->assertSame(1, InventoryProduct::where('name', 'like', '%فولد%')->count());
    }

    public function test_alias_brand_reuses_the_active_product_not_the_inactive_duplicate(): void
    {
        $inactive = $this->lensProduct(['name' => 'اكيوفليكس', 'is_active' => false]);
        $active = $this->lensProduct(['name' => 'اوكيوفليكس']);

        $this->apply([
            ['lens_type' => 'لينة', 'brand' => 'اوكيو فلكس', 'power' => 6, 'qty' => 1, 'expiry_date' => '2027-12-01'],
        ]);

        $this->assertSame(1, InventoryItem::where('product_id', $active->id)->count());
        $this->assertSame(0, InventoryItem::where('product_id', $inactive->id)->count());
        $this->assertFalse($inactive->fresh()->is_active);
    }

    public function test_unknown_brand_creates_a_product_under_the_sheet_lens_type(): void
    {
        $this->apply([
            ['lens_type' => 'إيرس كلو', 'brand' => 'فريدوم', 'power' => 10, 'qty' => 8, 'expiry_date' => '2030-02-01'],
        ]);

        $product = InventoryProduct::where('name', 'فريدوم')->sole();
        $this->assertSame($this->lensTypeId('أيرس كلو'), $product->lens_type_id);
        $this->assertTrue($product->hasPowers());
        $this->assertStringStartsWith('GEN-', $product->code);
        $this->assertEquals(8, (float) InventoryItem::where('product_id', $product->id)->sole()->quantity);
    }

    public function test_lens_lines_missing_from_the_sheet_are_zeroed_and_hidden_but_other_stock_is_untouched(): void
    {
        $generic = $this->lensProduct(['name' => 'عدسة لينة']);
        $softLine = $this->stockLine($generic, 3, 350, ['power' => 21]);
        $rigid = $this->lensProduct(['name' => 'عدسة صلبة', 'lens_type_id' => $this->lensTypeId('صلبة')]);
        $rigidLine = $this->stockLine($rigid, 2, 200, ['power' => 12]);
        $drop = $this->stockLine($this->dropProduct(), 7, 10);

        $permit = $this->apply([
            ['lens_type' => 'لينة', 'brand' => 'اوبتيما', 'power' => 3, 'qty' => 6, 'expiry_date' => '2027-05-01'],
        ]);

        $this->assertStringStartsWith('ADJ-', $permit->permit_no);

        foreach ([$softLine, $rigidLine] as $line) {
            $this->assertEquals(0, (float) $line->fresh()->quantity);
            $this->assertFalse($line->fresh()->is_active);
        }

        $this->assertFalse($generic->fresh()->is_active);
        $this->assertFalse($rigid->fresh()->is_active);
        $this->assertSame(2, StockMovement::where('type', StockMovementType::Shortage)->count());
        $this->assertSame(1, StockMovement::where('type', StockMovementType::Surplus)->count());

        $this->assertEquals(7, (float) $drop->fresh()->quantity);
        $this->assertTrue($drop->fresh()->is_active);
    }

    public function test_duplicate_rows_are_summed_and_zero_rows_create_nothing(): void
    {
        $this->apply([
            ['lens_type' => 'لينة', 'brand' => 'اكري فولد', 'power' => 4, 'qty' => 5, 'expiry_date' => '2029-05-01'],
            ['lens_type' => 'لينة', 'brand' => 'اكري فولد', 'power' => 4, 'qty' => 1, 'expiry_date' => '2029-05-01'],
            ['lens_type' => 'أرتيزان', 'brand' => 'اوبتيما', 'power' => -3, 'qty' => 0, 'expiry_date' => null],
        ]);

        $this->assertEquals(6, (float) InventoryItem::sole()->quantity);
        $this->assertSame(0, InventoryProduct::where('lens_type_id', $this->lensTypeId('أرتيزان'))->count());
    }

    public function test_sheet_type_is_matched_after_normalization_and_a_missing_type_is_created(): void
    {
        LensType::create(['name' => 'اماميه', 'code' => 'ANT']);

        $this->apply([
            ['lens_type' => 'أمامية', 'brand' => 'بايو فيجن', 'power' => 11, 'qty' => 1, 'expiry_date' => '2029-06-01'],
            ['lens_type' => 'نوع جديد', 'brand' => 'جلوفو', 'power' => 2, 'qty' => 3, 'expiry_date' => null],
        ]);

        $this->assertSame(1, LensType::where('name', 'like', '%مامي%')->count());
        $this->assertSame($this->lensTypeId('اماميه'), InventoryProduct::where('name', 'بايو فيجن')->sole()->lens_type_id);
        $this->assertSame($this->lensTypeId('نوع جديد'), InventoryProduct::where('name', 'جلوفو')->sole()->lens_type_id);
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $this->stockLine($this->lensProduct(['name' => 'عدسة لينة']), 3, 350, ['power' => 21]);
        $rows = [
            ['lens_type' => 'لينة', 'brand' => 'اكري فولد', 'power' => 0, 'qty' => 5, 'expiry_date' => '2029-07-01'],
            ['lens_type' => 'أمريكي', 'brand' => 'راينر', 'power' => 10.5, 'qty' => 2, 'expiry_date' => '2027-12-01'],
        ];

        $this->assertNotNull($this->apply($rows));
        $movements = StockMovement::count();
        $entries = JournalEntry::count();
        $products = InventoryProduct::count();

        $this->assertNull($this->apply($rows));

        $this->assertSame(1, StockPermit::count());
        $this->assertSame($movements, StockMovement::count());
        $this->assertSame($entries, JournalEntry::count());
        $this->assertSame($products, InventoryProduct::count());
        $this->assertSame(2, InventoryItem::where('is_active', true)->count());
        $this->assertEquals(7, (float) InventoryItem::where('is_active', true)->sum('quantity'));
    }
}
