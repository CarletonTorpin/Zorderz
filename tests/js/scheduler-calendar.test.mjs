/*
 * The Schedule itself (widget.js) with the HTML its server writes, the week board, and the launch button.
 *
 *   - It opens on the Week, read once; Month and Days off are one tap away; without the board's file it opens on the Month.
 *   - "More options" fills the calendar's editor from the job: the saved appointment carries the job's token and goes on
 *     the calendar the form names, and a refused save loses neither.
 *   - A launch button opens the booking sheet; every way it can fail is said in words.
 *   - Time somebody is busy has nothing to open.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, settle, fromPhp } from './support/schedule-page.mjs';

const PROJECT = '01J8ZQ4T7M0000000000000001';
const WIDGET = fromPhp('widget');
const people = [{ user_id: 3, name: 'Sam Example', initials: 'SE', color: '', me: true }];
const BOARD = { success: true, start: '2026-11-23', today: '2026-11-25', days: [{ date: '2026-11-25', label: 'Wed Nov 25' }], people, visits: [], busy: [], hints: [], needs_day: null, can_book: true, can_search: false, can_book_others: false, read_only: false };
const EVENT = { id: 9, title: 'Team meeting', scope: 'shared', owner_user_id: 4, owner_name: 'Riley Example', start_utc: '2026-11-25T15:00:00Z', end_utc: '2026-11-25T16:00:00Z', is_all_day: false, busy_status: 'busy', location: '', body: '', attendees: [], rrule: '' };
const BUNDLE = {
  ok: true, token: 'a'.repeat(32), facts: [{ label: 'code', value: 'P-1001' }, { label: 'status', value: 'open' }],
  prefill: { title: 'Casey Example', location: '12 Sample Street, Springfield', body: 'Two shelves', owner_id: 4, duration_min: 90, attendees: ['casey@example.com'], kind: 'install', participant_user_ids: [] },
  suggest: [{ start_local: '2026-11-27 09:00', end_local: '2026-11-27 10:30' }, { start_local: '2026-11-30 13:00', end_local: '2026-11-30 14:30' }],
};

async function schedule({ now, files = ['kit', 'visits.js', 'book.js', 'schedule-button.js', 'board.js', 'widget.js'], routes = {}, data = {}, extra = '', visits = {}, globals = {} } = {}) {
  const p = page({
    now, html: WIDGET.html + extra, data: { ...WIDGET.page.zschVisits, ...visits },
    globals: { zschData: { ...WIDGET.page.zschData, ...data }, ...globals },
    routes: { '/board*': BOARD, '/team': { success: true, members: [{ user_id: 3, name: 'Sam Example', color: '#112233' }, { user_id: 4, name: 'Riley Example', color: '#445566' }] }, '/events*': { success: true, events: [EVENT] }, '/availability*': { success: true, availability: [] }, ...routes },
  });
  p.$('#zsch-widget').box = { top: 10, bottom: 700, height: 690 };
  p.run(...files);
  await settle(30);
  return p;
}
const asks = (p, what) => p.asked.filter((a) => String(a.path || a.action).startsWith(what));
const tab = (p, view) => p.press('.zsch-w-tab[data-view="' + view + '"]');

test('it opens on the Week, read once, with the Month and Days off beside it', async () => {
  const p = await schedule();
  assert.deepEqual(p.$$('.zsch-w-tab').map((t) => t.textContent), ['Week', 'Month', 'Days off']);
  assert.ok(p.$('#zsch-board .zsch-bd-table'));
  assert.equal(asks(p, '/board').length, 1);
  assert.equal(asks(p, '/events').length, 0);
  assert.equal(p.$('.zsch-w-nav').style.display, 'none', 'the week has its own arrows');
  assert.equal(p.$('.zsch-w-tab[data-view="board"]').getAttribute('aria-selected'), 'true');
  await p.fire('zdz_widgets_rendered');
  assert.equal(asks(p, '/board').length, 1, 'the app saying the page is ready does not read it twice');

  await tab(p, 'month');
  assert.equal(p.$('#zsch-pane-board').hidden, true);
  assert.equal(p.$('.zsch-w-nav').style.display, '');
  assert.equal(asks(p, '/events').length, 1);
  await tab(p, 'availability');
  assert.equal(p.$('#zsch-pane-availability').hidden, false);
  await tab(p, 'board');
  assert.equal(asks(p, '/board').length, 2, 'coming back reads the week again');
});

test('the Month begins on the business\'s first day of the week', async () => {
  const heads = async (weekStart) => {
    const p = await schedule({ data: { weekStart, viewsV2: '' } });
    await tab(p, 'month');
    return p.$$('#zsch-grid-head .zsch-w-doh').map((d) => d.textContent).join(' ');
  };
  assert.equal(await heads('0'), 'Sun Mon Tue Wed Thu Fri Sat');
  assert.equal(await heads('1'), 'Mon Tue Wed Thu Fri Sat Sun');
  assert.equal(await heads('6'), 'Sat Sun Mon Tue Wed Thu Fri');
});

test('the bars of the month are numbered at each week and at the 1st, and never twice on one spot', async () => {
  const numbers = async (now) => {
    const p = await schedule({ now, data: { weekStart: '0' } });
    await tab(p, 'month');
    return p.$$('.zsch-cs-wk').map((w) => [...w.querySelectorAll('.zsch-cs-num')].map((n) => n.textContent).join(' and '));
  };
  assert.deepEqual(await numbers('2026-12-10T15:00:00Z'), ['1', '6', '13', '20', '27 and 1', '3'], 'November\'s 29th stands beside the 1st');
  assert.deepEqual(await numbers('2026-11-10T15:00:00Z'), ['1', '8', '15', '22', '29', '6'], 'and so does December\'s 1st beside the 29th');
});

test('a page kept from before the week had a file opens on the Month', async () => {
  const p = await schedule({ files: ['kit', 'widget.js'] });
  assert.equal(p.$('#zsch-pane-month').hidden, false);
  assert.ok(asks(p, '/events').length >= 1);
});

test('time somebody is busy has nothing to open', async () => {
  const p = await schedule({ routes: { '/events*': { success: true, events: [{ ...EVENT, title: 'Busy', busy_only: true }] } }, data: { viewsV2: '' } });
  await tab(p, 'month');
  const chip = p.$('.zsch-w-evt');
  assert.match(chip.textContent, /Riley: Busy/);
  assert.equal(chip.disabled, true);
  assert.equal(p.$('#zsch-modal').hidden, true);
});

test('More options fills the editor from the job, and the save says what it is for', async () => {
  let n = 0;
  const p = await schedule({
    extra: `<button id="more" data-zdz-schedule-more data-ns="project" data-ref="${PROJECT}">More options</button>`,
    routes: { 'POST /intake': BUNDLE, 'POST /events': () => (n++ ? { success: true, id: 12 } : { success: false, error: 'The end is not after the start.' }) },
  });
  await p.press('#more');
  assert.deepEqual(asks(p, '/intake')[0].body, { ns: 'project', ref_id: PROJECT });
  assert.equal(p.$('#zsch-modal').hidden, false);
  assert.equal(p.$('#zsch-f-title').value, 'Casey Example');
  assert.equal(p.$('#zsch-f-location').value, '12 Sample Street, Springfield');
  assert.equal(p.$('#zsch-f-scope').value, 'shared');
  assert.deepEqual([p.$('#zsch-f-start').value, p.$('#zsch-f-end').value], ['2026-11-27T09:00', '2026-11-27T10:30'], 'the first free time');
  assert.equal(p.$('#zsch-from-line').textContent, 'Filled in from P-1001. It goes on Riley Example\'s calendar. Free times:');
  assert.deepEqual(p.$$('.zsch-w-slot').map((s) => s.textContent), ['Fri Nov 27, 9 to 10:30 AM', 'Mon Nov 30, 1 to 2:30 PM']);
  await p.press(p.$$('.zsch-w-slot')[1]);
  assert.equal(p.$('#zsch-f-start').value, '2026-11-30T13:00');

  await p.press('#zsch-save');
  assert.equal(p.$('#zsch-modal').hidden, false, 'refused: the form stays');
  await p.press('#zsch-save');
  const [a, b] = asks(p, '/events').filter((x) => x.method === 'POST').map((x) => x.body);
  assert.deepEqual([a.intake_token, a.owner_id, a.calendar_scope, a.start_local], [BUNDLE.token, 4, 'shared', '2026-11-30 13:00:00']);
  assert.deepEqual([b.intake_token, b.client_request_id], [a.intake_token, a.client_request_id]);
  assert.equal(p.$('#zsch-modal').hidden, true);

  await p.press('#zsch-add');
  assert.equal(p.$('#zsch-from').hidden, true);
  p.$('#zsch-f-title').value = 'Dentist';
  await p.press('#zsch-save');
  const c = asks(p, '/events').filter((x) => x.method === 'POST').pop().body;
  assert.equal('intake_token' in c || 'owner_id' in c, false, 'the next appointment is nobody\'s job');
});

test('a private appointment is never put on a colleague\'s calendar', async () => {
  const p = await schedule({ routes: { 'POST /events': { success: true, id: 12 } } });
  assert.equal(p.win.zschOpenEditor(BUNDLE), true);
  p.$('#zsch-f-scope').value = 'personal';
  await p.press('#zsch-save');
  const made = asks(p, '/events').filter((x) => x.method === 'POST').pop().body;
  assert.deepEqual([made.calendar_scope, 'owner_id' in made, made.intake_token], ['personal', false, BUNDLE.token]);
});

test('a day the job names is used before a free time, and a missing end is worked out', async () => {
  const p = await schedule();
  p.win.zschOpenEditor({ ...BUNDLE, prefill: { ...BUNDLE.prefill, start_local: '2026-12-01 08:00:00', end_local: '' } });
  assert.deepEqual([p.$('#zsch-f-start').value, p.$('#zsch-f-end').value], ['2026-12-01T08:00', '2026-12-01T09:30']);
  p.win.zschOpenEditor({ ok: true, token: 't', prefill: {}, facts: [], suggest: [] });
  assert.equal(p.$('#zsch-from-line').textContent, 'Filled in from the job.');
  assert.match(p.$('#zsch-f-start').value, /^2026-11-25T/);
});

test('the Schedule is brought up first when another app\'s page is in front', async () => {
  const went = [];
  const p = await schedule({ globals: { openApp: (id) => went.push(id) } });
  p.win.zschOpenEditor(BUNDLE);
  assert.deepEqual(went, []);
  p.$('#zsch-widget').box = { top: -9000, bottom: -8000, height: 1000 };
  p.win.zschOpenEditor(BUNDLE);
  assert.deepEqual(went, ['scheduler']);
});

test('the board opens an ordinary appointment in the editor', async () => {
  const p = await schedule({ routes: { '/board*': { ...BOARD, visits: [{ id: 9, owner_id: 3, crew: [3], kind: 'other', title: 'Team meeting', project_id: null, can_move: true, test: false, date: '2026-11-25', start: '10:00', end: '11:00', all_day: false }] } } });
  await p.press('[data-visit="9"] [data-bd="open"]');
  assert.equal(p.last().path, '/events?start=2026-11-25&end=2026-11-25&scope=all');
  assert.equal(p.$('#zsch-modal').hidden, false);
  assert.equal(p.$('#zsch-f-title').value, 'Team meeting');
  await p.press('#zsch-cancel');
  p.win.zschOpenAppointment(77, '2026-11-25');
  await settle();
  assert.equal(p.$('#zsch-modal').hidden, true);
  assert.match(p.text(p.$('#zsch-toast')), /That appointment is not there any more\./);
});

test('a visit booked elsewhere: the Week listens for itself, the Month reads its days again', async () => {
  const p = await schedule();
  p.win.ZSCHVisits.tell('zsch_booked', {});
  await settle();
  assert.equal(asks(p, '/board').length, 2);
  await tab(p, 'month');
  const before = asks(p, '/events').length;
  p.win.ZSCHVisits.tell('zsch_booked', {});
  await settle();
  assert.equal(asks(p, '/events').length, before + 1);
});

test('the names under the Month are the people with something on it, however many work there', async () => {
  const team = Array.from({ length: 12 }, (_, i) => ({ user_id: i + 1, name: `Person${i + 1} Example`, color: '#112233' }));
  const p = await schedule({ routes: { '/team': { success: true, members: team }, '/events*': { success: true, events: [{ ...EVENT, owner_user_id: 11 }, { ...EVENT, id: 10, owner_user_id: '2' }, { ...EVENT, id: 11, owner_user_id: 3, scope: 'personal' }] } } });
  await tab(p, 'month');
  assert.deepEqual(p.$$('.zsch-w-legchip').map((c) => c.textContent), ['Person2', 'Person11']);
});

test('an appointment that ends at midnight is on its own day only', async () => {
  const late = { ...EVENT, start_utc: '2026-11-26T02:00:00Z', end_utc: '2026-11-26T06:00:00Z' };
  const p = await schedule({ data: { tz: 'America/Chicago' }, routes: { '/events*': { success: true, events: [late] } } });
  await tab(p, 'month');
  const label = (day) => p.$$('.zsch-cw-day').map((b) => b.getAttribute('aria-label')).find((l) => l.includes(day));
  assert.match(label('November 25'), /1 event$/);
  assert.match(label('November 26'), /no events$/);
});

/* ── the two time fields ──────────────────────────────────────── */

