/*
 * Money and quantities as a person types them, in the business's own number format ("1,234.56", "1.234,56", "1 234,56",
 * "1'234.56"): ZDZ.ui.readNumber() in the kit and, on top of it, the Document desk's typedCents() and typedQty().
 *
 * The cases are in support/typed-numbers.json; tests/unit/TypedNumbersTest.php holds the server to the same ones. What must
 * never happen: a text read as another amount than the person meant.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { rules } from './support/desk-page.mjs';

const T = JSON.parse(fs.readFileSync(new URL('./support/typed-numbers.json', import.meta.url), 'utf8'));
const LANG = { '1,234.56': 'en-US', '1.234,56': 'de-DE', '1 234,56': 'nb-NO', "1'234.56": 'de-CH' };
const FORMATS = Object.keys(T.formats);

/** A page of a business that writes numbers in one of the four formats: the kit's helpers and the desk's rules. */
async function business(format, sign) {
  const x = T.formats[format], R = await rules({}, { locale: LANG[format], currencySign: sign || x.sign, l10n: { decimal: x.decimal, thousands: x.thousands, hour12: false } });
  return { R, ui: R.page.win.ZDZ.ui, x };
}
const pages = Object.fromEntries(await Promise.all(FORMATS.map(async (f) => [f, await business(f)])));
const each = (part, run) => { let n = 0; T[part].forEach(([formats, cases]) => formats.forEach((f) => cases.forEach((c) => { run(pages[f], c, f + ' ' + JSON.stringify(c[0])); n++; }))); return n; };

test('an amount as typed', () => {
  const n = each('amounts', ({ R, ui }, [typed, plain, cents], what) => {
    assert.equal(ui.readNumber(typed), plain, what);
    assert.equal(R.typedCents(typed), cents, what);
  });
  assert.ok(n > 180, n + ' cases');
});

test('a quantity as typed', () => {
  const n = each('quantities', ({ R }, [typed, plain], what) => { assert.equal(R.typedQty(typed), plain, what); });
  assert.ok(n > 80, n + ' cases');
});

test('what the page fills in itself reads back as the same cents', () => {
  for (const f of FORMATS) {
    const { R, ui, x } = pages[f], comma = x.decimal === ',';
    for (const [cents, point, withComma] of T.filled) { assert.equal(R.centsTyped(cents), comma ? withComma : point, f); }
    for (let i = 0; i < 6000; i++) {
      const cents = i < 3000 ? i : (i * 7919 * 1000003) % 100000000000, qty = (i * 37 % 1000) + '.' + String(i % 10000).padStart(4, '0');
      if (R.typedCents(R.centsTyped(cents)) !== cents) { assert.fail(f + ': ' + cents + ' came back otherwise from ' + R.centsTyped(cents)); }
      if (R.typedQty(ui.typedNumber(qty)) !== qty) { assert.fail(f + ': a quantity of ' + qty + ' came back otherwise'); }
    }
    for (const text of ['', '-', '2', '1.2.3', 'free', '12:30']) { assert.equal(ui.typedNumber(text), text, 'only a figure with a point is written anew'); }
    assert.equal(ui.typedNumber(null), '');
  }
});

test('an amount from the server reads the same in every format', async () => {
  for (const f of FORMATS) {
    const { R } = await business(f, '$');
    for (const [stored, cents] of [['1234.50', 123450], ['0.05', 5], ['1,234', 123400], ['1.234,50', null], ['12,50', null], ['1.234', null]]) { assert.equal(R.toCents(stored), cents, f + ' ' + stored); }
    assert.equal(R.lineCents('1.5', 1000), 1500, f);
    assert.equal(R.lineCents('1,5', 1000), null, f);
  }
});

