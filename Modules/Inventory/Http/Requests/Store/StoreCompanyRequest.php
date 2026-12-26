<?php

namespace Modules\Inventory\Http\Requests\Store;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCompanyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['code' => mb_strtoupper(trim((string) $this->input('code')))]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:12', 'alpha_num', Rule::unique('inventory_companies', 'code')->ignore($this->route('company')?->id)],
            'name' => ['required', 'string', 'max:150'],
        ];
    }
}
