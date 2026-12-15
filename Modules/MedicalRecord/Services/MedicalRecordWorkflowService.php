<?php

namespace Modules\MedicalRecord\Services;

use Carbon\CarbonImmutable;
use Modules\MedicalRecord\Catalog\FormCatalog;
use Modules\MedicalRecord\Catalog\SectionDefinition;
use Modules\MedicalRecord\Enums\FormInstanceStatus;
use Modules\MedicalRecord\Enums\SectionStatus;
use Modules\MedicalRecord\Models\Episode;
use Modules\MedicalRecord\Models\FormSection;

/**
 * The 15-minute workflow chain (spec 008, approved "chained" rule):
 * workflow_timestamp = predecessor's workflow_timestamp + offset, the first step
 * anchored to the episode's admission time.
 *
 * The result is a calculated sequence time only. It never delays saving or
 * signing and is never presented as when care happened.
 */
class MedicalRecordWorkflowService
{
    /**
     * @return array{workflow_timestamp: CarbonImmutable|null, available_at: CarbonImmutable|null, out_of_sequence: bool}
     */
    public function schedule(Episode $episode, SectionDefinition $section): array
    {
        if (! $section->isInWorkflow()) {
            return ['workflow_timestamp' => null, 'available_at' => null, 'out_of_sequence' => false];
        }

        $offset = $section->offsetMinutes;
        $ref = $section->predecessor;
        $immediateSigned = true;
        $first = true;

        while (true) {
            if ($ref === FormCatalog::ADMISSION || $ref === null) {
                $base = CarbonImmutable::instance($episode->admitted_at);
                break;
            }

            $signed = $this->signedTimestamp($episode, $ref);

            if ($signed !== null) {
                $base = $signed;
                break;
            }

            if ($first) {
                $immediateSigned = false;
            }

            [, $predecessor] = FormCatalog::resolveRef($ref) ?? [null, null];

            if ($predecessor === null) {
                $base = CarbonImmutable::instance($episode->admitted_at);
                break;
            }

            $offset += $predecessor->offsetMinutes;
            $ref = $predecessor->predecessor;
            $first = false;
        }

        $workflow = $base->addMinutes($offset);

        return [
            'workflow_timestamp' => $workflow,
            'available_at' => $immediateSigned ? $workflow : null,
            'out_of_sequence' => ! $immediateSigned,
        ];
    }

    /** Earliest signed workflow time of a section ref in this episode. */
    private function signedTimestamp(Episode $episode, string $ref): ?CarbonImmutable
    {
        [$form, $section] = FormCatalog::resolveRef($ref) ?? [null, null];

        if ($form === null) {
            return null;
        }

        $value = FormSection::query()
            ->where('section_key', $section->key)
            ->where('status', '!=', SectionStatus::Draft)
            ->whereNotNull('workflow_timestamp')
            ->whereHas('formInstance', fn ($q) => $q->where('episode_id', $episode->id)->where('form_code', $form->code)->where('status', '!=', FormInstanceStatus::Cancelled))
            ->min('workflow_timestamp');

        return $value ? CarbonImmutable::parse($value) : null;
    }
}
