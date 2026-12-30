<?php

namespace Tests\Feature\Inventory;

use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Modules\Accounting\Models\JournalEntry;
use Modules\Inventory\Enums\PurchasePayMethod;
use Modules\Inventory\Enums\StockMovementType;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\PurchaseInvoice;
use Modules\Inventory\Models\StockMovement;
use Tests\TestCase;

class StorePurchaseTest extends TestCase
{
    use RefreshDatabase;
    use StoreTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([AccountsSeeder::class, RolesPermissionsSeeder::class]);
        $this->actingAs(User::factory()->create()->assignRole('admin'));
    }

    private function purchase(array $overrides = []): TestResponse
    {
        return $this->from(route('inventory.index'))->post(route('store.purchases.store'), [
            'invoice_date' => now()->toDateString(),
            'pay_method' => PurchasePayMethod::Credit->value,
            'discount' => 0,
            ...$overrides,
        ]);
    }

    public function test_lens_lines_are_received_per_power_and_merge_on_same_power_and_lot(): void
    {
        $supplier = $this->supplier();
        $lens = $this->lensProduct();

        $this->purchase([
            'supplier_id' => $supplier->id,
            'lines' => [
                ['product_id' => $lens->id, 'power' => 21.5, 'qty' => 2, 'unit_cost' => 100, 'lot_no' => 'L1', 'expiry_date' => '2028-10-01'],
                ['product_id' => $lens->id, 'power' => 22, 'qty' => 1, 'unit_cost' => 100, 'lot_no' => 'L1', 'expiry_date' => '2028-10-01'],
            ],
        ])->assertSessionHasNoErrors();

        $this->purchase([
            'supplier_id' => $supplier->id,
            'lines' => [['product_id' => $lens->id, 'power' => 21.5, 'qty' => 3, 'unit_cost' => 100, 'lot_no' => 'L1', 'expiry_date' => '2028-10-01']],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $lines = InventoryItem::where('product_id', $lens->id)->orderBy('power')->get();
        $this->assertCount(2, $lines);
        $this->assertEquals(5, (float) $lines[0]->quantity);
        $this->assertEquals(21.5, (float) $lines[0]->power);
        $this->assertStringContainsString('+21.50', $lines[0]->name);
        $this->assertEquals(1, (float) $lines[1]->quantity);
        $this->assertSame(3, StockMovement::where('type', StockMovementType::Purchase)->count());
    }

    public function test_pay_method_selects_the_credited_account(): void
    {
        $supplier = $this->supplier();
        $drop = $this->dropProduct();

        foreach ([PurchasePayMethod::Cash, PurchasePayMethod::Bank, PurchasePayMethod::Credit] as $method) {
            $this->purchase([
                'supplier_id' => $supplier->id,
                'pay_method' => $method->value,
                'lines' => [['product_id' => $drop->id, 'qty' => 10, 'unit_cost' => 50]],
            ])->assertSessionHasNoErrors();
        }

        $entries = JournalEntry::where('source', 'purchase')->orderBy('created_at')->get();
        $this->assertCount(3, $entries);
        $this->assertSame($this->accountId('1010'), $entries[0]->credit_account_id);
        $this->assertSame($this->accountId('1020'), $entries[1]->credit_account_id);
        $this->assertSame($supplier->fresh()->payable_account_id, $entries[2]->credit_account_id);
        $this->assertEquals(500, (float) $supplier->fresh()->balance);
        $this->assertEquals(1500, $this->balance($this->accountId('1051')));
    }

    public function test_discount_is_spread_onto_stock_cost(): void
    {
        $supplier = $this->supplier();
        $drop = $this->dropProduct();

        $this->purchase([
            'supplier_id' => $supplier->id,
            'discount' => 100,
            'lines' => [['product_id' => $drop->id, 'qty' => 10, 'unit_cost' => 100, 'sell_price' => 150]],
        ])->assertSessionHasNoErrors();

        $invoice = PurchaseInvoice::sole();
        $line = InventoryItem::where('product_id', $drop->id)->sole();

        $this->assertEquals(900, (float) $invoice->total);
        $this->assertEquals(90, (float) $line->unit_cost);
        $this->assertEquals(150, (float) $line->sell_price);
        $this->assertEquals(100, (float) $drop->fresh()->default_cost);
        $this->assertTrue($drop->fresh()->suppliers->contains($supplier));
        $this->assertEquals(900, $this->balance($this->accountId('1051')));
    }

    public function test_cancelling_is_blocked_once_stock_was_issued(): void
    {
        $supplier = $this->supplier();
        $drop = $this->dropProduct();

        $this->purchase([
            'supplier_id' => $supplier->id,
            'lines' => [['product_id' => $drop->id, 'qty' => 2, 'unit_cost' => 10]],
        ]);

        $line = InventoryItem::where('product_id', $drop->id)->sole();
        $this->post(route('store.issues.store'), ['item_id' => $line->id, 'qty' => 1, 'department' => 'clinic'])->assertSessionHasNoErrors();

        $this->delete(route('purchases.destroy', PurchaseInvoice::sole()->id))->assertSessionHasErrors('items');
    }

    public function test_cancelling_reverses_stock_and_logs_movement(): void
    {
        $supplier = $this->supplier();
        $drop = $this->dropProduct();

        $this->purchase([
            'supplier_id' => $supplier->id,
            'lines' => [['product_id' => $drop->id, 'qty' => 2, 'unit_cost' => 10]],
        ]);

        $this->delete(route('purchases.destroy', PurchaseInvoice::sole()->id))->assertSessionHasNoErrors();

        $this->assertEquals(0, (float) InventoryItem::where('product_id', $drop->id)->sole()->quantity);
        $this->assertSame(1, StockMovement::where('type', StockMovementType::PurchaseCancel)->count());
        $this->assertEquals(0, $this->balance($this->accountId('1051')));
    }

    public function test_purchase_requires_supplier_and_lines(): void
    {
        $this->purchase(['lines' => []])->assertSessionHasErrors(['supplier_id', 'lines']);
    }
}
