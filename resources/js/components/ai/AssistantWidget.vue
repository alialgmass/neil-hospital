<script setup lang="ts">
import { useChat } from '@ai-sdk/vue';
import { usePage } from '@inertiajs/vue3';
import {
    DefaultChatTransport,
    lastAssistantMessageIsCompleteWithApprovalResponses,
} from 'ai';
import type { UIMessage } from 'ai';
import {
    Bot,
    Check,
    History,
    Plus,
    Send,
    Sparkles,
    Square,
    Trash2,
    X,
} from 'lucide-vue-next';
import { computed, nextTick, onMounted, ref, shallowRef, watch } from 'vue';
import { renderMarkdown } from '@/composables/useMarkdown';
import { chat as chatRoute } from '@/routes/assistant';
import {
    destroy as destroyConversation,
    index as conversationsIndex,
    show as showConversation,
} from '@/routes/assistant/conversations';

interface ToolApproval {
    id: string;
    requestReason?: string | null;
}

interface ChoiceOption {
    value: string;
    label: string;
    description?: string | null;
}

interface ChoiceInput {
    question?: string;
    options?: ChoiceOption[];
    multiple?: boolean;
    selected_option?: string | null;
    selected_options?: string[] | null;
}

interface ChatPart {
    type: string;
    text?: string;
    state?: string;
    errorText?: string;
    toolCallId?: string;
    approval?: ToolApproval;
    input?: ChoiceInput;
}

interface ChatMessage {
    id: string;
    role: string;
    parts: ChatPart[];
}

interface ConversationSummary {
    id: string;
    title: string;
    updated_at: string | null;
}

const STORAGE_KEY = 'hospital-assistant:conversation';

const page = usePage<{
    canUseAssistant?: boolean;
    canManageAiSettings?: boolean;
}>();
const canUseAssistant = computed(() => page.props.canUseAssistant === true);
const canManageAiSettings = computed(
    () => page.props.canManageAiSettings === true,
);

const open = ref(false);
const input = ref('');
const scroller = ref<HTMLElement | null>(null);
const showHistory = ref(false);
const conversations = ref<ConversationSummary[]>([]);
const loadingHistory = ref(false);
const loadingConversation = ref(false);
const stickToBottom = ref(true);

const TOOL_LABELS: Record<string, string> = {
    GetDashboardStats: 'إحصائيات اليوم',
    GetRevenueByDepartment: 'إيرادات الأقسام',
    GetRevenueByDoctor: 'إيرادات الأطباء',
    GetTreasuryBalance: 'رصيد الخزينة',
    GetTodayQueue: 'قائمة الانتظار',
    GetLowStock: 'نواقص المخزون',
    SearchPatients: 'بحث عن مريض',
    GetPatientHistory: 'سجل المريض',
    SearchBookings: 'بحث في الحجوزات',
    GetBookingDetails: 'تفاصيل حجز',
    GetDoctorDues: 'مستحقات طبيب',
    GetDoctorsDuesSummary: 'مستحقات الأطباء',
    ListOptions: 'قائمة الخيارات',
    AskUserChoice: 'اختيار من قائمة',
    RunReport: 'تشغيل تقرير',
    UpdateBookingStatus: 'تغيير حالة حجز',
    CreateBooking: 'إنشاء حجز',
    CreateTreasuryEntry: 'تسجيل حركة خزينة',
    RecordDoctorPayment: 'صرف مستحقات طبيب',
};

function csrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

function requestHeaders(): Record<string, string> {
    return {
        Accept: 'application/json',
        'X-XSRF-TOKEN': csrfToken(),
        'X-Requested-With': 'XMLHttpRequest',
    };
}

function newConversationId(): string {
    return crypto.randomUUID();
}

/**
 * The conversation the chat is bound to. Replacing it (new chat, or a past
 * one loaded from the history list) rebuilds the useChat instance.
 */
const session = shallowRef<{ id: string; messages: UIMessage[] }>({
    id: localStorage.getItem(STORAGE_KEY) ?? newConversationId(),
    messages: [],
});

const transport = new DefaultChatTransport({
    api: chatRoute.url(),
    headers: requestHeaders,
    // The server keeps the history: send only the newest message — the
    // user's question, or the assistant message carrying approval decisions.
    prepareSendMessagesRequest: ({ id, messages }) => ({
        body: { id, messages: messages.slice(-1) },
    }),
});

const chat = useChat(() => ({
    id: session.value.id,
    messages: session.value.messages,
    transport,
    sendAutomaticallyWhen: lastAssistantMessageIsCompleteWithApprovalResponses,
}));

