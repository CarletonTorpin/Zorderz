/*
 * Estimates' "Edit lines" (assets/js/dashboard.js, with the theme's kit) on a small stand-in page: a new price or quantity
 * is read in the business's own number format, shown in it, and sent with a decimal point. A business that writes "1,234.56"
 * sees and sends what it always did.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/mini-dom.mjs';

const EUROPE = { locale: 'de-DE', currencySign: '€', l10n: { decimal: ',', thousands: '.' } };
const STATES = { locale: 'en-US', currencySign: '$', l10n: { decimal: '.', thousands: ',' } };

/** One estimate open in the editor, "Edit lines" pressed. */
async function editor(zdzData, more = {}) {
  const sent = [];
  const answers = {
    zest_line_edits_load: { token: 't', base: 'b', from: 'billing', rights: { text: true, qty: true, price: true, add_remove: true }, lines: [{ name: 'Repair visit', description: 'one lamp', qty: '1.5', rate: '1234.5' }], ...more },
    zest_dep_check: { findings: [] }, zest_line_edits_save: { summary: [] },
  };
  const p = page({ globals: { zdzData, zestWidget: { ajaxurl: '/ajax', nonce: 'n' }, fetch: async (url, o) => {
    const f = Object.fromEntries(o.body);
    sent.push(f);
    return { text: async () => JSON.stringify({ success: true, data: answers[f.action] || {} }) };
  } } });
  p.run('zorderz/assets/js/zdz-kit.js').run('zorderz-apps/apps/estimate/assets/js/sheet.js').run('zorderz-apps/apps/estimate/assets/js/doc-changes.js').run('zorderz-apps/apps/estimate/assets/js/dashboard.js');
  p.win.ZESTDash.openEstimate(7);
  await p.after(10);
  const press = async (words) => { const b = p.$$('button').filter((x) => x.textContent === words).pop(); assert.ok(b, 'a button "' + words + '"'); b.click(); await p.after(10); };
  await press('Edit lines');
  const line = () => p.$('.zest-doc-line-nums').children.map((n) => n.textContent.replace(/\u00a0/g, ' '));
  /** Presses Quantity or Price, types, and presses Use it. What the page says about a figure it cannot read. */
  const change = async (what, typed) => {
    await press(what);
    const box = p.$$('.zest-confirm input').pop(), was = box.value;
    box.value = typed;
    await press('Use it');
    const open = box.isConnected, says = open ? p.$$('.zest-confirm .zest-note').map((n) => n.textContent) : [];
    if (open) { await press('Cancel'); }
    return { was, open, says };
  };
  return { p, sent, press, line, change };
}

test('a decimal comma: the boxes, the lines and the review are written with it, and a point is sent', async () => {
  const e = await editor(EUROPE);
  assert.deepEqual(e.line(), ['x 1,5', '€1.234,50', '€1.851,75'], 'how many, at what price, and what the line comes to');
  assert.deepEqual(await e.change('Price', '2.345,60'), { was: '1234,5', open: false, says: [] });
  assert.deepEqual(await e.change('Quantity', '2,25'), { was: '1,5', open: false, says: [] });
  assert.deepEqual(e.line(), ['x 2,25', '€2.345,60', '€5.277,60']);
  await e.press('Review & save (2)');
  assert.deepEqual(e.p.$$('.zest-list li').map((n) => n.textContent.replace(/\u00a0/g, ' ')), ['Line 1 (Repair visit): price €1.234,50 to €2.345,60', 'Line 1 (Repair visit): quantity 1,5 to 2,25']);
  await e.p.after(800);
  await e.press('Save');
  const save = e.sent.filter((f) => f.action === 'zest_line_edits_save');
  assert.equal(save.length, 1);
  assert.deepEqual(JSON.parse(save[0].changes), [{ type: 'rate', line: 0, to: '2345.60' }, { type: 'qty', line: 0, to: '2.25' }]);
});

