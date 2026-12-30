<?php

namespace Tests\Feature\Insurance;

use App\Enums\Department;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Booking\Actions\ResyncBookingAccountingAction;
use Modules\Booking\Enums\PayStatus;
use Modules\Booking\Models\Booking;
use Modules\Insurance\Models\InsuranceClaim;
use Modules\Insurance\Models\PatientCashEntry;
use Modules\Insurance\Models\PriceList;
use Spatie\Permission\Models\Permission;
use Tests\Feature\Booking\BookingLedgerHelpers;
use Tests\TestCase;

/** A service the insurer does not cover, collected from the patient on the collection screen. */
class PatientCashCollectionTest extends TestCase
{
    use BookingLedgerHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBookingLedger();

        auth()->user()->givePermissionTo(Permission::firstOrCreate(['name' => 'insurance.collect', 'guard_name' => 'web']));
        PriceList::create(['name' => 'قائمة الشركة', 'ins_company_id' => $this->company->id, 'is_active' => true]);
    }

    /** @param  array<string, mixed>  $overrides */
    private function bookUncovered(array $overrides = [], array $service = []): Booking
    {
        return $this->bookInsurance($this->service(Department::Clinic, 500, $service), 0, 100, $overrides);
    }

    private function collect(): void
    {
        $this->post(route('insurance.collection.cash.collect', PatientCashEntry::sole()->id))->assertSessionHasNoErrors();
    }

    public function test_the_collection_is_recorded_on_the_booking_and_in_the_till(): void
    {
        $booking = $this->bookUncovered();

        $this->collect();

        $this->assertEquals(500.0, (float) $booking->fresh()->paid_amount);
        $this->assertSame(PayStatus::Paid, $booking->fresh()->pay_status);
        $this->assertEquals(500.0, $this->balance('1010'));
        $this->assertEquals(-500.0, $this->balance('4010'));
        $this->assertSame(1, JournalEntry::count());
    }

    public function test_the_collection_survives_a_status_change(): void
    {
        $booking = $this->bookUncovered();
        $this->collect();

        $this->moveTo($booking, 'confirmed', 'in_progress');

        $this->assertEquals(500.0, $this->balance('1010'));
        $this->assertEquals(-500.0, $this->balance('4010'));
    }

    public function test_the_collection_survives_edits_and_a_resync(): void
    {
        $booking = $this->bookUncovered();
        $this->collect();

        $this->edit($booking, ['patient_phone' => '01000000000']);
        $this->edit($booking, ['visit_date' => '2026-12-28']);
        app(ResyncBookingAccountingAction::class)->execute($booking->fresh());

        $this->assertEquals(500.0, (float) $booking->fresh()->paid_amount);
        $this->assertEquals(500.0, $this->balance('1010'));
        $this->assertEquals(-500.0, $this->balance('4010'));
    }

    public function test_editing_the_price_after_the_collection_keeps_the_whole_amount(): void
    {
        $booking = $this->bookUncovered(['ins_amount' => 400]);
        $this->collect();

        $this->assertEquals(0.0, (float) $booking->fresh()->ins_amount);

        $this->edit($booking, ['discount' => 50]);

        $this->assertEquals(450.0, (float) $booking->fresh()->paid_amount);
        $this->assertEquals(450.0, $this->balance('1010'));
    }

    public function test_it_is_credited_to_the_services_own_revenue_account(): void
    {
        $account = Account::where('code', '4020')->sole();
        $this->bookUncovered(service: ['revenue_account_id' => $account->id]);

        $this->collect();

        $this->assertEquals(-500.0, $this->balance('4020'));
        $this->assertSame(1, JournalEntry::count());
    }

    public function test_it_collects_only_what_the_desk_left(): void
    {
        $booking = $this->bookUncovered(['paid_amount' => 100]);
        $this->collect();

        $this->moveTo($booking, 'confirmed');

        $this->assertEquals(500.0, (float) $booking->fresh()->paid_amount);
        $this->assertEquals(500.0, $this->balance('1010'));
    }

    public function test_a_booking_paid_in_full_on_the_pay_screen_is_not_collected_again(): void
    {
        $booking = $this->bookUncovered();
        $this->pay($booking, 500);

        $this->assertSame(0, PatientCashEntry::count());
        $this->assertEquals(500.0, $this->balance('1010'));
    }

    public function test_a_collected_booking_is_not_paid_again_on_the_pay_screen(): void
    {
        $booking = $this->bookUncovered();
        $this->collect();

        $this->patch("/booking/{$booking->id}/pay", ['paid_amount' => 500, 'pay_method' => 'cash'])->assertSessionHasErrors('paid_amount');

        $this->assertEquals(500.0, $this->balance('1010'));
    }

    public function test_the_insurer_is_never_billed_for_an_uncovered_service(): void
    {
        $booking = $this->bookUncovered(['ins_amount' => 400]);
        $this->assertEquals(0.0, (float) $booking->ins_amount);

        $this->edit($booking, ['patient_phone' => '01000000000', 'ins_amount' => 400]);
        $this->collect();
        $this->edit($booking, ['patient_phone' => '01000000001', 'ins_amount' => 400]);

        $this->assertSame(0, InsuranceClaim::count());
        $this->assertEquals(0.0, $this->receivable());
        $this->assertEquals(500.0, $this->balance('1010'));
    }

    public function test_an_edit_moves_the_uncollected_due_and_leaving_the_insurer_drops_it(): void
    {
        $booking = $this->bookUncovered();

        $this->edit($booking, ['discount' => 50]);
        $this->assertEquals(450.0, PatientCashEntry::sole()->amount);

        $this->edit($booking, ['pay_method' => 'cash', 'ins_company_id' => null]);
        $this->assertSame(0, PatientCashEntry::count());
    }

    public function test_a_cancelled_booking_is_not_collected(): void
    {
        $booking = $this->bookUncovered();
        $this->moveTo($booking, 'cancelled');

        $this->post(route('insurance.collection.cash.collect', PatientCashEntry::sole()->id))->assertSessionHasErrors('entry');

        $this->assertEquals(0.0, $this->balance('1010'));
    }

    public function test_completing_waits_for_the_patient_then_accrues_the_doctors_fee(): void
    {
        $booking = $this->bookUncovered();
        $this->moveTo($booking, 'confirmed', 'in_progress');

        $this->patch("/booking/{$booking->id}/status", ['status' => 'completed'])->assertSessionHasErrors('status');
        $this->assertSame('in_progress', (string) $booking->fresh()->status);

        $this->collect();
        $this->moveTo($booking, 'completed');

        $this->assertDues(100.0, $this->doctor);
        $this->assertEquals(0.0, $this->balance('5130'));
        $this->artisan('accounting:verify-guide')->doesntExpectOutputToContain('5130 بدون 41xx');
        $this->assertEquals(500.0, $this->balance('1010'));
    }

    public function test_cancelling_the_booking_gives_the_collection_back(): void
    {
        $booking = $this->bookUncovered();
        $this->collect();

        $this->moveTo($booking, 'cancelled');

        $this->assertEquals(0.0, $this->balance('1010'));
        $this->assertEquals(0.0, $this->balance('4010'));
    }
}
