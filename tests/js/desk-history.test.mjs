/*
 * The Document desk's screens about the sealed history of the billing system: the Admin panel's part (assets/js/desk-history.js:
 * its switch, what it says, the look-up of a number), the Earlier tab's rows and documents that come from it, and the question
 * before a second invoice of one estimate (assets/js/desk.js).
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { desk, doc, admin, no, lost, gate } from './support/desk-page.mjs';

const words = { modes: [['off', 'Off'], ['on', 'On'], ['paused', 'Paused']], ask: 'First check your own copies of the key.', code: 'Check code', go: 'Check and turn on', on: 'The history is on.', on_again: 'The history is on again.', off_ask: 'Turn it off?', off_yes: 'Turn off',
  again: 'Check everything again', again_ask: 'Compare every document again?', resend: 'Open and send again estimates made in Example Books itself', resend_about: 'For the office.', resend_on: 'Allowed', resend_off: 'Not allowed', allow: 'Allow', forbid: 'Do not allow',
  look: 'Look up a number of Example Books', kinds: [['estimate', 'Estimate'], ['invoice', 'Invoice']], look_go: 'Look up', summary: 'Only a summary is kept: no lines.' };
const off = (more) => Object.assign({ mode: 'off', ever: false, need_code: true, good: false, title: 'History of Example Books', about: 'A sealed copy.', say: 'Off: nothing is copied.', notes: [], table: null, small: [], resend: false, words }, more);
const on = (more) => off(Object.assign({ mode: 'on', ever: true, need_code: false, good: true, say: 'On: every estimate and invoice is copied.',
  table: { heads: ['On this site', 'In the store'], rows: [['Invoices', '12', '12'], ['Estimates', '1,204', '1,203'], ['Set aside', '0', '']] } }, more));
async function panel(history, handlers = {}) { const p = await desk({ admin: () => admin({ history }), ...handlers }); await p.press('Admin'); return p.tick(1); }
const mode = (p, words0) => p.$('.zest-dk-hist-seg').children.find((b) => b.textContent === words0);

test('without a history in the answer there is no such part', async () => {
  const p = await panel(null);
  assert.ok(!p.has('.zest-dk-hist'));
  assert.ok(p.has('.zest-dk-admin h3'));
});

test('off: the switch alone; on asks for the code, sends what was typed, and says why not', async () => {
  let n = 0;
  const p = await panel(off(), { admin_set: (a) => { n++; return a.history_code === 'B37F-20C0-CBC7' ? admin({ history: on() }) : no('That is not the code of this site\'s key.', 'history_wrong'); } });
  assert.equal(p.text('.zest-dk-hist .zest-dk-switch-state'), 'Off: nothing is copied.');
  assert.ok(!p.has('.zest-dk-hist-table') && !p.has('.zest-dk-hist-look') && !p.has('.zest-dk-hist-resend') && !p.has('.zest-dk-hist-again'));
  assert.ok(mode(p, 'Paused').disabled, 'nothing to pause');
  await p.press(mode(p, 'On'));
  assert.equal(n, 0, 'nothing was sent yet');
  assert.match(p.text('.zest-dk-hist-code'), /^First check your own copies/);
  assert.ok(p.at(p.box('Check code')));
  p.type('Check code', 'AAAA');
  await p.press('Check and turn on');
  assert.deepEqual([p.last('admin_set').history, p.last('admin_set').history_code], ['on', 'AAAA']);
  assert.match(p.text('.zest-dk-hist-code'), /That is not the code/);
  p.type('Check code', 'B37F-20C0-CBC7');
  p.key('Check code', 'Enter');
  await p.settle();
  assert.equal(p.text('.zest-dk-hist .zest-dk-switch-state'), 'On: every estimate and invoice is copied.');
  assert.deepEqual(p.toasts, [['The history is on.', 'success']]);
});

test('on: what it says, what is here and there; a question before off and before everything again', async () => {
  const p = await panel(on({ good: false, say: 'On, but not up to date.', notes: ['Waiting: the store did not answer. <b>'], small: ['Small print.'] }), { admin_set: (a) => admin({ history: a.history === 'off' ? off({ ever: true }) : on() }) });
  assert.match(p.$('.zest-dk-hist .zest-dk-switch-state').className, /is-off/, 'not said in green');
  assert.deepEqual(p.texts('.zest-dk-hist-note'), ['Waiting: the store did not answer. <b>'], 'text, never HTML');
  assert.deepEqual(p.texts('.zest-dk-hist-table tr'), ['On this siteIn the store', 'Invoices1212', 'Estimates1,2041,203', 'Set aside0']);
  await p.press('Check everything again');
  assert.equal(p.all('admin_set').length, 0);
  await p.press(p.$('.zest-dk-hist .zest-dk-confirm .zdz-btn--primary'));
  assert.equal(p.last('admin_set').history, 'again');
  await p.press(mode(p, 'Off'));
  assert.equal(p.all('admin_set').length, 1);
  await p.press('Cancel');
  await p.press(mode(p, 'Off'));
  await p.press('Turn off');
  assert.equal(p.last('admin_set').history, 'off');
});

test('paused and on again go at once, unless the key has changed meanwhile', async () => {
  let need = false;
  const p = await panel(on(), { admin_set: (a) => (a.history === 'paused' ? admin({ history: on({ mode: 'paused', say: 'Paused.', good: false }) }) : (need && !a.history_code ? no('First check your own copies.', 'history_need_code') : admin({ history: on() }))) });
  await p.press(mode(p, 'Paused'));
  assert.equal(p.text('.zest-dk-hist .zest-dk-switch-state'), 'Paused.');
  await p.press(mode(p, 'On'));
  assert.equal(p.last('admin_set').history_code, undefined);
  await p.press(mode(p, 'Paused'));
  need = true;
  await p.press(mode(p, 'On'));
  assert.ok(p.has('.zest-dk-hist-code'), 'then the code is asked for');
});

test('an answer that never came: the button stays closed and the panel is read again', async () => {
  const p = await panel(on(), { admin_set: () => lost() });
  await p.press(mode(p, 'Paused'));
  assert.ok(mode(p, 'Paused').disabled);
  const n = p.all('admin').length;
  await p.tick(2500);
  assert.equal(p.all('admin').length, n + 1);
});

test('sending again estimates made there: allowed or not, one press', async () => {
  const p = await panel(on(), { admin_set: (a) => admin({ history: on({ resend: a.history_resend === 'on' }) }) });
  assert.match(p.text('.zest-dk-hist'), /made in Example Books itselfNot allowedFor the office\./);
  await p.press('Allow');
  assert.equal(p.last('admin_set').history_resend, 'on');
  await p.press('Do not allow');
  assert.equal(p.last('admin_set').history_resend, 'off');
});

test('a number is looked up; two with one number are chosen from; a summary has no paper', async () => {
  const found = (more, rest) => Object.assign({ found: Object.assign({ kind: 'estimate', number: '0016', say: 'From the sealed copy.', customer: 'Sam Example', issued: '2026-02-01', total: '100.00', summary: false, currency: '' }, more) }, rest);
  const p = await panel(on(), { history_get: (a) => (a.number === '77' ? no('There is no estimate #77 in the copy that you can open.', 'not_found')
    : (a.kind === 'invoice' ? found({ kind: 'invoice', summary: true, currency: 'EUR' }) : (a.fb_id ? found({}, { paper: doc().paper }) : { say: '2 documents have this number. Choose one.', pick: [{ fb_id: '501', number: '0016', name: 'Sam Example', issued: '2026-02-01', total: '100.00' }, { fb_id: '502', number: '16', name: 'Riley <i>', issued: '', total: '5.00' }] }))) });
  const look = 'Look up a number of Example Books';
  await p.press('Look up');
  assert.equal(p.all('history_get').length, 0, 'nothing typed: nothing asked');
  p.type(look, ' 16 ');
  await p.press('Look up');
  assert.deepEqual([p.last('history_get').kind, p.last('history_get').number], ['estimate', '16']);
  assert.deepEqual(p.texts('.zest-dk-hist-pick'), ['0016 · Sam Example · 02/01/2026 · $100.00', '16 · Riley <i> · $5.00']);
  p.type(look, '999');   // typed over meanwhile
  await p.press(p.$('.zest-dk-hist-pick'));
  assert.deepEqual([p.last('history_get').number, p.last('history_get').fb_id], ['16', '501'], 'what was looked up, not what is in the box by now');
  assert.match(p.text('.zest-dk-hist-found'), /^From the sealed copy\..*Repair visit/);
  assert.ok(!p.$('.zest-dk-hist-found').querySelectorAll('button').some((b) => /mail|pay/i.test(b.textContent)), 'to read only');
  await p.press(p.$('.zest-dk-hist-look').querySelectorAll('button').find((b) => b.textContent === 'Invoice'));
  await p.press('Look up');
  assert.match(p.text('.zest-dk-hist-found'), /Only a summary is kept: no lines\..*Sam Example · 02\/01\/2026 · \$100\.00 EUR/);
  await p.press(p.$('.zest-dk-hist-look').querySelectorAll('button').find((b) => b.textContent === 'Estimate'));
  p.type(look, '77');
  p.key(look, 'Enter');
  await p.settle();
  assert.match(p.text('.zest-dk-hist-look'), /There is no estimate #77/);
  assert.equal(p.text('.zest-dk-hist-found'), '');
});

test('what is being typed outlives a panel drawn again', async () => {
  const g = gate();
  const p = await panel(off({ ever: true }), { admin_run: async () => { await g.wait; return admin({ history: off({ ever: true }), ran: {} }); } });
  const run = p.press('Run now');
  p.type('Look up a number of Example Books', '10');
  await p.press(mode(p, 'On'));
  const code = p.type('Check code', 'B37F');
  code.focus();
  code.setSelectionRange(2, 2);
  g.open();
  await run;
  await p.settle();
  assert.equal(p.box('Check code').value, 'B37F');
  assert.ok(p.at(p.box('Check code')));
  assert.equal(p.box('Check code').selectionStart, 2);
  assert.equal(p.box('Look up a number of Example Books').value, '10');
});

/* ================================================================== the Earlier tab */

