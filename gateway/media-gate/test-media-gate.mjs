/**
 * Tests for zdz-media-gate.js over a stand-in bucket (fake-bucket.mjs). Random bytes and invented names only.
 *
 *   node gateway/media-gate/test-media-gate.mjs                           needs Node 22 or newer, no packages
 *   GATE_FILE=/path/to/a/changed/copy.js node …/test-media-gate.mjs       the same tests against another copy of the Worker
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { createDecipheriv, createHash, createHmac, randomBytes } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { FakeBucket } from './fake-bucket.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const { default: worker, sealToken, sealedSize, LAYOUT } =
  await import(pathToFileURL(process.env.GATE_FILE ? resolve(process.env.GATE_FILE) : join(here, 'zdz-media-gate.js')).href);
const VECTORS = JSON.parse(readFileSync(join(here, '..', 'contract-vectors.json'), 'utf8'));

const MiB = 1024 * 1024;
const ADDRESS = 'https://media-gate.example.workers.dev';
const SITE = 'https://app.example.com';
const GATE = 'test-gate-secret-' + randomBytes(24).toString('hex');
const MIRROR = 'test-mirror-secret-' + randomBytes(24).toString('hex');
const KEK = randomBytes(32).toString('hex');

const sha = (b) => createHash('sha256').update(b).digest('hex');
const seconds = () => Math.floor(Date.now() / 1000);
const random = (n) => new Uint8Array(randomBytes(n));
const keyFor = (ext = 'mov') => 'v1/2026/01/' + randomBytes(16).toString('hex') + '.' + ext;
const makeEnv = (over = {}) => ({ MEDIA: new FakeBucket(), GATE_SECRET: GATE, MIRROR_SECRET: MIRROR, MEDIA_KEK: KEK, ALLOW_ORIGINS: SITE, ...over });
const call = (env, path, init = {}) => worker.fetch(new Request(ADDRESS + path, init), env, {});
const post = (env, path, body) => call(env, path, { method: 'POST', body: JSON.stringify(body), headers: { Origin: SITE, 'Content-Type': 'application/json' } });
const bytesOf = async (res) => new Uint8Array(await res.arrayBuffer());
const ticket = (over = {}, secret = GATE, purpose = 'up') =>
  sealToken(secret, purpose, { k: keyFor(), n: 100, ct: 'video/quicktime', u: 7, x: seconds() + 600, ...over });
const grant = (k, over = {}) => sealToken(GATE, 'get', { k, x: seconds() + 600, ...over });
const open = async (env, k, headers = {}, method = 'GET') => call(env, '/get?g=' + encodeURIComponent(await grant(k)), { method, headers });

function signedHeaders(secret, what, { time = String(seconds()), nonce = randomBytes(24).toString('base64url') } = {}) {
  return { 'X-Zdz-Time': time, 'X-Zdz-Nonce': nonce, 'X-Zdz-Sig': createHmac('sha256', secret).update(time + '\n' + nonce + '\n' + what).digest('hex') };
}
const site = (env, body, how = {}) => {
  const raw = typeof body === 'string' ? body : JSON.stringify(body);
  return call(env, '/site', { method: 'POST', body: raw, headers: signedHeaders(how.secret ?? GATE, raw, how) });
};
const mirror = (env, path, how = {}) => call(env, path, { headers: signedHeaders(how.secret ?? MIRROR, 'GET\n' + path, how) });

const part = (env, st, n, piece) =>
  call(env, '/up/part?n=' + n, { method: 'PUT', body: piece, headers: { Origin: SITE, 'X-Zdz-State': st, 'Content-Length': String(piece.length) } });

/** Begins an upload and sends its parts; the finish is the caller's. */
async function sendParts(env, data, over = {}) {
  const k = over.k ?? keyFor();
  const b = await (await post(env, '/up/begin', { t: await ticket({ k, n: data.length, ...over }) })).json();
  assert.equal(b.ok, true, JSON.stringify(b));
  const parts = [];
  for (let n = 1; n <= b.parts; n++) {
    const j = await (await part(env, b.st, n, data.subarray((n - 1) * b.part, n * b.part))).json();
    assert.equal(j.ok, true, JSON.stringify(j));
    parts.push({ n, etag: j.etag });
  }
  return { k, st: b.st, parts };
}
async function store(env, data, over) {
  const up = await sendParts(env, data, over);
  const f = await (await post(env, '/up/finish', { st: up.st, parts: up.parts })).json();
  assert.deepEqual(f, { ok: true, n: data.length, c: sealedSize(data.length) });
  return up.k;
}

