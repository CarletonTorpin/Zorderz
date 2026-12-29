/**
 * Tests for the history of zdz-docs-gate.js (hist.*): the sealed copy of the billing system's own documents, in a database of
 * its own. Stand-ins for D1 and R2 (fake-cloudflare.mjs), invented data only.
 *
 *   node gateway/docs-gate/test-history.mjs                        needs Node 22.13 or newer, no packages
 *   GATE_FILE=/path/to/a/changed/copy.js node …/test-history.mjs   the same tests against another copy of the Worker
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { createHash, createHmac, randomBytes } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { FakeBucket, FakeD1 } from './fake-cloudflare.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const FILE = process.env.GATE_FILE ? resolve(process.env.GATE_FILE) : join(here, 'zdz-docs-gate.js');
const VECTORS = JSON.parse(readFileSync(join(here, '..', 'contract-vectors.json'), 'utf8')).history;
const SECRET = 'test-secret-' + randomBytes(24).toString('hex');
const T1 = '2026-01-01 08:00:00', T2 = '2026-01-02 08:00:00';

const sha = (s) => createHash('sha256').update(s).digest('hex');
const sealed = (tag, size = 60) => 's1:' + Buffer.from(('sealed ' + tag).padEnd(size, '.')).toString('base64');
let copies = 0;

/** A document as the website sends one. */
const doc = (over = {}) => ({
  kind: 'invoice', fb_id: '55501', fb_client_id: '7001', estimate_fb_id: '', number_key: sha('1001').slice(0, 32), issued: '2026-01-01', due: null, paid_on: null,
  status: 'sent', vis_state: 0, total_cents: 12500, paid_cents: 0, outstanding_cents: 12500, codes: 'AB', has_lines: 1, source: 'copy', grade: 30, fb_updated: T1,
  body_hash: sha(over.text || 'a'), kid: '0123abcd', label: sealed('label'), body: sealed('body ' + (over.text || 'a')),
  ...Object.fromEntries(Object.entries(over).filter(([k]) => k !== 'text')),
});

class Gateway {
  static async open(over = {}) {
    const g = new Gateway();
    g.env = { DB: new FakeD1(), DOCS: new FakeBucket(), HISTORY: new FakeD1(), GATE_SECRET: SECRET, ...over };
    await g.restart();
    return g;
  }
  async restart() { this.worker = (await import(pathToFileURL(FILE).href + '?history=' + ++copies)).default; }
  async rpc(op, args = {}) {
    const body = JSON.stringify({ op, args }), t = String(Math.floor(Date.now() / 1000)), n = randomBytes(24).toString('base64url');
    const headers = { 'x-zdz-time': t, 'x-zdz-nonce': n, 'x-zdz-sig': createHmac('sha256', SECRET).update(t + '\n' + n + '\n' + body).digest('hex') };
    const res = await this.worker.fetch(new Request('https://docs-gate.example.workers.dev/rpc', { method: 'POST', headers, body }), this.env, {});
    const text = await res.text(), json = JSON.parse(text);
    return { status: res.status, text, error: json.error, result: json.result };
  }
  async ok(op, args) {
    const r = await this.rpc(op, args);
    assert.equal(r.status, 200, op + ' -> ' + r.text);
    return r.result;
  }
  async refused(op, args, status, code) {
    const r = await this.rpc(op, args);
    assert.deepEqual([r.status, r.error], [status, code], op + ' -> ' + r.text);
    return r;
  }
  put(...items) { return this.ok('hist.put', { items }); }
  held(id = '55501') { return this.env.HISTORY.rows('SELECT * FROM hist WHERE fb_id = ?', id)[0]; }
}

test('without its database the history says so, and the desk works as before', async () => {
  for (const HISTORY of [undefined, 'a text', { get() {} }]) {
    const g = await Gateway.open({ HISTORY });
    for (const op of ['hist.put', 'hist.get', 'hist.find', 'hist.stats']) {
      await g.refused(op, { items: [doc()] }, 503, 'history_not_configured');
    }
    assert.ok(await g.ok('stats'));
  }
});

