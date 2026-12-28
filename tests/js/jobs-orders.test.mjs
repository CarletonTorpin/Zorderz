/**
 * Material orders on the page: what a start says of the estimate, a form being filled in (what was filled in, what the other
 * side has differently, what is typed is kept), the checks, the steps, marking ordered, the PO at the counter, the email, a
 * warranty's original job, shop stock, and the count on the desk.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, Ev } from './support/jobs-dom.mjs';

const APP = 'zorderz-apps/apps/jobs/assets/js/';
const PID = '01J8ZQ4T7M0000000000000001';
const ok = (data) => ({ success: true, data });
const no = (message, more = {}) => ({ success: false, data: { message, ...more } });

const FIELDS = [
  { k: 'item', label: 'Item', type: 'text', options: [], required: true },
  { k: 'color', label: 'Color', type: 'choice', options: [['W', 'White'], ['K', 'Black']] },
  { k: 'high', label: 'Height', type: 'text', options: [], hint: '80 1/2' },
  { k: 'tag', label: 'Tag', type: 'text', options: [], max: 12, same: true },
];
const unit = (more = {}) => ({ k: 'u1', item: 'Alpha lamp', color: 'W', high: '80 1/2', tag: 'Exampleton', src: { item: 'estimate', high: 'estimate', color: 'text' }, line: 0, sig: 'aaaaaaaaaa', ...more });
const order = (more = {}) => ({
  id: 5, form: 'alpha', form_label: 'Alpha lamps', fields: FIELDS, part_fields: [], room: { units: 3, parts: 0 }, paper: {}, status: 'open', stock: false, rev: 1,
  body: { units: [unit()], parts: [], notes: '', kind: 'new', date: '' }, started_by: 'Alex', po: 'PO-1001', po_refusal: '', agreement: '', steps: { first: false, checked: false, ordered: false },
  track: [{ label: 'Sold', state: 'done', said: 'Alex, Mon Jan 5' }, { label: 'Checked', state: 'old', said: 'Jordan, Tue Jan 6: the PO changed (it was PO-1000), check again' }, { label: 'Ordered', state: 'todo', said: 'not yet' }],
  next: 'Compare the lines with the estimate and confirm it.', diff: [], diff_words: '', agreed: false, against: null, checks: [], can_confirm: { seller: true, operator: false }, can_edit: true, can_tick: true, can_order: false, can_undo: false, can_discard: true, can_print: true, order_why: '', ordered_on: '', orig: null, approval: null, ...more,
});
const view = (orders = [], more = {}) => ({ orders, forms: [{ key: 'materials', label: 'Materials list' }, { key: 'alpha', label: 'Alpha lamps' }], kinds: { new: 'New job', addon: 'Add-on', warranty: 'Warranty / service' }, can_start: true, gate: '', po: 'PO-1001', stock: false, us: 'Example Co', customer: 'Casey Exampleton', badge: null, approver: false, today: '2026-01-07', placers: [{ id: 7, name: 'Jordan Hill' }, { id: 8, name: 'Sam Park' }], me: 7, sold_needs: true, ...more });

/** An opened Project with these orders; `act` answers a press ({ op, … }) with a view or a refusal. */
async function hub(v = view(), act = () => undefined, globals = {}) {
  const p = page({
    scripts: [APP + 'project-orders.js', APP + 'projects.js'],
    answers: {
      zdz_jobs_projects_list: ok({ rows: [{ id: PID, code: 'P-1', status: 'open', customer: 'Casey Exampleton', install: {}, orders: {} }] }),
      zdz_jobs_project_detail: () => ok({ project: { id: PID, code: 'P-1', status: 'open', customer_name: 'Casey Exampleton', customer_address: '1 Sample Ln' }, install: { line: 'Unscheduled', status: 'unscheduled' }, jobs: [], people: [], said: null, home: null, gate: null, orders: v }),
      zjob_order_act: act,
    },
    globals: { zjobProjects: { ajaxurl: '/ajax', nonce: 'n1', via: { counter: 'At the counter', phone: 'By phone' } }, ...globals },
  });
  p.doc.body.innerHTML = '<div class="zprj" id="zjob-projects"><div class="zprj-bar"><button class="zprj-tab is-active" data-view="mine">Mine</button><button class="zprj-tab" data-view="desk">Desk<span class="zprj-desk-n" hidden></span></button><input class="zprj-search"></div><div class="zprj-list"></div><div class="zprj-detail" hidden></div><div class="zprj-desk" hidden></div></div>';
  await p.tell('zdz_widgets_rendered');
  await p.click(p.doc.querySelector('.zprj-card'));
  p.sec = () => p.doc.querySelector('.zprj-orders');
  p.on = (sel) => p.sec().querySelector(sel);
  p.press = (act2, more = '') => p.click(p.on('[data-act="' + act2 + '"]' + more));
  p.type = async (el, value) => { el.value = value; el.dispatchEvent(new Ev(el.tagName === 'SELECT' ? 'change' : 'input')); await p.settle(); };
  p.field = (k, i = 0) => p.on('.zprj-in[data-list="units"][data-i="' + i + '"][data-k="' + k + '"]');
  p.said = (id = '5') => p.on('[data-say="' + id + '"]').textContent;
  p.sent = () => p.to('zjob_order_act').map(({ action, nonce, project_id, ...d }) => d);
  return p;
}

