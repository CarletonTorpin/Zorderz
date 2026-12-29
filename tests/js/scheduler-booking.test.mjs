/*
 * The Schedule's booking sheet (visits.js, book.js) on a small page with the platform's real kit.
 *
 *   - Days and times are written as the server writes them, in the business's own order and clock.
 *   - Asking the server: a worn-out key is renewed once, a refusal is a sentence, and an account in Privacy View asks
 *     through its own admin-ajax actions with plain fields.
 *   - The sheet shows who, when and where; busy time is said and never forbidden; one press is one booking.
 *   - The time it offers is the first that is free for everybody picked; a day without room and a time gone by are said.
 *   - What became of a visit is told even when its sheet was closed meanwhile, and the week is read again after any answer.
 *   - A job that is booked already opens on its visit; a visit somebody else has is only told.
 *   - Project ids are text all the way.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, settle, fromPhp } from './support/schedule-page.mjs';

const PROJECT = '01J8ZQ4T7M0000000000000001';
const SAM = { user_id: 3, name: 'Sam Example', initials: 'SE', installs: true, me: true };
const RILEY = { user_id: 4, name: 'Riley Example', initials: 'RE', installs: true, me: false };
const JORDAN = { user_id: 2, name: 'Jordan Example', initials: 'JE', installs: false, me: false };

const options = (over = {}) => ({
  success: true, token: 'tok', kind: 'install', origin: { ns: 'project', ref_id: PROJECT }, place: { street: '12 Sample Street', city: 'Springfield', address: '' },
  duration_min: 120, hint: null, crew_default: [3], people: [SAM, RILEY, JORDAN], can_book_others: true, booked: null, suggested: { date: '2026-11-27', start: '10:00', end: '12:00' }, ...over,
});
const DAYS = [
  { date: '2026-11-25', label: 'Wed Nov 25', off: false, busy: [] },
  { date: '2026-11-26', label: 'Thu Nov 26', off: true, busy: [] },
  { date: '2026-11-27', label: 'Fri Nov 27', off: false, busy: [{ start: '08:00', end: '10:00' }, { start: '12:00', end: '13:00' }] },
];
const booked = (a) => ({ success: true, appointment: { id: 111, date: a.body.date, start: a.body.start, end: a.body.end, crew: [], title: '', kind: 'install', project_id: PROJECT }, line: 'Booked Fri Nov 27, 10 AM to 12 PM · SE', moved: false, warnings: [] });

async function sheet(over = {}, routes = {}, setup = {}, ask = { ns: 'project', ref: PROJECT }) {
  const p = page({ ...setup, routes: { '/book/options*': options(over), '/book/days*': { success: true, days: DAYS }, 'POST /book': booked, ...routes } });
  p.run('kit', 'visits.js', 'book.js');
  assert.equal(p.win.ZSCHBook.open(ask), true);
  await settle();
  return p;
}
const chips = (p) => p.$$('[data-user]').map((c) => p.text(c));
const on = (p) => p.$$('[data-user]').filter((c) => c.getAttribute('aria-pressed') === 'true').map((c) => +c.getAttribute('data-user'));
const times = (p) => [p.$('[data-time="start"]').value, p.$('[data-time="end"]').value];

/* ── words for days and times ─────────────────────────────────── */

test('days and times read the business\'s way', () => {
  const V = page().run('visits.js').win.ZSCHVisits;
  assert.equal(V.range('14:00', '16:00'), '2 to 4 PM');
  assert.equal(V.range('09:30', '11:00'), '9:30 to 11 AM');
  assert.equal(V.range('11:00', '13:00'), '11 AM to 1 PM');
  assert.equal(V.range('22:00', '24:00'), '10 PM to midnight');
  assert.equal(V.range('00:00', '24:00'), 'all day');
  assert.equal(V.range('', ''), 'all day');
  assert.equal(V.day('2026-11-27'), 'Fri Nov 27');
  assert.equal(V.week('2026-11-23', '2026-11-29'), 'Nov 23 to 29');
  assert.equal(V.week('2026-11-30', '2026-12-06'), 'Nov 30 to Dec 6');
  assert.equal(V.addDays('2026-10-30', 3), '2026-11-02', 'over a clock change');
  assert.equal(V.addDays('2026-12-31', 1), '2027-01-01');
});

test('a business with a 24-hour clock that writes the day first gets both', () => {
  const V = page({ data: { clock: '24', day_first: '1', locale: 'en-GB' } }).run('visits.js').win.ZSCHVisits;
  assert.equal(V.range('14:00', '16:30'), '14:00 to 16:30');
  assert.equal(V.day('2026-11-27'), 'Fri 27 Nov');
  assert.equal(V.week('2026-11-23', '2026-11-29'), '23 to 29 Nov');
  assert.equal(V.week('2026-11-30', '2026-12-06'), '30 Nov to 6 Dec');
});

test('today is the business\'s day, not the phone\'s', () => {
  const at = (tz) => page({ data: { tz }, now: '2026-11-26T03:30:00Z' }).run('visits.js').win.ZSCHVisits.now();
  assert.deepEqual({ ...at('America/New_York') }, { date: '2026-11-25', min: 22 * 60 + 30 });
  assert.deepEqual({ ...at('Europe/London') }, { date: '2026-11-26', min: 3 * 60 + 30 });
});

