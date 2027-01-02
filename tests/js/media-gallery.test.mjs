/*
 * Media's gallery, the shipped script run whole on a small stand-in page.
 *
 *   everyone's photos first, for everyone; a private photo is the one that carries a mark;
 *   sections by the day a photo was taken, by the site's own today;
 *   one-tap filters that only narrow, a sealed place in a filtered list, and no word of "nothing" before it is known;
 *   where an upload's photos went; who can see a photo; "Show the team"; one photo by a notice's link.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, read, settle } from './support/mini-dom.mjs';

/** The markup a surface sends, with its few PHP parts answered. */
function markup(file, cls, admin) {
  const s = read('zorderz-apps/apps/media/inc/' + file);
  const from = s.indexOf('<div class="' + cls + '"');
  const ends = ['<?php\n\t}', '\n\t\t<script>'].map((e) => s.indexOf(e, from)).filter((i) => i > 0);
  return s.slice(from, Math.min(...ends)).replace("<?php echo $is_admin ? 'all' : 'team'; ?>", admin ? 'all' : 'team')
    .replace(/<\?php esc_(?:html|attr)_e\( '([^']*)', 'zorderz' \); \?>/g, '$1').replace(/<\?php[\s\S]*?\?>/g, '');
}
const TODAY = '2027-03-10';
/** The page's own objects, as plain ones to compare. */
const plain = (v) => JSON.parse(JSON.stringify(v));
const item = (id, more = {}) => Object.assign({ id, title: 'Photo ' + id, note: '', media_type: 'photo', source_app: 'zdz-camera', thumbnail_url: 't' + id, thumbnail_2x_url: '', file_url: 'f' + id, privacy: 'team',
  created_at: TODAY + ' 09:00:00', captured_at: null, day: TODAY, gps_lat: null, gps_lng: null, is_owner: false, uploader_initials: 'JS', owner_initials: '', can_move: false, can_delete: false, tags: [], can_tag: false,
  can_share: false, can_rotate: false, marks_n: 0, notes_n: 0, can_mark: true, is_video: false }, more);

/**
 * The gallery on a page. o.cfg: what the server told it; o.widget: the dashboard card; o.answer( fields ): a list's answer
 * (default: o.items); o.other( action, fields ): any other action's; o.url: the address; o.mine: the drawing its maker has.
 */
