/**
 * Team Roles on the page: the company's vehicles on a person's page and in the administrator's list, and the page as an
 * account in Privacy View has it (its three requests, its made-up rows, its own test vehicles).
 *
 * Run: node --test tests/js/team-roles-vehicles.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, settle } from './support/team-roles-page.mjs';

const KINDS = { truck: 'Truck', van: 'Van', car: 'Car', trailer: 'Trailer' };
const ABILITIES = [{ key: 'drive', label: 'Drive a company vehicle', group: 'task', group_label: 'Tasks' }, { key: 'old', label: 'Old task', group: 'task', group_label: 'Tasks', retired: true }];
const v = (key, name, over = {}) => ({ key, cell: 'vehicle:' + key, kind: 'trailer', kind_label: 'Trailer', name, brand: '', length_ft: 0, length: '', on: true, ...over });

/** What an administrator's page is sent. */
const admin = (over = {}) => ({
  canEdit: true, scope: 'everyone', abilities: ABILITIES, groups: [{ key: 'task', label: 'Tasks' }], types: [], roles: [], migration: null,
  people: [{ id: 11, name: 'Alex', initials: 'AA', me: false, cells: {} }, { id: 12, name: 'Jordan', initials: 'JJ', me: false, cells: [] }],
  vehicles: {
    kinds: KINDS, general: { key: 'drive', label: 'Drive a company vehicle', add: 'Drive a company vehicle' },
    list: [v('big', 'Big trailer', { brand: 'Example Co', length_ft: 20, length: '20 ft', assigned_to: 0, assigned_name: '' }), v('side', 'Side <trailer>', { assigned_to: 99, assigned_name: 'Robin' })],
    may: { 11: { big: { can: true, why: 'Marked Can for "Drive a company vehicle".' }, side: { can: false, why: 'Side <trailer> is assigned to someone else.' } }, 12: { big: { can: false, why: 'Not marked Can for "Drive a company vehicle".' }, side: { can: false, why: 'Side <trailer> is assigned to someone else.' } } },
  },
  ...over,
});
/** What a salesperson's page is sent; a crew lead's has a second row. */
const staff = (crew) => ({
  ...admin(), canEdit: false, scope: crew ? 'crew' : 'self',
  people: [{ id: 11, name: 'Alex', initials: 'AA', me: true, cells: {} }, ...(crew ? [{ id: 12, name: 'Jordan', initials: 'JJ', me: false, cells: {} }] : [])],
  vehicles: { kinds: KINDS, general: { key: '', label: 'Drive a company vehicle', add: '' }, list: [v('big', 'Big trailer', { assigned: '' }), v('side', 'Side trailer', { assigned: 'someone' })], may: { 11: { big: { can: true, why: 'Marked Can for Big trailer.' }, side: { can: false, why: 'Side trailer is assigned to someone else.' } } } },
});
async function open(answers, opts = {}) {
  const p = page({ answers, ...opts });
  await settle();
  return p;
}
const row = (p, key) => p.document.querySelector('[data-vrow="' + key + '"]');

/* ------------------------------------------------------------------ on a person's page */

