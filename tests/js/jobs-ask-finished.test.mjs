/**
 * "Service finished?" after Done in the camera, on the page: when the server is asked, where the line stands, what a press
 * does and what Undo does; and the line and the mark on a Project that is a test.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/jobs-dom.mjs';

const APP = 'zorderz-apps/apps/jobs/assets/js/';
const PID = '01J8ZQ4T7M0000000000000001';
const TWO = '01J8ZQ4T7M0000000000000002';
const LINE = { job_id: 7, project_id: PID, text: 'At 12 Sample Street. Service finished?' };

function stage({ answer = () => ({ line: LINE }), yes = () => ({ message: 'Marked complete.', undo: true }), undo = () => ({ message: 'Undone.' }) } = {}) {
  const said = [];
  const posted = [];
  const errors = [];
  const refreshed = [];
  const reply = { zjob_ask_finished: answer, zjob_ask_finished_yes: yes, zjob_ask_finished_undo: undo };
  const p = page({
    scripts: [APP + 'ask-finished.js'],
    globals: {
      zjobAskFinished: { nonce: 'n1', words: { finished: 'Finished', undo: 'Undo' } },
      ZJOBProjects: { refresh: (id) => refreshed.push(id) },
      ZDZ: { ui: {
        ajax: async (a, d) => { posted.push([a, { ...d }]); return reply[a](d); },
        toast: (text, o = {}) => { const t = { text, ...o, el: { style: {} } }; said.push(t); return t; },
        toastError: (e) => errors.push(e.message),
      } },
    },
  });
  p.doc.body.innerHTML = '<div id="zcam-live"></div><div class="zprj-detail"><div class="zprj-slot" data-slot="ask"></div></div>';
  const det = p.doc.querySelector('.zprj-detail');
  det.getClientRects = () => (det.hidden ? [] : [1]);
  return Object.assign(p, {
    said, posted, errors, refreshed, det,
    asks: () => posted.filter((x) => x[0] === 'zjob_ask_finished'),
    done: (uids, reason = 'done') => p.tell('zcam_live_closed', { reason, capture_uids: uids }),
    photo: (uid, id) => p.tell('zcam_photo_saved', { media_id: id, _capture_uid: uid }),
    open: (id) => p.tell('zjob_project_drawn', { el: det, projectId: id, data: {} }),
  });
}

test('Done, with every photo saved: the server is asked once, with their ids in order', async () => {
  const p = stage();
  await p.photo('a', 11);
  await p.photo('b', 12);
  await p.done(['a', 'b']);
  assert.deepEqual(p.posted, [['zjob_ask_finished', { nonce: 'n1', media_ids: '11,12' }]]);
  assert.deepEqual([p.said[0].text, p.said[0].action], [LINE.text, 'Finished']);
  assert.equal(p.said[0].el.style.pointerEvents, 'none', 'a tap meant for what was there lands on nothing');
  await p.pass(900);
  assert.equal(p.said[0].el.style.pointerEvents, '');
});

test('photos that save after Done are waited for, and not for ever', async () => {
  const p = stage();
  await p.done(['a', 'b']);
  assert.equal(p.asks().length, 0);
  await p.photo('a', 11);
  await p.pass(3000);
  assert.equal(p.asks().length, 0, 'one is still on its way');
  await p.pass(6000);
  assert.deepEqual(p.asks().map((x) => x[1].media_ids), ['11']);
  const none = stage();
  await none.done(['a']);
  await none.pass(95000);
  await none.photo('a', 11);
  await none.pass(2000);
  assert.equal(none.posted.length, 0, 'too late: nothing');
});

test('only Done, with photos, by someone who is still there', async () => {
  for (const reason of ['close', 'back', 'stopped', 'closed']) {
    const p = stage();
    await p.photo('a', 11);
    await p.done(['a'], reason);
    assert.equal(p.posted.length, 0, reason);
  }
  const empty = stage();
  await empty.done([]);
  assert.equal(empty.posted.length, 0);
  const away = stage();
  await away.done(['a']);
  away.doc.visibilityState = 'hidden';
  await away.photo('a', 11);
  assert.equal(away.posted.length, 0, 'the page has gone');
  const again = stage();
  await again.done(['a']);
  again.doc.querySelector('#zcam-live').className = 'zcam-live-open';
  await again.photo('a', 11);
  assert.equal(again.posted.length, 0, 'back in the camera');
  const moved = stage();
  await moved.done(['a']);
  await moved.open(TWO);
  await moved.photo('a', 11);
  assert.equal(moved.posted.length, 0, 'in another Project since');
});

test('no line, a line that is none, or no answer: nothing is shown', async () => {
  for (const answer of [() => ({ line: null }), () => ({}), () => ({ line: { text: 'x', job_id: 0 } }), () => { throw new Error('no'); }]) {
    const p = stage({ answer });
    await p.photo('a', 11);
    await p.done(['a']);
    assert.deepEqual([p.said.length, p.errors.length], [0, 0]);
  }
  const kitless = page({ scripts: [APP + 'ask-finished.js'] });
  await kitless.tell('zcam_photo_saved', { media_id: 1, _capture_uid: 'a' });
  await kitless.tell('zcam_live_closed', { reason: 'done', capture_uids: ['a'] });
});

test('Finished, then Undo', async () => {
  const p = stage();
  await p.photo('a', 11);
  await p.done(['a']);
  p.said[0].onAction();
  await p.settle();
  assert.deepEqual(p.posted[1], ['zjob_ask_finished_yes', { nonce: 'n1', job_id: 7 }]);
  assert.deepEqual([p.said[1].text, p.said[1].action, p.refreshed], ['Marked complete.', 'Undo', [PID]]);
  p.said[1].onAction();
  await p.settle();
  assert.deepEqual(p.posted[2], ['zjob_ask_finished_undo', { nonce: 'n1', job_id: 7 }]);
  assert.deepEqual([p.said[2].text, p.refreshed.length], ['Undone.', 2]);
});

test('on the very Project, it stands in its place there; refused, it can be pressed again', async () => {
  let no = true;
  const p = stage({ yes: () => { if (no) { throw new Error('This job has changed since.'); } return { message: 'Marked complete.', undo: true }; } });
  await p.open(PID);
  await p.photo('a', 11);
  await p.done(['a']);
  assert.equal(p.said.length, 0);
  const box = p.doc.querySelector('.zprj-askbox');
  assert.equal(box.querySelector('p').textContent, LINE.text);
  await p.click(box.querySelector('button'));
  assert.deepEqual([p.errors, box.querySelector('button').disabled], [['This job has changed since.'], false]);
  no = false;
  await p.click(box.querySelector('button'));
  assert.deepEqual([p.doc.querySelector('.zprj-askbox'), p.said[0].text], [null, 'Marked complete.']);
});

/* ── A Project that is a test ── */
function marks(t, answer) {
  const posted = [];
  const p = page({ scripts: [APP + 'project-test.js'], globals: { zjobProjects: { nonce: 'n1' }, ZDZ: { ui: { ajax: async (a, d) => { posted.push([a, { ...d }]); return answer(d); } } } } });
  p.doc.body.innerHTML = '<div class="zprj-detail"><div class="zprj-slot" data-slot="ask"></div></div>';
  p.tell('zjob_project_drawn', { el: p.doc.querySelector('.zprj-detail'), projectId: PID, data: { test: t } });
  return Object.assign(p, { posted, slot: p.doc.querySelector('.zprj-slot'), press: (act) => p.click(p.doc.querySelector(`[data-test-act="${act}"]`)) });
}

