/*
 * "Ask to see" under a photo's placeholder (zorderz/assets/js/zdz-pv-ask.js), and the sheet an administrator answers it on
 * (zdz-pv-decide.js). Each test runs the shipped script itself.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { El, page, read, settle } from './support/privacy-view-dom.mjs';

const ASK = 'zorderz/assets/js/zdz-pv-ask.js';
const DECIDE = 'zorderz/assets/js/zdz-pv-decide.js';

const ASK_WORDS = {
  ask: 'Ask to see', lead: 'Hidden.', why: 'Why?', send: 'Send', cancel: 'Cancel', asked: 'Asked. Waiting.', allowed: 'Allowed until %s',
  denied: 'Not allowed.', lapsed: 'No answer.', expired: 'The hour is over.', taken_back: 'Taken back.', again: 'Ask again.', checking: 'Checking', error: 'No answer from the site.',
  refused: { reason: 'Say why in one line.', limit_day: 'Twenty is the most.', already_asked: 'Asked already.', nobody: 'Nobody is chosen.' },
};
const LOCALE = ['en-US'];
/** The same value made here: what a script built in its own page is never of the same kind as the test's. */
const plain = (v) => JSON.parse(JSON.stringify(v));
const clockTime = (ts) => new Date(ts * 1000).toLocaleTimeString(LOCALE, { hour: 'numeric', minute: '2-digit' });

/** A placeholder with the bar under it, on the account's page. */
function bar(...given) {
  const flag = given.length ? given[0] : '1';   // (an absent flag is one of the cases)
  const id = given.length > 1 ? given[1] : 41, opt = given[2] || {};
  const heard = [];
  const p = page(ASK, {
    zdzData: { privacyView: flag, ajaxUrl: 'https://app.example.com/wp-admin/admin-ajax.php?lang=en', nonce: 'nonce-1' },
    zdzPvAskText: ASK_WORDS,
    ZDZ: { ui: { locale: () => LOCALE } },
  });
  const box = new El('div');
  const st = p.ctx.ZDZPvAsk.mount(box, id, Object.assign({ onAllowed: (until, ask) => heard.push(['allowed', until, ask]), onEnded: () => heard.push(['ended']) }, opt));
  const say = () => { const e = box.one('.zdz-pvask-say'); return e ? e.textContent : null; };
  const shown = (c) => { const e = box.one(c); return !!e && !e.hidden; };
  const until = (minutes) => Math.floor(p.clock.now / 1000) + minutes * 60;
  return { p, box, st, heard, say, shown, until, answer: (d) => p.last().reply({ success: true, data: d }) };
}

test('the bar is drawn for an account in Privacy View only', async () => {
  for (const on of ['1', true, 1, 'yes']) {
    const b = bar(on);
    assert.ok(b.st && b.box.one('.zdz-pvask-go'), String(on));
    assert.equal(b.p.asked.length, 1);
  }
  for (const off of ['', '0', 'false', 'FALSE', false, 0, null, undefined]) {
    const b = bar(off);
    assert.equal(b.st, null, String(off));
    assert.equal(b.p.asked.length, 0, 'nothing is asked of the server');
    assert.equal(b.box.children.length, 0);
  }
});

test('a photo with no number has no bar', () => {
  for (const id of [0, -4, 'photo', undefined]) {
    const b = bar('1', id);
    assert.equal(b.st, null);
    assert.equal(b.box.hidden, true);
    assert.equal(b.p.asked.length, 0);
  }
});

test('both requests are a form POST with their fields in the body and nothing in the address', async () => {
  const b = bar();
  const first = b.p.last();
  assert.equal(first.url, 'https://app.example.com/wp-admin/admin-ajax.php');
  assert.equal(first.o.method, 'POST');
  assert.equal(first.o.credentials, 'same-origin');
  assert.equal(first.o.cache, 'no-store');
  assert.deepEqual(first.fields, { action: 'zdz_pv_ask_state', nonce: 'nonce-1', media_id: '41' });
  await b.answer({ status: 'none', can_ask: true });
  b.box.one('.zdz-pvask-go').fire('click');
  b.box.one('.zdz-pvask-why').value = '  To check\n the   corner ';
  b.box.one('.zdz-pvask-send').fire('click');
  const ask = b.p.last();
  assert.equal(ask.url, first.url);
  assert.equal(ask.o.method, 'POST');
  assert.deepEqual(ask.fields, { action: 'zdz_pv_ask', nonce: 'nonce-1', media_id: '41', reason: 'To check the corner' });
});

