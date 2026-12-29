/*
 * The paper sale form (assets/js/sale-form.js) and its settings (assets/js/sale-paper.js): the server's words go into the boxes
 * of a real PDF with the PDF tool the apps come with, what does not fit is left for the pen and said, the questions are asked
 * before anything is filled in, and a business without a form of its own gets a plain sheet.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { page } from './support/mini-dom.mjs';

const APP = 'zorderz-apps/apps/estimate/assets/js/';
const PDFLib = createRequire(import.meta.url)('../../zorderz-apps/apps/jobs/assets/vendor/pdf-lib.min.js');
const words = (n) => n.textContent.replace(/\u00a0/g, ' ');

async function blank(boxes) {
  const doc = await PDFLib.PDFDocument.create(), pg = doc.addPage([612, 792]), form = doc.getForm();
  boxes.forEach(([name, width, height, more], i) => { const f = form.createTextField(name); if (more) { more(f); } f.addToPage(pg, { x: 40, y: 720 - 40 * i, width, height: height || 16 }); });
  return doc.save();
}
async function boxesOf(bytes) {
  const form = (await PDFLib.PDFDocument.load(bytes)).getForm();
  return Object.fromEntries(form.getFields().map((f) => [f.getName(), { text: f.getText() ?? '', shut: f.isReadOnly(), da: f.acroField.getDefaultAppearance() || '' }]));
}
const lib = () => { const p = page({}); p.run(APP + 'sale-form.js'); return p.win.ZESTSaleForm; };

test('the words stand in their boxes, cannot be typed over, and every other box stays open', async () => {
  const r = await lib().fill(PDFLib, await blank([['buyer', 200], ['phone', 120], ['signature', 200]]), { buyer: 'Alex Example', phone: '555\u20130100' });
  const b = await boxesOf(r.bytes);
  assert.deepEqual([b.buyer.text, b.buyer.shut, b.phone.text], ['Alex Example', true, '555-0100']);
  assert.deepEqual([b.signature.text, b.signature.shut], ['', false]);
  assert.match(b.buyer.da, /\/Helv 10 Tf 0 0 0\.45 rg/);
  assert.equal(r.left.length, 0);
});

test('long words are made smaller down to what is still read on paper; what does not fit then is left for the pen', async () => {
  const r = await lib().fill(PDFLib, await blank([['a', 100], ['b', 60], ['c', 120, 60, (f) => f.enableMultiline()], ['d', 200, 16, (f) => f.setMaxLength(3)]]),
    { a: 'Answer sheets, two colors', b: 'Answer sheets, two colors', c: 'Answer sheets, two colors, trimmed, in boxes of 500', d: 'longer than three', gone: 'x' });
  const b = await boxesOf(r.bytes);
  assert.equal(b.a.text, 'Answer sheets, two colors');
  assert.ok(parseFloat(/Helv ([\d.]+)/.exec(b.a.da)[1]) < 10);
  assert.equal(b.c.text, 'Answer sheets, two colors, trimmed, in boxes of 500');
  assert.equal(b.d.text, 'longer than three', 'a box made for fewer letters');
  assert.equal(b.b.text, '');
  assert.deepEqual([...r.left], ['b', 'gone'], 'and one that is not on the form is said too');
});

const CHECK = { contract: '5,000.00', cap: '500.00', fill: '500.00', locked: false, words: [{ where: 'Terms', text: 'Half now' }], seen: 's1', asks_age: true, today: '2026-01-05' };
async function sheet(check, answer, globals = {}) {
  const sent = [], p = page({ html: '<div id="out"></div>', globals: { PDFLib, Uint8Array, zestWidget: {}, navigator: { pdfViewerEnabled: true }, ...globals } });
  p.run(APP + 'sale-form.js');
  const h = (tag, cls, text) => { const n = p.doc.createElement(tag); if (cls) { n.className = cls; } if (text !== undefined && text !== null) { n.textContent = String(text); } return n; };
  const t = { h, btn: (l, c, f) => { const b = h('button', 'zest-btn ' + c, l); b.type = 'button'; b.addEventListener('click', f); return b; }, note: (host, w, c) => host.appendChild(h('div', 'zest-note ' + (c || ''), w)), errText: (r) => r.data.message,
    post: async (a, d) => { sent.push(d); return d.step === 'check' ? { success: true, data: check } : answer; } };
  p.win.ZESTSaleForm.open(p.doc.getElementById('out'), 7, t);
  await p.after(5);
  const press = async (w) => { const b = p.$$('button').find((x) => x.textContent === w); assert.ok(b, 'a button "' + w + '"'); b.click(); for (let i = 0; i < 40; i++) { await p.after(5); await new Promise((r) => setImmediate(r)); } };
  const pick = (name, value) => { const i = p.$$('input[name="' + name + '"]').find((x) => x.value === value); i.checked = true; i.dispatchEvent(new p.win.Event('change', { bubbles: true })); };
  return { p, sent, press, pick, out: () => words(p.doc.getElementById('out')) };
}

test('the questions come first: the down payment or the pen, and the age where the law asks it', async () => {
  const ui = await sheet(CHECK, { success: false, data: { message: 'Answer whether any buyer is 65 or older.' } });
  assert.match(ui.out(), /contract price 5,000\.00/);
  assert.match(ui.out(), /Fill in 500\.00Leave it for the pen/);
  assert.match(ui.out(), /Is any buyer 65 or older\?YesNo/);
  assert.match(ui.out(), /Terms: Half now/);
  await ui.press('Fill in the form');
  assert.deepEqual({ ...ui.sent[1] }, { id: 7, signing: '2026-01-05', down: '500.00', seen: 's1', older: '' });
  assert.match(ui.out(), /Answer whether any buyer/);
  ui.pick('zest-sale-down', '');
  ui.pick('zest-sale-age', 'yes');
  assert.doesNotMatch(ui.out(), /Answer whether any buyer/, 'what was said about the old answers is gone');
  await ui.press('Fill in the form');
  assert.deepEqual([ui.sent[2].down, ui.sent[2].older], ['', 'yes']);
});

test('the filled form can be printed and saved, and what is left for the pen is said', async () => {
  const pdf = Buffer.from(await blank([['buyer', 200]])).toString('base64');
  const ui = await sheet({ ...CHECK, asks_age: false }, { success: true, data: { facts: {}, form: { pdf, name: 'sale-form-1001.pdf', fields: { buyer: 'Alex Example', other: 'x' } }, say: ['The last day to cancel was left for you to write.'] } });
  await ui.press('Fill in the form');
  assert.match(ui.out(), /Your form is filled in\. Read it before anybody signs\./);
  assert.match(ui.out(), /PrintSave PDF/);
  assert.equal(ui.p.$$('a').find((a) => words(a) === 'Save PDF').download, 'sale-form-1001.pdf');
  assert.match(ui.out(), /last day to cancel was left/);
  assert.match(ui.out(), /left for the pen, because .*: other\./);
});

test('without a form of its own there is the plain sheet, with the figures that are missing as lines for the pen', async () => {
  const d = { facts: { number: '1001', prepared: 'Alex Example', items: [{ what: 'Lamp', notes: '', qty: '2', price: '80.00' }], contract: '80.00', down: '', final: '', notes: [] }, form: null, say: ['Your blank sale form could not be read.'] };
  const ui = await sheet({ ...CHECK, asks_age: false }, { success: true, data: d });
  await ui.press('Fill in the form');
  assert.match(ui.out(), /could not be read\.Print the sheet/);
  const rows = ui.p.win.ZESTSaleForm._.facts(d).map((x) => x.join(': '));
  assert.deepEqual([...rows], ['Estimate: 1001', 'Customer: Alex Example', 'Line 1: Lamp, quantity 2, 80.00', 'Contract price: 80.00', 'Down payment: ____________________', 'Final payment: ____________________']);
});

test('a form that cannot be filled in here still gives the sheet', async () => {
  const ui = await sheet({ ...CHECK, asks_age: false }, { success: true, data: { facts: { items: [] }, form: { pdf: Buffer.from('no pdf').toString('base64'), name: 'x.pdf', fields: {} }, say: [] } });
  await ui.press('Fill in the form');
  assert.match(ui.out(), /could not be filled in on this device\. This is the plain sheet\.Print the sheet/);
});

test('a box is only guessed where its name says what it is; what somebody signs or decides never', () => {
  const p = page({ globals: { zestSalePaper: { words: {}, facts: {} } } });
  p.run(APP + 'sale-paper.js');
  const g = p.win.ZESTSalePaper.guess;
  assert.deepEqual(['buyer_name', 'Phone', 'item_1', 'qty_2', 'amt_12', 'Contract Price', 'downpayment', 'job_zip', 'est_no'].map(g), ['prepared', 'phone', 'items.0.what', 'items.1.qty', 'items.11.price', 'contract', 'down', 'zip', 'number']);
  assert.deepEqual(['buyer_signature', 'date_signed', 'second_buyer_name', 'registration_no', 'initials', 'Text7', 'item_0'].map(g), ['', '', '', '', '', '', '']);
});

test('an estimate the billing system could not be asked for says how old it is, and that goes back with the press', async () => {
  const s = await sheet({ ...CHECK, asks_age: false, as_of: 1767600000, old: 'This is the estimate as it stood on Jan 5, 8:00 AM.' }, { success: false, data: { message: 'x' } });
  assert.match(s.out(), /as it stood on Jan 5/);
  await s.press('Fill in the form');
  assert.equal(s.sent[1].as_of, 1767600000);
});
