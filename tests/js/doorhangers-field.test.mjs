/* Doorhangers: the decisions of a walk (assets/field.js, window.ZDH_FIELD).
 *
 *   - Which route waits for a person, and what is kept of a plan.
 *   - Private streets: which they are, where the way in is, and what is said about the gate.
 *   - Which house ticks: only the side of the street being walked; a near tap only when it is clear which house was meant.
 *   - A No Soliciting press and its undo, with the outbox in between: replayed here against a small stand-in server, so what
 *     the phone shows and what the server keeps are compared at the end of each story.
 *   - The finish: what counts as done, as left off, and as the rest.
 *
 * Made-up streets near latitude 40, longitude -100. Run: node --test tests/js/doorhangers-field.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

const dir = new URL('../../zorderz-apps/apps/doorhangers/assets/', import.meta.url);
const win = {};
const ctx = vm.createContext({ window: win, console, Math, Date, JSON, Object, Array, String, Number, Infinity, parseInt, parseFloat, isNaN });
for (const f of ['walks.js', 'field.js']) { vm.runInContext(fs.readFileSync(new URL(f, dir), 'utf8'), ctx, { filename: f }); }
const F = win.ZDH_FIELD;
const plain = (v) => JSON.parse(JSON.stringify(v === undefined ? null : v));
const M_LAT = 1 / 110540, M_LNG = 1 / (111320 * Math.cos(40 * Math.PI / 180));
/* a point x metres east and y metres north of the town's corner */
const at = (x, y) => [40 + y * M_LAT, -100 + x * M_LNG];

/* ------------------------------------------------------------ the route that waits for you */

test('the route that waits is the earliest due of one\'s own, and never a later day\'s', () => {
	const r = (id, o) => ({ id, status: 'planned', assigned_uid: 2, due_by: null, drop_date: null, ...o });
	const today = '2026-04-14';
	const pick = (list, me = 2) => { const d = F.waitingRoute(list, me, today); return d ? d.id : null; };
	assert.equal(pick([r(1, { due_by: '2026-04-14' }), r(2, { due_by: '2026-04-10' }), r(3, { due_by: '2026-04-20' })]), 2);
	assert.equal(pick([r(3, { due_by: '2026-04-20' })]), null, 'due tomorrow or later: not yet');
	assert.equal(pick([r(4), r(5, { due_by: '2026-04-14' })]), 5, 'one with no due date waits behind a dated one');
	assert.equal(pick([r(4)]), 4);
	assert.equal(pick([r(9), r(8)]), 8, 'two alike: always the same one');
	assert.equal(pick([r(1, { assigned_uid: 3 }), r(2, { status: 'in_progress' }), r(3, { status: 'done' }), null]), null, 'somebody else\'s, one being walked, one done');
	assert.equal(pick([r(1, { assigned_uid: 0 })], 0), null, 'nobody signed in');
	assert.equal(pick([r(1, { assigned_uid: '2', due_by: '2026-04-14 00:00:00' })], '2'), 1, 'numbers and days as the server writes them');
	assert.equal(F.waitingRoute(null, 2, today), null);
});

/* ------------------------------------------------------------ what is kept of a plan */

test('a walk and a street are saved with what draws and weighs them again, and nothing else', () => {
	const w = F.walkMeta({ n: 2, count: 30, est_min: 50, streets: ['Oak St', 'Elm Ct'], park: [40.00012345678, -100.1], len_m: 2450, private: true, keys: ['a'], pieces: [{}], hill_s: 90 });
	assert.deepEqual(plain(w), { n: 2, count: 30, est_min: 50, streets: 'Oak St, Elm Ct', status: 'planned', park: [40.000123, -100.1], len_m: 2450, private: 1 });
	const bare = plain(F.walkMeta({ n: 1, count: 1, est_min: 1, streets: [], park: null, len_m: 0, private: false }));
	assert.deepEqual(Object.keys(bare), ['n', 'count', 'est_min', 'streets', 'status'], 'an older planner\'s walk says nothing it does not know');
	const s = F.segmentOut({ id: 7, name: 'Oak St', path: [[40, -100], [40.001, -100]], fnode: 0, tnode: 9, kind: 'private', busy: 0, wf: { ta: 1 }, segment_class: 'P1', left_jurisdiction: 'SP' });
	assert.deepEqual(plain(s), { id: 7, name: 'Oak St', path: [[40, -100], [40.001, -100]], fnode: 0, tnode: 9, kind: 'private' });
	assert.deepEqual(plain(F.segmentOut({ id: 7, name: '', path: [], fnode: null, kind: '', busy: 1 })), { id: 7, name: '', path: [], busy: 1 });
});

