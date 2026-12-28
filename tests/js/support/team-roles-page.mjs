/**
 * A page small enough to read, for the Team Roles page tests: elements as real trees, made from the markup the scripts
 * write; form controls that hold a value; the theme's kit reduced to what the app calls of it; and a server that answers
 * from a table and remembers what it was asked.
 */
import vm from 'node:vm';
import { readFileSync } from 'node:fs';

const ASSETS = new URL('../../../zorderz-apps/apps/team-roles/assets/', import.meta.url).pathname;
const VOID = ['input', 'br', 'hr', 'img'];
const plain = (s) => String(s).replace(/&(amp|lt|gt|quot|#39);/g, (m, k) => ({ amp: '&', lt: '<', gt: '>', quot: '"', '#39': "'" }[k]));

class Text { constructor(t) { this.t = t; this.parentNode = null; } get textContent() { return this.t; } }

class El {
  constructor(doc, tag) { this.doc = doc; this.tagName = tag.toUpperCase(); this.attrs = {}; this.kids = []; this.on = {}; this.style = {}; this.parentNode = null; this._v = null; this._c = null; this.scrollLeft = 0; this.scrollTop = 0; }
  get children() { return this.kids.filter((k) => k instanceof El); }
  get firstChild() { return this.kids[0] || null; }
  get textContent() { return this.kids.map((k) => k.textContent).join(''); }
  set textContent(v) { this.kids = []; if (v !== '') { this.kids.push(Object.assign(new Text(String(v)), { parentNode: this })); } }
  get className() { return this.attrs.class || ''; }
  set className(v) { this.attrs.class = v; }
  get classList() { const l = () => this.className.split(/\s+/).filter(Boolean); return { contains: (x) => l().includes(x), add: (x) => { if (!l().includes(x)) { this.className = [...l(), x].join(' '); } }, remove: (x) => { this.className = l().filter((y) => y !== x).join(' '); } }; }
  get hidden() { return 'hidden' in this.attrs; }
  set hidden(v) { if (v) { this.attrs.hidden = ''; } else { delete this.attrs.hidden; } }
  get type() { return this.attrs.type || ''; }
  get disabled() { return 'disabled' in this.attrs; }
  get checked() { return this._c === null ? 'checked' in this.attrs : this._c; }
  set checked(v) { this._c = !!v; }
  get value() {
    if (this._v !== null) { return this._v; }
    if (this.tagName === 'SELECT') { const o = this.querySelectorAll('option'); return (o.find((x) => 'selected' in x.attrs) || o[0] || { attrs: { value: '' } }).attrs.value; }
    return this.tagName === 'TEXTAREA' ? this.textContent : this.attrs.value || '';
  }
  set value(v) { this._v = String(v); }
  setAttribute(k, v) { this.attrs[k] = String(v); }
  getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; }
  hasAttribute(k) { return k in this.attrs; }
  appendChild(n) { return this.insertBefore(n, null); }
  insertBefore(n, ref) { if (n.parentNode) { n.parentNode.removeChild(n); } this.kids.splice(ref ? this.kids.indexOf(ref) : this.kids.length, 0, n); n.parentNode = this; return n; }
  removeChild(n) { this.kids = this.kids.filter((k) => k !== n); n.parentNode = null; return n; }
  contains(n) { for (let x = n; x; x = x.parentNode) { if (x === this) { return true; } } return false; }
  set innerHTML(html) {
    this.kids = [];
    let at = this;
    for (const m of String(html).matchAll(/<\/([a-z0-9]+)>|<([a-z0-9]+)((?:\s+[a-z-]+(?:="[^"]*")?)*)\s*>|([^<]+)/g)) {
      if (m[1]) { assert(at.tagName === m[1].toUpperCase(), 'closed </' + m[1] + '> inside <' + at.tagName + '>'); at = at.parentNode; } else if (m[4]) { at.kids.push(Object.assign(new Text(plain(m[4])), { parentNode: at })); } else {
        const e = new El(this.doc, m[2]);
        for (const a of m[3].matchAll(/([a-z-]+)(?:="([^"]*)")?/g)) { e.attrs[a[1]] = plain(a[2] || ''); }
        at.appendChild(e);
        if (!VOID.includes(m[2])) { at = e; }
      }
    }
    assert(at === this, 'every element is closed: ' + html.slice(0, 200));
  }
  all() { return this.children.flatMap((c) => [c, ...c.all()]); }
  querySelectorAll(sel) { return this.all().filter((e) => e.matches(sel)); }
  querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
  matches(sel) {
    const one = (e, s) => {
      const parts = [...s.matchAll(/^[a-z][a-z0-9]*|#[\w-]+|\.[\w-]+|\[[\w-]+(?:="[^"]*")?\]/g)].map((x) => x[0]);
      assert(parts.join('') === s, 'a selector this page can read: ' + s);
      return parts.every((p) => {
        if (p[0] === '#') { return e.attrs.id === p.slice(1); }
        if (p[0] === '.') { return e.classList.contains(p.slice(1)); }
        if (p[0] === '[') { const [, k, v] = p.match(/^\[([\w-]+)(?:="([^"]*)")?\]$/); return k in e.attrs && (v === undefined || e.attrs[k] === v); }
        return e.tagName === p.toUpperCase();
      });
    };
    return sel.split(',').some((s) => {
      const parts = s.trim().split(/\s+/);
      if (!one(this, parts.pop())) { return false; }
      for (let e = this.parentNode; e && parts.length; e = e.parentNode) { if (one(e, parts[parts.length - 1])) { parts.pop(); } }
      return !parts.length;
    });
  }
  closest(sel) { for (let e = this; e; e = e.parentNode) { if (e.matches(sel)) { return e; } } return null; }
  addEventListener(t, f) { (this.on[t] = this.on[t] || []).push(f); }
  removeEventListener(t, f) { this.on[t] = (this.on[t] || []).filter((x) => x !== f); }
  fire(t) { for (const f of this.on[t] || []) { f({ type: t, target: this, currentTarget: this, preventDefault() {}, stopPropagation() {} }); } }
  click() { if (!this.disabled) { this.fire('click'); } }
  focus() { this.doc.activeElement = this; }
  getBoundingClientRect() { return { left: 0, top: 0, bottom: 0, width: 0, height: 0 }; }
}
function assert(ok, why) { if (!ok) { throw new Error(why); } }

/** Let everything already promised happen. */
export async function settle() { for (let i = 0; i < 20; i++) { await Promise.resolve(); } }

/**
 * opts: config (window.ZRO_CONFIG), answers { path or action: body => reply }, wide (a wide screen), units ('metric'),
 * start (false: only the vehicles' script, no page).
 */
export function page(opts = {}) {
  const document = new El(null, 'document');
  document.doc = document;
  document.body = document.appendChild(new El(document, 'body'));
  document.documentElement = document.body;
  document.activeElement = document.body;
  document.createElement = (t) => new El(document, t);
  document.getElementById = (id) => document.querySelector('#' + id);
  const asked = [];
  const toasts = [];
  const sheets = [];
  const badges = [];
  const copy = (x) => JSON.parse(JSON.stringify(x === undefined ? null : x));
  const reply = (key, body) => {
    const a = (opts.answers || {})[key];
    return Promise.resolve().then(() => {
      if (a === undefined) { throw new Error('nobody answers ' + key); }
      return copy(typeof a === 'function' ? a(body) : a);
    });
  };
  const ui = {
    rest(path, o = {}) { const p = path.replace(/^zorderz\/v1\/team-roles\//, ''); asked.push({ via: 'rest', path: p, method: o.method || 'GET', body: copy(o.body) }); return reply(p.split('?')[0], o.body); },
    post(url, body, o) { asked.push({ via: 'post', url, body: copy(body), auth: !!(o && o.ajaxAuth) }); return reply(body.action, body); },
    busy: (b, work) => Promise.resolve().then(work),
    toast(msg, o) { toasts.push({ msg, ...(o || {}) }); },
    toastError(e) { toasts.push({ msg: e.message, kind: 'error' }); },
    loadingHtml: (l) => '<p>' + l + '</p>',
    person: (id) => { badges.push(id); return null; },
    ymd: (d) => d.split('-').reverse().join('.'),
    units: () => opts.units || 'us',
    sheet(o) {
      const box = document.createElement('div');
      if (typeof o.body === 'string') { box.innerHTML = o.body; } else { box.appendChild(o.body); }
      document.body.appendChild(box);
      const s = { title: o.title, box, said: ['', ''], status(m, k) { s.said = [m, k]; }, close() { document.body.removeChild(box); if (o.onClose) { o.onClose(); } } };
      sheets.push(s);
      return s;
    },
  };
  const window = { document, ZDZ: { ui }, ZRO_CONFIG: { appId: 'team-roles', restPath: 'zorderz/v1/team-roles/', today: '2026-11-20', ...(opts.config || {}) }, matchMedia: () => ({ matches: !!opts.wide }), addEventListener() {}, removeEventListener() {} };
  const box = vm.createContext({ window, document, Promise, Error, JSON, String, Number, Array, Object, Math, setTimeout, clearTimeout, console });
  const run = (f) => vm.runInContext(readFileSync(ASSETS + f, 'utf8'), box, { filename: f });
  const p = {
    window, document, asked, toasts, sheets, badges,
    vehicles: null,
    root: null,
    text: (e) => { const seen = (n) => (n instanceof Text ? n.t : ' ' + n.kids.map(seen).join('') + ' '); return seen(e || p.root).replace(/\s+/g, ' ').trim(); },
    top: () => sheets[sheets.length - 1],
    sent: () => asked.filter((a) => a.via === 'post' || a.method === 'POST'),
    async press(sel, within) { const b = (within || document).querySelector(sel); assert(b, 'no ' + sel + ' in: ' + p.text(within || document)); b.click(); await settle(); },
    async choose(sel, value, within) { const s = (within || document).querySelector(sel); assert(s, 'no ' + sel); s.value = value; s.fire('change'); await settle(); },
    type(sel, value) { const i = document.querySelector(sel); assert(i, 'no ' + sel); i.value = value; },
  };
  run('vehicles.js');
  p.vehicles = window.ZROVehicles;
  if (opts.start !== false) {
    p.root = document.body.appendChild(document.createElement('div'));
    p.root.setAttribute('id', 'zro-app');
    run('app.js');
  }
  return p;
}
