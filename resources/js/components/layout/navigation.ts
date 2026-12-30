import {
    LayoutDashboard,
    Inbox,
    CalendarPlus,
    Stethoscope,
    FlaskConical,
    Scissors,
    Zap,
    Crosshair,
    UserCog,
    Wallet,
    FileSpreadsheet,
    FileUp,
    Calculator,
    BookOpen,
    Library,
    ShoppingCart,
    Building2,
    Tags,
    BarChart3,
    Archive,
    Users,
    Settings,
    Shield,
    TrendingUp,
    Scale,
    FileText,
    ClipboardList,
    PieChart,
    Truck,
    Receipt,
    ClipboardCheck,
    UserSquare2,
    CalendarCheck,
    Clock,
    ArrowLeftRight,
    MinusCircle,
    UmbrellaOff,
    Banknote,
    HeartPulse,
    BadgeDollarSign,
    Package,
    PhoneCall,
} from 'lucide-vue-next';
import type { Component } from 'vue';

export interface NavEntry {
    title: string;
    href: string;
    icon: Component;
    permission?: string;
    module?: string;
}

export interface NavGroup {
    label: string;
    icon: Component;
    items: NavEntry[];
    /** Show the items directly, without a collapsible heading. */
    flat?: boolean;
}

export const navGroups: NavGroup[] = [
    {
        label: 'الرئيسية',
        flat: true,
        icon: LayoutDashboard,
        items: [
            { title: 'لوحة التحكم', href: '/dashboard', icon: LayoutDashboard, permission: 'dashboard' },
        ],
    },
    {
        label: 'الأقسام الطبية',
        icon: HeartPulse,
        items: [
            { title: 'الحجز', href: '/booking', icon: CalendarPlus, permission: 'booking.view', module: 'booking' },
            { title: 'الكول سنتر', href: '/call-center', icon: PhoneCall, permission: 'callcenter.view', module: 'booking' },
            { title: 'العيادة', href: '/clinic', icon: Stethoscope, permission: 'clinic.view', module: 'clinic' },
            { title: 'الفحوصات', href: '/labs', icon: FlaskConical, permission: 'labs.view', module: 'labs' },
            { title: 'العمليات', href: '/surgery', icon: Scissors, permission: 'surgery.view', module: 'surgery' },
            { title: 'الليزك', href: '/lasik', icon: Zap, permission: 'lasik.view', module: 'lasik' },
            { title: 'الليزر', href: '/laser', icon: Crosshair, permission: 'laser.view', module: 'laser' },
        ],
    },
    {
        label: 'الأطباء',
        icon: UserCog,
        items: [
            { title: 'إدارة الأطباء', href: '/doctors', icon: UserCog, permission: 'doctors.view', module: 'doctors' },
            { title: 'مستحقات الأطباء', href: '/dr-claims', icon: Calculator, permission: 'drpayments.view', module: 'doctors' },
            { title: 'مدفوعات الأطباء', href: '/dr-payments', icon: Wallet, permission: 'drpayments.view', module: 'doctors' },
        ],
    },
    {
        label: 'المالية',
        icon: BadgeDollarSign,
        items: [
            { title: 'الخزنة', href: '/treasury', icon: Wallet, permission: 'treasury.view', module: 'accounting' },
            { title: 'كشف حركة الخزنة', href: '/treasury/statement', icon: FileText, permission: 'treasury.view', module: 'accounting' },
            { title: 'قيود اليومية', href: '/journal', icon: BookOpen, permission: 'journal.view', module: 'accounting' },
            { title: 'الدليل المحاسبي', href: '/accounts', icon: Library, permission: 'journal.view', module: 'accounting' },
            { title: 'ميزان المراجعة', href: '/ledger/trial-balance', icon: Scale, permission: 'reports.financial', module: 'accounting' },
            { title: 'قائمة الدخل', href: '/ledger/income-statement', icon: TrendingUp, permission: 'reports.financial', module: 'accounting' },
            { title: 'كشف الحساب', href: '/ledger/account-statement', icon: FileText, permission: 'reports.financial', module: 'accounting' },
            { title: 'مراكز التكلفة', href: '/cost-centers', icon: PieChart, permission: 'journal.view', module: 'accounting' },
        ],
    },
    {
        label: 'المخزن والخدمات',
        icon: Package,
        items: [
            { title: 'الخدمات والأسعار', href: '/services', icon: Tags, permission: 'services.view', module: 'inventory' },
            { title: 'المخزن', href: '/inventory', icon: ShoppingCart, permission: 'inventory.view', module: 'inventory' },
            { title: 'الموردون', href: '/suppliers', icon: Truck, permission: 'inventory.view', module: 'inventory' },
            { title: 'فواتير الشراء', href: '/purchases', icon: Receipt, permission: 'inventory.view', module: 'inventory' },
            { title: 'فواتير البيع', href: '/inventory?tab=sales', icon: Receipt, permission: 'inventory.view', module: 'inventory' },
            { title: 'أذون الصرف', href: '/stock-issue', icon: ClipboardList, permission: 'inventory.view', module: 'inventory' },
            { title: 'بنود المستلزمات', href: '/supply-bundles', icon: ClipboardList, permission: 'inventory.view', module: 'inventory' },
            { title: 'تسوية الجرد', href: '/stock-take', icon: ClipboardCheck, permission: 'stocktake.view', module: 'inventory' },
            { title: 'شركات التأمين', href: '/insurance', icon: Building2, permission: 'insurance.view', module: 'inventory' },
            { title: 'تحصيل مطالبات التعاقد', href: '/insurance/collection', icon: Receipt, permission: 'insurance.view', module: 'inventory' },
        ],
    },
    {
        label: 'الموارد البشرية',
        icon: Users,
        items: [
            { title: 'الموظفون', href: '/employees', icon: UserSquare2, permission: 'hr.view', module: 'hr' },
            { title: 'الحضور والانصراف', href: '/attendance', icon: CalendarCheck, permission: 'hr.view', module: 'hr' },
            { title: 'الورديات', href: '/shifts', icon: Clock, permission: 'hr.view', module: 'hr' },
            { title: 'تسليم الوردية', href: '/shift-handovers', icon: ArrowLeftRight, permission: 'hr.view', module: 'hr' },
            { title: 'الإجازات', href: '/leaves', icon: UmbrellaOff, permission: 'hr.view', module: 'hr' },
            { title: 'خصومات الموظفين', href: '/employee-deductions', icon: MinusCircle, permission: 'hr.manage', module: 'hr' },
            { title: 'الرواتب', href: '/payroll', icon: Banknote, permission: 'hr.manage', module: 'hr' },
        ],
    },
    {
        label: 'الإدارة',
        icon: Settings,
        items: [
            { title: 'التقارير', href: '/reports', icon: BarChart3, permission: 'reports.financial', module: 'reports' },
            { title: 'الأرشيف الطبي', href: '/archive', icon: Archive, permission: 'archive.view', module: 'reports' },
            { title: 'متابعة الملفات الطبية', href: '/medical-record/monitoring', icon: ClipboardList, permission: 'medical_record.manage' },
            { title: 'تصدير الوحدات', href: '/module-exports', icon: FileSpreadsheet, permission: 'users.manage' },
            { title: 'استيراد الوحدات', href: '/module-imports', icon: FileUp, permission: 'users.manage' },
            { title: 'المستخدمون', href: '/users', icon: Users, permission: 'users.manage' },
            { title: 'الأدوار والصلاحيات', href: '/roles', icon: Shield, permission: 'users.manage' },
            { title: 'طلبات العرض', href: '/demo-requests', icon: Inbox, permission: 'settings.manage' },
            { title: 'الإعدادات', href: '/settings', icon: Settings, permission: 'settings.manage' },
        ],
    },
];

/** Path part of an Inertia URL (drops the query string and hash). */
function pathOf(url: string): string {
    return url.split(/[?#]/)[0] || '/';
}

/**
 * The single nav entry that owns the given URL: the longest href that equals the
 * path or is a parent segment of it, so /treasury/statement never also lights /treasury.
 */
export function findActiveNavEntry(url: string): NavEntry | null {
    const path = pathOf(url);
    let best: NavEntry | null = null;

    for (const group of navGroups) {
        for (const item of group.items) {
            const href = pathOf(item.href);
            const matches = path === href || path.startsWith(href + '/');

            if (matches && (best === null || href.length > pathOf(best.href).length)) {
                best = item;
            }
        }
    }

    return best;
}
