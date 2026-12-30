<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { Activity, CalendarClock, CalendarPlus, Check, CheckCircle, List, Package, Pencil, Trash2, X } from 'lucide-vue-next';
import { computed, reactive, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import Badge from '@/components/shared/Badge.vue';
import DataTable from '@/components/shared/DataTable.vue';
import DoctorDelegationPanel from '@/components/shared/DoctorDelegationPanel.vue';
import DoctorDelegationRoleFields from '@/components/shared/DoctorDelegationRoleFields.vue';
import Modal from '@/components/shared/Modal.vue';
import OffBoardCases from '@/components/shared/OffBoardCases.vue';
import SearchableSelect from '@/components/shared/SearchableSelect.vue';
import StatCard from '@/components/shared/StatCard.vue';
import {
    NO_PERMISSION_TITLE,
    usePermissions,
} from '@/composables/usePermissions';
import { useSupplyRows } from '@/composables/useSupplyRows';
import { formatShortDate } from '@/lib/date';
import surgeryRoutes from '@/routes/surgery';
import { delegationAmountError } from '@/utils/delegations';
import { caseService } from '@/utils/surgeryCase';

interface SupplyUsedItem {
    inventory_item_id: string;
    bundle_id?: string | null;
    is_bundle?: boolean;
    name: string;
    qty: number;
    unit_cost: number;
    total: number;
}

interface DelegationRow {
    id: string;
    doctor_id: string;
    doctor: { id: string; name: string } | null;
    role: 'delegate' | 'anesthesia';
    service_id: string | null;
    service_name: string;
    amount: number;
    status: 'pending' | 'settled' | 'void';
}

interface Surgery {
    id: string;
    booking: {
        id: string;
        file_no: string;
        patient_name: string;
        visit_date?: string | null;
        service_id?: string | null;
        service_name?: string | null;
        eye_side?: 'OD' | 'OS' | 'OU' | null;
        pay_method?: string | null;
        ins_company_id?: string | null;
        insurance_company?: { id: string; name: string } | null;
        doctor_delegations?: DelegationRow[];
    };
    procedure: string;
    eye: 'OD' | 'OS' | 'OU' | null;
    anaesthesia: string | null;
    surgeon: { id: string; name: string } | null;
    or_bed_id: number | null;
    bed_no: number | null;
    status: 'scheduled' | 'prep' | 'in_progress' | 'completed' | 'cancelled';
    scheduled_at: string | null;
    supply_total: number;
    supplies_used: SupplyUsedItem[] | null;
    op_report: string | null;
    post_op_notes: string | null;
    complications: string | null;
    pre_op_notes: string | null;
}

interface OrBed {
    id: number;
    bed_number: number;
    status: string;
    surgery?: (Surgery & { dept: string }) | null;
}

interface OrRoom {
    id: number;
    name: string;
    beds: OrBed[];
}

interface Paginator {
    data: Surgery[];
    current_page: number;
    last_page: number;
    total: number;
}

interface BundleItem {
    inventory_item_id: string | null;
    item_name: string;
    qty: number;
    unit_cost: number;
}

interface Bundle {
    id: string;
    name: string;
    price: number;
    dept: string | null;
    items: BundleItem[];
}

const props = defineProps<{
    surgeries: Paginator;
    orRooms: OrRoom[];
    bundles: Bundle[];
    doctors: { id: string; name: string }[];
    anesthesiologists: { id: string; name: string }[];
    delegationServices: {
        id: string;
        name: string;
        default_dr_fee: number | null;
    }[];
    bookings: {
        id: string;
        file_no: string;
        patient_name: string;
        service_id?: string | null;
        service_name?: string | null;
    }[];
    dept: string;
    filters: { status?: string };
    revenue: number;
    prefill?: {
        booking_id: string;
        dept: string;
        eye: string | null;
        service_id: string | null;
    } | null;
}>();

const columns = [
    { key: 'scheduled_at', label: 'الموعد', sortable: true },
    { key: 'file_no', label: 'رقم الملف' },
    { key: 'patient', label: 'المريض' },
    { key: 'procedure', label: 'الإجراء' },
    { key: 'eye', label: 'العين' },
    { key: 'surgeon', label: 'الطبيب' },
    { key: 'bed_no', label: 'السرير' },
    { key: 'status', label: 'الحالة' },
    { key: 'supply_total', label: 'المستلزمات' },
];

const viewMode = ref<'grid' | 'table'>('grid');
const statusFilter = ref(props.filters.status ?? '');

let filterTimeout: ReturnType<typeof setTimeout> | null = null;
watch(statusFilter, () => {
    if (filterTimeout) {
        clearTimeout(filterTimeout);
    }

    filterTimeout = setTimeout(() => applyFilters(), 300);
});

function applyFilters() {
    router.get(
        '/surgery',
        { status: statusFilter.value || undefined },
        { preserveState: true },
    );
}
function goToPage(page: number) {
    router.get(
        '/surgery',
        { status: statusFilter.value || undefined, page },
        { preserveState: true },
    );
}

/* ── Beds grid ── */
const bedMap = computed(() => {
    const map: Record<
        number,
        { room: OrRoom; bed: OrBed; surgery: Surgery | null }
    > = {};
    let counter = 1;
    props.orRooms.forEach((room) => {
        room.beds.forEach((bed) => {
            map[counter++] = { room, bed, surgery: bed.surgery ?? null };
        });
    });

    return map;
});

interface FlatOrBed {
    id: number;
    displayNumber: number;
    surgery?: Surgery | null;
}

const flatOrBeds = computed<FlatOrBed[]>(() => {
    const result: FlatOrBed[] = [];
    let seq = 1;
    props.orRooms.forEach((room) => {
        room.beds.forEach((bed) => {
            result.push({
                id: bed.id,
                displayNumber: seq++,
                surgery: bed.surgery ?? null,
            });
        });
    });

    return result;
});

const totalBeds = computed(() => Object.keys(bedMap.value).length);

/** Same palette as the shared Badge: scheduled = primary, prep = warning, in progress = accent, completed = success. */
const bedBg: Record<string, string> = {
    scheduled: 'var(--p)',
    prep: 'var(--w)',
    in_progress: 'var(--a)',
    completed: 'var(--s)',
    cancelled: '#95A5A6',
};

const statusAr: Record<string, string> = {
    scheduled: 'مجدولة',
    prep: 'تحضير',
    in_progress: 'جارية',
    completed: 'مكتملة',
    cancelled: 'ملغاة',
};

const eyeLabel: Record<string, string> = {
    OD: 'عين يمنى',
    OS: 'عين يسرى',
    OU: 'كلاهما',
};

/* ── Stats ── */
const scheduledCount = computed(
    () => props.surgeries.data.filter((s) => s.status === 'scheduled').length,
);
const inProgressCount = computed(
    () =>
        props.surgeries.data.filter(
            (s) => s.status === 'in_progress' || s.status === 'prep',
        ).length,
);
const completedCount = computed(
    () => props.surgeries.data.filter((s) => s.status === 'completed').length,
);
const supplyTotal = computed(() =>
    props.surgeries.data.reduce((s, b) => s + Number(b.supply_total ?? 0), 0),
);

/** A case is an insurance case when paid by insurance or tied to an insurance company. */
function isInsuranceCase(surgery: Surgery): boolean {
    return (
        surgery.booking?.pay_method === 'insurance' ||
        Boolean(surgery.booking?.ins_company_id)
    );
}

/** The operated eye: the surgery's own value, falling back to the booking's. */
function eyeFor(surgery: Surgery): string | null {
    return surgery.eye ?? surgery.booking?.eye_side ?? null;
}

/** Patient name for the bed-card header — only our own dept's cases carry one. */
function patientFor(surgery: Surgery | null): string | null {
    if (!surgery || surgery.dept !== props.dept) {
        return null;
    }

    return surgery.booking?.patient_name ?? null;
}

const occupiedBedIds = computed(() => {
    const ids: number[] = [];
    props.orRooms.forEach((room) => {
        room.beds.forEach((bed) => {
            if (
                bed.surgery &&
                ['scheduled', 'prep', 'in_progress'].includes(
                    bed.surgery.status,
                )
            ) {
                ids.push(bed.id);
            }
        });
    });

    return ids;
});

/* ── Case overlay ── */
const selectedCase = ref<Surgery | null>(null);
const activeOverlayTab = ref<
    'supplies' | 'report' | 'status' | 'delegation' | 'anesthesia'
>('supplies');

const overlayReportForm = useForm({
    op_report: '',
    post_op_notes: '',
    complications: '',
});

/* ── Delegate / anesthesia doctors ── */
interface DelegationLine {
    doctor_id: string;
    role: 'delegate' | 'anesthesia';
    service_id: string | null;
    service_name: string;
    amount: number;
}

const overlayDelegations = ref<DelegationLine[]>([]);
const settledDelegations = ref<DelegationRow[]>([]);
const savingDelegations = ref(false);

/** Delegation/anesthesia always run on the booking's own service. */
function toBookingService(
    booking:
        | { service_id?: string | null; service_name?: string | null }
        | null
        | undefined,
): { id: string | null; name: string | null } | null {
    return booking
        ? { id: booking.service_id ?? null, name: booking.service_name ?? null }
        : null;
}

const overlayBookingService = computed(() =>
    toBookingService(selectedCase.value?.booking),
);
const scheduleBookingService = computed(() =>
    toBookingService(
        props.bookings.find((b) => b.id === scheduleForm.booking_id),
    ),
);

// The primary doctor can't also be the delegate/anesthetist — filter them out
// of the dropdowns (the backend rejects it too).
const schedulePrimaryDoctorId = computed(
    () =>
        props.bookings.find((b) => b.id === scheduleForm.booking_id)
            ?.doctor_id ?? null,
);

const delegateLines = computed(() =>
    overlayDelegations.value.filter((l) => l.role === 'delegate'),
);
const anesthesiaLines = computed(() =>
    overlayDelegations.value.filter((l) => l.role === 'anesthesia'),
);

function updateOverlayDelegationRole(
    role: 'delegate' | 'anesthesia',
    lines: DelegationLine[],
) {
    overlayDelegations.value = [
        ...overlayDelegations.value.filter((l) => l.role !== role),
        ...lines,
    ];
}

function submitOverlayDelegations() {
    if (!canWrite.value || savingDelegations.value || !selectedCase.value) {
        return;
    }

    const amountError = delegationAmountError(overlayDelegations.value);

    if (amountError) {
        toast.error(amountError);

        return;
    }

    savingDelegations.value = true;

    router.post(
        `/${props.dept}/${selectedCase.value.id}/delegations`,
        { delegations: overlayDelegations.value },
        {
            preserveScroll: true,
            onSuccess: () => toast.success('تم حفظ بيانات التفويض والتخدير'),
            onFinish: () => {
                savingDelegations.value = false;
            },
        },
    );
}

// ── Permissions ──
const { can } = usePermissions();
const canWrite = computed(() => can(`${props.dept}.write`));

// ── Bulk "add supplies" rows ──
const supplyRows = useSupplyRows();
const {
    rows: newSupplyItems,
    total: newSuppliesTotal,
    generalErrors: supplyGeneralErrors,
    rowError: supplyRowError,
    addRow: addNewSupplyRow,
    removeRow: removeNewSupplyRow,
    onSelected: onSupplySelected,
} = supplyRows;
const savingSupplies = ref(false);

// Bundle selection
const newBundlePick = ref('');

interface ExpandedBundleItem extends BundleItem {
    selected: boolean;
}

interface SelectedBundle {
    bundle_id: string;
    name: string;
    price: number;
    selected_items: { inventory_item_id: string; qty: number }[];
    items_label: string;
    bundle_total: number;
}

const expandedBundleItems = ref<ExpandedBundleItem[]>([]);
const expandedBundleId = ref('');
const expandedBundleName = ref('');
const expandedBundlePrice = ref(0);

const selectedBundles = ref<SelectedBundle[]>([]);
const bundlesTotal = computed(() =>
    selectedBundles.value.reduce((s, b) => s + b.bundle_total, 0),
);

watch(newBundlePick, (bundleId) => {
    if (!bundleId) {
        expandedBundleItems.value = [];

        return;
    }

    const bundle = props.bundles.find((b) => b.id === bundleId);

    if (!bundle) {
        return;
    }

    expandedBundleId.value = bundle.id;
    expandedBundleName.value = bundle.name;
    expandedBundlePrice.value = Number(bundle.price);
    expandedBundleItems.value = bundle.items.map((item) => ({
        ...item,
        qty: Number(item.qty),
        unit_cost: Number(item.unit_cost),
        selected: !!item.inventory_item_id,
    }));
});

function confirmAddBundle() {
    const selected = expandedBundleItems.value.filter(
        (i) => i.selected && i.inventory_item_id,
    );

    const bundleTotal = selected.reduce((s, i) => s + i.qty * i.unit_cost, 0);
    selectedBundles.value.push({
        bundle_id: expandedBundleId.value,
        name: expandedBundleName.value,
        price: expandedBundlePrice.value,
        selected_items: selected.map((i) => ({
            inventory_item_id: i.inventory_item_id!,
            qty: i.qty,
        })),
        items_label:
            selected.length === 0
                ? 'بدون أصناف'
                : `${selected.length} ${selected.length === 1 ? 'صنف' : 'أصناف'}`,
        bundle_total: bundleTotal,
    });
    newBundlePick.value = '';
    expandedBundleItems.value = [];
}

function removeBundleFromSelected(idx: number) {
    selectedBundles.value.splice(idx, 1);
}

function openCase(
    surgery: Surgery,
    tab:
        | 'supplies'
        | 'report'
        | 'status'
        | 'delegation'
        | 'anesthesia' = 'supplies',
) {
    if (!canWrite.value) {
        return;
    }

    selectedCase.value = surgery;
    activeOverlayTab.value = tab;
    supplyRows.reset();
    newBundlePick.value = '';
    expandedBundleItems.value = [];
    selectedBundles.value = [];
    overlayReportForm.op_report = surgery.op_report ?? '';
    overlayReportForm.post_op_notes = surgery.post_op_notes ?? '';
    overlayReportForm.complications = surgery.complications ?? '';

    const allDelegations = surgery.booking.doctor_delegations ?? [];
    overlayDelegations.value = allDelegations
        .filter((d) => d.status === 'pending')
        .map((d) => ({
            doctor_id: d.doctor_id,
            role: d.role,
            service_id: d.service_id,
            service_name: d.service_name,
            amount: Number(d.amount),
        }));
    settledDelegations.value = allDelegations.filter(
        (d) => d.status === 'settled',
    );
}

function closeOverlay() {
    selectedCase.value = null;
}

// ── Edit / delete an already-added supply line ──
const editingSupplyIndex = ref<number | null>(null);
const editSupply = reactive({ qty: 0, unit_cost: 0 });
const supplyLineBusy = ref(false);

function supplyLineRef(line: SupplyUsedItem): string {
    return line.is_bundle ? (line.bundle_id ?? '') : line.inventory_item_id;
}

function supplyLineUrl(index: number): string {
    return `${surgeryRoutes.supplies(selectedCase.value!.id).url}/${index}`;
}

function applySupplyFlash(page: {
    props: {
        flash?: {
            surgery?: {
                supplies_used: SupplyUsedItem[];
                supply_total: number | string;
            };
        };
    };
}) {
    const flash = page.props.flash?.surgery;

    if (flash && selectedCase.value) {
        selectedCase.value.supplies_used = flash.supplies_used;
        selectedCase.value.supply_total = Number(flash.supply_total);
    }
}

function startEditSupply(index: number, line: SupplyUsedItem) {
    editingSupplyIndex.value = index;
    editSupply.qty = Number(line.qty);
    editSupply.unit_cost = Number(line.unit_cost);
}

function saveSupplyLine(index: number, line: SupplyUsedItem) {
    if (!canWrite.value || supplyLineBusy.value) {
        return;
    }

    supplyLineBusy.value = true;
    router.put(
        supplyLineUrl(index),
        {
            line_ref: supplyLineRef(line),
            qty: editSupply.qty,
            unit_cost: editSupply.unit_cost,
        },
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: (page) => {
                applySupplyFlash(page as never);
                editingSupplyIndex.value = null;
                toast.success('تم تعديل المستلزم');
            },
            onError: (errors) =>
                toast.error(Object.values(errors)[0] ?? 'تعذر تعديل المستلزم'),
            onFinish: () => {
                supplyLineBusy.value = false;
            },
        },
    );
}

