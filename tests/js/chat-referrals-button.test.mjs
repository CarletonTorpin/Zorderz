/*
 * The chat's "Needs a referral" button (referrals.js): there for who may work the cases, and for somebody who turned
 * Territories off only while a case waits. Its number is not drawn at 0.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/mini-dom.mjs';

async function button(cases, chat = {}) {
  const p = page({
    html: '<div id="sv-chat"><div class="zana-head"></div></div>',
    globals: { zanaChat: { referrals: true, apiUrl: '/api', nonce: 'n', i18n: { refTitle: 'Needs a referral' }, ...chat }, fetch: async () => ({ ok: true, json: async () => ({ cases }) }) },
  });
  p.run('zorderz-apps/apps/analytics/assets/js/referrals.js');
  await p.after(10);
  const b = p.$('.zana-ref-open');
  return [!b.hidden, !p.$('.zana-ref-count').hidden];
}

test('who works with Territories has the button always, and the number only with cases', async () => {
  assert.deepEqual(await button([]), [true, false]);
  assert.deepEqual(await button([{ id: 1 }]), [true, true]);
});

test('Territories turned off: the button comes with the first case', async () => {
  assert.deepEqual(await button([], { referralsAsked: '1' }), [false, false]);
  assert.deepEqual(await button([{ id: 1 }], { referralsAsked: '1' }), [true, true]);
});
