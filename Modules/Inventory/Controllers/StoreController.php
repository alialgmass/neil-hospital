<?php

namespace Modules\Inventory\Controllers;

use App\Enums\Department;
use App\Enums\EyeSide;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Booking\Enums\PayMethod;
use Modules\Doctor\Models\Doctor;
use Modules\Insurance\Models\InsuranceCompany;
use Modules\Inventory\Actions\AddOpeningStockAction;
use Modules\Inventory\Actions\AdjustStockAction;
use Modules\Inventory\Actions\CreateLensExchangeAction;
use Modules\Inventory\Actions\CreateStorePurchaseInvoiceAction;
use Modules\Inventory\Actions\CreateSupplierReturnAction;
use Modules\Inventory\Actions\IssueStockPermitAction;
use Modules\Inventory\Enums\ItemUnit;
use Modules\Inventory\Enums\PurchasePayMethod;
use Modules\Inventory\Enums\ReturnSettlement;
use Modules\Inventory\Enums\StockAdjustmentKind;
use Modules\Inventory\Enums\StockMovementType;
use Modules\Inventory\Enums\SupplierReturnReason;
use Modules\Inventory\Http\Requests\Store\StoreAdjustmentRequest;
use Modules\Inventory\Http\Requests\Store\StoreIssueRequest;
use Modules\Inventory\Http\Requests\Store\StoreLensExchangeRequest;
use Modules\Inventory\Http\Requests\Store\StoreOpeningStockRequest;
use Modules\Inventory\Http\Requests\Store\StorePurchaseRequest;
use Modules\Inventory\Http\Requests\Store\StoreSupplierReturnRequest;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\InventoryProduct;
use Modules\Inventory\Models\Supplier;
use Modules\Inventory\Services\StoreQueryService;

/**
 * The store (المخزن) screen: stock, purchases, issues, supplier returns,
 * lens exchange, power map, alerts and the movement log.
 */
class StoreController extends Controller
{
    public function __construct(private readonly StoreQueryService $query) {}

    public function index(Request $request): Response
    {
        $canSeeCosts = Gate::allows('inventory.costs.view');
        $stockFilters = $request->only(['search', 'category_id', 'company_id', 'supplier_id', 'power', 'status']);
        $moveFilters = $request->only(['m_search', 'm_type', 'm_category_id', 'm_from', 'm_to']);
        $invoiceFilters = $request->only(['i_search', 'i_supplier_id', 'i_from', 'i_to']);
        $journalFilters = $request->only(['j_search', 'j_source', 'j_from', 'j_to']);
        $salesFilters = [
            's_search' => $request->string('s_search')->toString(),
            's_from' => $request->string('s_from')->toString() ?: today()->toDateString(),
            's_to' => $request->string('s_to')->toString() ?: today()->toDateString(),
        ];

        return Inertia::render('inventory/Store', [
            'kpis' => $this->query->kpis(),
            ...$this->query->lookups(),
            'stock' => fn () => $this->query->stockLines($stockFilters),
            'stockFilters' => $stockFilters,
            'invoices' => Inertia::optional(fn () => $canSeeCosts ? $this->query->invoices($this->unprefix($invoiceFilters, 'i_')) : null),
            'invoiceFilters' => $invoiceFilters,
            'supplierList' => Inertia::optional(fn () => $canSeeCosts ? $this->query->suppliers() : null),
            'returns' => Inertia::optional(fn () => $canSeeCosts ? $this->query->returns() : null),
            'exchangeParties' => fn () => $this->query->exchangeParties(),
            'exchanges' => Inertia::optional(fn () => $this->query->exchanges()),
            'powerMap' => Inertia::optional(fn () => $this->query->powerMap($request->boolean('map_all'))),
            'alerts' => Inertia::optional(fn () => $this->query->alerts()),
            'movements' => Inertia::optional(fn () => $this->query->movements($this->unprefix($moveFilters, 'm_'))),
            'moveFilters' => $moveFilters,
            'journal' => Inertia::optional(fn () => $canSeeCosts ? $this->query->journal($this->unprefix($journalFilters, 'j_')) : null),
            'journalFilters' => $journalFilters,
            'sales' => Inertia::optional(fn () => [
                'invoices' => $this->query->salesInvoices($this->unprefix($salesFilters, 's_')),
                'totals' => $this->query->salesTotals($this->unprefix($salesFilters, 's_'), $canSeeCosts),
            ]),
            'salesFilters' => $salesFilters,
            'doctors' => fn () => Doctor::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'insuranceCompanies' => fn () => InsuranceCompany::orderBy('name')->get(['id', 'name']),
            'options' => [
                'departments' => array_map(fn (Department $d) => ['value' => $d->value, 'label' => $d->label()], Department::cases()),
                'eyes' => array_map(fn (EyeSide $e) => ['value' => $e->value, 'label' => $e->label()], EyeSide::cases()),
                'units' => array_map(fn (ItemUnit $u) => ['value' => $u->value, 'label' => $u->label()], ItemUnit::cases()),
                'payMethods' => PurchasePayMethod::options(),
                'returnReasons' => SupplierReturnReason::options(),
                'settlements' => ReturnSettlement::options(),
                'adjustKinds' => StockAdjustmentKind::options(),
                'movementTypes' => StockMovementType::options(),
                'expiryWarningDays' => StoreQueryService::EXPIRY_WARNING_DAYS,
                'salesDepartments' => Department::optionsForEnabledModules(),
                'salesPayMethods' => array_map(
                    fn (PayMethod $method) => ['value' => $method->value, 'label' => $method->label()],
                    [PayMethod::Cash, PayMethod::Card, PayMethod::Transfer],
                ),
            ],
            'canSeeCosts' => $canSeeCosts,
        ]);
    }

