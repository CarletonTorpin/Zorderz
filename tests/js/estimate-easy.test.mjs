/*
 * New estimate for one person (assets/js/easy.js with new.js, sheet.js, dashboard.js, and the setup's zdz-setup.js) on a small
 * stand-in page: a line asks for what it lacks where it stands, one press saves and goes on to sending, what they do most and
 * whom they wrote to is a tap away, and an estimate goes out by text from their own phone, noted only once they say it went.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, read } from './support/mini-dom.mjs';

const APP = 'zorderz-apps/apps/estimate/assets/js/';
const TEXT = Object.fromEntries([...read('zorderz/inc/class-zdz-setup.php').matchAll(/^\t{3}'(\w+)'\s*=> __\( '((?:[^'\\]|\\.)*)', 'zorderz' \)/gm)].map((m) => [m[1], m[2].replace(/\\'/g, "'")]));
const PANEL = '<div id="zest-widget"><div class="zest-w-tabs"><button class="zest-w-tab is-active" data-tab="new">New estimate</button></div><div class="zest-w-panel is-active" data-panel="new"><div id="zest-cards" hidden></div><div id="zest-asks"></div>'
  + '<div id="zest-box"><div id="zest-pick"></div><textarea id="zest-input"></textarea><div id="zest-usual" hidden></div><div id="zest-shots" hidden></div><label class="zest-upload"><input type="file" id="zest-file"><span>Photos</span></label>'
  + '<input type="text" id="zest-number"><div id="zest-named"></div><button id="zest-parse">Read it</button><button id="zest-more" hidden>x</button><div id="zest-status" hidden><span id="zest-status-text"></span></div></div><div id="zest-preview" hidden></div></div></div>';
const ok = (data) => ({ success: true, data });
const no = (data) => ({ success: false, data });
const copy = (v) => JSON.parse(JSON.stringify(v));
const WHO = { name: '', email: '', phone: '', street: '', city: '', state: '', zip: '' };
const readAs = (items, more = {}) => ok({ job: 9, estimate: { customer: { ...WHO, ...(more.who || {}) }, line_items: items, notes: '', reference: '' }, warnings: [], rejected: more.left || [], ...(more.tax ? { tax_typed: more.tax } : {}), ...(more.deposit ? { deposit_typed: more.deposit } : {}) });
const LINE = (description, unit_price, more = {}) => ({ description, item_id: '', quantity: 1, unit_price, own_price: true, ...more });
const MAY = { approve: true, send: true, accept: true, person: true };
const sheetOf = (state = {}, more = {}) => ok({ token: 't', base: 'b', rights: {}, lines: [], head: { customer: '', total: 200, billing: false }, words: {}, paper: { number: 'EST-0001', to: [] }, customer: { print: 'p', boxes: { ...WHO } },
  state: { word: 'Not sent', approved: 'no', approved_by: '', approved_on: '', sent_on: '', accepted: '', email: '', needs_email: true, needs_price: false, own_mail: true, by_text: true, tel: '', alone: true, fp: 'f', may: MAY, ...state }, ...more });

/** answers: as in estimate-new.test.mjs. rest: what the setup's own calls answer, by their path. */
function open(answers = {}, { cfg = {}, setup = {}, rest = {}, globals = {}, tab = {} } = {}) {   // tab: what this tab of the browser still knows
  const sent = [], told = [], said = [], store = {};
  const keep = (s) => ({ getItem: (k) => (k in s ? s[k] : null), setItem: (k, v) => { s[k] = String(v); }, removeItem: (k) => { delete s[k]; } });
  const p = page({ globals: {
    zdzData: { locale: 'en-US', currencySign: '$', l10n: { decimal: '.', thousands: ',' }, nonce: 'n', apiUrl: '/wp-json/zorderz/v1/', setup: { url: '/setup', named: true, pays: true, left: 2, empty: ['logo', 'address'], parts: {}, text: TEXT, ...setup } },
    zestWidget: { ajaxurl: '/ajax', nonce: 'n', me: 5, reader: '', billing: '', solo: 1, likeFor: 'Like this: new latch $45', ...cfg }, localStorage: keep(store), sessionStorage: keep(tab), showToast: (t) => said.push(t), ...globals,
    fetch: async (url, o) => {
      if (String(url).startsWith('/setup')) {
        const path = String(url).slice(6), body = o.body ? JSON.parse(o.body) : null, a = rest[path] || { success: true, steps: [], left: 1, empty: ['address'], kept: 1 };
        told.push([path, body]);
        return { ok: !a.code, status: a.code ? 409 : 200, headers: { get: () => 'application/json' }, text: async () => JSON.stringify(a), json: async () => a };
      }
      const f = Object.fromEntries(o.body);
      sent.push(f);
      let a = f.action in answers ? answers[f.action] : { zest_readings: ok({ readings: [] }), zest_waiting: ok({ estimates: [] }), zest_usual: ok({ lines: [] }), zest_people: ok({ people: [] }), zest_line_edits_load: sheetOf(), zest_deposit_check: ok({ findings: [] }), zest_lines_again: (x) => ok({ line_items: JSON.parse(x.estimate).line_items, warnings: [], tax: null }) }[f.action];
      if (Array.isArray(a)) { a = a.length > 1 ? a.shift() : a[0]; }
      if (typeof a === 'function') { a = await a(f); }
      const got = copy(a || ok({}));
      return { ok: true, status: 200, text: async () => JSON.stringify(got), json: async () => got };
    } } });
  p.doc.body.innerHTML = PANEL;
  p.run('zorderz/assets/js/zdz-kit.js').run('zorderz/assets/js/zdz-setup.js').run(APP + 'widget.js').run(APP + 'sheet.js').run(APP + 'dashboard.js');
  for (const f of ['reading', 'change', 'many', 'easy', 'new']) { p.run(APP + f + '.js'); }
  const words = (n) => (n ? n.textContent.replace(/\u00a0/g, ' ') : ''), at = (id) => p.doc.getElementById(id);
  const buttons = (t) => p.$$('button').filter((b) => words(b) === t || words(b).startsWith(t + '$'));
  const ui = { p, sent, told, said, store, tab, at, words, buttons, of: (a) => sent.filter((f) => f.action === a), who: (k) => p.$('[data-who="' + k + '"]'), ask: (i, what) => p.$('[data-ask="' + i + ':' + what + '"]'),
    type: (box, v) => { box.value = v; box.dispatchEvent(new p.win.Event('input', { bubbles: true })); }, left: (box) => box.dispatchEvent(new p.win.Event('change', { bubbles: true })),
    press: async (t) => { const b = buttons(t).pop(); assert.ok(b, 'a button "' + t + '" in: ' + words(p.doc.body)); assert.ok(!b.disabled, t + ' can be pressed'); b.click(); await p.after(30); },
    read: async (t) => { ui.type(at('zest-input'), t); at('zest-parse').click(); await p.after(20); }, review: () => words(at('zest-preview')), sheet: () => words(p.$('.zest-sheet')) };
  return ui;
}
async function reviewed(read_, answers = {}, more) {
  const ui = open({ zest_parse: read_, ...answers }, more);
  await ui.p.after(10);
  await ui.read('x');
  return ui;
}

