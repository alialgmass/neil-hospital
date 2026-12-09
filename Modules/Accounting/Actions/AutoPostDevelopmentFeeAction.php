<?php

namespace Modules\Accounting\Actions;

use Illuminate\Database\Eloquent\Builder;
use Modules\Accounting\Enums\AccountCode;
use Modules\Accounting\Enums\CostCenter;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Enums\TreasuryType;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\AccountResolver;
use Modules\Accounting\Services\BookingRevenueAccount;
use Modules\Accounting\Services\JournalNarration;
use Modules\Accounting\Services\JournalService;
use Modules\Accounting\Services\TreasuryService;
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
        private readonly TreasuryService $treasuryService,
        private readonly BookingRevenueAccount $bookingRevenueAccount,
    ) {}

    public function execute(Booking $booking): void
    {
        if ($booking->pay_method !== PayMethod::Cash) {
            return;
        }

        $fee = $this->resolveFee($booking);

        if ($fee === null || $fee <= 0) {
            return;
        }

        $key = self::KEY_PREFIX.":{$booking->file_no}";

        if (JournalEntry::where('idempotency_key', $key)->whereNull('reversed_at')->exists()) {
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

        // The transfer leaves the main till (1010), so it must show on the
        // treasury screen as an outflow too — otherwise the screen and the
        // ledger balance of 1010 disagree by the fee.
        $this->treasuryService->record([
            'type' => TreasuryType::Out,
            'description' => $description,
            'amount' => $fee,
            'date' => $date,
            'source' => JournalSource::AUTO_BOOKING,
            'reference_no' => $booking->file_no,
            'booking_id' => $booking->id,
        ]);

        $this->journalService->record([
            'date' => $date,
            'description' => $description,
            'debit_account_id' => $developmentFundId,
            'credit_account_id' => $cashId,
            'amount' => $fee,
            'source' => JournalSource::AUTO_BOOKING,
            'reference' => $booking->file_no,
            'idempotency_key' => $key,
            'cost_center' => CostCenter::Admin,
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

        if (JournalEntry::where('idempotency_key', $key)->whereNull('reversed_at')->exists()) {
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
            'idempotency_key' => $key,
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
