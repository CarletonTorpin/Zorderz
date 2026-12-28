/*
 * What a business chose about its paper, as the Document desk's screens use it: the day a new invoice is due, how many lines
 * a document may have, and the business's own words on the printed page (the kit's paper).
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { desk, doc } from './support/desk-page.mjs';

const saved = (args) => ({ id: 'd_' + 'b'.repeat(20), number: args.number || 'DESK-I-1222-ABCD', version: 2, fb_client: '', deposit: null });
async function invoice(more) {
  const p = await desk({ save: saved }, more);
  await p.press('Invoices');
  await p.press('New invoice');
  return p;
}

test('a new invoice starts with the due date the business set, and nothing starts one where it set none', async () => {
  let p = await invoice({ boot: { due_days: 14 } });
  assert.equal(p.box('Due date').value, '2027-01-05');
  assert.equal(p.box('Terms').value, 'Due by January 5, 2027', 'and the terms say the same day');
  p = await invoice({ boot: { due_days: 0 } });
  assert.equal(p.box('Due date').value, '2026-12-22', 'due at once');
  p = await invoice({});
  assert.equal(p.box('Due date').value, '');
  assert.equal(p.box('Terms').value, 'Due upon completion');
});

test('an invoice that is there keeps its own due date', async () => {
  const row = { id: 'd_' + 'a'.repeat(20), kind: 'invoice', number: 'DESK-I-1222-ABCD', status: 'draft', customer: 'Sam Example', total: '251.00', paid: '0.00', due: '251.00', created_at: '2026-12-22T17:00:00Z', by: 'Alex', emailed_at: '', fb_state: 'waiting', fb_number: '', approved_at: '', customer_view: {}, salesperson: null };
  const p = await desk({ list: () => ({ docs: [row], next: null, unchecked: 0 }), get: () => doc({ kind: 'invoice', number: 'DESK-I-1222-ABCD', due_date: '' }) }, { boot: { due_days: 14 } });
  await p.press(p.$('.zest-dk-row'));
  await p.press('Edit');
  assert.equal(p.box('Due date').value, '');
});

test('the number of lines is the server\'s', async () => {
  const count = async (more, n) => {
    const p = await desk({}, more);
    await p.press('New estimate');
    for (let i = p.$$('.zest-dk-line').length; i < n; i++) { await p.press('+ Add a line'); }
    return { p, lines: p.$$('.zest-dk-line').length, says: p.text('.zest-dk-foot .zest-dk-status') };
  };
  let r = await count({ boot: { limits: { lines: 3 } } }, 5);
  assert.equal(r.lines, 4, 'three, and one more while one is free');
  assert.match(r.says, /\b3\b/);
  r = await count({ boot: { limits: { lines: 80 } } }, 70);
  assert.equal(r.lines, 70);
  r = await count({}, 63);
  assert.equal(r.lines, 61, 'sixty where nobody chose');
});

test('the page speaks the words that came with the document, and its own where none came', async () => {
  const p = await desk();
  const paper = (words) => p.win.ZDZ.ui.paper({ kind: 'invoice', number: '1001', issued: '2026-12-22', due: '2027-01-05', billed_to: ['Sam Example'], reference: 'R', money: true, currency: 'EUR', notes: 'n', terms: 't', words,
    lines: [{ name: 'Repair', description: '', qty: '2', rate: '10.00', amount: '20.00' }], totals: { subtotal: '20.00', discount: '1.00', tax: '2.00', total: '21.00', paid: '1.00', due: '20.00' } });
  const own = paper(undefined).textContent;
  for (const w of ['Invoice', 'Billed To', 'Date of Issue', 'Due Date', 'Invoice Number', 'Reference', 'Amount Due (EUR)', 'Description', 'Rate', 'Qty', 'Line Total', 'Subtotal', 'Discount', 'Tax', 'Total', 'Amount Paid', 'Notes', 'Terms']) { assert.ok(own.includes(w), w); }
  assert.equal(paper({}).textContent, own);
  assert.equal(paper({ invoice: '', total: 7 }).textContent, own, 'an empty or odd word is no word');
  const de = paper({ invoice: 'Rechnung', billed_to: 'An', invoice_number: 'Rechnungsnummer', line_total: 'Betrag', tax: 'MwSt.', amount_due: '<b>Offen</b>' });
  assert.ok(de.textContent.includes('Rechnungsnummer') && de.textContent.includes('MwSt.') && de.textContent.includes('Due Date'));
  assert.ok(de.textContent.includes('<b>Offen</b> (EUR)'), 'markup is text');
  assert.equal(de.querySelectorAll('b').length, 0);
});

/* ================================================================== a business that charges a tax */