test('an eighth and a third of something: a quantity has up to four places, a price its cents', async () => {
  for (const [who, typed, sent, bad] of [[STATES, ['1.125', '0.333'], ['1.125', '0.333'], ['1.12345', '.']], [EUROPE, ['1,125', '0,333'], ['1.125', '0.333'], ['1.125', '1,12345']]]) {
    const e = await editor(who);
    for (let i = 0; i < 2; i++) {
      assert.equal((await e.change('Quantity', typed[i])).open, false, typed[i]);
      assert.equal(e.line()[0], 'x ' + typed[i]);
      await e.press('Review & save (1)');
      await e.p.after(800);
      await e.press('Save');
      assert.equal(JSON.parse(e.sent.filter((f) => f.action === 'zest_line_edits_save').pop().changes)[0].to, sent[i]);
      await e.p.after(10);
      if (i === 0) { await e.press('Edit lines'); }
    }
    await e.press('Edit lines');
    for (const t of bad) { assert.equal((await e.change('Quantity', t)).open, true, t); }
    assert.equal((await e.change('Price', typed[0])).open, true, 'a price of ' + typed[0]);
  }
});

test('a change that got no answer: whoever opens the estimate reads what became of it', async () => {
  const e = await editor(STATES, { lost: 'It is there after all.' });
  assert.match(e.p.$('[role="status"]').textContent, /^It is there after all\.$/);
  assert.equal((await editor(STATES)).p.$('[role="status"]'), null, 'and nothing when there was none');
});

test('a decimal comma: "1234,50" is never 123450, and a figure with two readings stays in its box with an example', async () => {
  const e = await editor(EUROPE);
  await e.change('Price', '1234,50');
  assert.equal(e.line()[1], '€1.234,50');
  await e.change('Price', '1.250');
  assert.equal(e.line()[1], '€1.250,00');
  for (const typed of ['1,234', '1,234.50', 'x', '']) { assert.deepEqual(await e.change('Price', typed), { was: '1234,5', open: true, says: ['Type it like 1.234,50.'] }, typed); }
  for (const typed of ['1.000', '1,5,5']) { assert.deepEqual(await e.change('Quantity', typed), { was: '1,5', open: true, says: ['Type it like 1,5.'] }, typed); }
  assert.deepEqual(e.line(), ['x 1,5', '€1.250,00', '€1.875,00']);
});

test('a decimal point: a comma only ever stands between thousands', async () => {
  const e = await editor(STATES);
  assert.deepEqual(e.line(), ['x 1.5', '$1,234.50', '$1,851.75']);
  assert.deepEqual(await e.change('Price', '$2,345.60'), { was: '1234.5', open: false, says: [] });
  assert.equal(e.line()[1], '$2,345.60');
  assert.deepEqual(await e.change('Quantity', '1,000'), { was: '1.5', open: false, says: [] });
  assert.equal(e.line()[0], 'x 1000');
  for (const typed of ["1'234", 'x', '']) { assert.deepEqual(await e.change('Price', typed), { was: '1234.5', open: true, says: [] }, typed); }
  for (const typed of ['1234,50', '12,50', '1.234,50']) { assert.deepEqual(await e.change('Price', typed), { was: '1234.5', open: true, says: ['Type it like 1,234.50.'] }, typed); }
  assert.deepEqual(await e.change('Quantity', '1,5'), { was: '1.5', open: true, says: ['Type it like 1.5.'] });
  await e.change('Price', '12,34,567');
  assert.equal(e.line()[1], '$1,234,567.00');
});

test('a currency without cents takes and shows none', async () => {
  const e = await editor({ locale: 'en-US', currencySign: '¥', l10n: { decimal: '.', thousands: ',', minorDigits: 0 } });
  assert.deepEqual(await e.change('Price', '1234.50'), { was: '1234.5', open: true, says: ['Type it like 1,234.'] });
  await e.change('Price', '¥2,345');
  assert.equal(e.line()[1], '¥2,345');
});

