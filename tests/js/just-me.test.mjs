/*
 * One person who runs everything: the day at the top of home and "Add apps" (zdz-home.js), an estimate that becomes one job
 * in one sheet (Jobs' estimate-bridge.js), and one press that approves an estimate and brings its email up (Estimates'
 * sheet.js). On a team each of them is as it was.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, read } from './support/mini-dom.mjs';

const TEXT = { askTitle: 'Who is this for?', askLead: 'x', alone: 'Just me', aloneSays: 'few', team: 'Me and a team', teamSays: 'all', add: 'Add apps', addTitle: 'Apps on your home screen', addLead: 'y', ready: 'Ready to use', connect: 'Connect something first', forTeam: 'For when you have a team', needs: 'Needs %s', dayTop: 'Show my day', dayTopSays: 'z', every: 'Show every app', save: 'Save', one: 'Leave at least one app on.', saved: 'ok', failed: 'no', next: 'Next', now: 'Now', today: 'today', tomorrow: 'tomorrow', started: 'Started', open: 'Open', directions: 'Directions', call: 'Call', later: 'and %d more today', free: 'Nothing booked yet', freeSays: 'f', newOne: 'New estimate', phone: 'Put this app on your phone', hired: 'I have a team now', hiredSays: 'h', moreNotes: '%d more', canAdd: 'You can add', onNow: 'On your home screen now' };
const APPS = [{ id: 'estimate-creator', nm: 'Estimates', desc: 'd', icon: 'x' }, { id: 'jobs', nm: 'Jobs', desc: 'd', icon: 'x' }, { id: 'charts', nm: 'Charts', desc: 'd', icon: 'x' }, { id: 'team-roles', nm: 'Team Roles', desc: 'd', icon: 'x' }];
const LIST = [{ id: 'estimate-creator', on: true, needs: '', team: false, start: 2 }, { id: 'jobs', on: true, needs: '', team: false, start: 1 }, { id: 'charts', on: false, needs: 'a <b>computer</b>', team: false }, { id: 'team-roles', on: false, needs: '', team: true }];
const DAY = { visit: { name: 'Riley <b>Example</b>', what: 'Service visit', address: '12 Sample St', phone: '(555) 555-0188', app: 'jobs', open: { project_id: 'P1' }, started: false, near: 'today', day: '', time: '3:30 pm', act: { label: 'Start', action: 'zjob_set_status', data: { nonce: 'n', id: 7, status: 'in_progress', expected: 'open' } } }, later: 1, notes: [{ key: 'to_bill', text: '1 finished job has no invoice yet', app: 'estimate-creator', open: { estimate_id: 3 } }], tiles: [{ key: 'owed', value: 352.5, money: true, label: 'Owed to you', app: 'estimate-creator', open: { tab: 'invoices' } }, { key: 'waiting', value: 2, label: 'Waiting for a yes', app: 'estimate-creator', open: { tab: 'open' } }], steps: [] };
const words = (n) => (n ? n.textContent.replace(/\u00a0/g, ' ') : '');

function home(own = {}, answer = {}) {
  const sent = [], opened = [];
  const p = page({ html: '<div id="sv-dash"><div id="dash-top"></div><div id="app-grid-container"></div></div><button id="zdz-install-how"></button>', globals: {
    zdzData: { locale: 'en-US', currencySign: '$', userId: 5, apiUrl: 'https://app.example.com/wp-json/zorderz/v1/', ajaxUrl: '/ajax', nonce: 'n', apps: APPS, home: { apps: ['jobs', 'estimate-creator'], may: true, ask: false, day: true, now: DAY, list: LIST, url: 'https://app.example.com/wp-json/zorderz/v1/home', text: TEXT, ...own } },
    openApp: (id, o) => opened.push([id, o ? JSON.parse(JSON.stringify(o)) : null]), refreshIcons() {}, showToast() {}, zdzMapsUrl: (a, o) => 'https://maps.example.com/' + (o.directions ? 'go?' : '?') + encodeURIComponent(a), zdzDeviceClass: () => 'phone',
    fetch: async (url, o) => { sent.push({ url: String(url), body: o.body && typeof o.body === 'string' ? JSON.parse(o.body) : Object.fromEntries(o.body || []) }); const a = typeof answer === 'function' ? answer(String(url)) : answer; return { ok: true, status: 200, headers: { get: () => 'application/json' }, text: async () => JSON.stringify(a), json: async () => a }; },
  } });
  p.run('zorderz/assets/js/zdz-kit.js').run('zorderz/assets/js/zdz-home.js');
  p.doc.dispatchEvent(new p.win.Event('DOMContentLoaded'));
  const btn = (t) => [...p.doc.body.querySelectorAll('button')].filter((b) => words(b) === t || words(b).startsWith(t)).pop();
  return { p, sent, opened, btn, at: () => p.doc.getElementById('zdz-day') };
}

/* ---- the day */

