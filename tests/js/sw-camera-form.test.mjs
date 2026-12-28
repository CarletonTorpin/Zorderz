/*
 * A photo the service worker sends after the app was closed (zorderz/sw.js zcamPost) carries the same form as one the
 * camera's page sends (apps/camera/assets/js/widget.js buildUploadForm): both build it by name, so a field the camera adds
 * has to be added to the worker too, or the photo arrives without its job or the log it was taken for. This runs both on
 * the same records and fails on any field the page sends and the worker does not.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { read, run } from './support/page.mjs';

class Form {
  constructor() { this.rows = []; }
  append(k, v, name) { this.rows.push([k, v && v.size !== undefined ? 'bytes:' + v.size : String(v), name || '']); }
}
const FULL = {
  nonce: 'n1', filename: 'photo-1.jpg', capture_uid: 'uid-1', captured_at: '2026-01-02 03:04:05', gps_lat: 12.5, gps_lng: -98.25, note: 'before',
  ajaxurl: 'https://app.example.com/wp-admin/admin-ajax.php', rest_nonce: 'r1', type: 'image/jpeg', buf: new Uint8Array([1, 2, 3, 4]).buffer, size: 4,
  meta: { geo_source: 'exif', time_source: 'exif', gps_accuracy: 8.5, geo_reason: 'declined', job_id: 7, for: { app: 'route-planner', kind: 'sign', ref: '13' }, see_shown: 'on' },
};
const worker = async (rec) => {
  let sent = null;
  const sw = run(read('zorderz/sw.js'), ['zcamBlob', 'zcamPost'], { Blob, FormData: Form, AbortController, ZCAM_SW_FETCH_MS: 1000,
    fetch: (url, o) => { sent = { url, headers: o.headers, rows: o.body.rows, credentials: o.credentials }; return Promise.resolve({ json: () => ({ success: true }) }); } });
  const ok = await sw.zcamPost(rec);
  return { ok, sent };
};
const page = (rec) => run(read('zorderz-apps/apps/camera/assets/js/widget.js'), ['buildUploadForm'], { FormData: Form, cfg: () => ({ nonce: '' }) }).buildUploadForm(rec, new Blob([rec.buf])).rows;
/** The camera may not know these yet; the worker already sends them for a record that has them. */
const AHEAD = ['for_app', 'for_kind', 'for_ref', 'see_shown'];

test('every field the camera\'s page sends, the worker sends, in the same order', async () => {
  for (const [why, rec] of Object.entries({
    'a full record': FULL,
    'no location': Object.assign({}, FULL, { gps_lat: null, gps_lng: null, meta: { time_source: 'device_clock', geo_reason: 'unavailable' } }),
    'an accuracy of zero, no job': Object.assign({}, FULL, { note: '', meta: { gps_accuracy: 0, job_id: 0, geo_source: 'device_fallback' } }),
    'no meta at all': Object.assign({}, FULL, { meta: undefined, captured_at: '' }),
  })) {
    const { ok, sent } = await worker(rec);
    assert.equal(ok, true, why);
    const mine = page(rec);
    const names = new Set(mine.map((r) => r[0]));
    assert.deepEqual(sent.rows.filter((r) => names.has(r[0]) || !AHEAD.includes(r[0])), mine, why);
  }
});

test('the worker sends what a photo was taken for, and what the camera\'s line said', async () => {
  const rows = Object.fromEntries((await worker(FULL)).sent.rows.map((r) => [r[0], r[1]]));
  assert.deepEqual([rows.job_id, rows.gps_accuracy, rows.for_app, rows.for_kind, rows.for_ref, rows.see_shown], ['7', '8.5', 'route-planner', 'sign', '13', 'on']);
  const odd = Object.fromEntries((await worker(Object.assign({}, FULL, { meta: { see_shown: 'perhaps', for: 'sign' } }))).sent.rows.map((r) => [r[0], r[1]]));
  assert.ok(!('see_shown' in odd) && !('for_app' in odd), 'only one of the three words, and only a real "for"');
});

test('bytes that are missing or short are never sent', async () => {
  for (const rec of [Object.assign({}, FULL, { buf: null }), Object.assign({}, FULL, { size: 9 }), Object.assign({}, FULL, { buf: new ArrayBuffer(0), size: 0 })]) {
    const { ok, sent } = await worker(rec);
    assert.equal(ok, false);
    assert.equal(sent, null);
  }
});
