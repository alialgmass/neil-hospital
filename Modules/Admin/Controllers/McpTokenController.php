<?php

namespace Modules\Admin\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Admin\Http\Requests\StoreMcpTokenRequest;

/**
 * Personal access tokens that connect Claude (Claude Code / Claude Desktop)
 * to the hospital MCP server. A token acts as its owner, with their own
 * permissions, and is shown in full only once, right after it is created.
 */
class McpTokenController extends Controller
{
    /** The Sanctum ability every MCP token carries. */
    public const ABILITY = 'mcp';

    public function index(Request $request): Response
    {
        return Inertia::render('settings/Mcp', [
            'tokens' => $request->user()->tokens()
                ->latest()
                ->get(['id', 'name', 'last_used_at', 'created_at'])
                ->map(fn (PersonalAccessToken $token): array => [
                    'id' => $token->id,
                    'name' => $token->name,
                    'last_used_at' => $token->last_used_at?->toIso8601String(),
                    'created_at' => $token->created_at?->toIso8601String(),
                ])
                ->all(),
            'newToken' => $request->session()->get('mcp_token'),
            'serverUrl' => url('/mcp/hospital'),
        ]);
    }

    public function store(StoreMcpTokenRequest $request): RedirectResponse
    {
        $token = $request->user()->createToken($request->validated('name'), [self::ABILITY]);

        return to_route('mcp.index')
            ->with('mcp_token', $token->plainTextToken)
            ->with('success', 'تم إنشاء المفتاح. انسخه الآن — لن يظهر مرة أخرى.');
    }

    public function destroy(Request $request, int $token): RedirectResponse
    {
        $request->user()->tokens()->whereKey($token)->firstOrFail()->delete();

        return back()->with('success', 'تم إلغاء المفتاح.');
    }
}