const messages = computed(
    () => chat.messages.value as unknown as ChatMessage[],
);
const isBusy = computed(
    () =>
        chat.status.value === 'submitted' || chat.status.value === 'streaming',
);
const isWaitingForFirstToken = computed(
    () => chat.status.value === 'submitted',
);

const parsedError = computed<{ message: string; code: string | null } | null>(
    () => {
        const error = chat.error.value as
            | { message?: string; responseBody?: string }
            | undefined;

        if (!error) {
            return null;
        }

        const raw = (error.responseBody ?? error.message ?? '').trim();

        if (raw.startsWith('{')) {
            try {
                const parsed = JSON.parse(raw) as {
                    message?: unknown;
                    code?: unknown;
                };

                if (
                    typeof parsed.message === 'string' &&
                    parsed.message.trim()
                ) {
                    return {
                        message: parsed.message.trim(),
                        code:
                            typeof parsed.code === 'string'
                                ? parsed.code
                                : null,
                    };
                }
            } catch {
                // Fall back to the raw text below.
            }
        }

        if (raw === '' || raw.startsWith('<')) {
            return { message: 'تعذّر إرسال الطلب. حاول مرة أخرى.', code: null };
        }

        return { message: raw, code: null };
    },
);
const errorMessage = computed(() => parsedError.value?.message ?? null);
const isProviderMissing = computed(
    () => parsedError.value?.code === 'provider_missing',
);

const activeChoice = computed(() => {
    const last = messages.value[messages.value.length - 1];

    if (!last || last.role !== 'assistant') {
        return null;
    }

    const part = last.parts.find(
        (candidate) =>
            toolName(candidate.type) === 'AskUserChoice' &&
            candidate.state === 'approval-requested' &&
            candidate.approval?.id,
    );

    return part ? { message: last, part } : null;
});

const choiceOptions = computed(
    () => activeChoice.value?.part.input?.options ?? [],
);
const choiceQuestion = computed(
    () => activeChoice.value?.part.input?.question ?? 'اختر من القائمة',
);
const isMultipleChoice = computed(
    () => activeChoice.value?.part.input?.multiple === true,
);
const selectedMulti = ref<string[]>([]);

watch(
    () => activeChoice.value?.part.approval?.id,
    () => {
        selectedMulti.value = [];
    },
);

watch(
    () => session.value.id,
    (id) => localStorage.setItem(STORAGE_KEY, id),
    { immediate: true },
);

function send() {
    const text = input.value.trim();

    if (text === '' || isBusy.value || activeChoice.value) {
        return;
    }

    stickToBottom.value = true;
    chat.sendMessage({ text });
    input.value = '';
}

function stop(): void {
    chat.stop();
}

function startNewConversation(): void {
    if (isBusy.value) {
        chat.stop();
    }

    showHistory.value = false;
    input.value = '';
    session.value = { id: newConversationId(), messages: [] };
}

async function fetchJson<T>(url: string, init: RequestInit = {}): Promise<T> {
    const response = await fetch(url, {
        credentials: 'same-origin',
        ...init,
        headers: { ...requestHeaders(), ...(init.headers ?? {}) },
    });

    if (!response.ok) {
        throw new Error(String(response.status));
    }

    return (await response.json()) as T;
}

async function loadConversation(id: string): Promise<void> {
    loadingConversation.value = true;

    try {
        const data = await fetchJson<{ id: string; messages: UIMessage[] }>(
            showConversation.url(id),
        );

        session.value = { id: data.id, messages: data.messages };
        showHistory.value = false;
        stickToBottom.value = true;
    } catch {
        // A conversation that no longer exists (deleted, or another user's
        // UUID left in storage) just starts fresh.
        if (session.value.id === id) {
            session.value = { id: newConversationId(), messages: [] };
        }
    } finally {
        loadingConversation.value = false;
    }
}

async function toggleHistory(): Promise<void> {
    showHistory.value = !showHistory.value;

    if (!showHistory.value) {
        return;
    }

    loadingHistory.value = true;

    try {
        const data = await fetchJson<{
            conversations: ConversationSummary[];
        }>(conversationsIndex.url());
        conversations.value = data.conversations;
    } catch {
        conversations.value = [];
    } finally {
        loadingHistory.value = false;
    }
}

async function removeConversation(conversation: ConversationSummary) {
    if (!confirm(`حذف المحادثة "${conversation.title}"؟`)) {
        return;
    }

    try {
        await fetchJson(destroyConversation.url(conversation.id), {
            method: 'DELETE',
        });
    } catch {
        return;
    }

    conversations.value = conversations.value.filter(
        (item) => item.id !== conversation.id,
    );

    if (conversation.id === session.value.id) {
        startNewConversation();
        showHistory.value = true;
    }
}

