<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { AlertTriangle, Clock, PenLine, Save } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import DoseLedger from '@/components/medical-record/DoseLedger.vue';
import FieldInput from '@/components/medical-record/FieldInput.vue';
import Badge from '@/components/shared/Badge.vue';
import { formatDateTime } from '@/lib/medicalRecord';
import sections from '@/routes/medical-record/sections';
import type { SectionView } from '@/types/medical-record';

const props = defineProps<{
    instanceId: string;
    section: SectionView;
    references: Record<string, string | number | null>;
}>();

const page = usePage();
const data = ref<Record<string, unknown>>({});
const busy = ref(false);
/** Reused until the sign succeeds, so a retried click is idempotent server-side. */
const signKey = ref<string | null>(null);

watch(
    () => props.section.data,
    (value) => {
        data.value = JSON.parse(JSON.stringify(value ?? {}));
    },
    { immediate: true, deep: true },
);

const signed = computed(() => props.section.status !== 'draft');
const amending = ref(false);
const overriding = ref(false);
const reason = ref('');
/** One key per amend/override attempt, reused on retry. */
const actionKey = ref<string | null>(null);
const editable = computed(
    () =>
        !props.section.append_only &&
        ((props.section.can_write && !signed.value) || amending.value),
);
const errors = computed(
    () => (page.props.errors ?? {}) as Record<string, string>,
);

function fieldError(key: string): string | undefined {
    return errors.value[`data.${key}`];
}

function save(): void {
    busy.value = true;
    router.put(
        sections.update({
            formInstance: props.instanceId,
            sectionKey: props.section.key,
        }).url,
        { data: data.value },
        { preserveScroll: true, onFinish: () => (busy.value = false) },
    );
}

function submitWithReason(kind: 'amend' | 'override'): void {
    actionKey.value ??= crypto.randomUUID();
    busy.value = true;
    const route = kind === 'amend' ? sections.amend : sections.override;
    router.post(
        route({ formInstance: props.instanceId, sectionKey: props.section.key })
            .url,
        kind === 'amend'
            ? {
                  data: data.value,
                  reason: reason.value,
                  idempotency_key: actionKey.value,
              }
            : { reason: reason.value, idempotency_key: actionKey.value },
        {
            preserveScroll: true,
            onSuccess: () => {
                actionKey.value = null;
                reason.value = '';
                amending.value = false;
                overriding.value = false;
            },
            onFinish: () => (busy.value = false),
        },
    );
}

function cancelAmend(): void {
    amending.value = false;
    data.value = JSON.parse(JSON.stringify(props.section.data ?? {}));
}

function sign(): void {
    signKey.value ??= crypto.randomUUID();
    busy.value = true;
    router.post(
        sections.sign({
            formInstance: props.instanceId,
            sectionKey: props.section.key,
        }).url,
        { data: data.value, idempotency_key: signKey.value },
        {
            preserveScroll: true,
            onSuccess: () => (signKey.value = null),
            onFinish: () => (busy.value = false),
        },
    );
}
</script>

