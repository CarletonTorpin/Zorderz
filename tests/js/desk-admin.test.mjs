/*
 * The administrators' panel of the Document desk (assets/js/desk.js): sending to the billing system, what waits for a
 * person, what will be sent and to whom it is credited, dates to check, the payment schedule and the ways to pay.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { desk, boot, admin, no, lost, gate } from './support/desk-page.mjs';

const AX = { uid: 7, name: 'Alex', initials: 'AX', how: 'for' }, JD = { uid: 8, name: 'Jordan', initials: 'JD', how: 'maker' };
async function panel(handlers = {}, more = {}) { const p = await desk(handlers, more); await p.press('Admin'); return p.tick(1); }
/** The panel with these things in it, the same on every read. */
const having = (more) => ({ admin: () => admin(more) });
const plan = (more) => Object.assign({
  id: 'd_1', kind: 'estimate', number: 'DESK-E-1222-ABCD', total_cents: 25100, salesperson: AX, location_line: 'Springfield, ST', notes_tail: 'Submitted by: Alex', po_create: 'DESK-E-1222-ABCD', po_final: '12345-RP',
  client: { how: 'by_email' }, customer_new: { fname: 'Sam', lname: 'Example <b>', email: 'sam@example.com', p_code: '12345', bus_phone: '' }, estimate_link: { how: 'none' }, lines: [{ name: 'Repair visit (AX)', qty: '2', rate_cents: 12550 }], payments: [], problems: [],
  can_set_for: true, changeable: true,
}, more);
const plans = (...items) => ({ admin_preview: () => ({ items, more: false }) });
const card = (p, i = 0) => p.$$('.zest-dk-plan')[i];
const within = (n, sel) => n.querySelector(sel);

/* ================================================================== without a billing system */

test('without a billing system the panel holds only what is the desk\'s own', async () => {
  const p = await panel(having({ billing: { connected: false, name: '' }, sign_in: { state: 'missing' }, check: [{ kind: 'doc', id: 'd_1', note: 'x' }] }), { boot: { billing: { connected: false, name: '' } } });
  assert.deepEqual(p.texts('.zest-dk-admin h3'), ['Payment schedule and agreement', 'How to pay (on the customer\'s invoice page)', 'Counts']);
  assert.deepEqual(p.texts('.zest-dk-statrow'), ['DocumentsKept 6 · Void 1', 'PaymentsKept 3 · Void 0', 'Approved by customers1']);
  assert.equal(p.all('admin_preview').length, 0);
  assert.doesNotMatch(p.text('.zest-dk-admin'), /billing|Books/);
});

/* ================================================================== while the billing system does not answer */

const away = (more) => ({ on: false, practice: '', lines: [], ...more });

test('Estimates going on without an answer: turning it on is asked first, and what stands is said', async () => {
  let on = false;
  const lines = [{ tone: 'warn', text: 'The billing system has not answered since Dec 22, 9:00 AM.' }, { tone: 'bad', text: '<b>x</b>' }];
  const p = await panel({ admin: () => admin({ away: away({ on, lines }) }), admin_set: (a) => { on = a.away === 'on'; return admin({ away: away({ on }) }); } });
  assert.match(p.text('.zest-dk-away'), /^When Example Books does not answer/);
  assert.match(p.text('.zest-dk-away .zest-dk-switch-state'), /^Off: while Example Books does not answer, a new estimate stays in Estimates/);
  assert.deepEqual(p.texts('.zest-dk-away-line'), [lines[0].text, '<b>x</b>']);
  assert.deepEqual(p.$$('.zest-dk-away-line').map((n) => n.className), ['zest-dk-away-line is-warn', 'zest-dk-away-line is-bad']);
  await p.press(p.$('.zest-dk-away-flip'));
  assert.equal(p.all('admin_set').length, 0);
  await p.press(p.$('.zest-dk-away .zest-dk-confirm .zdz-btn--primary'));
  assert.equal(p.last('admin_set').away, 'on');
  assert.match(p.text('.zest-dk-away .zest-dk-switch-state'), /^On: while/);
  assert.equal(p.has('.zest-dk-away-try'), false, 'nothing to practise once it is on');
  await p.press(p.$('.zest-dk-away-flip'));
  assert.equal(p.last('admin_set').away, 'off', 'off needs no question');
});

