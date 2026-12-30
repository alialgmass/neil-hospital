<?php

namespace Modules\Inventory\Actions;

use Illuminate\Validation\ValidationException;
use Modules\Inventory\Enums\ItemCategory;
use Modules\Inventory\Enums\ItemUnit;
use Modules\Inventory\Models\InventoryItem;

/**
 * An invoice debits the inventory account for every line, so every line must
 * reach a stock item: a name typed without picking an item is matched to the
 * item with that name, or added to the store as a new one.
 */
class ResolvePurchaseLinesAction
{
    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, array<string, mixed>>
     *
     * @throws ValidationException when several items carry the typed name
     */
    public function execute(array $lines, ?string $supplierId = null): array
    {
        // Matched first: nothing is added unless every line can be resolved.
        $matches = array_map(fn (array $line): ?InventoryItem => empty($line['item_id']) ? $this->match(trim($line['item_name'])) : null, $lines);
        $added = [];

        foreach ($lines as $index => $line) {
            if (! empty($line['item_id'])) {
                continue;
            }

            $name = trim($line['item_name']);
            $item = $matches[$index] ?? $added[$name] ??= InventoryItem::create([
                'name' => $name,
                'category' => ItemCategory::Medical,
                'unit' => ItemUnit::Piece,
                'quantity' => 0,
                'unit_cost' => 0,
                'sell_price' => $line['sell_price'] ?? 0,
                'supplier_id' => $supplierId,
                'is_active' => true,
            ]);

            if (! $item->is_active) {
                $item->update(['is_active' => true]);
            }

            $lines[$index]['item_id'] = $item->id;
        }

        return $lines;
    }

    private function match(string $name): ?InventoryItem
    {
        $items = InventoryItem::where('name', $name)->get();
        $active = $items->where('is_active', true);
        $candidates = $active->isNotEmpty() ? $active : $items;

        if ($candidates->count() > 1) {
            throw ValidationException::withMessages([
                'items' => "فيه أكتر من صنف باسم «{$name}» — اختار الصنف المطلوب من القائمة.",
            ]);
        }

        return $candidates->first();
    }
}
