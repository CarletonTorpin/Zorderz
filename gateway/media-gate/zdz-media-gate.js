/**
 * zdz-media-gate: the store for large media originals (3D photos and videos, scans), kept whole and sealed.
 *
 * A small Cloudflare Worker in front of an R2 bucket. A file goes from the person's phone or computer straight to this
 * Worker, in parts, and never through the website. The Worker seals it before it stores it, so the bucket alone opens
 * nothing. The website decides who may add and who may see: it signs a ticket for one upload, or a grant for one file.
 *
 *   the page   -- ticket ---------->  /up/begin    a multipart upload, and a new key for this one file
 *   the page   -- 8 MiB parts ----->  /up/part     each 64 KiB block sealed, then stored
 *   the page   -------------------->  /up/finish   completed, and its size checked
 *   the site   -- signed ---------->  /site        head | delete | stats
 *   a viewer   -- grant ----------->  /get         the file, or the range of it that was asked for, opened on the way out
 *   the mirror -- signed ---------->  /mirror/...  list | raw (as stored, sealed) | open (opened)
 *   anyone     -------------------->  /health      which version runs and what is set, never a value
 *
 * Bindings: env.MEDIA (R2 bucket). Secrets: env.GATE_SECRET (32 characters or more; the same value as the website's
 * ZDZ_MEDIA_GATE_SECRET), env.MIRROR_SECRET (32 or more; the mirror's), env.MEDIA_KEK (the master key: 32 bytes as 64 hex
 * letters, or as base64). Variable: env.ALLOW_ORIGINS (the website's address, or several with commas between; with none
 * set, no browser may upload). Set-up, backing up the master key and the mirror: gateway/README.md.
 *
 * Three kinds of pass, kept apart. A token is base64url(JSON) "." hex HMAC-SHA256(GATE_SECRET, purpose "|" base64url), with
 * the purpose and an end time inside: 'up' (an upload ticket) and 'get' (a grant) are made by the website, 'st' (an upload's
 * state) by this Worker. A request to /site or /mirror carries X-Zdz-Time, X-Zdz-Nonce and X-Zdz-Sig, the hex HMAC of
 * time "\n" nonce "\n" body (for the mirror: "GET\n" path and query), within five minutes of this Worker's clock. This Worker
 * has no database, so it does not remember nonces: within those minutes a captured request could be sent again, which is why
 * everything /site and /mirror do has the same outcome the second time.
 *
 * The sealed layout, version 1, which zdz3d_open.py opens without Cloudflare: the file is cut into 64 KiB blocks; block i is
 * sealed with AES-256-GCM under the file's own key, with the IV = the file's 8 random bytes then i as 4 bytes big-endian, and
 * the additional data "zdz3d|v1|<object key>|<i>|<file length>". So a block that was changed, moved, or taken from another
 * file does not open, nor does a file with blocks cut off its end. The stored object is the sealed blocks in order, each 16
 * bytes longer than its plain text. The file's key is wrapped with the master key (AES-KW, RFC 3394) and kept in the object's
 * own metadata (wk), beside iv, n (the file's length) and bs (the block size).
 *
 * One file and no imports, so it can also be pasted into the Cloudflare dashboard's editor.
 */

const VERSION = '1.0.0';
const PART = 8 * 1024 * 1024;               // plain bytes in a part (every part but the last)
const BS = 64 * 1024;                       // plain bytes in a sealed block
const TAG = 16;
const CB = BS + TAG;                        // bytes of a sealed block
const MAX_PLAIN = 4 * 1024 * 1024 * 1024;   // the largest file: 4 GiB
const KEY_RE = /^v1\/\d{4}\/\d{2}\/[0-9a-f]{32}\.[a-z0-9]{1,5}$/;
const CT_RE = /^[a-z0-9][a-z0-9.+\-]*\/[a-z0-9][a-z0-9.+\-]*$/i;
const SKEW = 300;                           // seconds either side for a signed request's time
const STATE_LIFE = 86400;                   // an upload can be finished for a day
const MIN_SECRET = 32;
const JSON_CAP = 8192;                      // a request body that is not a part
const FINISH_CAP = 65536;                   // the list of parts: 512 at most, about 30 KB

export const LAYOUT = { PART, BS, TAG, CB, MAX_PLAIN, KEY_RE };

