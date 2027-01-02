/*
 * The two small scripts that stand in the page itself (zorderz/header.php and the footer part of zorderz/functions.php):
 *
 *   - a page kept from before an update loads itself anew once, just after it opened, unless somebody has begun; after
 *     that, and at any later time, the pill asks;
 *   - a Reload button when the app never starts, which goes again when it does, and a word about a slow line while the files
 *     are still coming. The rescue in app.js waits for them too.
 *
 * Run: node --test tests/js/shell-start.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { page, read, PageEvent } from './support/mini-dom.mjs';

/** The script in a PHP file that holds `mark`, with each <?php ... ?> in it answered by `php`. */
function inline(file, mark, php) {
  const src = [...read(file).matchAll(/<script>([\s\S]*?)<\/script>/g)].map((m) => m[1]).find((s) => s.includes(mark));
  assert.ok(src, mark + ' in ' + file);
  return src.replace(/<\?php\s+echo([\s\S]*?)\?>/g, (all, code) => php(code));
}

/** The app open at version 1 while the site answers `now`. */
async function open(now, o = {}) {
  const asked = [];
  const p = page({ html: '<div id="view-main"><input id="ask"><button id="b"></button></div>', url: 'https://app.example.com/?x=1', globals: { fetch: (u) => { asked.push(u); return o.down ? Promise.reject(new Error('no line')) : Promise.resolve({ ok: true, json: () => Promise.resolve({ theme: now() }) }); } } });
  p.went = [];
  p.win.location.replace = (u) => p.went.push(u);
  p.asked = asked;
  if (o.before) { o.before(p); }
  p.run(inline('zorderz/functions.php', 'zdzVersionPing', (c) => (/zdz_boot_ver/.test(c) ? '"1.0"' : /zdz_sw_on/.test(c) ? 'false' : '"/zdz-version"')));
  return p;
}
const pill = (p) => p.$('#zdz-update-toast');

test('a page from before the update loads itself anew once, past the kept copy', async () => {
  const p = await open(() => '1.1');
  await p.after(9000);
  assert.equal(p.asked.length, 0);
  await p.after(1500);
  assert.equal(p.went.length, 1);
  assert.match(p.went[0], /^https:\/\/app\.example\.com\/\?x=1&cb=[a-z0-9]+$/);
  assert.equal(pill(p), null);

  const kept = p.win.localStorage.getItem('zdz_fresh_reload');
  const again = await open(() => '1.1', { before: (q) => q.win.localStorage.setItem('zdz_fresh_reload', kept) });
  await again.after(11000);
  assert.deepEqual(again.went, [], 'the same old page came back: it asks instead of loading for ever');
  pill(again).querySelector('button').click();
  assert.match(again.went[0], /[?&]cb=/, 'and its button goes past the kept copy too');

  const next = await open(() => '1.2', { before: (q) => q.win.localStorage.setItem('zdz_fresh_reload', kept) });
  await next.after(11000);
  assert.equal(next.went.length, 1, 'another version is another time');
});

test('the same version, and no line, do nothing', async () => {
  for (const o of [{}, { down: true }]) {
    const p = await open(() => '1.0', o);
    await p.after(11000);
    assert.deepEqual([p.went.length, pill(p)], [0, null]);
  }
});

test('somebody who has begun is asked, not interrupted', async () => {
  const typing = await open(() => '1.1');
  typing.$('#ask').focus();
  await typing.after(11000);
  assert.deepEqual([typing.went.length, !!pill(typing)], [0, true], 'the cursor stands in a box');

  const typed = await open(() => '1.1');
  typed.$('#ask').dispatchEvent(new PageEvent('input', { bubbles: true }));
  await typed.after(11000);
  assert.deepEqual([typed.went.length, !!pill(typed)], [0, true], 'something was typed, the cursor is elsewhere now');
});

test('an update that comes while the app is open only asks', async () => {
  let v = '1.0';
  const p = await open(() => v);
  await p.after(11000);
  v = '1.1';
  await p.after(61 * 60 * 1000);
  assert.deepEqual([p.went.length, !!pill(p)], [0, true]);
});

