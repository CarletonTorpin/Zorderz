/*
 * Commission settings, "Find sales without a salesperson" (zorderz-apps/apps/commission/assets/js/unassigned.js): what is
 * found, who is chosen in advance, and that a sale is given only when somebody presses, once, and can be taken back.
 * Run: node --test tests/js/commission-unassigned.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, settle } from './support/mini-dom.mjs';

const HTML = '<input id="zcc-un-from" value="2026-01-01"><input id="zcc-un-to" value="2026-01-31"><button id="zcc-un-run">Find them</button><p id="zcc-un-status"></p><div id="zcc-un-list"></div>';
const WORDS = { loading: 'Reading', dates: 'Dates.', none: 'None of %s.', found: '%1$s of %2$s.', nobody: 'No people.', invoice: 'Invoice', customer: 'Customer', date: 'Date', amount: 'Amount', why: 'Why', whose: 'Whose?', give: 'Theirs', given: 'Given to %s.', back: 'Take back', taken: 'Taken back.', failed: 'Failed.' };
const LIST = { read: 9, invoices: [{ invoice_id: 8, number: '1008', customer: '<b>One</b>', date: '2026-01-20', codes: ['ZZ'], amount: 800, why: 'No code.', code: 'AL', hint: 'Alex made estimate 1.' }, { invoice_id: 9, number: '1009', customer: 'Two', date: '2026-01-21', amount: 5, why: 'No code.', code: 'QQ', hint: '' }] };
async function open(answer, people = { AL: 'Alex', JO: 'Jordan' }) {
  const asked = [];
  const p = page({ html: HTML, globals: { zdzData: { l10n: {} }, zccUnassigned: { url: 'https://app.example.com/wp-json/x/commission/', nonce: 'n', people, words: WORDS },
    fetch: (url, o) => { const u = new URL(url), q = { path: u.pathname.split('/commission/')[1], ...Object.fromEntries(u.searchParams), ...(o.body ? JSON.parse(o.body) : {}) }; asked.push(q); return Promise.resolve(answer(q)).then((a) => ({ ok: true, status: 200, text: () => Promise.resolve(JSON.stringify(a)) })); } } });
  p.run('zorderz/assets/js/zdz-kit.js').run('zorderz-apps/apps/commission/assets/js/unassigned.js');
  Object.assign(p, { asked, find: async () => { p.$('#zcc-un-run').click(); await p.after(50); }, status: () => p.$('#zcc-un-status').textContent, row: (i) => { const tr = p.$$('tbody tr')[i], b = tr.querySelectorAll('button'); return { tr, pick: tr.querySelector('select'), give: b[0], back: b[1], said: tr.querySelector('.zcc-said') }; } });
  await settle();
  return p;
}

test('what is found, with somebody chosen where one is known and has a plan', async () => {
  const p = await open(() => LIST);
  await p.find();
  assert.deepEqual(p.asked, [{ path: 'unassigned', date_start: '2026-01-01', date_end: '2026-01-31' }]);
  assert.equal(p.status(), '2 of 9.');
  assert.deepEqual(p.row(0).tr.children.slice(0, 5).map((c) => c.textContent), ['1008', '<b>One</b>', '01/20/2026', '$800.00', 'No code.Alex made estimate 1.']);
  assert.deepEqual([p.row(0).pick.value, p.row(1).pick.value], ['AL', ''], 'a code nobody has is not chosen');
});

test('a sale is given to whoever is chosen, and taken back', async () => {
  const p = await open((q) => (q.path === 'unassigned' ? LIST : { ok: true }));
  await p.find();
  p.row(1).give.click();
  await p.after(20);
  assert.equal(p.asked.length, 1, 'nobody chosen: nothing is sent');
  p.row(0).pick.value = 'JO';
  p.row(0).give.click();
  p.row(0).give.click();
  await p.after(50);
  assert.deepEqual(p.asked.slice(1), [{ path: 'rep-override', invoice_id: 8, rep_code: 'JO', note: '1008', codes: ['ZZ'], month: '2026-01' }], 'with the codes that were read, and the month it belongs to');
  assert.deepEqual([p.row(0).said.textContent, p.row(0).give.hidden, p.row(0).back.hidden, p.row(1).said.textContent], ['Given to Jordan.', true, false, '']);
  p.row(0).back.click();
  await p.after(50);
  assert.deepEqual([p.asked[2], p.row(0).said.textContent, p.row(0).give.hidden], [{ path: 'rep-override', invoice_id: 8, take_back: true }, 'Taken back.', false]);
});

test('a refusal is said in its row; no people, no days, and none found', async () => {
  const p = await open((q) => (q.path === 'unassigned' ? LIST : { ok: false, error: 'No such code.' }));
  await p.find();
  p.row(0).give.click();
  await p.after(50);
  assert.deepEqual([p.row(0).said.textContent, p.row(0).give.disabled, p.row(0).give.hidden], ['No such code.', false, false]);
  p.$('#zcc-un-from').value = '2026-02-01';
  await p.find();
  assert.deepEqual([p.status(), p.asked.length, p.$$('tbody tr').length], ['Dates.', 2, 0]);
  const none = await open(() => ({ read: 4, invoices: [] }), {});
  await none.find();
  assert.equal(none.status(), 'None of 4.');
  const nobody = await open(() => LIST, {});
  await nobody.find();
  assert.match(nobody.$('#zcc-un-list').textContent, /^No people\./);
});