function formatWhen(value: string | null): string {
    return value
        ? new Date(value).toLocaleString('ar-EG', {
              dateStyle: 'short',
              timeStyle: 'short',
          })
        : '';
}

function toolName(type: string): string {
    return type.startsWith('tool-') ? type.slice(5) : type;
}

function toolLabel(part: ChatPart): string {
    const name = toolName(part.type);

    return TOOL_LABELS[name] ?? name;
}

function partKey(part: ChatPart, index: number): string {
    return part.toolCallId ?? `${part.type}-${index}`;
}

function toolStatus(part: ChatPart): string {
    if (toolName(part.type) === 'AskUserChoice') {
        switch (part.state) {
            case 'input-streaming':
            case 'input-available':
                return 'جارٍ تحضير الخيارات…';
            case 'approval-requested':
                return 'بانتظار اختيارك';
            case 'approval-responded':
                return 'تم الاختيار';
            case 'output-available':
                return 'تم';
            case 'output-error':
                return 'تعذر الاختيار';
            case 'output-denied':
                return 'ملغى';
        }
    }

    switch (part.state) {
        case 'input-streaming':
        case 'input-available':
            return 'جارٍ التنفيذ…';
        case 'approval-requested':
            return 'بانتظار الموافقة';
        case 'approval-responded':
            return 'تم إرسال القرار…';
        case 'output-available':
            return 'تم';
        case 'output-error':
            return 'حدث خطأ';
        case 'output-denied':
            return 'مرفوض';
        default:
            return '';
    }
}

function isChoiceTool(part: ChatPart): boolean {
    return toolName(part.type) === 'AskUserChoice';
}

function choiceSummary(part: ChatPart): string | null {
    const choice = part.input;

    if (!choice?.options) {
        return null;
    }

    const labels = new Map(
        choice.options.map((option) => [option.value, option.label]),
    );

    if (choice.multiple && choice.selected_options?.length) {
        return choice.selected_options
            .map((value) => labels.get(value) ?? value)
            .join('، ');
    }

    if (choice.selected_option) {
        return labels.get(choice.selected_option) ?? choice.selected_option;
    }

    return null;
}

function toggleMulti(value: string): void {
    selectedMulti.value = selectedMulti.value.includes(value)
        ? selectedMulti.value.filter((item) => item !== value)
        : [...selectedMulti.value, value];
}

function updateChoiceInput(part: ChatPart, patch: Partial<ChoiceInput>): void {
    const updated = chat.messages.value.map((message) => {
        const parts = message.parts as unknown as ChatPart[];

        if (!parts.includes(part)) {
            return message;
        }

        return {
            ...message,
            parts: parts.map((current) =>
                current === part
                    ? {
                          ...current,
                          input: { ...(current.input ?? {}), ...patch },
                      }
                    : current,
            ),
        };
    });

    chat.messages.value = updated as unknown as typeof chat.messages.value;
}

function respondChoice(values: string | string[]): void {
    const choice = activeChoice.value;

    if (!choice?.part.approval?.id) {
        return;
    }

    const patch: Partial<ChoiceInput> = Array.isArray(values)
        ? { selected_options: values, selected_option: null }
        : { selected_option: values, selected_options: null };

    updateChoiceInput(choice.part, patch);
    chat.addToolApprovalResponse({
        id: choice.part.approval.id,
        approved: true,
    });
}

function confirmMultiple(): void {
    if (selectedMulti.value.length === 0) {
        return;
    }

    respondChoice([...selectedMulti.value]);
}

function cancelChoice(): void {
    const choice = activeChoice.value;

    if (!choice?.part.approval?.id) {
        return;
    }

    chat.addToolApprovalResponse({
        id: choice.part.approval.id,
        approved: false,
    });
}

function approve(part: ChatPart, approved: boolean) {
    if (!part.approval?.id) {
        return;
    }

    chat.addToolApprovalResponse({ id: part.approval.id, approved });
}

function onScroll(): void {
    const element = scroller.value;

    if (element) {
        stickToBottom.value =
            element.scrollHeight - element.scrollTop - element.clientHeight <
            48;
    }
}

// Follow the reply while it streams in — unless the user scrolled up to read.
const streamSignature = computed(() => {
    const last = messages.value[messages.value.length - 1];

    return `${messages.value.length}:${last?.parts.length ?? 0}:${
        last?.parts.reduce(
            (size, part) => size + (part.text?.length ?? 0),
            0,
        ) ?? 0
    }:${open.value}:${showHistory.value}`;
});

