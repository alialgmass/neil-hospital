<?php

namespace Modules\Doctor\Actions;

use Illuminate\Validation\ValidationException;
use Modules\Accounting\Enums\TreasuryType;
use Modules\Accounting\Models\TreasuryEntry;
use Modules\Doctor\Enums\DoctorPaymentMethod;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Models\DoctorPayment;
use Modules\Doctor\Services\DoctorClaimsService;

/**
 * A treasury payment voucher posted against a doctor's payable sub-ledger
 * is money paid to that doctor: it is taken off the doctor's dues as a
 * payout, and refused when it is above what is still due. Its journal entry
 * is the voucher's own (Dr doctor payable / Cr 1010), so the payout posts
 * nothing more.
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

        return $this->recordDoctorPayment->execute([
            'doctor_id' => $doctor->id,
            'amount' => (float) $entry->amount,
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
     * Refuse a voucher that would pay a doctor more than they are owed.
     * Checked before anything is written: neither the voucher nor its journal
     * entry could be rolled back.
     *
     * @param  TreasuryEntry|null  $replacing  the voucher being edited: what it paid is given back first
     *
     * @throws ValidationException
     */
    public function assertWithinDues(string $accountId, float $amount, ?TreasuryEntry $replacing = null): void
    {
        $doctor = Doctor::where('payable_account_id', $accountId)->first();

        if ($doctor === null) {
            return;
        }

        $replaced = $replacing === null ? 0.0 : (float) DoctorPayment::where('treasury_entry_id', $replacing->id)
            ->where('doctor_id', $doctor->id)
            ->sum('amount');
        $payable = max(0.0, round($this->doctorClaimsService->payable($doctor->id, null, null)['net_due'] + $replaced, 2));

        if (round($amount, 2) > $payable) {
            throw ValidationException::withMessages([
                'amount' => "السند أكبر من صافي المستحق للطبيب {$doctor->name} (".number_format($payable, 2).' ج). لا يمكن صرف أكثر من المستحق.',
            ]);
        }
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
