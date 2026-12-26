<script setup lang="ts">
import { useForm } from '@inertiajs/vue3'
import { computed, ref, watch } from 'vue'
import { issue } from '@/actions/Modules/Inventory/Controllers/StoreController'
import Modal from '@/components/shared/Modal.vue'
import LensPowerGrid from './LensPowerGrid.vue'
import ProductPicker from './ProductPicker.vue'
import type { Option, StoreLookups } from './types'
import { formatPower } from './types'
import { useProductLines } from './useProductLines'

const props = defineProps<{
    lookups: StoreLookups
    departments: Option[]
    eyes: Option[]
    doctors: { id: string; name: string }[]
    insuranceCompanies: { id: string; name: string }[]
}>()
const open = defineModel<boolean>({ required: true })

const productId = ref('')
const picked = ref<Record<string, number>>({})
const { lines, powerAvailability } = useProductLines(productId)

const form = useForm({
    item_id: '',
    qty: 1,
    department: '',
    patient_name: '',
    file_no: '',
    eye: '',
    doctor_id: '',
    insurance_company_id: '',
    reason: '',
})

const isLens = computed(() => {
    const product = props.lookups.products.find((p) => p.id === productId.value)

    return !!product && !!props.lookups.categories.find((c) => c.id === product.category_id)?.has_powers
})

const pickedPower = computed(() => Object.keys(picked.value)[0] ?? null)

/** Lots to choose from: all lines for non-lenses, the picked power's lines for lenses. */
const batches = computed(() =>
    isLens.value
        ? lines.value.filter((l) => pickedPower.value !== null && Number(l.power).toFixed(2) === pickedPower.value)
        : lines.value,
)

// The earliest-expiring lot is picked by default (lines arrive sorted that way).
watch(batches, (list) => {
    form.item_id = list[0]?.id ?? ''
})

watch(productId, () => {
    picked.value = {}
    form.qty = 1
})

const selected = computed(() => lines.value.find((l) => l.id === form.item_id))

function submit() {
    form.transform((data) => Object.fromEntries(Object.entries(data).filter(([, v]) => v !== ''))).submit(issue(), {
        preserveScroll: true,
        onSuccess: () => {
            form.reset()
            productId.value = ''
            open.value = false
        },
    })
}
</script>

<template>
    <Modal v-model="open" title="📄 صرف من المخزن" size="xl">
        <ProductPicker
            v-model="productId"
            :categories="lookups.categories"
            :companies="lookups.companies"
            :lens-types="lookups.lensTypes"
            :products="lookups.products"
            :only-ids="lookups.inStockProductIds"
        />

        <div v-if="productId && isLens" class="mt-3">
            <div class="mb-1 text-[13px] font-bold text-hospital-text-2">4 — الباور <span class="font-normal text-hospital-text-3">(بيظهر بس الموجود)</span></div>
            <LensPowerGrid v-model="picked" :range="lookups.powerRange" :available="powerAvailability" single />
        </div>

        <template v-if="batches.length">
            <div class="mb-1 mt-3 text-[13px] font-bold text-hospital-text-2">الدفعة (الأقرب انتهاءً متختارة تلقائياً)</div>
            <div
                v-for="b in batches"
                :key="b.id"
                class="mb-1.5 flex cursor-pointer items-center justify-between rounded-lg border p-2.5"
                :class="form.item_id === b.id ? 'border-hospital-success bg-hospital-success-pale' : 'border-hospital-border'"
                @click="form.item_id = b.id"
            >
                <div>
                    <b>{{ b.name }}</b>
                    <small class="block text-hospital-text-2">
                        تشغيلة: {{ b.lot_no || '—' }} | صلاحية: {{ b.expiry_date?.slice(0, 10) || '—' }}<span v-if="b.location"> | {{ b.location }}</span>
                    </small>
                </div>
                <span class="rounded-full bg-hospital-success-pale px-2 py-0.5 text-xs font-semibold text-hospital-success">متاح {{ Number(b.quantity) }}</span>
            </div>

            <div class="mt-3 grid grid-cols-1 gap-3 md:grid-cols-3">
                <div>
                    <label class="form-label">الكمية <span class="text-hospital-danger">*</span></label>
                    <input v-model.number="form.qty" type="number" min="1" :max="Number(selected?.quantity ?? 1)" class="input-field" />
                    <p v-if="form.errors.items" class="text-xs text-hospital-danger">{{ form.errors.items }}</p>
                </div>
                <div>
                    <label class="form-label">القسم</label>
                    <select v-model="form.department" class="input-field">
                        <option value="">—</option>
                        <option v-for="d in departments" :key="d.value" :value="d.value">{{ d.label }}</option>
                    </select>
                </div>
                <div>
                    <label class="form-label">السبب / ملاحظات</label>
                    <input v-model="form.reason" class="input-field" />
                </div>

                <div class="col-span-full border-b border-dashed border-hospital-border pb-1 font-bold text-hospital-primary">
                    المريض <span class="font-normal text-hospital-text-3">(إجباري للعدسات بس)</span>
                </div>
                <div>
                    <label class="form-label">اسم المريض <span v-if="isLens" class="text-hospital-danger">*</span></label>
                    <input v-model="form.patient_name" class="input-field" />
                    <p v-if="form.errors.patient_name" class="text-xs text-hospital-danger">{{ form.errors.patient_name }}</p>
                </div>
                <div>
                    <label class="form-label">رقم الملف</label>
                    <input v-model="form.file_no" class="input-field" />
                </div>
                <div>
                    <label class="form-label">العين</label>
                    <select v-model="form.eye" class="input-field">
                        <option value="">—</option>
                        <option v-for="e in eyes" :key="e.value" :value="e.value">{{ e.label }}</option>
                    </select>
                </div>
                <div>
                    <label class="form-label">الجراح / الدكتور</label>
                    <select v-model="form.doctor_id" class="input-field">
                        <option value="">—</option>
                        <option v-for="d in doctors" :key="d.id" :value="d.id">{{ d.name }}</option>
                    </select>
                </div>
                <div>
                    <label class="form-label">جهة التعاقد</label>
                    <select v-model="form.insurance_company_id" class="input-field">
                        <option value="">نقدي</option>
                        <option v-for="c in insuranceCompanies" :key="c.id" :value="c.id">{{ c.name }}</option>
                    </select>
                </div>
            </div>
        </template>
        <p v-else-if="productId && isLens && pickedPower" class="mt-3 text-sm text-hospital-text-3">مفيش رصيد للباور {{ formatPower(pickedPower) }}</p>

        <template #footer>
            <button type="button" class="btn-primary" :disabled="form.processing || !form.item_id" @click="submit">تأكيد الصرف</button>
            <button type="button" class="btn-secondary" @click="open = false">إلغاء</button>
        </template>
    </Modal>
</template>
