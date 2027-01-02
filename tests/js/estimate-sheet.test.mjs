/*
 * An opened estimate's sheet (assets/js/dashboard.js with sheet.js) and the two lists (widget.js) on a small stand-in page:
 * the paper, where it stands, Approve and Send, the customer's yes, a missing email address, the customer, the reference and
 * the notes, the news from the billing system, what it was made from, off the lists, Signed on paper, somebody else's
 * estimate, the home bar's request, and the lists' groups and person filter.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/mini-dom.mjs';

const STATES = { locale: 'en-US', currencySign: '$', l10n: { decimal: '.', thousands: ',' } };
const APP = 'zorderz-apps/apps/estimate/assets/js/';
const MAY = { approve: true, send: true, accept: true, person: true, refresh: false, off: false, back: false };
const state = (o = {}) => ({ word: 'Not sent', approved: 'no', approved_by: '', approved_on: '', sent_on: '', sent_desk: false, accepted: '', email: 'morgan@example.com', needs_email: false, needs_price: false, fp: 'f1', ...o, may: { ...MAY, ...(o.may || {}) } });
const loaded = (o = {}) => ({
  token: 't1', base: 'b1', from: 'billing', rights: { text: true, qty: true, price: true, add_remove: true }, lines: [{ name: 'Widget', description: 'Blue', qty: 2, rate: 100 }],
  head: { customer: 'Morgan Example', address: '', contact: 'morgan@example.com', total: 216.5, paper: '', billing: true },
  paper: { number: '1001', to: ['Morgan Example', '12 Example Street', 'Springfield, NY 00001'], date: '1/5/2026', terms: 'Payment on completion.', notes: 'Leave it by the door.' },
  words: { reference: 'Order 7', notes: 'Leave it by the door.', may: true, max_reference: 100 },
  customer: { print: 'p1', boxes: { name: 'Morgan Example', org: '', email: 'morgan@example.com', phone: '555-0142', street: '12 Example Street', city: 'Springfield', state: 'NY', zip: '00001' } },
  state: state(o.state), ...Object.fromEntries(Object.entries(o).filter(([k]) => k !== 'state')),
});
const fail = (data) => ({ fail: data });

/** The page with the scripts; replies: action => data, a list of them (one a time, the last one stays), fail( data ) or a function of what was sent. */
async function app({ replies = {}, html = '', widget = false, globals = {} } = {}) {
  const sent = [];
  const p = page({ html, globals: { zdzData: STATES, zestWidget: { ajaxurl: '/ajax', nonce: 'n' }, ...globals, fetch: async (url, o) => {
    const f = Object.fromEntries(o.body);
    sent.push(f);
    let r = replies[f.action];
    if (Array.isArray(r)) { r = r.length > 1 ? r.shift() : r[0]; }
    if (typeof r === 'function') { r = await r(f); }
    const body = r && r.fail ? { success: false, data: r.fail } : { success: true, data: r ?? { findings: [] } };
    return { text: async () => JSON.stringify(body), json: async () => body };
  } } });
  p.run('zorderz/assets/js/zdz-kit.js');
  if (widget) { p.run(APP + 'widget.js'); }
  p.run(APP + 'sheet.js').run(APP + 'dashboard.js');
  await p.after(10);
  const button = (words) => p.$$('button').filter((b) => b.textContent === words).pop();
  const press = async (words) => { const b = button(words); assert.ok(b, 'a button "' + words + '"'); assert.ok(!b.disabled, words + ' can be pressed'); b.click(); await p.after(10); };
  const open = async (more) => { p.win.ZESTDash.openEstimate(7, '1001', more); await p.after(10); };
  const says = () => (p.$('.zest-sheet') ? p.$('.zest-sheet').textContent.replace(/\u00a0/g, ' ') : '');
  const of = (action) => sent.filter((f) => f.action === action);
  return { p, sent, button, press, open, says, of };
}

