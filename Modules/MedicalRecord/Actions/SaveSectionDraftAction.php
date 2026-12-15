<?php

namespace Modules\MedicalRecord\Actions;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\MedicalRecord\Catalog\SectionDefinition;
use Modules\MedicalRecord\Enums\SectionStatus;
use Modules\MedicalRecord\Models\FormInstance;
use Modules\MedicalRecord\Models\FormSection;
use Modules\MedicalRecord\Services\SectionDataPipeline;

/**
 * Saves a section draft immediately. Signed sections are locked: changing them
 * goes through an amendment, which keeps the original.
 */
class SaveSectionDraftAction
{
    public function __construct(private readonly SectionDataPipeline $pipeline) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(FormInstance $instance, SectionDefinition $definition, array $data, User $user): FormSection
    {
        $this->guardWritable($instance);

        return DB::transaction(function () use ($instance, $definition, $data, $user) {
            $section = FormSection::createOrFirst(
                ['form_instance_id' => $instance->id, 'section_key' => $definition->key],
                ['status' => SectionStatus::Draft],
            );
            $section = FormSection::query()->whereKey($section->id)->lockForUpdate()->firstOrFail();

            if ($section->isSigned()) {
                throw ValidationException::withMessages(['section' => 'هذا القسم موقّع ومقفل. استخدم «تصحيح» لتعديله مع ذكر السبب.']);
            }

            $section->update([
                'data' => $this->pipeline->derive($instance, $definition, array_replace($section->data ?? [], $data)),
                'submitted_at' => now(),
                'submitted_by' => $user->id,
            ]);

            return $section;
        });
    }

    public static function guardWritable(FormInstance $instance): void
    {
        if ($instance->isCancelled()) {
            throw ValidationException::withMessages(['section' => 'هذا النموذج ملغي.']);
        }

        if (! $instance->episode->acceptsChanges()) {
            throw ValidationException::withMessages(['section' => 'الملف الطبي مغلق.']);
        }
    }
}
