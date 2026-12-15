<?php

namespace Modules\MedicalRecord\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Modules\Booking\Models\Booking;
use Modules\MedicalRecord\Actions\OpenEpisodeAction;
use Modules\MedicalRecord\Catalog\FormCatalog;
use Modules\MedicalRecord\Catalog\FormDefinition;
use Modules\MedicalRecord\Enums\FormInstanceStatus;
use Modules\MedicalRecord\Models\Episode;
use Modules\MedicalRecord\Models\FormInstance;

/**
 * Builds the «الملف الطبي» tab of the patient file: each episode of the shown
 * bookings with the catalog forms and their completion state.
 */
class MedicalRecordDashboardService
{
    public function __construct(private readonly ResponsibilityResolver $responsibilities) {}

    /**
     * @param  Collection<int, Booking>  $bookings
     * @return array<string, mixed>|null null when the user may not view medical records
     */
    public function forBookings(Collection $bookings, ?User $user): ?array
    {
        if (! $user?->can('medical_record.view')) {
            return null;
        }

        $episodes = Episode::query()
            ->whereIn('booking_id', $bookings->pluck('id'))
            ->with(['formInstances.sections', 'booking:id,patient_name,file_no,service_name'])
            ->orderByDesc('admitted_at')
            ->get();

        $withEpisode = $episodes->pluck('booking_id')->all();
        $canOpen = $user->can('medical_record.index.write');

        return [
            'episodes' => $episodes->map(fn (Episode $episode) => $this->episodeSummary($episode, $user))->values()->all(),
            'can_open' => $canOpen,
            'openable_bookings' => $canOpen
                ? $bookings
                    ->filter(fn ($booking) => in_array($booking->dept, OpenEpisodeAction::ADMISSION_DEPARTMENTS, true) && ! in_array($booking->id, $withEpisode, true))
                    ->map(fn ($booking) => ['id' => $booking->id, 'service_name' => $booking->service_name, 'dept' => $booking->dept->value, 'visit_date' => $booking->visit_date?->toDateString()])
                    ->values()->all()
                : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function episodeSummary(Episode $episode, ?User $user = null): array
    {
        $instancesByCode = $episode->formInstances->groupBy('form_code');

        $forms = collect(FormCatalog::all())->map(function (FormDefinition $form) use ($instancesByCode, $episode, $user) {
            /** @var Collection<int, FormInstance> $instances */
            $instances = ($instancesByCode[$form->code] ?? collect())->sortBy('sequence_no')->values();

            return [
                ...$form->toArray(),
                'status' => $this->formStatus($form, $instances)->value,
                'can_start' => $user !== null && $episode->acceptsChanges() && $this->responsibilities->canStart($user, $form),
                'instances' => $instances->map(fn (FormInstance $instance) => [
                    'id' => $instance->id,
                    'sequence_no' => $instance->sequence_no,
                    'status' => $instance->status->value,
                ])->all(),
            ];
        })->values();

        $fillable = $forms->where('kind', 'form');

        return [
            'id' => $episode->id,
            'booking_id' => $episode->booking_id,
            'file_no' => $episode->file_no,
            'dept' => $episode->dept->value,
            'dept_label' => $episode->dept->label(),
            'service_name' => $episode->booking?->service_name,
            'status' => $episode->status->value,
            'status_label' => $episode->status->label(),
            'admitted_at' => $episode->admitted_at?->toIso8601String(),
            'discharged_at' => $episode->discharged_at?->toIso8601String(),
            'progress' => [
                'completed' => $fillable->where('status', FormInstanceStatus::Completed->value)->count(),
                'total' => $fillable->count(),
            ],
            'forms' => $forms->all(),
        ];
    }

    /**
     * @param  Collection<int, FormInstance>  $instances
     */
    private function formStatus(FormDefinition $form, Collection $instances): FormInstanceStatus
    {
        $active = $instances->reject->isCancelled();

        if ($active->isEmpty()) {
            return FormInstanceStatus::Pending;
        }

        return $active->every(fn (FormInstance $i) => $i->status === FormInstanceStatus::Completed)
            ? FormInstanceStatus::Completed
            : FormInstanceStatus::InProgress;
    }
}
