/*
 * When an app asks for its data (zorderz/assets/js/app.js, zdzWhenShown): once its card is seen, once, and at once where
 * there is no card or the browser cannot tell. Every app's own first call goes through it, and still works without it.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { read } from './support/privacy-view-dom.mjs';

const SRC = read('zorderz/assets/js/app.js');
const AT = SRC.indexOf('\nfunction zdzWhenShown(');
const HELPER = SRC.slice(AT + 1, SRC.indexOf('\n}', AT) + 2);

function page() {
  const made = [];
  class IntersectionObserver {
    constructor(cb, o) { this.cb = cb; this.o = o || {}; this.on = []; made.push(this); }
    observe(e) { this.on.push(e); }
    disconnect() { this.on = []; }
    say(is) { if (this.on.length) { this.cb([{ isIntersecting: is }]); } }
  }
  const ctx = { IntersectionObserver }; ctx.window = ctx;
  vm.createContext(ctx); vm.runInContext(HELPER, ctx);
  const panel = {}, card = { closest: (s) => (s === '.sub-view' ? panel : null) };
  return { ctx, made, panel, card, el: { closest: (s) => (s === '.dash-widget-container' ? card : null) } };
}

test('a parked app waits until its card is seen, and loads once', () => {
  const p = page(); let n = 0;
  p.ctx.zdzWhenShown(p.el, () => { n++; });
  assert.equal(p.made.length, 2, 'the screen and the panel that home scrolls in');
  assert.deepEqual(p.made.map((w) => w.o.root), [undefined, p.panel]);
  p.made.forEach((w) => w.say(false));
  assert.equal(n, 0);
  p.made[1].say(true); p.made[0].say(true); p.made[1].say(true);
  assert.equal(n, 1);
  assert.ok(p.made.every((w) => !w.on.length), 'nothing goes on watching');
});

test('without a card, or in a browser that cannot tell, it loads at once', () => {
  let p = page(), n = 0;
  p.ctx.zdzWhenShown({ closest: () => null }, () => { n++; });
  p.ctx.zdzWhenShown(null, () => { n++; });
  assert.equal(n, 2);
  p = page(); delete p.ctx.IntersectionObserver;
  p.ctx.zdzWhenShown(p.el, () => { n++; });
  assert.equal(n, 3);
});

test('the helper stands before the widgets are written, and no app depends on it', () => {
  assert.ok(AT !== -1 && AT < SRC.indexOf('\nfunction renderWidgets('));
  const root = path.resolve(import.meta.dirname, '../../zorderz-apps/apps'), using = new Set();
  const walk = (d) => fs.readdirSync(d, { withFileTypes: true }).forEach((f) => {
    const at = path.join(d, f.name);
    if (f.isDirectory()) { walk(at); return; }
    if (!at.endsWith('.js')) { return; }
    const s = fs.readFileSync(at, 'utf8');
    const calls = (s.match(/zdzWhenShown/g) || []).length, safe = (s.match(/window\.zdzWhenShown \|\| function \( ?el, fn ?\) \{ fn\(\); \}|window\.zdzWhenShown \|\| function \(el, fn\) \{ fn\(\); \}/g) || []).length;
    assert.equal(calls, safe, at + ' works without the theme\'s helper');
    if (calls) { using.add(path.relative(root, at).split(path.sep)[0]); }
  });
  walk(root);
  for (const app of ['media', 'scheduler', 'leads', 'receipts', 'doorhangers', 'route-planner', 'jobs', 'surveys', 'stock', 'prep', 'estimate', 'dotplot', 'team-roles', 'territories', 'charts', 'knowledge']) {
    assert.ok(using.has(app), app + ' asks when it is shown');
  }
});
