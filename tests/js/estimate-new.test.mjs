/*
 * Estimates' New estimate (assets/js/new.js, with reading.js, change.js, many.js, dashboard.js, sheet.js, widget.js and the
 * theme's kit) on a small stand-in page: what is read is looked over and put right, one press makes one estimate and opens it,
 * readings wait until they are used or put away, a slow answer never lands on another one, a number says which estimate it is
 * for, and several in one text stand together.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/mini-dom.mjs';

const APP = 'zorderz-apps/apps/estimate/assets/js/';
const US = { locale: 'en-US', currencySign: '$', l10n: { decimal: '.', thousands: ',' } };
const PANEL = '<div id="zest-widget"><div class="zest-w-tabs"><button class="zest-w-tab" data-tab="open">Open</button><button class="zest-w-tab is-active" data-tab="new">New estimate</button></div>'
  + '<div class="zest-w-panel" data-panel="open"><div id="zest-open-list"></div></div><div class="zest-w-panel is-active" data-panel="new"><div id="zest-cards" hidden></div><div id="zest-asks"></div>'
  + '<div id="zest-box"><div id="zest-pick"></div><textarea id="zest-input"></textarea><div id="zest-shots" hidden></div><label class="zest-upload"><input type="file" id="zest-file"><span>Photos</span></label>'
  + '<input type="text" id="zest-number"><div id="zest-named"></div><button id="zest-parse">Read it</button><button id="zest-more" hidden>Start another meanwhile</button><div id="zest-status" hidden><span id="zest-status-text"></span></div></div>'
  + '<div id="zest-preview" hidden></div></div></div>';
const LINES = [{ description: 'Lamp', quantity: 1200, unit_price: 0.3 }, { description: 'Repair visit', quantity: 2.5, unit_price: 3.49 }, { description: 'Money off', quantity: 1, unit_price: -20 }, { description: 'Free sample', quantity: 2, unit_price: 0 }];
const READ = {
  job: 9, estimate: { customer: { name: 'Riley Example', email: '', city: 'Sampletown', zip: '00001' }, line_items: LINES, notes: '', reference: '' },
  warnings: ['Look at the prices.'], rejected: [{ text: '4 purple <b>things</b>', reason: 'No catalog match' }],
};
const PV = { success: true, data: { readings: [] } };
const SHEET = { token: 't', base: 'b', rights: {}, lines: [], head: { customer: 'Riley Example', total: 1, billing: true }, words: {}, paper: { number: '1001', to: [] } };
const copy = (v) => JSON.parse(JSON.stringify(v));
const ok = (data) => ({ success: true, data });
const no = (data) => ({ success: false, data: typeof data === 'string' ? { message: data } : data });

/** answers: action => an answer, a list of them (one a time, the last one stays), 'lost', or a function of what was sent. */
function open(answers = {}, { zdzData = US, cfg = {}, store } = {}) {
  const sent = [];
  const p = page({ globals: { zdzData, zestWidget: { ajaxurl: '/ajax', nonce: 'n', me: 5, reader: 1, billing: 1, ...cfg }, ...(store ? { sessionStorage: store } : {}), fetch: async (url, o) => {
    const f = Object.fromEntries(o.body);
    sent.push(f);
    let a = f.action in answers ? answers[f.action] : { zest_readings: PV, zest_search_clients: ok({ results: [] }), zest_waiting: ok({ estimates: [] }), zest_line_edits_load: ok(SHEET), zest_deposit_check: ok({ findings: [] }) }[f.action];
    if (Array.isArray(a)) { a = a.length > 1 ? a.shift() : a[0]; }
    if (typeof a === 'function') { a = await a(f); }
    if (a === 'lost') { throw new Error('no line'); }
    const got = copy(a || ok({}));
    return { ok: true, status: 200, text: async () => JSON.stringify(got), json: async () => got };
  } } });
  p.doc.body.innerHTML = PANEL;
  p.run('zorderz/assets/js/zdz-kit.js').run(APP + 'widget.js').run(APP + 'sheet.js').run(APP + 'dashboard.js');
  for (const f of ['reading', 'change', 'many', 'new']) { p.run(APP + f + '.js'); }
  const words = (n) => (n ? n.textContent.replace(/\u00a0/g, ' ') : '');
  const at = (id) => p.doc.getElementById(id);
  const buttons = (t, host) => [...(host || p.doc.body).querySelectorAll('button')].filter((b) => b.textContent === t);
  const ui = { p, sent, at, words, buttons, of: (a) => sent.filter((f) => f.action === a), who: (k) => p.$('[data-who="' + k + '"]'), settle: (ms) => p.after(ms || 10),
    type: (box, v) => { box.value = v; box.dispatchEvent(new p.win.Event('input', { bubbles: true })); },
    press: async (t, host) => { const b = buttons(t, host).pop(); assert.ok(b, 'a button "' + t + '"'); assert.ok(!b.disabled, t + ' can be pressed'); b.click(); await p.after(10); },
    read: async (t) => { ui.type(at('zest-input'), t); at('zest-parse').click(); await p.after(10); },
    review: () => words(at('zest-preview')), said: () => words(at('zest-status-text')) };
  return ui;
}
async function reviewed(answers = {}, more) {
  const ui = open({ zest_parse: ok(READ), ...answers }, more);
  await ui.settle();
  await ui.read('Riley Example, ...');
  return ui;
}

/* ---- looked over */

test('the review says how many lines, what each comes to, the total, and what is not on it', async () => {
  const ui = await reviewed();
  assert.deepEqual(ui.p.$$('#zest-preview .zest-line-price').map(ui.words), ['$360.001200 x $0.30', '$8.732.5 x $3.49', '-$20.001 x -$20.00', '–x 2']);
  assert.equal(ui.words(ui.p.$('.zest-totals')), 'Total $348.73');
  assert.match(ui.review(), /4 lines/);
  assert.match(ui.review(), /Not on this estimateTo add one, put it on here and type its price\. Or type the price after it, like "fix the stairs \$120\.00"\.4 purple <b>things<\/b>No catalog match/);
  assert.equal(ui.at('zest-preview').querySelector('b'), null, 'typed words are text, never markup');
  assert.ok(ui.at('zest-box').hidden, 'one thing on the screen at a time');
});

test('a business that charges a tax sees it before the total, as the server worked it out', async () => {
  const ui = await reviewed({ zest_parse: ok({ ...READ, tax: { rows: [{ label: 'VAT 19% on <i>$348.73</i>', amount: 66.26 }], total: 414.99 } }) });
  assert.equal(ui.words(ui.p.$('.zest-totals')), 'VAT 19% on <i>$348.73</i>: $66.26Total $414.99');
});

test('quantities and money are written the way the business writes them', async () => {
  const ui = await reviewed({}, { zdzData: { locale: 'de-DE', currencySign: '€', l10n: { decimal: ',', thousands: '.' } } });
  assert.match(ui.words(ui.p.$$('#zest-preview .zest-line-price')[1]), /^€8,732,5 x €3,49$/);
});

test('somebody who sees no prices sees none', async () => {
  const ui = await reviewed({}, { cfg: { permissions: { view_pricing: '' } } });
  assert.doesNotMatch(ui.review(), /\$/);
  assert.match(ui.words(ui.p.$('#zest-preview .zest-line-price')), /^x 1200$/);
});

test('what the customer never sees is marked, and a note says where it goes', async () => {
  const lines = [{ description: 'Outdoor lighting', quantity: 1, unit_price: 660, pb: { kind: 'package', team: ['Timer (in the price): 2'] } },
    { description: 'Path light', quantity: 12, unit_price: 0, dimensions: '4 x <b>22</b>', side: { text: 'Handle: left' }, notes: 'match existing color' }];
  const read = ok({ ...READ, estimate: { ...READ.estimate, line_items: lines } });
  let ui = await reviewed({ zest_parse: read });
  assert.deepEqual(ui.p.$$('.zest-team-only').map(ui.words), ['Team only: Timer (in the price): 2', 'CRM only: match existing color', 'Team only: 4 x <b>22</b>', 'Team only: Handle: left']);
  ui = await reviewed({ zest_parse: read }, { cfg: { lineNotes: 'paper' } });
  assert.ok(!ui.p.$$('.zest-team-only').map(ui.words).includes('CRM only: match existing color'));
  assert.match(ui.review(), /match existing color/, 'the customer reads this one');
});