export default {
  async fetch(req, env) {
    try {
      return await route(req, env);
    } catch (e) {
      console.error('zdz-media-gate: server_error', e && e.name ? e.name : 'Error');   // never the error's own text
      return json({ ok: false, error: 'server_error' }, 500, cors(req, env));
    }
  },
};

// ------------------------------------------------------------------ the doors

async function route(req, env) {
  const url = new URL(req.url);
  const path = url.pathname;
  const ch = cors(req, env);
  if (req.method === 'OPTIONS') {
    return new Response(null, { status: ch['Access-Control-Allow-Origin'] ? 204 : 403, headers: ch });
  }
  if (path === '/health' && req.method === 'GET') {
    const ready = {
      bucket: !!env.MEDIA, gate_secret: secretOk(env.GATE_SECRET), mirror_secret: secretOk(env.MIRROR_SECRET),
      kek: kekBytes(env.MEDIA_KEK) !== null, origins: origins(env).length > 0,
    };
    return json({ ok: true, service: 'zdz-media-gate', version: VERSION, ready }, 200, ch);
  }
  if (!env.MEDIA || !secretOk(env.GATE_SECRET) || kekBytes(env.MEDIA_KEK) === null) {
    return json({ ok: false, error: 'not_configured' }, 503, ch);
  }
  if (path === '/up/begin' && req.method === 'POST') {
    return upBegin(req, env, ch);
  }
  if (path === '/up/part' && req.method === 'PUT') {
    return upPart(req, env, ch, url);
  }
  if (path === '/up/finish' && req.method === 'POST') {
    return upFinish(req, env, ch);
  }
  if (path === '/up/abort' && req.method === 'POST') {
    return upAbort(req, env, ch);
  }
  if (path === '/site' && req.method === 'POST') {
    return site(req, env);
  }
  if (path === '/get' && (req.method === 'GET' || req.method === 'HEAD')) {
    return get(req, env, ch, url);
  }
  if (path.startsWith('/mirror/') && req.method === 'GET') {
    return mirror(req, env, url);
  }
  return json({ ok: false, error: 'not_found' }, 404, ch);
}

/** The website addresses whose pages may upload and play: scheme, host and port, whatever was typed after them. */
function origins(env) {
  const out = [];
  for (const part of String(env.ALLOW_ORIGINS || '').split(',')) {
    try {
      const o = new URL(part.trim()).origin;
      if (o !== 'null') {
        out.push(o);
      }
    } catch (e) {
      // not an address
    }
  }
  return out;
}

function cors(req, env) {
  const origin = req.headers.get('Origin') || '';
  if (!origin || !origins(env).includes(origin)) {
    return {};
  }
  return {
    'Access-Control-Allow-Origin': origin,
    'Access-Control-Allow-Methods': 'GET, HEAD, POST, PUT, OPTIONS',
    'Access-Control-Allow-Headers': 'Content-Type, X-Zdz-State, Range',
    'Access-Control-Expose-Headers': 'Content-Range, Content-Length, Accept-Ranges',
    'Access-Control-Max-Age': '600',
    Vary: 'Origin',
  };
}

function json(obj, status, extra) {
  const headers = { 'Content-Type': 'application/json; charset=utf-8', 'Cache-Control': 'no-store', 'X-Content-Type-Options': 'nosniff' };
  return new Response(JSON.stringify(obj), { status, headers: Object.assign(headers, extra || {}) });
}

// ------------------------------------------------------------------ an upload

