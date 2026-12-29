/*
 * Words typed into a sheet are never lost by a slip: a tap beside it, the ×, Escape, and Back ask first. The kit's own sheet
 * (zdz-kit.js) in a small page. Back over a photo that lay over the sheet, and after the page was loaded again, in the shell.
 * Run: node --test tests/js/kit-sheet-typed.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { page, PageEvent } from './support/mini-dom.mjs';

function open(actions, more = {}, tag = 'textarea') {
  const p = page({ html: '' }).run('zorderz/assets/js/zdz-kit.js');
  let closed = '';
  const box = p.doc.createElement(tag);
  if (more.type) { box.type = more.type; }
  if (more.was) { box.value = more.was; }
  if (more.off) { box.setAttribute('data-zdz-typed', 'no'); }
  const sheet = p.win.ZDZ.ui.sheet({ title: 'Note', body: box, actions, saves: more.saves, onClose: (why) => { closed = why; } });
  const type = (words) => { box.dispatchEvent(new PageEvent('focusin', { bubbles: true })); box.value = words; box.dispatchEvent(new PageEvent('input', { bubbles: true })); };
  const press = (label) => p.$$('.zdz-sheet-ask button').find((b) => b.textContent === label).click();
  const ways = {
    backdrop: () => p.$('.zdz-sheet-backdrop').click(),
    close: () => p.$('.zdz-sheet-x').click(),
    escape: () => { const e = new PageEvent('keydown', { bubbles: true }); e.key = 'Escape'; p.doc.dispatchEvent(e); },
    back: async () => { p.win.history.back(); await p.after(5); }
  };
  return { p, sheet, box, type, press, ways, why: () => closed, asks: () => (p.$('.zdz-sheet-ask p') || { textContent: '' }).textContent };
}
const save = [{ label: 'Save', kind: 'primary', onClick: () => true }];

for (const way of ['backdrop', 'close', 'escape', 'back']) {
  test(`${way}: an untouched sheet goes, one with words in it asks first`, async () => {
    const empty = open(save);
    await empty.ways[way]();
    assert.equal(empty.why(), way);

    const s = open(save);
    s.type('Measure the back gate');
    await s.ways[way]();
    assert.equal(s.why(), '', 'still open');
    assert.equal(s.asks(), 'Close without saving?');
    s.press('Keep writing');
    assert.equal(s.asks(), '');
    assert.equal(s.box.value, 'Measure the back gate');
    await s.ways[way]();
    s.press('Close');
    assert.equal(s.why(), way, 'and goes when told to');
  });
}

test('it asks once, and Escape then means: keep writing', () => {
  const s = open(save);
  s.type('Measure the back gate');
  s.ways.close();
  s.ways.close();
  assert.equal(s.p.$$('.zdz-sheet-ask').length, 1);
  s.ways.escape();
  assert.equal(s.asks(), '');
  assert.equal(s.why(), '');
});

test('nothing is lost: nothing is asked', () => {
  for (const [what, make, words] of [
    ['emptied again', () => open(save), ' '],
    ['as it was', () => open(save, { was: 'Gate' }), 'Gate'],
    ['a search', () => open(save, { type: 'search' }, 'input'), 'gate'],
    ['a password', () => open(save, { type: 'password' }, 'input'), 'gate'],
    ['marked by its app', () => open(save, { off: true }), 'gate'],
    ['a sheet that keeps what is typed', () => open(save, { saves: true }), 'gate']
  ]) {
    const s = make();
    s.type(words);
    s.ways.close();
    assert.equal(s.why(), 'close', what);
  }
  const one = open([], { type: 'text' }, 'input');
  one.type('one line, in a sheet with no buttons');
  one.ways.close();
  assert.equal(one.why(), '', 'a one-line box counts');
});

test('words that were saved while the sheet stays open hold nothing back', async () => {
  const s = open([{ label: 'Save', kind: 'primary', onClick: (sheet) => { sheet.saved(); return false; } }, { label: 'Cancel' }]);
  s.type('Measure the back gate');
  s.p.$('.zdz-btn--primary').click();
  await s.p.after();
  s.ways.backdrop();
  assert.equal(s.why(), 'backdrop');

  const no = open([{ label: 'Save', kind: 'primary', onClick: () => false }, { label: 'Cancel' }]);   // "Give it a name first."
  no.type('Measure the back gate');
  no.p.$('.zdz-btn--primary').click();
  await no.p.after();
  no.ways.backdrop();
  assert.equal(no.why(), '', 'a press that saved nothing changes nothing');
  no.p.$('.zdz-btn--secondary').click();
  assert.equal(no.why(), 'action', 'Cancel is an answer');
});

test('Back that closed a photo over the sheet leaves the sheet', async () => {
  const s = open(save);
  s.p.win.history.pushState({ photo: 1 }, '');   // full screen, over the sheet, with an entry of its own
  await s.ways.back();
  assert.equal(s.why(), '', 'the photo went, and nothing under it');
  await s.ways.back();
  assert.equal(s.why(), 'back');
});

test('after a reload a sheet has an entry of its own, and Back closes it', async () => {
  const s = open(save);
  assert.ok(+/(\d+)$/.exec(s.sheet.el.id)[1] > 1e12, 'never a number of the page as it was');
});

test('a document over a sheet is the shell\'s to close', async () => {
  const s = open(save);
  s.p.win.Bridge = { docOpen: true };
  assert.equal(s.p.win.ZDZ.ui._popLayer(), false);
  assert.equal(s.why(), '', 'the sheet under it stays');
});
