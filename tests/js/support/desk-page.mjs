/*
 * A small stand-in page for the Document desk's script, and a made-up desk server behind it, so the tests press the
 * script's own buttons and read what it says and sends. Node only, no packages. Loaded by the desk-*.test.mjs files.
 *
 * The page holds what desk.js and the kit ask of a browser: elements with text, attributes, values and focus, bubbling
 * events, the selectors they use (tag, .class, [attribute], a descendant, a list), session storage, and a clock that only
 * moves when a test moves it. Nothing is laid out. The real kit (zdz-kit.js) runs in it, so requests, money and dates
 * are the app's own.
 */
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

export const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..', '..');
export const read = (rel) => fs.readFileSync(path.join(ROOT, rel), 'utf8');
export const DESK = read('zorderz-apps/apps/estimate/assets/js/desk.js');
/** The Admin panel's part about the sealed history, in a file of its own. */
export const DESK_HISTORY = read('zorderz-apps/apps/estimate/assets/js/desk-history.js');
const KIT = read('zorderz/assets/js/zdz-kit.js');

/* ------------------------------------------------------------------ the page */

class Text {
  constructor(t) { this.textContent = String(t); this.parentNode = null; }
}

class Ev {
  constructor(type, more = {}) { Object.assign(this, { bubbles: false, defaultPrevented: false, target: null }, more); this.type = type; }
  preventDefault() { this.defaultPrevented = true; }
  stopPropagation() { this.stopped = true; }
}

class Listens {
  constructor() { this.heard = []; }
  addEventListener(type, fn) { this.heard.push([type, fn]); }
  removeEventListener(type, fn) { this.heard = this.heard.filter((h) => !(h[0] === type && h[1] === fn)); }
  dispatchEvent(ev) {
    ev.target = ev.target || this;
    for (let n = this; n && !ev.stopped; n = ev.bubbles ? n.parentNode : null) {
      if (n.heard) { n.heard.filter((h) => h[0] === ev.type).forEach((h) => h[1].call(n, ev)); }
    }
    return !ev.defaultPrevented;
  }
}

