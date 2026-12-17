<?php

namespace Modules\Doctor\Actions;

use Modules\Accounting\Enums\TreasuryType;
use Modules\Accounting\Models\TreasuryEntry;
use Modules\Doctor\Enums\DoctorPaymentMethod;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Models\DoctorPayment;
use Modules\Doctor\Services\DoctorClaimsService;

/**
 * A treasury payment voucher posted against a doctor's payable sub-ledger
 * is money paid to that doctor: it is taken off the doctor's dues as a
 * payout, capped at what is still due. Its journal entry is the voucher's
 * own (Dr doctor payable / Cr 1010), so the payout posts nothing more; any
 * amount above the dues stays on the sub-ledger as an advance.
 */
class ApplyTreasuryVoucherToDoctorDuesAction
{
    public const REQUEST_PREFIX = 'treasury_entry';

    public function __construct(
        private readonly DoctorClaimsService $doctorClaimsService,
        private readonly RecordDoctorPaymentAction $recordDoctorPayment,
        private readonly CancelDoctorPaymentAction $cancelDoctorPayment,
    ) {}

    public function execute(TreasuryEntry $entry): ?DoctorPayment
    {
        if ($entry->type !== TreasuryType::Out || $entry->account_id === null) {
            return null;
        }

        $doctor = Doctor::where('payable_account_id', $entry->account_id)->first();

        if ($doctor === null) {
            return null;
        }

        $netDue = (float) $this->doctorClaimsService->calculateClaims($doctor->id, null, null)['net_due'];
        $amount = round(min((float) $entry->amount, $netDue), 2);

        if ($amount <= 0) {
            return null;
        }

        return $this->recordDoctorPayment->execute([
            'doctor_id' => $doctor->id,
            'amount' => $amount,
            'period_from' => null,
            'period_to' => null,
            'paid_at' => $entry->date->toDateString(),
            'method' => DoctorPaymentMethod::Cash->value,
            'notes' => "سند صرف خزينة {$entry->voucherNumber()}",
            'request_id' => self::REQUEST_PREFIX.":{$entry->id}",
            'treasury_entry_id' => $entry->id,
        ], postJournal: false);
    }

    /**
     * The voucher is being edited or deleted: give the dues it settled back.
     */
    public function release(TreasuryEntry $entry): void
    {
        $payment = DoctorPayment::where('treasury_entry_id', $entry->id)->first();

        if ($payment !== null) {
            $this->cancelDoctorPayment->execute($payment, fromTreasury: true);
        }
    }
}
