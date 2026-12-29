/*
 * The camera on a page: the shipped markup, upload queue and widget script, run whole on a small stand-in page with a
 * camera, a server and an IndexedDB of its own.
 *
 *   closing   the live camera says once that it closed, why, and which photos the session took;
 *   the look  the last photo stays in the corner; a tap looks at it; Back closes the look first; "See all photos" opens Media;
 *   for       what another app opened the camera for rides each photo of that session, through a failed send, and no other;
 *   refused   a photo the photo check refuses says why, offers only Discard, and is never sent again, by anyone;
 *   the line  the photo reader's words show while the server sends them, and each photo says what they meant.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, read, miniIndexedDB } from './support/mini-dom.mjs';

const PHP = read('zorderz-apps/apps/camera/app.php');
const from = PHP.indexOf('<div class="zcam-w" id="zcam-widget">');
const MARKUP = PHP.slice(from, PHP.indexOf('<?php return ob_get_clean();', from));
const PROJECT = '01J8ZQ4T7M0000000000000001';
const WORDS = 'This doesn\'t look like a real photo, so it wasn\'t added. The file says it was made by an Ai image tool (Midjourney).';

/** A camera on a page. server( fields ) answers each upload; o.cfg adds to what the server told the page. */
async function camera(o = {}) {
  const sent = [], closed = [], saved = [], opened = [];
  let next = 5001;
  const answer = { of: () => ({ status: 200, body: { success: true, data: { media_id: next++, thumbnail_url: '/t.jpg' } } }) };
  const track = { readyState: 'live', kind: 'video', label: '', on: {}, addEventListener(t, f) { this.on[t] = f; }, getSettings: () => ({}), getCapabilities: () => ({}), applyConstraints: () => Promise.resolve(), stop() { this.readyState = 'ended'; } };
  const idb = miniIndexedDB();
  class Request {
    constructor() { this.upload = {}; }
    open(m, u) { this.url = u; }
    setRequestHeader() {}
    send(fd) {
      const f = Object.fromEntries([...fd.entries()].map(([k, v]) => [k, typeof v === 'string' ? v : { size: v.size, name: v.name }]));
      setImmediate(() => {
        if (f.action === 'zcam_save_photo') { sent.push(f); }
        const a = f.action === 'zcam_save_photo' ? answer.of(f, sent.length) : { status: 200, body: { success: true, data: {} } };
        if (!a) { this.onerror(); return; }
        this.status = a.status; this.responseText = JSON.stringify(a.body); this.onload();
      });
    }
  }
  const p = page({
    html: '<div class="dash-widget-container">' + MARKUP + '</div>',
    globals: Object.assign({
      indexedDB: idb, XMLHttpRequest: Request, fetch: () => Promise.resolve(new Response('{"success":true,"data":{}}')),
      zcamWidget: Object.assign({ ajaxurl: '/ajax', nonce: 'n', version: '1', geoFallback: false, geoConsent: 'granted', camConsent: 'granted' }, o.cfg || {}),
      zdzData: { nonce: 'n' }, Bridge: { _skipNextPop: false }, showToast() {},
    }, o.globals || {}),
  });
  if (o.noCamera) { p.win.navigator.mediaDevices = undefined; } else { p.win.navigator.mediaDevices = { getUserMedia: () => { track.readyState = 'live'; return Promise.resolve({ getVideoTracks: () => [track], getAudioTracks: () => [], getTracks: () => [track] }); }, enumerateDevices: () => Promise.resolve([]) }; }
  // the theme's own Back handler: it closes the open app unless the camera said the next Back is its own
  p.win.addEventListener('popstate', () => { if (p.win.Bridge._skipNextPop) { p.win.Bridge._skipNextPop = false; return; } opened.push('app closed'); });
  p.doc.addEventListener('zcam_live_closed', (e) => closed.push(JSON.parse(JSON.stringify(e.detail))));
  p.doc.addEventListener('zcam_photo_saved', (e) => saved.push(e.detail));
  p.run('zorderz-apps/apps/camera/assets/js/zcam-queue.js').run('zorderz-apps/apps/camera/assets/js/widget.js');
  await p.after(400);
  const cam = {
    p, sent, closed, saved, opened, answer, idb, track, $: p.$,
    isOpen: () => !!p.$('#zcam-live') && p.$('#zcam-live').classList.contains('zcam-live-open'),
    async ready() { await p.after(100); const v = p.$('#zcam-live-video'); if (v) { v.videoWidth = 1200; v.videoHeight = 1600; } },
    async open() { p.$('#zcam-w-capture').click(); await this.ready(); assert.ok(this.isOpen(), 'the live camera opens'); },
    async launch(options) { p.doc.dispatchEvent(new p.win.CustomEvent('zdz_app_launch', { detail: { appId: 'zdz-camera', options }, cancelable: true })); await this.ready(); },
    async shoot() { p.$('#zcam-live-shutter').click(); await p.after(900); },
    async press(id, wait = 300) { p.$('#' + id).click(); await p.after(wait); },
    async back() { p.win.history.back(); await p.after(300); },
    rows: () => idb.rows('zdz-camera', p.win.ZCamQueue.STORE),
  };
  return cam;
}