test('health: what is set, which version, and never a value', async () => {
  const text = await (await call(makeEnv(), '/health')).text();
  assert.deepEqual(JSON.parse(text), { ok: true, service: 'zdz-media-gate', version: '1.0.0', ready: { bucket: true, gate_secret: true, mirror_secret: true, kek: true, origins: true } });
  for (const secret of [GATE, MIRROR, KEK, SITE]) { assert.ok(!text.includes(secret)); }
  const bare = await (await call({ GATE_SECRET: 'short', MEDIA_KEK: KEK.slice(2), ALLOW_ORIGINS: 'app.example.com' }, '/health')).json();
  assert.deepEqual(bare.ready, { bucket: false, gate_secret: false, mirror_secret: false, kek: false, origins: false });
});

test('nothing is taken until the bucket, the secret and a whole master key are there', async () => {
  for (const over of [{ MEDIA: undefined }, { GATE_SECRET: 'x'.repeat(31) }, { MEDIA_KEK: undefined }, { MEDIA_KEK: 'short' }, { MEDIA_KEK: KEK.slice(0, 62) }]) {
    const r = await post(makeEnv(over), '/up/begin', { t: await ticket() });
    assert.deepEqual([r.status, (await r.json()).error], [503, 'not_configured']);
  }
});

test('the master key reads the same from paper, in capitals, or as base64', async () => {
  const env = makeEnv();
  const data = random(70000);
  const k = await store(env, data);
  for (const MEDIA_KEK of [KEK.match(/.{4}/g).join(' ') + '\n', KEK.toUpperCase(), Buffer.from(KEK, 'hex').toString('base64')]) {
    assert.equal(sha(await bytesOf(await open({ ...env, MEDIA_KEK }, k))), sha(data));
  }
  const other = await open({ ...env, MEDIA_KEK: randomBytes(32).toString('hex') }, k);
  assert.deepEqual([other.status, (await other.json()).error], [500, 'wrong_key'], 'another key opens nothing, and says why');
});

test('only the pages of the website\'s own addresses may call from a browser', async () => {
  const ask = (env, origin) => call(env, '/up/begin', { method: 'OPTIONS', headers: { Origin: origin } });
  let r = await ask(makeEnv(), SITE);
  assert.deepEqual([r.status, r.headers.get('Access-Control-Allow-Origin'), r.headers.get('Vary')], [204, SITE, 'Origin']);
  assert.match(r.headers.get('Access-Control-Allow-Headers'), /X-Zdz-State/);
  for (const origin of ['https://evil.example', 'http://app.example.com', 'https://app.example.com.evil.example', 'null']) {
    r = await ask(makeEnv(), origin);
    assert.deepEqual([r.status, r.headers.get('Access-Control-Allow-Origin')], [403, null], origin);
  }
  assert.equal((await ask(makeEnv({ ALLOW_ORIGINS: undefined }), SITE)).status, 403, 'none set: none allowed');
  const two = makeEnv({ ALLOW_ORIGINS: ' https://app.example.com/ , https://staging.example.com/app, nonsense' });
  assert.deepEqual([(await ask(two, SITE)).status, (await ask(two, 'https://staging.example.com')).status], [204, 204], 'a slash or a path typed after it does no harm');
});

