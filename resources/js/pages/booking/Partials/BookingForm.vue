<script setup lang="ts">
import { useForm, usePage } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import { toast } from 'vue-sonner';
import { usePermissions } from '@/composables/usePermissions';
import type { DepartmentOption } from '@/types';
import AnalysisFields from './AnalysisFields.vue';
import BedPicker from './BedPicker.vue';
import BookingSummary from './BookingSummary.vue';
import DepartmentSelector from './DepartmentSelector.vue';
import EyeSideSelector from './EyeSideSelector.vue';
import FormFooter from './FormFooter.vue';
import InvoicePreview from './InvoicePreview.vue';
import PatientFields from './PatientFields.vue';
import PaymentFields from './PaymentFields.vue';
import ServiceSelect from './ServiceSelect.vue';
import StatusSelector from './StatusSelector.vue';

interface Service {
    id: string;
    name: string;
    dept: string;
    price: number;
    one_eye_price: number | null;
    both_eyes_price: number | null;
    ins_price: number;
    ins_one_eye_price: number | null;
    ins_both_eyes_price: number | null;
}

interface Doctor {
    id: string;
    name: string;
    is_active: boolean;
    departments?: string[] | null;
}

interface InsuranceCompany {
    id: string;
    name: string;
    coverage_pct: number;
}

interface PriceListItem {
    service_id: string;
    price: number;
}

interface PriceList {
    id: string;
    name: string;
    ins_company_id: string;
    ins_coverage: number;
    items: PriceListItem[];
}

interface OrBed {
    id: number;
    bed_number: number;
    status: string;
    surgery?: { id: string; status: string } | null;
}

interface OrRoom {
    id: number;
    name: string;
    beds: OrBed[];
}

interface Props {
    services: Service[];
    doctors: Doctor[];
    insuranceCompanies: InsuranceCompany[];
    priceLists?: PriceList[];
    orRooms?: OrRoom[];
    booking?: Record<string, unknown>;
    today?: string;
    submitUrl: string;
    submitMethod?: 'post' | 'put';
}

const props = withDefaults(defineProps<Props>(), {
    booking: undefined,
    today: undefined,
    submitMethod: 'post',
    orRooms: () => [],
    priceLists: () => [],
});

const emit = defineEmits<{
    (e: 'success'): void;
    (e: 'cancel'): void;
}>();

const page = usePage<{ departments?: DepartmentOption[] }>();

/** Current local time as HH:MM — the default visit time of a new booking. */
function currentTime(): string {
    const now = new Date();

    return `${String(now.getHours()).padStart(2, '0')}:${String(now.getMinutes()).padStart(2, '0')}`;
}

const form = useForm({
    patient_name: (props.booking?.patient_name as string) ?? '',
    patient_phone: (props.booking?.patient_phone as string) ?? '',
    patient_address: (props.booking?.patient_address as string) ?? '',
    patient_age: (props.booking?.patient_age as string) ?? '',
    national_id: (props.booking?.national_id as string) ?? '',
    gender: (props.booking?.gender as string) ?? '',
    kinship_degree: (props.booking?.kinship_degree as string) ?? '',
    dept: (props.booking?.dept as string) ?? 'clinic',
    service_id: (props.booking?.service_id as string) ?? '',
    service_name: (props.booking?.service_name as string) ?? '',
    service_ids: (
        (props.booking?.services as { service_id: string }[] | undefined) ?? []
    )
        .map((s) => s.service_id)
        .filter(Boolean),
    doctor_id: (props.booking?.doctor_id as string) ?? '',
    ins_company_id: (props.booking?.ins_company_id as string) ?? '',
    visit_date: (
        (props.booking?.visit_date as string) ??
        props.today ??
        ''
    ).slice(0, 10),
    visit_time: props.booking
        ? ((props.booking.visit_time as string) ?? '').slice(0, 5)
        : currentTime(),
    price: (props.booking?.price as string) ?? '0',
    discount: (props.booking?.discount as string) ?? '0',
    ins_amount: (props.booking?.ins_amount as string) ?? '0',
    paid_amount: (props.booking?.paid_amount as string) ?? '0',
    pay_method: (props.booking?.pay_method as string) ?? 'cash',
    pay_status: (props.booking?.pay_status as string) ?? 'unpaid',
    status: (props.booking?.status as string) ?? 'confirmed',
    visit_note: (props.booking?.visit_note as string) ?? '',
    bed_id: (props.booking?.bed_id as string) ?? '',
    eye_side: (props.booking?.eye_side as string) ?? '',
    analysis_type: (props.booking?.analysis_type as string) ?? '',
    analysis_notes: (props.booking?.analysis_notes as string) ?? '',
    // Set when reception confirms a call-center preliminary booking.
    pre_booking_id: (props.booking?.pre_booking_id as string) ?? '',
});

