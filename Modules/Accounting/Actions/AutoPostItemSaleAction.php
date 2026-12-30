<?php

namespace Modules\Accounting\Actions;

use Modules\Accounting\Enums\AccountCode;
use Modules\Accounting\Enums\CostCenter;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Exceptions\AccountingException;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\AccountResolver;
use Modules\Accounting\Services\JournalNarration;
use Modules\Accounting\Services\JournalService;
use Modules\Booking\Enums\PayMethod;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\ItemSalesInvoice;

class AutoPostItemSaleAction
{
    public function __construct(
        private readonly JournalService $journalService,
        private readonly AccountResolver $accountResolver,
    ) {}

    /**
     * Post a paid item sales invoice:
     * - Revenue: Dr 1010 cash / 1020 bank — Cr 4210 (net of discount) + treasury inflow.
     * - Cost:    Dr consumption cost account — Cr 1051, per line at its unit cost.
     */
    public function execute(ItemSalesInvoice $invoice): void
    {
        $date = $invoice->invoice_date->toDateString();
        $costCenter = CostCenter::forDepartment($invoice->department);
        $total = round((float) $invoice->total, 2);

        // A cash sale's treasury inflow is recorded by JournalService
        // (CashTreasuryMirror); card/transfer only touch 1020.
        if ($total > 0) {
            $this->journalService->record([
                'date' => $date,
                'description' => $this->narration('إيراد بيع أصناف', $invoice, $total),
                'debit_account_id' => $this->accountResolver->id($this->debitAccountCode($invoice->pay_method)),
                'credit_account_id' => $this->accountResolver->id(AccountCode::SUPPLIES_REVENUE),
                'amount' => $total,
                'source' => JournalSource::ITEM_SALE,
                'reference' => $invoice->invoice_no,
                'idempotency_key' => "item_sale:{$invoice->id}",
                'cost_center' => $costCenter,
            ]);
        }

        $inventoryAccountId = $this->accountResolver->id(AccountCode::INVENTORY);

        foreach ($invoice->items as $item) {
            $cost = round((float) $item->qty * (float) $item->unit_cost, 2);

            if ($cost <= 0) {
                continue;
            }

            $category = $item->item_id
                ? InventoryItem::find($item->item_id, ['id', 'category'])?->category
                : null;

            $this->journalService->record([
                'date' => $date,
                'description' => JournalNarration::make('تكلفة بضاعة مباعة', [
                    'الصنف' => $item->item_name,
                    'الكمية' => (float) $item->qty,
                    'تكلفة الوحدة' => JournalNarration::money($item->unit_cost),
                    'الإجمالي' => JournalNarration::money($cost),
                    'فاتورة' => $invoice->invoice_no,
                    'العميل' => $invoice->customer_name,
                    'القسم' => $invoice->department,
                ]),
                'debit_account_id' => $this->accountResolver->id(AccountCode::consumptionCostCode($invoice->department, $category)),
                'credit_account_id' => $inventoryAccountId,
                'amount' => $cost,
                'source' => JournalSource::ITEM_SALE,
                'reference' => $invoice->invoice_no,
                'idempotency_key' => "item_sale_cost:{$invoice->id}:{$item->id}",
                'cost_center' => $costCenter,
            ]);
        }
    }

    /**
     * Refuse a sale whose accounts can't be posted to, before anything is saved.
     *
     * @param  list<string>  $itemIds
     *
     * @throws AccountingException
     */
    public function ensurePostable(ItemSalesInvoice $invoice, array $itemIds): void
    {
        $codes = InventoryItem::findMany($itemIds, ['id', 'category'])
            ->map(fn (InventoryItem $item): AccountCode => AccountCode::consumptionCostCode($invoice->department, $item->category))
            ->push($this->debitAccountCode($invoice->pay_method), AccountCode::SUPPLIES_REVENUE, AccountCode::INVENTORY);

        foreach ($codes as $code) {
            $this->accountResolver->mustBePostableAndActive($this->accountResolver->id($code));
        }
    }

    /** Reverse whatever part of the sale was posted. */
    public function reverse(ItemSalesInvoice $invoice): void
    {
        JournalEntry::where('source', JournalSource::ITEM_SALE)
            ->where('reference', $invoice->invoice_no)
            ->whereNull('reversed_at')
            ->whereNull('reversal_of_id')
            ->get()
            ->each(fn (JournalEntry $entry) => $this->journalService->reverse(
                entry: $entry,
                reversalSource: JournalSource::REVERSAL,
                reference: $invoice->invoice_no,
                description: "عكس فاتورة بيع لم تكتمل: {$invoice->invoice_no}",
                date: $entry->date->toDateString(),
            ));
    }

    /**
     * Detailed بيان shared by the sale's treasury and revenue postings.
     */
    private function narration(string $title, ItemSalesInvoice $invoice, float $amount): string
    {
        return JournalNarration::make($title, [
            'فاتورة' => $invoice->invoice_no,
            'العميل' => $invoice->customer_name,
            'ملف' => $invoice->file_no,
            'القسم' => $invoice->department,
            'طريقة الدفع' => $invoice->pay_method,
            'عدد الأصناف' => $invoice->items->count(),
            'الإجمالي قبل الخصم' => JournalNarration::money($invoice->subtotal),
            'الخصم' => (float) $invoice->discount > 0 ? JournalNarration::money($invoice->discount) : null,
            'الصافي' => JournalNarration::money($amount),
        ]);
    }

    private function debitAccountCode(PayMethod $payMethod): AccountCode
    {
        return match ($payMethod) {
            PayMethod::Card, PayMethod::Transfer => AccountCode::BANK,
            default => AccountCode::CASH,
        };
    }
}
