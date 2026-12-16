<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    ArrowDownCircle,
    ArrowUpCircle,
    Edit3,
    FileText,
    PlusCircle,
    Printer,
    Trash2,
    Wallet,
} from 'lucide-vue-next';
import { computed, ref } from 'vue';
import DataTable from '@/components/shared/DataTable.vue';
import Modal from '@/components/shared/Modal.vue';
import {
    NO_PERMISSION_TITLE,
    usePermissions,
} from '@/composables/usePermissions';
import { formatShortDate } from '@/lib/date';

interface TreasuryEntry {
    id: string;
    type: 'in' | 'out';
    description: string;
    amount: number;
    date: string;
    reference_no?: string;
    beneficiary?: string;
    source: string;
    source_label?: string;
    reversed_at?: string | null;
    reversal_of_id?: string | null;
    account?: { code: string; name: string };
    account_id?: string;
    creator?: { name: string };
}

interface Balance {
    total_in: number;
    total_out: number;
    balance: number;
}

const props = defineProps<{
    entries: {
        data: TreasuryEntry[];
        current_page: number;
        last_page: number;
        total: number;
    };
    balance: Balance;
    todayNet: number;
    filters: { type?: string; source?: string; from?: string; to?: string };
    accounts: { id: string; code: string; name: string }[];
}>();

const columns = [
    { key: 'date', label: 'التاريخ', sortable: true },
    { key: 'type', label: 'النوع' },
    { key: 'description', label: 'البيان' },
    { key: 'amount', label: 'المبلغ', sortable: true },
    { key: 'beneficiary', label: 'الجهة' },
    { key: 'source', label: 'المصدر' },
    { key: 'reference_no', label: 'المرجع' },
    { key: 'creator', label: 'المسؤول' },
];

// ── Permissions ──
const { can } = usePermissions();
const canWrite = computed(() => can('treasury.write'));
const canEdit = computed(() => can('treasury.edit'));
const canDelete = computed(() => can('treasury.delete'));

function isEditable(entry: TreasuryEntry): boolean {
    return (
        entry.source === 'manual' && !entry.reversed_at && !entry.reversal_of_id
    );
}

const typeFilter = ref(props.filters.type ?? '');
const fromFilter = ref(props.filters.from ?? '');
const toFilter = ref(props.filters.to ?? '');
const sourceFilter = ref(props.filters.source ?? '');

function applyFilters() {
    router.get(
        '/treasury',
        {
            type: typeFilter.value || undefined,
            source: sourceFilter.value || undefined,
            from: fromFilter.value || undefined,
            to: toFilter.value || undefined,
        },
        { preserveState: true },
    );
}
function goToPage(page: number) {
    router.get(
        '/treasury',
        {
            type: typeFilter.value || undefined,
            source: sourceFilter.value || undefined,
            from: fromFilter.value || undefined,
            to: toFilter.value || undefined,
            page,
        },
        { preserveState: true },
    );
}

const showAdd = ref(false);
const editingId = ref<string | null>(null);
// Set while issuing a receipt (in) / payment (out) voucher instead of a plain manual entry.
const voucherMode = ref<'in' | 'out' | null>(null);
const form = useForm({
    type: 'in' as 'in' | 'out',
    description: '',
    amount: '' as string | number,
    date: new Date().toISOString().slice(0, 10),
    reference_no: '',
    beneficiary: '',
    account_id: '',
});

function openAdd() {
    if (!canWrite.value) {
        return;
    }

    editingId.value = null;
    voucherMode.value = null;
    form.reset();
    form.date = new Date().toISOString().slice(0, 10);
    showAdd.value = true;
}

function openVoucher(type: 'in' | 'out') {
    if (!canWrite.value) {
        return;
    }

    editingId.value = null;
    voucherMode.value = type;
    form.reset();
    form.type = type;
    form.date = new Date().toISOString().slice(0, 10);
    showAdd.value = true;
}

