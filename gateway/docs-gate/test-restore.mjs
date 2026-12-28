/**
 * What putting the document database back to an earlier time does to the line to the billing system, and that the steps in
 * RESTORE.md put it right. The statements are READ FROM RESTORE.md, so the page and this test cannot part. The real
 * zdz-docs-gate.js on stand-ins for D1 and R2; invented data only.
 *
 *   node gateway/docs-gate/test-restore.mjs        needs Node 22.13 or newer, no packages
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { createHash, createHmac, randomBytes } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import worker from './zdz-docs-gate.js';
import { FakeBucket, FakeD1 } from './fake-cloudflare.mjs';

const page = readFileSync(join(dirname(fileURLToPath(import.meta.url)), 'RESTORE.md'), 'utf8');
const [PAYS, DOCS, CHECKS, BY_HAND] = [...page.matchAll(/```sql\n([\s\S]*?)```/g)].map((m) => m[1].trim());
const statements = (block) => block.split(/;\s*\n|;$/).map((s) => s.trim()).filter(Boolean);

const env = { DB: new FakeD1(), DOCS: new FakeBucket(), GATE_SECRET: 'test-secret-' + randomBytes(24).toString('hex') };
const db = env.DB;
let running = worker;
/** Setting a secret starts the Worker anew: what it remembered is gone. */
const startAnew = async () => { running = (await import('./zdz-docs-gate.js?copy=' + randomBytes(4).toString('hex'))).default; };

async function rpc(op, args) {
  const body = JSON.stringify({ op, args }), t = String(Math.floor(Date.now() / 1000)), n = randomBytes(24).toString('base64url');
  const sig = createHmac('sha256', env.GATE_SECRET).update(t + '\n' + n + '\n' + body).digest('hex');
  const headers = { 'content-type': 'application/json', 'X-Zdz-Time': t, 'X-Zdz-Nonce': n, 'X-Zdz-Sig': sig };
  const res = await running.fetch(new Request('https://docs-gate.example.workers.dev/rpc', { method: 'POST', body, headers }), env, {});
  return { status: res.status, ...(await res.json()) };
}
async function ok(op, args) {
  const r = await rpc(op, args);
  assert.equal(r.status, 200, op + ' -> ' + JSON.stringify(r));
  return r.result;
}

const sealed = (tag) => 's1:' + Buffer.from(tag.padEnd(48, '.')).toString('base64');
const hash = (tag) => createHash('sha256').update(tag).digest('hex');
const pid = (c) => 'p_' + c.repeat(20);
const numberOf = {};
let theirId = 770;
const make = async (kind, tail) => {
  const number = `DESK-${kind}-0101-${tail}`;
  const { id } = await ok('doc.create', { kind: kind === 'E' ? 'estimate' : 'invoice', number, total_cents: 90000, label: sealed('label ' + tail), body: sealed('first ' + tail), created_by: 12 });
  numberOf[id] = tail;
  return id;
};
const pay = (letter, doc, cents) => ok('pay.add', { id: pid(letter), doc_id: doc, amount_cents: cents, paid_on: '2026-01-15', method: 'check', sealed: sealed('payment ' + letter), created_by: 13 });
/** Hands one thing over, as the catch-up does. */
const send = async (kind, id) => {
  const { tries } = await ok('fb.claim', { kind, id });
  await ok('fb.done', { kind, id, fb_id: String(++theirId), tries, ...(kind === 'doc' ? { fb_number: '99' + theirId, fb_client_id: '7' } : {}) });
};
/** Sent, no answer, on the check list; and, with again, sent again by a person. */
const doubt = async (id, again) => {
  const { tries } = await ok('fb.claim', { kind: 'doc', id });
  await ok('fb.check', { kind: 'doc', id, note: 'no_answer', tries });
  if (again) { await ok('fb.retry', { kind: 'doc', id, by: 1 }); }
};
const line = async () => {
  const q = await ok('fb.queue', { limit: 20 });
  return { docs: q.docs.map((x) => numberOf[x.doc.id]).sort(), pays: q.pays.map((x) => x.id[2]).sort() };
};
const table = (t) => db.rows(`SELECT * FROM ${t} ORDER BY id`);
const snapshot = () => ({ docs: table('docs'), pays: table('pays') });
/** Time Travel's part: both tables as they were. The files in the bucket are not touched by a restore. */
const travelTo = (then) => {
  for (const t of ['pays', 'docs']) {
    db.exec('DELETE FROM ' + t);
    for (const row of then[t]) {
      const cols = Object.keys(row);
      db.exec(`INSERT INTO ${t} (${cols.join(', ')}) VALUES (${cols.map(() => '?').join(', ')})`, ...cols.map((c) => row[c]));
    }
  }
};
const answers = () => statements(CHECKS).map((q) => db.rows(q));

