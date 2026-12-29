/*
 * A page small enough to read, for the Schedule's page tests: elements as real trees of nodes, a selector engine for the
 * selectors these scripts use, a reader for the HTML the server writes, and a server that answers from a table and
 * remembers what it was asked. The platform's kit is the real one (zdz-kit.js), so its sheet, its requests and its
 * errors are what a browser gets. The words are the app's own, asked of its PHP. The history is a browser's: an entry taken
 * back goes a moment later, from wherever the page stands then. Node only, no packages.
 */
import vm from 'node:vm';
import { readFileSync } from 'node:fs';
import { spawnSync } from 'node:child_process';

const ROOT = new URL('../../../', import.meta.url).pathname;
const APP = ROOT + 'zorderz-apps/apps/scheduler/';
export const read = (rel) => readFileSync(ROOT + rel, 'utf8');
/** What the platform's page does on Back (zorderz/assets/js/app.js), cut out of the script that ships. */
const SHELL_BACK = read('zorderz/assets/js/app.js').match(/window\.addEventListener\('popstate', (\(e\) => \{[\s\S]*?\n  \})\);/)[1];

/* ── nodes ─────────────────────────────────────────────────────── */

class Text_ {
  constructor(s) { this.data = String(s); this.parentNode = null; }
  get textContent() { return this.data; }
}

class Classes {
  constructor(e) { this.e = e; }
  get list() { return (this.e.attrs.class || '').split(/\s+/).filter(Boolean); }
  set list(v) { this.e.attrs.class = v.join(' '); }
  contains(c) { return this.list.includes(c); }
  add(...cs) { this.list = [...new Set([...this.list, ...cs])]; }
  remove(...cs) { this.list = this.list.filter((c) => !cs.includes(c)); }
  toggle(c, on = !this.contains(c)) { if (on) { this.add(c); } else { this.remove(c); } return on; }
}

class Style {
  constructor() { this.vars = {}; }
  setProperty(k, v) { this.vars[k] = String(v); }
  removeProperty(k) { delete this.vars[k]; }
  getPropertyValue(k) { return this.vars[k] || ''; }
}

