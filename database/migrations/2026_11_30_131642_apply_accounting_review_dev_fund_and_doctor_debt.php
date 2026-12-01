<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Accounting\Actions\AutoPostDevelopmentFeeAction;
use Modules\Accounting\Models\JournalEntry;
use Modules\Booking\Models\Booking;
use Modules\Doctor\Actions\SyncBookingDoctorDebtAction;
use Modules\Doctor\Actions\SyncBookingDoctorDuesAction;

/**
 * Data repair for the trial-balance review of 29 Nov 2026:
 *
 * 1. 2080 (أمانات — صندوق التطوير) exists, and every cash booking whose
 *    development-fund fee was split out gets its share carved out of the
 *    department revenue (Dr revenue / Cr 2080).
 * 2. Doctor dues are re-aligned with the rules now in force: the fund fee is
 *    no longer taken out of the doctor's share, and dues are posted in full
 *    (debt lives in the ledger on its own).
 * 3. Doctor debt is restated: every uncollected cash case's debt is booked
 *    once (duplicates removed), at its current figure, posted to the ledger,
 *    and absorbed by the doctor's unpaid dues where it can be.
 * 4. Accounts outside the guide: the insurer linked to 1061 moves to 1035,
 *    and 1061 / 4080 are retired when they never moved.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->ensureDevelopmentFundAccount();
        $this->retireOutOfGuideAccounts();
        $this->carveDevelopmentFundOutOfRevenue();
        $this->resyncDoctorDues();
        $this->restateDoctorDebt();
    }

    public function down(): void
    {
        // Data repair — nothing to roll back.
    }

    private function ensureDevelopmentFundAccount(): void
    {
        if (DB::table('accounts')->where('code', '2080')->exists()) {
            return;
        }

        $parentId = DB::table('accounts')->where('code', '2000')->value('id');

        if ($parentId === null) {
            return;
        }

        DB::table('accounts')->insert([
            'id' => (string) Str::ulid(),
            'code' => '2080',
            'name' => 'أمانات — صندوق التطوير',
            'group' => 'liabilities',
            'nature' => 'credit',
            'parent_id' => $parentId,
            'is_active' => true,
            'is_postable' => true,
            'balance' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function retireOutOfGuideAccounts(): void
    {
        $duplicateId = DB::table('accounts')->where('code', '1061')->value('id');
        $guideId = DB::table('accounts')->where('code', '1035')->value('id');

        if ($duplicateId && $guideId) {
            DB::table('insurance_companies')
                ->where('receivable_account_id', $duplicateId)
                ->update(['receivable_account_id' => $guideId]);
        }

        foreach (['1061', '4080'] as $code) {
            $id = DB::table('accounts')->where('code', $code)->value('id');

            if ($id === null) {
                continue;
            }

            $hasHistory = DB::table('journal_entries')
                ->where(fn ($q) => $q->where('debit_account_id', $id)->orWhere('credit_account_id', $id))
                ->exists();

            if ($hasHistory) {
                Log::warning("accounting review: account {$code} has history — left active for manual review.");

                continue;
            }

            DB::table('accounts')->where('id', $id)->update(['is_active' => false, 'is_postable' => false, 'updated_at' => now()]);
        }
    }

    private function carveDevelopmentFundOutOfRevenue(): void
    {
        $action = app(AutoPostDevelopmentFeeAction::class);

        JournalEntry::where('idempotency_key', 'like', AutoPostDevelopmentFeeAction::KEY_PREFIX.':%')
            ->whereNull('reversed_at')
            ->whereNull('reversal_of_id')
            ->get()
            ->each(function (JournalEntry $transfer) use ($action): void {
                $booking = Booking::where('file_no', $transfer->reference)->first();

                if ($booking === null) {
                    return;
                }

                try {
                    DB::transaction(fn () => $action->postRevenueShare($booking, (float) $transfer->amount));
                } catch (Throwable $e) {
                    Log::warning("accounting review: dev fund share for {$booking->file_no} failed — {$e->getMessage()}");
                }
            });
    }

    private function resyncDoctorDues(): void
    {
        $sync = app(SyncBookingDoctorDuesAction::class);

        foreach (DB::table('doctors')->pluck('id') as $doctorId) {
            try {
                DB::transaction(fn () => $sync->resyncForDoctor($doctorId));
            } catch (Throwable $e) {
                Log::warning("accounting review: doctor dues for {$doctorId} failed — {$e->getMessage()}");
            }
        }
    }

    private function restateDoctorDebt(): void
    {
        $bookingsWithDebt = DB::table('doctor_debt_settlements')->where('type', 'incurred')->pluck('booking_id')->unique();

        // Start every doctor's debt records afresh — they are rebuilt below,
        // once per case, from each case's current figure.
        DB::table('doctor_debt_settlements')->delete();
        DB::table('doctors')->update(['doctor_debt_balance' => 0]);

        $sync = app(SyncBookingDoctorDebtAction::class);

        Booking::query()
            ->whereNotNull('doctor_id')
            ->where('paid_amount', '<=', 0)
            ->where('pay_method', 'cash')
            ->whereNull('ins_company_id')
            ->where('status', '!=', 'cancelled')
            ->where(fn ($q) => $q->where('pay_status', 'paid')->orWhereIn('id', $bookingsWithDebt))
            ->orderBy('visit_date')
            ->orderBy('created_at')
            ->get()
            ->each(function (Booking $booking) use ($sync): void {
                try {
                    DB::transaction(fn () => $sync->execute($booking));
                } catch (Throwable $e) {
                    Log::warning("accounting review: doctor debt for {$booking->file_no} failed — {$e->getMessage()}");
                }
            });
    }
};
