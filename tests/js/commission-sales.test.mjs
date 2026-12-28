/*
 * Commission's page, "What was sold" (zorderz-apps/apps/commission/assets/js/sales.js): the days asked for, the three ways to
 * read an answer, what is under an invoice, the file, and slow answers. The shipped scripts run with the theme's kit.
 * Run: node --test tests/js/commission-sales.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, read, settle } from './support/mini-dom.mjs';

const APP = 'zorderz-apps/apps/commission/';
const HTML = `<div class="zcc-widget" data-today="2026-03-20" data-payer="1"><details class="zcc-sales"><summary>What was sold</summary>
  <button type="button" class="zcc-sales-month" data-month="0">This month</button><button type="button" class="zcc-sales-month" data-month="-1">Last month</button>
  <input type="date" class="zcc-sales-from" value="2026-03-01"><input type="date" class="zcc-sales-to" value="2026-03-20">
  <button type="button" class="zcc-sales-run">Show sales</button><div class="zcc-sales-result"></div></details></div>`;
const INV = [
  { number: '1002', customer: 'Example <b>One</b>', postcode: '62704', date: '2026-02-10', date_is: 'paid', status: 'paid', who: 'Alex (AL)', nobody: false, pieces: 3, sum: 1050, kinds: { lamp: [3, 1100], '-other': [0, -50] },
    rows: [{ kind: 'lamp', label: 'Table lamp', brand: 'Example Brand', pieces: 3, sum: 1100 }, { kind: '-other', label: 'Discount', brand: '', pieces: 0, sum: -50 }] },
  { number: '1001', customer: 'Second', postcode: '', date: '2026-02-03', date_is: 'issued', status: 'partial', who: 'QQ', nobody: true, pieces: 2.5, sum: 500, kinds: { shelf: [2.5, 500] }, rows: [{ kind: 'shelf', label: 'Shelf', brand: '', pieces: 2.5, sum: 500 }] }];
const g = (key, label, pieces, sum, jobs, items) => ({ key, label, pieces, sum, jobs, items });
const REPORT = { date_start: '2026-02-01', date_end: '2026-02-28', kinds: [{ key: 'lamp', label: 'Lamps' }, { key: 'shelf', label: 'Shelves' }, { key: '-other', label: 'Other' }], invoices: INV,
  by_kind: [g('lamp', 'Lamps', 3, 1100, 1, [{ label: 'Table lamp', pieces: 3, sum: 1100, jobs: 1 }]), g('shelf', 'Shelves', 2.5, 500, 1, [{ label: 'Shelf', pieces: 2.5, sum: 500, jobs: 1 }]), g('-other', 'Other', 0, -50, 1, [])],
  by_brand: [g('Example Brand', 'Example Brand', 3, 1100, 1, []), g('', 'No brand', 2.5, 500, 1, [])],
  total: { invoices: 2, pieces: 5.5, sum: 1550 }, nobody: { invoices: 1, sum: 500 }, look: { count: 201, lines: [{ number: '1001', text: 'Shelf <i>white</i>', why: 'It counts no piece.' }] } };

async function open(answers) {
  const asked = [], saved = [];
  const p = page({ html: HTML, now: Date.UTC(2026, 2, 20, 18), globals: {
    zdzData: { l10n: {} }, zccCfg: { restUrl: 'https://app.example.com/wp-json/zorderz/v1/commission/', nonce: 'n1', appId: 'commission-calculator' }, zccSales: { postcode: 'ZIP' },
    Blob: function (parts) { this.text = parts.join(''); },
    fetch: (url) => {
      const u = new URL(url), q = { path: u.pathname.split('/commission/')[1], ...Object.fromEntries(u.searchParams) };
      asked.push(q);
      return Promise.resolve(answers(q)).then((a) => { if (a instanceof Error) { throw a; } return { ok: !a.code, status: a.code ? 403 : 200, text: () => Promise.resolve(JSON.stringify(a)) }; });
    } } });
  p.win.URL = { createObjectURL: (b) => { saved.push(b.text); return 'blob:1'; }, revokeObjectURL() {} };
  p.run('zorderz/assets/js/zdz-kit.js').run(APP + 'assets/js/widget.js').run(APP + 'assets/js/sales.js');
  Object.assign(p, { asked, saved, box: () => p.$('.zcc-sales-result'), says: () => p.$('.zcc-sales-result').seen, press: (words) => p.$$('.zcc-sales-result button').find((b) => b.textContent === words).click() });
  await settle();
  return p;
}

test('every field the script looks for is in the app\'s own form', () => {
  const js = read(APP + 'assets/js/sales.js'), php = read(APP + 'includes/class-zcc-app.php');
  const wants = [...js.matchAll(/\bq\( '\.([\w-]+)' \)/g)].map((m) => m[1]).concat('zcc-sales', 'zcc-sales-month');
  assert.equal(wants.length, 6);
  wants.forEach((c) => assert.match(php, new RegExp('class="[^"]*\\b' + c + '\\b'), c));
});

test('nothing is read until somebody asks; last month is its first and its last day', async () => {
  const p = await open(() => REPORT);
  assert.deepEqual(p.asked, []);
  p.$$('.zcc-sales-month')[1].click();
  await p.after(50);
  p.$$('.zcc-sales-month')[0].click();
  await p.after(50);
  assert.deepEqual(p.asked, [{ path: 'sales', date_start: '2026-02-01', date_end: '2026-02-28' }, { path: 'sales', date_start: '2026-03-01', date_end: '2026-03-20' }]);
  p.$('.zcc-sales-to').value = '';
  p.$('.zcc-sales-run').click();
  await p.after(50);
  assert.deepEqual([p.asked.length, p.says()], [2, 'Choose both days first.']);
});

test('invoice by invoice: a column for each kind, in pieces or money, and a name is text', async () => {
  const p = await open(() => REPORT);
  p.$('.zcc-sales-run').click();
  await p.after(50);
  assert.match(p.says(), /\$1,550\.00.*Invoices: 2, pieces: 5\.5\./s);
  assert.deepEqual(p.$$('.zcc-sales-table th').map((c) => c.textContent).slice(0, 9), ['Invoice', 'Date', 'Customer', 'ZIP', 'Sold by', 'Lamps', 'Shelves', 'Other', 'Billed']);
  const cells = () => p.$$('.zcc-sales-row').map((r) => r.children.map((c) => c.textContent));
  assert.deepEqual(cells(), [['#1002', '02/10/2026', 'Example <b>One</b>', '62704', 'Alex (AL)', '3', '–', '–', '$1,050.00'], ['#1001', '02/03/2026', 'Second', '', 'Nobody: the code QQ is not known', '–', '2.5', '–', '$500.00']]);
  p.press('Money');
  assert.deepEqual(cells()[0].slice(5), ['$1,100.00', '–', '-$50.00', '$1,050.00']);
  assert.deepEqual(p.$('.zcc-sales-table tfoot tr').children.map((c) => c.textContent), ['Total', '$1,100.00', '$500.00', '-$50.00', '$1,550.00']);
  assert.equal(p.asked.length, 1, 'another way to read it asks for nothing');
});

test('what is on an invoice, and the invoice itself inside it', async () => {
  const p = await open((q) => (q.path === 'invoice' ? { ok: false, message: 'Not today.' } : REPORT));
  p.$('.zcc-sales-run').click();
  await p.after(50);
  const toggle = p.$$('.zcc-sales-toggle')[0];
  toggle.click();
  assert.equal(toggle.getAttribute('aria-expanded'), 'true');
  assert.deepEqual(p.$$('.zcc-sales-more tr').map((r) => r.children.map((c) => c.textContent)), [['Item', 'Pieces', 'Billed'], ['Table lamp · Example Brand', '3', '$1,100.00'], ['Discount', '–', '-$50.00']]);
  toggle.click();
  assert.equal(p.$$('.zcc-sales-more').length, 0);
  p.$$('.zcc-sales-row .zcc-inv-num')[1].click();
  await p.after(50);
  assert.deepEqual(p.asked[1], { path: 'invoice', number: '1001', where: 'sales', target: '0' });
  assert.match(p.$('.zcc-sales-more').seen, /Partly paid.*Not today\./s);
});

test('the sales of nobody by themselves', async () => {
  const p = await open(() => REPORT);
  p.$('.zcc-sales-run').click();
  await p.after(50);
  assert.match(p.says(), /Nobody is named as the salesperson of 1 of them, \$500\.00 in all\./);
  p.press('Show only these');
  assert.deepEqual([p.$$('.zcc-sales-row').length, p.$$('.zcc-sales-table tfoot').length], [1, 0], 'the total is of all of them, so it is not under a part');
  p.press('Show every invoice');
  assert.equal(p.$$('.zcc-sales-row').length, 2);
});

test('the totals by kind and by brand, and the lines to look at', async () => {
  const p = await open(() => REPORT);
  p.$('.zcc-sales-run').click();
  await p.after(50);
  p.press('By kind');
  assert.deepEqual(p.$$('.zcc-sales-totals tr').map((r) => r.children.map((c) => c.textContent)).slice(1, 4), [['Lamps', '3', '$1,100.00', '1'], ['Table lamp', '3', '$1,100.00', '1'], ['Shelves', '2.5', '$500.00', '1']]);
  p.press('By brand');
  assert.deepEqual(p.$$('.zcc-sales-totals tr').map((r) => r.children[0].textContent), ['', 'Example Brand', 'No brand']);
  assert.match(p.says(), /Lines that count no piece: 201.*Shelf <i>white<\/i>.*These are the first 1\./s);
});

test('the file is of the days that are shown, whatever stands in the fields by now', async () => {
  const p = await open((q) => (q.format ? { name: 'sales.csv', csv: 'a,b' } : REPORT));
  p.$('.zcc-sales-run').click();
  await p.after(50);
  p.$('.zcc-sales-from').value = '2025-01-01';
  p.press('Save as CSV');
  await p.after(50);
  assert.deepEqual([p.asked[1], p.saved], [{ path: 'sales', date_start: '2026-02-01', date_end: '2026-02-28', format: 'csv' }, ['a,b']]);
});

test('a slow answer to an earlier question is dropped, and a refusal is said', async () => {
  let let_go;
  const p = await open((q) => (q.date_start === '2026-02-01' ? new Promise((r) => { let_go = () => r(REPORT); }) : { code: 'zcc_forbidden', message: 'Not yours to see.' }));
  p.$$('.zcc-sales-month')[1].click();
  p.$$('.zcc-sales-month')[0].click();
  await p.after(50);
  let_go();
  await p.after(50);
  assert.equal(p.says(), 'Not yours to see.');
});
