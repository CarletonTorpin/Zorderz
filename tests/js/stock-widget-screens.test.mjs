/*
 * Stock's widget as the app prints it, on the kit's own sheet: what stands on an order's card, the question before stock is
 * added, a count with its two levels, the supplier list, and what a look in the mail says.
 * Run: node --test tests/js/stock-widget-screens.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { page, PageEvent, ROOT } from './support/mini-dom.mjs';

const APP = 'zorderz-apps/apps/stock/assets/js/widget.js';
const made = {};
function widget(role) {
  if (!made[role]) {
    const r = spawnSync('php', ['tests/js/support/stock-widget.php', role], { cwd: ROOT, encoding: 'utf8' });
    assert.equal(r.status, 0, r.stderr);
    made[role] = JSON.parse(r.stdout);
  }
  return made[role];
}

const ITEMS = [
  { id: 'pads', name: 'Pads', unit: 'pack', current_stock: 4, reorder_point: 10, par_level: 30, counted: true },
  { id: 'pens', name: 'Pens', unit: 'box', current_stock: 9, reorder_point: 0, par_level: 0, counted: false },
];
const order = (o = {}) => ({
  id: 7, supplier: 'Example Supply', ref: 'SO-1001', status: 'incoming', receipts: 0, source: 'manual', from: '', date: '2027-01-05', created_at: '2027-03-04 09:00:00',
  lines: [{ id: 71, description: 'Writing pads', qty: 5, received: 0, remaining: 5, unit: 'pack', item_id: 'pads', item_name: 'Pads' }, { id: 72, description: 'Delivery', qty: 1, received: 0, remaining: 1, unit: '', item_id: '', item_name: '' }], ...o });

/** The widget, open, with a server that answers from a table: action => data, or a function of what was sent. */
async function open(answers = {}, { role = 'zdz_owner', kit = true } = {}) {
  const w = widget(role), sent = [];
  const table = {
    zstock_get_stock_summary: { total_items: 2, all_items: ITEMS, low_stock_items: [], recent_orders: [{ id: 3, supplier_name: 'Example Supply', status: 'partial', created_at: '2027-03-01 10:00:00' }], incoming: [order()] },
    zstock_get_incoming: { orders: [order()], items: ITEMS, suppliers: ['Example Supply'], email: true }, ...answers };
  const p = page({ html: w.html, globals: {
    zstockWidgetData: w.data,
    fetch: (url, o) => {
      const body = Object.fromEntries(o.body), a = body.action;
      sent.push(body);
      const said = typeof table[a] === 'function' ? table[a](body) : table[a];
      if (said instanceof Error) { return Promise.reject(said); }
      return Promise.resolve(said).then((d) => ({ ok: true, json: () => Promise.resolve(d && d.refused ? { success: false, data: { message: d.refused, ...d } } : { success: true, data: d || {} }) }));
    } } });
  if (kit) { p.run('zorderz/assets/js/zdz-kit.js'); }
  p.run(APP);
  await p.after(50);
  const press = async (sel) => { const b = p.$(sel); assert.ok(b, 'there is ' + sel); b.click(); await p.after(50); };
  const type = (el, v) => { const b = typeof el === 'string' ? p.$(el) : el; b.value = v; b.dispatchEvent(new PageEvent('input', { bubbles: true })); };
  return { p, press, type, sent, of: (a) => sent.filter((s) => s.action === a), text: (sel) => (p.$(sel) || { textContent: '' }).textContent, toast: () => (p.$$('.zstock-w-toast, .zdz-toast').pop() || { textContent: '' }).textContent };
}

test('an order says its day, and which stock item a line is; an order from email the day of the email', async () => {
  const w = await open();
  assert.match(w.text('[data-list="incoming"]'), /Writing pads: 5 pack → Pads/);
  assert.match(w.text('[data-list="incoming"] .zstock-w-order-day'), /0?3\/0?4\/2027/);
  assert.match(w.text('[data-list="orders"]'), /0?3\/0?1\/2027.*Part came/s);
  assert.doesNotMatch(w.text('[data-list="orders"]'), /\$/, 'no money came, so none is shown');
  const mail = order({ source: 'email' });
  const m = await open({ zstock_get_incoming: { orders: [mail], items: ITEMS, suppliers: [], email: true } });
  assert.match(m.text('[data-list="incoming"] .zstock-w-order-day'), /0?1\/0?5\/2027/);
});

