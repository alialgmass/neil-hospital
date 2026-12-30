<script setup lang="ts">
import { useForm } from '@inertiajs/vue3'
import { computed, ref, watch } from 'vue'
import { purchase } from '@/actions/Modules/Inventory/Controllers/StoreController'
import Modal from '@/components/shared/Modal.vue'
import LensPowerGrid from './LensPowerGrid.vue'
import ProductPicker from './ProductPicker.vue'
import type { Option, StoreLookups } from './types'
import { expiryFromMonthYear, formatPower, money, productLabel, today } from './types'

const props = defineProps<{ lookups: StoreLookups; payMethods: Option[] }>()
const open = defineModel<boolean>({ required: true })

interface Line {
    product_id: string
    label: string
    power: number | null
    cylinder: number | null
    axis: number | null
    lot_no: string
    expiry_date: string | null
    qty: number
    unit_cost: number
    sell_price: number | null
}

const form = useForm({
    supplier_id: '',
    supplier_invoice_no: '',
    invoice_date: today(),
    pay_method: 'cash',
    discount: 0,
    notes: '',
    lines: [] as Line[],
})

const productId = ref('')
const grid = ref<Record<string, number>>({})
const qty = ref(1)
const cost = ref<number | null>(null)
const price = ref<number | null>(null)
const lot = ref('')
const expMonth = ref('')
const expYear = ref('')
const cylinder = ref<string>('')
const axis = ref<string>('')

const product = computed(() => props.lookups.products.find((p) => p.id === productId.value))
const isLens = computed(() => !!product.value && !!props.lookups.categories.find((c) => c.id === product.value!.category_id)?.has_powers)
const years = computed(() => Array.from({ length: 9 }, (_, i) => String(new Date().getFullYear() + i)))
const cylinders = computed(() => Array.from({ length: 12 }, (_, i) => -(i + 1) * 0.5))
const subtotal = computed(() => form.lines.reduce((s, l) => s + l.qty * l.unit_cost, 0))
const net = computed(() => Math.max(0, subtotal.value - Number(form.discount || 0)))
const supplierBalance = computed(() => props.lookups.suppliers.find((s) => s.id === form.supplier_id)?.balance)

watch(product, (p) => {
    grid.value = {}
    qty.value = 1
    cost.value = p?.default_cost ?? null
    price.value = p?.default_price ?? null
})

function addLines() {
    if (!product.value) {
        return
    }

    if (cost.value === null || cost.value === undefined || String(cost.value) === '') {
        form.setError('lines', 'اكتب سعر الشراء')

        return
    }

    const base = {
        product_id: product.value.id,
        label: productLabel(product.value, props.lookups.lensTypes),
        cylinder: product.value.is_toric && cylinder.value ? Number(cylinder.value) : null,
        axis: product.value.is_toric && axis.value ? Number(axis.value) : null,
        lot_no: lot.value,
        expiry_date: expiryFromMonthYear(expMonth.value, expYear.value),
        unit_cost: Number(cost.value),
        sell_price: price.value === null || String(price.value) === '' ? null : Number(price.value),
    }

    if (isLens.value) {
        const entries = Object.entries(grid.value)

        if (!entries.length) {
            form.setError('lines', 'اضغط على الباورات الأول')

            return
        }

        entries.forEach(([power, q]) => form.lines.push({ ...base, power: Number(power), qty: q }))
        grid.value = {}
    } else {
        form.lines.push({ ...base, power: null, qty: Number(qty.value) || 1 })
        qty.value = 1
    }

    form.clearErrors('lines')
}

