/**
 * The real zdz-media-gate.js on this computer, for trying the website's side, or the mirror, without a Cloudflare account. It
 * listens on 127.0.0.1 only, makes its own secrets, keeps everything in memory and forgets it when it stops.
 *
 *   node gateway/media-gate/serve-local.mjs [--port 8788] [--origin https://app.example.com] [--samples]
 *
 * Prints one line of JSON once it listens: the port, the secrets it made, and with --samples the files of random bytes it
 * stored (their key, length and SHA-256), sent up in parts as a page sends them. The mirror's tests start it this way.
 */
import http from 'node:http';
import { createHash, randomBytes } from 'node:crypto';
import { Readable } from 'node:stream';
import { parseArgs } from 'node:util';
import worker, { sealToken } from './zdz-media-gate.js';
import { FakeBucket } from './fake-bucket.mjs';

const { values: options } = parseArgs({ options: {
  port: { type: 'string', default: '0' }, origin: { type: 'string', default: 'https://app.example.com' }, samples: { type: 'boolean', default: false } } });
const secret = () => randomBytes(32).toString('hex');
const env = { MEDIA: new FakeBucket(), GATE_SECRET: secret(), MIRROR_SECRET: secret(), MEDIA_KEK: secret(), ALLOW_ORIGINS: options.origin };
const ask = (path, init) => worker.fetch(new Request('https://media-gate.example.workers.dev' + path, init), env, {});
const post = async (path, body) => (await ask(path, { method: 'POST', body: JSON.stringify(body) })).json();

async function store(data) {
  const k = 'v1/2026/01/' + randomBytes(16).toString('hex') + '.mov';
  const t = await sealToken(env.GATE_SECRET, 'up', { k, n: data.length, ct: 'video/quicktime', u: 1, x: Math.floor(Date.now() / 1000) + 600 });
  const { st, part, parts } = await post('/up/begin', { t });
  const done = [];
  for (let n = 1; n <= parts; n++) {
    const piece = data.subarray((n - 1) * part, n * part);
    const { etag } = await (await ask('/up/part?n=' + n, { method: 'PUT', body: piece, headers: { 'X-Zdz-State': st } })).json();
    done.push({ n, etag });
  }
  const { ok } = await post('/up/finish', { st, parts: done });
  return { k, n: data.length, sha256: createHash('sha256').update(data).digest('hex'), ok };
}

const server = http.createServer(async (req, res) => {
  const headers = new Headers();
  for (const [name, value] of Object.entries(req.headers)) {
    if (typeof value === 'string') { headers.set(name, value); }
  }
  const init = { method: req.method, headers };
  if (req.method !== 'GET' && req.method !== 'HEAD') {
    const chunks = [];
    for await (const c of req) { chunks.push(c); }
    init.body = Buffer.concat(chunks);
  }
  const answer = await ask(req.url, init);
  res.writeHead(answer.status, Object.fromEntries(answer.headers));
  if (answer.body) {
    Readable.fromWeb(answer.body).on('error', () => res.destroy()).pipe(res);
  } else {
    res.end();
  }
});

const samples = [];
for (const size of options.samples ? [1, 65536, 65537, 200000, 8 * 1024 * 1024 + 1] : []) {
  samples.push(await store(randomBytes(size)));
}
server.listen(Number(options.port), '127.0.0.1', () => {
  const { GATE_SECRET, MIRROR_SECRET, MEDIA_KEK } = env;
  console.log(JSON.stringify({ port: server.address().port, GATE_SECRET, MIRROR_SECRET, MEDIA_KEK, samples }));
});