async function gallery(o = {}) {
  const lists = [], others = [], toasts = [], rests = [], geo = [];
  const state = { mine: o.mine || null };
  const layer = { photoId: 0, query: o.query || null, hide() {}, set() {}, on() {}, count: () => 0, notes: () => 0, canMark: () => true, cancel() {}, mine: () => state.mine,
    load(id) { this.photoId = id; return Promise.resolve(); }, edit(opts) { state.editing = opts; } };
  const admin = !!(o.cfg && o.cfg.is_admin);
  const p = page({
    url: o.url,
    html: '<div id="app-body">' + (o.widget ? '' : markup('class-zml-fullscreen-app.php', 'zml-fs', admin)) + '</div>' + (o.widget ? markup('class-zml-widget-app.php', 'zml-w', admin) : ''),
    now: Date.parse('2027-03-10T18:00:00Z'),
    globals: {
      zmlApp: Object.assign({ nonce: 'n', user_id: 7, is_admin: '', pageSize: '40', maxUploadBytes: '8000000' }, o.cfg || {}),
      ZDZ: { ui: {
        ajax: (action, f) => {
          if (action !== 'zml_list') { others.push([action, f]); return Promise.resolve().then(() => (o.other ? o.other(action, f) : {})); }
          lists.push(f);
          return Promise.resolve().then(() => Object.assign({ items: [], has_more: false, offset: 0, scope: f.scope, today: TODAY }, o.answer ? o.answer(f, lists.length) : { items: o.items || [] }));
        },
        rest: (path, r) => { rests.push([path, r]); return o.rest ? o.rest(path) : Promise.resolve({}); },
        toast: (text, x) => { toasts.push([text, x || {}]); }, toastError: (e) => { toasts.push([e.message, { kind: 'error' }]); },
        busy: (b, w) => Promise.resolve().then(typeof w === 'function' ? w : () => w), loadingHtml: (s) => '<p class="loading">' + s + '</p>', personChip: (i) => '<b>' + i + '</b>',
        marks: { attach: () => layer, panel() {}, outline() {} },
      } },
    },
  });
  p.win.navigator.geolocation = { getCurrentPosition: (ok, no) => { geo.push({ ok, no }); } };
  p.run('zorderz-apps/apps/media/assets/js/media.js');
  if (!o.widget) { p.win.ZMLMedia.mountFullscreen(p.$('#zml-fs')); }
  await p.after(200);
  const g = {
    p, $: p.$, $$: p.$$, lists, others, toasts, rests, geo, layer, state,
    last: () => lists[lists.length - 1],
    /** The filter chips on the row: name or name=value, with a star when on. */
    row: () => p.$$('.zml-fbar .zml-fchip').map((b) => b.dataset.f + (b.dataset.v ? '=' + b.dataset.v : '') + (b.getAttribute('aria-pressed') === 'true' ? '*' : '')),
    sections: () => p.$$('.zml-group').map((s) => s.querySelector('h2').textContent + ': ' + s.querySelectorAll('.zml-cell').map((c) => c.dataset.id).join(' ')),
    async tap(sel) { const b = typeof sel === 'string' ? p.$(sel) : sel; assert.ok(b, 'there is no ' + sel); b.click(); await p.after(20); },
    chip: (f, v) => g.tap('.zml-fchip[data-f="' + f + '"]' + (v ? '[data-v="' + v + '"]' : '')),
    async open(n) { p.$$('.zml-cell')[n].click(); await p.after(20); },
  };
  return g;
}
const sent = (f) => Object.keys(f).filter((k) => !['nonce', 'scope', 'media_type', 'offset', 'facets', 'limit'].includes(k)).sort().map((k) => k + '=' + f[k]).join('&');
const ADMIN = { is_admin: '1' };

// ----------------------------------------------------------------------------------------- everyone first

test('both surfaces open on Everyone: every photo for an administrator, the team\'s for anyone else', async () => {
  for (const [cfg, scope] of [[{}, 'team'], [ADMIN, 'all']]) {
    for (const widget of [true, false]) {
      const g = await gallery({ cfg, widget });
      assert.equal(g.lists[0].scope, scope);
      const tabs = g.$$('.zml-seg-btn').map((b) => b.dataset.scope);
      assert.deepEqual(tabs, [scope, 'mine', 'shared'], 'one Everyone tab, and no separate tab for every photo');
      assert.equal(g.$('.zml-seg-btn.zml-active').textContent, 'Everyone');
      assert.deepEqual(g.$$('.zml-chip').map((b) => b.dataset.type), ['', 'photo', 'sketch', 'video']);
    }
  }
});

test('a scope carried over from the dashboard opens as this person\'s Everyone, or their own', async () => {
  for (const [carried, want] of [['all', 'team'], ['public', 'team'], ['team', 'team'], ['mine', 'mine']]) {
    const g = await gallery();
    g.p.$('#app-body').innerHTML = markup('class-zml-fullscreen-app.php', 'zml-fs', false);
    g.p.win.ZMLMedia._pendingFsState = { scope: carried };
    g.p.win.ZMLMedia.mountFullscreen(g.$('#zml-fs'));
    await g.p.after(50);
    assert.equal(g.last().scope, want, carried);
    assert.equal(g.$('.zml-seg-btn.zml-active').dataset.scope, want);
  }
});

test('a private photo carries the lock, for its owner and for an administrator; no other photo does', async () => {
  const items = [item(1, { is_owner: true, privacy: 'private' }), item(2, { is_owner: true }), item(3, { is_owner: true, privacy: 'public' }), item(4, { privacy: 'private' }), item(5, { privacy: 'private', is_shared: true })];
  const locked = (g) => g.$$('.zml-cell').filter((c) => c.querySelector('.zml-cell-lock')).map((c) => +c.dataset.id);
  assert.deepEqual(locked(await gallery({ items })), [1]);
  assert.deepEqual(locked(await gallery({ items, cfg: ADMIN })), [1, 4]);
  assert.deepEqual(locked(await gallery({ items, cfg: { ...ADMIN, alone: '1' } })), [], 'one person has nobody it would be hidden from');
});

