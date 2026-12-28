<?php

namespace Modules\Accounting\Actions;

use Illuminate\Database\Eloquent\Builder;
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
use Modules\Booking\Models\Service;

/**
 * Splits the development-fund fee (رسوم صندوق التطوير) out of a cash
 * booking's collected amount, per the service's `dev_treasury_fee`, in two
 * entries:
 *
 * 1. The cash: Dr 1011 (خزنة التطوير) / Cr 1010 (الخزنة الرئيسية) — the
 *    fee physically sits in its own till. Also recorded on the treasury
 *    screen as an outflow of the main till.
 * 2. The revenue: Dr the booking's revenue account / Cr 2080 (أمانات —
 *    صندوق التطوير). The fund is not the center's income — it is carved
 *    out of the center's revenue (a 450 Pentacam books 400 revenue + 50
 *    fund). The doctor's share is computed on the collected amount less
 *    the fee (DoctorClaimsService::netPaymentBase — decided 2026-12-01).
 *
 * Both entries carry source AUTO_BOOKING + the file number, so a booking
 * cancellation (ReverseBookingPaymentAction) reverses them with the rest.
 *
 * Cash-only (private cases — never insurance/contract), mirroring the account's own note in AccountCode::DEVELOPMENT_FUND
 * ("الاستقبال: 50 ج من كل خدمة نقدية"). Posted once per booking regardless
 * of how many partial payments it takes to pay it off (idempotency key keyed
 * by file_no, not by amount).
 */
class AutoPostDevelopmentFeeAction
{
    public const KEY_PREFIX = 'development_fee';

    public function __construct(
        private readonly JournalService $journalService,
        private readonly AccountResolver $accountResolver,
        private readonly BookingRevenueAccount $bookingRevenueAccount,
        private readonly MonthlySettlementService $monthlySettlement,
    ) {}

    public function execute(Booking $booking): void
    {
        if (! $this->isChargeable($booking)) {
            return;
        }

        $fee = $this->resolveFee($booking);

        if ($fee === null || $fee <= 0) {
            return;
        }

        $key = self::KEY_PREFIX.":{$booking->file_no}";

        if ($this->liveEntries($key)->exists()) {
            $this->postRevenueShare($booking, $fee);

            return;
        }

        $developmentFundId = $this->accountResolver->id(AccountCode::DEVELOPMENT_FUND);
        $cashId = $this->accountResolver->id(AccountCode::CASH);
        $date = $booking->visit_date->toDateString();
        $description = JournalNarration::make('رسوم خزنة التطوير (تحويل من الخزنة الرئيسية)', [
            'ملف' => $booking->file_no,
            'المريض' => $booking->patient_name,
            'الخدمة' => $booking->service_name,
            'القسم' => $booking->dept,
            'الرسم' => JournalNarration::money($fee),
            'تاريخ الزيارة' => $date,
        ]);

        // The transfer leaves the main till (1010): JournalService records the
        // matching treasury outflow (CashTreasuryMirror).
        $this->journalService->record([
            'date' => $date,
            'description' => $description,
            'debit_account_id' => $developmentFundId,
            'credit_account_id' => $cashId,
            'amount' => $fee,
            'source' => JournalSource::AUTO_BOOKING,
            'reference' => $booking->file_no,
            'idempotency_key' => $this->nextKey($key),
            'cost_center' => CostCenter::Admin,
            'booking_id' => $booking->id,
        ]);

        $this->postRevenueShare($booking, $fee);
    }

    /**
     * Dr the booking's revenue / Cr 2080 — the fund's share of the price is a
     * liability, not center revenue. Idempotent per booking, so it is also
     * how bookings posted before this rule get their missing share.
     */
    public function postRevenueShare(Booking $booking, float $fee): void
    {
        $key = self::KEY_PREFIX."_revenue:{$booking->file_no}";

        if ($this->liveEntries($key)->exists()) {
            return;
        }

        $date = $booking->visit_date->toDateString();

        $this->journalService->record([
            'date' => $date,
            'description' => JournalNarration::make('اقتطاع صندوق التطوير من إيراد الخدمة', [
                'ملف' => $booking->file_no,
                'المريض' => $booking->patient_name,
                'الخدمة' => $booking->service_name,
                'القسم' => $booking->dept,
                'الرسم' => JournalNarration::money($fee),
                'تاريخ الزيارة' => $date,
            ]),
            'debit_account_id' => $this->bookingRevenueAccount->idFor($booking),
            'credit_account_id' => $this->accountResolver->id(AccountCode::DEVELOPMENT_FUND_PAYABLE),
            'amount' => $fee,
            'source' => JournalSource::AUTO_BOOKING,
            'reference' => $booking->file_no,
            'idempotency_key' => $this->nextKey($key),
            'cost_center' => CostCenter::forDepartment($booking->dept),
        ]);
    }

