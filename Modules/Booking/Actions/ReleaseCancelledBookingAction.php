<?php

namespace Modules\Booking\Actions;

use Modules\Accounting\Actions\AutoPostInsuranceClaimAction;
use Modules\Accounting\Actions\ReverseBookingPaymentAction;
use Modules\Booking\Models\Booking;
use Modules\Booking\States\CancelledState;
use Modules\Doctor\Actions\SyncDoctorEntitlementAction;
use Modules\Surgery\Services\SurgeryService;

/**
 * What a cancelled booking lets go of, whichever screen cancelled it: its
 * case, the collected revenue and the doctor's dues posted for it, the
 * doctor's entitlement and the insurance receivable. Idempotent.
 */
class ReleaseCancelledBookingAction
{
    public function __construct(
        private readonly SurgeryService $surgeryService,
        private readonly ReverseBookingPaymentAction $reversal,
        private readonly SyncDoctorEntitlementAction $syncDoctorEntitlement,
        private readonly AutoPostInsuranceClaimAction $autoPostInsuranceClaim,
    ) {}

    public function execute(Booking $booking): void
    {
        $this->surgeryService->updateStatusByBooking($booking->id, CancelledState::$name);
        $this->reversal->execute($booking);
        $this->syncDoctorEntitlement->voidFor($booking);
        $this->autoPostInsuranceClaim->reverseForBooking($booking->id, 'إلغاء الحجز');
    }
}
