export interface Option {
    value: string
    label: string
}

export interface Category {
    id: string
    name: string
    icon: string | null
    has_powers: boolean
    item_category: string
    is_active: boolean
}

export interface Company {
    id: string
    code: string
    name: string
}

export interface LensType {
    id: string
    name: string
    code: string | null
}

export interface Product {
    id: string
    category_id: string
    company_id: string | null
    lens_type_id: string | null
    code: string
    name: string
    generic_name: string | null
    a_constant: number | null
    is_toric: boolean
    is_active: boolean
    unit: string | null
    unit_label: string | null
    min_quantity: number
    default_cost: number | null
    default_price: number | null
    supplier_ids: string[]
}

export interface SupplierLite {
    id: string
    name: string
    type: string | null
    balance: number | string
    payable_account_id?: string | null
}

export interface StockLine {
    id: string
    product_id: string | null
    name: string
    code: string | null
    power: string | number | null
    cylinder: string | number | null
    axis: number | null
    lot_no: string | null
    expiry_date: string | null
    quantity: string | number
    min_quantity: string | number
    unit_cost: string | number
    sell_price: string | number
    location: string | null
    is_active: boolean
    unit?: string | null
    unit_label?: string
    supplier?: { id: string; name: string } | null
    supplier_id?: string | null
}

export interface PowerRange {
    min: number
    max: number
    step: number
}

export interface Paginated<T> {
    data: T[]
    current_page: number
    last_page: number
    total: number
    links: { url: string | null; label: string; active: boolean }[]
}

export interface StoreLookups {
    categories: Category[]
    companies: Company[]
    lensTypes: LensType[]
    products: Product[]
    suppliers: SupplierLite[]
    powerRange: PowerRange
    inStockProductIds: string[]
}

export interface StoreOptions {
    departments: Option[]
    eyes: Option[]
    units: Option[]
    payMethods: Option[]
    returnReasons: Option[]
    settlements: Option[]
    adjustKinds: Option[]
    movementTypes: Option[]
    expiryWarningDays: number
    salesPayMethods: Option[]
    salesDepartments: Option[]
}

/** "+21.50" / "-3.00" — the store's display format for lens dioptres. */
export function formatPower(value: string | number | null | undefined): string {
    if (value === null || value === undefined || value === '') {
        return ''
    }

    const n = Number(value)
    const sign = n > 0 ? '+' : n < 0 ? '-' : ''

    return sign + Math.abs(n).toFixed(2)
}

export function money(value: string | number | null | undefined): string {
    return Number(value ?? 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
}

export function num(value: string | number | null | undefined): number {
    return Number(value ?? 0)
}

/** Product label: "model — lens type" for lenses. */
export function productLabel(product: Product, lensTypes: LensType[]): string {
    const type = lensTypes.find((t) => t.id === product.lens_type_id)

    return type ? `${product.name} — ${type.name}` : product.name
}

/** Expiry status of a stock line relative to today. */
export function expiryState(expiry: string | null, warnDays: number): 'expired' | 'near' | 'ok' | null {
    if (!expiry) {
        return null
    }

    const days = Math.floor((new Date(expiry).getTime() - Date.now()) / 86_400_000)

    return days < 0 ? 'expired' : days <= warnDays ? 'near' : 'ok'
}

/** Month/year selects → "YYYY-MM-01" (end-of-month precision is enough for lens expiry). */
export function expiryFromMonthYear(month: string, year: string): string | null {
    return month && year ? `${year}-${month.padStart(2, '0')}-01` : null
}

export function today(): string {
    return new Date().toISOString().slice(0, 10)
}
