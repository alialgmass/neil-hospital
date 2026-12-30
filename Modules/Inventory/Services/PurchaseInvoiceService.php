<?php

namespace Modules\Inventory\Services;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Actions\AutoPostPurchaseInvoiceAction;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\JournalService;
use Modules\Inventory\Actions\RecordStockMovementAction;
use Modules\Inventory\Actions\ResolvePurchaseLinesAction;
use Modules\Inventory\Enums\InvoiceStatus;
use Modules\Inventory\Enums\StockMovementType;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\PurchaseInvoice;
use Modules\Inventory\Models\Supplier;

class PurchaseInvoiceService
{
    public function __construct(
        private readonly AutoPostPurchaseInvoiceAction $autoPost,
        private readonly JournalService $journalService,
        private readonly RecordStockMovementAction $recordMovement,
        private readonly StockValueService $stockValue,
        private readonly ResolvePurchaseLinesAction $resolveLines,
    ) {}

    /** Next sequential "PI-0001" style invoice number. */
    public function nextInvoiceNo(): string
    {
        $last = PurchaseInvoice::where('invoice_no', 'like', 'PI-%')->max('invoice_no');

        if ($last && preg_match('/(\d+)$/', $last, $m)) {
            return 'PI-'.str_pad((int) $m[1] + 1, 4, '0', STR_PAD_LEFT);
        }

        return 'PI-0001';
    }

    public function list(array $filters = [], int $perPage = 30): LengthAwarePaginator
    {
        return PurchaseInvoice::query()
            ->with(['supplier', 'creator', 'items'])
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('invoice_date', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('invoice_date', '<=', $v))
            ->when($filters['search'] ?? null, function ($q, $v) {
                $q->where(function ($iq) use ($v) {
                    $iq->where('invoice_no', 'like', "%{$v}%")
                        ->orWhereHas('supplier', fn ($sq) => $sq->where('name', 'like', "%{$v}%"))
                        ->orWhereHas('items', fn ($itq) => $itq->where('item_name', 'like', "%{$v}%"));
                });
            })
            ->orderByDesc('invoice_date')
            ->paginate($perPage)
            ->withQueryString();
    }

    public function create(array $data, array $items): PurchaseInvoice
    {
        return DB::transaction(function () use ($data, $items) {
            $subtotal = collect($items)->sum(fn ($i) => $i['qty'] * $i['unit_cost']);
            $discount = (float) ($data['discount'] ?? 0);
            $total = $subtotal - $discount;
            $paidAmount = (float) ($data['paid_amount'] ?? 0);
            $remaining = $total - $paidAmount;

            $status = InvoiceStatus::Partial;
            if ($remaining <= 0) {
                $status = InvoiceStatus::Paid;
            } elseif ($paidAmount <= 0) {
                $status = InvoiceStatus::Unpaid;
            }

            $this->autoPost->ensurePostable(new PurchaseInvoice([...$data, 'total' => $total, 'paid_amount' => $paidAmount]));
            $items = $this->resolveLines->execute($items, $data['supplier_id'] ?? null);
            $before = $this->stockValue->snapshot(array_column($items, 'item_id'));

            $invoice = PurchaseInvoice::create([
                ...$data,
                'subtotal' => $subtotal,
                'discount' => $discount,
                'total' => $total,
                'remaining' => $remaining,
                'status' => $status,
                'created_by' => auth()->id(),
            ]);

            foreach ($items as $item) {
                $invoice->items()->create([
                    'item_id' => $item['item_id'] ?? null,
                    'item_name' => $item['item_name'],
                    'power' => $item['power'] ?? null,
                    'cylinder' => $item['cylinder'] ?? null,
                    'axis' => $item['axis'] ?? null,
                    'lot_no' => $item['lot_no'] ?? null,
                    'qty' => $item['qty'],
                    'unit_cost' => $item['unit_cost'],
                    'sell_price' => $item['sell_price'] ?? null,
                    'expiry_date' => $item['expiry_date'] ?? null,
                    'total' => $item['qty'] * $item['unit_cost'],
                ]);

                // Update stock quantity and refresh the item's live prices so
                // future consumption (surgery supplies, etc.) uses the latest
                // purchase/sell price. Historical invoice lines above already
                // keep their own snapshot and are unaffected by this.
                if (! empty($item['item_id'])) {
                    $this->applyItemQuantityAndPrices($item['item_id'], (float) $item['qty'], $item, $invoice, $this->netFactor($subtotal, $total));
                }
            }

            $this->stockValue->postDifference($before, $this->netCostByItem($items, $subtotal, $total), $invoice->invoice_no);

            // Update supplier balance
            if ($invoice->supplier_id) {
                Supplier::where('id', $invoice->supplier_id)->increment('balance', $invoice->remaining);
            }

            return $invoice->load(['items.inventoryItem', 'supplier']);
        });
    }

    public function getActiveSuppliers()
    {
        return Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name']);
    }

