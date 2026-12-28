/*
 * A photo of a long run's measurement sheet, in Prep's field measurements (sections.js with photo.js): the shipped scripts
 * run whole over Prep's own page, opened the way a person opens them.
 *
 *   - the panels read are added in the page's order, under the photo and what is written on it, and nothing is saved by that;
 *   - a panel the reader was not sure of is ticked, one with a number missing is typed, and the whole is compared, before any
 *     of it is saved; the server is told that it was;
 *   - what was typed while the page was read stays, and a reply for another section, or a closed window, is dropped.
 *
 * Run: node --test tests/js/prep-run-photo.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { prep, PLAN } from './support/prep-page.mjs';

const SHEET = {
  transcription: '12 tall\n24, 42, 20',
  panels: [{ h: 12, w: 24, qty: 2, label: 'by the post', check: false }, { h: 12, w: 42, qty: 1, label: '', check: true }, { h: 12, w: '', qty: 1, label: '', check: true }],
  questions: 2, reader: { via: 'hub', said: 'Read by the hub.' },
};
const FILE = '#zprep-sec-panel .zprep-ph-file';
const said = (s) => s.$('.zprep-sec-photo .zprep-io-msg').textContent;
const say = (s) => s.$('.zprep-sec-msg').textContent;
const field = (s, i, k) => s.$(`#zprep-sec-panel [data-p="${k}"][data-i="${i}"]`);
const widths = (s) => s.$$('#zprep-sec-panel [data-p="w"]').map((e) => e.value);

/** A customer's job, planned, with its field measurements open on a new run. */
async function open(answers = {}, more = {}) {
  const s = prep({
    jobs: [{ lead_id: 77, customer: 'Example Co', estimate_number: '1001' }], ...more,
    answers: {
      zprep_parse_measurements: () => ({ parsed: { customer: {}, measurements: [{ kind: 'lamp', qty: 1, width_in: 12, height_in: 24, shape: 'rectangle', color: 'grey' }] }, notes: [] }),
      zprep_compute_cuts: () => PLAN, zprep_section_list: () => ({ sections: [], grace_in: 6 }), zprep_section_save: () => ({ ok: true, id: 1 }), zprep_section_transcribe: () => SHEET, ...answers,
    },
  });
  await s.ready;
  await s.press('.zprep-w-atc-card');
  await s.after(5000);
  await s.press('#zprep-w-compute');
  await s.press('#zprep-w-deliverables .zprep-sec-open');
  await s.press('#zprep-sec-panel [data-a="new"]');
  return s;
}

test('the panels on the sheet are added under the photo, in the order they are written', async () => {
  const s = await open();
  await s.type('[data-f="run_height_in"]', 12);
  await s.type('[data-f="notes"]', 'the 24 is by the gate');
  await s.pick(FILE, 'sheet.jpg');
  assert.deepEqual(s.of('zprep_section_transcribe'), [{ images: ['data:image/jpeg;base64,AAAA'], lead_id: '77', source_job: '1001', run_length_in: '', run_height_in: '12', hint: 'the 24 is by the gate' }]);
  assert.deepEqual(widths(s), ['24', '42', ''], 'the blank row is gone, the one that could not be read keeps its place');
  assert.deepEqual([field(s, 0, 'qty').value, field(s, 0, 'label').value], ['2', 'by the post']);
  assert.equal(said(s), 'Read 3 panels. 2 need a look, marked below. Compare each panel with the photo. Read by the hub.');
  assert.equal(s.$('.zprep-sec-written').textContent, 'On the page: 12 tall\n24, 42, 20');
  assert.equal(s.$('#zprep-sec-panel .zprep-ph-shelf').children.length, 1);
  assert.deepEqual(s.$$('.zprep-sec-check').map((e) => e.children[0].textContent), ['Panel 2: check it against the photo.', 'Panel 3: a number could not be read. Type it from the sheet.']);
  assert.deepEqual(s.of('zprep_section_save'), []);
});

