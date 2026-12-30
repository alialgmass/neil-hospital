<?php

namespace Modules\Inventory\Services;

use Modules\Accounting\Actions\AutoPostStockRevaluationAction;
use Modules\Inventory\Models\InventoryItem;

/**
 * Keeps the inventory account equal to the stock's value (quantity × unit
 * cost). A stock line carries one unit cost — the latest one — so receiving
 * at a new price, or editing the cost, also changes the value of the quantity
 * already held. Take a snapshot before the change, then post what the
 * document's own entry didn't cover.
 */
class StockValueService
{
    public function __construct(private readonly AutoPostStockRevaluationAction $autoPost) {}

    /**
     * @param  iterable<int, ?string>  $itemIds
     * @return array<string, array{quantity: float, unit_cost: float}>
     */
    public function snapshot(iterable $itemIds): array
    {
        $ids = collect($itemIds)->filter()->unique()->values();

        return InventoryItem::whereKey($ids)->lockForUpdate()->get()
            ->each(fn (InventoryItem $item) => $this->autoPost->ensurePostable($item))
            ->mapWithKeys(fn (InventoryItem $item): array => [$item->id => [
                'quantity' => (float) $item->quantity,
                'unit_cost' => (float) $item->unit_cost,
            ]])
            ->all();
    }

    /**
     * @param  array<string, array{quantity: float, unit_cost: float}>  $before
     * @param  array<string, float>  $posted  What the document itself posts to the inventory account, per item.
     */
    public function postDifference(array $before, array $posted = [], ?string $reference = null): void
    {
        foreach (InventoryItem::findMany(array_keys($before)) as $item) {
            ['quantity' => $quantity, 'unit_cost' => $unitCost] = $before[$item->id];

            $change = round((float) $item->quantity * (float) $item->unit_cost, 2) - round($quantity * $unitCost, 2);

            $this->autoPost->execute(
                $item,
                round($change - ($posted[$item->id] ?? 0), 2),
                $unitCost <= 0 && $quantity > 0,
                $reference,
            );
        }
    }
}
