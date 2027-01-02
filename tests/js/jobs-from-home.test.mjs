/*
 * Jobs for somebody who works alone, led to the thing to do: home and My next open a job where its time is set or where it is
 * finished; a finished job goes on to its invoice; nobody checks on them; and a job is not cancelled by one press.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/jobs-dom.mjs';

const APP = 'zorderz-apps/apps/jobs/assets/js/';
const ok = (data) => ({ success: true, data });
const row = (over = {}) => ({ id: 12, status: 'open', component: 'service', component_label: 'TV mount', customer_name: 'Pat Example', customer_address: '', assignee_name: 'Sam Example', creator_name: '', is_mine: true, photos: 0, scheduled_appt_id: 0, scheduled_start_utc: '', scheduled_tz: 'UTC', can_schedule: true, can_complete: true, asks: false, time_set: '', ask: null, to_bill: 0, ...over });

async function jobs(rows, { solo = true, answers = {}, start = null, book = null } = {}) {
  const opened = [];
  const p = page({ scripts: [APP + 'photos.js', APP + 'widget.js'], answers: { zjob_list: () => ok({ jobs: rows }), zjob_my_next: ok({}), ...answers }, globals: {
    zjobWidget: { ajaxurl: '/ajax', nonce: 'n1', solo: solo ? '1' : '', minPhotos: solo ? 0 : 1 }, zdzMapsUrl: () => '', zdzData: { apps: [] }, Bridge: { loadApp() {} }, zjobPhotos: { ajaxurl: '/ajax', nonce: 'n1' }, openApp: (a, o) => opened.push([a, o]), ...(book ? { ZJOBBook: book } : {}),
  } });
  p.doc.body.innerHTML = '<div id="zjob-widget" data-can-handoff="0"><div class="zjob-w-filters"><button class="zjob-chip is-active" data-bucket="past">Past</button><button class="zjob-chip" data-bucket="present">Present</button></div><div id="zjob-focus" hidden><span class="zjob-focus-txt"></span></div><div id="zjob-list"></div></div>';
  p.launch = async (options) => { await p.tell('zdz_app_launch', { appId: 'jobs', options }); await p.settle(); };
  if (start) { await p.launch(start); }
  await p.tell('zdz_widgets_rendered');
  p.list = p.doc.getElementById('zjob-list');
  p.act = (a) => p.list.querySelector('[data-act="' + a + '"]');
  p.opened = opened;
  return p;
}
const form = (p, id) => p.list.querySelector('.zjob-sched-form[data-id="' + id + '"]');

test('a job without a time opens with the box for it, filled with the next morning at the latest', async () => {
  const p = await jobs([row(), row({ id: 13 })]);
  assert.ok(form(p, 13).hidden);
  await p.launch({ project_id: 'P1', bucket: 'present', set_time: 13 });
  assert.deepEqual([p.to('zjob_list').pop().project_id, form(p, 12).hidden, form(p, 13).hidden], ['P1', true, false]);
  const [, hour] = form(p, 13).querySelector('input').value.match(/T(\d\d):00$/);
  assert.ok(+hour >= 7 && +hour <= 18, 'no job is planned for the night: ' + hour);
});

test('My next says "first": the first one that has no time', async () => {
  const p = await jobs([row({ scheduled_appt_id: 5, scheduled_start_utc: '2030-10-14 14:00:00' }), row({ id: 13 })]);
  await p.launch({ project_id: 'P1', set_time: 'first' });
  assert.deepEqual([form(p, 12).hidden, form(p, 13).hidden], [true, false]);
});

test('home opens the list of what is there to do, whatever list was looked at last, and the page need not be there yet', async () => {
  const p = await jobs([row()]);
  await p.launch({ bucket: 'present' });
  assert.equal(p.to('zjob_list').pop().bucket, 'present');
  const early = await jobs([row()], { start: { bucket: 'present', set_time: 12 } });
  assert.equal(early.to('zjob_list')[0].bucket, 'present');
  assert.equal(form(early, 12).hidden, false);
});

test('"Finish" on home asks for the photo, once, and where no photo is needed nobody asks where they were', async () => {
  const p = await jobs([row({ status: 'in_progress' })], { answers: { zjob_worker_complete: ok({}) } });
  await p.launch({ project_id: 'P1', finish: 12 });
  const box = () => p.doc.querySelector('.zjobc-overlay');
  assert.ok(box(), 'the window to finish it');
  await p.click(box().querySelector('#zjobc-go'));
  await p.settle();
  const [sent] = p.to('zjob_worker_complete');
  assert.deepEqual([sent.id, sent.media_ids, sent.gps_lat], ['12', '[]', undefined]);
  assert.equal(box(), null);
  assert.equal(p.to('zjob_worker_complete').length, 1, 'the list that is read after it does not open it again');
});

test('finished: the next step is the invoice, and no word about proof for somebody who works alone', async () => {
  const done = row({ status: 'done', to_bill: 7, no_photo: true, closed_by_name: 'Sam Example', finish_photos: [] });
  const p = await jobs([done]);
  assert.match(p.list.textContent, /Finished, no invoice yet/);
  assert.doesNotMatch(p.list.textContent, /unverified|without a photo|Closed out/);
  await p.click(p.act('bill'));
  assert.deepEqual(JSON.parse(JSON.stringify(p.opened)), [['estimate-creator', { estimate_id: 7, do: 'bill' }]]);
  const billed = await jobs([{ ...done, to_bill: 0 }]);
  assert.equal(billed.act('bill'), null);
  const team = await jobs([done], { solo: false });
  assert.match(team.list.textContent, /Finished without a photo.*Location unverified.*Closed out by Sam Example\./, 'a team reads what it read');
});

/* ---- with the sheet that books a visit on the page (book.js): a time is set there, and a visit that is off leaves the calendar */

