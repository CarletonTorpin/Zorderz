/**
 * Tests for zdz-docs-gate.js against stand-ins for D1 and R2 (fake-cloudflare.mjs). Invented data only.
 *
 *   node gateway/docs-gate/test-docs-gate.mjs                           needs Node 22.13 or newer, no packages
 *   GATE_FILE=/path/to/a/changed/copy.js node …/test-docs-gate.mjs      the same tests against another copy of the Worker
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { createHash, createHmac, randomBytes } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { FakeBucket, FakeD1 } from './fake-cloudflare.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const GATE = pathToFileURL(process.env.GATE_FILE ? resolve(process.env.GATE_FILE) : join(here, 'zdz-docs-gate.js')).href;
const VECTORS = JSON.parse(readFileSync(join(here, '..', 'contract-vectors.json'), 'utf8'));
const SECRET = 'test-secret-' + randomBytes(24).toString('hex');
const ADDRESS = 'https://docs-gate.example.workers.dev';
const OLD = '2020-01-01T00:00:00Z';

const sha = (s) => createHash('sha256').update(s).digest('hex');
/** Text in the shape the website seals: 's1:' + base64. The gateway must never echo it where it does not belong. */
const sealed = (tag) => 's1:' + Buffer.from(('sealed ' + tag).padEnd(48, '.')).toString('base64');
const LABEL = sealed('label');
const BODY = sealed('body');
const seconds = () => Math.floor(Date.now() / 1000);
const pid = (c) => 'p_' + c.repeat(20);
let copies = 0;
let numbers = 0;
/** A new temporary number: DESK-E-0101-AAAB, … */
const temp = (kind) => {
  const letters = 'ABCDEFGHJKMNPQRSTUVWXYZ';
  let n = numbers++, tail = '';
  for (let i = 0; i < 4; i++) { tail = letters[n % 23] + tail; n = Math.floor(n / 23); }
  return `DESK-${kind === 'invoice' ? 'I' : 'E'}-0101-${tail}`;
};

function sign(body, { time, nonce, secret } = {}) {
  const t = String(time ?? seconds());
  const n = nonce ?? randomBytes(24).toString('base64url');
  return {
    'content-type': 'application/json', 'x-zdz-time': t, 'x-zdz-nonce': n,
    'x-zdz-sig': createHmac('sha256', secret ?? SECRET).update(t + '\n' + n + '\n' + body).digest('hex'),
  };
}

/** One gateway with its own database and bucket. */
class Gateway {
  static async open({ db = new FakeD1(), bucket = new FakeBucket(), secret = SECRET } = {}) {
    const g = new Gateway();
    g.db = db;
    g.bucket = bucket;
    g.env = { DB: db, DOCS: bucket, GATE_SECRET: secret };
    g.answers = [];
    await g.restart();
    return g;
  }

  /** Another running copy of the Worker on the same database: module state starts again. */
  async restart() {
    this.worker = (await import(GATE + '?copy=' + ++copies)).default;
  }

  async send(method, path, body, headers = {}, more = {}) {
    const init = { method, headers, ...more };
    if (body !== undefined) { init.body = body; }
    const res = await this.worker.fetch(new Request(ADDRESS + path, init), this.env, {});
    const text = await res.text();
    let json = null;
    try { json = JSON.parse(text); } catch { /* kept as text */ }
    return { status: res.status, text, headers: res.headers, error: json?.error, message: json?.message, result: json?.result, json };
  }

  async rpc(op, args = {}, how = {}) {
    const body = JSON.stringify({ op, args });
    const out = await this.send('POST', '/rpc', body, sign(body, how));
    this.answers.push({ op, status: out.status, text: out.text });
    return out;
  }

  /** The same, but the operation must succeed: its result. */
  async ok(op, args = {}) {
    const r = await this.rpc(op, args);
    assert.equal(r.status, 200, op + ' -> ' + r.text);
    return r.result;
  }

  async refused(op, args, status, code) {
    const r = await this.rpc(op, args);
    assert.deepEqual([r.status, r.error], [status, code], op + ' ' + JSON.stringify(args).slice(0, 160) + ' -> ' + r.text);
    return r;
  }

  async make(kind = 'estimate', over = {}) {
    const args = { kind, number: temp(kind), total_cents: 50000, label: LABEL, body: BODY, created_by: 12, ...over };
    return (await this.ok('doc.create', args)).id;
  }

  async pay(doc, cents, over = {}) {
    return (await this.ok('pay.add', { doc_id: doc, amount_cents: cents, paid_on: '2026-01-15', method: 'check', sealed: sealed('payment'), created_by: 20, ...over })).pay;
  }

  /** Hands a document or payment over: claimed, then done. */
  async handOver(kind, id, fbId) {
    const c = await this.ok('fb.claim', { kind, id });
    assert.equal(c.claimed, true);
    await this.ok('fb.done', { kind, id, fb_id: fbId, fb_number: kind === 'doc' ? 'N-' + fbId : undefined, tries: c.tries });
  }

  async link(doc, tag = 'link') {
    const hash = sha(tag + doc + randomBytes(8).toString('hex'));
    await this.ok('doc.view', { id: doc, view_hash: hash, view_sealed: sealed(tag) });
    return hash;
  }

  doc(id) { return this.db.rows('SELECT * FROM docs WHERE id = ?', id)[0]; }
  payment(id) { return this.db.rows('SELECT * FROM pays WHERE id = ?', id)[0]; }
  files(id) { return [...this.bucket.files.keys()].filter((k) => k.startsWith('docs/' + id + '/')); }
  events(op, ref) { return this.db.rows('SELECT * FROM events WHERE op = ? AND ref = ?', op, ref); }

  /** A payment written straight into the table, as another request's would land. */
  slipIn(id, doc, cents) {
    this.db.exec(`INSERT INTO pays (id, doc_id, amount_cents, paid_on, method, sealed, created_by, created_at)
      VALUES (?, ?, ?, '2026-01-15', 'cash', ?, 1, ?)`, id, doc, cents, sealed('p'), OLD);
  }
}

/** Runs `change` once, just before the first statement that matches: another request landing in between. */
function meanwhile(g, pattern, change) {
  const seen = { fired: false };
  g.db.before = (sql) => {
    if (!seen.fired && pattern.test(sql)) {
      seen.fired = true;
      g.db.before = null;
      change();
    }
  };
  return seen;
}
/** The first matching statement takes effect and its answer is lost on the way back. */
function loseAnswer(g, pattern) {
  g.db.after = (sql) => {
    if (pattern.test(sql)) {
      g.db.after = null;
      throw new Error('D1_ERROR: Network connection lost.');
    }
  };
}

// ------------------------------------------------------------------ who may come in

test('health says which version runs and what is set, and never a value', async () => {
  const g = await Gateway.open();
  let r = await g.send('GET', '/health');
  assert.equal(r.status, 200);
  assert.deepEqual(r.json, { ok: true, service: 'zdz-docs-gate', version: '1.1.0', ready: { database: true, bucket: true, gate_secret: true }, history: false });
  assert.ok(!r.text.includes(SECRET));
  assert.equal(r.headers.get('cache-control'), 'no-store');
  assert.equal(r.headers.get('access-control-allow-origin'), null, 'no browser calls this gateway');
  g.env = { GATE_SECRET: 'short' };
  r = await g.send('GET', '/health');
  assert.deepEqual(r.json.ready, { database: false, bucket: false, gate_secret: false });
});

test('one door: everything else is not found', async () => {
  const g = await Gateway.open();
  for (const [method, path] of [['GET', '/rpc'], ['POST', '/health'], ['POST', '/other'], ['PUT', '/rpc'], ['GET', '/']]) {
    const body = method === 'GET' ? undefined : '{}';
    assert.equal((await g.send(method, path, body, sign('{}'))).status, 404, method + ' ' + path);
  }
});

test('not configured until the database, the bucket and a long enough secret are there', async () => {
  const g = await Gateway.open();
  const whole = g.env;
  const missing = [{ GATE_SECRET: undefined }, { GATE_SECRET: '' }, { GATE_SECRET: 'x'.repeat(31) }, { DB: undefined }, { DOCS: undefined }];
  for (const over of missing) {
    g.env = { ...whole, ...over };
    const body = JSON.stringify({ op: 'stats' });
    const r = await g.send('POST', '/rpc', body, sign(body, { secret: g.env.GATE_SECRET || 'x' }));
    assert.deepEqual([r.status, r.error], [503, 'not_configured']);
  }
});

test('the signature is the one the website and the test vectors make', async () => {
  const v = VECTORS.signed[0];
  const g = await Gateway.open({ secret: VECTORS.secret });
  const headers = { 'X-Zdz-Time': VECTORS.time, 'X-Zdz-Nonce': VECTORS.nonce, 'X-Zdz-Sig': v.sig };
  const real = Date.now;
  Date.now = () => Number(VECTORS.time) * 1000;
  try {
    assert.equal((await g.send('POST', '/rpc', v.over, { ...headers, 'X-Zdz-Sig': VECTORS.signed[1].sig })).status, 401);
    assert.equal((await g.send('POST', '/rpc', v.over, headers)).status, 200);
  } finally {
    Date.now = real;
  }
});

test('only the website gets in: key, body, clock and nonce are all checked, and every refusal reads the same', async () => {
  const g = await Gateway.open();
  const body = JSON.stringify({ op: 'stats', args: {} });
  assert.equal((await g.send('POST', '/rpc', body, sign(body))).status, 200);
  const refusals = {
    'the wrong key': [body, sign(body, { secret: 'another-secret-another-secret-another' })],
    'a body changed after signing': [body + ' ', sign(body)],
    'a made-up signature': [body, { ...sign(body), 'x-zdz-sig': 'f'.repeat(64) }],
    'a signature that is not one': [body, { ...sign(body), 'x-zdz-sig': 'zz' }],
    'no headers': [body, {}],
    'signed 400 seconds ago': [body, sign(body, { time: seconds() - 400 })],
    'signed 400 seconds ahead': [body, sign(body, { time: seconds() + 400 })],
    'a time that is not a number': [body, sign(body, { time: 'now' })],
    'a short nonce': [body, sign(body, { nonce: 'short' })],
    'a nonce with a character outside the set': [body, sign(body, { nonce: 'a'.repeat(30) + '!' })],
  };
  for (const [why, [b, headers]] of Object.entries(refusals)) {
    const r = await g.send('POST', '/rpc', b, headers);
    assert.deepEqual([r.status, r.text], [401, '{"ok":false,"error":"unauthorized"}'], why);
  }
  assert.equal((await g.send('POST', '/rpc', body, sign(body, { time: seconds() - 250 }))).status, 200, 'clocks drift: 250 seconds is fine');
});

