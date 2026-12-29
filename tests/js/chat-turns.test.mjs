/*
 * The chat page around a running answer (zorderz-apps/apps/analytics/assets/js/chat.js): the Stop button, messages typed
 * while an answer is being written, the time and the day of each message, favorite questions, and what is kept about the
 * person. The shipped scripts run against a small stand-in for the page.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/chat-page.mjs';

const running = { ok: true, status: 'running' };
const done = (answer, session = 9) => ({ ok: true, status: 'done', result: { ok: true, answer, verdict: 'ok', session_id: session } });
const type = async (p, words) => { p.input().value = words; p.doc.getElementById('zana-form').fire('submit'); await p.settle(); };
const mine = (p) => p.box().querySelectorAll('.zana-msg-user').filter((n) => !n.classList.contains('zana-waiting')).map((n) => (n.querySelector('.zana-msg-text') || n).textContent);
const waits = (p) => p.box().querySelectorAll('.zana-waiting');

test('Stop ends the turn: what was written so far stays, and the next question can be asked at once', async () => {
  const p = page({ 'POST /chat/enqueue': [{ ok: true, job: 5 }, { ok: true, job: 6 }], 'GET /turn/5': [running, { ok: true, status: 'running', partial: 'May went well' }],
    'POST /turn/5/stop': [{ stopped: true, answer: 'May went well\n\nStopped.' }], 'GET /turn/6': [done('June went better.')] });
  await p.ask('How did May go?');
  await p.poll();
  await p.press('Stop this answer');
  assert.equal(p.bubble(), null);
  assert.equal(p.answers().length, 1);
  assert.match(p.answers()[0].textContent, /^May went well\s*Stopped\./);
  await p.poll();
  assert.equal(p.answers().length, 1, 'nothing more is drawn for a stopped turn');
  await type(p, 'How did June go?');
  await p.poll();
  assert.match(p.answers()[1].textContent, /^June went better\./);
});

test('a turn that had ended when Stop was pressed shows its answer; a refusal gives the button back', async () => {
  let p = page({ 'POST /chat/enqueue': [{ ok: true, job: 5 }], 'GET /turn/5': [running, done('All of it.')], 'POST /turn/5/stop': [{ stopped: false }] });
  await p.ask('How did May go?');
  await p.press('Stop this answer');
  await p.poll();
  assert.match(p.answers()[0].textContent, /^All of it\./);

  p = page({ 'POST /chat/enqueue': [{ ok: true, job: 5 }], 'GET /turn/5': [running], 'POST /turn/5/stop': [new Error('No connection.')] });
  await p.ask('How did May go?');
  await p.press('Stop this answer');
  assert.deepEqual(p.toasts, ['No connection.']);
  assert.equal(p.button('Stop this answer').disabled, false);
});

test('there is no Stop where the turn cannot be reached: an answer in one request, and Privacy View', async () => {
  const p = page({ 'POST /chat/enqueue': [{ ok: false }], 'POST /chat': [() => new Promise(() => {})] });
  await p.ask('How did May go?');
  assert.ok(p.bubble());
  assert.equal(p.button('Stop this answer'), undefined);
});

test('messages typed during an answer wait, in order, and go one after the other', async () => {
  const p = page({ 'POST /chat/enqueue': [{ ok: true, job: 5 }, { ok: true, job: 6 }, { ok: true, job: 7 }], 'GET /turn/5': [running, done('One.')], 'GET /turn/6': [running, done('Two.')], 'GET /turn/7': [done('Three.')] });
  await p.ask('First');
  await type(p, 'Second');
  await type(p, 'Third');
  assert.equal(p.input().value, '', 'the box is free again');
  assert.deepEqual(waits(p).map((n) => n.querySelector('.zana-waiting-text').textContent), ['Second', 'Third']);
  assert.equal(p.sent.filter((b) => b && b.message).length, 1, 'only the first was sent');
  await p.poll();
  assert.deepEqual(waits(p).map((n) => n.querySelector('.zana-waiting-text').textContent), ['Third']);
  await p.poll();
  assert.deepEqual(p.sent.filter((b) => b && b.message).map((b) => b.message), ['First', 'Second', 'Third']);
  assert.equal(p.answers().length, 3);
  assert.equal(waits(p).length, 0);
});

test('a waiting message can be taken back; a fourth stays in the box; another chat gives them all back', async () => {
  const p = page({ 'POST /chat/enqueue': [{ ok: true, job: 5 }], 'GET /turn/5': [running] });
  await p.ask('First');
  await type(p, 'Second');
  await p.press('Take back');
  assert.equal(p.input().value, 'Second');
  assert.equal(waits(p).length, 0);

  await type(p, 'Second');
  await type(p, 'Third');
  await type(p, 'Fourth');
  await type(p, 'Fifth');
  assert.equal(waits(p).length, 3);
  assert.equal(p.input().value, 'Fifth', 'typed words are never lost');
  assert.match(p.toasts.pop(), /still in the box/);

  await p.press('New chat');
  assert.equal(p.input().value, 'Fifth\nSecond\nThird\nFourth');
  assert.equal(p.sent.filter((b) => b && b.message).length, 1, 'nothing goes to another chat');
});

test('each message has its time, and a day is named where the chat goes on to it', async () => {
  const at = (days) => new Date(Date.now() - days * 86400000).toISOString();
  const p = page({ 'GET /session/9': [{ session_id: 9, messages: [
    { id: 1, role: 'user', body: 'Old', created_at: at(400) }, { id: 2, role: 'assistant', body: 'Old answer', created_at: at(400) },
    { id: 3, role: 'user', body: 'Yesterday', created_at: at(1) }, { id: 4, role: 'assistant', body: 'Yes.', created_at: at(1) },
  ] }] }, { chat: { locale: 'en-US' } });
  p.win.ZanaChat.open({ session: 9 });
  await p.settle();
  const days = p.box().querySelectorAll('.zana-day').map((n) => n.textContent);
  assert.equal(days.length, 2);
  assert.match(days[0], /\d{4}/, 'another year is named');
  assert.equal(days[1], 'Yesterday');
  assert.equal(p.box().querySelectorAll('.zana-time').length, 4);
  assert.match(p.box().querySelectorAll('.zana-time')[0].textContent, /^\d{1,2}:\d{2}\s?[AP]M$/);
});

test('a question gets a star, a favorite is offered over an empty chat, and it is asked with one press', async () => {
  const kept = { id: 'aaaaaaaaaaaa', text: 'How did May go?' };
  const p = page({ 'GET /favorites': [{ favorites: [] }], 'POST /favorites': [{ favorite: kept }], 'DELETE /favorites/aaaaaaaaaaaa': [{ removed: true }],
    'POST /chat/enqueue': [{ ok: true, job: 5 }], 'GET /turn/5': [done('Well.')] }, { chat: { features: { favorites: true } } });
  await p.ask('How did  May go?');
  await p.poll();
  const star = p.box().querySelector('.zana-star');
  assert.equal(star.getAttribute('aria-pressed'), 'false');
  star.click();
  await p.settle();
  assert.equal(star.getAttribute('aria-pressed'), 'true', 'the same question, however it was spaced');
  await p.press('New chat');
  const fav = p.box().querySelector('.zana-fav');
  assert.equal(fav.textContent, 'How did May go?');
  fav.click();
  await p.settle();
  assert.equal(mine(p).length, 1);
  assert.equal(p.asked.filter((k) => k === 'GET /favorites').length, 1, 'read once');
  p.box().querySelector('.zana-star').click();
  await p.settle();
  assert.equal(p.asked.at(-1), 'DELETE /favorites/aaaaaaaaaaaa');
});

test('About you: a sentence is added, and all of them go after a question', async () => {
  const p = page({ 'GET /memory': [{ enabled: true, sentences: [] }], 'POST /memory': [{ sentence: { id: 1, text: 'Likes short answers' } }], 'DELETE /memory': [{ deleted: 1 }] },
    { chat: { features: { memory: true, memoryAdd: true, memoryDelete: true } } });
  await p.press('About you');
  const box = p.sheets[0].body;
  const all = box.querySelector('.zana-mem-all');
  assert.equal(all.hidden, true, 'nothing to delete');
  const ta = box.querySelector('textarea');
  ta.value = 'Likes short answers';
  box.querySelector('form').fire('submit');
  await p.settle();
  assert.equal(ta.value, '');
  assert.equal(box.querySelectorAll('.zana-mem-item').length, 1);
  assert.equal(all.hidden, false);
  all.click();
  await p.settle();
  assert.ok(!p.asked.includes('DELETE /memory'), 'it asks first');
  assert.match(box.querySelector('.zana-mem-status').textContent, /cannot be undone/);
  all.click();
  await p.settle();
  assert.ok(p.asked.includes('DELETE /memory'));
  assert.equal(box.querySelectorAll('.zana-mem-item').length, 0);
  assert.equal(all.hidden, true);
});
