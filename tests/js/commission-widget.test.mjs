/*
 * Commission's page (zorderz-apps/apps/commission/assets/js/widget.js): what it asks for, what it draws of the answer, and
 * what it never shows. The whole shipped script runs with the theme's kit, on answers as the server gives them.
 * Run: node --test tests/js/commission-widget.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, read, settle } from './support/mini-dom.mjs';

const APP = 'zorderz-apps/apps/commission/';
const PEOPLE = '<option value="c:7" data-plan="10%, on what is left after costs">My commission</option><option value="c:8" data-plan="Tiered: 5% / 7%, on what was billed">Jordan (JO)</option><option value="p:9" data-plan="Piece rate">Sam (SA): pay per piece</option>';
const form = (o) => `<div class="zcc-widget" data-today="2026-03-20" data-payer="${o.payer ? 1 : 0}"><div class="zcc-controls">
  <button type="button" class="zcc-chip" data-month="0">This month</button><button type="button" class="zcc-chip" data-month="-1">Last month</button>
  <details class="zcc-more"><summary>Another month</summary>
    ${o.one ? `<input type="hidden" class="zcc-who" value="${o.one}" data-plan="Piece rate">` : `<select class="zcc-who">${o.none ? '<option value="">Choose a person</option>' : ''}${PEOPLE}</select>`}
    <select class="zcc-month"><option value="">By the days below</option><option value="2026-03">March 2026</option><option value="2026-02">February 2026</option><option value="2026-01">January 2026</option></select>
    <input type="date" class="zcc-from" value="2026-03-01"><input type="date" class="zcc-to" value="2026-03-20">
    <label class="zcc-only-commission"><select class="zcc-status"><option value="paid,partial">Paid and partly paid</option><option value="paid">Paid</option><option value="all">All</option></select></label>
  </details><button type="button" class="zcc-run">Calculate</button><span class="zcc-plan"></span></div>
  <div class="zcc-stale" hidden></div><div class="zcc-result"></div></div>`;

const INVOICE = { number: '1001', customer: 'Example <b>Customer</b>', place: 'Sampletown', status: 'paid', date: '2026-02-05', date_is: 'paid', billed: 1000, discount: 0, card_fee: 0, owed: null, commission: 80, part: '',
  lines: [{ text: 'Widget A', amount: 1000, counts: true }, { text: 'Tip', amount: 25, counts: false }] };
const answer = (o = {}, s = {}) => ({ success: true, amount: 80, subject: 'Alex', subject_uid: 7, date_start: '2026-02-01', date_end: '2026-02-28', status: 'paid,partial', basis: '10%, invoices: 1', lock: null,
  statement: { costs: false, rate: '10%', earns_on: 'What is left after costs', count: 1, sums: { billed: 1000, discount: 0, card_fees: 0, commission: 80 }, invoices: [INVOICE], waiting: [], ...s }, ...o });
const WITH_COSTS = answer({}, { costs: true, sums: { billed: 1000, discount: 50, card_fees: 0, commission: 80, costs: 200, net: 800 }, base_pay: 1500, total_pay: 1580, locked: { count: 1, commission: 80 }, open: { count: 0, commission: 0 },
  invoices: [{ ...INVOICE, costs: 200, net: 800, locked: true, lines: [{ text: 'Widget A', amount: 1000, counts: true, cost: 200, how: ['2 x $100.00 = $200.00.'] }],
    shared: { codes: 'AL / JO', rate: '10%', pool: 160, shares: [{ name: 'Alex', code: 'AL', label: 'equal share: 50%', amount: 80, own: true }, { name: 'Jordan', code: 'JO', label: 'equal share: 50%', amount: 80, own: false }] } }],
  flags: [{ invoice: '1001', line: 'Widget A', amount: 1000, reason: 'Look at this.', severity: 'warning' }] });

/** The page with the shipped scripts. answers: ( url, body ) => the answer, { status, json }, a promise of one, or an Error to fail with. */
async function open(answers, o = {}) {
  const asked = [];
  const p = page({ html: form(o), now: Date.UTC(2026, 2, 20, 18), globals: {
    zdzData: { apiUrl: 'https://app.example.com/wp-json/zorderz/v1/', nonce: 'n', l10n: {}, customerLinkPatterns: ['^https://billing\\.example\\.com/c/\\w+$'] },
    zccCfg: { restUrl: 'https://app.example.com/wp-json/zorderz/v1/commission/', nonce: 'n1', appId: 'commission-calculator' },
    print() {},
    fetch: (url, opts) => {
      const u = new URL(url), q = { path: u.pathname.split('/commission/')[1], ...Object.fromEntries(u.searchParams), ...(opts.body ? JSON.parse(opts.body) : {}), method: opts.method, nonce: opts.headers['X-WP-Nonce'] };
      asked.push(q);
      return Promise.resolve(answers(q)).then((a) => {
        if (a instanceof Error) { throw a; }
        const wrapped = a && a.json !== undefined ? a : { status: 200, json: a };
        return { ok: wrapped.status < 400, status: wrapped.status, text: () => Promise.resolve(JSON.stringify(wrapped.json)) };
      });
    },
  } });
  p.run('zorderz/assets/js/zdz-kit.js').run(APP + 'assets/js/widget.js');
  p.asked = asked;
  p.fire = (type, detail) => p.doc.dispatchEvent(new p.win.CustomEvent(type, { detail: { appId: 'commission-calculator', ...detail } }));
  p.says = () => p.$('.zcc-result').seen;
  p.pick = (sel, v) => { p.$(sel).value = v; p.$(sel).dispatchEvent(new p.win.Event('change', { bubbles: true })); };
  await settle();
  return p;
}