const isCreating = computed(() => props.submitMethod === 'post');

const showBeds = computed(
    () => form.dept === 'surgery' || form.dept === 'lasik',
);
const showAnalysis = computed(
    () => form.dept === 'surgery' || form.dept === 'lasik',
);
// Eye laterality applies to every clinical department once one is selected.
const showEyeSide = computed(() => !!form.dept);

const deptExtraTitle = computed(() => {
    if (form.dept === 'surgery') {
        return 'بيانات العملية الجراحية';
    }

    if (form.dept === 'lasik') {
        return 'بيانات جلسة الليزك';
    }

    if (form.dept === 'laser') {
        return 'بيانات جلسة الليزر';
    }

    if (form.dept === 'pentacam') {
        return 'بيانات فحص البنتكام';
    }

    return 'بيانات الفحص';
});

const filteredServices = computed(() =>
    props.services.filter((s) => s.dept === form.dept),
);

const isLabs = computed(() => form.dept === 'labs');

function addLabService() {
    form.service_ids = [...form.service_ids, ''];
}
function removeLabService(index: number) {
    form.service_ids = form.service_ids.filter((_, i) => i !== index);
}
function recalcLabsPrice() {
    const total = form.service_ids.reduce((sum, id) => {
        const service = props.services.find((s) => s.id === id);

        return sum + (service ? servicePrice(service) : 0);
    }, 0);

    form.price = String(total);
    form.ins_amount = String(labsInsuranceShare(total));
    form.service_name = form.service_ids
        .map((id) => props.services.find((s) => s.id === id)?.name)
        .filter(Boolean)
        .join('، ');
}

// The insurer's share of a labs booking (same rule as recalcPrice()).
function labsInsuranceShare(total: number): number {
    if (form.pay_method !== 'insurance' || !form.ins_company_id) {
        return 0;
    }

    return insuranceShare(total);
}

// The insurer's share of a price: the company's price-list coverage, falling
// back to its general coverage rate.
function insuranceShare(price: number): number {
    const coverage = Number(
        activePriceList.value?.ins_coverage ??
            props.insuranceCompanies.find((c) => c.id === form.ins_company_id)
                ?.coverage_pct ??
            0,
    );

    return Math.round(((price * coverage) / 100) * 100) / 100;
}

watch(() => form.service_ids, recalcLabsPrice, { deep: true });
watch(isLabs, (labs) => {
    if (labs && form.service_ids.length === 0) {
        form.service_ids = [''];
    }
});

const filteredDoctors = computed(() =>
    props.doctors.filter(
        (d) =>
            !d.departments ||
            d.departments.length === 0 ||
            d.departments.includes(form.dept),
    ),
);

const isInsurance = computed(() => form.pay_method === 'insurance');

// Mirrors BookingPriceResolver::activePriceListFor(): the company's first
// active list by name (the lists arrive ordered by name).
const activePriceList = computed(() =>
    isInsurance.value && form.ins_company_id
        ? props.priceLists?.find(
              (pl) => pl.ins_company_id === form.ins_company_id,
          )
        : undefined,
);

const netAmount = computed(() => {
    const price = Number(form.price) || 0;
    const discount = Number(form.discount) || 0;
    const ins = Number(form.ins_amount) || 0;

    return Math.max(0, price - discount - ins);
});

const selectedServiceName = computed(
    () =>
        props.services.find((s) => s.id === form.service_id)?.name ??
        form.service_name,
);

const selectedDoctorName = computed(
    () => props.doctors.find((d) => d.id === form.doctor_id)?.name ?? '—',
);

