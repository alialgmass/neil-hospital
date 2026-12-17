<?php

namespace Modules\Inventory\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Inventory\Enums\SupplierType;
use Modules\Inventory\Http\Requests\Store\StoreCompanyRequest;
use Modules\Inventory\Http\Requests\Store\StoreProductRequest;
use Modules\Inventory\Models\InventoryCompany;
use Modules\Inventory\Models\InventoryProduct;
use Modules\Inventory\Models\Supplier;

/**
 * The store catalog (دليل الأصناف والشركات): manufacturers, products and their prices.
 */
class StoreCatalogController extends Controller
{
    public function storeCompany(StoreCompanyRequest $request): RedirectResponse
    {
        $company = InventoryCompany::create($request->validated());

        return back()->with('success', "اتضافت الشركة {$company->name}")->with('created_id', $company->id);
    }

    public function updateCompany(StoreCompanyRequest $request, InventoryCompany $company): RedirectResponse
    {
        $company->update($request->validated());

        return back()->with('success', 'تم تعديل الشركة.');
    }

    public function destroyCompany(InventoryCompany $company): RedirectResponse
    {
        if ($company->code === InventoryCompany::GENERIC_CODE || $company->products()->exists()) {
            throw ValidationException::withMessages(['company' => 'الشركة دي عليها أصناف في الدليل.']);
        }

        $company->delete();

        return back()->with('success', 'تم حذف الشركة.');
    }

    public function storeProduct(StoreProductRequest $request): RedirectResponse
    {
        $product = DB::transaction(function () use ($request) {
            $data = $request->validated();
            $product = InventoryProduct::create([
                ...collect($data)->except('supplier_ids')->all(),
                'code' => $data['code'] ?? $this->suggestCode($data['company_id'] ?? null),
            ]);
            $product->suppliers()->sync($data['supplier_ids'] ?? []);

            return $product;
        });

        return back()->with('success', "اتضاف الصنف {$product->name} للدليل")->with('created_id', $product->id);
    }

    public function updateProduct(StoreProductRequest $request, InventoryProduct $product): RedirectResponse
    {
        DB::transaction(function () use ($request, $product) {
            $data = $request->validated();
            $product->update([
                ...collect($data)->except('supplier_ids')->all(),
                'code' => $data['code'] ?? $product->code,
            ]);

            if (array_key_exists('supplier_ids', $data)) {
                $product->suppliers()->sync($data['supplier_ids']);
            }

            // Stock lines inherit the reorder level from their product.
            $product->stockLines()->update(['min_quantity' => $product->min_quantity ?? 0]);
        });

        return back()->with('success', 'تم تعديل الصنف.');
    }

    public function toggleProduct(InventoryProduct $product): RedirectResponse
    {
        $product->update(['is_active' => ! $product->is_active]);

        return back()->with('success', $product->is_active ? 'تم تفعيل الصنف.' : 'تم إيقاف الصنف.');
    }

    /** Inline price edit from the catalog table. */
    public function updatePrices(Request $request, InventoryProduct $product): RedirectResponse
    {
        $data = $request->validate([
            'default_cost' => ['nullable', 'numeric', 'min:0'],
            'default_price' => ['nullable', 'numeric', 'min:0'],
        ]);

        $product->update($data);

        return back();
    }

    /** Fill missing purchase prices as "selling price minus a discount %". */
    public function estimateCosts(Request $request): RedirectResponse
    {
        $data = $request->validate(['discount_percent' => ['required', 'numeric', 'min:0', 'max:90']]);
        $factor = 1 - ((float) $data['discount_percent'] / 100);

        $count = 0;
        InventoryProduct::whereNull('default_cost')->whereNotNull('default_price')->each(function (InventoryProduct $p) use ($factor, &$count) {
            $p->update(['default_cost' => round((float) $p->default_price * $factor, 2)]);
            $count++;
        });

        return back()->with('success', "اتحسب سعر الشراء لـ {$count} صنف.");
    }

    public function storeExchangeParty(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:150', Rule::unique('suppliers', 'name')]]);

        $party = Supplier::create([
            'name' => $data['name'],
            'type' => SupplierType::LensExchangeParty->value,
            'balance' => 0,
            'is_active' => true,
        ]);

        return back()->with('success', "اتضافت الجهة {$party->name}")->with('created_id', $party->id);
    }

    private function suggestCode(?string $companyId): string
    {
        $prefix = InventoryCompany::find($companyId)?->code ?? InventoryCompany::GENERIC_CODE;

        $last = InventoryProduct::where('code', 'like', "{$prefix}-%")->pluck('code')
            ->map(fn (string $code) => (int) substr($code, strlen($prefix) + 1))
            ->max() ?? 0;

        return $prefix.'-'.str_pad((string) ($last + 1), 4, '0', STR_PAD_LEFT);
    }
}
