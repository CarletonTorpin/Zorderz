/*
 * Prep's page, pressed: opening a job and what is done with it. A slow answer never lands on another job; a card that came
 * from billing opens by its own document; a job without measurements has them typed; another app can ask for a job; the
 * colour to cut; and "Finished".
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { prep, PLAN } from './support/prep-page.mjs';

const row = (o) => ({ kind: 'lamp', qty: 2, width_in: 12, height_in: 24, shape: 'rectangle', color: 'grey', ...o });
const LEADS = [
  { lead_id: 101, customer: 'Alex Example', estimate_number: '1001', install_fallback: null },
  { lead_id: 102, customer: 'Jordan Sample', estimate_number: '1002', install_fallback: null },
];
const BILL = { lead_id: 0, customer: 'Riley Sample', estimate_number: '2001', billing_only: true, billing_source: 'invoice', billing_note: 'Invoiced · not yet cut' };
const TYPED = { rows: [{ kind: 'lamp', qty: 3, width: 12, height: 24, color: '', notes: '' }], by: 'Alex', on: '3 Mar', version: 'v1', photo: false };
const KINDS = [{ id: 'lamp', label: 'Lamp', standard: false }, { id: 'lid', label: 'Lid', standard: true }];
const later = () => { let go; const p = new Promise((r) => { go = r; }); return { p, go }; };
const cards = (s) => s.$$('#zprep-w-atc-list .zprep-w-atc-card');
const shown = (s, id) => s.$(id).style.display !== 'none';
const text = (s, x) => { const e = s.$(x); return e ? e.textContent.replace(/\s+/g, ' ').trim() : null; };
const typedReply = (o) => ({ lead_id: 0, parsed: { measurements: [row({ qty: 3 })] }, typed: TYPED, can_type: true, ai: null, ...o });

test('a slow answer for the last job never lands on the job now open', async () => {
  const slow = later();
  const s = prep({ jobs: [...LEADS], answers: { zprep_parse_measurements: (f) => (f.lead_id === '101' ? slow.p : typedReply({ lead_id: 102, parsed: { measurements: [row({ qty: 7 })] } })), zprep_compute_cuts: () => PLAN } });
  await s.ready;
  await s.press(cards(s)[0]);
  await s.press('#zprep-w-reset');
  await s.press(cards(s)[1]);
  await s.after(5);
  assert.match(text(s, '#zprep-w-measurements'), /^7×/);
  slow.go(typedReply({ lead_id: 101, parsed: { measurements: [row({ qty: 1, width_in: 99 })] } }));
  await s.after(20);
  assert.match(text(s, '#zprep-w-measurements'), /^7×/, 'the sizes on the page are the open job\'s');
  await s.press('#zprep-w-compute');
  assert.equal(s.of('zprep_compute_cuts')[0].lead_id, '102');
  assert.equal(s.of('zprep_compute_cuts')[0].measurements[0].width_in, 12);
});

test('a plan asked for before another job was opened is dropped', async () => {
  const slow = later();
  const s = prep({ jobs: [...LEADS], answers: { zprep_parse_measurements: () => typedReply(), zprep_compute_cuts: () => slow.p } });
  await s.ready;
  await s.press(cards(s)[0]); await s.after(5);
  await s.press('#zprep-w-compute');
  await s.press('#zprep-w-reset');
  await s.press(cards(s)[1]); await s.after(5);
  slow.go(PLAN);
  await s.after(5);
  assert.equal(shown(s, '#zprep-w-plan'), false);
  assert.equal(shown(s, '#zprep-w-match'), true);
});

test('a tap on a card from billing opens the job behind that very document, once', async () => {
  const slow = later();
  const s = prep({ jobs: [BILL, LEADS[0]], answers: {
    zprep_lookup: () => slow.p,
    zprep_parse_measurements: () => typedReply({ lead_id: 105 }),
  } });
  await s.ready;
  await s.press(cards(s)[0]);
  assert.match(cards(s)[0].textContent, /Opening the job…/);
  await s.press(cards(s)[0]); await s.press(cards(s)[1]);
  assert.deepEqual(s.of('zprep_lookup'), [{ query: 'Riley Sample', card_ref: '2001', card_invoice: '1' }], 'neither a second tap nor another card opens a second job');
  assert.equal(s.of('zprep_parse_measurements').length, 0);
  slow.go({ source: 'crm', lead_id: 105, customer: { name: 'Casey Sample', estimate_number: '1005' }, notes: ['a note'], bill_name: 'Riley Sample' });
  await s.after(5);
  assert.equal(shown(s, '#zprep-w-match'), true);
  assert.match(text(s, '#zprep-w-customer'), /^Riley Sample ?On the CRM lead: Casey Sample ?Est #1005/, 'the name on the bill, and the lead\'s');
  const p = s.of('zprep_parse_measurements')[0];
  assert.deepEqual([p.lead_id, p.card_ref, p.card_invoice, p.origin_card, p.source_job], ['105', '2001', '1', '2001', '1005']);
});

test('one name is said once', async () => {
  const s = prep({ jobs: [BILL], answers: { zprep_lookup: () => ({ source: 'crm', lead_id: 105, customer: { name: 'riley  sample', estimate_number: '' }, notes: [] }), zprep_parse_measurements: () => typedReply() } });
  await s.ready; await s.press(cards(s)[0]); await s.after(5);
  assert.equal(/On the CRM lead/.test(text(s, '#zprep-w-customer')), false);
});

test('leads that only carry the customer\'s name are picked from, or passed over', async () => {
  const or = { number: '', invoice_number: '2001', job_key: 'inv:2001', customer_name: 'Riley Sample' };
  const s = prep({ jobs: [BILL], answers: { zprep_lookup: () => ({ source: 'crm_multi', query: 'Riley Sample', leads: [{ lead_id: 110, customer: 'Riley Sample', notes: ['x'] }], or }), zprep_parse_measurements: () => ({ fail: 'No measurement notes found.' }) } });
  await s.ready; await s.press(cards(s)[0]); await s.after(5);
  assert.match(text(s, '#zprep-w-select'), /1 lead found .*The card is invoice #2001\. Which of these is its lead\?/);
  await s.press('#zprep-w-select-none'); await s.after(5);
  assert.match(text(s, '#zprep-w-customer'), /Riley Sample ?Invoice #2001/);
  assert.equal(s.of('zprep_parse_measurements')[0].source_job, 'inv:2001');
});

test('an estimate and an invoice of one number are two jobs to pick from', async () => {
  const s = prep({ answers: {
    zprep_lookup: () => ({ source: 'billing', query: '1001', matches: [{ number: '1001', job_key: '1001', customer_name: 'Alex Example' }, { number: '', invoice_number: '1001', job_key: 'inv:1001', customer_name: 'Sam Sample' }] }),
    zprep_parse_measurements: () => typedReply(),
  } });
  await s.ready;
  await s.type('#zprep-w-search', '1001'); await s.press('#zprep-w-lookup-btn'); await s.after(5);
  assert.match(text(s, '#zprep-w-select'), /2 jobs found.*Alex Example ?Est #1001.*Sam Sample ?Invoice #1001/);
  await s.press(s.$$('.zprep-w-select-one')[1]); await s.after(5);
  assert.equal(s.of('zprep_parse_measurements')[0].source_job, 'inv:1001');
  assert.equal(s.of('zprep_parse_measurements')[0].card_ref, undefined);
});

test('several jobs on one sheet take the earliest install day', async () => {
  const line = (l) => ({ line: l, state: 'known' });
  const s = prep({ answers: {
    zprep_lookup: () => ({ source: 'crm_multi', query: 'x', leads: [
      { lead_id: 1, customer: 'Alex Example', estimate_num: '1001', notes: [], install_fallback: line('Friday'), install_rank: 1 },
      { lead_id: 2, customer: 'Sam Sample', estimate_num: '1002', notes: [], install_fallback: line('Tuesday'), install_rank: 0 },
    ] }),
    zprep_parse_measurements: () => typedReply(), zprep_compute_cuts: () => PLAN, zprep_sync_crm: () => ({ here: false, note_ok: true, advance_status: 'at_last_stage' }),
  } });
  await s.ready;
  await s.type('#zprep-w-search', 'x'); await s.press('#zprep-w-lookup-btn'); await s.after(5);
  for (const c of s.$$('.zprep-w-batch-cb')) { await s.tick(c); }
  await s.press('#zprep-w-batch-go'); await s.after(5);
  await s.press('#zprep-w-compute'); await s.after(5);
  await s.press('#zprep-w-sync'); await s.after(5);
  assert.match(s.of('zprep_sync_crm')[0].body, /Install: Tuesday/);
});

test('a job without measurements: they are typed, kept, and planned from', async () => {
  let kept = false;
  const s = prep({ jobs: [BILL], data: { sizeKinds: KINDS }, answers: {
    zprep_lookup: () => ({ source: 'billing', query: 'x', matches: [{ number: '', invoice_number: '2001', job_key: 'inv:2001', customer_name: 'Riley Sample' }] }),
    zprep_parse_measurements: () => (kept ? typedReply() : { fail: 'No measurement notes found.', more: { can_type: true } }),
    zprep_job_sizes_save: () => { kept = true; return { typed: TYPED, noted: false }; },
    zprep_compute_cuts: () => PLAN,
  } });
  await s.ready; await s.press(cards(s)[0]); await s.after(5);
  assert.equal(shown(s, '#zprep-w-parse-error'), false, 'a job without a lead has no notes: nothing went wrong');
  assert.equal(shown(s, '#zprep-w-from-here'), true);
  assert.equal(s.$$('.zprep-sz h4').length, 0, 'the page has the heading already');
  await s.press('.zprep-sz-save');
  assert.match(text(s, '.zprep-sz-msg'), /Add at least one row/);
  await s.type('.zprep-io-v-qty', 3); await s.type('.zprep-io-v-w', 12);
  await s.press('.zprep-sz-save');
  assert.match(text(s, '.zprep-sz-msg'), /Row 1 needs a width and a height/);
  await s.type('.zprep-io-v-h', 24);
  await s.press('.zprep-sz-save'); await s.after(5);
  const sent = s.of('zprep_job_sizes_save')[0];
  assert.deepEqual([sent.source_job, sent.customer_name, sent.version], ['inv:2001', 'Riley Sample', '']);
  assert.deepEqual(sent.rows, [{ kind: 'lamp', qty: '3', width: '12', height: '24', color: '', notes: '' }]);
  assert.equal(shown(s, '#zprep-w-parse-error'), false);
  assert.match(text(s, '#zprep-w-measurements'), /^3×/);
  await s.press('#zprep-w-compute'); await s.after(5);
  assert.equal(s.of('zprep_compute_cuts')[0].source_job, 'inv:2001');
});

test('nobody is offered to type sizes unless the server says that they may', async () => {
  const s = prep({ jobs: [LEADS[0]], answers: { zprep_parse_measurements: () => ({ fail: 'Lead found but no measurement notes posted yet.' }) } });
  await s.ready; await s.press(cards(s)[0]); await s.after(6000);
  assert.equal(s.$('#zprep-w-typed').hidden, true);
});

test('a kind with a size of its own may be left without one', () => {
  const s = prep();
  const why = s.p.win.ZPREPSizes.problem;
  assert.equal(why({ kinds: KINDS }, [{ kind: 'lid', qty: '1', width: '', height: '' }]), '');
  assert.match(why({ kinds: KINDS }, [{ kind: 'lamp', qty: '1', width: '', height: '' }]), /Row 1 needs a width/);
  assert.match(why({ kinds: KINDS }, [{ kind: 'lid', qty: '1', width: '5', height: '' }]), /Row 1 needs a width/);
});

test('sizes that are typed say by whom, can be changed, and are not thrown away by one press', async () => {
  const s = prep({ jobs: [LEADS[0]], data: { sizeKinds: KINDS }, answers: { zprep_parse_measurements: () => typedReply({ lead_id: 101 }), zprep_job_sizes_save: () => ({ typed: TYPED }) } });
  await s.ready; await s.press(cards(s)[0]); await s.after(5);
  assert.equal(shown(s, '#zprep-w-from-here'), true); assert.equal(shown(s, '#zprep-w-from-crm'), false);
  assert.match(text(s, '#zprep-w-typed'), /^Typed by Alex on 3 Mar\.\s?Change the sizes$/);
  await s.press('#zprep-w-typed button');
  assert.equal(s.$('.zprep-io-v-qty').value, '3');
  await s.type('.zprep-io-v-qty', 5);
  await s.press('#zprep-w-compute');
  assert.match(text(s, '#zprep-w-parse-error'), /Save the sizes you typed first/);
  assert.equal(s.of('zprep_compute_cuts').length, 0);
  await s.press('#zprep-w-reset');
  assert.match(text(s, '#zprep-w-open-ask'), /not saved.*Throw them away.*Keep typing/);
  assert.equal(shown(s, '#zprep-w-match'), true);
  await s.press(s.$$('#zprep-w-open-ask button')[1]);
  assert.equal(s.$('.zprep-io-v-qty').value, '5');
  await s.press('.zprep-sz-save'); await s.after(5);
  assert.deepEqual([s.of('zprep_job_sizes_save')[0].version, s.of('zprep_job_sizes_save')[0].lead_id, s.of('zprep_parse_measurements').length], ['v1', '101', 2]);
  await s.press('#zprep-w-reset');
  assert.equal(shown(s, '#zprep-w-lookup'), true);
});

/* ── a job another app asks for ── */
const launch = (s, options, appId = 'prep') => s.p.win.document.dispatchEvent(new s.p.win.CustomEvent('zdz_app_launch', { detail: { appId, options } }));

