// The receipt page's own viewer (zrcpt-receipt.js): where the page shows a lighter copy of a photo, the viewer opens the
// whole one, also with the arrows; an address of any other kind stays as it is.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const src = readFileSync(new URL('../../zorderz-apps/apps/receipts/assets/js/zrcpt-receipt.js', import.meta.url), 'utf8');

function page(addresses) {
  const on = {};
  const el = (tag) => ({
    tagName: tag.toUpperCase(), attrs: {}, style: {}, kids: [],
    setAttribute(k, v) { this.attrs[k] = v; }, getAttribute(k) { return this.attrs[k] ?? null; },
    addEventListener() {}, appendChild(c) { this.kids.push(c); }, contains(c) { return this.kids.includes(c); },
    querySelector() { return null; }, focus() {},
  });
  const imgs = addresses.map((a) => { const i = el('img'); i.attrs.src = a; i.closest = (s) => (s.includes('.gallery-item') ? i : null); return i; });
  const made = [];
  const document = {
    readyState: 'complete', body: el('body'), activeElement: null,
    addEventListener(k, f) { on[k] = f; },
    createElement(t) { const e = el(t); made.push(e); return e; },
    querySelectorAll(s) { return s.includes('.gallery-item') ? imgs : []; },
  };
  new Function('document', 'window', src)(document, { print() {} });
  return {
    tap(i) { on.click({ target: imgs[i], preventDefault() {} }); },
    key(k) { on.keydown({ key: k }); },
    shows() { return made.find((e) => e.tagName === 'IMG').attrs.src; },
  };
}

const R = 'https://app.example.com/receipt/amber-river/?photo=';

test('the viewer opens the whole photo', () => {
  const p = page([R + '0123456789abcdef-page', R + 'fedcba9876543210-page', 'https://cdn.example.com/a-page']);
  p.tap(0);
  assert.equal(p.shows(), R + '0123456789abcdef');
  p.key('ArrowRight');
  assert.equal(p.shows(), R + 'fedcba9876543210');
  p.key('ArrowRight');
  assert.equal(p.shows(), 'https://cdn.example.com/a-page');
});

test('without lighter copies nothing is different', () => {
  const p = page([R + '0123456789abcdef', 'https://app.example.com/wp-content/uploads/2026/12/a.jpg']);
  p.tap(1);
  assert.equal(p.shows(), 'https://app.example.com/wp-content/uploads/2026/12/a.jpg');
  p.key('ArrowLeft');
  assert.equal(p.shows(), R + '0123456789abcdef');
});