class El {
  constructor(tag, doc) {
    this.tagName = tag.toUpperCase();
    this.ownerDocument = doc;
    this.attrs = {};
    this.childNodes = [];
    this.parentNode = null;
    this.style = new Style();
    this.classList = new Classes(this);
    this.on = {};
    this.scrollLeft = 0;
    this.scrollTop = 0;
    this.box = null;
    this.val = undefined;
  }
  get className() { return this.attrs.class || ''; }
  set className(v) { this.attrs.class = String(v); }
  get id() { return this.attrs.id || ''; }
  set id(v) { this.attrs.id = String(v); }
  get hidden() { return 'hidden' in this.attrs; }
  set hidden(v) { if (v) { this.attrs.hidden = ''; } else { delete this.attrs.hidden; } }
  get disabled() { return 'disabled' in this.attrs; }
  set disabled(v) { if (v) { this.attrs.disabled = ''; } else { delete this.attrs.disabled; } }
  get type() { return this.attrs.type || (this.tagName === 'BUTTON' ? 'submit' : ''); }
  set type(v) { this.attrs.type = String(v); this.fitsType(); }
  get title() { return this.attrs.title || ''; }
  set title(v) { this.attrs.title = String(v); }
  get dataset() {
    const at = this.attrs;
    const name = (k) => 'data-' + String(k).replace(/[A-Z]/g, (c) => '-' + c.toLowerCase());
    return new Proxy({}, {
      get: (o, k) => at[name(k)],
      set: (o, k, v) => { at[name(k)] = String(v); return true; },
      deleteProperty: (o, k) => { delete at[name(k)]; return true; },
    });
  }
  get options() { return this.children.filter((c) => c.tagName === 'OPTION'); }
  get value() {
    if (this.tagName === 'SELECT') {
      const o = this.options.find((x) => x.value === this.val) || this.options.find((x) => 'selected' in x.attrs) || this.options[0];
      return o ? o.value : '';
    }
    if (this.tagName === 'OPTION') { return 'value' in this.attrs ? this.attrs.value : this.textContent; }
    return this.val === undefined ? (this.attrs.value || '') : this.val;
  }
  set value(v) {
    if (this.tagName === 'OPTION') { this.attrs.value = String(v); return; }
    this.val = String(v);
    this.fitsType();
  }
  /** As a browser does: a day field drops a value with hours in it, and a day-and-hours field one without. */
  fitsType() {
    const shape = { date: /^\d{4}-\d\d-\d\d$/, 'datetime-local': /^\d{4}-\d\d-\d\dT\d\d:\d\d(:\d\d)?$/ }[this.tagName === 'INPUT' ? this.attrs.type : ''];
    if (shape && this.val && !shape.test(this.val)) { this.val = ''; }
  }
  setAttribute(k, v) { this.attrs[k] = String(v); }
  getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; }
  hasAttribute(k) { return k in this.attrs; }
  removeAttribute(k) { delete this.attrs[k]; }
  get children() { return this.childNodes.filter((n) => n instanceof El); }
  get firstChild() { return this.childNodes[0] || null; }
  get lastChild() { return this.childNodes[this.childNodes.length - 1] || null; }
  get textContent() { return this.childNodes.map((n) => n.textContent).join(''); }
  set textContent(v) {
    this.childNodes.forEach((n) => { n.parentNode = null; });
    this.childNodes = [];
    if (v !== null && v !== undefined && String(v) !== '') { this.appendChild(new Text_(v)); }
  }
  get innerHTML() { return this.childNodes.map(html).join(''); }
  set innerHTML(s) { this.textContent = ''; parse(String(s), this.ownerDocument).forEach((n) => this.appendChild(n)); }
  appendChild(n) { return this.insertBefore(n, null); }
  insertBefore(n, ref) {
    if (n.parentNode) { n.parentNode.removeChild(n); }
    const i = ref ? this.childNodes.indexOf(ref) : this.childNodes.length;
    this.childNodes.splice(i < 0 ? this.childNodes.length : i, 0, n);
    n.parentNode = this;
    return n;
  }
  removeChild(n) {
    const i = this.childNodes.indexOf(n);
    if (i < 0) { throw new Error('not a child'); }
    this.childNodes.splice(i, 1);
    n.parentNode = null;
    return n;
  }
  replaceChild(n, old) { this.insertBefore(n, old); this.removeChild(old); return old; }
  remove() { if (this.parentNode) { this.parentNode.removeChild(this); } }
  contains(n) { for (let x = n; x; x = x.parentNode) { if (x === this) { return true; } } return false; }
  all() { return this.children.flatMap((c) => [c, ...c.all()]); }
  matches(sel) { return sel.split(',').some((s) => fits(this, s.trim().split(/\s+/))); }
  closest(sel) { for (let x = this; x instanceof El; x = x.parentNode) { if (x.matches(sel)) { return x; } } return null; }
  querySelectorAll(sel) { return this.all().filter((e) => e.matches(sel)); }
  querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
  addEventListener(type, fn) { (this.on[type] = this.on[type] || []).push(fn); }
  removeEventListener(type, fn) { this.on[type] = (this.on[type] || []).filter((f) => f !== fn); }
  dispatchEvent(e) {
    e.target = e.target || this;
    for (let x = this; x; x = x.parentNode || (x === this.ownerDocument ? null : x === this.ownerDocument.documentElement ? this.ownerDocument : null)) {
      (x.on[e.type] || []).concat(typeof x['on' + e.type] === 'function' ? x['on' + e.type] : []).forEach((fn) => { if (!e.stopped) { fn.call(x, e); } });
      if (e.stopped || !e.bubbles) { break; }
    }
    return !e.defaultPrevented;
  }
  click() { if (!this.disabled) { this.dispatchEvent(new Event_('click', { bubbles: true })); } }
  focus() { this.ownerDocument.activeElement = this; }
  getBoundingClientRect() { return this.box || { top: 0, bottom: 0, height: 0, left: 0, width: 0 }; }
  get clientWidth() { return this.width === undefined ? 1000 : this.width; }
  get offsetParent() { return this.ownerDocument.documentElement.contains(this) ? this.parentNode : null; }
}

class Event_ {
  constructor(type, init = {}) { Object.assign(this, { bubbles: false, cancelable: true, defaultPrevented: false, stopped: false, target: null }, init, { type }); }
  preventDefault() { this.defaultPrevented = true; }
  stopPropagation() { this.stopped = true; }
  stopImmediatePropagation() { this.stopped = true; }
}

/* ── selectors: tag, #id, .class, [attr], [attr="value"], :not(…), and one inside another ── */

const PIECE = /:not\(([^)]*)\)|#([\w-]+)|\.([\w-]+)|\[([\w-]+)(?:="([^"]*)")?\]|(\*|[\w-]+)/g;

