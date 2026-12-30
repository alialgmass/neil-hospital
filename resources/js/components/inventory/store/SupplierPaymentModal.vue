<script setup lang="ts">
import { useForm } from '@inertiajs/vue3'
import { computed, watch } from 'vue'
import { pay } from '@/actions/Modules/Inventory/Controllers/SupplierController'
import Modal from '@/components/shared/Modal.vue'
import type { SupplierLite } from './types'
import { money, today } from './types'

const props = defineProps<{ suppliers: SupplierLite[]; supplierId?: string }>()
const open = defineModel<boolean>({ required: true })

const form = useForm({ supplier_id: '', amount: null as number | null, method: 'cash', paid_at: today(), notes: '' })

watch(open, (isOpen) => {
    if (isOpen) {
        form.reset()
        form.supplier_id = props.supplierId ?? ''
    }
})

const balance = computed(() => props.suppliers.find((s) => s.id === form.supplier_id)?.balance)

function submit() {
    if (!form.supplier_id) {
        form.setError('supplier_id', 'اختار المورد')

        return
    }

    form.submit(pay(form.supplier_id), { preserveScroll: true, onSuccess: () => (open.value = false) })
}
</script>

<template>
    <Modal v-model="open" title="💵 سداد مورد" size="md">
        <div class="grid grid-cols-2 gap-3">
            <div class="col-span-2">
                <label class="form-label">المورد</label>
                <select v-model="form.supplier_id" class="input-field">
                    <option value="">—</option>
                    <option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option>
                </select>
                <small v-if="form.supplier_id" class="text-hospital-text-2">المستحق له: {{ money(balance) }} ج</small>
                <p v-if="form.errors.supplier_id" class="text-xs text-hospital-danger">{{ form.errors.supplier_id }}</p>
            </div>
            <div>
                <label class="form-label">المبلغ</label>
                <input v-model.number="form.amount" type="number" min="0" step="0.01" class="input-field text-left" />
                <p v-if="form.errors.amount" class="text-xs text-hospital-danger">{{ form.errors.amount }}</p>
            </div>
            <div>
                <label class="form-label">من</label>
                <select v-model="form.method" class="input-field">
                    <option value="cash">الخزينة</option>
                    <option value="transfer">البنك</option>
                </select>
            </div>
            <div><label class="form-label">التاريخ</label><input v-model="form.paid_at" type="date" class="input-field" /></div>
            <div><label class="form-label">ملاحظات</label><input v-model="form.notes" class="input-field" /></div>
        </div>
        <template #footer>
            <button type="button" class="btn-primary" :disabled="form.processing" @click="submit">حفظ السداد</button>
            <button type="button" class="btn-secondary" @click="open = false">إلغاء</button>
        </template>
    </Modal>
</template>