test('practice is started and ended with one press each', async () => {
  let until = '';
  const p = await panel({ admin: () => admin({ away: away({ practice: until }) }), admin_set: (a) => { until = a.away_practice === 'start' ? '2026-12-22T17:30:00Z' : ''; return admin({ away: away({ practice: until }) }); } });
  assert.match(p.text('.zest-dk-away .zest-dk-hint'), /^Practice shows how it goes: for you alone, and for test customers only/);
  await p.press('Practice for 30 minutes');
  assert.equal(p.last('admin_set').away_practice, 'start');
  assert.match(p.text('.zest-dk-away .zest-dk-hint'), /^Practice until Dec 22/);
  await p.press('End practice');
  assert.equal(p.last('admin_set').away_practice, 'stop');
});

test('a switch that cannot be turned on says why, and stays off', async () => {
  const p = await panel({ admin: () => admin({ away: away() }), admin_set: () => no('Turn on sending to the billing system first.', 'away_not_ready') });
  await p.press(p.$('.zest-dk-away-flip'));
  await p.press(p.$('.zest-dk-away .zest-dk-confirm .zdz-btn--primary'));
  assert.match(p.text('.zest-dk-away'), /Turn on sending to the billing system first\./);
  assert.match(p.text('.zest-dk-away .zest-dk-switch-state'), /^Off/);
});

test('without a billing system the same switch says what it does there, and no word about one', async () => {
  const p = await panel({ admin: () => admin({ billing: { connected: false, name: '' }, away: away() }) }, { boot: { billing: { connected: false, name: '' } } });
  assert.match(p.text('.zest-dk-away'), /^Estimates and this desk/);
  assert.match(p.text('.zest-dk-away .zest-dk-switch-state'), /^Off: what is made in Estimates can be printed, not emailed\./);
  assert.equal(p.has('.zest-dk-away-try'), false);
  assert.doesNotMatch(p.text('.zest-dk-admin'), /billing|Books/);
});

/* ================================================================== sending */

test('turning the sending on is asked first, off is not; the list of what will be sent is read again', async () => {
  let on = false;
  const p = await panel({ admin: () => admin({ catchup_on: on }), admin_set: (a) => { on = a.catchup === 'on'; return admin({ catchup_on: on }); } });
  assert.match(p.text('.zest-dk-switch-state'), /^Off: nothing is sent by itself\./);
  await p.press(p.$('.zest-dk-flip'));
  assert.match(p.text('.zest-dk-confirm'), /^Turn it on\? Every 5 minutes .* Example Books does not email the customers\./);
  await p.press('Cancel');
  assert.equal(p.all('admin_set').length, 0);
  await p.press(p.$('.zest-dk-flip'));
  await p.press(p.$('.zest-dk-confirm .zdz-btn--primary'));
  assert.equal(p.last('admin_set').catchup, 'on');
  assert.match(p.text('.zest-dk-switch-state'), /^On: every 5 minutes/);
  assert.equal(p.all('admin_preview').length, 2);
  await p.press(p.$('.zest-dk-flip'));
  assert.equal(p.last('admin_set').catchup, 'off');
});

test('Run now says what it did; the sign-in, refusals in a row and the last run are said', async () => {
  const p = await panel({ ...having({ sign_in: { state: 'due' }, write_streak: 2, catchup_on: true, last: { at: '2026-12-22T17:00:00Z', done: 1, why: 'budget' } }), admin_run: () => admin({ ran: { done: 1, check: 1 } }) });
  assert.match(p.text('.zest-dk-signin'), /^The sign-in to Example Books needs renewing\./);
  assert.equal(p.text('.zest-dk-streak'), 'Example Books refused what was sent in the last 2 runs in a row; at 3 in a row this turns itself off.');
  assert.match(p.text('.zest-dk-lastrun'), /^Last run Dec 22 at .*: 1 sent\. It ran out of time/);
  await p.press('Run now');
  assert.deepEqual(p.toasts, [['Ran: 1 sent, 1 to check by hand.', 'success']]);
  assert.equal(p.all('admin_preview').length, 2);
  const q = await panel({ ...having({ write_streak: 1, last: { at: '', why: '' } }), admin_run: () => admin({ ran: {} }) });
  assert.equal(q.text('.zest-dk-streak'), 'Example Books refused what was sent in the last run.', 'nothing turns itself off while it is off');
  assert.equal(q.has('.zest-dk-lastrun'), false);
  await q.press('Run now');
  assert.deepEqual(q.toasts, [['Ran: nothing to send.', 'success']]);
});

