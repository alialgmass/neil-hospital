<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { Check, Copy, KeyRound, Plug, Trash2 } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { destroy, index, store } from '@/routes/mcp';

interface Token {
    id: number;
    name: string;
    last_used_at: string | null;
    created_at: string | null;
}

const props = defineProps<{
    tokens: Token[];
    newToken: string | null;
    serverUrl: string;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'الربط مع Claude', href: index() }],
    },
});

const form = useForm({ name: 'Claude' });
const copied = ref<string | null>(null);
const revoking = ref<number | null>(null);

const tokenForSnippets = computed(() => props.newToken ?? '<YOUR_TOKEN>');

const claudeCodeCommand = computed(
    () =>
        `claude mcp add --transport http hospital ${props.serverUrl} --header "Authorization: Bearer ${tokenForSnippets.value}"`,
);

const claudeDesktopConfig = computed(() =>
    JSON.stringify(
        {
            mcpServers: {
                hospital: {
                    command: 'npx',
                    args: [
                        '-y',
                        'mcp-remote',
                        props.serverUrl,
                        '--header',
                        'Authorization:${AUTH_HEADER}',
                    ],
                    env: { AUTH_HEADER: `Bearer ${tokenForSnippets.value}` },
                },
            },
        },
        null,
        2,
    ),
);

function createToken(): void {
    form.post(store.url(), { preserveScroll: true });
}

function revoke(token: Token): void {
    if (!confirm(`إلغاء المفتاح "${token.name}"؟ سيتوقف أي اتصال يستخدمه.`)) {
        return;
    }

    revoking.value = token.id;
    router.delete(destroy.url(token.id), {
        preserveScroll: true,
        onFinish: () => {
            revoking.value = null;
        },
    });
}

async function copy(key: string, text: string): Promise<void> {
    await navigator.clipboard.writeText(text);
    copied.value = key;
    setTimeout(() => {
        if (copied.value === key) {
            copied.value = null;
        }
    }, 1800);
}

function formatDate(value: string | null): string {
    return value
        ? new Date(value).toLocaleString('ar-EG', {
              dateStyle: 'medium',
              timeStyle: 'short',
          })
        : '—';
}
</script>

<template>
    <div>
        <Head title="الربط مع Claude" />

        <div class="settings-section">
            <div class="settings-title">🔌 الربط مع Claude (MCP)</div>
            <p class="settings-desc">
                اربط Claude Code أو Claude Desktop بالنظام ليبحث في الحجوزات
                والمرضى ويعرض مستحقات الأطباء والتقارير. يعمل Claude بصلاحيات
                حسابك أنت فقط، والعمليات التي تغيّر البيانات تطلب تأكيدك قبل
                التنفيذ.
            </p>

            <div v-if="props.newToken" class="new-token">
                <div class="new-token-head">
                    <KeyRound class="h-4 w-4" />
                    انسخ المفتاح الآن — لن يظهر مرة أخرى.
                </div>
                <div class="copy-row">
                    <code class="token-value" dir="ltr">{{
                        props.newToken
                    }}</code>
                    <button
                        type="button"
                        class="btn-ghost"
                        title="نسخ"
                        @click="copy('token', props.newToken)"
                    >
                        <Check v-if="copied === 'token'" class="h-4 w-4" />
                        <Copy v-else class="h-4 w-4" />
                    </button>
                </div>
            </div>

            <form class="token-form" @submit.prevent="createToken">
                <input
                    v-model="form.name"
                    type="text"
                    class="s-input"
                    placeholder="اسم المفتاح، مثل: لابتوب المكتب"
                    maxlength="60"
                />
                <button
                    type="submit"
                    class="btn-primary"
                    :disabled="form.processing || form.name.trim() === ''"
                >
                    <Plug class="h-4 w-4" />
                    إنشاء مفتاح جديد
                </button>
            </form>
            <p v-if="form.errors.name" class="field-error">
                {{ form.errors.name }}
            </p>

            <div class="token-list">
                <div
                    v-for="token in props.tokens"
                    :key="token.id"
                    class="token-row"
                >
                    <div>
                        <div class="token-name">{{ token.name }}</div>
                        <div class="token-meta">
                            <span
                                >أُنشئ: {{ formatDate(token.created_at) }}</span
                            >
                            <span
                                >آخر استخدام:
                                {{ formatDate(token.last_used_at) }}</span
                            >
                        </div>
                    </div>
                    <button
                        type="button"
                        class="btn-ghost btn-danger"
                        title="إلغاء المفتاح"
                        :disabled="revoking === token.id"
                        @click="revoke(token)"
                    >
                        <Trash2 class="h-4 w-4" />
                    </button>
                </div>
                <div v-if="props.tokens.length === 0" class="empty-row">
                    لا توجد مفاتيح بعد.
                </div>
            </div>
        </div>

        <div class="settings-section">
            <div class="settings-title">⌨️ Claude Code</div>
            <p class="settings-desc">نفّذ هذا الأمر في الطرفية مرة واحدة:</p>
            <div class="snippet">
                <pre dir="ltr">{{ claudeCodeCommand }}</pre>
                <button
                    type="button"
                    class="btn-ghost snippet-copy"
                    title="نسخ"
                    @click="copy('code', claudeCodeCommand)"
                >
                    <Check v-if="copied === 'code'" class="h-4 w-4" />
                    <Copy v-else class="h-4 w-4" />
                </button>
            </div>
        </div>

        <div class="settings-section">
            <div class="settings-title">🖥️ Claude Desktop</div>
            <p class="settings-desc">
                أضف هذا إلى ملف claude_desktop_config.json (من الإعدادات ←
                Developer ← Edit Config) ثم أعد تشغيل Claude. يتطلب Node.js.
            </p>
            <div class="snippet">
                <pre dir="ltr">{{ claudeDesktopConfig }}</pre>
                <button
                    type="button"
                    class="btn-ghost snippet-copy"
                    title="نسخ"
                    @click="copy('desktop', claudeDesktopConfig)"
                >
                    <Check v-if="copied === 'desktop'" class="h-4 w-4" />
                    <Copy v-else class="h-4 w-4" />
                </button>
            </div>
            <p class="settings-desc snippet-hint" dir="ltr">
                {{ props.serverUrl }}
            </p>
        </div>
    </div>
