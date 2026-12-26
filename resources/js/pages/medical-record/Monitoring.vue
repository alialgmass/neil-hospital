<script setup lang="ts">
import { Head, Link, usePoll } from '@inertiajs/vue3';
import { AlarmClock, FileClock, FolderOpen } from 'lucide-vue-next';
import { computed } from 'vue';
import Badge from '@/components/shared/Badge.vue';
import StatCard from '@/components/shared/StatCard.vue';
import { formatDateTime } from '@/lib/medicalRecord';
import booking from '@/routes/booking';
import forms from '@/routes/medical-record/forms';

interface MonitoringRow {
    id: string;
    file_no: string;
    patient_name: string | null;
    service_name: string | null;
    dept: string;
    dept_label: string;
    status: string;
    status_label: string;
    admitted_at: string;
    progress: { completed: number; total: number };
    missing_signatures: { label: string; count: number }[];
    overdue: { label: string; due_at: string; form_instance_id: string | null }[];
}

const props = defineProps<{ episodes: MonitoringRow[] }>();

// «متأخر» depends on the clock, so keep the list current without a manual reload.
usePoll(60_000, { only: ['episodes'] });

const openCount = computed(
    () => props.episodes.filter((e) => e.status === 'open').length,
);
const dischargedCount = computed(
    () => props.episodes.filter((e) => e.status === 'discharged').length,
);
const overdueCount = computed(
    () => props.episodes.filter((e) => e.overdue.length > 0).length,
);

function patientRecordUrl(fileNo: string): string {
    return booking.patientFile(fileNo, { query: { tab: 'medical_record' } }).url;
}
</script>

<template>
    <div class="space-y-4">
        <Head title="متابعة الملفات الطبية" />

        <div>
            <h1 class="text-lg font-bold text-hospital-text">
                متابعة الملفات الطبية
            </h1>
            <p class="text-sm text-hospital-text-3">
                الملفات المفتوحة والتي سُجّل خروجها ولم تُغلق. «متأخر» يعني
                تجاوز توقيت سير العمل المحسوب دون توقيع — وهو مؤشر للمتابعة وليس
                توقيتاً للرعاية. تُحدَّث القائمة كل دقيقة.
            </p>
        </div>

        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <StatCard
                label="ملفات مفتوحة"
                :value="openCount"
                color="primary"
                :icon="FolderOpen"
            />
            <StatCard
                label="خرج المريض ولم يُغلق الملف"
                :value="dischargedCount"
                color="warning"
                :icon="FileClock"
            />
            <StatCard
                label="ملفات بها خطوات متأخرة"
                :value="overdueCount"
                color="danger"
                :icon="AlarmClock"
            />
        </div>

        <div
            class="overflow-x-auto rounded-xl border border-hospital-border bg-white"
        >
            <table class="w-full text-sm">
                <thead class="bg-hospital-bg text-xs text-hospital-text-3">
                    <tr>
                        <th class="p-3 text-start whitespace-nowrap">المريض</th>
                        <th class="p-3 text-start whitespace-nowrap">القسم</th>
                        <th class="p-3 text-start whitespace-nowrap">الحالة</th>
                        <th class="p-3 text-start whitespace-nowrap">الدخول</th>
                        <th class="p-3 text-start whitespace-nowrap">الاكتمال</th>
                        <th class="p-3 text-start whitespace-nowrap">
                            توقيعات ناقصة
                        </th>
                        <th class="p-3 text-start whitespace-nowrap">
                            متأخر عن سير العمل
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="episode in episodes"
                        :key="episode.id"
                        class="border-t border-hospital-border align-top"
                        :class="{ 'bg-hospital-danger-pale/40': episode.overdue.length }"
                    >
                        <td class="p-3">
                            <Link
                                :href="patientRecordUrl(episode.file_no)"
                                class="font-medium text-hospital-primary hover:underline"
                            >
                                {{ episode.patient_name ?? '—' }}
                            </Link>
                            <div class="text-xs text-hospital-text-3">
                                {{ episode.file_no }}
                            </div>
                        </td>
                        <td class="p-3">
                            <div class="font-medium">{{ episode.dept_label }}</div>
                            <div
                                v-if="episode.service_name"
                                class="text-xs text-hospital-text-3"
                            >
                                {{ episode.service_name }}
                            </div>
                        </td>
                        <td class="p-3">
                            <Badge
                                :variant="episode.status === 'open' ? 'info' : 'warning'"
                                :label="episode.status_label"
                            />
                        </td>
                        <td class="p-3 text-xs whitespace-nowrap" dir="ltr">
                            {{ formatDateTime(episode.admitted_at) }}
                        </td>
                        <td class="p-3 text-xs whitespace-nowrap">
                            <div class="mb-1 tabular-nums">
                                {{ episode.progress.completed }} /
                                {{ episode.progress.total }}
                            </div>
                            <div
                                class="h-1.5 w-20 overflow-hidden rounded-full bg-hospital-bg"
                            >
                                <div
                                    class="h-full rounded-full bg-hospital-success"
                                    :style="{
                                        width: `${episode.progress.total ? Math.round((episode.progress.completed / episode.progress.total) * 100) : 0}%`,
                                    }"
                                />
                            </div>
                        </td>
                        <td class="p-3 text-xs">
                            <div
                                v-for="item in episode.missing_signatures"
                                :key="item.label"
                            >
                                {{ item.label }}: {{ item.count }}
                            </div>
                            <span
                                v-if="!episode.missing_signatures.length"
                                class="text-hospital-text-3"
                                >—</span
                            >
                        </td>
                        <td class="p-3 text-xs">
                            <div
                                v-for="item in episode.overdue"
                                :key="item.label"
                                class="mb-1 text-hospital-danger"
                            >
                                <Link
                                    v-if="item.form_instance_id"
                                    :href="forms.show(item.form_instance_id).url"
                                    class="underline"
                                >
                                    {{ item.label }}
                                </Link>
                                <span v-else>{{ item.label }}</span>
                                <span dir="ltr" class="ms-1"
                                    >({{ formatDateTime(item.due_at) }})</span
                                >
                            </div>
                            <span
                                v-if="!episode.overdue.length"
                                class="text-hospital-text-3"
                                >—</span
                            >
                        </td>
                    </tr>
                    <tr v-if="episodes.length === 0">
                        <td
                            colspan="7"
                            class="p-6 text-center text-hospital-text-3"
                        >
                            لا توجد ملفات مفتوحة
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
