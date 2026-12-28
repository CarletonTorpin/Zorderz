/*
 * The Charts card of an account in Privacy View (zorderz-apps/apps/charts/assets/charts-agg.js):
 *
 *   - it sends four requests and nothing else, each with only its own fields, through the platform's kit;
 *   - a figure, a list or a table is drawn from the reply as text, in the business's own money, numbers and dates;
 *   - a group too small to show reads "fewer than 5" and its figure is nowhere, whatever a reply holds;
 *   - every refusal reads as the sentence the site gave, and the card is always ready for the next request;
 *   - nothing on it searches, opens, exports or keeps anything.
 *
 * Invented towns, products and figures.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { card, source } from './support/charts-dom.mjs';

const REFUSAL = 'Not available at this access level';
const LISTS = {
  status: 'ok', min_customers: 5, ask: true,
  measures: [{ key: 'jobs', label: 'Jobs' }, { key: 'customers', label: 'Distinct customers' }, { key: 'revenue', label: 'Revenue' }],
  splits: [{ key: 'none', label: 'No grouping' }, { key: 'area', label: 'Town' }], grains: [{ key: 'none', label: 'No time split' }, { key: 'year', label: 'By year' }],
  filters: { areas: ['Northtown', 'Springfield'], products: ['Benches', 'Garden lamps'], job_sizes: [1000, 100000] }, years: [2023, 2025], meta: { date: '2025-12-31' },
};
const answer = (more = {}) => ({
  status: 'ok', kind: 'chart', title: 'Jobs by town, 2025', chips: [{ kind: 'measure', label: 'Jobs' }, { kind: 'when', label: '2025' }], read_as: ['Measure: Jobs', 'Dates: 2025'],
  measure: { key: 'jobs', label: 'Jobs' }, split: { key: 'area', label: 'Town' }, grain: { key: 'none', label: 'No time split' }, spec: {}, min_customers: 5, meta: { date: '2025-12-31' },
  caption: 'Largest: Northtown, 40.', notes: ['A group with fewer than 5 customers is never listed here and is in no total.'], periods: ['2025'], groups: ['Northtown', 'Springfield'],
  rows: [['2025', 'Northtown', 40, false], ['2025', 'Springfield', 1025, false]], total: { value: 1065 }, ...more,
});
/** A site whose lists are LISTS (or changed) and whose answers are `d`. */
const site = (d, lists = {}) => (action) => (action === 'zch_pv_health' ? { status: 'ok', ask: true, money: true } : action === 'zch_pv_vocab' ? { ...LISTS, ...lists } : typeof d === 'function' ? d(action) : d);
const failed = (message, status = 403) => Object.assign(new Error('the kit\'s own words'), { status, body: JSON.stringify({ success: false, data: message ? { code: 'x', message } : null }) });

test('it opens with two requests and says at once what it never shows', async () => {
  const c = await card(site(answer()));
  assert.deepEqual(c.sent.map((s) => s.fields.action), ['zch_pv_health', 'zch_pv_vocab']);
  assert.ok(c.sent.every((s) => s.url === '/wp-admin/admin-ajax.php' && s.names.join() === 'action,nonce' && s.fields.nonce === 'a-nonce' && s.opts.ajaxAuth === true && s.opts.timeout === 45000));
  assert.deepEqual(c.options('measure'), ['Jobs', 'Distinct customers', 'Revenue']);
  assert.deepEqual(c.options('period'), ['All years', 'This year', 'Year to date', 'Last 12 months', '2025', '2024', '2023']);
  assert.deepEqual(c.options('town'), ['Any town', 'Northtown', 'Springfield']);
  assert.deepEqual(c.options('size'), ['Any size', '$1,000 or more', '$100,000 or more']);
  assert.match(c.text('.zcha-answer'), /A group of fewer than 5 customers never has a figure here\./);
  assert.match(c.one('.zcha-input').getAttribute('placeholder'), /in 2025\?$/);
  assert.deepEqual(c.texts('button'), ['Ask', 'Show']);
});

