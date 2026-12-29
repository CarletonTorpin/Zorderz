/*
 * The Charts page on a slow line (assets/charts.js): which answer is drawn when several are on their way, a question typed
 * before the page is ready, and what a short question kept of the chart before it.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { page } from './support/mini-dom.mjs';

const RESULT = { columns: ['period', 'group', 'value', 'jobs', 'revenue', 'pct'], rows: [['All', 'All jobs', 5, 5, 50, null]], group_totals: [], groups: ['All jobs'], periods: ['All'],
  totals: { value: 5, jobs: 5, revenue: 50, by_period: { All: 5 } }, notes: ['2026 is partial: the data runs to Dec 23, 2026', 'Said in full.'], colors: {}, chart_type: 'table', additive: true };
const VOCAB = { access: { ops: ['ask', 'run_spec'] }, base_spec: { measure: 'revenue', split: 'none', facet: 'none', time_grain: 'year', filters: {}, chart_type: 'auto' }, measures: ['revenue', 'jobs'], splits: ['none', 'area'], facets: ['none'], time_grains: ['none', 'year'] };
const chart = (title, more = {}) => ({ spec: { title, measure: 'jobs', split: 'none', time_grain: 'none', filters: {}, chart_type: 'table', assumptions: [] }, status: 'chart', result: { ...RESULT, ...more }, caption: '', meta: {} });

/** The page with a site that answers only when it is told to: site.answer( path, n, data ). */
async function open(held = []) {
  const asked = [];
  const reply = (data) => ({ json: async () => (data && data.error ? { ok: false, ...data } : { ok: true, data }) });
  const fetch = (url, how) => new Promise((done) => {
    const path = url.replace('/charts', ''), one = { path, body: how && how.body ? JSON.parse(how.body) : null, done: (d) => done(reply(d)) };
    asked.push(one);
    if (held.includes(path) || path === '/ask') { return; }
    one.done({ '/health': { status: 'ok' }, '/vocab': VOCAB, '/run': chart('Revenue by year'), '/saved': [] }[path] || {});
  });
  const p = page({ html: '<div id="zch-charts-app" class="zch"></div>', globals: { zdzData: undefined, zchCharts: { rest: '/charts', nonce: 'n', appId: 'charts', mode: 'app' }, fetch } });
  p.run('zorderz-apps/apps/charts/assets/charts.js');
  p.doc.dispatchEvent(new p.win.Event('DOMContentLoaded'));
  p.$('.zch-ask-input').select = () => {};
  await p.after(50);
  const ask = async (q) => { p.$('.zch-ask-input').value = q; p.$('.zch-ask').dispatchEvent(new p.win.Event('submit')); await p.after(5); };
  return { p, asked, ask, title: () => p.$('.zch-title').textContent, of: (path) => asked.filter((a) => a.path === path) };
}

test('the answer to the newest question stays, whichever comes last', async () => {
  const c = await open();
  await c.ask('jobs in March 2025');
  await c.ask('jobs in April 2025');
  const [march, april] = c.of('/ask');
  april.done(chart('Jobs, Apr 2025'));
  await c.p.after(5);
  march.done(chart('Jobs, Mar 2025'));
  await c.p.after(5);
  assert.equal(c.title(), 'Jobs, Apr 2025');
});

test('a question pressed twice is asked once', async () => {
  const c = await open();
  await c.ask('jobs in March 2025');
  await c.ask('jobs in March 2025');
  assert.equal(c.of('/ask').length, 1);
});

test('a question typed before the page is ready is asked when it is', async () => {
  const c = await open(['/vocab']);
  await c.ask('jobs today');
  assert.equal(c.of('/ask').length, 0);
  c.of('/vocab')[0].done(VOCAB);
  await c.p.after(20);
  assert.equal(c.of('/ask').length, 1);
  assert.equal(c.of('/run').length, 0, 'the chart it opens with does not come after it');
  c.of('/ask')[0].done(chart('Jobs, Dec 23, 2026'));
  await c.p.after(5);
  assert.equal(c.title(), 'Jobs, Dec 23, 2026');
});