watch(streamSignature, async () => {
    if (!stickToBottom.value) {
        return;
    }

    await nextTick();

    if (scroller.value) {
        scroller.value.scrollTop = scroller.value.scrollHeight;
    }
});

watch(open, (isOpen) => {
    if (isOpen) {
        stickToBottom.value = true;
    }
});

onMounted(() => {
    if (canUseAssistant.value && localStorage.getItem(STORAGE_KEY)) {
        void loadConversation(session.value.id);
    }
});
</script>

<template>
    <div v-if="canUseAssistant" class="border-t border-white/8 py-2">
        <!-- Teleported so the panel is not trapped in the sidebar's stacking context. -->
        <Teleport to="body">
            <transition name="assistant-fade">
                <section
                    v-if="open"
                    class="assistant-panel"
                    aria-label="المساعد الذكي"
                >
                    <header class="assistant-header">
                        <div class="assistant-title">
                            <span class="assistant-avatar"
                                ><Sparkles class="h-4 w-4"
                            /></span>
                            <div>
                                <p class="assistant-name">المساعد الذكي</p>
                                <p class="assistant-sub">
                                    بحث، مستحقات الأطباء، تقارير وأكثر
                                </p>
                            </div>
                        </div>
                        <div class="assistant-header-actions">
                            <button
                                type="button"
                                class="assistant-close"
                                :class="{ 'is-active': showHistory }"
                                title="المحادثات السابقة"
                                @click="toggleHistory"
                            >
                                <History class="h-4 w-4" />
                            </button>
                            <button
                                type="button"
                                class="assistant-close"
                                title="محادثة جديدة"
                                @click="startNewConversation"
                            >
                                <Plus class="h-4 w-4" />
                            </button>
                            <button
                                type="button"
                                class="assistant-close"
                                title="إغلاق"
                                @click="open = false"
                            >
                                <X class="h-4 w-4" />
                            </button>
                        </div>
                    </header>

                    <div v-if="showHistory" class="assistant-body">
                        <p class="assistant-history-title">المحادثات السابقة</p>
                        <p v-if="loadingHistory" class="assistant-typing">
                            جارٍ التحميل…
                        </p>
                        <p
                            v-else-if="conversations.length === 0"
                            class="assistant-history-empty"
                        >
                            لا توجد محادثات سابقة.
                        </p>
                        <div
                            v-for="conversation in conversations"
                            :key="conversation.id"
                            class="assistant-history-row"
                            :class="{
                                'is-current': conversation.id === session.id,
                            }"
                        >
                            <button
                                type="button"
                                class="assistant-history-open"
                                :disabled="loadingConversation"
                                @click="loadConversation(conversation.id)"
                            >
                                <span class="assistant-history-name">{{
                                    conversation.title
                                }}</span>
                                <span class="assistant-history-date">{{
                                    formatWhen(conversation.updated_at)
                                }}</span>
                            </button>
                            <button
                                type="button"
                                class="assistant-history-delete"
                                title="حذف"
                                @click="removeConversation(conversation)"
                            >
                                <Trash2 class="h-3.5 w-3.5" />
                            </button>
                        </div>
                    </div>

                    <div
                        v-else
                        ref="scroller"
                        class="assistant-body"
                        @scroll.passive="onScroll"
                    >
                        <div
                            v-if="messages.length === 0 && !loadingConversation"
                            class="assistant-empty"
                        >
                            <Bot class="h-8 w-8" />
                            <p>
                                مرحبًا! اسألني عن مريض أو حجز، مستحقات طبيب،
                                إيرادات الأقسام، رصيد الخزينة، أو اطلب تقريرًا.
                            </p>
                        </div>
                        <p v-if="loadingConversation" class="assistant-typing">
                            جارٍ تحميل المحادثة…
                        </p>

                        <div
                            v-for="message in messages"
                            :key="message.id"
                            class="assistant-msg"
                            :class="
                                message.role === 'user'
                                    ? 'assistant-msg-user'
                                    : 'assistant-msg-bot'
                            "
                        >
                            <template
                                v-for="(part, index) in message.parts"
                                :key="partKey(part, index)"
                            >
                                <template
                                    v-if="part.type === 'text' && part.text"
                                >
                                    <p
                                        v-if="message.role === 'user'"
                                        class="assistant-text"
                                    >
                                        {{ part.text }}
                                    </p>
                                    <!-- eslint-disable vue/no-v-html -- renderMarkdown escapes the text before adding its own tags -->
                                    <div
                                        v-else
                                        class="assistant-md"
                                        v-html="renderMarkdown(part.text)"
                                    ></div>
                                    <!-- eslint-enable vue/no-v-html -->
                                </template>

                                <div
                                    v-else-if="part.type.startsWith('tool-')"
                                    class="assistant-tool"
                                >
                                    <div class="assistant-tool-head">
                                        <span class="assistant-tool-name">{{
                                            toolLabel(part)
                                        }}</span>
                                        <span class="assistant-tool-state">{{
                                            toolStatus(part)
                                        }}</span>
                                    </div>
                                    <template v-if="isChoiceTool(part)">
                                        <p
                                            v-if="part.input?.question"
                                            class="assistant-tool-reason"
                                        >
                                            {{ part.input.question }}
                                        </p>
                                        <p
                                            v-if="
                                                part.state ===
                                                'approval-requested'
                                            "
                                            class="assistant-tool-hint"
                                        >
                                            اختر من القائمة لعرض الخيارات.
                                        </p>
                                        <p
                                            v-else-if="choiceSummary(part)"
                                            class="assistant-tool-choice"
                                        >
                                            تم الاختيار:
                                            {{ choiceSummary(part) }}
                                        </p>
                                    </template>
                                    <template v-else>
                                        <p
                                            v-if="
                                                part.state ===
                                                'approval-requested'
                                            "
                                            class="assistant-tool-reason"
                                        >
                                            {{
                                                part.approval?.requestReason ||
                                                'هذه العملية تتطلب موافقتك قبل التنفيذ.'
                                            }}
                                        </p>
                                        <div
                                            v-if="
                                                part.state ===
                                                    'approval-requested' &&
                                                part.approval
                                            "
                                            class="assistant-approval"
                                        >
                                            <button
                                                type="button"
                                                class="approve-btn"
                                                @click="approve(part, true)"
                                            >
                                                <Check class="h-3.5 w-3.5" />
                                                موافقة
                                            </button>
                                            <button
                                                type="button"
                                                class="deny-btn"
                                                @click="approve(part, false)"
                                            >
                                                <X class="h-3.5 w-3.5" />
                                                رفض
                                            </button>
                                        </div>
                                    </template>
                                    <p
                                        v-if="part.state === 'output-error'"
                                        class="assistant-tool-error"
                                    >
                                        {{
                                            part.errorText ||
                                            'تعذّر تنفيذ الأداة.'
                                        }}
                                    </p>
                                </div>
                            </template>
                        </div>

                        <p
                            v-if="isWaitingForFirstToken"
                            class="assistant-typing"
                        >
                            يفكر…
                        </p>
                        <div
                            v-if="errorMessage"
                            class="assistant-error"
                            role="alert"
                        >
                            <p>{{ errorMessage }}</p>
                            <a
                                v-if="isProviderMissing && canManageAiSettings"
                                href="/settings/ai"
                                class="assistant-error-link"
                            >
                                فتح إعدادات المساعد
                            </a>
                        </div>
                    </div>

                    <form class="assistant-composer" @submit.prevent="send">
                        <textarea
                            v-model="input"
                            class="assistant-input"
                            rows="1"
                            maxlength="4000"
                            placeholder="اكتب سؤالك…"
                            @keydown.enter.exact.prevent="send"
                        ></textarea>
                        <button
                            v-if="isBusy"
                            type="button"
                            class="assistant-send assistant-stop"
                            title="إيقاف"
                            @click="stop"
                        >
                            <Square class="h-3.5 w-3.5" />
                        </button>
                        <button
                            v-else
                            type="submit"
                            class="assistant-send"
                            :disabled="
                                activeChoice !== null || input.trim() === ''
                            "
                        >
                            <Send class="h-4 w-4" />
                        </button>
                    </form>

                    <transition name="assistant-fade">
                        <div
                            v-if="activeChoice"
                            class="assistant-choice"
                            role="dialog"
                            aria-modal="true"
                            :aria-label="choiceQuestion"
                        >
                            <div class="assistant-choice-card">
                                <div class="assistant-choice-head">
                                    <div>
                                        <p class="assistant-choice-eyebrow">
                                            اختيار مطلوب
                                        </p>
                                        <p class="assistant-choice-question">
                                            {{ choiceQuestion }}
                                        </p>
                                    </div>
                                    <button
                                        type="button"
                                        class="assistant-choice-close"
                                        title="إلغاء"
                                        @click="cancelChoice"
                                    >
                                        <X class="h-4 w-4" />
                                    </button>
                                </div>

                                <div
                                    class="assistant-choice-options"
                                    role="listbox"
                                    :aria-multiselectable="isMultipleChoice"
                                >
                                    <button
                                        v-for="option in choiceOptions"
                                        :key="option.value"
                                        type="button"
                                        class="assistant-choice-option"
                                        :class="{
                                            'is-selected':
                                                isMultipleChoice &&
                                                selectedMulti.includes(
                                                    option.value,
                                                ),
                                        }"
                                        role="option"
                                        :aria-selected="
                                            isMultipleChoice &&
                                            selectedMulti.includes(option.value)
                                        "
                                        @click="
                                            isMultipleChoice
                                                ? toggleMulti(option.value)
                                                : respondChoice(option.value)
                                        "
                                    >
                                        <span class="assistant-choice-row">
                                            <span
                                                class="assistant-choice-label"
                                                >{{ option.label }}</span
                                            >
                                            <Check
                                                v-if="
                                                    isMultipleChoice &&
                                                    selectedMulti.includes(
                                                        option.value,
                                                    )
                                                "
                                                class="assistant-choice-check h-4 w-4"
                                            />
                                        </span>
                                        <span
                                            v-if="option.description"
                                            class="assistant-choice-desc"
                                            >{{ option.description }}</span
                                        >
                                    </button>
                                </div>

                                <div class="assistant-choice-actions">
                                    <button
                                        v-if="isMultipleChoice"
                                        type="button"
                                        class="assistant-choice-confirm"
                                        :disabled="selectedMulti.length === 0"
                                        @click="confirmMultiple"
                                    >
                                        تأكيد الاختيار
                                    </button>
                                    <button
                                        type="button"
                                        class="assistant-choice-cancel"
                                        @click="cancelChoice"
                                    >
                                        إلغاء
                                    </button>
                                </div>
                            </div>
                        </div>
                    </transition>
                </section>
            </transition>
        </Teleport>

        <button
            type="button"
            class="mx-2 flex w-[calc(100%-1rem)] cursor-pointer items-center gap-3 rounded-lg px-3 py-2 text-[13px] transition-all duration-200"
            :class="
                open
                    ? 'bg-white/15 font-bold text-white shadow-sm'
                    : 'text-white/75 hover:bg-white/10 hover:text-white'
            "
            title="المساعد الذكي"
            :aria-expanded="open"
            @click="open = !open"
        >
            <Sparkles
                class="h-[17px] w-[17px] shrink-0"
                :class="open ? 'text-hospital-accent' : 'opacity-70'"
            />
            <span class="truncate">المساعد الذكي</span>
        </button>
    </div>
