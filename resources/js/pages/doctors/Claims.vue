<script setup lang="ts">
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import {
    Calculator,
    CreditCard,
    X,
    FileText,
    ChevronLeft,
    ChevronRight,
    UserCircle,
    Printer,
    Search,
    PackageOpen,
    Stethoscope,
} from 'lucide-vue-next';
import { ref, computed, onMounted, watch } from 'vue';
import Modal from '@/components/shared/Modal.vue';
import {
    NO_PERMISSION_TITLE,
    usePermissions,
} from '@/composables/usePermissions';
import { formatDate } from '@/lib/date';

interface DoctorSummary {
    doctor: {
        id: string;
        name: string;
        fee_type: string;
        debt_balance?: number;
    };
    total_claims: number;
    paid_amount: number;
    net_due: number;
    /** The part of net_due not payable yet (uncollected / uncompleted cases). */
    expected_dues: number;
}

interface SupplyItem {
    name: string;
    qty: number;
    unit_cost: number;
    total?: number;
}

/** One withheld delegated/anesthesia fee, split out so the receipt can show
 *  what the combined "خصم التفويض والتخدير" figure is actually made of. */
interface DelegationLine {
    role: string;
    role_label: string;
    amount: number;
    doctor_name: string | null;
}

interface ClaimRow {
    booking_id: string;
    file_no: string;
    patient_name: string;
    date: string;
    dept: string;
    service: string;
    paid: number | null;
    ins_amount: number | null;
    is_insurance?: boolean;
    dr_share: number;
    /** Not payable yet: nothing collected, or the case is not completed. */
    is_expected?: boolean;
    debt_incurred?: number;
    delegated_total?: number;
    delegation_lines?: DelegationLine[];
    supplies?: SupplyItem[];
    supply_total?: number;
    role?: 'delegate' | 'anesthesia' | null;
    delegation_status?: 'pending' | 'settled' | null;
}

interface PaymentRecord {
    id: string;
    amount: number;
    paid_at: string;
    method: string;
    notes?: string;
    /** Set when the payout came from a treasury payment voucher. */
    treasury_entry_id?: string | null;
}

interface Claims {
    doctor: {
        id: string;
        name: string;
        fee_type: string;
        debt_balance?: number;
    };
    period_from: string | null;
    period_to: string | null;
    /** Sum of every case's full share, before the debt deduction. */
    gross_claims: number;
    /** Doctor debt deducted from the period total (never per case). */
    debt_deducted: number;
    total_claims: number;
    paid_amount: number;
    net_due: number;
    /** The part of net_due not payable yet (uncollected / uncompleted cases). */
    expected_dues: number;
    /** What is due over all the doctor's periods (negative: owed to the hospital). */
    overall_net_due?: number;
    /** The most that may be paid now for this period. */
    payable?: number;
    /** Period debt not yet in the journal (offered as a zero-amount settlement). */
    unposted_debt?: number;
    rows: ClaimRow[];
    payments: PaymentRecord[];
}

const props = defineProps<{
    summaries: DoctorSummary[];
    claims: Claims | null;
    filters: { doctor_id?: string; from?: string; to?: string };
}>();

// ── Permissions ──
const { can } = usePermissions();
const canPay = computed(() => can('drpayments.write'));

const mounted = ref(false);
onMounted(() => {
    mounted.value = true;
});

const hospitalName = usePage().props.settings.hospital_name;
const hospitalSpecialty = usePage().props.settings.hospital_specialty;

// ── Date filter ──
const fromFilter = ref(props.filters.from ?? '');
const toFilter = ref(props.filters.to ?? '');

function applyFilter() {
    router.get(
        '/dr-claims',
        {
            from: fromFilter.value || undefined,
            to: toFilter.value || undefined,
        },
        { preserveState: true },
    );
}

// ── Doctor table state ──
const search = ref('');
const currentPage = ref(1);
const perPage = 10;

const filteredSummaries = computed(() =>
    props.summaries.filter((s) => s.doctor.name.includes(search.value)),
);

const totalPages = computed(() =>
    Math.max(1, Math.ceil(filteredSummaries.value.length / perPage)),
);

const paginatedSummaries = computed(() => {
    const start = (currentPage.value - 1) * perPage;

    return filteredSummaries.value.slice(start, start + perPage);
});

watch(search, () => {
    currentPage.value = 1;
});

// ── Doctor detail panel ──
function loadDoctor(doctorId: string) {
    router.get(
        '/dr-claims/calculate',
        {
            doctor_id: doctorId,
            from: fromFilter.value || undefined,
            to: toFilter.value || undefined,
        },
        { preserveState: true },
    );
}

function closePanel() {
    router.get(
        '/dr-claims',
        {
            from: fromFilter.value || undefined,
            to: toFilter.value || undefined,
        },
        { preserveState: true },
    );
}

// ── Row invoice modal ──
const selectedRow = ref<ClaimRow | null>(null);

// ── Case rows search (within the selected doctor's detail panel) ──
const rowSearch = ref('');
watch(
    () => props.claims?.doctor.id,
    () => {
        rowSearch.value = '';
    },
);

const filteredRows = computed(() => {
    const rows = props.claims?.rows ?? [];
    const q = rowSearch.value.trim();

    if (!q) {
        return rows;
    }

    return rows.filter(
        (r) => r.patient_name.includes(q) || r.file_no.includes(q),
    );
});

// ── Pay modal ──
const showPay = ref(false);
const payForm = useForm({
    doctor_id: '',
    amount: 0 as number,
    period_from: '',
    period_to: '',
    paid_at: new Date().toISOString().slice(0, 10),
    method: 'cash' as 'cash' | 'transfer',
    notes: '',
    request_id: '',
});

// The most that may be paid for the opened period (the server enforces it too).
const payNetDue = ref<number | null>(null);
const payUnpostedDebt = ref(0);

const payAmountError = computed(() => {
    const amount = Number(payForm.amount);

    if (payNetDue.value === null || Number.isNaN(amount)) {
        return null;
    }

    if (amount > payNetDue.value + 0.001) {
        return `المبلغ أكبر من المتاح صرفه للطبيب (${fmt(payNetDue.value)}). لا يمكن صرف أكثر من المستحق.`;
    }

    if (amount <= 0 && payUnpostedDebt.value <= 0) {
        return 'المبلغ يجب أن يكون أكبر من صفر.';
    }

    return null;
});

async function openPay(summary?: DoctorSummary) {
    if (!canPay.value) {
        return;
    }

    // One id per opened form: a double submit records the payout once.
    payForm.request_id = crypto.randomUUID();
    payForm.clearErrors();

    if (props.claims) {
        payForm.doctor_id = props.claims.doctor.id;
        payForm.amount = claimsPayable.value;
        payNetDue.value = claimsPayable.value;
        payUnpostedDebt.value = props.claims.unposted_debt ?? 0;
        payForm.period_from = props.claims.period_from;
        payForm.period_to = props.claims.period_to;
    } else if (summary) {
        payForm.doctor_id = summary.doctor.id;
        payForm.amount = dueNow(summary);
        payNetDue.value = dueNow(summary);
        payUnpostedDebt.value = 0;
        payForm.period_from = fromFilter.value;
        payForm.period_to = toFilter.value;
    }

    showPay.value = true;

    if (!props.claims && summary) {
        await capAtPayable(summary.doctor.id);
    }
}

/** The list shows the period alone; debt from another period can lower what may be paid. */
async function capAtPayable(doctorId: string) {
    const params = new URLSearchParams({ doctor_id: doctorId });

    if (fromFilter.value) {
        params.set('from', fromFilter.value);
    }

    if (toFilter.value) {
        params.set('to', toFilter.value);
    }

    const response = await fetch(`/dr-claims/net-due?${params}`, {
        headers: { Accept: 'application/json' },
    });

    if (!response.ok || payForm.doctor_id !== doctorId) {
        return;
    }

    const payable = Number((await response.json()).payable);
    payNetDue.value = payable;
    payForm.amount = Math.min(payForm.amount, payable);
}

/**
 * The debt ate the whole period's dues: record a zero-amount payout so the
 * debt is booked to the journal (no cash leaves the treasury).
 */
function settleDebt() {
    if (!canPay.value || !props.claims) {
        return;
    }

    payForm.request_id = crypto.randomUUID();
    payForm.clearErrors();
    payForm.doctor_id = props.claims.doctor.id;
    payForm.amount = 0;
    payNetDue.value = claimsPayable.value;
    payUnpostedDebt.value = props.claims.unposted_debt ?? 0;
    payForm.period_from = props.claims.period_from;
    payForm.period_to = props.claims.period_to;
    payForm.method = 'cash';
    payForm.notes = 'تسوية مديونية — المديونية استغرقت مستحقات الفترة';
    payForm.paid_at = new Date().toISOString().slice(0, 10);

    showPay.value = true;
}

