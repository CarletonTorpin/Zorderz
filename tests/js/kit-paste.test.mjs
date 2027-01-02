/*
 * A number copied from a phone's contacts has marks in it that nobody sees, and spaces that do not break (zdz-kit.js, "pasted
 * words"): they go as the words come in, in every box of every app.
 * Run: node --test tests/js/kit-paste.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { page, PageEvent } from './support/mini-dom.mjs';

const FROM_CONTACTS = '\u202d+1\u00a0(701)\u00a0555\u20110133\u202c';

/** paste( words, more ): what a box of a page then holds, or false where the browser does it on its own. own: the browser has insertText. */
function start(own = false) {
  const p = page({ html: '<main><input id="i" type="text"><textarea id="t"></textarea><input id="m" type="email"><p id="p">x</p></main>' });
  const put = (n, w) => { n.value = n.value.slice(0, n.selectionStart) + w + n.value.slice(n.selectionEnd); n.selectionStart = n.selectionEnd = n.selectionStart + w.length; };
  for (const id of ['i', 't']) {
    const n = p.doc.getElementById(id);
    n.selectionStart = n.selectionEnd = 0;
    n.setRangeText = (w) => put(n, w);
  }
  const told = [];
  p.doc.addEventListener('input', (e) => told.push(e.target.id));
  if (own) { p.doc.execCommand = (what, ui, w) => { put(p.doc.activeElement, w); told.push(what); return true; }; }
  p.run('zorderz/assets/js/zdz-kit.js');
  return {
    p, told,
    paste(id, words, more = {}) {
      const n = Object.assign(p.doc.getElementById(id), more), e = Object.assign(new PageEvent('paste', { bubbles: true, cancelable: true }), { clipboardData: { getData: () => words } });
      if (own) { n.focus(); }
      n.dispatchEvent(e);
      return e.defaultPrevented ? n.value : false;
    },
  };
}

test('the number is a number again, where the cursor stood, and the page hears of it', () => {
  const s = start();
  assert.equal(s.paste('i', FROM_CONTACTS), '+1 (701) 555-0133');
  assert.deepEqual(s.told, ['i']);
  assert.equal(s.paste('t', FROM_CONTACTS, { value: 'call , fix gate 200', selectionStart: 5, selectionEnd: 5 }), 'call +1 (701) 555-0133, fix gate 200');
});

test('the browser\'s own way is taken where there is one: it can be taken back', () => {
  const s = start(true);
  assert.equal(s.paste('i', FROM_CONTACTS), '+1 (701) 555-0133');
  assert.deepEqual(s.told, ['insertText']);
});

test('new lines stay in a box that has them, and are spaces in one line', () => {
  const s = start();
  assert.equal(s.paste('t', 'Riley\u00a0Reed\n14 Elm\u00a0St'), 'Riley Reed\n14 Elm St');
  assert.equal(s.paste('i', 'Riley\u00a0Reed\r\n14 Elm\u00a0St'), 'Riley Reed 14 Elm St');
});

test('everything else is left to the browser', () => {
  const s = start();
  for (const words of ['701-555-0133', 'Zoë Example, 14 Elm St', '', '\u{1f469}\u200d\u{1f527} fix gate', '\u05d0\u05d1\u200f (701)\u00a0555']) {
    assert.equal(s.paste('i', words), false, JSON.stringify(words));
  }
  assert.equal(s.paste('m', FROM_CONTACTS), false, 'a box without a cursor');
  assert.equal(s.paste('p', FROM_CONTACTS), false, 'no box at all');
  assert.equal(s.paste('i', FROM_CONTACTS, { readOnly: true }), false);
  assert.equal(s.paste('t', FROM_CONTACTS, { disabled: true }), false);
  assert.deepEqual(s.told, []);
});

test('an app that takes what is pasted itself is not disturbed', () => {
  const s = start();
  s.p.doc.getElementById('t').addEventListener('paste', (e) => e.preventDefault());
  s.paste('t', FROM_CONTACTS);
  assert.equal(s.p.doc.getElementById('t').value, '');
});
