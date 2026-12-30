<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { Save, Trash2, AlertTriangle } from 'lucide-vue-next';
import { ref } from 'vue';

interface Setting {
    key: string;
    value: string | null;
    group: string;
}

interface SystemModuleOption {
    value: string;
    label: string;
    enabled: boolean;
}

interface BookingStatusOption {
    value: string;
    label: string;
    visible: boolean;
}

const props = defineProps<{
    allSettings: Record<string, Setting>;
    hospitalLogoUrl: string | null;
    systemModules: SystemModuleOption[];
    bookingStatuses: BookingStatusOption[];
}>();

const form = ref<Record<string, string>>({});
Object.values(props.allSettings).forEach((s) => {
    form.value[s.key] = s.value ?? '';
});

const logoPreview = ref<string | null>(props.hospitalLogoUrl);
const logoFile = ref<File | null>(null);
const uploadingLogo = ref(false);

const showWipeModal = ref(false);
const wiping = ref(false);

function confirmWipe() {
    wiping.value = true;
    router.delete('/settings/wipe-bookings', {
        preserveScroll: true,
        onFinish: () => {
            wiping.value = false;
            showWipeModal.value = false;
        },
    });
}

function onLogoSelected(e: Event) {
    const file = (e.target as HTMLInputElement).files?.[0] ?? null;
    logoFile.value = file;

    if (file) {
        logoPreview.value = URL.createObjectURL(file);
    }
}

function uploadLogo() {
    if (!logoFile.value) {
        return;
    }

    uploadingLogo.value = true;
    router.post(
        '/settings/logo',
        { logo: logoFile.value },
        {
            forceFormData: true,
            preserveScroll: true,
            onFinish: () => {
                uploadingLogo.value = false;
                logoFile.value = null;
            },
        },
    );
}

function moduleKey(module: string): string {
    return `module_enabled_${module}`;
}

function bookingStatusKey(status: string): string {
    return `booking_status_visible_${status}`;
}

props.systemModules.forEach((m) => {
    form.value[moduleKey(m.value)] = form.value[moduleKey(m.value)] ?? (m.enabled ? 'true' : 'false');
});

props.bookingStatuses.forEach((s) => {
    form.value[bookingStatusKey(s.value)] = form.value[bookingStatusKey(s.value)] ?? (s.visible ? 'true' : 'false');
});

function submit() {
    const payload = Object.entries(form.value).map(([key, value]) => ({ key, value }));
    router.post('/settings', { settings: payload });
}

function val(key: string): string {
    return form.value[key] ?? '';
}

function isModuleEnabled(module: string): boolean {
    return form.value[moduleKey(module)] !== 'false';
}

function toggleModule(module: string): void {
    form.value[moduleKey(module)] = isModuleEnabled(module) ? 'false' : 'true';
}

function isBookingStatusVisible(status: string): boolean {
    return form.value[bookingStatusKey(status)] !== 'false';
}

function toggleBookingStatus(status: string): void {
    form.value[bookingStatusKey(status)] = isBookingStatusVisible(status) ? 'false' : 'true';
}
</script>

