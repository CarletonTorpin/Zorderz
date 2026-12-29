/*
 * Estimates' "Add measurements" (assets/js/measurements.js) on a small stand-in page: the lead is looked for first, a choice is
 * asked only when there is one to make, the block is shown before anything is written, and one press writes it once.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/mini-dom.mjs';

const ONE = { ref: 'row:12', lead: { state: 'one', words: 'They go on its lead.', leads: [], make: null } };
const CHOOSE = { ref: 'row:12', lead: { state: 'choose', words: 'Which one is it?', leads: [{ id: '501', words: 'Doors (Morgan Example)' }, { id: '502', words: 'Windows <b>now</b>' }], make: { ok: true, words: 'For the one contact named Morgan Example.' } } };
const SEEN = { note: '=== block ===\n1. Widget [36 x 48 in] × 2', token: 'a'.repeat(32), lines: 1, warnings: ['Check it.'] };
const good = (data) => ({ success: true, data });

function open(answers, its = { id: 12 }) {
  const sent = [], photos = [];
  const p = page({ globals: { zestWidget: {} } });
  const h = (tag, cls, text) => { const e = p.doc.createElement(tag); if (cls) { e.className = cls; } if (text !== undefined) { e.textContent = text; } return e; };
  const kit = {
    h,
    btn: (label, cls, fn) => { const b = h('button', 'zest-btn ' + cls, label); b.addEventListener('click', fn); return b; },
    note: (parent, text, cls) => { const n = h('div', 'zest-note ' + (cls || ''), text); parent.appendChild(n); return n; },
    post: async (action, data) => { sent.push({ action, ...data }); const a = answers[data.step || action]; return typeof a === 'function' ? a(data) : a; },
    errText: (r) => (r && r.data && r.data.message) || 'no',
  };
  p.win.ZESTPhotos = { send: async (f) => { photos.push(f); return good({ url: 'https://example.com/' + f }); } };
  p.run('zorderz-apps/apps/estimate/assets/js/measurements.js');
  const out = h('div', 'out');
  p.doc.body.appendChild(out);
  const press = (words) => p.$$('button').find((b) => b.textContent === words).click();
  const start = async () => { p.win.ZESTMeasure.open(out, its, kit); await p.after(5); };
  return { p, out, sent, photos, press, start, steps: () => sent.map((s) => s.step || s.action), notes: () => p.$$('.zest-note').map((n) => n.textContent), button: (w) => p.$$('button').find((b) => b.textContent === w) };
}

test('its lead is looked for first; the words are shown as a block, and one press puts that on the lead', async () => {
  const ui = open({ check: good(ONE), preview: good(SEEN), apply: good({ added: true, message: 'They are on the lead.' }) });
  await ui.start();
  assert.deepEqual([ui.steps(), ui.notes()], [['check'], ['They go on its lead.']]);
  ui.press('See it first');
  assert.match(ui.notes().join(' '), /Type the measurements/);
  ui.p.$('textarea').value = 'two widgets';
  ui.press('See it first');
  await ui.p.after(5);
  assert.equal(ui.p.$('pre').textContent, SEEN.note);
  assert.deepEqual(ui.steps(), ['check', 'preview'], 'nothing is written yet');
  ui.press('Add to the lead');
  ui.press('Add to the lead');
  await ui.p.after(5);
  assert.deepEqual(ui.sent.at(-1), { action: 'zest_add_measurements', id: 12, step: 'apply', token: SEEN.token, text: 'two widgets', choice: '' });
  assert.deepEqual([ui.steps().filter((s) => s === 'apply').length, ui.notes()], [1, ['They are on the lead.']]);
});

test('without a lead to put them on, nothing is asked for', async () => {
  const ui = open({ check: { success: false, data: { message: 'No CRM is connected.' } } });
  await ui.start();
  assert.deepEqual([ui.notes(), ui.p.$$('textarea').length], [['No CRM is connected.'], 0]);
});

test('a choice is needed before it can be added, and the words of a lead are text', async () => {
  const ui = open({ check: good(CHOOSE), preview: good(SEEN), apply: good({ message: 'Done.' }) });
  await ui.start();
  assert.deepEqual(ui.p.$$('.zest-measure-lead').map((l) => l.textContent), ['Doors (Morgan Example)', 'Windows <b>now</b>', 'Make its lead now For the one contact named Morgan Example.']);
  ui.p.$('textarea').value = 'two widgets';
  ui.press('See it first');
  await ui.p.after(5);
  assert.ok(ui.button('Add to the lead').disabled);
  assert.match(ui.notes().join(' '), /Choose the lead above first\./);
  const radio = ui.p.$$('input').filter((i) => i.type === 'radio')[2];
  radio.dispatchEvent(new ui.p.win.CustomEvent('change'));
  assert.ok(!ui.button('Add to the lead').disabled);
  assert.doesNotMatch(ui.notes().join(' '), /Choose the lead above first\./);
  ui.press('Add to the lead');
  await ui.p.after(5);
  assert.equal(ui.sent.at(-1).choice, 'new');
});

test('photos are sent one after the other and read for this estimate only', async () => {
  let asked = 0;
  const ui = open({ check: good({ ...ONE, ref: 'doc:901' }), zest_enqueue_parse: good({ job: 7 }), zest_job_status: () => good({ status: ++asked < 2 ? 'running' : 'done' }), preview: good(SEEN) }, { doc: '901' });
  await ui.start();
  const files = ui.p.$$('input').find((i) => i.type === 'file');
  files.files = ['a.jpg', 'b.jpg'];
  ui.press('See it first');
  for (let i = 0; i < 4; i++) { await ui.p.after(1600); }
  const job = ui.sent.find((s) => s.action === 'zest_enqueue_parse');
  assert.deepEqual([ui.photos, job.mode, job.for, [...job.images]], [['a.jpg', 'b.jpg'], 'measure', 'doc:901', ['https://example.com/a.jpg', 'https://example.com/b.jpg']]);
  const see = ui.sent.at(-1);
  assert.deepEqual([see.step, see.job, see.doc], ['preview', 7, '901']);
  assert.equal(ui.p.$('pre').textContent, SEEN.note);
});

test('a refusal is said and it can be pressed again; a late answer to other words is not shown', async () => {
  let n = 0;
  const ui = open({ check: good(ONE), preview: (d) => (d.text === 'late' ? new Promise((r) => setTimeout(() => r(good({ ...SEEN, note: 'LATE' })), 50)) : good(SEEN)), apply: () => (++n === 1 ? { success: false, data: { message: 'Press it again.' } } : good({ message: 'Done.' })) });
  await ui.start();
  ui.p.$('textarea').value = 'late';
  ui.press('See it first');
  ui.p.$('.zest-measure').remove();
  await ui.p.after(80);
  assert.equal(ui.p.$('pre'), null, 'closed meanwhile');
  await ui.start();
  ui.p.$('textarea').value = 'two';
  ui.press('See it first');
  await ui.p.after(5);
  ui.press('Add to the lead');
  await ui.p.after(5);
  assert.ok(ui.notes().includes('Press it again.'));
  ui.press('Add to the lead');
  await ui.p.after(5);
  assert.deepEqual(ui.notes(), ['Done.']);
});

test('the document view offers it for an estimate that only the billing system has, with the real screens around it', async () => {
  const sent = [];
  const doc = (over) => ({ kind: 'estimate', id: '901', number: '1042', row_id: 0, archived: false, customer: { name: 'Robin Example' }, lines: [], rights: {}, totals: null, notes: '', ...over });
  const views = [doc({}), doc({ row_id: 5 }), doc({ archived: true }), doc({ kind: 'invoice' })];
  const p = page({ globals: { zdzData: {}, zestWidget: { ajaxurl: '/ajax', nonce: 'n' }, fetch: async (url, o) => {
    const f = Object.fromEntries(o.body);
    sent.push(f);
    return { text: async () => JSON.stringify({ success: true, data: f.action === 'zest_bv_load' ? views.shift() : CHOOSE }) };
  } } });
  p.run('zorderz/assets/js/zdz-kit.js').run('zorderz-apps/apps/estimate/assets/js/measurements.js').run('zorderz-apps/apps/estimate/assets/js/dashboard.js');
  const button = () => p.$$('button').filter((b) => b.textContent === 'Add measurements');
  p.win.ZESTDash.openDocument('estimate', { id: '901' });
  await p.after(20);
  button()[0].click();
  await p.after(20);
  button()[0].click();
  await p.after(20);
  assert.equal(p.$$('.zest-measure').length, 1, 'a second press draws it anew');
  const ask = sent.filter((f) => f.action === 'zest_add_measurements').at(-1);
  assert.deepEqual([ask.doc, ask.step, ask.id], ['901', 'check', undefined]);
  for (let i = 0; i < 3; i++) {
    p.win.ZESTDash.openDocument('estimate', { id: '901' });
    await p.after(20);
    assert.equal(button().length, 0);
  }
});
