<?php

namespace Tests\Feature\Mcp;

use App\Ai\Tools\CreateBooking;
use App\Ai\Tools\ListOptions;
use App\Enums\Department;
use App\Mcp\Servers\HospitalServer;
use App\Mcp\Tools\BridgedTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Mcp\Server\Testing\TestResponse;
use Modules\Booking\Models\Booking;
use Modules\Booking\Models\Service;
use Modules\Surgery\Models\OrBed;
use Modules\Surgery\Models\OrRoom;
use Modules\Surgery\Models\Surgery;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** A booking made over MCP is as complete as one made on the booking form. */
class CreateBookingToolTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private OrBed $bed;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();

        foreach (['assistant.use', 'booking.create', 'surgery.view', 'lasik.view', 'laser.view', 'labs.view'] as $permission) {
            $this->user->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }

        $this->bed = OrBed::create(['room_id' => OrRoom::create(['name' => 'غرفة 1'])->id, 'bed_number' => 1]);
    }

    /** @return array<string, array{Department}> */
    public static function operationDepartments(): array
    {
        return ['surgery' => [Department::Surgery], 'lasik' => [Department::Lasik], 'laser' => [Department::Laser]];
    }

    #[DataProvider('operationDepartments')]
    public function test_an_operation_shows_on_its_screen_with_service_eye_and_bed(Department $dept): void
    {
        $service = $this->service($dept);

        $this->create($dept, ['service_id' => $service->id, 'eye_side' => 'OU', 'bed_id' => $this->bed->id])
            ->assertOk()
            ->assertSee($service->name);

        $this->assertEquals(1800, Booking::sole()->price);

        $this->actingAs($this->user)->get("/{$dept->value}")->assertInertia(fn ($page) => $page
            ->where('surgeries.data.0.procedure', $service->name)
            ->where('surgeries.data.0.booking.service_name', $service->name)
            ->where('surgeries.data.0.eye', 'OU')
            ->where('surgeries.data.0.or_bed_id', $dept->usesBeds() ? $this->bed->id : null)
            ->where('orRooms.0.beds.0.surgery', fn (mixed $case): bool => ($case['id'] ?? null) === ($dept->usesBeds() ? Surgery::sole()->id : null)));
    }

    public function test_labs_services_are_all_recorded_and_shown(): void
    {
        $first = $this->service(Department::Labs, 'رسم قرنية');
        $second = $this->service(Department::Labs, 'مجال إبصار');

        $this->create(Department::Labs, ['service_ids' => [$first->id, $second->id]])->assertOk();

        $this->assertSame(2, Booking::sole()->services()->count());
        $this->actingAs($this->user)->get('/labs?date=2026-12-27')
            ->assertInertia(fn ($page) => $page->where('queue.data.0.service_name', 'رسم قرنية، مجال إبصار'));
    }

    public function test_a_single_labs_service_gets_its_line(): void
    {
        $this->create(Department::Labs, ['service_id' => $this->service(Department::Labs)->id])->assertOk();

        $this->assertSame(1, Booking::sole()->services()->count());
    }

    public function test_a_booking_that_would_not_show_correctly_is_refused(): void
    {
        $surgery = $this->service(Department::Surgery);
        $lasik = $this->service(Department::Lasik);

        $this->create(Department::Laser)->assertHasErrors();
        $this->create(Department::Surgery, ['service_id' => $lasik->id, 'bed_id' => $this->bed->id])->assertHasErrors();
        $this->create(Department::Surgery, ['service_id' => $surgery->id])->assertHasErrors();
        $this->create(Department::Surgery, ['service_id' => $surgery->id, 'bed_id' => $this->bed->id, 'eye_side' => null])->assertHasErrors();
        $this->create(Department::Surgery, ['service_ids' => [$surgery->id], 'service_id' => $surgery->id, 'bed_id' => $this->bed->id])->assertHasErrors();

        $this->assertSame(0, Booking::count());
        $this->assertSame(0, Surgery::count());
    }

    public function test_only_free_beds_are_offered_and_accepted(): void
    {
        $this->beds()->assertSee('غرفة 1');

        $arguments = ['service_id' => $this->service(Department::Surgery)->id, 'bed_id' => $this->bed->id];
        $this->create(Department::Surgery, $arguments)->assertOk();

        $this->beds()->assertDontSee('غرفة 1');
        $this->create(Department::Surgery, $arguments)->assertHasErrors();
        $this->assertSame(1, Booking::count());
    }

    public function test_a_clinic_visit_does_not_need_a_service(): void
    {
        $this->create(Department::Clinic)->assertOk();
    }

    private function service(Department $dept, ?string $name = null): Service
    {
        return Service::create([
            'name' => $name ?? "خدمة {$dept->value}", 'dept' => $dept->value, 'price' => 1000, 'ins_price' => 1000,
            'one_eye_price' => 1000, 'both_eyes_price' => 1800, 'status' => 'active',
        ]);
    }

    /** @param  array<string, mixed>  $arguments */
    private function create(Department $dept, array $arguments = []): TestResponse
    {
        return HospitalServer::actingAs($this->user)->tool(new BridgedTool(new CreateBooking), array_filter([
            'patient_name' => 'مريض', 'dept' => $dept->value, 'visit_date' => '2026-12-27', 'eye_side' => 'OD', ...$arguments,
        ], fn (mixed $value): bool => $value !== null));
    }

    private function beds(): TestResponse
    {
        return HospitalServer::actingAs($this->user)->tool(new BridgedTool(new ListOptions), ['type' => 'beds']);
    }
}