// ----------------------------------------------------------------------------------------- by the day taken

test('sections go by the day a photo was taken, counted from the site\'s today', async () => {
  const days = [['1', TODAY], ['2', '2027-03-09'], ['3', '2027-03-04'], ['4', '2027-03-03'], ['5', '2027-02-27'], ['6', '2026-12-31'], ['7', ''], ['8', '2027-03-11']];
  const g = await gallery({ items: days.map(([id, day]) => item(+id, { day, created_at: day ? TODAY + ' 09:00:00' : 'x', captured_at: null })) });
  const by = Object.fromEntries(g.sections().map((s) => s.split(': ')));
  assert.equal(by.Today, '1 8', 'a day after today is Today, never a section of its own');
  assert.equal(by.Yesterday, '2');
  assert.equal(by['This Week'], '3', 'six days ago is this week,');
  assert.equal(by['This Month'], '4', 'and seven is this month');
  assert.equal(by.February, '5');
  assert.equal(by['December 2026'], '6');
  assert.equal(by.Earlier, '7');
});

test('the device\'s own clock and time zone do not move a photo', async () => {
  const g = await gallery({ answer: () => ({ items: [item(1, { day: '2027-01-01' }), item(2, { day: '2026-12-31' })], today: '2027-01-01' }) });
  assert.deepEqual(g.sections(), ['Today: 1', 'Yesterday: 2']);
});

test('with no day from the server, the same rule here: a taken time that cannot be right is not used', async () => {
  const at = (captured_at) => item(1, { day: undefined, created_at: '2027-03-10 09:00:00', captured_at });
  const label = async (it) => (await gallery({ items: [it] })).sections()[0].split(':')[0];
  assert.equal(await label(at('2027-03-09 23:59:59')), 'Yesterday');
  assert.equal(await label(at('2000-01-01 23:59:59')), 'Today', 'before the floor');
  assert.equal(await label(at('2000-01-02 00:00:00')), 'January 2000', 'the floor itself');
  assert.equal(await label(item(1, { day: undefined, created_at: '2027-03-05 09:00:00', captured_at: '2027-03-09 10:00:00' })), 'This Week', 'after it was added');
  assert.equal(await label(at('2027-02-30 10:00:00')), 'Today', 'no such day');
  assert.equal(await label(at('0000-00-00 00:00:00')), 'Today');
  assert.match(read('zorderz-apps/apps/media/inc/zml-day.php'), /'2000-01-02 00:00:00'/, 'the server\'s floor is this one');
});

test('what was shared with me goes by the day it was shared', async () => {
  const g = await gallery({ answer: (f) => ({ items: f.scope === 'shared' ? [item(1, { day: '2026-05-01', shared_at: '2027-03-09 10:00:00', is_shared: true })] : [] }) });
  await g.tap('.zml-seg-btn[data-scope="shared"]');
  assert.deepEqual(g.sections(), ['Yesterday: 1']);
  assert.equal(g.$('.zml-fbar').hidden, true, 'and has no filters');
});

// ----------------------------------------------------------------------------------------- the filters

const FACETS = { people: ['AS', 'JS'], tags: ['stairs', 'a "quoted" one'] };

test('the row: people, then one word each; what it offers is asked for once a tab', async () => {
  const g = await gallery({ answer: () => ({ items: [item(1)], facets: FACETS }) });
  assert.deepEqual(g.row(), ['who=AS', 'who=JS', 'notes', 'forme', 'when=today', 'when=week', 'here', 'tags', 'day']);
  await g.chip('notes');
  await g.tap('.zml-seg-btn[data-scope="mine"]');
  await g.chip('notes');
  assert.deepEqual(g.lists.map((f) => f.facets || 0), [1, 0, 1, 0]);
  assert.ok(g.row().includes('priv'), 'Private, among my own');
  assert.ok(!(await gallery({ widget: true, items: [item(1)] })).$('.zml-fbar'), 'the dashboard card has no row');
});

