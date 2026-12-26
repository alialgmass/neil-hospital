<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import {
    Bot,
    CheckCircle2,
    Pencil,
    Plus,
    Power,
    Save,
    Trash2,
    X,
} from 'lucide-vue-next';
import { ref } from 'vue';
import { activate, destroy, index, store, update } from '@/routes/ai';

interface Provider {
    id: string;
    name: string;
    driver: string;
    driver_label: string;
    model: string | null;
    base_url: string | null;
    is_active: boolean;
    has_api_key: boolean;
    api_key_hint: string | null;
}

interface DriverOption {
    value: string;
    label: string;
}

const props = defineProps<{
    providers: Provider[];
    drivers: DriverOption[];
    hasActiveProvider: boolean;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'المساعد الذكي', href: index() }],
    },
});

const form = useForm({
    name: '',
    driver: props.drivers[0]?.value ?? 'openai',
    model: '',
    api_key: '',
    base_url: '',
    is_active: props.providers.length === 0,
});

const editingId = ref<string | null>(null);
const deleting = ref<string | null>(null);

const needsKey = () =>
    form.driver !== 'ollama' && form.driver !== 'openai-compatible';

function resetForm() {
    editingId.value = null;
    form.reset();
    form.clearErrors();
}

function startEdit(provider: Provider) {
    editingId.value = provider.id;
    form.name = provider.name;
    form.driver = provider.driver;
    form.model = provider.model ?? '';
    form.api_key = '';
    form.base_url = provider.base_url ?? '';
    form.is_active = provider.is_active;
    form.clearErrors();
}

function submit() {
    form.transform((data) => ({
        ...data,
        model: data.model || null,
        api_key: data.api_key || null,
        base_url: data.base_url || null,
    }));

    if (editingId.value) {
        form.put(update.url(editingId.value), {
            preserveScroll: true,
            onSuccess: () => resetForm(),
        });
    } else {
        form.post(store.url(), {
            preserveScroll: true,
            onSuccess: () => resetForm(),
        });
    }
}

function activateProvider(provider: Provider) {
    router.post(activate.url(provider.id), {}, { preserveScroll: true });
}

function removeProvider(provider: Provider) {
    if (!confirm(`حذف مزوّد "${provider.name}"؟`)) {
        return;
    }

    deleting.value = provider.id;
    router.delete(destroy.url(provider.id), {
        preserveScroll: true,
        onFinish: () => {
            deleting.value = null;
        },
    });
}
</script>

