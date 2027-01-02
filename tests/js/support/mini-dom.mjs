/*
 * A small page for tests that run a whole shipped script: enough of the DOM to build its screens, press its buttons and
 * read what they say. Node only, no packages. It parses the HTML a script writes, finds elements by the selectors the
 * apps use (#id, .class, tag, [attribute], [attribute="value"], :not(), descendants, ">" and lists), bubbles events, and
 * keeps timers, storage, history and object addresses where a test can see them. It lays nothing out: sizes are zero
 * unless a test sets them.
 */
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

export const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..', '..');
export const read = (rel) => fs.readFileSync(path.join(ROOT, rel), 'utf8');

const VOID = new Set(['area', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr']);
const RAW = new Set(['script', 'style', 'textarea', 'title']);
const NAMED = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: '\u00a0', times: '\u00d7', hellip: '\u2026', middot: '\u00b7' };
const decode = (s) => String(s).replace(/&(?:#x([0-9a-f]+)|#(\d+)|([a-z]+));/gi, (all, hex, dec, name) => (hex ? String.fromCodePoint(parseInt(hex, 16)) : dec ? String.fromCodePoint(+dec) : name in NAMED ? NAMED[name] : all));
const encode = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
const camel = (s) => s.replace(/-([a-z])/g, (m, c) => c.toUpperCase());
const kebab = (s) => s.replace(/[A-Z]/g, (c) => '-' + c.toLowerCase());

class Target {
  constructor() { this._on = []; }
  addEventListener(type, fn, o) {
    const capture = o === true || !!(o && o.capture);
    if (fn && !this._on.some((h) => h.type === type && h.fn === fn && h.capture === capture)) { this._on.push({ type, fn, capture, once: !!(o && o.once) }); }
  }
  removeEventListener(type, fn, o) {
    const capture = o === true || !!(o && o.capture);
    this._on = this._on.filter((h) => !(h.type === type && h.fn === fn && h.capture === capture));
  }
  _run(ev, phase) {
    for (const h of this._on.slice()) {
      if (h.type !== ev.type || ev._now || (phase === 'capture') !== h.capture) { continue; }
      if (h.once) { this._on = this._on.filter((x) => x !== h); }
      ev.currentTarget = this;
      if (typeof h.fn === 'function') { h.fn.call(this, ev); } else { h.fn.handleEvent(ev); }
    }
    const own = this['on' + ev.type];
    if (phase === 'bubble' && typeof own === 'function' && !ev._now) { ev.currentTarget = this; own.call(this, ev); }
  }
  dispatchEvent(ev) {
    ev.target = ev.target || this;
    const up = [];
    for (let n = this.parentNode || this._up; n; n = n.parentNode || n._up) { up.push(n); }
    for (const n of up.slice().reverse()) { if (!ev._stop) { n._run(ev, 'capture'); } }
    if (!ev._stop) { this._run(ev, 'capture'); this._run(ev, 'bubble'); }
    if (ev.bubbles) { for (const n of up) { if (!ev._stop) { n._run(ev, 'bubble'); } } }
    return !ev.defaultPrevented;
  }
}

export class PageEvent {
  constructor(type, o = {}) { Object.assign(this, { bubbles: false, cancelable: false, detail: null, defaultPrevented: false, target: null, currentTarget: null }, o); this.type = type; }
  preventDefault() { if (this.cancelable) { this.defaultPrevented = true; } }
  stopPropagation() { this._stop = true; }
  stopImmediatePropagation() { this._stop = this._now = true; }
}

class Node extends Target {
  constructor(doc) { super(); this.ownerDocument = doc; this.childNodes = []; this.parentNode = null; }
  get parentElement() { return this.parentNode instanceof Element ? this.parentNode : null; }
  get firstChild() { return this.childNodes[0] || null; }
  get lastChild() { return this.childNodes[this.childNodes.length - 1] || null; }
  _beside(step) { const s = this.parentNode ? this.parentNode.childNodes : []; return s[s.indexOf(this) + step] || null; }
  get nextSibling() { return this._beside(1); }
  get previousSibling() { return this._beside(-1); }
  get isConnected() { let n = this; while (n.parentNode) { n = n.parentNode; } return n === this.ownerDocument; }
  contains(n) { for (; n; n = n.parentNode) { if (n === this) { return true; } } return false; }
  insertBefore(n, ref) {
    const add = n instanceof Fragment ? n.childNodes.slice() : [n];
    for (const c of add) {
      if (c.parentNode) { c.parentNode.removeChild(c); }
      const at = ref ? this.childNodes.indexOf(ref) : -1;
      if (at < 0) { this.childNodes.push(c); } else { this.childNodes.splice(at, 0, c); }
      c.parentNode = this;
    }
    return n;
  }
  appendChild(n) { return this.insertBefore(n, null); }
  removeChild(n) { this.childNodes = this.childNodes.filter((c) => c !== n); n.parentNode = null; return n; }
  replaceChild(n, old) { this.insertBefore(n, old); return this.removeChild(old); }
  append(...all) { all.forEach((x) => this.appendChild(x instanceof Node ? x : this.ownerDocument.createTextNode(x))); }
  prepend(...all) { const first = this.firstChild; all.forEach((x) => this.insertBefore(x instanceof Node ? x : this.ownerDocument.createTextNode(x), first)); }
  remove() { if (this.parentNode) { this.parentNode.removeChild(this); } }
  get textContent() { return this.childNodes.map((c) => c.textContent).join(''); }
  set textContent(v) { this.childNodes.slice().forEach((c) => this.removeChild(c)); if (v !== '' && v != null) { this.appendChild(this.ownerDocument.createTextNode(v)); } }
  _all(out = []) { for (const c of this.childNodes) { if (c instanceof Element) { out.push(c); c._all(out); } } return out; }
  querySelectorAll(sel) { const test = compile(sel); return this._all().filter((e) => test(e, this)); }
  querySelector(sel) { const test = compile(sel); return this._all().find((e) => test(e, this)) || null; }
  get children() { return this.childNodes.filter((c) => c instanceof Element); }
  get firstElementChild() { return this.children[0] || null; }
  get lastElementChild() { return this.children[this.children.length - 1] || null; }
}
class Text extends Node {
  constructor(doc, s) { super(doc); this.data = String(s); this.nodeType = 3; }
  get textContent() { return this.data; }
  set textContent(v) { this.data = String(v); }
  cloneNode() { return new Text(this.ownerDocument, this.data); }
}
class Fragment extends Node { constructor(doc) { super(doc); this.nodeType = 11; } }

/** Attributes a script reads and writes as properties of the same meaning. */
const REFLECT = { id: 'id', className: 'class', src: 'src', srcset: 'srcset', sizes: 'sizes', href: 'href', type: 'type', name: 'name', title: 'title', alt: 'alt', placeholder: 'placeholder', role: 'role', rel: 'rel', download: 'download', accept: 'accept', poster: 'poster', loading: 'loading' };
const FLAGS = ['hidden', 'disabled', 'multiple', 'controls', 'muted', 'autoplay', 'playsInline', 'inert', 'readOnly', 'required'];

export class Element extends Node {
  constructor(doc, tag) {
    super(doc);
    this.nodeType = 1;
    this.localName = tag.toLowerCase();
    this.tagName = this.localName.toUpperCase();
    this._attr = new Map();
    const el = this;
    const classes = () => (el._attr.get('class') || '').split(/\s+/).filter(Boolean);
    const put = (list) => el._attr.set('class', list.join(' '));
    this.classList = {
      contains: (c) => classes().includes(c),
      add: (...cs) => put([...new Set(classes().concat(cs))]),
      remove: (...cs) => put(classes().filter((c) => !cs.includes(c))),
      toggle(c, on) { const want = on === undefined ? !classes().includes(c) : !!on; if (want) { this.add(c); } else { this.remove(c); } return want; },
    };
    this.style = new Proxy({}, {
      get: (o, k) => (k === 'setProperty' ? (p, v) => { o[camel(p)] = String(v); } : k === 'removeProperty' ? (p) => { delete o[camel(p)]; } : k === 'getPropertyValue' ? (p) => o[camel(p)] || '' : typeof k === 'string' && k in o ? o[k] : ''),
      set: (o, k, v) => { o[k] = String(v); return true; },
    });
    this.dataset = new Proxy({}, {
      get: (o, k) => (typeof k === 'string' && el._attr.has('data-' + kebab(k)) ? el._attr.get('data-' + kebab(k)) : undefined),
      set: (o, k, v) => { el._attr.set('data-' + kebab(k), String(v)); return true; },
      has: (o, k) => el._attr.has('data-' + kebab(k)),
      deleteProperty: (o, k) => { el._attr.delete('data-' + kebab(k)); return true; },
    });
    this.offsetWidth = this.offsetHeight = this.clientWidth = this.clientHeight = this.offsetTop = this.scrollTop = this.scrollHeight = 0;
    if (this.localName === 'video' || this.localName === 'audio') {
      Object.assign(this, { paused: true, currentTime: 0, videoWidth: 0, videoHeight: 0, readyState: 0, srcObject: null, playing: 0 });
      this.play = () => { this.paused = false; this.playing++; return Promise.resolve(); };
      this.pause = () => { this.paused = true; };
      this.load = () => {};
    }
    if (this.localName === 'canvas') {
      Object.assign(this, { width: 300, height: 150 });
      const draw = new Proxy({}, { get: (o, k) => (k in o ? o[k] : k === 'getImageData' ? (x, y, w, h) => ({ data: new Uint8ClampedArray(w * h * 4), width: w, height: h }) : () => undefined), set: (o, k, v) => { o[k] = v; return true; } });
      this.getContext = () => draw;
      this.toBlob = (cb, type) => cb(new Blob(['a picture ' + this.width + 'x' + this.height], { type: type || 'image/png' }));
      this.toDataURL = (type) => 'data:' + (type || 'image/png') + ';base64,AAAA';
    }
  }
  getAttribute(k) { return this._attr.has(k) ? this._attr.get(k) : null; }
  setAttribute(k, v) { this._attr.set(k, String(v)); }
  hasAttribute(k) { return this._attr.has(k); }
  removeAttribute(k) { this._attr.delete(k); }
  get tabIndex() { return this._attr.has('tabindex') ? +this._attr.get('tabindex') : ['BUTTON', 'A', 'INPUT', 'SELECT', 'TEXTAREA'].includes(this.tagName) ? 0 : -1; }
  set tabIndex(v) { this.setAttribute('tabindex', v); }
  get value() {
    if (this._value !== undefined) { return this._value; }
    if (this.localName === 'select') { const o = this.querySelector('option[selected]') || this.querySelector('option'); return o ? o.getAttribute('value') ?? o.textContent : ''; }
    return this.localName === 'textarea' ? this.textContent : this._attr.get('value') || '';
  }
  set value(v) { this._value = String(v); }
  get checked() { return this._checked !== undefined ? this._checked : this._attr.has('checked'); }
  set checked(v) { this._checked = !!v; }
  matches(sel) { return compile(sel)(this, null); }
  closest(sel) { const test = compile(sel); for (let n = this; n instanceof Element; n = n.parentNode) { if (test(n, null)) { return n; } } return null; }
  get nextElementSibling() { const s = this.parentNode ? this.parentNode.children : []; return s[s.indexOf(this) + 1] || null; }
  get previousElementSibling() { const s = this.parentNode ? this.parentNode.children : []; return s[s.indexOf(this) - 1] || null; }
  get innerHTML() { return this.childNodes.map((c) => (c instanceof Element ? c.outerHTML : encode(c.textContent))).join(''); }
  set innerHTML(html) { this.textContent = ''; parse(String(html), this); }
  get outerHTML() {
    const a = [...this._attr].map(([k, v]) => ' ' + k + '="' + encode(v).replace(/"/g, '&quot;') + '"').join('');
    return '<' + this.localName + a + '>' + (VOID.has(this.localName) ? '' : this.innerHTML + '</' + this.localName + '>');
  }
  get innerText() { return this.textContent; }
  set innerText(v) { this.textContent = v; }
  insertAdjacentHTML(where, html) {
    const f = new Fragment(this.ownerDocument);
    parse(String(html), f);
    if (where === 'beforeend') { this.appendChild(f); } else if (where === 'afterbegin') { this.insertBefore(f, this.firstChild); } else if (where === 'beforebegin') { this.parentNode.insertBefore(f, this); } else { this.parentNode.insertBefore(f, this.nextSibling); }
  }
  cloneNode(deep) { const c = this.ownerDocument.createElement(this.localName); this._attr.forEach((v, k) => c._attr.set(k, v)); if (deep) { this.childNodes.forEach((n) => c.appendChild(n.cloneNode(true))); } return c; }
  focus() { this.ownerDocument.activeElement = this; }
  blur() { if (this.ownerDocument.activeElement === this) { this.ownerDocument.activeElement = this.ownerDocument.body; } }
  click() { if (!this.disabled) { this.dispatchEvent(new PageEvent('click', { bubbles: true, cancelable: true })); } }
  getBoundingClientRect() { return this.rect || { left: 0, top: 0, right: 0, bottom: 0, width: 0, height: 0 }; }
  scrollIntoView() {}
  scrollTo() {}
  setPointerCapture() {}
  /** What a person would read: nothing inside an element that is hidden or has display none. */
  get seen() { if (this.hidden || this.style.display === 'none') { return ''; } return this.childNodes.map((c) => (c instanceof Element ? c.seen : c.textContent)).join(' ').replace(/\s+/g, ' ').trim(); }
}
for (const [prop, attr] of Object.entries(REFLECT)) {
  Object.defineProperty(Element.prototype, prop, { configurable: true, get() { return this._attr.get(attr) || ''; }, set(v) { this._attr.set(attr, String(v)); } });
}
for (const prop of FLAGS) {
  Object.defineProperty(Element.prototype, prop, { configurable: true, get() { return this._attr.has(prop.toLowerCase()); }, set(v) { if (v) { this._attr.set(prop.toLowerCase(), ''); } else { this._attr.delete(prop.toLowerCase()); } } });
}

/* ── selectors: one selector list becomes a test ( element ) => bool ── */
const compiled = new Map();
function compile(sel) {
  if (!compiled.has(sel)) { compiled.set(sel, build(sel)); }
  return compiled.get(sel);
}
/** Cut a string at the characters named, outside quotes and brackets; a ">" is kept as a piece of its own. */
function cut(s, at) {
  const out = [''];
  let depth = 0, quote = '';
  for (const c of s) {
    if (quote) { if (c === quote) { quote = ''; } } else if (c === '"' || c === "'") { quote = c; } else if (c === '(' || c === '[') { depth++; } else if (c === ')' || c === ']') { depth--; } else if (!depth && at.includes(c)) { if (c === '>') { out.push('>'); } out.push(''); continue; }
    out[out.length - 1] += c;
  }
  return out.map((x) => x.trim()).filter(Boolean);
}
function build(sel) {
  const lists = cut(String(sel), ',').map((one) => {
    const parts = cut(one, ' >').map((t) => (t === '>' ? t : simple(t)));
    const up = (i, n, from) => {
      if (i < 0) { return true; }
      if (parts[i] === '>') { return n.parentNode instanceof Element && parts[i - 1](n.parentNode, from) && up(i - 2, n.parentNode, from); }
      for (let p = n.parentNode; p instanceof Element; p = p.parentNode) { if (parts[i](p, from) && up(i - 1, p, from)) { return true; } }
      return false;
    };
    return (el, from) => parts[parts.length - 1](el, from) && up(parts.length - 2, el, from);
  });
  return (el, from) => lists.some((t) => t(el, from));
}
function simple(sel) {
  const tests = [];
  const re = /^(?:([a-z][a-z0-9]*|\*)|#([\w-]+)|\.([\w-]+)|\[([\w-]+)(?:([\^$*]?)=(?:"([^"]*)"|'([^']*)'|([^\]]*)))?\]|:not\(([^()]*)\)|:(checked|disabled|first-child|last-child|scope))/i;
  for (let s = sel; s;) {
    const m = re.exec(s);
    if (!m) { throw new Error('mini-dom cannot read the selector ' + sel); }
    s = s.slice(m[0].length);
    if (m[1]) { const t = m[1].toLowerCase(); tests.push((e) => t === '*' || e.localName === t); } else if (m[2]) { tests.push((e) => e.id === m[2]); } else if (m[3]) { tests.push((e) => e.classList.contains(m[3])); } else if (m[4]) {
      const want = m[6] ?? m[7] ?? m[8];
      tests.push((e) => { const v = e.getAttribute(m[4]); return v !== null && (want === undefined || (m[5] === '^' ? v.startsWith(want) : m[5] === '$' ? v.endsWith(want) : m[5] === '*' ? v.includes(want) : v === want)); });
    } else if (m[9] !== undefined) { const not = compile(m[9]); tests.push((e) => !not(e)); } else { tests.push((e, from) => (m[10] === 'scope' ? e === from : m[10] === 'checked' ? e.checked : m[10] === 'disabled' ? e.disabled : m[10] === 'first-child' ? !e.previousElementSibling : !e.nextElementSibling)); }
  }
  return (e, from) => tests.every((t) => t(e, from));
}

function parse(html, into) {
  const doc = into.ownerDocument;
  const stack = [into];
  const top = () => stack[stack.length - 1];
  const re = /<!--[\s\S]*?-->|<!doctype[^>]*>|<(\/?)([a-zA-Z][\w-]*)((?:\s+[^\s=>"'/]+(?:\s*=\s*(?:"[^"]*"|'[^']*'|[^\s"'>]+))?)*)\s*\/?>/gi;
  let at = 0, m;
  const text = (s) => { if (s) { top().appendChild(doc.createTextNode(decode(s))); } };
  while ((m = re.exec(html))) {
    text(html.slice(at, m.index));
    at = re.lastIndex;
    if (!m[2]) { continue; }
    const tag = m[2].toLowerCase();
    if (m[1]) { for (let i = stack.length - 1; i > 0; i--) { if (stack[i].localName === tag) { stack.length = i; break; } } continue; }
    const el = doc.createElement(tag);
    for (const a of m[3].matchAll(/([^\s=>"'/]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'>]+)))?/g)) { el.setAttribute(a[1].toLowerCase(), decode(a[2] ?? a[3] ?? a[4] ?? '')); }
    top().appendChild(el);
    if (VOID.has(tag)) { continue; }
    if (RAW.has(tag)) {
      const end = html.toLowerCase().indexOf('</' + tag, at);
      if (end >= 0) { el.appendChild(doc.createTextNode(html.slice(at, end))); at = re.lastIndex = html.indexOf('>', end) + 1; }
      continue;
    }
    stack.push(el);
  }
  text(html.slice(at));
}

/** Time a test moves by hand: timers run in order when it does, and Date.now() follows. */
class Clock {
  constructor(now) { this.now = now; this.rows = []; this.id = 0; }
  add(fn, ms, every, args) { this.rows.push({ id: ++this.id, at: this.now + Math.max(0, +ms || 0), fn, args, every: every ? Math.max(1, +ms || 1) : 0 }); return this.id; }
  clear(id) { this.rows = this.rows.filter((r) => r.id !== id); }
}

/** Everything already promised, done. */
export async function settle() { for (let i = 0; i < 12; i++) { await new Promise((r) => setImmediate(r)); } }

/**
 * A page and the window its scripts run in.
 *
 * @param {object} o  html: the body; url; now: the time it starts at (ms); globals: more window properties
 */
export function page(o = {}) {
  const url = new URL(o.url || 'https://app.example.com/');
  const clock = new Clock(o.now || Date.UTC(2027, 2, 10, 18));
  const doc = new Node(null);
  doc.ownerDocument = doc;
  Object.assign(doc, { nodeType: 9, readyState: 'complete', visibilityState: 'visible', hidden: false, cookie: '', referrer: '', title: '' });
  doc.createElement = (t) => new Element(doc, t);
  doc.createElementNS = (ns, t) => new Element(doc, t);
  doc.createTextNode = (s) => new Text(doc, s);
  doc.createDocumentFragment = () => new Fragment(doc);
  doc.getElementById = (id) => doc._all().find((e) => e.id === id) || null;
  doc.documentElement = doc.appendChild(doc.createElement('html'));
  doc.head = doc.documentElement.appendChild(doc.createElement('head'));
  doc.body = doc.documentElement.appendChild(doc.createElement('body'));
  doc.activeElement = doc.body;
  if (o.html) { doc.body.innerHTML = o.html; }

  const store = () => {
    const m = new Map();
    return { getItem: (k) => (m.has(String(k)) ? m.get(String(k)) : null), setItem: (k, v) => { m.set(String(k), String(v)); }, removeItem: (k) => { m.delete(String(k)); }, clear: () => m.clear(), key: (i) => [...m.keys()][i] ?? null, get length() { return m.size; } };
  };
  const win = new Target();
  const urls = { made: [], dropped: [] };
  class Observer { observe() {} unobserve() {} disconnect() {} takeRecords() { return []; } }   // nothing here changes by itself
  class PageDate extends Date { constructor(...a) { if (a.length) { super(...a); } else { super(clock.now); } } static now() { return clock.now; } }
  class PageURL extends URL {
    static createObjectURL(b) { const u = 'blob:' + url.origin + '/' + (urls.made.length + 1); urls.made.push({ u, b }); return u; }
    static revokeObjectURL(u) { urls.dropped.push(u); }
  }
  // Back and forward: each entry's state; a step tells the page a turn later, as a browser does.
  const past = [{ state: null }];
  let here = 0;
  const go = (n) => { const to = Math.max(0, Math.min(past.length - 1, here + n)); if (to !== here) { clock.add(() => { here = to; win.dispatchEvent(new PageEvent('popstate', { state: past[here].state })); }, 0); } };
  const history = { get length() { return past.length; }, get state() { return past[here].state; }, pushState: (state) => { past.length = here + 1; past.push({ state }); here++; }, replaceState: (state) => { past[here] = { state }; }, back: () => go(-1), forward: () => go(1), go };
  Object.assign(win, {
    document: doc,
    location: { href: url.href, origin: url.origin, protocol: url.protocol, host: url.host, hostname: url.hostname, pathname: url.pathname, search: url.search, hash: url.hash, reload() {} },
    history, localStorage: store(), sessionStorage: store(), console: { log() {}, warn() {}, error() {}, info() {}, debug() {} },
    navigator: { onLine: true, userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X)', platform: 'iPhone', maxTouchPoints: 5, language: 'en-US', vibrate() {} },
    screen: { width: 390, height: 844 }, innerWidth: 390, innerHeight: 844, scrollY: 0, scrollTo() {}, devicePixelRatio: 3,
    setTimeout: (fn, ms, ...a) => clock.add(fn, ms, false, a), clearTimeout: (id) => clock.clear(id), setInterval: (fn, ms, ...a) => clock.add(fn, ms, true, a), clearInterval: (id) => clock.clear(id),
    requestAnimationFrame: (fn) => clock.add(() => fn(clock.now), 16), cancelAnimationFrame: (id) => clock.clear(id),
    matchMedia: (q) => ({ matches: false, media: q, addEventListener() {}, removeEventListener() {}, addListener() {}, removeListener() {} }),
    getComputedStyle: (e) => e.style, alert() {}, confirm: () => true, prompt: () => null,
    MutationObserver: Observer, IntersectionObserver: Observer, ResizeObserver: Observer, Image: function () { return new Element(doc, 'img'); },
    Event: PageEvent, CustomEvent: PageEvent, HTMLElement: Element, Element, Node, Date: PageDate, URL: PageURL, URLSearchParams, Blob, File, FormData, Response, Headers, AbortController, TextEncoder, TextDecoder, crypto: globalThis.crypto, atob, btoa, queueMicrotask, performance: { now: () => clock.now },
  }, o.globals || {});
  doc._up = win;
  doc.defaultView = win;
  win.window = win.self = win.top = win.parent = win;
  vm.createContext(win);

  return {
    win, doc, clock, urls,
    /** Run a shipped script (its path in the repository) or a line of script text. */
    run(src) { const file = /^[\w./-]+\.js$/.test(src); vm.runInContext(file ? read(src) : src, win, { filename: file ? src : 'inline.js' }); return this; },
    $: (sel) => doc.querySelector(sel),
    $$: (sel) => doc.querySelectorAll(sel),
    /** Let every promise settle, then move time on, running what comes due in order. */
    async after(ms = 0) {
      const until = clock.now + ms;
      await settle();
      for (;;) {
        const due = clock.rows.filter((r) => r.at <= until).sort((a, b) => a.at - b.at || a.id - b.id)[0];
        if (!due) { break; }
        clock.now = Math.max(clock.now, due.at);
        if (due.every) { due.at = clock.now + due.every; } else { clock.clear(due.id); }
        due.fn(...(due.args || []));
        await settle();
      }
      clock.now = until;
      await settle();
    },
  };
}

/** An IndexedDB that keeps its rows in memory: open, one transaction a call, get, getAll, put, add, delete. */
export function miniIndexedDB() {
  const dbs = new Map();
  const later = (fn) => { const req = {}; setImmediate(() => { try { req.result = fn(); if (req.onsuccess) { req.onsuccess({ target: req }); } } catch (e) { req.error = e; if (req.onerror) { req.onerror({ target: req }); } } }); return req; };
  const copy = (v) => (v === undefined ? undefined : structuredClone(v));
  const keep = (s, v) => { const c = copy(v); if (c[s.key] === undefined) { c[s.key] = ++s.last; } s.rows.set(c[s.key], c); return c[s.key]; };
  const all = (s) => [...s.rows.values()].map(copy);
  const storeOf = (s) => ({
    createIndex() {}, index: () => ({ getAll: () => later(() => all(s)) }),
    get: (k) => later(() => copy(s.rows.get(k))), getAll: () => later(() => all(s)), count: () => later(() => s.rows.size),
    put: (v) => later(() => keep(s, v)), add: (v) => later(() => keep(s, v)), delete: (k) => later(() => { s.rows.delete(k); }),
  });
  return {
    /** The rows of a store, as they are kept. */
    rows: (name, store) => all(dbs.get(name).get(store)),
    open(name, ver) {
      const req = {};
      const fresh = !dbs.has(name);
      if (fresh) { dbs.set(name, new Map()); }
      const stores = dbs.get(name);
      const make = (n, opt = {}) => { stores.set(n, { rows: new Map(), key: opt.keyPath || 'id', last: 0 }); return storeOf(stores.get(n)); };
      const begin = () => { const tx = { objectStore: (n) => storeOf(stores.get(n)) }; setImmediate(() => setImmediate(() => { if (tx.oncomplete) { tx.oncomplete({ target: tx }); } })); return tx; };
      setImmediate(() => {
        req.result = { objectStoreNames: { contains: (n) => stores.has(n) }, createObjectStore: make, transaction: begin, close() {} };
        if (fresh && req.onupgradeneeded) { req.transaction = begin(); req.onupgradeneeded({ target: req, oldVersion: 0, newVersion: ver }); }
        if (req.onsuccess) { req.onsuccess({ target: req }); }
      });
      return req;
    },
  };
}
