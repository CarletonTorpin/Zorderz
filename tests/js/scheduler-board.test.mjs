/*
 * The Schedule's week board (board.js) on a small page with the platform's real kit.
 *
 *   - One row a person; a visit is its times, its place and its kind; others' own time is gray and says nothing.
 *   - The week and today are the server's. The arrows, "This week" and, on a phone, days and a swipe move through it.
 *   - Moving, confirming and booking open the booking sheet with the right job; a Project opens by its id, which is text.
 *   - What nobody can say is not said: no list without an app that knows it, no buttons without the right to use them.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, settle } from './support/schedule-page.mjs';

const PROJECT = '01J8ZQ4T7M0000000000000001';
const QUOTE = '01J8ZQ4T7M0000000000000002';
const people = [
  { user_id: 3, name: 'Sam Example', initials: 'SE', color: '#112233', me: true },
  { user_id: 4, name: 'Riley Example', initials: 'RE', color: 'red;x', me: false },
];
const WEEK = [['2026-11-23', 'Mon Nov 23'], ['2026-11-24', 'Tue Nov 24'], ['2026-11-25', 'Wed Nov 25'], ['2026-11-26', 'Thu Nov 26'], ['2026-11-27', 'Fri Nov 27'], ['2026-11-28', 'Sat Nov 28'], ['2026-11-29', 'Sun Nov 29']].map(([date, label]) => ({ date, label }));
const visit = (over = {}) => ({ id: 7, owner_id: 3, crew: [3, 4], kind: 'install', title: '12 Sample Street, Springfield', project_id: PROJECT, project_code: 'P-1001', can_move: true, test: false, date: '2026-11-25', start: '14:00', end: '16:00', all_day: false, ...over });
const answer = (over = {}) => ({
  success: true, start: '2026-11-23', today: '2026-11-25', days: WEEK, people, visits: [visit()], busy: [{ user_id: 4, date: '2026-11-25', start: '09:00', end: '10:00', all_day: false }],
  hints: [], needs_day: null, can_book: true, can_search: true, can_book_others: true, read_only: false, ...over,
});

/** A page with the board on it, and a sheet that only remembers what it was asked. */
async function board(over = {}, { width = 1000, routes = {}, data = {}, globals = {}, sheet = true } = {}) {
  const opened = [];
  const p = page({ width, data, routes: { '/board*': answer(over), ...routes }, globals: { opened, ...(sheet ? { ZSCHBook: { open: (a) => { opened.push({ ...a }); return true; }, find: () => { opened.push('find'); return true; }, isOpen: () => false } } : {}), ...globals }, html: '<div id="host"></div>' });
  p.run('kit', 'visits.js', 'board.js');
  p.host = p.$('#host');
  p.host.width = width;
  p.board = p.win.ZSCHBoard.mount(p.host);
  p.opened = opened;
  await settle();
  return p;
}
const cell = (p, user, date) => p.text(p.$('[data-user="' + user + '"] [data-date="' + date + '"]'));

test('the week is one row a person, and says only what it may', async () => {
  const p = await board();
  assert.equal(p.asked[0].path, '/board?days=7', 'which week that is, the server says');
  assert.match(p.text(), /Nov 23 to 29/);
  assert.equal(cell(p, 3, '2026-11-25'), '2 to 4 PM 12 Sample Street, Springfield Install Move');
  assert.equal(cell(p, 4, '2026-11-25'), 'Busy 9 to 10 AM 2 to 4 PM 12 Sample Street, Springfield Install · with SE Move', 'in order, and a helper sees who leads');
  assert.equal(cell(p, 4, '2026-11-26'), '');
  assert.equal(p.$('[aria-current="date"]').textContent, 'Wed Nov 25');
  assert.equal(p.$$('.zsch-bd-dot')[0].style.vars['--zsch-bd-dot'], '#112233');
  assert.deepEqual(p.$$('.zsch-bd-dot')[1].style.vars, {}, 'anything but a color is not used as one');
  assert.equal(p.$('.zsch-bd-needs').hidden, true, 'nobody says what still needs a day, so neither does the page');
});

test('a day off, a whole day and a visit past midnight read as they are', async () => {
  const p = await board({ visits: [visit({ start: '22:00', end: '24:00', crew: [3] }), visit({ id: 8, start: '', end: '', all_day: true, date: '2026-11-26', crew: [3], kind: 'other', title: 'Training', project_id: null })],
    busy: [{ user_id: 3, date: '2026-11-24', start: '', end: '', all_day: true, off: true }, { user_id: 4, date: '2026-11-24', start: '', end: '', all_day: true }] });
  assert.match(cell(p, 3, '2026-11-25'), /^10 PM to midnight/);
  assert.equal(cell(p, 3, '2026-11-24'), 'Off');
  assert.equal(cell(p, 4, '2026-11-24'), 'Busy all day');
  assert.equal(cell(p, 3, '2026-11-26'), 'all day Training');
});

