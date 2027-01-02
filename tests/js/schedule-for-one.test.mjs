/*
 * The Schedule of somebody who works alone (widget.js, board.js, and days-off.js, with the HTML its server writes for them): a place
 * on the calendar is for a visit, a press on a visit opens its job, time of their own asks for no more than the time, Month is a
 * plain month, and days off are picked, not painted. A team has none of it (scheduler-calendar.test.mjs, scheduler-board.test.mjs).
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, settle, fromPhp } from './support/schedule-page.mjs';

const ONE = fromPhp('widget-one');
const people = [{ user_id: 3, name: 'Jo Example', initials: 'JE', color: '', me: true }];
const VISIT = { id: 9, owner_id: 3, crew: [3], kind: 'other', title: 'Fix the gate - Pat Example', project_id: null, project_code: null, job_id: 7, can_move: true, test: false, date: '2026-11-25', start: '14:00', end: '15:00', all_day: false };
const OWN = { ...VISIT, id: 10, job_id: 0, title: 'Dentist', start: '16:00', end: '17:00' };
const BOARD = { success: true, start: '2026-11-23', today: '2026-11-25', days: [['2026-11-25', 'Wed Nov 25'], ['2026-11-26', 'Thu Nov 26']].map(([date, label]) => ({ date, label })), people, visits: [VISIT, OWN], busy: [], hints: [], needs_day: null, can_book: true, can_search: true, can_book_others: true, read_only: false };
const event = (o) => ({ id: 9, title: 'Fix the gate - Pat Example', scope: 'shared', owner_user_id: 3, owner_name: 'Jo Example', start_utc: '2026-11-25T19:00:00Z', end_utc: '2026-11-25T20:00:00Z', is_all_day: false, busy_status: 'busy', location: '', body: '', attendees: [], rrule: '', ...o });
const OFF = { id: 4, owner_user_id: 3, kind: 'busy', start_utc: '2026-12-01T05:00:00Z', end_utc: '2026-12-04T04:59:59Z', is_all_day: true };

async function schedule({ now, routes = {}, width = 390 } = {}) {
  const opened = [], booked = [];
  const p = page({
    now, width, html: ONE.html, data: ONE.page.zschVisits,
    globals: { zschData: ONE.page.zschData, ZJOBBook: {}, opened, openApp: (id, o) => opened.push([id, JSON.stringify(o)]) },
    routes: { '/board*': BOARD, '/team': { success: true, members: [{ user_id: 3, name: 'Jo Example', color: '#112233' }] }, '/events*': { success: true, events: [event(), event({ id: 10, job_id: 0, title: 'Dentist', start_utc: '2026-11-25T21:00:00Z', end_utc: '2026-11-25T22:00:00Z' })].map((e) => (e.id === 9 ? { ...e, job_id: 7 } : e)) }, '/availability*': { success: true, availability: [OFF] }, ...routes },
  });
  p.win.document.addEventListener('zjob_book', (e) => booked.push({ ...e.detail }));
  p.$('#zsch-widget').box = { top: 10, bottom: 700, height: 690 };
  p.$('#zsch-board').width = width;
  p.run('kit', 'visits.js', 'board.js', 'widget.js', 'days-off.js');
  await settle(30);
  return Object.assign(p, { opened, booked });
}
const tab = (p, view) => p.press('.zsch-w-tab[data-view="' + view + '"]');
const sent = (p, method, path) => p.asked.filter((a) => a.method === method && String(a.path).startsWith(path));

test('one button books, on the day that is looked at; a place on the calendar is for a visit too', async () => {
  const p = await schedule();
  assert.equal(p.$('#zsch-add').textContent, '+ Book');
  assert.doesNotMatch(p.text(p.$('#zsch-board')), /Jo Example|\+ Book/, 'no name over each day, and no second button');
  await p.press('#zsch-board [data-day="2026-11-26"]');
  await p.press('#zsch-add');
  assert.deepEqual(p.booked.map((b) => b.day), ['2026-11-26']);
  assert.equal(p.$('#zsch-modal').hidden, true);
});

test('a press on a visit opens its job, in the Week and in the Month; something of their own opens as what it is', async () => {
  const p = await schedule();
  await p.press('[data-visit="9"] .zsch-bd-face');
  assert.deepEqual(p.opened, [['jobs', '{"job":7}']]);
  await p.press('[data-visit="10"] .zsch-bd-face');
  await settle(20);
  assert.equal(p.$('#zsch-modal').hidden, false);
  assert.equal(p.$('#zsch-modal-title').textContent, 'Change this time');
  await p.press('#zsch-cancel');
  await tab(p, 'month');
  await p.press('.zsch-w-cell[data-date="2026-11-25"]');
  const rows = p.$$('#zsch-day-modal .zsch-w-dayrow');
  assert.equal(rows.length, 2);
  assert.doesNotMatch(p.text(p.$('#zsch-day-modal')), /Team|Mine|Jo Example/, 'whose it is says nothing');
  await p.press('#zsch-day-modal .zsch-w-dayrow');
  assert.deepEqual(p.opened[1], ['jobs', '{"job":7}']);
});

test('time of their own asks for a time and nothing that is an office\'s; what it is need not be said', async () => {
  const p = await schedule({ routes: { 'POST /events': { success: true, event: { id: 11 } } } });
  await p.fire('zdz_app_launch', { detail: { appId: 'scheduler', options: { own: '2026-11-27' } } });
  await new Promise((r) => setTimeout(r, 80));
  await settle(10);
  assert.equal(p.$('#zsch-modal-title').textContent, 'Block time for yourself');
  assert.ok(p.$('#zsch-modal').classList.contains('is-one'));
  const office = p.$$('#zsch-modal .zsch-w-office').map((n) => p.text(n)).join(' ');
  for (const w of ['Calendar', 'Show as', 'People', 'Invite']) { assert.match(office, new RegExp(w)); }
  await p.press('#zsch-save');
  await settle(20);
  const [made] = sent(p, 'POST', '/events');
  assert.deepEqual([made.body.title, made.body.start_local.slice(0, 10)], ['Busy', '2026-11-27']);
});

test('Month is a plain month: today\'s, also where its first week is mostly the month before', async () => {
  const p = await schedule({ now: '2027-01-01T18:00:00Z' });
  await tab(p, 'month');
  assert.equal(p.$('#zsch-period').textContent, 'January 2027');
  assert.equal(p.$('#zsch-casc').hidden, true);
  assert.equal(p.$$('#zsch-grid .zsch-w-cell').length, 42);
  assert.ok(p.$('#zsch-filters').classList.contains('is-one'), 'nobody else\'s calendar to choose');
});

test('days off: the button says which days it takes, and they stand in the list and in the Month', async () => {
  let kept = [];
  const p = await schedule({ routes: { '/availability*': () => ({ success: true, availability: kept }), 'POST /availability': (a) => { kept = [{ ...OFF, id: 5, start_utc: '2026-11-27T05:00:00Z', end_utc: '2026-11-29T04:59:59Z' }]; return { success: true, id: 5 }; }, '/events*': { success: true, events: [event({ start_utc: '2026-11-27T19:00:00Z', end_utc: '2026-11-27T20:00:00Z', job_id: 7 })] }, 'DELETE /availability/5': () => { kept = []; return { success: true }; } } });
  await tab(p, 'availability');
  const box = p.$('#zsch-days-off'), dates = () => box.querySelectorAll('input[type="date"]');
  assert.match(p.text(box), /Take Thu Nov 26 off.*None yet\./);
  const say = async (i, v) => { dates()[i].value = v; dates()[i].dispatchEvent(new p.win.Event('change')); await settle(2); };
  await say(0, '2026-11-27');
  assert.match(p.text(box), /Take Fri Nov 27 off/, 'the last day goes along with the first');
  await say(1, '2026-11-28');
  assert.match(p.text(box), /Take Fri Nov 27 to Sat Nov 28 off/);
  await p.press('.zsch-off-go');
  await settle(20);
  const [post] = sent(p, 'POST', '/availability');
  assert.deepEqual([post.body.kind, post.body.start_local, post.body.end_local, post.body.is_all_day], ['busy', '2026-11-27', '2026-11-28', true]);
  assert.match(p.text(box), /You are off: Fri Nov 27 to Sat Nov 28\. Booked on those days already: Fix the gate - Pat Example on Fri Nov 27\./, 'a visit that stands there is said');
  await tab(p, 'month');
  await settle(20);
  assert.deepEqual(p.$$('.zsch-w-cell.is-off').map((c) => c.dataset.date), ['2026-11-27', '2026-11-28']);
  await tab(p, 'availability');
  await settle(20);
  await p.press('.zsch-off-row button');
  await settle(20);
  assert.match(p.text(box), /None yet\./);
  assert.equal(sent(p, 'DELETE', '/availability/5').length, 1);
});

test('a span that runs backwards cannot be taken, and a refusal is said', async () => {
  const p = await schedule({ routes: { '/availability*': { success: true, availability: [] }, 'POST /availability': { success: false, error: 'That time could not be saved. Try again in a minute.' } } });
  await tab(p, 'availability');
  const box = p.$('#zsch-days-off'), [first, last] = box.querySelectorAll('input[type="date"]');
  last.value = '2026-11-25'; last.dispatchEvent(new p.win.Event('change'));
  assert.ok(p.$('.zsch-off-go').disabled);
  last.value = first.value; last.dispatchEvent(new p.win.Event('change'));
  await p.press('.zsch-off-go');
  await settle(20);
  assert.match(p.text(box), /could not be saved/);
  assert.ok(!p.$('.zsch-off-go').disabled, 'and it can be pressed again');
});
