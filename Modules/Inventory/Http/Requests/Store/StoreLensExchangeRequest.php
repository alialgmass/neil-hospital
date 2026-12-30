<?php

namespace Modules\Inventory\Http\Requests\Store;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Inventory\Enums\SupplierType;

class StoreLensExchangeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'supplier_id' => ['required', 'string', Rule::exists('suppliers', 'id')->where('type', SupplierType::LensExchangeParty->value)],
            'exchange_date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:255'],
            'out' => ['array'],
            'out.*.item_id' => ['required', 'string', 'distinct', Rule::exists('inventory', 'id')],
            'out.*.qty' => ['required', 'numeric', 'min:1'],
            'in' => ['array'],
            'in.*.product_id' => ['required', 'string', Rule::exists('inventory_products', 'id')],
            'in.*.power' => ['nullable', 'numeric', 'between:-40,60'],
            'in.*.cylinder' => ['nullable', 'numeric', 'between:-20,20'],
            'in.*.lot_no' => ['nullable', 'string', 'max:60'],
            'in.*.expiry_date' => ['nullable', 'date'],
            'in.*.qty' => ['required', 'numeric', 'min:1'],
            'in.*.unit_cost' => ['required', 'numeric', 'min:0'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['supplier_id.exists' => 'اختار جهة تبادل عدسات.'];
    }
}
