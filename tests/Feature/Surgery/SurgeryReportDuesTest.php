<?php

namespace Tests\Feature\Surgery;

use App\Enums\Department;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Surgery\Models\Surgery;
use Tests\Feature\Booking\BookingLedgerHelpers;
use Tests\TestCase;

/** The operative report ends the case: its booking and the surgeon's dues follow. */
class SurgeryReportDuesTest extends TestCase
{
    use BookingLedgerHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBookingLedger();
    }

    public function test_the_report_completes_the_booking_and_accrues_the_dues(): void
    {
        $booking = $this->book($this->service(Department::Surgery, 10000));
        $this->pay($booking, 10000);
        $this->assertEquals(0.0, $this->ledgerDues($this->doctor));

        $this->post('/surgery/'.Surgery::sole()->id.'/report', ['op_report' => 'تمت'])->assertSessionHasNoErrors();

        $this->assertTrue($booking->fresh()->isCompleted());
        $this->assertDues(10000.0, $this->doctor);
    }

    public function test_an_unpaid_case_keeps_its_report_and_stays_open(): void
    {
        $booking = $this->book($this->service(Department::Surgery, 10000));

        $this->post('/surgery/'.Surgery::sole()->id.'/report', ['op_report' => 'تمت'])->assertSessionHas('warning');

        $this->assertSame('تمت', Surgery::sole()->op_report);
        $this->assertNotSame('completed', (string) Surgery::sole()->status);
        $this->assertFalse($booking->fresh()->isCompleted());
    }
}
