<?php

namespace Modules\MedicalRecord\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Modules\Booking\Models\Booking;
use Modules\MedicalRecord\Actions\OpenEpisodeAction;
use Modules\MedicalRecord\Catalog\FormCatalog;
use Modules\MedicalRecord\Catalog\FormDefinition;
use Modules\MedicalRecord\Catalog\SectionDefinition;
use Modules\MedicalRecord\Enums\EpisodeStatus;
use Modules\MedicalRecord\Enums\FormInstanceStatus;
use Modules\MedicalRecord\Enums\FormKind;
use Modules\MedicalRecord\Enums\MedicalResponsibility;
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
            ->with(['formInstances.sections.signatures', 'trackingEntries', 'booking:id,patient_name,file_no,service_name'])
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
                'awaiting' => $this->unsignedSections($form, $instances)->map(fn (SectionDefinition $s) => $this->responsibilityLabel($s))->unique()->values()->all(),
                'can_start' => $user !== null && $episode->acceptsChanges() && $this->responsibilities->canStart($user, $form),
                'instances' => $instances->map(fn (FormInstance $instance) => [
                    'id' => $instance->id,
                    'sequence_no' => $instance->sequence_no,
                    'status' => $instance->status->value,
                ])->all(),
            ];
        })->values();

        $fillable = $forms->where('kind', FormKind::Form->value);

        $missing = collect(FormCatalog::all())
            ->flatMap(fn (FormDefinition $form) => $this->unsignedSections($form, ($instancesByCode[$form->code] ?? collect())))
            ->countBy(fn (SectionDefinition $s) => $this->responsibilityLabel($s))
            ->map(fn (int $count, string $label) => ['label' => $label, 'count' => $count])
            ->values();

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
            'missing_signatures' => $missing->all(),
            'can_track' => (bool) $user?->can('medical_record.tracking.write'),
            'can_discharge' => $episode->isOpen() && (bool) $user?->canAny(['medical_record.discharge.write', 'medical_record.manage']),
            'can_close' => $episode->status === EpisodeStatus::Discharged && (bool) $user?->canAny(['medical_record.discharge.write', 'medical_record.manage']),
            'can_cancel' => $episode->acceptsChanges() && (bool) $user?->can('medical_record.manage'),
            'can_print' => (bool) $user?->can('medical_record.print'),
            'timeline' => $this->timeline($episode),
        ];
    }

    /**
     * Required sections still unsigned in started, non-cancelled instances.
     *
     * @param  Collection<int, FormInstance>  $instances
     * @return Collection<int, SectionDefinition>
     */
    private function unsignedSections(FormDefinition $form, Collection $instances): Collection
    {
        return $instances
            ->reject->isCancelled()
            ->flatMap(function (FormInstance $instance) use ($form) {
                $signed = $instance->sections->filter->isSigned()->pluck('section_key')->all();

                return collect($form->sections)->filter(fn (SectionDefinition $s) => $s->required && ! $s->appendOnly && ! in_array($s->key, $signed, true));
            })
            ->values();
    }

    private function responsibilityLabel(SectionDefinition $section): string
    {
        return collect($section->responsibilities)->map(fn (MedicalResponsibility $r) => $r->label())->implode(' / ');
    }

    /**
     * Chronological events by actual server time: signatures, amendments,
     * overrides and file transfers. Workflow times are not events.
     *
     * @return list<array<string, mixed>>
     */
    private function timeline(Episode $episode): array
    {
        $events = collect();

        foreach ($episode->formInstances as $instance) {
            $form = FormCatalog::find($instance->form_code);

            foreach ($instance->sections as $section) {
                foreach ($section->signatures as $signature) {
                    $events->push([
                        'at' => $signature->signed_at,
                        'type' => 'signature',
                        'action' => $signature->action->value,
                        'action_label' => $signature->action->label(),
                        'form_code' => $instance->form_code,
                        'form_name' => $form?->nameAr,
                        'instance_id' => $instance->id,
                        'section_title' => $form?->section($section->section_key)?->title,
                        'user_name' => $signature->user_name,
                        'reason' => $signature->reason,
                        'out_of_sequence' => $signature->out_of_sequence,
                    ]);
                }
            }
        }

        foreach ($episode->trackingEntries as $entry) {
            $events->push([
                'at' => $entry->moved_at,
                'type' => 'tracking',
                'action' => 'transfer',
                'action_label' => 'نقل الملف',
                'form_code' => 'NIC-MR-FM-27',
                'form_name' => 'تتبع الملف الطبي',
                'instance_id' => null,
                'section_title' => "{$entry->from_location} ← {$entry->to_location}",
                'user_name' => "{$entry->delivered_by_name} ← {$entry->received_by_name}",
                'reason' => $entry->notes,
                'out_of_sequence' => false,
            ]);
        }

        return $events
            ->sortBy(fn (array $event) => $event['at']->getTimestamp())
            ->values()
            ->map(fn (array $event) => [...$event, 'at' => $event['at']->toIso8601String()])
            ->all();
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