/* ---- put right before it is saved */

test('a quantity and a price are changed on the screen, worked out by the server, and go with the estimate', async () => {
  let n = 0;
  const ui = await reviewed({ zest_lines_again: (f) => { n++; const e = JSON.parse(f.estimate); return ok({ line_items: e.line_items, price_hold: 'h' + n, warnings: [], tax: null }); }, zest_create: ok({ number: '1001', row_id: 7 }) });
  await ui.press('Change the lines');
  await ui.press('Quantity', ui.p.$('.zest-new-lines .zest-line'));
  const box = ui.p.$('.zest-new-lines .zest-confirm input');
  ui.type(box, '1000');
  await ui.press('Use it');
  assert.equal(ui.words(ui.p.$('#zest-preview .zest-line-price')), '$300.001200 1000 x $0.30');
  assert.equal(ui.words(ui.p.$('.zest-was')), '1200', 'what it was stays to be seen');
  await ui.press('Price', ui.p.$('.zest-new-lines .zest-line'));
  ui.type(ui.p.$('.zest-new-lines .zest-confirm input'), 'lots');
  await ui.press('Use it');
  assert.match(ui.words(ui.p.$('.zest-new-lines .zest-confirm')), /The price does not look right\./);
  ui.type(ui.p.$('.zest-new-lines .zest-confirm input'), '0.40');
  await ui.press('Use it');
  assert.equal(ui.words(ui.p.$('.zest-totals')), 'Total $388.73');
  ui.at('zest-create').click();
  await ui.settle();
  const est = JSON.parse(ui.of('zest_create')[0].estimate);
  assert.deepEqual([est.line_items[0].quantity, est.line_items[0].unit_price, est.price_hold], [1000, 0.4, 'h2']);
});

test('a line is added without a price for the server to look up, reworded, and removed', async () => {
  const ui = await reviewed({ zest_lines_again: (f) => { const e = JSON.parse(f.estimate); e.line_items.forEach((l) => { if (l.unit_price === null) { l.unit_price = 7; } }); return ok({ line_items: e.line_items, warnings: ['Two of these are usual.'] }); } });
  await ui.press('Change the lines');
  await ui.press('Add a line');
  const [name, text, qty] = ui.p.$$('.zest-new-lines .zest-confirm input, .zest-new-lines .zest-confirm textarea');
  name.value = 'Shade'; text.value = 'Grey'; qty.value = '2';
  await ui.press('Add it');
  assert.equal(JSON.parse(ui.of('zest_lines_again')[0].estimate).line_items[4].unit_price, null);
  assert.match(ui.review(), /ShadeGrey\$14\.002 x \$7\.00/);
  assert.match(ui.review(), /Two of these are usual\./);
  await ui.press('Remove', ui.p.$$('.zest-new-lines .zest-line')[1]);
  assert.doesNotMatch(ui.review(), /Repair visit/);
  assert.match(ui.review(), /4 lines/);
});

test('lines that the server does not take stay on the screen, and its own words say why', async () => {
  let ui = await reviewed({ zest_lines_again: no({ message: 'Prices and taxes are worked out for 2,000 lines at most, and these are 2,001.' }) });
  await ui.press('Change the lines');
  await ui.press('Remove', ui.p.$$('.zest-new-lines .zest-line')[1]);
  assert.match(ui.review(), /3 lines/);
  assert.match(ui.review(), /for 2,000 lines at most, and these are 2,001\./);
  assert.doesNotMatch(ui.review(), /There was no answer/);
  ui = await reviewed({ zest_lines_again: 'lost' });
  await ui.press('Change the lines');
  await ui.press('Remove', ui.p.$$('.zest-new-lines .zest-line')[1]);
  assert.match(ui.review(), /There was no answer just now/, 'and none where nothing came');
});

test('an answer to an earlier change never undoes a later one', async () => {
  const waiting = [];
  const ui = await reviewed({ zest_lines_again: (f) => new Promise((done) => waiting.push(() => done(ok({ line_items: JSON.parse(f.estimate).line_items, warnings: [] })))) });
  await ui.press('Change the lines');
  for (const v of ['5', '6']) { await ui.press('Quantity', ui.p.$('.zest-new-lines .zest-line')); ui.type(ui.p.$('.zest-new-lines .zest-confirm input'), v); await ui.press('Use it'); }
  waiting[1](); await ui.settle();
  waiting[0](); await ui.settle();
  assert.match(ui.words(ui.p.$('#zest-preview .zest-line-price')), /6 x \$0\.30$/);
});

test('where the business rounds its prices, what is made is what the person has seen', async () => {
  const up = (f) => ok({ line_items: JSON.parse(f.estimate).line_items.map((l) => ({ ...l, unit_price: l.unit_price > 0 ? Math.ceil(l.unit_price) : l.unit_price })), warnings: ['Lamp: $2.00 now. Your business rounds its prices.'] });
  const one = { ...READ, estimate: { ...READ.estimate, line_items: [{ description: 'Lamp', quantity: 2, unit_price: 3 }] } };
  const asks = { zest_parse: ok(one), zest_lines_again: up, zest_create: ok({ number: '1007', row_id: 7 }), zest_put_lines: ok({ number: '1003', row_id: 3 }), zest_for_number: ok({ state: 'mine', id: 3, number: '1003', customer: 'Riley Example', priced: false, word: 'Not sent', when: '' }) };
  const type = async (ui, price) => {
    if (ui.buttons('Change the lines').length) { await ui.press('Change the lines'); }
    await ui.press('Price', ui.p.$('.zest-new-lines .zest-line'));
    ui.type(ui.p.$('.zest-new-lines .zest-confirm input'), price);
    ui.buttons('Use it').pop().click();
  };
  let ui = await reviewed(asks, { cfg: { rounds: '1' } });
  await type(ui, '1.40');
  await ui.settle();
  assert.equal(ui.words(ui.p.$('.zest-totals')), 'Total $4.00', 'the total that will be made');
  assert.match(ui.review(), /Lamp: \$2\.00 now\. Your business rounds its prices\./);
  assert.ok(!('for' in ui.of('zest_lines_again')[0]), 'a new one is for no estimate');
  await type(ui, '4.10');
  ui.at('zest-create').click();   // at once, before the rounded price stands there
  await ui.settle();
  assert.equal(ui.of('zest_create').length, 0, 'not made at a price nobody saw');
  assert.match(ui.review(), /Look at the total, then press again\./);
  assert.equal(ui.words(ui.p.$('.zest-totals')), 'Total $10.00');
  ui.at('zest-create').click();
  await ui.settle();
  assert.equal(JSON.parse(ui.of('zest_create')[0].estimate).line_items[0].unit_price, 5);

  ui = await reviewed(asks);
  await type(ui, '4.10');
  ui.at('zest-create').click();
  await ui.settle();
  assert.equal(ui.of('zest_create').length, 1, 'a business that rounds nothing presses once, as before');

  ui = open(asks, { cfg: { rounds: '1' } });
  await ui.settle();
  ui.type(ui.at('zest-number'), '1003');
  await ui.read('two lamps');
  await type(ui, '2.20');
  await ui.settle();
  assert.equal(ui.of('zest_lines_again')[0].for, '3', 'the server knows what stands there');
  await ui.press('Make a new one instead');
  await ui.settle();
  assert.ok(ui.of('zest_lines_again').length === 2 && !('for' in ui.of('zest_lines_again')[1]), 'and a new one is worked out again');
});

