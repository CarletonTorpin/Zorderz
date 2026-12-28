/*
 * "Log a repair", the homeowner of an opened Project, and "Recent activity" (part-repair.js, part-homes.js, part-activity.js):
 * a late answer never lands on other photos, a second press saves nothing twice, and what was typed outlives its sheet.
 * Run: node --test tests/js/jobs-repair.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { page, El } from './support/jobs-dom.mjs';

const JS = 'zorderz-apps/apps/jobs/assets/js/';
const PHOTOS = {
  photos: [
    { media_id: 3, thumb: '/t/3', at: '2026-10-14 10:20:00', fix: 'none', on: '' },
    { media_id: 2, thumb: '/t/2', at: '2026-10-14 09:05:00', fix: 'good', on: '' },
    { media_id: 1, thumb: '/t/1', at: '2026-10-14 09:00:00', fix: 'good', on: 'PRJ-7' },
  ],
  visits: [{ from: '2026-10-14 10:20:00', to: '2026-10-14 10:20:00', media_ids: [3] }, { from: '2026-10-14 09:00:00', to: '2026-10-14 09:05:00', media_ids: [2, 1] }],
  products: [{ slug: 'lamp', label: 'Hall lamp' }], work: [{ slug: 'cord', label: 'New cord' }, { slug: 'paint', label: 'Painted' }], max: 2,
};
const HOUSE = { houses: [{ key: 'h1', street: '12 Sample St', verdict: 'match', distance_m: 20 }], more: 0, fix: 'good', fix_m: 8 };

function field(answers = {}, cfg = {}) {
  const sheets = [], toasts = [], launched = [], refreshed = [];
  const globals = { zjobProjects: { ajaxurl: '/ajax', nonce: 'n', canRepair: true, words: {}, ...cfg }, ZJOBProjects: { refresh: (id) => refreshed.push(id) } };
  const p = page({ answers: { zjob_repair_photos: { success: true, data: PHOTOS }, zjob_repair_houses: { success: true, data: HOUSE }, ...answers }, globals });
  p.w.ZDZ = { units: () => 'metric', ui: {
    toast: (t) => toasts.push(t),
    sheet: (o) => {
      const body = p.doc.body.appendChild(new El(p.doc, 'div'));
      body.innerHTML = o.body;
      const s = { body, open: true, close: () => { if (s.open) { s.open = false; p.doc.body.removeChild(body); o.onClose('api'); } } };
      sheets.push(s);
      return s;
    } } };
  const root = p.doc.body.appendChild(new El(p.doc, 'div'));
  root.setAttribute('id', 'zjob-projects');
  root.innerHTML = '<div class="zprj-bar"></div>';
  p.doc.addEventListener('zdz_app_launch', (e) => launched.push(e.detail));
  const sheet = () => sheets[sheets.length - 1];
  const b = (kind, v = '') => sheet().body.querySelectorAll('[data-rep="' + kind + '"]').filter((x) => (x.getAttribute('data-v') || '') === String(v))[0];
  const type = (name, words) => { const box = sheet().body.querySelector('[data-rep-f="' + name + '"]'); box.value = words; box.dispatchEvent({ type: 'input', target: box }); };
  return { p, root, sheets, toasts, launched, refreshed, sheet, b, type, says: () => sheet().body.querySelector('[data-rep-msg]').textContent };
}
async function run(x, ...files) {
  const { readFileSync } = await import('node:fs');
  const vm = await import('node:vm');
  files.forEach((f) => vm.runInContext(readFileSync(new URL('../../' + JS + f, import.meta.url), 'utf8'), x.p.w, { filename: f }));
  await x.p.tell('zdz_widgets_rendered');
}

test('the button is there once, and only for somebody who may log one', async () => {
  const x = field();
  await run(x, 'part-repair.js');
  await x.p.tell('zdz_widgets_rendered');
  assert.equal(x.root.querySelectorAll('.zprj-rep-open').length, 1);
  const no = field({}, { canRepair: false });
  await run(no, 'part-repair.js');
  assert.equal(no.root.querySelectorAll('.zprj-rep-open').length, 0);
  const pv = field({}, { readOnly: true });
  await run(pv, 'part-repair.js', 'part-activity.js');
  assert.equal(pv.root.querySelectorAll('button').length, 0, 'nothing where the page only shows');
});

test('from photos: a visit picked, its house found, saved once, and the Project opened', async () => {
  let go;
  const x = field({ zjob_log_repair: () => go });
  await run(x, 'part-repair.js');
  await x.p.click(x.root.querySelector('.zprj-rep-open'));
  assert.ok(x.b('photo', 1).disabled, 'a photo that is on a repair cannot be picked');
  await x.p.click(x.b('visit', 1));
  assert.equal(x.p.to('zjob_repair_houses').length, 0, 'not asked at every tap');
  await x.p.pass(500);
  assert.equal(x.p.to('zjob_repair_houses')[0].media_ids, '2', 'the free photo of the visit');
  assert.equal(x.b('house', 'h1').getAttribute('aria-checked'), 'true', 'a house they were at is picked');
  await x.p.click(x.b('save'));
  assert.equal(x.says(), 'Tap what you repaired.');
  await x.p.click(x.b('product', 'lamp'));
  await x.p.click(x.b('did', 'cord'));
  x.type('note', 'Shut <well>');
  go = { success: false, data: { message: 'No room' } };
  await x.p.click(x.b('save'));
  assert.equal(x.says(), 'No room');
  go = { success: true, data: { project_id: '01J0000000000000000000000A', joined: true } };
  await x.p.click(x.b('save'));
  const [a, b] = x.p.to('zjob_log_repair');
  assert.deepEqual([a.media_ids, a.house, a.street, a.product, a.work, a.note], ['2', 'h1', '', 'lamp', 'cord', 'Shut <well>']);
  assert.equal(a.token, b.token, 'the same words carry the same token');
  assert.equal(x.sheet().open, false);
  assert.deepEqual(x.toasts, ['Saved, with this home\'s history.']);
  assert.equal(x.launched[0].options.project_id, '01J0000000000000000000000A');
  assert.deepEqual(x.refreshed, ['']);
});

test('two quick presses are one repair', async () => {
  let done;
  const x = field();
  x.p.w.fetch = ((was) => (url, o) => (Object.fromEntries(o.body.entries()).action === 'zjob_log_repair' ? (x.sent = (x.sent || 0) + 1, new Promise((r) => { done = () => r({ json: async () => ({ success: true, data: { project_id: 'A' } }) }); })) : was(url, o)))(x.p.w.fetch);
  await run(x, 'part-repair.js');
  await x.p.click(x.root.querySelector('.zprj-rep-open'));
  await x.p.click(x.b('way', 'typed'));
  await x.p.click(x.b('save'));
  assert.match(x.says(), /whose house/);
  x.type('customer', 'Quinn'); x.type('street', '5 Example Rd'); x.type('what', 'Lamp out');
  await x.p.click(x.b('save'));
  await x.p.click(x.b('save'));
  assert.equal(x.sent, 1);
  x.sheet().close();                       // closed while it was on its way: it is still saved, and nothing jumps open
  done(); await x.p.settle();
  assert.deepEqual([x.toasts.length, x.launched.length], [1, 0]);
});

test('an answer for photos that are no longer picked is dropped', async () => {
  const waiting = [];
  const x = field();
  x.p.w.fetch = ((was) => (url, o) => { const d = Object.fromEntries(o.body.entries()); return d.action === 'zjob_repair_houses' ? new Promise((r) => waiting.push([d.media_ids, (data) => r({ json: async () => ({ success: true, data }) })])) : was(url, o); })(x.p.w.fetch);
  await run(x, 'part-repair.js');
  await x.p.click(x.root.querySelector('.zprj-rep-open'));
  await x.p.click(x.b('photo', 2));
  await x.p.pass(600);
  await x.p.click(x.b('photo', 3));
  await x.p.pass(600);
  assert.deepEqual(waiting.map((w) => w[0]), ['2', '2,3']);
  waiting[1][1]({ houses: [], more: 1, fix: 'none' });
  await x.p.settle();
  waiting[0][1](HOUSE);
  await x.p.settle();
  assert.equal(x.b('house', 'h1'), undefined);
  assert.match(x.sheet().body.textContent, /No house you have worked at and may see/);
  await x.p.click(x.b('save'));
  assert.equal(x.says(), 'Type the street, or pick a house.');
  await x.p.click(x.b('photo', 3));
  await x.p.click(x.b('photo', 2));
  assert.match(x.sheet().body.textContent, /Pick photos first/);
});

test('what was picked and typed is there again after the sheet was closed, and goes when asked', async () => {
  const x = field();
  await run(x, 'part-repair.js');
  await x.p.click(x.root.querySelector('.zprj-rep-open'));
  await x.p.click(x.b('way', 'typed'));
  x.type('what', 'Lamp out');
  x.sheet().close();
  await x.p.click(x.root.querySelector('.zprj-rep-open'));
  assert.equal(x.sheet().body.querySelector('[data-rep-f="what"]').textContent, 'Lamp out');
  assert.match(x.sheet().body.textContent, /still here/);
  await x.p.click(x.b('fresh'));
  await x.p.click(x.b('way', 'typed'));
  assert.equal(x.sheet().body.querySelector('[data-rep-f="what"]').textContent, '');
});

test('without lists the words are typed; without photos the other way is offered', async () => {
  const x = field({ zjob_repair_photos: { success: true, data: { ...PHOTOS, products: [], work: [] } } });
  await run(x, 'part-repair.js');
  await x.p.click(x.root.querySelector('.zprj-rep-open'));
  await x.p.click(x.b('photo', 2));
  await x.p.pass(500);
  await x.p.click(x.b('save'));
  assert.equal(x.says(), 'Say what you repaired.');
  const none = field({ zjob_repair_photos: { success: true, data: { photos: [], visits: [], products: [], work: [], max: 6 } } });
  await run(none, 'part-repair.js');
  await none.p.click(none.root.querySelector('.zprj-rep-open'));
  assert.match(none.sheet().body.textContent, /No photos from you today yet/);
  assert.ok(none.b('way', 'typed'));
});

const ctx = (over = {}) => ({ id: 'P1', d: {}, readOnly: false, esc: (s) => String(s == null ? '' : s).replace(/</g, '&lt;').replace(/"/g, '&quot;'), word: (k, plain) => plain, asked: [], opened: [], read: 0, ...over });

test('a home\'s tabs open the others, keep the follow up line, and an administrator takes one out', async () => {
  const x = field();
  await run(x, 'part-homes.js');
  const part = x.p.w.zjobProjectParts.find((q) => q.name === 'homes');
  let answer = { success: false, data: { message: 'Not now' } };
  const c = ctx({ d: { home: { parts: [{ id: 'P2', follow: { line: 'Call them', due: true } }] } } });
  c.post = async (action, data) => { c.asked.push([action, data]); return answer; };
  c.open = (id) => c.opened.push(id);
  c.refresh = () => { c.read++; };
  c.reload = () => { c.listed = true; };
  const data = { tabs: [{ id: 'P1', name: 'Estimate 2', sub: 'Open', on: true }, { id: 'P2', name: 'Estimate <1>', sub: '', on: false }], more: 0, places: [{ id: 'P9', address: '80 Example Ave' }], split: false, can_split: true, invoices: [{ number: '7', day: 'Oct 1, 2026', amount: '$5.00', due: '', status: 'Paid' }], inv_note: 'All' };
  const el = x.p.doc.body.appendChild(new El(x.p.doc, 'div'));
  el.innerHTML = part.html(data, c);
  assert.match(el.textContent, /Call them/);
  assert.match(el.textContent, /Estimate <1>/);
  part.mount(el, data, c);
  await x.p.click(el.querySelector('[data-home-open="P2"]'));
  assert.deepEqual(c.opened, ['P2']);
  await x.p.click(el.querySelector('[data-home-apart]'));
  assert.equal(el.querySelector('[data-home-msg]').textContent, 'Not now');
  answer = { success: true };
  await x.p.click(el.querySelector('[data-home-apart]'));
  await x.p.click(el.querySelector('[data-home-apart]'));
  assert.deepEqual([c.asked.length, c.read], [2, 1], 'a press while it is on its way does nothing');
  assert.ok(c.listed, 'the list is read again too: it may show another card now');
  assert.doesNotMatch(part.html({ ...data, can_split: false }, ctx()), /data-home-apart/);
  assert.doesNotMatch(part.html(data, ctx({ readOnly: true })), /data-home-apart/);
  assert.equal(part.html({ tabs: [], places: [], split: false, can_split: true, invoices: null }, ctx()), '', 'nothing to say, no box');
});

test('an opened repair says what was done; joining it is asked once', async () => {
  const x = field();
  await run(x, 'part-repair.js');
  const part = x.p.w.zjobProjectParts.find((q) => q.name === 'repair');
  const c = ctx({ post: async (a, d) => { c.asked.push([a, d]); return { success: true }; }, refresh: () => { c.read++; } });
  const data = { did: 'Hall lamp - New cord', said: 'Shut <well>', by: 'Sam', day: 'Tue Oct 14', joined: false, why: 'The photos have no location.', can_join: true, name: '', homes: [{ id: 'P5', street: '12 Sample St', about: 'PRJ-5' }] };
  const el = x.p.doc.body.appendChild(new El(x.p.doc, 'div'));
  el.innerHTML = part.html(data, c);
  assert.match(el.textContent, /Repaired by Sam, Tue Oct 14/);
  assert.match(el.textContent, /Shut <well>/);
  part.mount(el, data, c);
  await x.p.click(el.querySelector('[data-rep-join]'));
  await x.p.click(el.querySelector('[data-rep-join]'));
  assert.deepEqual(JSON.parse(JSON.stringify(c.asked)), [['zjob_repair_join', { project_id: 'P1', to: 'P5' }]]);
  assert.equal(part.html(null, c), '');
  assert.match(part.card({ line: 'Repair: <b>' }, {}, c), /Repair: &lt;b>/);
});

test('recent activity: a person is chosen, a photo opens in the viewer, its Project in the hub, and a late answer is dropped', async () => {
  const seen = [];
  const slow = [];
  const item = (id, more = {}) => ({ media_id: id, url: '/m/' + id, thumb_url: '/t/' + id, title: 'Photo <' + id + '>', doc: false, photographer: 'Sam', app: 'Camera', captured_at: '2026-10-14 09:00:00', projects: [], ...more });
  const x = field({ zjob_recent_activity: (d) => ({ success: true, data: { items: d.offset === '0' ? [item(1), item(2, { doc: true }), item(3, { projects: [{ id: 'P1', code: 'PRJ-1', street: '12 Sample St' }] })] : [item(3), item(4)], people: [{ id: 45, name: 'Sam', n: 4 }], who: +d.user, title: 'Everyone', more: d.offset === '0' } }) });
  x.p.w.ZJOBPhotos = { view: (items, i) => { seen.push([items.map((q) => q.media_id), i]); return true; } };
  await run(x, 'part-activity.js');
  await x.p.click(x.root.querySelector('.zprj-act-open'));
  const body = x.sheet().body;
  assert.equal(body.querySelectorAll('.zprj-act-row').length, 3);
  const e = await x.p.click(body.querySelectorAll('[data-act-photo]')[1]);
  assert.ok(e.defaultPrevented);
  assert.deepEqual(JSON.parse(JSON.stringify(seen)), [[[1, 3], 1]], 'the photos of the list, without the papers');
  await x.p.click(body.querySelector('[data-act-more]'));
  assert.equal(body.querySelectorAll('.zprj-act-row').length, 4, 'one that came twice is there once');
  const was = x.p.w.fetch;
  x.p.w.fetch = () => new Promise((r) => slow.push(r));
  const sel = body.querySelector('[data-act-who]');
  sel.value = '45'; sel.dispatchEvent({ type: 'change' });
  sel.value = '0'; sel.dispatchEvent({ type: 'change' });
  const reply = (title) => ({ json: async () => ({ success: true, data: { items: [], people: [], who: 0, title, more: false } }) });
  slow[1](reply('Second')); await x.p.settle();
  slow[0](reply('First')); await x.p.settle();
  assert.match(body.textContent, /Second/);
  x.p.w.fetch = was;
  await x.p.click(x.root.querySelector('.zprj-act-open'));
  await x.p.click(x.sheet().body.querySelector('[data-act-project]'));
  assert.equal(x.launched[0].options.project_id, 'P1');
  assert.equal(x.sheet().open, false);
});