class Element extends Listens {
  constructor(tag, doc) {
    super();
    Object.assign(this, { tagName: tag.toUpperCase(), doc, childNodes: [], parentNode: null, attrs: {}, hidden: false, closed: false, checked: false, readOnly: false, scrollTop: 0, offsetHeight: 0 });
    this.style = { setProperty() {}, removeProperty() {} };
    this.typed = '';
    this.className = '';
  }
  get disabled() { return this.closed; }
  set disabled(v) { this.closed = !!v; if (v && this.doc.activeElement === this) { this.doc.activeElement = this.doc.body; } }   // the keyboard's place falls off it
  get id() { return this.attrs.id || ''; }
  set id(v) { this.attrs.id = String(v); }
  get min() { return this.attrs.min || ''; }
  set min(v) { this.attrs.min = String(v); }
  get max() { return this.attrs.max || ''; }
  set max(v) { this.attrs.max = String(v); }
  get children() { return this.childNodes.filter((n) => n instanceof Element); }
  get options() { return this.children; }
  get firstChild() { return this.childNodes[0] || null; }
  get lastChild() { return this.childNodes[this.childNodes.length - 1] || null; }
  get isConnected() { let n = this; while (n.parentNode) { n = n.parentNode; } return n === this.doc.documentElement; }
  contains(n) { for (; n; n = n.parentNode) { if (n === this) { return true; } } return false; }
  insertBefore(n, ref) {
    if (n.parentNode) { n.parentNode.removeChild(n); }
    const at = ref ? this.childNodes.indexOf(ref) : -1;
    if (at < 0) { this.childNodes.push(n); } else { this.childNodes.splice(at, 0, n); }
    n.parentNode = this;
    return n;
  }
  appendChild(n) { return this.insertBefore(n, null); }
  removeChild(n) {
    const at = this.childNodes.indexOf(n);
    if (at < 0) { throw new Error('not a child'); }
    if (n.contains && n.contains(this.doc.activeElement)) { this.doc.activeElement = this.doc.body; }   // as a browser does
    this.childNodes.splice(at, 1);
    n.parentNode = null;
    return n;
  }
  get textContent() { return this.childNodes.map((n) => n.textContent).join(''); }
  set textContent(t) { while (this.firstChild) { this.removeChild(this.firstChild); } if (String(t) !== '') { this.appendChild(new Text(t)); } }
  /** Only the kit's loader writes HTML: its words are kept, its tags are not. */
  set innerHTML(h) { this.textContent = ''; if (h) { const d = new Element('div', this.doc); d.textContent = String(h).replace(/<[^>]*>/g, ''); this.appendChild(d); } }
  setAttribute(k, v) { this.attrs[k] = String(v); if (k === 'readonly') { this.readOnly = true; } }
  getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; }
  removeAttribute(k) { delete this.attrs[k]; }
  get classList() {
    const set = () => new Set(this.className.split(/\s+/).filter(Boolean)), put = (s) => { this.className = [...s].join(' '); };
    return { add: (...c) => { const s = set(); c.forEach((x) => s.add(x)); put(s); }, remove: (...c) => { const s = set(); c.forEach((x) => s.delete(x)); put(s); }, contains: (c) => set().has(c) };
  }
  get value() {
    if (this.tagName === 'SELECT') { return this.children.some((o) => o.value === this.typed) ? this.typed : (this.children[0] ? this.children[0].value : ''); }
    return this.typed;
  }
  set value(v) { this.typed = String(v); }
  get selectionStart() { return this.sel ? this.sel[0] : this.typed.length; }
  get selectionEnd() { return this.sel ? this.sel[1] : this.typed.length; }
  setSelectionRange(a, b) { this.sel = [a, b]; }
  focus() {
    if (this.disabled || !this.isConnected || this.doc.activeElement === this) { return; }
    const was = this.doc.activeElement;
    this.doc.activeElement = this;
    if (was && was.dispatchEvent) { was.dispatchEvent(new Ev('blur')); }
  }
  click() { if (!this.disabled) { this.dispatchEvent(new Ev('click', { bubbles: true })); } }
  matches(sel) {
    const m = /^([a-z0-9]+)?((?:\.[\w-]+)*)((?:\[[^\]]+\])*)$/i.exec(sel);
    if (!m) { throw new Error('selector not known here: ' + sel); }
    return (!m[1] || this.tagName === m[1].toUpperCase()) && m[2].split('.').filter(Boolean).every((c) => this.classList.contains(c))
      && (m[3].match(/\[[^\]]+\]/g) || []).every((a) => { const p = /^\[([\w-]+)(?:="([^"]*)")?\]$/.exec(a); return p[2] === undefined ? p[1] in this.attrs : this.attrs[p[1]] === p[2]; });
  }
  querySelectorAll(list) {
    const found = [];
    const walk = (n) => n.children.forEach((c) => { found.push(c); walk(c); });
    walk(this);
    return found.filter((n) => list.split(',').some((sel) => {
      const parts = sel.trim().split(/\s+/);
      if (!n.matches(parts.pop())) { return false; }
      let up = n.parentNode;
      while (parts.length) { const want = parts.pop(); while (up && !(up instanceof Element && up.matches(want))) { up = up.parentNode; } if (!up) { return false; } up = up.parentNode; }
      return true;
    }));
  }
  querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
}

/* ------------------------------------------------------------------ the page with the desk on it */

