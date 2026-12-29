/**
 * zdz-docs-gate: the only way into the business's document store.
 *
 * A small Cloudflare Worker in front of a D1 database (the list of estimates, invoices and payments) and an R2 bucket
 * (one file per version of a document). The website's Estimates app signs every request; nothing else gets in.
 *
 * "fb" in a name (fb.queue, fb_state, fb_id) always means the billing system, whichever one the business uses.
 *
 * What this Worker can and cannot read. The website seals names, addresses, email addresses, phone numbers, lines and
 * payment notes before they leave it, with a key that never comes here. This Worker holds numbers, totals, dates, states
 * and user ids in the clear and everything else as sealed text. It refuses a customer field that is not sealed, and never
 * writes a request's contents into an error or a log.
 *
 * Bindings: env.DB (D1), env.DOCS (R2), secret env.GATE_SECRET (32 characters or more; the same value as the website's
 * ZDZ_DOCS_GATE_SECRET), and env.HISTORY (a second D1 database, only for a business that keeps the history of its billing
 * system). Set-up, restoring and rotating: gateway/README.md and RESTORE.md beside this file.
 *
 *   GET  /health   which version runs and whether its bindings are there. Never a value.
 *   POST /rpc      {"op": "<name>", "args": {…}}  ->  {"ok": true, "result": …}  or  {"ok": false, "error": "<code>", "message": "…"}
 *                  X-Zdz-Time   unix seconds, within 5 minutes of this Worker's clock
 *                  X-Zdz-Nonce  22 to 64 characters of base64url, good for one request
 *                  X-Zdz-Sig    hex HMAC-SHA256 of  time "\n" nonce "\n" body  under GATE_SECRET
 *
 * Handing a document over to the billing system. This Worker never talks to a billing system: the website's catch-up does,
 * and records here what happened. Nothing may ever be handed over twice, so every document and payment has a state:
 *
 *   waiting  -> fb.claim ->  sending                 taken by one run; closed to edits from here on
 *   sending  -> fb.done  ->  done                    the billing system has it; its id and number there are kept
 *   sending  -> fb.back  ->  waiting                 certain that nothing reached the billing system
 *   sending  -> fb.check ->  check                   not certain, or cut off (fb.stuck): a person looks
 *   check    -> fb.retry ->  waiting                 a person sends it again
 *   check    -> fb.done  ->  done                    a person entered it by hand
 *
 *   A claim answers a number (tries). Only the holder of the latest number can move the document on, so a run that was
 *   taken over can change nothing. A document that has ever been in "check" may exist in the billing system, so it is
 *   never edited or voided here again (fb_checked stays 1).
 *
 * R2 keys are docs/<id>/v<version>-<8 random>.json and are kept in docs.body_key: two updates racing on one version write
 * two objects, and neither can delete or overwrite the other's.
 *
 * The history (hist.*, the last part of this file): a sealed second copy of the billing system's own estimates and
 * invoices. It has a database of its own, env.HISTORY, so none of it can ever enter the line to the billing system, and
 * either database can be put back to an earlier time without the other. Without that binding the desk works as before.
 *
 * One file and no imports, so it can also be pasted into the Cloudflare dashboard's editor.
 */