test('a new line is read like a changed one, stands with the others before it is saved, and is reviewed with its figures', async () => {
  const e = await editor(EUROPE);
  await e.press('Add a line');
  const boxes = () => e.p.$$('.zest-confirm input, .zest-confirm textarea');
  boxes()[0].value = 'Delivery'; boxes()[2].value = 'two'; boxes()[3].value = '1.015,50';
  await e.press('Add it');
  assert.match(e.p.$('.zest-confirm .zest-note').textContent, /^The quantity does not look right\. Type it like 1,5\.$/);
  boxes()[2].value = '2,5';
  await e.press('Add it');
  assert.match(e.p.$('.is-added').textContent.replace(/\u00a0/g, ' '), /^Deliveryx 2,5€1\.015,50/);
  await e.press('Review & save (1)');
  assert.deepEqual(e.p.$$('.zest-list li').map((n) => n.textContent.replace(/\u00a0/g, ' ')), ['New line: Delivery, 2,5 x €1.015,50']);
  await e.p.after(800);
  await e.press('Save');
  assert.deepEqual(JSON.parse(e.sent.filter((f) => f.action === 'zest_line_edits_save')[0].changes), [{ type: 'add', name: 'Delivery', description: '', qty: '2.5', rate: '1015.50' }]);
});

test('a new line can be taken off again before it is saved', async () => {
  const e = await editor(STATES);
  await e.press('Add a line');
  e.p.$('.zest-confirm input').value = 'Delivery';
  await e.press('Add it');
  await e.press('Take it off again');
  assert.equal(e.p.$('.is-added'), null);
  assert.ok(!e.p.$$('button').some((b) => /^Review/.test(b.textContent)));
});

test('Enter in the box of one line does what "Use it" does', async () => {
  const e = await editor(STATES);
  await e.press('Quantity');
  const box = e.p.$$('.zest-confirm input').pop();
  box.value = '2';
  const ev = new e.p.win.Event('keydown', { bubbles: true, cancelable: true });
  ev.key = 'Enter';
  box.dispatchEvent(ev);
  await e.p.after(10);
  assert.deepEqual([box.isConnected, e.line()[0]], [false, 'x 2']);
});

const THREE = { paper: { number: '1001', to: [] }, words: {}, closing: 2, lines: [{ name: 'Lamp', description: '', qty: '2', rate: '45' }, { name: 'Delivery', description: '', qty: '1', rate: '45' }, { name: 'Thank you', description: '', qty: '1', rate: '0' }] };
const totals = (e) => e.p.$$('.zest-paper-sum dd').map((n) => n.textContent);
const hints = (e) => e.p.$$('.zest-hint').filter((n) => !n.hidden).map((n) => n.textContent);

test('the total moves with the changes before they are saved, and what it was stays to be seen', async () => {
  let e = await editor(STATES, { ...THREE, head: { total: 135, billing: true } });
  assert.deepEqual([totals(e), hints(e)], [['$135.00'], []]);
  await e.change('Quantity', '3');   // of the last line, which has no price
  assert.deepEqual(totals(e), ['$135.00'], 'a change that moves no money');
  await e.press('Stop editing');
  await e.press('Edit lines');
  e.p.$$('button').filter((b) => b.textContent === 'Quantity')[0].click();
  await e.p.after(10);
  e.p.$$('.zest-confirm input').pop().value = '3';
  await e.press('Use it');
  assert.deepEqual([totals(e), hints(e)], [['$135.00 $180.00'], []]);
  assert.equal(e.p.$('.zest-paper-sum s').textContent, '$135.00');
  await e.press('Stop editing');
  assert.deepEqual(totals(e), ['$135.00'], 'given up: as it stands');

  e = await editor(STATES, { ...THREE, head: { total: 162, billing: true } });   // with a tax
  assert.deepEqual(totals(e), ['$135.00', '$27.00', '$162.00']);
  e.p.$$('button').filter((b) => b.textContent === 'Remove this line')[1].click();
  await e.p.after(10);
  assert.deepEqual([totals(e), hints(e)], [['$135.00 $90.00', '$27.00', '$162.00'], ['The other amounts are worked out when you save.']]);

  e = await editor(STATES, { ...THREE, lines: THREE.lines.map((l) => ({ ...l, rate: null })), head: { total: null, billing: true } });
  await e.change('Quantity', '3');
  assert.deepEqual([totals(e), hints(e)], [[], []], 'nobody who sees no prices reads one');
});