test('a count is said in the item\'s own words, and beside it what the shelf should hold', async () => {
  const few = { ...ITEMS[0], units: 'packs' }, short = { ...few, id: 'ink', name: 'Ink', current_stock: 12, reorder_point: 10, par_level: 30 };
  const w = await open({
    zstock_get_stock_summary: { total_items: 2, all_items: [few, short], low_stock_items: [few, short], recent_orders: [], incoming: [] },
    zstock_get_incoming: { orders: [order({ lines: [{ id: 71, description: 'Writing pads', qty: 5, received: 0, remaining: 5, unit: 'pack', item_id: 'pads', item_name: 'Pads' }, { id: 72, description: 'Delivery', qty: 1, received: 0, remaining: 1, unit: 'each', item_id: '', item_name: '' }] })], items: [few, short], suppliers: [], email: false } });
  assert.match(w.text('[data-list="alerts"]'), /Pads4 packs, order at 10/, 'time to order');
  assert.match(w.text('[data-list="alerts"]'), /Ink12 packs, fill up to 30/, 'not full, but not yet to be ordered');
  assert.match(w.text('[data-list="incoming"]'), /Writing pads: 5 packs → Pads/);
  assert.match(w.text('[data-list="incoming"]'), /Delivery: 1(?! each)/);
});

test('before stock is added it asks, with the lines and what to look at twice', async () => {
  const w = await open({ zstock_receive_order: { status: 'partial', ok: true } });
  await w.press('[data-action="receive"]');
  w.type('.zstock-w-rcv-qty', '8');
  await w.press('[data-rcv="confirm"]');
  assert.equal(w.of('zstock_receive_order').length, 0, 'nothing is written by the first tap');
  assert.match(w.text('.zdz-sheet'), /8 × Pads \(pack\)/);
  assert.doesNotMatch(w.text('.zdz-sheet'), /Delivery/, 'a line that is no stock item is skipped');
  assert.match(w.text('.zdz-sheet'), /more than the order says/);
  await w.press('.zdz-sheet-x');
  await w.p.after(400);
  assert.equal(w.of('zstock_receive_order').length, 0);
  assert.equal(w.p.$('.zstock-w-rcv-qty').value, '8', 'what was typed is still there');

  await w.press('[data-rcv="confirm"]');
  await w.press('.zdz-sheet .zdz-btn--primary');
  await w.p.after(400);
  const [r] = w.of('zstock_receive_order');
  assert.deepEqual(JSON.parse(r.picks), { 71: { item_id: 'pads', qty: 8 }, 72: { item_id: '', qty: 1 } });
  assert.equal(r.seen, '0');
  assert.equal(w.p.$('.zstock-w-panel').hidden, true);
});

test('a form that is not finished is not asked about: it says what is missing', async () => {
  const w = await open();
  await w.press('[data-action="receive"]');
  w.type('.zstock-w-rcv-qty', '0');
  await w.press('[data-rcv="confirm"]');
  assert.match(w.toast(), /Pick the stock item for at least one line/);
  w.type('.zstock-w-rcv-qty', '2');
  await w.press('[data-rcv="add"]');
  w.type('.zstock-w-rcv-x .zstock-w-rcv-qty', '1');
  await w.press('[data-rcv="confirm"]');
  assert.match(w.toast(), /Each added item needs/);
  assert.equal(w.p.$('.zdz-sheet'), null);
});

test('without the kit the browser asks', async () => {
  const w = await open({ zstock_receive_order: { status: 'received' } }, { kit: false });
  let asked = '';
  w.p.win.confirm = (words) => { asked = words; return false; };
  await w.press('[data-action="receive"]');
  await w.press('[data-rcv="confirm"]');
  assert.match(asked, /Add to stock\?\n5 × Pads/);
  assert.equal(w.of('zstock_receive_order').length, 0);
});

test('a form with something typed does not go without a question, and a late answer closes only its own', async () => {
  let answer;
  const w = await open({ zstock_new_order: () => new Promise((r) => { answer = r; }) });
  let asked = 0;
  w.p.win.confirm = () => { asked++; return false; };
  await w.press('[data-action="new-order"]');
  await w.press('[data-action="receive"]');
  assert.equal(asked, 0, 'an untouched form just goes');
  await w.press('[data-action="new-order"]');
  w.type('.zstock-w-no-sup', 'Example Supply');
  await w.press('[data-action="receive"]');
  assert.equal(asked, 1);
  assert.ok(w.p.$('.zstock-w-no-sup'), 'kept');
  w.p.win.confirm = () => true;
  await w.press('[data-no="save"]');
  await w.press('[data-action="receive"]');
  answer({ order_id: 9 });
  await w.p.after(50);
  assert.ok(w.p.$('.zstock-w-rcv-qty'), 'the form opened meanwhile stays');
});