function submitPay() {
    if (!canPay.value || payAmountError.value) {
        return;
    }

    payForm.post('/dr-claims/pay', {
        preserveState: true,
        onSuccess: () => {
            showPay.value = false;

            if (props.claims) {
                loadDoctor(props.claims.doctor.id);
            }
        },
    });
}

// ── Totals ──
const grandTotal = computed(() =>
    props.summaries.reduce((s, d) => s + d.total_claims, 0),
);
const grandPaid = computed(() =>
    props.summaries.reduce((s, d) => s + d.paid_amount, 0),
);
// Kept apart: what one doctor owes does not lower what is due to another.
const grandDue = computed(() =>
    props.summaries.reduce((s, d) => s + Math.max(d.net_due, 0), 0),
);
const grandOwed = computed(() =>
    props.summaries.reduce((s, d) => s + Math.max(-d.net_due, 0), 0),
);

/** Net due without the dues that are only expected. */
function dueNow(figures: { net_due: number; expected_dues: number }): number {
    return Number((figures.net_due - figures.expected_dues).toFixed(2));
}

const claimsPayable = computed(
    () => props.claims?.payable ?? Math.max(props.claims?.net_due ?? 0, 0),
);

/** Paid or owed more than the dues: the rest is the doctor's debt to the hospital. */
function fmtNet(n: number) {
    return n < 0 ? `مدين للمستشفى ${fmt(-n)}` : fmt(n);
}

function netClass(n: number) {
    if (n < 0) {
        return 'text-hospital-warning';
    }

    return n > 0 ? 'text-hospital-danger' : 'text-hospital-success';
}

const surgicalRows = computed(() =>
    (props.claims?.rows ?? []).filter((r) => (r.supplies?.length ?? 0) > 0),
);

const deptLabels: Record<string, string> = {
    clinic: 'عيادة',
    labs: 'فحوصات',
    surgery: 'عمليات',
    lasik: 'ليزك',
    laser: 'ليزر',
};

const feeTypeLabel: Record<string, string> = {
    percentage: 'نسبة %',
    fixed: 'مبلغ ثابت',
    insurance: 'تأمين',
};

const roleLabel: Record<string, string> = {
    delegate: 'تفويض',
    anesthesia: 'تخدير',
};

/** Delegated/anesthesia rows carry no patient-payment figure — paid/ins_amount are null, not zero. */
function fmtOrDash(n: number | null | undefined) {
    return n === null || n === undefined ? '—' : fmt(n);
}

function fmt(n: number) {
    return (
        Number(n ?? 0).toLocaleString('en-US', { minimumFractionDigits: 2 }) +
        ' ج.م'
    );
}

function printInvoice() {
    window.print();
}
</script>

