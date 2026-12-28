<script setup lang="ts">
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import {
    CalendarPlus,
    Edit3,
    Trash2,
    Printer,
    Barcode,
    Search,
    X,
    CreditCard,
    PhoneCall,
    MoreHorizontal,
} from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import Badge from '@/components/shared/Badge.vue';
import DataTable from '@/components/shared/DataTable.vue';
import ExportBar from '@/components/shared/ExportBar.vue';
import Modal from '@/components/shared/Modal.vue';
import StatCard from '@/components/shared/StatCard.vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    NO_PERMISSION_TITLE,
    usePermissions,
} from '@/composables/usePermissions';
import { formatShortDate } from '@/lib/date';
import BookingForm from './Partials/BookingForm.vue';

interface Booking {
    id: string;
    file_no: string;
    patient_name: string;
    patient_phone?: string;
    patient_age?: number;
    national_id?: string;
    gender?: string;
    dept: string;
    service_id?: string;
    service_name?: string;
    doctor_id?: string;
    ins_company_id?: string;
    visit_date: string;
    visit_time?: string;
    price: number;
    discount?: number;
    ins_amount?: number;
    paid_amount: number;
    pay_method?: string;
    pay_status: 'unpaid' | 'partial' | 'paid';
    status:
        | 'waiting'
        | 'confirmed'
        | 'in_progress'
        | 'completed'
        | 'completed_electronic'
        | 'cancelled';
    visit_note?: string;
    eye_side?: string;
    analysis_type?: string;
    analysis_notes?: string;
    doctor?: { id: string; name: string };
    insuranceCompany?: { id: string; name: string };
    insurance_company?: { id: string; name: string } | null;
    surgery?: { id: string; or_bed_id?: number | string | null } | null;
}

interface Props {
    bookings: {
        data: Booking[];
        current_page: number;
        last_page: number;
        total: number;
        per_page: number;
    };
    filters: {
        date?: string;
        date_from?: string;
        date_to?: string;
        dept?: string;
        status?: string;
        pay_status?: string;
        search?: string;
    };
    todayStats: Record<string, number>;
    services?: {
        id: string;
        name: string;
        dept: string;
        price: number;
        ins_price: number;
    }[];
    doctors?: { id: string; name: string; is_active: boolean }[];
    priceLists?: {
        id: string;
        name: string;
        ins_company_id: string;
        ins_coverage: number;
        items: { service_id: string; price: number }[];
    }[];
    insuranceCompanies?: { id: string; name: string }[];
    orRooms?: {
        id: number;
        name: string;
        beds: { id: number; bed_number: number }[];
    }[];
    today?: string;
    /** Call-center preliminary bookings waiting for reception to confirm. */
    preBookings?: PreBooking[];
}

interface PreBooking {
    id: string;
    patient_name: string;
    patient_phone: string;
    national_id: string | null;
    file_no: string | null;
    dept: string;
    service_id: string | null;
    doctor_id: string | null;
    ins_company_id: string | null;
    insurance_company?: { id: string; name: string } | null;
    preferred_date: string;
    preferred_time: string | null;
    notes: string | null;
    service?: { id: string; name: string } | null;
    doctor?: { id: string; name: string } | null;
    creator?: { id: number; name: string } | null;
}

const props = defineProps<Props>();

// ── Permissions ──
const page = usePage<{
    permissions?: string[];
    moduleStatus?: Record<string, boolean>;
    bookingStatusVisibility?: Record<string, boolean>;
}>();
const { can } = usePermissions();
const canPay = computed(() => can('booking.pay'));
const canCreate = computed(() => can('booking.create'));
const canEdit = computed(() => can('booking.edit'));
const canDelete = computed(() => can('booking.delete'));
const canEditCompleted = computed(() => can('booking.edit_completed'));
const canViewPrices = computed(() => can('booking.view_prices'));

// ── State ──
const showCreateModal = ref(false);

// ── Call-center preliminary bookings → prefilled create form ──
const createPrefill = ref<Record<string, unknown> | undefined>(undefined);
const createFormKey = ref(0);

function openCreate(prefill?: Record<string, unknown>) {
    if (!canCreate.value) {
        return;
    }

    createPrefill.value = prefill;
    createFormKey.value++;
    showCreateModal.value = true;
}

