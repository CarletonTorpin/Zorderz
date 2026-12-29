/*
 * The home screen's tiles for an account in Privacy View (zorderz/assets/js/app.js): drawn as everyone's are, with no figure
 * in any of them, none asked for, and no copy of one kept in the browser. Each test runs the shipped functions themselves.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { El, read } from './support/privacy-view-dom.mjs';

/** A named function's source: these stand at the left margin, so each ends at the first brace there. */
function lift(src, name) {
  const i = src.indexOf('\nfunction ' + name + '(');
  assert.ok(i !== -1, 'no function ' + name);
  return src.slice(i + 1, src.indexOf('\n}', i) + 2);
}

function home(flag, kept = {}) {
  const src = read('zorderz/assets/js/app.js');
  const store = (o) => ({ removeItem: (k) => { delete o[k]; }, getItem: (k) => (k in o ? o[k] : null), setItem: (k, v) => { o[k] = v; }, key: (i) => Object.keys(o)[i] || null, get length() { return Object.keys(o).length; } });
  const local = Object.assign({ zdz_kpi_v2_7: '{"tiles":{"a":{"display":"$1,200"}}}', zdz_kpi_v2_9: '{"tiles":{}}', zdz_theme: 'dark' }, kept), tab = { zdz_kpi_cache: '{}', other: '1' };
  const cards = ['revenue', 'orders'].map((k) => {
    const c = new El('div');
    c.setAttribute('data-zdz-kpi-tile', k);
    c.className = 'kpi-card kpi-stale kpi-error-card';
    c.hidden = true;
    for (const [cls, text] of [['kpi-label', k === 'revenue' ? 'Revenue' : 'Orders'], ['kpi-value kpi-loading', '$1,200'], ['kpi-sub', '14 invoices'], ['kpi-when', 'as of 10:31']]) {
      const e = new El('div'); e.className = cls; e.textContent = text; c.appendChild(e);
    }
    c.querySelector = (q) => c.one(q);
    return c;
  });
  const fetched = [], sheets = [], opened = [];
  const localStorage = store(local);
  const ctx = {
    console, clearTimeout, Date, Intl, AbortController, JSON, Promise,
    setTimeout: (f, ms) => { const t = setTimeout(f, ms); t.unref(); return t; },   // (a give-up timer must not hold the test open)
    zdzData: { privacyView: flag, userId: 7, apiUrl: 'https://app.example.com/wp-json/zorderz/v1/', nonce: 'n' },
    state: { role: 'zdz_owner' },
    localStorage, sessionStorage: store(tab),
    document: { querySelector: () => cards[0], querySelectorAll: (q) => (q === '[data-zdz-kpi-tile]' ? cards : cards.map((c) => c.one('.kpi-value'))), createElement: (t) => new El(t) },
    fetch: (u) => { fetched.push(u); return new Promise(() => {}); },
    openApp: (a) => opened.push(a),
    ZDZ: { ui: { sheet: (s) => sheets.push(s) } },
    ZDZ_KPI_SETS: { company: [{ key: 'revenue', label: 'Revenue' }], sales: [], shop: [], operator: [], tech: [] },
  };
  ctx.window = ctx;
  // Object.keys( localStorage ) lists what is kept, as a browser's does
  ctx.localStorage = new Proxy(localStorage, { ownKeys: () => Object.keys(local), getOwnPropertyDescriptor: (t, k) => (k in local ? { enumerable: true, configurable: true, value: local[k] } : undefined), get: (t, k) => (k in t ? t[k] : local[k]) });
  vm.createContext(ctx);
  vm.runInContext(['zdzKpiForget', 'zdzKpiPrivacyView', 'zdzKpiHidden', 'zdzKpiSetFor', 'zdzKpiStoreKey', 'zdzKpiMonthNow', 'zdzKpiDayNow', 'zdzKpiThisMonth', 'zdzKpiState', 'zdzKpiAgeWords', 'zdzKpiIsOld', 'zdzKpiSubParts', 'fetchKPIMetrics', 'zdzKpiOpenSheet']
    .map((n) => (n === 'zdzKpiStoreKey' || n === 'zdzKpiThisMonth' || n === 'zdzKpiState' ? line(src, n) : lift(src, n))).join('\n'), ctx);
  return { ctx, cards, fetched, sheets, opened, local, tab };
}
/** A function written on one line. */
function line(src, name) {
  const i = src.indexOf('\nfunction ' + name + '(');
  assert.ok(i !== -1, 'no function ' + name);
  return src.slice(i + 1, src.indexOf('\n', i + 1));
}

test('the home tiles in Privacy View: drawn, no figure, none asked for, no copy kept', () => {
  for (const on of ['1', true, 1, 'on']) {
    const h = home(on);
    h.ctx.__zdzKpiS = { data: { tiles: { revenue: { display: '$1,200', state: 'ok' } } } };
    h.ctx.fetchKPIMetrics();
    h.ctx.fetchKPIMetrics(true);
    assert.deepEqual(h.fetched, [], String(on));
    for (const c of h.cards) {
      assert.equal(c.one('.kpi-value').textContent, 'Hidden');
      assert.equal(c.one('.kpi-sub').textContent, 'Privacy View');
      assert.equal(c.one('.kpi-when').textContent, '');
      assert.ok(!/\d/.test(c.textContent + c.getAttribute('aria-label')), c.textContent);
      assert.equal(c.hidden, false);
      assert.equal(c.getAttribute('data-zdz-kpi-state'), 'hidden');
      assert.ok(!c.names.has('kpi-stale') && !c.names.has('kpi-error-card') && !c.one('.kpi-value').names.has('kpi-loading'));
    }
    assert.equal(h.cards[0].getAttribute('aria-label'), 'Revenue: hidden in Privacy View');
    assert.deepEqual(Object.keys(h.local), ['zdz_theme'], 'every kept copy goes, another person\'s too');
    assert.deepEqual(Object.keys(h.tab), ['other']);
    assert.equal(h.ctx.__zdzKpiS.data, null);
    h.ctx.zdzKpiOpenSheet('revenue');
    assert.deepEqual([h.sheets, h.opened], [[], []], 'a tile opens nothing');
  }
});

test('everyone else\'s tiles ask as they always have', () => {
  for (const off of ['', '0', 'false', false, 0, null, undefined]) {
    const h = home(off);
    h.ctx.fetchKPIMetrics();
    assert.deepEqual(h.fetched, ['https://app.example.com/wp-json/zorderz/v1/kpi-metrics'], String(off));
    assert.ok('zdz_kpi_v2_7' in h.local);
    assert.notEqual(h.cards[0].one('.kpi-value').textContent, 'Hidden');
    h.ctx.zdzKpiOpenSheet('revenue');
    assert.equal(h.sheets.length, 1);
  }
});
