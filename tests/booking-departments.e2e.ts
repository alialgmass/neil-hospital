import { expect } from 'e2e';
import { options, test } from './support/hospital';

/** Cash cases in every department; needs the data described in ./support/hospital. */

const name = (label: string) => `${label} ${Date.now()}`;

test('clinic: the development fund comes off before the doctor share', options, async ({ hospital }) => {
  const patient = name('صندوق');
  const before = await hospital.ledger();
  await hospital.book({ patient, service: 'كشف صندوق', doctor: 'د. صندوق' });
  await hospital.pay(patient, 500);
  await hospital.expectNetDue('د. صندوق', 225);
  await hospital.expectMoved(before, { '1010': 450, '1011': 50, '5110': 225 });
});

test('clinic: a zero payment puts the case on the doctor and lets it complete', options, async ({ hospital }) => {
  const patient = name('صفر');
  const before = await hospital.ledger();
  await hospital.book({ patient, service: 'كشف صندوق', doctor: 'د. صفر' });
  await hospital.pay(patient, 0);
  await hospital.expectNetDue('د. صفر', -450);
  await hospital.complete(patient);
  await hospital.expectNetDue('د. صفر', -450);
  await hospital.expectMoved(before, { '1010': 0, '1011': 0 });
});

test('clinic: an unpaid cash case cannot be completed', options, async ({ hospital, app }) => {
  const patient = name('بدون دفع');
  await hospital.book({ patient, service: 'كشف كاش', doctor: 'د. صفر' });
  await hospital.start(patient);
  await hospital.moveTo(patient, 'completed');
  await app.open('/booking');
  await expect(hospital.row(patient).getByRole('combobox')).toHaveValue('in_progress');
  await hospital.cancel(patient);
});

test('clinic: a card payment goes to the bank, not the till', options, async ({ hospital }) => {
  const patient = name('شبكة');
  const before = await hospital.ledger();
  await hospital.book({ patient, service: 'كشف كاش', doctor: 'د. شبكة' });
  await hospital.pay(patient, 500, 'card');
  await hospital.expectNetDue('د. شبكة', 250);
  await hospital.expectMoved(before, { '1010': 0, '1020': 500, '4010': -500 });
});

test('clinic: a discount lowers the revenue and the share', options, async ({ hospital }) => {
  const patient = name('خصم');
  const before = await hospital.ledger();
  await hospital.book({ patient, service: 'كشف كاش', doctor: 'د. خصم', discount: 100 });
  await hospital.pay(patient, 400);
  await hospital.expectNetDue('د. خصم', 200);
  await hospital.expectMoved(before, { '1010': 400, '4010': -400, '5110': 200 });
});

test('clinic: editing the price of a paid booking moves the till, revenue and share', options, async ({ hospital }) => {
  const patient = name('تعديل');
  const before = await hospital.ledger();
  await hospital.book({ patient, service: 'كشف كاش', doctor: 'د. تعديل' });
  await hospital.pay(patient, 500);
  await hospital.setPrice(patient, 400);
  await hospital.expectNetDue('د. تعديل', 200);
  await hospital.expectMoved(before, { '1010': 400, '4010': -400, '5110': 200 });
});

test('payout: more than the dues is refused, and cancelling a payout restores them', options, async ({ hospital, app, screen, browser }) => {
  const patient = name('صرف');
  await hospital.book({ patient, service: 'كشف كاش', doctor: 'د. صرف' });
  await hospital.pay(patient, 500);
  const before = await hospital.ledger();

  await hospital.fillPayOut('د. صرف', 251);
  await expect(screen.getByRole('button', 'تسجيل الدفعة')).toBeDisabled();
  await hospital.expectNetDue('د. صرف', 250);
  await hospital.expectMoved(before, { '1010': 0 });

  await hospital.payOut('د. صرف', 250);
  await hospital.expectNetDue('د. صرف', 0);
  await hospital.expectMoved(before, { '1010': -250 });

  await app.open('/dr-payments');
  await browser.onDialog('accept');
  await hospital.row('د. صرف').getByRole('button', 'إلغاء الدفعة').tap();
  await expect(screen.getByText(/تم إلغاء الدفعة/)).toBeVisible();
  await hospital.expectNetDue('د. صرف', 250);
  await hospital.expectMoved(before, { '1010': 0 });
});

test('pentacam: the whole amount is the hospital revenue', options, async ({ hospital }) => {
  const patient = name('بنتكام');
  const before = await hospital.ledger();
  await hospital.book({ patient, service: 'بنتكام تجربة', doctor: 'د. بنتكام', dept: 'البنتكام' });
  await hospital.pay(patient, 300);
  await hospital.complete(patient);
  await hospital.expectNetDue('د. بنتكام', 0);
  await hospital.expectMoved(before, { '1010': 300, '4060': -300, '5110': 0 });
});

