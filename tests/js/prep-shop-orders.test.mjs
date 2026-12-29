/*
 * Prep's page for the shop's own orders: photo.js, shop-orders.js and the parts of widget.js that use them, the shipped
 * scripts run whole over the page's own markup, with a made-up site behind them.
 *
 *   - a photo fills the form in and saves nothing; what could not be read, or does not agree, is asked for, and an order from a
 *     photo is not sent until every question is answered and the person says they compared the rows with it;
 *   - the stock a person chose stays, and a saved order says what it is cut from;
 *   - the shop's order waits: whoever takes it cuts it or gives it to someone, its sender can take it back;
 *   - Remove is two presses wherever it stands, and is offered only to whom the server lets remove;
 *   - an account in Privacy View opens and removes its own test orders, and sends only the fields the server takes from it.
 *
 * Run: node --test tests/js/prep-shop-orders.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { prep, ORDER, PLAN, SENDER } from './support/prep-page.mjs';
import { read } from './support/mini-dom.mjs';

const row = (o) => ({ kind: 'lamp', qty: 12, width: 12, height: 24, cut_before: false, notes: '', read_as: '(12) 12 x 24', question: '', needs: '', ...o });
/** A page of four lines: one cut already, one with no count, one the reader was not sure of, and a shelf with no size. */
const PAGE = {
  rows: [
    row({ cut_before: true, read_as: '(12) 12 x 24 with a tick' }),
    row({ qty: '', read_as: '? of 12 x 24', question: 'Row 2 (Lamp): the count could not be read. Type it from the page.', needs: 'qty' }),
    row({ qty: 3, question: 'Row 3 (Lamp): the reader was not sure. Check it against the photo, then tick Checked.', needs: 'check' }),
    row({ kind: 'custom', qty: 1, width: '', height: '', notes: '1 shelf <b>', read_as: '', question: 'No size is written for "1 shelf <b>".', needs: 'size' }),
  ],
  label_seen: 'Example job', names_a_customer: true, questions: 3, info: ['call before 9'], reader: { via: 'hub', said: 'Read by the hub.' },
};
const GOOD = { ...PAGE, rows: [row({})], questions: 0, info: [], reader: { via: 'ai', said: '' } };
const file = '#zprep-io-photo .zprep-ph-file';
const msg = (s) => s.$('#zprep-io-msg').textContent;
const rows = (s) => s.$$('#zprep-io-rows .zprep-io-row');
const saved = (over) => ({ remake: { ...ORDER, ...over } });

/** The order form, open, with these answers behind it. */
async function form(answers = {}, data = {}) {
  const s = prep({ data, answers: { zprep_remake_create: () => saved(), zprep_internal_shop_create: () => saved({ asked: true, sent_to_name: 'Sam' }), ...answers } });
  await s.ready;
  await s.press(s.data.canManage ? '#zprep-w-internal-btn' : '#zprep-w-shop-btn');
  return s;
}

/* ── a photo ───────────────────────────────────────────────────────────── */

