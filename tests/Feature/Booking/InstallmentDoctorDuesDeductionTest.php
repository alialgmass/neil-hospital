<?php

namespace Tests\Feature\Booking;

use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\JournalEntry;
use Modules\Booking\Models\Booking;
use Modules\Booking\Models\Service;
use Modules\Doctor\Models\Doctor;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The hospital's fixed cut (center revenue) is deducted once per booking from
 * the doctor's share (the development-fund fee never is — it comes out of
 * the center's revenue). When a booking is
 * collected in instalments, the deduction must apply to the cumulative paid
 * amount — not only to the first instalment, which used to leave the cut
 * unrecovered whenever the first instalment was smaller than it (or when the
 * first instalment was taken at booking creation).
 */
class InstallmentDoctorDuesDeductionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Doctor $doctor;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AccountsSeeder::class);

        $permission = Permission::firstOrCreate(['name' => 'booking.pay', 'guard_name' => 'web']);
        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $role->givePermissionTo($permission);
        $this->user = User::factory()->create();
        $this->user->assignRole($role);

        $this->doctor = Doctor::create(['name' => 'د. ليزر', 'fee_type' => 'percentage', 'fee_value' => 40]);

        $this->service = Service::create([
            'name' => 'ليزر أرجون', 'dept' => 'laser', 'price' => 2000,
            'center_type' => 'fixed', 'center_val' => 1525, 'center_share' => 1525, 'dr_share' => 0,
            'dev_treasury_fee' => 50,
        ]);
    }

    private function createBooking(array $overrides = []): Booking
    {
        return Booking::create(array_merge([
            'file_no' => 'MRN-'.uniqid(),
            'patient_name' => 'محمد حسين',
            'dept' => 'laser',
            'service_id' => $this->service->id,
            'service_name' => $this->service->name,
            'doctor_id' => $this->doctor->id,
            'visit_date' => now()->toDateString(),
            'price' => 2000,
            'discount' => 0,
            'ins_amount' => 0,
            'paid_amount' => 0,
            'pay_method' => 'cash',
            'pay_status' => 'unpaid',
            'status' => 'waiting',
            'created_by' => $this->user->id,
        ], $overrides));
    }

    private function pay(Booking $booking, float $amount): void
    {
        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", [
            'paid_amount' => $amount, 'pay_method' => 'cash',
        ])->assertSessionHasNoErrors();
    }

    private function postedDoctorDues(Booking $booking): float
    {
        $entries = JournalEntry::where('reference', $booking->file_no)
            ->where('source', JournalSource::DOCTOR_SHIFT->value)
            ->where('idempotency_key', 'like', "doctor_dues:{$booking->file_no}:%")
            ->whereNull('reversed_at')
            ->whereNull('reversal_of_id')
            ->get();

        return round((float) $entries->sum('amount'), 2);
    }

    public function test_single_full_payment_deducts_center_revenue(): void
    {
        $booking = $this->createBooking();

        $this->pay($booking, 2000);

        // 2000 - 1525 center revenue = 475.
        $this->assertSame(475.0, $this->postedDoctorDues($booking));
    }

    public function test_two_instalments_deduct_center_revenue_once_overall(): void
    {
        $booking = $this->createBooking();

        $this->pay($booking, 1000);
        $this->assertSame(0.0, $this->postedDoctorDues($booking));

        $this->pay($booking->fresh(), 1000);
        $this->assertSame(475.0, $this->postedDoctorDues($booking));
    }

    public function test_first_instalment_above_the_cut_then_remainder(): void
    {
        $booking = $this->createBooking();

        $this->pay($booking, 1800);
        $this->assertSame(275.0, $this->postedDoctorDues($booking));

        $this->pay($booking->fresh(), 200);
        $this->assertSame(475.0, $this->postedDoctorDues($booking));
    }

    public function test_partial_payment_at_creation_then_remainder_on_pay_screen(): void
    {
        $booking = $this->createBooking(['paid_amount' => 1000, 'pay_status' => 'partial']);

        $this->pay($booking, 1000);

        $this->assertSame(475.0, $this->postedDoctorDues($booking));
    }

    public function test_percentage_clinic_doctor_instalments_sum_to_the_full_share(): void
    {
        $clinicService = Service::create([
            'name' => 'كشف', 'dept' => 'clinic', 'price' => 450,
            'center_type' => 'pct', 'center_val' => 50, 'center_share' => 225, 'dr_share' => 225,
            'dev_treasury_fee' => 50,
        ]);

        $booking = $this->createBooking([
            'dept' => 'clinic', 'service_id' => $clinicService->id, 'service_name' => 'كشف', 'price' => 450,
        ]);

        $this->pay($booking, 200);
        $this->pay($booking->fresh(), 250);

        // 40% of 450 = 180.
        $this->assertSame(180.0, $this->postedDoctorDues($booking));
    }
}
