/*
 * Media's page for an account in Privacy View, the shipped script run whole on a small stand-in page.
 *
 *   it looks and nothing else: no title, no drawings asked for, a clip never played, "hidden in Privacy View" in words;
 *   it may ask a person to show it one picture: the platform's bar is put under a photo and taken away again, and only
 *   while that ask is allowed does the viewer (never a tile) use the approval's own address;
 *   a person's page is as it always was.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, read, settle } from './support/mini-dom.mjs';

const surface = (file, cls) => { const s = read('zorderz-apps/apps/media/inc/' + file); const at = s.indexOf('<div class="' + cls + '"'); return s.slice(at, s.indexOf('<?php\n\t}', at) < 0 ? undefined : s.indexOf('<?php\n\t}', at)).replace(/<\?php[\s\S]*?\?>/g, ''); };
const FULL = surface('class-zml-fullscreen-app.php', 'zml-fs');
const at = (id) => 'https://app.example.com/?zdz_media=0' + id + '&t=abcdef0123456789';
const item = (id, more = {}) => Object.assign({ id, title: '', note: '', media_type: 'photo', source_app: 'zdz-camera', thumbnail_url: at(id) + '&s=thumb', thumbnail_2x_url: at(id) + '&s=thumb2', file_url: at(id), privacy: 'team',
  created_at: '2027-03-09 09:00:00', captured_at: null, day: '2027-03-09', gps_lat: null, gps_lng: null, is_owner: false, uploader_initials: '', owner_initials: '', can_move: false, owner_id: 0, can_delete: false, tags: [], can_tag: false,
  can_share: false, can_rotate: false, marks_n: 0, notes_n: 0, can_mark: false, is_video: false, duration_ms: 0, reel_id: '', seq: 0, pv: true }, more);

/** The gallery on a page. o.cfg: what the server told it; o.items: its list; o.ask: false for a site without asks. */
async function gallery(o = {}) {
  const asked = [], bars = [], marks = [];
  const layer = { hide() {}, set(v) { marks.push(['set', v]); }, load(id, o) { marks.push(o ? ['load', id, o] : ['load', id]); this.photoId = id; return null; }, edit(o) { marks.push(['edit', o]); }, on() {}, count: () => 0, notes: () => 0, mine: () => null, canMark: () => true, cancel() {}, photoId: 0 };
  const images = [];
  class Picture { constructor() { images.push(this); } set src(v) { this.url = v; } get src() { return this.url; } }
  const globals = {
    Image: Picture,
    zmlApp: Object.assign({ ajaxurl: '/ajax', nonce: 'n', user_id: 60, is_admin: '', pageSize: '40', maxUploadBytes: '0', fullscreenAppId: 'zdz-media-all' }, o.cfg || {}),
    ZDZ: { ui: {
      ajax: (action, f) => { asked.push([action, f]); return Promise.resolve(action === 'zml_list' ? { items: o.items || [], has_more: false, offset: 0, cursor: '', scope: f.scope, today: '2027-03-10' } : {}); },
      rest: () => Promise.reject(new Error('refused')), toast() {}, toastError() {}, busy: (b, w) => Promise.resolve().then(w), loadingHtml: (s) => '<p>' + s + '</p>', personChip: (i) => '<b>' + i + '</b>',
      marks: { attach: () => layer, panel() {}, outline() {} },
    } },
  };
  if (o.ask !== false) { globals.ZDZPvAsk = { mount: (el, id, cb) => { bars.push(['mount', id]); el._cb = cb; }, unmount: (el) => { bars.push(['unmount']); el._cb = null; } }; }
  const p = page({ html: '<div id="app-body">' + FULL + '</div>' + (o.banner ? '<div id="zdz-pv-banner"></div>' : ''), globals });
  p.run('zorderz-apps/apps/media/assets/js/media.js');
  p.win.ZMLMedia.mountFullscreen(p.$('#zml-fs'));
  await p.after(200);
  return {
    p, $: p.$, asked, bars, marks, images,
    img: () => p.$('#zml-lb-img').getAttribute('src'), info: () => p.$('#zml-lb-info').textContent,
    async open(n) { p.$$('#zml-fs .zml-cell')[n].click(); await p.after(100); },
    async next() { p.$('#zml-lb-next').click(); await p.after(100); },
    async allow(id) { p.$('#zml-lb-pvask')._cb.onAllowed(1900000000, id); await settle(); },
    async ended() { p.$('#zml-lb-pvask')._cb.onEnded(); await settle(); },
  };
}
const PV = { pv: '1' };   // as WordPress writes a true