function openEdit(entry: TreasuryEntry) {
    if (!canEdit.value) {
        return;
    }

    editingId.value = entry.id;
    voucherMode.value = null;
    form.type = entry.type;
    form.description = entry.description;
    form.amount = entry.amount;
    form.date = entry.date.slice(0, 10);
    form.reference_no = entry.reference_no ?? '';
    form.beneficiary = entry.beneficiary ?? '';
    form.account_id = entry.account_id ?? '';
    showAdd.value = true;
}

function submit() {
    if (editingId.value) {
        form.put(`/treasury/${editingId.value}`, {
            onSuccess: () => {
                showAdd.value = false;
                editingId.value = null;
                form.reset();
            },
        });

        return;
    }

    form.post(voucherMode.value ? '/treasury/vouchers' : '/treasury', {
        onSuccess: () => {
            showAdd.value = false;
            form.reset();
        },
    });
}

const confirmingDeleteId = ref<string | null>(null);

function confirmDelete(entry: TreasuryEntry) {
    if (!canDelete.value) {
        return;
    }

    confirmingDeleteId.value = entry.id;
}

function doDelete() {
    if (!confirmingDeleteId.value) {
        return;
    }

    router.delete(`/treasury/${confirmingDeleteId.value}`, {
        onFinish: () => {
            confirmingDeleteId.value = null;
        },
    });
}

const modalTitle = computed(() => {
    if (editingId.value) {
        return 'تعديل حركة خزنة';
    }

    if (voucherMode.value) {
        return voucherMode.value === 'in'
            ? 'إيصال استلام جديد'
            : 'إيصال صرف جديد';
    }

    return 'تسجيل حركة خزنة';
});

const beneficiaryLabel = computed(() => {
    if (voucherMode.value === 'in') {
        return 'استلمنا من السيد/ة *';
    }

    if (voucherMode.value === 'out') {
        return 'صرفنا إلى السيد/ة *';
    }

    return 'الجهة / المستفيد';
});

const accountLabel = computed(() =>
    form.type === 'in'
        ? 'الحساب الدائن (مصدر المبلغ المستلم) *'
        : 'الحساب المُرحَّل إليه المبلغ المصروف *',
);

const totalIn = computed(() =>
    props.entries.data
        .filter((e) => e.type === 'in')
        .reduce((s, e) => s + Number(e.amount), 0),
);
const totalOut = computed(() =>
    props.entries.data
        .filter((e) => e.type === 'out')
        .reduce((s, e) => s + Number(e.amount), 0),
);

function printPage() {
    window.print();
}
</script>

