<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\JournalService;
use Modules\Doctor\Actions\PostDoctorDebtDeductionAction;
use Modules\Doctor\Models\DoctorPayment;

/**
 * Doctor debt is no longer stored — it is computed per period from the
 * period's cases closed out with nothing collected (DoctorClaimsService), and
 * booked only when the doctor is paid (PostDoctorDebtDeductionAction). So a
 * cancelled, deleted or edited booking can never leave debt behind.
 *
 * 1. The debt booked when cases were written off (doctor_debt:* entries) is
 *    reversed.
 * 2. The stored debt records and running balances are cleared.
 * 3. Every payout already made gets the deduction its period now computes,
 *    dated on its payment day — exactly what a payout books from now on.
 *
 * Re-running posts nothing new: step 1 only touches live entries and step 3
 * is synced per case.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->reverseStoredDebtEntries();

        DB::table('doctor_debt_settlements')->delete();
        DB::table('doctors')->update(['doctor_debt_balance' => 0]);

        $this->bookDeductionsOfPastPayouts();
    }

    public function down(): void
    {
        // A ledger conversion — the reversals it posted are themselves the audit trail.
    }

    private function reverseStoredDebtEntries(): void
    {
        $journal = app(JournalService::class);
        $date = today()->toDateString();

        JournalEntry::query()
            ->where('idempotency_key', 'like', 'doctor_debt:%')
            ->whereNull('reversed_at')
            ->whereNull('reversal_of_id')
            ->get()
            ->each(function (JournalEntry $entry) use ($journal, $date): void {
                try {
                    DB::transaction(fn () => $journal->reverse(
                        entry: $entry,
                        reversalSource: JournalSource::DOCTOR_SHIFT,
                        reference: (string) $entry->reference,
                        description: "عكس مديونية طبيب مسجلة — المديونية أصبحت تُحسب وتُخصم عند الصرف: {$entry->reference}",
                        date: $date,
                    ));
                } catch (Throwable $e) {
                    Log::warning("convert doctor debt: reversing entry {$entry->id} failed — {$e->getMessage()}");
                }
            });
    }

    private function bookDeductionsOfPastPayouts(): void
    {
        $deduction = app(PostDoctorDebtDeductionAction::class);

        DoctorPayment::query()
            ->orderBy('paid_at')
            ->orderBy('created_at')
            ->get()
            ->each(function (DoctorPayment $payment) use ($deduction): void {
                try {
                    DB::transaction(fn () => $deduction->execute($payment));
                } catch (Throwable $e) {
                    Log::warning("convert doctor debt: deduction for payment {$payment->id} failed — {$e->getMessage()}");
                }
            });
    }
};
