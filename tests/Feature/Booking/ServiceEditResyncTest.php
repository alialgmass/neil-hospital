<?php

namespace Tests\Feature\Booking;

use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Booking\Models\Booking;
use Modules\Booking\Models\Service;
use Modules\Doctor\Models\Doctor;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Editing a service re-aligns what its bookings already posted: the doctor's
 * dues, the development-fund entries and the revenue account.
 */
class ServiceEditResyncTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Doctor $doctor;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AccountsSeeder::class);

        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        foreach (['booking.create', 'booking.pay', 'booking.edit', 'booking.edit_prices', 'services.view', 'services.write'] as $name) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
        }

        $this->user = User::factory()->create();
        $this->user->assignRole($role);

        $this->doctor = Doctor::create(['name' => 'د. أحمد', 'fee_type' => 'percentage', 'fee_value' => 50]);
        $this->service = Service::create([
            'name' => 'كشف', 'dept' => 'clinic', 'price' => 500, 'dev_treasury_fee' => 50,
            'center_type' => 'pct', 'center_val' => 0,
        ]);
    }

    private function paidBooking(): Booking
    {
        $this->actingAs($this->user)->post('/booking', [
            'patient_name' => 'محمد علي', 'dept' => 'clinic', 'eye_side' => 'OD', 'visit_date' => '2026-12-07',
            'doctor_id' => $this->doctor->id, 'service_id' => $this->service->id, 'service_name' => $this->service->name,
            'price' => 500, 'discount' => 0, 'ins_amount' => 0,
            'paid_amount' => 0, 'pay_method' => 'cash', 'pay_status' => 'unpaid', 'status' => 'waiting',
        ])->assertSessionHasNoErrors();

        $booking = Booking::latest('created_at')->firstOrFail();

        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", [
            'paid_amount' => 500, 'pay_method' => 'cash',
        ])->assertRedirect();

        return $booking->fresh();
    }

    /** @param  array<string, mixed>  $overrides */
    private function editService(array $overrides): void
    {
        $this->actingAs($this->user)->put("/services/{$this->service->id}", array_merge([
            'name' => 'كشف', 'dept' => 'clinic', 'price' => 500, 'dev_treasury_fee' => 50,
            'center_type' => 'pct', 'center_val' => 0,
        ], $overrides))->assertSessionHasNoErrors();
    }

    private function liveDues(Booking $booking): float
    {
        return round((float) JournalEntry::where('reference', $booking->file_no)
            ->where('source', JournalSource::DOCTOR_SHIFT->value)
            ->where('idempotency_key', 'like', 'doctor_dues:%')
            ->whereNull('reversed_at')
            ->whereNull('reversal_of_id')
            ->sum('amount'), 2);
    }

    private function liveFund(Booking $booking, string $prefix): float
    {
        return round((float) JournalEntry::where('idempotency_key', 'like', "{$prefix}:{$booking->file_no}%")
            ->whereNull('reversed_at')
            ->sum('amount'), 2);
    }

    private function balance(string $code): float
    {
        return (float) Account::where('code', $code)->value('balance');
    }

    public function test_changing_the_dev_fee_reposts_the_fund_entries_and_the_doctors_dues(): void
    {
        $booking = $this->paidBooking();
        $this->assertEquals(225, $this->liveDues($booking));   // (500 − 50) × 50%
        $this->assertEquals(50, $this->liveFund($booking, 'development_fee'));
        $this->assertEquals(50, $this->liveFund($booking, 'development_fee_revenue'));

        $this->editService(['dev_treasury_fee' => 100]);

        $this->assertEquals(200, $this->liveDues($booking));   // (500 − 100) × 50%
        $this->assertEquals(100, $this->liveFund($booking, 'development_fee'));
        $this->assertEquals(100, $this->liveFund($booking, 'development_fee_revenue'));
        $this->assertEquals(100, $this->balance('2080'));
    }

    public function test_changing_the_revenue_account_moves_the_bookings_revenue(): void
    {
        $booking = $this->paidBooking();
        $clinicRevenue = $this->balance('4010');
        $this->assertGreaterThan(0, $clinicRevenue);

        $this->editService(['revenue_account_id' => Account::where('code', '4210')->value('id')]);

        $this->assertEquals(0, $this->balance('4010'));
        $this->assertEquals($clinicRevenue, $this->balance('4210'));
        $this->assertSame(0, JournalEntry::where('reference', $booking->file_no)
            ->where(fn ($q) => $q->where('credit_account_id', Account::where('code', '4010')->value('id'))
                ->orWhere('debit_account_id', Account::where('code', '4010')->value('id')))
            ->count());
    }

    public function test_saving_a_service_unchanged_posts_nothing(): void
    {
        $this->paidBooking();
        $entries = JournalEntry::count();

        $this->editService([]);

        $this->assertSame($entries, JournalEntry::count());
    }
}
