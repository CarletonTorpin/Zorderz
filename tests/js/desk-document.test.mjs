/*
 * One document on the Document desk (assets/js/desk.js): what its page says, and its actions: email, payments, void, the
 * customer's link and the PDF. Each action goes out once, and one whose answer never came is looked at, never repeated blind.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { desk, doc, no, lost, gate } from './support/desk-page.mjs';

const ID = 'd_' + 'a'.repeat(20);
const row = { id: ID, kind: 'estimate', number: 'DESK-E-1222-ABCD', status: 'draft', customer: 'Sam Example', total: '251.00', paid: '0.00', due: '251.00', created_at: '2026-12-22T17:00:00Z', customer_view: {} };
const invoice = (more = {}, answer = {}) => doc(Object.assign({ kind: 'invoice', number: 'DESK-I-1222-ABCD' }, more), answer);
/** The document opened from the list. `get`: what each read of it answers. */
async function open(get, handlers = {}, more = {}) {
  const p = await desk({ list: () => ({ docs: [row], next: null }), get: (a, n) => (typeof get === 'function' ? get(n) : get), ...handlers }, more);
  return p.press(p.$('.zest-dk-row'));
}
const EMAILED = { status: 'emailed', emailed_at: '2026-12-22T17:30:05Z', emailed_count: 1, customer_view: { link: true, since: '2026-12-22T17:30:00Z', state: 'on', until: '2027-03-22T17:30:05Z', next: true, can_off: true, opened: {}, viewed: {}, engaged: {} } };
const FOUND = (more = {}) => ({ findings: [Object.assign({ where: 'Notes', words: 'half <b>now</b>', why: '50% is over the 10% limit', sure: true, fixable: true }, more)], blocking: more.sure === false ? 0 : 1, limit: '' });

/* ================================================================== what the page says */

test('another screen opens the desk on one invoice: once, and Back goes to the invoices', async () => {
  const p = await desk({ list: () => ({ docs: [row], next: null }), get: () => invoice() }, { openOn: { id: ID, kind: 'invoice' } });
  assert.deepEqual([p.all('get').map((s) => s.id), p.all('list').length], [[ID], 0]);
  assert.equal(p.win.ZESTDeskOpen, null);
  await p.press(p.$('.zest-dk-back'));
  assert.equal(p.last('list').kind, 'invoice');
  const bad = await desk({ list: () => ({ docs: [row], next: null }) }, { openOn: { id: '<b>', kind: 'invoice' } });
  assert.equal(bad.all('get').length, 0, 'what is no document of the desk opens its list');
});

test('its number: temporary, its own for good, or the one the billing system gave it', async () => {
  let p = await open(doc());
  assert.equal(p.text('.zest-dk-temp'), 'Temporary estimate number DESK-E-1222-ABCDExample Books will give it a number of its own. The document is the same either way.');
  p = await open(invoice({ temporary: false }), {}, { boot: { billing: { connected: false } } });
  assert.equal(p.text('.zest-dk-temp'), 'Invoice number DESK-I-1222-ABCD');
  p = await open(doc({ fb_state: 'done', fb_number: '1001' }));
  assert.equal(p.has('.zest-dk-temp'), false);
  assert.equal(p.text('.zest-dk-fb'), 'In Example Books as #1001 (was DESK-E-1222-ABCD).');
});

