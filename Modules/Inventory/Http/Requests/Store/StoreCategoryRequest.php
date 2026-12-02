<?php

namespace Modules\Inventory\Http\Requests\Store;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Inventory\Enums\ItemCategory;

class StoreCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100', Rule::unique('inventory_categories', 'name')->ignore($this->route('category')?->id)],
            'icon' => ['nullable', 'string', 'max:16'],
            'has_powers' => ['boolean'],
            'item_category' => ['required', Rule::enum(ItemCategory::class)],
        ];
    }
}