test('every field the script looks for is in the app\'s own form', () => {
  const js = read(APP + 'assets/js/widget.js'), php = read(APP + 'includes/class-zcc-app.php');
  const wants = [...js.matchAll(/\bq\( '\.([\w-]+)' \)/g)].map((m) => m[1]).concat('zcc-chip', 'zcc-only-commission');
  assert.ok(wants.length > 10);
  wants.forEach((c) => assert.match(php, new RegExp('class="[^"]*\\b' + c + '\\b'), c));
});

test('nothing is asked for until the app is opened; then one\'s own figure for this month, once', async () => {
  const p = await open(() => answer());
  assert.deepEqual(p.asked, []);
  p.fire('zdz_app_launch', { options: {} });
  p.fire('zdz_app_focus', {});
  await p.after(50);
  assert.deepEqual(p.asked, [{ path: 'calculate', subject: '7', date_start: '2026-03-01', date_end: '2026-03-20', status: 'paid,partial', method: 'GET', nonce: 'n1' }]);
  assert.match(p.says(), /Alex/);
  p.fire('zdz_app_launch', { options: {} });
  await p.after(50);
  assert.equal(p.asked.length, 1, 'coming back to the app asks nothing again');
  p.fire('zdz_app_launch', { appId: 'jobs', options: { user_id: 8, date_start: '2026-01-01', date_end: '2026-01-31' } });
  await p.after(50);
  assert.equal(p.asked.length, 1, 'another app');
});

test('opened for somebody, it asks for them and never for somebody else', async () => {
  const p = await open((q) => (q.subject === '8' ? answer({ subject: 'Jordan', subject_uid: 8, date_start: '2026-01-01', date_end: '2026-01-31' }) : answer()));
  p.fire('zdz_app_launch', { options: { user_id: 8, date_start: '2026-01-01', date_end: '2026-01-31' } });
  p.fire('zdz_app_focus', {});
  await p.after(50);
  assert.deepEqual(p.asked.map((q) => [q.subject, q.date_start, q.date_end]), [['8', '2026-01-01', '2026-01-31']]);
  assert.deepEqual([p.$('.zcc-who').value, p.$('.zcc-month').value, p.$('.zcc-from').value], ['c:8', '2026-01', '2026-01-01'], 'the fields say what is shown');
  assert.equal(p.$('.zcc-stale').hidden, true);
  assert.equal(p.$('.zcc-plan').textContent, 'Tiered: 5% / 7%, on what was billed');

  const words = await open(() => answer());
  words.fire('zdz_app_launch', { options: { salesperson: 'Jordan', period: 'last month' } });
  await words.after(50);
  assert.deepEqual([words.asked[0].subject, words.asked[0].period], ['Jordan', 'last month']);

  const no = await open(() => ({ success: true, denied: true, message: 'Not yours to see.' }));
  no.fire('zdz_app_launch', { options: { user_id: 8, date_start: '2026-01-01', date_end: '2026-01-31' } });
  no.fire('zdz_app_focus', {});
  await no.after(50);
  assert.equal(no.says(), 'Not yours to see.');
  assert.equal(no.asked.length, 1);
});

test('a payer without a plan of their own chooses first', async () => {
  const p = await open(() => answer(), { payer: true, none: true });
  p.fire('zdz_app_focus', {});
  await p.after(50);
  assert.equal(p.asked.length, 0);
  p.$('.zcc-run').click();
  await p.after(50);
  assert.equal(p.says(), 'Choose a person first.');
  assert.equal(p.$('.zcc-more').open, true);
});

test('months, days, and the line that says the answer is for other choices', async () => {
  const p = await open(() => answer());
  p.$$('.zcc-chip')[1].click();
  await p.after(50);
  assert.deepEqual([p.asked[0].date_start, p.asked[0].date_end, p.$('.zcc-month').value], ['2026-02-01', '2026-02-28', '2026-02']);
  p.pick('.zcc-month', '2026-01');
  assert.deepEqual([p.$('.zcc-from').value, p.$('.zcc-to').value], ['2026-01-01', '2026-01-31']);
  assert.equal(p.asked.length, 1, 'choosing asks for nothing');
  assert.match(p.$('.zcc-stale').seen, /not for these choices/);
  p.pick('.zcc-month', '2026-02');
  assert.equal(p.$('.zcc-stale').hidden, true, 'back to what is shown');
  p.pick('.zcc-month', '2026-03');
  assert.equal(p.$('.zcc-to').value, '2026-03-20', 'this month runs to today');
  p.pick('.zcc-from', '2026-03-05');
  assert.equal(p.$('.zcc-month').value, '', 'these days are no month');
  p.pick('.zcc-status', 'all');
  p.$('.zcc-run').click();
  await p.after(50);
  assert.deepEqual([p.asked[1].date_start, p.asked[1].status], ['2026-03-05', 'all']);
  p.pick('.zcc-to', '');
  p.$('.zcc-run').click();
  await p.after(50);
  assert.equal(p.says(), 'Choose both days first.');
  assert.equal(p.asked.length, 2);
});

