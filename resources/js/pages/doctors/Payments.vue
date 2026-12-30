<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { PlusCircle } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import DataTable from '@/components/shared/DataTable.vue';
import Modal from '@/components/shared/Modal.vue';
import {
    NO_PERMISSION_TITLE,
    usePermissions,
} from '@/composables/usePermissions';

interface Doctor {
    id: string;
    name: string;
}

interface DoctorPayment {
    id: string;
    doctor?: { name: string };
    amount: number;
    method: string;
    period_from: string;
    period_to: string;
    paid_at: string;
    notes?: string;
    /** Set when the payout came from a treasury payment voucher. */
    treasury_entry_id?: string | null;
}

const props = defineProps<{
    payments: {
        data: DoctorPayment[];
        current_page: number;
        last_page: number;
        total: number;
    };
    doctors: Doctor[];
    filters: { doctor_id?: string; from?: string; to?: string };
}>();

// ── Permissions ──
const { can } = usePermissions();
const canPay = computed(() => can('drpayments.write'));

const columns = [
    { key: 'paid_at', label: 'تاريخ الدفع', sortable: true },
    { key: 'doctor', label: 'الطبيب' },
    { key: 'period', label: 'الفترة' },
    { key: 'amount', label: 'المبلغ' },
    { key: 'method', label: 'الطريقة' },
    { key: 'notes', label: 'ملاحظات' },
    { key: 'actions', label: '' },
];

const cancellingId = ref<string | null>(null);

function cancelPayment(payment: DoctorPayment) {
    if (
        !canPay.value ||
        !window.confirm(
            `إلغاء دفعة ${payment.doctor?.name ?? ''} بمبلغ ${fmt(payment.amount)} ج.م؟ سيتم عكس القيد وحركة الخزينة.`,
        )
    ) {
        return;
    }

    cancellingId.value = payment.id;
    router.delete(`/dr-payments/${payment.id}`, {
        preserveScroll: true,
        onFinish: () => {
            cancellingId.value = null;
        },
    });
}

const doctorFilter = ref(props.filters.doctor_id ?? '');
const fromFilter = ref(props.filters.from ?? '');
const toFilter = ref(props.filters.to ?? '');

function applyFilters() {
    router.get(
        '/dr-payments',
        {
            doctor_id: doctorFilter.value || undefined,
            from: fromFilter.value || undefined,
            to: toFilter.value || undefined,
        },
        { preserveState: true },
    );
}

function goToPage(page: number) {
    router.get(
        '/dr-payments',
        {
            doctor_id: doctorFilter.value || undefined,
            from: fromFilter.value || undefined,
            to: toFilter.value || undefined,
            page,
        },
        { preserveState: true },
    );
}

const showAdd = ref(false);
const addForm = useForm({
    doctor_id: '',
    amount: '' as number | string,
    method: 'cash' as 'cash' | 'transfer',
    period_from: '',
    period_to: '',
    paid_at: new Date().toISOString().slice(0, 10),
    notes: '',
    request_id: '',
});

function openAdd() {
    if (!canPay.value) {
        return;
    }

    // One id per opened form: a double submit records the payout once.
    addForm.request_id = crypto.randomUUID();
    addForm.clearErrors();
    showAdd.value = true;
}

// What may be paid to the doctor for the chosen period: a payout may not exceed it.
const payable = ref<number | null>(null);
const netDue = ref(0);
const overallNetDue = ref(0);
const unpostedDebt = ref(0);
const loadingNetDue = ref(false);
let netDueRequest = 0;

async function loadNetDue() {
    payable.value = null;
    unpostedDebt.value = 0;

    if (!addForm.doctor_id) {
        return;
    }

    const requestNo = ++netDueRequest;
    const params = new URLSearchParams({ doctor_id: addForm.doctor_id });

    if (addForm.period_from) {
        params.set('from', addForm.period_from);
    }

    if (addForm.period_to) {
        params.set('to', addForm.period_to);
    }

    loadingNetDue.value = true;

    try {
        const response = await fetch(`/dr-claims/net-due?${params}`, {
            headers: { Accept: 'application/json' },
        });

        if (response.ok && requestNo === netDueRequest) {
            const body = await response.json();
            payable.value = Number(body.payable);
            netDue.value = Number(body.net_due);
            overallNetDue.value = Number(body.overall_net_due);
            unpostedDebt.value = Number(body.unposted_debt);
        }
    } finally {
        if (requestNo === netDueRequest) {
            loadingNetDue.value = false;
        }
    }
}

watch(
    () => [addForm.doctor_id, addForm.period_from, addForm.period_to],
    loadNetDue,
);