test('a run that did not start says only why', async () => {
  const p = await panel({ admin_run: () => admin({ ran: { ran: false, why: 'off' } }) });
  await p.press('Run now');
  assert.deepEqual(p.toasts, [['Sending is off.', '']]);
  const q = await panel({ admin_run: () => admin({ ran: { ran: true, back: 1, why: 'no_record' } }) });
  await q.press('Run now');
  assert.deepEqual(q.toasts, [['Ran: 1 back in the line. This site could not keep its own record of what it sends, so it sent nothing more.', 'success']]);
  assert.deepEqual([p.stays, q.stays], [[0], [q.toasts[0][0].length * 60]], 'a longer message stays longer');
});

test('a press whose answer was lost closes, and the panel is read again', async () => {
  const p = await panel({ admin_run: lost });
  await p.press('Run now');
  assert.match(p.text('.zest-dk-admin .zest-dk-status.is-error'), /It may have worked\. Reading the panel again…$/);
  p.button('Run now').click();
  await p.settle();
  assert.equal(p.all('admin_run').length, 1);
  await p.tick(2100);
  assert.equal(p.all('admin').length, 2);
  assert.equal(p.button('Run now').disabled, false);
});

test('invoices still owing: asked, and the cards stay as they are', async () => {
  const p = await panel({ ...plans(plan()), admin_set: () => admin({ owing_sent: true }) });
  await p.press(p.$('.zest-dk-owing-flip'));
  assert.match(p.text('.zest-dk-owing .zest-dk-confirm'), /^Mark invoices that still owe money as sent in Example Books\?/);
  await p.press(p.$('.zest-dk-owing .zest-dk-confirm .zdz-btn--primary'));
  const { nonce, ...sent } = p.last('admin_set');
  assert.deepEqual(sent, { do: 'admin_set', owing_sent: 'on' }, 'the other switches are not touched');
  assert.match(p.text('.zest-dk-owing'), /On: once its payments are in/);
  assert.equal(p.all('admin_preview').length, 1);
  assert.equal(p.$$('.zest-dk-plan').length, 1);
});

/* ================================================================== check by hand */

const CHECK = [
  { kind: 'doc', id: 'd_1', number: 'DESK-E-1222-ABCD', note: 'no_salesperson: 3 tries', fb_at: '2026-12-22T10:00:00Z', can_set_for: true, salesperson: null, salesperson_suggest: { uid: 8, name: 'Jordan', initials: 'JD' }, salesperson_known: true },
  { kind: 'doc', id: 'd_2', number: 'DESK-I-1222-ABCE', note: 'unknown: no answer. client=9', fb_at: '', can_set_for: false, salesperson: AX, salesperson_known: true },
  { kind: 'doc', id: 'd_3', number: 'DESK-I-1222-ABCF', note: 'interrupted', can_set_for: true, salesperson: null, salesperson_known: false },
  { kind: 'pay', id: 'p_1', number: 'DESK-I-1222-ABCE', amount: '40.00', note: 'invoice_gone', fb_at: '' },
];
const checkRow = (p, i) => p.$$('.zest-dk-checkrow')[i];

test('Check by hand: why each is there, whom it is for, and a chooser only where it may still change', async () => {
  const p = await panel(having({ check: CHECK }));
  assert.match(checkRow(p, 0).textContent, /^DESK-E-1222-ABCDNo salesperson: choose one here, then press Send again\..*No salesperson yet/);
  const sel = within(checkRow(p, 0), 'select');
  assert.deepEqual(sel.options.map((o) => o.textContent), ['Choose…', 'Alex (AX)', 'Jordan (JD) (suggested: the salesperson for this ZIP)']);
  assert.equal(sel.value, '8', 'the suggestion is offered, used only on "Use this"');
  assert.match(checkRow(p, 1).textContent, /No answer\.For: Alex \(AX\)/);
  assert.equal(within(checkRow(p, 1), 'select'), null);
  assert.match(checkRow(p, 2).textContent, /Not read just now\. Press "Read the list again"/);
  assert.equal(within(checkRow(p, 2), 'select'), null);
  assert.match(checkRow(p, 3).textContent, /^Payment of \$40\.00 on DESK-I-1222-ABCEExample Books no longer has the invoice/);
  await p.press('Read the list again');
  assert.equal(p.all('admin').length, 2);
  assert.match((await panel()).text('.zest-dk-admin'), /Nothing to check\./);
});