test('a test Project says that it is one; an ordinary one says nothing to who cannot mark it', async () => {
  const own = marks({ line: 'Your test <b>project</b>.', can_mark: false, marked: 0, accounts: [] });
  assert.equal(own.slot.textContent, 'Your test <b>project</b>.', 'as text');
  assert.equal(own.doc.querySelectorAll('button').length, 0);
  assert.equal(marks(null).slot.childNodes.length, 0);
});

test('an administrator marks one, after being told what that opens, and takes it off again', async () => {
  const p = marks({ line: '', can_mark: true, marked: 0, accounts: [{ id: 77, name: 'Viewer <Example>' }] }, (d) => ({ test: { line: 'Marked as a test.', can_mark: true, marked: d.account, accounts: [{ id: 77, name: 'Viewer' }] } }));
  await p.press('ask');
  assert.equal(p.posted.length, 0, 'the first press only asks');
  assert.match(p.slot.textContent, /see its photos as they are/);
  await p.press('no');
  assert.equal(p.posted.length, 0);
  await p.press('ask');
  await p.press('on');
  assert.deepEqual(p.posted, [['zjob_project_test_mark', { nonce: 'n1', project_id: PID, account: 77 }]]);
  assert.match(p.slot.textContent, /Marked as a test\./);
  await p.press('ask');
  await p.press('off');
  assert.deepEqual(p.posted[1][1].account, 0);
});

test('of two accounts the chosen one; and a refusal is said', async () => {
  const p = marks({ line: '', can_mark: true, marked: 0, accounts: [{ id: 77, name: 'One' }, { id: 78, name: 'Two' }] }, () => { throw new Error('That project is not available.'); });
  await p.press('ask');
  p.doc.querySelector('[data-test-for]').value = '78';
  await p.press('on');
  assert.equal(p.posted[0][1].account, 78);
  assert.match(p.slot.textContent, /That project is not available\./);
});
