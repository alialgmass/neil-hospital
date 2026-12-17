<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { router } from '@inertiajs/vue3';
import { ArrowRight } from 'lucide-vue-next';
import SectionCard from '@/components/medical-record/SectionCard.vue';
import Badge from '@/components/shared/Badge.vue';
import { usePermissions } from '@/composables/usePermissions';
import {
    formatDateTime,
    formStatusLabels,
    formStatusVariants,
} from '@/lib/medicalRecord';
import booking from '@/routes/booking';
import forms from '@/routes/medical-record/forms';
import scanRoutes from '@/routes/medical-record/scans';
import type { FormScreenProps } from '@/types/medical-record';

const props = defineProps<FormScreenProps>();

const { can } = usePermissions();

function uploadScan(event: Event): void {
    const file = (event.target as HTMLInputElement).files?.[0];

    if (!file) {
        return;
    }

    router.post(
        scanRoutes.store(props.instance.id).url,
        { file },
        { forceFormData: true, preserveScroll: true },
    );
}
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
                <a
                    v-if="can('medical_record.print')"
                    :href="forms.print(props.instance.id).url"
                    target="_blank"
                    class="mb-1 inline-block text-hospital-primary underline"
                >
                    طباعة النموذج
                </a>
                <div class="font-mono" dir="ltr">{{ props.form.code }}</div>
                <div>آخر مراجعة: {{ props.instance.revision }}</div>
                <Badge
                    class="mt-2"
                    :variant="formStatusVariants[props.instance.status]"
                    :label="formStatusLabels[props.instance.status]"
                />
            </div>
        </div>

        <div
            v-if="props.form.accepts_paper_scan"
            class="rounded-xl border border-hospital-border bg-white p-4 text-sm"
        >
            <h3 class="mb-2 font-bold">النسخة الورقية الموقعة من المريض</h3>
            <p class="mb-2 text-xs text-hospital-text-3">
                يوقّع المريض على الورق؛ النظام لا يسجل توقيعاً إلكترونياً
                للمريض. تُحفظ النسخة الممسوحة في أرشيف الملف الطبي.
            </p>
            <ul class="mb-2 space-y-1">
                <li v-for="scan in props.scans" :key="scan.id">
                    <a
                        :href="scan.url"
                        target="_blank"
                        class="text-hospital-primary underline"
                        >{{ scan.file_name }}</a
                    >
                </li>
                <li
                    v-if="props.scans.length === 0"
                    class="text-xs text-hospital-text-3"
                >
                    لم تُرفق نسخة بعد
                </li>
            </ul>
            <input
                v-if="props.can_attach_scan"
                type="file"
                accept=".pdf,.jpg,.jpeg,.png,.tif,.tiff,.webp"
                class="text-xs"
                @change="uploadScan"
            />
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
