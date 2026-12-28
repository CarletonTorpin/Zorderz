/*
 * One document of the Document desk over an opened estimate or invoice (assets/js/desk-layer.js with desk.js): it opens on that
 * very document, does there what the desk does, and goes back to the window it came from; what was typed is never lost
 * without a question, and the page underneath cannot be reached meanwhile.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { desk, doc, no, read } from './support/desk-page.mjs';

const ID = 'd_' + 'a'.repeat(20), INV = 'd_' + 'b'.repeat(20);
const OLD = { kind: 'invoice', fb_id: '88', number: '2001', status: 'unpaid', fb_word: 'unpaid', as_of: '2026-12-22T12:00:00Z', changed_at: '', email: 'sam@example.com', total: '100.00', paid: '0.00', owed: '100.00', can_resend: true, resend_no: '', can_pay: true, pay_no: '', can_new: false };
const old = (more) => ({ old: { ...OLD, ...more }, desk: null, doc: {}, paper: { ...doc().paper, number: '2001' } });

/** The layer over a page that has a button on it. */
async function layer(what, handlers = {}, before = () => {}) {
  const p = await desk({ get: () => doc({ est_row: 5 }), ...handlers });
  p.win.zestDesk.nonce = 'n0nce';
  p.win.zestDesk.ajaxurl = '/ajax';
  vm.runInContext(read('zorderz-apps/apps/estimate/assets/js/desk-layer.js'), p.win);
  before(p.win);
  p.root.focus();
  p.sent.length = 0;
  const closed = [];
  const opened = p.win.ZESTDeskLayer.open(what, (info) => closed.push({ ...info }));
  await p.settle();
  const box = () => p.body.querySelector('.zest-layer');
  return { p, opened, closed, box, words: () => (box() ? box().textContent.replace(/\u00a0/g, ' ') : ''), press: async (w) => p.press(p.button(w, box()) || w), key: async (at) => { const e = p.key(at || box(), 'Escape'); await p.settle(); return e; } };
}

test('it opens on that very document, over the page, and Back closes it', async () => {
  const l = await layer({ doc: ID });
  assert.equal(l.opened, true);
  assert.deepEqual(l.p.sent.map((s) => s.do), ['boot', 'get'], 'no list in between');
  assert.match(l.words(), /Estimate DESK-E-1222-ABCD/);
  assert.ok(l.p.button('Make invoice from this', l.box()) && l.p.button('Download PDF', l.box()));
  assert.equal(l.p.button('Email to customer', l.box()), null, 'it is sent from Estimates');
  assert.equal(l.p.root.inert, true, 'the page underneath is out of reach');
  await l.press('‹ Back');
  assert.equal(l.box(), null);
  assert.equal(l.p.root.inert, false);
  assert.deepEqual(l.closed, [{ did: false }], 'nothing was done, so nothing has to be read again');
  assert.equal(l.p.all('list').length, 0, 'the list underneath is not the desk\'s');
});

test('an invoice made from it: Back out of the editor is the estimate again, and typed words are asked about', async () => {
  const l = await layer({ doc: ID });
  await l.press('Make invoice from this');
  assert.match(l.words(), /New invoice/);
  const notes = l.box().querySelectorAll('textarea').pop();
  l.p.type(notes, 'Ring twice.');
  await l.key();   // (the keyboard's place is not in a box here)
  assert.match(l.words(), /Leave/, 'Escape asks as Back does');
  assert.ok(l.box());
  await l.p.press(l.box().querySelector('.zest-dk-confirm').querySelectorAll('button')[0]);
  assert.match(l.words(), /Estimate DESK-E-1222-ABCD/);
  await l.key();
  assert.equal(l.box(), null);
});

test('Back of the browser or the phone does what Back on the screen does, and never closes the app underneath', async () => {
  const past = [{ zdzApp: 'estimate-creator' }];
  let spent = 0;
  const hear = [];
  const l = await layer({ doc: ID }, {}, (win) => {
    win.Bridge = { _skipPops: 0 };
    win.history = { get state() { return past[past.length - 1]; }, pushState: (s) => past.push(s), back: () => { past.pop(); spent++; hear.slice().forEach((f) => f({ state: past[past.length - 1] })); } };
    const on = win.addEventListener, off = win.removeEventListener;
    win.addEventListener = (e, f) => (e === 'popstate' ? hear.push(f) : on.call(win, e, f));
    win.removeEventListener = (e, f) => (e === 'popstate' ? hear.splice(hear.indexOf(f), 1) : off.call(win, e, f));
  });
  const back = async () => { past.pop(); hear.slice().forEach((f) => f({ state: past[past.length - 1] })); await l.p.settle(); };
  assert.deepEqual(past.map((s) => [s.zdzApp, !!s.zestLayer]), [['estimate-creator', false], ['estimate-creator', true]], 'an entry over the app\'s own');
  await l.press('Make invoice from this');
  l.p.type(l.box().querySelectorAll('textarea').pop(), 'Ring twice.');
  await back();
  assert.ok(l.box() && /Leave/.test(l.words()), 'what was typed is asked about');
  assert.equal(past.length, 2, 'and Back is there once more');
  await l.p.press(l.box().querySelector('.zest-dk-confirm').querySelectorAll('button')[0]);
  await back();
  assert.deepEqual([l.box(), past.length, spent, l.p.win.Bridge._skipPops, hear.length], [null, 1, 0, 0, 0]);
  assert.equal(l.p.win.ZESTDeskLayer.open({ doc: ID }), true);
  await l.p.settle();
  await l.press('‹ Back');
  assert.deepEqual([l.box(), past.length, spent, l.p.win.Bridge._skipPops], [null, 1, 1, 1], 'closed on the screen: its entry is taken back, and the shell is told not to mind');
});

