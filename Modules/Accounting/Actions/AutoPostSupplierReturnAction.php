<?php

namespace Modules\Accounting\Actions;

use Modules\Accounting\Enums\AccountCode;
use Modules\Accounting\Enums\CostCenter;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Enums\TreasuryType;
use Modules\Accounting\Services\AccountResolver;
use Modules\Accounting\Services\JournalNarration;
use Modules\Accounting\Services\JournalService;
use Modules\Accounting\Services\SubledgerAccountResolver;
use Modules\Accounting\Services\TreasuryService;
use Modules\Inventory\Enums\ReturnSettlement;
use Modules\Inventory\Models\SupplierReturn;

class AutoPostSupplierReturnAction
{
    public function __construct(
        private readonly JournalService $journalService,
        private readonly TreasuryService $treasuryService,
        private readonly AccountResolver $accountResolver,
        private readonly SubledgerAccountResolver $subledgers,
    ) {}

    /**
     * Goods sent back to a supplier, at their stock cost:
     *   Dr the supplier's sub-ledger (deducted from what we owe) — or 1010 Cash / 1020 Bank
     *      when the supplier refunds us — / Cr 1051 Inventory.
     */
    public function execute(SupplierReturn $return): void
    {
        $amount = round((float) $return->total, 2);

        if ($amount <= 0) {
            return;
        }

        $return->loadMissing('supplier:id,name');
        $date = $return->return_date->toDateString();

        $debitId = match ($return->settlement) {
            ReturnSettlement::Payable => $this->subledgers->forSupplier($return->supplier_id),
            ReturnSettlement::Cash => $this->accountResolver->id(AccountCode::CASH),
            ReturnSettlement::Bank => $this->accountResolver->id(AccountCode::BANK),
        };

        $narration = JournalNarration::make('مرتجع مشتريات لمورد', [
            'المرتجع' => $return->return_no,
            'المورد' => $return->supplier?->name,
            'السبب' => $return->reason->label(),
            'التسوية' => $return->settlement->label(),
            'القيمة' => JournalNarration::money($amount),
        ]);

        if ($return->settlement === ReturnSettlement::Cash) {
            $this->treasuryService->record([
                'type' => TreasuryType::In,
                'description' => $narration,
                'amount' => $amount,
                'date' => $date,
                'source' => JournalSource::PURCHASE_RETURN,
            ]);
        }

        $this->journalService->record([
            'date' => $date,
            'description' => $narration,
            'debit_account_id' => $debitId,
            'credit_account_id' => $this->accountResolver->id(AccountCode::INVENTORY),
            'amount' => $amount,
            'source' => JournalSource::PURCHASE_RETURN,
            'reference' => $return->return_no,
            'idempotency_key' => "supplier_return:{$return->id}",
            'cost_center' => CostCenter::Inventory,
        ]);
    }
}