const times = (p) => [p.$('#zsch-f-start').value, p.$('#zsch-f-end').value];
const tick = (p, on) => { p.$('#zsch-f-allday').checked = on; return p.fire('change', {}, p.$('#zsch-f-allday')); };

test('a visit opened and saved on a phone in another time zone stays where it is', async () => {
  const zone = process.env.TZ;
  try {
    for (const [phone, business] of [['America/Denver', 'America/Chicago'], ['Asia/Tokyo', 'America/Chicago'], ['America/Chicago', '+05:30'], ['America/Chicago', '-03:00']]) {
      process.env.TZ = phone;
      const p = await schedule({ data: { tz: business }, routes: { 'PATCH /events/9': { success: true, id: 9 } } });
      p.win.zschOpenAppointment(9, '2026-11-25');
      await settle();
      const here = { 'America/Chicago': ['2026-11-25T09:00', '2026-11-25T10:00'], '+05:30': ['2026-11-25T20:30', '2026-11-25T21:30'], '-03:00': ['2026-11-25T12:00', '2026-11-25T13:00'] }[business];
      assert.deepEqual(times(p), here, `the business's own hours (${phone}, ${business})`);
      await p.type('#zsch-f-start', here[0].replace(/:00$/, ':15'));
      await p.type('#zsch-f-start', here[0]);
      p.$('#zsch-f-allday').checked = true;       // changed, so that the hours are sent
      await p.press('#zsch-save');
      const sent = asks(p, '/events/9').pop().body;
      assert.deepEqual([sent.start_local, sent.end_local, sent.time_zone], [here[0].replace('T', ' ') + ':00', here[1].replace('T', ' ') + ':00', business]);
      await tab(p, 'month');
      assert.match(p.text(p.$('#zsch-pane-month')), /25/);
    }
  } finally { if (zone === undefined) { delete process.env.TZ; } else { process.env.TZ = zone; } }
});

