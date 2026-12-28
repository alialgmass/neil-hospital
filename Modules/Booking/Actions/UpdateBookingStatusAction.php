<?php

namespace Modules\Booking\Actions;

use App\Enums\Department;
use App\Services\ActivityLogService;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Actions\AutoPostBookingPaymentAction;
use Modules\Accounting\Actions\AutoPostInsuranceClaimAction;
use Modules\Accounting\Actions\ReverseBookingPaymentAction;
use Modules\Booking\Enums\PayMethod;
use Modules\Booking\Enums\PayStatus;
use Modules\Booking\Models\Booking;
use Modules\Booking\Repositories\Contracts\BookingRepositoryInterface;
use Modules\Booking\States\BookingStatus;
use Modules\Booking\States\CancelledState;
use Modules\Booking\States\CompletedState;
use Modules\Doctor\Actions\SyncBookingDoctorDuesAction;
use Modules\Doctor\Actions\SyncDoctorEntitlementAction;
use Modules\Surgery\Services\SurgeryService;
use Spatie\ModelStates\Exceptions\CouldNotPerformTransition;

class UpdateBookingStatusAction
{
    public function __construct(
        private readonly BookingRepositoryInterface $bookingRepository,
        private readonly SurgeryService $surgeryService,
        private readonly AutoPostBookingPaymentAction $autoPost,
        private readonly ReverseBookingPaymentAction $reversal,
        private readonly ActivityLogService $activityLog,
        private readonly SyncDoctorEntitlementAction $syncDoctorEntitlement,
        private readonly AutoPostInsuranceClaimAction $autoPostInsuranceClaim,
        private readonly SyncBookingDoctorDuesAction $syncBookingDoctorDues,
        private readonly EnsureBookingIsPaidAction $ensureBookingIsPaid,
    ) {}

    public function execute(string $id, string|BookingStatus $newStatus, ?string $cancelReason = null): Booking
    {
        $booking = $this->bookingRepository->findOrFail($id);
        $oldStatus = (string) $booking->status;
        $newStatusStr = $newStatus instanceof BookingStatus ? (string) $newStatus : $newStatus;

        if (! BookingStatus::isVisible($newStatusStr)) {
            throw ValidationException::withMessages([
                'status' => 'هذه الحالة مخفية من إعدادات النظام ولا يمكن الانتقال إليها.',
            ]);
        }

        if ($newStatusStr === CompletedState::$name) {
            $this->ensureBookingIsPaid->execute($booking);
        }

        try {
            $booking->status->transitionTo($newStatus);
        } catch (CouldNotPerformTransition $e) {
            throw ValidationException::withMessages([
                'status' => "لا يمكن الانتقال من حالة \"{$oldStatus}\" إلى \"{$newStatusStr}\".",
            ]);
        }

        if ($booking->status instanceof CancelledState) {
            $booking->update(['cancel_reason' => $cancelReason]);
        }

        // 1. Bed Management & Surgery Sync
        if ($booking->status instanceof CompletedState || $booking->status instanceof CancelledState) {
            $this->surgeryService->updateStatusByBooking($booking->id, (string) $booking->status);
        }

        // 2. Accounting Sync — post on completion, reverse on cancellation
        if ($booking->status instanceof CompletedState && $booking->pay_status === PayStatus::Paid && ! $booking->isInsurance()) {
            $this->autoPost->execute($booking);
        }

        if ($booking->isCompleted()) {
            $this->syncDoctorEntitlement->execute($booking);

            // Surgery dues are deferred to completion so they post once, net
            // of the supplies (see Booking::defersDoctorDuesUntilCompletion()).
            // A contract with no agreed fee is accrued here as well.
            if ($booking->dept === Department::Surgery || $booking->pay_method === PayMethod::Contract) {
                $this->syncBookingDoctorDues->execute($booking->fresh());
            }
        }

        if ($booking->status instanceof CancelledState) {
            $this->reversal->execute($booking);
            $this->syncDoctorEntitlement->voidFor($booking);
            $this->autoPostInsuranceClaim->reverseForBooking($booking->id, 'إلغاء الحجز');
        }

        $this->activityLog->log(
            action: 'status_changed',
            module: 'booking',
            recordId: $booking->id,
            description: "تغيير حالة الحجز {$booking->file_no}: {$oldStatus} → ".(string) $booking->status,
        );

        return $booking->fresh();
    }
}