test('Entered by hand needs the number a document has there; a payment needs none', async () => {
  const p = await panel({ ...having({ check: CHECK }), admin_done: () => admin(), admin_retry: () => admin() });
  const hand = (i) => ({ box: within(checkRow(p, i), 'input'), go: within(checkRow(p, i), '.zest-dk-handdone'), says: () => checkRow(p, i).textContent });
  await p.press(hand(1).go);
  assert.match(hand(1).says(), /Type the number Example Books gave it\.$/);
  p.type(hand(1).box, 'one two');
  await p.press(hand(1).go);
  assert.match(hand(1).says(), /letters, digits and simple signs only\.$/);
  assert.equal(p.all('admin_done').length, 0);
  p.type(hand(1).box, ' #INV-1001 ');
  await p.press(hand(1).go);
  const { nonce, ...sent } = p.last('admin_done');
  assert.deepEqual(sent, { do: 'admin_done', kind: 'doc', id: 'd_2', fb_number: 'INV-1001' }, 'a number is text: no digit is dropped');
  const q = await panel({ ...having({ check: CHECK }), admin_done: () => admin(), admin_retry: () => admin() });
  await q.press(within(checkRow(q, 3), '.zest-dk-handdone'));
  assert.equal('fb_number' in q.last('admin_done'), false);
  const r = await panel({ ...having({ check: CHECK }), admin_retry: () => admin() });
  await r.press(within(checkRow(r, 0), '.zest-dk-retry'));
  assert.deepEqual([r.last('admin_retry').kind, r.last('admin_retry').id], ['doc', 'd_1']);
  assert.deepEqual(r.toasts, [['Back in the line', 'success']]);
  assert.equal(r.all('admin_preview').length, 2, 'what will be sent changed too');
});

test('choosing whom it is for: sent, read again, and the keyboard back on that row', async () => {
  let chosen = null;
  const p = await panel({ admin: () => admin({ check: [Object.assign({}, CHECK[0], chosen ? { salesperson: chosen } : {})] }), admin_set_for: (a, n) => { if (n === 1) { return no('That person cannot be chosen.', 'for_invalid', { people: [{ uid: 9, name: 'Riley', initials: 'RL' }] }); } chosen = { uid: 9, name: 'Riley', initials: 'RL', how: 'override' }; return {}; } });
  const use = () => within(checkRow(p, 0), '.zest-dk-plan-use');
  assert.equal(use().getAttribute('aria-label'), 'Use this for DESK-E-1222-ABCD');
  await p.press(use());
  assert.match(checkRow(p, 0).textContent, /That person cannot be chosen\./);
  const sel = within(checkRow(p, 0), 'select');
  assert.deepEqual(sel.options.map((o) => o.value), ['', '9'], 'the list as it is now');
  p.type(sel, '');
  await p.press(use());
  assert.match(checkRow(p, 0).textContent, /Choose someone first\./);
  p.type(sel, '9');
  await p.press(use());
  assert.deepEqual([p.last('admin_set_for').id, p.last('admin_set_for').uid], ['d_1', '9']);
  assert.match(checkRow(p, 0).textContent, /For: Riley \(RL\), chosen by an administrator/);
  assert.ok(p.at(checkRow(p, 0)));
  assert.deepEqual(within(checkRow(p, 0), 'select').options.map((o) => o.value), ['9', '0'], 'and a way to clear it');
});

/* ================================================================== what will be sent */

test('a card shows an estimate exactly as it will go', async () => {
  const p = await panel(plans(plan()));
  assert.equal(p.text('.zest-dk-preview-sum'), '1 waiting to be sent.');
  assert.deepEqual(p.texts('.zest-dk-plan-row'), ['ForAlex (AX), chosen on the desk', 'Location lineSpringfield, ST', 'Notes end withSubmitted by: Alex', 'PO numberDESK-E-1222-ABCD, then 12345-RP', 'CustomerFound by email, or added as new']);
  assert.deepEqual(p.texts('.zest-dk-plan-new li'), ['First name: Sam', 'Last name: Example <b>', 'Email: sam@example.com', 'ZIP: 12345']);
  assert.deepEqual(p.texts('.zest-dk-plan-lines li'), ['Repair visit (AX) · 2 × $125.50 = $251.00']);
  assert.equal(p.button('Send this one').getAttribute('aria-label'), 'Send this one: DESK-E-1222-ABCD');
});