test('times off the grid are rounded outward, inside the hours offered', () => {
  const V = page().run('visits.js').win.ZSCHVisits;
  assert.deepEqual([...V.snap('09:10', '10:40')], ['09:00', '11:00']);
  assert.deepEqual([...V.snap('05:00', '05:30')], ['06:00', '']);
  assert.deepEqual([...V.snap('20:00', '21:00')], ['18:30', '19:00']);
  assert.equal(V.snap('', '10:00'), null);
  assert.equal(V.toMin('24:30'), -1);
});

test('two people with one first name are told apart', () => {
  const V = page().run('visits.js').win.ZSCHVisits;
  const n = V.shortNames([SAM, { user_id: 9, name: 'Sam Sample' }, RILEY]);
  assert.deepEqual({ ...n }, { 3: 'Sam E (you)', 9: 'Sam S', 4: 'Riley' });
});

test('an account that is gone has no first name: its words stay whole', () => {
  const V = page().run('visits.js').win.ZSCHVisits;
  const n = V.shortNames([{ user_id: 7, name: 'Someone who left', gone: true }, { user_id: 8, name: 'Someone who left', gone: true }, RILEY]);
  assert.deepEqual({ ...n }, { 7: 'Someone who left', 8: 'Someone who left', 4: 'Riley' });
});

/* ── asking the server ────────────────────────────────────────── */

test('a site on plain links joins a path\'s query to its own', async () => {
  const p = page({ data: { restUrl: 'https://app.example.com/?rest_route=/zorderz/v1/scheduler' }, routes: {} }).run('kit', 'visits.js');
  let url = '';
  p.win.fetch = async (u) => { url = u; return { status: 200, ok: true, text: async () => '{"success":true}' }; };
  assert.equal((await p.win.ZSCHVisits.api('/board?days=7&start=2026-11-23')).success, true);
  assert.equal(url, 'https://app.example.com/?rest_route=/zorderz/v1/scheduler/board&days=7&start=2026-11-23');
});

test('a page open longer than its key lasts renews it once and goes on', async () => {
  const p = page({ routes: {
    'POST /book/7/cancel': (a) => (a.nonce === 'new' ? { success: true, id: 7 } : { __status: 403, code: 'rest_cookie_invalid_nonce', message: 'Cookie check failed' }),
    'POST zdz_fresh_nonce': { rest: 'new' },
  } }).run('kit', 'visits.js');
  const r = await p.win.ZSCHVisits.api('/book/7/cancel', { method: 'POST', body: {} });
  assert.equal(r.success, true);
  assert.deepEqual(p.asked.map((a) => a.action || a.nonce), ['fresh', 'zdz_fresh_nonce', 'new']);
});

test('any other refusal and a lost signal are sentences, and a write is never sent again by itself', async () => {
  let n = 0;
  const p = page({ routes: {
    '/a': { __status: 404, code: 'zsch_unavailable', message: 'Not available.' },
    '/b': 'nonsense',
    'POST /c': () => { n++; return new Error('offline'); },
  } }).run('kit', 'visits.js');
  assert.equal((await p.win.ZSCHVisits.api('/a')).error, 'Not available.');
  assert.equal((await p.win.ZSCHVisits.api('/b')).error, 'The server sent something unexpected. Try again.');
  assert.match((await p.win.ZSCHVisits.api('/c', { method: 'POST', body: {} })).error, /No connection/);
  assert.equal(n, 1);
});

test('an account in Privacy View asks through its own actions, with plain fields', async () => {
  const p = page({ data: { pv: '1', pvNonce: 'pvn', restUrl: '', nonce: '' }, routes: { 'POST *': (a) => ({ success: true, got: a.action }) } }).run('kit', 'visits.js');
  const V = p.win.ZSCHVisits;
  await V.api('/book/options?ns=project&ref=' + PROJECT);
  await V.api('/book/days?user_ids=3,8&from=&count=10&exclude=7');
  await V.api('/board?days=7');
  await V.api('/book', { method: 'POST', body: { token: 't', date: 'd', start: 's', end: 'e', crew: [3, 8], note: 'n', client_request_id: 'k', shown: { date: 'x', start: 'y', end: 'z', crew: [3] } } });
  await V.api('/book/7/move', { method: 'POST', body: { date: 'd', start: 's', end: 'e', crew: [3], client_request_id: 'k' } });
  await V.api('/book/7/cancel', { method: 'POST', body: {} });
  assert.deepEqual(p.asked.map((a) => a.fields), [
    { action: 'zsch_pv_options', nonce: 'pvn', ns: 'project', ref: PROJECT, appt: '' },
    { action: 'zsch_pv_days', nonce: 'pvn', user_ids: ['3', '8'], from: '', count: '10', exclude: '7' },
    { action: 'zsch_pv_board', nonce: 'pvn', start: '', days: '7' },
    { action: 'zsch_pv_book', nonce: 'pvn', date: 'd', start: 's', end: 'e', crew: ['3', '8'], sheet: 't', note: 'n', client_request_id: 'k', shown_date: 'x', shown_start: 'y', shown_end: 'z' },
    { action: 'zsch_pv_move', nonce: 'pvn', date: 'd', start: 's', end: 'e', crew: ['3'], id: '7', client_request_id: 'k' },
    { action: 'zsch_pv_cancel', nonce: 'pvn', id: '7' },
  ]);
  for (const { fields } of p.asked) {
    const sent = Object.keys(fields).filter((k) => k !== 'action' && k !== 'nonce').sort();
    assert.deepEqual(sent, [...fromPhp('fields')[fields.action]].sort(), fields.action + ': exactly what the server lets it carry');
  }
  const no = await V.api('/projects/search?q=sample');
  assert.deepEqual([no.success, no.error], [false, 'Not available in Privacy View.']);
  assert.equal(p.asked.length, 6, 'and nothing is asked for that');
});

