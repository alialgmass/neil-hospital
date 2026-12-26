<?php

namespace Modules\Accounting\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Modules\Accounting\Actions\AutoPostBookingPaymentAction;
use Modules\Accounting\Actions\AutoPostDevelopmentFeeAction;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Enums\Subledger;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\JournalService;
use Modules\Booking\Actions\ResyncBookingAccountingAction;
use Modules\Booking\Enums\PayMethod;
use Modules\Booking\Enums\PayStatus;
use Modules\Booking\Models\Booking;
use Modules\Booking\States\CancelledState;
use Modules\Doctor\Actions\SyncBookingDoctorDuesAction;
use Modules\Doctor\Actions\SyncDoctorDebtAction;
use Modules\Doctor\Models\Doctor;
use Throwable;

/**
 * Re-aligns every booking's posted revenue and doctor's dues with the
 * booking's current price / collected amount — repairs bookings
 * whose price was edited before edits re-synced the ledger.
 *
 * `--dry-run` only reads (the ledger tables are MyISAM, so nothing could be
 * rolled back): it lists each booking that would change, and the fully-paid
 * bookings whose collected amount differs from their net due — those are
 * left for a manual review, never re-collected automatically.
 */
class ResyncBookingAccountingCommand extends Command
{
    protected $signature = 'bookings:resync-accounting
        {--dry-run : List what would change without writing anything}
        {--file= : Only this file number}';

    protected $description = 'Re-sync booking revenue, doctor dues and doctor debt with the bookings\' current amounts';

