<?php

namespace Modules\Accounting\Actions;

use App\Enums\Department;
use Illuminate\Database\Eloquent\Collection;
use Modules\Accounting\Enums\AccountCode;
use Modules\Accounting\Enums\CostCenter;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\AccountResolver;
use Modules\Accounting\Services\BookingRevenueAccount;
use Modules\Accounting\Services\JournalNarration;
use Modules\Accounting\Services\JournalService;
use Modules\Accounting\Services\MonthlySettlementService;
use Modules\Booking\Enums\PayMethod;
use Modules\Booking\Models\Booking;

class AutoPostBookingPaymentAction
{
    public function __construct(
        private readonly JournalService $journalService,
        private readonly AccountResolver $accountResolver,
        private readonly BookingRevenueAccount $bookingRevenueAccount,
        private readonly MonthlySettlementService $monthlySettlement,
    ) {}

    /**
     * Post a booking payment to the treasury and journal.
     *
     * Idempotent: posts only the portion of `paid_amount` not already
     * reflected in journal_entries for this booking. This also makes the
     * no-amount "full re-post on completion" call site (UpdateBookingStatusAction)
     * a safe no-op once payments were already posted incrementally.
     *
     * Only what the patient paid is posted here. An insurance booking's
     * `paid_amount` is the patient's own share; the company's share is owned
     * by AutoPostInsuranceClaimAction (Dr receivable / Cr 4110–4150).
     *
     * @param  float|null  $amount  Defaults to booking's paid_amount.
     * @param  PayMethod|null  $tender  How this payment was handed over, when the
     *                                  booking's own pay method is its deal type
     *                                  (insurance / contract). Defaults to cash there.
     */
    public function execute(Booking $booking, ?float $amount = null, ?PayMethod $tender = null): void
    {
        $paidAmount = (float) $booking->paid_amount;

        // The development-fund entries share this source/reference but are
        // not collected revenue — counting them under-posted the next payment.
        $alreadyPosted = (float) AutoPostDevelopmentFeeAction::excludeFromRevenue(JournalEntry::whereIn('source', [
            JournalSource::BOOKING->value,
            JournalSource::AUTO_BOOKING->value,
        ]))
            ->where('reference', $booking->file_no)
            ->whereNull('reversed_at')
            ->sum('amount');

        $unpostedRemainder = round($paidAmount - $alreadyPosted, 2);

        // $amount, when given, is the delta for this specific payment call
        // (PayBookingController). When omitted (UpdateBookingStatusAction's
        // completion call), post whatever remainder hasn't been posted yet —
        // which is naturally zero once PayBookingController already posted
        // the booking's full paid_amount incrementally.
        $toPost = round(min($amount ?? $unpostedRemainder, $unpostedRemainder), 2);

        if ($toPost <= 0) {
            return;
        }

        $date = $booking->visit_date->toDateString();

        // Debit cash/bank by pay method; a cash (1010) entry also gets its
        // treasury row from JournalService (CashTreasuryMirror).
        $debitAccId = $this->accountResolver->id($this->debitAccountCode($tender ?? $booking->pay_method));

        // Credit revenue by dept or service-specific account.
        $creditAccId = $this->bookingRevenueAccount->idFor($booking);

        $this->journalService->record([
            'date' => $date,
            'description' => $this->narration('إيراد حجز', $booking, $toPost, $tender),
            'debit_account_id' => $debitAccId,
            'credit_account_id' => $creditAccId,
            'amount' => $toPost,
            'source' => JournalSource::BOOKING,
            'reference' => $booking->file_no,
            'idempotency_key' => "booking_payment:{$booking->file_no}:{$paidAmount}",
            'cost_center' => $this->costCenter($booking->dept),
            'booking_id' => $booking->id,
        ]);
    }

    /** Whether anything collected on the booking stands in the ledger. */
    public function hasLiveRevenue(Booking $booking): bool
    {
        return AutoPostDevelopmentFeeAction::excludeFromRevenue(JournalEntry::whereIn('source', [
            JournalSource::BOOKING->value,
            JournalSource::AUTO_BOOKING->value,
        ]))
            ->where('reference', $booking->file_no)
            ->whereNull('reversed_at')
            ->exists();
    }

