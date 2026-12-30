<?php

namespace Modules\Surgery\Actions;

use Modules\Booking\Models\Booking;
use Modules\Surgery\DTOs\SurgeryData;
use Modules\Surgery\Models\Surgery;
use Modules\Surgery\Services\SurgeryService;
use Modules\Surgery\States\CancelledState;
use Modules\Surgery\States\ScheduledState;

/**
 * Carries a booking edit over to its case on the surgery / lasik / laser
 * screen. Only what the edit changed is written: the appointment, the
 * anaesthesia, the notes, the progress and the delegated doctors recorded by
 * the operations staff stay as they are.
 */
class SyncBookingSurgeryAction
{
    public function __construct(
        private readonly SurgeryService $surgeryService,
        private readonly ScheduleSurgeryAction $scheduleSurgery,
    ) {}

    public function execute(Booking $booking, Booking $previous, ?int $bedId): void
    {
        $case = $this->surgeryService->findByBooking($booking->id);

        if (! $booking->dept->isOperation()) {
            // A clinic visit transferred to surgery from the medical record
            // keeps its case; only a booking moved out of operations drops it.
            if ($previous->dept->isOperation()) {
                $this->surgeryService->cancelByBooking($booking->id);
            }

            return;
        }

        // A finished booking that never had a case doesn't get a new one.
        if (! $case && $booking->isCompleted()) {
            return;
        }

        $this->scheduleSurgery->execute(new SurgeryData(
            bookingId: $booking->id,
            dept: $case && $booking->dept === $previous->dept ? $case->dept : $booking->dept,
            orBedId: $bedId,
            surgeonId: $this->changed($booking, $previous, 'doctor_id') || ! $case?->surgeon_id ? $booking->doctor_id : null,
            eye: $this->changed($booking, $previous, 'eye_side') || ! $case?->eye ? $booking->eye_side : null,
            procedure: $this->followsService($case, $booking, $previous) ? $booking->service_name : null,
            status: $case && ! $case->status instanceof CancelledState ? (string) $case->status : ScheduledState::$name,
            scheduledAt: $this->movedAppointment($case, $booking, $previous),
            delegations: null,
        ));
    }

    /** The procedure is the booked service unless the staff typed their own. */
    private function followsService(?Surgery $case, Booking $booking, Booking $previous): bool
    {
        return blank($case?->procedure)
            || $booking->dept !== $previous->dept
            || $case->procedure === $previous->service_name;
    }

    /** The appointment follows a moved visit date, keeping its time. */
    private function movedAppointment(?Surgery $case, Booking $booking, Booking $previous): ?string
    {
        if (! $case?->scheduled_at || ! $this->changed($booking, $previous, 'visit_date')) {
            return null;
        }

        return $booking->visit_date->toDateString().' '.$case->scheduled_at->format('H:i:s');
    }

    private function changed(Booking $booking, Booking $previous, string $attribute): bool
    {
        return $booking->getRawOriginal($attribute) != $previous->getRawOriginal($attribute);
    }
}
