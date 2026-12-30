<?php

namespace Tests\Feature\Inventory;

use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Inventory\Models\InventoryCategory;
use Modules\Inventory\Models\InventoryCompany;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\InventoryProduct;
use Modules\Inventory\Models\LensType;
use Tests\TestCase;

class StoreCatalogTest extends TestCase
{
    use RefreshDatabase;
    use StoreTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([AccountsSeeder::class, RolesPermissionsSeeder::class]);
        $this->actingAs(User::factory()->create()->assignRole('admin'));
    }

    public function test_company_codes_are_uppercased_and_unique(): void
    {
        $this->post(route('store.companies.store'), ['code' => 'alc', 'name' => 'ألكون'])->assertSessionHasNoErrors();
        $this->assertTrue(InventoryCompany::where('code', 'ALC')->exists());

        $this->post(route('store.companies.store'), ['code' => 'ALC', 'name' => 'تاني'])->assertSessionHasErrors('code');
    }

    public function test_product_gets_an_auto_code_and_suppliers(): void
    {
        $this->post(route('store.companies.store'), ['code' => 'ALC', 'name' => 'ألكون']);
        $company = InventoryCompany::where('code', 'ALC')->sole();
        $supplier = $this->supplier();

        $this->post(route('store.products.store'), [
            'category_id' => InventoryCategory::where('has_powers', true)->first()->id,
            'company_id' => $company->id,
            'lens_type_id' => LensType::first()->id,
            'name' => 'أكريسوف',
            'is_toric' => true,
            'supplier_ids' => [$supplier->id],
        ])->assertSessionHasNoErrors();

        $product = InventoryProduct::sole();
        $this->assertSame('ALC-0001', $product->code);
        $this->assertTrue($product->is_toric);
        $this->assertTrue($product->suppliers->contains($supplier));
    }

    public function test_company_with_products_cannot_be_deleted(): void
    {
        $product = $this->dropProduct();

        $this->delete(route('store.companies.destroy', $product->company_id))->assertSessionHasErrors('company');
    }

    public function test_estimate_costs_fills_only_missing_purchase_prices(): void
    {
        $missing = $this->dropProduct(['default_price' => 100]);
        $kept = $this->dropProduct(['default_price' => 100, 'default_cost' => 70]);

        $this->post(route('store.products.estimate-costs'), ['discount_percent' => 25])->assertSessionHasNoErrors();

        $this->assertEquals(75, (float) $missing->fresh()->default_cost);
        $this->assertEquals(70, (float) $kept->fresh()->default_cost);
    }

    public function test_settings_manage_categories_and_power_range(): void
    {
        $this->post(route('store.categories.store'), ['name' => 'فيسكو', 'item_category' => 'medical'])->assertSessionHasNoErrors();
        $this->assertTrue(InventoryCategory::where('name', 'فيسكو')->exists());

        $usedCategory = $this->dropProduct()->category;
        $this->delete(route('store.categories.destroy', $usedCategory))->assertSessionHasErrors('category');

        $this->put(route('store.power-range.update'), ['min' => -5, 'max' => 30, 'step' => '0.25'])->assertSessionHasNoErrors();
        $this->put(route('store.power-range.update'), ['min' => 10, 'max' => 5, 'step' => '0.5'])->assertSessionHasErrors('max');
    }

    public function test_backfill_command_links_legacy_items_and_parses_lens_powers(): void
    {
        $lens = InventoryItem::create(['name' => 'عدسة صلبة باور 21.5', 'category' => 'medical', 'quantity' => 3, 'unit_cost' => 100, 'sell_price' => 0, 'is_active' => true]);
        $sameModel = InventoryItem::create(['name' => 'عدسه صلبه 22', 'category' => 'medical', 'quantity' => 1, 'unit_cost' => 100, 'sell_price' => 0, 'is_active' => true]);
        $drop = InventoryItem::create(['name' => 'توبرادكس قطرة', 'code' => 'TBX', 'category' => 'medical', 'quantity' => 4, 'unit_cost' => 50, 'sell_price' => 0, 'is_active' => true]);

        $this->artisan('inventory:backfill-catalog', ['--dry-run' => true])->assertSuccessful();
        $this->assertNull($lens->fresh()->product_id);

        $this->artisan('inventory:backfill-catalog')->assertSuccessful();

        $lens->refresh();
        $this->assertNotNull($lens->product_id);
        $this->assertEquals(21.5, (float) $lens->power);
        $this->assertSame('صلبة', $lens->product->lensType->name);
        $this->assertTrue($lens->product->category->has_powers);
        $this->assertEquals(22, (float) $sameModel->fresh()->power);

        $drop->refresh();
        $this->assertSame('قطرات ومراهم', $drop->product->category->name);
        $this->assertSame('TBX', $drop->product->code);

        $productCount = InventoryProduct::count();
        $this->artisan('inventory:backfill-catalog')->assertSuccessful();
        $this->assertSame($productCount, InventoryProduct::count());
    }
}