/* ── the sheet ────────────────────────────────────────────────── */

test('the sheet says what, where, who and when, and one press books it', async () => {
  const p = await sheet();
  assert.equal(p.$('.zdz-sheet-title').textContent, 'Book install');
  assert.match(p.text(), /12 Sample Street, Springfield/);
  assert.deepEqual(chips(p), ['SE Sam (you) Lead', 'RE Riley Installer', 'JE Jordan']);
  assert.deepEqual(times(p), ['10:00', '12:00'], 'the free time the server found');
  assert.equal(p.$('.zsch-bk-pick input').value, '2026-11-27');
  assert.equal(p.$('.zsch-bk-sheet').parentNode.style.zIndex, '100080');
  assert.equal(p.asked[0].path, '/book/options?ns=project&ref=' + PROJECT);

  await p.type('.zsch-bk textarea', 'Gate code is on the door');
  await p.press('[data-zsch-book="go"]');
  const b = p.last().body;
  assert.deepEqual([b.token, b.date, b.start, b.end, b.crew, b.note], ['tok', '2026-11-27', '10:00', '12:00', [3], 'Gate code is on the door']);
  assert.match(b.client_request_id, /^key-/);
  assert.match(p.text(), /Booked Fri Nov 27, 10 AM to 12 PM · SE/);
  assert.deepEqual(p.told.map((e) => e.name), ['zsch_booked', 'zdz:schedule-changed']);
  assert.equal(p.told[0].detail.origin.ref_id, PROJECT);
});

test('busy time and days off are said, never forbidden', async () => {
  const p = await sheet();
  assert.match(p.text(), /Busy 8 to 10 AM/);
  await p.type('[data-time="start"]', '09:00');
  assert.match(p.text(), /This overlaps busy time \(8 to 10 AM\)\. You can still book it\./);
  await p.type('[data-time="start"]', '10:00');
  assert.deepEqual(times(p), ['10:00', '12:00'], 'the visit keeps its length');
  assert.doesNotMatch(p.text(), /You can still book it/);
  await p.press('[data-date="2026-11-26"]');
  assert.match(p.text(), /That is a day off\. You can still book it\./);
  await p.press('[data-zsch-book="go"]');
  assert.equal(p.last().body.date, '2026-11-26');
});

test('another day goes to its first free time, and today never to one that has passed', async () => {
  const p = await sheet({ duration_min: 60 });
  await p.press('[data-date="2026-11-27"]');
  assert.deepEqual(times(p), ['10:00', '12:00'], 'after the busy morning, as long as it was');
  await p.press('[data-date="2026-11-25"]');
  assert.deepEqual(times(p), ['10:00', '12:00'], 'it is 10 AM in the business\'s day');
  assert.deepEqual(p.$$('[data-date]').map((d) => p.text(d)), ['Wed Nov 25 Free', 'Thu Nov 26 Off', 'Fri Nov 27 3 h busy']);
});

test('a day picked by its date is looked up on its own', async () => {
  const p = await sheet({}, { '/book/days*': (a) => ({ success: true, days: /count=1(&|$)/.test(a.path) ? [{ date: '2027-01-09', label: 'Sat Jan 9', off: false, busy: [{ start: '08:00', end: '09:00' }] }] : DAYS }) });
  await p.type('.zsch-bk-pick input', '2027-01-09');
  assert.match(p.asked.filter((a) => /days/.test(a.path)).pop().path, /user_ids=3&from=2027-01-09&count=1$/);
  assert.deepEqual(times(p), ['09:00', '11:00']);
  assert.match(p.text(), /Busy 8 to 9 AM/);
});

test('busy times that could not be read are said to be unread', async () => {
  const p = await sheet({}, { '/book/days*': { success: false, error: 'x' } });
  assert.match(p.text(), /Busy times could not be read just now\./);
  await p.press('[data-zsch-book="go"]');
  assert.equal(p.last().path, '/book', 'and the visit can still be booked');
});

test('the first person picked leads and the busy times follow the crew', async () => {
  const p = await sheet({ crew_default: [] });
  assert.match(p.text(), /Pick who goes\./);
  await p.press('[data-zsch-book="go"]');
  assert.equal(p.asked.some((a) => a.method === 'POST'), false, 'nobody going is not a booking');
  await p.press('[data-user="4"]');
  await p.press('[data-user="3"]');
  assert.deepEqual(chips(p), ['SE Sam (you) Helper', 'RE Riley Lead', 'JE Jordan']);
  assert.match(p.asked.filter((a) => /days/.test(a.path)).pop().path, /user_ids=4,3&/);
  assert.match(p.text(), /The first one picked leads; the others help\./);
  await p.press('[data-zsch-book="go"]');
  assert.deepEqual(p.last().body.crew, [4, 3]);
});

