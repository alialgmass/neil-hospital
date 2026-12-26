<?php

namespace Tests\Feature\Accounting;

use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Enums\TreasuryType;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Models\TreasuryEntry;
use Modules\Accounting\Services\CashTreasuryMirror;
use Modules\Accounting\Services\GuideConformanceService;
use Modules\Accounting\Services\JournalService;
use Modules\Booking\Models\Booking;
use Modules\Doctor\Models\Doctor;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TreasuryMirrorsCashLedgerTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Doctor $doctor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AccountsSeeder::class);

        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        foreach (['booking.create', 'booking.pay', 'booking.edit', 'treasury.view', 'treasury.write', 'treasury.edit', 'treasury.delete'] as $name) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
        }

        $this->user = User::factory()->create();
        $this->user->assignRole($role);

        $this->doctor = Doctor::create(['name' => 'د. أحمد', 'fee_type' => 'percentage', 'fee_value' => 50]);
    }

    private function accountId(string $code): string
    {
        return Account::where('code', $code)->value('id');
    }

    private function assertTreasuryMatchesCashLedger(): void
    {
        $comparison = app(CashTreasuryMirror::class)->compare();

        $this->assertSame(0.0, $comparison['difference'], "treasury {$comparison['treasury']} ≠ 1010 {$comparison['ledger']}");
    }

    private function paidBooking(string $payMethod, float $amount = 500): Booking
    {
        $this->actingAs($this->user)->post('/booking', [
            'patient_name' => 'محمد علي', 'dept' => 'clinic', 'eye_side' => 'OD', 'visit_date' => today()->toDateString(),
            'doctor_id' => $this->doctor->id, 'price' => $amount, 'discount' => 0, 'ins_amount' => 0,
            'paid_amount' => 0, 'pay_method' => $payMethod, 'pay_status' => 'unpaid', 'status' => 'waiting',
        ])->assertSessionHasNoErrors();

        $booking = Booking::latest('created_at')->firstOrFail();

        $this->actingAs($this->user)
            ->patch("/booking/{$booking->id}/pay", ['paid_amount' => $amount, 'pay_method' => $payMethod])
            ->assertSessionHasNoErrors();

        return $booking->fresh();
    }

    private function postEntry(string $debitCode, string $creditCode, float $amount, array $extra = []): JournalEntry
    {
        return app(JournalService::class)->record([
            'date' => '2026-12-10',
            'description' => 'قيد اختبار',
            'debit_account_id' => $this->accountId($debitCode),
            'credit_account_id' => $this->accountId($creditCode),
            'amount' => $amount,
            'source' => JournalSource::MANUAL,
            ...$extra,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function voucherPayload(array $overrides = []): array
    {
        return [
            'type' => 'in', 'description' => 'إيداع', 'amount' => 300, 'date' => '2026-12-10',
            'account_id' => $this->accountId('2060'), ...$overrides,
        ];
    }

    public function test_a_cash_booking_payment_logs_one_treasury_inflow_linked_to_its_entry(): void
    {
        $booking = $this->paidBooking('cash');

        $row = TreasuryEntry::sole();
        $this->assertSame(TreasuryType::In, $row->type);
        $this->assertEquals(500.0, (float) $row->amount);
        $this->assertSame($booking->id, $row->booking_id);
        $this->assertSame($this->accountId('1010'), JournalEntry::find($row->journal_entry_id)->debit_account_id);
        $this->assertTreasuryMatchesCashLedger();
    }

    public function test_a_card_booking_payment_stays_off_the_treasury(): void
    {
        $this->paidBooking('card');

        $this->assertSame(0, TreasuryEntry::count());
        $this->assertTrue(JournalEntry::where('debit_account_id', $this->accountId('1020'))->exists());
        $this->assertTreasuryMatchesCashLedger();
    }

    public function test_cancelling_a_cash_booking_refunds_through_the_journal_reversal(): void
    {
        $booking = $this->paidBooking('cash');

        $this->actingAs($this->user)
            ->patch("/booking/{$booking->id}/status", ['status' => 'cancelled', 'cancel_reason' => 'لم يحضر'])
            ->assertSessionHasNoErrors();

        $inflow = TreasuryEntry::where('type', TreasuryType::In)->sole();
        $refund = TreasuryEntry::where('reversal_of_id', $inflow->id)->sole();

        $this->assertNotNull($inflow->reversed_at);
        $this->assertSame(TreasuryType::Out, $refund->type);
        $this->assertSame($booking->id, $refund->booking_id);
        $this->assertSame(2, TreasuryEntry::count());
        $this->assertTreasuryMatchesCashLedger();
    }

    public function test_any_journal_entry_on_1010_shows_on_the_treasury_and_bank_entries_do_not(): void
    {
        $cashPurchase = $this->postEntry('1051', '1010', 1200);
        $this->postEntry('1051', '1020', 800);

        $row = TreasuryEntry::sole();
        $this->assertSame(TreasuryType::Out, $row->type);
        $this->assertSame($cashPurchase->id, $row->journal_entry_id);
        $this->assertTreasuryMatchesCashLedger();
    }

    public function test_reposting_an_idempotent_entry_does_not_log_the_cash_twice(): void
    {
        $this->postEntry('1010', '4010', 100, ['idempotency_key' => 'test:once']);
        $this->postEntry('1010', '4010', 100, ['idempotency_key' => 'test:once']);

        $this->assertSame(1, TreasuryEntry::count());
        $this->assertTreasuryMatchesCashLedger();
    }

    public function test_a_manual_voucher_is_linked_not_duplicated_and_its_edit_and_delete_follow_the_journal(): void
    {
        $this->actingAs($this->user)->post('/treasury', $this->voucherPayload())->assertSessionHasNoErrors();

        $voucher = TreasuryEntry::sole();
        $this->assertNotNull($voucher->journal_entry_id);
        $this->assertTreasuryMatchesCashLedger();

        $this->actingAs($this->user)->put("/treasury/{$voucher->id}", $this->voucherPayload(['amount' => 450]))->assertSessionHasNoErrors();

        $this->assertNotNull($voucher->fresh()->reversed_at);
        $this->assertSame(1, TreasuryEntry::where('reversal_of_id', $voucher->id)->count());
        $this->assertSame(3, TreasuryEntry::count());
        $this->assertTreasuryMatchesCashLedger();

        $replacement = TreasuryEntry::where('source', 'manual')->whereNull('reversed_at')->sole();
        $this->actingAs($this->user)->delete("/treasury/{$replacement->id}")->assertSessionHasNoErrors();

        $this->assertNotNull($replacement->fresh()->reversed_at);
        $this->assertSame(4, TreasuryEntry::count());
        $this->assertTreasuryMatchesCashLedger();
    }

    public function test_the_daily_check_flags_a_treasury_that_drifts_from_1010(): void
    {
        $this->postEntry('1010', '4010', 100);
        $this->assertTrue(app(GuideConformanceService::class)->run()['treasury']['passed']);

        TreasuryEntry::create(['type' => 'in', 'description' => 'خارج القيود', 'amount' => 50, 'date' => '2026-12-10', 'source' => 'booking']);

        $check = app(GuideConformanceService::class)->run()['treasury'];
        $this->assertFalse($check['passed']);
        $this->assertStringContainsString('50.00', $check['details'][0]);
    }

    public function test_the_migration_rebuilds_a_drifted_treasury_from_the_journal(): void
    {
        // Posted voucher: its row and journal entry exist, but are not linked yet.
        $voucher = TreasuryEntry::create(['type' => 'in', 'description' => 'إيصال', 'amount' => 300, 'date' => '2026-12-09', 'source' => 'manual', 'account_id' => $this->accountId('2060')]);
        $voucherEntry = $this->postEntry('1010', '2060', 300, ['idempotency_key' => "treasury_entry:{$voucher->id}", 'source' => JournalSource::TREASURY_MANUAL]);
        TreasuryEntry::where('journal_entry_id', $voucherEntry->id)->where('id', '!=', $voucher->id)->delete();

        $cashEntry = $this->postEntry('1010', '4010', 1000);
        $this->postEntry('1051', '1010', 400);
        $this->postEntry('1020', '4010', 700);

        // The drift: old auto rows (incl. a card payment) and a legacy voucher with no entry.
        TreasuryEntry::query()->where('id', '!=', $voucher->id)->delete();
        TreasuryEntry::create(['type' => 'in', 'description' => 'دفعة حجز كارت', 'amount' => 700, 'date' => '2026-12-10', 'source' => 'booking']);
        TreasuryEntry::create(['type' => 'in', 'description' => 'دفعة حجز نقدي', 'amount' => 1000, 'date' => '2026-12-10', 'source' => 'booking']);
        TreasuryEntry::create(['type' => 'out', 'description' => 'إيصال قديم', 'amount' => 90, 'date' => '2026-11-01', 'source' => 'manual']);
        $this->assertNotSame(0.0, app(CashTreasuryMirror::class)->compare()['difference']);
        $rowsBefore = TreasuryEntry::count();

        $migration = require database_path('migrations/2026_12_13_194747_align_treasury_with_cash_ledger.php');
        $migration->up();

        $this->assertTreasuryMatchesCashLedger();
        $this->assertSame($voucherEntry->id, $voucher->fresh()->journal_entry_id);
        $this->assertSame(1, TreasuryEntry::where('journal_entry_id', $cashEntry->id)->count());
        $this->assertSame(3, TreasuryEntry::count());
        $this->assertSame(0, TreasuryEntry::whereNull('journal_entry_id')->count());
        $this->assertSame($rowsBefore, DB::table('treasury_entries_backup_cash_mirror')->count());

        $migration->up();
        $this->assertSame(3, TreasuryEntry::count());

        $migration->down();
        $this->assertSame($rowsBefore, TreasuryEntry::count());
        $this->assertFalse(Schema::hasTable('treasury_entries_backup_cash_mirror'));
    }
}