function convertPreBooking(pre: PreBooking) {
    openCreate({
        pre_booking_id: pre.id,
        patient_name: pre.patient_name,
        patient_phone: pre.patient_phone,
        national_id: pre.national_id ?? '',
        dept: pre.dept,
        service_id: pre.service_id ?? '',
        doctor_id: pre.doctor_id ?? '',
        ins_company_id: pre.ins_company_id ?? '',
        ...(pre.ins_company_id ? { pay_method: 'insurance' } : {}),
        visit_date: pre.preferred_date,
        visit_time: pre.preferred_time ?? '',
        visit_note: pre.notes ?? '',
    });
}
const editBooking = ref<Booking | null>(null);
const deleteTarget = ref<Booking | null>(null);

// ── Pay modal ──
const payTarget = ref<Booking | null>(null);
const payForm = useForm({ paid_amount: '', pay_method: 'cash' });

const isPayModalOpen = computed({
    get: () => !!payTarget.value,
    set: (val) => {
        if (!val) {
            payTarget.value = null;
            payForm.reset();
        }
    },
});

// The booking's own price is the only source of truth for what is still owed
// — the pay modal collects an amount, it never re-prices the case.
function patientRemaining(booking: Booking): number {
    const net = Math.max(
        0,
        Number(booking.price ?? 0) -
            (Number(booking.discount) || 0) -
            (Number(booking.ins_amount) || 0),
    );

    return Math.max(0, net - Number(booking.paid_amount));
}

const payRemaining = computed(() =>
    payTarget.value ? patientRemaining(payTarget.value) : 0,
);

// Insurance / contract is the booking's deal, not a way to hand money over.
const isThirdPartyPayTarget = computed(() =>
    ['insurance', 'contract'].includes(payTarget.value?.pay_method ?? ''),
);

/** An insurance booking is payable here only for the patient's own share. */
function canCollect(booking: Booking): boolean {
    return (
        booking.pay_status !== 'paid' &&
        (!isInsuranceBooking(booking) || patientRemaining(booking) > 0)
    );
}

function openPay(booking: Booking) {
    if (!canPay.value) {
        return;
    }

    payTarget.value = booking;
    payForm.clearErrors();
    payForm.paid_amount = String(payRemaining.value || '');
    payForm.pay_method = ['card', 'transfer'].includes(booking.pay_method ?? '')
        ? booking.pay_method!
        : 'cash';
}

function submitPay() {
    if (!payTarget.value) {
        return;
    }

    // The real outcome (success or rejection — e.g. an already-paid
    // booking rejecting a 0 write-off) is shown from the backend's flash
    // message by AppLayout globally; never assume success here.
    payForm.patch(`/booking/${payTarget.value.id}/pay`, {
        onSuccess: () => {
            payTarget.value = null;
            payForm.reset();
        },
    });
}
const search = ref(props.filters.search ?? '');
const selectedDept = ref(props.filters.dept ?? '');
const selectedStatus = ref(props.filters.status ?? '');
const dateFrom = ref(props.filters.date_from ?? '');
const dateTo = ref(props.filters.date_to ?? '');

let searchTimeout: ReturnType<typeof setTimeout> | null = null;
watch([search, selectedDept, selectedStatus], () => {
    if (searchTimeout) {
        clearTimeout(searchTimeout);
    }

    searchTimeout = setTimeout(() => {
        applySearch();
    }, 300);
});

const deptLabels: Record<string, string> = {
    clinic: 'العيادة',
    labs: 'الفحوصات',
    surgery: 'العمليات',
    lasik: 'الليزك',
    laser: 'الليزر',
    pentacam: 'البنتكام',
};

const moduleStatus = computed(
    () => (page.props.moduleStatus as Record<string, boolean>) ?? {},
);
const visibleDeptLabels = computed<Record<string, string>>(() =>
    Object.fromEntries(
        Object.entries(deptLabels).filter(
            ([key]) => moduleStatus.value[key] !== false,
        ),
    ),
);

function isInsuranceBooking(booking: Booking): boolean {
    return (
        booking.pay_method === 'insurance' || Boolean(booking.ins_company_id)
    );
}

const allColumns = [
    { key: 'file_no', label: 'رقم الملف', sortable: true, class: 'whitespace-nowrap' },
    { key: 'patient_name', label: 'المريض', sortable: true },
    { key: 'dept', label: 'القسم' },
    { key: 'service', label: 'الخدمة' },
    { key: 'visit_date', label: 'التاريخ', sortable: true },
    { key: 'doctor', label: 'الطبيب' },
    { key: 'price', label: 'السعر' },
    { key: 'insurance', label: 'التأمين' },
    { key: 'pay_status', label: 'السداد' },
    { key: 'status', label: 'الحالة' },
];

const columns = computed(() =>
    allColumns.filter(
        (column) => column.key !== 'price' || canViewPrices.value,
    ),
);

