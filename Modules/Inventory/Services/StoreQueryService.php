<?php

namespace Modules\Inventory\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\JournalEntry;
use Modules\Admin\Models\Setting;
use Modules\Inventory\Enums\SupplierType;
use Modules\Inventory\Models\InventoryCategory;
use Modules\Inventory\Models\InventoryCompany;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\InventoryProduct;
use Modules\Inventory\Models\ItemSalesInvoice;
use Modules\Inventory\Models\LensExchange;
use Modules\Inventory\Models\LensType;
use Modules\Inventory\Models\PurchaseInvoice;
use Modules\Inventory\Models\StockMovement;
use Modules\Inventory\Models\Supplier;
use Modules\Inventory\Models\SupplierReturn;

/**
 * Read models behind the store (المخزن) screen.
 */
class StoreQueryService
{
    /** Days ahead an expiry date counts as "near". */
    public const EXPIRY_WARNING_DAYS = 90;

    /** Journal sources the store produces, for its journal tab. */
    public const STORE_JOURNAL_SOURCES = [
        JournalSource::PURCHASE,
        JournalSource::SUPPLIES_USED,
        JournalSource::SUPPLIER_PAYMENT,
        JournalSource::PURCHASE_RETURN,
        JournalSource::LENS_EXCHANGE,
        JournalSource::STOCK_ADJUSTMENT,
        JournalSource::OPENING_BALANCE,
        JournalSource::REVERSAL,
    ];

    /**
     * @return array{lines: int, quantity: float, value: float, low: int, out: int, expiring: int, payables: float}
     */
    public function kpis(): array
    {
        $active = InventoryItem::query()->active();
        $threshold = today()->addDays(self::EXPIRY_WARNING_DAYS);

        return [
            'lines' => (clone $active)->where('quantity', '>', 0)->count(),
            'quantity' => (float) (clone $active)->sum('quantity'),
            'value' => round((float) (clone $active)->selectRaw('SUM(quantity * unit_cost) as v')->value('v'), 2),
            'low' => (clone $active)->where('min_quantity', '>', 0)->where('quantity', '>', 0)->whereColumn('quantity', '<=', 'min_quantity')->count(),
            'out' => (clone $active)->whereNotNull('product_id')->where('quantity', '<=', 0)->count(),
            'expiring' => (clone $active)->where('quantity', '>', 0)->whereNotNull('expiry_date')->whereDate('expiry_date', '<=', $threshold)->count(),
            'payables' => round((float) Supplier::where('balance', '>', 0)->sum('balance'), 2),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function lookups(): array
    {
        return [
            'categories' => InventoryCategory::orderBy('sort_order')->orderBy('name')->get(),
            'companies' => InventoryCompany::orderBy('name')->get(['id', 'code', 'name']),
            'lensTypes' => LensType::orderBy('name')->get(['id', 'name', 'code']),
            'products' => InventoryProduct::query()
                ->with('suppliers:id')
                ->orderBy('name')
                ->get()
                ->map(fn (InventoryProduct $p) => [
                    ...$p->only(['id', 'category_id', 'company_id', 'lens_type_id', 'code', 'name', 'generic_name', 'a_constant', 'is_toric', 'is_active']),
                    'unit' => $p->unit?->value,
                    'unit_label' => $p->unit?->label(),
                    'min_quantity' => (float) $p->min_quantity,
                    'default_cost' => $p->default_cost !== null ? (float) $p->default_cost : null,
                    'default_price' => $p->default_price !== null ? (float) $p->default_price : null,
                    'supplier_ids' => $p->suppliers->pluck('id'),
                ]),
            'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name', 'type', 'balance']),
            'powerRange' => $this->powerRange(),
            'inStockProductIds' => InventoryItem::query()->active()->where('quantity', '>', 0)->whereNotNull('product_id')->distinct()->pluck('product_id'),
        ];
    }

    /** @return array{min: float, max: float, step: float} */
    public function powerRange(): array
    {
        return [
            'min' => (float) Setting::getValue('store_power_min', -10),
            'max' => (float) Setting::getValue('store_power_max', 35),
            'step' => (float) Setting::getValue('store_power_step', 0.5),
        ];
    }

    /**
     * @param  array{search?: ?string, category_id?: ?string, company_id?: ?string, supplier_id?: ?string, power?: ?string, status?: ?string}  $filters
     */
    public function stockLines(array $filters): LengthAwarePaginator
    {
        return $this->stockQuery($filters)->paginate(50)->withQueryString();
    }

