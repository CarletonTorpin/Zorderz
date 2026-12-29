/*
 * The figures the Charts screens write themselves (assets/charts.js, with the theme's kit) on a small stand-in page: the
 * business's currency sign, and its marks where it writes a decimal comma, on the card and in the text handed to the chat.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/mini-dom.mjs';

const RESULT = { columns: ['period', 'group', 'value', 'jobs', 'revenue', 'percent_of_bar'], rows: [['2025', 'Northtown', 12345.5, 12, 12345.5, 80], ['2025', 'Southport', 345.67, 3, 345.67, 20]],
  group_totals: [{ group: 'Northtown', value: 12345.5, jobs: 12, pct: 80 }, { group: 'Southport', value: 345.67, jobs: 3, pct: 20 }], groups: ['Northtown', 'Southport'], periods: ['2025'],
  totals: { value: 12691.17, jobs: 1215, revenue: 12691.17, by_period: { 2025: 12691.17 } }, notes: [], colors: {}, chart_type: 'table', additive: true };

/** The Charts card with one chart on it: what a person reads, and what "Ask chat about this chart" sends. */
async function card(zdzData, kit = true) {
  const answer = (url) => (/\/run$/.test(url) ? { spec: { title: 'Revenue by town, 2025', measure: 'revenue', split: 'area', time_grain: 'none', filters: { job_min: 500 }, chart_type: 'table' }, status: 'chart', result: RESULT, caption: '', meta: {} } : {});
  const p = page({ html: '<div data-zch-widget></div>', globals: { zdzData, zchCharts: { rest: '/charts', nonce: 'n', chatShare: true, appId: 'charts', mode: 'widget' }, fetch: async (url) => ({ json: async () => ({ ok: true, data: answer(url) }) }) } });
  if (kit) { p.run('zorderz/assets/js/zdz-kit.js'); }
  p.run('zorderz-apps/apps/charts/assets/charts.js');
  p.doc.dispatchEvent(new p.win.Event('DOMContentLoaded'));
  await p.after(200);
  const plain = (s) => s.replace(/[\u00a0\u202f]/g, ' ');
  return { seen: plain(p.$('.zch-w-chart').seen), chat: plain(p.win.zdzWidgetContext.charts().text).split('\n').filter((l) => /^(- |Total|Filters)/.test(l)) };
}

test('dollars, as ever', async () => {
  for (const c of [await card({ locale: 'en-US', currencySign: '$', l10n: { decimal: '.', thousands: ',' } }), await card(undefined, false)]) {
    assert.deepEqual(c.chat, ['Filters: job size: jobs $500 or more.', '- Northtown: $12,346 (80%) · 12 jobs', '- Southport: $345.67 (20%) · 3 jobs', 'Total: $12,691 · 1215 jobs']);
    assert.match(c.seen, /Northtown 12 \$12,346 .*Southport 3 \$345\.67 .*Total 1,215 \$12,691/);
  }
});

test('the business\'s own sign, and its marks where it writes a decimal comma', async () => {
  const euro = await card({ locale: 'en-US', currencySign: '€', l10n: { decimal: ',', thousands: '.' } });
  assert.deepEqual(euro.chat, ['Filters: job size: jobs €500 or more.', '- Northtown: €12.346 (80%) · 12 jobs', '- Southport: €345,67 (20%) · 3 jobs', 'Total: €12.691 · 1215 jobs']);
  assert.match(euro.seen, /Northtown 12 €12\.346 .*Southport 3 €345,67 .*Total 1\.215 €12\.691/);
  const pound = await card({ locale: 'en-GB', currencySign: '£', l10n: { decimal: '.', thousands: ',' } });
  assert.equal(pound.chat[1], '- Northtown: £12,346 (80%) · 12 jobs');
  const krone = await card({ locale: 'nb-NO', currencySign: 'kr', l10n: { decimal: ',', thousands: '\u00a0' } });
  assert.equal(krone.chat[1], '- Northtown: kr12 346 (80%) · 12 jobs');
  for (const c of [euro, pound, krone]) { assert.doesNotMatch(c.seen + c.chat.join(), /\$/); }
});