test('All day keeps the days, and taking it off brings the hours back', async () => {
  const p = await schedule({ routes: { 'POST /events': { success: true, id: 12 } } });
  await p.press('#zsch-add');
  p.$('#zsch-f-title').value = 'Stock count';
  await p.type('#zsch-f-start', '2026-12-31T07:30');
  await tick(p, true);
  assert.deepEqual(times(p), ['2026-12-31', '2026-12-31']);
  await tick(p, false);
  assert.deepEqual(times(p), ['2026-12-31T07:30', '2026-12-31T08:30']);
  await tick(p, true);
  await p.press('#zsch-save');
  await p.press('#zsch-add');
  assert.ok(times(p).every((v) => /T\d\d:\d\d$/.test(v)), 'the next one opens with its hours');
});

test('an all-day appointment opens with its days', async () => {
  const day = { ...EVENT, is_all_day: true, start_utc: '2026-11-25T06:00:00Z', end_utc: '2026-11-27T05:59:59Z' };
  const p = await schedule({ data: { tz: 'America/Chicago' }, routes: { '/events*': { success: true, events: [day] } } });
  p.win.zschOpenAppointment(9, '2026-11-25');
  await settle();
  assert.deepEqual(times(p), ['2026-11-25', '2026-11-26']);
});

test('"+ New" begins at the next half-hour once nine has gone by, and at nine on any other day', async () => {
  const at = async (now, press = (p) => p.press('#zsch-add')) => {
    const p = await schedule({ now, data: { viewsV2: '' } });
    await press(p);
    return [p.$('#zsch-f-start').value, p.$('#zsch-f-end').value];
  };
  const add = async (p) => { await p.press('#zsch-day-add'); };
  assert.deepEqual(await at('2026-11-25T19:10:00Z'), ['2026-11-25T14:30', '2026-11-25T15:30'], 'ten past two on the business\'s clock');
  assert.deepEqual(await at('2026-11-25T12:10:00Z'), ['2026-11-25T09:00', '2026-11-25T10:00'], 'early in the morning');
  assert.deepEqual(await at('2026-11-26T04:50:00Z'), ['2026-11-25T09:00', '2026-11-25T10:00'], 'no half-hour is left of the day');
  const day = (sel) => async (p) => { await tab(p, 'month'); await p.press(sel); if (!p.$('#zsch-day-modal').hidden) { await add(p); } };
  assert.deepEqual(await at('2026-11-25T19:10:00Z', day('.zsch-w-cell.is-today')), ['2026-11-25T14:30', '2026-11-25T15:30'], 'from the day\'s own list too');
});

