<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3'
import { computed, ref, watch } from 'vue'
import { show as showSale } from '@/actions/Modules/Inventory/Controllers/ItemSalesInvoiceController'
import { destroy as destroyInvoice } from '@/actions/Modules/Inventory/Controllers/PurchaseInvoiceController'
import AdjustModal from '@/components/inventory/store/AdjustModal.vue'
import CatalogTab from '@/components/inventory/store/CatalogTab.vue'
import EditLineModal from '@/components/inventory/store/EditLineModal.vue'
import IssueModal from '@/components/inventory/store/IssueModal.vue'
import LensExchangeModal from '@/components/inventory/store/LensExchangeModal.vue'
import OpeningStockModal from '@/components/inventory/store/OpeningStockModal.vue'
import PurchaseInvoiceModal from '@/components/inventory/store/PurchaseInvoiceModal.vue'
import SalesInvoiceModal from '@/components/inventory/store/SalesInvoiceModal.vue'
import SettingsTab from '@/components/inventory/store/SettingsTab.vue'
import SupplierPaymentModal from '@/components/inventory/store/SupplierPaymentModal.vue'
import SupplierReturnModal from '@/components/inventory/store/SupplierReturnModal.vue'
import type { Category, Company, LensType, Paginated, PowerRange, Product, StockLine, StoreOptions, SupplierLite } from '@/components/inventory/store/types'
import { expiryState, formatPower, money, num } from '@/components/inventory/store/types'
import AppLayout from '@/components/layout/AppLayout.vue'
import ModuleImportButton from '@/components/shared/ModuleImportButton.vue'
import StatCard from '@/components/shared/StatCard.vue'
import { NO_PERMISSION_TITLE, usePermissions } from '@/composables/usePermissions'
import { exportMethod as inventoryExport, importMethod as inventoryImport, importTemplate as inventoryImportTemplate, index as inventoryIndex, toggleActive } from '@/routes/inventory'
import { index as journalIndex } from '@/routes/journal'
import { accountStatement, trialBalance } from '@/routes/ledger'
import { index as suppliersIndex } from '@/routes/suppliers'

defineOptions({ layout: AppLayout })

interface Movement {
    id: string
    item_name: string
    type: string
    qty: string
    unit_cost: string
    voucher_no: string | null
    department: string | null
    patient_name: string | null
    file_no: string | null
    note: string | null
    moved_at: string
    creator?: { name: string } | null
}

interface Invoice {
    id: string
    invoice_no: string
    supplier_invoice_no: string | null
    invoice_date: string
    pay_method: string | null
    total: string
    remaining: string
    status: string
    supplier?: { name: string } | null
    items: { item_name: string; qty: string }[]
}

interface SaleRow {
    id: string
    invoice_no: string
    invoice_date: string
    customer_name: string
    customer_phone: string | null
    file_no: string | null
    pay_method: string
    subtotal: string
    discount: string
    total: string
    items: { item_name: string; qty: string }[]
    creator?: { name: string } | null
}

interface SalesData {
    invoices: Paginated<SaleRow>
    totals: { count: number; subtotal: number; discount: number; total: number; profit: number | null }
}

interface JournalRow {
    id: string
    date: string
    description: string
    reference: string | null
    source: string
    amount: string
    debit_account?: { code: string; name: string } | null
    credit_account?: { code: string; name: string } | null
}

interface Exchange {
    id: string
    exchange_no: string
    exchange_date: string
    out_value: string
    in_value: string
    notes: string | null
    party?: { name: string } | null
    items: { direction: string; item_name: string; qty: string }[]
}

interface SupplierRow extends SupplierLite {
    phone: string | null
    purchase_invoices_count: number
    purchase_invoices_sum_total: string | null
}

interface ReturnRow {
    id: string
    return_no: string
    return_date: string
    total: string
    reason: string
    settlement: string
    supplier?: { name: string } | null
}

const props = defineProps<{
    kpis: { lines: number; quantity: number; value: number; low: number; out: number; expiring: number; payables: number }
    categories: Category[]
    companies: Company[]
    lensTypes: LensType[]
    products: Product[]
    suppliers: SupplierLite[]
    powerRange: PowerRange
    inStockProductIds: string[]
    stock: Paginated<StockLine>
    stockFilters: Record<string, string>
    invoices?: Paginated<Invoice> | null
    invoiceFilters: Record<string, string>
    sales?: SalesData
    salesFilters: Record<string, string>
    supplierList?: SupplierRow[] | null
    returns?: ReturnRow[] | null
    exchangeParties: SupplierLite[]
    exchanges?: Exchange[]
    powerMap?: { powers: number[]; rows: { product_id: string; name: string; cells: Record<string, number>; total: number; min: number }[] }
    alerts?: { id: string; name: string; code: string | null; kind: string; quantity: number; min_quantity: number; expiry_date: string | null; days_left: number | null }[]
    movements?: Paginated<Movement>
    moveFilters: Record<string, string>
    journal?: Paginated<JournalRow> | null
    journalFilters: Record<string, string>
    doctors: { id: string; name: string }[]
    insuranceCompanies: { id: string; name: string }[]
    options: StoreOptions
    canSeeCosts: boolean
}>()

const { can } = usePermissions()

const lookups = computed(() => ({
    categories: props.categories,
    companies: props.companies,
    lensTypes: props.lensTypes,
    products: props.products,
    suppliers: props.suppliers,
    powerRange: props.powerRange,
    inStockProductIds: props.inStockProductIds,
}))
const purchaseSuppliers = computed(() => props.suppliers.filter((s) => s.type !== 'جهة تبادل عدسات'))