test('the arrows and This week move through the weeks', async () => {
  const p = await board();
  await p.press('[data-bd="next_week"]');
  assert.equal(p.last().path, '/board?days=7&start=2026-11-30');
  await p.press('[data-bd="prev_week"]');
  await p.press('[data-bd="prev_week"]');
  assert.equal(p.last().path, '/board?days=7&start=2026-11-16');
  await p.press('[data-bd="today"]');
  assert.equal(p.last().path, '/board?days=7');
});

test('a slow answer for a week already left is dropped', async () => {
  const waiting = {};
  const p = await board({}, { routes: { '/board?days=7&start=2026-11-30': () => new Promise((r) => { waiting.next = () => r(answer({ days: [{ date: '2026-11-30', label: 'Mon Nov 30' }], visits: [] })); }) } });
  p.$('[data-bd="next_week"]').click();
  await settle();
  await p.press('[data-bd="today"]');
  waiting.next();
  await settle();
  assert.match(p.text(), /Nov 23 to 29/);
});

test('taps go to the Project, the booking sheet or the calendar\'s editor', async () => {
  const went = [];
  const p = await board({ visits: [visit(), visit({ id: 8, project_id: null, project_code: null, date: '2026-11-26' }), visit({ id: 9, project_id: null, kind: 'other', title: 'Team meeting', date: '2026-11-27' })] },
    { globals: { openApp: (id, o) => went.push([id, { ...o }]), zschOpenAppointment: (id, day) => went.push([id, day]) } });
  await p.press('[data-visit="7"] [data-bd="open"]');
  assert.deepEqual(went.pop(), ['projects', { project_id: PROJECT }]);
  assert.deepEqual({ ...p.win.zjobOpenProject }, { id: PROJECT, at: '' });
  await p.press('[data-visit="7"] [data-bd="move"]');
  assert.deepEqual(p.opened.pop(), { ns: 'project', ref: PROJECT, appt: 7 });
  await p.press('[data-visit="8"] [data-bd="move"]');
  assert.deepEqual(p.opened.pop(), { ns: '', ref: '', appt: 8 }, 'a visit whose job nobody can name still moves');
  await p.press('[data-visit="9"] [data-bd="open"]');
  assert.deepEqual(went.pop(), [9, '2026-11-27']);
  assert.equal(p.$('[data-visit="9"] [data-bd="move"]'), null, 'an ordinary appointment is the editor\'s');
  await p.press('[data-bd="book"]');
  assert.equal(p.opened.pop(), 'find');
});

test('outside the app a Project opens by its link', async () => {
  const p = await board();
  await p.press('[data-visit="7"] [data-bd="open"]');
  assert.equal(p.win.location.href, 'https://app.example.com/?zprj=' + PROJECT);
});

test('a suggested day can be confirmed, or set aside by somebody who books for others', async () => {
  const hints = [{ project_id: QUOTE, code: 'P-1002', street: '34 Sample Street', city: 'Northtown', date: '2026-11-27', start: '10:00', end: '', assignee_user_id: 4, basis: 'From the invoice' },
    { project_id: PROJECT, code: 'P-1001', street: '', city: '', date: '2026-11-27', start: '', end: '', assignee_user_id: 0, basis: '' }];
  const p = await board({ visits: [], hints }, { routes: { ['POST /board/hint/' + QUOTE + '/dismiss']: { success: true } } });
  assert.equal(cell(p, 4, '2026-11-27'), 'Suggested 10 AM 34 Sample Street, Northtown From the invoice Confirm Not right');
  assert.match(p.text(), /Not assigned Suggested P-1001 Confirm Not right/);
  await p.press('[data-project="' + QUOTE + '"] [data-bd="confirm"]');
  assert.deepEqual(p.opened.pop(), { ns: 'project', ref: QUOTE, appt: 0 });
  await p.press('[data-project="' + QUOTE + '"] [data-bd="dismiss"]');
  assert.deepEqual([p.last().path, p.last().body], ['/board/hint/' + QUOTE + '/dismiss', { date: '2026-11-27' }]);
  assert.equal(cell(p, 4, '2026-11-27'), '');

  const own = await board({ visits: [], hints, can_book_others: false });
  assert.ok(own.$('[data-bd="confirm"]'));
  assert.equal(own.$('[data-bd="dismiss"]'), null);
});