/** The contract's zest_desk_boot, for one administrator of a made-up business with a billing system. */
export const boot = (more = {}) => Object.assign({
  me: { id: 7, name: 'Alex', initials: 'AX', admin: true, sees_all: true }, configured: true, catchup_on: false, today: '2026-12-22', terms_default: 'Due upon completion',
  business: { name: 'Example Co', lines: [] }, logo: '', people: [{ uid: 7, name: 'Alex', initials: 'AX', paren: '' }, { uid: 8, name: 'Jordan', initials: 'JD', paren: '' }], me_for: 7, earlier: true, codes: ['AX', 'JD', 'SM'],
  billing: { connected: true, name: 'Example Books' }, temporary: true, currency: 'USD',
  pay_methods: [{ key: 'phone', label: 'Phone', number: false }, { key: 'check', label: 'Check', number: true }, { key: 'cash', label: 'Cash', number: false }],
  reference: { write: '{postal}-{category}', sep: '-', words: [['repair', 'RP'], ['visit', 'SV']] },
}, more);

/** One document as zest_desk_get answers it. */
export const doc = (more = {}, answer = {}) => {
  const d = Object.assign({
    id: 'd_' + 'a'.repeat(20), kind: 'estimate', number: 'DESK-E-1222-ABCD', linked: false, version: 1, status: 'draft', fb_state: 'waiting', fb_number: '', editable: true, temporary: true,
    customer: { name: 'Sam Example', first: 'Sam', last: 'Example', company: '', email: 'sam@example.com', phone: '555-0100', phone_home: '', phone_work: '', fax: '', street: '1 First Street', street2: '', city: 'Springfield', state: 'ST', zip: '12345',
      country: '', ship_street: '', ship_street2: '', ship_city: '', ship_state: '', ship_zip: '', ship_country: '', tax_no: '', note: '' },
    lines: [{ name: 'Repair visit', description: '', qty: '2', rate: '125.50', amount: '251.00' }], notes: '', terms: 'Due upon completion', reference: '12345-RP', issued: '2026-12-22', due_date: '',
    totals: { subtotal: '251.00', total: '251.00', paid: '0.00', due: '251.00' }, pays: [], emailed_at: '', emailed_count: 0, from_number: '', from_fb: '', can_void: true, approved_at: '', fb_accept: '',
    customer_view: { link: false, since: '', state: '', until: '', next: true, can_off: false, opened: {}, viewed: {}, engaged: {} }, approved_changed: false,
    by: 'Alex', 'for': { uid: 7, name: 'Alex', initials: 'AX', on_list: true }, for_implied: null, salesperson: { uid: 7, name: 'Alex', initials: 'AX', how: 'for' }, fb_client: '', changeable: true, ask_maker: '',
  }, more);
  return Object.assign({ doc: d, paper: { kind: d.kind, number: d.number, issued: d.issued, billed_to: [d.customer.name], ship_to: [], lines: d.lines, totals: d.totals, notes: d.notes, terms: d.terms, money: true, business: null, logo: '' },
    print: d, deposit: { findings: [], blocking: 0, limit: '' }, schedule: { on: false, code: '', message: '' } }, answer);
};

/** The administrators' panel as the contract has it. */
export const admin = (more = {}) => Object.assign({
  configured: true, catchup_on: false, owing_sent: 'off', billing: { connected: true, name: 'Example Books' }, sign_in: { state: 'ok', until: '' }, write_streak: 0,
  stats: { docs: { waiting: 2, sending: 0, done: 3, check: 1, void: 1 }, pays: { waiting: 1, sending: 0, done: 2, check: 0, void: 0 }, oldest_waiting_at: '2026-12-20T10:00:00Z', approved: 1, accept_waiting: 1, accept_failed: 0 },
  check: [], last: null, accepts: [], accept_counts: { approved: 1, waiting: 1, failed: 0 }, pay: [], schedule: { mode: 'off', estimates_mode: 'on', agreements_mode: 'on' },
}, more);

/** A refusal: `throw no('...', 'code', { more })` in a handler. */
export const no = (message, code = '', more = {}) => ({ refused: Object.assign({ message }, code ? { code } : {}, more) });
/** Turned away with a 403 and the server's words, or with WordPress' own bare "-1". */
export const away = (message) => ({ refused: { message }, status: 403, bare: message === '-1' });
/** An answer that never comes: the line drops after the server may have worked. */
export const lost = () => ({ lost: true });
/** An answer a test lets go when it wants to: { wait, open( value ) }. */
export const gate = () => { const g = {}; g.wait = new Promise((r) => { g.open = r; }); return g; };

