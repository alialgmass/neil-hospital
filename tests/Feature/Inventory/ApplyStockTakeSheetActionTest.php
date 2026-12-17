<?php

namespace Tests\Feature\Inventory;

use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Models\JournalEntry;
use Modules\Inventory\Actions\ApplyStockTakeSheetAction;
use Modules\Inventory\Enums\ItemUnit;
use Modules\Inventory\Enums\StockMovementType;
use Modules\Inventory\Models\InventoryCategory;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\InventoryProduct;
use Modules\Inventory\Models\StockMovement;
use Modules\Inventory\Models\StockPermit;
use Tests\TestCase;

class ApplyStockTakeSheetActionTest extends TestCase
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
        return app(ApplyStockTakeSheetAction::class)->execute($rows, 'جرد تجريبي');
    }

    public function test_missing_section_becomes_a_category_and_new_item_gets_a_gen_product(): void
    {
        $this->apply([
            ['section' => 'التخدير', 'name' => 'كيتولاك', 'qty' => 25, 'expiry_date' => '2027-11-01', 'notes' => null],
        ]);

        $category = InventoryCategory::where('name', 'التخدير')->sole();
        $product = InventoryProduct::where('name', 'كيتولاك')->sole();
        $line = InventoryItem::where('product_id', $product->id)->sole();

        $this->assertSame($category->id, $product->category_id);
        $this->assertStringStartsWith('GEN-', $product->code);
        $this->assertSame(ItemUnit::Piece, $product->unit);
        $this->assertEquals(25, (float) $line->quantity);
        $this->assertSame('2027-11-01', $line->expiry_date->toDateString());
        $this->assertTrue($line->is_active);

        $movement = StockMovement::sole();
        $this->assertSame(StockMovementType::Surplus, $movement->type);
        $this->assertEquals(25, (float) $movement->qty);
    }

    public function test_existing_product_is_matched_by_normalized_name_and_moved_to_the_sheet_section(): void
    {
        $product = $this->dropProduct(['name' => 'قطرة سانوليفوكس']);
        $line = $this->stockLine($product, 50, 10, ['expiry_date' => '2027-12-01']);

        $this->apply([
            ['section' => 'قطرات وأدوية العيون', 'name' => 'قطره  سانوليفوكس', 'qty' => 199, 'expiry_date' => '2027-12-01', 'notes' => 'ملاحظة'],
        ]);

        $this->assertSame(1, InventoryProduct::where('name', 'like', '%سانوليفوكس%')->count());
        $this->assertSame(InventoryCategory::where('name', 'قطرات وأدوية العيون')->sole()->id, $product->fresh()->category_id);
        $this->assertEquals(199, (float) $line->fresh()->quantity);
        $this->assertSame('ملاحظة', $line->fresh()->notes);
        $this->assertSame(1, InventoryItem::count());
    }

    public function test_items_missing_from_the_sheet_are_zeroed_and_deactivated_but_lenses_are_untouched(): void
    {
        $oldDrop = $this->stockLine($this->dropProduct(['name' => 'صنف قديم']), 4, 25);
        $lensProduct = $this->lensProduct();
        $lens = $this->stockLine($lensProduct, 3, 100, ['power' => 21]);

        $permit = $this->apply([
            ['section' => 'أدوية', 'name' => 'جارامايسين', 'qty' => 28, 'expiry_date' => null, 'notes' => null],
        ]);

        $this->assertNotNull($permit);
        $this->assertStringStartsWith('ADJ-', $permit->permit_no);

        $this->assertEquals(0, (float) $oldDrop->fresh()->quantity);
        $this->assertFalse($oldDrop->fresh()->is_active);

        $this->assertEquals(3, (float) $lens->fresh()->quantity);
        $this->assertTrue($lens->fresh()->is_active);
        $this->assertTrue($lensProduct->fresh()->is_active);

        $this->assertSame(1, StockMovement::where('type', StockMovementType::Shortage)->count());

        // Shortage at cost: 4×25 leaves inventory.
        $this->assertEquals(-100, $this->balance($this->accountId('1051')));
        $this->assertEquals(100, $this->balance($this->accountId('5010')));
    }

    public function test_rows_on_the_same_product_and_expiry_are_summed_and_units_applied(): void
    {
        $this->apply([
            ['section' => 'غرفة العمليات', 'name' => 'صبغة فلورسين', 'qty' => 60, 'unit' => 'ampoule', 'expiry_date' => '2028-07-01', 'notes' => null],
            ['section' => 'غرفة العمليات', 'name' => 'صبغه فلورسين', 'qty' => 5, 'expiry_date' => '2028-07-01', 'notes' => null],
        ]);

        $product = InventoryProduct::sole();
        $this->assertSame(ItemUnit::Ampoule, $product->unit);
        $this->assertEquals(65, (float) InventoryItem::sole()->quantity);
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $this->stockLine($this->dropProduct(['name' => 'صنف قديم']), 4, 25);
        $rows = [
            ['section' => 'الخيوط', 'name' => 'خيط 6/0', 'qty' => 36, 'expiry_date' => '2028-12-01', 'notes' => null],
            ['section' => 'مستلزمات', 'name' => 'بيتادين أزرق', 'qty' => 0, 'expiry_date' => null, 'notes' => null],
        ];

        $this->assertNotNull($this->apply($rows));
        $movements = StockMovement::count();
        $entries = JournalEntry::count();

        $this->assertNull($this->apply($rows));

        $this->assertSame(1, StockPermit::count());
        $this->assertSame($movements, StockMovement::count());
        $this->assertSame($entries, JournalEntry::count());
        $this->assertSame(2, InventoryItem::where('is_active', true)->count());
        $this->assertEquals(36, (float) InventoryItem::where('is_active', true)->sum('quantity'));
    }

    public function test_legacy_item_without_a_product_is_linked_instead_of_duplicated(): void
    {
        $legacy = InventoryItem::create([
            'name' => 'ماركين',
            'code' => 'MRK-1',
            'category' => 'medical',
            'quantity' => 10,
            'unit_cost' => 12,
            'is_active' => true,
        ]);

        $this->apply([
            ['section' => 'غرفة العمليات', 'name' => 'ماركين', 'qty' => 70, 'expiry_date' => null, 'notes' => null],
        ]);

        $product = InventoryProduct::where('name', 'ماركين')->sole();
        $this->assertSame('MRK-1', $product->code);
        $this->assertSame($product->id, $legacy->fresh()->product_id);
        $this->assertEquals(70, (float) $legacy->fresh()->quantity);
        $this->assertSame(1, InventoryItem::count());
    }
}
