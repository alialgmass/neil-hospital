<?php

namespace Tests\Feature\Doctor;

use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Booking\Actions\UpdateBookingAction;
use Modules\Booking\DTOs\BookingData;
use Modules\Booking\Enums\PayMethod;
use Modules\Booking\Enums\PayStatus;
use Modules\Booking\Models\Booking;
use Modules\Booking\Models\Service;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Services\DoctorClaimsService;
use Modules\Insurance\Models\InsuranceCompany;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A doctor's debt is computed from the period's cases the patient paid
 * nothing for — never stored. So a case that is still open, or that the
 * patient goes on to pay, puts no debt on the doctor and its share is earned
 * in full; debt from a *different* written-off case comes off the period
 * total, never off the paid case.
 */
class DebtReleasedWhenBookingPaidTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Doctor $doctor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AccountsSeeder::class);

        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $role->givePermissionTo(Permission::firstOrCreate(['name' => 'booking.pay', 'guard_name' => 'web']));
        $this->user = User::factory()->create();
        $this->user->assignRole($role);

        $this->doctor = Doctor::create([
            'name' => 'د. اختبار', 'fee_type' => 'fixed', 'fee_value' => 500, 'is_active' => true,
        ]);
    }

    private function makeBooking(float $price, float $paid = 0.0): Booking
    {
        $service = Service::create(['name' => 'عملية', 'dept' => 'surgery', 'price' => $price]);

        return Booking::create([
            'file_no' => 'P-RL-'.Booking::count() + 1,
            'patient_name' => 'مريض',
            'dept' => 'surgery',
            'doctor_id' => $this->doctor->id,
            'visit_date' => '2026-09-30',
            'service_id' => $service->id,
            'service_name' => $service->name,
            'eye_side' => 'OD',
            'price' => $price,
            'discount' => 0,
            'ins_amount' => 0,
            'paid_amount' => $paid,
            'pay_method' => PayMethod::Cash,
            'pay_status' => $paid > 0 ? PayStatus::Partial : PayStatus::Unpaid,
            'status' => 'confirmed',
        ]);
    }

    private function pay(Booking $booking, float $amount): void
    {
        $this->actingAs($this->user)
            ->patch(route('booking.pay', $booking->id), [
                'paid_amount' => $amount,
                'pay_method' => 'cash',
            ])
            ->assertRedirect();
    }

    private function claims(): array
    {
        return app(DoctorClaimsService::class)
            ->calculateClaims($this->doctor->id, '2026-01-01', '2026-12-31');
    }

    public function test_an_open_unpaid_booking_puts_no_debt_on_the_doctor(): void
    {
        $this->makeBooking(10000);

        $this->assertEquals(0.0, $this->claims()['doctor']['debt_balance']);
        $this->assertEquals(0.0, $this->claims()['debt_deducted']);
    }

    public function test_a_fully_paid_case_reports_no_debt_deduction(): void
    {
        $booking = $this->makeBooking(10000);

        $this->pay($booking, 10000);

        $result = $this->claims();
        $this->assertEquals(0.0, $result['debt_deducted']);
        $this->assertEquals($result['gross_claims'], $result['total_claims']);
    }

    public function test_the_doctor_still_earns_the_whole_share_on_the_paid_booking(): void
    {
        $booking = $this->makeBooking(10000);

        $this->pay($booking, 10000);

        $row = collect($this->claims()['rows'])->firstWhere('booking_id', $booking->id);

        $this->assertGreaterThan(0.0, $row['dr_share']);
        $this->assertEquals(0.0, $row['debt_incurred']);
    }

    public function test_a_partial_payment_covering_the_case_cost_carries_no_debt(): void
    {
        $booking = $this->makeBooking(10000);
        $booking->surgery()->create(['dept' => 'surgery', 'supply_total' => 3000]);

        $this->pay($booking, 4000);

        $this->assertSame(PayStatus::Partial, $booking->refresh()->pay_status);
        $this->assertEquals(0.0, $this->claims()['doctor']['debt_balance']);
    }

    public function test_debt_from_another_case_is_deducted_from_the_period_total_not_the_case(): void
    {
        $paid = $this->makeBooking(10000);
        $writtenOff = $this->makeBooking(5000);
        $writtenOff->surgery()->create(['dept' => 'surgery', 'supply_total' => 3000]);

        $this->pay($paid, 10000);
        $this->pay($writtenOff, 0);

        $result = $this->claims();
        $paidRow = collect($result['rows'])->firstWhere('booking_id', $paid->id);

        // The paid case keeps its full share; the 3,000 debt comes off the total.
        $this->assertEquals(10000.0, $paidRow['dr_share']);
        $this->assertEquals(3000.0, $result['debt_deducted']);
        $this->assertEquals(round($result['gross_claims'] - 3000, 2), $result['total_claims']);
    }

    public function test_editing_a_written_off_booking_to_insurance_clears_its_doctor_debt(): void
    {
        $booking = $this->makeBooking(10000);
        $booking->surgery()->create(['dept' => 'surgery', 'supply_total' => 1328.50]);
        $this->pay($booking, 0);
        $this->assertEquals(1328.50, $this->claims()['doctor']['debt_balance']);

        app(UpdateBookingAction::class)->execute(
            $booking->id,
            BookingData::fromArray([
                ...$booking->fresh()->toArray(),
                'visit_date' => '2026-09-30',
                'pay_method' => 'insurance',
            ]),
        );

        $this->assertEquals(0.0, $this->claims()['doctor']['debt_balance']);
    }

    public function test_zero_payment_on_a_booking_linked_to_an_insurer_incurs_no_doctor_debt(): void
    {
        $company = InsuranceCompany::create(['name' => 'شركة تأمين', 'status' => 'active']);
        $booking = $this->makeBooking(10000);
        $booking->update(['ins_company_id' => $company->id]);

        // The pay modal defaults to cash, overwriting the insurance method.
        $this->pay($booking, 0);

        $this->assertEquals(0.0, $this->claims()['doctor']['debt_balance']);
    }
}