function one(e, s) {
  for (const m of s.matchAll(PIECE)) {
    if (m[1] !== undefined ? one(e, m[1]) : m[2] ? e.id !== m[2] : m[3] ? !e.classList.contains(m[3])
      : m[4] ? !(m[4] in e.attrs) || (m[5] !== undefined && e.attrs[m[4]] !== m[5]) : m[6] !== '*' && e.tagName !== m[6].toUpperCase()) { return false; }
  }
  return true;
}

function fits(e, chain) {
  if (!one(e, chain[chain.length - 1])) { return false; }
  const rest = chain.slice(0, -1).filter((c) => c !== '>');
  if (!rest.length) { return true; }
  for (let x = e.parentNode; x instanceof El; x = x.parentNode) { if (fits(x, rest)) { return true; } }
  return false;
}

/* ── the HTML the server writes ────────────────────────────────── */

const VOID = ['input', 'br', 'hr', 'img', 'meta', 'link', 'rect', 'line', 'path', 'polyline', 'circle'];
const plain = (s) => s.replace(/&nbsp;/g, ' ').replace(/&ndash;/g, '–').replace(/&#0?39;/g, "'").replace(/&quot;/g, '"').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&(?:ldquo|rdquo);/g, '"').replace(/&hellip;/g, '…').replace(/&times;/g, '×').replace(/&#\d+;/g, '').replace(/&amp;/g, '&');
const html = (n) => n instanceof El ? `<${n.tagName.toLowerCase()}${Object.entries(n.attrs).map(([k, v]) => ` ${k}="${v}"`).join('')}>${n.innerHTML}</${n.tagName.toLowerCase()}>` : n.textContent.replace(/&/g, '&amp;').replace(/</g, '&lt;');

export function parse(s, doc) {
  const top = new El('top', doc);
  const open = [top];
  const re = /<!--[\s\S]*?-->|<script[\s\S]*?<\/script>|<(\/)?([a-zA-Z][\w-]*)((?:\s+[\w:-]+(?:=(?:"[^"]*"|'[^']*'|[^\s>]+))?)*)\s*(\/)?>|([^<]+)/g;
  for (const m of s.matchAll(re)) {
    if (m[5] !== undefined) { if (m[5].trim() !== '') { open[open.length - 1].appendChild(new Text_(plain(m[5]))); } continue; }
    if (!m[2]) { continue; }
    if (m[1]) {
      const i = open.map((x) => x.tagName).lastIndexOf(m[2].toUpperCase());
      if (i > 0) { open.length = i; }
      continue;
    }
    const e = new El(m[2], doc);
    for (const a of m[3].matchAll(/([\w:-]+)(?:=(?:"([^"]*)"|'([^']*)'|([^\s>]+)))?/g)) { e.attrs[a[1]] = plain(a[2] ?? a[3] ?? a[4] ?? ''); }
    open[open.length - 1].appendChild(e);
    if (!m[4] && !VOID.includes(m[2].toLowerCase())) { open.push(e); }
  }
  return top.childNodes.slice();
}

/* ── a page with a server behind it ────────────────────────────── */

/** What the server hands the page, asked of the app's own PHP: the words, and the calendar's HTML. */
export function fromPhp(what) {
  const r = spawnSync('php', [ROOT + 'tests/js/support/schedule-page.php', what], { encoding: 'utf8' });
  if (r.error || r.status !== 0) { throw new Error('php: ' + (r.stderr || r.stdout || r.error)); }
  return JSON.parse(r.stdout);
}

const WORDS = fromPhp('words');
export const tick = () => new Promise((r) => setTimeout(r, 0));
export async function settle(n = 12) { for (let i = 0; i < n; i++) { await tick(); } }

/**
 * A page of the app. `data` is what the page was handed (zschVisits); `routes` answers requests: a path or
 * 'POST /path' (a trailing * matches the rest), or an admin-ajax action, each to an answer or a function of the request.
 * With `app`, the page stands in the platform's shell with that app open over Home, and Back goes where the shell sends it.
 */
export function page({ data = {}, routes = {}, now = '2026-11-25T15:00:00Z', width = 1000, globals = {}, html: body = '', app = '' } = {}) {
  const doc = new El('#document');
  doc.ownerDocument = doc;
  doc.documentElement = new El('html', doc);
  doc.body = new El('body', doc);
  doc.documentElement.appendChild(doc.body);
  doc.documentElement.parentNode = null;
  doc.activeElement = doc.body;
  doc.hidden = false;
  doc.createElement = (t) => new El(t, doc);
  doc.createElementNS = (ns, t) => new El(t, doc);
  doc.createTextNode = (s) => new Text_(s);
  doc.getElementById = (id) => doc.documentElement.all().find((e) => e.id === id) || null;
  doc.querySelectorAll = (s) => doc.documentElement.querySelectorAll(s);
  doc.querySelector = (s) => doc.documentElement.querySelector(s);
  doc.contains = (n) => doc.documentElement.contains(n);
  parse(body, doc).forEach((n) => doc.body.appendChild(n));

  const asked = [], told = [], timers = new Map();
  let seq = 0;
  const answer = async (url, opts) => {
    const u = new URL(url, 'https://app.example.com');
    let path = u.pathname + u.search, ask;
    if (u.pathname.endsWith('admin-ajax.php')) {
      const f = {};
      for (const [k, v] of opts.body.entries()) { if (k.endsWith('[]')) { (f[k.slice(0, -2)] = f[k.slice(0, -2)] || []).push(v); } else { f[k] = v; } }
      ask = { action: f.action, fields: f, method: 'POST' };
      path = f.action;
    } else {
      path = path.replace(/^.*\/scheduler(?=\/)/, '');
      ask = { path, method: opts.method, body: opts.body ? JSON.parse(opts.body) : null, nonce: (opts.headers || {})['X-WP-Nonce'] };
    }
    asked.push(ask);
    const keys = [(opts.method === 'GET' ? '' : opts.method + ' ') + path, (opts.method === 'GET' ? '' : opts.method + ' ') + path.split('?')[0]];
    const key = Object.keys(routes).find((k) => keys.includes(k)) || Object.keys(routes).find((k) => k.endsWith('*') && keys[0].startsWith(k.slice(0, -1)));
    let a = key ? routes[key] : { success: false, error: 'no route ' + keys[0] };
    if (typeof a === 'function') { a = await a(ask, asked); }
    if (a instanceof Error) { throw a; }
    const status = (a && a.__status) || 200;
    const text = JSON.stringify(ask.action && !(a && 'success' in a && 'data' in a) ? { success: true, data: a } : a);
    return { status, ok: status < 400, text: async () => text, json: async () => JSON.parse(text) };
  };

  const past = [null];   // the page's entries in the history, by their state; `here` is the one it stands on
  let here = 0;
  const hear = (t, e) => (win.on[t] || []).slice().forEach((f) => f(e));

  const RealDate = Date;
  const at = new RealDate(now).getTime();
  class PageDate extends RealDate { constructor(...a) { if (a.length) { super(...a); } else { super(at); } } static now() { return at; } }

  const win = {
    document: doc, console, Intl, Promise, JSON, Math, Number, String, Object, Array, RegExp, Error, URL, URLSearchParams, Date: PageDate, FormData, isFinite, parseInt, parseFloat, isNaN,
    encodeURIComponent, decodeURIComponent, CustomEvent: Event_, Event: Event_, crypto: { randomUUID: () => 'key-' + (++seq) },
    fetch: answer, innerWidth: width, innerHeight: 800, location: { href: 'https://app.example.com/', search: '', pathname: '/' },
    history: {
      get state() { return past[here]; }, get length() { return past.length; },
      pushState(s) { past.length = here + 1; past.push(s); here++; }, replaceState(s) { past[here] = s; },
      back() { setTimeout(() => { if (here > 0) { here--; } else { self.left = true; } hear('popstate', { type: 'popstate', state: past[here] }); }, 0); },
    },
    localStorage: { getItem: () => null, setItem: () => {}, removeItem: () => {} }, sessionStorage: { getItem: () => null, setItem: () => {}, removeItem: () => {} },
    navigator: { userAgent: 'test', platform: 'test' }, matchMedia: () => ({ matches: false, addEventListener() {}, addListener() {} }),
    getComputedStyle: () => ({ color: '', position: 'static', getPropertyValue: () => '' }),
    requestAnimationFrame: (f) => setTimeout(f, 0),
    // Short waits are real and quick; long ones run when a test says the time has passed.
    setTimeout: (f, ms = 0) => { if (ms <= 700) { return setTimeout(f, 0); } const id = -(++seq); timers.set(id, { f, ms }); return id; },
    clearTimeout: (id) => { if (timers.has(id)) { timers.delete(id); } else { clearTimeout(id); } },
    setInterval: () => 0, clearInterval: () => {},
    on: {}, addEventListener(t, f) { (this.on[t] = this.on[t] || []).push(f); }, removeEventListener(t, f) { this.on[t] = (this.on[t] || []).filter((x) => x !== f); }, dispatchEvent() { return true; },
    zschVisits: { words: WORDS, me: 3, tz: 'America/New_York', home: 'https://app.example.com/', restUrl: 'https://app.example.com/wp-json/zorderz/v1/scheduler', nonce: 'fresh', pv: '', pvNonce: '',
      times: { first: 360, last: 1140, step: 30, usual: 480 }, clock: '12', day_first: '', locale: 'en-US',
      kinds: { install: { label: 'Install', book: 'Book install' }, visit: { label: 'Estimate visit', book: 'Book a visit' } }, ...data },
    zdzData: { ajaxUrl: 'https://app.example.com/wp-admin/admin-ajax.php' },
    ...globals,
  };
  win.window = win;
  if (app) {
    win.Bridge = {
      currentApp: { id: app }, docOpen: false, _skipPops: 0, closeDoc() {},
      closeApp(fromPop) {
        const was = this.currentApp;
        doc.dispatchEvent(new Event_('zdz_app_blur', { bubbles: true, detail: { appId: was && was.id, container: doc.body } }));
        this.currentApp = null;
        if (fromPop !== true && past[here] && past[here].zdzApp) { this._skipPops++; win.history.back(); }
      },
      /** Another app opened over this one, or this one again: its entry takes the place of the one that is there. */
      open(id) {
        const over = !!this.currentApp, one = { appId: this.currentApp && this.currentApp.id, container: doc.body };
        if (over) { this.currentApp = null; doc.dispatchEvent(new Event_('zdz_app_blur', { bubbles: true, detail: one })); }
        this.currentApp = { id };
        if (over && past[here] && past[here].zdzApp) { past[here] = { zdzApp: id, zdzFocus: 1 }; } else { win.history.pushState({ zdzApp: id, zdzFocus: 1 }); }
        if (id === app) { doc.dispatchEvent(new Event_('zdz_app_focus', { bubbles: true, detail: { appId: id, container: doc.body } })); }
      },
    };
    past.push({ zdzApp: app, zdzFocus: 1 });
    here = 1;
  }
  vm.createContext(win);
  if (app) { win.addEventListener('popstate', vm.runInContext('(' + SHELL_BACK + ')', win)); }
  ['zsch_booked', 'zsch_booking_cancelled', 'zdz:schedule-changed'].forEach((n) => doc.addEventListener(n, (e) => told.push({ name: n, detail: e.detail })));

  const self = {
    win, doc, asked, told, routes,
    run(...files) { files.forEach((f) => vm.runInContext(f === 'kit' ? read('zorderz/assets/js/zdz-kit.js') : read('zorderz-apps/apps/scheduler/assets/js/' + f), win, { filename: f })); return self; },
    $: (s) => doc.querySelector(s), $$: (s) => doc.querySelectorAll(s),
    /** Everything on the page that can be read, one space between pieces. */
    text: (e = doc.body) => {
      const out = [];
      (function walk(n) { if (n instanceof Text_) { out.push(n.data); } else if (!n.hidden) { n.childNodes.forEach(walk); } }(e));
      return out.join(' ').replace(/\s+/g, ' ').trim();
    },
    async press(e) {
      const b = typeof e === 'string' ? doc.querySelector(e) : e;
      if (!b) { throw new Error('nothing to press: ' + e); }
      b.click();
      await settle();
    },
    async type(e, v) { const i = typeof e === 'string' ? doc.querySelector(e) : e; i.value = v; i.dispatchEvent(new Event_('input', { bubbles: true })); i.dispatchEvent(new Event_('change', { bubbles: true })); await settle(); },
    /** Let the long timers of up to `ms` run. */
    async pass(ms) { for (const [id, x] of [...timers]) { if (x.ms <= ms) { timers.delete(id); x.f(); } } await settle(); },
    async key(k) { doc.dispatchEvent(new Event_('keydown', { key: k, bubbles: true })); await settle(); },
    async fire(type, init = {}, on = doc) { on.dispatchEvent(new Event_(type, { bubbles: true, ...init })); await settle(); },
    async resize(w) { win.innerWidth = w; (win.on.resize || []).forEach((f) => f()); await settle(); },
    last: () => asked[asked.length - 1],
    /** The browser's or the phone's own Back. */
    async back() { win.history.back(); await settle(); },
    /** What Back would go through, the newest last: an app's id, "sheet" for a layer of the page, "home". */
    entries: () => past.slice(0, here + 1).map((s) => (s && s.zdzSheet ? 'sheet' : (s && s.zdzApp) || 'home')),
    left: false,
  };
  return self;
}