test('"Start in Prep" opens that job\'s card, once the list is there', async () => {
  const s = prep({ jobs: [...LEADS], answers: { zprep_parse_measurements: () => typedReply() } });
  launch(s, { lead_id: 102, estimate_number: '1002' });
  assert.equal(s.of('zprep_parse_measurements').length, 0, 'the list is still on its way');
  await s.ready; await s.after(10);
  assert.equal(s.of('zprep_parse_measurements')[0].lead_id, '102');
  launch(s, { lead_id: 101 }, 'charts');
  assert.equal(s.$('#zprep-w-open-ask'), null, 'another app\'s launch is not Prep\'s');
});

test('a job that is not in the list is looked up; an invoice\'s number is not taken for the estimate\'s', async () => {
  const s = prep({ jobs: [{ ...BILL, estimate_number: '1003' }, { ...BILL, estimate_number: '2002', estimate_behind: '1004' }], answers: { zprep_lookup: () => ({ fail: 'No matching jobs found.' }) } });
  await s.ready;
  launch(s, { estimate_number: '1003' }); await s.after(5);
  assert.deepEqual(s.of('zprep_lookup')[0], { query: '1003' });
  assert.match(text(s, '#zprep-w-lookup-error'), /No matching jobs/);
  launch(s, { estimate_number: '1004' }); await s.after(5);
  assert.equal(s.of('zprep_lookup')[1].card_ref, '2002');
});