test('somebody who books only for themselves leads their own visit and may bring a helper', async () => {
  const p = await sheet({ can_book_others: false, crew_default: [4] });
  assert.deepEqual(on(p), [3]);
  assert.equal(p.$('[data-user="3"]').disabled, true);
  await p.press('[data-user="4"]');
  await p.press('[data-zsch-book="go"]');
  assert.deepEqual(p.last().body.crew, [3, 4]);
});

test('a full crew takes nobody else', async () => {
  const p = await sheet({}, {}, { data: { crew_max: '2' } });
  await p.press('[data-user="4"]');
  assert.equal(p.$('[data-user="2"]').disabled, true);
  await p.press('[data-user="3"]');
  assert.equal(p.$('[data-user="2"]').disabled, false);
  assert.equal(p.$('[data-user="4"]').getAttribute('aria-label'), 'Riley, Lead');
});

test('a day the job suggests fills the sheet, says so, and stays when another day is tapped', async () => {
  const p = await sheet({ crew_default: [], hint: { date: '2026-11-27', start: '13:00', end: '', assignee_user_id: 4, basis: 'From the invoice' } });
  assert.match(p.text(), /Suggested: Fri Nov 27, 1 PM · RE From the invoice/);
  assert.deepEqual(on(p), [4]);
  assert.deepEqual(times(p), ['13:00', '15:00']);
  await p.press('[data-date="2026-11-25"]');
  assert.deepEqual(times(p), ['13:00', '15:00']);

  const old = await sheet({ hint: { date: '2026-11-20', start: '13:00', end: '', assignee_user_id: 4, basis: '' } });
  assert.doesNotMatch(old.text(), /Suggested/, 'a day that has passed is not suggested');
});

test('a refused booking says why above the form and can be pressed again with the same key', async () => {
  let n = 0;
  const p = await sheet({}, { 'POST /book': (a) => (n++ ? booked(a) : { success: false, error: 'That day has passed. Pick today or a later day.' }) });
  await p.press('[data-zsch-book="go"]');
  assert.match(p.text(), /That day has passed/);
  assert.equal(p.$('[data-zsch-book="go"]').textContent, 'Book');
  await p.press('[data-zsch-book="go"]');
  const keys = p.asked.filter((a) => a.method === 'POST').map((a) => a.body.client_request_id);
  assert.equal(keys[0], keys[1]);
  assert.match(p.text(), /Booked Fri Nov 27/);
});

test('two quick taps send one booking', async () => {
  const p = await sheet();
  const go = p.$('[data-zsch-book="go"]');
  go.click(); go.click();
  go.disabled = false; go.click();
  await settle();
  assert.equal(p.asked.filter((a) => a.path === '/book').length, 1);
});

test('Undo is there for ten seconds and takes the visit back', async () => {
  const cancel = { 'POST /book/111/cancel': { success: true, id: 111 } };
  const p = await sheet({}, cancel);
  await p.press('[data-zsch-book="go"]');
  await p.press('[data-zsch-book="undo"]');
  assert.equal(p.last().path, '/book/111/cancel');
  assert.match(p.text(), /Undone\. The visit is removed\./);
  assert.equal(p.told.filter((e) => e.name === 'zsch_booking_cancelled')[0].detail.id, 111);

  const late = await sheet({}, cancel);
  await late.press('[data-zsch-book="go"]');
  await late.pass(10000);
  assert.equal(late.$('[data-zsch-book="undo"]'), null);
});

/* ── the time it offers ───────────────────────────────────────── */

const day = (date, busy = [], off = false) => ({ date, label: date, off, busy: busy.map(([start, end]) => ({ start, end })) });
const ALL = ['00:00', '24:00'];
/** The days answered by who is asked about: { '3': days, '3,4': days, '': days }. */
const by = (who) => ({ '/book/days*': (a) => ({ success: true, days: who[/user_ids=([^&]*)/.exec(a.path)[1]] || [] }) });
const when = (p) => [p.$('.zsch-bk-pick input').value, ...times(p)];
const says = (p) => (p.$('.zsch-bk-clash').hidden ? '' : p.$('.zsch-bk-clash').textContent);
const AFTERNOON = { now: '2026-11-25T19:10:00Z' };   // ten past two in New York

test('the first free time is offered: today from the next half-hour on, and a day with room before a full one', async () => {
  const free = { suggested: null };
  const today = await sheet(free, by({ 3: [day('2026-11-25'), day('2026-11-27')] }), AFTERNOON);
  assert.deepEqual(when(today), ['2026-11-25', '14:30', '16:30']);
  const full = await sheet(free, by({ 3: [day('2026-11-25', [['15:00', '18:00']]), day('2026-11-26', [], true), day('2026-11-27', [ALL]), day('2026-11-30', [['08:00', '09:30']])] }), AFTERNOON);
  assert.deepEqual(when(full), ['2026-11-30', '09:30', '11:30'], 'today has no two hours left, then a day off, then a full day');
  const never = await sheet(free, by({ 3: [day('2026-11-26', [], true), day('2026-11-27', [ALL])] }), AFTERNOON);
  assert.deepEqual(when(never), ['2026-11-27', '08:00', '10:00'], 'no room anywhere: the first day that is no day off');
  assert.equal(says(never), 'There is no room for 2 hours after 8 AM that day. This overlaps busy time (all day). You can still book it.');
});