test('a request is good once: the same one again is refused', async () => {
  const g = await Gateway.open();
  const body = JSON.stringify({ op: 'stats' });
  const once = sign(body);
  assert.equal((await g.send('POST', '/rpc', body, once)).status, 200);
  assert.equal((await g.send('POST', '/rpc', body, once)).status, 401);
  assert.equal(g.db.rows('SELECT COUNT(*) AS n FROM nonces')[0].n, 1);
  // Nonces are cleared once their time is over (their requests could not be used again anyway), and never before.
  g.db.exec('UPDATE nonces SET at = ?', seconds() - 1000);
  g.db.exec("INSERT INTO nonces (nonce, at) VALUES ('still-in-its-time', ?)", seconds() - 600);
  await g.restart();
  await g.ok('stats');
  assert.deepEqual(g.db.rows('SELECT COUNT(*) AS n FROM nonces')[0].n, 2);
});

test('nothing touches the database, and no body is read, for a request that is not signed', async () => {
  const g = await Gateway.open();
  let statements = 0;
  g.db.before = () => { statements++; };
  let pulled = 0;
  const chunk = new Uint8Array(64 * 1024).fill(32);
  const endless = () => new ReadableStream({ pull(c) { pulled += chunk.byteLength; c.enqueue(chunk); } }, { highWaterMark: 0 });
  let r = await g.send('POST', '/rpc', endless(), { 'content-type': 'application/json' }, { duplex: 'half' });
  assert.deepEqual([r.status, pulled, statements], [401, 0, 0]);
  // Headers in the right shape: read to the cap and no further, then refused.
  r = await g.send('POST', '/rpc', endless(), sign('{}'), { duplex: 'half' });
  assert.equal(r.status, 413);
  assert.ok(pulled <= 1.5 * 1024 * 1024, 'read ' + pulled);
  const long = { method: 'POST', url: ADDRESS + '/rpc', headers: new Headers({ ...sign('{}'), 'content-length': String(500 * 1024 * 1024) }), get body() { throw new Error('read'); } };
  assert.equal((await g.worker.fetch(long, g.env, {})).status, 413, 'a length over the cap is refused from the header alone');
  const big = JSON.stringify({ op: 'stats', args: { pad: 'x'.repeat(1024 * 1024) } });
  assert.equal((await g.send('POST', '/rpc', big, sign(big))).status, 413);
  assert.equal(statements, 0);
});

test('a signed request must still be a request', async () => {
  const g = await Gateway.open();
  for (const body of ['not json', '[]', 'null', '{}', '{"op":5}', '{"op":"stats","args":[]}', '{"op":"stats","args":"x"}']) {
    const r = await g.send('POST', '/rpc', body, sign(body));
    assert.deepEqual([r.status, r.error], [400, 'bad_request'], body);
  }
  for (const op of ['drop.tables', '__proto__', 'constructor', 'toString', 'DOC.GET', 'doc.get ']) {
    await g.refused(op, {}, 400, 'unknown_op');
  }
});

// ------------------------------------------------------------------ documents

test('a document is made: a draft waiting to be handed over, its file under its own key', async () => {
  const g = await Gateway.open();
  const number = temp('estimate');
  const r = await g.ok('doc.create', { kind: 'estimate', number, total_cents: 45000, label: LABEL, body: BODY, created_by: 12 });
  assert.match(r.id, /^d_[a-z2-7]{20}$/);
  assert.deepEqual([r.version, r.number], [1, number]);
  const row = g.doc(r.id);
  assert.deepEqual([row.status, row.fb_state, row.total_cents, row.paid_cents, row.created_by, row.version], ['draft', 'waiting', 45000, 0, 12, 1]);
  assert.match(row.body_key, new RegExp('^docs/' + r.id + '/v1-[a-z2-7]{8}\\.json$'));
  assert.equal(g.bucket.files.get(row.body_key), BODY);
  assert.equal(g.events('doc.create', r.id).length, 1);
});

test('a number is a temporary number of the right kind, and is used once', async () => {
  const g = await Gateway.open();
  const make = (over) => ({ kind: 'estimate', number: 'DESK-E-0101-AAAA', total_cents: 1, label: LABEL, body: BODY, created_by: 1, ...over });
  for (const n of ['DESK-E-0101-AAA', 'DESK-E-0101-AAAO', 'DESK-E-0101-A1AA', '1001', 'DESK-X-0101-AAAA', 'desk-e-0101-aaaa', ' DESK-E-0101-AAAA']) {
    await g.refused('doc.create', make({ number: n }), 400, 'bad_number');
  }
  await g.refused('doc.create', make({ kind: 'invoice' }), 400, 'number_kind');
  await g.refused('doc.create', make({ number: 'DESK-I-0101-AAAA' }), 400, 'number_kind');
  await g.ok('doc.create', make());
  const files = g.bucket.files.size;
  await g.refused('doc.create', make({ total_cents: 2 }), 409, 'number_taken');
  assert.equal(g.bucket.files.size, files, 'no file is left behind');
});

test('what a document may hold', async () => {
  const g = await Gateway.open();
  const args = () => ({ kind: 'estimate', number: temp('estimate'), total_cents: 5, label: LABEL, body: BODY, created_by: 1 });
  const wrong = [{ total_cents: -1 }, { total_cents: 1.5 }, { total_cents: 1e12 + 1 }, { total_cents: undefined }, { label: '' }, { label: 5 },
    { created_by: 'x' }, { created_by: -1 }, { kind: 'order' }, { from_doc: 'x' }, { from_fb: "1'; --" }];
  for (const over of wrong) {
    await g.refused('doc.create', { ...args(), ...over }, 400, 'bad_request');
  }
  await g.refused('doc.create', { ...args(), body: 's1:' + 'A'.repeat(512 * 1024) }, 413, 'too_large');
  await g.refused('doc.create', { ...args(), label: 's1:' + 'A'.repeat(4096) }, 413, 'too_large');
  assert.equal(g.bucket.files.size, 0);
});

test('a customer detail that is not sealed is refused, wherever it is offered', async () => {
  const g = await Gateway.open();
  const id = await g.make();
  const inv = await g.make('invoice');
  const readable = ['Alex Example, 100 Main St', 's1:', 's1:Alex', 's1:' + 'A'.repeat(57), 's2:' + 'A'.repeat(56), '{"name":"Alex"}',
    's1:Alex Example, 100 Main St, Springfield, 555-0100, alex@example.com'];
  for (const text of readable) {
    const doc = { kind: 'estimate', number: temp('estimate'), total_cents: 1, label: LABEL, body: BODY, created_by: 1 };
    await g.refused('doc.create', { ...doc, label: text }, 400, 'not_sealed');
    await g.refused('doc.create', { ...doc, body: text }, 400, 'not_sealed');
    await g.refused('doc.update', { id, base_version: 1, total_cents: 1, label: LABEL, body: text, updated_by: 1 }, 400, 'not_sealed');
    await g.refused('pay.add', { doc_id: inv, amount_cents: 1, paid_on: '2026-01-15', method: 'cash', sealed: text, created_by: 1 }, 400, 'not_sealed');
    const r = await g.refused('doc.view', { id, view_hash: sha('x'), view_sealed: text }, 400, 'not_sealed');
    assert.ok(!r.text.includes('Alex'), 'and it is not repeated in the answer');
  }
  assert.equal(g.bucket.files.size, 2);
  assert.equal(g.doc(id).view_hash, null);
});

test('an invoice can come from an estimate here, or from one in the billing system', async () => {
  const g = await Gateway.open();
  const est = await g.make('estimate');
  const inv = await g.make('invoice', { from_doc: est, from_fb: 'EST-1001/2' });
  assert.deepEqual([g.doc(inv).from_doc, g.doc(inv).from_fb], [est, 'EST-1001/2']);
  const args = { kind: 'invoice', number: temp('invoice'), total_cents: 5, label: LABEL, body: BODY, created_by: 1 };
  await g.refused('doc.create', { ...args, from_doc: 'd_' + 'a'.repeat(20) }, 400, 'bad_from_doc');
  await g.refused('doc.create', { ...args, from_doc: inv }, 400, 'bad_from_doc');
});

test('reading a document: its row, its latest file and its payments, and never where the file is', async () => {
  const g = await Gateway.open();
  const id = await g.make('estimate', { number: 'DESK-E-0101-ZZZZ' });
  const r = await g.ok('doc.get', { id });
  assert.equal(r.body, BODY);
  assert.equal(r.doc.label, LABEL);
  assert.deepEqual(r.pays, []);
  for (const hidden of ['body_key', 'view_hash', 'view_sealed']) {
    assert.ok(!(hidden in r.doc), hidden);
  }
  assert.equal((await g.ok('doc.find', { number: 'DESK-E-0101-ZZZZ' })).doc.id, id);
  await g.refused('doc.find', { number: 'DESK-E-0101-YYYY' }, 404, 'not_found');
  await g.refused('doc.find', { number: '1001' }, 400, 'bad_number');
  await g.refused('doc.get', { id: 'd_' + 'b'.repeat(20) }, 404, 'not_found');
  await g.refused('doc.get', { id: "x' OR 1=1 --" }, 400, 'bad_request');
});

test('an edit makes the next version and keeps the one before; an edit of an old version is refused', async () => {
  const g = await Gateway.open();
  const id = await g.make();
  const edit = (base, tag, cents = 47500) => ({ id, base_version: base, total_cents: cents, label: LABEL, body: sealed(tag), updated_by: 14 });
  assert.deepEqual(await g.ok('doc.update', edit(1, 'two')), { id, version: 2 });
  const r = await g.ok('doc.get', { id });
  assert.deepEqual([r.body, r.doc.total_cents, r.doc.updated_by, g.files(id).length], [sealed('two'), 47500, 14, 2]);
  await g.refused('doc.update', edit(1, 'stale'), 409, 'changed');
  assert.equal(g.files(id).length, 2, 'the refused edit leaves no file');
  await g.refused('doc.update', { ...edit(2, 'x'), id: 'd_' + 'c'.repeat(20) }, 404, 'not_found');
});

