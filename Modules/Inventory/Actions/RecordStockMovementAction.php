<?php

namespace Modules\Inventory\Actions;

use Illuminate\Database\Eloquent\Model;
use Modules\Inventory\Enums\StockMovementType;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\StockMovement;

/**
 * Appends one row to the store's movement log (حركة المخزن). The quantity is
 * stored signed: positive for inbound types, negative for outbound ones.
 */
class RecordStockMovementAction
{
    /**
     * @param  array{department?: mixed, patient_name?: ?string, file_no?: ?string, note?: ?string, date?: ?string}  $extra
     */
    public function execute(
        InventoryItem $item,
        StockMovementType $type,
        float $qty,
        float $unitCost,
        ?Model $reference = null,
        ?string $voucherNo = null,
        array $extra = [],
    ): StockMovement {
        $qty = abs($qty);

        return StockMovement::create([
            'item_id' => $item->id,
            'item_name' => $item->name,
            'type' => $type,
            'qty' => $type->isInbound() ? $qty : -$qty,
            'unit_cost' => round($unitCost, 2),
            'voucher_no' => $voucherNo,
            'reference_type' => $reference?->getMorphClass(),
            'reference_id' => $reference?->getKey(),
            'department' => $extra['department'] ?? null,
            'patient_name' => $extra['patient_name'] ?? null,
            'file_no' => $extra['file_no'] ?? null,
            'note' => isset($extra['note']) ? mb_substr((string) $extra['note'], 0, 255) : null,
            'created_by' => auth()->id(),
            'moved_at' => $extra['date'] ?? now()->toDateString(),
        ]);
    }
}
