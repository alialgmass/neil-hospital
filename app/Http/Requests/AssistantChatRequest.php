<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * One assistant turn: the conversation it belongs to and only the newest
 * message — a user message, or the assistant message carrying the user's
 * approval decisions. The history itself is read from the database.
 */
class AssistantChatRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('assistant.use') === true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'id' => ['required', 'uuid'],
            'messages' => ['required', 'array', 'min:1', 'max:1'],
            'messages.0.role' => ['required', 'string', 'in:user,assistant'],
            'messages.0.parts' => ['required', 'array', 'max:50'],
            'messages.0.parts.*.text' => ['nullable', 'string', 'max:4000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'messages.0.parts.*.text.max' => 'الرسالة طويلة جدًا. اختصرها إلى 4000 حرف.',
        ];
    }

    public function conversationId(): string
    {
        return strtolower((string) $this->validated('id'));
    }

    /**
     * @return array<string, mixed>
     */
    public function latestMessage(): array
    {
        return $this->input('messages.0');
    }
}
