/**
 * Prep's screen where a job is checked against its bill, and where a piece is cut from the shop's standard blank:
 *
 *   assets/js/match.js    the office's box under the list: who sees what, and that every press is asked twice
 *   assets/js/widget.js   the size a row shows, what a row carries back to the plan, what a reading is asked with
 *
 *   node --test tests/js/prep-match.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';

const dir = new URL('../../zorderz-apps/apps/prep/assets/js/', import.meta.url);
const source = (name) => fs.readFileSync(new URL(name, dir), 'utf8');

/* ------------------------------------------------------------------ a page to draw on */

class El {
	constructor(tag, page) {
		this.tag = tag; this.page = page; this.children = []; this.parentNode = null; this.className = ''; this.own = '';
		this.attrs = {}; this.listeners = {}; this.style = {}; this.hidden = false; this.disabled = false; this.id = '';
	}
	set innerHTML(v) { throw new Error('markup was written: ' + v); }
	get textContent() { return this.own + this.children.map((c) => c.textContent).join(''); }
	set textContent(v) { this.children.forEach((c) => { c.parentNode = null; }); this.children = []; this.own = String(v); }
	setAttribute(k, v) { this.attrs[k] = String(v); }
	addEventListener(type, fn) { this.listeners[type] = fn; }
	appendChild(c) { c.parentNode = this; this.children.push(c); return c; }
	removeChild(c) { this.children = this.children.filter((x) => x !== c); c.parentNode = null; return c; }
	focus() { this.page.activeElement = this; }
	all() { return this.children.flatMap((c) => [c, ...c.all()]); }
	has(cls) { return this.className.split(' ').includes(cls); }
	find(cls) { return this.all().filter((e) => e.has(cls)); }
	querySelector(sel) { return this.find(sel.replace('.', ''))[0] || null; }
	press() { return this.listeners.click(); }
}

/** A fresh copy of the box's script, a place to draw it, and what its presses sent. */
function box() {
	const document = { activeElement: null, createElement: (tag) => new El(tag, document) };
	const window = {};
	new Function('window', 'document', source('match.js'))(window, document);
	const host = new El('div', document);
	const sent = [];
	const o = { api: window.ZPREPMatch, document, host, sent, reloads: 0, answer: { success: true, data: {} } };
	o.ctx = {
		post: (action, data) => { sent.push([action, data]); return o.answer instanceof Error ? Promise.reject(o.answer) : Promise.resolve(o.answer); },
		reload: () => { o.reloads++; }
	};
	o.draw = (match, jobs) => o.api.draw(host, match, jobs, o.ctx);
	o.one = (cls) => { const f = host.find(cls); assert.equal(f.length, 1, 'one .' + cls + ', not ' + f.length); return f[0]; };
	o.details = () => host.all().find((e) => e.id === 'zprep-w-atc-match-more');
	return o;
}
const settle = () => new Promise((done) => setImmediate(done));

const counts = (over) => ({ active: true, answered: true, hide: false, may_hide: true, matched: 0, released: 0, differs: 0, cant: 0, waiting: 0, note_only: 0, ...over });
const answer = (over) => ({ key: 'est:1001', answer: 'matched', ok: true, released: false, released_by: '', released_on: '', diffs: [], follows: [], notes: [], release_fp: 'f'.repeat(40), can_release: true, open_first: false, read_known: true, ...over });
const waits = (over) => answer({ answer: 'differs', ok: false, diffs: ['invoice #1001 says 4 × Side panel, the measurements say 2'], ...over });
const job = (n, match, over) => ({ estimate_number: String(n), customer: 'Alex Example', lead_id: 101, match, ...over });

/* ------------------------------------------------------------------ who sees it */

test('there is nothing to draw for somebody who is sent no answers', () => {
	const b = box();
	b.draw(null, [{ estimate_number: '1001', customer: 'Alex Example' }, null]);
	assert.equal(b.host.style.display, 'none');
	assert.equal(b.host.children.length, 0);
	assert.equal(b.api.cardTag({ estimate_number: '1001' }), '');
	b.api.draw(null, counts(), [], b.ctx); // a page without the place for it
});

