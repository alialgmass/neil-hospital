<?php

namespace Tests\Feature\Doctor;

use App\Enums\Department;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Modules\Doctor\Models\BookingDoctorDelegation;
use Modules\Doctor\Models\DoctorPayment;
use Modules\Doctor\Services\DoctorClaimsService;
use Modules\Surgery\Models\Surgery;
use Tests\Feature\Booking\BookingLedgerHelpers;
use Tests\TestCase;

/** A doctor is paid only for what was earned, and delegated fees always reach the ledger. */
class EarnedDuesTest extends TestCase
{
    use BookingLedgerHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBookingLedger();
    }

    private function payOut(float $amount): TestResponse
    {
        return $this->post('/dr-claims/pay', [
            'doctor_id' => $this->doctor->id, 'amount' => $amount, 'paid_at' => '2026-12-27', 'method' => 'cash',
        ]);
    }

    /** @return array{net_due: float, overall_net_due: float, expected_dues: float, payable: float} */
    private function limits(): array
    {
        return app(DoctorClaimsService::class)->payable($this->doctor->id, null, null);
    }

    public function test_an_uncollected_case_is_expected_but_cannot_be_paid_out(): void
    {
        $booking = $this->book($this->service(Department::Clinic, 500));

        $this->assertEquals(250.0, $this->limits()['expected_dues']);
        $this->assertEquals(0.0, $this->limits()['payable']);
        $this->payOut(250)->assertSessionHasErrors('amount');
        $this->assertSame(0, DoctorPayment::count());

        $this->pay($booking, 500);

        $this->assertEquals(0.0, $this->limits()['expected_dues']);
        $this->payOut(250)->assertSessionHasNoErrors();
        $this->assertDues(0.0, $this->doctor);
    }

    public function test_a_paid_surgery_is_payable_only_once_it_is_done(): void
    {
        $booking = $this->book($this->service(Department::Surgery, 5000));
        $this->pay($booking, 5000);

        $this->payOut(5000)->assertSessionHasErrors('amount');

        $this->complete($booking);

        $this->payOut(5000)->assertSessionHasNoErrors();
        $this->assertDues(0.0, $this->doctor);
    }

    public function test_an_expected_case_does_not_block_paying_out_an_earned_one(): void
    {
        $service = $this->service(Department::Clinic, 500);
        $this->pay($this->book($service), 500);
        $this->book($service);

        $this->assertEquals(250.0, $this->limits()['payable']);
        $this->payOut(250)->assertSessionHasNoErrors();
        $this->assertEquals(0.0, $this->ledgerDues($this->doctor));
    }

    public function test_a_contract_fee_accrues_when_the_case_is_completed(): void
    {
        $service = $this->service(Department::Clinic, 5000);
        $this->doctor->services()->attach($service->id, ['fee' => 750]);
        $booking = $this->book($service, ['pay_method' => 'contract']);

        $this->assertEquals(0.0, $this->ledgerDues($this->doctor));

        $this->pay($booking, 5000);
        $this->complete($booking);

        $this->assertDues(750.0, $this->doctor);
        $this->assertEquals(5000.0, $this->balance('1010'));
    }

    public function test_a_contract_without_an_agreed_fee_follows_what_was_collected(): void
    {
        $booking = $this->book($this->service(Department::Clinic, 5000), [
            'pay_method' => 'contract', 'ins_company_id' => $this->company->id, 'ins_amount' => 4000,
        ]);
        $this->pay($booking, 1000);
        $this->complete($booking);

        $this->assertDues(500.0, $this->doctor);
    }

    public function test_a_delegate_added_after_the_case_was_paid_at_the_desk_is_accrued(): void
    {
        $booking = $this->book($this->service(Department::Surgery, 5000), ['paid_amount' => 5000]);
        $this->delegateTo($booking, 300);
        $this->complete($booking);

        $this->assertDues(300.0, $this->delegate);
        $this->assertDues(4700.0, $this->doctor);
    }

    public function test_a_delegate_on_a_written_off_case_is_accrued_against_the_surgeons_debt(): void
    {
        $booking = $this->book($this->service(Department::Surgery, 5000));
        $this->delegateTo($booking, 300);
        Surgery::where('booking_id', $booking->id)->update(['supply_total' => 1000]);

        $this->pay($booking, 0);

        $this->assertDues(300.0, $this->delegate);
        $this->assertDues(-1300.0, $this->doctor);
        $this->assertEquals(0.0, $this->balance('5120'));
    }

    public function test_a_delegate_is_accrued_once_whatever_is_saved_afterwards(): void
    {
        $booking = $this->book($this->service(Department::Surgery, 5000));
        $this->delegateTo($booking, 300);
        $this->pay($booking, 2000);
        $this->pay($booking, 3000);
        BookingDoctorDelegation::query()->update(['status' => 'pending']);
        $this->delegateTo($booking, 300);

        $this->assertDues(300.0, $this->delegate);
    }

    public function test_a_cancelled_case_owes_its_delegate_nothing(): void
    {
        $booking = $this->book($this->service(Department::Surgery, 5000));
        $this->delegateTo($booking, 300);
        $this->pay($booking, 5000);
        $this->moveTo($booking, 'cancelled');

        $this->assertDues(0.0, $this->delegate);
        $this->assertDues(0.0, $this->doctor);
    }

    public function test_the_claims_page_carries_the_expected_dues(): void
    {
        $this->book($this->service(Department::Clinic, 500));

        $this->get("/dr-claims/calculate?doctor_id={$this->doctor->id}")
            ->assertInertia(fn ($page) => $page
                ->where('claims.expected_dues', 250)
                ->where('claims.payable', 0)
                ->where('claims.rows.0.is_expected', true));
    }
}