const allStatCards = [
    {
        key: 'clinic',
        label: 'العيادة',
        color: 'primary' as const,
    },
    {
        key: 'labs',
        label: 'الفحوصات',
        color: 'accent' as const,
    },
    {
        key: 'surgery',
        label: 'العمليات',
        color: 'warning' as const,
    },
    {
        key: 'lasik',
        label: 'الليزك',
        color: 'success' as const,
    },
    {
        key: 'laser',
        label: 'الليزر',
        color: 'danger' as const,
    },
    {
        key: 'pentacam',
        label: 'البنتكام',
        color: 'accent' as const,
    },
];

const statCards = computed(() =>
    allStatCards
        .filter((stat) => moduleStatus.value[stat.key] !== false)
        .map((stat) => ({ ...stat, value: props.todayStats[stat.key] ?? 0 })),
);

const currentDeptLabel = computed(() =>
    selectedDept.value
        ? (deptLabels[selectedDept.value] ?? selectedDept.value)
        : 'كل الحجوزات',
);

const hasActiveFilters = computed(() =>
    Boolean(
        search.value || selectedStatus.value || dateFrom.value || dateTo.value,
    ),
);

/** Resets search, status and dates; the department tab is kept. */
function clearFilters() {
    search.value = '';
    selectedStatus.value = '';
    dateFrom.value = '';
    dateTo.value = '';
    applySearch();
}

function applySearch() {
    router.get(
        '/booking',
        {
            date_from: dateFrom.value,
            date_to: dateTo.value,
            dept: selectedDept.value,
            status: selectedStatus.value,
            search: search.value,
        },
        { preserveState: true, replace: true },
    );
}

function goToPage(page: number) {
    router.get('/booking', { ...props.filters, page }, { preserveState: true });
}

function confirmDelete(booking: Booking) {
    if (!canDelete.value) {
        return;
    }

    deleteTarget.value = booking;
}

function updateBookingStatus(id: string, status: string) {
    if (!canEdit.value) {
        return;
    }

    router.patch(
        `/booking/${id}/status`,
        { status },
        {
            preserveScroll: true,
            onSuccess: () => toast.success('تم تحديث الحالة'),
            onError: (errors) =>
                toast.error(Object.values(errors)[0] ?? 'تعذر تحديث الحالة'),
        },
    );
}

// Mirrors BookingStatus::config() transition rules
const bookingNextStatesAll: Record<string, { value: string; label: string }[]> =
    {
        waiting: [
            { value: 'confirmed', label: 'مؤكد' },
            { value: 'cancelled', label: 'ملغي' },
        ],
        confirmed: [
            { value: 'in_progress', label: 'جارٍ' },
            { value: 'cancelled', label: 'ملغي' },
        ],
        in_progress: [
            { value: 'completed', label: 'مكتمل' },
            { value: 'cancelled', label: 'ملغي' },
        ],
        completed: [],
        cancelled: [],
    };

const bookingStatusLabel: Record<string, string> = {
    waiting: 'انتظار',
    confirmed: 'مؤكد',
    in_progress: 'جارٍ',
    completed: 'مكتمل',
    completed_electronic: 'مكتمل - إلكتروني',
    cancelled: 'ملغي',
};

const bookingStatusVisibility = computed(
    () => (page.props.bookingStatusVisibility as Record<string, boolean>) ?? {},
);
const isStatusVisible = (status: string): boolean =>
    bookingStatusVisibility.value[status] !== false;

const visibleStatusOptions = computed(() =>
    Object.entries(bookingStatusLabel)
        .filter(([key]) => isStatusVisible(key))
        .map(([value, label]) => ({ value, label })),
);

const bookingNextStates = computed<
    Record<string, { value: string; label: string }[]>
>(() => {
    const map: Record<string, { value: string; label: string }[]> = {};

    for (const [current, nexts] of Object.entries(bookingNextStatesAll)) {
        map[current] = nexts.filter((n) => isStatusVisible(n.value));
    }

    return map;
});

function doDelete() {
    if (!deleteTarget.value) {
        return;
    }

    router.delete(`/booking/${deleteTarget.value.id}`, {
        onSuccess: () => {
            // Deleted or refused: AppLayout shows the backend's flash message.
            deleteTarget.value = null;
        },
    });
}

function printReceipt(id: string) {
    window.open(`/booking/${id}/receipt`, '_blank');
}

function printBarcode(id: string) {
    window.open(`/booking/${id}/barcode`, '_blank');
}