test('health says whether the history is bound, apart from what the desk needs', async () => {
  const ask = async (env) => (await (await Gateway.open(env)).worker.fetch(new Request('https://x.example/health'), { DB: 1, DOCS: 1, GATE_SECRET: SECRET, ...env }, {})).json();
  assert.equal((await ask({ HISTORY: new FakeD1() })).history, true);
  const none = await ask({ HISTORY: undefined });
  assert.equal(none.history, false);
  assert.ok(!('history' in none.ready), 'a desk without a history lacks nothing');
});

test("the desk's own database is refused as the history's, and nothing is made in it", async () => {
  const g = await Gateway.open();
  g.env.HISTORY = g.env.DB;
  await g.refused('hist.put', { items: [doc()] }, 503, 'history_not_configured');
  assert.equal(g.env.DB.rows("SELECT COUNT(*) AS n FROM sqlite_master WHERE name LIKE 'hist%'")[0].n, 0);
});

test('nothing outside the history opens its database, and the history opens no other', () => {
  const text = readFileSync(FILE, 'utf8');
  const at = text.indexOf('------ the history:');
  assert.ok(at > 0);
  const [before, block] = [text.slice(text.indexOf('*/'), at), text.slice(at)];
  assert.deepEqual(before.match(/env\.HISTORY/g), ['env.HISTORY'], 'once, in /health');
  assert.deepEqual(block.split('\n').filter((l) => /env\.HISTORY/.test(l) && !/^ \*|^\/\*/.test(l.trim() === l ? l : ' ' + l.trim())), ['  const db = env.HISTORY;'], 'histDb() alone');
  assert.ok(!/env\.(DB|DOCS)\b/.test(block));
});

test('a first copy, and what each answer means', async () => {
  const g = await Gateway.open();
  let r = await g.put(doc(), doc({ kind: 'estimate', fb_id: '9' }));
  assert.deepEqual(r.results.map((x) => x.r), ['new', 'new']);
  assert.equal(r.seq, 1);
  assert.match(r.epoch, /^[a-z2-7]{20}$/);
  r = await g.put(doc(), doc({ kind: 'estimate', fb_id: '9', text: 'b' }));
  assert.deepEqual(r.results.map((x) => [x.r, x.grade, x.fb_updated]), [['same', 30, T1], ['changed', 30, T1]]);
  assert.equal(r.seq, 2);
  r = await g.put(doc({ fb_updated: '2025-12-31 08:00:00', text: 'c' }));
  assert.deepEqual([r.results[0].r, r.results[0].grade, r.results[0].fb_updated], ['older', 30, T1]);
  assert.equal(g.held().body, sealed('body a'));
});

test('which version wins, for every pair the website and the gateway agree on', async () => {
  for (const v of VECTORS.wins) {
    const g = await Gateway.open();
    const as = ([grade, fb_updated, text]) => doc({ grade, fb_updated, text, has_lines: grade >= 10 ? 1 : 0 });
    await g.put(as(v.held));
    const r = (await g.put(as(v.comes))).results[0].r;
    assert.equal(r === 'changed', v.wins, JSON.stringify(v) + ' -> ' + r);
    assert.equal(g.held().body_hash, sha(v.wins ? v.comes[2] : v.held[2]));
  }
});

test('in whatever order the versions of a document come, the right one is left', async () => {
  const versions = [[0, T2, 'summary'], [10, '', 'row'], [25, T1, 'sent'], [30, T1, 'older'], [30, T2, 'newest']];
  const orders = (list) => (list.length < 2 ? [list] : list.flatMap((x, i) => orders([...list.slice(0, i), ...list.slice(i + 1)]).map((o) => [x, ...o])));
  for (const order of orders(versions)) {
    const g = await Gateway.open();
    for (const [grade, fb_updated, text] of order) {
      await g.put(doc({ grade, fb_updated, text }));
    }
    assert.equal(g.held().body_hash, sha('newest'), JSON.stringify(order));
  }
});