<template>
    <section class="rounded-xl border border-hospital-border bg-white">
        <header
            class="flex flex-wrap items-start justify-between gap-3 border-b border-hospital-border p-4"
        >
            <div>
                <h3 class="font-bold text-hospital-text">
                    {{ section.title }}
                </h3>
                <p class="mt-0.5 text-xs text-hospital-text-3">
                    المسؤول:
                    {{
                        section.responsibilities.map((r) => r.label).join(' / ')
                    }}
                </p>
            </div>
            <Badge
                :variant="signed ? 'success' : 'draft'"
                :label="
                    section.status === 'amended'
                        ? 'موقّع (مُصحَّح)'
                        : signed
                          ? 'موقّع'
                          : 'لم يوقّع بعد'
                "
            />
        </header>

        <div
            class="grid gap-x-6 gap-y-1 border-b border-hospital-border bg-hospital-bg/50 px-4 py-2 text-xs text-hospital-text-2 md:grid-cols-2"
        >
            <div v-if="section.signed_at">
                <PenLine class="inline h-3.5 w-3.5" /> وقّع:
                <b>{{ section.signed_by_name }}</b> —
                <span dir="ltr">{{ formatDateTime(section.signed_at) }}</span>
                (التوقيت الفعلي)
            </div>
            <div v-if="section.submitted_at && !section.signed_at">
                آخر حفظ:
                <span dir="ltr">{{
                    formatDateTime(section.submitted_at)
                }}</span>
            </div>
            <div v-if="section.workflow_timestamp">
                <Clock class="inline h-3.5 w-3.5" /> توقيت سير العمل (محسوب —
                ليس توقيت الرعاية):
                <span dir="ltr">{{
                    formatDateTime(section.workflow_timestamp)
                }}</span>
            </div>
            <div v-else-if="section.in_workflow && section.available_at">
                <Clock class="inline h-3.5 w-3.5" /> متاح وفق تسلسل سير العمل
                من:
                <span dir="ltr">{{
                    formatDateTime(section.available_at)
                }}</span>
                (للاسترشاد فقط)
            </div>
            <div
                v-if="section.out_of_sequence"
                class="text-hospital-warning md:col-span-2"
            >
                <AlertTriangle class="inline h-3.5 w-3.5" />
                وُقّع قبل اكتمال الخطوة السابقة في تسلسل سير العمل.
            </div>
        </div>

        <DoseLedger
            v-if="section.append_only"
            :instance-id="instanceId"
            :rows="(section.data.doses as any[]) ?? []"
            :can-write="section.can_write"
        />

        <div v-else class="grid gap-4 p-4 md:grid-cols-2">
            <FieldInput
                v-for="field in section.fields"
                :key="field.key"
                v-model="data[field.key]"
                :field="field"
                :disabled="!editable"
                :reference="references[field.key]"
                :error="fieldError(field.key)"
            />
        </div>

        <p v-if="errors.section" class="px-4 pb-2 text-sm text-hospital-danger">
            {{ errors.section }}
        </p>

        <div
            v-if="amending || overriding"
            class="space-y-2 border-t border-hospital-border bg-hospital-bg/50 p-4"
        >
            <label class="block text-xs font-medium text-hospital-text-2">
                {{
                    amending
                        ? 'سبب التصحيح (إلزامي)'
                        : 'سبب تجاوز تسلسل سير العمل (إلزامي)'
                }}
            </label>
            <textarea
                v-model="reason"
                rows="2"
                class="w-full rounded-lg border border-hospital-border bg-white px-3 py-1.5 text-sm"
            />
            <p v-if="errors.reason" class="text-xs text-hospital-danger">
                {{ errors.reason }}
            </p>
            <div class="flex justify-end gap-2">
                <button
                    type="button"
                    class="rounded-lg border border-hospital-border px-4 py-1.5 text-sm"
                    @click="amending ? cancelAmend() : (overriding = false)"
                >
                    إلغاء
                </button>
                <button
                    type="button"
                    class="rounded-lg bg-hospital-warning px-4 py-1.5 text-sm text-white"
                    :disabled="busy"
                    @click="submitWithReason(amending ? 'amend' : 'override')"
                >
                    {{ amending ? 'حفظ التصحيح' : 'تسجيل التجاوز' }}
                </button>
            </div>
        </div>

        <footer
            v-else-if="
                signed &&
                (section.can_amend ||
                    (section.can_override && section.out_of_sequence))
            "
            class="flex justify-end gap-2 border-t border-hospital-border p-3"
        >
            <button
                v-if="section.can_override && section.out_of_sequence"
                type="button"
                class="rounded-lg border border-hospital-warning px-4 py-1.5 text-sm text-hospital-warning"
                @click="overriding = true"
            >
                تسجيل تجاوز تسلسل (طوارئ)
            </button>
            <button
                v-if="section.can_amend"
                type="button"
                class="rounded-lg border border-hospital-border px-4 py-1.5 text-sm"
                @click="amending = true"
            >
                تصحيح
            </button>
        </footer>

        <footer
            v-if="editable && !amending"
            class="flex justify-end gap-2 border-t border-hospital-border p-3"
        >
            <button
                type="button"
                class="flex items-center gap-1.5 rounded-lg border border-hospital-border px-4 py-1.5 text-sm"
                :disabled="busy"
                @click="save"
            >
                <Save class="h-4 w-4" /> حفظ مسودة
            </button>
            <button
                type="button"
                class="flex items-center gap-1.5 rounded-lg bg-hospital-primary px-4 py-1.5 text-sm text-white"
                :disabled="busy"
                @click="sign"
            >
                <PenLine class="h-4 w-4" /> حفظ وتوقيع
            </button>
        </footer>

        <details
            v-if="section.signatures.length"
            class="border-t border-hospital-border px-4 py-2 text-xs"
        >
            <summary class="cursor-pointer text-hospital-text-3">
                سجل التوقيعات ({{ section.signatures.length }})
            </summary>
            <ul class="mt-2 space-y-1">
                <li v-for="signature in section.signatures" :key="signature.id">
                    <b>{{ signature.action_label }}</b> —
                    {{ signature.user_name }}
                    <span class="text-hospital-text-3">{{
                        signature.role_names
                    }}</span>
                    —
                    <span dir="ltr">{{
                        formatDateTime(signature.signed_at)
                    }}</span>
                    — نسخة {{ signature.data_version }}
                    <span v-if="signature.reason">
                        — السبب: {{ signature.reason }}</span
                    >
                </li>
            </ul>
        </details>
    </section>
</template>