test('a slow answer to an earlier question is dropped', async () => {
  const wait = [];
  const p = await open((q) => new Promise((done) => wait.push(() => done(answer({ subject: q.date_start === '2026-02-01' ? 'February' : 'March' })))));
  p.$$('.zcc-chip')[1].click();
  p.$$('.zcc-chip')[0].click();
  await p.after(10);
  wait[1]();
  await p.after(10);
  assert.match(p.says(), /March/);
  wait[0]();
  await p.after(10);
  assert.match(p.says(), /March/);
  assert.doesNotMatch(p.says(), /February/);
});

test('a refusal and a failure are said, and the figure before them is gone', async () => {
  let n = 0;
  const p = await open(() => [answer(), { status: 400, json: { code: 'x', message: 'Dates must be YYYY-MM-DD.' } }, { status: 503, json: {} }][n++]);
  p.$('.zcc-run').click();
  await p.after(50);
  assert.match(p.says(), /\$80\.00/);
  p.$('.zcc-run').click();
  await p.after(50);
  assert.equal(p.says(), 'Dates must be YYYY-MM-DD.');
  p.$('.zcc-run').click();
  await p.after(5000);
  assert.doesNotMatch(p.says(), /\$/);
  assert.notEqual(p.says(), '');
});

test('a salesperson reads their invoices, without a word of costs, locks, or base pay', async () => {
  const p = await open(() => answer());
  p.$('.zcc-run').click();
  await p.after(50);
  const said = p.says();
  for (const part of ['$80.00', '#1001', 'Example <b>Customer</b> · Sampletown', 'Paid on 02/05/2026', 'Billed $1,000.00', 'Commission $80.00', 'Lines (2)', 'Widget A', 'Does not count']) {
    assert.ok(said.includes(part), part + ' in: ' + said);
  }
  assert.equal(p.$$('.zcc-result b').length, 0, 'an invoice\'s words are text');
  assert.doesNotMatch(said, /Costs?\b|Left after costs \$|Locked|Base pay|Total pay|How|To look at/);
  assert.equal(p.$('.zcc-months-fold'), null);
});

test('the payer reads the whole of it', async () => {
  const lock = { month: '2026-02', month_name: 'February 2026', user_id: 7, locked: null, open: 1, can_lock: true, needs_paid: false, ask: 'Lock February 2026 for Alex at $80.00?', label: 'Lock February 2026 for Alex' };
  const p = await open((q) => (q.path === 'calculate' ? { ...WITH_COSTS, notice: 'Two people share this code.', lock, review: [{ invoice_number: '1009', why: 'Nobody is named.' }] }
    : q.path === 'locked' ? { months: [{ name: 'January 2026', month: '2026-01', invoices: 3, locked: 2, commission: 55, by_name: 'Pat' }] } : { ok: true, message: 'February 2026 is locked: $80.00 on 1 invoice.' }), { payer: true });
  p.$('.zcc-run').click();
  await p.after(50);
  const said = p.says();
  for (const part of ['Costs $200.00', 'Left after costs $800.00', 'Discounts, taken off $50.00', 'Base pay $1,500.00', 'Total pay $1,580.00', 'Locked $80.00, invoices: 1', 'To look at: 1', 'Look at this.', 'In nobody’s figure: 1', '#1009', 'Nobody is named.',
    'Shared sale (AL / JO): $160.00 at 10%, divided', 'Jordan (JO) · equal share: 50% $80.00', 'Cost $200.00', '2 x $100.00 = $200.00.', 'Two people share this code.']) {
    assert.ok(said.includes(part), part + ' in: ' + said);
  }
  assert.doesNotMatch(said, /Not locked yet \$/, 'nothing is open, so no line about it');

  // The lock asks once more on the page, and only Yes locks.
  assert.equal(p.$('.zcc-sure').hidden, true);
  p.$('.zcc-lock-btn').click();
  assert.match(p.$('.zcc-lock').seen, /Lock February 2026 for Alex at \$80\.00\?/);
  p.$('.zcc-lock-no').click();
  await p.after(20);
  assert.deepEqual(p.asked.map((q) => q.path), ['calculate']);
  p.$('.zcc-lock-btn').click();
  p.$('.zcc-lock-yes').click();
  p.$('.zcc-lock-yes').click();
  await p.after(50);
  assert.deepEqual(p.asked.map((q) => q.path), ['calculate', 'lock-month', 'calculate'], 'pressed twice, locked once, and shown again');
  assert.deepEqual([p.asked[1].user_id, p.asked[1].month, p.asked[1].method], [7, '2026-02', 'POST']);

  const months = p.$('.zcc-months-fold');
  months.open = true;
  months.dispatchEvent(new p.win.Event('toggle'));
  await p.after(50);
  assert.match(months.seen, /January 2026 \$55\.00 locked, invoices: 2; not locked: 1 · Pat/);
  months.querySelector('.zcc-inv-num').click();
  await p.after(50);
  assert.deepEqual([p.asked.at(-1).date_start, p.asked.at(-1).date_end], ['2026-01-01', '2026-01-31']);
});

