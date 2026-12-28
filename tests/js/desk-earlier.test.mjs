/*
 * The Document desk's Earlier tab (assets/js/desk.js): the estimates and invoices that began in the billing system, as the
 * site's own copy has them, sending one again from the desk, and taking a payment on an invoice.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { desk, doc, no, lost, gate } from './support/desk-page.mjs';

const est = (n, more) => Object.assign({ kind: 'estimate', fb_id: 'E' + n, number: String(n), customer: 'Sam Example', sp: 'AX', area: 'Springfield', item: 'Repair', status: 'sent', open: true, issued: '2026-11-02', total: '100.00', desk: null }, more);
const inv = (n, more) => Object.assign({ kind: 'invoice', fb_id: 'I' + n, number: String(n), customer: 'Riley Example', sp: '', area: 'Northtown', item: 'Visit', state: 'unpaid', overdue: false, issued: '2026-10-05', total: '100.00', paid: '0.00', owed: '100.00', desk: null }, more);
const list = (rows, more) => Object.assign({ allowed: true, kind: rows[0] ? rows[0].kind : 'estimate', q: '', rows, more: false, capped: false, as_of: '2026-12-22T12:00:00Z', desk_known: true }, more);
const ROWS = [est(1001), est(1002, { status: 'draft', customer: 'Casey Example' }), est(1003, { status: 'accepted', open: false }), est(1004, { open: false, status: 'archived', desk: { emailed_count: 1, emailed_at: '2026-12-20T10:00:00Z' } }), est(1005, { fb_only: true, customer: 'Jordan <b>' })];
const INVOICES = [inv(2001, { overdue: true }), inv(2002, { state: 'paid', paid: '100.00', owed: '0.00' }), inv(2003, { state: 'part', paid: '40.00', owed: '60.00' }), inv(2004, { state: 'draft' })];
const both = (a) => (a.kind === 'invoice' ? list(INVOICES) : list(ROWS));
const shown = (p) => p.texts('.zest-dk-old-list .zest-dk-row-num');
async function earlier(handlers = {}, more = {}) { const p = await desk({ old_list: both, ...handlers }, more); return p.press('Earlier'); }

const old = (more = {}, answer = {}) => Object.assign({
  old: Object.assign({ kind: 'estimate', fb_id: 'E1001', number: '1001', status: 'sent', fb_word: 'sent', as_of: '2026-12-22T12:00:00Z', changed_at: '', email: 'sam@example.com', total: '100.00', paid: '0.00', owed: '100.00', can_resend: true, resend_no: '', can_pay: false, pay_no: '', can_new: true }, more),
  desk: null, doc: {}, paper: Object.assign({}, doc().paper, { number: '1001' }),
}, answer);
const oldInvoice = (more, answer) => old(Object.assign({ kind: 'invoice', fb_id: 'I2001', number: '2001', status: 'unpaid', can_new: false, can_pay: true }, more), answer);

test('Earlier opens on the open ones; each filter says how many of how many', async () => {
  const p = await earlier();
  assert.equal(p.last('old_list').kind, 'estimate');
  assert.match(p.text('.zest-dk-old .zest-dk-sub'), /^Estimates from Example Books, as this site last saved them\./);
  assert.deepEqual(shown(p), ['Estimate 1001', 'Estimate 1002', 'Estimate 1005']);
  assert.equal(p.text('.zest-dk-old-count'), '3 of 5 shown');
  assert.match(p.text('.zest-dk-old-asof'), /^Status in Example Books as of Dec 22 at /);
  await p.press('Accepted');
  assert.deepEqual(shown(p), ['Estimate 1003']);
  await p.press('Sent again here');
  assert.deepEqual(shown(p), ['Estimate 1004']);
  assert.match(p.text('.zest-dk-old-list .zest-dk-row-meta'), /^11\/02\/2026 · Springfield · Repair · sent again Dec 20 at /);
  await p.press('All');
  assert.equal(p.text('.zest-dk-old-count'), '5 shown');
  assert.equal(p.all('old_list').length, 1, 'the filters ask nothing');
});

test('one the site has only a summary of cannot be opened', async () => {
  const p = await earlier();
  const r = p.$$('.zest-dk-old-row')[2];
  assert.equal(r.tagName, 'DIV');
  assert.match(r.textContent, /Jordan <b>.*Made in Example Books: no lines here/);
  r.click();
  await p.settle();
  assert.equal(p.all('old_get').length, 0);
});

test('typing searches the list, and Find in all asks the server with the newest words', async () => {
  const g = gate();
  const p = await earlier({ old_list: async (a) => { if (!a.q) { return both(a); } if (a.q === 'slow') { await g.wait; } return list([est(9)], { q: a.q, more: a.q === 'many', capped: a.q === 'broad' }); } });
  const q = p.$('.zest-dk-old-q input');
  p.type(q, 'casey');
  assert.deepEqual(shown(p), ['Estimate 1002']);
  p.type(q, 'nobody');
  assert.match(p.text('.zest-dk-old-list'), /^None here\. Find in all looks through every date\.$/);
  p.type(q, 'x');
  await p.press('Find in all');
  assert.equal(p.text('.zest-dk-old-count'), 'Type at least two letters or digits to find.');
  p.type(q, 'riley');
  await p.press('Find in all');
  assert.equal(p.text('.zest-dk-old-count'), '1 found for "riley", any date.');
  assert.equal(p.$('.zest-dk-old-filters').hidden, true);
  p.type(q, 'riley e');
  assert.equal(p.$('.zest-dk-old-filters').hidden, false, 'other words: the list again');
  p.type(q, 'broad'); await p.press('Find in all');
  assert.match(p.text('.zest-dk-old-count'), /only the newest matches could be checked/);
  p.type(q, 'many'); await p.press('Find in all');
  assert.match(p.text('.zest-dk-old-count'), /^1 found for "many", any date \(the newest 1; type more/);
  p.type(q, 'slow');
  assert.equal(p.key(q, 'Enter').defaultPrevented, true);
  await p.settle();
  p.type(q, 'far away');
  p.key(q, 'Enter');
  g.open();
  await p.settle();
  assert.equal(p.last('old_list').q, 'far away', 'the newest words go when the first answer lands');
  assert.equal(p.text('.zest-dk-old-count'), '1 found for "far away", any date.');
});

test('a find that fails is said on the count line, unless other words are typed by then', async () => {
  const p = await earlier({ old_list: (a) => (a.q ? no('The site\'s copy could not be read just now.') : both(a)) });
  const q = p.$('.zest-dk-old-q input');
  p.type(q, 'sam');
  await p.press('Find in all');
  assert.equal(p.text('.zest-dk-old-count'), 'The site\'s copy could not be read just now.');
});

test('invoices open on the owed ones, with a filter and words of their own', async () => {
  const p = await earlier();
  p.type(p.$('.zest-dk-old-q input'), 'casey');
  await p.press(p.$$('.zest-dk-old-kind .zest-dk-segbtn')[1]);
  assert.equal(p.$('.zest-dk-old-q input').value, '', 'the words typed on Estimates do not follow');
  assert.deepEqual(shown(p), ['Invoice 2001', 'Invoice 2003'], 'a draft and a paid one are not owed');
  assert.deepEqual(p.chips(), ['Nothing paid', 'Overdue', 'Part paid']);
  assert.match(p.texts('.zest-dk-row-meta')[1], /paid \$40\.00, owes \$60\.00$/);
  await p.press(p.$$('.zest-dk-old-kind .zest-dk-segbtn')[0]);
  assert.equal(p.$('.zest-dk-old-q input').value, 'casey');
});

test('a list that is not whole says so; one that is not for this account shows no rows', async () => {
  let p = await earlier({ old_list: () => list(ROWS, { capped: true, desk_known: false, as_of: '' }) });
  assert.equal(p.text('.zest-dk-old-asof'), 'Status in Example Books as of the site\'s last copy. Not all could be checked at once: Find in all, with a name or number, looks further. The desk\'s own records could not be read just now, so what was sent again is not shown.');
  p = await earlier({ old_list: () => ({ allowed: false, message: 'Earlier estimates and invoices are shown to people who use Estimates.', rows: [est(1)] }) });
  assert.match(p.text('.zest-dk-old-list'), /^Earlier estimates and invoices are shown to people who use Estimates\.$/);
  p = await earlier({ old_list: (a, n) => (n === 1 ? no('The site\'s copy could not be read just now.', 'read_failed') : both(a)) });
  await p.press('Try again');
  assert.equal(shown(p).length, 3);
});

test('one opened: the saved copy to read, what the desk did with it, and what may be done from here', async () => {
  const p = await earlier({ old_get: () => old({}, { desk: { id: 'd_9', emailed_at: '2026-12-20T10:00:00Z', emailed_count: 2, sent_to: 'sam@example.com', pays_waiting: 1, viewed: 1 } }), get: () => doc({ linked: true, temporary: false, number: '1001', fb_state: 'done' }) });
  await p.press(p.$('.zest-dk-old-row'));
  assert.deepEqual([p.last('old_get').kind, p.last('old_get').fb_id], ['estimate', 'E1001']);
  assert.match(p.text('.zest-dk-old-note'), /^Estimate #1001 of Example Books\. This is the site's saved copy, as of Dec 22 at .*, to read\.$/);
  assert.match(p.text(), /Sent again from the desk Dec 20 at .* \(2 times\), last to sam@example\.com\./);
  assert.match(p.text(), /A payment recorded here waits for Example Books\./);
  assert.deepEqual(p.chips(), ['Sent', 'Viewed', 'Sent again here']);
  assert.equal(p.offers('Edit') || p.offers('Void') || p.offers('Take a payment'), false);
  assert.ok(p.offers('Make a new estimate from it'));
  assert.ok(p.at(p.$('.zest-dk-title')));
  await p.press('Open the desk\'s copy');
  assert.equal(p.last('get').id, 'd_9');
});

test('Send again: the address on file, asked with it, its record first and then one email', async () => {
  const p = await earlier({ old_get: () => old(), old_link: () => ({ id: 'd_9', made: true }), email: () => ({ via: 'mailbox', link: true }) });
  await p.press(p.$('.zest-dk-old-row'));
  await p.press('Send again from the desk');
  assert.equal(p.box('To').value, 'sam@example.com');
  assert.match(p.text('.zest-dk-sheet'), /The address on file is filled in\. You can type another\./);
  for (const bad of ['', 'sam@example', 'sam..@example.com ,x', 'sam@example.com.']) {
    p.type('To', bad);
    await p.press('Send…');
    assert.match(p.text('.zest-dk-sheet'), bad ? /That email address does not look right/ : /Type the customer's email address\./, bad);
  }
  p.type('To', 'Sam.E+x@example.com');
  await p.press('Send…');
  assert.equal(p.text('.zest-dk-ask p'), 'Send estimate 1001 to Sam.E+x@example.com?');
  assert.equal(p.all('old_link').length, 0);
  const yes = p.button('Send now');
  yes.click(); yes.click();
  await p.settle();
  assert.deepEqual(p.all('old_link'), [{ do: 'old_link', nonce: 'n0nce', kind: 'estimate', fb_id: 'E1001', 'for': 'send', to: 'Sam.E+x@example.com' }]);
  assert.deepEqual(p.all('email').map((s) => [s.id, s.to]), [['d_9', 'Sam.E+x@example.com']]);
  assert.equal(p.all('old_get').length, 2, 'read again');
});

test('a record that could not be made emails nothing, and may be pressed again', async () => {
  const p = await earlier({ old_get: () => old(), old_link: (a, n) => (n === 1 ? lost() : { id: 'd_9' }), email: () => ({ via: 'site', link: true }) });
  await p.press(p.$('.zest-dk-old-row'));
  await p.press('Send again from the desk');
  await p.press('Send…');
  await p.press('Send now');
  assert.match(p.text('.zest-dk-ask'), /Nothing was emailed\. Press Send now again\.$/);
  assert.equal(p.all('email').length, 0);
  await p.press('Send now');
  assert.equal(p.all('email').length, 1);
});

test('an email that may have gone from here is looked at again, never sent again blind', async () => {
  const p = await earlier({ old_get: () => old(), old_link: () => ({ id: 'd_9' }), email: lost });
  await p.press(p.$('.zest-dk-old-row'));
  await p.press('Send again from the desk');
  await p.press('Send…');
  await p.press('Send now');
  p.button('Send now').click();
  await p.settle();
  assert.equal(p.all('email').length, 1);
  await p.tick(2600);
  assert.equal(p.all('old_get').length, 2);
});

test('one that may not be sent says why, and a new estimate can still be made from it', async () => {
  const p = await earlier({ old_get: () => old({ can_resend: false, resend_no: 'It asks for a deposit over the limit.' }), prefill: () => ({ customer: { first: 'Sam' }, lines: [{ name: 'Repair', qty: '1', rate: '10' }], notes: '', terms: '', reference: '', from_fb: '', from_old: 'E1001', for_uid: 0 }), save: (a) => ({ id: 'd_8', number: a.number }), get: () => doc() });
  await p.press(p.$('.zest-dk-old-row'));
  assert.equal(p.offers('Send again from the desk'), false);
  assert.equal(p.text('.zest-dk-old-no'), 'It asks for a deposit over the limit.');
  await p.press('Make a new estimate from it');
  await p.tick(1);
  assert.equal(p.last('prefill').fb_id, 'E1001', 'by its id: its number may be anybody\'s');
  assert.equal(p.box('First name').value, 'Sam');
  assert.equal(p.$('.zest-dk-forsel').value, '', 'whose sale it is cannot be told: a person chooses');
  p.type(p.$('.zest-dk-forsel'), '7');
  await p.press('Save estimate');
  assert.equal(p.last('save').from_old, 'E1001');
});

test('a payment on an earlier invoice: its record first, then the desk\'s own form on it', async () => {
  const p = await earlier({ old_get: () => oldInvoice(), old_link: () => Object.assign({ id: 'd_9' }, doc({ id: 'd_9', kind: 'invoice', linked: true, number: '2001', pay_no: '', totals: { subtotal: '100.00', total: '100.00', paid: '0.00', due: '100.00' } })), pay: (a) => doc({ id: a.id, kind: 'invoice', linked: true, number: '2001' }) });
  await p.press(p.$$('.zest-dk-old-kind .zest-dk-segbtn')[1]);
  await p.press(p.$('.zest-dk-old-row'));
  assert.match(p.text(), /Total \$100\.00 · paid \$0\.00 · owed \$100\.00 \(as of Dec 22 at /);
  await p.press('Take a payment');
  assert.deepEqual([p.last('old_link').for, 'to' in p.last('old_link')], ['pay', false]);
  assert.equal(p.text('.zest-dk-sheet h3'), 'Record a payment on 2001');
  await p.press(p.$('.zest-dk-paygo'));
  assert.equal(p.last('pay').id, 'd_9');
});

test('a payment that would be refused now: the reason, and no form', async () => {
  for (const [answer, words] of [[() => Object.assign({ id: 'd_9' }, doc({ kind: 'invoice', linked: true, pay_no: 'It was paid in full since.' })), /^It was paid in full since\.$/], [() => no('It was deleted there.', 'deleted'), /^It was deleted there\.$/], [lost, /Nothing was recorded\. Try again\.$/]]) {
    const p = await earlier({ old_get: () => oldInvoice(), old_link: answer });
    await p.press(p.$$('.zest-dk-old-kind .zest-dk-segbtn')[1]);
    await p.press(p.$('.zest-dk-old-row'));
    await p.press('Take a payment');
    assert.match(p.text('.zest-dk-panel'), words);
    assert.equal(p.has('.zest-dk-paygo'), false);
    assert.equal(p.button('Take a payment').getAttribute('aria-disabled'), null);
  }
});

test('the desk\'s copy of one is emailed to an address that may be typed, with no second record', async () => {
  const p = await desk({ list: () => ({ docs: [{ id: 'd_9', kind: 'estimate', number: '1001', linked: true, customer_view: {} }], next: null }), get: () => doc({ id: 'd_9', linked: true, temporary: false, number: '1001', fb_state: 'done', editable: false }), email: () => ({ via: 'mailbox', link: true }) });
  await p.press(p.$('.zest-dk-row'));
  await p.press('Email to customer');
  assert.match(p.text('.zest-dk-sheet'), /The address it came onto the desk with is filled in\./);
  p.type('To', 'riley@example.com');
  await p.press('Send…');
  await p.press('Send now');
  assert.equal(p.all('old_link').length, 0);
  assert.deepEqual([p.last('email').id, p.last('email').to], ['d_9', 'riley@example.com']);
});
