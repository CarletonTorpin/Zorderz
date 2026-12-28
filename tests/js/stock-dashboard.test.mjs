/*
 * Stock's full page: money only where the server sent it, what to order, and one item's sheet with its levels, a change by
 * hand, and its log.
 * Run: node --test tests/js/stock-dashboard.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { page, PageEvent } from './support/mini-dom.mjs';

const pads = { id: 'pads', name: 'Pads', sku: 'P-1', category: 'Paper', unit: 'pack', current_stock: 4, reorder_point: 10, par_level: 30, counted: true };
const pens = { id: 'pens', name: 'Pens', sku: '', category: 'Paper', unit: 'box', current_stock: 9, reorder_point: 0, par_level: 0, counted: true };
const detail = (it, o = {}) => ({ item: it, levels: { reorder: { own: null, catalog: it.reorder_point }, par: { own: null, catalog: it.par_level } }, log: [{ id: 2, when: '3/4/2027 9:00 am', what: 'Waste', qty: -3, who: 'Riley Example', label: '', notes: 'wet' }], ...o });

async function open(answers = {}, data = { canWrite: '1' }) {
  const sent = [];
  const table = {
    zstock_get_stock_summary: { total_items: 2, low_stock_count: 1, pending_orders: 0, all_items: [pads, pens], recent_orders: [{ supplier_name: 'Example Supply', status: 'received', created_at: '2027-03-01 10:00:00' }] },
    zstock_get_low_stock: { items: [{ ...pads, order_qty: 26 }] },
    zstock_get_item_detail: (b) => detail(b.item_id === 'pads' ? pads : pens), ...answers };
  const p = page({ html: '<div id="zstock-dashboard-root"></div>', globals: {
    zstockData: { ajaxUrl: '/ajax', nonce: 'n', money: { sign: '$', point: '.', group: ',', places: 2 }, ...data },
    fetch: (url, o) => {
      const body = Object.fromEntries(o.body);
      sent.push(body);
      const said = typeof table[body.action] === 'function' ? table[body.action](body) : table[body.action];
      if (said instanceof Error) { return Promise.reject(said); }
      return Promise.resolve(said).then((d) => ({ ok: true, json: () => Promise.resolve(d && d.refused ? { success: false, data: { message: d.refused } } : { success: true, data: d || {} }) }));
    } } }).run('zorderz-apps/apps/stock/assets/js/dashboard.js');
  await p.after(50);
  const press = async (sel) => { const b = p.$(sel); assert.ok(b, 'there is ' + sel); b.click(); await p.after(50); };
  const type = (sel, v) => { const b = p.$(sel); b.value = v; b.dispatchEvent(new PageEvent('input', { bubbles: true })); };
  return { p, press, type, of: (a) => sent.filter((s) => s.action === a), text: (sel) => (p.$(sel) || { textContent: '' }).textContent };
}

test('without costs in the answer there is no value, no total, and no cost on the page', async () => {
  const w = await open();
  assert.doesNotMatch(w.text('#zstock-dashboard-root'), /Inventory value|Cost each|Total\b(?! items)|About|\$/);
  assert.match(w.text('[data-d="needs"]'), /Pads4 pack1026/, 'what to order is there: how many, not how much');
});

test('with them there is', async () => {
  const w = await open({
    zstock_get_stock_summary: { total_items: 1, total_value: 1200, all_items: [{ ...pads, unit_cost: 2.5 }], recent_orders: [{ supplier_name: 'Example Supply', status: 'received', total: '40.00', created_at: '' }] },
    zstock_get_low_stock: { items: [{ ...pads, unit_cost: 2.5, order_qty: 26, estimated_cost: 65 }] } });
  assert.match(w.text('[data-d="stats"]'), /\$1,200\.00Inventory value/);
  assert.match(w.text('[data-d="items"]'), /Cost each.*\$2\.50/s);
  assert.match(w.text('[data-d="needs"]'), /About.*\$65\.00/s);
  assert.match(w.text('[data-d="orders"]'), /Total.*\$40\.00/s);
});

test('an item’s sheet: only the level that was changed is sent, and what the catalog says stands behind an empty box', async () => {
  const w = await open({ zstock_set_policy: { item: { ...pads, par_level: 40 }, levels: { reorder: { own: null, catalog: 10 }, par: { own: 40, catalog: 30 } } } });
  await w.press('[data-d="open"][data-id="pads"]');
  assert.match(w.text('[data-d="item"]'), /Pads.*4 pack · P-1.*Waste-3Riley Example.*wet/s);
  const par = w.p.$('[data-level="par_level"]');
  assert.deepEqual([par.value, par.getAttribute('placeholder')], ['', '30']);
  await w.press('[data-i="levels"]');
  assert.equal(w.of('zstock_set_policy').length, 0, 'nothing changed, nothing sent');
  w.type('[data-level="par_level"]', '40');
  await w.press('[data-i="levels"]');
  const [s] = w.of('zstock_set_policy');
  assert.deepEqual([s.item_id, s.par_level, 'reorder_point' in s], ['pads', '40', false]);
  assert.match(w.text('[data-i="said"]'), /Saved/);
  await w.press('[data-i="close"]');
  assert.equal(w.p.$('[data-d="item"]').hidden, true, 'saved: it closes without a question');
});

test('a change by hand has its sign, and sent again after no answer it has the same key', async () => {
  let down = true;
  const w = await open({ zstock_manual_adjust: () => (down ? new Error('offline') : { new_stock: 1 }) });
  await w.press('[data-d="open"][data-id="pads"]');
  await w.press('[data-i="change"]');
  assert.match(w.text('[data-i="said"]'), /more than 0/);
  w.type('[data-i="qty"]', '1.5');
  await w.press('[data-i="change"]');
  assert.match(w.text('[data-i="said"]'), /No answer/);
  down = false;
  await w.press('[data-i="change"]');
  const [a, b] = w.of('zstock_manual_adjust');
  assert.deepEqual([a.type, a.quantity], ['WASTE', '-1.5']);
  assert.match(a.form_key, /^[0-9a-f]{24}$/);
  assert.equal(a.form_key, b.form_key);
  w.p.$('[data-i="kind"]').value = '2';
  w.type('[data-i="qty"]', '2');
  await w.press('[data-i="change"]');
  const c = w.of('zstock_manual_adjust')[2];
  assert.deepEqual([c.type, c.quantity, c.form_key === a.form_key], ['RETURN', '2', false]);
});

test('a late answer never lands on another item, and typed levels ask before they go', async () => {
  const wait = {};
  const w = await open({ zstock_get_item_detail: (b) => new Promise((r) => { wait[b.item_id] = r; }) });
  await w.press('[data-d="open"][data-id="pads"]');
  await w.press('[data-d="open"][data-id="pens"]');
  wait.pens(detail(pens));
  await w.p.after(10);
  wait.pads(detail(pads));
  await w.p.after(10);
  assert.equal(w.text('[data-d="item"] h2'), 'Pens');
  w.type('[data-level="par_level"]', '5');
  let asked = 0;
  w.p.win.confirm = () => { asked++; return false; };
  await w.press('[data-d="open"][data-id="pads"]');
  assert.equal(asked, 1);
  assert.equal(w.p.$('[data-level="par_level"]').value, '5');
});

test('the shared device reads and writes nothing; what an item is called is text', async () => {
  const w = await open({ zstock_get_item_detail: detail({ ...pads, name: '<img src=x>' }, { log: [{ id: 1, when: '3/4/2027', what: 'Received', qty: 5 }] }) }, { canWrite: '' });
  await w.press('[data-d="open"][data-id="pads"]');
  assert.equal(w.p.$('[data-i="levels"]'), null);
  assert.equal(w.p.$('[data-i="change"]'), null);
  assert.equal(w.p.$('[data-d="item"] img'), null);
  assert.doesNotMatch(w.text('[data-i="log"]'), /Who/);
  assert.match(w.text('[data-i="log"]'), /Received\+5/);
});