    /**
     * Re-align an already-posted booking's revenue with its current
     * `paid_amount` after the price/amount was edited post-payment.
     *
     * - More collected than posted → post the extra as a new revenue entry.
     * - Less collected than posted → reverse every live revenue entry
     *   (original amounts/accounts) and repost the new total.
     *
     * - Posted on the wrong side: an entry on another revenue account than the
     *   booking's, or — when $previous shows the edit changed them — on the
     *   former pay method's account or the former visit date, is reversed on
     *   its own date and reposted where it belongs.
     *
     * Bookings whose payment was never posted (e.g. historical imports) are
     * left alone so an edit can't suddenly book old cash as today's revenue.
     *
     * @param  Booking|null  $previous  the booking as it was before the edit
     */
    public function syncToPaidAmount(Booking $booking, ?Booking $previous = null): void
    {
        $revenueEntries = AutoPostDevelopmentFeeAction::excludeFromRevenue(JournalEntry::whereIn('source', [
            JournalSource::BOOKING->value,
            JournalSource::AUTO_BOOKING->value,
        ]))->where('reference', $booking->file_no);

        if (! (clone $revenueEntries)->exists()) {
            return;
        }

        $this->moveMispostedEntries($booking, $previous);

        $liveEntries = (clone $revenueEntries)->whereNull('reversed_at')->get();
        $posted = round((float) $liveEntries->sum('amount'), 2);
        $target = round((float) $booking->paid_amount, 2);
        $delta = round($target - $posted, 2);

        if ($delta === 0.0) {
            return;
        }

        $date = today()->toDateString();
        $debitAccountId = $this->collectionAccountId($booking, $liveEntries);

        // The treasury follows these journal entries (CashTreasuryMirror):
        // reversing the cash entries and reposting the new total nets to the
        // refunded difference on 1010.
        if ($delta < 0) {
            foreach ($liveEntries as $entry) {
                $this->journalService->reverse(
                    entry: $entry,
                    reversalSource: JournalSource::REVERSAL,
                    reference: 'REV-'.$booking->file_no,
                    description: $this->narration('عكس قيد — تعديل سعر حجز', $booking, (float) $entry->amount),
                    date: $date,
                );
            }
        }

        $toPost = $delta > 0 ? $delta : $target;

        if ($toPost <= 0) {
            return;
        }

        $this->journalService->record([
            'date' => $date,
            'description' => $this->narration('تعديل إيراد حجز', $booking, $toPost),
            'debit_account_id' => $debitAccountId,
            'credit_account_id' => $this->bookingRevenueAccount->idFor($booking),
            'amount' => $toPost,
            'source' => JournalSource::BOOKING,
            'reference' => $booking->file_no,
            'idempotency_key' => "booking_payment_adjust:{$booking->file_no}:".(clone $revenueEntries)->count().":{$target}",
            'cost_center' => $this->costCenter($booking->dept),
            'booking_id' => $booking->id,
        ]);
    }

    /**
     * The booking's live revenue entries that no longer sit on its revenue
     * account, pay method or visit date.
     *
     * The pay method and the date are only judged against an edit that changed
     * them: instalments of one booking may have been paid by different
     * methods, and a price correction is dated on the day it was made.
     *
     * @return Collection<int, JournalEntry>
     */
    public function mispostedEntries(Booking $booking, ?Booking $previous = null): Collection
    {
        $creditId = $this->bookingRevenueAccount->idFor($booking);
        $visitDate = $booking->visit_date->toDateString();
        $isMethodCorrected = $this->isMethodCorrected($booking, $previous);
        $isDateChanged = $previous !== null && $previous->visit_date?->toDateString() !== $visitDate;
        $formerDebitId = $isMethodCorrected ? $this->accountResolver->id($this->debitAccountCode($previous->pay_method)) : null;

        return AutoPostDevelopmentFeeAction::excludeFromRevenue(JournalEntry::whereIn('source', [
            JournalSource::BOOKING->value,
            JournalSource::AUTO_BOOKING->value,
        ]))
            ->where('reference', $booking->file_no)
            ->whereNull('reversed_at')
            ->get()
            ->filter(fn (JournalEntry $entry): bool => $entry->credit_account_id !== $creditId
                || ($formerDebitId !== null && $entry->debit_account_id === $formerDebitId)
                || ($isDateChanged && $this->monthlySettlement->isMisdated($entry->date->toDateString(), $visitDate)));
    }

