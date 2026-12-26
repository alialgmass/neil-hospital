<?php

namespace Tests\Feature\Inventory;

use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Models\JournalEntry;
use Modules\Inventory\Enums\StockMovementType;
use Modules\Inventory\Enums\SupplierType;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\LensExchange;
use Modules\Inventory\Models\StockMovement;
use Modules\Inventory\Models\StockPermit;
use Modules\Inventory\Models\Supplier;
use Modules\Inventory\Models\SupplierReturn;
use Tests\TestCase;

class StoreStockFlowsTest extends TestCase
{
    use RefreshDatabase;
    use StoreTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([AccountsSeeder::class, RolesPermissionsSeeder::class]);
        $this->actingAs(User::factory()->create()->assignRole('admin'));
    }

    public function test_lens_issue_requires_a_patient_name(): void
    {
        $line = $this->stockLine($this->lensProduct(), 2, 100, ['power' => 21]);

        $this->post(route('store.issues.store'), ['item_id' => $line->id, 'qty' => 1, 'department' => 'surgery'])
            ->assertSessionHasErrors('patient_name');

        $this->assertEquals(2, (float) $line->fresh()->quantity);
    }

    public function test_issue_records_patient_movement_and_cost_entry(): void
    {
        $line = $this->stockLine($this->lensProduct(), 2, 100, ['power' => 21]);

        $this->post(route('store.issues.store'), [
            'item_id' => $line->id,
            'qty' => 1,
            'department' => 'surgery',
            'patient_name' => 'محمد علي',
            'file_no' => 'F-12',
            'eye' => 'OD',
        ])->assertSessionHasNoErrors();

        $this->assertEquals(1, (float) $line->fresh()->quantity);
        $permit = StockPermit::sole();
        $this->assertSame('محمد علي', $permit->patient_name);

        $movement = StockMovement::sole();
        $this->assertSame(StockMovementType::Issue, $movement->type);
        $this->assertEquals(-1, (float) $movement->qty);
        $this->assertSame('F-12', $movement->file_no);

        $this->assertEquals(-100, $this->balance($this->accountId('1051')));
    }

    public function test_issue_cannot_exceed_balance(): void
    {
        $line = $this->stockLine($this->dropProduct(), 1, 10);

        $this->post(route('store.issues.store'), ['item_id' => $line->id, 'qty' => 5])->assertSessionHasErrors('items');
    }

    public function test_supplier_return_settles_against_payable_or_cash(): void
    {
        $supplier = $this->supplier(['balance' => 1000]);
        $line = $this->stockLine($this->dropProduct(), 10, 20, ['supplier_id' => $supplier->id]);

        $this->post(route('store.returns.store'), [
            'supplier_id' => $supplier->id,
            'return_date' => now()->toDateString(),
            'reason' => 'near_expiry',
            'settlement' => 'payable',
            'lines' => [['item_id' => $line->id, 'qty' => 3]],
        ])->assertSessionHasNoErrors();

        $return = SupplierReturn::sole();
        $this->assertEquals(60, (float) $return->total);
        $this->assertEquals(7, (float) $line->fresh()->quantity);
        $this->assertEquals(940, (float) $supplier->fresh()->balance);

        $entry = JournalEntry::where('source', 'purchase_return')->sole();
        $this->assertSame($supplier->fresh()->payable_account_id, $entry->debit_account_id);
        $this->assertSame($this->accountId('1051'), $entry->credit_account_id);

        $this->post(route('store.returns.store'), [
            'supplier_id' => $supplier->id,
            'return_date' => now()->toDateString(),
            'reason' => 'defect',
            'settlement' => 'cash',
            'lines' => [['item_id' => $line->id, 'qty' => 1]],
        ])->assertSessionHasNoErrors();

        $this->assertSame($this->accountId('1010'), JournalEntry::where('source', 'purchase_return')->latest('id')->get()->firstWhere('amount', 20)->debit_account_id);
        $this->assertEquals(940, (float) $supplier->fresh()->balance);
    }

    public function test_supplier_return_cannot_exceed_stock(): void
    {
        $supplier = $this->supplier();
        $line = $this->stockLine($this->dropProduct(), 1, 20);

        $this->post(route('store.returns.store'), [
            'supplier_id' => $supplier->id,
            'return_date' => now()->toDateString(),
            'reason' => 'defect',
            'settlement' => 'payable',
            'lines' => [['item_id' => $line->id, 'qty' => 2]],
        ])->assertSessionHasErrors('lines');

        $this->assertSame(0, SupplierReturn::count());
    }

    public function test_lens_exchange_moves_stock_and_party_balance(): void
    {
        $this->post(route('store.exchange-parties.store'), ['name' => 'مستشفى الرمد'])->assertSessionHasNoErrors();
        $party = Supplier::where('type', SupplierType::LensExchangeParty->value)->sole();

        $lens = $this->lensProduct();
        $given = $this->stockLine($lens, 3, 100, ['power' => 20]);

        $this->post(route('store.exchanges.store'), [
            'supplier_id' => $party->id,
            'exchange_date' => now()->toDateString(),
            'out' => [['item_id' => $given->id, 'qty' => 2]],
            'in' => [['product_id' => $lens->id, 'power' => 24, 'qty' => 1, 'unit_cost' => 120]],
        ])->assertSessionHasNoErrors();

        $exchange = LensExchange::sole();
        $this->assertEquals(200, (float) $exchange->out_value);
        $this->assertEquals(120, (float) $exchange->in_value);
        $this->assertEquals(1, (float) $given->fresh()->quantity);
        $this->assertEquals(1, (float) InventoryItem::where('product_id', $lens->id)->where('power', 24)->sole()->quantity);

        // They now owe us 80: the party sub-ledger has a net debit of 80.
        $this->assertEquals(-80, (float) $party->fresh()->balance);
        $this->assertEquals(80, $this->balance($party->fresh()->payable_account_id));
        $this->assertEquals(-80, $this->balance($this->accountId('1051')));
    }

    public function test_exchange_requires_an_exchange_party(): void
    {
        $supplier = $this->supplier();
        $line = $this->stockLine($this->lensProduct(), 1, 100, ['power' => 20]);

        $this->post(route('store.exchanges.store'), [
            'supplier_id' => $supplier->id,
            'exchange_date' => now()->toDateString(),
            'out' => [['item_id' => $line->id, 'qty' => 1]],
        ])->assertSessionHasErrors('supplier_id');
    }

    public function test_opening_stock_posts_against_retained_earnings(): void
    {
        $lens = $this->lensProduct();

        $this->post(route('store.opening.store'), [
            'product_id' => $lens->id,
            'unit_cost' => 50,
            'expiry_date' => '2029-01-01',
            'lines' => [['power' => 20, 'qty' => 2], ['power' => 20.5, 'qty' => 1]],
        ])->assertSessionHasNoErrors();

        $this->assertSame(2, InventoryItem::where('product_id', $lens->id)->count());
        $this->assertEquals(150, $this->balance($this->accountId('1051')));
        $this->assertEquals(-150, $this->balance($this->accountId('3020')));
        $this->assertSame(2, StockMovement::where('type', StockMovementType::Opening)->count());
    }

    public function test_adjustments_post_surplus_shortage_and_department_return(): void
    {
        $line = $this->stockLine($this->dropProduct(), 5, 10);

        $this->post(route('store.items.adjust', $line), ['kind' => 'surplus', 'qty' => 2])->assertSessionHasNoErrors();
        $this->post(route('store.items.adjust', $line), ['kind' => 'shortage', 'qty' => 1, 'note' => 'كسر'])->assertSessionHasNoErrors();
        $this->post(route('store.items.adjust', $line), ['kind' => 'dept_return', 'qty' => 1, 'department' => 'clinic'])->assertSessionHasNoErrors();
        $this->post(route('store.items.adjust', $line), ['kind' => 'shortage', 'qty' => 50])->assertSessionHasErrors('qty');

        $this->assertEquals(7, (float) $line->fresh()->quantity);
        $this->assertEquals(-20 + 10, $this->balance($this->accountId('5010')), 'surplus 20 lowers cost, shortage 10 raises it');
        $this->assertEquals(20, $this->balance($this->accountId('1051')));
        $this->assertSame(3, StockMovement::count());
    }

    public function test_store_page_renders_with_lazy_tabs(): void
    {
        $this->withoutVite();
        $lens = $this->lensProduct();
        $this->stockLine($lens, 2, 100, ['power' => 21]);

        $this->get(route('inventory.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('inventory/Store')
                ->has('kpis')
                ->has('products', 1)
                ->has('stock.data', 1)
                ->missing('powerMap')
                ->reloadOnly('powerMap', fn ($reload) => $reload->where('powerMap.rows.0.total', 2)->where('powerMap.powers', [21])));
    }

    public function test_available_lines_are_earliest_expiry_first(): void
    {
        $lens = $this->lensProduct();
        $late = $this->stockLine($lens, 1, 100, ['power' => 21, 'expiry_date' => '2030-01-01']);
        $early = $this->stockLine($lens, 1, 100, ['power' => 21, 'expiry_date' => '2027-01-01', 'sell_price' => 250]);

        $this->getJson(route('store.products.lines', $lens))
            ->assertOk()
            ->assertJsonPath('0.id', $early->id)
            ->assertJsonPath('0.sell_price', fn ($price) => (float) $price === 250.0)
            ->assertJsonPath('1.id', $late->id);
    }
}
