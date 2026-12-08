<?php

namespace Modules\Doctor\Actions;

use App\Enums\Department;
use Illuminate\Support\Collection;
use Modules\Accounting\Enums\AccountCode;
use Modules\Accounting\Enums\CostCenter;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\AccountResolver;
use Modules\Accounting\Services\BookingRevenueAccount;
use Modules\Accounting\Services\JournalNarration;
use Modules\Accounting\Services\JournalService;
use Modules\Accounting\Services\SubledgerAccountResolver;
use Modules\Booking\Models\Booking;
use Modules\Doctor\Enums\DebtEntryType;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Models\DoctorDebtSettlement;
use Modules\Doctor\Services\DoctorClaimsService;

/**
 * Keeps the debt a booking puts on its doctor (a cash case where the patient
 * paid nothing) in step in both places it lives:
 *
 * - the doctor's debt records (Doctor::syncDebtForBooking()), which drive the
 *   claims statement;
 * - the ledger: Dr the doctor's payable sub-ledger / Cr what the debt pays
 *   for — supplies at selling price → 4070 (إيراد بيع مستهلكات للأطباء),
 *   delegated/anesthesia fees → the doctor-fees expense they were booked to,
 *   the center's share (laser/lasik/clinic/labs) → the booking's revenue.
 *
 * The ledger entries carry source DOCTOR_SHIFT + the file number, so a
 * booking cancellation reverses them with the booking's other entries.
 */
class SyncBookingDoctorDebtAction
{
    private const KEY_PREFIX = 'doctor_debt';

    public function __construct(
        private readonly DoctorClaimsService $doctorClaimsService,
        private readonly JournalService $journalService,
        private readonly AccountResolver $accountResolver,
        private readonly SubledgerAccountResolver $subledgers,
        private readonly BookingRevenueAccount $bookingRevenueAccount,
    ) {}

    /**
     * Book the debt this booking currently assigns to its doctor
     * (DoctorClaimsService::debtForZeroPayment()).
     */
    public function execute(Booking $booking): void
    {
        $doctor = $booking->doctor_id ? Doctor::find($booking->doctor_id) : null;

        if ($doctor === null) {
            return;
        }

        $target = $this->doctorClaimsService->debtForZeroPayment($booking);

        if ($target !== $doctor->debtIncurredFor($booking->id)) {
            // Unwind the booking's previous debt first, in the records and
            // the ledger, so what it can be absorbed by is measured without it.
            $doctor->syncDebtForBooking($booking->id, 0.0);
            $this->syncJournal($booking, $doctor, 0.0);
            $doctor->syncDebtForBooking($booking->id, $target, $this->availableDues($doctor));
        }

        $this->syncJournal($booking, $doctor, $target);
    }

    /**
     * The money the debt was booked for arrived: drop the debt from the
     * doctor's records and reverse its ledger entries.
     */
    public function release(Booking $booking, Doctor $doctor): void
    {
        $doctor->releaseDebtForBooking($booking->id);

        $this->syncJournal($booking, $doctor, 0.0);
    }

    /**
     * The booking stopped being a case — cancelled or deleted: every doctor
     * it put debt on is released, in the records and the ledger.
     */
    public function releaseAll(Booking $booking): void
    {
        $debtorIds = DoctorDebtSettlement::where('booking_id', $booking->id)
            ->where('type', DebtEntryType::Incurred->value)
            ->pluck('doctor_id')
            ->unique();

        foreach ($debtorIds as $doctorId) {
            $doctor = Doctor::find($doctorId);

            if ($doctor) {
                $this->release($booking, $doctor);
            }
        }
    }

    /**
     * Debt left behind by bookings deleted before deletion released it: the
     * records no longer point at a booking, so they are unwound by hand, and
     * the ledger entries of file numbers that no longer exist are reversed.
     *
     * @return array<int, array{doctor: string, amount: float}> What was released, per doctor.
     */
    public function releaseOrphaned(bool $isDryRun = false): array
    {
        $orphans = DoctorDebtSettlement::query()
            ->whereIn('type', [DebtEntryType::Incurred->value, DebtEntryType::Offset->value])
            ->where(fn ($query) => $query->whereNull('booking_id')
                ->orWhereNotIn('booking_id', Booking::query()->select('id')))
            ->get();

        $released = [];

        foreach ($orphans->groupBy('doctor_id') as $doctorId => $rows) {
            $doctor = Doctor::find($doctorId);
            $incurred = (float) $rows->where('type', DebtEntryType::Incurred)->sum('amount');
            $absorbed = (float) $rows->where('type', DebtEntryType::Offset)->sum('amount');
            $outstanding = round(min(max(0.0, $incurred - $absorbed), max(0.0, (float) $doctor?->doctor_debt_balance)), 2);

            $released[] = ['doctor' => (string) ($doctor?->name ?? $doctorId), 'amount' => $outstanding];

            if ($isDryRun) {
                continue;
            }

            if ($doctor && $outstanding > 0) {
                $doctor->decrement('doctor_debt_balance', $outstanding);
            }

            DoctorDebtSettlement::whereKey($rows->modelKeys())->delete();
        }

        if (! $isDryRun) {
            $this->reverseOrphanedJournal();
        }

        return $released;
    }

