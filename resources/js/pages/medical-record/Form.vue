<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowRight } from 'lucide-vue-next';
import SectionCard from '@/components/medical-record/SectionCard.vue';
import Badge from '@/components/shared/Badge.vue';
import {
    formatDateTime,
    formStatusLabels,
    formStatusVariants,
} from '@/lib/medicalRecord';
import booking from '@/routes/booking';
import type { FormScreenProps } from '@/types/medical-record';

const props = defineProps<FormScreenProps>();
</script>

<template>
    <div class="space-y-4">
        <Head :title="`${props.form.code} — ${props.form.name_ar}`" />

        <Link
            :href="booking.patientFile(props.episode.file_no).url"
            class="inline-flex items-center gap-1 text-sm text-hospital-primary"
        >
            <ArrowRight class="h-4 w-4" /> العودة لملف المريض
        </Link>

        <div
            class="flex flex-wrap items-start justify-between gap-4 rounded-xl border border-hospital-border bg-white p-4"
        >
            <div>
                <h1 class="text-lg font-bold text-hospital-text">
                    {{ props.form.name_ar }}
                    <span
                        v-if="props.form.repeatable"
                        class="text-sm font-normal text-hospital-text-3"
                    >
                        — نسخة {{ props.instance.sequence_no }}
                    </span>
                </h1>
                <p class="text-sm text-hospital-text-3" dir="ltr">
                    {{ props.form.name_en }}
                </p>
                <p class="mt-2 text-sm text-hospital-text-2">
                    {{ props.episode.patient_name }} · الرقم الطبي:
                    {{ props.episode.file_no }} · الدخول:
                    <span dir="ltr">{{
                        formatDateTime(props.episode.admitted_at)
                    }}</span>
                </p>
            </div>
            <div class="text-end text-xs text-hospital-text-3">
                <div class="font-mono" dir="ltr">{{ props.form.code }}</div>
                <div>آخر مراجعة: {{ props.instance.revision }}</div>
                <Badge
                    class="mt-2"
                    :variant="formStatusVariants[props.instance.status]"
                    :label="formStatusLabels[props.instance.status]"
                />
            </div>
        </div>

        <SectionCard
            v-for="section in props.sections"
            :key="section.key"
            :instance-id="props.instance.id"
            :section="section"
            :references="props.references"
        />
    </div>
</template>
