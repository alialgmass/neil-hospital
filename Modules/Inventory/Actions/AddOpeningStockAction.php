<?php

namespace Modules\Inventory\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Accounting\Actions\AutoPostStockAdjustmentAction;
use Modules\Admin\Services\ActivityLogService;
use Modules\Inventory\Enums\StockMovementType;
use Modules\Inventory\Models\InventoryProduct;
use Modules\Inventory\Models\StockMovement;

/**
 * Opening stock (رصيد افتتاحي) for one catalog product: one or more stock
 * lines (one per lens power for lenses), each posted Dr 1051 / Cr 3020.
 */
class AddOpeningStockAction
{
    public function __construct(
        private readonly ResolveStockLineAction $resolveStockLine,
        private readonly RecordStockMovementAction $recordMovement,
        private readonly AutoPostStockAdjustmentAction $autoPost,
        private readonly ActivityLogService $activityLogService,
    ) {}

    /**
     * @param  array{lot_no?: ?string, expiry_date?: ?string, unit_cost?: mixed, sell_price?: mixed, supplier_id?: ?string, location?: ?string, notes?: ?string}  $shared
     * @param  list<array{power?: mixed, cylinder?: mixed, axis?: mixed, qty: float|string}>  $lines
     * @return list<StockMovement>
     */
    public function execute(InventoryProduct $product, array $shared, array $lines): array
    {
        return DB::transaction(function () use ($product, $shared, $lines) {
            $movements = [];

            foreach ($lines as $line) {
                $qty = (float) $line['qty'];

                if ($qty <= 0) {
                    continue;
                }

                $item = $this->resolveStockLine->execute($product, [...$shared, ...$line]);
                $cost = isset($shared['unit_cost']) && $shared['unit_cost'] !== '' ? (float) $shared['unit_cost'] : (float) $item->unit_cost;

                $item->increment('quantity', $qty);
                $item->update(array_filter([
                    'unit_cost' => $cost > 0 ? $cost : null,
                    'sell_price' => $shared['sell_price'] ?? null,
                    'location' => $shared['location'] ?? null,
                    'notes' => $shared['notes'] ?? null,
                ], fn ($v) => $v !== null && $v !== ''));

                $movement = $this->recordMovement->execute($item, StockMovementType::Opening, $qty, $cost, $item, null, [
                    'note' => $shared['notes'] ?? 'رصيد افتتاحي',
                ]);

                $this->autoPost->execute($movement, $item);
                $movements[] = $movement;
            }

            $this->activityLogService->log(
                action: 'opening',
                module: 'inventory',
                recordId: $product->id,
                description: "رصيد افتتاحي — {$product->name}",
            );

            return $movements;
        });
    }
}
