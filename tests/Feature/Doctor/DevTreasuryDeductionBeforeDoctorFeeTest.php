<?php

namespace Tests\Feature\Doctor;

use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Booking\Models\Booking;
use Modules\Booking\Models\Service;
use Modules\Doctor\Models\Doctor;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Business rule (accounting review, Nov 2026): رسوم صندوق التطوير تُقتطع من
 * إيراد المركز، ولا تُخصم من مستحق الطبيب. Price 1000, dev fee 50 → the
 * doctor's share is computed on the full 1000; the department revenue is
 * 950 and the 50 sits in 2080 (أمانات — صندوق التطوير).
 */
class DevTreasuryDeductionBeforeDoctorFeeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Doctor $doctor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AccountsSeeder::class);

        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        foreach (['booking.create', 'booking.pay'] as $p) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']));
        }
        $this->user = User::factory()->create();
        $this->user->assignRole($role);

        $this->doctor = Doctor::create([
            'name' => 'د. أحمد',
            'fee_type' => 'percentage',
            'fee_value' => 40,
        ]);
    }

    private function createBooking(Service $service, array $overrides = []): Booking
    {
        return Booking::create(array_merge([
            'file_no' => 'MRN-'.uniqid(),
            'patient_name' => 'مريض',
            'dept' => 'clinic',
            'doctor_id' => $this->doctor->id,
            'visit_date' => '2026-04-20',
            'service_id' => $service->id,
            'service_name' => $service->name,
            'price' => 0,
            'discount' => 0,
            'ins_amount' => 0,
            'paid_amount' => 0,
            'pay_method' => 'cash',
            'pay_status' => 'unpaid',
            'status' => 'waiting',
            'created_by' => $this->user->id,
        ], $overrides));
    }

    public function test_doctor_percentage_fee_is_computed_on_the_full_price(): void
    {
        $service = Service::create([
            'name' => 'كشف عام', 'dept' => 'clinic', 'price' => 1000,
            'center_type' => 'pct', 'center_val' => 40, 'center_share' => 400, 'dr_share' => 600,
            'dev_treasury_fee' => 50,
        ]);
        $booking = $this->createBooking($service);

        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", [
            'price' => 1000, 'paid_amount' => 1000, 'pay_method' => 'cash',
        ])->assertRedirect();

        // 40% of the full 1000 — the fund never comes out of the doctor's share.
        $entry = JournalEntry::where('reference', $booking->file_no)
            ->where('idempotency_key', "doctor_dues:{$booking->file_no}:1000")
            ->sole();

        $this->assertEquals(400.0, (float) $entry->amount);

        // The fund's cash moves to its own till: Dr 1011 / Cr 1010 50.
        $devEntry = JournalEntry::where('idempotency_key', "development_fee:{$booking->file_no}")->sole();
        $this->assertEquals(50.0, (float) $devEntry->amount);

        // ...and its share is carved out of the department revenue: Dr 4010 / Cr 2080 50.
        $fundShare = JournalEntry::where('idempotency_key', "development_fee_revenue:{$booking->file_no}")->sole();
        $this->assertSame(Account::where('code', '4010')->value('id'), $fundShare->debit_account_id);
        $this->assertSame(Account::where('code', '2080')->value('id'), $fundShare->credit_account_id);
        $this->assertEquals(50.0, (float) $fundShare->amount);
    }

    public function test_fixed_doctor_fee_is_unaffected_by_dev_fee(): void
    {
        $service = Service::create([
            'name' => 'عملية بسيطة', 'dept' => 'clinic', 'price' => 1000,
            'center_type' => 'fixed', 'center_val' => 200, 'center_share' => 200, 'dr_share' => 800,
            'dev_treasury_fee' => 50,
        ]);
        $doctor = Doctor::create(['name' => 'د. ثابت', 'fee_type' => 'fixed', 'fee_value' => 300]);
        $booking = $this->createBooking($service, ['doctor_id' => $doctor->id]);

        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", [
            'price' => 1000, 'paid_amount' => 1000, 'pay_method' => 'cash',
        ])->assertRedirect();

        $entry = JournalEntry::where('reference', $booking->file_no)
            ->where('idempotency_key', "doctor_dues:{$booking->file_no}:1000")
            ->sole();

        // Fixed fee amount is untouched by the dev-treasury deduction.
        $this->assertEquals(300.0, (float) $entry->amount);
    }

    public function test_installments_never_deduct_the_dev_fee_from_the_doctor(): void
    {
        $service = Service::create([
            'name' => 'كشف بالتقسيط', 'dept' => 'clinic', 'price' => 1000,
            'center_type' => 'pct', 'center_val' => 40, 'center_share' => 400, 'dr_share' => 600,
            'dev_treasury_fee' => 50,
        ]);
        $booking = $this->createBooking($service);

        // First installment: 400 paid → 40% = 160.
        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", [
            'price' => 1000, 'paid_amount' => 400, 'pay_method' => 'cash',
        ])->assertRedirect();

        $first = JournalEntry::where('idempotency_key', "doctor_dues:{$booking->file_no}:400")->sole();
        $this->assertEquals(160.0, (float) $first->amount);

        // Second installment: 600 paid → 40% of 600 = 240.
        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", [
            'price' => 1000, 'paid_amount' => 600, 'pay_method' => 'cash',
        ])->assertRedirect();

        $second = JournalEntry::where('idempotency_key', "doctor_dues:{$booking->file_no}:1000")->sole();
        $this->assertEquals(240.0, (float) $second->amount);

        // The fund is still split out exactly once, and the second payment's
        // revenue is posted in full (the fund's entries are not revenue).
        $this->assertSame(1, JournalEntry::where('idempotency_key', "development_fee:{$booking->file_no}")->count());
        $this->assertSame(1, JournalEntry::where('idempotency_key', "development_fee_revenue:{$booking->file_no}")->count());

        $revenueId = Account::where('code', '4010')->value('id');
        $credited = (float) JournalEntry::where('credit_account_id', $revenueId)->sum('amount');
        $debited = (float) JournalEntry::where('debit_account_id', $revenueId)->sum('amount');
        $this->assertEquals(950.0, $credited - $debited);
    }
}