test('two edits of one version at once: one wins, the other is told, and the winner keeps its file', async () => {
  const g = await Gateway.open();
  const id = await g.make();
  const edit = (tag) => g.rpc('doc.update', { id, base_version: 1, total_cents: 1000, label: LABEL, body: sealed(tag), updated_by: 1 });
  let release;
  g.bucket.hold = new Promise((res) => { release = res; });
  const slow = edit('slow');                                   // its file is stored; its row is not written yet
  await new Promise((res) => setTimeout(res, 15));
  const fast = await edit('fast');
  release();
  const lost = await slow;
  assert.deepEqual([fast.status, lost.status, lost.error], [200, 409, 'changed']);
  assert.equal((await g.ok('doc.get', { id })).body, sealed('fast'));
  assert.equal(g.files(id).length, 2, 'one file per version');
});

test('one number made twice at once: one document, and no stray file', async () => {
  const g = await Gateway.open();
  const make = (tag) => g.rpc('doc.create', { kind: 'estimate', number: 'DESK-E-0101-RACE', total_cents: 1, label: LABEL, body: sealed(tag), created_by: 1 });
  let release;
  g.bucket.hold = new Promise((res) => { release = res; });
  const slow = make('slow');
  await new Promise((res) => setTimeout(res, 15));
  const fast = await make('fast');
  release();
  const lost = await slow;
  assert.deepEqual([fast.status, lost.status, lost.error], [200, 409, 'number_taken']);
  assert.deepEqual([...g.bucket.files.values()], [sealed('fast')]);
  // The database can name the clash only in the error's cause: still a taken number, still no stray file.
  g.db.exec("UPDATE docs SET number = 'DESK-E-0101-HADE'");
  const real = g.db.batch.bind(g.db);
  g.db.batch = async (st) => { try { return await real(st); } catch (e) { throw Object.assign(new Error('D1_ERROR'), { cause: e }); } };
  const seen = meanwhile(g, /INSERT INTO docs/, () => g.db.exec("UPDATE docs SET number = 'DESK-E-0101-RACE'"));
  const third = await make('third');
  assert.deepEqual([seen.fired, third.status, third.error, g.bucket.files.size], [true, 409, 'number_taken', 1]);
});

test('the list: newest first, by kind and by who made it, in pages that neither skip nor repeat', async () => {
  const g = await Gateway.open();
  const ids = [];
  for (let i = 0; i < 7; i++) {
    ids.push(await g.make(i % 2 ? 'invoice' : 'estimate', { created_by: i < 2 ? 12 : 3 }));
  }
  g.db.exec("UPDATE docs SET updated_at = '2026-01-15T10:00:00Z'");   // all in one second: the id decides
  g.db.exec("UPDATE docs SET updated_at = '2026-01-15T11:00:00Z' WHERE id = ?", ids[3]);
  const all = await g.ok('doc.list');
  const order = all.docs.map((d) => d.updated_at + '|' + d.id);
  assert.deepEqual(order, [...order].sort().reverse());
  assert.deepEqual([all.docs[0].id, all.next], [ids[3], null]);
  assert.ok(!JSON.stringify(all).includes(BODY), 'no bodies in a list');
  const seen = [];
  let before, pages = 0;
  do {
    const r = await g.ok('doc.list', { limit: 3, before });
    seen.push(...r.docs.map((d) => d.id));
    before = r.next;
    pages++;
  } while (before && pages < 10);
  assert.deepEqual([seen.length, new Set(seen).size, pages], [7, 7, 3]);
  assert.equal((await g.ok('doc.list', { kind: 'invoice' })).docs.length, 3);
  assert.equal((await g.ok('doc.list', { created_by: 12 })).docs.length, 2);
  assert.equal((await g.ok('doc.list', { created_by: 14 })).docs.length, 0);
  await g.ok('doc.void', { id: ids[0], by: 1 });
  assert.equal((await g.ok('doc.list', { open_only: true })).docs.length, 6);
  await g.refused('doc.list', { before: "2026' OR 1=1" }, 400, 'bad_request');
  await g.refused('doc.list', { limit: 201 }, 400, 'bad_request');
  await g.refused('doc.list', { limit: 0 }, 400, 'bad_request');
});

test('an emailed document says so, and counts each time', async () => {
  const g = await Gateway.open();
  const id = await g.make();
  await g.ok('doc.emailed', { id, by: 12 });
  const { doc } = await g.ok('doc.emailed', { id, by: 12 });
  assert.deepEqual([doc.status, doc.emailed_count], ['emailed', 2]);
  assert.match(doc.emailed_at, /Z$/);
  await g.refused('doc.emailed', { id: 'd_' + 'b'.repeat(20) }, 404, 'not_found');
});

// ------------------------------------------------------------------ payments

test('a payment is recorded on an invoice, and the invoice says what is paid', async () => {
  const g = await Gateway.open();
  const inv = await g.make('invoice');
  const args = { doc_id: inv, amount_cents: 20000, paid_on: '2026-01-15', method: 'check', sealed: sealed('p'), created_by: 20 };
  const r = await g.ok('pay.add', args);
  assert.deepEqual([r.pay.amount_cents, r.doc.paid_cents, r.pay.fb_state], [20000, 20000, 'waiting']);
  assert.equal(g.events('pay.add', r.pay.id).length, 1);
  const over = await g.refused('pay.add', { ...args, amount_cents: 30001 }, 409, 'over');
  assert.ok(!over.text.includes('s1:'));
  await g.refused('pay.add', { ...args, doc_id: await g.make('estimate') }, 409, 'not_invoice');
  await g.refused('pay.add', { ...args, doc_id: 'd_' + 'b'.repeat(20) }, 404, 'not_found');
});

test('what a payment may be: a real date, more than nothing, and a method code from the business\'s own list', async () => {
  const g = await Gateway.open();
  const inv = await g.make('invoice');
  const args = { doc_id: inv, amount_cents: 100, paid_on: '2026-01-15', method: 'cash', sealed: sealed('p'), created_by: 20 };
  const wrong = [{ paid_on: '2026-02-30' }, { paid_on: '01/15/2026' }, { amount_cents: 0 }, { amount_cents: '1.5' }, { method: '' },
    { method: 'Bank Transfer' }, { method: '4111111111111111' }, { method: 'x'.repeat(25) }, { method: 5 }];
  for (const over of wrong) {
    await g.refused('pay.add', { ...args, ...over }, 400, 'bad_request');
  }
  for (const method of ['phone', 'check', 'cash', 'bank_transfer', 'net30']) {
    assert.equal((await g.ok('pay.add', { ...args, method })).pay.method, method);
  }
});

test('a payment repeated after a lost answer is recorded once', async () => {
  const g = await Gateway.open();
  const inv = await g.make('invoice');
  const args = { id: pid('k'), doc_id: inv, amount_cents: 30000, paid_on: '2026-01-15', method: 'phone', sealed: sealed('p'), created_by: 1 };
  loseAnswer(g, /INSERT OR IGNORE INTO pays/);
  assert.equal((await g.rpc('pay.add', args)).status, 500);
  const again = await g.ok('pay.add', args);
  assert.deepEqual([again.pay.id, again.doc.paid_cents, g.db.rows('SELECT COUNT(*) AS n FROM pays')[0].n], [pid('k'), 30000, 1]);
  await g.refused('pay.add', { ...args, doc_id: await g.make('invoice') }, 409, 'id_taken');
  // The repeat arrives while the first is still being written: it is answered the payment that got there first.
  const seen = meanwhile(g, /INSERT OR IGNORE INTO pays/, () => g.slipIn(pid('m'), inv, 100));
  const r = await g.ok('pay.add', { ...args, id: pid('m'), amount_cents: 100 });
  assert.deepEqual([seen.fired, r.pay.id, r.pay.created_at], [true, pid('m'), OLD]);
  // Taken by another invoice's payment in that moment: refused, never answered as this one's.
  meanwhile(g, /INSERT OR IGNORE INTO pays/, () => g.slipIn(pid('n'), 'd_' + 'z'.repeat(20), 100));
  await g.refused('pay.add', { ...args, id: pid('n'), amount_cents: 100 }, 409, 'id_taken');
});

test('payments can never add up to more than the invoice, whatever lands in between', async () => {
  const g = await Gateway.open();
  const inv = await g.make('invoice', { total_cents: 45000 });
  const add = (cents) => g.rpc('pay.add', { doc_id: inv, amount_cents: cents, paid_on: '2026-01-15', method: 'phone', sealed: sealed('p'), created_by: 20 });
  const both = await Promise.all([add(30000), add(30000)]);
  assert.deepEqual(both.map((r) => r.status).sort(), [200, 409]);
  // The balance is counted again inside the write, from the payments themselves.
  const late = meanwhile(g, /INSERT OR IGNORE INTO pays/, () => g.slipIn(pid('z'), inv, 10000));
  const r = await add(10000);
  assert.deepEqual([late.fired, r.status, r.error], [true, 409, 'over']);
  assert.equal(g.db.rows('SELECT SUM(amount_cents) AS n FROM pays WHERE doc_id = ? AND void = 0', inv)[0].n, 40000);
  // Voided in between: it says void, not "over".
  const inv2 = await g.make('invoice');
  meanwhile(g, /INSERT OR IGNORE INTO pays/, () => g.db.exec("UPDATE docs SET status = 'void', fb_state = 'void' WHERE id = ?", inv2));
  await g.refused('pay.add', { doc_id: inv2, amount_cents: 1, paid_on: '2026-01-15', method: 'cash', sealed: sealed('p'), created_by: 1 }, 409, 'void');
});

test('a total can never be edited below what is paid, even by a payment that lands mid-edit', async () => {
  const g = await Gateway.open();
  const inv = await g.make('invoice');
  await g.pay(inv, 40000);
  const edit = (cents) => ({ id: inv, base_version: 1, total_cents: cents, label: LABEL, body: sealed('e'), updated_by: 1 });
  await g.refused('doc.update', edit(10000), 409, 'below_paid');
  const seen = meanwhile(g, /^\s*UPDATE docs SET version/, () => g.slipIn(pid('y'), inv, 2000));
  await g.refused('doc.update', edit(41000), 409, 'below_paid');
  assert.ok(seen.fired);
  assert.equal(g.files(inv).length, 1, 'no refused edit leaves a file');
});

