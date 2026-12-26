<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import {
    destroyCompany,
    estimateCosts,
    storeCompany,
    storeProduct,
    toggleProduct,
    updateCompany,
    updatePrices,
    updateProduct,
} from '@/actions/Modules/Inventory/Controllers/StoreCatalogController'
import type { Company, Option, Product, StoreLookups } from './types'
import { money } from './types'

const props = defineProps<{ lookups: StoreLookups; units: Option[]; canSeeCosts: boolean; canWrite: boolean }>()

// ── Companies ──
const companyForm = useForm({ code: '', name: '' })
const editingCompany = ref<Company | null>(null)
const companySearch = ref('')

const companies = computed(() => props.lookups.companies.filter((c) => !companySearch.value || `${c.code} ${c.name}`.includes(companySearch.value)))
const productCount = (companyId: string) => props.lookups.products.filter((p) => p.company_id === companyId).length

function saveCompany() {
    const target = editingCompany.value ? updateCompany(editingCompany.value.id) : storeCompany()
    companyForm.submit(target, { preserveScroll: true, onSuccess: resetCompany })
}

function editCompany(c: Company) {
    editingCompany.value = c
    companyForm.code = c.code
    companyForm.name = c.name
}

function resetCompany() {
    editingCompany.value = null
    companyForm.reset()
    companyForm.clearErrors()
}

function deleteCompany(c: Company) {
    router.delete(destroyCompany(c.id).url, { preserveScroll: true })
}

// ── Products ──
const blankProduct = {
    category_id: '',
    company_id: '',
    lens_type_id: '',
    code: '',
    name: '',
    generic_name: '',
    unit: 'piece',
    min_quantity: 2,
    a_constant: null as number | null,
    is_toric: false,
    default_cost: null as number | null,
    default_price: null as number | null,
    supplier_ids: [] as string[],
}
const productForm = useForm({ ...blankProduct })
const editingProduct = ref<Product | null>(null)
const supplierFilter = ref('')

const formCategory = computed(() => props.lookups.categories.find((c) => c.id === productForm.category_id))
const visibleSuppliers = computed(() => props.lookups.suppliers.filter((s) => !supplierFilter.value || s.name.includes(supplierFilter.value)))

function toggleSupplier(id: string) {
    const list = productForm.supplier_ids
    productForm.supplier_ids = list.includes(id) ? list.filter((x) => x !== id) : [...list, id]
}

function saveProduct() {
    const target = editingProduct.value ? updateProduct(editingProduct.value.id) : storeProduct()
    productForm
        .transform((data) => Object.fromEntries(Object.entries(data).map(([k, v]) => [k, v === '' ? null : v])))
        .submit(target, { preserveScroll: true, onSuccess: resetProduct })
}

function editProduct(p: Product) {
    editingProduct.value = p
    Object.assign(productForm, {
        ...blankProduct,
        ...p,
        company_id: p.company_id ?? '',
        lens_type_id: p.lens_type_id ?? '',
        generic_name: p.generic_name ?? '',
        unit: p.unit ?? 'piece',
        supplier_ids: [...p.supplier_ids],
    })
    window.scrollTo({ top: 0, behavior: 'smooth' })
}

function resetProduct() {
    editingProduct.value = null
    productForm.reset()
    productForm.clearErrors()
}

// ── Product list + inline prices ──
const search = ref('')
const filterCategory = ref('')
const filterCompany = ref('')
const filterPrice = ref('')
const discountPercent = ref(30)

const products = computed(() =>
    props.lookups.products.filter((p) => {
        const term = search.value.trim()

        return (!term || `${p.name} ${p.code} ${p.generic_name ?? ''}`.includes(term))
            && (!filterCategory.value || p.category_id === filterCategory.value)
            && (!filterCompany.value || p.company_id === filterCompany.value)
            && (filterPrice.value !== 'nosale' || p.default_price === null)
            && (filterPrice.value !== 'nocost' || p.default_cost === null)
    }),
)

const priceStat = computed(() => {
    const all = props.lookups.products.length
    const priced = props.lookups.products.filter((p) => p.default_price !== null && p.default_cost !== null).length

    return `${priced} / ${all} صنف متسعّر`
})