function start(o = {}) {
  const p = page({ html: '<div class="zdz-skeleton"></div><div id="sv-dash"></div>', url: 'https://app.example.com/' });
  p.went = [];
  p.win.location.replace = (u) => p.went.push(u);
  if (o.slow) { p.doc.readyState = 'loading'; }
  p.run(inline('zorderz/header.php', 'zdz-stuck-reload', (c) => (/Reload/.test(c) ? '"Reload"' : /Still/.test(c) ? '"Still loading."' : '"Loading"')));
  if (o.app) { p.run(read('zorderz/assets/js/app.js').match(/\n\(function \(\) \{\n {2}var recoveryTimer[\s\S]*?\n\}\)\(\);\n/)[0]); }
  return p;
}
const stuck = (p) => p.$('#zdz-stuck-reload');
/** The last file is in. */
const arrived = (p) => { p.doc.readyState = 'interactive'; p.doc.dispatchEvent(new PageEvent('DOMContentLoaded')); };

test('the app never starts: a Reload button after six seconds, that goes past the kept copy', async () => {
  const p = start();
  await p.after(5500);
  assert.equal(stuck(p), null);
  await p.after(1500);
  assert.equal(stuck(p).textContent, 'Reload');
  await p.after(5000);
  assert.equal(p.$$('#zdz-stuck-reload').length, 1);
  stuck(p).click();
  assert.equal(stuck(p).disabled, true);
  assert.match(p.went[0], /\?cb=/);
});

test('on a slow line nothing went wrong: it says that it is still loading, and offers to begin again much later', async () => {
  const p = start({ slow: true, app: true });
  await p.after(3500);
  assert.equal(p.$('#zdz-slow-start'), null);
  await p.after(4000);
  assert.equal(p.$('#zdz-slow-start').textContent, 'Still loading.');
  await p.after(11000);
  assert.deepEqual([stuck(p), p.doc.body.classList.contains('zdz-ready'), p.$('.zdz-boot-error')], [null, false, null], 'no button and no error while the files are coming');
  arrived(p);
  await p.after(1500);
  assert.equal(stuck(p), null, 'nor in the moment it starts');
  p.doc.body.classList.add('zdz-ready');
  p.win.__zdzClearRecovery();
  await p.after(7000);
  assert.deepEqual([p.$('#zdz-slow-start'), stuck(p), p.$('.zdz-boot-error')], [null, null, null]);

  const never = start({ slow: true, app: true });
  await never.after(21500);
  assert.ok(stuck(never), 'a file that never comes');
});

test('every file is there and the app does not start: that is an error, and it goes again where the app gets there after all', async () => {
  const p = start({ slow: true, app: true });
  await p.after(8000);
  arrived(p);
  await p.after(4000);
  assert.equal(p.$('.zdz-boot-error'), null);
  await p.after(1500);
  assert.match(p.$('.zdz-boot-error').innerHTML, /Something went wrong loading the app/);
  p.win.__zdzClearRecovery();
  assert.equal(p.$('.zdz-boot-error'), null);
});

test('sooner when a file failed; gone when the app gets there after all; never when it starts', async () => {
  const p = start();
  p.win.dispatchEvent(Object.assign(new PageEvent('error'), {}));
  await p.after(3500);
  assert.ok(stuck(p));
  const elsewhere = start({ slow: true });
  const file = elsewhere.doc.createElement('script');
  file.src = 'https://cdn.example.org/extra.js';
  elsewhere.doc.body.appendChild(file);
  file.dispatchEvent(new PageEvent('error', { bubbles: true }));
  await elsewhere.after(9000);
  assert.equal(stuck(elsewhere), null, 'the app starts without a file from elsewhere');
  p.doc.body.classList.add('zdz-ready');
  await p.after(1500);
  assert.equal(stuck(p), null);

  const well = start();
  well.doc.body.classList.add('zdz-ready');
  await well.after(20000);
  assert.equal(stuck(well), null);
});
