<?php

namespace Modules\Inventory\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\Enums\ItemCategory;
use Modules\Inventory\Enums\ItemUnit;
use Modules\Inventory\Models\InventoryCategory;
use Modules\Inventory\Models\InventoryCompany;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\InventoryProduct;
use Modules\Inventory\Models\StockPermit;
use Modules\Inventory\Support\LensNameParser;

/**
 * Makes the store match a physical stock-take sheet exactly: every sheet row
 * becomes an active stock line (product + expiry) at its counted quantity, and
 * every other non-lens stock line is zeroed and deactivated (lenses are left
 * untouched). The
 * quantity changes go through one stock-take adjustment (ADJ permit), so the
 * movements and journal entries follow the normal surplus/shortage rules.
 *
 * Idempotent: once the store matches the sheet, a re-run changes nothing.
 */
class ApplyStockTakeSheetAction
{
    /** @var array<string, InventoryProduct> */
    private array $productsByName = [];

    public function __construct(
        private readonly ResolveStockLineAction $resolveStockLine,
        private readonly StockTakeAdjustmentAction $stockTakeAdjustment,
    ) {}

    /**
     * @param  array<int, array{section: string, name: string, qty: float|int, unit?: ?string, expiry_date?: ?string, notes?: ?string}>  $rows
     */
    public function execute(array $rows, string $note = 'جرد المخزن'): ?StockPermit
    {
        return DB::transaction(function () use ($rows, $note): ?StockPermit {
            $this->loadProducts();
            $company = InventoryCompany::firstOrCreate(['code' => InventoryCompany::GENERIC_CODE], ['name' => 'بدون شركة']);

            /** @var array<string, float> $physical */
            $physical = [];

            foreach ($rows as $row) {
                $category = $this->category($row['section']);
                $product = $this->product($row, $category, $company);

                $line = $this->resolveStockLine->execute($product, ['expiry_date' => $row['expiry_date'] ?? null]);

                if (! empty($row['notes']) && $line->notes !== $row['notes']) {
                    $line->update(['notes' => $row['notes']]);
                }

                $physical[$line->id] = ($physical[$line->id] ?? 0) + (float) $row['qty'];
            }

            $counts = [];

            foreach ($this->nonLensItems()->get(['id', 'quantity']) as $item) {
                $target = $physical[$item->id] ?? 0.0;

                if (round((float) $item->quantity - $target, 2) !== 0.0) {
                    $counts[] = ['item_id' => $item->id, 'physical_qty' => $target];
                }
            }

            $permit = $counts === [] ? null : $this->stockTakeAdjustment->execute($counts, $note);

            $this->nonLensItems()
                ->whereNotIn('id', array_keys($physical))
                ->where('is_active', true)
                ->update(['is_active' => false]);

            InventoryProduct::query()
                ->where('is_active', true)
                ->whereDoesntHave('category', fn ($query) => $query->where('has_powers', true))
                ->whereDoesntHave('stockLines', fn ($query) => $query->where('is_active', true))
                ->update(['is_active' => false]);

            return $permit;
        });
    }

    /**
     * Stock lines the sheet governs: lenses (power-tracked categories) are
     * counted separately and never zeroed by this sheet.
     */
    private function nonLensItems(): Builder
    {
        return InventoryItem::query()
            ->whereDoesntHave('product.category', fn ($query) => $query->where('has_powers', true));
    }

    private function loadProducts(): void
    {
        $this->productsByName = [];

        foreach (InventoryProduct::query()->whereNull('lens_type_id')->orderBy('created_at')->get() as $product) {
            $this->productsByName[$this->normalize($product->name)] ??= $product;
        }
    }

    private function category(string $section): InventoryCategory
    {
        return InventoryCategory::firstOrCreate(['name' => $section], [
            'icon' => '📦',
            'has_powers' => false,
            'item_category' => ItemCategory::Medical,
            'sort_order' => (int) InventoryCategory::max('sort_order') + 1,
            'is_active' => true,
        ]);
    }

    /**
     * Reuses the catalog product with the same (normalized) name, then a
     * legacy stock line not yet linked to the catalog, and only then creates
     * a new product.
     *
     * @param  array{section: string, name: string, qty: float|int, unit?: ?string, expiry_date?: ?string, notes?: ?string}  $row
     */
    private function product(array $row, InventoryCategory $category, InventoryCompany $company): InventoryProduct
    {
        $key = $this->normalize($row['name']);
        $unit = isset($row['unit']) ? ItemUnit::from($row['unit']) : null;

        $product = $this->productsByName[$key] ?? null;

        if ($product) {
            $product->update(array_filter([
                'category_id' => $category->id,
                'is_active' => true,
                'unit' => $unit,
            ], fn ($value) => $value !== null));

            return $product->setRelation('category', $category);
        }

        $legacy = InventoryItem::query()
            ->whereNull('product_id')
            ->get()
            ->first(fn (InventoryItem $item) => $this->normalize($item->name) === $key);

        $product = InventoryProduct::create([
            'category_id' => $category->id,
            'company_id' => $company->id,
            'code' => $this->uniqueCode($legacy?->code),
            'name' => trim($row['name']),
            'unit' => $unit ?? $legacy?->unit ?? ItemUnit::Piece,
            'min_quantity' => $legacy?->min_quantity ?? 0,
            'default_cost' => $legacy?->unit_cost,
            'default_price' => $legacy?->sell_price,
            'is_active' => true,
        ]);

        $legacy?->update(['product_id' => $product->id]);

        return $this->productsByName[$key] = $product->setRelation('category', $category);
    }

    private function uniqueCode(?string $preferred): string
    {
        if ($preferred && mb_strlen($preferred) <= 40 && ! InventoryProduct::where('code', $preferred)->exists()) {
            return $preferred;
        }

        $next = InventoryProduct::where('code', 'like', 'GEN-%')->count() + 1;

        do {
            $code = 'GEN-'.str_pad((string) $next++, 4, '0', STR_PAD_LEFT);
        } while (InventoryProduct::where('code', $code)->exists());

        return $code;
    }

    private function normalize(string $name): string
    {
        return mb_strtolower(LensNameParser::normalize($name), 'UTF-8');
    }
}