    public function handle(
        ResyncBookingAccountingAction $resync,
        SyncBookingDoctorDuesAction $syncDoctorDues,
        SyncDoctorDebtAction $syncDoctorDebt,
        AutoPostBookingPaymentAction $autoPostBookingPayment,
        JournalService $journalService,
    ): int {
        $isDryRun = (bool) $this->option('dry-run');
        $drifts = [];
        $failures = 0;

        $this->bookingsToResync()->chunkById(200, function ($bookings) use ($isDryRun, $resync, $syncDoctorDues, $syncDoctorDebt, $autoPostBookingPayment, &$drifts, &$failures): void {
            foreach ($bookings as $booking) {
                $drift = $this->drift($booking, $syncDoctorDues, $syncDoctorDebt, $autoPostBookingPayment);

                if ($drift !== null) {
                    $drifts[] = $drift;
                }

                // Every step is idempotent, so a booking already in line
                // posts nothing.
                if ($isDryRun) {
                    continue;
                }

                try {
                    $resync->execute($booking);
                } catch (Throwable $e) {
                    $failures++;
                    Log::warning("bookings:resync-accounting: {$booking->file_no} failed — {$e->getMessage()}");
                }
            }
        });

        $this->table(
            ['ملف', 'إيراد مرحّل', 'المحصّل', 'مستحقات مرحّلة', 'المستحقات الصحيحة', 'دين مرحّل', 'الدين الصحيح', 'مستلزمات 4070', 'الصحيح', 'حساب إيراد خاطئ'],
            $drifts,
        );
        $this->info(($isDryRun ? 'سيتم تعديل ' : 'تم تعديل ').count($drifts).' حجز.');

        $this->reportPaidBookingsOffTheirNetDue();

        $failures += $this->undoDoubleReversals($isDryRun, $journalService);
        $failures += $this->reverseDuesOfCancelledBookings($isDryRun, $journalService);

        if ($failures > 0) {
            $this->error("فشل {$failures} حجز — راجع اللوج.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Non-cancelled bookings that already carry revenue or dues entries, and
     * the cases closed out with nothing collected (their cost is the doctor's
     * debt). Other bookings never posted (historical imports) are not
     * back-posted.
     *
     * @return Builder<Booking>
     */
    private function bookingsToResync(): Builder
    {
        $postedFileNos = JournalEntry::query()
            ->whereIn('source', [JournalSource::BOOKING->value, JournalSource::AUTO_BOOKING->value, JournalSource::DOCTOR_SHIFT->value])
            ->whereNotNull('reference')
            ->distinct()
            ->pluck('reference');

        return Booking::query()
            ->where('status', '!=', CancelledState::$name)
            ->when($this->option('file'), fn (Builder $query, string $fileNo) => $query->where('file_no', $fileNo))
            ->where(fn (Builder $query) => $query
                ->whereIn('file_no', $postedFileNos)
                ->orWhere(fn (Builder $writtenOff) => $writtenOff
                    ->where('pay_status', PayStatus::Paid->value)
                    ->where('paid_amount', '<=', 0)
                    ->whereNotNull('doctor_id')))
            ->orderBy('visit_date')
            ->orderBy('created_at');
    }

    /**
     * The booking's posted figures against what they should be, or null when
     * they already agree.
     *
     * @return array<int, string>|null
     */
    private function drift(
        Booking $booking,
        SyncBookingDoctorDuesAction $syncDoctorDues,
        SyncDoctorDebtAction $syncDoctorDebt,
        AutoPostBookingPaymentAction $autoPostBookingPayment,
    ): ?array {
        $postedRevenue = $this->postedRevenue($booking);
        $paid = round((float) $booking->paid_amount, 2);
        $revenueDrifts = $postedRevenue !== null && $booking->pay_method !== PayMethod::Insurance && $postedRevenue !== $paid;

        $dues = $syncDoctorDues->preview($booking);
        $duesDrifts = $dues !== null && ($dues['posted'] > 0 || $postedRevenue !== null) && ($dues['posted'] !== $dues['target'] || $dues['misposted']);

        $debt = $syncDoctorDebt->preview($booking);
        $debtDrifts = $debt['posted'] !== $debt['target'];
        $suppliesDrift = $dues !== null && $dues['supplies_posted'] !== $dues['supplies_target'];
        $isRevenueMisposted = $postedRevenue !== null && $autoPostBookingPayment->mispostedEntries($booking)->isNotEmpty();

        if (! $revenueDrifts && ! $duesDrifts && ! $debtDrifts && ! $suppliesDrift && ! $isRevenueMisposted) {
            return null;
        }

        return [
            $booking->file_no,
            $postedRevenue === null ? '—' : (string) $postedRevenue,
            (string) $paid,
            $dues === null ? '—' : (string) $dues['posted'],
            $dues === null ? '—' : (string) $dues['target'],
            (string) $debt['posted'],
            (string) $debt['target'],
            $dues === null ? '—' : (string) $dues['supplies_posted'],
            $dues === null ? '—' : (string) $dues['supplies_target'],
            $isRevenueMisposted ? 'نعم' : '',
        ];
    }

    private function postedRevenue(Booking $booking): ?float
    {
        $entries = AutoPostDevelopmentFeeAction::excludeFromRevenue(JournalEntry::whereIn('source', [
            JournalSource::BOOKING->value,
            JournalSource::AUTO_BOOKING->value,
        ]))->where('reference', $booking->file_no);

        if (! (clone $entries)->exists()) {
            return null;
        }

        return round((float) $entries->whereNull('reversed_at')->sum('amount'), 2);
    }

    /**
     * Cancelling a booking used to reverse its earlier reversals too (an
     * edited booking's "عكس نصيب الطبيب"), which put the old dues back on the
     * doctor's account. Each such reversal-of-a-reversal is undone here when
     * it sits on a doctor's payable account; any other one (revenue, till)
     * is only listed for review, since undoing it moves the treasury.
     *
     * @return int The number of entries that failed to reverse.
     */
    private function undoDoubleReversals(bool $isDryRun, JournalService $journalService): int
    {
        $doctorMasterId = Account::where('code', Subledger::Doctor->masterCode()->value)->value('id');

        $entries = JournalEntry::query()
            ->where('reference', 'like', 'REV-%')
            ->whereNull('reversed_at')
            ->whereIn('reversal_of_id', JournalEntry::whereNotNull('reversal_of_id')->select('id'))
            ->when($this->option('file'), fn (Builder $query, string $fileNo) => $query->where('reference', 'REV-'.$fileNo))
            ->get();

        if ($entries->isEmpty()) {
            return 0;
        }

        $doctorAccountIds = Account::where('parent_id', $doctorMasterId)->pluck('id')->all();
        [$doctorDues, $others] = $entries->partition(fn (JournalEntry $entry) => in_array($entry->debit_account_id, $doctorAccountIds, true)
            || in_array($entry->credit_account_id, $doctorAccountIds, true));

        $rows = fn ($group) => $group->map(fn (JournalEntry $entry) => [$entry->reference, $entry->date->toDateString(), (string) $entry->amount, $entry->description])->all();

        if ($doctorDues->isNotEmpty()) {
            $this->warn(($isDryRun ? 'سيتم عكس ' : 'تم عكس ').$doctorDues->count().' قيد أعاد أتعاب طبيب على حجز ملغي (عكس العكس):');
            $this->table(['المرجع', 'التاريخ', 'المبلغ', 'البيان'], $rows($doctorDues));
        }

        if ($others->isNotEmpty()) {
            $this->warn('قيود إيراد/خزنة اتعكس عكسها عند إلغاء حجز — للمراجعة اليدوية (لم يتم تعديلها):');
            $this->table(['المرجع', 'التاريخ', 'المبلغ', 'البيان'], $rows($others));
        }

        if ($isDryRun) {
            return 0;
        }

        $failures = 0;

        foreach ($doctorDues as $entry) {
            try {
                $journalService->reverse(
                    entry: $entry,
                    reversalSource: JournalSource::REVERSAL,
                    reference: $entry->reference,
                    description: "تصحيح: عكس قيد أعاد أتعاب طبيب على حجز ملغي — {$entry->reference}",
                    date: today()->toDateString(),
                );
            } catch (Throwable $e) {
                $failures++;
                Log::warning("bookings:resync-accounting: double reversal {$entry->id} failed — {$e->getMessage()}");
            }
        }

        return $failures;
    }

    /**
     * Cancelled bookings whose doctor dues are still live (cancelled from a
     * path that did not reverse them): the dues are reversed. Revenue still
     * live on a cancelled booking is only listed — reversing it refunds the
     * till, which needs a person to confirm the money was given back.
     *
     * @return int The number of entries that failed to reverse.
     */
    private function reverseDuesOfCancelledBookings(bool $isDryRun, JournalService $journalService): int
    {
        $cancelledFileNos = Booking::query()
            ->where('status', CancelledState::$name)
            ->when($this->option('file'), fn (Builder $query, string $fileNo) => $query->where('file_no', $fileNo))
            ->pluck('file_no');

        $live = JournalEntry::query()
            ->whereIn('reference', $cancelledFileNos)
            ->whereIn('source', [JournalSource::BOOKING->value, JournalSource::AUTO_BOOKING->value, JournalSource::DOCTOR_SHIFT->value])
            ->whereNull('reversed_at')
            ->whereNull('reversal_of_id')
            ->get();

        [$dues, $revenue] = $live->partition(fn (JournalEntry $entry) => $entry->source === JournalSource::DOCTOR_SHIFT);
        $rows = fn ($group) => $group->map(fn (JournalEntry $entry) => [$entry->reference, $entry->date->toDateString(), (string) $entry->amount, $entry->description])->all();

        if ($dues->isNotEmpty()) {
            $this->warn(($isDryRun ? 'سيتم عكس ' : 'تم عكس ').$dues->count().' قيد أتعاب طبيب على حجوزات ملغية:');
            $this->table(['ملف', 'التاريخ', 'المبلغ', 'البيان'], $rows($dues));
        }

        if ($revenue->isNotEmpty()) {
            $this->warn('إيراد لسه قائم على حجوزات ملغية — للمراجعة اليدوية (لم يتم تعديله):');
            $this->table(['ملف', 'التاريخ', 'المبلغ', 'البيان'], $rows($revenue));
        }

        if ($isDryRun) {
            return 0;
        }

        $failures = 0;

        foreach ($dues as $entry) {
            try {
                $journalService->reverse(
                    entry: $entry,
                    reversalSource: JournalSource::REVERSAL,
                    reference: 'REV-'.$entry->reference,
                    description: "عكس أتعاب طبيب — حجز ملغي: {$entry->reference}",
                    date: today()->toDateString(),
                );
            } catch (Throwable $e) {
                $failures++;
                Log::warning("bookings:resync-accounting: cancelled dues {$entry->id} failed — {$e->getMessage()}");
            }
        }

        return $failures;
    }

    /**
     * Fully-paid bookings whose collected amount is not their net due — the
     * price changed without the collection following it. Listed only.
     */
    private function reportPaidBookingsOffTheirNetDue(): void
    {
        $rows = Booking::query()
            ->where('status', '!=', CancelledState::$name)
            ->where('pay_status', PayStatus::Paid->value)
            ->where('paid_amount', '>', 0)
            ->whereRaw('ROUND(paid_amount, 2) <> ROUND(CASE WHEN COALESCE(price, 0) - COALESCE(discount, 0) - COALESCE(ins_amount, 0) > 0 THEN COALESCE(price, 0) - COALESCE(discount, 0) - COALESCE(ins_amount, 0) ELSE 0 END, 2)')
            ->when($this->option('file'), fn (Builder $query, string $fileNo) => $query->where('file_no', $fileNo))
            ->get(['file_no', 'price', 'discount', 'ins_amount', 'paid_amount'])
            ->map(fn (Booking $booking): array => [
                $booking->file_no,
                (string) $booking->price,
                (string) $booking->discount,
                (string) $booking->ins_amount,
                (string) $booking->paid_amount,
            ])
            ->all();

        if ($rows === []) {
            return;
        }

        $this->warn('حجوزات مسددة والمحصّل لا يساوي الصافي — للمراجعة اليدوية (لم يتم تعديلها):');
        $this->table(['ملف', 'السعر', 'الخصم', 'التأمين', 'المحصّل'], $rows);
        Log::info('bookings:resync-accounting: paid bookings off their net due', ['file_nos' => array_column($rows, 0)]);
    }
}
