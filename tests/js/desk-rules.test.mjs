/*
 * The Document desk's rules (assets/js/desk.js), without its screens: what an amount or a quantity is, what the live total
 * comes to, the price search, the state of a document in words, the filters of the Earlier tab, and the administrators'
 * panel in words. The money, the lines and the reference have cases of their own that the server is held to as well.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { rules, boot } from './support/desk-page.mjs';

const R = await rules();
const V = JSON.parse(fs.readFileSync(new URL('./support/desk-vectors.json', import.meta.url), 'utf8'));
/** What the page's own world answers, as plain values of this one. */
const plain = (v) => JSON.parse(JSON.stringify(v));
const same = (got, want, words) => assert.deepEqual(plain(got), want, words);
const nb = (s) => s.replace(/[\u00a0\u202f]/g, ' ');
const words = (chips) => plain(chips).map((c) => nb(c[0]));

/* ------------------------------------------------------------------ money */

test('an amount is read as the server reads it, to the cent', () => {
  for (const [typed, cents] of V.cents) { assert.equal(R.toCents(typed), cents, JSON.stringify(typed)); }
  assert.equal(R.toCents(null), null);
  assert.equal(R.toCents(12.5), 1250, 'a number is read as its text');
});

test('the business\'s own sign may be typed, and no other', async () => {
  const uk = await rules({}, { locale: 'en-GB', currencySign: '£', l10n: { country: 'GB', hour12: false } });
  assert.equal(uk.toCents('£1,250.00'), 125000);
  assert.equal(uk.toCents('$20'), 2000);
  assert.equal(uk.toCents('€20'), null);
  assert.equal(R.toCents('£20'), null);
});

test('a line is worked out in whole cents, half a cent up, however large', () => {
  for (const [qty, rate, cents] of V.line_cents) { assert.equal(R.lineCents(qty, rate), cents, qty + ' x ' + rate); }
  assert.equal(R.lineCents(' 2\t', 100), 200, 'spaces round a quantity do not count');
  assert.equal(R.lineCents('2', -100), null);
  assert.equal(R.lineCents('2', 0.5), null);
  assert.equal(R.lineCents('2', null), null);
});

test('thousands of lines come to exactly what whole-number arithmetic says', () => {
  let seed = 7;
  const next = (n) => { seed = (seed * 1103515245 + 12345) % 2147483648; return seed % n; };
  for (let i = 0; i < 4000; i++) {
    const a = next(1000000), b = next(10000), rate = next(10000001);
    const want = Number(((BigInt(a) * 10000n + BigInt(b)) * BigInt(rate) + 5000n) / 10000n);
    assert.equal(R.lineCents(a + '.' + String(b).padStart(4, '0'), rate), want);
  }
  for (let i = 0; i < 4000; i++) {   // the highest price a line may have where a unit of money is small
    const a = next(3000), b = next(10000), rate = next(1000001) * 1000000 + next(1000000);
    const want = Number(((BigInt(a) * 10000n + BigInt(b)) * BigInt(rate) + 5000n) / 10000n);
    assert.equal(R.lineCents(a + '.' + String(b).padStart(4, '0'), rate), want, a + '.' + b + ' x ' + rate);
  }
});

test('cents are written back as a price is typed', () => {
  assert.equal(R.centsTyped(95000), '950.00');
  assert.equal(R.centsTyped(5), '0.05');
  assert.equal(R.centsTyped(1210), '12.10');
});

test('a currency without cents: none are taken, none are written, and a line comes to a whole unit', async () => {
  const jp = await rules({}, { locale: 'en-US', currencySign: '¥', l10n: { decimal: '.', thousands: ',', minorDigits: 0 } });
  for (const [typed, cents] of V.whole.typed) { assert.equal(jp.typedCents(typed), cents, JSON.stringify(typed)); }
  for (const [qty, rate, cents] of V.whole.line_cents) { assert.equal(jp.lineCents(qty, rate), cents, qty + ' x ' + rate); }
  assert.equal(jp.centsTyped(95000), '950');
  same(jp.linesAsTyped([{ qty: '2.5', rate: '950.00' }]), [{ qty: '2.5', rate: '950' }]);
  const line = (rate, qty) => ({ name: 'Lamp', description: '', qty: qty || '1', rate });
  assert.equal(nb(jp.readLines([line('25000')]).problem), '');
  assert.equal(nb(jp.readLines([line('1234.50')]).problem), 'Line 1 needs a price. Type it like 1,234.');
});