    /**
     * Update an invoice's header and line items. Reverses the original
     * items' stock impact before applying the new ones, adjusts the
     * supplier balance by the delta, and reverses + reposts accounting if
     * the invoice had already been journaled.
     *
     * @throws ValidationException if reducing a line's quantity below what
     *                             has already been consumed from stock.
     */
    public function update(string $id, array $data, array $items): PurchaseInvoice
    {
        return DB::transaction(function () use ($id, $data, $items) {
            /** @var PurchaseInvoice $invoice */
            $invoice = PurchaseInvoice::with('items')->lockForUpdate()->findOrFail($id);
            $oldRemaining = (float) $invoice->remaining;
            $oldLines = $invoice->items->toArray();
            $oldCosts = $this->netCostByItem($oldLines, (float) $invoice->subtotal, (float) $invoice->total);

            $subtotal = collect($items)->sum(fn ($i) => $i['qty'] * $i['unit_cost']);
            $discount = (float) ($data['discount'] ?? 0);
            $total = $subtotal - $discount;
            $paidAmount = (float) ($data['paid_amount'] ?? 0);
            $remaining = $total - $paidAmount;

            $status = InvoiceStatus::Partial;
            if ($remaining <= 0) {
                $status = InvoiceStatus::Paid;
            } elseif ($paidAmount <= 0) {
                $status = InvoiceStatus::Unpaid;
            }

            $this->autoPost->ensurePostable((clone $invoice)->fill([
                'supplier_id' => array_key_exists('supplier_id', $data) ? $data['supplier_id'] : $invoice->supplier_id,
                'total' => $total,
                'paid_amount' => $paidAmount,
            ]));
            $items = $this->resolveLines->execute($items, $data['supplier_id'] ?? $invoice->supplier_id);
            $before = $this->stockValue->snapshot([...array_column($oldLines, 'item_id'), ...array_column($items, 'item_id')]);

            $this->reverseItemQuantities($invoice);
            $invoice->items()->delete();

            $invoice->update([
                'invoice_no' => $data['invoice_no'] ?? $invoice->invoice_no,
                // An edit that doesn't send the supplier keeps it (a credit invoice must keep its supplier sub-ledger).
                'supplier_id' => array_key_exists('supplier_id', $data) ? $data['supplier_id'] : $invoice->supplier_id,
                'invoice_date' => $data['invoice_date'],
                'notes' => $data['notes'] ?? null,
                'subtotal' => $subtotal,
                'discount' => $discount,
                'total' => $total,
                'paid_amount' => $paidAmount,
                'remaining' => $remaining,
                'status' => $status,
            ]);

            foreach ($items as $item) {
                $invoice->items()->create([
                    'item_id' => $item['item_id'] ?? null,
                    'item_name' => $item['item_name'],
                    'power' => $item['power'] ?? null,
                    'cylinder' => $item['cylinder'] ?? null,
                    'axis' => $item['axis'] ?? null,
                    'lot_no' => $item['lot_no'] ?? null,
                    'qty' => $item['qty'],
                    'unit_cost' => $item['unit_cost'],
                    'sell_price' => $item['sell_price'] ?? null,
                    'expiry_date' => $item['expiry_date'] ?? null,
                    'total' => $item['qty'] * $item['unit_cost'],
                ]);

                if (! empty($item['item_id'])) {
                    $this->applyItemQuantityAndPrices($item['item_id'], (float) $item['qty'], $item, $invoice, $this->netFactor($subtotal, $total));
                }
            }

            if ($invoice->supplier_id) {
                Supplier::where('id', $invoice->supplier_id)->increment('balance', $remaining - $oldRemaining);
            }

            $this->reverseAndRepostAccounting($invoice->fresh());

            $newCosts = $this->netCostByItem($items, $subtotal, $total);
            $this->stockValue->postDifference(
                $before,
                collect($before)->map(fn (array $line, string $itemId): float => ($newCosts[$itemId] ?? 0) - ($oldCosts[$itemId] ?? 0))->all(),
                $invoice->invoice_no,
            );

            return $invoice->fresh()->load(['items.inventoryItem', 'supplier']);
        });
    }

    /**
     * Delete an invoice: reverses its stock and accounting impact first,
     * then removes the invoice and its line items.
     *
     * @throws ValidationException if the invoice's received stock has
     *                             already been partly consumed below its
     *                             received quantities.
     */
    public function delete(string $id): void
    {
        DB::transaction(function () use ($id) {
            /** @var PurchaseInvoice $invoice */
            $invoice = PurchaseInvoice::with('items')->lockForUpdate()->findOrFail($id);
            $costs = $this->netCostByItem($invoice->items->toArray(), (float) $invoice->subtotal, (float) $invoice->total);
            $before = $this->stockValue->snapshot(array_keys($costs));

            $this->reverseItemQuantities($invoice);

            if ($invoice->supplier_id) {
                Supplier::where('id', $invoice->supplier_id)->decrement('balance', (float) $invoice->remaining);
            }

            $this->reverseJournalEntry($invoice);
            $this->stockValue->postDifference($before, array_map(fn (float $cost): float => -$cost, $costs), $invoice->invoice_no);

            $invoice->items()->delete();
            $invoice->delete();
        });
    }

