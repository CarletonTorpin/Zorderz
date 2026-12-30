/**
 * A page small enough to read, for the Receipts widget's tests: the widget's real markup (printed by the app's own PHP,
 * receipts-widget.php) as a tree of nodes, a selector engine for the selectors the scripts use, a clock the test moves,
 * and a server that answers from a table and remembers every field it was sent.
 */
import vm from 'node:vm';
import { readFileSync } from 'node:fs';
import { spawnSync } from 'node:child_process';
import { webcrypto } from 'node:crypto';
import { fileURLToPath } from 'node:url';

const ROOT = fileURLToPath(new URL('../../../', import.meta.url));
const APP = ROOT + 'zorderz-apps/apps/receipts/';
const VOID = new Set(['input', 'img', 'br', 'hr', 'meta', 'link', 'path', 'circle', 'line', 'rect', 'polyline']);
const NAMED = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: '\u00a0', hellip: '\u2026', times: '\u00d7', rarr: '\u2192', rsquo: '\u2019' };
const decode = (s) => s.replace(/&(?:#(\d+)|#x([0-9a-f]+)|([a-z]+));/gi, (all, d, h, n) => (d || h ? String.fromCodePoint(d ? +d : parseInt(h, 16)) : NAMED[n] ?? all));
const escape = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

class Node_ {
  constructor(doc) { this.doc = doc; this.childNodes = []; this.parentNode = null; }
  get children() { return this.childNodes.filter((n) => n instanceof El); }
  get firstChild() { return this.childNodes[0] || null; }
  get nextSibling() { const s = this.parentNode ? this.parentNode.childNodes : []; return s[s.indexOf(this) + 1] || null; }
  get textContent() { return this.childNodes.map((n) => n.textContent).join(''); }
  set textContent(v) { for (const c of this.childNodes) c.parentNode = null; this.childNodes = []; if (v !== null && v !== undefined && String(v) !== '') this.appendChild(new Text_(this.doc, String(v))); }
  appendChild(n) { return this.insertBefore(n, null); }
  insertBefore(n, ref) {
    if (n.parentNode) n.parentNode.removeChild(n);
    const i = ref ? this.childNodes.indexOf(ref) : this.childNodes.length;
    if (i < 0) throw new Error('not a child');
    this.childNodes.splice(i, 0, n);
    n.parentNode = this;
    return n;
  }
  removeChild(n) { const i = this.childNodes.indexOf(n); if (i < 0) throw new Error('not a child'); this.childNodes.splice(i, 1); n.parentNode = null; return n; }
  remove() { if (this.parentNode) this.parentNode.removeChild(this); }
  contains(n) { for (let x = n; x; x = x.parentNode) if (x === this) return true; return false; }
  all() { return this.children.flatMap((c) => [c, ...c.all()]); }
  querySelectorAll(sel) { return this.all().filter((e) => e.matches(sel)); }
  querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
}
class Text_ extends Node_ { constructor(d, t) { super(d); this.t = t; } get textContent() { return this.t; } set textContent(v) { this.t = String(v); } }

class El extends Node_ {
  constructor(doc, tag) {
    super(doc); this.tagName = tag.toUpperCase(); this.attrs = {}; this.on = {}; this.style = {}; this.className = ''; this.disabled = false; this.checked = false;
    this.scrollTop = 0; this.clientHeight = 600; this.scrollHeight = 0; this.offsetHeight = 0; this.files = [];
    const list = () => this.className.split(/\s+/).filter(Boolean);
    this.classList = {
      contains: (c) => list().includes(c), add: (...c) => { this.className = [...new Set([...list(), ...c])].join(' '); }, remove: (...c) => { this.className = list().filter((x) => !c.includes(x)).join(' '); },
      toggle: (c, on) => { const want = on === undefined ? !list().includes(c) : !!on; this.classList[want ? 'add' : 'remove'](c); return want; },
    };
  }
  get id() { return this.attrs.id || ''; } set id(v) { this.attrs.id = String(v); }
  get value() { return this._value ?? this.attrs.value ?? ''; } set value(v) { this._value = String(v); }
  get src() { return this.attrs.src || ''; } set src(v) { this.attrs.src = String(v); }
  get href() { return this.attrs.href || ''; } set href(v) { this.attrs.href = String(v); }
  get type() { return this.attrs.type || ''; } set type(v) { this.attrs.type = String(v); }
  get name() { return this.attrs.name || ''; } set name(v) { this.attrs.name = String(v); }
  get title() { return this.attrs.title || ''; } set title(v) { this.attrs.title = String(v); }
  get dataset() { return Object.fromEntries(Object.entries(this.attrs).filter(([k]) => k.startsWith('data-')).map(([k, v]) => [k.slice(5).replace(/-(\w)/g, (a, c) => c.toUpperCase()), v])); }
  setAttribute(k, v) {
    this.attrs[k] = String(v);
    if (k === 'class') this.className = String(v);
    if (k === 'disabled') this.disabled = true;
    if (k === 'checked') this.checked = true;
    if (k === 'style') for (const one of String(v).split(';')) { const [p, ...x] = one.split(':'); if (x.length) this.style[p.trim().replace(/-(\w)/g, (a, c) => c.toUpperCase())] = x.join(':').trim(); }
  }
  getAttribute(k) { return k === 'class' ? this.className : (k in this.attrs ? this.attrs[k] : null); }
  hasAttribute(k) { return k in this.attrs; }
  removeAttribute(k) { delete this.attrs[k]; if (k === 'srcdoc') this.contentDocument = null; }
  get innerHTML() { return this.childNodes.map((n) => (n instanceof El ? n.outerHTML : escape(n.textContent))).join(''); }
  set innerHTML(html) { this.textContent = ''; this.doc.markup.push(String(html)); parse(this.doc, this, String(html)); }
  get outerHTML() { const t = this.tagName.toLowerCase(); return `<${t}${this.className ? ` class="${this.className}"` : ''}>${this.innerHTML}</${t}>`; }
  /** A page inside the page: written at once, "load" when the clock moves. */
  set srcdoc(html) { this.attrs.srcdoc = String(html); const d = new Doc(); parse(d, d.body, String(html).replace(/^[\s\S]*<body[^>]*>|<\/body>[\s\S]*$/g, '')); d.body.scrollHeight = 100; this.contentDocument = d; this.doc.win.setTimeout(() => this.fire('load'), 0); }
  get srcdoc() { return this.attrs.srcdoc || ''; }
  addEventListener(t, fn) { (this.on[t] = this.on[t] || []).push(fn); }
  removeEventListener(t, fn) { this.on[t] = (this.on[t] || []).filter((x) => x !== fn); }
  fire(type, more = {}) {
    const e = { type, target: this, preventDefault() {}, stopPropagation() { this.stopped = true; }, ...more };
    for (let n = this; n instanceof El && !e.stopped; n = n.parentNode) {
      e.currentTarget = n;
      for (const fn of [...(n.on[type] || [])]) fn.call(n, e);
      if (type === 'click' && n.onclick) n.onclick(e);
    }
    return e;
  }
  click() { if (this.disabled) return; if (this.type === 'checkbox') { this.checked = !this.checked; this.fire('change'); } this.fire('click'); }
  closest(sel) { for (let n = this; n instanceof El; n = n.parentNode) if (n.matches(sel)) return n; return null; }
  focus() {} scrollIntoView() {} setPointerCapture() {} releasePointerCapture() {}
  getBoundingClientRect() { return { height: 0, width: 0, top: 0, left: 0 }; }
  /** Shown: neither it nor anything around it is "display: none". */
  get shown() { for (let n = this; n instanceof El; n = n.parentNode) if (n.style.display === 'none') return false; return true; }
  matches(sel) {
    return sel.split(',').some((one) => {
      const parts = one.trim().split(/\s+/);
      const fits = (e, s) => [...s.matchAll(/^[a-z][a-z0-9]*|#[\w-]+|\.[\w-]+|\[[\w-]+(?:="[^"]*")?\]|:checked/gi)].every(([p]) => {
        if (p[0] === '.') return e.classList.contains(p.slice(1));
        if (p[0] === '#') return e.id === p.slice(1);
        if (p === ':checked') return e.checked;
        if (p[0] === '[') { const [, k, , v] = p.match(/^\[([\w-]+)(="([^"]*)")?\]$/); return v === undefined ? e.hasAttribute(k) : e.getAttribute(k) === v; }
        return e.tagName.toLowerCase() === p.toLowerCase();
      });
      if (!fits(this, parts.pop())) return false;
      let up = this.parentNode;
      while (parts.length) { while (up instanceof El && !fits(up, parts[parts.length - 1])) up = up.parentNode; if (!(up instanceof El)) return false; parts.pop(); up = up.parentNode; }
      return true;
    });
  }
}
class Doc extends Node_ {
  constructor(win) { super(null); this.doc = this; this.win = win || { setTimeout() {} }; this.markup = []; this.on = {}; this.head = new El(this, 'head'); this.body = new El(this, 'body'); this.documentElement = this.body; this.appendChild(this.head); this.appendChild(this.body); this.defaultView = {}; }
  createElement(t) { return new El(this, t); }
  createTextNode(t) { return new Text_(this, String(t)); }
  getElementById(id) { return this.all().find((e) => e.id === id) || null; }
  addEventListener(t, fn) { (this.on[t] = this.on[t] || []).push(fn); }
}
function parse(doc, into, html) {
  let at = into;
  for (const m of html.matchAll(/<!--[\s\S]*?-->|<!doctype[^>]*>|<\/([a-z0-9]+)\s*>|<([a-z0-9]+)((?:\s+[\w:-]+(?:\s*=\s*"[^"]*")?)*)\s*(\/?)>|([^<]+)/gi)) {
    if (m[1]) { let n = at; while (n !== into && n.tagName !== m[1].toUpperCase()) n = n.parentNode; if (n !== into) at = n.parentNode; } else if (m[2]) {
      const e = doc.createElement(m[2]);
      for (const a of m[3].matchAll(/([\w:-]+)(?:\s*=\s*"([^"]*)")?/g)) e.setAttribute(a[1], decode(a[2] || ''));
      at.appendChild(e);
      if (!m[4] && !VOID.has(m[2].toLowerCase())) at = e;
    } else if (m[5]) at.appendChild(doc.createTextNode(decode(m[5])));
  }
}

/** The widget as the app prints it for one person; null where PHP cannot be run. */
export function printed(who, ...more) {
  const r = spawnSync('php', [ROOT + 'tests/js/support/receipts-widget.php', who, ...more], { encoding: 'utf8', maxBuffer: 1 << 24 });
  if (r.error || r.status !== 0) { if (r.error) return null; throw new Error(r.stdout + r.stderr); }
  return JSON.parse(r.stdout);
}

/** The widget on a page. answers: action => a reply, or a function of the fields that gives one; 'offline' for none. */
export async function open(widget, answers = {}) {
  const page = { sent: [], dialogs: 0, answers, errors: [] };
  const timers = [];
  let now = 0;
  const busy = new Set();   // what the browser works out in the background: settle() waits for it, however busy the computer is
  const digest = (...a) => { const p = webcrypto.subtle.digest(...a); busy.add(p); p.finally(() => busy.delete(p)).catch(() => {}); return p; };
  const win = {
    zrcptWidgetData: widget.data, ZDZ: { ui: { locale: () => 'en-GB', money: (v) => '\u00A3' + Number(v).toFixed(2) } }, navigator: {}, crypto: { subtle: { digest } }, TextEncoder, FormData, Promise, Object, JSON, Math, Date, Number, String, Array, RegExp, parseInt, parseFloat, isNaN, Error, Uint8Array,
    setTimeout: (fn, ms = 0) => { timers.push({ id: timers.length + 1, at: now + ms, fn }); return timers.length; },
    clearTimeout: (id) => { if (timers[id - 1]) timers[id - 1].fn = null; },
    setInterval: (fn, ms) => { const again = () => { fn(); timers[id - 1].at = now + ms; }; const id = win.setTimeout(again, ms); timers[id - 1].every = true; return id; },
    clearInterval: (id) => win.clearTimeout(id),
    requestAnimationFrame: (fn) => fn(), scrollTo() {}, addEventListener() {}, console: { log() {}, error: (...a) => page.errors.push(a.join(' ')) },
    alert: () => { page.dialogs++; }, confirm: () => { page.dialogs++; return true; }, prompt: () => { page.dialogs++; return ''; },
    fetch: (url, opts) => {
      const row = {};
      opts.body.forEach((v, k) => { row[k] = v; });
      page.sent.push(row);
      const a = answers[row.action];
      const said = typeof a === 'function' ? a(row) : a;
      return said === 'offline' ? Promise.reject(new Error('offline')) : Promise.resolve({ json: () => Promise.resolve(JSON.parse(JSON.stringify(said || { success: false, data: { message: 'refused in the test' } }))) });
    },
  };
  win.window = win;
  win.document = new Doc(win);
  parse(win.document, win.document.body, widget.html);
  vm.createContext(win);
  for (const f of ['houses.js', 'before.js', 'test-receipts.js', 'widget.js']) if (widget.scripts.includes(f)) vm.runInContext(readFileSync(APP + 'assets/js/' + f, 'utf8'), win, { filename: f });
  page.win = win;
  page.doc = win.document;
  page.$ = (sel) => win.document.querySelector(sel);
  page.$$ = (sel) => win.document.querySelectorAll(sel);
  /** Let every answer that has come arrive. */
  page.settle = async () => {
    do { await Promise.allSettled([...busy]); for (let i = 0; i < 12; i++) await new Promise((r) => setImmediate(r)); } while (busy.size);
  };
  /** Move the clock. */
  page.pass = async (ms) => {
    const end = now + ms;
    for (let guard = 0; guard < 500; guard++) {
      const next = timers.filter((t) => t.fn && t.at <= end).sort((a, b) => a.at - b.at)[0];
      if (!next) break;
      now = Math.max(now, next.at);
      const fn = next.fn;
      if (!next.every) next.fn = null;
      fn();
      await page.settle();
    }
    now = end;
    await page.settle();
  };
  page.press = async (what) => { const e = typeof what === 'string' ? page.$(what) : what; if (!e) throw new Error('not on the page: ' + what); e.click(); await page.settle(); };
  page.of = (action) => page.sent.filter((r) => r.action === action);
  await page.settle();
  return page;
}