<template>
    <Head title="الخزنة" />

    <!-- Stats Row -->
    <div class="mb-5 grid grid-cols-2 gap-4 sm:grid-cols-4">
        <div
            class="flex items-center gap-3 rounded-xl border border-green-100 bg-green-50 p-4"
        >
            <div
                class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-green-600 text-white"
            >
                <Wallet class="h-5 w-5" />
            </div>
            <div>
                <p class="text-xs font-medium text-green-600">
                    رصيد الخزنة الحالي
                </p>
                <p class="text-lg font-bold text-green-700">
                    {{ balance.balance.toLocaleString('en-US') }}
                </p>
                <p class="text-xs text-green-500">جنيه</p>
            </div>
        </div>
        <div
            class="flex items-center gap-3 rounded-xl border border-blue-100 bg-blue-50 p-4"
        >
            <div
                class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-blue-600 text-white"
            >
                <ArrowDownCircle class="h-5 w-5" />
            </div>
            <div>
                <p class="text-xs font-medium text-blue-600">
                    إجمالي الإيرادات
                </p>
                <p class="text-lg font-bold text-blue-700">
                    {{ balance.total_in.toLocaleString('en-US') }}
                </p>
                <p class="text-xs text-blue-500">جنيه</p>
            </div>
        </div>
        <div
            class="flex items-center gap-3 rounded-xl border border-red-100 bg-red-50 p-4"
        >
            <div
                class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-red-500 text-white"
            >
                <ArrowUpCircle class="h-5 w-5" />
            </div>
            <div>
                <p class="text-xs font-medium text-red-600">إجمالي المصروفات</p>
                <p class="text-lg font-bold text-red-700">
                    {{ balance.total_out.toLocaleString('en-US') }}
                </p>
                <p class="text-xs text-red-500">جنيه</p>
            </div>
        </div>
        <div
            class="flex items-center gap-3 rounded-xl border border-orange-100 bg-orange-50 p-4"
        >
            <div
                class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-orange-500 text-white"
            >
                <span class="text-xs font-bold">اليوم</span>
            </div>
            <div>
                <p class="text-xs font-medium text-orange-600">صافي اليوم</p>
                <p
                    class="text-lg font-bold"
                    :class="todayNet >= 0 ? 'text-orange-700' : 'text-red-700'"
                >
                    {{ todayNet.toLocaleString('en-US') }}
                </p>
                <p class="text-xs text-orange-500">جنيه</p>
            </div>
        </div>
    </div>

    <!-- Filters + Actions -->
    <div class="mb-5 flex flex-wrap items-end gap-3">
        <div class="flex flex-col gap-1">
            <label class="text-xs font-bold text-hospital-text-3">من</label>
            <input
                v-model="fromFilter"
                type="date"
                class="rounded-lg border border-hospital-border bg-hospital-bg px-3 py-2 text-sm focus:border-hospital-primary focus:outline-none"
                @change="applyFilters"
            />
        </div>
        <div class="flex flex-col gap-1">
            <label class="text-xs font-bold text-hospital-text-3">إلى</label>
            <input
                v-model="toFilter"
                type="date"
                class="rounded-lg border border-hospital-border bg-hospital-bg px-3 py-2 text-sm focus:border-hospital-primary focus:outline-none"
                @change="applyFilters"
            />
        </div>
        <div class="flex flex-col gap-1">
            <label class="text-xs font-bold text-hospital-text-3">النوع</label>
            <select
                v-model="typeFilter"
                class="rounded-lg border border-hospital-border bg-hospital-bg px-3 py-2 text-sm focus:border-hospital-primary focus:outline-none"
                @change="applyFilters"
            >
                <option value="">الكل</option>
                <option value="in">إيراد</option>
                <option value="out">مصروف</option>
            </select>
        </div>
        <div class="flex flex-col gap-1">
            <label class="text-xs font-bold text-hospital-text-3">المصدر</label>
            <select
                v-model="sourceFilter"
                class="rounded-lg border border-hospital-border bg-hospital-bg px-3 py-2 text-sm focus:border-hospital-primary focus:outline-none"
                @change="applyFilters"
            >
                <option value="">كل المصادر</option>
                <option value="manual">يدوي</option>
                <option value="booking">حجز</option>
                <option value="payment">دفعة</option>
                <option value="purchase">مشتريات</option>
            </select>
        </div>
        <button
            class="rounded-lg bg-hospital-primary px-4 py-2 text-sm font-semibold text-white"
            @click="applyFilters"
        >
            🔍 عرض
        </button>
        <button
            class="flex items-center gap-1.5 rounded-lg border border-hospital-border px-4 py-2 text-sm hover:bg-hospital-bg disabled:cursor-not-allowed disabled:opacity-50"
            :disabled="!canWrite"
            :title="canWrite ? undefined : NO_PERMISSION_TITLE"
            @click="openAdd"
        >
            <PlusCircle class="h-4 w-4" /> قيد يدوي
        </button>
        <button
            class="flex items-center gap-1.5 rounded-lg border border-hospital-success/40 px-4 py-2 text-sm text-hospital-success hover:bg-hospital-success-pale disabled:cursor-not-allowed disabled:opacity-50"
            :disabled="!canWrite"
            :title="canWrite ? undefined : NO_PERMISSION_TITLE"
            @click="openVoucher('in')"
        >
            <ArrowDownCircle class="h-4 w-4" /> إيصال استلام
        </button>
        <button
            class="flex items-center gap-1.5 rounded-lg border border-hospital-danger/40 px-4 py-2 text-sm text-hospital-danger hover:bg-hospital-danger-pale disabled:cursor-not-allowed disabled:opacity-50"
            :disabled="!canWrite"
            :title="canWrite ? undefined : NO_PERMISSION_TITLE"
            @click="openVoucher('out')"
        >
            <ArrowUpCircle class="h-4 w-4" /> إيصال صرف
        </button>
        <Link
            href="/treasury/statement"
            class="flex items-center gap-1.5 rounded-lg border border-hospital-border px-4 py-2 text-sm hover:bg-hospital-bg"
        >
            <FileText class="h-4 w-4" /> كشف حركة الخزنة
        </Link>
        <button
            class="rounded-lg border border-hospital-border px-4 py-2 text-sm hover:bg-hospital-bg"
            @click="printPage"
        >
            🖨️ طباعة
        </button>
    </div>

    <!-- Table Card -->
    <div
        class="overflow-hidden rounded-xl border border-hospital-border shadow-sm"
    >
        <div
            class="flex items-center justify-between border-b border-hospital-border bg-hospital-bg px-4 py-3"
        >
            <p class="text-sm font-bold text-hospital-text">
                كشف حركة الخزنة الرئيسية
            </p>
            <p class="text-xs text-hospital-text-3">{{ entries.total }} حركة</p>
        </div>
        <DataTable
            :columns="columns"
            :rows="entries.data"
            :current-page="entries.current_page"
            :last-page="entries.last_page"
            :total="entries.total"
            empty-text="لا توجد حركات"
            class="[&>div]:rounded-none [&>div]:border-none [&>div]:shadow-none"
            @page="goToPage"
        >
            <template #cell-date="{ value }">
                <span class="whitespace-nowrap font-mono text-xs">{{
                    formatShortDate(value as string)
                }}</span>
            </template>
            <template #cell-description="{ value }">
                <p
                    class="line-clamp-2 max-w-[420px] text-xs leading-5 text-hospital-text-2"
                    :title="value as string"
                >
                    {{ value }}
                </p>
            </template>
            <template #cell-type="{ value }">
                <span
                    :class="
                        value === 'in'
                            ? 'font-medium text-hospital-success'
                            : 'font-medium text-hospital-danger'
                    "
                >
                    {{ value === 'in' ? 'إيراد ↓' : 'مصروف ↑' }}
                </span>
            </template>
            <template #cell-amount="{ value, row }">
                <span
                    :class="
                        (row as TreasuryEntry).type === 'in'
                            ? 'whitespace-nowrap font-mono text-hospital-success'
                            : 'whitespace-nowrap font-mono text-hospital-danger'
                    "
                >
                    {{ Number(value).toLocaleString('en-US') }} ج.م
                </span>
            </template>
            <template #cell-source="{ value, row }">
                {{ (row as TreasuryEntry).source_label ?? value }}
                <span
                    v-if="(row as TreasuryEntry).reversed_at"
                    class="ms-1 rounded-full bg-hospital-bg px-1.5 py-0.5 text-[10px] font-bold text-hospital-text-3"
                >
                    معكوسة ↩
                </span>
            </template>
            <template #cell-creator="{ row }">
                {{ (row as TreasuryEntry).creator?.name ?? '—' }}
            </template>
            <template #actions="{ row }">
                <div class="flex items-center gap-1">
                    <Link
                        :href="`/treasury/${(row as TreasuryEntry).id}/voucher`"
                        class="rounded p-1.5 text-hospital-text-3 transition-colors hover:bg-hospital-bg hover:text-hospital-primary"
                        :title="
                            (row as TreasuryEntry).type === 'in'
                                ? 'طباعة إيصال استلام'
                                : 'طباعة إيصال صرف'
                        "
                    >
                        <Printer class="h-4 w-4" />
                    </Link>
                    <button
                        type="button"
                        class="rounded p-1.5 text-hospital-text-3 transition-colors disabled:cursor-not-allowed disabled:opacity-30"
                        :class="
                            canEdit && isEditable(row as TreasuryEntry)
                                ? 'hover:bg-hospital-warning-pale hover:text-hospital-warning'
                                : ''
                        "
                        :disabled="
                            !canEdit || !isEditable(row as TreasuryEntry)
                        "
                        :title="
                            !canEdit
                                ? NO_PERMISSION_TITLE
                                : isEditable(row as TreasuryEntry)
                                  ? 'تعديل'
                                  : 'يُعدَّل من شاشته الأصلية أو معكوسة بالفعل'
                        "
                        @click="openEdit(row as TreasuryEntry)"
                    >
                        <Edit3 class="h-4 w-4" />
                    </button>
                    <button
                        type="button"
                        class="rounded p-1.5 text-hospital-text-3 transition-colors disabled:cursor-not-allowed disabled:opacity-30"
                        :class="
                            canDelete && isEditable(row as TreasuryEntry)
                                ? 'hover:bg-hospital-danger-pale hover:text-hospital-danger'
                                : ''
                        "
                        :disabled="
                            !canDelete || !isEditable(row as TreasuryEntry)
                        "
                        :title="
                            !canDelete
                                ? NO_PERMISSION_TITLE
                                : isEditable(row as TreasuryEntry)
                                  ? 'حذف'
                                  : 'يُعدَّل من شاشته الأصلية أو معكوسة بالفعل'
                        "
                        @click="confirmDelete(row as TreasuryEntry)"
                    >
                        <Trash2 class="h-4 w-4" />
                    </button>
                </div>
            </template>
        </DataTable>

        <!-- Totals bar -->
        <div
            class="flex gap-6 rounded-b-xl px-4 py-3 text-sm font-bold text-white"
            style="background: linear-gradient(135deg, #072e63, #0a4fa6)"
        >
            <span
                >إجمالي الوارد: {{ totalIn.toLocaleString('en-US') }} ج.م</span
            >
            <span
                >إجمالي الصادر: {{ totalOut.toLocaleString('en-US') }} ج.م</span
            >
            <span class="mr-auto"
                >الرصيد:
                {{ (totalIn - totalOut).toLocaleString('en-US') }} ج.م</span
            >
        </div>
    </div>

    <!-- Add/Edit Modal -->
    <Modal v-model="showAdd" :title="modalTitle" size="md">
        <form class="space-y-4" @submit.prevent="submit">
            <div class="grid grid-cols-2 gap-4">
                <div v-if="!voucherMode">
                    <label class="mb-1 block text-sm font-medium">النوع</label>
                    <select
                        v-model="form.type"
                        class="w-full rounded-lg border border-hospital-border px-3 py-2 text-sm focus:border-hospital-primary focus:outline-none"
                    >
                        <option value="in">وارد (دخول)</option>
                        <option value="out">صادر (خروج)</option>
                    </select>
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium"
                        >التاريخ</label
                    >
                    <input
                        v-model="form.date"
                        type="date"
                        class="w-full rounded-lg border border-hospital-border px-3 py-2 text-sm focus:border-hospital-primary focus:outline-none"
                    />
                </div>
                <div class="col-span-2">
                    <label class="mb-1 block text-sm font-medium">البيان</label>
                    <input
                        v-model="form.description"
                        type="text"
                        class="w-full rounded-lg border border-hospital-border px-3 py-2 text-sm focus:border-hospital-primary focus:outline-none"
                    />
                    <p
                        v-if="form.errors.description"
                        class="mt-1 text-xs text-hospital-danger"
                    >
                        {{ form.errors.description }}
                    </p>
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium"
                        >المبلغ (ج.م)</label
                    >
                    <input
                        v-model.number="form.amount"
                        type="number"
                        min="0.01"
                        step="0.01"
                        class="w-full rounded-lg border border-hospital-border px-3 py-2 text-sm focus:border-hospital-primary focus:outline-none"
                    />
                    <p
                        v-if="form.errors.amount"
                        class="mt-1 text-xs text-hospital-danger"
                    >
                        {{ form.errors.amount }}
                    </p>
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium">{{
                        beneficiaryLabel
                    }}</label>
                    <input
                        v-model="form.beneficiary"
                        type="text"
                        class="w-full rounded-lg border border-hospital-border px-3 py-2 text-sm focus:border-hospital-primary focus:outline-none"
                    />
                    <p
                        v-if="form.errors.beneficiary"
                        class="mt-1 text-xs text-hospital-danger"
                    >
                        {{ form.errors.beneficiary }}
                    </p>
                </div>
                <div class="col-span-2">
                    <label class="mb-1 block text-sm font-medium">{{
                        accountLabel
                    }}</label>
                    <select
                        v-model="form.account_id"
                        required
                        class="w-full rounded-lg border border-hospital-border px-3 py-2 text-sm focus:border-hospital-primary focus:outline-none"
                    >
                        <option value="" disabled>— اختر الحساب —</option>
                        <option
                            v-for="account in accounts"
                            :key="account.id"
                            :value="account.id"
                        >
                            {{ account.code }} — {{ account.name }}
                        </option>
                    </select>
                    <p class="mt-1 text-xs text-hospital-text-3">
                        {{
                            form.type === 'in'
                                ? 'القيد: من ح/ الخزينة (1010) إلى ح/ الحساب المختار'
                                : 'القيد: من ح/ الحساب المختار إلى ح/ الخزينة (1010)'
                        }}
                    </p>
                    <p
                        v-if="form.errors.account_id"
                        class="mt-1 text-xs text-hospital-danger"
                    >
                        {{ form.errors.account_id }}
                    </p>
                </div>
                <div class="col-span-2">
                    <label class="mb-1 block text-sm font-medium"
                        >رقم المرجع (اختياري)</label
                    >
                    <input
                        v-model="form.reference_no"
                        type="text"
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
                    :disabled="form.processing"
                    class="rounded-lg bg-hospital-primary px-4 py-2 text-sm font-medium text-white disabled:opacity-60"
                >
                    {{
                        editingId
                            ? 'حفظ التعديلات'
                            : voucherMode
                              ? 'إصدار الإيصال وطباعته'
                              : 'تسجيل'
                    }}
                </button>
            </div>
        </form>
    </Modal>

    <!-- Delete Confirmation Modal -->
    <Modal
        :model-value="confirmingDeleteId !== null"
        title="تأكيد الحذف"
        size="sm"
        @update:model-value="confirmingDeleteId = null"
    >
        <div class="space-y-4">
            <p class="text-sm text-hospital-text-2">
                هل أنت متأكد من حذف هذه الحركة؟ سيتم تسجيل قيد عكسي بنفس المبلغ
                للحفاظ على أرشيف الحركات — لن يُحذف السجل الأصلي.
            </p>
            <div class="flex justify-end gap-2">
                <button
                    type="button"
                    class="rounded-lg border border-hospital-border px-4 py-2 text-sm hover:bg-hospital-bg"
                    @click="confirmingDeleteId = null"
                >
                    إلغاء
                </button>
                <button
                    type="button"
                    class="rounded-lg bg-hospital-danger px-4 py-2 text-sm font-medium text-white hover:opacity-90"
                    @click="doDelete"
                >
                    تأكيد الحذف
                </button>
            </div>
        </div>
    </Modal>
</template>
