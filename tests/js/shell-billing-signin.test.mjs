/*
 * Settings, App Authorizations (zorderz/assets/js/app.js): one billing connection for the whole business. Only an
 * administrator gets the button, it opens the address the site answers, and never anything but an https page.
 * Run: node --test tests/js/shell-billing-signin.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { page, read } from './support/mini-dom.mjs';

const SRC = read('zorderz/assets/js/app.js');
const cut = (name) => SRC.match(new RegExp('\\nfunction ' + name + '\\([\\s\\S]*?\\n}\\n'))[0];

async function settings(o) {
  const said = [], asked = [];
  const p = page({ html: '<div id="settings-info"></div><div id="zdz-app-auth-card"><div id="zdz-app-auth-rows"></div></div>', globals: { fetch: (u) => {
    asked.push(u);
    const body = /app-authorizations$/.test(u) ? { success: true, data: { freshbooks: { connected: !!o.connected, configured: o.configured !== false }, nutshell: {} } } : o.start;
    return Promise.resolve({ ok: !!body.success, json: () => Promise.resolve(body) });
  } } });
  p.win.zdzData = { apiUrl: '/wp-json/zorderz/v1/', nonce: 'n', isAdmin: !!o.admin };
  p.win.showToast = (t) => said.push(t);
  p.win.refreshIcons = () => {};
  ['renderAppAuthorizations', 'escapeHtml', 'startFreshBooksAuthorize'].forEach((n) => p.run(cut(n)));
  p.run('renderAppAuthorizations()');
  await p.after(20);
  return { ...p, said, asked, button: () => p.$('#zdz-authorize-fb-btn') };
}

test('only an administrator has the button, and only once the app is set up', async () => {
  assert.equal((await settings({})).button(), null);
  assert.equal((await settings({ connected: true })).button(), null);
  assert.equal((await settings({ admin: true, configured: false })).button(), null);
  assert.match((await settings({ admin: true })).button().textContent, /Authorize FreshBooks/);
  assert.match((await settings({ admin: true, connected: true })).button().textContent, /Re-authorize/);
});

test('it opens the sign-in, says a refusal in words, and goes nowhere else', async () => {
  const ok = await settings({ admin: true, start: { success: true, data: { auth_url: 'https://billing.example.com/authorize?state=s' } } });
  ok.button().click(); await ok.after(20);
  assert.equal(ok.win.location.href, 'https://billing.example.com/authorize?state=s');

  const no = await settings({ admin: true, start: { message: 'No app on this site offers the sign-in.' } });
  no.button().click(); await no.after(20);
  assert.ok(no.said.includes('No app on this site offers the sign-in.'));
  assert.equal(no.button().disabled, false);

  const odd = await settings({ admin: true, start: { success: true, data: { auth_url: 'javascript:alert(1)' } } });
  odd.button().click(); await odd.after(20);
  assert.equal(odd.win.location.href, 'https://app.example.com/');
  assert.equal(odd.button().disabled, false);
});