// ── Tabs (heavy tabs load their data on first open) ──
type Tab = 'stock' | 'sales' | 'invoices' | 'suppliers' | 'xchg' | 'acc' | 'catalog' | 'map' | 'alerts' | 'moves' | 'settings'
const tabs = computed(() => [
    { key: 'stock' as Tab, label: 'المخزون', show: true },
    { key: 'sales' as Tab, label: '🛒 فواتير البيع', show: true },
    { key: 'invoices' as Tab, label: '🧾 فواتير الشراء', show: props.canSeeCosts },
    { key: 'suppliers' as Tab, label: '🚚 الموردين', show: props.canSeeCosts },
    { key: 'xchg' as Tab, label: '🔄 استبدال العدسات', show: true },
    { key: 'acc' as Tab, label: '📊 الحسابات', show: props.canSeeCosts },
    { key: 'catalog' as Tab, label: '📚 دليل الأصناف والشركات', show: true },
    { key: 'map' as Tab, label: 'خريطة الباورات', show: true },
    { key: 'alerts' as Tab, label: `التنبيهات (${props.kpis.low + props.kpis.expiring})`, show: true },
    { key: 'moves' as Tab, label: 'حركة المخزن', show: true },
    { key: 'settings' as Tab, label: 'الإعدادات', show: can('inventory.settings') },
].filter((t) => t.show))

const tabProps: Partial<Record<Tab, string[]>> = {
    sales: ['sales'],
    invoices: ['invoices'],
    suppliers: ['supplierList', 'returns'],
    xchg: ['exchanges', 'exchangeParties'],
    acc: ['journal'],
    map: ['powerMap'],
    alerts: ['alerts'],
    moves: ['movements'],
}

/** `?tab=` opens a tab directly (e.g. the old /item-sales link lands on the sales tab). */
const initialTab = new URLSearchParams(window.location.search).get('tab') as Tab | null
const tab = ref<Tab>(initialTab && tabs.value.some((t) => t.key === initialTab) ? initialTab : 'stock')

if (tab.value !== 'stock') {
    const only = tabProps[tab.value]

    if (only && only.some((p) => props[p as keyof typeof props] === undefined)) {
        router.reload({ only })
    }
}

watch(tab, (t) => {
    const only = tabProps[t]

    if (only && only.some((p) => props[p as keyof typeof props] === undefined)) {
        router.reload({ only })
    }
})

// ── Modals ──
const showPurchase = ref(false)
const showSale = ref(false)
const showIssue = ref(false)
const showPay = ref(false)
const showReturn = ref(false)
const showExchange = ref(false)
const showOpening = ref(false)
const showAdjust = ref(false)
const showEdit = ref(false)
const editLine = ref<StockLine | null>(null)
const adjustLine = ref<StockLine | null>(null)
const paySupplierId = ref('')

function openEdit(line: StockLine) {
    editLine.value = line
    showEdit.value = true
}

function toggleLine(line: StockLine) {
    router.patch(toggleActive(line.id).url, { is_active: !line.is_active }, { preserveScroll: true, only: ['stock', 'kpis', 'inStockProductIds', 'flash', 'errors'] })
}

/** The export follows the stock tab's current filters. */
const exportUrl = computed(() => inventoryExport({
    query: Object.fromEntries(Object.entries(stockFilter.value).filter(([, v]) => v !== '' && v !== null)),
}).url)

function openAdjust(line: StockLine) {
    adjustLine.value = line
    showAdjust.value = true
}

function openPay(supplierId = '') {
    paySupplierId.value = supplierId
    showPay.value = true
}

// ── Filters (server-side) ──
const stockFilter = ref({ search: '', category_id: '', company_id: '', supplier_id: '', power: '', status: '', ...props.stockFilters })
const moveFilter = ref({ m_search: '', m_type: '', m_category_id: '', m_from: '', m_to: '', ...props.moveFilters })
const invoiceFilter = ref({ i_search: '', i_supplier_id: '', i_from: '', i_to: '', ...props.invoiceFilters })
const salesFilter = ref({ s_search: '', s_from: '', s_to: '', ...props.salesFilters })
const journalFilter = ref({ j_search: '', j_source: '', j_from: '', j_to: '', ...props.journalFilters })
const mapAll = ref(false)

let timer: ReturnType<typeof setTimeout> | undefined
function applyFilters(only: string[]) {
    clearTimeout(timer)
    timer = setTimeout(() => {
        const query = Object.fromEntries(
            Object.entries({ ...stockFilter.value, ...moveFilter.value, ...invoiceFilter.value, ...salesFilter.value, ...journalFilter.value, map_all: mapAll.value ? 1 : '' })
                .filter(([, v]) => v !== '' && v !== null),
        )
        router.get(inventoryIndex().url, query, { only, preserveState: true, preserveScroll: true, replace: true })
    }, 300)
}

watch(stockFilter, () => applyFilters(['stock', 'stockFilters']), { deep: true })
watch(moveFilter, () => applyFilters(['movements', 'moveFilters']), { deep: true })
watch(invoiceFilter, () => applyFilters(['invoices', 'invoiceFilters']), { deep: true })
watch(salesFilter, () => applyFilters(['sales', 'salesFilters']), { deep: true })
watch(journalFilter, () => applyFilters(['journal', 'journalFilters']), { deep: true })
watch(mapAll, () => applyFilters(['powerMap']))

function goToPage(url: string | null, only: string[]) {
    if (url) {
        router.get(url, {}, { only, preserveState: true, preserveScroll: true })
    }
}

function cancelInvoice(invoice: Invoice) {
    if (window.confirm(`إلغاء الفاتورة ${invoice.invoice_no} وعكس القيد بتاعها؟`)) {
        router.delete(destroyInvoice(invoice.id).url, { preserveScroll: true, only: ['invoices', 'kpis', 'stock', 'suppliers', 'flash', 'errors'] })
    }
}

// ── Display helpers ──
const categoryOf = (line: StockLine) => props.categories.find((c) => c.id === props.products.find((p) => p.id === line.product_id)?.category_id)
const companyOf = (line: StockLine) => props.companies.find((c) => c.id === props.products.find((p) => p.id === line.product_id)?.company_id)

function lineStatus(line: StockLine): { label: string; cls: string } {
    if (!line.is_active) {
        return { label: 'موقوف', cls: 'bg-hospital-bg text-hospital-text-3' }
    }

    const exp = expiryState(line.expiry_date, props.options.expiryWarningDays)

    if (exp === 'expired') {
        return { label: 'منتهي', cls: 'bg-hospital-danger-pale text-hospital-danger' }
    }

    if (num(line.quantity) <= 0) {
        return { label: 'نفد', cls: 'bg-hospital-danger-pale text-hospital-danger' }
    }

    if (exp === 'near') {
        return { label: 'قرب ينتهي', cls: 'bg-hospital-warning-pale text-amber-700' }
    }

    if (num(line.min_quantity) > 0 && num(line.quantity) <= num(line.min_quantity)) {
        return { label: 'رصيد قليل', cls: 'bg-hospital-warning-pale text-amber-700' }
    }

    return { label: 'متوفر', cls: 'bg-hospital-success-pale text-hospital-success' }
}

