/**
 * The Marketing side of Projects on the page: the switch, this week in one line, the filters, the four sections, one item's
 * sheet with its photos and notes and its way into its own app; and the small card on the home screen.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { page } from './support/jobs-dom.mjs';

const APP = 'zorderz-apps/apps/jobs/assets/js/';
const WORDS = JSON.parse(execFileSync('php', [new URL('./support/jobs-words.php', import.meta.url).pathname], { encoding: 'utf8' }));
const PID = '01J8ZQ4T7M0000000000000001';
const ok = (data) => ({ success: true, data });
const no = (message) => ({ success: false, data: { message } });
const it = (key, kind, section, more = {}) => ({
  key, kind, section, app: kind === 'hangers' ? 'doorhangers' : 'route-planner', title: { hangers: 'Door hangers', signs: 'Yard signs', trailer: 'Big trailer' }[kind] || 'Banner', where: 'Example Pkwy', streets: '', city: 'Exampleton', who: 'AE', mine: true,
  placed: '', placed_at: '', due: '', due_at: '', back: '', back_at: '', left: '', out_for: '', promoting: '', status: 'out', overdue: false, incomplete: false, missing_what: '', line: '', photos: 0, count: null, pin: null,
  open: { app: 'route-planner', options: { mkt: 7 } }, next: null, ...more,
});
const list = (items, more = {}) => ok({ items, everyone: false, mine: false, older: false, days: 60, today: '2026-01-07', week_start: '2026-01-05', partial: false, sources: 1, ...more });
const WEEK = [
  it('trailer:1', 'trailer', 'now', { out_for: '2 d', left: '3 h left', due: 'Wed 4 pm', who: 'AE' }),
  it('signs:2', 'signs', 'now', { count: { total: 6, live: 6, out: 6 }, due: 'Mon, Feb 2', who: 'BS', promoting: 'Bench repair' }),
  it('signs:3', 'signs', 'now', { incomplete: true, overdue: true, status: 'incomplete', missing_what: 'No sign photos yet.', due: 'Mon', left: 'overdue 2 h', count: { total: 0, live: 0 } }),
  it('hangers:4', 'hangers', 'coming', { status: 'planned', placed: 'Thu, Jan 8', line: '160 houses' }),
  it('hangers:5', 'hangers', 'done', { status: 'done', back: 'Tue, Jan 6', back_at: '2026-01-06', line: '142 hung', count: { total: 150, hung: 142 } }),
  it('hangers:6', 'hangers', 'done', { status: 'done', back: 'Fri, Jan 2', back_at: '2026-01-02', line: '30 hung', count: { total: 30, hung: 30 } }),
];

const HUB = '<div class="zprj" id="zjob-projects"><div class="zprj-side"><button class="zprj-side-b is-active" data-side="customers" aria-pressed="true">Customers</button><button class="zprj-side-b" data-side="marketing" aria-pressed="false">Marketing</button></div>' +
  '<div class="zprj-bar"><button class="zprj-tab is-active" data-view="mine">Mine</button><button class="zprj-tab" data-view="desk">Desk</button><input class="zprj-search"></div><div class="zprj-list"></div><div class="zprj-detail" hidden></div><div class="zprj-desk" hidden></div><div class="zprj-mkt" hidden></div></div>';

async function hub({ answer = list(WEEK), store = {}, side = 'marketing', globals = {}, search = '' } = {}) {
  const opened = [];
  const sheets = [];
  const p = page({
    scripts: [APP + 'project-next.js', APP + 'marketing.js', APP + 'project-orders.js', APP + 'projects.js'],
    answers: { zjob_marketing: answer, zdz_jobs_projects_list: ok({ rows: [{ id: PID, code: 'P-1', status: 'open', customer: 'Casey Exampleton', install: {}, orders: {} }], follow: null }), zdz_jobs_project_detail: ok({ project: { id: PID, code: 'P-1', status: 'open' }, install: {}, jobs: [], people: [] }) },
    globals: {
      zjobProjects: { ajaxurl: '/ajax', nonce: 'n1' }, zjobMarketing: { on: true, me: 31, words: WORDS }, location: { protocol: 'https:', host: 'app.example.com', search },
      localStorage: { getItem: (k) => (k in store ? store[k] : null), setItem: (k, v) => { store[k] = v; } },
      Bridge: { loadApp: (app, o) => opened.push([app, { ...o }, sheets.filter((s) => s.open).length]) },
      ZDZ: { ui: { sheet: (o) => { const body = p.doc.createElement('div'); p.doc.body.appendChild(body); body.innerHTML = o.body; const s = { o, body, open: true, said: '', close() { s.open = false; }, status(t) { s.said = t; } }; sheets.push(s); return s; } } },
      ...globals,
    },
  });
  Object.assign(p, { opened, sheets, store });
  p.doc.body.innerHTML = HUB;
  await p.tell('zdz_widgets_rendered');
  p.box = p.doc.querySelector('.zprj-mkt');
  p.side = (s) => p.click(p.doc.querySelector('[data-side="' + s + '"]'));
  p.keys = () => p.box.querySelectorAll('[data-mk]').map((b) => b.getAttribute('data-mk'));
  p.card = (k) => p.box.querySelector('[data-mk="' + k + '"]');
  p.week = () => p.box.querySelector('.zprj-mkt-week').textContent;
  p.press = (sel) => p.click(p.box.querySelector(sel));
  if (side === 'marketing' && p.box.hidden) { await p.side('marketing'); }
  return p;
}

test('the switch puts the customers away and brings them back, and is remembered for this person', async () => {
  const p = await hub();
  const hid = () => ['.zprj-bar', '.zprj-list', '.zprj-mkt'].map((s) => p.doc.querySelector(s).hidden);
  assert.deepEqual(hid(), [true, true, false]);
  assert.deepEqual(p.doc.querySelectorAll('[data-side]').map((b) => b.getAttribute('aria-pressed')), ['false', 'true']);
  assert.deepEqual({ ...p.to('zjob_marketing')[0] }, { action: 'zjob_marketing', nonce: 'n1', older: '0', mine: '0' });
  assert.deepEqual(p.store, { zjob_projects_side_31: 'marketing' });
  const q = await hub({ store: { zjob_projects_side_31: 'marketing' }, side: '' });
  assert.equal(q.box.hidden, false, 'it opens on the side used last');
  await q.side('customers');
  assert.deepEqual([q.box.hidden, q.doc.querySelector('.zprj-list').hidden, q.store.zjob_projects_side_31], [true, false, 'customers']);
  const r = await hub({ store: { zjob_projects_side_44: 'marketing' }, side: '' });
  assert.equal(r.box.hidden, true, 'somebody else\'s side is theirs');
});

test('this week in one line, the kinds with how many, and the sections in order', async () => {
  const p = await hub();
  assert.equal(p.week(), 'Your week \u00b7 1 walk \u00b7 142 hung \u00b7 Big trailer out 2 d \u00b7 6 signs out \u00b7 1 to finish');
  assert.deepEqual(p.box.querySelectorAll('.zprj-tab').map((b) => b.textContent), ['All', 'Door hangers \u00b7 3', 'Trailers \u00b7 1', 'Yard signs \u00b7 2']);
  assert.deepEqual(p.box.querySelectorAll('[data-mk-sec] h4').map((h) => h.textContent), ['Now \u00b7 3', 'Coming up \u00b7 1', 'Done \u00b7 2']);
  assert.deepEqual(p.keys(), WEEK.map((x) => x.key), 'as the server put them');
  assert.equal(p.box.querySelector('select'), null, 'nobody else\'s to choose from');
});

test('a card: what, where, whose, and when in its kind\'s own words; an unfinished log is never called late', async () => {
  const p = await hub();
  assert.match(p.card('trailer:1').textContent, /Big trailerOut.*Example Pkwy.*Exampleton.*out 2 d \u00b7 3 h left \u00b7 due back Wed 4 pm.*AE/);
  assert.match(p.card('signs:2').textContent, /pick up Mon, Feb 2.*BS \u00b7 Bench repair/);
  const un = p.card('signs:3').textContent;
  assert.match(un, /Incomplete.*No sign photos yet\./);
  assert.doesNotMatch(un, /overdue|Overdue|pick up/);
  assert.equal(p.card('signs:3').classList.contains('is-need'), true);
  assert.match(p.card('hangers:4').textContent, /scheduled Thu, Jan 8 \u00b7 160 houses/);
  assert.match(p.card('hangers:5').textContent, /Done.*142 hung \u00b7 finished Tue, Jan 6/);
  const q = await hub({ answer: list([it('signs:9', 'signs', 'done', { status: 'called_off', line: 'Called off Mon: the homeowner said no', back: 'Mon', where: '' })]) });
  assert.match(q.card('signs:9').textContent, /Yard signsCalled offNo place yet.*Called off Mon: the homeowner said noAE$/, 'one called off says when and why itself');
});

test('the kinds filter, from the buttons and from the week; pressed again, everything', async () => {
  const p = await hub();
  await p.press('.zprj-tab[data-mk-kind="signs"]');
  assert.deepEqual(p.keys(), ['signs:2', 'signs:3']);
  assert.match(p.week(), /142 hung/, 'the week counts every kind');
  await p.press('.zprj-mkt-wk[data-mk-kind="hangers"]');
  assert.deepEqual(p.keys(), ['hangers:4', 'hangers:5', 'hangers:6']);
  await p.press('.zprj-mkt-wk[data-mk-kind="hangers"]');
  assert.equal(p.keys().length, 6);
  assert.equal(p.to('zjob_marketing').length, 1, 'nothing is asked of the server for it');
  assert.deepEqual([p.to('zdz_jobs_projects_list').length, p.doc.querySelector('.zprj-list').hidden], [1, true], 'and the customers\' side does not take the press for its own');
  const q = await hub({ answer: list([...WEEK, it('banner:1', 'banner', 'now')]) });
  assert.equal(q.box.querySelector('[data-mk-kind="banner"]').textContent, 'Banner \u00b7 1', 'another app\'s own kind, by its name');
});

test('whoever sees everybody\'s: one person, or Mine, which the server is asked for', async () => {
  let fail = false;
  const answer = (d) => (fail ? no('The marketing list could not be read just now.') : list(d.mine === '1' ? WEEK.slice(0, 1) : WEEK, { everyone: true, mine: d.mine === '1' }));
  const p = await hub({ answer });
  assert.match(p.week(), /^This week/);
  const who = p.box.querySelector('[data-mk-who]');
  assert.deepEqual(who.querySelectorAll('option').map((o) => o.textContent), ['Everyone', 'AE', 'BS']);
  who.value = 'BS';
  who.dispatchEvent({ type: 'change' });
  await p.settle();
  assert.deepEqual([p.keys(), p.week()], [['signs:2'], 'BS this week \u00b7 6 signs out']);
  await p.press('[data-mk-mine]');
  assert.deepEqual([p.to('zjob_marketing').at(-1).mine, p.keys(), p.week().slice(0, 9), p.box.querySelector('[data-mk-who]')], ['1', ['trailer:1'], 'Your week', null]);
  await p.press('[data-mk-mine]');
  fail = true;
  await p.press('[data-mk-mine]');
  assert.equal(p.box.querySelector('[data-mk-mine]').getAttribute('aria-pressed'), 'false', 'it could not be read: the button says what is on the page');
  assert.equal(p.keys().length, 6);
  assert.match(p.box.querySelector('[role="alert"]').textContent, /could not be read just now\. Try again/);
});

test('older is asked for once', async () => {
  const p = await hub({ answer: (d) => list(d.older === '1' ? [...WEEK, it('hangers:1', 'hangers', 'older', { status: 'done', back_at: '2025-10-01' })] : WEEK) });
  await p.press('[data-mk-older]');
  assert.equal(p.to('zjob_marketing').at(-1).older, '1');
  assert.deepEqual([p.keys().at(-1), p.box.querySelector('[data-mk-older]')], ['hangers:1', null]);
});

test('nothing, part of it, none of it: each is said for what it is', async () => {
  const a = await hub({ answer: list([]) });
  assert.match(a.box.textContent, /nothing out or finished yet.*Nothing in the last 60 days\. Door-hanger walks/);
  const b = await hub({ answer: list(WEEK.slice(0, 1), { partial: true }) });
  assert.match(b.box.textContent, /Part of the list could not be read just now\./);
  const c = await hub({ answer: list([], { partial: true }) });
  assert.match(c.box.textContent, /The marketing list could not be read just now\. Try again/);
  assert.doesNotMatch(c.box.textContent, /Nothing in the last|nothing out/, 'nothing is claimed');
  let n = 0;
  const d = await hub({ answer: () => (++n === 1 ? no('Marketing is not open to this account.') : list(WEEK)) });
  assert.match(d.box.textContent, /^Marketing is not open to this account\. Try again$/);
  await d.press('[data-mk-retry]');
  assert.equal(d.keys().length, 6);
});

test('an item\'s sheet only shows, with one button into its own app; its photos and its notes', async () => {
  const asked = [];
  const p = await hub({ answer: list([it('signs:2', 'signs', 'now', { count: { total: 6, out: 4, back: 1, missing: 1, live: 4 }, placed: 'Mon', due: 'Feb 2', streets: 'Example Pkwy', pin: [40.1, -90.2], photos: 6, next: { do: 'pickup', label: 'Pick up 4 signs' } })]), globals: {
    zdzMapsUrl: (a, o) => 'https://maps.example.com/?q=' + o.point.lat + ',' + o.point.lng, ZJOBPhotos: { around: (el, key) => asked.push(['photos', key]), busy: () => false }, ZDZNotes: { slot: (k, key) => { asked.push([k, key]); return '<i class="znote"></i>'; }, mount: () => asked.push(['mounted']) },
  } });
  await p.click(p.card('signs:2'));
  const s = p.sheets[0];
  assert.equal(s.o.title, 'Yard signs');
  assert.match(s.body.textContent, /WhereExample PkwyCityExampletonWhenplaced Mon \u00b7 pick up Feb 2Count6: 4 out, 1 back \u00b7 1 missingWhoAEPhotos6Open in Maps.*kept, and changed, in the Route Planner/);
  assert.equal(s.body.querySelector('a').getAttribute('href'), 'https://maps.example.com/?q=40.1,-90.2');
  assert.equal(s.body.querySelectorAll('button').length, 0, 'nothing in it changes anything');
  assert.deepEqual(asked, [['photos', 'signs:2'], ['mkt', 'signs:2'], ['mounted']]);
  assert.deepEqual([...s.o.actions].map((a) => a.label), ['Pick up 4 signs']);
  s.o.actions[0].onClick();
  assert.deepEqual(p.opened, [['route-planner', { mkt: 7, do: 'pickup' }, 0]], 'the app opens once the sheet is closed, at what comes next there');
  assert.equal(p.to('zdz_jobs_project_detail').length, 0, 'no Project was opened by any of it');
});

test('a sheet without a next step, without a way in, or on a page that cannot open one', async () => {
  const p = await hub({ answer: list([it('hangers:4', 'hangers', 'coming', { open: { app: 'doorhangers', options: { drop_id: 4 } }, count: { total: 160, hung: null }, line: '160 houses' }), it('x:1', 'banner', 'now', { open: null }), it('pvtest:3', 'signs', 'now', { count: { live: 9, total: 9 } })]), globals: { ZJOBPhotos: { around: () => { throw new Error('no photos for a test log'); }, busy: () => false } } });
  assert.match(p.week(), /nothing out or finished yet$/, 'a log made to try things out is never counted');
  await p.click(p.card('pvtest:3'));
  assert.equal(p.sheets[0].body.querySelector('[data-mk-notes]'), null);
  p.w.ZJOBPhotos.around = () => {};
  await p.click(p.card('hangers:4'));
  assert.deepEqual([p.sheets[1].o.actions[0].label, /Count160 houses/.test(p.sheets[1].body.textContent)], ['Open in Doorhangers', true]);
  p.w.Bridge = undefined;
  assert.equal(p.sheets[1].o.actions[0].onClick(), false);
  assert.match(p.sheets[1].said, /could not be opened from here/);
  await p.click(p.card('x:1'));
  assert.deepEqual([...p.sheets[2].o.actions], []);
});

test('everything another app sent is text', async () => {
  const p = await hub({ answer: list([it('signs:2', 'signs', 'now', { where: '<img src=x>', city: '"><b>', line: '<script>', who: 'AE', promoting: '<i>', title: '<u>', next: { do: 'open', label: '<b>' }, thumb: 'https://elsewhere.example.com/?zdz_media=1&t=1' })]) });
  await p.click(p.card('signs:2'));
  for (const root of [p.box, p.sheets[0].body]) { assert.equal(['img', 'b.x', 'script', 'i', 'u'].reduce((n, t) => n + root.querySelectorAll(t).filter((e) => !(t === 'i' && e.getAttribute('data-lucide'))).length, 0), 0); }
});

test('another app opens the side, a Project puts it away, and coming back reads it again', async () => {
  const p = await hub({ side: '' });
  await p.tell('zdz_app_launch', { appId: 'projects', options: { side: 'marketing' } });
  assert.deepEqual([p.box.hidden, p.store.zjob_projects_side_31], [false, 'marketing']);
  const n = p.to('zjob_marketing').length;
  p.doc.dispatchEvent({ type: 'visibilitychange' });
  await p.settle();
  assert.equal(p.to('zjob_marketing').length, n + 1);
  await p.tell('zsch_booked', { origin: { ns: 'project', ref_id: PID } });
  assert.equal(p.to('zjob_marketing').length, n + 1, 'a customer\'s visit is nothing to it');
  await p.tell('zdz_app_launch', { appId: 'projects', options: { project_id: PID } });
  assert.deepEqual([p.box.hidden, p.doc.querySelector('.zprj-detail').hidden, p.doc.querySelector('.zprj-side').hidden], [true, false, true]);
  await p.tell('zdz_app_launch', { appId: 'projects', options: { side: 'marketing' } });
  assert.deepEqual([p.box.hidden, p.doc.querySelector('.zprj-detail').hidden, p.doc.querySelector('.zprj-side').hidden], [false, true, false]);
  const q = await hub({ store: { zjob_projects_side_31: 'marketing' }, side: '', search: '?zprj=' + PID });
  assert.deepEqual([q.box.hidden, q.doc.querySelector('.zprj-detail').hidden], [true, false], 'a link to a Project opens the Project, whichever side was used last');
});

/* ---- the home card ------------------------------------------------------------------------------------------------- */

