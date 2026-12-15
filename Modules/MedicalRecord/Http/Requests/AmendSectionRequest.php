<?php

namespace Modules\MedicalRecord\Http\Requests;

use Modules\MedicalRecord\Models\FormInstance;
use Modules\MedicalRecord\Services\ResponsibilityResolver;

/**
 * Amend a signed section: full (signing) validation plus a mandatory reason.
 */
class AmendSectionRequest extends SectionRequest
{
    public function authorize(ResponsibilityResolver $responsibilities): bool
    {
        if ($this->sectionDefinition()->appendOnly) {
            return false;
        }

        /** @var FormInstance $instance */
        $instance = $this->route('formInstance');
        $signedBy = $instance->sections()->where('section_key', $this->sectionDefinition()->key)->value('signed_by');

        if ($signedBy === null) {
            return $responsibilities->canWrite($this->user(), $this->sectionDefinition(), $instance);
        }

        return $responsibilities->canAmend($this->user(), $this->sectionDefinition(), $signedBy, $instance);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            ...$this->sectionDefinition()->rules(),
            'reason' => ['required', 'string', 'max:1000'],
            'idempotency_key' => ['required', 'string', 'max:40'],
        ];
    }
}
