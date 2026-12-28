/*
 * The Document desk's list and editor (assets/js/desk.js) on the small page of support/desk-page.mjs: what a person sees,
 * what a press sends, and what becomes of it when the answer is a refusal or never comes.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { desk, doc, boot, no, lost, away, gate } from './support/desk-page.mjs';

const NUMBER = /^DESK-[EI]-1222-[A-HJKMNP-Z2-9]{4}$/;
const row = (more) => Object.assign({ id: 'd_1', kind: 'estimate', number: 'DESK-E-1222-ABCD', status: 'draft', customer: 'Sam Example', total: '1251.00', paid: '0.00', due: '1251.00', created_at: '2026-12-22T17:00:00Z', by: 'Alex',
  emailed_at: '', fb_state: 'waiting', fb_number: '', approved_at: '', customer_view: {}, salesperson: { uid: 7, name: 'Alex', initials: 'AX', how: 'for' } }, more);
const saved = (args) => ({ id: 'd_' + 'b'.repeat(20), number: args.number || 'DESK-E-1222-ABCD', version: 2, fb_client: args.fb_client || '', deposit: null });
/** The boxes of line i. */
const line = (p, i) => { const box = p.$$('.zest-dk-line')[i], [name, qty, rate] = box.querySelectorAll('input'); return { box, name, qty, rate, desc: box.querySelector('textarea'), amount: () => box.querySelector('.zest-dk-amount').textContent }; };
const fillLine = (p, i, name, rate, qty) => { const l = line(p, i); p.type(l.name, name); p.type(l.rate, rate); if (qty) { p.type(l.qty, qty); } return l; };
const says = (p) => p.text('.zest-dk-foot .zest-dk-status');
/** A new estimate with a customer and one line, ready to be saved. */
async function typed(handlers = {}, more = {}) {
  const p = await desk({ save: saved, get: () => doc(), ...handlers }, more);
  await p.press('New estimate');
  p.type('First name', 'Sam');
  p.type('Email', 'sam@example.com');
  fillLine(p, 0, 'Repair visit', '125.50', '2');
  return p;
}

/* ================================================================== the list */

test('the list: number, total, customer, state and who made it; markup is shown as text', async () => {
  const p = await desk({ list: () => ({ docs: [row({ customer: 'Sam <b>x</b> & Co' }), row({ id: 'd_2', kind: 'invoice', number: 'DESK-I-1222-ABCE', paid: '251.00', due: '1000.00', due_date: '2027-01-05', salesperson: null, by: '' })], next: null, unchecked: 0 }) });
  const [a, b] = p.$$('.zest-dk-row');
  assert.equal(a.querySelector('.zest-dk-row-who').textContent, 'Sam <b>x</b> & Co');
  assert.equal(a.querySelectorAll('b').length, 0);
  assert.equal(a.querySelector('.zest-dk-row-total').textContent, '$1,251.00');
  assert.equal(a.querySelector('.zest-dk-row-for').textContent, 'AX');
  assert.match(a.querySelector('.zest-dk-row-meta').textContent, / · by Alex$/);
  assert.match(b.querySelector('.zest-dk-row-meta').textContent, / · Due January 5, 2027 · paid \$251\.00, due \$1,000\.00$/);
  assert.ok(!b.querySelector('.zest-dk-row-for'), 'nobody to credit: no initials');
  assert.deepEqual(p.last('list'), { do: 'list', nonce: 'n0nce', kind: 'estimate', mine: '0', before: '' });
});

test('an older invoice of which only the rest was known says "owed"; another screen can open the desk on one invoice', async () => {
  const p = await desk({ list: () => ({ docs: [row({ kind: 'invoice', total: '300.00', total_owed: true })], next: null, unchecked: 0 }) });
  assert.equal(p.$('.zest-dk-row-total').textContent, '$300.00 owed');
});

test('Load more adds the next page; one that fails keeps the rows and tries that very page again', async () => {
  const p = await desk({ list: (a, n) => (n === 2 ? lost() : { docs: [row({ id: 'd_' + n })], next: a.before ? null : 'c1', unchecked: 0 }) });
  await p.press('Load more');
  assert.equal(p.$$('.zest-dk-row').length, 1);
  assert.ok(p.$('.zest-dk-list-error'));
  await p.press('Try again');
  assert.equal(p.$$('.zest-dk-row').length, 2);
  assert.equal(p.has('.zest-dk-list-error'), false);
  assert.deepEqual(p.all('list').map((s) => s.before), ['', 'c1', 'c1']);
  assert.equal(p.offers('Load more'), false);
});

test('someone who sees only their own has no "Mine only", and the desk looks a few pages further by itself', async () => {
  const me = { id: 8, name: 'Jordan', initials: 'JD', admin: false, sees_all: false };
  const p = await desk({ list: () => ({ docs: [], next: 'more', unchecked: 0 }) }, { boot: { me, me_for: 8 } });
  assert.equal(p.all('list').length, 5, 'one look and four more');
  assert.match(p.text(), /Nothing of yours among the newest documents yet/);
  assert.equal(p.has('.zest-dk-check'), false);
  assert.equal(p.offers('Admin'), false);
  assert.ok(p.button('Load more'));
  const q = await desk({ list: () => ({ docs: [], next: null, unchecked: 2 }) }, { boot: { me } });
  assert.match(q.text(), /2 documents could not be checked just now and are not shown/);
  assert.doesNotMatch(q.text(), /No estimates here yet/, 'a gap is never called an empty list');
});

test('"Mine only" and the tabs ask for just that', async () => {
  const p = await desk({}, { boot: { earlier: false } });
  assert.match(p.text(), /No estimates here yet\./);
  const mine = p.$('.zest-dk-check input');
  mine.checked = true;
  p.type(mine, 'on');
  await p.settle();
  assert.equal(p.last('list').mine, '1');
  await p.press('Invoices');
  assert.equal(p.last('list').kind, 'invoice');
  assert.match(p.text(), /No invoices here yet\./);
  assert.equal(p.offers('Earlier'), false, 'only for someone the server shows them to');
});

test('without a billing system nothing is said about one', async () => {
  const p = await desk({ list: () => ({ docs: [row()], next: null }), get: () => doc({ temporary: false }) }, { boot: { billing: { connected: false, name: '' }, temporary: false } });
  assert.doesNotMatch(p.text(), /billing|Books|Waiting/);
  await p.press(p.$('.zest-dk-row'));
  assert.match(p.text(), /Estimate number DESK-E-1222-ABCD/);
  assert.doesNotMatch(p.text(), /billing|Books|Temporary|Waiting for/);
  await p.press('Void');
  assert.match(p.text(), /Void DESK-E-1222-ABCD\? It cannot be undone here\./);
});

