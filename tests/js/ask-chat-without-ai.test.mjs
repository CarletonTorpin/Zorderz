/*
 * "Ask chat about this" at the top of an app (zorderz/assets/js/ask-chat.js): it is there when the chat is, and not where no Ai is
 * connected and nobody could answer (somebody who works alone, ZDZ_Home_Start::for_js()).
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/mini-dom.mjs';

function app(home) {
  const p = page({ html: '<div class="dash-widget-container" data-app-id="jobs"><div class="dash-widget-header"><span>Jobs</span></div></div>', globals: {
    zdzData: { userRole: 'administrator', apps: [{ id: 'jobs', nm: 'Jobs' }, { id: 'sales-analytics', nm: 'Chat' }], ...(home ? { home } : {}) }, Bridge: { loadApp() {} },
  } });
  p.run('zorderz/assets/js/ask-chat.js');
  p.doc.dispatchEvent(new p.win.Event('DOMContentLoaded'));
  return p.$('.dw-ask-btn');
}

test('it stands there when somebody can answer, and only then', () => {
  assert.ok(app({ asks: true }));
  assert.ok(app(null), 'a page that says nothing of it is as before');
  assert.equal(app({ asks: false }), null);
});
