<?php

namespace Tests\Feature\Mcp;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class McpTokenTest extends TestCase
{
    use RefreshDatabase;

    public function test_users_without_assistant_access_cannot_open_the_page(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('mcp.index'))
            ->assertForbidden();
    }

    public function test_a_created_token_is_shown_once_and_listed(): void
    {
        $user = $this->assistantUser();

        $this->actingAs($user)
            ->post(route('mcp.store'), ['name' => 'لابتوب المكتب'])
            ->assertRedirect(route('mcp.index'));

        $this->assertSame(1, $user->tokens()->count());

        $this->actingAs($user)
            ->withSession(['mcp_token' => '1|plain-token'])
            ->get(route('mcp.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/Mcp')
                ->where('newToken', '1|plain-token')
                ->where('tokens.0.name', 'لابتوب المكتب')
                ->where('serverUrl', url('/mcp/hospital')));
    }

    public function test_a_token_name_is_required(): void
    {
        $this->actingAs($this->assistantUser())
            ->post(route('mcp.store'), ['name' => ''])
            ->assertSessionHasErrors('name');
    }

    public function test_a_user_can_revoke_only_their_own_tokens(): void
    {
        $owner = $this->assistantUser();
        $other = $this->assistantUser();
        $token = $owner->createToken('Claude')->accessToken;

        $this->actingAs($other)
            ->delete(route('mcp.destroy', $token->id))
            ->assertNotFound();

        $this->actingAs($owner)
            ->delete(route('mcp.destroy', $token->id))
            ->assertRedirect();

        $this->assertSame(0, $owner->tokens()->count());
    }

    private function assistantUser(): User
    {
        $user = User::factory()->create();

        Permission::firstOrCreate(['name' => 'assistant.use', 'guard_name' => 'web']);
        $user->givePermissionTo('assistant.use');

        return $user;
    }
}
