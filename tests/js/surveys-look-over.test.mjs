/*
 * The Surveys widget before and during a batch, run as shipped: a customer searched for and added by hand, the size and the
 * word for one batch, the question with its ticks before anything is made, and what happens when an answer does not come.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, PageEvent } from './support/mini-dom.mjs';

const HTML = `<div class="zsv-w" id="zsv-widget"><button id="zsv-run-batch">Run batch</button><button id="zsv-sync"></button><div id="zsv-progress"></div>
<div id="zsv-look" hidden></div><details id="zsv-prep"><summary></summary><div class="zsv-prep-body"></div></details><button id="zsv-send" hidden></button><div id="zsv-list"></div></div>`;
const who = (n, name, more = {}) => ({ n, name, city: 'Springfield', email: 'a' + n + '@example.com', phone: '', service: 'Repair', amount: '$100.00', salesperson: 'Alex Example', jobs: 1, work: 'Repair', picked: false, unscreened: false, warn: '', ...more });
const WAITS = { batch: 'b1', done: false, waiting: true, phase: 'look', moved: 4, processed: 4, total: 4, chosen: 3, opened: 0, created: 0, stats: {}, companies: ['Example Property <i>Group</i>'],
  candidates: [who(1, 'Riley Example'), who(2, 'Casey <b>Example</b>', { unscreened: true }), who(3, 'Blake Example', { picked: true, jobs: 2, warn: 'Already on the list within the last year' })] };

async function open(answers) {
  const asked = [], p = page({
    html: HTML,
    globals: {
      zsvWidget: { ajaxurl: '/ajax', nonce: 'n', batch_size: 10, prefer_word: '' },
      fetch: async (url, opts) => {
        const f = {};
        new URLSearchParams(opts.body).forEach((v, k) => { if (k.endsWith('[]')) { (f[k.slice(0, -2)] ||= []).push(v); } else { f[k] = v; } });
        asked.push(f);
        const a = answers[f.action], d = await (typeof a === 'function' ? a(f) : a);
        return { json: async () => (d instanceof Error ? { success: false, data: d.message } : { success: true, data: d === undefined ? {} : d }) };
      },
    },
  });
  for (const f of ['widget-logic', 'widget-batch', 'widget']) { p.run('zorderz-apps/apps/surveys/assets/js/' + f + '.js'); }
  await p.after(10);
  const press = async (sel) => { const el = p.$(sel); assert.ok(el, sel); el.dispatchEvent(new PageEvent('click', { bubbles: true })); await p.after(10); };
  const tick = (sel, on) => { const el = p.$(sel); el.checked = on; el.dispatchEvent(new PageEvent('change', { bubbles: true })); };
  return { p, press, tick, $: p.$, $$: p.$$, of: (action) => asked.filter((f) => f.action === action) };
}

test('a batch stops at the question, and only the ticked customers go on', async () => {
  const steps = [{ batch: 'b1', done: false, waiting: false, phase: 'choose', moved: 2, processed: 2, total: 4, chosen: 1 }, { batch: 'b1', done: false, waiting: false, phase: 'screen', moved: 4, processed: 4, total: 4, chosen: 3 }, WAITS,
    { batch: 'b1', done: false, waiting: false, phase: 'create', moved: 5, processed: 4, total: 4, chosen: 2, opened: 1, created: 1 }, { batch: 'b1', done: true, waiting: false, phase: 'create', moved: 6, processed: 4, total: 4, chosen: 2, opened: 2, created: 2, stats: { created: 2 } }];
  const w = await open({ zsv_run_batch: () => steps.shift() });
  await w.press('#zsv-run-batch');
  const q = w.$('#zsv-look');
  assert.equal(q.hidden, false);
  assert.match(q.textContent, /Open follow-ups for 2 customers\?/, 'the one something speaks against starts without a tick');
  assert.match(q.textContent, /Nothing has been made yet/);
  assert.match(q.textContent, /Casey <b>Example<\/b> not screened/);
  assert.match(q.textContent, /Left out as companies: Example Property <i>Group<\/i>\./);
  assert.equal(q.querySelector('b'), null);
  assert.equal(w.of('zsv_run_batch').length, 3);
  assert.deepEqual([w.of('zsv_run_batch')[0].look, w.of('zsv_run_batch')[0].size], ['1', '10']);
  w.tick('[data-n="2"]', false);
  w.tick('[data-n="3"]', true);
  assert.match(q.textContent, /Open 2/);
  await w.press('[data-open]');
  assert.deepEqual(w.of('zsv_run_batch')[3].keep, ['1', '3']);
  assert.equal(w.of('zsv_run_batch')[4].keep, undefined, 'the ticks are sent once');
  assert.equal(q.hidden, true);
  assert.match(w.$('#zsv-progress').textContent, /Batch done: 2 follow-ups opened\./);
});

test('a tick stays on for somebody the question was answered about', async () => {
  const w = await open({ zsv_run_batch: () => ({ ...WAITS, candidates: WAITS.candidates.map((c) => (c.n === 3 ? { ...c, sure: true } : c)) }) });
  await w.press('#zsv-run-batch');
  assert.match(w.$('#zsv-look').textContent, /Open follow-ups for 3 customers\?/);
  assert.match(w.$('#zsv-look').textContent, /Already on the list within the last year/, 'and it is still said');
});

test('nobody ticked cannot be sent, and a batch can be cancelled', async () => {
  const w = await open({ zsv_run_batch: (f) => (f.cancel ? { cancelled: true, done: true } : WAITS) });
  await w.press('#zsv-run-batch');
  await w.press('[data-all="0"]');
  assert.equal(w.$('[data-open]').disabled, true);
  await w.press('[data-all="1"]');
  assert.match(w.$('#zsv-look').textContent, /for 3 customers/);
  await w.press('[data-drop]');
  assert.equal(w.of('zsv_run_batch').at(-1).cancel, '1');
  assert.equal(w.$('#zsv-look').hidden, true);
  assert.match(w.$('#zsv-progress').textContent, /Nothing was made/);
});

test('when the answer does not come the ticks stay, and the same press can be made again', async () => {
  let ok = false;
  const w = await open({ zsv_run_batch: (f) => (!f.keep ? WAITS : ok ? { batch: 'b1', done: true, moved: 9, created: 1, stats: { created: 1 } } : new Error('No answer from the site.')) });
  await w.press('#zsv-run-batch');
  w.tick('[data-n="2"]', false);
  await w.press('[data-open]');
  assert.match(w.$('#zsv-look').textContent, /No answer from the site\./);
  assert.match(w.$('#zsv-look').textContent, /for 1 customer\?/);
  await w.press('#zsv-run-batch');
  assert.match(w.$('#zsv-look').textContent, /for 1 customer\?/, 'the same batch, brought back: the ticks are as they were');
  ok = true;
  await w.press('[data-open]');
  assert.deepEqual(w.of('zsv_run_batch').at(-1).keep, ['1']);
  assert.equal(w.$('#zsv-look').hidden, true);
});

test('a customer is searched for, added by hand, and taken off again', async () => {
  const job = (id, more = {}) => ({ id, number: String(id), day: 'Mar 1', amount: '$120.00', work: 'Repair', name: 'Casey <b>Sample</b>', firm: '', email: 'casey@example.com', phone: '555-0101', city: 'Northtown', usable: true, sounds: false, warn: '', ...more });
  let picks = [];
  const w = await open({
    zsv_picks: () => ({ picks }),
    zsv_find_customer: (f) => (f.q === 'nobody' ? { results: [], note: '' } : { results: [job(11), job(12), job(13, { name: 'Robin Example', email: '', usable: false })], note: 'There may be more.' }),
    zsv_pick: (f) => { picks = [{ name: 'Casey Sample', city: 'Northtown', by: 'Alex Example', jobs: f.ids.map((id) => ({ id: +id, number: id, day: 'Mar 1', amount: '$120.00', work: 'Repair' })) }]; return { picks }; },
    zsv_unpick: () => { picks = []; return { picks }; },
  });
  const q = w.$('[data-prep="q"]');
  await w.press('[data-find]');
  assert.equal(w.of('zsv_find_customer').length, 0);
  q.value = 'casey';
  const enter = new PageEvent('keydown', { bubbles: true, cancelable: true, key: 'Enter' });
  q.dispatchEvent(enter);
  await w.p.after(10);
  assert.equal(enter.defaultPrevented, true);
  assert.equal(w.$$('.zsv-found').length, 2, 'one line for a customer, however many jobs');
  assert.equal(w.$$('[data-job]').length, 2);
  assert.match(w.$('.zsv-prep-found').textContent, /no email address, so it cannot be added.*There may be more\./);
  assert.match(w.$('.zsv-prep-found').textContent, /Casey <b>Sample<\/b>/);
  w.tick('[data-job="11"]', true);
  w.tick('[data-job="12"]', true);
  await w.press('[data-add]');
  assert.deepEqual(w.of('zsv_pick')[0].ids, ['11', '12']);
  assert.match(w.$('#zsv-prep summary').textContent, /\(1 added\)/);
  assert.match(w.$('.zsv-prep-picks').textContent, /Casey Sample.*added by Alex Example.*invoice 11/);
  assert.equal(w.$$('[data-job]').length, 0, 'what is on the list is not offered again');
  await w.press('[data-unpin="11"]');
  assert.equal(w.$('.zsv-prep-picks').innerHTML, '');
});

test('somebody surveyed within the year is asked about once, before they are added', async () => {
  const job = (id, name, before, more = {}) => ({ id, number: String(id), day: 'Mar 1', amount: '$120.00', work: 'Repair', name, firm: '', email: name.split(' ')[0].toLowerCase() + '@example.com', phone: '', city: '', usable: true, sounds: false, warn: '', listed: false, before, ...more });
  const mailed = { line: 'Surveyed before, on Nov 3, 2026 (batch #41)', ask: true, emailed: true }, open_ = { line: 'On a follow-up since Dec 16, 2026, not emailed yet (batch #44)', ask: true, emailed: false }, long = { line: 'Surveyed before, on Jan 5, 2024 (batch #2)', ask: false, emailed: false };
  let picks = [], yes = false;
  const said = [];
  const w = await open({
    zsv_picks: () => ({ picks }),
    zsv_find_customer: { results: [job(11, 'Casey <i>Sample</i>', mailed), job(12, 'Casey <i>Sample</i>', mailed), job(13, 'Robin Example', open_), job(14, 'Blake Example', long), job(15, 'Drew Example', null), job(16, 'Devin Example', mailed, { listed: true })], note: 'Who was surveyed before could not be checked this time.' },
    zsv_pick: (f) => { picks = [{ name: 'Casey Sample', city: '', by: '', before: mailed.line, jobs: f.ids.map((id) => ({ id: +id, number: id, day: '', amount: '', work: '' })) }]; return { picks }; },
  });
  w.p.win.confirm = (t) => { said.push(t); return yes; };
  w.$('[data-prep="q"]').value = 'example';
  await w.press('[data-find]');
  const found = w.$('.zsv-prep-found').textContent;
  for (const b of [mailed, open_, long]) { assert.ok(found.includes(b.line), b.line); }
  assert.match(found, /could not be checked this time/);
  assert.equal(w.$$('.zsv-prep-found i').length, 0);
  const add = async (...ids) => { [11, 12, 13, 14, 15, 16].forEach((id) => { if (w.$(`[data-job="${id}"]`)) { w.tick(`[data-job="${id}"]`, ids.includes(id)); } }); await w.press('[data-add]'); };

  await add(14, 15, 16);
  assert.equal(said.length, 0, 'a returning customer, a new one, and one who is on the list: no question');
  assert.equal(w.of('zsv_pick')[0].anyway, '');

  await add(11);
  assert.equal(said.length, 1);
  assert.equal(said[0], 'Casey <i>Sample</i>: Surveyed before, on Nov 3, 2026 (batch #41).\n\nAdding them makes a second follow-up, and a second call. The site does not email them a second time.\n\nAdd them anyway?');
  assert.equal(w.of('zsv_pick').length, 1, 'the answer was no: nobody is added');
  yes = true;
  await w.press('[data-add]');
  assert.deepEqual([w.of('zsv_pick')[1].ids, w.of('zsv_pick')[1].anyway], [['11'], '1'], 'the tick stayed');
  assert.ok(w.$('.zsv-prep-picks').textContent.includes(mailed.line), 'and it stands beside them on the list');
  await add(12);
  assert.equal(said.length, 2, 'another job of somebody on the list asks nothing');

  assert.match(w.p.win.ZSVBatch.askText([{ who: job(11, 'Casey Sample', mailed) }, { who: job(13, 'Robin Example', open_) }]), /^Casey Sample: .*\nRobin Example: On a follow-up since .*\n\nAdding them makes a second follow-up for each, and a second call\. The site does not email those who were emailed a second time\./);
  assert.doesNotMatch(w.p.win.ZSVBatch.askText([{ who: job(13, 'Robin Example', open_) }]), /does not email/);
});

test('somebody without a follow-up is left out of surveys from the search, with a reason', async () => {
  let ok = false;
  const w = await open({
    zsv_find_customer: { results: [{ id: 11, number: 'A-1', day: 'Mar 1', amount: '', work: '', name: 'Casey Sample', firm: '', email: 'casey@example.com', phone: '', city: '', usable: true, sounds: false, warn: '' }], note: '' },
    zsv_exclude: () => (ok ? { ok: true, message: 'Left out of surveys for good.' } : new Error('It could not be saved.')),
  });
  w.$('[data-prep="q"]').value = 'casey';
  await w.press('[data-find]');
  await w.press('[data-leave="casey@example.com"]');
  await w.press('[data-leave-go]');
  assert.equal(w.of('zsv_exclude').length, 0, 'not without a reason');
  const box = w.$('[data-out="reason"]');
  box.value = 'Asked not to be called';
  box.dispatchEvent(new PageEvent('input', { bubbles: true }));
  w.tick('[data-out="permanent"]', true);
  await w.press('[data-leave-go]');
  assert.match(w.$('.zsv-prep-found').textContent, /It could not be saved\./);
  assert.equal(w.$('[data-out="reason"]').value, 'Asked not to be called');
  ok = true;
  await w.press('[data-leave-go]');
  const f = w.of('zsv_exclude').at(-1);
  assert.deepEqual([f.email, f.name, f.reason, f.permanent, f.job_ref], ['casey@example.com', 'Casey Sample', 'Asked not to be called', '1', 'A-1']);
  assert.match(w.$('.zsv-prep-found').textContent, /Left out of surveys for good\./);
  assert.equal(w.$('[data-out="reason"]'), null);
  assert.equal(w.$('[data-leave="casey@example.com"]'), null, 'and is not offered to be left out once more');
});

test('a search that answers late does not replace the newer one', async () => {
  let go;
  const w = await open({ zsv_find_customer: (f) => (f.q === 'slow' ? new Promise((r) => { go = () => r({ results: [], note: 'old' }); }) : { results: [], note: 'new' }) });
  const q = w.$('[data-prep="q"]'), enter = () => q.dispatchEvent(new PageEvent('keydown', { bubbles: true, cancelable: true, key: 'Enter' }));
  q.value = 'slow';
  enter();
  await w.p.after(5);
  w.$('[data-find]').disabled = false;
  q.value = 'quick';
  enter();
  await w.p.after(5);
  go();
  await w.p.after(5);
  assert.match(w.$('.zsv-prep-found').textContent, /new/);
});
