<?php

namespace Tests\Feature\Accounting;

use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\IncomeStatementService;
use Modules\Booking\Enums\PayMethod;
use Modules\Booking\Models\Booking;
use Modules\Booking\Models\Service;
use Modules\Doctor\Models\Doctor;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Editing a collected booking moves what it already posted. */
class BookingEditMovesLedgerTest extends TestCase
{
    use RefreshDatabase;

    private Doctor $doctor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-25');
        $this->seed(AccountsSeeder::class);

        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        foreach (['booking.create', 'booking.pay', 'booking.edit', 'booking.edit_prices'] as $permission) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }

        $user = User::factory()->create();
        $user->assignRole($role);
        $this->actingAs($user);
        $this->doctor = Doctor::create(['name' => 'د. أحمد', 'fee_type' => 'percentage', 'fee_value' => 50]);
    }

    /** @param  array<string, mixed>  $overrides */
    private function payload(array $overrides = []): array
    {
        return [
            'patient_name' => 'مريض', 'dept' => 'clinic', 'eye_side' => 'OD', 'visit_date' => '2026-12-07',
            'doctor_id' => $this->doctor->id, 'price' => 500, 'discount' => 0, 'ins_amount' => 0,
            'paid_amount' => 0, 'pay_method' => 'cash', 'pay_status' => 'unpaid', 'status' => 'waiting',
            ...$overrides,
        ];
    }

    /** @param  array<string, mixed>  $overrides */
    private function book(array $overrides = []): Booking
    {
        $this->post('/booking', $this->payload($overrides))->assertSessionHasNoErrors();

        return Booking::latest('id')->firstOrFail();
    }

    private function pay(Booking $booking, float $amount, PayMethod $method = PayMethod::Cash): void
    {
        $this->patch("/booking/{$booking->id}/pay", ['paid_amount' => $amount, 'pay_method' => $method->value])
            ->assertSessionHasNoErrors();
    }

    private function balance(string $code): float
    {
        $id = Account::where('code', $code)->value('id');

        return round((float) JournalEntry::where('debit_account_id', $id)->sum('amount')
            - (float) JournalEntry::where('credit_account_id', $id)->sum('amount'), 2);
    }

    public function test_changing_the_pay_method_moves_the_money(): void
    {
        $booking = $this->book();
        $this->pay($booking, 500);

        $this->put("/booking/{$booking->id}", $this->payload(['paid_amount' => 500, 'pay_status' => 'paid', 'pay_method' => 'card']))
            ->assertSessionHasNoErrors();

        $this->assertSame(0.0, $this->balance('1010'));
        $this->assertSame(500.0, $this->balance('1020'));
    }

    public function test_instalments_paid_by_different_methods_stay_where_they_were_paid(): void
    {
        $booking = $this->book();
        $this->pay($booking, 200);
        $this->pay($booking, 300, PayMethod::Card);
        $before = [$this->balance('1010'), $this->balance('1020')];

        $this->assertNotSame(0.0, $before[0]);
        $this->assertNotSame(0.0, $before[1]);

        $this->put("/booking/{$booking->id}", $this->payload([
            'patient_name' => 'مريض آخر', 'paid_amount' => 500, 'pay_status' => 'paid', 'pay_method' => 'card',
        ]))->assertSessionHasNoErrors();

        $this->assertSame($before, [$this->balance('1010'), $this->balance('1020')]);
    }

    public function test_changing_the_visit_date_moves_the_revenue_to_its_month(): void
    {
        $booking = $this->book();
        $this->pay($booking, 500);

        $this->put("/booking/{$booking->id}", $this->payload(['paid_amount' => 500, 'pay_status' => 'paid', 'visit_date' => '2026-11-20']))
            ->assertSessionHasNoErrors();

        $income = app(IncomeStatementService::class);
        $this->assertEquals(500.0, $income->get('2026-11-01', '2026-11-30')['totalRevenue']);
        $this->assertEquals(0.0, $income->get('2026-12-01', '2026-12-31')['totalRevenue']);
    }

    public function test_changing_the_department_moves_the_revenue_account(): void
    {
        $booking = $this->book();
        $this->pay($booking, 500);
        $this->assertSame(-500.0, $this->balance('4010'));

        $laser = Service::create(['name' => 'جلسة ليزر', 'dept' => 'laser', 'price' => 500]);
        $this->put("/booking/{$booking->id}", $this->payload([
            'dept' => 'laser', 'service_id' => $laser->id, 'service_name' => $laser->name, 'paid_amount' => 500, 'pay_status' => 'paid',
        ]))->assertSessionHasNoErrors();

        $this->assertSame(0.0, $this->balance('4010'));
        $this->assertSame(-500.0, $this->balance('4050'));
        $this->assertSame(500.0, $this->balance('1010'));
    }
}
