<script setup lang="ts">
import { useForm } from '@inertiajs/vue3'
import { computed, ref, watch } from 'vue'
import { returnableLines, supplierReturn } from '@/actions/Modules/Inventory/Controllers/StoreController'
import Modal from '@/components/shared/Modal.vue'
import type { Option, StockLine, SupplierLite } from './types'
import { money, today } from './types'

defineProps<{ suppliers: SupplierLite[]; reasons: Option[]; settlements: Option[] }>()
const open = defineModel<boolean>({ required: true })

const form = useForm({ supplier_id: '', return_date: today(), reason: 'defect', settlement: 'payable', notes: '' })
const lines = ref<StockLine[]>([])
const qty = ref<Record<string, number>>({})
const filter = ref('')

watch(open, (isOpen) => {
    if (isOpen) {
        form.reset()
        lines.value = []
        qty.value = {}
    }
})

watch(() => form.supplier_id, async (id) => {
    lines.value = []
    qty.value = {}

    if (id) {
        const response = await fetch(returnableLines(id).url, { headers: { Accept: 'application/json' } })
        lines.value = response.ok ? await response.json() : []
    }
})

const shown = computed(() => lines.value.filter((l) => !filter.value || `${l.name} ${l.code ?? ''} ${l.lot_no ?? ''}`.includes(filter.value)))
const count = computed(() => Object.values(qty.value).reduce((s, q) => s + q, 0))
const total = computed(() => lines.value.reduce((s, l) => s + (qty.value[l.id] ?? 0) * Number(l.unit_cost), 0))

function setQty(line: StockLine, value: number) {
    const q = Math.max(0, Math.min(Number(line.quantity), Math.floor(value) || 0))
    const next = { ...qty.value }

    if (q) {
        next[line.id] = q
    } else {
        delete next[line.id]
    }

    qty.value = next
}

function submit() {
    form.transform((data) => ({ ...data, lines: Object.entries(qty.value).map(([item_id, q]) => ({ item_id, qty: q })) })).submit(supplierReturn(), {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    })
}
</script>

<template>
    <Modal v-model="open" title="↩ مرتجع مشتريات لمورد" size="xl">
        <div class="grid grid-cols-1 gap-3 md:grid-cols-3">
            <div>
                <label class="form-label">المورد <span class="text-hospital-danger">*</span></label>
                <select v-model="form.supplier_id" class="input-field">
                    <option value="">—</option>
                    <option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option>
                </select>
            </div>
            <div><label class="form-label">التاريخ</label><input v-model="form.return_date" type="date" class="input-field" /></div>
            <div>
                <label class="form-label">سبب المرتجع</label>
                <select v-model="form.reason" class="input-field">
                    <option v-for="r in reasons" :key="r.value" :value="r.value">{{ r.label }}</option>
                </select>
            </div>
        </div>

        <div class="mb-1 mt-4 text-[13px] font-bold text-hospital-text-2">الأصناف اللي جت من المورد ده — اكتب الكمية اللي هترجع</div>
        <input v-model="filter" class="input-field mb-2 !w-80" placeholder="🔍 فلترة: صنف، باور، كود، تشغيلة..." />
        <div class="max-h-80 overflow-y-auto">
            <table class="w-full text-sm">
                <thead class="bg-hospital-bg text-hospital-text-2">
                    <tr><th class="p-2 text-right">الصنف</th><th class="p-2 text-right">التشغيلة / الصلاحية</th><th class="p-2 text-right">المتاح</th><th class="p-2 text-right">التكلفة</th><th class="p-2 text-right">المرتجع</th></tr>
                </thead>
                <tbody>
                    <tr v-for="l in shown" :key="l.id" class="border-b border-hospital-border">
                        <td class="p-2 font-semibold">{{ l.name }}</td>
                        <td class="p-2">{{ l.lot_no || '—' }} / {{ l.expiry_date?.slice(0, 10) || '—' }}</td>
                        <td class="p-2">{{ Number(l.quantity) }}</td>
                        <td class="p-2 font-mono">{{ money(l.unit_cost) }}</td>
                        <td class="p-2"><input :value="qty[l.id] ?? ''" type="number" min="0" :max="Number(l.quantity)" class="input-field !w-20 !py-1" @input="setQty(l, Number(($event.target as HTMLInputElement).value))" /></td>
                    </tr>
                    <tr v-if="form.supplier_id && !shown.length"><td colspan="5" class="p-6 text-center text-hospital-text-3">مفيش أصناف من المورد ده في المخزن</td></tr>
                </tbody>
            </table>
        </div>

        <div class="mt-4 grid grid-cols-1 gap-4 md:grid-cols-2">
            <div>
                <div class="mb-2 text-[13px] font-bold text-hospital-text-2">قيمة المرتجع تتسوى إزاي</div>
                <div class="flex flex-wrap gap-2">
                    <span
                        v-for="s in settlements"
                        :key="s.value"
                        class="cursor-pointer rounded-xl border-[1.5px] px-4 py-2.5 font-semibold"
                        :class="form.settlement === s.value ? 'border-hospital-primary bg-hospital-primary text-white' : 'border-hospital-border'"
                        @click="form.settlement = s.value"
                    >
                        {{ s.label }}
                    </span>
                </div>
                <label class="form-label mt-3">ملاحظات</label>
                <input v-model="form.notes" class="input-field" />
            </div>
            <div class="rounded-xl border border-hospital-border p-3 text-sm">
                <div class="flex justify-between"><span>عدد القطع</span><b>{{ count }}</b></div>
                <div class="mt-2 flex justify-between text-lg font-extrabold"><span>قيمة المرتجع</span><span class="font-mono text-hospital-primary">{{ money(total) }}</span></div>
                <small class="text-hospital-text-3">بسعر التكلفة المسجل للصنف</small>
            </div>
        </div>
        <p v-if="Object.keys(form.errors).length" class="mt-2 text-sm text-hospital-danger">{{ Object.values(form.errors)[0] }}</p>

        <template #footer>
            <button type="button" class="btn-danger" :disabled="form.processing || !count" @click="submit">✔ حفظ المرتجع</button>
            <button type="button" class="btn-secondary" @click="open = false">إلغاء</button>
        </template>
    </Modal>
</template>
