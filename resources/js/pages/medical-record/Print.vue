<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3';
import { Printer } from 'lucide-vue-next';
import FieldValue from '@/components/medical-record/FieldValue.vue';
import { usePrint } from '@/composables/usePrint';
import { formatDateTime, formStatusLabels } from '@/lib/medicalRecord';
import type { FormScreenProps, FormStatus } from '@/types/medical-record';

const props = defineProps<{
    episode: {
        id: string;
        file_no: string;
        patient_name: string | null;
        admitted_at: string | null;
        discharged_at: string | null;
        status_label: string;
    };
    index: {
        code: string;
        name_ar: string;
        department: string;
        kind: string;
        status: FormStatus;
        copies: number;
    }[];
    forms: FormScreenProps[];
}>();

const { print } = usePrint();

const settings = usePage().props.settings as {
    hospital_name: string;
    hospital_logo_url?: string | null;
};
</script>

<template>
    <div
        class="mr-print bg-white p-6 text-[12px] text-gray-900 print:p-0"
        dir="rtl"
    >
        <Head
            :title="`الملف الطبي — ${props.episode.patient_name ?? props.episode.file_no}`"
        />

        <div class="mb-4 flex justify-end print:hidden">
            <button type="button" class="btn-primary gap-2" @click="print">
                <Printer class="h-4 w-4" />
                طباعة
            </button>
        </div>

        <section v-if="props.index.length" class="mr-page">
            <header class="mr-header">
                <img
                    v-if="settings.hospital_logo_url"
                    :src="settings.hospital_logo_url"
                    alt=""
                    class="h-14 w-14 object-contain"
                />
                <div class="flex-1">
                    <h1 class="text-base font-bold">
                        {{ settings.hospital_name }}
                    </h1>
                    <p>
                        الاسم: {{ props.episode.patient_name }} — الرقم الطبي:
                        {{ props.episode.file_no }}
                    </p>
                </div>
                <div class="text-left text-[11px]" dir="ltr">
                    <div class="font-bold">NIC-INDEX.01</div>
                    <div>
                        Admission:
                        {{ formatDateTime(props.episode.admitted_at) }}
                    </div>
                    <div v-if="props.episode.discharged_at">
                        Discharge:
                        {{ formatDateTime(props.episode.discharged_at) }}
                    </div>
                </div>
            </header>
            <h2 class="mb-2 text-center text-sm font-bold">
                محتويات الملف الطبي
            </h2>
            <table class="print-table">
                <thead>
                    <tr>
                        <th>م</th>
                        <th>الكود</th>
                        <th>النموذج</th>
                        <th>الجهة المسؤولة</th>
                        <th>الحالة</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(form, i) in props.index" :key="form.code">
                        <td>{{ i + 1 }}</td>
                        <td dir="ltr">{{ form.code }}</td>
                        <td>
                            {{ form.name_ar
                            }}<span v-if="form.copies > 1">
                                ({{ form.copies }} نسخ)</span
                            >
                        </td>
                        <td>{{ form.department }}</td>
                        <td>
                            {{
                                form.kind === 'form'
                                    ? formStatusLabels[form.status]
                                    : '—'
                            }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </section>

        <section
            v-for="page in props.forms"
            :key="page.instance.id"
            class="mr-page"
        >
            <header class="mr-header">
                <img
                    v-if="settings.hospital_logo_url"
                    :src="settings.hospital_logo_url"
                    alt=""
                    class="h-14 w-14 object-contain"
                />
                <div class="flex-1">
                    <h1 class="text-base font-bold">
                        {{ settings.hospital_name }}
                    </h1>
                    <p>
                        الاسم: {{ page.episode.patient_name }} — الرقم الطبي:
                        {{ page.episode.file_no }}
                    </p>
                </div>
                <div class="text-left text-[11px]" dir="ltr">
                    <div class="font-bold">{{ page.form.code }}</div>
                    <div>last revision: {{ page.instance.revision }}</div>
                    <div v-if="page.form.repeatable">
                        Copy #{{ page.instance.sequence_no }}
                    </div>
                </div>
            </header>

            <h2 class="mb-2 text-center text-sm font-bold">
                {{ page.form.name_ar }}
                <span class="font-normal" dir="ltr"
                    >— {{ page.form.name_en }}</span
                >
            </h2>

            <div
                v-for="section in page.sections"
                :key="section.key"
                class="mb-3 border border-gray-400 p-2"
            >
                <h3 class="mb-1 border-b border-gray-300 pb-1 font-bold">
                    {{ section.title }}
                    <span class="text-[11px] font-normal"
                        >({{
                            section.responsibilities
                                .map((r) => r.label)
                                .join(' / ')
                        }})</span
                    >
                </h3>

                <div class="grid grid-cols-2 gap-x-4 gap-y-1">
                    <FieldValue
                        v-for="field in section.fields"
                        :key="field.key"
                        :field="field"
                        :value="section.data[field.key]"
                        :reference="page.references[field.key]"
                    />
                </div>

                <div
                    class="mt-2 border-t border-dashed border-gray-300 pt-1 text-[11px]"
                >
                    <template v-if="section.signed_at">
                        التوقيع: <b>{{ section.signed_by_name }}</b> — التوقيت
                        الفعلي:
                        <span dir="ltr">{{
                            formatDateTime(section.signed_at)
                        }}</span>
                        <template v-if="section.workflow_timestamp">
                            · توقيت سير العمل (محسوب):
                            <span dir="ltr">{{
                                formatDateTime(section.workflow_timestamp)
                            }}</span>
                        </template>
                        <span v-if="section.out_of_sequence">
                            · وُقّع خارج التسلسل</span
                        >
                    </template>
                    <span v-else>لم يوقّع</span>
                    <div
                        v-for="signature in section.signatures.filter(
                            (s) => s.action !== 'sign',
                        )"
                        :key="signature.id"
                    >
                        {{ signature.action_label }}:
                        {{ signature.user_name }} —
                        <span dir="ltr">{{
                            formatDateTime(signature.signed_at)
                        }}</span>
                        <span v-if="signature.reason">
                            — السبب: {{ signature.reason }}</span
                        >
                        (نسخة {{ signature.data_version }})
                    </div>
                </div>
            </div>

            <p v-if="page.scans.length" class="text-[11px]">
                مرفق: نسخة ورقية موقعة من المريض ({{
                    page.scans.map((s) => s.file_name).join('، ')
                }})
            </p>
        </section>
    </div>
</template>

<style scoped>
.mr-header {
    display: flex;
    align-items: center;
    gap: 0.75rem;
    border-bottom: 2px solid #f5b400;
    padding-bottom: 0.5rem;
    margin-bottom: 0.75rem;
}
.mr-page + .mr-page {
    margin-top: 2rem;
}
:deep(.print-table) {
    width: 100%;
    border-collapse: collapse;
}
:deep(.print-table th),
:deep(.print-table td) {
    border: 1px solid #9ca3af;
    padding: 2px 4px;
    text-align: start;
    vertical-align: top;
}
@media print {
    .mr-page {
        break-after: page;
    }
    .mr-page + .mr-page {
        margin-top: 0;
    }
}
@page {
    size: A4;
    margin: 12mm;
}
</style>
