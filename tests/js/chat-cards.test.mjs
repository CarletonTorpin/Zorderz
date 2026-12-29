/*
 * The cards of an answer that a person presses (chat.js): an email draft, a held change that can also be finished in its
 * app, and a post for a team channel.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, answered } from './support/chat-page.mjs';

const ID = 'ab'.repeat(16);
const DRAFT = '[ZDZ_EMAIL_DRAFT:Alex]\nto: alex@example.com\nsubject: A new bench\n---\nHi Alex\n[/ZDZ_EMAIL_DRAFT]';
const ASKED = 'Alex was emailed on May 3, 2026. Open it anyway?';

async function shown(answer, replies = {}, features = {}) {
  const opened = [];
  const p = page({ ...answered(answer), 'POST /compose': [{ mode: 'inbox', token: ID, app: 'inbox' }], 'POST /email/sent': [{ logged: 1 }], ...replies }, {
    chat: { features: { compose: true, emailSent: true, emailRest: true, dm: true, ...features } },
    win: { Bridge: { loadApp: (app, o) => opened.push([app, JSON.parse(JSON.stringify(o))]) }, zdzData: { apps: [{ id: 'inbox', nm: 'Email' }] } },
  });
  p.opened = opened;
  await p.ask('Write to Alex');
  await p.poll();
  p.asked.splice(0);
  p.sent.splice(0);
  return p;
}

/* ── a second email to one customer ── */

test('a customer who was written to: the draft opens only after "Open anyway", once, and is noted', async () => {
  const p = await shown(DRAFT, { 'POST /email/check': [{ ask: ASKED }] });
  await p.press('Open in Email');
  assert.equal(p.doc.body.querySelector('.zana-card-ask').textContent, ASKED + 'Open anywayNot now');
  assert.deepEqual(p.opened, []);
  assert.deepEqual(JSON.parse(JSON.stringify(p.sent[0])), { to: 'alex@example.com', name: 'Alex', subject: 'A new bench' });
  await p.press('Open anyway');
  assert.deepEqual(p.opened, [['inbox', { handoff: ID }]]);
  assert.equal(p.doc.body.querySelector('.zana-card-ask'), null);
  await p.press('Open in Email');
  assert.deepEqual(p.asked, ['POST /email/check', 'POST /compose', 'POST /email/sent', 'POST /compose'], 'asked once, noted once');
});

test('"Not now" opens nothing and the draft can be pressed again', async () => {
  const p = await shown(DRAFT, { 'POST /email/check': [{ ask: ASKED }] });
  await p.press('Open in Email');
  await p.press('Not now');
  assert.deepEqual(p.opened, []);
  assert.equal(p.button('Open in Email').disabled, false);
  assert.deepEqual(p.asked, ['POST /email/check'], 'nothing is noted');
});

test('nobody written to, or no answer from the server: the draft opens at once', async () => {
  for (const reply of [{ ask: '' }, new Error('away')]) {
    const p = await shown(DRAFT, { 'POST /email/check': [reply] });
    await p.press('Open in Email');
    assert.equal(p.opened.length, 1);
  }
});

test('no rest period: nothing is asked; the mail link is left to the browser and noted once', async () => {
  const p = await shown(DRAFT, {}, { emailRest: false });
  const link = p.doc.body.querySelectorAll('a').find((a) => a.textContent === 'Open in Mail');
  let stopped = 0;
  link.fire('click', { preventDefault() { stopped++; } });
  link.fire('click', { preventDefault() { stopped++; } });
  await p.settle();
  assert.equal(stopped, 0);
  assert.deepEqual(p.asked, ['POST /email/sent']);
});

test('the mail link waits for the same question', async () => {
  const p = await shown(DRAFT, { 'POST /email/check': [{ ask: ASKED }] });
  const link = p.doc.body.querySelectorAll('a').find((a) => a.textContent === 'Open in Mail');
  let stopped = 0;
  link.fire('click', { preventDefault() { stopped++; } });
  await p.settle();
  assert.equal(stopped, 1);
  await p.press('Open anyway');
  assert.match(p.win.location.href, /^mailto:alex%40example\.com\?subject=A%20new%20bench/);
  assert.deepEqual(p.asked, ['POST /email/check', 'POST /email/sent']);
});

/* ── a held change that can be finished in its app ── */

const HELD = 'I can email Care sheet to alex@example.com.\n[ZDZ_CONFIRM:' + ID + '|inbox]';

test('"Open in Email" opens the app with it and settles the card', async () => {
  const p = await shown(HELD, { ['POST /action/' + ID + '/open']: [{ success: true, message: 'Opened in the Email app. Nothing was sent from here.', open_app: { app: 'inbox', handoff: ID } }] });
  assert.doesNotMatch(p.box().textContent, /ZDZ_CONFIRM|\|inbox/);
  await p.press('Open in Email');
  assert.deepEqual(p.opened, [['inbox', { handoff: ID }]]);
  assert.match(p.box().textContent, /Nothing was sent from here/);
  assert.equal(p.button('Confirm'), undefined);
});

test('an app that does not take it leaves Confirm; a card used elsewhere is spent', async () => {
  const p = await shown(HELD, { ['POST /action/' + ID + '/open']: [{ success: false, message: 'Your email is not connected.' }, { success: false, spent: true, message: 'Already used.' }] });
  await p.press('Open in Email');
  assert.match(p.box().textContent, /Your email is not connected/);
  assert.equal(p.button('Confirm').disabled, false);
  await p.press('Open in Email');
  assert.match(p.box().textContent, /Already used/);
  assert.equal(p.button('Confirm'), undefined);
});

test('somebody without that app gets Confirm and Cancel alone', async () => {
  const p = await shown(HELD.replace('|inbox', '|jobs'));
  assert.ok(p.button('Confirm'));
  assert.equal(p.doc.body.querySelectorAll('button').some((b) => /^Open in/.test(b.textContent)), false);
});

/* ── a post for a team channel ── */

const POST = 'Here it is: [ZANA_POST_DRAFT:' + ID + '|#general|General]The van is back.[/ZANA_POST_DRAFT]';

test('a post goes by its Post press, once, and says where it stands', async () => {
  const p = await shown(POST, { 'AJAX zana_confirm_zim_dm': [new Error('The site did not answer.'), { conversation_id: 12, channel: 'general', message: 'Posted in #general.' }] });
  assert.match(p.box().textContent, /Draft for #general/);
  await p.press('Post in #general');
  assert.match(p.box().textContent, /The site did not answer/);
  await p.press('Post in #general');
  assert.match(p.box().textContent, /Posted in #general\./);
  assert.ok(p.button('Open in Messages'));
  assert.equal(p.doc.body.querySelectorAll('iframe').length, 0, 'a channel is not docked under the answer');
  assert.deepEqual(JSON.parse(JSON.stringify(p.sent[0])), { nonce: '', id: ID, session_id: 9 });
});

test('a post the server does not hold can only be copied', async () => {
  const p = await shown('[ZANA_POST_DRAFT:#general]The van is back.[/ZANA_POST_DRAFT]');
  assert.equal(p.button('Post in #general'), undefined);
  assert.match(p.box().textContent, /Copy it to send it yourself/);
});
