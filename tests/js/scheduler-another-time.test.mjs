/*
 * Asking for another time, on the Schedule's pages: a time somebody else set.
 *
 *   - The booking sheet says who set it, and asks; it never moves it. The visit's lead may still say who helps.
 *   - The week says it on the visit; the calendar's editor locks the time and leads to the sheet.
 *   - Above the calendar stands what waits for this person's yes or no, and what became of what they asked for.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, settle, fromPhp } from './support/schedule-page.mjs';

const PROJECT = '01J8ZQ4T7M0000000000000001';
const SAM = { user_id: 3, name: 'Sam Example', initials: 'SE', installs: true, me: true };
const RILEY = { user_id: 4, name: 'Riley Example', initials: 'RE', installs: true, me: false };
const WAS = { date: '2026-11-27', start: '09:00', end: '11:00', label: 'Fri Nov 27, 9 to 11 AM' };
const WANTS = { date: '2026-11-30', start: '13:00', end: '15:00', label: 'Mon Nov 30, 1 to 3 PM' };
const ask = (over = {}) => ({ id: 5, appt_id: 111, kind: 'move', status: 'open', who: 'Sam Example', place: '12 Sample Street, Springfield', project_id: PROJECT, was: WAS, wants: WANTS, note: 'The parts <b>come</b> at noon', mine: false, can_answer: true, answered_by: '', answer: '', ...over });
const booked = (over = {}) => ({ appt_id: 111, date: WAS.date, start: WAS.start, end: WAS.end, crew: [3], can_move: true, asks: true, set_words: 'Jordan Example set this time.', ask: null, ...over });
const DAYS = ['2026-11-27', '2026-11-30'].map((date) => ({ date, label: date, off: false, busy: date === '2026-11-30' ? [{ start: '14:00', end: '15:00' }] : [] }));

async function sheet(b = {}, routes = {}, over = {}) {
  const p = page({ routes: {
    '/book/options*': { success: true, token: '', kind: 'install', origin: { ns: '', ref_id: '' }, place: { street: '12 Sample Street', city: 'Springfield', address: '' }, duration_min: 120, hint: null, crew_default: [3], people: [SAM, RILEY], can_book_others: false, booked: booked(b), suggested: null, ...over },
    '/book/days*': { success: true, days: DAYS }, 'POST /events/111/ask': { success: true, ask: ask({ mine: true, can_answer: false }) }, ...routes,
  } });
  p.run('kit', 'visits.js', 'book.js');
  assert.equal(p.win.ZSCHBook.open({ appt: 111 }), true);
  await settle();
  p.did = (path) => p.asked.filter((a) => a.path === path);
  p.head = () => p.$('.zdz-sheet-title').textContent;
  return p;
}
const to = async (p, date, start, end) => {
  await p.press('[data-date="' + date + '"]');
  for (const [w, v] of [['start', start], ['end', end]]) { if (v) { const s = p.$('[data-time="' + w + '"]'); s.value = v; s.dispatchEvent({ type: 'change' }); } }
  await settle();
};

test('the sheet says who set the time, and asks for another one', async () => {
  const p = await sheet();
  assert.equal(p.head(), 'Ask for another time');
  assert.match(p.text(), /Jordan Example set this time\. It is booked for Fri Nov 27, 9 to 11 AM\. Until somebody says yes to another time, it stays\./);
  assert.equal(p.$('[data-zsch-book="go"]').textContent, 'Ask for this time');
  assert.equal(p.$('[data-zsch-book="cancel"]'), null, 'no "Cancel visit"');
  assert.doesNotMatch(p.text(), /cancel it and book again/);
  await p.press('[data-zsch-book="go"]');
  assert.match(p.$('.zsch-bk-err').textContent, /Pick another day, or another time/);

  await to(p, '2026-11-30', '13:00', '15:00');
  assert.match(p.$('.zsch-bk-clash').textContent, /overlaps busy time \(2 to 3 PM\)\. You can still ask\./);
  p.$('textarea').value = ' The parts come at noon ';
  await p.press('[data-zsch-book="go"]');
  assert.deepEqual(p.did('/events/111/ask').map((a) => a.body), [{ kind: 'move', date: '2026-11-30', start: '13:00', end: '15:00', note: 'The parts come at noon', was: '2026-11-27 09:00 11:00' }]);
  assert.equal(p.did('/book/111/move').length, 0, 'nothing is moved');
  assert.equal(p.head(), 'Asked');
  assert.match(p.text(), /You asked for Mon Nov 30, 1 to 3 PM\. Until somebody says yes, it stays at Fri Nov 27, 9 to 11 AM\./);
});

test('one that cannot be asked about here is told, with whom to ask', async () => {
  const p = await sheet({ asks: false, can_move: false, set_words: '', stays: 'A visit over several days is changed by whoever is in charge: ask Jordan Example.' });
  assert.match(p.text(), /ask Jordan Example\./);
  assert.equal(p.$('[data-zsch-book="go"]'), null);
});

test('to have it taken off needs a word why', async () => {
  const p = await sheet();
  await p.press('[data-zsch-book="ask-off"]');
  assert.match(p.$('.zsch-bk-err').textContent, /Say in a few words why/);
  assert.equal(p.did('/events/111/ask').length, 0);
  p.$('textarea').value = 'The customer called it off';
  await p.press('[data-zsch-book="ask-off"]');
  assert.deepEqual(p.did('/events/111/ask')[0].body, { kind: 'cancel', note: 'The customer called it off', was: '2026-11-27 09:00 11:00' });
  assert.match(p.text(), /You asked to have the visit taken off/);
});

test('who helps is the lead\'s to say, and is saved without asking', async () => {
  const p = await sheet({}, { 'POST /book/111/move': { success: true, appointment: { id: 111 }, line: '' } });
  await p.press('[data-user="4"]');
  await p.press('[data-zsch-book="go"]');
  assert.deepEqual(p.did('/book/111/move')[0].body, { date: '2026-11-27', start: '09:00', end: '11:00', crew: [3, 4], client_request_id: p.did('/book/111/move')[0].body.client_request_id }, 'at the time it has');
  assert.equal(p.did('/events/111/ask').length, 0);
  assert.match(p.text(), /Who goes is saved\. The time stays as it is\./);

  const both = await sheet({}, { 'POST /book/111/move': { success: true, appointment: { id: 111 }, line: '' } });
  await both.press('[data-user="4"]');
  await to(both, '2026-11-30', '13:00', '15:00');
  await both.press('[data-zsch-book="go"]');
  assert.deepEqual(both.asked.filter((a) => a.method === 'POST').map((a) => a.path), ['/book/111/move', '/events/111/ask'], 'first who goes, then the time');

  const helper = await sheet({ crew: [4, 3] });
  assert.equal(helper.$('[data-user="4"]').closest('.zsch-bk-field').hidden, true, 'a helper asks about the time alone');
});

test('a refusal stands in the sheet, and a visit moved meanwhile is said once', async () => {
  let n = 0;
  const p = await sheet({}, { 'POST /events/111/ask': () => (n++ ? { success: true, ask: ask() } : { success: false, error: 'Somebody moved this visit just now: it is on Fri Nov 27, 7 to 8 AM.', was: '2026-11-27 07:00 08:00' }) });
  await to(p, '2026-11-30', '13:00', '15:00');
  await p.press('[data-zsch-book="go"]');
  assert.match(p.$('.zsch-bk-err').textContent, /Somebody moved this visit just now/);
  assert.equal(p.$('[data-zsch-book="go"]').disabled, false);
  await p.press('[data-zsch-book="go"]');
  assert.equal(p.did('/events/111/ask')[1].body.was, '2026-11-27 07:00 08:00');
  assert.equal(p.head(), 'Asked');
});

test('on the visit\'s sheet: what is asked, for whoever asked and whoever may answer', async () => {
  const p = await sheet({ asks: false, set_words: '', ask: ask() }, { 'POST /asks/5/answer': { success: true, ask: ask({ status: 'yes' }) } }, { can_book_others: true });
  assert.equal(p.head(), 'Move this visit', 'they may move it all the same');
  assert.match(p.$('.zsch-ask').textContent, /Sam Example asks for Mon Nov 30, 1 to 3 PM.*12 Sample Street, Springfield · instead of Fri Nov 27, 9 to 11 AM/);
  assert.equal(p.$('.zsch-ask-word').textContent, '“The parts <b>come</b> at noon”', 'words are words');
  await p.press('[data-ask-does="yes"]');
  assert.deepEqual(p.did('/asks/5/answer')[0].body, { yes: true, note: '' });
  assert.match(p.text(), /Moved to Mon Nov 30, 1 to 3 PM\. Sam Example is told\./);

  const mine = await sheet({ ask: ask({ mine: true, can_answer: false }) }, { 'POST /asks/5/back': { success: true } });
  assert.match(mine.$('.zsch-ask').textContent, /You asked for Mon Nov 30, 1 to 3 PM.*Until somebody says yes, it stays at/);
  await mine.press('[data-ask-does="back"]');
  assert.match(mine.text(), /Taken back\. It stays at Fri Nov 27, 9 to 11 AM\./);
});

/* ── above the calendar ───────────────────────────────────────── */