    /**
     * Subtract each line's received quantity back out of stock, refusing if
     * that would push any item's quantity negative (i.e. some of it has
     * already been consumed/sold below the received amount).
     */
    private function reverseItemQuantities(PurchaseInvoice $invoice): void
    {
        foreach ($invoice->items as $item) {
            if (! $item->item_id) {
                continue;
            }

            $inventoryItem = InventoryItem::whereKey($item->item_id)->lockForUpdate()->first();

            if (! $inventoryItem) {
                continue;
            }

            if ((float) $inventoryItem->quantity - (float) $item->qty < 0) {
                throw ValidationException::withMessages([
                    'items' => "لا يمكن تعديل/حذف الفاتورة: كمية الصنف \"{$inventoryItem->name}\" المتبقية أقل من الكمية المستلمة في هذه الفاتورة (تم صرف جزء منها).",
                ]);
            }

            $inventoryItem->decrement('quantity', (float) $item->qty);

            $this->recordMovement->execute(
                $inventoryItem,
                StockMovementType::PurchaseCancel,
                (float) $item->qty,
                (float) $item->unit_cost,
                $invoice,
                $invoice->invoice_no,
                ['note' => 'عكس فاتورة شراء '.$invoice->invoice_no],
            );
        }
    }

    /**
     * Increment stock and refresh the item's live unit_cost/sell_price to
     * the values just entered on this invoice line. This only affects
     * future lookups of the item (e.g. future surgery supply recording or
     * future purchase invoices) — it never rewrites this or any other
     * already-saved purchase_invoice_items row, and never touches supply
     * consumption already recorded against past operations. The invoice
     * discount lowers what the stock actually cost, so it is spread onto it.
     */
    private function applyItemQuantityAndPrices(string $itemId, float $qty, array $item, PurchaseInvoice $invoice, float $netFactor): void
    {
        InventoryItem::whereKey($itemId)->increment('quantity', $qty);

        $priceUpdates = [];

        if (array_key_exists('unit_cost', $item) && $item['unit_cost'] !== null) {
            $priceUpdates['unit_cost'] = round((float) $item['unit_cost'] * $netFactor, 2);
        }

        if (array_key_exists('sell_price', $item) && $item['sell_price'] !== null) {
            $priceUpdates['sell_price'] = $item['sell_price'];
        }

        if (! empty($item['expiry_date'])) {
            $priceUpdates['expiry_date'] = $item['expiry_date'];
        }

        if ($priceUpdates !== []) {
            InventoryItem::whereKey($itemId)->update($priceUpdates);
        }

        $this->recordMovement->execute(
            InventoryItem::findOrFail($itemId),
            StockMovementType::Purchase,
            $qty,
            (float) ($item['unit_cost'] ?? 0),
            $invoice,
            $invoice->invoice_no,
            ['date' => $invoice->invoice_date?->toDateString(), 'note' => 'فاتورة شراء '.$invoice->invoice_no],
        );
    }

    /**
     * Reverse the invoice's original journal entry (if any and not already
     * reversed) and post a fresh one for its current total.
     */
    private function reverseAndRepostAccounting(PurchaseInvoice $invoice): void
    {
        $this->reverseJournalEntry($invoice);

        if ((float) $invoice->total > 0) {
            $this->autoPost->execute($invoice);
        }
    }

    private function reverseJournalEntry(PurchaseInvoice $invoice): void
    {
        $entries = JournalEntry::where('source', JournalSource::PURCHASE)
            ->whereIn('idempotency_key', ["purchase_invoice:{$invoice->id}", "purchase_invoice:{$invoice->id}:paid"])
            ->whereNull('reversed_at')
            ->get();

        foreach ($entries as $entry) {
            $this->journalService->reverse(
                $entry,
                JournalSource::REVERSAL,
                $invoice->invoice_no,
                "عكس قيد فاتورة شراء: {$invoice->invoice_no}",
            );

            // Free the idempotency key: a reversed entry no longer represents
            // the invoice's posted state, so a repost (on edit) must be able
            // to reuse "purchase_invoice:{id}" instead of being short-circuited
            // by JournalService::record()'s idempotency lookup finding this row.
            $entry->update(['idempotency_key' => null]);
        }
    }

    /** The part of each line's cost left after the invoice discount. */
    private function netFactor(float $subtotal, float $total): float
    {
        return $subtotal > 0 ? max(0.0, $total) / $subtotal : 1.0;
    }

    /**
     * What the invoice posts to the inventory account for each stock item.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, float>
     */
    private function netCostByItem(array $items, float $subtotal, float $total): array
    {
        $factor = $this->netFactor($subtotal, $total);

        return collect($items)
            ->filter(fn (array $item): bool => ! empty($item['item_id']))
            ->groupBy('item_id')
            ->map(fn ($lines): float => round($lines->sum(fn (array $line): float => (float) $line['qty'] * (float) $line['unit_cost']) * $factor, 2))
            ->all();
    }
}
