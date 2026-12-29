/**
 * A page small enough to read, for the Jobs page tests: elements as real trees, the selectors the Jobs scripts use,
 * events that bubble, a clock the test moves, and a server that answers from a table and remembers what it was asked.
 */
import vm from 'node:vm';
import { readFileSync } from 'node:fs';

const ROOT = new URL('../../../', import.meta.url).pathname;
const VOID = new Set(['img', 'input', 'br']);
const unesc = (s) => s.replace(/&hellip;/g, '\u2026').replace(/&middot;/g, '\u00b7').replace(/&times;/g, '\u00d7').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&#39;/g, "'").replace(/&amp;/g, '&');

class Text { constructor(t) { this.textContent = t; this.parentNode = null; } }

export class El {
  constructor(doc, tag) { this.doc = doc; this.tagName = tag.toUpperCase(); this.attrs = {}; this.childNodes = []; this.parentNode = null; this.on = {}; this.style = {}; }
  get children() { return this.childNodes.filter((n) => n instanceof El); }
  get firstChild() { return this.childNodes[0] || null; }
  get nextElementSibling() { const all = this.parentNode ? this.parentNode.children : []; return all[all.indexOf(this) + 1] || null; }
  get className() { return this.attrs.class || ''; }
  set className(v) { this.attrs.class = v; }
  get id() { return this.attrs.id || ''; }
  set id(v) { this.attrs.id = String(v); }
  get value() { return this.attrs.value || ''; }
  set value(v) { this.attrs.value = v; }
  get hidden() { return 'hidden' in this.attrs; }
  set hidden(v) { if (v) { this.attrs.hidden = ''; } else { delete this.attrs.hidden; } }
  get disabled() { return 'disabled' in this.attrs; }
  set disabled(v) { if (v) { this.attrs.disabled = ''; } else { delete this.attrs.disabled; } }
  get dataset() { return new Proxy(this, { get: (e, k) => e.attrs['data-' + k.replace(/[A-Z]/g, (c) => '-' + c.toLowerCase())], set: (e, k, v) => { e.attrs['data-' + k.replace(/[A-Z]/g, (c) => '-' + c.toLowerCase())] = String(v); return true; } }); }
  get classList() {
    const e = this;
    const all = () => e.className.split(/\s+/).filter(Boolean);
    const put = (l) => { e.className = [...new Set(l)].join(' '); };
    return { contains: (c) => all().includes(c), add: (c) => put([...all(), c]), remove: (c) => put(all().filter((x) => x !== c)), toggle: (c, on) => put(on ? [...all(), c] : all().filter((x) => x !== c)) };
  }
  getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; }
  hasAttribute(k) { return k in this.attrs; }
  setAttribute(k, v) { this.attrs[k] = String(v); }
  removeAttribute(k) { delete this.attrs[k]; }
  get textContent() { return this.childNodes.map((n) => n.textContent).join(''); }
  set textContent(t) { this.childNodes.forEach((n) => { n.parentNode = null; }); this.childNodes = []; if (String(t) !== '') { this.appendChild(new Text(String(t))); } }
  appendChild(n) { if (n.parentNode) { n.parentNode.removeChild(n); } this.childNodes.push(n); n.parentNode = this; return n; }
  removeChild(n) { this.childNodes.splice(this.childNodes.indexOf(n), 1); n.parentNode = null; return n; }
  replaceChild(n, old) { this.childNodes[this.childNodes.indexOf(old)] = n; n.parentNode = this; old.parentNode = null; return old; }
  contains(n) { for (let x = n; x; x = x.parentNode) { if (x === this) { return true; } } return false; }
  get innerHTML() { return this.html || ''; }
  set innerHTML(html) {
    this.textContent = '';
    this.html = String(html);
    let at = this;
    for (const m of this.html.matchAll(/<\/([a-z0-9]+)>|<([a-z0-9]+)((?:\s+[a-z-]+(?:="[^"]*")?)*)\s*\/?>|([^<]+)/gi)) {
      if (m[1]) {
        if (at.tagName !== m[1].toUpperCase()) { throw new Error('</' + m[1] + '> closes <' + at.tagName + '> in ' + html.slice(0, 200)); }
        at = at.parentNode;
      } else if (m[4]) { at.appendChild(new Text(unesc(m[4]))); } else {
        const e = new El(this.doc, m[2]);
        for (const a of m[3].matchAll(/([a-z-]+)(?:="([^"]*)")?/gi)) { e.attrs[a[1]] = unesc(a[2] || ''); }
        at.appendChild(e);
        if (!VOID.has(m[2].toLowerCase())) { at = e; }
      }
    }
    if (at !== this) { throw new Error('<' + at.tagName + '> is not closed in ' + html.slice(0, 200)); }
  }
  all() { return this.children.flatMap((c) => [c, ...c.all()]); }
  matches(sel) {
    return sel.split(/,(?![^(]*\))/).some((one) => {
      const parts = one.trim().split(/\s+(?![^[]*\])/);
      const fits = (e, s) => {
        const no = [...s.matchAll(/:not\(([^)]*)\)/g)].map((m) => m[1]);
        return !no.some((n) => e.matches(n)) && [...s.replace(/:not\([^)]*\)/g, '').matchAll(/^[a-z][a-z0-9]*|\.[\w-]+|#[\w-]+|\[[\w-]+(?:="[^"]*")?\]/g)].every(([p]) => {
          if (p[0] === '.') { return e.classList.contains(p.slice(1)); }
          if (p[0] === '#') { return e.id === p.slice(1); }
          if (p[0] === '[') { const [, k, v] = /^\[([\w-]+)(?:="([^"]*)")?\]$/.exec(p); return k in e.attrs && (v === undefined || e.attrs[k] === v); }
          return e.tagName === p.toUpperCase();
        });
      };
      if (!fits(this, parts.pop())) { return false; }
      let e = this.parentNode;
      while (parts.length) {
        while (e instanceof El && !fits(e, parts[parts.length - 1])) { e = e.parentNode; }
        if (!(e instanceof El)) { return false; }
        parts.pop();
        e = e.parentNode;
      }
      return true;
    });
  }
  querySelectorAll(sel) { return this.all().filter((e) => e.matches(sel)); }
  querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
  closest(sel) { for (let e = this; e instanceof El; e = e.parentNode) { if (e.matches(sel)) { return e; } } return null; }
  addEventListener(t, f) { (this.on[t] = this.on[t] || []).push(f); }
  dispatchEvent(e) {
    e.target = e.target || this;
    for (let x = this; x && !e.stopped; x = x.parentNode) { (x.on[e.type] || []).slice().forEach((f) => f(e)); }
    return !e.defaultPrevented;
  }
  focus() { this.doc.activeElement = this; }
  scrollIntoView() {}
}

export class Ev {
  constructor(type, o = {}) { this.type = type; Object.assign(this, o); }
  preventDefault() { this.defaultPrevented = true; }
  stopPropagation() { this.stopped = true; }
}

/** A page with these scripts on it. `answers`: action => (data) => reply. */
export function page({ scripts = [], answers = {}, globals = {} } = {}) {
  const doc = new El(null, 'document');
  doc.doc = doc;
  doc.documentElement = doc.appendChild(new El(doc, 'html'));
  doc.body = doc.documentElement.appendChild(new El(doc, 'body'));
  doc.createElement = (t) => new El(doc, t);
  doc.getElementById = (id) => doc.querySelector('#' + id);
  doc.activeElement = doc.body;
  doc.visibilityState = 'visible';

  let now = Date.UTC(2026, 9, 14, 12, 0, 0);
  let timers = [];
  let n = 0;
  const RealDate = Date;
  class PageDate extends RealDate { constructor(...a) { if (a.length) { super(...a); } else { super(now); } } static now() { return now; } }
  const asked = [];
  const w = {
    document: doc, console, URLSearchParams, JSON, Math, Object, Array, String, Number, parseInt, parseFloat, isNaN, RegExp, Error, Promise, Intl, encodeURIComponent, Date: PageDate, CustomEvent: Ev,
    navigator: { userAgent: 'test' }, location: { search: '' },
    setTimeout: (f, ms) => { timers.push({ id: ++n, at: now + ms, f }); return n; },
    clearTimeout: (id) => { timers = timers.filter((t) => t.id !== id); },
    setInterval: () => 0,
    getComputedStyle: (e) => ({ display: e.style.display || 'block' }),
    fetch: async (url, o) => {
      const data = Object.fromEntries(o.body.entries());
      asked.push(data);
      const a = answers[data.action];
      const reply = typeof a === 'function' ? a(data) : a;
      return { json: async () => reply === undefined ? { success: false, data: { message: 'nothing answers ' + data.action } } : reply };
    },
    ...globals,
  };
  w.window = w;
  vm.createContext(w);
  for (const s of scripts) { vm.runInContext(readFileSync(ROOT + s, 'utf8'), w, { filename: s }); }
  const settle = async () => { for (let i = 0; i < 12; i++) { await Promise.resolve(); } await new Promise((r) => setImmediate(r)); };
  return {
    w, doc, asked, settle,
    /** Move the clock, running what falls due. */
    async pass(ms) {
      const end = now + ms;
      for (;;) {
        const t = timers.filter((x) => x.at <= end).sort((a, b) => a.at - b.at)[0];
        if (!t) { break; }
        timers = timers.filter((x) => x !== t);
        now = t.at;
        t.f();
        await settle();
      }
      now = end;
      await settle();
    },
    async click(el) { if (!el) { throw new Error('nothing to press'); } const e = new Ev('click', { target: el }); el.dispatchEvent(e); await settle(); return e; },
    async key(k, o = {}) { const e = new Ev('keydown', { key: k, ...o }); (doc.activeElement || doc.body).dispatchEvent(e); await settle(); return e; },
    async tell(type, detail) { doc.dispatchEvent(new Ev(type, { detail })); await settle(); },
    to: (action) => asked.filter((a) => a.action === action),
  };
}