test('each filter is one tap on and one tap off, and any go together', async () => {
  const g = await gallery({ answer: () => ({ items: [item(1)], facets: FACETS }) });
  await g.chip('who', 'JS');
  assert.equal(sent(g.last()), 'who=JS');
  await g.chip('who', 'AS');
  assert.equal(sent(g.last()), 'who=AS', 'one person at a time');
  await g.chip('notes');
  await g.chip('forme');
  await g.chip('when', 'week');
  assert.equal(sent(g.last()), 'forme=1&notes=1&when=week&who=AS');
  await g.chip('when', 'today');
  assert.equal(sent(g.last()), 'forme=1&notes=1&when=today&who=AS');
  for (const [f, v] of [['who', 'AS'], ['notes'], ['forme'], ['when', 'today']]) { await g.chip(f, v); }
  assert.equal(sent(g.last()), '');
  assert.ok(!g.row().some((c) => c.endsWith('*')));
});

test('Private is for one\'s own photos, or an administrator\'s Everyone', async () => {
  const g = await gallery({ items: [item(1)] });
  assert.ok(!g.row().includes('priv'));
  await g.tap('.zml-seg-btn[data-scope="mine"]');
  await g.chip('priv');
  assert.equal(sent(g.last()), 'priv=1');
  await g.tap('.zml-seg-btn[data-scope="team"]');
  assert.equal(sent(g.last()), '', 'and goes off where it means nothing');
  await g.tap('.zml-seg-btn[data-scope="mine"]');
  assert.equal(sent(g.last()), '', 'for good');
  assert.ok((await gallery({ cfg: ADMIN, items: [item(1)] })).row().includes('priv'));
});

test('a person\'s badge goes off among my own photos, the other filters stay', async () => {
  const g = await gallery({ answer: () => ({ items: [item(1)], facets: FACETS }) });
  await g.chip('who', 'JS');
  await g.chip('notes');
  await g.tap('.zml-seg-btn[data-scope="mine"]');
  assert.equal(sent(g.last()), 'notes=1');
});

test('Tags opens the keywords; a keyword with a quote in it is one keyword', async () => {
  const g = await gallery({ answer: () => ({ items: [item(1)], facets: FACETS }) });
  const n = g.lists.length;
  await g.chip('tags');
  assert.equal(g.lists.length, n, 'opening them asks nothing');
  assert.deepEqual(g.$$('.zml-fchip-tag').map((b) => [b.dataset.v, b.textContent]), [['stairs', 'stairs'], ['a "quoted" one', 'a "quoted" one']]);
  await g.tap(g.$$('.zml-fchip-tag')[1]);
  assert.equal(g.last().tag, 'a "quoted" one');
  await g.chip('tags');
  assert.equal(sent(g.last()), '', 'closing them turns the chosen one off');
});

test('Here asks the phone on the tap, once, and sends the place only as this filter', async () => {
  const g = await gallery({ items: [item(1)] });
  await g.chip('here');
  assert.equal(g.geo.length, 1);
  assert.equal(g.$('.zml-fchip[data-f="here"]').disabled, true, 'while the phone is asked');
  g.geo[0].ok({ coords: { latitude: 45.523064512, longitude: -122.676483299 } });
  await g.p.after(20);
  assert.equal(sent(g.last()), 'lat=45.523065&lng=-122.676483');
  await g.chip('here');
  assert.equal(sent(g.last()), '');
  const n = g.lists.length;
  await g.chip('here');
  g.geo[1].no();
  await g.p.after(20);
  assert.equal(g.lists.length, n, 'no place, no filter');
  assert.match(g.toasts[0][0], /^Could not get your location/);
  assert.equal(g.$('.zml-fchip[data-f="here"]').disabled, false);
  delete g.p.win.navigator.geolocation;
  await g.chip('here');
  assert.equal(g.toasts[1][0], 'This device cannot say where it is.');
});

