<?php

namespace Modules\Surgery\Actions;

use App\Services\ActivityLogService;
use Modules\Accounting\Actions\AutoPostBookingPaymentAction;
use Modules\Booking\Actions\EnsureBookingIsPaidAction;
use Modules\Booking\Enums\PayStatus;
use Modules\Booking\Observers\BookingAccountingObserver;
use Modules\Booking\Repositories\Contracts\BookingRepositoryInterface;
use Modules\Booking\States\CompletedElectronicState;
use Modules\Doctor\Actions\SyncBookingDoctorDuesAction;
use Modules\Doctor\Actions\SyncDoctorEntitlementAction;
use Modules\Surgery\Models\Surgery;
use Modules\Surgery\Services\SurgeryService;
use Modules\Surgery\States\CancelledState;
use Modules\Surgery\States\CompletedState;
use Modules\Surgery\States\PrepState;
use Modules\Surgery\States\ScheduledState;
use Modules\Surgery\States\SurgeryStatus;

class UpdateSurgeryStatusAction
{
    public function __construct(
        private readonly ActivityLogService $activityLog,
        private readonly SurgeryService $surgeryService,
        private readonly BookingRepositoryInterface $bookingRepository,
        private readonly AutoPostBookingPaymentAction $autoPost,
        private readonly SyncDoctorEntitlementAction $syncDoctorEntitlement,
        private readonly SyncBookingDoctorDuesAction $syncBookingDoctorDues,
        private readonly ModifySurgerySupplyLineAction $supplyLines,
        private readonly EnsureBookingIsPaidAction $ensureBookingIsPaid,
    ) {}

    public function execute(string $id, string|SurgeryStatus $status): Surgery
    {
        $surgery = Surgery::findOrFail($id);
        $hadNotStarted = $surgery->status instanceof ScheduledState || $surgery->status instanceof PrepState;

        // Completing the case completes its booking with it.
        if ((string) $status === CompletedState::$name
            && $surgery->booking?->status->canTransitionTo(CompletedElectronicState::class)) {
            $this->ensureBookingIsPaid->execute($surgery->booking);
        }

        if ($surgery->status->canTransitionTo($status)) {
            $surgery->status->transitionTo($status);
        }

        $statusLabel = $status instanceof SurgeryStatus ? $status->label() : $status;

        // Free the bed for new scheduling, but keep the surgery's bed link intact
        // so the completed case still shows on the beds screen.
        if ($surgery->status->equals(CompletedState::class) && $surgery->or_bed_id) {
            $this->surgeryService->markBedAvailable($surgery->or_bed_id);
        }

        // Cancelled before it started: nothing was used, so the supplies go
        // back to the store. Once it is under way they count as consumed.
        if ($hadNotStarted && $surgery->status instanceof CancelledState) {
            $this->supplyLines->returnAll($surgery);

            // The returned supplies may have been the doctor's debt.
            if ($surgery->booking_id) {
                BookingAccountingObserver::scheduleResync($surgery->booking_id);
            }
        }

        // Sync the linked booking: completing a surgery from the operations side
        // marks its booking "مكتمل - إلكتروني" so it drops off the booking screen
        // like a normally-completed booking, and posts accounting the same way.
        if ($surgery->status->equals(CompletedState::class) && $surgery->booking_id) {
            $booking = $this->bookingRepository->findOrFail($surgery->booking_id);

            if ($booking->status->canTransitionTo(CompletedElectronicState::class)) {
                $booking->status->transitionTo(CompletedElectronicState::class);

                $this->syncDoctorEntitlement->execute($booking->fresh());

                if ($booking->pay_status === PayStatus::Paid && ! $booking->isInsurance()) {
                    $this->autoPost->execute($booking);
                }

                $this->syncBookingDoctorDues->execute($booking->fresh());
            }
        }

        $this->activityLog->log(
            action: 'status_updated',
            module: $surgery->dept->value ?? 'surgery',
            recordId: $id,
            description: "تغيير حالة الإجراء إلى: {$statusLabel}",
        );

        return $surgery->fresh();
    }
}