/* ---- one line, one price, one press */

test('a line without a price asks for it where it stands, the total follows the keys, and nothing is saved before it is there', async () => {
  const ui = await reviewed(readAs([LINE('Fix the gate', 0)]), { zest_create: ok({ number: 'EST-0001', row_id: 3 }) });
  const box = ui.ask(0, 'price');
  assert.ok(box, 'the box is there');
  assert.equal(ui.ask(0, 'words'), null, 'its words are not asked for');
  await ui.press('Save and send it');
  assert.match(ui.review(), /Type what it costs first\./);
  assert.equal(ui.of('zest_create').length, 0);
  ui.type(box, '75');
  assert.doesNotMatch(ui.review(), /Type what it costs first/, 'it is there now');
  assert.equal(ui.words(ui.p.$('.zest-totals')), 'Total $75.00');
  assert.ok(box.isConnected, 'nothing is drawn over the box they are in');
  ui.left(box);
  await ui.p.after(20);
  await ui.press('Save and send it');
  const est = JSON.parse(ui.of('zest_create')[0].estimate);
  assert.deepEqual(est.line_items.map((l) => [l.description, l.unit_price, 'own_price' in l, 'maybe_name' in l]), [['Fix the gate', 75, false, false]]);
  assert.deepEqual(ui.told.filter((t) => t[0] === '/prices').map((t) => t[1]), [{ list: [{ name: 'Fix the gate', price: 75 }] }], 'and the price is known from here on');
});

test('"Save without that line" is gone once the line has its price, or is included', async () => {
  const ui = await reviewed(readAs([LINE('Fix the gate', 200), LINE('Paint the door', 0), LINE('Haul away', 0)]), { zest_create: ok({ number: 'EST-0001', row_id: 3 }) });
  await ui.press('Save and send it');
  assert.equal(ui.buttons('Save without that line').length, 1);
  ui.type(ui.ask(1, 'price'), '90');
  assert.equal(ui.buttons('Save without that line').length, 1, 'one still waits');
  ui.left(ui.ask(1, 'price'));
  await ui.p.after(200);
  await ui.press('It is included');
  assert.equal(ui.buttons('Save without that line').length, 0);
  assert.doesNotMatch(ui.review(), /Type what it costs first/);
  await ui.press('Save for later');
  assert.deepEqual(JSON.parse(ui.of('zest_create')[0].estimate).line_items.map((l) => [l.description, l.unit_price]), [['Fix the gate', 200], ['Paint the door', 90], ['Haul away', 0]]);
});

test('a line that is in the price of the others is said to be, and then nothing is asked', async () => {
  const ui = await reviewed(readAs([LINE('Fix fence', 200), LINE('Haul away', 0)]), { zest_create: ok({ number: 'EST-0001', row_id: 3 }) });
  await ui.press('It is included');
  assert.equal(ui.ask(1, 'price'), null);
  await ui.press('Save for later');
  assert.deepEqual(JSON.parse(ui.of('zest_create')[0].estimate).line_items.map((l) => [l.description, l.sub_description, l.unit_price, l.included]), [['Fix fence', undefined, 200, undefined], ['Haul away', 'Included', 0, true]]);
  const one = await reviewed(readAs([LINE('Haul away', 0)]));
  assert.equal(one.buttons('It is included').length, 0, 'in the price of what?');
});