test('a photo fills the form in, and what could not be read is asked for', async () => {
  const s = await form({ zprep_internal_photo_read: () => PAGE });
  await s.pick(file, 'page.jpg');
  assert.deepEqual(s.of('zprep_internal_photo_read'), [{ images: ['data:image/jpeg;base64,AAAA'] }], 'the picture, and nothing else');
  assert.deepEqual(rows(s).map((r) => ['kind', 'qty', 'w', 'h', 'notes'].map((k) => r.querySelector('.zprep-io-v-' + k).value)),
    [['lamp', '12', '12', '24', ''], ['lamp', '', '12', '24', ''], ['lamp', '3', '12', '24', ''], ['custom', '1', '', '', '1 shelf <b>']]);
  assert.deepEqual(rows(s).map((r) => r.querySelector('.zprep-io-v-cut').checked), [true, false, false, false]);
  assert.deepEqual(s.$$('.zprep-io-v-read').map((e) => e.textContent), ['(12) 12 x 24 with a tick', '? of 12 x 24', '(12) 12 x 24'].map((t) => 'Read from the photo as: ' + t));
  assert.equal(s.$$('.zprep-io-v-qtext')[2].textContent, 'No size is written for "1 shelf <b>".', 'written as text');
  assert.equal(s.$$('#zprep-io-rows b').length, 0);
  assert.equal(s.$('#zprep-io-photo .zprep-io-msg').textContent,
    'Read 4 rows (16 pieces, 12 already cut). Answer the 3 questions marked below, then compare each row with the photo.\nSet to "A customer’s job": change it if that is wrong. ' +
    'Cut from a roll (picked for you): change it if that is wrong. Also on the page: call before 9. Read by the hub.');
  assert.deepEqual([s.$('#zprep-io-name').value, s.$('#zprep-io-purpose').value, s.$('#zprep-io-stock').value, s.$('#zprep-io-sheetsize').style.display], ['Example job', 'theirs', '0', 'none']);
  // the photo stands in one box with its rows and the tick, clear of the orders listed below; a press makes it larger
  const shelf = s.$('.zprep-ph-shelf'), one = shelf.children[0];
  assert.equal(shelf.nextElementSibling.id, 'zprep-io-rows');
  assert.deepEqual(['#zprep-io-sure', '#zprep-io-list'].map((x) => shelf.parentNode.querySelectorAll(x).length), [1, 0]);
  assert.equal(one.children[0].src, 'data:image/jpeg;base64,AAAA');
  await s.press(one);
  assert.deepEqual([one.className, one.getAttribute('aria-pressed')], ['zprep-ph-one is-big', 'true']);
  assert.deepEqual(s.of('zprep_remake_create'), [], 'nothing is saved by reading');
});

test('an order from a photo is not saved until its questions are answered and the rows are compared', async () => {
  const s = await form({ zprep_internal_photo_read: () => PAGE });
  await s.pick(file, 'page.jpg');
  await s.press('#zprep-io-save');
  assert.equal(msg(s), '3 rows still have a question. The first: Row 2 (Lamp): the count could not be read. Type it from the page.');
  const [, two, three, four] = rows(s);
  await s.type(two.querySelector('.zprep-io-v-qty'), 0);
  assert.equal(two.classList.contains('is-answered'), false, 'none is no count');
  await s.type(two.querySelector('.zprep-io-v-qty'), 9);
  assert.equal(two.classList.contains('is-answered'), true);
  await s.tick(three.querySelector('.zprep-io-v-ok'));
  await s.type(four.querySelector('.zprep-io-v-w'), 11);
  await s.press('#zprep-io-save');
  assert.equal(msg(s), 'One row still has a question: No size is written for "1 shelf <b>".', 'half a size is no size');
  await s.type(four.querySelector('.zprep-io-v-h'), 111);
  await s.press('#zprep-io-save');
  assert.equal(msg(s), 'Compare each row with the photo, then tick that you have.');
  assert.deepEqual(s.of('zprep_remake_create'), []);
  await s.tick('.zprep-ph-tick');
  await s.press('#zprep-io-save');
  const [order] = s.of('zprep_remake_create');
  assert.deepEqual([order.source, order.photo_checked, order.stock, order.force_roll, order.purpose_code], ['photo', '1', 'roll', '0', 'theirs']);
  assert.deepEqual(order.pieces.map((p) => [p.kind, p.qty, p.width, p.height, p.cut_before]), [['lamp', 12, '12', '24', '1'], ['lamp', 9, '12', '24', ''], ['lamp', 3, '12', '24', ''], ['custom', 1, '11', '111', '']]);
  assert.equal(msg(s), 'Saved as INT-GEN-26-004, cut from a roll (picked for you). Assign it below, or open its plan.');
  // the form is empty again: the next order is typed, and says nothing of a photo
  assert.deepEqual([s.$$('.zprep-ph-tick').length, s.$('.zprep-ph-shelf').hidden, rows(s).length], [0, true, 1]);
  await s.type('#zprep-io-name', 'Typed by hand');
  await s.choose('#zprep-io-purpose', 'general');
  await s.type(rows(s)[0].querySelector('.zprep-io-v-w'), 12);
  await s.type(rows(s)[0].querySelector('.zprep-io-v-h'), 24);
  await s.press('#zprep-io-save');
  assert.equal('source' in s.of('zprep_remake_create')[1], false);
});