// ------------------------------------------------------------------ voiding

test('voiding: the same answer twice, logged once, and nothing changes a void document', async () => {
  const g = await Gateway.open();
  const id = await g.make();
  for (let i = 0; i < 2; i++) {
    const { doc } = await g.ok('doc.void', { id, by: 1 });
    assert.deepEqual([doc.status, doc.fb_state], ['void', 'void']);
  }
  assert.equal(g.events('doc.void', id).length, 1);
  await g.refused('doc.update', { id, base_version: 1, total_cents: 1, label: LABEL, body: BODY, updated_by: 1 }, 409, 'locked');
  assert.equal((await g.ok('doc.emailed', { id })).doc.status, 'void');
  await g.refused('doc.void', { id: 'd_' + 'b'.repeat(20) }, 404, 'not_found');
  // Another press gets there between this one's read and its write: both are told it is void.
  const two = await g.make();
  const seen = meanwhile(g, /^\s*UPDATE docs SET status = 'void'/, () => g.db.exec("UPDATE docs SET status = 'void', fb_state = 'void' WHERE id = ?", two));
  assert.equal((await g.ok('doc.void', { id: two, by: 3 })).doc.status, 'void');
  assert.deepEqual([seen.fired, g.events('doc.void', two).length], [true, 0]);
});

test('an invoice with live payments is not voided; its payments are voided first, and then it owes again', async () => {
  const g = await Gateway.open();
  const inv = await g.make('invoice');
  const p = await g.pay(inv, 20000);
  await g.refused('doc.void', { id: inv, by: 1 }, 409, 'has_payments');
  const r = await g.ok('pay.void', { id: p.id, by: 1 });
  assert.deepEqual([r.pay.void, r.pay.fb_state, r.doc.paid_cents], [1, 'void', 0]);
  assert.equal((await g.ok('pay.void', { id: p.id, by: 1 })).doc.paid_cents, 0);
  assert.equal(g.events('pay.void', p.id).length, 1);
  await g.ok('doc.void', { id: inv, by: 1 });
  await g.refused('pay.void', { id: pid('q') }, 404, 'not_found');
  await g.refused('pay.void', { id: 'x' }, 400, 'bad_request');
  // A payment recorded between the read and the write keeps the invoice; one voided by another press reads as void.
  const inv2 = await g.make('invoice');
  meanwhile(g, /^\s*UPDATE docs SET status = 'void'/, () => g.slipIn(pid('n'), inv2, 1));
  await g.refused('doc.void', { id: inv2, by: 1 }, 409, 'has_payments');
  meanwhile(g, /^\s*UPDATE pays SET void = 1/, () => g.db.exec("UPDATE pays SET void = 1, fb_state = 'void' WHERE id = ?", pid('n')));
  assert.equal((await g.ok('pay.void', { id: pid('n'), by: 3 })).pay.void, 1);
  assert.equal(g.events('pay.void', pid('n')).length, 0);
});

// ------------------------------------------------------------------ the line to the billing system

test('the line: waiting documents oldest first with their files, never a void one; a payment only after its invoice', async () => {
  const g = await Gateway.open();
  const a = await g.make('estimate'), b = await g.make('invoice'), gone = await g.make();
  await g.ok('doc.void', { id: gone });
  const p = await g.pay(b, 15000);
  let q = await g.ok('fb.queue', { limit: 20 });
  assert.deepEqual(q.docs.map((x) => x.doc.id), [a, b]);
  assert.equal(q.docs[0].body, BODY);
  assert.deepEqual([q.pays, q.missing_body], [[], []]);
  assert.deepEqual(await g.ok('fb.claim', { kind: 'pay', id: p.id }), { claimed: false });
  await g.handOver('doc', b, '770001');
  q = await g.ok('fb.queue', { limit: 20 });
  assert.deepEqual([q.docs.map((x) => x.doc.id), q.pays.map((x) => x.id)], [[a], [p.id]]);
  assert.deepEqual([q.pays[0].doc_fb_id, q.pays[0].doc_number], ['770001', g.doc(b).number]);
  assert.deepEqual(await g.ok('fb.claim', { kind: 'pay', id: p.id }), { claimed: true, tries: 1 });
  await g.ok('fb.done', { kind: 'pay', id: p.id, fb_id: '330001', tries: 1 });
  assert.deepEqual([g.payment(p.id).fb_state, g.payment(p.id).fb_id], ['done', '330001']);
  for (let i = 0; i < 6; i++) { await g.make(); }
  assert.equal((await g.ok('fb.queue')).docs.length, 5, 'five unless asked for more');
  await g.refused('fb.queue', { limit: 21 }, 400, 'bad_request');
});

test('a claim is had once, and closes the document until it is settled', async () => {
  const g = await Gateway.open();
  const id = await g.make();
  assert.deepEqual(await g.ok('fb.claim', { kind: 'doc', id }), { claimed: true, tries: 1, version: 1, body: BODY });
  assert.deepEqual(await g.ok('fb.claim', { kind: 'doc', id }), { claimed: false });
  await g.refused('doc.update', { id, base_version: 1, total_cents: 1, label: LABEL, body: BODY, updated_by: 1 }, 409, 'locked');
  await g.refused('doc.void', { id, by: 1 }, 409, 'sent_to_billing');
  await g.ok('fb.done', { kind: 'doc', id, fb_id: '880123', fb_number: '9934', fb_client_id: '55501', tries: 1 });
  const row = g.doc(id);
  assert.deepEqual([row.fb_state, row.fb_id, row.fb_number, row.fb_client_id, row.fb_note], ['done', '880123', '9934', '55501', null]);
  await g.refused('fb.done', { kind: 'doc', id, fb_id: '1', tries: 1 }, 409, 'bad_state');
  await g.refused('doc.void', { id, by: 1 }, 409, 'sent_to_billing');
  await g.refused('fb.claim', { kind: 'order', id }, 400, 'bad_request');
  await g.refused('fb.claim', { kind: 'pay', id }, 400, 'bad_request');
});

test('a claim answers the document as it is then, not as the line showed it', async () => {
  const g = await Gateway.open();
  const id = await g.make('invoice');
  assert.equal((await g.ok('fb.queue')).docs[0].body, BODY);
  await g.ok('doc.update', { id, base_version: 1, total_cents: 90000, label: LABEL, body: sealed('edited'), updated_by: 2 });
  assert.deepEqual(await g.ok('fb.claim', { kind: 'doc', id }), { claimed: true, tries: 1, version: 2, body: sealed('edited') });
});

test('the ids of any billing system are taken; a sentence or an address is not', async () => {
  const g = await Gateway.open();
  for (const fb_id of ['880123', 'inv:0-ChA4_3sU9', '8a1f2b3c-0000-4000-8000-000000000001', 'in_1Q2w3E']) {
    const id = await g.make();
    const { tries } = await g.ok('fb.claim', { kind: 'doc', id });
    await g.ok('fb.done', { kind: 'doc', id, fb_id, fb_number: 'INV-2026/001', tries });
    assert.deepEqual([g.doc(id).fb_id, g.doc(id).fb_number], [fb_id, 'INV-2026/001']);
  }
  const id = await g.make();
  const { tries } = await g.ok('fb.claim', { kind: 'doc', id });
  const wrong = [{ fb_id: "1' OR '1'='1" }, { fb_id: '' }, { fb_id: 'alex@example.com' }, { fb_id: 'x'.repeat(65) }, { fb_number: 'No. 5 for Alex' },
    { fb_client_id: 'alex@example.com' }, { tries: 'two' }, { tries: 0 }];
  for (const over of wrong) {
    await g.refused('fb.done', { kind: 'doc', id, fb_id: '1', tries, ...over }, 400, 'bad_request');
  }
});

test('put back only by the holder of the claim: waiting again, with what went wrong, and still open to edits', async () => {
  const g = await Gateway.open();
  const id = await g.make();
  await g.refused('fb.back', { kind: 'doc', id, note: 'x', tries: 1 }, 409, 'bad_state');
  const { tries } = await g.ok('fb.claim', { kind: 'doc', id });
  await g.refused('fb.back', { kind: 'doc', id, note: 'x' }, 400, 'bad_request');
  await g.ok('fb.back', { kind: 'doc', id, note: 'could not be reached ' + 'x'.repeat(400), tries });
  assert.deepEqual([g.doc(id).fb_state, g.doc(id).fb_checked, g.doc(id).fb_note.length], ['waiting', 0, 300]);
  await g.ok('doc.update', { id, base_version: 1, total_cents: 1, label: LABEL, body: BODY, updated_by: 1 });
  await g.ok('doc.void', { id, by: 1 });
  const inv = await g.make('invoice');
  const p = await g.pay(inv, 100);
  await g.handOver('doc', inv, '1');
  const c = await g.ok('fb.claim', { kind: 'pay', id: p.id });
  await g.refused('pay.void', { id: p.id, by: 1 }, 409, 'sent_to_billing');
  await g.ok('fb.back', { kind: 'pay', id: p.id, note: 'not sent', tries: c.tries });
  await g.ok('pay.void', { id: p.id, by: 1 });
});

test('a note says what went wrong, and never how to reach a customer', async () => {
  const g = await Gateway.open();
  const id = await g.make();
  const notes = {
    'refused: alex.example+1@mail.example.com is already used': 'refused: [email] is already used',
    'call (555) 010-0123 or 555.010.0123, +1 555 010 0123': 'call [number] or [number], [number]',
    '+44 (0)20 7946 0000; 020 7946 0000; (02) 5550 0123; 0555 12 34 56': '[number]; [number]; [number]; [number]',
    'no answer client=55501@v2 twin=5550100123': 'no answer client=55501@v2 twin=5550100123',
    'code 429; DESK-E-0101-AAAA; id 880123': 'code 429; DESK-E-0101-AAAA; id 880123',
    'DESK-I-0101-2345 is #0001002345 of 2026-01-15, 1,200.50': 'DESK-I-0101-2345 is #0001002345 of 2026-01-15, 1,200.50',
  };
  for (const [sent, kept] of Object.entries(notes)) {
    const { tries } = await g.ok('fb.claim', { kind: 'doc', id });
    await g.ok('fb.back', { kind: 'doc', id, note: sent, tries });
    assert.equal(g.doc(id).fb_note, kept);
  }
  const { tries } = await g.ok('fb.claim', { kind: 'doc', id });
  await g.ok('fb.check', { kind: 'doc', id, note: 'x'.repeat(290) + ' alex@example.com', tries });
  assert.equal(g.doc(id).fb_note, 'x'.repeat(290) + ' [email]');
});