    private function moveMispostedEntries(Booking $booking, ?Booking $previous): void
    {
        $entries = $this->mispostedEntries($booking, $previous);

        if ($entries->isEmpty()) {
            return;
        }

        $creditId = $this->bookingRevenueAccount->idFor($booking);
        $debitId = $this->accountResolver->id($this->debitAccountCode($booking->pay_method));
        $formerDebitId = $previous !== null ? $this->accountResolver->id($this->debitAccountCode($previous->pay_method)) : null;
        $isDateChanged = $previous !== null && $previous->visit_date?->toDateString() !== $booking->visit_date->toDateString();
        $isMethodCorrected = $this->isMethodCorrected($booking, $previous);

        foreach ($entries as $entry) {
            $this->journalService->reverse(
                entry: $entry,
                reversalSource: JournalSource::REVERSAL,
                reference: 'REV-'.$booking->file_no,
                description: $this->narration('عكس قيد — تعديل بيانات حجز', $booking, (float) $entry->amount),
                date: $entry->date->toDateString(),
            );

            $this->journalService->record([
                'date' => $isDateChanged ? $booking->visit_date->toDateString() : $entry->date->toDateString(),
                'description' => $this->narration('إيراد حجز (بعد التعديل)', $booking, (float) $entry->amount),
                'debit_account_id' => $isMethodCorrected && $entry->debit_account_id === $formerDebitId ? $debitId : $entry->debit_account_id,
                'credit_account_id' => $creditId,
                'amount' => (float) $entry->amount,
                'source' => JournalSource::BOOKING,
                'reference' => $booking->file_no,
                'idempotency_key' => "booking_payment_moved:{$entry->id}",
                'cost_center' => $this->costCenter($booking->dept),
                'booking_id' => $booking->id,
            ]);
        }
    }

    /**
     * Detailed بيان shared by every booking posting: who, what, where and how it was paid.
     */
    private function narration(string $title, Booking $booking, float $amount, ?PayMethod $tender = null): string
    {
        return JournalNarration::make($title, [
            'ملف' => $booking->file_no,
            'المريض' => $booking->patient_name,
            'الخدمة' => $booking->service_name,
            'القسم' => $booking->dept,
            'طريقة الدفع' => $tender ?? $booking->pay_method,
            'المبلغ' => JournalNarration::money($amount),
            'سعر الحجز' => JournalNarration::money($booking->price),
            'إجمالي المدفوع' => JournalNarration::money($booking->paid_amount),
            'تاريخ الزيارة' => $booking->visit_date?->toDateString(),
        ]);
    }

    /**
     * The edit corrected how the money was paid. Moving a booking to or from
     * insurance / contract changes the deal, not where the money already sits.
     */
    private function isMethodCorrected(Booking $booking, ?Booking $previous): bool
    {
        return $previous !== null
            && ! $previous->pay_method->isThirdParty()
            && ! $booking->pay_method->isThirdParty()
            && $this->debitAccountCode($previous->pay_method) !== $this->debitAccountCode($booking->pay_method)
            && (float) $booking->paid_amount <= (float) $previous->paid_amount;
    }

    /**
     * Where a corrected amount is collected. An insurance / contract booking
     * does not say how the patient paid, so it stays on the last account used.
     *
     * @param  Collection<int, JournalEntry>  $liveEntries
     */
    private function collectionAccountId(Booking $booking, Collection $liveEntries): string
    {
        $lastEntry = $booking->pay_method->isThirdParty() ? $liveEntries->sortBy('created_at')->last() : null;

        return $lastEntry?->debit_account_id ?? $this->accountResolver->id($this->debitAccountCode($booking->pay_method));
    }

    private function debitAccountCode(?PayMethod $method): AccountCode
    {
        return match ($method) {
            PayMethod::Card, PayMethod::Transfer => AccountCode::BANK,
            default => AccountCode::CASH,
        };
    }

    private function costCenter(Department $dept): CostCenter
    {
        return match ($dept) {
            Department::Clinic => CostCenter::Clinic,
            Department::Labs => CostCenter::Lab,
            Department::Surgery => CostCenter::Surgery,
            Department::Lasik => CostCenter::Lasik,
            Department::Laser => CostCenter::Laser,
            Department::Pentacam => CostCenter::Pentacam,
        };
    }
}
