<?php

namespace Tests\Feature\Doctor;

use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Models\JournalEntry;
use Modules\Booking\Models\Booking;
use Modules\Booking\Models\Service;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Services\DoctorClaimsService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Business rule: حجز كاش المريض دفع فيه صفر (اتقفل من شاشة الدفع) — سعر
 * الخدمة (بعد خصم رسم خزنة التطوير) يصبح دينًا على الطبيب، يُخصم من مستحقات
 * نفس الفترة عند الصرف. الدين مش متخزن: بيتحسب من الحجوزات.
 */
class DoctorDebtOnUnpaidBookingTest extends TestCase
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
        foreach (['booking.create', 'booking.pay'] as $p) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']));
        }
        $this->user = User::factory()->create();
        $this->user->assignRole($role);

        $this->doctor = Doctor::create(['name' => 'د. مدين', 'fee_type' => 'percentage', 'fee_value' => 40]);

        $this->service = Service::create([
            'name' => 'كشف غير مدفوع', 'dept' => 'clinic', 'price' => 1000,
            'center_type' => 'pct', 'center_val' => 40, 'center_share' => 400, 'dr_share' => 600,
            'dev_treasury_fee' => 50,
        ]);
    }

    public function test_an_open_unpaid_booking_is_not_debt_until_written_off(): void
    {
        $this->actingAs($this->user)->post('/booking', [
            'patient_name' => 'مريض بلا دفع', 'dept' => 'clinic', 'eye_side' => 'OD', 'visit_date' => '2026-05-10',
            'service_id' => $this->service->id, 'service_name' => $this->service->name,
            'doctor_id' => $this->doctor->id,
            'price' => 1000, 'paid_amount' => 0,
            'pay_method' => 'cash', 'pay_status' => 'unpaid', 'status' => 'waiting',
        ])->assertRedirect();

        // Still open — it can be paid normally later, so it is no debt yet
        // and the claims report keeps computing its real share.
        $result = $this->claims();

        // 40% of (price 1000 − dev fee 50) = 380.
        $this->assertEquals(380.0, $result['rows'][0]['dr_share']);
        $this->assertEquals(0.0, $result['rows'][0]['debt_incurred']);
        $this->assertEquals(0.0, $result['doctor']['debt_balance']);

        // Closed out with nothing collected: debt = price 1000 − dev fee 50.
        $booking = Booking::latest('id')->first();
        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", [
            'paid_amount' => 0, 'pay_method' => 'cash',
        ])->assertRedirect();

        $result = $this->claims();
        $this->assertEquals(0.0, $result['rows'][0]['dr_share']);
        $this->assertEquals(950.0, $result['rows'][0]['debt_incurred']);
        $this->assertEquals(950.0, $result['doctor']['debt_balance']);
        $this->assertDatabaseCount('doctor_debt_settlements', 0);
    }

    private function claims(): array
    {
        return app(DoctorClaimsService::class)
            ->calculateClaims($this->doctor->id, '2026-01-01', '2026-12-31');
    }

    public function test_fully_paid_booking_creates_no_debt(): void
    {
        $this->actingAs($this->user)->post('/booking', [
            'patient_name' => 'مريض دافع', 'dept' => 'clinic', 'eye_side' => 'OD', 'visit_date' => '2026-05-10',
            'service_id' => $this->service->id, 'service_name' => $this->service->name,
            'doctor_id' => $this->doctor->id,
            'price' => 1000, 'paid_amount' => 1000,
            'pay_method' => 'cash', 'pay_status' => 'paid', 'status' => 'waiting',
        ])->assertRedirect();

        $this->assertEquals(0.0, $this->claims()['doctor']['debt_balance']);
    }

    public function test_the_period_debt_is_deducted_from_the_period_dues(): void
    {
        // Booking #1: written off → doctor owes 950.
        $this->actingAs($this->user)->post('/booking', [
            'patient_name' => 'مريض 1', 'dept' => 'clinic', 'eye_side' => 'OD', 'visit_date' => '2026-05-10',
            'service_id' => $this->service->id, 'service_name' => $this->service->name,
            'doctor_id' => $this->doctor->id,
            'price' => 1000, 'paid_amount' => 0,
            'pay_method' => 'cash', 'pay_status' => 'unpaid', 'status' => 'waiting',
        ])->assertRedirect();

        $this->actingAs($this->user)->patch('/booking/'.Booking::latest('id')->value('id').'/pay', [
            'paid_amount' => 0, 'pay_method' => 'cash',
        ])->assertRedirect();

        // Booking #2: fully paid cash → doctor share = 40% of (1000-50) = 380,
        // posted in full; the 950 debt comes off the period total, and what is
        // above the dues is owed to the hospital.
        $booking2 = Booking::create([
            'file_no' => 'MRN-'.uniqid(),
            'patient_name' => 'مريض 2',
            'dept' => 'clinic',
            'doctor_id' => $this->doctor->id,
            'visit_date' => '2026-05-11',
            'service_id' => $this->service->id,
            'service_name' => $this->service->name,
            'price' => 0,
            'discount' => 0,
            'ins_amount' => 0,
            'paid_amount' => 0,
            'pay_method' => 'cash',
            'pay_status' => 'unpaid',
            'status' => 'waiting',
            'created_by' => $this->user->id,
        ]);

        $this->actingAs($this->user)->patch("/booking/{$booking2->id}/pay", [
            'price' => 1000, 'paid_amount' => 1000, 'pay_method' => 'cash',
        ])->assertRedirect();

        $this->assertEquals(380.0, (float) JournalEntry::where('idempotency_key', "doctor_dues:{$booking2->file_no}:1000")->sole()->amount);

        $result = $this->claims();
        $this->assertEquals(380.0, $result['gross_claims']);
        $this->assertEquals(950.0, $result['debt_deducted']);
        $this->assertEquals(-570.0, $result['net_due']);
    }
}
