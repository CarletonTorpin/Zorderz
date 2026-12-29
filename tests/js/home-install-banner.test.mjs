/*
 * "Install Zorderz" belongs to Home. In Team, Chat, or an open app it would lie over the message box and its Send button.
 * Run: node --test tests/js/home-install-banner.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { read, run } from './support/page.mjs';

test('the banner is shown on Home only', () => {
  const on = new Set();
  const cls = { toggle: (c, want) => (want ? on.add(c) : on.delete(c)), contains: () => false, add() {}, remove() {} };
  const ctx = run(read('zorderz/assets/js/app.js'), ['switchView'], {
    state: {}, Haptics: { tap() {} }, refreshIcons() {}, zdzTrack() {},
    document: { body: { classList: cls }, getElementById: () => null, querySelectorAll: () => [] },
  });
  ctx.switchView('sv-team');
  assert.ok(on.has('zdz-away'));
  ctx.switchView('sv-dash');
  assert.ok(!on.has('zdz-away'));
  const css = read('zorderz/assets/css/app.css');
  for (const state of ['.zdz-away', '.zdz-focus-open']) { assert.match(css, new RegExp('\\' + state + ' \\.zdz-install-banner[^{]*\\{display:none!important\\}')); }
});

test('Chat, which opens itself, tells the page too', () => {
  const show = read('zorderz-apps/apps/analytics/assets/js/chat.js').match(/function showChat\(\) \{[\s\S]*?\n  \}/)[0];
  assert.match(show, /classList\.add\('zdz-away'\)/);
});
