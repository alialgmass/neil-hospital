<?php

namespace Modules\Accounting\Actions;

use Modules\Accounting\Enums\AccountCode;
use Modules\Accounting\Enums\CostCenter;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Services\AccountResolver;
use Modules\Accounting\Services\JournalNarration;
use Modules\Accounting\Services\JournalService;
use Modules\Accounting\Services\SubledgerAccountResolver;
use Modules\Inventory\Models\LensExchange;

class AutoPostLensExchangeAction
{
    public function __construct(
        private readonly JournalService $journalService,
        private readonly AccountResolver $accountResolver,
        private readonly SubledgerAccountResolver $subledgers,
    ) {}

    /**
     * Lenses swapped with another hospital, at stock cost, through that
     * hospital's supplier sub-ledger (its running balance is who owes whom):
     *   lenses we give:    Dr party sub-ledger / Cr 1051 Inventory
     *   lenses we receive: Dr 1051 Inventory   / Cr party sub-ledger
     */
    public function execute(LensExchange $exchange): void
    {
        $exchange->loadMissing('party:id,name');

        $partyId = $this->subledgers->forSupplier($exchange->supplier_id);
        $inventoryId = $this->accountResolver->id(AccountCode::INVENTORY);
        $date = $exchange->exchange_date->toDateString();

        $sides = [
            'out' => [(float) $exchange->out_value, $partyId, $inventoryId, 'عدسات خارجة (بنديهم)'],
            'in' => [(float) $exchange->in_value, $inventoryId, $partyId, 'عدسات داخلة (بناخد منهم)'],
        ];

        foreach ($sides as $side => [$amount, $debitId, $creditId, $title]) {
            $amount = round($amount, 2);

            if ($amount <= 0) {
                continue;
            }

            $this->journalService->record([
                'date' => $date,
                'description' => JournalNarration::make("استبدال عدسات — {$title}", [
                    'الاستبدال' => $exchange->exchange_no,
                    'الجهة' => $exchange->party?->name,
                    'القيمة' => JournalNarration::money($amount),
                ]),
                'debit_account_id' => $debitId,
                'credit_account_id' => $creditId,
                'amount' => $amount,
                'source' => JournalSource::LENS_EXCHANGE,
                'reference' => $exchange->exchange_no,
                'idempotency_key' => "lens_exchange:{$exchange->id}:{$side}",
                'cost_center' => CostCenter::Inventory,
            ]);
        }
    }
}
