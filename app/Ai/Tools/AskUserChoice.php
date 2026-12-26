<?php

namespace App\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

class AskUserChoice implements Approvable, Tool
{
    use InteractsWithApprovals;

    public function __construct()
    {
        $this->requireApproval('مطلوب اختيار من القائمة.');
    }

    public function description(): Stringable|string
    {
        return 'Ask the user to choose from a list of options. The UI shows the options as a popup list and returns the selected value. Use ListOptions first when the options are real records (services, doctors, insurers).';
    }

    public function handle(Request $request): Stringable|string
    {
        $data = $request->validate([
            'question' => ['required', 'string', 'max:500'],
            'options' => ['required', 'array', 'min:2', 'max:12'],
            'options.*.value' => ['required', 'string', 'max:100', 'distinct'],
            'options.*.label' => ['required', 'string', 'max:150'],
            'options.*.description' => ['nullable', 'string', 'max:300'],
            'multiple' => ['boolean'],
        ]);

        $values = array_map(static fn (array $option): string => (string) $option['value'], $data['options']);

        $selection = $request->validate([
            'selected_option' => ['nullable', 'string', Rule::in($values)],
            'selected_options' => ['nullable', 'array'],
            'selected_options.*' => ['string', Rule::in($values)],
        ]);

        $options = collect($data['options'])->keyBy(static fn (array $option): string => (string) $option['value']);

        if ((bool) ($data['multiple'] ?? false)) {
            $selectedValues = array_values(array_unique($selection['selected_options'] ?? []));

            if ($selectedValues === []) {
                throw ValidationException::withMessages([
                    'selected_options' => 'يرجى اختيار خيار واحد على الأقل.',
                ]);
            }

            $selected = array_map(static fn (string $value): array => [
                'value' => $value,
                'label' => (string) $options->get($value)['label'],
            ], $selectedValues);

            return json_encode([
                'question' => $data['question'],
                'multiple' => true,
                'selected' => $selected,
                'labels' => array_column($selected, 'label'),
            ], JSON_UNESCAPED_UNICODE);
        }

        $value = (string) ($selection['selected_option'] ?? '');

        if ($value === '') {
            throw ValidationException::withMessages([
                'selected_option' => 'يرجى اختيار أحد الخيارات.',
            ]);
        }

        $label = (string) $options->get($value)['label'];

        return json_encode([
            'question' => $data['question'],
            'multiple' => false,
            'selected' => [['value' => $value, 'label' => $label]],
            'labels' => [$label],
        ], JSON_UNESCAPED_UNICODE);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'question' => $schema->string()->required()->description('The question to show above the options.'),
            'options' => $schema->array()
                ->items($schema->object([
                    'value' => $schema->string()->required(),
                    'label' => $schema->string()->required(),
                    'description' => $schema->string()->nullable(),
                ]))
                ->min(2)
                ->max(12)
                ->required()
                ->description('Between 2 and 12 options for the user to choose from.'),
            'multiple' => $schema->boolean()->nullable()->description('Allow selecting more than one option.'),
            'selected_option' => $schema->string()->nullable()->description('Set by the UI; do not provide.'),
            'selected_options' => $schema->array()->items($schema->string())->nullable()->description('Set by the UI; do not provide.'),
        ];
    }
}
