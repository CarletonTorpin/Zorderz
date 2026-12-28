/*
 * The Territories page (assets/app.js) with areas of every kind: five-digit ZIPs read as they always did, another country's
 * codes are found under how they begin and shown the way people write them, and places by their names.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/mini-dom.mjs';

const person = (id, initials, zips) => ({ id, name: initials + ' Example', initials, color: '', ink: '', zips, me: false });

async function open(area, people, extra = {}) {
  const sent = [];
  const state = { me: 1, canReview: true, canEdit: true, people, team: people, items: [], abilities: [], zones: [], settings: { peers_visible: false, reviewers: [], areas_by: '' }, rules: { version: 1, rows: [] }, area, ...extra };
  const ui = {
    rest: async (path, o) => { sent.push([path, o && o.body]); return path.endsWith('/state') ? state : { ok: true, added: [], removed: [] }; },
    loadingHtml: (t) => t, toast: () => {}, toastError: () => {}, busy: (b, f) => Promise.resolve(f()), sheet: (o) => { ui.last = o; },
  };
  const p = page({ globals: { ZTER_CONFIG: {}, ZDZ: { ui } } });
  p.doc.body.innerHTML = '<div id="zter-app"></div>';
  p.run('zorderz-apps/apps/territories/assets/app.js');
  await p.after(10);
  return { p, ui, sent, text: () => p.doc.getElementById('zter-app').textContent, who: (z) => {
    const i = p.doc.getElementById('zter-find');
    i.value = z;
    i.dispatchEvent({ type: 'input', target: i, currentTarget: i });
    return p.$('[data-find]').textContent;
  } };
}

test('five-digit ZIPs read as they always did', async () => {
  const t = await open({ zip: true, place: false, one: 'ZIP code', many: 'ZIP codes', begins: false }, [person(1, 'AB', ['10001', '10002'])]);
  assert.match(t.text(), /Who covers a ZIP\?/);
  assert.match(t.text(), /2 ZIP codes/);
  assert.equal(t.p.doc.getElementById('zter-find').getAttribute('maxlength'), '5');
  assert.equal(t.who('1000'), '');
  assert.match(t.who('10001-'), /^AB Example \(AB\)/);
  assert.match(t.who('10009'), /^Nobody/);
});

test('another country\'s codes: in its word, written its way, and found under how they begin', async () => {
  const t = await open({ zip: false, place: false, one: 'postal code', many: 'postal codes', begins: true }, [person(1, 'AB', ['K1A0B1']), person(2, 'CD', ['K1B'])], { written: { K1A0B1: 'K1A 0B1' } });
  assert.doesNotMatch(t.text(), /ZIP/);
  assert.match(t.text(), /Who covers a postal code\?/);
  assert.match(t.text(), /K1A 0B1/);
  assert.match(t.who('k1a 0b1'), /^AB Example/);
  assert.match(t.who('K1B 2C3'), /^CD Example/);
  assert.match(t.who('K1C 2C3'), /^Nobody/);
});

test('places by their names, and the choice is sent with the settings', async () => {
  const t = await open({ zip: false, place: true, one: 'place', many: 'places', begins: false }, [person(1, 'AB', ['sample harbour'])], { written: { 'sample harbour': 'Sample Harbour' } });
  assert.match(t.text(), /Who covers a place\?/);
  assert.match(t.who(' Sámple  HARBOUR '), /^AB Example/);
  assert.match(t.who('Northtown'), /^Nobody/);
  t.p.doc.getElementById('zter-areas').value = 'place';
  t.p.$('[data-act="settings"]').click();
  await t.p.after(10);
  assert.equal(t.sent.find((s) => s[0].endsWith('/settings'))[1].areas_by, 'place');
});

test('words typed into a row are still known for typed after the rows are drawn anew', async () => {
  const words = [{ id: 'a', type: '', words: ['lamp'], repair: 'any', item: 'x' }];
  const t = await open({ zip: true, place: false, one: 'ZIP code', many: 'ZIP codes', begins: false }, [person(1, 'AB', ['10001'])], { canReview: true, words, types: [], items: [{ key: 'x', label: 'Lamps' }], stage: 'rules' });
  t.p.$('[data-view="rules"]').click();
  await t.p.after(10);
  const b = t.p.$('[data-act="words"]');
  assert.ok(b, 'the button of the words');
  b.click();
  const box = t.ui.last.body;
  let heard = 0;
  box.addEventListener('input', () => { heard++; });
  box.querySelector('[data-wadd]').click();
  assert.equal(heard, 0, 'nothing typed yet');
  const one = box.querySelector('[data-w="words"]');
  one.value = 'lamp, porch';
  one.dispatchEvent(new t.p.win.Event('change', { bubbles: true }));
  box.querySelector('[data-wadd]').click();
  assert.equal(box.querySelector('[data-w="words"]').value, 'lamp, porch');
  assert.equal(heard, 1);
});