test('the hours are the business\'s own', async () => {
  const p = await sheet({ suggested: null, duration_min: 45 }, by({ 3: [day('2026-11-26', [['10:00', '19:00']])] }), { data: { clock: '24', times: { first: 540, last: 1200, step: 15, usual: 600 } } });
  assert.deepEqual(when(p), ['2026-11-26', '19:00', '19:45']);
  await p.type('[data-time="start"]', '11:00');
  assert.equal(says(p), 'This overlaps busy time (10:00 to 19:00). You can still book it.', 'there is room, only not then');
  const none = await sheet({ suggested: null, duration_min: 45 }, by({ 3: [day('2026-11-26', [['09:00', '20:00']])] }), { data: { clock: '24', times: { first: 540, last: 1200, step: 15, usual: 600 } } });
  assert.equal(says(none), 'There is no room for 45 minutes after 10:00 that day. This overlaps busy time (09:00 to 20:00). You can still book it.');
});

test('the server\'s free time is the lead\'s: it stays only while it fits everybody picked', async () => {
  const S = { suggested: { date: '2026-11-27', start: '09:00', end: '11:00' } };
  const days = { 3: [day('2026-11-26'), day('2026-11-27')], '3,4': [day('2026-11-26', [['08:00', '13:00']]), day('2026-11-27', [['10:00', '12:00']])] };
  const one = await sheet(S, by(days));
  assert.deepEqual(when(one), ['2026-11-27', '09:00', '11:00']);
  await one.press('[data-user="4"]');
  assert.deepEqual(when(one), ['2026-11-26', '13:00', '15:00'], 'the first that fits both');
  const two = await sheet({ ...S, crew_default: [3, 4] }, by(days));
  assert.deepEqual(when(two), ['2026-11-26', '13:00', '15:00']);
  // A day past the ones on the sheet is looked at too.
  const far = await sheet({ suggested: { date: '2026-12-20', start: '09:00', end: '11:00' }, crew_default: [3, 4] }, { '/book/days*': (a) => ({ success: true, days: /from=2026-12-20/.test(a.path) ? [day('2026-12-20', [['09:00', '10:00']])] : days['3,4'] }) });
  assert.deepEqual(when(far), ['2026-11-26', '13:00', '15:00']);
});

test('nobody picked yet: nobody\'s busy time, and the first free time of whoever is picked then', async () => {
  const days = { '': [day('2026-11-26'), day('2026-11-27')], 3: [day('2026-11-26', [ALL])], 4: [day('2026-11-26', [ALL]), day('2026-11-27', [['08:00', '09:00']])], '4,2': [day('2026-11-26', [ALL]), day('2026-11-27', [['08:00', '11:00']])] };
  const p = await sheet({ crew_default: [], suggested: null }, by(days));
  assert.match(p.asked.filter((a) => /days/.test(a.path))[0].path, /user_ids=&/, 'not the days of the one who books');
  assert.deepEqual([when(p), says(p)], [['2026-11-26', '08:00', '10:00'], '']);
  assert.deepEqual(p.$$('[data-date]').map((d) => p.text(d)), ['2026-11-26', '2026-11-27'], 'a day is neither free nor busy yet');
  await p.press('[data-user="4"]');
  assert.deepEqual(when(p), ['2026-11-27', '09:00', '11:00']);
  await p.type('[data-time="start"]', '10:00');
  await p.press('[data-user="2"]');
  assert.deepEqual([when(p), says(p)], [['2026-11-27', '10:00', '12:00'], 'This overlaps busy time (8 to 11 AM). You can still book it.'], 'a time chosen by hand stays');
  await p.press('[data-zsch-book="go"]');
  assert.deepEqual(p.last().body.shown, { date: '2026-11-26', start: '08:00', end: '10:00', crew: [] }, 'what was offered first is what is remembered');
});

test('a day chosen by hand stays, with its first free time for whoever is picked next', async () => {
  const p = await sheet({ suggested: null }, by({ 3: [day('2026-11-26'), day('2026-11-27')], '3,4': [day('2026-11-26'), day('2026-11-27', [['08:00', '12:00']])] }));
  await p.press('[data-date="2026-11-27"]');
  await p.press('[data-user="4"]');
  assert.deepEqual(when(p), ['2026-11-27', '12:00', '14:00']);
});

test('a slow answer about whoever was picked before changes nothing', async () => {
  const wait = {};
  const p = await sheet({ crew_default: [], suggested: null }, { '/book/days*': (a) => {
    const who = /user_ids=([^&]*)/.exec(a.path)[1], answer = { success: true, days: who === '4' ? [day('2026-11-27', [['08:00', '11:00']])] : [day('2026-11-26')] };
    return who === '4' ? new Promise((r) => { wait.riley = () => r(answer); }) : answer;
  } });
  p.$('[data-user="4"]').click();
  await settle();
  await p.press('[data-user="4"]');   // taken off again before the answer
  wait.riley();
  await settle();
  assert.deepEqual([when(p), p.$$('[data-date]').length], [['2026-11-26', '08:00', '10:00'], 1]);
});

