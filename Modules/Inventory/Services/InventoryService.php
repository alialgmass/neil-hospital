<?php

namespace Modules\Inventory\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Actions\AutoPostStockAdjustmentAction;
use Modules\Inventory\Actions\RecordStockMovementAction;
use Modules\Inventory\Enums\InvoiceStatus;
use Modules\Inventory\Enums\StockMovementType;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\PurchaseInvoice;
use Modules\Inventory\Models\StockPermit;
use Modules\Inventory\Models\StockPermitItem;
use Modules\Inventory\Models\Supplier;

class InventoryService
{
    public function __construct(
        private readonly RecordStockMovementAction $recordMovement,
        private readonly AutoPostStockAdjustmentAction $autoPostAdjustment,
        private readonly StockValueService $stockValue,
    ) {}

    /**
     * List inventory items with filters.
     */
    public function list(array $filters = [], int $perPage = 30): LengthAwarePaginator
    {
        return $this->query($filters)
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * All inventory items matching the filters (no pagination) — used by Excel export.
     */
    public function all(array $filters = []): Collection
    {
        return $this->query($filters)->get();
    }

    private function query(array $filters = []): Builder
    {
        return InventoryItem::query()
            ->with('supplier:id,name')
            ->when($filters['search'] ?? null, function ($q, $v) {
                $q->where(function ($iq) use ($v) {
                    $iq->where('name', 'like', "%{$v}%")
                        ->orWhere('code', 'like', "%{$v}%");
                });
            })
            ->when($filters['category'] ?? null, fn ($q, $v) => $q->where('category', $v))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('is_active', $v === 'active'))
            ->when($filters['low_stock'] ?? null, fn ($q) => $q->whereColumn('quantity', '<=', 'min_quantity')->where('min_quantity', '>', 0))
            ->orderBy('name');
    }

    public function categories(): Collection
    {
        return InventoryItem::query()
            ->whereNotNull('category')
            ->distinct()
            ->orderBy('category')
            ->pluck('category');
    }

    public function lowStockCount(): int
    {
        return InventoryItem::query()
            ->active()
            ->whereColumn('quantity', '<=', 'min_quantity')
            ->where('min_quantity', '>', 0)
            ->count();
    }

    public function totalValue(): float
    {
        return (float) InventoryItem::query()->sum(\DB::raw('quantity * unit_cost'));
    }

    public function openOrdersCount(): int
    {
        return PurchaseInvoice::whereIn('status', [InvoiceStatus::Unpaid, InvoiceStatus::Partial])->count();
    }

    /**
     * Create an item; a starting quantity is opening stock, so it is recorded
     * as a movement and posted at cost (Dr 1051 / Cr 3020).
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): InventoryItem
    {
        $quantity = (float) ($data['quantity'] ?? 0);

        return DB::transaction(function () use ($data, $quantity): InventoryItem {
            $item = InventoryItem::create([...$data, 'quantity' => $quantity]);

            if ($quantity > 0) {
                $movement = $this->recordMovement->execute($item, StockMovementType::Opening, $quantity, (float) $item->unit_cost, $item, null, ['note' => 'رصيد افتتاحي']);
                $this->autoPostAdjustment->execute($movement, $item);
            }

            return $item;
        });
    }

    /**
     * Update an item; a new cost on stock already held changes its value, so
     * the difference is posted.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(string $id, array $data): InventoryItem
    {
        return DB::transaction(function () use ($id, $data): InventoryItem {
            $item = InventoryItem::findOrFail($id);
            $changesCost = array_key_exists('unit_cost', $data) && (float) $data['unit_cost'] !== (float) $item->unit_cost;
            $before = $changesCost ? $this->stockValue->snapshot([$id]) : [];

            $item->update($data);
            $this->stockValue->postDifference($before, reference: $item->code);

            return $item;
        });
    }

    public function setActive(string $id, bool $isActive): InventoryItem
    {
        $item = InventoryItem::findOrFail($id);
        $item->update(['is_active' => $isActive]);

        return $item;
    }

    public function getStockTakeItems(): Collection
    {
        return InventoryItem::orderBy('category')->orderBy('name')->get([
            'id', 'name', 'code', 'category', 'unit', 'quantity', 'min_quantity',
        ]);
    }

    // --- Stock Permit Methods ---

    public function getStockPermits(int $perPage = 20, ?string $search = null): LengthAwarePaginator
    {
        return StockPermit::query()
            ->with(['items', 'creator'])
            ->tap(fn ($q) => $this->applyPermitSearch($q, $search))
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->withQueryString();
    }

    private function applyPermitSearch(Builder $query, ?string $search): void
    {
        if (! $search) {
            return;
        }

        $query->where(function ($iq) use ($search) {
            $iq->where('permit_no', 'like', "%{$search}%")
                ->orWhere('reason', 'like', "%{$search}%")
                ->orWhere('notes', 'like', "%{$search}%")
                ->orWhereHas('items', fn ($itq) => $itq->where('item_name', 'like', "%{$search}%"));
        });
    }

    public function getSelectableItems(): Collection
    {
        return InventoryItem::active()->orderBy('name')->get(['id', 'name', 'unit', 'quantity', 'unit_cost']);
    }

    public function adjustQuantity(string $id, float $delta): void
    {
        InventoryItem::where('id', $id)->increment('quantity', $delta);
    }

    public function getIssuedPermits(?string $date, int $perPage = 20, ?string $search = null): LengthAwarePaginator
    {
        return StockPermit::query()
            ->where('type', 'out')
            ->whereDate('created_at', $date)
            ->tap(fn ($q) => $this->applyPermitSearch($q, $search))
            ->with(['items', 'creator:id,name'])
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->withQueryString();
    }

    public function getDailyConsumption(?string $date): Collection
    {
        return StockPermitItem::query()
            ->join('stock_permits', 'stock_permit_items.permit_id', '=', 'stock_permits.id')
            ->where('stock_permits.type', 'out')
            ->whereDate('stock_permits.created_at', $date)
            ->selectRaw('stock_permit_items.item_id, stock_permit_items.item_name, SUM(stock_permit_items.qty) as total_qty, SUM(stock_permit_items.qty * stock_permit_items.unit_cost) as total_value')
            ->groupBy('stock_permit_items.item_id', 'stock_permit_items.item_name')
            ->orderByDesc('total_value')
            ->get();
    }

    // --- Supplier Methods ---

    public function getSuppliers(?string $search = null, int $perPage = 30): LengthAwarePaginator
    {
        return Supplier::query()
            ->when($search, fn ($q, $v) => $q->where('name', 'like', "%{$v}%"))
            ->orderBy('name')
            ->paginate($perPage);
    }

    public function createSupplier(array $data): Supplier
    {
        return Supplier::create($data);
    }

    public function updateSupplier(string $id, array $data): Supplier
    {
        $supplier = Supplier::findOrFail($id);
        $supplier->update($data);

        return $supplier;
    }
}
