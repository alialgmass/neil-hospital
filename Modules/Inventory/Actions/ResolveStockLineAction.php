<?php

namespace Modules\Inventory\Actions;

use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\InventoryProduct;
use Modules\Inventory\Support\LensPower;

/**
 * Finds the stock line (`inventory` row) for a product + power + cylinder +
 * axis + lot + expiry, creating it empty (quantity 0) when it doesn't exist.
 * Callers add the quantity themselves so each flow keeps its own costing.
 */
class ResolveStockLineAction
{
    /**
     * @param  array{power?: float|string|null, cylinder?: float|string|null, axis?: int|string|null, lot_no?: ?string, expiry_date?: ?string, unit_cost?: float|string|null, sell_price?: float|string|null, supplier_id?: ?string, location?: ?string}  $line
     */
    public function execute(InventoryProduct $product, array $line): InventoryItem
    {
        $product->loadMissing(['category', 'lensType']);

        $hasPowers = $product->hasPowers();
        $power = $hasPowers && isset($line['power']) && $line['power'] !== '' ? round((float) $line['power'], 2) : null;
        $cylinder = $hasPowers && $product->is_toric && isset($line['cylinder']) && $line['cylinder'] !== '' ? round((float) $line['cylinder'], 2) : null;
        $axis = $cylinder !== null && ! empty($line['axis']) ? (int) $line['axis'] : null;
        $lot = ! empty($line['lot_no']) ? trim((string) $line['lot_no']) : null;
        $expiry = ! empty($line['expiry_date']) ? (string) $line['expiry_date'] : null;

        $existing = InventoryItem::query()
            ->where('product_id', $product->id)
            ->where(fn ($q) => $power === null ? $q->whereNull('power') : $q->where('power', $power))
            ->where(fn ($q) => $cylinder === null ? $q->whereNull('cylinder') : $q->where('cylinder', $cylinder))
            ->where(fn ($q) => $axis === null ? $q->whereNull('axis') : $q->where('axis', $axis))
            ->where(fn ($q) => $lot === null ? $q->whereNull('lot_no') : $q->where('lot_no', $lot))
            ->where(fn ($q) => $expiry === null ? $q->whereNull('expiry_date') : $q->whereDate('expiry_date', $expiry))
            ->lockForUpdate()
            ->first();

        if ($existing) {
            if (! $existing->is_active) {
                $existing->update(['is_active' => true]);
            }

            return $existing;
        }

        $sibling = InventoryItem::where('product_id', $product->id)->latest()->first();

        return InventoryItem::create([
            'product_id' => $product->id,
            'name' => LensPower::lineName($product->displayName(), $power, $cylinder, $axis),
            'code' => $this->uniqueCode($product, $power, $cylinder),
            'category' => $product->category->item_category,
            'unit' => $product->unit,
            'power' => $power,
            'cylinder' => $cylinder,
            'axis' => $axis,
            'lot_no' => $lot,
            'expiry_date' => $expiry,
            'quantity' => 0,
            'min_quantity' => $product->min_quantity ?? 0,
            'unit_cost' => $line['unit_cost'] ?? $product->default_cost ?? 0,
            'sell_price' => $line['sell_price'] ?? $product->default_price ?? $sibling?->sell_price ?? 0,
            'supplier_id' => $line['supplier_id'] ?? null,
            'location' => $line['location'] ?? $sibling?->location,
            'is_active' => true,
        ]);
    }

    private function uniqueCode(InventoryProduct $product, ?float $power, ?float $cylinder): string
    {
        $base = $product->code;

        if ($power !== null) {
            $base .= '-'.LensPower::codeToken($power);
        }

        if ($cylinder !== null) {
            $base .= 'C'.LensPower::codeToken($cylinder);
        }

        $code = $base;
        $suffix = 1;

        while (InventoryItem::where('code', $code)->exists()) {
            $suffix++;
            $code = "{$base}-{$suffix}";
        }

        return $code;
    }
}
