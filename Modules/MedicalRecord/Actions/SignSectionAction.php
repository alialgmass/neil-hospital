<?php

namespace Modules\MedicalRecord\Actions;

use App\Models\User;
use App\Services\ActivityLogService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\MedicalRecord\Catalog\SectionDefinition;
use Modules\MedicalRecord\Enums\FormInstanceStatus;
use Modules\MedicalRecord\Enums\SectionStatus;
use Modules\MedicalRecord\Enums\SignatureAction;
use Modules\MedicalRecord\Models\FormInstance;
use Modules\MedicalRecord\Models\FormSection;
use Modules\MedicalRecord\Models\Signature;
use Modules\MedicalRecord\Services\MedicalRecordWorkflowService;
use Modules\MedicalRecord\Services\ResponsibilityResolver;
use Modules\MedicalRecord\Services\SectionDataPipeline;

/**
 * Signs a section now. submitted_at / signed_at are the server clock; the
 * workflow timestamp is computed once, at the first signature, and never moves.
 *
 * Idempotent: a replayed idempotency key, or re-signing an already-signed
 * section with the same data, returns the existing signature.
 */
class SignSectionAction
{
    public function __construct(
        private readonly MedicalRecordWorkflowService $workflow,
        private readonly ResponsibilityResolver $responsibilities,
        private readonly ActivityLogService $activityLog,
        private readonly SectionDataPipeline $pipeline,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(FormInstance $instance, SectionDefinition $definition, array $data, string $idempotencyKey, User $user): Signature
    {
        SaveSectionDraftAction::guardWritable($instance);

        $key = "{$instance->id}:{$definition->key}:{$idempotencyKey}";

        if ($existing = Signature::query()->where('idempotency_key', $key)->first()) {
            return $existing;
        }

        try {
            return DB::transaction(fn () => $this->sign($instance, $definition, $data, $key, $user));
        } catch (UniqueConstraintViolationException) {
            return Signature::query()->where('idempotency_key', $key)->firstOrFail();
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function sign(FormInstance $instance, SectionDefinition $definition, array $data, string $key, User $user): Signature
    {
        $section = FormSection::createOrFirst(
            ['form_instance_id' => $instance->id, 'section_key' => $definition->key],
            ['status' => SectionStatus::Draft],
        );
        $section = FormSection::query()->whereKey($section->id)->lockForUpdate()->firstOrFail();

        $merged = $this->pipeline->derive($instance, $definition, array_replace($section->data ?? [], $data));

        if ($section->isSigned()) {
            if ($this->pipeline->strip($instance, $definition, $merged) != ($section->data ?? [])) {
                throw ValidationException::withMessages(['section' => 'هذا القسم موقّع بالفعل. استخدم «تصحيح» لتعديله مع ذكر السبب.']);
            }

            return $section->signatures()->latest('signed_at')->firstOrFail();
        }

        $now = now();
        $schedule = $this->workflow->schedule($instance->episode, $definition);
        $stored = $this->pipeline->writeThrough($instance, $definition, $merged);

        $section->update([
            'status' => SectionStatus::Signed,
            'data' => $stored,
            'data_version' => $section->data_version + 1,
            'submitted_at' => $now,
            'submitted_by' => $user->id,
            'signed_at' => $now,
            'signed_by' => $user->id,
            'workflow_timestamp' => $schedule['workflow_timestamp'],
            'available_at' => $schedule['available_at'],
            'out_of_sequence' => $schedule['out_of_sequence'],
        ]);

        $signature = $section->signatures()->create([
            'action' => SignatureAction::Sign,
            'user_id' => $user->id,
            'user_name' => $user->name,
            'role_names' => $user->getRoleNames()->implode(','),
            'responsibility' => $this->responsibilities->signingResponsibility($user, $definition)?->value,
            'signed_at' => $now,
            'data_version' => $section->data_version,
            'data_snapshot' => $merged,
            'out_of_sequence' => $schedule['out_of_sequence'],
            'idempotency_key' => $key,
        ]);

        $this->refreshInstanceStatus($instance, $user);

        $this->activityLog->log(
            action: 'section_signed',
            module: 'medical_record',
            recordId: $section->id,
            description: "توقيع {$instance->form_code} — {$definition->title} بواسطة {$user->name}",
        );

        return $signature;
    }

    /** A form is completed only when every required section is signed — never by elapsed time. */
    public static function refreshInstanceStatus(FormInstance $instance, User $user): void
    {
        $signedKeys = $instance->sections()->where('status', '!=', SectionStatus::Draft)->pluck('section_key')->all();

        $complete = collect($instance->definition()->sections)
            ->filter(fn (SectionDefinition $s) => $s->required)
            ->every(fn (SectionDefinition $s) => in_array($s->key, $signedKeys, true));

        $instance->update($complete
            ? ['status' => FormInstanceStatus::Completed, 'completed_by' => $instance->completed_by ?? $user->id, 'completed_at' => $instance->completed_at ?? now()]
            : ['status' => FormInstanceStatus::InProgress]);
    }
}