test('the editor promises Outlook only to whose calendar goes there', async () => {
  const says = async (data, scope) => {
    const p = await schedule({ data });
    await p.press('#zsch-add');
    p.$('#zsch-f-scope').value = scope;
    await p.fire('change', {}, p.$('#zsch-f-scope'));
    return p.$('#zsch-sync-note').textContent;
  };
  assert.equal(await says({ syncOn: '1' }, 'personal'), 'Will sync to your Outlook / Exchange calendar.');
  assert.equal(await says({ syncOn: '' }, 'personal'), 'Saved in Zorderz. The company\'s Outlook sync is off.');
  assert.equal(await says({ syncOn: '', syncCompany: '1' }, 'personal'), 'Saved in Zorderz. It does not go into your Outlook: an administrator has not confirmed your mailbox.');
  assert.equal(await says({ syncOn: '', syncCompany: '1' }, 'shared'), 'Will appear on the team calendar. It does not go into your Outlook: an administrator has not confirmed your mailbox.');
});

test('the end moves with the start, so the appointment stays as long as it was', async () => {
  const p = await schedule();
  await p.press('#zsch-add');
  await p.type('#zsch-f-start', '2026-11-26T15:15');
  assert.deepEqual(times(p), ['2026-11-26T15:15', '2026-11-26T16:15']);
  await p.type('#zsch-f-end', '2026-11-26T18:00');
  await p.type('#zsch-f-start', '2026-11-27T22:00');
  assert.deepEqual(times(p), ['2026-11-27T22:00', '2026-11-28T00:45']);
  await p.type('#zsch-f-start', '');
  await p.type('#zsch-f-start', '2026-11-27T08:00');
  assert.deepEqual(times(p), ['2026-11-27T08:00', '2026-11-27T10:45'], 'a half typed start changes nothing');
});

