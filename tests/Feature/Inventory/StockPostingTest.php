<?php

namespace Tests\Feature\Inventory;

use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\GuideConformanceService;
use Modules\Accounting\Services\SubledgerAccountResolver;
use Modules\Admin\Imports\PurchasesImport;
use Modules\Inventory\Actions\ReceivePurchaseInvoiceAction;
use Modules\Inventory\Enums\StockPermitSource;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\ItemSalesInvoice;
use Modules\Inventory\Models\PurchaseInvoice;
use Modules\Inventory\Models\StockPermit;
use Modules\Inventory\Models\Supplier;
use Modules\Inventory\Models\SupplyBundle;
use Modules\Surgery\Actions\ProcessBundleSupplyAction;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Stock never moves without its journal entry. */
class StockPostingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AccountsSeeder::class);

        $role = Role::firstOrCreate(['name' => 'store_keeper', 'guard_name' => 'web']);

        foreach (['inventory.view', 'inventory.write', 'stock_permits.write', 'item_sales.create', 'purchases.create', 'purchases.edit', 'purchases.delete'] as $permission) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }

        $user = User::factory()->create();
        $user->assignRole($role);
        $this->actingAs($user);
    }

    private function item(float $quantity = 0, float $unitCost = 10): InventoryItem
    {
        return InventoryItem::create([
            'name' => 'شاش', 'category' => 'medical', 'unit' => 'piece',
            'quantity' => $quantity, 'unit_cost' => $unitCost, 'is_active' => true,
        ]);
    }

    private function balance(string $accountId): float
    {
        return round((float) JournalEntry::where('debit_account_id', $accountId)->sum('amount')
            - (float) JournalEntry::where('credit_account_id', $accountId)->sum('amount'), 2);
    }

    private function accountId(string $code): string
    {
        return Account::where('code', $code)->firstOrFail()->id;
    }

    /** @return array<string, array{StockPermitSource, string}> */
    public static function sourcesWithFixedAccount(): array
    {
        return [
            'opening balance' => [StockPermitSource::OpeningBalance, '3020'],
            'return from a department' => [StockPermitSource::DeptReturn, '5010'],
        ];
    }

    #[DataProvider('sourcesWithFixedAccount')]
    public function test_an_add_permit_posts_against_where_the_goods_came_from(StockPermitSource $source, string $creditCode): void
    {
        $item = $this->item();

        $this->post('/stock-permits/add', [
            'source' => $source->value,
            'department' => $source === StockPermitSource::DeptReturn ? 'surgery' : null,
            'items' => [['item_id' => $item->id, 'qty' => 5, 'unit_cost' => 10]],
        ])->assertSessionHasNoErrors();

        $entry = JournalEntry::where('idempotency_key', 'like', 'stock_receipt:%')->sole();

        $this->assertEquals(5, $item->fresh()->quantity);
        $this->assertEquals(50.0, (float) $entry->amount);
        $this->assertSame($this->accountId('1051'), $entry->debit_account_id);
        $this->assertSame($creditCode, $entry->creditAccount->code);
    }

    public function test_an_add_permit_from_a_supplier_is_owed_to_the_supplier(): void
    {
        $item = $this->item();
        $supplier = Supplier::create(['name' => 'مورد', 'is_active' => true]);

        $this->post('/stock-permits/add', [
            'source' => StockPermitSource::Supplier->value,
            'supplier_id' => $supplier->id,
            'items' => [['item_id' => $item->id, 'qty' => 5, 'unit_cost' => 10]],
        ])->assertSessionHasNoErrors();

        $this->assertSame(-50.0, $this->balance(app(SubledgerAccountResolver::class)->forSupplier($supplier->id)));
        $this->assertEquals(50.0, (float) $supplier->fresh()->balance);
    }

    public function test_an_add_permit_needs_a_source_a_supplier_and_a_cost(): void
    {
        $item = $this->item(unitCost: 0);
        $lines = [['item_id' => $item->id, 'qty' => 5, 'unit_cost' => 0]];

        $this->post('/stock-permits/add', ['items' => $lines])->assertSessionHasErrors('source');
        $this->post('/stock-permits/add', ['source' => 'supplier', 'items' => $lines])->assertSessionHasErrors('supplier_id');
        $this->post('/stock-permits/add', ['source' => 'dept_return', 'items' => $lines])->assertSessionHasErrors('department');
        $this->post('/stock-permits/add', ['source' => 'opening_balance', 'items' => $lines])->assertSessionHasErrors('items');

        $this->assertEquals(0, $item->fresh()->quantity);
        $this->assertSame(0, StockPermit::count());
    }

    public function test_a_starting_quantity_on_a_new_item_is_posted_as_opening_stock(): void
    {
        $this->post('/inventory', ['name' => 'قطن', 'quantity' => 4])->assertSessionHasErrors('unit_cost');
        $this->post('/inventory', ['name' => 'قطن', 'quantity' => 4, 'unit_cost' => 25])->assertSessionHasNoErrors();

        $this->assertSame(100.0, $this->balance($this->accountId('1051')));
        $this->assertSame(-100.0, $this->balance($this->accountId('3020')));
    }

    public function test_a_sale_that_cannot_be_posted_leaves_the_stock_alone(): void
    {
        $item = $this->item(quantity: 10);
        Account::where('code', '4210')->update(['is_active' => false]);

        $this->post('/item-sales', [
            'invoice_date' => today()->toDateString(), 'customer_name' => 'عميل', 'pay_method' => 'cash', 'discount' => 0,
            'items' => [['item_id' => $item->id, 'qty' => 2, 'unit_price' => 30]],
        ]);

        $this->assertEquals(10, $item->fresh()->quantity);
        $this->assertSame(0, ItemSalesInvoice::count());
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_the_daily_check_reports_a_sale_without_its_cost_entry(): void
    {
        $item = $this->item(quantity: 10);

        $this->post('/item-sales', [
            'invoice_date' => today()->toDateString(), 'customer_name' => 'عميل', 'pay_method' => 'cash', 'discount' => 0,
            'items' => [['item_id' => $item->id, 'qty' => 2, 'unit_price' => 30]],
        ])->assertSessionHasNoErrors();

        $this->assertTrue(app(GuideConformanceService::class)->run()['item_sales_cost']['passed']);

        DB::table('journal_entries')->where('idempotency_key', 'like', 'item_sale_cost:%')->delete();

        $this->assertFalse(app(GuideConformanceService::class)->run()['item_sales_cost']['passed']);
    }

    public function test_the_daily_check_compares_stock_with_the_ledger(): void
    {
        $this->post('/inventory', ['name' => 'قطن', 'quantity' => 4, 'unit_cost' => 25])->assertSessionHasNoErrors();
        $this->assertTrue(app(GuideConformanceService::class)->run()['stock_value']['passed']);

        $this->item(quantity: 10);
        $this->assertFalse(app(GuideConformanceService::class)->run()['stock_value']['passed']);
    }

    public function test_a_partly_paid_purchase_takes_only_the_paid_part_from_the_treasury(): void
    {
        $supplier = Supplier::create(['name' => 'مورد', 'is_active' => true]);

        app(ReceivePurchaseInvoiceAction::class)->execute(
            ['invoice_no' => 'PI-1', 'supplier_id' => $supplier->id, 'invoice_date' => today()->toDateString(), 'paid_amount' => 300],
            [['item_name' => 'خيط', 'qty' => 10, 'unit_cost' => 100]],
        );

        $this->assertSame(-300.0, $this->balance($this->accountId('1010')));
        $this->assertSame(1000.0, $this->balance($this->accountId('1051')));
        $this->assertSame(-700.0, $this->balance(app(SubledgerAccountResolver::class)->forSupplier($supplier->id)));
    }

    private function assertStockMatchesLedger(): void
    {
        $this->assertEquals(0.0, app(GuideConformanceService::class)->stockValueReconciliation()['difference']);
    }

    public function test_a_credit_purchase_without_a_supplier_never_reaches_the_stock(): void
    {
        $item = $this->item();
        $lines = [['item_id' => $item->id, 'item_name' => $item->name, 'qty' => 7, 'unit_cost' => 10]];

        $this->post('/purchases', ['invoice_date' => today()->toDateString(), 'items' => $lines])->assertSessionHasErrors('supplier_id');

        $this->assertEquals(0, $item->fresh()->quantity);
        $this->assertSame(0, PurchaseInvoice::count());
    }

    public function test_the_checks_run_before_the_purchase_is_written(): void
    {
        $item = $this->item();

        // Not wrapped in the caller's transaction: nothing may rely on a rollback (MyISAM).
        PurchaseInvoice::creating(fn () => $this->fail('The invoice was written before it was checked.'));

        $this->expectException(ValidationException::class);

        app(ReceivePurchaseInvoiceAction::class)->execute(
            ['invoice_no' => 'PI-1', 'invoice_date' => today()->toDateString()],
            [['item_id' => $item->id, 'item_name' => $item->name, 'qty' => 7, 'unit_cost' => 10]],
        );
    }

    public function test_a_purchase_at_a_new_price_revalues_the_stock_already_held(): void
    {
        $item = $this->item();
        $this->post('/stock-permits/add', ['source' => 'opening_balance', 'items' => [['item_id' => $item->id, 'qty' => 10, 'unit_cost' => 10]]]);

        $this->post('/purchases', [
            'invoice_date' => today()->toDateString(), 'paid_amount' => 160,
            'items' => [['item_id' => $item->id, 'item_name' => $item->name, 'qty' => 10, 'unit_cost' => 16]],
        ])->assertSessionHasNoErrors();

        $this->assertSame(320.0, $this->balance($this->accountId('1051')));
        $this->assertSame(-60.0, $this->balance($this->accountId('5010')));
        $this->assertStockMatchesLedger();
    }

    public function test_a_discounted_purchase_costs_the_stock_net_and_can_be_edited_and_deleted(): void
    {
        $item = $this->item();
        $payload = fn (float $qty, float $discount): array => [
            'invoice_date' => today()->toDateString(), 'paid_amount' => $qty * 10 - $discount, 'discount' => $discount,
            'items' => [['item_id' => $item->id, 'item_name' => $item->name, 'qty' => $qty, 'unit_cost' => 10]],
        ];

        $this->post('/purchases', $payload(10, 20))->assertSessionHasNoErrors();
        $this->assertEquals(8.0, (float) $item->fresh()->unit_cost);
        $this->assertStockMatchesLedger();

        $invoice = PurchaseInvoice::sole();
        $this->put("/purchases/{$invoice->id}", $payload(6, 0))->assertSessionHasNoErrors();
        $this->assertSame(60.0, $this->balance($this->accountId('1051')));
        $this->assertStockMatchesLedger();

        $this->delete("/purchases/{$invoice->id}")->assertSessionHasNoErrors();
        $this->assertSame(0.0, $this->balance($this->accountId('1051')));
        $this->assertStockMatchesLedger();
    }

    public function test_an_edited_cost_is_posted_and_a_first_cost_is_opening_balance(): void
    {
        $held = $this->item(quantity: 4, unitCost: 0);

        $this->put("/inventory/{$held->id}", ['name' => $held->name, 'unit_cost' => 25])->assertSessionHasNoErrors();
        $this->assertSame(-100.0, $this->balance($this->accountId('3020')));
        $this->assertStockMatchesLedger();

        $this->put("/inventory/{$held->id}", ['name' => $held->name, 'unit_cost' => 20])->assertSessionHasNoErrors();
        $this->assertSame(20.0, $this->balance($this->accountId('5010')));
        $this->assertStockMatchesLedger();
    }

    public function test_imported_purchases_are_posted_and_unpostable_rows_skipped(): void
    {
        $item = $this->item();
        $supplier = Supplier::create(['name' => 'مورد', 'is_active' => true]);
        $row = fn (string $no, ?string $supplierName): Collection => collect([
            'رقم الفاتورة' => $no, 'المورد' => $supplierName, 'اسم الصنف' => $item->name, 'الكمية' => 6, 'سعر الوحدة' => 10,
        ]);

        $import = app(PurchasesImport::class);
        $import->collection(collect([$row('X-1', $supplier->name), $row('X-2', null)]));

        $this->assertSame([1, 1], [$import->created, $import->skipped]);
        $this->assertEquals(6, $item->fresh()->quantity);
        $this->assertSame(-60.0, $this->balance(app(SubledgerAccountResolver::class)->forSupplier($supplier->id)));
        $this->assertStockMatchesLedger();
    }

    /** @param array<int, array<string, mixed>> $lines */
    private function purchase(array $lines): TestResponse
    {
        $total = collect($lines)->sum(fn (array $line): float => $line['qty'] * $line['unit_cost']);

        return $this->post('/purchases', ['invoice_date' => today()->toDateString(), 'paid_amount' => $total, 'items' => $lines]);
    }

    public function test_a_typed_item_name_reaches_the_stock_of_the_item_with_that_name(): void
    {
        $item = $this->item();

        $this->purchase([['item_name' => ' شاش ', 'qty' => 5, 'unit_cost' => 10]])->assertSessionHasNoErrors();

        $this->assertEquals(5, $item->fresh()->quantity);
        $this->assertSame($item->id, PurchaseInvoice::sole()->items()->sole()->item_id);
        $this->assertStockMatchesLedger();
    }

    public function test_a_new_item_name_is_added_to_the_store_once(): void
    {
        $line = ['item_name' => 'خيط جديد', 'qty' => 3, 'unit_cost' => 20];

        $this->purchase([$line, $line])->assertSessionHasNoErrors();

        $item = InventoryItem::where('name', 'خيط جديد')->sole();
        $this->assertEquals(6, $item->quantity);
        $this->assertEquals(20, $item->unit_cost);
        $this->assertStockMatchesLedger();
    }

    public function test_a_typed_name_shared_by_several_items_must_be_picked(): void
    {
        $this->item();
        $this->item();

        $this->purchase([
            ['item_name' => 'صنف تاني', 'qty' => 1, 'unit_cost' => 10],
            ['item_name' => 'شاش', 'qty' => 5, 'unit_cost' => 10],
        ])->assertSessionHasErrors('items');

        $this->assertSame(0, PurchaseInvoice::count());
        $this->assertSame(2, InventoryItem::count());
    }

    public function test_editing_an_old_invoice_brings_its_typed_line_into_stock(): void
    {
        $this->purchase([['item_name' => 'قطن', 'qty' => 5, 'unit_cost' => 10]]);

        // As saved before typed names were matched: posted, but never in stock.
        $invoice = PurchaseInvoice::sole();
        $invoice->items()->update(['item_id' => null]);
        InventoryItem::query()->delete();

        $this->put("/purchases/{$invoice->id}", [
            'invoice_date' => today()->toDateString(), 'paid_amount' => 40,
            'items' => [['item_name' => 'قطن', 'qty' => 4, 'unit_cost' => 10]],
        ])->assertSessionHasNoErrors();

        $this->assertEquals(4, InventoryItem::where('name', 'قطن')->sole()->quantity);
        $this->assertStockMatchesLedger();
    }

    public function test_a_bundle_is_consumed_at_the_items_own_cost(): void
    {
        $this->post('/inventory', ['name' => 'قفازات', 'quantity' => 10, 'unit_cost' => 15])->assertSessionHasNoErrors();
        $item = InventoryItem::sole();
        $bundle = SupplyBundle::create(['name' => 'بند', 'price' => 500, 'is_active' => true]);
        $bundle->items()->create(['inventory_item_id' => $item->id, 'item_name' => 'قفازات', 'qty' => 2, 'unit_cost' => 9]);

        $line = app(ProcessBundleSupplyAction::class)->process($bundle->id, 1);

        $this->assertSame(500.0, $line['total']);
        $this->assertSame(30.0, $this->balance($this->accountId('5010')));
        $this->assertEquals(15.0, (float) StockPermit::sole()->items()->sole()->unit_cost);
        $this->assertStockMatchesLedger();
    }
}