test('the passes are the ones the website and the test vectors make', async () => {
  const env = makeEnv({ GATE_SECRET: VECTORS.secret, MIRROR_SECRET: VECTORS.secret });
  const [up, get] = VECTORS.tokens;
  const b = await (await post(env, '/up/begin', { t: up.token })).json();
  assert.deepEqual([b.ok, b.parts, b.part], [true, 3, LAYOUT.PART]);
  assert.equal((await call(env, '/get?g=' + get.token)).status, 404, 'opened as a grant; nothing is stored under it yet');
  assert.equal(await sealToken(VECTORS.secret, 'get', (({ p, ...rest }) => rest)(JSON.parse(get.json))), get.token);
  const real = Date.now;
  Date.now = () => Number(VECTORS.time) * 1000;
  try {
    const headers = (sig) => ({ 'X-Zdz-Time': VECTORS.time, 'X-Zdz-Nonce': VECTORS.nonce, 'X-Zdz-Sig': sig });
    assert.equal((await call(env, '/site', { method: 'POST', body: VECTORS.signed[1].over, headers: headers(VECTORS.signed[1].sig) })).status, 200);
    assert.equal((await call(env, '/mirror/list?limit=1', { headers: headers(VECTORS.signed[2].sig) })).status, 200);
    assert.equal((await call(env, '/mirror/list?limit=2', { headers: headers(VECTORS.signed[2].sig) })).status, 401);
  } finally {
    Date.now = real;
  }
});

test('a ticket is good for one new file, of the size and kind the website named', async () => {
  const env = makeEnv();
  const good = await ticket();
  const refused = {
    'a changed signature': [good.replace(/.$/, (c) => (c === '0' ? '1' : '0')), 401],
    'signed with another secret': [await ticket({}, 'another-secret-another-secret-another'), 401],
    'over': [await ticket({ x: seconds() - 1 }), 401],
    'a viewing grant': [await ticket({}, GATE, 'get'), 401],
    'not a token': ['x', 401],
    'a key outside the layout': [await ticket({ k: '../etc/passwd' }), 400],
    'larger than the most': [await ticket({ n: LAYOUT.MAX_PLAIN + 1 }), 400],
    'empty': [await ticket({ n: 0 }), 400],
    'a kind that is not one': [await ticket({ ct: 'text/html"><script>' }), 400],
  };
  for (const [why, [t, status]] of Object.entries(refused)) {
    assert.equal((await post(env, '/up/begin', { t })).status, status, why);
  }
  const k = keyFor();
  await store(env, new Uint8Array(100).fill(7), { k });
  const again = await post(env, '/up/begin', { t: await ticket({ k }) });
  assert.deepEqual([again.status, (await again.json()).error], [409, 'exists'], 'a stored file is never overwritten');
});

test('a huge body from a stranger is refused after reading at most a little of it', async () => {
  for (const path of ['/up/begin', '/up/finish', '/up/abort', '/site']) {
    let pulled = 0;
    const endless = new ReadableStream({ pull(c) { pulled += MiB; c.enqueue(new Uint8Array(MiB).fill(32)); } }, { highWaterMark: 0 });
    const r = await call(makeEnv(), path, { method: 'POST', body: endless, duplex: 'half', headers: { 'Content-Type': 'application/json' } });
    assert.deepEqual([r.status, pulled <= 2 * MiB], [413, true], path + ' read ' + pulled);
  }
  let pulled = 0;
  const endless = new ReadableStream({ pull(c) { pulled += MiB; c.enqueue(new Uint8Array(MiB)); } }, { highWaterMark: 0 });
  const r = await call(makeEnv(), '/up/part?n=1', { method: 'PUT', body: endless, duplex: 'half', headers: { 'X-Zdz-State': 'forged' } });
  assert.deepEqual([r.status, pulled], [401, 0], 'a part without a good state is not read at all');
});