/** The invoice drawn in Charts: a bar of the chart is tapped, then the one job in its list; `card` is what the site answers. */
async function invoice(zdzData, card) {
  const access = { ops: ['drill', 'list_jobs', 'invoice'], money: true, invoices: true };
  const job = { invoice_no: '1001', date: '2025-05-01', amount: 2469, town: 'Northtown', products: ['Desk lamp'], salesperson: '' };
  const answer = (url) => (/\/vocab$/.test(url) ? { access } : /\/run$/.test(url) ? { spec: { title: 'Revenue by town, 2025', measure: 'revenue', split: 'area', time_grain: 'none', filters: {}, chart_type: 'pie' }, status: 'chart', result: { ...RESULT, chart_type: 'pie' }, caption: '', meta: {} }
    : /\/drill$/.test(url) ? { jobs_of: { spec: {}, label: 'Northtown', floor_key: 'a', list_group: null } } : /\/jobs$/.test(url) ? { jobs: [job], total: 1, floor_key: 'b' } : /\/invoice$/.test(url) ? { card } : {});
  const drawn = [];
  const p = page({ html: '<div data-zch-widget></div>', globals: { zdzData, zchCharts: { rest: '/charts', nonce: 'n', appId: 'charts', mode: 'widget' }, fetch: async (url) => ({ json: async () => ({ ok: true, data: answer(url) }) }),
    Chart: class { constructor(ctx, cfg) { drawn.push(cfg); this.destroy = () => {}; } } } });
  const make = p.doc.createElement.bind(p.doc);
  p.doc.createElement = (tag) => Object.assign(make(tag), tag === 'canvas' ? { getContext: () => ({}) } : {});
  p.run('zorderz/assets/js/zdz-kit.js');
  p.run('zorderz-apps/apps/charts/assets/charts.js');
  p.doc.dispatchEvent(new p.win.Event('DOMContentLoaded'));
  await p.after(200);
  drawn.at(-1).options.onClick({}, [{ index: 0 }]);
  await p.after(50);
  p.$('.zch-inv').click();
  await p.after(50);
  return p.$('.zch-paper').seen.replace(/[\u00a0\u202f]/g, ' ');
}
const OWN = { invoice_no: '1001', kind: 'invoice', date: '2025-05-01', floor_key: 'c', money: true, lines: [{ product: 'Desk lamp', rate: 1234.5, qty: 1.5, amount: 1851.75 }], totals: { invoice: 1851.75 } };
const LIVE = { ...OWN, doc: { ok: true, money: true, number: '1001', issued: '2025-05-01', due: '', currency: 'GBP', sign: '', billed_to: ['Example Ltd'], totals: { subtotal: 1851.75, discount: 0, tax: null, total: 1851.75, paid: 0, due: 1851.75 }, lines: [{ name: 'Desk lamp', rate: 1234.5, qty: 1.5, amount: 1851.75 }] } };
const POUNDS = { locale: 'en-GB', currencySign: '£', l10n: { decimal: '.', thousands: ',', currency: 'GBP', minorDigits: 2, dateOrder: 'j' } };

test('an invoice opened from a chart says the business\'s currency', async () => {
  for (const card of [OWN, LIVE]) {
    const seen = await invoice(POUNDS, card);
    assert.match(seen, /Amount Due \(GBP\) £1,851\.75/);
    assert.match(seen, /Desk lamp £1,234\.50 1\.5 £1,851\.75/);
    assert.doesNotMatch(seen, /USD|\$/);
  }
  assert.match(await invoice({ locale: 'en-US', currencySign: '$', l10n: { decimal: '.', thousands: ',', currency: 'USD', minorDigits: 2 } }, OWN), /Amount Due \(USD\) \$1,851\.75.*Desk lamp \$1,234\.50 1\.5 \$1,851\.75/);
});

test('its figures stand the way the business writes them, without cents where its money has none', async () => {
  const euro = await invoice({ locale: 'en-US', currencySign: '€', l10n: { decimal: ',', thousands: '.', currency: 'EUR', minorDigits: 2 } }, OWN);
  assert.match(euro, /Amount Due \(EUR\) €1\.851,75.*Desk lamp €1\.234,50 1,5 €1\.851,75/);
  const yen = await invoice({ locale: 'en-US', currencySign: '¥', l10n: { decimal: '.', thousands: ',', currency: 'JPY', minorDigits: 0 } }, { ...OWN, lines: [{ product: 'Desk lamp', rate: 1500, qty: 2, amount: 3000 }], totals: { invoice: 3000 } });
  assert.match(yen, /Amount Due \(JPY\) ¥3,000 .*Desk lamp ¥1,500 2 ¥3,000/);
  assert.doesNotMatch(yen, /\.00/);
});

