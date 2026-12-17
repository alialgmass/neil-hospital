<?php

namespace Modules\Inventory\Http\Requests\Store;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOpeningStockRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'product_id' => ['required', 'string', Rule::exists('inventory_products', 'id')],
            'lot_no' => ['nullable', 'string', 'max:60'],
            'expiry_date' => ['nullable', 'date'],
            'unit_cost' => ['nullable', 'numeric', 'min:0'],
            'sell_price' => ['nullable', 'numeric', 'min:0'],
            'supplier_id' => ['nullable', 'string', Rule::exists('suppliers', 'id')],
            'location' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string', 'max:255'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.power' => ['nullable', 'numeric', 'between:-40,60'],
            'lines.*.cylinder' => ['nullable', 'numeric', 'between:-20,20'],
            'lines.*.axis' => ['nullable', 'integer', 'between:0,180'],
            'lines.*.qty' => ['required', 'numeric', 'min:0.01'],
        ];
    }
}