test('Day opens the date picker, shows the day, and is one tap off', async () => {
  const g = await gallery({ items: [item(1)] });
  const n = g.lists.length;
  let shown = 0;
  g.$('.zml-fday').showPicker = () => { shown++; };
  await g.chip('day');
  assert.deepEqual([shown, g.lists.length], [1, n], 'the date arrives by the input');
  const inp = g.$('.zml-fday');
  inp.value = '2027-02-14';
  inp.dispatchEvent(new g.p.win.Event('change', { bubbles: true }));
  await g.p.after(20);
  assert.equal(sent(g.last()), 'when=2027-02-14');
  assert.equal(g.$('.zml-fchip-day').textContent, new Date(Date.UTC(2027, 1, 14)).toLocaleDateString(undefined, { month: 'short', day: 'numeric', timeZone: 'UTC' }));
  await g.chip('day');
  assert.equal(sent(g.last()), '');
});

test('a filtered list\'s place is the server\'s sealed word, never a number', async () => {
  const g = await gallery({ answer: (f) => (f.notes ? { items: [item(f.cursor ? 2 : 1)], has_more: !f.cursor, offset: 0, cursor: 'sealed-1' } : { items: [item(9)], has_more: true, offset: 40 }) });
  await g.chip('notes');
  assert.ok(!('cursor' in g.last()), 'a first page has none');
  await g.tap('.zml-further');
  assert.equal(g.last().cursor, 'sealed-1');
  assert.ok(!('offset' in g.last()));
  assert.deepEqual(g.sections(), ['Today: 1 2'], 'the next page is added');
  await g.chip('notes');
  assert.ok(!('cursor' in g.last()) && g.last().offset === 0, 'and a new list starts at the start');
});

test('an answer to a list that has been replaced is dropped', async () => {
  const waiting = [];
  const g = await gallery({ answer: (f, n) => (n === 1 ? { items: [item(1)] } : new Promise((r) => waiting.push(r))) });
  // the stand-in's lists answer when told: Notes first, then Week as well, and the older answer lands last
  const ajax = g.p.win.ZDZ.ui.ajax;
  g.p.win.ZDZ.ui.ajax = (a, f) => (a === 'zml_list' ? (g.lists.push(f), new Promise((r) => waiting.push(r))) : ajax(a, f));
  g.chip('notes'); await settle();
  g.chip('when', 'week'); await settle();
  assert.equal(waiting.length, 2, 'a new choice always asks');
  waiting[1]({ items: [item(22)], today: TODAY });
  await settle();
  waiting[0]({ items: [item(11)], today: TODAY });
  await settle();
  assert.deepEqual(g.sections(), ['Today: 22']);
});

test('nothing is called empty before it is known to be', async () => {
  // the server looks through so many rows in one go and answers "none here, more behind"
  const dry = (max) => (f, n) => (f.notes ? { items: n > max ? [item(5)] : [], has_more: n <= max + 1, cursor: 'c' + n } : { items: [item(1)] });
  let g = await gallery({ answer: dry(4) });
  await g.chip('notes');
  assert.equal(g.lists.length, 5, 'it looks further by itself');
  assert.deepEqual(g.sections(), ['Today: 5']);

  g = await gallery({ answer: dry(100) });
  await g.chip('notes');
  assert.equal(g.lists.length, 7, 'a first page and five more, then it stops and says so');
  assert.equal(g.$('.zml-empty').textContent, 'Nothing in the newest photos.');
  await g.tap('.zml-further');
  assert.ok(g.lists.length > 7, 'and offers to go on');

  g = await gallery({ answer: (f) => (f.notes ? {} : { items: [item(1)] }) });
  await g.chip('notes');
  assert.equal(g.$('.zml-empty').textContent, 'No photos match. Turn a filter off to see more.');
  assert.ok(!g.$('.zml-further'));
});