test('files of awkward sizes come back byte for byte, and the bucket never holds them readable', async () => {
  const env = makeEnv();
  for (const n of [1, 65535, 65536, 65537, 8 * MiB, 8 * MiB + 1]) {
    const data = random(n);
    const k = await store(env, data);
    const kept = env.MEDIA.objects.get(k);
    assert.deepEqual([kept.data.length, kept.http.contentType], [sealedSize(n), 'video/quicktime']);
    if (n > 64) { assert.ok(!Buffer.from(kept.data).includes(Buffer.from(data.subarray(0, 64)))); }
    const res = await open(env, k);
    assert.deepEqual([res.status, res.headers.get('Content-Length'), sha(await bytesOf(res))], [200, String(n), sha(data)], n + ' bytes');
  }
});

test('ranges: the exact bytes, reading only the blocks they touch', async () => {
  const env = makeEnv();
  const data = random(3 * 65536 + 777);
  const k = await store(env, data);
  const size = data.length;
  for (let i = 0; i < 60; i++) {
    const a = Math.floor(Math.random() * size), b = Math.min(size - 1, a + Math.floor(Math.random() * 100000));
    const res = await open(env, k, { Range: `bytes=${a}-${b}` });
    assert.deepEqual([res.status, res.headers.get('Content-Range'), res.headers.get('Content-Length')], [206, `bytes ${a}-${b}/${size}`, String(b - a + 1)]);
    assert.equal(sha(await bytesOf(res)), sha(data.subarray(a, b + 1)), `${a}-${b}`);
  }
  const some = async (range, from, to) => {
    const res = await open(env, k, { Range: range });
    assert.deepEqual([res.status, sha(await bytesOf(res))], [206, sha(data.subarray(from, to))], range);
  };
  await some('bytes=0-1', 0, 2);                                       // how a phone's player begins
  assert.equal(env.MEDIA.lastRead, LAYOUT.CB, 'one block read for two bytes');
  await some('bytes=-1000', size - 1000, size);
  await some(`bytes=${size - 5}-`, size - 5, size);
  let res = await open(env, k, { Range: `bytes=${size}-` });
  assert.deepEqual([res.status, res.headers.get('Content-Range')], [416, 'bytes */' + size]);
  res = await open(env, k, { Range: 'bytes=0-1,5-9' });
  assert.deepEqual([res.status, sha(await bytesOf(res))], [200, sha(data)], 'two ranges at once: the whole file');
  res = await open(env, k, { Range: 'bytes=10-19' }, 'HEAD');
  assert.deepEqual([res.status, res.headers.get('Content-Length'), res.headers.get('Accept-Ranges'), res.headers.get('Cache-Control')], [206, '10', 'bytes', 'private, no-store']);
  assert.equal((await bytesOf(res)).length, 0);
});

test('a part of the wrong size, number or upload is refused, and an upload with a part missing is not finished', async () => {
  const env = makeEnv();
  const data = random(9 * MiB);
  const b = await (await post(env, '/up/begin', { t: await ticket({ n: data.length }) })).json();
  let r = await call(env, '/up/part?n=1', { method: 'PUT', body: data.subarray(0, 5 * MiB), headers: { 'X-Zdz-State': b.st } });
  assert.deepEqual([r.status, await r.json()], [400, { ok: false, error: 'bad_length', want: 8 * MiB }]);
  for (const n of ['0', '3', 'x', '1.5']) {
    r = await part(env, b.st, n, data.subarray(0, 10));
    assert.deepEqual([r.status, (await r.json()).error], [400, 'bad_part'], n);
  }
  assert.equal((await part(env, b.st + 'x', 1, data.subarray(0, 8 * MiB))).status, 401);
  const up = await sendParts(env, data);
  for (const parts of [up.parts.slice(0, 1), [up.parts[0], up.parts[0]], [...up.parts, { n: 3, etag: 'x' }], [{ n: 1 }, up.parts[1]], 'x', undefined]) {
    r = await post(env, '/up/finish', { st: up.st, parts });
    assert.deepEqual([r.status, (await r.json()).error], [400, 'bad_parts']);
  }
  assert.equal(env.MEDIA.objects.size, 0);
  // The parts can be named in any order.
  assert.equal((await post(env, '/up/finish', { st: up.st, parts: [...up.parts].reverse() })).status, 200);
  assert.equal(sha(await bytesOf(await open(env, up.k))), sha(data));
});

