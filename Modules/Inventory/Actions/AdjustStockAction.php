<?php

namespace Modules\Inventory\Actions;

use App\Enums\Department;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Actions\AutoPostStockAdjustmentAction;
use Modules\Admin\Services\ActivityLogService;
use Modules\Inventory\Enums\StockAdjustmentKind;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\StockMovement;

/**
 * Single stock-line adjustment from the store screen: a return from a
 * department, a count surplus, or a shortage / damaged write-off.
 */
class AdjustStockAction
{
    public function __construct(
        private readonly RecordStockMovementAction $recordMovement,
        private readonly AutoPostStockAdjustmentAction $autoPost,
        private readonly ActivityLogService $activityLogService,
    ) {}

    public function execute(InventoryItem $item, StockAdjustmentKind $kind, float $qty, ?Department $department, ?string $note): StockMovement
    {
        return DB::transaction(function () use ($item, $kind, $qty, $department, $note) {
            $item = InventoryItem::whereKey($item->id)->lockForUpdate()->firstOrFail();
            $type = $kind->movementType();

            if (! $type->isInbound() && $qty > (float) $item->quantity) {
                throw ValidationException::withMessages(['qty' => "الرصيد مش كفاية (المتاح {$item->quantity})."]);
            }

            if ($type->isInbound() && (float) $item->unit_cost <= 0) {
                throw ValidationException::withMessages(['qty' => "الصنف «{$item->name}» بدون تكلفة — سجّل سعر الشراء من «تعديل» الأول."]);
            }

            $type->isInbound() ? $item->increment('quantity', $qty) : $item->decrement('quantity', $qty);

            $movement = $this->recordMovement->execute($item, $type, $qty, (float) $item->unit_cost, $item, null, [
                'department' => $department,
                'note' => $note,
            ]);

            $this->autoPost->execute($movement, $item, $department);

            $this->activityLogService->log(
                action: 'adjust',
                module: 'inventory',
                recordId: $item->id,
                description: "{$kind->label()} — {$item->name}: {$qty}",
            );

            return $movement;
        });
    }
}