test('an invoice of the billing system: a payment is taken on it, and the window underneath hears that something was done', async () => {
  const paid = doc({ id: INV, kind: 'invoice', number: '2001', linked: true, totals: { subtotal: '100.00', total: '100.00', paid: '100.00', due: '0.00' } });
  const l = await layer({ old: { kind: 'invoice', id: '88' } }, { old_get: () => old(), old_link: () => ({ id: INV, made: true, ...doc({ id: INV, kind: 'invoice', number: '2001', linked: true, pay_no: '', totals: { subtotal: '100.00', total: '100.00', paid: '0.00', due: '100.00' } }) }), pay: () => paid });
  assert.deepEqual(l.p.sent.slice(1).map((s) => [s.do, s.kind, s.fb_id]), [['old_get', 'invoice', '88']]);
  assert.match(l.words(), /Invoice 2001/);
  await l.press('Take a payment');
  assert.equal(l.p.last('old_link').for, 'pay');
  await l.p.press(l.box().querySelector('.zest-dk-methods').querySelectorAll('button')[2]);
  await l.press('Record payment');
  if (!l.p.all('pay').length) { await l.p.press(l.box().querySelectorAll('.zest-dk-confirm button')[0]); }
  assert.equal(l.p.all('pay').length, 1);
  await l.press('‹ Back');
  assert.deepEqual(l.closed, [{ did: true }]);
});

test('its PDF and an invoice from an estimate of the billing system: the desk\'s record first, and nothing is emailed', async () => {
  const rec = doc({ id: ID, number: '1001', linked: true });
  const l = await layer({ old: { kind: 'estimate', id: '77' } }, { old_get: () => old({ kind: 'estimate', fb_id: '77', number: '1001', can_pay: false, can_new: true }), old_link: () => ({ id: ID, made: true, ...rec }), pdf: () => ({ filename: 'estimate-1001.pdf', pdf: Buffer.from('%PDF').toString('base64') }) });
  assert.equal(l.p.button('Make a new estimate from it', l.box()), null, 'over an opened estimate a second one is not offered');
  await l.press('Download PDF');
  assert.deepEqual([l.p.last('old_link').for, l.p.last('old_link').to, l.p.last('pdf').id, l.p.files.length], ['paper', undefined, ID, 1]);
  await l.press('Make invoice from this');
  assert.match(l.words(), /New invoice.*1001/);
  assert.equal(l.p.all('email').length, 0);
});

test('one that may not go to its customer has no PDF and no invoice there either, and says why', async () => {
  const l = await layer({ old: { kind: 'estimate', id: '77' } }, { old_get: () => old({ kind: 'estimate', number: '1001', can_resend: false, resend_no: 'It was declined.', can_pay: false }) });
  assert.match(l.words(), /It was declined\./);
  assert.equal(l.p.button('Download PDF', l.box()), null);
  assert.equal(l.p.button('Make invoice from this', l.box()), null);
});

test('an accepted estimate is not sent again, and has its invoice and its PDF', async () => {
  const l = await layer({ old: { kind: 'estimate', id: '77' } }, { old_get: () => old({ kind: 'estimate', number: '1001', status: 'accepted', can_resend: false, can_paper: true, resend_no: 'This estimate is already accepted. Send its invoice instead.', can_pay: false }) });
  assert.match(l.words(), /already accepted/);
  assert.ok(l.p.button('Download PDF', l.box()) && l.p.button('Make invoice from this', l.box()));
});

test('when it cannot be read: why, the way back, and Try again', async () => {
  const l = await layer({ doc: ID }, { get: () => no('That document was not found.') });
  assert.match(l.words(), /That document was not found\./);
  await l.press('‹ Back');
  assert.deepEqual([l.box(), l.closed], [null, [{ did: false }]]);
});

test('Escape in a box leaves the box first, and nothing closes while a request runs', async () => {
  let go;
  const l = await layer({ doc: ID }, { get: () => doc({ kind: 'invoice', id: ID }), pdf: () => new Promise((r) => { go = r; }) });
  await l.press('Record payment');
  const amount = l.box().querySelector('.zest-dk-panel').querySelector('input');
  amount.focus();
  amount.blur = amount.blur || function () { l.p.doc.activeElement = l.p.body; };
  await l.key(amount);
  assert.ok(l.box(), 'out of the box only');
  l.p.press(l.p.button('Download PDF', l.box()));
  await l.p.settle();
  await l.key();
  assert.ok(l.box(), 'a request is under way');
  go({ filename: 'a.pdf', pdf: '' });
  await l.p.settle();
  await l.key();
  assert.equal(l.box(), null);
});

test('without the desk on the page there is no layer', async () => {
  const p = await desk();
  vm.runInContext(read('zorderz-apps/apps/estimate/assets/js/desk-layer.js'), p.win);
  assert.equal(p.win.ZESTDeskLayer.can(), false, 'no key of its own');
  assert.equal(p.win.ZESTDeskLayer.open({ doc: ID }), false);
  p.win.zestDesk.nonce = 'n0nce';
  assert.equal(p.win.ZESTDeskLayer.open({}), false);
});