test('the day says who is next, where, and what can be done about it, as text', async () => {
  const h = home();
  assert.match(words(h.at()), /^Next today, 3:30 pmRiley <b>Example<\/b>Service visit12 Sample St/);
  assert.equal(h.at().querySelector('b'), null, 'a customer\'s name is never markup');
  assert.match(words(h.at()), /and 1 more today/);
  assert.deepEqual([...h.at().querySelectorAll('a')].map((a) => a.href), ['https://maps.example.com/go?12%20Sample%20St', 'tel:5555550188']);
  assert.match(words(h.at()), /\$352\.50Owed to you2Waiting for a yes/);
  h.btn('Open').click(); h.btn('$352.50').click(); h.btn('1 finished job').click(); h.btn('New estimate').click();
  assert.deepEqual(h.opened, [['jobs', { project_id: 'P1' }], ['estimate-creator', { tab: 'invoices' }], ['estimate-creator', { estimate_id: 3 }], ['estimate-creator', { tab: 'new' }]]);
});

test('Start is the app\'s own request, and the day is asked for again', async () => {
  const h = home({}, (url) => (/ajax/.test(url) ? { success: true, data: {} } : { ...DAY, visit: { ...DAY.visit, started: true } }));
  h.btn('Start').click();
  await h.p.after(50);
  assert.equal(h.sent[0].body.action, 'zjob_set_status');
  assert.equal(h.sent[0].body.expected, 'open');
  assert.match(h.sent[1].url, /home\/day$/);
  assert.match(words(h.at()), /^Now · Started/);
  assert.ok(!h.btn('Start') || words(h.btn('Start')) !== 'Start', 'once is enough');
});

test('a visit that is going on is finished from home, in the app that it belongs to', () => {
  const then = { label: 'Finish', open: { project_id: 'P1', bucket: 'present', finish: 7 } };
  const h = home({ now: { ...DAY, visit: { ...DAY.visit, started: true, act: undefined, then } } });
  h.btn('Finish').click(); h.btn('Open').click();
  assert.deepEqual(h.opened, [['jobs', then.open], ['jobs', { project_id: 'P1' }]]);
  assert.match(h.btn('Open').className, /secondary/);
  const before = home({ now: { ...DAY, visit: { ...DAY.visit, then } } });
  assert.doesNotMatch(words(before.at()), /Finish/, 'not before it is started');
});

test('with nothing yet it is of use at once: New estimate, and nothing to fill in first (setup.test.mjs has the rest)', () => {
  const empty = { visit: null, later: 0, notes: [], tiles: [], steps: [] };
  const h = home({ now: empty });
  assert.match(words(h.at()), /Nothing booked yet/);
  h.btn('New estimate').click();
  assert.deepEqual(h.opened, [['estimate-creator', { tab: 'new' }]]);
});

test('a home without the day, or without a choice, draws nothing at the top', () => {
  assert.equal(home({ day: false, now: null }).at(), null);
});

/* ---- one person's home: what they begin with, and what waits */

const ALONE = { ...DAY, later: 0, after: [{ near: 'today', day: '', time: '4:30 pm', name: 'Pat <i>Example</i>', app: 'jobs', open: { job: 8 } }, { near: '', day: 'Thu, Mar 11', time: '9:00 am', name: 'Sam', app: 'jobs', open: { job: 9 } }], buttons: [{ label: 'Book a visit', event: 'zjob_book' }], notes: [1, 2, 3, 4, 5].map((n) => ({ key: 'n' + n, text: 'Line ' + n, app: 'estimate-creator', open: { estimate_id: n } })) };

test('alone: an estimate and a visit are begun right under what is next, and the visits after it stand in a line each', () => {
  const h = home({ alone: true, now: ALONE }), heard = [];
  h.p.doc.addEventListener('zjob_book', () => heard.push(1));
  assert.match(words(h.at()), /^Next today, 3:30 pm.*4:30 pmPat <i>Example<\/i>Thu, Mar 11, 9:00 amSamNew estimateBook a visitLine 1/s);
  h.btn('Book a visit').click();
  h.btn('Thu, Mar 11').click();
  assert.deepEqual([heard.length, h.opened], [1, [['jobs', { job: 9 }]]]);
});

test('a line that an app answers right there opens no app', () => {
  const h = home({ alone: true, now: { ...DAY, notes: [{ key: 'next_7', text: 'The visit for Pat is done. What comes next?', app: 'jobs', open: { job: 7 }, event: 'zjob_next' }] } }), heard = [];
  h.p.doc.addEventListener('zjob_next', (e) => heard.push(JSON.parse(JSON.stringify(e.detail))));
  h.btn('The visit for Pat').click();
  assert.deepEqual([heard, h.opened], [[{ job: 7 }], []]);
});

test('alone: work of another day is opened from home, not started; a team\'s card is as it was', () => {
  const now = { ...DAY, visit: { ...DAY.visit, near: '', day: 'Monday, January 4' } };
  const h = home({ alone: true, now });
  assert.match(words(h.at()), /Monday, January 4/);
  assert.equal(h.btn('Start'), undefined);
  assert.match(h.btn('Open').className, /primary/);
  assert.ok(home({ now }).btn('Start'));
  assert.ok(home({ alone: true }).btn('Start'), 'today\'s is');
});

