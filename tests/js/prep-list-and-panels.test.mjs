/*
 * Prep's page, pressed: what stands around the list of jobs, field measurements typed in one go and a plan that waits for a
 * word, and the prep sheets of what is coming up.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { prep, PLAN } from './support/prep-page.mjs';
import { page } from './support/mini-dom.mjs';

const job = (n, o) => ({ lead_id: n, customer: 'Job ' + n, estimate_number: String(1000 + n), ...o });
const text = (s, x) => { const e = s.$(x); return e ? e.textContent.replace(/\s+/g, ' ').trim() : null; };
const list = (reply, o = {}) => prep({ ...o, answers: { zprep_approved_to_cut: reply, ...o.answers } });

/* ── the list ── */
test('a list that does not hold every job says so, and one press lists them all', async () => {
  const s = list((f) => (f.all === '1' ? { configured: true, jobs: [1, 2, 3].map((n) => job(n)) } : { configured: true, jobs: [job(1), job(2)], shown: 2, total: 41 }));
  await s.ready;
  assert.match(text(s, '#zprep-w-atc-notes'), /^2 of 41 jobs are listed, the soonest first\. ?List all 41$/);
  await s.press('#zprep-w-atc-notes button'); await s.after(5);
  assert.deepEqual(s.of('zprep_approved_to_cut'), [{}, { all: '1' }]);
  assert.equal(s.$$('.zprep-w-atc-card').length, 3);
  assert.equal(text(s, '#zprep-w-atc-notes'), '');
  await s.press('#zprep-w-atc-reload'); await s.after(5);
  assert.deepEqual(s.of('zprep_approved_to_cut')[2], { fresh: '1', all: '1' }, 'Reload asks billing again, and still for all of them');
});

