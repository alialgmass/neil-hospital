<?php

namespace Modules\Inventory\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\Enums\ItemUnit;
use Modules\Inventory\Models\InventoryCategory;
use Modules\Inventory\Models\InventoryCompany;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\InventoryProduct;
use Modules\Inventory\Models\LensType;
use Modules\Inventory\Models\StockPermit;
use Modules\Inventory\Support\LensNameParser;

/**
 * Makes the lens stock match a physical lens count exactly. Each sheet row
 * (lens type + brand + power + expiry) becomes an active stock line on the
 * brand's product under that lens type, at the counted quantity. Every other
 * lens line (the old generic per-type products included) is zeroed and
 * deactivated. Non-lens stock is never touched.
 *
 * New lines are costed at the lens type's current average cost and latest
 * sell price, so the stock-take shortage on the old lines and the surplus on
 * the new ones roughly offset. All quantity changes go through one stock-take
 * adjustment (ADJ permit).
 *
 * Idempotent: once the lenses match the sheet, a re-run changes nothing.
 */
class ApplyLensStockTakeSheetAction
{
    /**
     * Sheet brand → catalog product name, where the spelling differs beyond
     * what normalization covers. Keys and values are compared normalized.
     *
     * @var array<string, string>
     */
    private const BRAND_ALIASES = [
        'اوكيو فلكس' => 'اوكيوفليكس',
        'راينر' => 'رانير',
    ];

    /** @var array<string, array{unit_cost: float, sell_price: float}> */
    private array $typePricing = [];

    public function __construct(
        private readonly ResolveStockLineAction $resolveStockLine,
        private readonly StockTakeAdjustmentAction $stockTakeAdjustment,
    ) {}

    /**
     * @param  array<int, array{lens_type: string, brand: string, power: float|int, qty: float|int, expiry_date?: ?string}>  $rows
     */
    public function execute(array $rows, string $note = 'جرد العدسات'): ?StockPermit
    {
        return DB::transaction(function () use ($rows, $note): ?StockPermit {
            $lensTypes = LensType::all();
            $this->typePricing = $this->typePricing();
            $company = InventoryCompany::firstOrCreate(['code' => InventoryCompany::GENERIC_CODE], ['name' => 'بدون شركة']);

            /** @var array<string, float> $physical */
            $physical = [];

            foreach ($rows as $row) {
                if ((float) $row['qty'] <= 0) {
                    continue;
                }

                $lensType = $this->lensType($lensTypes, $row['lens_type']);
                $product = $this->product($lensType, $row['brand'], $company);
                $pricing = $this->typePricing[$lensType->id] ?? null;

                $line = $this->resolveStockLine->execute($product, [
                    'power' => $row['power'],
                    'expiry_date' => $row['expiry_date'] ?? null,
                    'unit_cost' => $pricing['unit_cost'] ?? null,
                    'sell_price' => $pricing['sell_price'] ?? null,
                ]);

                $physical[$line->id] = ($physical[$line->id] ?? 0) + (float) $row['qty'];
            }

            $counts = [];

            foreach ($this->lensItems()->get(['id', 'quantity']) as $item) {
                $target = $physical[$item->id] ?? 0.0;

                if (round((float) $item->quantity - $target, 2) !== 0.0) {
                    $counts[] = ['item_id' => $item->id, 'physical_qty' => $target];
                }
            }

            $permit = $counts === [] ? null : $this->stockTakeAdjustment->execute($counts, $note);

            $this->lensItems()
                ->whereNotIn('id', array_keys($physical))
                ->where('is_active', true)
                ->update(['is_active' => false]);

            InventoryProduct::query()
                ->where('is_active', true)
                ->whereHas('category', fn ($query) => $query->where('has_powers', true))
                ->whereDoesntHave('stockLines', fn ($query) => $query->where('is_active', true))
                ->update(['is_active' => false]);

            return $permit;
        });
    }