test('a price by the hour asks how many hours, where nobody said so, and "Just one" is an answer', async () => {
  const ui = await reviewed(readAs([LINE('Labor (per hour)', 60, { how_many: 'hours' }), LINE('Sand the floor (per sq ft)', 3, { how_many: 'square feet' }), LINE('Parts', 40)]), { zest_create: ok({ number: 'EST-0001', row_id: 3 }) });
  const hours = ui.ask(0, 'many');
  assert.match(ui.words(ui.at('zest-preview')), /How many hours\?/);
  assert.match(ui.words(ui.at('zest-preview')), /How many square feet\?/);
  assert.equal(ui.ask(0, 'price'), null, 'its price is known');
  assert.equal(ui.ask(2, 'many'), null, 'nobody asks how many parts');
  await ui.press('Save and send it');
  assert.match(ui.review(), /Type how many first\./);
  assert.equal(ui.buttons('Save without that line').length, 0, 'it has its price');
  assert.equal(ui.of('zest_create').length, 0);
  ui.type(hours, '2.5');
  assert.equal(ui.words(ui.p.$('.zest-totals')), 'Total $193.00');
  assert.equal(ui.words(ui.p.$('#zest-preview .zest-line-price')), '$150.00', 'the line counts along');
  assert.ok(hours.isConnected, 'nothing is drawn over the box they are in');
  ui.type(hours, '');
  assert.equal(ui.words(ui.p.$('.zest-totals')), 'Total $103.00');
  await ui.press('Save for later');
  assert.equal(ui.of('zest_create').length, 0, 'an empty box is no answer');
  ui.type(ui.ask(0, 'many'), '3');
  ui.left(ui.ask(0, 'many'));
  await ui.p.after(200);
  await ui.press('Just one');
  assert.equal(ui.ask(1, 'many'), null);
  await ui.press('Save for later');
  assert.deepEqual(JSON.parse(ui.of('zest_create')[0].estimate).line_items.map((l) => [l.description, l.quantity, l.unit_price, 'how_many' in l]), [['Labor (per hour)', 3, 60, false], ['Sand the floor (per sq ft)', 1, 3, false], ['Parts', 1, 40, false]]);
});

test('hours without a price ask what one hour costs, and the line counts along', async () => {
  const ui = await reviewed(readAs([LINE('Labor (per hour)', 0, { quantity: 3 }), LINE('Labor (per day)', 0), LINE('Shelves', 0, { quantity: 2 }), LINE('Hang a door', 0)]));
  for (const q of [/What does one hour cost\?/, /What does one day cost\?/, /What does one cost\?/, /What does it cost\?/]) { assert.match(ui.words(ui.at('zest-preview')), q); }
  ui.type(ui.ask(0, 'price'), '65');
  assert.deepEqual(ui.p.$$('#zest-preview .zest-line-price').slice(0, 2).map((x) => ui.words(x.firstChild)), ['$195.00', '\u2013']);
  assert.ok(ui.ask(0, 'price').isConnected);
});

test('a small number at the end is the price with one tap, or when it is typed once more, and no part of the words then', async () => {
  const ui = await reviewed(readAs([LINE('New bulb 8', 0), LINE('Room 12', 0)]), { zest_create: ok({ number: 'EST-0001', row_id: 3 }) });
  await ui.press('It is $8.00');
  ui.type(ui.ask(1, 'price'), '40');
  ui.left(ui.ask(1, 'price'));
  await ui.press('Save for later');
  assert.deepEqual(JSON.parse(ui.of('zest_create')[0].estimate).line_items.map((l) => [l.description, l.unit_price]), [['New bulb', 8], ['Room 12', 40]], 'the number of a room stays');
  const typed = await reviewed(readAs([LINE('New bulb 8', 0)]), { zest_create: ok({ number: 'EST-0001', row_id: 3 }) });
  ui.type(typed.ask(0, 'price'), '8');
  typed.ask(0, 'price').dispatchEvent(new typed.p.win.Event('change', { bubbles: true }));
  await typed.press('Save for later');
  assert.deepEqual(JSON.parse(typed.of('zest_create')[0].estimate).line_items.map((l) => [l.description, l.unit_price]), [['New bulb', 8]]);
  assert.equal((await reviewed(readAs([LINE('Fix the gate', 0)]))).buttons('It is').length, 0);
});

test('a name and nothing else becomes the customer with one press, and the work is asked for', async () => {
  const ui = await reviewed(readAs([LINE('Mike', 0, { maybe_name: true })]));
  await ui.press('Mike is the customer');
  assert.equal(ui.who('name').value, 'Mike');
  assert.deepEqual([ui.ask(0, 'words').value, ui.ask(0, 'price').value], ['', '']);
  ui.type(ui.ask(0, 'words'), 'Fix the fence');
  ui.type(ui.ask(0, 'price'), '$1,200');
  assert.equal(ui.words(ui.p.$('.zest-totals')), 'Total $1,200.00');
});

test('a word that was left out can be the customer', async () => {
  const ui = await reviewed(readAs([LINE('Fix fence', 200)], { left: [{ text: 'riley reed', reason: 'Is this the customer, or work without a price?', maybe_name: true }] }));
  await ui.press('It is the customer');
  assert.equal(ui.who('name').value, 'Riley Reed');
  assert.doesNotMatch(ui.review(), /Not on this estimate/);
});