/* ── closing ── */

test('Done says so once, after the camera is shut, and names the photos of the session', async () => {
  const c = await camera();
  await c.open();
  await c.shoot(); await c.shoot();
  assert.equal(c.closed.length, 0);
  await c.press('zcam-live-done', 1000);
  assert.equal(c.isOpen(), false);
  assert.equal(c.closed.length, 1);
  const d = c.closed[0];
  assert.deepEqual(Object.keys(d).sort(), ['capture_uids', 'for', 'reason', 'saved', 'shots']);
  assert.deepEqual([d.reason, d.shots, d.capture_uids.length, d.for], ['done', 2, 2, null]);
  assert.equal(c.saved.length, 2);
  for (const s of c.saved) { assert.ok(d.capture_uids.includes(s._capture_uid), 'each photo announces itself by one of those ids'); }

  await c.open();
  await c.press('zcam-live-done', 1000);
  assert.deepEqual([c.closed[1].reason, c.closed[1].shots, c.closed[1].capture_uids], ['done', 0, []], 'the next session starts empty');
  await c.press('zcam-live-done');
  assert.equal(c.closed.length, 2, 'a camera that is not open announces nothing');
});

test('the other ways out say which they were', async () => {
  const c = await camera();
  await c.open(); await c.press('zcam-live-close', 1000);
  await c.open(); await c.back(); await c.p.after(1000);
  await c.open(); c.track.on.ended(); await c.p.after(1500);
  assert.deepEqual(c.closed.map((d) => d.reason), ['close', 'back', 'stopped']);
  assert.deepEqual(c.opened, [], 'Back closed only the camera');
});

/* ── the look at the last photo ── */

test('the last photo stays in the corner and opens a look at it', async () => {
  const c = await camera();
  await c.open();
  const corner = c.$('#zcam-live-thumb'), look = c.$('#zcam-live-peek');
  assert.equal(corner.tagName, 'BUTTON');
  assert.ok(!corner.classList.contains('zcam-live-thumb-on') && corner.tabIndex === -1, 'nothing there to press before the first photo');
  corner.click();
  assert.equal(look.hidden, true);

  await c.shoot(); await c.p.after(5000);
  const first = c.$('#zcam-live-thumb-img').src;
  assert.ok(corner.classList.contains('zcam-live-thumb-on') && corner.tabIndex === 0 && /^blob:/.test(first), 'still there five seconds later');
  await c.press('zcam-live-thumb');
  assert.equal(look.hidden, false);
  assert.equal(c.$('#zcam-live-peek-img').src, first);
  assert.equal(c.$('#zcam-live-peek-all').style.display, 'none', 'Media is not here: no way to it is offered');
  assert.ok(c.isOpen() && c.closed.length === 0, 'the camera runs on under it');

  await c.press('zcam-live-peek-back');
  assert.equal(look.hidden, true);
  await c.shoot();
  const second = c.$('#zcam-live-thumb-img').src;
  assert.notEqual(second, first);
  assert.ok(c.p.urls.dropped.includes(first), 'one photo is kept in memory, not all of them');
  await c.press('zcam-live-done', 1000);
  assert.ok(c.p.urls.dropped.includes(second) && c.$('#zcam-live-thumb-img').src === '' && !corner.classList.contains('zcam-live-thumb-on'), 'closing puts it away');
});