test('a lock whose answer never came says so, and may be pressed again', async () => {
  const lock = { month: '2026-02', month_name: 'February 2026', user_id: 7, locked: null, open: 1, can_lock: true, needs_paid: false, ask: 'Sure?', label: 'Lock' };
  const p = await open((q) => (q.path === 'calculate' ? answer({ lock }) : new TypeError('no line')), { payer: true });
  p.$('.zcc-run').click();
  await p.after(50);
  p.$('.zcc-lock-btn').click();
  p.$('.zcc-lock-yes').click();
  await p.after(5000);
  assert.notEqual(p.$('.zcc-lock [role="status"]').textContent, '');
  assert.equal(p.$('.zcc-lock-yes').disabled, false);
  assert.match(p.says(), /\$80\.00/);
});

test('an invoice opens under its row, one at a time, with its link to copy and what Commission holds of it', async () => {
  const doc = (n) => ({ ok: true, number: n, can_share: true, strip: { rows: [{ month: 'February 2026', billed: 1000, commission: 80, part: '', lines: [] }] }, doc: { number: n, issued: '2026-02-03', due: '2026-03-03', reference: 'PO 7', billed_to: ['Example Customer'], money: true, lines: [{ name: 'Widget A', rate: 500, qty: 2, amount: 1000 }],
    totals: { subtotal: 1000, discount: null, tax: 0, total: 1000, paid: 1000, due: 0 }, business: { name: 'Example Co', lines: ['1 Example Street'] }, logo: '' } });
  const p = await open((q) => (q.path === 'calculate' ? answer({}, { invoices: [INVOICE, { ...INVOICE, number: '1002' }] }) : q.path === 'invoice' ? doc(q.number) : { ok: true, link: 'https://billing.example.com/c/abc' }));
  p.$('.zcc-run').click();
  await p.after(50);
  const nums = p.$$('.zcc-inv-num');
  nums[0].click();
  await p.after(50);
  assert.deepEqual([p.asked[1].path, p.asked[1].number, p.asked[1].where, p.asked[1].target], ['invoice', '1001', 'commission', '7']);
  let sheet = p.$('.zcc-inv-sheet').seen;
  for (const part of ['Example Co', '1 Example Street', 'Due Date', 'PO 7', 'Rate', '$500.00', 'Subtotal', 'Amount Due', 'Print', 'Copy customer link', 'In Commission', 'February 2026', 'Close']) { assert.ok(sheet.includes(part), part + ' in: ' + sheet); }
  assert.equal(p.$$('.zcc-inv-sheet a').length, 0, 'no way out to the billing system');
  assert.equal(nums[0].getAttribute('aria-expanded'), 'true');
  p.$('.zdz-paper-copy').click();
  await p.after(50);
  assert.deepEqual([p.asked[2].path, p.asked[2].method], ['invoice-link', 'POST']);
  nums[1].click();
  await p.after(50);
  assert.deepEqual([p.$$('.zcc-inv-sheet')[0].seen, nums[0].getAttribute('aria-expanded')], ['', 'false'], 'the first one closed');
  p.$$('.zcc-close')[0].click();
  assert.equal(p.$$('.zdz-paper').length, 0);
  assert.equal(p.doc.activeElement, nums[1], 'back to where it was opened from');
});

test('an invoice that comes after another was opened does not open again', async () => {
  const wait = {};
  const p = await open((q) => (q.path === 'calculate' ? answer({}, { invoices: [INVOICE, { ...INVOICE, number: '1002' }] }) : new Promise((done) => { wait[q.number] = () => done({ ok: false, message: 'About ' + q.number, strip: null }); })));
  p.$('.zcc-run').click();
  await p.after(50);
  const nums = p.$$('.zcc-inv-num');
  nums[0].click(); nums[1].click();
  await p.after(10);
  wait['1002'](); wait['1001']();
  await p.after(10);
  assert.match(p.says(), /About 1002/);
  assert.doesNotMatch(p.says(), /About 1001/);
});