test('a Privacy View account has Notes and a day, and nothing about a person or a place', async () => {
  const g = await gallery({ cfg: { pv: '1' }, answer: (f, n) => ({ items: [item(n, { is_owner: false, uploader_initials: '' })], facets: FACETS, has_more: true, cursor: 'c' + n }) });
  assert.deepEqual(g.row(), ['notes', 'when=today', 'when=week', 'day']);
  await g.chip('notes');
  assert.equal(sent(g.last()), 'notes=1');
  g.p.win.ZMLMedia._pendingFsState = null;
  await g.tap('.zml-further');
  assert.equal(g.last().cursor, 'c2', 'every place of its list is sealed');
  const n = g.lists.length;
  g.$('.zml-fbar').insertAdjacentHTML('beforeend', '<button class="zml-fchip" data-f="who" data-v="JS">JS</button>');
  await g.chip('who', 'JS');
  assert.equal(g.lists.length, n, 'a chip that is not its own does nothing');
  await g.tap('.zml-seg-btn[data-scope="mine"]');
  assert.equal(g.$('.zml-fbar').hidden, true);
  g.$('[data-action="add"]').click(); g.$('[data-action="select"]').click();
  await g.p.after(20);
  assert.ok(!g.$('#zml-up-input') && !g.$('.zml-selbar'), 'nothing to add with, and nothing to select for');
  const card = await gallery({ cfg: { pv: '1' }, widget: true, answer: (f, k) => ({ items: [item(k)], has_more: true, offset: 12, cursor: 'c' + k }) });
  await card.tap('.zml-w-more');
  assert.equal(card.last().cursor, 'c1', 'on the dashboard too, with no filter on');
  const link = await gallery({ cfg: { pv: '1' }, url: 'https://app.example.com/?zml_photo=12' });
  assert.deepEqual(link.others, [], 'one photo by its number is not its to ask for');
});

// ----------------------------------------------------------------------------------------- after an upload

/** Adds photos with the real uploader, to a stand-in server that files each one under the day given. */
async function add(days, o = {}) {
  const g = await gallery(Object.assign({ items: [item(1, { is_owner: true })] }, o));
  if (o.before) { await o.before(g); }
  let n = 0;
  g.p.win.XMLHttpRequest = class {
    constructor() { this.upload = {}; }
    open() {}
    send(fd) { g.batch = fd.get('batch_id'); this.status = 200; this.responseText = JSON.stringify({ success: true, data: { item: item(100 + n, { day: days[n++] }) } }); setImmediate(() => this.onload()); }
  };
  await g.tap('[data-action="add"]');
  const input = g.$('#zml-up-input');
  input.files = days.map((d, i) => new File(['x'], 'photo-' + i + '.jpg', { type: 'image/jpeg' }));
  input.dispatchEvent(new g.p.win.Event('change', { bubbles: true }));
  await g.p.after(50);
  await g.tap('[data-up="start"]');
  await g.p.after(3000);
  return g;
}
const DAY = (n) => new Date(Date.UTC(2027, 2, 10 - n)).toISOString().slice(0, 10);

test('after an upload of older photos: where they went, and Show', async () => {
  const g = await add([DAY(1), DAY(40), DAY(0), DAY(1), DAY(400)]);
  assert.equal(g.last().scope, 'mine', 'they are my own');
  const said = g.toasts.find((t) => /^Added/.test(t[0]));
  assert.ok(said, JSON.stringify(g.toasts));
  assert.equal(said[0], 'Added 5 photos: 1 under Today, 2 under Yesterday, 2 under earlier dates.');
  assert.equal(said[1].action, 'Show');
  await g.tap('.zml-seg-btn[data-scope="team"]');
  said[1].onAction();
  await g.p.after(20);
  assert.equal(g.last().scope, 'mine');
  assert.equal(sent(g.last()), 'batch=' + g.batch, 'exactly this upload\'s photos');
  assert.equal(g.row()[0], 'batch*');
  await g.chip('batch');
  assert.equal(sent(g.last()), '', '"Just added" is one tap off');
});