/* ── what a save sends, and what is said ──────────────────────── */

const DAY = { ...EVENT, title: 'Weekly talk', rrule: 'FREQ=WEEKLY;BYDAY=WE', is_instance: true, is_override: false, series_id: 9, recurrence_id: '2026-11-25 09:00:00' };
const open = async (p, id = 9) => { p.win.zschOpenAppointment(id, '2026-11-25'); await settle(); };
const pick = (p, scope) => p.press(`.zsch-scope-card button[data-scope="${scope}"]`);
const chicago = { tz: 'America/Chicago' };

test('a save sends what was changed, so a colleague\'s change to the rest stands', async () => {
  const p = await schedule({ data: chicago, routes: { 'PATCH /events/9': { success: true, id: 9 } } });
  await open(p);
  await p.press('#zsch-save');
  assert.equal(asks(p, '/events/9').length, 0, 'nothing changed: nothing sent');
  assert.equal(p.$('#zsch-modal').hidden, true);
  await open(p);
  p.$('#zsch-f-body').value = 'Bring the ladder';
  await p.press('#zsch-save');
  assert.deepEqual(asks(p, '/events/9').pop().body, { body: 'Bring the ladder' });
  await open(p);
  await p.type('#zsch-f-end', '2026-11-25T11:00');
  await p.press('#zsch-save');
  assert.deepEqual(asks(p, '/events/9').pop().body, { start_local: '2026-11-25 09:00:00', end_local: '2026-11-25 11:00:00', is_all_day: false, time_zone: 'America/Chicago' });
});