async function strip(answer, routes = {}, setup = {}) {
  const p = page({ html: '<div id="host" hidden></div>', ...setup, routes: { '/asks': typeof answer === 'function' ? answer : () => answer, ...routes } });
  p.run('kit', 'visits.js', 'book.js');
  p.host = p.$('#host');
  p.again = p.win.ZSCHBook.asks(p.host);
  p.again();
  await settle();
  return p;
}

test('nothing asked: nothing shown', async () => {
  const p = await strip({ success: true, to_answer: [], mine: [] });
  assert.equal(p.host.hidden, true);
  assert.equal(p.host.children.length, 0);
  assert.equal(p.win.ZSCHBook.asks(p.host), p.again, 'one list an element');
});

test('no, with a word why; the list is read again', async () => {
  let open = true;
  const p = await strip(() => ({ success: true, to_answer: open ? [ask()] : [], mine: [] }), { 'POST /asks/5/answer': () => { open = false; return { success: true, ask: ask({ status: 'no' }) }; } });
  assert.equal(p.host.hidden, false);
  await p.press('[data-ask-does="no"]');
  assert.equal(p.asked.length, 1, 'not sent yet');
  const why = p.host.querySelector('input');
  assert.equal(p.doc.activeElement === why, true);
  p.again();
  await settle();
  assert.equal(p.asked.length, 1, 'nothing is drawn anew under somebody who writes');
  why.value = ' The customer is away ';
  p.$('[data-ask-does="no-go"]').focus();
  await p.press('[data-ask-does="no-go"]');
  assert.deepEqual(p.asked.filter((a) => a.path === '/asks/5/answer')[0].body, { yes: false, note: 'The customer is away' });
  p.again();
  await settle();
  assert.equal(p.host.hidden, true);
});

