/*
 * What the home screen does for an account in Privacy View: an app's page that came with the app list is painted with no
 * request (its own request for one is refused), and the strip of personal records says so instead of asking for figures.
 * For everyone else both ask the server as they always have.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { read } from './support/page.mjs';

/** The app loader (bridge.js) over a stand-in page; returns what it asked for and what it painted. */
async function open(app) {
  const asked = [];
  const el = () => ({ innerHTML: '', textContent: '', style: {}, dataset: {}, attrs: {}, children: [], classList: { add() {}, remove() {}, toggle() {}, contains: () => false },
    setAttribute() {}, removeAttribute() {}, getAttribute: () => null, addEventListener() {}, appendChild(c) { this.children.push(c); }, querySelector: () => null, querySelectorAll: () => [], focus() {}, scrollTo() {}, remove() {}, closest: () => null });
  const els = {};
  const document = Object.assign(el(), { getElementById: (id) => (els[id] = els[id] || el()), createElement: el, body: el(), documentElement: el(), activeElement: null });
  const ctx = { document, console, setTimeout, clearTimeout, history: { pushState() {}, replaceState() {}, state: null }, location: { href: 'https://app.example.com/', hash: '', pathname: '/', search: '' },
    sessionStorage: { getItem: () => null, setItem() {}, removeItem() {} }, localStorage: { getItem: () => null, setItem() {}, removeItem() {} }, navigator: { userAgent: '' }, requestAnimationFrame: (f) => f(),
    addEventListener() {}, removeEventListener() {}, dispatchEvent() {}, CustomEvent: class { constructor(t) { this.type = t; } }, Event: class { constructor(t) { this.type = t; } }, matchMedia: () => ({ matches: false, addEventListener() {} }),
    refreshIcons() { ctx.icons = (ctx.icons || 0) + 1; }, zdzData: { apiUrl: 'https://app.example.com/wp-json/zorderz/v1/', nonce: 'n', apps: [app] },
    fetch: (url) => { asked.push(url); return Promise.resolve({ json: () => Promise.resolve({ success: true, data: { html: '<p>asked for</p>' } }) }); } };
  ctx.window = ctx; ctx.self = ctx; ctx.parent = ctx; ctx.top = ctx;
  vm.createContext(ctx);
  vm.runInContext(read('zorderz/assets/js/bridge.js') + '\n;globalThis.__B = typeof Bridge !== "undefined" ? Bridge : window.Bridge;', ctx);
  ctx.__B.loadApp(app.id);
  await new Promise((r) => setTimeout(r, 0));
  return { asked, painted: Object.values(els).map((e) => e.innerHTML).filter(Boolean), icons: ctx.icons || 0 };
}

test('a page that came with the app list is painted with no request', async () => {
  const app = { id: 'zdz-media', nm: 'Media', bridge_type: 'ajax_html' };
  const sent = await open(Object.assign({ page_html: '<p>with the list</p>' }, app));
  assert.ok(sent.painted.includes('<p>with the list</p>'), JSON.stringify(sent.painted));
  assert.deepEqual(sent.asked.filter((u) => u.includes('load-app')), []);
  assert.ok(sent.icons > 0, 'and finished the same way');
  for (const none of [app, Object.assign({ page_html: '' }, app)]) {
    const r = await open(none);
    assert.equal(r.asked.filter((u) => u.includes('load-app')).length, 1, 'everyone else asks');
    assert.ok(r.painted.includes('<p>asked for</p>'), JSON.stringify(r.painted));
  }
});

test('the records strip shows no figure, and none is asked for', () => {
  const src = read('zorderz/assets/js/dashboard-personalization.js');
  assert.match(src, /function loadRecords\(\) \{\s*if \( inPrivacyView\(\) \) \{ return Promise\.resolve\(\); \}/);
  const cut = (name) => { const i = src.indexOf('function ' + name + '('); return src.slice(i, src.indexOf('\n\t}\n', i) + 3); };
  const show = (flag) => {
    const grid = { innerHTML: '' }, strip = { cls: new Set(), classList: { add: (c) => strip.cls.add(c), toggle: (c, on) => (on ? strip.cls.add(c) : strip.cls.delete(c)) } };
    const ctx = { state: { records: { most_jobs_in_week: { record_value: 12, achieved_at: '2026-01-02 00:00:00' } } }, zdzData: { privacyView: flag }, Number, String, Math,
      document: { querySelector: (q) => (q === '[data-zdz-personal-records]' ? grid : (q === '.zdz-records-strip' ? strip : null)) } };
    ctx.window = ctx;
    vm.createContext(ctx);
    vm.runInContext(cut('inPrivacyView') + '\n' + cut('renderRecords') + '\nrenderRecords();', ctx);
    return grid.innerHTML;
  };
  for (const on of ['1', true, 1]) {
    assert.ok(show(on).includes('Hidden in Privacy View') && !show(on).includes('12'), String(on));
  }
  for (const off of ['', '0', 'false', false, null, undefined, 0]) {
    assert.ok(show(off).includes('12'), String(off));
  }
  assert.ok(show('').includes('Most Estimates/Mo'), 'a best that can still come has its empty tile');
  assert.ok(!show('').includes('Surveys/Mo'), 'one that no app here tells of has none');
});