test('a start opens the filled-in form and says which lines it used, which it left out and why, and what is on another order', async () => {
  const started = { id: 5, used: 2, left_out: [{ name: 'Shelf <b>', why: 'Not one of this form\'s products.' }], over: 1, also_on: [{ form: 'Materials list', ordered: true, lines: 1 }, { form: 'Beta', ordered: false, lines: 2 }] };
  const p = await hub(view(), (d) => ok({ ...view([order({ body: { units: [unit()], parts: [], notes: '', kind: d.op === 'start' ? 'addon' : 'new', date: '' } })]), told: 0, started }));
  p.on('.zprj-form').value = 'alpha';
  p.on('.zprj-kind').value = 'addon';
  await p.press('start');
  assert.deepEqual(p.sent(), [{ op: 'start', form: 'alpha', why: '', body: '{"kind":"addon"}' }]);
  const info = p.on('.zprj-ord-info').textContent;
  for (const said of ['Filled in from 2 lines of the estimate.', '1 did not fit on one form.', 'Ordered already, on the order "Materials list": 1 of these lines.', 'On the open order "Beta" too: 2 of these lines.', 'Shelf <b>: Not one of this form\'s products.']) { assert.ok(info.includes(said), said); }
  assert.ok(p.on('.zprj-editor'), 'straight to its fields');
  assert.deepEqual(['item', 'color', 'high', 'tag'].map((k) => p.field(k).closest('label').classList.contains('is-src')), [true, true, true, false]);
  assert.equal(p.field('high').closest('label').getAttribute('title'), 'From the estimate');
  assert.equal(p.field('color').closest('label').getAttribute('title'), 'Read from the estimate\'s words');
  assert.equal(p.field('high').getAttribute('placeholder'), '80 1/2');
  await p.press('info-close');
  assert.equal(p.on('.zprj-ord-info'), null);
  assert.ok(p.on('.zprj-editor'), 'the form stays');
});

test('a field that is changed is the person\'s, and one that differs from what the other side confirmed says what theirs was', async () => {
  const against = { who: 'Alex', units: [unit({ high: '80', color: 'K' })], parts: [], notes: '', kind: 'new', date: '' };
  const p = await hub(view([order({ against, body: { units: [unit({ high: '80' }), unit({ k: 'u2' })], parts: [], notes: 'Soon', kind: 'new', date: '' } })]), (d) => ok({ ...view([order({ rev: 2 })]), told: 1 }));
  await p.press('edit');
  assert.equal(p.field('color').closest('label').querySelector('.zprj-ed-was').textContent, 'Alex: Black');
  assert.equal(p.field('high').closest('label').querySelector('.zprj-ed-was'), null);
  assert.ok(p.sec().querySelectorAll('.zprj-ed-row')[1].textContent.includes('not in what Alex confirmed'));
  assert.ok(p.on('.zprj-ed-notes').textContent.includes('Alex: blank'));
  await p.type(p.field('high'), '81');
  const label = p.field('high').closest('label');
  assert.deepEqual([label.classList.contains('is-src'), label.classList.contains('is-diff'), label.querySelector('.zprj-ed-was').textContent], [false, true, 'Alex: 80']);
  await p.type(p.field('high'), '80');
  assert.equal(label.querySelector('.zprj-ed-was'), null);
  await p.press('save');
  const body = JSON.parse(p.sent()[0].body);
  assert.deepEqual([p.sent()[0].rev, body.units[0].high, body.units[0].src, body.notes], ['1', '80', { item: 'estimate', color: 'text' }, 'Soon']);
  assert.equal(p.on('.zprj-editor'), null);
  assert.equal(p.said(), 'Saved. One person was told.');
});

