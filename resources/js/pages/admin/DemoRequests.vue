<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import DataTable from '@/components/shared/DataTable.vue';
import { index } from '@/routes/demo-requests';

interface DemoRequestRow {
    id: number;
    intent: string;
    full_name: string;
    organization_name: string;
    organization_type: string;
    job_title: string;
    phone: string;
    email: string;
    message: string | null;
    created_at: string;
}

defineProps<{
    requests: { data: DemoRequestRow[]; current_page: number; last_page: number; total: number };
}>();

const columns = [
    { key: 'created_at', label: 'الوقت' },
    { key: 'intent', label: 'الطلب' },
    { key: 'full_name', label: 'الاسم' },
    { key: 'organization_name', label: 'المؤسسة' },
    { key: 'phone', label: 'الهاتف' },
    { key: 'email', label: 'البريد الإلكتروني' },
    { key: 'message', label: 'الرسالة' },
];

function goToPage(page: number): void {
    router.get(index.url({ query: { page } }), {}, { preserveState: true });
}
</script>

<template>
    <Head title="طلبات العرض" />

    <div class="mb-5">
        <h2 class="text-lg font-bold text-hospital-text">طلبات العرض</h2>
        <p class="mt-1 text-sm text-hospital-text-2">الطلبات المرسلة من صفحة التعريف بالنظام.</p>
    </div>

    <DataTable
        :columns="columns"
        :rows="requests.data"
        :current-page="requests.current_page"
        :last-page="requests.last_page"
        :total="requests.total"
        empty-text="لا توجد طلبات بعد"
        @page="goToPage"
    >
        <template #cell-full_name="{ row }">
            <span class="block font-medium">{{ (row as unknown as DemoRequestRow).full_name }}</span>
            <span class="text-xs text-hospital-text-2">{{ (row as unknown as DemoRequestRow).job_title }}</span>
        </template>
        <template #cell-organization_name="{ row }">
            <span class="block font-medium">{{ (row as unknown as DemoRequestRow).organization_name }}</span>
            <span class="text-xs text-hospital-text-2">{{ (row as unknown as DemoRequestRow).organization_type }}</span>
        </template>
        <template #cell-phone="{ value }">
            <a :href="`tel:${String(value).replace(/[^\d+]/g, '')}`" dir="ltr" class="text-hospital-primary hover:underline">{{ value }}</a>
        </template>
        <template #cell-email="{ value }">
            <a :href="`mailto:${value}`" dir="ltr" class="text-hospital-primary hover:underline">{{ value }}</a>
        </template>
        <template #cell-message="{ value }">
            <span class="block max-w-sm text-sm whitespace-pre-line">{{ value ?? '—' }}</span>
        </template>
    </DataTable>
</template>
