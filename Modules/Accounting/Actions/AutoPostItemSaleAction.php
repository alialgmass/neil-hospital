<?php

namespace Modules\Accounting\Actions;

use Modules\Accounting\Enums\AccountCode;
use Modules\Accounting\Enums\CostCenter;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Enums\TreasuryType;
use Modules\Accounting\Models\TreasuryEntry;
use Modules\Accounting\Services\AccountResolver;
use Modules\Accounting\Services\JournalNarration;
use Modules\Accounting\Services\JournalService;
use Modules\Accounting\Services\TreasuryService;
use Modules\Booking\Enums\PayMethod;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\ItemSalesInvoice;

class AutoPostItemSaleAction
{
    public function __construct(
        private readonly TreasuryService $treasuryService,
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

        if ($total > 0 && ! $this->hasTreasuryInflow($invoice)) {
            $this->treasuryService->record([
                'type' => TreasuryType::In,
                'description' => $this->narration('تحصيل فاتورة بيع أصناف', $invoice, $total),
                'amount' => $total,
                'date' => $date,
                'source' => JournalSource::ITEM_SALE,
                'reference_no' => $invoice->invoice_no,
            ]);
        }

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
     * The invoice's collection is already in the treasury log — re-posting
     * an invoice (the backfill command) must not log the cash twice.
     */
    private function hasTreasuryInflow(ItemSalesInvoice $invoice): bool
    {
        return TreasuryEntry::query()
            ->where('source', JournalSource::ITEM_SALE->value)
            ->where('reference_no', $invoice->invoice_no)
            ->where('type', TreasuryType::In)
            ->whereNull('reversal_of_id')
            ->exists();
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