test('one bad document is named by its column and never holds up the others', async () => {
  const g = await Gateway.open();
  const bad = {
    kind: 'payment', fb_id: 'two words', fb_client_id: 'Alex Example', number_key: '1001', issued: '2026-02-30', status: 'Alex paid', vis_state: 3, total_cents: 1.5,
    codes: 'Alex Example', has_lines: 2, source: 'email', grade: 29, fb_updated: '2026-01-01', body_hash: 'x', kid: 'x', label: 'Alex Example', body: 's1:short',
  };
  for (const [col, v] of Object.entries(bad)) {
    const r = await g.put(doc({ [col]: v }), doc({ fb_id: '77' }));
    assert.deepEqual([r.results[0].r, r.results[0].why, r.results[1].r === 'bad'], ['bad', col, false], col);
    const left = doc();
    delete left[col];
    assert.equal((await g.put(left)).results[0].why, col, col + ' left out');
  }
  assert.equal((await g.put(doc({ fb_updated: '' }))).results[0].why, 'fb_updated', 'a whole document without a stamp');
  assert.equal((await g.put(doc({ fb_updated: '2099-01-01 00:00:00' }))).results[0].why, 'fb_updated', 'a stamp of the future');
  assert.deepEqual((await g.put(doc({ fb_id: '5' }), doc({ fb_id: '5' }))).results.map((x) => x.r), ['new', 'bad']);
  assert.equal((await g.ok('hist.put', { items: [null, 7] })).results.length, 2);
  await g.refused('hist.put', { items: [] }, 400, 'bad_request');
  await g.refused('hist.put', { items: Array.from({ length: 41 }, (_, i) => doc({ fb_id: String(i + 1) })) }, 400, 'bad_request');
  assert.equal(g.env.HISTORY.rows('SELECT COUNT(*) AS n FROM hist')[0].n, 2);
});

test('the change number does not move when every document was refused', async () => {
  const g = await Gateway.open();
  const a = await g.put(doc());
  const b = await g.put(doc({ kid: 'no' }));
  assert.deepEqual([b.epoch, b.seq], [a.epoch, a.seq]);
});

test('one document read: its row and body, logged with who opened it; not logged, not answered', async () => {
  const g = await Gateway.open();
  await g.put(doc());
  const r = await g.ok('hist.get', { kind: 'invoice', fb_id: '55501', who: 12 });
  assert.equal(r.body, sealed('body a'));
  assert.ok(!('body' in r.row) && r.row.label === sealed('label'));
  assert.deepEqual(g.env.HISTORY.rows("SELECT who, n FROM hist_log WHERE op = 'hist.get'"), [{ who: 12, n: 1 }]);
  await g.refused('hist.get', { kind: 'estimate', fb_id: '55501', who: 12 }, 404, 'not_found');
  g.env.HISTORY.before = (sql) => { if (/INSERT INTO hist_log/.test(sql)) { throw new Error('down'); } };
  await g.refused('hist.get', { kind: 'invoice', fb_id: '55501', who: 12 }, 500, 'server_error');
});

test('a number is found by its key alone, all that carry it, the newest first', async () => {
  const g = await Gateway.open();
  await g.put(doc({ fb_id: '1', issued: '2025-01-01' }), doc({ fb_id: '2', issued: '2026-01-01' }), doc({ fb_id: '3', issued: null }), doc({ fb_id: '4', kind: 'estimate' }), doc({ fb_id: '5', number_key: '' }));
  const r = await g.ok('hist.find', { kind: 'invoice', number_key: doc().number_key });
  assert.deepEqual(r.rows.map((x) => x.fb_id), ['2', '1', '3']);
  assert.ok(r.rows.every((x) => !('body' in x)));
  await g.refused('hist.find', { kind: 'invoice', number_key: '1001' }, 400, 'bad_request');
  await g.refused('hist.find', { kind: 'invoice', number_key: '' }, 400, 'bad_request');
});