test('the stock a person chose stays, and is said the way round they typed it', async () => {
  const s = await form({ zprep_internal_photo_read: () => GOOD, zprep_remake_create: () => saved({ sheet: { w: 25, l: 40 } }) });
  await s.type('#zprep-io-sheet-w', 40);
  await s.type('#zprep-io-sheet-l', 25);
  await s.pick(file, 'page.jpg');
  assert.equal(s.$('#zprep-io-stock').value, 'sheet');
  assert.match(s.$('#zprep-io-photo .zprep-io-msg').textContent, /Cut from 40" × 25" sheets, as you set it\./);
  await s.tick('.zprep-ph-tick');
  await s.press('#zprep-io-save');
  assert.deepEqual([s.of('zprep_remake_create')[0].sheet_w, s.of('zprep_remake_create')[0].sheet_l], ['40', '25']);
  assert.equal(msg(s), 'Saved as INT-GEN-26-004, cut from 40" × 25" sheets. Assign it below, or open its plan.', 'the server keeps the shorter side first: the same sheet');
  const z = s.p.win.ZPREPShop;
  assert.equal(JSON.stringify([z.asTyped({ w: 25, l: 40 }, 25, 40), z.asTyped({ w: 25, l: 40 }, '', ''), z.asTyped({ w: 25, l: 45 }, 40, 25), z.asTyped(null, 1, 2)]), '[{"w":25,"l":40},{"w":25,"l":40},{"w":25,"l":45},null]', 'another sheet than the one typed is said as it was saved');
  assert.deepEqual([z.stockWords(null, 60, ''), z.stockWords(null, 0, 'Auto: 60" first'), z.stockWords({ w: '', l: 12 }, 0, '')], ['the 60" roll', 'a roll (Auto: 60" first)', '?" × 12" sheets']);
});

test('what somebody typed is kept when a photo is read, and a second photo replaces the first', async () => {
  let n = 0;
  const s = await form({ zprep_internal_photo_read: () => (++n === 1 ? PAGE : GOOD) });
  await s.type(rows(s)[0].querySelector('.zprep-io-v-w'), 7);
  await s.type('#zprep-io-name', 'My name for it');
  await s.choose('#zprep-io-purpose', 'general');
  await s.pick(file, 'one.jpg');
  assert.deepEqual([rows(s).length, rows(s)[0].querySelector('.zprep-io-v-w').value], [5, '7']);
  assert.deepEqual([s.$('#zprep-io-name').value, s.$('#zprep-io-purpose').value], ['My name for it', 'general']);
  await s.tick('.zprep-ph-tick');
  await s.pick(file, 'two.jpg', 'three.jpg');
  assert.equal(rows(s).length, 2);
  assert.equal(s.$('.zprep-ph-tick').checked, false, 'another page: the person looks again');
  assert.equal(s.$('.zprep-ph-shelf').children.length, 2);
});

test('a photo that cannot be read says why, and the form is as it was', async () => {
  const s = await form({ zprep_internal_photo_read: () => ({ fail: 'The photo could not be read. The hub is busy with another photo. Type the order in instead.' }) });
  const said = () => s.$('#zprep-io-photo .zprep-io-msg').textContent;
  await s.pick(file, 'page.jpg');
  assert.equal(said(), 'The photo could not be read. The hub is busy with another photo. Type the order in instead.');
  s.answers.zprep_internal_photo_read = () => new Error('gone');
  await s.pick(file, 'page.jpg');
  assert.equal(said(), 'The photo could not be read: the connection dropped, or the picture would not open. Try again. Or type the order in.');
  await s.pick(file, 'broken.jpg');
  assert.match(said(), /would not open/);
  await s.pick(file, 'list.txt');
  assert.equal(said(), 'That file is not a photo. Take a photo of the page, or pick one.');
  assert.deepEqual([rows(s).length, s.$$('.zprep-ph-tick').length, s.of('zprep_internal_photo_read').length], [1, 0, 2]);
  await s.pick(file, 'a.jpg', 'b.jpg', 'c.jpg', 'd.jpg');
  assert.equal(s.of('zprep_internal_photo_read')[2].images.length, 3, 'three at most');
});

test('a reply for a form that is gone is nobody’s', async () => {
  let land;
  const s = await form({ zprep_internal_photo_read: () => new Promise((r) => { land = r; }) });
  await s.pick(file, 'page.jpg');
  await s.press('#zprep-w-modal-close');
  await s.press('#zprep-w-internal-btn');
  land(PAGE);
  await s.after(5);
  assert.deepEqual([rows(s).length, s.$('#zprep-io-name').value, s.$('#zprep-io-photo .zprep-io-msg').textContent], [1, '', '']);
});