<template>
    <Head title="إعدادات النظام" />

    <!-- ── Page header ── -->
    <div class="mb-5 flex items-center justify-between">
        <div>
            <h2 class="text-base font-bold text-hospital-text">⚙️ إعدادات النظام</h2>
            <p class="mt-0.5 text-xs text-hospital-text-3">إعدادات المستشفى والنظام المالي والبيئة</p>
        </div>
        <button
            class="flex items-center gap-1.5 rounded-lg bg-hospital-primary px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-hospital-primary/90"
            @click="submit"
        >
            <Save class="h-4 w-4" />
            💾 حفظ الإعدادات
        </button>
    </div>

    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">

        <!-- ── Hospital Info ── -->
        <div class="settings-section">
            <div class="settings-title">🏥 بيانات المستشفى</div>
            <div class="settings-grid">
                <div class="fg col-span-2">
                    <label>شعار المستشفى</label>
                    <div class="flex items-center gap-3">
                        <div class="flex h-14 w-14 items-center justify-center overflow-hidden rounded-lg border border-hospital-border bg-hospital-bg">
                            <img v-if="logoPreview" :src="logoPreview" alt="" class="h-full w-full object-cover" />
                            <span v-else class="text-xs text-hospital-text-3">لا يوجد</span>
                        </div>
                        <input type="file" accept="image/*" class="s-input" @change="onLogoSelected" />
                        <button
                            type="button"
                            class="rounded-lg bg-hospital-primary px-3 py-2 text-xs font-medium text-white disabled:opacity-60"
                            :disabled="!logoFile || uploadingLogo"
                            @click="uploadLogo"
                        >
                            رفع الشعار
                        </button>
                    </div>
                </div>
                <div class="fg col-span-2">
                    <label>اسم المستشفى</label>
                    <input v-model="form['hospital_name']" type="text" class="s-input" placeholder="مستشفى النور" />
                </div>
                <div class="fg">
                    <label>التخصص</label>
                    <input v-model="form['hospital_specialty']" type="text" class="s-input" placeholder="طب وجراحة العيون" />
                </div>
                <div class="fg">
                    <label>رقم التليفون</label>
                    <input v-model="form['hospital_phone']" type="tel" class="s-input" placeholder="086-xxxxxxx" />
                </div>
                <div class="fg col-span-2">
                    <label>العنوان</label>
                    <input v-model="form['hospital_address']" type="text" class="s-input" placeholder="المنيا، مصر" />
                </div>
                <div class="fg">
                    <label>البريد الإلكتروني</label>
                    <input v-model="form['hospital_email']" type="email" class="s-input" placeholder="info@hospital.com" />
                </div>
                <div class="fg">
                    <label>الرقم الضريبي</label>
                    <input v-model="form['hospital_tax_no']" type="text" class="s-input" placeholder="الرقم الضريبي" />
                </div>
                <div class="fg col-span-2 info-box">
                    <span>🌐</span>
                    <span>البيانات التالية تظهر للزوار في الصفحة الرئيسية العامة، واترك الحقل فارغًا لإخفائه.</span>
                </div>
                <div class="fg col-span-2">
                    <label for="hospital_about">نبذة عن المستشفى</label>
                    <textarea id="hospital_about" v-model="form['hospital_about']" rows="3" class="s-input" />
                </div>
                <div class="fg">
                    <label for="hospital_whatsapp">رقم الواتساب</label>
                    <input id="hospital_whatsapp" v-model="form['hospital_whatsapp']" type="tel" class="s-input" placeholder="01xxxxxxxxx" />
                </div>
                <div class="fg">
                    <label for="hospital_working_hours">مواعيد العمل</label>
                    <input id="hospital_working_hours" v-model="form['hospital_working_hours']" type="text" class="s-input" placeholder="السبت إلى الخميس، 9 ص - 9 م" />
                </div>
                <div class="fg col-span-2">
                    <label for="hospital_map_url">رابط الموقع على الخريطة</label>
                    <input id="hospital_map_url" v-model="form['hospital_map_url']" type="url" class="s-input" dir="ltr" placeholder="https://maps.app.goo.gl/..." />
                </div>
            </div>
        </div>

        <!-- ── Financial Settings ── -->
        <div class="settings-section">
            <div class="settings-title">💰 الإعدادات المالية</div>
            <div class="settings-grid">
                <div class="fg">
                    <label>العملة</label>
                    <select v-model="form['default_currency']" class="s-input">
                        <option value="EGP">جنيه مصري (ج)</option>
                        <option value="USD">دولار ($)</option>
                        <option value="SAR">ريال سعودي (ر.س)</option>
                    </select>
                </div>
                <div class="fg">
                    <label>نسبة الضريبة %</label>
                    <input v-model="form['tax_pct']" type="number" min="0" max="100" class="s-input" placeholder="0" />
                </div>
                <div class="fg col-span-2">
                    <label>تنسيق رقم الملف</label>
                    <select v-model="form['mrn_format']" class="s-input">
                        <option value="MRN-{year}-{seq5}">MRN-YYYY-00001</option>
                        <option value="P-{seq5}">P-00001</option>
                        <option value="{year}-{seq5}">{year}-00001</option>
                    </select>
                </div>
                <div class="fg col-span-2 info-box">
                    <span>💡</span>
                    <span>نسبة كل طبيب تُحدَّد بشكل منفرد من صفحة <strong>إدارة الأطباء</strong> — يمكن تعيين نسبة مئوية أو قيمة ثابتة لكل طبيب على حدة.</span>
                </div>
            </div>
        </div>

        <!-- ── Inventory Settings ── -->
        <div class="settings-section">
            <div class="settings-title">📦 إعدادات المخزون</div>
            <div class="settings-grid">
                <div class="fg col-span-2">
                    <label>تنبيه المخزون عند وصوله إلى %</label>
                    <div class="flex items-center gap-2">
                        <input v-model="form['stock_alert_pct']" type="number" min="5" max="50" class="s-input" placeholder="20" />
                        <span class="text-sm text-hospital-text-2">%</span>
                    </div>
                </div>
                <div class="fg col-span-2">
                    <label>تفعيل تنبيهات المخزون</label>
                    <select v-model="form['low_stock_alerts_enabled']" class="s-input">
                        <option value="true">مفعّل</option>
                        <option value="false">معطّل</option>
                    </select>
                </div>
            </div>
        </div>

        <!-- ── Beds Config ── -->
        <div class="settings-section">
            <div class="settings-title">🛏️ إعدادات الأسرّة</div>
            <div class="settings-grid">
                <div class="fg">
                    <label>عدد أسرّة قسم الجراحة</label>
                    <input v-model="form['surgery_beds']" type="number" min="1" max="100" class="s-input" placeholder="30" />
                </div>
                <div class="fg">
                    <label>عدد أسرّة قسم الليزك</label>
                    <input v-model="form['lasik_beds']" type="number" min="1" max="100" class="s-input" placeholder="20" />
                </div>
            </div>
        </div>

        <!-- ── HR Payroll Settings ── -->
        <div class="settings-section">
            <div class="settings-title">👥 إعدادات الموارد البشرية</div>
            <div class="settings-grid">
                <div class="fg">
                    <label>أيام العمل في الشهر</label>
                    <input v-model="form['hr_working_days']" type="number" min="20" max="31" class="s-input" placeholder="26" />
                    <span class="s-hint">المعيار وفق قانون العمل المصري: 26 يوم</span>
                </div>
                <div class="fg">
                    <label>ساعات العمل في اليوم</label>
                    <input v-model="form['hr_hours_per_day']" type="number" min="4" max="12" class="s-input" placeholder="8" />
                </div>
                <div class="fg">
                    <label>معامل الوقت الإضافي</label>
                    <input v-model="form['hr_overtime_multiplier']" type="number" min="1" max="3" step="0.1" class="s-input" placeholder="1.5" />
                    <span class="s-hint">1.5 = وقت ونصف</span>
                </div>
                <div class="fg">
                    <label>نسبة خصم التأخير % من اليوم</label>
                    <input v-model="form['hr_late_deduction_pct']" type="number" min="0" max="100" class="s-input" placeholder="25" />
                    <span class="s-hint">25 = خصم ربع يوم عند التأخير</span>
                </div>
                <div class="fg col-span-2">
                    <label>نسبة خصم نصف اليوم % من اليوم</label>
                    <input v-model="form['hr_half_day_deduction_pct']" type="number" min="0" max="100" class="s-input" placeholder="50" />
                </div>
                <div class="fg col-span-2">
                    <label>أقسام الموارد البشرية</label>
                    <input v-model="form['hr_departments']" type="text" class="s-input" placeholder="العيادة,التمريض,الإدارة,..." />
                    <span class="s-hint">أدخل الأقسام مفصولةً بفاصلة — تُستخدم في قوائم اختيار الموظفين</span>
                </div>
            </div>
        </div>

        <!-- ── System Modules ── -->
        <div class="settings-section lg:col-span-2">
            <div class="settings-title">🧩 أقسام النظام</div>
            <p class="mb-3 text-xs text-hospital-text-3">
                يمكنك إخفاء أي قسم بالكامل عن كل المستخدمين مؤقتاً، ثم إعادة إظهاره لاحقاً في أي وقت.
            </p>
            <div class="module-toggle-list">
                <div v-for="m in systemModules" :key="m.value" class="module-toggle-row">
                    <span class="module-toggle-label">{{ m.label }}</span>
                    <button
                        type="button"
                        class="module-toggle-switch"
                        :class="{ 'module-toggle-switch--on': isModuleEnabled(m.value) }"
                        :aria-pressed="isModuleEnabled(m.value)"
                        @click="toggleModule(m.value)"
                    >
                        <span class="module-toggle-knob" />
                    </button>
                    <span class="module-toggle-state" :class="{ 'module-toggle-state--off': !isModuleEnabled(m.value) }">
                        {{ isModuleEnabled(m.value) ? 'مفعّل' : 'مخفي' }}
                    </span>
                </div>
            </div>
        </div>

        <!-- ── Booking Status Visibility ── -->
        <div class="settings-section lg:col-span-2">
            <div class="settings-title">🗂️ إظهار حالات الحجز</div>
            <p class="mb-3 text-xs text-hospital-text-3">
                اختر الحالات التي تظهر في شاشة الحجز وقوائم التصفية وقوائم تغيير الحالة. الحالات المخفية تُستبعد من كل النظام.
            </p>
            <div class="module-toggle-list">
                <div v-for="s in bookingStatuses" :key="s.value" class="module-toggle-row">
                    <span class="module-toggle-label">{{ s.label }}</span>
                    <button
                        type="button"
                        class="module-toggle-switch"
                        :class="{ 'module-toggle-switch--on': isBookingStatusVisible(s.value) }"
                        :aria-pressed="isBookingStatusVisible(s.value)"
                        @click="toggleBookingStatus(s.value)"
                    >
                        <span class="module-toggle-knob" />
                    </button>
                    <span class="module-toggle-state" :class="{ 'module-toggle-state--off': !isBookingStatusVisible(s.value) }">
                        {{ isBookingStatusVisible(s.value) ? 'ظاهر' : 'مخفي' }}
                    </span>
                </div>
            </div>
        </div>

        <!-- ── Danger Zone / Data Management ── -->
        <div class="settings-section border-red-200 bg-red-50/20 lg:col-span-2">
            <div class="settings-title !border-red-200 !text-red-700">⚠️ منطقة الخطر (إدارة البيانات)</div>
            <div class="flex flex-col items-start justify-between gap-4 sm:flex-row sm:items-center">
                <div>
                    <h4 class="text-xs font-bold text-red-900">حذف جميع الحجوزات وجميع متعلقاتها</h4>
                    <p class="mt-1 text-xs text-red-600/80">
                        حذف كافة الحجوزات المسجلة بالنظام بما في ذلك الشيتات الطبية، الفحوصات والتشخيص، العمليات وجلسات الليزك والليزر، أذون الصرف من المخزن، مطالبات التأمين، استحقاقات الأطباء، والقيود المحاسبية المتعلقة بها.
                    </p>
                </div>
                <button
                    type="button"
                    class="flex shrink-0 items-center gap-1.5 rounded-lg bg-red-600 px-4 py-2 text-xs font-bold text-white transition-colors hover:bg-red-700 disabled:opacity-50"
                    @click="showWipeModal = true"
                >
                    <Trash2 class="h-4 w-4" />
                    حذف جميع الحجوزات ومتعلقاتها
                </button>
            </div>
        </div>

    </div>

    <!-- ── Confirm Wipe Modal ── -->
    <div v-if="showWipeModal" class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
        <div class="w-full max-w-md rounded-xl bg-white p-5 shadow-2xl">
            <div class="flex items-center gap-3 text-red-600">
                <AlertTriangle class="h-6 w-6 shrink-0" />
                <h3 class="text-base font-bold">تأكيد حذف جميع الحجوزات</h3>
            </div>
            <div class="mt-3 text-xs leading-relaxed text-gray-600">
                <p class="font-bold text-red-700">تحذير: هذا الإجراء نهائي ولا يمكن التراجع عنه!</p>
                <p class="mt-2">سيتم حذف كافة الحجوزات بجميع حالاتها وأقسامها، بالإضافة إلى المتعلقات الآتية:</p>
                <ul class="mt-2 space-y-1 pr-4 list-disc text-gray-700">
                    <li>الشيتات الطبية والفحوصات بالكامل</li>
                    <li>نتائج التشخيص والعمليات الجراحية وجلسات الليزك والليزر</li>
                    <li>أذون الصرف من المخزن (بدون تغيير أرصدة الأصناف أو تسويات الجرد)</li>
                    <li>مطالبات الشركات واستحقاقات الأطباء</li>
                    <li>حركة الخزينة والقيود المحاسبية التابعة للحجوزات</li>
                    <li>جميع الملفات والمرفقات المرفوعة</li>
                </ul>
                <p class="mt-3 font-semibold text-gray-800">هل أنت متأكد تماماً من رغبتك في الاستمرار؟</p>
            </div>
            <div class="mt-5 flex items-center justify-end gap-2 border-t pt-3">
                <button
                    type="button"
                    class="rounded-lg border border-gray-300 px-4 py-2 text-xs font-medium text-gray-700 hover:bg-gray-100 disabled:opacity-50"
                    :disabled="wiping"
                    @click="showWipeModal = false"
                >
                    إلغاء
                </button>
                <button
                    type="button"
                    class="flex items-center gap-1.5 rounded-lg bg-red-600 px-4 py-2 text-xs font-bold text-white hover:bg-red-700 disabled:opacity-50"
                    :disabled="wiping"
                    @click="confirmWipe"
                >
                    <Trash2 class="h-3.5 w-3.5" />
                    {{ wiping ? 'جاري الحذف...' : 'نعم، حذف الكل نهائياً' }}
                </button>
            </div>
        </div>
    </div>