test('a team sees none of it', async () => {
  const ui = await reviewed(readAs([LINE('Fix the gate', 0)]), {}, { cfg: { solo: '' } });
  assert.equal(ui.ask(0, 'price'), null);
  assert.ok(ui.buttons('Save the estimate').length && ! ui.buttons('Save and send it').length);
  assert.equal(ui.of('zest_usual').length + ui.of('zest_people').length, 0);
});

test('what a customer wrote is not kept as a price of the business', async () => {
  const ui = await reviewed(readAs([LINE('Back door screen is torn', 90, { said: true })]), { zest_create: ok({ number: 'EST-0001', row_id: 3 }) });
  assert.ok(ui.p.$('.zest-keep-prices').hidden);
  await ui.press('Save for later');
  assert.equal(ui.told.length, 0);
  assert.equal(ui.of('zest_create').length, 1);
});

test('a price of the list that was changed is the usual one only when they say so', async () => {
  const items = [{ description: 'TV mount', item_id: 'tv-mount', quantity: 1, unit_price: 160, own_price: true }];
  for (const yes of [false, true]) {
    const ui = await reviewed(readAs(items), { zest_create: ok({ number: 'EST-0001', row_id: 3 }) });
    const row = ui.p.$('.zest-usual-price'), tick = row.querySelector('input');
    assert.equal(ui.words(row), 'This is my price from now on: TV mount $160.00');
    assert.ok(! row.hidden && ! tick.checked);
    if (yes) { tick.checked = true; tick.dispatchEvent(new ui.p.win.Event('change', { bubbles: true })); }
    await ui.press('Save for later');
    assert.deepEqual(ui.told.map((t) => t[1]), yes ? [{ list: [], usual: [{ id: 'tv-mount', name: 'TV mount', price: 160 }] }] : []);
  }
});

test('a tax that was typed is put on every estimate with one press', async () => {
  const taxed = (f) => ok({ line_items: JSON.parse(f.estimate).line_items, warnings: [], tax: { rows: [{ label: 'Sales tax 8% on $200.00', amount: 16 }], total: 216 } });
  const ui = await reviewed(readAs([LINE('Fix fence', 200)], { tax: { name: 'Sales tax', percent: 8 } }), { zest_lines_again: taxed }, { rest: { '/tax': { success: true, tax: {} } } });
  assert.match(ui.review(), /Sales tax \(8%\) is not on it yet\./);
  await ui.press('Put it on my estimates');
  assert.deepEqual(ui.told, [['/tax', { name: 'Sales tax', percent: 8 }]]);
  assert.match(ui.review(), /Total \$216\.00/);
  assert.doesNotMatch(ui.review(), /not on it yet/);
});

test('"plus tax", and nobody said how much: it is asked for, and then put on', async () => {
  const taxed = (f) => ok({ line_items: JSON.parse(f.estimate).line_items, warnings: [], tax: { rows: [{ label: 'Sales tax 7.5% on $200.00', amount: 15 }], total: 215 } });
  const ui = await reviewed(readAs([LINE('Fix fence', 200)], { tax: { name: 'Sales tax', percent: 0 } }), { zest_lines_again: taxed }, { rest: { '/tax': { success: true, tax: {} } } });
  assert.match(ui.review(), /You wrote "plus tax"\. How much is it, in percent\?/);
  await ui.press('Put it on my estimates');
  assert.deepEqual(ui.told, [], 'not without a number');
  ui.type(ui.p.$('.zest-tax-much'), '7.5');
  await ui.press('Put it on my estimates');
  assert.deepEqual(ui.told, [['/tax', { name: 'Sales tax', percent: 7.5 }]]);
  assert.match(ui.review(), /Total \$215\.00/);
});

test('a deposit that was typed stands under the total for as long as it stands in the notes; one of a thing needs no "1 x"', async () => {
  const said = 'Deposit: $100, due when you approve this estimate. Balance due upon completion.', got = readAs([LINE('Fix fence', 200), LINE('Hang shelves', 45, { quantity: 2 })], { deposit: said });
  got.data.estimate.notes = said;
  const ui = await reviewed(got);
  assert.match(ui.words(ui.p.$('.zest-totals')), /^Total \$290\.00Deposit: \$100, due when you approve this estimate\./);
  assert.deepEqual(ui.p.$$('#zest-preview .zest-line-price').map(ui.words), ['$200.00', '$90.002 x $45.00']);
  const none = await reviewed(readAs([LINE('Fix fence', 200)], { deposit: said }));
  assert.equal(none.words(none.p.$('.zest-totals')), 'Total $200.00');
});

test('of what was left lying the newest stands above the box, and what became an estimate since does not', async () => {
  const card = (job, name, twin = '') => ({ job, status: 'done', name, items: 1, when: '', words: '', photos: 0, twin });
  const ui = open({ zest_readings: ok({ readings: [card(5, 'Riley'), card(4, 'Mike', 'EST-0002'), card(3, 'Pat'), card(2, 'Sam')] }) });
  await ui.p.after(10);
  assert.match(ui.words(ui.at('zest-cards')), /^Ready to look atRiley.*2 more are waiting.*Pat.*Sam/);
  assert.doesNotMatch(ui.words(ui.at('zest-cards')), /Mike/);
  assert.equal(ui.p.$('#zest-cards details').open || false, false);
  assert.equal(ui.words(ui.p.$('.zest-w-count')), '3');
});

