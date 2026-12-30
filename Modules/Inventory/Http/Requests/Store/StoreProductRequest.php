<?php

namespace Modules\Inventory\Http\Requests\Store;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Inventory\Enums\ItemUnit;

class StoreProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'category_id' => ['required', 'string', Rule::exists('inventory_categories', 'id')],
            'company_id' => ['nullable', 'string', Rule::exists('inventory_companies', 'id')],
            'lens_type_id' => ['nullable', 'string', Rule::exists('lens_types', 'id')],
            'code' => ['nullable', 'string', 'max:30', Rule::unique('inventory_products', 'code')->ignore($this->route('product')?->id)],
            'name' => ['required', 'string', 'max:200'],
            'generic_name' => ['nullable', 'string', 'max:200'],
            'unit' => ['nullable', Rule::enum(ItemUnit::class)],
            'min_quantity' => ['nullable', 'numeric', 'min:0'],
            'a_constant' => ['nullable', 'numeric', 'between:100,130'],
            'is_toric' => ['boolean'],
            'default_cost' => ['nullable', 'numeric', 'min:0'],
            'default_price' => ['nullable', 'numeric', 'min:0'],
            'supplier_ids' => ['array'],
            'supplier_ids.*' => ['string', Rule::exists('suppliers', 'id')],
        ];
    }
}