test('a filter that was on goes off, so the photos just added show', async () => {
  const days = [DAY(1)];
  const g = await add(days, { before: (x) => x.chip('notes') });
  assert.equal(g.last().scope, 'mine');
  assert.equal(sent(g.last()), '');
  assert.ok(!g.row().some((c) => c.endsWith('*')));
});

test('photos of today say nothing; one older one says where; the dashboard card says it and offers nothing', async () => {
  assert.ok(!(await add([DAY(0), DAY(0)])).toasts.some((t) => /^Added/.test(t[0])));
  assert.equal((await add([DAY(1)])).toasts.find((t) => /^Added/.test(t[0]))[0], 'Added 1 photo, under Yesterday.');
  const w = (await add([DAY(1)], { widget: true })).toasts.find((t) => /^Added/.test(t[0]));
  assert.ok(w && !w[1].action);
});

// ----------------------------------------------------------------------------------------- one photo

test('who can see it: only me, or the team; a photo open to everyone counts as the team\'s', async () => {
  const g = await gallery({ items: [item(1, { is_owner: true, privacy: 'public' }), item(2, { is_owner: true }), item(3)], other: (a, f) => ({ media_id: f.media_id, privacy: f.visible === 'me' ? 'private' : 'team' }) });
  await g.open(0);
  const on = () => g.$$('.zml-vis-btn').filter((b) => b.classList.contains('zml-active')).map((b) => b.textContent);
  assert.deepEqual(on(), ['Visible to the Team']);
  await g.tap('.zml-vis-btn[data-visible="team"]');
  assert.deepEqual(g.others.filter((x) => x[0] === 'zml_save_visibility'), [], 'the Team already sees it: nothing to save');
  await g.tap('#zml-lb-next');
  await g.tap('.zml-vis-btn[data-visible="me"]');
  assert.deepEqual(g.others.filter((x) => x[0] === 'zml_save_visibility').map((x) => [x[1].media_id, x[1].visible]), [[2, 'me']]);
  assert.deepEqual(g.$$('.zml-cell').map((c) => +c.dataset.id), [1, 3], 'a photo made private leaves the team\'s list');
});

test('made private in an administrator\'s Everyone it stays, with its lock', async () => {
  const g = await gallery({ cfg: ADMIN, items: [item(2, { is_owner: true })], other: () => ({ privacy: 'private' }) });
  await g.open(0);
  await g.tap('.zml-vis-btn[data-visible="me"]');
  assert.ok(g.$('.zml-cell .zml-cell-lock'));
  assert.equal(g.$('#zml-lb-vis-status').textContent, 'Now private \u2713');
});

/** A drawing is saved on the photo shown. */
async function draw(g, saved = true) {
  await g.tap('#zml-lb-draw');
  g.state.editing.done({ layers: [] }, saved);
  await g.p.after(20);
}
const PRIVATE_MARK = { share: 'private', strokes: [{}] };
const bar = (g) => (g.$('#zml-lb-tellbar').style.display === 'none' ? '' : g.$('#zml-lb-tellbar-say').textContent);

test('a drawing only its maker sees: one line, one press, and the team is shown it once', async () => {
  const g = await gallery({ items: [item(3)], mine: PRIVATE_MARK, query: { zprj_g: 'a&b', bad1: 'x', empty: '' } });
  await g.open(0);
  assert.equal(bar(g), '');
  await draw(g);
  assert.equal(bar(g), 'Only you see your drawing. JS has not been told.');
  g.$('#zml-lb-tellbar-go').click(); g.$('#zml-lb-tellbar-go').click();
  await g.p.after(20);
  assert.deepEqual(plain(g.rests.filter((r) => /share/.test(r[0]))), [['zorderz/v1/media/3/marks/share?zprj_g=a%26b', { method: 'POST', body: { share: 'team', people: [] } }]], 'the theme\'s own sharing choice, asked once, with the grant the photo came with');
  assert.equal(bar(g), 'Everyone who can see this photo sees your drawing now.');
  await g.p.after(3000);
  assert.equal(bar(g), '', 'then the line goes');
});

