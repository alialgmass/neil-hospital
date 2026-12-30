import { expect } from 'e2e';
import { options, test } from './support/hospital';

/** Insurance and contract cases; needs the data described in ./support/hospital. */

const name = (label: string) => `${label} ${Date.now()}`;

test('labs: the doctor waits for the insurer, and closing the claim keeps the fee', options, async ({ hospital }) => {
  const patient = name('فحص تأمين');
  const before = await hospital.ledger();
  await hospital.book({ patient, service: 'فحص تأمين', doctor: 'د. فحص تأمين', dept: 'الفحوصات', insured: true });
  await hospital.pay(patient, 200);
  await hospital.complete(patient);
  await hospital.expectNetDue('د. فحص تأمين', 0);

  await hospital.advanceClaim(patient, 'مُرسلة', 'تحت المراجعة', 'معتمدة');
  await hospital.collectClaim(patient);
  await hospital.expectNetDue('د. فحص تأمين', 200);
  await hospital.advanceClaim(patient, 'مقفولة');
  await hospital.expectNetDue('د. فحص تأمين', 200);
  await hospital.expectMoved(before, { '1010': 200, '1020': 800, '4120': -800, '4020': -200, '5130': 200 });
});

test('surgery: a short collection writes off the rest and leaves the fees alone', options, async ({ hospital, screen }) => {
  const patient = name('جراحة تأمين');
  const before = await hospital.ledger();
  await hospital.book({ patient, service: 'جراحة تأمين', doctor: 'د. عمليات تأمين', dept: 'العمليات', insured: true });
  await hospital.anaesthetist(patient, 'د. تخدير', 400);
  await hospital.pay(patient, 2000);
  await hospital.writeSurgeryReport(patient);
  await expect(screen.getByText('تم حفظ التقرير بنجاح')).toBeVisible();
  await hospital.expectNetDue('د. عمليات تأمين', 1100);

  await hospital.advanceClaim(patient, 'مُرسلة', 'تحت المراجعة', 'معتمدة');
  await hospital.collectClaim(patient, 7500, 150);
  await hospital.expectNetDue('د. عمليات تأمين', 1100);
  await hospital.expectMoved(before, {
    '1010': 2000, '1020': 7350, '1080': 150, '5300': 500, '4130': -8000, '4030': -2000, '5130': 1500,
  });
});

test('a rejection after completion reverses the claim revenue, and resending restores it', options, async ({ hospital }) => {
  const patient = name('رفض');
  const before = await hospital.ledger();
  await hospital.book({ patient, service: 'خدمة مغطاة', doctor: 'د. رفض', insured: true });
  await hospital.complete(patient);
  await hospital.expectNetDue('د. رفض', 100);
  await hospital.advanceClaim(patient, 'مُرسلة');
  await hospital.rejectClaim(patient);
  await hospital.expectMoved(before, { '4110': 0 });
  await hospital.expectNetDue('د. رفض', 100);
  await hospital.advanceClaim(patient, 'مُرسلة');
  await hospital.expectMoved(before, { '4110': -800, '5130': 100 });
});

test('a case whose claim was rejected cannot be completed', options, async ({ hospital, app }) => {
  const patient = name('مرفوض');
  await hospital.book({ patient, service: 'خدمة مغطاة', doctor: 'د. مرفوض', insured: true });
  await hospital.start(patient);
  await hospital.advanceClaim(patient, 'مُرسلة');
  await hospital.rejectClaim(patient);
  await hospital.moveTo(patient, 'completed');
  await app.open('/booking');
  await expect(hospital.row(patient).getByRole('combobox')).toHaveValue('in_progress');
  await hospital.expectNetDue('د. مرفوض', 0);
});

test('cancelling an insurance case takes back the claim and the patient share', options, async ({ hospital }) => {
  const patient = name('ملغي تأمين');
  const before = await hospital.ledger();
  await hospital.book({ patient, service: 'خدمة مغطاة', doctor: 'د. ملغي تأمين', insured: true });
  await hospital.pay(patient, 200);
  await hospital.cancel(patient);
  await hospital.expectNetDue('د. ملغي تأمين', 0);
  await hospital.expectMoved(before, { '1010': 0, '4110': 0, '4010': 0, '5130': 0 });
});

test('moving a case from insurance to cash drops the claim', options, async ({ hospital, app, screen }) => {
  const patient = name('تحويل');
  const before = await hospital.ledger();
  await hospital.book({ patient, service: 'خدمة مغطاة', doctor: 'د. تحويل', insured: true });
  await hospital.switchToCash(patient);
  await app.open('/insurance/collection');
  await screen.getByRole('tab', 'كل المطالبات').tap();
  await expect(hospital.row(patient)).toHaveCount(0);
  await hospital.pay(patient, 1000);
  await hospital.expectNetDue('د. تحويل', 500);
  await hospital.expectMoved(before, { '1010': 1000, '4110': 0, '4010': -1000, '5110': 500, '5130': 0 });
});

test('contract: the agreed fee is due when the case is completed', options, async ({ hospital }) => {
  const patient = name('تعاقد');
  const before = await hospital.ledger();
  await hospital.book({ patient, service: 'كشف تعاقد', doctor: 'د. تعاقد', contract: true });
  await hospital.expectNetDue('د. تعاقد', 0);
  await hospital.complete(patient);
  await hospital.expectNetDue('د. تعاقد', 100);
  await hospital.expectMoved(before, { '1010': 0, '5110': 100, '5130': 0 });
});
