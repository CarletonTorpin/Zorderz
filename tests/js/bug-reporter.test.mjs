/*
 * The bug report form (assets/js/bug-reporter.js) names the app that is open, whatever the page keeps as "the open app", or
 * else the screen that is shown; and it keeps what was written until it is sent or cancelled.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { page } from './support/mini-dom.mjs';

const source = readFileSync(new URL('../../zorderz/assets/js/bug-reporter.js', import.meta.url), 'utf8');

function context(open) {
  const Bridge = open === undefined ? undefined : { currentApp: open };
  const window = { Bridge, zdzData: { apps: [{ id: 'leads', nm: 'Leads' }], userId: 7 }, location: { href: 'https://example.com/' }, innerWidth: 390, innerHeight: 844 };
  const document = { addEventListener() {}, readyState: 'loading', getElementById: () => null, querySelectorAll: () => [], querySelector: () => null };
  return new Function('window', 'document', 'navigator', 'Bridge', 'state', `${source}\nreturn BugReporter;`)(window, document, { userAgent: 'x' }, Bridge, undefined)._getContext();
}

test('the open app is named, kept as its row or as its id', () => {
  assert.equal(context({ id: 'leads' }).currentApp, 'Leads');
  assert.equal(context('leads').currentView, 'App: Leads');
  assert.equal(context({ id: 'other', nm: 'Other' }).currentApp, 'Other');
  assert.equal(context({ id: 'other' }).currentApp, 'other');
});

test('with no app open it is the dashboard', () => {
  assert.deepEqual([context(null).currentApp, context(undefined).currentView], ['None', 'Dashboard']);
});

test('what is on the screen is named, and what was written and not sent waits', async () => {
  const p = page({
    html: `<div class="sub-view" id="sv-dash"></div><div class="sub-view active" id="sv-chat"></div><button id="bug-report-trigger"></button>
      <div id="zdz-bug-overlay"><div id="zdz-bug-context-row"><b id="zdz-bug-context"></b></div><button class="zdz-bug-cat-btn active" data-cat="bug"></button><button class="zdz-bug-cat-btn" data-cat="suggestion"></button>
      <textarea id="zdz-bug-description"></textarea><button id="zdz-bug-close"></button><button id="zdz-bug-cancel"></button><button id="zdz-bug-submit"></button></div>`,
    globals: { zdzData: { apps: [], apiUrl: '/', nonce: 'n' }, answer: null, fetch: async () => { if (!p.win.answer) { throw new TypeError('Failed to fetch'); } return { json: async () => p.win.answer }; } },
  }).run('zorderz/assets/js/bug-reporter.js').run('BugReporter.init()');
  const box = p.$('#zdz-bug-description'), over = p.$('#zdz-bug-overlay');
  p.win.BugReporter.open();
  assert.equal(p.$('#zdz-bug-context').textContent, 'Chat');
  p.$('[data-cat="suggestion"]').click();
  box.value = 'The list does not open';
  over.click();
  assert.equal(over.classList.contains('show'), false);
  p.win.BugReporter.open();
  assert.equal(box.value, 'The list does not open');
  assert.ok(p.$('[data-cat="suggestion"]').classList.contains('active'));
  p.$('#zdz-bug-submit').click(); await p.after();
  assert.equal(box.value, 'The list does not open', 'no network: it waits');
  p.win.answer = { success: true };
  p.$('#zdz-bug-submit').click(); await p.after();
  assert.equal(box.value, '', 'sent');
  box.value = 'x';
  p.$('#zdz-bug-cancel').click();
  assert.equal(box.value, '');
});