/* ---- it knows more each time */

test('what they do most is a tap, and goes under what stands there', async () => {
  const ui = open({ zest_usual: ok({ lines: [{ name: 'TV mount', price: 150 }, { name: 'Gutter <b>cleaning</b>', price: 90 }] }) });
  await ui.p.after(10);
  assert.equal(ui.at('zest-usual').querySelector('b'), null);
  await ui.press('TV mount');
  await ui.press('Gutter <b>cleaning</b>');
  assert.equal(ui.at('zest-input').value, 'TV mount $150.00\nGutter <b>cleaning</b> $90.00');
});

const RILEY = { name: 'Riley Reed', email: 'riley@example.com', phone: '701-555-0133', street: '14 Elm St', city: 'Fargo', state: 'ND', zip: '58102', number: 'EST-0003', sure: false };

test('two letters of a name are enough, and it is a tap, never by itself', async () => {
  const ui = await reviewed(readAs([LINE('Fix fence', 200)]), { zest_people: ok({ people: [RILEY] }) });
  assert.equal(ui.of('zest_people').length, 0, 'nobody is looked for while nothing is known');
  ui.type(ui.who('name'), 'ri');
  await ui.p.after(500);
  assert.equal(ui.who('email').value, '');
  assert.equal(ui.who('name').value, 'ri');
  ui.p.$('.zest-chip.is-person').click();
  assert.deepEqual(['name', 'email', 'phone', 'street', 'city', 'state', 'zip'].map((k) => ui.who(k).value), ['Riley Reed', 'riley@example.com', '701-555-0133', '14 Elm St', 'Fargo', 'ND', '58102']);
});

