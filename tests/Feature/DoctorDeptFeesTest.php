<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Services\DoctorClaimsService;
use Tests\TestCase;

class DoctorDeptFeesTest extends TestCase
{
    use RefreshDatabase;

    public function test_doctor_stores_and_retrieves_dept_fees(): void
    {
        $doctor = Doctor::create([
            'name' => 'د. تست',
            'fee_type' => 'percentage',
            'fee_value' => 40,
            'dept_fees' => [
                'clinic' => ['fee_type' => 'percentage', 'fee_value' => 30],
                'surgery' => ['fee_type' => 'fixed', 'fee_value' => 500],
            ],
        ]);

        $this->assertDatabaseHas('doctors', ['name' => 'د. تست']);

        $fresh = Doctor::find($doctor->id);
        $this->assertIsArray($fresh->dept_fees);
        $this->assertEquals('percentage', $fresh->dept_fees['clinic']['fee_type']);
        $this->assertEquals(30, $fresh->dept_fees['clinic']['fee_value']);
        $this->assertEquals('fixed', $fresh->dept_fees['surgery']['fee_type']);
        $this->assertEquals(500, $fresh->dept_fees['surgery']['fee_value']);
    }

    public function test_doctor_with_no_dept_fees_is_null(): void
    {
        $doctor = Doctor::create([
            'name' => 'د. آخر',
            'fee_type' => 'percentage',
            'fee_value' => 50,
        ]);

        $this->assertNull($doctor->fresh()->dept_fees);
    }