test('alone: the three most pressing lines stand there, the rest a press away', () => {
  const h = home({ alone: true, now: ALONE });
  assert.match(words(h.at()), /Line 1Line 2Line 32 more/);
  assert.doesNotMatch(words(h.at()), /Line 4/);
  h.btn('2 more').click();
  assert.match(words(h.at()), /Line 3Line 4Line 5/);
  assert.doesNotMatch(words(h.at()), /2 more/);
  const few = home({ alone: true, now: { ...ALONE, notes: ALONE.notes.slice(0, 3) } });
  assert.doesNotMatch(words(few.at()), / more/);
});

test('on a team the day is as it was: the estimate stands at its foot, and no app adds a button', () => {
  const h = home({ now: { ...DAY, buttons: ALONE.buttons } });
  assert.match(words(h.at()), /Waiting for a yesNew estimate$/);
  assert.doesNotMatch(words(h.at()), /Book a visit/);
});

test('alone: Add apps begins with what is not there yet, in plain words, the most useful first', async () => {
  const list = [...LIST, { id: 'stock', on: false, needs: '', team: false, place: 9, says: 'What you have on the shelf.' }, { id: 'sketch', on: false, needs: '', team: false, place: 8, says: 'Draw with your finger.' }];
  const h = home({ alone: true, list }, { success: true });
  h.p.win.zdzData.apps = [...APPS, { id: 'stock', nm: 'Stock', desc: 'Inventory and incoming supplier orders', icon: 'x' }, { id: 'sketch', nm: 'Sketch', desc: 'd', icon: 'x' }];
  h.p.win.ZDZHome.add();
  await h.p.after(40);
  const sheet = h.p.doc.querySelector('.zdz-sheet');
  assert.match(words(sheet), /^Add apps.*You can addSketchDraw with your finger\.StockWhat you have on the shelf\..*On your home screen nowJobs.*Estimates.*Connect something first/s);
  assert.doesNotMatch(words(sheet), /Inventory/);
});

/* ---- the question, and Add apps */

test('the question is two answers, alone on its screen, and the page starts again with the one that was given', async () => {
  const h = home({ ask: true, day: false, now: null }, { success: true });
  assert.ok(h.p.doc.body.classList.contains('zdz-asks'), 'the apps wait for the answer');
  assert.ok(!home().p.doc.body.classList.contains('zdz-asks'));
  const off = home({ ask: true, day: false, now: null });
  off.p.win.fetch = async () => { throw new Error('no signal'); };
  off.btn('Just me').click();
  await off.p.after(20);
  assert.ok(!off.p.doc.body.classList.contains('zdz-asks'), 'when it does not get through, the apps are there');
  assert.match(words(h.at()), /Who is this for\?.*Just me.*Me and a team/);
  h.btn('Just me').click();
  await h.p.after(20);
  assert.deepEqual(h.sent.map((s) => [s.url.split('/').pop(), s.body]), [['choice', { who: 'alone', zone: Intl.DateTimeFormat().resolvedOptions().timeZone }]], 'with the clock of this device');
});

test('Add apps says what is ready, what needs a connection, and what is for a team, and keeps the order', async () => {
  const h = home({}, { success: true });
  h.p.win.ZDZHome.add();
  await h.p.after(40);
  const sheet = h.p.doc.querySelector('.zdz-sheet');
  assert.match(words(sheet), /Ready to use.*Jobs.*Estimates.*Connect something first.*Charts.*Needs a <b>computer<\/b>\..*For when you have a team.*Team Roles/s);
  const box = (id) => [...sheet.querySelectorAll('input')].find((i) => i.value === id);
  box('charts').checked = true;
  h.btn('Save').click();
  await h.p.after(40);
  assert.deepEqual(h.sent[0].body, { apps: ['jobs', 'estimate-creator', 'charts'], day: true });
});

test('home never loses its last app', async () => {
  const h = home({}, { success: true });
  h.p.win.ZDZHome.add();
  await h.p.after(40);
  h.p.doc.querySelectorAll('.zdz-sheet input').forEach((i) => { i.checked = false; });
  h.btn('Save').click();
  await h.p.after(40);
  assert.equal(h.sent.length, 0);
  assert.match(words(h.p.doc.querySelector('.zdz-sheet-status')), /at least one app/);
});

test('only an administrator gets the tile, and only the launcher follows the list', () => {
  assert.equal(home({ may: false }).p.win.ZDZHome.addTile(), '');
  assert.match(home().p.win.ZDZHome.addTile(), /Add apps/);
  const app = read('zorderz/assets/js/app.js');
  assert.equal(app.match(/= getHomeApps\(\)/g).length, 3, 'the tiles, the dock and the strip');
  for (const asks of ['var visible = (typeof getVisibleApps', 'var can = (typeof getVisibleApps', 'var hasTile = getVisibleApps()']) { assert.ok(app.includes(asks), 'search and a link still find what is put away: ' + asks); }
});

