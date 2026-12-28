/*
 * Prep's upcoming production: it is read when the section is opened, "Refresh" reads it again, one read at a time, and a read
 * that fails takes nothing away.
 *
 * Run: node --test tests/js/prep-upcoming.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { prep } from './support/prep-page.mjs';

const LIST = (n) => ({ sheets: [{ key: 'lamp', label: 'Lamps' }, { key: 'shelf', label: 'Shelves' }], people: {}, days: [], items: [{ key: 'j1', number: String(n), city: 'Springfield', install_day: '', prep_by: '', sheets: ['lamp'], lines: [] }] });

async function open(answer) {
  const s = prep({ answers: { zprep_upcoming: answer } });
  s.p.run('zorderz-apps/apps/prep/assets/js/upcoming.js');
  await s.ready;
  const det = s.$('#zprep-w-upcoming');
  det.open = true;
  det.dispatchEvent(new s.p.win.Event('toggle'));
  await s.p.after(0);
  return Object.assign(s, { asked: () => s.of('zprep_upcoming').length, said: () => s.$('[data-up-said]').textContent, first: () => s.$('.zprep-up-top strong').textContent });
}

test('Refresh reads the list again, once at a time, and keeps what was picked', async () => {
  let n = 1000;
  let go;
  const s = await open(() => (n++ === 1000 ? LIST(1000) : new Promise((r) => { go = () => r(LIST(1001)); })));
  assert.equal(s.first(), '#1000');
  assert.match(s.said(), /^As of \d/);
  await s.choose('[data-up-sheet]', 'shelf');
  s.$('[data-up-refresh]').focus();
  await s.press('[data-up-refresh]');
  assert.equal(s.$('[data-up-refresh]').textContent, 'Refreshing…');
  assert.equal(s.first(), '#1000', 'the list stays until the next one is there');
  s.$('[data-up-refresh]').disabled = false;
  await s.press('[data-up-refresh]');
  assert.equal(s.asked(), 2, 'a second press asks nothing');
  go();
  await s.p.after(5);
  assert.equal(s.first(), '#1001');
  assert.equal(s.$('[data-up-sheet]').value, 'shelf');
  assert.equal(s.p.doc.activeElement, s.$('[data-up-refresh]'), 'the keyboard stays on the button');
});

test('a refresh that fails leaves the list, and says from when it is', async () => {
  let n = 0;
  const s = await open(() => (n++ ? new Error('offline') : LIST(1000)));
  await s.press('[data-up-refresh]');
  await s.p.after(5);
  assert.equal(s.first(), '#1000');
  assert.match(s.said(), /^Could not be refreshed\. This is from \d/);
  assert.equal(s.$('[data-up-refresh]').disabled, false);
});

test('a first read that fails can be tried again', async () => {
  let n = 0;
  const s = await open(() => (n++ ? LIST(1000) : { fail: 'The list could not be read.' }));
  assert.equal(s.$('#zprep-w-upcoming-body .zprep-w-error').textContent, 'The list could not be read.');
  assert.equal(s.$('[data-up-refresh]').textContent, 'Try again');
  await s.press('[data-up-refresh]');
  await s.p.after(5);
  assert.equal(s.first(), '#1000');
});
