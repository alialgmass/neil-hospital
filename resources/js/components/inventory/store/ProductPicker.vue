<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import type { Category, Company, LensType, Product } from './types'

/**
 * Step-by-step chips: category → company (or lens type for lenses) → product.
 * v-model is the picked product id.
 */
const props = defineProps<{
    categories: Category[]
    companies: Company[]
    lensTypes: LensType[]
    products: Product[]
    /** Limit to products that have stock (ids), e.g. for issuing. */
    onlyIds?: string[] | null
    /** Narrow companies to those linked to this supplier when set. */
    supplierId?: string | null
}>()

const model = defineModel<string>({ default: '' })

const categoryId = ref('')
const groupId = ref('')
const filter = ref('')

const usable = computed(() => props.products.filter((p) => p.is_active && (!props.onlyIds || props.onlyIds.includes(p.id))))
const category = computed(() => props.categories.find((c) => c.id === categoryId.value))
const isLens = computed(() => category.value?.has_powers ?? false)

const categoryChips = computed(() =>
    props.categories
        .filter((c) => c.is_active)
        .map((c) => ({ ...c, count: usable.value.filter((p) => p.category_id === c.id).length }))
        .filter((c) => !props.onlyIds || c.count > 0),
)

/** Second step: lens types for lens categories, companies otherwise. */
const groupChips = computed(() => {
    const inCategory = usable.value.filter((p) => p.category_id === categoryId.value)

    if (isLens.value) {
        return props.lensTypes
            .map((t) => ({ id: t.id, name: t.name, count: inCategory.filter((p) => p.lens_type_id === t.id).length }))
            .filter((g) => g.count > 0)
    }

    return props.companies
        .map((c) => ({
            id: c.id,
            name: c.name,
            count: inCategory.filter((p) => p.company_id === c.id && (!props.supplierId || !p.supplier_ids.length || p.supplier_ids.includes(props.supplierId))).length,
        }))
        .filter((g) => g.count > 0)
})

const productChips = computed(() => {
    const term = filter.value.trim()

    return usable.value
        .filter((p) => p.category_id === categoryId.value)
        .filter((p) => !groupId.value || (isLens.value ? p.lens_type_id === groupId.value : p.company_id === groupId.value))
        .filter((p) => !term || p.name.includes(term) || (p.generic_name ?? '').includes(term) || p.code.includes(term))
})

function pickCategory(id: string) {
    categoryId.value = id
    groupId.value = ''
    model.value = ''
}

function pickGroup(id: string) {
    groupId.value = groupId.value === id ? '' : id
    model.value = ''
}

// Single-option steps are picked automatically.
watch(groupChips, (chips) => {
    if (chips.length === 1 && !groupId.value) {
        groupId.value = chips[0].id
    }
})

watch(model, (id) => {
    const product = props.products.find((p) => p.id === id)

    if (product && product.category_id !== categoryId.value) {
        categoryId.value = product.category_id
        groupId.value = (isLens.value ? product.lens_type_id : product.company_id) ?? ''
    }
}, { immediate: true })

const chip = 'cursor-pointer select-none rounded-full border-[1.5px] px-3.5 py-1.5 text-[13px] font-semibold transition'
const off = 'border-hospital-border bg-white text-hospital-text-2 hover:border-hospital-primary hover:text-hospital-primary'
const on = 'border-hospital-primary bg-hospital-primary text-white'
</script>

<template>
    <div class="space-y-2">
        <div class="text-[13px] font-bold text-hospital-text-2"><span class="step">1</span> التصنيف</div>
        <div class="flex flex-wrap gap-1.5">
            <span v-for="c in categoryChips" :key="c.id" :class="[chip, categoryId === c.id ? on : off]" @click="pickCategory(c.id)">
                {{ c.icon }} {{ c.name }} <small class="opacity-70">({{ c.count }})</small>
            </span>
        </div>

        <template v-if="categoryId && groupChips.length">
            <div class="text-[13px] font-bold text-hospital-text-2"><span class="step">2</span> {{ isLens ? 'نوع العدسة' : 'الشركة' }}</div>
            <div class="flex flex-wrap gap-1.5">
                <span v-for="g in groupChips" :key="g.id" :class="[chip, groupId === g.id ? on : off]" @click="pickGroup(g.id)">
                    {{ g.name }} <small class="opacity-70">({{ g.count }})</small>
                </span>
            </div>
        </template>

        <template v-if="categoryId">
            <div class="flex items-center gap-2 text-[13px] font-bold text-hospital-text-2">
                <span><span class="step">3</span> {{ isLens ? 'الموديل' : 'الصنف' }}</span>
                <input v-model="filter" class="input-field ms-auto !w-64 !py-1 font-normal" placeholder="🔍 فلترة بالاسم أو المادة الفعالة" />
            </div>
            <div class="flex max-h-48 flex-wrap gap-1.5 overflow-y-auto">
                <span v-for="p in productChips" :key="p.id" :class="[chip, model === p.id ? on : off]" @click="model = p.id">
                    {{ p.name }}
                    <small v-if="p.generic_name" class="block text-[11px] font-normal opacity-80">{{ p.generic_name }}</small>
                </span>
                <span v-if="!productChips.length" class="text-sm text-hospital-text-3">مفيش أصناف — ضيفها من دليل الأصناف.</span>
                <slot name="after-products" />
            </div>
        </template>
    </div>
</template>

<style scoped>
.step {
    display: inline-flex;
    height: 22px;
    width: 22px;
    align-items: center;
    justify-content: center;
    border-radius: 9999px;
    background: var(--color-hospital-primary, #0d6efd);
    color: white;
    font-size: 12px;
    margin-inline-end: 6px;
}
</style>
