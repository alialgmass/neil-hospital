<script setup lang="ts" generic="T extends BoardCase">
import { computed } from 'vue';
import { caseService } from '@/utils/surgeryCase';

export interface BoardCase {
    id: string;
    procedure?: string | null;
    status: string;
    booking?: {
        file_no?: string;
        patient_name?: string;
        service_name?: string | null;
    } | null;
    surgeon?: { name: string } | null;
}

const props = defineProps<{
    surgeries: T[];
    orRooms: { beds: { surgery?: { id: string } | null }[] }[];
}>();

const emit = defineEmits<{ open: [surgery: T] }>();

/** Open cases no bed card shows: no bed yet, or a bed another case occupies. */
const cases = computed(() => {
    const onBoard = new Set(
        props.orRooms.flatMap((room) =>
            room.beds.map((bed) => bed.surgery?.id),
        ),
    );

    return props.surgeries.filter(
        (surgery) =>
            ['scheduled', 'prep', 'in_progress'].includes(surgery.status) &&
            !onBoard.has(surgery.id),
    );
});
</script>

<template>
    <div
        v-if="cases.length"
        class="mb-4 rounded-xl border border-hospital-warning/40 bg-white p-3"
    >
        <p class="mb-2 text-sm font-bold text-hospital-text">
            حالات غير ظاهرة على الأسرّة ({{ cases.length }})
            <span class="text-xs font-normal text-hospital-text-3">
                لتحديد سرير لحالة بدون سرير اختر حجزها من «جدولة»
            </span>
        </p>
        <div class="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-4">
            <button
                v-for="surgery in cases"
                :key="surgery.id"
                type="button"
                class="rounded-lg border border-hospital-border bg-hospital-bg p-2 text-start text-xs hover:border-hospital-primary"
                @click="emit('open', surgery)"
            >
                <span class="block text-sm font-bold text-hospital-text">{{
                    surgery.booking?.patient_name ?? '—'
                }}</span>
                <span class="block font-semibold text-hospital-primary">{{
                    caseService(surgery) ?? 'بدون خدمة'
                }}</span>
                <span class="block text-hospital-text-3"
                    >{{ surgery.booking?.file_no }} ·
                    {{ surgery.surgeon?.name ?? 'بدون طبيب' }}</span
                >
            </button>
        </div>
    </div>
</template>
