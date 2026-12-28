/*
 * The library that reads a photo's time and place in the browser (exifr), as Camera and Media ship it.
 *
 *   - A HEIC file that was cut short gives nothing, at once. Unchanged, the library goes round for ever on one, and the page
 *     with the rest of the batch stands still.
 *   - Photos are read as ever.
 *
 * Each file is read in a process of its own with a time limit, because a loop would hang the test as it hangs the page.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { readFileSync } from 'node:fs';

const at = (app) => new URL(`../../zorderz-apps/apps/${app}/assets/js/vendor/exifr.umd.js`, import.meta.url).pathname;
const read = (app, bytes) => {
  const r = spawnSync(process.execPath, ['-e', `require(${JSON.stringify(at(app))}).parse(Buffer.from('${bytes.toString('base64')}', 'base64')).then((d) => console.log('read ' + JSON.stringify(d || null)), (e) => console.log('refused ' + e.message))`], { timeout: 15000, encoding: 'utf8' });
  return r.error ? 'hung' : r.stdout.trim();
};
const NOTHING = /^(?:refused .*|read \{"errors":\[.*\]\})$/;   // answered at once, and no data in it
const box = (kind, body = Buffer.alloc(0), size = 8 + body.length) => { const h = Buffer.alloc(8); h.writeUInt32BE(size, 0); h.write(kind, 4, 'latin1'); return Buffer.concat([h, body]); };
const head = box('ftyp', Buffer.from('heic\0\0\0\0mif1heic', 'latin1'));
/** A TIFF block with one field, Model, inside a JPEG. */
const jpeg = () => {
  const model = Buffer.from('Test Phone 1\0', 'latin1');
  const tiff = Buffer.alloc(8 + 2 + 12 + 4);
  tiff.write('MM', 0, 'latin1'); tiff.writeUInt16BE(42, 2); tiff.writeUInt32BE(8, 4);
  tiff.writeUInt16BE(1, 8); tiff.writeUInt16BE(0x0110, 10); tiff.writeUInt16BE(2, 12); tiff.writeUInt32BE(model.length, 14); tiff.writeUInt32BE(tiff.length, 18);
  const app1 = Buffer.concat([Buffer.from('Exif\0\0', 'latin1'), tiff, model]);
  const h = Buffer.from([0xff, 0xd8, 0xff, 0xe1, 0, 0]); h.writeUInt16BE(app1.length + 2, 4);
  return Buffer.concat([h, app1, Buffer.from([0xff, 0xd9])]);
};

for (const app of ['camera', 'media']) {
  test(`${app}: a HEIC file that was cut short gives nothing at once, and is not read for ever`, () => {
    assert.match(read(app, Buffer.concat([head, Buffer.alloc(3000)])), NOTHING, 'nothing but noughts after its head');
    assert.match(read(app, Buffer.concat([head, box('mdat', Buffer.alloc(400), 0)])), NOTHING, 'picture data to the end of the file, and no more');
    assert.match(read(app, head), NOTHING, 'only its head');
  });
  test(`${app}: a photo's data is read as ever`, () => {
    assert.match(read(app, jpeg()), /"Model":"Test Phone 1"/);
  });
}

test('Camera and Media ship the same reader', () => {
  assert.equal(readFileSync(at('camera'), 'utf8'), readFileSync(at('media'), 'utf8'));
});
