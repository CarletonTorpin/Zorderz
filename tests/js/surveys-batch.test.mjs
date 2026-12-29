/*
 * Surveys widget: one press of Run batch, step by step, and what its lines say (assets/js/widget-logic.js).
 *
 *   node --test tests/js/surveys-batch.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const L = createRequire(import.meta.url)('../../zorderz-apps/apps/surveys/assets/js/widget-logic.js');

/** The site's answer to one step. */
const answer = (more) => ({
  batch: 'b1', done: false, resumed: false, processed: 0, total: 40, fetched: 60, created: 0, stats: {}, lookup_failed: 0,
  source: 'billing', as_of: '', why: '', days: 0, contacts: 'billing', lookup_why: '', back: false, ...more,
});
const run = (...answers) => answers.reduce((r, a) => L.addBatchStep(r, a), L.newBatchRun());
const COPY = { source: 'copy_stale', why: 'down', as_of: 'Dec 17, 7:30 AM', contacts: 'copy' };

test('it asks for the next step until the site says the batch is done', () => {
  const r = run(answer({ processed: 0 }));
  assert.equal(r.over, false);
  assert.equal(r.id, 'b1');
  L.addBatchStep(r, answer({ processed: 25 }));
  assert.equal(r.over, false);
  L.addBatchStep(r, answer({ processed: 40, done: true }));
  assert.equal(r.over, true);
  assert.equal(r.stuck, false);
});

test('an answer with no batch in it ends the press', () => {
  assert.equal(run({}).over, true);
  assert.equal(run(null).over, true);
});

test('a batch that does not move on is stuck after three such answers, and one that moves again is not', () => {
  const r = run(answer({ processed: 5 }), answer({ processed: 5 }), answer({ processed: 5 }));
  assert.equal(r.stuck, false);
  L.addBatchStep(r, answer({ processed: 6 }));
  assert.equal(r.stuck, false);
  L.addBatchStep(r, answer({ processed: 6 }));
  L.addBatchStep(r, answer({ processed: 6 }));
  assert.equal(r.stuck, false);
  L.addBatchStep(r, answer({ processed: 6 }));
  assert.equal(r.stuck, true);
  assert.equal(L.batchStuckText(r), 'The batch is not getting any further just now (6 of 40). Try again in a few minutes: Run batch goes on from there.');
});

test('the progress line', () => {
  assert.equal(L.batchProgress(run(answer({ processed: 12 }))), 'Looking up customers: 12 of 40\u2026');
  assert.equal(L.batchProgress(run(answer({ processed: 12, created: 1 }))), 'Looking up customers: 12 of 40, 1 follow-up opened\u2026');
  assert.equal(L.batchProgress(run(answer({ processed: 12, created: 3, source: 'copy' }))), 'Looking up customers (invoices from the site\'s own copy): 12 of 40, 3 follow-ups opened\u2026');
  assert.equal(L.batchProgress(run(answer({ processed: 1, ...COPY }))),
    'Looking up customers (invoices from the site\'s own copy as of Dec 17, 7:30 AM; the billing system is not answering): 1 of 40\u2026');
});

test('a batch that was waiting is said to be gone on with, for the whole press', () => {
  const r = run(answer({ processed: 12, resumed: true }), answer({ processed: 20 }));
  assert.equal(L.batchProgress(r), 'Going on with the batch that was waiting: 20 of 40\u2026');
});

test('why the billing system did not give the list, now and as it was', () => {
  for (const [why, now, past] of [
    ['down', 'the billing system is not answering', 'was not answering when the batch started'],
    ['refused', 'refused the request; its connection may need to be renewed', 'refused the request when the batch started'],
    ['not_connected', 'the billing system is not connected', 'was not connected when the batch started'],
    ['slow', 'too slow to answer', 'too slow to answer when the batch started'],
    ['error', 'answered with an error', 'answered with an error when the batch started'],
    ['a word this page does not know', 'the billing system is not answering', 'was not answering when the batch started'],
  ]) {
    assert.ok(L.batchProgress(run(answer({ ...COPY, why }))).includes(now), why);
    assert.ok(L.batchDoneText(run(answer({ ...COPY, why, done: true }))).includes(past), why);
  }
});

test('the last line of an ordinary batch', () => {
  assert.equal(L.batchDoneText(run(answer({ done: true }))), 'Batch done: no new follow-ups.');
  assert.equal(L.batchDoneText(run(answer({ done: true, created: 1 }))), 'Batch done: 1 follow-up opened.');
  assert.equal(L.batchDoneText(run(answer({ done: true, created: 4, source: 'copy' }))), 'Batch done: 4 follow-ups opened.');
  assert.equal(L.batchDoneText(run(answer({ done: true, created: 4, stats: { create_failed: 2 } }))),
    'Batch done: 4 follow-ups opened. 2 follow-ups could not be opened in the CRM; the next batch tries again.');
});

test('the last line says how old the list was, how far back it goes, and that the billing system came back', () => {
  assert.equal(L.batchDoneText(run(answer({ done: true, created: 2, ...COPY }))),
    'Batch done: 2 follow-ups opened. The invoice list was the site\'s own copy as of Dec 17, 7:30 AM (the billing system was not answering when the batch started); jobs paid since are not in it yet.');
  const t = L.batchDoneText(run(answer({ done: true, ...COPY, days: 120, back: true })));
  assert.ok(t.includes(' It goes back 120 days.'));
  assert.ok(t.endsWith(' The billing system answered again during this batch, so the next one asks it for the newest list.'));
});

test('customers nobody could be asked about: how many, why, and that they are not lost', () => {
  const said = (more) => L.batchDoneText(run(answer({ done: true, ...more }))).replace('Batch done: no new follow-ups. ', '');
  assert.equal(said({ lookup_failed: 1 }), '1 customer could not be looked up just now (the billing system could not be asked) and was left out of this batch; the next batch asks again.');
  assert.equal(said({ lookup_failed: 3, contacts: 'copy' }),
    '3 customers could not be looked up just now (not in the site\'s own copy, or no email there, and the billing system could not be asked) and were left out of this batch; the next batch asks again.');
  assert.ok(said({ lookup_failed: 2, contacts: 'copy', lookup_why: 'refused' }).endsWith('its connection may need to be renewed) and were left out of this batch; the next batch asks again once it is connected.'));
  assert.ok(said({ lookup_failed: 2, lookup_why: 'not_connected' }).includes('(the billing system is not connected)'));
  assert.equal(L.batchDoneText(run(answer({ done: true, lookup_why: 'refused' }))), 'Batch done: no new follow-ups.');
});

test('no line has a long dash or a provider\'s name in it', () => {
  const lines = ['down', 'refused', 'not_connected', 'slow', 'error'].flatMap((why) => [
    L.batchProgress(run(answer({ ...COPY, why }))),
    L.batchDoneText(run(answer({ done: true, ...COPY, why, days: 1, back: true, lookup_failed: 2, lookup_why: 'refused', stats: { create_failed: 1 } }))),
  ]);
  for (const s of lines) {
    assert.doesNotMatch(s, /[\u2013\u2014]|undefined|NaN|  /);
  }
});