test('Back closes the look first, and the next Back the camera', async () => {
  const c = await camera();
  await c.open(); await c.shoot(); await c.press('zcam-live-thumb');
  await c.back();
  assert.ok(c.$('#zcam-live-peek').hidden && c.isOpen() && c.closed.length === 0);
  await c.back(); await c.p.after(1000);
  assert.equal(c.isOpen(), false);
  assert.deepEqual(c.closed.map((d) => d.reason), ['back']);
  assert.deepEqual(c.opened, [], 'the app underneath stayed open');
});

test('"See all photos" closes the camera, never as Done, and opens Media once', async () => {
  const c = await camera({ globals: { ZMLMedia: {}, zmlApp: { fullscreenAppId: 'zdz-media-all' } } });
  const loaded = [];
  c.p.win.Bridge.loadApp = (id) => loaded.push([id, JSON.stringify(c.p.win.history.state)]);
  await c.open(); await c.shoot(); await c.press('zcam-live-thumb');
  assert.notEqual(c.$('#zcam-live-peek-all').style.display, 'none');
  await c.press('zcam-live-peek-all', 2000);
  assert.equal(c.isOpen(), false);
  assert.deepEqual(c.closed.map((d) => d.reason), ['closed']);
  assert.deepEqual(loaded, [['zdz-media-all', 'null']], 'after the camera\'s own history entry is back off');
});

/* ── what a photo is for ── */

test('what another app opened the camera for rides every photo of that session, a Project\'s id whole', async () => {
  const c = await camera();
  const it = { app: 'route-planner', kind: 'trailer_start', ref: PROJECT };
  await c.launch({ for: it });
  await c.shoot(); await c.shoot(); await c.press('zcam-live-done', 1500);
  assert.equal(c.sent.length, 2);
  for (const f of c.sent) { assert.deepEqual([f.for_app, f.for_kind, f.for_ref], [it.app, it.kind, PROJECT]); }
  assert.deepEqual(c.closed[0].for, it, 'the close names what the session was for');

  await c.open(); await c.shoot(); await c.press('zcam-live-done', 1500);
  assert.ok(!('for_app' in c.sent[2]) && c.closed[1].for === null, 'a photo from the widget\'s own button is for nothing');
});

test('every launch sets it or clears it, and a launch for another app is not for an earlier job', async () => {
  const c = await camera();
  await c.launch({ job_id: 77 }); await c.shoot(); await c.press('zcam-live-done', 1500);
  await c.launch({ for: { app: 'route-planner', kind: 'sign', ref: 'p12' } }); await c.shoot(); await c.press('zcam-live-done', 1500);
  await c.launch({}); await c.shoot(); await c.press('zcam-live-done', 1500);
  assert.deepEqual(c.sent.map((f) => [f.job_id || '', f.for_ref || '']), [['77', ''], ['', 'p12'], ['', '']]);
});

test('a word out of its shape drops all three', async () => {
  const c = await camera();
  for (const bad of [{ app: 'route-planner', kind: 'sign', ref: 'p12 OR 1' }, { app: 'Route Planner', kind: 'sign', ref: 'p12' }, { app: 'route-planner', kind: 'sign' }, 'p12', { app: 'route-planner', kind: 'sign', ref: 'x'.repeat(41) }]) {
    await c.launch({ for: bad }); await c.shoot(); await c.press('zcam-live-done', 1500);
  }
  assert.equal(c.sent.length, 5);
  assert.ok(c.sent.every((f) => !('for_app' in f) && !('for_kind' in f) && !('for_ref' in f)));
});