function savePrice(p: Product, field: 'default_cost' | 'default_price', value: string) {
    router.patch(updatePrices(p.id).url, { default_cost: p.default_cost, default_price: p.default_price, [field]: value === '' ? null : Number(value) }, { preserveScroll: true, preserveState: true })
}

function estimate() {
    router.post(estimateCosts.url(), { discount_percent: discountPercent.value }, { preserveScroll: true })
}

const categoryName = (id: string) => props.lookups.categories.find((c) => c.id === id)?.name ?? ''
const companyName = (id: string | null) => props.lookups.companies.find((c) => c.id === id)?.name ?? ''
const lensTypeName = (id: string | null) => props.lookups.lensTypes.find((t) => t.id === id)?.name ?? ''
</script>

<template>
    <div class="space-y-4">
        <div class="rounded-xl border border-hospital-border bg-hospital-surface p-4">
            <h4 class="mb-3 font-bold">🏢 الشركات</h4>
            <div v-if="canWrite" class="grid grid-cols-1 gap-3 md:grid-cols-[160px_1fr_auto]">
                <div>
                    <label class="form-label">كود الشركة <span class="text-hospital-danger">*</span></label>
                    <input v-model="companyForm.code" dir="ltr" class="input-field uppercase" placeholder="ALC" />
                    <p v-if="companyForm.errors.code" class="text-xs text-hospital-danger">{{ companyForm.errors.code }}</p>
                </div>
                <div>
                    <label class="form-label">اسم الشركة <span class="text-hospital-danger">*</span></label>
                    <input v-model="companyForm.name" class="input-field" placeholder="مثال: ألكون" />
                </div>
                <div class="flex items-end gap-2">
                    <button type="button" class="btn-primary" @click="saveCompany">{{ editingCompany ? 'حفظ التعديل' : '+ إضافة شركة' }}</button>
                    <button v-if="editingCompany" type="button" class="btn-secondary" @click="resetCompany">إلغاء</button>
                </div>
            </div>
            <p v-if="$page.props.errors?.company" class="mt-1 text-sm text-hospital-danger">{{ $page.props.errors.company }}</p>
            <input v-model="companySearch" class="input-field my-3" placeholder="🔍 بحث في الشركات" />
            <div class="max-h-64 overflow-y-auto">
                <table class="w-full text-sm">
                    <thead class="bg-hospital-bg text-hospital-text-2"><tr><th class="p-2 text-right">الكود</th><th class="p-2 text-right">الشركة</th><th class="p-2 text-right">الأصناف</th><th /></tr></thead>
                    <tbody>
                        <tr v-for="c in companies" :key="c.id" class="border-b border-hospital-border">
                            <td class="p-2 font-mono" dir="ltr">{{ c.code }}</td>
                            <td class="p-2">{{ c.name }}</td>
                            <td class="p-2">{{ productCount(c.id) }}</td>
                            <td class="p-2 text-left">
                                <template v-if="canWrite && c.code !== 'GEN'">
                                    <button type="button" class="text-xs text-hospital-primary" @click="editCompany(c)">تعديل</button>
                                    <button v-if="!productCount(c.id)" type="button" class="ms-2 text-xs text-hospital-danger" @click="deleteCompany(c)">حذف</button>
                                </template>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="rounded-xl border border-hospital-border bg-hospital-surface p-4">
            <h4 class="mb-3 font-bold">📋 الأصناف والموديلات</h4>
            <div v-if="canWrite" class="grid grid-cols-1 gap-3 md:grid-cols-3">
                <div>
                    <label class="form-label">التصنيف <span class="text-hospital-danger">*</span></label>
                    <select v-model="productForm.category_id" class="input-field">
                        <option value="">—</option>
                        <option v-for="c in lookups.categories" :key="c.id" :value="c.id">{{ c.icon }} {{ c.name }}</option>
                    </select>
                    <p v-if="productForm.errors.category_id" class="text-xs text-hospital-danger">{{ productForm.errors.category_id }}</p>
                </div>
                <div>
                    <label class="form-label">الشركة المصنعة <span class="text-hospital-text-3">(اختياري)</span></label>
                    <select v-model="productForm.company_id" class="input-field">
                        <option value="">—</option>
                        <option v-for="c in lookups.companies" :key="c.id" :value="c.id">{{ c.name }}</option>
                    </select>
                </div>
                <div>
                    <label class="form-label">اسم الصنف / الموديل <span class="text-hospital-danger">*</span></label>
                    <input v-model="productForm.name" class="input-field" placeholder="مثال: أكريسوف آي كيو" />
                    <p v-if="productForm.errors.name" class="text-xs text-hospital-danger">{{ productForm.errors.name }}</p>
                </div>
                <div class="md:col-span-3">
                    <label class="form-label">الموردين اللي بيوردوه <span class="text-hospital-text-3">(اضغط على الاسم)</span></label>
                    <input v-model="supplierFilter" class="input-field mb-1 !w-64 !py-1" placeholder="🔍 فلترة الموردين" />
                    <div class="flex max-h-28 flex-wrap gap-1.5 overflow-y-auto">
                        <span
                            v-for="s in visibleSuppliers"
                            :key="s.id"
                            class="cursor-pointer rounded-full border-[1.5px] px-3 py-1 text-xs font-semibold"
                            :class="productForm.supplier_ids.includes(s.id) ? 'border-hospital-primary bg-hospital-primary text-white' : 'border-hospital-border'"
                            @click="toggleSupplier(s.id)"
                        >{{ s.name }}</span>
                    </div>
                </div>
                <div>
                    <label class="form-label">كود الصنف <span class="text-hospital-text-3">(بيتعمل لوحده لو فاضي)</span></label>
                    <input v-model="productForm.code" dir="ltr" class="input-field" />
                    <p v-if="productForm.errors.code" class="text-xs text-hospital-danger">{{ productForm.errors.code }}</p>
                </div>
                <div v-if="!formCategory?.has_powers">
                    <label class="form-label">المادة الفعالة <span class="text-hospital-text-3">(اختياري)</span></label>
                    <input v-model="productForm.generic_name" class="input-field" placeholder="مثال: موكسيفلوكساسين 0.5%" />
                </div>
                <div>
                    <label class="form-label">الوحدة</label>
                    <select v-model="productForm.unit" class="input-field">
                        <option v-for="u in units" :key="u.value" :value="u.value">{{ u.label }}</option>
                    </select>
                </div>
                <div>
                    <label class="form-label">حد إعادة الطلب</label>
                    <input v-model.number="productForm.min_quantity" type="number" min="0" class="input-field" />
                </div>
                <template v-if="formCategory?.has_powers">
                    <div>
                        <label class="form-label">نوع العدسة</label>
                        <select v-model="productForm.lens_type_id" class="input-field">
                            <option value="">—</option>
                            <option v-for="t in lookups.lensTypes" :key="t.id" :value="t.id">{{ t.name }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="form-label">ثابت العدسة <span class="text-hospital-text-3">(اختياري)</span></label>
                        <input v-model.number="productForm.a_constant" type="number" step="0.1" class="input-field" />
                    </div>
                    <label class="flex items-center gap-2 self-end pb-2 text-sm"><input v-model="productForm.is_toric" type="checkbox" /> عدسة توريك (فيها سلندر)</label>
                </template>
                <template v-if="canSeeCosts">
                    <div><label class="form-label">سعر الشراء الافتراضي</label><input v-model.number="productForm.default_cost" type="number" min="0" class="input-field" /></div>
                    <div><label class="form-label">سعر البيع الافتراضي</label><input v-model.number="productForm.default_price" type="number" min="0" class="input-field" /></div>
                </template>
                <div class="flex items-end gap-2 md:col-span-3">
                    <button type="button" class="btn-primary" :disabled="productForm.processing" @click="saveProduct">{{ editingProduct ? 'حفظ التعديل' : '+ إضافة صنف للدليل' }}</button>
                    <button v-if="editingProduct" type="button" class="btn-secondary" @click="resetProduct">إلغاء التعديل</button>
                </div>
            </div>

            <div v-if="canSeeCosts" class="my-4 rounded-xl border-[1.5px] border-hospital-primary-pale bg-[#fbfcff] p-3 text-sm">
                <h5 class="font-bold text-hospital-primary">💰 الأسعار</h5>
                <p class="mb-2 text-hospital-text-2">اكتب سعر الشراء وسعر البيع في الجدول مباشرة وبيتحفظوا لوحدهم. أي فاتورة شراء جديدة بتحدّث سعر الشراء بالسعر الفعلي.</p>
                <div class="flex flex-wrap items-center gap-2">
                    نسبة خصم الشراء من سعر البيع <input v-model.number="discountPercent" type="number" min="0" max="90" class="input-field !w-20 !py-1" /> %
                    <button type="button" class="btn-primary !py-1 text-xs" :disabled="!canWrite" @click="estimate">احسب أسعار الشراء الناقصة</button>
                    <span class="ms-auto font-bold text-hospital-text-2">{{ priceStat }}</span>
                </div>
            </div>

            <div class="mb-2 grid grid-cols-1 gap-2 md:grid-cols-[2fr_1fr_1fr_1fr]">
                <input v-model="search" class="input-field" placeholder="🔍 بحث في الأصناف" />
                <select v-model="filterCategory" class="input-field"><option value="">كل التصنيفات</option><option v-for="c in lookups.categories" :key="c.id" :value="c.id">{{ c.name }}</option></select>
                <select v-model="filterCompany" class="input-field"><option value="">كل الشركات</option><option v-for="c in lookups.companies" :key="c.id" :value="c.id">{{ c.name }}</option></select>
                <select v-if="canSeeCosts" v-model="filterPrice" class="input-field"><option value="">كل الأسعار</option><option value="nosale">بدون سعر بيع</option><option value="nocost">بدون سعر شراء</option></select>
            </div>
            <div class="max-h-[520px] overflow-auto">
                <table class="w-full text-sm">
                    <thead class="sticky top-0 bg-hospital-bg text-hospital-text-2">
                        <tr>
                            <th class="p-2 text-right">الكود</th><th class="p-2 text-right">الصنف</th><th class="p-2 text-right">التصنيف</th><th class="p-2 text-right">الشركة</th>
                            <th v-if="canSeeCosts" class="p-2 text-right">سعر الشراء</th><th v-if="canSeeCosts" class="p-2 text-right">سعر البيع</th><th />
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="p in products" :key="p.id" class="border-b border-hospital-border" :class="{ 'opacity-50': !p.is_active }">
                            <td class="p-2 font-mono text-xs" dir="ltr">{{ p.code }}</td>
                            <td class="p-2">
                                <b>{{ p.name }}</b>
                                <span v-if="p.lens_type_id" class="ms-1 rounded-full bg-hospital-primary-pale px-2 text-xs text-hospital-primary">{{ lensTypeName(p.lens_type_id) }}</span>
                                <span v-if="p.is_toric" class="ms-1 rounded-full bg-purple-100 px-2 text-xs text-purple-700">توريك</span>
                                <small v-if="p.generic_name" class="block text-hospital-text-3">{{ p.generic_name }}</small>
                            </td>
                            <td class="p-2">{{ categoryName(p.category_id) }}</td>
                            <td class="p-2">{{ companyName(p.company_id) }}</td>
                            <td v-if="canSeeCosts" class="p-2"><input :value="p.default_cost ?? ''" type="number" min="0" class="input-field !w-24 !py-1" :disabled="!canWrite" @change="savePrice(p, 'default_cost', ($event.target as HTMLInputElement).value)" /></td>
                            <td v-if="canSeeCosts" class="p-2"><input :value="p.default_price ?? ''" type="number" min="0" class="input-field !w-24 !py-1" :disabled="!canWrite" @change="savePrice(p, 'default_price', ($event.target as HTMLInputElement).value)" /></td>
                            <td class="whitespace-nowrap p-2 text-left">
                                <template v-if="canWrite">
                                    <button type="button" class="text-xs text-hospital-primary" @click="editProduct(p)">تعديل</button>
                                    <button type="button" class="ms-2 text-xs text-hospital-text-2" @click="router.patch(toggleProduct(p.id).url, {}, { preserveScroll: true })">{{ p.is_active ? 'إيقاف' : 'تفعيل' }}</button>
                                </template>
                            </td>
                        </tr>
                        <tr v-if="!products.length"><td colspan="7" class="p-6 text-center text-hospital-text-3">مفيش أصناف</td></tr>
                    </tbody>
                </table>
            </div>
            <p v-if="canSeeCosts" class="mt-2 text-xs text-hospital-text-3">الإجمالي: {{ products.length }} صنف — متوسط سعر البيع {{ money(products.reduce((s, p) => s + Number(p.default_price ?? 0), 0) / Math.max(1, products.length)) }}</p>
        </div>
    </div>
</template>