function deleteSupplyLine(index: number, line: SupplyUsedItem) {
    if (!canWrite.value || supplyLineBusy.value) {
        return;
    }

    const message = line.is_bundle
        ? `حذف البند "${line.name}"؟ سيتم إرجاع أصنافه للمخزن وعكس قيوده.`
        : `حذف "${line.name}" من مستلزمات الحالة؟`;

    if (!window.confirm(message)) {
        return;
    }

    supplyLineBusy.value = true;
    router.delete(supplyLineUrl(index), {
        data: { line_ref: supplyLineRef(line) },
        preserveScroll: true,
        preserveState: true,
        onSuccess: (page) => {
            applySupplyFlash(page as never);
            editingSupplyIndex.value = null;
            toast.success('تم حذف المستلزم');
        },
        onError: (errors) =>
            toast.error(Object.values(errors)[0] ?? 'تعذر حذف المستلزم'),
        onFinish: () => {
            supplyLineBusy.value = false;
        },
    });
}

function resetSupplyForm() {
    supplyRows.reset();
    selectedBundles.value = [];
    newBundlePick.value = '';
    expandedBundleItems.value = [];
}

function submitOverlaySupplies() {
    if (!canWrite.value || savingSupplies.value) {
        return;
    }

    const existing = (selectedCase.value!.supplies_used ??
        []) as SupplyUsedItem[];
    const submittedRows = [...supplyRows.pendingRows.value];
    const adding = supplyRows.payload(submittedRows);

    if (adding.length === 0 && selectedBundles.value.length === 0) {
        toast.error('يرجى إضافة صنف أو بند واحد على الأقل');

        return;
    }

    if (!supplyRows.validate()) {
        toast.error('راجع الأخطاء في الأصناف المحددة');

        return;
    }

    const newTotal = newSuppliesTotal.value + bundlesTotal.value;
    const optimisticSupplies = [...existing, ...adding];
    const addedCount = adding.length + selectedBundles.value.length;

    savingSupplies.value = true;

    router.post(
        surgeryRoutes.supplies(selectedCase.value!.id).url,
        {
            surgery_id: selectedCase.value!.id,
            items: adding,
            bundles: selectedBundles.value.map((b) => ({
                bundle_id: b.bundle_id,
                qty: 1,
                selected_items: b.selected_items,
            })),
        },
        {
            onSuccess: (page) => {
                if (page.props.flash?.surgery) {
                    selectedCase.value!.supplies_used =
                        page.props.flash.surgery.supplies_used;
                    selectedCase.value!.supply_total =
                        page.props.flash.surgery.supply_total;
                } else {
                    selectedCase.value!.supplies_used = optimisticSupplies;
                    selectedCase.value!.supply_total = (
                        parseFloat(String(selectedCase.value!.supply_total)) +
                        newTotal
                    ).toFixed(2);
                }

                resetSupplyForm();
                toast.success(`تم تسجيل ${addedCount} من المستلزمات بنجاح`);
            },
            onError: (errors) => {
                selectedCase.value!.supplies_used = existing;
                supplyRows.applyServerErrors(errors, submittedRows);
                toast.error(
                    Object.values(errors)[0] ??
                        'فشل في حفظ المستلزمات. حاول مرة أخرى.',
                );
            },
            onFinish: () => {
                savingSupplies.value = false;
            },
        },
    );
}