async function home(answer, more = {}) {
  const opened = [];
  const p = page({ scripts: [APP + 'marketing-card.js'], answers: { zjob_marketing: answer }, globals: { zjobMarketingCard: { ajaxurl: '/ajax', nonce: 'n1', line: true, words: WORDS, ...more }, Bridge: { loadApp: (a, o) => opened.push([a, { ...o }]) } } });
  p.doc.body.innerHTML = '<div class="zjob-mc" data-mount="marketing-card"><div class="zprj-actions"><button data-mc-app="route-planner" data-mc-options="{&quot;log&quot;:&quot;signs&quot;}">Log yard signs</button></div><button data-mc-line hidden></button><p class="zjob-mc-msg"></p></div>';
  await p.tell('zdz_widgets_rendered');
  p.opened = opened;
  p.line = p.doc.querySelector('[data-mc-line]');
  return p;
}

test('the home card: what is out now in one line, and where each press goes', async () => {
  const p = await home(list([...WEEK, it('hangers:9', 'hangers', 'now', { status: 'walking' }), it('trailer:8', 'trailer', 'now', { overdue: true }), it('pvtest:1', 'signs', 'now', { count: { live: 50 } })], { everyone: true }));
  assert.equal(p.to('zjob_marketing')[0].now, '1');
  assert.deepEqual([p.line.hidden, p.line.textContent], [false, 'Out now, everyone\'s: 2 trailers out \u00b7 6 signs out \u00b7 1 walk under way \u00b7 1 to finish \u00b7 1 late']);
  await p.click(p.line);
  await p.click(p.doc.querySelector('[data-mc-app]'));
  assert.deepEqual(p.opened, [['projects', { side: 'marketing' }], ['route-planner', { log: 'signs' }]]);
  p.w.Bridge = undefined;
  await p.click(p.line);
  assert.match(p.doc.querySelector('.zjob-mc-msg').textContent, /could not be opened from here/);
});

test('the home card without its line', async () => {
  assert.equal((await home(list([]))).line.textContent, 'Out now: Nothing out now');
  assert.equal((await home(no('x'))).line.hidden, true, 'not read: nothing is claimed');
  const p = await home(list(WEEK), { line: false });
  assert.deepEqual([p.line.hidden, p.to('zjob_marketing').length], [true, 0], 'not open to this person: not asked');
});
