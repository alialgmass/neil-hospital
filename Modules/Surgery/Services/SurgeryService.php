<?php

namespace Modules\Surgery\Services;

use App\Enums\Department;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Modules\Booking\Models\Booking;
use Modules\Booking\Models\Service;
use Modules\Booking\States\ConfirmedState as BookingConfirmedState;
use Modules\Booking\States\WaitingState as BookingWaitingState;
use Modules\Doctor\Models\Doctor;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\SupplyBundle;
use Modules\Surgery\Actions\UpdateSurgeryStatusAction;
use Modules\Surgery\DTOs\SuppliesUsedData;
use Modules\Surgery\DTOs\SurgeryData;
use Modules\Surgery\Models\OrBed;
use Modules\Surgery\Models\OrRoom;
use Modules\Surgery\Models\Surgery;
use Modules\Surgery\Repositories\Contracts\SurgeryRepositoryInterface;
use Modules\Surgery\States\CancelledState;
use Modules\Surgery\States\CompletedState;
use Modules\Surgery\States\InProgressState;
use Modules\Surgery\States\PrepState;
use Modules\Surgery\States\ScheduledState;

class SurgeryService
{
    public function __construct(private readonly SurgeryRepositoryInterface $surgeryRepository) {}

    public function list(string $dept, ?string $status = null, int $perPage = 20): LengthAwarePaginator
    {
        return $this->surgeryRepository->paginateByDept($dept, $status, $perPage);
    }

    public function findOrFail(string $id): Surgery
    {
        return $this->surgeryRepository->findOrFail($id);
    }

    public function findByBooking(string $bookingId): ?Surgery
    {
        return $this->surgeryRepository->findByBooking($bookingId);
    }

    /** What the form left empty is taken from the booking, when given. */
    public function schedule(SurgeryData $data, ?Booking $booking = null): Surgery
    {
        return $this->surgeryRepository->create([
            'booking_id' => $data->bookingId,
            'dept' => $data->dept,
            'or_bed_id' => $data->orBedId,
            'bed_no' => $data->bedNo,
            'surgeon_id' => $data->surgeonId ?? $booking?->doctor_id,
            'eye' => $data->eye ?? $booking?->eye_side,
            'procedure' => $data->procedure ?? ($booking?->dept === $data->dept ? $booking->service_name : null),
            'anaesthesia' => $data->anaesthesia,
            'status' => $data->status,
            'pre_op_notes' => $data->preOpNotes,
            'scheduled_at' => $data->scheduledAt,
        ]);
    }

    /** A field left empty keeps its recorded value instead of wiping it. */
    public function update(string $id, SurgeryData $data): Surgery
    {
        // A case moved to a department without beds gives its bed back.
        $releasedBed = $data->dept->usesBeds() ? [] : ['or_bed_id' => null];

        return $this->surgeryRepository->update($id, $releasedBed + array_filter([
            'dept' => $data->dept,
            'or_bed_id' => $data->orBedId,
            'bed_no' => $data->bedNo,
            'surgeon_id' => $data->surgeonId,
            'eye' => $data->eye,
            'procedure' => $data->procedure,
            'anaesthesia' => $data->anaesthesia,
            'status' => $data->status,
            'pre_op_notes' => $data->preOpNotes,
            'scheduled_at' => $data->scheduledAt,
        ], fn (mixed $value): bool => $value !== null));
    }

    public function updateStatusByBooking(string $bookingId, string $status): void
    {
        $surgery = $this->findByBooking($bookingId);

        // The laser screen has no progress steps, so its case closes together
        // with the booking.
        if ($surgery && $surgery->dept === Department::Laser && $status === CompletedState::$name) {
            $surgery->update(['status' => CompletedState::$name, 'ended_at' => $surgery->ended_at ?? now()]);

            return;
        }

        if ($surgery) {
            app(UpdateSurgeryStatusAction::class)->execute($surgery->id, $status);
        }
    }

    /** Closes an unfinished case whose booking is deleted or leaves operations. */
    public function cancelByBooking(string $bookingId): void
    {
        $surgery = $this->findByBooking($bookingId);

        if ($surgery?->status->canTransitionTo(CancelledState::class)) {
            app(UpdateSurgeryStatusAction::class)->execute($surgery->id, CancelledState::$name);
        }
    }

    public function markBedAvailable(int $bedId): void
    {
        OrBed::whereKey($bedId)->update(['status' => 'available']);
    }

    public function isBedAvailable(int $bedId, string $scheduledAt, ?string $excludeSurgeryId = null): bool
    {
        return ! Surgery::where('or_bed_id', $bedId)
            ->whereHas('booking')
            ->when($excludeSurgeryId, fn ($q) => $q->where('id', '!=', $excludeSurgeryId))
            ->where(function ($query) use ($scheduledAt) {
                // 1. Physically occupied by an active surgery right now
                $query->whereIn('status', [PrepState::$name, InProgressState::$name])
                    // 2. OR reserved for someone else on the exact same date
                    ->orWhere(function ($q) use ($scheduledAt) {
                        $q->where('status', ScheduledState::$name)
                            ->whereDate('scheduled_at', date('Y-m-d', strtotime($scheduledAt)));
                    });
            })
            ->exists();
    }

    public function recordSupplies(SuppliesUsedData $data): Surgery
    {
        return DB::transaction(function () use ($data) {
            // Row lock: concurrent saves on the same case must not lose each other's lines.
            $surgery = Surgery::whereKey($data->surgeryId)->lockForUpdate()->firstOrFail();
            $merged = array_merge($surgery->supplies_used ?? [], $data->items);
            $total = array_sum(array_map(fn ($item) => (float) ($item['total'] ?? 0), $merged));

            return $this->surgeryRepository->update($data->surgeryId, [
                'supplies_used' => $merged,
                'supply_total' => $total,
            ]);
        });
    }