test('a new line has what every line says, and there are never more than the form holds', async () => {
  const p = await hub(view([order()]));
  await p.press('edit');
  await p.press('ed-add');
  assert.deepEqual([p.field('tag', 1).value, p.field('item', 1).value], ['Exampleton', '']);
  await p.press('ed-add');
  assert.equal(p.on('[data-act="ed-add"]'), null, 'three is all it holds');
  await p.press('ed-del', '[data-i="1"]');
  assert.ok(p.on('[data-act="ed-add"]'));
  await p.press('ed-cancel');
  assert.equal(p.on('[data-act="ed-cancel"]').textContent, 'Yes, drop what I typed', 'asked first');
  await p.press('ed-cancel');
  assert.equal(p.on('.zprj-editor'), null);
  assert.equal(p.sent().length, 0);
});

test('somebody else saved it meanwhile: what was typed stays, and the person decides', async () => {
  const theirs = order({ rev: 2, body: { units: [unit({ high: '90' })], parts: [], notes: 'Theirs', kind: 'new', date: '' } });
  let raced = true;
  const p = await hub(view([order()]), (d) => {
    if (d.op === 'save' && raced) { raced = false; return no('Someone else changed this order a moment ago. Look at it again.', { raced: true }); }
    return ok(view([d.op === 'save' ? order({ rev: 3 }) : theirs]));
  });
  await p.press('edit');
  await p.type(p.field('high'), '81');
  await p.press('save');
  assert.deepEqual(p.sent().map((d) => d.op), ['save', 'view']);
  assert.ok(p.on('.zprj-ord-stale'));
  assert.equal(p.field('high').value, '81');
  assert.equal(p.on('[data-act="save"]'), null, 'not saved without an answer');
  await p.press('ed-mine');
  assert.deepEqual([p.sent()[2].op, p.sent()[2].rev, JSON.parse(p.sent()[2].body).units[0].high], ['save', '2', '81']);
  assert.equal(p.on('.zprj-editor'), null);
});

test('what is typed while a save is on its way is not lost, and is not confirmed', async () => {
  let answer;
  const p = await hub(view([order()]), (d) => { answer(); return ok(view([order({ rev: 2 })])); });
  await p.press('edit');
  const field = p.field('high');
  answer = () => { field.value = '99'; field.dispatchEvent(new Ev('input')); };
  await p.click(p.on('[data-act="save-confirm"]'));
  assert.deepEqual(p.sent().map((d) => d.op), ['save']);
  assert.equal(p.field('high').value, '99');
  assert.equal(p.on('.zprj-ord-stale'), null);
  answer = () => {};
  await p.press('save');
  assert.deepEqual([p.sent()[1].rev, JSON.parse(p.sent()[1].body).units[0].high], ['2', '99']);
});

test('save and confirm: both sides one after the other, on the order as it then stands', async () => {
  let rev = 1;
  const p = await hub(view([order({ can_confirm: { seller: true, operator: true } })]), (d) => { if (d.op === 'save') { rev = 2; } return ok({ ...view([order({ rev, can_confirm: { seller: true, operator: true }, steps: { first: d.side === 'seller' || d.side === 'operator', checked: d.side === 'operator' } })]), told: d.op === 'confirm' ? 2 : 0 }); });
  await p.press('edit');
  assert.equal(p.on('[data-act="save-confirm"]').textContent, 'Save and confirm: as sold + as checked');
  await p.press('save-confirm');
  assert.deepEqual(p.sent().map((d) => [d.op, d.side, d.rev]), [['save', undefined, '1'], ['confirm', 'seller', '2'], ['confirm', 'operator', '2']]);
  assert.equal(p.said(), 'Confirmed: as sold + as checked. 2 people were told.');
  assert.equal(p.on('[data-act="confirm"]'), null, 'both stand');
});

