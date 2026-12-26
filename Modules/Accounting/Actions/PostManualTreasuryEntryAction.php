<?php

namespace Modules\Accounting\Actions;

use Modules\Accounting\Enums\AccountCode;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Enums\TreasuryType;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Models\TreasuryEntry;
use Modules\Accounting\Services\AccountResolver;
use Modules\Accounting\Services\JournalNarration;
use Modules\Accounting\Services\JournalService;

/**
 * Posts a manual treasury movement (receipt voucher, payment voucher or a
 * plain manual entry) to the journal against the account the user chose:
 * a receipt is Dr 1010 (Cash) / Cr that account, a payment is Dr that
 * account / Cr 1010. One entry per treasury row (idempotent).
 */
class PostManualTreasuryEntryAction
{
    public const KEY_PREFIX = 'treasury_entry';

    public function __construct(
        private readonly JournalService $journalService,
        private readonly AccountResolver $accountResolver,
    ) {}

    public function execute(TreasuryEntry $entry): ?JournalEntry
    {
        if ($entry->account_id === null) {
            return null;
        }

        $cashId = $this->accountResolver->id(AccountCode::CASH);
        $isReceipt = $entry->type === TreasuryType::In;

        return $this->journalService->record([
            'date' => $entry->date->toDateString(),
            'description' => $this->narration($entry),
            'debit_account_id' => $isReceipt ? $cashId : $entry->account_id,
            'credit_account_id' => $isReceipt ? $entry->account_id : $cashId,
            'amount' => (float) $entry->amount,
            'source' => JournalSource::TREASURY_MANUAL,
            'reference' => $entry->voucherNumber(),
            'idempotency_key' => self::KEY_PREFIX.":{$entry->id}",
            // The voucher row already exists: link it rather than mirror a second one.
            'treasury_entry_id' => $entry->id,
        ]);
    }

    /**
     * Reverse the journal entry of a treasury row being edited or deleted.
     * Rows recorded before vouchers posted to the journal have none: no-op.
     */
    public function reverse(TreasuryEntry $entry): void
    {
        $journalEntry = JournalEntry::where('idempotency_key', self::KEY_PREFIX.":{$entry->id}")->first();

        if ($journalEntry === null) {
            return;
        }

        $this->journalService->reverse(
            entry: $journalEntry,
            reversalSource: JournalSource::REVERSAL,
            reference: $entry->voucherNumber(),
            description: JournalNarration::make('عكس قيد حركة خزينة', [
                'رقم الإيصال' => $entry->voucherNumber(),
                'المبلغ' => JournalNarration::money($entry->amount),
                'البيان الأصلي' => $entry->description,
            ]),
        );
    }

    private function narration(TreasuryEntry $entry): string
    {
        return JournalNarration::make($entry->type === TreasuryType::In ? 'إيصال استلام نقدية' : 'إيصال صرف نقدية', [
            'رقم الإيصال' => $entry->voucherNumber(),
            $entry->type === TreasuryType::In ? 'من' : 'إلى' => $entry->beneficiary,
            'البيان' => $entry->description,
            'المبلغ' => JournalNarration::money($entry->amount),
        ]);
    }
}
