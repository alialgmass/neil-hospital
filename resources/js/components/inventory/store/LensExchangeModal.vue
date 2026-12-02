<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3'
import { computed, ref, watch } from 'vue'
import { storeExchangeParty } from '@/actions/Modules/Inventory/Controllers/StoreCatalogController'
import { exchange } from '@/actions/Modules/Inventory/Controllers/StoreController'
import Modal from '@/components/shared/Modal.vue'
import LensPowerGrid from './LensPowerGrid.vue'
import ProductPicker from './ProductPicker.vue'
import type { StoreLookups, SupplierLite } from './types'
import { expiryFromMonthYear, formatPower, money, productLabel, today } from './types'
import { useProductLines } from './useProductLines'

const props = defineProps<{ lookups: StoreLookups; parties: SupplierLite[] }>()
const open = defineModel<boolean>({ required: true })

interface OutLine { item_id: string; label: string; qty: number; cost: number }
interface InLine { product_id: string; label: string; power: number; qty: number; unit_cost: number; lot_no: string; expiry_date: string | null }

const form = useForm({ supplier_id: '', exchange_date: today(), notes: '', out: [] as OutLine[], in: [] as InLine[] })
const side = ref<'out' | 'in'>('out')
const productId = ref('')
const grid = ref<Record<string, number>>({})
const inCost = ref<number | null>(null)
const inLot = ref('')
const expMonth = ref('')
const expYear = ref('')
const newParty = ref('')

const { lines, powerAvailability } = useProductLines(productId)

const lensCategoryIds = computed(() => props.lookups.categories.filter((c) => c.has_powers).map((c) => c.id))
const lensCategories = computed(() => props.lookups.categories.filter((c) => c.has_powers))
const lensProducts = computed(() => props.lookups.products.filter((p) => lensCategoryIds.value.includes(p.category_id)))
const product = computed(() => props.lookups.products.find((p) => p.id === productId.value))
const years = computed(() => Array.from({ length: 9 }, (_, i) => String(new Date().getFullYear() + i)))

const outQty = computed(() => form.out.reduce((s, l) => s + l.qty, 0))
const inQty = computed(() => form.in.reduce((s, l) => s + l.qty, 0))
const outValue = computed(() => form.out.reduce((s, l) => s + l.qty * l.cost, 0))
const inValue = computed(() => form.in.reduce((s, l) => s + l.qty * l.unit_cost, 0))
const party = computed(() => props.parties.find((p) => p.id === form.supplier_id))

watch(open, (isOpen) => isOpen && form.reset())
watch([side, productId], () => {
    grid.value = {}
    inCost.value = product.value?.default_cost ?? null
})

/** Allocate picked powers across lots, earliest expiry first. */
function addOut() {
    for (const [power, wanted] of Object.entries(grid.value)) {
        let remaining = wanted

        for (const line of lines.value.filter((l) => Number(l.power).toFixed(2) === power)) {
            const already = form.out.find((o) => o.item_id === line.id)
            const free = Number(line.quantity) - (already?.qty ?? 0)
            const take = Math.min(free, remaining)

            if (take <= 0) {
                continue
            }

            if (already) {
                already.qty += take
            } else {
                form.out.push({ item_id: line.id, label: line.name, qty: take, cost: Number(line.unit_cost) })
            }

            remaining -= take

            if (!remaining) {
                break
            }
        }
    }

    grid.value = {}
}

function addIn() {
    if (!product.value || inCost.value === null) {
        form.setError('in', 'اكتب تكلفة القطعة')

        return
    }

    Object.entries(grid.value).forEach(([power, q]) => form.in.push({
        product_id: product.value!.id,
        label: `${productLabel(product.value!, props.lookups.lensTypes)} ${formatPower(power)}`,
        power: Number(power),
        qty: q,
        unit_cost: Number(inCost.value),
        lot_no: inLot.value,
        expiry_date: expiryFromMonthYear(expMonth.value, expYear.value),
    }))
    grid.value = {}
    form.clearErrors('in')
}

function addParty() {
    if (!newParty.value.trim()) {
        return
    }

    router.post(storeExchangeParty.url(), { name: newParty.value.trim() }, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: (page) => {
            newParty.value = ''
            form.supplier_id = (page.props.flash as { created_id?: string } | undefined)?.created_id ?? form.supplier_id
        },
    })
}

function submit() {
    form.transform((data) => ({
        ...data,
        out: data.out.map(({ item_id, qty }) => ({ item_id, qty })),
        in: data.in.map((line) => ({ product_id: line.product_id, power: line.power, qty: line.qty, unit_cost: line.unit_cost, lot_no: line.lot_no, expiry_date: line.expiry_date })),
    })).submit(exchange(), { preserveScroll: true, onSuccess: () => (open.value = false) })
}
</script>

