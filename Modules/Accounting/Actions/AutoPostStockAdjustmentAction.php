<?php

namespace Modules\Accounting\Actions;

use App\Enums\Department;
use Modules\Accounting\Enums\AccountCode;
use Modules\Accounting\Enums\CostCenter;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Services\AccountResolver;
use Modules\Accounting\Services\JournalNarration;
use Modules\Accounting\Services\JournalService;
use Modules\Inventory\Enums\StockMovementType;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\StockMovement;

class AutoPostStockAdjustmentAction
{
    public function __construct(
        private readonly JournalService $journalService,
        private readonly AccountResolver $accountResolver,
    ) {}

    /**
     * Single-line store adjustments, at the line's unit cost:
     *   opening stock:      Dr 1051 Inventory / Cr 3020 Retained earnings (opening-balance clearing)
     *   return from a dept: Dr 1051 Inventory / Cr that department's cost account (reverses the issue)
     *   count surplus:      Dr 1051 Inventory / Cr 4220 Miscellaneous revenue
     *   shortage / damage:  Dr the department cost account / Cr 1051 Inventory
     */
    public function execute(StockMovement $movement, InventoryItem $item, ?Department $department = null): void
    {
        $amount = round(abs((float) $movement->qty) * (float) $movement->unit_cost, 2);

        if ($amount <= 0) {
            return;
        }

        $inventoryId = $this->accountResolver->id(AccountCode::INVENTORY);
        $costId = fn () => $this->accountResolver->id(AccountCode::consumptionCostCode($department, $item->category));

        [$debitId, $creditId, $source] = match ($movement->type) {
            StockMovementType::Opening => [$inventoryId, $this->accountResolver->id(AccountCode::RETAINED_EARNINGS), JournalSource::OPENING_BALANCE],
            StockMovementType::DeptReturn => [$inventoryId, $costId(), JournalSource::STOCK_ADJUSTMENT],
            StockMovementType::Surplus => [$inventoryId, $this->accountResolver->id(AccountCode::MISC_REVENUE), JournalSource::STOCK_ADJUSTMENT],
            StockMovementType::Shortage => [$costId(), $inventoryId, JournalSource::STOCK_ADJUSTMENT],
            default => throw new \InvalidArgumentException("Movement type {$movement->type->value} is not a store adjustment."),
        };

        $this->journalService->record([
            'date' => $movement->moved_at->toDateString(),
            'description' => JournalNarration::make($movement->type->label(), [
                'الصنف' => $item->name,
                'الكمية' => abs((float) $movement->qty),
                'تكلفة الوحدة' => JournalNarration::money($movement->unit_cost),
                'القيمة' => JournalNarration::money($amount),
                'القسم' => $department?->label(),
                'السبب' => $movement->note,
            ]),
            'debit_account_id' => $debitId,
            'credit_account_id' => $creditId,
            'amount' => $amount,
            'source' => $source,
            'reference' => $movement->voucher_no,
            'idempotency_key' => "stock_adjustment:{$movement->id}",
            'cost_center' => CostCenter::forDepartment($department),
        ]);
    }
}