test('a new line stands above the lines the business ends with, and each box opens under its own line', async () => {
  const e = await editor(STATES, { ...THREE, head: { total: 135, billing: true } });
  await e.press('Add a line');
  const boxes = e.p.$$('.zest-confirm input, .zest-confirm textarea');
  boxes[0].value = 'Shade'; boxes[3].value = '20';
  await e.press('Add it');
  const names = () => e.p.$$('.zest-doc-lines .zest-row-name').map((n) => n.textContent);
  assert.deepEqual(names(), ['Lamp', 'Shade', 'Delivery', 'Thank you']);
  assert.deepEqual(totals(e), ['$135.00 $155.00']);
  e.p.$$('button').filter((b) => b.textContent === 'Price')[1].click();
  await e.p.after(10);
  const box = e.p.$('.zest-doc-lines').children;
  assert.equal([...box].findIndex((n) => /zest-confirm/.test(n.className)), 3, 'under Delivery');
});

test('before the invoice: it opens at a new line, asks nobody why, and goes on to where the invoice is made', async () => {
  const sent = [], STATE = { word: 'Accepted', approved: 'yes', sent_on: '1/5/2027', accepted: 'Accepted 1/5/2027', email: '', needs_email: false, own_mail: true, by_text: true, tel: '701 555 0144', alone: true, invoice: { id: 0, number: '', url: '' }, fp: 'f', may: { approve: true, send: true, invoice: true, person: true } };
  const answers = {
    zest_line_edits_load: { token: 't', base: 'b', from: 'local', rights: { text: true, qty: true, price: true, add_remove: true }, lines: [{ name: 'Repair visit', description: '', qty: 1, rate: 95 }], head: { total: 95, billing: false }, paper: { number: 'EST-0001', to: ['Sam Example'] }, customer: { print: 'p', boxes: { name: 'Sam Example' } }, state: STATE },
    zest_line_edits_save: { summary: ['Line 2 added: Oil the hinges'], invoice: 'Invoice #1001 comes to $110.00 now.' }, zest_deposit_check: { findings: [] },
  };
  const p = page({ globals: { zdzData: STATES, zestWidget: { ajaxurl: '/ajax', nonce: 'n', solo: '1' }, fetch: async (url, o) => { const f = Object.fromEntries(o.body); sent.push(f); return { text: async () => JSON.stringify({ success: true, data: answers[f.action] || {} }) }; } } });
  p.run('zorderz/assets/js/zdz-kit.js').run('zorderz-apps/apps/estimate/assets/js/sheet.js').run('zorderz-apps/apps/estimate/assets/js/doc-changes.js').run('zorderz-apps/apps/estimate/assets/js/dashboard.js');
  p.doc.dispatchEvent(new p.win.CustomEvent('zdz_app_launch', { detail: { appId: 'estimate-creator', options: { estimate_id: 7, do: 'add' } } }));
  await p.after(30);
  const press = async (w) => { const b = p.$$('button').filter((x) => x.textContent === w).pop(); assert.ok(b, 'a button "' + w + '"'); b.click(); await p.after(10); };
  const boxes = p.$$('.zest-confirm input');
  assert.deepEqual([boxes[0].placeholder, boxes[1].value, boxes[2].value], ['Fix the shelf', '1', ''], 'the box for a new line stands open, and no price is made up');
  boxes[0].value = 'Oil the hinges';
  boxes[2].value = '15';
  await press('Add it');
  await press('Review & save (1)');
  assert.equal(p.$$('.zest-confirm input').length, 0, 'nobody else reads why');
  await p.after(800);
  await press('Save');
  await p.after(30);
  assert.equal(JSON.parse(sent.find((f) => f.action === 'zest_line_edits_save').changes)[0].name, 'Oil the hinges');
  const all = p.$('.zest-sheet').textContent.replace(/\u00a0/g, ' ');
  assert.match(all, /Saved\. Line 2 added: Oil the hinges\. Invoice #1001 comes to \$110\.00 now\.\s*Where it stands/, 'and that is where it goes on');
});