function submitOverlayReport() {
    if (!canWrite.value) {
        return;
    }

    overlayReportForm.post(`/surgery/${selectedCase.value!.id}/report`, {
        onSuccess: () => toast.success('تم حفظ التقرير بنجاح'),
    });
}

/* ── Status update ── */
const nextStatuses = computed(() => {
    const c = selectedCase.value?.status;
    const map: Record<
        string,
        { value: string; label: string; color: string }[]
    > = {
        scheduled: [
            { value: 'prep', label: 'بدء التحضير', color: 'var(--w)' },
            { value: 'cancelled', label: 'إلغاء', color: '#95A5A6' },
        ],
        prep: [
            { value: 'in_progress', label: 'بدء العملية', color: 'var(--a)' },
            { value: 'cancelled', label: 'إلغاء', color: '#95A5A6' },
        ],
        in_progress: [
            { value: 'completed', label: 'اكتمال العملية ✓', color: 'var(--s)' },
            { value: 'cancelled', label: 'إلغاء', color: '#95A5A6' },
        ],
    };

    return c ? (map[c] ?? []) : [];
});

function updateStatus(newStatus: string) {
    if (!canWrite.value) {
        return;
    }

    router.patch(
        `/surgery/${selectedCase.value!.id}/status`,
        { status: newStatus },
        {
            onSuccess: () => {
                if (selectedCase.value) {
                    selectedCase.value.status = newStatus as Surgery['status'];
                }

                toast.success('تم تحديث حالة العملية');
            },
            onError: (errors) =>
                toast.error(Object.values(errors)[0] ?? 'تعذر تحديث الحالة'),
        },
    );
}

/* ── Schedule modal ── */
const showSchedule = ref(false);
const scheduleForm = useForm({
    booking_id: '',
    dept: 'surgery',
    or_bed_id: null as number | null,
    surgeon_id: '',
    eye: '',
    procedure: '',
    anaesthesia: '',
    pre_op_notes: '',
    scheduled_at: '',
    delegations: [] as {
        doctor_id: string;
        role: 'delegate' | 'anesthesia';
        service_id: string | null;
        service_name: string;
        amount: number;
    }[],
});

function selectOrBed(bedId: number) {
    if (occupiedBedIds.value.includes(bedId)) {
        return;
    }

    scheduleForm.or_bed_id = scheduleForm.or_bed_id === bedId ? null : bedId;
}

function getBedLabel(bedId: number): string {
    const found = flatOrBeds.value.find((b) => b.id === bedId);

    return found ? `سرير ${found.displayNumber}` : '';
}

function submitSchedule() {
    if (!canWrite.value) {
        return;
    }

    const amountError = delegationAmountError(scheduleForm.delegations);

    if (amountError) {
        toast.error(amountError);

        return;
    }

    scheduleForm.post('/surgery', {
        onSuccess: () => {
            showSchedule.value = false;
            scheduleForm.reset();
            toast.success('تم جدولة العملية بنجاح');
        },
    });
}

// Arrived from the medical-record "تحويل" action — open the schedule modal
// pre-filled, still reviewable/editable before saving.
if (props.prefill) {
    scheduleForm.booking_id = props.prefill.booking_id;
    scheduleForm.dept = props.prefill.dept;

    if (props.prefill.eye) {
        scheduleForm.eye = props.prefill.eye;
    }

    showSchedule.value = true;
}
</script>