test('a plan draws the streets its houses are on and those its loops only walk along', () => {
	const on = F.segmentsWalked([{ seg: 1 }, { seg: null }, { seg: 2 }], [{ pieces: [{ seg: 2 }, { seg: 5 }, { seg: null }] }, {}]);
	assert.deepEqual(Object.keys(on), ['1', '2', '5']);
	assert.deepEqual(Object.keys(F.segmentsWalked([{ seg: 1 }], null)), ['1']);
});

test('a plan is hilly by the streets that were chosen, not by one next door', () => {
	const segs = [{ id: 1, wf: { gmax: 6 } }, { id: 2, wf: { gmax: 3, cl: -2.5 } }, { id: 3, wf: { gmax: 4, cr: 1.9 } }, { id: 4 }];
	assert.equal(F.hilly(segs, { 1: true }), true, 'a grade over 4 percent');
	assert.equal(F.hilly(segs, { 2: true }), true, 'a bank of 2 metres or more');
	assert.equal(F.hilly(segs, { 3: true, 4: true }), false);
	assert.equal(F.hilly(segs, {}), false);
	assert.equal(F.hilly(null, { 1: true }), false);
});

/* ------------------------------------------------------------ private streets and their gates */

const OAK = { id: 1, name: 'Oak St', kind: 'local', fnode: 10, tnode: 11, path: [at(0, 0), at(100, 0)] };
const GATE = { id: 2, name: 'Elm Ct', kind: 'private', fnode: 11, tnode: 12, path: [at(100, 0), at(100, 80)] };
const INNER = { id: 3, name: 'Elm Loop', kind: 'private', fnode: 12, tnode: 13, path: [at(100, 80), at(180, 80)] };

test('the private streets of a walk are asked about once each, by street and postal code', () => {
	const h = (seg, street_key, zip) => ({ seg, street_key, zip });
	const P = F.privateStreets([h(1, 'oak st', '00001'), h(2, 'elm ct', '00001-1234'), h('2', 'elm ct', '00001'), h(3, 'elm loop', ''), h(3, '', '00001'), h(99, 'far rd', '00001'), h(null, 'x', '1')], [OAK, GATE, INNER], '00002');
	assert.deepEqual(plain(P.streets), [{ street_key: 'elm ct', zip: '00001' }, { street_key: 'elm loop', zip: '00002' }], 'a house with no postal code has the route\'s');
	assert.deepEqual(plain(P.segments.map((s) => s.id)), [2, 3]);
	const many = Array.from({ length: 15 }, (_, i) => h(2, 'elm ct ' + i, '00001'));
	assert.equal(F.privateStreets(many, [GATE], '').streets.length, 10);
	assert.deepEqual(plain(F.privateStreets([h(1, 'oak st', '1')], [OAK], '')), { streets: [], segments: [] });
});

test('the way in is where a private street meets a public one', () => {
	assert.deepEqual(plain(F.wayIn([INNER, GATE], [OAK, GATE, INNER])), plain(at(100, 0)), 'not where two private streets meet');
	assert.deepEqual(plain(F.wayIn([INNER], [GATE, INNER])), plain(at(100, 80)), 'no public street known: the private street\'s first point');
	assert.equal(F.wayIn([], [OAK]), null);
	assert.equal(F.wayIn([{ id: 4, kind: 'private', path: [] }], []), null);
});

const WORDS = { day: (d) => 'day ' + d, month: (m) => 'month ' + m };
const say = (rows, codes = true) => F.gateLine({ streets: rows, codes }, WORDS);
const row = (o = {}) => ({ street_key: 'elm ct', zip: '00001', code: { on_file: false, from: '', old: false }, report: null, walked: '', customers: null, ...o });

