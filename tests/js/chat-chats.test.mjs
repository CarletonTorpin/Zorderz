/*
 * The person's own chats in the chat page (zorderz-apps/apps/analytics/assets/js/chat.js): the list a page at a time, the
 * search, pinning, renaming, and deleting one or many after a question; a link in an answer that opens an earlier chat;
 * and Privacy View, which reads its list and changes nothing.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/chat-page.mjs';

const chat = (id, title, more = {}) => Object.assign({ id, title, updated_at: '2026-05-04 10:30:00', pinned: false }, more);
const ON = { chat: { features: { chatList: true } } };
const open = async (replies, opts = ON) => { const p = page(replies, opts); await p.press('Chats'); p.list = p.sheets[0].body; return p; };
const names = (p) => p.list.querySelectorAll('.zana-chat-row-title').map((n) => n.textContent);
const menu = async (p, i) => { p.list.querySelectorAll('.zana-chat-menu')[i].click(); await p.settle(); };
const press = async (p, words) => { const b = p.list.querySelectorAll('button').find((x) => x.textContent === words); assert.ok(b, words); b.click(); await p.settle(); };

test('a page at a time, the pinned ones marked, and more on a press', async () => {
  const p = await open({ 'GET /sessions?offset=0': [{ sessions: [chat(1, 'Prices', { pinned: true }), chat(2, 'May')], more: true }], 'GET /sessions?offset=2': [{ sessions: [chat(3, 'April')], more: false }] });
  assert.deepEqual(names(p), ['Prices', 'May']);
  assert.equal(p.list.querySelectorAll('.zana-chat-pin').length, 1);
  await press(p, 'Show more');
  assert.deepEqual(names(p), ['Prices', 'May', 'April']);
  assert.equal(p.list.querySelector('.zana-chats-more').hidden, true);
});

test('each chat says its day and time in words', async () => {
  const at = (ms) => new Date(ms).toISOString().replace(/\.\d+Z$/, '+00:00');
  const now = Date.now();
  const p = await open({ 'GET /sessions?offset=0': [{ sessions: [chat(1, 'New', { updated_at: at(now - 5000) }), chat(2, 'Old', { updated_at: '2020-05-04T10:30:00+00:00' })], more: false }] });
  const said = p.list.querySelectorAll('.zana-chat-row-meta').map((n) => n.textContent);
  assert.equal(said[0], 'Just now');
  assert.match(said[1], /2020.*, \d{1,2}[:.]\d{2}/);
  assert.doesNotMatch(said[1], /T10|2020-05/);
});

test('a search shows where the words were said, and an older search\'s late answer is not drawn', async () => {
  let late;
  const p = await open({ 'GET /sessions?offset=0': [{ sessions: [chat(1, 'Prices')], more: false }], 'GET /sessions?offset=0&search=wh': [() => new Promise((r) => { late = r; })],
    'GET /sessions?offset=0&search=white%20paint': [{ sessions: [chat(4, 'Colors', { said: '…the white paint…' })], more: false }], 'GET /sessions?offset=0&search=zzz': [{ sessions: [], more: false }] });
  const find = p.list.querySelector('.zana-chats-find');
  const type = async (w) => { find.value = w; find.fire('input'); await p.poll(); };
  await type('wh');
  await type('white paint');
  late({ sessions: [chat(1, 'Prices')], more: false });
  await p.settle();
  assert.deepEqual(names(p), ['Colors']);
  assert.equal(p.list.querySelector('.zana-chat-row-said').textContent, '…the white paint…');
  await type('zzz');
  assert.equal(p.list.querySelector('.zana-mem-empty').textContent, 'No chat holds those words.');
});

test('a chat gets another name and a pin', async () => {
  const p = await open({ 'GET /sessions?offset=0': [{ sessions: [chat(1, 'Prices'), chat(2, 'May')], more: false }, { sessions: [chat(2, 'May', { pinned: true }), chat(1, 'Price list')], more: false }],
    'POST /session/1/title': [{ title: 'Price list' }], 'POST /session/2/pin': [{ pinned: true }] });
  await menu(p, 0);
  await press(p, 'Rename');
  const form = p.list.querySelector('.zana-chat-name');
  form.querySelector('input').value = ' Price list ';
  form.fire('submit');
  await p.settle();
  assert.deepEqual(names(p), ['Price list', 'May']);
  await menu(p, 1);
  await press(p, 'Pin');
  assert.deepEqual(p.sent.filter(Boolean).map((b) => JSON.stringify(b)), ['{"title":"Price list"}', '{"pinned":true}']);
  assert.deepEqual(names(p), ['May', 'Price list']);
});

test('one chat is deleted after a question; the open one makes way for a new chat', async () => {
  const p = page({ 'GET /session/1': [{ session_id: 1, messages: [{ id: 1, role: 'user', body: 'Prices?' }] }], 'GET /sessions?offset=0': [{ sessions: [chat(1, 'Prices'), chat(2, 'May')], more: false }], 'POST /sessions/delete': [{ deleted: [1] }] }, ON);
  p.win.ZanaChat.open({ session: 1 });
  await p.settle();
  await p.press('Chats');
  p.list = p.sheets[0].body;
  await menu(p, 0);
  await press(p, 'Delete');
  assert.ok(!p.asked.includes('POST /sessions/delete'), 'it asks first');
  assert.match(p.list.querySelector('.zana-mem-status').textContent, /cannot be undone/);
  await press(p, 'Yes, delete');
  assert.equal(JSON.stringify(p.sent.at(-1)), '{"ids":[1]}');
  assert.deepEqual(names(p), ['May']);
  assert.equal(p.win.ZanaChat.sessionId(), 0);
  assert.equal(p.box().querySelectorAll('.zana-msg').length, 0);
});

test('many are picked and deleted together; a press on a chat then picks it and does not open it', async () => {
  const p = await open({ 'GET /sessions?offset=0': [{ sessions: [chat(1, 'A'), chat(2, 'B'), chat(3, 'C')], more: false }], 'POST /sessions/delete': [{ deleted: [1, 3] }] });
  await press(p, 'Select');
  const rows = p.list.querySelectorAll('.zana-chat-row');
  rows[0].click(); rows[2].click();
  assert.equal(rows[0].getAttribute('aria-checked'), 'true');
  assert.equal(p.sheets[0].closed, false);
  await press(p, 'Delete 2');
  rows[1].click(); rows[1].click();
  assert.equal(p.list.querySelector('.zana-chats-del').textContent, 'Delete 2', 'another choice: it asks again');
  await press(p, 'Delete 2');
  await press(p, 'Yes, delete');
  assert.equal(JSON.stringify(p.sent.at(-1)), '{"ids":[1,3]}');
  assert.deepEqual(names(p), ['B']);
});

test('Privacy View reads its newest chats and changes nothing', async () => {
  const p = await open({ 'AJAX zana_list_sessions': [{ sessions: [chat(1, 'Prices')], more: true }] }, { chat: { privacyView: true, features: {} } });
  assert.deepEqual(names(p), ['Prices']);
  assert.deepEqual(Object.keys(p.sent.at(-1)), ['nonce'], 'its request may carry no other field');
  assert.equal(p.list.querySelector('.zana-chats-more').hidden, true);
  assert.equal(p.list.querySelector('.zana-chats-find'), null);
  assert.equal(p.list.querySelectorAll('.zana-chat-menu').length, 0);
});

test('a link to an earlier chat opens it here', async () => {
  const p = page({ 'POST /chat/enqueue': [{ ok: true, job: 5 }], 'GET /turn/5': [{ ok: true, status: 'done', result: { ok: true, answer: '- [Colors](#zana-session=4) · May 4, 2026', session_id: 9 } }], 'GET /session/4': [{ session_id: 4, title: 'Colors', messages: [{ id: 1, role: 'user', body: 'White paint?' }] }] });
  await p.ask('What did we say about paint?');
  await p.poll();
  const a = p.answers()[0].querySelector('a');
  assert.equal(a.textContent, 'Colors');
  a.click();
  await p.settle();
  assert.equal(p.win.ZanaChat.sessionId(), 4);
});