const movementLabel = (type: string) => props.options.movementTypes.find((t) => t.value === type)?.label ?? type
const departmentLabel = (value: string | null) => props.options.departments.find((d) => d.value === value)?.label ?? ''
const payLabel = (value: string | null) => props.options.payMethods.find((m) => m.value === value)?.label ?? '—'
const salePayLabel = (value: string) => props.options.salesPayMethods.find((m) => m.value === value)?.label ?? value
const reasonLabel = (value: string) => props.options.returnReasons.find((r) => r.value === value)?.label ?? value
const settlementLabel = (value: string) => props.options.settlements.find((s) => s.value === value)?.label ?? value

const alertKinds: Record<string, { label: string; cls: string }> = {
    expired: { label: 'منتهي الصلاحية', cls: 'bg-hospital-danger-pale text-hospital-danger' },
    expiring: { label: 'قرب ينتهي', cls: 'bg-hospital-warning-pale text-amber-700' },
    zero: { label: 'نفد', cls: 'bg-hospital-danger-pale text-hospital-danger' },
    low: { label: 'رصيد قليل', cls: 'bg-hospital-warning-pale text-amber-700' },
}

function mapCell(qty: number | undefined, min: number): string {
    if (!qty) {
        return 'text-hospital-text-3 font-normal'
    }

    return qty <= Math.max(1, min) ? 'bg-hospital-warning-pale text-amber-700' : 'bg-hospital-success-pale text-hospital-success'
}

const th = 'whitespace-nowrap border-b border-hospital-border bg-hospital-bg p-2 text-right font-semibold text-hospital-text-2'
const td = 'whitespace-nowrap border-b border-hospital-border p-2'
const btn = 'rounded-lg px-4 py-2 text-sm font-semibold transition hover:brightness-95 disabled:cursor-not-allowed disabled:opacity-50'
</script>

