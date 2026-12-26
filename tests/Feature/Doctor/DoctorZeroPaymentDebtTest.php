<?php

namespace Tests\Feature\Doctor;

use App\Models\User;
use Database\Seeders\AccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Models\TreasuryEntry;
use Modules\Booking\Models\Booking;
use Modules\Booking\Models\Service;
use Modules\Doctor\Actions\CancelDoctorPaymentAction;
use Modules\Doctor\Actions\RecordDoctorPaymentAction;
use Modules\Doctor\Actions\SyncDoctorDebtAction;
use Modules\Doctor\Enums\DelegationStatus;
use Modules\Doctor\Models\BookingDoctorDelegation;
use Modules\Doctor\Models\Doctor;
use Modules\Doctor\Models\DoctorPayment;
use Modules\Doctor\Services\DoctorClaimsService;
use Modules\Surgery\Models\Surgery;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Business rule: a zero payment puts on the doctor ONLY the cost the booking
 * assigns to them — never the whole uncollected price.
 *
 *   surgery          → supply_total + delegated fees (تخدير/تفويض)
 *   laser / lasik    → the service's own price for the booked side
 *   clinic / labs    → legacy: outstanding less the dev-treasury fee
 *
 * The development-fund fee is never put on the doctor (it comes out of the
 * center's revenue). The debt is never stored: it is computed from the
 * period's cases, and booked as soon as it arises — Dr the
 * doctor's payable / Cr 4070 for supplies, the booking's revenue for the
 * center share.
 */
class DoctorZeroPaymentDebtTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Doctor $doctor;

    private Service $surgeryService;

    private Service $lasikService;

    private Doctor $delegate;

    /**
     * Report-path input: computeDrShare() reads plain rows off the query
     * builder, so hand it the stdClass shape with an overridden pay_method.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function reportRow(Booking $booking, array $overrides = []): object
    {
        $row = (object) $booking->fresh()->toArray();

        foreach ($overrides as $key => $value) {
            $row->{$key} = $value;
        }

        return $row;
    }

    /** Record supplies on the case, creating the surgery row when absent. */
    private function recordSupplies(Booking $booking, float $total): void
    {
        $surgery = Surgery::firstOrNew(['booking_id' => $booking->id]);
        $surgery->fill([
            'booking_id' => $booking->id,
            'dept' => $booking->dept,
            'supply_total' => $total,
        ])->save();
    }

    /** @param array<int, array{role: string, amount: float, status?: string}> $lines */
    private function delegate(Booking $booking, array $lines): void
    {
        foreach ($lines as $line) {
            BookingDoctorDelegation::create([
                'booking_id' => $booking->id,
                'doctor_id' => $this->delegate->id,
                'role' => $line['role'],
                'service_name' => 'مساعدة',
                'amount' => $line['amount'],
                'status' => $line['status'] ?? DelegationStatus::Pending->value,
            ]);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AccountsSeeder::class);

        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        foreach (['booking.create', 'booking.pay'] as $permission) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }
        $this->user = User::factory()->create();
        $this->user->assignRole($role);

        $this->doctor = Doctor::create([
            'name' => 'د. مركز', 'fee_type' => 'fixed', 'fee_value' => 500, 'is_active' => true,
        ]);
        $this->delegate = Doctor::create([
            'name' => 'د. مساعد', 'fee_type' => 'fixed', 'fee_value' => 0, 'is_active' => true,
        ]);

        $this->surgeryService = Service::create([
            'name' => 'فاكو', 'dept' => 'surgery', 'price' => 10000, 'dev_treasury_fee' => 300,
        ]);

        $this->lasikService = Service::create([
            'name' => 'ليزك', 'dept' => 'lasik', 'price' => 8000, 'dev_treasury_fee' => 200,
            'one_eye_price' => 4000, 'both_eyes_price' => 7000, 'center_type' => 'pct', 'center_val' => 50,
        ]);
    }

    /**
     * Beds are not part of what the debt rule reads, so a plain booking row is
     * enough here — the route-level bed_id requirement only applies to the
     * create/pay endpoints, not to the pay screen this test exercises.
     */
    private function createBooking(string $dept, Service $service, float $price): Booking
    {
        return Booking::create([
            'file_no' => 'MRN-'.uniqid(),
            'patient_name' => 'مريض',
            'dept' => $dept,
            'doctor_id' => $this->doctor->id,
            'visit_date' => '2026-05-10',
            'service_id' => $service->id,
            'service_name' => $service->name,
            'eye_side' => 'OD',
            'price' => $price,
            'discount' => 0,
            'ins_amount' => 0,
            'paid_amount' => 0,
            'pay_method' => 'cash',
            'pay_status' => 'unpaid',
            'status' => 'waiting',
            'created_by' => $this->user->id,
        ]);
    }

    public function test_surgery_zero_payment_debt_is_supplies_plus_delegation_only(): void
    {
        $booking = $this->createBooking('surgery', $this->surgeryService, 10000);

        $this->recordSupplies($booking, 1200);

        $this->delegate($booking, [
            ['role' => 'delegate', 'amount' => 400],
            ['role' => 'anesthesia', 'amount' => 300],
        ]);

        // supplies 1200 + delegate 400 + anesthesia 300 = 1900.
        // NOT price (10000) less the dev fee (300) — that was the old rule.
        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", [
            'paid_amount' => 0, 'pay_method' => 'cash',
        ])->assertRedirect();

        $this->assertEquals(1900.0, $this->periodDebt());
        $this->assertDatabaseCount('doctor_debt_settlements', 0);
    }

    public function test_surgery_debt_ignores_void_delegation_lines(): void
    {
        $booking = $this->createBooking('surgery', $this->surgeryService, 10000);

        $this->recordSupplies($booking, 500);

        $this->delegate($booking, [
            ['role' => 'delegate', 'amount' => 900, 'status' => DelegationStatus::Void->value],
            ['role' => 'anesthesia', 'amount' => 200],
        ]);

        // 500 supplies + 200 anesthesia; the voided 900 is not owed.
        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", [
            'paid_amount' => 0, 'pay_method' => 'cash',
        ])->assertRedirect();

        $this->assertEquals(700.0, $this->periodDebt());
    }

    public function test_lasik_zero_payment_debt_is_the_service_price_only(): void
    {
        $booking = $this->createBooking('lasik', $this->lasikService, 8000);

        // OD → one_eye_price 4000 less the 200 dev fee: the fund fee is never the doctor's.
        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", [
            'paid_amount' => 0, 'pay_method' => 'cash',
        ])->assertRedirect();

        $this->assertEquals(3800.0, $this->periodDebt());
    }

    public function test_lasik_debt_uses_both_eyes_price_for_an_ou_booking(): void
    {
        $booking = $this->createBooking('lasik', $this->lasikService, 8000);
        $booking->update(['eye_side' => 'OU']);

        // OU → both_eyes_price 7000 less the 200 dev fee.
        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", [
            'paid_amount' => 0, 'pay_method' => 'cash',
        ])->assertRedirect();

        $this->assertEquals(6800.0, $this->periodDebt());
    }

    /** What was collected comes off the case's cost; the rest stays on the doctor. */
    public function test_a_partly_collected_case_closed_out_owes_the_rest_of_its_cost(): void
    {
        $booking = $this->createBooking('lasik', $this->lasikService, 5000);
        // Partly collected already: 1000 of the hospital's 4000 cut arrived.
        $booking->update(['paid_amount' => 1000, 'pay_status' => 'partial']);

        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", [
            'paid_amount' => 0, 'pay_method' => 'cash',
        ])->assertRedirect();

        $this->assertEquals(3000.0, $this->periodDebt());
    }

    public function test_clinic_keeps_the_legacy_outstanding_less_dev_fee_rule(): void
    {
        $service = Service::create(['name' => 'كشف', 'dept' => 'clinic', 'price' => 1000, 'dev_treasury_fee' => 50]);
        $booking = $this->createBooking('clinic', $service, 1000);

        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", [
            'paid_amount' => 0, 'pay_method' => 'cash',
        ])->assertRedirect();

        $this->assertEquals(950.0, $this->periodDebt());
    }

    public function test_a_fully_paid_booking_never_incurred_debt(): void
    {
        $booking = $this->createBooking('surgery', $this->surgeryService, 10000);
        $this->recordSupplies($booking, 900);

        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", [
            'paid_amount' => 10000, 'pay_method' => 'cash',
        ])->assertRedirect();

        $this->assertEquals(0.0, $this->periodDebt());
    }

    public function test_a_booking_created_unpaid_carries_no_debt_until_written_off(): void
    {
        $booking = $this->createBooking('surgery', $this->surgeryService, 10000);
        $this->recordSupplies($booking, 1500);

        // Still open: the patient may yet pay, so nothing is owed.
        $this->assertEquals(0.0, $this->periodDebt());

        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", [
            'paid_amount' => 0, 'pay_method' => 'cash',
        ])->assertRedirect();

        // supplies 1500 only.
        $this->assertEquals(1500.0, $this->periodDebt());
    }

    /** Real case (P-1): surgery booked at price 0 — supplies 1525, posted to 4070. */
    public function test_surgery_booked_at_zero_price_still_owes_its_supplies(): void
    {
        $service = Service::create(['name' => 'فاكو بدون سعر', 'dept' => 'surgery', 'price' => 0, 'dev_treasury_fee' => 50]);
        $booking = $this->createBooking('surgery', $service, 0);
        $this->recordSupplies($booking, 1525);

        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", [
            'paid_amount' => 0, 'pay_method' => 'cash',
        ])->assertRedirect();

        $this->assertEquals(1525.0, $this->periodDebt());
        $this->assertSame(1525.0, $this->ledgerDebt($booking, '4070'), 'booked as soon as it arises');

        $this->earnDues(2000);
        $this->payOutPeriod();

        $this->assertSame(1525.0, $this->ledgerDebt($booking, '4070'));
    }

    /** Real case (P-5, Argon): the doctor owes the center price less the dev fee, posted to laser revenue. */
    public function test_laser_debt_is_the_center_price_posted_to_laser_revenue(): void
    {
        $service = Service::create([
            'name' => 'ارجون ليزر', 'dept' => 'laser', 'price' => 0, 'dev_treasury_fee' => 100,
            'one_eye_price' => 650, 'both_eyes_price' => 1300, 'center_type' => 'fixed', 'center_val' => 0,
        ]);
        $booking = $this->createBooking('laser', $service, 650);

        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", [
            'paid_amount' => 0, 'pay_method' => 'cash',
        ])->assertRedirect();

        $this->assertEquals(550.0, $this->periodDebt());

        $this->earnDues(2000);
        $this->payOutPeriod();

        $this->assertSame(550.0, $this->ledgerDebt($booking, '4050'));
    }

    /** Paying the same period twice never deducts a case twice. */
    public function test_paying_the_period_again_does_not_deduct_twice(): void
    {
        $service = Service::create([
            'name' => 'مسح عدسه', 'dept' => 'laser', 'price' => 0, 'dev_treasury_fee' => 100,
            'one_eye_price' => 500, 'both_eyes_price' => 1100, 'center_type' => 'pct', 'center_val' => 0,
        ]);
        $booking = $this->createBooking('laser', $service, 550);

        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", [
            'paid_amount' => 0, 'pay_method' => 'cash',
        ])->assertRedirect();

        $this->earnDues(2000);
        $this->payOutPeriod();
        $this->payOutPeriod();

        $this->assertSame(400.0, $this->ledgerDebt($booking, '4050'));
    }

    /** Supplies recorded after the write-off must still reach the doctor's debt. */
    public function test_supplies_recorded_after_the_write_off_update_the_debt(): void
    {
        $booking = $this->createBooking('surgery', $this->surgeryService, 0);

        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", [
            'paid_amount' => 0, 'pay_method' => 'cash',
        ])->assertRedirect();

        // No supplies recorded yet at write-off time — nothing owed yet.
        $this->assertEquals(0.0, $this->periodDebt());

        $this->recordSupplies($booking, 1525);

        $this->assertEquals(1525.0, $this->periodDebt());
    }

    /** The period's debt comes off its dues; what is above them is owed to the hospital. */
    public function test_debt_is_deducted_from_the_period_dues(): void
    {
        $clinic = Service::create(['name' => 'كشف', 'dept' => 'clinic', 'price' => 1000, 'dev_treasury_fee' => 0]);
        $this->doctor->update(['fee_type' => 'percentage', 'fee_value' => 50]);

        // Earned: 50% of 1000 = 500.
        $earned = $this->createBooking('clinic', $clinic, 1000);
        $this->actingAs($this->user)->patch("/booking/{$earned->id}/pay", [
            'paid_amount' => 1000, 'pay_method' => 'cash',
        ])->assertRedirect();

        $service = Service::create([
            'name' => 'ارجون ليزر', 'dept' => 'laser', 'price' => 0, 'dev_treasury_fee' => 100,
            'one_eye_price' => 650, 'both_eyes_price' => 1300, 'center_type' => 'fixed', 'center_val' => 0,
        ]);
        $writtenOff = $this->createBooking('laser', $service, 650);
        $this->actingAs($this->user)->patch("/booking/{$writtenOff->id}/pay", [
            'paid_amount' => 0, 'pay_method' => 'cash',
        ])->assertRedirect();

        $claims = app(DoctorClaimsService::class)->calculateClaims($this->doctor->id, null, null);
        $this->assertEquals(500.0, $claims['gross_claims']);
        $this->assertEquals(550.0, $claims['debt_deducted']);
        $this->assertEquals(-50.0, $claims['net_due']);
        $this->assertSame(550.0, $this->ledgerDebt($writtenOff, '4050'));
    }

    /** The debt follows the booking: cancelling a written-off case clears it. */
    public function test_cancelling_a_written_off_case_clears_its_debt(): void
    {
        $service = Service::create(['name' => 'كشف', 'dept' => 'clinic', 'price' => 1000, 'dev_treasury_fee' => 50]);
        $booking = $this->createBooking('clinic', $service, 1000);

        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", [
            'paid_amount' => 0, 'pay_method' => 'cash',
        ])->assertRedirect();
        $this->assertEquals(950.0, $this->periodDebt());

        $booking->update(['status' => 'cancelled']);
        $this->assertEquals(0.0, $this->periodDebt());

        $booking->update(['status' => 'waiting']);
        $booking->delete();
        $this->assertEquals(0.0, $this->periodDebt());
    }

    /** The debt follows the booking: repricing a written-off case restates it. */
    public function test_repricing_a_written_off_case_restates_its_debt(): void
    {
        $service = Service::create(['name' => 'كشف', 'dept' => 'clinic', 'price' => 1000, 'dev_treasury_fee' => 50]);
        $booking = $this->createBooking('clinic', $service, 1000);

        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", [
            'paid_amount' => 0, 'pay_method' => 'cash',
        ])->assertRedirect();

        $booking->update(['price' => 600]);

        $this->assertEquals(550.0, $this->periodDebt());
    }

    /** The period's computed debt (what its claims deduct before the dues cap). */
    private function periodDebt(): float
    {
        return (float) app(DoctorClaimsService::class)
            ->calculateClaims($this->doctor->id, null, null)['doctor']['debt_balance'];
    }

    /** Written-off laser case owing the doctor's period $debt (center price). */
    private function writeOffLaserCase(float $debt): Booking
    {
        $service = Service::create([
            'name' => 'ليزر '.uniqid(), 'dept' => 'laser', 'price' => 0, 'dev_treasury_fee' => 0,
            'one_eye_price' => $debt, 'both_eyes_price' => $debt * 2, 'center_type' => 'fixed', 'center_val' => 0,
        ]);
        $booking = $this->createBooking('laser', $service, $debt);

        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", [
            'paid_amount' => 0, 'pay_method' => 'cash',
        ])->assertRedirect();

        return $booking;
    }

    /** @param array<string, mixed> $overrides */
    private function zeroPayout(array $overrides = []): void
    {
        $this->actingAs($this->user);

        app(RecordDoctorPaymentAction::class)->execute([
            'doctor_id' => $this->doctor->id,
            'amount' => 0,
            'period_from' => '2026-05-01',
            'period_to' => '2026-05-31',
            'paid_at' => '2026-06-01',
            'method' => 'cash',
            ...$overrides,
        ], capAtNetDue: true);
    }

    /** A case written off before debts were booked as they arise has no entry of its own. */
    private function forgetDebtEntry(Booking $booking): void
    {
        JournalEntry::where('idempotency_key', 'like', SyncDoctorDebtAction::KEY_PREFIX.":{$booking->file_no}:%")->delete();
    }

    /** An old unposted debt above the dues: a zero payout books it, with no cash leaving. */
    public function test_zero_payout_books_an_old_debt_that_was_never_posted(): void
    {
        $this->earnDues(400);
        $booking = $this->writeOffLaserCase(650);
        $this->forgetDebtEntry($booking);

        $claims = app(DoctorClaimsService::class)->calculateClaims($this->doctor->id, '2026-05-01', '2026-05-31');
        $this->assertEquals(-250.0, $claims['net_due']);
        $this->assertEquals(650.0, app(SyncDoctorDebtAction::class)->unpostedDebt($this->doctor->id, '2026-05-01', '2026-05-31'));

        $this->zeroPayout();

        $this->assertSame(650.0, $this->ledgerDebt($booking, '4050'));
        $this->assertSame(0, TreasuryEntry::where('source', 'doctor_payment')->count());
        $this->assertEquals(0.0, app(SyncDoctorDebtAction::class)->unpostedDebt($this->doctor->id, '2026-05-01', '2026-05-31'));
    }

    public function test_zero_payout_is_refused_once_the_debt_is_posted(): void
    {
        $this->earnDues(400);
        $this->writeOffLaserCase(650);

        $this->expectException(ValidationException::class);
        $this->zeroPayout();
    }

    public function test_zero_payout_is_refused_without_debt(): void
    {
        $this->earnDues(400);

        $this->expectException(ValidationException::class);
        $this->zeroPayout();
    }

    public function test_zero_payout_needs_a_period(): void
    {
        $this->earnDues(400);
        $this->writeOffLaserCase(650);

        $this->expectException(ValidationException::class);
        $this->zeroPayout(['period_from' => null, 'period_to' => null]);
    }

    public function test_cancelling_a_payout_keeps_the_debt_on_its_case(): void
    {
        $this->earnDues(400);
        $booking = $this->writeOffLaserCase(650);
        $this->forgetDebtEntry($booking);
        $this->zeroPayout();

        $payment = DoctorPayment::where('doctor_id', $this->doctor->id)->firstOrFail();
        app(CancelDoctorPaymentAction::class)->execute($payment);

        $this->assertSame(650.0, $this->ledgerDebt($booking, '4050'));
    }

    public function test_claims_screen_offers_the_settlement_and_pay_endpoint_accepts_zero(): void
    {
        foreach (['drpayments.view', 'drpayments.write'] as $permission) {
            $this->user->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }
        $this->earnDues(400);
        $booking = $this->writeOffLaserCase(650);
        $this->forgetDebtEntry($booking);

        $this->actingAs($this->user)
            ->get('/dr-claims/calculate?doctor_id='.$this->doctor->id.'&from=2026-05-01&to=2026-05-31')
            ->assertInertia(fn (Assert $page) => $page
                ->where('claims.unposted_debt', 650)
                ->where('claims.net_due', -250)
                ->where('claims.payable', 0));

        $this->actingAs($this->user)->post('/dr-claims/pay', [
            'doctor_id' => $this->doctor->id,
            'amount' => 0,
            'period_from' => '2026-05-01',
            'period_to' => '2026-05-31',
            'paid_at' => '2026-06-01',
            'method' => 'cash',
        ])->assertSessionHasNoErrors();

        $this->assertSame(650.0, $this->ledgerDebt($booking, '4050'));
    }

    /** A collected clinic case earning the doctor $dues (fee switched to 100%). */
    private function earnDues(float $dues): void
    {
        $this->doctor->update(['fee_type' => 'percentage', 'fee_value' => 100]);
        $clinic = Service::create(['name' => 'كشف '.uniqid(), 'dept' => 'clinic', 'price' => $dues, 'dev_treasury_fee' => 0]);
        $booking = $this->createBooking('clinic', $clinic, $dues);

        $this->actingAs($this->user)->patch("/booking/{$booking->id}/pay", [
            'paid_amount' => $dues, 'pay_method' => 'cash',
        ])->assertRedirect();
    }

    /** Pay the doctor out for the whole period (the claims screen's pay action). */
    private function payOutPeriod(): void
    {
        $this->actingAs($this->user);

        app(RecordDoctorPaymentAction::class)->execute([
            'doctor_id' => $this->doctor->id,
            'amount' => 1,
            'period_from' => '2026-05-01',
            'period_to' => '2026-05-31',
            'paid_at' => '2026-06-01',
            'method' => 'cash',
        ]);
    }

    /** Live debt deduction booked for a booking: Dr the doctor's payable / Cr $creditCode. */
    private function ledgerDebt(Booking $booking, string $creditCode): float
    {
        return round((float) JournalEntry::where('reference', $booking->file_no)
            ->where('idempotency_key', 'like', SyncDoctorDebtAction::KEY_PREFIX.":{$booking->file_no}:%")
            ->where('credit_account_id', Account::where('code', $creditCode)->value('id'))
            ->whereNull('reversed_at')
            ->whereNull('reversal_of_id')
            ->sum('amount'), 2);
    }
}