function submit() {
    form.transform((data) => ({ ...data, lines: data.lines.map((line) => Object.fromEntries(Object.entries(line).filter(([k]) => k !== 'label'))) }))
        .submit(purchase(), {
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
    <Modal v-model="open" title="🧾 فاتورة شراء" size="xl">
        <div class="grid grid-cols-1 gap-3 md:grid-cols-4">
            <div class="md:col-span-2">
                <label class="form-label">المورد <span class="text-hospital-danger">*</span></label>
                <select v-model="form.supplier_id" class="input-field">
                    <option value="">— اختار المورد —</option>
                    <option v-for="s in lookups.suppliers.filter((s) => s.type !== 'جهة تبادل عدسات')" :key="s.id" :value="s.id">{{ s.name }}</option>
                </select>
                <small v-if="form.supplier_id" class="text-hospital-text-3">رصيد المورد: {{ money(supplierBalance) }} ج</small>
                <p v-if="form.errors.supplier_id" class="text-xs text-hospital-danger">{{ form.errors.supplier_id }}</p>
            </div>
            <div>
                <label class="form-label">رقم فاتورة المورد <span class="text-hospital-text-3">(اختياري)</span></label>
                <input v-model="form.supplier_invoice_no" class="input-field" />
            </div>
            <div>
                <label class="form-label">تاريخ الفاتورة</label>
                <input v-model="form.invoice_date" type="date" class="input-field" />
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
                :supplier-id="form.supplier_id"
            />

            <template v-if="product">
                <div v-if="isLens" class="mt-3">
                    <div class="mb-1 text-[13px] font-bold text-hospital-text-2">4 — اضغط على الباور (كل ضغطة = عدسة)</div>
                    <div v-if="product.is_toric" class="mb-2 flex items-center gap-2 text-sm">
                        سلندر
                        <select v-model="cylinder" class="input-field !w-24 !py-1">
                            <option value="">—</option>
                            <option v-for="c in cylinders" :key="c" :value="c">{{ formatPower(c) }}</option>
                        </select>
                        المحور <input v-model="axis" class="input-field !w-20 !py-1" placeholder="90" />
                    </div>
                    <LensPowerGrid v-model="grid" :range="lookups.powerRange" />
                </div>

                <div class="mt-3 flex flex-wrap items-end gap-3">
                    <div v-if="!isLens">
                        <label class="form-label">الكمية</label>
                        <input v-model.number="qty" type="number" min="1" class="input-field !w-24" />
                    </div>
                    <div>
                        <label class="form-label">سعر البيع للوحدة</label>
                        <input v-model.number="price" type="number" min="0" step="0.01" class="input-field !w-32" />
                    </div>
                    <div>
                        <label class="form-label">سعر الشراء للوحدة <span class="text-hospital-danger">*</span></label>
                        <input v-model.number="cost" type="number" min="0" step="0.01" class="input-field !w-32" />
                    </div>
                    <div>
                        <label class="form-label">رقم التشغيلة</label>
                        <input v-model="lot" class="input-field !w-32" />
                    </div>
                    <div>
                        <label class="form-label">تاريخ الانتهاء</label>
                        <div class="flex gap-1">
                            <select v-model="expMonth" class="input-field !w-20">
                                <option value="">شهر</option>
                                <option v-for="m in 12" :key="m" :value="String(m)">{{ String(m).padStart(2, '0') }}</option>
                            </select>
                            <select v-model="expYear" class="input-field !w-24">
                                <option value="">سنة</option>
                                <option v-for="y in years" :key="y" :value="y">{{ y }}</option>
                            </select>
                        </div>
                    </div>
                    <button type="button" class="btn-primary" @click="addLines">⬇ أضف للفاتورة</button>
                </div>
            </template>
            <p v-if="form.errors.lines" class="mt-2 text-sm text-hospital-danger">{{ form.errors.lines }}</p>
        </div>

        <table v-if="form.lines.length" class="mt-4 w-full text-sm">
            <thead class="bg-hospital-bg text-hospital-text-2">
                <tr>
                    <th class="p-2 text-right">الصنف</th>
                    <th class="p-2 text-right">الباور</th>
                    <th class="p-2 text-right">التشغيلة / الصلاحية</th>
                    <th class="p-2 text-right">الكمية</th>
                    <th class="p-2 text-right">سعر الشراء</th>
                    <th class="p-2 text-right">الإجمالي</th>
                    <th />
                </tr>
            </thead>
            <tbody>
                <tr v-for="(line, i) in form.lines" :key="i" class="border-b border-hospital-border">
                    <td class="p-2 font-semibold">{{ line.label }}</td>
                    <td class="p-2 font-mono" dir="ltr">{{ formatPower(line.power) }} <span v-if="line.cylinder">/ {{ formatPower(line.cylinder) }}</span></td>
                    <td class="p-2">{{ line.lot_no || '—' }} / {{ line.expiry_date?.slice(0, 7) || '—' }}</td>
                    <td class="p-2"><input v-model.number="line.qty" type="number" min="1" class="input-field !w-20 !py-1" /></td>
                    <td class="p-2"><input v-model.number="line.unit_cost" type="number" min="0" step="0.01" class="input-field !w-28 !py-1" /></td>
                    <td class="p-2 font-mono">{{ money(line.qty * line.unit_cost) }}</td>
                    <td class="p-2"><button type="button" class="text-hospital-danger" @click="form.lines.splice(i, 1)">✕</button></td>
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
                <label class="form-label mt-3">ملاحظات</label>
                <input v-model="form.notes" class="input-field" />
            </div>
            <div class="grid grid-cols-[auto_150px] items-center gap-2 rounded-xl border border-hospital-border p-3 text-sm">
                <span>إجمالي الأصناف</span><b class="text-left font-mono">{{ money(subtotal) }}</b>
                <span>خصم (مبلغ)</span><input v-model.number="form.discount" type="number" min="0" step="0.01" class="input-field !py-1 text-left" />
                <span class="text-lg font-extrabold">الصافي</span><span class="text-left font-mono text-xl font-extrabold text-hospital-primary">{{ money(net) }}</span>
            </div>
        </div>

        <template #footer>
            <div class="flex w-full items-center gap-2">
                <button type="button" class="btn-primary" :disabled="form.processing || !form.lines.length" @click="submit">✔ حفظ الفاتورة وترحيلها للمخزن والحسابات</button>
                <button type="button" class="btn-secondary" @click="open = false">إلغاء</button>
                <span class="ms-auto text-sm text-hospital-text-2">{{ form.lines.length }} سطر — {{ form.lines.reduce((s, l) => s + l.qty, 0) }} قطعة</span>
            </div>
        </template>
    </Modal>
</template>