<template>
    <div class="mx-auto max-w-[1400px] p-5" dir="rtl">
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-2xl font-bold">📦 المخزن</h2>
                <small class="text-hospital-text-2">كل الأصناف بالاختيار — عدسات، أدوية، قطرات، فيسكو، خيوط، مستلزمات...</small>
            </div>
            <div class="flex flex-wrap gap-2">
                <button v-if="canSeeCosts" :class="[btn, 'bg-hospital-primary text-white']" :disabled="!can('purchases.create')" :title="can('purchases.create') ? undefined : NO_PERMISSION_TITLE" @click="showPurchase = true">🧾 فاتورة شراء</button>
                <button :class="[btn, 'bg-hospital-accent text-white']" :disabled="!can('item_sales.create')" :title="can('item_sales.create') ? undefined : NO_PERMISSION_TITLE" @click="showSale = true">🛒 فاتورة بيع</button>
                <button :class="[btn, 'bg-hospital-success text-white']" :disabled="!can('stock_issue.write')" :title="can('stock_issue.write') ? undefined : NO_PERMISSION_TITLE" @click="showIssue = true">📄 إذن صرف</button>
                <template v-if="canSeeCosts">
                    <button :class="[btn, 'border border-hospital-border bg-white']" :disabled="!can('suppliers.pay')" @click="openPay()">💵 سداد مورد</button>
                    <button :class="[btn, 'border border-hospital-border bg-white']" :disabled="!can('supplier_returns.create')" @click="showReturn = true">↩ مرتجع لمورد</button>
                    <button :class="[btn, 'border border-hospital-border bg-white']" :disabled="!can('inventory.write')" @click="showOpening = true">+ رصيد افتتاحي</button>
                </template>
                <button :class="[btn, 'border border-hospital-border bg-white']" :disabled="!can('lens_exchange.create')" @click="showExchange = true">🔄 استبدال عدسات</button>
                <a :class="[btn, 'border border-hospital-border bg-white']" :href="exportUrl">⬇ تصدير إكسل</a>
                <ModuleImportButton permission="inventory.write" label="المخزون" :template-url="inventoryImportTemplate().url" :import-url="inventoryImport().url" />
            </div>
        </div>

        <div class="mb-4 grid grid-cols-2 gap-3 md:grid-cols-3 lg:grid-cols-6">
            <StatCard label="سطور متوفرة" :value="kpis.lines" color="primary" />
            <StatCard label="إجمالي القطع" :value="kpis.quantity" color="accent" />
            <StatCard v-if="canSeeCosts" label="قيمة المخزون (ج)" :value="money(kpis.value)" color="success" />
            <StatCard label="رصيد قليل" :value="kpis.low" color="warning" />
            <StatCard label="قرب/منتهي الصلاحية" :value="kpis.expiring" color="danger" />
            <StatCard v-if="canSeeCosts" label="مستحق للموردين (ج)" :value="money(kpis.payables)" color="danger" />
        </div>

        <div class="mb-3 flex flex-wrap gap-1 border-b-2 border-hospital-border">
            <button
                v-for="t in tabs"
                :key="t.key"
                type="button"
                class="-mb-0.5 border-b-[3px] px-4 py-2.5 font-semibold"
                :class="tab === t.key ? 'border-hospital-primary text-hospital-primary' : 'border-transparent text-hospital-text-2'"
                @click="tab = t.key"
            >
                {{ t.label }}
            </button>
        </div>

        <!-- ═════ المخزون ═════ -->
        <section v-if="tab === 'stock'" class="rounded-xl border border-hospital-border bg-hospital-surface p-3">
            <div class="mb-3 flex flex-wrap gap-1.5">
                <span class="cursor-pointer rounded-full border-[1.5px] px-3.5 py-1.5 text-[13px] font-semibold" :class="!stockFilter.category_id ? 'border-hospital-primary bg-hospital-primary text-white' : 'border-hospital-border'" @click="stockFilter.category_id = ''">الكل</span>
                <span
                    v-for="c in categories"
                    :key="c.id"
                    class="cursor-pointer rounded-full border-[1.5px] px-3.5 py-1.5 text-[13px] font-semibold"
                    :class="stockFilter.category_id === c.id ? 'border-hospital-primary bg-hospital-primary text-white' : 'border-hospital-border'"
                    @click="stockFilter.category_id = c.id"
                >{{ c.icon }} {{ c.name }}</span>
            </div>
            <div class="mb-3 grid grid-cols-2 gap-2 md:grid-cols-[2fr_1fr_1fr_1fr_1fr]">
                <input v-model="stockFilter.search" class="input-field" placeholder="🔍 بحث: صنف، كود، تشغيلة، باركود..." />
                <select v-model="stockFilter.company_id" class="input-field"><option value="">كل الشركات</option><option v-for="c in companies" :key="c.id" :value="c.id">{{ c.name }}</option></select>
                <select v-model="stockFilter.supplier_id" class="input-field"><option value="">كل الموردين</option><option v-for="s in purchaseSuppliers" :key="s.id" :value="s.id">{{ s.name }}</option></select>
                <input v-model="stockFilter.power" type="number" step="0.25" dir="ltr" class="input-field" placeholder="الباور" />
                <select v-model="stockFilter.status" class="input-field">
                    <option value="">كل الحالات</option><option value="ok">متوفر</option><option value="low">رصيد قليل</option><option value="zero">نفد</option><option value="exp">قرب/منتهي الصلاحية</option><option value="inactive">موقوف</option>
                </select>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-[13px]">
                    <thead>
                        <tr>
                            <th :class="th">الكود</th><th :class="th">الصنف</th><th :class="th">التصنيف</th><th :class="th">الشركة</th><th :class="th">الباور</th>
                            <th :class="th">التشغيلة</th><th :class="th">الصلاحية</th><th :class="th">الكمية</th>
                            <th v-if="canSeeCosts" :class="th">التكلفة</th><th v-if="canSeeCosts" :class="th">سعر البيع</th>
                            <th :class="th">المورد</th><th :class="th">الحالة</th><th :class="th" />
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="line in stock.data" :key="line.id" class="hover:bg-[#fafbfd]">
                            <td :class="[td, 'font-mono text-xs']" dir="ltr">{{ line.code }}</td>
                            <td :class="td"><b>{{ line.name }}</b><small v-if="line.location" class="block text-hospital-text-3">{{ line.location }}</small></td>
                            <td :class="td">{{ categoryOf(line)?.name ?? '—' }}</td>
                            <td :class="td">{{ companyOf(line)?.name ?? '—' }}</td>
                            <td :class="[td, 'font-mono font-bold']" dir="ltr">{{ formatPower(line.power) }}<span v-if="line.cylinder"> / {{ formatPower(line.cylinder) }}×{{ line.axis }}</span></td>
                            <td :class="td">{{ line.lot_no || '—' }}</td>
                            <td :class="td">{{ line.expiry_date?.slice(0, 10) || '—' }}</td>
                            <td :class="[td, 'font-bold']">{{ num(line.quantity) }} <small class="font-normal text-hospital-text-3">{{ line.unit_label }}</small></td>
                            <td v-if="canSeeCosts" :class="[td, 'font-mono']">{{ money(line.unit_cost) }}</td>
                            <td v-if="canSeeCosts" :class="[td, 'font-mono']">{{ money(line.sell_price) }}</td>
                            <td :class="td">{{ line.supplier?.name ?? '—' }}</td>
                            <td :class="td"><span class="rounded-full px-2.5 py-0.5 text-xs font-semibold" :class="lineStatus(line).cls">{{ lineStatus(line).label }}</span></td>
                            <td :class="td">
                                <div class="flex gap-1">
                                    <button v-if="can('stocktake.adjust') && line.is_active" type="button" class="rounded-md border border-hospital-border px-2 py-1 text-xs" @click="openAdjust(line)">تسوية</button>
                                    <button v-if="can('inventory.write')" type="button" class="rounded-md border border-hospital-border px-2 py-1 text-xs" @click="openEdit(line)">تعديل</button>
                                    <button v-if="can('inventory.write')" type="button" class="rounded-md px-2 py-1 text-xs" :class="line.is_active ? 'bg-hospital-danger-pale text-hospital-danger' : 'bg-hospital-success-pale text-hospital-success'" @click="toggleLine(line)">{{ line.is_active ? 'إيقاف' : 'تفعيل' }}</button>
                                </div>
                            </td>
                        </tr>
                        <tr v-if="!stock.data.length"><td colspan="13" class="p-8 text-center text-hospital-text-3">مفيش أصناف</td></tr>
                    </tbody>
                </table>
            </div>
            <div v-if="stock.last_page > 1" class="mt-3 flex flex-wrap gap-1">
                <button v-for="l in stock.links" :key="l.label" type="button" class="rounded border px-2.5 py-1 text-xs" :class="l.active ? 'bg-hospital-primary text-white' : ''" :disabled="!l.url" @click="goToPage(l.url, ['stock'])" v-html="l.label" />
            </div>
        </section>

        <!-- ═════ فواتير البيع ═════ -->
        <section v-else-if="tab === 'sales'" class="rounded-xl border border-hospital-border bg-hospital-surface p-3">
            <div class="mb-3 grid grid-cols-2 gap-2 md:grid-cols-[2fr_1fr_1fr]">
                <input v-model="salesFilter.s_search" class="input-field" placeholder="🔍 رقم فاتورة، عميل، تليفون، رقم ملف، صنف..." />
                <input v-model="salesFilter.s_from" type="date" class="input-field" />
                <input v-model="salesFilter.s_to" type="date" class="input-field" />
            </div>
            <div v-if="!sales" class="h-40 animate-pulse rounded-lg bg-hospital-bg" />
            <template v-else>
                <div class="mb-3 grid grid-cols-2 gap-3 md:grid-cols-4">
                    <StatCard label="عدد الفواتير" :value="sales.totals.count" color="primary" />
                    <StatCard label="الخصومات (ج)" :value="money(sales.totals.discount)" color="warning" />
                    <StatCard label="صافي المبيعات (ج)" :value="money(sales.totals.total)" color="success" />
                    <StatCard v-if="sales.totals.profit !== null" label="مجمل الربح (ج)" :value="money(sales.totals.profit)" color="accent" />
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-[13px]">
                        <thead><tr><th :class="th">رقم الفاتورة</th><th :class="th">التاريخ</th><th :class="th">العميل</th><th :class="th">الأصناف</th><th :class="th">الإجمالي</th><th :class="th">خصم</th><th :class="th">الصافي</th><th :class="th">الدفع</th><th :class="th">بواسطة</th><th :class="th" /></tr></thead>
                        <tbody>
                            <tr v-for="sale in sales.invoices.data" :key="sale.id">
                                <td :class="[td, 'font-mono font-bold text-hospital-primary']">{{ sale.invoice_no }}</td>
                                <td :class="td">{{ sale.invoice_date?.slice(0, 10) }}</td>
                                <td :class="td">
                                    <b>{{ sale.customer_name }}</b>
                                    <small v-if="sale.file_no || sale.customer_phone" class="block text-hospital-text-3">{{ [sale.file_no, sale.customer_phone].filter(Boolean).join(' — ') }}</small>
                                </td>
                                <td :class="[td, 'max-w-xs truncate']" :title="sale.items.map((i) => `${i.item_name} × ${num(i.qty)}`).join('، ')">{{ sale.items.map((i) => `${i.item_name} × ${num(i.qty)}`).join('، ') }}</td>
                                <td :class="[td, 'font-mono']">{{ money(sale.subtotal) }}</td>
                                <td :class="[td, 'font-mono']">{{ money(sale.discount) }}</td>
                                <td :class="[td, 'font-mono font-bold text-hospital-success']">{{ money(sale.total) }}</td>
                                <td :class="td">{{ salePayLabel(sale.pay_method) }}</td>
                                <td :class="td">{{ sale.creator?.name ?? '—' }}</td>
                                <td :class="td"><Link :href="showSale(sale.id).url" class="rounded-md border border-hospital-border px-2 py-1 text-xs">🖨 طباعة</Link></td>
                            </tr>
                            <tr v-if="!sales.invoices.data.length"><td colspan="10" class="p-8 text-center text-hospital-text-3">مفيش فواتير بيع في الفترة دي</td></tr>
                        </tbody>
                        <tfoot v-if="sales.invoices.data.length" class="font-bold">
                            <tr>
                                <td :class="td" colspan="4">إجمالي الفترة ({{ sales.totals.count }} فاتورة)</td>
                                <td :class="[td, 'font-mono']">{{ money(sales.totals.subtotal) }}</td>
                                <td :class="[td, 'font-mono']">{{ money(sales.totals.discount) }}</td>
                                <td :class="[td, 'font-mono text-hospital-success']">{{ money(sales.totals.total) }}</td>
                                <td :class="td" colspan="3" />
                            </tr>
                        </tfoot>
                    </table>
                    <div v-if="sales.invoices.last_page > 1" class="mt-3 flex flex-wrap gap-1">
                        <button v-for="l in sales.invoices.links" :key="l.label" type="button" class="rounded border px-2.5 py-1 text-xs" :class="l.active ? 'bg-hospital-primary text-white' : ''" :disabled="!l.url" @click="goToPage(l.url, ['sales'])" v-html="l.label" />
                    </div>
                </div>
            </template>
        </section>

        <!-- ═════ فواتير الشراء ═════ -->
        <section v-else-if="tab === 'invoices'" class="rounded-xl border border-hospital-border bg-hospital-surface p-3">
            <div class="mb-3 grid grid-cols-2 gap-2 md:grid-cols-[2fr_1fr_1fr_1fr]">
                <input v-model="invoiceFilter.i_search" class="input-field" placeholder="🔍 رقم فاتورة، صنف..." />
                <select v-model="invoiceFilter.i_supplier_id" class="input-field"><option value="">كل الموردين</option><option v-for="s in purchaseSuppliers" :key="s.id" :value="s.id">{{ s.name }}</option></select>
                <input v-model="invoiceFilter.i_from" type="date" class="input-field" />
                <input v-model="invoiceFilter.i_to" type="date" class="input-field" />
            </div>
            <div v-if="!invoices" class="h-40 animate-pulse rounded-lg bg-hospital-bg" />
            <div v-else class="overflow-x-auto">
                <table class="w-full text-[13px]">
                    <thead><tr><th :class="th">رقم الفاتورة</th><th :class="th">فاتورة المورد</th><th :class="th">التاريخ</th><th :class="th">المورد</th><th :class="th">الأصناف</th><th :class="th">الدفع</th><th :class="th">الإجمالي</th><th :class="th">المتبقي</th><th :class="th" /></tr></thead>
                    <tbody>
                        <tr v-for="inv in invoices.data" :key="inv.id">
                            <td :class="[td, 'font-mono font-bold text-hospital-primary']">{{ inv.invoice_no }}</td>
                            <td :class="td">{{ inv.supplier_invoice_no || '—' }}</td>
                            <td :class="td">{{ inv.invoice_date?.slice(0, 10) }}</td>
                            <td :class="td">{{ inv.supplier?.name ?? '—' }}</td>
                            <td :class="td">{{ inv.items.length }} سطر / {{ inv.items.reduce((s, i) => s + num(i.qty), 0) }} قطعة</td>
                            <td :class="td">{{ payLabel(inv.pay_method) }}</td>
                            <td :class="[td, 'font-mono']">{{ money(inv.total) }}</td>
                            <td :class="[td, 'font-mono']">{{ money(inv.remaining) }}</td>
                            <td :class="td"><button v-if="can('purchases.delete')" type="button" class="rounded-md bg-hospital-danger-pale px-2 py-1 text-xs text-hospital-danger" @click="cancelInvoice(inv)">إلغاء</button></td>
                        </tr>
                        <tr v-if="!invoices.data.length"><td colspan="9" class="p-8 text-center text-hospital-text-3">مفيش فواتير</td></tr>
                    </tbody>
                </table>
                <div v-if="invoices.last_page > 1" class="mt-3 flex flex-wrap gap-1">
                    <button v-for="l in invoices.links" :key="l.label" type="button" class="rounded border px-2.5 py-1 text-xs" :class="l.active ? 'bg-hospital-primary text-white' : ''" :disabled="!l.url" @click="goToPage(l.url, ['invoices'])" v-html="l.label" />
                </div>
            </div>
        </section>

        <!-- ═════ الموردين ═════ -->
        <section v-else-if="tab === 'suppliers'" class="space-y-3">
            <div class="rounded-xl border border-hospital-border bg-hospital-surface p-3">
                <div class="mb-2 flex items-center gap-2">
                    <h4 class="font-bold">🚚 الموردين</h4>
                    <Link :href="suppliersIndex().url" class="ms-auto text-sm text-hospital-primary underline">إدارة الموردين</Link>
                </div>
                <div v-if="!supplierList" class="h-40 animate-pulse rounded-lg bg-hospital-bg" />
                <table v-else class="w-full text-[13px]">
                    <thead><tr><th :class="th">المورد</th><th :class="th">التليفون</th><th :class="th">الفواتير</th><th :class="th">إجمالي المشتريات</th><th :class="th">المستحق له</th><th :class="th" /></tr></thead>
                    <tbody>
                        <tr v-for="s in supplierList" :key="s.id">
                            <td :class="[td, 'font-bold']">{{ s.name }}</td>
                            <td :class="td">{{ s.phone || '—' }}</td>
                            <td :class="td">{{ s.purchase_invoices_count }}</td>
                            <td :class="[td, 'font-mono']">{{ money(s.purchase_invoices_sum_total) }}</td>
                            <td :class="[td, 'font-mono font-bold', num(s.balance) > 0 ? 'text-hospital-danger' : '']">{{ money(s.balance) }}</td>
                            <td :class="td">
                                <button v-if="can('suppliers.pay')" type="button" class="rounded-md border border-hospital-border px-2 py-1 text-xs" @click="openPay(s.id)">💵 سداد</button>
                                <Link v-if="s.payable_account_id" :href="accountStatement({ query: { account_id: s.payable_account_id } }).url" class="ms-2 text-xs text-hospital-primary underline">كشف حساب</Link>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div class="rounded-xl border border-hospital-border bg-hospital-surface p-3">
                <h4 class="mb-2 font-bold">↩ مرتجعات المشتريات</h4>
                <table v-if="returns" class="w-full text-[13px]">
                    <thead><tr><th :class="th">الرقم</th><th :class="th">التاريخ</th><th :class="th">المورد</th><th :class="th">السبب</th><th :class="th">التسوية</th><th :class="th">القيمة</th></tr></thead>
                    <tbody>
                        <tr v-for="r in returns" :key="r.id">
                            <td :class="[td, 'font-mono text-hospital-danger']">{{ r.return_no }}</td>
                            <td :class="td">{{ r.return_date?.slice(0, 10) }}</td>
                            <td :class="td">{{ r.supplier?.name }}</td>
                            <td :class="td">{{ reasonLabel(r.reason) }}</td>
                            <td :class="td">{{ settlementLabel(r.settlement) }}</td>
                            <td :class="[td, 'font-mono']">{{ money(r.total) }}</td>
                        </tr>
                        <tr v-if="!returns.length"><td colspan="6" class="p-6 text-center text-hospital-text-3">مفيش مرتجعات</td></tr>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- ═════ استبدال العدسات ═════ -->
        <section v-else-if="tab === 'xchg'" class="space-y-3">
            <div class="rounded-xl border border-hospital-border bg-hospital-surface p-3">
                <div class="mb-2 flex items-center">
                    <h4 class="font-bold">🏥 الجهات اللي بنبدّل معاها</h4>
                    <button type="button" :class="[btn, 'ms-auto bg-hospital-success text-white']" :disabled="!can('lens_exchange.create')" @click="showExchange = true">🔄 استبدال جديد</button>
                </div>
                <table class="w-full text-[13px]">
                    <thead><tr><th :class="th">الجهة</th><th :class="th">الرصيد</th></tr></thead>
                    <tbody>
                        <tr v-for="p in exchangeParties" :key="p.id">
                            <td :class="[td, 'font-bold']">{{ p.name }}</td>
                            <td :class="td">{{ num(p.balance) < 0 ? `لينا عندهم ${money(-num(p.balance))} ج` : num(p.balance) > 0 ? `ليهم عندنا ${money(p.balance)} ج` : 'متعادلين ✓' }}</td>
                        </tr>
                        <tr v-if="!exchangeParties.length"><td colspan="2" class="p-6 text-center text-hospital-text-3">ضيف جهة من شاشة الاستبدال</td></tr>
                    </tbody>
                </table>
            </div>
            <div class="rounded-xl border border-hospital-border bg-hospital-surface p-3">
                <h4 class="mb-2 font-bold">📋 عمليات الاستبدال</h4>
                <div v-if="!exchanges" class="h-32 animate-pulse rounded-lg bg-hospital-bg" />
                <table v-else class="w-full text-[13px]">
                    <thead><tr><th :class="th">الرقم</th><th :class="th">التاريخ</th><th :class="th">الجهة</th><th :class="th">خارج</th><th :class="th">داخل</th><th :class="th">ملاحظات</th></tr></thead>
                    <tbody>
                        <tr v-for="x in exchanges" :key="x.id">
                            <td :class="[td, 'font-mono text-purple-700']">{{ x.exchange_no }}</td>
                            <td :class="td">{{ x.exchange_date?.slice(0, 10) }}</td>
                            <td :class="td">{{ x.party?.name }}</td>
                            <td :class="td">{{ x.items.filter((i) => i.direction === 'out').reduce((s, i) => s + num(i.qty), 0) }} قطعة <small v-if="canSeeCosts">({{ money(x.out_value) }})</small></td>
                            <td :class="td">{{ x.items.filter((i) => i.direction === 'in').reduce((s, i) => s + num(i.qty), 0) }} قطعة <small v-if="canSeeCosts">({{ money(x.in_value) }})</small></td>
                            <td :class="td">{{ x.notes || '—' }}</td>
                        </tr>
                        <tr v-if="!exchanges.length"><td colspan="6" class="p-6 text-center text-hospital-text-3">مفيش عمليات</td></tr>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- ═════ الحسابات ═════ -->
        <section v-else-if="tab === 'acc'" class="rounded-xl border border-hospital-border bg-hospital-surface p-3">
            <div class="mb-3 flex flex-wrap items-center gap-2 text-sm">
                <span class="text-hospital-text-2">قيود المخزن بتترحّل على دفتر اليومية الرئيسي للمستشفى:</span>
                <Link :href="trialBalance().url" class="rounded-lg border border-hospital-border px-3 py-1.5 font-semibold">ميزان المراجعة</Link>
                <Link :href="journalIndex().url" class="rounded-lg border border-hospital-border px-3 py-1.5 font-semibold">دفتر اليومية الكامل</Link>
            </div>
            <div class="mb-3 grid grid-cols-2 gap-2 md:grid-cols-[2fr_1fr_1fr_1fr]">
                <input v-model="journalFilter.j_search" class="input-field" placeholder="🔍 بيان، مرجع..." />
                <select v-model="journalFilter.j_source" class="input-field">
                    <option value="">كل قيود المخزن</option>
                    <option value="purchase">فواتير شراء</option><option value="supplies_used">صرف</option><option value="supplier_payment">سداد موردين</option>
                    <option value="purchase_return">مرتجع مشتريات</option><option value="lens_exchange">استبدال عدسات</option><option value="stock_adjustment">تسويات</option>
                    <option value="opening_balance">أرصدة افتتاحية</option><option value="reversal">إلغاء / عكس</option>
                </select>
                <input v-model="journalFilter.j_from" type="date" class="input-field" />
                <input v-model="journalFilter.j_to" type="date" class="input-field" />
            </div>
            <div v-if="!journal" class="h-40 animate-pulse rounded-lg bg-hospital-bg" />
            <div v-else class="overflow-x-auto">
                <table class="w-full text-[13px]">
                    <thead><tr><th :class="th">التاريخ</th><th :class="th">المرجع</th><th :class="th">البيان</th><th :class="th">من حـ/ (مدين)</th><th :class="th">إلى حـ/ (دائن)</th><th :class="th">المبلغ</th></tr></thead>
                    <tbody>
                        <tr v-for="je in journal.data" :key="je.id">
                            <td :class="td">{{ je.date?.slice(0, 10) }}</td>
                            <td :class="[td, 'font-mono text-xs']">{{ je.reference }}</td>
                            <td :class="[td, 'max-w-md truncate whitespace-normal']" :title="je.description">{{ je.description }}</td>
                            <td :class="td">{{ je.debit_account?.code }} — {{ je.debit_account?.name }}</td>
                            <td :class="td">{{ je.credit_account?.code }} — {{ je.credit_account?.name }}</td>
                            <td :class="[td, 'font-mono font-bold']">{{ money(je.amount) }}</td>
                        </tr>
                        <tr v-if="!journal.data.length"><td colspan="6" class="p-8 text-center text-hospital-text-3">مفيش قيود</td></tr>
                    </tbody>
                </table>
                <div v-if="journal.last_page > 1" class="mt-3 flex flex-wrap gap-1">
                    <button v-for="l in journal.links" :key="l.label" type="button" class="rounded border px-2.5 py-1 text-xs" :class="l.active ? 'bg-hospital-primary text-white' : ''" :disabled="!l.url" @click="goToPage(l.url, ['journal'])" v-html="l.label" />
                </div>
            </div>
        </section>

        <!-- ═════ دليل الأصناف ═════ -->
        <CatalogTab v-else-if="tab === 'catalog'" :lookups="lookups" :units="options.units" :can-see-costs="canSeeCosts" :can-write="can('inventory.catalog.write')" />

        <!-- ═════ خريطة الباورات ═════ -->
        <section v-else-if="tab === 'map'" class="rounded-xl border border-hospital-border bg-hospital-surface p-3">
            <div class="mb-2 flex items-center">
                <span class="text-hospital-text-2">الكمية المتاحة من كل باور لكل موديل عدسة</span>
                <label class="ms-auto text-sm"><input v-model="mapAll" type="checkbox" /> اعرض كل الباورات (حتى الفاضية)</label>
            </div>
            <div v-if="!powerMap" class="h-40 animate-pulse rounded-lg bg-hospital-bg" />
            <div v-else class="overflow-x-auto">
                <table class="w-full text-center text-[13px]">
                    <thead>
                        <tr>
                            <th :class="[th, 'sticky right-0 z-10 !text-right']">الموديل</th>
                            <th v-for="p in powerMap.powers" :key="p" :class="[th, '!text-center font-mono']" dir="ltr">{{ formatPower(p) }}</th>
                            <th :class="th">الإجمالي</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in powerMap.rows" :key="row.product_id">
                            <td :class="[td, 'sticky right-0 bg-hospital-surface text-right font-bold']">{{ row.name }}</td>
                            <td v-for="p in powerMap.powers" :key="p" :class="td">
                                <span class="block rounded-md py-1 font-bold" :class="mapCell(row.cells[p.toFixed(2)], row.min)">{{ row.cells[p.toFixed(2)] || '·' }}</span>
                            </td>
                            <td :class="[td, 'font-bold']">{{ row.total }}</td>
                        </tr>
                        <tr v-if="!powerMap.rows.length"><td :colspan="powerMap.powers.length + 2" class="p-8 text-hospital-text-3">مفيش عدسات في المخزن</td></tr>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- ═════ التنبيهات ═════ -->
        <section v-else-if="tab === 'alerts'" class="rounded-xl border border-hospital-border bg-hospital-surface p-3">
            <div v-if="!alerts" class="h-40 animate-pulse rounded-lg bg-hospital-bg" />
            <table v-else class="w-full text-[13px]">
                <thead><tr><th :class="th">التنبيه</th><th :class="th">الكود</th><th :class="th">الصنف</th><th :class="th">الرصيد</th><th :class="th">حد الطلب</th><th :class="th">الصلاحية</th></tr></thead>
                <tbody>
                    <tr v-for="a in alerts" :key="a.id">
                        <td :class="td"><span class="rounded-full px-2.5 py-0.5 text-xs font-semibold" :class="alertKinds[a.kind].cls">{{ alertKinds[a.kind].label }}</span></td>
                        <td :class="[td, 'font-mono text-xs']" dir="ltr">{{ a.code }}</td>
                        <td :class="[td, 'font-bold']">{{ a.name }}</td>
                        <td :class="td">{{ a.quantity }}</td>
                        <td :class="td">{{ a.min_quantity }}</td>
                        <td :class="td">{{ a.expiry_date ?? '—' }} <small v-if="a.days_left !== null" class="text-hospital-text-3">({{ a.days_left < 0 ? `منتهي من ${-a.days_left} يوم` : `باقي ${a.days_left} يوم` }})</small></td>
                    </tr>
                    <tr v-if="!alerts.length"><td colspan="6" class="p-8 text-center text-hospital-text-3">مفيش تنبيهات ✓</td></tr>
                </tbody>
            </table>
        </section>

        <!-- ═════ حركة المخزن ═════ -->
        <section v-else-if="tab === 'moves'" class="rounded-xl border border-hospital-border bg-hospital-surface p-3">
            <div class="mb-3 grid grid-cols-2 gap-2 md:grid-cols-[2fr_1fr_1fr_1fr_1fr]">
                <input v-model="moveFilter.m_search" class="input-field" placeholder="🔍 صنف، رقم إذن، مريض، رقم ملف..." />
                <select v-model="moveFilter.m_category_id" class="input-field"><option value="">كل التصنيفات</option><option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option></select>
                <select v-model="moveFilter.m_type" class="input-field"><option value="">كل الحركات</option><option v-for="t in options.movementTypes" :key="t.value" :value="t.value">{{ t.label }}</option></select>
                <input v-model="moveFilter.m_from" type="date" class="input-field" />
                <input v-model="moveFilter.m_to" type="date" class="input-field" />
            </div>
            <div v-if="!movements" class="h-40 animate-pulse rounded-lg bg-hospital-bg" />
            <div v-else class="overflow-x-auto">
                <table class="w-full text-[13px]">
                    <thead><tr><th :class="th">التاريخ</th><th :class="th">الحركة</th><th :class="th">المستند</th><th :class="th">الصنف</th><th :class="th">الكمية</th><th v-if="canSeeCosts" :class="th">التكلفة</th><th :class="th">القسم / المريض</th><th :class="th">ملاحظات</th><th :class="th">بواسطة</th></tr></thead>
                    <tbody>
                        <tr v-for="m in movements.data" :key="m.id">
                            <td :class="td">{{ m.moved_at?.slice(0, 10) }}</td>
                            <td :class="td"><span class="rounded-full px-2.5 py-0.5 text-xs font-semibold" :class="num(m.qty) > 0 ? 'bg-hospital-success-pale text-hospital-success' : 'bg-hospital-danger-pale text-hospital-danger'">{{ movementLabel(m.type) }}</span></td>
                            <td :class="[td, 'font-mono text-xs']">{{ m.voucher_no || '—' }}</td>
                            <td :class="[td, 'font-bold']">{{ m.item_name }}</td>
                            <td :class="[td, 'font-mono font-bold']" dir="ltr">{{ num(m.qty) > 0 ? '+' : '' }}{{ num(m.qty) }}</td>
                            <td v-if="canSeeCosts" :class="[td, 'font-mono']">{{ money(m.unit_cost) }}</td>
                            <td :class="td">{{ departmentLabel(m.department) }}<span v-if="m.patient_name"> — {{ m.patient_name }}</span><small v-if="m.file_no" class="text-hospital-text-3"> ({{ m.file_no }})</small></td>
                            <td :class="[td, 'max-w-xs truncate']" :title="m.note ?? ''">{{ m.note || '—' }}</td>
                            <td :class="td">{{ m.creator?.name ?? '—' }}</td>
                        </tr>
                        <tr v-if="!movements.data.length"><td colspan="9" class="p-8 text-center text-hospital-text-3">مفيش حركات</td></tr>
                    </tbody>
                </table>
                <div v-if="movements.last_page > 1" class="mt-3 flex flex-wrap gap-1">
                    <button v-for="l in movements.links" :key="l.label" type="button" class="rounded border px-2.5 py-1 text-xs" :class="l.active ? 'bg-hospital-primary text-white' : ''" :disabled="!l.url" @click="goToPage(l.url, ['movements'])" v-html="l.label" />
                </div>
            </div>
        </section>

        <!-- ═════ الإعدادات ═════ -->
        <SettingsTab v-else-if="tab === 'settings'" :lookups="lookups" :departments="options.departments" :units="options.units" />

        <SalesInvoiceModal v-model="showSale" :lookups="lookups" :pay-methods="options.salesPayMethods" :departments="options.salesDepartments" />
        <PurchaseInvoiceModal v-if="canSeeCosts" v-model="showPurchase" :lookups="lookups" :pay-methods="options.payMethods" />
        <IssueModal v-model="showIssue" :lookups="lookups" :departments="options.departments" :eyes="options.eyes" :doctors="doctors" :insurance-companies="insuranceCompanies" />
        <SupplierPaymentModal v-if="canSeeCosts" v-model="showPay" :suppliers="purchaseSuppliers" :supplier-id="paySupplierId" />
        <SupplierReturnModal v-if="canSeeCosts" v-model="showReturn" :suppliers="purchaseSuppliers" :reasons="options.returnReasons" :settlements="options.settlements" />
        <LensExchangeModal v-model="showExchange" :lookups="lookups" :parties="exchangeParties" />
        <OpeningStockModal v-if="canSeeCosts" v-model="showOpening" :lookups="lookups" />
        <EditLineModal v-model="showEdit" :line="editLine" :units="options.units" :suppliers="purchaseSuppliers" :can-see-costs="canSeeCosts" />
        <AdjustModal v-model="showAdjust" :line="adjustLine" :kinds="options.adjustKinds" :departments="options.departments" />
    </div>
</template>
