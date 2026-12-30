<?php

namespace Modules\Insurance\Services;

use Modules\Accounting\Actions\AutoPostBookingPaymentAction;
use Modules\Accounting\Enums\AccountCode;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Booking\Models\Booking;
use Modules\Insurance\Models\InsuranceClaim;
use Modules\Insurance\States\RejectedState;

/**
 * The revenue an insurance case's doctor fee is paid out of: the company's
 * claim (fee on 5130) or, on a case the company pays nothing of, what the
 * patient paid (fee on the department's own doctor expense, like a cash case).
 */
class InsuranceRevenueService
{
    public function __construct(private readonly AutoPostBookingPaymentAction $bookingPayment) {}

    public function isFundedByPatient(Booking $booking): bool
    {
        return $this->isPaidByPatientOnly($booking) && $this->bookingPayment->hasLiveRevenue($booking);
    }

    /**
     * Why the case can't be completed yet, or null when it can. Judged on the
     * booking's figures as given: an edit may complete it in the same save
     * that raises its claim.
     */
    public function completionBlocker(Booking $booking): ?string
    {
        if ($this->claimOf($booking)?->status instanceof RejectedState) {
            return 'لا يمكن إكمال الحجز — مطالبة التأمين مرفوضة. أعد إرسالها، أو حوّل الحجز لكاش وسجّل الدفع.';
        }

        if (! $this->isPaidByPatientOnly($booking) || (float) $booking->paid_amount > 0) {
            return null;
        }

        return 'لا يمكن إكمال الحجز — شركة التأمين مش بتدفع حاجة في الخدمة دي والمريض لسه ما دفعش. حصّل المبلغ من المريض أولاً.';
    }

    public function hasRecognizedClaim(Booking $booking): bool
    {
        $claim = $this->claimOf($booking);

        return $claim !== null && JournalEntry::where('idempotency_key', 'like', "insurance_claim_submit:{$claim->id}%")
            ->whereIn('credit_account_id', Account::whereIn('code', AccountCode::insuranceRevenueCodes())->select('id'))
            ->whereNull('reversed_at')
            ->whereNull('reversal_of_id')
            ->exists();
    }

    private function isPaidByPatientOnly(Booking $booking): bool
    {
        $claim = $this->claimOf($booking);

        if ($claim !== null && (float) $claim->insurance_share > 0) {
            return false;
        }

        return (float) $booking->ins_amount <= 0
            || ($claim === null && app(InsuranceCoverageService::class)->isUncovered($booking->ins_company_id, $booking->service_id));
    }

    private function claimOf(Booking $booking): ?InsuranceClaim
    {
        return InsuranceClaim::where('booking_id', $booking->id)->first();
    }
}