test('a day without room and a time gone by are said, and the visit can still be booked', async () => {
  const late = { now: '2026-11-25T23:10:00Z' };   // ten past six in the evening
  const p = await sheet({ suggested: null }, by({ 3: [day('2026-11-25'), day('2026-11-26'), day('2026-11-27', [ALL])] }), late);
  assert.deepEqual(when(p), ['2026-11-26', '08:00', '10:00']);
  await p.press('[data-date="2026-11-25"]');
  assert.deepEqual([when(p), says(p)], [['2026-11-25', '08:00', '10:00'], 'There is no room left for 2 hours today. That time has passed. You can still book it.']);
  await p.press('[data-date="2026-11-27"]');
  assert.equal(says(p), 'There is no room for 2 hours after 8 AM that day. This overlaps busy time (all day). You can still book it.');
  await p.press('[data-date="2026-11-26"]');
  assert.equal(says(p), '');
  const noon = await sheet({ suggested: null }, by({ 3: [day('2026-11-25')] }), AFTERNOON);
  await noon.type('[data-time="start"]', '14:00');
  assert.equal(says(noon), '', 'ten minutes ago is now');
  await noon.type('[data-time="start"]', '13:30');
  assert.equal(says(noon), 'That time has passed. You can still book it.');
  await noon.press('[data-zsch-book="go"]');
  assert.equal(noon.last().body.start, '13:30');
});

test('a day named before the calendars have answered gets the job\'s length', async () => {
  let go;
  const p = page({ routes: { '/book/options*': options({ suggested: null }), '/book/days*': (a) => (/count=10/.test(a.path) ? new Promise((r) => { go = () => r({ success: true, days: DAYS }); }) : { success: true, days: [day('2027-01-08', [['08:00', '09:00']])] }) } }).run('kit', 'visits.js', 'book.js');
  p.win.ZSCHBook.open({ ns: 'project', ref: PROJECT });
  await settle();
  await p.type('.zsch-bk-pick input', '2027-01-08');
  assert.deepEqual(when(p), ['2027-01-08', '09:00', '11:00']);
  go();
  await settle();
  assert.deepEqual(when(p), ['2027-01-08', '09:00', '11:00'], 'and the day stays when they have');
});

/* ── an answer that is not sure, or comes too late ────────────── */

test('after any no the week is read again: the visit may be there all the same', async () => {
  const p = await sheet({}, { 'POST /book': { success: false, error: 'The visit may have been booked. Look at the week before you try again.' } });
  await p.press('[data-zsch-book="go"]');
  assert.match(p.text(), /Look at the week before you try again/);
  assert.deepEqual(p.told.map((e) => e.name), ['zdz:schedule-changed']);
  const lost = await sheet({}, { 'POST /book': () => new Error('offline') });
  await lost.press('[data-zsch-book="go"]');
  assert.deepEqual(lost.told.map((e) => e.name), ['zdz:schedule-changed'], 'and after none at all');
});

test('a sheet closed while it was on its way: what became of the visit is said by the page', async () => {
  const said = async (route, answer, press, over = {}) => {
    let go;
    const p = await sheet(over, { [route]: () => new Promise((r) => { go = () => r(answer); }) });
    for (const b of press) { p.$(b).click(); await settle(); }
    p.win.ZSCHBook.close();
    go();
    await settle();
    const t = p.$('.zdz-toast');
    return t && [t.textContent, t.className.split('zdz-toast--')[1], p.told.map((e) => e.name).join()];
  };
  const BOOK = ['[data-zsch-book="go"]'], CANCEL = ['[data-zsch-book="cancel"]', '[data-zsch-book="cancel"]'], MINE = { token: '', booked: HAVE };
  const line = booked({ body: {} });
  assert.deepEqual(await said('POST /book', line, BOOK), ['Booked Fri Nov 27, 10 AM to 12 PM · SE', 'success', 'zsch_booked,zdz:schedule-changed']);
  assert.deepEqual(await said('POST /book', { success: false, error: 'This job already has a visit booked.' }, BOOK), ['This job already has a visit booked.', 'error', 'zdz:schedule-changed']);
  assert.deepEqual(await said('POST /book/7/move', { success: false }, BOOK, MINE), ['That was not moved. Try again.', 'error', 'zdz:schedule-changed']);
  assert.deepEqual(await said('POST /book/7/cancel', { success: true, id: 7 }, CANCEL, MINE), ['Visit cancelled.', 'success', 'zsch_booking_cancelled,zdz:schedule-changed']);
  assert.deepEqual(await said('POST /book/7/cancel', { success: false }, CANCEL, MINE), ['That was not cancelled. Try again.', 'error', 'zdz:schedule-changed']);
});