test('the gate line says what is known, and "not known" is never said as "none"', () => {
	assert.equal(say([row()]), 'Private road. No gate code on file.');
	assert.equal(say([row({ code: null })], false), 'Private road. Gate not known.', 'the codes could not be asked');
	assert.equal(say([row({ code: { on_file: true, from: '2026-03', old: false } })]), 'Gated. Code on file.');
	assert.equal(say([row({ code: { on_file: true, from: '2024-03', old: true }, report: { kind: 'locked', at: '2026-04-10' }, walked: '2026-02-03' })]),
		'Gated. Code on file, may have changed (from month 2024-03). Last report: gate locked, day 2026-04-10. We walked there day 2026-02-03.');
	assert.equal(say([row({ report: { kind: 'locked', at: '2026-04-10' } })]), 'Gated. No code on file. Last report: gate locked, day 2026-04-10.');
	assert.equal(say([row({ code: null, report: { kind: 'turned_away', at: '2026-04-10' } })], false), 'Gated. Last report: turned away, day 2026-04-10.', 'and not a word about codes');
	assert.equal(say([row({ report: { kind: 'open', at: '2026-04-10' } })]), 'Private road. The gate was open. Last report: gate open, day 2026-04-10.');
	assert.equal(F.gateLine(null, WORDS), 'Private road. Gate not known.');
	assert.equal(say([row({ report: { kind: 'exploded', at: '2026-04-10' } })]), 'Private road. No gate code on file.', 'a finding this page does not know is not made up');
});

test('of several private streets the newest is told: code, report, walk', () => {
	const line = say([
		row({ code: { on_file: true, from: '2024-03', old: true }, report: { kind: 'locked', at: '2026-01-10' }, walked: '2026-01-10' }),
		row({ code: { on_file: true, from: '2026-02', old: false }, report: { kind: 'code_worked', at: '2026-04-01' }, walked: '2025-01-10' }),
	]);
	assert.equal(line, 'Gated. Code on file. Last report: got in with the code, day 2026-04-01. We walked there day 2026-01-10.');
});

test('customers inside are a few, a number, or nothing said', () => {
	assert.match(say([row({ customers: 'few' })]), /We have a few customers inside\./);
	assert.match(say([row({ customers: 12 })]), /We have 12 customers inside\./);
	assert.match(say([row({ customers: 7 }), row({ customers: 'few' })]), /We have 7 or more customers inside\./);
	for (const c of [0, null, undefined, '12', -3]) { assert.doesNotMatch(say([row({ customers: c })]), /customers/, String(c)); }
});

/* ------------------------------------------------------------ ticking houses */

/* Oak St runs east; 101, 102, 103 on its north side and 104, 105, 106 across from them, 8 metres from the middle. */
const HOUSES = [[101, 20, 8], [102, 40, 8], [103, 60, 8], [104, 60, -8], [105, 40, -8], [106, 20, -8]].map(([id, x, y]) => ({ id, lat: at(x, y)[0], lng: at(x, y)[1], road_seg_id: '1' }));
const byId = (id) => HOUSES.find((h) => h.id === id);
const ticksAt = (fix, P, radius = 25) => HOUSES.filter((h) => Math.hypot((h.lng - fix[1]) / M_LNG, (h.lat - fix[0]) / M_LAT) <= radius && !F.acrossTheStreet(h, P, fix)).map((h) => h.id);

test('walking up one side never ticks the houses across, and they tick on the way back', () => {
	const P = F.sides(HOUSES, [OAK], 'loop');
	assert.deepEqual(ticksAt(at(20, 5), P), [101], '106 across the street is in reach, and waits');
	assert.deepEqual(ticksAt(at(30, 5), P), [101, 102], 'between two houses of this side: both');
	assert.deepEqual(ticksAt(at(60, 5), P), [103], 'the last house of this side: still none across');
	assert.deepEqual(ticksAt(at(60, -5), P), [104], 'back along the other side');
	assert.deepEqual(ticksAt(at(20, -5), P), [106], 'whichever side is walked first, and with houses skipped on the way');
});

