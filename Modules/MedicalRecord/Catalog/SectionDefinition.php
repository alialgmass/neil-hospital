<?php

namespace Modules\MedicalRecord\Catalog;

use Modules\MedicalRecord\Enums\MedicalResponsibility;

/**
 * One independently signed part of a form.
 */
final readonly class SectionDefinition
{
    /**
     * @param  list<MedicalResponsibility>  $responsibilities  who may write/sign it
     * @param  string|null  $predecessor  workflow predecessor ("{form code}.{section key}" or FormCatalog::ADMISSION); null = not part of the timed workflow
     * @param  list<FieldDefinition>  $fields
     * @param  bool  $appendOnly  rows are added one by one through a dedicated action (e.g. drug administrations), never through save/sign
     */
    public function __construct(
        public string $key,
        public string $title,
        public array $responsibilities,
        public string $permission,
        public ?string $predecessor = null,
        public int $offsetMinutes = 15,
        public bool $required = true,
        public array $fields = [],
        public bool $appendOnly = false,
    ) {}

    public function ref(string $formCode): string
    {
        return "{$formCode}.{$this->key}";
    }

    public function isInWorkflow(): bool
    {
        return $this->predecessor !== null;
    }

    public function allows(MedicalResponsibility $responsibility): bool
    {
        return in_array($responsibility, $this->responsibilities, true);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(bool $draft = false): array
    {
        $rules = ['data' => [$draft ? 'nullable' : 'present', 'array']];
        foreach ($this->fields as $field) {
            $rules = [...$rules, ...$field->rules('data.', $draft)];
        }

        return $rules;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'title' => $this->title,
            'responsibilities' => array_map(fn (MedicalResponsibility $r) => ['value' => $r->value, 'label' => $r->label()], $this->responsibilities),
            'in_workflow' => $this->isInWorkflow(),
            'required' => $this->required,
            'append_only' => $this->appendOnly,
            'fields' => array_map(fn (FieldDefinition $f) => $f->toArray(), $this->fields),
        ];
    }
}
