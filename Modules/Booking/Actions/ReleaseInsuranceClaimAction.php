<?php

namespace Modules\Booking\Actions;

use Illuminate\Validation\ValidationException;
use Modules\Booking\Models\Booking;
use Modules\Insurance\Actions\DeleteInsuranceClaimAction;
use Modules\Insurance\Models\InsuranceClaim;
use Modules\Insurance\States\DraftState;
use Modules\Insurance\States\RejectedState;

/**
 * A booking moved off its insurer: the claim raised for it, and the revenue
 * and receivable that claim recognized, go with it. Otherwise the company
 * keeps owing for a case the patient now pays for.
 */
class ReleaseInsuranceClaimAction
{
    public function __construct(private readonly DeleteInsuranceClaimAction $deleteInsuranceClaim) {}

    /**
     * Refuse the change when the claim is already with the company. Checked
     * before anything is written.
     *
     * @throws ValidationException
     */
    public function assertReleasable(Booking $booking): void
    {
        $claim = $this->claimOf($booking);

        if ($claim === null || $claim->status instanceof DraftState || $claim->status instanceof RejectedState) {
            return;
        }

        throw ValidationException::withMessages([
            'ins_company_id' => "لا يمكن تحويل الحجز من التأمين — المطالبة الخاصة به \"{$claim->status->label()}\". ارفض المطالبة أولاً من شاشة التأمين.",
        ]);
    }

    /** A rejected claim already reversed its revenue and stays as history. */
    public function execute(Booking $booking): void
    {
        $claim = $this->claimOf($booking);

        if ($claim?->status instanceof DraftState) {
            $this->deleteInsuranceClaim->execute($claim);
        }
    }

    private function claimOf(Booking $booking): ?InsuranceClaim
    {
        return InsuranceClaim::where('booking_id', $booking->id)->first();
    }
}