test('a visit of somebody who has no Schedule any more is on a row of its own, which says so', async () => {
  const gone = { user_id: 9, name: 'Casey Exampleton', initials: 'CE', color: '', me: false, former: true };
  const over = { people: [...people, gone], visits: [visit({ owner_id: 9, crew: [9, 3] })], busy: [],
    hints: [{ project_id: QUOTE, code: 'P-1002', street: '34 Sample Street', city: '', date: '2026-11-26', start: '', end: '', assignee_user_id: 9, basis: '' }] };
  const p = await board(over);
  assert.equal(p.text(p.$('[data-user="9"] th')), 'CE Casey Exampleton No longer on the Schedule', 'the whole name');
  assert.match(cell(p, 9, '2026-11-25'), /12 Sample Street/);
  assert.equal(cell(p, 9, '2026-11-26'), '', 'nothing is suggested for them');
  assert.match(p.text(), /Not assigned Suggested 34 Sample Street/);
  assert.match(cell(p, 3, '2026-11-25'), /with CE/, 'whoever helps on it sees whose it was');

  const phone = await board(over, { width: 390 });
  assert.match(phone.text(phone.$('[data-user="9"]')), /No longer on the Schedule 2 to 4 PM/);
  await phone.press('[data-day="2026-11-26"]');
  assert.equal(phone.$('[data-user="9"]') === null, true, 'on a phone only on the day of the visit');
  assert.match(phone.text(), /Not assigned Suggested/);
});

test('"Needs a day" lists what the Projects app says, with the right words to book it', async () => {
  const p = await board({ needs_day: [
    { project_id: PROJECT, code: 'P-1001', street: '12 Sample Street', city: 'Springfield', kind_label: 'Panels', sold_on: '2026-11-02', sold_label: 'Mon Nov 2', stage: 'install' },
    { project_id: QUOTE, code: 'P-1002', street: '', city: '', kind_label: '', sold_on: '', sold_label: '', stage: 'visit' }] });
  assert.match(p.text(), /Needs a day \(2\) 12 Sample Street, Springfield P-1001 · Panels · sold Mon Nov 2 Book install P-1002 Book a visit/);
  await p.press('[data-project="' + QUOTE + '"] [data-bd="book"]');
  assert.deepEqual(p.opened.pop(), { ns: 'project', ref: QUOTE, appt: 0 });
});

test('the shared device and a page without the sheet get no buttons that book', async () => {
  const kiosk = await board({ can_book: false, can_search: false, can_book_others: false, read_only: true, visits: [visit({ can_move: false })] }, { sheet: false, globals: { zschOpenAppointment: () => { throw new Error('not for a shared device'); } } });
  assert.equal(kiosk.$('[data-bd="book"]').hidden, true);
  assert.equal(kiosk.$('[data-bd="move"]'), null);
  const plain = await board({ hints: [{ project_id: QUOTE, date: '2026-11-27', start: '', end: '', assignee_user_id: 3 }], can_book_others: false }, { sheet: false });
  assert.equal(plain.$('[data-bd="confirm"]'), null);
  assert.equal(plain.$('[data-bd="move"]'), null);
  const none = await board({ can_search: false });
  assert.equal(none.$('[data-bd="book"]').hidden, true, 'no Projects app: no job to find');
});

test('an account in Privacy View sees its labels whole, its test visits marked, and hides nothing for others', async () => {
  const p = await board({ people: [{ user_id: 3, name: 'You', initials: 'ME', me: true }, { user_id: 4, name: 'Staff-x4', initials: '··', me: false }], can_search: false, pv: true,
    visits: [visit({ test: true }), visit({ id: 8, title: 'P-1002', can_move: false, project_id: QUOTE, date: '2026-11-26' })],
    hints: [{ project_id: PROJECT, street: '12 Sample Street', city: '', date: '2026-11-27', start: '', end: '', assignee_user_id: 3, basis: '' }] }, { data: { pv: '1', pvNonce: 'n', restUrl: '' }, routes: { 'POST zsch_pv_board': null } });
  p.routes['POST zsch_pv_board'] = answer({ people: [{ user_id: 3, name: 'You', initials: 'ME', me: true }, { user_id: 4, name: 'Staff-x4', initials: '··', me: false }], can_search: false, pv: true,
    visits: [visit({ test: true }), visit({ id: 8, title: 'P-1002', can_move: false, project_id: QUOTE, date: '2026-11-26' })],
    hints: [{ project_id: PROJECT, street: '12 Sample Street', city: '', date: '2026-11-27', start: '', end: '', assignee_user_id: 3, basis: '' }] });
  await p.board.refresh();
  await settle();
  assert.equal(p.last().action, 'zsch_pv_board');
  assert.match(p.text(), /ME You /);
  assert.equal(cell(p, 3, '2026-11-25'), '2 to 4 PM 12 Sample Street, Springfield Test · Install Move');
  assert.equal(p.$('[data-bd="dismiss"]'), null, 'it cannot set a day aside for everyone');
  assert.ok(p.$('[data-bd="confirm"]'));
});