const AT = { scheduled_appt_id: 5, scheduled_start_utc: '2030-10-14 14:00:00' };
function sheets() { const did = []; return { did, when: (id) => { did.push(['when', +id]); }, pause: async (id) => { did.push(['pause', +id]); }, off: async (id) => { did.push(['off', +id]); } }; }
const labels = (p) => p.list.querySelectorAll('.zjob-item-actions button').map((b) => b.textContent.trim());

test('alone: Start comes first, no badge says what the heading says, and the time is changed in the sheet that books', async () => {
  const book = sheets(), p = await jobs([row({ ...AT, notes: 'Fix the gate' })], { book });
  assert.deepEqual(labels(p), ['Start', 'Finish the job', 'Cancel the visit']);
  assert.match(p.act('status').className, /primary/);
  assert.doesNotMatch(p.act('complete').className, /primary/);
  assert.doesNotMatch(p.list.textContent, /Due soon|Open/);
  assert.equal(p.act('sched-edit').textContent, 'Change');
  assert.equal(form(p, 12), null, 'no second box for it');
  await p.click(p.act('sched-edit'));
  assert.deepEqual(book.did, [['when', 12]]);
  const on = await jobs([row({ ...AT, status: 'in_progress', of_estimate: true })], { book });
  assert.deepEqual(labels(on), ['Finish the job', 'Stop for today', 'Cancel the job']);
  assert.match(on.act('complete').className, /primary/);
  await on.click(on.act('pause'));
  assert.deepEqual(book.did[1], ['pause', 12], 'the work goes on another day');
});

test('alone: whoever presses Finish too early stops for today from there; what was not begun has nothing to stop', async () => {
  const book = sheets(), p = await jobs([row({ ...AT, status: 'in_progress' })], { book });
  await p.launch({ bucket: 'present', finish: 12 });
  const box = () => p.doc.querySelector('.zjobc-overlay');
  await p.click(box().querySelector('.zjobc-later'));
  assert.deepEqual([book.did, box(), p.to('zjob_worker_complete').length], [[['pause', 12]], null, 0]);
  const open = await jobs([row(AT)], { book });
  await open.click(open.act('complete'));
  assert.ok(open.doc.querySelector('.zjobc-overlay'));
  assert.equal(open.doc.querySelector('.zjobc-later'), null);
});

test('alone: a job without a day asks for one, from home too; what is over has nothing to move', async () => {
  const book = sheets(), p = await jobs([row()], { book });
  assert.match(p.list.textContent, /No day yet\s*Pick a day/);
  await p.launch({ project_id: 'P1', bucket: 'present', set_time: 12 });
  await p.launch({ project_id: 'P1', set_time: 'first' });
  assert.deepEqual(book.did, [['when', 12], ['when', 12]]);
  for (const status of ['done', 'cancelled']) {
    const over = await jobs([row({ ...AT, status })], { book });
    assert.equal(over.act('sched-edit'), null, status);
  }
  assert.equal((await jobs([row({ status: 'cancelled' })], { book })).act('sched-edit'), null);
});

test('alone: the second press takes the visit off, calendar and all', async () => {
  const book = sheets(), p = await jobs([row(AT)], { book });
  const x = () => p.list.querySelector('[data-status="cancelled"][data-act="status"]');
  await p.click(x());
  assert.deepEqual([book.did, x().textContent.trim()], [[], 'Press again to cancel it']);
  await p.click(x());
  await p.settle();
  assert.deepEqual([book.did, p.to('zjob_set_status').length], [[['off', 12]], 0]);
});

test('on a team the card is as it was', async () => {
  const p = await jobs([row(AT)], { solo: false, book: sheets() });
  assert.match(p.list.textContent, /Yours\s*Open.*Edit/);
  assert.deepEqual(labels(p), ['On my way', 'Running late', 'Mark my part complete', 'Cancel the job']);
  await p.click(p.act('sched-edit'));
  assert.equal(form(p, 12).hidden, false, 'the box in the card');
});

test('a job is cancelled by the second press, and the first one is forgotten', async () => {
  const p = await jobs([row()], { answers: { zjob_set_status: ok({}) } });
  const b = () => [...p.list.querySelectorAll('[data-act="status"]')].find((x) => x.getAttribute('data-status') === 'cancelled');
  assert.equal(b().textContent, 'Cancel the job');
  await p.click(b());
  assert.deepEqual([p.to('zjob_set_status').length, b().textContent], [0, 'Press again to cancel the job']);
  await p.click(b());
  await p.settle();
  assert.deepEqual(p.to('zjob_set_status').map((f) => f.status), ['cancelled']);
});