test('that message stands above every other sheet while it is there', async () => {
  let go;
  const p = await sheet({}, { 'POST /book': (a) => new Promise((r) => { go = () => r(booked(a)); }) });
  p.$('[data-zsch-book="go"]').click();
  await settle();
  p.win.ZSCHBook.close();
  p.win.ZDZ.ui.sheet({ title: 'A Project' });
  go();
  await settle();
  const host = p.$('#toast-container');
  assert.ok(+host.style.zIndex > 100080, 'above where the booking sheet lies');
  await p.pass(6000);
  await p.pass(8000);
  assert.equal(host.style.zIndex, '', 'and back in its place afterwards');
});

/* ── a visit that is there already ────────────────────────────── */

const HAVE = { appt_id: 7, date: '2026-11-27', start: '14:15', end: '16:00', crew: [4, 3], can_move: true };

test('a job that is booked already opens on its visit and never books a second', async () => {
  const p = await sheet({ token: '', booked: HAVE, crew_default: [4, 3] }, { 'POST /book/7/move': (a) => ({ ...booked(a), moved: true, line: 'Moved to Fri Nov 27, 2 to 5 PM · RE, SE' }) });
  assert.equal(p.$('.zdz-sheet-title').textContent, 'Move this visit');
  assert.match(p.text(), /Already booked for Fri Nov 27, 2:15 to 4 PM\. You can move it\./, 'the times it has, not the ones the boxes can show');
  assert.deepEqual(times(p), ['14:00', '16:00']);
  assert.equal(p.$('.zsch-bk textarea'), null);
  assert.equal(p.$('[data-zdz-schedule-more]'), null);
  assert.equal(p.$('[data-user="4"]').disabled, true, 'the lead stays');
  assert.match(p.asked.filter((a) => /days/.test(a.path)).pop().path, /exclude=7$/, 'it does not clash with itself');
  await p.press('[data-user="2"]');
  await p.type('[data-time="end"]', '17:00');
  await p.press('[data-zsch-book="go"]');
  assert.equal(p.last().path, '/book/7/move');
  assert.deepEqual([p.last().body.start, p.last().body.end, p.last().body.crew], ['14:00', '17:00', [4, 3, 2]]);
  assert.equal('token' in p.last().body, false);
  assert.equal(p.$('[data-zsch-book="undo"]'), null);
});

test('a visit somebody else moved meanwhile: said, and a second press is meant', async () => {
  let n = 0;
  const p = await sheet({ token: '', booked: HAVE, crew_default: [4, 3] }, { 'POST /book/7/move': (a) => (n++ ? { ...booked(a), moved: true, line: 'Moved to Fri Nov 27, 2 to 4 PM' } : { success: false, error: 'Somebody moved this visit just now: it is on Mon Nov 30, 9 to 11 AM.', was: '2026-11-30 09:00 11:00' }) });
  await p.press('[data-zsch-book="go"]');
  assert.equal(p.last().body.was, '2026-11-27 14:15 16:00');
  assert.match(p.text(), /it is on Mon Nov 30, 9 to 11 AM/);
  await p.press('[data-zsch-book="go"]');
  assert.equal(p.last().body.was, '2026-11-30 09:00 11:00');
  assert.match(p.text(), /Moved to Fri Nov 27/);
});

test('cancelling takes two taps, and the first is forgotten after a while', async () => {
  const p = await sheet({ token: '', booked: HAVE }, { 'POST /book/7/cancel': { success: true, id: 7 } }, {}, { appt: 7 });
  assert.equal(p.asked[0].path, '/book/options?ns=&ref=&appt=7', 'a visit is enough, without a Project');
  assert.match(p.text(), /Booked for Fri Nov 27, 2:15 to 4 PM\./);
  const b = p.$('[data-zsch-book="cancel"]');
  await p.press(b);
  assert.equal(b.textContent, 'Yes, cancel this visit');
  await p.pass(6000);
  assert.equal(b.textContent, 'Cancel visit');
  await p.press(b);
  await p.press(b);
  assert.equal(p.last().path, '/book/7/cancel');
  assert.match(p.text(), /Visit cancelled\./);
});

test('a visit somebody else has is only told', async () => {
  const p = await sheet({ token: '', booked: { ...HAVE, can_move: false } });
  assert.equal(p.$('.zdz-sheet-title').textContent, 'Already booked');
  assert.match(p.text(), /Already booked for Fri Nov 27, 2:15 to 4 PM, with RE\./);
  assert.equal(p.$('[data-zsch-book]'), null);
  assert.equal(p.$('[data-user]'), null);
});

test('a visit whose lead is no longer on the Schedule can only be cancelled, and that is said', async () => {
  const left = { ...HAVE, crew: [99, 3] };
  const p = await sheet({ token: '', booked: left }, { 'POST /book/7/cancel': { success: true, id: 7 } });
  assert.equal(p.$('.zdz-sheet-title').textContent, 'Already booked');
  assert.match(p.text(), /Already booked for Fri Nov 27, 2:15 to 4 PM\. Whoever it was booked for is no longer on the Schedule\. Cancel it, and book it again for somebody else\./);
  assert.equal(p.$('[data-zsch-book="go"]'), null, 'a form that could only be refused is not shown');
  await p.press('[data-zsch-book="cancel"]');
  await p.press('[data-zsch-book="cancel"]');
  assert.equal(p.last().path, '/book/7/cancel');
  assert.match(p.text(), /Visit cancelled\./);

  const other = await sheet({ token: '', booked: { ...left, can_move: false } });
  assert.match(other.text(), /no longer on the Schedule\. An administrator can cancel it, so that it can be booked again for somebody else\./);
  assert.equal(other.$('[data-zsch-book]'), null);
});

