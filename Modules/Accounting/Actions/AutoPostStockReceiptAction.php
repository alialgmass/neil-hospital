<?php

namespace Modules\Accounting\Actions;

use Modules\Accounting\Enums\AccountCode;
use Modules\Accounting\Enums\CostCenter;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Services\AccountResolver;
use Modules\Accounting\Services\JournalNarration;
use Modules\Accounting\Services\JournalService;
use Modules\Accounting\Services\SubledgerAccountResolver;
use Modules\Inventory\Enums\StockPermitSource;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\StockPermit;

class AutoPostStockReceiptAction
{
    public function __construct(
        private readonly JournalService $journalService,
        private readonly AccountResolver $accountResolver,
        private readonly SubledgerAccountResolver $subledgers,
    ) {}

    /**
     * Post an add permit's lines at cost, by where the goods came from:
     *   supplier:         Dr 1051 Inventory / Cr the supplier's sub-ledger (2301–2399)
     *   opening balance:  Dr 1051 Inventory / Cr 3020 Retained earnings
     *   return from dept: Dr 1051 Inventory / Cr that department's cost account
     */
    public function execute(StockPermit $permit): void
    {
        $inventoryId = $this->accountResolver->id(AccountCode::INVENTORY);

        foreach ($permit->items as $line) {
            $amount = round((float) $line->qty * (float) $line->unit_cost, 2);
            $item = InventoryItem::findOrFail($line->item_id);

            $this->journalService->record([
                'date' => $permit->created_at->toDateString(),
                'description' => JournalNarration::make('إذن إضافة — '.$permit->source->label(), [
                    'إذن' => $permit->permit_no,
                    'المورد' => $permit->supplier?->name,
                    'الصنف' => $line->item_name,
                    'الكمية' => (float) $line->qty,
                    'تكلفة الوحدة' => JournalNarration::money($line->unit_cost),
                    'القيمة' => JournalNarration::money($amount),
                    'القسم' => $permit->department,
                    'السبب' => $permit->reason,
                ]),
                'debit_account_id' => $inventoryId,
                'credit_account_id' => $this->creditAccountId($permit, $item),
                'amount' => $amount,
                'source' => $permit->source === StockPermitSource::OpeningBalance
                    ? JournalSource::OPENING_BALANCE
                    : JournalSource::STOCK_ADJUSTMENT,
                'reference' => $permit->permit_no,
                'idempotency_key' => "stock_receipt:{$permit->id}:{$line->id}",
                'cost_center' => CostCenter::forDepartment($permit->department),
            ]);
        }
    }

    /**
     * The account a line credits — resolved before any stock moves, so a
     * retired or missing account refuses the permit instead of leaving stock
     * with no entry.
     */
    public function creditAccountId(StockPermit $permit, InventoryItem $item): string
    {
        $accountId = match ($permit->source) {
            StockPermitSource::Supplier => $this->subledgers->forSupplier($permit->supplier_id),
            StockPermitSource::OpeningBalance => $this->accountResolver->id(AccountCode::RETAINED_EARNINGS),
            StockPermitSource::DeptReturn => $this->accountResolver->id(AccountCode::consumptionCostCode($permit->department, $item->category)),
        };

        return $this->accountResolver->mustBePostableAndActive($accountId)->id;
    }

    public function inventoryAccount(): Account
    {
        return $this->accountResolver->mustBePostableAndActive($this->accountResolver->id(AccountCode::INVENTORY));
    }
}
