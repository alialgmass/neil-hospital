<?php

namespace Modules\MedicalRecord\Services;

use App\Models\User;
use Modules\MedicalRecord\Catalog\SectionDefinition;
use Modules\MedicalRecord\Models\FormInstance;
use Modules\MedicalRecord\Models\FormSection;
use Modules\MedicalRecord\Models\Signature;

/**
 * Props of the form screen: catalog layout merged with stored sections, the
 * signature trail, and per-section write rights for the current user.
 */
class FormScreenService
{
    public function __construct(
        private readonly ResponsibilityResolver $responsibilities,
        private readonly MedicalRecordWorkflowService $workflow,
        private readonly SourceReferenceService $references,
        private readonly SectionDataPipeline $pipeline,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function props(FormInstance $instance, User $user): array
    {
        $instance->loadMissing(['episode.booking', 'booking.surgery', 'sections.signatures', 'sections.signedBy:id,name']);
        $form = $instance->definition();
        $episode = $instance->episode;
        $booking = $episode->booking;
        $rows = $instance->sections->keyBy('section_key');
        $writable = $episode->acceptsChanges() && ! $instance->isCancelled();

        return [
            'episode' => [
                'id' => $episode->id,
                'file_no' => $episode->file_no,
                'status' => $episode->status->value,
                'status_label' => $episode->status->label(),
                'admitted_at' => $episode->admitted_at?->toIso8601String(),
                'patient_name' => $booking?->patient_name,
                'patient_age' => $booking?->patient_age,
                'service_name' => $booking?->service_name,
            ],
            'form' => $form->toArray(),
            'instance' => [
                'id' => $instance->id,
                'sequence_no' => $instance->sequence_no,
                'status' => $instance->status->value,
                'revision' => $instance->form_revision,
            ],
            'references' => $this->references->for($instance),
            'scans' => $form->acceptsPaperScan() && $booking
                ? $booking->getMedia('archive-files', ['medical_form_instance_id' => $instance->id])
                    ->map(fn ($media) => ['id' => $media->id, 'name' => $media->name, 'file_name' => $media->file_name, 'url' => $media->getUrl(), 'uploaded_at' => $media->created_at?->toIso8601String()])
                    ->values()->all()
                : [],
            'can_attach_scan' => $form->acceptsPaperScan() && $writable && $this->responsibilities->canStart($user, $form),
            'sections' => array_map(
                fn (SectionDefinition $definition) => $this->section($definition, $rows->get($definition->key), $instance, $user, $writable),
                $form->sections,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function section(SectionDefinition $definition, ?FormSection $row, FormInstance $instance, User $user, bool $writable): array
    {
        $schedule = $row?->workflow_timestamp === null && $definition->isInWorkflow()
            ? $this->workflow->schedule($instance->episode, $definition)
            : null;

        return [
            ...$definition->toArray(),
            'status' => $row?->status->value ?? 'draft',
            'data' => (object) ($row?->isSigned() ? $this->pipeline->hydrate($instance, $definition, $row->data ?? []) : ($row?->data ?? [])),
            'data_version' => $row?->data_version ?? 0,
            'submitted_at' => $row?->submitted_at?->toIso8601String(),
            'signed_at' => $row?->signed_at?->toIso8601String(),
            'signed_by_name' => $row?->signedBy?->name,
            'workflow_timestamp' => $row?->workflow_timestamp?->toIso8601String(),
            'available_at' => ($row?->available_at ?? $schedule['available_at'] ?? null)?->toIso8601String(),
            'out_of_sequence' => (bool) $row?->out_of_sequence,
            'can_write' => $writable && $this->responsibilities->canWrite($user, $definition, $instance),
            'can_amend' => $writable && ! $definition->appendOnly && $row?->isSigned() && $this->responsibilities->canAmend($user, $definition, $row->signed_by, $instance),
            'can_override' => $writable && $row?->isSigned() && $user->can('medical_record.workflow.override'),
            'signatures' => $row?->signatures->sortBy('signed_at')->values()->map(fn (Signature $signature) => [
                'id' => $signature->id,
                'action' => $signature->action->value,
                'action_label' => $signature->action->label(),
                'user_name' => $signature->user_name,
                'role_names' => $signature->role_names,
                'responsibility' => $signature->responsibility,
                'signed_at' => $signature->signed_at->toIso8601String(),
                'data_version' => $signature->data_version,
                'reason' => $signature->reason,
                'out_of_sequence' => $signature->out_of_sequence,
            ])->all() ?? [],
        ];
    }
}