const VAT = { taxes: [{ label: 'VAT 19% on $251.00', amount: '47.69' }], total: '298.69' };
async function priced(handlers, more = { boot: { tax: true } }) {
  const p = await desk(handlers, more);
  await p.press('New estimate');
  const [name, qty, rate] = p.$('.zest-dk-line').querySelectorAll('input');
  p.type(name, 'Repair visit');
  p.type(qty, '2');
  p.type(rate, '125.50');
  return { p, rate, total: () => p.text('.zest-dk-total') };
}

test('the editor\'s total has the tax the server works out, and says so while it is still to come', async () => {
  const { p, rate, total } = await priced({ tax: () => VAT });
  assert.match(total(), /^\$251\.00, before the tax\. Working out/);
  assert.equal(p.all('tax').length, 0, 'not on every key');
  await p.tick(600);
  assert.equal(p.all('tax').length, 1);
  assert.deepEqual(JSON.parse(p.last('tax').lines).map((l) => [l.name, l.qty, l.rate]), [['Repair visit', '2', '125.50']]);
  assert.equal(total(), 'VAT 19% on $251.00: $47.69Estimate total $298.69');
  p.type(rate, '');
  assert.match(total(), /before the tax \(a line needs/, 'a line without its price: no total with a tax is said');
  p.type(rate, '125.50');
  assert.equal(total(), 'VAT 19% on $251.00: $47.69Estimate total $298.69', 'as it was: known already');
  await p.tick(600);
  assert.equal(p.all('tax').length, 1);
});

test('an answer that comes late, or not at all, never stands for other lines', async () => {
  let open;
  const { p, rate, total } = await priced({ tax: () => new Promise((r) => { open = () => r(VAT); }) });
  await p.tick(600);
  p.type(rate, '300');
  open();
  await p.settle();
  assert.match(total(), /^\$600\.00, before the tax/, 'the first answer was for the price before');
  const q = await priced({ tax: () => ({ lost: true }) });
  await q.p.tick(600);
  assert.match(q.total(), /^\$251\.00, before the tax\. It could not be worked out just now; Save adds it\.$/);
});

test('without a tax the editor asks nothing and adds up as it did', async () => {
  const { p, total } = await priced({ tax: () => VAT }, {});
  assert.equal(total(), 'Estimate total $251.00');
  await p.tick(600);
  assert.equal(p.all('tax').length, 0);
});

test('a line for each tax on the page; a document that knows only the sum has one', async () => {
  const p = await desk();
  const paper = (totals) => [...p.win.ZDZ.ui.paper({ kind: 'estimate', number: '1', issued: '2026-12-22', billed_to: [], money: true, lines: [], totals }).querySelectorAll('.zdz-paper-trow')].map((r) => r.textContent.replace(/\u00a0/g, ' '));
  assert.deepEqual(paper({ subtotal: '110.00', tax: '19.70', total: '129.70', taxes: [{ label: 'VAT 19% on $100.00', amount: '19.00' }, { label: '<b>VAT</b> 7% on $10.00', amount: '0.70' }] }),
    ['Subtotal110.00', 'VAT 19% on $100.0019.00', '<b>VAT</b> 7% on $10.000.70', 'Estimate Total (USD)$129.70']);
  assert.deepEqual(paper({ subtotal: '110.00', tax: '19.70', total: '129.70' }), ['Subtotal110.00', 'Tax19.70', 'Estimate Total (USD)$129.70']);
});
