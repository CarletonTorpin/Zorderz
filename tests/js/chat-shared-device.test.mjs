/*
 * The chat on the shared device (chat.js): without the business's leave there is nothing to type into; with it, one chat
 * that goes on until "New chat", which deletes it after asking, or until the server deleted it.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/chat-page.mjs';

const WORDS = { chats: 'Chats', newChat: 'New chat', kioskNote: 'Not here.', sharedNote: 'Everybody uses this.', sharedNewAsk: 'Delete it?', sharedNewYes: 'Delete', cancel: 'Cancel' };
const SAID = { session_id: 7, messages: [{ role: 'user', body: 'How many jobs in May?' }, { role: 'assistant', body: '12 jobs.' }] };
const HERE = { sessions: [{ id: 7, title: 'Jobs' }] };
const none = { sessions: [] };

function device(replies = {}, chat = {}) {
  return page({ 'GET /sessions': [none], 'GET /session/7': [SAID], 'GET /session/8': [{ session_id: 8, messages: [{ role: 'user', body: 'And in June?' }, { role: 'assistant', body: '9 jobs.' }] }], 'POST /shared-device/clear': [{ cleared: 1 }], ...replies }, {
    chat: { isKiosk: '1', sharedAsks: '1', async: false, i18n: WORDS, starters: ['How many jobs did we do this month?'], ...chat },
  });
}

test('while it may not ask: a note, no input, no starters, and nothing is ever sent', async () => {
  const p = device({}, { sharedAsks: '' });
  await p.ask('How many jobs?');
  p.win.ZanaChat.showChat();
  await p.settle();
  assert.equal(p.doc.getElementById('zana-form').hidden, true);
  assert.match(p.doc.body.textContent, /Not here\./);
  assert.equal(p.button('How many jobs did we do this month?'), undefined);
  assert.deepEqual(p.asked, []);
});

test('while it may: an input, a starter, no list of chats, no customer view; the question goes and is answered in one request', async () => {
  const p = device({ 'POST /chat': [{ ok: true, session_id: 7, answer: '12 jobs.', verdict: 'ok', instant: true, route: 'shop_count' }] });
  assert.equal(p.doc.getElementById('zana-form').hidden, false);
  assert.match(p.doc.body.textContent, /Everybody uses this\./);
  assert.equal(p.button('Chats'), undefined);
  assert.equal(p.button('Show this screen to a customer'), undefined);
  await p.press('How many jobs did we do this month?');
  assert.deepEqual(p.asked, ['POST /chat']);
  assert.match(p.answers()[0].textContent, /12 jobs\./);
});

test('opening it shows the chat that is open there; a question from another screen goes on in it', async () => {
  const p = device({ 'GET /sessions': [HERE], 'POST /chat': [{ ok: true, session_id: 7, answer: '9 jobs.', verdict: 'ok' }] });
  p.win.ZanaChat.showChat();
  await p.settle();
  assert.match(p.box().textContent, /How many jobs in May\?/);
  await p.ask('And in June?');
  assert.equal(p.sent[p.asked.indexOf('POST /chat')].session_id, 7);
  assert.match(p.box().textContent, /How many jobs in May\?/);
  assert.match(p.box().textContent, /9 jobs\./);
  assert.ok(!p.asked.includes('POST /shared-device/clear'), 'nothing is deleted that nobody asked for');
});

test('"New chat" asks, and only then deletes', async () => {
  const p = device({ 'GET /sessions': [HERE, HERE] });
  p.win.ZanaChat.showChat();
  await p.settle();
  await p.press('New chat');
  assert.equal(p.sheets.length, 1);
  assert.match(p.sheets[0].body.textContent, /Delete it\?/);
  assert.ok(!p.asked.includes('POST /shared-device/clear'));
  await p.sheets[0].actions[0].onClick();
  assert.ok(p.asked.includes('POST /shared-device/clear'));
  assert.equal(p.win.ZanaChat.sessionId(), 0);
  assert.doesNotMatch(p.box().textContent, /How many jobs in May\?/);
  await p.press('New chat');
  assert.equal(p.sheets.length, 1, 'with nothing said there is nothing to ask');
});

test('the server deleted the chat: the page lets go of it', async () => {
  const p = device({ 'GET /sessions': [HERE, none] });
  p.win.ZanaChat.showChat();
  await p.settle();
  assert.equal(p.win.ZanaChat.sessionId(), 7);
  p.win.ZanaChat.showChat();
  await p.settle();
  assert.equal(p.win.ZanaChat.sessionId(), 0);
  assert.doesNotMatch(p.box().textContent, /May/);
});

test('it was deleted between two questions: only the new chat is on the page', async () => {
  const p = device({ 'GET /sessions': [HERE], 'POST /chat': [{ ok: true, session_id: 8, answer: '9 jobs.', verdict: 'ok' }] });
  p.win.ZanaChat.showChat();
  await p.settle();
  p.input().value = 'And in June?';
  p.doc.getElementById('zana-form').fire('submit');
  await p.settle();
  assert.equal(p.win.ZanaChat.sessionId(), 8);
  assert.match(p.box().textContent, /9 jobs\./);
  assert.doesNotMatch(p.box().textContent, /May/);
});

test('what is being typed is never taken away', async () => {
  const p = device({ 'GET /sessions': [HERE, none] });
  p.win.ZanaChat.showChat();
  await p.settle();
  p.input().value = 'And in Ju';
  p.win.ZanaChat.showChat();
  await p.settle();
  assert.equal(p.input().value, 'And in Ju');
  assert.equal(p.win.ZanaChat.sessionId(), 7);
});

test('a page left open for a day renews its key and asks once more; another refusal is not repeated', async () => {
  const stale = Object.assign(new Error('Cookie check failed'), { status: 403, body: '{"code":"rest_cookie_invalid_nonce"}' });
  let fresh = 0;
  const p = page({ 'GET /sessions': [none], 'POST /chat': [stale, { ok: true, session_id: 7, answer: '12 jobs.', verdict: 'ok' }, Object.assign(new Error('Not here.'), { status: 403, body: '{"code":"zana_shared_device"}' })] }, {
    chat: { isKiosk: '1', sharedAsks: '1', async: false, i18n: WORDS, nonce: 'old' }, win: { zdzFreshNonce: () => { fresh++; return Promise.resolve({ nonce: 'new' }); } },
  });
  await p.ask('How many jobs?');
  assert.equal(p.win.zanaChat.nonce, 'new');
  assert.match(p.answers()[0].textContent, /12 jobs\./);
  await p.ask('And in June?');
  assert.equal(fresh, 1);
  assert.equal(p.asked.filter((a) => a === 'POST /chat').length, 3);
  assert.match(p.answers()[1].textContent, /Not here\./);
});