test('Charts\' own copy of an invoice adds up, and says what is owed only where the status tells it', async () => {
  const lines = [{ product: 'Desk lamp', rate: 210, qty: 2, amount: 420 }, { product: 'Other', rate: -42, qty: 1, amount: -42 }];
  const dollars = { locale: 'en-US', currencySign: '$', l10n: { decimal: '.', thousands: ',', currency: 'USD', minorDigits: 2 } };
  const seen = (status) => invoice(dollars, { ...OWN, status, lines, totals: { work: 420, invoice: null } });
  assert.match(await seen('sent'), /Amount Due \(USD\) \$378\.00.*-\$42\.00 1 -\$42\.00.*Total 378\.00/, 'the discount is taken off');
  assert.match(await seen('paid'), /Amount Due \(USD\) \$0\.00/);
  assert.match(await seen('autopaid'), /Amount Due \(USD\) \$0\.00/);
  for (const s of ['partial', 'draft', 'void']) { assert.doesNotMatch(await seen(s), /Amount Due/, s); }
});

test('an invoice in another currency than the business\'s says that currency\'s sign', async () => {
  const seen = await invoice(POUNDS, { ...LIVE, doc: { ...LIVE.doc, currency: 'EUR', sign: '€' } });
  assert.match(seen, /Amount Due \(EUR\) €1,851\.75/);
  assert.doesNotMatch(seen, /£/);
});

test('a chart of a business without cents has none, however small the figure', async () => {
  const yen = await card({ locale: 'en-US', currencySign: '¥', l10n: { decimal: '.', thousands: ',', currency: 'JPY', minorDigits: 0 } });
  assert.equal(yen.chat[2], '- Southport: ¥346 (20%) · 3 jobs');
});

test('the page\'s own sentences say what the business calls a postal code', async () => {
  const RATE = { ...RESULT, zipfacts: { status: 'ok', view: 'rate', rate: { words: '1,000 homes' }, zips: {} } };
  const say = async (l10n) => {
    const answer = (url) => (/\/run$/.test(url) ? { spec: { title: 'Rate', measure: 'revenue', split: 'zip', time_grain: 'none', filters: {}, chart_type: 'table' }, status: 'chart', result: RATE, caption: '', meta: {} } : {});
    const p = page({ html: '<div data-zch-widget></div>', globals: { zdzData: { locale: 'en-US', currencySign: '$', l10n }, zchCharts: { rest: '/charts', nonce: 'n', chatShare: true, appId: 'charts', mode: 'widget' }, fetch: async (url) => ({ json: async () => ({ ok: true, data: answer(url) }) }) } });
    p.run('zorderz/assets/js/zdz-kit.js');
    p.run('zorderz-apps/apps/charts/assets/charts.js');
    p.doc.dispatchEvent(new p.win.Event('DOMContentLoaded'));
    await p.after(200);
    return p.win.zdzWidgetContext.charts().text;
  };
  assert.match(await say({ decimal: '.', thousands: ',' }), /The rated ZIPs together: /);
  assert.match(await say({ decimal: '.', thousands: ',', postcodeLabel: 'Postcode', postcodeWord: 'postcode' }), /The rated postcodes together: /);
});

test('before a chart is on the card, there is no Chart type or Details button to press', async () => {
  const start = async (answer) => {
    const p = page({ html: '<div data-zch-widget></div>', globals: { zchCharts: { rest: '/charts', nonce: 'n', appId: 'charts', mode: 'widget' }, fetch: async (url) => ({ json: async () => answer(url) }) } });
    p.run('zorderz-apps/apps/charts/assets/charts.js');
    p.doc.dispatchEvent(new p.win.Event('DOMContentLoaded'));
    await p.after(200);
    return { look: p.$('.zch-w-look'), info: p.$('.zch-w-bar').children.find((b) => b.getAttribute && b.getAttribute('aria-label') === 'Details'), chart: p.$('.zch-w-chart').seen };
  };
  const none = await start(() => ({ ok: false, error: { code: 'local', local: true, message: 'Charts is in local mode.' } }));
  assert.equal(none.look.hidden, true, none.chart);
  assert.equal(none.info.hidden, true);
  const drawn = await start((url) => ({ ok: true, data: /\/run$/.test(url) ? { spec: { title: 'Revenue by town, 2025', measure: 'revenue', split: 'area', time_grain: 'none', filters: {}, chart_type: 'table' }, status: 'chart', result: RESULT, caption: '', meta: { date: '2025-12-31' } } : {} }));
  assert.equal(drawn.look.hidden, false, drawn.chart);
  assert.ok(drawn.look.children.length > 0, 'with its picture');
});