    /**
     * Stock lines matching the stock tab's filters (also used by the Excel export).
     *
     * @param  array{search?: ?string, category_id?: ?string, company_id?: ?string, supplier_id?: ?string, power?: ?string, status?: ?string}  $filters
     */
    public function stockQuery(array $filters): Builder
    {
        $threshold = today()->addDays(self::EXPIRY_WARNING_DAYS);

        return InventoryItem::query()
            ->with(['product:id,category_id,company_id,lens_type_id,code,name', 'supplier:id,name'])
            ->when($filters['search'] ?? null, fn (Builder $q, string $v) => $q->where(fn (Builder $w) => $w
                ->search($v)
                ->orWhere('lot_no', 'like', "%{$v}%")
                ->orWhere('barcode', $v)))
            ->when($filters['category_id'] ?? null, fn (Builder $q, string $v) => $q->whereHas('product', fn (Builder $p) => $p->where('category_id', $v)))
            ->when($filters['company_id'] ?? null, fn (Builder $q, string $v) => $q->whereHas('product', fn (Builder $p) => $p->where('company_id', $v)))
            ->when($filters['supplier_id'] ?? null, fn (Builder $q, string $v) => $q->where('supplier_id', $v))
            ->when(isset($filters['power']) && $filters['power'] !== '', fn (Builder $q) => $q->where('power', (float) $filters['power']))
            ->when($filters['status'] ?? null, fn (Builder $q, string $status) => match ($status) {
                'inactive' => $q->where('is_active', false),
                'ok' => $q->where('quantity', '>', 0)->where(fn (Builder $w) => $w->where('min_quantity', '<=', 0)->orWhereColumn('quantity', '>', 'min_quantity')),
                'low' => $q->where('quantity', '>', 0)->where('min_quantity', '>', 0)->whereColumn('quantity', '<=', 'min_quantity'),
                'zero' => $q->where('quantity', '<=', 0),
                'exp' => $q->whereNotNull('expiry_date')->whereDate('expiry_date', '<=', $threshold),
                default => $q,
            })
            ->when(in_array($filters['status'] ?? '', ['ok', 'low', 'zero', 'exp'], true), fn (Builder $q) => $q->active())
            ->orderByDesc('is_active')
            ->orderBy('name');
    }

    /**
     * Lens stock as a product × power matrix.
     *
     * @return array{powers: list<float>, rows: list<array{product_id: string, name: string, cells: array<string, float>, total: float, min: float}>}
     */
    public function powerMap(bool $includeEmpty): array
    {
        $lines = InventoryItem::query()
            ->active()
            ->whereNotNull('power')
            ->whereHas('product.category', fn (Builder $q) => $q->where('has_powers', true))
            ->with('product.lensType')
            ->get(['id', 'product_id', 'power', 'quantity', 'min_quantity']);

        $rows = $lines->groupBy('product_id')->map(function (Collection $group) {
            $product = $group->first()->product;

            return [
                'product_id' => $product->id,
                'name' => $product->displayName(),
                'cells' => $group->groupBy(fn (InventoryItem $l) => number_format((float) $l->power, 2, '.', ''))
                    ->map(fn (Collection $g) => (float) $g->sum('quantity'))
                    ->all(),
                'total' => (float) $group->sum('quantity'),
                'min' => (float) ($product->min_quantity ?? 0),
            ];
        })->sortBy('name')->values()->all();

        if ($includeEmpty) {
            $range = $this->powerRange();
            $powers = [];
            for ($p = $range['min']; $p <= $range['max'] + 0.0001; $p += $range['step']) {
                $powers[] = round($p, 2);
            }
        } else {
            $powers = $lines->where('quantity', '>', 0)->pluck('power')->map(fn ($p) => (float) $p)->unique()->sort()->values()->all();
        }

        return ['powers' => $powers, 'rows' => $rows];
    }