/**
 * The desk on a page. `handlers`: { action without "zest_desk_": ( args, sent so far of this action ) => data }, on top of
 * a server with nothing on it. Answers { root, sent, toasts, ... } and the helpers a test presses and reads with.
 */
export async function desk(handlers = {}, more = {}) {
  const doc0 = new Listens(), html = Object.assign(new Element('html', doc0), { doc: doc0 });
  const body = new Element('body', doc0), root = new Element('div', doc0);
  Object.assign(doc0, { documentElement: html, body, activeElement: body, readyState: 'complete', createElement: (t) => new Element(t, doc0), createTextNode: (t) => new Text(t),
    getElementById: (id) => html.querySelectorAll('[id="' + id + '"]')[0] || null, querySelector: (s) => html.querySelector(s), querySelectorAll: (s) => html.querySelectorAll(s) });
  html.appendChild(body);
  root.setAttribute('id', 'zest-desk');
  root.setAttribute('data-nonce', 'n0nce');
  root.setAttribute('data-ajax', '/ajax');
  body.appendChild(root);

  const sent = [], toasts = [], stays = [], files = [], store = new Map(Object.entries(more.storage || {}));
  let now = Date.parse(more.now || '2026-12-22T18:00:00Z'), timers = [], ids = 0;
  class Clock extends Date { constructor(...a) { super(...(a.length ? a : [now])); } static now() { return now; } }
  const answers = Object.assign({
    boot: () => boot(more.boot), list: () => ({ docs: [], next: null, unchecked: 0 }), prices: () => ({ guide: null, book: null, items: [] }), admin: () => admin(more.admin),
    admin_preview: () => ({ items: [], more: false }), old_list: () => ({ allowed: true, kind: 'estimate', q: '', rows: [], more: false, capped: false, as_of: '', desk_known: true }),
  }, handlers);
  const win = Object.assign(new Listens(), {
    document: doc0, navigator: {}, console, Date: Clock, Promise, URLSearchParams, Intl, Uint8Array, AbortController, Blob: class { constructor(parts, o) { Object.assign(this, { parts }, o); } },
    crypto: { getRandomValues: (b) => { for (let i = 0; i < b.length; i++) { b[i] = Math.floor(Math.random() * 256); } return b; } }, atob: (s) => Buffer.from(s, 'base64').toString('latin1'),
    URL: { createObjectURL: (b) => { files.push(b); return 'blob:1'; }, revokeObjectURL() {} }, getComputedStyle: () => ({}), matchMedia: () => ({ matches: false, addEventListener() {}, addListener() {} }),
    history: { state: null, pushState() {}, back() {} }, requestAnimationFrame: (f) => { f(); }, MutationObserver: class { observe() {} disconnect() {} },
    sessionStorage: { get length() { return store.size; }, key: (i) => [...store.keys()][i] ?? null, getItem: (k) => (store.has(k) ? store.get(k) : null), setItem: (k, v) => { store.set(k, String(v)); }, removeItem: (k) => { store.delete(k); } },
    setTimeout: (fn, ms = 0) => { timers.push({ id: ++ids, at: now + ms, fn }); return ids; }, clearTimeout: (id) => { timers = timers.filter((t) => t.id !== id); },
    zdzData: Object.assign({ locale: 'en-US', currencySign: '$', l10n: { country: 'US', postcodeLabel: 'ZIP', regionLabel: 'State', hour12: true } }, more.zdzData), zestDesk: { words: more.words || {} }, ZESTDeskOpen: more.openOn || null,
    fetch: async (url, o) => {
      const args = Object.fromEntries(o.body), action = args.action.replace(/^zest_desk_/, '');
      delete args.action;
      sent.push(Object.assign({ do: action }, args));
      const mine = sent.filter((s) => s.do === action).length;
      let r = answers[action] ? await answers[action](args, mine) : no('No such action here: ' + action);
      if (r && r.lost) { throw new TypeError('network'); }
      const ok = !(r && r.refused);
      const status = !ok && r.status ? r.status : 200;
      return { status, ok: status === 200, text: async () => (!ok && r.bare ? '-1' : JSON.stringify(ok ? { success: true, data: r } : { success: false, data: r.refused })) };
    },
  });
  win.window = win;
  win.self = win;
  const ctx = vm.createContext(win);
  if (more.kit !== false) {
    vm.runInContext(KIT, ctx);
    win.ZDZ.ui.toast = (t, o = {}) => { toasts.push([t, o.kind || '']); stays.push(o.duration || 0); return { close() {} }; };
  }
  vm.runInContext(DESK, ctx);
  vm.runInContext(DESK_HISTORY, ctx);

  const page = {
    win, root, body, sent, toasts, stays, files, store, doc: doc0,
    /** Lets every answer that is on its way land. */
    async settle() { for (let i = 0; i < 30; i++) { await new Promise((r) => setImmediate(r)); } return page; },
    /** Moves the clock on, running what was waiting for it. */
    async tick(ms) {
      const end = now + ms;
      for (;;) {
        const next = timers.filter((t) => t.at <= end).sort((a, b) => a.at - b.at || a.id - b.id)[0];
        if (!next) { break; }
        timers = timers.filter((t) => t !== next);
        now = Math.max(now, next.at);
        next.fn();
        await page.settle();
      }
      now = end;
      return page;
    },
    $: (sel) => root.querySelector(sel), $$: (sel) => root.querySelectorAll(sel),
    text: (sel) => { const n = sel ? root.querySelector(sel) : root; return n ? n.textContent.replace(/\u00a0/g, ' ') : null; },
    texts: (sel) => root.querySelectorAll(sel).map((n) => n.textContent.replace(/\u00a0/g, ' ')),
    /** A button by its words (the last one drawn, for a question's own Send now). */
    button(words, within = root) { const b = within.querySelectorAll('button').filter((x) => x.textContent === words); return b[b.length - 1] || null; },
    async press(what) {
      const b = typeof what === 'string' ? page.button(what) : what;
      if (!b) { throw new Error('no button "' + what + '" on: ' + page.text()); }
      b.focus();
      b.click();
      return page.settle();
    },
    /** The box with this label. */
    box(label, within = root) {
      const l = within.querySelectorAll('label').filter((x) => x.textContent === label)[0];
      if (!l) { throw new Error('no box "' + label + '"'); }
      return within.querySelectorAll('[id="' + l.getAttribute('for') + '"]')[0];
    },
    /** Yes or no, never the element itself: a check that fails would print the whole page. */
    has: (sel) => !!root.querySelector(sel), offers: (words) => !!page.button(words), at: (box) => doc0.activeElement === box,
    /** Types into a box (or picks in a list) as a person does. */
    type(box, v) { const b = typeof box === 'string' ? page.box(box) : box; b.value = v; b.dispatchEvent(new Ev('input', { bubbles: true })); b.dispatchEvent(new Ev('change', { bubbles: true })); return b; },
    key(box, key) { const e = new Ev('keydown', { bubbles: true, key }); (typeof box === 'string' ? page.box(box) : box).dispatchEvent(e); return e; },
    /** What was sent of one action: every time, or the last. */
    all: (action) => sent.filter((s) => s.do === action),
    last: (action) => sent.filter((s) => s.do === action).pop(),
    chips: () => root.querySelectorAll('.zest-dk-chip').map((n) => n.textContent.replace(/\u00a0/g, ' ')),
  };
  return page.settle();
}

/** The desk's rules and words without a page: window.ZESTDesk after a boot. */
export async function rules(more = {}, zdzData, words) {
  const p = await desk({}, { boot: more, zdzData, words });
  return Object.assign({ say: p.win.ZESTDesk.say, words: p.win.ZESTDesk.words, page: p, setBoot: (b) => p.win.ZESTDesk.boot(boot(b)) }, p.win.ZESTDesk.rules);
}
