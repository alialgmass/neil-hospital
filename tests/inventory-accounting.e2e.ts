import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { expect } from 'e2e';
import { options, test } from './support/hospital';

/**
 * Every way supplies enter the store: the inventory account (1051) must move
 * by exactly what the stock's value moved, against the right account.
 *
 * Needs a disposable database (E2E_THROWAWAY_DB=1) with the supplier
 * "مورد تجربة", the catalog product "قطرة تجربة" (قطرات ومراهم, cost 25) and
 * empty stock lines at cost 10 named "مستلزم …" as used below.
 */

// eslint-disable-next-line @typescript-eslint/no-explicit-any
function store({ hospital, app, screen, browser }: any) {
  const dialog = () => screen.getByRole('dialog');
  const purchaseField = (label: string) =>
    browser.locator(`[role=dialog] div:has(> label:text-is("${label}")) > :is(input, select)`);

  return {
    async stockValue(): Promise<number> {
      await app.open('/inventory');
      return browser.evaluate(() => {
        const raw = document.querySelector('script[data-page]')?.textContent
          || document.querySelector('[data-page]')?.getAttribute('data-page') || '{}';
        return JSON.parse(raw).props.kpis.value;
      });
    },

    async snapshot() {
      return { ledger: await hospital.ledger(), value: await this.stockValue() };
    },

    /** The ledger moved as expected, and 1051 moved with the stock. */
    async expectPosted(before: Awaited<ReturnType<typeof this.snapshot>>, expected: Record<string, number>) {
      const value = await this.stockValue();
      await hospital.expectMoved(before.ledger, expected);
      expect(Math.round((value - before.value) * 100) / 100, 'stock value').toBe(expected['1051']);
    },

    async addPermit(source: string, item: string, qty: number, cost: number, extra: Record<string, string> = {}) {
      await app.open('/stock-permits');
      await screen.getByRole('button', 'إذن إضافة').tap();
      const selects = dialog().getByRole('combobox');
      await selects.nth(0).selectOption({ value: source });
      if (extra.supplier) await selects.nth(1).selectOption(extra.supplier);
      if (extra.department) await selects.nth(1).selectOption({ value: extra.department });
      await screen.getByRole('button', '+ إضافة صنف').tap();
      await selects.last().selectOption(item);
      await dialog().getByRole('spinbutton').nth(0).fill(String(qty));
      await dialog().getByRole('spinbutton').nth(1).fill(String(cost));
      await screen.getByRole('button', 'إصدار الإذن').tap();
      await expect(dialog()).toBeHidden();
    },

    async purchase(item: string, qty: number, cost: number, { supplier = '', paid = 0, discount = 0 } = {}) {
      await app.open('/purchases');
      await screen.getByRole('button', 'فاتورة جديدة').tap();
      if (supplier) await purchaseField('المورد').selectOption(supplier);
      await dialog().getByPlaceholder('اسم الصنف أو الكود').fill(item);
      await browser.locator(`[role=dialog] li:has-text("${item}"), [role=dialog] button:has-text("${item}")`).first().tap();
      await dialog().getByRole('spinbutton').nth(0).fill(String(qty));
      await dialog().getByPlaceholder('سعر الشراء').fill(String(cost));
      await purchaseField('الخصم (ج)').fill(String(discount));
      await purchaseField('المدفوع (ج)').fill(String(paid));
      await dialog().getByRole('button', /حفظ|تسجيل/).tap();
    },

    async openLine(item: string, action: string) {
      await app.open(`/inventory?search=${encodeURIComponent(item)}`);
      await hospital.row(item).getByRole('button', action).tap();
      await expect(dialog()).toBeVisible();
    },
  };
}

test('add permit: posted against the supplier, the opening balance or the department', options, async (fixtures) => {
  const s = store(fixtures);

  let before = await s.snapshot();
  await s.addPermit('opening_balance', 'مستلزم إذن', 5, 10);
  await s.expectPosted(before, { '1051': 50, '3020': -50, '1010': 0 });

  before = await s.snapshot();
  await s.addPermit('supplier', 'مستلزم إذن', 4, 10, { supplier: 'مورد تجربة' });
  await s.expectPosted(before, { '1051': 40, '3020': 0, '1010': 0 });

  before = await s.snapshot();
  await s.addPermit('dept_return', 'مستلزم إذن', 3, 10, { department: 'surgery' });
  await s.expectPosted(before, { '1051': 30, '5010': -30 });
});

test('opening stock from the store screen', options, async (fixtures) => {
  const { screen, app } = fixtures;
  const s = store(fixtures);
  const before = await s.snapshot();
  await app.open('/inventory');
  await screen.getByRole('button', '+ رصيد افتتاحي').tap();
  const dialog = screen.getByRole('dialog');
  await dialog.getByText(/قطرات ومراهم/).tap();
  await dialog.getByText('قطرة تجربة').tap();
  await dialog.getByRole('spinbutton').first().fill('4');
  await dialog.getByRole('button', 'حفظ').tap();
  await expect(dialog).toBeHidden();
  await s.expectPosted(before, { '1051': 100, '3020': -100 });
});