    /**
     * Bookings still to be placed (for the scheduling dropdown): no active
     * case yet, or one opened by the booking itself that still needs its bed
     * — or, for laser, which has no beds, its appointment.
     */
    public function getUnscheduledBookings(string $dept): Collection
    {
        $scheduledIds = Surgery::where('dept', $dept)
            ->whereIn('status', [ScheduledState::$name, PrepState::$name, InProgressState::$name])
            ->where(fn ($query) => $query
                ->where('status', '!=', ScheduledState::$name)
                ->orWhereNotNull($dept === Department::Laser->value ? 'scheduled_at' : 'or_bed_id'))
            ->pluck('booking_id');

        return Booking::where('dept', $dept)
            ->whereIn('status', [BookingWaitingState::$name, BookingConfirmedState::$name])
            ->whereNotIn('id', $scheduledIds)
            ->select('id', 'file_no', 'patient_name', 'service_id', 'service_name')
            ->orderByDesc('visit_date')
            ->get();
    }

    /**
     * OR rooms with each bed's active surgery (any dept) so cross-dept occupancy is visible.
     * A case finished today stays visible with a "completed" status instead of vanishing,
     * but an active case on the same bed always takes priority.
     */
    public function getOrRoomsWithBedStatus(string $dept, string $date): Collection
    {
        return OrRoom::with(['beds' => function ($q) use ($date) {
            $q->orderBy('bed_number')
                ->with(['surgery' => function ($sq) use ($date) {
                    $sq->whereHas('booking')->where(function ($statusQuery) use ($date) {
                        $statusQuery->whereIn('status', [ScheduledState::$name, PrepState::$name, InProgressState::$name])
                            ->orWhere(function ($completedQuery) use ($date) {
                                $completedQuery->where('status', CompletedState::$name)
                                    ->whereDate('ended_at', $date);
                            });
                    })
                        ->orderByRaw('CASE status WHEN ? THEN 0 WHEN ? THEN 1 WHEN ? THEN 2 ELSE 3 END', [
                            InProgressState::$name, PrepState::$name, ScheduledState::$name,
                        ])
                        ->with(['booking.doctorDelegations.doctor', 'booking.insuranceCompany:id,name', 'surgeon']);
                }]);
        }])->orderBy('name')->get();
    }

    /** OR rooms for a given date — shows any active surgery regardless of dept (for booking bed picker). */
    public function getOrRoomsForDate(string $date): Collection
    {
        return OrRoom::with(['beds' => function ($q) {
            $q->orderBy('bed_number')
                ->with(['surgery' => function ($sq) {
                    $sq->whereHas('booking')->whereIn('status', [ScheduledState::$name, PrepState::$name, InProgressState::$name]);
                }]);
        }])->orderBy('name')->get();
    }

    /** Total paid revenue for a given dept on today. */
    public function getTodayRevenue(string $dept): float
    {
        return (float) Booking::where('dept', $dept)
            ->whereDate('visit_date', today())
            ->sum('paid_amount');
    }

    public function getAvailableBeds(string $dept, string $date): Collection
    {
        return OrBed::with('room')
            ->whereDoesntHave('surgery', function ($q) use ($dept, $date) {
                $q->where('dept', $dept)
                    ->where(function ($iq) use ($date) {
                        $iq->whereIn('status', [PrepState::$name, InProgressState::$name])
                            ->orWhere(function ($iiq) use ($date) {
                                $iiq->where('status', ScheduledState::$name)
                                    ->whereDate('scheduled_at', $date);
                            });
                    });
            })
            ->get()
            ->map(fn (OrBed $bed) => [
                'id' => $bed->id,
                'label' => "{$bed->room->name} — سرير {$bed->bed_number}",
                'room' => $bed->room->name,
                'number' => $bed->bed_number,
            ]);
    }

    /**
     * Doctors for the delegation/anesthesia pickers, each with their own
     * delegation fee per service (doctor_delegation_fees pivot) — separate
     * from their normal insurance/contract fee (doctor_service), so a
     * delegation/anesthesia line prices itself from the doctor's dedicated
     * delegation rate rather than a generic default.
     */
    public function getActiveDoctors(): Collection
    {
        return Doctor::with('delegationServices:services.id,services.name')
            ->select('id', 'name')
            ->orderBy('name')
            ->get();
    }

    public function getAnesthesiologists(): Collection
    {
        return Doctor::with('delegationServices:services.id,services.name')
            ->where('is_anesthesiologist', true)
            ->where('is_active', true)
            ->select('id', 'name')
            ->orderBy('name')
            ->get();
    }

    /**
     * Services for the delegation/anesthesia pickers on the schedule form —
     * any active service in the department is a valid candidate for either
     * role, priced from the doctor's own per-service fee (see getActiveDoctors()).
     */
    public function getDelegationServices(string $dept): Collection
    {
        return Service::where('dept', $dept)
            ->where('status', 'active')
            ->orderBy('name')
            ->get(['id', 'name', 'default_dr_fee']);
    }

    public function getActiveInventoryItems(): Collection
    {
        return InventoryItem::select('id', 'name', 'code', 'sell_price', 'quantity')
            ->active()
            ->where('quantity', '>', 0)
            ->orderBy('name')
            ->get();
    }

    public function getActiveBundles(string $dept): Collection
    {
        return SupplyBundle::with('items')
            ->where('is_active', true)
            ->where(function ($q) use ($dept) {
                $q->where('dept', $dept)->orWhereNull('dept');
            })
            ->orderBy('name')
            ->get(['id', 'name', 'dept', 'price', 'notes']);
    }
}