test('the highest price and total are the server\'s, in the business\'s currency', async () => {
  const jp = await rules({ limits: { rate: 1000000000, total: 10000000000 } }, { locale: 'en-US', currencySign: '¥', l10n: { decimal: '.', thousands: ',', minorDigits: 0 } });
  const says = (lines) => nb(jp.readLines(lines.map(([rate, qty]) => ({ name: 'Lamp', description: '', qty: qty || '1', rate }))).problem);
  assert.equal(says([['10000000']]), '');
  assert.equal(says([['10000001']]), 'Line 1: a price over ¥10,000,000 does not look right.');
  assert.equal(says([['10000000', '10'], ['1']]), 'The total is over ¥100,000,000. Check the lines.');
  boot({});
});

/* ------------------------------------------------------------------ dates */

test('a day is a real day or nothing', () => {
  assert.ok(R.dayNo('2026-12-22') - R.dayNo('2026-12-21') === 1);
  for (const bad of ['2026-02-30', '2026-13-01', '2026-1-1', '', null, '22/12/2026', {}]) { assert.ok(Number.isNaN(R.dayNo(bad)), String(bad)); }
  assert.equal(R.longDate('2027-01-05'), 'January 5, 2027');
  assert.equal(R.longDate('2027-02-31'), '');
});

test('a due date runs from the invoice\'s own date to a year after it', () => {
  assert.equal(R.dueOk('2026-12-22', '2026-12-22'), true);
  assert.equal(R.dueOk('2026-12-21', '2026-12-22'), false);
  assert.equal(R.dueOk('2027-12-22', '2026-12-22'), true);
  assert.equal(R.dueOk('2027-12-23', '2026-12-22'), false);
  assert.equal(R.dueOk('2027-02-30', '2026-12-22'), false);
});

test('a year before is the same day, and 1 March after a leap day', () => {
  assert.equal(R.yearBefore('2026-12-22'), '2025-12-22');
  assert.equal(R.yearBefore('2028-02-29'), '2027-03-01');
  assert.equal(R.yearBefore('soon'), '');
});

test('a time is said in the business\'s way, with its year when it is not this year', () => {
  const s = nb(R.whenAt('2026-12-17T14:05:00Z'));
  assert.match(s, /^Dec 1[678] at \d{1,2}:05 [AP]M$/);
  assert.match(nb(R.whenAt('2025-06-17T14:05:00Z')), /^Jun 1[678], 2025 at /);
  for (const bad of ['', 'soon', '2026-12-17', '<b>2026-12-17T14:05:00Z</b>', null, 5]) { assert.equal(R.whenAt(bad), '', String(bad)); }
});

/* ------------------------------------------------------------------ text and the customer */

test('a one-line field is cleaned as the server cleans it', () => {
  assert.equal(R.srvLine('  Sam \t\n Example\u00a0\u2003 ', 200), 'Sam Example');
  assert.equal(R.srvLine('S\u200bam\u202e\u0007', 200), 'Sam', 'characters that do not show go');
  assert.equal(R.srvLine('👩\u200d👩\u200d👧 ok', 200), '👩\u200d👩\u200d👧 ok', 'a joined emoji stays whole');
  const flag = '\u{1F3F4}\u{E0067}\u{E0062}\u{E0073}\u{E0063}\u{E0074}\u{E007F}';
  assert.equal(R.srvLine(flag + ' a\u{E0061}b', 200), flag + ' ab', 'tag characters stay only inside a flag');
  assert.equal(R.srvLine('😀😀😀', 2), '😀😀', 'cut by whole characters');
});

test('a customer goes by first and last name, else by the company', () => {
  assert.equal(R.customerName({ first: ' Sam ', last: 'Example', company: 'Example Co' }), 'Sam Example');
  assert.equal(R.customerName({ first: '', last: 'Example' }), 'Example');
  assert.equal(R.customerName({ first: ' ', last: '', company: ' Example Co ' }), 'Example Co');
  assert.equal(R.customerName({}), '');
});