const selectedDeptLabel = computed(
    () =>
        (page.props.departments ?? []).find((d) => d.value === form.dept)
            ?.label ?? '—',
);

// Editing an already-paid booking: the typed price is kept by the server and
// the revenue entries + doctor dues are re-synced to the new amounts.
const isEditingPaidBooking = computed(
    () =>
        !isCreating.value &&
        ['paid', 'partial'].includes(
            (props.booking?.pay_status as string) ?? '',
        ),
);

// A fully-paid booking stays fully paid when its price is corrected: the
// collected amount follows the new net due (a refund or an extra collection).
watch(netAmount, (amount) => {
    if (isEditingPaidBooking.value && props.booking?.pay_status === 'paid') {
        form.paid_amount = String(amount);
    }
});

const { can } = usePermissions();
const canViewPrices = computed(() => can('booking.view_prices'));
const canEditPrices = computed(() => can('booking.edit_prices'));

const showInvoicePreview = computed(
    () =>
        canViewPrices.value &&
        (form.pay_status === 'paid' || form.pay_status === 'partial'),
);

function recalcPrice() {
    const service = props.services.find((s) => s.id === form.service_id);

    if (!service) {
        return;
    }

    form.service_name = service.name;

    const price = servicePrice(service);
    form.price = String(price);
    form.ins_amount =
        isInsurance.value && form.ins_company_id && !isUncovered(service)
            ? String(insuranceShare(price))
            : '0';
}

// The company pays nothing of a service its price list does not carry: the
// patient owes all of it (mirrors InsuranceCoverageService::isUncovered()).
function isUncovered(service: Service): boolean {
    return (
        activePriceList.value !== undefined &&
        !activePriceList.value.items.some((i) => i.service_id === service.id)
    );
}

// Mirrors BookingPriceResolver: the insurance price-list price when the
// company's list carries the service (as it stands, for one eye or both),
// otherwise the service's cash / insurance eye price.
function servicePrice(service: Service): number {
    const listPrice = activePriceList.value?.items.find(
        (i) => i.service_id === service.id,
    )?.price;

    if (listPrice != null) {
        return Number(listPrice);
    }

    return eyeSidePrice(service);
}

function eyeSidePrice(service: Service): number {
    return isInsurance.value
        ? insuranceEyeSidePrice(service)
        : cashEyeSidePrice(service);
}

// Mirrors ServicePricingService::resolveEyePrice(). Prices arrive as decimal
// strings, so every one is converted before any arithmetic.
function cashEyeSidePrice(service: Service): number {
    const legacy = service.price != null ? Number(service.price) : null;
    const oneEye =
        service.one_eye_price != null ? Number(service.one_eye_price) : legacy;

    if (form.eye_side === 'OU') {
        if (service.both_eyes_price != null) {
            return Number(service.both_eyes_price);
        }

        return oneEye != null ? oneEye * 2 : 0;
    }

    return oneEye ?? 0;
}

// Mirrors ServicePricingService::resolveInsuranceEyePrice(): without a
// both-eyes price the one-eye price covers both eyes, never doubled.
function insuranceEyeSidePrice(service: Service): number {
    if (form.eye_side === 'OU') {
        const firstSetPrice = [
            service.ins_both_eyes_price,
            service.ins_one_eye_price,
            service.ins_price,
            service.both_eyes_price,
            service.one_eye_price,
            service.price,
        ].find((price) => Number(price) > 0);

        return Number(firstSetPrice ?? 0);
    }

    const legacy =
        Number(service.ins_price) > 0 ? Number(service.ins_price) : null;
    const oneEye =
        service.ins_one_eye_price != null
            ? Number(service.ins_one_eye_price)
            : legacy;

    return oneEye ?? cashEyeSidePrice(service);
}

watch(() => form.service_id, recalcPrice);
watch(
    () => form.eye_side,
    () => {
        if (isLabs.value) {
            recalcLabsPrice();

            return;
        }

        recalcPrice();
    },
);
watch(
    () => form.pay_method,
    () => {
        if (isLabs.value) {
            recalcLabsPrice();
        } else if (form.service_id) {
            recalcPrice();
        }

        if (!isInsurance.value) {
            form.ins_company_id = '';
            form.ins_amount = '0';
        }
    },
);
watch(
    () => form.ins_company_id,
    () => (isLabs.value ? recalcLabsPrice() : recalcPrice()),
);