async function upBegin(req, env, ch) {
  const body = await readJson(req, JSON_CAP);
  if (body === TOO_BIG) {
    return json({ ok: false, error: 'too_large' }, 413, ch);
  }
  const t = body && await openToken(env.GATE_SECRET, 'up', body.t);
  if (!t) {
    return json({ ok: false, error: 'unauthorized' }, 401, ch);
  }
  const ct = String(t.ct || '');
  if (!KEY_RE.test(String(t.k)) || !Number.isInteger(t.n) || t.n < 1 || t.n > MAX_PLAIN || !CT_RE.test(ct) || ct.length > 100) {
    return json({ ok: false, error: 'bad_ticket' }, 400, ch);
  }
  if (await env.MEDIA.head(t.k)) {
    return json({ ok: false, error: 'exists' }, 409, ch);   // a ticket never overwrites a stored file
  }
  const kek = await kekKey(env);
  const dek = await crypto.subtle.generateKey({ name: 'AES-GCM', length: 256 }, true, ['encrypt', 'decrypt']);
  const wk = b64u(new Uint8Array(await crypto.subtle.wrapKey('raw', dek, kek, 'AES-KW')));
  const iv = b64u(crypto.getRandomValues(new Uint8Array(8)));
  const up = await env.MEDIA.createMultipartUpload(t.k, {
    httpMetadata: { contentType: ct },
    customMetadata: { v: '1', wk, iv, n: String(t.n), bs: String(BS), u: String(t.u | 0) },
  });
  const st = await sealToken(env.GATE_SECRET, 'st', { k: t.k, up: up.uploadId, n: t.n, wk, iv, x: now() + STATE_LIFE });
  return json({ ok: true, st, part: PART, parts: Math.ceil(t.n / PART) }, 200, ch);
}

async function upPart(req, env, ch, url) {
  const st = await openToken(env.GATE_SECRET, 'st', req.headers.get('X-Zdz-State') || '');
  if (!st) {
    return json({ ok: false, error: 'unauthorized' }, 401, ch);
  }
  const total = Math.ceil(st.n / PART);
  const pn = Number(url.searchParams.get('n'));
  if (!Number.isInteger(pn) || pn < 1 || pn > total) {
    return json({ ok: false, error: 'bad_part' }, 400, ch);
  }
  const want = pn < total ? PART : st.n - (total - 1) * PART;
  const declared = Number(req.headers.get('Content-Length') || want);
  const plain = declared === want ? await readBytes(req, want) : null;
  if (plain === null || plain.length !== want) {
    return json({ ok: false, error: 'bad_length', want }, 400, ch);
  }
  const dek = await dataKey(env, st.wk);
  const ivp = b64uDec(st.iv);
  const first = (pn - 1) * (PART / BS);
  const blocks = Math.ceil(plain.length / BS);
  const out = new Uint8Array(plain.length + blocks * TAG);
  let at = 0;
  for (let j = 0; j < blocks; j++) {
    const i = first + j;
    const pt = plain.subarray(j * BS, Math.min(plain.length, (j + 1) * BS));
    const sealed = new Uint8Array(await crypto.subtle.encrypt({ name: 'AES-GCM', iv: ivFor(ivp, i), additionalData: aadFor(st.k, i, st.n) }, dek, pt));
    out.set(sealed, at);
    at += sealed.length;
  }
  const part = await env.MEDIA.resumeMultipartUpload(st.k, st.up).uploadPart(pn, out);
  return json({ ok: true, n: pn, etag: part.etag }, 200, ch);
}

async function upFinish(req, env, ch) {
  const body = await readJson(req, FINISH_CAP);
  if (body === TOO_BIG) {
    return json({ ok: false, error: 'too_large' }, 413, ch);
  }
  const st = body && await openToken(env.GATE_SECRET, 'st', body.st);
  if (!st) {
    return json({ ok: false, error: 'unauthorized' }, 401, ch);
  }
  const total = Math.ceil(st.n / PART);
  const seen = new Set();
  const list = [];
  for (const x of Array.isArray(body.parts) ? body.parts : []) {
    const n = Number(x && x.n);
    if (!Number.isInteger(n) || n < 1 || n > total || seen.has(n) || typeof x.etag !== 'string' || !x.etag) {
      return json({ ok: false, error: 'bad_parts' }, 400, ch);
    }
    seen.add(n);
    list.push({ partNumber: n, etag: x.etag });
  }
  if (list.length !== total) {
    return json({ ok: false, error: 'bad_parts' }, 400, ch);
  }
  list.sort((a, b) => a.partNumber - b.partNumber);
  const c = sealedSize(st.n);
  let completed = false;
  let why = '';
  try {
    await env.MEDIA.resumeMultipartUpload(st.k, st.up).complete(list);
    completed = true;
  } catch (e) {
    why = String((e && e.message) || e);
  }
  const obj = await env.MEDIA.head(st.k);
  if (!completed) {
    // The same finish sent again after its answer was lost: this upload's own object (its size and its wrapped key) is
    // the answer.
    if (obj && obj.size === c && (obj.customMetadata || {}).wk === st.wk) {
      return json({ ok: true, n: st.n, c, again: true }, 200, ch);
    }
    // Only R2 saying that the upload or a part is not there means "start again". Anything else is a moment's trouble, and
    // the same finish is worth sending again: a large upload is never thrown away for a passing error.
    if (/\((10011|10024|10025|10048)\)\s*$|NoSuchUpload|InvalidPart|EntityTooSmall/.test(why)) {
      return json({ ok: false, error: 'gone' }, 409, ch);
    }
    return json({ ok: false, error: 'retry' }, 503, ch);
  }
  if (!obj || obj.size !== c) {
    if (obj) {
      await env.MEDIA.delete(st.k);
    }
    return json({ ok: false, error: 'size_mismatch' }, 500, ch);
  }
  return json({ ok: true, n: st.n, c }, 200, ch);
}

