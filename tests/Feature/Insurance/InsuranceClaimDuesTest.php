<?php

namespace Tests\Feature\Insurance;

use App\Enums\Department;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Booking\Actions\ResyncBookingAccountingAction;
use Modules\Booking\Enums\PayStatus;
use Modules\Booking\Models\Booking;
use Modules\Doctor\Actions\SyncDoctorEntitlementAction;
use Modules\Insurance\Models\InsuranceClaim;
use Spatie\Permission\Models\Permission;
use Tests\Feature\Booking\BookingLedgerHelpers;
use Tests\TestCase;

/** The claim's own cycle against the doctor's dues and the patient's share. */
class InsuranceClaimDuesTest extends TestCase
{
    use BookingLedgerHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBookingLedger();

        auth()->user()->givePermissionTo(Permission::firstOrCreate(['name' => 'insurance.collect', 'guard_name' => 'web']));
    }

    private function advance(int $steps): void
    {
        for ($step = 0; $step < $steps; $step++) {
            $this->post(route('insurance.collection.claims.advance', InsuranceClaim::sole()->id))->assertSessionHasNoErrors();
        }
    }

    /** Draft → submitted → under review → approved → paid. */
    private function settle(float $amount): void
    {
        $this->advance(3);
        $this->post(route('insurance.collection.claims.collect', InsuranceClaim::sole()->id), ['amount' => $amount, 'discount' => 0])
            ->assertSessionHasNoErrors();
    }

    private function resync(Booking $booking): void
    {
        app(ResyncBookingAccountingAction::class)->execute($booking->fresh());
        app(SyncDoctorEntitlementAction::class)->execute($booking->fresh());
    }

    public function test_a_labs_doctors_due_survives_closing_the_settled_claim(): void
    {
        $booking = $this->bookInsurance($this->service(Department::Labs, 1000), 1000, 200);
        $this->complete($booking);
        $this->assertDues(0.0, $this->doctor);

        $this->settle(1000);
        $this->assertDues(200.0, $this->doctor);

        $this->advance(1);
        $this->assertSame('closed', (string) InsuranceClaim::sole()->status);
        $this->resync($booking);

        $this->assertDues(200.0, $this->doctor);
    }

    public function test_a_settled_claim_leaves_the_patients_unpaid_share_collectable(): void
    {
        $booking = $this->bookInsurance($this->service(Department::Clinic, 1000), 800, 100);

        $this->settle(800);
        $this->assertSame(PayStatus::Unpaid, $booking->fresh()->pay_status);

        $this->pay($booking, 200);
        $this->assertSame(PayStatus::Paid, $booking->fresh()->pay_status);
        $this->assertEquals(200.0, $this->balance('1010'));
        $this->assertEquals(800.0, $this->balance('1020'));
    }

    public function test_a_settled_claim_closes_a_booking_whose_patient_paid(): void
    {
        $booking = $this->bookInsurance($this->service(Department::Clinic, 1000), 800, 100, ['paid_amount' => 200]);

        $this->settle(800);

        $this->assertSame(PayStatus::Paid, $booking->fresh()->pay_status);
    }

    public function test_a_case_with_a_rejected_claim_is_not_completed_until_resubmitted(): void
    {
        $booking = $this->bookInsurance($this->service(Department::Clinic, 1000), 800, 100);
        $this->moveTo($booking, 'confirmed', 'in_progress');
        InsuranceClaim::sole()->update(['status' => 'rejected']);

        $this->patch("/booking/{$booking->id}/status", ['status' => 'completed'])->assertSessionHasErrors('status');

        $this->assertSame('in_progress', (string) $booking->fresh()->status);
        $this->assertEquals(0.0, $this->ledgerDues($this->doctor));

        $this->advance(1);
        $this->moveTo($booking, 'completed');

        $this->assertDues(100.0, $this->doctor);
    }

    public function test_a_case_the_company_pays_nothing_of_completes_once_the_patient_paid(): void
    {
        $booking = $this->bookInsurance($this->service(Department::Clinic, 500), 0, 100);
        $this->moveTo($booking, 'confirmed', 'in_progress');
        $this->patch("/booking/{$booking->id}/status", ['status' => 'completed'])->assertSessionHasErrors('status');

        $this->pay($booking, 500);
        $this->moveTo($booking, 'completed');

        $this->assertDues(100.0, $this->doctor);
    }

    public function test_cancelling_after_the_claim_was_closed_keeps_the_receivable_at_zero(): void
    {
        $booking = $this->bookInsurance($this->service(Department::Clinic, 1000), 1000, 100);
        $this->settle(1000);
        $this->advance(1);
        $revenue = $this->balance('4110');

        $this->moveTo($booking, 'cancelled');

        $this->assertEquals(-1000.0, $revenue);
        $this->assertEquals($revenue, $this->balance('4110'));
    }
}