test('not set up, signed out, and a start that failed each say so', async () => {
  const p = await desk({}, { boot: { configured: false } });
  assert.match(p.text(), /^The desk is not set up yet\./);
  assert.equal(p.$$('button').length, 0);
  const q = await desk({ boot: (a, n) => (n === 1 ? no('Your session has expired. Reload the page and try again.') : boot()) });
  assert.match(q.text(), /Your session has expired/);
  await q.press('Try again');
  assert.ok(q.button('New estimate'));
});

test('someone turned away reads the server\'s words, or that they are signed out, and nothing they typed is lost', async () => {
  for (const kit of [true, false]) {
    const p = await typed({ save: () => away('The desk is not available for this account.') }, { kit });
    await p.press('Save estimate');
    assert.equal(says(p), 'The desk is not available for this account.');
    assert.equal(p.button('Save estimate').disabled, false);
    assert.equal(p.all('list').length, 1, 'nothing was saved, so nothing is looked for');
    assert.ok(p.store.size, 'and it is kept');
    const q = await typed({ save: () => away('-1') }, { kit });
    await q.press('Save estimate');
    assert.match(says(q), /signed out|sign in|session/i);
  }
});

/* ================================================================== a new document */

test('a new estimate: the total adds up as it is typed, and Save sends what was typed, once', async () => {
  const p = await typed();
  assert.equal(line(p, 0).amount(), '$251.00');
  await p.press('+ Add a line');
  assert.ok(p.at(line(p, 1).name));
  fillLine(p, 1, 'Visit', '1,250.00');
  assert.equal(p.text('.zest-dk-total'), 'Estimate total $1,501.00');
  await p.press('+ Add a line');
  p.type(line(p, 2).name, 'Half typed');
  assert.match(p.text('.zest-dk-total'), /\(a line needs a quantity and a price\)$/);
  await p.press(line(p, 2).box.querySelector('.zest-dk-rm'));
  const b = p.button('Save estimate');
  b.click();
  b.click();
  await p.settle();
  assert.equal(p.all('save').length, 1);
  const s = p.last('save');
  assert.match(s.number, NUMBER);
  assert.equal(s.number[5], 'E');
  assert.deepEqual(JSON.parse(s.lines), [{ name: 'Repair visit', description: '', qty: '2', rate: '125.50' }, { name: 'Visit', description: '', qty: '1', rate: '1,250.00' }]);
  const c = JSON.parse(s.customer);
  assert.equal(c.name, 'Sam');
  assert.equal(c.email, 'sam@example.com');
  assert.deepEqual(Object.keys(c).sort(), ['city', 'company', 'country', 'email', 'fax', 'first', 'last', 'name', 'note', 'phone', 'phone_home', 'phone_work', 'ship_city', 'ship_country', 'ship_state', 'ship_street', 'ship_street2', 'ship_zip', 'state', 'street', 'street2', 'tax_no', 'zip']);
  assert.equal(s.for_uid, '7');
  assert.equal(s.for_seen, '0');
  assert.equal(s.from_old, '', 'always sent: made from nothing older');
  assert.equal(s.terms, 'Due upon completion');
  for (const none of ['id', 'base_version', 'due', 'fb_client', 'from_id', 'from_fb', 'notes_set']) { assert.equal(none in s, false, none); }
  assert.deepEqual(p.toasts, [['Saved as ' + s.number, 'success']]);
  assert.ok(p.$('.zest-dk-acts'), 'the document opens');
  assert.ok(p.at(p.$('.zest-dk-title')));
  assert.equal(p.store.size, 0, 'nothing is kept once it is saved');
});

