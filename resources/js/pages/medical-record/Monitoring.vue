<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { formatDateTime } from '@/lib/medicalRecord';
import booking from '@/routes/booking';

defineProps<{
    episodes: {
        id: string;
        file_no: string;
        patient_name: string | null;
        service_name: string | null;
        dept_label: string;
        status_label: string;
        admitted_at: string;
        progress: { completed: number; total: number };
        missing_signatures: { label: string; count: number }[];
        overdue: { label: string; due_at: string }[];
    }[];
}>();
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
                توقيتاً للرعاية.
            </p>
        </div>

        <div
            class="overflow-x-auto rounded-xl border border-hospital-border bg-white"
        >
            <table class="w-full text-sm">
                <thead class="bg-hospital-bg text-xs text-hospital-text-3">
                    <tr>
                        <th class="p-2 text-start">المريض</th>
                        <th class="p-2 text-start">القسم</th>
                        <th class="p-2 text-start">الدخول</th>
                        <th class="p-2 text-start">الاكتمال</th>
                        <th class="p-2 text-start">توقيعات ناقصة</th>
                        <th class="p-2 text-start">متأخر عن سير العمل</th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="episode in episodes"
                        :key="episode.id"
                        class="border-t border-hospital-border align-top"
                    >
                        <td class="p-2">
                            <Link
                                :href="booking.patientFile(episode.file_no).url"
                                class="font-medium text-hospital-primary"
                            >
                                {{ episode.patient_name }}
                            </Link>
                            <div class="text-xs text-hospital-text-3">
                                {{ episode.file_no }} ·
                                {{ episode.status_label }}
                            </div>
                        </td>
                        <td class="p-2">
                            {{ episode.service_name ?? episode.dept_label }}
                        </td>
                        <td class="p-2 text-xs" dir="ltr">
                            {{ formatDateTime(episode.admitted_at) }}
                        </td>
                        <td class="p-2 text-xs">
                            {{ episode.progress.completed }} /
                            {{ episode.progress.total }}
                        </td>
                        <td class="p-2 text-xs">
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
                        <td class="p-2 text-xs">
                            <div
                                v-for="item in episode.overdue"
                                :key="item.label"
                                class="text-hospital-danger"
                            >
                                {{ item.label }}
                                <span dir="ltr"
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
                            colspan="6"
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
