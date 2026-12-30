<?php

namespace Modules\Inventory\Http\Requests\Store;

use App\Enums\Department;
use App\Enums\EyeSide;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\Inventory\Models\InventoryItem;

class StoreIssueRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'item_id' => ['required', 'string', Rule::exists('inventory', 'id')->where('is_active', true)],
            'qty' => ['required', 'numeric', 'min:0.01'],
            'department' => ['nullable', Rule::enum(Department::class)],
            'patient_name' => ['nullable', 'string', 'max:150'],
            'file_no' => ['nullable', 'string', 'max:40'],
            'eye' => ['nullable', Rule::enum(EyeSide::class)],
            'doctor_id' => ['nullable', 'string', Rule::exists('doctors', 'id')],
            'insurance_company_id' => ['nullable', 'string', Rule::exists('insurance_companies', 'id')],
            'reason' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * Lenses are always issued for a named patient.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                $item = InventoryItem::with('product.category')->find($this->input('item_id'));

                if ($item?->product?->hasPowers() && blank($this->input('patient_name'))) {
                    $validator->errors()->add('patient_name', 'اكتب اسم المريض — إجباري لصرف العدسات.');
                }
            },
        ];
    }
}