test('an address the server would have to change is not taken', () => {
  for (const good of ['sam@example.com', 'Sam.E+desk@mail.example.com']) { assert.equal(R.emailAsTyped(good), true, good); }
  for (const bad of ['sam@example', 'sam@@example.com', 'sam example@example.com', 'sam@exa_mple.com', 'sam@example.com.', 'sam@-example.com', 'a@b.c', '']) { assert.equal(R.emailAsTyped(bad), false, bad); }
});

/* ------------------------------------------------------------------ the reference */

test('the reference is the one the server would write', () => {
  for (const [customer, lines, want] of V.reference.cases) { assert.equal(R.suggestReference(customer, lines, V.reference.rules), want, JSON.stringify([customer, lines])); }
});

test('a business with codes and no shape of its own has a reference only where a line names one', () => {
  for (const [customer, lines, want] of V.reference_coded.cases) { assert.equal(R.suggestReference(customer, lines, V.reference_coded.rules), want, JSON.stringify([customer, lines])); }
});

test('the reference follows the business\'s own shape and words', () => {
  const lines = [{ name: 'Repair', description: '' }], zip = { zip: '12345' };
  assert.equal(R.suggestReference(zip, lines, { write: '{category}/{postal}', sep: '/', words: [['repair', 'RP']] }), 'RP/12345');
  assert.equal(R.suggestReference(zip, [], { write: '{category}/{postal}', sep: '/', words: [['repair', 'RP']] }), '12345');
  assert.equal(R.suggestReference(zip, lines, { write: '', sep: '-', words: [['repair', 'RP']] }), '', 'a business that writes none');
  assert.equal(R.suggestReference(zip, lines, null), '');
  assert.equal(R.suggestReference(zip, lines, { write: '{postal}-{category}', sep: '-', words: [['', 'X'], ['repair', ''], 'repair', ['repair', 'RP']] }), '12345-RP', 'half a pair is no pair');
});

/* ------------------------------------------------------------------ salesperson codes */

test('initials in brackets are found only when they are somebody\'s', () => {
  const known = R.knownCodes(boot());
  same(R.codesIn('Visit (ax & JD) and (AX/SM)', known), ['AX', 'JD', 'SM']);
  same(R.codesIn('Visit (HOA), (ZZ), (A), AX, (AX JD)', known), []);
  assert.equal(R.whoseCode(boot(), 'JD'), 'Jordan');
  assert.equal(R.whoseCode(boot(), 'SM'), '', 'a code of someone who is not on the list has no name');
  assert.equal(R.whoseCode(boot({ people: [{ uid: 1, name: 'Alex', initials: 'AX' }, { uid: 2, name: 'Avery', initials: 'ax' }] }), 'AX'), '', 'two people: nobody is named');
});

/* ------------------------------------------------------------------ the lines */

const L = (name, rate, qty = '1', description = '') => ({ name, description, qty, rate });

test('the lines go as they were typed, and the first thing wrong is said by its place', () => {
  const ok = plain(R.readLines([L(' Repair ', ' 1,250.00', ' 2 '), L('Visit', '0', '')]));
  assert.equal(ok.problem, '');
  assert.equal(ok.total, 250000);
  assert.deepEqual(ok.lines, [{ name: 'Repair', description: '', qty: '2', rate: '1,250.00' }, { name: 'Visit', description: '', qty: '1', rate: '0' }]);
  const says = (lines) => R.readLines(lines).problem;
  assert.equal(says([]), 'Add at least one line.');
  assert.equal(says([L('Repair', '10'), L('', '10')]), 'Line 2 needs an item name.');
  assert.match(says([L('Repair', '10', '1,5')]), /^Line 1: the quantity does not look right\./);
  assert.match(says([L('Repair', '10', '1.23456')]), /^Line 1: the quantity/);
  assert.match(says([L('Repair', '12,50')]), /^Line 1 needs a price/);
  assert.match(says([L('Repair', '-5')]), /^Line 1 needs a price/);
  assert.equal(says([L('Repair', '100000.01')]), 'Line 1: a price over $100,000.00 does not look right.');
  assert.equal(says([L('Repair', '100000', '10')]), '');
  assert.equal(says([L('Repair', '100000', '10'), L('Visit', '0.01')]), 'The total is over $1,000,000.00. Check the lines.');
});

