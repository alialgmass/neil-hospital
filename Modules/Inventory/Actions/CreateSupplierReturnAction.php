<?php

namespace Modules\Inventory\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Actions\AutoPostSupplierReturnAction;
use Modules\Admin\Services\ActivityLogService;
use Modules\Inventory\Enums\ReturnSettlement;
use Modules\Inventory\Enums\StockMovementType;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\Supplier;
use Modules\Inventory\Models\SupplierReturn;
use Modules\Inventory\Support\DocumentNumber;

/**
 * Item-level purchase return: picked stock lines go back to the supplier at
 * their stock cost, settled against the supplier's balance or refunded.
 */
class CreateSupplierReturnAction
{
    public function __construct(
        private readonly AutoPostSupplierReturnAction $autoPost,
        private readonly RecordStockMovementAction $recordMovement,
        private readonly ActivityLogService $activityLogService,
    ) {}

    /**
     * @param  array{supplier_id: string, return_date: string, reason: string, settlement: string, notes?: ?string}  $data
     * @param  list<array{item_id: string, qty: float|string}>  $lines
     */
    public function execute(array $data, array $lines): SupplierReturn
    {
        return DB::transaction(function () use ($data, $lines) {
            $return = SupplierReturn::create([
                ...$data,
                'return_no' => DocumentNumber::next(SupplierReturn::class, 'return_no', 'RT'),
                'total' => 0,
                'created_by' => auth()->id(),
            ]);

            $total = 0.0;

            foreach ($lines as $line) {
                $item = InventoryItem::whereKey($line['item_id'])->lockForUpdate()->firstOrFail();
                $qty = (float) $line['qty'];

                if ($qty > (float) $item->quantity) {
                    throw ValidationException::withMessages([
                        'lines' => "الكمية المرتجعة من {$item->name} ({$qty}) أكبر من الرصيد ({$item->quantity}).",
                    ]);
                }

                $item->decrement('quantity', $qty);
                $return->items()->create([
                    'item_id' => $item->id,
                    'item_name' => $item->name,
                    'qty' => $qty,
                    'unit_cost' => $item->unit_cost,
                ]);

                $this->recordMovement->execute($item, StockMovementType::SupplierReturn, $qty, (float) $item->unit_cost, $return, $return->return_no, [
                    'date' => $data['return_date'],
                    'note' => 'مرتجع لمورد — '.$return->reason->label(),
                ]);

                $total += $qty * (float) $item->unit_cost;
            }

            $return->update(['total' => round($total, 2)]);

            if ($return->settlement === ReturnSettlement::Payable) {
                Supplier::whereKey($return->supplier_id)->decrement('balance', round($total, 2));
            }

            $this->autoPost->execute($return);

            $this->activityLogService->log(
                action: 'create',
                module: 'inventory',
                recordId: $return->id,
                description: "مرتجع مشتريات رقم {$return->return_no} بقيمة {$return->total} ج",
            );

            return $return->load('items');
        });
    }
}
