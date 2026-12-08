<?php

namespace Tests\Feature\Mcp;

use App\Ai\Tools\GetDoctorDues;
use App\Ai\Tools\RecordDoctorPayment;
use App\Ai\Tools\SearchPatients;
use App\Mcp\Servers\HospitalServer;
use App\Mcp\Tools\BridgedTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Mcp\Server\Testing\TestListResponse;
use Modules\Booking\Models\Booking;
use Modules\Doctor\Models\Doctor;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class HospitalServerTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_tool_list_only_shows_what_the_token_owner_may_run(): void
    {
        $user = $this->userWith(['assistant.use', 'booking.view']);

        $names = $this->toolNames(HospitalServer::actingAs($user)->tools());

        $this->assertContains('search_patients', $names);
        $this->assertContains('search_bookings', $names);
        $this->assertContains('list_options', $names);
        $this->assertNotContains('get_doctor_dues', $names);
        $this->assertNotContains('record_doctor_payment', $names);
        $this->assertNotContains('ask_user_choice', $names);
    }

    public function test_write_tools_are_flagged_destructive_and_read_tools_read_only(): void
    {
        $this->assertTrue((new BridgedTool(new RecordDoctorPayment))->annotations()['destructiveHint']);
        $this->assertTrue((new BridgedTool(new SearchPatients))->annotations()['readOnlyHint']);
    }

    public function test_a_read_tool_returns_the_same_data_as_the_assistant(): void
    {
        $user = $this->userWith(['assistant.use', 'booking.view']);

        Booking::create([
            'file_no' => 'MRN-77',
            'patient_name' => 'كريم حسن',
            'dept' => 'clinic',
            'visit_date' => '2026-11-01',
            'price' => 100,
            'pay_method' => 'cash',
            'pay_status' => 'unpaid',
            'status' => 'completed',
        ]);

        HospitalServer::actingAs($user)
            ->tool(new BridgedTool(new SearchPatients), ['query' => 'كريم'])
            ->assertOk()
            ->assertSee('MRN-77');
    }

    public function test_doctor_dues_are_available_to_users_with_the_dues_permission(): void
    {
        $user = $this->userWith(['assistant.use', 'drpayments.view']);
        $doctor = Doctor::create(['name' => 'د. رانيا', 'fee_type' => 'percentage', 'fee_value' => 40]);

        HospitalServer::actingAs($user)
            ->tool(new BridgedTool(new GetDoctorDues), ['doctor_id' => $doctor->id])
            ->assertOk()
            ->assertSee('net_due');
    }

    public function test_a_tool_the_user_may_not_run_returns_an_error(): void
    {
        $user = $this->userWith(['assistant.use']);

        HospitalServer::actingAs($user)
            ->tool(new BridgedTool(new GetDoctorDues), ['doctor_name' => 'x'])
            ->assertHasErrors();
    }

    public function test_validation_failures_come_back_as_tool_errors(): void
    {
        $user = $this->userWith(['assistant.use', 'booking.view']);

        HospitalServer::actingAs($user)
            ->tool(new BridgedTool(new SearchPatients), ['query' => 'x'])
            ->assertHasErrors();
    }

    public function test_the_http_endpoint_requires_a_token(): void
    {
        $this->postJson('/mcp/hospital', $this->listToolsRequest())->assertUnauthorized();
    }

    public function test_the_http_endpoint_lists_tools_for_a_valid_token(): void
    {
        $user = $this->userWith(['assistant.use', 'booking.view']);
        $token = $user->createToken('claude')->plainTextToken;

        $this->withToken($token)
            ->postJson('/mcp/hospital', $this->listToolsRequest())
            ->assertOk()
            ->assertJsonFragment(['name' => 'search_patients']);
    }

    public function test_the_http_endpoint_refuses_tokens_of_users_without_assistant_access(): void
    {
        $user = $this->userWith(['booking.view']);
        $token = $user->createToken('claude')->plainTextToken;

        $this->withToken($token)
            ->postJson('/mcp/hospital', $this->listToolsRequest())
            ->assertForbidden();
    }

    /**
     * @return array<string, mixed>
     */
    private function listToolsRequest(): array
    {
        return ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []];
    }

    /**
     * @return list<string>
     */
    private function toolNames(TestListResponse $response): array
    {
        return array_column((fn (): array => $this->items)->call($response), 'name');
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function userWith(array $permissions): User
    {
        $user = User::factory()->create();

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
            $user->givePermissionTo($permission);
        }

        return $user;
    }
}
