<?php

namespace Tests\Feature\Inventory;

use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StorePermissionsTest extends TestCase
{
    use RefreshDatabase;
    use StoreTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([AccountsSeeder::class, RolesPermissionsSeeder::class]);
    }

    /** A keeper who may only view stock and issue it (the prototype's أمين مخزن). */
    private function issueOnlyKeeper(): User
    {
        return User::factory()->create()->givePermissionTo(['inventory.view', 'stock_issue.write']);
    }

    public function test_issue_only_keeper_cannot_post_finance_or_edit_catalog(): void
    {
        $this->actingAs($this->issueOnlyKeeper());
        $product = $this->dropProduct();
        $supplier = $this->supplier();

        $this->post(route('store.purchases.store'), [
            'supplier_id' => $supplier->id,
            'invoice_date' => now()->toDateString(),
            'pay_method' => 'cash',
            'lines' => [['product_id' => $product->id, 'qty' => 1, 'unit_cost' => 1]],
        ])->assertForbidden();

        $this->post(route('store.opening.store'), ['product_id' => $product->id, 'lines' => [['qty' => 1]]])->assertForbidden();
        $this->post(route('store.companies.store'), ['code' => 'X', 'name' => 'x'])->assertForbidden();
        $this->post(route('store.categories.store'), ['name' => 'x', 'item_category' => 'medical'])->assertForbidden();
        $this->post(route('store.returns.store'), [])->assertForbidden();
        $this->post(route('store.exchanges.store'), [])->assertForbidden();
    }

    public function test_issue_only_keeper_can_issue_and_never_receives_costs(): void
    {
        $this->withoutVite();
        $this->actingAs($this->issueOnlyKeeper());
        $line = $this->stockLine($this->dropProduct(), 3, 10);

        $this->post(route('store.issues.store'), ['item_id' => $line->id, 'qty' => 1])->assertSessionHasNoErrors();
        $this->assertEquals(2, (float) $line->fresh()->quantity);

        $this->get(route('inventory.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('canSeeCosts', false)
                ->reloadOnly(['invoices', 'journal', 'supplierList', 'returns'], fn ($reload) => $reload
                    ->where('invoices', null)
                    ->where('journal', null)
                    ->where('supplierList', null)
                    ->where('returns', null)));
    }

    public function test_store_keeper_role_gets_the_new_store_permissions(): void
    {
        $keeper = User::factory()->create()->assignRole('store_keeper');

        $this->assertTrue($keeper->can('inventory.costs.view'));
        $this->assertTrue($keeper->can('lens_exchange.create'));
        $this->assertTrue($keeper->can('supplier_returns.create'));
    }
}