test('labs: a cash test pays the doctor their percentage', options, async ({ hospital }) => {
  const patient = name('فحص');
  const before = await hospital.ledger();
  await hospital.book({ patient, service: 'فحص كاش', doctor: 'د. فحوصات', dept: 'الفحوصات' });
  await hospital.pay(patient, 400);
  await hospital.complete(patient);
  await hospital.expectNetDue('د. فحوصات', 200);
  await hospital.expectMoved(before, { '1010': 400, '4020': -400, '5110': 200 });
});

test('laser: the center price comes first, then the rest is the doctor\'s', options, async ({ hospital }) => {
  const patient = name('ليزر');
  const before = await hospital.ledger();
  await hospital.book({ patient, service: 'ليزر تجربة', doctor: 'د. ليزر', dept: 'الليزر', price: 1500 });
  await hospital.pay(patient, 600);
  await hospital.expectNetDue('د. ليزر', -400);
  await hospital.pay(patient, 900);
  await hospital.expectNetDue('د. ليزر', 500);
  await hospital.complete(patient);
  await hospital.expectNetDue('د. ليزر', 500);
  await hospital.expectMoved(before, { '1010': 1500, '4050': -1500, '5110': 500 });
});

test('laser: a zero payment owes the center price only', options, async ({ hospital }) => {
  const patient = name('ليزر صفر');
  await hospital.book({ patient, service: 'ليزر تجربة', doctor: 'د. مركز', dept: 'الليزر', price: 1500 });
  await hospital.pay(patient, 0);
  await hospital.expectNetDue('د. مركز', -1000);
});

test('lasik: the doctor gets what is above the center price and the fund', options, async ({ hospital, app, screen, browser }) => {
  const patient = name('ليزك');
  const before = await hospital.ledger();
  await hospital.book({ patient, service: 'ليزك تجربة', doctor: 'د. ليزك', dept: 'الليزك', price: 12000 });
  await hospital.pay(patient, 12000);

  await app.open('/lasik');
  await hospital.row(patient).getByRole('button', 'عرض').tap();
  await browser.locator('.case-tab:has-text("تقرير العملية")').tap();
  await screen.getByPlaceholder('اكتب تقرير العملية هنا...').fill('تم الإجراء');
  await screen.getByRole('button', /حفظ التقرير/).tap();
  await expect(screen.getByText('تم حفظ التقرير بنجاح')).toBeVisible();

  await app.open('/booking');
  await expect(hospital.row(patient)).toHaveCount(0);
  await hospital.expectNetDue('د. ليزك', 3950);
  await hospital.expectMoved(before, { '1010': 11950, '1011': 50, '5120': 3950 });
});

test('surgery: supplies and the anaesthetist come off the surgeon share', options, async ({ hospital, screen }) => {
  const patient = name('مستلزمات');
  const before = await hospital.ledger();
  await hospital.book({ patient, service: 'عملية تجربة', doctor: 'د. مستلزمات', dept: 'العمليات' });
  await hospital.useSupply(patient, 'عدسة تجربة');
  await hospital.anaesthetist(patient, 'د. تخدير', 500);
  await hospital.pay(patient, 10000);
  await hospital.writeSurgeryReport(patient);
  await expect(screen.getByText('تم حفظ التقرير بنجاح')).toBeVisible();

  await hospital.expectNetDue('د. مستلزمات', 6500);
  await hospital.expectMoved(before, {
    '1010': 10000, '4030': -10000, '4070': -3000, '5120': 10000, '5010': 2000, '1051': -2000,
  });
});

test('surgery: a part payment leaves the surgeon owing the uncovered supplies', options, async ({ hospital, screen }) => {
  const patient = name('جزئي');
  await hospital.book({ patient, service: 'عملية تجربة', doctor: 'د. جزئي', dept: 'العمليات' });
  await hospital.useSupply(patient, 'عدسة تجربة');
  await hospital.pay(patient, 2000);
  await hospital.writeSurgeryReport(patient);
  await expect(screen.getByText('تم حفظ التقرير بنجاح')).toBeVisible();
  await hospital.expectNetDue('د. جزئي', -1000);
});

test('surgery: the report of an unpaid case is saved but the case stays open', options, async ({ hospital, screen, app }) => {
  const patient = name('تقرير');
  await hospital.book({ patient, service: 'عملية تجربة', doctor: 'د. تقرير', dept: 'العمليات' });
  await hospital.writeSurgeryReport(patient);
  await expect(screen.getByText(/العملية لسه مفتوحة/)).toBeVisible();
  await app.open('/booking');
  await expect(hospital.row(patient)).toBeVisible();
  await hospital.expectNetDue('د. تقرير', 0);
});