test('ask, wait, allowed, and the hour ends', async () => {
  const b = bar();
  assert.equal(b.say(), 'Checking');
  await b.answer({ status: 'none', can_ask: true });
  assert.equal(b.say(), 'Hidden.');
  assert.ok(b.shown('.zdz-pvask-go') && !b.shown('.zdz-pvask-form'));

  b.box.one('.zdz-pvask-go').fire('click');
  assert.ok(b.shown('.zdz-pvask-form') && !b.shown('.zdz-pvask-go'));
  assert.ok(b.box.one('.zdz-pvask-why').focused);
  b.box.one('.zdz-pvask-why').value = 'To see the corner';
  const enter = b.box.one('.zdz-pvask-why').fire('keydown', { key: 'Enter' });
  assert.ok(enter.prevented, 'Enter sends, and submits nothing else');
  assert.ok(b.box.one('.zdz-pvask-send').disabled);
  await b.p.last().reply({ success: true, data: { ask_id: 9 } });
  assert.equal(b.say(), 'Asked. Waiting.');
  assert.ok(!b.shown('.zdz-pvask-form'));

  assert.equal(b.p.last().fields.action, 'zdz_pv_ask_state', 'the state is read at once');
  await b.answer({ status: 'asked', can_ask: false, why: 'already_asked' });
  assert.equal(b.say(), 'Asked. Waiting.');
  const before = b.p.asked.length;
  await b.p.clock.run(15000);
  assert.equal(b.p.asked.length, before + 1, 'and again every 15 seconds while it waits');

  const until = b.until(60);
  await b.answer({ status: 'allowed', ask_id: 9, until_ts: until, can_ask: false });
  assert.equal(b.say(), 'Allowed until ' + clockTime(until));
  assert.deepEqual(b.heard, [['allowed', until, 9]]);
  await b.p.clock.run(20000);
  await b.answer({ status: 'allowed', ask_id: 9, until_ts: until, can_ask: false });
  assert.deepEqual(b.heard, [['allowed', until, 9]], 'said once, not at every look');

  // the last look falls just after the hour, whatever the 20 seconds say
  b.p.clock.now = until * 1000 - 5000;
  b.p.ctx.ZDZPvAsk.mount(b.box, 41, { onAllowed: () => b.heard.push(['again']), onEnded: () => b.heard.push(['ended']) });
  await b.answer({ status: 'allowed', ask_id: 9, until_ts: until, can_ask: false });
  assert.equal(b.p.clock.next(), 7000);
  await b.p.clock.run(7000);
  await b.answer({ status: 'expired', ask_id: 9, can_ask: true });
  assert.deepEqual(b.heard.slice(1), [['again'], ['ended']]);
  assert.equal(b.say(), 'The hour is over. Ask again.');
  assert.ok(b.shown('.zdz-pvask-go'));
});

test('an approval taken back reaches an open page at the next look', async () => {
  const b = bar();
  await b.answer({ status: 'allowed', ask_id: 9, until_ts: b.until(50), can_ask: false });
  assert.equal(b.p.clock.next(), 20000);
  await b.p.clock.run(20000);
  await b.answer({ status: 'taken_back', ask_id: 9, can_ask: true });
  assert.deepEqual(b.heard.map((h) => h[0]), ['allowed', 'ended']);
  assert.equal(b.say(), 'Taken back. Ask again.');
});

