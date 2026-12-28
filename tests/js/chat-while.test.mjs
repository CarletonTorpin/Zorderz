/*
 * "While you wait" (chat.js, chat-kit.js): questions that go with the one that was asked, offered under an answer that takes a
 * while, picked by its words and without a request; pressed, one waits in line; all gone when the answer is there.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/chat-page.mjs';

const SUBJECTS = [
  { words: ['sales', 'revenue', 'umsätze'], ask: ['How do sales compare with last year?', 'Which month was the best?'] },
  { words: ['customer', 'customers'], ask: ['Who are our new customers?', 'Who are our biggest customers?'] },
];
const OWN = ['What changed this week?', 'Which sales are not paid yet?', 'Who called?'];
const first = () => 0.5;

test('the questions of the subjects that were named, the person\'s own first', () => {
  const kit = page({}).win.ZanaChatKit;
  const pick = (q, before = [], n = 3) => [...kit.goesWith(q, SUBJECTS, OWN, before, n, {}, first)];
  assert.deepEqual(pick('What were our sales in March?'), ['Which sales are not paid yet?', 'How do sales compare with last year?', 'Which month was the best?']);
  assert.deepEqual(pick('Umsätze?').length, 3, 'whatever the alphabet');
  assert.deepEqual(pick('Which customers called?'), ['Who are our new customers?', 'Who are our biggest customers?']);
  assert.deepEqual(pick('Sales by customer?').length, 3);
  assert.deepEqual(pick('Is the wholesaler open?'), OWN, 'a word inside another one is none: then the person\'s own starters');
  assert.deepEqual(pick('How do sales compare with LAST year'), ['Which sales are not paid yet?', 'Which month was the best?'], 'never the one that was asked');
  assert.deepEqual(pick('More sales?', ['Which month was the best?']), ['Which sales are not paid yet?', 'How do sales compare with last year?'], 'nor one that was asked before');
});

const running = (more = {}) => page({
  'POST /chat/enqueue': [{ ok: true, job: 5, status: 'queued' }, { ok: true, job: 6, status: 'queued' }],
  'GET /turn/5': [{ ok: true, status: 'running' }, { ok: true, status: 'running' }, { ok: true, status: 'done', result: { ok: true, answer: 'It went up.', verdict: 'ok', session_id: 9 } }],
  'GET /turn/6': [{ ok: true, status: 'running' }],
}, { chat: { waitQuestions: SUBJECTS, starters: OWN, i18n: { whileWait: 'While you wait', thinking: 'Thinking…' }, ...more } });

test('offered under an answer that takes a while; a press waits in line, and the answer takes the rest away', async () => {
  const p = running();
  await p.ask('What were our sales?');
  assert.equal(p.doc.getElementById('zana-while'), null, 'not at once: most answers are quick');
  await p.poll();
  assert.match(p.doc.getElementById('zana-while').textContent, /While you wait/);
  assert.equal(p.asked.filter((a) => !/turn|enqueue/.test(a)).length, 0, 'no other request');
  await p.press('Which month was the best?');
  assert.equal(p.doc.getElementById('zana-while'), null);
  assert.match(p.box().querySelector('.zana-waiting').textContent, /Which month was the best\?/);
  await p.poll();
  await p.poll();
  assert.match(p.box().textContent, /It went up\./);
  assert.equal(p.asked.filter((a) => a === 'POST /chat/enqueue').length, 2, 'and it was sent when the answer was there');
});

test('gone when the answer is there, and never where the page was given none', async () => {
  const p = running();
  await p.ask('What were our sales?');
  await p.poll();
  assert.ok(p.doc.getElementById('zana-while'));
  await p.poll();
  await p.poll();
  assert.match(p.box().textContent, /It went up\./);
  assert.equal(p.doc.getElementById('zana-while'), null);
  const q = running({ waitQuestions: [] });
  await q.ask('What were our sales?');
  await q.poll();
  assert.equal(q.doc.getElementById('zana-while'), null);
});