test('every message is shown, not the first one only', async () => {
  const p = await schedule();
  const said = () => (p.$('#zsch-toast').hidden ? '' : p.$('#zsch-toast').textContent);
  await p.press('#zsch-add');
  await p.press('#zsch-save');
  assert.equal(said(), 'Give it a title');
  p.$('#zsch-f-title').value = 'Dentist';
  p.$('#zsch-f-start').value = '';
  await p.press('#zsch-save');
  assert.equal(said(), 'Set a start and end');
});

test('every one: the server is told which day the form was opened on, and only what changed', async () => {
  const p = await schedule({ data: chicago, routes: { '/events*': { success: true, events: [DAY] }, 'PATCH /events/9': { success: true, id: 9 } } });
  await open(p);
  p.$('#zsch-f-title').value = 'Kitchen talk';
  await p.press('#zsch-save');
  await pick(p, 'series');
  assert.deepEqual(asks(p, '/events/9').pop().body, { title: 'Kitchen talk', recurrence_id: DAY.recurrence_id });
});

test('a day that was moved is still a day of its series: moved again, cancelled, or left alone', async () => {
  const moved = { ...DAY, id: 21, is_override: true, rrule: '' };
  const p = await schedule({ data: chicago, routes: { '/events*': { success: true, events: [moved] }, 'POST /events/9/instance': { success: true, id: 21 } } });
  await open(p, 21);
  await p.type('#zsch-f-start', '2026-11-25T14:00');
  await p.press('#zsch-save');
  await pick(p, 'instance');
  const a = asks(p, '/events/9/instance').pop().body;
  assert.deepEqual([a.recurrence_id, a.start_local, a.end_local], [DAY.recurrence_id, '2026-11-25 14:00:00', '2026-11-25 15:00:00']);
  await open(p, 21);
  await p.press('#zsch-delete');
  await pick(p, 'instance');
  assert.deepEqual(asks(p, '/events/9/instance').pop().body, { action: 'cancel', recurrence_id: DAY.recurrence_id });

  const q = await schedule({ data: chicago, routes: { '/events*': { success: true, events: [{ ...moved, series_id: 0 }] }, 'PATCH /events/21': { success: true, id: 21 } } });
  await open(q, 21);
  q.$('#zsch-f-title').value = 'Last talk';
  await q.press('#zsch-save');
  assert.equal(q.$('.zsch-scope-card'), null, 'its series is gone: an ordinary appointment');
  assert.deepEqual(asks(q, '/events/21').pop().body, { title: 'Last talk' });
});

test('what only a whole series has is not dropped without a word', async () => {
  const p = await schedule({ data: chicago, routes: { '/events*': { success: true, events: [DAY] } } });
  await open(p);
  p.$('#zsch-f-busy').value = 'free';
  await p.press('#zsch-save');
  await pick(p, 'instance');
  assert.equal(asks(p, '/events/9').length, 0);
  assert.equal(p.$('#zsch-modal').hidden, false, 'the form stays');
  assert.match(p.$('#zsch-toast').textContent, /Choose "Every one"/);
});

