/*
 * The Document desk's stylesheet (assets/css/desk.css): the theme's colours only, nothing styled that the screens never
 * draw, and every tap target and box to type in large enough for a thumb.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { read, DESK, DESK_HISTORY } from './support/desk-page.mjs';

const CSS = read('zorderz-apps/apps/estimate/assets/css/desk.css').replace(/\/\*[\s\S]*?\*\//g, '');

test('every colour is one of the theme\'s', () => {
  const bare = CSS.replace(/var\(--zdz-paper-[a-z-]+, #[0-9a-fA-F]{6}\)/g, '');   // the printed page is white in every mode
  assert.deepEqual(bare.match(/#[0-9a-fA-F]{3,8}\b|\b(rgba?|hsla?)\(/g) || [], []);
  const theme = read('zorderz/assets/css/app.css') + read('zorderz/style.css') + read('zorderz/assets/css/zdz-kit.css');
  const names = [...new Set([...CSS.matchAll(/var\((--[a-z0-9-]+)\)/g)].map((m) => m[1]))];
  assert.ok(names.length > 10);
  assert.deepEqual(names.filter((n) => !theme.includes(n + ':') && !theme.includes(n + ' :')), []);
});

test('nothing is styled that the screens never draw', () => {
  const styled = [...new Set([...CSS.matchAll(/\.(zest-dk-[a-z0-9-]+)/g)].map((m) => m[1]))];
  assert.deepEqual(styled.filter((c) => !DESK.includes(c) && !DESK_HISTORY.includes(c)), []);
});

test('what is pressed or typed in is at least 44px high', () => {
  for (const c of ['.zest-desk .zdz-btn', '.zest-dk-tab, .zest-dk-segbtn', '.zest-dk-row', '.zest-dk-match', '.zest-dk-input', '.zest-dk-sugg-opt', '.zest-dk-check, .zest-dk-checkline', '.zest-dk-datecheck-all']) {
    const at = CSS.indexOf('\n' + c + ' {');
    assert.ok(at > 0, c);
    assert.match(CSS.slice(at, CSS.indexOf('}', at)), /min-height: 44px/, c);
  }
  assert.match(CSS, /\.zest-dk-input \{[^}]*font-size: 16px/, 'a phone does not zoom into the box');
});