/* ---- one estimate, one job */

const DETAIL = { id: 3, estimate_number: 'EST-0001', customer_name: 'Riley Example', items: [{ description: 'Service visit', quantity: 1, unit_price: 125 }, { description: 'Labor, per hour', quantity: 2.5, unit_price: 75 }, { description: 'Lamp', quantity: 2, unit_price: 9 }] };
async function bridge(solo, jobs = [], own = {}, detail = DETAIL, now = undefined) {
  const sent = [];
  const p = page({ now, html: '<div class="zest-sheet-wrap"><div class="zest-beside" data-estimate="3"></div></div>', globals: {
    zdzData: { locale: 'en-US', currencySign: '$', l10n: { decimal: '.', thousands: ',' } }, zjob: { ajaxurl: '/ajax', nonce: 'n', canHandoff: '1', solo: solo ? '1' : '', me: '5', components: { visits: 'Visits' }, bookkeeping: [], ...own }, zestWidget: { ajaxurl: '/ajax', nonce: 'e' }, showToast() {}, openApp() {},
    fetch: async (url, o) => { const f = Object.fromEntries(o.body); sent.push(f); const a = { zest_detail: detail, zjob_line_types: { types: ['', 'visits', ''] }, zjob_assignees: { assignees: [{ id: 5, name: 'Me', me: true }] }, zjob_estimate_rollup: { total: jobs.length, counts: {}, jobs, project_id: 'P1' }, zjob_of_estimates: { at: { 3: { job: (jobs.find((j) => j.status !== 'cancelled') || {}).id || 0, yes: detail.yes || '' } } }, zjob_create_from_estimate: { id: 9, message: 'The job is made.', visit: f.start_local ? { id: 9, when: 'Thursday, March 11 at 9:00 AM', name: 'Riley Example', phone: '555 0100' } : undefined } }[f.action]; return { json: async () => ({ success: true, data: a }) }; },
  } });
  p.doc.querySelector('.zest-sheet-wrap').style.zIndex = '100000';   // as Estimates' own stylesheet has it
  p.run('zorderz/assets/js/zdz-kit.js').run('zorderz-apps/apps/jobs/assets/js/estimate-bridge.js');
  await p.after(100);
  const btn = (t) => [...p.doc.body.querySelectorAll('button')].filter((b) => words(b).includes(t)).pop();
  return { p, sent, btn };
}

test('alone: what is counted by a measure stands there as it was said', async () => {
  const b = await bridge(true, [], {}, { ...DETAIL, items: [{ description: 'Paint fence (per sq ft)', quantity: 300, unit_price: 2.5 }, { description: 'Labor (per hour)', quantity: 3, unit_price: 65 }, { description: 'Labor (per hour)', quantity: 1, unit_price: 65 }, { description: 'Doors', quantity: 2, unit_price: 45 }] });
  b.btn('They said yes').click();
  await b.p.after(60);
  assert.deepEqual([...b.p.doc.querySelectorAll('.zdz-sheet li')].map(words), ['Paint fence (300 sq ft)', 'Labor (3 hours)', 'Labor (1 hour)', '2 × Doors']);
});