test('an administrator reads what a person may take and why, and marks it', async () => {
  let answer = { can: false, level: 'cannot', why: 'Marked Can\'t for Big trailer.' };
  const p = await open({ grid: admin(), cell: (b) => ({ changed: true, cell: b.level === 'unset' ? null : { level: b.level, note: '', since: '', by: 'Casey', at: '2026-11-20' }, answer }) });
  assert.match(p.text(row(p, 'big')), /^Big trailer · Example Co May take it\. Marked Can for "Drive a company vehicle"\./);
  assert.match(p.text(row(p, 'side')), /^Side <trailer> May not take it\. Side <trailer> is assigned to someone else\./, 'a name is shown as text');
  assert.match(p.text(p.document.querySelector('.zro-vehicles-rule')), /Otherwise a mark here decides, and with no mark, “Drive a company vehicle” does\.$/);
  assert.equal(row(p, 'big').querySelector('[aria-pressed="true"]').getAttribute('data-vset'), 'unset', 'no mark: by the rule');
  await p.press('[data-vrow="big"] [data-vset="cannot"]');
  assert.deepEqual(p.sent().map((a) => [a.path, a.body]), [['cell', { user: 11, ability: 'vehicle:big', level: 'cannot' }]]);
  assert.match(p.text(row(p, 'big')), /May not take it\. Marked Can't for Big trailer\./, 'the row says so at once');
  assert.equal(p.document.activeElement.getAttribute('data-vset'), 'cannot', 'focus stays on the button');
  assert.equal(p.document.activeElement.getAttribute('aria-pressed'), 'true');
  assert.equal(p.toasts[0].msg, 'Alex · Big trailer: may not take it. Marked Can\'t for Big trailer.');
  await p.press('[data-vrow="big"] [data-vset="cannot"]');
  assert.equal(p.sent().length, 1, 'pressing what is already pressed sends nothing');
  answer = { can: true, level: 'can', why: 'Marked Can for "Drive a company vehicle".' };
  await p.press('[data-vrow="big"] [data-vset="unset"]');
  assert.equal(p.sent()[1].body.level, 'unset');
  assert.equal(row(p, 'big').querySelector('[aria-pressed="true"]').getAttribute('data-vset'), 'unset');
});

test('a mark that could not be saved leaves the page as it was', async () => {
  const p = await open({ grid: admin(), cell: () => { throw new Error('That could not be saved just now. Try again.'); } });
  await p.press('[data-vrow="big"] [data-vset="can"]');
  assert.deepEqual(p.toasts.map((t) => [t.kind, t.msg]), [['error', 'That could not be saved just now. Try again.']]);
  assert.equal(row(p, 'big').querySelector('[aria-pressed="true"]').getAttribute('data-vset'), 'unset');
});

test('changing the ability that decides changes the vehicles on the same page', async () => {
  const p = await open({ grid: admin(), cell: { changed: true, cell: { level: 'cannot', note: '', since: '', by: 'Casey', at: '2026-11-20' }, answer: {}, vehicles: { big: { can: false, why: 'Not marked Can for "Drive a company vehicle".' }, side: { can: false, why: 'x' } } } });
  await p.press('[data-set="cannot"][data-a="drive"]');
  assert.match(p.text(row(p, 'big')), /May not take it\. Not marked Can for/);
});

test('a person sees their own answers and no button; a crew lead gets no section on a member\'s page', async () => {
  const p = await open({ grid: staff(true) });
  assert.match(p.text(row(p, 'big')), /^Big trailer Marked Can for Big trailer\. ✓ May take it$/);
  assert.match(p.text(row(p, 'side')), /assigned to someone else\. ✕ May not$/);
  assert.equal(p.document.querySelector('[data-vset]'), null);
  assert.equal(p.document.querySelector('[data-act="vehicles"]'), null, 'no list to change');
  await p.choose('#zro-who', '12');
  assert.equal(p.document.querySelector('.zro-vehicles'), null, 'the server sends no answers for them: no section, never a row of wrong ones');
});

test('vehicles show without any ability; with neither, the page says what to do', async () => {
  const p = await open({ grid: admin({ abilities: [] }) });
  assert.match(p.text(), /There are no abilities in use\. Add some under Abilities\./);
  assert.ok(row(p, 'big'));
  const none = await open({ grid: admin({ abilities: [], vehicles: { kinds: KINDS, list: [], may: {}, general: { key: '', label: '', add: 'x' } } }) });
  assert.equal(none.document.querySelector('.zro-vehicles'), null);
  assert.equal(none.document.querySelector('#zro-who'), null);
  assert.ok(none.document.querySelector('[data-act="vehicles"]'), 'an administrator can add the first one');
});

test('the page is read again when the app is opened, by its own id', async () => {
  const p = await open({ grid: admin() });
  for (const [id, times] of [['roles', 1], ['team-roles', 2]]) {
    p.document.on.zdz_app_focus.forEach((f) => f({ detail: { appId: id } }));
    await settle();
    assert.equal(p.asked.filter((a) => a.path === 'grid').length, times, id);
  }
});

/* ------------------------------------------------------------------ the administrator's list */

const LISTED = admin().vehicles;
const added = (b) => ({ vehicles: { ...LISTED, list: b.key ? LISTED.list : [...LISTED.list, v('truck', b.name, { kind: b.kind, assigned_to: 0, assigned_name: '' })] }, message: b.key ? 'Saved.' : 'Added "' + b.name + '".' });

test('adding a vehicle: what is sent, and that it is there', async () => {
  const p = await open({ grid: admin(), vehicle: added });
  await p.press('[data-act="vehicles"]');
  const s = p.top();
  assert.equal(s.title, 'Vehicles and trailers');
  assert.deepEqual(s.box.querySelectorAll('.zro-ab-list li').map((li) => p.text(li)), ['Big trailer Trailer · Example Co · 20 ft · not assigned Edit', 'Side <trailer> Trailer · assigned to Robin Edit']);
  await p.press('[data-vadd]');
  assert.deepEqual([p.sent().length, s.said], [0, ['Give it a name.', 'error']], 'no name: nothing is sent');
  await p.choose('#zro-v-new-kind', 'truck');
  assert.ok(s.box.querySelector('[data-lenwrap]').hidden, 'a truck has no length');
  p.type('#zro-v-new-name', '  White truck ');
  p.type('#zro-v-new-len', '30');
  p.type('#zro-v-new-who', '12');
  await p.press('[data-vadd]');
  assert.deepEqual(p.sent()[0], { via: 'rest', path: 'vehicle', method: 'POST', body: { kind: 'truck', name: 'White truck', length_ft: '', on: 1, brand: '', assigned_to: '12' } });
  assert.equal(s.box.querySelectorAll('.zro-ab-list li').length, 3);
  assert.deepEqual(s.said, ['Added "White truck".', 'success']);
  assert.equal(p.document.activeElement.getAttribute('id'), 'zro-v-new-name', 'ready for the next one');
});

test('editing keeps the key, and whoever has it though they left the team', async () => {
  const p = await open({ grid: admin(), vehicle: added });
  await p.press('[data-act="vehicles"]');
  await p.press('[data-vedit="side"]');
  const who = p.document.querySelector('#zro-v-ed-who');
  assert.deepEqual([who.value, who.querySelector('[selected]').textContent], ['99', 'Robin (not on the team now)']);
  assert.match(p.text(p.top().box), /Key: side \(never changes\)\./);
  p.type('#zro-v-ed-len', '26');
  p.document.querySelector('#zro-v-ed-on').checked = false;
  await p.press('[data-vsave]');
  assert.deepEqual(p.sent()[0].body, { kind: 'trailer', name: 'Side <trailer>', length_ft: '26', on: 0, brand: '', assigned_to: '99', key: 'side' });
  assert.equal(p.document.activeElement.getAttribute('data-vedit'), 'side', 'back on the row it was');
  await p.press('[data-vedit="big"]');
  await p.press('[data-vback]');
  assert.equal(p.sent().length, 1);
  assert.ok(p.document.querySelector('[data-vadd]'));
});

test('a metric business types metres; the server gets feet', async () => {
  const p = await open({ grid: admin(), vehicle: added }, { units: 'metric' });
  await p.press('[data-act="vehicles"]');
  assert.match(p.text(p.top().box), /Length with the tongue, in meters/);
  await p.press('[data-vedit="big"]');
  assert.equal(p.document.querySelector('#zro-v-ed-len').value, '6.1');
  p.type('#zro-v-ed-len', '7.5');
  await p.press('[data-vsave]');
  assert.equal(p.sent()[0].body.length_ft, '24.61');
});

test('choosing the ability that decides, or having it added', async () => {
  const p = await open({ grid: admin({ vehicles: { ...LISTED, general: { key: '', label: '', add: 'Drive the company truck' } } }), 'vehicle/rule': { vehicles: LISTED, abilities: [...ABILITIES, { key: 'new', label: 'Drive the company truck', group: 'task', group_label: 'Tasks' }], message: 'Saved.' } });
  assert.match(p.text(p.document.querySelector('.zro-vehicles-rule')), /With no mark, nobody else may take it\.$/);
  await p.press('[data-act="vehicles"]');
  const sel = () => p.document.querySelector('#zro-v-rule');
  assert.deepEqual(sel().children.map((o) => o.getAttribute('value')), ['', 'drive', '+'], 'none, the abilities in use, or a new one; never a retired one');
  assert.equal(sel().value, '');
  await p.choose('#zro-v-rule', '+');
  assert.deepEqual([p.sent()[0].path, p.sent()[0].body], ['vehicle/rule', { ability: '+' }]);
  assert.equal(sel().value, 'drive', 'as the server answered');
  assert.deepEqual(sel().children.map((o) => o.getAttribute('value')), ['', 'drive', 'new'], 'the one to add is there now: not offered twice');
  assert.equal(p.document.activeElement, sel());
});

test('an ability that could not be chosen is not shown as chosen', async () => {
  const p = await open({ grid: admin({ abilities: [...ABILITIES, { key: 'tow', label: 'Tow', group: 'task', group_label: 'Tasks' }] }), 'vehicle/rule': () => { throw new Error('Choose one of your abilities that is in use.'); } });
  await p.press('[data-act="vehicles"]');
  await p.choose('#zro-v-rule', 'tow');
  assert.equal(p.document.querySelector('#zro-v-rule').value, 'drive');
  assert.deepEqual(p.top().said, ['Choose one of your abilities that is in use.', 'error']);
});

test('a kind the site no longer offers stays the vehicle\'s own', async () => {
  const p = await open({ grid: admin({ vehicles: { ...LISTED, list: [v('lift', 'Yard forklift', { kind: 'forklift', kind_label: 'Forklift', assigned_to: 0, assigned_name: '' })] } }), vehicle: added });
  await p.press('[data-act="vehicles"]');
  assert.deepEqual(p.document.querySelector('#zro-v-new-kind').children.map((o) => o.getAttribute('value')), ['truck', 'van', 'car', 'trailer'], 'not offered for a new one');
  await p.press('[data-vedit="lift"]');
  assert.equal(p.document.querySelector('#zro-v-ed-kind').value, 'forklift');
  await p.press('[data-vsave]');
  assert.equal(p.sent()[0].body.kind, 'forklift');
});

test('a refusal is said in the sheet, and nothing typed is lost', async () => {
  const p = await open({ grid: admin(), vehicle: () => { throw new Error('There is already a vehicle called "Big trailer".'); } });
  await p.press('[data-act="vehicles"]');
  p.type('#zro-v-new-name', 'Big trailer');
  await p.press('[data-vadd]');
  assert.deepEqual(p.top().said, ['There is already a vehicle called "Big trailer".', 'error']);
  assert.equal(p.document.querySelector('#zro-v-new-name').value, 'Big trailer');
});

test('after a change under Abilities the vehicles are asked for again', async () => {
  const p = await open({ grid: admin(), 'ability/retire': { abilities: [] } });
  await p.press('[data-act="abilities"]');
  await p.press('[data-retire="drive"]');
  p.top().close();
  await settle();
  assert.equal(p.asked.filter((a) => a.path === 'grid').length, 2);
  await p.press('[data-act="abilities"]');
  p.top().close();
  await settle();
  assert.equal(p.asked.filter((a) => a.path === 'grid').length, 2, 'nothing changed: nothing asked');
});

/* ------------------------------------------------------------------ history */

test('history tells a change to the list from a mark', async () => {
  const at = { at: '2026-11-20 10:00:00', by: 'Casey', fromNote: '', toNote: '', fromSince: '', toSince: '' };
  const p = await open({ grid: admin(), history: { more: false, rows: [
    { ...at, id: 3, person: '', ability: 'Big trailer', from: '', to: '', source: 'pack', detail: 'Vehicles: Big trailer: off the list' },
    { ...at, id: 2, person: '', ability: 'drive', from: '', to: '', source: 'ability', detail: 'Added "Drive a company vehicle" (Tasks)' },
    { ...at, id: 1, person: 'Alex', ability: 'Big trailer', from: '', to: 'cannot', source: 'grid', detail: '' } ] } });
  await p.press('[data-act="history"]');
  assert.deepEqual(p.top().box.querySelectorAll('li').map((li) => p.text(li).replace('2026-11-20 10:00:00 · Casey ', '')), ['Vehicles: Big trailer: off the list', 'Added "Drive a company vehicle" (Tasks)', 'Alex · Big trailer: · Not marked → ✕ Can’t']);
});

/* ------------------------------------------------------------------ an account in Privacy View */

const FIELDS = { zro_pv_grid: [], zro_pv_vehicle: ['vehicle', 'kind', 'name', 'length_ft', 'on'], zro_pv_vehicle_remove: ['vehicle'] };
const blank = { since: '', note: '', held: false, by: '', at: '' };
const coded = (over = {}) => ({
  pv: 1, mixed: 1, few: false, as_of: '2026-11-16', canEdit: false, scope: 'everyone', migration: null, groups: [], types: [], roles: [], test_max: 5, test_mark: 'Test Customer', test_vehicles: [],
  abilities: [{ key: 'k1', label: 'Drive a company vehicle', group: 'task', group_label: 'Tasks', retired: false }],
  people: [{ id: 1, name: 'You', initials: '', me: true, cells: { k1: { ...blank, level: 'learning', since: '2026-10-01', held: true, by: 'the team', at: '2026-10-01' } } }, { id: 2, name: 'Person A', initials: '', me: false, cells: { k1: { ...blank, level: 'can' } } }],
  vehicles: { kinds: KINDS, general: { key: '', label: 'Drive a company vehicle', add: '' }, list: [v('v1', 'Big trailer', { cell: 'k2', assigned: 'someone' }), v('v2', 'Side trailer', { cell: 'k3', assigned: 'yours' })], may: { 1: { v1: { can: false, why: 'Big trailer is assigned to someone else.' }, v2: { can: true, why: 'Side trailer is assigned to you.' } } } },
  ...over,
});
function account(over = {}, opts = {}) {
  let mine = [];
  let n = 0;
  const tv = (b, key) => ({ key, kind: b.kind, kind_label: KINDS[b.kind], name: 'Test Customer ' + b.name, bare: b.name, length_ft: Number(b.length_ft) || 0, length: b.length_ft ? b.length_ft + ' ft' : '', on: b.on === '1', test: true });
  return open({
    zro_pv_grid: () => coded({ test_vehicles: mine, ...over }),
    zro_pv_vehicle: (b) => { mine = b.vehicle ? mine.map((x) => (x.key === b.vehicle ? tv(b, x.key) : x)) : [...mine, tv(b, 't' + (++n))]; return { test_vehicles: mine, message: 'Saved.' }; },
    zro_pv_vehicle_remove: (b) => { mine = mine.filter((x) => x.key !== b.vehicle); return { test_vehicles: mine, message: 'Removed.' }; },
  }, { config: { pv: '1', restPath: undefined, ajax: '/wp-admin/admin-ajax.php', nonce: 'the-nonce', fields: FIELDS }, ...opts });
}

test('the account reads counts and made-up rows, and can change nothing', async () => {
  const p = await account();
  assert.deepEqual(p.asked, [{ via: 'post', url: '/wp-admin/admin-ajax.php', body: { action: 'zro_pv_grid', nonce: 'the-nonce' }, auth: true }], 'one request, with nothing in it but its name and the nonce');
  assert.equal(p.text(p.document.querySelector('[data-scope]')), '2 people · Privacy View. Every count is true as of 16.11.2026 and changes once a week. The rows are made up again for every look, so no row is a real person. Nothing here can be changed.');
  assert.deepEqual(p.document.querySelectorAll('.zro-tools button').map((b) => b.textContent), ['Grid', 'One person', 'Vehicles'], 'no History, no Abilities');
  assert.match(p.text(), /since 2026-10-01 · a note, not shown in Privacy View/, 'its own mark: that there is a note, not what it says');
  assert.match(p.text(row(p, 'v2')), /^Side trailer Side trailer is assigned to you\. ✓ May take it$/);
  await p.choose('#zro-who', '2');
  assert.match(p.text(), /A made-up row: each of its marks is someone’s on the team, mixed again for every look\. It is not a person\./);
  assert.equal(p.document.querySelector('.zro-vehicles'), null, 'who may take which, for itself only');
  assert.equal(p.document.querySelector('[data-set], [data-edit], [data-vset], [data-copy]'), null);
  await p.press('[data-view="grid"]');
  assert.equal(p.document.querySelectorAll('.zro-ini--pv').length, 2);
  assert.deepEqual(p.badges, [], 'no badge is looked up by a row\'s number');
});

test('a small team: no counts, and why', async () => {
  const p = await account({ few: true });
  assert.match(p.text(p.document.querySelector('[data-scope]')), /With so few people a count would say who, so none is shown\. Nothing here can be changed\.$/);
});

test('its own test vehicles: add, change, remove, with only their fields', async () => {
  const p = await account();
  await p.press('[data-act="vehicles"]');
  const s = p.top();
  assert.deepEqual(s.box.querySelectorAll('.zro-ab-list li').map((li) => p.text(li)), ['Big trailer Trailer · assigned to someone', 'Side trailer Trailer · assigned to you'], 'the company\'s, to look at');
  assert.equal(s.box.querySelector('[data-vedit], #zro-v-rule, #zro-pv-new-brand, #zro-pv-new-who'), null);
  assert.match(p.text(s.box), /Name \(“Test Customer” always comes first\)/);
  p.type('#zro-pv-new-name', 'event trailer');
  p.type('#zro-pv-new-len', '18');
  await p.press('[data-tadd]');
  await p.press('[data-tedit="t1"]');
  assert.equal(p.document.querySelector('#zro-pv-ed-name').value, 'event trailer', 'without the mark');
  await p.choose('#zro-pv-ed-kind', 'van');
  p.type('#zro-pv-ed-name', 'white van');
  await p.press('[data-tsave]');
  assert.match(p.text(s.box), /Test Customer white van Van/);
  await p.press('[data-tdel="t1"]');
  assert.match(p.text(s.box), /Your test vehicles None yet\./);
  const base = { nonce: 'the-nonce' };
  assert.deepEqual(p.sent().slice(1).map((a) => a.body), [
    { ...base, action: 'zro_pv_vehicle', kind: 'trailer', name: 'event trailer', length_ft: '18', on: '1' },
    { ...base, action: 'zro_pv_vehicle', kind: 'van', name: 'white van', length_ft: '', on: '1', vehicle: 't1' },
    { ...base, action: 'zro_pv_vehicle_remove', vehicle: 't1' },
  ]);
  assert.ok(p.asked.every((a) => a.via === 'post'), 'never a REST request');
});

test('five test vehicles and no box for a sixth', async () => {
  const p = await account({ test_vehicles: [1, 2, 3, 4, 5].map((i) => ({ key: 't' + i, kind: 'van', kind_label: 'Van', name: 'Test Customer ' + i, bare: String(i), length_ft: 0, length: '', on: i !== 2, test: true })) });
  await p.press('[data-act="vehicles"]');
  assert.equal(p.document.querySelector('[data-tadd]'), null);
  assert.match(p.text(p.top().box), /You have 5 test vehicles, the most there can be\. Remove one to add another\.$/);
  assert.match(p.text(p.top().box), /Test Customer 2 \(off\)/);
});

/* ------------------------------------------------------------------ the plain functions */

test('any other path of the account stops before anything is sent', () => {
  const V = page({ start: false }).vehicles;
  const c = { nonce: 'n', fields: FIELDS };
  const out = (x) => JSON.parse(JSON.stringify(x));
  for (const path of ['cell', 'history', 'vehicle', 'vehicle/rule', 'ability', 'copy', '', 'toString', '__proto__']) {
    assert.equal(V.pvRequest(c, path, {}), null, path);
  }
  assert.deepEqual(out(V.pvRequest(c, 'pv-vehicle', { name: 'x', on: 1, brand: 'b', assigned_to: 11, action: 'zro_cell', nonce: 'other', kind: null, length_ft: ['1'] })), { action: 'zro_pv_vehicle', nonce: 'n', name: 'x', on: '1' });
  assert.deepEqual(out(V.pvRequest({ nonce: 'n' }, 'pv-vehicle', { name: 'x' })), { action: 'zro_pv_vehicle', nonce: 'n' }, 'no list of fields: none');
});

test('lengths there and back', () => {
  const V = page({ start: false }).vehicles;
  assert.deepEqual([[20, false], [18.3, false], [20, true], [0, false], ['', true], [null, false], ['x', false]].map(([f, m]) => V.shown(f, m)), ['20', '18.3', '6.1', '', '', '', '']);
  assert.deepEqual([['20', false], ['6.1', true], ['', true], [' 18.5 ', false], ['two', true], ['-1', false]].map(([t, m]) => V.toFeet(t, m)), ['20', '20.01', '', '18.5', 'two', '-1'], 'what is no number goes as typed, for the server to refuse');
  for (let cm = 5; cm <= 240; cm += 5) {
    const m = String(cm / 10);
    assert.equal(V.shown(Math.round(Number(V.toFeet(m, true)) * 10) / 10, true), m, m + ' metres, kept in feet to one decimal, reads the same again');
  }
});