test('once in doubt it is a person\'s to settle: never claimed, edited or voided by itself again', async () => {
  const g = await Gateway.open();
  const id = await g.make();
  const { tries } = await g.ok('fb.claim', { kind: 'doc', id });
  await g.refused('fb.check', { kind: 'doc', id, note: 'x' }, 400, 'bad_request');
  await g.ok('fb.check', { kind: 'doc', id, note: 'no answer', tries });
  assert.deepEqual([g.doc(id).fb_state, g.doc(id).fb_checked], ['check', 1]);
  assert.deepEqual(await g.ok('fb.claim', { kind: 'doc', id }), { claimed: false });
  await g.refused('doc.void', { id, by: 1 }, 409, 'sent_to_billing');
  await g.ok('fb.retry', { kind: 'doc', id, by: 1 });
  assert.deepEqual([g.doc(id).fb_state, g.doc(id).fb_note], ['waiting', 'no answer'], 'sent again, and what went wrong is kept');
  // It may already be over there: still closed, though it is waiting.
  await g.refused('doc.update', { id, base_version: 1, total_cents: 1, label: LABEL, body: BODY, updated_by: 1 }, 409, 'locked');
  await g.refused('doc.void', { id, by: 1 }, 409, 'sent_to_billing');
  await g.refused('fb.retry', { kind: 'doc', id, by: 1 }, 409, 'bad_state');
  // The same for a payment.
  const inv = await g.make('invoice');
  const p = await g.pay(inv, 100);
  await g.handOver('doc', inv, '1');
  const c = await g.ok('fb.claim', { kind: 'pay', id: p.id });
  await g.ok('fb.check', { kind: 'pay', id: p.id, note: 'no answer', tries: c.tries });
  await g.ok('fb.retry', { kind: 'pay', id: p.id, by: 1 });
  assert.equal(g.payment(p.id).fb_checked, 1);
  await g.refused('pay.void', { id: p.id, by: 1 }, 409, 'sent_to_billing');
  await g.refused('fb.retry', { kind: 'pay', id: pid('q') }, 404, 'not_found');
});

test('a run whose claim was taken over can change nothing', async () => {
  const g = await Gateway.open();
  const id = await g.make();
  const first = await g.ok('fb.claim', { kind: 'doc', id });
  g.db.exec('UPDATE docs SET fb_at = ? WHERE id = ?', OLD, id);
  assert.deepEqual(await g.ok('fb.stuck'), { moved: 1 });
  await g.ok('fb.retry', { kind: 'doc', id, by: 1 });
  const second = await g.ok('fb.claim', { kind: 'doc', id });
  assert.deepEqual([first.tries, second.tries], [1, 2]);
  await g.refused('fb.back', { kind: 'doc', id, note: 'x', tries: first.tries }, 409, 'bad_state');
  await g.refused('fb.check', { kind: 'doc', id, note: 'x', tries: first.tries }, 409, 'bad_state');
  await g.refused('fb.done', { kind: 'doc', id, fb_id: '1', tries: first.tries }, 409, 'bad_state');
  assert.equal(g.doc(id).fb_state, 'sending');
  await g.ok('fb.done', { kind: 'doc', id, fb_id: '2', tries: second.tries });
});

test('"entered by hand" settles only what is in doubt, never over a run that is sending', async () => {
  const g = await Gateway.open();
  const id = await g.make();
  await g.refused('fb.done', { kind: 'doc', id, fb_id: 'manual' }, 409, 'bad_state');
  const { tries } = await g.ok('fb.claim', { kind: 'doc', id });
  await g.refused('fb.done', { kind: 'doc', id, fb_id: 'manual' }, 409, 'bad_state');
  await g.ok('fb.check', { kind: 'doc', id, note: 'no answer', tries });
  await g.ok('fb.done', { kind: 'doc', id, fb_id: 'manual', fb_number: '9950' });
  assert.deepEqual([g.doc(id).fb_state, g.doc(id).fb_number], ['done', '9950']);
});

test('a run that was cut off: after a while its item goes to a person, and keeps the note it had', async () => {
  const g = await Gateway.open();
  const id = await g.make(), fresh = await g.make(), noted = await g.make(), waiting = await g.make();
  for (const x of [id, fresh, noted]) { await g.ok('fb.claim', { kind: 'doc', id: x }); }
  g.db.exec('UPDATE docs SET fb_at = ? WHERE id IN (?, ?, ?)', OLD, id, noted, waiting);
  g.db.exec('UPDATE docs SET fb_note = ? WHERE id = ?', 'x'.repeat(270) + ' client=55501', noted);
  assert.deepEqual(await g.ok('fb.stuck', { older_than_s: 900 }), { moved: 2 });
  assert.deepEqual([g.doc(id).fb_state, g.doc(id).fb_note, g.doc(id).fb_checked], ['check', 'interrupted', 1]);
  assert.deepEqual([g.doc(fresh).fb_state, g.doc(waiting).fb_state], ['sending', 'waiting']);
  // Interrupted twice: one prefix, and the note at the end is still whole.
  await g.ok('fb.retry', { kind: 'doc', id: noted });
  await g.ok('fb.claim', { kind: 'doc', id: noted });
  g.db.exec('UPDATE docs SET fb_at = ? WHERE id = ?', OLD, noted);
  await g.ok('fb.stuck');
  assert.match(g.doc(noted).fb_note, /^interrupted; x+ client=55501$/);
  assert.deepEqual(await g.ok('fb.stuck'), { moved: 0 });
  await g.refused('fb.stuck', { older_than_s: 5 }, 400, 'bad_request');
});

test('a document whose file is missing goes to a person, and never blocks the line', async () => {
  const g = await Gateway.open();
  const lost = [];
  for (let i = 0; i < 5; i++) { lost.push(await g.make()); }
  const good = await g.make();
  for (const id of lost) { g.bucket.files.delete(g.doc(id).body_key); }
  const first = await g.ok('fb.queue');
  assert.deepEqual([first.docs.length, first.missing_body.length], [0, 5]);
  assert.deepEqual((await g.ok('fb.queue')).docs.map((x) => x.doc.id), [good]);
  for (const id of lost) {
    assert.deepEqual([g.doc(id).fb_state, g.doc(id).fb_note, g.doc(id).fb_checked, g.events('fb.missing_body', id).length], ['check', 'body missing', 1, 1]);
  }
  await g.refused('doc.get', { id: lost[0] }, 500, 'body_missing');
  const direct = await g.make();
  g.bucket.files.delete(g.doc(direct).body_key);
  assert.deepEqual(await g.ok('fb.claim', { kind: 'doc', id: direct }), { claimed: false, missing_body: true });
  assert.deepEqual([g.doc(direct).fb_state, g.doc(direct).fb_checked, g.events('fb.missing_body', direct).length], ['check', 1, 1]);
  // Saved again between the read and the move: the new version is not caught by it.
  const saved = await g.make();
  g.bucket.files.delete(g.doc(saved).body_key);
  const seen = meanwhile(g, /fb_note = 'body missing'/, () => g.db.exec('UPDATE docs SET version = 2 WHERE id = ?', saved));
  await g.ok('fb.queue', { limit: 20 });
  assert.deepEqual([seen.fired, g.doc(saved).fb_state], [true, 'waiting']);
});

test('a bucket that does not answer is not a missing file: the document waits, and a claim is undone', async () => {
  const g = await Gateway.open();
  const id = await g.make(), other = await g.make();
  g.bucket.throwOn.add(g.doc(id).body_key);
  const q = await g.ok('fb.queue', { limit: 20 });
  assert.deepEqual([q.docs.map((x) => x.doc.id), q.missing_body], [[other], []]);
  assert.deepEqual(await g.ok('fb.claim', { kind: 'doc', id }), { claimed: false });
  assert.deepEqual([g.doc(id).fb_state, g.doc(id).fb_checked], ['waiting', 0]);
  g.bucket.throwOn.clear();
  const c = await g.ok('fb.claim', { kind: 'doc', id });
  assert.deepEqual([c.claimed, c.body, c.tries], [true, BODY, 2]);
});

test('the check list: what is in doubt, oldest first, with no sealed text', async () => {
  const g = await Gateway.open();
  const a = await g.make(), b = await g.make(), inv = await g.make('invoice');
  const p = await g.pay(inv, 100);
  await g.handOver('doc', inv, '1');
  for (const [kind, id] of [['doc', a], ['doc', b], ['pay', p.id]]) {
    const { tries } = await g.ok('fb.claim', { kind, id });
    await g.ok('fb.check', { kind, id, note: 'no answer', tries });
  }
  g.db.exec('UPDATE docs SET fb_at = ? WHERE id = ?', OLD, b);
  const r = await g.rpc('fb.checklist');
  assert.deepEqual([r.result.docs.map((d) => d.id), r.result.pays.map((x) => x.id)], [[b, a], [p.id]]);
  assert.equal(r.result.pays[0].doc_number, g.doc(inv).number);
  assert.ok(!r.text.includes('s1:'));
  await g.refused('fb.checklist', { limit: 0 }, 400, 'bad_request');
});

// ------------------------------------------------------------------ when Cloudflare has a bad moment

test('an answer lost after the change was made never costs a file that is in use', async () => {
  const g = await Gateway.open();
  const id = await g.make();
  loseAnswer(g, /^\s*UPDATE docs SET version/);
  const r = await g.rpc('doc.update', { id, base_version: 1, total_cents: 200, label: LABEL, body: sealed('new'), updated_by: 1 });
  assert.deepEqual([r.status, r.error], [500, 'server_error']);
  assert.ok(!r.text.includes('Network'), 'the database\'s own words stay inside');
  assert.equal((await g.ok('doc.get', { id })).body, sealed('new'));
  loseAnswer(g, /INSERT INTO docs/);
  const number = temp('estimate');
  assert.equal((await g.rpc('doc.create', { kind: 'estimate', number, total_cents: 1, label: LABEL, body: BODY, created_by: 1 })).status, 500);
  const { doc } = await g.ok('doc.find', { number });
  assert.equal((await g.ok('doc.get', { id: doc.id })).body, BODY);
});