const row = (n, more) => Object.assign({ kind: 'estimate', fb_id: String(n), number: String(n), customer: 'Sam Example', sp: '', area: '', item: '', status: 'sent', fb_word: 'sent', open: true, fb_only: true, issued: '2026-11-02', total: '100.00', desk: null }, more);

test('an estimate made there opens when the history has it whole', async () => {
  const p = await desk({ old_list: () => ({ allowed: true, kind: 'estimate', q: '', rows: [row(501, { in_copy: true }), row(502), row(503, { in_copy: true, status: '', fb_word: '' })], more: false, capped: false, as_of: '', desk_known: true }),
    old_get: () => ({ old: { kind: 'estimate', fb_id: '501', number: '501', status: 'sent', fb_word: 'sent', source: 'history', as_of: '2026-12-22T12:00:00Z', email: 'sam@example.com', total: '100.00', can_resend: false, resend_no: 'The billing system has tax or a discount on this estimate.', can_new: false }, desk: null, doc: {}, paper: doc().paper }) });
  await p.press('Earlier');
  const rows = p.$$('.zest-dk-old-row');
  assert.deepEqual(rows.map((r) => r.tagName), ['BUTTON', 'DIV', 'BUTTON']);
  assert.match(rows[0].textContent, /Made in Example Books(?!: no lines)/);
  assert.match(rows[1].textContent, /Made in Example Books: no lines here/);
  assert.equal(rows[2].querySelectorAll('.zest-dk-chip').length, 1, 'a status that is not known has no chip, never an empty one');
  await p.press(rows[0]);
  assert.match(p.text('.zest-dk-old-note'), /^Estimate #501, made in Example Books\. This is its sealed copy, as of Dec 22 at .*, to read\.$/);
  assert.match(p.text('.zest-dk-old-why'), /tax or a discount/);
  assert.ok(!p.has('.zest-dk-old-resend'));
});

/* ================================================================== a second invoice */

const has = { number: 'INV-7', key: '501:INV-7' };
async function made(get, handlers = {}) {
  const p = await desk({ list: () => ({ docs: [doc().doc], next: null, unchecked: 0 }), get: () => get, ...handlers });
  await p.press(p.$('.zest-dk-row'));
  return p;
}

test('"Make invoice from this" asks first when there is one already, and sends the yes with Save', async () => {
  const p = await made(doc({ fb_invoice: has }), { save: () => ({ id: 'd_' + 'b'.repeat(20), number: 'DESK-I-1222-ABCD' }) });
  await p.press('Make invoice from this');
  assert.match(p.text('.zest-dk-confirm'), /^Example Books already has invoice #INV-7 for this estimate\. Make a second one\?/);
  await p.press('Cancel');
  assert.ok(!p.has('.zest-dk-form'));
  await p.press('Make invoice from this');
  await p.press('Make a second invoice');
  assert.ok(p.has('.zest-dk-form'));
  await p.press(p.$('.zest-dk-save'));
  assert.equal(p.last('save').second_invoice, '501:INV-7');
});

test('one that was made since is asked about at Save; the yes names that very invoice', async () => {
  const p = await made(doc(), { save: (a) => (a.second_invoice === has.key ? { id: 'd_' + 'b'.repeat(20), number: 'DESK-I-1222-ABCD' } : no('The billing system already has invoice #INV-7.', 'invoiced', { fb_invoice: has })) });
  await p.press('Make invoice from this');
  await p.press(p.$('.zest-dk-save'));
  assert.equal(p.last('save').second_invoice, undefined);
  assert.match(p.text('.zest-dk-foot'), /already has invoice #INV-7 for this estimate\. Make a second one\?/);
  await p.press('Make a second invoice');
  await p.tick(5);
  assert.equal(p.all('save').length, 2);
  assert.equal(p.last('save').second_invoice, has.key);
  assert.equal(p.all('save')[0].number, p.all('save')[1].number, 'the same document, not a second one');
});

test('one that is on the desk itself is asked about by its own number and what it comes to', async () => {
  const ours = { number: 'DESK-I-1222-WXYZ', key: 'desk:d_' + 'c'.repeat(20), total: '$250.00', ours: true };
  const p = await made(doc(), { save: (a) => (a.second_invoice === ours.key ? { id: 'd_' + 'b'.repeat(20), number: 'DESK-I-1222-ABCD' } : no('This estimate already has invoice DESK-I-1222-WXYZ.', 'invoiced', { fb_invoice: ours })) });
  await p.press('Make invoice from this');
  await p.press(p.$('.zest-dk-save'));
  assert.match(p.text('.zest-dk-foot'), /This estimate already has invoice DESK-I-1222-WXYZ on the desk, for \$250\.00\. Make a second one\?/);
  await p.press('Make a second invoice');
  await p.tick(5);
  assert.equal(p.last('save').second_invoice, ours.key);
});

test('without a number the question says only that there is one', async () => {
  const p = await made(doc({ fb_invoice: { number: '', key: '501:' } }));
  await p.press('Make invoice from this');
  assert.match(p.text('.zest-dk-confirm'), /^Example Books already has an invoice for this estimate\./);
});
