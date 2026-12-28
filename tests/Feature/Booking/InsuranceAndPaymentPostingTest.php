<?php

namespace Tests\Feature\Booking;

use App\Enums\Department;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Models\JournalEntry;
use Modules\Booking\Enums\PayMethod;
use Modules\Booking\Enums\PayStatus;
use Modules\Doctor\Actions\SyncBookingDoctorDuesAction;
use Modules\Doctor\Enums\EntitlementStatus;
use Modules\Doctor\Models\DoctorEntitlement;
use Modules\Insurance\Models\InsuranceClaim;
use Modules\Insurance\States\SubmittedState;
use Tests\TestCase;

class InsuranceAndPaymentPostingTest extends TestCase
{
    use BookingLedgerHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBookingLedger();
    }

    public function test_the_patients_share_of_an_insurance_case_reaches_the_till(): void
    {
        $booking = $this->bookInsurance($this->service(Department::Clinic, 5000), 4000, 750);

        $this->pay($booking, 1000, 'insurance');

        $this->assertEquals(1000.0, $this->balance('1010'));
        $this->assertEquals(-1000.0, $this->balance('4010'));
        $this->assertEquals(-4000.0, $this->balance('4110'));
        $this->assertSame(PayStatus::Paid, $booking->fresh()->pay_status);
    }

    public function test_the_patients_share_collected_at_the_desk_reaches_the_till(): void
    {
        $this->bookInsurance($this->service(Department::Clinic, 5000), 4000, 750, ['paid_amount' => 1000]);

        $this->assertEquals(1000.0, $this->balance('1010'));
    }

    public function test_paying_the_patients_share_in_cash_keeps_the_case_an_insurance_case(): void
    {
        $booking = $this->bookInsurance($this->service(Department::Clinic, 5000), 4000, 750);

        $this->pay($booking, 1000, 'cash');
        $this->complete($booking);

        $this->assertSame(PayMethod::Insurance, $booking->fresh()->pay_method);
        $this->assertSame(EntitlementStatus::Pending, DoctorEntitlement::sole()->status);
        $this->assertDues(750.0, $this->doctor);
        $this->assertEquals(1000.0, $this->balance('1010'));
    }

    public function test_the_patients_share_paid_by_card_goes_to_the_bank_and_stays_there_on_an_edit(): void
    {
        $booking = $this->bookInsurance($this->service(Department::Clinic, 5000), 4000, 750);

        $this->pay($booking, 1000, 'card');
        $this->edit($booking, ['paid_amount' => 600]);

        $this->assertEquals(600.0, $this->balance('1020'));
        $this->assertEquals(0.0, $this->balance('1010'));
    }

    public function test_a_direct_booking_cannot_be_paid_with_insurance(): void
    {
        $booking = $this->book($this->service(Department::Clinic, 500));

        $this->patch("/booking/{$booking->id}/pay", ['paid_amount' => 500, 'pay_method' => 'insurance'])
            ->assertSessionHasErrors('pay_method');

        $this->assertEquals(0.0, (float) $booking->fresh()->paid_amount);
    }

    public function test_a_written_off_balance_survives_an_unrelated_edit(): void
    {
        $booking = $this->book($this->service(Department::Clinic, 500));
        $this->pay($booking, 200);
        $this->pay($booking, 0);
        $dues = $this->ledgerDues($this->doctor);

        $this->edit($booking, ['patient_phone' => '01000000000']);

        $this->assertEquals(200.0, (float) $booking->fresh()->paid_amount);
        $this->assertSame(PayStatus::Paid, $booking->fresh()->pay_status);
        $this->assertEquals(200.0, $this->balance('1010'));
        $this->assertEquals(-200.0, $dues);
        $this->assertDues($dues, $this->doctor);
    }

    public function test_an_overpayment_survives_an_unrelated_edit(): void
    {
        $booking = $this->book($this->service(Department::Clinic, 500));
        $this->pay($booking, 600);

        $this->edit($booking, ['patient_phone' => '01000000000']);

        $this->assertEquals(600.0, $this->balance('1010'));
        $this->assertDues(300.0, $this->doctor);
    }

    public function test_the_same_payment_submitted_twice_counts_once(): void
    {
        $booking = $this->book($this->service(Department::Clinic, 500));
        $this->pay($booking, 500);

        $this->patch("/booking/{$booking->id}/pay", ['paid_amount' => 500, 'pay_method' => 'cash'])
            ->assertSessionHasErrors('paid_amount');

        $this->assertEquals(500.0, (float) $booking->fresh()->paid_amount);
        $this->assertEquals(500.0, $this->balance('1010'));
        $this->assertDues(250.0, $this->doctor);
    }

    public function test_a_discounted_case_shows_the_dues_the_ledger_holds(): void
    {
        $booking = $this->book($this->service(Department::Clinic, 500), ['discount' => 100]);
        $this->pay($booking, 400);

        $this->assertDues(200.0, $this->doctor);
    }

    public function test_moving_a_booking_from_insurance_to_cash_drops_the_companys_debt(): void
    {
        $booking = $this->bookInsurance($this->service(Department::Clinic, 500), 400, 100);
        $this->assertEquals(400.0, $this->receivable());

        $this->edit($booking, ['pay_method' => 'cash', 'ins_company_id' => null, 'ins_amount' => 0]);
        $this->pay($booking, 500);

        $this->assertEquals(0.0, $this->receivable());
        $this->assertEquals(0.0, $this->balance('4110'));
        $this->assertSame(0, InsuranceClaim::count());
        $this->assertEquals(500.0, $this->balance('1010'));
        $this->assertDues(250.0, $this->doctor);
    }

    public function test_a_booking_cannot_leave_insurance_once_its_claim_was_sent(): void
    {
        $booking = $this->bookInsurance($this->service(Department::Clinic, 500), 400, 100);
        InsuranceClaim::sole()->status->transitionTo(SubmittedState::class);

        $this->put("/booking/{$booking->id}", $this->editPayload($booking, ['pay_method' => 'cash', 'ins_company_id' => null, 'ins_amount' => 0]))
            ->assertSessionHasErrors('ins_company_id');

        $this->assertSame(PayMethod::Insurance, $booking->fresh()->pay_method);
        $this->assertEquals(400.0, $this->receivable());
    }

    public function test_moving_a_paid_booking_from_cash_to_insurance_takes_back_the_cash_revenue(): void
    {
        $service = $this->service(Department::Clinic, 500);
        $this->doctor->services()->attach($service->id, ['fee' => 100]);
        $booking = $this->book($service);
        $this->pay($booking, 500);

        $this->edit($booking, ['pay_method' => 'insurance', 'ins_company_id' => $this->company->id, 'ins_amount' => 500, 'paid_amount' => 0]);
        $this->complete($booking);

        $this->assertEquals(0.0, $this->balance('1010'));
        $this->assertEquals(0.0, $this->balance('4010'));
        $this->assertEquals(-500.0, $this->balance('4110'));
        $this->assertDues(100.0, $this->doctor);
    }

    public function test_a_booking_with_collected_money_cannot_be_deleted(): void
    {
        $booking = $this->book($this->service(Department::Clinic, 500, ['dev_treasury_fee' => 50]));
        $this->pay($booking, 500);

        $this->delete("/booking/{$booking->id}")->assertSessionHas('error');

        $this->assertModelExists($booking);
        $this->assertDues(225.0, $this->doctor);
    }

    public function test_a_cancelled_booking_can_be_deleted_and_leaves_nothing_behind(): void
    {
        $booking = $this->book($this->service(Department::Clinic, 500, ['dev_treasury_fee' => 50]));
        $this->pay($booking, 500);
        $this->moveTo($booking, 'cancelled');

        $this->delete("/booking/{$booking->id}")->assertSessionHas('success');

        $this->assertModelMissing($booking);
        $this->assertDues(0.0, $this->doctor);
        $this->assertEquals([0.0, 0.0, 0.0, 0.0], array_map($this->balance(...), ['1010', '1011', '2080', '4010']));
    }

    public function test_an_insurance_fee_changed_and_changed_back_stays_in_the_ledger(): void
    {
        $service = $this->service(Department::Clinic, 5000);
        $booking = $this->bookInsurance($service, 5000, 750);
        $this->complete($booking);

        foreach ([1000, 750, 1000, 750] as $fee) {
            $this->doctor->services()->updateExistingPivot($service->id, ['fee' => $fee]);
            app(SyncBookingDoctorDuesAction::class)->resyncPendingEntitlementsForDoctor($this->doctor->id);

            $this->assertDues((float) $fee, $this->doctor);
        }

        $entries = JournalEntry::count();
        app(SyncBookingDoctorDuesAction::class)->resyncPendingEntitlementsForDoctor($this->doctor->id);
        $this->assertSame($entries, JournalEntry::count());
    }

    public function test_the_development_fee_still_comes_off_when_the_rest_is_paid_by_card(): void
    {
        $booking = $this->book($this->service(Department::Clinic, 500, ['dev_treasury_fee' => 50]));

        $this->pay($booking, 250);
        $this->pay($booking, 250, 'card');

        $this->assertDues(225.0, $this->doctor);
        $this->assertEquals(50.0, $this->balance('1011'));
    }

    public function test_a_payment_from_the_sales_invoice_screen_is_posted(): void
    {
        $booking = $this->book($this->service(Department::Clinic, 500, ['dev_treasury_fee' => 50]));

        $this->post('/sales-invoices', ['booking_id' => $booking->id, 'amount_paid' => 500, 'pay_method' => 'cash'])
            ->assertSessionHasNoErrors();

        $this->assertEquals(450.0, $this->balance('1010'));
        $this->assertEquals(50.0, $this->balance('1011'));
        $this->assertDues(225.0, $this->doctor);
    }
}