async function upAbort(req, env, ch) {
  const body = await readJson(req, JSON_CAP);
  if (body === TOO_BIG) {
    return json({ ok: false, error: 'too_large' }, 413, ch);
  }
  const st = body && await openToken(env.GATE_SECRET, 'st', body.st);
  if (!st) {
    return json({ ok: false, error: 'unauthorized' }, 401, ch);
  }
  try {
    await env.MEDIA.resumeMultipartUpload(st.k, st.up).abort();
  } catch (e) {
    // already gone
  }
  return json({ ok: true }, 200, ch);
}

// ------------------------------------------------------------------ the website's own questions

async function site(req, env) {
  const bytes = await readBytes(req, JSON_CAP);
  if (bytes === null) {
    return json({ ok: false, error: 'too_large' }, 413);
  }
  const raw = new TextDecoder().decode(bytes);
  if (!await signedOk(req, env.GATE_SECRET, raw)) {
    return json({ ok: false, error: 'unauthorized' }, 401);
  }
  let b = null;
  try {
    b = JSON.parse(raw);
  } catch (e) {
    // answered below
  }
  if (!b || typeof b !== 'object') {
    return json({ ok: false, error: 'bad_request' }, 400);
  }
  if (b.op === 'head' || b.op === 'delete') {
    if (!KEY_RE.test(String(b.k))) {
      return json({ ok: false, error: 'bad_key' }, 400);
    }
    const obj = await env.MEDIA.head(b.k);
    if (b.op === 'delete') {
      if (obj) {
        await env.MEDIA.delete(b.k);
      }
      return json({ ok: true, deleted: !!obj }, 200);
    }
    if (!obj) {
      return json({ ok: true, exists: false }, 200);
    }
    const m = obj.customMetadata || {};
    const n = Number(m.n || 0);
    return json({ ok: true, exists: true, n, c: obj.size, sealed: m.v === '1' && obj.size === sealedSize(n), uploaded: when(obj) }, 200);
  }
  if (b.op === 'stats') {
    let objects = 0, size = 0, cursor, pages = 0;
    do {
      const l = await env.MEDIA.list({ prefix: 'v1/', cursor, limit: 1000, include: ['customMetadata'] });
      for (const o of l.objects) {
        objects++;
        size += Number((o.customMetadata || {}).n || 0);
      }
      cursor = l.truncated ? l.cursor : undefined;
    } while (cursor && ++pages < 20);
    return json({ ok: true, objects, bytes: size, partial: !!cursor }, 200);
  }
  return json({ ok: false, error: 'unknown_op' }, 400);
}

// ------------------------------------------------------------------ reading back: a viewer's grant, or the mirror

async function get(req, env, ch, url) {
  const g = await openToken(env.GATE_SECRET, 'get', url.searchParams.get('g') || '');
  if (!g || !KEY_RE.test(String(g.k))) {
    return json({ ok: false, error: 'unauthorized' }, 401, ch);
  }
  const extra = Object.assign({}, ch);
  if (g.dl) {
    const name = String(g.nm || 'file').replace(/[^A-Za-z0-9._ -]/g, '_').slice(0, 100);
    extra['Content-Disposition'] = 'attachment; filename="' + name + '"';
  }
  return serveOpened(req, env, g.k, extra);
}

