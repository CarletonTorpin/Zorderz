/*
 * Files with a question in the chat page (zorderz-apps/apps/analytics/assets/js/chat.js): added with a button, read by the
 * server at once, shown over the box until the question goes and under its words from then on; never lost with a message
 * that waits or is taken back; and no button where the server does not offer it.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/chat-page.mjs';

class Form { constructor() { this.got = {}; } append(k, v) { this.got[k] = v; } }
const ON = { chat: { features: { files: true }, fileTypes: '.csv,.txt' }, win: { FormData: Form } };
const file = (name, size = 10) => ({ name, size });
const pick = async (p, ...files) => { const i = p.doc.getElementById('zana-file-input'); i.files = files; i.fire('change'); await p.settle(); };
const type = async (p, words) => { p.input().value = words; p.input().fire('input'); p.doc.getElementById('zana-form').fire('submit'); await p.settle(); };
const chips = (p) => p.doc.getElementById('zana-picked').querySelectorAll('.zana-file-name').map((n) => n.textContent);
const up = (id, name) => ({ file: { id, name, kind: 'text' } });

test('files are read at once, go with the question by number, and are named under its words', async () => {
  const p = page({ 'POST /files': [up(12, 'prices.csv'), up(13, 'notes.txt')], 'POST /chat/enqueue': [{ ok: true, job: 5 }], 'GET /turn/5': [{ ok: true, status: 'running' }] }, ON);
  await p.press('New chat');
  assert.equal(p.doc.getElementById('zana-file-input').accept, '.csv,.txt');
  await pick(p, file('prices.csv'), file('notes.txt'));
  assert.deepEqual(chips(p), ['prices.csv', 'notes.txt']);
  await type(p, 'Which is dearer?');
  const sent = p.sent.at(p.asked.indexOf('POST /chat/enqueue'));
  assert.equal(JSON.stringify(sent), '{"message":"Which is dearer?","session_id":0,"files":[12,13]}');
  assert.deepEqual(chips(p), []);
  const m = p.box().querySelector('.zana-msg-user');
  assert.doesNotMatch(m.textContent, /ZANA_FILES/);
  assert.deepEqual(m.querySelectorAll('.zana-file-name').map((n) => n.textContent), ['prices.csv', 'notes.txt']);
  assert.equal(p.doc.getElementById('zana-title').textContent, 'Which is dearer?');
});

test('a file alone is a question; while one is still being read, nothing goes and nothing is lost', async () => {
  let done;
  const p = page({ 'POST /files': [() => new Promise((r) => { done = r; })], 'POST /chat/enqueue': [{ ok: true, job: 5 }], 'GET /turn/5': [{ ok: true, status: 'running' }] }, ON);
  await p.press('New chat');
  await pick(p, file('prices.csv'));
  await type(p, 'Which is dearer?');
  assert.equal(p.input().value, 'Which is dearer?');
  assert.match(p.toasts.pop(), /still being read/);
  done(up(12, 'prices.csv'));
  await p.settle();
  await type(p, '');
  assert.equal(p.sent.at(p.asked.indexOf('POST /chat/enqueue')).message, 'What does this file say?');
});

test('a refusal, a file that is too big, and a sixth file are said; a file is taken off again', async () => {
  const p = page({ 'POST /files': [new Error('Pictures and PDFs are off for the chat.'), up(1, 'a.csv'), up(2, 'b.csv'), up(3, 'c.csv'), up(4, 'd.csv'), up(5, 'e.csv')], 'DELETE /files/1': [{ removed: true }] }, ON);
  await p.press('New chat');
  await pick(p, file('photo.png'));
  assert.equal(p.toasts.pop(), 'photo.png: Pictures and PDFs are off for the chat.');
  assert.deepEqual(chips(p), []);
  await pick(p, file('big.csv', 6e6));
  assert.match(p.toasts.pop(), /at most 5 MB/);
  await pick(p, file('a.csv'), file('b.csv'), file('c.csv'), file('d.csv'), file('e.csv'), file('f.csv'));
  assert.match(p.toasts.pop(), /Five files/);
  await p.press('Take this file off: a.csv');
  assert.deepEqual(chips(p), ['b.csv', 'c.csv', 'd.csv', 'e.csv']);
  assert.ok(p.asked.includes('DELETE /files/1'));
});

test('a message that waits keeps its files, also when it is taken back', async () => {
  const p = page({ 'POST /files': [up(12, 'prices.csv')], 'POST /chat/enqueue': [{ ok: true, job: 5 }], 'GET /turn/5': [{ ok: true, status: 'running' }] }, ON);
  await p.ask('First');
  await pick(p, file('prices.csv'));
  await type(p, 'Second');
  const w = p.box().querySelector('.zana-waiting');
  assert.equal(w.querySelector('.zana-waiting-text').textContent, 'Second');
  assert.equal(w.querySelector('.zana-file-name').textContent, 'prices.csv');
  await p.press('Take back');
  assert.equal(p.input().value, 'Second');
  assert.deepEqual(chips(p), ['prices.csv']);
});

test('no button where the server does not offer it', async () => {
  const p = page({}, { chat: { features: {} } });
  await p.press('New chat');
  assert.equal(p.button('Add files'), undefined);
});
