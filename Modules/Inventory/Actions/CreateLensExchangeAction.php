<?php

namespace Modules\Inventory\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Actions\AutoPostLensExchangeAction;
use Modules\Admin\Services\ActivityLogService;
use Modules\Inventory\Enums\ExchangeDirection;
use Modules\Inventory\Enums\StockMovementType;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\InventoryProduct;
use Modules\Inventory\Models\LensExchange;
use Modules\Inventory\Models\Supplier;
use Modules\Inventory\Services\StockValueService;
use Modules\Inventory\Support\DocumentNumber;

/**
 * Swap lenses with another hospital: what we give leaves our stock at its
 * cost, what we receive enters at the cost entered for it; the difference
 * stays on the party's balance until a later swap evens it out.
 */
class CreateLensExchangeAction
{
    public function __construct(
        private readonly ResolveStockLineAction $resolveStockLine,
        private readonly RecordStockMovementAction $recordMovement,
        private readonly AutoPostLensExchangeAction $autoPost,
        private readonly StockValueService $stockValue,
        private readonly ActivityLogService $activityLogService,
    ) {}

    /**
     * @param  array{supplier_id: string, exchange_date: string, notes?: ?string}  $data
     * @param  list<array{item_id: string, qty: float|string}>  $outLines
     * @param  list<array{product_id: string, power?: mixed, cylinder?: mixed, lot_no?: ?string, expiry_date?: ?string, qty: float|string, unit_cost: float|string}>  $inLines
     */
    public function execute(array $data, array $outLines, array $inLines): LensExchange
    {
        if ($outLines === [] && $inLines === []) {
            throw ValidationException::withMessages(['out' => 'مفيش عدسات في الاستبدال.']);
        }

        return DB::transaction(function () use ($data, $outLines, $inLines) {
            $exchange = LensExchange::create([
                ...$data,
                'exchange_no' => DocumentNumber::next(LensExchange::class, 'exchange_no', 'EX'),
                'created_by' => auth()->id(),
            ]);

            $outValue = 0.0;
            $inValue = 0.0;
            $note = 'استبدال مع جهة'.(! empty($data['notes']) ? ' — '.$data['notes'] : '');

            foreach ($outLines as $line) {
                $item = InventoryItem::whereKey($line['item_id'])->lockForUpdate()->firstOrFail();
                $qty = (float) $line['qty'];

                if ($qty > (float) $item->quantity) {
                    throw ValidationException::withMessages([
                        'out' => "الرصيد مش كفاية: {$item->name} (المتاح {$item->quantity}).",
                    ]);
                }

                $item->decrement('quantity', $qty);
                $this->addLine($exchange, $item, ExchangeDirection::Out, $qty, (float) $item->unit_cost);
                $this->recordMovement->execute($item, StockMovementType::ExchangeOut, $qty, (float) $item->unit_cost, $exchange, $exchange->exchange_no, [
                    'date' => $data['exchange_date'],
                    'note' => $note,
                ]);

                $outValue += $qty * (float) $item->unit_cost;
            }

            $products = InventoryProduct::with(['category', 'lensType'])->findMany(collect($inLines)->pluck('product_id'))->keyBy('id');

            foreach ($inLines as $line) {
                $qty = (float) $line['qty'];
                $cost = (float) $line['unit_cost'];
                $item = $this->resolveStockLine->execute($products[$line['product_id']], [...$line, 'unit_cost' => $cost]);

                $before = $this->stockValue->snapshot([$item->id]);
                $item->increment('quantity', $qty);

                if ((float) $item->unit_cost <= 0) {
                    $item->update(['unit_cost' => $cost]);
                }

                $this->stockValue->postDifference($before, [$item->id => round($qty * $cost, 2)], $exchange->exchange_no);

                $this->addLine($exchange, $item, ExchangeDirection::In, $qty, $cost);
                $this->recordMovement->execute($item, StockMovementType::ExchangeIn, $qty, $cost, $exchange, $exchange->exchange_no, [
                    'date' => $data['exchange_date'],
                    'note' => $note,
                ]);

                $inValue += $qty * $cost;
            }

            $exchange->update(['out_value' => round($outValue, 2), 'in_value' => round($inValue, 2)]);

            // supplier.balance = what we owe the party: lenses received add to it, lenses given reduce it.
            Supplier::whereKey($exchange->supplier_id)->increment('balance', round($inValue - $outValue, 2));

            $this->autoPost->execute($exchange);

            $this->activityLogService->log(
                action: 'create',
                module: 'inventory',
                recordId: $exchange->id,
                description: "استبدال عدسات رقم {$exchange->exchange_no}",
            );

            return $exchange->load('items');
        });
    }

    private function addLine(LensExchange $exchange, InventoryItem $item, ExchangeDirection $direction, float $qty, float $cost): void
    {
        $exchange->items()->create([
            'item_id' => $item->id,
            'direction' => $direction,
            'item_name' => $item->name,
            'qty' => $qty,
            'unit_cost' => $cost,
        ]);
    }
}