<template>
    <Head title="المساعد الذكي" />

    <div class="settings-section">
        <div class="settings-title">🤖 مزوّد الذكاء الاصطناعي</div>
        <p class="settings-desc">
            اضبط مزوّد النموذج المستخدم في المساعد الذكي. لا يمكن استخدام
            المساعد قبل تفعيل مزوّد واحد على الأقل.
        </p>

        <div v-if="!hasActiveProvider" class="status-note status-note-warn">
            <Bot class="h-4 w-4" />
            لا يوجد مزوّد نشط حاليًا. أضف مزوّدًا وفعّله لبدء استخدام المساعد.
        </div>

        <div class="driver-list">
            <div
                v-for="provider in props.providers"
                :key="provider.id"
                class="driver-row"
            >
                <div class="driver-main">
                    <div class="driver-head">
                        <span class="driver-name">{{ provider.name }}</span>
                        <span class="driver-badge">{{
                            provider.driver_label
                        }}</span>
                        <span
                            v-if="provider.is_active"
                            class="driver-badge driver-badge-active"
                        >
                            <CheckCircle2 class="h-3 w-3" />
                            نشط
                        </span>
                    </div>
                    <div class="driver-meta">
                        <span>النموذج: {{ provider.model || 'افتراضي' }}</span>
                        <span
                            >المفتاح:
                            {{
                                provider.has_api_key
                                    ? provider.api_key_hint || 'مُخزَّن'
                                    : 'غير مُعرَّف'
                            }}</span
                        >
                        <span v-if="provider.base_url"
                            >الرابط: {{ provider.base_url }}</span
                        >
                    </div>
                </div>
                <div class="driver-actions">
                    <button
                        v-if="!provider.is_active"
                        type="button"
                        class="btn-ghost"
                        title="تفعيل"
                        @click="activateProvider(provider)"
                    >
                        <Power class="h-4 w-4" />
                    </button>
                    <button
                        type="button"
                        class="btn-ghost"
                        title="تعديل"
                        @click="startEdit(provider)"
                    >
                        <Pencil class="h-4 w-4" />
                    </button>
                    <button
                        type="button"
                        class="btn-ghost btn-danger"
                        title="حذف"
                        :disabled="deleting === provider.id"
                        @click="removeProvider(provider)"
                    >
                        <Trash2 class="h-4 w-4" />
                    </button>
                </div>
            </div>

            <div v-if="props.providers.length === 0" class="empty-row">
                لا توجد مزوّدات مضافة بعد.
            </div>
        </div>
    </div>

    <div class="settings-section">
        <div class="settings-title">
            {{ editingId ? '✏️ تعديل المزوّد' : '➕ إضافة مزوّد' }}
        </div>

        <form class="settings-grid" @submit.prevent="submit">
            <div class="fg">
                <label>الاسم</label>
                <input
                    v-model="form.name"
                    type="text"
                    class="s-input"
                    placeholder="مثال: OpenAI الرئيسي"
                />
                <p v-if="form.errors.name" class="field-error">
                    {{ form.errors.name }}
                </p>
            </div>

            <div class="fg">
                <label>المزوّد</label>
                <select v-model="form.driver" class="s-input">
                    <option
                        v-for="driver in props.drivers"
                        :key="driver.value"
                        :value="driver.value"
                    >
                        {{ driver.label }}
                    </option>
                </select>
                <p v-if="form.errors.driver" class="field-error">
                    {{ form.errors.driver }}
                </p>
            </div>

            <div class="fg">
                <label>النموذج</label>
                <input
                    v-model="form.model"
                    type="text"
                    class="s-input"
                    placeholder="مثال: gpt-4o-mini"
                />
                <p v-if="form.errors.model" class="field-error">
                    {{ form.errors.model }}
                </p>
            </div>

            <div class="fg">
                <label
                    >مفتاح API
                    {{
                        editingId ? '(اتركه فارغًا للإبقاء على الحالي)' : ''
                    }}</label
                >
                <input
                    v-model="form.api_key"
                    type="password"
                    class="s-input"
                    autocomplete="new-password"
                    :required="!editingId && needsKey()"
                    placeholder="sk-..."
                />
                <p v-if="form.errors.api_key" class="field-error">
                    {{ form.errors.api_key }}
                </p>
            </div>

            <div class="fg col-span-2">
                <label>الرابط الأساسي (اختياري)</label>
                <input
                    v-model="form.base_url"
                    type="url"
                    class="s-input"
                    placeholder="https://api.example.com/v1"
                />
                <p v-if="form.errors.base_url" class="field-error">
                    {{ form.errors.base_url }}
                </p>
            </div>

            <div class="fg col-span-2">
                <label class="check-row">
                    <input v-model="form.is_active" type="checkbox" />
                    تفعيل هذا المزوّد الآن
                </label>
                <p v-if="form.errors.is_active" class="field-error">
                    {{ form.errors.is_active }}
                </p>
            </div>

            <div class="form-actions col-span-2">
                <button
                    type="submit"
                    class="btn-primary"
                    :disabled="form.processing"
                >
                    <Save class="h-4 w-4" />
                    {{ editingId ? 'حفظ التعديلات' : 'إضافة المزوّد' }}
                </button>
                <button
                    v-if="editingId"
                    type="button"
                    class="btn-ghost btn-cancel"
                    @click="resetForm"
                >
                    <X class="h-4 w-4" />
                    إلغاء
                </button>
                <span v-else class="add-hint">
                    <Plus class="h-3.5 w-3.5" />
                    يتم حفظ المفتاح مشفّرًا.
                </span>
            </div>
        </form>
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
    color: var(--color-hospital-text-3, #8a96ae);
    margin-bottom: 16px;
}
.status-note {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 12px;
    border-radius: 8px;
    padding: 10px 12px;
    margin-bottom: 14px;
}
.status-note-warn {
    background: #fff8e6;
    border: 1px solid #f3dca0;
    color: #8a5a00;
}
.driver-list {
    display: flex;
    flex-direction: column;
    gap: 10px;
}
.driver-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 12px;
    background: var(--color-hospital-bg, #f3f6fa);
    border-radius: 8px;
}
.driver-main {
    min-width: 0;
}
.driver-head {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}
.driver-name {
    font-size: 13px;
    font-weight: 700;
    color: var(--color-hospital-text, #0d1f3c);
}
.driver-badge {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font-size: 10px;
    font-weight: 600;
    padding: 2px 8px;
    border-radius: 20px;
    background: #fff;
    border: 1px solid var(--color-hospital-border, #dde4ef);
    color: var(--color-hospital-text-2, #4a5878);
}
.driver-badge-active {
    background: #e6f7f0;
    border-color: #8fd8bd;
    color: #0a7a55;
}
.driver-meta {
    display: flex;
    gap: 12px;
    flex-wrap: wrap;
    margin-top: 5px;
    font-size: 11px;
    color: var(--color-hospital-text-3, #8a96ae);
}
.driver-actions {
    display: flex;
    gap: 6px;
    flex-shrink: 0;
}
.empty-row {
    font-size: 12px;
    color: var(--color-hospital-text-3, #8a96ae);
    padding: 16px;
    text-align: center;
    background: var(--color-hospital-bg, #f3f6fa);
    border-radius: 8px;
}
.field-error {
    font-size: 11px;
    color: #c0392b;
    margin-top: 3px;
}
.check-row {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    font-size: 12px;
    font-weight: 600;
    color: var(--color-hospital-text-2, #4a5878);
    cursor: pointer;
}
.form-actions {
    display: flex;
    align-items: center;
    gap: 10px;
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
.btn-cancel {
    padding: 9px 14px;
}
.add-hint {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font-size: 11px;
    color: var(--color-hospital-text-3, #8a96ae);
}
</style>