    private function reverseOrphanedJournal(): void
    {
        $date = today()->toDateString();

        JournalEntry::query()
            ->where('source', JournalSource::DOCTOR_SHIFT->value)
            ->where('idempotency_key', 'like', self::KEY_PREFIX.':%')
            ->whereNull('reversed_at')
            ->whereNull('reversal_of_id')
            ->whereNotIn('reference', Booking::query()->select('file_no'))
            ->get()
            ->each(fn (JournalEntry $entry) => $this->journalService->reverse(
                entry: $entry,
                reversalSource: JournalSource::DOCTOR_SHIFT,
                reference: (string) $entry->reference,
                description: "عكس مديونية طبيب — حجز محذوف: {$entry->reference}",
                date: $date,
            ));
    }

    /**
     * Dues the doctor has earned and not yet been paid: the credit balance of
     * their payable sub-ledger (posted dues less payments and earlier debt).
     */
    private function availableDues(Doctor $doctor): float
    {
        $payableId = $this->subledgers->forDoctor($doctor->id);

        $credits = (float) JournalEntry::where('credit_account_id', $payableId)->sum('amount');
        $debits = (float) JournalEntry::where('debit_account_id', $payableId)->sum('amount');

        return max(0.0, round($credits - $debits, 2));
    }

    private function syncJournal(Booking $booking, Doctor $doctor, float $target): void
    {
        $entries = JournalEntry::where('reference', $booking->file_no)
            ->where('source', JournalSource::DOCTOR_SHIFT->value)
            ->where('idempotency_key', 'like', self::KEY_PREFIX.":{$booking->file_no}:%");

        $live = (clone $entries)->whereNull('reversed_at')->whereNull('reversal_of_id')->get();
        $wanted = $this->components($booking, $target);

        if ($this->matches($live, $wanted)) {
            return;
        }

        $date = today()->toDateString();

        foreach ($live as $entry) {
            $this->journalService->reverse(
                entry: $entry,
                reversalSource: JournalSource::DOCTOR_SHIFT,
                reference: $booking->file_no,
                description: "عكس مديونية طبيب — ملف: {$booking->file_no}",
                date: $date,
            );
        }

        $payableId = $this->subledgers->forDoctor($doctor->id);
        $round = (clone $entries)->count();

        foreach ($wanted as $creditAccountId => $amount) {
            $this->journalService->record([
                'date' => $date,
                'description' => JournalNarration::make('مديونية على الطبيب — حالة لم يُحصَّل منها شيء', [
                    'الطبيب' => $doctor->name,
                    'ملف' => $booking->file_no,
                    'المريض' => $booking->patient_name,
                    'الخدمة' => $booking->service_name,
                    'القسم' => $booking->dept,
                    'المبلغ' => JournalNarration::money($amount),
                ]),
                'debit_account_id' => $payableId,
                'credit_account_id' => $creditAccountId,
                'amount' => $amount,
                'source' => JournalSource::DOCTOR_SHIFT,
                'reference' => $booking->file_no,
                'idempotency_key' => self::KEY_PREFIX.":{$booking->file_no}:{$round}:{$creditAccountId}:{$amount}",
                'cost_center' => CostCenter::forDepartment($booking->dept),
            ]);
        }
    }

    /**
     * What the debt pays for, by credit account.
     *
     * @return array<string, float>
     */
    private function components(Booking $booking, float $target): array
    {
        if ($target <= 0) {
            return [];
        }

        if ($booking->dept !== Department::Surgery) {
            return [$this->bookingRevenueAccount->idFor($booking) => $target];
        }

        $supplies = round(min($target, $this->doctorClaimsService->supplyTotalFor($booking->id)), 2);
        $delegated = round($target - $supplies, 2);

        return array_filter([
            $this->accountResolver->id(AccountCode::SUPPLIES_SALE_REVENUE) => $supplies,
            $this->accountResolver->id(AccountCode::doctorExpenseCode($booking->dept)) => $delegated,
        ], fn (float $amount): bool => $amount > 0);
    }

    /**
     * @param  Collection<int, JournalEntry>  $live
     * @param  array<string, float>  $wanted
     */
    private function matches(Collection $live, array $wanted): bool
    {
        $posted = $live->groupBy('credit_account_id')
            ->map(fn (Collection $group): float => round((float) $group->sum('amount'), 2))
            ->all();

        ksort($posted);
        ksort($wanted);

        return $posted == $wanted;
    }
}
