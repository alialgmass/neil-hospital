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
        $payMethod = $this->payMethod($invoice);
        $isCash = $payMethod !== PurchasePayMethod::Credit;

        if (! $isCash) {
            $this->ensureSupplier($invoice->supplier_id);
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

    /**
     * The stock tables don't roll back: everything the entry needs is checked
     * on the unsaved invoice, before any quantity moves.
     *
     * @throws ValidationException
     */
    public function ensurePostable(PurchaseInvoice $invoice): void
    {
        if ((float) $invoice->total <= 0) {
            return;
        }

        $payMethod = $this->payMethod($invoice);
        $accountIds = [$this->accountResolver->id(AccountCode::INVENTORY)];

        if ($payMethod === PurchasePayMethod::Credit) {
            $this->ensureSupplier($invoice->supplier_id);
            $accountIds[] = $this->subledgers->forSupplier($invoice->supplier_id);
        }

        if ($payMethod === PurchasePayMethod::Bank) {
            $accountIds[] = $this->accountResolver->id(AccountCode::BANK);
        } elseif ($payMethod === PurchasePayMethod::Cash || (float) $invoice->paid_amount > 0) {
            $accountIds[] = $this->accountResolver->id(AccountCode::CASH);
        }

        foreach ($accountIds as $accountId) {
            $this->accountResolver->mustBePostableAndActive($accountId);
        }
    }

    /** An explicit pay method (store invoices) wins; otherwise fully paid → cash, any remaining → supplier. */
    private function payMethod(PurchaseInvoice $invoice): PurchasePayMethod
    {
        return $invoice->pay_method
            ?? ((float) $invoice->paid_amount >= (float) $invoice->total ? PurchasePayMethod::Cash : PurchasePayMethod::Credit);
    }

    /** @throws ValidationException */
    private function ensureSupplier(?string $supplierId): void
    {
        if (! $supplierId) {
            throw ValidationException::withMessages([
                'supplier_id' => 'فاتورة الشراء الآجلة لازم يكون ليها مورد — المستحق بيتسجل على حساب المورد التفصيلي.',
            ]);
        }
    }
}