test('no way to read a photo: no button, and the form works as before', async () => {
  const s = await form({}, { shop: { photo: false, sends: false, takes: true, to: 'the office' } });
  assert.equal(s.$('#zprep-io-photo'), null);
  assert.equal(s.$('#zprep-io-stock').value, 'sheet');
  await s.type('#zprep-io-name', 'Jigs');
  await s.choose('#zprep-io-purpose', 'general');
  await s.press('#zprep-io-save');
  assert.equal(msg(s), 'The sheet size needs a width and a length.');
});

/* ── sending one ───────────────────────────────────────────────────────── */

test('the shop’s own form: no price, no list, a roll first; what is sent waits', async () => {
  const s = await form({ zprep_internal_photo_read: () => GOOD }, SENDER);
  assert.match(s.$('#zprep-w-modal-content').textContent, /^Send an order to Sam/);
  assert.deepEqual([s.$$('.zprep-io-v-sell').length, s.$('#zprep-io-list'), s.$('#zprep-io-stock').value, s.$('#zprep-io-save').textContent], [0, null, '0', 'Send to Sam']);
  assert.deepEqual(s.of('zprep_remakes_list'), []);
  await s.pick(file, 'page.jpg');
  await s.tick('.zprep-ph-tick');
  await s.press('#zprep-io-save');
  assert.deepEqual(s.of('zprep_remake_create'), []);
  assert.deepEqual([s.of('zprep_internal_shop_create')[0].source, s.of('zprep_internal_shop_create')[0].pieces[0].sell_each], ['photo', '']);
  assert.equal(msg(s), 'Sent to Sam as INT-GEN-26-004, cut from a roll (picked for you). It waits in your list until they cut it or give it to someone.');
  s.answers.zprep_internal_shop_create = () => ({ fail: 'The sheet is too small.' });
  await s.type('#zprep-io-name', 'Again');
  await s.choose('#zprep-io-purpose', 'general');
  await s.type(rows(s)[0].querySelector('.zprep-io-v-w'), 1);
  await s.type(rows(s)[0].querySelector('.zprep-io-v-h'), 1);
  await s.press('#zprep-io-save');
  assert.deepEqual([msg(s), s.$('#zprep-io-save').disabled, s.$('#zprep-io-save').textContent], ['The sheet is too small.', false, 'Send to Sam']);
});

test('someone who may neither make nor send an order gets no form', async () => {
  const s = prep({ data: { ...SENDER, shop: { photo: false, sends: false, takes: false, to: '' } } });
  await s.ready;
  await s.press('#zprep-w-shop-btn');
  assert.equal(s.$('#zprep-io-name'), null);
});

test('with no CRM, whoever sends orders keeps the list; anyone else has nothing there', async () => {
  const none = { zprep_approved_to_cut: () => ({ configured: false, jobs: [] }) };
  const mine = prep({ data: SENDER, answers: none }), theirs = prep({ data: { ...SENDER, shop: {} }, answers: none });
  await mine.ready; await theirs.ready;
  assert.match(mine.$('#zprep-w-atc-empty').textContent, /own orders still work/);
  assert.deepEqual([mine.$('#zprep-w-atc').style.display, theirs.$('#zprep-w-atc').style.display], ['', 'none']);
});

/* ── an order that waits ───────────────────────────────────────────────── */

const WAITING = { ...ORDER, status: 'asked', asked: true, sent_by_name: 'Jordan', sent_to_name: 'Sam', pieces: 7, pieces_cut_before: 1 };
const yes = (el) => el.querySelector('.zprep-io-void-yes');