test('no answer, or one that is not data, ends an approval on the page at once', async () => {
  const wall = (b) => b.p.last().reply('<html>A wall</html>', 200);
  const lost = (b) => b.p.last().fail();
  const refused = (b) => b.p.last().reply({ success: false, data: { why: 'nonce' } });
  const list = (b) => b.p.last().reply('0');
  for (const bad of [wall, lost, refused, list]) {
    const b = bar();
    await b.answer({ status: 'allowed', ask_id: 9, until_ts: b.until(50), can_ask: false });
    await b.p.clock.run(20000);
    await bad(b);
    assert.deepEqual(b.heard.map((h) => h[0]), ['allowed', 'ended'], bad.name || String(bad));
    assert.equal(b.say(), 'No answer from the site.');
    // and it asks again: after 10 seconds, then 20, then 40, at most two minutes
    const waits = [];
    for (let i = 0; i < 6; i++) { waits.push(b.p.clock.next()); await b.p.clock.run(b.p.clock.next()); await bad(b); }
    assert.deepEqual(waits, [10000, 20000, 40000, 80000, 120000, 120000]);
    assert.equal(b.heard.length, 2, 'said once');
    await b.p.clock.run(b.p.clock.next());
    await b.answer({ status: 'allowed', ask_id: 9, until_ts: b.until(40), can_ask: false });
    assert.equal(b.heard.length, 3, 'a fresh yes is a yes again');
  }
});

test('a request that hangs is given up after 15 seconds', async () => {
  const b = bar();
  assert.equal(b.p.clock.next(), 15000);
  await b.p.clock.run(15000);
  await settle();
  assert.equal(b.say(), 'No answer from the site.');
});

test('an approval past its time, or with no number, is no approval', async () => {
  for (const s of [{ until_ts: -1, ask_id: 9 }, { until_ts: 1, ask_id: 9 }, { ask_id: 9 }, { until_ts: 60, ask_id: 0 }]) {
    const b = bar();
    const until = s.until_ts === 60 ? b.until(60) : s.until_ts;
    await b.answer(Object.assign({}, s, { status: 'allowed', until_ts: until }));
    assert.deepEqual(b.heard, [], JSON.stringify(s));
  }
});

test('one line of why, and at most 200 characters as a person counts them', async () => {
  const b = bar();
  await b.answer({ status: 'none', can_ask: true });
  const sent = b.p.asked.length;
  const why = b.box.one('.zdz-pvask-why');
  for (const bad of ['', '   \n ', 'a'.repeat(201)]) {
    why.value = bad;
    b.box.one('.zdz-pvask-send').fire('click');
    assert.equal(b.p.asked.length, sent, JSON.stringify(bad.slice(0, 8)));
    assert.equal(b.say(), 'Say why in one line.');
  }
  why.value = '\u{1F50E}'.repeat(200);
  b.box.one('.zdz-pvask-send').fire('click');
  assert.equal(b.p.asked.length, sent + 1);
});

test('a refused ask says why, keeps the line, and can be sent again', async () => {
  const b = bar();
  await b.answer({ status: 'none', can_ask: true });
  b.box.one('.zdz-pvask-go').fire('click');
  b.box.one('.zdz-pvask-why').value = 'To see the corner';
  b.box.one('.zdz-pvask-send').fire('click');
  const n = b.p.asked.length;
  b.box.one('.zdz-pvask-send').fire('click');
  assert.equal(b.p.asked.length, n, 'one at a time');
  await b.p.last().reply({ success: false, data: { why: 'limit_day' } });
  assert.equal(b.say(), 'Twenty is the most.');
  assert.equal(b.box.one('.zdz-pvask-why').value, 'To see the corner');
  assert.equal(b.box.one('.zdz-pvask-send').disabled, false);
  b.box.one('.zdz-pvask-send').fire('click');
  await b.p.last().reply({ success: false, data: { why: 'constructor' } });
  assert.equal(b.say(), 'No answer from the site.', 'a word it does not know is a plain error');
  b.box.one('.zdz-pvask-send').fire('click');
  await b.p.last().fail();
  assert.equal(b.say(), 'No answer from the site.');
});

test('Cancel puts the bar back as it was', async () => {
  const b = bar();
  await b.answer({ status: 'none', can_ask: true });
  b.box.one('.zdz-pvask-go').fire('click');
  b.box.one('.zdz-pvask-why').value = 'half a line';
  b.box.one('.zdz-pvask-cancel').fire('click');
  assert.ok(b.shown('.zdz-pvask-go') && !b.shown('.zdz-pvask-form'));
  assert.equal(b.box.one('.zdz-pvask-why').value, '');
  assert.equal(b.say(), 'Hidden.');
});

