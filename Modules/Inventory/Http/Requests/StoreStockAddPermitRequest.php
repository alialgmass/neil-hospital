<?php

namespace Modules\Inventory\Http\Requests;

use App\Enums\Department;
use Illuminate\Validation\Rule;
use Modules\Inventory\Enums\StockPermitSource;

class StoreStockAddPermitRequest extends StoreStockPermitRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'source' => ['required', Rule::enum(StockPermitSource::class)],
            // A return is taken off the cost of the department it came from.
            'department' => [
                'nullable',
                Rule::requiredIf($this->input('source') === StockPermitSource::DeptReturn->value),
                Rule::enum(Department::class),
            ],
            'supplier_id' => [
                'nullable',
                Rule::requiredIf($this->input('source') === StockPermitSource::Supplier->value),
                'string',
                Rule::exists('suppliers', 'id'),
            ],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'source.required' => 'حدد مصدر البضاعة.',
            'department.required' => 'حدد القسم الذي رجعت منه البضاعة.',
            'supplier_id.required' => 'اختر المورد.',
        ];
    }
}