test('the lines without a price that a business puts on every estimate are named before it is saved', async () => {
  const always = [{ text: 'Valid for 30 days' }, { text: 'Thank you for your order.', priced: true }], lines = (l) => ok({ ...READ, estimate: { ...READ.estimate, line_items: l } });
  const says = (ui) => ui.p.$$('#zest-preview .zest-line-meta').map(ui.words).filter((w) => /as always/.test(w));
  const lamp = { description: 'Lamp', quantity: 2, unit_price: 3 };
  assert.deepEqual(says(await reviewed({ zest_parse: lines([lamp]) })), [], 'a business without such lines');
  assert.deepEqual(says(await reviewed({ zest_parse: lines([lamp]) }, { cfg: { always } })), ['Also on it, as always: Valid for 30 days; Thank you for your order.']);
  assert.deepEqual(says(await reviewed({ zest_parse: lines([{ ...lamp, unit_price: 0 }]) }, { cfg: { always } })), ['Also on it, as always: Valid for 30 days.'], 'one that is for priced estimates waits for a price');
  assert.deepEqual(says(await reviewed({ zest_parse: lines([lamp, { description: 'valid for 30 days', quantity: 1, unit_price: 0 }, { description: 'Thank you for your order.', quantity: 1, unit_price: 0 }]) }, { cfg: { always } })), [], 'one that somebody typed stands there already');
  const ui = open({ zest_parse: lines([lamp]), zest_for_number: ok({ state: 'mine', id: 3, number: '1003', customer: 'Riley Example', priced: false, word: 'Not sent', when: '' }) }, { cfg: { always } });
  await ui.settle();
  ui.type(ui.at('zest-number'), '1003');
  await ui.read('two lamps');
  assert.deepEqual(says(ui), [], 'not where the lines go on one that is there');
  await ui.press('Make a new one instead');
  assert.equal(says(ui).length, 1);
});

test('a change in words says which price the rounding changed, also when nothing else does', async () => {
  const why = 'Your business rounds its prices up to the next $5.00, so $41.30 for "Lamp" is $45.00.';
  const doc = { line_items: [{ description: 'Lamp', quantity: 2, unit_price: 45 }], measurement_rows: [] };
  for (const [said, head] of [[[], /This changes nothing on the lines/], [['Line 2 (Shade): quantity 1 to 2'], /This is what changes/]]) {
    const ui = open({ zest_enqueue_parse: ok({ job: 4 }), zest_job_status: ok({ status: 'done', result: { ok: true, preview: doc, said, rounded: [why], warnings: [], was: { total: 90 }, total: 90 } }) });
    await ui.settle();
    const out = ui.p.doc.createElement('div');
    ui.p.doc.body.appendChild(out);
    ui.p.win.ZESTChange.show(out, { job: 4, res: { ok: true, preview: doc, said, rounded: [why], warnings: [], was: { total: 90 }, total: 90 } }, { id: 1, number: '1' }, ui.p.win.ZESTDash.kit, () => {});
    assert.match(ui.words(out), head);
    assert.deepEqual([...out.querySelectorAll('.zest-hint')].map(ui.words), [why]);
  }
});

test('the priced lines a business puts on every estimate stand in the list and in the total before it is saved', async () => {
  const own = [{ description: 'Call-out', sub_description: '', unit_price: 45.5, quantity: 1, first: true }, { description: 'Delivery', sub_description: 'to the door', unit_price: 45, quantity: 1 }];
  const one = { ...READ, house: own, estimate: { ...READ.estimate, line_items: [{ description: 'Lamp', quantity: 2, unit_price: 3 }] } };
  const server = (f) => { const l = JSON.parse(f.estimate).line_items; return ok({ line_items: l, warnings: [], ...(l.some((x) => x.description === 'Delivery') ? {} : { house: own }) }); };
  const asks = { zest_parse: ok(one), zest_lines_again: server, zest_create: ok({ number: '1007', row_id: 7 }), zest_put_lines: ok({ number: '1003', row_id: 3 }), zest_for_number: ok({ state: 'mine', id: 3, number: '1003', customer: 'Riley Example', priced: false, word: 'Not sent', when: '' }) };
  let ui = await reviewed(asks, { cfg: { house: '1' } });
  const rows = () => ui.p.$$('.zest-new-lines .zest-line').map(ui.words);
  assert.deepEqual(rows(), ['Call-outYour business puts this on every estimate.$45.501 x $45.50', 'Lamp$6.002 x $3.00', 'Deliveryto the doorYour business puts this on every estimate.$45.001 x $45.00']);
  assert.match(ui.review(), /3 lines/);
  assert.equal(ui.words(ui.p.$('.zest-totals')), 'Total $96.50');
  await ui.press('Change the lines');
  assert.equal(ui.buttons('Quantity').length, 1, 'only their own line can be changed here');
  assert.match(rows()[2], /For another price, add a line of your own with this name\./);
  await ui.press('Add a line');
  const boxes = ui.p.$$('.zest-new-lines .zest-confirm input');
  ui.type(boxes[0], 'Delivery'); ui.type(boxes[2], '20');
  ui.buttons('Add it').pop().click();
  ui.at('zest-create').click();   // at once, before the other one is off the screen
  await ui.settle();
  assert.equal(ui.of('zest_create').length, 0, 'not made at a total nobody saw');
  assert.match(ui.review(), /The total is another one now\. Look at it, then press again\./);
  assert.equal(ui.words(ui.p.$('.zest-totals')), 'Total $26.00');
  ui.at('zest-create').click();
  await ui.settle();
  assert.deepEqual(JSON.parse(ui.of('zest_create')[0].estimate).line_items.map((l) => l.description), ['Lamp', 'Delivery'], 'the server puts the business\'s own on, not the screen');

  ui = await reviewed({ ...asks, zest_parse: ok({ ...one, tax: { rows: [{ label: 'VAT 10% on $96.50', amount: 9.65 }], total: 106.15 } }) }, { cfg: { house: '1' } });
  assert.equal(ui.words(ui.p.$('.zest-totals')), 'VAT 10% on $96.50: $9.65Total $106.15');
  ui = await reviewed({ ...asks, zest_parse: ok({ ...one, house: [{ description: 'Delivery', sub_description: '', quantity: 1 }], estimate: { ...one.estimate, line_items: [{ description: 'Lamp', quantity: 2, unit_price: null }] } }) }, { cfg: { house: '1', permissions: { view_pricing: '' } } });
  assert.deepEqual(rows(), ['Lampx 2', 'DeliveryYour business puts this on every estimate.x 1'], 'without a price for somebody who sees none');

  ui = open({ ...asks, zest_lines_again: (f) => ok({ line_items: JSON.parse(f.estimate).line_items, warnings: [], ...(f.for ? {} : { house: own }) }) }, { cfg: { house: '1' } });
  await ui.settle();
  ui.type(ui.at('zest-number'), '1003');
  await ui.read('two lamps');
  await ui.press('Change the lines');
  await ui.press('Quantity');
  ui.type(ui.p.$('.zest-new-lines .zest-confirm input'), '3');
  ui.buttons('Use it').pop().click();
  await ui.settle();
  assert.equal(ui.of('zest_lines_again')[0].for, '3', 'the server knows which estimate they go on');
  assert.equal(ui.words(ui.p.$('.zest-totals')), 'Total $9.00', 'and says what comes with them there');
  await ui.press('Make a new one instead');
  await ui.settle();
  assert.ok(!('for' in ui.of('zest_lines_again')[1]), 'a new one is worked out again');
  assert.equal(ui.words(ui.p.$('.zest-totals')), 'Total $99.50');
});