test('a street walked both sides at once, or not known, ticks every house as it is passed', () => {
	assert.equal(F.sides(HOUSES, [OAK], 'street'), null);
	assert.deepEqual(ticksAt(at(20, 5), F.sides(HOUSES, [OAK], 'street')), [101, 102, 105, 106]);
	const unknown = F.sides(HOUSES, [], 'loop');
	assert.deepEqual(ticksAt(at(20, 5), unknown), [101, 102, 105, 106]);
	const alone = F.sides([byId(101)], [OAK], 'loop');
	assert.equal(F.acrossTheStreet(byId(101), alone, at(20, -8)), false, 'nobody across: its street has one side');
});

test('a tap that misses a dot goes to the house it was meant for, and to none when that is not clear', () => {
	const dots = [{ id: 'a', x: 0, y: 0 }, { id: 'b', x: 40, y: 0 }, { id: 'c', x: 60, y: 0 }];
	const tap = (x, y, list = dots) => F.nearTap({ x, y }, list);
	assert.equal(tap(10, 0), 'a');
	assert.equal(tap(0, 40), null, 'too far from any');
	assert.equal(tap(50, 0), null, 'exactly between two houses');
	assert.equal(tap(38, 9), 'b');
	assert.equal(tap(40, 11), null, 'past half the way to its neighbour: a guess');
	assert.equal(tap(21, 0, [dots[0]]), 'a');
	assert.equal(tap(23, 0, [dots[0]]), null, '22 pixels at most');
	assert.equal(tap(0, 0, []), null);
});

/* ------------------------------------------------------------ No Soliciting: which house a press means */

test('a press means the nearest house, within 40 metres', () => {
	const press = (fix, o = {}) => F.signHouse({ fix, houses: HOUSES, noted: {}, notedAt: {}, sides: F.sides(HOUSES, [OAK], 'loop'), mayGuess: true, ...o });
	assert.equal(press(at(21, 7)).house.id, 101);
	assert.ok(Math.abs(press(at(20, 5)).m - 3) < 0.1, 'and says how far it is');
	assert.equal(press(at(20, 60)), null);
	assert.equal(press(at(20, 5), { houses: [{ id: 1, lat: null, lng: null }] }), null, 'a house with no place');
});

test('pressed twice where one stands it is the same house; moved on, it is the next one on this side', () => {
	const sides = F.sides(HOUSES, [OAK], 'loop'), first = at(20, 5);
	const again = (fix, o = {}) => { const r = F.signHouse({ fix, houses: HOUSES, noted: { 101: 1 }, notedAt: { 101: first }, sides, mayGuess: true, ...o }); return r.noted ? 'noted ' + r.noted.id : r.house.id; };
	assert.equal(again(at(22, 5)), 'noted 101', 'the GPS drifting two metres is not a new house');
	assert.equal(again(at(29, 5)), 102, 'nine metres on, still nearer the first: the next house is the one meant');
	assert.equal(again(at(29, 5), { mayGuess: false }), 'noted 101', 'in the pocket nobody sees which house a guess would be');
	assert.equal(again(at(29, 5), { sides: null }), 'noted 101', 'no side known: no guess');
	assert.equal(again(at(11, 5)), 'noted 101', 'walked away from the next house: not it');
	assert.equal(again(at(29, 5), { noted: { 101: 1, 102: 1 } }), 'noted 101', 'never a house across the street, and never 25 metres off');
	assert.equal(again(at(29, 5), { notedAt: {} }), 'noted 101', 'not known where it was noted');
});

/* ------------------------------------------------------------ No Soliciting: a phone, an outbox and a server

   The phone keeps its presses the way the page does (app.js) and decides through F.press and F.undo. The server holds one record a
   house: a press adds one when there is none; an undo removes the person's own on this route, by its id or by the house. */