const amountError = computed(() => {
    const amount = Number(addForm.amount);

    if (
        payable.value === null ||
        addForm.amount === '' ||
        Number.isNaN(amount)
    ) {
        return null;
    }

    if (amount > payable.value + 0.001) {
        return `المبلغ أكبر من المتاح صرفه للطبيب (${fmt(payable.value)} ج). لا يمكن صرف أكثر من المستحق.`;
    }

    if (amount <= 0 && unpostedDebt.value <= 0) {
        return 'المبلغ يجب أن يكون أكبر من صفر (لا توجد مديونية غير مرحّلة لتسويتها).';
    }

    return null;
});

function submitAdd() {
    if (!canPay.value || amountError.value) {
        return;
    }

    addForm.post('/dr-claims/pay', {
        onSuccess: () => {
            showAdd.value = false;
            addForm.reset();
        },
    });
}

const methodLabels: Record<string, string> = {
    cash: 'نقدي',
    transfer: 'تحويل',
};

/** Paid or owed more than the dues: the rest is the doctor's debt to the hospital. */
function fmtNet(n: number) {
    return n < 0 ? `مدين للمستشفى ${fmt(-n)} ج` : `${fmt(n)} ج`;
}

function fmt(n: number) {
    return Number(n).toLocaleString('en-US', { minimumFractionDigits: 2 });
}
</script>