async function mirror(req, env, url) {
  if (!secretOk(env.MIRROR_SECRET) || !await signedOk(req, env.MIRROR_SECRET, 'GET\n' + url.pathname + url.search)) {
    return json({ ok: false, error: 'unauthorized' }, 401);
  }
  if (url.pathname === '/mirror/list') {
    const after = url.searchParams.get('after') || undefined;
    const limit = Math.min(1000, Math.max(1, Number(url.searchParams.get('limit')) || 500));
    const l = await env.MEDIA.list({ prefix: 'v1/', startAfter: after, limit, include: ['customMetadata', 'httpMetadata'] });
    const objects = l.objects.map((o) => ({
      k: o.key, c: o.size, n: Number((o.customMetadata || {}).n || 0), ct: (o.httpMetadata || {}).contentType || '', etag: o.etag || '', uploaded: when(o),
    }));
    return json({ ok: true, objects, more: !!l.truncated }, 200);
  }
  const k = url.searchParams.get('k') || '';
  if (!KEY_RE.test(k)) {
    return json({ ok: false, error: 'bad_key' }, 400);
  }
  if (url.pathname === '/mirror/raw') {
    const obj = await env.MEDIA.get(k);
    if (!obj) {
      return json({ ok: false, error: 'not_found' }, 404);
    }
    return new Response(obj.body, { status: 200, headers: {
      'Content-Type': 'application/octet-stream', 'Content-Length': String(obj.size), 'X-Zdz-Meta': JSON.stringify(obj.customMetadata || {}),
      'Cache-Control': 'no-store', 'X-Content-Type-Options': 'nosniff' } });
  }
  if (url.pathname === '/mirror/open') {
    return serveOpened(req, env, k, {});
  }
  return json({ ok: false, error: 'not_found' }, 404);
}

/** One stored file, opened on its way out: all of it, or the one range that was asked for. */
async function serveOpened(req, env, k, extra) {
  const head = await env.MEDIA.head(k);
  if (!head) {
    return json({ ok: false, error: 'not_found' }, 404, extra);
  }
  const m = head.customMetadata || {};
  const n = Number(m.n || 0);
  if (m.v !== '1' || Number(m.bs) !== BS || head.size !== sealedSize(n)) {
    return json({ ok: false, error: 'not_sealed' }, 500, extra);
  }
  const r = parseRange(req.headers.get('Range'), n);
  const headers = Object.assign({
    'Content-Type': (head.httpMetadata || {}).contentType || 'application/octet-stream', 'Accept-Ranges': 'bytes',
    'Cache-Control': 'private, no-store', 'X-Content-Type-Options': 'nosniff',
  }, extra);
  if (r === 'unsat') {
    headers['Content-Range'] = 'bytes */' + n;
    return new Response(null, { status: 416, headers });
  }
  const a = r && r !== 'bad' ? r.a : 0;
  const b = r && r !== 'bad' ? r.b : n - 1;
  const len = b - a + 1;
  const status = r && r !== 'bad' ? 206 : 200;   // a range that makes no sense gets the whole file, as HTTP allows
  headers['Content-Length'] = String(len);
  if (status === 206) {
    headers['Content-Range'] = 'bytes ' + a + '-' + b + '/' + n;
  }
  if (req.method === 'HEAD') {
    return new Response(null, { status, headers });
  }
  let dek;
  try {
    dek = await dataKey(env, m.wk);
  } catch (e) {
    return json({ ok: false, error: 'wrong_key' }, 500, extra);   // sealed under another master key than the one set now
  }
  // Only the blocks the range touches are read and opened, so seeking in a long video stays cheap.
  const firstBlock = Math.floor(a / BS);
  const from = firstBlock * CB;
  const to = Math.min(head.size, (Math.floor(b / BS) + 1) * CB);
  const obj = await env.MEDIA.get(k, { range: { offset: from, length: to - from } });
  if (!obj) {
    return json({ ok: false, error: 'not_found' }, 404, extra);
  }
  let out = obj.body.pipeThrough(opener(dek, b64uDec(m.iv), k, n, firstBlock, a - firstBlock * BS, len));
  if (typeof FixedLengthStream === 'function') {   // on Cloudflare: so that the answer keeps its Content-Length
    out = out.pipeThrough(new FixedLengthStream(len));   // eslint-disable-line no-undef
  }
  return new Response(out, { status, headers });
}