test('a repeat goes along when the date is moved, and says when it stops', async () => {
  const until = { ...DAY, rrule: 'FREQ=WEEKLY;BYDAY=WE;UNTIL=20261216T150000Z' };
  const p = await schedule({ data: chicago, routes: { '/events*': { success: true, events: [until] }, 'POST /events/9/split': { success: true, id: 30 } } });
  const shown = () => { const s = p.$('#zsch-f-repeat'); return s.options.find((o) => o.value === s.value).textContent; };
  await open(p);
  assert.equal(shown(), 'Every week on Wednesday, until Dec 16');
  await p.type('#zsch-f-start', '2026-11-26T09:00');
  assert.equal(shown(), 'Every week on Thursday, until Dec 16');
  assert.equal(p.$$('#zsch-f-repeat option').length, 8, 'one line for each choice');
  await p.press('#zsch-save');
  await pick(p, 'following');
  const sent = asks(p, '/events/9/split').pop().body;
  assert.deepEqual([sent.rrule, sent.start_local, sent.end_local], ['FREQ=WEEKLY;BYDAY=TH;UNTIL=20261216T150000Z', '2026-11-26 09:00:00', '2026-11-26 10:00:00']);

  await p.press('#zsch-add');
  await p.type('#zsch-f-start', '2026-12-02T08:00');
  p.$('#zsch-f-repeat').value = 'FREQ=MONTHLY;BYDAY=1WE';
  await p.type('#zsch-f-start', '2026-12-11T08:00');
  assert.equal(shown(), 'Every month on the second Friday');
  await p.type('#zsch-f-start', '2026-12-31T08:00');
  assert.equal(shown(), 'Every month on day 31', 'there is no fifth Thursday in every month');
});

test('a repeat made in another calendar is kept as it is', async () => {
  const p = await schedule({ data: chicago, routes: { '/events*': { success: true, events: [{ ...DAY, rrule: 'FREQ=WEEKLY;BYDAY=MO,WE' }] } } });
  await open(p);
  const s = p.$('#zsch-f-repeat');
  assert.equal(s.value, 'FREQ=WEEKLY;BYDAY=MO,WE');
  assert.equal(s.options.find((o) => o.value === s.value).textContent, 'As it was set in another calendar');
});

/* ── days off, said in words ──────────────────────────────────── */

test('days off are read as they are said, and what is not understood is no day at all', async () => {
  const p = await schedule({ data: chicago, routes: { 'POST /availability/dictate': { success: true, created: 1 } } });
  await tab(p, 'availability');
  await p.press('#zsch-dictate');
  const say = async (t) => { await p.type('#zsch-dictate-input', t); return p.$$('.zsch-w-segchip').map((c) => c.textContent); };
  for (const [words, days] of [
    ['off Friday', ['Busy Fri Nov 27']],
    ['I\'m not available Friday', ['Busy Fri Nov 27']],
    ['I can’t on Monday', ['Busy Mon Nov 30']],
    ['not busy Friday', ['Free Fri Nov 27']],
    ['vacation Jan 4 to Jan 8', ['Busy Mon Jan 4 to Fri Jan 8']],
    ['busy October 5', ['Busy Tue Oct 5']],
    ['busy October 5 to October 9', ['Busy Tue Oct 5 to Sat Oct 9']],
    ['off Monday and Thursday', ['Busy Mon Nov 30', 'Busy Thu Nov 26']],
    ['off Monday, free Tuesday', ['Busy Mon Nov 30', 'Free Tue Dec 1']],
    ['Monday and Tuesday off', ['Busy Mon Nov 30', 'Busy Tue Dec 1']],
    ['dec 31, all day off', ['Busy Thu Dec 31']],
    ['free Monday to Wednesday', ['Free Mon Nov 30 to Wed Dec 2']],
    ['off from Tuesday to Monday', ['Busy Tue Dec 1 to Mon Dec 7']],
    ['off until Friday', ['Busy Wed Nov 25 to Fri Nov 27']],
    ['sick today', ['Busy Wed Nov 25']],
    ['off next week', ['Busy Mon Nov 30 to Sun Dec 6']],
    ['off next Friday', ['Busy Fri Dec 4']],
    ['busy 12/24 - 12/26', ['Busy Thu Dec 24 to Sat Dec 26']],
    ['busy dec 24-26', ['Busy Thu Dec 24 to Sat Dec 26']],
    ['off dec 30 to jan 2', ['Busy Wed Dec 30 to Sat Jan 2']],
    ['busy the 28th', ['Busy Sat Nov 28']],
    ['busy the 3rd', ['Busy Thu Dec 3']],
    ['off 2026-12-24', ['Busy Thu Dec 24']],
    ['busy dec 24, 2026', ['Busy Thu Dec 24']],
    ['busy tuesday 1 to 3 pm', ['Busy Tue Dec 1, the whole day']],
    ['hello world', []], ['busy january', []], ['feb 30', []], ['off', []], ['busy oct 5 to somewhere', []],
  ]) { assert.deepEqual(await say(words), days, words); }

  await p.press('#zsch-dictate-apply');
  assert.equal(asks(p, '/availability/dictate').length, 0, 'nothing understood: nothing sent');
  assert.match(p.$('#zsch-toast').textContent, /Could not understand/);
  await say('off Monday and Thursday');
  await p.press('#zsch-dictate-apply');
  assert.deepEqual(asks(p, '/availability/dictate').pop().body.segments.map((x) => [x.kind, x.start_local, x.end_local]), [['busy', '2026-11-30', '2026-11-30'], ['busy', '2026-11-26', '2026-11-26']]);
});

