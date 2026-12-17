<script setup lang="ts">
import { useForm } from '@inertiajs/vue3'
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { searchCustomers, store } from '@/actions/Modules/Inventory/Controllers/ItemSalesInvoiceController'
import Modal from '@/components/shared/Modal.vue'
import LensPowerGrid from './LensPowerGrid.vue'
import ProductPicker from './ProductPicker.vue'
import type { Option, StoreLookups } from './types'
import { formatPower, money, today } from './types'
import { useProductLines } from './useProductLines'

const props = defineProps<{ lookups: StoreLookups; payMethods: Option[]; departments: Option[] }>()
const open = defineModel<boolean>({ required: true })

interface Line {
    item_id: string
    label: string
    power: string | number | null
    lot_no: string | null
    expiry_date: string | null
    available: number
    qty: number
    unit_price: number
}

interface CustomerMatch {
    customer_name: string
    customer_phone: string | null
    file_no: string | null
}

const form = useForm({
    invoice_date: today(),
    customer_name: '',
    customer_phone: '',
    file_no: '',
    department: '',
    pay_method: 'cash',
    discount: 0,
    notes: '',
    items: [] as Line[],
})

// ── Item picking (product → power → lot) ──
const productId = ref('')
const picked = ref<Record<string, number>>({})
const itemId = ref('')
const qty = ref(1)
const price = ref<number | null>(null)
const { lines, powerAvailability } = useProductLines(productId)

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

const selected = computed(() => lines.value.find((l) => l.id === itemId.value))

/** What is still free on the selected lot after the lines already on the invoice. */
const remaining = computed(() => {
    if (!selected.value) {
        return 0
    }

    const used = form.items.filter((l) => l.item_id === selected.value!.id).reduce((s, l) => s + Number(l.qty), 0)

    return Math.max(0, Number(selected.value.quantity) - used)
})

// The earliest-expiring lot is picked by default (lines arrive sorted that way).
watch(batches, (list) => {
    itemId.value = list[0]?.id ?? ''
})

watch(selected, (line) => {
    qty.value = 1
    price.value = line ? Number(line.sell_price) : null
})

watch(productId, () => {
    picked.value = {}
})

function addLine() {
    const line = selected.value

    if (!line) {
        return
    }

    const amount = Number(qty.value) || 0

    if (amount <= 0 || amount > remaining.value) {
        form.setError('items', `الكمية المتاحة من الدفعة دي ${remaining.value}`)

        return
    }

    if (price.value === null || String(price.value) === '') {
        form.setError('items', 'اكتب سعر البيع')

        return
    }

    const existing = form.items.find((l) => l.item_id === line.id && l.unit_price === Number(price.value))

    if (existing) {
        existing.qty += amount
    } else {
        form.items.push({
            item_id: line.id,
            label: line.name,
            power: line.power,
            lot_no: line.lot_no,
            expiry_date: line.expiry_date,
            available: Number(line.quantity),
            qty: amount,
            unit_price: Number(price.value),
        })
    }

    qty.value = 1
    form.clearErrors('items')
}

const subtotal = computed(() => form.items.reduce((s, l) => s + Number(l.qty) * Number(l.unit_price), 0))
const net = computed(() => Math.max(0, subtotal.value - Number(form.discount || 0)))
const pieces = computed(() => form.items.reduce((s, l) => s + Number(l.qty), 0))

function itemError(idx: number): string | undefined {
    const errors = form.errors as Record<string, string>

    return errors[`items.${idx}.item_id`] ?? errors[`items.${idx}.qty`] ?? errors[`items.${idx}.unit_price`]
}

// ── Customer lookup ──
const customerResults = ref<CustomerMatch[]>([])
const customerDropdownOpen = ref(false)
let customerDebounce: ReturnType<typeof setTimeout> | undefined

function onCustomerNameInput(value: string) {
    form.customer_name = value
    clearTimeout(customerDebounce)

    if (!value.trim()) {
        customerResults.value = []
        customerDropdownOpen.value = false

        return
    }

    customerDebounce = setTimeout(async () => {
        try {
            const res = await fetch(searchCustomers({ query: { q: value } }).url, { headers: { Accept: 'application/json' } })
            customerResults.value = res.ok ? await res.json() : []
            customerDropdownOpen.value = customerResults.value.length > 0
        } catch {
            customerResults.value = []
        }
    }, 300)
}

