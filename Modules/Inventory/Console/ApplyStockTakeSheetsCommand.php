<?php

namespace Modules\Inventory\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Modules\Inventory\Actions\ApplyLensStockTakeSheetAction;
use Modules\Inventory\Actions\ApplyStockTakeSheetAction;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\LensType;
use Modules\Inventory\Support\LensNameParser;
use Modules\Inventory\Support\LensStockTakeSheet;
use Modules\Inventory\Support\StoreStockTakeSheet;

/**
 * Makes the stock match the physical stock-take sheets exactly: the store
 * sheet (StoreStockTakeSheet) for everything but lenses, then the lens sheet
 * (LensStockTakeSheet) for lenses. Safe to re-run — once the stock matches,
 * nothing changes.
 */
class ApplyStockTakeSheetsCommand extends Command
{
    protected $signature = 'inventory:apply-stock-take
        {--sheet=all : all, store or lenses}
        {--dry-run : Show current stock against the sheets without writing}
        {--force : Apply without asking for confirmation}';

    protected $description = 'Make the store and lens stock match the stock-take Excel sheets';

    public function handle(ApplyStockTakeSheetAction $applyStore, ApplyLensStockTakeSheetAction $applyLenses): int
    {
        $sheet = (string) $this->option('sheet');

        if (! in_array($sheet, ['all', 'store', 'lenses'], true)) {
            $this->error('--sheet must be all, store or lenses.');

            return self::INVALID;
        }

        $withStore = $sheet !== 'lenses';
        $withLenses = $sheet !== 'store';

        $this->preview($withStore, $withLenses);

        // A real preview, never writes: legacy tables are MyISAM, where a rollback undoes nothing.
        if ($this->option('dry-run')) {
            $this->info('[dry run] Nothing was written.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Back up the database first. Apply the sheets now?')) {
            $this->warn('Cancelled.');

            return self::FAILURE;
        }

        if ($withStore) {
            $permit = $applyStore->execute(StoreStockTakeSheet::ROWS, StoreStockTakeSheet::NOTE);
            $this->info('Store sheet: '.($permit ? "applied (permit {$permit->permit_no})." : 'already matching, nothing changed.'));
        }

        if ($withLenses) {
            $permit = $applyLenses->execute(LensStockTakeSheet::ROWS, LensStockTakeSheet::NOTE);
            $this->info('Lens sheet: '.($permit ? "applied (permit {$permit->permit_no})." : 'already matching, nothing changed.'));
        }

        $this->newLine();
        $this->line('After:');
        $this->preview($withStore, $withLenses);

        return self::SUCCESS;
    }

    private function preview(bool $withStore, bool $withLenses): void
    {
        if ($withStore) {
            $this->storePreview();
        }

        if ($withLenses) {
            $this->lensPreview();
        }
    }

    private function storePreview(): void
    {
        $sheet = collect(StoreStockTakeSheet::ROWS);
        $current = InventoryItem::query()
            ->tap($this->onHand(...))
            ->whereDoesntHave('product.category', fn ($query) => $query->where('has_powers', true));

        $this->table(['الأصناف (غير العدسات)', 'سطور بالمخزن', 'إجمالي الكمية'], [
            ['المخزن الآن', (clone $current)->count(), $this->number((float) (clone $current)->sum('quantity'))],
            ['ورقة الجرد', $sheet->count(), $this->number((float) $sheet->sum('qty'))],
        ]);
    }

    private function lensPreview(): void
    {
        $sheetByType = collect(LensStockTakeSheet::ROWS)
            ->groupBy(fn (array $row) => $this->key($row['lens_type']))
            ->map(fn (Collection $rows) => [
                'qty' => (float) $rows->sum('qty'),
                'lines' => $rows->unique(fn (array $row) => implode('|', [$this->key($row['brand']), (float) $row['power'], $row['expiry_date']]))->count(),
            ]);

        $current = InventoryItem::query()
            ->tap($this->onHand(...))
            ->whereHas('product.category', fn ($query) => $query->where('has_powers', true))
            ->with('product.lensType:id,name')
            ->get(['id', 'product_id', 'quantity'])
            ->groupBy(fn (InventoryItem $item) => $this->key($item->product?->lensType?->name ?? '—'));

        $rows = LensType::orderBy('name')->get()
            ->map(fn (LensType $type) => $this->key($type->name))
            ->merge($sheetByType->keys())
            ->merge($current->keys())
            ->unique()
            ->map(function (string $key) use ($sheetByType, $current) {
                $items = $current->get($key, collect());
                $sheet = $sheetByType->get($key, ['qty' => 0.0, 'lines' => 0]);
                $qty = (float) $items->sum('quantity');

                return [
                    $key,
                    $items->count(),
                    $this->number($qty),
                    $sheet['lines'],
                    $this->number($sheet['qty']),
                    round($qty - $sheet['qty'], 2) === 0.0 && $items->count() === $sheet['lines'] ? '✓' : '✗',
                ];
            })
            ->filter(fn (array $row) => $row[1] > 0 || $row[3] > 0)
            ->values();

        $this->table(['نوع العدسة', 'سطور بالمخزن', 'الكمية الآن', 'سطور الجرد', 'كمية الجرد', 'مطابق'], $rows->all());
    }

    /** Lines that count as stock: active, or still holding a quantity. */
    private function onHand(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query->where('is_active', true)->orWhere('quantity', '!=', 0));
    }

    private function key(string $name): string
    {
        return LensNameParser::normalize($name);
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