test('purchase invoice: cash, partly paid and with a discount', options, async (fixtures) => {
  const { screen } = fixtures;
  const s = store(fixtures);

  let before = await s.snapshot();
  await s.purchase('مستلزم شراء', 10, 10, { paid: 100 });
  await expect(screen.getByRole('dialog')).toBeHidden();
  await s.expectPosted(before, { '1051': 100, '1010': -100 });

  before = await s.snapshot();
  await s.purchase('مستلزم شراء', 10, 10, { supplier: 'مورد تجربة', paid: 30 });
  await expect(screen.getByRole('dialog')).toBeHidden();
  await s.expectPosted(before, { '1051': 100, '1010': -30 });

  before = await s.snapshot();
  await s.purchase('مستلزم خصم', 10, 10, { paid: 80, discount: 20 });
  await expect(screen.getByRole('dialog')).toBeHidden();
  const after = await s.snapshot();
  expect(after.value - before.value, 'stock moves with 1051').toBe(after.ledger('1051') - before.ledger('1051'));
});

test('a typed item name reaches the stock with its entry', options, async (fixtures) => {
  const { app, screen } = fixtures;
  const s = store(fixtures);
  const typed = `صنف مكتوب ${Date.now()}`;
  const before = await s.snapshot();
  await app.open('/purchases');
  await screen.getByRole('button', 'فاتورة جديدة').tap();
  const dialog = screen.getByRole('dialog');
  await dialog.getByPlaceholder('اسم الصنف أو الكود').fill(typed);
  await dialog.getByRole('spinbutton').nth(0).fill('3');
  await dialog.getByPlaceholder('سعر الشراء').fill('20');
  await dialog.getByRole('spinbutton').last().fill('60');
  await dialog.getByRole('button', 'تسجيل الفاتورة').tap();
  await expect(dialog).toBeHidden();
  await s.expectPosted(before, { '1051': 60, '1010': -60 });
  await app.open(`/inventory?search=${encodeURIComponent(typed)}`);
  await expect(fixtures.hospital.row(typed)).toBeVisible();
});

test('a credit purchase without a supplier is refused and leaves the stock alone', options, async (fixtures) => {
  const s = store(fixtures);
  const before = await s.snapshot();
  await s.purchase('مستلزم بدون مورد', 7, 10);
  await expect(fixtures.screen.getByText(/لازم يكون ليها مورد/).first()).toBeVisible();
  await s.expectPosted(before, { '1051': 0, '1010': 0 });
});

test('a new price on stock already held is posted', options, async (fixtures) => {
  const { screen, browser } = fixtures;
  const s = store(fixtures);
  await s.addPermit('opening_balance', 'مستلزم سعر', 10, 10);

  let before = await s.snapshot();
  await s.purchase('مستلزم سعر', 10, 16, { paid: 160 });
  await expect(screen.getByRole('dialog')).toBeHidden();
  const after = await s.snapshot();
  expect(after.ledger('1010') - before.ledger('1010')).toBe(-160);
  expect(after.value - before.value, 'stock moves with 1051').toBe(after.ledger('1051') - before.ledger('1051'));

  await s.addPermit('opening_balance', 'مستلزم تعديل', 10, 10);
  before = await s.snapshot();
  await s.openLine('مستلزم تعديل', 'تعديل');
  const cost = browser.locator('[role=dialog] div:has(> label:text-is("سعر الشراء")) > input');
  const old = Number(await cost.inputValue());
  await cost.fill(String(old + 2));
  await screen.getByRole('dialog').getByRole('button', 'حفظ').tap();
  await expect(screen.getByRole('dialog')).toBeHidden();
  const edited = await s.snapshot();
  expect(edited.value, 'the edit changed the stock value').toBeGreaterThan(before.value);
  expect(edited.value - before.value, 'stock moves with 1051').toBe(edited.ledger('1051') - before.ledger('1051'));
});

test('imported purchases are posted, and one that cannot be posted is skipped', options, async (fixtures) => {
  const { app, screen, browser } = fixtures;
  const s = store(fixtures);
  const file = join(mkdtempSync(join(tmpdir(), 'purchases-')), 'purchases.csv');
  const run = Date.now();
  writeFileSync(file, [
    'رقم الفاتورة,المورد,التاريخ,التخفيض,المدفوع,اسم الصنف,الكمية,سعر الوحدة,ملاحظات',
    `IMP-${run},مورد تجربة,2026-12-30,0,0,مستلزم استيراد,6,10,`,
    `IMX-${run},,2026-12-30,0,0,مستلزم استيراد,9,10,`,
  ].join('\n'));

  const before = await s.snapshot();
  await app.open('/purchases');
  await screen.getByRole('button', 'استيراد').tap();
  await browser.locator('[role=dialog] input[type=file]').setInputFiles(file);
  await screen.getByRole('dialog').getByRole('button', 'استيراد').tap();
  await expect(screen.getByRole('dialog')).toBeHidden();
  await s.expectPosted(before, { '1051': 60, '1010': 0 });
});