test('alone: one sheet, one job, its time and how long from the hours on the estimate', async () => {
  const b = await bridge(true);
  b.btn('They said yes').click();
  await b.p.after(60);
  const s = b.p.doc.querySelector('.zdz-sheet');
  assert.match(words(s), /^When do you go\?.*Riley Example · Estimate #EST-0001Service visit2\.5 × Labor, per hour2 × Lamp/);
  assert.doesNotMatch(words(s), /Assign|specialist|Job type/);
  assert.equal(b.p.doc.querySelector('.zdz-sheet-root').style.zIndex, '100001', 'above the estimate it is opened from');
  assert.equal(s.querySelector('select').value, '150');
  b.btn('Book it').click();
  await b.p.after(20);
  assert.match(words(s), /Pick the day first, or press "No day yet"\./, 'the button books, so it wants the day');
  const told = [], heard = [];
  b.p.win.ZJOBBook = { told: (v) => told.push(v) };
  b.p.doc.addEventListener('zjob_estimate_job', (e) => heard.push(e.detail));
  s.querySelector('input[type=date]').value = '2027-03-11';
  b.btn('Book it').click();
  await b.p.after(60);
  assert.deepEqual(heard.map((h) => [h.estimate_id, h.job]), [['3', 9]], 'the estimate hears of it, and reads itself again');
  assert.equal(told.length, 1, 'and the customer can be told at once');
  assert.ok(b.btn('Open the job'), 'the button says what it does from here on');
  const made = b.sent.filter((f) => f.action === 'zjob_create_from_estimate');
  assert.equal(made.length, 1);
  assert.deepEqual([made[0].whole, made[0].assigned_user_id, made[0].start_local, made[0].duration_min, JSON.parse(made[0].lines_json).length], ['1', '5', '2027-03-11 09:00', '150', 3]);
});

test('alone: a job starts when the business opens, and takes what it usually takes where no hours are charged', async () => {
  const b = await bridge(true, [], { usual: '07:30', step: '30', usual_min: '90' }, { ...DETAIL, items: [DETAIL.items[2]] });
  b.btn('They said yes').click();
  await b.p.after(60);
  const s = b.p.doc.querySelector('.zdz-sheet'), t = s.querySelector('input[type=time]');
  assert.deepEqual([t.value, Number(t.step), s.querySelector('select').value], ['07:30', 1800, '90']);
});

test('alone: a job for today is not late the moment it is made; a time somebody chose stays', async () => {
  const at = async (hour, minute, own = {}) => {
    const b = await bridge(true, [], own, DETAIL, new Date(2027, 2, 10, hour, minute).getTime());
    b.btn('They said yes').click();
    await b.p.after(60);
    const s = b.p.doc.querySelector('.zdz-sheet'), day = s.querySelector('input[type=date]'), time = s.querySelector('input[type=time]');
    const say = (i, v) => { i.value = v; i.dispatchEvent(new b.p.win.Event('change')); };
    return { day, time, say };
  };
  const evening = await at(20, 16);
  assert.equal(evening.time.value, '09:00');
  evening.say(evening.day, '2027-03-10');
  assert.equal(evening.time.value, '20:30', 'the next free quarter hour');
  evening.say(evening.day, '2027-03-11');
  assert.equal(evening.time.value, '09:00', 'another day starts when the business does');
  evening.say(evening.time, '08:00');
  evening.say(evening.day, '2027-03-10');
  assert.equal(evening.time.value, '08:00', 'chosen by hand: work that was done this morning');
  const early = await at(6, 5);
  early.say(early.day, '2027-03-10');
  assert.equal(early.time.value, '09:00', 'the usual hour is still to come');
  const last = await at(23, 50);
  last.say(last.day, '2027-03-10');
  assert.equal(last.time.value, '09:00', 'nothing is left of today');
  const half = await at(20, 31, { usual: '07:30', step: '30' });
  half.say(half.day, '2027-03-10');
  assert.equal(half.time.value, '21:00', 'in the business\'s own steps');
});

test('a day nobody has chosen says so, for the phones that show an empty box', async () => {
  const b = await bridge(true);
  b.btn('They said yes').click();
  await b.p.after(60);
  const day = b.p.doc.querySelector('.zdz-sheet input[type=date]');
  assert.equal(day.getAttribute('data-zdz-empty'), 'Choose a day');
  day.value = '2027-03-11';
  day.dispatchEvent(new b.p.win.Event('change'));
  assert.equal(day.getAttribute('data-zdz-empty'), null);
  day.value = '';
  day.dispatchEvent(new b.p.win.Event('input'));
  assert.equal(day.getAttribute('data-zdz-empty'), 'Choose a day');
});

test('alone: the job asks where it is when the estimate does not say, and only then', async () => {
  const b = await bridge(true, [], {}, { ...DETAIL, has_address: false });
  b.btn('They said yes').click();
  await b.p.after(60);
  const s = b.p.doc.querySelector('.zdz-sheet'), at = [...s.querySelectorAll('label')].find((l) => /^Address \(optional\)/.test(words(l)));
  at.querySelector('input').value = ' 12 Sample St, Springfield ';
  b.btn('No day yet').click();
  await b.p.after(60);
  assert.equal(b.sent.find((f) => f.action === 'zjob_create_from_estimate').start_local, '');
  assert.equal(b.sent.find((f) => f.action === 'zjob_create_from_estimate').customer_address, '12 Sample St, Springfield');
  for (const known of [{ has_address: true }, {}]) {   // it is there, or an Estimates from before this one does not say
    const k = await bridge(true, [], {}, { ...DETAIL, ...known });
    k.btn('They said yes').click();
    await k.p.after(60);
    assert.doesNotMatch(words(k.p.doc.querySelector('.zdz-sheet')), /Address/);
  }
});

test('alone: before the first email the business\'s name is asked for; the email waits for the answer and for nothing else', async () => {
  const s = sheet({ alone: true });
  let answer = null;
  const asked = [];
  s.p.win.ZDZSetup = { need: (what) => { asked.push(what); return new Promise((done) => { answer = done; }); } };
  s.btn('Email it').click();
  await s.p.after(10);
  assert.deepEqual([asked, s.posts.length], [['name'], 0]);
  answer(false);
  await s.p.after(10);
  assert.equal(s.posts[0][0], 'zest_approve');
});

test('alone: an estimate that is a job already is not made one again; the button says what it does', async () => {
  for (const status of ['open', 'done']) {
    const b = await bridge(true, [{ id: 9, status, line_sig: '*' }]);
    assert.equal(b.btn('They said yes'), undefined);
    assert.ok(b.btn('Open the job'), status);
  }
  assert.ok((await bridge(true, [{ id: 9, status: 'cancelled', line_sig: '*' }])).btn('They said yes'), 'a cancelled one is none');
  assert.ok((await bridge(true, [], {}, { ...DETAIL, yes: 'yes' })).btn('Make it a job'), 'the yes is known, and there is no job yet');
  const billed = await bridge(true, [], {}, { ...DETAIL, yes: 'billed' });
  assert.ok(!billed.btn('Make it a job') && !billed.btn('They said yes'), 'an invoice was made of it: nothing is left to do here');
  assert.ok((await bridge(false, [{ id: 9, status: 'open', line_sig: 'x' }])).btn('Send as job'), 'a team sends the other lines');
});

test('alone: on the lists each button says where its estimate stands, and all of them are asked about at once', async () => {
  const asked = [], AT = { 3: { job: 0, yes: '' }, 4: { job: 8, yes: 'yes' }, 5: { job: 0, yes: 'yes' }, 6: { job: 0, yes: 'billed' } };
  const row = (id) => '<div class="zest-row" data-id="' + id + '"></div>';
  const p = page({ html: '<div class="zest-w-list" id="zest-open-list">' + row(3) + row(4) + '</div><div class="zest-w-list" id="zest-history-list">' + row(5) + row(6) + row('fb9') + '</div>', globals: {
    zdzData: {}, zjob: { ajaxurl: '/ajax', nonce: 'n', canHandoff: '1', solo: '1', me: '5', components: {}, bookkeeping: [] }, zestWidget: { ajaxurl: '/ajax', nonce: 'e' },
    fetch: async (url, o) => { const f = Object.fromEntries(o.body); asked.push([f.action, f.ids]); return { json: async () => ({ success: true, data: { at: AT } }) }; },
  } });
  p.run('zorderz/assets/js/zdz-kit.js').run('zorderz-apps/apps/jobs/assets/js/estimate-bridge.js');
  await p.after(10);
  assert.deepEqual(p.$$('.zjobx-send').map((b) => words(b)), ['They said yes', 'They said yes'], 'among the ones that wait for a yes that is the word, before the answer is here');
  await p.after(3000);
  assert.deepEqual(asked, [['zjob_of_estimates', '3,4,5,6']]);
  assert.deepEqual(p.$$('.zest-row').map((r) => words(r)), ['They said yes', 'Open the job', 'Make it a job', '', ''], 'nothing is left to do with one that was billed, and the billing system\'s own are not ours');
});

test('alone: one that did not go out says "Send it" and opens there; a no leaves nothing to press', async () => {
  const opened = [], AT = { 3: { job: 0, yes: 'unsent' }, 4: { job: 0, yes: 'no' }, 5: { job: 0, yes: 'off' } };
  const p = page({ html: '<div class="zest-w-list" id="zest-open-list"><div class="zest-row" data-id="3" data-unsent="1"></div><div class="zest-row" data-id="4"></div><div class="zest-row" data-id="5"></div></div>', globals: {
    zdzData: {}, zjob: { ajaxurl: '/ajax', nonce: 'n', canHandoff: '1', solo: '1', me: '5', components: {}, bookkeeping: [] }, zestWidget: { ajaxurl: '/ajax', nonce: 'e' }, ZESTDash: { openEstimate: (id, no, more) => opened.push([id, more.todo]) },
    fetch: async () => ({ json: async () => ({ success: true, data: { at: AT } }) }),
  } });
  p.run('zorderz/assets/js/zdz-kit.js').run('zorderz-apps/apps/jobs/assets/js/estimate-bridge.js');
  await p.after(10);
  assert.equal(words(p.$('.zest-row')), 'Send it', 'before the answer is here');
  await p.after(3000);
  assert.deepEqual(p.$$('.zest-row').map((r) => words(r)), ['Send it', '', ''], 'nor does one that is off the lists');
  p.$('.zjobx-send').click();
  assert.deepEqual(opened, [[3, 'send']]);
});

test('on a team the lines are picked and handed out as before, and a job of the whole estimate is no orphan', async () => {
  const b = await bridge(false, [{ id: 9, status: 'open', line_sig: '*' }]);
  b.btn('Send as job').click();
  await b.p.after(60);
  const m = b.p.doc.getElementById('zjobx-modal');
  assert.match(words(m), /Send as jobs.*Assign to/s);
  assert.doesNotMatch(words(m), /changed\/removed/);
  assert.deepEqual([[...m.querySelectorAll('.zjobx-pick')].map((i) => i.checked), (words(m).match(/Sent ·/g) || []).length], [[false, false, false], 3], 'that job holds every line: none is made twice by one press');
  const c = await bridge(false, [{ id: 9, status: 'cancelled', line_sig: '*' }]);
  c.btn('Send as job').click();
  await c.p.after(60);
  assert.ok([...c.p.doc.querySelectorAll('.zjobx-pick')].some((i) => i.checked), 'a cancelled one holds nothing');
});

test('alone: from a job that is there already, Jobs opens on it, over nothing, and an estimate with unsaved words stays', async () => {
  for (const asks of [false, true]) {
    const b = await bridge(true, [{ id: 9, status: 'open', line_sig: '*' }]);
    const opened = [], est = b.p.doc.querySelector('.zest-sheet-wrap'), x = b.p.doc.createElement('button');
    x.className = 'zest-sheet-close';
    x.addEventListener('click', () => { if (!asks) est.parentNode.removeChild(est); });
    est.appendChild(x);
    b.p.win.openApp = (id, o) => opened.push([id, JSON.stringify(o), !!b.p.doc.querySelector('.zest-sheet-wrap')]);
    b.btn('Open the job').click();
    await b.p.after(700);
    assert.deepEqual(opened, asks ? [] : [['jobs', '{"job":9}', false]]);
  }
});

test('alone: "They said yes" stands first once it was sent, asks for the day, and records the yes itself where there are no jobs', async () => {
  const s = sheet({ alone: true, sent_on: '1/5/2027', approved: 'yes' });
  const all = [...s.p.doc.body.querySelectorAll('.zest-est-actions button')].map(words);
  assert.equal(all[0], 'They said yes');
  assert.match(s.btn('They said yes').className, /primary/);
  const asked = [];
  s.p.win.ZJOBYes = (id) => { asked.push(id); return true; };
  s.btn('They said yes').click();
  await s.p.after(10);
  assert.deepEqual([asked, s.posts.length], [[3], 0], 'Jobs asks for the day, and the yes is recorded with it');
  s.p.win.ZJOBYes = () => false;
  s.btn('They said yes').click();
  await s.p.after(10);
  assert.equal(s.posts[0][0], 'zest_mark_accepted', 'no question: the button says what it does');
  s.p.doc.dispatchEvent(new s.p.win.CustomEvent('zjob_estimate_job', { detail: { estimate_id: '4' } }));
  const before = s.opened.length;
  s.p.doc.dispatchEvent(new s.p.win.CustomEvent('zjob_estimate_job', { detail: { estimate_id: '3', job: 9 } }));
  assert.equal(s.opened.length, before + 1, 'it became a job over there: it is read again, and another one is not');
  const t = sheet({ alone: false, sent_on: '1/5/2027', approved: 'yes' });
  assert.ok(t.btn('Mark accepted') && !t.btn('They said yes'), 'a team records it as before');
});

test('alone: "They said no" is one press and no question, and the same place takes it back', async () => {
  const may = { approve: true, send: true, accept: true, person: true, no: true };
  const s = sheet({ alone: true, sent_on: '1/5/2027', approved: 'yes', may });
  const all = [...s.p.doc.body.querySelectorAll('.zest-est-actions button')].map(words);
  assert.deepEqual(all.slice(0, 2), ['They said yes', 'They said no']);
  s.btn('They said no').click();
  await s.p.after(10);
  assert.deepEqual(JSON.parse(JSON.stringify(s.posts)), [['zest_said_no', { id: 3, back: '' }]]);
  const n = sheet({ alone: true, sent_on: '1/5/2027', approved: 'yes', said_no: true, needs_email: true, may: { accept: true, person: true, no: true } });
  assert.match(words(n.p.doc.body), /They said no\./);
  assert.equal(n.p.doc.querySelector('input'), null, 'nobody asks where it should go');
  assert.doesNotMatch(n.btn('They said yes').className, /primary/);
  n.btn('Open it again').click();
  await n.p.after(10);
  assert.deepEqual(JSON.parse(JSON.stringify(n.posts)), [['zest_said_no', { id: 3, back: '1' }]]);
  assert.equal(sheet({ alone: true, may }).btn('They said no'), undefined, 'not before it went out');
});

/* ---- one press to send */

const STATE = { word: 'Not sent', approved: 'no', approved_by: '', approved_on: '', sent_on: '', accepted: '', email: 'riley@example.com', needs_email: false, own_mail: true, needs_price: false, fp: 'f', invoice: null, may: { approve: true, send: true, accept: true, person: true } };
function sheet(state) {
  const posts = [], opened = [];
  const p = page({ globals: { zdzData: {} } });
  p.run('zorderz-apps/apps/estimate/assets/js/sheet.js');
  const h = (t, c, x) => { const n = p.doc.createElement(t); if (c) { n.className = c; } if (x) { n.textContent = x; } return n; };
  const kit = { h, btn: (l, c, fn) => { const b = h('button', c, l); b.addEventListener('click', fn); return b; }, note: (host, t) => host.appendChild(h('div', '', t)), money: (n) => '$' + n, errText: () => 'err', post: async (a, d) => { posts.push([a, d]); return { success: true, data: { message: 'Approved.' } }; }, confirmBox: (...a) => { if (state.yes) { a[3](); } } };
  const est = { id: 3, d: { state: { ...STATE, ...state } }, busy: () => false, saved() {}, reopen: (...a) => opened.push(a) };
  p.win.ZESTSheet.stand(p.doc.body, est, kit);
  return { p, posts, opened, btn: (t) => [...p.doc.body.querySelectorAll('button')].find((b) => words(b) === t) };
}

test('alone: one press approves it on the server and brings the email up; the word approve is not there', async () => {
  const s = sheet({ alone: true });
  assert.doesNotMatch(words(s.p.doc.body), /[Aa]pprove/);
  assert.equal(s.p.doc.querySelector('input'), null, 'nothing to tick');
  s.btn('Email it').click();
  await s.p.after(10);
  assert.equal(s.posts[0][0], 'zest_approve');
  assert.equal(s.posts[0][1].fp, 'f', 'what is approved is what was on the screen');
  assert.deepEqual(s.opened, [['', false, '.zest-send-go', true]], 'and the sheet stays at "Where it stands"');
});

test('alone, without an address or a price there is nothing to press yet; on a team it is ticked, then approved', () => {
  assert.equal(sheet({ alone: true, needs_email: true }).btn('Email it'), undefined);
  assert.equal(sheet({ alone: true, needs_price: true }).btn('Email it'), undefined);
  const t = sheet({ alone: false });
  assert.match(words(t.p.doc.body), /Not approved yet\./);
  assert.equal(t.btn('Approve').disabled, true);
  assert.equal(t.btn('Email it'), undefined);
});

test('whoever works alone can say later that there is a team', async () => {
  const h = home({ alone: true });
  h.p.win.ZDZHome.add();
  h.btn('I have a team now').click();
  await h.p.after(20);
  assert.deepEqual([h.sent[0].url.replace(/.*\/v1/, ''), h.sent[0].body], ['/home/choice', { who: 'team' }]);
  const t = home();
  t.p.win.ZDZHome.add();
  assert.equal(t.btn('I have a team now'), undefined);
});

/* ---- the site's own invoice, from the estimate it was made of */

test('before the invoice is made the one thing it lacks is asked: how customers pay; then its email comes up', async () => {
  const s = sheet({ yes: true, alone: true, approved: 'yes', accepted: 'Accepted', sent_on: 'today', invoice: { id: 0, number: '', url: '' }, may: { approve: true, send: true, invoice: true, person: true } });
  const asked = [];
  let answer = null;
  s.p.win.ZDZSetup = { need: (what) => { asked.push(what); return new Promise((done) => { answer = done; }); } };
  assert.match(s.btn('Make the invoice').className, /primary/);
  assert.match(s.btn('Email it again').className, /secondary/, 'it is sent: the next step is another one');
  s.btn('Make the invoice').click();
  await s.p.after(10);
  assert.deepEqual([asked, s.posts.length], [['pay'], 0], 'when it is due stands on it, so this comes first');
  answer(false);
  await s.p.after(10);
  assert.deepEqual([s.posts[0][0], s.opened[0].slice(1)], ['zest_make_invoice', [false, '.zest-invoice-go', true]]);
});

const BILL = { id: 7, number: '1002', url: '/x', facts: { owed: 352.5, paid: 0, due: '01/26/2027', sent_on: '', email: 'riley@example.com', ways: [{ key: 'check', label: 'Check' }, { key: 'other', label: 'Other' }] } };

test('an invoice this site keeps is emailed and marked paid from its estimate; nothing of it shows where another way does that', async () => {
  const s = sheet({ alone: true, approved: 'yes', accepted: 'Accepted', sent_on: 'today', invoice: BILL, may: { approve: true, send: true, invoice: true, person: true } });
  assert.match(words(s.p.doc.body), /Invoice #1002: .*352\.5.* to come, due 01\/26\/2027\./);
  s.btn('Email the invoice').click();
  await s.p.after(10);
  assert.deepEqual(s.posts.map((x) => x[0]), ['zest_invoice_preview'], 'read before it goes');
  s.btn('Record a payment').click();
  assert.match(words(s.p.doc.body), /It does not charge anybody\./);
  const box = [...s.p.doc.querySelectorAll('input')].pop();
  assert.equal(box.value, '352.50');
  box.value = '0';
  s.btn('Record it').click();
  assert.equal(s.posts.length, 1, 'no amount, nothing recorded');
  box.value = '100';
  s.btn('Record it').click();
  await s.p.after(10);
  assert.deepEqual(JSON.parse(JSON.stringify(s.posts[1])), ['zest_invoice_paid', { id: 3, amount: '100', method: 'check', owed: '352.5' }]);

  assert.doesNotMatch(words(s.p.doc.body), /estimate changed/);
  const moved = sheet({ approved: 'yes', invoice: { ...BILL, facts: { ...BILL.facts, moved: true } }, may: { invoice: true } });
  assert.match(words(moved.p.doc.body), /The estimate changed after this invoice was made\. The invoice still has the old amount\./);
  const paid = sheet({ approved: 'yes', invoice: { ...BILL, facts: { ...BILL.facts, owed: 0, sent_on: 'today' } }, may: { invoice: true } });
  assert.match(words(paid.p.doc.body), /Invoice #1002 is paid\./);
  assert.equal(paid.btn('Record a payment'), undefined);
  const other = sheet({ approved: 'yes', invoice: { ...BILL, facts: null }, may: { invoice: true } });
  assert.equal(other.btn('Email the invoice'), undefined);
  assert.ok(other.btn('Open invoice #1002'));
});
