/*
 * Shared by the page-script tests: take functions out of a shipped script and run them, so a test runs the code a browser
 * gets and never a copy of it. Node only, no packages.
 */
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

export const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..', '..');
export const read = (rel) => fs.readFileSync(path.join(ROOT, rel), 'utf8');

/** A named function's source, cut at the first closing brace where the cut is a whole function (the engine's parser decides). */
export function lift(src, name) {
  const m = new RegExp('(?:async )?function ' + name + '\\s*\\(').exec(src);
  if (!m) { throw new Error('no function ' + name); }
  // a function at the left margin ends at a brace at the left margin, so its own inner braces need no try
  const edge = m.index === 0 || src[m.index - 1] === '\n' ? '\n}' : '}';
  for (let j = src.indexOf(edge, m.index); j !== -1; j = src.indexOf(edge, j + 1)) {
    const cut = src.slice(m.index, j + edge.length);
    try { new Function(cut); return cut; } catch (e) { /* not whole yet */ }
  }
  // a function on one line, or one whose brace is not at the margin
  for (let j = src.indexOf('}', m.index); j !== -1; j = src.indexOf('}', j + 1)) {
    const cut = src.slice(m.index, j + 1);
    try { new Function(cut); return cut; } catch (e) { /* not whole yet */ }
  }
  throw new Error('function ' + name + ' never closes');
}

/** Run some of a script's functions in a context of their own; returns the context (window is the context itself). */
export function run(src, names, globals = {}, before = '') {
  const ctx = Object.assign({ console, setTimeout, clearTimeout }, globals);
  ctx.window = ctx;
  vm.createContext(ctx);
  vm.runInContext(before + '\n' + names.map((n) => lift(src, n)).join('\n'), ctx);
  return ctx;
}

export const decode = (s) => s.replace(/&#39;/g, "'").replace(/&quot;/g, '"').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');

/** One element of a stand-in page: listeners, classes, text and the rows a script writes into it. */
export function element(ctx) {
  const el = {
    value: '', innerHTML: '', attrs: {}, on: {}, classes: new Set(),
    addEventListener(type, fn) { (this.on[type] = this.on[type] || []).push(fn); },
    setAttribute(k, v) { this.attrs[k] = v; },
    contains: () => false, focus() {}, blur() {},
    fire(type, e = {}) {
      const ev = Object.assign({ prevented: false, preventDefault() { this.prevented = true; } }, e);
      (this.on[type] || []).forEach((fn) => fn(ev));
      return ev;
    },
    querySelector(sel) {
      if (sel !== '.cmd-item') { return null; }
      const b = /<button class="cmd-item[^"]*" onclick="([^"]*)"/.exec(this.innerHTML);
      return b ? { click: () => vm.runInContext(decode(b[1]), ctx()) } : null;
    },
  };
  el.classList = { add: (c) => el.classes.add(c), remove: (c) => el.classes.delete(c), contains: (c) => el.classes.has(c) };
  return el;
}

/**
 * The home screen's ask bar, as the page runs it: initCommandPalette() and everything inside it, out of app.js.
 *
 * @param {object} data   zdzData: { apps, askPhrases }
 * @param {object} extra  globals to add (ZDZNotes, say)
 * @return {{type: Function, enter: Function, rows: Function, input: object, results: object, opened: Array, looked: Array, ctx: object}}
 */
export function askBar(data, extra = {}) {
  const src = read('zorderz/assets/js/app.js');
  let ctx = null;
  const input = element(() => ctx), results = element(() => ctx), field = element(() => ctx);
  const opened = [], looked = [], needles = [];
  const els = { 'dash-ask': field, 'cmd-input': input, 'cmd-results': results };
  ctx = run(src, ['escapeHtml', 'isSecondarySurface', 'getVisibleApps', 'fuzzyMatch', 'initCommandPalette'], Object.assign({
    zdzData: Object.assign({ appOrder: [] }, data),
    document: { getElementById: (id) => els[id] || null, addEventListener() {} },
    localStorage: { getItem: () => null },
    Haptics: { tap() {} }, refreshIcons() {}, zdzPlate: () => '', zdzAppPlate: () => ({ color: '#000000', ink: '#FFFFFF' }),
    openApp: (id, o) => opened.push([id, o]),
    zdzRunInline: () => opened.push(['inline', ctx.__zdzPendingInline]),
    zdzQaEnter: () => false,
    zdzQaUpdate: (q) => looked.push(q),
  }, extra));
  const fuzzy = ctx.fuzzyMatch;
  ctx.fuzzyMatch = (n, h) => { needles.push(n); return fuzzy(n, h); };
  ctx.initCommandPalette();
  const cells = (cls) => [...results.innerHTML.matchAll(new RegExp('<div class="' + cls + '">([^<]*)</div>', 'g'))].map((m) => decode(m[1]));
  return {
    ctx, input, results, opened, looked, needles,
    /** Type (or say) an ask: the rows it shows. */
    type(q) { opened.length = 0; looked.length = 0; needles.length = 0; input.value = q; input.fire('input'); return this.rows(); },
    /** Press Enter: what opened, as [app, options], and whether the key press was spent. */
    enter(e = {}) { const ev = input.fire('keydown', Object.assign({ key: 'Enter' }, e)); return { opened: opened.slice(), spent: ev.prevented }; },
    rows: () => cells('ci-name'),
    descs: () => cells('ci-desc'),
    /** What the chat's row would ask. */
    chat: () => (ctx.__zdzPendingAskOptions ? ctx.__zdzPendingAskOptions.prompt : null),
  };
}
