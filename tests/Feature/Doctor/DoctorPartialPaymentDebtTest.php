<?php

namespace Tests\Feature\Doctor;

use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Admin\Models\Setting;
use Modules\Booking\Models\Booking;
use Modules\Booking\Models\Service;
use Modules\Doctor\Actions\RecordDoctorPaymentAction;
use Modules\Doctor\Actions\SyncDoctorDebtAction;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Models\DoctorPayment;
use Modules\Doctor\Services\DoctorClaimsService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A payment lowers the doctor's debt instead of clearing it, the debt is in
 * the journal as soon as it arises, and a doctor who took more than their
 * dues shows as owing the hospital.
 */
class DoctorPartialPaymentDebtTest extends TestCase
{
    use RefreshDatabase;

    private Doctor $doctor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-25');
        $this->seed(AccountsSeeder::class);

        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        foreach (['booking.pay', 'drpayments.view', 'drpayments.write'] as $permission) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }

        $user = User::factory()->create();
        $user->assignRole($role);
        $this->actingAs($user);
        $this->doctor = Doctor::create(['name' => 'د. أحمد', 'fee_type' => 'percentage', 'fee_value' => 50]);
    }

    private function book(float $price, string $dept = 'clinic', ?Service $service = null, string $date = '2026-12-07'): Booking
    {
        return Booking::create([
            'file_no' => 'MRN-'.uniqid(), 'patient_name' => 'حميدة', 'dept' => $dept, 'visit_date' => $date,
            'service_id' => $service?->id, 'service_name' => $service?->name, 'doctor_id' => $this->doctor->id,
            'price' => $price, 'paid_amount' => 0, 'pay_method' => 'cash', 'pay_status' => 'unpaid', 'status' => 'waiting',
        ]);
    }

    private function pay(Booking $booking, float $amount): void
    {
        $this->patch("/booking/{$booking->id}/pay", ['paid_amount' => $amount, 'pay_method' => 'cash'])
            ->assertSessionHasNoErrors();
    }

    private function claims(?string $from = null, ?string $to = null): array
    {
        return app(DoctorClaimsService::class)->calculateClaims($this->doctor->id, $from, $to);
    }

    private function postedDebt(Booking $booking): float
    {
        return (float) JournalEntry::where('idempotency_key', 'like', SyncDoctorDebtAction::KEY_PREFIX.":{$booking->file_no}:%")
            ->whereNull('reversed_at')
            ->whereNull('reversal_of_id')
            ->sum('amount');
    }

    private function payOut(float $amount, ?string $from = '2026-12-01', ?string $to = '2026-12-31'): DoctorPayment
    {
        return app(RecordDoctorPaymentAction::class)->execute([
            'doctor_id' => $this->doctor->id, 'amount' => $amount, 'period_from' => $from, 'period_to' => $to,
            'paid_at' => '2026-12-25', 'method' => 'cash',
        ], capAtNetDue: true);
    }

    public function test_paying_200_of_500_after_a_write_off_leaves_300_on_the_doctor(): void
    {
        $booking = $this->book(500);

        $this->pay($booking, 0);
        $this->assertEquals(500.0, $this->claims()['doctor']['debt_balance']);
        $this->assertSame(500.0, $this->postedDebt($booking));

        $this->pay($booking, 200);
        $this->assertEquals(300.0, $this->claims()['doctor']['debt_balance']);
        $this->assertSame(300.0, $this->postedDebt($booking));
    }

    public function test_the_development_fee_does_not_raise_the_remaining_debt(): void
    {
        $service = Service::create(['name' => 'ليزر', 'dept' => 'laser', 'price' => 500, 'dev_treasury_fee' => 50]);
        $booking = $this->book(500, 'laser', $service);

        $this->pay($booking, 200);

        $this->assertEquals(300.0, $this->claims()['doctor']['debt_balance']);
        $this->assertSame(300.0, $this->postedDebt($booking));
    }

    public function test_paying_the_rest_clears_the_debt_and_its_entry(): void
    {
        $booking = $this->book(500);
        $this->pay($booking, 200);
        $this->pay($booking, 300);

        $this->assertEquals(0.0, $this->claims()['doctor']['debt_balance']);
        $this->assertSame(0.0, $this->postedDebt($booking));
        $this->assertEquals(250.0, $this->claims()['net_due']);
    }

    public function test_the_debt_is_charged_to_the_doctors_own_account(): void
    {
        $booking = $this->book(500);
        $this->pay($booking, 0);

        $entry = JournalEntry::where('idempotency_key', 'like', SyncDoctorDebtAction::KEY_PREFIX.":{$booking->file_no}:%")->sole();

        $this->assertSame($this->doctor->fresh()->payable_account_id, $entry->debit_account_id);
        $this->assertSame(Account::where('code', '4010')->value('id'), $entry->credit_account_id);
        $this->assertSame('2026-12-07', $entry->date->toDateString());
    }

    public function test_a_doctor_paid_above_the_dues_shows_as_owing_the_hospital(): void
    {
        $this->pay($this->book(1000), 1000);
        DoctorPayment::create([
            'doctor_id' => $this->doctor->id, 'amount' => 600, 'period_from' => '2026-12-01', 'period_to' => '2026-12-31',
            'paid_at' => '2026-12-20', 'method' => 'cash',
        ]);

        $this->assertEquals(-100.0, $this->claims('2026-12-01', '2026-12-31')['net_due']);

        $this->get('/dr-claims?from=2026-12-01&to=2026-12-31')
            ->assertInertia(fn ($page) => $page->where('summaries.0.net_due', -100));
    }

    public function test_a_payout_above_the_dues_is_refused(): void
    {
        $this->pay($this->book(1000), 1000);

        try {
            $this->payOut(500.01);
            $this->fail('The payout should have been refused.');
        } catch (ValidationException) {
            $this->assertSame(0, DoctorPayment::count());
        }

        $this->assertEquals(500.0, (float) $this->payOut(500)->amount);
    }

    public function test_debt_from_another_period_lowers_what_may_be_paid(): void
    {
        $this->pay($this->book(300, date: '2026-11-10'), 0);
        $this->pay($this->book(1000), 1000);

        $this->getJson("/dr-claims/net-due?doctor_id={$this->doctor->id}&from=2026-12-01&to=2026-12-31")
            ->assertOk()
            ->assertJson(['net_due' => 500, 'overall_net_due' => 200, 'payable' => 200]);

        $this->expectException(ValidationException::class);
        $this->payOut(300);
    }

    public function test_a_period_paid_out_under_the_former_rule_keeps_its_figures(): void
    {
        Setting::updateOrCreate(['key' => DoctorClaimsService::PARTIAL_DEBT_START_SETTING], ['value' => '2026-12-15 00:00:00', 'group' => 'accounting']);
        $booking = $this->book(500);

        $this->travelTo('2026-12-10');
        DoctorPayment::create([
            'doctor_id' => $this->doctor->id, 'amount' => 100, 'period_from' => '2026-12-01', 'period_to' => '2026-12-09',
            'paid_at' => '2026-12-10', 'method' => 'cash',
        ]);
        $booking->update(['paid_amount' => 200, 'pay_status' => 'partial']);
        $this->travelTo('2026-12-25');

        $this->assertEquals(0.0, $this->claims('2026-12-01', '2026-12-09')['doctor']['debt_balance']);
    }
}
