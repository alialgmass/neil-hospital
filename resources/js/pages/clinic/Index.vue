<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { FileText, Stethoscope, CheckCircle, TrendingUp } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import Badge from '@/components/shared/Badge.vue';
import DataTable from '@/components/shared/DataTable.vue';
import StatCard from '@/components/shared/StatCard.vue';
import booking from '@/routes/booking';
import { weekdayDoctorFallback } from '@/utils/weekdayDoctor';

interface Booking {
    id: string;
    file_no: string;
    patient_name: string;
    patient_phone?: string;
    visit_time?: string;
    status: 'waiting' | 'confirmed' | 'in_progress' | 'completed' | 'cancelled';
    pay_status: 'unpaid' | 'partial' | 'paid';
    price: number;
    doctor?: { name: string };
    clinic_sheet?: { diagnosis?: string; referral_to?: string | null } | null;
}

const referralLabels: Record<string, string> = {
    labs: 'الفحوصات', surgery: 'العمليات', lasik: 'الليزك', laser: 'الليزر', pentacam: 'البنتكام',
};

const props = defineProps<{
    queue: {
        data: Booking[];
        current_page: number;
        last_page: number;
        total: number;
    };
    date: string;
}>();

const selectedDate = ref(props.date);
const fallbackDoctor = computed(() => weekdayDoctorFallback(props.date));

const totalToday    = computed(() => props.queue.total);
const completedToday = computed(() => props.queue.data.filter((b) => b.status === 'completed').length);
const revenueToday  = computed(() =>
    props.queue.data
        .filter((b) => b.pay_status === 'paid' || b.pay_status === 'partial')
        .reduce((sum, b) => sum + Number(b.price), 0),
);

const columns = [
    { key: 'file_no',       label: 'رقم الملف',   sortable: true },
    { key: 'patient_name',  label: 'المريض',       sortable: true },
    { key: 'patient_phone', label: 'الهاتف' },
    { key: 'doctor',        label: 'الطبيب' },
    { key: 'status',        label: 'الحالة' },
    { key: 'pay_status',    label: 'السداد' },
    { key: 'diagnosis',     label: 'التشخيص' },
    { key: 'referral',      label: 'التوجيه' },
];

function changeDate() {
    router.get('/clinic', { date: selectedDate.value }, { preserveState: true });
}

function goToPage(page: number) {
    router.get('/clinic', { date: selectedDate.value, page }, { preserveState: true });
}
</script>

<template>
    <Head title="العيادة" />

    <!-- Stats Row -->
    <div class="mb-5 grid grid-cols-1 gap-4 sm:grid-cols-3">
        <StatCard label="حجوزات العيادة اليوم" :value="totalToday" color="primary" :icon="Stethoscope" />
        <StatCard label="مكتمل اليوم" :value="completedToday" color="success" :icon="CheckCircle" />
        <StatCard
            label="إيراد العيادة اليوم"
            :value="revenueToday.toLocaleString('en-US')"
            unit="ج.م"
            color="accent"
            :icon="TrendingUp"
        />
    </div>

    <!-- Header with date filter -->
    <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
        <h2 class="text-lg font-bold text-hospital-text">حجوزات قسم العيادة</h2>
        <div class="flex items-center gap-2">
            <input
                v-model="selectedDate"
                type="date"
                class="rounded-lg border border-hospital-border bg-hospital-bg px-3 py-2 text-sm text-hospital-text focus:border-hospital-primary focus:outline-none"
                @change="changeDate"
            />
            <Link
                href="/booking?dept=clinic"
                class="rounded-lg bg-hospital-primary px-4 py-2 text-sm font-medium text-white hover:bg-hospital-primary/90"
            >
                + حجز عيادة
            </Link>
        </div>
    </div>

    <DataTable
        :columns="columns"
        :rows="queue.data"
        :current-page="queue.current_page"
        :last-page="queue.last_page"
        :total="queue.total"
        empty-text="لا يوجد مرضى في قائمة اليوم"
        @page="goToPage"
    >
        <template #cell-doctor="{ row }">
            {{ (row as Booking).doctor?.name ?? fallbackDoctor ?? '—' }}
        </template>
        <template #cell-status="{ value }">
            <Badge :variant="(value as 'waiting' | 'confirmed' | 'in_progress' | 'completed' | 'cancelled')" />
        </template>
        <template #cell-pay_status="{ value }">
            <Badge :variant="(value as 'paid' | 'partial' | 'unpaid')" />
        </template>
        <template #cell-diagnosis="{ row }">
            <span class="line-clamp-1 max-w-xs text-xs text-hospital-text-2">
                {{ (row as Booking).clinic_sheet?.diagnosis ?? '—' }}
            </span>
        </template>
        <template #cell-referral="{ row }">
            <span
                v-if="(row as Booking).clinic_sheet?.referral_to"
                class="rounded-full bg-hospital-accent-pale px-2 py-0.5 text-xs font-medium text-hospital-accent"
            >
                → {{ referralLabels[(row as Booking).clinic_sheet!.referral_to!] ?? (row as Booking).clinic_sheet!.referral_to }}
            </span>
            <span v-else class="text-xs text-hospital-text-3">—</span>
        </template>
        <template #actions="{ row }">
            <div class="flex items-center gap-1">
                <Link
                    :href="`/clinic/${(row as Booking).id}`"
                    class="flex items-center gap-1 rounded px-2 py-1.5 text-xs font-medium text-hospital-primary hover:bg-hospital-primary-pale transition-colors"
                >
                    <Stethoscope class="h-3.5 w-3.5" />
                    تسجيل الكشف
                </Link>
                <a
                    :href="booking.patientFile((row as Booking).file_no).url"
                    class="flex items-center gap-1 rounded px-2 py-1.5 text-xs font-medium text-hospital-primary hover:bg-hospital-primary-pale transition-colors"
                >
                    <FileText class="h-3.5 w-3.5" />
                    فتح الملف
                </a>
            </div>
        </template>
    </DataTable>
</template>