test('a photo that cannot be asked for has no bar at all', async () => {
  for (const why of ['not_askable', 'not_ready']) {
    const b = bar();
    await b.answer({ status: 'none', can_ask: false, why });
    assert.equal(b.box.hidden, true, why);
    assert.equal(b.p.clock.next(), null, 'and is not asked about again');
  }
  const b = bar();
  await b.answer({ status: 'allowed', ask_id: 9, until_ts: b.until(50) });
  await b.p.clock.run(20000);
  await b.answer({ status: 'none', can_ask: false, why: 'not_askable' });
  assert.deepEqual(b.heard.map((h) => h[0]), ['allowed', 'ended'], 'one that became private goes back too');
});

test('a refusal it can say is said, without a button', async () => {
  const b = bar();
  await b.answer({ status: 'none', can_ask: false, why: 'nobody' });
  assert.equal(b.say(), 'Nobody is chosen.');
  assert.ok(!b.shown('.zdz-pvask-go'));
  const c = bar();
  await c.answer({ status: 'denied', can_ask: false, why: 'limit_day' });
  assert.equal(c.say(), 'Not allowed. Twenty is the most.');
});

test('it stops looking after half an hour of waiting', async () => {
  const b = bar();
  for (let i = 0; i < 200 && b.p.clock.next() !== null; i++) {
    await b.answer({ status: 'asked', can_ask: false, why: 'already_asked' });
    if (b.p.clock.next() !== null) { await b.p.clock.run(b.p.clock.next()); }
  }
  assert.equal(b.p.clock.next(), null);
  assert.equal(b.p.asked.length, 121, 'the first look and one every 15 seconds for 30 minutes');
});

test('taken away, nothing goes on: no timer, no late answer, no word to the app', async () => {
  const b = bar();
  const late = b.p.last();
  b.p.ctx.ZDZPvAsk.unmount(b.box);
  assert.equal(b.box.children.length, 0);
  assert.ok(!b.box.names.has('zdz-pvask'));
  await late.reply({ success: true, data: { status: 'allowed', ask_id: 9, until_ts: b.until(50) } });
  assert.deepEqual(b.heard, []);
  assert.equal(b.p.clock.next(), null);
  b.p.ctx.ZDZPvAsk.unmount(b.box);
  b.p.ctx.ZDZPvAsk.unmount(null);
});

test('another photo in the same place takes over, and the first one\'s answer is not used', async () => {
  const b = bar();
  const first = b.p.last();
  const heard = [];
  b.p.ctx.ZDZPvAsk.mount(b.box, 42, { onAllowed: (u, a) => heard.push(a) });
  assert.equal(b.p.last().fields.media_id, '42');
  await first.reply({ success: true, data: { status: 'allowed', ask_id: 9, until_ts: b.until(50) } });
  assert.deepEqual(b.heard, []);
  assert.deepEqual(heard, []);
  assert.equal(b.say(), 'Checking');
  await b.answer({ status: 'allowed', ask_id: 10, until_ts: b.until(50) });
  assert.deepEqual(heard, [10]);
});

test('an app\'s own mistake does not stop the bar', async () => {
  const b = bar('1', 41, { onAllowed: () => { throw new Error('the app'); }, onEnded: () => { throw new Error('the app'); } });
  await b.answer({ status: 'allowed', ask_id: 9, until_ts: b.until(50) });
  await b.p.clock.run(20000);
  await b.answer({ status: 'taken_back', can_ask: true });
  assert.equal(b.say(), 'Taken back. Ask again.');
});

