/*
 * Scripts that say their sentences in the site's language: T( 'a sentence' ) (and H, the same for markup) looks the English
 * up in what the server sent. The server's list and the script's sentences are the same ones, both ways; a sentence of the
 * site's own is used and escaped; one it does not have stays in English.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const APPS = new URL('../../zorderz-apps/apps/', import.meta.url);
const read = (path) => readFileSync(new URL(path, APPS), 'utf8');
const plain = (s) => s.replace(/\\(.)/g, '$1');
const PAIRS = [
  ['estimate/includes/class-zest-script-words.php', ['estimate/assets/js/widget.js', 'estimate/assets/js/doc-changes.js', 'estimate/assets/js/measurements.js', 'estimate/assets/js/book.js', 'estimate/assets/js/new.js', 'estimate/assets/js/easy.js', 'estimate/assets/js/reading.js', 'estimate/assets/js/change.js', 'estimate/assets/js/many.js', 'estimate/assets/js/sale-form.js']],
  ['prep/includes/class-zprep-script-words.php', ['prep/assets/js/match.js']],
  ['commission/includes/class-zcc-script-words.php', ['commission/assets/js/widget.js', 'commission/assets/js/sales.js']],
  ['team-roles/includes/class-zro-script-words.php', ['team-roles/assets/vehicles.js']],
  ['scheduler/includes/class-zsch-writeback.php', ['scheduler/assets/js/connections.js']],
  ['dotplot/includes/class-zdp-script-words.php', ['dotplot/assets/js/widget.js']],
];
/** The script without its comment lines and without T and H themselves. */
const code = (path) => read(path).replace(/^\/\*[\s\S]*?\*\//, '').split('\n').filter((l) => !/^\s*(\*|\/\/|\/\*)/.test(l) && !/function [TH]\(/.test(l)).join('\n');

for (const [php, scripts] of PAIRS) {
  test(php + ' holds the sentences of its scripts, and no other', () => {
    const there = [];
    for (const m of read(php).matchAll(/^\t\t\t'((?:[^'\\]|\\.)*)' => __\( '((?:[^'\\]|\\.)*)', 'zorderz' \),$/gm)) {
      assert.equal(m[1], m[2], 'the key is the English');
      there.push(plain(m[1]));
    }
    const said = scripts.flatMap((s) => [...code(s).matchAll(/\b[TH]\(\s*'((?:[^'\\]|\\.)*)'/g)].map((m) => plain(m[1])));
    assert.ok(said.length > 15);
    assert.deepEqual([...new Set(said)].sort(), [...there].sort());
    assert.equal(new Set(there).size, there.length);
    for (const s of scripts) {
      const other = [...code(s).matchAll(/\b[TH]\((?!\s*'|\.)[^)]*\)/g)].map((m) => m[0]).filter((x) => !/^T\.apply/.test(x));
      assert.deepEqual(other, [], s + ': a sentence is written out where it is said');
    }
    for (const w of there) {
      const n = [...w.matchAll(/%(\d)\$s/g)].map((m) => +m[1]), one = (w.match(/%s/g) || []).length;
      assert.ok(one === 0 ? new Set(n).size === Math.max(0, ...n) : one === 1 && n.length === 0, w);
    }
  });
}

test('a sentence of the site\'s own is used, and is text in the page', () => {
  const window = { zestWords: { '%s open estimates': '%s devis <ouverts>', 'No price': '' }, zestWidget: {} }, document = { activeElement: null };
  vm.runInNewContext(read('estimate/assets/js/book.js'), { window, document });
  const b = window.ZESTBook._, row = { id: 1, open: true, st: 1, total: 0, is_stub: true };
  assert.match(b.estimateSummary({ prices: true }, [{ ...row, is_stub: false }, { ...row, id: 2, is_stub: false }], 'open', ''), /^<strong>2 devis &lt;ouverts&gt;<\/strong>/);
  assert.match(b.estimateHtml(row, true), /No price/, 'an empty one stays in English');
});

test('without any, every sentence is the English one', () => {
  const window = {};
  vm.runInNewContext(read('prep/assets/js/match.js'), { window, document: {} });
  assert.equal(window.ZPREPMatch.line({ active: true, matched: 1, released: 0, waiting: 3, cant: 2 }, 4), '1 job matches · 3 waiting (2 not checked) · 4 to read');
  assert.equal(window.ZPREPMatch.cardTag({ match: { ok: false, answer: 'cant' } }), '<span class="zprep-w-atc-billtag zprep-m-tag">Not checked against billing</span>');
});
