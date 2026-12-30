<?php

namespace Tests\Feature;

use App\Ai\Agents\HospitalAssistant;
use App\Ai\Tools\AskUserChoice;
use App\Ai\Tools\CreateBooking;
use App\Ai\Tools\CreateTreasuryEntry;
use App\Ai\Tools\ListOptions;
use App\Ai\Tools\UpdateBookingStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Responses\AgentResponse;
use Modules\Admin\Models\AiProvider;
use Modules\Admin\Services\AiProviderService;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AiAssistantTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_cannot_use_the_assistant(): void
    {
        $this->post(route('assistant.chat'))->assertRedirect(route('login'));
    }

    public function test_users_without_permission_are_forbidden_from_the_assistant(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson(route('assistant.chat'), ['messages' => []])
            ->assertForbidden();
    }

    public function test_assistant_returns_422_when_no_provider_is_active(): void
    {
        $user = $this->userWithPermissions(['assistant.use']);

        $this->actingAs($user)
            ->postJson(route('assistant.chat'), $this->chatPayload('مرحبا'))
            ->assertStatus(422)
            ->assertJsonPath(
                'message',
                'لم يتم إعداد مزوّد ذكاء اصطناعي بعد. اضبطه من إعدادات المساعد.',
            );
    }

    public function test_admins_can_view_the_ai_settings_page(): void
    {
        $user = $this->userWithPermissions(['settings.manage']);

        $this->actingAs($user)
            ->get(route('ai.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/Ai')
                ->has('providers')
                ->has('drivers')
                ->where('hasActiveProvider', false));
    }

    public function test_users_without_settings_permission_cannot_view_ai_settings(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('ai.index'))
            ->assertForbidden();
    }

    public function test_a_provider_can_be_created_with_an_encrypted_key(): void
    {
        $user = $this->userWithPermissions(['settings.manage']);

        $this->actingAs($user)
            ->post(route('ai.store'), [
                'name' => 'OpenAI Main',
                'driver' => 'openai',
                'model' => 'gpt-4o-mini',
                'api_key' => 'sk-secret-value',
            ])
            ->assertRedirect();

        $provider = AiProvider::firstOrFail();

        $this->assertSame('OpenAI Main', $provider->name);
        $this->assertSame('sk-secret-value', $provider->api_key);
        $this->assertTrue($provider->is_active, 'First provider should become active automatically.');
        $this->assertNotSame('sk-secret-value', DB::table('ai_providers')->value('api_key'));
    }

    public function test_api_key_is_required_for_cloud_drivers(): void
    {
        $user = $this->userWithPermissions(['settings.manage']);

        $this->actingAs($user)
            ->post(route('ai.store'), [
                'name' => 'No Key',
                'driver' => 'openai',
            ])
            ->assertSessionHasErrors('api_key');
    }

    public function test_only_one_provider_stays_active_when_activating_another(): void
    {
        $user = $this->userWithPermissions(['settings.manage']);

        $first = AiProvider::create([
            'name' => 'First',
            'driver' => 'openai',
            'api_key' => 'sk-first',
            'is_active' => true,
        ]);

        $second = AiProvider::create([
            'name' => 'Second',
            'driver' => 'anthropic',
            'api_key' => 'sk-second',
            'is_active' => false,
        ]);

        $this->actingAs($user)
            ->post(route('ai.activate', $second))
            ->assertRedirect();

        $this->assertFalse($first->refresh()->is_active);
        $this->assertTrue($second->refresh()->is_active);
        $this->assertSame($second->id, app(AiProviderService::class)->active()?->id);
    }

    public function test_agent_resolves_the_active_database_provider(): void
    {
        AiProvider::create([
            'name' => 'Runtime',
            'driver' => 'openai',
            'model' => 'gpt-4o-mini',
            'api_key' => 'sk-runtime',
            'is_active' => true,
        ]);

        $agent = new HospitalAssistant;

        $this->assertSame(AiProviderService::RUNTIME, $agent->provider());
        $this->assertSame('gpt-4o-mini', $agent->model());
    }

    public function test_agent_exposes_read_and_write_tools(): void
    {
        $this->actingAs($this->userWithPermissions([
            'reports.financial', 'reports.clinical', 'booking.view', 'booking.create', 'booking.edit',
            'treasury.view', 'treasury.write', 'inventory.view', 'hr.view', 'drpayments.view', 'drpayments.write',
        ]));

        $tools = (new HospitalAssistant)->tools();

        $this->assertCount(count(HospitalAssistant::allTools()), $tools);
        $this->assertTrue(collect($tools)->contains(fn ($tool) => $tool instanceof ListOptions));
        $this->assertTrue(collect($tools)->contains(fn ($tool) => $tool instanceof AskUserChoice));
    }

    public function test_choice_tool_pauses_for_approval(): void
    {
        $this->assertInstanceOf(Approvable::class, new AskUserChoice);
    }

    public function test_write_tools_require_approval(): void
    {
        $this->assertInstanceOf(Approvable::class, new UpdateBookingStatus);
        $this->assertInstanceOf(Approvable::class, new CreateBooking);
        $this->assertInstanceOf(Approvable::class, new CreateTreasuryEntry);
    }

    public function test_assistant_streams_a_choice_approval_request(): void
    {
        AiProvider::create([
            'name' => 'Runtime',
            'driver' => 'openai',
            'model' => 'gpt-4o-mini',
            'api_key' => 'sk-runtime',
            'is_active' => true,
        ]);

        HospitalAssistant::fake([
            AgentResponse::fakeWithPendingApprovals([
                new PendingApproval(
                    id: 'call_choice',
                    tool: 'AskUserChoice',
                    arguments: [
                        'question' => 'اختر القسم',
                        'options' => [
                            ['value' => 'clinic', 'label' => 'العيادة'],
                            ['value' => 'labs', 'label' => 'المعمل'],
                        ],
                        'multiple' => false,
                    ],
                    reason: 'اختر من القائمة.',
                ),
            ]),
        ]);

        $user = $this->userWithPermissions(['assistant.use']);

        $response = $this->actingAs($user)->postJson(route('assistant.chat'), $this->chatPayload('احجز مريض'));

        $response->assertOk();

        $content = $response->streamedContent();

        $this->assertStringContainsString('AskUserChoice', $content);
        $this->assertStringContainsString('tool-approval-request', $content);
        $this->assertStringContainsString('clinic', $content);
    }

    /**
     * @return array<string, mixed>
     */
    private function chatPayload(string $text): array
    {
        return [
            'id' => (string) Str::uuid7(),
            'messages' => [
                [
                    'id' => 'msg-1',
                    'role' => 'user',
                    'parts' => [['type' => 'text', 'text' => $text]],
                ],
            ],
        ];
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function userWithPermissions(array $permissions): User
    {
        $user = User::factory()->create();

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
            $user->givePermissionTo($permission);
        }

        return $user;
    }
}
