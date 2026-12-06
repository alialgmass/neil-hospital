<?php

namespace App\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Inventory\Models\InventoryItem;
use Stringable;

class GetLowStock implements Tool
{
    public function description(): Stringable|string
    {
        return 'Return inventory items whose current quantity is at or below their minimum quantity.';
    }

    public function handle(Request $request): Stringable|string
    {
        $items = InventoryItem::query()
            ->whereRaw('quantity <= min_quantity AND min_quantity > 0')
            ->orderBy('name')
            ->limit(25)
            ->get(['id', 'name', 'quantity', 'min_quantity', 'unit']);

        return json_encode($items->map(fn (InventoryItem $item): array => [
            'id' => $item->id,
            'name' => $item->name,
            'quantity' => (float) $item->quantity,
            'min_quantity' => (float) $item->min_quantity,
            'unit' => $item->unit_label,
        ])->all(), JSON_UNESCAPED_UNICODE);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