test('it is drawn as the customer gets it', async () => {
  const a = await app({ replies: { zest_line_edits_load: loaded() } });
  await a.open();
  assert.match(a.p.$('.zest-paper-head').textContent, /^Billed toMorgan Example12 Example StreetSpringfield, NY 00001Number#1001Date of issue1\/5\/2026ReferenceOrder 7$/);
  assert.deepEqual(a.p.$('.zest-doc-line-nums').children.map((n) => n.textContent), ['x 2', '$100.00', '$200.00']);
  assert.equal(a.p.$('.zest-paper-sum').textContent, 'Subtotal$200.00Tax$16.50Total$216.50');
  assert.match(a.says(), /NotesLeave it by the door\.TermsPayment on completion\./);
});

test('somebody who sees no prices sees none', async () => {
  const d = loaded({ lines: [{ name: 'Widget', description: 'Blue', qty: 2, rate: null }] });
  d.head.total = null;
  const a = await app({ replies: { zest_line_edits_load: d } });
  await a.open();
  assert.ok(!/\$/.test(a.says()));
});

test('Approve waits for the tick, sends the copy that was looked at, asks what the agreement asks, and is not sent twice', async () => {
  const a = await app({ replies: {
    zest_line_edits_load: [loaded(), loaded({ state: { approved: 'yes', approved_by: 'AA', approved_on: '1/6/2026 9:00 am', word: 'Approved, not sent' } })],
    zest_approve: [fail({ code: 'ask', ask: 'disaster_repair', message: 'Is this a repair after a disaster?' }), { message: 'Approved.' }],
  } });
  await a.open();
  assert.match(a.p.$('.zest-stand').textContent, /Not approved yet\./);
  assert.ok(a.button('Approve').disabled);
  assert.equal(a.button('Send'), undefined, 'nothing to send before it is approved');
  const tick = a.p.$('.zest-tick input');
  tick.checked = true;
  tick.dispatchEvent(new a.p.win.Event('change', { bubbles: true }));
  const go = a.button('Approve');
  go.click(); go.click();
  await a.p.after(10);
  assert.equal(a.of('zest_approve').length, 1, 'two presses, one request');
  await a.press('No');
  assert.deepEqual(a.of('zest_approve').map((f) => [f.fp, f['answers[disaster_repair]']]), [['f1', undefined], ['f1', 'no']]);
  assert.equal(a.p.$('.zest-said').textContent, 'Approved.');
  assert.match(a.p.$('.zest-stand').textContent, /Approved by AA, 1\/6\/2026 9:00 am\./);
  assert.ok(a.button('Send') && !a.button('Approve'));
});

test('a copy that changed meanwhile is read again and shown, not approved', async () => {
  const a = await app({ replies: { zest_line_edits_load: loaded(), zest_approve: fail({ code: 'moved', message: 'This estimate changed since you opened it.' }) } });
  await a.open();
  a.p.$('.zest-tick input').checked = true;
  a.p.$('.zest-tick input').dispatchEvent(new a.p.win.Event('change', { bubbles: true }));
  await a.press('Approve');
  assert.equal(a.of('zest_line_edits_load').length, 2);
  assert.ok(a.p.$('.zest-said').classList.contains('is-error'));
  assert.ok(a.button('Approve').disabled, 'and has to be ticked again');
});

test('Send names the address in its question; Send again says so; changed after it was approved offers Approve again', async () => {
  const yes = { approved: 'yes', approved_by: 'AA', approved_on: '1/6/2026 9:00 am' };
  const a = await app({ replies: { zest_line_edits_load: [loaded({ state: yes }), loaded({ state: { ...yes, sent_on: '1/6/2026 9:05 am', word: 'Sent' } }), loaded({ state: { ...yes, approved: 'changed', sent_on: '1/6/2026 9:05 am' } })], zest_send: { message: 'Sent to morgan@example.com.' } } });
  await a.open();
  await a.press('Send');
  assert.equal(a.p.$('.zest-stand .zest-confirm-q').textContent, 'Email estimate #1001 to morgan@example.com? This can\'t be undone.');
  assert.equal(a.of('zest_send').length, 0);
  await a.press('Yes, send it');
  assert.equal(a.of('zest_send').length, 1);
  assert.equal(a.p.$('.zest-said').textContent, 'Sent to morgan@example.com.');
  await a.press('Send again');
  assert.match(a.p.$('.zest-stand .zest-confirm-q').textContent, /to morgan@example\.com once more\?/);
  await a.press('Yes, send it again');
  assert.match(a.p.$('.zest-stand').textContent, /It changed after it was approved \(by AA, 1\/6\/2026 9:00 am\)\. Check it and approve it again\./);
  assert.ok(a.button('Approve again') && !a.button('Send again'));
});

test('without a billing system the site emails it itself: the whole email is shown, then one press sends it', async () => {
  const yes = { approved: 'yes', own_mail: true, may: { invoice: true }, invoice: { id: 0, number: '', url: '' } };
  const letter = { to: 'morgan@example.com', from: 'Example Co <office@example.com>', reply: 'hello@example.com', subject: 'Estimate #1001 from Example Co', text: 'Hello <b>Morgan</b>,', file: 'Estimate-1001.pdf', paper: '/?zest_doc=7&pdf=1' };
  const a = await app({ replies: { zest_line_edits_load: [loaded({ state: yes }), loaded({ state: { ...yes, sent_on: '1/6/2026 9:05 am' } })], zest_mail_preview: letter, zest_send: { message: 'Sent to morgan@example.com.' } } });
  await a.open();
  await a.press('Email it');
  assert.equal(a.of('zest_send').length, 0, 'nothing goes by looking');
  assert.equal(a.p.$('.zest-letter').textContent, 'Tomorgan@example.comFromExample Co <office@example.com>Answers go tohello@example.comSubjectEstimate #1001 from Example CoHello <b>Morgan</b>,Attached: Estimate-1001.pdfSee the PDF');
  await a.press('Not now');
  assert.equal(a.p.$('.zest-letter'), null);
  await a.press('Email it');
  await a.press('Yes, send it');
  assert.deepEqual(a.of('zest_send').map((f) => [f.id, f.to]), [['7', 'morgan@example.com']], 'with the address that was shown, which the server only compares');
  assert.equal(a.p.$('.zest-said').textContent, 'Sent to morgan@example.com.');
  assert.ok(a.button('Email it again') && !a.button('Send again'));
});

test('no answer to a press on Send: it may have gone, so the estimate is read again and says when it was sent', async () => {
  const yes = { approved: 'yes', own_mail: true };
  const a = await app({ replies: { zest_line_edits_load: [loaded({ state: yes }), loaded({ state: { ...yes, sent_on: '1/6/2026 9:05 am' } })], zest_mail_preview: { to: 'morgan@example.com', text: 'Hello' }, zest_send: async () => { throw new Error('gone'); } } });
  await a.open();
  await a.press('Email it');
  await a.press('Yes, send it');
  assert.equal(a.p.$('.zest-said').textContent, 'No answer came, so it may have been sent. Look at what stands here before you send it again.');
  assert.match(a.p.$('.zest-stand').textContent, /Sent 1\/6\/2026 9:05 am\./);
  assert.ok(a.button('Email it again') && !a.button('Email it'));
});

test('without a billing system the invoice is made here, once asked, and opened where its payments are kept', async () => {
  const none = { own_mail: true, may: { invoice: true }, invoice: { id: 0, number: '', url: '' } };
  const a = await app({ replies: { zest_line_edits_load: [loaded({ state: none }), loaded({ state: { ...none, invoice: { id: 3, number: '12', url: '/?zdz_docs=1#invoice-3' } } })], zest_make_invoice: { id: 3, message: 'Invoice #12 is made.' } } });
  await a.open();
  await a.press('Make the invoice');
  assert.equal(a.of('zest_make_invoice').length, 0);
  await a.press('Yes, make it');
  assert.equal(a.of('zest_make_invoice').length, 1);
  assert.ok(a.button('Open invoice #12') && !a.button('Make the invoice'));
  const with_billing = await app({ replies: { zest_line_edits_load: loaded() } });
  await with_billing.open();
  assert.ok(!with_billing.button('Make the invoice'));
});

test('what was pressed under "Where it stands" is answered there, and another app opens it there', async () => {
  const none = { approved: 'yes', own_mail: true, may: { invoice: true }, invoice: { id: 0, number: '', url: '' } };
  const a = await app({ replies: { zest_line_edits_load: loaded({ state: none }), zest_mark_accepted: { message: 'Recorded as accepted.' } } });
  const shown = [];
  const open = async (o) => { const e = new a.p.win.Event('zdz_app_launch'); e.detail = { appId: 'estimate-creator', options: { estimate_id: 7, ...o } }; a.p.doc.dispatchEvent(e); await a.p.after(30); };
  a.p.win.Element && (a.p.win.Element.prototype.scrollIntoView = function () { shown.push(this.className); });
  await a.open();
  await a.press('Mark accepted');
  await a.press('Yes, they accepted');
  const said = a.p.$('.zest-said');
  assert.equal(said.textContent, 'Recorded as accepted.');
  assert.equal(said.nextElementSibling && said.nextElementSibling.className, 'zest-stand', 'right above what comes next');
  await open({ do: 'bill' });
  assert.match(a.p.$('.zest-stand').textContent, /Make the invoice from this estimate\?/, 'at the question for its invoice');
  assert.equal(a.of('zest_make_invoice').length, 0, 'and nothing is made by looking');
  await open({ do: 'send' });
  assert.doesNotMatch(a.p.$('.zest-stand').textContent, /Make the invoice from/);
  await open({ do: 'anything' });
  assert.ok(a.p.$('.zest-stand'));
});

test('Mark accepted asks first, records once, and the sheet says so', async () => {
  const a = await app({ replies: { zest_line_edits_load: [loaded(), loaded({ state: { word: 'Accepted', accepted: 'Accepted 1/6/2026, recorded by AA', may: { accept: false } } })], zest_mark_accepted: { message: 'Recorded as accepted.' } } });
  await a.open();
  await a.press('Mark accepted');
  assert.equal(a.of('zest_mark_accepted').length, 0);
  await a.press('Cancel');
  assert.equal(a.of('zest_mark_accepted').length, 0);
  await a.press('Mark accepted');
  await a.press('Yes, they accepted');
  assert.equal(a.of('zest_mark_accepted').length, 1);
  assert.match(a.p.$('.zest-stand').textContent, /Accepted 1\/6\/2026, recorded by AA\./);
  assert.equal(a.button('Mark accepted'), undefined);
});

test('changes that are not saved hold up Approve, Send and Mark accepted, and closing asks', async () => {
  const a = await app({ replies: { zest_line_edits_load: loaded() } });
  await a.open();
  await a.press('Edit lines');
  await a.press('Quantity');
  a.p.$$('.zest-confirm input').pop().value = '3';
  await a.press('Use it');
  await a.press('Mark accepted');
  assert.match(a.p.$('.zest-stand').textContent, /You have changes that are not saved\./);
  assert.equal(a.button('Yes, they accepted'), undefined);
  await a.press('Close');
  assert.ok(a.p.$('.zest-sheet'), 'still open');
  await a.press('Not now');
  await a.press('Close');
  await a.press('Close without saving');
  assert.equal(a.p.$('.zest-sheet'), null);
});

test('an email address that is missing is typed on the sheet; what the billing system has is asked about first', async () => {
  const a = await app({ replies: { zest_line_edits_load: [loaded({ state: { email: '', needs_email: true } }), loaded()], zest_sheet_email: [fail({ code: 'differs', ask: true, message: 'The billing system says sam@example.com. Write yours over it?' }), { message: 'Saved.' }] } });
  await a.open();
  a.p.$('.zest-needs-email input').value = 'morgan@example.com';
  await a.press('Save the address');
  assert.match(a.p.$('.zest-needs-email').textContent, /Write yours over it\?/);
  await a.press('Yes, write it');
  assert.deepEqual(a.of('zest_sheet_email').map((f) => [f.email, f.sure]), [['morgan@example.com', undefined], ['morgan@example.com', '1']]);
  assert.equal(a.p.$('.zest-needs-email'), null);
});

test('alone, and nobody typed a name: an email address is enough, a name can go with it, and the email comes up by itself', async () => {
  const none = { print: 'p1', boxes: { name: '', org: '', email: '', phone: '', street: '', city: '', state: '', zip: '' } };
  const bare = loaded({ customer: none, state: { alone: true, own_mail: true, email: '', needs_email: true } });
  const ready = loaded({ customer: none, state: { alone: true, own_mail: true } });
  const read = loaded({ customer: none, state: { alone: true, own_mail: true, approved: 'yes' } });
  for (const name of ['', 'Riley Example']) {
    const a = await app({ replies: { zest_line_edits_load: [bare, ready, read], zest_sheet_email: { message: 'Saved.' }, zest_approve: { message: 'Approved.' }, zest_mail_preview: { to: 'riley@example.com', from: 'x', reply: 'x', subject: 'Estimate', text: 'Hello,', file: 'E.pdf', paper: '' } } });
    await a.open();
    const [who, mail] = a.p.$$('.zest-needs-email input');
    assert.equal(who.placeholder, 'Name (optional)');
    who.value = name;
    mail.value = 'riley@example.com';
    assert.equal(a.button('Save the address'), undefined);
    await a.press('Go on');
    await a.p.after(60);
    assert.deepEqual(a.of('zest_sheet_email').map((f) => [f.email, f.name]), [['riley@example.com', name || undefined]]);
    assert.match(a.p.$('.zest-letter').textContent, /riley@example\.com/, 'to be read before it goes');
    assert.equal(a.of('zest_send').length, 0, 'and nothing went');
  }
});

test('a customer with a name, or a company, is asked for the email address alone; one without a price is only saved', async () => {
  const boxes = loaded().customer.boxes;
  for (const has of [{ ...boxes, email: '' }, { ...boxes, name: '', org: 'Example Co', email: '' }]) {
    const a = await app({ replies: { zest_line_edits_load: loaded({ customer: { print: 'p1', boxes: has }, state: { alone: true, email: '', needs_email: true } }) } });
    await a.open();
    assert.equal(a.p.$$('.zest-needs-email input').length, 1);
  }
  const a = await app({ replies: { zest_line_edits_load: [loaded({ state: { alone: true, email: '', needs_email: true, needs_price: true } }), loaded({ state: { alone: true, needs_price: true } })], zest_sheet_email: { message: 'Saved.' } } });
  await a.open();
  a.p.$('.zest-needs-email input').value = 'morgan@example.com';
  await a.press('Go on');
  await a.p.after(60);
  assert.match(a.p.$('.zest-said').textContent, /Saved\./);
  assert.equal(a.of('zest_approve').length, 0);
});

test('the customer is corrected with the copy that was looked at', async () => {
  const a = await app({ replies: { zest_line_edits_load: loaded(), zest_sheet_customer: { message: 'Saved. The billing system has it too.' } } });
  await a.open();
  await a.press('Correct the customer');
  assert.deepEqual(a.p.$$('.zest-who .zest-label').map((l) => l.textContent), ['Name', 'Company', 'Email', 'Phone', 'Address', 'City', 'State', 'ZIP']);
  a.p.$('.zest-who-phone input').value = '555-0143';
  await a.press('Save');
  const f = a.of('zest_sheet_customer')[0];
  assert.deepEqual([f.seen, f.phone, f.name, f.id], ['p1', '555-0143', 'Morgan Example', '7']);
  assert.match(a.p.$('.zest-said').textContent, /The billing system has it too/);
});

test('the reference and the notes are changed with the lines, reviewed, and saved with what stood there', async () => {
  const a = await app({ replies: { zest_line_edits_load: loaded(), zest_line_edits_save: { summary: ['Reference "Order 7" to "Order 8"'] } } });
  await a.open();
  await a.press('Edit lines');
  await a.press('Reference');
  a.p.$$('.zest-confirm input').pop().value = 'Order 8';
  await a.press('Use it');
  await a.press('Notes');
  assert.equal(a.p.$$('.zest-confirm textarea').pop().value, 'Leave it by the door.');
  await a.press('Use it');
  await a.press('Review & save (1)');
  assert.deepEqual(a.p.$$('.zest-list li').map((l) => l.textContent), ['Reference: "Order 8"']);
  await a.p.after(800);
  await a.press('Save');
  assert.deepEqual(JSON.parse(a.of('zest_line_edits_save')[0].words), { reference: { to: 'Order 8', was: 'Order 7' } });
  assert.match(a.p.$('.zest-said').textContent, /^Saved\. Reference/);
});

test('a sent one asks the billing system by itself what the customer did, and says nothing when there is no answer', async () => {
  const sentOne = { sent_on: '1/6/2026', may: { refresh: true } };
  const a = await app({ replies: { zest_line_edits_load: loaded({ state: sentOne }), zest_sheet_refresh: { message: '', state: state({ word: 'Replied', ...sentOne }), events: [{ what: 'Sent by email', on: '1/6/2026' }], messages: [{ who: 'Morgan', text: 'Can you do <Friday>?', on: '1/7/2026' }] } } });
  await a.open();
  assert.match(a.p.$('.zest-news').textContent, /Sent by email, 1\/6\/2026Morgan, 1\/7\/2026Can you do <Friday>\?/);
  assert.equal(a.p.$('.zest-stand .zest-badge').textContent, 'Replied');
  const b = await app({ replies: { zest_line_edits_load: loaded({ state: sentOne }), zest_sheet_refresh: fail({ message: 'Not just now.' }) } });
  await b.open();
  assert.equal(b.p.$('.zest-news').textContent, '');
  await b.press('Ask the billing system');
  assert.equal(b.p.$('.zest-news').textContent, 'Not just now.');
  const c = await app({ replies: { zest_line_edits_load: loaded({ state: { may: { refresh: true } } }) } });
  await c.open();
  assert.equal(c.of('zest_sheet_refresh').length, 0, 'one that was never sent has no news');
});

test('an answer that comes after the sheet was closed draws nothing on another one', async () => {
  let let_go;
  const waits = new Promise((r) => { let_go = r; });
  const a = await app({ replies: { zest_line_edits_load: async (f) => { if (f.id === '7') { await waits; } return loaded({ token: 't' + f.id }); } } });
  await a.open();
  a.p.win.ZESTDash.openEstimate(8, '1002');
  await a.p.after(10);
  let_go();
  await a.p.after(10);
  assert.equal(a.p.$$('.zest-stand').length, 1);
  assert.deepEqual(a.of('zest_drop_edit_token').map((f) => f.token), ['t7']);
});

test('what it was made from: the words, the photo large inside the app, and what was left out', async () => {
  const a = await app({ replies: { zest_line_edits_load: loaded(), zest_sheet_original: { words: 'Two blue widgets', photos: [{ thumb: '/t.jpg', full: '/f.jpg' }], left_out: [{ what: 'a gizmo', why: 'not in the catalog' }] } } });
  await a.open();
  const d = a.p.$('.zest-original');
  d.open = true;
  d.dispatchEvent(new a.p.win.Event('toggle'));
  await a.p.after(10);
  assert.match(d.textContent, /Two blue widgetsLeft outa gizmo \(not in the catalog\)/);
  a.p.$('.zest-original .zest-thumb-btn').click();
  assert.equal(a.p.$('.zest-photo img').src, '/f.jpg');
  await a.press('Close');
  assert.equal(a.p.$('.zest-photo'), null);
  assert.ok(a.p.$('.zest-sheet'), 'the sheet stays');
});

test('an administrator takes it off the lists after a question, and puts it back', async () => {
  const a = await app({ replies: { zest_line_edits_load: [loaded({ state: { may: { off: true } } }), loaded({ state: { word: 'Off the lists', may: { off: false, back: true, approve: false, send: false, accept: false, person: false } } }), loaded()], zest_sheet_off: { message: 'Done.' } } });
  await a.open();
  await a.press('Take it off the lists');
  assert.equal(a.of('zest_sheet_off').length, 0);
  await a.press('Yes, take it off');
  await a.press('Put it back on the lists');
  assert.deepEqual(a.of('zest_sheet_off').map((f) => f.back), ['', '1']);
});

test('off the lists: the billing system and the CRM are named only where one of them has something of it', async () => {
  for (const [elsewhere, named] of [[true, true], [false, false]]) {
    const a = await app({ replies: { zest_line_edits_load: loaded({ state: { elsewhere, may: { off: true } } }) } });
    await a.open();
    await a.press('Take it off the lists');
    assert.equal(/The billing system and the CRM keep what they have\./.test(a.p.$('.zest-sheet').textContent), named);
  }
});

/* ---- somebody who works alone: the invoice this site keeps, a deposit, and mistakes taken back */

const ONE = (o = {}) => loaded({ from: 'local', state: { alone: true, elsewhere: false, sent_on: '1/5/2027 9:00 am', approved: 'yes', accepted: 'Accepted 1/5/2027', by_text: true, tel: '701 555 0133', email: '', needs_email: true, ...o, may: { invoice: true, off: true, accept: false, ...(o.may || {}) } } });
const BILL = (o = {}) => ({ id: 5, number: '1001', url: '/?zest_inv=5', facts: { owed: 216.5, paid: 0, due: '1/31/2027', sent_on: '', email: '', tel: '701 555 0133', ways: [{ key: 'check', label: 'Check' }], last: null, moved: false, ...o } });
const NONE = { id: 0, number: '', url: '', facts: null };
const AHEAD = { job: 3, when: 'Friday, January 8 at 9:00 am', done: false, started: false };
const filled = (a) => a.p.$$('.zest-stand .zest-btn-primary').map((b) => b.textContent);

test('alone: a deposit is one press: the invoice is made for it, and the amount stands there to be recorded', async () => {
  const a = await app({ replies: { zest_line_edits_load: [ONE({ deposit: 50, invoice: NONE, visit: AHEAD }), ONE({ deposit: 50, invoice: BILL(), visit: AHEAD }), ONE({ deposit: 50, invoice: BILL({ owed: 166.5, paid: 50 }), visit: AHEAD })], zest_make_invoice: { id: 5, message: 'Invoice #1001 is made.' }, zest_invoice_paid: { message: '$50.00 is recorded.' } } });
  await a.open();
  assert.match(a.says(), /Booked for Friday, January 8 at 9:00 am\./);
  assert.deepEqual([a.p.$$('.zest-stand .zest-action-row button')[0].textContent, filled(a)], ['Record the deposit', []], 'the work comes first: no invoice stands out yet');
  await a.press('Record the deposit');
  await a.p.after(400);
  assert.equal(a.of('zest_make_invoice').length, 1);
  assert.equal(a.p.$('.zest-stand .zest-confirm input').value, '50.00', 'and not all of it');
  await a.press('Record it');
  await a.p.after(400);
  assert.deepEqual(a.of('zest_invoice_paid').map((f) => [f.amount, f.method, f.owed]), [['50.00', 'check', '216.5']]);
  assert.equal(a.button('Record the deposit'), undefined, 'once');
  assert.deepEqual(filled(a), [], 'and the rest is asked for when the work is done');
  for (const o of [{ deposit: 50, invoice: NONE, accepted: '' }, { deposit: 0, invoice: NONE }, { deposit: 50, invoice: NONE, said_no: true }]) {
    const b = await app({ replies: { zest_line_edits_load: ONE(o) } });
    await b.open();
    assert.equal(b.button('Record the deposit'), undefined);
  }
});

test('alone: once it is paid it says so and is a receipt; a payment that was a mistake is taken back', async () => {
  const last = { id: 9, amount: 216.5, method: 'check', says: '$216.50, Check, 1/5/2027' };
  const a = await app({ replies: { zest_line_edits_load: [ONE({ word: 'Invoiced', invoice: BILL({ owed: 0, paid: 216.5, sent_on: '1/5/2027', last }) }), ONE({ word: 'Invoiced', invoice: BILL({ sent_on: '1/5/2027' }) })], zest_invoice_unpaid: { message: '$216.50 is taken back.' } } });
  await a.open();
  assert.equal(a.p.$('.zest-stand .zest-badge').textContent, 'Paid');
  assert.ok(a.button('Text a receipt') && !a.button('Text the invoice again') && !a.button('Record a payment'));
  await a.press('Take a payment back');
  assert.match(a.says(), /Was this payment a mistake\? \$216\.50, Check, 1\/5\/2027\. The invoice is owed again\./);
  assert.equal(a.of('zest_invoice_unpaid').length, 0);
  await a.press('Yes, take it back');
  await a.p.after(400);
  assert.deepEqual(a.of('zest_invoice_unpaid').map((f) => [f.id, f.payment]), [['7', '9']]);
  assert.deepEqual([a.p.$('.zest-stand .zest-badge').textContent, filled(a), a.button('Take a payment back')], ['Invoiced', ['Record a payment'], undefined]);
});

test('alone: what goes off the lists with it is named first', async () => {
  const ask = async (o) => { const a = await app({ replies: { zest_line_edits_load: ONE(o) } }); await a.open(); await a.press('Take it off the lists'); return a.p.$$('.zest-confirm-q').pop().textContent; };
  const visit = { job: 3, when: '', done: true, started: false };
  assert.equal(await ask({ invoice: NONE, visit: null }), 'Take this estimate off every list? You can put it back.');
  assert.equal(await ask({ invoice: NONE, visit }), 'Take this estimate off every list? Its job goes with it. You can put it back.');
  assert.equal(await ask({ invoice: BILL({ paid: 20, owed: 196.5 }), visit }), 'Take this estimate off every list? Its invoice, what was paid on it, and its job go with it. You can put it back.');
});

test('alone: a deposit over the limit is one sentence and one press; where nobody knows the place it is only told', async () => {
  const a = await app({ replies: { zest_line_edits_load: [ONE(), ONE()], zest_dep_check: { findings: [{ where: 'Notes', words: 'Deposit: $400', why: 'over', sure: true }], sure: 1, limit: '10% of the price', one: { says: 'A deposit may be at most 10% of the price.', button: 'Make it $100' } }, zest_dep_fix: { fixed: true, message: 'The deposit is $100 now.' } } });
  await a.open();
  await a.p.after(20);
  assert.doesNotMatch(a.p.$('.zest-dep').textContent, /asks a deposit over the limit|Notes:/);
  await a.press('Make it $100');
  await a.p.after(400);
  assert.deepEqual([a.of('zest_dep_fix').map((f) => [f.id, f.step]), /The deposit is \$100 now\./.test(a.says())], [[['7', 'one']], true]);
  const b = await app({ replies: { zest_line_edits_load: ONE(), zest_dep_check: { findings: [], sure: 0, hint: 'Some states limit a deposit.' } } });
  await b.open();
  await b.p.after(20);
  assert.equal(b.p.$('.zest-dep').textContent, 'Some states limit a deposit.');
});

test('Tools: open estimates are given to somebody else only where there is somebody else', async () => {
  for (const [alone, there] of [['', true], ['1', false]]) {
    const a = await app({ globals: { zestWidget: { ajaxurl: '/ajax', nonce: 'n', alone } }, html: '<div id="zest-widget"><button class="zest-w-tab" data-tab="tools"></button><div class="zest-w-panel" data-panel="tools"></div></div>' });
    a.p.$('.zest-w-tab').click();
    const words = a.p.$('[data-panel="tools"]').textContent;
    assert.deepEqual([/Re-assign stubs/.test(words), /Deposits over the limit/.test(words)], [there, true]);
  }
});

test('Signed on paper: every question answered, a photo taken here or by the camera app, one that is wrong taken off', async () => {
  let opened = 0;
  const a = await app({
    globals: { zdzData: { ...STATES, apps: [{ id: 'zdz-camera' }] }, Bridge: { loadApp: () => { opened++; } } },
    replies: { zest_line_edits_load: loaded(), zest_paper_view: { paper: { can: true, today: '2026-01-06', first: '2025-12-07', language_ok: '', asks_age: true, buyer_older: false, questions: [{ id: 'disaster_repair', label: 'Is this a repair after a disaster?', why: '' }] } },
      zest_paper_upload: [{ photo: { id: 5, thumb: '/5.jpg', when: '9:00 am' } }, fail({ message: 'That photo was taken on Mon, Jan 5, before the day the customer signed.' })], zest_paper_photos: { photos: [{ id: 6, thumb: '/6.jpg', when: '9:01 am' }] }, zest_paper_record: { message: 'Recorded.' } },
  });
  await a.open();
  await a.press('Signed on paper');
  await a.press('Record the paper signing');
  assert.match(a.says(), /Answer every question first\./);
  const answer = (words, yes) => { const c = a.p.$$('.zest-choice').find((x) => x.textContent.includes(words)); c.querySelectorAll('button')[yes ? 0 : 1].click(); };
  answer('65 or older', false); answer('language', true); answer('disaster', false);
  await a.press('Record the paper signing');
  assert.match(a.says(), /Add at least one photo/);
  const file = a.p.$('.zest-hidden-file');
  file.files = [new File(['x'], 'a.jpg', { type: 'image/jpeg' }), new File(['y'], 'b.jpg', { type: 'image/jpeg' })];
  file.dispatchEvent(new a.p.win.Event('change', { bubbles: true }));
  await a.p.after(30);
  assert.deepEqual(a.of('zest_paper_upload').map((f) => [f.date, f.photo.name]), [['2026-01-06', 'a.jpg'], ['2026-01-06', 'b.jpg']]);
  assert.match(a.says(), /before the day the customer signed/);
  a.p.doc.dispatchEvent(new a.p.win.CustomEvent('zcam_photo_saved', { detail: { media_id: 6 } }));
  await a.p.after(10);
  assert.equal(a.of('zest_paper_photos').length, 0, 'a photo taken for something else is not this form\'s');
  await a.press('Open the camera app');
  assert.equal(opened, 1);
  a.p.doc.dispatchEvent(new a.p.win.CustomEvent('zcam_photo_saved', { detail: { media_id: 6 } }));
  await a.p.after(10);
  assert.equal(a.p.$$('.zest-thumb-with').length, 2);
  a.p.$('.zest-thumb-with button').click();
  await a.press('Record the paper signing');
  const f = a.of('zest_paper_record')[0];
  assert.deepEqual([f['photos[]'], f.older, f.language_ok, f['answers[disaster_repair]'], f.date], ['6', 'no', 'yes', 'no', '2026-01-06']);
  assert.equal(a.p.$('.zest-said').textContent, 'Recorded.');
});

test('somebody else\'s estimate: an administrator is asked by its id or its number, and it can be looked at again', async () => {
  const a = await app({ replies: { zest_line_edits_load: [fail({ code: 'not_yours', message: 'This estimate is not yours.' }), loaded()], zest_bv_load: fail({ code: 'not_yours', message: 'You can only open your own.' }), zest_request_access: { message: 'Asked.' } } });
  await a.open();
  await a.press('Ask an admin');
  assert.equal(a.of('zest_request_access')[0].id, '7');
  await a.press('Check again');
  assert.ok(a.p.$('.zest-stand'), 'approved meanwhile: it opens');
  a.p.win.ZESTDash.openDocument('estimate', { number: '1044' });
  await a.p.after(10);
  await a.press('Ask an admin');
  assert.deepEqual([a.of('zest_request_access')[1].number, a.of('zest_request_access')[1].id], ['1044', undefined]);
  a.p.win.ZESTDash.openDocument('invoice', { number: '2001' });
  await a.p.after(10);
  assert.equal(a.button('Ask an admin'), undefined, 'an invoice is nobody\'s to give');
});

test('"Record that the customer accepted" on the home bar opens the estimate at that question', async () => {
  const launch = (a, options) => { a.p.doc.dispatchEvent(new a.p.win.CustomEvent('zdz_app_launch', { detail: { appId: 'estimate-creator', options }, cancelable: true })); return a.p.after(20); };
  const one = { id: 7, number: '1001', customer: 'Morgan Example', when: '1/5/2026', word: 'Sent' };
  const a = await app({ replies: { zest_line_edits_load: loaded(), zest_find_mine: { rows: [one] } } });
  await launch(a, { source: 'ask', action: 'estimate_accepted', customer: 'Morgan' });
  assert.equal(a.of('zest_find_mine')[0].customer, 'Morgan');
  assert.match(a.p.$('.zest-stand .zest-confirm-q').textContent, /Did the customer say yes to estimate #1001/);
  assert.equal(a.of('zest_mark_accepted').length, 0, 'nothing is recorded before the answer');
  const b = await app({ replies: { zest_line_edits_load: loaded(), zest_find_mine: { rows: [one, { ...one, id: 8, number: '1002' }] } } });
  await launch(b, { source: 'ask', action: 'estimate_accepted', customer: 'Morgan' });
  assert.equal(b.p.$$('.zest-which').length, 2);
  b.p.$$('.zest-which')[1].click();
  await b.p.after(10);
  assert.deepEqual([b.of('zest_line_edits_load')[0].id, !!b.p.$('.zest-stand .zest-confirm-q')], ['8', true]);
  const c = await app({ replies: { zest_find_mine: { rows: [] } } });
  await launch(c, { source: 'ask', action: 'estimate_accepted', estimate_number: '1009' });
  assert.match(c.says(), /No estimate of yours was found for #1009/);
  await launch(c, { source: 'ask', action: 'something_else', customer: 'Morgan' });
  await launch(c, { customer: 'Morgan' });
  assert.equal(c.of('zest_find_mine').length, 1, 'any other launch is not this script\'s');
});

test('an invoice: the due date, what was paid and what is due', async () => {
  const a = await app({ replies: { zest_bv_load: { kind: 'invoice', id: '9', number: '2001', row_id: 0, customer: { name: 'Morgan Example', org: '', street: '12 Example Street', city: 'Springfield', state: 'NY', zip: '00001' }, date: '2026-01-05', due: '2026-02-04', word: 'Part paid', reference: '', lines: [{ name: 'Widget', description: '', qty: 1, rate: 100 }], rights: {}, notes: '', terms: 'Net 30.',
    totals: { subtotal: 100, tax: 0, total: 100, paid: 40, outstanding: 60 }, base: 'b' } } });
  a.p.win.ZESTDash.openDocument('invoice', { number: '2001' });
  await a.p.after(10);
  assert.match(a.p.$('.zest-paper-head').textContent, /Due date.*2026.*StatusPart paid$/);
  assert.equal(a.p.$('.zest-paper-sum').textContent, 'Total$100.00Paid$40.00Amount due$60.00');
  assert.match(a.says(), /TermsNet 30\./);
});

/** A page with the desk's layer on it: what it was asked to open; shut( did ) closes it. */
function deskOn() {
  const opened = [], g = { ZESTDeskLayer: { can: () => true, open: (what, onClose) => { opened.push(what); g.shut = (did) => onClose({ did }); return true; } } };
  return { opened, globals: { ZESTDeskLayer: g.ZESTDeskLayer }, shut: (did) => g.shut(did) };
}
const DOOR = { what: { doc: 'd_1' }, label: 'Make its invoice, or save a PDF' };

test('an estimate that only the Document desk can do more with opens the desk on it, in this window, and is read again when something was done', async () => {
  const d = deskOn();
  const a = await app({ replies: { zest_line_edits_load: loaded({ desk: DOOR }) }, globals: d.globals });
  await a.open();
  await a.press(DOOR.label);
  assert.deepEqual(d.opened.map((w) => w.doc), ['d_1']);
  assert.equal(a.of('zest_line_edits_load').length, 1);
  d.shut(false);
  await a.p.after(10);
  assert.equal(a.of('zest_line_edits_load').length, 1, 'only looked at');
  await a.press(DOOR.label);
  d.shut(true);
  await a.p.after(10);
  assert.equal(a.of('zest_line_edits_load').length, 2);
});

test('without the desk on the page, or on any other day, there is no such button', async () => {
  const a = await app({ replies: { zest_line_edits_load: loaded({ desk: DOOR }) } });
  await a.open();
  assert.equal(a.button(DOOR.label), undefined);
  const b = await app({ replies: { zest_line_edits_load: loaded({ desk: null }) }, globals: deskOn().globals });
  await b.open();
  assert.equal(b.button(DOOR.label), undefined);
});

test('changes that are not saved are not left behind by opening the desk', async () => {
  const d = deskOn();
  const a = await app({ replies: { zest_line_edits_load: loaded({ desk: DOOR }) }, globals: d.globals });
  await a.open();
  await a.press('Edit lines');
  await a.press('Quantity');
  a.p.$('.zest-lines-part .zest-confirm input, .zest-lines-part input').value = '5';
  await a.press('Use it');
  await a.press(DOOR.label);
  assert.deepEqual(d.opened, []);
  assert.match(a.says(), /You have changes that are not saved\./);
});

test('the saved copy of an invoice: a payment is taken at the desk, and the list hears of it', async () => {
  const d = deskOn(), heard = [];
  const a = await app({ replies: { zest_bv_load: { kind: 'invoice', id: '9', number: '2001', row_id: 0, customer: { name: 'Morgan Example' }, date: '', due: '', word: '', reference: '', lines: [], rights: {}, notes: '', terms: '', totals: null, base: '',
    saved: { why: 'The billing system is not answering right now.', at_text: '', lines: true }, desk: { what: { old: { kind: 'invoice', id: '9' } }, label: 'Send it, take a payment, or save a PDF' } } }, globals: d.globals });
  a.p.win.ZESTDash.openDocument('invoice', { id: '9', number: '2001' }, (saved) => heard.push(saved));
  await a.p.after(10);
  await a.press('Send it, take a payment, or save a PDF');
  assert.equal(d.opened[0].old.id, '9');
  d.shut(true);
  await a.p.after(10);
  assert.equal(a.of('zest_bv_load').length, 2);
  await a.press('Close');
  assert.deepEqual(heard, [true]);
});

test('Sync and totals: read when it is opened; the round runs on a press, and the lists are read again', async () => {
  const a = await app({ html: '<div id="zest-widget"><details id="zest-sync"><summary>x</summary><div></div></details></div>', replies: { zest_sync_counts: { estimates: 12, billing: 9, crm: 4, can: true }, zest_sync_now: [fail({ message: 'This was done a moment ago.' }), { estimates: 12, billing: 9, crm: 4, can: true, message: 'Compared.' }] } });
  let again = 0;
  a.p.$('#zest-widget').addEventListener('zest_open_changed', () => { again++; });
  assert.equal(a.of('zest_sync_counts').length, 0);
  a.p.$('#zest-sync').open = true;
  a.p.$('#zest-sync').dispatchEvent(new a.p.win.Event('toggle'));
  await a.p.after(10);
  assert.match(a.p.$('#zest-sync').textContent, /12Estimates9In the billing system4With a CRM lead/);
  await a.press('Compare with the billing system now');
  assert.deepEqual([/This was done a moment ago\./.test(a.p.$('#zest-sync').textContent), again], [true, 0]);
  await a.press('Compare with the billing system now');
  assert.deepEqual([/Compared\./.test(a.p.$('#zest-sync').textContent), again], [true, 1]);
});

test('deposits over the limit: this app\'s, then the billing system\'s estimates and invoices, page by page', async () => {
  const hit = (kind, id, sure, stage) => ({ kind, id, number: '10' + id, customer: 'Morgan Example', first: 'Notes: half up front', sure, possible: 1 - sure, stage });
  const a = await app({ html: '<div id="zest-widget"><button class="zest-w-tab" data-tab="tools"></button><div class="zest-w-panel" data-panel="tools"></div></div>', replies: { zest_bv_load: fail({ message: 'x' }), zest_dep_scan: [{ rows: [hit('own', 1, 1, 'draft'), hit('own', 4, 1, 'sent'), hit('own', 5, 1, 'accepted')], more: false, next: 'estimate' }, { rows: [], more: true, next: 'invoice' }, fail({ message: 'It did not answer.' }), { rows: [hit('estimate', 2, 0, 'sent'), hit('estimate', 6, 1, 'sent')], more: false, next: 'invoice' }, { rows: [hit('invoice', 3, 1, 'invoice')], more: false, next: '' }] } });
  a.p.$('.zest-w-tab').click();
  await a.press('List them');
  assert.match(a.p.$('[data-panel="tools"]').textContent, /It did not answer\./);
  await a.press('Go on from here');
  assert.deepEqual(a.of('zest_dep_scan').map((f) => f.kind + f.page), ['own0', 'estimate0', 'estimate1', 'estimate1', 'invoice0']);
  const said = (id, what = '', how = 'over') => 'Morgan Example' + what + ' #10' + id + 'Notes: half up front' + how;
  assert.deepEqual(a.p.$$('.zest-which').map((b) => b.textContent), [said(2, '', 'maybe'), said(3, ' invoice'), said(5), said(4), said(6), said(1)], 'by what can be done about it, not by when it was found');
  assert.deepEqual(a.p.$$('[data-panel="tools"] .zest-list-head').filter((d) => !d.parentNode.parentNode.hidden).map((d) => d.textContent), ['May ask: look at these (1)', 'Unpaid invoices (1)', 'Accepted estimates (1)', 'Estimates the customer has (2)', 'Estimates not sent yet (1)'], 'what has nothing in it is not there');
  a.p.$$('.zest-which')[1].click();
  await a.p.after(10);
  assert.deepEqual([a.of('zest_bv_load')[0].kind, a.of('zest_bv_load')[0].id], ['invoice', '3']);
});

/* ---- the lists ---- */

const LISTS = '<div id="zest-widget"><button class="zest-w-tab is-active" data-tab="open"></button><div class="zest-w-panel is-active" data-panel="open"><div id="zest-open-list"></div></div><div class="zest-w-panel" data-panel="new"></div></div>';
const row = (id, o = {}) => ({ id, customer: 'Customer ' + id, number: String(1000 + id), status: 'created', items: 1, when: '1/5/2026', word: 'Not sent', needs_price: false, needs_email: false, total: 100, who: ['Alex Example'], ...o });

test('an estimate without a number is a stub only while it has no price', async () => {
  const a = await app({ widget: true, html: LISTS, replies: { zest_list_open: { rows: [row(1, { number: '' }), row(2, { number: '', needs_price: true, total: 0 }), row(3)] } } });
  assert.deepEqual(a.p.$$('#zest-open-list .zest-row-sub').map((n) => n.textContent.split(' \u00b7 ')[0]), ['stub', 'no number yet', '#' + row(3).number]);
});

test('the Open list: the ones without a price first, the amount, the status, what is missing, and one person\'s', async () => {
  const a = await app({ widget: true, html: LISTS, replies: { zest_list_open: { rows: [row(1, { word: 'Sent', needs_email: true }), row(2, { needs_price: true, total: 0, who: ['Sam Example'] }), row(3, { declined: true })], people: ['Alex Example', 'Sam Example'] } } });
  const list = () => a.p.$('#zest-open-list');
  const ids = () => list().querySelectorAll('.zest-row').map((r) => r.getAttribute('data-id'));
  assert.deepEqual(ids(), ['2', '1', '3']);
  assert.deepEqual(list().querySelectorAll('.zest-list-head').map((h) => h.textContent), ['Needs a price (1)', 'Open (1)']);
  assert.equal(list().querySelectorAll('.zest-row')[1].textContent, 'Customer 1#1001 · 1/5/2026 · 1 item · Alex Example$100.00SentNeeds email');
  assert.match(list().querySelectorAll('.zest-row')[0].textContent, /Not sentNeeds a price$/);
  const pick = a.p.$('[data-whose]');
  pick.value = 'Sam Example';
  pick.dispatchEvent(new a.p.win.Event('change', { bubbles: true }));
  assert.deepEqual([ids(), a.of('zest_list_open').length], [['2'], 1], 'narrowed on the page');
  a.p.$('#zest-widget').dispatchEvent(new a.p.win.Event('zest_open_changed'));
  await a.p.after(10);
  assert.deepEqual(ids(), ['2'], 'and stays so when the list is read again');
});

test('a list of one person\'s own has no filter, and a price nobody may see is not there', async () => {
  const mine = row(1);
  delete mine.total; delete mine.who;
  const a = await app({ widget: true, html: LISTS, replies: { zest_list_open: { rows: [mine] } } });
  assert.equal(a.p.$('[data-whose]'), null);
  assert.equal(a.p.$('#zest-open-list .zest-row').textContent, 'Customer 1#1001 · 1/5/2026 · 1 itemNot sent');
});