test('a bucket that will not take the file: refused plainly, and no document is made', async () => {
  const g = await Gateway.open();
  g.bucket.failPut = true;
  const r = await g.rpc('doc.create', { kind: 'estimate', number: 'DESK-E-0101-FFFF', total_cents: 5, label: LABEL, body: BODY, created_by: 1 });
  assert.deepEqual([r.status, r.error], [500, 'server_error']);
  assert.ok(!r.text.includes('s1:') && !r.text.includes('bucket is down'));
  g.bucket.failPut = false;
  await g.refused('doc.find', { number: 'DESK-E-0101-FFFF' }, 404, 'not_found');
});

test('a log that cannot be written never turns a change that was made into an error', async () => {
  const g = await Gateway.open();
  const est = await g.make(), other = await g.make(), inv = await g.make('invoice'), stuck = await g.make();
  await g.ok('fb.claim', { kind: 'doc', id: stuck });
  g.db.exec('UPDATE docs SET fb_at = ? WHERE id = ?', OLD, stuck);
  const real = console.error;
  console.error = () => {};
  g.db.before = (sql) => { if (/INSERT INTO events/.test(sql)) { throw new Error('D1_ERROR: the log is busy'); } };
  try {
    await g.ok('doc.update', { id: est, base_version: 1, total_cents: 60000, label: LABEL, body: BODY, updated_by: 1 });
    await g.ok('doc.emailed', { id: est });
    const hash = await g.link(est);
    await g.ok('doc.seen', { view_hash: hash, level: 'viewed' });
    await g.ok('doc.approve', { view_hash: hash, version: 2 });
    await g.ok('fb.accepted', { id: est, result: 'done' });
    const c = await g.ok('fb.claim', { kind: 'doc', id: other });
    await g.ok('fb.check', { kind: 'doc', id: other, note: 'x', tries: c.tries });
    assert.deepEqual(await g.ok('fb.stuck'), { moved: 1 });
    // A payment and its log line are one transaction: kept together, or not at all and said so.
    const p = await g.rpc('pay.add', { doc_id: inv, amount_cents: 100, paid_on: '2026-01-15', method: 'cash', sealed: sealed('p'), created_by: 1 });
    assert.equal(p.status === 200, g.db.rows('SELECT COUNT(*) AS n FROM pays')[0].n === 1);
    await g.ok('doc.void', { id: inv });
  } finally {
    console.error = real;
  }
});

test('a first request that fails while making the tables does not leave the gateway stuck', async () => {
  const g = await Gateway.open();
  g.db.before = () => { g.db.before = null; throw new Error('D1_ERROR: storage busy'); };
  assert.equal((await g.rpc('stats')).status, 500);
  await g.ok('stats');
});

// ------------------------------------------------------------------ the customer's page

test('a document gets one page link: the first one, for every email after it', async () => {
  const g = await Gateway.open();
  for (const kind of ['estimate', 'invoice']) {
    const id = await g.make(kind);
    const hash = sha('first' + kind);
    const first = await g.rpc('doc.view', { id, view_hash: hash, view_sealed: sealed('first'), by: 12 });
    assert.equal(first.result.doc.view_sealed, sealed('first'));
    assert.ok(!first.text.includes(hash));
    const again = await g.ok('doc.view', { id, view_hash: sha('second' + kind), view_sealed: sealed('second') });
    assert.equal(again.doc.view_sealed, sealed('first'), 'the second token is dropped');
    assert.deepEqual([g.doc(id).view_hash, g.events('doc.view', id).length], [hash, 1]);
  }
  const a = await g.make(), b = await g.make();
  const taken = await g.link(a);
  await g.refused('doc.view', { id: b, view_hash: taken, view_sealed: sealed('x') }, 409, 'view_taken');
  assert.equal(g.doc(b).view_hash, null);
  assert.throws(() => g.db.exec('UPDATE docs SET view_hash = ? WHERE id = ?', taken, b), /UNIQUE/, 'the database holds it unique too');
  // Two first emails at once: the one that lands second carries the first one's link.
  const seen = meanwhile(g, /^\s*UPDATE docs SET view_hash = \?/, () => g.db.exec('UPDATE docs SET view_hash = ?, view_sealed = ?, view_at = ? WHERE id = ?', sha('winner'), sealed('winner'), OLD, b));
  const late = await g.ok('doc.view', { id: b, view_hash: sha('loser'), view_sealed: sealed('loser') });
  assert.deepEqual([seen.fired, late.doc.view_sealed, g.doc(b).view_hash], [true, sealed('winner'), sha('winner')]);
});

test('who gets no link', async () => {
  const g = await Gateway.open();
  const id = await g.make();
  const args = { id, view_hash: sha('h'), view_sealed: sealed('v') };
  const wrong = [{ view_hash: sha('h').toUpperCase() }, { view_hash: sha('h').slice(1) }, { view_hash: 'g'.repeat(64) }, { view_hash: undefined },
    { view_sealed: '' }, { view_sealed: 5 }, { id: "x' OR 1=1 --" }];
  for (const over of wrong) {
    await g.refused('doc.view', { ...args, ...over }, 400, 'bad_request');
  }
  await g.refused('doc.view', { ...args, view_sealed: 's1:' + 'A'.repeat(600) }, 413, 'too_large');
  await g.refused('doc.view', { ...args, id: 'd_' + 'q'.repeat(20) }, 404, 'not_found');
  const link = await g.link(id, 'kept');
  await g.ok('doc.void', { id });
  const r = await g.refused('doc.view', args, 409, 'void');
  assert.ok(!r.text.includes(sealed('kept')), 'a void document is not handed its old link either');
  await g.refused('doc.by_view', { view_hash: link }, 404, 'not_found');
});

test('found by its link: the latest version, and nothing that names the link; a void one reads as one that never was', async () => {
  const g = await Gateway.open();
  const id = await g.make();
  const hash = await g.link(id, 'token');
  let r = await g.rpc('doc.by_view', { view_hash: hash });
  assert.deepEqual([r.result.doc.id, r.result.body, r.result.pays], [id, BODY, []]);
  for (const hidden of ['view_hash', 'view_sealed', 'body_key']) { assert.ok(!(hidden in r.result.doc)); }
  assert.ok(!r.text.includes(hash) && !r.text.includes(sealed('token')));
  await g.ok('doc.update', { id, base_version: 1, total_cents: 1, label: LABEL, body: sealed('v2'), updated_by: 1 });
  assert.equal((await g.ok('doc.by_view', { view_hash: hash })).body, sealed('v2'));
  await g.ok('doc.void', { id });
  r = await g.rpc('doc.by_view', { view_hash: hash });
  const never = await g.rpc('doc.by_view', { view_hash: sha('never') });
  assert.deepEqual([r.status, r.text], [404, never.text]);
  await g.refused('doc.by_view', { view_hash: 'x' }, 400, 'bad_request');
});

test('an invoice\'s page gets its live payments and only what it shows of them', async () => {
  const g = await Gateway.open();
  const inv = await g.make('invoice');
  const hash = await g.link(inv);
  const late = await g.pay(inv, 20000, { id: pid('a'), paid_on: '2026-01-19', created_by: 45 });
  const early = await g.pay(inv, 5000, { id: pid('b'), paid_on: '2026-01-17', method: 'phone', created_by: 46 });
  const gone = await g.pay(inv, 1000, { paid_on: '2026-01-18', created_by: 46 });
  await g.ok('pay.void', { id: gone.id, by: 46 });
  const r = await g.rpc('doc.by_view', { view_hash: hash });
  assert.deepEqual(r.result.pays.map((p) => p.id), [early.id, late.id], 'oldest first, and no voided one');
  for (const p of r.result.pays) {
    assert.deepEqual(Object.keys(p).sort(), ['amount_cents', 'created_at', 'fb_at', 'fb_checked', 'fb_state', 'id', 'method', 'paid_on']);
  }
  assert.ok(!r.text.includes('sealed') && !r.text.includes(sealed('payment')) && !/"created_by":4[56]/.test(r.text));
  assert.deepEqual([g.doc(inv).updated_by, 'updated_by' in r.result.doc], [46, false], 'nor who took or voided the last one');
  const est = await g.make();
  assert.ok('updated_by' in (await g.ok('doc.by_view', { view_hash: await g.link(est) })).doc);
});

test('opened, viewed and engaged are counted apart; only the first of each is logged', async () => {
  const g = await Gateway.open();
  const id = await g.make();
  const hash = await g.link(id);
  g.db.exec('UPDATE docs SET updated_at = ? WHERE id = ?', OLD, id);
  assert.deepEqual(await g.ok('doc.seen', { view_hash: hash, level: 'opened' }), { ok: true });
  g.db.exec('UPDATE docs SET opened_first = ?, opened_last = ? WHERE id = ?', OLD, OLD, id);
  for (let i = 0; i < 30; i++) { await g.ok('doc.seen', { view_hash: hash, level: 'opened' }); }
  await Promise.all([1, 2].map(() => g.ok('doc.seen', { view_hash: hash, level: 'viewed' })));
  const row = g.doc(id);
  assert.deepEqual([row.opened_count, row.viewed_count, row.engaged_count, row.engaged_first], [31, 2, 0, null]);
  assert.equal(row.opened_first, OLD);
  assert.ok(row.opened_last > OLD);
  assert.equal(row.updated_at, OLD, 'a customer reading does not reorder the list');
  assert.deepEqual([g.events('doc.seen.opened', id).length, g.events('doc.seen.viewed', id).length], [1, 1]);
  await g.refused('doc.seen', { view_hash: hash, level: 'approved' }, 400, 'bad_request');
  await g.refused('doc.seen', { view_hash: hash, level: 'opened_count = 99, view_hash' }, 400, 'bad_request');
  await g.refused('doc.seen', { view_hash: sha('never'), level: 'opened' }, 404, 'not_found');
  await g.ok('doc.void', { id });
  await g.refused('doc.seen', { view_hash: hash, level: 'opened' }, 404, 'not_found');
  assert.equal(g.doc(id).opened_count, 31);
});