test('a question is one line, and the only field sent with it', async () => {
  const c = await card(site(answer()));
  await c.ask('  Jobs   by town\n in 2025? ');
  assert.deepEqual([c.sent[2].fields.action, c.sent[2].fields.question, c.sent[2].names.join()], ['zch_pv_ask', 'Jobs by town in 2025?', 'action,nonce,question']);
  await c.ask('   ');
  assert.equal(c.sent.length, 3, 'an empty question sends nothing');
  assert.equal(c.page.activeElement, c.one('.zcha-input'));
});

test('the pickers write a spec of what they say and nothing more', async () => {
  const c = await card(site(answer()));
  await c.show();
  assert.equal(c.sent[2].fields.spec, '{"measure":"jobs"}');
  for (const [k, v] of Object.entries({ measure: 'revenue', period: '2025', grain: 'year', split: 'area', town: 'Northtown', product: 'Garden lamps', paid: 'paid', size: '1000' })) { c.pick(k, v); }
  await c.show();
  assert.deepEqual(JSON.parse(c.sent[3].fields.spec), { measure: 'revenue', periods: ['2025'], grain: 'year', split: 'area', filters: { areas: ['Northtown'], products: ['Garden lamps'], payment: 'paid', job_min: 1000 } });
  assert.equal(c.sent[3].names.join(), 'action,nonce,spec');
});

test('a list of groups: each with its figure and a bar, the total, the note and how it was read', async () => {
  const c = await card(site(answer()));
  await c.show();
  assert.equal(c.text('.zcha-title'), 'Jobs by town, 2025');
  assert.deepEqual(c.texts('.zcha-chip'), ['Jobs', '2025']);
  assert.deepEqual(c.one('thead').all('th').map((n) => n.textContent), ['Town', 'Jobs', '']);
  assert.deepEqual(c.one('tbody').children.map((tr) => tr.children.map((n) => n.textContent)), [['Northtown', '40', ''], ['Springfield', '1,025', '']]);
  assert.deepEqual(c.root.all('.zcha-bar').map((b) => b.style.width), ['4%', '100%']);
  assert.equal(c.text('.zcha-total'), 'Total of the groups shown: 1,065');
  assert.equal(c.text('.zcha-read'), 'Read as: Measure: Jobs \u00b7 Dates: 2025');
  assert.equal(c.text('.zcha-foot'), 'Data through 31/12/2025. A group of fewer than 5 customers never has a figure here.');
  assert.ok(c.texts('.zcha-note')[0].includes('never listed'));
});

test('one figure, and what else is known of the same group', async () => {
  const one = answer({ measure: { key: 'revenue', label: 'Revenue' }, split: { key: 'none', label: 'No grouping' }, groups: ['All jobs'], rows: [['2025', 'All jobs', 8695.5, false]], total: { value: 8695.5, jobs: 1, customers: 31 }, caption: '' });
  const c = await card(site(one), { locale: 'en-GB', sign: '\u00a3' });
  await c.show();
  assert.equal(c.text('.zcha-figure'), '\u00a38,695.50', 'in the business\'s own money');
  assert.equal(c.text('.zcha-unit'), 'Revenue');
  assert.equal(c.text('.zcha-also'), 'The same group: 1 job \u00b7 31 customers');
  assert.equal(c.one('table'), null);
  assert.equal(c.one('.zcha-total'), null);
  assert.deepEqual(c.options('size'), ['Any size', '\u00a31,000 or more', '\u00a3100,000 or more']);
});

test('groups by a few periods make one table in an area of its own; a place with no row reads as a small group', async () => {
  const c = await card(site(answer({ periods: ['2024', '2025'], rows: [['2024', 'Northtown', 40, false], ['2025', 'Northtown', 44, false], ['2025', 'Springfield', 25, false]], total: null })));
  await c.show();
  assert.deepEqual(c.one('.zcha-cross').all('tr').map((tr) => tr.children.map((n) => n.textContent)), [['Town', '2024', '2025'], ['Northtown', '40', '44'], ['Springfield', 'fewer than 5', '25']]);
  const area = c.one('.zcha-scroll');
  assert.deepEqual([area.getAttribute('tabindex'), area.getAttribute('role'), area.getAttribute('aria-label')], ['0', 'region', 'Town by period, a table that scrolls sideways']);
  assert.equal(c.one('.zcha-total'), null, 'no total: none is made up');
});

