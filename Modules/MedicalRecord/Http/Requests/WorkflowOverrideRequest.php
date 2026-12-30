<?php

namespace Modules\MedicalRecord\Http\Requests;

use Modules\MedicalRecord\Services\ResponsibilityResolver;

/**
 * Emergency workflow override: medical_record.workflow.override + a reason.
 */
class WorkflowOverrideRequest extends SectionRequest
{
    public function authorize(ResponsibilityResolver $responsibilities): bool
    {
        $this->sectionDefinition();

        return $this->user()->can('medical_record.workflow.override');
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:1000'],
            'idempotency_key' => ['required', 'string', 'max:40'],
        ];
    }
}