test('60 lines, and one more only when a free line is among them', () => {
  const many = (n, free = 0) => Array.from({ length: n }, (x, i) => (i < free ? '0' : '10'));
  assert.equal(R.tooManyLines(many(60)), false);
  assert.equal(R.tooManyLines(many(61)), true);
  assert.equal(R.tooManyLines(many(61, 1)), false);
  assert.equal(R.tooManyLines(many(62, 2)), true, 'one free line, however many there are');
  assert.equal(R.readLines(many(61).map((p) => L('Repair', p))).problem, 'A document can have at most 60 lines.');
});

/* ------------------------------------------------------------------ the price search */

test('the price search finds every word in any order, what starts with them first', () => {
  const m = R.priceModel({ guide: { version: 'A 1' }, book: { version: 'B 2' }, items: [
    { item: 'Desk lamp', desc: 'New desk lamp', words: 'panel', group: 'Lamps', price_cents: 10000, hint: '' },
    { item: 'Lamp desk', desc: '[Color] base', words: '', group: 'Desks', price_cents: null, hint: '$10 per hour' },
    { item: 'Étoile', desc: '12\u00d724', words: '', group: 'Lamps', price_cents: 5000 },
    { item: 'Underlamp', desc: '', words: '', group: '', price_cents: -1 }, { item: ' ', price_cents: 1 }, null, 'x',
  ] });
  const names = (q) => plain(R.priceFind(m, q)).map((x) => x.item);
  assert.deepEqual(names('lamp'), ['Lamp desk', 'Desk lamp', 'Étoile', 'Underlamp']);
  assert.deepEqual(names('desk  LAMP'), ['Desk lamp', 'Lamp desk']);
  assert.deepEqual(names('etoile 12x24'), ['Étoile']);
  assert.deepEqual(names('panel'), ['Desk lamp'], 'the list\'s own words for it count');
  assert.deepEqual(names('s'), [], 'two letters at least');
  assert.deepEqual(names('nothing like it'), []);
  assert.equal(m.items.length, 4, 'an entry with no item is none');
  assert.equal(plain(m.items[3]).price, null, 'a price that is not one is left empty');
  same(R.priceFind(R.priceModel('nonsense'), 'lamp'), []);
  const long = R.priceModel({ items: Array.from({ length: 14 }, (x, i) => ({ item: 'Visit ' + i, price_cents: 100 })) });
  assert.equal(R.priceFind(long, 'visit').length, 8, 'at most eight');
});

/* ------------------------------------------------------------------ the state of a document */

const D = (more) => Object.assign({ kind: 'estimate', status: 'draft', total: '100.00', paid: '0.00', emailed_at: '', fb_state: 'waiting', fb_number: '', approved_at: '', customer_view: {} }, more);

test('a document\'s chips: paid, emailed, approved or viewed, and where it stands with the billing system', () => {
  R.setBoot();
  assert.deepEqual(words(R.stateChips(D(), true)), ['Draft', 'Waiting for Example Books']);
  assert.deepEqual(words(R.stateChips(D({ status: 'void', fb_state: 'done' }), true)), ['Void'], 'a void one says only that');
  assert.deepEqual(words(R.stateChips(D({ kind: 'invoice', paid: '100.00', emailed_at: 'x', fb_state: 'done', fb_number: '#1001' }), true)), ['Paid', 'Emailed', 'In Example Books as #1001']);
  assert.deepEqual(words(R.stateChips(D({ kind: 'invoice', paid: '40.00', fb_state: 'check' }), true)), ['Part paid', 'Draft', 'Check by hand']);
  assert.deepEqual(words(R.stateChips(D({ paid: '40.00' }), true)), ['Draft', 'Waiting for Example Books'], 'an estimate is never paid');
  assert.deepEqual(words(R.stateChips(D({ approved_at: '2026-12-20T10:00:00Z', fb_state: 'done' }), true)), ['Draft', 'Approved', 'In Example Books']);
  assert.deepEqual(words(R.stateChips(D({ approved_at: '2026-12-20T10:00:00Z', approved_changed: true, fb_state: '' }), true)), ['Draft', 'Approved as sent; it has changed: check by hand']);
  assert.deepEqual(words(R.stateChips(D({ customer_view: { engaged: { count: 1 } }, fb_state: '' }), true)), ['Draft', 'Viewed']);
  assert.deepEqual(words(R.stateChips(D({ customer_view: { opened: { count: 3 } }, fb_state: '' }), true)), ['Draft'], 'opened alone is not viewed');
  assert.deepEqual(words(R.stateChips(D({ approved_at: '2026-12-20T10:00:00Z', fb_state: '' }), false)), ['Draft'], 'on its own page the Customer part says it');
});

