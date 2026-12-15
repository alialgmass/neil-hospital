<?php

namespace Modules\MedicalRecord\Actions;

use App\Models\User;
use App\Services\ActivityLogService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;
use Modules\MedicalRecord\Catalog\SectionDefinition;
use Modules\MedicalRecord\Enums\SignatureAction;
use Modules\MedicalRecord\Models\FormInstance;
use Modules\MedicalRecord\Models\FormSection;
use Modules\MedicalRecord\Models\Signature;

/**
 * Records an authorised emergency override of the workflow sequence for a
 * signed section: who, when (server time) and why. It changes no clinical
 * data and no timestamps — it only documents the exception.
 */
class RecordWorkflowOverrideAction
{
    public function __construct(private readonly ActivityLogService $activityLog) {}

    public function execute(FormInstance $instance, SectionDefinition $definition, string $reason, string $idempotencyKey, User $user): Signature
    {
        $key = "{$instance->id}:{$definition->key}:{$idempotencyKey}";

        if ($existing = Signature::query()->where('idempotency_key', $key)->first()) {
            return $existing;
        }

        $section = FormSection::query()
            ->where('form_instance_id', $instance->id)
            ->where('section_key', $definition->key)
            ->first();

        if ($section === null || ! $section->isSigned()) {
            throw ValidationException::withMessages(['section' => 'تجاوز التسلسل يُسجَّل على قسم موقّع فقط.']);
        }

        try {
            $signature = $section->signatures()->create([
                'action' => SignatureAction::Override,
                'user_id' => $user->id,
                'user_name' => $user->name,
                'role_names' => $user->getRoleNames()->implode(','),
                'signed_at' => now(),
                'data_version' => $section->data_version,
                'reason' => $reason,
                'out_of_sequence' => $section->out_of_sequence,
                'idempotency_key' => $key,
            ]);
        } catch (UniqueConstraintViolationException) {
            return Signature::query()->where('idempotency_key', $key)->firstOrFail();
        }

        $this->activityLog->log(
            action: 'workflow_override',
            module: 'medical_record',
            recordId: $section->id,
            description: "تجاوز تسلسل سير العمل — {$instance->form_code} / {$definition->title}: {$reason}",
        );

        return $signature;
    }
}
