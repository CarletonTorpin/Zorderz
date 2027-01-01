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
const readAs = (items, more = {}) => ok({ job: 9, estimate: { customer: { ...WHO, ...(more.who || {}) }, line_items: items, notes: '', reference: '' }, warnings: [], rejected: more.left || [], ...(more.tax ? { tax_typed: more.tax } : {}) });
const LINE = (description, unit_price, more = {}) => ({ description, item_id: '', quantity: 1, unit_price, own_price: true, ...more });
const MAY = { approve: true, send: true, accept: true, person: true };
const sheetOf = (state = {}, more = {}) => ok({ token: 't', base: 'b', rights: {}, lines: [], head: { customer: '', total: 200, billing: false }, words: {}, paper: { number: 'EST-0001', to: [] }, customer: { print: 'p', boxes: { ...WHO } },
  state: { word: 'Not sent', approved: 'no', approved_by: '', approved_on: '', sent_on: '', accepted: '', email: '', needs_email: true, needs_price: false, own_mail: true, by_text: true, tel: '', alone: true, fp: 'f', may: MAY, ...state }, ...more });

/** answers: as in estimate-new.test.mjs. rest: what the setup's own calls answer, by their path. */
function open(answers = {}, { cfg = {}, setup = {}, rest = {}, globals = {} } = {}) {
  const sent = [], told = [], said = [], store = {}, tab = {};
  const keep = (s) => ({ getItem: (k) => (k in s ? s[k] : null), setItem: (k, v) => { s[k] = String(v); }, removeItem: (k) => { delete s[k]; } });
  const p = page({ globals: {
    zdzData: { locale: 'en-US', currencySign: '$', l10n: { decimal: '.', thousands: ',' }, nonce: 'n', apiUrl: '/wp-json/zorderz/v1/', setup: { url: '/setup', named: true, pays: true, left: 2, empty: ['logo', 'address'], parts: {}, text: TEXT, ...setup } },
    zestWidget: { ajaxurl: '/ajax', nonce: 'n', me: 5, reader: '', billing: '', solo: 1, ...cfg }, localStorage: keep(store), sessionStorage: keep(tab), showToast: (t) => said.push(t), ...globals,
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
  assert.equal(ui.words(ui.p.$('.zest-totals')), 'Total $75.00');
  assert.ok(box.isConnected, 'nothing is drawn over the box they are in');
  ui.left(box);
  await ui.p.after(20);
  await ui.press('Save and send it');
  const est = JSON.parse(ui.of('zest_create')[0].estimate);
  assert.deepEqual(est.line_items.map((l) => [l.description, l.unit_price, 'own_price' in l, 'maybe_name' in l]), [['Fix the gate', 75, false, false]]);
  assert.deepEqual(ui.told.filter((t) => t[0] === '/prices').map((t) => t[1]), [{ list: [{ name: 'Fix the gate', price: 75 }] }], 'and the price is known from here on');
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
