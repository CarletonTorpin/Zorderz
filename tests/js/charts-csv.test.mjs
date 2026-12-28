// The file Charts makes for a spreadsheet: a group's name that would run as a formula is text there, a number is a number.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const src = fs.readFileSync(path.join(ROOT, 'zorderz-apps/apps/charts/assets/charts.js'), 'utf8');
const from = src.indexOf('  function downloadCsv(res, spec) {');
const code = src.slice(from, src.indexOf('\n  }\n', from) + 4);

function file(rows) {
  let text = '';
  const page = {
    wxOk: () => false, zfOk: () => false, wxNum: (v) => v,
    el: () => ({ click() {}, remove() {} }),
    Blob: function (parts) { text = parts.join(''); },
    URL: { createObjectURL: () => 'blob:x' },
    document: { body: { appendChild() {} } },
  };
  new Function(...Object.keys(page), code + '\nreturn downloadCsv;')(...Object.values(page))({ rows }, { measure: 'revenue', title: 'Lamps' });
  return text.trim().split('\n').slice(1);
}

test('a name that would run as a formula is written as text', () => {
  assert.deepEqual(file([['2026-01', '=HYPERLINK("https://example.com")', 5, 1, 5, 100]]), ['2026-01,"\'=HYPERLINK(""https://example.com"")",5,1,5,100']);
  for (const n of ['+1+1', '-lamps', '@sum', '\uFF1D1+1', '  =1', '\t=1', '\u0000=1']) {
    assert.ok(file([['2026-01', n, 5, 1, 5, 100]])[0].startsWith("2026-01,'" + n + ','), JSON.stringify(n));
  }
  assert.ok(file([['2026-01', '\r=1', 5, 1, 5, 100]])[0].includes('"\'\r=1"'), 'a line break inside a cell is quoted');
});

test('numbers and plain names stay as they are', () => {
  assert.deepEqual(file([['2026-01', 'Lamps, 12"', -5.25, 0, '-5.25', null]]), ['2026-01,"Lamps, 12""",-5.25,0,-5.25,']);
});