test('the one line counts what the check found', () => {
	const { api } = box();
	assert.equal(api.line(counts({ matched: 1 }), 0), '1 job matches · 0 waiting');
	assert.equal(api.line(counts({ matched: 5, released: 1, waiting: 3, cant: 2 }), 1), '5 jobs match · 1 released by the office · 3 waiting (2 not checked) · 1 to read');
	assert.equal(api.line(null, 2), '2 to read');
});

test('a check that did not run says so, and what the shop then sees', () => {
	const { api } = box();
	const off = (why, hide) => api.line({ active: false, why, hide, may_hide: false }, 0);
	assert.match(off('billing', false), /^Not running: billing is not connected.* No job is hidden\.$/);
	assert.match(off('kinds', false), /^Not running: Prep settings list no kinds of piece/);
	assert.match(off('failed', true), /Load the list again\. Until it runs, customer jobs are kept from the shop\.$/);
	assert.match(off('something new', false), /^The check stopped/, 'never silence');

	// Hidden and nothing to check against: every job waits, and the reason is in sight.
	const b = box();
	b.draw(counts({ hide: true, answered: false, why: 'billing', waiting: 1, cant: 1 }), [job(1001, waits({ answer: 'cant' }))]);
	assert.match(b.host.children[1].textContent, /^Not running: billing is not connected.*customer jobs are kept from the shop\.$/);
});