// A new booking opened prefilled (e.g. from a call-center pre-booking) starts
// with a service already chosen — the watchers above never fire for it, so
// fill the service name, price and labs line items once here.
if (isCreating.value && form.service_id) {
    if (isLabs.value && form.service_ids.length === 0) {
        form.service_ids = [form.service_id];
    } else if (!isLabs.value) {
        recalcPrice();
    }
}

function submit() {
    const method = props.submitMethod === 'put' ? form.put : form.post;
    method.call(form, props.submitUrl, {
        preserveState: true,
        preserveScroll: true,
        onSuccess: () => emit('success'),
        onError: (errors) =>
            toast.error(
                errors.status ?? 'يوجد أخطاء في النموذج، يرجى مراجعتها.',
            ),
    });
}
</script>

<template>
    <form class="flex min-h-0 flex-1 flex-col" @submit.prevent="submit">
        <!-- Fields scroll on their own so the footer below always stays in view. -->
        <div class="min-h-0 flex-1 overflow-y-auto px-6 py-5">
        <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
            <div>
                <PatientFields
                    :model-value="{
                        patient_name: form.patient_name,
                        national_id: form.national_id,
                        patient_phone: form.patient_phone,
                        patient_address: form.patient_address,
                        patient_age: form.patient_age,
                        gender: form.gender,
                        kinship_degree: form.kinship_degree,
                        visit_date: form.visit_date,
                        visit_time: form.visit_time,
                    }"
                    :errors="form.errors"
                    @update:model-value="(v) => Object.assign(form, v)"
                />

                <StatusSelector v-model="form.status" />

                <div class="bk-section">
                    <span class="bk-title bk-title-blue">ملاحظات</span>
                    <textarea
                        v-model="form.visit_note"
                        rows="3"
                        placeholder="أي ملاحظات إضافية على الحجز..."
                        class="bk-input resize-none"
                    />
                </div>
            </div>

            <div>
                <DepartmentSelector
                    v-model="form.dept"
                    :error="form.errors.dept"
                />

                <div v-if="showEyeSide" class="bk-section">
                    <span class="bk-title bk-title-green">{{
                        deptExtraTitle
                    }}</span>
                    <div class="bk-grid-2">
                        <div
                            :class="
                                showBeds && orRooms.length ? 'col-span-2' : ''
                            "
                        >
                            <EyeSideSelector
                                v-model="form.eye_side"
                                :error="form.errors.eye_side"
                            />
                        </div>
                        <div
                            v-if="showBeds"
                            :class="orRooms.length ? 'col-span-2' : ''"
                        >
                            <BedPicker
                                v-model="form.bed_id"
                                :or-rooms="orRooms"
                                :dept="form.dept"
                                :current-surgery-id="
                                    (props.booking?.surgery_id as string) ??
                                    undefined
                                "
                                :error="form.errors.bed_id"
                            />
                        </div>
                        <template v-if="showAnalysis">
                            <AnalysisFields
                                :model-value="{
                                    analysis_type: form.analysis_type,
                                    analysis_notes: form.analysis_notes,
                                }"
                                @update:model-value="
                                    (v) => {
                                        form.analysis_type = v.analysis_type;
                                        form.analysis_notes = v.analysis_notes;
                                    }
                                "
                            />
                        </template>
                    </div>
                </div>

                <ServiceSelect
                    :model-value="{
                        service_id: form.service_id,
                        doctor_id: form.doctor_id,
                    }"
                    :services="filteredServices"
                    :doctors="filteredDoctors"
                    :is-edit-mode="!isCreating"
                    :hide-service="isLabs"
                    :errors="form.errors"
                    @update:model-value="
                        (v) => {
                            form.service_id = v.service_id;
                            form.doctor_id = v.doctor_id;
                        }
                    "
                />

                <div v-if="isLabs" class="bk-section">
                    <span class="bk-title bk-title-teal"
                        >خدمات الفحوصات (يمكن اختيار أكثر من خدمة)</span
                    >
                    <div class="space-y-2">
                        <div
                            v-for="(serviceId, index) in form.service_ids"
                            :key="index"
                            class="flex items-center gap-2"
                        >
                            <select
                                :value="serviceId"
                                class="bk-input flex-1"
                                @change="
                                    form.service_ids[index] = (
                                        $event.target as HTMLSelectElement
                                    ).value
                                "
                            >
                                <option value="">— اختر الخدمة —</option>
                                <option
                                    v-for="svc in filteredServices"
                                    :key="svc.id"
                                    :value="svc.id"
                                >
                                    {{ svc.name }}
                                </option>
                            </select>
                            <button
                                type="button"
                                class="shrink-0 rounded-lg border border-hospital-border px-2 py-2 text-xs text-hospital-danger hover:bg-hospital-danger/10"
                                :disabled="form.service_ids.length <= 1"
                                @click="removeLabService(index)"
                            >
                                حذف
                            </button>
                        </div>
                        <button
                            type="button"
                            class="rounded-lg border border-dashed border-hospital-primary px-3 py-1.5 text-xs font-medium text-hospital-primary hover:bg-hospital-primary/5"
                            @click="addLabService"
                        >
                            + إضافة خدمة
                        </button>
                        <p
                            v-if="form.errors.service_ids"
                            class="mt-1 text-xs text-hospital-danger"
                        >
                            {{ form.errors.service_ids }}
                        </p>
                    </div>
                </div>

                <PaymentFields
                    :model-value="{
                        pay_method: form.pay_method,
                        paid_amount: form.paid_amount,
                        ins_company_id: form.ins_company_id,
                        price: form.price,
                        discount: form.discount,
                        ins_amount: form.ins_amount,
                        pay_status: form.pay_status,
                    }"
                    :insurance-companies="insuranceCompanies"
                    :is-insurance="isInsurance"
                    :net-amount="netAmount"
                    :is-editing-paid-booking="isEditingPaidBooking"
                    :can-view-prices="canViewPrices"
                    :can-edit-prices="canEditPrices"
                    :errors="form.errors"
                    @update:model-value="(v) => Object.assign(form, v)"
                />
                <InvoicePreview
                    v-if="showInvoicePreview"
                    :selected-service-name="selectedServiceName"
                    :price="form.price"
                    :discount="form.discount"
                    :ins-amount="form.ins_amount"
                    :is-insurance="isInsurance"
                    :net-amount="netAmount"
                />

                <BookingSummary
                    :patient-name="form.patient_name"
                    :dept-label="selectedDeptLabel"
                    :service-name="selectedServiceName"
                    :doctor-name="selectedDoctorName"
                    :visit-date="form.visit_date"
                    :visit-time="form.visit_time"
                    :net-amount="netAmount"
                    :show-amount="canViewPrices"
                />

            </div>
        </div>
        </div>

        <FormFooter
            :processing="form.processing"
            :is-edit-mode="!isCreating"
            @cancel="emit('cancel')"
        />
    </form>
