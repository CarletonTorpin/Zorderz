/*
 * The chat page, for the tests of its scripts (zorderz-apps/apps/analytics/assets/js/): the shipped chat-kit.js and
 * chat.js, and whichever of the page's other scripts a test names, against a small stand-in for the page. Node only.
 */
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const JS = new URL('../../../zorderz-apps/apps/analytics/assets/js/', import.meta.url);
export const script = (name) => readFileSync(new URL(name, JS), 'utf8');

export class El {
  constructor(tag, doc) { this.tagName = String(tag).toUpperCase(); this.nodeType = 1; this.doc = doc; this.children = []; this.attrs = {}; this.on = {}; this.className = ''; this.text = ''; this.parentNode = null; this.style = {}; this.hidden = false; this.disabled = false; this.value = ''; this.scrollHeight = 0; this.scrollTop = 0; this.clientHeight = 0; this.dataset = {}; this.files = []; }
  get childNodes() { return this.children; }
  get firstChild() { return this.children[0] || null; }
  get nextSibling() { const c = this.parentNode ? this.parentNode.children : []; return c[c.indexOf(this) + 1] || null; }
  get isConnected() { let n = this; while (n.parentNode) { n = n.parentNode; } return n === this.doc.body; }
  get id() { return this.attrs.id || ''; }
  set id(v) { this.attrs.id = v; }
  get textContent() { return this.children.length ? this.children.map((c) => c.textContent).join('') : this.text; }
  set textContent(v) { this.children.forEach((c) => { c.parentNode = null; }); this.children = []; this.text = String(v); this.doc.draws.push(this); }
  get classList() {
    const own = () => this.className.split(' ').filter(Boolean);
    return {
      add: (...c) => { this.className = [...new Set([...own(), ...c])].join(' '); }, remove: (...c) => { this.className = own().filter((x) => !c.includes(x)).join(' '); },
      contains: (c) => own().includes(c), toggle: (c, on) => { const want = on === undefined ? !own().includes(c) : on; this.className = own().filter((x) => x !== c).concat(want ? [c] : []).join(' '); return want; },
    };
  }
  appendChild(c) { if (c.parentNode) { c.parentNode.removeChild(c); } if (!this.children.length && this.text) { this.children.push({ nodeType: 3, textContent: this.text, parentNode: this }); this.text = ''; } c.parentNode = this; this.children.push(c); return c; }
  insertBefore(c, at) { if (!at) { return this.appendChild(c); } if (c.parentNode) { c.parentNode.removeChild(c); } c.parentNode = this; this.children.splice(this.children.indexOf(at), 0, c); return c; }
  removeChild(c) { this.children = this.children.filter((x) => x !== c); c.parentNode = null; return c; }
  remove() { if (this.parentNode) { this.parentNode.removeChild(this); } }
  setAttribute(k, v) { this.attrs[k] = String(v); }
  getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; }
  removeAttribute(k) { delete this.attrs[k]; }
  addEventListener(e, fn) { (this.on[e] = this.on[e] || []).push(fn); }
  focus() {}
  select() {}
  click() { if (!this.disabled) { this.fire('click'); } }
  fire(type, e = {}) { (this.on[type] || []).slice().forEach((fn) => fn(Object.assign({ preventDefault() {}, stopPropagation() {}, target: this }, e))); }
  is(sel) { return sel[0] === '#' ? this.id === sel.slice(1) : sel[0] === '.' ? this.classList.contains(sel.slice(1)) : this.tagName === sel.toUpperCase(); }
  closest(sel) { let n = this; while (n) { if (sel.split(',').some((s) => n.is && n.is(s.trim()))) { return n; } n = n.parentNode; } return null; }
  all(test) { return this.children.flatMap((c) => [...(c.nodeType === 1 && test(c) ? [c] : []), ...(c.nodeType === 1 ? c.all(test) : [])]); }
  querySelectorAll(sel) { return this.all((n) => n.is(sel.split(' ').pop().replace(/^nav\./, '.'))); }
  querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
}

