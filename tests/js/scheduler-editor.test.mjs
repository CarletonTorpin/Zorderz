/*
 * The appointment editor's people and its Project: who is on it, who could be and is free then, a press that writes at once
 * on an appointment that is there and goes along with the save on a new one, and the one Project it is for.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, settle, fromPhp } from './support/schedule-page.mjs';

const PID = '01J8ZQ4T7M0000000000000001';
const TWO = '01J8ZQ4T7M0000000000000002';
const WIDGET = fromPhp('widget');
const EVENT = { id: 9, title: 'Casey Exampleton', scope: 'shared', owner_user_id: 4, owner_name: 'Riley Example', participant_ids: [5], start_utc: '2026-11-25T15:00:00Z', end_utc: '2026-11-25T16:00:00Z', is_all_day: false, busy_status: 'busy', location: '', body: '', attendees: ['quinn@example.com'], rrule: '' };
const TEAM = [{ user_id: 3, name: 'Sam Example', color: '#112233' }, { user_id: 4, name: 'Riley Example', color: '#445566' }, { user_id: 5, name: 'Robin Example', color: '#778899' }];
const FREE = [
  { user_id: 6, name: 'Blake Example', initials: 'BE', state: 'busy', date: '2026-11-25', start: '09:00', end: '10:30' }, { user_id: 7, name: 'Devin Example', initials: 'DE', state: 'free' },
  { user_id: 8, name: 'Morgan <b>Example', initials: 'ME', state: 'off', date: '2026-11-25', start: '00:00', end: '24:00' }, { user_id: 4, name: 'Riley Example', initials: 'RE', state: 'free' },
  { user_id: 5, name: 'Robin Example', initials: 'RO', state: 'busy', date: '2026-11-25', start: '10:00', end: '11:00' }, { user_id: 3, name: 'Sam Example', initials: 'SE', state: 'free', me: true },
];
const NONE = { success: true, linked: null, held: false, can: true, suggestions: [] };

async function editor({ event = EVENT, routes = {}, data = {}, html = WIDGET.html } = {}) {
  const on = (event.participant_ids || []).slice();
  const names = Object.fromEntries([...TEAM, ...FREE].map((p) => [p.user_id, p.name]));
  const p = page({
    html, data: { ...WIDGET.page.zschVisits }, globals: { zschData: { ...WIDGET.page.zschData, projects: '1', ...data } },
    routes: {
      '/team': { success: true, members: TEAM }, '/events?*': { success: true, events: [event] }, '/availability*': { success: true, availability: [] },
      '/people/free*': { success: true, people: FREE }, '/events/9/project': NONE, 'POST /events/9/participants': (a) => { on.push(...a.body.user_ids); return { ok: true, added: a.body.user_ids, skipped: [] }; },
      '/events/9/participants': () => ({ participants: on.map((id) => ({ user_id: id, name: names[id], initials: 'XX' })) }),
      'DELETE /events/9/participants/5': () => { on.splice(on.indexOf(5), 1); return { ok: true }; }, ...routes,
    },
  });
  p.$('#zsch-widget').box = { top: 10, bottom: 700, height: 690 };
  p.run('kit', 'visits.js', 'widget.js');
  await settle(30);
  p.on = () => p.$$('#zsch-people-on .zsch-w-person').map((c) => c.querySelector('.zsch-w-person-name').textContent + (c.querySelector('.zsch-w-person-more') ? ' | ' + c.querySelector('.zsch-w-person-more').textContent : ''));
  p.off = () => p.$$('#zsch-people-list .zsch-w-person').map((c) => c.querySelector('.zsch-w-person-name').textContent + ' | ' + c.querySelector('.zsch-w-person-more').textContent);
  p.did = (path) => p.asked.filter((a) => a.path === path || (path.endsWith('*') && a.path.startsWith(path.slice(0, -1))));
  p.open = async () => { p.win.zschOpenAppointment(9, '2026-11-25'); await settle(30); };
  return p;
}

test('who is on it, and who could be with whether they are free then', async () => {
  const p = await editor();
  await p.open();
  assert.deepEqual(p.on(), ['Riley Example', 'Robin Example']);
  assert.equal(p.$('#zsch-people-on [data-user="4"] button'), null, 'the one it belongs to cannot be taken off it');
  assert.equal(p.did('/people/free*').length, 0, 'nobody is asked about until somebody wants to add one');
  await p.press('#zsch-people-add');
  const asked = p.did('/people/free*')[0].path;
  assert.match(asked, /start=2026-11-25T\d\d%3A00&end=2026-11-25T\d\d%3A00&exclude=9$/, 'at the time in the form, this appointment not counted');
  assert.deepEqual(p.off(), ['Blake Example | Busy 9 to 10:30 AM', 'Devin Example | Free', 'Morgan <b>Example | Day off', 'Sam Example (you) | Free']);
  assert.deepEqual(p.on(), ['Riley Example', 'Robin Example | Busy 10 to 11 AM'], 'somebody on it who has something else then is said too');
  assert.equal(p.$('#zsch-people-hint').hidden, false);
  await p.type('#zsch-f-end', '2026-11-25T18:00');
  assert.equal(p.did('/people/free*').length, 2, 'another time is asked again');
});

test('whether it is in each person\'s own calendar: said for everybody, where people have their own calendars here', async () => {
  const cals = { 5: 'synced', 6: 'pending', 7: 'error', 8: 'orphan', 3: 'off' };
  const answer = { participants: Object.keys(cals).map((id) => ({ user_id: +id, name: 'P' + id, initials: 'P', writeback: cals[id] })), owner_writeback: 'synced', me: 3 };
  const p = await editor({ data: { calendars: '1' }, event: { ...EVENT, participant_ids: [5, 6, 7, 8, 3] }, routes: { '/events/9/participants': () => answer } });
  await p.open();
  const said = () => p.$$('#zsch-people-on .zsch-w-person').map((c) => [c.getAttribute('data-user'), c.querySelector('.zsch-w-person-cal') && c.querySelector('.zsch-w-person-cal').textContent]);
  assert.deepEqual(Object.fromEntries(said()), { 4: 'Own calendar: added', 5: 'Own calendar: added', 6: 'Own calendar: on its way', 7: 'Own calendar: failed, not added', 8: 'Own calendar: removed there', 3: 'No own calendar connected' });
  assert.ok(p.$('[data-user="7"] .zsch-w-person-cal').className.includes('is-error'));
  await p.press('#zsch-people-add');
  assert.equal(p.$$('#zsch-people-list .zsch-w-person-cal').length, 0, 'nothing is said of somebody who is not on it');

  const off = await editor({ routes: { '/events/9/participants': () => answer } });
  await off.open();
  assert.equal(off.$$('.zsch-w-person-cal').length, 0, 'a business without them sees nothing of it');
  assert.equal(off.did('/events/9/participants').length, 0, 'and nothing is asked');
});

test('on an appointment that is there, a press adds or removes at once', async () => {
  const p = await editor();
  await p.open();
  await p.press('#zsch-people-add');
  await p.press('#zsch-people-list [data-user="7"]');
  assert.deepEqual(p.did('/events/9/participants').filter((a) => a.method === 'POST').map((a) => a.body), [{ user_ids: [7] }]);
  assert.deepEqual(p.on().map((x) => x.split(' |')[0]), ['Riley Example', 'Robin Example', 'Devin Example']);
  assert.equal(p.off().some((x) => x.startsWith('Devin')), false);
  await p.press('#zsch-people-on [data-user="5"] .zsch-w-person-x');
  assert.equal(p.did('/events/9/participants/5')[0].method, 'DELETE');
  assert.deepEqual(p.on().map((x) => x.split(' |')[0]), ['Riley Example', 'Devin Example']);
  const n = p.did('/events?*').length;
  await p.press('#zsch-cancel');
  assert.ok(p.did('/events?*').length > n, 'the calendar behind is read again, though nothing was saved');
  await p.open();
  const m = p.did('/events?*').length;
  await p.press('#zsch-cancel');
  assert.equal(p.did('/events?*').length, m, 'and not when nothing was written');
});

test('a refusal is said and changes nothing; a second press while one is on its way does nothing', async () => {
  let answer = { ok: false, error: 'forbidden' };
  const p = await editor({ routes: { 'POST /events/9/participants': () => answer } });
  await p.open();
  await p.press('#zsch-people-add');
  await p.press('#zsch-people-list [data-user="7"]');
  assert.match(p.$('#zsch-people-note').textContent, /Only whoever made this appointment/);
  assert.equal(p.on().length, 2);
  answer = { ok: true, added: [], skipped: [7] };
  await p.press('#zsch-people-list [data-user="7"]');
  assert.equal(p.$('#zsch-people-note').textContent, 'Devin Example could not be added.');
  answer = { code: 'zsch_rate_limited', message: 'Too many changes. Try again in a minute.' };
  await p.press('#zsch-people-list [data-user="7"]');
  assert.equal(p.$('#zsch-people-note').textContent, 'Too many changes. Try again in a minute.');
  const n = p.did('/events/9/participants').length;
  answer = new Promise(() => {});
  p.$('#zsch-people-list [data-user="7"]').click();
  p.$$('#zsch-people-list .zsch-w-person').forEach((b) => assert.equal(b.disabled, true));
  await settle(5);
  assert.equal(p.did('/events/9/participants').length, n + 1);
});

test('an answer that comes when another appointment is open lands nowhere', async () => {
  let go;
  const p = await editor({ routes: { 'POST /events/9/participants': () => new Promise((r) => { go = () => r({ ok: true, added: [7], skipped: [] }); }) } });
  await p.open();
  await p.press('#zsch-people-add');
  p.$('#zsch-people-list [data-user="7"]').click();
  await settle(5);
  await p.press('#zsch-cancel');
  await p.press('#zsch-add');
  go();
  await settle(20);
  assert.deepEqual(p.on(), ['Sam Example (you)'], 'the new appointment has only its maker');
});

test('on a new appointment the people go along with the save, and one who could not be added is named', async () => {
  const p = await editor({ routes: { 'POST /events': (a) => ({ success: true, id: 21, appointment: { id: 21, owner_user_id: 3, participant_ids: [7] } }) } });
  await p.press('#zsch-add');
  assert.match(p.$('#zsch-project').textContent, /Save this appointment first, then attach it to a project\./);
  await p.press('#zsch-people-add');
  await p.press('#zsch-people-list [data-user="7"]');
  await p.press('#zsch-people-list [data-user="6"]');
  await p.press('#zsch-people-list [data-user="8"]');
  await p.press('#zsch-people-on [data-user="8"] .zsch-w-person-x');
  assert.equal(p.did('/events/*').length, 0, 'nothing is written before the save');
  p.$('#zsch-f-title').value = 'Look at the job';
  await p.press('#zsch-save');
  const sent = p.asked.filter((a) => a.path === '/events' && a.method === 'POST')[0].body;
  assert.deepEqual(sent.people, [7, 6]);
  assert.match(p.doc.getElementById('zsch-toast').textContent, /^Saved.*\. Blake Example could not be added\.$/);
});

test('its Project: said and taken off, or found by what the title suggests or by words, and attached by a press', async () => {
  const linked = { success: true, linked: { id: PID, code: 'P-1', name: 'Casey <i>Exampleton', place: 'Sample Ln', kind: 'install' }, held: false, can: true, suggestions: [] };
  const rows = [{ id: PID, code: 'P-1', name: 'Casey Exampleton', address: '1 Sample Ln', appointment_id: 0 }, { id: TWO, code: 'P-2', name: 'Casey Exampleton', address: '2 Sample Ln', appointment_id: 77 }];
  const p = await editor({
    routes: {
      '/events/9/project': { ...NONE, suggestions: rows }, 'POST /events/9/project': (a) => (a.body.project_id === PID ? { ...linked, filled: { location: '1 Sample Ln' } } : { success: false, error: 'This appointment is on a project you cannot open.' }),
      'DELETE /events/9/project': NONE, '/projects/search*': (a) => ({ success: true, available: true, results: a.path.includes('zzz') ? [] : [rows[1]] }),
    },
  });
  await p.open();
  const box = () => p.$('#zsch-project');
  assert.match(box().textContent, /Is this one of these\?.*P-1 · 1 Sample Ln.*P-2 · 2 Sample Ln · already on the calendar/);
  await p.type('#zsch-f-project', 'z');
  await p.pass(300);
  assert.equal(p.did('/projects/search*').length, 0, 'one letter is not a search');
  await p.type('#zsch-f-project', 'zzz');
  await p.pass(300);
  assert.match(box().textContent, /No projects match that\./);
  await p.type('#zsch-f-project', 'casey');
  await p.pass(300);
  await p.press('#zsch-project [data-project="' + TWO + '"]');
  assert.match(box().querySelector('.is-err').textContent, /a project you cannot open/);
  await p.type('#zsch-f-project', '');
  await p.press('#zsch-project [data-project="' + PID + '"]');
  assert.deepEqual(p.asked.filter((a) => a.method === 'POST' && a.path === '/events/9/project').map((a) => a.body), [{ project_id: TWO }, { project_id: PID }], 'its whole text id');
  assert.match(box().textContent, /Casey <i>Exampleton · P-1/);
  assert.equal(p.$('#zsch-f-location').value, '1 Sample Ln', 'a place nobody had typed is in the form too');
  await p.press('#zsch-save');
  assert.equal(p.asked.some((a) => a.method === 'PATCH'), false, 'and is no change of theirs to save');
});

test('taken off its Project, the appointment stays and the search is back', async () => {
  let on = true;
  const linked = { success: true, linked: { id: PID, code: 'P-1', name: 'Casey Exampleton', place: '', kind: 'install' }, held: false, can: true, suggestions: [] };
  const p = await editor({ routes: { '/events/9/project': () => (on ? linked : NONE), 'DELETE /events/9/project': () => { on = false; return NONE; } } });
  await p.open();
  await p.press('#zsch-project .zsch-w-btn');
  assert.deepEqual(p.asked.filter((a) => a.path === '/events/9/project').map((a) => a.method), ['GET', 'DELETE']);
  assert.ok(p.$('#zsch-f-project'));
  assert.equal(p.$('#zsch-modal').hidden, false);
});

test('a Project they cannot open is said without its name; without Jobs, or for one who only looks, there is no such line', async () => {
  const held = await editor({ routes: { '/events/9/project': { ...NONE, held: true, can: false } } });
  await held.open();
  assert.match(held.$('#zsch-project').textContent, /on a project you cannot open/);
  assert.equal(held.$('#zsch-project input'), null);
  const none = await editor({ data: { projects: '' } });
  await none.open();
  assert.equal(none.$('#zsch-project').hidden, true);
  assert.equal(none.did('/events/9/project').length, 0);
  const looks = await editor({ data: { canWrite: '' }, routes: { '/events/9/project': { ...NONE, can: false } } });
  await looks.open();
  assert.equal(looks.$('#zsch-project').hidden, true);
  assert.equal(looks.$('.zsch-w-person-x'), null);
});

test('without the box for email addresses, who was invited is said and stays invited', async () => {
  const p = await editor({ html: fromPhp('widget-no-invites').html, routes: { 'PATCH /events/9': { success: true, id: 9 } } });
  await p.open();
  assert.equal(p.$('#zsch-f-attendees'), null);
  assert.equal(p.$('#zsch-invited').textContent, 'Also invited by email: quinn@example.com');
  p.$('#zsch-f-title').value = 'Another title';
  await p.press('#zsch-save');
  assert.deepEqual(p.asked.filter((a) => a.method === 'PATCH')[0].body, { title: 'Another title' });
  const q = await editor();
  await q.open();
  assert.equal(q.$('#zsch-f-attendees').value, 'quinn@example.com');
  assert.equal(q.$('#zsch-invited').hidden, true);
});
