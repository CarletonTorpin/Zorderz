/**
 * The Projects list on its page: its sections with their numbers, the next cards of one, the filters, the search that asks
 * the server, and answers that come too late.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/jobs-dom.mjs';

const APP = 'zorderz-apps/apps/jobs/assets/js/';
const ok = (data) => ({ success: true, data });
const id = (n) => '01J8ZQ4T7M' + String(n).padStart(16, '0');
const card = (n, section, more = {}) => ({ id: id(n), section, code: 'P-' + n, customer: 'Customer ' + n, address: n + ' Sample Ln, Springfield', status: 'open', stage: { key: 'accepted', label: 'Accepted' }, kinds: ['Service'], about: '0 of 1 job done', installed: '', install: { line: 'Unscheduled', status: 'unscheduled' }, orders: { count: 0, placed: 0 }, ...more });
const some = (from, to, section, more) => Array.from({ length: to - from + 1 }, (_, i) => card(from + i, section, more));
const SECTIONS = (n = {}) => [['working', 'Sold and in progress', 25], ['quote', 'Open quotes', 2], ['done', 'Finished lately', 0], ['older', 'Older', 40]].map(([section, label, d]) => ({ section, label, note: 'About ' + label, n: section in n ? n[section] : d }));
const KINDS = [{ key: 'service', label: 'Service', n: 20 }, { key: 'repair', label: 'Repair', n: 7 }];

/** A server with a list in sections, which can be told to wait: `hold(when)` keeps the answers to such requests back. */
async function hub(answer, globals = {}) {
  const held = [];
  let keep = () => false;
  const p = page({ scripts: [APP + 'projects.js'], globals: { zjobProjects: { ajaxurl: '/ajax', nonce: 'n1' }, ...globals },
    answers: { zdz_jobs_projects_list: (d) => answer(d), zdz_jobs_project_detail: (d) => ok({ project: { id: d.project_id, code: 'P-1', status: 'open', customer_name: 'Casey Exampleton' }, install: {}, jobs: [], people: [], parts: { stage: { key: 'installed', label: 'Installed', kinds: ['Service'], installed: 'Installed Fri Oct 9', about: '1 of 1 job done' } } }) } });
  const real = p.w.fetch;
  p.w.fetch = (url, o) => {
    const d = Object.fromEntries(o.body.entries());
    const r = real(url, o);
    return keep(d) ? new Promise((go) => held.push(() => go(r))) : r;
  };
  p.hold = (when) => { keep = when; };
  p.free = async (i = 0) => { held.splice(i, 1)[0](); await p.settle(); };
  p.held = held;
  p.doc.body.innerHTML = '<div class="zprj" id="zjob-projects"><div class="zprj-bar"><button class="zprj-tab is-active" data-view="mine">Mine</button><button class="zprj-tab" data-view="all">All</button><button class="zprj-tab zprj-follow-only" hidden></button><input class="zprj-search"><select class="zprj-only zprj-kind-only" hidden></select><select class="zprj-only zprj-stage-only" hidden></select></div><div class="zprj-list"></div><div class="zprj-detail" hidden></div><div class="zprj-desk" hidden></div></div>';
  const q = (s) => p.doc.querySelector(s), all = (s) => p.doc.querySelectorAll(s);
  p.q = q;
  p.all = all;
  p.ids = () => all('.zprj-card').map((c) => c.getAttribute('data-id'));
  p.type = async (words, ms = 250) => { const s = q('.zprj-search'); s.value = words; s.dispatchEvent({ type: 'input', target: s }); await p.pass(ms); };
  p.pick = async (sel, v) => { const s = q(sel); s.value = v; s.dispatchEvent({ type: 'change', target: s }); await p.settle(); };
  p.asks = () => p.to('zdz_jobs_projects_list');
  await p.tell('zdz_widgets_rendered');
  return p;
}
const plain = (d) => {
  if (d.q) { return ok({ rows: [card(901, 'older')], q: d.q, found: 1, offset: 0 }); }
  if (d.stage) { const at = +(d.offset || 0); return ok({ rows: d.stage === 'older' ? some(100 + at, Math.min(139, 119 + at), 'older') : some(1 + at, 25, 'working').slice(0, 20), sections: SECTIONS(), stage: d.stage }); }
  return ok({ rows: [...some(1, 20, 'working'), ...some(50, 51, 'quote')], sections: SECTIONS(), kinds: KINDS, follow: null });
};