test('what the customer did with the link, in words, and nothing before there is one', async () => {
  let p = await open(doc());
  assert.equal(p.has('.zest-dk-cust'), false);
  p = await open(doc(EMAILED));
  assert.match(p.text('.zest-dk-cust'), /^CustomerNot opened yetThe customer's link works until Mar 2\d, 2027 \(90 days after the last email\)\./);
  p = await open(doc({ ...EMAILED, customer_view: { ...EMAILED.customer_view, opened: { first: '2026-12-22T18:00:00Z', last: '2026-12-22T19:00:00Z', count: 2 }, viewed: { first: 'soon', last: '', count: 1 } } }));
  assert.match(p.text('.zest-dk-cust'), /^CustomerOpened 2 times, last Dec 2\d at [\d:]+ [AP]MViewed once/);
  assert.doesNotMatch(p.text('.zest-dk-cust'), /Not opened yet|soon/);
  assert.match(p.text(), /Emailed Dec 2\d at [\d:]+ [AP]M\./);
  p = await open(doc({ ...EMAILED, emailed_at: '2026-12-20T17:30:05Z' }));
  assert.doesNotMatch(p.text(), /Not opened yet/, 'the link was made by a send that then failed');
});

test('an approval: when, where the billing system is with it, and no Edit any more', async () => {
  const approved = { approved_at: '2026-12-22T19:05:00Z', editable: true, fb_accept: 'waiting' };
  let p = await open(doc(approved));
  assert.match(p.chips().join('|'), /\|Approved Dec 2\d at \d+:05 [AP]M$/);
  assert.match(p.text('.zest-dk-cust'), /Example Books will show it as accepted once it catches up\./);
  assert.equal(p.offers('Edit'), false, 'even when the answer says it may be edited');
  assert.equal(p.offers('Make invoice from this'), true);
  p = await open(doc({ ...approved, approved_changed: true, fb_accept: 'failed' }));
  assert.equal(p.chips().pop(), 'Approved as sent; it has changed: check by hand');
  assert.doesNotMatch(p.text('.zest-dk-cust'), /Not marked accepted/, 'one thing is said, not two');
  p = await open(doc({ ...approved, status: 'void' }));
  assert.match(p.text('.zest-dk-cust'), /Approved Dec/);
  assert.doesNotMatch(p.text('.zest-dk-cust'), /Example Books/);
  p = await open(doc(approved), {}, { boot: { billing: { connected: false } } });
  assert.doesNotMatch(p.text('.zest-dk-cust'), /billing system/);
});

test('a void document offers nothing', async () => {
  const p = await open(invoice({ status: 'void', ...{ customer_view: EMAILED.customer_view } }));
  assert.deepEqual(p.chips(), ['Void']);
  for (const b of ['Email to customer', 'Record payment', 'Download PDF', 'Edit', 'Void', 'Turn off the customer\'s link']) { assert.equal(p.offers(b), false, b); }
});

test('only what the server allows: Edit, Void, a payment\'s Void, Record payment while something is due', async () => {
  const pays = [{ id: 'p_1', amount: '40.00', paid_on: '2026-12-20', method: 'check', check_no: '111', by: 'Alex', fb_state: 'waiting', void: false, can_void: false }, { id: 'p_2', amount: '5.00', paid_on: '2026-12-21', method: 'cash', by: '', fb_state: '', void: true, can_void: true }];
  let p = await open(invoice({ editable: false, can_void: false, pays, totals: { subtotal: '251.00', total: '251.00', paid: '40.00', due: '211.00' } }));
  assert.equal(p.offers('Edit') || p.offers('Void'), false);
  assert.deepEqual(p.texts('.zest-dk-paytext'), ['$40.00 · Check #111 · 12/20/2026 · Alex', '$5.00 · Cash · 12/21/2026 · void']);
  assert.equal(p.offers('Record payment'), true);
  p = await open(invoice({ totals: { subtotal: '251.00', total: '251.00', paid: '251.00', due: '0.00' } }));
  assert.equal(p.offers('Record payment'), false);
  assert.deepEqual(p.chips(), ['Paid', 'Draft', 'Waiting for Example Books']);
});

test('a document of the billing system itself: its own number, no salesperson, and why a payment is refused', async () => {
  const p = await open(invoice({ linked: true, temporary: false, number: '1001', fb_state: 'done', salesperson: null, 'for': null, editable: false, can_void: false, pay_no: 'Nothing is owed on it any more.' }));
  assert.equal(p.text('.zest-dk-linked'), 'Invoice #1001 of Example Books. Payments recorded here are passed on to Example Books.');
  assert.equal(p.has('.zest-dk-for'), false);
  assert.deepEqual(p.chips(), ['Draft']);
  assert.equal(p.offers('Record payment'), false);
  assert.equal(p.text('.zest-dk-pay-no'), 'Nothing is owed on it any more.');
  await p.press('‹ Back');
  assert.equal(p.last('old_list').kind, 'invoice', 'back to Earlier, where it is listed');
});

test('the paper is the customer\'s copy; the kit draws it, and a plain one stands in without the kit', async () => {
  const paper = doc().paper, more = { paper: Object.assign({}, paper, { ship_to: ['2 Second Street', '', 'Northtown'], notes: 'Bring <i>keys</i>' }) };
  let p = await open(doc({}, more));
  assert.equal(p.text('.zest-dk-ships'), 'Ships to: 2 Second Street, Northtown');
  assert.match(p.text('.zest-dk-paper'), /Repair visit/);
  assert.equal(p.$$('.zest-dk-paper i').length, 0);
  p = await open(doc({}, more), {}, { kit: false });
  assert.match(p.text('.zest-dk-plain'), /^Estimate DESK-E-1222-ABCD.*Sam ExampleRepair visit2\$125\.50\$251\.00Estimate total \$251\.00Bring <i>keys<\/i>Due upon completion$/);
});

test('a document that cannot be read: its words, Try again, and the way back', async () => {
  const p = await open((n) => (n === 1 ? no('This document could not be checked just now. Try again in a minute.', 'read_failed') : doc()));
  assert.match(p.text(), /could not be checked just now/);
  assert.ok(p.offers('‹ Back to the list'));
  await p.press('Try again');
  assert.ok(p.offers('Email to customer'));
});

test('the keyboard\'s place goes with the person from screen to screen, and is never taken from somebody elsewhere', async () => {
  const g = gate(), rows = { docs: [row], next: null };
  let reads = 0;
  const p = await desk({ list: () => rows, get: async () => { if (++reads === 3) { await g.wait; } return reads === 2 ? no('Not just now.') : doc(); } });
  assert.ok(p.at(p.body), 'a page that has only just loaded keeps its own place');
  await p.press(p.$('.zest-dk-row'));
  assert.ok(p.at(p.$('.zest-dk-title')));
  await p.press('‹ Back');
  assert.ok(p.at(p.$('.zest-dk-title')));
  await p.press('Invoices');
  assert.ok(p.at(p.$('.zest-dk-tab.is-on')) && p.text('.zest-dk-tab.is-on') === 'Invoices');
  await p.press(p.$('.zest-dk-row'));
  assert.ok(p.at(p.button('Try again')));
  const other = p.doc.createElement('input');   // another part of the page
  p.body.appendChild(other);
  p.button('Try again').click();
  other.focus();
  g.open();
  await p.settle();
  assert.ok(p.offers('Email to customer') && p.at(other));
});

/* ================================================================== the deposit limit */

test('a sure ask: this person can change it, or who can, or nobody any more', async () => {
  let p = await open(doc({}, { deposit: FOUND() }));
  assert.equal(p.text('.zest-dk-dep'), 'This estimate asks for a deposit over the limit.It can\'t be emailed until this is changed.Notes: "half <b>now</b>" (50% is over the 10% limit)');
  assert.ok(p.offers('Email to customer') && p.offers('Edit'), 'they may still try, and change it');

  p = await open(doc({ editable: false, by: 'Jordan', ask_maker: 'Jordan' }, { deposit: FOUND({ fixable: false }) }));
  assert.equal(p.text('.zest-dk-dep-hold'), 'It can\'t be emailed until this is changed. Ask Jordan, who made it, or an administrator or the office, to change it.');
  assert.match(p.text('.zest-dk-dep'), /Change it by hand\.$/);
  assert.equal(p.offers('Email to customer') || p.offers('Download PDF'), false, 'surely refused: no button to press');

  p = await open(doc({ editable: false, ask_maker: '' }, { deposit: FOUND() }));
  assert.match(p.text('.zest-dk-dep-hold'), /Ask an administrator or the office to change it\.$/);
  p = await open(doc({ editable: false, changeable: false, fb_state: 'done' }, { deposit: FOUND() }));
  assert.match(p.text('.zest-dk-dep-hold'), /Once it is in Example Books, its wording can be changed in Estimates\.$/);
  p = await open(doc({ editable: false, changeable: false, fb_state: 'sending' }, { deposit: FOUND() }));
  assert.match(p.text('.zest-dk-dep-hold'), /^It is on its way to Example Books just now/);
  p = await open(doc({ editable: false, changeable: false }, { deposit: FOUND() }), {}, { boot: { billing: { connected: false } } });
  assert.equal(p.text('.zest-dk-dep-hold'), 'It can no longer be changed here, so it can\'t be emailed as it is. Make a new one with the right wording.');
});

test('a possible ask warns and holds nothing up; an answer that says nothing shows nothing', async () => {
  let p = await open(invoice({}, { deposit: FOUND({ sure: false }) }));
  assert.match(p.text('.zest-dk-dep'), /^Check this: it may ask for a deposit over the limit\. It does not hold anything up\..*It may ask for a deposit: check it\.$/);
  p = await open(doc({}, { deposit: null }));
  assert.equal(p.has('.zest-dk-dep'), false);
});

/* ================================================================== email */

test('one press, one email, to the address on the document, asked first', async () => {
  const p = await open((n) => (n === 1 ? doc() : doc(EMAILED)), { email: () => ({ via: 'mailbox', link: true, emailed_at: 'x', emailed_count: 1 }) });
  await p.press('Email to customer');
  assert.equal(p.box('To').value, 'sam@example.com');
  assert.equal(p.box('To').readOnly, true);
  p.type('Message (optional)', 'See you soon');
  await p.press('Send…');
  assert.equal(p.text('.zest-dk-ask p'), 'Send to sam@example.com?');
  assert.equal(p.all('email').length, 0);
  const yes = p.button('Send now');
  yes.click(); yes.click(); p.button('Send…').click();
  await p.settle();
  assert.deepEqual(p.all('email'), [{ do: 'email', nonce: 'n0nce', id: ID, to: 'sam@example.com', message: 'See you soon' }]);
  assert.deepEqual(p.toasts, [['Sent from your mailbox', 'success']]);
  assert.match(p.chips().join('|'), /^Emailed\|/, 'read again');
});

test('which address it went from, a link that could not be made, and an ask in the message are said', async () => {
  const send = async (get, answer) => { const p = await open(get, { email: () => answer }); await p.press('Email to customer'); await p.press('Send…'); await p.press('Send now'); return p.toasts.map((t) => t[0]); };
  assert.deepEqual(await send(doc(), { via: 'site', link: false }), ['Sent from the company\'s address; replies go to you', 'Sent without the View and approve button: the link could not be made. Tell an administrator.']);
  assert.deepEqual(await send(invoice(), { link: false }), ['Sent to sam@example.com', 'Sent without the View your invoice button: the link could not be made. Tell an administrator.']);
  assert.deepEqual(await send(doc(), { via: 'mailbox', link: true, message_deposit: { findings: [{}], limit: '$25.10' } }), ['Sent from your mailbox', 'Check the message you sent: it may ask for a deposit over the limit, which is $25.10 for this price.']);
});

test('an email that may have gone is never sent again from here: everything stays closed until the document is read again', async () => {
  for (const [answer, words] of [[lost, /It may have gone anyway, so it is not sent again from here\. Reopening it to check…$/], [() => no('It may have gone from your mailbox. Look in your Sent folder.', 'unsure', { maybe: true, link: false }), /^It may have gone from your mailbox\. Look in your Sent folder\. Reopening it to check…$/]]) {
    const p = await open(doc(), { email: answer });
    await p.press('Email to customer');
    await p.press('Send…');
    await p.press('Send now');
    assert.match(p.text('.zest-dk-ask .zest-dk-status'), words);
    p.button('Send now').click(); p.button('Send…').click(); p.button('Void').click(); p.button('Edit').click();
    await p.settle();
    assert.equal(p.all('email').length, 1);
    assert.equal(p.has('.zest-dk-form'), false);
    assert.equal(p.button('Void').getAttribute('aria-disabled'), 'true');
    assert.equal(p.all('get').length, 1);
    await p.tick(2600);
    assert.equal(p.all('get').length, 2);
    assert.equal(p.button('Void').getAttribute('aria-disabled'), null);
  }
});

test('the reading again does not pull back someone who has moved on', async () => {
  const p = await open(doc(), { email: lost });
  await p.press('Email to customer');
  await p.press('Send…');
  await p.press('Send now');
  await p.press('‹ Back');
  await p.tick(5000);
  assert.equal(p.all('get').length, 1);
  assert.ok(p.offers('New estimate'));
});

test('a refusal about the document closes Send and offers Edit, with Fix; one about the message leaves the message open', async () => {
  let p = await open(doc(), { email: () => no('This asks for a deposit over the limit.', 'deposit_over', { findings: FOUND().findings, limit: '$25.10' }) });
  await p.press('Email to customer');
  await p.press('Send…');
  await p.press('Send now');
  assert.match(p.text('.zest-dk-refused'), /^This asks for a deposit over the limit\.Notes: "half <b>now<\/b>"/);
  assert.equal(p.button('Send…').disabled, true);
  await p.press(p.$('.zest-dk-refused-edit'));
  assert.ok(p.offers('Fix the deposit wording'), 'what it found goes with it');

  p = await open(doc(), { email: (a, n) => (n === 1 ? no('Your message asks for a deposit over the limit.', 'deposit_over', { findings: FOUND().findings, limit: '', part: 'message' }) : { via: 'mailbox', link: true }) });
  await p.press('Email to customer');
  p.type('Message (optional)', 'half now');
  await p.press('Send…');
  await p.press('Send now');
  assert.equal(p.has('.zest-dk-refused-edit'), false);
  assert.ok(p.at(p.box('Message (optional)')) && !p.box('Message (optional)').readOnly);
  p.type('Message (optional)', 'hello');
  await p.press('Send…');
  await p.press('Send now');
  assert.equal(p.last('email').message, 'hello');

  p = await open(doc(), { email: () => no('Fill in the words in brackets first.', 'placeholder') });
  await p.press('Email to customer');
  await p.press('Send…');
  await p.press('Send now');
  assert.match(p.text('.zest-dk-refused'), /^Fill in the words in brackets first\.Edit$/);
  assert.equal(p.button('Send…').disabled, true);
});

test('a plain refusal is said, and may be pressed again', async () => {
  const p = await open(doc(), { email: (a, n) => (n === 1 ? no('The customer\'s email address was not accepted.', 'bad_email') : { via: 'site', link: true }) });
  await p.press('Email to customer');
  await p.press('Send…');
  await p.press('Send now');
  assert.match(p.text('.zest-dk-ask'), /was not accepted\.$/);
  await p.press('Send now');
  assert.equal(p.all('email').length, 2);
});

test('no email on the document: add one, with no Send to press', async () => {
  const c = Object.assign({}, doc().doc.customer, { email: ' ' });
  let p = await open(doc({ customer: c }));
  await p.press('Email to customer');
  assert.match(p.text('.zest-dk-sheet'), /Add the customer's email with Edit first, then send it\./);
  assert.equal(p.offers('Send…'), false);
  p = await open(doc({ customer: c, editable: false }));
  await p.press('Email to customer');
  assert.match(p.text('.zest-dk-sheet'), /There is no customer email on this document/);
  assert.equal(p.offers('Edit'), false);
});

/* ================================================================== payments */

const pay = async (p) => { await p.press('Record payment'); return { amount: p.box('Amount'), day: p.box('Date paid'), go: p.$('.zest-dk-paygo'), says: () => p.text('.zest-dk-sheet .zest-dk-status') }; };
const paid = (a) => invoice({ totals: { subtotal: '251.00', total: '251.00', paid: '40.00', due: '211.00' }, pays: [{ id: a.pay_id_new, amount: '40.00', paid_on: a.paid_on, method: a.method, check_no: a.check_no, by: 'Alex', fb_state: 'waiting', void: false, can_void: true }] });

test('a payment: the balance to start with, checked here first, and recorded once', async () => {
  const p = await open(invoice(), { pay: paid });
  const f = await pay(p);
  assert.equal(f.amount.value, '251.00');
  assert.ok(p.at(f.amount));
  assert.equal(f.day.min + ' ' + f.day.max, '2025-12-22 2026-12-22');
  assert.deepEqual(p.texts('.zest-dk-methods .zest-dk-segbtn'), ['Phone', 'Check', 'Cash']);
  const refused = async (words) => { await p.press(f.go); assert.match(f.says(), words); };
  p.type(f.amount, '12,50'); await refused(/^Type the amount paid/);
  p.type(f.amount, '0'); await refused(/^Type the amount paid/);
  p.type(f.amount, '251.01'); await refused(/^That is more than the \$251\.00 still due\.$/);
  p.type(f.amount, '40');
  p.type(f.day, ''); await refused(/^Pick the date it was paid\.$/);
  p.type(f.day, '2026-12-23'); await refused(/^The date paid must be within the last year/);
  p.type(f.day, '2026-12-20');
  await p.press('Check'); await refused(/^Fill in "Check number"\.$/);
  p.type('Check number', '111');
  assert.equal(p.all('pay').length, 0);
  f.go.click(); f.go.click();
  await p.settle();
  assert.equal(p.all('pay').length, 1);
  const s = p.last('pay');
  assert.match(s.pay_id_new, /^p_[a-z2-7]{20}$/);
  assert.deepEqual([s.id, s.amount, s.paid_on, s.method, s.check_no, s.note], [ID, '40', '2026-12-20', 'check', '111', '']);
  assert.deepEqual(p.toasts, [['Payment of $40.00 recorded', 'success']]);
  assert.deepEqual(p.chips().slice(0, 2), ['Part paid', 'Draft']);
  const again = await pay(p);
  await p.press(again.go);
  assert.notEqual(p.last('pay').pay_id_new, s.pay_id_new, 'the next payment is a new one');
});

test('a payment where the business writes a decimal comma: filled in, typed and refused its own way', async () => {
  const lines = [{ name: 'Repair visit', description: '', qty: '1.5', rate: '167.33', amount: '251.00' }];
  const p = await open(invoice({ lines }), { pay: paid }, { zdzData: { locale: 'de-DE', currencySign: '€', l10n: { country: 'DE', decimal: ',', thousands: '.', hour12: false } } });
  assert.deepEqual(p.$$('.zdz-paper td').slice(1, 4).map((n) => n.textContent), ['€167,33', '1,5', '€251,00'], 'the paper too');
  const f = await pay(p);
  assert.equal(f.amount.value, '251,00');
  for (const two of ['1,234', '1.234.5', '12;50', '']) {
    p.type(f.amount, two);
    await p.press(f.go);
    assert.equal(f.says(), 'Type the amount paid. Type it like 1.234,50.', two);
  }
  p.type(f.amount, '1.251');
  await p.press(f.go);
  assert.equal(f.says(), 'That is more than the €251,00 still due.', '1.251 is over a thousand');
  assert.equal(p.all('pay').length, 0);
  p.type(f.amount, '40,5');
  await p.press(f.go);
  assert.equal(p.last('pay').amount, '40,5', 'as typed: the server reads it by the same rules');
});

test('a payment whose answer was lost: the same id again after the invoice is read, unless it is there already', async () => {
  let there = null;
  const p = await open(() => (there ? paid(there) : invoice()), { pay: (a, n) => (n === 1 ? lost() : paid(a)) });
  const f = await pay(p);
  await p.press(f.go);
  assert.match(f.says(), /It may have been recorded\. Reopening the invoice to check…$/);
  const first = p.last('pay').pay_id_new;
  p.button('Record payment').click();
  await p.settle();
  assert.equal(p.$$('.zest-dk-paygo').length, 1, 'no fresh form while it is not known');
  await p.tick(2600);
  await p.press((await pay(p)).go);
  assert.equal(p.last('pay').pay_id_new, first, 'the store then records it once');

  const q = await open(() => (there ? paid(there) : invoice()), { pay: (a) => { there = a; return lost(); } });
  await q.press((await pay(q)).go);
  await q.tick(2600);
  await q.press((await pay(q)).go);
  assert.notEqual(q.all('pay')[1].pay_id_new, q.all('pay')[0].pay_id_new, 'it was recorded after all: the next one is new');
});

test('an earlier press that landed after all, and a plain refusal', async () => {
  let p = await open(invoice(), { pay: () => no('That payment could not be recorded.', 'id_taken') });
  let f = await pay(p);
  await p.press(f.go);
  assert.match(f.says(), /^A payment pressed earlier on this invoice has just been recorded\./);
  await p.tick(2600);
  await p.press((await pay(p)).go);
  assert.notEqual(p.all('pay')[1].pay_id_new, p.all('pay')[0].pay_id_new);
  p = await open(invoice(), { pay: () => no('That payment is more than the balance.', 'over') });
  f = await pay(p);
  await p.press(f.go);
  assert.equal(f.says(), 'That payment is more than the balance.');
  assert.equal(f.go.disabled, false);
  assert.equal(p.button('Void').getAttribute('aria-disabled'), null);
});

test('a payment taken back is asked first, and names the payment', async () => {
  const p = await open(paid({ pay_id_new: 'p_1', paid_on: '2026-12-20', method: 'cash' }), { pay_void: () => invoice() });
  await p.press(p.$('.zest-dk-payvoid'));
  assert.match(p.text('.zest-dk-payask'), /^Void this payment of \$40\.00\?/);
  assert.equal(p.all('pay_void').length, 0);
  await p.press('Void payment');
  assert.deepEqual([p.last('pay_void').pay_id, p.last('pay_void').id], ['p_1', ID]);
  assert.equal(p.has('.zest-dk-pays'), false);
});

/* ================================================================== void, the link, the PDF */

test('Void asks first; an answer that never came is looked at again', async () => {
  let p = await open(doc(), { 'void': () => doc({ status: 'void' }) });
  await p.press('Void');
  assert.equal(p.text('.zest-dk-panel p'), 'Void DESK-E-1222-ABCD? It will not be sent to Example Books, and it cannot be undone here.');
  assert.ok(p.at(p.button('Void it')));
  await p.press('Void it');
  assert.equal(p.all('void').length, 1);
  assert.deepEqual(p.chips(), ['Void']);
  p = await open((n) => doc(n > 1 ? { status: 'void' } : {}), { 'void': lost });
  await p.press('Void');
  await p.press('Void it');
  p.button('Void it').click();
  await p.settle();
  assert.equal(p.all('void').length, 1);
  await p.tick(2100);
  assert.deepEqual(p.chips(), ['Void']);
});

test('turning off the customer\'s link: the link this page shows, once, and the keyboard stays where it is said', async () => {
  const off = { ...EMAILED, customer_view: { ...EMAILED.customer_view, state: '', can_off: false } };
  let p = await open(doc(EMAILED), { link_off: () => doc(off) });
  await p.press('Turn off the customer\'s link');
  assert.match(p.text('.zest-dk-linkask'), /^Turn off the customer's link\? It stops working at once\. The next email makes a new one\./);
  await p.press('Cancel');
  assert.ok(p.at(p.button('Turn off the customer\'s link')));
  assert.equal(p.all('link_off').length, 0);
  await p.press('Turn off the customer\'s link');
  const b = p.button('Turn it off');
  b.click(); b.click();
  await p.settle();
  assert.deepEqual(p.all('link_off'), [{ do: 'link_off', nonce: 'n0nce', id: ID, since: '2026-12-22T17:30:00Z' }]);
  assert.match(p.text('.zest-dk-cust'), /The customer has no working link\. The next email makes one\.$/);
  assert.ok(p.at(p.$('.zest-dk-cust h3')));
  p = await open(doc(EMAILED), { link_off: () => no('A newer email made a new link.', 'link_changed') });
  await p.press('Turn off the customer\'s link');
  await p.press('Turn it off');
  assert.match(p.text('.zest-dk-linkask'), /A newer email made a new link\.$/);
});

test('Download PDF: one file, byte for byte, under the server\'s name; a refusal is said', async () => {
  const bytes = Buffer.from([37, 80, 68, 70, 0, 255, 10]), g = gate();
  let p = await open(doc(), { pdf: async () => { await g.wait; return { filename: 'Estimate DESK-E-1222-ABCD.pdf', pdf: bytes.toString('base64') }; } });
  const b = p.button('Download PDF');
  b.focus(); b.click(); b.click();
  p.button('Email to customer').click();
  await p.settle();
  assert.equal(p.text('.zest-dk-pdfhost'), 'Making the PDF…');
  assert.equal(p.has('.zest-dk-sheet'), false, 'one thing at a time');
  g.open();
  await p.settle();
  assert.equal(p.all('pdf').length, 1);
  assert.equal(p.files.length, 1);
  assert.deepEqual([...p.files[0].parts[0]], [...bytes]);
  assert.equal(p.files[0].type, 'application/pdf');
  assert.equal(p.text('.zest-dk-pdfhost'), '');
  assert.ok(p.at(b), 'the keyboard is still on it');
  p = await open(doc(), { pdf: () => no('A character in it cannot be printed: 你', 'pdf_letters') });
  await p.press('Download PDF');
  assert.equal(p.text('.zest-dk-pdfhost'), 'A character in it cannot be printed: 你');
  assert.equal(p.button('Download PDF').disabled, false);
});