test('a finish can be sent again: never a second upload for a lost answer or a moment\'s trouble', async () => {
  const env = makeEnv();
  const up = await sendParts(env, random(1000));
  const finish = (u = up) => post(env, '/up/finish', { st: u.st, parts: u.parts });
  assert.equal((await finish()).status, 200);
  const again = await finish();
  assert.deepEqual([again.status, await again.json()], [200, { ok: true, n: 1000, c: sealedSize(1000), again: true }]);
  // The bucket fails for a moment: try the same finish again, and it works.
  const two = await sendParts(env, random(1000));
  const resume = env.MEDIA.resumeMultipartUpload.bind(env.MEDIA);
  env.MEDIA.resumeMultipartUpload = (k, id) => Object.assign(resume(k, id), { complete: async () => { throw new Error('We encountered an internal error. Please try again. (10001)'); } });
  const failed = await finish(two);
  env.MEDIA.resumeMultipartUpload = resume;
  assert.deepEqual([failed.status, (await failed.json()).error, (await finish(two)).status], [503, 'retry', 200]);
  // The upload is really gone: start again.
  const three = await sendParts(env, random(1000));
  assert.deepEqual(await (await post(env, '/up/abort', { st: three.st })).json(), { ok: true });
  assert.equal((await post(env, '/up/abort', { st: three.st })).status, 200, 'dropping it twice is no error');
  const gone = await finish(three);
  assert.deepEqual([gone.status, (await gone.json()).error], [409, 'gone']);
  // Another upload's file under the same key is never taken for this one's.
  const k = keyFor();
  const mine = await sendParts(env, random(1000), { k });
  await store(env, random(1000), { k });
  env.MEDIA.uploads.clear();
  assert.equal((await (await finish(mine)).json()).error, 'gone');
});

test('a sealed block opens only in its own place, in its own file, at its own length', async () => {
  const env = makeEnv();
  const data = random(4 * 65536);
  const k = await store(env, data), other = await store(env, random(4 * 65536));
  const kept = env.MEDIA.objects.get(k);
  const whole = kept.data;
  const breaks = async (file, range) => {
    const res = await open(env, file, range ? { Range: range } : {});
    return res.status !== 200 && res.status !== 206 ? true : bytesOf(res).then(() => false, () => true);
  };
  kept.data = whole.slice();
  kept.data[2 * LAYOUT.CB + 100] ^= 1;
  assert.equal(await breaks(k, `bytes=${2 * 65536}-${2 * 65536 + 10}`), true, 'one bit changed');
  assert.equal(await breaks(k, 'bytes=0-65535'), false, 'the blocks around it still open');
  kept.data = whole.slice();
  kept.data.set(whole.subarray(2 * LAYOUT.CB, 3 * LAYOUT.CB), LAYOUT.CB);
  assert.equal(await breaks(k, 'bytes=65536-65600'), true, 'a block moved to another place');
  const theirs = env.MEDIA.objects.get(other);
  theirs.data = theirs.data.slice();
  theirs.data.set(whole.subarray(0, LAYOUT.CB), 0);
  assert.equal(await breaks(other, 'bytes=0-9'), true, 'a block taken from another file');
  // Whole blocks cut off the end, and the length lowered to match: it does not pass for the file.
  kept.data = whole.slice(0, 3 * LAYOUT.CB);
  const n = kept.custom.n;
  kept.custom = { ...kept.custom, n: String(3 * 65536) };
  assert.deepEqual([await breaks(k), await breaks(k, 'bytes=0-9')], [true, true]);
  kept.custom = { ...kept.custom, n };
  const res = await open(env, k);
  assert.deepEqual([res.status, (await res.json()).error], [500, 'not_sealed'], 'a size that does not fit the length');
});

