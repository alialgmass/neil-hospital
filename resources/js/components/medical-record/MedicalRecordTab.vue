<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { ClipboardList, FilePlus2 } from 'lucide-vue-next';
import { ref } from 'vue';
import EpisodeActions from '@/components/medical-record/EpisodeActions.vue';
import Badge from '@/components/shared/Badge.vue';
import {
    formatDateTime,
    formStatusLabels,
    formStatusVariants,
} from '@/lib/medicalRecord';
import episodes from '@/routes/medical-record/episodes';
import forms from '@/routes/medical-record/forms';
import type { MedicalRecordTabData } from '@/types/medical-record';

defineProps<{ data: MedicalRecordTabData }>();

const opening = ref<string | null>(null);

function startForm(episodeId: string, formCode: string): void {
    router.post(forms.store({ episode: episodeId, formCode }).url);
}

function openEpisode(bookingId: string): void {
    opening.value = bookingId;
    router.post(
        episodes.store(bookingId).url,
        {},
        {
            preserveScroll: true,
            onFinish: () => (opening.value = null),
        },
    );
}
</script>

<template>
    <div class="space-y-4">
        <div
            v-if="data.can_open && data.openable_bookings.length"
            class="flex flex-wrap items-center gap-2 rounded-xl border border-dashed border-hospital-border bg-white p-4"
        >
            <span class="text-sm text-hospital-text-3">
                حجوزات عمليات بدون ملف طبي:
            </span>
            <button
                v-for="booking in data.openable_bookings"
                :key="booking.id"
                type="button"
                class="flex items-center gap-2 rounded-lg bg-hospital-primary px-3 py-1.5 text-sm text-white disabled:opacity-60"
                :disabled="opening === booking.id"
                @click="openEpisode(booking.id)"
            >
                <FilePlus2 class="h-4 w-4" />
                فتح ملف طبي — {{ booking.service_name ?? booking.dept }}
                <span v-if="booking.visit_date" class="text-xs opacity-80">
                    ({{ booking.visit_date }})
                </span>
            </button>
        </div>

        <div
            v-if="data.episodes.length === 0"
            class="rounded-xl border border-hospital-border bg-white p-8 text-center text-hospital-text-3"
        >
            لا يوجد ملف طبي داخلي لهذا المريض بعد.
        </div>

        <section
            v-for="episode in data.episodes"
            :key="episode.id"
            class="rounded-xl border border-hospital-border bg-white"
        >
            <header
                class="flex flex-wrap items-center justify-between gap-3 border-b border-hospital-border p-4"
            >
                <div class="flex items-center gap-3">
                    <ClipboardList class="h-5 w-5 text-hospital-primary" />
                    <div>
                        <h3 class="font-bold text-hospital-text">
                            {{ episode.service_name ?? episode.dept_label }}
                            <span
                                class="text-sm font-normal text-hospital-text-3"
                            >
                                — {{ episode.dept_label }}
                            </span>
                        </h3>
                        <p class="text-xs text-hospital-text-3">
                            الرقم الطبي: {{ episode.file_no }} · الدخول:
                            {{ formatDateTime(episode.admitted_at) }}
                            <template v-if="episode.discharged_at">
                                · الخروج:
                                {{ formatDateTime(episode.discharged_at) }}
                            </template>
                        </p>
                    </div>
                </div>
                <EpisodeActions :episode="episode" />
                <div class="flex items-center gap-3">
                    <div class="w-40">
                        <div class="mb-1 text-xs text-hospital-text-3">
                            اكتمال النماذج {{ episode.progress.completed }} /
                            {{ episode.progress.total }}
                        </div>
                        <div class="h-2 rounded-full bg-hospital-bg">
                            <div
                                class="h-2 rounded-full bg-hospital-success"
                                :style="{
                                    width: `${episode.progress.total ? (episode.progress.completed / episode.progress.total) * 100 : 0}%`,
                                }"
                            />
                        </div>
                    </div>
                    <Badge
                        :variant="
                            episode.status === 'open'
                                ? 'confirmed'
                                : episode.status === 'cancelled'
                                  ? 'cancelled'
                                  : 'completed'
                        "
                        :label="episode.status_label"
                    />
                </div>
            </header>

            <div
                v-if="episode.missing_signatures.length"
                class="flex flex-wrap gap-2 border-b border-hospital-border px-4 py-2 text-xs"
            >
                <span class="text-hospital-text-3">توقيعات ناقصة:</span>
                <span
                    v-for="item in episode.missing_signatures"
                    :key="item.label"
                    class="rounded-full bg-hospital-warning/10 px-2 py-0.5 text-hospital-warning"
                >
                    {{ item.label }}: {{ item.count }}
                </span>
            </div>

            <table class="w-full text-sm">
                <thead class="bg-hospital-bg text-xs text-hospital-text-3">
                    <tr>
                        <th class="p-2 text-start">الكود</th>
                        <th class="p-2 text-start">النموذج</th>
                        <th class="p-2 text-start">المسؤول</th>
                        <th class="p-2 text-start">الحالة</th>
                        <th class="p-2 text-start"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="form in episode.forms"
                        :key="form.code"
                        class="border-t border-hospital-border"
                    >
                        <td
                            class="p-2 font-mono text-xs whitespace-nowrap"
                            dir="ltr"
                        >
                            {{ form.code }}
                        </td>
                        <td class="p-2">
                            <div class="font-medium">{{ form.name_ar }}</div>
                            <div class="text-xs text-hospital-text-3" dir="ltr">
                                {{ form.name_en }}
                            </div>
                        </td>
                        <td class="p-2 text-xs text-hospital-text-2">
                            {{ form.department }}
                        </td>
                        <td class="p-2">
                            <Badge
                                v-if="form.kind === 'form'"
                                :variant="formStatusVariants[form.status]"
                                :label="formStatusLabels[form.status]"
                            />
                            <span v-else class="text-xs text-hospital-text-3"
                                >—</span
                            >
                        </td>
                        <td class="p-2 whitespace-nowrap">
                            <Link
                                v-for="instance in form.instances"
                                :key="instance.id"
                                :href="forms.show(instance.id).url"
                                class="me-2 text-xs text-hospital-primary underline"
                            >
                                فتح{{
                                    form.repeatable
                                        ? ` #${instance.sequence_no}`
                                        : ''
                                }}
                            </Link>
                            <button
                                v-if="
                                    form.can_start &&
                                    (form.repeatable ||
                                        form.instances.length === 0)
                                "
                                type="button"
                                class="text-xs text-hospital-primary"
                                @click="startForm(episode.id, form.code)"
                            >
                                {{
                                    form.repeatable && form.instances.length
                                        ? '+ نسخة جديدة'
                                        : 'بدء'
                                }}
                            </button>
                        </td>
                    </tr>
                </tbody>
            </table>

            <details class="border-t border-hospital-border px-4 py-3 text-sm">
                <summary class="cursor-pointer font-medium text-hospital-text">
                    السجل الزمني ({{ episode.timeline.length }})
                </summary>
                <ol class="mt-3 space-y-2 border-s border-hospital-border ps-4">
                    <li
                        v-for="(event, index) in episode.timeline"
                        :key="index"
                        class="text-xs"
                    >
                        <span
                            class="font-mono text-hospital-text-3"
                            dir="ltr"
                            >{{ formatDateTime(event.at) }}</span
                        >
                        — <b>{{ event.action_label }}</b>
                        {{ event.form_name }}
                        <span v-if="event.section_title"
                            >({{ event.section_title }})</span
                        >
                        — {{ event.user_name }}
                        <span v-if="event.reason" class="text-hospital-text-3">
                            — {{ event.reason }}</span
                        >
                        <span
                            v-if="event.out_of_sequence"
                            class="text-hospital-warning"
                        >
                            — خارج التسلسل</span
                        >
                    </li>
                    <li
                        v-if="episode.timeline.length === 0"
                        class="text-xs text-hospital-text-3"
                    >
                        لا توجد أحداث بعد
                    </li>
                </ol>
            </details>
        </section>
    </div>
</template>