test('an invoice\'s card: its due date, its estimate, its payments; one already there shows only what still goes', async () => {
  const p = await panel(plans(
    plan({ kind: 'invoice', number: 'DESK-I-1222-ABCD', salesperson: null, po_final: '', client: { how: 'from_estimate', id: '77' }, customer_new: null, due_offset_days: 14, estimate_link: { how: 'desk_estimate', fb_id: '55' }, payments: [{ amount_cents: 4000, type: 'check', date: '2026-12-20' }], location_line: null, lines: [{ name: 'Location', qty: '1', rate_cents: 0 }] }),
    plan({ id: 'd_2', kind: 'invoice', number: '1001', old: true }),
  ));
  assert.equal(p.text('.zest-dk-preview-sum'), '2 waiting to be sent.');
  const rows = card(p).querySelectorAll('.zest-dk-plan-row').map((n) => n.textContent);
  assert.deepEqual(rows, ['ForNot chosen', 'Location lineThe document\'s own first line', 'Notes end withSubmitted by: Alex', 'PO numberDESK-E-1222-ABCD (no reference)', 'CustomerThe same as its estimate\'s (#77)', 'Due14 days after its date', 'EstimateLinked to its estimate (#55)']);
  assert.equal(within(card(p), '.zest-dk-plan-pays').textContent, '$40.00 · Check · 12/20/2026');
  assert.match(card(p, 1).textContent, /Already in Example Books: only its payments and approval go\./);
  assert.equal(within(card(p, 1), 'select'), null);
  assert.doesNotMatch(card(p, 1).textContent, /Customer/);
});

