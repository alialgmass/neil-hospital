<?php

namespace Tests\Feature\Booking;

use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Enums\JournalSource;
use Modules\Accounting\Enums\TreasuryType;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Models\TreasuryEntry;
use Modules\Accounting\Services\SubledgerAccountResolver;
use Modules\Booking\Enums\PayStatus;
use Modules\Booking\Models\Booking;
use Modules\Booking\Models\Service;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Services\DoctorClaimsService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Editing a booking's amounts re-syncs its revenue and its doctor's dues —
 * whatever state the booking was in. The doctor's debt is computed from the
 * booking, so it follows every edit with nothing to re-sync.
 */
class EditPriceResyncTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Doctor $doctor;

    private Doctor $otherDoctor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AccountsSeeder::class);

        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        foreach (['booking.create', 'booking.pay', 'booking.edit', 'booking.edit_prices'] as $name) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
        }

        $this->user = User::factory()->create();
        $this->user->assignRole($role);

        $this->doctor = Doctor::create(['name' => 'د. أحمد', 'fee_type' => 'percentage', 'fee_value' => 50]);
        $this->otherDoctor = Doctor::create(['name' => 'د. سارة', 'fee_type' => 'percentage', 'fee_value' => 50]);
    }

    /** @param  array<string, mixed>  $overrides */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'patient_name' => 'محمد علي', 'dept' => 'clinic', 'eye_side' => 'OD', 'visit_date' => '2026-12-07',
            'doctor_id' => $this->doctor->id, 'price' => 500, 'discount' => 0, 'ins_amount' => 0,
            'paid_amount' => 0, 'pay_method' => 'cash', 'pay_status' => 'unpaid', 'status' => 'waiting',
        ], $overrides);
    }

    /** @param  array<string, mixed>  $overrides */
    private function book(array $overrides = []): Booking
    {
        $this->actingAs($this->user)->post('/booking', $this->payload($overrides))->assertSessionHasNoErrors();

        return Booking::latest('created_at')->firstOrFail();
    }

    /** @param  array<string, mixed>  $overrides */
    private function edit(Booking $booking, array $overrides): Booking
    {
        $this->actingAs($this->user)->put("/booking/{$booking->id}", $this->payload($overrides))->assertSessionHasNoErrors();

        return $booking->fresh();
    }

    private function pay(Booking $booking, float $amount): void
    {
        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", [
            'paid_amount' => $amount, 'pay_method' => 'cash',
        ])->assertRedirect();
    }

    private function liveRevenue(Booking $booking): float
    {
        return round((float) JournalEntry::where('reference', $booking->file_no)
            ->whereIn('source', [JournalSource::BOOKING->value, JournalSource::AUTO_BOOKING->value])
            ->where('idempotency_key', 'not like', 'development_fee%')
            ->whereNull('reversed_at')
            ->sum('amount'), 2);
    }

    private function liveDues(Booking $booking, ?Doctor $doctor = null): float
    {
        return round((float) JournalEntry::where('reference', $booking->file_no)
            ->where('source', JournalSource::DOCTOR_SHIFT->value)
            ->where('idempotency_key', 'like', 'doctor_dues:%')
            ->whereNull('reversed_at')
            ->whereNull('reversal_of_id')
            ->when($doctor, fn ($query) => $query->where('credit_account_id', app(SubledgerAccountResolver::class)->forDoctor($doctor->id)))
            ->sum('amount'), 2);
    }

    private function netTreasury(Booking $booking): float
    {
        $in = (float) TreasuryEntry::where('booking_id', $booking->id)->where('type', TreasuryType::In->value)->sum('amount');
        $out = (float) TreasuryEntry::where('booking_id', $booking->id)->where('type', TreasuryType::Out->value)->sum('amount');

        return round($in - $out, 2);
    }

    private function expectedDebt(Booking $booking): float
    {
        return app(DoctorClaimsService::class)->debtForZeroPayment($booking->fresh());
    }

    private function periodDebt(Doctor $doctor): float
    {
        return (float) app(DoctorClaimsService::class)
            ->calculateClaims($doctor->id, null, null)['doctor']['debt_balance'];
    }

    public function test_repricing_a_paid_booking_moves_the_collection_revenue_and_dues_with_it(): void
    {
        $booking = $this->book();
        $this->pay($booking, 500);

        // The form resubmits the collected amount untouched; it follows the new net.
        $booking = $this->edit($booking, ['price' => 800, 'paid_amount' => 500, 'pay_status' => 'paid']);

        $this->assertEquals(800, (float) $booking->paid_amount);
        $this->assertSame(PayStatus::Paid, $booking->pay_status);
        $this->assertEquals(800, $this->liveRevenue($booking));
        $this->assertEquals(800, $this->netTreasury($booking));
        $this->assertEquals(400, $this->liveDues($booking));
    }

    public function test_a_discount_on_a_paid_booking_refunds_and_lowers_dues(): void
    {
        $booking = $this->book();
        $this->pay($booking, 500);

        $booking = $this->edit($booking, ['discount' => 100, 'paid_amount' => 500, 'pay_status' => 'paid']);

        $this->assertEquals(400, (float) $booking->paid_amount);
        $this->assertEquals(400, $this->liveRevenue($booking));
        $this->assertEquals(200, $this->liveDues($booking));
    }

    public function test_repricing_an_open_unpaid_booking_puts_no_debt_on_the_doctor(): void
    {
        $booking = $this->book();

        $this->edit($booking, ['price' => 900]);

        $this->assertEquals(0, $this->periodDebt($this->doctor));
    }

    public function test_repricing_a_written_off_booking_restates_its_doctor_debt(): void
    {
        $booking = $this->book();
        $this->pay($booking, 0);
        $this->assertSame(PayStatus::Paid, $booking->fresh()->pay_status);

        $booking = $this->edit($booking, ['price' => 300, 'pay_status' => 'paid']);

        $this->assertSame(PayStatus::Paid, $booking->pay_status);
        $this->assertGreaterThan(0, $this->expectedDebt($booking));
        $this->assertEquals($this->expectedDebt($booking), $this->periodDebt($this->doctor));
    }

    public function test_collecting_part_of_an_unpaid_booking_through_the_edit_posts_revenue_and_dues(): void
    {
        $booking = $this->book();

        $booking = $this->edit($booking, ['paid_amount' => 200, 'pay_status' => 'partial']);

        $this->assertSame(PayStatus::Partial, $booking->pay_status);
        $this->assertEquals(200, $this->liveRevenue($booking));
        $this->assertEquals(200, $this->netTreasury($booking));
        $this->assertEquals(100, $this->liveDues($booking));
    }

    public function test_collecting_an_unpaid_booking_in_full_through_the_edit_posts_revenue_and_dues(): void
    {
        $booking = $this->book();

        $booking = $this->edit($booking, ['paid_amount' => 500, 'pay_status' => 'paid']);

        $this->assertEquals(0, $this->periodDebt($this->doctor));
        $this->assertEquals(500, $this->liveRevenue($booking));
        $this->assertEquals(250, $this->liveDues($booking));
    }

    public function test_changing_the_doctor_of_a_paid_booking_moves_the_dues(): void
    {
        $booking = $this->book();
        $this->pay($booking, 500);
        $this->assertEquals(250, $this->liveDues($booking, $this->doctor));

        $booking = $this->edit($booking, ['doctor_id' => $this->otherDoctor->id, 'paid_amount' => 500, 'pay_status' => 'paid']);

        $this->assertEquals(0, $this->liveDues($booking, $this->doctor));
        $this->assertEquals(250, $this->liveDues($booking, $this->otherDoctor));
    }

    public function test_changing_the_doctor_of_a_written_off_booking_moves_the_debt(): void
    {
        $booking = $this->book();
        $this->pay($booking, 0);
        $debt = $this->periodDebt($this->doctor);
        $this->assertGreaterThan(0, $debt);

        $this->edit($booking, ['doctor_id' => $this->otherDoctor->id, 'pay_status' => 'paid']);

        $this->assertEquals(0, $this->periodDebt($this->doctor));
        $this->assertEquals($debt, $this->periodDebt($this->otherDoctor));
    }

    /** Reported case: a 50% doctor's paid clinic case re-assigned to another doctor at a new price. */
    public function test_changing_doctor_and_price_of_a_paid_booking_recalculates_both_doctors_dues(): void
    {
        $this->otherDoctor->update(['fee_value' => 30]);

        $booking = $this->book();
        $this->pay($booking, 500);
        $this->assertEquals(250, $this->liveDues($booking, $this->doctor));

        $booking = $this->edit($booking, [
            'doctor_id' => $this->otherDoctor->id, 'price' => 800, 'paid_amount' => 800, 'pay_status' => 'paid',
        ]);

        $this->assertEquals(0, $this->liveDues($booking, $this->doctor));
        $this->assertEquals(240, $this->liveDues($booking, $this->otherDoctor));
        $this->assertEquals(0, $this->claimsFor($this->doctor));
        $this->assertEquals(240, $this->claimsFor($this->otherDoctor));
    }

    public function test_a_booking_paid_at_creation_moves_its_dues_when_the_doctor_and_price_change(): void
    {
        $booking = $this->book(['paid_amount' => 500, 'pay_status' => 'paid']);
        $this->assertEquals(250, $this->liveDues($booking, $this->doctor));

        $booking = $this->edit($booking, [
            'doctor_id' => $this->otherDoctor->id, 'price' => 600, 'paid_amount' => 600, 'pay_status' => 'paid',
        ]);

        $this->assertEquals(0, $this->liveDues($booking, $this->doctor));
        $this->assertEquals(300, $this->liveDues($booking, $this->otherDoctor));
    }

    /**
     * Archived / imported bookings are paid but carry no posted revenue or
     * dues: nothing is back-posted, but the doctors' claims still follow the edit.
     */
    public function test_editing_a_paid_booking_with_nothing_posted_moves_the_claims(): void
    {
        $booking = $this->book(['paid_amount' => 500, 'pay_status' => 'paid']);
        JournalEntry::where('reference', $booking->file_no)->delete();

        $booking = $this->edit($booking, [
            'doctor_id' => $this->otherDoctor->id, 'price' => 800, 'paid_amount' => 800, 'pay_status' => 'paid',
        ]);

        $this->assertEquals(0, $this->claimsFor($this->doctor));
        $this->assertEquals(400, $this->claimsFor($this->otherDoctor));
        $this->assertSame(0, JournalEntry::where('reference', $booking->file_no)->count());
    }

    public function test_changing_the_eye_side_of_a_paid_laser_booking_restates_the_dues(): void
    {
        $service = Service::create([
            'name' => 'ليزر', 'dept' => 'laser', 'price' => 1000, 'dev_treasury_fee' => 0,
            'one_eye_price' => 600, 'both_eyes_price' => 900, 'center_type' => 'fixed', 'center_val' => 0,
        ]);
        $booking = $this->book(['dept' => 'laser', 'service_id' => $service->id, 'service_name' => $service->name, 'price' => 1000]);
        $this->pay($booking, 1000);
        $this->assertEquals(400, $this->liveDues($booking, $this->doctor));

        $booking = $this->edit($booking, [
            'dept' => 'laser', 'service_id' => $service->id, 'service_name' => $service->name,
            'eye_side' => 'OU', 'price' => 1000, 'paid_amount' => 1000, 'pay_status' => 'paid',
        ]);

        $this->assertEquals(100, $this->liveDues($booking, $this->doctor));
    }

    public function test_reposted_dues_keep_the_visit_date(): void
    {
        $booking = $this->book();
        $this->pay($booking, 500);

        $booking = $this->edit($booking, ['doctor_id' => $this->otherDoctor->id, 'paid_amount' => 500, 'pay_status' => 'paid']);

        $live = JournalEntry::where('reference', $booking->file_no)
            ->where('idempotency_key', 'like', 'doctor_dues:%')
            ->whereNull('reversed_at')->whereNull('reversal_of_id')->sole();

        $this->assertSame('2026-12-07', $live->date->toDateString());
    }

    private function claimsFor(Doctor $doctor): float
    {
        return (float) app(DoctorClaimsService::class)->calculateClaims($doctor->id, null, null)['total_claims'];
    }

    public function test_saving_an_edited_booking_twice_posts_nothing_more(): void
    {
        $booking = $this->book();
        $this->pay($booking, 500);
        $booking = $this->edit($booking, ['price' => 800, 'paid_amount' => 500, 'pay_status' => 'paid']);
        $entries = JournalEntry::count();

        $this->edit($booking, ['price' => 800, 'paid_amount' => 800, 'pay_status' => 'paid']);

        $this->assertSame($entries, JournalEntry::count());
    }
}
