<?php

namespace Tests\Feature\Doctor;

use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Modules\Booking\Actions\CancelBookingAction;
use Modules\Booking\Models\Booking;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Services\DoctorClaimsService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A cash booking the patient paid nothing for is debt on its doctor. The debt
 * is computed from the booking, so a booking that is cancelled or deleted
 * takes its debt with it — nothing is left behind to release.
 */
class DebtReleasedWhenBookingCancelledTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Doctor $doctor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AccountsSeeder::class);

        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        foreach (['booking.create', 'booking.edit', 'booking.delete', 'booking.pay'] as $name) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
        }

        $this->user = User::factory()->create();
        $this->user->assignRole($role);

        $this->doctor = Doctor::create(['name' => 'د. أحمد', 'fee_type' => 'percentage', 'fee_value' => 50]);
    }

    private function writtenOffBooking(): Booking
    {
        $this->actingAs($this->user)->post('/booking', [
            'patient_name' => 'محمد علي', 'dept' => 'clinic', 'eye_side' => 'OD', 'visit_date' => '2026-12-08',
            'doctor_id' => $this->doctor->id, 'price' => 500, 'discount' => 0, 'ins_amount' => 0,
            'paid_amount' => 0, 'pay_method' => 'cash', 'pay_status' => 'unpaid', 'status' => 'waiting',
        ])->assertSessionHasNoErrors();

        $booking = Booking::latest('created_at')->firstOrFail();

        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", [
            'paid_amount' => 0, 'pay_method' => 'cash',
        ])->assertSessionHasNoErrors();

        $this->assertGreaterThan(0, $this->doctorDebt());

        return $booking;
    }

    private function doctorDebt(): float
    {
        return (float) app(DoctorClaimsService::class)
            ->calculateClaims($this->doctor->id, null, null)['doctor']['debt_balance'];
    }

    public function test_cancelling_from_the_status_menu_clears_the_debt(): void
    {
        $booking = $this->writtenOffBooking();

        $this->actingAs($this->user)
            ->patch("/booking/{$booking->id}/status", ['status' => 'cancelled', 'cancel_reason' => 'لم يحضر'])
            ->assertSessionHasNoErrors();

        $this->assertSame('cancelled', (string) $booking->fresh()->status);
        $this->assertEquals(0, $this->doctorDebt());
    }

    public function test_the_cancel_action_still_refuses_a_written_off_booking(): void
    {
        $booking = $this->writtenOffBooking();

        $this->expectException(ValidationException::class);

        app(CancelBookingAction::class)->execute($booking->id, 'لم يحضر');
    }

    public function test_moving_the_booking_to_another_doctor_moves_the_debt(): void
    {
        $booking = $this->writtenOffBooking();
        $other = Doctor::create(['name' => 'د. سامي', 'fee_type' => 'percentage', 'fee_value' => 50]);

        $booking->update(['doctor_id' => $other->id]);

        $this->assertEquals(0, $this->doctorDebt());
        $this->assertGreaterThan(0, (float) app(DoctorClaimsService::class)
            ->calculateClaims($other->id, null, null)['doctor']['debt_balance']);
    }

    public function test_deleting_the_booking_clears_the_debt(): void
    {
        $booking = $this->writtenOffBooking();

        $this->actingAs($this->user)->delete("/booking/{$booking->id}")->assertSessionHasNoErrors();

        $this->assertEquals(0, $this->doctorDebt());
    }

    public function test_nothing_is_stored_for_the_debt(): void
    {
        $this->writtenOffBooking();

        $this->assertDatabaseCount('doctor_debt_settlements', 0);
        $this->assertEquals(0, (float) $this->doctor->fresh()->doctor_debt_balance);
    }
}