    /**
     * Restrict a journal query to entries that are not this action's — the
     * fund's entries share the revenue entries' source and reference, but
     * are never part of what a booking collected.
     *
     * @param  Builder<JournalEntry>  $query
     * @return Builder<JournalEntry>
     */
    public static function excludeFromRevenue($query)
    {
        return $query->where(fn ($q) => $q->whereNull('idempotency_key')
            ->orWhere('idempotency_key', 'not like', self::KEY_PREFIX.'%'));
    }

    /**
     * Re-align a booking's posted fund entries with its service's current fee
     * and revenue account (the service was edited), or with an edited
     * booking's pay method and visit date. Bookings whose fee was never
     * posted are left to the normal payment flow.
     *
     * @param  bool  $isDateChanged  the edit moved the booking to another visit date
     */
    public function resync(Booking $booking, bool $isDateChanged = false): void
    {
        $booking->unsetRelation('service');

        $transferKey = self::KEY_PREFIX.":{$booking->file_no}";
        $revenueKey = self::KEY_PREFIX."_revenue:{$booking->file_no}";

        $transfers = $this->liveEntries($transferKey)->get();
        $revenueShares = $this->liveEntries($revenueKey)->get();

        if ($transfers->isEmpty() && $revenueShares->isEmpty()) {
            return;
        }

        $fee = $this->isChargeable($booking) ? round($this->resolveFee($booking) ?? 0.0, 2) : 0.0;
        $revenueAccountId = (string) $this->bookingRevenueAccount->idFor($booking);

        $isAligned = $transfers->every(fn (JournalEntry $entry): bool => round((float) $entry->amount, 2) === $fee)
            && $revenueShares->every(fn (JournalEntry $entry): bool => round((float) $entry->amount, 2) === $fee
                && (string) $entry->debit_account_id === $revenueAccountId)
            && (! $isDateChanged || ! $transfers->concat($revenueShares)->contains(fn (JournalEntry $entry): bool => $this->monthlySettlement
                ->isMisdated($entry->date->toDateString(), $booking->visit_date->toDateString())));

        if ($isAligned) {
            return;
        }

        foreach ($transfers->concat($revenueShares) as $entry) {
            $this->journalService->reverse(
                entry: $entry,
                reversalSource: JournalSource::REVERSAL,
                reference: $booking->file_no,
                description: "عكس رسوم خزنة التطوير — تعديل الخدمة: {$booking->file_no}",
                date: $entry->date->toDateString(),
            );
        }

        $this->execute($booking);
    }

    /**
     * The fee is due once any part of a private booking was collected in
     * cash: finishing it by card does not give the fee back.
     */
    private function isChargeable(Booking $booking): bool
    {
        if ($booking->pay_method === PayMethod::Cash) {
            return true;
        }

        return ! $booking->pay_method->isThirdParty()
            && self::excludeFromRevenue(JournalEntry::whereIn('source', [
                JournalSource::BOOKING->value,
                JournalSource::AUTO_BOOKING->value,
            ]))
                ->where('reference', $booking->file_no)
                ->where('debit_account_id', $this->accountResolver->id(AccountCode::CASH))
                ->whereNull('reversed_at')
                ->exists();
    }

    /**
     * Live (not reversed) entries for a fund key — the original key, or a
     * re-post of it (`{key}:r{n}`) after the service's fee changed.
     *
     * @return Builder<JournalEntry>
     */
    private function liveEntries(string $key): Builder
    {
        return $this->entriesFor($key)->whereNull('reversed_at');
    }

    /** The key for the next posting: the original first, then `{key}:r{n}`. */
    private function nextKey(string $key): string
    {
        $posted = $this->entriesFor($key)->count();

        return $posted === 0 ? $key : "{$key}:r{$posted}";
    }

    /** @return Builder<JournalEntry> */
    private function entriesFor(string $key): Builder
    {
        return JournalEntry::where(fn (Builder $query) => $query
            ->where('idempotency_key', $key)
            ->orWhere('idempotency_key', 'like', "{$key}:r%"));
    }

    private function resolveFee(Booking $booking): ?float
    {
        if ($booking->service_id === null) {
            return null;
        }

        $fee = $booking->service?->dev_treasury_fee
            ?? Service::whereKey($booking->service_id)->value('dev_treasury_fee');

        return $fee !== null ? (float) $fee : null;
    }
}