<template>
    <Head title="مدفوعات الأطباء" />

    <!-- Filters -->
    <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
        <h2 class="text-lg font-bold text-hospital-text">
            سجل مدفوعات الأطباء
        </h2>
        <div class="flex flex-wrap items-center gap-2">
            <select
                v-model="doctorFilter"
                class="rounded-lg border border-hospital-border bg-hospital-bg px-3 py-2 text-sm focus:border-hospital-primary focus:outline-none"
                @change="applyFilters"
            >
                <option value="">كل الأطباء</option>
                <option v-for="d in doctors" :key="d.id" :value="d.id">
                    {{ d.name }}
                </option>
            </select>
            <input
                v-model="fromFilter"
                type="date"
                class="rounded-lg border border-hospital-border bg-hospital-bg px-3 py-2 text-sm focus:border-hospital-primary focus:outline-none"
                @change="applyFilters"
            />
            <input
                v-model="toFilter"
                type="date"
                class="rounded-lg border border-hospital-border bg-hospital-bg px-3 py-2 text-sm focus:border-hospital-primary focus:outline-none"
                @change="applyFilters"
            />
            <button
                class="flex items-center gap-1.5 rounded-lg bg-hospital-primary px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-hospital-primary/90 disabled:cursor-not-allowed disabled:opacity-50"
                @click="openAdd"
                :disabled="!canPay"
                :title="canPay ? undefined : NO_PERMISSION_TITLE"
            >
                <PlusCircle class="h-4 w-4" /> تسجيل دفعة
            </button>
        </div>
    </div>

    <DataTable
        :columns="columns"
        :rows="payments.data"
        :current-page="payments.current_page"
        :last-page="payments.last_page"
        :total="payments.total"
        empty-text="لا توجد مدفوعات"
        @page="goToPage"
    >
        <template #cell-doctor="{ row }">
            {{ (row as DoctorPayment).doctor?.name ?? '—' }}
        </template>
        <template #cell-period="{ row }">
            <span class="text-xs text-hospital-text-3">
                {{ (row as DoctorPayment).period_from }} —
                {{ (row as DoctorPayment).period_to }}
            </span>
        </template>
        <template #cell-amount="{ value }">
            <span class="font-mono text-hospital-success"
                >{{ fmt(value as number) }} ج.م</span
            >
        </template>
        <template #cell-method="{ value }">
            {{ methodLabels[value as string] ?? value }}
        </template>
        <template #cell-actions="{ row }">
            <span
                v-if="(row as DoctorPayment).treasury_entry_id"
                class="text-xs text-hospital-text-3"
                title="تُلغى بتعديل/حذف إيصال الصرف من شاشة الخزينة"
            >
                من الخزينة
            </span>
            <button
                v-else-if="canPay"
                type="button"
                class="rounded-lg border border-hospital-danger/40 px-3 py-1 text-xs text-hospital-danger hover:bg-hospital-danger/10 disabled:opacity-50"
                :disabled="cancellingId === (row as DoctorPayment).id"
                @click="cancelPayment(row as DoctorPayment)"
            >
                إلغاء الدفعة
            </button>
        </template>
    </DataTable>

    <!-- Add Payment Modal -->
    <Modal v-model="showAdd" title="تسجيل دفعة لطبيب" size="md">
        <form class="space-y-4" @submit.prevent="submitAdd">
            <div class="grid grid-cols-2 gap-4">
                <div class="col-span-2">
                    <label class="mb-1 block text-sm font-medium"
                        >الطبيب
                        <span class="text-hospital-danger">*</span></label
                    >
                    <select
                        v-model="addForm.doctor_id"
                        class="w-full rounded-lg border border-hospital-border px-3 py-2 text-sm focus:border-hospital-primary focus:outline-none"
                    >
                        <option value="">اختر الطبيب</option>
                        <option v-for="d in doctors" :key="d.id" :value="d.id">
                            {{ d.name }}
                        </option>
                    </select>
                    <p
                        v-if="addForm.errors.doctor_id"
                        class="mt-1 text-xs text-hospital-danger"
                    >
                        {{ addForm.errors.doctor_id }}
                    </p>
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium"
                        >من تاريخ</label
                    >
                    <input
                        v-model="addForm.period_from"
                        type="date"
                        class="w-full rounded-lg border border-hospital-border px-3 py-2 text-sm focus:border-hospital-primary focus:outline-none"
                    />
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium"
                        >إلى تاريخ</label
                    >
                    <input
                        v-model="addForm.period_to"
                        type="date"
                        class="w-full rounded-lg border border-hospital-border px-3 py-2 text-sm focus:border-hospital-primary focus:outline-none"
                    />
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium"
                        >المبلغ (ج.م)
                        <span class="text-hospital-danger">*</span></label
                    >
                    <input
                        v-model.number="addForm.amount"
                        type="number"
                        min="0"
                        :max="payable ?? undefined"
                        step="0.01"
                        class="w-full rounded-lg border border-hospital-border px-3 py-2 text-sm focus:border-hospital-primary focus:outline-none"
                        :class="{ 'border-hospital-danger': amountError }"
                    />
                    <p
                        v-if="addForm.doctor_id"
                        class="mt-1 text-xs text-hospital-text-3"
                    >
                        {{
                            loadingNetDue || payable === null
                                ? 'جارٍ حساب صافي المستحق...'
                                : `صافي الفترة: ${fmtNet(netDue)} — المتاح للصرف: ${fmt(payable)} ج`
                        }}
                    </p>
                    <p
                        v-if="payable !== null && payable < netDue"
                        class="mt-1 text-xs text-hospital-warning"
                    >
                        الصافي على كل الفترات: {{ fmtNet(overallNetDue) }}
                    </p>
                    <p
                        v-if="amountError"
                        class="mt-1 text-xs text-hospital-danger"
                    >
                        {{ amountError }}
                    </p>
                    <p
                        v-else-if="addForm.errors.amount"
                        class="mt-1 text-xs text-hospital-danger"
                    >
                        {{ addForm.errors.amount }}
                    </p>
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium"
                        >طريقة الدفع</label
                    >
                    <select
                        v-model="addForm.method"
                        class="w-full rounded-lg border border-hospital-border px-3 py-2 text-sm focus:border-hospital-primary focus:outline-none"
                    >
                        <option value="cash">نقدي</option>
                        <option value="transfer">تحويل بنكي</option>
                    </select>
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium"
                        >تاريخ الدفع</label
                    >
                    <input
                        v-model="addForm.paid_at"
                        type="date"
                        class="w-full rounded-lg border border-hospital-border px-3 py-2 text-sm focus:border-hospital-primary focus:outline-none"
                    />
                </div>
                <div class="col-span-2">
                    <label class="mb-1 block text-sm font-medium"
                        >ملاحظات</label
                    >
                    <textarea
                        v-model="addForm.notes"
                        rows="2"
                        class="w-full rounded-lg border border-hospital-border px-3 py-2 text-sm focus:border-hospital-primary focus:outline-none"
                    />
                </div>
            </div>
            <div class="flex justify-end gap-2 pt-2">
                <button
                    type="button"
                    class="rounded-lg border border-hospital-border px-4 py-2 text-sm hover:bg-hospital-bg"
                    @click="showAdd = false"
                >
                    إلغاء
                </button>
                <button
                    type="submit"
                    :disabled="
                        addForm.processing ||
                        !canPay ||
                        !!amountError ||
                        loadingNetDue
                    "
                    class="rounded-lg bg-hospital-primary px-4 py-2 text-sm font-medium text-white disabled:cursor-not-allowed disabled:opacity-60"
                    :title="canPay ? undefined : NO_PERMISSION_TITLE"
                >
                    تسجيل
                </button>
            </div>
        </form>
    </Modal>
</template>
