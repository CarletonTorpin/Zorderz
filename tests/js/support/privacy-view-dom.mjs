/*
 * A small page for the tests of the Privacy View scripts: elements that hold text, classes, attributes and listeners; a
 * clock the test moves; and a server the test answers for. The scripts it runs are the shipped files themselves, never a
 * copy. Node only, no packages.
 */
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..', '..');
export const read = (rel) => fs.readFileSync(path.join(ROOT, rel), 'utf8');

/** One element. Anything a script would write as HTML fails the test: these scripts write text only. */
export class El {
  constructor(tag) {
    this.tagName = String(tag).toUpperCase();
    this.children = [];
    this.attrs = {};
    this.on = {};
    this.own = '';
    this.names = new Set();
    this.hidden = false;
    this.value = '';
    const names = this.names;
    this.classList = {
      add: (...c) => c.forEach((x) => names.add(x)),
      remove: (...c) => c.forEach((x) => names.delete(x)),
      contains: (c) => names.has(c),
      toggle: (c, on) => { const want = on === undefined ? !names.has(c) : !!on; if (want) { names.add(c); } else { names.delete(c); } return want; },
    };
  }
  get className() { return [...this.names].join(' '); }
  set className(v) { this.names.clear(); String(v).split(/\s+/).filter(Boolean).forEach((c) => this.names.add(c)); }
  get textContent() { return this.own + this.children.map((c) => c.textContent).join(''); }
  set textContent(v) { this.children = []; this.own = String(v); }
  get innerHTML() { return this.textContent; }
  set innerHTML(v) { throw new Error('written as HTML: ' + v); }
  insertAdjacentHTML(where, v) { throw new Error('written as HTML: ' + v); }
  appendChild(c) { this.children.push(c); c.parentNode = this; return c; }
  setAttribute(k, v) { this.attrs[k] = String(v); }
  getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; }
  addEventListener(type, fn) { (this.on[type] = this.on[type] || []).push(fn); }
  focus() { this.focused = true; }
  fire(type, more = {}) {
    const e = Object.assign({ prevented: false, preventDefault() { this.prevented = true; } }, more);
    (this.on[type] || []).forEach((fn) => fn(e));
    return e;
  }
  /** Every element below this one that carries the class (or is of the tag, for a bare word in lower case). */
  all(q) {
    const hit = (e) => (q[0] === '.' ? e.names.has(q.slice(1)) : e.tagName === q.toUpperCase());
    return this.children.flatMap((c) => (hit(c) ? [c] : []).concat(c.all(q)));
  }
  one(q) { return this.all(q)[0] || null; }
}

/** A clock that moves only when the test says so; the timers a script sets run in their order. */
export function clock(start) {
  const c = { now: start, list: [], seq: 0 };
  c.set = (fn, ms) => { c.list.push({ id: ++c.seq, at: c.now + Math.max(0, Number(ms) || 0), fn }); return c.seq; };
  c.clear = (id) => { c.list = c.list.filter((t) => t.id !== id); };
  c.run = async (ms) => {
    const end = c.now + ms;
    for (;;) {
      const next = c.list.filter((t) => t.at <= end).sort((a, b) => a.at - b.at || a.id - b.id)[0];
      if (!next) { break; }
      c.now = Math.max(c.now, next.at);
      c.clear(next.id);
      next.fn();
      await settle();
    }
    c.now = end;
    await settle();
  };
  /** How long until the next timer, or null. */
  c.next = () => (c.list.length ? Math.min(...c.list.map((t) => t.at)) - c.now : null);
  c.Date = class extends Date {
    constructor(...a) { if (a.length) { super(...a); } else { super(c.now); } }
    static now() { return c.now; }
  };
  return c;
}

/** Let every answered request run on to its end. */
export async function settle() {
  for (let i = 0; i < 12; i++) { await Promise.resolve(); }
}

/**
 * A page with one shipped script in it.
 *
 * @param {string} file    the script, from the repository's root
 * @param {object} globals what the page gives it (zdzData, its words, ZDZ)
 * @param {object} opt     { search, ready, start }
 */
export function page(file, globals = {}, opt = {}) {
  const c = clock(opt.start || Date.parse('2026-05-04T15:00:00Z'));
  const asked = [];
  const listeners = {};
  const replaced = [];
  const href = 'https://app.example.com/' + (opt.search || '');
  const ctx = {
    console, URL, URLSearchParams, AbortController, Promise, JSON, Math, Number, String, Object, Array, parseInt, RegExp, Error,
    Date: c.Date,
    setTimeout: c.set,
    clearTimeout: c.clear,
    location: { href, search: opt.search || '' },
    history: { state: { kept: 1 }, replaceState: (state, t, url) => replaced.push({ state, url }) },
    addEventListener: (type, fn) => { (listeners[type] = listeners[type] || []).push(fn); },
    document: { readyState: opt.ready || 'complete', createElement: (t) => new El(t) },
    /* a request waits here until the test answers it */
    fetch: (url, o) => new Promise((resolve, reject) => {
      const r = { url, o, fields: Object.fromEntries(new URLSearchParams(o.body || '')) };
      r.reply = async (text, status = 200) => { resolve({ ok: status < 400, status, text: () => Promise.resolve(typeof text === 'string' ? text : JSON.stringify(text)) }); await settle(); };
      r.fail = async (e) => { reject(e || new TypeError('no network')); await settle(); };
      if (o.signal) { o.signal.addEventListener('abort', () => reject(new Error('aborted'))); }
      asked.push(r);
    }),
  };
  Object.assign(ctx, globals);
  ctx.window = ctx;
  vm.createContext(ctx);
  vm.runInContext(read(file), ctx, { filename: file });
  return { ctx, clock: c, asked, replaced, load: () => (listeners.load || []).forEach((fn) => fn()), last: () => asked[asked.length - 1] };
}
