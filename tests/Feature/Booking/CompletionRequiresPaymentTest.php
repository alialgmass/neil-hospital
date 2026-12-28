<?php

namespace Tests\Feature\Booking;

use App\Ai\Tools\UpdateBookingStatus;
use App\Enums\Department;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Tools\Request;
use Modules\Booking\Models\Booking;
use Modules\Clinic\Models\ClinicSheet;
use Modules\Surgery\Models\Surgery;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** A cash booking is never completed before its payment is recorded. */
class CompletionRequiresPaymentTest extends TestCase
{
    use BookingLedgerHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBookingLedger();

        foreach (['clinic.view', 'clinic.write', 'lasik.write'] as $permission) {
            Role::findByName('admin')->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }
    }

    private function assertStatus(string $expected, Booking $booking): void
    {
        $this->assertSame($expected, (string) $booking->fresh()->status);
    }

    public function test_an_unpaid_booking_cannot_be_completed_until_it_is_paid(): void
    {
        $booking = $this->book($this->service(Department::Clinic, 1000));
        $this->moveTo($booking, 'confirmed', 'in_progress');

        $this->patch("/booking/{$booking->id}/status", ['status' => 'completed'])->assertSessionHasErrors('status');
        $this->assertStatus('in_progress', $booking);

        $this->pay($booking, 1000);
        $this->moveTo($booking, 'completed');

        $this->assertStatus('completed', $booking);
        $this->assertDues(500, $this->doctor);
    }

    public function test_one_payment_below_the_price_completes_and_leaves_the_rest_on_the_doctor(): void
    {
        $booking = $this->book($this->service(Department::Clinic, 1000));
        $this->pay($booking, 400);
        $this->complete($booking);

        $this->assertStatus('completed', $booking);
        $this->assertDues(-400, $this->doctor);
    }

    public function test_a_zero_payment_completes_and_puts_the_cost_on_the_doctor(): void
    {
        $booking = $this->book($this->service(Department::Clinic, 1000));
        $this->pay($booking, 0);
        $this->complete($booking);

        $this->assertStatus('completed', $booking);
        $this->assertDues(-1000, $this->doctor);
    }

    public function test_a_free_booking_completes_without_a_payment(): void
    {
        $booking = $this->book($this->service(Department::Clinic, 1000), ['discount' => 1000]);
        $this->complete($booking);

        $this->assertStatus('completed', $booking);
    }

    public function test_an_insurance_booking_still_completes_before_the_patient_share_is_paid(): void
    {
        $booking = $this->bookInsurance($this->service(Department::Clinic, 1000), 800, 100);
        $this->complete($booking);

        $this->assertStatus('completed', $booking);
        $this->assertDues(100, $this->doctor);
    }

    public function test_an_operation_is_not_completed_from_its_screen_before_payment(): void
    {
        foreach ([Department::Surgery, Department::Lasik] as $dept) {
            $booking = $this->book($this->service($dept, 1000));
            $surgery = Surgery::where('booking_id', $booking->id)->firstOrFail();

            foreach (['prep', 'in_progress'] as $status) {
                $this->patch("/{$dept->value}/{$surgery->id}/status", ['status' => $status])->assertSessionHasNoErrors();
            }

            $this->patch("/{$dept->value}/{$surgery->id}/status", ['status' => 'completed'])->assertSessionHasErrors('status');
            $this->assertSame('in_progress', (string) $surgery->fresh()->status);
            $this->assertStatus('waiting', $booking);

            $this->pay($booking, 1000);
            $this->patch("/{$dept->value}/{$surgery->id}/status", ['status' => 'completed'])->assertSessionHasNoErrors();
            $this->assertStatus('completed_electronic', $booking);
        }
    }

    public function test_the_edit_form_cannot_complete_an_unpaid_booking(): void
    {
        $booking = $this->book($this->service(Department::Clinic, 1000));

        $this->put("/booking/{$booking->id}", $this->editPayload($booking, ['status' => 'completed']))->assertSessionHasErrors('status');
        $this->assertStatus('waiting', $booking);

        $this->edit($booking, ['status' => 'completed', 'paid_amount' => 1000]);
        $this->assertStatus('completed', $booking);
    }

    public function test_an_older_completed_unpaid_booking_can_still_be_edited(): void
    {
        $booking = $this->book($this->service(Department::Clinic, 1000));
        $booking->update(['status' => 'completed']);

        $this->edit($booking, ['patient_name' => 'اسم جديد']);

        $this->assertSame('اسم جديد', $booking->fresh()->patient_name);
    }

    public function test_the_clinic_sheet_is_saved_but_only_a_paid_visit_is_completed(): void
    {
        $booking = $this->book($this->service(Department::Clinic, 1000));

        $this->post("/clinic/{$booking->id}/sheet", ['booking_id' => $booking->id, 'diagnosis' => 'تشخيص'])->assertSessionHasNoErrors()->assertSessionHas('warning');
        $this->assertSame('تشخيص', ClinicSheet::where('booking_id', $booking->id)->value('diagnosis'));
        $this->assertStatus('waiting', $booking);

        $this->pay($booking, 1000);
        $this->post("/clinic/{$booking->id}/sheet", ['booking_id' => $booking->id, 'diagnosis' => 'تشخيص'])->assertSessionHasNoErrors()->assertSessionMissing('warning');
        $this->assertStatus('completed', $booking);
    }

    public function test_the_assistant_tool_cannot_complete_an_unpaid_booking(): void
    {
        $booking = $this->book($this->service(Department::Clinic, 1000));
        $this->moveTo($booking, 'confirmed', 'in_progress');

        $result = (string) app(UpdateBookingStatus::class)->handle(new Request(['booking_id' => $booking->id, 'status' => 'completed']));

        $this->assertStringContainsString('قبل الدفع', $result);
        $this->assertStatus('in_progress', $booking);
    }
}
