/**
 * A page small enough to read, for the Notes page tests: elements as real trees of nodes, a selector engine for the
 * selectors Notes uses, the theme's kit reduced to what Notes calls of it, and a server that answers from a table and
 * remembers what it was asked. Text set as textContent is text; only innerHTML makes markup, and the tests look for that.
 */
import vm from 'node:vm';
import { readFileSync } from 'node:fs';
import { spawnSync } from 'node:child_process';

const ROOT = new URL('../../../', import.meta.url).pathname;
const APP = ROOT + 'zorderz-apps/apps/notes/';

/** What the server sends the page (its words and the openings of a reminder), asked of the app's own PHP; null without PHP. alone: for one person. */
export function fromPhp(asks = [], alone = false) {
  const code = `
    define('ABSPATH', '/'); define('ZNOTE_APP_ID', 'zdz-notes');
    function __($s, $d = null) { return $s; } function get_option($k, $d = false) { return $d; } function apply_filters($h, $v = null) { return $v; }
    ${alone ? 'final class ZDZ_Home_Start { public static function alone() { return true; } }' : ''}
    require '${ROOT}zorderz/inc/interface-zdz-app.php';
    foreach (array('pack', 'remind', 'alone', 'app') as $f) { require '${APP}includes/class-znote-' . $f . '.php'; }
    echo json_encode(array('i18n' => ZNOTE_App::words(), 'remind' => ZNOTE_Remind::for_js(),
      'yes' => array_map(array('ZNOTE_Remind', 'is_reminder'), json_decode(stream_get_contents(STDIN), true))));`;
  const r = spawnSync('php', ['-r', code], { input: JSON.stringify(asks), encoding: 'utf8' });
  if (r.error) { return null; }
  if (r.status !== 0) { throw new Error('php: ' + (r.stderr || r.stdout)); }   // PHP is there and the app's own words are not: no reason to pass them over
  return JSON.parse(r.stdout);
}