</template>

<style scoped>
.assistant-panel {
    position: fixed;
    /* Sidebar width (240px) + 16px gap. */
    inset-inline-start: 256px;
    bottom: 16px;
    /* Below shared modals (z-50) so it never covers their footer actions. */
    z-index: 45;
    display: flex;
    flex-direction: column;
    width: 380px;
    max-width: calc(100vw - 272px);
    height: 540px;
    max-height: calc(100vh - 48px);
    background: #fff;
    border: 1px solid var(--color-hospital-border, #dde4ef);
    border-radius: 14px;
    overflow: hidden;
    box-shadow: 0 24px 60px rgba(13, 31, 60, 0.22);
}
@media (max-width: 640px) {
    .assistant-panel {
        inset-inline-start: 16px;
        max-width: calc(100vw - 32px);
    }
}
.assistant-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 12px 14px;
    background: var(--color-hospital-primary, #0a4fa6);
    color: #fff;
}
.assistant-title {
    display: flex;
    align-items: center;
    gap: 10px;
}
.assistant-avatar {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 34px;
    height: 34px;
    border-radius: 10px;
    background: rgba(255, 255, 255, 0.16);
}
.assistant-name {
    font-size: 13px;
    font-weight: 700;
}
.assistant-sub {
    font-size: 10px;
    color: rgba(255, 255, 255, 0.72);
}
.assistant-close {
    color: rgba(255, 255, 255, 0.85);
    padding: 4px;
}
.assistant-close:hover {
    color: #fff;
}
.assistant-body {
    flex: 1;
    overflow-y: auto;
    padding: 14px;
    display: flex;
    flex-direction: column;
    gap: 10px;
    background: var(--color-hospital-bg, #f3f6fa);
}
.assistant-empty {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 8px;
    text-align: center;
    padding: 24px 16px;
    color: var(--color-hospital-text-3, #8a96ae);
    font-size: 12px;
    line-height: 1.7;
}
.assistant-msg {
    max-width: 88%;
    border-radius: 10px;
    padding: 9px 12px;
    font-size: 12.5px;
    line-height: 1.7;
    display: flex;
    flex-direction: column;
    gap: 6px;
}
.assistant-msg-bot {
    align-self: flex-start;
    background: #fff;
    border: 1px solid var(--color-hospital-border, #dde4ef);
    color: var(--color-hospital-text, #0d1f3c);
}
.assistant-msg-user {
    align-self: flex-end;
    background: var(--color-hospital-primary, #0a4fa6);
    color: #fff;
}
.assistant-text {
    white-space: pre-wrap;
}
.assistant-md {
    line-height: 1.75;
    overflow-wrap: anywhere;
}
.assistant-md :deep(p) {
    margin: 0 0 6px;
}
.assistant-md :deep(p:last-child) {
    margin-bottom: 0;
}
.assistant-md :deep(.md-heading) {
    font-weight: 700;
    color: var(--color-hospital-primary, #0a4fa6);
}
.assistant-md :deep(ul),
.assistant-md :deep(ol) {
    margin: 2px 0 6px;
    padding-inline-start: 18px;
}
.assistant-md :deep(ul) {
    list-style: disc;
}
.assistant-md :deep(ol) {
    list-style: decimal;
}
.assistant-md :deep(code) {
    font-size: 11px;
    background: var(--color-hospital-bg, #f3f6fa);
    border-radius: 4px;
    padding: 1px 4px;
}
.assistant-md :deep(.md-table) {
    overflow-x: auto;
    margin: 4px 0 8px;
    border: 1px solid var(--color-hospital-border, #dde4ef);
    border-radius: 8px;
}
.assistant-md :deep(table) {
    width: 100%;
    border-collapse: collapse;
    font-size: 11px;
}
.assistant-md :deep(th),
.assistant-md :deep(td) {
    padding: 5px 8px;
    text-align: start;
    white-space: nowrap;
    border-bottom: 1px solid var(--color-hospital-border, #dde4ef);
}
.assistant-md :deep(th) {
    background: var(--color-hospital-primary-pale, #e8f1fb);
    font-weight: 700;
}
.assistant-md :deep(tr:last-child td) {
    border-bottom: none;
}
.assistant-header-actions {
    display: flex;
    align-items: center;
    gap: 2px;
}
.assistant-close.is-active {
    color: #fff;
    background: rgba(255, 255, 255, 0.18);
    border-radius: 6px;
}
.assistant-stop {
    background: #c0392b;
}
.assistant-history-title {
    font-size: 12px;
    font-weight: 700;
    color: var(--color-hospital-text-2, #4a5878);
    margin-bottom: 8px;
}
.assistant-history-empty {
    font-size: 12px;
    color: var(--color-hospital-text-3, #8a96ae);
}
.assistant-history-row {
    display: flex;
    align-items: center;
    gap: 6px;
    margin-bottom: 6px;
    border: 1px solid var(--color-hospital-border, #dde4ef);
    border-radius: 9px;
    background: #fff;
}
.assistant-history-row.is-current {
    border-color: var(--color-hospital-primary, #0a4fa6);
}
.assistant-history-open {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 2px;
    padding: 8px 10px;
    text-align: start;
}
.assistant-history-name {
    width: 100%;
    font-size: 12px;
    font-weight: 600;
    color: var(--color-hospital-text, #0d1f3c);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.assistant-history-date {
    font-size: 10px;
    color: var(--color-hospital-text-3, #8a96ae);
}
.assistant-history-delete {
    padding: 8px;
    color: var(--color-hospital-text-3, #8a96ae);
}
.assistant-history-delete:hover {
    color: #c0392b;
}
.assistant-tool {
    border-radius: 8px;
    background: var(--color-hospital-bg, #f3f6fa);
    border: 1px solid var(--color-hospital-border, #dde4ef);
    padding: 8px 10px;
}
.assistant-msg-user .assistant-tool {
    background: rgba(255, 255, 255, 0.12);
    border-color: rgba(255, 255, 255, 0.24);
}
.assistant-tool-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}
.assistant-tool-name {
    font-size: 11px;
    font-weight: 700;
}
.assistant-tool-state {
    font-size: 10px;
    color: var(--color-hospital-text-3, #8a96ae);
}
.assistant-tool-reason {
    margin-top: 4px;
    font-size: 11px;
    color: var(--color-hospital-text-2, #4a5878);
}
.assistant-tool-hint {
    margin-top: 4px;
    font-size: 11px;
    color: var(--color-hospital-text-3, #8a96ae);
}
.assistant-tool-choice {
    margin-top: 4px;
    font-size: 11px;
    font-weight: 700;
    color: #0a7a55;
}
.assistant-tool-error {
    margin-top: 4px;
    font-size: 11px;
    color: #c0392b;
}
.assistant-approval {
    display: flex;
    gap: 8px;
    margin-top: 8px;
}
.approve-btn,
.deny-btn {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    border-radius: 7px;
    font-size: 11px;
    font-weight: 700;
    padding: 6px 12px;
}
.approve-btn {
    background: #0a7a55;
    color: #fff;
}
.deny-btn {
    background: #fff;
    color: #c0392b;
    border: 1px solid #e3b4ae;
}
.assistant-typing {
    font-size: 11px;
    color: var(--color-hospital-text-3, #8a96ae);
}
.assistant-error {
    display: flex;
    flex-direction: column;
    gap: 6px;
    font-size: 11px;
    color: #c0392b;
    background: #fdf0ee;
    border: 1px solid #f0c9c3;
    border-radius: 7px;
    padding: 7px 9px;
}
.assistant-error p {
    margin: 0;
}
.assistant-error-link {
    font-weight: 600;
    color: #a93226;
    text-decoration: underline;
    text-underline-offset: 2px;
}
.assistant-choice {
    position: absolute;
    inset: 0;
    z-index: 5;
    display: flex;
    align-items: flex-end;
    padding: 12px;
    background: rgba(13, 31, 60, 0.28);
}
.assistant-choice-card {
    display: flex;
    flex-direction: column;
    gap: 10px;
    width: 100%;
    max-height: 100%;
    padding: 12px;
    background: #fff;
    border-radius: 12px;
    box-shadow: 0 18px 40px rgba(13, 31, 60, 0.25);
}
.assistant-choice-head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 8px;
}
.assistant-choice-eyebrow {
    font-size: 10px;
    font-weight: 700;
    color: var(--color-hospital-primary, #0a4fa6);
}
.assistant-choice-question {
    font-size: 13px;
    font-weight: 700;
    line-height: 1.6;
}
.assistant-choice-close {
    padding: 2px;
    color: var(--color-hospital-text-3, #8a96ae);
}
.assistant-choice-options {
    display: flex;
    flex-direction: column;
    gap: 6px;
    max-height: 300px;
    overflow-y: auto;
    padding-inline-end: 2px;
}
.assistant-choice-option {
    display: flex;
    flex-direction: column;
    gap: 2px;
    align-items: stretch;
    width: 100%;
    padding: 8px 10px;
    font-size: 12px;
    text-align: start;
    background: #fff;
    border: 1px solid var(--color-hospital-border, #dde4ef);
    border-radius: 9px;
}
.assistant-choice-option:hover {
    background: #f6f9ff;
    border-color: var(--color-hospital-primary, #0a4fa6);
}
.assistant-choice-option.is-selected {
    background: #eef4ff;
    border-color: var(--color-hospital-primary, #0a4fa6);
}
.assistant-choice-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    width: 100%;
}
.assistant-choice-label {
    font-weight: 700;
}
.assistant-choice-desc {
    font-size: 11px;
    color: var(--color-hospital-text-3, #8a96ae);
}
.assistant-choice-check {
    color: var(--color-hospital-primary, #0a4fa6);
}
.assistant-choice-actions {
    display: flex;
    justify-content: flex-end;
    gap: 8px;
}
.assistant-choice-confirm {
    padding: 8px 14px;
    font-size: 12px;
    font-weight: 700;
    color: #fff;
    background: var(--color-hospital-primary, #0a4fa6);
    border-radius: 8px;
}
.assistant-choice-confirm:disabled {
    opacity: 0.45;
}
.assistant-choice-cancel {
    padding: 8px 14px;
    font-size: 12px;
    font-weight: 700;
    color: #c0392b;
    background: #fff;
    border: 1px solid #e3b4ae;
    border-radius: 8px;
}
.assistant-composer {
    display: flex;
    align-items: flex-end;
    gap: 8px;
    padding: 10px;
    border-top: 1px solid var(--color-hospital-border, #dde4ef);
    background: #fff;
}
.assistant-input {
    flex: 1;
    resize: none;
    border: 1px solid var(--color-hospital-border, #dde4ef);
    border-radius: 9px;
    padding: 8px 10px;
    font-size: 12px;
    line-height: 1.5;
    max-height: 90px;
    outline: none;
}
.assistant-input:focus {
    border-color: var(--color-hospital-primary, #0a4fa6);
}
.assistant-send {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 36px;
    height: 36px;
    border-radius: 9px;
    background: var(--color-hospital-primary, #0a4fa6);
    color: #fff;
}
.assistant-send:disabled {
    opacity: 0.45;
}
.assistant-fade-enter-active,
.assistant-fade-leave-active {
    transition:
        opacity 0.15s ease,
        transform 0.15s ease;
}
.assistant-fade-enter-from,
.assistant-fade-leave-to {
    opacity: 0;
    transform: translateY(8px);
}
</style>
