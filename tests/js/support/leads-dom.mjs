/**
 * What the Leads page script runs on in a test: a small document, a clock the test moves by hand, and a server that
 * answers from a table. Node only, no packages.
 *
 *   const page = bootLeads({ data, answers });   // the widget's own markup, from app.php, with its script running on it
 *   await page.settle();                         // every answer that is due has arrived
 *   page.$('#zl-lg'), page.click('.zl-lg-row'), await page.tick(3000), page.posts
 *
 * The document knows what the script uses and no more: tags, attributes, classes, simple selectors, bubbling events.
 */
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const APP = fileURLToPath(new URL('../../../zorderz-apps/apps/leads/', import.meta.url));
const VOID = new Set(['input', 'br', 'img', 'hr', 'meta', 'link', 'path', 'circle', 'polyline', 'line', 'rect']);
const ENTITIES = { amp: '&', lt: '<', gt: '>', quot: '"', '#039': "'", '#39': "'", times: '×', hellip: '…', '#9654': '▶', nbsp: ' ' };
const decode = s => s.replace(/&(#?\w+);/g, (m, e) => (e in ENTITIES ? ENTITIES[e] : m));
const encode = s => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

class Text {
  constructor(text) { this.text = text; this.parentNode = null; }
  get textContent() { return this.text; }
}

class Element {
  constructor(tag, doc) {
    this.tagName = tag.toUpperCase();
    this.doc = doc;
    this.attrs = new Map();
    this.childNodes = [];
    this.parentNode = null;
    this.listeners = {};
    this.style = {};
    this.scrollTop = 0;
    const el = this;
    this.classList = {
      list: () => (el.getAttribute('class') || '').split(/\s+/).filter(Boolean),
      contains: c => this.classList.list().includes(c),
      add: (...cs) => { el.setAttribute('class', [...new Set([...this.classList.list(), ...cs])].join(' ')); },
      remove: (...cs) => { el.setAttribute('class', this.classList.list().filter(c => !cs.includes(c)).join(' ')); },
      toggle: (c, on = !this.classList.contains(c)) => { this.classList[on ? 'add' : 'remove'](c); return on; },
    };
    const name = k => 'data-' + String(k).replace(/[A-Z]/g, c => '-' + c.toLowerCase());
    this.dataset = new Proxy({}, {
      get: (_, k) => el.getAttribute(name(k)) ?? undefined,
      set: (_, k, v) => { el.setAttribute(name(k), v); return true; },
      deleteProperty: (_, k) => { el.removeAttribute(name(k)); return true; },
    });
  }
  getAttribute(k) { return this.attrs.has(k) ? this.attrs.get(k) : null; }
  setAttribute(k, v) { this.attrs.set(k, String(v)); if (k === 'style') { this.readStyle(v); } }
  hasAttribute(k) { return this.attrs.has(k); }
  removeAttribute(k) { this.attrs.delete(k); }
  readStyle(text) { for (const part of String(text).split(';')) { const [k, v] = part.split(':'); if (v) { this.style[k.trim().replace(/-(\w)/g, (_, c) => c.toUpperCase())] = v.trim(); } } }
  get id() { return this.getAttribute('id') || ''; }
  set id(v) { this.setAttribute('id', v); }
  get className() { return this.getAttribute('class') || ''; }
  set className(v) { this.setAttribute('class', v); }
  flag(k, v) { if (v) { this.setAttribute(k, ''); } else { this.removeAttribute(k); } }
  get hidden() { return this.hasAttribute('hidden'); }
  set hidden(v) { this.flag('hidden', v); }
  get disabled() { return this.hasAttribute('disabled'); }
  set disabled(v) { this.flag('disabled', v); }
  get readOnly() { return this.hasAttribute('readonly'); }
  set readOnly(v) { this.flag('readonly', v); }
  get checked() { return this.on ?? this.hasAttribute('checked'); }
  set checked(v) { this.on = !!v; }
  get options() { return this.querySelectorAll('option'); }
  get value() {
    if (this.tagName === 'SELECT') {
      const o = this.options.find(x => x === this.chosen) || this.options.find(x => x.hasAttribute('selected')) || this.options[0];
      return o ? (o.getAttribute('value') ?? o.textContent) : '';
    }
    return this.typed ?? (this.tagName === 'TEXTAREA' ? this.textContent : this.getAttribute('value') || '');
  }
  set value(v) {
    if (this.tagName === 'SELECT') { this.chosen = this.options.find(o => o.value === String(v)); } else if (this.tagName === 'OPTION') { this.setAttribute('value', v); } else { this.typed = String(v); }
  }
  get children() { return this.childNodes.filter(n => n instanceof Element); }
  get firstChild() { return this.childNodes[0] || null; }
  get nextSibling() { const s = this.parentNode ? this.parentNode.childNodes : []; return s[s.indexOf(this) + 1] || null; }
  get isConnected() { for (let n = this; n; n = n.parentNode) { if (n === this.doc.body) { return true; } } return false; }
  get textContent() { return this.childNodes.map(n => n.textContent).join(''); }
  set textContent(v) { this.childNodes.forEach(n => { n.parentNode = null; }); this.childNodes = []; if (String(v) !== '') { this.appendChild(new Text(String(v))); } }
  get innerHTML() { return this.childNodes.map(n => (n instanceof Text ? encode(n.text) : n.outerHTML)).join(''); }
  set innerHTML(html) { this.textContent = ''; parse(String(html), this.doc).forEach(n => this.appendChild(n)); }
  get outerHTML() {
    const t = this.tagName.toLowerCase();
    return '<' + t + [...this.attrs].map(([k, v]) => ` ${k}="${encode(v)}"`).join('') + '>' + (VOID.has(t) ? '' : this.innerHTML + `</${t}>`);
  }
  insertAdjacentHTML(where, html) {
    const nodes = parse(html, this.doc);
    if (where === 'afterbegin') { nodes.reverse().forEach(n => this.insertBefore(n, this.firstChild)); } else { nodes.forEach(n => this.appendChild(n)); }
  }
  insertBefore(node, before) {
    if (node.parentNode) { node.parentNode.removeChild(node); }
    const i = before ? this.childNodes.indexOf(before) : -1;
    this.childNodes.splice(i < 0 ? this.childNodes.length : i, 0, node);
    node.parentNode = this;
    return node;
  }
  appendChild(node) { return this.insertBefore(node, null); }
  removeChild(node) { this.childNodes = this.childNodes.filter(n => n !== node); node.parentNode = null; return node; }
  contains(node) { for (let n = node; n; n = n.parentNode) { if (n === this) { return true; } } return false; }
  walk(out = []) { for (const c of this.children) { out.push(c); c.walk(out); } return out; }
  matches(selector) { return selector.split(',').some(s => matchesOne(this, s.trim(), null)); }
  closest(selector) { for (let n = this; n instanceof Element; n = n.parentNode) { if (n.matches(selector)) { return n; } } return null; }
  querySelectorAll(selector) {
    const parts = selector.split(',').map(s => s.trim());
    return this.walk().filter(el => parts.some(s => matchesOne(el, s, this)));
  }
  querySelector(selector) { return this.querySelectorAll(selector)[0] || null; }
  addEventListener(type, fn) { (this.listeners[type] ||= []).push(fn); }
  removeEventListener(type, fn) { this.listeners[type] = (this.listeners[type] || []).filter(f => f !== fn); }
  dispatchEvent(event) {
    event.target ||= this;
    for (let n = this; n; n = n.parentNode || (n === this.doc.body ? this.doc : null)) {
      const own = event.type === 'click' && typeof n.onclick === 'function' ? [n.onclick] : [];
      for (const fn of [...own, ...((n.listeners || {})[event.type] || [])]) { fn.call(n, event); }
      if (event.stopped || !event.bubbles) { break; }
    }
    return !event.defaultPrevented;
  }
  /** A press: nothing happens on a button that is held. */
  click() { if (!this.disabled) { this.dispatchEvent(event('click')); } }
  focus() { this.doc.activeElement = this; }
  scrollIntoView(o) { this.doc.scrolls.push((this.id || this.className.split(' ')[0]) + ':' + ((o && o.block) || '')); }
  getBoundingClientRect() { return { width: 100, height: 44 }; }
  /** One box, or none when it or what holds it is not shown. */
  getClientRects() { for (let n = this; n instanceof Element; n = n.parentNode) { if (n.hidden || n.style.display === 'none') { return []; } } return this.isConnected ? [this.getBoundingClientRect()] : []; }
}

export function event(type, more = {}) {
  return Object.assign({ type, bubbles: true, defaultPrevented: false, stopped: false, preventDefault() { this.defaultPrevented = true; }, stopPropagation() { this.stopped = true; } }, more);
}

/** One simple selector chain ("#a .b[c="d"]", ":scope > .e") against an element. */
function matchesOne(el, selector, scope) {
  const steps = selector.replace(/\s*>\s*/g, ' >').split(/\s+/);
  const last = steps.pop();
  const direct = last.startsWith('>');
  if (!simple(el, direct ? last.slice(1) : last, scope)) { return false; }
  if (!steps.length) { return true; }
  const rest = steps.join(' ').replace(/ >/g, ' > ');
  for (let p = el.parentNode; p instanceof Element; p = p.parentNode) {
    if (matchesOne(p, rest, scope)) { return true; }
    if (direct) { return false; }
  }
  return false;
}
function simple(el, s, scope) {
  if (s === ':scope') { return el === scope; }
  const re = /([#.]?)([\w-]+)|\[([\w-]+)(?:="([^"]*)")?\]/g;
  let m, all = '';
  while ((m = re.exec(s))) {
    all += m[0];
    if (m[3] !== undefined) { if (!el.hasAttribute(m[3]) || (m[4] !== undefined && el.getAttribute(m[3]) !== m[4])) { return false; } }
    else if (m[1] === '#') { if (el.id !== m[2]) { return false; } }
    else if (m[1] === '.') { if (!el.classList.contains(m[2])) { return false; } }
    else if (el.tagName !== m[2].toUpperCase()) { return false; }
  }
  if (all !== s) { throw new Error('This little document does not know the selector ' + s); }
  return true;
}

function parse(html, doc) {
  const root = new Element('root', doc), stack = [root];
  const re = /<!--[\s\S]*?-->|<\/([\w-]+)\s*>|<([\w-]+)((?:\s+[\w:-]+(?:\s*=\s*(?:"[^"]*"|'[^']*'|[^\s"'=<>`]+))?)*)\s*(\/?)>|([^<]+|<)/g;
  let m;
  while ((m = re.exec(html))) {
    const top = stack[stack.length - 1];
    if (m[1]) {
      const i = stack.map(e => e.tagName).lastIndexOf(m[1].toUpperCase());
      if (i > 0) { stack.length = i; }
    } else if (m[2]) {
      const el = new Element(m[2], doc);
      for (const a of m[3].matchAll(/([\w:-]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'=<>`]+)))?/g)) { el.setAttribute(a[1], decode(a[2] ?? a[3] ?? a[4] ?? '')); }
      top.appendChild(el);
      if (!m[4] && !VOID.has(m[2].toLowerCase())) { stack.push(el); }
    } else if (m[5]) {
      top.appendChild(new Text(decode(m[5])));
    }
  }
  const out = root.childNodes;
  out.forEach(n => { n.parentNode = null; });
  return out;
}

/** The widget's markup as app.php prints it, with the PHP taken out. */
function markup() {
  const php = readFileSync(APP + 'app.php', 'utf8');
  const from = php.indexOf('<div class="zl-w" id="zl-widget-wrap"');
  const to = php.indexOf('<?php if ( $show_team_leads ) : ?>', from);
  return php.slice(from, to).replace(/<\?php[\s\S]*?\?>/g, '') + '</div>';
}

/** What wp_localize_script() does to the top level: true is "1", false is "", a number is text; the rest is kept. */
export function localize(data) {
  return Object.fromEntries(Object.entries(data).map(([k, v]) => [k, v === null || typeof v === 'object' ? v : v === true ? '1' : v === false ? '' : String(v)]));
}

/**
 * The page. `data`: what the server localizes. `answers[action]`: the reply's data, or a function (fields, n) giving it, or
 * { fail: 'words' } (refused), { http: 403, said: 'words' } (an HTTP error, with or without words), { gone: true } (no
 * connection), { hold: true } (no answer until page.release()).
 */
export function bootLeads({ data = {}, answers = {}, zdzData = { locale: 'en-US', currencySign: '$' } } = {}) {
  const doc = { listeners: {}, scrolls: [], readyState: 'complete', visibilityState: 'visible', activeElement: null };
  Object.assign(doc, {
    createElement: t => new Element(t, doc),
    getElementById: id => doc.body.walk().find(e => e.id === id) || null,
    querySelector: s => doc.body.querySelector(s),
    querySelectorAll: s => doc.body.querySelectorAll(s),
    addEventListener: (t, fn) => { (doc.listeners[t] ||= []).push(fn); },
    removeEventListener: (t, fn) => { doc.listeners[t] = (doc.listeners[t] || []).filter(f => f !== fn); },
    dispatchEvent: e => { (doc.listeners[e.type] || []).forEach(fn => fn.call(doc, e)); return !e.defaultPrevented; },
  });
  doc.body = new Element('body', doc);
  doc.body.innerHTML = '<div class="dash-widget-container" data-app-id="leads">' + markup() + '</div>';

  let now = 0, nextId = 1;
  const timers = new Map(), posts = [], held = [];
  const later = (fn, ms, every) => { timers.set(nextId, { at: now + (ms || 0), fn, every }); return nextId++; };
  class Form { constructor() { this.fields = {}; } append(k, v) { this.fields[k] = String(v); } }
  const reply = (post, a) => {
    if (a && a.gone) { return Promise.reject(new Error('Failed to fetch')); }
    if (a && a.http) { return Promise.resolve({ ok: false, status: a.http, statusText: 'Refused', json: () => Promise.resolve(a.said === undefined ? -1 : { success: false, data: a.said }) }); }
    const body = a && a.fail !== undefined ? { success: false, data: a.fail } : { success: true, data: a === undefined ? {} : a };
    return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve(JSON.parse(JSON.stringify(body))) });
  };
  const answer = post => {
    const n = posts.filter(p => p.action === post.action).length, a = answers[post.action];
    return typeof a === 'function' ? a(post, n) : a;
  };
  const fetch = (url, opts) => {
    const post = { ...opts.body.fields };
    posts.push(post);
    const a = answer(post);
    if (a && a.hold) { return new Promise((ok, no) => held.push(() => reply(post, a.then).then(ok, no))); }
    return reply(post, a);
  };
  const onWindow = {};
  const window = { matchMedia: () => ({ matches: true }), zdzData, addEventListener: (t, fn) => { (onWindow[t] ||= []).push(fn); }, getComputedStyle: () => ({ visibility: 'visible' }) };
  const zl = window.zlWidgetData = localize({ ajaxurl: '/ajax', nonce: 'n', version: '1', features: [], salespeople: [], lookback: [], spCode: '', teamLeads: null, userId: 1, isLeadAdmin: false, pv: false, jobs: true, ...data });
  const names = ['window', 'document', 'zlWidgetData', 'fetch', 'FormData', 'AbortController', 'setTimeout', 'setInterval', 'clearTimeout', 'clearInterval', 'requestAnimationFrame', 'alert'];
  const clear = id => { timers.delete(id); };
  new Function(...names, readFileSync(APP + 'assets/js/widget.js', 'utf8'))(
    window, doc, zl, fetch, Form, undefined, later, (fn, ms) => later(fn, ms, ms), clear, clear, fn => later(fn, 0), w => { throw new Error('alert: ' + w); });

  /** Every answer that is due has arrived (a hold is not due). */
  const settle = async () => { for (let i = 0; i < 200; i++) { await Promise.resolve(); } };
  const page = {
    doc, posts, settle, window,
    $: s => doc.querySelector(s),
    $$: s => doc.querySelectorAll(s),
    text: s => { const e = doc.querySelector(s); return e ? e.textContent.replace(/\s+/g, ' ').trim() : null; },
    sent: action => posts.filter(p => p.action === action),
    /** Press the first match, and let the answers come. */
    click: async s => { const e = doc.querySelector(s); if (!e) { throw new Error('Nothing to press at ' + s); } e.click(); await settle(); },
    type: (s, v) => { const e = doc.querySelector(s); e.value = v; e.dispatchEvent(event('input')); },
    /** The page is put out of sight, as by another tab or app; or it goes ('pagehide'). */
    hide: () => { doc.visibilityState = 'hidden'; doc.dispatchEvent(event('visibilitychange')); },
    show: () => { doc.visibilityState = 'visible'; doc.dispatchEvent(event('visibilitychange')); },
    leave: () => { (onWindow.pagehide || []).forEach(fn => fn(event('pagehide'))); },
    choose: async (s, v) => { const e = doc.querySelector(s); if (e.getAttribute('type') === 'checkbox') { e.checked = v; } else { e.value = v; } e.dispatchEvent(event('change')); await settle(); },
    launch: async detail => { doc.dispatchEvent(event('zdz_app_launch', { detail })); await settle(); },
    /** Move the clock, running what falls due on the way. */
    tick: async ms => {
      for (const end = now + ms; ;) {
        const due = [...timers].filter(([, t]) => t.at <= end).sort((a, b) => a[1].at - b[1].at)[0];
        if (!due) { now = end; break; }
        const [id, t] = due;
        now = t.at;
        if (t.every) { t.at += t.every; } else { timers.delete(id); }
        t.fn();
        await settle();
      }
      await settle();
    },
    release: async () => { held.splice(0).forEach(go => go()); await settle(); },
    set: (action, a) => { answers[action] = a; },
  };
  return page;
}
