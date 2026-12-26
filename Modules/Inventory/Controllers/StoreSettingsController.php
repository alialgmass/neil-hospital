<?php

namespace Modules\Inventory\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Admin\Models\Setting;
use Modules\Inventory\Http\Requests\Store\StoreCategoryRequest;
use Modules\Inventory\Models\InventoryCategory;
use Modules\Inventory\Models\LensType;

/**
 * Store settings: categories, lens types and the lens power range.
 */
class StoreSettingsController extends Controller
{
    public function storeCategory(StoreCategoryRequest $request): RedirectResponse
    {
        InventoryCategory::create([
            ...$request->validated(),
            'icon' => $request->validated('icon') ?: '📦',
            'sort_order' => (int) InventoryCategory::max('sort_order') + 1,
        ]);

        return back()->with('success', 'تمت إضافة التصنيف.');
    }

    public function updateCategory(StoreCategoryRequest $request, InventoryCategory $category): RedirectResponse
    {
        $category->update($request->validated());

        return back()->with('success', 'تم تعديل التصنيف.');
    }

    public function destroyCategory(InventoryCategory $category): RedirectResponse
    {
        if ($category->products()->exists()) {
            throw ValidationException::withMessages(['category' => 'التصنيف ده عليه أصناف في الدليل.']);
        }

        $category->delete();

        return back()->with('success', 'تم حذف التصنيف.');
    }

    public function storeLensType(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', Rule::unique('lens_types', 'name')],
            'code' => ['nullable', 'string', 'max:12'],
        ]);

        LensType::create([...$data, 'code' => isset($data['code']) ? mb_strtoupper($data['code']) : null]);

        return back()->with('success', 'تمت إضافة نوع العدسة.');
    }

    public function destroyLensType(LensType $lensType): RedirectResponse
    {
        if ($lensType->products()->exists()) {
            throw ValidationException::withMessages(['lens_type' => 'النوع ده عليه موديلات في الدليل.']);
        }

        $lensType->delete();

        return back()->with('success', 'تم حذف نوع العدسة.');
    }

    public function updatePowerRange(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'min' => ['required', 'numeric', 'between:-40,60'],
            'max' => ['required', 'numeric', 'between:-40,60', 'gt:min'],
            'step' => ['required', Rule::in(['0.25', '0.5', '1', 0.25, 0.5, 1])],
        ]);

        Setting::setValue('store_power_min', $data['min'], 'inventory');
        Setting::setValue('store_power_max', $data['max'], 'inventory');
        Setting::setValue('store_power_step', $data['step'], 'inventory');

        return back()->with('success', 'تم حفظ نطاق الباورات.');
    }
}
