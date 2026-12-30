<?php

namespace Modules\Insurance\Actions;

use Modules\Accounting\Actions\AutoPostInsuranceClaimAction;
use Modules\Admin\Services\ActivityLogService;
use Modules\Booking\Enums\PayStatus;
use Modules\Doctor\Actions\SyncDoctorEntitlementAction;
use Modules\Insurance\Models\InsuranceClaim;
use Modules\Insurance\States\ApprovedState;
use Modules\Insurance\States\DraftState;
use Modules\Insurance\States\PaidState;
use Modules\Insurance\States\RejectedState;
use Modules\Insurance\States\SubmittedState;

class UpdateInsuranceClaimAction
{
    public function __construct(
        private readonly ActivityLogService $activityLogService,
        private readonly AutoPostInsuranceClaimAction $autoPost,
        private readonly SyncDoctorEntitlementAction $syncDoctorEntitlement,
    ) {}

    public function execute(InsuranceClaim $claim, array $data): InsuranceClaim
    {
        $oldStatus = (string) $claim->status;

        // Approval without an explicit approved_amount means "approved in
        // full" — default it to the claim's insurance_share so collection
        // (which is driven entirely by approved_amount, see
        // AutoPostInsuranceClaimAction::onCollect()) always has a basis.
        if (($data['status'] ?? null) === ApprovedState::$name && ! array_key_exists('approved_amount', $data)) {
            $data['approved_amount'] = $claim->insurance_share;
        }

        $claim->update($data);
        $claim->refresh();

        $newStatus = (string) $claim->status;

        // Revenue + receivable are recognized on the service day (guide §2.3);
        // keep that recognition in step with edits while the claim is open.
        if ($claim->status instanceof DraftState || $claim->status instanceof SubmittedState) {
            $this->autoPost->recognize($claim);
        }

        // Post collection entry and mark the booking paid, once nothing is left on the patient,
        // when the claim is collected
        if ($claim->status instanceof PaidState && $oldStatus !== PaidState::$name) {
            $this->autoPost->onCollect($claim);

            if ($claim->booking_id) {
                // The company settled its share; the patient's own share is
                // still to be collected on the pay screen.
                if (round((float) $claim->patient_share - (float) $claim->booking->paid_amount, 2) <= 0) {
                    $claim->booking->update(['pay_status' => PayStatus::Paid->value]);
                }

                // Labs insurance: the doctor's due is recognised only now,
                // at claim settlement.
                $this->syncDoctorEntitlement->execute($claim->booking);
            }
        }

        // Reverse the submitted receivable/revenue entry when a claim is rejected
        if ($newStatus === RejectedState::$name && $oldStatus !== RejectedState::$name) {
            $this->autoPost->onReject($claim);
        }

        $this->activityLogService->log(
            action: 'update',
            module: 'insurance_claims',
            recordId: $claim->id,
            description: "تحديث مطالبة التأمين: {$oldStatus} → {$newStatus}",
            newValues: $data,
        );

        return $claim;
    }
}
