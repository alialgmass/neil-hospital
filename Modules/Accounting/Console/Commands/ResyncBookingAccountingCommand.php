<?php

namespace Modules\Accounting\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Modules\Accounting\Actions\AutoPostDevelopmentFeeAction;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\JournalEntry;
use Modules\Booking\Actions\ResyncBookingAccountingAction;
use Modules\Booking\Enums\PayMethod;
use Modules\Booking\Enums\PayStatus;
use Modules\Booking\Models\Booking;
use Modules\Booking\States\CancelledState;
use Modules\Doctor\Actions\SyncBookingDoctorDebtAction;
use Modules\Doctor\Actions\SyncBookingDoctorDuesAction;
use Modules\Doctor\Enums\DebtEntryType;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Models\DoctorDebtSettlement;
use Modules\Doctor\Services\DoctorClaimsService;
use Throwable;

/**
 * Re-aligns every booking's posted revenue, doctor's dues and doctor's debt
 * with the booking's current price / collected amount — repairs bookings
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
        SyncBookingDoctorDebtAction $syncDoctorDebt,
        DoctorClaimsService $doctorClaims,
    ): int {
        $isDryRun = (bool) $this->option('dry-run');
        $drifts = [];
        $failures = 0;

        $this->bookingsToResync()->chunkById(200, function ($bookings) use ($isDryRun, $resync, $syncDoctorDues, $doctorClaims, &$drifts, &$failures): void {
            foreach ($bookings as $booking) {
                $drift = $this->drift($booking, $syncDoctorDues, $doctorClaims);

                if ($drift !== null) {
                    $drifts[] = $drift;
                }

                // Every step is idempotent, so a booking already in line
                // posts nothing — it is still run, to catch what the preview
                // does not measure (debt left on a doctor no longer on it).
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
            ['ملف', 'إيراد مرحّل', 'المحصّل', 'مستحقات مرحّلة', 'المستحقات الصحيحة', 'مديونية مسجّلة', 'المديونية الصحيحة'],
            $drifts,
        );
        $this->info(($isDryRun ? 'سيتم تعديل ' : 'تم تعديل ').count($drifts).' حجز.');

        $this->releaseDebtOfDeletedBookings($syncDoctorDebt, $isDryRun);

        $this->reportPaidBookingsOffTheirNetDue();

        if ($failures > 0) {
            $this->error("فشل {$failures} حجز — راجع اللوج.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Debt whose booking was deleted before deletion released it.
     */
    private function releaseDebtOfDeletedBookings(SyncBookingDoctorDebtAction $syncDoctorDebt, bool $isDryRun): void
    {
        $released = array_filter(
            $syncDoctorDebt->releaseOrphaned($isDryRun),
            fn (array $row): bool => $row['amount'] > 0,
        );

        if ($released === []) {
            return;
        }

        $this->warn(($isDryRun ? 'سيتم إلغاء' : 'تم إلغاء').' مديونية حجوزات محذوفة:');
        $this->table(['الطبيب', 'المبلغ'], array_map(fn (array $row): array => [$row['doctor'], (string) $row['amount']], $released));
    }

    /**
     * Bookings that already carry ledger entries or doctor debt, plus cash
     * write-offs; cancelled ones only for the debt they still carry. Bookings
     * never posted (historical imports) are not back-posted.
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

        $bookingsWithDebt = DoctorDebtSettlement::where('type', DebtEntryType::Incurred->value)->distinct()->pluck('booking_id');

        return Booking::query()
            ->where(fn (Builder $query) => $query
                ->where('status', '!=', CancelledState::$name)
                ->orWhereIn('id', $bookingsWithDebt))
            ->when($this->option('file'), fn (Builder $query, string $fileNo) => $query->where('file_no', $fileNo))
            ->where(fn (Builder $query) => $query
                ->whereIn('file_no', $postedFileNos)
                ->orWhereIn('id', $bookingsWithDebt)
                ->orWhere(fn (Builder $writeOffs) => $writeOffs
                    ->where('pay_status', PayStatus::Paid->value)
                    ->where('paid_amount', '<=', 0)
                    ->where('pay_method', PayMethod::Cash->value)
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
    private function drift(Booking $booking, SyncBookingDoctorDuesAction $syncDoctorDues, DoctorClaimsService $doctorClaims): ?array
    {
        // A cancelled booking is no case at all: only the debt it left behind is compared.
        if ($booking->status instanceof CancelledState) {
            $debt = round((float) DoctorDebtSettlement::where('booking_id', $booking->id)
                ->where('type', DebtEntryType::Incurred->value)
                ->sum('amount'), 2);

            return $debt > 0 ? [$booking->file_no, '—', '—', '—', '—', (string) $debt, '0 (ملغي)'] : null;
        }

        $postedRevenue = $this->postedRevenue($booking);
        $paid = round((float) $booking->paid_amount, 2);
        $revenueDrifts = $postedRevenue !== null && $booking->pay_method !== PayMethod::Insurance && $postedRevenue !== $paid;

        $dues = $syncDoctorDues->preview($booking);
        $duesDrifts = $dues !== null && ($dues['posted'] > 0 || $postedRevenue !== null) && ($dues['posted'] !== $dues['target'] || $dues['misposted']);

        [$debt, $debtTarget] = $this->debt($booking, $doctorClaims);
        $debtDrifts = $debt !== $debtTarget;

        if (! $revenueDrifts && ! $duesDrifts && ! $debtDrifts) {
            return null;
        }

        return [
            $booking->file_no,
            $postedRevenue === null ? '—' : (string) $postedRevenue,
            (string) $paid,
            $dues === null ? '—' : (string) $dues['posted'],
            $dues === null ? '—' : (string) $dues['target'],
            (string) $debt,
            (string) $debtTarget,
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
     * The debt booked against the booking's doctor and the debt the case
     * currently assigns (released once collected in full).
     *
     * @return array{0: float, 1: float}
     */
    private function debt(Booking $booking, DoctorClaimsService $doctorClaims): array
    {
        $doctor = $booking->doctor_id ? Doctor::find($booking->doctor_id) : null;

        if ($doctor === null) {
            return [0.0, 0.0];
        }

        $booked = round($doctor->debtIncurredFor($booking->id), 2);
        $isWrittenOff = $booking->pay_status === PayStatus::Paid
            && (float) $booking->paid_amount <= 0
            && $booking->pay_method === PayMethod::Cash;

        if ($booked <= 0 && ! $isWrittenOff) {
            return [$booked, $booked];
        }

        $isCollectedInFull = $booking->pay_status === PayStatus::Paid && (float) $booking->paid_amount > 0;

        return [$booked, $isCollectedInFull ? 0.0 : round(max(0.0, $doctorClaims->debtForZeroPayment($booking)), 2)];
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