test('whoever takes shop orders cuts a waiting one, or gives it to someone', async () => {
  const taken = { ...ORDER, assignee_id: 3, assignee_name: 'Sam' };
  const s = prep({ jobs: [WAITING], answers: { zprep_internal_accept: () => ({ fail: 'Sam has no access to Prep.' }) } });
  await s.ready;
  const card = s.$('.zprep-w-atc-internal');
  assert.match(card.textContent, /From the shop \(Jordan\): cut it or assign it/);
  assert.match(card.textContent, /1 cut already/);
  assert.match(card.textContent, /7 pieces/);
  assert.equal(s.$$('.zprep-w-atc-assign').length, 0, 'it is taken before it is assigned');
  await s.press(card);
  assert.deepEqual(s.of('zprep_compute_cuts'), [], 'no plan yet');
  const panel = s.$('#zprep-io-accept');
  assert.match(panel.textContent, /Sent by Jordan · Internal use/);
  assert.deepEqual(panel.querySelectorAll('li').map((e) => e.textContent), ['6 × 12" × 24" Lamp']);
  assert.match(panel.textContent, /1 piece was cut before it was sent, and is counted\./);
  await s.press('.zprep-io-take-give');
  assert.match(panel.textContent, /Pick a person first/);
  await s.choose('.zprep-io-who', 3);
  await s.press('.zprep-io-take-give');
  assert.match(panel.textContent, /Sam has no access to Prep\./);
  assert.equal(s.$('.zprep-io-take-me').disabled, false, 'it can be tried again');
  s.answers.zprep_internal_accept = () => ({ remake: taken });
  await s.press('.zprep-io-take-give');
  assert.match(panel.textContent, /Done\. It is in Sam’s list to cut\./);
  assert.deepEqual(s.of('zprep_internal_accept'), [{ remake_id: '4', assignee_id: '3' }, { remake_id: '4', assignee_id: '3' }]);
  assert.equal(s.$('.zprep-io-take-me').disabled, true, 'it is taken: once');
});

test('"I’ll cut it", an order with nothing left to cut, and one that could not be assigned', async () => {
  const s = prep({ jobs: [{ ...WAITING, measurements: [], purpose_label: '' }], answers: { zprep_internal_accept: () => ({ remake: ORDER, note: 'The order is open to cut, but it could not be given to anyone: no such person.' }) } });
  await s.ready;
  await s.press('.zprep-w-atc-internal');
  assert.match(s.$('#zprep-io-accept').textContent, /every piece was cut before the order was sent/);
  await s.press('.zprep-io-take-me');
  assert.deepEqual(s.of('zprep_internal_accept'), [{ remake_id: '4', assignee_id: '0' }]);
  assert.match(s.$('#zprep-io-accept').textContent, /could not be given to anyone/);
});

test('its sender sees whom it waits for, and can take it back with two presses', async () => {
  const s = prep({ data: SENDER, jobs: [WAITING], answers: { zprep_internal_take_back: () => ({ fail: 'It has already been taken.' }) } });
  await s.ready;
  const card = s.$('.zprep-w-atc-internal'), strip = s.$('.zprep-io-strip');
  assert.match(card.textContent, /Sent to Sam, waiting/);
  await s.press(card);
  assert.match(card.textContent, /This order is waiting for Sam\. It opens once they cut it or give it to someone\./);
  assert.equal(s.$('#zprep-io-accept'), null);
  assert.match(strip.textContent, /Waiting for Sam\./);
  await s.press(strip.querySelector('.zprep-io-void'));
  assert.equal(strip.querySelector('.zprep-io-voidask').hidden, false);
  await s.press(yes(strip));
  assert.deepEqual(s.of('zprep_internal_take_back'), [], 'a double tap does nothing');
  await s.after(700);
  await s.press(yes(strip));
  assert.deepEqual(s.of('zprep_internal_take_back'), [{ remake_id: '4' }]);
  assert.match(strip.textContent, /It has already been taken\./);
  s.answers.zprep_internal_take_back = () => ({ remake: null });
  const lists = s.of('zprep_approved_to_cut').length;
  await s.press(yes(strip));
  assert.equal(s.of('zprep_approved_to_cut').length, lists + 1, 'the list is read again');
});

/* ── removing ──────────────────────────────────────────────────────────── */

