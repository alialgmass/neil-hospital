<?php

namespace Modules\Inventory\Http\Requests\Store;

use App\Enums\Department;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Inventory\Enums\StockAdjustmentKind;

class StoreAdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'kind' => ['required', Rule::enum(StockAdjustmentKind::class)],
            'qty' => ['required', 'numeric', 'min:0.01'],
            'department' => ['nullable', Rule::enum(Department::class)],
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }
}
