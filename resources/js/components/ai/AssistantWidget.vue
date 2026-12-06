<script setup lang="ts">
import { useChat } from '@ai-sdk/vue';
import { usePage } from '@inertiajs/vue3';
import {
    DefaultChatTransport,
    lastAssistantMessageIsCompleteWithApprovalResponses,
} from 'ai';
import { Bot, Check, Send, Sparkles, X } from 'lucide-vue-next';
import { computed, nextTick, ref, watch } from 'vue';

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
    approval?: ToolApproval;
    input?: ChoiceInput;
}

interface ChatMessage {
    id: string;
    role: string;
    parts: ChatPart[];
}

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

const TOOL_LABELS: Record<string, string> = {
    GetDashboardStats: 'إحصائيات اليوم',
    GetRevenueByDepartment: 'إيرادات الأقسام',
    GetRevenueByDoctor: 'إيرادات الأطباء',
    GetTreasuryBalance: 'رصيد الخزينة',
    GetTodayQueue: 'قائمة الانتظار',
    GetLowStock: 'نواقص المخزون',
    ListOptions: 'قائمة الخيارات',
    AskUserChoice: 'اختيار من قائمة',
    RunReport: 'تشغيل تقرير',
    UpdateBookingStatus: 'تغيير حالة حجز',
    CreateBooking: 'إنشاء حجز',
    CreateTreasuryEntry: 'تسجيل حركة خزينة',
};

function csrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

const chat = useChat({
    transport: new DefaultChatTransport({
        api: '/assistant/chat',
        headers: () => ({
            'X-XSRF-TOKEN': csrfToken(),
            'X-Requested-With': 'XMLHttpRequest',
        }),
    }),
    sendAutomaticallyWhen: lastAssistantMessageIsCompleteWithApprovalResponses,
});

const messages = computed(
    () => chat.messages.value as unknown as ChatMessage[],
);
const isBusy = computed(
    () =>
        chat.status.value === 'submitted' || chat.status.value === 'streaming',
);
const errorMessage = computed(() => {
    const error = chat.error.value as
        | { message?: string; responseBody?: string }
        | undefined;

    if (!error) {
        return null;
    }

    const raw = (error.responseBody ?? error.message ?? '').trim();

    if (raw.startsWith('{')) {
        try {
            const parsed = JSON.parse(raw) as { message?: unknown };

            if (typeof parsed.message === 'string' && parsed.message.trim()) {
                return parsed.message.trim();
            }
        } catch {
            // Fall back to the raw text below.
        }
    }

    if (raw === '' || raw.startsWith('<')) {
        return 'تعذّر إرسال الطلب. حاول مرة أخرى.';
    }

    return raw;
});
const isProviderMissing = computed(
    () => errorMessage.value?.includes('مزوّد ذكاء اصطناعي') === true,
);

const activeChoice = computed(() => {
    for (const message of messages.value) {
        for (const part of message.parts) {
            if (
                toolName(part.type) === 'AskUserChoice' &&
                part.state === 'approval-requested' &&
                part.approval?.id
            ) {
                return { message, part };
            }
        }
    }

    return null;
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

function send() {
    const text = input.value.trim();

    if (text === '' || isBusy.value || activeChoice.value) {
        return;
    }

    chat.sendMessage({ text });
    input.value = '';
}

function toolName(type: string): string {
    return type.startsWith('tool-') ? type.slice(5) : type;
}

function toolLabel(part: ChatPart): string {
    const name = toolName(part.type);

    return TOOL_LABELS[name] ?? name;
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

watch(
    () => [messages.value.length, open.value],
    async () => {
        await nextTick();

        if (scroller.value) {
            scroller.value.scrollTop = scroller.value.scrollHeight;
        }
    },
);
</script>

<template>
    <div v-if="canUseAssistant" class="assistant-root">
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
                                اسأل عن الحجوزات والإيرادات والتقارير
                            </p>
                        </div>
                    </div>
                    <button
                        type="button"
                        class="assistant-close"
                        title="إغلاق"
                        @click="open = false"
                    >
                        <X class="h-4 w-4" />
                    </button>
                </header>

                <div ref="scroller" class="assistant-body">
                    <div v-if="messages.length === 0" class="assistant-empty">
                        <Bot class="h-8 w-8" />
                        <p>
                            مرحبًا! اسألني عن إحصائيات اليوم، إيرادات الأقسام،
                            رصيد الخزينة، أو اطلب تقريرًا.
                        </p>
                    </div>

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
                            :key="index"
                        >
                            <p
                                v-if="part.type === 'text' && part.text"
                                class="assistant-text"
                            >
                                {{ part.text }}
                            </p>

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
                                            part.state === 'approval-requested'
                                        "
                                        class="assistant-tool-hint"
                                    >
                                        اختر من القائمة لعرض الخيارات.
                                    </p>
                                    <p
                                        v-else-if="choiceSummary(part)"
                                        class="assistant-tool-choice"
                                    >
                                        تم الاختيار: {{ choiceSummary(part) }}
                                    </p>
                                </template>
                                <template v-else>
                                    <p
                                        v-if="
                                            part.state === 'approval-requested'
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
                                        part.errorText || 'تعذّر تنفيذ الأداة.'
                                    }}
                                </p>
                            </div>
                        </template>
                    </div>

                    <p v-if="isBusy" class="assistant-typing">يكتب…</p>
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
                        placeholder="اكتب سؤالك…"
                        @keydown.enter.exact.prevent="send"
                    ></textarea>
                    <button
                        type="submit"
                        class="assistant-send"
                        :disabled="
                            isBusy ||
                            activeChoice !== null ||
                            input.trim() === ''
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
                                        <span class="assistant-choice-label">{{
                                            option.label
                                        }}</span>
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

        <button
            v-if="!open"
            type="button"
            class="assistant-toggle"
            title="المساعد الذكي"
            @click="open = true"
        >
            <Sparkles class="h-5 w-5" />
            <span class="assistant-toggle-label">المساعد</span>
        </button>
    </div>
</template>

<style scoped>
.assistant-root {
    position: fixed;
    inset-inline-start: 24px;
    bottom: 24px;
    z-index: 60;
    font-family: inherit;
}
.assistant-toggle {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    border-radius: 999px;
    background: var(--color-hospital-primary, #0a4fa6);
    color: #fff;
    padding: 12px 18px;
    font-size: 13px;
    font-weight: 700;
    box-shadow: 0 10px 24px rgba(10, 79, 166, 0.32);
    transition:
        transform 0.15s ease,
        box-shadow 0.15s ease;
}
.assistant-toggle:hover {
    transform: translateY(-1px);
    box-shadow: 0 14px 30px rgba(10, 79, 166, 0.4);
}
.assistant-panel {
    position: relative;
    display: flex;
    flex-direction: column;
    width: 380px;
    max-width: calc(100vw - 32px);
    height: 540px;
    max-height: calc(100vh - 48px);
    background: #fff;
    border: 1px solid var(--color-hospital-border, #dde4ef);
    border-radius: 14px;
    overflow: hidden;
    box-shadow: 0 24px 60px rgba(13, 31, 60, 0.22);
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