test('a manager removes a job from its own plan, at the top or the foot, with two presses', async () => {
  for (const where of ['#zprep-io-remove-top', '#zprep-io-donebar']) {
    const s = prep({ jobs: [ORDER], answers: { zprep_compute_cuts: () => PLAN, zprep_remake_set_status: () => ({ remake: null }) } });
    await s.ready;
    await s.press('.zprep-w-atc-internal');
    assert.equal(s.$('#zprep-w-plan').style.display, 'block');
    const host = s.$(where);
    assert.match(host.textContent, /Remove INT-GEN-26-004\? It leaves every list and the year-end page\. Its number is not used again\./);
    await s.press(host.querySelector('.zprep-io-void'));
    await s.press(host.querySelector('.zprep-io-void-no'));
    assert.equal(host.querySelector('.zprep-io-voidask').hidden, true);
    await s.press(host.querySelector('.zprep-io-void'));
    await s.after(700);
    await s.press(yes(host));
    assert.deepEqual(s.of('zprep_remake_set_status'), [{ remake_id: '4', status: 'void' }]);
    assert.deepEqual([s.$('#zprep-w-plan').style.display, s.$('#zprep-w-lookup').style.display, s.of('zprep_approved_to_cut').length], ['none', 'block', 2]);
  }
});

test('nobody else is offered it', async () => {
  const s = prep({ data: SENDER, jobs: [ORDER], answers: { zprep_compute_cuts: () => PLAN } });
  await s.ready;
  await s.press('.zprep-w-atc-internal');
  assert.equal(s.$('#zprep-w-plan').style.display, 'block');
  assert.equal(s.$$('.zprep-io-remove').length, 0);
  assert.ok(s.$('#zprep-io-hours-in'), 'the hours box is theirs all the same');
});

test('in the windows: a waiting order is removed without taking it, and a remake is asked about twice', async () => {
  const remake = { kind: 'remake', remake_id: 9, job_key: 'remake:9', title: 'Example Co', reason_label: 'Damaged', status: 'open' };
  const s = prep({ orders: [WAITING, remake], answers: { zprep_remake_set_status: () => ({ remake: null }) } });
  await s.ready;
  await s.press('#zprep-w-internal-btn');
  const item = s.$('#zprep-io-list .zprep-io-item');
  assert.match(item.textContent, /Waiting to be taken/);
  assert.deepEqual([item.querySelectorAll('.zprep-io-assign').length, item.querySelectorAll('.zprep-io-open').length, item.querySelectorAll('.zprep-io-remove').length], [0, 0, 1]);
  await s.press(item.querySelector('.zprep-io-void'));
  await s.after(700);
  await s.press(yes(item));
  await s.press('#zprep-w-remakes-btn');
  const r = s.$('.zprep-rm-item');
  assert.equal(r.querySelectorAll('.zprep-rm-st').length, 1, 'Done; and no bare button that removes at once');
  await s.press(r.querySelector('.zprep-io-void'));
  await s.press(yes(r));
  assert.equal(s.of('zprep_remake_set_status').length, 1);
  await s.after(700);
  await s.press(yes(r));
  assert.deepEqual(s.of('zprep_remake_set_status').map((x) => x.remake_id), ['4', '9']);
  assert.equal(s.$('.zprep-rm-item'), null);
});

/* ── Privacy View ──────────────────────────────────────────────────────── */

const PV = { queueMode: 'team', canManage: false, user: { name: 'x', is_admin: false, privacy_view: true }, shop: { photo: false, runPhoto: false, sends: true, takes: false, to: 'your administrator' },
  internal: { purposes: [{ key: 'pv_test', label: 'Test (Privacy View)', customer: false }], kinds: [{ id: 'custom', label: 'Custom' }], sheet: null, widths: [36], reportUrl: '' } };

test('an account in Privacy View opens its own test orders, and nothing else', async () => {
  const mine = { ...ORDER, mine: true, ref_code: 'TEST-26-001' };
  const jobs = [mine, { ...ORDER, remake_id: 5, job_key: 'remake:5', assignee_name: 'Staff·7JE49' }, { kind: 'remake', remake_id: 6, job_key: 'remake:6', title: 'Kvcv·7JE49', measurements: [] },
    { lead_id: 0, customer: 'Kvcv·7JE49', estimate_number: 'Kvcv·0EHZ8', pv_locked: true, billing_only: true }];
  const s = prep({ data: PV, jobs, answers: { zprep_compute_cuts: () => PLAN, zprep_remake_set_status: () => ({ remake: null }) } });
  await s.ready;
  const cards = s.$$('.zprep-w-atc-card');
  assert.equal(s.$$('.zprep-w-atc-assign').length, 0);
  assert.match(cards[1].textContent, /→ Staff·7JE49/);
  await s.press(cards[1]);
  assert.match(cards[1].textContent, /In Privacy View, only your own test orders open\./);
  await s.press(cards[2]);
  assert.match(cards[2].textContent, /In Privacy View, only your own test orders open\./);
  await s.press(cards[3]);
  assert.match(cards[3].textContent, /Customer jobs do not open in Privacy View\./);
  assert.deepEqual(s.of('zprep_compute_cuts'), []);
  await s.press(cards[0]);
  assert.equal(s.$('#zprep-w-plan').style.display, 'block');
  assert.equal(s.$('#zprep-io-hours-in'), null, 'a test order’s time is nobody’s work');
  assert.equal(s.$$('.zprep-io-remove').length, 2);
});

