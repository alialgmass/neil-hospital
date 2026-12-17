<?php

namespace Modules\Inventory\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Accounting\Actions\AutoPostPurchaseInvoiceAction;
use Modules\Admin\Services\ActivityLogService;
use Modules\Inventory\Enums\PurchasePayMethod;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\InventoryProduct;
use Modules\Inventory\Models\PurchaseInvoice;
use Modules\Inventory\Services\PurchaseInvoiceService;

/**
 * Store purchase invoice: catalog products (lenses by power, others by
 * quantity) are received onto their stock lines, the invoice is posted to
 * cash / bank / the supplier sub-ledger by pay method, and the invoice
 * discount is spread onto each line's stock cost.
 */
class CreateStorePurchaseInvoiceAction
{
    public function __construct(
        private readonly PurchaseInvoiceService $purchaseInvoiceService,
        private readonly ResolveStockLineAction $resolveStockLine,
        private readonly AutoPostPurchaseInvoiceAction $autoPost,
        private readonly ActivityLogService $activityLogService,
    ) {}

    /**
     * @param  array{supplier_id: string, supplier_invoice_no?: ?string, invoice_date: string, pay_method: string, discount?: float|string|null, notes?: ?string}  $data
     * @param  list<array{product_id: string, power?: mixed, cylinder?: mixed, axis?: mixed, lot_no?: ?string, expiry_date?: ?string, qty: float|string, unit_cost: float|string, sell_price?: float|string|null}>  $lines
     */
    public function execute(array $data, array $lines): PurchaseInvoice
    {
        return DB::transaction(function () use ($data, $lines) {
            $payMethod = PurchasePayMethod::from($data['pay_method']);
            $products = InventoryProduct::with(['category', 'lensType'])->findMany(collect($lines)->pluck('product_id'))->keyBy('id');

            $items = [];

            foreach ($lines as $line) {
                $product = $products[$line['product_id']];
                $stockLine = $this->resolveStockLine->execute($product, [...$line, 'supplier_id' => $data['supplier_id']]);

                $items[] = [
                    'item_id' => $stockLine->id,
                    'item_name' => $stockLine->name,
                    'power' => $stockLine->power,
                    'cylinder' => $stockLine->cylinder,
                    'axis' => $stockLine->axis,
                    'lot_no' => $stockLine->lot_no,
                    'qty' => (float) $line['qty'],
                    'unit_cost' => (float) $line['unit_cost'],
                    'sell_price' => isset($line['sell_price']) && $line['sell_price'] !== '' ? (float) $line['sell_price'] : null,
                    'expiry_date' => $line['expiry_date'] ?? null,
                ];

                $product->update(array_filter([
                    'default_cost' => (float) $line['unit_cost'],
                    'default_price' => $items[array_key_last($items)]['sell_price'],
                ], fn ($v) => $v !== null));

                $product->suppliers()->syncWithoutDetaching([$data['supplier_id']]);
            }

            $subtotal = collect($items)->sum(fn (array $i) => $i['qty'] * $i['unit_cost']);
            $discount = min((float) ($data['discount'] ?? 0), $subtotal);
            $total = $subtotal - $discount;

            $invoice = $this->purchaseInvoiceService->create([
                'invoice_no' => $this->purchaseInvoiceService->nextInvoiceNo(),
                'supplier_invoice_no' => $data['supplier_invoice_no'] ?? null,
                'supplier_id' => $data['supplier_id'],
                'invoice_date' => $data['invoice_date'],
                'pay_method' => $payMethod,
                'discount' => $discount,
                'paid_amount' => $payMethod === PurchasePayMethod::Credit ? 0 : $total,
                'notes' => $data['notes'] ?? null,
            ], $items);

            // The discount lowers what the stock actually cost: spread it pro-rata onto each line's unit cost.
            if ($discount > 0 && $subtotal > 0) {
                $factor = $total / $subtotal;

                foreach ($items as $item) {
                    InventoryItem::whereKey($item['item_id'])->update(['unit_cost' => round($item['unit_cost'] * $factor, 2)]);
                }
            }

            $this->autoPost->execute($invoice);

            $this->activityLogService->log(
                action: 'create',
                module: 'inventory',
                recordId: $invoice->id,
                description: "فاتورة شراء مخزن رقم {$invoice->invoice_no} ({$payMethod->label()}) بمبلغ {$invoice->total} ج",
            );

            return $invoice;
        });
    }
}
