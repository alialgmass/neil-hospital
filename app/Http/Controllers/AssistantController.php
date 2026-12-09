<?php

namespace App\Http\Controllers;

use App\Ai\Agents\HospitalAssistant;
use App\Ai\Tools\AskUserChoice;
use App\Http\Requests\AssistantChatRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Ai\Approvals\Decision;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Vercel\Vercel;
use Modules\Admin\Services\AiProviderService;
use Symfony\Component\HttpFoundation\Response;

class AssistantController extends Controller
{
    public function __construct(private readonly ConversationStore $store) {}

    /**
     * Run one assistant turn. The client sends only its newest message; the
     * history comes from the stored conversation, so it can neither grow
     * the request nor be rewritten — and an approval only ever runs a tool
     * call the assistant itself stored as pending, with its stored input.
     */
    public function __invoke(AssistantChatRequest $request, AiProviderService $providers): Response
    {
        if ($providers->active() === null) {
            return response()->json([
                'message' => 'لم يتم إعداد مزوّد ذكاء اصطناعي بعد. اضبطه من إعدادات المساعد.',
                'code' => 'provider_missing',
            ], 422);
        }

        $user = $request->user();
        $conversationId = $request->conversationId();
        $message = $request->latestMessage();

        $this->openConversation($conversationId, $user, $message);

        $input = $message['role'] === 'assistant'
            ? $this->decisionsFor($conversationId, $message)
            : Vercel::fromUiMessage($message);

        abort_if($input instanceof UserMessage && blank($input->content), 422, 'اكتب رسالة أولًا.');

        $chat = Vercel::chat([$message]);

        return (new HospitalAssistant)
            ->continue($conversationId, as: $user)
            ->stream($input)
            ->usingProtocol($chat->protocol())
            ->toResponse($request);
    }

    /**
     * Create the conversation on its first message, under the client's UUID,
     * titled from that message — no extra model call for a title. A UUID that
     * belongs to someone else is refused.
     *
     * @param  array<string, mixed>  $message
     */
    private function openConversation(string $conversationId, object $user, array $message): void
    {
        $conversation = Conversation::query()->find($conversationId);

        if ($conversation !== null) {
            abort_unless(
                $conversation->participant_type === Conversation::participantType($user)
                    && (string) $conversation->participant_id === (string) Conversation::participantKey($user),
                403,
            );

            return;
        }

        abort_if($message['role'] !== 'user', 409, 'انتهت هذه المحادثة. ابدأ محادثة جديدة.');

        $text = collect($message['parts'] ?? [])->where('type', 'text')->pluck('text')->implode(' ');

        $this->store->storeConversation(
            Conversation::participantType($user),
            Conversation::participantKey($user),
            Str::limit(trim($text) !== '' ? trim($text) : 'محادثة جديدة', 80, preserveWords: true),
            $conversationId,
        );
    }

    /**
     * The user's decisions on the tool calls the stored conversation is
     * paused on. Only the approved/rejected flag is taken from the client,
     * plus — for AskUserChoice alone — the option picked, validated by the
     * tool against the stored options.
     *
     * @param  array<string, mixed>  $message
     */
    private function decisionsFor(string $conversationId, array $message): Decisions
    {
        $responses = Vercel::approvalResponsesFrom($message);
        $pending = collect($this->store->pendingApprovalsFor($conversationId))
            ->keyBy(fn (PendingApproval $approval): string => $approval->id);

        abort_if(
            $responses === [] || array_diff_key($responses, $pending->all()) !== [],
            409,
            'انتهت صلاحية طلب الموافقة. أعد إرسال طلبك.',
        );

        $parts = collect($message['parts'] ?? [])->keyBy(fn (array $part): string => (string) ($part['toolCallId'] ?? ''));

        $decisions = [];

        foreach ($responses as $toolCallId => $approved) {
            $decisions[$toolCallId] = $approved && $pending[$toolCallId]->tool === class_basename(AskUserChoice::class)
                ? Decision::edit($this->choiceArguments($pending[$toolCallId], $parts))
                : (bool) $approved;
        }

        return Decisions::from($decisions);
    }

    /**
     * @param  Collection<string, array<string, mixed>>  $parts
     * @return array<string, mixed>
     */
    private function choiceArguments(PendingApproval $approval, Collection $parts): array
    {
        $input = (array) ($parts->get($approval->id)['input'] ?? []);

        return [
            ...$approval->arguments,
            ...Arr::only($input, ['selected_option', 'selected_options']),
        ];
    }
}
