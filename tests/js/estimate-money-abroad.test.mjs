/*
 * Amounts on the pages that stand without the theme's kit (Estimates' import console, Stock's dashboard in the site's admin
 * pages): written with the business's own sign and marks, as the server sent them.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';

const read = (f) => fs.readFileSync(new URL('../../' + f, import.meta.url), 'utf8');
/** One function of a page script, by its name, as it stands. */
const pick = (src, name) => {
  const a = src.indexOf('function ' + name + '(');
  assert.notEqual(a, -1, name);
  for (let k = src.indexOf('{', a), d = 0; ; k++) {
    if (src[k] === '{') { d++; }
    if (src[k] === '}' && --d === 0) { return src.slice(a, k + 1); }
  }
};
const MARKS = {
  GBP: { sign: '£', point: '.', group: ',', places: 2 },
  EUR: { sign: '€', point: ',', group: '.', places: 2 },
  JPY: { sign: '¥', point: '.', group: ',', places: 0 },
};
const stock = read('zorderz-apps/apps/stock/assets/js/dashboard.js'), console_ = read('zorderz-apps/apps/estimate/assets/js/import.js');
const inStock = (money, ZDZ) => new Function('window', 'DATA', pick(stock, 'money') + '; return money;')({ ZDZ }, { money });
const inConsole = (money) => new Function('cfg', pick(console_, 'num') + pick(console_, 'money') + '; return money;')({ money });

test('a supplier order\'s total and the stock\'s value are in the business\'s money', () => {
  assert.equal(inStock(MARKS.GBP)('1234.5'), '£1,234.50');
  assert.equal(inStock(MARKS.EUR)(1234567.891), '€1.234.567,89');
  assert.equal(inStock(MARKS.JPY)(125000), '¥125,000');
  assert.equal(inStock(null)(-12.5), '-$12.50');
  assert.equal(inStock(null, { ui: { money: (n) => 'kit ' + n } })('3'), 'kit 3', 'the kit, where the page has it');
  assert.doesNotMatch(stock.slice(stock.indexOf('function renderOrders')), /\$'/, 'no sign is written by hand');
});

test('the import console writes totals in the business\'s money', () => {
  assert.equal(inConsole(MARKS.GBP)(2469), '£2,469.00');
  assert.equal(inConsole(MARKS.EUR)(-2469.5), '−€2.469,50');
  assert.equal(inConsole(MARKS.JPY)(999.6), '¥1,000');
  assert.equal(inConsole(undefined)(1000000), '$1,000,000.00');
});
