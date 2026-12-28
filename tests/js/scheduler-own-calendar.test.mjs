/*
 * The card "Connected calendars" (connections.js): a person's appointments in their own calendar.
 *
 *   - Nothing of it where the business does not allow it, and the way to allow more where an account may only be read.
 *   - Which calendar, how much a copy says, and the person's own appointments: each choice is one request, the boxes shut
 *     meanwhile, and afterwards the card shows what the server has, also after a no or an answer that never came.
 *   - Taking copies out is asked for twice, and so is unticking the calendar they stand in.
 *   - The names of accounts and calendars are text on the page.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, settle } from './support/schedule-page.mjs';

const HTML = '<div id="zsch-widget"><button id="zsch-conncal-btn">C</button><div id="zsch-toast" hidden></div></div>'
  + '<div id="zsch-conncal-modal" hidden><div id="zsch-conncal-list"></div><button id="zsch-conncal-done">Done</button></div>';
const START = { google: 'https://app.example.com/?zsch_oauth=start&provider=google&want=write', microsoft: 'https://app.example.com/?zsch_oauth=start&provider=microsoft&want=write' };
const account = (o = {}) => ({ id: 1, provider: 'google', email_label: 'sam@example.com', status: 'ok', can_write: true, feeds: [{ id: 11, external_cal_id: 'main', name: 'Home' }, { id: 12, external_cal_id: 'two', name: '<b>Club</b>' }], ...o });
const copies = (o = {}) => ({ enabled: true, target: 0, detail: 'title_time', own: true, waiting: false, company: false, pending: 0, synced: 0, error: 0, orphan: 0, there: 0, words: {}, start: START, ...o });

async function card(state, routes = {}) {
  const p = page({
    html: HTML, data: {},
    globals: { zschData: { restUrl: 'https://app.example.com/wp-json/zorderz/v1/scheduler', nonce: 'n', conncal: { enabled: true, providers: {}, startGoogle: 'https://app.example.com/?read', startMicrosoft: 'https://app.example.com/?read' } } },
    routes: {
      '/connections': () => state,
      '/connections/1/calendars': { success: true, calendars: [{ id: 'main', name: 'Home', primary: true }, { id: 'two', name: '<b>Club</b>' }] },
      ...routes,
    },
  });
  p.run('connections.js');
  await p.press('#zsch-conncal-btn');
  await settle();
  return p;
}
const box = (p) => p.$('.zsch-conncal-wb');
const saved = (p) => p.asked.filter((a) => a.path === '/connections/writeback').map((a) => a.body);
const said = (p) => p.$('#zsch-toast').textContent;

test('nothing of it where the business does not allow it', async () => {
  const p = await card({ accounts: [account()], writeback: { enabled: false, there: 0 } });
  assert.equal(box(p), null);
  assert.ok(p.$('.zsch-conncal-acct'), 'the busy calendars are there as before');
});

test('accounts that may only be read: what to do, and the way there asks for more', async () => {
  const p = await card({ accounts: [account({ can_write: false })], writeback: copies() });
  assert.match(p.text(box(p)), /connected for reading only/);
  assert.equal(p.$$('.zsch-conncal-wb-sel').length, 0);
  await p.press('.zsch-conncal-wb button');
  assert.equal(p.win.location.href, START.google);
});

test('a calendar is picked, with how much a copy says; names are text', async () => {
  const state = { accounts: [account()], writeback: copies() };
  const p = await card(state, { 'POST /connections/writeback': () => { state.writeback = copies({ target: 12, detail: 'busy_only', pending: 3 }); return { success: true, queued: 3 }; } });
  const [where, much] = p.$$('.zsch-conncal-wb-sel');
  assert.deepEqual(where.options.map((o) => o.textContent), ['No calendar', 'Home (sam@example.com)', '<b>Club</b> (sam@example.com)']);
  assert.equal(box(p).querySelector('b'), null);
  assert.deepEqual(much.options.map((o) => o.value), ['title_time', 'full', 'busy_only']);
  assert.equal(much.value, 'title_time');
  assert.equal(p.$$('.zsch-conncal-wb-lab').map((l) => l.getAttribute('for')).join(), where.id + ',' + much.id);
  assert.match(p.text(box(p)), /not copied into any calendar/);
  await p.type(much, 'busy_only');
  assert.deepEqual(saved(p), [], 'before a calendar is picked nothing is saved');
  await p.type(where, '12');
  assert.deepEqual(saved(p), [{ feed_id: 12, on: true, detail: 'busy_only' }]);
  assert.equal(said(p), 'On their way into your calendar: 3');
  assert.match(p.text(box(p)), /3 on the way/);
  assert.equal(p.$$('.zsch-conncal-wb').length, 1, 'the block took the place of the one before');
  assert.equal(p.asked.filter((a) => a.path === '/connections/1/calendars').length, 1, 'the accounts were not read again');
});

test('the boxes are shut while it is saved, and a no or no answer puts back what the server has', async () => {
  const state = { accounts: [account()], writeback: copies({ target: 11, synced: 4, orphan: 1, there: 4 }) };
  let answer;
  const p = await card(state, { 'POST /connections/writeback': () => new Promise((r) => { answer = r; }) });
  assert.match(p.text(box(p)), /4 in your calendar · 1 deleted there/);
  const [where, much] = p.$$('.zsch-conncal-wb-sel');
  await p.type(much, 'full');
  assert.deepEqual(saved(p), [{ feed_id: 11, detail: 'full' }]);
  assert.ok(where.disabled && much.disabled, 'one request at a time');
  answer({ success: false, error: 'That calendar is not one of yours any more.' });
  await settle();
  assert.equal(said(p), 'That calendar is not one of yours any more.');
  assert.equal(p.$$('.zsch-conncal-wb-sel')[1].value, 'title_time');
  const q = await card(state, { 'POST /connections/writeback': () => new Error('the line broke') });
  await q.type(q.$$('.zsch-conncal-wb-sel')[1], 'full');
  assert.equal(said(q), 'That could not be saved. Try again.');
  assert.equal(q.$$('.zsch-conncal-wb-sel')[1].value, 'title_time');
  assert.equal(q.$$('.zsch-conncal-wb-sel')[1].disabled, false);
});

test('taking them out is asked for twice', async () => {
  const state = { accounts: [account()], writeback: copies({ target: 11, synced: 2, there: 2 }) };
  const p = await card(state, { 'POST /connections/writeback': () => { state.writeback = copies(); return { success: true, cancelling: 2 }; } });
  const b = () => box(p).querySelectorAll('button').pop();
  await p.press(b());
  assert.equal(b().textContent, 'Press again to take them out');
  assert.deepEqual(saved(p), []);
  await p.pass(4000);
  assert.equal(b().textContent, 'Take my appointments out again', 'thought better of it');
  await p.press(b());
  await p.press(b());
  assert.deepEqual(saved(p), [{ feed_id: 11, on: false }]);
  assert.equal(said(p), 'Being taken out of your calendar: 2');
});

test('the calendar they stand in is not unticked with one touch, and what stayed behind is said', async () => {
  const state = { accounts: [account()], writeback: copies({ target: 11, synced: 2, there: 2 }) };
  const p = await card(state, { 'POST /connections/1/feeds': { success: true, left: 1 } });
  const tick = () => p.$$('.zsch-conncal-cals input')[0];
  const flip = async () => { tick().checked = !tick().checked; await p.fire('change', {}, tick()); };
  const asked = () => p.asked.filter((a) => a.path === '/connections/1/feeds').length;
  await flip();
  assert.equal(asked(), 0);
  assert.equal(tick().checked, true);
  assert.match(said(p), /will be taken out/);
  await flip();
  assert.equal(asked(), 1);
  assert.match(said(p), /could not be taken out of that calendar: 1/);
});

test('an account that waits, one the company writes to, and a business that stopped it', async () => {
  let p = await card({ accounts: [account({ status: 'reauth_needed' })], writeback: copies({ target: 11, waiting: true, pending: 1 }) });
  assert.match(p.text(box(p)), /has to be connected again/);
  assert.equal(p.$$('.zsch-conncal-wb-sel')[0].value, '11', 'the choice stands');
  await p.press(p.$$('.zsch-conncal-acct button')[0]);
  assert.equal(p.win.location.href, START.google, 'Reconnect asks for what they had allowed, not for less');
  p = await card({ accounts: [account()], writeback: copies({ target: 11, company: true }) });
  assert.match(p.text(box(p)), /through the company's connection/);
  p = await card({ accounts: [account()], writeback: copies({ enabled: false, target: 11, there: 5 }) });
  assert.match(p.text(box(p)), /switched off here\. Still in your calendar: 5/);
  assert.equal(p.$$('.zsch-conncal-wb-sel').length, 0);
  assert.equal(box(p).querySelectorAll('button').length, 1, 'they may still be taken out');
});

test('the site\'s own words', async () => {
  const p = await card({ accounts: [account()], writeback: copies({ target: 11, synced: 2, words: { 'A copy says': 'Ein Eintrag zeigt', '%d in your calendar': '%d im Kalender' } }) });
  assert.match(p.text(box(p)), /Ein Eintrag zeigt/);
  assert.match(p.text(box(p)), /2 im Kalender/);
});