<template>
    <Modal v-model="open" title="🔄 استبدال عدسات" size="xl">
        <div class="grid grid-cols-1 gap-3 md:grid-cols-3">
            <div>
                <label class="form-label">الجهة <span class="text-hospital-danger">*</span></label>
                <select v-model="form.supplier_id" class="input-field">
                    <option value="">—</option>
                    <option v-for="p in parties" :key="p.id" :value="p.id">{{ p.name }}</option>
                </select>
                <div class="mt-1 flex gap-1">
                    <input v-model="newParty" class="input-field !py-1 text-xs" placeholder="جهة جديدة..." />
                    <button type="button" class="btn-secondary !px-2 !py-1 text-xs" @click="addParty">+ جهة</button>
                </div>
                <small v-if="party" class="text-hospital-text-2">
                    {{ Number(party.balance) < 0 ? `لينا عندهم ${money(-Number(party.balance))} ج` : Number(party.balance) > 0 ? `ليهم عندنا ${money(party.balance)} ج` : 'متعادلين' }}
                </small>
                <p v-if="form.errors.supplier_id" class="text-xs text-hospital-danger">{{ form.errors.supplier_id }}</p>
            </div>
            <div><label class="form-label">التاريخ</label><input v-model="form.exchange_date" type="date" class="input-field" /></div>
            <div><label class="form-label">ملاحظات</label><input v-model="form.notes" class="input-field" placeholder="مثلاً: استبدال حالة مريض" /></div>
        </div>

        <div class="mt-4 flex gap-2">
            <span class="cursor-pointer rounded-xl border-[1.5px] px-4 py-2.5 font-semibold" :class="side === 'out' ? 'border-hospital-danger bg-hospital-danger text-white' : 'border-hospital-border'" @click="side = 'out'">⬆ بنديهم (خارج من مخزننا)</span>
            <span class="cursor-pointer rounded-xl border-[1.5px] px-4 py-2.5 font-semibold" :class="side === 'in' ? 'border-hospital-success bg-hospital-success text-white' : 'border-hospital-border'" @click="side = 'in'">⬇ بناخد منهم (داخل مخزننا)</span>
        </div>

        <div class="mt-3 rounded-xl border-[1.5px] border-hospital-primary-pale p-3">
            <ProductPicker
                v-model="productId"
                :categories="lensCategories"
                :companies="lookups.companies"
                :lens-types="lookups.lensTypes"
                :products="lensProducts"
                :only-ids="side === 'out' ? lookups.inStockProductIds : null"
            />
            <template v-if="product">
                <div v-if="side === 'in'" class="mt-3 flex flex-wrap items-center gap-2 text-sm">
                    تكلفة القطعة <input v-model.number="inCost" type="number" min="0" step="0.01" class="input-field !w-28 !py-1" />
                    التشغيلة <input v-model="inLot" class="input-field !w-28 !py-1" />
                    الصلاحية
                    <select v-model="expMonth" class="input-field !w-20 !py-1"><option value="">شهر</option><option v-for="m in 12" :key="m" :value="String(m)">{{ m }}</option></select>
                    <select v-model="expYear" class="input-field !w-24 !py-1"><option value="">سنة</option><option v-for="y in years" :key="y" :value="y">{{ y }}</option></select>
                </div>
                <div class="mt-3">
                    <LensPowerGrid v-model="grid" :range="lookups.powerRange" :available="side === 'out' ? powerAvailability : undefined" />
                </div>
                <button type="button" class="btn-primary mt-2" @click="side === 'out' ? addOut() : addIn()">⬇ أضف</button>
                <p v-if="form.errors.in" class="text-xs text-hospital-danger">{{ form.errors.in }}</p>
            </template>
        </div>

        <div class="mt-4 grid grid-cols-1 gap-3 md:grid-cols-2">
            <div class="rounded-xl border border-red-200 p-3">
                <h4 class="mb-2 font-bold text-hospital-danger">⬆ خارج (بنديهم)</h4>
                <div v-for="(l, i) in form.out" :key="l.item_id" class="flex items-center justify-between border-b border-hospital-border py-1 text-sm">
                    <span>{{ l.label }}</span><span>{{ l.qty }} — {{ money(l.qty * l.cost) }}</span>
                    <button type="button" class="text-hospital-danger" @click="form.out.splice(i, 1)">✕</button>
                </div>
                <p v-if="!form.out.length" class="text-center text-sm text-hospital-text-3">مفيش</p>
            </div>
            <div class="rounded-xl border border-green-200 p-3">
                <h4 class="mb-2 font-bold text-hospital-success">⬇ داخل (بناخد منهم)</h4>
                <div v-for="(l, i) in form.in" :key="i" class="flex items-center justify-between border-b border-hospital-border py-1 text-sm">
                    <span>{{ l.label }}</span><span>{{ l.qty }} — {{ money(l.qty * l.unit_cost) }}</span>
                    <button type="button" class="text-hospital-danger" @click="form.in.splice(i, 1)">✕</button>
                </div>
                <p v-if="!form.in.length" class="text-center text-sm text-hospital-text-3">مفيش</p>
            </div>
        </div>

        <div class="mt-3 rounded-lg p-3 font-bold" :class="outQty === inQty ? 'bg-hospital-success-pale text-hospital-success' : 'bg-hospital-danger-pale text-hospital-danger'">
            خارج: {{ outQty }} قطعة ({{ money(outValue) }} ج) | داخل: {{ inQty }} قطعة ({{ money(inValue) }} ج) |
            {{ outQty === inQty ? 'العدد متساوي ✓' : outQty > inQty ? `هيفضل لينا عندهم ${outQty - inQty} قطعة` : `هيفضل ليهم عندنا ${inQty - outQty} قطعة` }}
        </div>

        <template #footer>
            <button type="button" class="btn-primary" :disabled="form.processing || (!form.out.length && !form.in.length)" @click="submit">✔ حفظ الاستبدال</button>
            <button type="button" class="btn-secondary" @click="open = false">إلغاء</button>
        </template>
    </Modal>
</template>
