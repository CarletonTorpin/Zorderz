/*
 * An app's own dialog in line with the platform's sheets (ZDZ.ui.layer(), zdz-kit.js), under the shell's own Back handler
 * (app.js): Back closes what lies on top and nothing under it, every layer has one entry in the history, and none is left over.
 * Run: node --test tests/js/kit-layer.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, settle } from './support/schedule-page.mjs';

const start = () => {
  const p = page({ app: 'scheduler' }).run('kit');
  p.said = [];
  p.layer = (name) => p.win.ZDZ.ui.layer((why) => p.said.push(name + ' ' + why));
  p.open = () => (p.win.Bridge.currentApp ? p.win.Bridge.currentApp.id : 'home');
  return p;
};

test('Back closes the dialog and the app under it stays; its own button takes the entry back', async () => {
  const p = start();
  p.layer('editor');
  assert.deepEqual(p.entries(), ['home', 'scheduler', 'sheet']);
  await p.back();
  assert.deepEqual([p.said, p.open(), p.entries()], [['editor back'], 'scheduler', ['home', 'scheduler']]);

  const l = p.layer('list');
  l.close();
  l.close();
  await settle();
  assert.deepEqual([p.said.slice(1), p.open(), p.entries()], [['list api'], 'scheduler', ['home', 'scheduler']], 'closed once');
  await p.back();
  assert.equal(p.open(), 'home');
});

test('one dialog follows another in one tap: one entry goes on, whichever closes', async () => {
  for (const how of ['back', 'button']) {
    const p = start();
    const list = p.layer('list');
    list.close();
    const editor = p.layer('editor');
    await settle();
    assert.deepEqual(p.entries(), ['home', 'scheduler', 'sheet']);
    if (how === 'back') { await p.back(); } else { editor.close(); await settle(); }
    assert.deepEqual([p.entries(), p.open()], [['home', 'scheduler'], 'scheduler'], how);
    await p.back();
    assert.equal(p.open(), 'home', how + ': and the next Back closes the app');
  }
});

test('a dialog over a sheet and a sheet over a dialog: the top one first', async () => {
  const p = start();
  const kit = p.win.ZDZ.ui;
  kit.sheet({ title: 'Under', onClose: (why) => p.said.push('under ' + why) });
  p.layer('dialog');
  kit.sheet({ title: 'Over', onClose: (why) => p.said.push('over ' + why) });
  await settle();
  await p.key('Escape');
  await p.back();
  await p.back();
  assert.deepEqual([p.said, p.open(), p.entries()], [['over escape', 'dialog back', 'under back'], 'scheduler', ['home', 'scheduler']]);

  const q = start();
  q.layer('dialog');
  const over = q.win.ZDZ.ui.sheet({ title: 'Over' });
  assert.equal(q.doc.documentElement.classList.contains('zdz-sheet-open'), true);
  over.close();
  assert.equal(q.doc.documentElement.classList.contains('zdz-sheet-open'), false, 'a dialog alone does not hold the page still');
});

test('a dialog opened while a sheet\'s entry is still on its way back waits for it', async () => {
  const p = start();
  const sheet = p.win.ZDZ.ui.sheet({ title: 'Book' });
  await settle();
  sheet.close();
  p.layer('editor');
  await settle();
  assert.deepEqual(p.entries(), ['home', 'scheduler', 'sheet']);
  await p.back();
  assert.deepEqual([p.said, p.open(), p.entries()], [['editor back'], 'scheduler', ['home', 'scheduler']]);
});

test('another app opens over the dialog: Back is that app\'s, and nothing is left over', async () => {
  const p = start();
  const l = p.layer('editor');
  p.doc.addEventListener('zdz_app_blur', () => l.leave());
  p.win.Bridge.open('media');
  assert.deepEqual([p.said, p.open()], [[], 'media'], 'the dialog is not told that it was closed');
  await p.back();
  assert.deepEqual([p.open(), p.entries()], ['home', ['home']]);
  assert.equal(p.left, false, 'and the page itself is still there');
});

test('the app is closed from the page with the dialog still open: no entry stays', async () => {
  const p = start();
  const l = p.layer('editor');
  p.doc.addEventListener('zdz_app_blur', () => l.leave());
  p.win.Bridge.closeApp();
  await settle();
  assert.deepEqual([p.open(), p.entries(), p.left], ['home', ['home'], false]);
});

test('a page of the site without the shell: the kit listens for itself', async () => {
  const p = page().run('kit');
  const said = [];
  const a = p.win.ZDZ.ui.layer((why) => said.push('a ' + why));
  await p.back();
  p.win.ZDZ.ui.layer((why) => said.push('b ' + why)).close();
  await settle();
  assert.deepEqual([said, p.entries()], [['a back', 'b api'], ['home']]);
  a.leave();
  assert.deepEqual(p.entries(), ['home']);
});
