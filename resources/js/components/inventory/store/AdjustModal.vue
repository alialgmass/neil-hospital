<script setup lang="ts">
import { useForm } from '@inertiajs/vue3'
import { watch } from 'vue'
import { adjust } from '@/actions/Modules/Inventory/Controllers/StoreController'
import Modal from '@/components/shared/Modal.vue'
import type { Option, StockLine } from './types'

const props = defineProps<{ line: StockLine | null; kinds: Option[]; departments: Option[] }>()
const open = defineModel<boolean>({ required: true })

const form = useForm({ kind: 'dept_return', qty: 1, department: '', note: '' })

watch(open, (isOpen) => isOpen && form.reset())

function submit() {
    if (!props.line) {
        return
    }

    form.transform((data) => ({ ...data, department: data.department || null })).submit(adjust(props.line.id), {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    })
}
</script>

<template>
    <Modal v-model="open" title="تسوية رصيد" size="md">
        <div v-if="line" class="mb-3 text-hospital-text-2">
            <b class="text-hospital-text">{{ line.name }}</b><br />الرصيد الحالي: {{ Number(line.quantity) }}
        </div>
        <div class="grid grid-cols-2 gap-3">
            <div>
                <label class="form-label">نوع الحركة</label>
                <select v-model="form.kind" class="input-field">
                    <option v-for="k in kinds" :key="k.value" :value="k.value">{{ k.label }}</option>
                </select>
            </div>
            <div>
                <label class="form-label">الكمية</label>
                <input v-model.number="form.qty" type="number" min="1" class="input-field" />
                <p v-if="form.errors.qty" class="text-xs text-hospital-danger">{{ form.errors.qty }}</p>
            </div>
            <div v-if="form.kind !== 'surplus'" class="col-span-2">
                <label class="form-label">القسم <span class="text-hospital-text-3">(بيحدد حساب التكلفة)</span></label>
                <select v-model="form.department" class="input-field">
                    <option value="">—</option>
                    <option v-for="d in departments" :key="d.value" :value="d.value">{{ d.label }}</option>
                </select>
            </div>
            <div class="col-span-2">
                <label class="form-label">السبب</label>
                <input v-model="form.note" class="input-field" />
            </div>
        </div>
        <template #footer>
            <button type="button" class="btn-primary" :disabled="form.processing" @click="submit">حفظ</button>
            <button type="button" class="btn-secondary" @click="open = false">إلغاء</button>
        </template>
    </Modal>
</template>
