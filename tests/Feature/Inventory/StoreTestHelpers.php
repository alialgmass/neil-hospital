<?php

namespace Tests\Feature\Inventory;

use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Inventory\Models\InventoryCategory;
use Modules\Inventory\Models\InventoryCompany;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\InventoryProduct;
use Modules\Inventory\Models\LensType;
use Modules\Inventory\Models\Supplier;

/**
 * Shared fixtures for the store (catalog / lens power) tests.
 */
trait StoreTestHelpers
{
    protected function lensProduct(array $overrides = []): InventoryProduct
    {
        return InventoryProduct::create([
            'category_id' => InventoryCategory::where('has_powers', true)->firstOrFail()->id,
            'company_id' => InventoryCompany::where('code', 'GEN')->firstOrFail()->id,
            'lens_type_id' => LensType::where('name', 'لينة')->firstOrFail()->id,
            'code' => 'LNS-'.uniqid(),
            'name' => 'Optima',
            'min_quantity' => 1,
            ...$overrides,
        ]);
    }

    protected function dropProduct(array $overrides = []): InventoryProduct
    {
        return InventoryProduct::create([
            'category_id' => InventoryCategory::where('name', 'قطرات ومراهم')->firstOrFail()->id,
            'company_id' => InventoryCompany::where('code', 'GEN')->firstOrFail()->id,
            'code' => 'DRP-'.uniqid(),
            'name' => 'فيجاموكس',
            ...$overrides,
        ]);
    }

    protected function supplier(array $overrides = []): Supplier
    {
        return Supplier::create(['name' => 'مورد '.uniqid(), 'is_active' => true, 'balance' => 0, ...$overrides]);
    }

    protected function stockLine(InventoryProduct $product, float $qty, float $cost, array $overrides = []): InventoryItem
    {
        return InventoryItem::create([
            'product_id' => $product->id,
            'name' => $product->name.' '.uniqid(),
            'category' => 'medical',
            'quantity' => $qty,
            'unit_cost' => $cost,
            'is_active' => true,
            ...$overrides,
        ]);
    }

    protected function accountId(string $code): string
    {
        return Account::where('code', $code)->firstOrFail()->id;
    }

    /** Net debit balance of an account across all journal entries. */
    protected function balance(string $accountId): float
    {
        $debits = (float) JournalEntry::where('debit_account_id', $accountId)->sum('amount');
        $credits = (float) JournalEntry::where('credit_account_id', $accountId)->sum('amount');

        return round($debits - $credits, 2);
    }
}