/**
 * A stream that opens sealed blocks in order, leaves out the first `skip` bytes and stops after `want`. A block that does
 * not open, or an end that comes too soon, breaks the stream off: a damaged file is never passed for a whole one.
 */
export function opener(dek, ivp, k, n, firstBlock, skip, want) {
  const waiting = [];
  let have = 0;
  let block = firstBlock;
  let left = want;
  const take = (size) => {
    const out = new Uint8Array(size);
    let at = 0;
    while (at < size) {
      const p = waiting[0];
      const t = Math.min(p.length, size - at);
      out.set(p.subarray(0, t), at);
      at += t;
      if (t === p.length) {
        waiting.shift();
      } else {
        waiting[0] = p.subarray(t);
      }
    }
    have -= size;
    return out;
  };
  const emit = async (controller, sealed) => {
    const params = { name: 'AES-GCM', iv: ivFor(ivp, block), additionalData: aadFor(k, block, n) };
    let plain = new Uint8Array(await crypto.subtle.decrypt(params, dek, sealed));
    block++;
    if (skip) {
      plain = plain.subarray(Math.min(skip, plain.length));
      skip = 0;
    }
    if (plain.length > left) {
      plain = plain.subarray(0, left);
    }
    left -= plain.length;
    if (plain.length) {
      controller.enqueue(plain);
    }
  };
  return new TransformStream({
    async transform(chunk, controller) {
      if (left <= 0) {
        return;
      }
      const u = chunk instanceof Uint8Array ? chunk : new Uint8Array(chunk);
      waiting.push(u);
      have += u.length;
      while (have >= CB && left > 0) {
        await emit(controller, take(CB));
      }
    },
    async flush(controller) {
      if (have > 0 && left > 0) {
        await emit(controller, take(have));
      }
      if (left > 0) {
        throw new Error('short');
      }
    },
  });
}

// ------------------------------------------------------------------ the pieces

export function sealedSize(n) {
  return n + Math.ceil(n / BS) * TAG;
}
export function ivFor(ivp, i) {
  const iv = new Uint8Array(12);
  iv.set(ivp.subarray(0, 8));
  new DataView(iv.buffer).setUint32(8, i);
  return iv;
}
export function aadFor(k, i, n) {
  return new TextEncoder().encode('zdz3d|v1|' + k + '|' + i + '|' + n);
}

/** One range of a file: {a, b} (both ends included), null (none asked), 'bad' (not one range) or 'unsat' (past the end). */
export function parseRange(h, size) {
  if (!h) {
    return null;
  }
  const m = /^bytes=(\d*)-(\d*)$/.exec(String(h).trim());
  if (!m || (m[1] === '' && m[2] === '')) {
    return 'bad';
  }
  if (m[1] === '') {
    const last = Number(m[2]);
    return last === 0 ? 'unsat' : { a: Math.max(0, size - last), b: size - 1 };
  }
  const a = Number(m[1]);
  const b = m[2] === '' ? size - 1 : Math.min(Number(m[2]), size - 1);
  return a >= size || b < a ? 'unsat' : { a, b };
}

