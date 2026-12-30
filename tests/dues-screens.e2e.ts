import { expect } from 'e2e';
import { options, test } from './support/hospital';

/**
 * The other screens that move dues and money: delegation, treasury vouchers,
 * the invoice page, deposits and a closed month. Needs the data described in
 * ./support/hospital, with last month closed.
 */

const name = (label: string) => `${label} ${Date.now()}`;

const lastMonth = () => {
  const now = new Date();
  const first = new Date(Date.UTC(now.getFullYear(), now.getMonth() - 1, 1)).toISOString().slice(0, 8);
  return { day: `${first}15`, period: `?from=${first}01&to=${first}28` };
};

test('delegation: the delegate is paid out of the surgeon share', options, async ({ hospital, screen }) => {
  const patient = name('تفويض');
  const before = await hospital.ledger();
  await hospital.book({ patient, service: 'عملية تجربة', doctor: 'د. أصلي', dept: 'العمليات' });
  await hospital.delegate(patient, 'د. مفوض', 700);
  await hospital.pay(patient, 10000);
  await hospital.writeSurgeryReport(patient);
  await expect(screen.getByText('تم حفظ التقرير بنجاح')).toBeVisible();
  await hospital.expectNetDue('د. أصلي', 9300);
  await hospital.expectNetDue('د. مفوض', 700);
  await hospital.expectMoved(before, { '1010': 10000, '4030': -10000, '5120': 10000 });
});

test('voucher: a treasury voucher on a doctor pays the dues, and only up to them', options, async ({ hospital, app, screen }) => {
  const patient = name('سند');
  const note = name('سند صرف');
  await hospital.book({ patient, service: 'كشف كاش', doctor: 'د. سند' });
  await hospital.pay(patient, 500);
  const before = await hospital.ledger();

  await hospital.payVoucher('د. سند', 251, name('زيادة'));
  await expect(screen.getByRole('button', 'إصدار الإيصال وطباعته')).toBeVisible();
  await expect(screen.getByText(/أكبر من|لا يمكن صرف/).first()).toBeVisible();
  await hospital.expectNetDue('د. سند', 250);

  await hospital.payVoucher('د. سند', 100, note);
  await expect(screen.getByRole('button', 'إصدار الإيصال وطباعته')).toBeHidden();
  await hospital.expectNetDue('د. سند', 150);
  await hospital.expectMoved(before, { '1010': -100 });

  await app.open('/treasury');
  await hospital.row(note).getByRole('button', 'حذف').tap();
  await screen.getByRole('button', 'تأكيد الحذف').tap();
  await expect(screen.getByRole('dialog')).toBeHidden();
  await hospital.expectNetDue('د. سند', 250);
  await hospital.expectMoved(before, { '1010': 0 });
});

test('closed month: vouchers are refused and a late payment lands in an open month', options, async ({ hospital, screen }) => {
  const patient = name('شهر مقفل');
  const { day, period } = lastMonth();
  const before = await hospital.ledger();
  const closedBefore = await hospital.ledger(period);

  await hospital.book({ patient, service: 'كشف كاش', doctor: 'د. مقفل', visitDate: day });
  await hospital.pay(patient, 500);
  await hospital.expectMoved(before, { '1010': 500, '4010': -500, '5110': 250 });
  const closedAfter = await hospital.ledger(period);
  for (const code of ['1010', '4010', '5110']) {
    expect(closedAfter(code), `${code} in the closed month`).toBe(closedBefore(code));
  }

  await hospital.payVoucher('د. مقفل', 50, name('سند مقفل'), day);
  await expect(screen.getByText(/مقفل — سجّل الحركة/).first()).toBeVisible();
  await hospital.expectMoved(before, { '1010': 500 });
});

test('invoice: cash with a discount is posted like a payment', options, async ({ hospital, app, screen, browser }) => {
  const patient = name('فاتورة');
  const before = await hospital.ledger();
  await hospital.book({ patient, service: 'كشف كاش', doctor: 'د. فاتورة' });
  await app.open(`/sales-invoices/booking/${await hospital.bookingId(patient)}`);
  await screen.getByRole('spinbutton').nth(1).fill('100');
  await expect(screen.getByRole('spinbutton').first()).toHaveValue('400');
  await screen.getByRole('button', 'اعتماد وحفظ الفاتورة').tap();
  await expect(browser).toHaveURL(/receipt/);
  await hospital.expectNetDue('د. فاتورة', 200);
  await hospital.expectMoved(before, { '1010': 400, '4010': -400, '5110': 200 });
});

test('invoice: an insurance case asks the patient for their share only', options, async ({ hospital, app, screen, browser }) => {
  const patient = name('فاتورة تأمين');
  const before = await hospital.ledger();
  await hospital.book({ patient, service: 'خدمة مغطاة', doctor: 'د. فاتورة', insured: true });
  await app.open(`/sales-invoices/booking/${await hospital.bookingId(patient)}`);
  await expect(screen.getByRole('spinbutton').first()).toHaveValue('200');
  await screen.getByRole('button', 'اعتماد وحفظ الفاتورة').tap();
  await expect(browser).toHaveURL(/receipt/);
  await hospital.expectMoved(before, { '1010': 200, '4110': -800, '4010': -200 });
});

test('deposit: a refusal makes it revenue, an approval becomes a claim and is refunded', options, async ({ hospital, app, screen, browser }) => {
  const before = await hospital.ledger();
  const deposit = async (patient: string) => {
    await hospital.book({ patient, service: 'كشف غير مغطى', doctor: 'د. أمانة', insured: true });
    const bookingId = await hospital.bookingId(patient);
    // No screen records a deposit yet, only its decision.
    const status = await browser.evaluate(async (id: string) => {
      const token = decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '');
      const response = await fetch('/insurance/collection/deposits', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': token },
        body: JSON.stringify({ booking_id: id, amount: 500 }),
      });
      return response.status;
    }, bookingId);
    expect(status).toBeLessThan(400);
    await app.open('/insurance/collection');
    await screen.getByRole('tab', 'الدفع المؤقت').tap();
  };

  const refused = name('أمانة مرفوضة');
  await deposit(refused);
  await hospital.expectMoved(before, { '1010': 500, '2050': -500, '4010': 0 });
  await app.open('/insurance/collection');
  await screen.getByRole('tab', 'الدفع المؤقت').tap();
  await hospital.row(refused).getByRole('button', 'رفض').tap();
  await expect(hospital.row(refused)).toContainText('نقدي خاص');
  await hospital.expectMoved(before, { '1010': 500, '2050': 0, '4010': -500 });

  const approved = name('أمانة مقبولة');
  await deposit(approved);
  await hospital.row(approved).getByRole('button', 'موافقة').tap();
  await hospital.row(approved).getByRole('button', /حوّلها لمطالبة/).tap();
  await expect(hospital.row(approved)).toContainText('اتردّت');
  await hospital.expectMoved(before, { '1010': 500, '2050': 0, '4010': -500, '4110': -500 });
});
