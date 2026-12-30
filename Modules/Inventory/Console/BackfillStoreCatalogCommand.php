<?php

namespace Modules\Inventory\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\Enums\ItemCategory;
use Modules\Inventory\Models\InventoryCategory;
use Modules\Inventory\Models\InventoryCompany;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\InventoryProduct;
use Modules\Inventory\Models\LensType;
use Modules\Inventory\Support\LensNameParser;

/**
 * One-off: attach every legacy `inventory` row to a catalog product, reading
 * lens type + power out of names like «عدسة صلبة باور 12». Safe to re-run —
 * rows that already have a product are skipped.
 */
class BackfillStoreCatalogCommand extends Command
{
    protected $signature = 'inventory:backfill-catalog {--dry-run : Report what would change without writing}';

    protected $description = 'Create store catalog products for existing inventory items and parse lens powers from their names';

    /** @var array<string, InventoryProduct> */
    private array $products = [];

    public function handle(): int
    {
        $this->products = [];
        $items = InventoryItem::whereNull('product_id')->orderBy('name')->get();

        if ($items->isEmpty()) {
            $this->info('Nothing to back-fill.');

            return self::SUCCESS;
        }

        $lensCategory = InventoryCategory::where('has_powers', true)->orderBy('sort_order')->first();
        $plan = $items->map(fn (InventoryItem $item) => $this->planFor($item, $lensCategory));

        $this->table(
            ['التصنيف', 'نوع العدسة', 'أصناف الدليل', 'سطور المخزن'],
            $plan->groupBy(fn (array $p) => $p['category'].'|'.($p['lens_type'] ?? ''))
                ->map(fn ($group) => [
                    $group->first()['category'],
                    $group->first()['lens_type'] ?? '—',
                    $group->pluck('product')->map(fn (string $n) => LensNameParser::normalize($n))->unique()->count(),
                    $group->count(),
                ])
                ->values()
                ->all(),
        );

        $lenses = $plan->whereNotNull('power')->count();

        // A real preview, never writes: the legacy tables may be MyISAM, where a rollback undoes nothing.
        if ($this->option('dry-run')) {
            $this->info("[dry run] {$items->count()} items, {$lenses} lens lines with a parsed power. Nothing was written.");

            return self::SUCCESS;
        }

        $company = InventoryCompany::firstOrCreate(['code' => InventoryCompany::GENERIC_CODE], ['name' => 'بدون شركة']);

        DB::transaction(function () use ($items, $plan, $company, $lensCategory) {
            foreach ($items as $index => $item) {
                $step = $plan[$index];
                $category = $step['power'] !== null ? $lensCategory : $this->category($step['category'], $item);
                $lensType = $step['lens_type'] ? LensType::firstOrCreate(['name' => $step['lens_type']]) : null;
                $product = $this->product($category, $company, $step['product'], $item, $lensType);

                $item->update(array_filter([
                    'product_id' => $product->id,
                    'power' => $step['power'],
                ], fn ($v) => $v !== null));
            }
        });

        $this->info(sprintf('%d items → %d products (%d lens lines with a parsed power).', $items->count(), count($this->products), $lenses));

        return self::SUCCESS;
    }

    /**
     * @return array{category: string, lens_type: ?string, product: string, power: ?float}
     */
    private function planFor(InventoryItem $item, ?InventoryCategory $lensCategory): array
    {
        $lens = $lensCategory ? LensNameParser::parse($item->name) : null;

        if ($lens) {
            return ['category' => $lensCategory->name, 'lens_type' => $lens['type'], 'product' => LensNameParser::baseName($item->name), 'power' => $lens['power']];
        }

        return ['category' => $this->categoryNameFor($item), 'lens_type' => null, 'product' => $item->name, 'power' => null];
    }

    private function product(InventoryCategory $category, InventoryCompany $company, string $name, InventoryItem $item, ?LensType $lensType = null): InventoryProduct
    {
        $key = $category->id.'|'.($lensType?->id ?? '').'|'.LensNameParser::normalize($name);

        return $this->products[$key] ??= InventoryProduct::create([
            'category_id' => $category->id,
            'company_id' => $company->id,
            'lens_type_id' => $lensType?->id,
            'code' => $this->uniqueCode($lensType ? null : $item->code),
            'name' => $name,
            'unit' => $item->unit,
            'min_quantity' => $item->min_quantity ?? 0,
            'default_cost' => $item->unit_cost,
            'default_price' => $item->sell_price,
            'is_active' => $item->is_active,
        ]);
    }

    /** Category by name keywords first (drops, injections), then by the legacy enum. */
    private function categoryNameFor(InventoryItem $item): string
    {
        $name = LensNameParser::normalize($item->name);

        return match (true) {
            str_contains($name, 'قطره') || str_contains($name, 'مرهم') => 'قطرات ومراهم',
            str_contains($name, 'امبول') || str_contains($name, 'حقن') || str_contains($name, 'فيال') => 'حقن',
            default => match ($item->category) {
                ItemCategory::Cleaning => 'منظفات ونظافة',
                ItemCategory::Office => 'مطبوعات وأدوات مكتبية',
                ItemCategory::Medical => 'مستلزمات طبية',
                default => 'أخرى',
            },
        };
    }

    private function category(string $name, InventoryItem $item): InventoryCategory
    {
        return InventoryCategory::firstOrCreate(['name' => $name], [
            'icon' => '📦',
            'has_powers' => false,
            'item_category' => $item->category ?? ItemCategory::Other,
            'sort_order' => (int) InventoryCategory::max('sort_order') + 1,
        ]);
    }

    private function uniqueCode(?string $preferred): string
    {
        if ($preferred && ! InventoryProduct::where('code', $preferred)->exists() && mb_strlen($preferred) <= 40) {
            return $preferred;
        }

        $next = InventoryProduct::where('code', 'like', 'GEN-%')->count() + 1;

        do {
            $code = 'GEN-'.str_pad((string) $next++, 4, '0', STR_PAD_LEFT);
        } while (InventoryProduct::where('code', $code)->exists());

        return $code;
    }
}
