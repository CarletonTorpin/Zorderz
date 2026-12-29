/**
 * The Knowledge app's scanner writes its PDF with the bundled pdf-lib: one page for each picture, on the business's own
 * paper, the picture as large as fits and in the middle. No other site is asked for anything.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('../../', import.meta.url));
const PDFLib = createRequire(import.meta.url)(root + 'zorderz-apps/apps/jobs/assets/vendor/pdf-lib.min.js');
const code = readFileSync(root + 'zorderz-apps/apps/knowledge/assets/js/scanner.js', 'utf8');

// a black JPEG of one point
const DOT = 'data:image/jpeg;base64,/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/wAALCAABAAEBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AVN//2Q==';
const canvas = { toDataURL: () => DOT };

function scanner() {
  const window = { PDFLib, zkvData: {} };
  new Function('window', 'document', 'navigator', code)(window, {}, {});
  return window.ZKVScanner;
}

test('a page for each picture, on the paper asked for', async () => {
  for (const [paper, size] of [['a4', [595.28, 841.89]], ['letter', [612, 792]], [undefined, [595.28, 841.89]]]) {
    const blob = await scanner().toPdf([canvas, canvas], paper);
    assert.equal(blob.type, 'application/pdf');
    const bytes = new Uint8Array(await blob.arrayBuffer());
    const pdf = await PDFLib.PDFDocument.load(bytes);
    assert.equal(pdf.getPageCount(), 2);
    assert.deepEqual(Object.values(pdf.getPage(0).getSize()), size);
    const plain = Buffer.from(bytes).toString('latin1');
    assert.equal(plain.match(/\/Type\s*\/Page[^s]/g).length, 2, 'the server counts the pages from the file itself');
    assert.match(plain, /\/Subtype\s*\/Image/);
  }
});

test('nothing comes from another site', () => {
  assert.doesNotMatch(code, /https?:\/\/(?!www\.w3\.org)/);
});