test('while it cannot go, Send this one is closed with the reason in words', async () => {
  const p = await panel(plans(plan({ problems: ['no_salesperson'], salesperson: null }), plan({ id: 'd_2', kind: 'invoice', problems: ['estimate_not_sent_yet'], estimate_link: { how: 'waits' } }), plan({ id: 'd_3', kind: 'invoice', estimate_link: { how: 'waits' } }),
    plan({ id: 'd_4', problems: ['initials_shared'] }), plan({ id: 'd_5', problems: ['picked_email_differs', 'deposit_over'] })));
  const why = (i) => (within(card(p, i), '.zest-dk-plan-why') || {}).textContent, send = (i) => within(card(p, i), '.zest-dk-sendone');
  assert.deepEqual([why(0), why(1), why(2), why(3), why(4)], ['Choose a salesperson first.', 'It goes after its estimate.', 'The desk\'s storage did not answer. Read again.', 'Two people share these initials.', undefined]);
  assert.deepEqual([0, 1, 2, 3, 4].map((i) => send(i).disabled), [true, true, true, true, false]);
  assert.match(card(p, 3).textContent, /Two people have the initials AX\./);
  assert.match(card(p, 4).textContent, /differs from the picked customer's email.*Asks for a deposit over the limit\./);
  assert.equal(send(0).getAttribute('aria-describedby'), within(card(p, 0), '.zest-dk-plan-why').id);
});

test('Send this one: asked, sent once, the answer said, and the list read again', async () => {
  let gone = false;
  const p = await panel({ admin_preview: () => ({ items: gone ? [] : [plan()], more: false }), admin_send_one: () => { gone = true; return { ok: true, code: 'done', number: 'DESK-E-1222-ABCD', fb_number: '1001', note: '' }; } });
  await p.press('Send this one');
  assert.match(p.text('.zest-dk-sendask'), /^Send DESK-E-1222-ABCD to Example Books now\?/);
  await p.press('Cancel');
  assert.ok(p.at(p.button('Send this one')));
  await p.press('Send this one');
  const yes = p.button('Send now');
  yes.click(); yes.click();
  await p.settle();
  assert.deepEqual(p.all('admin_send_one').map((s) => s.id), ['d_1']);
  assert.deepEqual(p.toasts, [['DESK-E-1222-ABCD: Sent. In Example Books as #1001.', 'success']]);
  assert.equal(p.text('.zest-dk-preview-sum'), 'Nothing is waiting to be sent.');
  assert.equal(p.text('.zest-dk-preview-last'), 'DESK-E-1222-ABCD: Sent. In Example Books as #1001.', 'its card has left the list');
  await p.press('Read again');
  assert.equal(p.text('.zest-dk-preview-last'), '', 'said once');
});

test('one that did not go says why on its card, and can be pressed again', async () => {
  const p = await panel({ ...plans(plan()), admin_send_one: () => ({ ok: false, code: 'billing_down', number: 'DESK-E-1222-ABCD', note: 'x' }) });
  await p.press('Send this one');
  await p.press('Send now');
  assert.equal(p.text('.zest-dk-plan-status'), 'Example Books is not answering; nothing was sent.');
  assert.deepEqual(p.toasts, [['DESK-E-1222-ABCD: Example Books is not answering; nothing was sent.', 'error']]);
  assert.equal(p.button('Send this one').disabled, false);
});

test('a send that may have gone is never pressed again blind; the list is read again', async () => {
  const p = await panel({ ...plans(plan()), admin_send_one: lost });
  await p.press('Send this one');
  await p.press('Send now');
  assert.match(p.text('.zest-dk-sendask'), /It may have gone, so it is not sent again from here\. Reading the list again…$/);
  p.button('Send now').click(); p.button('Send this one').click();
  await p.settle();
  assert.equal(p.all('admin_send_one').length, 1);
  await p.tick(2100);
  assert.equal(p.all('admin_preview').length, 2);
  assert.match(p.text('.zest-dk-plan-status'), /It may have gone/);
});

test('while a send runs the list on screen is not read again; one read follows it', async () => {
  const g = gate();
  const p = await panel({ ...plans(plan(), plan({ id: 'd_2', number: 'DESK-E-1222-ABCE', salesperson: JD })), admin_send_one: async () => { await g.wait; return { ok: true, code: 'done', number: 'DESK-E-1222-ABCD' }; }, admin_set_for: () => ({}) });
  await p.press(within(card(p), '.zest-dk-sendone'));
  p.button('Send now').click();
  await p.settle();
  assert.equal(within(card(p), '.zest-dk-plan-use').disabled, true, 'nor whom it is for changed under it');
  await p.press('Read again');
  p.type(within(card(p, 1), 'select'), '7');
  await p.press(within(card(p, 1), '.zest-dk-plan-use'));
  assert.match(card(p, 1).textContent, /Chosen\. The list is read again when the send finishes\./);
  assert.equal(p.all('admin_preview').length, 1);
  g.open();
  await p.settle();
  assert.equal(p.all('admin_preview').length, 2);
});

test('a list that cannot be read says so, and more waiting after it is said', async () => {
  const p = await panel({ admin_preview: (a, n) => (n === 1 ? no('The store did not answer.') : { items: [plan()], more: true }) });
  assert.equal(p.text('.zest-dk-plans'), 'The store did not answer.');
  await p.press('Read again');
  assert.match(p.text('.zest-dk-plans'), /More are waiting after these\.$/);
});

/* ================================================================== notes, approvals, dates */

test('the notes of the runs, newest first, without their codes', async () => {
  const p = await panel(having({ last: { notes: [{ code: 'extra_fields_refused', number: 'DESK-E-1222-ABCD', message: '', at: '' }, { code: 'reminders_on', number: '', message: 'reminders_on: Reminders are on <b>there</b>. client=9', at: '2026-12-22T10:00:00Z' }] } }));
  const notes = p.texts('.zest-dk-cnote');
  assert.match(notes[0], /^Reminders are on <b>there<\/b>\. · Dec 22 at /);
  assert.match(notes[1], /^DESK-E-1222-ABCD: Example Books refused the new customer's extra details/);
  assert.equal((await panel()).has('.zest-dk-cnotes'), false);
});

test('approvals not marked there: the server\'s words, Try again once, none for one entered by hand', async () => {
  const items = [{ id: 'd_1', number: 'DESK-E-1222-ABCD', message: 'The customer approved it, but it was not marked.', manual: false }, { id: 'd_2', number: 'DESK-E-1222-ABCE', message: 'It was entered by hand.', manual: true }];
  const p = await panel({ ...having({ accepts: items }), admin_accept_retry: (a, n) => (n === 1 ? no('This changed while you were looking at it. Open it again.', 'bad_state') : admin()) });
  assert.deepEqual(p.texts('.zest-dk-acceptline'), items.map((i) => i.message));
  assert.equal(p.$$('.zest-dk-acceptretry').length, 1);
  await p.press(p.$('.zest-dk-acceptretry'));
  assert.equal(p.last('admin_accept_retry').id, 'd_1');
  assert.deepEqual(p.toasts, [['This changed while you were looking at it. Open it again.', 'error']]);
  assert.equal(p.all('admin').length, 2, 'moved on since: read again');
});

test('dates to check: ten shown, and "Checked" takes off only those on screen', async () => {
  const dates = Array.from({ length: 12 }, (x, i) => ({ key: 'invoice:' + i, kind: 'invoice', number: 'DESK-I-' + i, fb_id: String(i), knew: '', now: '2026-12-0' + (i % 9 + 1), why: 'moved', at: '2026-12-22T10:00:' + String(i).padStart(2, '0') + 'Z' }));
  const p = await panel({ ...having({ last: { dates_check: dates, dates_check_dropped: 3 } }), admin_set: () => admin({ dates_gone: 10 }) });
  assert.equal(p.$$('.zest-dk-datecheck-line').length, 12);
  assert.match(p.texts('.zest-dk-datecheck-line')[0], /^DESK-I-11: its date is 12\/03\/2026\./, 'the newest first');
  assert.equal(p.text('.zest-dk-datecheck-all'), 'Show all (12)');
  assert.match(p.text('.zest-dk-datecheck-dropped'), /^3 older ones were dropped/);
  await p.press('Checked');
  const s = p.last('admin_set'), seen = JSON.parse(s.dates_seen);
  assert.equal(seen.length, 10);
  assert.deepEqual(seen[0], ['invoice:11', '2026-12-22T10:00:11Z']);
  assert.equal(s.dates_dropped_seen, '3');
  assert.deepEqual(p.toasts, [['10 dates taken off the list', 'success']]);
});

/* ================================================================== the payment schedule */

test('the payment schedule: more people is asked first, fewer or none is not', async () => {
  let mode = 'off';
  const p = await panel({ admin: () => admin({ schedule: { mode, estimates_mode: 'test', agreements_mode: 'absent' } }), admin_set: (a) => { mode = a.schedule; return admin({ schedule: { mode, estimates_mode: 'on', agreements_mode: 'on' } }); } });
  assert.match(p.text('.zest-dk-sched-why'), /^In Estimates, the payment schedule is: test customers only\. Agreements: not installed\./);
  await p.press('Test customers only');
  assert.match(p.text('.zest-dk-sched .zest-dk-confirm'), /Agreements is off or not installed, so no desk estimate gets it until that changes\./);
  await p.press(p.$('.zest-dk-sched .zest-dk-confirm .zdz-btn--primary'));
  assert.equal(p.last('admin_set').schedule, 'test');
  await p.press(p.$$('.zest-dk-sched-seg .zest-dk-segbtn')[2]);
  assert.match(p.text('.zest-dk-sched .zest-dk-confirm'), /^Turn on the payment schedule for every customer\?/);
  await p.press(p.$('.zest-dk-sched .zest-dk-confirm .zdz-btn--primary'));
  assert.equal(p.last('admin_set').schedule, 'on');
  await p.press('Test customers only');
  assert.equal(p.last('admin_set').schedule, 'test', 'narrowed at once');
  await p.press('Off');
  assert.equal(p.last('admin_set').schedule, 'off');
  assert.equal(p.all('admin_set').length, 4);
});

/* ================================================================== how to pay */

const WAYS = [{ label: 'Check', text: 'Example Co\n1 First Street' }];
const ways = (p) => p.$$('.zest-dk-howpay-row').map((r) => [r.querySelector('input').value, r.querySelector('textarea').value]);

test('how to pay: ways are added, named and saved as a list', async () => {
  let kept = [];
  const p = await panel({ admin: () => admin({ pay: kept }), admin_set: (a) => { kept = JSON.parse(a.pay_lines); return admin({ pay: kept }); } });
  assert.match(p.text('.zest-dk-howpay'), /None yet: the customer's page then has no "How to pay" part\./);
  await p.press('+ Add a way to pay');
  p.type('What to do', 'Call {phone}');
  await p.press('Save how to pay');
  assert.match(p.text('.zest-dk-howpay'), /Give every way to pay a name\.$/);
  assert.equal(p.all('admin_set').length, 0);
  p.type('Name', 'Card:');
  await p.press('+ Add a way to pay');
  await p.press('Save how to pay');
  assert.deepEqual(kept, [{ label: 'Card', text: 'Call {phone}' }], 'an empty row is no way to pay');
  assert.deepEqual(p.toasts, [['Saved.', 'success']]);
  assert.deepEqual(ways(p), [['Card', 'Call {phone}']]);
  assert.ok(p.at(p.$('.zest-dk-howpay h3')), 'not the top of the page, and not a button a key could press');
  for (let i = 0; i < 5; i++) { await p.press('+ Add a way to pay'); }
  assert.equal(p.button('+ Add a way to pay').hidden, true, 'six at most');
});

test('what is typed there and not saved stays while the panel is drawn again, with the cursor in its place', async () => {
  const p = await panel(having({ pay: WAYS }));
  const box = p.$('.zest-dk-howpay-row textarea');
  box.focus();
  p.type(box, 'Example Co, new address');
  box.setSelectionRange(3, 5);
  p.root.__zestDesk.drawAdmin(p.$('.zest-dk-admin'), admin({ pay: WAYS }));   // as another press's answer draws it
  const again = p.$('.zest-dk-howpay-row textarea');
  assert.ok(again !== box && p.at(again));
  assert.equal(again.value, 'Example Co, new address');
  assert.deepEqual([again.selectionStart, again.selectionEnd], [3, 5]);
  const q = await panel(having({ pay: WAYS }));
  q.root.__zestDesk.drawAdmin(q.$('.zest-dk-admin'), admin({ pay: [{ label: 'Card', text: 'Call us' }] }));
  assert.deepEqual(ways(q), [['Card', 'Call us']], 'a list nobody changed here shows what is kept');
});

test('typed on while it is being saved: nothing is lost, and the next Save sends it', async () => {
  const g = gate();
  let kept = WAYS;
  const p = await panel({ admin: () => admin({ pay: kept }), admin_set: async (a, n) => { if (n === 1) { await g.wait; } kept = JSON.parse(a.pay_lines); return admin({ pay: kept }); } });
  const box = () => p.$('.zest-dk-howpay-row textarea');
  p.type(box(), 'One');
  p.button('Save how to pay').click();
  await p.settle();
  box().focus();
  p.type(box(), 'One and more');
  g.open();
  await p.settle();
  assert.deepEqual(kept, [{ label: 'Check', text: 'One' }]);
  assert.equal(box().value, 'One and more');
  assert.ok(p.at(box()));
  await p.press('Save how to pay');
  assert.deepEqual(kept, [{ label: 'Check', text: 'One and more' }]);
});

test('a refusal is said there, and what was typed stays', async () => {
  const p = await panel({ ...having({ pay: WAYS }), admin_set: () => no('A character in it cannot be printed on the PDF: 你', 'pay_letters') });
  p.type(p.$('.zest-dk-howpay-row textarea'), '你');
  await p.press('Save how to pay');
  assert.match(p.text('.zest-dk-howpay'), /cannot be printed on the PDF: 你$/);
  assert.equal(p.$('.zest-dk-howpay-row textarea').value, '你');
});

test('a panel that cannot be read says so, and counts that could not be read are not zeros', async () => {
  const p = await panel({ admin: (a, n) => (n === 1 ? no('Only an administrator can do that.') : admin({ stats: null })) });
  assert.match(p.text('.zest-dk-admin'), /^Only an administrator can do that\./);
  await p.press('Try again');
  assert.match(p.text('.zest-dk-admin'), /Counts could not be read just now\./);
});

test('the list of people is read again as the panel opens', async () => {
  const p = await panel({ boot: (a, n) => boot(n > 1 ? { people: [{ uid: 9, name: 'Riley', initials: 'RL' }] } : {}), ...plans(plan({ salesperson: null })) });
  assert.deepEqual(within(card(p), 'select').options.map((o) => o.value), ['', '9']);
});
