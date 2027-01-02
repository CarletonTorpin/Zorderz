/*
 * One question when the first job is started (zorderz-apps/apps/hours/assets/by-job.js): may Start and Finish keep the hours? Each
 * answer is taken as it is given, and nobody is asked twice. And one where a clock was never stopped: when did you finish?
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/mini-dom.mjs';

const C = { title: 'Keep track of your hours?', says: 'Start and Finish write the time down.', why: 'So you see how long a job took.', no: 'No', yes: 'Yes', done: 'Your clock is running.', path: 'hours/by-job', ask: '1', on: '',
  when: 'When did you finish?', at: 'I finished at', set: 'So your hours are right.', first: 'Type the time you finished.', later: 'Later', save: 'Save', over: 'The job is done', goes: 'Not done yet' };
function site(cfg = C, open = null) {
  const sent = [], said = [], asked = [], over = [];
  const p = page({ globals: { zdzData: {}, zhrByJob: { ...cfg }, showToast: (t) => said.push(t) } });
  p.run('zorderz/assets/js/zdz-kit.js');
  p.win.ZDZ.ui.rest = async (path, q) => {
    if (path === 'hours/by-job') { sent.push([path, q.body.on, q.body.job]); return {}; }
    asked.push([path, q ? { ...q.body } : null]);
    return path.endsWith('/open') ? { open } : { says: 'Saved: 3 h 15 min.' };
  };
  p.doc.addEventListener('zjob_over', (e) => over.push({ ...e.detail }));
  p.run('zorderz-apps/apps/hours/assets/by-job.js');
  const start = async (job) => { p.doc.dispatchEvent(new p.win.CustomEvent('zjob_started', { detail: { job } })); await p.after(400); };
  const press = async (t) => { [...p.doc.querySelectorAll('.zdz-sheet button')].find((b) => b.textContent === t).click(); await p.after(400); };
  return { p, sent, said, asked, over, start, press, sheet: () => [...p.doc.querySelectorAll('.zdz-sheet')].pop(), open: () => p.doc.querySelectorAll('.zdz-sheet').length };
}

test('the first start asks, with the reason, and the clock runs from there on a yes', async () => {
  const s = site();
  await s.start(7);
  assert.match(s.p.doc.querySelector('.zdz-sheet').textContent, /Keep track of your hours\?.*Start and Finish write the time down\..*So you see how long a job took\./s);
  await s.press('Yes');
  assert.deepEqual([s.sent, s.said], [[['hours/by-job', true, 7]], ['Your clock is running.']]);
  await s.start(8);
  assert.equal(s.open(), 0, 'asked once');
});

test('a no is kept too; without a job, or once it was answered, nothing is asked', async () => {
  const s = site();
  await s.start(7);
  await s.press('No');
  assert.deepEqual([s.sent, s.said], [[['hours/by-job', false, 7]], []]);
  const none = site();
  await none.start(undefined);
  assert.equal(none.open(), 0);
  const known = site({ ...C, ask: '' });
  await known.start(7);
  assert.deepEqual([known.open(), known.asked], [0, []], 'the server hands over no question once there is an answer');
});

const YESTERDAY = { id: 3, job: 7, says: 'You started at 2:10 pm on Thu Dec 31 (Riley Reed), and the clock is still running.' };
const ON = { ...C, ask: '', on: '1' };

test('a clock nobody stopped: the line on home asks when, and the button says what became of the job', async () => {
  const s = site(ON, YESTERDAY);
  let drawn = 0;
  s.p.win.ZDZHome = { load: () => { drawn++; } };
  s.p.doc.dispatchEvent(new s.p.win.CustomEvent('zhr_finish'));
  await s.p.after(50);
  assert.match(s.sheet().textContent, /When did you finish\?.*You started at 2:10 pm.*I finished at.*Not done yet.*The job is done/s);
  await s.press('The job is done');
  assert.match(s.sheet().textContent, /Type the time you finished\./);
  assert.equal(s.asked.length, 1, 'nothing is made up');
  s.sheet().querySelector('input').value = '17:25';
  await s.press('Not done yet');
  await s.p.after(400);
  assert.deepEqual(s.asked[1], ['hours/by-job/finish', { id: 3, time: '17:25' }]);
  assert.deepEqual([s.said, s.over, drawn, s.open()], [['Saved: 3 h 15 min.'], [{ job: 7, done: false, home: true }], 1, 0]);
});

test('it is asked behind the next Start too; a clock without a job is only saved, and with none open nothing is asked', async () => {
  const s = site(ON, YESTERDAY);
  await s.start(8);
  s.sheet().querySelector('input').value = '17:25';
  await s.press('The job is done');
  await s.p.after(400);
  assert.deepEqual(s.over, [{ job: 7, done: true, home: false }], 'they just began another job');
  const own = site(ON, { ...YESTERDAY, job: 0 });
  await own.start(8);
  assert.match(own.sheet().textContent, /Later.*Save$/s);
  own.sheet().querySelector('input').value = '17:25';
  await own.press('Save');
  await own.p.after(400);
  assert.deepEqual([own.asked.length, own.over], [2, []]);
  const none = site(ON);
  await none.start(8);
  assert.equal(none.open(), 0);
});