test('sections with their numbers; an empty one is left out, and Older waits behind its button', async () => {
  const p = await hub(plain);
  assert.deepEqual(p.all('.zprj-group').map((g) => g.getAttribute('data-section')), ['working', 'quote', 'older']);
  assert.deepEqual(p.all('.zprj-group-h').map((h) => h.textContent), ['Sold and in progress 25', 'Open quotes 2', 'Older 40']);
  assert.equal(p.ids().length, 22);
  assert.deepEqual(p.all('[data-more]').map((b) => b.textContent), ['Show more (5)', 'Show older (40)']);
  const c = p.q('.zprj-card');
  assert.match(c.textContent, /Customer 1Accepted1 Sample Ln, SpringfieldService0 of 1 job doneUnscheduledP-1/);
  assert.deepEqual(p.asks()[0], { action: 'zdz_jobs_projects_list', nonce: 'n1', view: 'mine' }, 'nothing is asked for that was not chosen');
});

test('show more asks for that section alone, from where it stands, and never shows a card twice', async () => {
  const p = await hub((d) => d.stage === 'working' ? ok({ rows: [card(20, 'working'), ...some(21, 24, 'working')], sections: SECTIONS({ working: 24 }) }) : plain(d));
  await p.click(p.q('[data-more="working"]'));
  const sent = p.asks().at(-1);
  assert.deepEqual([sent.stage, sent.offset, sent.view], ['working', '20', 'mine']);
  assert.equal(p.ids().filter((x) => x === id(20)).length, 1);
  assert.equal(p.q('[data-section="working"]').querySelectorAll('.zprj-card').length, 24);
  assert.equal(p.q('[data-more="working"]'), null, 'and the button goes with the last one');
  assert.equal(p.doc.activeElement.getAttribute('data-id'), id(21), 'the keyboard goes to the first new card');
  await p.click(p.q('[data-more="older"]'));
  assert.equal(p.q('[data-section="older"]').querySelectorAll('.zprj-card').length, 20);
  assert.equal(p.q('[data-more="older"]').textContent, 'Show more (20)');
});

test('further cards that could not be loaded are said so, and asked for again', async () => {
  let works = false;
  const p = await hub((d) => d.stage && !works ? { success: false } : plain(d));
  await p.click(p.q('[data-more="working"]'));
  assert.equal(p.q('[data-more="working"]').textContent, 'Could not load more. Try again.');
  assert.equal(p.ids().length, 22, 'the others stay');
  works = true;
  await p.click(p.q('[data-more="working"]'));
  assert.equal(p.q('[data-section="working"]').querySelectorAll('.zprj-card').length, 25);
});

test('further cards of a list that was left meanwhile are dropped', async () => {
  const p = await hub(plain);
  p.hold((d) => !!d.stage);
  await p.click(p.q('[data-more="working"]'));
  await p.click(p.q('[data-view="all"]'));
  await p.free();
  assert.equal(p.q('[data-section="working"]').querySelectorAll('.zprj-card').length, 20);
});

test('read again quietly, the further cards somebody opened stay; one that is gone from the section does not', async () => {
  let now = plain;
  const p = await hub((d) => now(d));
  await p.click(p.q('[data-more="working"]'));
  now = (d) => ok({ rows: [...some(1, 20, 'working'), card(23, 'done', { stage: { key: 'installed', label: 'Installed' }, installed: 'Installed Fri Oct 9' })], sections: SECTIONS({ working: 24, quote: 0, done: 1 }), kinds: KINDS, follow: null });
  await p.tell('visibilitychange');
  assert.equal(p.q('[data-section="working"]').querySelectorAll('.zprj-card').length, 24);
  assert.equal(p.ids().filter((x) => x === id(23)).length, 1, 'the finished one stands where it is now');
  assert.match(p.q('[data-section="done"]').textContent, /Installed Fri Oct 9/);
  assert.doesNotMatch(p.q('[data-section="done"]').textContent, /Unscheduled/, 'the day it was finished takes the place of the booked one');
});

