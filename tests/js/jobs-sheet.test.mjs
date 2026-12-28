/**
 * An opened job: what it says, its four parts, the note somebody is typing, where the customer came from, and the answers
 * that come late.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/jobs-dom.mjs';

const APP = 'zorderz-apps/apps/jobs/assets/js/';
const ok = (data) => ({ success: true, data });
const no = (message) => ({ success: false, data: { message } });
const job = (more = {}) => ({
  id: 12, kind: 'Install', status: 'in_progress', customer: 'Casey Example', business: '', address: '12 Example Street', phone: '(555) 555-0142', when: 'Fri Nov 27, 2 PM', ready: 'Ready since Thu Nov 26',
  stage: { stage: 'Cut', says: 'In the shop' }, source: { source: '', more: '', ask: false, can: true }, does: 'Sam Example', handed: 'Alex Example', words: 'Two shelves', media: [], notes: [], notes_on: '', notes_crm: true,
  scope: { estimate_num: '1001', lines: [{ name: 'Shelf <oak>', detail: 'Kitchen', size: '36 x 12', qty: 2, unit: '', total: null, mine: true }], total: null },
  project: { id: '01J8ZQ4T7M0000000000000001', code: 'PRJ-1' }, access: { notes: 'Side [gate code sealed]', sealed: [] }, history: [{ words: 'Job made.', by: 'Alex Example', when: 'Mon Nov 23' }], ...more,
});

function start(answers = {}, globals = {}) {
  const sheets = [];
  const p = page({
    scripts: [APP + 'job-sheet.js'],
    answers: { zjob_job_sheet: () => ok(job()), ...answers },
    globals: { zjobSheet: { ajaxurl: '/ajax', nonce: 'n1', words: {} }, addEventListener() {}, removeEventListener() {}, ...globals },
  });
  p.w.ZDZ = { ui: {
    money: (v) => '$' + Number(v).toFixed(2),
    sheet(o) {
      const el = p.doc.createElement('div');
      el.innerHTML = '<h2 class="zdz-sheet-title"></h2><div class="zdz-sheet-body">' + o.body + '</div>';
      const s = { el, body: el.querySelector('.zdz-sheet-body'), title: o.title, open: true, said: '', status(t) { s.said = t; }, close() { if (!s.open) { return; } s.open = false; p.doc.body.removeChild(el); if (o.onClose) { o.onClose(); } } };
      p.doc.body.appendChild(el);
      sheets.push(s);
      return s;
    },
  } };
  p.sheets = sheets;
  p.open = async (o, id = 12) => { const r = p.w.ZJOBSheet.open(id, o); await p.settle(); return r; };
  p.tab = (t) => p.click(p.doc.querySelector('.zjobs-tab[data-tab="' + t + '"]'));
  p.says = () => p.doc.querySelector('.zjobs').textContent;
  return p;
}

test('a job says who, when and what, and no price it was not given', async () => {
  const p = start();
  assert.equal(await p.open({}), true);
  assert.equal(p.doc.querySelector('.zdz-sheet-title').textContent, 'Casey Example');
  assert.match(p.says(), /Ready since Thu Nov 26.*In the shop.*Shelf <oak>.*\u00d7 2/);
  assert.equal(p.doc.querySelectorAll('.zjobs-line-a').length, 0);
  assert.equal(p.doc.querySelectorAll('.zjobs-sold .is-mine').length, 1);
  assert.equal(p.doc.querySelector('[href="tel:5555550142"]').textContent, '(555) 555-0142');
  await p.tab('history');
  assert.match(p.says(), /Job made\.Alex Example \u00b7 Mon Nov 23/);
  const priced = start({ zjob_job_sheet: () => ok(job({ scope: { estimate_num: '', lines: [{ name: 'Shelf', qty: 1, total: 40 }], total: 40 } })) });
  await priced.open({});
  assert.match(priced.says(), /\$40\.00.*Total\$40\.00/);
});

test('a job that is not shared says so, and a page without the sheet opens nothing', async () => {
  const p = start({ zjob_job_sheet: () => no('not_permitted') });
  await p.open({});
  assert.equal(p.doc.querySelector('[role="alert"]').textContent, 'This job is not shared with you.');
  assert.equal(p.doc.querySelectorAll('.zjobs-tab').length, 0);
  p.w.ZDZ = {};
  assert.equal(p.w.ZJOBSheet.open(12, {}), false);
});

test('a note that is typed stays through the other parts and a closed sheet, and is saved once', async () => {
  let given = [];
  const p = start({ zjob_job_note_add: (d) => { given.push(d); return ok({ ...job({ notes: [{ id: 3, by: 'You', when: 'now', words: d.words, team: !!d.team, crm: false, can_remove: true, answers: [] }] }), message: 'Saved.' }); } });
  await p.open({ tab: 'notes' });
  const box = () => p.doc.querySelector('#zjobs-words');
  box().value = 'Bring the ladder';
  await p.tab('history');
  await p.tab('notes');
  assert.match(p.doc.querySelector('.zjobs-form').innerHTML + p.doc.querySelector('.zjobs').textContent, /Bring the ladder/);
  box().value = 'Bring the long ladder';
  p.sheets[0].close();
  await p.open({ tab: 'notes' });
  assert.equal(box().textContent || box().value, 'Bring the long ladder');
  box().value = 'Bring the long ladder';
  const save = p.doc.querySelector('[data-do="note-save"]');
  save.dispatchEvent({ type: 'click', target: save, preventDefault() {}, stopPropagation() {} });
  await p.click(save);
  assert.equal(given.length, 1, 'a second press while it is on its way sends nothing');
  assert.equal(given[0].crm, '', 'a note that is not shared is not for the CRM');
  assert.match(p.says(), /Bring the long ladder/);
  assert.equal(box().textContent, '');
});

test('a note is removed on the second press', async () => {
  const note = { id: 3, by: 'Alex', when: 'now', words: 'Old words', team: true, crm: false, can_remove: true, answers: [] };
  const p = start({ zjob_job_sheet: () => ok(job({ notes: [note] })), zjob_job_note_remove: () => ok({ ...job(), message: 'Removed.' }) });
  await p.open({ tab: 'notes' });
  await p.click(p.doc.querySelector('[data-do="note-remove"]'));
  assert.equal(p.to('zjob_job_note_remove').length, 0);
  await p.click(p.doc.querySelector('[data-do="note-remove"]'));
  assert.equal(p.to('zjob_job_note_remove')[0].note, '3');
  assert.doesNotMatch(p.says(), /Old words/);
});

test('where the customer came from is asked after the page, and chosen from the list', async () => {
  const p = start({
    zjob_job_sheet: () => ok(job({ source: { source: '', more: '', ask: true, can: true } })),
    zjob_job_source: () => ok({ source: 'Fair', more: '' }),
    zjob_job_sources: () => ok({ names: ['Fair', 'Neighbor'], crm: true }),
    zjob_job_source_set: (d) => ok({ source: d.source, message: 'Saved.' }),
  });
  await p.open({});
  assert.equal(p.doc.querySelector('.zjobs-source').textContent, 'Fair');
  await p.click(p.doc.querySelector('[data-do="source"]'));
  assert.equal(p.doc.querySelector('.zjobs-name[aria-pressed="true"]').textContent, 'Fair');
  await p.click(p.doc.querySelectorAll('.zjobs-name')[1]);
  assert.equal(p.to('zjob_job_source_set')[0].source, 'Neighbor');
  assert.equal(p.doc.querySelector('.zjobs-source').textContent, 'Neighbor');
  assert.equal(p.sheets[1].open, false);
});

test('an answer for a job that is no longer open is dropped', async () => {
  let let1;
  const late = new Promise((r) => { let1 = r; });
  const p = start({ zjob_job_sheet: (d) => (d.id === '12' ? late : ok(job({ id: 13, customer: 'Riley Example' }))) });
  p.w.ZJOBSheet.open(12, {});
  await p.open({}, 13);
  let1(ok(job()));
  await p.settle();
  assert.equal(p.doc.querySelectorAll('.zdz-sheet-title').length, 1);
  assert.equal(p.doc.querySelector('.zdz-sheet-title').textContent, 'Riley Example');
});

test('the way to the Project is not offered where it was opened from', async () => {
  const p = start({}, { openApp() {} });
  await p.open({ project: '01J8ZQ4T7M0000000000000001' });
  assert.equal(p.doc.querySelector('[data-do="project"]'), null);
  p.sheets[0].close();
  await p.open({});
  assert.match(p.doc.querySelector('[data-do="project"]').textContent, /Open the project \u00b7 PRJ-1/);
});
