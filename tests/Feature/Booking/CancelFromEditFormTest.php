<?php

namespace Tests\Feature\Booking;

use App\Enums\Department;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Models\JournalEntry;
use Modules\Booking\Models\Booking;
use Modules\Booking\States\CancelledState;
use Modules\Surgery\Models\Surgery;
use Modules\Surgery\States\CancelledState as SurgeryCancelledState;
use Tests\TestCase;

/** Choosing "ملغي" in the edit form cancels the booking like the status menu does. */
class CancelFromEditFormTest extends TestCase
{
    use BookingLedgerHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBookingLedger();
    }

    private function paidSurgery(): Booking
    {
        $booking = $this->book($this->service(Department::Surgery, 1000, ['dev_treasury_fee' => 50]));
        $this->pay($booking, 1000);

        return $booking;
    }

    private function liveEntries(Booking $booking): int
    {
        return JournalEntry::where('reference', $booking->file_no)->whereNull('reversed_at')->whereNull('reversal_of_id')->count();
    }

    public function test_cancelling_from_the_edit_form_reverses_the_booking_and_its_case(): void
    {
        $booking = $this->paidSurgery();
        $surgery = Surgery::where('booking_id', $booking->id)->sole();

        $this->edit($booking, ['status' => 'cancelled', 'bed_id' => $surgery->or_bed_id]);

        $this->assertInstanceOf(CancelledState::class, $booking->fresh()->status);
        $this->assertInstanceOf(SurgeryCancelledState::class, $surgery->fresh()->status);
        $this->assertSame(0, $this->liveEntries($booking));
        $this->assertEquals(0.0, $this->balance('1010'));
        $this->assertDues(0.0, $this->doctor);
    }

    public function test_cancelling_an_insurance_booking_from_the_edit_form_drops_the_receivable(): void
    {
        $booking = $this->bookInsurance($this->service(Department::Clinic, 1000), 800, 200);
        $this->assertGreaterThan(0.0, $this->receivable());

        $this->edit($booking, ['status' => 'cancelled']);

        $this->assertEquals(0.0, $this->receivable());
        $this->assertDues(0.0, $this->doctor);
    }

    public function test_editing_a_cancelled_booking_again_posts_nothing(): void
    {
        $booking = $this->book($this->service(Department::Clinic, 1000));
        $this->pay($booking, 1000);
        $this->edit($booking, ['status' => 'cancelled']);
        $entries = JournalEntry::count();

        $this->edit($booking, ['visit_note' => 'ملاحظة']);

        $this->assertSame($entries, JournalEntry::count());
    }

    /** A booking left cancelled with its entries standing, before this was fixed. */
    public function test_deleting_a_cancelled_booking_reverses_what_still_stands(): void
    {
        $booking = $this->paidSurgery();
        Booking::whereKey($booking->id)->toBase()->update(['status' => 'cancelled']);
        $this->assertGreaterThan(0, $this->liveEntries($booking));

        $this->delete("/booking/{$booking->id}")->assertSessionHasNoErrors()->assertSessionMissing('error');

        $this->assertNull(Booking::find($booking->id));
        $this->assertSame(0, $this->liveEntries($booking));
        $this->assertEquals(0.0, $this->balance('1010'));
        $this->assertDues(0.0, $this->doctor);
    }
}
