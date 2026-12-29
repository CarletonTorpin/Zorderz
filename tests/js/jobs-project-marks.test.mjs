/**
 * "Mark installed", closing out, and the progress bar on an opened Project: what each form sends, what it does not send twice
 * or without a day, and that nothing is drawn over somebody who is filling one in.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/jobs-dom.mjs';

const APP = 'zorderz-apps/apps/jobs/assets/js/';
const PID = '01J8ZQ4T7M0000000000000001';
const ok = (data) => ({ success: true, data });
const MARK = { said: '', can_mark: true, can_undo: false, today: '2026-11-29', token: 'open||', words: { mark: 'Mark installed', day: 'Installed on', badDay: 'Pick the day.', save: 'Save', cancel: 'Cancel', undo: 'Undo', saving: 'Saving' } };
const CLOSE = { said: '', can_close: true, can_reopen: false, now: 'Not marked installed.', day: '', today: '2026-11-29', token: 'open||', history: ['Fri Nov 27 · Alex · Reopened'],
  reasons: [{ key: 'finished_receipt', label: 'Installed, receipt', day: true, on: false }, { key: 'finished_no_receipt', label: 'Installed, no receipt', day: true, on: true }, { key: 'cancelled', label: 'Cancelled', day: false, on: false }],
  words: { close: 'Close out', why: 'Why?', pick: 'Pick a reason.', day: 'Installed on', badDay: 'Pick the day.', save: 'Close it out', cancel: 'Cancel', reopen: 'Reopen', saving: 'Saving', history: 'History' } };
const BAR = { steps: [{ key: 'quote', label: 'Quote', at: 'done', note: 'Sent Thu Oct 1' }, { key: 'accepted', label: 'Accepted', at: 'now', note: '' }], off: '', title: 'Where this project is', said: { done: 'done', now: 'next' } };

async function opened(parts, answers = {}) {
  let now = parts;
  const p = page({ scripts: [APP + 'part-progress.js', APP + 'part-install.js', APP + 'part-closeout.js', APP + 'projects.js'], globals: { zjobProjects: { ajaxurl: '/ajax', nonce: 'n1' } },
    answers: { zdz_jobs_projects_list: ok({ rows: [{ id: PID, code: 'P-1', customer: 'Casey Exampleton', status: 'open', install: {}, orders: {} }], follow: null }),
      zdz_jobs_project_detail: () => ok({ project: { id: PID, code: 'P-1', status: 'open', customer_name: 'Casey Exampleton' }, install: {}, jobs: [], people: [], parts: now }), ...answers } });
  p.doc.body.innerHTML = '<div class="zprj" id="zjob-projects"><div class="zprj-bar"><input class="zprj-search"></div><div class="zprj-list"></div><div class="zprj-detail" hidden></div><div class="zprj-desk" hidden></div></div>';
  await p.tell('zdz_widgets_rendered');
  await p.click(p.doc.querySelector('.zprj-card'));
  p.q = (s) => p.doc.querySelector('.zprj-detail').querySelector(s);
  p.now = (x) => { now = x; };
  // what the browser does with a radio button
  p.doc.querySelectorAll('input[type="radio"]').forEach((r) => { r.checked = r.getAttribute('checked') !== null; });
  p.choose = async (key) => { p.doc.querySelectorAll('input[type="radio"]').forEach((r) => { r.checked = r.getAttribute('value') === key; }); const r = p.q('input[value="' + key + '"]'); r.dispatchEvent({ type: 'change', target: r }); await p.settle(); };
  // the form reads its choice once it is drawn, before this page could say which one is checked
  const first = p.q('input[type="radio"]');
  if (first) { first.dispatchEvent({ type: 'change', target: first }); }
  return p;
}

test('the bar says each step, its day, and its state in words', async () => {
  const p = await opened({ progress: BAR });
  assert.equal(p.q('.zprj-bar-steps').textContent, 'Quote: doneSent Thu Oct 1Accepted: next');
  assert.equal(p.q('[aria-current="step"]').getAttribute('data-step'), 'accepted');
  const off = await opened({ progress: { steps: [], off: 'Called off: every part of this project was cancelled.' } });
  assert.match(off.q('.zprj-part').textContent, /Called off/);
});

test('Mark installed asks for the day, sends it once with what the screen showed, and reads the Project again', async () => {
  let answer;
  const p = await opened({ install: MARK }, { zjob_project_mark_installed: () => answer });
  assert.equal(p.q('.zprj-mark-form').hidden, true);
  await p.click(p.q('[data-mark="open"]'));
  assert.deepEqual([p.q('.zprj-mark-form').hidden, p.q('.zprj-mark input').value, p.doc.activeElement.tagName], [false, '2026-11-29', 'INPUT']);
  p.q('.zprj-mark input').value = '2026-11-30';
  await p.click(p.q('[data-mark="save"]'));
  assert.deepEqual([p.to('zjob_project_mark_installed').length, p.q('.zprj-mark .zprj-msg').textContent], [0, 'Pick the day.'], 'not a day to come');
  p.q('.zprj-mark input').value = '2026-11-20';
  answer = { success: false, data: { message: 'This project changed since you opened it.' } };
  await p.click(p.q('[data-mark="save"]'));
  assert.deepEqual(p.to('zjob_project_mark_installed')[0], { action: 'zjob_project_mark_installed', nonce: 'n1', project_id: PID, on: '2026-11-20', expect: 'open||' });
  assert.deepEqual([p.q('.zprj-mark .zprj-msg').textContent, p.q('.zprj-mark input').value], ['This project changed since you opened it.', '2026-11-20'], 'a refusal is said, and the day that was picked stays');
  answer = ok({ id: PID });
  p.now({ install: { ...MARK, said: 'Marked installed Fri Nov 20 by Alex', can_mark: false, can_undo: true, token: 'open|2026-11-20|' } });
  await p.click(p.q('[data-mark="save"]'));
  assert.match(p.q('.zprj-mark').textContent, /Marked installed Fri Nov 20 by Alex/);
  p.now({ install: MARK });
  await p.click(p.q('[data-mark="undo"]'));
  assert.deepEqual([p.to('zjob_project_mark_installed').at(-1).on, p.to('zjob_project_mark_installed').at(-1).expect], ['undo', 'open|2026-11-20|']);
});

test('a second press while the first is on its way sends nothing', async () => {
  const p = await opened({ install: { ...MARK, can_mark: false, can_undo: true, said: 'Marked' } }, { zjob_project_mark_installed: ok({}) });
  let go;
  const real = p.w.fetch;
  p.w.fetch = (u, o) => new Promise((r) => { go = () => r(real(u, o)); });
  p.click(p.q('[data-mark="undo"]'));
  const first = go;
  p.click(p.q('[data-mark="undo"]'));
  await p.settle();
  assert.equal(go, first);
  p.w.fetch = real;
  go();
  await p.settle();
  assert.equal(p.to('zjob_project_mark_installed').length, 1);
});

test('nothing is drawn over a form somebody opened; closed, the page may read again', async () => {
  const p = await opened({ install: MARK });
  await p.click(p.q('[data-mark="open"]'));
  p.now({ install: { ...MARK, said: 'other' } });
  await p.tell('visibilitychange');
  assert.equal(p.q('.zprj-mark-form').hidden, false);
  await p.click(p.q('[data-mark="cancel"]'));
  await p.tell('visibilitychange');
  assert.match(p.q('.zprj-mark').textContent, /other/);
});

test('closing out: the reason, and the day only where it is asked', async () => {
  const p = await opened({ closeout: CLOSE }, { zjob_project_close_out: ok({ id: PID }) });
  await p.click(p.q('[data-close="open"]'));
  assert.equal(p.q('.zprj-close-day').hidden, false);
  await p.click(p.q('[data-close="save"]'));
  assert.deepEqual([p.to('zjob_project_close_out').length, p.q('.zprj-close .zprj-msg').textContent, p.q('.zprj-close-day input').value], [0, 'Pick the day.', ''], 'no day is filled in, and none is sent');
  await p.choose('cancelled');
  assert.equal(p.q('.zprj-close-day').hidden, true);
  await p.click(p.q('[data-close="save"]'));
  assert.deepEqual(p.to('zjob_project_close_out')[0], { action: 'zjob_project_close_out', nonce: 'n1', project_id: PID, reason: 'cancelled', expect: 'open||' });
  const q = await opened({ closeout: { ...CLOSE, day: '2026-11-12' } }, { zjob_project_close_out: ok({ id: PID }) });
  await q.click(q.q('[data-close="open"]'));
  await q.choose('finished_receipt');
  await q.click(q.q('[data-close="save"]'));
  assert.deepEqual([q.to('zjob_project_close_out')[0].reason, q.to('zjob_project_close_out')[0].day], ['finished_receipt', '2026-11-12'], 'the day of the receipt is offered');
});

test('reopening, the history, and somebody who only reads', async () => {
  const p = await opened({ closeout: { ...CLOSE, said: 'Closed out Fri Nov 27: Cancelled (Morgan)', can_close: false, can_reopen: true, token: 'open||cancelled' } }, { zjob_project_close_out: ok({ id: PID }) });
  assert.match(p.q('.zprj-close-log').textContent, /History \(1\)Fri Nov 27 · Alex · Reopened/);
  await p.click(p.q('[data-close="reopen"]'));
  assert.deepEqual([p.to('zjob_project_close_out')[0].reason, p.to('zjob_project_close_out')[0].expect], ['reopen', 'open||cancelled']);
  const r = await opened({ closeout: { said: 'Closed out Fri Nov 27: Cancelled (Morgan)', can_close: false, can_reopen: false } });
  assert.deepEqual([r.q('.zprj-close').textContent.trim(), r.q('[data-close]')], ['Closed out Fri Nov 27: Cancelled (Morgan)', null]);
});
