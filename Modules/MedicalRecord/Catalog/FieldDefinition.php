<?php

namespace Modules\MedicalRecord\Catalog;

/**
 * One input on a form section. Drives both server validation and the generic
 * section renderer on the frontend.
 *
 * Types: text, textarea, number, date, time, boolean, choice (one of options),
 * multi (any of options), checklist (each option done / not done / n/a),
 * table (rows of sub-fields), reference (read-only value from another record).
 */
final readonly class FieldDefinition
{
    /**
     * @param  array<string, string>  $options  value => label
     * @param  list<FieldDefinition>  $columns  sub-fields for type "table"
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $type = 'text',
        public array $options = [],
        public array $columns = [],
        public bool $required = false,
        public ?int $min = null,
        public ?int $max = null,
    ) {}

    public static function text(string $key, string $label, bool $required = false): self
    {
        return new self($key, $label, 'text', required: $required);
    }

    public static function textarea(string $key, string $label, bool $required = false): self
    {
        return new self($key, $label, 'textarea', required: $required);
    }

    public static function number(string $key, string $label, ?int $min = null, ?int $max = null): self
    {
        return new self($key, $label, 'number', min: $min, max: $max);
    }

    public static function time(string $key, string $label): self
    {
        return new self($key, $label, 'time');
    }

    public static function date(string $key, string $label): self
    {
        return new self($key, $label, 'date');
    }

    public static function boolean(string $key, string $label): self
    {
        return new self($key, $label, 'boolean');
    }

    /** @param array<string, string> $options */
    public static function choice(string $key, string $label, array $options, bool $required = false): self
    {
        return new self($key, $label, 'choice', $options, required: $required);
    }

    /** @param array<string, string> $options */
    public static function multi(string $key, string $label, array $options): self
    {
        return new self($key, $label, 'multi', $options);
    }

    /** @param array<string, string> $items */
    public static function checklist(string $key, string $label, array $items): self
    {
        return new self($key, $label, 'checklist', $items);
    }

    /** @param list<FieldDefinition> $columns */
    public static function table(string $key, string $label, array $columns): self
    {
        return new self($key, $label, 'table', columns: $columns);
    }

    public static function reference(string $key, string $label): self
    {
        return new self($key, $label, 'reference');
    }

    /**
     * Validation rules; drafts relax "required" so partial work can be saved.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(string $prefix, bool $draft = false): array
    {
        $path = $prefix.$this->key;
        $presence = $this->required && ! $draft ? 'required' : 'nullable';

        return match ($this->type) {
            'reference' => [],
            'text' => [$path => [$presence, 'string', 'max:500']],
            'textarea' => [$path => [$presence, 'string', 'max:5000']],
            'number' => [$path => array_values(array_filter([$presence, 'numeric', $this->min !== null ? "min:{$this->min}" : null, $this->max !== null ? "max:{$this->max}" : null]))],
            'date' => [$path => [$presence, 'date']],
            'time' => [$path => [$presence, 'date_format:H:i']],
            'boolean' => [$path => [$presence, 'boolean']],
            'choice' => [$path => [$presence, 'string', 'in:'.implode(',', array_keys($this->options))]],
            'multi' => [$path => [$presence, 'array'], "{$path}.*" => ['string', 'in:'.implode(',', array_keys($this->options))]],
            'checklist' => [$path => [$presence, 'array'], "{$path}.*" => ['nullable', 'in:done,not_done,na']],
            'table' => array_merge(
                [$path => [$presence, 'array', 'max:100']],
                ...array_map(fn (FieldDefinition $column) => $column->rules("{$path}.*.", $draft), $this->columns),
            ),
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'type' => $this->type,
            'options' => $this->options,
            'columns' => array_map(fn (FieldDefinition $c) => $c->toArray(), $this->columns),
            'required' => $this->required,
        ];
    }
}