test('a count takes parts of a unit, and sends a level only when it was changed', async () => {
  const w = await open({ zstock_count_item: { new_stock: 4.5 }, zstock_set_policy: {} });
  await w.press('[data-action="cycle"]');
  assert.equal(w.p.$('.zstock-w-cycle-count').getAttribute('step'), 'any');
  const pick = (id) => { const s = w.p.$('.zstock-w-cycle-item'); s.value = id; s.dispatchEvent(new PageEvent('change', { bubbles: true })); };
  const level = (k) => w.p.$('.zstock-w-cycle-level[data-level="' + k + '"]');
  pick('pads');
  assert.deepEqual([level('reorder_point').value, level('par_level').value], ['10', '30']);
  w.type('.zstock-w-cycle-count', '4.5');
  await w.press('[data-action="submit-cycle"]');
  assert.deepEqual(w.of('zstock_count_item').map((s) => [s.item_id, s.count]), [['pads', '4.5']]);
  assert.equal(w.of('zstock_set_policy').length, 0);

  await w.press('[data-action="cycle"]');
  w.type(level('par_level'), '25');
  await w.press('[data-action="submit-cycle"]');
  const [l] = w.of('zstock_set_policy');
  assert.deepEqual([l.item_id, l.par_level, 'reorder_point' in l], ['pads', '25', false]);
  assert.equal(w.of('zstock_count_item').length, 1, 'no count was typed, so none is written');

  await w.press('[data-action="cycle"]');
  await w.press('[data-action="submit-cycle"]');
  assert.match(w.toast(), /Enter how many/);
  w.type(level('par_level'), '26');
  let asked = 0;
  w.p.win.confirm = () => { asked++; return false; };
  pick('pens');
  assert.equal(asked, 1);
  assert.deepEqual([w.p.$('.zstock-w-cycle-item').value, level('par_level').value], ['pads', '26'], 'what was typed for one item never lands on another');
});

test('a count that is saved is said to be saved also when the levels are refused', async () => {
  const w = await open({ zstock_count_item: {}, zstock_set_policy: { refused: 'A level is a number: 0 or more.' } });
  await w.press('[data-action="cycle"]');
  const s = w.p.$('.zstock-w-cycle-item');
  s.value = 'pads'; s.dispatchEvent(new PageEvent('change', { bubbles: true }));
  w.type('.zstock-w-cycle-count', '3');
  w.type('.zstock-w-cycle-level[data-level="par_level"]', '25');
  await w.press('[data-action="submit-cycle"]');
  assert.match(w.toast(), /The count is saved, the levels are not\. A level is a number/);
  assert.equal(w.p.$('.zstock-w-cycle-count').value, '', 'pressed again, it is not counted twice');
});

test('the supplier list: a row half filled is not sent, a refusal keeps what was typed, a save starts from the new list', async () => {
  let refuse = true;
  const w = await open({
    zstock_get_suppliers: { suppliers: [{ name: 'Example Supply', match: 'orders@supplier.example' }], stamp: 'one' },
    zstock_save_suppliers: (b) => (refuse ? { refused: 'Not a supplier’s address: gmail.com.' } : { suppliers: JSON.parse(b.rows), stamp: 'two', message: 'Saved.' }) });
  await w.press('[data-action="suppliers"]');
  assert.equal(w.p.$('.zstock-w-sup-match').value, 'orders@supplier.example');
  await w.press('[data-sup="add"]');
  const last = (c) => w.p.$$(c)[1];
  w.type(last('.zstock-w-sup-name'), 'Northtown Hardware');
  await w.press('[data-sup="save"]');
  assert.equal(w.of('zstock_save_suppliers').length, 0);
  w.type(last('.zstock-w-sup-match'), 'gmail.com');
  await w.press('[data-sup="save"]');
  assert.match(w.toast(), /gmail\.com/);
  assert.equal(last('.zstock-w-sup-match').value, 'gmail.com');
  refuse = false;
  w.type(last('.zstock-w-sup-match'), '@hardware.example');
  await w.press('[data-sup="save"]');
  await w.press('[data-sup="save"]');
  assert.deepEqual(w.of('zstock_save_suppliers').map((s) => s.seen), ['one', 'one', 'two']);
  assert.equal(JSON.parse(w.of('zstock_save_suppliers')[1].rows).length, 2);
});

test('who has the supplier list and the level boxes', () => {
  assert.match(widget('zdz_owner').html, /data-action="suppliers"/);
  assert.doesNotMatch(widget('zdz_tech').html, /data-action="suppliers"/);
  assert.match(widget('zdz_tech').html, /data-level="par_level"/);
  assert.doesNotMatch(widget('zdz_general').html, /data-level=|data-action="suppliers"/);
});

test('a look in the mail says the server’s words', async () => {
  const w = await open({ zstock_look_in_email: { created: 0, scanned: 4, message: '0 new orders from 4 supplier emails (4 were statements).' } });
  await w.press('[data-action="look-email"]');
  assert.match(w.toast(), /4 were statements/);
});
