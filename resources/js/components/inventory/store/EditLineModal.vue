<script setup lang="ts">
import { useForm } from '@inertiajs/vue3'
import { watch } from 'vue'
import { update } from '@/actions/Modules/Inventory/Controllers/InventoryController'
import Modal from '@/components/shared/Modal.vue'
import type { Option, StockLine, SupplierLite } from './types'

/** Edit one stock line's details (name, code, prices, reorder level, expiry, place). */
const props = defineProps<{ line: StockLine | null; units: Option[]; suppliers: SupplierLite[]; canSeeCosts: boolean }>()
const open = defineModel<boolean>({ required: true })

const form = useForm({
    name: '',
    code: '',
    unit: '',
    min_quantity: 0,
    unit_cost: 0,
    sell_price: 0,
    supplier_id: '',
    expiry_date: '',
    location: '',
})

watch(open, (isOpen) => {
    if (!isOpen || !props.line) {
        return
    }

    const l = props.line
    form.clearErrors()
    Object.assign(form, {
        name: l.name,
        code: l.code ?? '',
        unit: l.unit ?? '',
        min_quantity: Number(l.min_quantity),
        unit_cost: Number(l.unit_cost),
        sell_price: Number(l.sell_price),
        supplier_id: l.supplier?.id ?? l.supplier_id ?? '',
        expiry_date: l.expiry_date?.slice(0, 10) ?? '',
        location: l.location ?? '',
    })
})

function submit() {
    if (!props.line) {
        return
    }

    form.transform((data) => Object.fromEntries(Object.entries(data).map(([k, v]) => [k, v === '' ? null : v])))
        .submit(update(props.line.id), { preserveScroll: true, onSuccess: () => (open.value = false) })
}
</script>

<template>
    <Modal v-model="open" title="تعديل صنف في المخزن" size="lg">
        <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
            <div class="md:col-span-2">
                <label class="form-label">اسم الصنف <span class="text-hospital-danger">*</span></label>
                <input v-model="form.name" class="input-field" />
                <p v-if="form.errors.name" class="text-xs text-hospital-danger">{{ form.errors.name }}</p>
            </div>
            <div>
                <label class="form-label">الكود</label>
                <input v-model="form.code" dir="ltr" class="input-field" />
                <p v-if="form.errors.code" class="text-xs text-hospital-danger">{{ form.errors.code }}</p>
            </div>
            <div>
                <label class="form-label">الوحدة</label>
                <select v-model="form.unit" class="input-field">
                    <option value="">—</option>
                    <option v-for="u in units" :key="u.value" :value="u.value">{{ u.label }}</option>
                </select>
            </div>
            <div>
                <label class="form-label">حد إعادة الطلب</label>
                <input v-model.number="form.min_quantity" type="number" min="0" class="input-field" />
            </div>
            <div>
                <label class="form-label">تاريخ الصلاحية</label>
                <input v-model="form.expiry_date" type="date" class="input-field" />
            </div>
            <template v-if="canSeeCosts">
                <div>
                    <label class="form-label">سعر الشراء</label>
                    <input v-model.number="form.unit_cost" type="number" min="0" step="0.01" class="input-field" />
                </div>
                <div>
                    <label class="form-label">سعر البيع</label>
                    <input v-model.number="form.sell_price" type="number" min="0" step="0.01" class="input-field" />
                </div>
            </template>
            <div>
                <label class="form-label">المورد</label>
                <select v-model="form.supplier_id" class="input-field">
                    <option value="">—</option>
                    <option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option>
                </select>
            </div>
            <div>
                <label class="form-label">مكان التخزين</label>
                <input v-model="form.location" class="input-field" />
            </div>
        </div>
        <p class="mt-3 text-xs text-hospital-text-3">الكمية بتتغير بس من الحركات (شراء، صرف، تسوية...) عشان المخزن يفضل مطابق للحسابات.</p>
        <template #footer>
            <button type="button" class="btn-primary" :disabled="form.processing" @click="submit">حفظ</button>
            <button type="button" class="btn-secondary" @click="open = false">إلغاء</button>
        </template>
    </Modal>
</template>