function exportExcel() {
    const params = new URLSearchParams({
        date_from: dateFrom.value,
        date_to: dateTo.value,
        dept: selectedDept.value,
        status: selectedStatus.value,
        search: search.value,
    }).toString();

    window.location.href = `/booking/export${params ? '?' + params : ''}`;
}

function openEditBooking(row: Booking) {
    if (
        !canEdit.value ||
        (row.status === 'completed' && !canEditCompleted.value)
    ) {
        return;
    }

    const bedId = row.surgery?.or_bed_id;
    editBooking.value = {
        ...row,
        bed_id: bedId != null ? String(bedId) : '',
        surgery_id: row.surgery?.id,
    } as Booking & { bed_id: string; surgery_id?: string };
}
const isEditModalOpen = computed({
    get: () => !!editBooking.value,
    set: (val) => {
        if (!val) {
            editBooking.value = null;
        }
    },
});
const isDeleteModalOpen = computed({
    get: () => !!deleteTarget.value,
    set: (val) => {
        if (!val) {
            deleteTarget.value = null;
        }
    },
});
</script>

<template>
    <Head title="الحجوزات" />

    <!-- Stats row -->
    <div
        class="stats-row mb-4 grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-6"
    >
        <StatCard
            v-for="stat in statCards"
            :key="stat.label"
            :label="stat.label"
            :value="stat.value"
            :color="stat.color"
        />
    </div>

    <!-- Dept Tabs (Standardized to the reference HTML tabs look) -->
    <div class="tabs mb-4 flex gap-1 border-b-[2px] border-hospital-border">
        <button
            class="tab mb-[-2px] border-b-[2px] px-4 py-2 text-[12px] font-bold transition-all duration-150"
            :class="
                selectedDept === ''
                    ? 'active border-hospital-primary text-hospital-primary'
                    : 'border-transparent text-hospital-text-3 hover:text-hospital-primary'
            "
            @click="
                selectedDept = '';
                applySearch();
            "
        >
            كل الحجوزات
        </button>
        <button
            v-for="(label, key) in visibleDeptLabels"
            :key="key"
            class="tab mb-[-2px] border-b-[2px] px-4 py-2 text-[12px] font-bold transition-all duration-150"
            :class="
                selectedDept === key
                    ? 'active border-hospital-primary text-hospital-primary'
                    : 'border-transparent text-hospital-text-3 hover:text-hospital-primary'
            "
            @click="
                selectedDept = key;
                applySearch();
            "
        >
            {{ label }}
        </button>
    </div>

    <!-- Filter bar: every filter applies as soon as it changes -->
    <div
        class="mb-4 flex flex-wrap items-center gap-2 rounded-[var(--rl)] border border-hospital-border bg-hospital-surface p-2 [box-shadow:var(--sh)]"
    >
        <label
            class="flex h-9 min-w-[260px] flex-1 items-center gap-2 rounded-lg border border-hospital-border bg-hospital-bg px-3 focus-within:border-hospital-primary"
        >
            <Search class="h-4 w-4 shrink-0 text-hospital-text-3" />
            <input
                v-model="search"
                type="search"
                placeholder="بحث باسم المريض أو رقم الملف..."
                class="h-full flex-1 bg-transparent text-[13px] text-hospital-text placeholder-hospital-text-3 focus:outline-none"
                @keyup.enter="applySearch"
            />
        </label>

        <select
            v-model="selectedStatus"
            aria-label="الحالة"
            class="h-9 rounded-lg border border-hospital-border bg-hospital-bg px-3 text-[13px] text-hospital-text focus:border-hospital-primary focus:outline-none"
        >
            <option value="">الحجوزات النشطة</option>
            <option
                v-for="opt in visibleStatusOptions"
                :key="opt.value"
                :value="opt.value"
            >
                {{ opt.label }}
            </option>
        </select>

        <div
            class="flex h-9 items-center gap-1.5 rounded-lg border border-hospital-border bg-hospital-bg px-2 text-[13px] text-hospital-text-2"
        >
            <span class="text-xs font-semibold text-hospital-text-3">من</span>
            <input
                v-model="dateFrom"
                type="date"
                aria-label="من تاريخ"
                class="bg-transparent text-[13px] text-hospital-text focus:outline-none"
                @change="applySearch"
            />
            <span class="text-xs font-semibold text-hospital-text-3">إلى</span>
            <input
                v-model="dateTo"
                type="date"
                aria-label="إلى تاريخ"
                :min="dateFrom || undefined"
                class="bg-transparent text-[13px] text-hospital-text focus:outline-none"
                @change="applySearch"
            />
        </div>

        <button
            v-if="hasActiveFilters"
            type="button"
            class="flex h-9 items-center gap-1 rounded-lg px-2 text-[13px] font-medium text-hospital-text-2 hover:bg-hospital-bg hover:text-hospital-danger"
            @click="clearFilters"
        >
            <X class="h-3.5 w-3.5" />
            مسح الفلاتر
        </button>

        <button
            type="button"
            class="ms-auto flex h-9 items-center gap-1.5 rounded-lg bg-hospital-primary px-4 text-[13px] font-bold text-white shadow-sm transition-colors hover:bg-hospital-primary-light disabled:cursor-not-allowed disabled:opacity-50"
            :disabled="!canCreate"
            :title="canCreate ? undefined : NO_PERMISSION_TITLE"
            @click="openCreate()"
        >
            <CalendarPlus class="h-4 w-4" />
            <span>حجز جديد</span>
        </button>
    </div>

    <!-- Call-center preliminary bookings waiting for confirmation -->
    <div
        v-if="canCreate && preBookings && preBookings.length"
        class="mb-4 overflow-hidden rounded-[var(--rl)] border border-amber-200 bg-amber-50/60 [box-shadow:var(--sh)]"
    >
        <div
            class="flex items-center gap-2 border-b border-amber-200 px-4 py-2.5"
        >
            <PhoneCall class="h-4 w-4 text-amber-700" />
            <p class="text-[13px] font-bold text-amber-800">
                حجوزات مبدئية من الكول سنتر ({{ preBookings.length }})
            </p>
        </div>
        <table class="w-full text-right text-[12px]">
            <tbody>
                <tr
                    v-for="pre in preBookings"
                    :key="pre.id"
                    class="border-b border-amber-100 last:border-0"
                >
                    <td
                        class="px-4 py-2 font-mono whitespace-nowrap text-hospital-text-2"
                    >
                        {{ pre.preferred_date }}
                        {{ pre.preferred_time?.slice(0, 5) ?? '' }}
                    </td>
                    <td class="px-4 py-2">
                        <span class="font-bold text-hospital-text">{{
                            pre.patient_name
                        }}</span>
                        <span class="mr-2 font-mono text-hospital-text-3">{{
                            pre.patient_phone
                        }}</span>
                    </td>
                    <td class="px-4 py-2 text-hospital-text-2">
                        {{ pre.service?.name ?? pre.dept
                        }}<template v-if="pre.doctor">
                            — {{ pre.doctor.name }}</template
                        >
                        <span
                            v-if="pre.insurance_company"
                            class="mr-2 rounded-full bg-hospital-primary/10 px-2 py-0.5 text-[11px] font-bold text-hospital-primary"
                        >
                            {{ pre.insurance_company.name }}
                        </span>
                    </td>
                    <td class="max-w-xs px-4 py-2 text-hospital-text-3">
                        {{ pre.notes ?? '' }}
                    </td>
                    <td class="px-4 py-2 text-hospital-text-3">
                        {{ pre.creator?.name ?? '' }}
                    </td>
                    <td class="px-4 py-2 text-left">
                        <button
                            type="button"
                            class="rounded-md bg-hospital-primary px-3 py-1 text-[11px] font-bold text-white hover:bg-hospital-primary-light"
                            @click="convertPreBooking(pre)"
                        >
                            تحويل لحجز
                        </button>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>

    <!-- Table Card -->
    <div
        class="card overflow-hidden rounded-[var(--rl)] border border-hospital-border bg-white [box-shadow:var(--sh)]"
    >
        <!-- Card Header -->
        <div
            class="card-hd flex items-center justify-between border-b border-hospital-border bg-hospital-surface-2 px-4 py-3"
        >
            <div>
                <p class="card-title text-[13px] font-bold text-hospital-text">
                    {{ currentDeptLabel }}
                </p>
                <p class="card-sub text-[10px] text-hospital-text-3">
                    إجمالي الحجوزات: {{ bookings.total }}
                </p>
            </div>
            <ExportBar @export="exportExcel" @print="() => window.print()" />
        </div>

        <!-- Table -->
        <DataTable
            :columns="columns"
            :rows="bookings.data"
            :current-page="bookings.current_page"
            :last-page="bookings.last_page"
            :total="bookings.total"
            @page="goToPage"
        >
            <template #cell-visit_date="{ value }">
                <span class="whitespace-nowrap font-mono text-xs">{{
                    formatShortDate(value as string)
                }}</span>
            </template>
            <template #cell-dept="{ value }">
                {{ deptLabels[value as string] ?? value }}
            </template>
            <template #cell-service="{ row }">
                {{
                    (row.services as { service_name: string }[] | undefined)
                        ?.length
                        ? (row.services as { service_name: string }[])
                              .map((s) => s.service_name)
                              .join('، ')
                        : (row.service_name as string) || '—'
                }}
            </template>
            <template #cell-doctor="{ row }">
                {{ (row as Booking).doctor?.name ?? '—' }}
            </template>
            <template #cell-price="{ value }">
                <span class="whitespace-nowrap">{{ Number(value).toLocaleString('en-US') }} ج.م</span>
            </template>
            <template #cell-insurance="{ row }">
                <span
                    v-if="isInsuranceBooking(row as Booking)"
                    class="inline-flex flex-col items-start rounded-md bg-hospital-accent-pale px-2 py-0.5 text-[11px] font-bold text-hospital-accent"
                    :title="(row as Booking).insurance_company?.name"
                >
                    تأمين
                    <span
                        v-if="(row as Booking).insurance_company?.name"
                        class="max-w-32 truncate text-[10px] font-medium"
                    >
                        {{ (row as Booking).insurance_company?.name }}
                    </span>
                </span>
                <span
                    v-else
                    class="inline-block rounded-md bg-hospital-surface-2 px-2 py-0.5 text-[11px] font-medium text-hospital-text-3"
                >
                    بدون تأمين
                </span>
            </template>
            <template #cell-pay_status="{ value }">
                <Badge :variant="value as 'paid' | 'partial' | 'unpaid'" />
            </template>
            <template #cell-status="{ row }">
                <select
                    :value="(row as Booking).status"
                    class="rounded border border-s-4 border-hospital-border bg-white px-2 py-1 text-[11px] font-bold text-hospital-text focus:ring-1 focus:ring-hospital-primary focus:outline-none disabled:cursor-not-allowed disabled:opacity-70"
                    :class="{
                        'border-s-hospital-warning':
                            (row as Booking).status === 'waiting',
                        'border-s-hospital-primary':
                            (row as Booking).status === 'confirmed',
                        'border-s-hospital-accent':
                            (row as Booking).status === 'in_progress' ||
                            (row as Booking).status === 'completed_electronic',
                        'border-s-hospital-success':
                            (row as Booking).status === 'completed',
                        'border-s-hospital-danger':
                            (row as Booking).status === 'cancelled',
                    }"
                    :disabled="
                        !canEdit ||
                        !bookingNextStates[(row as Booking).status]?.length
                    "
                    :title="canEdit ? undefined : NO_PERMISSION_TITLE"
                    @change="
                        updateBookingStatus(
                            (row as Booking).id,
                            ($event.target as HTMLSelectElement).value,
                        )
                    "
                >
                    <option :value="(row as Booking).status" disabled>
                        {{ bookingStatusLabel[(row as Booking).status] }}
                    </option>
                    <option
                        v-for="next in bookingNextStates[
                            (row as Booking).status
                        ]"
                        :key="next.value"
                        :value="next.value"
                    >
                        {{ next.label }}
                    </option>
                </select>
            </template>
            <template #actions="{ row }">
                <div class="flex items-center justify-end gap-2">
                    <!-- Pay button — the patient still owes something -->
                    <button
                        v-if="canCollect(row as Booking)"
                        type="button"
                        :title="canPay ? 'تسجيل دفعة' : NO_PERMISSION_TITLE"
                        :disabled="!canPay"
                        class="rounded p-1.5 text-hospital-text-3 transition-colors hover:bg-hospital-success-pale hover:text-hospital-success disabled:cursor-not-allowed disabled:opacity-40 disabled:hover:bg-transparent"
                        @click="openPay(row as Booking)"
                    >
                        <CreditCard class="h-4 w-4" />
                    </button>
                    <button
                        type="button"
                        :title="
                            canEdit &&
                            ((row as Booking).status !== 'completed' ||
                                canEditCompleted)
                                ? 'تعديل'
                                : NO_PERMISSION_TITLE
                        "
                        class="rounded p-1.5 text-hospital-text-3 transition-colors hover:bg-hospital-warning-pale hover:text-hospital-warning disabled:cursor-not-allowed disabled:opacity-40 disabled:hover:bg-transparent"
                        :disabled="
                            !canEdit ||
                            ((row as Booking).status === 'completed' &&
                                !canEditCompleted)
                        "
                        @click="openEditBooking(row as Booking)"
                    >
                        <Edit3 class="h-4 w-4" />
                    </button>
                    <DropdownMenu>
                        <DropdownMenuTrigger :as-child="true">
                            <button
                                type="button"
                                title="المزيد"
                                aria-label="المزيد"
                                class="rounded p-1.5 text-hospital-text-3 transition-colors hover:bg-hospital-bg hover:text-hospital-text"
                            >
                                <MoreHorizontal class="h-4 w-4" />
                            </button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end" class="w-44">
                            <DropdownMenuItem
                                @click="printReceipt((row as Booking).id)"
                            >
                                <Printer />
                                طباعة إيصال
                            </DropdownMenuItem>
                            <DropdownMenuItem
                                @click="printBarcode((row as Booking).id)"
                            >
                                <Barcode />
                                طباعة باركود
                            </DropdownMenuItem>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem
                                variant="destructive"
                                :disabled="!canDelete"
                                @click="confirmDelete(row as Booking)"
                            >
                                <Trash2 />
                                {{ canDelete ? 'حذف' : NO_PERMISSION_TITLE }}
                            </DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                </div>
            </template>
        </DataTable>
    </div>

    <!-- Create Modal -->
    <Modal v-model="showCreateModal" size="xl" flush>
        <template #header="{ close }">
            <div
                class="flex items-center justify-between rounded-t-2xl px-6 py-4"
                style="background: linear-gradient(135deg, #072e63, #0a4fa6)"
            >
                <div class="flex items-center gap-3">
                    <div
                        class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-white/15"
                    >
                        <CalendarPlus class="h-5 w-5 text-white" />
                    </div>
                    <div>
                        <p class="text-base font-bold text-white">
                            شاشة الحجز الداخلي
                        </p>
                        <p class="text-xs text-white/60">
                            رقم الحجز: سيتم توليده تلقائياً
                        </p>
                    </div>
                </div>
                <button
                    type="button"
                    class="rounded-lg p-1.5 text-white/70 transition-colors hover:bg-white/20 hover:text-white"
                    @click="close"
                >
                    <X class="h-5 w-5" />
                </button>
            </div>
        </template>
        <BookingForm
            :key="createFormKey"
            :services="(services as any) ?? []"
            :doctors="(doctors as any) ?? []"
            :insurance-companies="(insuranceCompanies as any) ?? []"
            :price-lists="(priceLists as any) ?? []"
            :or-rooms="(orRooms as any) ?? []"
            :booking="createPrefill"
            :today="today"
            submit-url="/booking"
            submit-method="post"
            @success="
                showCreateModal = false;
                toast.success('تم إنشاء الحجز بنجاح');
            "
            @cancel="showCreateModal = false"
        />
    </Modal>

    <!-- Edit Modal -->
    <Modal v-model="isEditModalOpen" size="xl" flush @close="editBooking = null">
        <template #header="{ close }">
            <div
                class="flex items-center justify-between rounded-t-2xl px-6 py-4"
                style="background: linear-gradient(135deg, #072e63, #0a4fa6)"
            >
                <div class="flex items-center gap-3">
                    <div
                        class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-white/15"
                    >
                        <Edit3 class="h-5 w-5 text-white" />
                    </div>
                    <div>
                        <p class="text-base font-bold text-white">
                            تعديل الحجز
                        </p>
                        <p class="text-xs text-white/60">
                            {{ editBooking?.file_no ?? '' }}
                        </p>
                    </div>
                </div>
                <button
                    type="button"
                    class="rounded-lg p-1.5 text-white/70 transition-colors hover:bg-white/20 hover:text-white"
                    @click="close"
                >
                    <X class="h-5 w-5" />
                </button>
            </div>
        </template>
        <BookingForm
            v-if="editBooking"
            :services="(services as any) ?? []"
            :doctors="(doctors as any) ?? []"
            :insurance-companies="(insuranceCompanies as any) ?? []"
            :price-lists="(priceLists as any) ?? []"
            :or-rooms="(orRooms as any) ?? []"
            :booking="editBooking as Record<string, unknown>"
            :today="today"
            :submit-url="`/booking/${editBooking.id}`"
            submit-method="put"
            @success="
                editBooking = null;
                toast.success('تم تحديث الحجز بنجاح');
            "
            @cancel="editBooking = null"
        />
    </Modal>

    <!-- Pay Modal -->
    <Modal v-model="isPayModalOpen" size="sm" title="تسجيل دفعة">
        <div v-if="payTarget" class="space-y-4">
            <!-- Booking summary -->
            <div class="rounded-lg bg-hospital-bg px-4 py-3 text-sm">
                <p class="font-semibold text-hospital-text">
                    {{ payTarget.patient_name }}
                </p>
                <p class="text-xs text-hospital-text-3">
                    {{ payTarget.file_no }} — {{ payTarget.dept }}
                </p>
                <div class="mt-2 flex items-center justify-between text-xs">
                    <span class="text-hospital-text-3">{{
                        isInsuranceBooking(payTarget)
                            ? 'المتبقي على المريض'
                            : 'المبلغ المتبقي'
                    }}</span>
                    <span class="font-bold text-hospital-danger"
                        >{{ payRemaining.toLocaleString('en-US') }} ج</span
                    >
                </div>
            </div>

            <!-- Amount -->
            <div>
                <label
                    class="mb-1 block text-xs font-semibold text-hospital-text-2"
                    >المبلغ المدفوع (ج) *</label
                >
                <input
                    v-model="payForm.paid_amount"
                    type="number"
                    step="0.01"
                    min="0"
                    :max="payRemaining"
                    class="w-full rounded-lg border border-hospital-border bg-hospital-bg px-3 py-2 text-sm text-hospital-text focus:border-hospital-primary focus:outline-none"
                    :class="{
                        'border-hospital-danger': payForm.errors.paid_amount,
                    }"
                />
                <p
                    v-if="payForm.errors.paid_amount"
                    class="mt-1 text-xs text-hospital-danger"
                >
                    {{ payForm.errors.paid_amount }}
                </p>
                <p
                    v-if="Number(payForm.paid_amount) === 0"
                    class="mt-1 text-xs text-hospital-warning"
                >
                    {{
                        isThirdPartyPayTarget
                            ? 'سيتم إقفال نصيب المريض كغير محصَّل.'
                            : 'سيتم تسجيل الحجز كغير محصَّل، وتحويل المبلغ المستحق كدين على الطبيب.'
                    }}
                </p>
            </div>

            <!-- Pay method -->
            <div>
                <label
                    class="mb-1 block text-xs font-semibold text-hospital-text-2"
                    >طريقة الدفع</label
                >
                <select
                    v-model="payForm.pay_method"
                    class="w-full rounded-lg border border-hospital-border bg-hospital-bg px-3 py-2 text-sm text-hospital-text focus:border-hospital-primary focus:outline-none"
                >
                    <option value="cash">كاش</option>
                    <option value="card">شبكة</option>
                    <option value="transfer">تحويل</option>
                </select>
                <p
                    v-if="payForm.errors.pay_method"
                    class="mt-1 text-xs text-hospital-danger"
                >
                    {{ payForm.errors.pay_method }}
                </p>
            </div>
        </div>
        <template #footer>
            <button
                type="button"
                class="rounded-lg border border-hospital-border px-4 py-2 text-sm font-medium text-hospital-text-2 hover:bg-hospital-bg"
                @click="isPayModalOpen = false"
            >
                إلغاء
            </button>
            <button
                type="button"
                :disabled="payForm.processing || payForm.paid_amount == null"
                class="flex items-center gap-2 rounded-lg bg-hospital-success px-5 py-2 text-sm font-semibold text-white transition-colors hover:bg-green-700 disabled:opacity-50"
                @click="submitPay"
            >
                <CreditCard class="h-4 w-4" />
                تأكيد الدفع
            </button>
        </template>
    </Modal>

    <!-- Delete Confirm Modal -->
    <Modal
        v-model="isDeleteModalOpen"
        title="تأكيد الحذف"
        size="sm"
        @close="deleteTarget = null"
    >
        <p class="text-sm text-hospital-text">
            هل أنت متأكد من حذف حجز
            <strong>{{ deleteTarget?.patient_name }}</strong> —
            {{ deleteTarget?.file_no }}؟
        </p>
        <p class="mt-2 text-xs text-hospital-danger">
            سيتم حذف الحجز وجميع بياناته المرتبطة به نهائياً ولا يمكن التراجع.
        </p>
        <template #footer>
            <button
                type="button"
                class="rounded-lg border border-hospital-border px-4 py-2 text-sm font-medium text-hospital-text-2 hover:bg-hospital-bg"
                @click="deleteTarget = null"
            >
                تراجع
            </button>
            <button
                type="button"
                class="rounded-lg bg-hospital-danger px-5 py-2 text-sm font-semibold text-white transition-colors hover:bg-red-700"
                @click="doDelete"
            >
                حذف نهائياً
            </button>
        </template>
    </Modal>
</template>

<style scoped>
/* Remove DataTable's own outer border/rounding/shadow when nested inside the card */
.booking-table-card :deep(> div) {
    border: none;
    border-radius: 0;
    box-shadow: none;
}
</style>