test('a week that cannot be read says why and keeps the last one', async () => {
  let ok = true;
  const p = await board({}, { routes: { '/board*': () => (ok ? answer() : { success: false, error: 'Not available.' }) } });
  ok = false;
  await p.board.refresh();
  await settle();
  assert.match(p.text(), /Not available\./);
  assert.match(cell(p, 3, '2026-11-25'), /12 Sample Street/);
});

test('a booking anywhere on the page reads the week again; mounting twice does too, and draws one board', async () => {
  const p = await board();
  p.win.ZSCHVisits.tell('zsch_booked', {});
  await settle();
  assert.equal(p.asked.length, 2);
  assert.equal(p.win.ZSCHBoard.mount(p.host), p.board);
  await settle();
  assert.equal(p.asked.length, 3);
  assert.equal(p.$$('.zsch-bd').length, 1);
});

/* ── a phone ──────────────────────────────────────────────────── */

test('a phone shows today first, then the day that is tapped, stepped to or swiped to', async () => {
  const p = await board({}, { width: 390 });
  assert.equal(p.$('.zsch-bd-table'), null);
  assert.equal(p.$('.zsch-bd-dayname').textContent, 'Wed Nov 25');
  assert.match(p.text(p.$('[data-user="3"]')), /^SE Sam \(you\) 2 to 4 PM/);
  await p.press('[data-day="2026-11-26"]');
  assert.equal(p.text(p.$('[data-user="3"]')), 'SE Sam (you) Free');
  assert.equal(p.$('[data-day="2026-11-26"]').getAttribute('aria-pressed'), 'true');
  await p.press('[data-bd="next_day"]');
  assert.equal(p.$('.zsch-bd-dayname').textContent, 'Fri Nov 27');

  const swipe = async (dx, dy) => {
    const list = p.$('.zsch-bd-list');
    await p.fire('touchstart', { touches: [{ clientX: 200, clientY: 300 }] }, list);
    await p.fire('touchend', { changedTouches: [{ clientX: 200 + dx, clientY: 300 + dy }] }, list);
  };
  await swipe(-120, 10);
  assert.equal(p.$('.zsch-bd-dayname').textContent, 'Sat Nov 28');
  await swipe(-120, 200);
  assert.equal(p.$('.zsch-bd-dayname').textContent, 'Sat Nov 28', 'a scroll is not a swipe');
  await swipe(120, 0);
  assert.equal(p.$('.zsch-bd-dayname').textContent, 'Fri Nov 27');
  assert.equal(p.asked.length, 1, 'all of it from one answer');
});

test('stepping past the ends of a phone\'s week goes on into the next one', async () => {
  const other = (from, label) => answer({ start: from, days: WEEK.map((d, i) => ({ date: from.slice(0, 8) + String(+from.slice(8) + i).padStart(2, '0'), label: label + i })), visits: [] });
  const p = await board({}, { width: 390, routes: { '/board?days=7&start=2026-11-16': other('2026-11-16', 'Day '), '/board?days=7&start=2026-12-07': other('2026-12-07', 'Next ') } });
  await p.press('[data-day="2026-11-23"]');
  await p.press('[data-bd="prev_day"]');
  assert.equal(p.$('.zsch-bd-dayname').textContent, 'Day 6', 'back from Monday is the Sunday before');
  await p.press('[data-bd="next_day"]');
  assert.equal(p.last().path, '/board?days=7&start=2026-11-23');
  assert.equal(p.$('.zsch-bd-dayname').textContent, 'Mon Nov 23');
});

test('turning the phone draws the other way, without asking again', async () => {
  const p = await board({}, { width: 390 });
  p.host.width = 900;
  await p.resize(900);
  assert.ok(p.$('.zsch-bd-table'));
  assert.equal(p.asked.length, 1);
});

test('text from the server is text', async () => {
  const p = await board({ visits: [visit({ title: '<img src=x onerror=1>' })], people: [{ ...people[0], name: '<i>Sam</i>' }] });
  assert.equal(p.$('#host img'), null);
  assert.equal(p.$('#host i'), null);
});
