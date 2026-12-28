// Every helper that turns text into HTML writes the quote marks too.
//
// A helper that reads textContent back as innerHTML escapes & < and > only. Between two tags that is enough; inside
// value="..." or title="..." a quote mark in the text ends the attribute, and the rest of the text becomes attributes of
// its own, in the page of whoever looks at it. An inch mark is enough. So no script may hold such a helper: here each
// one is found in the sources, and run.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const files = [];
(function walk(dir) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    const p = path.join(dir, e.name);
    if (e.isDirectory()) { if (!/^(vendor|node_modules|bundled|tests|\.git|dist)$/.test(e.name)) walk(p); }
    else if (/\.(js|mjs|php|html)$/.test(e.name) && !/\.min\.js$/.test(e.name)) files.push(p);
  }
})(ROOT);

const TEXT = `Lamp 12" wide, Pat's <b>&`;
const SAFE = 'Lamp 12&quot; wide, Pat&#39;s &lt;b&gt;&amp;';
// a page whose elements escape as a browser's do: & < and >, never a quote mark
const page = { createElement: () => { let t = ''; return { set textContent(v) { t = String(v); }, appendChild(n) { t += n; }, get innerHTML() { return t.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); } }; }, createTextNode: (s) => String(s) };

// The helpers: a function named like one, of a few lines, that hands back an element's innerHTML or replaces & itself.
const HEAD = /(?:function\s+|\b(?:var|let|const)\s+|\b)(esc|escH|escHtml|escapeHtml|escapeHTML|escAttr|h)\s*(?:=\s*function\s*)?\(\s*([a-z]+)\s*\)\s*\{/g;
function body(src, open) {
  let depth = 0;
  for (let i = open; i < src.length && i < open + 900; i++) {
    const c = src[i];
    if (c === '/' && src[i - 1] === '(') { let cls = false; for (i++; i < src.length && (src[i] !== '/' || cls); i++) { if (src[i] === '\\') i++; else if (src[i] === '[') cls = true; else if (src[i] === ']') cls = false; } continue; }
    if (c === "'" || c === '"' || c === '`') { for (i++; i < src.length && src[i] !== c; i++) if (src[i] === '\\') i++; continue; }
    if (c === '{') depth++;
    if (c === '}' && --depth === 0) return src.slice(open, i + 1);
  }
  return '';
}
const found = [];
for (const f of files) {
  const src = fs.readFileSync(f, 'utf8');
  for (const m of src.matchAll(HEAD)) {
    const b = body(src, m.index + m[0].length - 1);
    if (!/innerHTML|&amp;/.test(b)) continue;
    found.push({ at: path.relative(ROOT, f) + ':' + src.slice(0, m.index).split('\n').length, arg: m[2], b });
  }
}

test('the helpers are found', () => { assert.ok(found.length >= 45, 'found ' + found.length); });

for (const h of found) {
  test('quote marks: ' + h.at, () => {
    const fn = new Function('document', 'X', 'return function (' + h.arg + ') ' + h.b)(page, null);
    const out = String(fn(TEXT));
    assert.ok(!/["'<]/.test(out), 'left in the text: ' + out);
    assert.equal(out.replace(/&#0?39;|&apos;|&#x27;/g, '&#39;').replace(/&#34;/g, '&quot;'), SAFE);
  });
}

test('no script hands back innerHTML as escaped text without the quote marks', () => {
  const bad = [];
  for (const f of files) {
    fs.readFileSync(f, 'utf8').split('\n').forEach((line, i, all) => {
      if (/return\s+\w+\.innerHTML\s*;?/.test(line) && !/replace\(\s*\/"\/g/.test(line)
        && /textContent\s*=|createTextNode/.test(all.slice(Math.max(0, i - 3), i + 1).join('\n'))) bad.push(path.relative(ROOT, f) + ':' + (i + 1));
    });
  }
  // Messages' vault links are made in a template of elements, not from escaped text.
  assert.deepEqual(bad.filter((b) => !b.startsWith('zorderz-apps/apps/messaging/assets/js/widget.js')), []);
});
