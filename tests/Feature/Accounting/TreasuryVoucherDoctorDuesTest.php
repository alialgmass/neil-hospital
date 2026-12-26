<?php

namespace Tests\Feature\Accounting;

use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Models\TreasuryEntry;
use Modules\Accounting\Services\LedgerService;
use Modules\Accounting\Services\SubledgerAccountResolver;
use Modules\Accounting\Services\TreasuryService;
use Modules\Booking\Models\Service;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Models\DoctorPayment;
use Modules\Doctor\Services\DoctorClaimsService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A treasury payment voucher posted against a doctor's payable account is
 * taken off that doctor's dues (capped at what is due), without a second
 * cash outflow, and is undone only from the treasury.
 */
class TreasuryVoucherDoctorDuesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Doctor $doctor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AccountsSeeder::class);

        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        foreach (['booking.create', 'drpayments.write', 'drpayments.view', 'treasury.view', 'treasury.write', 'treasury.edit', 'treasury.delete'] as $permission) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }

        $this->user = User::factory()->create();
        $this->user->assignRole($role);

        $this->doctor = Doctor::create(['name' => 'د. سميح', 'fee_type' => 'percentage', 'fee_value' => 50, 'is_active' => true]);
    }

    /**
     * A paid 400 clinic case: the doctor is due 200.
     */
    private function bookPaidCase(): void
    {
        $service = Service::firstOrCreate(['name' => 'كشف', 'dept' => 'clinic'], ['price' => 400]);

        $this->actingAs($this->user)->post('/booking', [
            'patient_name' => 'محمد', 'dept' => 'clinic', 'eye_side' => 'OD', 'visit_date' => today()->toDateString(),
            'service_id' => $service->id, 'service_name' => $service->name, 'doctor_id' => $this->doctor->id,
            'price' => 400, 'paid_amount' => 400, 'pay_method' => 'cash', 'pay_status' => 'paid', 'status' => 'waiting',
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function doctorAccountId(): string
    {
        return app(SubledgerAccountResolver::class)->forDoctor($this->doctor->id);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function voucher(float $amount, array $overrides = []): TestResponse
    {
        return $this->actingAs($this->user)->post('/treasury/vouchers', [
            'type' => 'out',
            'beneficiary' => $this->doctor->name,
            'description' => 'صرف للطبيب',
            'amount' => $amount,
            'date' => today()->toDateString(),
            'account_id' => $this->doctorAccountId(),
            ...$overrides,
        ]);
    }

    private function netDue(): float
    {
        return (float) app(DoctorClaimsService::class)->calculateClaims($this->doctor->id, null, null)['net_due'];
    }

    private function balanceOf(string $code): float
    {
        return (float) (collect(app(LedgerService::class)->trialBalance())->firstWhere('code', $code)['balance'] ?? 0.0);
    }

    private function voucherEntry(): TreasuryEntry
    {
        return TreasuryEntry::where('source', 'manual')->whereNull('reversal_of_id')->latest('created_at')->firstOrFail();
    }

    public function test_a_voucher_on_the_doctor_account_is_taken_off_the_dues(): void
    {
        $this->bookPaidCase();
        $this->assertEquals(200.0, $this->netDue());

        $this->voucher(150)->assertSessionHasNoErrors();

        $entry = $this->voucherEntry();
        $payment = DoctorPayment::sole();

        $this->assertEquals(150.0, (float) $payment->amount);
        $this->assertSame($entry->id, $payment->treasury_entry_id);
        $this->assertEquals(50.0, $this->netDue());

        // The voucher's own entry is the only cash outflow: no doctor_payment entry, one treasury row.
        $this->assertSame(0, JournalEntry::where('source', 'doctor_payment')->count());
        $this->assertSame(1, TreasuryEntry::where('type', 'out')->count());
        $this->assertEqualsWithDelta($this->balanceOf('1010'), (float) app(TreasuryService::class)->balance()['balance'], 0.01);
    }

    public function test_a_voucher_above_the_dues_is_refused_and_leaves_nothing(): void
    {
        $this->bookPaidCase();

        $this->voucher(300)->assertSessionHasErrors('amount');

        $this->assertSame(0, DoctorPayment::count());
        $this->assertSame(0, TreasuryEntry::where('source', 'manual')->count());
        $this->assertSame(0, JournalEntry::where('source', 'treasury_manual')->count());
        $this->assertEquals(200.0, $this->netDue());
    }

    public function test_a_voucher_with_no_dues_is_refused(): void
    {
        $this->voucher(100)->assertSessionHasErrors('amount');

        $this->assertSame(0, JournalEntry::where('source', 'treasury_manual')->count());
    }

    public function test_editing_a_voucher_above_the_dues_leaves_the_original_standing(): void
    {
        $this->bookPaidCase();
        $this->voucher(150)->assertSessionHasNoErrors();

        $this->actingAs($this->user)->put("/treasury/{$this->voucherEntry()->id}", [
            'type' => 'out', 'description' => 'سلفة', 'amount' => 250, 'date' => today()->toDateString(),
            'account_id' => $this->doctorAccountId(),
        ])->assertSessionHasErrors('amount');

        $this->assertEquals(150.0, (float) DoctorPayment::sole()->amount);
        $this->assertNull($this->voucherEntry()->reversed_at);
        $this->assertEquals(50.0, $this->netDue());
    }

    public function test_a_receipt_or_another_account_does_not_touch_the_dues(): void
    {
        $this->bookPaidCase();

        $this->voucher(100, ['type' => 'in'])->assertSessionHasNoErrors();
        $this->voucher(100, ['account_id' => Account::where('code', '5250')->value('id')])->assertSessionHasNoErrors();

        $this->assertSame(0, DoctorPayment::count());
        $this->assertEquals(200.0, $this->netDue());
    }

    public function test_deleting_the_voucher_gives_the_dues_back(): void
    {
        $this->bookPaidCase();
        $this->voucher(150)->assertSessionHasNoErrors();

        $this->actingAs($this->user)->delete("/treasury/{$this->voucherEntry()->id}")->assertSessionHasNoErrors();

        $this->assertSame(0, DoctorPayment::count());
        $this->assertSame(1, DoctorPayment::onlyTrashed()->count());
        $this->assertEquals(200.0, $this->netDue());
    }

    public function test_editing_the_voucher_reapplies_it_with_the_new_amount(): void
    {
        $this->bookPaidCase();
        $this->voucher(150)->assertSessionHasNoErrors();

        $this->actingAs($this->user)->put("/treasury/{$this->voucherEntry()->id}", [
            'type' => 'out',
            'beneficiary' => $this->doctor->name,
            'description' => 'صرف للطبيب',
            'amount' => 80,
            'date' => today()->toDateString(),
            'account_id' => $this->doctorAccountId(),
        ])->assertSessionHasNoErrors();

        $this->assertEquals(80.0, (float) DoctorPayment::sole()->amount);
        $this->assertEquals(120.0, $this->netDue());
    }

    public function test_the_doctor_screen_cannot_cancel_a_treasury_payout(): void
    {
        $this->bookPaidCase();
        $this->voucher(150)->assertSessionHasNoErrors();
        $payment = DoctorPayment::sole();

        $this->actingAs($this->user)->delete("/dr-payments/{$payment->id}")->assertSessionHasErrors('payment');

        $this->assertNotSoftDeleted($payment);
        $this->assertEquals(50.0, $this->netDue());
    }
}
