<?php

namespace Modules\Inventory\Http\Requests\Store;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Inventory\Enums\ReturnSettlement;
use Modules\Inventory\Enums\SupplierReturnReason;

class StoreSupplierReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'supplier_id' => ['required', 'string', Rule::exists('suppliers', 'id')],
            'return_date' => ['required', 'date'],
            'reason' => ['required', Rule::enum(SupplierReturnReason::class)],
            'settlement' => ['required', Rule::enum(ReturnSettlement::class)],
            'notes' => ['nullable', 'string', 'max:255'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.item_id' => ['required', 'string', 'distinct', Rule::exists('inventory', 'id')],
            'lines.*.qty' => ['required', 'numeric', 'min:0.01'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['lines.required' => 'اختار الأصناف والكمية المرتجعة.'];
    }
}
