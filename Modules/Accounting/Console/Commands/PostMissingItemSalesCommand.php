<?php

namespace Modules\Accounting\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Modules\Accounting\Actions\AutoPostItemSaleAction;
use Modules\Accounting\Models\JournalEntry;
use Modules\Inventory\Models\ItemSalesInvoice;
use Throwable;

/**
 * Posts item sales invoices that never reached the journal (issued before
 * sales posted, or whose posting failed): revenue Dr cash/bank / Cr 4210 and
 * cost Dr consumption cost / Cr inventory, dated on the invoice date.
 *
 * Posting is idempotent per invoice and line, and the treasury inflow is
 * only logged when it is missing, so re-running never doubles anything.
 * `--dry-run` only reads (the ledger tables are MyISAM, nothing could be
 * rolled back): it lists what would be posted.
 */
class PostMissingItemSalesCommand extends Command
{
    protected $signature = 'accounting:post-item-sales
        {--dry-run : List the invoices missing journal entries without posting}
        {--invoice= : Only this invoice number}';

    protected $description = 'Post item sales invoices that are missing their revenue / cost journal entries';

    public function handle(AutoPostItemSaleAction $autoPost): int
    {
        $isDryRun = (bool) $this->option('dry-run');
        $rows = [];
        $failures = 0;

        ItemSalesInvoice::query()
            ->with('items')
            ->when($this->option('invoice'), fn ($query, string $invoiceNo) => $query->where('invoice_no', $invoiceNo))
            ->orderBy('invoice_date')
            ->chunkById(200, function ($invoices) use ($isDryRun, $autoPost, &$rows, &$failures): void {
                foreach ($invoices as $invoice) {
                    $missing = $this->missingPostings($invoice);

                    if ($missing === []) {
                        continue;
                    }

                    $rows[] = [
                        $invoice->invoice_no,
                        $invoice->invoice_date->toDateString(),
                        number_format((float) $invoice->total, 2),
                        number_format((float) $invoice->cost_total, 2),
                        implode('، ', $missing),
                    ];

                    if ($isDryRun) {
                        continue;
                    }

                    try {
                        $autoPost->execute($invoice);
                    } catch (Throwable $e) {
                        $failures++;
                        Log::warning("accounting:post-item-sales: {$invoice->invoice_no} failed — {$e->getMessage()}");
                        $this->error("{$invoice->invoice_no}: {$e->getMessage()}");
                    }
                }
            });

        $this->table(['الفاتورة', 'التاريخ', 'الصافي', 'التكلفة', 'الناقص'], $rows);
        $this->info(($isDryRun ? 'سيتم ترحيل ' : 'تم ترحيل ').count($rows).' فاتورة.');

        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * What the invoice is missing in the journal.
     *
     * @return array<int, string>
     */
    private function missingPostings(ItemSalesInvoice $invoice): array
    {
        $missing = [];

        if ((float) $invoice->total > 0 && ! JournalEntry::where('idempotency_key', "item_sale:{$invoice->id}")->exists()) {
            $missing[] = 'قيد الإيراد';
        }

        $costLines = $invoice->items->filter(fn ($item): bool => round((float) $item->qty * (float) $item->unit_cost, 2) > 0);
        $postedCostLines = JournalEntry::where('idempotency_key', 'like', "item_sale_cost:{$invoice->id}:%")->count();

        if ($postedCostLines < $costLines->count()) {
            $missing[] = 'قيد التكلفة ('.($costLines->count() - $postedCostLines).' سطر)';
        }

        return $missing;
    }
}
