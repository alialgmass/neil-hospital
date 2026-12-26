<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\AuthorizesTool;
use App\Ai\Tools\Contracts\RequiresPermission;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Inventory\Models\InventoryItem;
use Stringable;

class GetLowStock implements RequiresPermission, Tool
{
    use AuthorizesTool;

    private const LIMIT = 25;

    public function permissions(): array
    {
        return ['inventory.view'];
    }

    public function description(): Stringable|string
    {
        return 'Return inventory items whose current quantity is at or below their minimum quantity. Optional name search.';
    }

    public function handle(Request $request): Stringable|string
    {
        if ($denied = $this->denied()) {
            return $denied;
        }

        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $query = InventoryItem::query()
            ->whereRaw('quantity <= min_quantity AND min_quantity > 0')
            ->when(filled($data['search'] ?? null), fn ($q) => $q->where('name', 'like', '%'.$data['search'].'%'));

        $total = (clone $query)->count();

        $items = $query
            ->orderBy('name')
            ->limit(self::LIMIT)
            ->get(['id', 'name', 'quantity', 'min_quantity', 'unit']);

        return $this->json([
            'total' => $total,
            'truncated' => $total > $items->count(),
            'items' => $items->map(fn (InventoryItem $item): array => [
                'id' => $item->id,
                'name' => $item->name,
                'quantity' => (float) $item->quantity,
                'min_quantity' => (float) $item->min_quantity,
                'unit' => $item->unit_label,
            ])->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'search' => $schema->string()->nullable()->description('Optional item name search.'),
        ];
    }
}