function story({ onRecord = false } = {}) {
	const server = { rec: onRecord ? { id: 1, by: 'other' } : null, next: 100, log: [] };
	const phone = { noted: false, record: 0, prior: false, red: onRecord, box: [], busy: null, said: [] };
	const H = 102, DROP = 40;
	const serve = (it) => {
		server.log.push(it.kind);
		if (it.kind === 'nosolicit') {
			const already = !!server.rec; if (!already) { server.rec = { id: server.next++, by: 'me' }; }
			return { id: server.rec.id, already };
		}
		const own = server.rec && server.rec.by === 'me'; if (own) { server.rec = null; }
		return { removed: !!own, on_record: !!server.rec };
	};
	const answerUndo = (r) => { if (!phone.noted) { phone.red = !!r.on_record; } };
	const queue = (kind, body, extra = {}) => phone.box.push({ kind, body: { address_id: H, drop_id: DROP, ...body }, tries: 0, ...extra });
	const api = {
		server, phone,
		/* the outbox's first item reaches the server; `lost`: its answer does not come back, and the phone tries again later */
		send(lost = false) {
			const it = phone.box[0]; if (!it) { return; }
			const r = serve(it);
			if (lost) { it.tries++; return; }
			phone.box.shift(); if (it.kind === 'nosolicit_undo') { answerUndo(r); }
		},
		sendAll() { while (phone.box.length) { api.send(); } },
		/* the first item is on its way: it can no longer be taken back */
		start() { phone.busy = phone.box[0]; },
		land() { phone.busy = null; api.send(); },
		press({ online = true, lost = false } = {}) {
			const p = F.press(phone.box, phone.busy, DROP, H); phone.box = Array.from(p.box);
			if (phone.red && !phone.noted) { phone.prior = true; }
			phone.noted = true; phone.red = true;
			if (!online || p.behind) { queue('nosolicit', {}, { held: p.held }); return () => {}; }
			const it = { kind: 'nosolicit' }; let r = null;
			/* the answer comes when the story says so */
			return () => {
				r = serve(it);
				if (lost) { if (phone.noted) { queue('nosolicit', {}, { held: true }); } else { queue('nosolicit_undo', { id: 0 }); } return; }
				if (phone.noted) { phone.record = r.id; } else if (!r.already) { queue('nosolicit_undo', { id: r.id }); }
			};
		},
		undo() {
			const u = F.undo({ box: phone.box, busy: phone.busy, drop: DROP, house: H, here: phone.noted, prior: phone.prior, record: phone.record });
			phone.said.push(u.say); if (u.say === 'asked') { return u; }
			phone.noted = false; phone.prior = false; phone.record = 0; phone.box = Array.from(u.box); phone.red = u.red;
			if (u.send) { queue('nosolicit_undo', { id: u.send.id }); }
			return u;
		},
		/* what the phone shows and what the server keeps, once everything has gone */
		agree(sign, why) { api.sendAll(); assert.equal(!!server.rec, sign, 'the server: ' + why); assert.equal(phone.red, sign, 'the phone: ' + why); assert.equal(phone.box.length, 0); },
	};
	return api;
}

test('undone after the server had it: the server\'s record goes, by its id', () => {
	const s = story(); s.press()();
	assert.equal(s.phone.record, 100);
	const u = s.undo();
	assert.deepEqual(plain(u.send), { id: 100, drop_id: 40, address_id: 102 });
	assert.equal(u.red, false, 'the house is itself again at once');
	s.agree(false, 'taken back');
});

test('pressed and undone without signal: nothing is ever sent', () => {
	const s = story(); s.press({ online: false });
	assert.equal(s.phone.box.length, 1);
	assert.equal(s.undo().send, null);
	s.agree(false, 'it never left the phone');
	assert.deepEqual(s.server.log, []);
});

test('undone while the press was on its way: the undo follows it', () => {
	const a = story(); const answer = a.press(); a.undo(); answer(); a.agree(false, 'the answer came after the undo');
	const b = story(); b.press({ online: false }); b.start(); const u = b.undo();
	assert.ok(u.send, 'the one being sent cannot be taken out');
	assert.equal(b.phone.box.length, 2);
	b.land(); b.agree(false, 'queued, being sent, undone');
});

test('undone after a press whose answer was lost: an undo is still sent', () => {
	const a = story(); const answer = a.press({ lost: true }); a.undo(); answer(); a.agree(false, 'undone before the failure showed');
	const b = story(); b.press({ lost: true })();
	assert.equal(b.phone.box[0].held, true, 'it may have landed');
	assert.ok(b.undo().send);
	b.agree(false, 'undone while it waited to be sent again');
	const c = story(); c.press({ online: false }); c.send(true);
	assert.ok(c.undo().send, 'tried once from the outbox');
	c.agree(false, 'tried and lost, then undone');
});

