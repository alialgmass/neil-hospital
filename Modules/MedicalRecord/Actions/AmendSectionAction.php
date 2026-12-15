<?php

namespace Modules\MedicalRecord\Actions;

use App\Models\User;
use App\Services\ActivityLogService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\MedicalRecord\Catalog\SectionDefinition;
use Modules\MedicalRecord\Enums\SectionStatus;
use Modules\MedicalRecord\Enums\SignatureAction;
use Modules\MedicalRecord\Models\FormInstance;
use Modules\MedicalRecord\Models\FormSection;
use Modules\MedicalRecord\Models\Signature;
use Modules\MedicalRecord\Services\ResponsibilityResolver;
use Modules\MedicalRecord\Services\SectionDataPipeline;

/**
 * Corrects a signed section. The original signature row keeps the previous
 * snapshot; this adds an "amend" row with the reason and the new version.
 * signed_at and workflow_timestamp of the section never change.
 */
class AmendSectionAction
{
    public function __construct(
        private readonly ResponsibilityResolver $responsibilities,
        private readonly ActivityLogService $activityLog,
        private readonly SectionDataPipeline $pipeline,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(FormInstance $instance, SectionDefinition $definition, array $data, string $reason, string $idempotencyKey, User $user): Signature
    {
        SaveSectionDraftAction::guardWritable($instance);

        $key = "{$instance->id}:{$definition->key}:{$idempotencyKey}";

        if ($existing = Signature::query()->where('idempotency_key', $key)->first()) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($instance, $definition, $data, $reason, $key, $user) {
                $section = FormSection::query()
                    ->where('form_instance_id', $instance->id)
                    ->where('section_key', $definition->key)
                    ->lockForUpdate()
                    ->first();

                if ($section === null || ! $section->isSigned()) {
                    throw ValidationException::withMessages(['section' => 'لا يمكن تصحيح قسم لم يوقّع بعد.']);
                }

                $previous = $this->pipeline->hydrate($instance, $definition, $section->data ?? []);
                $merged = $this->pipeline->derive($instance, $definition, array_replace($previous, $data));
                $stored = $this->pipeline->writeThrough($instance, $definition, $merged);

                $section->update([
                    'status' => SectionStatus::Amended,
                    'data' => $stored,
                    'data_version' => $section->data_version + 1,
                ]);

                $signature = $section->signatures()->create([
                    'action' => SignatureAction::Amend,
                    'user_id' => $user->id,
                    'user_name' => $user->name,
                    'role_names' => $user->getRoleNames()->implode(','),
                    'responsibility' => $this->responsibilities->signingResponsibility($user, $definition)?->value,
                    'signed_at' => now(),
                    'data_version' => $section->data_version,
                    'data_snapshot' => $merged,
                    'reason' => $reason,
                    'idempotency_key' => $key,
                ]);

                $this->activityLog->log(
                    action: 'section_amended',
                    module: 'medical_record',
                    recordId: $section->id,
                    description: "تصحيح {$instance->form_code} — {$definition->title}: {$reason}",
                    oldValues: $previous,
                    newValues: $merged,
                );

                return $signature;
            });
        } catch (UniqueConstraintViolationException) {
            return Signature::query()->where('idempotency_key', $key)->firstOrFail();
        }
    }
}
