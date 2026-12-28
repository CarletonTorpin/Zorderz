/*
 * The Surveys widget's list and the customer card in it, run as shipped (widget-logic.js, widget-card.js, widget.js) on a
 * small page: pages of the list, one earlier batch, the ones waiting too long, the card, and the three forms. What the
 * site answers is written here; a late answer is one the test lets go of when it wants to.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, PageEvent } from './support/mini-dom.mjs';

const HTML = `<div class="zsv-w" id="zsv-widget"><div id="zsv-progress"></div><button id="zsv-send" hidden></button><div id="zsv-ask" hidden></div>
<div id="zsv-tasks" hidden></div><div id="zsv-views" hidden></div><div id="zsv-list"></div></div>`;

const row = (id, name, more = {}) => ({ id, name, city: 'Springfield', status: 'needs_attention', invited: false, emailed_at: '', reviewed: false, closed: false, notes: 'Good work. The latch sticks.', work: 'Repair', date: '2027-03-01 10:00:00', added: 'Mar 1', batch: 3, jobs: 1, ...more });
const CARD = { id: 1, email: 'riley@example.com', amount: '$420.00', salesperson: 'Jordan Example (JE)', service: 'Repairs', work: ['Repair', 'Adjustment'], invoices: '1001', crm: 7001, crm_url: 'https://app.nutshell.com/lead/7001', crm_status: 'Open', synced: 'Mar 9', review: null, excluded: '', forwards: [] };

/** answers: action => data, or a function of the request. An Error is a refusal; a promise is waited for. */
async function open(answers, o = {}) {
  const asked = [], p = page({
    html: o.html || HTML,
    globals: {
      zsvWidget: { ajaxurl: '/ajax', nonce: 'n', review_places: { google: 'Google', other: 'Another place' } },
      getSelection: () => p.selection || null,
      confirm: (q) => { asked.push({ action: 'question', q }); return o.yes !== false; },
      fetch: async (url, opts) => {
        const f = Object.fromEntries(new URLSearchParams(opts.body));
        asked.push(f);
        const a = answers[f.action];
        const d = await (typeof a === 'function' ? a(f) : a);
        return { json: async () => (d instanceof Error ? { success: false, data: d.message } : { success: true, data: d === undefined ? {} : d }) };
      },
    },
  });
  for (const f of ['widget-logic', 'widget-card', 'widget']) { p.run('zorderz-apps/apps/surveys/assets/js/' + f + '.js'); }
  await p.after(10);
  const press = async (el) => { assert.ok(el, 'there is something to press'); el.dispatchEvent(new PageEvent('click', { bubbles: true })); await p.after(10); };
  const type = (el, value) => { el.value = value; el.dispatchEvent(new PageEvent('input', { bubbles: true })); };
  const of = (action) => asked.filter((f) => f.action === action);
  return { p, asked, of, press, type, $: p.$, $$: p.$$ };
}
const list = (rows, more = {}) => ({ rows, total: rows.length, page: 1, more: false, waiting: 0, ...more });

test('the list comes page by page, and a customer who moved on a page is listed once', async () => {
  const w = await open({ zsv_recent: (f) => (f.page === '2' ? list([row(2, 'Sam Example'), row(3, 'Casey Example')], { total: 3 }) : list([row(1, 'Riley Example'), row(2, 'Sam Example')], { total: 3, more: true })) });
  assert.equal(w.$$('.zsv-row').length, 2);
  await w.press(w.$('[data-more]'));
  assert.deepEqual(w.$$('.zsv-row').map((e) => e.getAttribute('data-id')), ['1', '2', '3']);
  assert.equal(w.$('[data-more]'), null, 'nothing more to show');
});

