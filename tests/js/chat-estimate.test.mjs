/*
 * An estimate opened in the chat (chat-estimate.js): its number is pressed, or it opens by itself; quantities and prices
 * are changed in boxes; Save and "Send to customer" only ask for a Confirm card, whose press does it.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, answered, El } from './support/chat-page.mjs';

const ID = 'cd'.repeat(16);
const LINK = (more = '') => '**From Estimates:**\n- Estimate <a href="#" data-zana-doc-kind="estimate"' + more + '>#1042</a> - Alex Example';
const CARD = { number: '1042', status: 'Approved, not sent', base: 'abc', can: { qty: true, rate: true, send: true }, note: '', email: 'alex@example.com',
  lines: [{ name: 'Garden bench', qty: 2, rate: 100 }, { name: 'Delivery', qty: 1, rate: 0 }] };
const OPEN = 'GET /invoice-doc?kind=estimate&number=1042';
const HELD = { answer: 'I can change estimate #1042 for Alex Example. Nothing has happened yet: press Confirm to do it.\n- Line 1 (Garden bench): quantity 2 to 3\n[ZDZ_CONFIRM:' + ID + ']' };

async function shown(answer, card = CARD, replies = {}, features = {}) {
  const p = page({ ...answered(answer), [OPEN]: [{ ok: true, doc: { number: '1042' }, ...(card ? { card } : {}) }], ...replies }, { scripts: ['chat-estimate.js'], chat: { features: { docs: true, ...features } } });
  p.win.ZDZ.ui.paper = (doc) => { const e = new El('div', p.doc); e.className = 'paper'; e.textContent = 'Paper ' + doc.number; return e; };
  await p.ask('What do we have for Alex?');
  await p.poll();
  p.wrap = () => p.box().querySelector('.zana-doc-wrap');
  p.press1 = async (words) => { p.box().querySelectorAll('button').find((b) => b.textContent === words).click(); await p.settle(); };
  return p;
}
const said = (v) => JSON.parse(JSON.stringify(v));

test('the number in a list opens the estimate with its buttons; pressed again, it closes', async () => {
  const p = await shown(LINK());
  assert.equal(p.wrap(), null);
  await p.press1('#1042');
  assert.match(p.wrap().textContent, /Paper 1042/);
  assert.deepEqual(p.wrap().querySelector('.zana-est').querySelectorAll('button').map((b) => b.textContent), ['Change', 'Send to customer', 'Change in words']);
  await p.press1('#1042');
  assert.equal(p.wrap(), null);
});

test('one alone opens by itself as the answer arrives, and only then', async () => {
  const p = await shown(LINK(' data-zana-doc-open="1"'));
  await p.poll();
  assert.match(p.wrap().textContent, /Paper 1042/);
  const q = page({ 'GET /session/4': [{ messages: [{ role: 'assistant', body: LINK(' data-zana-doc-open="1"'), created_at: '2026-05-01 10:00:00' }] }] }, { scripts: ['chat-estimate.js'], chat: { features: { docs: true } } });
  q.win.ZDZ.ui.paper = () => new El('div', q.doc);
  q.win.ZanaChat.open({ session: 4 });
  await q.settle();
  await q.poll();
  assert.equal(q.asked.includes(OPEN), false, 'an old chat asks for nothing');
});

test('a changed quantity goes for a Confirm card, and nothing else does', async () => {
  const p = await shown(LINK(), CARD, { 'POST /action/hold': [HELD], ['POST /action/' + ID + '/confirm']: [{ success: true, message: 'Estimate #1042 is changed.', document: { kind: 'estimate', number: '1042' } }] });
  await p.press1('#1042');
  await p.press1('Change');
  const boxes = p.wrap().querySelectorAll('input');
  assert.deepEqual(boxes.map((b) => b.value), ['2', '100', '1', '0']);
  boxes[0].value = '3';
  p.wrap().querySelector('.zana-est-edit').fire('submit');
  await p.settle();
  assert.deepEqual(said(p.sent.at(-1)), { session_id: 9, verb: 'estimate.modify', args: { base: 'abc', changes: [{ type: 'qty', line: 0, to: '3' }], estimate_number: '1042' } });
  assert.match(p.wrap().querySelector('.zana-est-held').textContent, /quantity 2 to 3/);
  const before = p.asked.length;
  await p.press1('Confirm');
  assert.match(p.wrap().textContent, /Estimate #1042 is changed\./);
  assert.equal(p.wrap().querySelectorAll('.zana-doc-link').length, 0, 'it is open already');
  await p.poll();
  assert.deepEqual(p.asked.slice(before), ['POST /action/' + ID + '/confirm', OPEN], 'the estimate is read again');
});

test('a refusal is said and what was typed stays; Cancel gives the buttons back', async () => {
  const p = await shown(LINK(), CARD, { 'POST /action/hold': [{ answer: 'Nothing would change, so nothing was saved.' }, new Error('The site did not answer.')] });
  await p.press1('#1042');
  await p.press1('Change');
  p.wrap().querySelectorAll('input')[1].value = '90';
  p.wrap().querySelector('.zana-est-edit').fire('submit');
  await p.settle();
  assert.match(p.wrap().textContent, /Nothing would change/);
  p.wrap().querySelector('.zana-est-edit').fire('submit');
  await p.settle();
  assert.match(p.wrap().textContent, /did not answer/);
  assert.equal(p.wrap().querySelectorAll('input')[1].value, '90');
  await p.press1('Cancel');
  assert.equal(p.wrap().querySelector('.zana-est-edit'), null);
  assert.equal(p.wrap().querySelector('.zana-est').querySelector('.zana-card-actions').hidden, false);
});

test('half a piece stands in its box as a half; an empty box and a number nobody can read go out as they stand, and the answer is said', async () => {
  const half = { ...CARD, lines: [{ name: 'Edging, by the foot', qty: 2.5, rate: 41.25 }, { name: 'Delivery', qty: 0.5, rate: 355.2 }] };
  const p = await shown(LINK(), half, { 'POST /action/hold': [{ answer: 'Line 1: the price must be a number.' }, HELD] });
  await p.press1('#1042');
  await p.press1('Change');
  const boxes = p.wrap().querySelectorAll('input');
  assert.deepEqual(boxes.map((b) => b.value), ['2.5', '41.25', '0.5', '355.2']);
  boxes[1].value = '';
  boxes[2].value = '2,5';
  p.wrap().querySelector('.zana-est-edit').fire('submit');
  await p.settle();
  assert.deepEqual(said(p.sent.at(-1).args.changes), [{ type: 'rate', line: 0, to: '' }, { type: 'qty', line: 1, to: '2,5' }], 'nothing is made a 0 or a 2 on the way');
  assert.match(p.wrap().querySelector('.zana-est-held').textContent, /Line 1: the price must be a number/);
  assert.deepEqual(p.wrap().querySelectorAll('input').map((b) => b.value), ['2.5', '', '2,5', '355.2'], 'and the boxes stay for another try');
});

test('only what may be done is offered, with the reason beside it; an estimate from elsewhere is its paper alone', async () => {
  const p = await shown(LINK(), { ...CARD, can: { qty: false, rate: false, send: false }, note: 'Nobody approved it yet.' });
  await p.press1('#1042');
  assert.equal(p.wrap().querySelector('.zana-est').querySelectorAll('button').length, 0);
  assert.match(p.wrap().textContent, /Nobody approved it yet/);
  const q = await shown(LINK(), null);
  await q.press1('#1042');
  assert.match(q.wrap().textContent, /Paper 1042/);
  assert.equal(q.wrap().querySelector('.zana-est'), null);
});

test('prices a person does not see get no box; "Change in words" starts their message', async () => {
  const p = await shown(LINK(), { ...CARD, can: { qty: true, rate: false, send: false }, lines: [{ name: 'Garden bench', qty: 2, rate: null }] });
  await p.press1('#1042');
  await p.press1('Change in words');
  assert.equal(p.input().value, 'Change estimate #1042: ');
  await p.press1('Change');
  assert.equal(p.wrap().querySelectorAll('input').length, 1);
});

test('where documents do not open, the number is a word', async () => {
  const p = await shown(LINK(' data-zana-doc-open="1"'), CARD, {}, { docs: false });
  await p.poll();
  assert.match(p.box().textContent, /Estimate #1042 - Alex Example/);
  assert.equal(p.asked.includes(OPEN), false);
});
