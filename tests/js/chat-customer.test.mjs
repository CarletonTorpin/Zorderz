/*
 * Customer view (chat.js): the button of a new chat and the business's word turn it on and off on the server, and
 * the page is then loaded anew; while it is on, the page has no button for earlier chats.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, answered } from './support/chat-page.mjs';

const WORDS = { customerView: 'Show this screen to a customer', customerOff: 'Turn off', chats: 'Chats', newChat: 'New chat' };

function shown(chat = {}, replies = {}) {
  let loads = 0;
  const p = page({ 'POST /customer-view': [{ on: true }], ...answered('Fine.'), ...replies }, {
    chat: { i18n: WORDS, customerWord: 'garden', ...chat },
    win: { location: { origin: 'https://example.com', hash: '', search: '', pathname: '/', reload() { loads++; } } },
  });
  p.loads = () => loads;
  return p;
}

test('the button turns it on, and the page is loaded anew with the chat open', async () => {
  const p = shown();
  assert.ok(p.button('Chats'));
  await p.press('Show this screen to a customer');
  assert.deepEqual(p.asked, ['POST /customer-view']);
  assert.equal(p.sent[0].on, true);
  assert.equal(p.loads(), 1);
  assert.equal(p.win.location.hash, 'zana-chat');
});

test('while it is on: a band with "Turn off", a new chat, and no earlier chats', async () => {
  const p = shown({ customerView: 'Customer view is on until 3:40 pm.' });
  assert.match(p.doc.body.textContent, /Customer view is on until 3:40 pm\./);
  assert.equal(p.button('Chats'), undefined);
  assert.equal(p.button('Show this screen to a customer'), undefined);
  assert.ok(p.button('New chat'));
  await p.press('Turn off');
  assert.equal(p.sent[0].on, false);
  assert.equal(p.loads(), 1);
});

test('the word sent on its own is neither shown nor sent', async () => {
  for (const [state, want] of [['', true], ['On.', false]]) {
    const p = shown({ customerView: state });
    await p.ask(' Garden. ');
    assert.deepEqual(p.asked, ['POST /customer-view']);
    assert.equal(p.sent[0].on, want);
    assert.doesNotMatch(p.box().textContent, /Garden/);
  }
});

test('a message that only holds the word is a message; without a word there is none', async () => {
  const p = shown();
  await p.ask('Which garden chairs last?');
  assert.deepEqual(p.asked.slice(0, 1), ['POST /chat/enqueue']);
  const q = shown({ customerWord: '' });
  await q.ask('garden');
  assert.deepEqual(q.asked.slice(0, 1), ['POST /chat/enqueue']);
});

test('the server refused: the page stays, and the button can be pressed again', async () => {
  const p = shown({}, { 'POST /customer-view': [new Error('Not now.')] });
  await p.press('Show this screen to a customer');
  assert.equal(p.loads(), 0);
  assert.deepEqual(p.toasts, ['Not now.']);
  assert.equal(p.button('Show this screen to a customer').disabled, false);
});

test('no Ai model yet: there is nothing to show to a customer', () => {
  assert.equal(shown({ noAi: '1' }).button('Show this screen to a customer'), undefined);
});

test('the shared device and a Privacy View account have no such button', () => {
  assert.equal(shown({ isKiosk: true, customerWord: '' }).button('Show this screen to a customer'), undefined);
  assert.equal(shown({ privacyView: true, customerWord: '' }).button('Show this screen to a customer'), undefined);
});

test('where the business allows it, who looks on is asked first and read before the view begins', async () => {
  const two = [{ id: 7, name: 'Alex Example', city: 'Springfield' }, { id: 8, name: 'Alexa Example', city: '' }];
  const p = shown({ customerOwn: true }, { 'POST /customer-view/find': [{ customers: [] }, { customers: two }], 'POST /customer-view': [new Error('Nothing could be read.'), { on: true }] });
  await p.press('Show this screen to a customer');
  assert.deepEqual(p.asked, [], 'nothing is turned on yet');
  const body = p.sheets[0].body;
  const find = async (name) => { body.querySelector('input').value = name; body.querySelector('form').fire('submit'); await p.settle(); };
  await find('A');
  assert.deepEqual(p.asked, [], 'one letter is no name');
  await find('Alec');
  assert.match(body.textContent, /No customer of that name/);
  await find('Alex');
  assert.equal(p.sent[1].name, 'Alex');
  await p.press('Alex Example · Springfield');
  assert.deepEqual({ ...p.sent[2], customer: { ...p.sent[2].customer } }, { on: true, customer: { id: 7, name: 'Alex Example' } });
  assert.match(body.textContent, /Nothing could be read/, 'the sheet stays, with the reason');
  assert.equal(p.loads(), 0);
  await p.press('Alexa Example');
  assert.equal(p.loads(), 1);
});

test('without a name it begins as before, also from the word', async () => {
  const p = shown({ customerOwn: true });
  await p.ask('garden');
  assert.deepEqual(p.asked, []);
  await p.sheets[0].actions[0].onClick();
  await p.settle();
  assert.deepEqual(p.sent.map((b) => [b.on, b.customer]), [[true, undefined]]);
  assert.equal(p.loads(), 1);
});