test('a customer approves once, and only the version they were shown', async () => {
  const g = await Gateway.open();
  const id = await g.make();
  const hash = await g.link(id);
  await g.refused('doc.approve', { view_hash: hash, version: 2 }, 409, 'changed');
  const r = await g.ok('doc.approve', { view_hash: hash, version: 1 });
  assert.deepEqual([r.doc.approved_version, r.doc.fb_accept, 'again' in r], [1, 'waiting', false]);
  g.db.exec('UPDATE docs SET approved_at = ? WHERE id = ?', OLD, id);
  for (const version of [1, 7]) {
    const again = await g.ok('doc.approve', { view_hash: hash, version });
    assert.deepEqual([again.again, again.doc.approved_at], [true, OLD], 'the first approval stands');
  }
  assert.deepEqual([g.events('doc.approve', id).length, g.events('doc.approve', id)[0].who], [1, 0]);
  for (const over of [{ version: 0 }, { version: 'one' }, { version: undefined }, { view_hash: 'abc' }]) {
    await g.refused('doc.approve', { view_hash: hash, version: 1, ...over }, 400, 'bad_request');
  }
  const inv = await g.make('invoice');
  await g.refused('doc.approve', { view_hash: await g.link(inv), version: 1 }, 400, 'not_estimate');
  assert.deepEqual([g.doc(inv).approved_at, g.doc(inv).fb_accept], [null, '']);
  const gone = await g.make();
  const goneHash = await g.link(gone);
  await g.ok('doc.void', { id: gone });
  await g.refused('doc.approve', { view_hash: goneHash, version: 1 }, 404, 'not_found');
});

test('an approval, an edit and a void that cross each other', async () => {
  const g = await Gateway.open();
  const APPROVE = /^\s*UPDATE docs SET approved_at/;
  const a = await g.make(), ha = await g.link(a);
  meanwhile(g, APPROVE, () => g.db.exec('UPDATE docs SET version = 2 WHERE id = ?', a));
  await g.refused('doc.approve', { view_hash: ha, version: 1 }, 409, 'changed');
  assert.equal(g.doc(a).approved_at, null);
  const approveNow = (id) => g.db.exec("UPDATE docs SET approved_at = ?, approved_version = 1, fb_accept = 'waiting' WHERE id = ?", OLD, id);
  const b = await g.make(), hb = await g.link(b);
  meanwhile(g, APPROVE, () => approveNow(b));
  assert.deepEqual([(await g.ok('doc.approve', { view_hash: hb, version: 1 })).again, g.doc(b).approved_at, g.events('doc.approve', b).length], [true, OLD, 0]);
  const c = await g.make(), hc = await g.link(c);
  meanwhile(g, APPROVE, () => g.db.exec("UPDATE docs SET status = 'void', fb_state = 'void' WHERE id = ?", c));
  await g.refused('doc.approve', { view_hash: hc, version: 1 }, 404, 'not_found');
  // The customer approves while someone is saving an edit: what they approved stays, and the edit leaves no file.
  const d = await g.make();
  meanwhile(g, /^\s*UPDATE docs SET version/, () => approveNow(d));
  await g.refused('doc.update', { id: d, base_version: 1, total_cents: 1, label: LABEL, body: sealed('late'), updated_by: 1 }, 409, 'approved');
  assert.deepEqual([g.doc(d).version, g.files(d).length], [1, 1]);
});

test('an approved estimate is closed to edits, and still emailed, invoiced and voided', async () => {
  const g = await Gateway.open();
  const id = await g.make();
  await g.ok('doc.approve', { view_hash: await g.link(id), version: 1 });
  for (const base of [1, 5]) {
    await g.refused('doc.update', { id, base_version: base, total_cents: 1, label: LABEL, body: BODY, updated_by: 1 }, 409, 'approved');
  }
  assert.equal((await g.ok('doc.emailed', { id })).doc.emailed_count, 1);
  await g.make('invoice', { from_doc: id });
  await g.ok('doc.void', { id });
  assert.ok(g.doc(id).approved_at);
});

test('a link can be turned off: it then reads as one that never was, and the next email makes a new one', async () => {
  const g = await Gateway.open();
  const id = await g.make('invoice');
  const old = await g.link(id, 'old');
  await g.ok('doc.seen', { view_hash: old, level: 'opened' });
  await g.refused('doc.unview', { id, view_at: OLD, by: 12 }, 409, 'changed');
  const r = await g.rpc('doc.unview', { id, view_at: g.doc(id).view_at, by: 12 });
  assert.deepEqual([r.result.cleared, r.result.doc.view_at], [true, null]);
  assert.ok(!r.text.includes('view_hash') && !r.text.includes('view_sealed'));
  const row = g.doc(id);
  assert.deepEqual([row.view_hash, row.view_sealed, row.view_at, row.opened_count], [null, null, null, 1], 'the counts stay');
  assert.equal(g.events('doc.unview', id)[0].who, 12);
  assert.equal((await g.rpc('doc.by_view', { view_hash: old })).text, (await g.rpc('doc.by_view', { view_hash: sha('never') })).text);
  await g.refused('doc.seen', { view_hash: old, level: 'opened' }, 404, 'not_found');
  assert.equal((await g.ok('doc.unview', { id })).cleared, false);
  assert.equal(g.events('doc.unview', id).length, 1, 'logged once');
  const fresh = await g.link(id, 'new');
  await g.ok('doc.by_view', { view_hash: fresh });
  await g.refused('doc.by_view', { view_hash: old }, 404, 'not_found');
  await g.refused('doc.unview', { id: 'd_' + 'q'.repeat(20) }, 404, 'not_found');
  await g.refused('doc.unview', { id, view_at: "' OR 1=1" }, 400, 'bad_request');
  assert.equal(g.doc(id).view_hash, fresh);
});

test('a link turned off and one being made at the same moment never cost each other', async () => {
  const g = await Gateway.open();
  const id = await g.make('invoice');
  await g.link(id);
  // An email makes a new link while the old one is being turned off: the new one is never the one that goes.
  const seen = meanwhile(g, /SET view_hash = NULL/, () => g.db.exec("UPDATE docs SET view_hash = ?, view_sealed = ?, view_at = '2031-01-01T00:00:00Z' WHERE id = ?", sha('newer'), sealed('newer'), id));
  await g.refused('doc.unview', { id, view_at: g.doc(id).view_at }, 409, 'changed');
  assert.deepEqual([seen.fired, g.doc(id).view_hash], [true, sha('newer')]);
  // Turned off just as it was being given: the email is told to try again, never handed a dead link.
  const x = await g.make();
  meanwhile(g, /^\s*INSERT INTO events/, () => g.db.exec('UPDATE docs SET view_hash = NULL, view_sealed = NULL, view_at = NULL WHERE id = ?', x));
  await g.refused('doc.view', { id: x, view_hash: sha('x'), view_sealed: sealed('x') }, 409, 'changed');
  // An approval outlives its link.
  const est = await g.make();
  await g.ok('doc.approve', { view_hash: await g.link(est), version: 1 });
  assert.equal((await g.ok('doc.unview', { id: est })).cleared, true);
  assert.ok(g.doc(est).approved_at);
});

// ------------------------------------------------------------------ marking approved estimates accepted over there

async function approved(g, handedOver = true) {
  const id = await g.make();
  await g.ok('doc.approve', { view_hash: await g.link(id), version: 1 });
  if (handedOver) { await g.handOver('doc', id, '88' + numbers); }
  return id;
}

test('approvals wait their turn: only once the billing system holds the estimate, oldest first', async () => {
  const g = await Gateway.open();
  const early = await approved(g, false);
  assert.deepEqual(await g.ok('fb.accept_queue'), { items: [] });
  const later = await approved(g);
  await g.handOver('doc', early, '880701');
  g.db.exec('UPDATE docs SET approved_at = ? WHERE id = ?', OLD, early);
  const { items } = await g.ok('fb.accept_queue');
  assert.deepEqual(items.map((x) => x.id), [early, later]);
  assert.deepEqual(items[0], { id: early, number: g.doc(early).number, fb_id: '880701', approved_at: OLD });
  assert.equal((await g.ok('fb.accept_queue', { limit: 1 })).items.length, 1);
  for (const limit of [0, 26, 'x']) { await g.refused('fb.accept_queue', { limit }, 400, 'bad_request'); }
  await g.refused('fb.accept_queue', { state: 'done' }, 400, 'bad_request');
  // Handed over without an id, or in doubt: never offered.
  g.db.exec('UPDATE docs SET fb_id = NULL WHERE id = ?', early);
  g.db.exec("UPDATE docs SET fb_state = 'check' WHERE id = ?", later);
  assert.deepEqual(await g.ok('fb.accept_queue'), { items: [] });
});

test('marked accepted, or refused over there: answered once, and the approval itself is never touched', async () => {
  const g = await Gateway.open();
  const yes = await approved(g), no = await approved(g), plain = await g.make();
  await g.ok('fb.accepted', { id: yes, result: 'done' });
  await g.refused('fb.accepted', { id: yes, result: 'failed', note: 'not_verified' }, 409, 'bad_state');
  await g.ok('fb.accepted', { id: no, result: 'failed', note: 'not_verified ' + 'x'.repeat(400) });
  assert.deepEqual([g.doc(yes).fb_accept, g.doc(yes).fb_note, g.doc(no).fb_accept, g.doc(no).fb_note.length], ['done', null, 'failed', 300]);
  assert.ok(g.doc(no).approved_at);
  const told = await approved(g);
  await g.ok('fb.accepted', { id: told, result: 'failed', note: 'refused_422 (field 7), call 555 010 0123' });
  assert.equal(g.doc(told).fb_note, 'refused_422 (field 7), call [number]', 'a code too is kept without a phone number');
  await g.refused('fb.accepted', { id: plain, result: 'done' }, 409, 'bad_state');
  await g.refused('fb.accepted', { id: 'd_' + 'q'.repeat(20), result: 'done' }, 404, 'not_found');
  const w = await approved(g);
  for (const over of [{ result: 'maybe' }, { result: undefined }, { note: 'alex@example.com' }, { note: 'line one\nline two' }, { note: 5 }, { id: 'x' }]) {
    await g.refused('fb.accepted', { id: w, result: 'failed', ...over }, 400, 'bad_request');
  }
  assert.equal(g.doc(w).fb_accept, 'waiting');
});