test('what a short question kept is said, and the question can be asked without it', async () => {
  const c = await open();
  await c.ask('jobs in March 2025');
  assert.ok(c.of('/ask')[0].body.previous_spec, 'the chart on screen goes with it');
  c.of('/ask')[0].done(chart('Garden lamps jobs, Mar 2025', { kept: ['Garden lamps'] }));
  await c.p.after(5);
  assert.match(c.p.$('.zch-reading').textContent, /Kept from the chart before: Garden lamps\./);
  c.p.$('.zch-kept-off').click();
  await c.p.after(5);
  assert.equal(c.of('/ask')[1].body.previous_spec, null);
  assert.equal(c.of('/ask')[1].body.question, 'jobs in March 2025');
});

test('one note ends before the next begins', async () => {
  const c = await open();
  await c.ask('jobs in March 2025');
  c.of('/ask')[0].done(chart('Jobs'));
  await c.p.after(5);
  assert.equal(c.p.$('.zch-notes').textContent, '2026 is partial: the data runs to Dec 23, 2026. Said in full.');
});

test('a graph that goes on with the data is saved without the day it was saved on', async () => {
  const src = readFileSync(new URL('../../zorderz-apps/apps/charts/assets/charts.js', import.meta.url), 'utf8');
  const at = src.indexOf('  function saveName(spec) {');
  const saveName = new Function(src.slice(at, src.indexOf('\n  }\n', at) + 4) + '\nreturn saveName;')();
  const name = (title, ...periods) => saveName({ title, rolling: periods.length ? { spec: { periods } } : undefined });
  assert.equal(name('Revenue by town, 2026 to Dec 23', '2026'), 'Revenue by town, 2026');
  assert.equal(name('Revenue by town, 2026 to Dec 23', 'ytd'), 'Revenue by town, this year');
  assert.equal(name('Revenue: 2025 to Dec 23 vs 2026 to Dec 23', '2025', '2026'), 'Revenue: 2025 vs 2026');
  assert.equal(name('Revenue, Last 30 days (Nov 24\u2013Dec 23, 2026)', 'last_30d'), 'Revenue, Last 30 days');
  assert.equal(name('Jobs by year, All history (2025\u20132026)', 'all'), 'Jobs by year, All history');
  assert.equal(name('Revenue by month, Jun 1\u2013Dec 23, 2026', '2026-06..now'), 'Revenue by month, since Jun 1, 2026');
  assert.equal(name('Revenue by month, Mar\u2013Aug 2025', '2025-03..now'), 'Revenue by month, since Mar 2025');
  assert.equal(name('Revenue by town, Nov 2026'), 'Revenue by town, Nov 2026', 'a period that is over keeps its name');
});

const AWAY = { error: { code: 'hub_unavailable', message: 'Charts hub unavailable: the hub computer may be asleep or offline.' } };

test('a change that could not be counted is taken back', async () => {
  const c = await open(['/run']);
  c.of('/run')[0].done(chart('Revenue by year', {}));
  await c.p.after(5);
  const show = c.p.$('select[aria-label="Show"]');
  assert.equal(show.value, 'jobs');
  show.value = 'revenue';
  show.dispatchEvent(new c.p.win.Event('change'));
  await c.p.after(5);
  c.of('/run')[1].done(AWAY);
  await c.p.after(5);
  assert.equal(c.p.$('select[aria-label="Show"]').value, 'jobs', 'the chip says what is drawn');
  assert.match(c.p.$('.zch-banner').textContent, /may be asleep or offline\. Try again/);
});

test('a hub that was away when the page opened: "Try again" brings the chart', async () => {
  const c = await open(['/health', '/vocab']);
  c.of('/vocab')[0].done(AWAY);
  c.of('/health')[0].done(AWAY);
  await c.p.after(20);
  assert.equal(c.of('/run').length, 0);
  c.p.$('.zch-banner').querySelector('button').click();
  await c.p.after(5);
  c.of('/health')[1].done({ status: 'ok' });
  await c.p.after(5);
  c.of('/vocab')[1].done(VOCAB);
  await c.p.after(20);
  assert.equal(c.of('/run').length, 1);
  assert.equal(c.title(), 'Revenue by year');
});