test('the page names every column of both tables', async () => {
  await ok('stats', {});
  const named = (sql) => [...sql.matchAll(/\|\| '([a-z_, ]+)'/g)].map((m) => m[1]).join('').split(',').map((x) => x.trim()).filter(Boolean).sort();
  const columns = (t) => db.rows(`PRAGMA table_info(${t})`).map((c) => c.name).sort();
  const why = 'a new column belongs in RESTORE.md too, or a restore would lose what it holds';
  assert.deepEqual(named(PAYS), columns('pays'), why);
  assert.deepEqual(named(DOCS), columns('docs'), why);
  assert.deepEqual([statements(CHECKS).length, statements(BY_HAND).length], [3, 2]);
});

test('a restore, by the page', async () => {
  // Before the moment gone back to.
  const A = await make('I', 'AAAA'), B = await make('I', 'BBBB'), D = await make('I', 'DDDD'), E = await make('I', 'EEEE');
  const G = await make('E', 'GGGG'), K = await make('I', 'KKKK'), S = await make('I', 'SSSS'), V = await make('I', 'VVVV'), T = await make('I', 'TTTT');
  await pay('a', A, 20000);
  await pay('d', D, 1000);
  await send('doc', E);
  await ok('doc.view', { id: G, view_hash: hash('g'), view_sealed: sealed('link g'), by: 12 });
  await ok('doc.view', { id: A, view_hash: hash('a'), view_sealed: sealed('link a'), by: 12 });
  const moment = snapshot();

  // After it: sent, edited and sent, paid, approved, made new, in doubt, being sent, voided.
  await send('doc', A);
  await send('pay', pid('a'));
  await pay('b', A, 5000);
  await send('pay', pid('b'));
  await pay('c', A, 700);
  await ok('doc.update', { id: B, base_version: 1, total_cents: 95000, label: sealed('label B2'), body: sealed('second BBBB'), updated_by: 12 });
  await send('doc', B);
  await ok('doc.approve', { view_hash: hash('g'), version: 1 });
  await send('doc', G);
  const N = await make('I', 'NNNN');
  await send('doc', N);
  await pay('n', N, 90000);
  await send('pay', pid('n'));
  await make('I', 'MMMM');                                     // made since, and never sent
  await doubt(K, false);
  await ok('fb.claim', { kind: 'doc', id: S });                // being sent as the restore begins
  await ok('doc.void', { id: V, by: 12 });
  const U = await make('I', 'UUUU');
  await pay('u', U, 300);
  await doubt(T, true);                                        // waiting again, and it may be over there already
  await doubt(U, true);

  const before = snapshot(), said = answers();
  assert.deepEqual(await line(), { docs: ['DDDD', 'MMMM', 'TTTT', 'UUUU'], pays: ['c'] });
  const putBack = [...db.rows(PAYS), ...db.rows(DOCS)].map((r) => r.put_back);
  assert.equal(putBack.length, said[0].reduce((n, r) => n + r.n, 0), 'as many lines as the first answer counts');
  assert.ok(putBack.every((s) => s.endsWith(');') && !s.includes('\n')), 'one statement a line');

  // The restore alone: what is already over there is in the line again, and would be taken for a first try.
  travelTo(moment);
  const alone = await line();
  for (const x of ['AAAA', 'BBBB', 'GGGG', 'KKKK', 'SSSS', 'VVVV']) { assert.ok(alone.docs.includes(x), x + ' is back in the line'); }
  assert.deepEqual((({ claimed, tries }) => ({ claimed, tries }))(await ok('fb.claim', { kind: 'doc', id: A })), { claimed: true, tries: 1 });
  travelTo(moment);
  const r = await rpc('fb.done', { kind: 'doc', id: A, fb_id: '771' });
  assert.deepEqual([r.status, r.error], [409, 'bad_state'], 'the gateway cannot mark a waiting row done: it is put back in the database');

  // The page's step 5, twice: the second time does no harm.
  for (let i = 0; i < 2; i++) { for (const s of putBack) { db.sqlite.exec(s); } }
  const after = snapshot();
  const was = (t, id) => before[t].find((x) => x.id === id);
  const settled = after.docs.filter((d) => d.fb_state !== 'waiting');
  assert.deepEqual(settled.map((d) => numberOf[d.id]).sort(), ['AAAA', 'BBBB', 'EEEE', 'GGGG', 'KKKK', 'NNNN', 'SSSS', 'VVVV']);
  for (const d of settled) {
    const want = d.id === S ? { ...was('docs', S), fb_state: 'check', fb_checked: 1 } : was('docs', d.id);
    assert.deepEqual(d, want, numberOf[d.id] + ' is its row of before, every column');
  }
  for (const id of [T, U]) { assert.deepEqual(after.docs.find((d) => d.id === id), was('docs', id)); }
  assert.deepEqual(after.pays.map((p) => [p.id[2], p.fb_state]), [['a', 'done'], ['b', 'done'], ['c', 'waiting'], ['d', 'waiting'], ['n', 'done'], ['u', 'waiting']]);
  for (const p of after.pays) { assert.deepEqual(p, was('pays', p.id)); }

  // The line now holds only what is not surely over there, and those that may be are never taken for a first try.
  assert.deepEqual(await line(), { docs: ['DDDD', 'TTTT', 'UUUU'], pays: ['c'] });
  const claim = await ok('fb.claim', { kind: 'doc', id: U });
  assert.deepEqual([claim.claimed, claim.tries], [true, 2]);
  await ok('fb.back', { kind: 'doc', id: U, note: 'later', tries: claim.tries });
  for (const id of [A, B, G, K, S, N, V, E]) { assert.deepEqual(await ok('fb.claim', { kind: 'doc', id }), { claimed: false }); }

  // The page's step 6.
  const now = answers();
  const count = (rows, what, state) => rows.find((x) => x.what === what && x.fb_state === state)?.n ?? 0;
  assert.equal(count(now[0], 'doc', 'check'), count(said[0], 'doc', 'check') + count(said[0], 'doc', 'sending'));
  assert.equal(count(now[0], 'doc', 'sending'), 0);
  for (const what of ['doc', 'pay']) { assert.equal(count(now[0], what, 'done'), count(said[0], what, 'done')); }
  assert.ok(now[1].every((x) => said[1].some((y) => y.number === x.number)) && now[2].every((x) => said[2].some((y) => y.id === x.id)));
  assert.deepEqual(said[1].filter((x) => !now[1].some((y) => y.number === x.number)).map((x) => x.number), ['DESK-I-0101-MMMM'], 'the one to make again');

  // Everything opens: the version that was sent, and a customer's link of before.
  assert.equal((await ok('doc.get', { id: B })).body, sealed('second BBBB'));
  assert.equal((await ok('doc.by_view', { view_hash: hash('a') })).pays.length, 3);

  // One found over there by hand: its payment, then the document.
  const [payment, document] = statements(BY_HAND).map((s) => s.replace('<the payment id there>', '889').replace('<p_...>', pid('d'))
    .replace('<its id there>', '888').replace('<its number there>', '9888').replace('<its temporary number>', 'DESK-I-0101-DDDD'));
  assert.deepEqual([db.exec(payment), db.exec(document)], [1, 1]);
  assert.deepEqual(await line(), { docs: ['TTTT', 'UUUU'], pays: ['c'] });
});

test('back to before the gateway had made a table or a column: the way out that the page gives', async () => {
  assert.match(page, /If it answers that a table or a column does not exist/);
  const before = snapshot(), putBack = [...db.rows(PAYS), ...db.rows(DOCS)].map((r) => r.put_back);
  const run = () => { for (const s of putBack) { db.sqlite.exec(s); } };
  for (const lacks of ['DROP TABLE pays; DROP TABLE docs;', 'DELETE FROM pays; DELETE FROM docs; ALTER TABLE docs DROP COLUMN fb_accept_at;']) {
    db.sqlite.exec(lacks);
    assert.throws(run, /no such table|no column named/);
    await startAnew();                                         // the secret set again
    assert.deepEqual((await ok('doc.list', {})).docs, []);     // the desk opened once
    run();
    const after = snapshot();
    assert.equal(after.docs.length + after.pays.length, putBack.length);
    for (const t of ['docs', 'pays']) { for (const row of after[t]) { assert.deepEqual(row, before[t].find((x) => x.id === row.id)); } }
  }
});