test('the server hands over every word the two scripts ask for', () => {
  const php = read('zorderz/inc/class-zdz-privacy-asks.php');
  const part = (name) => { const i = php.indexOf('function ' + name + '('); return php.slice(i, php.indexOf('\n\t}\n', i)); };
  const keys = (s) => new Set([...s.matchAll(/'([a-z_]+)'\s*=>/g)].map((m) => m[1]));
  for (const [file, fn, status] of [
    [ASK, 'ask_words', ['asked', 'denied', 'lapsed', 'expired', 'taken_back']],
    [DECIDE, 'decide_words', ['asked', 'lapsed', 'expired', 'denied', 'taken_back']],
  ]) {
    const have = keys(part(fn));
    const want = [...read(file).matchAll(/\bword\('([a-z_]+)'/g)].map((m) => m[1]).concat(status);
    assert.ok(want.length > 10);
    for (const k of want) { assert.ok(have.has(k), fn + ': ' + k); }
  }
  // and each script fails quietly on a page that gave it no words
  const p = page(ASK, { zdzData: { privacyView: '1' } });
  p.ctx.ZDZPvAsk.mount(new El('div'), 41, {});
  assert.equal(p.last().url, '/wp-admin/admin-ajax.php');
});

/* ---- the sheet an administrator answers on ---- */

const DECIDE_WORDS = {
  title: 'Ask to see a photo', asked: 'Waiting for your answer.', waits_for: 'Waiting for %s to answer.', lapsed: 'Lapsed.', allowed: 'Allowed until %s.', expired: 'Over.', denied: 'Denied.',
  taken_back: 'Taken back.', picture: 'The photo', gone: 'Gone.', taken: 'Taken', by: 'by %s', now: 'Now', private: 'Private', asked_by: 'Asked by', why: 'Why', allow: 'Allow', deny: 'Deny',
  take_back: 'Take back', close: 'Close', done: 'Done.', failed: 'Not opened.', warning: 'It may stay in the chat.',
};

function sheet(search, answers = {}, opt = {}) {
  const calls = [], sheets = [], toasts = [];
  const ui = {
    locale: () => LOCALE,
    rest: (path, o) => { calls.push({ path, method: o.method, body: o.body }); const a = answers[o.method + ' ' + path]; return a instanceof Error ? Promise.reject(a) : Promise.resolve(a === undefined ? null : a); },
    sheet: (s) => sheets.push(s),
    toast: (t, k) => toasts.push([t, k && k.kind]),
  };
  const p = page(DECIDE, { ZDZ: { ui }, zdzPvDecideText: DECIDE_WORDS }, Object.assign({ search }, opt));
  return { p, calls, sheets, toasts };
}
const PATH = 'zorderz/v1/privacy-view/asks/41';
const RECORD = {
  id: 41, status: 'asked', can_decide: true, account: 'Practice Person', reason: '<b>Why</b> & "so"', asked_ts: 1777900000,
  photo: { url: 'https://app.example.com/wp-json/zorderz/v1/user-media/7', taken_ts: 1777800000, taken_by: 'Sam <i>Example</i>', private: false },
};

test('the notice\'s address opens the sheet once, and leaves the address clean', async () => {
  const s = sheet('?tab=1&zdz_pv_ask=41&x=2#top', { ['GET ' + PATH]: RECORD });
  await settle();
  assert.deepEqual(s.calls, [{ path: PATH, method: 'GET', body: undefined }]);
  assert.equal(s.sheets.length, 1);
  assert.deepEqual(s.p.replaced, [{ state: { kept: 1 }, url: '/?tab=1&x=2#top' }]);
});

test('no ask in the address, or one that is no number: nothing happens', async () => {
  for (const q of ['', '?tab=1', '?zdz_pv_ask=', '?zdz_pv_ask=0', '?zdz_pv_ask=41x', '?zdz_pv_ask=-4', '?my_zdz_pv_ask=41', '?zdz_pv_ask=1234567890123']) {
    const s = sheet(q);
    await settle();
    assert.deepEqual([s.calls, s.sheets, s.p.replaced], [[], [], []], q);
  }
});

test('a page still loading waits for its load', async () => {
  const s = sheet('?zdz_pv_ask=41', { ['GET ' + PATH]: RECORD }, { ready: 'interactive' });
  await settle();
  assert.equal(s.calls.length, 0);
  s.p.load();
  await settle();
  assert.equal(s.sheets.length, 1);
});

test('the sheet shows the photo, who asked and why, as text, and what an answer means', async () => {
  const s = sheet('?zdz_pv_ask=41', { ['GET ' + PATH]: RECORD });
  await settle();
  const { title, body, actions } = s.sheets[0];
  assert.equal(title, 'Ask to see a photo');
  assert.equal(body.one('img').src, RECORD.photo.url);
  assert.equal(body.one('img').alt, 'The photo');
  const facts = body.all('dd').map((d) => d.textContent);
  assert.ok(facts[0].endsWith('by Sam <i>Example</i>'), facts[0]);
  assert.ok(facts[1].startsWith('Practice Person, '), facts[1]);
  assert.equal(facts[2], '“<b>Why</b> & "so"”');
  assert.equal(body.one('.zdz-pvdecide-status').textContent, 'Waiting for your answer.');
  assert.equal(body.one('.zdz-pvdecide-warn').textContent, 'It may stay in the chat.');
  assert.deepEqual(plain(actions.map((a) => a.label)), ['Allow', 'Deny']);
});

test('Allow, Deny and Take back each send one request, and say how it stands', async () => {
  const until = 1777903600;
  const s = sheet('?zdz_pv_ask=41', {
    ['GET ' + PATH]: RECORD,
    ['POST ' + PATH + '/decide']: { id: 41, status: 'allowed', until_ts: until },
    ['POST ' + PATH + '/take-back']: { id: 41, status: 'taken_back' },
  });
  await settle();
  await s.sheets[0].actions[0].onClick();
  await s.sheets[0].actions[1].onClick();
  assert.deepEqual(plain(s.calls.slice(1)), [
    { path: PATH + '/decide', method: 'POST', body: { decision: 'allow' } },
    { path: PATH + '/decide', method: 'POST', body: { decision: 'deny' } },
  ]);
  assert.equal(s.toasts[0][0], 'Allowed until ' + clockTime(until) + '.');

  const t = sheet('?zdz_pv_ask=41', { ['GET ' + PATH]: Object.assign({}, RECORD, { status: 'allowed', until_ts: until, can_decide: false, can_take_back: true }), ['POST ' + PATH + '/take-back']: { id: 41, status: 'taken_back' } });
  await settle();
  assert.deepEqual(plain(t.sheets[0].actions.map((a) => a.label)), ['Take back', 'Close']);
  await t.sheets[0].actions[0].onClick();
  assert.deepEqual(plain(t.calls[1]), { path: PATH + '/take-back', method: 'POST', body: {} });
  assert.deepEqual(t.toasts, [['Taken back.', undefined]]);
});

test('an administrator who may not answer sees who can, and no button to answer with', async () => {
  const s = sheet('?zdz_pv_ask=41', { ['GET ' + PATH]: Object.assign({}, RECORD, { can_decide: false, notified: 'Riley $& Example' }) });
  await settle();
  assert.deepEqual(plain(s.sheets[0].actions.map((a) => a.label)), ['Close']);
  assert.equal(s.sheets[0].body.one('.zdz-pvdecide-status').textContent, 'Waiting for Riley $& Example to answer.');
});

test('a photo that is gone, or private, says so', async () => {
  const gone = sheet('?zdz_pv_ask=41', { ['GET ' + PATH]: Object.assign({}, RECORD, { photo: null, can_decide: false }) });
  await settle();
  assert.equal(gone.sheets[0].body.one('.zdz-pvdecide-gone').textContent, 'Gone.');
  assert.equal(gone.sheets[0].body.one('img'), null);
  const priv = sheet('?zdz_pv_ask=41', { ['GET ' + PATH]: Object.assign({}, RECORD, { photo: Object.assign({}, RECORD.photo, { private: true }), can_decide: false }) });
  await settle();
  assert.ok(priv.sheets[0].body.all('dd').some((d) => d.textContent === 'Private'));
});

test('an ask that cannot be read says so and opens no sheet', async () => {
  const s = sheet('?zdz_pv_ask=41', { ['GET ' + PATH]: new Error('That ask is not here.') });
  await settle();
  assert.equal(s.sheets.length, 0);
  assert.deepEqual(s.toasts, [['That ask is not here.', 'error']]);
  const none = page(DECIDE, {}, { search: '?zdz_pv_ask=41' });
  assert.equal(typeof none.ctx.ZDZPvDecide.open, 'function', 'and without the kit of parts it does nothing');
});