test('open work is never swapped without a question', async () => {
  const s = prep({ jobs: [...LEADS], answers: { zprep_parse_measurements: () => typedReply() } });
  await s.ready; await s.press(cards(s)[0]); await s.after(5);
  launch(s, { lead_id: 101 }); await s.after(5);
  assert.equal(s.$('#zprep-w-open-ask'), null, 'it is the job that is open');
  launch(s, { lead_id: 102, estimate_number: '1002' }); await s.after(5);
  assert.match(text(s, '#zprep-w-open-ask'), /You asked to open Est #1002\. The job that is open stays until you choose\./);
  assert.equal(s.of('zprep_parse_measurements').length, 1);
  await s.press(s.$$('#zprep-w-open-ask button')[1]);
  assert.equal(s.$('#zprep-w-open-ask'), null);
  launch(s, { lead_id: 102, estimate_number: '1002' }); await s.after(5);
  await s.press(s.$$('#zprep-w-open-ask button')[0]); await s.after(5);
  assert.equal(s.of('zprep_parse_measurements')[1].lead_id, '102');
});

test('somebody who works only the jobs given to them is told, and nothing is searched', async () => {
  const s = prep({ jobs: [LEADS[0]], data: { queueMode: 'assignee', canManage: false } });
  await s.ready;
  launch(s, { lead_id: 109, estimate_number: '1009' }); await s.after(5);
  assert.match(text(s, '#zprep-w-open-ask'), /not on your list/);
  assert.equal(s.of('zprep_lookup').length + s.of('zprep_parse_measurements').length, 0);
});

/* ── the colour ── */
const colors = (s) => { s.$('#zprep-w-color-select').innerHTML = '<option value="">Auto</option><option value="grey">Grey</option><option value="sand">Sand</option><option value="rows">As each row says</option>'; s.$('#zprep-w-roll-select').innerHTML = '<option value="0">Auto</option><option value="40_sand" data-width="40" data-color="sand">40" Sand</option>'; };

test('the colour of the paper is cut and said; the notes\' own is the office\'s to know', async () => {
  const from = { color: 'sand', from: 'paper', doc: 'invoice #2001', missing: '' };
  await Promise.all([true, false].map(async (manages) => {   // both at once: notes that were read show their steps for a few seconds
    const s = prep({ jobs: [LEADS[0]], data: { canManage: manages }, answers: { zprep_parse_measurements: () => typedReply({ typed: null, cut_color: from }), zprep_compute_cuts: () => PLAN } });
    colors(s); await s.ready; await s.press(cards(s)[0]); await s.after(4600);
    assert.equal(text(s, '#zprep-w-color-line'), 'Cut color: sand (from invoice #2001).' + (manages ? ' The notes said grey.' : ''));
    assert.equal(text(s, '.zprep-w-m-color'), 'sand');
    await s.press('#zprep-w-compute'); await s.after(5);
    const c = s.of('zprep_compute_cuts')[0];
    assert.deepEqual([c.force_color, c.force_color_from], ['sand', 'paper']);
    assert.match(text(s, '#zprep-w-plan-summary'), /Cut color: sand \(from invoice #2001\)/);
  }));
});

test('sizes typed here are not called notes, and a colour nobody typed is not said', async () => {
  const from = { color: 'sand', from: 'paper', doc: 'invoice #2001', missing: '' };
  for (const [color, said] of [['', ''], ['grey', ' The sizes typed here said grey.']]) {
    const s = prep({ jobs: [LEADS[0]], answers: { zprep_parse_measurements: () => typedReply({ cut_color: from, typed: { ...TYPED, rows: [{ ...TYPED.rows[0], color }] } }) } });
    colors(s); await s.ready; await s.press(cards(s)[0]); await s.after(5);
    assert.equal(text(s, '#zprep-w-color-line'), 'Cut color: sand (from invoice #2001).' + said);
  }
});

test('a material in two grades: a second choice beside the colour, and the two are one roll', async () => {
  const grades = { usual: 'standard', list: ['heavy'], of: { 'grey heavy': { color: 'grey', grade: 'heavy' } } };
  const plan = { ...PLAN, pages: [{ roll_width_in: 40, color: 'grey heavy', sheet_length: 26, linear_feet: 2.2, piece_count: 1, pieces: [], deliverables: [] }] };
  const s = prep({ jobs: [...LEADS], data: { grades, colors: ['grey', 'grey heavy', 'sand'] }, answers: {
    zprep_parse_measurements: () => typedReply({ parsed: { measurements: [row({}), row({ color: 'grey heavy', width_in: 13 })] } }), zprep_compute_cuts: () => plan,
  } });
  colors(s);
  s.$('#zprep-w-roll-select').innerHTML += '<option value="40_grey heavy" data-width="40" data-color="grey heavy">40" Grey heavy</option>';
  const sel = s.$('#zprep-w-grade-select');
  sel.innerHTML = '<option value="">Auto</option><option value="usual">Standard</option><option value="heavy">Heavy</option><option value="rows">As each row says</option>';
  await s.ready; await s.press(cards(s)[0]); await s.after(5);
  const rolls = () => s.$$('.zprep-w-m-color').map((e) => e.textContent.trim());
  const last = () => s.of('zprep_compute_cuts').slice(-1)[0];
  assert.deepEqual(rolls(), ['grey', 'grey · heavy'], 'each row its own');
  await s.press('#zprep-w-compute');
  assert.equal(last().force_grade, undefined);
  assert.match(text(s, '#zprep-w-pages'), /GREY · HEAVY/, 'the sheet says its grade');
  await s.press('#zprep-w-back-to-match');
  await s.choose('#zprep-w-roll-select', '40_grey heavy');
  assert.deepEqual([sel.value, s.$('#zprep-w-color-select').value], ['heavy', 'grey'], 'a roll brings its colour and its grade');
  assert.deepEqual(rolls(), ['grey · heavy', 'grey · heavy']);
  assert.equal(text(s, '#zprep-w-color-line'), 'Cut color: grey (picked here). Grade: heavy (picked here).');
  await s.press('#zprep-w-compute');
  assert.deepEqual([last().force_color, last().force_grade], ['grey', 'heavy']);
  await s.press('#zprep-w-back-to-match');
  await s.choose('#zprep-w-grade-select', 'usual');
  assert.equal(s.$('#zprep-w-roll-select').value, '0', 'that roll is of the other grade');
  assert.deepEqual(rolls(), ['grey', 'grey']);
  await s.press('#zprep-w-reset');
  await s.press(cards(s)[1]); await s.after(5);
  assert.equal(sel.value, '', 'the next job starts afresh');
});

test('where the material has one grade, nothing about grades is sent or said', async () => {
  const s = prep({ jobs: [LEADS[0]], answers: { zprep_parse_measurements: () => typedReply({ cut_color: { color: '', from: '', doc: '', missing: '', grade: 'heavy' } }), zprep_compute_cuts: () => PLAN } });
  colors(s); await s.ready; await s.press(cards(s)[0]); await s.after(5);
  assert.equal(text(s, '#zprep-w-color-line'), '');
  await s.press('#zprep-w-compute');
  assert.equal(s.of('zprep_compute_cuts')[0].force_grade, undefined);
});

test('a colour or a roll picked by hand holds for the whole job, and not for the next', async () => {
  const s = prep({ jobs: [...LEADS], answers: { zprep_parse_measurements: () => typedReply({ cut_color: { color: '', from: '', doc: 'estimate #1001', missing: 'teal' } }), zprep_compute_cuts: () => PLAN } });
  colors(s); await s.ready; await s.press(cards(s)[0]); await s.after(5);
  assert.match(text(s, '#zprep-w-color-line'), /The estimate #1001 says teal, and no roll of that color is in stock\./);
  assert.equal(text(s, '.zprep-w-m-color'), 'grey', 'each row keeps its own');
  await s.choose('#zprep-w-roll-select', '40_sand');
  assert.equal(s.$('#zprep-w-color-select').value, 'sand');
  await s.press('#zprep-w-compute'); await s.after(5);
  let c = s.of('zprep_compute_cuts')[0];
  assert.deepEqual([c.force_roll, c.force_color, c.force_color_from], ['40', 'sand', 'picked']);
  await s.press('#zprep-w-top-back');
  await s.choose('#zprep-w-color-select', 'grey');
  assert.equal(s.$('#zprep-w-roll-select').value, '0', 'that roll is not grey');
  await s.choose('#zprep-w-color-select', 'rows');
  await s.press('#zprep-w-compute'); await s.after(5);
  c = s.of('zprep_compute_cuts')[1];
  assert.equal(c.force_color, undefined);
  await s.choose('#zprep-w-color-select', 'sand');
  await s.press('#zprep-w-top-reset');
  await s.press(cards(s)[1]); await s.after(5);
  assert.equal(s.$('#zprep-w-color-select').value, '');
});

/* ── finished, and printed ── */
test('finished: the card goes along, the list is read again in place, and the job has left it', async () => {
  let jobs = [...LEADS];
  const s = prep({ answers: { zprep_approved_to_cut: () => ({ configured: true, jobs, stage: '' }), zprep_parse_measurements: () => typedReply({ lead_id: 101 }), zprep_compute_cuts: () => PLAN, zprep_sync_crm: () => { jobs = [LEADS[1]]; return { note_ok: true, advance_ok: true, new_stage: 'Cut' }; } } });
  await s.ready; await s.press(cards(s)[0]); await s.after(5);
  await s.press('#zprep-w-compute'); await s.after(5);
  await s.press('#zprep-w-sync'); await s.after(10);
  const f = s.of('zprep_sync_crm')[0];
  assert.deepEqual([f.lead_id, f.source_job, f.card_ref, f.card_invoice], ['101', '1001', '1001', '0']);
  assert.match(text(s, '#zprep-w-sync-result'), /Note posted to CRM lead #101\. Pipeline → "Cut"/);
  assert.equal(cards(s).length, 1);
  await s.press('#zprep-w-top-reset');
  assert.equal(shown(s, '#zprep-w-sync-result'), false, 'the next job does not say that it is finished');
});

test('a job without a lead is finished here; a failure for a job that is no longer open is said by name', async () => {
  const slow = later();
  const s = prep({ jobs: [BILL, LEADS[0]], answers: {
    zprep_lookup: () => ({ source: 'billing', query: 'x', matches: [{ number: '', invoice_number: '2001', job_key: 'inv:2001', customer_name: 'Riley Sample' }] }),
    zprep_parse_measurements: () => typedReply(), zprep_compute_cuts: () => PLAN, zprep_sync_crm: () => ({ here: true }),
  } });
  await s.ready; await s.press(cards(s)[0]); await s.after(5);
  await s.press('#zprep-w-compute'); await s.after(5);
  assert.equal(text(s, '#zprep-w-sync'), '✓ Finished');
  await s.press('#zprep-w-sync'); await s.after(5);
  const f = s.of('zprep_sync_crm')[0];
  assert.deepEqual([f.lead_id, f.source_job, f.card_ref, f.card_invoice], ['0', 'inv:2001', '2001', '1']);
  assert.match(f.body, /Invoice #: 2001/);
  assert.equal(text(s, '#zprep-w-sync-result'), '✓ Recorded as cut.');
  s.answers.zprep_sync_crm = () => slow.p;
  await s.press('#zprep-w-sync'); await s.press('#zprep-w-top-reset');
  await s.press(cards(s)[1]); await s.after(5);
  slow.go({ fail: 'The CRM did not answer.' }); await s.after(5);
  assert.equal(text(s, '#zprep-w-open-ask span'), 'Not finished: Riley Sample. The CRM did not answer.');
  assert.equal(shown(s, '#zprep-w-sync-result'), false);
});

test('printing is written down; for the shop\'s own order it is not', async () => {
  const s = prep({ jobs: [LEADS[0], { kind: 'remake', remake_id: 8, job_key: 'remake:8', title: 'Sam Sample', reason_label: 'Damaged', reason_text: 'Bent', parent_label: 'Est #1001', standard_note: 'Mind the corner', assignee_name: 'Devin', measurements: [row()] }], answers: { zprep_parse_measurements: () => typedReply({ lead_id: 101 }), zprep_compute_cuts: () => PLAN, zprep_mark_printed: () => new Error('down') } });
  await s.ready; await s.press(cards(s)[0]); await s.after(5);
  await s.press('#zprep-w-compute'); await s.after(5);
  await s.press('#zprep-w-print'); await s.after(5);
  assert.deepEqual(s.of('zprep_mark_printed'), [{ lead_id: '101', source_job: '1001', card_ref: '1001', card_invoice: '0' }]);
  assert.ok(s.$('#zprep-print-overlay'), 'printing does not wait for it');
  await s.press('#zprep-w-top-reset');
  await s.press(cards(s)[1]); await s.after(5);
  assert.equal(shown(s, '#zprep-w-plan'), true, 'a remake goes straight to its plan');
  assert.match(text(s, '#zprep-w-plan-summary'), /Remake: Damaged · Bent ?Replaces pieces of an earlier job: Est #1001 ?Mind the corner ?Assigned to Devin/);
  await s.press('#zprep-w-print'); await s.after(5);
  assert.equal(s.of('zprep_mark_printed').length, 1);
});

test('ready-made pieces are counted, with what goes with them', async () => {
  const plan = { ...PLAN, deliverables: [{ qty: 2, label: 'Lid', not_cut: true, dimensions: {} }, { qty: 3, label: 'Lamp', dimensions: {} }] };
  const s = prep({ jobs: [LEADS[0]], data: { bring: ['screws'] }, answers: { zprep_parse_measurements: () => typedReply({ bring: ['red sealant'] }), zprep_compute_cuts: () => plan } });
  await s.ready; await s.press(cards(s)[0]); await s.after(5);
  await s.press('#zprep-w-compute'); await s.after(5);
  assert.match(text(s, '.zprep-w-ready'), /^Goes with the job: 2 ready-made pieces.*Bring too: red sealant\./);
});

/* ── the form of a remake ── */
test('a remake finds its customer by the estimate\'s number, never over a name somebody typed', async () => {
  let kinds = 0;
  const s = prep({ answers: { zprep_remakes_list: () => ({ remakes: [], reasons: { damaged: 'Damaged', other: 'Other' }, colors: ['grey'], widths: [40] }), zprep_remake_customer: (f) => (f.number === '1001' ? { number: '1001', customer: 'Alex Example' } : { fail: 'No estimate with that number was found. Type the customer.' }), zprep_remake_create: () => { kinds++; return { remake: {} }; } } });
  await s.ready; await s.press('#zprep-w-remakes-btn'); await s.after(5);
  await s.type('#zprep-rm-parent', '1001'); await s.choose('#zprep-rm-parent', '1001'); await s.after(5);
  assert.equal(s.$('#zprep-rm-customer').value, 'Alex Example');
  await s.type('#zprep-rm-customer', 'Alex and Sam Example');
  await s.press('#zprep-rm-find'); await s.after(5);
  assert.equal(s.$('#zprep-rm-customer').value, 'Alex and Sam Example');
  await s.choose('.zprep-rm-kind', 'lamp');
  await s.type('.zprep-rm-notes', 'left one'); await s.type('.zprep-rm-w', 12); await s.type('.zprep-rm-h', 24);
  await s.type('#zprep-rm-note', 'Mind the corner'); await s.type('#zprep-rm-label', 'The porch');
  await s.press('#zprep-rm-create'); await s.after(5);
  const f = s.of('zprep_remake_create')[0];
  assert.deepEqual([f.parent_job_key, f.parent_label, f.standard_note, f.pieces[0].kind, f.pieces[0].notes, kinds], ['est:1001', 'The porch', 'Mind the corner', 'lamp', 'left one', 1]);
  assert.equal(s.of('zprep_remake_customer').length, 2);
});