/* ── the launch button ────────────────────────────────────────── */

const launch = (attrs, routes = {}, more = {}) => schedule({ extra: `<button id="go" ${attrs}><b id="in">Book install</b></button>`, routes: { '/book/options*': { success: false, error: 'That is not available on your account.' }, ...routes }, ...more });

test('a launch button opens the booking sheet, on its visit when it names one', async () => {
  const p = await launch(`data-zdz-schedule data-ns="project" data-ref="${PROJECT}" data-appt="7"`);
  await p.press('#in');
  assert.equal(asks(p, '/book/options')[0].path, '/book/options?ns=project&ref=' + PROJECT + '&appt=7');
  assert.equal(asks(p, '/intake').length, 0);
});

test('a job booked already opens on its visit; without a sheet the sentence is said', async () => {
  const taken = { ok: true, refused: 'already_booked', appt_id: 7, when: 'x', error: 'This job is on the calendar already.' };
  const more = `data-zdz-schedule-more data-ns="project" data-ref="${PROJECT}"`;
  const p = await launch(more, { 'POST /intake': taken });
  await p.press('#go');
  assert.match(asks(p, '/book/options')[0].path, /appt=7$/);
  const q = await launch(more, { 'POST /intake': taken }, { files: ['kit', 'visits.js', 'schedule-button.js', 'widget.js'] });
  await q.press('#go');
  assert.equal(q.$('.zdz-toast-text').textContent, 'This job is on the calendar already.');
});

test('every no is said in words, never in a code', async () => {
  const more = `data-zdz-schedule-more data-ns="project" data-ref="${PROJECT}"`;
  const said = async (answer, over = {}) => { const p = await launch(more, { 'POST /intake': answer }, over); await p.press('#go'); return p.$('.zdz-toast-text').textContent; };
  assert.equal(await said({ ok: false, error: 'A test Project\'s visit is booked from its Project, with Book.' }), 'A test Project\'s visit is booked from its Project, with Book.');
  assert.equal(await said({ ok: false, error: 'token_unavailable' }), 'The calendar could not be opened from here.');
  assert.equal(await said(BUNDLE, { files: ['kit', 'visits.js', 'book.js', 'schedule-button.js'] }), 'The calendar could not be opened from here.', 'no calendar on this page');
  assert.equal(await said(BUNDLE, { data: { canWrite: '' } }), 'The calendar could not be opened from here.');
});

test('two quick taps ask once, and a button without a reference does nothing', async () => {
  const p = await launch(`data-zdz-schedule-more data-ns="project" data-ref="${PROJECT}"`, { 'POST /intake': BUNDLE });
  p.$('#go').click(); p.$('#go').click();
  await settle();
  assert.equal(asks(p, '/intake').length, 1);
  const q = await launch('data-zdz-schedule');
  const before = q.asked.length;
  await q.press('#go');
  assert.equal(q.asked.length, before);
});

/* ── Privacy View ─────────────────────────────────────────────── */

test('an account in Privacy View reads the week through its own action and nothing else', async () => {
  const p = await schedule({ data: { pv: '1' }, visits: { pv: '1', pvNonce: 'n', restUrl: '', nonce: '' }, routes: { 'POST zsch_pv_board': BOARD } });
  assert.deepEqual(p.asked.map((a) => a.action || a.path), ['zsch_pv_board']);
  assert.ok(p.$('.zsch-bd-table'));
  assert.equal(p.win.zschOpenEditor(BUNDLE), false);
});
