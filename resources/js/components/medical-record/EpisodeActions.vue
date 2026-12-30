<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import Modal from '@/components/shared/Modal.vue';
import episodes from '@/routes/medical-record/episodes';
import type { EpisodeSummary } from '@/types/medical-record';

const props = defineProps<{ episode: EpisodeSummary }>();

type Dialog = 'close' | 'cancel' | 'tracking' | null;

const dialog = ref<Dialog>(null);
const busy = ref(false);
const reason = ref('');
const trackingKey = ref<string | null>(null);
const transfer = ref({
    from_location: '',
    to_location: '',
    delivered_by_name: '',
    received_by_name: '',
    page_count: null as number | null,
    notes: '',
});

const page = usePage();
const errors = computed(
    () => (page.props.errors ?? {}) as Record<string, string>,
);

const show = computed({
    get: () => dialog.value !== null,
    set: (open: boolean) => {
        if (!open) {
            dialog.value = null;
        }
    },
});

const titles: Record<Exclude<Dialog, null>, string> = {
    close: 'إغلاق الملف الطبي',
    cancel: 'إلغاء الملف الطبي',
    tracking: 'تسجيل نقل الملف (NIC-MR-FM-27)',
};

function post(
    url: string,
    data: Record<string, unknown>,
    done?: () => void,
): void {
    busy.value = true;
    router.post(url, data, {
        preserveScroll: true,
        onSuccess: () => {
            dialog.value = null;
            reason.value = '';
            done?.();
        },
        onFinish: () => (busy.value = false),
    });
}

function discharge(): void {
    post(episodes.discharge(props.episode.id).url, {});
}

function submit(): void {
    if (dialog.value === 'close') {
        post(episodes.close(props.episode.id).url, { reason: reason.value });
    } else if (dialog.value === 'cancel') {
        post(episodes.cancel(props.episode.id).url, { reason: reason.value });
    } else if (dialog.value === 'tracking') {
        trackingKey.value ??= crypto.randomUUID();
        post(
            episodes.tracking(props.episode.id).url,
            { ...transfer.value, idempotency_key: trackingKey.value },
            () => {
                trackingKey.value = null;
                transfer.value = {
                    ...transfer.value,
                    from_location: transfer.value.to_location,
                    to_location: '',
                    notes: '',
                };
            },
        );
    }
}

const input =
    'w-full rounded-lg border border-hospital-border px-3 py-1.5 text-sm';
</script>

<template>
    <div class="flex flex-wrap gap-2">
        <button
            v-if="episode.can_discharge"
            type="button"
            class="rounded-lg border border-hospital-border px-3 py-1 text-xs"
            :disabled="busy"
            @click="discharge"
        >
            تسجيل الخروج
        </button>
        <button
            v-if="episode.can_close"
            type="button"
            class="rounded-lg border border-hospital-border px-3 py-1 text-xs"
            @click="dialog = 'close'"
        >
            إغلاق الملف
        </button>
        <button
            v-if="episode.can_track"
            type="button"
            class="rounded-lg border border-hospital-border px-3 py-1 text-xs"
            @click="dialog = 'tracking'"
        >
            نقل الملف
        </button>
        <a
            v-if="episode.can_print"
            :href="episodes.print(episode.id).url"
            target="_blank"
            class="rounded-lg border border-hospital-border px-3 py-1 text-xs"
        >
            طباعة الملف
        </a>
        <button
            v-if="episode.can_cancel"
            type="button"
            class="rounded-lg border border-hospital-danger px-3 py-1 text-xs text-hospital-danger"
            @click="dialog = 'cancel'"
        >
            إلغاء
        </button>

        <Modal v-model="show" :title="dialog ? titles[dialog] : ''" size="md">
            <div class="space-y-3">
                <template v-if="dialog === 'tracking'">
                    <div class="grid gap-3 md:grid-cols-2">
                        <label class="text-xs">
                            من (المكان)
                            <input
                                v-model="transfer.from_location"
                                :class="input"
                            />
                        </label>
                        <label class="text-xs">
                            إلى (المكان)
                            <input
                                v-model="transfer.to_location"
                                :class="input"
                            />
                        </label>
                        <label class="text-xs">
                            المسلِّم
                            <input
                                v-model="transfer.delivered_by_name"
                                :class="input"
                            />
                        </label>
                        <label class="text-xs">
                            المستلِم
                            <input
                                v-model="transfer.received_by_name"
                                :class="input"
                            />
                        </label>
                        <label class="text-xs">
                            عدد الأوراق
                            <input
                                v-model.number="transfer.page_count"
                                type="number"
                                min="1"
                                :class="input"
                            />
                        </label>
                        <label class="text-xs">
                            ملاحظات
                            <input v-model="transfer.notes" :class="input" />
                        </label>
                    </div>
                    <p class="text-xs text-hospital-text-3">
                        يُسجَّل وقت النقل تلقائياً بتوقيت الخادم ولا يمكن تعديل
                        السطر بعد حفظه.
                    </p>
                </template>
                <template v-else>
                    <label class="block text-xs">
                        السبب
                        {{
                            dialog === 'cancel'
                                ? '(إلزامي)'
                                : '(إلزامي إذا كانت هناك نماذج غير مكتملة)'
                        }}
                        <textarea v-model="reason" rows="3" :class="input" />
                    </label>
                </template>
                <p
                    v-for="(message, key) in errors"
                    :key="key"
                    class="text-xs text-hospital-danger"
                >
                    {{ message }}
                </p>
                <div class="flex justify-end">
                    <button
                        type="button"
                        class="rounded-lg bg-hospital-primary px-4 py-1.5 text-sm text-white"
                        :disabled="busy"
                        @click="submit"
                    >
                        حفظ
                    </button>
                </div>
            </div>
        </Modal>
    </div>
</template>
