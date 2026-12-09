<?php

namespace Modules\Doctor\Actions;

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
use Modules\Accounting\Services\SubledgerAccountResolver;
use Modules\Booking\Models\Booking;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Models\DoctorPayment;
use Modules\Doctor\Services\DoctorClaimsService;

/**
 * Books the doctor's debt for the period being paid out, at the moment it is
 * paid: the debt is never stored — DoctorClaimsService computes it from the
 * period's cases closed out with nothing collected — so this is the one entry
 * that records it. Dr the doctor's payable / Cr what the uncollected case
 * cost (the department's revenue; for surgery the supplies sold (4070) and
 * the delegated fees).
 *
 * The deduction is capped at the period's dues, taken from the oldest case
 * first, and synced per case: paying the same period again, or a later
 * period that overlaps it, never deducts a case twice.
 */
class PostDoctorDebtDeductionAction
{
    public const KEY_PREFIX = 'doctor_debt_deduction';

    public function __construct(
        private readonly DoctorClaimsService $doctorClaimsService,
        private readonly JournalService $journalService,
        private readonly SubledgerAccountResolver $subledgers,
        private readonly AccountResolver $accountResolver,
        private readonly BookingRevenueAccount $bookingRevenueAccount,
    ) {}

    /**
     * @param  bool  $release  the period's last payout was cancelled: take back what it deducted
     */
    public function execute(DoctorPayment $payment, bool $release = false): void
    {
        $doctor = Doctor::find($payment->doctor_id);

        if ($doctor === null) {
            return;
        }

        $claims = $this->doctorClaimsService->calculateClaims(
            $doctor->id,
            $payment->period_from?->toDateString(),
            $payment->period_to?->toDateString(),
        );

        $date = $payment->paid_at?->toDateString() ?? today()->toDateString();

        foreach ($this->caseTargets($claims, $release) as $bookingId => $target) {
            $booking = Booking::find($bookingId);

            if ($booking) {
                $this->syncCase($booking, $doctor, $target, $date);
            }
        }
    }

    /**
     * The period's debt not yet in the journal: what a payout for the period
     * would still post. A zero-amount payout is allowed only when this is
     * above zero (the debt ate the whole dues, so nothing is paid in cash).
     */
    public function unpostedDebt(string $doctorId, ?string $from, ?string $to): float
    {
        $claims = $this->doctorClaimsService->calculateClaims($doctorId, $from, $to);
        $unposted = 0.0;

        foreach ($this->caseTargets($claims) as $bookingId => $target) {
            $fileNo = Booking::whereKey($bookingId)->value('file_no');

            if ($fileNo !== null) {
                $unposted += max(0.0, $target - $this->postedFor($fileNo)->sum('amount'));
            }
        }

        return round($unposted, 2);
    }

    /**
     * The debt to book per case (booking id => amount): the period's
     * deduction spread over its written-off cases, oldest first.
     *
     * @param  array<string, mixed>  $claims  DoctorClaimsService::calculateClaims() result
     * @return array<string, float>
     */
    private function caseTargets(array $claims, bool $release = false): array
    {
        $remaining = $release ? 0.0 : (float) $claims['debt_deducted'];

        $debtCases = collect($claims['rows'])
            ->filter(fn (array $row): bool => ($row['debt_incurred'] ?? 0) > 0)
            ->sortBy(fn (array $row): string => (string) $row['date']);

        $targets = [];

        foreach ($debtCases as $row) {
            $target = round(min((float) $row['debt_incurred'], max(0.0, $remaining)), 2);
            $remaining = round($remaining - $target, 2);
            $targets[(string) $row['booking_id']] = $target;
        }

        return $targets;
    }

    /**
     * @return Collection<int, JournalEntry>
     */
    private function postedFor(string $fileNo): Collection
    {
        return JournalEntry::where('reference', $fileNo)
            ->where('source', JournalSource::DOCTOR_PAYMENT->value)
            ->where('idempotency_key', 'like', self::KEY_PREFIX.":{$fileNo}:%")
            ->whereNull('reversed_at')
            ->whereNull('reversal_of_id')
            ->get();
    }

    private function syncCase(Booking $booking, Doctor $doctor, float $target, string $date): void
    {
        $entries = JournalEntry::where('reference', $booking->file_no)
            ->where('source', JournalSource::DOCTOR_PAYMENT->value)
            ->where('idempotency_key', 'like', self::KEY_PREFIX.":{$booking->file_no}:%");

        $live = $this->postedFor($booking->file_no);
        $posted = round((float) $live->sum('amount'), 2);

        if ($posted === $target) {
            return;
        }

        foreach ($live as $entry) {
            $this->journalService->reverse(
                entry: $entry,
                reversalSource: JournalSource::DOCTOR_PAYMENT,
                reference: $booking->file_no,
                description: "عكس خصم مديونية طبيب — ملف: {$booking->file_no}",
                date: $date,
            );
        }

        $payableId = $this->subledgers->forDoctor($doctor->id);
        $round = (clone $entries)->count();

        foreach ($this->components($booking, $target) as $creditAccountId => $amount) {
            $this->journalService->record([
                'date' => $date,
                'description' => JournalNarration::make('خصم مديونية من مستحقات الطبيب — حالة لم يُحصَّل منها شيء', [
                    'الطبيب' => $doctor->name,
                    'ملف' => $booking->file_no,
                    'المريض' => $booking->patient_name,
                    'الخدمة' => $booking->service_name,
                    'القسم' => $booking->dept,
                    'المبلغ' => JournalNarration::money($amount),
                ]),
                'debit_account_id' => $payableId,
                'credit_account_id' => $creditAccountId,
                'amount' => $amount,
                'source' => JournalSource::DOCTOR_PAYMENT,
                'reference' => $booking->file_no,
                'idempotency_key' => self::KEY_PREFIX.":{$booking->file_no}:{$round}:{$creditAccountId}:{$amount}",
                'cost_center' => CostCenter::forDepartment($booking->dept),
            ]);
        }
    }

    /**
     * What the uncollected case cost, by credit account.
     *
     * @return array<string, float>
     */
    private function components(Booking $booking, float $amount): array
    {
        if ($amount <= 0) {
            return [];
        }

        if ($booking->dept !== Department::Surgery) {
            return [$this->bookingRevenueAccount->idFor($booking) => $amount];
        }

        $supplies = round(min($amount, $this->doctorClaimsService->supplyTotalFor($booking->id)), 2);
        $delegated = round($amount - $supplies, 2);

        return array_filter([
            $this->accountResolver->id(AccountCode::SUPPLIES_SALE_REVENUE) => $supplies,
            $this->accountResolver->id(AccountCode::doctorExpenseCode($booking->dept)) => $delegated,
        ], fn (float $value): bool => $value > 0);
    }
}