<template>
    <Head title="مستحقات الأطباء" />

    <!-- Page header + date filter -->
    <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
        <div>
            <h2 class="text-lg font-bold text-hospital-text">
                مستحقات الأطباء
            </h2>
            <p class="text-xs text-hospital-text-3">
                احتساب وصرف حصص الأطباء عن العمليات والكشوفات
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <div class="flex items-center gap-1">
                <label class="text-xs text-hospital-text-2">من</label>
                <input
                    v-model="fromFilter"
                    type="date"
                    class="rounded-lg border border-hospital-border bg-white px-3 py-1.5 text-sm focus:border-hospital-primary focus:outline-none"
                />
            </div>
            <div class="flex items-center gap-1">
                <label class="text-xs text-hospital-text-2">إلى</label>
                <input
                    v-model="toFilter"
                    type="date"
                    class="rounded-lg border border-hospital-border bg-white px-3 py-1.5 text-sm focus:border-hospital-primary focus:outline-none"
                />
            </div>
            <button
                class="flex items-center gap-1.5 rounded-lg bg-hospital-primary px-4 py-1.5 text-sm font-medium text-white hover:bg-hospital-primary/90"
                @click="applyFilter"
            >
                <Calculator class="h-4 w-4" /> عرض
            </button>
        </div>
    </div>

    <!-- Grand totals strip -->
    <div class="mb-5 grid grid-cols-2 gap-4 lg:grid-cols-4">
        <div
            class="rounded-xl border border-hospital-border bg-white p-4 shadow-sm"
        >
            <p class="text-xs text-hospital-text-2">إجمالي المستحقات</p>
            <p class="mt-1 font-mono text-xl font-bold text-hospital-primary">
                {{ fmt(grandTotal) }}
            </p>
        </div>
        <div
            class="rounded-xl border border-hospital-border bg-white p-4 shadow-sm"
        >
            <p class="text-xs text-hospital-text-2">إجمالي المدفوع</p>
            <p class="mt-1 font-mono text-xl font-bold text-hospital-success">
                {{ fmt(grandPaid) }}
            </p>
        </div>
        <div
            class="rounded-xl border border-hospital-border bg-white p-4 shadow-sm"
        >
            <p class="text-xs text-hospital-text-2">المتبقي للأطباء</p>
            <p
                class="mt-1 font-mono text-xl font-bold"
                :class="
                    grandDue > 0
                        ? 'text-hospital-danger'
                        : 'text-hospital-success'
                "
            >
                {{ fmt(grandDue) }}
            </p>
        </div>
        <div
            class="rounded-xl border border-hospital-border bg-white p-4 shadow-sm"
        >
            <p class="text-xs text-hospital-text-2">مستحق على الأطباء</p>
            <p class="mt-1 font-mono text-xl font-bold text-hospital-warning">
                {{ fmt(grandOwed) }}
            </p>
        </div>
    </div>

    <!-- Doctors table card -->
    <div
        class="overflow-hidden rounded-[var(--rl)] border border-hospital-border bg-white [box-shadow:var(--sh)]"
    >
        <!-- Table toolbar -->
        <div
            class="flex items-center justify-between border-b border-hospital-border bg-hospital-surface-2 px-4 py-3"
        >
            <p class="text-[13px] font-bold text-hospital-text">
                قائمة الأطباء
                <span class="ml-1 text-[11px] font-normal text-hospital-text-3"
                    >({{ filteredSummaries.length }} طبيب)</span
                >
            </p>
            <div class="relative">
                <Search
                    class="absolute top-1/2 right-3 h-3.5 w-3.5 -translate-y-1/2 text-hospital-text-3"
                />
                <input
                    v-model="search"
                    type="text"
                    placeholder="ابحث باسم الطبيب..."
                    class="h-8 w-[200px] rounded-[7px] border border-hospital-border bg-white pr-9 pl-3 text-[12px] focus:border-hospital-primary focus:outline-none"
                />
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-right">
                <thead>
                    <tr
                        class="border-b border-hospital-border bg-hospital-bg/50"
                    >
                        <th
                            class="w-8 px-4 py-3 text-[10px] font-bold text-hospital-text-3"
                        >
                            #
                        </th>
                        <th
                            class="px-4 py-3 text-[10px] font-bold text-hospital-text-3"
                        >
                            الطبيب
                        </th>
                        <th
                            class="px-4 py-3 text-[10px] font-bold text-hospital-text-3"
                        >
                            نوع الحساب
                        </th>
                        <th
                            class="px-4 py-3 text-left text-[10px] font-bold text-hospital-text-3"
                        >
                            إجمالي المستحق
                        </th>
                        <th
                            class="px-4 py-3 text-left text-[10px] font-bold text-hospital-text-3"
                        >
                            المدفوع
                        </th>
                        <th
                            class="px-4 py-3 text-left text-[10px] font-bold text-hospital-text-3"
                        >
                            المتبقي
                        </th>
                        <th
                            class="w-28 px-4 py-3 text-center text-[10px] font-bold text-hospital-text-3"
                        >
                            إجراءات
                        </th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-hospital-border/60">
                    <tr
                        v-for="(s, index) in paginatedSummaries"
                        :key="s.doctor.id"
                        class="cursor-pointer transition-colors hover:bg-hospital-primary-pale/30"
                        :class="{
                            'bg-hospital-primary-pale/40':
                                claims?.doctor.id === s.doctor.id,
                        }"
                        @click="loadDoctor(s.doctor.id)"
                    >
                        <td class="px-4 py-3 text-[11px] text-hospital-text-3">
                            {{ (currentPage - 1) * perPage + index + 1 }}
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex items-center gap-2.5">
                                <div
                                    class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-hospital-primary-pale text-hospital-primary"
                                >
                                    <UserCircle class="h-4 w-4" />
                                </div>
                                <span
                                    class="text-[12px] font-bold text-hospital-text"
                                    >{{ s.doctor.name }}</span
                                >
                                <span
                                    v-if="(s.doctor.debt_balance ?? 0) > 0"
                                    class="rounded-md bg-hospital-danger px-1.5 py-0.5 text-[10px] font-bold text-white"
                                    :title="
                                        'دين على الطبيب: ' +
                                        fmt(s.doctor.debt_balance ?? 0)
                                    "
                                >
                                    دين {{ fmt(s.doctor.debt_balance ?? 0) }}
                                </span>
                            </div>
                        </td>
                        <td class="px-4 py-3">
                            <span
                                class="rounded-md bg-hospital-text-2 px-2 py-1 text-[10px] font-bold text-white"
                            >
                                {{
                                    feeTypeLabel[s.doctor.fee_type] ??
                                    s.doctor.fee_type
                                }}
                            </span>
                        </td>
                        <td
                            class="px-4 py-3 text-left font-mono text-[12px] font-bold text-hospital-primary"
                        >
                            {{ fmt(s.total_claims) }}
                        </td>
                        <td
                            class="px-4 py-3 text-left font-mono text-[12px] font-bold text-hospital-success"
                        >
                            {{ fmt(s.paid_amount) }}
                        </td>
                        <td
                            class="px-4 py-3 text-left font-mono text-[12px] font-bold"
                            :class="netClass(s.net_due)"
                        >
                            {{ fmtNet(s.net_due) }}
                            <span
                                v-if="s.expected_dues > 0"
                                class="block text-[10px] font-normal text-hospital-text-3"
                                >منها متوقع: {{ fmt(s.expected_dues) }}</span
                            >
                        </td>
                        <td class="px-4 py-3" @click.stop>
                            <div
                                class="flex items-center justify-center gap-1.5"
                            >
                                <button
                                    class="rounded-[6px] border border-hospital-border px-2.5 py-1 text-[10px] font-bold text-hospital-text-2 transition-all hover:bg-hospital-bg"
                                    @click="loadDoctor(s.doctor.id)"
                                >
                                    تفاصيل
                                </button>
                                <button
                                    v-if="dueNow(s) > 0"
                                    class="rounded-[6px] bg-hospital-success px-2.5 py-1 text-[10px] font-bold text-white transition-all hover:bg-hospital-success/90 disabled:cursor-not-allowed disabled:opacity-50"
                                    @click="openPay(s)"
                                    :disabled="!canPay"
                                    :title="
                                        canPay ? undefined : NO_PERMISSION_TITLE
                                    "
                                >
                                    صرف
                                </button>
                            </div>
                        </td>
                    </tr>
                    <tr v-if="paginatedSummaries.length === 0">
                        <td
                            colspan="7"
                            class="py-12 text-center text-[12px] text-hospital-text-3"
                        >
                            {{
                                summaries.length === 0
                                    ? 'لا يوجد أطباء نشطون'
                                    : 'لا توجد نتائج مطابقة للبحث'
                            }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- Pagination -->
        <div
            v-if="totalPages > 1"
            class="flex items-center justify-between border-t border-hospital-border px-5 py-3"
        >
            <p class="text-[11px] text-hospital-text-3">
                صفحة {{ currentPage }} من {{ totalPages }}
            </p>
            <div class="flex items-center gap-1">
                <button
                    :disabled="currentPage === 1"
                    class="flex h-7 w-7 items-center justify-center rounded-[6px] border border-hospital-border text-hospital-text-2 hover:bg-hospital-bg disabled:opacity-40"
                    @click="currentPage--"
                >
                    <ChevronRight class="h-3.5 w-3.5" />
                </button>
                <template v-for="p in totalPages" :key="p">
                    <button
                        v-if="
                            Math.abs(p - currentPage) <= 2 ||
                            p === 1 ||
                            p === totalPages
                        "
                        class="flex h-7 w-7 items-center justify-center rounded-[6px] text-[11px] font-bold transition-all"
                        :class="
                            p === currentPage
                                ? 'bg-hospital-primary text-white'
                                : 'border border-hospital-border text-hospital-text-2 hover:bg-hospital-bg'
                        "
                        @click="currentPage = p"
                    >
                        {{ p }}
                    </button>
                    <span
                        v-else-if="Math.abs(p - currentPage) === 3"
                        class="px-1 text-[11px] text-hospital-text-3"
                        >…</span
                    >
                </template>
                <button
                    :disabled="currentPage === totalPages"
                    class="flex h-7 w-7 items-center justify-center rounded-[6px] border border-hospital-border text-hospital-text-2 hover:bg-hospital-bg disabled:opacity-40"
                    @click="currentPage++"
                >
                    <ChevronLeft class="h-3.5 w-3.5" />
                </button>
            </div>
        </div>
    </div>

    <!-- ════════════════ Right slide-over: doctor detail ════════════════ -->
    <Teleport v-if="mounted" to="body">
        <Transition name="claims-fade">
            <div
                v-if="claims"
                class="fixed inset-0 z-30 bg-black/30"
                @click="closePanel"
            />
        </Transition>

        <Transition name="claims-slide">
            <div
                v-if="claims"
                class="fixed inset-y-0 left-0 z-40 flex w-full max-w-2xl flex-col bg-white shadow-2xl"
                dir="rtl"
            >
                <!-- Panel header -->
                <div
                    class="flex shrink-0 items-center justify-between bg-linear-to-l from-blue-700 to-blue-900 px-5 py-4 text-white"
                >
                    <div>
                        <p class="text-base font-bold">
                            {{ claims.doctor.name }}
                        </p>
                        <p class="text-xs opacity-75">
                            {{ claims.period_from }} — {{ claims.period_to }}
                        </p>
                    </div>
                    <button
                        class="rounded-full p-1 hover:bg-white/20"
                        @click="closePanel"
                    >
                        <X class="h-5 w-5" />
                    </button>
                </div>

                <!-- Summary cards -->
                <div
                    class="grid shrink-0 grid-cols-3 gap-3 border-b border-hospital-border bg-hospital-bg p-4"
                >
                    <div class="rounded-lg bg-white p-3 text-center shadow-sm">
                        <p class="text-[10px] text-hospital-text-2">
                            إجمالي المستحقات
                        </p>
                        <p
                            class="font-mono text-sm font-bold text-hospital-primary"
                        >
                            {{ fmt(claims.total_claims) }}
                        </p>
                    </div>
                    <div class="rounded-lg bg-white p-3 text-center shadow-sm">
                        <p class="text-[10px] text-hospital-text-2">
                            المدفوع للطبيب
                        </p>
                        <p
                            class="font-mono text-sm font-bold text-hospital-success"
                        >
                            {{ fmt(claims.paid_amount) }}
                        </p>
                    </div>
                    <div class="rounded-lg bg-white p-3 text-center shadow-sm">
                        <p class="text-[10px] text-hospital-text-2">المتبقي</p>
                        <p
                            class="font-mono text-sm font-bold"
                            :class="netClass(claims.net_due)"
                        >
                            {{ fmtNet(claims.net_due) }}
                        </p>
                    </div>
                </div>

                <!-- Uncollected / uncompleted cases can't be paid out yet -->
                <div
                    v-if="claims.expected_dues > 0"
                    class="shrink-0 border-b border-hospital-border bg-white px-4 py-3 text-xs text-hospital-text-2"
                >
                    منها متوقع (حالات لم تُحصَّل أو لم تكتمل):
                    {{ fmt(claims.expected_dues) }} — المتاح للصرف الآن:
                    {{ fmt(claimsPayable) }}
                </div>

                <!-- Another period lowers what may be paid now -->
                <div
                    v-if="dueNow(claims) > 0 && claimsPayable < dueNow(claims)"
                    class="shrink-0 border-b border-hospital-border bg-hospital-danger-pale/50 px-4 py-3 text-xs"
                >
                    الصافي على كل الفترات:
                    {{ fmtNet(claims.overall_net_due ?? 0) }} — المتاح للصرف
                    الآن: {{ fmt(claimsPayable) }}
                </div>

                <!-- Debt deducted from the period total (not from any single case) -->
                <div
                    v-if="claims.debt_deducted > 0"
                    class="shrink-0 space-y-1 border-b border-hospital-border bg-white px-4 py-3 text-xs"
                >
                    <div class="flex items-center justify-between">
                        <span class="text-hospital-text-2"
                            >إجمالي المستحقات قبل خصم المديونية</span
                        >
                        <span class="font-mono">{{
                            fmt(claims.gross_claims)
                        }}</span>
                    </div>
                    <div
                        class="flex items-center justify-between text-hospital-danger"
                    >
                        <span>خصم مديونية الطبيب (على إجمالي الحالات)</span>
                        <span class="font-mono"
                            >− {{ fmt(claims.debt_deducted) }}</span
                        >
                    </div>
                </div>

                <!-- The period's debt: what its cases cost beyond what the patient paid (computed, never stored) -->
                <div
                    v-if="(claims.doctor.debt_balance ?? 0) > 0"
                    class="shrink-0 border-b border-hospital-border bg-hospital-danger-pale/50 px-4 py-3"
                >
                    <p class="text-xs font-bold text-hospital-danger">
                        دين على الطبيب في الفترة (الجزء غير المحصّل من تكلفة
                        الحالات): {{ fmt(claims.doctor.debt_balance ?? 0) }}
                    </p>
                    <p class="mt-0.5 text-[11px] text-hospital-text-2">
                        يُخصم من مستحقات الطبيب، وما زاد عنها يبقى دينًا عليه
                        للمستشفى.
                    </p>
                </div>

                <!-- Payments made to doctor -->
                <div
                    v-if="claims.payments.length"
                    class="shrink-0 border-b border-hospital-border bg-white px-4 py-3"
                >
                    <p class="mb-2 text-xs font-bold text-hospital-text-2">
                        الدفعات المسددة للطبيب
                    </p>
                    <div class="space-y-1.5">
                        <div
                            v-for="p in claims.payments"
                            :key="p.id"
                            class="flex items-center justify-between rounded-lg bg-hospital-bg px-3 py-2 text-xs"
                        >
                            <div class="flex items-center gap-3">
                                <span class="text-hospital-text-2">{{
                                    p.paid_at
                                }}</span>
                                <span
                                    class="rounded px-1.5 py-0.5 text-[10px] font-medium text-white"
                                    :class="
                                        p.method === 'cash'
                                            ? 'bg-hospital-success'
                                            : 'bg-hospital-primary'
                                    "
                                >
                                    {{ p.method === 'cash' ? 'نقدي' : 'تحويل' }}
                                </span>
                                <span
                                    v-if="p.treasury_entry_id"
                                    class="rounded bg-hospital-warning px-1.5 py-0.5 text-[10px] font-medium text-white"
                                >
                                    من الخزينة
                                </span>
                                <span
                                    v-if="p.notes"
                                    class="text-hospital-text-3"
                                    >{{ p.notes }}</span
                                >
                            </div>
                            <span
                                class="font-mono font-semibold text-hospital-success"
                                >{{ fmt(p.amount) }}</span
                            >
                        </div>
                    </div>
                </div>

                <!-- Case rows search -->
                <div
                    class="shrink-0 border-b border-hospital-border bg-white px-4 py-2.5"
                >
                    <div class="relative">
                        <Search
                            class="absolute top-1/2 right-3 h-3.5 w-3.5 -translate-y-1/2 text-hospital-text-3"
                        />
                        <input
                            v-model="rowSearch"
                            type="text"
                            placeholder="ابحث بالاسم أو رقم الملف داخل حالات هذا الطبيب..."
                            class="h-8 w-full rounded-[7px] border border-hospital-border bg-white pr-9 pl-3 text-[12px] focus:border-hospital-primary focus:outline-none"
                        />
                    </div>
                </div>

                <!-- Rows table (scrollable) -->
                <div class="flex-1 overflow-y-auto">
                    <table class="w-full text-sm">
                        <thead
                            class="sticky top-0 border-b border-hospital-border bg-hospital-bg"
                        >
                            <tr>
                                <th
                                    class="px-4 py-2.5 text-right text-xs font-semibold"
                                >
                                    التاريخ
                                </th>
                                <th
                                    class="px-4 py-2.5 text-right text-xs font-semibold"
                                >
                                    المريض
                                </th>
                                <th
                                    class="px-4 py-2.5 text-right text-xs font-semibold"
                                >
                                    القسم
                                </th>
                                <th
                                    class="px-4 py-2.5 text-left text-xs font-semibold"
                                >
                                    مدفوع
                                </th>
                                <th
                                    class="px-4 py-2.5 text-left text-xs font-semibold"
                                >
                                    مستلزمات
                                </th>
                                <th
                                    class="px-4 py-2.5 text-left text-xs font-semibold"
                                >
                                    مستحق
                                </th>
                                <th
                                    class="px-4 py-2.5 text-left text-xs font-semibold text-hospital-danger"
                                >
                                    دين
                                </th>
                                <th class="w-6 px-4 py-2.5" />
                            </tr>
                        </thead>
                        <tbody>
                            <template
                                v-for="row in filteredRows"
                                :key="row.booking_id"
                            >
                                <tr
                                    class="cursor-pointer border-b border-hospital-border/40 hover:bg-blue-50/50"
                                    @click="selectedRow = row"
                                >
                                    <td class="px-4 py-2.5 text-xs">
                                        {{ row.date }}
                                    </td>
                                    <td class="px-4 py-2.5">
                                        <div class="flex items-center gap-1.5">
                                            <span
                                                class="block text-xs font-medium"
                                                >{{ row.patient_name }}</span
                                            >
                                            <span
                                                v-if="row.is_insurance"
                                                class="rounded bg-hospital-success px-1.5 py-0.5 text-[9px] font-bold text-white"
                                                >تأمين</span
                                            >
                                            <span
                                                v-if="row.role"
                                                class="rounded px-1.5 py-0.5 text-[9px] font-bold text-white"
                                                :class="
                                                    row.role === 'anesthesia'
                                                        ? 'bg-hospital-warning'
                                                        : 'bg-hospital-primary'
                                                "
                                                :title="
                                                    row.delegation_status ===
                                                    'settled'
                                                        ? 'تم الدفع'
                                                        : 'مستحق'
                                                "
                                            >
                                                {{ roleLabel[row.role] }}
                                            </span>
                                        </div>
                                        <span
                                            class="block font-mono text-[10px] text-hospital-text-3"
                                            >{{ row.file_no }}</span
                                        >
                                    </td>
                                    <td class="px-4 py-2.5 text-xs">
                                        {{ deptLabels[row.dept] ?? row.dept }}
                                    </td>
                                    <td
                                        class="px-4 py-2.5 text-left font-mono text-xs"
                                    >
                                        {{ fmtOrDash(row.paid) }}
                                    </td>
                                    <td
                                        class="px-4 py-2.5 text-left font-mono text-xs"
                                        :class="
                                            (row.supply_total ?? 0) > 0
                                                ? 'font-semibold text-hospital-warning'
                                                : 'text-hospital-text-3'
                                        "
                                    >
                                        {{
                                            (row.supply_total ?? 0) > 0
                                                ? fmt(row.supply_total!)
                                                : '—'
                                        }}
                                    </td>
                                    <td
                                        class="px-4 py-2.5 text-left font-mono text-xs font-semibold text-hospital-primary"
                                    >
                                        {{ fmt(row.dr_share) }}
                                        <span
                                            v-if="row.is_expected"
                                            class="block text-[10px] font-normal text-hospital-text-3"
                                            title="لم يُحصَّل أو لم يكتمل بعد — غير متاح للصرف"
                                            >متوقع</span
                                        >
                                    </td>
                                    <td
                                        class="px-4 py-2.5 text-left font-mono text-xs"
                                    >
                                        <span
                                            v-if="(row.debt_incurred ?? 0) > 0"
                                            class="font-semibold text-hospital-danger"
                                            title="حجز بدفعة صفر — تحول كاملاً لدين على الطبيب"
                                        >
                                            {{ fmt(row.debt_incurred!) }}
                                        </span>
                                        <span
                                            v-else
                                            class="text-hospital-text-3"
                                            >—</span
                                        >
                                    </td>
                                    <td class="px-4 py-2.5">
                                        <FileText
                                            class="h-3.5 w-3.5 text-hospital-text-3"
                                        />
                                    </td>
                                </tr>
                                <!-- Supply items sub-row -->
                                <tr
                                    v-if="
                                        row.supplies && row.supplies.length > 0
                                    "
                                    class="border-b border-hospital-border/40 bg-amber-50/40"
                                >
                                    <td colspan="8" class="px-6 pt-1 pb-2.5">
                                        <div class="flex items-start gap-2">
                                            <PackageOpen
                                                class="mt-0.5 h-3.5 w-3.5 shrink-0 text-hospital-warning"
                                            />
                                            <div>
                                                <p
                                                    class="mb-1 text-[9px] font-bold text-hospital-warning uppercase"
                                                >
                                                    مستلزمات جراحية
                                                </p>
                                                <div
                                                    class="flex flex-wrap gap-2"
                                                >
                                                    <span
                                                        v-for="(
                                                            item, i
                                                        ) in row.supplies"
                                                        :key="i"
                                                        class="rounded bg-white px-2 py-0.5 text-[10px] text-hospital-text-2 shadow-sm"
                                                    >
                                                        {{ item.name }} ×
                                                        {{ item.qty }} =
                                                        <strong>{{
                                                            fmt(
                                                                item.total ??
                                                                    item.qty *
                                                                        item.unit_cost,
                                                            )
                                                        }}</strong>
                                                    </span>
                                                </div>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                                <!-- Delegation / anesthesia items sub-row -->
                                <tr
                                    v-if="
                                        (row.delegated_total ?? 0) > 0 &&
                                        (row.delegation_lines ?? []).length > 0
                                    "
                                    class="border-b border-hospital-border/40 bg-rose-50/40"
                                >
                                    <td colspan="8" class="px-6 pt-1 pb-2.5">
                                        <div class="flex items-start gap-2">
                                            <Stethoscope
                                                class="mt-0.5 h-3.5 w-3.5 shrink-0 text-hospital-warning"
                                            />
                                            <div>
                                                <p
                                                    class="mb-1 text-[9px] font-bold text-hospital-warning uppercase"
                                                >
                                                    تفويض وتخدير
                                                </p>
                                                <div
                                                    class="flex flex-wrap gap-2"
                                                >
                                                    <span
                                                        v-for="(
                                                            line, i
                                                        ) in row.delegation_lines"
                                                        :key="`dl-${i}`"
                                                        class="rounded bg-white px-2 py-0.5 text-[10px] text-hospital-text-2 shadow-sm"
                                                    >
                                                        {{ line.role_label
                                                        }}<template
                                                            v-if="
                                                                line.doctor_name
                                                            "
                                                        >
                                                            —
                                                            {{
                                                                line.doctor_name
                                                            }}</template
                                                        >
                                                        =
                                                        <strong>{{
                                                            fmt(line.amount)
                                                        }}</strong>
                                                    </span>
                                                    <span
                                                        class="rounded bg-white px-2 py-0.5 text-[10px] font-bold text-hospital-warning shadow-sm"
                                                    >
                                                        إجمالي الخصم:
                                                        {{
                                                            fmt(
                                                                row.delegated_total ??
                                                                    0,
                                                            )
                                                        }}
                                                    </span>
                                                </div>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            </template>
                            <tr v-if="filteredRows.length === 0">
                                <td
                                    colspan="8"
                                    class="p-10 text-center text-sm text-hospital-text-2"
                                >
                                    {{
                                        claims.rows.length === 0
                                            ? 'لا توجد حالات مسددة في هذه الفترة'
                                            : 'لا توجد نتائج مطابقة للبحث'
                                    }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- Footer action -->
                <div
                    class="flex shrink-0 items-center justify-between border-t border-hospital-border p-4"
                >
                    <button
                        class="flex items-center gap-1.5 rounded-lg border border-hospital-border px-3 py-2 text-sm text-hospital-text-2 hover:bg-hospital-bg"
                        @click="printInvoice"
                    >
                        <Printer class="h-4 w-4" />
                        طباعة
                    </button>
                    <div class="flex gap-2">
                        <button
                            class="rounded-lg border border-hospital-border px-4 py-2 text-sm hover:bg-hospital-bg"
                            @click="closePanel"
                        >
                            إغلاق
                        </button>
                        <button
                            v-if="claimsPayable > 0"
                            class="flex items-center gap-1.5 rounded-lg bg-hospital-success px-4 py-2 text-sm font-medium text-white hover:bg-hospital-success/90 disabled:cursor-not-allowed disabled:opacity-50"
                            @click="openPay()"
                            :disabled="!canPay"
                            :title="canPay ? undefined : NO_PERMISSION_TITLE"
                        >
                            <CreditCard class="h-4 w-4" />
                            تسجيل دفعة ({{ fmt(claimsPayable) }})
                        </button>
                        <button
                            v-if="
                                claims.net_due <= 0 &&
                                (claims.unposted_debt ?? 0) > 0
                            "
                            class="flex items-center gap-1.5 rounded-lg bg-hospital-warning px-4 py-2 text-sm font-medium text-white hover:bg-hospital-warning/90 disabled:cursor-not-allowed disabled:opacity-50"
                            :disabled="!canPay || payForm.processing"
                            :title="
                                canPay
                                    ? 'ترحيل مديونية الطبيب إلى القيود بدون صرف نقدية'
                                    : NO_PERMISSION_TITLE
                            "
                            @click="settleDebt()"
                        >
                            <CreditCard class="h-4 w-4" />
                            تسوية المديونية ({{
                                fmt(claims.unposted_debt ?? 0)
                            }})
                        </button>
                    </div>
                </div>
            </div>
        </Transition>
    </Teleport>

    <!-- ════════════════ Row invoice modal ════════════════ -->
    <Teleport v-if="mounted" to="body">
        <Transition name="claims-fade">
            <div
                v-if="selectedRow && claims"
                class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
                @click.self="selectedRow = null"
            >
                <div
                    class="w-full max-w-md rounded-2xl bg-white shadow-2xl"
                    dir="rtl"
                >
                    <div
                        class="flex items-center justify-between rounded-t-2xl bg-linear-to-l from-blue-700 to-blue-900 px-5 py-4 text-white"
                    >
                        <div>
                            <p class="text-xs opacity-75">
                                {{ claims.doctor.name }}
                            </p>
                            <p class="text-base font-bold">
                                إيصال حالة — {{ selectedRow.file_no }}
                            </p>
                            <p class="text-xs opacity-75">
                                {{ selectedRow.date }}
                            </p>
                        </div>
                        <button
                            class="rounded-full p-1 hover:bg-white/20"
                            @click="selectedRow = null"
                        >
                            <X class="h-5 w-5" />
                        </button>
                    </div>

                    <div class="space-y-3 p-5">
                        <div
                            v-if="selectedRow.role"
                            class="rounded-lg border border-hospital-warning/40 bg-hospital-warning-pale/40 p-2 text-xs text-hospital-warning"
                        >
                            {{
                                selectedRow.role === 'anesthesia'
                                    ? 'مستحق تخدير — الحجز باسم طبيب آخر، وهذا المبلغ سعر هذا الطبيب كطبيب تخدير على هذه الحالة.'
                                    : 'مستحق تفويض — الحجز باسم طبيب آخر، وهذا المبلغ سعر هذا الطبيب كطبيب مفوَّض على هذه الحالة.'
                            }}
                        </div>
                        <div class="grid grid-cols-2 gap-3 text-sm">
                            <div class="rounded-lg bg-hospital-bg p-3">
                                <p class="text-xs text-hospital-text-2">
                                    المريض
                                </p>
                                <p class="font-semibold">
                                    {{ selectedRow.patient_name }}
                                </p>
                            </div>
                            <div class="rounded-lg bg-hospital-bg p-3">
                                <p class="text-xs text-hospital-text-2">
                                    القسم
                                </p>
                                <p class="font-semibold">
                                    {{
                                        deptLabels[selectedRow.dept] ??
                                        selectedRow.dept
                                    }}
                                </p>
                            </div>
                            <div
                                class="col-span-2 rounded-lg bg-hospital-bg p-3"
                            >
                                <p class="text-xs text-hospital-text-2">
                                    الخدمة
                                </p>
                                <p class="font-semibold">
                                    {{ selectedRow.service }}
                                </p>
                            </div>
                        </div>

                        <!-- Surgery supplies in row modal -->
                        <div
                            v-if="
                                selectedRow.supplies &&
                                selectedRow.supplies.length > 0
                            "
                            class="rounded-lg border border-amber-200 bg-amber-50 p-3"
                        >
                            <p
                                class="mb-2 flex items-center gap-1.5 text-xs font-bold text-amber-700"
                            >
                                <PackageOpen class="h-3.5 w-3.5" /> مستلزمات
                                جراحية
                            </p>
                            <div class="space-y-1">
                                <div
                                    v-for="(item, i) in selectedRow.supplies"
                                    :key="i"
                                    class="flex justify-between text-xs"
                                >
                                    <span class="text-amber-800"
                                        >{{ item.name }} (×
                                        {{ item.qty }})</span
                                    >
                                    <span
                                        class="font-mono font-semibold text-amber-900"
                                        >{{
                                            fmt(
                                                item.total ??
                                                    item.qty * item.unit_cost,
                                            )
                                        }}</span
                                    >
                                </div>
                                <div
                                    class="mt-1 flex justify-between border-t border-amber-200 pt-1 text-xs font-bold text-amber-800"
                                >
                                    <span>إجمالي المستلزمات</span>
                                    <span class="font-mono">{{
                                        fmt(selectedRow.supply_total ?? 0)
                                    }}</span>
                                </div>
                            </div>
                        </div>

                        <div
                            class="rounded-lg border border-hospital-border p-4"
                        >
                            <div
                                class="flex items-center justify-between border-b border-dashed border-hospital-border pb-2 text-sm"
                            >
                                <span class="text-hospital-text-2"
                                    >المبلغ المدفوع من المريض</span
                                >
                                <span class="font-mono">{{
                                    fmtOrDash(selectedRow.paid)
                                }}</span>
                            </div>
                            <div
                                v-if="(selectedRow.supply_total ?? 0) > 0"
                                class="flex items-center justify-between border-b border-dashed border-hospital-border py-2 text-sm"
                            >
                                <span class="text-hospital-warning"
                                    >خصم المستلزمات</span
                                >
                                <span class="font-mono text-hospital-warning"
                                    >−
                                    {{ fmt(selectedRow.supply_total!) }}</span
                                >
                            </div>
                            <template
                                v-if="(selectedRow.delegated_total ?? 0) > 0"
                            >
                                <div
                                    class="mb-1 flex items-center justify-between border-b border-dashed border-hospital-border pb-1 text-sm"
                                >
                                    <span class="text-hospital-text-2"
                                        >خصم التفويض والتخدير</span
                                    >
                                    <span
                                        class="font-mono text-hospital-warning"
                                        >−
                                        {{
                                            fmt(selectedRow.delegated_total!)
                                        }}</span
                                    >
                                </div>
                                <div
                                    v-for="(
                                        line, i
                                    ) in selectedRow.delegation_lines ?? []"
                                    :key="`d-${i}`"
                                    class="flex items-center justify-between py-0.5 text-xs"
                                >
                                    <span class="text-hospital-text-3">
                                        {{ line.role_label }}
                                        <template v-if="line.doctor_name">
                                            — {{ line.doctor_name }}
                                        </template>
                                    </span>
                                    <span
                                        class="font-mono text-hospital-warning"
                                        >− {{ fmt(line.amount) }}</span
                                    >
                                </div>
                            </template>
                            <div
                                v-if="(selectedRow.debt_incurred ?? 0) > 0"
                                class="rounded-lg border border-hospital-danger/40 bg-hospital-danger-pale/40 p-2 text-xs text-hospital-danger"
                            >
                                هذه الحالة سُجّلت بدفعة صفر — تم تحويل
                                {{ fmt(selectedRow.debt_incurred!) }} كدين على
                                الطبيب، ولم يُحصَّل أي مبلغ من المريض.
                            </div>
                            <div
                                class="flex items-center justify-between pt-2 text-base font-bold text-hospital-primary"
                            >
                                <span>مستحق الطبيب (هذه الحالة)</span>
                                <span class="font-mono">{{
                                    fmt(selectedRow.dr_share)
                                }}</span>
                            </div>
                        </div>

                        <div class="rounded-xl bg-blue-50 p-3">
                            <p class="mb-2 text-xs font-bold text-blue-700">
                                ملخص الفترة
                            </p>
                            <div
                                v-if="claims.debt_deducted > 0"
                                class="mb-2 space-y-1 text-xs"
                            >
                                <div class="flex items-center justify-between">
                                    <span class="text-hospital-text-2"
                                        >إجمالي المستحق قبل خصم المديونية</span
                                    >
                                    <span class="font-mono">{{
                                        fmt(claims.gross_claims)
                                    }}</span>
                                </div>
                                <div
                                    class="flex items-center justify-between text-hospital-danger"
                                >
                                    <span>خصم مديونية الطبيب</span>
                                    <span class="font-mono"
                                        >− {{ fmt(claims.debt_deducted) }}</span
                                    >
                                </div>
                            </div>
                            <div class="grid grid-cols-3 gap-2 text-center">
                                <div>
                                    <p class="text-[10px] text-hospital-text-2">
                                        إجمالي مستحق
                                    </p>
                                    <p
                                        class="font-mono text-xs font-bold text-blue-700"
                                    >
                                        {{ fmt(claims.total_claims) }}
                                    </p>
                                </div>
                                <div>
                                    <p class="text-[10px] text-hospital-text-2">
                                        مدفوع للطبيب
                                    </p>
                                    <p
                                        class="font-mono text-xs font-bold text-hospital-success"
                                    >
                                        {{ fmt(claims.paid_amount) }}
                                    </p>
                                </div>
                                <div>
                                    <p class="text-[10px] text-hospital-text-2">
                                        المتبقي
                                    </p>
                                    <p
                                        class="font-mono text-xs font-bold"
                                        :class="netClass(claims.net_due)"
                                    >
                                        {{ fmtNet(claims.net_due) }}
                                    </p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div
                        class="flex justify-end gap-2 border-t border-hospital-border p-4"
                    >
                        <button
                            class="rounded-lg border border-hospital-border px-4 py-2 text-sm hover:bg-hospital-bg"
                            @click="selectedRow = null"
                        >
                            إغلاق
                        </button>
                        <button
                            v-if="claimsPayable > 0"
                            class="flex items-center gap-1.5 rounded-lg bg-hospital-success px-4 py-2 text-sm font-medium text-white"
                            @click="
                                selectedRow = null;
                                openPay();
                            "
                        >
                            <CreditCard class="h-4 w-4" /> تسجيل دفعة
                        </button>
                    </div>
                </div>
            </div>
        </Transition>
    </Teleport>

    <!-- ════════════════ Pay modal ════════════════ -->
    <Modal v-model="showPay" title="تسجيل دفعة للطبيب" size="md">
        <form class="space-y-4" @submit.prevent="submitPay">
            <div class="grid grid-cols-2 gap-4">
                <div class="col-span-2">
                    <label class="mb-1 block text-sm font-medium"
                        >المبلغ (ج.م)</label
                    >
                    <input
                        v-model.number="payForm.amount"
                        type="number"
                        min="0"
                        :max="payNetDue ?? undefined"
                        step="0.01"
                        class="w-full rounded-lg border border-hospital-border px-3 py-2 text-sm focus:border-hospital-primary focus:outline-none"
                        :class="{ 'border-hospital-danger': payAmountError }"
                    />
                    <p
                        v-if="payNetDue !== null"
                        class="mt-1 text-xs text-hospital-text-3"
                    >
                        المتاح صرفه الآن: {{ fmt(payNetDue) }}
                    </p>
                    <p
                        v-if="payAmountError"
                        class="mt-1 text-xs text-hospital-danger"
                    >
                        {{ payAmountError }}
                    </p>
                    <p
                        v-else-if="payForm.errors.amount"
                        class="mt-1 text-xs text-hospital-danger"
                    >
                        {{ payForm.errors.amount }}
                    </p>
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium"
                        >تاريخ الدفع</label
                    >
                    <input
                        v-model="payForm.paid_at"
                        type="date"
                        class="w-full rounded-lg border border-hospital-border px-3 py-2 text-sm focus:border-hospital-primary focus:outline-none"
                    />
                    <p
                        v-if="payForm.errors.paid_at"
                        class="mt-1 text-xs text-hospital-danger"
                    >
                        {{ payForm.errors.paid_at }}
                    </p>
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium"
                        >طريقة الدفع</label
                    >
                    <select
                        v-model="payForm.method"
                        class="w-full rounded-lg border border-hospital-border px-3 py-2 text-sm focus:border-hospital-primary focus:outline-none"
                    >
                        <option value="cash">نقدي</option>
                        <option value="transfer">تحويل بنكي</option>
                    </select>
                </div>
                <div class="col-span-2">
                    <label class="mb-1 block text-sm font-medium"
                        >ملاحظات</label
                    >
                    <textarea
                        v-model="payForm.notes"
                        rows="2"
                        class="w-full rounded-lg border border-hospital-border px-3 py-2 text-sm focus:border-hospital-primary focus:outline-none"
                    />
                </div>
            </div>
            <div class="flex justify-end gap-2 pt-2">
                <button
                    type="button"
                    class="rounded-lg border border-hospital-border px-4 py-2 text-sm hover:bg-hospital-bg"
                    @click="showPay = false"
                >
                    إلغاء
                </button>
                <button
                    type="submit"
                    :disabled="
                        payForm.processing || !canPay || !!payAmountError
                    "
                    class="rounded-lg bg-hospital-success px-4 py-2 text-sm font-medium text-white disabled:cursor-not-allowed disabled:opacity-60"
                    :title="canPay ? undefined : NO_PERMISSION_TITLE"
                >
                    تسجيل الدفعة
                </button>
            </div>
        </form>
    </Modal>

    <!-- ════════════════ Print invoice ════════════════ -->
    <Teleport v-if="mounted && claims" to="body">
        <div id="dr-claims-print" dir="rtl">
            <!-- Hospital Header -->
            <div class="ph-header">
                <div class="ph-brand">
                    <div class="ph-logo">👁</div>
                    <div class="ph-hospital">
                        <div class="ph-hospital-name">
                            {{ hospitalName }}
                        </div>
                        <div class="ph-hospital-sub">
                            {{ hospitalSpecialty }}
                        </div>
                    </div>
                </div>
                <div class="ph-doc-center">
                    <div class="ph-doc-label">كشف مستحقات الطبيب</div>
                    <div class="ph-doc-name">{{ claims.doctor.name }}</div>
                </div>
                <div class="ph-doc-info">
                    <div class="ph-doc-period">
                        الفترة:
                        <span v-if="claims.period_from && claims.period_to"
                            >{{ claims.period_from }} —
                            {{ claims.period_to }}</span
                        >
                        <span v-else>كل الفترات</span>
                    </div>
                    <div class="ph-doc-date">
                        تاريخ الطباعة:
                        {{ formatDate(new Date()) }}
                    </div>
                </div>
            </div>

            <!-- Summary Strip -->
            <div class="ph-summary">
                <div class="ph-sum-card ph-sum-primary">
                    <div class="ph-sum-label">إجمالي المستحقات</div>
                    <div class="ph-sum-value">
                        {{ fmt(claims.total_claims) }}
                    </div>
                </div>
                <div class="ph-sum-card ph-sum-success">
                    <div class="ph-sum-label">إجمالي المدفوع</div>
                    <div class="ph-sum-value">
                        {{ fmt(claims.paid_amount) }}
                    </div>
                </div>
                <div
                    class="ph-sum-card"
                    :class="
                        claims.net_due > 0 ? 'ph-sum-danger' : 'ph-sum-success'
                    "
                >
                    <div class="ph-sum-label">الصافي المتبقي</div>
                    <div class="ph-sum-value">{{ fmtNet(claims.net_due) }}</div>
                </div>
            </div>

            <!-- Payments Table -->
            <template v-if="claims.payments.length">
                <div class="ph-section-title">الدفعات المسددة للطبيب</div>
                <table class="ph-table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>تاريخ الدفع</th>
                            <th>الطريقة</th>
                            <th>ملاحظات</th>
                            <th class="num">المبلغ (ج.م)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(p, i) in claims.payments" :key="p.id">
                            <td class="center muted">{{ i + 1 }}</td>
                            <td>{{ p.paid_at }}</td>
                            <td>
                                <span
                                    class="ph-badge"
                                    :class="
                                        p.method === 'cash'
                                            ? 'ph-badge-green'
                                            : 'ph-badge-blue'
                                    "
                                    >{{
                                        p.method === 'cash'
                                            ? 'نقدي'
                                            : 'تحويل بنكي'
                                    }}</span
                                >
                            </td>
                            <td class="muted">{{ p.notes ?? '—' }}</td>
                            <td class="num green bold">{{ fmt(p.amount) }}</td>
                        </tr>
                        <tr class="ph-tfoot-sub">
                            <td colspan="4" class="bold">إجمالي الدفعات</td>
                            <td class="num green bold">
                                {{ fmt(claims.paid_amount) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </template>

            <!-- Claims Detail Table -->
            <div class="ph-section-title">تفاصيل الحالات</div>
            <table class="ph-table ph-cases-table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>التاريخ</th>
                        <th>رقم الملف</th>
                        <th>المريض</th>
                        <th>القسم</th>
                        <th>الخدمة</th>
                        <th class="num">المدفوع</th>
                        <th class="num">مستلزمات</th>
                        <th class="num">مستحق الطبيب</th>
                        <th class="num">دين</th>
                    </tr>
                </thead>
                <tbody>
                    <template
                        v-for="(row, idx) in claims.rows"
                        :key="row.booking_id"
                    >
                        <tr>
                            <td class="center muted">{{ idx + 1 }}</td>
                            <td class="mono">{{ row.date }}</td>
                            <td class="mono muted">{{ row.file_no }}</td>
                            <td class="bold">
                                {{ row.patient_name }}
                                <span
                                    v-if="row.is_insurance"
                                    class="ph-role-badge"
                                    >تأمين</span
                                >
                                <span v-if="row.role" class="ph-role-badge">{{
                                    roleLabel[row.role]
                                }}</span>
                            </td>
                            <td>
                                <span class="ph-dept">{{
                                    deptLabels[row.dept] ?? row.dept
                                }}</span>
                            </td>
                            <td class="muted">{{ row.service }}</td>
                            <td class="num">{{ fmtOrDash(row.paid) }}</td>
                            <td
                                class="num"
                                :class="
                                    (row.supply_total ?? 0) > 0
                                        ? 'orange bold'
                                        : 'muted'
                                "
                            >
                                {{
                                    (row.supply_total ?? 0) > 0
                                        ? fmt(row.supply_total!)
                                        : '—'
                                }}
                            </td>
                            <td class="num primary bold">
                                {{ fmt(row.dr_share) }}
                            </td>
                            <td
                                class="num"
                                :class="
                                    (row.debt_incurred ?? 0) > 0
                                        ? 'bold'
                                        : 'muted'
                                "
                            >
                                <template v-if="(row.debt_incurred ?? 0) > 0">
                                    {{ fmt(row.debt_incurred!) }}
                                </template>
                                <template v-else>—</template>
                            </td>
                        </tr>
                        <!-- Supply sub-rows -->
                        <tr
                            v-if="row.supplies && row.supplies.length > 0"
                            class="ph-supply-row"
                        >
                            <td colspan="10" class="ph-supply-cell">
                                <span class="ph-supply-label">
                                    مستلزمات جراحية:
                                </span>
                                <span class="ph-supply-items">
                                    <span
                                        v-for="(item, i) in row.supplies"
                                        :key="i"
                                        class="ph-supply-pill"
                                    >
                                        {{ item.name }} × {{ item.qty }} =
                                        {{
                                            fmt(
                                                item.total ??
                                                    item.qty * item.unit_cost,
                                            )
                                        }}
                                    </span>
                                    <span
                                        class="ph-supply-pill ph-supply-total"
                                    >
                                        إجمالي: {{ fmt(row.supply_total ?? 0) }}
                                    </span>
                                </span>
                            </td>
                        </tr>
                        <!-- Delegation / anesthesia sub-row -->
                        <tr
                            v-if="
                                (row.delegated_total ?? 0) > 0 &&
                                (row.delegation_lines ?? []).length > 0
                            "
                            class="ph-supply-row"
                        >
                            <td colspan="10" class="ph-supply-cell">
                                <span class="ph-supply-label">
                                    تفويض وتخدير:
                                </span>
                                <span class="ph-supply-items">
                                    <span
                                        v-for="(
                                            line, i
                                        ) in row.delegation_lines"
                                        :key="`dl-${i}`"
                                        class="ph-supply-pill"
                                    >
                                        {{ line.role_label
                                        }}<template v-if="line.doctor_name">
                                            ({{ line.doctor_name }})</template
                                        >
                                        = {{ fmt(line.amount) }}
                                    </span>
                                    <span
                                        class="ph-supply-pill ph-supply-total"
                                    >
                                        إجمالي الخصم:
                                        {{ fmt(row.delegated_total ?? 0) }}
                                    </span>
                                </span>
                            </td>
                        </tr>
                    </template>
                    <tr v-if="claims.rows.length === 0">
                        <td
                            colspan="10"
                            class="center muted"
                            style="padding: 16px"
                        >
                            لا توجد حالات في هذه الفترة
                        </td>
                    </tr>
                </tbody>
                <tfoot>
                    <tr v-if="surgicalRows.length > 0" class="ph-tfoot-sub">
                        <td colspan="9">إجمالي تكاليف المستلزمات الجراحية</td>
                        <td class="num orange bold">
                            {{
                                fmt(
                                    surgicalRows.reduce(
                                        (s, r) => s + (r.supply_total ?? 0),
                                        0,
                                    ),
                                )
                            }}
                        </td>
                    </tr>
                    <template v-if="claims.debt_deducted > 0">
                        <tr class="ph-tfoot-sub">
                            <td colspan="9">
                                إجمالي مستحقات الطبيب قبل خصم المديونية
                            </td>
                            <td class="num bold">
                                {{ fmt(claims.gross_claims) }}
                            </td>
                        </tr>
                        <tr class="ph-tfoot-sub">
                            <td colspan="9">خصم مديونية الطبيب</td>
                            <td class="num bold">
                                − {{ fmt(claims.debt_deducted) }}
                            </td>
                        </tr>
                    </template>
                    <tr class="ph-tfoot-sub">
                        <td colspan="9">إجمالي مستحقات الطبيب</td>
                        <td class="num primary bold">
                            {{ fmt(claims.total_claims) }}
                        </td>
                    </tr>
                    <tr class="ph-tfoot-sub">
                        <td colspan="9">إجمالي الدفعات المسددة</td>
                        <td class="num green bold">
                            − {{ fmt(claims.paid_amount) }}
                        </td>
                    </tr>
                    <tr class="ph-tfoot-net">
                        <td colspan="9" class="bold">الصافي المستحق للطبيب</td>
                        <td class="num bold">{{ fmtNet(claims.net_due) }}</td>
                    </tr>
                </tfoot>
            </table>

            <!-- Signatures -->
            <div class="ph-sigs">
                <div class="ph-sig">
                    <div class="ph-sig-line" />
                    <div class="ph-sig-label">توقيع الطبيب</div>
                    <div class="ph-sig-name">{{ claims.doctor.name }}</div>
                </div>
                <div class="ph-sig">
                    <div class="ph-sig-line" />
                    <div class="ph-sig-label">توقيع المحاسب</div>
                </div>
                <div class="ph-sig">
                    <div class="ph-sig-line" />
                    <div class="ph-sig-label">توقيع المدير</div>
                </div>
            </div>

            <div class="ph-footer">
                {{ hospitalName }} {{ hospitalSpecialty }} &nbsp;|&nbsp; طُبع
                بتاريخ
                {{ formatDate(new Date()) }}
            </div>
        </div>
    </Teleport>
</template>

<style>
.claims-fade-enter-active,
.claims-fade-leave-active {
    transition: opacity 0.2s ease;
}
.claims-fade-enter-from,
.claims-fade-leave-to {
    opacity: 0;
}

.claims-slide-enter-active,
.claims-slide-leave-active {
    transition: transform 0.25s ease;
}
.claims-slide-enter-from,
.claims-slide-leave-to {
    transform: translateX(-100%);
}

/* ── Print: hidden on screen ── */
#dr-claims-print {
    display: none;
}