test('"No" pressed by mistake: Back has Yes and No again, and nothing was sent', async () => {
  const p = await strip({ success: true, to_answer: [ask()], mine: [] });
  await p.press('[data-ask-does="no"]');
  assert.equal(p.$('[data-ask-does="yes"]'), null);
  await p.press('[data-ask-does="return"]');
  assert.deepEqual([...p.host.querySelectorAll('button')].map((b) => b.textContent), ['Yes', 'No']);
  assert.equal(p.doc.activeElement === p.$('[data-ask-does="no"]'), true, 'where they were');
  assert.equal(p.host.querySelector('input'), null);
  assert.equal(p.asked.length, 1);
});

test('what became of it, for whoever asked', async () => {
  const says = async (over) => (await strip({ success: true, to_answer: [], mine: [ask({ mine: true, can_answer: false, note: 'x', answered_by: 'Jordan Example', ...over })] })).host.textContent;
  assert.match(await says({ status: 'yes' }), /^Yes: Mon Nov 30, 1 to 3 PM.*Jordan Example said yes$/);
  assert.match(await says({ status: 'no', answer: 'Away then' }), /^No: it stays at Fri Nov 27, 9 to 11 AM.*Jordan Example said no“Away then”$/);
  assert.match(await says({ status: 'yes', kind: 'cancel', wants: null }), /^Yes: the visit is taken off/);
  assert.match(await says({ status: 'no', kind: 'cancel', wants: null }), /^No: the visit stays/);
  assert.match(await says({ status: 'gone' }), /^The visit has changed\. What you asked for is closed\./);
  assert.match(await says({ status: 'late', answered_by: '' }), /^Nobody answered before the visit\..*Mon Nov 30, 1 to 3 PM/);
  assert.match(await says({ kind: 'cancel', wants: null }), /^You asked to have this visit taken off.*Take it back$/);
});

test('an answer that was refused stands in its row; a list that cannot be read changes nothing', async () => {
  let fail = false;
  const p = await strip(() => (fail ? { success: false, error: 'x' } : { success: true, to_answer: [ask()], mine: [] }), { 'POST /asks/5/answer': { success: false, error: 'Jordan Example has said yes already.' } });
  await p.press('[data-ask-does="yes"]');
  assert.equal(p.host.querySelector('.zsch-bk-err').textContent, 'Jordan Example has said yes already.');
  assert.equal(p.$('[data-ask-does="yes"]').disabled, false);
  fail = true;
  p.again();
  await settle();
  assert.equal(p.host.hidden, false);
});

test('an account in Privacy View is asked nothing', async () => {
  const p = await strip({ success: true, to_answer: [ask()], mine: [] }, {}, { data: { pv: '1' } });
  assert.equal(p.asked.length, 0);
  assert.equal(p.host.hidden, true);
});

/* ── the week, and the calendar's editor ──────────────────────── */

const visit = (over = {}) => ({ id: 111, owner_id: 3, crew: [3], kind: 'install', title: '12 Sample Street, Springfield', project_id: PROJECT, project_code: 'P-1001', can_move: true, test: false, date: '2026-11-25', start: '14:00', end: '16:00', all_day: false, asks: false, set_words: '', ask: null, ...over });