test('only a job that waits is in sight; what settled itself is under Details', () => {
	const b = box();
	const jobs = [
		job(1001, waits()),
		job(1002, answer()),
		job(1003, answer({ follows: ['Quantities as billed on invoice #1003.'] })),
		job(1004, waits({ released: true, ok: true, released_by: 'Jordan', released_on: '12/20/2026' })),
		job(1005, answer(), { ai_notice: { mark: 'a'.repeat(40), at: 1, say: '1 line was not read' } }),
		{ kind: 'internal', title: 'Shop work' }, null
	];
	const s = b.api.sort(jobs, counts());
	assert.deepEqual([s.waiting.map((j) => j.estimate_number), s.settled.map((j) => j.estimate_number), s.read], [['1001'], ['1003', '1004', '1005'], 1]);
	b.draw(counts({ matched: 3, released: 1, waiting: 1, differs: 1 }), jobs);
	assert.equal(b.host.style.display, '');
	assert.equal(b.one('is-waiting').parentNode, b.host);
	const more = b.details();
	assert.equal(more.hidden, true);
	assert.match(more.textContent, /Released by Jordan on 12\/20\/2026\. If anything about it changes, it waits again\./);
	assert.match(more.textContent, /Quantities as billed on invoice #1003\./);
	assert.ok(!more.textContent.includes('#1002'), 'a job that simply matches is only counted');

	// Details opens, and stays open when the list is loaded again.
	const toggle = b.one('zprep-m-toggle');
	assert.deepEqual([toggle.textContent, toggle.attrs['aria-expanded'], toggle.attrs['aria-controls']], ['Details (3)', 'false', more.id]);
	toggle.press();
	assert.deepEqual([toggle.textContent, toggle.attrs['aria-expanded'], more.hidden], ['Hide details', 'true', false]);
	b.draw(counts({ matched: 4 }), [job(1002, answer())]);
	assert.equal(b.details().hidden, false);
});

test('a waiting job says why, as text', () => {
	const b = box();
	const nasty = '<img src=x onerror=alert(1)>';
	b.draw(counts({ waiting: 1 }), [job(1001, waits({ follows: ['1 spare sheet is added.'], notes: [nasty], read_known: false }), { customer: nasty, install_fallback: { line: 'Fri, Jan 8' } })]);
	const row = b.one('is-waiting');
	assert.ok(row.textContent.startsWith('#1001 ' + nasty + ' · Install Fri, Jan 8'), 'what a person typed is shown as they typed it (the page refuses markup)');
	assert.match(row.textContent, /invoice #1001 says 4 × Side panel, the measurements say 2/);
	assert.match(row.textContent, /1 spare sheet is added\./);
	assert.ok(row.textContent.includes('Note: ' + nasty));
	assert.match(row.textContent, /has not read this job as it stands now\. Open the job once before you release it/, 'never read, or changed since');
	b.draw(counts({ waiting: 1 }), [job(1001, waits())]);
	assert.doesNotMatch(b.one('is-waiting').textContent, /Open the job once/);
});

test('a job nobody could check offers no release', () => {
	const b = box();
	b.draw(counts({ waiting: 2, cant: 2 }), [
		job(1001, waits({ answer: 'cant', can_release: false, open_first: true, diffs: ['No lead was found.'] })),
		job(1002, waits({ answer: 'cant', can_release: false, diffs: ['Two cards are under this one number.'] }))
	]);
	const [first, second] = b.host.find('is-waiting');
	assert.equal(b.host.find('zprep-m-release').length, 0);
	assert.match(first.textContent, /Open this job once, here in Prep/);
	assert.doesNotMatch(second.textContent, /Open this job/, 'opening it would not settle this one');
});

/* ------------------------------------------------------------------ the presses */

test('a release takes two presses, and is sent once with the job as it was shown', async () => {
	const b = box();
	b.draw(counts({ waiting: 1 }), [job(1001, waits())]);
	const release = b.one('zprep-m-release');
	release.press();
	assert.equal(b.sent.length, 0, 'the first press only asks');
	assert.equal(b.one('zprep-m-ask').attrs.role, 'group');
	assert.equal(b.document.activeElement, b.one('zprep-m-yes'));
	b.one('zprep-m-no').press();
	assert.equal(b.host.find('zprep-m-ask').length, 0);
	assert.equal(b.document.activeElement, release, 'back where the person was');

	release.press();
	release.press();
	const yes = b.one('zprep-m-yes'); // one question, however often it is asked
	yes.press();
	yes.press();
	assert.deepEqual([yes.disabled, yes.textContent], [true, 'Working…']);
	await settle();
	assert.deepEqual(b.sent, [['zprep_match_release', { key: 'est:1001', release_fp: 'f'.repeat(40) }]]);
	assert.equal(b.reloads, 1);
});

test('a release can be taken back', async () => {
	const b = box();
	b.draw(counts({ released: 1 }), [job(1001, waits({ released: true, ok: true }))]);
	assert.equal(b.host.find('zprep-m-release').length, 0);
	b.one('zprep-m-back').press();
	b.one('zprep-m-yes').press();
	await settle();
	assert.deepEqual(b.sent, [['zprep_match_release', { key: 'est:1001', undo: '1' }]]);
});

test('a refused press says why, and can be made again', async () => {
	const b = box();
	b.answer = { success: false, data: { message: 'Not now.' } };
	b.draw(counts({ waiting: 1 }), [job(1001, waits())]);
	b.one('zprep-m-release').press();
	b.one('zprep-m-yes').press();
	await settle();
	assert.deepEqual([b.one('zprep-m-err').textContent, b.one('zprep-m-err').attrs.role, b.one('zprep-m-yes').disabled, b.reloads], ['Not now.', 'status', false, 0]);
	b.answer = new Error('the network is down');
	b.one('zprep-m-yes').press();
	await settle();
	assert.equal(b.one('zprep-m-err').textContent, 'That did not work. Try again.');
	assert.equal(b.sent.length, 2);
});

test('a job that changed meanwhile: the list is loaded again, and the reason is kept across that', async () => {
	const b = box();
	b.answer = { success: false, data: { message: 'This job changed.', reload: true } };
	b.draw(counts({ waiting: 1 }), [job(1001, waits())]);
	b.one('zprep-m-release').press();
	b.one('zprep-m-yes').press();
	await settle();
	assert.equal(b.reloads, 1);
	b.draw(counts({ matched: 1 }), [job(1001, answer())]);
	assert.equal(b.host.children[0].textContent, 'This job changed.');
	assert.equal(b.document.activeElement, b.host.children[0], 'said to a screen reader too');
	b.draw(counts({ matched: 1 }), [job(1001, answer())]);
	assert.equal(b.host.find('zprep-m-err').length, 0, 'once');

	b.one('zprep-m-toggle'); // still a working box
	b.answer = { success: false, data: { reload: true } };
	b.draw(counts({ waiting: 1 }), [job(1001, waits())]);
	b.one('zprep-m-release').press();
	b.one('zprep-m-yes').press();
	await settle();
	b.draw(null, []); // the list could not be loaded
	assert.equal(b.host.textContent, 'That did not work. The list was loaded again.');
});

test('only an administrator is offered the hiding switch, and it says what it will do', async () => {
	const b = box();
	b.draw(counts({ may_hide: false, waiting: 1 }), [job(1001, waits())]);
	assert.equal(b.host.find('zprep-m-hide').length, 0);
	assert.match(b.details().textContent, /Hiding is off: the shop sees every job/, 'a manager is still told');

	const asks = (match) => { b.draw(match, []); b.one('zprep-m-hide').press(); return b.one('zprep-m-ask-q').textContent; };
	assert.match(asks(counts()), /^No job is waiting now\./);
	assert.match(asks(counts({ waiting: 1 })), /^One job will leave the shop’s list until it matches or you release it\./);
	assert.match(asks(counts({ waiting: 3 })), /^3 jobs will leave the shop’s list until they match or you release them\./);
	b.one('zprep-m-yes').press();
	await settle();
	assert.match(asks(counts({ hide: true, waiting: 3 })), /^The shop will see every job again/);
	b.one('zprep-m-yes').press();
	await settle();
	assert.deepEqual(b.sent, [['zprep_match_hide', { on: '1' }], ['zprep_match_hide', { on: '0' }]]);
	// A check that is not running can still be told to stop hiding.
	assert.match(asks({ active: false, why: 'failed', hide: true, may_hide: true }), /^The shop will see every job again/);
});

test('what the Ai was not shown is said to the office, also with the check off', async () => {
	const b = box();
	const j = job(1001, undefined, { ai_notice: { mark: 'b'.repeat(40), at: 1, say: '2 lines were not read' } });
	b.draw(null, [j]);
	assert.equal(b.host.style.display, '');
	assert.match(b.host.textContent, /^For the office1 to read/);
	assert.match(b.details().textContent, /⚠ 2 lines were not read/);
	b.one('zprep-m-read').press();
	b.one('zprep-m-yes').press();
	await settle();
	assert.deepEqual(b.sent, [['zprep_ai_notice_read', { lead_id: 101, est: '1001', mark: 'b'.repeat(40) }]]);
	// On a job that waits, it is in sight on that job's own row.
	b.draw(counts({ waiting: 1 }), [{ ...j, match: waits() }]);
	assert.match(b.one('is-waiting').textContent, /⚠ 2 lines were not read/);
	assert.equal(b.host.find('zprep-m-read').length, 1);
});

test('a card is marked while it waits, and when the office released it', () => {
	const { api } = box();
	assert.equal(api.cardTag(job(1001, answer())), '');
	assert.match(api.cardTag(job(1001, waits())), />Does not match billing</);
	assert.match(api.cardTag(job(1001, waits({ answer: 'cant' }))), />Not checked against billing</);
	assert.match(api.cardTag(job(1001, waits({ released: true, ok: true }))), /is-released">Released by the office</);
});

/* ------------------------------------------------------------------ the rows of a job */

const widget = source('widget.js');
/** One function, cut out of the shipped script at the first brace that makes it whole. */
function lift(name) {
	const at = new RegExp('function ' + name + '\\s*\\(').exec(widget);
	assert.ok(at, 'widget.js has no function ' + name);
	for (let j = widget.indexOf('}', at.index); j !== -1; j = widget.indexOf('}', j + 1)) {
		const cut = widget.slice(at.index, j + 1);
		try { new Function(cut); return cut; } catch { /* not whole yet */ }
	}
	throw new Error('function ' + name + ' never closes');
}
/** Functions of the widget over a state of ours; what they post is kept. */
function rows(state, names) {
	const posted = [];
	const page = { 'zprep-w-compute': {} };
	const all = ['fmtIn', 'asCut', 'rowMarks', 'rowSize', 'sourceJob', 'withCard', 'colorChoice', 'gradeSet', 'gradeChoice', 'names', ...names];
	const body = 'var window = {}, zprepWidgetData = {}, turn = 1, computes = 0; function setErr() {} function inPrivacyView() { return false; } function $(id) { return page[id] || null; } function getWorkspace() { return "flat"; } function getForceRoll() { return { width: 0, color: "" }; }' +
		'function post(action, data) { posted.push([action, data]); return { then: function () { return { catch: function () {} }; } }; }' +
		all.map(lift).join('\n') + '\nreturn {' + all.join(',') + '};';
	return { posted, ...new Function('state', 'page', 'posted', body)(state, page, posted) };
}

test('a row cut from a blank shows its cut size, and the size to trim it to under it', () => {
	const { rowSize } = rows({}, []);
	const row = { width_in: 12, height_in: 20.25, as_cut: true, cut_w_in: 17, cut_h_in: 32 };
	assert.deepEqual(rowSize(row), { dims: '17" × 32" (as cut)', trim: 'Then trim to 12" × 20.25".' });
	assert.equal(rowSize({ ...row, width_in: 32, height_in: 17 }).trim, '', 'the same size, noted the other way round');
	assert.equal(rowSize({ ...row, size_source: 'standard' }).trim, '', 'nobody measured it');
	assert.equal(rowSize({ ...row, width_in: null, height_in: null }).trim, '');
	assert.deepEqual(rowSize({ width_in: 12, height_in: 24 }), { dims: '12" × 24"', trim: '' });
	assert.deepEqual(rowSize({ width_in: 12, height_in: null }), { dims: 'needs dims', trim: '' });
});

test('a standard or a typed size is not one row with a measured one, and goes back marked', () => {
	const state = { source: 'crm', customer: { estimate_number: '1001' }, leadId: 101 };
	const w = rows(state, ['prepareEditableRows', 'computeCuts']);
	const m = (over) => ({ kind: 'top', shape: 'rectangle', color: 'grey', width_in: 17, height_in: 32, qty: 1, side: '1', ...over });
	const list = w.prepareEditableRows({ measurements: [m(), m({ side: '2', qty: 2 }), m({ size_source: 'standard', as_cut: true, cut_w_in: 17, cut_h_in: 32 }), m({ as_typed: true }), m({ size_source: 'guessed' })] });
	assert.deepEqual(list.map((r) => [r.qty, r.size_source, r.as_typed, r.as_cut]), [[4, '', false, false], [1, 'standard', false, true], [1, '', true, false]]);
	assert.deepEqual(list[0].sides, { 'Side 1': 2, 'Side 2': 2 });

	state.measurements = list;
	w.computeCuts();
	assert.equal(w.posted[0][0], 'zprep_compute_cuts');
	assert.deepEqual(w.posted[0][1].measurements.map((r) => [r.qty, r.side, r.size_source, r.as_typed]), [[2, '1', '', false], [2, '2', '', false], [1, '1', 'standard', false], [1, '1', '', true]]);
});

test('a reading is asked for with the card that was tapped, and says when it is several jobs', () => {
	const ask = (state) => rows(state, ['parsePayload']).parsePayload();
	const customer = { name: 'Alex Example', estimate_number: '1001' };
	assert.deepEqual(ask({ customer }), { customer, source_job: '1001' });
	assert.deepEqual(ask({ customer, leadId: 101, cachedNotes: ['a note'], tapped: '1042', cardRef: '1042', cardInvoice: true, batchLeadIds: [101] }), { customer, lead_id: 101, notes: ['a note'], origin_card: '1042', source_job: '1001', card_ref: '1042', card_invoice: '1' });
	assert.equal(ask({ customer: { name: 'Alex Example', invoice_number: '2001', job_key: 'inv:2001' } }).source_job, 'inv:2001', 'an invoice\'s number is never sent as an estimate\'s');
	assert.equal(ask({ customer, batchLeadIds: [101, 102] }).batch, '1');
});