test('a photo that waits for the network keeps what it was for; a long session keeps it too', async () => {
  const c = await camera();
  c.answer.of = () => ({ status: 500, body: { success: false, data: 'x' } });
  await c.launch({ for: { app: 'route-planner', kind: 'sign', ref: 'p14' } });
  await c.p.after(11 * 60 * 1000);
  await c.shoot(); await c.press('zcam-live-done', 500);
  assert.equal(c.rows()[0].meta.for.ref, 'p14', 'it is on the durable record');
  assert.equal(c.closed[0].for.ref, 'p14');
  c.answer.of = () => ({ status: 200, body: { success: true, data: { media_id: 9 } } });
  c.p.win.dispatchEvent(new c.p.win.Event('online')); await c.p.after(500);
  assert.equal(c.sent.at(-1).for_ref, 'p14');
  assert.equal(c.rows().length, 0);
});

test('with the phone\'s own camera it lasts ten minutes at most', async () => {
  const c = await camera({ noCamera: true });
  const pick = async () => { const i = c.$('#zcam-w-file'); i.files = [new File(['bytes'], 'IMG_1.jpg', { type: 'image/jpeg' })]; i.dispatchEvent(new c.p.win.Event('change')); await c.p.after(1500); };
  await c.launch({ for: { app: 'route-planner', kind: 'sign', ref: 'p16' } }); await pick();
  assert.equal(c.sent[0].for_ref, 'p16');
  await c.p.after(10 * 60 * 1000); await pick();
  assert.ok(!('for_ref' in c.sent[1]));
  await c.launch({ for: { app: 'route-planner', kind: 'sign', ref: 'p17' } });
  c.$('#zcam-w-capture').click(); await pick();
  assert.ok(!('for_ref' in c.sent[2]), 'the widget\'s own button is for nothing, though no close ever cleared it');
});

/* ── refused by the photo check ── */

test('a refused photo says why, offers only Discard, and is never sent again', async () => {
  const c = await camera();
  c.answer.of = (f, n) => (n === 1 ? { status: 200, body: { success: false, data: { code: 'not_a_photo', message: WORDS } } } : { status: 500, body: { success: false, data: 'x' } });
  await c.open(); await c.shoot(); await c.shoot(); await c.press('zcam-live-done', 500);
  const refused = c.$('.zcam-w-q-item-refused'), failed = c.$('.zcam-w-q-item-failed');
  assert.equal(refused.querySelector('.zcam-w-q-label').textContent, WORDS);
  assert.ok(!refused.querySelector('.zcam-w-q-retry') && refused.querySelector('.zcam-w-q-discard') && !refused.classList.contains('zcam-w-q-item-failed'));
  assert.equal(failed.querySelector('.zcam-w-q-label').textContent, 'Upload failed');
  assert.ok(failed.querySelector('.zcam-w-q-retry'));
  assert.equal(c.$('#zcam-w-q-summary'), null, 'one failed upload, not two');

  const uid = c.sent[0].capture_uid, times = () => c.sent.filter((f) => f.capture_uid === uid).length;
  for (let i = 0; i < 3; i++) { c.p.win.dispatchEvent(new c.p.win.Event('online')); await c.p.after(61000); }
  assert.equal(times(), 1, 'not by a reconnect, not by the backoff');
  assert.ok(c.sent.length > 2, 'the failed one was sent again');

  const row = c.rows().find((r) => r.capture_uid === uid);
  assert.ok(row.refused === true && row.refused_msg === WORDS && row.lease_owner === 'refused' && row.lease_until > Date.UTC(2100, 0), 'held under a lease no uploader owns');
  assert.equal(await c.p.win.ZCamQueue.claim(row.id, 'sw', 1000), null, 'so the service worker cannot take it either');

  // the page again, later, on the same phone
  const again = await camera({ globals: { indexedDB: c.idb } });
  assert.equal(again.$('.zcam-w-q-item-refused .zcam-w-q-label').textContent, WORDS);
  again.p.win.dispatchEvent(new again.p.win.Event('online')); await again.p.after(61000);
  assert.ok(again.sent.every((f) => f.capture_uid !== uid), 'nor after a reload');
  const del = () => again.$('.zcam-w-q-item-refused .zcam-w-q-discard');
  del().click(); await again.p.after(100);
  assert.ok(del(), 'the first tap only asks');
  del().click(); await again.p.after(1000);
  assert.equal(del(), null);
  assert.ok(!c.idb.rows('zdz-camera', again.p.win.ZCamQueue.STORE).some((r) => r.capture_uid === uid));
});

