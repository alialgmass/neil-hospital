<?php

namespace Modules\Inventory\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Actions\AutoPostStockAdjustmentAction;
use Modules\Admin\Services\ActivityLogService;
use Modules\Inventory\Enums\StockMovementType;
use Modules\Inventory\Models\InventoryProduct;
use Modules\Inventory\Models\StockMovement;
use Modules\Inventory\Services\StockValueService;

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
        private readonly StockValueService $stockValue,
    ) {}

    /**
     * @param  array{lot_no?: ?string, expiry_date?: ?string, unit_cost?: mixed, sell_price?: mixed, supplier_id?: ?string, location?: ?string, notes?: ?string}  $shared
     * @param  list<array{power?: mixed, cylinder?: mixed, axis?: mixed, qty: float|string}>  $lines
     * @return list<StockMovement>
     *
     * @throws ValidationException when a line has no cost: it would never reach the ledger
     */
    public function execute(InventoryProduct $product, array $shared, array $lines): array
    {
        return DB::transaction(function () use ($product, $shared, $lines) {
            $movements = [];
            $enteredCost = (float) ($shared['unit_cost'] ?? 0);

            // Resolved first: no quantity moves unless every line has a cost.
            $stockLines = collect($lines)
                ->filter(fn (array $line): bool => (float) $line['qty'] > 0)
                ->map(function (array $line) use ($product, $shared, $enteredCost): array {
                    $item = $this->resolveStockLine->execute($product, [...$shared, ...$line]);
                    $cost = round($enteredCost > 0 ? $enteredCost : (float) $item->unit_cost, 2);

                    if ($cost <= 0) {
                        throw ValidationException::withMessages(['unit_cost' => "الصنف «{$item->name}» بدون تكلفة — أدخل تكلفة الوحدة."]);
                    }

                    return [$item, (float) $line['qty'], $cost];
                });

            foreach ($stockLines as [$item, $qty, $cost]) {
                $before = $this->stockValue->snapshot([$item->id]);
                $item->increment('quantity', $qty);
                $item->update(array_filter([
                    'unit_cost' => $cost,
                    'sell_price' => $shared['sell_price'] ?? null,
                    'location' => $shared['location'] ?? null,
                    'notes' => $shared['notes'] ?? null,
                ], fn ($v) => $v !== null && $v !== ''));

                $movement = $this->recordMovement->execute($item, StockMovementType::Opening, $qty, $cost, $item, null, [
                    'note' => $shared['notes'] ?? 'رصيد افتتاحي',
                ]);

                $this->autoPost->execute($movement, $item);
                $this->stockValue->postDifference($before, [$item->id => round($qty * $cost, 2)], $item->code);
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
