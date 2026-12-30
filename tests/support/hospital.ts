import { test as base } from '@e2e-dev/web';
import { credentials, expect } from 'e2e';

/**
 * Drives the real screens for the booking / dues / insurance e2e suites.
 *
 * The suites write to the database behind APP_URL, so they only run when
 * E2E_THROWAWAY_DB=1 says that database is disposable. Expected data: insurer
 * "شركة تجربة" (80%, a price list carrying the insured services only), the
 * services and one doctor per scenario as named in the tests (50% of cash),
 * an anaesthetist "د. تخدير", the item "عدسة تجربة" (cost 2000, price 3000)
 * and free surgery and lasik beds.
 */
const isThrowaway = process.env.E2E_THROWAWAY_DB === '1';
const company = 'شركة تجربة';

type Case = {
  patient: string;
  service: string;
  doctor: string;
  insured?: boolean;
  contract?: boolean;
  dept?: string;
  price?: number;
  discount?: number;
  visitDate?: string;
};

const moneyField = (label: string) => `div:has(> label:text-is("${label}")) > input`;

const toNumber = (text: string): number => {
  const digits = Number((text.match(/[\d,]+(\.\d+)?/)?.[0] ?? '').replaceAll(',', ''));
  return /[-−(]|مدين/.test(text) ? -digits : digits;
};

export const test = base.extend<{ hospital: ReturnType<typeof drive> }>({
  hospital: async ({ app, screen, browser }, use) => {
    const admin = credentials.user('admin');
    await app.open('/login');
    await screen.getByLabel('اسم المستخدم أو البريد الإلكتروني').fill(admin.username);
    await screen.getByLabel('كلمة المرور').fill(admin.password);
    await screen.getByRole('button', 'تسجيل الدخول').tap();
    await expect(browser).not.toHaveURL(/\/login/);
    await use(drive({ app, screen, browser }));
  },
});

// eslint-disable-next-line @typescript-eslint/no-explicit-any
function drive({ app, screen, browser }: any) {
  const row = (text: string) => screen.getByRole('row').filter({ hasText: text });

  return {
    row,

    async book({ patient, service, doctor, insured = false, contract = false, dept, price, discount, visitDate }: Case) {
      await app.open('/booking');
      await screen.getByRole('button', 'حجز جديد').last().tap();
      await screen.getByPlaceholder('الاسم الكامل للمريض').fill(patient);
      if (dept) {
        await browser.locator(`.dept-btn:has-text("${dept}")`).first().tap();
      }
      if (dept === 'العمليات' || dept === 'الليزك') {
        await browser.locator('.bk-bed-free').first().tap();
      }
      await screen.getByRole('button', 'OD — يمين').tap();
      if (contract) {
        await browser.locator('select:has(option[value="insurance"])').selectOption({ value: 'contract' });
      }
      if (insured) {
        await browser.locator('select:has(option[value="insurance"])').selectOption({ value: 'insurance' });
        await screen.getByPlaceholder('ابحث عن شركة التأمين…').tap();
        await screen.getByRole('listitem').filter({ hasText: company }).tap();
      }
      if (dept === 'الفحوصات') {
        await browser.locator('select:has(option:text-is("— اختر الخدمة —"))').selectOption(service);
      } else {
        await screen.getByPlaceholder('— اختر الخدمة —').tap();
        await screen.getByRole('listitem').filter({ hasText: service }).tap();
      }
      await browser.locator('select:has(option:text-is("— اختر الطبيب —"))').selectOption(doctor);
      if (visitDate !== undefined) {
        await browser.locator('div:has(> label:text-is("التاريخ *")) > input').fill(visitDate);
      }
      if (price !== undefined) {
        await browser.locator(moneyField('السعر الأصلي (ج)')).fill(String(price));
      }
      if (discount !== undefined) {
        await browser.locator(moneyField('الخصم (ج)')).fill(String(discount));
      }
      await screen.getByRole('button', /حفظ الحجز/).tap();
      await expect(row(patient)).toContainText('غير مسدد');
    },

    async pay(patient: string, amount: number, method = 'cash') {
      await app.open('/booking');
      await row(patient).getByRole('button', 'تسجيل دفعة').tap();
      await screen.getByRole('dialog').getByRole('spinbutton').fill(String(amount));
      await screen.getByRole('dialog').getByRole('combobox').selectOption({ value: method });
      await screen.getByRole('button', 'تأكيد الدفع').tap();
      await expect(screen.getByRole('dialog')).toBeHidden();
    },

    async moveTo(patient: string, status: string) {
      await app.open('/booking');
      await row(patient).getByRole('combobox').selectOption({ value: status });
    },

    async start(patient: string) {
      await app.open('/booking');
      for (const status of ['confirmed', 'in_progress']) {
        await row(patient).getByRole('combobox').selectOption({ value: status });
        await expect(row(patient).getByRole('combobox')).toHaveValue(status);
      }
    },

    /** Opens the booking for editing, applies the change and saves it. */
    async edit(patient: string, change: () => Promise<void>) {
      await app.open('/booking');
      await row(patient).getByRole('button', 'تعديل').tap();
      await expect(screen.getByPlaceholder('الاسم الكامل للمريض')).toHaveValue(patient);
      await change();
      await screen.getByRole('button', /حفظ الحجز/).tap();
      await expect(screen.getByPlaceholder('الاسم الكامل للمريض')).toBeHidden();
    },

    async setPrice(patient: string, price: number) {
      await this.edit(patient, () => browser.locator(moneyField('السعر الأصلي (ج)')).fill(String(price)));
    },

    async switchToCash(patient: string) {
      await this.edit(patient, () =>
        browser.locator('select:has(option[value="insurance"])').selectOption({ value: 'cash' }));
    },

    async complete(patient: string) {
      await this.start(patient);
      await this.moveTo(patient, 'completed');
      await expect(row(patient)).toBeHidden();
    },

    async cancel(patient: string) {
      await this.moveTo(patient, 'cancelled');
      await expect(row(patient)).toBeHidden();
    },

    async openClaim(patient: string) {
      await app.open('/insurance/collection');
      await screen.getByRole('tab', 'كل المطالبات').tap();
      await row(patient).tap();
      await expect(screen.getByRole('dialog')).toBeVisible();
    },

    async advanceClaim(patient: string, ...stages: string[]) {
      for (const stage of stages) {
        await this.openClaim(patient);
        await screen.getByRole('button', 'نقل للمرحلة التالية').tap();
        await expect(row(patient)).toContainText(stage);
      }
    },

    async collectClaim(patient: string, amount?: number, discount?: number) {
      await this.openClaim(patient);
      const fields = screen.getByRole('dialog').getByRole('spinbutton');
      if (amount !== undefined) await fields.nth(0).fill(String(amount));
      if (discount !== undefined) await fields.nth(2).fill(String(discount));
      await screen.getByRole('button', 'تأكيد التحصيل').tap();
      await expect(row(patient)).toContainText('مسددة');
    },

    async rejectClaim(patient: string) {
      await app.open('/insurance?tab=claims');
      await screen.getByRole('button', /المطالبات/).first().tap();
      await row(patient).getByRole('button', 'تحديث الحالة').tap();
      await screen.getByRole('dialog').getByRole('button', 'مرفوضة').tap();
      await screen.getByPlaceholder('اذكر سبب الرفض...').fill('غير مشمولة');
      await screen.getByRole('button', 'حفظ التغييرات').tap();
      await expect(screen.getByRole('dialog')).toBeHidden();
      await expect(row(patient)).toContainText('مرفوضة');
    },

    async writeSurgeryReport(patient: string) {
      await this.openSurgery(patient, 'تقرير العملية');
      await screen.getByPlaceholder('اكتب تقرير العملية هنا...').fill('تمت العملية بنجاح');
      await screen.getByRole('button', /حفظ التقرير/).tap();
    },

    async openSurgery(patient: string, tab: string) {
      await app.open('/surgery');
      await screen.getByRole('button', 'عرض جدول').tap();
      await row(patient).getByRole('button', /تقرير/).tap();
      await browser.locator(`.case-tab:has-text("${tab}")`).tap();
    },

    async useSupply(patient: string, item: string) {
      await this.openSurgery(patient, 'مستلزمات العملية');
      await screen.getByPlaceholder('ابحث عن صنف بالاسم أو الكود...').fill(item);
      await screen.getByRole('listitem').filter({ hasText: item }).tap();
      await screen.getByRole('button', /إضافة الكل/).tap();
      await expect(screen.getByRole('cell').filter({ hasText: item }).first()).toBeVisible();
    },

    async anaesthetist(patient: string, doctor: string, fee: number) {
      await this.delegate(patient, doctor, fee, 'دكتور التخدير');
    },

    async delegate(patient: string, doctor: string, fee: number, tab = 'تفويض دكتور') {
      await this.openSurgery(patient, tab);
      await browser.locator('.delegation-fields select').selectOption(doctor);
      await browser.locator('.delegation-amount').fill(String(fee));
      await screen.getByRole('button', 'حفظ').tap();
      await expect(screen.getByText(/بنجاح|تم /).first()).toBeVisible();
    },

    /** Fills the payout form once the server has answered how much may be paid. */
    async fillPayOut(doctor: string, amount: number) {
      await this.findDoctor(doctor);
      await Promise.all([
        browser.waitForResponse(/dr-claims\/net-due/),
        row(doctor).getByRole('button', /صرف/).tap(),
      ]);
      await screen.getByRole('dialog').getByRole('spinbutton').fill(String(amount));
    },

    async payOut(doctor: string, amount: number) {
      await this.fillPayOut(doctor, amount);
      await screen.getByRole('button', 'تسجيل الدفعة').tap();
      await expect(screen.getByRole('dialog')).toBeHidden();
    },

    /** Fills a payment voucher (إيصال صرف) on the doctor's own payable account and submits it. */
    async payVoucher(doctor: string, amount: number, note: string, date?: string) {
      await app.open('/treasury');
      await screen.getByRole('button', 'إيصال صرف').tap();
      const accountId = await browser.evaluate(
        (name: string) =>
          [...document.querySelectorAll<HTMLOptionElement>('form select[required] option')]
            .find((option) => option.textContent?.trim().endsWith(name))?.value ?? '',
        doctor,
      );
      if (date !== undefined) await browser.locator(moneyField('التاريخ')).fill(date);
      await browser.locator(moneyField('البيان')).fill(note);
      await browser.locator(moneyField('المبلغ (ج.م)')).fill(String(amount));
      await browser.locator('form input[type="text"]').nth(1).fill(doctor);
      await browser.locator('form select[required]').selectOption({ value: accountId });
      await screen.getByRole('button', 'إصدار الإيصال وطباعته').tap();
    },

    /** The booking's id, read from the receipt/edit data of the bookings page. */
    async bookingId(patient: string): Promise<string> {
      await app.open('/booking');
      return browser.evaluate((name: string) => {
        const raw = document.querySelector('script[data-page]')?.textContent
          || document.querySelector('[data-page]')?.getAttribute('data-page') || '{}';
        const find = (node: unknown): string | null => {
          if (node === null || typeof node !== 'object') return null;
          const record = node as Record<string, unknown>;
          if (record.patient_name === name && typeof record.id === 'string') return record.id;
          for (const value of Object.values(record)) {
            const id = find(value);
            if (id) return id;
          }
          return null;
        };
        return find(JSON.parse(raw)) ?? '';
      }, patient);
    },

    /** Net debit of every account on the trial balance, which must balance. */
    async ledger(period = ''): Promise<(code: string) => number> {
      await app.open(`/ledger/trial-balance${period}`);
      await expect(screen.getByText('حالة الميزان')).toBeVisible();
      const { rows, balanced } = await browser.evaluate(() => ({
        balanced: !document.body.innerText.includes('غير متوازن'),
        rows: [...document.querySelectorAll('tbody tr')].map((tr) =>
          [...tr.querySelectorAll('td')].map((td) => (td.textContent ?? '').trim())),
      }));
      expect(balanced, 'trial balance').toBe(true);
      const net = new Map<string, number>(
        rows.map((cells: string[]) => [cells[0], toNumber(cells[3]) - toNumber(cells[4])]));
      return (code) => net.get(code) ?? 0;
    },

    /** Asserts how much each account's net debit moved since `before`. */
    async expectMoved(before: (code: string) => number, expected: Record<string, number>) {
      const after = await this.ledger();
      const moved = Object.fromEntries(
        Object.keys(expected).map((code) => [code, Math.round((after(code) - before(code)) * 100) / 100]));
      expect(moved).toEqual(expected);
    },

    async editPhone(patient: string) {
      await app.open('/booking');
      await row(patient).getByRole('button', 'تعديل').tap();
      await screen.getByPlaceholder('01xxxxxxxxx').fill('01000000000');
      await screen.getByRole('button', /حفظ الحجز/).tap();
      await expect(screen.getByPlaceholder('01xxxxxxxxx')).toBeHidden();
    },

    /** The main till's closing balance. */
    async till(): Promise<number> {
      await app.open('/treasury/statement');
      await expect(screen.getByText(/الخزنة الرئيسية — الرصيد الافتتاحي/)).toBeVisible();
      const closing = row('الرصيد الختامي');
      return (await closing.count()) === 0 ? 0 : toNumber(await closing.getByRole('cell').nth(3).textContent());
    },

    async findDoctor(doctor: string) {
      await app.open('/dr-claims');
      await screen.getByPlaceholder('ابحث باسم الطبيب...').fill(doctor);
      await expect(row(doctor)).toBeVisible();
    },

    /** What the doctor is owed now: the net due without the part still expected. */
    async expectNetDue(doctor: string, amount: number) {
      await this.findDoctor(doctor);
      const cell = await row(doctor).getByRole('cell').nth(5).textContent();
      const [net, expected = '0'] = cell.split('منها متوقع');
      expect(toNumber(net) - toNumber(expected), `net due of ${doctor}`).toBe(amount);
    },
  };
}

export const options = { timeout: 240_000, skip: isThrowaway ? undefined : 'needs a disposable database' };