    private function lensItems(): Builder
    {
        return InventoryItem::query()
            ->whereHas('product.category', fn ($query) => $query->where('has_powers', true));
    }

    /**
     * Average cost and latest sell price of each lens type's existing lines,
     * read before anything is changed.
     *
     * @return array<string, array{unit_cost: float, sell_price: float}>
     */
    private function typePricing(): array
    {
        $pricing = [];

        $lines = $this->lensItems()
            ->with('product:id,lens_type_id')
            ->latest()
            ->get(['id', 'product_id', 'unit_cost', 'sell_price', 'created_at'])
            ->groupBy(fn (InventoryItem $item) => $item->product?->lens_type_id);

        foreach ($lines as $lensTypeId => $items) {
            if (! $lensTypeId) {
                continue;
            }

            $costs = $items->map(fn (InventoryItem $item) => (float) $item->unit_cost)->filter(fn (float $cost) => $cost > 0);
            $price = $items->map(fn (InventoryItem $item) => (float) $item->sell_price)->first(fn (float $price) => $price > 0);

            $pricing[$lensTypeId] = [
                'unit_cost' => $costs->isEmpty() ? 0.0 : round($costs->avg(), 2),
                'sell_price' => (float) ($price ?? 0),
            ];
        }

        return $pricing;
    }

    /**
     * The lens type matching the sheet's name (normalized), created when missing.
     *
     * @param  Collection<int, LensType>  $lensTypes
     */
    private function lensType(Collection $lensTypes, string $name): LensType
    {
        $key = $this->key($name);

        $lensType = $lensTypes->first(fn (LensType $type) => $this->key($type->name) === $key);

        if (! $lensType) {
            $lensType = LensType::create(['name' => trim($name)]);
            $lensTypes->push($lensType);
        }

        return $lensType;
    }

    /**
     * The brand's product under the lens type (active first, then oldest),
     * created when the type has no product for that brand yet.
     */
    private function product(LensType $lensType, string $brand, InventoryCompany $company): InventoryProduct
    {
        $keys = array_unique([
            $this->key(self::BRAND_ALIASES[$this->normalize($brand)] ?? $brand),
            $this->key($brand),
        ]);

        $lensProducts = InventoryProduct::query()
            ->where('lens_type_id', $lensType->id)
            ->whereHas('category', fn ($query) => $query->where('has_powers', true))
            ->orderByDesc('is_active')
            ->orderBy('created_at')
            ->get();

        $product = collect($keys)
            ->map(fn (string $key) => $lensProducts->first(fn (InventoryProduct $product) => $this->key($product->name) === $key))
            ->filter()
            ->first();

        if ($product) {
            if (! $product->is_active) {
                $product->update(['is_active' => true]);
            }

            return $product;
        }

        $sibling = $lensProducts->first();

        return InventoryProduct::create([
            'category_id' => $sibling?->category_id ?? InventoryCategory::where('has_powers', true)->orderBy('sort_order')->firstOrFail()->id,
            'company_id' => $company->id,
            'lens_type_id' => $lensType->id,
            'code' => $this->uniqueCode(),
            'name' => trim($brand),
            'unit' => $sibling?->unit ?? ItemUnit::Piece,
            'min_quantity' => 0,
            'is_active' => true,
        ]);
    }

    private function uniqueCode(): string
    {
        $next = InventoryProduct::where('code', 'like', 'GEN-%')->count() + 1;

        do {
            $code = 'GEN-'.str_pad((string) $next++, 4, '0', STR_PAD_LEFT);
        } while (InventoryProduct::where('code', $code)->exists());

        return $code;
    }

    private function normalize(string $value): string
    {
        return mb_strtolower(LensNameParser::normalize($value), 'UTF-8');
    }

    /** Normalized and space-free, so «اكري فولد» matches «اكرى فولد». */
    private function key(string $value): string
    {
        return str_replace(' ', '', $this->normalize($value));
    }
}