test('the line is never offered for a drawing already shown, or one not saved, and goes with the photo', async () => {
  const g = await gallery({ items: [item(3, { is_owner: true }), item(4, { uploader_initials: '' })], mine: { share: 'team', strokes: [{}] } });
  await g.open(0);
  await draw(g);
  assert.equal(bar(g), '');
  g.state.mine = PRIVATE_MARK;
  await draw(g, false);
  assert.equal(bar(g), '');
  await draw(g);
  assert.equal(bar(g), 'Only you see your drawing.', 'on my own photo there is nobody else to name');
  await g.tap('#zml-lb-next');
  assert.equal(bar(g), '');
  await draw(g);
  assert.equal(bar(g), 'Only you see your drawing. Nobody has been told.');
  await g.tap('#zml-lb-tellbar-no');
  assert.equal(bar(g), '');
  assert.deepEqual(g.rests.filter((r) => /share/.test(r[0])), [], 'nothing is shown to anyone by itself');
});

test('a share that fails says why, and can be pressed again', async () => {
  let n = 0;
  const g = await gallery({ items: [item(3)], mine: PRIVATE_MARK, rest: (path) => (/share/.test(path) && n++ === 0 ? Promise.reject(new Error('No signal.')) : Promise.resolve({})) });
  await g.open(0);
  await draw(g);
  await g.tap('#zml-lb-tellbar-go');
  assert.equal(g.toasts[0][0], 'No signal.');
  assert.equal(bar(g), 'Only you see your drawing. JS has not been told.');
  await g.tap('#zml-lb-tellbar-go');
  assert.equal(bar(g), 'Everyone who can see this photo sees your drawing now.');
});

test('a notice\'s link opens that one photo, once, and cleans the address', async () => {
  const g = await gallery({ url: 'https://app.example.com/?a=1&zml_photo=12&b=2#top', other: () => ({ item: item(12) }) });
  assert.deepEqual(plain(g.others), [['zml_item', { nonce: 'n', media_id: '12' }]]);
  assert.equal(g.$('#zml-lb').style.display === 'none', false);
  assert.equal(g.$('#zml-lb-title').textContent, 'Photo 12');
  g.p.doc.dispatchEvent(new g.p.win.Event('zdz_widgets_rendered'));
  await g.p.after(50);
  assert.equal(g.others.length, 1, 'the dashboard drawn again does not open it again');

  const no = await gallery({ url: 'https://app.example.com/?zml_photo=13', other: () => Promise.reject(new Error('That photo is not one you can see.')) });
  assert.equal(no.toasts[0][0], 'That photo is not one you can see.');
  assert.ok(!no.$('#zml-lb') || no.$('#zml-lb').style.display === 'none');
  for (const url of ['https://app.example.com/?zml_photo=12x', 'https://app.example.com/?my_zml_photo=12', 'https://app.example.com/?zml_photo=1234567890123']) {
    assert.deepEqual((await gallery({ url })).others, [], url);
  }
});

test('no long dash is on the screen', async () => {
  const src = read('zorderz-apps/apps/media/assets/js/media.js').replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|[^:'"\\])\/\/.*$/gm, '$1');
  assert.deepEqual(src.match(/^.*(?:\u2013|\u2014|\\u2013|\\u2014).*$/gm), null);
});

test('a photo or a sketch made meanwhile is in the card the next time it is looked at', async () => {
  const items = [];
  const g = await gallery({ widget: true, items });
  const said = (name) => g.p.doc.dispatchEvent(new g.p.win.CustomEvent(name));
  let shown = null;
  g.p.win.zdzWhenShown = (el, fn) => { shown = fn; };
  assert.equal(g.lists.length, 1);
  items.push(item(5), item(6));
  said('zcam_photo_saved'); said('zcam_photo_saved'); said('zsp_sketch_saved'); await g.p.after(3000);
  assert.equal(g.lists.length, 1, 'not while nobody looks');
  shown(); await g.p.after(50);
  assert.deepEqual([g.lists.length, g.$$('.zml-cell').map((c) => c.dataset.id)], [2, ['5', '6']]);
  shown = null; await g.p.after(3000);
  assert.equal(shown, null, 'and once for all three');
});