test('nothing waits for a billing system that is not connected', () => {
  R.setBoot({ billing: { connected: false, name: '' } });
  assert.deepEqual(words(R.stateChips(D(), true)), ['Draft']);
  assert.deepEqual(words(R.stateChips(D({ fb_state: 'check' }), true)), ['Draft', 'Check by hand'], 'what needs a person is still said');
  assert.deepEqual(words(R.stateChips(D({ fb_state: 'done', fb_number: '1001' }), true)), ['Draft', 'In the billing system as #1001']);
  assert.equal(R.payChip({ fb_state: 'waiting' }), null);
  R.setBoot();
  same(R.payChip({ fb_state: 'sending' }), ['Waiting for Example Books', 'warn']);
  same(R.payChip({ fb_state: 'done' }), ['In Example Books', 'ok']);
  assert.equal(R.payChip({ fb_state: 'done', void: true }), null);
});

test('a way to pay taken off the list since still says what it was', () => {
  R.setBoot();
  assert.equal(R.methodWords('check'), 'Check');
  assert.equal(R.methodWords('bank_transfer'), 'Bank transfer');
});

/* ------------------------------------------------------------------ the customer's link and balance */

const view = (more) => ({ status: 'emailed', emailed_at: '2026-12-20T10:00:05Z', customer_view: Object.assign({ state: 'on', since: '2026-12-20T10:00:00Z', until: '2027-03-20T10:00:05Z', next: true }, more) });