test('for the account: no title, no note, no drawings asked for, and it says so', async () => {
  const g = await gallery({ cfg: PV, items: [item(41, { marks_n: 2, notes_n: 1 })] });
  assert.equal(g.$('.zml-cell-title').textContent, 'Title hidden');
  await g.open(0);
  assert.match(g.info(), /Camera .* 2 drawings, 1 note$/);
  assert.equal(g.$('#zml-lb-note-ro').textContent, 'Title and note: hidden in Privacy View');
  assert.equal(g.$('#zml-lb-img').alt, 'Photo hidden in Privacy View');
  assert.deepEqual(g.marks, [['set', null]], 'the drawings are never loaded');
  for (const b of ['#zml-lb-draw', '#zml-lb-marks', '#zml-lb-share', '#zml-lb-rotate', '#zml-lb-danger', '#zml-lb-vis']) { assert.equal(g.$(b).style.display, 'none', b); }
  assert.deepEqual([...new Set(g.asked.map((a) => a[0]))], ['zml_list'], 'it asks the server for its list and nothing else');
});

test('a clip is its placeholder, never played, with its length', async () => {
  const g = await gallery({ cfg: PV, items: [item(43, { media_type: 'video', is_video: true, duration_ms: 12400 })] });
  await g.open(0);
  assert.equal(g.$('#zml-lb-video').style.display, 'none');
  assert.equal(g.$('#zml-lb-video').getAttribute('src'), null);
  assert.equal(g.img(), at(43) + '&s=thumb');
  assert.match(g.info(), /Clip 0:12$/);
  assert.deepEqual(g.bars, [], 'and it cannot be asked for');
});

test('the ask bar goes under a picture, moves with it, and is taken away', async () => {
  const g = await gallery({ cfg: PV, items: [item(41), item(42), item(43, { media_type: 'video', is_video: true }), item(44, { media_type: 'sketch' }), item(45, { media_type: 'scan' })] });
  await g.open(0);
  const box = g.$('#zml-lb-pvask');
  assert.ok(!box.hidden && g.$('#zml-lb-meta').firstElementChild === box, 'first in the details');
  await g.next(); await g.next();
  assert.equal(box.hidden, true, 'a clip has none');
  await g.next();
  assert.equal(box.hidden, false);
  await g.next();
  assert.equal(box.hidden, true, 'nor has a 3D scan');
  assert.deepEqual(g.bars, [['mount', 41], ['unmount'], ['mount', 42], ['unmount'], ['mount', 44], ['unmount']]);
  g.$('#zml-lb-prev').click(); await g.p.after(100);
  g.$('#zml-lb-close').click(); await g.p.after(500);
  assert.deepEqual(g.bars.slice(-2), [['mount', 44], ['unmount']], 'closing the viewer takes it away');
});

test('while an ask is allowed, the viewer alone uses the approval\'s address', async () => {
  const g = await gallery({ cfg: PV, items: [item(41), item(42)] });
  await g.open(0);
  await g.allow(31);
  assert.equal(g.img(), at(41) + '&zdz_pva=31');
  // the full-size picture that was on its way when the approval came must not replace it
  g.images.forEach((i) => i.onload && i.onload());
  assert.equal(g.img(), at(41) + '&zdz_pva=31');
  assert.ok(g.p.$$('#zml-fs .zml-cell img').every((i) => !/zdz_pva/.test(i.outerHTML)), 'never a tile');
  await g.ended();
  assert.equal(g.img(), at(41), 'when it ends: the plain address');

  await g.allow(32);
  const cb = g.$('#zml-lb-pvask')._cb;
  await g.next();
  assert.ok(!/zdz_pva/.test(g.img()));
  cb.onAllowed(1900000000, 33); await settle();
  assert.ok(!/zdz_pva/.test(g.img()), 'an answer for a photo no longer shown changes nothing on the screen');
  g.$('#zml-lb-prev').click(); await g.p.after(100);
  assert.ok(!/zdz_pva/.test(g.img()), 'opened again, a photo starts at its plain address until its bar says "allowed" again');
});