test('the sealed layout is the published one: a file opens with nothing but the master key and what is kept beside it', async () => {
  const env = makeEnv();
  const data = random(2 * 65536 + 300);
  const k = await store(env, data);
  const { data: sealed, custom: m } = env.MEDIA.objects.get(k);
  // Written from the description at the top of the Worker, with Node's own crypto and none of the Worker's functions.
  const unwrap = createDecipheriv('id-aes256-wrap', Buffer.from(KEK, 'hex'), Buffer.from('a6a6a6a6a6a6a6a6', 'hex'));
  const fileKey = Buffer.concat([unwrap.update(Buffer.from(m.wk, 'base64url')), unwrap.final()]);
  const out = [];
  for (let i = 0; i * (65536 + 16) < sealed.length; i++) {
    const block = sealed.subarray(i * (65536 + 16), (i + 1) * (65536 + 16));
    const place = Buffer.alloc(4);
    place.writeUInt32BE(i);
    const d = createDecipheriv('aes-256-gcm', fileKey, Buffer.concat([Buffer.from(m.iv, 'base64url'), place]));
    d.setAAD(Buffer.from(`zdz3d|v1|${k}|${i}|${data.length}`));
    d.setAuthTag(block.subarray(-16));
    out.push(d.update(block.subarray(0, -16)), d.final());
  }
  assert.equal(sha(Buffer.concat(out)), sha(data));
  assert.deepEqual([m.v, m.bs, m.n, m.u], ['1', '65536', String(data.length), '7']);
});

test('a bucket that stops in the middle of a file breaks the answer off: never a short file that looks whole', async () => {
  const env = makeEnv();
  const k = await store(env, random(3 * 65536));
  const get = env.MEDIA.get.bind(env.MEDIA);
  env.MEDIA.get = (key, { range }) => get(key, { range: { offset: range.offset, length: 2 * LAYOUT.CB } });   // ends on the edge of a block
  await assert.rejects(async () => bytesOf(await open(env, k)));
  assert.equal((await bytesOf(await open(env, k, { Range: 'bytes=0-9' }))).length, 10, 'what did arrive still opens');
});

test('a grant opens one file for a while, and a download carries a safe name', async () => {
  const env = makeEnv();
  const k = await store(env, random(100));
  const get = async (g) => call(env, '/get?g=' + encodeURIComponent(g));
  assert.equal((await get((await grant(k)).replace(/.$/, 'x'))).status, 401);
  assert.equal((await get(await grant(k, { x: seconds() - 5 }))).status, 401);
  assert.equal((await get(await sealToken(GATE, 'up', { k, x: seconds() + 60 }))).status, 401, 'an upload ticket');
  assert.equal((await get(await grant(keyFor()))).status, 404);
  assert.equal((await call(env, '/get')).status, 401);
  const res = await get(await grant(k, { dl: 1, nm: 'IMG_0001".MOV\r\nX-Evil: 1' }));
  assert.equal(res.headers.get('Content-Disposition'), 'attachment; filename="IMG_0001_.MOV__X-Evil_ 1"');
  assert.equal((await open(env, k)).headers.get('Content-Disposition'), null, 'a viewer\'s grant is no download');
});

