<?php

namespace Modules\Inventory\Http\Requests\Store;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Inventory\Enums\PurchasePayMethod;

class StorePurchaseRequest extends FormRequest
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
            'supplier_invoice_no' => ['nullable', 'string', 'max:60'],
            'invoice_date' => ['required', 'date'],
            'pay_method' => ['required', Rule::enum(PurchasePayMethod::class)],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.product_id' => ['required', 'string', Rule::exists('inventory_products', 'id')],
            'lines.*.power' => ['nullable', 'numeric', 'between:-40,60'],
            'lines.*.cylinder' => ['nullable', 'numeric', 'between:-20,20'],
            'lines.*.axis' => ['nullable', 'integer', 'between:0,180'],
            'lines.*.lot_no' => ['nullable', 'string', 'max:60'],
            'lines.*.expiry_date' => ['nullable', 'date'],
            'lines.*.qty' => ['required', 'numeric', 'min:0.01'],
            'lines.*.unit_cost' => ['required', 'numeric', 'min:0'],
            'lines.*.sell_price' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'supplier_id.required' => 'اختار المورد.',
            'lines.required' => 'الفاتورة فاضية.',
            'lines.*.unit_cost.required' => 'سعر الشراء مطلوب لكل صنف.',
        ];
    }
}