/**
 * The page.
 *
 * @param {object} replies 'METHOD path' => a list, answered in order (the last one stays); an Error is a refusal; a function
 *                         gets the request's body and gives the reply
 * @param {object} opts    { scripts: more of the page's scripts, chat: more of zanaChat, win: more globals }
 */
export function page(replies, opts = {}) {
  const timers = [];
  const doc = { readyState: 'complete', hidden: false, title: 'App', draws: [] };
  doc.body = new El('body', doc);
  Object.assign(doc, {
    createElement: (t) => new El(t, doc), createTextNode: (v) => ({ nodeType: 3, textContent: String(v), parentNode: null }),
    getElementById: (id) => doc.body.querySelector('#' + id), querySelector: (s) => doc.body.querySelector(s), querySelectorAll: (s) => doc.body.querySelectorAll(s),
    addEventListener() {}, removeEventListener() {},
  });
  const asked = [];
  const sent = [];
  const sheets = [];
  const toasts = [];
  const answer = (k, body) => {
    asked.push(k);
    sent.push(body);
    const list = replies[k] || [];
    const r = list.length > 1 ? list.shift() : list[0];
    if (r instanceof Error) { return Promise.reject(r); }
    return Promise.resolve(typeof r === 'function' ? r(body) : r);
  };
  const win = {
    document: doc, location: { origin: 'https://example.com', hash: '', search: '', pathname: '/' }, navigator: {}, URL, URLSearchParams, console, Date, JSON, Promise,
    setTimeout: (fn) => timers.push(fn), clearTimeout() {}, setInterval: () => 0, clearInterval() {}, addEventListener() {},
    zanaChat: Object.assign({ async: true, apiUrl: '/api', pollMs: '1500', features: {}, i18n: { thinking: 'Thinking…', writing: 'Still writing… Checked at the end.', verdict_refuse: 'No answer', verdict_partial: 'Check this answer' } }, opts.chat || {}),
    ZDZ: { ui: {
      rest: (url, o) => answer((o.method || 'GET') + ' ' + url.replace('/api', ''), o.body),
      ajax: (action, body) => answer('AJAX ' + action, body),
      toast: (text) => toasts.push(text),
      sheet: (o) => { const s = Object.assign({ closed: false, close() { this.closed = true; if (o.body.parentNode) { o.body.remove(); } } }, o); doc.body.appendChild(o.body); sheets.push(s); return s; },
    } },
  };
  Object.assign(win, opts.win || {});
  win.window = win;
  const ctx = vm.createContext(win);
  ['chat-kit.js', 'chat.js'].concat(opts.scripts || []).forEach((name) => vm.runInContext(script(name), ctx));
  const settle = async () => { for (let i = 0; i < 12; i++) { await Promise.resolve(); } };
  return {
    win, doc, asked, sent, sheets, toasts, settle,
    box: () => doc.getElementById('zana-messages'),
    input: () => doc.getElementById('zana-input'),
    bubble: () => doc.getElementById('zana-messages').querySelector('.zana-pending'),
    answers: () => doc.getElementById('zana-messages').querySelectorAll('.zana-msg-assistant'),
    button: (words) => doc.querySelectorAll('button').find((b) => b.textContent === words || b.getAttribute('aria-label') === words),
    async press(words) { const b = this.button(words); if (!b) { throw new Error('no button: ' + words); } b.click(); await settle(); },
    async ask(q) { win.ZanaChat.open({ prompt: q }); await settle(); },
    async poll() { timers.splice(0).forEach((fn) => fn()); await settle(); },
  };
}

/** A turn whose answer is there at the first look. */
export const answered = (answer, more = {}) => ({
  'POST /chat/enqueue': [{ ok: true, job: 5, status: 'queued' }],
  'GET /turn/5': [{ ok: true, status: 'done', result: Object.assign({ ok: true, answer, verdict: 'ok', session_id: 9 }, more) }],
});
