<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { formatDateTime } from '@/lib/medicalRecord';
import doses from '@/routes/medical-record/doses';

interface Dose {
    id: string;
    date: string;
    time: string;
    given_by_id: number;
    given_by: string;
    given_recorded_at: string;
    checked_by_id: number | null;
    checked_by: string | null;
    checked_at: string | null;
}

const props = defineProps<{
    instanceId: string;
    rows: Dose[];
    canWrite: boolean;
}>();

const page = usePage();
const userId = computed(
    () => (page.props.auth as { user?: { id: number } } | undefined)?.user?.id,
);
const errors = computed(
    () => (page.props.errors ?? {}) as Record<string, string>,
);

const today = new Date();
const form = ref({
    date: today.toISOString().slice(0, 10),
    time: today.toTimeString().slice(0, 5),
});
const giveKey = ref<string | null>(null);
const busy = ref(false);

function give(): void {
    giveKey.value ??= crypto.randomUUID();
    busy.value = true;
    router.post(
        doses.store(props.instanceId).url,
        { ...form.value, idempotency_key: giveKey.value },
        {
            preserveScroll: true,
            onSuccess: () => (giveKey.value = null),
            onFinish: () => (busy.value = false),
        },
    );
}

function check(dose: Dose): void {
    busy.value = true;
    router.post(
        doses.check({ formInstance: props.instanceId, dose: dose.id }).url,
        { idempotency_key: `check-${dose.id}` },
        { preserveScroll: true, onFinish: () => (busy.value = false) },
    );
}
</script>

<template>
    <div class="space-y-3 p-4 md:col-span-2">
        <table class="w-full text-xs">
            <thead class="bg-hospital-bg text-hospital-text-3">
                <tr>
                    <th class="p-1.5 text-start">Date / Time</th>
                    <th class="p-1.5 text-start">Given by</th>
                    <th class="p-1.5 text-start">Checked by</th>
                </tr>
            </thead>
            <tbody>
                <tr
                    v-for="dose in props.rows"
                    :key="dose.id"
                    class="border-t border-hospital-border"
                >
                    <td class="p-1.5" dir="ltr">
                        {{ dose.date }} {{ dose.time }}
                    </td>
                    <td class="p-1.5">
                        {{ dose.given_by }}
                        <span class="text-hospital-text-3" dir="ltr"
                            >({{
                                formatDateTime(dose.given_recorded_at)
                            }})</span
                        >
                    </td>
                    <td class="p-1.5">
                        <template v-if="dose.checked_by">
                            {{ dose.checked_by }}
                            <span class="text-hospital-text-3" dir="ltr"
                                >({{ formatDateTime(dose.checked_at) }})</span
                            >
                        </template>
                        <button
                            v-else-if="
                                props.canWrite && dose.given_by_id !== userId
                            "
                            type="button"
                            class="text-hospital-primary underline"
                            :disabled="busy"
                            @click="check(dose)"
                        >
                            تحقق (توقيعي)
                        </button>
                        <span v-else class="text-hospital-warning"
                            >بانتظار تحقق ممرض آخر</span
                        >
                    </td>
                </tr>
                <tr v-if="props.rows.length === 0">
                    <td
                        colspan="3"
                        class="p-2 text-center text-hospital-text-3"
                    >
                        لم تُسجل جرعات بعد
                    </td>
                </tr>
            </tbody>
        </table>

        <p v-if="errors.dose" class="text-xs text-hospital-danger">
            {{ errors.dose }}
        </p>

        <div v-if="props.canWrite" class="flex flex-wrap items-end gap-2">
            <label class="text-xs">
                التاريخ
                <input
                    v-model="form.date"
                    type="date"
                    class="block rounded-lg border border-hospital-border px-2 py-1 text-sm"
                />
            </label>
            <label class="text-xs">
                الساعة
                <input
                    v-model="form.time"
                    type="time"
                    class="block rounded-lg border border-hospital-border px-2 py-1 text-sm"
                />
            </label>
            <button
                type="button"
                class="rounded-lg bg-hospital-primary px-4 py-1.5 text-sm text-white"
                :disabled="busy"
                @click="give"
            >
                تسجيل إعطاء الجرعة (توقيعي)
            </button>
        </div>
    </div>
</template>