test('a site without asks draws no bar; the details keep clear of the platform\'s bar', async () => {
  const g = await gallery({ cfg: PV, items: [item(41)], ask: false, banner: true });
  g.$('#zdz-pv-banner').rect = { height: 30.4 };
  g.p.win.getComputedStyle = () => ({ paddingBottom: '12px' });
  await g.open(0);
  assert.equal(g.$('#zml-lb-pvask').hidden, true);
  assert.equal(g.$('#zml-lb-meta').style.paddingBottom, 'calc(43px + env(safe-area-inset-bottom, 0px))');
});

test('what is deleted is called what it is', async () => {
  const mine = { is_owner: true, can_delete: true, pv: undefined };
  const g = await gallery({ items: [item(41, mine), item(43, { ...mine, media_type: 'video', is_video: true }), item(44, { ...mine, media_type: 'sketch', source_app: 'zdz-sketch-pad' })] });
  await g.open(0);
  assert.equal(g.$('#zml-lb-del-word').textContent, 'Delete photo');
  await g.next();
  assert.equal(g.$('#zml-lb-del-word').textContent, 'Delete video');
  g.$('#zml-lb-del').click(); await g.p.after(20);
  assert.equal(g.$('#zml-cf-title').textContent, 'Delete this video?');
  g.$('#zml-cf-confirm').click();
  assert.equal(g.$('#zml-cf-cancel').textContent, 'Keep video');
  g.$('#zml-cf-cancel').click(); await g.p.after(20);
  await g.next();
  assert.equal(g.$('#zml-lb-del-word').textContent, 'Delete sketch');
});

test('a person\'s page is as it was', async () => {
  const mine = item(41, { title: 'East porch', note: 'scratched', is_owner: true, can_mark: true, can_share: true, can_rotate: true, can_delete: true, pv: undefined });
  const clip = item(43, { media_type: 'video', is_video: true, duration_ms: 12400 });
  for (const cfg of [{}, { pv: '' }, { pv: '0' }, { pv: false }]) {
    const g = await gallery({ cfg, items: [mine, clip], banner: true });
    assert.equal(g.$('.zml-cell-title').textContent, 'East porch');
    await g.open(0);
    assert.equal(g.$('#zml-lb-img').alt, 'East porch');
    assert.equal(g.$('#zml-lb-note').value, 'scratched');
    assert.deepEqual(g.marks, [['load', 41]]);
    assert.ok(g.$('#zml-lb-share').style.display === '' && g.$('#zml-lb-draw').style.display === '');
    assert.equal(g.$('#zml-lb-meta').style.paddingBottom, '');
    await g.next();
    assert.equal(g.$('#zml-lb-video').getAttribute('src'), clip.file_url, 'a clip plays');
    assert.deepEqual(g.bars, []);
  }
  for (const pv of ['1', 'true', 'yes', true, 1]) { assert.equal((await gallery({ cfg: { pv }, items: [mine] })).$('.zml-cell-title').textContent, 'Title hidden', 'any word that is not a plain no: ' + pv); }
});

test('a photo another app opens brings where its drawings belong, and that app hears when they changed', async () => {
  const told = [];
  const g = await gallery({ items: [] });
  const grant = { zprj_g: 'g', zprj_e: '9' };
  g.p.win.ZMLMedia.openItems([item(52, { can_mark: true, mark_context: 'project:01J8ZQ4T7M0000000000000001', mark_query: grant, on_marks: (...a) => told.push(a) }), item(53, { can_mark: true })], 0);
  await g.p.after(100);
  assert.deepEqual([g.marks[0][1], g.marks[0][2].query], [52, grant]);
  g.$('#zml-lb-draw').click();
  const [, o] = g.marks.find((m) => m[0] === 'edit');
  assert.deepEqual([o.id, o.context, o.query], [52, 'project:01J8ZQ4T7M0000000000000001', grant]);
  o.done({ id: 52, layers: [{ strokes: [{ n: 'here' }, {}] }] }, true);
  assert.deepEqual(told, [[1, 1, false], [1, 1, true]], 'how many there are now, and that one was saved');
  await g.next();
  g.marks.length = 0;
  g.$('#zml-lb-draw').click();
  assert.deepEqual([g.marks[0][1].context, g.marks[0][1].query], ['', undefined], 'a photo of the gallery is drawn on as before');
});
