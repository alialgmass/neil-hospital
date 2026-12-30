<?php

namespace Modules\Inventory\Controllers;

use App\Http\Controllers\Controller;
use App\Services\ActivityLogService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;
use Modules\Inventory\Enums\ItemCategory;
use Modules\Inventory\Enums\ItemUnit;
use Modules\Inventory\Exports\InventoryExport;
use Modules\Inventory\Services\InventoryService;
use Modules\Inventory\Services\StoreQueryService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class InventoryController extends Controller
{
    public function __construct(
        private readonly InventoryService $inventoryService,
        private readonly ActivityLogService $activityLog,
    ) {}

    /** Excel export of the store's stock tab, with the same filters. */
    public function export(StoreQueryService $storeQuery): BinaryFileResponse
    {
        $filters = request()->only(['search', 'category_id', 'company_id', 'supplier_id', 'power', 'status']);

        return Excel::download(new InventoryExport($storeQuery->stockQuery($filters)->get()), 'inventory.xlsx');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'code' => ['nullable', 'string', 'max:40', 'unique:inventory,code'],
            'category' => ['nullable', Rule::enum(ItemCategory::class)],
            'unit' => ['nullable', Rule::enum(ItemUnit::class)],
            'quantity' => ['nullable', 'numeric', 'min:0'],
            'min_quantity' => ['nullable', 'numeric', 'min:0'],
            // Opening stock without a cost would never reach the ledger.
            'unit_cost' => ['nullable', Rule::requiredIf($request->float('quantity') > 0), 'numeric', $request->float('quantity') > 0 ? 'min:0.01' : 'min:0'],
            'sell_price' => ['nullable', 'numeric', 'min:0'],
            'supplier_id' => ['nullable', 'exists:suppliers,id'],
            'expiry_date' => ['nullable', 'date'],
            'location' => ['nullable', 'string', 'max:80'],
        ]);

        $item = $this->inventoryService->create($data);

        $this->activityLog->log('item_created', 'inventory', $item->id, "إضافة صنف: {$item->name}");

        return back()->with('success', 'تم إضافة الصنف بنجاح.');
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'code' => ['nullable', 'string', 'max:40', "unique:inventory,code,{$id}"],
            'category' => ['nullable', Rule::enum(ItemCategory::class)],
            'unit' => ['nullable', Rule::enum(ItemUnit::class)],
            'min_quantity' => ['nullable', 'numeric', 'min:0'],
            'unit_cost' => ['nullable', 'numeric', 'min:0'],
            'sell_price' => ['nullable', 'numeric', 'min:0'],
            'supplier_id' => ['nullable', 'exists:suppliers,id'],
            'expiry_date' => ['nullable', 'date'],
            'location' => ['nullable', 'string', 'max:80'],
        ]);

        $item = $this->inventoryService->update($id, $data);

        $this->activityLog->log('item_updated', 'inventory', $id, "تعديل صنف: {$item->name}");

        return back()->with('success', 'تم تعديل الصنف بنجاح.');
    }

    public function toggleActive(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        $item = $this->inventoryService->setActive($id, (bool) $data['is_active']);

        $this->activityLog->log(
            $item->is_active ? 'item_activated' : 'item_deactivated',
            'inventory',
            $id,
            ($item->is_active ? 'تفعيل صنف: ' : 'إيقاف صنف: ').$item->name,
        );

        return back()->with('success', $item->is_active ? 'تم تفعيل الصنف.' : 'تم إيقاف الصنف.');
    }
}