<template>
    <Head title="قسم العمليات" />

    <!-- ── Header ── -->
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div>
            <h2 class="text-base font-bold text-hospital-text">
                غرف الإقامة — قسم العمليات ({{ totalBeds }} سرير)
            </h2>
            <div
                class="mt-1.5 flex flex-wrap items-center gap-3 text-xs text-hospital-text-2"
            >
                <span class="flex items-center gap-1.5"
                    ><span class="h-3 w-3 rounded-sm bg-hospital-primary"></span
                    >مجدولة</span
                >
                <span class="flex items-center gap-1.5"
                    ><span class="h-3 w-3 rounded-sm bg-hospital-warning"></span
                    >تحضير</span
                >
                <span class="flex items-center gap-1.5"
                    ><span class="h-3 w-3 rounded-sm bg-hospital-accent"></span
                    >جارية</span
                >
                <span class="flex items-center gap-1.5"
                    ><span class="h-3 w-3 rounded-sm bg-hospital-success"></span
                    >مكتملة</span
                >
                <span class="flex items-center gap-1.5"
                    ><span class="h-3 w-3 rounded-sm bg-gray-300"></span
                    >فارغة</span
                >
            </div>
        </div>
        <div class="flex items-center gap-2">
            <div
                class="flex items-center gap-0.5 rounded-lg border border-hospital-border bg-white p-1"
            >
                <button
                    class="rounded p-1.5 transition-colors"
                    :class="
                        viewMode === 'grid'
                            ? 'bg-hospital-primary text-white'
                            : 'text-gray-400 hover:text-gray-600'
                    "
                    title="عرض الغرف"
                    @click="viewMode = 'grid'"
                >
                    <svg
                        class="h-4 w-4"
                        fill="currentColor"
                        viewBox="0 0 16 16"
                    >
                        <path
                            d="M1 2.5A1.5 1.5 0 0 1 2.5 1h3A1.5 1.5 0 0 1 7 2.5v3A1.5 1.5 0 0 1 5.5 7h-3A1.5 1.5 0 0 1 1 5.5v-3zm8 0A1.5 1.5 0 0 1 10.5 1h3A1.5 1.5 0 0 1 15 2.5v3A1.5 1.5 0 0 1 13.5 7h-3A1.5 1.5 0 0 1 9 5.5v-3zm-8 8A1.5 1.5 0 0 1 2.5 9h3A1.5 1.5 0 0 1 7 10.5v3A1.5 1.5 0 0 1 5.5 15h-3A1.5 1.5 0 0 1 1 13.5v-3zm8 0A1.5 1.5 0 0 1 10.5 9h3a1.5 1.5 0 0 1 1.5 1.5v3a1.5 1.5 0 0 1-1.5 1.5h-3A1.5 1.5 0 0 1 9 13.5v-3z"
                        />
                    </svg>
                </button>
                <button
                    class="rounded p-1.5 transition-colors"
                    :class="
                        viewMode === 'table'
                            ? 'bg-hospital-primary text-white'
                            : 'text-gray-400 hover:text-gray-600'
                    "
                    title="عرض جدول"
                    @click="viewMode = 'table'"
                >
                    <List class="h-4 w-4" />
                </button>
            </div>
            <select
                v-model="statusFilter"
                class="rounded-lg border border-hospital-border bg-hospital-bg px-3 py-2 text-sm text-hospital-text focus:border-hospital-primary focus:outline-none"
                @change="applyFilters"
            >
                <option value="">جميع الحالات</option>
                <option value="scheduled">مجدولة</option>
                <option value="prep">تحضير</option>
                <option value="in_progress">جارية</option>
                <option value="completed">مكتملة</option>
                <option value="cancelled">ملغاة</option>
            </select>
            <button
                class="flex items-center gap-1.5 rounded-lg bg-hospital-primary px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-hospital-primary/90 disabled:cursor-not-allowed disabled:opacity-50"
                :disabled="!canWrite"
                :title="canWrite ? undefined : NO_PERMISSION_TITLE"
                @click="canWrite && (showSchedule = true)"
            >
                <CalendarPlus class="h-4 w-4" />
                جدولة عملية
            </button>
        </div>
    </div>

    <!-- ── Stats strip ── -->
    <div class="mb-4 grid grid-cols-2 gap-4 sm:grid-cols-4">
        <StatCard label="مجدولة" :value="scheduledCount" color="primary" :icon="CalendarClock" />
        <StatCard label="جارية / تحضير" :value="inProgressCount" color="warning" :icon="Activity" />
        <StatCard label="مكتملة اليوم" :value="completedCount" color="success" :icon="CheckCircle" />
        <StatCard label="تكلفة المستلزمات" :value="supplyTotal.toLocaleString('en-US')" unit="ج.م" color="accent" :icon="Package" />
    </div>

    <OffBoardCases
        v-if="viewMode === 'grid'"
        :surgeries="surgeries.data"
        :or-rooms="orRooms"
        @open="openCase($event)"
    />

    <!-- ── GRID VIEW (3 cols — matches HTML design) ── -->
    <div
        v-if="viewMode === 'grid'"
        class="grid grid-cols-1 items-start gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4"
    >
        <div
            v-for="(item, idx) in bedMap"
            :key="idx"
            class="bed-card group cursor-pointer"
            :class="{ 'bed-card-free': !item.surgery }"
            :style="
                item.surgery
                    ? {
                          background:
                              item.surgery.dept === dept
                                  ? (bedBg[item.surgery.status] ?? 'var(--p)')
                                  : '#64748B',
                      }
                    : undefined
            "
            @click="
                item.surgery && item.surgery.dept === dept
                    ? openCase(item.surgery)
                    : (showSchedule = true)
            "
        >
            <div class="bed-card-hd">
                <div class="bed-card-hd-main">
                    <span class="shrink-0 text-[13px] font-black whitespace-nowrap">سرير {{ idx }}</span>
                    <span
                        v-if="patientFor(item.surgery)"
                        class="bed-card-service"
                        :title="patientFor(item.surgery) ?? ''"
                        >{{ patientFor(item.surgery) }}</span
                    >
                    <span
                        v-if="item.surgery?.booking?.service_name"
                        class="bed-card-service"
                        :title="item.surgery.booking.service_name"
                        >{{ item.surgery.booking.service_name }}</span
                    >
                </div>
                <span v-if="item.surgery" class="bed-status-badge">
                    {{
                        item.surgery.dept === dept
                            ? statusAr[item.surgery.status]
                            : 'قسم آخر'
                    }}
                </span>
            </div>
            <div
                v-if="item.surgery && item.surgery.dept === dept"
                class="bed-card-body"
            >
                <p class="mb-1 text-[14px] leading-tight font-extrabold">
                    {{ item.surgery.booking?.patient_name ?? '—' }}
                </p>
                <p class="bed-info-row">
                    <span>العملية:</span
                    ><strong>{{ caseService(item.surgery) ?? '—' }}</strong>
                </p>
                <p class="bed-info-row">
                    <span>الطبيب:</span
                    ><strong>{{ item.surgery.surgeon?.name ?? '—' }}</strong>
                </p>
                <p v-if="eyeFor(item.surgery)" class="bed-info-row">
                    <span>العين:</span
                    ><strong>{{
                        eyeLabel[eyeFor(item.surgery)!] ?? eyeFor(item.surgery)
                    }}</strong>
                </p>
                <p class="bed-info-row">
                    <span>الدفع:</span
                    ><strong>{{
                        isInsuranceCase(item.surgery) ? 'تأمين' : 'كاش'
                    }}</strong>
                </p>
                <p
                    v-if="
                        isInsuranceCase(item.surgery) &&
                        item.surgery.booking?.insurance_company
                    "
                    class="bed-info-row"
                >
                    <span>الشركة:</span
                    ><strong>{{
                        item.surgery.booking.insurance_company.name
                    }}</strong>
                </p>
                <p
                    v-if="
                        item.surgery.scheduled_at ||
                        item.surgery.booking?.visit_date
                    "
                    class="bed-info-row"
                >
                    <span>التاريخ:</span
                    ><strong>{{
                        formatShortDate(
                            item.surgery.scheduled_at ??
                                item.surgery.booking?.visit_date,
                        )
                    }}</strong>
                </p>
                <p v-if="item.surgery.scheduled_at" class="bed-info-row">
                    <span>الموعد:</span
                    ><strong>{{
                        item.surgery.scheduled_at.slice(0, 16).replace('T', ' ')
                    }}</strong>
                </p>
                <div class="mt-2 flex gap-1.5" @click.stop>
                    <button
                        class="bed-action-btn"
                        :disabled="!canWrite"
                        :title="
                            canWrite ? 'إضافة مستلزمات' : NO_PERMISSION_TITLE
                        "
                        @click="openCase(item.surgery!, 'supplies')"
                    >
                        💊 مستلزمات
                    </button>
                    <button
                        class="bed-action-btn"
                        :disabled="!canWrite"
                        :title="canWrite ? undefined : NO_PERMISSION_TITLE"
                        @click="openCase(item.surgery!, 'report')"
                    >
                        📋 تقرير
                    </button>
                    <button
                        class="bed-action-btn"
                        :disabled="!canWrite"
                        :title="canWrite ? undefined : NO_PERMISSION_TITLE"
                        @click="openCase(item.surgery!, 'status')"
                    >
                        ⚡ حالة
                    </button>
                </div>
            </div>
            <div
                v-else-if="item.surgery && item.surgery.dept !== dept"
                class="bed-card-empty"
            >
                <div class="text-2xl">🔒</div>
                <p class="mt-1 text-[11px] font-semibold opacity-90">
                    مشغول بقسم آخر
                </p>
            </div>

            <div v-else class="bed-card-empty">
                <div class="text-2xl">🛏️</div>
                <p class="mt-1 text-[11px] text-hospital-text-3">غرفة فارغة</p>
                <div class="bed-free-action">+ جدولة عملية</div>
            </div>
        </div>
    </div>

    <!-- ── TABLE VIEW ── -->
    <DataTable
        v-else
        :columns="columns"
        :rows="surgeries.data"
        :current-page="surgeries.current_page"
        :last-page="surgeries.last_page"
        :total="surgeries.total"
        empty-text="لا توجد عمليات مسجلة"
        @page="goToPage"
    >
        <template #cell-scheduled_at="{ value }">
            {{ value ? (value as string).replace('T', ' ').slice(0, 16) : '—' }}
        </template>
        <template #cell-file_no="{ row }">{{
            (row as Surgery).booking?.file_no ?? '—'
        }}</template>
        <template #cell-patient="{ row }">{{
            (row as Surgery).booking?.patient_name ?? '—'
        }}</template>
        <template #cell-procedure="{ row }">{{
            caseService(row as Surgery) ?? '—'
        }}</template>
        <template #cell-eye="{ row }">{{
            eyeLabel[eyeFor(row as Surgery) ?? ''] ?? '—'
        }}</template>
        <template #cell-surgeon="{ row }">{{
            (row as Surgery).surgeon?.name ?? '—'
        }}</template>
        <template #cell-bed_no="{ value }">
            <span
                v-if="value"
                class="inline-flex h-6 w-6 items-center justify-center rounded bg-hospital-primary-pale text-xs font-bold text-hospital-primary"
                >{{ value }}</span
            >
            <span v-else class="text-hospital-text-2">—</span>
        </template>
        <template #cell-status="{ value }">
            <Badge
                :variant="
                    value as
                        | 'scheduled'
                        | 'prep'
                        | 'in_progress'
                        | 'completed'
                        | 'cancelled'
                "
            />
        </template>
        <template #cell-supply_total="{ value }">
            <span class="font-mono text-sm"
                >{{ Number(value).toLocaleString('en-US') }} ج.م</span
            >
        </template>
        <template #actions="{ row }">
            <div class="flex items-center gap-1">
                <button
                    class="flex items-center gap-1 rounded px-2 py-1.5 text-xs font-medium text-hospital-accent transition-colors hover:bg-hospital-accent/10 disabled:cursor-not-allowed disabled:opacity-40 disabled:hover:bg-transparent"
                    :disabled="!canWrite"
                    :title="canWrite ? 'إضافة مستلزمات' : NO_PERMISSION_TITLE"
                    @click="openCase(row as Surgery, 'supplies')"
                >
                    💊 مستلزمات
                </button>
                <button
                    class="flex items-center gap-1 rounded px-2 py-1.5 text-xs font-medium text-hospital-primary transition-colors hover:bg-hospital-primary-pale disabled:cursor-not-allowed disabled:opacity-40 disabled:hover:bg-transparent"
                    :disabled="!canWrite"
                    :title="canWrite ? undefined : NO_PERMISSION_TITLE"
                    @click="openCase(row as Surgery, 'report')"
                >
                    📋 تقرير
                </button>
            </div>
        </template>
    </DataTable>

    <!-- ═══════════════════════════════════════════════════
         CASE OVERLAY — matches HTML design
    ════════════════════════════════════════════════════ -->
    <div
        v-if="selectedCase"
        class="case-overlay-backdrop"
        @click.self="closeOverlay"
    >
        <div class="case-overlay-panel">
            <!-- ── Sticky header (green) ── -->
            <div class="case-overlay-hdr">
                <div>
                    <div class="text-[16px] font-extrabold">
                        {{ selectedCase.booking?.patient_name ?? '—' }}
                    </div>
                    <div class="text-[12px] opacity-75">
                        {{ caseService(selectedCase) ?? 'عملية' }}
                        <span v-if="selectedCase.bed_no">
                            — سرير {{ selectedCase.bed_no }}</span
                        >
                    </div>
                </div>
                <button class="case-close-btn" @click="closeOverlay">×</button>
            </div>

            <!-- ── Patient summary bar ── -->
            <div class="case-patient-bar">
                <span
                    ><strong>ملف:</strong>
                    {{ selectedCase.booking?.file_no ?? '—' }}</span
                >
                <span
                    ><strong>الطبيب:</strong>
                    {{ selectedCase.surgeon?.name ?? '—' }}</span
                >
                <span
                    ><strong>الحالة:</strong>
                    {{ statusAr[selectedCase.status] }}</span
                >
                <span v-if="selectedCase.eye"
                    ><strong>العين:</strong>
                    {{ eyeLabel[selectedCase.eye!] ?? selectedCase.eye }}</span
                >
                <span v-if="selectedCase.anaesthesia"
                    ><strong>التخدير:</strong>
                    {{ selectedCase.anaesthesia }}</span
                >
                <span
                    v-if="
                        selectedCase.scheduled_at ||
                        selectedCase.booking?.visit_date
                    "
                >
                    <strong>التاريخ:</strong>
                    {{
                        (
                            selectedCase.scheduled_at ??
                            selectedCase.booking?.visit_date ??
                            ''
                        ).slice(0, 10)
                    }}
                </span>
                <span v-if="selectedCase.scheduled_at">
                    <strong>الموعد:</strong>
                    {{
                        selectedCase.scheduled_at.slice(0, 16).replace('T', ' ')
                    }}
                </span>
                <span>
                    <strong>المستلزمات:</strong>
                    {{
                        Number(selectedCase.supply_total).toLocaleString(
                            'ar-EG',
                        )
                    }}
                    ج
                </span>
            </div>

            <!-- ── Tab bar ── -->
            <div class="case-tab-bar">
                <button
                    :class="[
                        'case-tab',
                        activeOverlayTab === 'supplies'
                            ? 'case-tab-active'
                            : '',
                    ]"
                    @click="activeOverlayTab = 'supplies'"
                >
                    مستلزمات العملية
                </button>
                <button
                    :class="[
                        'case-tab',
                        activeOverlayTab === 'report' ? 'case-tab-active' : '',
                    ]"
                    @click="activeOverlayTab = 'report'"
                >
                    تقرير العملية
                </button>
                <button
                    :class="[
                        'case-tab',
                        activeOverlayTab === 'status' ? 'case-tab-active' : '',
                    ]"
                    @click="activeOverlayTab = 'status'"
                >
                    تحديث الحالة
                </button>
                <button
                    :class="[
                        'case-tab',
                        activeOverlayTab === 'delegation'
                            ? 'case-tab-active'
                            : '',
                    ]"
                    @click="activeOverlayTab = 'delegation'"
                >
                    تفويض دكتور
                </button>
                <button
                    :class="[
                        'case-tab',
                        activeOverlayTab === 'anesthesia'
                            ? 'case-tab-active'
                            : '',
                    ]"
                    @click="activeOverlayTab = 'anesthesia'"
                >
                    دكتور التخدير
                </button>
            </div>

            <!-- ── Tab content ── -->
            <div class="case-overlay-body">
                <!-- ===== SUPPLIES TAB ===== -->
                <div v-if="activeOverlayTab === 'supplies'">
                    <!-- Add supply form -->
                    <div class="overlay-card mb-4">
                        <div class="overlay-card-hd">إضافة مستلزمات عملية</div>
                        <div class="p-4">
                            <!-- Bundle picker -->
                            <div
                                v-if="bundles.length"
                                class="mb-4 rounded-lg border border-purple-200 bg-purple-50 p-3"
                            >
                                <div
                                    class="mb-2 text-xs font-semibold tracking-wide text-purple-700 uppercase"
                                >
                                    📦 البنود الجاهزة
                                </div>
                                <select
                                    v-model="newBundlePick"
                                    class="overlay-input text-sm"
                                >
                                    <option value="">
                                        — اختر بنداً لعرض محتوياته —
                                    </option>
                                    <option
                                        v-for="b in bundles"
                                        :key="b.id"
                                        :value="b.id"
                                    >
                                        {{ b.name }}
                                    </option>
                                </select>

                                <!-- Bundle items expansion -->
                                <div
                                    v-if="newBundlePick && expandedBundleId"
                                    class="mt-3 rounded-lg border border-purple-300 bg-white p-3"
                                >
                                    <div
                                        class="mb-2 text-xs font-semibold text-purple-800"
                                    >
                                        اختر المستلزمات المستخدمة من بند:
                                        {{ expandedBundleName }}
                                    </div>
                                    <div class="space-y-1.5">
                                        <div
                                            v-for="(
                                                item, idx
                                            ) in expandedBundleItems"
                                            :key="idx"
                                            class="flex items-center gap-2 rounded border px-3 py-2 text-sm"
                                            :class="
                                                item.selected
                                                    ? 'border-purple-200 bg-purple-50'
                                                    : 'border-gray-100 bg-gray-50'
                                            "
                                        >
                                            <input
                                                v-model="item.selected"
                                                type="checkbox"
                                                class="h-4 w-4 rounded"
                                                :disabled="
                                                    !item.inventory_item_id
                                                "
                                            />
                                            <span
                                                class="flex-1"
                                                :class="
                                                    item.selected
                                                        ? 'font-medium text-gray-900'
                                                        : 'text-gray-400'
                                                "
                                            >
                                                {{ item.item_name }}
                                                <span
                                                    v-if="
                                                        !item.inventory_item_id
                                                    "
                                                    class="text-xs text-gray-400"
                                                    >(غير مرتبط)</span
                                                >
                                            </span>
                                            <input
                                                v-if="
                                                    item.selected &&
                                                    item.inventory_item_id
                                                "
                                                v-model.number="item.qty"
                                                type="number"
                                                min="0.01"
                                                step="0.01"
                                                class="overlay-input w-20 text-center"
                                            />
                                            <span
                                                v-else
                                                class="w-20 text-center text-gray-400"
                                                >{{ item.qty }}</span
                                            >
                                            <span
                                                class="w-28 text-left text-xs text-gray-500"
                                                >{{
                                                    Number(
                                                        item.unit_cost,
                                                    ).toLocaleString('en-US')
                                                }}
                                                ج/وحدة</span
                                            >
                                        </div>
                                    </div>
                                    <div
                                        class="mt-3 flex items-center justify-between border-t border-purple-100 pt-2"
                                    >
                                        <span class="text-xs text-gray-500">
                                            {{
                                                expandedBundleItems.filter(
                                                    (i) =>
                                                        i.selected &&
                                                        i.inventory_item_id,
                                                ).length
                                            }}
                                            أصناف محددة
                                        </span>
                                        <div class="flex gap-2">
                                            <button
                                                type="button"
                                                class="overlay-btn-grey px-3 py-1.5 text-xs"
                                                @click="newBundlePick = ''"
                                            >
                                                إلغاء
                                            </button>
                                            <button
                                                type="button"
                                                class="overlay-btn-green px-3 py-1.5 text-xs"
                                                @click="confirmAddBundle"
                                            >
                                                + إضافة البند
                                            </button>
                                        </div>
                                    </div>
                                </div>

                                <!-- Confirmed bundles -->
                                <div
                                    v-if="selectedBundles.length"
                                    class="mt-2 space-y-1.5"
                                >
                                    <div
                                        v-for="(b, idx) in selectedBundles"
                                        :key="idx"
                                        class="flex items-center gap-2 rounded-md bg-white px-3 py-2 shadow-sm"
                                    >
                                        <span
                                            class="flex-1 text-sm font-medium text-purple-800"
                                            >📦 {{ b.name }}</span
                                        >
                                        <span
                                            class="rounded-full bg-purple-100 px-2 py-0.5 text-xs text-gray-500"
                                            >{{ b.items_label }}</span
                                        >
                                        <span
                                            class="w-24 text-left text-sm font-semibold text-purple-700"
                                        >
                                            {{
                                                Number(
                                                    b.bundle_total,
                                                ).toLocaleString('en-US')
                                            }}
                                            ج
                                        </span>
                                        <button
                                            type="button"
                                            class="text-red-400 hover:text-red-600"
                                            @click="
                                                removeBundleFromSelected(idx)
                                            "
                                        >
                                            ×
                                        </button>
                                    </div>
                                </div>
                            </div>

                            <!-- Individual items -->
                            <div
                                class="mb-1 text-xs font-semibold tracking-wide text-gray-500 uppercase"
                            >
                                أصناف فردية — اختر عدة أصناف ثم احفظها مرة واحدة
                            </div>
                            <div
                                class="mb-1 grid grid-cols-12 gap-2 text-[11px] font-semibold text-gray-400"
                            >
                                <span class="col-span-5">الصنف</span>
                                <span class="col-span-2">الكمية</span>
                                <span class="col-span-2">السعر</span>
                                <span class="col-span-2">الإجمالي</span>
                            </div>
                            <template
                                v-for="(item, idx) in newSupplyItems"
                                :key="item.uid"
                            >
                                <div
                                    class="mb-2 grid grid-cols-12 items-center gap-2"
                                >
                                    <div class="col-span-5">
                                        <SearchableSelect
                                            v-model="item.name"
                                            :endpoint="`/${dept}/items/search`"
                                            placeholder="ابحث عن صنف بالاسم أو الكود..."
                                            @select="
                                                (matched) =>
                                                    onSupplySelected(
                                                        idx,
                                                        matched,
                                                    )
                                            "
                                        />
                                    </div>
                                    <input
                                        v-model.number="item.qty"
                                        type="number"
                                        min="1"
                                        placeholder="الكمية"
                                        class="overlay-input col-span-2"
                                        :class="{
                                            'border-hospital-danger':
                                                supplyRowError(item.uid),
                                        }"
                                    />
                                    <input
                                        v-model.number="item.unit_cost"
                                        type="number"
                                        min="0"
                                        step="0.01"
                                        placeholder="السعر"
                                        class="overlay-input col-span-2"
                                        :class="{
                                            'border-hospital-danger':
                                                supplyRowError(item.uid),
                                        }"
                                    />
                                    <span
                                        class="col-span-2 text-sm font-semibold text-hospital-text tabular-nums"
                                    >
                                        {{
                                            item.inventory_item_id
                                                ? (
                                                      item.qty * item.unit_cost
                                                  ).toLocaleString('en-US')
                                                : '—'
                                        }}
                                    </span>
                                    <button
                                        type="button"
                                        class="col-span-1 flex h-8 w-8 items-center justify-center rounded text-hospital-danger hover:bg-hospital-danger/10"
                                        title="حذف السطر"
                                        @click="removeNewSupplyRow(idx)"
                                    >
                                        ×
                                    </button>
                                </div>
                                <p
                                    v-if="supplyRowError(item.uid)"
                                    class="-mt-1 mb-2 text-xs text-hospital-danger"
                                >
                                    {{ supplyRowError(item.uid) }}
                                </p>
                            </template>
                            <button
                                type="button"
                                class="mt-1 text-sm text-[#1A8C5B] hover:underline"
                                @click="addNewSupplyRow"
                            >
                                + إضافة صنف فردي
                            </button>
                            <p
                                v-for="message in supplyGeneralErrors"
                                :key="message"
                                class="mt-2 text-xs text-hospital-danger"
                            >
                                {{ message }}
                            </p>

                            <!-- Total preview -->
                            <div
                                v-if="newSuppliesTotal + bundlesTotal > 0"
                                class="overlay-total-preview"
                            >
                                الإجمالي المضاف:
                                <strong style="color: #1a8c5b; font-size: 14px">
                                    {{
                                        (
                                            newSuppliesTotal + bundlesTotal
                                        ).toLocaleString('en-US')
                                    }}
                                    ج
                                </strong>
                            </div>
                            <div class="mt-3 flex justify-end gap-2">
                                <button
                                    type="button"
                                    class="overlay-btn-grey"
                                    @click="resetSupplyForm"
                                >
                                    مسح
                                </button>
                                <button
                                    type="button"
                                    class="overlay-btn-green"
                                    :disabled="!canWrite || savingSupplies"
                                    :title="
                                        canWrite
                                            ? undefined
                                            : NO_PERMISSION_TITLE
                                    "
                                    @click="submitOverlaySupplies"
                                >
                                    {{
                                        savingSupplies
                                            ? 'جارٍ الحفظ...'
                                            : 'إضافة الكل ✓'
                                    }}
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- Existing supplies table -->
                    <div class="overlay-card overflow-hidden">
                        <div
                            class="overlay-card-hd-green flex items-center justify-between"
                        >
                            <span>المستلزمات المضافة</span>
                            <span class="text-xs font-normal opacity-80">
                                الإجمالي:
                                {{
                                    Number(
                                        selectedCase.supply_total,
                                    ).toLocaleString('en-US')
                                }}
                                ج
                            </span>
                        </div>
                        <div
                            v-if="
                                selectedCase.supplies_used &&
                                selectedCase.supplies_used.length
                            "
                            class="overflow-x-auto"
                        >
                            <table class="supply-table">
                                <thead>
                                    <tr>
                                        <th>#</th>
                                        <th>الصنف</th>
                                        <th>الكمية</th>
                                        <th>السعر/الوحدة</th>
                                        <th>الإجمالي</th>
                                        <th v-if="canWrite"></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr
                                        v-for="(
                                            s, i
                                        ) in selectedCase.supplies_used"
                                        :key="i"
                                    >
                                        <td>{{ i + 1 }}</td>
                                        <td>
                                            <span
                                                v-if="(s as any).is_bundle"
                                                class="ml-1 inline-block rounded bg-purple-100 px-1.5 py-0.5 text-xs font-medium text-purple-700"
                                                >بند</span
                                            >
                                            {{ s.name || '—' }}
                                        </td>
                                        <template
                                            v-if="editingSupplyIndex === i"
                                        >
                                            <td>
                                                <input
                                                    v-model.number="
                                                        editSupply.qty
                                                    "
                                                    type="number"
                                                    min="0.01"
                                                    step="0.01"
                                                    class="input-field w-20 text-xs"
                                                />
                                            </td>
                                            <td>
                                                <input
                                                    v-model.number="
                                                        editSupply.unit_cost
                                                    "
                                                    type="number"
                                                    min="0"
                                                    step="0.01"
                                                    class="input-field w-24 text-xs"
                                                />
                                            </td>
                                            <td class="font-semibold">
                                                {{
                                                    (
                                                        editSupply.qty *
                                                        editSupply.unit_cost
                                                    ).toLocaleString('en-US')
                                                }}
                                                ج
                                            </td>
                                        </template>
                                        <template v-else>
                                            <td>{{ s.qty }}</td>
                                            <td>
                                                {{
                                                    Number(
                                                        s.unit_cost,
                                                    ).toLocaleString('en-US')
                                                }}
                                                ج
                                            </td>
                                            <td class="font-semibold">
                                                {{
                                                    Number(
                                                        s.total,
                                                    ).toLocaleString('en-US')
                                                }}
                                                ج
                                            </td>
                                        </template>
                                        <td
                                            v-if="canWrite"
                                            class="whitespace-nowrap"
                                        >
                                            <div
                                                v-if="editingSupplyIndex === i"
                                                class="flex items-center gap-2"
                                            >
                                                <button
                                                    type="button"
                                                    class="text-green-600 hover:text-green-700 disabled:opacity-40"
                                                    title="حفظ"
                                                    :disabled="supplyLineBusy"
                                                    @click="
                                                        saveSupplyLine(i, s)
                                                    "
                                                >
                                                    <Check class="h-4 w-4" />
                                                </button>
                                                <button
                                                    type="button"
                                                    class="text-gray-400 hover:text-gray-600"
                                                    title="إلغاء"
                                                    @click="
                                                        editingSupplyIndex =
                                                            null
                                                    "
                                                >
                                                    <X class="h-4 w-4" />
                                                </button>
                                            </div>
                                            <div
                                                v-else
                                                class="flex items-center gap-2"
                                            >
                                                <button
                                                    v-if="!s.is_bundle"
                                                    type="button"
                                                    class="text-blue-600 hover:text-blue-700 disabled:opacity-40"
                                                    title="تعديل"
                                                    :disabled="supplyLineBusy"
                                                    @click="
                                                        startEditSupply(i, s)
                                                    "
                                                >
                                                    <Pencil
                                                        class="h-3.5 w-3.5"
                                                    />
                                                </button>
                                                <button
                                                    type="button"
                                                    class="text-red-500 hover:text-red-600 disabled:opacity-40"
                                                    title="حذف"
                                                    :disabled="supplyLineBusy"
                                                    @click="
                                                        deleteSupplyLine(i, s)
                                                    "
                                                >
                                                    <Trash2
                                                        class="h-3.5 w-3.5"
                                                    />
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                </tbody>
                                <tfoot>
                                    <tr>
                                        <td
                                            colspan="4"
                                            class="text-right font-bold"
                                        >
                                            الإجمالي الكلي
                                        </td>
                                        <td class="font-bold text-[#1A8C5B]">
                                            {{
                                                Number(
                                                    selectedCase.supply_total,
                                                ).toLocaleString('en-US')
                                            }}
                                            ج
                                        </td>
                                        <td v-if="canWrite"></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                        <div
                            v-else
                            class="p-6 text-center text-sm text-hospital-text-2"
                        >
                            لا توجد مستلزمات مسجلة بعد
                        </div>
                    </div>
                </div>

                <!-- ===== REPORT TAB ===== -->
                <div v-if="activeOverlayTab === 'report'">
                    <div class="overlay-card">
                        <div class="overlay-card-hd">تقرير العملية</div>
                        <form
                            class="space-y-4 p-4"
                            @submit.prevent="submitOverlayReport"
                        >
                            <div>
                                <label class="overlay-label"
                                    >تقرير العملية التفصيلي</label
                                >
                                <textarea
                                    v-model="overlayReportForm.op_report"
                                    rows="5"
                                    class="overlay-input"
                                    placeholder="اكتب تقرير العملية هنا..."
                                />
                            </div>
                            <div>
                                <label class="overlay-label"
                                    >ملاحظات ما بعد العملية</label
                                >
                                <textarea
                                    v-model="overlayReportForm.post_op_notes"
                                    rows="3"
                                    class="overlay-input"
                                    placeholder="ملاحظات ما بعد العملية..."
                                />
                            </div>
                            <div>
                                <label class="overlay-label">المضاعفات</label>
                                <textarea
                                    v-model="overlayReportForm.complications"
                                    rows="2"
                                    class="overlay-input"
                                    placeholder="إن وجدت..."
                                />
                            </div>
                            <div
                                class="flex justify-end gap-2 border-t border-hospital-border pt-3"
                            >
                                <button
                                    type="button"
                                    class="overlay-btn-grey"
                                    @click="overlayReportForm.reset()"
                                >
                                    مسح
                                </button>
                                <button
                                    type="submit"
                                    :disabled="
                                        overlayReportForm.processing ||
                                        !canWrite
                                    "
                                    :title="
                                        canWrite
                                            ? undefined
                                            : NO_PERMISSION_TITLE
                                    "
                                    class="overlay-btn-green"
                                >
                                    حفظ التقرير ✓
                                </button>
                            </div>
                        </form>
                    </div>

                    <!-- Show existing report if exists -->
                    <div
                        v-if="selectedCase.op_report"
                        class="overlay-card mt-4"
                    >
                        <div class="overlay-card-hd">التقرير المحفوظ</div>
                        <div class="space-y-3 p-4 text-sm text-hospital-text">
                            <div>
                                <p
                                    class="mb-1 font-semibold text-hospital-text-2"
                                >
                                    تقرير العملية:
                                </p>
                                <p class="whitespace-pre-wrap">
                                    {{ selectedCase.op_report }}
                                </p>
                            </div>
                            <div v-if="selectedCase.post_op_notes">
                                <p
                                    class="mb-1 font-semibold text-hospital-text-2"
                                >
                                    ملاحظات ما بعد العملية:
                                </p>
                                <p class="whitespace-pre-wrap">
                                    {{ selectedCase.post_op_notes }}
                                </p>
                            </div>
                            <div v-if="selectedCase.complications">
                                <p
                                    class="mb-1 font-semibold text-hospital-text-2"
                                >
                                    المضاعفات:
                                </p>
                                <p
                                    class="whitespace-pre-wrap text-hospital-danger"
                                >
                                    {{ selectedCase.complications }}
                                </p>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ===== STATUS TAB ===== -->
                <div v-if="activeOverlayTab === 'status'">
                    <div class="overlay-card">
                        <div class="overlay-card-hd">تحديث حالة العملية</div>
                        <div class="p-5">
                            <!-- Current status -->
                            <div class="mb-5 flex items-center gap-3">
                                <p
                                    class="text-sm font-medium text-hospital-text-2"
                                >
                                    الحالة الحالية:
                                </p>
                                <span
                                    class="rounded-full px-4 py-1 text-sm font-bold text-white"
                                    :style="{
                                        background:
                                            bedBg[selectedCase.status] ??
                                            '#999',
                                    }"
                                >
                                    {{ statusAr[selectedCase.status] }}
                                </span>
                            </div>
                            <!-- Transition buttons -->
                            <div
                                v-if="nextStatuses.length"
                                class="flex flex-wrap gap-3"
                            >
                                <button
                                    v-for="s in nextStatuses"
                                    :key="s.value"
                                    class="rounded-lg px-6 py-2.5 text-sm font-bold text-white transition-opacity hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50"
                                    :style="{ background: s.color }"
                                    :disabled="!canWrite"
                                    :title="
                                        canWrite
                                            ? undefined
                                            : NO_PERMISSION_TITLE
                                    "
                                    @click="updateStatus(s.value)"
                                >
                                    {{ s.label }}
                                </button>
                            </div>
                            <div
                                v-else
                                class="rounded-lg bg-gray-50 p-4 text-center text-sm text-hospital-text-2"
                            >
                                لا توجد تحولات متاحة لهذه الحالة
                            </div>

                            <!-- Pre-op notes display -->
                            <div
                                v-if="selectedCase.pre_op_notes"
                                class="mt-5 rounded-lg bg-hospital-bg p-3 text-sm"
                            >
                                <p
                                    class="mb-1 font-semibold text-hospital-text-2"
                                >
                                    ملاحظات ما قبل العملية:
                                </p>
                                <p
                                    class="whitespace-pre-wrap text-hospital-text"
                                >
                                    {{ selectedCase.pre_op_notes }}
                                </p>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ===== DELEGATION TAB ===== -->
                <div v-if="activeOverlayTab === 'delegation'">
                    <div class="overlay-card mb-4">
                        <div class="overlay-card-hd">تفويض دكتور آخر</div>
                        <div class="p-4">
                            <DoctorDelegationRoleFields
                                :model-value="delegateLines"
                                role="delegate"
                                :doctors="doctors"
                                :anesthesiologists="anesthesiologists"
                                :services="delegationServices"
                                :lock-service="true"
                                :booking-service="overlayBookingService"
                                @update:model-value="
                                    (lines) =>
                                        updateOverlayDelegationRole(
                                            'delegate',
                                            lines,
                                        )
                                "
                            />
                            <ul
                                v-if="
                                    settledDelegations.filter(
                                        (d) => d.role === 'delegate',
                                    ).length
                                "
                                class="mt-4 space-y-1 border-t border-hospital-border pt-3 text-xs text-hospital-text-2"
                            >
                                <li
                                    v-for="d in settledDelegations.filter(
                                        (x) => x.role === 'delegate',
                                    )"
                                    :key="d.id"
                                >
                                    ✓ {{ d.doctor?.name }} —
                                    {{ d.service_name }} —
                                    {{
                                        Number(d.amount).toLocaleString('ar-EG')
                                    }}
                                    ج (تم الدفع)
                                </li>
                            </ul>
                            <div class="mt-4 flex justify-end">
                                <button
                                    type="button"
                                    :disabled="savingDelegations || !canWrite"
                                    class="rounded-lg bg-hospital-primary px-4 py-2 text-sm font-medium text-white hover:bg-hospital-primary/90 disabled:opacity-60"
                                    @click="submitOverlayDelegations"
                                >
                                    حفظ
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ===== ANESTHESIA TAB ===== -->
                <div v-if="activeOverlayTab === 'anesthesia'">
                    <div class="overlay-card mb-4">
                        <div class="overlay-card-hd">دكتور التخدير</div>
                        <div class="p-4">
                            <DoctorDelegationRoleFields
                                :model-value="anesthesiaLines"
                                role="anesthesia"
                                :doctors="doctors"
                                :anesthesiologists="anesthesiologists"
                                :services="delegationServices"
                                :lock-service="true"
                                :booking-service="overlayBookingService"
                                @update:model-value="
                                    (lines) =>
                                        updateOverlayDelegationRole(
                                            'anesthesia',
                                            lines,
                                        )
                                "
                            />
                            <ul
                                v-if="
                                    settledDelegations.filter(
                                        (d) => d.role === 'anesthesia',
                                    ).length
                                "
                                class="mt-4 space-y-1 border-t border-hospital-border pt-3 text-xs text-hospital-text-2"
                            >
                                <li
                                    v-for="d in settledDelegations.filter(
                                        (x) => x.role === 'anesthesia',
                                    )"
                                    :key="d.id"
                                >
                                    ✓ {{ d.doctor?.name }} —
                                    {{ d.service_name }} —
                                    {{
                                        Number(d.amount).toLocaleString('ar-EG')
                                    }}
                                    ج (تم الدفع)
                                </li>
                            </ul>
                            <div class="mt-4 flex justify-end">
                                <button
                                    type="button"
                                    :disabled="savingDelegations || !canWrite"
                                    class="rounded-lg bg-hospital-primary px-4 py-2 text-sm font-medium text-white hover:bg-hospital-primary/90 disabled:opacity-60"
                                    @click="submitOverlayDelegations"
                                >
                                    حفظ
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ── Schedule Modal ── -->
    <Modal v-model="showSchedule" title="جدولة عملية جراحية" size="lg">
        <form class="space-y-4" @submit.prevent="submitSchedule">
            <div class="grid grid-cols-2 gap-4">
                <div class="col-span-2">
                    <label
                        class="mb-1 block text-sm font-medium text-hospital-text"
                        >المريض / الحجز</label
                    >
                    <select
                        v-model="scheduleForm.booking_id"
                        class="dept-input"
                    >
                        <option value="">— اختر المريض —</option>
                        <option v-for="b in bookings" :key="b.id" :value="b.id">
                            {{ b.file_no }} — {{ b.patient_name }} —
                            {{ b.service_name || 'بدون خدمة' }}
                        </option>
                    </select>
                    <p
                        v-if="scheduleForm.errors.booking_id"
                        class="mt-1 text-xs text-hospital-danger"
                    >
                        {{ scheduleForm.errors.booking_id }}
                    </p>
                </div>
                <div>
                    <label
                        class="mb-1 block text-sm font-medium text-hospital-text"
                        >الطبيب الجراح</label
                    >
                    <select
                        v-model="scheduleForm.surgeon_id"
                        class="dept-input"
                    >
                        <option value="">— اختر الطبيب —</option>
                        <option
                            v-for="doc in doctors"
                            :key="doc.id"
                            :value="doc.id"
                        >
                            {{ doc.name }}
                        </option>
                    </select>
                </div>
                <div>
                    <label
                        class="mb-1 block text-sm font-medium text-hospital-text"
                        >العين</label
                    >
                    <select v-model="scheduleForm.eye" class="dept-input">
                        <option value="">—</option>
                        <option value="OD">عين يمنى (OD)</option>
                        <option value="OS">عين يسرى (OS)</option>
                        <option value="OU">كلاهما (OU)</option>
                    </select>
                </div>
                <div>
                    <label
                        class="mb-1 block text-sm font-medium text-hospital-text"
                        >التخدير</label
                    >
                    <select
                        v-model="scheduleForm.anaesthesia"
                        class="dept-input"
                    >
                        <option value="">—</option>
                        <option value="local">موضعي (Local)</option>
                        <option value="topical">سطحي (Topical)</option>
                        <option value="sedation">مهدئ (Sedation)</option>
                        <option value="general">عام (General)</option>
                    </select>
                </div>
                <div class="col-span-2">
                    <label
                        class="mb-1 block text-sm font-medium text-hospital-text"
                        >الإجراء</label
                    >
                    <input
                        v-model="scheduleForm.procedure"
                        type="text"
                        placeholder="اسم الإجراء الجراحي"
                        class="dept-input"
                    />
                </div>
                <div class="col-span-2">
                    <label
                        class="mb-1 block text-sm font-medium text-hospital-text"
                        >موعد العملية</label
                    >
                    <input
                        v-model="scheduleForm.scheduled_at"
                        type="datetime-local"
                        class="dept-input"
                    />
                </div>
            </div>

            <!-- Bed picker -->
            <div class="beds-panel">
                <div class="beds-panel-legend">
                    <span class="beds-legend-dot beds-legend-free" /> فارغ
                    <span class="beds-legend-dot beds-legend-busy" /> مشغول
                    <span class="beds-legend-dot beds-legend-selected" /> محدد
                    <span
                        v-if="scheduleForm.or_bed_id"
                        class="beds-panel-selected ms-auto"
                    >
                        ✓ {{ getBedLabel(scheduleForm.or_bed_id) }}
                    </span>
                </div>
                <div class="beds-row">
                    <button
                        v-for="bed in flatOrBeds"
                        :key="bed.id"
                        type="button"
                        :class="[
                            'or-bed',
                            occupiedBedIds.includes(bed.id)
                                ? 'or-bed-busy'
                                : 'or-bed-free',
                            scheduleForm.or_bed_id === bed.id
                                ? 'or-bed-selected'
                                : '',
                        ]"
                        :title="
                            occupiedBedIds.includes(bed.id)
                                ? `سرير ${bed.displayNumber} مشغول`
                                : `سرير ${bed.displayNumber}`
                        "
                        @click="selectOrBed(bed.id)"
                    >
                        <span class="or-bed-num">{{ bed.displayNumber }}</span>
                        <span
                            v-if="occupiedBedIds.includes(bed.id)"
                            class="or-bed-busy-dot"
                        />
                    </button>
                </div>
            </div>

            <!-- Delegate / anesthesia doctors -->
            <DoctorDelegationPanel
                v-model="scheduleForm.delegations"
                :doctors="doctors"
                :anesthesiologists="anesthesiologists"
                :services="delegationServices"
                :lock-service="true"
                :booking-service="scheduleBookingService"
                :primary-doctor-id="schedulePrimaryDoctorId"
            />

            <div>
                <label class="mb-1 block text-sm font-medium text-hospital-text"
                    >ملاحظات ما قبل العملية</label
                >
                <textarea
                    v-model="scheduleForm.pre_op_notes"
                    rows="3"
                    class="dept-input"
                />
            </div>
            <div class="flex justify-end gap-2 pt-2">
                <button
                    type="button"
                    class="rounded-lg border border-hospital-border px-4 py-2 text-sm hover:bg-hospital-bg"
                    @click="showSchedule = false"
                >
                    إلغاء
                </button>
                <button
                    type="submit"
                    :disabled="scheduleForm.processing || !canWrite"
                    class="rounded-lg bg-hospital-primary px-4 py-2 text-sm font-medium text-white hover:bg-hospital-primary/90 disabled:opacity-60"
                >
                    جدولة
                </button>
            </div>
        </form>
    </Modal>
