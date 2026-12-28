/*
 * The time on a job's card: set by whoever may, asked about by whoever does the job when somebody else set it, and
 * answered there, too.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/jobs-dom.mjs';

const APP = 'zorderz-apps/apps/jobs/assets/js/';
const ok = (data) => ({ success: true, data });
const no = (message) => ({ success: false, data: { message } });
const WAS = { label: 'Wed Oct 14, 2 to 4 PM' };
const WANTS = { label: 'Fri Oct 16, 1 to 3 PM' };
const row = (over = {}) => ({ id: 12, status: 'open', component: 'service', customer_name: 'Casey Exampleton', customer_address: '', assignee_name: 'Sam Example', creator_name: 'Jordan Example', is_mine: true, photos: 0, scheduled_appt_id: 5, scheduled_start_utc: '2026-10-14 14:00:00', scheduled_tz: 'UTC', can_schedule: false, asks: true, time_set: 'Jordan Example set this time.', ask: null, ...over });
const ask = (over = {}) => ({ id: 7, kind: 'move', status: 'open', who: 'Sam <Example>', was: WAS, wants: WANTS, note: 'The parts come at noon', mine: false, can_answer: true, ...over });

async function card(over, answers = {}) {
  const p = page({ scripts: [APP + 'photos.js', APP + 'widget.js'], answers: { zjob_list: () => ok({ jobs: [row(over)] }), ...answers }, globals: { zjobWidget: { ajaxurl: '/ajax', nonce: 'n1' }, zdzMapsUrl: () => '', zdzData: { apps: [] }, Bridge: { loadApp() {} }, zjobPhotos: { ajaxurl: '/ajax', nonce: 'n1' } } });
  p.doc.body.innerHTML = '<div id="zjob-widget" data-can-handoff="0"><div id="zjob-list"></div></div>';
  await p.tell('zdz_widgets_rendered');
  p.list = p.doc.getElementById('zjob-list');
  p.act = (a) => p.list.querySelector('[data-act="' + a + '"]');
  return p;
}

test('a time somebody else set: who set it, and a way to ask', async () => {
  const p = await card({}, { zjob_time_ask: ok({ id: 12 }) });
  assert.match(p.list.textContent, /Jordan Example set this time\./);
  assert.match(p.act('sched-edit').textContent, /Ask for another time/);
  assert.equal(p.act('sched-save'), null, 'nothing to save a time with');
  const form = p.list.querySelector('.zjob-ask-form');
  assert.equal(form.hidden, true);
  await p.click(p.act('sched-edit'));
  assert.equal(form.hidden, false);
  assert.equal(form.querySelector('.zjob-sched-input').value, '2026-10-14T14:00', 'from the time it has');
  form.querySelector('.zjob-sched-input').value = '2026-10-16T13:00';
  form.querySelector('.zjob-ask-why').value = ' The parts come at noon ';
  await p.click(p.act('ask-send'));
  await p.settle();
  const [sent] = p.to('zjob_time_ask');
  assert.deepEqual([sent.id, sent.op, sent.start_local, sent.note], ['12', 'ask', '2026-10-16T13:00', 'The parts come at noon']);
  assert.equal(p.to('zjob_set_schedule').length, 0);
  assert.ok(p.to('zjob_list').length > 1, 'the list is read again');
});

test('whoever may set it edits it as before, and one without a time is set', async () => {
  const p = await card({ can_schedule: true, asks: false, time_set: '' });
  assert.match(p.act('sched-edit').textContent, /Edit/);
  assert.ok(p.act('sched-save'));
  assert.ok(p.act('sched-clear'));
  assert.equal((await card({ can_schedule: true, asks: false, time_of_project: true })).act('sched-clear'), null, 'the visit of a whole project is taken off in the Schedule');
  assert.equal(p.list.querySelector('.zjob-ask-form'), null);
  const none = await card({ can_schedule: true, asks: false, scheduled_appt_id: 0, scheduled_start_utc: '' });
  assert.match(none.act('sched-edit').textContent, /Set time/);
});

test('an open ask: their own can be taken back', async () => {
  const p = await card({ ask: ask({ mine: true, can_answer: false }) }, { zjob_time_ask: ok({ id: 12 }) });
  assert.match(p.list.textContent, /You asked for Fri Oct 16, 1 to 3 PM.*Until somebody says yes, it stays at Wed Oct 14, 2 to 4 PM\./);
  assert.equal(p.act('sched-edit'), null, 'not asked twice');
  assert.equal(p.act('ask-yes'), null);
  await p.click(p.act('ask-back'));
  await p.settle();
  assert.deepEqual([p.to('zjob_time_ask')[0].op, p.to('zjob_time_ask')[0].ask_id], ['back', '7']);
});

test('whoever may answer says yes, or no with a word why; a refusal stands where they pressed', async () => {
  let answer = no('Alex Example has said yes already.');
  const p = await card({ can_schedule: true, asks: false, is_mine: false, ask: ask() }, { zjob_time_ask: () => answer });
  const box = p.list.querySelector('.zjob-ask');
  assert.match(box.textContent, /Sam <Example> asks for Fri Oct 16, 1 to 3 PM.*Instead of Wed Oct 14, 2 to 4 PM.*“The parts come at noon”/);
  assert.equal(p.act('sched-edit') !== null, true, 'they may also move it themselves');
  await p.click(p.act('ask-yes'));
  await p.settle();
  assert.equal(box.querySelector('.zjob-ask-err').textContent, 'Alex Example has said yes already.');
  assert.equal(p.act('ask-yes').disabled, false);
  answer = ok({ id: 12 });
  await p.click(p.act('ask-no'));
  assert.deepEqual([box.querySelector('.zjob-ask-yesno').hidden, box.querySelector('.zjob-ask-no').hidden], [true, false]);
  await p.click(p.act('ask-no-back'));
  assert.deepEqual([box.querySelector('.zjob-ask-yesno').hidden, box.querySelector('.zjob-ask-no').hidden], [false, true], 'pressed by mistake');
  await p.click(p.act('ask-no'));
  assert.equal(p.to('zjob_time_ask').length, 1, 'not sent yet');
  box.querySelector('.zjob-ask-no input').value = 'Away then';
  await p.click(p.act('ask-no-go'));
  await p.settle();
  const sent = p.to('zjob_time_ask')[1];
  assert.deepEqual([sent.op, sent.ask_id, sent.note], ['no', '7', 'Away then']);
  const off = await card({ can_schedule: true, asks: false, ask: ask({ kind: 'cancel', wants: null }) });
  assert.match(off.list.querySelector('.zjob-ask').textContent, /asks to have this taken off the calendar/);
});

test('the words are the site\'s own', async () => {
  const p = page({ scripts: [APP + 'photos.js', APP + 'widget.js'], answers: { zjob_list: () => ok({ jobs: [row({ ask: ask() })] }) }, globals: { zjobWidget: { ajaxurl: '/ajax', nonce: 'n1', words: { asks: '%2$s: %1$s fragt', yes: 'Ja' } }, zdzMapsUrl: () => '', zdzData: { apps: [] }, Bridge: { loadApp() {} }, zjobPhotos: { ajaxurl: '/ajax', nonce: 'n1' } } });
  p.doc.body.innerHTML = '<div id="zjob-widget" data-can-handoff="0"><div id="zjob-list"></div></div>';
  await p.tell('zdz_widgets_rendered');
  assert.match(p.doc.getElementById('zjob-list').textContent, /Fri Oct 16, 1 to 3 PM: Sam <Example> fragt.*Ja/);
});
