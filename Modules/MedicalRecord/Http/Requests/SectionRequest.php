<?php

namespace Modules\MedicalRecord\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\MedicalRecord\Catalog\SectionDefinition;
use Modules\MedicalRecord\Models\FormInstance;
use Modules\MedicalRecord\Services\ResponsibilityResolver;

/**
 * Save / sign a section. Only catalog-defined fields are accepted (validated()
 * drops anything else, including client-sent timestamps), and only users whose
 * permission and responsibility cover the section are authorized.
 */
class SectionRequest extends FormRequest
{
    private ?SectionDefinition $definition = null;

    public function sectionDefinition(): SectionDefinition
    {
        if ($this->definition !== null) {
            return $this->definition;
        }

        /** @var FormInstance $instance */
        $instance = $this->route('formInstance');

        return $this->definition = $instance->definition()->section((string) $this->route('sectionKey'))
            ?? abort(404, 'قسم غير معروف في هذا النموذج.');
    }

    public function authorize(ResponsibilityResolver $responsibilities): bool
    {
        if ($this->sectionDefinition()->appendOnly) {
            return false;
        }

        return $responsibilities->canWrite($this->user(), $this->sectionDefinition(), $this->route('formInstance'));
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $signing = $this->routeIs('medical-record.sections.sign');

        return [
            ...$this->sectionDefinition()->rules(draft: ! $signing),
            ...($signing ? ['idempotency_key' => ['required', 'string', 'max:40']] : []),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function sectionData(): array
    {
        return $this->validated('data') ?? [];
    }
}
