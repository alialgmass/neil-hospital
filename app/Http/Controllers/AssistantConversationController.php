<?php

namespace App\Http\Controllers;

use App\Ai\Agents\HospitalAssistant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;
use Laravel\Ai\Vercel\Vercel;

class AssistantConversationController extends Controller
{
    /** How many recent conversations the history list shows. */
    private const LIST_LIMIT = 20;

    /** How many of a conversation's newest messages are sent back to the UI. */
    private const MESSAGE_LIMIT = 100;

    public function index(Request $request): JsonResponse
    {
        $conversations = $this->ownedBy($request->user())
            ->latest('updated_at')
            ->limit(self::LIST_LIMIT)
            ->get(['id', 'title', 'updated_at']);

        return response()->json([
            'conversations' => $conversations->map(fn (Conversation $conversation): array => [
                'id' => $conversation->id,
                'title' => $conversation->title,
                'updated_at' => $conversation->updated_at?->toIso8601String(),
            ])->all(),
        ]);
    }

    public function show(Request $request, string $conversation): JsonResponse
    {
        $record = $this->ownedBy($request->user())->findOrFail($conversation);

        $messages = ConversationMessage::query()
            ->where('conversation_id', $record->id)
            ->where('agent', HospitalAssistant::class)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::MESSAGE_LIMIT)
            ->get()
            ->reverse()
            ->values();

        return response()->json([
            'id' => $record->id,
            'title' => $record->title,
            'messages' => Vercel::toUiMessages($messages),
        ]);
    }

    public function destroy(Request $request, string $conversation): JsonResponse
    {
        $record = $this->ownedBy($request->user())->findOrFail($conversation);

        DB::transaction(function () use ($record): void {
            ConversationMessage::query()->where('conversation_id', $record->id)->delete();
            $record->delete();
        });

        return response()->json(['deleted' => true]);
    }

    /**
     * @return Builder<Conversation>
     */
    private function ownedBy(object $user): Builder
    {
        return Conversation::query()
            ->where('participant_type', Conversation::participantType($user))
            ->where('participant_id', Conversation::participantKey($user));
    }
}
