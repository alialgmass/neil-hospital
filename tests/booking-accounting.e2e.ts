import { expect } from 'e2e';
import { options, test } from './support/hospital';

/** The main paths of a case; needs the data described in ./support/hospital. */

test('cash: a part payment leaves a debt that the rest clears, and the payout empties the dues', options, async ({ hospital }) => {
  const patient = `كاش ${Date.now()}`;
  const before = await hospital.till();

  await hospital.book({ patient, service: 'كشف كاش', doctor: 'د. كاش' });
  await hospital.pay(patient, 200);
  await hospital.expectNetDue('د. كاش', -200);
  await hospital.pay(patient, 300);
  await hospital.expectNetDue('د. كاش', 250);
  expect(await hospital.till()).toBe(before + 500);

  await hospital.payOut('د. كاش', 250);
  await hospital.expectNetDue('د. كاش', 0);
  expect(await hospital.till()).toBe(before + 250);
});

test('insurance: the claim is collected, the patient still pays their share, the doctor gets the fee', options, async ({ hospital, screen, app }) => {
  const patient = `تأمين ${Date.now()}`;
  const before = await hospital.till();

  await hospital.book({ patient, service: 'خدمة مغطاة', doctor: 'د. تأمين', insured: true });

  const claim = async () => {
    await app.open('/insurance/collection');
    await screen.getByRole('tab', 'كل المطالبات').tap();
    await hospital.row(patient).tap();
    await expect(screen.getByRole('dialog')).toBeVisible();
  };
  for (const stage of ['مُرسلة', 'تحت المراجعة', 'معتمدة']) {
    await claim();
    await screen.getByRole('button', 'نقل للمرحلة التالية').tap();
    await expect(hospital.row(patient)).toContainText(stage);
  }
  await claim();
  await screen.getByRole('button', 'تأكيد التحصيل').tap();
  await expect(hospital.row(patient)).toContainText('مسددة');

  await hospital.pay(patient, 200);
  expect(await hospital.till()).toBe(before + 200);

  await hospital.start(patient);
  await hospital.moveTo(patient, 'completed');
  await expect(hospital.row(patient)).toBeHidden();
  await hospital.expectNetDue('د. تأمين', 100);
});

test('uncovered service: the cash stays in the till and completing waits for it', options, async ({ hospital, screen, app }) => {
  const patient = `غير مغطى ${Date.now()}`;
  const before = await hospital.till();

  await hospital.book({ patient, service: 'كشف غير مغطى', doctor: 'د. غير مغطى', insured: true });
  await hospital.start(patient);
  await hospital.moveTo(patient, 'completed');
  await app.open('/booking');
  await expect(hospital.row(patient).getByRole('combobox')).toHaveValue('in_progress');

  await app.open('/insurance/collection');
  await screen.getByRole('tab', 'نقدي المرضى').tap();
  await hospital.row(patient).getByRole('button', 'تحصيل').tap();
  await expect(hospital.row(patient)).toContainText('مدفوع');
  expect(await hospital.till()).toBe(before + 500);

  await hospital.editPhone(patient);
  expect(await hospital.till()).toBe(before + 500);

  await hospital.moveTo(patient, 'completed');
  await expect(hospital.row(patient)).toBeHidden();
  expect(await hospital.till()).toBe(before + 500);
  await hospital.expectNetDue('د. غير مغطى', 100);

  await app.open('/insurance/collection');
  await screen.getByRole('tab', 'كل المطالبات').tap();
  await expect(hospital.row(patient)).toHaveCount(0);
});

test('surgery: saving the report closes the booking and gives the surgeon their dues', options, async ({ hospital, screen, app }) => {
  const patient = `عملية ${Date.now()}`;
  const before = await hospital.till();

  await hospital.book({ patient, service: 'عملية تجربة', doctor: 'د. جراح', dept: 'العمليات' });
  await hospital.pay(patient, 10000);
  expect(await hospital.till()).toBe(before + 10000);

  await app.open('/surgery');
  await screen.getByRole('button', /تقرير/).tap();
  await screen.getByPlaceholder('اكتب تقرير العملية هنا...').fill('تمت العملية بنجاح');
  await screen.getByRole('button', /حفظ التقرير/).tap();
  await expect(screen.getByText('تم حفظ التقرير بنجاح')).toBeVisible();

  await app.open('/booking');
  await expect(hospital.row(patient)).toHaveCount(0);
  await hospital.expectNetDue('د. جراح', 10000);
});

test('cancelling a paid booking gives the money back and leaves the doctor nothing', options, async ({ hospital }) => {
  const patient = `إلغاء ${Date.now()}`;
  const before = await hospital.till();

  await hospital.book({ patient, service: 'كشف كاش', doctor: 'د. إلغاء' });
  await hospital.pay(patient, 500);
  await hospital.expectNetDue('د. إلغاء', 250);
  await hospital.moveTo(patient, 'cancelled');
  await expect(hospital.row(patient)).toBeHidden();

  expect(await hospital.till()).toBe(before);
  await hospital.expectNetDue('د. إلغاء', 0);
});
