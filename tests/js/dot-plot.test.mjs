/*
 * Dot Plot (assets/js/widget.js) on a small stand-in page: the shelf the home draws, the form, and a plot. The home draws the
 * apps after the script has run, so the app starts when the home says they are there; what the server refuses is shown in
 * its words; an answer that comes after the person went on is dropped.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { page, PageEvent } from './support/mini-dom.mjs';

const APP = '<div class="zdp-w" id="zdp-widget"><div class="zdp-view"><p>Loading</p></div></div>';
const STEP = (key, label) => ({ key, label, family: 'sale', money: false });
const ONE = (key, label) => ({ key, label, family: '', money: false });
const OPTIONS = {
  ok: true, can_save: true, most: { marks: 3, steps: 4 }, ai: { state: 'ready', why: '', minutes: 0, can_retry: true },
  rows: [
    { key: 'party', label: 'A person on the team', groups: { role: 'Role' }, sorts: { name: 'Name', first: 'First activity', total: 'Most active' },
      marks: [STEP('a', 'Written'), STEP('b', 'Sent'), STEP('c', 'Accepted'), STEP('d', 'Invoiced'), STEP('e', 'Paid'), ONE('p', 'Photo'), ONE('q', 'Survey')] },
    { key: 'job', label: 'A job', groups: {}, sorts: { created: 'Handed off', first: 'First activity' }, marks: [ONE('j', 'Closed out')] },
  ],
};
const DAYS = Array.from({ length: 14 }, (_, i) => new Date(Date.UTC(2026, 0, 26 + i)).toISOString().slice(0, 10));
const PLOT = {
  spec: { rows: 'party', marks: ['a', 'b'], window: { last: 14 }, draw: 'dots', group: ['role'], sort: { by: 'first', dir: 'asc' }, top: 0, title: 'Two steps', family: 'sale' },
  title: 'Two <b>steps</b>', days: DAYS, today: DAYS[13], shown: 2, total: 2,
  marks: [{ key: 'a', label: 'Written', state: 'ok', now: false, unit: '' }, { key: 'b', label: 'Sent', state: 'withheld', now: false, unit: '' }],
  bands: [{ path: ['Sales'], rows: [{ key: '5', label: 'Alex <i>Example</i>', sub: 'AE' }, { key: '6', label: 'Jordan Example', sub: '' }] }],
  cells: { 5: { 2: { 0: 3, 1: 1 }, 9: { 0: 1 } } }, stats: { 5: { first: 2, last: 9 }, 6: { first: null } },
  notes: [{ kind: 'warn', text: 'Not on this plot: Sent.' }],
};

async function open(answers = {}, more = {}) {
  const asked = [], held = [];
  const said = { '/plots': { ok: true, plots: [{ code: 'DP-2026-0001', title: 'Sales by day', sub: 'Casey · 2 marks', archive: true }], total: 6, can_save: true }, '/options': OPTIONS, '/draw': { ok: true, plot: PLOT }, ...answers };
  const p = page({ globals: { zdpWidget: { rest: '/dotplot', nonce: 'n', app: 'dotplot', words: {} }, ...more, fetch: async (url, o) => {
    const path = url.replace('/dotplot', ''), body = o.body ? JSON.parse(o.body) : null;
    asked.push([path, body]);
    let a = said[(body ? 'POST ' : '') + path.split('?')[0]] || said[path.split('?')[0]];
    if (typeof a === 'function') { a = a(body); }
    if (a === 'hold') { await new Promise((r) => held.push(r)); a = { ok: true, plot: PLOT }; }
    if (a instanceof Error) { throw a; }
    return { status: 200, json: async () => { if (a === 'html') { throw new Error('x'); } return JSON.parse(JSON.stringify(a)); } };
  } } });
  p.run('zorderz-apps/apps/dotplot/assets/js/widget.js');   // the home has drawn nothing yet
  p.doc.body.innerHTML = APP;
  for (const n of [1, 2]) { p.doc.dispatchEvent(new PageEvent('zdz_widgets_rendered', { detail: n })); }
  await p.after(10);
  const root = p.doc.getElementById('zdp-widget');
  const ui = {
    p, asked, root, held,
    text: () => root.textContent,
    all: (s) => Array.from(root.querySelectorAll(s)),
    press: async (s) => { const e = root.querySelector(s); assert.ok(e, 'there is a ' + s); e.click(); await p.after(10); },
    pick: async (f, v) => { const e = root.querySelector(`[data-f="${f}"]`); e.value = v; e.dispatchEvent(new PageEvent('change', { bubbles: true })); await p.after(10); },
    last: () => asked[asked.length - 1],
  };
  return ui;
}

test('the shelf: it starts once, shows the plots opened last, and opens one', async () => {
  const ui = await open();
  assert.deepEqual(ui.asked, [['/plots', null]]);
  assert.match(ui.text(), /Sales by day.*New plot.*All 6 plots/s);
  await ui.press('[data-code]');
  assert.deepEqual(ui.last(), ['/draw', { code: 'DP-2026-0001' }]);
  assert.match(ui.text(), /Alex <i>Example<\/i>/, 'a name is text');
  await ui.press('[data-go="shelf"]');
  assert.equal(ui.last()[0], '/plots?all=1');
});

test('on the home screen a plot opens the app\'s page first; closing the page brings the shelf back', async () => {
  const went = [];
  const ui = await open({}, { Bridge: { loadApp: (id) => { went.push(id); } } });
  await ui.press('[data-new]');
  assert.deepEqual(went, ['dotplot']);
  ui.p.doc.dispatchEvent(new PageEvent('zdz_app_focus', { detail: { appId: 'dotplot' } }));
  await ui.pick('rows', 'job');
  await ui.press('[data-go="shelf"]');
  await ui.press('[data-new]');
  assert.deepEqual(went, ['dotplot'], 'it is the page already');
  assert.equal(ui.root.querySelector('[data-f="rows"]').value, 'job', 'what was put together is still there');
  ui.p.doc.dispatchEvent(new PageEvent('zdz_app_blur', { detail: { appId: 'dotplot' } }));
  await ui.p.after(10);
  assert.ok(ui.root.querySelector('.zdp-shelf'));
});

test('the form: three marks, or four steps of one thing, always in the server\'s order', async () => {
  const ui = await open();
  await ui.press('[data-new]');
  for (const m of ['p', 'q']) { await ui.press(`[data-mark="${m}"]`); }
  await ui.press('[data-mark="b"]');
  assert.match(ui.text(), /Three things are the most/);
  assert.deepEqual(ui.all('[aria-pressed="true"]').map((e) => e.getAttribute('data-mark')).filter(Boolean), ['a', 'p', 'q']);
  for (const m of ['p', 'q', 'd', 'c', 'b']) { await ui.press(`[data-mark="${m}"]`); }
  await ui.press('[data-mark="e"]');
  assert.match(ui.text(), /Four steps are the most/);
  await ui.pick('draw', 'spans');
  await ui.pick('g1', 'role');
  await ui.pick('last', '0');
  await ui.pick('from', '2026-01-01');
  await ui.pick('to', '2026-01-31');
  await ui.press('[data-draw]');
  assert.deepEqual(ui.last(), ['/draw', { spec: { rows: 'party', marks: ['a', 'b', 'c', 'd'], draw: 'spans', group: ['role'], title: '', window: { from: '2026-01-01', to: '2026-01-31' }, sort: { by: 'first', dir: 'asc' } } }]);
});

test('a plot: its rows, its dots in words, what is kept back, and changing it', async () => {
  const ui = await open();
  await ui.press('[data-code]');
  assert.equal(ui.root.querySelector('.zdp-title').textContent, 'Two <b>steps</b>');
  assert.equal(ui.all('.zdp-c').length, 2);
  assert.equal(ui.all('.zdp-c.is-first').length, 1);
  assert.match(ui.text(), /Sent \(not shown\)/);
  assert.match(ui.text(), /Not on this plot: Sent\./);
  await ui.press('.zdp-c');
  assert.match(ui.root.querySelector('[data-tell]').textContent, /^Alex <i>Example<\/i> · .*28.*2026: Written 3, Sent 1$/);
  await ui.press('[data-change]');
  assert.deepEqual(ui.all('[aria-pressed="true"]').map((e) => e.getAttribute('data-mark')).filter(Boolean), ['a', 'b']);
  assert.equal(ui.root.querySelector('[data-f="title"]').value, 'Two steps');
});

test('the wait between steps, and one that is not over', async () => {
  const g = { ...PLOT, spec: { ...PLOT.spec, draw: 'spans' }, cells: { 5: { 1: { 1: 1 }, 2: { 0: 1 }, 6: { 1: 1 } }, 6: { 4: { 0: 1 } } } };
  const ui = await open({ '/draw': { ok: true, plot: g } });
  await ui.press('[data-code]');
  const waits = ui.all('.zdp-wait').map((e) => e.getAttribute('data-w'));
  assert.equal(waits[0], 'Alex <i>Example</i>: 4 days from “Written” to “Sent”', 'to the first one after it');
  assert.match(waits[1], /^Jordan Example: Written on .*30.*, and nothing after it for 9 days$/);
  assert.equal(ui.all('.zdp-wait.is-open').length, 1);
});

test('hours are said as hours', async () => {
  const g = { ...PLOT, spec: { ...PLOT.spec, marks: ['h'], family: '' }, marks: [{ key: 'h', label: 'Hours worked', state: 'ok', now: false, unit: 'minutes' }], cells: { 5: { 2: { 0: 450 } } } };
  const ui = await open({ '/draw': { ok: true, plot: g } });
  await ui.press('[data-code]');
  assert.match(ui.root.querySelector('.zdp-c').getAttribute('aria-label'), /Hours worked 7 h 30 min$/);
});

test('saving, and putting away', async () => {
  const ui = await open({ 'POST /plots': (b) => ({ ok: true, plot: { code: 'DP-2026-0002', title: b.spec.title || 'x' } }), '/draw': { ok: true, plot: { ...PLOT, saved: { code: 'DP-2026-0002', title: 'x', archive: true } } } , '/plots/DP-2026-0002/archive': { ok: true } }, { confirm: () => true });
  await ui.press('[data-new]');
  await ui.press('[data-save]');
  assert.deepEqual(ui.asked.slice(-2).map((a) => a[0]), ['/plots', '/draw']);
  await ui.press('[data-away]');
  assert.deepEqual(ui.asked.slice(-2).map((a) => a[0]), ['/plots/DP-2026-0002/archive', '/plots?all=1']);
});

test('somebody who may not save is not offered it, and somebody else\'s plot is not theirs to put away', async () => {
  const ui = await open({ '/options': { ...OPTIONS, can_save: false }, '/plots': { ok: true, plots: [], total: 0, can_save: false } });
  assert.match(ui.text(), /Nobody has saved a plot/);
  await ui.press('[data-new]');
  assert.equal(ui.root.querySelector('[data-save]'), null);
  await ui.press('[data-draw]');
  assert.equal(ui.root.querySelector('[data-away]'), null);
});

test('said, not picked: the answer fills in the form and is drawn; a miss is said', async () => {
  let n = 0;
  const ui = await open({ '/dictate': () => (n++ ? { ok: true, spec: { ...PLOT.spec, marks: ['p'], window: { from: '2026-01-01', to: '2026-01-31' } } } : { ok: false, message: 'There is nothing about rain.', ai: OPTIONS.ai }) });
  await ui.press('[data-new]');
  const say = async (t) => { const w = ui.root.querySelector('[data-words]'); w.value = t; w.dispatchEvent(new PageEvent('input', {})); await ui.press('[data-read]'); };
  await say('rain by day');
  assert.equal(ui.root.querySelector('[data-said]').textContent, 'There is nothing about rain.');
  assert.equal(ui.root.querySelector('[data-words]').value, 'rain by day');
  await say('photos in January');
  assert.deepEqual(ui.last()[1].spec.window, { from: '2026-01-01', to: '2026-01-31' });
  assert.deepEqual(ui.last()[1].spec.marks, ['p']);
});

test('an Ai that is paused says so, and an administrator can ask it again', async () => {
  const ui = await open({ '/options': { ...OPTIONS, ai: { state: 'paused', why: 'It is left alone for a while.', minutes: 12, can_retry: true } }, '/retry': { ok: true, ai: OPTIONS.ai } });
  await ui.press('[data-new]');
  assert.match(ui.text(), /left alone for a while\. It is asked again in 12 minutes\./);
  assert.equal(ui.root.querySelector('[data-words]'), null);
  await ui.press('[data-retry]');
  assert.ok(ui.root.querySelector('[data-words]'));
});

test('a refusal, a server page, and no signal are sentences; a late answer is dropped', async () => {
  const ui = await open({ '/draw': { ok: false, message: 'There is no such plot.' } });
  await ui.press('[data-code]');
  assert.match(ui.text(), /There is no such plot\..*Try again/s);
  assert.match((await open({ '/plots': 'html' })).text(), /The server had a problem/);
  assert.match((await open({ '/plots': new Error('x') })).text(), /No connection/);

  const slow = await open({ '/draw': 'hold' });
  await slow.press('[data-code]');
  await slow.press('[data-go="shelf"]');
  slow.held[0]();
  await slow.p.after(10);
  assert.ok(slow.root.querySelector('.zdp-shelf'), 'the shelf stays');
  assert.equal(slow.root.querySelector('.zdp-grid'), null);
});

test('with nothing to plot it says so', async () => {
  const ui = await open({ '/options': { ...OPTIONS, rows: [] } });
  await ui.press('[data-new]');
  assert.match(ui.text(), /nothing to plot yet/);
  assert.equal(ui.root.querySelector('[data-draw]'), null);
});

test('a plot may be wider than the app frame, which holds everything else to its width', () => {
	const css = fs.readFileSync(new URL('../../zorderz-apps/apps/dotplot/assets/css/widget.css', import.meta.url), 'utf8');
	const frame = fs.readFileSync(new URL('../../zorderz/assets/css/app.css', import.meta.url), 'utf8');
	assert.match(frame, /\.app-body \*[^{]*\{\s*max-width:\s*100%/, 'the frame\'s rule: one class, so two outdo it wherever it stands');
	for (const part of ['grid', 'line', 'track', 'wait']) {
		assert.match(css, new RegExp(`\\.zdp-scroll \\.zdp-${part}[^{}]*\\{ max-width: none; \\}`), part);
	}
	assert.match(frame, /#app-body :where\(button[^{]*\{\s*min-height:\s*44px/, 'and on a phone every button is as high as a finger');
	assert.match(css, /\.zdp-scroll \.zdp-c, \.zdp-scroll \.zdp-wait \{ min-height: 0 !important; \}/, 'but a dot stays in its line');
});