test('a visit under way that is opened to be moved is not told that its time has passed', async () => {
  const p = await sheet({ token: '', booked: { appt_id: 7, date: '2026-11-25', start: '08:00', end: '09:00', crew: [3], can_move: true } }, by({ 3: [day('2026-11-25'), day('2026-11-26')] }), AFTERNOON);
  assert.equal(says(p), '');
  await p.type('[data-time="start"]', '09:00');
  assert.equal(says(p), 'That time has passed. You can still book it.');
});

test('a visit that is gone, and a job that is not open to this person, get one sentence and Close', async () => {
  const gone = await sheet({ booked: null }, {}, {}, { ns: 'project', ref: PROJECT, appt: 7 });
  assert.match(gone.text(), /That visit is not there any more\. Close/);
  const shut = await sheet({}, { '/book/options*': { success: false, error: 'That is not available on your account.' } });
  assert.match(shut.text(), /That is not available on your account\. Close/);
  assert.equal(shut.$('[role="alert"]').textContent, 'That is not available on your account.');
  await shut.press('.zsch-bk-foot button');
  assert.equal(shut.win.ZSCHBook.isOpen(), false);
});

/* ── around the sheet ─────────────────────────────────────────── */

test('More options hands the job to the full editor; Privacy View has none', async () => {
  const p = await sheet();
  const more = p.$('[data-zdz-schedule-more]');
  assert.deepEqual([more.getAttribute('data-ns'), more.getAttribute('data-ref')], ['project', PROJECT]);
  await p.press(more);
  assert.equal(p.win.ZSCHBook.isOpen(), false, 'the sheet gets out of the way');

  const admin = { user_id: 8, name: 'Your administrator', initials: 'AD', me: false }, you = { user_id: 3, name: 'You', initials: 'ME', me: true };
  const pv = page({ data: { pv: '1', pvNonce: 'n', restUrl: '' }, routes: { 'POST zsch_pv_options': options({ people: [you, admin] }), 'POST zsch_pv_days': { success: true, days: DAYS } } }).run('kit', 'visits.js', 'book.js');
  pv.win.ZSCHBook.open({ ns: 'project', ref: PROJECT });
  await settle();
  assert.equal(pv.$('[data-zdz-schedule-more]'), null);
  assert.deepEqual(chips(pv), ['ME You Lead', 'AD Your administrator'], 'labels are kept whole');
});

test('an answer that comes after the sheet was closed changes nothing, but a booking is still told', async () => {
  let go;
  const p = await sheet({}, { 'POST /book': (a) => new Promise((r) => { go = () => r(booked(a)); }) });
  await p.press('[data-zsch-book="go"]');
  assert.match(p.text(), /Booking…/);
  p.win.ZSCHBook.close();
  go();
  await settle();
  assert.equal(p.told[0].name, 'zsch_booked');
  assert.equal(p.win.ZSCHBook.isOpen(), false);
});

test('without the kit there is no sheet, and the caller is told', () => {
  const p = page().run('visits.js', 'book.js');
  assert.equal(p.win.ZSCHBook.open({ ns: 'project', ref: PROJECT }), false);
  assert.equal(p.win.ZSCHBook.find(), false);
  assert.equal(page().run('kit', 'visits.js', 'book.js').win.ZSCHBook.open({ ns: 'project' }), false, 'nor for nothing in particular');
});

test('which job? finds one and books it in the same sheet', async () => {
  const p = page({ routes: {
    '/projects/search*': (a) => ({ success: true, available: true, results: /casey/.test(a.path) ? [{ id: PROJECT, code: 'P-1001', name: 'Casey Example', address: '12 Sample Street, Springfield', appointment_id: 7 }] : [] }),
    '/book/options*': options(), '/book/days*': { success: true, days: DAYS },
  } }).run('kit', 'visits.js', 'book.js');
  assert.equal(p.win.ZSCHBook.find(), true);
  await p.type('.zsch-bk-q', 'c');
  assert.equal(p.asked.length, 0, 'one letter is not a search');
  await p.type('.zsch-bk-q', 'nobody');
  assert.match(p.text(), /No jobs match that\./);
  await p.type('.zsch-bk-q', 'casey');
  assert.match(p.text(), /Casey Example P-1001 · 12 Sample Street, Springfield · already booked/);
  await p.press('[data-project="' + PROJECT + '"]');
  assert.equal(p.$$('.zdz-sheet').length, 1);
  assert.match(p.asked.filter((a) => /options/.test(a.path))[0].path, new RegExp('ref=' + PROJECT + '$'));
  assert.equal(p.$('.zdz-sheet-title').textContent, 'Book install');
});

test('text from the server is text', async () => {
  const p = await sheet({ place: { street: '<img src=x onerror=1>', city: '', address: '' }, people: [{ ...SAM, name: '<b>Sam</b>' }] });
  assert.equal(p.$('.zsch-bk img'), null);
  assert.equal(p.$('.zsch-bk b'), null);
  assert.match(p.text(), /<img src=x onerror=1>/);
});