test('every short text is read by the same rules, and never as two amounts', async () => {
  let texts = [], last = [''];
  for (let n = 0; n < T.sweep.length; n++) { last = last.flatMap((t) => T.sweep.pieces.map((p) => t + p)); texts = texts.concat(last); }
  const first = [[], []];   // what each text was read as in the formats before
  for (const f of FORMATS) {
    const { R } = await business(f, '€'), got = [[0, 0], [0, 0]];
    texts.forEach((t, i) => {
      const qty = R.typedQty(t), read = [R.typedCents(t), qty == null ? null : R.lineCents(qty, 10000)];
      if (f === '1,234.56' && read[0] !== R.toCents(t)) { assert.fail('a business with a decimal point reads as it always did: ' + JSON.stringify(t)); }
      read.forEach((v, k) => {
        got[k][0] += v === null ? 0 : 1;
        got[k][1] = (31 * got[k][1] + (v === null ? 7 : 100000000011 + v)) % 2147483629;
        if (v === null) { return; }
        if (first[k][i] !== undefined && first[k][i] !== v) { assert.fail(JSON.stringify(t) + ' is ' + v + ' in ' + f + ' and ' + first[k][i] + ' in another format'); }
        first[k][i] = v;
      });
    });
    assert.deepEqual({ amounts: got[0], quantities: got[1] }, T.sweep.results[f], f);
  }
});

test('the example a refusal shows can be typed', () => {
  for (const f of FORMATS) {
    const { R, ui, x } = pages[f];
    assert.equal(ui.numberExample(), x.example);
    assert.equal(ui.numberExample(false), x.quantity);
    assert.equal(R.typedCents(x.example), 123450, f);
    assert.equal(R.typedQty(x.quantity), '1.5', f);
  }
});

test('a business with a decimal comma never sees a point beside its own boxes, whatever the page\'s language', async () => {
  const nb = (s) => s.replace(/[\u00a0\u202f]/g, ' ');
  const at = async (locale, l10n, sign = '€') => (await rules({}, { locale, currencySign: sign, l10n })).page.win.ZDZ.ui;
  const de = await at('de-DE', { decimal: ',', thousands: '.' });
  assert.equal(de.money(1234.5), '€1.234,50');
  assert.equal(de.num(12500), '12.500');
  const en = await at('en-US', { decimal: ',', thousands: '.' });   // the site is in English, the business writes 1.234,56
  assert.equal(en.money(1234.5), '€1.234,50');
  assert.equal(en.money(-1234567.891), '-€1.234.567,89');
  assert.equal(en.money(1200, 0), '€1.200');
  assert.equal(en.num(12500), '12.500');
  assert.equal(en.num(0.5, 1), '0,5');
  const space = await at('en-GB', { decimal: ',', thousands: '\u00a0' }, 'kr');
  assert.equal(nb(space.money(1234.5)), 'kr1 234,50');
  // everybody else reads what the browser writes for the language, as before
  const us = await at('en-US', { decimal: '.', thousands: ',' }, '$'), old = await at('en-US', undefined, '$');
  for (const ui of [us, old]) { assert.equal(ui.money(1234.5), '$1,234.50'); assert.equal(ui.num(12500), '12,500'); assert.equal(ui.readNumber('1,234.50'), '1,234.50'); assert.equal(ui.typedNumber('12.50'), '12.50'); }
});

test('what is no text is no amount', () => {
  for (const f of FORMATS) {
    const { R, ui } = pages[f];
    assert.equal(ui.readNumber(null), '');
    assert.equal(ui.readNumber(undefined), '');
    assert.equal(ui.readNumber({}), '');
    assert.equal(ui.readNumber(12.5), '12.5', 'a number is no typed text: its point is a point');
    assert.equal(R.typedCents(null), null);
    assert.equal(R.typedQty(null), null);
  }
  const { ui } = pages['1.234,56'];
  assert.equal(ui.readNumber('12,3456', 4), '12.3456', 'a rate with four places');
  assert.equal(ui.readNumber('12,345', 4), null, 'three digits after the comma are neither thousands nor a rate');
  assert.equal(ui.readNumber('12,345', 4, false), '12.345', 'a measure has no thousands');
  assert.equal(ui.readNumber('12,5', 0), null, 'a whole number has no decimals');
});