test('many periods, or two groups under one name, make a short table for each period', async () => {
  const periods = ['2019', '2020', '2021', '2022', '2023', '2024', '2025'];
  const wide = await card(site(answer({ periods, rows: periods.flatMap((p) => [[p, 'Northtown', 9, false], [p, 'Springfield', 8, false]]), total: null })));
  await wide.show();
  assert.deepEqual(wide.texts('.zcha-period'), periods);
  assert.equal(wide.one('.zcha-cross'), null);
  const twice = await card(site(answer({ periods: ['2024', '2025'], rows: [['2024', '[name]', 9, false], ['2024', '[name]', 7, false], ['2025', '[name]', 8, false]], groups: ['[name]', 'Northtown'], total: null })));
  await twice.show();
  assert.equal(twice.one('.zcha-cross'), null);
  assert.deepEqual(twice.texts('.zcha-num').filter((t) => /^\d/.test(t)), ['9', '7', '8'], 'neither of the two is lost');
  const time = await card(site(answer({ periods: ['2024', '2025'], groups: ['All jobs'], rows: [['2024', 'All jobs', 9, false], ['2025', 'All jobs', 8, false]], total: { value: 8.5 }, measure: { key: 'avg_job', label: 'Average job' } })));
  await time.show();
  assert.deepEqual(time.one('thead').all('th').map((n) => n.textContent), ['Period', 'Average job', '']);
  assert.equal(time.text('.zcha-total'), 'Average job across the groups shown: $8.50', 'and it is not called a total');
});

test('a small group never has a figure on the card, whatever a reply holds', async () => {
  const c = await card(site(answer({ rows: [['2025', 'Northtown', 40, false], ['2025', 'Springfield', 4242, true]], min_customers: 2 })));
  await c.show();
  assert.ok(!c.root.textContent.includes('4242') && !c.root.textContent.includes('4,242'));
  assert.ok(c.root.textContent.includes('fewer than 5') && !/fewer than [0-4]\b/.test(c.root.textContent), 'nor a least group below five');
  const small = await card(site(answer({ status: 'small', rows: undefined, min_customers: 8 })));
  await small.show();
  assert.equal(small.text('.zcha-figure'), 'fewer than 8');
  assert.equal(small.text('.zcha-note'), 'No group of 8 or more customers here, so there is no figure to show.');
  assert.equal(small.one('table'), null);
  const none = await card(site(answer({ rows: [] })));
  await none.show();
  assert.equal(none.text('.zcha-figure'), 'fewer than 5', 'a table with no row reads the same');
});

test('every refusal reads as the sentence the site gave', async () => {
  for (const [reply, says] of [
    [{ status: 'not_available', message: REFUSAL }, REFUSAL], [{ status: 'unavailable', message: 'Charts hub unavailable.' }, 'Charts hub unavailable.'], [{ status: 'something_new' }, REFUSAL],
    [failed(REFUSAL), REFUSAL], [failed('Too many requests. Wait a minute and try again.', 429), 'Too many requests. Wait a minute and try again.'], [failed(''), 'the kit\'s own words'],
    [null, 'Charts did not answer. Try again.'], ['words', 'Charts did not answer. Try again.'], [answer({ measure: null }), 'Charts did not answer. Try again.'], [answer({ rows: 'x' }), 'Charts did not answer. Try again.'],
  ]) {
    const c = await card(site(() => reply));
    await c.show();
    assert.equal(c.text('.zcha-answer'), says);
    assert.ok(c.root.all('button, input, select').every((n) => !n.disabled), 'and the card is ready for the next request');
  }
});