async function week(v, over = {}) {
  const opened = [];
  const p = page({ width: 1000, html: '<div id="host"></div>', globals: { ZSCHBook: { open: (a) => { opened.push({ ...a }); return true; }, isOpen: () => false } }, routes: { '/board*': {
    success: true, start: '2026-11-23', today: '2026-11-25', days: [{ date: '2026-11-25', label: 'Wed Nov 25' }], people: [{ ...SAM, color: '' }], visits: [visit(v)], busy: [], hints: [], needs_day: null, can_book: true, can_search: true, can_book_others: true, read_only: false, ...over,
  } } });
  p.run('kit', 'visits.js', 'board.js');
  p.$('#host').width = 1000;
  p.win.ZSCHBoard.mount(p.$('#host'));
  await settle();
  p.opened = opened;
  p.link = () => p.$('.zsch-bd-card .zsch-bd-link');
  return p;
}

test('the week: Ask for another time, what is asked, and Answer', async () => {
  const mine = await week({ asks: true });
  assert.equal(mine.link().textContent, 'Ask for another time');
  await mine.press('[data-bd="ask"]');
  assert.deepEqual(mine.opened, [{ ns: 'project', ref: PROJECT, appt: 111 }]);
  assert.equal((await week({ asks: true, ask: ask({ mine: true, can_answer: false }) })).$('.zsch-bd-asked').textContent, 'You asked for Mon Nov 30, 1 to 3 PM');
  const theirs = await week({ ask: ask(), kind: 'other', project_id: null });
  assert.equal(theirs.$('.zsch-bd-asked').textContent, 'Sam Example asks for Mon Nov 30, 1 to 3 PM');
  assert.equal(theirs.link().textContent, 'Answer', 'also on a visit that is no booked one');
  assert.equal((await week({})).link().textContent, 'Move');
  assert.equal((await week({ asks: true }, { read_only: true })).link(), null);
});

test('the calendar\'s editor shows the time, does not change it, and leads to the sheet', async () => {
  const WIDGET = fromPhp('widget');
  const event = (over) => ({ id: 9, title: 'Casey Exampleton', scope: 'shared', owner_user_id: 3, owner_name: 'Sam Example', participant_ids: [], start_utc: '2026-11-25T15:00:00Z', end_utc: '2026-11-25T16:00:00Z', is_all_day: false, busy_status: 'busy', location: '', body: '', attendees: [], rrule: '', ...over });
  const opened = [];
  let now = event({ asks: true, set_words: 'Jordan Example set this time.' });
  const p = page({ html: WIDGET.html, data: { ...WIDGET.page.zschVisits }, globals: { zschData: { ...WIDGET.page.zschData }, ZSCHBook: { open: (a) => { opened.push({ ...a }); }, isOpen: () => false, asks: (host) => () => { p.drew = host.id; } } },
    routes: { '/team': { success: true, members: [] }, '/events?*': () => ({ success: true, events: [now] }), '/availability*': { success: true, availability: [] }, '/events/9/project': { success: true, linked: null, held: false, can: true, suggestions: [] }, '/events/9/participants': { participants: [] } } });
  p.$('#zsch-widget').box = { top: 10, bottom: 700, height: 690 };
  p.run('kit', 'visits.js', 'widget.js');
  await settle(30);
  assert.equal(p.drew, 'zsch-asks', 'what is asked is drawn above the calendar');
  const open = async () => { p.win.zschOpenAppointment(9, '2026-11-25'); await settle(30); };
  const locked = () => ['start', 'end', 'allday', 'repeat', 'title', 'body'].map((f) => p.$('#zsch-f-' + f).disabled);
  await open();
  assert.deepEqual(locked(), [true, true, true, true, false, false]);
  assert.equal(p.$('#zsch-delete').hidden, true);
  assert.equal(p.$('#zsch-ask-time').hidden, false);
  assert.equal(p.$('#zsch-ask-time-line').textContent, 'Jordan Example set this time. Until somebody says yes to another one, it stays.');
  await p.press('#zsch-ask-time-go');
  assert.deepEqual(opened, [{ appt: 9 }]);
  assert.equal(p.$('#zsch-modal').hidden, true);
  now = event({ stays: 'That visit is over, so its time stays.' });
  await open();
  assert.deepEqual(locked(), [true, true, true, true, false, false], 'one that cannot be asked about');
  assert.deepEqual([p.$('#zsch-ask-time-line').textContent, p.$('#zsch-ask-time-go').hidden, p.$('#zsch-delete').hidden], ['That visit is over, so its time stays.', true, true]);
  now = event();
  await open();
  assert.deepEqual(locked(), [false, false, false, false, false, false], 'the next one is as it always was');
  assert.deepEqual([p.$('#zsch-delete').hidden, p.$('#zsch-ask-time').hidden], [false, true]);
});
