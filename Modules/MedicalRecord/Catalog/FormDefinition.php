<?php

namespace Modules\MedicalRecord\Catalog;

use Modules\MedicalRecord\Enums\FormKind;

/**
 * One official form of the hospital medical file, as printed in its footer.
 */
final readonly class FormDefinition
{
    /**
     * @param  list<SectionDefinition>  $sections
     */
    public function __construct(
        public string $code,
        public string $nameAr,
        public string $nameEn,
        public string $responsibleDepartment,
        public array $sections = [],
        public bool $repeatable = false,
        public FormKind $kind = FormKind::Form,
        public string $revision = '2026-03-01',
        public bool $requiredForClose = true,
    ) {}

    public function section(string $key): ?SectionDefinition
    {
        foreach ($this->sections as $section) {
            if ($section->key === $key) {
                return $section;
            }
        }

        return null;
    }

    /** Forms the patient signs on paper (a field records that the paper copy is signed) take a scan. */
    public function acceptsPaperScan(): bool
    {
        foreach ($this->sections as $section) {
            foreach ($section->fields as $field) {
                if ($field->key === 'paper_signed') {
                    return true;
                }
            }
        }

        return false;
    }

    public function isFillable(): bool
    {
        return $this->kind === FormKind::Form;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'name_ar' => $this->nameAr,
            'name_en' => $this->nameEn,
            'department' => $this->responsibleDepartment,
            'repeatable' => $this->repeatable,
            'kind' => $this->kind->value,
            'revision' => $this->revision,
            'accepts_paper_scan' => $this->acceptsPaperScan(),
        ];
    }
}