test('... and sends only what the server takes from it', async () => {
  const php = read('zorderz-apps/apps/prep/includes/class-zprep-privacy-view.php');
  const allowed = {};
  for (const m of php.slice(php.indexOf('const ACTIONS = array('), php.indexOf('const OWN_VALUE_KEYS')).matchAll(/'(zprep_\w+)'\s*=> array\(([^)]*)\)/g)) { allowed[m[1]] = [...m[2].matchAll(/'(\w+)'/g)].map((x) => x[1]); }
  assert.equal(Object.keys(allowed).length, 7);
  const mine = { ...ORDER, mine: true };
  const s = prep({ data: PV, jobs: [mine, { ...WAITING, mine: true, remake_id: 8, job_key: 'remake:8', sent_to_name: 'your administrator' }], answers: { zprep_compute_cuts: () => PLAN, zprep_remake_set_status: () => ({}), zprep_internal_take_back: () => ({}), zprep_remake_mark_cut: () => ({ remake: mine, cut_state: { state: 'complete' }, complete: true, changed: 1 }), zprep_internal_shop_create: () => saved({ asked: true, mine: true }) } });
  await s.ready;
  await s.press('#zprep-w-shop-btn');
  assert.match(s.$('#zprep-w-modal-content').textContent, /^Make a test order/);
  assert.equal(s.$('#zprep-io-photo'), null, 'it reads no photo');
  assert.equal(s.$('#zprep-io-purpose').value, 'pv_test');
  await s.type('#zprep-io-name', 'covers');
  await s.type(rows(s)[0].querySelector('.zprep-io-v-w'), 12);
  await s.type(rows(s)[0].querySelector('.zprep-io-v-h'), 24);
  await s.press('#zprep-io-save');
  assert.match(msg(s), /^Sent to your administrator as /);
  await s.press('#zprep-w-modal-close');
  const strip = s.$('.zprep-io-strip');
  await s.press(strip.querySelector('.zprep-io-void')); await s.after(700); await s.press(yes(strip));
  await s.press('.zprep-w-atc-internal');
  await s.press('#zprep-io-markcut');
  const top = s.$('#zprep-io-remove-top');
  await s.press(top.querySelector('.zprep-io-void')); await s.after(700); await s.press(yes(top));
  const used = new Set();
  for (const [action, fields] of s.sent) {
    used.add(action);
    assert.ok(allowed[action], action + ' is not open to it');
    Object.keys(fields).forEach((k) => assert.ok(allowed[action].includes(k), action + ' may not carry ' + k));
  }
  assert.deepEqual([...used].sort(), ['zprep_approved_to_cut', 'zprep_compute_cuts', 'zprep_internal_shop_create', 'zprep_internal_take_back', 'zprep_remake_mark_cut', 'zprep_remake_set_status']);
});

/* ── the whole ─────────────────────────────────────────────────────────── */

test('every request these scripts send has a handler', () => {
  const php = ['dashboard', 'shop-desk', 'photo-desk', 'match-desk', 'job-desk', 'upcoming'].map((f) => read('zorderz-apps/apps/prep/includes/class-zprep-' + f + '.php')).join('\n');
  for (const f of ['shop-orders', 'widget', 'sections', 'job-sizes', 'list-notes', 'upcoming']) {
    for (const m of read('zorderz-apps/apps/prep/assets/js/' + f + '.js').matchAll(/'(zprep_(?!widget|debug)[a-z_]+)'/g)) { assert.ok(php.includes("'wp_ajax_" + m[1] + "'"), f + '.js sends ' + m[1]); }
  }
});
