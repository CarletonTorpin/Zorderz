/*
 * A page just big enough for Charts' totals card (zorderz-apps/apps/charts/assets/charts-agg.js), and a site on the other
 * end that keeps every request it gets.
 *
 * The card writes text and nothing else, so this page HAS no way to write HTML: setting innerHTML, outerHTML or calling
 * insertAdjacentHTML or document.write throws. It has no storage, no cookie, no fetch and no window.open either.
 */
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { runInNewContext } from 'node:vm';

const SCRIPT = fileURLToPath(new URL('../../../zorderz-apps/apps/charts/assets/charts-agg.js', import.meta.url));
export const source = readFileSync(SCRIPT, 'utf8');

class Text { constructor(t) { this.text = String(t); this.parent = null; } get textContent() { return this.text; } }

class Element {
  constructor(page, tag) {
    this.page = page; this.tagName = tag.toUpperCase(); this.parent = null; this.nodes = []; this.attrs = {}; this.on = {}; this.style = {}; this.disabled = false;
    const own = new Set();
    this.classList = { add: (c) => own.add(c), remove: (c) => own.delete(c), contains: (c) => own.has(c) || this.className.split(/\s+/).includes(c) };
    this.className = '';
    for (const p of ['innerHTML', 'outerHTML']) { Object.defineProperty(this, p, { set() { throw new Error('HTML was written'); }, get() { throw new Error('HTML was read'); } }); }
  }
  insertAdjacentHTML() { throw new Error('HTML was written'); }
  get firstChild() { return this.nodes[0] || null; }
  get children() { return this.nodes.filter((n) => n instanceof Element); }
  get textContent() { return this.nodes.map((n) => n.textContent).join(''); }
  set textContent(t) { this.nodes = [new Text(t)]; }
  appendChild(n) { if (n.parent) { n.parent.removeChild(n); } n.parent = this; this.nodes.push(n); return n; }
  removeChild(n) { this.nodes = this.nodes.filter((x) => x !== n); n.parent = null; return n; }
  setAttribute(k, v) { this.attrs[k] = String(v); if (k === 'class') { this.className = String(v); } if (k === 'value') { this._value = String(v); } }
  getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; }
  removeAttribute(k) { delete this.attrs[k]; }
  addEventListener(ev, fn) { (this.on[ev] = this.on[ev] || []).push(fn); }
  fire(ev) { const e = { stopped: false, preventDefault() { this.stopped = true; } }; (this.on[ev] || []).forEach((fn) => fn.call(this, e)); return e; }
  contains(n) { for (let x = n; x; x = x.parent) { if (x === this) { return true; } } return false; }
  focus() { if (!this.disabled) { this.page.activeElement = this; } }
  // an option's or a box's value; a select's is its chosen option's, the first until one is picked
  get value() { return this.tagName === 'SELECT' ? (this._value !== undefined ? this._value : (this.all('option')[0] || { value: '' }).value) : (this._value !== undefined ? this._value : ''); }
  set value(v) { this._value = String(v); }
  all(sel) {
    const want = sel.split(',').map((s) => s.trim());
    const is = (n) => want.some((s) => (s[0] === '.' ? n.classList.contains(s.slice(1)) : s[0] === '[' ? s.slice(1, -1) in n.attrs : n.tagName === s.toUpperCase()));
    const out = [];
    const walk = (n) => n.children.forEach((c) => { if (is(c)) { out.push(c); } walk(c); });
    walk(this);
    return out;
  }
  querySelectorAll(sel) { return this.all(sel); }
}

/**
 * The card on a page. reply( action, fields ): what the site answers ({ status, message, ... }), or an Error the kit throws.
 * more: { kit: null } for a page without the platform's kit, { config: {...} } for other settings, { locale, sign }.
 */
export async function card(reply, more = {}) {
  const page = { activeElement: null };
  const body = new Element(page, 'body');
  const root = body.appendChild(new Element(page, 'div'));
  root.setAttribute('data-zch-agg', '1');
  root.className = 'zcha';
  root.appendChild(new Element(page, 'div')).className = 'zcha-skel';
  const sent = [];
  const listeners = {};
  const document = {
    readyState: 'complete', body,
    get activeElement() { return page.activeElement || body; },
    createElement: (t) => new Element(page, t),
    querySelectorAll: (s) => body.all(s),
    addEventListener: (ev, fn) => { (listeners[ev] = listeners[ev] || []).push(fn); },
    write() { throw new Error('HTML was written'); },
  };
  const locale = more.locale || 'en-US', sign = more.sign || '$';
  const kit = more.kit === null ? undefined : {
    locale: () => locale,
    money: (v, p) => (v < 0 ? '-' : '') + sign + Math.abs(v).toLocaleString(locale, { minimumFractionDigits: p, maximumFractionDigits: p }),
    ymd: (s) => s.split('-').reverse().join('/'),
    post: (url, b, opts) => {
      const fields = Object.fromEntries(b.entries());
      sent.push({ url, fields, names: [...b.keys()], opts: { ...opts } });
      return new Promise((done, fail) => { setImmediate(() => { const r = reply(fields.action, fields); if (r instanceof Error) { fail(r); } else { done(r); } }); });
    },
    ...(more.kit || {}),
  };
  const window = { ZDZ: kit ? { ui: kit } : undefined, zchAgg: more.config || { ajaxUrl: '/wp-admin/admin-ajax.php', nonce: 'a-nonce' } };
  runInNewContext(source, { window, document, URLSearchParams, Promise, setImmediate });
  const settle = async () => { for (let i = 0; i < 12; i++) { await new Promise((r) => setImmediate(r)); } };
  await settle();
  const one = (sel) => root.all(sel)[0] || null;
  return {
    root, sent, page, settle, one,
    text: (sel) => (one(sel) ? one(sel).textContent : null),
    texts: (sel) => root.all(sel).map((n) => n.textContent),
    pick: (name, value) => { root.all('select').find((s) => s.getAttribute('name') === 'zcha_' + name).value = value; },
    options: (name) => root.all('select').find((s) => s.getAttribute('name') === 'zcha_' + name).all('option').map((o) => o.textContent),
    ask: async (q) => { one('.zcha-input').value = q; one('.zcha-ask').fire('submit'); await settle(); },
    show: async () => { one('.zcha-build').fire('submit'); await settle(); },
    redraw: () => { (listeners.zdz_widgets_rendered || []).forEach((fn) => fn()); },
  };
}