function when(obj) {
  return obj.uploaded ? new Date(obj.uploaded).toISOString() : '';
}
function now() {
  return Math.floor(Date.now() / 1000);
}
function secretOk(s) {
  return typeof s === 'string' && s.length >= MIN_SECRET;
}
/** The master key: 64 hex letters, spaces allowed (as it reads on paper), or base64 of 32 bytes. null when it is neither. */
function kekBytes(s) {
  if (typeof s !== 'string') {
    return null;
  }
  const text = s.replace(/\s+/g, '');
  if (/^[0-9a-fA-F]{64}$/.test(text)) {
    return Uint8Array.from({ length: 32 }, (_, i) => parseInt(text.slice(i * 2, i * 2 + 2), 16));
  }
  try {
    const u = b64uDec(text);
    return u.length === 32 ? u : null;
  } catch (e) {
    return null;
  }
}
function kekKey(env) {
  return crypto.subtle.importKey('raw', kekBytes(env.MEDIA_KEK), 'AES-KW', false, ['wrapKey', 'unwrapKey']);
}
async function dataKey(env, wk) {
  return crypto.subtle.unwrapKey('raw', b64uDec(wk), await kekKey(env), 'AES-KW', { name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
}

/**
 * A body, read up to its cap whoever sent it, so that a huge one from a stranger can never fill this Worker's memory and
 * take everybody's uploads down with it. Read straight into one buffer: a part is held once, not twice. null: over the cap.
 */
async function readBytes(req, cap) {
  const declared = req.headers.get('Content-Length');
  if (declared !== null && !(Number(declared) <= cap)) {
    return null;
  }
  if (!req.body) {
    return new Uint8Array(0);
  }
  const reader = req.body.getReader();
  const buf = new Uint8Array(cap);
  let got = 0;
  for (;;) {
    const { done, value } = await reader.read();
    if (done) {
      break;
    }
    if (got + value.length > cap) {
      try {
        await reader.cancel();
      } catch (e) {
        // already closed
      }
      return null;
    }
    buf.set(value, got);
    got += value.length;
  }
  return buf.subarray(0, got);
}
const TOO_BIG = Symbol('too_big');
async function readJson(req, cap) {
  const bytes = await readBytes(req, cap);
  if (bytes === null) {
    return TOO_BIG;
  }
  try {
    const v = JSON.parse(new TextDecoder().decode(bytes));
    return v && typeof v === 'object' ? v : null;
  } catch (e) {
    return null;
  }
}

const hmacKeys = new Map();
async function hmacHex(secret, msg) {
  let key = hmacKeys.get(secret);
  if (!key) {
    key = await crypto.subtle.importKey('raw', new TextEncoder().encode(secret), { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
    hmacKeys.set(secret, key);
  }
  const mac = new Uint8Array(await crypto.subtle.sign('HMAC', key, new TextEncoder().encode(msg)));
  return Array.from(mac, (x) => x.toString(16).padStart(2, '0')).join('');
}
/** Every character is compared, whatever the first ones are. */
function same(a, b) {
  const x = String(a);
  const y = String(b);
  if (x.length !== y.length) {
    return false;
  }
  let diff = 0;
  for (let i = 0; i < x.length; i++) {
    diff |= x.charCodeAt(i) ^ y.charCodeAt(i);
  }
  return diff === 0;
}

export async function sealToken(secret, purpose, obj) {
  const body = b64u(new TextEncoder().encode(JSON.stringify(Object.assign({ p: purpose }, obj))));
  return body + '.' + await hmacHex(secret, purpose + '|' + body);
}
/** What a token says, or null when it is forged, for another purpose, or over. */
export async function openToken(secret, purpose, token) {
  if (typeof token !== 'string' || token.length > 4096) {
    return null;
  }
  const dot = token.lastIndexOf('.');
  if (dot < 1) {
    return null;
  }
  const body = token.slice(0, dot);
  if (!same(token.slice(dot + 1), await hmacHex(secret, purpose + '|' + body))) {
    return null;
  }
  try {
    const v = JSON.parse(new TextDecoder().decode(b64uDec(body)));
    return v && v.p === purpose && Number.isInteger(v.x) && v.x >= now() ? v : null;
  } catch (e) {
    return null;
  }
}

/** Is this request the website's, or the mirror's: signed with their secret, over exactly this, in the last five minutes? */
async function signedOk(req, secret, what) {
  const time = req.headers.get('X-Zdz-Time') || '';
  const nonce = req.headers.get('X-Zdz-Nonce') || '';
  const sig = req.headers.get('X-Zdz-Sig') || '';
  if (!/^\d{9,11}$/.test(time) || !/^[A-Za-z0-9_-]{16,64}$/.test(nonce) || Math.abs(now() - Number(time)) > SKEW) {
    return false;
  }
  return same(sig, await hmacHex(secret, time + '\n' + nonce + '\n' + what));
}

function b64u(bytes) {
  let s = '';
  for (const x of bytes) {
    s += String.fromCharCode(x);
  }
  return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}
/** base64url or plain base64, with or without its padding. */
function b64uDec(text) {
  let s = String(text).trim().replace(/-/g, '+').replace(/_/g, '/');
  while (s.length % 4) {
    s += '=';
  }
  return Uint8Array.from(atob(s), (c) => c.charCodeAt(0));
}