test('until when the customer\'s link works, and only of an email that went with it', () => {
  assert.equal(nb(R.linkWords(view())), 'The customer\'s link works until Mar 20, 2027 (90 days after the last email).');
  assert.match(nb(R.linkWords(view({ state: 'expired' }))), /^The customer's link stopped working Mar 20, 2027 \(90 days after the last email\)\. The next email makes a new one\.$/);
  assert.match(nb(R.linkWords(view({ state: 'expired', next: false }))), /\(90 days after the last email\)\.$/, 'no promise of a new one');
  assert.match(nb(R.linkWords(view({ state: 'expired' }), true)), /\(90 days after the last email\)\.$/, 'nor for a document that cannot be emailed');
  assert.equal(R.linkWords(view({ state: '' })), 'The customer has no working link. The next email makes one.');
  assert.equal(R.linkWords(view({ state: '', next: false })), 'The customer has no working link.');
  assert.equal(R.linkWords(Object.assign(view({ state: '' }), { emailed_at: '' })), '', 'never emailed: nothing');
  assert.equal(R.linkWords(Object.assign(view(), { emailed_at: '2026-12-19T10:00:00Z' })), '', 'a link made by a send that then failed: nothing');
  assert.equal(R.linkWords(Object.assign(view(), { status: 'void' })), '');
  assert.equal(R.linkWords({ status: 'emailed', emailed_at: 'x' }), '');
});

test('what the customer is told of the balance, only when it is not the desk\'s own', () => {
  const inv = (b, more) => Object.assign({ kind: 'invoice', status: 'emailed', customer_view: { state: 'on' }, customer_balance: b }, more);
  assert.equal(R.balanceWords(inv({ state: 'fb', due: '40.00', same: false })), 'The customer\'s page and PDF show the balance Example Books has: $40.00 due.');
  assert.equal(R.balanceWords(inv({ state: 'fb', due: '0.00', same: false })), 'The customer\'s page and PDF show the balance Example Books has: paid in full.');
  assert.match(R.balanceWords(inv({ state: 'unsure', due: '', why: 'differs', same: false })), /does not match what the desk has yet\.$/);
  assert.match(R.balanceWords(inv({ state: 'unsure', due: '', why: 'cannot', same: false })), /can't check this invoice against Example Books\.$/);
  assert.equal(R.balanceWords(inv({ state: 'fb', due: '40.00', same: true })), '');
  assert.equal(R.balanceWords(inv({ state: 'fb', due: '40.00', same: false }, { customer_view: { state: 'expired' } })), '', 'nothing of a page the customer cannot open');
  assert.equal(R.balanceWords(inv({ state: 'fb', due: '40.00', same: false }, { kind: 'estimate' })), '');
});

/* ------------------------------------------------------------------ the deposit limit */

test('a sure ask holds an email, a possible one only warns', () => {
  assert.equal(R.depBlocking({ blocking: 2, findings: [] }), 2);
  assert.equal(R.depBlocking({ findings: [{ sure: true }, { sure: false }, {}] }), 2);
  assert.equal(R.depBlocking({ findings: [{ sure: false }] }), 0);
  assert.equal(R.depBlocking(null), 0);
  assert.equal(R.limitWords('dep_over_estimate', '$100.00'), 'This estimate asks for a deposit over the limit, which is $100.00 for this price.');
  assert.equal(R.limitWords('dep_over_invoice', ''), 'This invoice asks for a deposit over the limit.');
});

/* ------------------------------------------------------------------ Earlier */

test('the filters of the earlier estimates and invoices', () => {
  const pass = (r, f) => R.oldPasses(r, f);
  const est = { kind: 'estimate', status: 'sent', open: true, desk: null };
  assert.equal(pass(est, 'open'), true);
  assert.equal(pass(est, 'accepted'), false);
  assert.equal(pass({ ...est, open: false, accepted_here: true }, 'accepted'), true, 'accepted here only is under Accepted too');
  assert.equal(pass({ ...est, status: 'invoiced' }, 'accepted'), true);
  assert.equal(pass({ ...est, status: 'draft' }, 'draft'), true);
  assert.equal(pass({ ...est, desk: { emailed_count: 1 } }, 'resent'), true);
  assert.equal(pass({ ...est, desk: { emailed_count: 0 } }, 'resent'), false);
  assert.equal(pass({ ...est, open: false }, 'all'), true);
  const inv = { kind: 'invoice', state: 'part', owed: '40.00', overdue: true };
  assert.equal(pass(inv, 'owed'), true);
  assert.equal(pass({ ...inv, state: 'draft' }, 'owed'), false, 'a draft is owed by nobody');
  assert.equal(pass({ ...inv, owed: '0.00' }, 'owed'), false);
  assert.equal(pass(inv, 'overdue'), true);
  assert.equal(pass({ ...inv, state: 'paid' }, 'paid'), true);
  assert.equal(pass({ ...inv, state: 'unpaid' }, 'unpaid'), true);
  assert.equal(R.oldHay({ number: '1001', customer: 'Sam Example', sp: 'AX', area: 'Springfield', item: 'Repair' }), '1001 sam example ax springfield repair');
});

test('an earlier estimate says the billing system\'s own word, never "Accepted" before it is accepted there', () => {
  const chips = (r, dk) => words(R.oldStatusChips({ kind: 'estimate', ...r }, dk));
  assert.deepEqual(chips({ status: 'viewed' }, null), ['Viewed']);
  assert.deepEqual(chips({ status: 'accepted', fb_word: 'sent' }, { approved_at: 'x', fb_accept: 'waiting' }), ['Sent']);
  assert.deepEqual(chips({ status: 'accepted', fb_word: 'accepted' }, { approved_at: 'x', fb_accept: 'waiting' }), ['Accepted']);
  assert.deepEqual(chips({ status: 'accepted', fb_word: 'sent' }, { approved_at: 'x', fb_accept: 'done' }), ['Accepted']);
  assert.deepEqual(chips({ status: 'accepted' }, { approved_at: 'x', fb_accept: '' }), [], 'its own word is not known: nothing is made up');
  assert.deepEqual(chips({ status: 'on_hold' }, null), ['on hold'], 'a word there is no sentence for is shown as it is');
  assert.deepEqual(words(R.oldMarkedChips({ marked_here: true }, null)), ['Marked accepted in Estimates']);
  assert.deepEqual(words(R.oldMarkedChips({ marked_here: true }, { approved_at: 'x' })), []);
});

test('an earlier invoice says what is paid, and a draft marked sent there is not called a draft', () => {
  const chips = (r, dk) => words(R.oldStatusChips({ kind: 'invoice', ...r }, dk));
  assert.deepEqual(chips({ state: 'unpaid', overdue: true }), ['Nothing paid', 'Overdue']);
  assert.deepEqual(chips({ state: 'part' }), ['Part paid']);
  assert.deepEqual(chips({ state: 'deposit' }), ['Deposit paid']);
  assert.deepEqual(chips({ state: 'draft' }, null), ['Draft']);
  assert.deepEqual(chips({ state: 'draft' }, { fb_mark: 'marked' }), []);
});

test('what the desk did with an earlier document', () => {
  R.setBoot();
  const chips = (dk) => words(R.oldDeskChips(dk));
  assert.deepEqual(chips(null), []);
  assert.deepEqual(chips({ emailed_count: 2, viewed: 1, opened: 3 }), ['Viewed', 'Sent again here']);
  assert.deepEqual(chips({ opened: 3 }), ['Opened']);
  assert.deepEqual(chips({ approved_at: 'x', fb_accept: 'waiting' }), ['Approved', 'Approval waiting for Example Books']);
  assert.deepEqual(chips({ approved_at: 'x', est_accepted: true, fb_accept: 'done' }), ['Approved; shown accepted in Estimates', 'Approval in Example Books too']);
  const held = 'Approved as sent; it has changed: check by hand';
  assert.deepEqual(chips({ approved_at: 'x', approved_changed: true, fb_accept: 'failed', changed: true }), [held], 'one "check by hand", nothing beside it');
  assert.deepEqual(chips({ approved_at: 'x', changed: true, fb_accept: 'waiting' }), [held]);
  assert.deepEqual(chips({ approved_at: 'x', changed: true, fb_accept: 'done' }), ['Approved', 'Approval in Example Books too', 'Changed in Example Books since it came onto the desk']);
  assert.deepEqual(chips({ paid: '40.00', fb_mark: 'marked' }), ['Paid here $40.00', 'Marked sent in Example Books']);
  assert.deepEqual(chips({ fb_mark: 'draft', fb_state: 'check' }), ['Check by hand', 'Stays a draft in Example Books']);
});

/* ------------------------------------------------------------------ the administrators' panel, in words */

test('a note loses its codes and the store\'s own markers', () => {
  assert.equal(R.cleanNote('unknown: interrupted; the answer was cut off. client=123.45@v2 (2 tries) twin=77'), 'The answer was cut off. (2 tries)');
  assert.equal(R.cleanNote('Plain words: kept'), 'Plain words: kept');
  assert.equal(R.noteCode('no_salesperson: (AB) is nobody'), 'no_salesperson');
  assert.equal(R.noteCode('Look: there'), '');
});

test('Check by hand in words', () => {
  assert.equal(R.checkWords('no_salesperson: 3 tries'), 'No salesperson: choose one here, then press Send again.');
  assert.equal(R.checkWords('initials_shared: (AX) is Alex and Avery'), 'Two people have the initials AX. Give one of them different initials, then Send again.');
  assert.match(R.checkWords('initials_shared'), /^Two people have the same initials\./);
  assert.match(R.checkWords('interrupted'), /^It was interrupted while it was being sent/);
  assert.match(R.checkWords('body missing'), /^Its details are missing/);
  assert.equal(R.checkWords('unknown: no answer; look there first'), 'No answer; look there first');
  assert.equal(R.checkWords('odd_code'), 'odd code');
  assert.match(R.checkWords('tried_before: ...'), /^It was tried before/);
});

test('a run in words: only what happened, and why it stopped', () => {
  assert.equal(R.runWords({ done: 2, back: 1, check: 0 }), '2 sent, 1 back in the line.');
  assert.equal(R.runWords({ done: 1, why: 'budget' }), '1 sent. It ran out of time; the rest waits for the next run.');
  assert.equal(R.runWords({ why: 'billing_down' }), 'Example Books is not answering; the rest waits for the next run.');
  assert.match(R.runWords({ no_email: 2, why: 'no_email', paused: true }), /^2 waiting for an email\. The oldest documents waiting have no email.* It turned itself off after three runs/);
  assert.equal(R.runWords({}), '');
  assert.equal(R.runWords({ why: 'something_new' }), 'something new');
  assert.equal(R.runWords(null), '');
});

test('a problem and a send that did not go, in words', () => {
  assert.equal(R.problemWords('initials_shared', { salesperson: { uid: 7, initials: 'AX' } }), 'Two people have the initials AX. Give one of them different initials, then Send again.');
  assert.match(R.problemWords('deposit_over', { changeable: true }), /change the wording on the desk first\.$/);
  assert.match(R.problemWords('deposit_over', { changeable: false }), /can no longer be changed on the desk/);
  assert.equal(R.problemWords('brand_new', null), 'brand new');
  assert.equal(R.sendWords({ code: 'busy', note: 'x' }), 'Another send is running. Try again in a minute.');
  assert.match(R.sendWords({ code: 'source_not_ready', note: 'x' }), /^Its estimate has not gone to Example Books yet/);
  assert.equal(R.sendWords({ code: 'found', note: 'It was there already as #1001.' }), 'It was there already as #1001.');
  assert.equal(R.sendWords({ code: 'odd', note: 'odd: The total differs. client=9' }), 'The total differs.');
  assert.equal(R.sendWords({ code: 'odd', note: '' }), '');
});

test('the sign-in to the billing system in one line', () => {
  assert.match(nb(R.signInWords({ state: 'ok', until: '2027-01-05T10:00:00Z' })), /^Signed in to Example Books until Jan \d, 2027 at /);
  assert.equal(R.signInWords({ state: 'ok' }), 'Signed in to Example Books.');
  assert.match(R.signInWords({ state: 'due' }), /renews by itself/);
  assert.match(R.signInWords({ state: 'reconnect' }), /connects it again under Zorderz → Credentials/);
  assert.match(R.signInWords(null), /^This site has no working sign-in/);
});

test('the question before the payment schedule is turned on says whom it truly reaches', () => {
  for (const mode of ['test', 'on']) {
    for (const e of ['off', 'test', 'on']) {
      for (const a of ['off', 'test', 'on', 'absent']) {
        const q = R.scheduleAsk(mode, e, a), stopped = e === 'off' || a === 'off' || a === 'absent', at = [mode, e, a].join(' ');
        assert.equal(/no desk estimate gets it/.test(q), stopped, at);
        assert.equal(/for every customer\?/.test(q), mode === 'on' && e === 'on' && a === 'on', at);
        assert.equal(/until both change/.test(q), e === 'off' && (a === 'off' || a === 'absent'), at);
        assert.equal(/test customers only/.test(q), !stopped && !(mode === 'on' && e === 'on' && a === 'on'), at);
      }
    }
  }
});

test('a date the app left alone, in words', () => {
  const day = { kind: 'invoice', number: 'DESK-I-1222-ABCD', fb_id: '77', knew: '2026-12-01', now: '2026-12-05', why: 'moved' };
  assert.equal(R.dateWords(day), 'DESK-I-1222-ABCD: its date is 12/05/2026; before the app wrote to it, it was 12/01/2026.');
  assert.equal(R.dateWords({ ...day, knew: '' }), 'DESK-I-1222-ABCD: its date is 12/05/2026.');
  assert.equal(R.dateWords({ ...day, now: '' }), 'DESK-I-1222-ABCD: its date could not be read; before the app wrote to it, it was 12/01/2026.');
  assert.equal(R.dateWords({ ...day, now: '', knew: 'x' }), 'DESK-I-1222-ABCD: its date could not be read.');
  assert.match(R.dateWords({ ...day, why: 'mark_unclear' }), /^DESK-I-1222-ABCD: Example Books may show it marked sent; .* Its date is 12\/05\/2026\.$/);
  assert.equal(R.dateWords({ ...day, number: '', knew: '' }), 'Invoice 77 of Example Books: its date is 12/05/2026.');
});

test('the ways to pay as they are kept: no empty rows, no colon after the name', () => {
  same(R.payLines([{ label: ' Check: ', text: 'Example Co \r\n1 First Street  \n' }, { label: 'Card', text: ' ' }, { label: '', text: '' }]), [{ label: 'Check', text: 'Example Co\n1 First Street' }]);
});