const VERSION = '1.1.0';                     // what GET /health answers
const MAX_BODY_BYTES = 1024 * 1024;          // the whole request
const MAX_DOC_CHARS = 512 * 1024;            // one sealed document
const MAX_SEALED = 4096;                     // a sealed label, or a payment's sealed details
const MAX_VIEW_SEALED = 600;                 // a sealed page token (about 160 characters; room to spare)
const MAX_NOTE = 300;
const MIN_SECRET = 32;
const CLOCK_SKEW_S = 300;
const NONCE_KEEP_S = 900;                    // longer than a request can stay valid (twice the skew)
const MAX_CENTS = 1e12;                      // a sanity bound on amounts; the business's own ceiling is the website's
const MAX_USER = 2147483647;
const NUMBER_RE = /^DESK-(E|I)-\d{4}-[ABCDEFGHJKMNPQRSTUVWXYZ23456789]{4}$/;   // no 0, O, 1, I, L: read aloud cleanly
const DOC_ID_RE = /^d_[a-z2-7]{20}$/;
const PAY_ID_RE = /^p_[a-z2-7]{20}$/;
const NONCE_RE = /^[A-Za-z0-9_-]{22,64}$/;
const SIG_RE = /^[0-9a-f]{64}$/;
const TIME_RE = /^\d{1,12}$/;
const DATE_RE = /^(\d{4})-(\d{2})-(\d{2})$/;
const STAMP_RE = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/;
const VIEW_HASH_RE = /^[0-9a-f]{64}$/;       // the SHA-256 of a customer's page token
const SEALED_RE = /^s1:[A-Za-z0-9+/]+={0,2}$/;
const MIN_SEALED = 3 + 56;                   // 's1:' + base64 of a 24-byte nonce, a 16-byte tag and at least '{}'
const FB_ID_RE = /^[0-9A-Za-z_.:-]{1,64}$/;  // an id in the billing system: opaque, never a sentence or an address
const FB_NUMBER_RE = /^[0-9A-Za-z_.:#/-]{1,40}$/;
const METHOD_RE = /^[a-z][a-z0-9_]{0,23}$/;  // how a payment came in: a code from the website's own list
// The result of marking an estimate accepted is kept as a code ("not_verified"), never as a message from the billing
// system: no '@', no quotes and no line breaks, so nothing shaped like an address can be stored readable here.
const NOTE_CODE_RE = /^[A-Za-z0-9_.,:;=()#/ -]*$/;
// What blanked() takes out: "+44 20 7946 0000", "(555) 010-0123", "020 7946 0000". Neither touches the ids the catch-up keeps in
// its notes ("client=55501@v2", "twin=880123") nor a document's number ("#0001002345").
const ADDRESS_RE = /[^\s@"'<>()]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/g;
const PHONE_RE = /\+\d[\d\s().-]{6,20}\d|(?<![=#\d])\(?\d{3}\)?[\s.-]?\d{3}[\s.-]?\d{4}\b|(?<![=#\w-])\(?0\d[\d\s().-]{6,16}\d\b/g;
const SEEN_LEVELS = ['opened', 'viewed', 'engaged'];
const B32 = 'abcdefghijklmnopqrstuvwxyz234567';

/*
 * The tables, one entry per column. A new database is made with all of them; a database made by an earlier version gets
 * the ones it lacks on the first request after an update, so a column added later goes at the end and is nullable or has
 * a default.
 */
const DOC_COLUMNS = [
  ['id', 'id TEXT PRIMARY KEY'],
  ['kind', 'kind TEXT NOT NULL'],                          // estimate | invoice
  ['number', 'number TEXT NOT NULL UNIQUE'],               // the temporary number
  ['version', 'version INTEGER NOT NULL'],
  ['status', 'status TEXT NOT NULL'],                      // draft | emailed | void
  ['from_doc', 'from_doc TEXT'],                           // the estimate here that an invoice was made from
  ['from_fb', 'from_fb TEXT'],                             // the billing system's estimate a document was made from
  ['total_cents', 'total_cents INTEGER NOT NULL'],
  ['paid_cents', 'paid_cents INTEGER NOT NULL DEFAULT 0'],
  ['label', 'label TEXT NOT NULL'],                        // sealed: what the list shows (who it is for)
  ['created_by', 'created_by INTEGER NOT NULL'],
  ['created_at', 'created_at TEXT NOT NULL'],
  ['updated_by', 'updated_by INTEGER'],
  ['updated_at', 'updated_at TEXT NOT NULL'],
  ['emailed_at', 'emailed_at TEXT'],
  ['emailed_count', 'emailed_count INTEGER NOT NULL DEFAULT 0'],
  ['fb_state', "fb_state TEXT NOT NULL DEFAULT 'waiting'"],   // waiting | sending | done | check | void
  ['fb_id', 'fb_id TEXT'],
  ['fb_number', 'fb_number TEXT'],
  ['fb_client_id', 'fb_client_id TEXT'],
  ['fb_note', 'fb_note TEXT'],
  ['fb_at', 'fb_at TEXT'],
  ['fb_tries', 'fb_tries INTEGER NOT NULL DEFAULT 0'],     // counts claims; the latest number is the claim's token
  ['body_key', 'body_key TEXT NOT NULL'],                  // never leaves this Worker
  ['fb_checked', 'fb_checked INTEGER NOT NULL DEFAULT 0'], // 1 once it has been in "check": it may be in the billing system
  // The customer's side: one page link per document, kept as the hash of its token and the token sealed by the website.
  ['view_hash', 'view_hash TEXT'],                         // finds the document; never leaves this Worker
  ['view_sealed', 'view_sealed TEXT'],                     // only doc.view answers it
  ['view_at', 'view_at TEXT'],                             // when the link was made: "a link exists"
  ['opened_first', 'opened_first TEXT'],
  ['opened_last', 'opened_last TEXT'],
  ['opened_count', 'opened_count INTEGER NOT NULL DEFAULT 0'],
  ['viewed_first', 'viewed_first TEXT'],
  ['viewed_last', 'viewed_last TEXT'],
  ['viewed_count', 'viewed_count INTEGER NOT NULL DEFAULT 0'],
  ['engaged_first', 'engaged_first TEXT'],
  ['engaged_last', 'engaged_last TEXT'],
  ['engaged_count', 'engaged_count INTEGER NOT NULL DEFAULT 0'],
  ['approved_at', 'approved_at TEXT'],                     // set once by doc.approve, never cleared
  ['approved_version', 'approved_version INTEGER'],
  ['fb_accept', "fb_accept TEXT NOT NULL DEFAULT ''"],     // '' | waiting | done | failed: marked accepted over there?
  ['fb_accept_at', 'fb_accept_at TEXT'],
];
const PAY_COLUMNS = [
  ['id', 'id TEXT PRIMARY KEY'],
  ['doc_id', 'doc_id TEXT NOT NULL'],
  ['amount_cents', 'amount_cents INTEGER NOT NULL'],
  ['paid_on', 'paid_on TEXT NOT NULL'],
  ['method', 'method TEXT NOT NULL'],
  ['sealed', 'sealed TEXT NOT NULL'],                      // sealed: the check number, the note, who took it
  ['created_by', 'created_by INTEGER NOT NULL'],
  ['created_at', 'created_at TEXT NOT NULL'],
  ['void', 'void INTEGER NOT NULL DEFAULT 0'],
  ['fb_state', "fb_state TEXT NOT NULL DEFAULT 'waiting'"],
  ['fb_id', 'fb_id TEXT'],
  ['fb_note', 'fb_note TEXT'],
  ['fb_at', 'fb_at TEXT'],
  ['fb_tries', 'fb_tries INTEGER NOT NULL DEFAULT 0'],
  ['fb_checked', 'fb_checked INTEGER NOT NULL DEFAULT 0'],
];
const createTable = (name, columns) => `CREATE TABLE IF NOT EXISTS ${name} (${columns.map((c) => c[1]).join(', ')})`;
const TABLES = [
  createTable('docs', DOC_COLUMNS),
  createTable('pays', PAY_COLUMNS),
  'CREATE TABLE IF NOT EXISTS nonces (nonce TEXT PRIMARY KEY, at INTEGER NOT NULL)',
  'CREATE TABLE IF NOT EXISTS events (id INTEGER PRIMARY KEY AUTOINCREMENT, at TEXT, op TEXT, ref TEXT, who INTEGER)',
];
// Made after the columns exist: an index on a column that an older table does not have yet would fail.
const INDEXES = [
  'CREATE INDEX IF NOT EXISTS docs_fb ON docs (fb_state, created_at)',
  'CREATE INDEX IF NOT EXISTS docs_updated ON docs (updated_at)',
  'CREATE INDEX IF NOT EXISTS pays_doc ON pays (doc_id)',
  'CREATE INDEX IF NOT EXISTS pays_fb ON pays (fb_state, created_at)',
  'CREATE INDEX IF NOT EXISTS nonces_at ON nonces (at)',
  'CREATE UNIQUE INDEX IF NOT EXISTS docs_view ON docs (view_hash)',   // SQLite allows many NULLs in a unique index
  'CREATE INDEX IF NOT EXISTS docs_accept ON docs (fb_accept, approved_at)',
];

let schemaReady = false;    // true once this running copy has seen the tables complete
let lastPrune = 0;
let keyCache = { secret: null, key: null };

class GateError extends Error {
  constructor(status, code, message) {
    super(code);
    this.status = status;
    this.code = code;
    this.plain = message || '';
  }
}

export default {
  async fetch(request, env) {
    try {
      return await handle(request, env);
    } catch (e) {
      if (e instanceof GateError) {
        return answer(e.status, { ok: false, error: e.code, message: e.plain });
      }
      // Never the error's own text: a database message can carry a bound value.
      console.error('zdz-docs-gate: server_error', e && e.name ? e.name : 'Error');
      return answer(500, { ok: false, error: 'server_error', message: 'The gateway could not finish this request.' });
    }
  },
};

// ------------------------------------------------------------------ the door

async function handle(request, env) {
  const url = new URL(request.url);
  const secret = typeof env.GATE_SECRET === 'string' && env.GATE_SECRET.length >= MIN_SECRET ? env.GATE_SECRET : '';
  if (request.method === 'GET' && url.pathname === '/health') {
    return answer(200, {
      ok: true, service: 'zdz-docs-gate', version: VERSION,
      ready: { database: !!env.DB, bucket: !!env.DOCS, gate_secret: secret !== '' },
      history: !!env.HISTORY,   // not one of `ready`: a desk without a history lacks nothing
    });
  }
  if (request.method !== 'POST' || url.pathname !== '/rpc') {
    return answer(404, { ok: false, error: 'not_found' });
  }
  if (secret === '' || !env.DB || !env.DOCS) {
    return answer(503, { ok: false, error: 'not_configured' });
  }

  // Cheapest refusals first; nothing is read from or written to the database for a request that is not the website's.
  const declared = request.headers.get('content-length');
  if (declared !== null && /^\d+$/.test(declared) && Number(declared) > MAX_BODY_BYTES) {
    return answer(413, { ok: false, error: 'too_large' });
  }
  const time = request.headers.get('x-zdz-time') || '';
  const nonce = request.headers.get('x-zdz-nonce') || '';
  const sig = (request.headers.get('x-zdz-sig') || '').toLowerCase();
  const now = Math.floor(Date.now() / 1000);
  if (!TIME_RE.test(time) || Math.abs(now - Number(time)) > CLOCK_SKEW_S || !NONCE_RE.test(nonce) || !SIG_RE.test(sig)) {
    return unauthorized();
  }
  const raw = await readCapped(request, MAX_BODY_BYTES);
  if (raw === null) {
    return answer(413, { ok: false, error: 'too_large' });
  }
  if (!sameHex(await hmacHex(secret, time + '\n' + nonce + '\n', raw), sig)) {
    return unauthorized();
  }

  await ensureSchema(env);
  if (now - lastPrune > 60) {
    lastPrune = now;
    await env.DB.prepare('DELETE FROM nonces WHERE at < ?').bind(now - NONCE_KEEP_S).run();
  }
  const fresh = await env.DB.prepare('INSERT OR IGNORE INTO nonces (nonce, at) VALUES (?, ?)').bind(nonce, now).run();
  if (changes(fresh) !== 1) {
    return unauthorized();   // the same request sent again
  }

  let msg;
  try {
    msg = JSON.parse(new TextDecoder().decode(raw));
  } catch (e) {
    throw bad('The request was not JSON.');
  }
  if (!msg || typeof msg !== 'object' || Array.isArray(msg) || typeof msg.op !== 'string') {
    throw bad('The request has no op.');
  }
  const args = msg.args === undefined || msg.args === null ? {} : msg.args;
  if (typeof args !== 'object' || Array.isArray(args)) {
    throw bad('args must be an object.');
  }
  const fn = Object.prototype.hasOwnProperty.call(OPS, msg.op) ? OPS[msg.op] : null;
  if (!fn) {
    throw new GateError(400, 'unknown_op', 'There is no such operation.');
  }
  return answer(200, { ok: true, result: await fn(env, args) });
}

/** The body, read with a running cap, so an endless one is never held whole. null when it is over. */
async function readCapped(request, max) {
  if (!request.body) {
    return new Uint8Array(0);
  }
  const reader = request.body.getReader();
  const parts = [];
  let size = 0;
  for (;;) {
    const { done, value } = await reader.read();
    if (done) {
      break;
    }
    size += value.byteLength;
    if (size > max) {
      try {
        await reader.cancel();
      } catch (e) {
        // already closed
      }
      return null;
    }
    parts.push(value);
  }
  const out = new Uint8Array(size);
  let at = 0;
  for (const p of parts) {
    out.set(p, at);
    at += p.byteLength;
  }
  return out;
}

/** One answer for every reason, so a caller learns nothing from it. */
function unauthorized() {
  return answer(401, { ok: false, error: 'unauthorized' });
}

function answer(status, obj) {
  return new Response(JSON.stringify(obj), {
    status,
    headers: {
      'content-type': 'application/json; charset=utf-8', 'cache-control': 'no-store', 'x-content-type-options': 'nosniff',
    },
  });
}

async function hmacHex(secret, prefix, rawBody) {
  if (keyCache.secret !== secret) {
    keyCache = {
      secret,
      key: await crypto.subtle.importKey('raw', new TextEncoder().encode(secret), { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']),
    };
  }
  const head = new TextEncoder().encode(prefix);
  const all = new Uint8Array(head.byteLength + rawBody.byteLength);
  all.set(head, 0);
  all.set(rawBody, head.byteLength);
  const mac = new Uint8Array(await crypto.subtle.sign('HMAC', keyCache.key, all));
  let hex = '';
  for (let i = 0; i < mac.length; i++) {
    hex += mac[i].toString(16).padStart(2, '0');
  }
  return hex;
}

/** Both are 64 lowercase hex characters (checked before); every character is compared, whatever the first ones are. */
function sameHex(a, b) {
  if (a.length !== b.length) {
    return false;
  }
  let diff = 0;
  for (let i = 0; i < a.length; i++) {
    diff |= a.charCodeAt(i) ^ b.charCodeAt(i);
  }
  return diff === 0;
}

/**
 * The tables, made on the first signed request and completed after an update. Every step can be run twice, and
 * schemaReady is set only at the end: a step that fails part-way fails this request, and the next one does the rest.
 */
async function ensureSchema(env) {
  if (schemaReady) {
    return;
  }
  await env.DB.batch(TABLES.map((sql) => env.DB.prepare(sql)));
  await addMissingColumns(env, 'docs', DOC_COLUMNS);
  await addMissingColumns(env, 'pays', PAY_COLUMNS);
  await env.DB.batch(INDEXES.map((sql) => env.DB.prepare(sql)));
  schemaReady = true;
}

async function addMissingColumns(env, table, columns) {
  const info = await env.DB.prepare(`PRAGMA table_info(${table})`).all();
  const have = new Set((info.results || []).map((c) => c.name));
  for (const [name, ddl] of columns) {
    if (have.has(name)) {
      continue;
    }
    try {
      await env.DB.prepare(`ALTER TABLE ${table} ADD COLUMN ${ddl}`).run();
    } catch (e) {
      // Another running copy added it between the read and this statement; anything else is a real failure.
      if (!/duplicate column/i.test(errText(e))) {
        throw e;
      }
    }
  }
}

// ------------------------------------------------------------------ checking what came in

function bad(message) {
  return new GateError(400, 'bad_request', message);
}
function given(v) {
  return v !== undefined && v !== null && v !== '';
}
function str(v, name, max) {
  if (!given(v)) {
    throw bad(name + ' is required.');
  }
  if (typeof v !== 'string') {
    throw bad(name + ' must be text.');
  }
  if (v.length > max) {
    throw new GateError(413, 'too_large', name + ' is too long.');
  }
  return v;
}
/** Text the website sealed. Readable text is refused, so a fault on the website cannot leave a customer's details here. */
function sealedText(v, name, max) {
  const s = str(v, name, max);
  if (s.length < MIN_SEALED || (s.length - 3) % 4 !== 0 || !SEALED_RE.test(s)) {
    throw new GateError(400, 'not_sealed', name + ' must be sealed by the website.');
  }
  return s;
}
function int(v, name, min, max, dflt) {
  if (!given(v)) {
    if (dflt !== undefined) {
      return dflt;
    }
    throw bad(name + ' is required.');
  }
  const n = typeof v === 'string' && /^-?\d+$/.test(v) ? Number(v) : v;
  if (typeof n !== 'number' || !Number.isInteger(n) || n < min || n > max) {
    throw bad(name + ' must be a whole number from ' + min + ' to ' + max + '.');
  }
  return n;
}
function oneOf(v, name, list, dflt) {
  if (!given(v) && dflt !== undefined) {
    return dflt;
  }
  if (typeof v !== 'string' || list.indexOf(v) === -1) {
    throw bad(name + ' must be one of: ' + list.join(', ') + '.');
  }
  return v;
}
function shaped(v, name, re) {
  const s = String(v);
  if (!re.test(s)) {
    throw bad(name + ' is not in the right form.');
  }
  return s;
}
function docId(v) {
  if (typeof v !== 'string' || !DOC_ID_RE.test(v)) {
    throw bad('id is not a document id.');
  }
  return v;
}
function payId(v) {
  if (typeof v !== 'string' || !PAY_ID_RE.test(v)) {
    throw bad('id is not a payment id.');
  }
  return v;
}
function tempNumber(v) {
  const s = str(v, 'number', 40);
  const m = NUMBER_RE.exec(s);
  if (!m) {
    throw new GateError(400, 'bad_number', 'The number is not a temporary number.');
  }
  return { number: s, kind: m[1] === 'E' ? 'estimate' : 'invoice' };
}
function viewHash(v) {
  if (typeof v !== 'string' || !VIEW_HASH_RE.test(v)) {
    throw bad('view_hash is not a page hash.');
  }
  return v;
}
/** Who did it: a website user id; 0 is the website itself. */
function who(v) {
  return int(v, 'by', 0, MAX_USER, 0);
}
/**
 * Without the email addresses and phone numbers. A note is the one text kept readable here. The website cleans it before it
 * sends it; this is the second net, for a billing system's message that slips through the first.
 */
function blanked(text) {
  return text.replace(ADDRESS_RE, '[email]').replace(PHONE_RE, '[number]');
}
/** What went wrong with a hand-over, for the check list: the website's own words, codes and ids. */
function note(v) {
  if (v === undefined || v === null) {
    return null;
  }
  if (typeof v !== 'string') {
    throw bad('note must be text.');
  }
  return blanked(v.slice(0, 4096)).slice(0, MAX_NOTE);
}
function dateOnly(v, name) {
  const m = typeof v === 'string' ? DATE_RE.exec(v) : null;
  if (!m) {
    throw bad(name + ' must be YYYY-MM-DD.');
  }
  const d = new Date(Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3])));
  if (d.getUTCFullYear() !== Number(m[1]) || d.getUTCMonth() !== Number(m[2]) - 1 || d.getUTCDate() !== Number(m[3])) {
    throw bad(name + ' is not a real date.');
  }
  return v;
}
function triesArg(v) {
  return given(v) ? int(v, 'tries', 1, 1000000) : null;
}
function needTries(v) {
  const t = triesArg(v);
  if (t === null) {
    throw bad('tries is required: pass the number the claim answered.');
  }
  return t;
}
function kindTable(v) {
  return oneOf(v, 'kind', ['doc', 'pay']) === 'doc' ? 'docs' : 'pays';
}
function anyId(table, v) {
  return table === 'docs' ? docId(v) : payId(v);
}

// ------------------------------------------------------------------ helpers

function nowIso() {
  return new Date().toISOString().replace(/\.\d{3}Z$/, 'Z');
}
function newId(prefix) {
  const b = new Uint8Array(20);
  crypto.getRandomValues(b);
  let s = prefix;
  for (let i = 0; i < b.length; i++) {
    s += B32[b[i] & 31];
  }
  return s;
}
function bodyKey(id, version) {
  return 'docs/' + id + '/v' + version + '-' + newId('').slice(0, 8) + '.json';
}
function putBody(env, key, body) {
  return env.DOCS.put(key, body, { httpMetadata: { contentType: 'application/octet-stream' } });
}
/** A row as it is answered. Where the file is, and the customer's link, stay in here; doc.view alone adds view_sealed. */
const HIDDEN = ['body_key', 'view_hash', 'view_sealed'];
function pub(row) {
  if (!row) {
    return row;
  }
  const out = {};
  for (const k of Object.keys(row)) {
    if (HIDDEN.indexOf(k) === -1) {
      out[k] = row[k];
    }
  }
  return out;
}
function notFound(what = 'document') {
  return new GateError(404, 'not_found', 'No such ' + what + '.');
}
function numberTaken() {
  return new GateError(409, 'number_taken', 'That number is already used.');
}
function lockedError() {
  return new GateError(409, 'locked', 'This document can no longer be changed.');
}
function belowPaid() {
  return new GateError(409, 'below_paid', 'The new total is less than what has already been paid.');
}
function editConflict() {
  return new GateError(409, 'changed', 'Someone changed this document since it was opened.');
}
function approvedError() {
  return new GateError(409, 'approved', 'The customer approved this estimate, so it can no longer be changed. If the work changed, make a new estimate.');
}
function changedForCustomer() {
  return new GateError(409, 'changed', 'This estimate was changed since it was opened. Open the link again to see the latest version.');
}
function hasPayments() {
  return new GateError(409, 'has_payments', 'Void its payments first.');
}
function sentToBilling(what) {
  return new GateError(409, 'sent_to_billing', 'This ' + what + ' may be in the billing system already; an administrator resolves it.');
}
function overBalance() {
  return new GateError(409, 'over', 'That is more than the invoice still owes.');
}
function voidInvoice() {
  return new GateError(409, 'void', 'This invoice is void.');
}
function badState() {
  return new GateError(409, 'bad_state', 'It is not in a state that allows this.');
}
/** The document behind a customer's link. "No such link" and "void" get the same answer: the page shows one thing for both. */
async function byView(env, hash) {
  const row = await env.DB.prepare('SELECT * FROM docs WHERE view_hash = ?').bind(hash).first();
  if (!row || (row.kind !== 'estimate' && row.kind !== 'invoice') || row.status === 'void') {
    throw notFound();
  }
  return row;
}
/**
 * One line of the log, written after a change is committed. It is best effort: a log that cannot be written must never
 * turn a success (a payment kept, a claim made) into an error that the website would try again.
 */
async function logEvent(env, op, ref, by) {
  try {
    await eventRow(env, op, ref, by).run();
  } catch (e) {
    console.error('zdz-docs-gate: events row not written', op);
  }
}
function eventRow(env, op, ref, by) {
  return env.DB.prepare('INSERT INTO events (at, op, ref, who) VALUES (?, ?, ?, ?)').bind(nowIso(), op, ref, by);
}
function getDoc(env, id) {
  return env.DB.prepare('SELECT * FROM docs WHERE id = ?').bind(id).first();
}
function getPay(env, id) {
  return env.DB.prepare('SELECT * FROM pays WHERE id = ?').bind(id).first();
}
async function readBody(env, key) {
  const obj = key ? await env.DOCS.get(key) : null;
  if (!obj) {
    throw new GateError(500, 'body_missing', 'The stored document could not be read.');
  }
  return obj.text();
}
/** For the hand-over line: null when the file is not there, READ_FAILED when the bucket did not answer (try again later). */
const READ_FAILED = Symbol('read_failed');
async function readBodySafe(env, key) {
  try {
    const obj = key ? await env.DOCS.get(key) : null;
    return obj ? await obj.text() : null;
  } catch (e) {
    console.error('zdz-docs-gate: a stored file could not be read just now');
    return READ_FAILED;
  }
}
async function liveSum(env, id) {
  return Number(await env.DB.prepare('SELECT COALESCE(SUM(amount_cents), 0) AS n FROM pays WHERE doc_id = ? AND void = 0').bind(id).first('n'));
}
async function liveCount(env, id) {
  return Number(await env.DB.prepare('SELECT COUNT(*) AS n FROM pays WHERE doc_id = ? AND void = 0').bind(id).first('n'));
}
function recountPaid(env, id) {
  return env.DB.prepare(
    'UPDATE docs SET paid_cents = (SELECT COALESCE(SUM(amount_cents), 0) FROM pays WHERE doc_id = ? AND void = 0) WHERE id = ?'
  ).bind(id, id);
}
function changes(res) {
  return res && res.meta ? Number(res.meta.changes) || 0 : 0;
}
/** An error's text and its cause's (D1 can wrap the SQLite message in cause). For matching only; never answered. */
function errText(e) {
  const own = String(e && e.message ? e.message : e);
  const cause = e && e.cause ? String(e.cause.message ? e.cause.message : e.cause) : '';
  return own + ' ' + cause;
}
function isUnique(e) {
  return /UNIQUE constraint failed/i.test(errText(e));
}
/** Closed to edits and to voiding: void, handed over or being handed over, or once in "check" (it may be over there). */
function isClosed(row) {
  return row.status === 'void' || row.fb_state !== 'waiting' || Number(row.fb_checked) !== 0;
}

// ------------------------------------------------------------------ documents

const OPS = Object.create(null);

OPS['doc.create'] = async (env, a) => {
  const kind = oneOf(a.kind, 'kind', ['estimate', 'invoice']);
  const temp = tempNumber(a.number);
  if (temp.kind !== kind) {
    throw new GateError(400, 'number_kind', 'An estimate number starts DESK-E, an invoice number DESK-I.');
  }
  const number = temp.number;
  const total = int(a.total_cents, 'total_cents', 0, MAX_CENTS);
  const label = sealedText(a.label, 'label', MAX_SEALED);
  const body = sealedText(a.body, 'body', MAX_DOC_CHARS);
  const by = int(a.created_by, 'created_by', 0, MAX_USER);
  let fromDoc = null;
  if (given(a.from_doc)) {
    fromDoc = docId(a.from_doc);
    const src = await getDoc(env, fromDoc);
    if (!src || src.kind !== 'estimate') {
      throw new GateError(400, 'bad_from_doc', 'from_doc is not an estimate in this store.');
    }
  }
  const fromFb = given(a.from_fb) ? shaped(a.from_fb, 'from_fb', FB_NUMBER_RE) : null;
  if (await env.DB.prepare('SELECT 1 AS x FROM docs WHERE number = ?').bind(number).first()) {
    throw numberTaken();
  }
  const id = newId('d_');
  const key = bodyKey(id, 1);
  const at = nowIso();
  await putBody(env, key, body);
  try {
    await env.DB.batch([
      env.DB.prepare(
        `INSERT INTO docs (id, kind, number, version, status, from_doc, from_fb, total_cents, paid_cents, label,
          created_by, created_at, updated_by, updated_at, fb_state, body_key)
         VALUES (?, ?, ?, 1, 'draft', ?, ?, ?, 0, ?, ?, ?, ?, ?, 'waiting', ?)`
      ).bind(id, kind, number, fromDoc, fromFb, total, label, by, at, by, at, key),
      eventRow(env, 'doc.create', id, by),
    ]);
  } catch (e) {
    // The file is removed only when it is certain that no row was made. After any other database error the row may have
    // been committed and only the answer lost, and a row without its file is worse than a file without a row.
    if (isUnique(e)) {
      await env.DOCS.delete(key);
      throw numberTaken();
    }
    throw e;
  }
  return { id, version: 1, number };
};

OPS['doc.update'] = async (env, a) => {
  const id = docId(a.id);
  const base = int(a.base_version, 'base_version', 1, 1000000);
  const total = int(a.total_cents, 'total_cents', 0, MAX_CENTS);
  const label = sealedText(a.label, 'label', MAX_SEALED);
  const body = sealedText(a.body, 'body', MAX_DOC_CHARS);
  const by = int(a.updated_by, 'updated_by', 0, MAX_USER);
  const refuse = async (row) => {
    // What a customer approved is never changed under them. Said first: it is the reason that matters, even when the edit
    // was also stale or the estimate has been handed over since.
    if (row.approved_at) {
      throw approvedError();
    }
    if (isClosed(row)) {
      throw lockedError();
    }
    if (Number(row.version) !== base) {
      throw editConflict();
    }
    if (total < (await liveSum(env, id))) {
      throw belowPaid();
    }
  };
  const row = await getDoc(env, id);
  if (!row) {
    throw notFound();
  }
  await refuse(row);
  const next = base + 1;
  const key = bodyKey(id, next);
  await putBody(env, key, body);
  // Every condition again inside the write: a payment, an approval or a claim can land between the read and here. A
  // database error leaves the new file in place (the update may have been committed); only a certain no-op removes it.
  const res = await env.DB.prepare(
    `UPDATE docs SET version = ?, total_cents = ?, label = ?, updated_by = ?, updated_at = ?, body_key = ?
     WHERE id = ? AND version = ? AND fb_state = 'waiting' AND status <> 'void' AND fb_checked = 0
       AND approved_at IS NULL
       AND ? >= (SELECT COALESCE(SUM(amount_cents), 0) FROM pays WHERE doc_id = ? AND void = 0)`
  ).bind(next, total, label, by, nowIso(), key, id, base, total, id).run();
  if (changes(res) !== 1) {
    await env.DOCS.delete(key);   // this request's own file only: no other request can have this key
    const now = await getDoc(env, id);
    if (now) {
      await refuse(now);          // say why, as it is now
    }
    throw editConflict();
  }
  await logEvent(env, 'doc.update', id, by);
  return { id, version: next };
};

OPS['doc.get'] = async (env, a) => {
  const id = docId(a.id);
  const row = await getDoc(env, id);
  if (!row) {
    throw notFound();
  }
  const body = await readBody(env, row.body_key);
  const pays = await env.DB.prepare('SELECT * FROM pays WHERE doc_id = ? ORDER BY created_at DESC, id DESC').bind(id).all();
  return { doc: pub(row), body, pays: (pays.results || []).map(pub) };
};

OPS['doc.list'] = async (env, a) => {
  const kind = oneOf(a.kind, 'kind', ['estimate', 'invoice'], null);
  const openOnly = a.open_only === true || a.open_only === 1 || a.open_only === '1' || a.open_only === 'true';
  const createdBy = int(a.created_by, 'created_by', 0, MAX_USER, null);
  const limit = int(a.limit, 'limit', 1, 200, 100);
  const where = ['1 = 1'];
  const binds = [];
  if (kind) {
    where.push('kind = ?');
    binds.push(kind);
  }
  if (openOnly) {
    where.push("status <> 'void'");
  }
  if (createdBy !== null) {
    where.push('created_by = ?');
    binds.push(createdBy);
  }
  if (given(a.before)) {
    // The cursor is the last row's time and id, so documents changed in the same second are neither skipped nor repeated.
    const m = /^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z)\|(d_[a-z2-7]{20})$/.exec(str(a.before, 'before', 80));
    if (!m) {
      throw bad('before is not a cursor from this list.');
    }
    where.push('(updated_at < ? OR (updated_at = ? AND id < ?))');
    binds.push(m[1], m[1], m[2]);
  }
  const res = await env.DB.prepare(
    'SELECT * FROM docs WHERE ' + where.join(' AND ') + ' ORDER BY updated_at DESC, id DESC LIMIT ?'
  ).bind(...binds, limit + 1).all();
  const rows = res.results || [];
  let next = null;
  if (rows.length > limit) {
    rows.length = limit;
    const last = rows[rows.length - 1];
    next = last.updated_at + '|' + last.id;
  }
  return { docs: rows.map(pub), next };
};

OPS['doc.find'] = async (env, a) => {
  const row = await env.DB.prepare('SELECT * FROM docs WHERE number = ?').bind(tempNumber(a.number).number).first();
  if (!row) {
    throw notFound();
  }
  return { doc: pub(row) };
};

OPS['doc.emailed'] = async (env, a) => {
  const id = docId(a.id);
  const by = who(a.by);
  const at = nowIso();
  const res = await env.DB.prepare(
    `UPDATE docs SET status = CASE WHEN status = 'void' THEN status ELSE 'emailed' END, emailed_at = ?,
      emailed_count = emailed_count + 1, updated_by = ?, updated_at = ? WHERE id = ?`
  ).bind(at, by, at, id).run();
  if (changes(res) !== 1) {
    throw notFound();
  }
  await logEvent(env, 'doc.emailed', id, by);
  return { doc: pub(await getDoc(env, id)) };
};

OPS['doc.void'] = async (env, a) => {
  const id = docId(a.id);
  const by = who(a.by);
  const isVoid = (row) => row.status === 'void' && row.fb_state === 'void';
  const row = await getDoc(env, id);
  if (!row) {
    throw notFound();
  }
  if (isVoid(row)) {
    return { doc: pub(row) };   // already void: the same answer again
  }
  if ((await liveCount(env, id)) > 0) {
    throw hasPayments();
  }
  const res = await env.DB.prepare(
    `UPDATE docs SET status = 'void', fb_state = 'void', updated_by = ?, updated_at = ?
     WHERE id = ? AND fb_state = 'waiting' AND fb_checked = 0
       AND NOT EXISTS (SELECT 1 FROM pays WHERE pays.doc_id = docs.id AND pays.void = 0)`
  ).bind(by, nowIso(), id).run();
  if (changes(res) !== 1) {
    const again = await getDoc(env, id);
    if (again && isVoid(again)) {
      return { doc: pub(again) };   // another press voided it meanwhile: the same answer, and nothing logged
    }
    if ((await liveCount(env, id)) > 0) {
      throw hasPayments();
    }
    throw sentToBilling('document');
  }
  await logEvent(env, 'doc.void', id, by);
  return { doc: pub(await getDoc(env, id)) };
};

// ------------------------------------------------------------------ payments

OPS['pay.add'] = async (env, a) => {
  const docIdV = docId(a.doc_id);
  const amount = int(a.amount_cents, 'amount_cents', 1, MAX_CENTS);
  const paidOn = dateOnly(a.paid_on, 'paid_on');
  if (typeof a.method !== 'string' || !METHOD_RE.test(a.method)) {
    throw bad('method must be a short code of lower-case letters, digits and _.');
  }
  const method = a.method;
  const sealed = sealedText(a.sealed, 'sealed', MAX_SEALED);
  const by = int(a.created_by, 'created_by', 0, MAX_USER);
  // The website names the payment, so a press repeated after a lost answer is the same payment, recorded once.
  const id = given(a.id) ? payId(a.id) : newId('p_');
  const already = async () => {
    const had = given(a.id) ? await getPay(env, id) : null;
    if (had && had.doc_id !== docIdV) {
      throw new GateError(409, 'id_taken', 'That payment id belongs to another invoice.');
    }
    return had ? { pay: pub(had), doc: pub(await getDoc(env, docIdV)) } : null;
  };
  const had = await already();
  if (had) {
    return had;
  }
  const doc = await getDoc(env, docIdV);
  if (!doc) {
    throw notFound();
  }
  if (doc.kind !== 'invoice') {
    throw new GateError(409, 'not_invoice', 'Payments are recorded on invoices.');
  }
  if (doc.status === 'void') {
    throw voidInvoice();
  }
  if (Number(doc.paid_cents) + amount > Number(doc.total_cents)) {
    throw overBalance();
  }
  const at = nowIso();
  // One transaction: the insert checks the balance again, from the payments themselves, so two payments recorded at once
  // can never overpay; and the payment and its log line are kept together or not at all.
  const res = await env.DB.batch([
    env.DB.prepare(
      `INSERT OR IGNORE INTO pays (id, doc_id, amount_cents, paid_on, method, sealed, created_by, created_at, void, fb_state)
       SELECT ?, ?, ?, ?, ?, ?, ?, ?, 0, 'waiting' FROM docs
       WHERE id = ? AND kind = 'invoice' AND status <> 'void'
         AND (SELECT COALESCE(SUM(amount_cents), 0) FROM pays WHERE doc_id = ? AND void = 0) + ? <= total_cents`
    ).bind(id, docIdV, amount, paidOn, method, sealed, by, at, docIdV, docIdV, amount),
    recountPaid(env, docIdV),
    env.DB.prepare('UPDATE docs SET updated_by = ?, updated_at = ? WHERE id = ? AND EXISTS (SELECT 1 FROM pays WHERE id = ?)')
      .bind(by, at, docIdV, id),
    env.DB.prepare(
      `INSERT INTO events (at, op, ref, who) SELECT ?, 'pay.add', ?, ?
       WHERE EXISTS (SELECT 1 FROM pays WHERE id = ? AND created_at = ? AND created_by = ?)`
    ).bind(at, id, by, id, at, by),
  ]);
  if (changes(res[0]) !== 1) {
    const won = await already();   // the same id, recorded by a repeat of this press that got here first
    if (won) {
      return won;
    }
    const now = await getDoc(env, docIdV);
    throw now && now.status === 'void' ? voidInvoice() : overBalance();
  }
  return { pay: pub(await getPay(env, id)), doc: pub(await getDoc(env, docIdV)) };
};

OPS['pay.void'] = async (env, a) => {
  const id = payId(a.id);
  const by = who(a.by);
  const pay = await getPay(env, id);
  if (!pay) {
    throw notFound('payment');
  }
  if (Number(pay.void) === 1 && pay.fb_state === 'void') {
    return { pay: pub(pay), doc: pub(await getDoc(env, pay.doc_id)) };
  }
  // Only a payment that has never been in doubt: one that may be in the billing system is resolved by an administrator.
  const res = await env.DB.batch([
    env.DB.prepare(`UPDATE pays SET void = 1, fb_state = 'void' WHERE id = ? AND fb_state = 'waiting' AND fb_checked = 0`).bind(id),
    recountPaid(env, pay.doc_id),
    env.DB.prepare('UPDATE docs SET updated_by = ?, updated_at = ? WHERE id = ? AND EXISTS (SELECT 1 FROM pays WHERE id = ? AND void = 1)')
      .bind(by, nowIso(), pay.doc_id, id),
  ]);
  if (changes(res[0]) !== 1) {
    const again = await getPay(env, id);
    if (again && Number(again.void) === 1) {   // another press voided it meanwhile: the same answer, and nothing logged
      return { pay: pub(again), doc: pub(await getDoc(env, again.doc_id)) };
    }
    throw sentToBilling('payment');
  }
  await logEvent(env, 'pay.void', id, by);
  return { pay: pub(await getPay(env, id)), doc: pub(await getDoc(env, pay.doc_id)) };
};

// ------------------------------------------------------------------ the line to the billing system

OPS['fb.queue'] = async (env, a) => {
  const limit = int(a.limit, 'limit', 1, 20, 5);
  const docs = await env.DB.prepare(
    `SELECT * FROM docs WHERE fb_state = 'waiting' AND status <> 'void' ORDER BY created_at ASC, rowid ASC LIMIT ?`
  ).bind(limit).all();
  const out = [];
  const missing = [];
  for (const row of docs.results || []) {
    const body = await readBodySafe(env, row.body_key);
    if (body === READ_FAILED) {
      continue;   // it waits for the next run
    }
    if (body === null) {
      // Its file is gone. It moves to "check" for a person, so it never blocks the front of the line; guarded by its
      // version, so a save made meanwhile is not caught by it.
      missing.push(row.id);
      const moved = await env.DB.prepare(
        `UPDATE docs SET fb_state = 'check', fb_note = 'body missing', fb_checked = 1, fb_at = ?
         WHERE id = ? AND fb_state = 'waiting' AND version = ?`
      ).bind(nowIso(), row.id, Number(row.version)).run();
      if (changes(moved) === 1) {
        await logEvent(env, 'fb.missing_body', row.id, 0);
      }
      continue;
    }
    out.push({ doc: pub(row), body });
  }
  const pays = await env.DB.prepare(
    `SELECT p.*, d.fb_id AS doc_fb_id, d.number AS doc_number FROM pays p JOIN docs d ON d.id = p.doc_id
     WHERE p.fb_state = 'waiting' AND p.void = 0 AND d.fb_state = 'done'
     ORDER BY p.created_at ASC, p.rowid ASC LIMIT ?`
  ).bind(limit).all();
  return { docs: out, pays: (pays.results || []).map(pub), missing_body: missing };
};

OPS['fb.claim'] = async (env, a) => {
  const table = kindTable(a.kind);
  const id = anyId(table, a.id);
  const sql = table === 'docs'
    ? `UPDATE docs SET fb_state = 'sending', fb_tries = fb_tries + 1, fb_at = ? WHERE id = ? AND fb_state = 'waiting' AND status <> 'void'`
    : `UPDATE pays SET fb_state = 'sending', fb_tries = fb_tries + 1, fb_at = ? WHERE id = ? AND fb_state = 'waiting' AND void = 0
         AND EXISTS (SELECT 1 FROM docs WHERE docs.id = pays.doc_id AND docs.fb_state = 'done')`;
  const res = await env.DB.prepare(sql).bind(nowIso(), id).run();
  if (changes(res) !== 1) {
    return { claimed: false };
  }
  await logEvent(env, 'fb.claim', id, 0);
  // The body is read after the claim. From the claim on the document is closed to edits, so this is the version the
  // billing system gets; the catch-up sends this one, never one it read from the queue earlier.
  const row = await env.DB.prepare(`SELECT * FROM ${table} WHERE id = ?`).bind(id).first();
  const tries = Number(row.fb_tries);
  if (table === 'pays') {
    return { claimed: true, tries };
  }
  const body = await readBodySafe(env, row.body_key);
  if (body === READ_FAILED) {
    // Nothing was sent: the claim is undone, and the document stays editable.
    await env.DB.prepare(`UPDATE docs SET fb_state = 'waiting', fb_at = ? WHERE id = ? AND fb_state = 'sending' AND fb_tries = ?`)
      .bind(nowIso(), id, tries).run();
    return { claimed: false };
  }
  if (body === null) {
    const moved = await env.DB.prepare(
      `UPDATE docs SET fb_state = 'check', fb_note = 'body missing', fb_checked = 1, fb_at = ? WHERE id = ? AND fb_state = 'sending' AND fb_tries = ?`
    ).bind(nowIso(), id, tries).run();
    if (changes(moved) === 1) {
      await logEvent(env, 'fb.missing_body', id, 0);
    }
    return { claimed: false, missing_body: true };
  }
  return { claimed: true, tries, version: Number(row.version), body };
};

/** Moves one document or payment from one of the states in `from` to `to`. With `tries`, only the latest claim's holder can. */
async function moveState(env, table, id, from, to, set, op, by, tries) {
  const cols = ['fb_state = ?', 'fb_at = ?'];
  const binds = [to, nowIso()];
  for (const [col, value] of set) {
    cols.push(col + ' = ?');
    binds.push(value);
  }
  const token = tries === null ? '' : ' AND fb_tries = ?';
  const res = await env.DB.prepare(
    `UPDATE ${table} SET ${cols.join(', ')} WHERE id = ? AND fb_state IN (${from.map(() => '?').join(', ')})${token}`
  ).bind(...binds, id, ...from, ...(tries === null ? [] : [tries])).run();
  if (changes(res) !== 1) {
    const there = await env.DB.prepare(`SELECT 1 AS x FROM ${table} WHERE id = ?`).bind(id).first();
    throw there ? badState() : notFound(table === 'docs' ? 'document' : 'payment');
  }
  await logEvent(env, op, id, by);
  return { ok: true };
}

OPS['fb.done'] = async (env, a) => {
  const table = kindTable(a.kind);
  const id = anyId(table, a.id);
  if (!given(a.fb_id)) {
    throw bad('fb_id is required.');
  }
  const set = [['fb_id', shaped(a.fb_id, 'fb_id', FB_ID_RE)], ['fb_note', null]];
  const number = given(a.fb_number) ? shaped(a.fb_number, 'fb_number', FB_NUMBER_RE) : null;
  const client = given(a.fb_client_id) ? shaped(a.fb_client_id, 'fb_client_id', FB_ID_RE) : null;
  if (table === 'docs' && number !== null) {
    set.push(['fb_number', number]);
  }
  if (table === 'docs' && client !== null) {
    set.push(['fb_client_id', client]);
  }
  // Without the claim's number this is a person saying "I entered it by hand": only from "check", never over a run that
  // is sending.
  const tries = triesArg(a.tries);
  return moveState(env, table, id, tries === null ? ['check'] : ['sending', 'check'], 'done', set, 'fb.done', 0, tries);
};

OPS['fb.back'] = async (env, a) => {
  const table = kindTable(a.kind);
  const id = anyId(table, a.id);
  return moveState(env, table, id, ['sending'], 'waiting', [['fb_note', note(a.note)]], 'fb.back', 0, needTries(a.tries));
};

OPS['fb.check'] = async (env, a) => {
  const table = kindTable(a.kind);
  const id = anyId(table, a.id);
  return moveState(env, table, id, ['sending'], 'check', [['fb_note', note(a.note)], ['fb_checked', 1]], 'fb.check', 0, needTries(a.tries));
};

OPS['fb.retry'] = async (env, a) => {
  const table = kindTable(a.kind);
  const id = anyId(table, a.id);
  return moveState(env, table, id, ['check'], 'waiting', [], 'fb.retry', who(a.by), null);   // the note stays: what went wrong
};

/** A run that was cut off leaves its item "sending". After older_than_s it goes to "check": nobody knows if it arrived. */
OPS['fb.stuck'] = async (env, a) => {
  const older = int(a.older_than_s, 'older_than_s', 60, 86400 * 30, 900);
  const cutoff = new Date(Date.now() - older * 1000).toISOString().replace(/\.\d{3}Z$/, 'Z');
  const at = nowIso();
  // The note the catch-up kept (which customer it had found) is still needed: "interrupted" goes in front of it, once.
  const sweep = (table) => env.DB.prepare(
    `UPDATE ${table} SET fb_state = 'check', fb_checked = 1, fb_at = ?,
       fb_note = CASE WHEN COALESCE(fb_note, '') = '' THEN 'interrupted' WHEN fb_note LIKE 'interrupted%' THEN fb_note
         ELSE substr('interrupted; ' || fb_note, 1, ${MAX_NOTE}) END
     WHERE fb_state = 'sending' AND fb_at < ?`
  ).bind(at, cutoff);
  const res = await env.DB.batch([sweep('docs'), sweep('pays')]);
  const moved = changes(res[0]) + changes(res[1]);
  if (moved > 0) {
    await logEvent(env, 'fb.stuck', String(moved), 0);
  }
  return { moved };
};

OPS['fb.checklist'] = async (env, a) => {
  const limit = int(a.limit, 'limit', 1, 200, 100);
  const d = await env.DB.prepare(
    `SELECT * FROM docs WHERE fb_state = 'check' ORDER BY fb_at ASC, rowid ASC LIMIT ?`
  ).bind(limit).all();
  const p = await env.DB.prepare(
    `SELECT p.*, d.number AS doc_number FROM pays p JOIN docs d ON d.id = p.doc_id
     WHERE p.fb_state = 'check' ORDER BY p.fb_at ASC, p.rowid ASC LIMIT ?`
  ).bind(limit).all();
  // Numbers, states and notes are enough here: no sealed text.
  const without = (field) => (row) => {
    const o = pub(row);
    delete o[field];
    return o;
  };
  return { docs: (d.results || []).map(without('label')), pays: (p.results || []).map(without('sealed')) };
};

OPS['stats'] = async (env) => {
  const out = { docs: {}, pays: {}, oldest_waiting_at: null };
  for (const table of ['docs', 'pays']) {
    for (const s of ['waiting', 'sending', 'done', 'check', 'void']) {
      out[table][s] = 0;
    }
    const got = await env.DB.prepare(`SELECT fb_state AS s, COUNT(*) AS n FROM ${table} GROUP BY fb_state`).all();
    for (const r of got.results || []) {
      out[table][r.s] = Number(r.n);
    }
  }
  const o = await env.DB.prepare(
    `SELECT MIN(at) AS at FROM (
       SELECT MIN(created_at) AS at FROM docs WHERE fb_state = 'waiting' AND status <> 'void'
       UNION ALL SELECT MIN(created_at) AS at FROM pays WHERE fb_state = 'waiting' AND void = 0)`
  ).first();
  out.oldest_waiting_at = o && o.at ? o.at : null;
  // Void ones are left out: an estimate approved and then voided is never handed over, so it could never leave "waiting"
  // and the count would never come down.
  const c = await env.DB.prepare(
    `SELECT COALESCE(SUM(CASE WHEN kind = 'estimate' AND approved_at IS NOT NULL AND status <> 'void' THEN 1 ELSE 0 END), 0) AS approved,
            COALESCE(SUM(CASE WHEN fb_accept = 'waiting' AND status <> 'void' THEN 1 ELSE 0 END), 0) AS accept_waiting,
            COALESCE(SUM(CASE WHEN fb_accept = 'failed' AND status <> 'void' THEN 1 ELSE 0 END), 0) AS accept_failed
     FROM docs`
  ).first();
  out.approved = c ? Number(c.approved) || 0 : 0;
  out.accept_waiting = c ? Number(c.accept_waiting) || 0 : 0;
  out.accept_failed = c ? Number(c.accept_failed) || 0 : 0;
  return out;
};

// ------------------------------------------------------------------ the customer's side
// The website is the only caller here too: a customer's browser talks to the website's page, and the page to this Worker.

/** Gives a document its one page link, or answers the link it has. The token itself never comes here: its hash does. */
OPS['doc.view'] = async (env, a) => {
  const id = docId(a.id);
  const hash = viewHash(a.view_hash);
  const sealed = sealedText(a.view_sealed, 'view_sealed', MAX_VIEW_SEALED);
  const by = who(a.by);
  const viewable = (row) => {
    if (!row) {
      throw notFound();
    }
    if (row.kind !== 'estimate' && row.kind !== 'invoice') {
      throw new GateError(400, 'not_estimate', 'Only an estimate or an invoice has a page for the customer.');
    }
    if (row.status === 'void') {
      throw new GateError(409, 'void', row.kind === 'invoice' ? 'This invoice is void.' : 'This estimate is void.');
    }
    return row;
  };
  const withLink = (row) => ({ doc: Object.assign(pub(row), { view_sealed: row.view_sealed }) });
  const row = viewable(await getDoc(env, id));
  if (row.view_hash) {
    return withLink(row);   // a second email opens the same page; the token given now is dropped
  }
  // Only a document with no link takes this one, so of two emails sent at once both carry the link that landed first.
  let res;
  try {
    res = await env.DB.prepare(
      `UPDATE docs SET view_hash = ?, view_sealed = ?, view_at = ?
       WHERE id = ? AND view_hash IS NULL AND kind IN ('estimate', 'invoice') AND status <> 'void'`
    ).bind(hash, sealed, nowIso(), id).run();
  } catch (e) {
    if (isUnique(e)) {   // another document's link: the website's token was not new
      throw new GateError(409, 'view_taken', 'That link is already used by another document. Make a new one.');
    }
    throw e;
  }
  if (changes(res) === 1) {
    await logEvent(env, 'doc.view', id, by);
  }
  const now = viewable(await getDoc(env, id));
  if (!now.view_hash) {
    throw new GateError(409, 'changed', 'This document changed meanwhile. Try again.');   // its link was turned off meanwhile
  }
  return withLink(now);
};

/**
 * Turns a document's link off: a person's choice, or the website clearing one that has expired before the next email makes
 * a new one. Only the link goes; the counts, the approval and everything else stay. With view_at, only the link made at
 * that moment (an email may have made a new one since). With no link there: the same answer, cleared false.
 */
OPS['doc.unview'] = async (env, a) => {
  const id = docId(a.id);
  const by = who(a.by);
  const at = given(a.view_at) ? a.view_at : null;
  if (at !== null && (typeof at !== 'string' || !STAMP_RE.test(at))) {
    throw bad('view_at is not a time from this store.');
  }
  const res = await env.DB.prepare(
    `UPDATE docs SET view_hash = NULL, view_sealed = NULL, view_at = NULL
     WHERE id = ? AND view_hash IS NOT NULL` + (at === null ? '' : ' AND view_at = ?')
  ).bind(...(at === null ? [id] : [id, at])).run();
  const cleared = changes(res) === 1;
  const row = await getDoc(env, id);
  if (!row) {
    throw notFound();
  }
  if (!cleared && row.view_hash) {
    throw new GateError(409, 'changed', 'This document has another link now.');
  }
  if (cleared) {
    await logEvent(env, 'doc.unview', id, by);
  }
  return { doc: pub(row), cleared };
};

OPS['doc.by_view'] = async (env, a) => {
  const row = await byView(env, viewHash(a.view_hash));
  const body = await readBody(env, row.body_key);
  if (row.kind !== 'invoice') {
    return { doc: pub(row), body, pays: [] };   // estimates take no payments
  }
  // An invoice's live payments, oldest first: what its page lists, and what the website needs to know whether the billing
  // system has each one. Named one by one, so a column added later can never slip out: never the sealed details, who took
  // it, or the billing system's id and note.
  const pays = await env.DB.prepare(
    `SELECT id, amount_cents, paid_on, method, created_at, fb_state, fb_checked, fb_at FROM pays
     WHERE doc_id = ? AND void = 0 ORDER BY paid_on ASC, created_at ASC, id ASC`
  ).bind(row.id).all();
  const doc = pub(row);
  delete doc.updated_by;   // on an invoice, that is whoever took or voided its last payment
  return { doc, body, pays: pays.results || [] };
};

OPS['doc.seen'] = async (env, a) => {
  const hash = viewHash(a.view_hash);
  const level = oneOf(a.level, 'level', SEEN_LEVELS);
  const at = nowIso();
  // The column names come from SEEN_LEVELS (checked just above), never from the request's own text. One UPDATE, so two
  // pages counting at once each add one. updated_at is left alone: a customer reading does not reorder the list.
  const hit = await env.DB.prepare(
    `UPDATE docs SET ${level}_count = ${level}_count + 1, ${level}_last = ?, ${level}_first = COALESCE(${level}_first, ?)
     WHERE view_hash = ? AND kind IN ('estimate', 'invoice') AND status <> 'void'
     RETURNING id, ${level}_count AS n`
  ).bind(at, at, hash).first();
  if (!hit) {
    throw notFound();
  }
  // Only the first of each level is logged (the counts and times are on the row), so a forwarded link opened from many
  // addresses cannot run up the database's daily writes through the log.
  if (Number(hit.n) === 1) {
    await logEvent(env, 'doc.seen.' + level, hit.id, 0);
  }
  return { ok: true };
};

OPS['doc.approve'] = async (env, a) => {
  const hash = viewHash(a.view_hash);
  const version = int(a.version, 'version', 1, 1000000);
  const row = await byView(env, hash);
  if (row.kind !== 'estimate') {
    throw new GateError(400, 'not_estimate', 'Only an estimate is approved.');
  }
  if (row.approved_at) {
    return { doc: pub(row), again: true };   // a second press, or an old page: the first approval stands, unchanged
  }
  if (Number(row.version) !== version) {
    throw changedForCustomer();   // the customer approves only the version they were shown
  }
  // The whole condition is in the write: approved once, only the version shown, never a void one. updated_at is left
  // alone: the customer's press is not an edit.
  const res = await env.DB.prepare(
    `UPDATE docs SET approved_at = ?, approved_version = ?, fb_accept = 'waiting'
     WHERE id = ? AND approved_at IS NULL AND version = ? AND view_hash = ? AND kind = 'estimate' AND status <> 'void'`
  ).bind(nowIso(), version, row.id, version, hash).run();
  if (changes(res) !== 1) {
    const now = await byView(env, hash);   // voided meanwhile: not found
    if (now.approved_at) {
      return { doc: pub(now), again: true };   // the other press won; this one logs nothing
    }
    throw changedForCustomer();
  }
  await logEvent(env, 'doc.approve', row.id, 0);
  return { doc: pub(await getDoc(env, row.id)) };
};

// ------------------------------------------------------------------ marking approved estimates accepted over there

OPS['fb.accept_queue'] = async (env, a) => {
  const limit = int(a.limit, 'limit', 1, 25, 10);
  const pick = (rows, fields) => (rows || []).map((x) => Object.fromEntries(fields.map((f) => [f, x[f]])));
  if (oneOf(a.state, 'state', ['waiting', 'failed'], 'waiting') === 'failed') {
    // The ones the billing system would not take, newest first, for an administrator to settle or send again.
    const fields = ['id', 'number', 'fb_id', 'fb_number', 'fb_note', 'approved_at', 'fb_accept_at'];
    const f = await env.DB.prepare(
      `SELECT ${fields.join(', ')} FROM docs WHERE fb_accept = 'failed' AND status <> 'void'
       ORDER BY fb_accept_at DESC, rowid DESC LIMIT ?`
    ).bind(limit).all();
    return { items: pick(f.results, fields) };
  }
  // Only once the billing system holds the estimate (fb.done gave it an id): that one is marked accepted there.
  const fields = ['id', 'number', 'fb_id', 'approved_at'];
  const res = await env.DB.prepare(
    `SELECT ${fields.join(', ')} FROM docs
     WHERE fb_accept = 'waiting' AND fb_state = 'done' AND fb_id IS NOT NULL AND status <> 'void'
     ORDER BY approved_at ASC, rowid ASC LIMIT ?`
  ).bind(limit).all();
  return { items: pick(res.results, fields) };
};

OPS['fb.accepted'] = async (env, a) => {
  const id = docId(a.id);
  const result = oneOf(a.result, 'result', ['done', 'failed']);
  let code = null;
  if (given(a.note)) {
    if (typeof a.note !== 'string') {
      throw bad('note must be text.');
    }
    code = a.note.slice(0, MAX_NOTE);
    if (!NOTE_CODE_RE.test(code)) {
      throw bad('note takes a code only (letters, digits, spaces and _ . , : ; = ( ) # / -).');
    }
    code = blanked(code);
  }
  const cols = ['fb_accept = ?', 'fb_accept_at = ?'];
  const binds = [result, nowIso()];
  if (code !== null || result === 'done') {
    // "done" clears the note of an earlier try; "failed" without a note keeps the one it had.
    cols.push('fb_note = ?');
    binds.push(code);
  }
  // Only from "waiting": a second answer changes nothing. The approval itself is never touched: "failed" means the billing
  // system would not take it, and the business's own record stands.
  const res = await env.DB.prepare(`UPDATE docs SET ${cols.join(', ')} WHERE id = ? AND fb_accept = 'waiting'`).bind(...binds, id).run();
  if (changes(res) !== 1) {
    throw (await getDoc(env, id)) ? badState() : notFound();
  }
  await logEvent(env, 'fb.accepted', id, 0);
  return { doc: pub(await getDoc(env, id)) };
};

OPS['fb.accept_retry'] = async (env, a) => {
  const id = docId(a.id);
  const by = who(a.by);
  // Only from "failed", so two presses at once move it once. The note and the time stay: when and why it failed last.
  const res = await env.DB.prepare(`UPDATE docs SET fb_accept = 'waiting' WHERE id = ? AND fb_accept = 'failed' AND status <> 'void'`)
    .bind(id).run();
  if (changes(res) !== 1) {
    throw (await getDoc(env, id)) ? badState() : notFound();
  }
  await logEvent(env, 'fb.accept_retry', id, by);
  return { doc: pub(await getDoc(env, id)) };
};

// ------------------------------------------------------------------ the history: a sealed copy of the billing system's documents

/*
 * One row per estimate or invoice of the billing system. Readable: which kind, the billing system's ids, dates, status,
 * amounts, the codes of the business's own salespeople, and this store's bookkeeping. The label (what a list shows) and the
 * body (the whole document) arrive sealed by the website. A document's number is free text a person can type a name or a
 * phone number into, so it is not readable here either: number_key is a keyed hash of it, made by the website, and a number
 * is looked up by that.
 *
 * Only histOp() below opens env.HISTORY, and what it hands on is that database and nothing else: no operation here can reach
 * the desk's documents, and none of the desk's can reach these.
 */

const HIST_MAX_ITEMS = 40;                   // one request; the whole request is bounded by MAX_BODY_BYTES
const HIST_MAX_BODY = 262144;
const HIST_KEEP_PUTS = 5000;                 // log lines; each kind has its own, so puts never push out who opened what
const HIST_KEEP_OPENS = 20000;
const HIST_AHEAD_MS = 2 * 86400 * 1000;      // a billing system's clock may be another time zone's: two days is ample
const HIST_FIND_MAX = 10;
const HIST_KINDS = ['estimate', 'invoice'];
const HIST_STATUS = ['draft', 'created', 'sent', 'viewed', 'replied', 'accepted', 'declined', 'invoiced', 'paid', 'partial', 'autopaid',
  'retry', 'failed', 'disputed', 'outstanding', 'overdue', 'other'];
const HIST_SOURCE = ['copy', 'row', 'ledger', 'walk', 'id', 'hook', 'http'];
// How good a version is: a summary; the website's own row; what a change sent, its answer without lines; the billing
// system's own whole document.
const HIST_GRADES = [0, 10, 25, 30];
const HIST_STAMP_RE = /^[1-9]\d{3}-\d{2}-\d{2} ([01]\d|2[0-3]):[0-5]\d:[0-5]\d$/;   // one width, so text order is time order
const HIST_CODES_RE = /^[A-Z0-9]{1,8}(,[A-Z0-9]{1,8}){0,2}$/;
const HIST_KEY_RE = /^[0-9a-f]{32}$/;        // number_key
const HIST_KID_RE = /^[0-9a-f]{8}$/;         // which sealing key: a name for it that says nothing about it

function histRealDay(day) {
  const d = new Date(day + 'T00:00:00Z');
  return !Number.isNaN(d.getTime()) && d.toISOString().slice(0, 10) === day;
}
function histDay(v, name) {
  if (v === null) {
    return null;
  }
  if (typeof v !== 'string' || !DATE_RE.test(v) || !histRealDay(v)) {
    throw bad(name + ' is not a day.');
  }
  return v;
}
/** A stamp of the future is refused: the latest one wins, so it would keep every true version out for good. */
function histStamp(v, name) {
  const latest = new Date(Date.now() + HIST_AHEAD_MS).toISOString().slice(0, 19).replace('T', ' ');
  if (v !== '' && (typeof v !== 'string' || !HIST_STAMP_RE.test(v) || !histRealDay(v.slice(0, 10)) || v > latest)) {
    throw bad(name + ' is not a time.');
  }
  return v;
}
function histText(re, empty = false) {
  return (v, name) => {
    if (typeof v !== 'string' || !((empty && v === '') || re.test(v))) {
      throw bad(name + ' is not right.');
    }
    return v;
  };
}
function histId(v, name) {
  return histText(FB_ID_RE)(v === '0' ? null : v, name);
}

/** Every column a document carries, and the only thing that column takes. All of them, every time; only the days may be null. */
const HIST_TAKES = {
  kind: (v, n) => oneOf(v, n, HIST_KINDS),
  fb_id: histId,
  fb_client_id: histText(FB_ID_RE, true),
  estimate_fb_id: histText(FB_ID_RE, true),
  number_key: histText(HIST_KEY_RE, true),
  issued: histDay,
  due: histDay,
  paid_on: histDay,
  status: (v, n) => (v === '' ? '' : oneOf(v, n, HIST_STATUS)),
  vis_state: (v, n) => int(v, n, 0, 2),
  total_cents: (v, n) => int(v, n, -MAX_CENTS, MAX_CENTS),
  paid_cents: (v, n) => int(v, n, -MAX_CENTS, MAX_CENTS),
  outstanding_cents: (v, n) => int(v, n, -MAX_CENTS, MAX_CENTS),
  codes: histText(HIST_CODES_RE, true),
  has_lines: (v, n) => int(v, n, 0, 1),
  source: (v, n) => oneOf(v, n, HIST_SOURCE),
  grade: (v, n) => {
    const g = int(v, n, 0, 30);
    if (!HIST_GRADES.includes(g)) {
      throw bad(n + ' is not one of the grades.');
    }
    return g;
  },
  fb_updated: histStamp,
  body_hash: histText(VIEW_HASH_RE),
  kid: histText(HIST_KID_RE),
  label: (v, n) => sealedText(v, n, MAX_SEALED),
  body: (v, n) => sealedText(v, n, HIST_MAX_BODY),
};
const HIST_COLS = Object.keys(HIST_TAKES);

const HIST_SCHEMA = [
  `CREATE TABLE IF NOT EXISTS hist (
    id TEXT PRIMARY KEY, kind TEXT NOT NULL, fb_id TEXT NOT NULL, fb_client_id TEXT NOT NULL DEFAULT '',
    estimate_fb_id TEXT NOT NULL DEFAULT '', number_key TEXT NOT NULL DEFAULT '', issued TEXT, due TEXT, paid_on TEXT,
    status TEXT NOT NULL DEFAULT '', vis_state INTEGER NOT NULL DEFAULT 0, total_cents INTEGER NOT NULL,
    paid_cents INTEGER NOT NULL, outstanding_cents INTEGER NOT NULL, codes TEXT NOT NULL DEFAULT '',
    has_lines INTEGER NOT NULL DEFAULT 0, source TEXT NOT NULL, grade INTEGER NOT NULL,
    fb_updated TEXT NOT NULL DEFAULT '', body_hash TEXT NOT NULL, kid TEXT NOT NULL,
    version INTEGER NOT NULL DEFAULT 1, seq INTEGER NOT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
    label TEXT NOT NULL, body TEXT NOT NULL)`,
  'CREATE UNIQUE INDEX IF NOT EXISTS hist_fb ON hist (kind, fb_id)',
  'CREATE INDEX IF NOT EXISTS hist_number ON hist (kind, number_key)',
  'CREATE INDEX IF NOT EXISTS hist_client ON hist (fb_client_id, issued)',
  'CREATE INDEX IF NOT EXISTS hist_seq ON hist (seq, id)',
  "CREATE INDEX IF NOT EXISTS hist_owing ON hist (outstanding_cents) WHERE kind = 'invoice' AND outstanding_cents > 0 AND vis_state <> 1",
  'CREATE TABLE IF NOT EXISTS hist_meta (k TEXT PRIMARY KEY, v)',
  'CREATE TABLE IF NOT EXISTS hist_log (id INTEGER PRIMARY KEY AUTOINCREMENT, at TEXT, op TEXT, n INTEGER, ref TEXT, who INTEGER)',
  'CREATE INDEX IF NOT EXISTS hist_log_op ON hist_log (op)',
];
/** Everything but the body, which only hist.get reads. Named one by one: a new column never slips into an answer. */
const HIST_ROW = `id, kind, fb_id, fb_client_id, estimate_fb_id, issued, due, paid_on, status, vis_state, total_cents, paid_cents,
  outstanding_cents, codes, has_lines, source, grade, fb_updated, body_hash, kid, version, seq, created_at, updated_at, label`;

/**
 * Which version wins: the one that comes (excluded) over the one that is there (hist). It stands inside the write, so of two
 * requests racing on one document the right one is always left, in whatever order they came:
 *   1. a whole document (25, 30) over a summary (0, 10), whatever their stamps;
 *   2. between whole ones the later stamp of the billing system; at one stamp the higher grade; at one grade another text;
 *   3. between summaries the higher grade; at one grade another text.
 * The website works by the same rule (ZEST_History_Row::wins()), and gateway/contract-vectors.json holds both to it.
 */
const HIST_WINS = `(excluded.grade >= 25 AND hist.grade < 25)
  OR (excluded.grade >= 25 AND hist.grade >= 25 AND (excluded.fb_updated > hist.fb_updated
    OR (excluded.fb_updated = hist.fb_updated AND (excluded.grade > hist.grade
      OR (excluded.grade = hist.grade AND excluded.body_hash <> hist.body_hash)))))
  OR (excluded.grade < 25 AND hist.grade < 25 AND (excluded.grade > hist.grade
    OR (excluded.grade = hist.grade AND excluded.body_hash <> hist.body_hash)))`;
const HIST_UPSERT = `INSERT INTO hist (id, ${HIST_COLS.join(', ')}, version, seq, created_at, updated_at)
  VALUES (?, ${HIST_COLS.map(() => '?').join(', ')}, 1, (SELECT v FROM hist_meta WHERE k = 'seq'), ?, ?)
  ON CONFLICT (kind, fb_id) DO UPDATE SET ${HIST_COLS.filter((c) => c !== 'kind' && c !== 'fb_id').map((c) => c + ' = excluded.' + c).join(', ')},
    version = hist.version + 1, seq = excluded.seq, updated_at = excluded.updated_at
  WHERE ${HIST_WINS}`;
/** The change number goes up by one with every put, and always stands above every row's, even if its own row was lost. */
const HIST_SEQ_UP = `INSERT INTO hist_meta (k, v) SELECT 'seq', COALESCE(MAX(seq), 0) + 1 FROM hist WHERE 1
  ON CONFLICT (k) DO UPDATE SET v = MAX(hist_meta.v + 1, excluded.v)`;
const HIST_META = "SELECT k, v FROM hist_meta WHERE k IN ('epoch', 'seq')";
const HIST_PUT_LOG = `INSERT INTO hist_log (at, op, n, ref, who)
  SELECT ?, 'hist.put', n, CASE WHEN n = 1 THEN one ELSE '' END, 0
  FROM (SELECT COUNT(*) AS n, MIN(id) AS one FROM hist WHERE seq = (SELECT v FROM hist_meta WHERE k = 'seq')) WHERE n > 0`;
/** The newest `keep` lines of one kind stay. `op` is one of the two names below, never a request's text. */
const histTrim = (op, keep) => `DELETE FROM hist_log WHERE op = '${op}'
  AND id <= (SELECT id FROM hist_log WHERE op = '${op}' ORDER BY id DESC LIMIT 1 OFFSET ${keep})`;

let histReady = false;    // true once this running copy has made sure of the tables; false again after any failure

/**
 * The history's database, its tables made: the one place that opens the binding. Refused when it is not bound, when it is not a
 * database, and when it is the desk's own by mistake (the door's nonces are in it): no table is ever made there.
 */
async function histDb(env) {
  const db = env.HISTORY;
  if (!db || typeof db.prepare !== 'function' || typeof db.batch !== 'function') {
    throw new GateError(503, 'history_not_configured', 'The history has no database here.');
  }
  if (!histReady) {
    if (await db.prepare("SELECT 1 AS x FROM sqlite_master WHERE type = 'table' AND name = 'nonces'").first()) {
      throw new GateError(503, 'history_not_configured', 'The history needs a database of its own.');
    }
    // One transaction, and every line of it may run again: two copies at once, or an answer lost, leave the same tables, the
    // same epoch and the same change number.
    await db.batch([
      ...HIST_SCHEMA.map((sql) => db.prepare(sql)),
      db.prepare("INSERT OR IGNORE INTO hist_meta (k, v) VALUES ('epoch', ?)").bind(newId('')),
      db.prepare("INSERT OR IGNORE INTO hist_meta (k, v) SELECT 'seq', COALESCE(MAX(seq), 0) FROM hist"),
    ]);
    histReady = true;
  }
  return db;
}
/** An operation gets the history's database and its arguments, never env. */
function histOp(fn) {
  return async (env, a) => {
    try {
      return await fn(await histDb(env), a);
    } catch (e) {
      if (!(e instanceof GateError)) {
        histReady = false;   // the database may have been put back or replaced: the next request makes sure of its tables
      }
      throw e;
    }
  };
}
/** epoch: which database this is (made once, with its tables). seq: how far it has got. Never an answer without both. */
function histMeta(res) {
  const m = Object.fromEntries((res.results || []).map((x) => [x.k, x.v]));
  if (typeof m.epoch !== 'string' || m.epoch === '' || !Number.isInteger(m.seq)) {
    throw new Error('hist_meta');
  }
  return { epoch: m.epoch, seq: m.seq };
}
/** A document as the table takes it ({ row }), or { why } naming the first column that is missing or wrong, never its value. */
function histItem(x) {
  if (!x || typeof x !== 'object' || Array.isArray(x)) {
    return { why: 'item' };
  }
  const row = {};
  for (const col of HIST_COLS) {
    try {
      row[col] = HIST_TAKES[col](x[col], col);
    } catch (e) {
      if (e instanceof GateError) {
        return { why: col };
      }
      throw e;
    }
  }
  // A document the billing system did not stamp is never kept as a whole one: nothing could ever tell a later one from it.
  return row.grade >= 25 && row.fb_updated === '' ? { why: 'fb_updated' } : { row };
}
/** The rows these documents name, as they are now. */
function histNamed(db, items) {
  const where = [], binds = [];
  for (const kind of HIST_KINDS) {
    const ids = items.filter((x) => x.kind === kind).map((x) => x.fb_id);
    if (ids.length) {
      where.push(`(kind = '${kind}' AND fb_id IN (${ids.map(() => '?').join(', ')}))`);
      binds.push(...ids);
    }
  }
  return db.prepare(`SELECT id, kind, fb_id, grade, fb_updated, body_hash, version FROM hist WHERE ${where.join(' OR ')}`).bind(...binds);
}

/**
 * { items: 1 to 40 documents } -> { epoch, seq, results: [ { i, r, id, grade, fb_updated } or { i, r: 'bad', why } ] }, r: new,
 * changed, same, older (the store has a better version: its grade and stamp are answered) or bad. One transaction; what became of
 * each document is read from the rows before and after, inside it. One bad document never holds up the others.
 */
OPS['hist.put'] = histOp(async (db, a) => {
  if (!Array.isArray(a.items) || a.items.length < 1 || a.items.length > HIST_MAX_ITEMS) {
    throw bad('items must be a list of 1 to ' + HIST_MAX_ITEMS + ' documents.');
  }
  const key = (x) => x.kind + ' ' + x.fb_id;
  const named = new Set();
  const read = a.items.map((x) => {
    const y = histItem(x);
    if (y.row && named.has(key(y.row))) {
      return { why: 'twice' };
    }
    if (y.row) {
      named.add(key(y.row));
    }
    return y;
  });
  const good = read.filter((y) => y.row).map((y) => y.row);
  if (!good.length) {   // nothing to write: only where the store stands
    return { ...histMeta(await db.prepare(HIST_META).all()), results: read.map((y, i) => ({ i, r: 'bad', why: y.why })) };
  }
  const at = nowIso();
  const res = await db.batch([
    db.prepare(HIST_SEQ_UP),
    histNamed(db, good),
    ...good.map((x) => db.prepare(HIST_UPSERT).bind(newId('h_'), ...HIST_COLS.map((c) => x[c]), at, at)),
    histNamed(db, good),
    db.prepare(HIST_META),
    db.prepare(HIST_PUT_LOG).bind(at),
    db.prepare(histTrim('hist.put', HIST_KEEP_PUTS)),
  ]);
  const was = new Map((res[1].results || []).map((x) => [key(x), x]));
  const now = new Map((res[2 + good.length].results || []).map((x) => [key(x), x]));
  const results = read.map((y, i) => {
    if (!y.row) {
      return { i, r: 'bad', why: y.why };
    }
    const x = y.row, had = was.get(key(x)), left = now.get(key(x));
    if (!left) {
      throw new Error('hist_row');   // cannot be: this very transaction wrote it or found it there
    }
    let r = 'older';
    if (!had) {
      r = 'new';
    } else if (left.version !== had.version) {
      r = 'changed';
    } else if (left.grade === x.grade && left.body_hash === x.body_hash && (x.grade < 25 || left.fb_updated === x.fb_updated)) {
      r = 'same';
    }
    return { i, r, id: left.id, grade: left.grade, fb_updated: left.fb_updated };
  });
  return { ...histMeta(res[3 + good.length]), results };
});

/** { kind, fb_id, who } -> { row, body }. The opening is logged in the same transaction: not logged, not answered. */
OPS['hist.get'] = histOp(async (db, a) => {
  const kind = oneOf(a.kind, 'kind', HIST_KINDS);
  const id = histId(a.fb_id, 'fb_id');
  const by = who(a.who);
  const res = await db.batch([
    db.prepare(`SELECT ${HIST_ROW}, body FROM hist WHERE kind = ? AND fb_id = ?`).bind(kind, id),
    db.prepare("INSERT INTO hist_log (at, op, n, ref, who) SELECT ?, 'hist.get', 1, id, ? FROM hist WHERE kind = ? AND fb_id = ?").bind(nowIso(), by, kind, id),
    db.prepare(histTrim('hist.get', HIST_KEEP_OPENS)),
  ]);
  const found = (res[0].results || [])[0];
  if (!found) {
    throw notFound();
  }
  const { body, ...row } = found;
  return { row, body };
});

/** { kind, number_key } -> { rows }: a billing system may use one number twice. The newest first (no day: last), no bodies. */
OPS['hist.find'] = histOp(async (db, a) => {
  const kind = oneOf(a.kind, 'kind', HIST_KINDS);
  const number = histText(HIST_KEY_RE)(a.number_key, 'number_key');
  const res = await db.prepare(`SELECT ${HIST_ROW} FROM hist WHERE kind = ? AND number_key = ? ORDER BY issued DESC, seq DESC, id LIMIT ${HIST_FIND_MAX}`)
    .bind(kind, number).all();
  return { rows: res.results || [] };
});

/** Counts for the website's panel: by kind, grade and lines, and how many are sealed with which key. */
OPS['hist.stats'] = histOp(async (db) => {
  const res = await db.batch([
    db.prepare('SELECT kind, grade, has_lines, kid, COUNT(*) AS n FROM hist GROUP BY kind, grade, has_lines, kid ORDER BY kind, grade DESC, has_lines DESC, kid'),
    db.prepare(HIST_META),
  ]);
  const by = new Map(), kids = new Map();
  let rows = 0;
  for (const x of res[0].results || []) {
    const k = [x.kind, x.grade, x.has_lines].join(' ');
    by.set(k, { kind: x.kind, grade: x.grade, has_lines: x.has_lines, n: (by.get(k) || { n: 0 }).n + x.n });
    kids.set(x.kid, (kids.get(x.kid) || 0) + x.n);
    rows += x.n;
  }
  return { ...histMeta(res[1]), rows, by: [...by.values()], kids: [...kids].map(([kid, n]) => ({ kid, n })) };
});