function selectCustomer(customer: CustomerMatch) {
    form.customer_name = customer.customer_name
    form.customer_phone = customer.customer_phone ?? form.customer_phone
    form.file_no = customer.file_no ?? form.file_no
    customerDropdownOpen.value = false
}

function closeCustomerDropdown() {
    setTimeout(() => {
        customerDropdownOpen.value = false
    }, 150)
}

onBeforeUnmount(() => clearTimeout(customerDebounce))

function submit() {
    form.transform((data) => ({
        ...data,
        items: data.items.map((l) => ({ item_id: l.item_id, qty: l.qty, unit_price: l.unit_price })),
    })).submit(store(), {
        onSuccess: () => {
            form.reset()
            productId.value = ''
            open.value = false
        },
    })
}
</script>

<template>
    <Modal v-model="open" title="🛒 فاتورة بيع" size="xl">
        <div class="grid grid-cols-1 gap-3 md:grid-cols-4">
            <div class="relative md:col-span-2">
                <label class="form-label">اسم العميل / المريض <span class="text-hospital-danger">*</span></label>
                <input
                    :value="form.customer_name"
                    class="input-field"
                    placeholder="ابحث بالاسم..."
                    autocomplete="off"
                    @input="onCustomerNameInput(($event.target as HTMLInputElement).value)"
                    @focus="customerDropdownOpen = customerResults.length > 0"
                    @blur="closeCustomerDropdown"
                />
                <p v-if="form.errors.customer_name" class="text-xs text-hospital-danger">{{ form.errors.customer_name }}</p>
                <ul v-if="customerDropdownOpen" class="absolute z-20 mt-1 max-h-56 w-full overflow-auto rounded-lg border border-hospital-border bg-white shadow-lg">
                    <li
                        v-for="(customer, idx) in customerResults"
                        :key="`${customer.file_no ?? ''}-${idx}`"
                        class="cursor-pointer px-3 py-2 text-xs hover:bg-hospital-bg"
                        @mousedown.prevent="selectCustomer(customer)"
                    >
                        <div class="flex items-center justify-between">
                            <span class="font-medium">{{ customer.customer_name }}</span>
                            <span v-if="customer.file_no" class="font-mono text-hospital-text-3">{{ customer.file_no }}</span>
                        </div>
                        <div v-if="customer.customer_phone" class="mt-0.5 text-hospital-text-3">{{ customer.customer_phone }}</div>
                    </li>
                </ul>
            </div>
            <div>
                <label class="form-label">رقم الملف</label>
                <input v-model="form.file_no" class="input-field" />
            </div>
            <div>
                <label class="form-label">تاريخ الفاتورة</label>
                <input v-model="form.invoice_date" type="date" class="input-field" />
                <p v-if="form.errors.invoice_date" class="text-xs text-hospital-danger">{{ form.errors.invoice_date }}</p>
            </div>
            <div class="md:col-span-2">
                <label class="form-label">التليفون</label>
                <input v-model="form.customer_phone" class="input-field" />
            </div>
            <div class="md:col-span-2">
                <label class="form-label">القسم</label>
                <select v-model="form.department" class="input-field">
                    <option value="">— بدون —</option>
                    <option v-for="d in departments" :key="d.value" :value="d.value">{{ d.label }}</option>
                </select>
            </div>
        </div>

        <div class="mt-4 rounded-xl border-[1.5px] border-hospital-primary-pale bg-[#fbfcff] p-3">
            <h5 class="mb-2 font-bold text-hospital-primary">➕ إضافة صنف للفاتورة</h5>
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
                    :class="itemId === b.id ? 'border-hospital-success bg-hospital-success-pale' : 'border-hospital-border'"
                    @click="itemId = b.id"
                >
                    <div>
                        <b>{{ b.name }}</b>
                        <small class="block text-hospital-text-2">
                            تشغيلة: {{ b.lot_no || '—' }} | صلاحية: {{ b.expiry_date?.slice(0, 10) || '—' }}<span v-if="b.location"> | {{ b.location }}</span>
                        </small>
                    </div>
                    <span class="rounded-full bg-hospital-success-pale px-2 py-0.5 text-xs font-semibold text-hospital-success">متاح {{ Number(b.quantity) }}</span>
                </div>

                <div class="mt-3 flex flex-wrap items-end gap-3">
                    <div>
                        <label class="form-label">الكمية</label>
                        <input v-model.number="qty" type="number" min="1" :max="remaining" class="input-field !w-24" />
                    </div>
                    <div>
                        <label class="form-label">سعر البيع للوحدة <span class="text-hospital-danger">*</span></label>
                        <input v-model.number="price" type="number" min="0" step="0.01" class="input-field !w-32" />
                    </div>
                    <button type="button" class="btn-primary" :disabled="!selected || remaining <= 0" @click="addLine">⬇ أضف للفاتورة</button>
                    <small class="text-hospital-text-3">باقي من الدفعة: {{ remaining }}</small>
                </div>
            </template>
            <p v-else-if="productId && isLens && pickedPower" class="mt-3 text-sm text-hospital-text-3">مفيش رصيد للباور {{ formatPower(pickedPower) }}</p>
            <p v-if="form.errors.items" class="mt-2 text-sm text-hospital-danger">{{ form.errors.items }}</p>
        </div>

        <table v-if="form.items.length" class="mt-4 w-full text-sm">
            <thead class="bg-hospital-bg text-hospital-text-2">
                <tr>
                    <th class="p-2 text-right">الصنف</th>
                    <th class="p-2 text-right">الباور</th>
                    <th class="p-2 text-right">التشغيلة / الصلاحية</th>
                    <th class="p-2 text-right">الكمية</th>
                    <th class="p-2 text-right">سعر البيع</th>
                    <th class="p-2 text-right">الإجمالي</th>
                    <th />
                </tr>
            </thead>
            <tbody>
                <tr v-for="(line, i) in form.items" :key="i" class="border-b border-hospital-border align-top">
                    <td class="p-2 font-semibold">
                        {{ line.label }}
                        <p v-if="itemError(i)" class="text-xs font-normal text-hospital-danger">{{ itemError(i) }}</p>
                    </td>
                    <td class="p-2 font-mono" dir="ltr">{{ formatPower(line.power) }}</td>
                    <td class="p-2">{{ line.lot_no || '—' }} / {{ line.expiry_date?.slice(0, 7) || '—' }}</td>
                    <td class="p-2"><input v-model.number="line.qty" type="number" min="1" :max="line.available" class="input-field !w-20 !py-1" /></td>
                    <td class="p-2"><input v-model.number="line.unit_price" type="number" min="0" step="0.01" class="input-field !w-28 !py-1" /></td>
                    <td class="p-2 font-mono">{{ money(line.qty * line.unit_price) }}</td>
                    <td class="p-2"><button type="button" class="text-hospital-danger" @click="form.items.splice(i, 1)">✕</button></td>
                </tr>
            </tbody>
        </table>

        <div class="mt-4 grid grid-cols-1 gap-4 md:grid-cols-2">
            <div>
                <div class="mb-2 text-[13px] font-bold text-hospital-text-2">طريقة الدفع</div>
                <div class="flex flex-wrap gap-2">
                    <span
                        v-for="m in payMethods"
                        :key="m.value"
                        class="cursor-pointer rounded-xl border-[1.5px] px-4 py-2.5 font-semibold"
                        :class="form.pay_method === m.value ? 'border-hospital-primary bg-hospital-primary text-white' : 'border-hospital-border'"
                        @click="form.pay_method = m.value"
                    >
                        {{ m.label }}
                    </span>
                </div>
                <p v-if="form.errors.pay_method" class="text-xs text-hospital-danger">{{ form.errors.pay_method }}</p>
                <label class="form-label mt-3">ملاحظات</label>
                <input v-model="form.notes" class="input-field" />
            </div>
            <div class="grid grid-cols-[auto_150px] items-center gap-2 rounded-xl border border-hospital-border p-3 text-sm">
                <span>إجمالي الأصناف</span><b class="text-left font-mono">{{ money(subtotal) }}</b>
                <span>خصم (مبلغ)</span><input v-model.number="form.discount" type="number" min="0" step="0.01" class="input-field !py-1 text-left" />
                <p v-if="form.errors.discount" class="col-span-2 text-xs text-hospital-danger">{{ form.errors.discount }}</p>
                <span class="text-lg font-extrabold">الصافي</span><span class="text-left font-mono text-xl font-extrabold text-hospital-primary">{{ money(net) }}</span>
            </div>
        </div>

        <template #footer>
            <div class="flex w-full items-center gap-2">
                <button type="button" class="btn-primary" :disabled="form.processing || !form.items.length" @click="submit">✔ إصدار الفاتورة وخصمها من المخزن</button>
                <button type="button" class="btn-secondary" @click="open = false">إلغاء</button>
                <span class="ms-auto text-sm text-hospital-text-2">{{ form.items.length }} سطر — {{ pieces }} قطعة</span>
            </div>
        </template>
    </Modal>
</template>