test('the counts', async () => {
  const g = await Gateway.open();
  assert.deepEqual([(await g.ok('hist.stats')).rows, (await g.ok('hist.stats')).by], [0, []]);
  await g.put(doc({ fb_id: '1' }), doc({ fb_id: '2', kid: 'ffff0000' }), doc({ kind: 'estimate', fb_id: '3', grade: 0, has_lines: 0 }));
  const s = await g.ok('hist.stats');
  assert.deepEqual([s.rows, s.seq], [3, 1]);
  assert.deepEqual(s.by, [{ kind: 'estimate', grade: 0, has_lines: 0, n: 1 }, { kind: 'invoice', grade: 30, has_lines: 1, n: 2 }]);
  assert.deepEqual(s.kids, [{ kid: '0123abcd', n: 2 }, { kid: 'ffff0000', n: 1 }]);
});

test('put back to an earlier time or replaced: the website can tell, and the store goes on by itself', async () => {
  const g = await Gateway.open();
  await g.put(doc({ fb_id: '1' }));
  const before = await g.ok('hist.stats');
  await g.put(doc({ fb_id: '2' }));
  // put back: the same database, its change number behind what the website was told
  g.env.HISTORY.exec("DELETE FROM hist WHERE fb_id = '2'");
  g.env.HISTORY.exec("UPDATE hist_meta SET v = ? WHERE k = 'seq'", before.seq);
  const back = await g.ok('hist.stats');
  assert.deepEqual([back.epoch, back.seq, back.rows], [before.epoch, 1, 1]);
  // a new, empty database under a copy of the Worker that had seen the tables: one request fails, the next makes them
  g.env.HISTORY = new FakeD1();
  await g.refused('hist.put', { items: [doc()] }, 500, 'server_error');
  const fresh = await g.put(doc());
  assert.equal(fresh.results[0].r, 'new');
  assert.notEqual(fresh.epoch, before.epoch);
});

test("the change number stands above every row's, even when its own row was lost", async () => {
  const g = await Gateway.open();
  await g.put(doc({ fb_id: '1' }));
  await g.put(doc({ fb_id: '2' }));
  g.env.HISTORY.exec("DELETE FROM hist_meta WHERE k = 'seq'");
  await g.restart();
  assert.equal((await g.put(doc({ fb_id: '3' }))).seq, 3);
});

test('two copies of the Worker at once make one history', async () => {
  const g = await Gateway.open();
  const other = new Gateway();
  other.env = g.env;
  await other.restart();
  const all = await Promise.all([g, other].flatMap((x, i) => Array.from({ length: 20 }, (_, n) => x.put(doc({ fb_id: String(n + 1), fb_updated: i ? T2 : T1, text: 'v' + i })))));
  assert.equal(new Set(all.map((x) => x.epoch)).size, 1);
  assert.deepEqual(g.env.HISTORY.rows('SELECT DISTINCT body_hash, fb_updated FROM hist'), [{ body_hash: sha('v1'), fb_updated: T2 }]);
});

test('no name, number or line a document has is ever readable, in the store or in an answer', async () => {
  const g = await Gateway.open(), lines = [], real = console.error;
  console.error = (...a) => lines.push(a.join(' '));
  try {
    const r = await g.rpc('hist.put', { items: [doc({ label: 'Alex Example' }), doc({ status: 'Alex Example' }), doc()] });
    assert.ok(!r.text.includes('Alex'));
    g.env.HISTORY.before = () => { throw new Error('D1_ERROR near Alex Example'); };
    assert.ok(!(await g.rpc('hist.get', { kind: 'invoice', fb_id: '55501', who: 1 })).text.includes('Alex'));
    g.env.HISTORY.before = null;
    assert.ok(!JSON.stringify(g.env.HISTORY.rows('SELECT * FROM hist')).includes('Alex'));
    assert.deepEqual(lines, ['zdz-docs-gate: server_error Error']);
  } finally {
    console.error = real;
  }
});