@media print {
    @page {
        size: A4 portrait;
        margin: 14mm 16mm;
    }

    body > *:not(#dr-claims-print) {
        display: none !important;
    }

    #dr-claims-print {
        display: block;
        font-family: 'Segoe UI', 'Tahoma', 'Arial', sans-serif;
        font-size: 11.5px;
        color: #0d1f3c;
        direction: rtl;
        background: #fff;
    }

    /* ── Hospital header ── */
    .ph-header {
        display: flex;
        align-items: center;
        gap: 14px;
        padding-bottom: 12px;
        margin-bottom: 14px;
        border-bottom: 3px solid #0a4fa6;
    }
    .ph-logo {
        width: 48px;
        height: 48px;
        background: #0a4fa6;
        border-radius: 10px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 24px;
        flex-shrink: 0;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }
    /* Brand and period blocks share the remaining width equally so the
       doctor's name stays centred on the page. */
    .ph-brand {
        flex: 1;
        display: flex;
        align-items: center;
        gap: 14px;
    }
    .ph-doc-center {
        flex-shrink: 0;
        text-align: center;
    }
    .ph-hospital-name {
        font-size: 15px;
        font-weight: 800;
        color: #072e63;
    }
    .ph-hospital-sub {
        font-size: 10px;
        color: #4a5878;
        margin-top: 2px;
    }
    .ph-doc-info {
        flex: 1;
        text-align: left;
    }
    .ph-doc-label {
        font-size: 10px;
        color: #8a96ae;
        text-transform: uppercase;
        letter-spacing: 0.5px;
    }
    .ph-doc-name {
        font-size: 18px;
        font-weight: 700;
        color: #0a4fa6;
        margin-top: 2px;
    }
    .ph-doc-period {
        font-size: 11px;
        color: #0d1f3c;
        margin-top: 3px;
    }
    .ph-doc-date {
        font-size: 10px;
        color: #8a96ae;
        margin-top: 2px;
    }

    /* ── Summary strip ── */
    .ph-summary {
        display: grid;
        grid-template-columns: repeat(3, 1fr);
        gap: 10px;
        margin-bottom: 16px;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }
    .ph-sum-card {
        border-radius: 8px;
        padding: 10px 14px;
        text-align: center;
        border-right: 4px solid transparent;
    }
    .ph-sum-primary {
        background: #e8f1fb;
        border-right-color: #0a4fa6;
    }
    .ph-sum-success {
        background: #e2f5ec;
        border-right-color: #1a8c5b;
    }
    .ph-sum-danger {
        background: #fdeaea;
        border-right-color: #d63b3b;
    }
    .ph-sum-label {
        font-size: 9.5px;
        color: #4a5878;
        margin-bottom: 4px;
    }
    .ph-sum-value {
        font-size: 14px;
        font-weight: 800;
        font-family: monospace;
    }
    .ph-sum-primary .ph-sum-value {
        color: #0a4fa6;
    }
    .ph-sum-success .ph-sum-value {
        color: #1a8c5b;
    }
    .ph-sum-danger .ph-sum-value {
        color: #d63b3b;
    }

    /* ── Section title ── */
    .ph-section-title {
        background: #072e63;
        color: #fff;
        padding: 5px 12px;
        font-size: 11px;
        font-weight: 700;
        margin: 14px 0 5px;
        border-radius: 4px;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }

    /* ── Tables ── */
    /* table-layout: fixed keeps the table within the printable page width
       regardless of cell content length (e.g. a long service/patient name)
       — without it, a single long word can force the table wider than the
       page and push the last column(s) off the printed edge entirely. */
    .ph-table {
        width: 100%;
        table-layout: fixed;
        border-collapse: collapse;
        font-size: 10.5px;
        margin-bottom: 6px;
    }
    .ph-table th {
        background: #e8f1fb;
        color: #072e63;
        padding: 6px 6px;
        text-align: right;
        font-weight: 700;
        font-size: 10px;
        line-height: 1.3;
        white-space: normal;
        border: 1px solid #c8d8f0;
        overflow-wrap: break-word;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }
    .ph-table td {
        padding: 5px 8px;
        border: 1px solid #dde4ef;
        vertical-align: middle;
        overflow-wrap: break-word;
    }
    /* Explicit column widths for the 10-column case-details table only —
       the payments table above also uses .ph-table but has a different
       column count, so it must not inherit these nth-child widths. */
    .ph-cases-table th:nth-child(1),
    .ph-cases-table td:nth-child(1) {
        width: 3%;
    }
    .ph-cases-table th:nth-child(2),
    .ph-cases-table td:nth-child(2) {
        width: 10%;
    }
    .ph-cases-table th:nth-child(3),
    .ph-cases-table td:nth-child(3) {
        width: 10%;
    }
    .ph-cases-table th:nth-child(4),
    .ph-cases-table td:nth-child(4) {
        width: 13%;
    }
    .ph-cases-table th:nth-child(5),
    .ph-cases-table td:nth-child(5) {
        width: 8%;
    }
    .ph-cases-table th:nth-child(6),
    .ph-cases-table td:nth-child(6) {
        width: 15%;
    }
    .ph-cases-table th:nth-child(7),
    .ph-cases-table td:nth-child(7) {
        width: 10%;
    }
    .ph-cases-table th:nth-child(8),
    .ph-cases-table td:nth-child(8) {
        width: 10%;
    }
    .ph-cases-table th:nth-child(9),
    .ph-cases-table td:nth-child(9) {
        width: 10%;
    }
    .ph-cases-table th:nth-child(10),
    .ph-cases-table td:nth-child(10) {
        width: 11%;
    }
    .ph-table tbody tr:nth-child(even) td {
        background: #f8fafd;
    }
    .ph-table tbody tr {
        page-break-inside: avoid;
    }

    /* supply sub-row — compact single-line pill layout to save paper */
    .ph-supply-row td {
        background: #fffbeb !important;
    }
    .ph-supply-cell {
        padding: 3px 14px !important;
        font-size: 9.5px;
        line-height: 1.6;
    }
    .ph-supply-label {
        font-weight: 800;
        color: #b45309;
        margin-left: 4px;
    }
    .ph-supply-items {
        display: inline;
    }
    .ph-supply-pill {
        display: inline-block;
        margin: 1px 3px 1px 0;
        padding: 1px 6px;
        border: 1px solid #f59e0b;
        border-radius: 3px;
        background: #fef3c7;
        color: #78350f;
        font-family: monospace;
        white-space: nowrap;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }
    .ph-supply-total {
        font-weight: 700;
        background: #fde68a;
        color: #92400e;
    }

    /* tfoot */
    .ph-tfoot-sub td {
        background: #f1f5f9;
        color: #374151;
        font-size: 10.5px;
        border-color: #e2e8f0;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }
    .ph-tfoot-net td {
        background: #0a4fa6;
        color: #fff;
        font-weight: 700;
        font-size: 12px;
        border-color: #0a4fa6;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }

    /* utilities */
    .ph-table .num {
        text-align: left;
        direction: ltr;
        font-family: monospace;
    }
    .ph-table .mono {
        font-family: monospace;
        font-size: 10px;
    }
    .ph-table .bold {
        font-weight: 700;
    }
    .ph-table .muted {
        color: #6b7280;
    }
    .ph-table .center {
        text-align: center;
    }
    .ph-table .primary {
        color: #0a4fa6;
    }
    .ph-table .green {
        color: #1a8c5b;
    }
    .ph-table .orange {
        color: #b45309;
    }

    /* dept badge */
    .ph-dept {
        background: #e8f1fb;
        color: #072e63;
        border-radius: 4px;
        padding: 1px 6px;
        font-size: 10px;
        font-weight: 600;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }

    /* delegation/anesthesia role badge */
    .ph-role-badge {
        display: inline-block;
        margin-right: 4px;
        background: #b45309;
        color: #fff;
        border-radius: 4px;
        padding: 1px 5px;
        font-size: 9px;
        font-weight: 700;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }

    /* payment method badge */
    .ph-badge {
        border-radius: 4px;
        padding: 1px 6px;
        font-size: 10px;
        font-weight: 600;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }
    .ph-badge-green {
        background: #e2f5ec;
        color: #1a8c5b;
    }
    .ph-badge-blue {
        background: #e8f1fb;
        color: #0a4fa6;
    }

    /* ── Signatures ── */
    .ph-sigs {
        display: grid;
        grid-template-columns: repeat(3, 1fr);
        gap: 24px;
        margin-top: 32px;
        padding-top: 16px;
        border-top: 1px dashed #dde4ef;
    }
    .ph-sig {
        text-align: center;
    }
    .ph-sig-line {
        height: 1px;
        background: #4a5878;
        margin-bottom: 6px;
    }
    .ph-sig-label {
        font-size: 10px;
        font-weight: 700;
        color: #4a5878;
    }
    .ph-sig-name {
        font-size: 10px;
        color: #0a4fa6;
        margin-top: 2px;
    }

    /* ── Footer ── */
    .ph-footer {
        margin-top: 16px;
        text-align: center;
        font-size: 9.5px;
        color: #8a96ae;
        border-top: 1px solid #eef0f4;
        padding-top: 8px;
    }
}
</style>
