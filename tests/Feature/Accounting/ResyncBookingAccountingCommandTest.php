<?php

namespace Tests\Feature\Accounting;

use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Models\JournalEntry;
use Modules\Booking\Models\Booking;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Services\DoctorClaimsService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ResyncBookingAccountingCommandTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Doctor $doctor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AccountsSeeder::class);

        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        foreach (['booking.create', 'booking.pay'] as $name) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
        }

        $this->user = User::factory()->create();
        $this->user->assignRole($role);

        $this->doctor = Doctor::create(['name' => 'د. أحمد', 'fee_type' => 'percentage', 'fee_value' => 50]);
    }

    private function book(float $price = 500): Booking
    {
        $this->actingAs($this->user)->post('/booking', [
            'patient_name' => 'محمد علي', 'dept' => 'clinic', 'eye_side' => 'OD', 'visit_date' => '2026-12-01',
            'doctor_id' => $this->doctor->id, 'price' => $price, 'discount' => 0, 'ins_amount' => 0,
            'paid_amount' => 0, 'pay_method' => 'cash', 'pay_status' => 'unpaid', 'status' => 'waiting',
        ])->assertSessionHasNoErrors();

        return Booking::latest('created_at')->firstOrFail();
    }

    /** A booking paid in full, then re-priced the old way: only the row changed. */
    private function paidBookingRepricedWithoutTheLedger(): Booking
    {
        $booking = $this->book();
        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", ['paid_amount' => 500, 'pay_method' => 'cash'])->assertRedirect();

        $booking->update(['price' => 800, 'paid_amount' => 800]);

        return $booking->fresh();
    }

    private function liveRevenue(Booking $booking): float
    {
        return round((float) JournalEntry::where('reference', $booking->file_no)
            ->whereIn('source', [JournalSource::BOOKING->value, JournalSource::AUTO_BOOKING->value])
            ->where('idempotency_key', 'not like', 'development_fee%')
            ->whereNull('reversed_at')
            ->sum('amount'), 2);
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

    public function test_a_dry_run_lists_the_drift_and_writes_nothing(): void
    {
        $booking = $this->paidBookingRepricedWithoutTheLedger();
        $entries = JournalEntry::count();

        $this->artisan('bookings:resync-accounting', ['--dry-run' => true])
            ->expectsOutputToContain($booking->file_no)
            ->assertSuccessful();

        $this->assertSame($entries, JournalEntry::count());
        $this->assertEquals(500, $this->liveRevenue($booking));
    }

    public function test_it_aligns_revenue_and_doctor_dues_with_the_booking(): void
    {
        $booking = $this->paidBookingRepricedWithoutTheLedger();

        $this->artisan('bookings:resync-accounting')->assertSuccessful();

        $this->assertEquals(800, $this->liveRevenue($booking));
        $this->assertEquals(400, $this->liveDues($booking));
    }

    public function test_it_realigns_the_debt_of_a_written_off_booking(): void
    {
        $booking = $this->book();
        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", ['paid_amount' => 0, 'pay_method' => 'cash'])->assertRedirect();
        // Repriced behind the observer's back.
        Booking::withoutEvents(fn () => $booking->fresh()->update(['price' => 900]));

        $this->artisan('bookings:resync-accounting')->assertSuccessful();

        $debt = app(DoctorClaimsService::class)->uncollectedCost($booking->fresh());
        $this->assertEquals($debt, (float) JournalEntry::where('reference', $booking->file_no)
            ->where('source', 'doctor_payment')
            ->whereNull('reversed_at')
            ->whereNull('reversal_of_id')
            ->sum('amount'));
        $this->assertEquals(
            $debt,
            app(DoctorClaimsService::class)->calculateClaims($this->doctor->id, null, null)['doctor']['debt_balance'],
        );
    }

    public function test_running_it_twice_posts_nothing_more(): void
    {
        $this->paidBookingRepricedWithoutTheLedger();
        $this->artisan('bookings:resync-accounting')->assertSuccessful();
        $entries = JournalEntry::count();

        $this->artisan('bookings:resync-accounting')->assertSuccessful();

        $this->assertSame($entries, JournalEntry::count());
    }

    public function test_a_paid_booking_off_its_net_due_is_reported_but_not_recollected(): void
    {
        $booking = $this->book();
        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", ['paid_amount' => 500, 'pay_method' => 'cash'])->assertRedirect();
        $booking->update(['price' => 800]);

        $this->artisan('bookings:resync-accounting')
            ->expectsOutputToContain('للمراجعة اليدوية')
            ->assertSuccessful();

        $this->assertEquals(500, (float) $booking->fresh()->paid_amount);
        $this->assertEquals(500, $this->liveRevenue($booking));
    }
}