test('the website\'s own questions: signed with its secret, in the last five minutes', async () => {
  const env = makeEnv();
  const k = await store(env, random(70000)), gone = await store(env, random(100));
  const head = await (await site(env, { op: 'head', k })).json();
  assert.deepEqual([head.exists, head.n, head.c, head.sealed], [true, 70000, sealedSize(70000), true]);
  assert.match(head.uploaded, /^\d{4}-.*Z$/);
  assert.deepEqual(await (await site(env, { op: 'head', k: keyFor() })).json(), { ok: true, exists: false });
  assert.deepEqual(await (await site(env, { op: 'stats' })).json(), { ok: true, objects: 2, bytes: 70100, partial: false });
  assert.deepEqual(await (await site(env, { op: 'delete', k: gone })).json(), { ok: true, deleted: true });
  assert.deepEqual(await (await site(env, { op: 'delete', k: gone })).json(), { ok: true, deleted: false }, 'again: nothing to do, no error');
  assert.equal(env.MEDIA.objects.size, 1);
  const body = { op: 'stats' };
  assert.equal((await site(env, body, { secret: MIRROR })).status, 401, 'the mirror\'s secret');
  assert.equal((await site(env, body, { time: String(seconds() - 400) })).status, 401);
  assert.equal((await site(env, body, { time: String(seconds() + 400) })).status, 401);
  assert.equal((await site(env, body, { nonce: 'short' })).status, 401);
  for (const [raw, error] of [['not json', 'bad_request'], ['5', 'bad_request'], ['{"op":"list"}', 'unknown_op'], ['{"op":"delete","k":"../x"}', 'bad_key']]) {
    const r = await site(env, raw);
    assert.deepEqual([r.status, (await r.json()).error], [400, error], raw);
  }
});

test('the mirror\'s door has its own secret, and shows the list, the sealed bytes and the opened file', async () => {
  const env = makeEnv();
  const files = new Map();
  for (const n of [10, 70000, 200000, 5]) {
    const data = random(n);
    files.set(await store(env, data), data);
  }
  const all = [...files.keys()].sort();
  const first = await (await mirror(env, '/mirror/list?limit=3')).json();
  assert.deepEqual([first.objects.map((o) => o.k), first.more], [all.slice(0, 3), true]);
  const rest = await (await mirror(env, '/mirror/list?limit=100&after=' + encodeURIComponent(all[2]))).json();
  assert.deepEqual([rest.objects.map((o) => o.k), rest.more], [all.slice(3), false]);
  for (const o of [...first.objects, ...rest.objects]) {
    assert.deepEqual([o.n, o.c, o.ct], [files.get(o.k).length, sealedSize(files.get(o.k).length), 'video/quicktime']);
  }
  const k = all[0], q = encodeURIComponent(k);
  const raw = await mirror(env, '/mirror/raw?k=' + q);
  const meta = JSON.parse(raw.headers.get('X-Zdz-Meta'));
  assert.equal(sha(await bytesOf(raw)), sha(env.MEDIA.objects.get(k).data));
  assert.deepEqual([meta.v, meta.n, meta.bs, !!meta.wk, !!meta.iv], ['1', String(files.get(k).length), '65536', true, true]);
  assert.equal(sha(await bytesOf(await mirror(env, '/mirror/open?k=' + q))), sha(files.get(k)));
  assert.equal((await mirror(env, '/mirror/list?limit=3', { secret: GATE })).status, 401, 'the website\'s secret');
  assert.equal((await call(env, '/mirror/list')).status, 401);
  assert.equal((await mirror(env, '/mirror/raw?k=' + encodeURIComponent('../x'))).status, 400);
  assert.equal((await mirror(env, '/mirror/raw?k=' + encodeURIComponent(keyFor()))).status, 404);
  assert.equal((await mirror(env, '/mirror/other?k=' + q)).status, 404);
  assert.equal((await mirror({ ...env, MIRROR_SECRET: undefined }, '/mirror/list')).status, 401, 'no mirror secret set: the door stays shut');
});

test('a failure inside answers without its reason, and logs a word', async () => {
  const env = makeEnv();
  env.MEDIA.head = async () => { throw new Error('the bucket says something private'); };
  const lines = [];
  const real = console.error;
  console.error = (...a) => { lines.push(a.join(' ')); };
  try {
    const r = await post(env, '/up/begin', { t: await ticket() });
    assert.deepEqual([r.status, await r.json()], [500, { ok: false, error: 'server_error' }]);
  } finally {
    console.error = real;
  }
  assert.deepEqual(lines, ['zdz-media-gate: server_error Error']);
});
