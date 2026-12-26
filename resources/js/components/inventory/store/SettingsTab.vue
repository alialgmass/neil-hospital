<script setup lang="ts">
import { Link, router, useForm } from '@inertiajs/vue3'
import {
    destroyCategory,
    destroyLensType,
    storeCategory,
    storeLensType,
    updatePowerRange,
} from '@/actions/Modules/Inventory/Controllers/StoreSettingsController'
import { index as rolesIndex } from '@/routes/roles'
import { index as suppliersIndex } from '@/routes/suppliers'
import type { Option, StoreLookups } from './types'

const props = defineProps<{ lookups: StoreLookups; departments: Option[]; units: Option[] }>()

const itemCategories: Option[] = [
    { value: 'medical', label: 'طبي' },
    { value: 'office', label: 'مكتبي' },
    { value: 'cleaning', label: 'نظافة' },
    { value: 'maintenance', label: 'صيانة' },
    { value: 'other', label: 'أخرى' },
]

const categoryForm = useForm({ name: '', icon: '', has_powers: false, item_category: 'medical' })
const lensTypeForm = useForm({ name: '', code: '' })
const rangeForm = useForm({ ...props.lookups.powerRange, step: String(props.lookups.powerRange.step) })

const del = (url: string) => router.delete(url, { preserveScroll: true })
</script>

<template>
    <div class="space-y-5 rounded-xl border border-hospital-border bg-hospital-surface p-4">
        <section>
            <h4 class="mb-2 font-bold">تصنيفات المخزن</h4>
            <div class="mb-2 flex flex-wrap gap-1.5">
                <span v-for="c in lookups.categories" :key="c.id" class="flex items-center gap-1.5 rounded-full border border-hospital-border bg-hospital-bg py-1 pe-1.5 ps-3 text-sm">
                    {{ c.icon }} {{ c.name }} <small v-if="c.has_powers" class="text-hospital-primary">(باورات)</small>
                    <button type="button" class="h-5 w-5 rounded-full bg-hospital-danger-pale text-hospital-danger" @click="del(destroyCategory(c.id).url)">×</button>
                </span>
            </div>
            <p v-if="$page.props.errors?.category" class="text-sm text-hospital-danger">{{ $page.props.errors.category }}</p>
            <div class="flex max-w-3xl flex-wrap items-center gap-2">
                <input v-model="categoryForm.icon" class="input-field !w-16" placeholder="🧴" />
                <input v-model="categoryForm.name" class="input-field flex-1" placeholder="تصنيف جديد..." />
                <select v-model="categoryForm.item_category" class="input-field !w-32" title="بيحدد حساب التكلفة عند الصرف">
                    <option v-for="o in itemCategories" :key="o.value" :value="o.value">{{ o.label }}</option>
                </select>
                <label class="text-sm"><input v-model="categoryForm.has_powers" type="checkbox" /> فيه باورات (عدسات)</label>
                <button type="button" class="btn-primary !py-1.5" @click="categoryForm.submit(storeCategory(), { preserveScroll: true, onSuccess: () => categoryForm.reset() })">إضافة</button>
            </div>
            <p v-if="categoryForm.errors.name" class="text-xs text-hospital-danger">{{ categoryForm.errors.name }}</p>
        </section>

        <section>
            <h4 class="mb-2 font-bold">أنواع العدسات</h4>
            <div class="mb-2 flex flex-wrap gap-1.5">
                <span v-for="t in lookups.lensTypes" :key="t.id" class="flex items-center gap-1.5 rounded-full border border-hospital-border bg-hospital-bg py-1 pe-1.5 ps-3 text-sm">
                    {{ t.name }} <small dir="ltr" class="text-hospital-text-3">{{ t.code }}</small>
                    <button type="button" class="h-5 w-5 rounded-full bg-hospital-danger-pale text-hospital-danger" @click="del(destroyLensType(t.id).url)">×</button>
                </span>
            </div>
            <p v-if="$page.props.errors?.lens_type" class="text-sm text-hospital-danger">{{ $page.props.errors.lens_type }}</p>
            <div class="flex max-w-md gap-2">
                <input v-model="lensTypeForm.name" class="input-field flex-1" placeholder="نوع جديد..." />
                <input v-model="lensTypeForm.code" dir="ltr" class="input-field !w-24 uppercase" placeholder="رمز" />
                <button type="button" class="btn-primary !py-1.5" @click="lensTypeForm.submit(storeLensType(), { preserveScroll: true, onSuccess: () => lensTypeForm.reset() })">إضافة</button>
            </div>
        </section>

        <section>
            <h4 class="mb-2 font-bold">نطاق باورات العدسات</h4>
            <div class="flex max-w-xl flex-wrap items-center gap-2">
                من <input v-model.number="rangeForm.min" type="number" step="0.5" class="input-field !w-24" />
                إلى <input v-model.number="rangeForm.max" type="number" step="0.5" class="input-field !w-24" />
                خطوة
                <select v-model="rangeForm.step" class="input-field !w-24"><option>0.25</option><option>0.5</option><option>1</option></select>
                <button type="button" class="btn-primary !py-1.5" @click="rangeForm.submit(updatePowerRange(), { preserveScroll: true })">حفظ</button>
            </div>
            <p v-if="rangeForm.errors.max" class="text-xs text-hospital-danger">{{ rangeForm.errors.max }}</p>
        </section>

        <section class="text-sm text-hospital-text-2">
            <h4 class="mb-1 font-bold text-hospital-text">الوحدات والأقسام والموردين والمستخدمين</h4>
            الوحدات: {{ units.map((u) => u.label).join('، ') }}<br />
            الأقسام (جهات الصرف): {{ departments.map((d) => d.label).join('، ') }}<br />
            الموردين بيتداروا من <Link :href="suppliersIndex().url" class="text-hospital-primary underline">صفحة الموردين</Link>،
            والمستخدمين والصلاحيات من <Link :href="rolesIndex().url" class="text-hospital-primary underline">الأدوار والصلاحيات</Link>.
        </section>
    </div>
</template>