test('a sale in question: a salesperson reads one sentence, an administrator each question, and settles it', async () => {
  const own = await open(() => answer({ amount: 0 }, { invoices: [], held: [{ number: '1002', customer: 'Example <b>Customer</b>', date: '2026-02-06', billed: 800, why: 'An administrator looks at it first.' }] }));
  own.$('.zcc-run').click();
  await own.after(50);
  assert.match(own.says(), /In question, and not in this figure: 1/);
  assert.match(own.says(), /#1002 ?Example <b>Customer<\/b> · 02\/06\/2026 ?An administrator looks at it first\./);
  assert.equal(own.$$('.zcc-settle, .zcc-held .zcc-inv-num, .zcc-held b').length, 0, 'no button, no invoice to open, no markup');
  assert.equal(own.$('.zcc-held').open, true, 'not folded away');

  const held = { number: '1002', customer: 'Example Customer', date: '2026-02-06', billed: 800, commission: 70, asks: [{ line: 'Mystery part', amount: 300, text: 'No catalog match.' }, { line: '', amount: null, text: 'Two people have the code.' }], settle: { invoice_id: 2, asked: 'a1' } };
  let fail = true;
  const p = await open((q) => (q.path === 'calculate' ? { ...answer({}, { held: [held] }) } : fail ? { status: 400, json: { message: 'Look at the sale once more.' } } : { ok: true, message: 'It is in the figure now.' }), { payer: true });
  p.$('.zcc-run').click();
  await p.after(50);
  for (const part of ['As it was worked out: $70.00 of commission on $800.00 billed.', 'Mystery part · $300.00: No catalog match.', 'Two people have the code.']) {
    assert.ok(p.says().includes(part), part + ' in: ' + p.says());
  }
  p.$('.zcc-settle-pay').click();
  await p.after(50);
  assert.match(p.$('.zcc-held').seen, /Look at the sale once more\./, 'a refusal is said, and nothing is asked again');
  assert.deepEqual(p.asked.map((q) => q.path), ['calculate', 'settle']);
  assert.equal(p.$('.zcc-settle-not').disabled, false);
  fail = false;
  p.$('.zcc-settle-not').click();
  await p.after(50);
  const q = p.asked[2];
  assert.deepEqual([q.method, q.nonce, q.user_id, q.invoice_id, q.asked, q.say], ['POST', 'n1', 7, 2, 'a1', 'not']);
  assert.equal(p.asked[3].path, 'calculate', 'the last one that waited: the statement is worked out again');
  assert.equal(p.doc.activeElement, p.$('.zcc-figure'), 'and the place is on the new figure');
  p.$('.zdz-toast-action').click();
  await p.after(50);
  assert.deepEqual(p.asked.slice(4).map((x) => [x.path, x.say]), [['settle', 'back'], ['calculate', undefined]], 'Undo');
});

test('several sales in question are settled one after another, in place, and the figure is worked out again at the end', async () => {
  const held = (n) => ({ number: '100' + n, customer: '', date: '', billed: 800, commission: 70, asks: [{ line: '', amount: null, text: 'Two people have the code.' }], settle: { invoice_id: n, asked: 'a' + n } });
  const p = await open((q) => (q.path === 'calculate' ? answer({}, { held: [held(1), held(2)] }) : { ok: true, message: 'Invoice 100' + q.invoice_id + ' is paid.' }), { payer: true });
  p.$('.zcc-run').click();
  await p.after(50);
  assert.equal(p.$('.zcc-fresh').hidden, true);
  const [one, two] = p.$$('.zcc-held .zcc-flag');
  one.querySelector('.zcc-settle-pay').click();
  await p.after(50);
  assert.deepEqual(p.asked.map((q) => q.path), ['calculate', 'settle'], 'the month is not read again for each');
  assert.match(one.seen, /Invoice 1001 is paid\. Undo/);
  assert.equal(one.querySelector('.zcc-settle').hidden, true);
  assert.equal(p.doc.activeElement, one.querySelector('.zcc-undo'));
  assert.equal(p.$('.zcc-fresh').hidden, false, 'whoever wants the new figure now can have it');
  one.querySelector('.zcc-undo').click();
  await p.after(50);
  assert.equal(one.querySelector('.zcc-settle').hidden, false, 'both answers are there again');
  one.querySelector('.zcc-settle-not').click();
  await p.after(50);
  two.querySelector('.zcc-settle-pay').click();
  await p.after(50);
  assert.deepEqual(p.asked.map((q) => q.say || q.path), ['calculate', 'pay', 'back', 'not', 'pay', 'calculate']);
});

test('the lock is for the figure that is shown, and says which', async () => {
  const held = (n) => ({ number: '100' + n, customer: '', date: '', billed: 800, commission: 70, asks: [], settle: { invoice_id: n, asked: 'a' + n } });
  const lock = { month: '2026-02', month_name: 'February 2026', user_id: 7, shown: 40, locked: null, open: 1, can_lock: true, needs_paid: false, ask: 'Lock it at $40.00?', label: 'Lock February 2026' };
  const p = await open((q) => (q.path === 'calculate' ? answer({ lock }, { held: [held(1), held(2)] }) : { ok: true, message: 'Done.' }), { payer: true });
  p.$('.zcc-run').click();
  await p.after(50);
  assert.equal(p.$('.zcc-lock').hidden, false);
  p.$('.zcc-settle-pay').click();
  await p.after(50);
  assert.equal(p.$('.zcc-lock').hidden, true, 'the sum has changed since: there is nothing to lock by it');
  p.$('.zcc-fresh').click();
  await p.after(50);
  p.$('.zcc-lock-btn').click();
  p.$('.zcc-lock-yes').click();
  await p.after(50);
  assert.deepEqual(p.asked.filter((q) => q.path === 'lock-month').map((q) => [q.month, q.shown]), [['2026-02', 40]]);
});

test('lines of a name that cost nothing: said once, for every sale that waits for them', async () => {
  const held = (n, names) => ({ number: '100' + n, customer: '', date: '', billed: 800, commission: 70, asks: names.map((name) => ({ line: name, amount: 85, text: 'No match.', name })), settle: { invoice_id: n, asked: 'a' + n } });
  let fail = true;
  const p = await open((q) => (q.path === 'calculate' ? answer({}, { held: [held(1, ['Permit', 'Handle']), held(2, ['Permit'])] }) : fail ? { status: 400, json: { message: 'Not kept.' } } : { ok: true, message: 'Lines called "' + q.name + '" are work.' }), { payer: true });
  p.$('.zcc-run').click();
  await p.after(50);
  assert.deepEqual(p.$$('.zcc-no-cost').map((b) => b.textContent), ['Lines called "Permit" cost us nothing', 'Lines called "Handle" cost us nothing', 'Lines called "Permit" cost us nothing']);
  p.$('.zcc-no-cost').click();
  await p.after(50);
  assert.match(p.$('.zcc-held').seen, /Not kept\./);
  fail = false;
  p.$('.zcc-no-cost').click();
  await p.after(50);
  assert.deepEqual(p.asked.at(-1).name, 'Permit');
  assert.deepEqual(p.$$('.zcc-no-cost').map((b) => b.textContent), ['Undo', 'Lines called "Handle" cost us nothing', 'Undo'], 'the other sale does not ask again');
  assert.equal((p.$('.zcc-held').seen.match(/Lines called "Permit" are work\./g) || []).length, 2);
  p.$('.zcc-no-cost').click();
  await p.after(50);
  assert.equal(p.asked.at(-1).take_back, true);
  assert.deepEqual(p.$$('.zcc-no-cost').map((b) => b.textContent.slice(0, 5)), ['Lines', 'Lines', 'Lines']);
  assert.equal(p.$('.zcc-fresh').hidden, false);
});

test('when the new figure cannot be read, the place is on what is said instead', async () => {
  const held = { number: '1002', customer: '', date: '', billed: 800, commission: 70, asks: [], settle: { invoice_id: 2, asked: 'a1' } };
  let n = 0;
  const p = await open((q) => (q.path === 'calculate' ? (n++ ? new Error('gone') : answer({}, { held: [held] })) : { ok: true, message: 'Paid.' }), { payer: true });
  p.$('.zcc-run').click();
  await p.after(50);
  p.$('.zcc-settle-pay').click();
  await p.after(4000);
  assert.equal(p.doc.activeElement, p.$('.zcc-result .zcc-note'));
});

test('an answer that comes after somebody else was asked for changes nothing', async () => {
  const held = { number: '1002', customer: '', date: '', billed: 800, commission: 70, asks: [], settle: { invoice_id: 2, asked: 'a1' } };
  let late;
  const p = await open((q) => (q.path === 'settle' ? new Promise((yes) => { late = () => yes({ ok: true, message: 'Paid.' }); }) : answer({ subject: q.subject === '8' ? 'Jordan' : 'Alex', subject_uid: +q.subject }, q.subject === '8' ? {} : { held: [held] })), { payer: true });
  p.$('.zcc-run').click();
  await p.after(50);
  p.$('.zcc-settle-pay').click();
  await p.after(50);
  p.pick('.zcc-who', 'c:8');
  p.$('.zcc-run').click();
  await p.after(50);
  late();
  await p.after(50);
  assert.match(p.says(), /^Jordan/);
  assert.deepEqual(p.asked.map((q) => q.path), ['calculate', 'settle', 'calculate']);
});

test('what was looked at and is not paid, and what waits on other days, is said', async () => {
  const p = await open(() => answer({ amount: 0 }, { invoices: [], outside: '1 sale on other days of the month is in question too.', refused: [{ number: '1002', customer: 'Example Customer', date: '2026-02-06', billed: 800, why: 'An administrator looked at this sale.' }] }));
  p.$('.zcc-run').click();
  await p.after(50);
  assert.match(p.says(), /1 sale on other days of the month is in question too\. ?Looked at, and nothing is paid on them here: 1/);
  assert.match(p.says(), /#1002 ?Example Customer · 02\/06\/2026 ?An administrator looked at this sale\./);
  assert.equal(p.$$('.zcc-refused button').length, 0);
});

test('days without an invoice, and invoices that wait', async () => {
  const p = await open(() => answer({ amount: 0 }, { count: 0, invoices: [], empty: 'No paid or partly paid invoices for Alex (AL) yet.' }));
  p.$('.zcc-run').click();
  await p.after(50);
  assert.match(p.says(), /No paid or partly paid invoices for Alex \(AL\) yet\./);
  const waiting = [{ invoice_number: '1003', customer_name: 'Example Customer', date: '2026-02-12', total: 800, owed: 800, why: 'unpaid' }, { invoice_number: '1004', customer_name: '', date: '', total: 500, owed: 200, why: 'part' }];
  for (const payer of [false, true]) {
    const w = await open(() => answer({ amount: 0 }, { count: 0, invoices: [], waiting }), { payer });
    w.$('.zcc-run').click();
    await w.after(50);
    assert.match(w.says(), /Waiting to be paid: 2 #1003 Example Customer · 02\/12\/2026 Not paid yet: \$800\.00\. .* #1004 Partly paid: \$200\.00 of \$500\.00 still owed\./);
    assert.equal(w.$$('.zcc-waits .zcc-inv-num').length, payer ? 2 : 0, 'only the payer can open an invoice that is not in Commission yet');
  }
});

const PAY = { subject: 'Sam', subject_uid: 9, date_start: '2026-02-01', date_end: '2026-02-28', invoice_count: 2, units_total: 5,
  paycheck: { total_pay: 45, units_total: 5, resolved: false, missing_rates: ['w-c'], lines: { 'w-a': { label: 'Widget A', qty: 3, rate: 15, pay: 45 }, 'w-c': { label: 'Widget C', qty: 2, rate: null, pay: null } } },
  invoices: [{ invoice_number: '1001', customer_name: 'Example Customer', date: '2026-02-01', date_paid: '2026-02-05', counts: { 'w-a': 3, 'w-c': 2 }, units: 5 }], review: [{ invoice_number: '1007', item_id: 'w-a', why: 'Not marked.' }], count_notes: ['1 line is not counted.'], team_roles_note: 'Nobody is marked in Team Roles yet.' };

test('the pay sheet: kinds, pieces, rates, pay, and the jobs behind them; without prices when they are switched off', async () => {
  const p = await open((q) => (q.path === 'pay' ? PAY : { ok: false, message: 'x' }), { payer: true });
  p.pick('.zcc-who', 'p:9');
  assert.equal(p.$('.zcc-only-commission').hidden, true, 'no kind of invoice to choose for pay per piece');
  p.$('.zcc-run').click();
  await p.after(50);
  assert.deepEqual([p.asked[0].path, p.asked[0].subject, p.asked[0].status], ['pay', '9', undefined]);
  const said = p.says();
  for (const part of ['Sam', '$45.00', 'Kind Pieces Rate Pay', 'Widget A 3 $15.00 $45.00', 'Widget C 2 not set ?', 'No rate is set for: Widget C.', 'Not counted yet, for a person to look at: 1', 'Not marked.', '1 line is not counted.', 'Nobody is marked in Team Roles yet.', 'Jobs: 2', 'Example Customer · Paid on 02/05/2026', 'Widget A: 3 · Widget C: 2']) {
    assert.ok(said.includes(part), part + ' in: ' + said);
  }
  const tick = p.$('.zcc-switch input');
  tick.checked = false;
  tick.dispatchEvent(new p.win.Event('change'));
  assert.doesNotMatch(p.$('.zcc-pay').seen, /\$|Rate|Pay\b/);
  assert.match(p.$('.zcc-pay').seen, /Widget A 3 .*Total 5/);
  p.$('.zcc-run').click();
  await p.after(50);
  assert.doesNotMatch(p.$('.zcc-pay').seen, /\$/, 'still off after another month');
  p.$('.zcc-jobs .zcc-inv-num').click();
  await p.after(50);
  assert.deepEqual([p.asked.at(-1).where, p.asked.at(-1).target], ['installer', '9']);
});

test('where nobody is paid by the piece, the sheet says so and calls its sum an estimate', async () => {
  const p = await open((q) => (q.path === 'pay' ? { ...PAY, estimate: 'An estimate: what your work would come to by the piece. You are not paid from it.' } : { ok: false, message: 'x' }), { one: 'p:9' });
  p.fire('zdz_app_launch', { options: {} });
  await p.after(50);
  assert.match(p.says(), /You are not paid from it\. .*\$45\.00 Kind Pieces Rate Estimate/);
  assert.doesNotMatch(p.$('.zcc-result').seen.replace('You are not paid from it', '').replace('Paid on', ''), /\b[Pp]ay\b|\bpaid\b/, 'nowhere does it promise a payment');
});

test('jobs that are paid in part stand under the pay sheet, and a sheet that may be short says so', async () => {
  const waiting = { text: 'Not counted yet: 1 job that is paid in part (pieces: 4). It counts on the day it is paid off.', labels: { 'w-d': 'Widget D' }, invoices: [{ invoice_number: '1009', customer_name: 'Other <b>', date: '2026-02-03', date_paid: '', counts: { 'w-d': 4 }, units: 4 }] };
  const p = await open((q) => (q.path === 'pay' ? { ...PAY, waiting, short: 'The payments could not be read.' } : { ok: false, message: 'x' }), { one: 'p:9' });
  p.fire('zdz_app_launch', { options: {} });
  await p.after(50);
  assert.match(p.$('.zcc-not-yet').seen, /Not counted yet: 1 job that is paid in part \(pieces: 4\)\. .*#1009 Other <b> · Dated 02\/03\/2026 Widget D: 4/);
  assert.match(p.says(), /The payments could not be read\./);
  assert.ok(p.$('.zcc-pay').seen.includes('$45.00'), 'and are not in the pay');
  p.$('.zcc-not-yet .zcc-inv-num').click();
  await p.after(50);
  assert.deepEqual([p.asked.at(-1).number, p.asked.at(-1).where], ['1009', 'installer']);
});

test('somebody paid by the piece alone has it opened for them', async () => {
  const p = await open(() => PAY, { one: 'p:9' });
  p.fire('zdz_app_launch', { options: {} });
  await p.after(50);
  assert.deepEqual([p.asked[0].path, p.$('.zcc-plan').textContent], ['pay', 'Piece rate']);
});

const CHECK = { kinds: [{ item_id: 'a', label: 'Widget A', now: 3, careful: 2 }, { item_id: 'b', label: 'Widget B', now: 0, careful: 1.5 }], pay_now: 45, pay_careful: 37.5, used: 'plain', many: false, labels: { a: 'Widget A', b: 'Widget B' },
  jobs: [{ invoice_number: '1002', customer_name: 'Example <i>Customer</i>', now: { a: 1 }, careful: {}, pay: -15 }], lines_count: 12, lines: [{ invoice_number: '1003', customer_name: 'Other', text: '14 widgets <b>', why: 'Two numbers.' }] };

test('whoever pays reads the other count under the sheet: the sums, the jobs that differ, and the lines to read', async () => {
  const p = await open((q) => (q.path === 'pay' ? { ...PAY, check: CHECK } : { ok: false, message: 'x' }), { payer: true });
  p.pick('.zcc-who', 'p:9');
  p.$('.zcc-run').click();
  await p.after(50);
  const said = p.$('.zcc-check').seen;
  for (const part of ['the sum above does not go by it', 'Kind Counted above With care Difference', 'Widget A 3 2 -1', 'Widget B 0 1.5 +1.5', 'At today’s rates $45.00 $37.50 -$7.50', 'Jobs counted differently: 1', 'Example <i>Customer</i>', 'Counted above: Widget A: 1', 'With care: nothing', 'In money: -$15.00', 'Lines to read by eye: 12', '14 widgets <b>', 'Two numbers.']) {
    assert.ok(said.includes(part), part + ' in: ' + said);
  }
  assert.ok(p.$('.zcc-pay').seen.includes('$45.00'), 'the pay itself is as it was');
  const box = p.$('.zcc-result'), tick = p.$('.zcc-switch input');
  assert.equal(box.classList.contains('is-no-prices'), false);
  tick.checked = false;
  tick.dispatchEvent(new p.win.Event('change'));
  assert.equal(box.classList.contains('is-no-prices'), true, 'and the money of this part goes with the prices');
  p.$$('.zcc-check .zcc-with-prices').forEach((e) => assert.match(e.seen, /\$/));
  p.$('.zcc-check .zcc-inv-num').click();
  await p.after(50);
  assert.deepEqual([p.asked.at(-1).path, p.asked.at(-1).number, p.asked.at(-1).where, p.asked.at(-1).target], ['invoice', '1002', 'installer', '9']);
});

test('the other count: with care already, too many jobs, no job that differs, and one that could not be made', async () => {
  const draw = async (check) => {
    const p = await open(() => ({ ...PAY, check }), { payer: true });
    p.pick('.zcc-who', 'p:9');
    p.$('.zcc-run').click();
    await p.after(50);
    return p.$('.zcc-check');
  };
  const careful = (await draw({ ...CHECK, used: 'careful', jobs: [] })).seen;
  assert.doesNotMatch(careful, /does not go by it|Difference/);
  assert.match(careful, /Lines to read by eye: 12/);
  assert.match((await draw({ ...CHECK, many: true, jobs: [], lines: [] })).seen, /Choose a shorter time/);
  assert.match((await draw({ ...CHECK, jobs: [], pay_careful: null })).seen, /\$45.00 \? .*agree on every job/);
  assert.match((await draw({ failed: true })).seen, /The sheet stands as it is/);
  const p = await open(() => PAY, { one: 'p:9' });
  p.fire('zdz_app_launch', { options: {} });
  await p.after(50);
  assert.equal(p.$('.zcc-check'), null, 'whoever is paid is sent none');
});