test('a refused mark is counted, listed newest first and can be sent again', async () => {
  const g = await Gateway.open();
  const a = await approved(g), b = await approved(g), gone = await approved(g, false);
  await g.ok('fb.accepted', { id: a, result: 'failed', note: 'not_verified' });
  await g.ok('fb.accepted', { id: b, result: 'failed', note: 'no_answer' });
  g.db.exec('UPDATE docs SET fb_accept_at = ? WHERE id = ?', OLD, a);
  await g.ok('doc.void', { id: gone });
  g.db.exec("UPDATE docs SET fb_accept = 'failed', fb_accept_at = '2031-01-01T00:00:00Z' WHERE id = ?", gone);
  let s = await g.ok('stats');
  assert.deepEqual([s.approved, s.accept_waiting, s.accept_failed], [2, 0, 2], 'a void one is not counted');
  const { items } = await g.ok('fb.accept_queue', { state: 'failed' });
  assert.deepEqual(items.map((x) => x.id), [b, a]);
  assert.deepEqual(Object.keys(items[0]).sort(), ['approved_at', 'fb_accept_at', 'fb_id', 'fb_note', 'fb_number', 'id', 'number']);
  const presses = await Promise.all([1, 2].map((by) => g.rpc('fb.accept_retry', { id: a, by })));
  assert.deepEqual(presses.map((r) => r.status).sort(), [200, 409]);
  assert.deepEqual([g.doc(a).fb_accept, g.doc(a).fb_note, g.events('fb.accept_retry', a).length], ['waiting', 'not_verified', 1]);
  await g.ok('fb.accepted', { id: a, result: 'done' });
  assert.equal(g.doc(a).fb_note, null, 'nothing left to explain');
  await g.ok('fb.accept_retry', { id: b });
  await g.ok('fb.accepted', { id: b, result: 'failed' });
  assert.equal(g.doc(b).fb_note, 'no_answer', 'failed again without a note: the one it had stays');
  for (const [id, status, code] of [[a, 409, 'bad_state'], [gone, 409, 'bad_state'], ['d_' + 'q'.repeat(20), 404, 'not_found'], ['x', 400, 'bad_request']]) {
    await g.refused('fb.accept_retry', { id }, status, code);
  }
  s = await g.ok('stats');
  assert.deepEqual([s.accept_waiting, s.accept_failed], [0, 1]);
});

test('the counts: every state, the oldest thing waiting, and void ones apart', async () => {
  const g = await Gateway.open();
  const none = { waiting: 0, sending: 0, done: 0, check: 0, void: 0 };
  assert.deepEqual(await g.ok('stats'), { docs: none, pays: none, oldest_waiting_at: null, approved: 0, accept_waiting: 0, accept_failed: 0 });
  const inv = await g.make('invoice');
  await g.pay(inv, 100);
  await g.handOver('doc', inv, '1');
  const id = await g.make();
  g.db.exec('UPDATE docs SET created_at = ? WHERE id = ?', OLD, id);
  const gone = await g.make();
  g.db.exec("UPDATE docs SET created_at = '2019-01-01T00:00:00Z' WHERE id = ?", gone);
  await g.ok('doc.void', { id: gone });
  const s = await g.ok('stats');
  assert.deepEqual([s.docs.waiting, s.docs.done, s.docs.void, s.pays.waiting, s.oldest_waiting_at], [1, 1, 1, 1, OLD]);
});

// ------------------------------------------------------------------ updating in place, and what never gets out

test('a database made by an earlier version gets the columns it lacks, and keeps every row', async () => {
  const db = new FakeD1(), bucket = new FakeBucket();
  // The two tables without the columns that carry the customer's side and the check mark.
  db.sqlite.exec(`CREATE TABLE docs (id TEXT PRIMARY KEY, kind TEXT NOT NULL, number TEXT NOT NULL UNIQUE, version INTEGER NOT NULL,
    status TEXT NOT NULL, from_doc TEXT, from_fb TEXT, total_cents INTEGER NOT NULL, paid_cents INTEGER NOT NULL DEFAULT 0, label TEXT NOT NULL,
    created_by INTEGER NOT NULL, created_at TEXT NOT NULL, updated_by INTEGER, updated_at TEXT NOT NULL, emailed_at TEXT,
    emailed_count INTEGER NOT NULL DEFAULT 0, fb_state TEXT NOT NULL DEFAULT 'waiting', fb_id TEXT, fb_number TEXT, fb_client_id TEXT,
    fb_note TEXT, fb_at TEXT, fb_tries INTEGER NOT NULL DEFAULT 0, body_key TEXT NOT NULL)`);
  db.sqlite.exec(`CREATE TABLE pays (id TEXT PRIMARY KEY, doc_id TEXT NOT NULL, amount_cents INTEGER NOT NULL, paid_on TEXT NOT NULL,
    method TEXT NOT NULL, sealed TEXT NOT NULL, created_by INTEGER NOT NULL, created_at TEXT NOT NULL, void INTEGER NOT NULL DEFAULT 0,
    fb_state TEXT NOT NULL DEFAULT 'waiting', fb_id TEXT, fb_note TEXT, fb_at TEXT, fb_tries INTEGER NOT NULL DEFAULT 0)`);
  const id = 'd_' + 'a'.repeat(20);
  db.exec(`INSERT INTO docs (id, kind, number, version, status, total_cents, paid_cents, label, created_by, created_at, updated_at, body_key)
    VALUES (?, 'invoice', 'DESK-I-0101-AAAA', 1, 'emailed', 45000, 10000, ?, 12, ?, ?, 'docs/x/v1-aaaaaaaa.json')`, id, LABEL, OLD, OLD);
  db.exec(`INSERT INTO pays (id, doc_id, amount_cents, paid_on, method, sealed, created_by, created_at)
    VALUES (?, ?, 10000, '2020-01-01', 'check', ?, 12, ?)`, pid('a'), id, sealed('p'), OLD);
  bucket.files.set('docs/x/v1-aaaaaaaa.json', BODY);
  const before = db.rows('SELECT * FROM docs')[0];
  // One column cannot be added just now: this request fails, and the next one does the rest.
  db.before = (sql) => { if (/ADD COLUMN approved_at/.test(sql)) { db.before = null; throw new Error('D1_ERROR: database is locked'); } };
  const g = await Gateway.open({ db, bucket });
  const failed = await g.rpc('stats');
  assert.deepEqual([failed.status, failed.text.includes('locked')], [500, false]);
  const s = await g.ok('stats');
  assert.deepEqual([s.docs.waiting, s.pays.waiting], [1, 1]);
  const after = db.rows('SELECT * FROM docs')[0];
  for (const k of Object.keys(before)) { assert.equal(after[k], before[k], k); }
  assert.deepEqual([after.view_hash, after.opened_count, after.approved_at, after.fb_accept, after.fb_checked], [null, 0, null, '', 0]);
  // The same columns as a new database has, whatever their order.
  const cols = (d, t) => d.rows(`PRAGMA table_info(${t})`).map((c) => [c.name, c.type, c.notnull, c.dflt_value].join(' ')).sort();
  const fresh = await Gateway.open();
  await fresh.ok('stats');
  for (const t of ['docs', 'pays']) { assert.deepEqual(cols(db, t), cols(fresh.db, t)); }
  const got = await g.ok('doc.get', { id });
  assert.deepEqual([got.body, got.pays.length], [BODY, 1]);
  await g.link(id);
  assert.equal((await g.pay(id, 5000)).fb_checked, 0);
  assert.equal(g.doc(id).paid_cents, 15000);
  // Another running copy finds nothing to add.
  let alters = 0;
  db.before = (sql) => { if (/^\s*ALTER/i.test(sql)) { alters++; } };
  await g.restart();
  await g.ok('stats');
  assert.equal(alters, 0);
});

test('two running copies updating the tables at once: a column the other one added is no error', async () => {
  const g = await Gateway.open();
  await g.ok('stats');
  g.db.sqlite.exec('DROP INDEX docs_accept');
  g.db.sqlite.exec('ALTER TABLE docs DROP COLUMN fb_accept_at');
  const seen = meanwhile(g, /ADD COLUMN fb_accept_at/, () => g.db.sqlite.exec('ALTER TABLE docs ADD COLUMN fb_accept_at TEXT'));
  await g.restart();
  await g.ok('stats');
  assert.ok(seen.fired);
  assert.ok(g.db.rows('PRAGMA index_list(docs)').some((x) => x.name === 'docs_accept'));
});

test('no answer and no log line ever carries what must stay inside', async () => {
  const g = await Gateway.open();
  const lines = [];
  const real = console.error;
  console.error = (...a) => { lines.push(a.join(' ')); };
  try {
    const est = await g.make(), inv = await g.make('invoice');
    const he = await g.link(est, 'secret-token'), hi = await g.link(inv, 'secret-token');
    await g.pay(inv, 100, { sealed: sealed('secret-payment') });
    await g.ok('doc.list');
    await g.ok('doc.get', { id: est });
    await g.ok('doc.find', { number: g.doc(est).number });
    await g.ok('doc.by_view', { view_hash: he });
    await g.ok('doc.by_view', { view_hash: hi });
    await g.ok('doc.approve', { view_hash: he, version: 1 });
    await g.ok('doc.emailed', { id: est });
    await g.ok('fb.queue', { limit: 20 });
    await g.handOver('doc', est, '1');
    await g.ok('fb.accept_queue');
    await g.ok('fb.accepted', { id: est, result: 'done' });
    const c = await g.ok('fb.claim', { kind: 'doc', id: inv });
    await g.ok('fb.check', { kind: 'doc', id: inv, note: 'no answer', tries: c.tries });
    await g.ok('fb.checklist');
    await g.ok('stats');
    g.db.before = (sql) => { if (/^SELECT \* FROM docs/.test(sql)) { throw new Error('D1_ERROR near "' + LABEL + '"'); } };
    await g.rpc('doc.get', { id: est });
    g.db.before = null;
    for (const a of g.answers) {
      assert.ok(!/"view_hash"|"body_key"/.test(a.text) && !a.text.includes(he) && !a.text.includes(hi), a.op);
      if (a.op !== 'doc.view') { assert.ok(!/"view_sealed"/.test(a.text) && !a.text.includes(sealed('secret-token')), a.op); }
    }
    assert.ok(new Set(g.answers.map((a) => a.op)).size >= 16, 'most operations were looked at');
    const log = JSON.stringify(g.db.rows('SELECT * FROM events'));
    assert.ok(!log.includes('s1:') && !log.includes(he) && !log.includes(hi) && log.includes('doc.approve'));
    assert.deepEqual(lines, ['zdz-docs-gate: server_error Error']);
  } finally {
    console.error = real;
  }
});