test('Kind and Stage narrow the list, only where there is something to choose', async () => {
  const p = await hub((d) => plain({ ...d, stage: d.stage }));
  assert.deepEqual([p.q('.zprj-kind-only').hidden, p.q('.zprj-stage-only').hidden], [false, false]);
  assert.deepEqual(p.q('.zprj-kind-only').children.map((o) => o.textContent), ['All kinds', 'Service (20)', 'Repair (7)']);
  assert.deepEqual(p.q('.zprj-stage-only').children.map((o) => o.textContent), ['All stages', 'Sold and in progress (25)', 'Open quotes (2)', 'Older (40)']);
  await p.pick('.zprj-kind-only', 'repair');
  assert.equal(p.asks().at(-1).kind, 'repair');
  await p.pick('.zprj-stage-only', 'older');
  assert.deepEqual([p.asks().at(-1).stage, p.asks().at(-1).kind], ['older', 'repair']);
  assert.deepEqual(p.all('.zprj-group').map((g) => g.getAttribute('data-section')), ['older']);
  await p.click(p.q('[data-more="older"]'));
  assert.deepEqual([p.asks().at(-1).stage, p.asks().at(-1).offset, p.asks().at(-1).kind], ['older', '20', 'repair']);
  await p.pick('.zprj-stage-only', '');
  assert.ok(!('stage' in p.asks().at(-1)));
  const one = await hub(() => ok({ rows: [card(1, 'working')], sections: SECTIONS({ working: 1, quote: 0, older: 0 }), kinds: [KINDS[0]], follow: null }));
  assert.deepEqual([one.q('.zprj-kind-only').hidden, one.q('.zprj-stage-only').hidden], [true, true]);
});

test('the search shows what is on the page at once, then what the server found in every Project', async () => {
  const p = await hub(plain);
  await p.type('customer 5', 0);
  assert.deepEqual(p.ids(), [id(5), id(50), id(51)], 'at once');
  assert.equal(p.asks().length, 1, 'and nothing is asked with each letter');
  await p.pass(250);
  const sent = p.asks().at(-1);
  assert.deepEqual([p.asks().length, sent.q], [2, 'customer 5']);
  assert.deepEqual(p.ids(), [id(901)]);
  assert.match(p.q('.zprj-found').textContent, /Found: 1/);
  await p.type('', 0);
  assert.equal(p.all('.zprj-group').length, 3, 'cleared, the list is as it was');
});

test('an answer to words typed before is dropped', async () => {
  const p = await hub((d) => d.q ? ok({ rows: [card(d.q === 'first' ? 801 : 802, 'older')], found: 1 }) : plain(d));
  p.hold((d) => !!d.q);
  await p.type('first');
  await p.type('second');
  assert.equal(p.held.length, 2);
  await p.free(1);
  assert.deepEqual(p.ids(), [id(802)]);
  await p.free(0);
  assert.deepEqual(p.ids(), [id(802)]);
});

test('more of what was found; nothing found; and a search that did not answer', async () => {
  const p = await hub((d) => d.q === 'many' ? ok({ rows: +(d.offset || 0) ? some(221, 225, 'older') : some(201, 220, 'older'), found: 25 }) : (d.q === 'none' ? ok({ rows: [], found: 0 }) : (d.q ? { success: false } : plain(d))));
  await p.type('many');
  await p.click(p.q('[data-more="found"]'));
  assert.deepEqual([p.asks().at(-1).offset, p.ids().length, p.q('[data-more]')], ['20', 25, null]);
  await p.type('none');
  assert.match(p.q('.zprj-list').textContent, /No project matches that\./);
  await p.type('Sample Ln');
  assert.equal(p.ids().length, 22);
  assert.match(p.q('.zprj-list').textContent, /These are the matches on this page/);
});

test('an account that only looks asks for nothing by words', async () => {
  const p = await hub(plain, { zjobProjects: { ajaxurl: '/ajax', nonce: 'n1', readOnly: true } });
  await p.type('customer 5');
  assert.equal(p.asks().length, 1);
  assert.deepEqual(p.ids(), [id(5), id(50), id(51)]);
});