</template>

<style scoped>
.settings-section {
    background: #fff;
    border: 1px solid var(--color-hospital-border, #DDE4EF);
    border-radius: 10px;
    padding: 20px;
}
.settings-title {
    font-size: 13px;
    font-weight: 700;
    color: var(--color-hospital-primary, #0A4FA6);
    margin-bottom: 14px;
    padding-bottom: 9px;
    border-bottom: 2px solid var(--color-hospital-primary-pale, #E8F1FB);
}
.settings-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 12px;
}
.fg {
    display: flex;
    flex-direction: column;
    gap: 4px;
}
.fg label {
    font-size: 11px;
    font-weight: 700;
    color: var(--color-hospital-text-2, #4A5878);
}
.col-span-2 { grid-column: span 2; }
.s-input {
    padding: 8px 11px;
    border: 1.5px solid var(--color-hospital-border, #DDE4EF);
    border-radius: 7px;
    font-size: 12px;
    font-family: inherit;
    color: var(--color-hospital-text, #0D1F3C);
    background: #fff;
    direction: rtl;
    width: 100%;
    transition: border-color 0.15s;
}
.s-input:focus {
    outline: none;
    border-color: var(--color-hospital-primary, #0A4FA6);
    box-shadow: 0 0 0 3px rgba(10, 79, 166, 0.08);
}
.s-hint {
    font-size: 10px;
    color: var(--color-hospital-text-3, #8A96AE);
    margin-top: 2px;
}
.info-box {
    display: flex;
    align-items: flex-start;
    gap: 8px;
    padding: 8px 12px;
    background: var(--color-hospital-bg, #F3F6FA);
    border-radius: 7px;
    font-size: 11px;
    color: var(--color-hospital-text-2, #4A5878);
    line-height: 1.5;
}
.module-toggle-list {
    display: flex;
    flex-direction: column;
    gap: 8px;
}
.module-toggle-row {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 8px 12px;
    border: 1.5px solid var(--color-hospital-border, #DDE4EF);
    border-radius: 8px;
}
.module-toggle-label {
    flex: 1;
    font-size: 12px;
    font-weight: 700;
    color: var(--color-hospital-text, #0D1F3C);
}
.module-toggle-switch {
    position: relative;
    width: 38px;
    height: 21px;
    border-radius: 999px;
    border: none;
    background: #C9D2E3;
    cursor: pointer;
    transition: background-color 0.15s;
    flex-shrink: 0;
}
.module-toggle-switch--on {
    background: var(--color-hospital-primary, #0A4FA6);
}
.module-toggle-knob {
    position: absolute;
    top: 2px;
    right: 2px;
    width: 17px;
    height: 17px;
    border-radius: 999px;
    background: #fff;
    box-shadow: 0 1px 2px rgba(0, 0, 0, 0.25);
    transition: transform 0.15s;
}
.module-toggle-switch--on .module-toggle-knob {
    transform: translateX(-17px);
}
.module-toggle-state {
    width: 40px;
    font-size: 10px;
    font-weight: 700;
    color: var(--color-hospital-primary, #0A4FA6);
}
.module-toggle-state--off {
    color: var(--color-hospital-text-3, #8A96AE);
}
</style>