    public function test_claims_service_uses_dept_fee_override_for_percentage(): void
    {
        $doctor = Doctor::create([
            'name' => 'د. محمد',
            'fee_type' => 'percentage',
            'fee_value' => 40,
            'dept_fees' => [
                'clinic' => ['fee_type' => 'percentage', 'fee_value' => 25],
            ],
        ]);

        // Simulate a clinic booking
        $bookingId = Str::ulid()->toString();
        DB::table('bookings')->insert([
            'id' => $bookingId,
            'doctor_id' => $doctor->id,
            'patient_name' => 'مريض تست',
            'file_no' => 'T001',
            'dept' => 'clinic',
            'service_name' => 'كشف عام',
            'price' => 1000,
            'paid_amount' => 1000,
            'ins_amount' => 0,
            'pay_status' => 'paid',
            'visit_date' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $service = app(DoctorClaimsService::class);
        $result = $service->calculateClaims($doctor->id, now()->subDay()->toDateString(), now()->addDay()->toDateString());

        // 25% of 1000 = 250 (uses dept_fee override, not global 40%)
        $this->assertEquals(250.0, $result['total_claims']);
    }

    public function test_clinic_override_of_zero_gives_no_dues_even_with_a_global_fee(): void
    {
        $doctor = Doctor::create([
            'name' => 'د. صفر عيادة',
            'fee_type' => 'percentage',
            'fee_value' => 40,
            'dept_fees' => ['clinic' => ['fee_type' => 'percentage', 'fee_value' => 0]],
        ]);

        $this->assertEquals(0.0, $this->clinicClaims($doctor, 1000));
    }

    public function test_clinic_fixed_override_gives_exactly_that_amount(): void
    {
        $doctor = Doctor::create([
            'name' => 'د. ثابت عيادة',
            'fee_type' => 'percentage',
            'fee_value' => 40,
            'dept_fees' => ['clinic' => ['fee_type' => 'fixed', 'fee_value' => 150]],
        ]);

        $this->assertEquals(150.0, $this->clinicClaims($doctor, 1000));
    }

    public function test_clinic_override_saved_in_the_legacy_type_value_shape_is_applied(): void
    {
        $doctor = Doctor::create([
            'name' => 'د. قديم',
            'fee_type' => 'percentage',
            'fee_value' => 40,
            'dept_fees' => ['clinic' => ['type' => 'percentage', 'value' => 20]],
        ]);

        $this->assertEquals(200.0, $this->clinicClaims($doctor, 1000));
    }

    public function test_clinic_without_override_and_a_zero_global_fee_gives_no_dues(): void
    {
        $doctor = Doctor::create(['name' => 'د. بدون أتعاب', 'fee_type' => 'percentage', 'fee_value' => 0]);

        $this->assertEquals(0.0, $this->clinicClaims($doctor, 1000));
    }

    public function test_migration_rewrites_legacy_dept_fees_keys(): void
    {
        $doctor = Doctor::create([
            'name' => 'د. ترحيل',
            'fee_type' => 'percentage',
            'fee_value' => 40,
            'dept_fees' => [
                'clinic' => ['type' => 'percentage', 'value' => 0],
                'labs' => ['fee_type' => 'percentage', 'fee_value' => 25],
            ],
        ]);

        (require database_path('migrations/2026_12_20_065632_normalize_doctor_dept_fees_keys.php'))->up();

        $this->assertSame([
            'clinic' => ['fee_type' => 'percentage', 'fee_value' => 0],
            'labs' => ['fee_type' => 'percentage', 'fee_value' => 25],
        ], $doctor->fresh()->dept_fees);
    }

    /** Total claims for one paid cash clinic booking at $price. */
    private function clinicClaims(Doctor $doctor, float $price): float
    {
        DB::table('bookings')->insert([
            'id' => Str::ulid()->toString(),
            'doctor_id' => $doctor->id,
            'patient_name' => 'مريض عيادة',
            'file_no' => 'C-'.Str::random(6),
            'dept' => 'clinic',
            'service_name' => 'كشف',
            'price' => $price,
            'paid_amount' => $price,
            'ins_amount' => 0,
            'pay_status' => 'paid',
            'visit_date' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $result = app(DoctorClaimsService::class)
            ->calculateClaims($doctor->id, now()->subDay()->toDateString(), now()->addDay()->toDateString());

        return (float) $result['total_claims'];
    }

    public function test_claims_service_falls_back_to_global_fee_when_no_dept_override(): void
    {
        $doctor = Doctor::create([
            'name' => 'د. سارة',
            'fee_type' => 'percentage',
            'fee_value' => 40,
            'dept_fees' => [
                'clinic' => ['fee_type' => 'percentage', 'fee_value' => 30],
            ],
        ]);

        $bookingId = Str::ulid()->toString();
        DB::table('bookings')->insert([
            'id' => $bookingId,
            'doctor_id' => $doctor->id,
            'patient_name' => 'مريض تست 2',
            'file_no' => 'T002',
            'dept' => 'labs',
            'service_name' => 'تحليل',
            'price' => 1000,
            'paid_amount' => 1000,
            'ins_amount' => 0,
            'pay_status' => 'paid',
            'visit_date' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $service = app(DoctorClaimsService::class);
        $result = $service->calculateClaims($doctor->id, now()->subDay()->toDateString(), now()->addDay()->toDateString());

        // No labs override → global 40% of 1000 = 400
        $this->assertEquals(400.0, $result['total_claims']);
    }

    /**
     * Business rule: Surgery/Lasik/Laser/Pentacam each have their own
     * dedicated fee strategy (supply-cost deduction, insurance fixed fee,
     * fixed hospital revenue, or — for Pentacam — always zero), so a
     * per-department fee override never applies to them even if legacy
     * data still has one set — the doctor's global fee_type/fee_value (or
     * the department's own strategy) is used instead.
     */
    public function test_dept_fee_override_is_ignored_for_laser(): void
    {
        $doctor = Doctor::create([
            'name' => 'د. ليزر',
            'fee_type' => 'percentage',
            'fee_value' => 40,
            'dept_fees' => [
                'laser' => ['fee_type' => 'percentage', 'fee_value' => 25],
            ],
        ]);

        $bookingId = Str::ulid()->toString();
        DB::table('bookings')->insert([
            'id' => $bookingId,
            'doctor_id' => $doctor->id,
            'patient_name' => 'مريض ليزر',
            'file_no' => 'T005',
            'dept' => 'laser',
            'service_name' => 'ليزر علاجي',
            'price' => 1000,
            'paid_amount' => 1000,
            'ins_amount' => 0,
            'pay_status' => 'paid',
            'visit_date' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $result = app(DoctorClaimsService::class)
            ->calculateClaims($doctor->id, now()->subDay()->toDateString(), now()->addDay()->toDateString());

        // The laser override (25%) is ignored — global 40% of 1000 = 400.
        $this->assertEquals(400.0, $result['total_claims']);
    }

    public function test_insurance_paid_surgery_uses_fixed_service_fee_not_supply_deduction(): void
    {
        // Regression test: an unreachable match arm in computeDrShare() meant
        // insurance-paid surgery/lasik bookings were always treated as
        // ordinary surgery cases (paid − supply_total) instead of using the
        // doctor's fixed fee for the service — now sourced exclusively from
        // the Doctors module (doctor_service pivot fee, falling back to the
        // service's default_dr_fee), never from the service's price/center
        // split (see DoctorShareLookup::doctorFixedFee()).
        $doctor = Doctor::create(['name' => 'د. جراح تأمين', 'fee_type' => 'percentage', 'fee_value' => 50]);

        $serviceId = Str::ulid()->toString();
        DB::table('services')->insert([
            'id' => $serviceId,
            'name' => 'استئصال المياه البيضاء',
            'dept' => 'surgery',
            'price' => 2000,
            'ins_price' => 2000,
            'center_type' => 'fixed',
            'center_val' => 500,
            'center_share' => 500,
            'default_dr_fee' => 800,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $bookingId = Str::ulid()->toString();
        DB::table('bookings')->insert([
            'id' => $bookingId,
            'doctor_id' => $doctor->id,
            'patient_name' => 'مريض تأمين',
            'file_no' => 'T003',
            'dept' => 'surgery',
            'service_id' => $serviceId,
            'service_name' => 'استئصال المياه البيضاء',
            'pay_method' => 'insurance',
            'price' => 2000,
            'paid_amount' => 0,
            'ins_amount' => 2000,
            'pay_status' => 'paid',
            'visit_date' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('surgeries')->insert([
            'id' => Str::ulid()->toString(),
            'booking_id' => $bookingId,
            'dept' => 'surgery',
            'status' => 'completed',
            'supply_total' => 1500,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $service = app(DoctorClaimsService::class);
        $result = $service->calculateClaims($doctor->id, now()->subDay()->toDateString(), now()->addDay()->toDateString());

        // Fixed default_dr_fee (800) from the Doctors module, not paid(0) − supply_total(1500).
        $this->assertEquals(800.0, $result['total_claims']);
    }

    public function test_insurance_paid_surgery_prefers_the_doctors_own_per_service_fee_over_the_default(): void
    {
        $doctor = Doctor::create(['name' => 'د. جراح خاص', 'fee_type' => 'percentage', 'fee_value' => 50]);

        $serviceId = Str::ulid()->toString();
        DB::table('services')->insert([
            'id' => $serviceId,
            'name' => 'استئصال المياه البيضاء',
            'dept' => 'surgery',
            'price' => 2000,
            'ins_price' => 2000,
            'center_type' => 'fixed',
            'center_val' => 500,
            'center_share' => 500,
            'default_dr_fee' => 800,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // The doctor's own per-service rate overrides the service's default.
        $doctor->syncServiceFees([['service_id' => $serviceId, 'fee' => 950]]);

        $bookingId = Str::ulid()->toString();
        DB::table('bookings')->insert([
            'id' => $bookingId,
            'doctor_id' => $doctor->id,
            'patient_name' => 'مريض تأمين',
            'file_no' => 'T004',
            'dept' => 'surgery',
            'service_id' => $serviceId,
            'service_name' => 'استئصال المياه البيضاء',
            'pay_method' => 'insurance',
            'price' => 2000,
            'paid_amount' => 0,
            'ins_amount' => 2000,
            'pay_status' => 'paid',
            'visit_date' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $result = app(DoctorClaimsService::class)
            ->calculateClaims($doctor->id, now()->subDay()->toDateString(), now()->addDay()->toDateString());

        $this->assertEquals(950.0, $result['total_claims']);
    }
}
