/**
 * The real zdz-docs-gate.js on this computer, for trying the website's side without a Cloudflare account. It listens on
 * 127.0.0.1 only, keeps everything in memory and forgets it when it stops. Never for real documents.
 *
 *   node gateway/docs-gate/serve-local.mjs [port] [secret]
 *
 * Prints "READY <port>" once it listens, and the secret when it made one itself. The website accepts https addresses only, so
 * reach it through a test's own transport or a local https proxy. GET /__state answers counts of what is stored.
 */
import http from 'node:http';
import { randomBytes } from 'node:crypto';
import worker from './zdz-docs-gate.js';
import { FakeBucket, FakeD1 } from './fake-cloudflare.mjs';

const port = Number(process.argv[2] || 0);
const secret = process.argv[3] || randomBytes(32).toString('hex');
const env = { DB: new FakeD1(), DOCS: new FakeBucket(), HISTORY: new FakeD1(), GATE_SECRET: secret };

function state() {
  const count = (db, t) => (db.rows("SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?", t).length ? db.rows(`SELECT COUNT(*) AS n FROM ${t}`)[0].n : 0);
  return { docs: count(env.DB, 'docs'), pays: count(env.DB, 'pays'), files: env.DOCS.files.size, history: count(env.HISTORY, 'hist') };
}

const server = http.createServer(async (req, res) => {
  const chunks = [];
  for await (const c of req) { chunks.push(c); }
  if (req.method === 'GET' && req.url === '/__state') {
    res.writeHead(200, { 'content-type': 'application/json' });
    res.end(JSON.stringify(state()));
    return;
  }
  const headers = new Headers();
  for (const [name, value] of Object.entries(req.headers)) {
    if (typeof value === 'string') { headers.set(name, value); }
  }
  const init = { method: req.method, headers };
  if (req.method !== 'GET' && req.method !== 'HEAD') { init.body = Buffer.concat(chunks); }
  const answer = await worker.fetch(new Request('https://docs-gate.example.workers.dev' + req.url, init), env, {});
  res.writeHead(answer.status, Object.fromEntries(answer.headers));
  res.end(Buffer.from(await answer.arrayBuffer()));
});

server.listen(port, '127.0.0.1', () => {
  if (!process.argv[3]) { console.log('secret ' + secret); }
  console.log('READY ' + server.address().port);
});
