/**
 * My next as a person sees it: today's steps, what is coming below them, when each is, a small photo only from this
 * site's own photo server, and where Start goes.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/jobs-dom.mjs';

const APP = 'zorderz-apps/apps/jobs/assets/js/';
const PID = '01J8ZQ4T7M0000000000000001';
const step = (key, kind, more = {}) => ({
  key, step: kind, label: 'Do it', why: 'Because.', when: '', project: { id: '', code: '', customer: '', city: '' }, cut_by: '',
  start: { app: 'leads', options: { group_id: 4 }, label: 'Open' }, ...more,
});

async function next(data, words = {}, more = {}) {
  const opened = [];
  const p = page({ scripts: [APP + 'my-next.js'], globals: { zjobWidget: { words }, openApp: (app, o) => opened.push([app, o]), location: { protocol: 'https:', host: 'app.example.com', search: '' }, ...more } });
  p.doc.body.innerHTML = '<div id="list"></div>';
  p.list = p.doc.getElementById('list');
  p.opened = opened;
  await p.w.ZJOBMyNext.load(p.list, async () => data);
  p.cards = () => p.list.querySelectorAll('.zjob-next');
  return p;
}
const good = (present = [], later = [], past = []) => ({ success: true, data: { present, later, past } });

test('today first, what is coming below it by its day, then what was done lately', async () => {
  const p = await next(good(
    [step('mkt:1', 'signs_pickup', { top: true, when: '2026-01-05 16:00:00' }), step('leads:4', 'leads', { when: '2026-01-02 16:00:00' })],
    [step('mkt:2', 'trailer_move', { upcoming: true, when: '2026-01-09 16:00:00' })],
    [{ key: 'job:3', step: 'install', label: 'Finished a job', at: '2026-01-04 16:00:00', project: { customer: 'Casey Exampleton' } }],
  ));
  assert.deepEqual(p.list.querySelectorAll('.zjob-next-h').map((h) => h.textContent), ['Coming up', 'Done lately']);
  assert.deepEqual(p.cards().map((c) => ['is-top', 'is-later', 'is-past'].filter((k) => c.classList.contains(k)).join()), ['is-top', '', 'is-later', 'is-past']);
  assert.equal(p.list.querySelectorAll('[data-next-start]').length, 3, 'one that is coming can be opened, one that is done cannot');
});

test('nothing to do now is said, though something is coming', async () => {
  const p = await next(good([], [step('mkt:2', 'trailer_move', { upcoming: true, when: '2026-01-09 16:00:00' })]));
  assert.match(p.list.textContent, /Nothing is waiting on you right now\..*Coming up/);
});

test('when: the day a route is due by, since when leads have waited, a visit\'s day and time, and nothing for a follow-up', async () => {
  const p = await next(good([
    step('install:' + PID, 'install', { when: '2026-01-05 18:00:00' }), step('walk:7', 'walk', { when: '2026-01-06 23:59:00', due_by: '2026-01-06' }),
    step('walk:8', 'walk'), step('leads:4', 'leads', { when: '2026-01-02 16:00:00' }), step('follow:' + PID, 'follow'), step('x:1', 'signs_pickup', { when: 'never' }),
  ]));
  const at = p.cards().map((c) => (c.querySelector('.zjob-next-when') || { textContent: '' }).textContent);
  assert.match(at[0], /Jan 5.*\d:00/);
  assert.match(at[1], /^by \w+, Jan 6$/, 'the day itself, whatever the clock here says');
  assert.match(at[3], /^since \w+, Jan 2$/);
  assert.deepEqual([at[2], at[4], at[5]], ['', '', '']);
  const q = await next(good([step('walk:7', 'walk', { due_by: '2026-01-06' })], [step('mkt:2', 'trailer_move', { upcoming: true, when: '2026-01-09 16:00:00' })]), { dueBy: 'hasta %s', comingUp: 'Pr\u00f3ximo' });
  assert.match(q.list.textContent, /hasta .*Pr\u00f3ximo/, 'in the person\'s own language');
});

test('the clock is the business\'s, twelve hours or twenty-four', async () => {
  const visit = good([step('install:' + PID, 'install', { when: '2026-01-05 18:00:00' })]);
  const at = async (hour12) => (await next(visit, {}, { zdzData: { l10n: { hour12 } } })).cards()[0].querySelector('.zjob-next-when').textContent;
  assert.match(await at(true), /[AP]M/);
  assert.match(await at(false), /\d\d:00/);
  assert.doesNotMatch(await at(false), /[AP]M/);
});

test('a visit stands at the business\'s hour and day, wherever the phone is', async () => {
  const all = good([step('install:' + PID, 'install', { when: '2026-01-05 02:30:00' }), step('leads:4', 'leads', { when: '2026-01-05 02:30:00' }), step('walk:7', 'walk', { due_by: '2026-01-06' })]);
  const at = async (tz) => (await next(all, {}, { zjobWidget: { words: {}, tz }, zdzData: { l10n: { hour12: false } } })).cards().map((c) => c.querySelector('.zjob-next-when').textContent);
  assert.deepEqual(await at('America/New_York'), ['Sun, Jan 4, 21:30', 'since Sun, Jan 4', 'by Tue, Jan 6']);
  assert.deepEqual(await at('Asia/Kolkata'), ['Mon, Jan 5, 08:00', 'since Mon, Jan 5', 'by Tue, Jan 6']);
  assert.deepEqual(await at('+05:30'), ['Mon, Jan 5, 08:00', 'since Mon, Jan 5', 'by Tue, Jan 6'], 'a site that goes by an offset');
  assert.deepEqual(await at('-02:45'), ['Sun, Jan 4, 23:45', 'since Sun, Jan 4', 'by Tue, Jan 6']);
  assert.match((await at('No/Such'))[0], /Jan [45], \d\d:\d\d$/, 'a zone this browser does not know: its own clock');
});

test('whose it is: a Project with its town and code; anything else once, by its own words or its number', async () => {
  const p = await next(good([
    step('install:' + PID, 'install', { project: { id: PID, code: 'P-1', customer: 'Casey Exampleton', city: 'Springfield' } }),
    step('schedule:' + PID, 'schedule', { project: { id: PID, code: 'P-2', customer: 'Springfield Example Co', city: 'Springfield' } }),
    step('mkt:2', 'trailer_move', { project: { id: '', code: 'Yard signs', customer: 'Yard signs · Sample Ln, Northtown', city: 'Northtown' } }),
    step('mkt:3', 'trailer_move', { project: { id: '', code: 'Trailer', customer: 'Example trailer', city: 'Northtown' } }),
    step('follow:estimate-4', 'follow', { project: { id: '', code: 'Estimate <b>1004</b>', customer: '', city: '' } }),
    step('leads:4', 'leads'),
  ]));
  assert.deepEqual(p.cards().map((c) => (c.querySelector('.zjob-next-where') || { textContent: '' }).textContent), [
    'Casey Exampleton · Springfield P-1', 'Springfield Example Co · Springfield P-2', 'Yard signs · Sample Ln, Northtown', 'Example trailer · Northtown', 'Estimate <b>1004</b>', '',
  ]);
});

test('a small photo only from this site\'s own photo server', async () => {
  const mine = 'https://app.example.com/?zdz_media=12&t=0123456789abcdef&s=thumb';
  const all = [mine, 'https://elsewhere.example.com/?zdz_media=12&t=0123456789abcdef', 'https://app.example.com/wp-content/uploads/1.jpg', 'javascript:alert(1)', 'https://app.example.com/?zdz_media=1"onerror=x', undefined];
  const p = await next(good(all.map((thumb, i) => step('mkt:' + i, 'signs_pickup', { thumb }))));
  assert.deepEqual(p.cards().map((c) => c.querySelectorAll('img').map((x) => x.getAttribute('src'))), [[mine], [], [], [], [], []]);
  assert.equal(p.cards()[1].querySelector('i').getAttribute('data-lucide'), 'signpost', 'else what kind of step it is');
});

test('everything a colleague or a customer typed is text, never markup', async () => {
  const p = await next(good([step('leads:4', 'leads', { label: '<b>x</b>', why: '"><img src=x>', project: { id: '', code: '<i>', customer: '<script>', city: '&amp;' } })]));
  assert.equal(p.list.querySelectorAll('b').length + p.list.querySelectorAll('script').length + p.list.querySelectorAll('img').length, 0);
  assert.match(p.list.textContent, /<b>x<\/b>.*<script>/);
});

test('Start: a Project where its next step is, its orders for an order step, or the other app with what it asked for', async () => {
  const open = { app: 'projects', options: { project_id: PID, at: 'next' }, label: 'Open the project' };
  const p = await next(good([
    step('follow:' + PID, 'follow', { start: open }), step('order:' + PID, 'order', { start: { ...open, options: { project_id: PID } } }),
    step('install:' + PID, 'install', { start: { ...open, options: { project_id: PID } } }), step('leads:4', 'leads'),
  ]));
  const press = async (i) => { p.w.zjobOpenProject = null; await p.click(p.cards()[i].querySelector('[data-next-start]')); return p.w.zjobOpenProject; };
  assert.deepEqual({ ...(await press(0)) }, { id: PID, at: 'next' });
  assert.deepEqual({ ...(await press(1)) }, { id: PID, at: 'orders' });
  assert.deepEqual({ ...(await press(2)) }, { id: PID, at: '' });
  assert.equal(await press(3), null);
  assert.deepEqual(p.opened.map(([app, o]) => [app, { ...o }]), [['projects', { project_id: PID, at: 'next' }], ['projects', { project_id: PID }], ['projects', { project_id: PID }], ['leads', { group_id: 4 }]]);
});

test('one that could not be worked out says so', async () => {
  const p = await next({ success: false, data: { message: 'Your next steps could not be worked out just now.' } });
  assert.equal(p.list.textContent, 'Your next steps could not be worked out just now.');
});