test('the steps with names and days; what the server sends is text', async () => {
  const p = await hub(view([order({ diff_words: 'Item 1 height: "80" -> "81".' })]));
  assert.deepEqual(p.sec().querySelectorAll('.zprj-track li').map((x) => [x.className, x.textContent]), [['is-done', 'Sold Alex, Mon Jan 5'], ['is-old', 'Checked Jordan, Tue Jan 6: the PO changed (it was PO-1000), check again'], ['is-todo', 'Ordered not yet']]);
  assert.ok(p.sec().textContent.includes('The two confirmations differ: Item 1 height: "80" -> "81".'));
  assert.ok(p.sec().textContent.includes('Alpha lamp \u00b7 White \u00b7 80 1/2 \u00b7 Exampleton'), 'a choice by its name');
});

test('a check is ticked, answered in words, and taken back', async () => {
  const c = (key, why, done) => ({ key, name: '', why, ...(done ? { done } : {}) });
  let list = [c('k1', '1 line has no size yet.'), c('k2', 'Is the clamp on it?')];
  const p = await hub(view([order({ checks: list })]), (d) => {
    list = list.map((x) => (x.key !== d.key ? x : c(x.key, x.why, d.do === 'undo' ? null : { state: d.do === 'answer' ? 'answered' : 'done', note: d.note, by: 'Jordan', at: 'Wed Jan 7' })));
    return ok(view([order({ checks: list })]));
  });
  assert.equal(p.on('.zprj-checks').querySelector('b').textContent, 'Check before you confirm (2)');
  await p.press('chk-done', '[data-key="k1"]');
  assert.equal(p.on('.zprj-checks').querySelector('b').textContent, 'Check before you confirm (1 of 2)');
  assert.ok(p.on('.zprj-checks li.is-done').textContent.includes('Jordan, Wed Jan 7'));
  await p.press('chk-answer', '[data-key="k2"]');
  await p.type(p.on('.zprj-check-in'), 'Yes, <two>');
  await p.press('chk-save');
  assert.deepEqual(p.sent()[1], { op: 'check', order_id: '5', key: 'k2', do: 'answer', note: 'Yes, <two>' });
  assert.equal(p.on('.zprj-checks').querySelector('b').textContent, 'All checked');
  assert.ok(p.on('.zprj-checks').textContent.includes('Answer: Yes, <two>'));
  await p.press('chk-undo', '[data-key="k1"]');
  assert.equal(p.sent()[2].do, 'undo');
});

test('marking ordered asks how, and says who and on which day; taken back, it remembers the day', async () => {
  const p = await hub(view([order({ can_order: true })]), (d) => ok({ ...view([d.op === 'ordered' ? order({ status: 'ordered', can_order: false, can_undo: true, ordered_on: d.on }) : order({ can_order: true })]), told: 0 }));
  assert.deepEqual([p.on('.zprj-by').querySelectorAll('option').length, p.on('.zprj-on').value, p.on('.zprj-on').getAttribute('max')], [2, '2026-01-07', '2026-01-07']);
  p.on('.zprj-by').value = '8';
  p.on('.zprj-via').value = '';
  await p.press('ordered');
  assert.equal(p.said(), 'Pick how it was placed.');
  assert.equal(p.sent().length, 0);
  p.on('.zprj-via').value = 'counter';
  p.on('.zprj-on').value = '2026-01-05';
  await p.press('ordered');
  assert.deepEqual(p.sent()[0], { op: 'ordered', order_id: '5', rev: '1', via: 'counter', placed_by: '8', on: '2026-01-05' });
  assert.equal(p.said(), 'Marked ordered.');
  await p.press('undo');
  assert.equal(p.on('.zprj-on').value, '2026-01-05');
});

test('the PO in large type, closed by a press or the Escape key', async () => {
  const keys = [];
  const p = await hub(view([order()]), undefined, { addEventListener: (t, f) => keys.push(f), removeEventListener: (t, f) => keys.splice(keys.indexOf(f), 1) });
  const at = p.on('[data-act="counter"]');
  at.focus();
  await p.click(at);
  const sheet = p.doc.getElementById('zprj-counter');
  assert.deepEqual([sheet.querySelector('.zprj-counter-n').textContent, sheet.getAttribute('aria-modal')], ['PO-1001', 'true']);
  assert.ok(sheet.textContent.includes('Example Co \u00b7 Casey Exampleton'));
  assert.equal(p.w.ZJOBProjectOrders.busy(), true, 'nothing is drawn under it');
  keys[0](new Ev('keydown', { key: 'Escape' }));
  assert.equal(p.doc.getElementById('zprj-counter'), null);
  assert.equal(p.doc.activeElement, at);
  assert.equal(keys.length, 0);
  const held = await hub(view([], { gate: 'Not accepted yet.' }));
  assert.equal(held.on('[data-act="counter"]').disabled, true, 'not to show before it may be ordered');
});