</template>

<style scoped>
/* ── Stat cards ── */
.stat-card {
    background: var(--color-hospital-surface, #fff);
    border: 1px solid var(--color-hospital-border, #dde4ef);
    border-radius: 10px;
    border-right-width: 4px;
    padding: 12px 14px;
    box-shadow: 0 1px 4px rgba(0, 0, 0, 0.06);
}
.stat-lbl {
    font-size: 10px;
    font-weight: 600;
    color: var(--color-hospital-text-3, #8a96ae);
    margin-bottom: 4px;
}
.stat-val {
    font-size: 22px;
    font-weight: 800;
    color: var(--color-hospital-text, #0d1f3c);
    line-height: 1;
}

/* ── Bed cards (grid view) ── */
.bed-card {
    border-radius: 10px;
    overflow: hidden;
    color: #fff;
    box-shadow: 0 3px 12px rgba(0, 0, 0, 0.18);
    transition:
        transform 0.18s,
        box-shadow 0.18s;
}
.bed-card:hover {
    transform: translateY(-3px);
    box-shadow: 0 8px 20px rgba(0, 0, 0, 0.28);
}
.bed-card-hd {
    background: rgba(0, 0, 0, 0.18);
    padding: 8px 12px;
    display: flex;
    justify-content: space-between;
    align-items: center;
}
.bed-card-hd-main {
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
}
.bed-card-service {
    font-size: 10px;
    background: rgba(255, 255, 255, 0.25);
    padding: 2px 6px;
    border-radius: 8px;
    max-width: 140px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.bed-status-badge {
    font-size: 9px;
    background: rgba(255, 255, 255, 0.25);
    padding: 2px 8px;
    border-radius: 12px;
    flex-shrink: 0;
}
.bed-card-body {
    padding: 10px 12px;
    font-size: 11px;
    line-height: 1.85;
}
.bed-info-row {
    display: flex;
    gap: 4px;
}
.bed-info-row span {
    opacity: 0.75;
}
.bed-action-btn {
    flex: 1;
    padding: 5px 4px;
    background: rgba(255, 255, 255, 0.22);
    color: #fff;
    border: 1px solid rgba(255, 255, 255, 0.45);
    border-radius: 5px;
    cursor: pointer;
    font-size: 10px;
    font-family: inherit;
    transition: background 0.15s;
    white-space: nowrap;
}
.bed-action-btn:hover {
    background: rgba(255, 255, 255, 0.35);
}
.bed-action-btn:disabled {
    cursor: not-allowed;
    opacity: 0.45;
}
.bed-card-empty {
    padding: 20px 12px;
    text-align: center;
}

/* Free bed: light outlined tile with a clear schedule action, so occupied beds stand out. */
.bed-card.bed-card-free {
    background: var(--sf);
    color: var(--t);
    border: 1px dashed var(--br);
    box-shadow: none;
}
.bed-card-free .bed-card-hd {
    background: var(--bg);
    color: var(--t2);
}
.bed-card-free .bed-card-empty {
    padding: 12px;
}
.bed-free-action {
    margin-top: 8px;
    border-radius: 6px;
    padding: 5px 8px;
    font-size: 11px;
    font-weight: 700;
    background: var(--pp);
    color: var(--p);
}

/* ── Case Overlay ── */
.case-overlay-backdrop {
    position: fixed;
    inset: 0;
    background: rgba(0, 0, 0, 0.5);
    z-index: 50;
    overflow-y: auto;
}
.case-overlay-panel {
    background: var(--color-hospital-bg, #f3f6fa);
    min-height: 100vh;
    max-width: 900px;
    margin: 0 auto;
}
.case-overlay-hdr {
    background: #1a8c5b;
    color: #fff;
    padding: 14px 20px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    position: sticky;
    top: 0;
    z-index: 10;
}
.case-close-btn {
    background: rgba(255, 255, 255, 0.2);
    border: none;
    color: #fff;
    border-radius: 50%;
    width: 32px;
    height: 32px;
    font-size: 20px;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    line-height: 1;
    font-family: inherit;
    transition: background 0.15s;
    flex-shrink: 0;
}
.case-close-btn:hover {
    background: rgba(255, 255, 255, 0.35);
}
.case-patient-bar {
    background: #f0faf5;
    border-bottom: 2px solid #1a8c5b;
    padding: 10px 20px;
    display: flex;
    gap: 20px;
    font-size: 12px;
    flex-wrap: wrap;
    color: var(--color-hospital-text, #0d1f3c);
}
.case-tab-bar {
    background: #fff;
    border-bottom: 2px solid var(--color-hospital-border, #dde4ef);
    padding: 0 20px;
    display: flex;
    gap: 2px;
    overflow-x: auto;
}
.case-tab {
    padding: 12px 18px;
    cursor: pointer;
    font-size: 13px;
    font-weight: 600;
    border: none;
    border-bottom: 3px solid transparent;
    color: var(--color-hospital-text-2, #4a5878);
    background: none;
    font-family: inherit;
    white-space: nowrap;
    transition:
        color 0.15s,
        border-color 0.15s;
}
.case-tab:hover {
    color: #1a8c5b;
}
.case-tab-active {
    color: #1a8c5b;
    border-bottom-color: #1a8c5b;
}
.case-overlay-body {
    padding: 20px;
}

/* ── Overlay cards ── */
.overlay-card {
    background: #fff;
    border: 1px solid var(--color-hospital-border, #dde4ef);
    border-radius: 10px;
    overflow: hidden;
}
.overlay-card-hd {
    background: #f0faf5;
    border-bottom: 2px solid #1a8c5b;
    padding: 10px 14px;
    font-size: 13px;
    font-weight: 700;
    color: #1a8c5b;
}
.overlay-card-hd-green {
    background: #1a8c5b;
    padding: 10px 14px;
    font-size: 13px;
    font-weight: 700;
    color: #fff;
}
.overlay-input {
    width: 100%;
    padding: 7px 10px;
    border: 1.5px solid var(--color-hospital-border, #dde4ef);
    border-radius: 7px;
    font-size: 13px;
    font-family: inherit;
    color: var(--color-hospital-text, #0d1f3c);
    background: #fff;
    direction: rtl;
}
.overlay-input:focus {
    outline: none;
    border-color: #1a8c5b;
    box-shadow: 0 0 0 3px rgba(26, 140, 91, 0.12);
}
.overlay-label {
    display: block;
    font-size: 12px;
    font-weight: 600;
    color: var(--color-hospital-text-2, #4a5878);
    margin-bottom: 5px;
}
.overlay-total-preview {
    margin-top: 10px;
    background: #f0faf5;
    border: 1px solid #1a8c5b;
    border-radius: 6px;
    padding: 8px 12px;
    font-size: 12px;
    color: var(--color-hospital-text, #0d1f3c);
}
.overlay-btn-green {
    padding: 8px 20px;
    background: #1a8c5b;
    color: #fff;
    border: none;
    border-radius: 6px;
    cursor: pointer;
    font-size: 13px;
    font-family: inherit;
    font-weight: 600;
    transition: background 0.15s;
}
.overlay-btn-green:hover {
    background: #0f6040;
}
.overlay-btn-green:disabled {
    cursor: not-allowed;
    opacity: 0.5;
}
.overlay-btn-grey {
    padding: 8px 20px;
    background: #95a5a6;
    color: #fff;
    border: none;
    border-radius: 6px;
    cursor: pointer;
    font-size: 13px;
    font-family: inherit;
    transition: background 0.15s;
}
.overlay-btn-grey:hover {
    background: #7f8c8d;
}

/* ── Supplies table ── */
.supply-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 12px;
}
.supply-table th {
    background: #f0faf5;
    padding: 8px 12px;
    text-align: right;
    font-weight: 700;
    color: #1a8c5b;
    border-bottom: 1px solid #1a8c5b30;
}
.supply-table td {
    padding: 8px 12px;
    border-bottom: 1px solid var(--color-hospital-border, #dde4ef);
}
.supply-table tbody tr:hover {
    background: #f9fafb;
}
.supply-table tfoot td {
    background: #f0faf5;
    padding: 8px 12px;
    border-top: 2px solid #1a8c5b30;
}

/* ── Bed picker in modal ── */
.beds-panel {
    background: #f3f6fa;
    border: 1.5px solid #dde4ef;
    border-radius: 10px;
    padding: 12px 14px;
    display: flex;
    flex-direction: column;
    gap: 10px;
}
.beds-panel-legend {
    display: flex;
    align-items: center;
    gap: 10px;
    font-size: 10px;
    font-weight: 600;
    color: #4a5878;
    border-bottom: 1px solid #dde4ef;
    padding-bottom: 8px;
    flex-wrap: wrap;
}
.beds-legend-dot {
    display: inline-block;
    width: 11px;
    height: 11px;
    border-radius: 3px;
    border: 1.5px solid transparent;
}
.beds-legend-free {
    background: #fff;
    border-color: #dde4ef;
}
.beds-legend-busy {
    background: #fff0ee;
    border-color: #e74c3c;
}
.beds-legend-selected {
    background: #27ae60;
    border-color: #27ae60;
}
.beds-panel-selected {
    font-size: 10px;
    font-weight: 700;
    background: #27ae60;
    color: #fff;
    border-radius: 12px;
    padding: 2px 10px;
}
.beds-row {
    display: flex;
    gap: 6px;
    flex-wrap: wrap;
}
.or-bed {
    width: 48px;
    height: 42px;
    border-radius: 8px;
    border: 1.5px solid #dde4ef;
    background: #fff;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    transition: all 0.15s;
    font-family: inherit;
    padding: 0;
    position: relative;
    gap: 3px;
}
.or-bed-num {
    font-size: 14px;
    font-weight: 800;
    color: #0d1f3c;
    line-height: 1;
}
.or-bed-free:hover {
    border-color: #27ae60;
    background: #edfaf3;
    transform: translateY(-2px);
    box-shadow: 0 4px 10px rgba(39, 174, 96, 0.18);
}
.or-bed-free:hover .or-bed-num {
    color: #27ae60;
}
.or-bed-busy {
    background: #fff0ee;
    border-color: #e74c3c;
    cursor: not-allowed;
    opacity: 0.8;
}
.or-bed-busy .or-bed-num {
    color: #e74c3c;
}
.or-bed-busy-dot {
    width: 5px;
    height: 5px;
    border-radius: 50%;
    background: #e74c3c;
}
.or-bed-selected {
    background: #27ae60 !important;
    border-color: #27ae60 !important;
    transform: translateY(-2px);
    box-shadow: 0 4px 12px rgba(39, 174, 96, 0.35);
}
.or-bed-selected .or-bed-num {
    color: #fff !important;
}

/* ── Form inputs (modal) ── */
.dept-input {
    width: 100%;
    padding: 7px 10px;
    border: 1.5px solid var(--color-hospital-border, #dde4ef);
    border-radius: 7px;
    font-size: 13px;
    font-family: inherit;
    color: var(--color-hospital-text, #0d1f3c);
    background: #fff;
    direction: rtl;
}
.dept-input:focus {
    outline: none;
    border-color: var(--color-hospital-primary, #0a4fa6);
    box-shadow: 0 0 0 3px rgba(10, 79, 166, 0.1);
}
</style>
