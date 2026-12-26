<?php

namespace Modules\Accounting\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Enums\AccountCode;
use Modules\Accounting\Enums\CostCenter;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Services\AccountResolver;
use Modules\Accounting\Services\JournalNarration;
use Modules\Accounting\Services\JournalService;
use Modules\Accounting\Services\SubledgerAccountResolver;
use Modules\Inventory\Enums\PurchasePayMethod;
use Modules\Inventory\Models\PurchaseInvoice;

class AutoPostPurchaseInvoiceAction
{
    public function __construct(
        private readonly JournalService $journalService,
        private readonly AccountResolver $accountResolver,
        private readonly SubledgerAccountResolver $subledgers,
    ) {}

    /**
     * Post when a purchase invoice is received.
     *
     * Cash purchase:   Dr 1051 (Inventory)  / Cr 1010 (Cash)
     * Bank purchase:   Dr 1051 (Inventory)  / Cr 1020 (Bank)
     * Credit purchase: Dr 1051 (Inventory)  / Cr the supplier's sub-ledger (2301–2399, under 2020)
     * Partly paid:     the paid part leaves the cash (1010), the rest goes to the supplier.
     */
    public function execute(PurchaseInvoice $invoice): void
    {
        $total = (float) $invoice->total;

        if ($total <= 0) {
            return;
        }

        $inventoryId = $this->accountResolver->id(AccountCode::INVENTORY);

        // An explicit pay method (store invoices) wins; otherwise fully paid → cash, any remaining → supplier.
        $payMethod = $invoice->pay_method
            ?? ((float) $invoice->paid_amount >= $total ? PurchasePayMethod::Cash : PurchasePayMethod::Credit);
        $isCash = $payMethod !== PurchasePayMethod::Credit;

        if (! $isCash && ! $invoice->supplier_id) {
            throw ValidationException::withMessages([
                'supplier_id' => 'فاتورة الشراء الآجلة لازم يكون ليها مورد — المستحق بيتسجل على حساب المورد التفصيلي.',
            ]);
        }

        $paid = round(min(max(0.0, (float) $invoice->paid_amount), $total), 2);

        // [credit account, amount, key suffix]
        $credits = match ($payMethod) {
            PurchasePayMethod::Cash => [[$this->accountResolver->id(AccountCode::CASH), $total, '']],
            PurchasePayMethod::Bank => [[$this->accountResolver->id(AccountCode::BANK), $total, '']],
            PurchasePayMethod::Credit => [
                [$this->subledgers->forSupplier($invoice->supplier_id), round($total - $paid, 2), ''],
                [$this->accountResolver->id(AccountCode::CASH), $paid, ':paid'],
            ],
        };

        $supplierName = DB::table('suppliers')->where('id', $invoice->supplier_id)->value('name') ?? 'مورد';

        $entry = [
            'date' => $invoice->invoice_date->toDateString(),
            'description' => JournalNarration::make('فاتورة شراء ('.$payMethod->label().')', [
                'فاتورة' => $invoice->invoice_no,
                'المورد' => $supplierName,
                'الإجمالي' => JournalNarration::money($total),
                'الخصم' => (float) $invoice->discount > 0 ? JournalNarration::money($invoice->discount) : null,
                'المدفوع' => JournalNarration::money($invoice->paid_amount),
                'المتبقي' => $isCash ? null : JournalNarration::money($total - (float) $invoice->paid_amount),
                'تاريخ الفاتورة' => $invoice->invoice_date->toDateString(),
            ]),
            'debit_account_id' => $inventoryId,
            'source' => JournalSource::PURCHASE,
            'reference' => $invoice->invoice_no,
            'cost_center' => CostCenter::Inventory,
        ];

        foreach ($credits as [$creditId, $amount, $keySuffix]) {
            if ($amount <= 0) {
                continue;
            }

            $this->journalService->record([
                ...$entry,
                'credit_account_id' => $creditId,
                'amount' => $amount,
                'idempotency_key' => "purchase_invoice:{$invoice->id}{$keySuffix}",
            ]);
        }
    }
}