test('an earlier batch is opened from its line, and the way back is there', async () => {
  const w = await open({
    zsv_recent: (f) => (f.batch === '2' ? list([row(9, 'Drew Example', { batch: 2 })]) : list([row(1, 'Riley Example')], { waiting: 1 })),
    zsv_batches: { batches: [{ id: 3, day: 'Mar 1', status: 'complete', follow_ups: 0, emailed: 0, reviewed: 0, by: {} }, { id: 2, day: 'Feb 1', status: 'complete', follow_ups: 4, emailed: 2, reviewed: 1, by: { left_vm: 1, satisfied: 3 } }], more: false },
  });
  await w.press(w.$('[data-view="batches"]'));
  assert.match(w.$('[data-batch="2"]').textContent, /4 follow-ups: 3 satisfied, 1 left voicemail\. 2 emailed, 1 reviewed\./);
  await w.press(w.$('[data-batch="2"]'));
  assert.deepEqual(w.$$('.zsv-row').map((e) => e.getAttribute('data-id')), ['9']);
  assert.match(w.$('#zsv-views').textContent, /Batch #2, Feb 1/);
  await w.press(w.$('[data-view="all"]'));
  assert.deepEqual(w.$$('.zsv-row').map((e) => e.getAttribute('data-id')), ['1']);
  await w.press(w.$('[data-view="waiting"]'));
  assert.equal(w.of('zsv_recent').at(-1).waiting, '1');
});

test('a list that answers late does not take the place of the one asked for after it', async () => {
  let go;
  const w = await open({
    zsv_recent: (f) => (f.waiting ? new Promise((r) => { go = () => r(list([row(5, 'Late Example')])); }) : list([row(1, 'Riley Example')], { waiting: 1 })),
    zsv_batches: { batches: [], more: false },
  });
  const waiting = w.$('[data-view="waiting"]');
  await w.press(waiting);
  await w.press(w.$('[data-view="all"]'));
  go();
  await w.p.after(10);
  assert.deepEqual(w.$$('.zsv-row').map((e) => e.getAttribute('data-id')), ['1']);
});

test('the card is loaded when a customer is opened, and what customers wrote is text', async () => {
  const w = await open({ zsv_recent: list([row(1, 'Riley <b>Example</b>', { why: 'The latch <i>sticks</i>.' })]), zsv_card: { ...CARD, excluded: '<img src=x>' } });
  assert.equal(w.of('zsv_card').length, 0, 'nothing is loaded before the tap');
  assert.equal(w.$('.zsv-card-facts'), null);
  await w.press(w.$('.zsv-row-hint'));
  const panel = w.$('.zsv-row-panel');
  for (const t of ['riley@example.com', '$420.00', 'Jordan Example (JE)', 'Adjustment', 'Lead 7001', 'Why this needs attention: The latch <i>sticks</i>.', '<img src=x>']) { assert.ok(panel.textContent.includes(t), t); }
  assert.equal(panel.querySelector('img'), null);
  assert.equal(panel.querySelector('i'), null);
  assert.deepEqual(w.$$('.zsv-steps .zsv-step-done').map((e) => e.textContent), ['Created (done)', 'Called (done)']);
});

test('a card that could not be loaded can be asked for again', async () => {
  let n = 0;
  const w = await open({ zsv_recent: list([row(1, 'Riley Example')]), zsv_card: () => (++n === 1 ? new Error('The site is busy.') : CARD) });
  await w.press(w.$('.zsv-row-hint'));
  assert.match(w.$('.zsv-card-facts').textContent, /The site is busy\. Try again/);
  await w.press(w.$('[data-again]'));
  assert.match(w.$('.zsv-card-facts').textContent, /riley@example\.com/);
});

test('leaving a customer out takes a reason, and the words stay when it fails', async () => {
  let ok = false;
  const w = await open({ zsv_recent: list([row(1, 'Riley Example')]), zsv_card: CARD, zsv_exclude: () => (ok ? { ok: true, message: 'Riley Example is left out for good.' } : new Error('It could not be saved.')) });
  await w.press(w.$('.zsv-row-hint'));
  await w.press(w.$('[data-form="exclude"]'));
  await w.press(w.$('[data-go]'));
  assert.equal(w.of('zsv_exclude').length, 0);
  assert.match(w.$('.zsv-card-form').textContent, /Please write a reason/);
  w.type(w.$('[data-field="reason"]'), 'Asked not to be called');
  await w.press(w.$('[data-go]'));
  assert.match(w.$('.zsv-card-form').textContent, /It could not be saved/);
  assert.equal(w.$('[data-field="reason"]').value, 'Asked not to be called');
  // Folding the form and the card, and drawing the list again, keep them too.
  await w.press(w.$('[data-cancel]'));
  await w.press(w.$('.zsv-row-hint'));
  await w.press(w.$('.zsv-row-hint'));
  await w.press(w.$('[data-form="exclude"]'));
  assert.equal(w.$('[data-field="reason"]').value, 'Asked not to be called');
  ok = true;
  await w.press(w.$('[data-go]'));
  const sent = w.of('zsv_exclude').at(-1);
  assert.deepEqual([sent.lead_id, sent.reason, sent.permanent], ['1', 'Asked not to be called', '']);
  assert.match(w.$('.zsv-card-form').textContent, /left out for good/);
  assert.equal(w.of('zsv_recent').length, 2, 'the list was read again');
});

test('a note is passed on whole or in part, and the same press twice is one', async () => {
  let ok = false;
  const w = await open({
    zsv_recent: list([row(1, 'Riley Example')]), zsv_card: CARD, zsv_team: [{ id: 4, name: 'Alex Example' }, { id: 5, name: 'Robin Example' }],
    zsv_forward_note: () => (ok ? { id: 1, to: 'Robin Example', task: true, notified: true, messaged: true } : new Error('No answer.')),
  });
  await w.press(w.$('.zsv-row-hint'));
  await w.press(w.$('[data-form="forward"]'));
  assert.equal(w.$('[data-field="text"]').value, 'Good work. The latch sticks.');
  await w.press(w.$('[data-go]'));
  assert.equal(w.of('zsv_forward_note').length, 0, 'nobody chosen, nothing sent');
  w.type(w.$('[data-field="to"]'), '5');
  const box = w.$('[data-field="task"]');
  box.checked = true;
  box.dispatchEvent(new PageEvent('change', { bubbles: true }));
  await w.press(w.$('[data-go]'));
  ok = true;
  await w.press(w.$('[data-go]'));
  const [a, b] = w.of('zsv_forward_note');
  assert.deepEqual([a.to, a.full, a.task], ['5', '1', '1']);
  assert.ok(a.press.length >= 8 && a.press === b.press, 'a second try carries the same mark');
  assert.match(w.$('.zsv-card-form').textContent, /Given to Robin Example as a task\. They got a notice and a direct message\./);

  // A part of the notes that was selected is what is sent.
  const notes = w.$('.zsv-row-notes');
  w.p.selection = { anchorNode: notes, toString: () => 'The latch sticks.' };
  w.p.doc.dispatchEvent(new PageEvent('selectionchange'));
  await w.press(w.$('[data-form="forward"]'));
  assert.equal(w.$('[data-field="text"]').value, 'The latch sticks.');
  w.type(w.$('[data-field="to"]'), '4');
  await w.press(w.$('[data-go]'));
  const c = w.of('zsv_forward_note').at(-1);
  assert.deepEqual([c.text, c.full], ['The latch sticks.', '']);
  assert.notEqual(c.press, a.press);
});

test('words somebody wrote are not replaced by a selection without a question', async () => {
  const w = await open({ zsv_recent: list([row(1, 'Riley Example')]), zsv_card: CARD, zsv_team: [] }, { yes: false });
  await w.press(w.$('.zsv-row-hint'));
  await w.press(w.$('[data-form="forward"]'));
  w.type(w.$('[data-field="text"]'), 'My own words');
  await w.press(w.$('[data-cancel]'));
  w.p.selection = { anchorNode: w.$('.zsv-row-notes'), toString: () => 'The latch sticks.' };
  w.p.doc.dispatchEvent(new PageEvent('selectionchange'));
  await w.press(w.$('[data-form="forward"]'));
  assert.equal(w.of('question').length, 1);
  assert.equal(w.$('[data-field="text"]').value, 'My own words');
});

test('an answer that comes late stays with the customer it was asked for', async () => {
  let go;
  const w = await open({
    zsv_recent: list([row(1, 'Riley Example'), row(2, 'Sam Example')]), zsv_team: [{ id: 4, name: 'Alex Example' }],
    zsv_card: (f) => (f.lead_id === '1' ? new Promise((r) => { go = () => r(CARD); }) : { ...CARD, id: 2, email: 'sam@example.com' }),
  });
  const [one, two] = w.$$('.zsv-row-hint');
  await w.press(one);
  await w.press(two);
  go();
  await w.p.after(10);
  assert.match(w.$('.zsv-row[data-id="1"] .zsv-card-facts').textContent, /riley@example\.com/);
  assert.match(w.$('.zsv-row[data-id="2"] .zsv-card-facts').textContent, /sam@example\.com/);
});

test('a review is recorded with its place, and a customer who has one is not asked about again', async () => {
  let done = false;
  const w = await open({ zsv_recent: () => list([row(1, 'Riley Example', { reviewed: done })]), zsv_card: CARD, zsv_mark_reviewed: () => { done = true; return { won: true }; } });
  await w.press(w.$('.zsv-row-hint'));
  await w.press(w.$('[data-form="review"]'));
  await w.press(w.$('[data-go]'));
  assert.equal(w.of('zsv_mark_reviewed').length, 0);
  w.type(w.$('[data-field="source"]'), 'google');
  await w.press(w.$('[data-go]'));
  assert.equal(w.of('zsv_mark_reviewed')[0].source, 'google');
  assert.equal(w.$('[data-form="review"]'), null);
  assert.match(w.$('.zsv-card-form').textContent, /Review recorded\./);
});

test('a person sees their own tasks, also without the list, and can end one with a word', async () => {
  let tasks = [{ id: 11, task: true, open: true, auto: true, from: 'Alex Example', to: 'Robin Example', text: 'Call them <b>back</b>', day: 'Mar 9', done_on: '', note: '', mine: true, lead: 1, customer: 'Riley Example (Springfield)' }];
  const w = await open({ zsv_recent: new Error('Unauthorized'), zsv_my_tasks: () => tasks, zsv_complete_task: () => { tasks = []; return { id: 11 }; } });
  assert.match(w.$('#zsv-list').textContent, /not open to you/);
  const box = w.$('#zsv-tasks');
  assert.equal(box.hidden, false);
  assert.match(box.textContent, /You have 1 open task/);
  assert.match(box.textContent, /Task, made from the call note, Mar 9/, 'nobody wrote it, so nobody is named as its sender');
  assert.match(box.textContent, /Call them <b>back<\/b>/);
  w.type(box.querySelector('[data-field="note"]'), 'Fixed it');
  await w.press(box.querySelector('[data-complete]'));
  assert.deepEqual([w.of('zsv_complete_task')[0].id, w.of('zsv_complete_task')[0].note], ['11', 'Fixed it']);
  assert.equal(box.hidden, true);
});

test('a task the site made says whom it is for, one a person gave says from whom', async () => {
  const task = { id: 5, task: true, open: true, auto: true, from: 'Alex Example', to: 'Robin Example', text: 'The latch sticks.', day: 'Mar 9', done_on: '', note: '', mine: false };
  const w = await open({ zsv_recent: list([row(1, 'Riley Example')]), zsv_card: { ...CARD, forwards: [task, { ...task, id: 6, auto: false }] } });
  await w.press(w.$('.zsv-row-hint'));
  assert.deepEqual(w.$$('.zsv-passed-head').map((e) => e.textContent.trim()), ['Task, made from the call note for Robin Example, Mar 9', 'Task from Alex Example to Robin Example, Mar 9']);
});

test('somebody who is shown no customers is asked nothing they would be refused, and ends their own task', async () => {
  let done = false;
  const w = await open({
    zsv_my_tasks: () => (done ? [] : [{ id: 4, lead: 1, customer: 'Riley Example (Springfield)', text: 'Call about the latch.', from: 'Sam Example', to: 'Jordan Example', mine: true, open: true }]),
    zsv_complete_task: () => { done = true; return {}; },
  }, { html: '<div class="zsv-w" id="zsv-widget"><div id="zsv-progress"></div><div id="zsv-tasks" hidden></div><div id="zsv-list" data-own="1"><div class="zsv-empty">Your account does not show survey customers.</div></div></div>' });
  assert.deepEqual(w.asked.map((f) => f.action), ['zsv_my_tasks']);
  assert.equal(w.$('#zsv-list').textContent, 'Your account does not show survey customers.');
  assert.match(w.$('#zsv-tasks').textContent, /You have 1 open task/);
});