test('nothing read from a photo is saved before a person has looked at it', async () => {
  const s = await open();
  await s.pick(FILE, 'sheet.jpg');
  const save = '#zprep-sec-panel [data-a="save"]';
  await s.press(save);
  assert.equal(say(s), '2 panels read from the photo still need a look: type the missing number, or tick Checked.');
  await s.tick('[data-ok][data-i="1"]');
  assert.deepEqual(s.$$('.zprep-sec-check').map((e) => /is-answered/.test(e.className)), [true, false]);
  await s.type(field(s, 2, 'w'), 20);
  assert.deepEqual(s.$$('.zprep-sec-check').map((e) => /is-answered/.test(e.className)), [true, true]);
  await s.press(save);
  assert.equal(say(s), 'Compare each panel with the photo, then tick that you have.');
  assert.deepEqual(s.of('zprep_section_save'), []);
  await s.tick('[data-sure]');
  await s.press(save);
  const [sent] = s.of('zprep_section_save');
  assert.deepEqual([sent.source, sent.photo_checked, sent.lead_id], ['photo', '1', '77']);
  assert.deepEqual(sent.panels, [{ h: '12', w: '24', qty: '2', label: 'by the post', note: '' }, { h: '12', w: '42', qty: '1', label: '', note: '' }, { h: '12', w: '20', qty: '1', label: '', note: '' }]);
});

test('two sheets make one run, and the second is compared too', async () => {
  const s = await open();
  await s.pick(FILE, 'one.jpg');
  await s.tick('[data-sure]');
  await s.type(field(s, 1, 'w'), 41);
  s.answers.zprep_section_transcribe = () => ({ transcription: '9', panels: [{ h: 12, w: 9, qty: 1, label: '', check: false }], reader: {} });
  await s.pick(FILE, 'two.jpg');
  assert.deepEqual(widths(s), ['24', '41', '', '9'], 'what was put right stays');
  assert.equal(s.$('[data-sure]').checked, false);
  assert.equal(s.$('#zprep-sec-panel .zprep-ph-shelf').children.length, 2);
  assert.equal(s.$('.zprep-sec-written').textContent, 'On the page: 12 tall\n24, 42, 20\n9');
});

test('typed by hand, nothing is said of a photo', async () => {
  const s = await open();
  await s.type(field(s, 0, 'h'), 12);
  await s.type(field(s, 0, 'w'), 24);
  assert.equal(s.$('[data-sure]'), null);
  await s.press('#zprep-sec-panel [data-a="save"]');
  assert.deepEqual(['source' in s.of('zprep_section_save')[0], s.of('zprep_section_save')[0].panels.length], [false, 1]);
});

test('a reply that comes too late is dropped, and a failure says why', async () => {
  let land;
  const s = await open({ zprep_section_transcribe: () => new Promise((r) => { land = r; }) });
  await s.pick(FILE, 'sheet.jpg');
  assert.equal(said(s), 'Reading the page. It can take up to a minute…');
  await s.type(field(s, 0, 'w'), 7);
  await s.press('#zprep-sec-panel [data-a="add"]');   // the form is drawn again meanwhile: the reading goes on
  land(SHEET);
  await s.after(5);
  assert.deepEqual(widths(s), ['7', '24', '42', '']);
  await s.pick(FILE, 'again.jpg');
  await s.press('#zprep-sec-panel [data-a="close"]');
  assert.equal(s.$('#zprep-sec-panel').hidden, false, 'what was typed is not thrown away by one press');
  await s.press('#zprep-sec-panel [data-a="close"]');
  land(SHEET);
  await s.after(5);
  assert.equal(widths(s).length, 4);
  const t = await open({ zprep_section_transcribe: () => ({ fail: 'The photo could not be read. The site’s Ai is busy right now. Type the measurements instead.' }) });
  await t.pick(FILE, 'sheet.jpg');
  assert.equal(said(t), 'The photo could not be read. The site’s Ai is busy right now. Type the measurements instead.');
  assert.deepEqual([widths(t).length, t.$('[data-sure]')], [1, null]);
});

test('no reader here: no button', async () => {
  const s = await open({}, { data: { shop: { photo: false, runPhoto: false, sends: false, takes: true, to: 'the office' } } });
  assert.equal(s.$(FILE), null);
  assert.equal(widths(s).length, 1);
});