</template>

<style scoped>
.settings-section {
    background: #fff;
    border: 1px solid var(--color-hospital-border, #dde4ef);
    border-radius: 10px;
    padding: 20px;
    margin-bottom: 16px;
}
.settings-title {
    font-size: 13px;
    font-weight: 700;
    color: var(--color-hospital-primary, #0a4fa6);
    margin-bottom: 8px;
    padding-bottom: 9px;
    border-bottom: 2px solid var(--color-hospital-primary-pale, #e8f1fb);
}
.settings-desc {
    font-size: 12px;
    line-height: 1.7;
    color: var(--color-hospital-text-3, #8a96ae);
    margin-bottom: 14px;
}
.new-token {
    background: #e6f7f0;
    border: 1px solid #8fd8bd;
    border-radius: 8px;
    padding: 12px;
    margin-bottom: 14px;
}
.new-token-head {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 12px;
    font-weight: 700;
    color: #0a7a55;
    margin-bottom: 8px;
}
.copy-row {
    display: flex;
    align-items: center;
    gap: 8px;
}
.token-value {
    flex: 1;
    min-width: 0;
    overflow-x: auto;
    white-space: nowrap;
    font-size: 12px;
    background: #fff;
    border: 1px solid #8fd8bd;
    border-radius: 6px;
    padding: 7px 10px;
}
.token-form {
    display: flex;
    gap: 8px;
    margin-bottom: 6px;
}
.token-form .s-input {
    flex: 1;
}
.token-list {
    display: flex;
    flex-direction: column;
    gap: 8px;
    margin-top: 12px;
}
.token-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 10px 12px;
    background: var(--color-hospital-bg, #f3f6fa);
    border-radius: 8px;
}
.token-name {
    font-size: 13px;
    font-weight: 700;
    color: var(--color-hospital-text, #0d1f3c);
}
.token-meta {
    display: flex;
    gap: 12px;
    flex-wrap: wrap;
    margin-top: 3px;
    font-size: 11px;
    color: var(--color-hospital-text-3, #8a96ae);
}
.empty-row {
    font-size: 12px;
    color: var(--color-hospital-text-3, #8a96ae);
    padding: 14px;
    text-align: center;
    background: var(--color-hospital-bg, #f3f6fa);
    border-radius: 8px;
}
.snippet {
    position: relative;
}
.snippet pre {
    font-size: 11.5px;
    line-height: 1.6;
    background: #0d1f3c;
    color: #e8f1fb;
    border-radius: 8px;
    padding: 12px 14px;
    padding-inline-end: 48px;
    overflow-x: auto;
    white-space: pre;
    text-align: left;
}
.snippet-copy {
    position: absolute;
    top: 8px;
    right: 8px;
}
.snippet-hint {
    margin: 8px 0 0;
    text-align: left;
}
.field-error {
    font-size: 11px;
    color: #c0392b;
    margin-top: 3px;
}
.btn-primary {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    border-radius: 8px;
    background: var(--color-hospital-primary, #0a4fa6);
    color: #fff;
    font-size: 12px;
    font-weight: 600;
    padding: 9px 16px;
    white-space: nowrap;
}
.btn-primary:disabled {
    opacity: 0.6;
}
.btn-ghost {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border-radius: 7px;
    border: 1px solid var(--color-hospital-border, #dde4ef);
    background: #fff;
    color: var(--color-hospital-text-2, #4a5878);
    padding: 6px 10px;
}
.btn-ghost:hover {
    border-color: var(--color-hospital-primary, #0a4fa6);
    color: var(--color-hospital-primary, #0a4fa6);
}
.btn-danger:hover {
    border-color: #c0392b;
    color: #c0392b;
}
</style>