test('a line that was left out is put on again, or read once more with a word that helps', async () => {
  const left = [{ text: 'purple things', reason: 'No catalog match' }, { description: 'Laminator', quantity: 2, reject_reason: 'Not sold here' }];
  const ui = await reviewed({ zest_parse: ok({ ...READ, rejected: left }), zest_lines_again: (f) => ok({ line_items: JSON.parse(f.estimate).line_items, warnings: [] }),
    zest_left_out: [ok({ lines: [], why: 'It is still not clear what this is.', warnings: [] }), ok({ lines: [{ description: 'Purple shade', quantity: 1, unit_price: 9 }], why: '', warnings: [] })] });
  await ui.press('Put it on', ui.p.$$('.zest-leftout')[1]);
  assert.match(ui.review(), /5 lines/);
  assert.equal(ui.p.$$('.zest-leftout').length, 1);
  const one = ui.p.$('.zest-leftout');
  await ui.press('Read it again', one);
  assert.equal(ui.of('zest_left_out').length, 0, 'first the word that helps, if there is one');
  await ui.press('Read it again', one);
  assert.match(ui.words(one), /still not clear/);
  one.querySelector('input').value = 'a shade';
  await ui.press('Read it again', one);
  assert.equal(ui.of('zest_left_out')[1].word, 'a shade');
  assert.match(ui.review(), /6 lines/);
  assert.equal(ui.p.$$('.zest-leftout').length, 0);
});

test('something put on that nobody has a price for asks for it; money coming off keeps its sign', async () => {
  const left = [{ text: 'swing hung', reason: 'Not in your price list.' }, { text: 'discount $50', description: 'Discount $50', unit_price: -50, is_discount: true, reason: 'It reads like money coming off.' }];
  const ui = await reviewed({ zest_parse: ok({ ...READ, rejected: left }), zest_lines_again: (f) => ok({ line_items: JSON.parse(f.estimate).line_items.map((l) => ({ ...l, unit_price: l.unit_price || 0 })), warnings: [] }) });
  await ui.press('Put it on', ui.p.$$('.zest-leftout')[1]);
  assert.equal(ui.p.$('.zest-new-lines .zest-confirm'), null, 'it has its price');
  assert.match(ui.review(), /Discount \$50-\$50\.00/);
  await ui.press('Put it on', ui.p.$('.zest-leftout'));
  assert.match(ui.words(ui.p.$('.zest-new-lines .zest-confirm')), /^The new price/);
  ui.type(ui.p.$('.zest-new-lines .zest-confirm input'), '60');
  await ui.press('Use it');
  assert.match(ui.review(), /swing hung\$60\.00/);
});

test('a line without a price does not lose the estimate: its price is typed, or the rest is saved', async () => {
  const bare = no({ code: 'no_price', message: 'No price yet: Free sample.', lines: [{ at: 3, name: 'Free sample' }] });
  const again = (f) => ok({ line_items: JSON.parse(f.estimate).line_items, warnings: [] });
  let ui = await reviewed({ zest_create: [bare, ok({ number: '1005', row_id: 5 })], zest_lines_again: again });
  ui.at('zest-create').click();
  await ui.settle();
  assert.match(ui.words(ui.p.$('.zest-new-acts')), /No price yet: Free sample\.Type the priceSave without that line/);
  await ui.press('Type the price');
  ui.type(ui.p.$('.zest-new-lines .zest-confirm input'), '12');
  await ui.press('Use it');
  ui.at('zest-create').click();
  await ui.settle();
  assert.equal(JSON.parse(ui.of('zest_create')[1].estimate).line_items[3].unit_price, 12);

  ui = await reviewed({ zest_create: [bare, ok({ number: '1006', row_id: 6 })], zest_lines_again: again });
  ui.at('zest-create').click();
  await ui.settle();
  await ui.press('Save without that line');
  await ui.settle();
  const est = JSON.parse(ui.of('zest_create')[1].estimate);
  assert.deepEqual(est.line_items.map((l) => l.description), ['Lamp', 'Repair visit', 'Money off']);
  assert.equal(est.rejected[est.rejected.length - 1].description, 'Free sample', 'it is kept with what was left out');
});

/* ---- whose it is */

test('without a billing system an earlier estimate fills what is missing, and nothing that was typed', async () => {
  const found = { number: 'EST-0003', when: '12/1/2026', customer: { name: 'Riley Example', email: 'riley@example.com', phone: '555-0100', street: '14 Example Lane', city: 'Elsewhere', state: 'OR', zip: '99999' } };
  const ui = await reviewed({ zest_known_here: ok({ found }) }, { cfg: { billing: '' } });
  await ui.settle(400);
  assert.equal(ui.of('zest_search_clients').length, 0);
  assert.equal(ui.words(ui.p.$('.zest-new-found')), 'Riley Example, from estimate #EST-0003: riley@example.com, 555-0100, 14 Example Lane, ORUse this');
  await ui.press('Use this');
  assert.deepEqual(['email', 'phone', 'street', 'city', 'zip'].map((k) => ui.who(k).value), ['riley@example.com', '555-0100', '14 Example Lane', 'Sampletown', '00001']);
  assert.equal(ui.words(ui.p.$('.zest-new-found')), '');
});

test('the customer can be typed and corrected before it is saved, and goes with it', async () => {
  const ui = await reviewed({ zest_create: ok({ number: '1001', row_id: 7 }) });
  assert.equal(ui.who('name').value, 'Riley Example');
  ui.type(ui.who('email'), ' riley@example.com ');
  ui.type(ui.who('name'), "Riley O'Example");
  ui.at('zest-create').click();
  await ui.settle();
  const est = JSON.parse(ui.of('zest_create')[0].estimate);
  assert.deepEqual([est.customer_name, est.customer_email, est.customer.name, est.customer.email, est.customer.city], ["Riley O'Example", 'riley@example.com', "Riley O'Example", 'riley@example.com', 'Sampletown']);
});

test('a customer who was picked is the customer: their number goes with it, and a contact that is kept is said to be on file', async () => {
  const ui = open({ zest_parse: ok(READ), zest_create: ok({ number: '1001', row_id: 7 }) });
  await ui.settle();
  ui.p.win.ZESTNew.pick({ id: 501, city: 'Springfield', state: 'NY', withheld: true, has_email: true, has_phone: true }, 'Alex Example');
  assert.match(ui.words(ui.at('zest-pick')), /^For Alex Example, Springfield, NY/);
  await ui.read('two lamps');
  assert.match(ui.review(), /Your customer already: Alex Example, Springfield, NY/);
  assert.match(ui.review(), /email on file · phone on file/);
  assert.equal(ui.who('email').placeholder, 'On file');
  ui.at('zest-create').click();
  await ui.settle();
  const est = JSON.parse(ui.of('zest_create')[0].estimate);
  assert.deepEqual([est.billing_cust_id, est.customer.name, est.customer.email], ['501', 'Alex Example', '']);
  assert.equal(ui.of('zest_search_clients').length, 0, 'nobody is looked for: it is settled');
});

test('a lead that is put in the box takes the place of the customer who was picked, never of the words', async () => {
  const ui = open({ zest_parse: ok(READ) });
  await ui.settle();
  ui.p.win.ZESTNew.pick({ id: 501, city: 'Springfield' }, 'Alex Example');
  ui.type(ui.at('zest-input'), 'two lamps');
  ui.type(ui.at('zest-number'), '1031');
  ui.at('zest-widget').dispatchEvent(new ui.p.win.Event('zest_compose'));
  assert.deepEqual([ui.words(ui.at('zest-pick')), ui.at('zest-number').value, ui.at('zest-input').value], ['', '', 'two lamps']);
});

test('after a reading the customer is looked up: their own address is taken, a like name is only asked about', async () => {
  const found = { id: 77, fname: 'Riley', lname: 'Example', city: 'Sampletown', state: 'NY', email: 'riley@example.com' };
  let ui = await reviewed({ zest_search_clients: ok({ results: [{ ...found, auto_fill: true }] }) });
  await ui.settle(50);
  assert.match(ui.review(), /Your customer already: Riley Example/);
  ui = await reviewed({ zest_search_clients: ok({ results: [found] }) });
  await ui.settle(50);
  assert.match(ui.review(), /Is this one of your customers\?/);
  assert.equal(ui.p.$('.zest-picked'), null);
  await ui.press('Use');
  assert.match(ui.review(), /Your customer already: Riley Example/);
  await ui.press('Not them');
  assert.equal(ui.p.$('#zest-preview .zest-picked'), null);
  ui = await reviewed({ zest_search_clients: ok({ results: [{ ...found, fname: 'Morgan' }, { ...found, id: 78, fname: 'Blake' }] }) });
  await ui.settle(50);
  assert.doesNotMatch(ui.review(), /Morgan/);
  await ui.press('2 customers have a name like this. See who');
  assert.match(ui.review(), /Morgan Example/);
});

