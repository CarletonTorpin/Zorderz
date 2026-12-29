/*
 * The two small scripts that stand in the page itself (zorderz/header.php and the footer part of zorderz/functions.php):
 *
 *   - a page kept from before an update loads itself anew once, just after it opened, unless somebody has begun; after
 *     that, and at any later time, the pill asks;
 *   - a Reload button when the app never starts, which goes again when it does.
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
  const p = page({ html: '<div class="zdz-skeleton"></div>', url: 'https://app.example.com/' });
  p.went = [];
  p.win.location.replace = (u) => p.went.push(u);
  p.run(inline('zorderz/header.php', 'zdz-stuck-reload', (c) => (/Reload/.test(c) ? '"Reload"' : '"Loading"')));
  return p;
}
const stuck = (p) => p.$('#zdz-stuck-reload');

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

test('sooner when a file failed; gone when the app gets there after all; never when it starts', async () => {
  const p = start();
  p.win.dispatchEvent(new PageEvent('error'));
  await p.after(3500);
  assert.ok(stuck(p));
  p.doc.body.classList.add('zdz-ready');
  await p.after(1500);
  assert.equal(stuck(p), null);

  const well = start();
  well.doc.body.classList.add('zdz-ready');
  await well.after(20000);
  assert.equal(stuck(well), null);
});