    /**
     * @return list<array{id: string, name: string, code: ?string, kind: string, quantity: float, min_quantity: float, expiry_date: ?string, days_left: ?int}>
     */
    public function alerts(): array
    {
        $threshold = today()->addDays(self::EXPIRY_WARNING_DAYS);

        return InventoryItem::query()
            ->active()
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $w) => $w->where('min_quantity', '>', 0)->whereColumn('quantity', '<=', 'min_quantity'))
                ->orWhere(fn (Builder $w) => $w->where('quantity', '>', 0)->whereNotNull('expiry_date')->whereDate('expiry_date', '<=', $threshold)))
            ->orderBy('name')
            ->limit(500)
            ->get()
            ->map(function (InventoryItem $item) {
                $daysLeft = $item->expiry_date ? (int) today()->diffInDays($item->expiry_date, false) : null;
                $kind = match (true) {
                    $daysLeft !== null && $daysLeft < 0 && $item->quantity > 0 => 'expired',
                    $daysLeft !== null && $daysLeft <= self::EXPIRY_WARNING_DAYS && $item->quantity > 0 => 'expiring',
                    (float) $item->quantity <= 0 => 'zero',
                    default => 'low',
                };

                return [
                    'id' => $item->id,
                    'name' => $item->name,
                    'code' => $item->code,
                    'kind' => $kind,
                    'quantity' => (float) $item->quantity,
                    'min_quantity' => (float) $item->min_quantity,
                    'expiry_date' => $item->expiry_date?->toDateString(),
                    'days_left' => $daysLeft,
                ];
            })
            ->all();
    }

    /**
     * @param  array{search?: ?string, type?: ?string, category_id?: ?string, from?: ?string, to?: ?string}  $filters
     */
    public function movements(array $filters): LengthAwarePaginator
    {
        return StockMovement::query()
            ->with('creator:id,name')
            ->when($filters['search'] ?? null, fn (Builder $q, string $v) => $q->where(fn (Builder $w) => $w
                ->where('item_name', 'like', "%{$v}%")
                ->orWhere('voucher_no', 'like', "%{$v}%")
                ->orWhere('patient_name', 'like', "%{$v}%")
                ->orWhere('file_no', 'like', "%{$v}%")))
            ->when($filters['type'] ?? null, fn (Builder $q, string $v) => $q->where('type', $v))
            ->when($filters['category_id'] ?? null, fn (Builder $q, string $v) => $q->whereHas('item.product', fn (Builder $p) => $p->where('category_id', $v)))
            ->when($filters['from'] ?? null, fn (Builder $q, string $v) => $q->whereDate('moved_at', '>=', $v))
            ->when($filters['to'] ?? null, fn (Builder $q, string $v) => $q->whereDate('moved_at', '<=', $v))
            ->orderByDesc('moved_at')
            ->orderByDesc('created_at')
            ->paginate(50, ['*'], 'mpage')
            ->withQueryString();
    }

    /**
     * @param  array{search?: ?string, supplier_id?: ?string, from?: ?string, to?: ?string}  $filters
     */
    public function invoices(array $filters): LengthAwarePaginator
    {
        return PurchaseInvoice::query()
            ->with(['supplier:id,name', 'items'])
            ->when($filters['supplier_id'] ?? null, fn (Builder $q, string $v) => $q->where('supplier_id', $v))
            ->when($filters['from'] ?? null, fn (Builder $q, string $v) => $q->whereDate('invoice_date', '>=', $v))
            ->when($filters['to'] ?? null, fn (Builder $q, string $v) => $q->whereDate('invoice_date', '<=', $v))
            ->when($filters['search'] ?? null, fn (Builder $q, string $v) => $q->where(fn (Builder $w) => $w
                ->where('invoice_no', 'like', "%{$v}%")
                ->orWhere('supplier_invoice_no', 'like', "%{$v}%")
                ->orWhereHas('items', fn (Builder $i) => $i->where('item_name', 'like', "%{$v}%"))))
            ->orderByDesc('invoice_date')
            ->orderByDesc('created_at')
            ->paginate(30, ['*'], 'ipage')
            ->withQueryString();
    }

    /**
     * Item sales invoices for the store's sales tab.
     *
     * @param  array{search?: ?string, from?: ?string, to?: ?string}  $filters
     */
    public function salesInvoices(array $filters): LengthAwarePaginator
    {
        return $this->salesQuery($filters)
            ->with(['items', 'creator:id,name'])
            ->orderByDesc('invoice_date')
            ->orderByDesc('created_at')
            ->paginate(30, ['*'], 'spage')
            ->withQueryString();
    }

    /**
     * Period totals of the sales tab; profit only for users who may see costs.
     *
     * @param  array{search?: ?string, from?: ?string, to?: ?string}  $filters
     * @return array{count: int, subtotal: float, discount: float, total: float, profit: ?float}
     */
    public function salesTotals(array $filters, bool $withProfit): array
    {
        $totals = $this->salesQuery($filters)->toBase()
            ->selectRaw('COUNT(*) as count, COALESCE(SUM(subtotal), 0) as subtotal, COALESCE(SUM(discount), 0) as discount, COALESCE(SUM(total), 0) as total, COALESCE(SUM(cost_total), 0) as cost_total')
            ->first();

        return [
            'count' => (int) $totals->count,
            'subtotal' => (float) $totals->subtotal,
            'discount' => (float) $totals->discount,
            'total' => (float) $totals->total,
            'profit' => $withProfit ? round((float) $totals->total - (float) $totals->cost_total, 2) : null,
        ];
    }

    /**
     * @param  array{search?: ?string, from?: ?string, to?: ?string}  $filters
     * @return Builder<ItemSalesInvoice>
     */
    private function salesQuery(array $filters): Builder
    {
        return ItemSalesInvoice::query()
            ->when($filters['from'] ?? null, fn (Builder $q, string $v) => $q->whereDate('invoice_date', '>=', $v))
            ->when($filters['to'] ?? null, fn (Builder $q, string $v) => $q->whereDate('invoice_date', '<=', $v))
            ->when($filters['search'] ?? null, fn (Builder $q, string $v) => $q->where(fn (Builder $w) => $w
                ->where('invoice_no', 'like', "%{$v}%")
                ->orWhere('customer_name', 'like', "%{$v}%")
                ->orWhere('customer_phone', 'like', "%{$v}%")
                ->orWhere('file_no', 'like', "%{$v}%")
                ->orWhereHas('items', fn (Builder $i) => $i->where('item_name', 'like', "%{$v}%"))));
    }

    /** @return Collection<int, Supplier> */
    public function suppliers(): Collection
    {
        return Supplier::query()
            ->where(fn (Builder $q) => $q->whereNull('type')->orWhere('type', '!=', SupplierType::LensExchangeParty->value))
            ->withCount('purchaseInvoices')
            ->withSum('purchaseInvoices', 'total')
            ->orderBy('name')
            ->get(['id', 'name', 'phone', 'type', 'balance', 'payable_account_id', 'is_active']);
    }

    /** @return Collection<int, Supplier> */
    public function exchangeParties(): Collection
    {
        return Supplier::query()
            ->where('type', SupplierType::LensExchangeParty->value)
            ->orderBy('name')
            ->get(['id', 'name', 'balance', 'payable_account_id']);
    }

    /** @return Collection<int, LensExchange> */
    public function exchanges(): Collection
    {
        return LensExchange::with(['party:id,name', 'items', 'creator:id,name'])->latest('exchange_date')->latest()->limit(200)->get();
    }

    /** @return Collection<int, SupplierReturn> */
    public function returns(): Collection
    {
        return SupplierReturn::with(['supplier:id,name', 'items', 'creator:id,name'])->latest('return_date')->latest()->limit(200)->get();
    }

    /**
     * @param  array{search?: ?string, source?: ?string, from?: ?string, to?: ?string}  $filters
     */
    public function journal(array $filters): LengthAwarePaginator
    {
        return JournalEntry::query()
            ->whereIn('source', $filters['source'] ?? null ? [$filters['source']] : self::STORE_JOURNAL_SOURCES)
            ->with(['debitAccount:id,code,name', 'creditAccount:id,code,name'])
            ->when($filters['search'] ?? null, fn (Builder $q, string $v) => $q->where(fn (Builder $w) => $w
                ->where('description', 'like', "%{$v}%")
                ->orWhere('reference', 'like', "%{$v}%")))
            ->when($filters['from'] ?? null, fn (Builder $q, string $v) => $q->whereDate('date', '>=', $v))
            ->when($filters['to'] ?? null, fn (Builder $q, string $v) => $q->whereDate('date', '<=', $v))
            ->orderByDesc('date')
            ->orderByDesc('created_at')
            ->paginate(50, ['*'], 'jpage')
            ->withQueryString();
    }

    /**
     * Stock lines a supplier delivered that are still in stock — candidates for a return.
     *
     * @return Collection<int, InventoryItem>
     */
    public function returnableLines(string $supplierId): Collection
    {
        return InventoryItem::query()
            ->where('quantity', '>', 0)
            ->where(fn (Builder $q) => $q
                ->where('supplier_id', $supplierId)
                ->orWhereIn('id', fn ($sub) => $sub->select('item_id')->from('purchase_invoice_items')
                    ->join('purchase_invoices', 'purchase_invoices.id', '=', 'purchase_invoice_items.invoice_id')
                    ->where('purchase_invoices.supplier_id', $supplierId)
                    ->whereNotNull('item_id')))
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'power', 'lot_no', 'expiry_date', 'quantity', 'unit_cost']);
    }

    /**
     * In-stock lines of one product (for the issue / exchange-out pickers), earliest expiry first.
     *
     * @return Collection<int, InventoryItem>
     */
    public function availableLines(string $productId): Collection
    {
        return InventoryItem::query()
            ->active()
            ->where('product_id', $productId)
            ->where('quantity', '>', 0)
            ->orderByRaw('expiry_date IS NULL')
            ->orderBy('expiry_date')
            ->get(['id', 'name', 'code', 'power', 'cylinder', 'axis', 'lot_no', 'expiry_date', 'quantity', 'unit_cost', 'sell_price', 'location', 'supplier_id']);
    }
}