test('refused with no words of its own: the page has a sentence', async () => {
  const c = await camera({ cfg: { refused: 'This doesn\'t look like a real photo, so it wasn\'t added.' } });
  c.answer.of = () => ({ status: 200, body: { success: false, data: { code: 'not_a_photo' } } });
  await c.open(); await c.shoot(); await c.press('zcam-live-done', 500);
  assert.match(c.$('.zcam-w-q-item-refused .zcam-w-q-label').textContent, /^This doesn't look like a real photo/);
});

/* ── the photo reader's line ── */

test('the reader\'s line shows only while the server sends its words, as text, and hides for the day', async () => {
  const none = await camera();
  await none.open();
  assert.equal(none.$('#zcam-live-see'), null);
  await none.shoot();
  assert.equal(none.sent[0].see_shown, 'none');

  const words = 'Photos you take here are read by the business\'s own computer. <b>Really</b>.';
  const c = await camera({ cfg: { seeLine: words, seeMode: 'watch' } });
  await c.open();
  const line = c.$('#zcam-live .zcam-live-top #zcam-live-see');
  assert.ok(line && !line.hidden);
  assert.equal(line.querySelector('.zcam-live-see-txt').textContent, words);
  assert.equal(line.querySelector('b'), null, 'never as HTML');
  await c.shoot();
  assert.equal(c.sent[0].see_shown, 'watch');
  line.querySelector('.zcam-live-see-x').click();
  assert.equal(line.hidden, true);
  await c.press('zcam-live-done', 1000); await c.open();
  assert.equal(c.$('#zcam-live-see').hidden, true, 'hidden for the rest of the day');
  await c.press('zcam-live-done', 1000); await c.p.after(24 * 3600 * 1000); await c.open();
  assert.equal(c.$('#zcam-live-see').hidden, false, 'and back tomorrow');
});

test('new words show again the same day, and each photo says what its line meant', async () => {
  const c = await camera({ cfg: { seeLine: 'It is only read.', seeMode: 'watch' } });
  await c.open(); c.$('.zcam-live-see-x').click(); await c.press('zcam-live-done', 1000);
  c.p.win.zcamWidget.seeLine = 'A photo of a yard sign is logged for you to confirm.';
  c.p.win.zcamWidget.seeMode = 'on';
  await c.open();
  assert.equal(c.$('#zcam-live-see').hidden, false);
  await c.shoot();
  assert.equal(c.sent[0].see_shown, 'on');
  c.p.win.zcamWidget.seeMode = 'perhaps';
  await c.shoot();
  assert.equal(c.sent[1].see_shown, 'watch', 'a word it does not know never means a photo may be acted on');
});

test('a photo from the phone\'s own camera says no line was shown', async () => {
  const c = await camera({ noCamera: true, cfg: { seeLine: 'It is only read.', seeMode: 'on' } });
  const i = c.$('#zcam-w-file'); i.files = [new File(['bytes'], 'IMG_1.jpg', { type: 'image/jpeg' })];
  i.dispatchEvent(new c.p.win.Event('change')); await c.p.after(1500);
  assert.equal(c.sent[0].see_shown, 'none');
});
