<script setup lang="ts">
import { useForm } from '@inertiajs/vue3'
import { computed, ref, watch } from 'vue'
import { opening } from '@/actions/Modules/Inventory/Controllers/StoreController'
import Modal from '@/components/shared/Modal.vue'
import LensPowerGrid from './LensPowerGrid.vue'
import ProductPicker from './ProductPicker.vue'
import type { StoreLookups } from './types'

const props = defineProps<{ lookups: StoreLookups }>()
const open = defineModel<boolean>({ required: true })

const grid = ref<Record<string, number>>({})
const qty = ref(1)

const form = useForm({
    product_id: '',
    lot_no: '',
    expiry_date: '',
    unit_cost: null as number | null,
    sell_price: null as number | null,
    supplier_id: '',
    location: '',
    notes: '',
    lines: [] as { power: number | null; qty: number }[],
})

const product = computed(() => props.lookups.products.find((p) => p.id === form.product_id))
const isLens = computed(() => !!product.value && !!props.lookups.categories.find((c) => c.id === product.value!.category_id)?.has_powers)
const total = computed(() => (isLens.value ? Object.values(grid.value).reduce((s, q) => s + q, 0) : qty.value))

watch(product, (p) => {
    grid.value = {}
    qty.value = 1
    form.unit_cost = p?.default_cost ?? null
    form.sell_price = p?.default_price ?? null
})

function submit() {
    form.lines = isLens.value
        ? Object.entries(grid.value).map(([power, q]) => ({ power: Number(power), qty: q }))
        : [{ power: null, qty: Number(qty.value) }]

    form.transform((data) => Object.fromEntries(Object.entries(data).filter(([, v]) => v !== '' && v !== null))).submit(opening(), {
        preserveScroll: true,
        onSuccess: () => {
            form.reset()
            grid.value = {}
            open.value = false
        },
    })
}
</script>

<template>
    <Modal v-model="open" title="+ رصيد افتتاحي" size="xl">
        <ProductPicker
            v-model="form.product_id"
            :categories="lookups.categories"
            :companies="lookups.companies"
            :lens-types="lookups.lensTypes"
            :products="lookups.products"
        />

        <template v-if="product">
            <div class="mb-1 mt-3 text-[13px] font-bold text-hospital-text-2">4 — {{ isLens ? 'اضغط على الباور — كل ضغطة = عدسة' : 'الكمية' }}</div>
            <LensPowerGrid v-if="isLens" v-model="grid" :range="lookups.powerRange" />
            <div v-else class="flex items-center gap-2">
                <button type="button" class="btn-secondary !px-3" @click="qty++">+</button>
                <input v-model.number="qty" type="number" min="1" class="input-field !w-24 text-center text-lg font-bold" />
                <button type="button" class="btn-secondary !px-3" @click="qty = Math.max(1, qty - 1)">−</button>
                <span class="text-hospital-text-2">{{ product.unit_label }}</span>
                <span v-for="n in [5, 10, 20, 50]" :key="n" class="cursor-pointer rounded-full border px-3 py-1 text-sm" @click="qty = n">{{ n }}</span>
            </div>

            <details class="mt-4 rounded-xl border border-hospital-border p-3">
                <summary class="cursor-pointer font-bold text-hospital-primary">بيانات إضافية: التشغيلة، الصلاحية، الأسعار، المورد، المكان...</summary>
                <div class="mt-3 grid grid-cols-1 gap-3 md:grid-cols-3">
                    <div><label class="form-label">رقم التشغيلة</label><input v-model="form.lot_no" class="input-field" /></div>
                    <div><label class="form-label">تاريخ الصلاحية</label><input v-model="form.expiry_date" type="date" class="input-field" /></div>
                    <div><label class="form-label">سعر الشراء (للوحدة)</label><input v-model.number="form.unit_cost" type="number" min="0" class="input-field" /></div>
                    <div><label class="form-label">سعر البيع (للوحدة)</label><input v-model.number="form.sell_price" type="number" min="0" class="input-field" /></div>
                    <div>
                        <label class="form-label">المورد</label>
                        <select v-model="form.supplier_id" class="input-field">
                            <option value="">—</option>
                            <option v-for="s in lookups.suppliers" :key="s.id" :value="s.id">{{ s.name }}</option>
                        </select>
                    </div>
                    <div><label class="form-label">مكان التخزين</label><input v-model="form.location" class="input-field" placeholder="دولاب العمليات - رف 2" /></div>
                    <div class="md:col-span-3"><label class="form-label">ملاحظات</label><input v-model="form.notes" class="input-field" /></div>
                </div>
            </details>
            <p v-if="Object.keys(form.errors).length" class="mt-2 text-sm text-hospital-danger">{{ Object.values(form.errors)[0] }}</p>
        </template>

        <template #footer>
            <span class="me-auto font-bold text-hospital-primary">{{ product ? `${total} ${product.unit_label ?? ''}` : '' }}</span>
            <button type="button" class="btn-primary" :disabled="form.processing || !product || total < 1" @click="submit">حفظ</button>
            <button type="button" class="btn-secondary" @click="open = false">إلغاء</button>
        </template>
    </Modal>
</template>
