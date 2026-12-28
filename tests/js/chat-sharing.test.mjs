/*
 * Sharing chats with the administrators (chat-sharing.js): asked about before it starts, stopped at once, always said over a
 * shared chat with who opened it; an administrator reads, and has nothing there to press.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/chat-page.mjs';

const WORDS = {
  share: 'Share', unshare: 'Stop sharing', shared: 'Shared', title: 'Sharing with administrators', button: 'Sharing', band: 'Administrators can read this chat.', bandAll: 'Administrators can read all your chats.', bandOff: 'Not shared any more.',
  askOne: 'This whole chat?', askAll: 'Every chat?', shareOne: 'Share this chat', shareAll: 'Share all my chats', stopAll: 'Stop sharing everything', allOn: 'You share all.', someOn: 'Shared: %d.', noneOn: 'You share nothing.',
  openedHead: 'Who opened them', openedNone: 'Nobody has.', openedBy: 'Opened by %1$s, %2$s', cancel: 'Cancel', close: 'Close', loading: 'Loading…', readButton: 'Shared with you', readTitle: 'Chats shared with you', readIntro: 'You can read them.', readNone: 'Nobody shares.',
  back: 'Back', find: 'Search by name', noChats: 'No chat here.', chats: 'Chats: %d', messages: 'Messages: %d', untitled: 'Chat', assistant: 'the assistant',
};
const AT = '2026-03-02T10:00:00+00:00';
const ROWS = { sessions: [{ id: 7, title: 'Spring orders', updated_at: AT, shared: false }, { id: 8, title: 'Fence sizes', updated_at: AT, shared: true }] };
const chat = (id, sharing) => ({ session_id: id, messages: [{ role: 'user', body: 'Hello' }], ...(sharing ? { sharing } : {}) });

function shown(sharing, replies = {}) {
  return page({ 'GET /sessions?offset=0': [ROWS], 'GET /session/7': [chat(7)], 'GET /session/8': [chat(8, { shared: true, all: false, opened: [{ who: 'Alex Example', title: 'Fence sizes', at: AT }] })], ...replies }, {
    scripts: ['chat-sharing.js'], chat: { features: { chatList: true }, i18n: { chats: 'Chats', chatMenu: 'Menu', newChat: 'New chat' } }, win: { zanaSharing: { share: '1', read: '', all: '', i18n: WORDS, ...sharing } },
  });
}
const band = (p) => p.doc.body.querySelector('.zana-share-note');
const menu = async (p, n) => { p.doc.body.querySelectorAll('.zana-chat-menu')[n].click(); await p.settle(); };

test('nobody who may neither share nor read gets anything of it', async () => {
  const p = shown({ share: '', read: '' });
  await p.press('Chats');
  assert.equal(p.button('Sharing'), undefined);
  assert.equal(p.button('Shared with you'), undefined);
});

test('one chat: asked first, then shared, and the row says so', async () => {
  const p = shown({}, { 'POST /session/7/share': [{ shared: true }, { shared: false }] });
  await p.press('Chats');
  assert.equal(p.doc.body.querySelectorAll('.zana-share-mark').length, 1, 'only the one that is shared');
  await menu(p, 0);
  await p.press('Share');
  assert.ok(!p.asked.includes('POST /session/7/share'), 'nothing is shared by the first press');
  assert.match(p.sheets[1].body.textContent, /This whole chat\?/);
  await p.sheets[1].actions[0].onClick();
  assert.deepEqual({ ...p.sent[p.asked.indexOf('POST /session/7/share')] }, { shared: true });
  assert.equal(p.doc.body.querySelectorAll('.zana-share-mark').length, 2);
  await menu(p, 0);
  await p.press('Stop sharing');
  assert.equal(p.sheets.length, 2, 'stopping asks nothing');
  assert.equal(p.sent[p.sent.length - 1].shared, false);
  assert.equal(p.doc.body.querySelectorAll('.zana-share-mark').length, 1);
});

test('over a shared chat: that it is shared, who opened it, and a way to stop', async () => {
  const p = shown({}, { 'POST /session/8/share': [{ shared: false }] });
  p.win.ZanaChat.open({ session: 8 });
  await p.settle();
  assert.match(band(p).textContent, /Administrators can read this chat\..*Opened by Alex Example/);
  await p.press('Stop sharing');
  assert.match(band(p).textContent, /Not shared any more\..*Alex Example/);
  p.win.ZanaChat.open({ session: 7 });
  await p.settle();
  assert.equal(band(p), null, 'a chat nobody can read says nothing');
});

test('all chats: a new one says so too, and one chat cannot be stopped alone', async () => {
  const p = shown({ all: '1' });
  assert.match(band(p).textContent, /all your chats/);
  p.win.ZanaChat.newChat(false);
  assert.match(band(p).textContent, /all your chats/);
  await p.press('Chats');
  await menu(p, 0);
  assert.equal(p.button('Share'), undefined);
  assert.equal(p.button('Stop sharing'), undefined);
});

test('"Sharing": all on after a question, off at once, and the list of who opened what', async () => {
  const state = (all, opened = []) => ({ all, one: 0, since: '', opened });
  const p = shown({}, { 'GET /sharing': [state(false)], 'POST /sharing': [state(true, [{ who: 'Alex Example', title: 'Spring orders', at: AT }]), state(false)] });
  await p.press('Chats');
  await p.press('Sharing');
  assert.match(p.sheets[1].body.textContent, /You share nothing\..*Nobody has\./);
  await p.press('Share all my chats');
  assert.ok(!p.asked.includes('POST /sharing'));
  await p.sheets[2].actions[0].onClick();
  const sent = () => p.sent.filter((b, i) => p.asked[i] === 'POST /sharing').map((b) => b.all);
  assert.deepEqual(sent(), [true]);
  assert.equal(p.asked[p.asked.length - 1], 'GET /sessions?offset=0', 'the list behind is read again');
  assert.match(p.sheets[1].body.textContent, /You share all\..*Spring orders.*Opened by Alex Example/);
  assert.match(band(p).textContent, /all your chats/);
  await p.press('Stop sharing everything');
  assert.deepEqual(sent(), [true, false]);
  assert.equal(band(p), null);
});

test('an administrator: people, their chats, one to read, and nothing to press in it', async () => {
  const p = shown({ share: '', read: '1' }, {
    'GET /shared': [{ people: [{ id: 3, name: 'Jordan Example', chats: 2, last: AT }] }],
    'GET /shared/3': [{ name: 'Jordan Example', chats: [{ id: 8, title: 'Fence sizes', updated_at: AT, messages: 2 }] }],
    'GET /shared/chat/8': [{ name: 'Jordan Example', title: 'Fence sizes', messages: [{ role: 'user', body: 'How <b>tall</b>?', created_at: AT }, { role: 'assistant', body: '**Six** feet.', created_at: AT }] }],
  });
  await p.press('Chats');
  assert.equal(p.button('Sharing'), undefined);
  await p.press('Shared with you');
  const body = p.sheets[1].body;
  assert.match(body.textContent, /You can read them\..*Jordan Example.*Chats: 2/);
  body.querySelectorAll('.zana-chat-row')[0].click();
  await p.settle();
  assert.match(body.textContent, /Fence sizes.*Messages: 2/);
  body.querySelectorAll('.zana-chat-row')[0].click();
  await p.settle();
  assert.match(body.textContent, /How <b>tall<\/b>\?.*the assistant.*Six feet\./);
  assert.deepEqual(body.querySelectorAll('button').map((b) => b.textContent), ['Back']);
  assert.equal(body.querySelectorAll('textarea').length + body.querySelectorAll('input').length, 0);
  await p.press('Back');
  assert.match(body.textContent, /Fence sizes/);
  assert.deepEqual(p.asked.filter((a) => a.startsWith('POST')), []);
});

test('what stopped being shared says so', async () => {
  const p = shown({ share: '', read: '1' }, { 'GET /shared': [new Error('That is not shared any more.')] });
  await p.press('Chats');
  await p.press('Shared with you');
  assert.match(p.sheets[1].body.textContent, /not shared any more/);
});
