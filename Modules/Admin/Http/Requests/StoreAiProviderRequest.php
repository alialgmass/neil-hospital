<?php

namespace Modules\Admin\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Admin\Services\AiProviderService;

class StoreAiProviderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100', Rule::unique('ai_providers', 'name')],
            'driver' => ['required', 'string', Rule::in(array_keys(AiProviderService::DRIVERS))],
            'model' => ['nullable', 'string', 'max:190'],
            'api_key' => [
                'nullable',
                'string',
                'max:5000',
                Rule::requiredIf(fn (): bool => $this->input('driver') !== 'ollama'),
            ],
            'base_url' => ['nullable', 'url', 'max:255'],
            'is_active' => ['boolean'],
        ];
    }
}
