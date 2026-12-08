<?php

namespace Tests\Feature\Doctor;

use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\JournalEntry;
use Modules\Booking\Actions\CancelBookingAction;
use Modules\Booking\Models\Booking;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Models\DoctorDebtSettlement;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * An unpaid cash booking books its cost as debt on its doctor. A booking that
 * is cancelled or deleted is no loss to the doctor, so that debt goes too.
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

        foreach (['booking.create', 'booking.edit', 'booking.delete'] as $name) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
        }

        $this->user = User::factory()->create();
        $this->user->assignRole($role);

        $this->doctor = Doctor::create(['name' => 'د. أحمد', 'fee_type' => 'percentage', 'fee_value' => 50]);
    }

    private function unpaidBookingWithDebt(): Booking
    {
        $this->actingAs($this->user)->post('/booking', [
            'patient_name' => 'محمد علي', 'dept' => 'clinic', 'eye_side' => 'OD', 'visit_date' => '2026-12-08',
            'doctor_id' => $this->doctor->id, 'price' => 500, 'discount' => 0, 'ins_amount' => 0,
            'paid_amount' => 0, 'pay_method' => 'cash', 'pay_status' => 'unpaid', 'status' => 'waiting',
        ])->assertSessionHasNoErrors();

        $booking = Booking::latest('created_at')->firstOrFail();
        $this->assertGreaterThan(0, (float) $this->doctor->fresh()->doctor_debt_balance);

        return $booking;
    }

    private function liveDebtEntries(): float
    {
        return round((float) JournalEntry::where('source', JournalSource::DOCTOR_SHIFT->value)
            ->where('idempotency_key', 'like', 'doctor_debt:%')
            ->whereNull('reversed_at')
            ->whereNull('reversal_of_id')
            ->sum('amount'), 2);
    }

    private function assertDoctorOwesNothing(): void
    {
        $this->assertEquals(0, (float) $this->doctor->fresh()->doctor_debt_balance);
        $this->assertSame(0, DoctorDebtSettlement::where('type', 'incurred')->count());
        $this->assertEquals(0, $this->liveDebtEntries());
    }

    public function test_cancelling_from_the_status_menu_releases_the_debt(): void
    {
        $booking = $this->unpaidBookingWithDebt();

        $this->actingAs($this->user)
            ->patch("/booking/{$booking->id}/status", ['status' => 'cancelled', 'cancel_reason' => 'لم يحضر'])
            ->assertSessionHasNoErrors();

        $this->assertSame('cancelled', (string) $booking->fresh()->status);
        $this->assertDoctorOwesNothing();
    }

    public function test_the_cancel_action_releases_the_debt(): void
    {
        $booking = $this->unpaidBookingWithDebt();

        app(CancelBookingAction::class)->execute($booking->id, 'لم يحضر');

        $this->assertDoctorOwesNothing();
    }

    public function test_deleting_the_booking_releases_the_debt(): void
    {
        $booking = $this->unpaidBookingWithDebt();

        $this->actingAs($this->user)->delete("/booking/{$booking->id}")->assertSessionHasNoErrors();

        $this->assertDoctorOwesNothing();
    }

    public function test_the_repair_releases_debt_left_on_cancelled_bookings(): void
    {
        $booking = $this->unpaidBookingWithDebt();
        DB::table('bookings')->where('id', $booking->id)->update(['status' => 'cancelled']);

        $this->artisan('bookings:resync-accounting', ['--dry-run' => true])
            ->expectsOutputToContain($booking->file_no)
            ->assertSuccessful();
        $this->assertGreaterThan(0, (float) $this->doctor->fresh()->doctor_debt_balance);

        $this->artisan('bookings:resync-accounting')->assertSuccessful();

        $this->assertDoctorOwesNothing();
    }

    public function test_the_repair_releases_debt_left_by_deleted_bookings(): void
    {
        $booking = $this->unpaidBookingWithDebt();
        DB::table('bookings')->where('id', $booking->id)->delete();

        $this->artisan('bookings:resync-accounting', ['--dry-run' => true])
            ->expectsOutputToContain($this->doctor->name)
            ->assertSuccessful();
        $this->assertGreaterThan(0, (float) $this->doctor->fresh()->doctor_debt_balance);

        $this->artisan('bookings:resync-accounting')->assertSuccessful();
        $this->artisan('bookings:resync-accounting')->assertSuccessful();

        $this->assertDoctorOwesNothing();
    }
}