test('closed at the start: the sentence, and one way to try again', async () => {
  let asleep = true;
  const c = await card((action) => (action === 'zch_pv_health' && asleep ? { status: 'unavailable', message: 'Charts hub unavailable.' } : site(answer())(action)));
  assert.equal(c.text('.zcha-msg'), 'Charts hub unavailable.');
  assert.deepEqual([c.sent.length, c.one('form'), c.texts('button').join()], [1, null, 'Try again']);
  asleep = false;
  c.one('.zcha-again').fire('click');
  await c.settle();
  assert.deepEqual(c.sent.map((s) => s.fields.action), ['zch_pv_health', 'zch_pv_health', 'zch_pv_vocab']);
  assert.deepEqual(c.texts('button'), ['Ask', 'Show']);
  const lists = await card(site(answer(), { measures: [] }));
  assert.equal(lists.text('.zcha-msg'), REFUSAL, 'lists with nothing to count');
  const kit = await card(site(answer()), { kit: null });
  assert.deepEqual([kit.sent.length, kit.text('.zcha-msg')], [0, 'Charts needs the current version of Zorderz. Reload the app.']);
  const config = await card(site(answer()), { config: { ajaxUrl: '/x' } });
  assert.deepEqual([config.sent.length, config.text('.zcha-msg')], [0, REFUSAL]);
});

test('one request at a time', async () => {
  const c = await card(site(answer()));
  const form = c.one('.zcha-build');
  form.fire('submit'); form.fire('submit'); c.one('.zcha-ask').fire('submit');
  assert.ok(c.root.all('button, input, select').every((n) => n.disabled), 'every control is off while it works');
  assert.equal(c.root.getAttribute('aria-busy'), 'true');
  assert.equal(c.text('.zcha-answer'), 'Working\u2026');
  await c.settle();
  assert.equal(c.sent.filter((s) => s.fields.action === 'zch_pv_run').length, 1);
  assert.ok(c.root.all('button, input, select').every((n) => !n.disabled) && c.root.getAttribute('aria-busy') === null);
  assert.equal(c.page.activeElement, c.one('.zcha-show'), 'and the keyboard is where it was');
  c.redraw();
  await c.settle();
  assert.equal(c.root.all('.zcha-build').length, 1, 'the dashboard drawing its widgets again does not start it twice');
  assert.equal(c.sent.length, 3);
});

test('without the ask, or without dollars, the card offers neither', async () => {
  const c = await card(site(answer(), { ask: false, measures: LISTS.measures.slice(0, 2), filters: { areas: [], products: [], job_sizes: [] }, years: [] }));
  assert.equal(c.one('.zcha-ask'), null);
  assert.deepEqual(c.options('measure'), ['Jobs', 'Distinct customers']);
  assert.ok(!c.root.all('select').some((s) => s.getAttribute('name') === 'zcha_size'));
  assert.deepEqual(c.options('period'), ['All years', 'This year', 'Year to date', 'Last 12 months']);
});

test('markup in a reply is written as text', async () => {
  const evil = '<img src=x onerror=alert(1)>';
  const c = await card(site(answer({ title: evil, caption: evil, notes: [evil], read_as: [evil], chips: [{ label: evil }, null, {}], groups: [evil, 'Springfield'], rows: [['2025', evil, 40, false], ['2025', 'Springfield', 25, false], 'x'] })));
  await c.show();                                            // the page throws if anything is written as HTML
  assert.equal(c.root.all('img').length, 0);
  assert.equal(c.text('.zcha-title'), evil);
  assert.equal(c.one('tbody').children.length, 2);
});

test('the script names four requests, keeps nothing and opens nothing', () => {
  assert.deepEqual([...new Set(source.match(/'zch_[a-z_]+'/g))].sort(), ["'zch_pv_ask'", "'zch_pv_health'", "'zch_pv_run'", "'zch_pv_vocab'"]);
  assert.doesNotMatch(source, /\b(search|export|drill|save[ds]?|pin(ned)?|download|share[ds]?|invoice|innerHTML|insertAdjacentHTML|document\.write|eval|localStorage|sessionStorage|indexedDB|cookie|window\.open|location\.)\b/i);
  assert.doesNotMatch(source, /XMLHttpRequest|(^|[^.\w])fetch\s*\(|sendBeacon/);
});
