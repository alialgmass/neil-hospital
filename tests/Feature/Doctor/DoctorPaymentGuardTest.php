<?php

namespace Tests\Feature\Doctor;

use App\Ai\Tools\RecordDoctorPayment;
use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Ai\Tools\Request;
use Modules\Accounting\Enums\TreasuryType;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Models\TreasuryEntry;
use Modules\Accounting\Services\LedgerService;
use Modules\Booking\Models\Service;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Models\DoctorPayment;
use Modules\Doctor\Services\DoctorClaimsService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A doctor is never paid more than the period's net due, a payout is never
 * recorded twice, and a payout made by mistake can be cancelled with its
 * journal entry and treasury outflow reversed.
 */
class DoctorPaymentGuardTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Doctor $doctor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AccountsSeeder::class);

        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        foreach (['booking.create', 'drpayments.write', 'drpayments.view'] as $permission) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }

        $this->user = User::factory()->create();
        $this->user->assignRole($role);

        $this->doctor = Doctor::create(['name' => 'د. سميح', 'fee_type' => 'percentage', 'fee_value' => 50, 'is_active' => true]);
    }

    /**
     * A paid 400 clinic case: the doctor is due 200.
     */
    private function bookPaidCase(string $visitDate): void
    {
        $service = Service::firstOrCreate(['name' => 'كشف', 'dept' => 'clinic'], ['price' => 400]);

        $this->actingAs($this->user)->post('/booking', [
            'patient_name' => 'محمد', 'dept' => 'clinic', 'eye_side' => 'OD', 'visit_date' => $visitDate,
            'service_id' => $service->id, 'service_name' => $service->name, 'doctor_id' => $this->doctor->id,
            'price' => 400, 'paid_amount' => 400, 'pay_method' => 'cash', 'pay_status' => 'paid', 'status' => 'waiting',
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function pay(float $amount, array $overrides = []): TestResponse
    {
        return $this->actingAs($this->user)->post('/dr-claims/pay', [
            'doctor_id' => $this->doctor->id,
            'amount' => $amount,
            'paid_at' => today()->toDateString(),
            'method' => 'cash',
            ...$overrides,
        ]);
    }

    private function netDue(?string $from = null, ?string $to = null): float
    {
        return (float) app(DoctorClaimsService::class)->calculateClaims($this->doctor->id, $from, $to)['net_due'];
    }

    private function payableBalance(): float
    {
        $code = Account::findOrFail($this->doctor->fresh()->payable_account_id)->code;

        return (float) (collect(app(LedgerService::class)->trialBalance())->firstWhere('code', $code)['balance'] ?? 0.0);
    }

    public function test_a_payout_above_the_net_due_is_refused(): void
    {
        $this->bookPaidCase(today()->toDateString());

        $this->pay(250)->assertSessionHasErrors('amount');

        $this->assertSame(0, DoctorPayment::count());
        $this->assertSame(0, JournalEntry::where('source', 'doctor_payment')->count());
        $this->assertEquals(200.0, $this->netDue());
    }

    public function test_a_payout_of_exactly_the_net_due_is_accepted(): void
    {
        $this->bookPaidCase(today()->toDateString());

        $this->pay(200)->assertSessionHasNoErrors();

        $this->assertEquals(0.0, $this->netDue());
    }

    public function test_the_ai_tool_refuses_a_payout_above_the_net_due(): void
    {
        $this->bookPaidCase(today()->toDateString());
        $this->actingAs($this->user);

        $result = json_decode((string) (new RecordDoctorPayment)->handle(new Request([
            'doctor_id' => $this->doctor->id,
            'amount' => 250,
            'method' => 'cash',
        ])), true);

        $this->assertArrayHasKey('error', $result);
        $this->assertSame(0, DoctorPayment::count());
    }

    public function test_net_due_endpoint_returns_what_the_pay_forms_cap_at(): void
    {
        $this->bookPaidCase(today()->toDateString());
        $this->pay(50)->assertSessionHasNoErrors();

        $this->actingAs($this->user)
            ->getJson('/dr-claims/net-due?doctor_id='.$this->doctor->id)
            ->assertOk()
            ->assertJson(['net_due' => 150, 'unposted_debt' => 0]);
    }

    public function test_net_due_endpoint_validates_and_needs_permission(): void
    {
        $this->actingAs($this->user)->getJson('/dr-claims/net-due')->assertUnprocessable();

        $this->actingAs(User::factory()->create())
            ->getJson('/dr-claims/net-due?doctor_id='.$this->doctor->id)
            ->assertForbidden();
    }

    public function test_the_same_payout_entered_twice_is_refused_once_the_dues_are_paid(): void
    {
        $this->bookPaidCase(today()->toDateString());

        $this->pay(150)->assertSessionHasNoErrors();
        $this->pay(150)->assertSessionHasErrors('amount');
        $this->pay(50)->assertSessionHasNoErrors();

        $this->assertEquals(200.0, (float) DoctorPayment::sum('amount'));
        $this->assertEquals(0.0, $this->netDue());
        $this->assertEquals(0.0, $this->payableBalance());
    }

    public function test_a_double_submitted_form_records_the_payout_once(): void
    {
        $this->bookPaidCase(today()->toDateString());

        $this->pay(100, ['request_id' => 'form-1'])->assertSessionHasNoErrors();
        $this->pay(100, ['request_id' => 'form-1'])->assertSessionHasNoErrors();

        $this->assertSame(1, DoctorPayment::count());
        $this->assertSame(1, JournalEntry::where('source', 'doctor_payment')->count());
        $this->assertSame(1, TreasuryEntry::where('source', 'doctor_payment')->count());
    }

    public function test_a_period_paid_after_it_ended_counts_as_paid_for_that_period(): void
    {
        $lastMonth = today()->subMonthNoOverflow();
        $from = $lastMonth->copy()->startOfMonth()->toDateString();
        $to = $lastMonth->copy()->endOfMonth()->toDateString();

        $this->bookPaidCase($lastMonth->copy()->startOfMonth()->addDays(2)->toDateString());

        $this->pay(200, ['period_from' => $from, 'period_to' => $to])->assertSessionHasNoErrors();

        $this->assertEquals(0.0, $this->netDue($from, $to));
        $this->pay(200, ['period_from' => $from, 'period_to' => $to])->assertSessionHasErrors('amount');
        $this->assertSame(1, DoctorPayment::count());
    }

    public function test_cancelling_a_payout_reverses_its_entry_and_treasury_outflow_and_restores_the_dues(): void
    {
        $this->bookPaidCase(today()->toDateString());
        $this->pay(200)->assertSessionHasNoErrors();

        $payment = DoctorPayment::sole();
        $this->assertEquals(0.0, $this->payableBalance());

        $this->actingAs($this->user)->delete("/dr-payments/{$payment->id}")->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSoftDeleted($payment);
        $this->assertSame($this->user->id, DoctorPayment::withTrashed()->find($payment->id)->cancelled_by);

        $original = JournalEntry::where('idempotency_key', "doctor_payment:{$payment->id}")->sole();
        $reversal = JournalEntry::where('reversal_of_id', $original->id)->sole();
        $this->assertNotNull($original->reversed_at);
        $this->assertSame($original->debit_account_id, $reversal->credit_account_id);
        $this->assertSame($original->credit_account_id, $reversal->debit_account_id);
        $this->assertEquals((float) $original->amount, (float) $reversal->amount);

        $outflow = TreasuryEntry::where('source', 'doctor_payment')->whereNull('reversal_of_id')->sole();
        $this->assertNotNull($outflow->reversed_at);
        $this->assertSame(TreasuryType::In, TreasuryEntry::where('reversal_of_id', $outflow->id)->sole()->type);

        $this->assertEquals(200.0, $this->netDue());
        $this->assertEquals(200.0, $this->payableBalance());

        // The dues can be paid again, once.
        $this->pay(200)->assertSessionHasNoErrors();
        $this->assertEquals(0.0, $this->netDue());
    }

    public function test_a_cancelled_payout_cannot_be_cancelled_again(): void
    {
        $this->bookPaidCase(today()->toDateString());
        $this->pay(200)->assertSessionHasNoErrors();
        $payment = DoctorPayment::sole();

        $this->actingAs($this->user)->delete("/dr-payments/{$payment->id}")->assertSessionHasNoErrors();
        $this->actingAs($this->user)->delete("/dr-payments/{$payment->id}")->assertNotFound();

        $this->assertSame(1, JournalEntry::whereNotNull('reversal_of_id')->where('source', 'doctor_payment')->count());
    }

    public function test_cancelling_needs_the_payments_permission(): void
    {
        $this->bookPaidCase(today()->toDateString());
        $this->pay(200)->assertSessionHasNoErrors();
        $payment = DoctorPayment::sole();

        $this->actingAs(User::factory()->create())->delete("/dr-payments/{$payment->id}")->assertForbidden();

        $this->assertNotSoftDeleted($payment);
    }
}