test('an opened Project says where it stands, and a part never opens one that was left', async () => {
  let ctx = null;
  const p = await hub(plain, { zjobProjectParts: [{ name: 'stage', place: 'head', html: (d, c) => { ctx = c; return '<i>x</i>'; } }] });
  await p.click(p.q('.zprj-card'));
  assert.match(p.q('.zprj-head').textContent, /ExampletonInstalled Fri Oct 9P-1Service1 of 1 job done/);
  await p.click(p.q('[data-act="back"]'));
  const n = p.to('zdz_jobs_project_detail').length;
  ctx.refresh();
  await p.settle();
  assert.deepEqual([p.to('zdz_jobs_project_detail').length, p.q('.zprj-detail').hidden], [n, true]);
});

test('nothing is drawn over a part somebody is typing in', async () => {
  let drawn = 0;
  const p = await hub(plain, { zjobProjectParts: [{ name: 'stage', place: 'head', html: () => { drawn++; return '<div class="form"></div>'; } }] });
  await p.click(p.q('.zprj-card'));
  p.q('.form').setAttribute('data-busy', '1');
  await p.tell('visibilitychange');
  assert.equal(drawn, 1);
  p.q('.form').removeAttribute('data-busy');
  await p.tell('visibilitychange');
  assert.equal(drawn, 2);
});

test('a site whose list is not sorted yet shows it plain', async () => {
  const p = await hub(() => ok({ rows: [card(1, 'new', { stage: null, about: '' }), card(2, 'new')], follow: null }));
  assert.equal(p.all('.zprj-group').length, 0);
  assert.equal(p.ids().length, 2);
  assert.match(p.q('.zprj-card').textContent, /Open/);
});

test('a job is opened from its Project by whoever may open it, and one that is done is not called unscheduled', async () => {
  const opened = [];
  const p = await hub(plain, { ZJOBSheet: { open: (n, o) => { opened.push([n, o.project]); return true; } } });
  const real = p.w.fetch;
  p.w.fetch = async (url, o) => (Object.fromEntries(o.body.entries()).action === 'zdz_jobs_project_detail'
    ? { json: async () => ok({ project: { id: id(1), code: 'P-1', status: 'open', customer_name: 'Casey Exampleton' }, install: { status: 'unknown', line: 'Unknown' }, people: [], parts: { stage: { key: 'quote', label: 'Quote', kinds: [] } },
      jobs: [{ id: 7, kind: 'Install', status: 'done', assignee: 'Sam', scheduled: false, opens: true }, { id: 8, kind: 'Service', status: 'open', assignee: 'Alex', scheduled: false, opens: false }] }) } : real(url, o));
  await p.click(p.q('.zprj-card'));
  assert.doesNotMatch(p.q('.zprj-head').textContent, /Day not known/, 'a quote needs no day');
  assert.match(p.q('.zprj-detail').textContent, /Sam \u00b7 doneOpen the job/);
  assert.match(p.q('.zprj-detail').textContent, /Alex \u00b7 open \u00b7 not scheduled/);
  assert.equal(p.all('[data-act="job"]').length, 1);
  await p.click(p.q('[data-act="job"]'));
  assert.deepEqual(JSON.parse(JSON.stringify(opened)), [['7', id(1)]]);
});

test('an administrator says what is a test, once a press', async () => {
  const t = page({ scripts: [APP + 'part-tests.js'] });
  const part = t.w.zjobProjectParts[0];
  const sent = [];
  let go;
  const ctx = { id: id(1), readOnly: false, esc: (s) => String(s), word: (k, plainWord) => plainWord, refresh: () => sent.push('read again'), post: (a, d) => { sent.push([a, d.say]); return new Promise((r) => { go = r; }); } };
  const el = t.doc.createElement('div');
  el.innerHTML = part.html({ line: 'This looks like a test.', say: 'real', auto: false }, ctx);
  t.doc.body.appendChild(el);
  part.mount(el, {}, ctx);
  assert.equal(el.querySelectorAll('[data-say-test]').length, 1);
  await t.click(el.querySelector('[data-say-test="real"]'));
  await t.click(el.querySelector('[data-say-test="real"]'));
  go(ok({ tests: { line: 'Not a test.', say: 'test', auto: true } }));
  await t.settle();
  assert.deepEqual(sent, [['zjob_project_say_test', 'real'], 'read again']);
  assert.deepEqual(el.querySelectorAll('[data-say-test]').map((b) => b.textContent), ['This is a test', 'Go by the name again']);
  assert.equal(part.html({ line: '', say: 'test' }, { ...ctx, readOnly: true }), '');
});