test('what holds up a save is said, with the cursor there, and nothing is sent', async () => {
  const p = await desk({ save: saved });
  await p.press('New estimate');
  const at = async (words, box) => { await p.press('Save estimate'); assert.match(says(p), words); if (box) { assert.ok(p.at(box)); } };
  await at(/^Type the customer's first or last name, or the company\.$/, p.box('First name'));
  p.type('Company', 'Example Co');
  p.type('Email', 'sam@example');
  await at(/^That email address does not look right/, p.box('Email'));
  p.type('Email', '');
  p.type(p.$('.zest-dk-forsel'), '');
  await at(/^Choose who this is for\.$/, p.$('.zest-dk-forsel'));
  p.type(p.$('.zest-dk-forsel'), '8');
  await at(/^Add at least one line\.$/);
  fillLine(p, 0, 'Visit', '12,50');
  await at(/^Line 1 needs a price/);
  p.type(line(p, 0).rate, '10');
  p.type(line(p, 0).qty, '1,5');
  await at(/^Line 1: the quantity does not look right/);
  assert.equal(p.all('save').length, 0);
  p.type(line(p, 0).qty, '1');
  await p.press('Save estimate');
  assert.equal(JSON.parse(p.last('save').customer).name, 'Example Co', 'a company alone is enough');
  assert.equal(p.last('save').for_uid, '8');
});

test('empty lines leave the screen when Save is pressed, so "Line 2" is the same for everyone', async () => {
  const p = await typed();
  await p.press('+ Add a line');
  await p.press('+ Add a line');
  p.type(line(p, 2).name, 'Visit');
  await p.press('Save estimate');
  assert.equal(says(p), 'Line 2 needs a price, like 125 or 1250.50.');
  assert.equal(p.$$('.zest-dk-line').length, 2);
  assert.equal(line(p, 1).name.value, 'Visit');
});

test('the last line is emptied, never taken away', async () => {
  const p = await typed();
  await p.press('Remove line');
  assert.equal(p.$$('.zest-dk-line').length, 1);
  assert.equal(line(p, 0).name.value + line(p, 0).rate.value + line(p, 0).qty.value, '1');
});

test('a refusal is said in the server\'s words, Save stays open, and the same number goes again', async () => {
  const p = await typed({ save: (a, n) => (n === 1 ? no('Line 1: the price does not look right.') : saved(a)) });
  await p.press('Save estimate');
  assert.equal(says(p), 'Line 1: the price does not look right.');
  assert.equal(p.button('Save estimate').disabled, false);
  await p.press('Save estimate');
  assert.equal(p.all('save')[0].number, p.all('save')[1].number);
});

test('a number that is taken is drawn again', async () => {
  const p = await typed({ save: (a, n) => (n === 1 ? no('It could not be saved. Try again.', 'number_taken') : saved(a)) });
  await p.press('Save estimate');
  await p.press('Save estimate');
  assert.notEqual(p.all('save')[0].number, p.all('save')[1].number);
  assert.match(p.all('save')[1].number, NUMBER);
});

test('a number never reads like an access code', async () => {
  const p = await desk({ save: saved });
  const letters = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789', drawn = ['GATE', 'KEYS', 'R4HW'].join('').split('').map((c) => letters.indexOf(c));
  p.win.crypto.getRandomValues = (b) => { b.fill(255); drawn.splice(0, 4).forEach((v, i) => { b[i] = v; }); return b; };
  await p.press('New estimate');
  p.type('First name', 'Sam');
  fillLine(p, 0, 'Visit', '10');
  await p.press('Save estimate');
  assert.equal(p.last('save').number, 'DESK-E-1222-R4HW');
});

/* ================================================================== an answer that never came */

test('a lost answer: the page looks for its own number among the person\'s own, and opens it', async () => {
  let number = '';
  const p = await typed({ save: (a) => { number = a.number; return lost(); }, list: (a) => ({ docs: a.mine === '1' ? [row({ id: 'd_9', number })] : [], next: null }) });
  await p.press('Save estimate');
  assert.equal(p.all('save').length, 1);
  assert.equal(p.last('list').mine, '1');
  assert.equal(p.last('get').id, 'd_9');
  assert.deepEqual(p.toasts.pop(), ['It was saved as ' + number, 'success']);
  assert.equal(p.store.size, 0);
});

test('not found: Save stays closed; a new document on purpose gets a number of its own', async () => {
  const p = await typed({ save: (a, n) => (n === 1 ? no('It may have been saved as DESK-E-1222-ZZZZ. Look in the list before saving it again.', 'unsure', { number: 'DESK-E-1222-ZZZZ' }) : saved(a)) });
  await p.press('Save estimate');
  assert.match(says(p), /^Not found yet as DESK-E-1222-ZZZZ\./, 'the number the server tried');
  p.button('Save estimate').click();
  await p.settle();
  assert.equal(p.all('save').length, 1, 'never the same press again');
  await p.press('Save it as a new document');
  assert.equal(p.all('save').length, 2);
  assert.notEqual(p.all('save')[1].number, p.all('save')[0].number);
  assert.ok(p.$('.zest-dk-acts'));
});

test('the look fails too: Save stays closed, the list is offered, and what was typed is offered back', async () => {
  const p = await typed({ save: lost, list: (a) => (a.mine === '1' ? lost() : { docs: [], next: null }) });
  await p.press('Save estimate');
  assert.match(says(p), /It may have saved as DESK-E-1222-....?, so it is not saved again from here/);
  await p.press('Look in the list');
  assert.equal(p.has('.zest-dk-confirm'), false, 'nothing is asked: it is kept');
  const n = p.last('save').number;
  await p.press('New estimate');
  assert.match(p.text('.zest-dk-restored'), new RegExp('may already be saved as ' + n));
  assert.equal(p.box('First name').value, 'Sam');
  assert.equal(p.button('Save estimate').disabled, true);
  assert.equal(says(p), 'This may already be saved as ' + n + '; look in the list first.');
});

test('a tab closed while it saved: opened again, the page looks first, and a found one can only be opened', async () => {
  const draft = { v: 1, at: Date.parse('2026-12-22T17:59:00Z'), number: 'DESK-E-1222-ABCD', pressed: true, customer: { first: 'Sam' }, lines: [{ name: 'Visit', qty: '1', rate: '10' }], for_uid: '7' };
  const g = gate();
  const p = await desk({ list: async (a) => { if (a.mine === '1') { await g.wait; } return { docs: a.mine === '1' ? [row({ id: 'd_9' })] : [], next: null }; } }, { storage: { 'zestDeskDraft:7:new-estimate': JSON.stringify(draft) } });
  await p.press('New estimate');
  assert.equal(says(p), 'This may already be saved as DESK-E-1222-ABCD. Looking for it…');
  assert.equal(p.button('Save estimate').disabled, true);
  assert.equal(p.offers('Save it as a new document'), false, 'not while it is looked for');
  g.open();
  await p.settle();
  assert.match(says(p), /^This was already saved as DESK-E-1222-ABCD\. Open it/);
  assert.equal(p.store.size, 0);
  p.type('First name', 'Riley');
  await p.tick(1000);
  assert.equal(p.store.size, 0, 'typing writes no draft back');
  await p.press('Open DESK-E-1222-ABCD');
  assert.equal(p.last('get').id, 'd_9');
});

test('a clear refusal of the first press leaves the draft of the next one as it was', async () => {
  const p = await typed({ save: () => no('Check the address.') });
  await p.press('Save estimate');
  const kept = JSON.parse(p.store.get('zestDeskDraft:7:new-estimate'));
  assert.equal(kept.pressed, false, 'nothing is under that number');
  assert.equal(kept.number, p.last('save').number);
});

test('typing while a save runs writes no draft back once it is saved', async () => {
  const g = gate(), p = await typed({ save: async (a) => { await g.wait; return saved(a); } });
  p.button('Save estimate').click();
  await p.settle();
  p.type('First name', 'Riley');
  g.open();
  await p.settle();
  await p.tick(1000);
  assert.equal(p.store.size, 0);
});

/* ================================================================== leaving, and what is kept */

test('Back with something typed asks first; what was typed is kept and offered back', async () => {
  const p = await typed();
  await p.press('‹ Back');
  assert.match(p.text('.zest-dk-confirm'), /^Leave without saving\?/);
  await p.press('Keep editing');
  assert.equal(p.box('First name').value, 'Sam');
  await p.tick(300);
  await p.press('‹ Back');
  await p.press('Leave');
  assert.ok(p.button('New estimate'));
  await p.press('New estimate');
  assert.equal(p.text('.zest-dk-restored span'), 'Restored what you had typed.');
  assert.equal(p.box('First name').value, 'Sam');
  assert.equal(line(p, 0).amount(), '$251.00');
  await p.press('Discard');
  assert.equal(p.box('First name').value, '');
  assert.equal(p.$('.zest-dk-restored').textContent, '');
});

test('drafts of someone else, old ones and broken ones are dropped at the start', async () => {
  const now = Date.parse('2026-12-22T18:00:00Z'), keep = JSON.stringify({ at: now - 1000 });
  const p = await desk({}, { storage: { 'zestDeskDraft:7:new-estimate': keep, 'zestDeskDraft:8:new-estimate': keep, 'zestDeskDraft:7:doc-1': JSON.stringify({ at: now - 25 * 3600 * 1000 }), 'zestDeskDraft:7:doc-2': '{', 'zestDeskDraft:7:doc-3': '{}', other: 'x' } });
  assert.deepEqual([...p.store.keys()].sort(), ['other', 'zestDeskDraft:7:new-estimate']);
});

test('the browser\'s own question on leaving the page only with something typed', async () => {
  const p = await desk();
  const leave = () => { const e = { type: 'beforeunload', preventDefault() { this.stopped = true; } }; p.win.heard.filter((h) => h[0] === 'beforeunload').forEach((h) => h[1](e)); return !!e.stopped; };
  assert.equal(leave(), false);
  await p.press('New estimate');
  assert.equal(leave(), false);
  p.type('First name', 'Sam');
  assert.equal(leave(), true);
});

/* ================================================================== an edit */

test('an edit sends the id, the version it was made on and only what may change', async () => {
  const p = await desk({ get: () => doc({ version: 4, notes: 'Bring keys', fb_client: '77' }), save: saved, list: () => ({ docs: [row()], next: null }) });
  await p.press(p.$('.zest-dk-row'));
  await p.press('Edit');
  assert.equal(p.text('.zest-dk-title'), 'Edit estimate DESK-E-1222-ABCD');
  p.type('Notes', 'Bring both keys');
  await p.press('Save changes');
  const s = p.last('save');
  assert.equal(s.id, 'd_' + 'a'.repeat(20));
  assert.equal(s.base_version, '4');
  assert.equal(s.notes, 'Bring both keys');
  assert.equal(s.notes_set, 'Bring keys', 'the notes the page itself put in the box');
  assert.equal(s.fb_client, '77');
  for (const none of ['number', 'for_uid', 'for_seen', 'from_old', 'due']) { assert.equal(none in s, false, none); }
});

test('changed by someone else, gone on, or perhaps saved: each is said, and never pressed again blind', async () => {
  for (const [answer, words, open] of [
    [() => no('Someone else changed this document since you opened it.', 'changed'), /^Someone else changed this; open it again/, true],
    [() => no('This document has gone on, so it can no longer be changed here.', 'locked'), /^This document has gone on/, false],
    [lost, /It may have saved\. Open it again to check; what you typed stays on this device\.$/, true],
  ]) {
    const p = await desk({ get: () => doc(), save: answer, list: () => ({ docs: [row()], next: null }) });
    await p.press(p.$('.zest-dk-row'));
    await p.press('Edit');
    p.type('Notes', 'New words');
    await p.press('Save changes');
    assert.match(says(p), words);
    assert.equal(!!p.button('Open it again'), open);
    if (open) {
      await p.press('Open it again');
      assert.ok(p.$('.zest-dk-acts'), 'opened without a question');
      await p.press('Edit');
      assert.equal(p.box('Notes').value, 'New words', 'and offered back');
    }
  }
});

test('a draft over a document changed since says so', async () => {
  const draft = { v: 1, at: Date.parse('2026-12-22T17:59:00Z'), base_version: 1, customer: { first: 'Riley' }, lines: [], notes: 'mine' };
  const p = await desk({ get: () => doc({ version: 2 }), list: () => ({ docs: [row()], next: null }) }, { storage: { ['zestDeskDraft:7:doc-d_' + 'a'.repeat(20)]: JSON.stringify(draft) } });
  await p.press(p.$('.zest-dk-row'));
  await p.press('Edit');
  assert.match(p.text('.zest-dk-restored'), /changed since; check it before saving/);
  assert.equal(p.box('First name').value, 'Riley');
});

/* ================================================================== who it is for */

test('For: the people with initials, starting on the person saving; without initials of their own they choose', async () => {
  const p = await desk({}, { boot: { people: [{ uid: 7, name: 'Alex', initials: 'AX' }, { uid: 9, name: 'Sam <i>', initials: 'SM' }] } });
  await p.press('New estimate');
  const sel = p.$('.zest-dk-forsel');
  assert.deepEqual(sel.options.map((o) => [o.value, o.textContent]), [['', 'Choose…'], ['7', 'Alex (AX)'], ['9', 'Sam <i> (SM)']]);
  assert.equal(sel.value, '7');
  const q = await desk({}, { boot: { me_for: 0 } });
  await q.press('New estimate');
  assert.equal(q.$('.zest-dk-forsel').value, '');
});

test('For on an edit: as made, someone off the list, an administrator\'s choice', async () => {
  const open = async (d, answers = {}) => {
    const p = await desk({ get: () => doc(d), save: saved, list: () => ({ docs: [row()], next: null }), ...answers });
    await p.press(p.$('.zest-dk-row'));
    const line0 = p.text('.zest-dk-for');
    await p.press('Edit');
    return [p, line0];
  };
  let [p, said] = await open({ 'for': null, for_implied: { uid: 8, name: 'Jordan', initials: 'JD', on_list: true }, salesperson: { uid: 8, name: 'Jordan', initials: 'JD', how: 'maker' } });
  assert.equal(said, 'For: Jordan (JD)');
  assert.equal(p.$('.zest-dk-forsel').options[0].textContent, 'As made (by Jordan)');
  await p.press('Save changes');
  assert.equal('for_uid' in p.last('save'), false);

  [p, said] = await open({ 'for': { uid: 9, name: 'Riley', initials: 'RL', on_list: false }, salesperson: null });
  assert.equal(said, 'For: no salesperson yet');
  assert.equal(p.text('.zest-dk-for-gone'), 'Riley is no longer on the list.');
  await p.press('Save changes');
  assert.equal(says(p), 'Choose who this is for.');
  p.type(p.$('.zest-dk-forsel'), '8');
  await p.press('Save changes');
  assert.equal(p.last('save').for_uid, '8');
  assert.equal(p.last('save').for_seen, '0');

  [p, said] = await open({ salesperson: { uid: 8, name: 'Jordan', initials: 'JD', how: 'override' } });
  assert.equal(said, 'For: Jordan (JD), chosen by an administrator');
  assert.equal(p.text('.zest-dk-for-note'), 'Chosen by an administrator.');
  assert.equal(p.$('.zest-dk-forsel').value, '8');
  p.type(p.$('.zest-dk-forsel'), '7');
  await p.press('Save changes');
  assert.equal(p.last('save').for_uid, '7');
  assert.equal(p.last('save').for_seen, '8', 'whom the editor started from');
});

test('a refused For: the list as it is now, back to whom it was for, or the document read again', async () => {
  const p = await typed({ save: (a, n) => (n === 1 ? no('That person cannot be chosen.', 'for_invalid', { people: [{ uid: 8, name: 'Jordan', initials: 'JD' }] }) : saved(a)) });
  await p.press('Save estimate');
  const sel = p.$('.zest-dk-forsel');
  assert.deepEqual(sel.options.map((o) => o.value), ['', '8']);
  assert.ok(p.at(sel));
  assert.equal(p.box('First name').value, 'Sam', 'what was typed stays');

  const edit = async (answer, get = () => doc()) => {
    const q = await desk({ get, save: answer, list: () => ({ docs: [row()], next: null }) });
    await q.press(q.$('.zest-dk-row'));
    await q.press('Edit');
    q.type('Notes', 'kept');
    q.type(q.$('.zest-dk-forsel'), '8');
    await q.press('Save changes');
    return q;
  };
  let q = await edit(() => no('Only someone who may open that estimate can be chosen.', 'for_not_yours'));
  assert.equal(q.$('.zest-dk-forsel').value, '7', 'back to whom it is for, so the rest can be saved');

  let reads = 0;
  q = await edit((a, n) => (n === 1 ? no('Who this is for was changed by someone else. It has been read again.', 'for_changed') : saved(a)),
    () => doc(++reads > 1 ? { salesperson: { uid: 8, name: 'Jordan', initials: 'JD', how: 'for' } } : {}));
  assert.equal(q.$('.zest-dk-forsel').value, '8');
  assert.equal(q.box('Notes').value, 'kept');
  q.type(q.$('.zest-dk-forsel'), '7');
  await q.press('Save changes');
  assert.equal(q.last('save').for_seen, '8');
});

test('the For list is read again as the editor opens, and the choice stays', async () => {
  const p = await desk({ boot: (a, n) => boot(n > 1 ? { people: [{ uid: 7, name: 'Alex', initials: 'AX' }, { uid: 9, name: 'Riley', initials: 'RL' }] } : {}) });
  await p.press('New estimate');
  assert.deepEqual(p.$('.zest-dk-forsel').options.map((o) => o.value), ['', '7', '9']);
  assert.equal(p.$('.zest-dk-forsel').value, '7');
});

test('where nobody has initials, nobody is asked whom a document is for', async () => {
  const none = { people: [], me_for: 0, codes: [] };
  const p = await desk({ boot: () => boot(none), save: saved });
  await p.press('New estimate');
  assert.equal(p.$('.zest-dk-forbox').hidden, true);
  p.type('Last name', 'Example');
  fillLine(p, 0, 'Visit', '10');
  await p.press('Save estimate');
  assert.equal(p.all('save').length, 1);
  for (const field of ['for_uid', 'for_seen']) { assert.equal(field in p.last('save'), false, field); }

  const q = await desk({ boot: (a, n) => boot(n > 1 ? { people: [{ uid: 9, name: 'Riley', initials: 'RL' }], me_for: 0 } : none) });
  await q.press('New estimate');
  assert.equal(q.$('.zest-dk-forbox').hidden, false, 'from the first person with initials on, it is');
});

/* ================================================================== the customer */

const client = (more) => Object.assign({ id: '77', name: 'Sam Example', first: 'Sam', last: 'Example', company: '', email: 'sam@example.com', phone: '', phone_home: '555-0101', phone_work: '', street: '1 First Street', street2: '', city: 'Springfield', state: 'ST', zip: '12345', withheld: false }, more);

test('Find in our books asks only when pressed, and a pick fills in what the books have', async () => {
  const p = await desk({ clients: () => ({ ready: true, clients: [client(), client({ id: '78', name: 'Example Co', company: 'Example Co', email: '', city: '' }), { id: 'not an id!' }, null] }), save: saved });
  await p.press('New estimate');
  await p.press('Find in our books');
  assert.equal(p.text('.zest-dk-find-status'), 'Type a name, company, email or phone first.');
  p.type('Last name', 'Exa');
  p.type('Notes', 'x');
  assert.equal(p.all('clients').length, 0, 'typing asks nothing');
  await p.press('Find in our books');
  assert.deepEqual(p.last('clients'), { do: 'clients', nonce: 'n0nce', first: '', last: 'Exa', company: '', email: '', phone: '' });
  assert.deepEqual(p.texts('.zest-dk-match'), ['Sam Example · sam@example.com · Springfield', 'Example Co']);
  assert.equal(p.text('.zest-dk-match-count'), '2 customers already in our books');
  assert.ok(p.at(p.$('.zest-dk-match')));
  assert.equal(p.button('Find in our books').getAttribute('aria-expanded'), 'true');
  await p.press(p.$('.zest-dk-match'));
  assert.equal(p.box('Last name').value, 'Example');
  assert.equal(p.box('Phone').value, '555-0101', 'with no main phone, the home phone');
  assert.equal(p.box('Home phone').value, '555-0101');
  assert.equal(p.$('.zest-dk-phones').hidden, false, 'a part that holds something opens');
  assert.equal(p.$('.zest-dk-picked').hidden, false);
  assert.ok(p.at(p.button('Not this one')));
  p.type('Email', 'other@example.com');
  assert.match(p.text('.zest-dk-pick-differs'), /^This email differs from the customer picked/);
  p.type('Email', 'SAM@example.com ');
  assert.equal(p.text('.zest-dk-pick-differs'), '');
  fillLine(p, 0, 'Visit', '10');
  await p.press('Save estimate');
  assert.equal(p.last('save').fb_client, '77');
});

test('a pick the server did not keep is said; one it does not know of is not', async () => {
  for (const [kept, told] of [['', true], [null, false]]) {
    const p = await typed({ clients: () => ({ ready: true, clients: [client()] }), save: (a) => ({ ...saved(a), fb_client: kept }) });
    await p.press('Find in our books');
    await p.press(p.$('.zest-dk-match'));
    await p.press('Save estimate');
    assert.equal(p.toasts.some((t) => /was not kept/.test(t[0])), told);
  }
});

test('"Not this one" takes the pick off, and an edit says so to the server', async () => {
  const p = await desk({ get: () => doc({ fb_client: '77' }), save: saved, list: () => ({ docs: [row()], next: null }) });
  await p.press(p.$('.zest-dk-row'));
  await p.press('Edit');
  assert.equal(p.$('.zest-dk-picked').hidden, false);
  await p.press('Not this one');
  assert.equal(p.$('.zest-dk-picked').hidden, true);
  assert.equal(p.box('First name').value, 'Sam', 'what is typed stays');
  await p.press('Save changes');
  assert.equal(p.last('save').fb_client, '');
});

test('books that are not ready are left alone for a minute; no access is said plainly', async () => {
  const p = await typed({ clients: (a, n) => (n === 1 ? { ready: false, clients: [] } : { ready: true, clients: [] }) });
  await p.press('Find in our books');
  assert.equal(p.text('.zest-dk-find-status'), 'Our books are not ready yet. Try again in a minute.');
  await p.press('Find in our books');
  assert.equal(p.all('clients').length, 1);
  await p.tick(61000);
  await p.press('Find in our books');
  assert.equal(p.all('clients').length, 2);
  assert.equal(p.text('.zest-dk-find-status'), 'No customer in our books matches what is typed.');
  const q = await typed({ clients: () => ({ ready: true, clients: [], allowed: false }) });
  await q.press('Find in our books');
  assert.equal(q.text('.zest-dk-find-status'), 'Finding customers in our books needs Estimates access.');
  const r = await typed({ clients: () => no('Something broke inside.') });
  await r.press('Find in our books');
  assert.equal(r.text('.zest-dk-find-status'), 'Our books could not be searched just now. Try again.');
});

test('Escape closes the matches; an answer that comes after another customer was filled in is not drawn', async () => {
  const p = await typed({ clients: () => ({ ready: true, clients: [client()] }) });
  await p.press('Find in our books');
  p.key(p.$('.zest-dk-match'), 'Escape');
  assert.equal(p.$('.zest-dk-matches').hidden, true);
  assert.ok(p.at(p.button('Find in our books')));
  const g = gate();
  const q = await typed({ clients: async () => { await g.wait; return { ready: true, clients: [client()] }; }, prefill: () => ({ customer: { first: 'Casey' }, lines: [{ name: 'Visit', qty: '1', rate: '10' }], notes: '', terms: '', reference: '', from_fb: '1001', for_uid: 8 }) });
  q.button('Find in our books').click();
  await q.settle();
  q.type('Start from estimate number', '#1001');
  await q.press('Fill in');
  await q.press('Replace');
  g.open();
  await q.settle();
  assert.equal(q.has('.zest-dk-match'), false);
  assert.equal(q.box('First name').value, 'Casey');
});

test('the shipping address: unticked it is not sent, a stored one says it will go, and ticked again it is all back', async () => {
  const c = Object.assign({}, doc().doc.customer, { ship_street: '2 Second Street', ship_city: 'Northtown', phone_work: '555-0102' });
  const p = await desk({ get: () => doc({ customer: c }), save: saved, list: () => ({ docs: [row()], next: null }) });
  await p.press(p.$('.zest-dk-row'));
  await p.press('Edit');
  const on = p.$('.zest-dk-shipon'), box = p.$('.zest-dk-shipbox');
  assert.equal(on.checked, true);
  assert.equal(p.$('.zest-dk-custmore').hidden, false, 'what holds something is open');
  await p.press('More phones');
  assert.ok(p.button('More phones (1)'), 'closed, it says how many are filled');
  on.checked = false;
  p.type(on, 'on');
  assert.equal(box.hidden, true);
  assert.equal(p.text('.zest-dk-ship-gone'), 'The shipping address will be removed when you save.');
  await p.tick(300);
  assert.equal(JSON.parse([...p.store.values()][0]).customer.ship_city, 'Northtown', 'the draft keeps it');
  await p.press('Save changes');
  const sent = JSON.parse(p.last('save').customer);
  assert.equal(sent.ship_street + sent.ship_city, '');
  assert.equal(sent.phone_work, '555-0102');
});

/* ================================================================== the reference, the due date, the prices */

test('the reference follows the postal code and the product until it is typed in', async () => {
  const p = await typed();
  p.type('ZIP', '12345');
  assert.equal(p.box('Reference').value, '12345-RP');
  p.type(line(p, 0).name, 'Yearly visit');
  assert.equal(p.box('Reference').value, '12345-SV');
  p.type('Reference', 'My own');
  p.type('ZIP', '54321');
  assert.equal(p.box('Reference').value, 'My own');
  const q = await typed({}, { boot: { reference: { write: '', sep: '-', words: [] } } });
  q.type('ZIP', '12345');
  assert.equal(q.box('Reference').value, '', 'a business that writes none');
});

test('a reference the server will not take is said at the box, and typing clears it', async () => {
  const p = await typed({ save: () => no('Use another reference, like 12345-RP.', 'reference_invalid') });
  await p.press('Save estimate');
  assert.equal(p.text('.zest-dk-ref-error'), 'Use another reference, like 12345-RP.');
  assert.ok(p.at(p.box('Reference')));
  assert.equal(says(p), 'Check the reference.');
  p.type('Reference', 'X');
  assert.equal(p.text('.zest-dk-ref-error'), '');
});

test('a business with terms of its own: those give way to a due date, and come back without it', async () => {
  const p = await desk({}, { boot: { terms_default: ' Net 10 days ' } });
  await p.press('Invoices');
  await p.press('New invoice');
  const due = p.box('Due date'), terms = p.box('Terms');
  p.type(due, '2027-01-05');
  assert.equal(terms.value, 'Due by January 5, 2027');
  p.type(due, '');
  assert.equal(terms.value.trim(), 'Net 10 days');
  p.type(terms, 'Due upon completion');
  p.type(due, '2027-01-05');
  assert.equal(terms.value, 'Due by January 5, 2027', 'the app\'s own usual terms are nobody\'s words either');
});

test('an invoice\'s terms follow its due date while nobody typed them', async () => {
  const p = await desk({ save: saved });
  await p.press('Invoices');
  await p.press('New invoice');
  const due = p.box('Due date'), terms = p.box('Terms');
  assert.equal(due.min + ' ' + due.max, '2026-12-22 2027-12-22');
  p.type(due, '2027-01-05');
  assert.equal(terms.value, 'Due by January 5, 2027');
  p.type(due, '2027-01-06');
  assert.equal(terms.value, 'Due by January 6, 2027');
  p.type(due, '');
  assert.equal(terms.value, 'Due upon completion');
  p.type(terms, 'Half now');
  p.type(due, '2028-01-05');
  assert.equal(terms.value, 'Half now');
  p.type('First name', 'Sam');
  fillLine(p, 0, 'Visit', '10');
  await p.press('Save invoice');
  assert.equal(says(p), 'The due date must be on or after the invoice date, and within a year.');
  assert.ok(p.at(due));
  due.validity = { badInput: true };
  await p.press('Save invoice');
  assert.equal(says(p), 'Type a full, real due date, or leave it empty.');
  due.validity = {};
  p.type(due, '2027-01-05');
  await p.press('Save invoice');
  assert.equal(p.last('save').due, '2027-01-05');
  assert.match(p.last('save').number, /^DESK-I-1222-/);
});

const PRICES = { guide: { version: 'A 1' }, book: { version: 'B 2' }, items: [{ item: 'Desk lamp', desc: 'New desk lamp', words: '', group: 'Lamps', price_cents: 30000, hint: 'each' }, { item: 'Lamp by the hour', desc: '[Color] base', words: '', group: '', price_cents: null, hint: '$10 per hour' }] };

test('the price search: arrows, Enter, Escape, and a pick fills the line', async () => {
  const p = await desk({ prices: () => PRICES, save: saved });
  await p.press('New estimate');
  assert.equal(p.text('.zest-dk-pricesrc'), 'Prices from the catalog and the price book B 2. You can type over any of them.');
  const l = line(p, 0);
  assert.equal(l.name.getAttribute('role'), 'combobox');
  p.type(l.name, 'lamp');
  assert.deepEqual(p.texts('.zest-dk-sugg-opt'), ['Lamp by the hour$10 per hour[Color] base', 'Desk lamp$300.00 · each · LampsNew desk lamp']);
  p.key(l.name, 'ArrowDown');
  p.key(l.name, 'ArrowUp');
  assert.equal(p.$$('.zest-dk-sugg-opt')[1].getAttribute('aria-selected'), 'true', 'round the end');
  const enter = p.key(l.name, 'Enter');
  assert.equal(enter.defaultPrevented, true);
  assert.deepEqual([l.name.value, l.desc.value, l.rate.value, l.amount()], ['Desk lamp', 'New desk lamp', '300.00', '$300.00']);
  assert.equal(p.$('.zest-dk-sugg').hidden, true);
  p.type(l.name, 'lamp by');
  p.key(l.name, 'Escape');
  assert.equal(p.$('.zest-dk-sugg').hidden, true);
  p.type(l.name, 'lamp by');
  p.$('.zest-dk-sugg-opt').click();
  assert.deepEqual([l.desc.value, l.rate.value], ['', ''], 'words to fill in, and a price that is a range, are left empty');
  assert.equal(p.text('.zest-dk-deschint'), 'Describe: [Color] base');
  assert.equal(p.text('.zest-dk-pricehint'), '$10 per hour');
  p.type(l.name, 'Something else');
  assert.equal(p.text('.zest-dk-deschint') + p.text('.zest-dk-pricehint'), '');
  assert.equal(p.all('prices').length, 1, 'asked for once');
});

test('no price list: the editor works without one', async () => {
  const p = await typed({ prices: () => no('No prices.') });
  assert.equal(p.$('.zest-dk-pricesrc').hidden, true);
  assert.equal(line(p, 0).name.getAttribute('role'), null);
  await p.press('Save estimate');
  assert.equal(p.all('save').length, 1);
});

test('somebody\'s initials in a line are pointed out, and never hold up Save', async () => {
  const p = await typed();
  p.type(line(p, 0).name, 'Repair visit (jd) (HOA)');
  p.type(line(p, 0).desc, 'with (SM)');
  assert.equal(p.$$('.zest-dk-codewarn-line').length, 2);
  assert.match(p.text('.zest-dk-codewarn'), /^\(JD\) is the salesperson code of Jordan\..*\(SM\) is a salesperson code\./);
  await p.press('Save estimate');
  assert.equal(JSON.parse(p.last('save').lines)[0].name, 'Repair visit (jd) (HOA)');
});

/* ================================================================== starting from another document */

const PREFILL = { customer: { first: 'Casey', last: 'Example', zip: '54321' }, lines: [{ name: 'Yearly visit', description: '', qty: '1', rate: '100.00' }], notes: 'Their notes', terms: 'Net 10', reference: 'OLD-1', from_fb: '1001', from_old: '555', for_uid: 8 };

test('Start from an estimate fills the form, after asking when something is typed', async () => {
  const p = await desk({ prefill: () => PREFILL, save: saved });
  await p.press('New estimate');
  await p.press('Fill in');
  assert.equal(p.text('.zest-dk-prefill .zest-dk-status'), 'Type the estimate number first.');
  p.type('Start from estimate number', ' #1001 ');
  assert.equal(p.store.size, 0);
  await p.press('Fill in');
  assert.equal(p.last('prefill').fb_number, '1001');
  assert.equal(p.has('.zest-dk-confirm'), false, 'nothing typed: nothing asked');
  assert.equal(p.box('Last name').value, 'Example');
  assert.equal(p.box('Reference').value, 'OLD-1', 'the reference it has is kept');
  assert.equal(p.$('.zest-dk-forsel').value, '8');
  assert.match(p.text('.zest-dk-prefill'), /Filled in from estimate #1001\. Check it before saving\./);
  await p.press('Fill in');
  assert.match(p.text('.zest-dk-prefill .zest-dk-confirm'), /^Replace what is typed with estimate #1001\?/);
  await p.press('Cancel');
  await p.press('Save estimate');
  const s = p.last('save');
  assert.deepEqual([s.from_fb, s.from_old, s.notes_set, s.terms], ['1001', '555', 'Their notes', 'Net 10']);
});

test('an estimate that is not in the app: its words, and what was typed stays', async () => {
  const p = await typed({ prefill: () => no('No estimate with that number is in the app.') });
  p.type('Start from estimate number', '9');
  await p.press('Fill in');
  await p.press('Replace');
  assert.match(p.text('.zest-dk-prefill'), /No estimate with that number is in the app\./);
  assert.equal(p.box('First name').value, 'Sam');
});

test('Make invoice from this: the estimate\'s customer, lines and salesperson, and where it came from', async () => {
  const p = await desk({ get: () => doc(), save: saved, list: () => ({ docs: [row()], next: null }) });
  await p.press(p.$('.zest-dk-row'));
  await p.press('Make invoice from this');
  assert.equal(p.text('.zest-dk-from'), 'From estimate DESK-E-1222-ABCD');
  assert.equal(p.box('Due date').value, '');
  await p.press('Save invoice');
  const s = p.last('save');
  assert.equal(s.kind, 'invoice');
  assert.equal(s.from_id, 'd_' + 'a'.repeat(20));
  assert.equal(s.for_uid, '7');
  assert.equal(s.from_old, '');
  assert.equal(JSON.parse(s.lines)[0].rate, '125.50');
});

test('a kept invoice from an estimate whose salesperson changed since starts on the new one, and says so', async () => {
  let who = { uid: 7, name: 'Alex', initials: 'AX', how: 'for' };
  const p = await desk({ get: () => doc({ salesperson: who }), list: () => ({ docs: [row()], next: null }) });
  await p.press(p.$('.zest-dk-row'));
  await p.press('Make invoice from this');
  p.type('Notes', 'mine');
  await p.tick(300);
  await p.press('‹ Back');
  await p.press('Leave');
  who = { uid: 8, name: 'Jordan', initials: 'JD', how: 'override' };
  await p.press('Estimates');
  await p.press(p.$('.zest-dk-row'));
  await p.press('Make invoice from this');
  assert.equal(p.box('Notes').value, 'mine');
  assert.equal(p.$('.zest-dk-forsel').value, '8');
  assert.match(p.text('.zest-dk-restored'), /Who this is for was changed since your draft: now Jordan \(JD\)\./);
});

/* ================================================================== the deposit limit in the editor */

const FOUND = (more = {}) => ({ findings: [Object.assign({ where: 'Line 1', words: 'half up front', why: '50% is over the 10% limit', sure: true, fixable: true }, more)], blocking: more.sure === false ? 0 : 1, limit: '$25.10' });

test('Fix the deposit wording puts the server\'s words into the form and says what was changed; nothing is saved', async () => {
  const p = await desk({ get: () => doc({}, { deposit: FOUND() }), list: () => ({ docs: [row()], next: null }), save: saved,
    dep_fix: () => ({ changed: true, notes: 'Deposit due', terms: 'Net 10', lines: [{ i: 0, name: 'Repair', description: 'no deposit' }], removed: ['half up front'], wrote: 'Deposit: $25.10', after: null }) });
  await p.press(p.$('.zest-dk-row'));
  assert.match(p.text('.zest-dk-dep'), /^This estimate asks for a deposit over the limit, which is \$25\.10 for this price\.It can't be emailed until this is changed\.Line 1: "half up front" \(50% is over the 10% limit\)$/);
  await p.press('Edit');
  await p.press('Fix the deposit wording');
  const f = p.last('dep_fix');
  assert.equal(JSON.parse(f.lines)[0].name, 'Repair visit');
  assert.equal(JSON.parse(f.customer).name, 'Sam Example');
  assert.equal(line(p, 0).name.value, 'Repair');
  assert.equal(p.box('Notes').value, 'Deposit due');
  assert.equal(p.text('.zest-dk-dephost'), 'The deposit wording was changed to stay within the limit.Taken out: "half up front"It now reads: "Deposit: $25.10"');
  assert.equal(p.all('save').length, 0);
  await p.press('Save changes');
  assert.equal(p.last('save').notes_set, 'Deposit due', 'the page set them, nobody typed them');
});

test('nothing the server can fix: its words, and the panel as it reads now', async () => {
  const p = await desk({ get: () => doc({}, { deposit: FOUND() }), list: () => ({ docs: [row()], next: null }), dep_fix: () => ({ changed: false, notes: '', terms: '', lines: [], removed: [], wrote: '', after: FOUND({ fixable: false }), message: 'Change it by hand.' }) });
  await p.press(p.$('.zest-dk-row'));
  await p.press('Edit');
  await p.press('Fix the deposit wording');
  assert.match(p.text('.zest-dk-dephost'), /Change it by hand\./);
  assert.equal(p.offers('Fix the deposit wording'), false);
});

/* ================================================================== a business that writes a decimal comma */

const COMMA = { zdzData: { locale: 'de-DE', currencySign: '€', l10n: { country: 'DE', decimal: ',', thousands: '.', hour12: false } } };
const boxes = (p, i) => { const l = line(p, i); return [l.qty.value, l.rate.value, l.amount()]; };

test('a decimal comma: typed the business\'s way, added up to the cent, and sent as typed', async () => {
  const p = await typed({}, COMMA);
  assert.equal(line(p, 0).rate.getAttribute('placeholder'), '0,00');
  assert.equal(line(p, 0).amount(), '€251,00', '125.50 is no thousands: it is still 125,50');
  fillLine(p, 0, 'Repair visit', '1.234,50', '1,5');
  assert.equal(line(p, 0).amount(), '€1.851,75');
  await p.press('+ Add a line');
  fillLine(p, 1, 'Visit', '1 000,5');
  await p.press('+ Add a line');
  fillLine(p, 2, 'Parts', '1.250');
  assert.equal(p.text('.zest-dk-total'), 'Estimate total €4.102,25');
  await p.press('Save estimate');
  assert.deepEqual(JSON.parse(p.last('save').lines).map((l) => [l.qty, l.rate]), [['1,5', '1.234,50'], ['1', '1 000,5'], ['1', '1.250']], 'the server reads them by the same rules');
});

test('a decimal comma: what could be read in two ways is held up, with an example of the business\'s own', async () => {
  const p = await typed({}, COMMA), l = line(p, 0);
  const held = async (words) => { await p.press('Save estimate'); assert.equal(says(p), words); assert.equal(l.amount(), '·', 'and the live total does not guess either'); };
  for (const rate of ['1,234', '1,234.50', '1.234.50', '12,5,0', 'x']) { p.type(l.rate, rate); await held('Line 1 needs a price. Type it like 1.234,50.'); }
  p.type(l.rate, '1.234,50');
  for (const qty of ['1.000', '1 000', '1.234,5', '1,5,5']) { p.type(l.qty, qty); await held('Line 1: the quantity does not look right. Type it like 1,5.'); }
  assert.equal(p.all('save').length, 0);
  p.type(l.qty, '1000');
  assert.equal(l.amount(), '€1.234.500,00');
});

test('an apostrophe between thousands: read where the business writes one, and nowhere else', async () => {
  const p = await typed({}, { zdzData: { locale: 'de-CH', currencySign: 'CHF ', l10n: { country: 'CH', decimal: '.', thousands: '\u2019', hour12: false } } }), l = line(p, 0);
  p.type(l.rate, "1'234.50");
  assert.match(l.amount(), /^CHF 2.469\.00$/);
  p.type(l.rate, '12,50');
  await p.press('Save estimate');
  assert.equal(says(p), 'Line 1 needs a price. Type it like 1\u2019234.50.');
  const us = await typed();
  us.type(line(us, 0).rate, "1'234.50");
  await us.press('Save estimate');
  assert.equal(says(us), 'Line 1 needs a price, like 125 or 1250.50.');
});

test('a decimal comma: a price the page fills in, and the lines of an older document, stand there in the business\'s way', async () => {
  let p = await desk({ prices: () => PRICES, save: saved }, COMMA);
  await p.press('New estimate');
  p.type(line(p, 0).name, 'desk lamp');
  p.$('.zest-dk-sugg-opt').click();
  assert.deepEqual(boxes(p, 0), ['1', '300,00', '€300,00']);

  const old = { name: 'Repair visit', description: '', qty: '1.5', rate: '1234.56', amount: '1851.84' };
  p = await desk({ get: () => doc({ lines: [old] }), save: saved, list: () => ({ docs: [row()], next: null }) }, COMMA);
  await p.press(p.$('.zest-dk-row'));
  await p.press('Edit');
  assert.deepEqual(boxes(p, 0), ['1,5', '1234,56', '€1.851,84']);
  await p.press('Save changes');
  assert.deepEqual(JSON.parse(p.last('save').lines).map((l) => [l.qty, l.rate]), [['1,5', '1234,56']]);

  p = await desk({ get: () => doc({ lines: [old] }), save: saved, list: () => ({ docs: [row()], next: null }) }, COMMA);
  await p.press(p.$('.zest-dk-row'));
  await p.press('Make invoice from this');
  assert.deepEqual(boxes(p, 0), ['1,5', '1234,56', '€1.851,84']);

  p = await desk({ prefill: () => ({ ...PREFILL, lines: [{ name: 'Yearly visit', description: '', qty: '2.25', rate: '100.05' }] }), save: saved }, COMMA);
  await p.press('New estimate');
  p.type('Start from estimate number', '1001');
  await p.press('Fill in');
  assert.deepEqual(boxes(p, 0), ['2,25', '100,05', '€225,11']);
});

test('a decimal comma: what was typed and not saved comes back as it was typed', async () => {
  const p = await typed({}, COMMA);
  fillLine(p, 0, 'Repair visit', '1.250', '1,5');
  await p.tick(2000);
  assert.ok(p.store.size > 0);
  const q = await desk({ save: saved }, { ...COMMA, storage: Object.fromEntries(p.store) });
  await q.press('New estimate');
  assert.deepEqual(boxes(q, 0), ['1,5', '1.250', '€1.875,00'], 'a draft holds what the person typed, never a stored figure');
});

test('without the kit the desk still lists, edits and saves', async () => {
  const p = await typed({ list: () => ({ docs: [row()], next: null }) }, { kit: false });
  assert.equal(p.text('.zest-dk-total'), 'Estimate total $251.00');
  await p.press('Save estimate');
  assert.equal(p.all('save').length, 1);
  assert.match(p.text('.zest-dk-plain'), /Repair visit/);
});
