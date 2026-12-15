<?php

namespace Modules\MedicalRecord\Actions;

use App\Models\User;
use App\Services\ActivityLogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\MedicalRecord\Catalog\FormDefinition;
use Modules\MedicalRecord\Enums\FormInstanceStatus;
use Modules\MedicalRecord\Models\Episode;
use Modules\MedicalRecord\Models\FormInstance;

/**
 * Starts a form for an episode. Unique forms return their existing instance
 * (the unique index on episode/form/sequence makes a duplicate impossible);
 * repeatable forms get the next sequence number.
 */
class CreateFormInstanceAction
{
    public function __construct(private readonly ActivityLogService $activityLog) {}

    public function execute(Episode $episode, FormDefinition $form, User $user): FormInstance
    {
        if (! $episode->acceptsChanges()) {
            throw ValidationException::withMessages(['episode' => 'الملف الطبي مغلق ولا يقبل نماذج جديدة.']);
        }

        if (! $form->repeatable) {
            $instance = FormInstance::createOrFirst(
                ['episode_id' => $episode->id, 'form_code' => $form->code, 'sequence_no' => 1],
                $this->attributes($episode, $form, $user),
            );

            if ($instance->wasRecentlyCreated) {
                $this->logStarted($instance, $form);
            }

            return $instance;
        }

        $instance = DB::transaction(function () use ($episode, $form, $user) {
            Episode::query()->whereKey($episode->id)->lockForUpdate()->first();

            $next = (int) FormInstance::query()->where('episode_id', $episode->id)->where('form_code', $form->code)->max('sequence_no') + 1;

            return FormInstance::create([
                'episode_id' => $episode->id,
                'form_code' => $form->code,
                'sequence_no' => $next,
                ...$this->attributes($episode, $form, $user),
            ]);
        });

        $this->logStarted($instance, $form);

        return $instance;
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(Episode $episode, FormDefinition $form, User $user): array
    {
        return [
            'booking_id' => $episode->booking_id,
            'form_revision' => $form->revision,
            'status' => FormInstanceStatus::InProgress,
            'created_by' => $user->id,
        ];
    }

    private function logStarted(FormInstance $instance, FormDefinition $form): void
    {
        $this->activityLog->log(
            action: 'form_started',
            module: 'medical_record',
            recordId: $instance->id,
            description: "بدء نموذج {$form->code} ({$form->nameAr}) — نسخة {$instance->sequence_no}",
        );
    }
}
