<?php

namespace Modules\Accounting\Actions;

use Illuminate\Support\Str;
use Modules\Accounting\Enums\AccountCode;
use Modules\Accounting\Enums\CostCenter;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Services\AccountResolver;
use Modules\Accounting\Services\JournalNarration;
use Modules\Accounting\Services\JournalService;
use Modules\Inventory\Models\InventoryItem;

class AutoPostStockRevaluationAction
{
    public function __construct(
        private readonly JournalService $journalService,
        private readonly AccountResolver $accountResolver,
    ) {}

    /**
     * Stock already held is worth more or less because its unit cost changed:
     *   first cost of stock that never had one: Dr 1051 Inventory / Cr 3020 Retained earnings (opening balance)
     *   cost went up:                           Dr 1051 Inventory / Cr the item's consumption cost account
     *   cost went down:                         Dr the item's consumption cost account / Cr 1051 Inventory
     */
    public function execute(InventoryItem $item, float $difference, bool $isFirstCost, ?string $reference = null): void
    {
        $amount = round(abs($difference), 2);

        if ($amount <= 0) {
            return;
        }

        $isFirstCost = $isFirstCost && $difference > 0;
        $inventoryId = $this->accountResolver->id(AccountCode::INVENTORY);
        $otherId = $this->accountResolver->id($isFirstCost
            ? AccountCode::RETAINED_EARNINGS
            : AccountCode::consumptionCostCode(null, $item->category));

        $this->journalService->record([
            'date' => today()->toDateString(),
            'description' => JournalNarration::make($isFirstCost ? 'رصيد افتتاحي — تسجيل تكلفة صنف' : 'فرق تكلفة مخزون', [
                'الصنف' => $item->name,
                'الرصيد' => (float) $item->quantity,
                'تكلفة الوحدة' => JournalNarration::money($item->unit_cost),
                'الفرق' => JournalNarration::money($amount),
                'المستند' => $reference,
            ]),
            'debit_account_id' => $difference > 0 ? $inventoryId : $otherId,
            'credit_account_id' => $difference > 0 ? $otherId : $inventoryId,
            'amount' => $amount,
            'source' => $isFirstCost ? JournalSource::OPENING_BALANCE : JournalSource::STOCK_ADJUSTMENT,
            'reference' => $reference ?? $item->code,
            'idempotency_key' => "stock_revaluation:{$item->id}:".Str::ulid(),
            'cost_center' => CostCenter::Inventory,
        ]);
    }

    /** The stock tables don't roll back: checked before anything changes. */
    public function ensurePostable(InventoryItem $item): void
    {
        foreach ([AccountCode::INVENTORY, AccountCode::RETAINED_EARNINGS, AccountCode::consumptionCostCode(null, $item->category)] as $code) {
            $this->accountResolver->mustBePostableAndActive($this->accountResolver->id($code));
        }
    }
}