class Node_ {
  constructor() { this.childNodes = []; this.parentNode = null; }
  get firstChild() { return this.childNodes[0] || null; }
  get children() { return this.childNodes.filter((n) => n instanceof El); }
  get textContent() { return this.childNodes.map((n) => n.textContent).join(''); }
  set textContent(v) { this.childNodes.forEach((n) => { n.parentNode = null; }); this.childNodes = []; if (String(v) !== '') { this.appendChild(new Text_(v)); } }
  appendChild(n) { return this.insertBefore(n, null); }
  insertBefore(n, ref) {
    if (n.parentNode) { n.parentNode.removeChild(n); }
    const i = ref ? this.childNodes.indexOf(ref) : this.childNodes.length;
    this.childNodes.splice(i, 0, n);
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
  contains(n) { for (let x = n; x; x = x.parentNode) { if (x === this) { return true; } } return false; }
  all() { return this.children.flatMap((c) => [c, ...c.all()]); }
  querySelectorAll(sel) { return this.all().filter((e) => e.matches(sel)); }
  querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
}
class Text_ extends Node_ {
  constructor(t) { super(); this.t = String(t); }
  get textContent() { return this.t; }
}
class El extends Node_ {
  constructor(doc, tag) { super(); this.doc = doc; this.tagName = tag.toUpperCase(); this.attrs = {}; this.on = {}; this.style = {}; this.className = ''; this.hidden = false; this.value = ''; }
  get isConnected() { return this.doc.contains(this); }
  get classList() { const c = () => this.className.split(/\s+/).filter(Boolean); return { contains: (x) => c().includes(x) }; }
  setAttribute(k, v) { this.attrs[k] = String(v); if (k === 'class') { this.className = String(v); } }
  getAttribute(k) { return k === 'class' ? this.className : (k in this.attrs ? this.attrs[k] : null); }
  set innerHTML(html) {   // the kit's own markup, or a template a page put in: tags, quoted attributes and text
    this.textContent = '';
    this.doc.markup.push(html);
    let at = this;
    for (const m of String(html).matchAll(/<\/([a-z0-9]+)>|<([a-z0-9]+)((?:\s+[a-z-]+(?:="[^"]*")?)*)\s*>|([^<]+)/g)) {
      if (m[1]) { at = at.parentNode; } else if (m[4]) { at.appendChild(new Text_(m[4])); } else {
        const e = new El(this.doc, m[2]);
        for (const a of m[3].matchAll(/([a-z-]+)(?:="([^"]*)")?/g)) { e.setAttribute(a[1], a[2] || ''); }
        at.appendChild(e);
        at = e;
      }
    }
  }
  matches(sel) {
    return sel.split(',').some((one) => {
      const parts = one.trim().split(/\s+/);
      const fits = (e, s) => [...s.matchAll(/^[a-z][a-z0-9]*|\.[\w-]+|\[[\w-]+(?:="[^"]*")?\]/g)].every(([p]) => {
        if (p[0] === '.') { return e.className.split(/\s+/).includes(p.slice(1)); }
        if (p[0] === '[') { const [, k, v] = p.match(/^\[([\w-]+)(?:="([^"]*)")?\]$/); return e.getAttribute(k) !== null && (v === undefined || e.getAttribute(k) === v); }
        return e.tagName === p.toUpperCase();
      });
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
  closest(sel) { for (let e = this; e instanceof El; e = e.parentNode) { if (e.matches(sel)) { return e; } } return null; }
  addEventListener(t, f) { (this.on[t] = this.on[t] || []).push(f); }
  click() { for (let e = this; e; e = e.parentNode) { ((e.on || {}).click || []).forEach((f) => f({ target: this })); } }
  focus() { this.doc.activeElement = this; }
}
class Doc extends Node_ {
  constructor() { super(); this.on = {}; this.markup = []; this.visibilityState = 'visible'; this.body = this.appendChild(new El(this, 'body')); this.activeElement = this.body; }
  createElement(t) { return new El(this, t); }
  addEventListener(t, f) { (this.on[t] = this.on[t] || []).push(f); }
  fire(t) { (this.on[t] || []).forEach((f) => f({})); }
}

/** An element's words as they are read on screen: a space between one element and the next. */
const seen = (e) => e.childNodes.map((n) => (n instanceof Text_ ? n.t : ' ' + seen(n) + ' ')).join('');

/** Let everything already promised happen. */
export async function settle() { for (let i = 0; i < 30; i++) { await Promise.resolve(); } }

/**
 * A page with the Notes script on it.
 * opts: cfg (over znoteApp), fix (what the phone answers: {lat,lng,acc}, null for a refusal), answers { action: fields => data }
 */
export function page(php, opts = {}) {
  const document = new Doc();
  const asked = [];
  const toasts = [];
  const badges = [];
  const sheets = [];
  const timers = [];
  let clock = 0;
  const later = (f, ms) => { timers.push({ at: clock + (ms || 0), f }); return timers.length; };
  const fail = (e) => { if (e && e.refuse) { const x = new Error(e.refuse); x.status = e.status || 400; throw x; } return e; };
  const ui = {
    ajax(action, data) {
      const sent = JSON.parse(JSON.stringify(data));
      asked.push({ action, fields: sent });
      const a = (opts.answers || {})[action];
      return Promise.resolve().then(() => fail(typeof a === 'function' ? a(sent, asked.filter((x) => x.action === action).length) : a));
    },
    busy(b, work) { return Promise.resolve().then(work); },
    loadingHtml: (l) => '<div class="zdz-loading"><span class="zdz-loading-label">' + l + '</span></div>',
    personChip: (k) => '<span class="zdz-person">' + String(k).replace(/[<>&"]/g, '') + '</span>',
    toast(text, o) { toasts.push({ text, o: o || {} }); },
    needsYou(app, n) { badges.push([app, n]); },
    toastError(e) { toasts.push({ text: e.message, o: { kind: 'error' } }); },
    sheet(o) {
      const el = document.createElement('div');
      el.className = 'zdz-sheet';
      const body = document.createElement('div');
      body.className = 'zdz-sheet-body';
      body.appendChild(o.body);
      const row = document.createElement('div');
      row.className = 'zdz-sheet-actions';
      const s = { el, body, title: o.title, open: true, error: '', close() { s.open = false; document.body.removeChild(el); } };
      (o.actions || []).forEach((a) => {
        const b = document.createElement('button');
        b.className = 'zdz-btn zdz-btn--' + (a.kind || 'secondary');
        b.textContent = a.label;
        b.addEventListener('click', () => {
          if (!a.onClick) { s.close(); return; }
          Promise.resolve(a.onClick(s)).then((r) => { if (r !== false) { s.close(); } }, (e) => { s.error = e.message; });
        });
        row.appendChild(b);
      });
      el.appendChild(body);
      el.appendChild(row);
      document.body.appendChild(el);
      sheets.push(s);
      return s;
    },
  };
  let located = 0;
  const window = {
    document,
    znoteApp: { nonce: 'the-nonce', max: '1000', pv: 'off', jobs: 'on', place: 'on', ...php, ...(opts.cfg || {}) },
    zdzData: { apps: [{ id: 'zdz-notes', icon: 'sticky-note', cc: '#56B4E9' }], people: [{ id: 8, initials: 'JR' }] },
    ZDZ: opts.noKit ? {} : { ui },
    isSecureContext: true,
    navigator: { geolocation: { getCurrentPosition(yes, no) { located++; if (opts.fix) { yes({ coords: { latitude: opts.fix.lat, longitude: opts.fix.lng, accuracy: opts.fix.acc } }); } else { no(new Error('refused')); } } } },
  };
  const box = { window, document, setTimeout: later, clearTimeout() {}, Date: { now: () => 1e12 + clock }, Promise, JSON, String, Array, RegExp, Object, Math, console };
  vm.runInNewContext(readFileSync(APP + 'assets/js/notes.js', 'utf8'), box);
  const p = {
    window, document, asked, toasts, badges, sheets,
    notes: window.ZDZNotes,
    located: () => located,
    calls: (action) => asked.filter((x) => x.action === action),
    text: (e) => seen(e || document.body).replace(/\s+/g, ' ').trim(),
    top: () => sheets.filter((s) => s.open).pop(),
    button(label, within) { const b = (within || document.body).querySelectorAll('button').filter((x) => x.textContent.trim() === label && !x.hidden); if (!b.length) { throw new Error('no button "' + label + '" in: ' + p.text(within)); } return b[b.length - 1]; },
    async press(label, within) { p.button(label, within).click(); await settle(); },
    /** Let this much time pass, timers in their order. */
    async pass(ms) {
      const end = clock + ms;
      for (;;) {
        await settle();
        const next = timers.filter((x) => x.f && x.at <= end).sort((a, b) => a.at - b.at)[0];
        if (!next) { break; }
        clock = Math.max(clock, next.at);
        const f = next.f;
        next.f = null;
        f();
      }
      clock = end;
      await settle();
    },
    /** Put the home card on the page, as the app draws it. */
    async card() {
      const w = document.createElement('div');
      w.className = 'znote-w';
      document.body.appendChild(w);
      w.innerHTML = '<div class="znote-w-bar"><button type="button" class="znote-new" data-znote="new">Note</button><button type="button" class="znote-mine" data-znote="mine">My notes</button></div><div class="znote-today"></div>';
      document.markup.length = 0;
      window.ZDZNotes.mountWidget(w);
      await settle();
      return w;
    },
  };
  return p;
}

/** A note as the server sends one. */
export function aNote(over = {}) {
  return {
    id: 41, body: 'Bring the long ladder', author_id: 7, author: 'You', mine: true, share: 'me', when: { kind: 'none', date: '', words: '' }, anchor: null, mkt: null,
    written: 'Nov 23', edited: false, done: false, fix: '', can_edit: true, can_remove: true, charts: { reading: false, set_when: false, was: { kind: 'none', date: '' }, crew: false }, ...over,
  };
}
