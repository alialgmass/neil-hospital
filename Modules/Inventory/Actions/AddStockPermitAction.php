<?php

namespace Modules\Inventory\Actions;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Actions\AutoPostStockReceiptAction;
use Modules\Admin\Services\ActivityLogService;
use Modules\Inventory\Enums\PermitType;
use Modules\Inventory\Enums\StockPermitSource;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\StockPermit;
use Modules\Inventory\Models\Supplier;
use Modules\Inventory\Services\InventoryService;
use Modules\Inventory\Services\StockValueService;

class AddStockPermitAction
{
    private const MAX_ATTEMPTS = 3;

    public function __construct(
        private readonly InventoryService $inventoryService,
        private readonly ActivityLogService $activityLogService,
        private readonly RecordStockMovementAction $recordMovement,
        private readonly AutoPostStockReceiptAction $autoPost,
        private readonly StockValueService $stockValue,
    ) {}

    /**
     * Receive goods into stock and post them at cost against where they came
     * from (AutoPostStockReceiptAction).
     *
     * @param  array{source: string, supplier_id?: ?string, department?: ?string, reason?: ?string, notes?: ?string}  $data
     * @param  list<array{item_id: string, qty: float|string, unit_cost?: float|string|null, item_name?: ?string}>  $items
     *
     * @throws ValidationException when a line has no cost, or the source is incomplete
     */
    public function execute(array $data, array $items): StockPermit
    {
        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            try {
                return $this->attempt($data, $items);
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt === self::MAX_ATTEMPTS || ! str_contains($e->getMessage(), 'permit_no')) {
                    throw ValidationException::withMessages([
                        'items' => 'تعذر إصدار رقم الإذن بسبب طلب متزامن، يرجى المحاولة مرة أخرى.',
                    ]);
                }
            }
        }

        throw ValidationException::withMessages([
            'items' => 'تعذر إصدار رقم الإذن بسبب طلب متزامن، يرجى المحاولة مرة أخرى.',
        ]);
    }

    private function attempt(array $data, array $items): StockPermit
    {
        return DB::transaction(function () use ($data, $items) {
            $lines = $this->costedLines($items);
            $this->ensurePostable(new StockPermit($data), $lines);
            $before = $this->stockValue->snapshot(array_column($lines, 'item_id'));

            $permit = StockPermit::create([
                ...$data,
                'type' => PermitType::In,
                'permit_no' => $this->generatePermitNo(),
                'created_by' => auth()->id(),
            ]);

            foreach ($lines as $line) {
                $permit->items()->create($line);
                $this->inventoryService->adjustQuantity($line['item_id'], $line['qty']);

                // Goods received on an empty line set its cost, like a purchase does.
                InventoryItem::whereKey($line['item_id'])
                    ->where(fn ($query) => $query->whereNull('unit_cost')->orWhere('unit_cost', '<=', 0)->orWhere('quantity', '<=', $line['qty']))
                    ->update(['unit_cost' => $line['unit_cost']]);

                $this->recordMovement->execute(
                    InventoryItem::findOrFail($line['item_id']),
                    $permit->source->movementType(),
                    $line['qty'],
                    $line['unit_cost'],
                    $permit,
                    $permit->permit_no,
                    ['note' => $permit->reason, 'department' => $permit->department],
                );
            }

            $this->autoPost->execute($permit->load('items'));
            $this->stockValue->postDifference(
                $before,
                collect($lines)->groupBy('item_id')->map(fn ($group): float => $group->sum(fn (array $line): float => round($line['qty'] * $line['unit_cost'], 2)))->all(),
                $permit->permit_no,
            );

            if ($permit->source === StockPermitSource::Supplier) {
                Supplier::whereKey($permit->supplier_id)->increment('balance', collect($lines)->sum(fn (array $line): float => round($line['qty'] * $line['unit_cost'], 2)));
            }

            $this->activityLogService->log(
                action: 'add',
                module: 'inventory',
                recordId: $permit->id,
                description: "إذن إضافة مخزون رقم {$permit->permit_no}",
            );

            return $permit->load('items');
        });
    }

    /**
     * Each line at the entered cost, or the item's current one. Stock with no
     * cost would never reach the ledger, so it is refused.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array{item_id: string, item_name: string, qty: float, unit_cost: float}>
     *
     * @throws ValidationException
     */
    private function costedLines(array $items): array
    {
        $inventoryItems = InventoryItem::findMany(array_column($items, 'item_id'))->keyBy('id');

        return array_values(array_map(function (array $line) use ($inventoryItems): array {
            $item = $inventoryItems->get($line['item_id'] ?? null);

            if ($item === null) {
                throw ValidationException::withMessages(['items' => 'اختر صنفًا من المخزن لكل سطر.']);
            }

            $unitCost = round((float) ($line['unit_cost'] ?? 0) ?: (float) $item->unit_cost, 2);

            if ($unitCost <= 0) {
                throw ValidationException::withMessages(['items' => "الصنف «{$item->name}» بدون تكلفة — أدخل تكلفة الوحدة."]);
            }

            return [
                'item_id' => $item->id,
                'item_name' => $item->name,
                'qty' => abs((float) $line['qty']),
                'unit_cost' => $unitCost,
            ];
        }, $items));
    }

    /**
     * The stock tables don't roll back: everything the entry needs is checked
     * before any quantity moves.
     *
     * @param  list<array{item_id: string, item_name: string, qty: float, unit_cost: float}>  $lines
     *
     * @throws ValidationException
     */
    private function ensurePostable(StockPermit $permit, array $lines): void
    {
        if ($permit->source === null) {
            throw ValidationException::withMessages(['source' => 'حدد مصدر البضاعة.']);
        }

        if ($permit->source === StockPermitSource::Supplier && blank($permit->supplier_id)) {
            throw ValidationException::withMessages(['supplier_id' => 'اختر المورد.']);
        }

        $this->autoPost->inventoryAccount();

        foreach (InventoryItem::findMany(array_column($lines, 'item_id')) as $item) {
            $this->autoPost->creditAccountId($permit, $item);
        }
    }

    private function generatePermitNo(): string
    {
        $prefix = 'IN-'.date('Y').'-';

        $last = StockPermit::where('type', 'in')
            ->where('permit_no', 'like', $prefix.'%')
            ->lockForUpdate()
            ->orderByDesc('permit_no')
            ->value('permit_no');

        $seq = $last ? ((int) substr($last, -5) + 1) : 1;

        return $prefix.str_pad($seq, 5, '0', STR_PAD_LEFT);
    }
}