test('pressed again after an undo: the last word stands', () => {
	const a = story(); a.press()(); a.undo(); a.press({ online: false });
	assert.deepEqual(a.phone.box.map((i) => i.kind), ['nosolicit'], 'the waiting undo and the press cancel out');
	a.agree(true, 'recorded, undone and pressed again without signal');
	const b = story(); b.press()(); b.undo(); b.press({ online: false }); b.undo(); b.agree(false, 'and undone once more');
	const c = story(); c.press()(); c.undo(); c.start(); c.press();
	assert.deepEqual(c.phone.box.map((i) => i.kind), ['nosolicit_undo', 'nosolicit'], 'an undo already on its way goes first; the press waits behind it');
	c.land(); c.agree(true, 'pressed while the undo was being sent');
});

test('a sign on record before the walk stays, and the phone shows it again', () => {
	const a = story({ onRecord: true }); a.press()();
	const u = a.undo();
	assert.deepEqual([u.say, u.red], ['asking', true], 'red until the server answers, so it can never be ticked meanwhile');
	a.agree(true, 'somebody else\'s sign');
	const b = story({ onRecord: true });
	assert.deepEqual(plain(b.undo()), { say: 'asking', red: true, box: [], send: { id: 0, drop_id: 40, address_id: 102 } }, 'red from the server and not pressed here: the server decides');
	b.agree(true, 'not this person\'s to take back');
});

test('red from an earlier press of one\'s own, before a break: the server takes it off', () => {
	const s = story(); s.press()();
	s.phone.noted = false; s.phone.record = 0;   // resumed: the phone's own notes are gone, the dot is red from the server
	assert.equal(s.undo().red, true);
	s.agree(false, 'its own press on this route');
});

test('undone twice without signal: one undo waits', () => {
	const s = story({ onRecord: true }); s.undo(); s.undo();
	assert.deepEqual(s.phone.said, ['asking', 'asked']);
	assert.equal(s.phone.box.length, 1);
});

test('another house\'s press and another route\'s are left alone', () => {
	const other = { kind: 'nosolicit', body: { address_id: 103, drop_id: 40 }, tries: 0 }, route = { kind: 'nosolicit_undo', body: { address_id: 102, drop_id: 41 }, tries: 0 }, ticks = { kind: 'progress', body: {} };
	const box = [other, route, ticks];
	const p = F.press(box, null, 40, 102);
	assert.deepEqual([p.box.length, p.held, p.behind], [3, false, false]);
	assert.equal(F.undo({ box, busy: null, drop: 40, house: 102, here: true, prior: false, record: 5 }).box.length, 3);
});

/* ------------------------------------------------------------ finishing */

test('a No Soliciting house is never the rest, however it is known', () => {
	const mine = [{ id: 1 }, { id: 2 }, { id: 3, no_solicit: 1 }, { id: 4 }, { id: 5 }];
	assert.deepEqual(plain(F.finishCounts(mine, { 1: 99 }, { 4: 1 })), { done: 1, signs: 2, rest: 2 });
	assert.deepEqual(plain(F.finishCounts(mine, { 1: 9, 2: 9, 3: 9, 4: 9, 5: 9 }, null)), { done: 5, signs: 0, rest: 0 });
	assert.deepEqual(plain(F.finishCounts([], {}, {})), { done: 0, signs: 0, rest: 0 });
});

test('the length of a walk is told only when the phone has the whole of it', () => {
	const track = (min) => [[40, -100, 1000000], [40.001, -100, 1000000 + min * 60000]];
	assert.equal(F.wholeWalk(track(25), 25), true);
	assert.equal(F.wholeWalk(track(20), 25), true, 'four fifths of it');
	assert.equal(F.wholeWalk(track(12), 25), false, 'resumed after a break, or on another phone');
	assert.equal(F.wholeWalk(track(25), 0), false);
	assert.equal(F.wholeWalk([], 25), false);
	assert.equal(F.wholeWalk(null, null), false);
});
