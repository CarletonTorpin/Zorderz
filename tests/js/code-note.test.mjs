/*
 * The note under a field for a person's short code (zorderz/assets/js/code-note.js): said while a code is typed that is
 * also a word on paperwork, gone again for any other.
 * Run: node --test tests/js/code-note.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { page, read } from './support/mini-dom.mjs';

const SRC = read('zorderz/assets/js/code-note.js');

function start(html) {
  const p = page({ html });
  p.win.zdzCodeNote = { words: { EA: 'EA is also a word on paperwork.' } };
  p.run(SRC);
  const type = (id, v) => { const f = p.$(id); f.value = v; f.dispatchEvent(new p.win.Event('input', { bubbles: true })); };
  return { ...p, type };
}

test('the note comes and goes as the code is typed', () => {
  const p = start('<div><input id="zdz_profile_salesperson_code"><input id="other"></div>');
  p.type('#zdz_profile_salesperson_code', 'E');
  assert.equal(p.$('[data-zdz-code-note]'), null);
  p.type('#zdz_profile_salesperson_code', ' ea ');
  assert.equal(p.$('[data-zdz-code-note]').textContent, 'EA is also a word on paperwork.');
  p.type('#zdz_profile_salesperson_code', 'EAB');
  assert.equal(p.$('[data-zdz-code-note]').hidden, true);
  p.type('#other', 'EA');
  assert.equal(p.$$('[data-zdz-code-note]').length, 1, 'no other field is looked at');
});

test('a field that has its own place for the note uses that', () => {
  const p = start('<div><input id="zdz_user_initials" value="EA"><p data-zdz-code-note hidden></p></div>');
  assert.equal(p.$$('[data-zdz-code-note]').length, 1);
  assert.equal(p.$('[data-zdz-code-note]').hidden, false);
  assert.equal(p.$('[data-zdz-code-note]').textContent, 'EA is also a word on paperwork.');
});