    public function availableLines(InventoryProduct $product): JsonResponse
    {
        return response()->json($this->query->availableLines($product->id));
    }

    public function returnableLines(Supplier $supplier): JsonResponse
    {
        return response()->json($this->query->returnableLines($supplier->id));
    }

    public function purchase(StorePurchaseRequest $request, CreateStorePurchaseInvoiceAction $action): RedirectResponse
    {
        $data = $request->validated();
        $invoice = $action->execute($data, $data['lines']);

        return back()->with('success', "اتحفظت الفاتورة {$invoice->invoice_no} بـ {$invoice->total} ج واترحّلت للمخزن والحسابات.");
    }

    public function issue(StoreIssueRequest $request, IssueStockPermitAction $action): RedirectResponse
    {
        $data = $request->validated();
        $item = InventoryItem::findOrFail($data['item_id']);

        $permit = $action->execute(
            collect($data)->except(['item_id', 'qty'])->all(),
            [[
                'item_id' => $item->id,
                'item_name' => $item->name,
                'qty' => (float) $data['qty'],
                'unit_cost' => (float) $item->unit_cost,
            ]],
        );

        return back()->with('success', "إذن صرف {$permit->permit_no}: {$data['qty']} {$item->name}");
    }

    public function opening(StoreOpeningStockRequest $request, AddOpeningStockAction $action): RedirectResponse
    {
        $data = $request->validated();
        $product = InventoryProduct::findOrFail($data['product_id']);

        $action->execute($product, collect($data)->except(['product_id', 'lines'])->all(), $data['lines']);

        return back()->with('success', "اتسجل الرصيد الافتتاحي — {$product->name}");
    }

    public function adjust(StoreAdjustmentRequest $request, InventoryItem $item, AdjustStockAction $action): RedirectResponse
    {
        $data = $request->validated();

        $action->execute(
            $item,
            StockAdjustmentKind::from($data['kind']),
            (float) $data['qty'],
            isset($data['department']) ? Department::from($data['department']) : null,
            $data['note'] ?? null,
        );

        return back()->with('success', 'تم تسجيل التسوية.');
    }

    public function supplierReturn(StoreSupplierReturnRequest $request, CreateSupplierReturnAction $action): RedirectResponse
    {
        $data = $request->validated();
        $return = $action->execute(collect($data)->except('lines')->all(), $data['lines']);

        return back()->with('success', "مرتجع {$return->return_no} بـ {$return->total} ج");
    }

    public function exchange(StoreLensExchangeRequest $request, CreateLensExchangeAction $action): RedirectResponse
    {
        $data = $request->validated();
        $exchange = $action->execute(collect($data)->except(['out', 'in'])->all(), $data['out'] ?? [], $data['in'] ?? []);

        return back()->with('success', "استبدال {$exchange->exchange_no} اتسجل.");
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function unprefix(array $filters, string $prefix): array
    {
        return collect($filters)->mapWithKeys(fn ($v, $k) => [substr($k, strlen($prefix)) => $v])->all();
    }
}