test('the paid jobs that left are named, and one press puts one back', async () => {
  const gone = [{ key: 'est:1007', number: '1007', invoice: false, customer: 'Alex <b>Example</b>', why: 'printed' }];
  const s = list(() => ({ configured: true, jobs: [job(1)], cleared: gone, billing_age_s: 200 }), { answers: { zprep_keep_in_queue: () => ({ kept: 'est:1007' }) } });
  await s.ready;
  assert.match(text(s, '.zprep-w-atc-cleared'), /1 paid job left this list.*Alex <b>Example<\/b> · Est #1007/);
  assert.match(text(s, '.zprep-w-atc-age'), /^Billing was read 3 min ago\.$/);
  await s.press('.zprep-w-atc-gone button'); await s.after(5);
  assert.deepEqual(s.of('zprep_keep_in_queue'), [{ key: 'est:1007' }]);
  assert.equal(s.of('zprep_approved_to_cut').length, 2);
});

test('an account in Privacy View sets off nothing: no fresh read, no longer list', async () => {
  const s = list(() => ({ configured: true, jobs: [], shown: 2, total: 9 }), { data: { canManage: false, user: { name: '', is_admin: false, privacy_view: true } } });
  await s.ready;
  assert.equal(s.$('#zprep-w-atc-notes button'), null);
  await s.press('#zprep-w-atc-reload'); await s.after(5);
  assert.deepEqual(s.of('zprep_approved_to_cut'), [{}, {}]);
});

test('a card without a plan says how much was sold; one with a plan says the plan', async () => {
  const s = list(() => ({ configured: true, jobs: [
    job(1, { sold_area: { pieces: 6, area: 41.6, unsized: 0 }, paper_color: { color: 'grey', doc: 'invoice #2001' } }),
    job(2, { sold_area: { pieces: 6, area: 41.6, unsized: 0 }, plan_preview: { pieces: 6, area: { sand: 50 } } }),
  ] }));
  await s.ready;
  const c = s.$$('.zprep-w-atc-card').map((x) => x.textContent);
  assert.match(c[0], /≈ 42 sq ft grey sold/);
  assert.match(c[1], /50 sq ft · sand/); assert.equal(/sold/.test(c[1]), false);
});

test('a quiet reload that fails leaves the list as it was', async () => {
  let up = true;
  const s = list(() => (up ? { configured: true, jobs: [job(1)], cleared: [{ key: 'est:1', customer: 'x' }] } : { fail: 'no' }), { answers: { zprep_keep_in_queue: () => ({}) } });
  await s.ready; up = false;
  await s.press('.zprep-w-atc-gone button'); await s.after(5);
  assert.equal(s.$$('.zprep-w-atc-card').length, 1);
});

/* ── panels ── */
test('lengths typed in one go, pasted, or said', () => {
  const read = (t, h, comma) => Array.from(prep().p.win.ZPREPSections.fromText(t, h, comma), (p) => [p.h, p.w, p.qty]);
  assert.deepEqual(read('72, 68, 64', 30), [[30, 72, 1], [30, 68, 1], [30, 64, 1]]);
  assert.deepEqual(read('72 68 64', 30), [[30, 72, 1], [30, 68, 1], [30, 64, 1]], 'as speech writes it');
  assert.deepEqual(read('30x72 x2; 30 by 60.5\n12 × 24', 0), [[30, 72, 2], [30, 60.5, 1], [12, 24, 1]]);
  assert.deepEqual(read('72 x2, 68"', 30), [[30, 72, 2], [30, 68, 1]]);
  assert.deepEqual(read('72 times 3', 30), [[30, 72, 3]]);
  assert.deepEqual(read('72', 0), [['', 72, 1]], 'a height nobody gave is asked for');
  assert.deepEqual(read('72,5; 68 64,25', 30, true), [[30, 72.5, 1], [30, 68, 1], [30, 64.25, 1]]);
  assert.deepEqual(read('no numbers', 30), []);
});

const open = async (o = {}) => {
  let done = 0;
  const s = prep({ answers: { zprep_section_list: () => ({ sections: o.sections || [], grace_in: 6, height_grace_in: 2 }), zprep_section_save: () => ({ ok: true, id: 9 }), ...o.answers } });
  await s.ready;
  s.p.win.ZPREPSections.open({ post: async (a, d) => { s.sent.push([a, d]); return { success: true, data: await s.answers[a](d) }; }, job: { lead_id: 101, source_job: '1001' }, colors: ['grey'], run: { dims: '120" × 30"' }, photo: false, done: () => { done++; } });
  await s.after(5);
  return { s, done: () => done };
};

test('panels that come to more than was taken out are kept, and the plan waits for a word', async () => {
  const { s, done } = await open();
  await s.type('[data-f="text"]', '72, 68');
  await s.press('[data-a="save"]');
  assert.match(text(s, '.zprep-sec-msg'), /still in the box/);
  await s.press('[data-a="text"]');
  assert.deepEqual(s.$$('[data-p="w"]').map((e) => e.value), ['72', '68']);
  assert.deepEqual(s.$$('[data-p="h"]').map((e) => e.value), ['30', '30']);
  await s.press('[data-a="save"]'); await s.after(5);
  assert.equal(s.of('zprep_section_save').length, 1, 'the numbers are kept');
  assert.equal(done(), 0);
  assert.match(text(s, '.zprep-sec-held'), /^Saved, but not planned: The panels come to 1' 8" more than was taken out\./);
  await s.type(s.$$('[data-p="w"]')[1], 40);
  await s.press('[data-a="ahead"]');
  assert.equal(done(), 0); assert.match(text(s, '.zprep-sec-msg'), /changed something since/);
  await s.press('[data-a="save"]'); await s.after(5);
  assert.equal(s.of('zprep_section_save')[1].id, 9, 'the same section, not a second one');
  assert.equal(done(), 1);
  assert.equal(s.$('#zprep-sec-panel').hidden, true);
});

test('a panel higher than its run is named; "Go ahead anyway" plans it', async () => {
  const { s, done } = await open();
  await s.type('[data-p="h"]', 33); await s.type('[data-p="w"]', 60);
  assert.match(text(s, '.zprep-sec-live'), /Panel 1 is higher than the run/);
  await s.press('[data-a="save"]'); await s.after(5);
  assert.match(text(s, '.zprep-sec-held'), /Panel 1 is higher than the 30" of the run\./);
  await s.press('[data-a="ahead"]');
  assert.equal(done(), 1);
  const small = await open();
  await small.s.type('[data-p="h"]', 32); await small.s.type('[data-p="w"]', 60);
  await small.s.press('[data-a="save"]'); await small.s.after(5);
  assert.equal(small.done(), 1, 'within the leeway nobody is asked');
});

test('a panel without a height is not left out in silence', async () => {
  const { s } = await open();
  await s.type('[data-p="h"]', ''); await s.type('[data-p="w"]', 60);
  await s.press('[data-a="save"]');
  assert.match(text(s, '.zprep-sec-msg'), /Panel 1 needs a height and a length/);
  assert.equal(s.of('zprep_section_save').length, 0);
});

test('the panels of one job are never shown under another, and a panel goes away with its job', async () => {
  const { s } = await open({ sections: [{ id: 1, name: 'North side', panel_count: 1, measured_in: 60, panels: [] }] });
  assert.match(text(s, '#zprep-sec-panel'), /North side/);
  let land;
  s.p.win.ZPREPSections.open({ post: () => new Promise((r) => { land = r; }), job: { lead_id: 102 }, colors: [], run: null, done() {} });
  assert.equal(/North side/.test(text(s, '#zprep-sec-panel')), false);
  s.p.win.ZPREPSections.close();
  assert.equal(s.$('#zprep-sec-panel').hidden, true);
  assert.ok(land);
});

test('said aloud: the words go into the box, for a person to look at', async () => {
  let ear;
  const { s } = await open();
  s.p.win.webkitSpeechRecognition = class { constructor() { ear = this; } start() { this.on = true; } stop() { this.on = false; } };
  s.p.win.ZPREPSections.open({ post: async () => ({ success: true, data: { sections: [], grace_in: 6 } }), job: { lead_id: 101 }, colors: ['grey'], run: { dims: '120" × 30"' }, done() {} });
  await s.after(5);
  await s.press('[data-a="mic"]');
  ear.onresult({ results: [[{ transcript: '72 68' }], [{ transcript: ' 64' }]] });
  assert.equal(s.$('[data-f="text"]').value, '72 68 64');
  await s.press('[data-a="text"]');
  assert.equal(ear.on, false);
  assert.deepEqual(s.$$('[data-p="w"]').map((e) => e.value), ['72', '68', '64']);
});

/* ── upcoming production ── */
const SHEETS = [
  { key: 'cushions', label: 'Cushions', steps: ['Cut the cover'], fields: ['Colour'], unit: 'cushion', unit_fields: ['Where', 'Width'] },
  { key: 'rugs', label: 'Rugs', steps: [], fields: [], unit: '', unit_fields: [] },
];
const upcoming = async (o) => {
  const paper = [];
  const p = page({ html: '<details id="zprep-w-upcoming"><summary>x</summary><div id="zprep-w-upcoming-body"></div></details>', globals: {
    zprepWidgetData: { nonce: 'n', ajaxurl: '/a', letterhead: 'Example Co' },
    open: () => ({ document: { open() {}, write: (h) => paper.push(h), close() {} }, focus() {}, print() {} }),
    fetch: async () => ({ json: async () => ({ success: true, data: { sheets: SHEETS, days: [], items: [{ key: 'project:A', number: '1001', city: 'Northtown', sheets: ['cushions'], lines: [{ qty: 5, name: 'Cushion', description: '' }], install_day: '2027-03-12', prep_by: '2027-03-10' }, { key: 'project:B', number: '1002', sheets: [], lines: [] }], people: { cushions: { state: 'ok', can: [{ id: 3, name: 'Alex' }], learning: [{ id: 4, name: 'Sam' }] }, rugs: { state: 'none', can: [], learning: [] } }, ...o } }) }),
  } });
  p.run('zorderz-apps/apps/prep/assets/js/upcoming.js');
  const det = p.$('#zprep-w-upcoming');
  det.open = true; det.dispatchEvent(new p.win.Event('toggle')); await p.after(5);
  const pick = async (sel, i, v) => { const e = p.$$(sel)[i]; e.value = v; e.dispatchEvent(new p.win.Event('change', { bubbles: true })); await p.after(0); };
  return { p, paper, pick, press: async (i) => { p.$$('[data-up-print]')[i].click(); await p.after(0); } };
};

test('a prep sheet has its boxes, a row for each piece sold, and a line for the name', async () => {
  const u = await upcoming();
  await u.press(0);
  const h = u.paper[0];
  assert.match(h, /<strong>For:<\/strong> _{10,}/, 'nobody is chosen by the page');
  assert.match(h, /<th>Colour<\/th><td><\/td>/);
  assert.match(h, /Each cushion/);
  assert.equal((h.match(/<td class="n">/g) || []).length, 5);
  assert.match(h, /<li>Cut the cover<\/li>/);
});

test('any sheet can be picked by hand, and who it is for is asked again', async () => {
  const u = await upcoming();
  assert.match(u.p.$$('[data-up-who]')[0].innerHTML, /Alex.*Learning.*Sam/s);
  await u.pick('[data-up-who]', 0, '4');
  await u.press(0);
  assert.match(u.paper[0], /<strong>For:<\/strong> Sam/);
  assert.equal(u.p.$$('[data-up-print]')[1].disabled, true, 'no sheet of its own: one is picked first');
  await u.pick('[data-up-sheet]', 1, 'rugs');
  assert.match(u.p.$$('[data-up-hint]')[1].textContent, /Nobody is marked/);
  await u.press(1);
  assert.match(u.paper[1], /<h1>Example Co · Rugs<\/h1>/);
  await u.pick('[data-up-sheet]', 0, 'rugs');
  await u.press(0);
  assert.match(u.paper[2], /Rugs.*_{10,}/s, 'the name picked for the other sheet does not stay');
});