test('their very number fills in the rest, says so, and can be taken back; somebody else with it is only offered', async () => {
  let ui = await reviewed(readAs([LINE('Fix fence', 200)], { who: { phone: '7015550133' } }), { zest_people: ok({ people: [{ ...RILEY, sure: true }] }) });
  await ui.p.after(20);
  assert.equal(ui.who('name').value, 'Riley Reed');
  assert.match(ui.review(), /Filled in from estimate #EST-0003\./);
  await ui.press('Undo');
  assert.deepEqual([ui.who('name').value, ui.who('phone').value, ui.who('email').value], ['', '7015550133', '']);
  ui = await reviewed(readAs([LINE('Fix fence', 200)], { who: { name: 'Robin', phone: '7015550133' } }), { zest_people: ok({ people: [{ ...RILEY, sure: true }] }) });
  await ui.p.after(20);
  assert.equal(ui.who('name').value, 'Robin', 'another name was typed: nothing is written over it');
  assert.match(ui.review(), /Somebody you wrote to before\?/);
});

test('a whole name that only one customer has is enough too, and it says where it is from', async () => {
  let ui = await reviewed(readAs([LINE('Fix fence', 200)], { who: { name: 'Riley Reed' } }), { zest_people: ok({ people: [{ ...RILEY, sure: true }] }) });
  await ui.p.after(20);
  assert.equal(ui.who('phone').value, '701-555-0133');
  assert.match(ui.review(), /Filled in from estimate #EST-0003\./);
  ui = await reviewed(readAs([LINE('Fix fence', 200)], { who: { name: 'Riley Reed' } }), { zest_people: ok({ people: [{ ...RILEY, number: '', sure: true }] }) });
  await ui.p.after(20);
  assert.match(ui.review(), /Filled in from an earlier visit\./, 'somebody he was only at, and never wrote to');
});

/* ---- for somebody: a visit is over, or a customer was looked up */

test('an estimate for somebody begins with them, and can be for somebody else', async () => {
  const ui = open({ zest_parse: readAs([LINE('Fix fence', 200)]) });
  await ui.p.after(10);
  ui.p.win.ZESTNew.for_({ person: RILEY, what: 'Fix the fence' });
  await ui.p.after(10);
  assert.match(ui.words(ui.at('zest-pick')), /^For Riley Reed, 14 Elm St\. What will you do, and what does it cost\?Somebody else$/);
  assert.equal(ui.at('zest-input').value, 'Fix the fence');
  await ui.read('Fix fence 200');
  assert.deepEqual([ui.who('name').value, ui.who('phone').value, ui.who('zip').value], ['Riley Reed', '701-555-0133', '58102']);
  assert.ok(ui.buttons('Save and send it').length);
  const other = open({ zest_parse: readAs([LINE('Fix fence', 200)]) });
  await other.p.after(10);
  other.p.win.ZESTNew.for_({ person: RILEY });
  await other.p.after(10);
  assert.equal(other.at('zest-input').placeholder, 'Like this: new latch $45', 'no name in the example: it stands above');
  await other.press('Somebody else');
  assert.notEqual(other.at('zest-input').placeholder, 'Like this: new latch $45');
  await other.read('Fix fence 200');
  assert.equal(other.who('name').value, '');
});

test('after the work it is the invoice that is written: it says so, the visit becomes its job, and the invoice opens by itself', async () => {
  const billed = [], opened = [];
  const ui = open({ zest_parse: readAs([LINE('Fixed the gate', 95)]), zest_push: ok({ row_id: 12, number: 'EST-0002', message: '' }), zest_create: ok({ row_id: 12, number: 'EST-0002', message: '' }) }, { globals: { ZJOBBook: { billed: async (job, est) => { billed.push([job, est]); } } } });
  await ui.p.after(10);
  ui.p.win.ZESTNew.for_({ person: RILEY, what: 'Fix the gate', billed: 7 });
  await ui.p.after(10);
  assert.match(ui.words(ui.at('zest-pick')), /^The invoice for Riley Reed, 14 Elm St\. What did you do, and what does it cost\?/);
  await ui.read('Fixed the gate 95');
  assert.match(ui.review(), /You see the invoice before it goes\./);
  const show = ui.p.win.ZESTDash.openEstimate;
  ui.p.win.ZESTDash.openEstimate = (id, number, more) => { opened.push([id, more.todo]); return show(id, number, more); };
  await ui.press('Make the invoice');
  await ui.p.after(40);
  assert.deepEqual([billed, opened], [[[7, 12]], [[12, 'billnow']]]);
});

test('the page loads again while they type: the words come back, and for whom; once it is read it waits on the site, and not in the box as well', async () => {
  const answers = { zest_parse: readAs([LINE('Fixed the gate', 95)]), zest_create: ok({ row_id: 12, number: 'EST-0002', message: '' }) };
  const ui = open(answers);
  await ui.p.after(10);
  ui.p.win.ZESTNew.for_({ person: RILEY, billed: 7 });
  ui.type(ui.at('zest-input'), 'Fixed the gate 95');
  await ui.p.after(10);
  const again = open(answers, { tab: { ...ui.tab } });
  await again.p.after(10);
  assert.equal(again.at('zest-input').value, 'Fixed the gate 95');
  assert.match(again.words(again.at('zest-pick')), /^The invoice for Riley Reed, 14 Elm St/);
  again.at('zest-parse').click();
  await again.p.after(40);
  const kept = JSON.parse(again.of('zest_reading_keep')[0].estimate);
  assert.deepEqual([kept.customer.name, kept.customer.phone, kept.billed], ['Riley Reed', '701-555-0133', 7], 'the site has both at once');
  assert.deepEqual(Object.keys(again.tab).filter((k) => k.startsWith('zest_draft')), []);

  const card = { job: 9, status: 'done', name: 'Riley Reed', items: 1, words: 'x', photos: 0, when: '2:41 pm', mode: '', for: null, group: '', number: '', twin: '' };
  const later = open({ zest_readings: ok({ readings: [card] }), zest_job_status: ok({ status: 'done', result: { estimate: kept, warnings: [], rejected: [] } }) }, { tab: again.tab });
  await later.p.after(10);
  assert.equal(later.at('zest-input').value, '');
  later.p.win.ZESTNew.fresh(9);   // home said that it was begun
  await later.p.after(40);
  assert.equal(later.who('name').value, 'Riley Reed');
  assert.ok(later.buttons('Make the invoice').length, 'and it is still the invoice');
});

test('whoever is named in the words is the customer: nothing of the one above the box goes with another name', async () => {
  const ui = open({ zest_parse: readAs([LINE('Fix the door', 90)], { who: { name: 'Mike', phone: '701 555 0199' } }) });
  await ui.p.after(10);
  ui.p.win.ZESTNew.for_({ person: RILEY, billed: 7 });
  await ui.read('fix the door 90, Mike 701 555 0199');
  assert.deepEqual([ui.who('name').value, ui.who('phone').value, ui.who('street').value, ui.who('zip').value], ['Mike', '701 555 0199', '', '']);
  assert.ok(ui.buttons('Save and send it').length, 'and it is no invoice for Riley\'s visit');
  const same = open({ zest_parse: readAs([LINE('Fix the door', 90)], { who: { name: 'Riley' } }) });
  await same.p.after(10);
  same.p.win.ZESTNew.for_({ person: RILEY });
  await same.read('fix the door 90, Riley');
  assert.equal(same.who('street').value, '14 Elm St');
});

test('"New estimate" begins a new one: what is on the screen waits above, and nobody stands over an empty box', async () => {
  const launch = (ui, options) => ui.p.doc.dispatchEvent(new ui.p.win.CustomEvent('zdz_app_launch', { detail: { appId: 'estimate-creator', options } }));
  const ui = open({ zest_parse: readAs([LINE('Fix fence', 200)]) });
  await ui.p.after(10);
  launch(ui, { tab: 'new', person: RILEY });
  await ui.p.after(50);
  assert.match(ui.words(ui.at('zest-pick')), /Riley Reed/);
  launch(ui, { tab: 'new' });
  await ui.p.after(50);
  assert.equal(ui.words(ui.at('zest-pick')), '');
  await ui.read('Fix fence 200');
  assert.ok(!ui.at('zest-preview').hidden);
  launch(ui, { tab: 'new' });
  await ui.p.after(50);
  assert.deepEqual([ui.at('zest-preview').hidden, ui.at('zest-box').hidden, ui.at('zest-input').value], [true, false, '']);
});

test('a customer with a name stands on one line, and the work right under it: where it goes is asked when it goes', async () => {
  const ui = await reviewed(readAs([LINE('Fix fence', 200)], { who: { name: 'Riley Reed', phone: '701-555-0133', street: '14 Elm St', city: 'Fargo', state: 'ND' } }));
  const one = ui.p.$('.zest-who-one');
  assert.ok(one && !one.open);
  assert.equal(ui.words(one.querySelector('summary')), 'Riley Reed \u00b7 701-555-0133 \u00b7 14 Elm St \u00b7 Fargo, NDChange');
  assert.ok(one.contains(ui.who('name')), 'the boxes are a press away');
  const named = await reviewed(readAs([LINE('Fix fence', 200)], { who: { name: 'Riley Reed', street: '14 Elm St', city: 'Fargo' } }));
  assert.equal(named.words(named.p.$('.zest-who-one summary')), 'Riley Reed \u00b7 14 Elm St \u00b7 FargoChange');
  const nobody = await reviewed(readAs([LINE('Fix fence', 200)], { who: { phone: '701-555-0133' } }));
  assert.ok(!nobody.p.$('.zest-who-one'), 'without a name the boxes stand open');
});

test('an address that was typed keeps its own town', async () => {
  const ui = await reviewed(readAs([LINE('Fix fence', 200)], { who: { name: 'Riley', street: '9 Hill Rd' } }), { zest_people: ok({ people: [RILEY] }) });
  await ui.p.after(20);
  ui.p.$('.zest-chip.is-person').click();
  assert.deepEqual([ui.who('street').value, ui.who('city').value, ui.who('zip').value], ['9 Hill Rd', '', '']);
});

/* ---- on its way */

test('with nobody on it, it asks where it should go; a number is an answer, and the text comes up', async () => {
  const ui = await reviewed(readAs([LINE('Fix fence', 200)]), {
    zest_create: ok({ number: 'EST-0001', row_id: 3 }), zest_line_edits_load: [sheetOf(), sheetOf({ tel: '701-555-0133' }), sheetOf({ tel: '701-555-0133', approved: 'yes' })],
    zest_sheet_email: ok({ message: 'Saved.' }), zest_approve: ok({ message: 'Approved.' }), zest_text_preview: ok({ to: '701-555-0133', text: 'Hi,\nTotal: $200.00', paper: '/p', file: 'E.pdf' }),
  });
  await ui.press('Save and send it');
  assert.match(ui.sheet(), /Where should it go\?/);
  const [who, to] = ui.p.$$('.zest-needs-email input');
  assert.equal(to.placeholder, 'Email or mobile number');
  who.value = 'Mike';
  to.value = '701 555 0133';
  await ui.press('Go on');
  await ui.p.after(80);
  assert.deepEqual(ui.of('zest_sheet_email').map((f) => [f.email, f.name]), [['701 555 0133', 'Mike']]);
  assert.equal(ui.of('zest_approve').length, 1);
  assert.equal(ui.p.$('.zest-text textarea').value, 'Hi,\nTotal: $200.00');
  assert.equal(ui.of('zest_texted').length, 0);
});

test('"Save and send it" reads an estimate once: what was approved is what stands there, so the text or the email comes up with the next answer', async () => {
  for (const [more, preview, look] of [[{ tel: '701-555-0133' }, 'zest_text_preview', '.zest-text textarea'], [{ email: 'riley@example.com', needs_email: false }, 'zest_mail_preview', '.zest-letter']]) {
    const ui = await reviewed(readAs([LINE('Fix fence', 200)]), {
      zest_create: ok({ number: 'EST-0001', row_id: 3 }), zest_line_edits_load: [sheetOf(more)], zest_approve: ok({ message: 'Approved.', same: true }),
      zest_text_preview: ok({ to: '701-555-0133', text: 'Hi,', paper: '/p', file: 'E.pdf' }), zest_mail_preview: ok({ to: 'riley@example.com', from: 'Jo', subject: 'Estimate', text: 'Hello,', file: 'E.pdf', paper: '/p' }),
    });
    await ui.press('Save and send it');
    await ui.p.after(80);
    assert.deepEqual([ui.of('zest_line_edits_load').length, ui.of('zest_approve').length, ui.of(preview).length], [1, 1, 1], preview);
    assert.ok(ui.p.$(look), preview);
  }
});

test('read again after a press, an estimate stays as it was until the answer is in: nothing jumps, and nothing of the old one can be pressed', async () => {
  let give = null;
  const ui = await reviewed(readAs([LINE('Fix fence', 200)]), {
    zest_create: ok({ number: 'EST-0001', row_id: 3 }), zest_line_edits_load: [sheetOf(), () => new Promise((r) => { give = r; })], zest_sheet_email: ok({ message: 'Saved.' }),
  });
  await ui.press('Save and send it');
  const was = ui.sheet();
  ui.p.$$('.zest-needs-email input').pop().value = '701 555 0133';
  await ui.press('Go on');
  const body = ui.p.$('.zest-sheet-body');
  assert.equal(ui.sheet(), was);
  assert.deepEqual([body.getAttribute('aria-busy'), body.inert], ['true', true]);
  give(sheetOf({ tel: '701-555-0133', needs_email: false, word: 'Ready' }));
  await ui.p.after(30);
  assert.deepEqual([body.getAttribute('aria-busy'), body.inert], [null, false]);
  assert.match(ui.sheet(), /Ready/);
  assert.doesNotMatch(ui.sheet(), /Where should it go/);
});

test('a text goes out of their own phone with the words as they stand, and is noted only when they say that it went', async () => {
  const ui = open({ zest_line_edits_load: [sheetOf({ tel: '(701) 555-0133', approved: 'yes' }), sheetOf({ tel: '(701) 555-0133', approved: 'yes', sent_on: '1/1/2027' })], zest_text_preview: ok({ to: '(701) 555-0133', text: 'Hi', paper: '/p', file: 'E.pdf' }), zest_texted: ok({ message: 'Noted.' }) });
  await ui.p.after(10);
  ui.p.win.ZESTDash.openEstimate(3, 'EST-0001');
  await ui.p.after(20);
  await ui.press('Text it');
  ui.p.$('.zest-text textarea').value = 'Hi Mike & all: $200?';
  const go = ui.p.$('.zest-open-messages');
  go.click();
  assert.equal(go.href, 'sms:7015550133?&body=Hi%20Mike%20%26%20all%3A%20%24200%3F');
  await ui.p.after(500);
  assert.match(ui.sheet(), /Did your text to \(701\) 555-0133 go\?/);
  assert.equal(ui.of('zest_texted').length, 0);
  await ui.press('Yes, it went');
  assert.deepEqual(ui.of('zest_texted').map((f) => [f.id, f.to, f.invoice]), [['3', '(701) 555-0133', undefined]]);
  assert.match(ui.sheet(), /Noted\./);
  assert.match(ui.sheet(), /Want your logo on the next one\?/, 'one small question, now that it went well');
});

test('a phone that read the page anew on the way back still asks, and "No" ends it', async () => {
  const ui = open({ zest_line_edits_load: sheetOf({ tel: '701-555-0133', approved: 'yes' }) });
  await ui.p.after(10);
  ui.tab.zestTextWaits = JSON.stringify({ id: 3, to: '701-555-0133', invoice: false, at: ui.p.win.Date.now() - 60000 });
  ui.p.win.ZESTDash.openEstimate(3, 'EST-0001');
  await ui.p.after(20);
  assert.match(ui.sheet(), /Did your text to 701-555-0133 go\?/);
  await ui.press('No');
  assert.equal(ui.tab.zestTextWaits, undefined);
  ui.tab.zestTextWaits = JSON.stringify({ id: 3, to: '701-555-0133', invoice: false, at: ui.p.win.Date.now() - 3600000 });
  ui.p.win.ZESTDash.openEstimate(3, 'EST-0001');
  await ui.p.after(20);
  assert.doesNotMatch(ui.sheet(), /Did your text/, 'an hour later nobody is asked');
});

test('an invoice goes the same way, and then the estimate itself is offered no more', async () => {
  const facts = { owed: 200, paid: 0, due: '1/31/2027', sent_on: '', email: '', tel: '701-555-0133', ways: [{ key: 'cash', label: 'Cash' }], moved: false };
  const inv = { tel: '701-555-0133', approved: 'yes', accepted: 'Accepted', invoice: { id: 8, number: '1001', url: '/i', facts }, may: { ...MAY, invoice: true } };
  const ui = open({ zest_line_edits_load: sheetOf(inv), zest_text_preview: ok({ to: '701-555-0133', text: 'Hi', paper: '/p', file: 'I.pdf' }), zest_texted: ok({ message: 'Noted.' }), zest_invoice_paid: ok({ message: '$200.00 is recorded.', way: 'Zelle' }) });
  await ui.p.after(10);
  ui.p.win.ZESTDash.openEstimate(3, 'EST-0001');
  await ui.p.after(20);
  assert.equal(ui.buttons('Text it').length, 0);
  await ui.press('Text the invoice');
  assert.equal(ui.of('zest_text_preview')[0].invoice, '1');
  await ui.press('Record a payment');
  await ui.press('Record it');
  assert.match(ui.sheet(), /Put Zelle on your papers as a way to pay you\?/);
  await ui.press('Yes, add it');
  assert.deepEqual(ui.told, [['/pay/add', { way: 'Zelle' }]]);
  assert.doesNotMatch(ui.sheet(), /Put Zelle/);
});

/* ---- one small question, now and then */

test('one question a day, "Not now" rests it, and where nothing can be kept nothing is asked', async () => {
  const ui = open();
  await ui.p.after(10);
  const ask = () => { const h = ui.p.doc.createElement('div'); ui.p.doc.body.appendChild(h); return ui.p.win.ZDZSetup.after(h) ? ui.words(h) : ''; };
  assert.match(ask(), /^Want your logo on the next one\?Add my logoNot now$/);
  assert.equal(ask(), '', 'not twice on one day');
  await ui.press('Not now');
  const kept = JSON.parse(ui.store.zdz_setup_after);
  ui.store.zdz_setup_after = JSON.stringify({ ...kept, day: '2000-1-1' });
  assert.match(ask(), /^Want your address/, 'the next day the next one: the logo rests');
  ui.store.zdz_setup_after = JSON.stringify({ day: '2000-1-1', off: { logo: ui.p.win.Date.now(), address: ui.p.win.Date.now() } });
  assert.equal(ask(), '');
  const shut = open({}, { globals: { localStorage: { getItem() { throw new Error('blocked'); }, setItem() { throw new Error('blocked'); } } } });
  await shut.p.after(10);
  assert.equal(shut.p.win.ZDZSetup.after(shut.p.doc.createElement('div')), false);
});
