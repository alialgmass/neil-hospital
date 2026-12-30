<?php

namespace Tests\Feature\Surgery;

use App\Enums\Department;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Booking\Models\Booking;
use Modules\Doctor\Models\BookingDoctorDelegation;
use Modules\Surgery\Models\OrBed;
use Modules\Surgery\Models\Surgery;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\Feature\Booking\BookingLedgerHelpers;
use Tests\TestCase;

/** A booked service always reaches its department's screen, and stays there. */
class BookedServiceOnScreensTest extends TestCase
{
    use BookingLedgerHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBookingLedger();

        foreach (['surgery.view', 'lasik.view', 'laser.view', 'laser.write', 'lasik.write', 'labs.view'] as $permission) {
            auth()->user()->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }
    }

    /** @return array<string, array{Department}> */
    public static function operationDepartments(): array
    {
        return ['surgery' => [Department::Surgery], 'lasik' => [Department::Lasik], 'laser' => [Department::Laser]];
    }

    #[DataProvider('operationDepartments')]
    public function test_a_booking_shows_its_service_on_its_screen_and_after_an_edit(Department $dept): void
    {
        $service = $this->service($dept, 1000);
        $booking = $this->book($service);

        $this->assertShown($dept, $booking, $service->name);

        $this->edit($booking, ['patient_name' => 'اسم جديد', 'bed_id' => $this->caseOf($booking)->or_bed_id]);

        $this->assertShown($dept, $booking, $service->name);
    }

    public function test_editing_a_booking_keeps_what_the_operations_staff_recorded(): void
    {
        $booking = $this->book($this->service(Department::Surgery, 1000));
        $this->delegateTo($booking, 100);
        $case = $this->caseOf($booking);
        $case->update(['anaesthesia' => 'local', 'pre_op_notes' => 'ملاحظة', 'scheduled_at' => '2026-12-27 15:00', 'status' => 'prep', 'procedure' => 'فاكو']);

        $this->edit($booking, ['patient_phone' => '0100', 'bed_id' => $case->or_bed_id]);

        $case->refresh();
        $this->assertSame('فاكو', $case->procedure);
        $this->assertSame('ملاحظة', $case->pre_op_notes);
        $this->assertSame('local', $case->anaesthesia->value);
        $this->assertSame('prep', (string) $case->status);
        $this->assertSame('2026-12-27 15:00', $case->scheduled_at->format('Y-m-d H:i'));
        $this->assertSame(1, BookingDoctorDelegation::where('booking_id', $booking->id)->count());

        $this->edit($booking, ['visit_date' => '2026-12-29', 'bed_id' => $case->or_bed_id]);
        $this->assertSame('2026-12-29 15:00', $case->refresh()->scheduled_at->format('Y-m-d H:i'));
    }

    public function test_changing_the_service_changes_it_on_the_screen(): void
    {
        $booking = $this->book($this->service(Department::Surgery, 1000));
        $other = $this->service(Department::Surgery, 2000, ['name' => 'شبكية']);

        $this->edit($booking, ['service_id' => $other->id, 'bed_id' => $this->caseOf($booking)->or_bed_id]);

        $this->assertShown(Department::Surgery, $booking, 'شبكية');
    }

    public function test_moving_a_booking_to_another_department_moves_its_case(): void
    {
        $booking = $this->book($this->service(Department::Surgery, 1000));
        $lasik = $this->service(Department::Lasik, 1500);

        $this->edit($booking, ['dept' => 'lasik', 'service_id' => $lasik->id, 'bed_id' => $this->caseOf($booking)->or_bed_id]);

        $this->assertShown(Department::Lasik, $booking, $lasik->name);
        $this->get('/surgery')->assertInertia(fn ($page) => $page->has('surgeries.data', 0));

        $clinic = $this->service(Department::Clinic, 200);
        $this->edit($booking, ['dept' => 'clinic', 'service_id' => $clinic->id]);
        $this->assertSame('cancelled', (string) $this->caseOf($booking)->status);

        $laser = $this->service(Department::Laser, 300);
        $this->edit($booking, ['dept' => 'laser', 'service_id' => $laser->id]);
        $this->assertSame('scheduled', (string) $this->caseOf($booking)->status);
        $this->assertNull($this->caseOf($booking)->or_bed_id);
        $this->assertShown(Department::Laser, $booking, $laser->name);
    }

    public function test_editing_a_clinic_visit_transferred_to_surgery_keeps_its_case(): void
    {
        $booking = $this->book($this->service(Department::Clinic, 200));
        $this->post('/surgery', ['booking_id' => $booking->id, 'dept' => 'surgery', 'procedure' => 'فاكو'])->assertSessionHasNoErrors();

        $this->edit($booking, ['patient_phone' => '0100']);

        $this->assertSame('scheduled', (string) $this->caseOf($booking)->status);
        $this->assertSame('فاكو', $this->caseOf($booking)->procedure);
    }

    public function test_a_case_without_a_bed_can_still_be_given_one_and_keeps_its_service(): void
    {
        $service = $this->service(Department::Surgery, 1000);
        $booking = $this->book($service);
        $bedId = $this->caseOf($booking)->or_bed_id;

        $this->get('/surgery')->assertInertia(fn ($page) => $page->has('bookings', 0));

        $this->caseOf($booking)->update(['or_bed_id' => null]);
        $this->get('/surgery')->assertInertia(fn ($page) => $page
            ->where('bookings.0.id', $booking->id)
            ->where('bookings.0.service_name', $service->name));

        // The schedule form as sent when only the booking, bed and time are filled.
        $this->post('/surgery', [
            'booking_id' => $booking->id, 'dept' => 'surgery', 'or_bed_id' => $bedId, 'scheduled_at' => '2026-12-27 12:00',
            'surgeon_id' => '', 'eye' => '', 'procedure' => '', 'delegations' => [],
        ])->assertSessionHasNoErrors();

        $case = $this->caseOf($booking);
        $this->assertSame($bedId, $case->or_bed_id);
        $this->assertSame($service->name, $case->procedure);
        $this->assertSame($this->doctor->id, $case->surgeon_id);
        $this->assertSame('OD', $case->eye->value);
    }

    public function test_a_new_booking_is_not_listed_after_older_scheduled_cases(): void
    {
        $old = $this->book($this->service(Department::Surgery, 1000));
        $this->caseOf($old)->update(['scheduled_at' => '2026-12-01 10:00']);
        $new = $this->book($this->service(Department::Surgery, 1000));

        $this->get('/surgery')->assertInertia(fn ($page) => $page->where('surgeries.data.0.booking.id', $new->id));
    }

    public function test_deleting_a_booking_takes_its_case_off_the_screen_and_the_bed(): void
    {
        $booking = $this->book($this->service(Department::Surgery, 1000));
        $bed = OrBed::sole();
        $this->assertFalse(OrBed::free()->whereKey($bed->id)->exists());

        // SQLite cascades the row away; production has no foreign keys and
        // keeps it, so what matters is the status it is left with.
        $lastStatus = null;
        Surgery::updated(function (Surgery $case) use (&$lastStatus): void {
            $lastStatus = (string) $case->status;
        });

        $this->delete("/booking/{$booking->id}")->assertRedirect();

        $this->assertModelMissing($booking);
        $this->assertSame('cancelled', $lastStatus);
        $this->assertTrue(OrBed::free()->whereKey($bed->id)->exists());
        $this->get('/surgery')->assertInertia(fn ($page) => $page->has('surgeries.data', 0));
    }

    public function test_a_case_left_without_its_booking_is_not_shown(): void
    {
        $booking = $this->book($this->service(Department::Surgery, 1000));
        $case = $this->caseOf($booking);

        // What an old deletion left behind: an open case on a bed, no booking.
        DB::statement('PRAGMA defer_foreign_keys = ON');
        $case->update(['booking_id' => (string) Str::ulid()]);

        $this->get('/surgery')->assertInertia(fn ($page) => $page
            ->has('surgeries.data', 0)
            ->where('orRooms.0.beds.0.surgery', null));
        $this->assertTrue(OrBed::free()->whereKey($case->or_bed_id)->exists());
    }

    public function test_a_laser_case_closes_with_its_booking(): void
    {
        $booking = $this->book($this->service(Department::Laser, 500));

        $this->pay($booking, 100);
        $this->complete($booking);

        $this->assertSame('completed', (string) $this->caseOf($booking)->status);
    }

    public function test_the_labs_queue_carries_the_service(): void
    {
        $service = $this->service(Department::Labs, 300);
        $this->book($service, ['service_ids' => [$service->id]]);

        $this->get('/labs')->assertInertia(fn ($page) => $page->where('queue.data.0.service_name', $service->name));
    }

    public function test_the_repair_command_only_writes_with_apply(): void
    {
        $laser = $this->book($this->service(Department::Laser, 500));
        $surgery = $this->book($this->service(Department::Surgery, 1000));
        $this->caseOf($laser)->delete();
        $this->caseOf($surgery)->update(['procedure' => null]);

        $this->artisan('surgery:sync-booking-cases')->assertSuccessful();
        $this->assertSame(0, Surgery::where('booking_id', $laser->id)->count());

        $this->artisan('surgery:sync-booking-cases', ['--apply' => true])->assertSuccessful();
        $this->artisan('surgery:sync-booking-cases', ['--apply' => true])->assertSuccessful();

        $this->assertShown(Department::Laser, $laser, $laser->service_name);
        $this->assertSame($surgery->service_name, $this->caseOf($surgery)->procedure);
        $this->assertSame(2, Surgery::count());
    }

    private function caseOf(Booking $booking): Surgery
    {
        return Surgery::where('booking_id', $booking->id)->sole();
    }

    private function assertShown(Department $dept, Booking $booking, string $serviceName): void
    {
        $this->get("/{$dept->value}")->assertOk()->assertInertia(fn ($page) => $page
            ->has('surgeries.data', 1)
            ->where('surgeries.data.0.booking.id', $booking->id)
            ->where('surgeries.data.0.booking.service_name', $serviceName)
            ->where('surgeries.data.0.procedure', $serviceName));
    }
}