test('the email: a draft with the form on it, or the words and the file when there is no mailbox', async () => {
  let r = { ok: true, link: 'https://outlook.office.com/mail/drafts/D1', name: 'Order PO-1001.pdf', problems: [], file: 'blob:1' };
  const asked = [];
  const ZJOBOrderPaper = { xlsxUrl: () => '/x', pdf: async () => ({}), email: async (id, kind) => { asked.push([id, kind]); return r; } };
  const p = await hub(view([order({ paper: { pdf: true, xlsx: false, email: 'pdf' } })]), undefined, { ZJOBOrderPaper });
  await p.press('email');
  assert.deepEqual(asked, [['5', 'pdf']]);
  assert.ok(p.said().includes('Nothing was sent: read it and send it from your mailbox.'));
  assert.equal(p.on('[data-say="5"]').querySelector('a').getAttribute('href'), r.link);
  r = { ok: false, why: 'Connect your email in the Email app.', name: 'Order PO-1001.pdf', file: 'blob:1', draft: true, problems: ['"Notes" is too long.'], mail: { to: 'orders@example.com', subject: 'PO "1001" & more', body: 'Hello,\nour order' } };
  await p.press('email');
  const a = p.on('[data-say="5"]').querySelectorAll('a').map((x) => x.getAttribute('href'));
  assert.deepEqual(a, ['mailto:orders@example.com?subject=PO%20%221001%22%20%26%20more&body=Hello%2C%0Aour%20order', 'blob:1']);
  assert.ok(p.said().includes('marked DRAFT') && p.said().includes('"Notes" is too long.'));
  r = { ok: true, link: 'javascript:alert(1)', name: 'x', problems: [], file: '' };
  await p.press('email');
  assert.equal(p.on('[data-say="5"]').querySelector('a'), null);
  const held = await hub(view([order({ agreement: 'Not accepted yet.', paper: { pdf: true, xlsx: true, email: 'pdf' } })]), undefined, { ZJOBOrderPaper });
  assert.deepEqual(['email', 'pdf', 'xlsx'].map((k) => held.on('[data-act="' + k + '"]').disabled), [true, true, true]);
});

test('a warranty order names its original job', async () => {
  const w = (more = {}) => order({ body: { units: [unit()], parts: [], notes: '', kind: 'warranty', date: '' }, ...more });
  const TWO = '01J8ZQ4T7M0000000000000002';
  const p = await hub(view([w()]), (d) => (d.op === 'find' ? ok({ found: [{ id: TWO, code: 'P-0900', customer: 'Casey <b>', address: '1 Sample Ln' }] }) : ok(view([w({ orig: d.orig ? { code: 'P-0900' } : null, po: 'PO-0900' })]))));
  p.on('.zprj-orig-in').value = '0900';
  await p.press('orig-find');
  assert.equal(p.sent()[0].words, '0900');
  await p.press('orig', '[data-orig="' + TWO + '"]');
  assert.deepEqual(p.sent()[1], { op: 'orig', order_id: '5', orig: TWO });
  assert.ok(p.on('.zprj-ord-orig').textContent.includes('This one names P-0900.'));
  await p.press('orig', '[data-orig=""]');
  assert.equal(p.sent()[2].orig, '');
  const plain = await hub(view([order()]));
  assert.equal(plain.on('.zprj-ord-orig'), null);
  await plain.press('edit');
  await plain.type(plain.on('[data-list="kind"]'), 'warranty');
  assert.ok(plain.on('.zprj-ord-orig').textContent.includes('Save first'));
});

test('what the supplier charges, only when the server sends it', async () => {
  const cost = { units: { u1: { each: 10.5, total: 21, several: false }, u2: { each: null, several: true }, u3: { each: null, several: false } }, parts: {}, total: 21, missing: 2, source: 'list-1' };
  const units = [unit(), unit({ k: 'u2' }), unit({ k: 'u3' })];
  const p = await hub(view([order({ cost, body: { units, parts: [], notes: '', kind: 'new', date: '' } })]));
  assert.ok(p.on('.zprj-ord-cost').textContent.includes('What the supplier charges: 21.00 \u00b7 2 without a cost in the price book'));
  assert.deepEqual(p.sec().querySelectorAll('.zprj-units li').map((x) => x.querySelector('.zprj-meta').textContent), ['10.50 each', 'several costs for this code', 'no cost in the price book']);
  assert.equal((await hub(view([order()]))).on('.zprj-ord-cost'), null);
});

