/*
 * Commission settings, "Errors and omissions" (zorderz-apps/apps/commission/assets/js/errors.js): each step opens under the one
 * before it, down to the invoice itself; any number can be looked up; a problem is marked with a note, and what is being typed
 * outlives an answer that comes in meanwhile; and a failure is said with a way to try again.
 * Run: node --test tests/js/commission-errors.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { page, read } from './support/mini-dom.mjs';

// The sentences as the server sends them, out of its own file.
const PHP = read('zorderz-apps/apps/commission/includes/class-zcc-errors.php');
const WORDS = Object.fromEntries([...PHP.slice(PHP.indexOf("'words'  => ["), PHP.indexOf('the marks ─')).matchAll(/^\s+'(\w+)'\s*=> __\( '((?:[^'\\]|\\.)*)', 'zorderz' \)/gm)].map((m) => [m[1], m[2].replace(/\\'/g, "'")]));
const sale = (o) => ({ k: 'twice', uid: 7, id: 11, name: 'Alex <b>', num: '1011', cust: 'Example & Co', when: 'May 2026 and June 2026', said: 200, right: 100, diff: 100, why: 'It was part-paid.', dir: 'over', key: `${o.k ?? "twice"}|${o.uid ?? 7}|${o.id ?? 11}`, open: true, mark: null, ...o });
const kind = (k, dir, items, more = {}) => ({ k, title: 'Kind ' + k, what: 'What ' + k + ' is.', dir, said: true, open: items.filter((i) => i.k === k && i.open).length, done: items.filter((i) => i.k === k && !i.open).length, sum: items.filter((i) => i.k === k && i.open).reduce((t, i) => t + i.diff, 0), ...more });
const list = (items, more = {}) => ({ kinds: [kind('twice', 'over', items), kind('missed', 'under', items), kind('unsure', 'look', items)], items, pages: 4, since: 'May 1, 2026', at: 'Sep 2, 2026 9:00 am', copy: { ok: true, at: 'Sep 2, 2026 8:00 am', why: '' }, ...more });
const DETAIL = {
  ok: true, num: '1011', message: '', live: true, page: 'June 2026, opened Jul 2, 2026',
  compare: [{ what: 'Paid', app: 'Part-paid, $40.00 owed', inv: 'Paid in full', differs: true }, { what: 'Commission', app: '$200.00', inv: '', differs: false }],
  timeline: [{ when: 'Jun 2, 2026', by: 'Robin', who: 'Alex <b>', page: 'May 2026', said: 100, state: 'Part-paid, $40.00 owed' }],
  lines: [{ text: 'Lamp\n12 in', qty: 2, amount: 90, did: 'Counted at $90.00.', cost: 30, left: false, gone: false }, { text: 'Old shelf', qty: null, amount: null, did: 'Earns no commission.', cost: null, left: true, gone: true }],
  doc: { number: '1011', lines: [{ name: 'Lamp', description: '12 in', rate: 45, qty: 2, amount: 90 }], billed_to: ['Example & Co'], totals: { subtotal: 90, discount: null, tax: 0, total: 90, paid: 90, due: 0 }, business: { name: 'Example Lamps', lines: [] }, logo: '' },
};

async function open(answer) {
  const asked = [];
  const p = page({ html: '<div id="zcc-errors"></div>', globals: { zdzData: { l10n: {} },
    zccErrors: { url: 'https://app.example.com/?rest_route=/x/errors', nonce: 'n1', copy: 'https://app.example.com/copy', states: { looked: 'Looked at', written_off: 'Written off' }, words: WORDS },
    fetch: (url, o = {}) => {
      const q = Object.fromEntries(new URL(url).searchParams); delete q.rest_route;
      const sent = o.body ? JSON.parse(o.body) : null;
      asked.push(sent || q);
      return Promise.resolve(answer(q, sent)).then((r) => {
        const [status, body] = Array.isArray(r) ? r : [200, r];
        return { ok: status < 400, status, text: () => Promise.resolve(JSON.stringify(body)) };
      });
    } } });
  p.run('zorderz/assets/js/zdz-kit.js').run('zorderz-apps/apps/commission/assets/js/errors.js');
  await p.after(5);
  p.asked = asked;
  p.row = (id) => p.$$('[data-id]').find((n) => n.getAttribute('data-id') === id);
  p.press = async (id) => { p.row(id).click(); await p.after(5); };
  p.text = () => p.$('#zcc-errors').textContent;
  return p;
}

test('every sentence it uses is one the server sends', () => {
  const js = read('zorderz-apps/apps/commission/assets/js/errors.js');
  const used = [...new Set([...js.matchAll(/\bW\.(\w+)/g)].map((m) => m[1]))].sort();
  assert.deepEqual(used, Object.keys(WORDS).sort());
});

test('a kind, a person, a sale, what stands beside it, and the invoice', async () => {
  const items = [sale({}), sale({ id: 12, num: '1012', diff: 50, right: 150 }), sale({ k: 'twice', uid: 8, id: 13, name: 'Jordan', diff: 500, said: 600, right: 100 })];
  const p = await open((q) => (q.key ? DETAIL : list(items)));
  assert.match(p.text(), /Checked Sep 2, 2026 9:00 am\. Month pages the app has kept: 4, since May 1, 2026\. The invoices are as of Sep 2, 2026 8:00 am\./);
  assert.equal(p.row('k/twice').textContent, 'Kind twice3 openup to $650.00 too much');
  assert.equal(p.row('k/missed').textContent, 'Kind missedNothing found.');
  assert.equal(p.row('k/twice').getAttribute('aria-expanded'), 'false');
  await p.press('k/twice');
  assert.equal(p.row('k/twice').getAttribute('aria-expanded'), 'true');
  assert.deepEqual(p.$$('.is-person').map((n) => n.textContent), ['Jordan1 openup to $500.00 too much', 'Alex <b>2 openup to $150.00 too much'], 'the most money first; a name is only text');
  await p.press('p/twice/7');
  assert.equal(p.row('i/twice|7|11').textContent, '#1011 Example & CoMay 2026 and June 2026Said $200.00, should be $100.00up to $100.00 too much');
  assert.equal(p.asked.length, 1, 'an invoice is read when it is opened');
  await p.press('i/twice|7|11');
  assert.deepEqual(p.asked[1], { key: 'twice|7|11' });
  const tables = p.$$('table').map((t) => t.children.find((c) => c.tagName === 'CAPTION').textContent);
  assert.deepEqual(tables, [WORDS.beside, WORDS.history, WORDS.lines]);
  assert.match(p.text(), /The app said \(June 2026, opened Jul 2, 2026\)The invoice says now/);
  assert.equal(p.$$('tr.is-differs').length, 2, 'a difference, and a line that is gone');
  assert.match(p.text(), /Not on the invoice now: Old shelf/);
  assert.match(p.text(), /Jun 2, 2026, RobinMay 2026, Alex <b>\$100\.00/);
  assert.equal(p.$$('.zdz-paper').length, 0);
  await p.press('x/twice|7|11');
  assert.equal(p.$$('.zdz-paper').length, 1);
  await p.press('x/twice|7|11');
  assert.equal(p.$$('.zdz-paper').length, 0, 'and closed again');
  assert.equal(p.asked.length, 2, 'read once');
});

test('too little, to look at, a credit, and one at nothing', async () => {
  const items = [sale({ k: 'missed', dir: 'under', said: 0, right: 80, diff: 80, when: 'Paid Jun 1, 2026' }), sale({ k: 'missed', dir: 'under', uid: 0, id: 14, name: 'Nobody', said: 0, right: null, diff: 0 }), sale({ k: 'unsure', dir: 'look', said: 30, right: null, diff: 0 }), sale({ diff: -40, said: -80, right: -40 })];
  const p = await open(() => list(items));
  assert.equal(p.row('k/missed').textContent, 'Kind missed2 openup to $80.00 too little');
  assert.equal(p.row('k/unsure').textContent, 'Kind unsure1 opento look at');
  assert.equal(p.row('k/twice').textContent, 'Kind twice1 openup to $40.00 too little', 'a credit counted twice');
  await p.press('k/missed'); await p.press('p/missed/7'); await p.press('p/missed/0'); await p.press('k/unsure'); await p.press('p/unsure/7');
  assert.equal(p.row('i/missed|7|11').textContent, '#1011 Example & CoPaid Jun 1, 2026up to $80.00 too little');
  assert.equal(p.row('i/missed|0|14').textContent, '#1011 Example & CoMay 2026 and June 2026');
  assert.equal(p.row('i/unsure|7|11').textContent, '#1011 Example & CoMay 2026 and June 2026$30.00');
});

test('a problem is marked with a note, and what is typed outlives an answer', async () => {
  let slow;
  const items = [sale({}), sale({ id: 12, num: '1012' })];
  const done = [sale({ open: false, mark: { label: 'Written off', note: 'Agreed', who: 'Robin', at: 'Sep 2, 2026', moved: false } }), items[1]];
  const p = await open((q, sent) => (sent ? list(sent.state ? done : items) : q.key ? (slow || DETAIL) : list(items)));
  await p.press('k/twice'); await p.press('p/twice/7'); await p.press('i/twice|7|11');
  const field = () => p.$$('input').find((n) => n.id === 'zcc-err-f-twice-7-11-note');
  field().value = 'Agr'; field().dispatchEvent({ type: 'input', target: null });
  await p.press('i/twice|7|12');
  assert.equal(field().value, 'Agr');
  field().value = 'Agreed'; field().dispatchEvent({ type: 'input', target: null });
  p.$$('select').find((n) => n.id === 'zcc-err-f-twice-7-11').value = 'written_off';
  const form = p.$$('form').find((f) => f.contains(field()));
  form.dispatchEvent({ type: 'submit', preventDefault() {}, bubbles: true });
  await p.after(5);
  assert.deepEqual(p.asked.at(-1), { state: 'written_off', note: 'Agreed', key: 'twice|7|11' });
  assert.equal(p.row('k/twice').textContent, 'Kind twice1 open, 1 dealt withup to $100.00 too much');
  assert.equal(p.row('i/twice|7|11'), undefined, 'out of the list');
  const tick = p.$('#zcc-err-done');
  tick.checked = true; tick.dispatchEvent({ type: 'change', target: null });
  assert.match(p.row('i/twice|7|11').textContent, /Written off$/);
  assert.match(p.text(), /Written off: Robin, Sep 2, 2026\. “Agreed”/);
  p.$$('button').find((b) => b.textContent === WORDS.reopen).click();
  await p.after(5);
  assert.deepEqual(p.asked.at(-1), { key: 'twice|7|11', state: '' });
  assert.equal(field().value, '', 'and begins anew');
  assert.equal(p.row('k/twice').textContent, 'Kind twice2 openup to $200.00 too much');
});

test('all of one person at once, a sum that moved, and a mark that is refused', async () => {
  const items = [sale({ mark: { label: 'Looked at', note: '', who: 'Robin', at: 'Jul 1, 2026', moved: true } }), sale({ id: 12 })];
  const p = await open((q, sent) => (sent ? [404, { code: 'zcc_errors', message: 'That could not be saved.' }] : q.key ? DETAIL : list(items)));
  await p.press('k/twice'); await p.press('p/twice/7');
  const all = p.$$('form').find((f) => f.textContent.startsWith('All 2 for Alex <b> at once'));
  all.dispatchEvent({ type: 'submit', preventDefault() {}, bubbles: true });
  await p.after(5);
  assert.deepEqual(p.asked.at(-1), { state: 'looked', note: '', kind: 'twice', uid: '7' });
  assert.match(all.textContent, /That could not be saved\.$/);
  await p.press('i/twice|7|11');
  assert.match(p.text(), /It was marked "Looked at" on Jul 1, 2026, and the sum has changed since, so it is open again\./);
});

test('any number can be looked up', async () => {
  let give = null, hold = false;
  const first = { ...DETAIL, found: ['Kind twice (Alex)'] };
  const p = await open((q) => (q.number === '1011' ? (hold ? new Promise((done) => { give = () => done(first); }) : first) : q.number === '1050' ? { ...DETAIL, num: '1050', found: [], timeline: [], doc: null } : q.number ? [404, { message: 'The billing system has no invoice with that number.' }] : list([])));
  const look = async (n) => { p.$('#zcc-err-number').value = n; p.$('#zcc-err-number').dispatchEvent({ type: 'input', target: null }); p.$('.zcc-err-look').dispatchEvent({ type: 'submit', preventDefault() {}, bubbles: true }); await p.after(5); };
  await look('  ');
  assert.equal(p.asked.length, 1);
  await look(' 1011 ');
  assert.match(p.text(), /#1011 is listed below: Kind twice \(Alex\)\./);
  assert.equal(p.$('#zcc-err-number').value, ' 1011 ');
  await look('1050');
  assert.match(p.text(), /#1050 is on no list below\..*No month's page has this invoice\./);
  await look('77');
  assert.match(p.text(), /The billing system has no invoice with that number\./);
  hold = true;
  await look('1011');
  await look('1050');
  give();
  await p.after(5);
  assert.match(p.text(), /#1050 is on no list below/, 'the newest question, though the answer to the first came last');
  p.$$('button').find((b) => b.textContent === WORDS.close).click();
  assert.doesNotMatch(p.text(), /no invoice with that number/);
});

test('what cannot be said without the copy, and nothing kept yet', async () => {
  const p = await open(() => list([], { pages: 0, since: '', copy: { ok: false, at: '', why: 'The invoice copy is switched off.' }, kinds: [kind('missed', 'under', [], { said: false }), kind('twice', 'over', [])] }));
  assert.match(p.text(), /Checked Sep 2, 2026 9:00 am\. The app has kept no page of a whole month yet, so there is nothing to compare\./);
  assert.match(p.text(), /cannot be said right now\. The invoice copy is switched off\. Open the Invoice copy tab/);
  assert.equal(p.$('a').getAttribute('href'), 'https://app.example.com/copy');
  assert.equal(p.row('k/missed').textContent, 'Kind missedCannot be said right now', 'never "nothing found"');
  await p.press('k/missed');
  assert.match(p.text(), /What missed is\.Cannot be said right now/);
});

test('a kind that could not be looked at whole never says that nothing was found', async () => {
  const note = 'Not looked at, because nobody has opened their months yet: Sam <i> (May 2026).';
  const with_note = (items) => { const l = list(items); l.kinds[1].note = note; return l; };
  const p = await open(() => with_note([]));
  assert.equal(p.row('k/missed').textContent, 'Kind missedNot all of it could be looked at');
  assert.equal(p.row('k/twice').textContent, 'Kind twiceNothing found.');
  await p.press('k/missed');
  assert.ok(p.text().includes(note), 'who and which months, as text');
  const q = await open(() => with_note([sale({ k: 'missed', dir: 'under' })]));
  assert.match(q.row('k/missed').textContent, /^Kind missed1 open\. Not all of it could be looked at/);
  const off = await open(() => list([], { copy: { ok: false, read: false, at: '', why: 'The copy is off.' } }));
  assert.ok(off.text().includes(WORDS.cannotoff + ' The copy is off.'));
  const old = await open(() => list([], { copy: { ok: false, read: true, at: '', why: 'It is a day old.' } }));
  assert.ok(old.text().includes(WORDS.cannot + ' It is a day old.'));
});

test('a look that fails is said, and tried again', async () => {
  let fail = true;
  const p = await open((q) => (fail ? [424, { code: 'zcc_unreadable', message: 'The records could not be read just now.' }] : q.key ? [424, { message: 'Not now.' }] : list([sale({})])));
  assert.match(p.text(), /The records could not be read just now\.Try again/);
  fail = false;
  p.$$('button')[0].click();
  await p.after(5);
  assert.equal(p.row('k/twice').textContent, 'Kind twice1 openup to $100.00 too much');
  await p.press('k/twice'); await p.press('p/twice/7'); await p.press('i/twice|7|11');
  assert.match(p.text(), /Not now\.Try again/);
  fail = true;
  p.$('#zcc-err-check').click();
  await p.after(5);
  assert.deepEqual(p.asked.at(-1), { fresh: '1' });
  assert.match(p.text(), /The records could not be read just now\..*Kind twice/, 'the list from before stays');
});

test('nothing here is read as HTML', () => {
  assert.doesNotMatch(fs.readFileSync(new URL('../../zorderz-apps/apps/commission/assets/js/errors.js', import.meta.url), 'utf8'), /innerHTML|insertAdjacentHTML|document\.write/);
});