/* ---- made once, and opened */

test('one press, one estimate; a refusal is said under the button and it can be pressed again; then the estimate opens', async () => {
  const ui = await reviewed({ zest_create: [no('It needs an email address.'), ok({ number: '1002', row_id: 12 })] });
  const go = ui.at('zest-create');
  go.click(); go.click(); go.click();
  await ui.settle();
  assert.equal(ui.of('zest_create').length, 1);
  assert.equal(ui.words(ui.at('zest-create-say')), 'It needs an email address.');
  assert.ok(!go.disabled);
  go.click();
  await ui.settle();
  assert.equal(ui.of('zest_create').length, 2);
  assert.equal(ui.of('zest_create')[1].job, '9', 'the reading goes with it');
  assert.equal(ui.of('zest_line_edits_load')[0].id, '12');
  assert.match(ui.words(ui.p.$('.zest-sheet')), /Estimate #1002 is made\. Check it, approve it, then send it\./);
  assert.equal(ui.at('zest-input').value, '', 'the box is free for the next one');
  assert.ok(!ui.at('zest-box').hidden);
});

test('an answer that was lost is asked for again, with the same reading', async () => {
  const ui = await reviewed({ zest_create: ['lost', no({ code: 'busy', message: 'Being saved.' }), ok({ number: '1002', row_id: 12 })] });
  ui.at('zest-create').click();
  await ui.settle(8000);
  assert.deepEqual(ui.of('zest_create').map((f) => f.job), ['9', '9', '9']);
  assert.match(ui.words(ui.p.$('.zest-sheet')), /#1002 is made/);
});

test('without a reading on the site a lost answer is not asked for again by itself', async () => {
  const ui = await reviewed({ zest_parse: ok({ ...READ, job: 0 }), zest_create: 'lost' });
  ui.at('zest-create').click();
  await ui.settle(30000);
  assert.equal(ui.of('zest_create').length, 1);
  assert.match(ui.words(ui.at('zest-create-say')), /may have been made\. Look at Open/);
});

test('an estimate without prices is saved only after a yes, where the server asks for one', async () => {
  const ui = await reviewed({ zest_create: (f) => (f.zero_ok === '1' ? ok({ number: '1003', row_id: 3 }) : no({ code: 'ask_zero', message: 'No line has a price. Save it without prices?' })) });
  ui.at('zest-create').click();
  await ui.settle();
  assert.match(ui.words(ui.at('zest-create-say')), /^No line has a price\. Save it without prices\? Save without prices$/);
  ui.at('zest-create-yes').click();
  await ui.settle();
  assert.deepEqual(ui.of('zest_create').map((f) => f.zero_ok), [undefined, '1']);
  assert.match(ui.words(ui.p.$('.zest-sheet')), /#1003 is made\. Check it, approve it, then send it\./, 'this one has prices on its lines');
});

test('an administrator says whose estimate it is; anybody else is not asked', async () => {
  const people = ok({ people: [{ id: 5, name: 'Me', initials: 'ME' }, { id: 6, name: 'Casey Example', initials: 'CE' }, { id: 7, name: 'No Initials', initials: '' }] });
  let ui = await reviewed({ zest_assignables: people, zest_create: ok({ number: '1004', row_id: 4 }) }, { cfg: { isAdminTier: 1 } });
  const sel = ui.p.$('.zest-whose select');
  assert.deepEqual(sel.children.map(ui.words), ['Mine', 'Casey Example (CE)']);
  sel.value = '6';
  sel.dispatchEvent(new ui.p.win.Event('change'));
  ui.at('zest-create').click();
  await ui.settle();
  assert.equal(ui.of('zest_create')[0].for_user, '6');
  ui = await reviewed();
  assert.equal(ui.p.$('.zest-whose'), null);
});

/* ---- photos */

test('photos are shown, one can be left out, they are sent one by one, and go to the reader with what was typed', async () => {
  let k = 0;
  const ui = open({ zest_photo: () => ok({ url: 'https://example.com/p' + (++k) + '.jpg' }), zest_enqueue_parse: ok({ job: 9 }), zest_job_status: [ok({ status: 'running', progress: { stage: 'pricing' } }), ok({ status: 'done', result: READ })] });
  await ui.settle();
  const box = ui.at('zest-file');
  box.files = [new File(['a'], 'a.heic'), new File(['b'], 'b.jpg'), new File(['c'], 'c.jpg')];
  box.dispatchEvent(new ui.p.win.Event('change'));
  assert.equal(ui.words(ui.p.$('.zest-upload span')), '3 photos chosen');
  assert.equal(ui.p.$$('.zest-shot').length, 3);
  ui.p.$$('.zest-shot-out')[1].click();
  assert.equal(ui.words(ui.p.$('.zest-upload span')), '2 photos chosen');
  ui.type(ui.at('zest-input'), 'for Riley Example');
  ui.at('zest-parse').click();
  await ui.settle(20);
  assert.equal(ui.of('zest_photo').length, 2);
  assert.equal(ui.of('zest_enqueue_parse')[0].text, 'for Riley Example');
  assert.equal(ui.of('zest_enqueue_parse')[0]['images[]'], 'https://example.com/p2.jpg');
  await ui.settle(1100);
  assert.match(ui.said(), /^Working out the prices… 0:01$/, 'how long it has been stands beside it');
  await ui.settle(3000);
  assert.equal(ui.words(ui.p.$('.zest-totals')), 'Total $348.73');
});

test('a photo that cannot be sent stops there, says why, and is not sent a second time once it went through', async () => {
  let n = 0;
  const ui = open({ zest_photo: () => (++n === 2 ? no('Type the items instead.') : ok({ url: 'https://example.com/' + n + '.jpg' })), zest_enqueue_parse: ok({ job: 9 }), zest_job_status: ok({ status: 'queued' }) });
  await ui.settle();
  ui.at('zest-file').files = [new File(['a'], 'a.jpg'), new File(['b'], 'b.jpg')];
  ui.at('zest-file').dispatchEvent(new ui.p.win.Event('change'));
  ui.at('zest-parse').click();
  await ui.settle();
  assert.equal(ui.said(), 'Type the items instead.');
  assert.equal(ui.of('zest_enqueue_parse').length, 0);
  assert.ok(!ui.at('zest-parse').disabled);
  ui.at('zest-parse').click();
  await ui.settle();
  assert.equal(ui.of('zest_photo').length, 3, 'only the one that was missing');
  assert.equal(ui.of('zest_enqueue_parse').length, 1);
});

/* ---- nothing typed is lost, and nothing lands where it does not belong */

test('a reading that fails leaves the words in the box and says why', async () => {
  const ui = open({ zest_parse: no({ message: 'The Ai did not answer.', job: 9 }) });
  await ui.settle();
  await ui.read('two lamps');
  assert.equal(ui.said(), 'The Ai did not answer.');
  assert.equal(ui.at('zest-input').value, 'two lamps');
  assert.equal(ui.of('zest_reading_away')[0].job, '9', 'said here, so no card says it again');
});

test('on a weak signal the same reading is asked for again under the same key', async () => {
  const ui = open({ zest_parse: ['lost', 'lost', ok(READ)] });
  await ui.settle();
  await ui.read('two lamps');
  await ui.settle(6000);
  const keys = ui.of('zest_parse').map((f) => f.key);
  assert.equal(keys.length, 3);
  assert.equal(new Set(keys).size, 1);
  assert.match(keys[0], /^[0-9a-f]{32}$/);
  assert.match(ui.review(), /4 lines/);
});

test('the words stand in the box again after the page was loaded again', async () => {
  const m = new Map(), store = { getItem: (k) => (m.has(k) ? m.get(k) : null), setItem: (k, v) => m.set(k, v), removeItem: (k) => m.delete(k) };
  let ui = open({}, { store });
  await ui.settle();
  ui.type(ui.at('zest-input'), 'three lamps for Casey');
  ui = open({}, { store });
  await ui.settle();
  assert.equal(ui.at('zest-input').value, 'three lamps for Casey');
});

test('a long text is read in the background, and another can be started meanwhile: the first one then waits as a card', async () => {
  const card = { job: 9, status: 'done', name: 'Riley Example', items: 4, when: 'now' };
  let ready = false;
  const ui = open({ zest_enqueue_parse: ok({ job: 9 }), zest_job_status: () => (ready ? ok({ status: 'done', result: READ, reading: card }) : ok({ status: 'running', reading: { ...card, status: 'running' } })),
    zest_readings: () => ok({ readings: ui && ui.of('zest_enqueue_parse').length ? [ready ? card : { ...card, status: 'running' }] : [] }) });
  await ui.settle();
  await ui.read('lamp '.repeat(400));
  assert.equal(ui.of('zest_parse').length, 0);
  assert.ok(!ui.at('zest-more').hidden);
  ui.at('zest-more').click();
  await ui.settle();
  assert.equal(ui.at('zest-input').value, '');
  assert.match(ui.words(ui.at('zest-cards')), /Being readRiley Example/);
  assert.equal(ui.words(ui.p.$('.zest-w-count')), '1', 'the tab says that one waits');
  ready = true;
  await ui.settle(9000);
  assert.match(ui.words(ui.at('zest-cards')), /Ready to look at/);
  assert.ok(ui.at('zest-preview').hidden, 'it never takes the screen by itself');
  await ui.press('Open', ui.at('zest-cards'));
  assert.match(ui.review(), /4 lines/);
});

test('a reading that waits is opened, put aside with what was changed, and put away only after a yes', async () => {
  const card = { job: 4, status: 'done', name: 'Riley Example', items: 4, when: 'now' };
  const ui = open({ zest_readings: ok({ readings: [card] }), zest_job_status: ok({ status: 'done', result: READ, reading: card }) });
  await ui.settle();
  await ui.press('Open', ui.at('zest-cards'));
  assert.ok(ui.at('zest-cards').hidden, 'the one on the screen is not listed too');
  ui.type(ui.who('email'), 'riley@example.com');
  await ui.press('Put it aside');
  assert.equal(JSON.parse(ui.of('zest_reading_keep')[0].estimate).customer.email, 'riley@example.com');
  assert.ok(!ui.at('zest-box').hidden);
  await ui.press('Dismiss');
  assert.equal(ui.of('zest_reading_away').length, 0);
  await ui.press('Yes, put it away');
  assert.equal(ui.of('zest_reading_away')[0].job, '4');
  assert.ok(ui.at('zest-cards').hidden);
});

test('changes that could not be kept hold the review on the screen', async () => {
  const card = { job: 4, status: 'done', name: 'Riley Example', items: 4, when: 'now' };
  const ui = open({ zest_readings: ok({ readings: [card] }), zest_job_status: ok({ status: 'done', result: READ, reading: card }), zest_reading_keep: no('No.') });
  await ui.settle();
  await ui.press('Open', ui.at('zest-cards'));
  ui.type(ui.who('email'), 'riley@example.com');
  await ui.press('Put it aside');
  assert.match(ui.review(), /could not be kept on the site just now/);
  assert.equal(ui.who('email').value, 'riley@example.com');
});

/* ---- the estimate it is for */

test('a number that was typed: one without a price gets the lines, one of somebody else is refused', async () => {
  let ui = open({ zest_for_number: ok({ state: 'mine', id: 31, number: '1031', customer: 'Riley Example', priced: false, word: 'Not sent', when: '' }), zest_parse: ok(READ), zest_put_lines: ok({ number: '1031', row_id: 31 }) });
  await ui.settle();
  ui.type(ui.at('zest-number'), '#1031');
  await ui.read('two lamps');
  assert.equal(ui.of('zest_parse')[0].for_id, '31');
  assert.match(ui.review(), /These lines go on estimate #1031\./);
  await ui.press('Put it on #1031');
  assert.equal(ui.of('zest_create').length, 0);
  assert.deepEqual([ui.of('zest_put_lines')[0].id, ui.of('zest_put_lines')[0].job, ui.of('zest_put_lines')[0].over], ['31', '9', '']);
  ui = open({ zest_for_number: ok({ state: 'not_yours', number: '1031', message: 'Estimate #1031 is somebody else’s.' }) });
  await ui.settle();
  ui.type(ui.at('zest-number'), '1031');
  await ui.read('two lamps');
  assert.match(ui.words(ui.at('zest-named')), /somebody else/);
  assert.equal(ui.of('zest_parse').length, 0);
});

test('one that has prices is changed as it was said, looked at first, and written with one press', async () => {
  const mine = { state: 'mine', id: 31, number: '1031', customer: 'Riley Example', priced: true, total: 200 };
  const change = { job: 9, id: 31, number: '1031', confirm_hash: 'c1', said: ['Lamp: 2 to 3'], was: { total: 200, lines: 1 }, total: 300, preview: { line_items: [{ description: 'Lamp', quantity: 3, unit_price: 100 }] } };
  const ui = open({ zest_for_number: ok(mine), zest_enqueue_parse: ok({ job: 9 }), zest_job_status: ok({ status: 'done', result: change }), zest_line_edits_load: ok({ ...SHEET, may_say: true }), zest_update: ['lost', ok({ message: 'Changed.' })] });
  await ui.settle();
  ui.type(ui.at('zest-number'), '1031');
  await ui.read('three lamps');
  assert.equal(ui.of('zest_enqueue_parse').length, 0, 'they see which one it is before anything is read');
  assert.match(ui.words(ui.at('zest-named')), /Estimate #1031: Riley Example · \$200\.00/);
  ui.at('zest-parse').click();
  await ui.settle();
  assert.deepEqual([ui.of('zest_enqueue_parse')[0].mode, ui.of('zest_enqueue_parse')[0].instruction, ui.of('zest_enqueue_parse')[0].estimate_id], ['modify', 'three lamps', '31']);
  const box = ui.p.$('.zest-said-change');
  assert.match(ui.words(box), /This is what changesLamp: 2 to 3\$200\.00 \$300\.00/);
  assert.equal(ui.of('zest_update').length, 0, 'nothing is written before the button');
  await ui.press('Make this change');
  await ui.settle(4000);
  assert.deepEqual(ui.of('zest_update').map((f) => [f.confirm_hash, f.job]), [['c1', '9'], ['c1', '9']]);
  assert.match(ui.words(ui.p.$('.zest-sheet')), /Changed\./);
});

test('a number in the words is asked about, and a customer’s estimate that waits for prices is offered', async () => {
  const mine = { state: 'mine', id: 31, number: '1031', customer: 'Riley Example', priced: false };
  let ui = open({ zest_for_number: ok(mine), zest_parse: ok(READ) });
  await ui.settle();
  await ui.read('Estimate 1031, two lamps');
  assert.match(ui.words(ui.at('zest-asks')), /Is this for estimate #1031 \(Riley Example\)\?/);
  await ui.press('Yes');
  assert.equal(ui.of('zest_parse')[0].for_id, '31');
  ui = await reviewed({ zest_parse: ok({ ...READ, estimate: { ...READ.estimate, customer: { name: 'Riley Example', email: 'riley@example.com' } } }), zest_waiting: ok({ estimates: [{ id: 31, number: '1031', when: '1/5/2026', place: 'Sampletown' }] }), zest_put_lines: ok({ number: '1031', row_id: 31 }) });
  await ui.settle(50);
  assert.match(ui.review(), /Is this for estimate #1031 \(1\/5\/2026, Sampletown\)\? It has no price yet\./);
  await ui.press('Yes, put it there');
  await ui.press('Put it on #1031');
  assert.equal(ui.of('zest_put_lines')[0].id, '31');
  assert.equal(ui.of('zest_put_lines')[0].bill, undefined);
});

test('one that stands only in the billing system gets the lines there, and opens as what it is', async () => {
  const ui = await reviewed({ zest_parse: ok({ ...READ, estimate: { ...READ.estimate, customer: { name: 'Riley Example', email: 'riley@example.com' } } }), zest_waiting: ok({ estimates: [{ id: 0, bill: '5001', number: '6001', when: '1/5/2026', place: 'Sampletown' }] }), zest_put_lines: ok({ number: '6001', row_id: 0, bill: '5001', message: 'The lines are on estimate #6001 now.' }) });
  await ui.settle(50);
  await ui.press('Yes, put it there');
  assert.match(ui.review(), /These lines go on estimate #6001\./);
  await ui.press('Put it on #6001');
  assert.equal(ui.of('zest_put_lines')[0].bill, '5001');
  assert.match(ui.words(ui.at('zest-asks')), /The lines are on estimate #6001 now\./);
  assert.deepEqual(ui.of('zest_bv_load').map((f) => [f.kind, f.id]), [['estimate', '5001']]);
  assert.equal(ui.of('zest_line_edits_load').length, 0);
});

test('which words name an estimate', () => {
  const { mentioned } = open().p.win.ZESTNew._;
  assert.deepEqual(['estimate 1031 three lamps', 'for est. #1031', '#1031 lamps', 'Estimate EST-0012: lamps', 'estimate number 1031'].map(mentioned), ['1031', '1031', '1031', 'EST-0012', '1031']);
  assert.deepEqual(['1031 Example Street, two lamps', 'an estimate for 12 lamps', 'the best 500 lamps', 'call 555-0142'].map(mentioned), ['', '', '', '']);
});

/* ---- several in one text */

test('where one estimate ends and the next begins', () => {
  const { split } = open().p.win.ZESTMany;
  const parts = (t) => copy(split(t)).map((p) => [p.number, p.text]);
  assert.deepEqual(parts('#1031 two lamps\nblack\n#1032 a shelf'), [['1031', 'two lamps\nblack'], ['1032', 'a shelf']]);
  assert.deepEqual(parts('Estimate 1031:\ntwo lamps\n\nestimate EST-0012 - a shelf'), [['1031', 'two lamps'], ['EST-0012', 'a shelf']]);
  assert.deepEqual(parts('Alex Example, two lamps\n---\nCasey Example, a shelf'), [['', 'Alex Example, two lamps'], ['', 'Casey Example, a shelf']]);
  assert.deepEqual(parts('#1031 two lamps\n#1032 a shelf\n#1031 and a lid'), [['1031', 'two lamps\nand a lid'], ['1032', 'a shelf']], 'the same number twice is one estimate');
  assert.deepEqual(parts('1031 Example Street\ntwo lamps\n1032 Example Street\na shelf'), [], 'house numbers part nothing');
  assert.deepEqual(parts('#1031 two lamps'), []);
  assert.equal(split(Array.from({ length: 14 }, (x, i) => '#' + (2000 + i) + ' a lamp').join('\n')).length, 14, 'none is dropped');
});

test('more than ten in one text: ten are read, the others and those that were not taken in stay in the box', async () => {
  let n = 0;
  const ui = open({ zest_for_number: ok({ state: 'none', number: '' }), zest_enqueue_parse: () => (++n === 2 ? no('Wait a minute.') : ok({ job: n })) });
  await ui.settle();
  await ui.read(Array.from({ length: 12 }, (x, i) => '#' + (2000 + i) + ' lamp ' + i).join('\n'));
  await ui.press('Yes, 12 estimates');
  await ui.settle(80);
  assert.equal(ui.of('zest_enqueue_parse').length, 10);
  assert.equal(ui.at('zest-input').value, '#2001\nlamp 1\n---\n#2010\nlamp 10\n---\n#2011\nlamp 11');
  assert.match(ui.words(ui.at('zest-asks')), /At most 10 are read at a time\. The other 2 are still in the box: press again for them\./);
  assert.deepEqual(copy(ui.p.win.ZESTMany.split(ui.at('zest-input').value)).map((p) => [p.number, p.text]), [['2001', 'lamp 1'], ['2010', 'lamp 10'], ['2011', 'lamp 11']], 'and are read apart again');
});

test('several are read apart, stand together, and are made one after the other after a yes', async () => {
  let readings = [];
  const R = (job, name) => ({ job, status: 'done', group: 'g', name, items: 1, when: 'now', number: '' });
  const ui = open({ zest_enqueue_parse: () => ok({ job: ui.of('zest_enqueue_parse').length }), zest_readings: () => ok({ readings }), zest_job_status: (f) => ok({ status: 'done', result: { ...READ, job: +f.job }, reading: R(+f.job, 'x') }),
    zest_create: [no('It needs an email address.'), ok({ number: '1005', row_id: 5 })] });
  await ui.settle();
  await ui.read('Riley Example, two lamps\n---\nCasey Example, a shelf');
  assert.match(ui.words(ui.at('zest-asks')), /This looks like 2 estimates\. Read them one by one\?/);
  assert.equal(ui.of('zest_enqueue_parse').length, 0);
  readings = [R(2, 'Casey Example'), R(1, 'Riley Example')];
  await ui.press('Yes, 2 estimates');
  const asked = ui.of('zest_enqueue_parse');
  assert.deepEqual(asked.map((f) => f.text), ['Riley Example, two lamps', 'Casey Example, a shelf']);
  assert.equal(asked[0].group, asked[1].group);
  assert.notEqual(asked[0].key, asked[1].key);
  assert.equal(ui.at('zest-input').value, '');
  const box = ui.p.$('.zest-many');
  assert.match(ui.words(box), /^2 estimates together.*Riley Example.*Casey Example/, 'as they were written');
  await ui.press('Make all 2');
  assert.match(ui.words(box), /Make these 2 estimates now\? 2 you have not looked at\. Nothing is sent to a customer\./);
  assert.equal(ui.of('zest_create').length, 0);
  await ui.press('Yes, make them');
  await ui.settle(50);
  assert.equal(ui.of('zest_create').length, 2, 'one that fails does not stop the next');
  assert.match(ui.words(box), /It needs an email address\. Open it to put that right\./);
  assert.match(ui.words(box), /Estimate #1005 is made\./);
  assert.match(ui.words(box), /1 of 2 are made/);
});

/* ---- several, with photos */

const POOL = ['a', 'b', 'c'].map((n) => ({ url: 'https://example.com/' + n + '.jpg', thumb: 'https://example.com/t-' + n, gone: false }));
const url = (n) => 'https://example.com/' + n + '.jpg';
/** Three readings of one group that came with three photos, on the screen. */
async function withPhotos(answers = {}, over = {}) {
  const R = (job, name, more = {}) => ({ job, status: 'done', group: 'abcdef01', name, items: 1, when: 'now', number: '', pool: copy(POOL), given: [], read: [], ...more });
  const ui = open({ zest_readings: ok({ readings: [R(3, 'Alex Example', over[3]), R(2, 'Casey Example', over[2]), R(1, 'Riley Example', over[1])] }), zest_job_status: (f) => ok({ status: 'done', result: { ...READ, job: +f.job }, reading: R(+f.job, 'x') }),
    zest_reading_photos: (f) => ok({ given: [] }), ...answers });
  await ui.settle();
  const cards = ui.p.$$('.zest-many .zest-reading');
  return { ...ui, cards, line: (i) => ui.words(cards[i].querySelector('.zest-pool summary')), tap: async (i, n) => { cards[i].querySelectorAll('.zest-shot-pick')[n].click(); await ui.settle(); } };
}

test('several with photos: the question says what becomes of the photos, they are sent once, and each reading knows them', async () => {
  let k = 0;
  const ui = open({ zest_photo: () => ok({ url: 'https://example.com/p' + (++k) + '.jpg' }), zest_enqueue_parse: ok({ job: 1 }) });
  await ui.settle();
  ui.at('zest-file').files = [new File(['a'], 'a.jpg'), new File(['b'], 'b.jpg')];
  ui.at('zest-file').dispatchEvent(new ui.p.win.Event('change'));
  await ui.read('Riley Example, two lamps\n---\nCasey Example, a shelf');
  assert.match(ui.words(ui.at('zest-asks')), /This looks like 2 estimates\. Read them one by one\? Your photos go with them: afterwards you tap which one belongs to which\./);
  assert.equal(ui.of('zest_photo').length, 0, 'nothing is sent before the answer');
  await ui.press('Yes, 2 estimates');
  await ui.settle(50);
  assert.equal(ui.of('zest_photo').length, 2);
  const asked = ui.of('zest_enqueue_parse');
  assert.equal(asked.length, 2);
  for (const f of asked) { assert.equal(f['pool[]'], 'https://example.com/p2.jpg'); assert.equal(f['images[]'], undefined, 'nobody reads a photo that was not given'); }
  assert.equal(ui.at('zest-input').value, '');
  assert.equal(ui.p.$$('#zest-shots .zest-shot').length, 0);
});

test('a photo that cannot be sent stops several too: nothing is read and everything stays in the box', async () => {
  const ui = open({ zest_photo: no('Send a JPEG or a PNG.') });
  await ui.settle();
  ui.at('zest-file').files = [new File(['a'], 'a.jpg')];
  ui.at('zest-file').dispatchEvent(new ui.p.win.Event('change'));
  await ui.read('Riley Example, two lamps\n---\nCasey Example, a shelf');
  await ui.press('Yes, 2 estimates');
  assert.equal(ui.said(), 'Send a JPEG or a PNG.');
  assert.equal(ui.of('zest_enqueue_parse').length, 0);
  assert.ok(ui.at('zest-input').value && ui.p.$$('#zest-shots .zest-shot').length === 1 && !ui.at('zest-parse').disabled);
});

test('a tap gives a photo to an estimate and takes it back; the count is always the right one', async () => {
  const ui = await withPhotos();
  assert.equal(ui.line(0), 'Photos for this estimate: 0 of 3 selected');
  await ui.tap(0, 1);
  await ui.tap(0, 2);
  assert.equal(ui.line(0), 'Photos for this estimate: 2 of 3 selected');
  assert.equal(ui.line(1), 'Photos for this estimate: 0 of 3 selected');
  const thumb = ui.cards[0].querySelectorAll('.zest-shot-pick')[1];
  assert.equal(thumb.getAttribute('aria-pressed'), 'true');
  assert.equal(ui.cards[1].querySelectorAll('.zest-shot-pick')[1].getAttribute('aria-label'), 'Photo 2, on another estimate');
  await ui.tap(0, 1);
  assert.equal(ui.line(0), 'Photos for this estimate: 1 of 3 selected');
  const sent = ui.of('zest_reading_photos');
  assert.equal(sent.length, 3);
  assert.deepEqual([sent[2].job, sent[2]['photos[]']], ['1', url('c')]);
});

test('quick taps go one after the other, and the last one has the last word', async () => {
  const waits = [];
  const ui = await withPhotos({ zest_reading_photos: () => new Promise((done) => waits.push(() => done(ok({ given: [] })))) });
  await ui.tap(0, 0); await ui.tap(0, 1); await ui.tap(0, 0);
  assert.equal(ui.of('zest_reading_photos').length, 1, 'the first one is still on its way');
  waits[0](); await ui.settle();
  assert.equal(ui.of('zest_reading_photos').length, 2);
  assert.equal(ui.of('zest_reading_photos')[1]['photos[]'], url('b'));
  waits[1](); await ui.settle();
  assert.equal(ui.of('zest_reading_photos').length, 2);
});

test('a tap that could not be kept says so, and counts all the same when the estimate is made here', async () => {
  const ui = await withPhotos({ zest_reading_photos: no('That could not be kept on the site just now. Tap again in a moment.'), zest_create: ok({ number: '1005', row_id: 5 }) });
  await ui.tap(1, 0);
  assert.match(ui.words(ui.cards[1]), /That could not be kept on the site just now/);
  await ui.press('Make all 3');
  await ui.press('Yes, make them');
  await ui.settle(50);
  assert.deepEqual(ui.of('zest_create').map((f) => JSON.parse(f.estimate).image_urls), [[], [url('a')], []]);
});

test('photos that nobody was given are asked about before all are made', async () => {
  const ui = await withPhotos({ zest_create: ok({ number: '1005', row_id: 5 }) }, { 2: { given: [url('b')] } });
  const asked = () => ui.words(ui.p.$('.zest-many .zest-confirm-q'));
  await ui.press('Make all 3');
  assert.match(asked(), /2 photos are on none of them\. Without an estimate they stay in your Media\./);
  await ui.press('Cancel');
  assert.equal(ui.of('zest_create').length, 0);
  await ui.tap(0, 0);
  await ui.press('Make all 3');
  assert.match(asked(), /One photo is on none of them\. Without an estimate it stays in your Media\./);
  await ui.press('Cancel');
  await ui.tap(2, 2);
  await ui.press('Make all 3');
  assert.doesNotMatch(asked(), /on none of them/);
  await ui.press('Yes, make them');
  await ui.settle(50);
  assert.deepEqual(ui.of('zest_create').map((f) => JSON.parse(f.estimate).image_urls), [[url('a')], [url('b')], [url('c')]]);
});

test('one that is on an estimate already is not asked about', async () => {
  const pool = copy(POOL).map((p) => ({ ...p, gone: true }));
  const ui = await withPhotos({}, { 1: { pool }, 2: { pool }, 3: { pool } });
  await ui.press('Make all 3');
  assert.doesNotMatch(ui.words(ui.p.$('.zest-many .zest-confirm-q')), /on none of them/);
});

test('the review of one has its photos too, and they go with the estimate that is made there', async () => {
  const ui = await withPhotos({ zest_create: ok({ number: '1005', row_id: 5 }) }, { 1: { given: [url('a')] } });
  await ui.press('Open', ui.cards[0]);
  const strip = ui.p.$('#zest-preview .zest-pool');
  assert.equal(ui.words(strip.querySelector('summary')), 'Photos for this estimate: 1 of 3 selected');
  strip.querySelectorAll('.zest-shot-pick')[2].click();
  await ui.settle();
  assert.equal(ui.words(strip.querySelector('summary')), 'Photos for this estimate: 2 of 3 selected');
  assert.equal(ui.p.$$('.zest-many .zest-shot-pick')[2].getAttribute('aria-label'), 'Photo 3, on another estimate', 'the ones that wait know it');
  ui.at('zest-create').click();
  await ui.settle();
  assert.deepEqual(JSON.parse(ui.of('zest_create')[0].estimate).image_urls, [url('a'), url('c')]);
});

test('a photo that a card has is read only when it is asked for, after a yes', async () => {
  const ui = await withPhotos({}, { 1: { given: [url('a')], read: [url('a')] } });
  const button = (i) => ui.buttons('Read its photos too', ui.cards[i])[0];
  assert.ok(button(0).hidden, 'read already');
  assert.ok(button(1).hidden, 'it has none');
  await ui.tap(1, 1);
  assert.ok(!button(1).hidden);
  button(1).click();
  assert.match(ui.words(ui.cards[1]), /What was changed on it since it was read is replaced\./);
  assert.ok(!ui.of('zest_reading_photos').some((f) => f.read));
  await ui.press('Yes, read it again', ui.cards[1]);
  const read = ui.of('zest_reading_photos').filter((f) => f.read === '1');
  assert.deepEqual(read.map((f) => [f.job, f['photos[]']]), [['2', url('b')]]);
});

test('without an Ai no card offers to read a photo, and several without photos have no such line', async () => {
  const R = (job) => ({ job, status: 'done', group: 'g', name: 'Riley Example', items: 1, when: 'now', number: '' });
  const ui = open({ zest_readings: ok({ readings: [R(2), R(1)] }) });
  await ui.settle();
  assert.equal(ui.p.$$('.zest-pool').length, 0);
  await ui.press('Make all 2');
  assert.doesNotMatch(ui.words(ui.p.$('.zest-many')), /photo/i);
});