test('shop stock is asked for with a reason and declined with one; the desk\'s tab carries the count', async () => {
  const stock = (orders, more = {}) => view(orders, { stock: true, po: '', customer: '', approver: true, badge: { n: 2, says: '1 request for shop stock to answer, 1 supplier invoice to match' }, ...more });
  const o = order({ stock: true, po: '', po_refusal: 'A shop-stock order needs an approver\'s yes first.', can_confirm: { seller: false, operator: false }, approval: { state: 'asked', changed: false, why: 'We ran out', asked_by: 'Jordan', answer: '' } });
  const p = page({
    scripts: [APP + 'project-orders.js', APP + 'projects.js'],
    answers: { zdz_jobs_projects_list: ok({ rows: [] }), zjob_materials_desk: ok({ stock: stock([o]), invoices: null, company: null, badge: { n: 3, says: 'three' } }), zjob_order_act: (d) => ok({ ...stock([order({ ...o, approval: { state: 'declined', changed: false, why: 'We ran out', asked_by: 'Jordan', answer: d.answer } })], { badge: { n: 0, says: '' } }), told: 1, ...(d.op === 'start' ? { started: { id: 5, used: 0, left_out: [], over: 0, also_on: [] } } : {}) }) },
    globals: { zjobProjects: { ajaxurl: '/ajax', nonce: 'n1' } },
  });
  p.doc.body.innerHTML = '<div class="zprj" id="zjob-projects"><div class="zprj-bar"><button class="zprj-tab is-active" data-view="mine">Mine</button><button class="zprj-tab" data-view="desk">Desk<span class="zprj-desk-n" hidden></span></button><input class="zprj-search"></div><div class="zprj-list"></div><div class="zprj-detail" hidden></div><div class="zprj-desk" hidden></div></div>';
  await p.tell('zdz_widgets_rendered');
  await p.click(p.doc.querySelector('[data-view="desk"]'));
  const n = p.doc.querySelector('.zprj-desk-n');
  assert.deepEqual([n.textContent, n.hidden, n.getAttribute('aria-label')], ['3', false, 'three']);
  const sec = () => p.doc.querySelector('.zprj-orders');
  assert.ok(sec().textContent.includes('Asked for by Jordan: We ran out'));
  await p.click(sec().querySelector('[data-act="start"]'));
  assert.ok(sec().querySelector('[data-say=""]').textContent.includes('Say why the shop needs this stock'));
  await p.click(sec().querySelector('[data-act="approve"][data-yes=""]'));
  assert.ok(sec().querySelector('[data-say="5"]').textContent.includes('Say why it is declined'));
  assert.equal(p.to('zjob_order_act').length, 0);
  sec().querySelector('.zprj-apv-why').value = 'Too many';
  await p.click(sec().querySelector('[data-act="approve"][data-yes=""]'));
  assert.deepEqual([p.to('zjob_order_act')[0].yes, p.to('zjob_order_act')[0].answer, p.to('zjob_order_act')[0].rev], ['', 'Too many', '1']);
  assert.equal(sec().querySelector('[data-say="5"]').textContent, 'Declined. One person was told.');
  assert.ok(sec().textContent.includes('Declined. Too many'));
  assert.equal(n.hidden, true, 'nothing waits any more');
  sec().querySelector('.zprj-reason').value = 'We ran out of lamps';
  await p.click(sec().querySelector('[data-act="start"]'));
  assert.equal(p.to('zjob_order_act')[1].why, 'We ran out of lamps');
  assert.equal(sec().querySelector('[data-say=""]').textContent, 'One person was told.');
  assert.equal(sec().querySelector('.zprj-ord-info'), null, 'no estimate, so nothing to say of its lines');
});

test('throwing an order away is asked twice', async () => {
  const p = await hub(view([order()]), () => ok(view([])));
  await p.press('discard');
  assert.equal(p.sent().length, 0);
  assert.equal(p.on('[data-act="discard"]').textContent, 'Yes, discard this order');
  await p.press('discard');
  assert.deepEqual(p.sent()[0], { op: 'discard', order_id: '5' });
  assert.equal(p.on('.zprj-order'), null);
});
