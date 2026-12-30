/*
 * "Set your clock" on Home (zorderz/assets/js/site-clock.js): it names both clocks, sends only the zone that was pressed,
 * and says nothing on a device that goes by world time itself.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/mini-dom.mjs';

const WORDS = { title: 'Set your clock', apart: 'Site %1$s. Device %2$s (%3$s).', together: 'No summer time. Device %s.', use: 'Use %s', other: 'Choose another', keep: 'Keep UTC', done: 'Done: %s.', failed: 'Did not save.' };

function home(tz, answer = { ok: true, status: 200 }, more = {}) {
  const sent = [], said = [];
  const p = page({ html: '<div id="sv-dash"><div id="dash-top"></div><p id="rest"></p></div>', globals: { fetch: (u, o) => { sent.push([u, JSON.parse(o.body), o.headers['X-WP-Nonce']]); return Promise.resolve(answer); } } });
  p.win.zdzData = { nonce: 'n', locale: 'en-US' };
  p.win.zdzClockCard = { url: '/site-clock', settings: '/general', t: WORDS, ...more };
  p.win.showToast = (t) => said.push(t);
  p.win.location.reload = () => said.push('reload');
  p.win.Intl = { DateTimeFormat: () => ({ resolvedOptions: () => ({ timeZone: tz }) }) };
  p.run('zorderz/assets/js/site-clock.js');
  return { ...p, sent, said, card: () => p.$('#zdz-site-clock'), press: (w) => p.$$('#zdz-site-clock button').find((b) => b.textContent === w).click() };
}

test('it stands under the greeting, names both clocks, and gives the site the zone that was pressed', async () => {
  const h = home('America/New_York');
  assert.equal(h.$('#dash-top').nextSibling.id, 'zdz-site-clock');
  assert.match(h.card().textContent, /^Set your clockSite \d{1,2}:\d\d.[AP]M\. Device \d{1,2}:\d\d.[AP]M \(America\/New York\)\./);
  h.press('Use America/New York'); await h.after(2000);
  assert.deepEqual(h.sent, [['/site-clock', { zone: 'America/New_York' }, 'n']]);
  assert.equal(h.card(), null);
  assert.deepEqual(h.said, ['Done: America/New York.', 'reload']);
});

test('UTC can be kept, and a refusal leaves the card', async () => {
  const h = home('Asia/Tokyo', { ok: false, status: 503 });
  h.press('Keep UTC'); await h.after(2000);
  assert.deepEqual([h.sent[0][1], h.said, !!h.card()], [{ zone: 'UTC' }, ['Did not save.'], true]);
  assert.ok(h.$$('#zdz-site-clock button').every((b) => !b.disabled));
});

test('a device on world time, or one that does not say, is not asked', () => {
  for (const tz of ['UTC', 'Etc/UTC', 'GMT', '']) { assert.equal(home(tz).card(), null, tz); }
});

test('on a chosen home it is no card but a step that opens the same question', async () => {
  const h = home('America/New_York', { ok: true, status: 200 }, { card: '0' });
  assert.equal(h.card(), null);
  assert.equal(h.win.ZDZClock.ask(), false, 'no sheet here: the step goes to its address');
  let sheet = null;
  h.win.ZDZ = { ui: { sheet: (o) => { sheet = o; } } };
  assert.equal(h.win.ZDZClock.ask(), true);
  assert.deepEqual([sheet.title, ...sheet.actions.map((a) => a.label)], ['Set your clock', 'Keep UTC', 'Use America/New York']);
  assert.match(sheet.body.textContent, /^Site .*Device .*\(America\/New York\)\..*Choose another$/);
  await sheet.actions[1].onClick();
  assert.deepEqual(h.sent.map((x) => x[1]), [{ zone: 'America/New_York' }]);
  const no = home('America/New_York', { ok: false, status: 500 }, { card: '0' });
  no.win.ZDZ = h.win.ZDZ; no.win.ZDZClock.ask();
  await assert.rejects(async () => sheet.actions[1].onClick(), /Did not save/);
  assert.equal(home('UTC', undefined, { card: '0' }).win.ZDZClock.ask(), false);
});