</template>

<style scoped>
.bk-section {
    background: var(--color-hospital-surface, #ffffff);
    border: 1px solid var(--color-hospital-border, #dde4ef);
    border-radius: var(--hospital-rl, 14px);
    padding: 18px 20px;
    margin-bottom: 16px;
    box-shadow: var(--hospital-sh, 0 2px 12px rgba(10, 79, 166, 0.08));
}

.bk-title {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 14px;
    font-size: 13px;
    font-weight: 700;
    color: var(--color-hospital-primary-dark, #072e63);
}

.bk-title::before {
    content: '';
    width: 4px;
    height: 14px;
    border-radius: 2px;
    background: var(--color-hospital-accent, #00b5a4);
}

.bk-grid-2 {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 12px 16px;
}

.bk-label {
    display: block;
    font-size: 11px;
    font-weight: 700;
    color: #4a5878;
    margin-bottom: 4px;
}

.bk-input {
    width: 100%;
    padding: 9px 12px;
    border: 1.5px solid #dde4ef;
    border-radius: 8px;
    font-size: 13px;
    font-family: inherit;
    color: #0d1f3c;
    background: #fff;
    direction: rtl;
    transition: all 0.15s ease;
}

.bk-input:focus {
    outline: none;
    border-color: #0a4fa6;
    box-shadow: 0 0 0 3px rgba(10, 79, 166, 0.08);
}
</style>
