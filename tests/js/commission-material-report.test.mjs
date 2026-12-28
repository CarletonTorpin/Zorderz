/*
 * Commission settings, "What would change" (zorderz-apps/apps/commission/assets/js/material-report.js): one month of one
 * person at a time, sums that add up to the cent, and a month that cannot be read is said.
 * Run: node --test tests/js/commission-material-report.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/mini-dom.mjs';

const HTML = '<input id="zcc-mr-from" value="2026-01"><input id="zcc-mr-to" value="2026-02"><button id="zcc-mr-run">Go</button><span id="zcc-mr-status"></span><table id="zcc-mr-table" hidden><tbody></tbody></table>';
const WORDS = { reading: 'Reading %1$s, %2$s (%3$s of %4$s)', done: 'Done.', failed: 'Unread: %s.', bad: 'Choose.', nobody: 'Nobody.' };
async function open(answer, people = [{ id: 7, name: 'Alex <b>' }, { id: 8, name: 'Jordan' }]) {
  const asked = [];
  const p = page({ html: HTML, globals: { zdzData: { l10n: {} }, zccReport: { url: 'https://app.example.com/wp-json/x/report', nonce: 'n', people, words: WORDS },
    fetch: (url) => { const q = Object.fromEntries(new URL(url).searchParams); asked.push(q.user_id + ' ' + q.month); return Promise.resolve({ ok: true, status: 200, text: () => Promise.resolve(JSON.stringify(answer(q))) }); } } });
  p.run('zorderz/assets/js/zdz-kit.js').run('zorderz-apps/apps/commission/assets/js/material-report.js');
  p.asked = asked;
  return p;
}
const row = (b, a) => ({ ok: true, before: { commission: b, cogs: 10.1, invoices: 1 }, after: { commission: a, cogs: 20.2, invoices: 1 } });

test('each month of each person, one after another, and their sums', async () => {
  const p = await open((q) => (q.user_id === '7' ? row(100.1, 90.3) : row(5, 5)));
  p.$('#zcc-mr-run').click();
  assert.equal(p.$('#zcc-mr-status').textContent, 'Reading Alex <b>, 2026-01 (1 of 4)');
  assert.equal(p.$('#zcc-mr-run').disabled, true);
  await p.after(50);
  assert.deepEqual(p.asked, ['7 2026-01', '7 2026-02', '8 2026-01', '8 2026-02']);
  assert.deepEqual(p.$$('tr').map((r) => r.children.map((c) => c.textContent)), [['Alex <b>', '2', '$20.20', '$40.40', '$200.20', '$180.60', '-$19.60'], ['Jordan', '2', '$20.20', '$40.40', '$10.00', '$10.00', '$0.00']]);
  assert.deepEqual([p.$('#zcc-mr-status').textContent, p.$('#zcc-mr-run').disabled], ['Done.', false]);
});

test('a month that cannot be read is said', async () => {
  const p = await open((q) => (q.month === '2026-02' ? { ok: false, error: 'x' } : row(1, 2)));
  p.$('#zcc-mr-run').click();
  await p.after(50);
  assert.equal(p.$('#zcc-mr-status').textContent, 'Unread: 2.');
});

test('two months in order, at most two years; and somebody to ask about', async () => {
  const p = await open(() => row(1, 2));
  for (const [from, to] of [['2026-03', '2026-01'], ['', '2026-01'], ['2023-01', '2026-01']]) {
    p.$('#zcc-mr-from').value = from; p.$('#zcc-mr-to').value = to;
    p.$('#zcc-mr-run').click();
    await p.after(20);
    assert.equal(p.$('#zcc-mr-status').textContent, 'Choose.');
  }
  const none = await open(() => row(1, 2), []);
  none.$('#zcc-mr-run').click();
  await none.after(20);
  assert.equal(none.$('#zcc-mr-status').textContent, 'Nobody.');
  assert.equal(p.asked.length + none.asked.length, 0);
});
