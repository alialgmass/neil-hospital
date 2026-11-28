<?php

use Illuminate\Support\Facades\Route;
use Modules\Admin\Controllers\ModuleImportActionController;
use Modules\Inventory\Controllers\InventoryController;
use Modules\Inventory\Controllers\ItemSalesInvoiceController;
use Modules\Inventory\Controllers\PurchaseInvoiceController;
use Modules\Inventory\Controllers\PurchaseReturnController;
use Modules\Inventory\Controllers\ServiceController;
use Modules\Inventory\Controllers\StockIssueController;
use Modules\Inventory\Controllers\StockPermitController;
use Modules\Inventory\Controllers\StockTakeController;
use Modules\Inventory\Controllers\StoreCatalogController;
use Modules\Inventory\Controllers\StoreController;
use Modules\Inventory\Controllers\StoreSettingsController;
use Modules\Inventory\Controllers\SupplierController;
use Modules\Inventory\Controllers\SupplyBundleController;

Route::middleware(['auth', 'verified'])->group(function () {
    // Inventory items
    Route::prefix('inventory')->name('inventory.')->group(function () {
        // The store screen (catalog, lens powers, purchases, issues, exchange...).
        Route::get('/', [StoreController::class, 'index'])
            ->middleware('can:inventory.view')
            ->name('index');

        Route::get('/export', [InventoryController::class, 'export'])
            ->middleware('can:inventory.view')
            ->name('export');

        Route::get('/import-template', [ModuleImportActionController::class, 'template'])
            ->defaults('module', 'inventory')
            ->middleware('can:inventory.write')
            ->name('import-template');

        Route::post('/import', [ModuleImportActionController::class, 'import'])
            ->defaults('module', 'inventory')
            ->middleware('can:inventory.write')
            ->name('import');

        Route::post('/', [InventoryController::class, 'store'])
            ->middleware('can:inventory.write')
            ->name('store');

        Route::put('/{id}', [InventoryController::class, 'update'])
            ->middleware('can:inventory.write')
            ->name('update');

        Route::patch('/{id}/active', [InventoryController::class, 'toggleActive'])
            ->middleware('can:inventory.write')
            ->name('toggleActive');
    });

    // Store (المخزن) actions — the screen itself lives at /inventory
    Route::permanentRedirect('/store', '/inventory');

    Route::prefix('store')->name('store.')->group(function () {
        Route::get('/products/{product}/lines', [StoreController::class, 'availableLines'])->middleware('can:inventory.view')->name('products.lines');
        Route::get('/suppliers/{supplier}/returnable', [StoreController::class, 'returnableLines'])->middleware('can:supplier_returns.create')->name('suppliers.returnable');

        Route::post('/purchases', [StoreController::class, 'purchase'])->middleware(['can:purchases.create', 'can:inventory.costs.view'])->name('purchases.store');
        Route::post('/issues', [StoreController::class, 'issue'])->middleware('can:stock_issue.write')->name('issues.store');
        Route::post('/opening', [StoreController::class, 'opening'])->middleware(['can:inventory.write', 'can:inventory.costs.view'])->name('opening.store');
        Route::post('/items/{item}/adjust', [StoreController::class, 'adjust'])->middleware('can:stocktake.adjust')->name('items.adjust');
        Route::post('/returns', [StoreController::class, 'supplierReturn'])->middleware('can:supplier_returns.create')->name('returns.store');
        Route::post('/exchanges', [StoreController::class, 'exchange'])->middleware('can:lens_exchange.create')->name('exchanges.store');

        Route::middleware('can:inventory.catalog.write')->group(function () {
            Route::post('/companies', [StoreCatalogController::class, 'storeCompany'])->name('companies.store');
            Route::put('/companies/{company}', [StoreCatalogController::class, 'updateCompany'])->name('companies.update');
            Route::delete('/companies/{company}', [StoreCatalogController::class, 'destroyCompany'])->name('companies.destroy');
            Route::post('/products', [StoreCatalogController::class, 'storeProduct'])->name('products.store');
            Route::put('/products/{product}', [StoreCatalogController::class, 'updateProduct'])->name('products.update');
            Route::patch('/products/{product}/toggle', [StoreCatalogController::class, 'toggleProduct'])->name('products.toggle');
            Route::patch('/products/{product}/prices', [StoreCatalogController::class, 'updatePrices'])->middleware('can:inventory.costs.view')->name('products.prices');
            Route::post('/products/estimate-costs', [StoreCatalogController::class, 'estimateCosts'])->middleware('can:inventory.costs.view')->name('products.estimate-costs');
        });

        Route::post('/exchange-parties', [StoreCatalogController::class, 'storeExchangeParty'])->middleware('can:lens_exchange.create')->name('exchange-parties.store');

        Route::middleware('can:inventory.settings')->group(function () {
            Route::post('/categories', [StoreSettingsController::class, 'storeCategory'])->name('categories.store');
            Route::put('/categories/{category}', [StoreSettingsController::class, 'updateCategory'])->name('categories.update');
            Route::delete('/categories/{category}', [StoreSettingsController::class, 'destroyCategory'])->name('categories.destroy');
            Route::post('/lens-types', [StoreSettingsController::class, 'storeLensType'])->name('lens-types.store');
            Route::delete('/lens-types/{lensType}', [StoreSettingsController::class, 'destroyLensType'])->name('lens-types.destroy');
            Route::put('/power-range', [StoreSettingsController::class, 'updatePowerRange'])->name('power-range.update');
        });
    });

    // Suppliers
    Route::prefix('suppliers')->name('suppliers.')->group(function () {
        Route::get('/', [SupplierController::class, 'index'])
            ->middleware('can:inventory.view')
            ->name('index');

        Route::get('/import-template', [ModuleImportActionController::class, 'template'])
            ->defaults('module', 'suppliers')
            ->middleware('can:inventory.write')
            ->name('import-template');

        Route::post('/import', [ModuleImportActionController::class, 'import'])
            ->defaults('module', 'suppliers')
            ->middleware('can:inventory.write')
            ->name('import');

        Route::post('/', [SupplierController::class, 'store'])
            ->middleware('can:suppliers.write')
            ->name('store');

        Route::put('/{id}', [SupplierController::class, 'update'])
            ->middleware('can:suppliers.write')
            ->name('update');

        Route::post('/{id}/pay', [SupplierController::class, 'pay'])
            ->middleware('can:suppliers.pay')
            ->name('pay');
    });

    // Purchase invoices
    Route::prefix('purchases')->name('purchases.')->group(function () {
        Route::get('/', [PurchaseInvoiceController::class, 'index'])
            ->middleware('can:inventory.view')
            ->name('index');

        Route::get('/import-template', [ModuleImportActionController::class, 'template'])
            ->defaults('module', 'purchases')
            ->middleware('can:inventory.write')
            ->name('import-template');

        Route::post('/import', [ModuleImportActionController::class, 'import'])
            ->defaults('module', 'purchases')
            ->middleware('can:inventory.write')
            ->name('import');

        Route::get('/items/search', [PurchaseInvoiceController::class, 'searchItems'])
            ->middleware('can:inventory.view')
            ->name('items.search');

        Route::post('/', [PurchaseInvoiceController::class, 'store'])
            ->middleware('can:purchases.create')
            ->name('store');

        Route::put('/{id}', [PurchaseInvoiceController::class, 'update'])
            ->middleware('can:purchases.edit')
            ->name('update');

        Route::delete('/{id}', [PurchaseInvoiceController::class, 'destroy'])
            ->middleware('can:purchases.delete')
            ->name('destroy');
    });

    // Supply Bundles (بنود المستلزمات)
    Route::prefix('supply-bundles')->name('supply-bundles.')->group(function () {
        Route::get('/', [SupplyBundleController::class, 'index'])
            ->middleware('can:inventory.view')
            ->name('index');

        Route::post('/', [SupplyBundleController::class, 'store'])
            ->middleware('can:supply_bundles.write')
            ->name('store');

        Route::put('/{id}', [SupplyBundleController::class, 'update'])
            ->middleware('can:supply_bundles.write')
            ->name('update');
    });

    // Item sales invoices — inventory items sold directly to patients
    Route::prefix('item-sales')->name('item-sales.')->group(function () {
        Route::get('/', [ItemSalesInvoiceController::class, 'index'])
            ->middleware('can:inventory.view')
            ->name('index');

        Route::post('/', [ItemSalesInvoiceController::class, 'store'])
            ->middleware('can:item_sales.create')
            ->name('store');

        Route::get('/customers/search', [ItemSalesInvoiceController::class, 'searchCustomers'])
            ->middleware('can:inventory.view')
            ->name('customers.search');

        Route::get('/{id}', [ItemSalesInvoiceController::class, 'show'])
            ->middleware('can:inventory.view')
            ->name('show');
    });

    // Stock Issue Vouchers — dedicated daily view
    Route::prefix('stock-issue')->name('stock-issue.')->group(function () {
        Route::get('/', [StockIssueController::class, 'index'])
            ->middleware('can:inventory.view')
            ->name('index');

        Route::post('/', [StockIssueController::class, 'store'])
            ->middleware('can:stock_issue.write')
            ->name('store');

        Route::put('/{id}', [StockIssueController::class, 'update'])
            ->middleware('can:stock_issue.write')
            ->name('update');
    });

    // Stock permits (issue/add)
    Route::prefix('stock-permits')->name('stock-permits.')->group(function () {
        Route::get('/', [StockPermitController::class, 'index'])
            ->middleware('can:inventory.view')
            ->name('index');

        Route::post('/issue', [StockPermitController::class, 'issue'])
            ->middleware('can:stock_permits.write')
            ->name('issue');

        Route::post('/add', [StockPermitController::class, 'add'])
            ->middleware('can:stock_permits.write')
            ->name('add');
    });

    // Purchase Returns
    Route::prefix('purchase-returns')->name('purchase-returns.')->group(function () {
        Route::get('/', [PurchaseReturnController::class, 'index'])
            ->middleware('can:inventory.view')
            ->name('index');

        Route::post('/', [PurchaseReturnController::class, 'store'])
            ->middleware('can:purchase_returns.create')
            ->name('store');
    });

    // Stock Take (Inventory Adjustment)
    Route::prefix('stock-take')->name('stock-take.')->group(function () {
        Route::get('/', [StockTakeController::class, 'index'])
            ->middleware('can:stocktake.view')
            ->name('index');

        Route::post('/', [StockTakeController::class, 'store'])
            ->middleware('can:stocktake.adjust')
            ->name('store');
    });

    // Services & Pricing
    Route::prefix('services')->name('services.')->group(function () {
        Route::get('/', [ServiceController::class, 'index'])
            ->middleware('can:services.view')
            ->name('index');

        Route::post('/', [ServiceController::class, 'store'])
            ->middleware('can:services.write')
            ->name('store');

        Route::put('/{id}', [ServiceController::class, 'update'])
            ->middleware('can:services.write')
            ->name('update');

        Route::delete('/{id}', [ServiceController::class, 'destroy'])
            ->middleware('can:services.write')
            ->name('destroy');

        Route::patch('/{id}/status', [ServiceController::class, 'toggleStatus'])
            ->middleware('can:services.write')
            ->name('toggleStatus');

        Route::post('/import', [ServiceController::class, 'import'])
            ->middleware('can:services.write')
            ->name('import');
    });
});
