/*
 * Add 3D, the shipped scripts run whole on a small stand-in page, with a stand-in gateway that keeps the bytes it is sent.
 *
 *   each file is read on the page, and the list says whether its 3D is still there;
 *   a file goes to the gateway whole, in parts, and never to the site; a passing trouble is tried again by itself;
 *   Try again sends only what is still missing, and an upload that cannot go on is begun afresh;
 *   Cancel stops it and lets it go; Add 3D is offered only to someone the server says may use it;
 *   the viewer says what a 3D file holds and asks for fresh addresses before the old ones run out.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, read } from './support/mini-dom.mjs';

const MiB = 1048576, PART = 8 * MiB, GATE = 'https://zdz-media-gate.example.workers.dev';

/* ── made-up files, built box by box ── */
const u32 = (...n) => { const b = Buffer.alloc(4 * n.length); n.forEach((v, i) => b.writeInt32BE(v | 0, i * 4)); return b; };
const box = (type, ...parts) => { const body = Buffer.concat(parts.map((x) => (typeof x === 'string' ? Buffer.from(x, 'latin1') : x))); return Buffer.concat([u32(8 + body.length), Buffer.from(type, 'latin1'), body]); };
const zero = (n) => Buffer.alloc(n);
const hdlr = (is) => box('hdlr', zero(8), is, zero(12));
const NOTES = { 'com.apple.quicktime.model': 'Phone Model 12', 'com.apple.quicktime.location.ISO6709': '+10.2500+020.5000+012.000/', 'com.apple.quicktime.creationdate': '2027-03-09T09:15:00-0500' };
function video({ codec = 'hvc1', inside = [], sound = true, notes = NOTES } = {}) {
  const size = Buffer.alloc(78); size.writeUInt16BE(1920, 24); size.writeUInt16BE(1080, 26);
  const track = (is, entry) => box('trak', box('mdia', hdlr(is), box('minf', box('stbl', box('stsd', zero(4), u32(1), entry)))));
  const keys = Object.keys(notes), values = Object.values(notes);
  const item = (i, text) => { const data = box('data', u32(1, 0), text); return Buffer.concat([u32(8 + data.length, i + 1), data]); };
  return Buffer.concat([
    box('ftyp', 'qt  ', zero(4), 'qt  '), box('wide'),
    box('moov', box('mvhd', zero(12), u32(600, 7500), zero(80)), track('vide', box(codec, size, ...inside)), ...(sound ? [track('soun', box('mp4a', zero(28)))] : []),
      box('meta', hdlr('mdta'), box('keys', zero(4), u32(keys.length), ...keys.map((k) => box('mdta', k))), box('ilst', ...values.map((v, i) => item(i, v))))),
    box('mdat', 'moving pictures'),
  ]);
}
const BOTH = [box('lhvC', zero(8)), box('hfov', u32(63400)), box('vexu', box('eyes', box('stri', zero(4), Buffer.from([3])), box('cams', box('blin', zero(4), u32(19240))), box('cmfy', box('dadj', zero(4), u32(200)))))];
const heic = ({ pair = 0, props = [] } = {}) => Buffer.concat([box('ftyp', 'heic', zero(4), 'mif1heic'), box('meta', zero(4), ...(pair ? [box('grpl', box('ster', zero(4), u32(1, pair)))] : []), box('iprp', box('ipco', ...props)))]);
const DEPTH = box('auxC', zero(4), 'urn:example:aux:depth\0');
const ply = (n) => Buffer.from('ply\nformat binary_little_endian 1.0\nelement vertex ' + n + '\nend_header\n', 'latin1');
const las = (n) => { const b = Buffer.alloc(300); b.write('LASF', 0, 'latin1'); b.writeUInt32LE(n, 107); return b; };
const pad = (b, to) => { const out = Buffer.alloc(to, 0x5a); b.copy(out); for (let i = b.length; i < to; i += 4096) { out.writeUInt32BE(i, i + 4 > to ? to - 4 : i); } return out; };
const file = (bytes, name) => new File([bytes], name, { lastModified: 1800000000000 });

/** The page's two scripts, a site and a gateway. */
async function app(o = {}) {
  const site = [], gate = [], said = [], store = new Map(), images = [];
  const st = { next: 0, busy: [], refuse: [], loads: 0 };
  const trouble = (kind, status, body) => Object.assign(new Error('trouble'), { kind, status, body });
  const D3 = { on: true, part: PART, max: 4294967296, accept: '.heic,.heif,.mov,.mp4,.m4v,image/heic,video/quicktime', scans: '.ply,.las,.laz,.e57,.xyz,.pts,.pcd,.obj,.usdz,.zip' };
  const ui = {
    toast: (m) => said.push(m), toastError() {}, busy: (b, w) => Promise.resolve().then(w), loadingHtml: (s) => '<p>' + s + '</p>', personChip: () => '', rest: () => Promise.reject(new Error('refused')),
    marks: { attach: () => ({ hide() {}, set() {}, load: () => null, on() {}, count: () => 0, notes: () => 0, mine: () => null, canMark: () => false, cancel() {}, photoId: 0 }), panel() {}, outline() {} },
    async ajax(action, body) {
      const f = body instanceof FormData ? Object.fromEntries(body) : body;
      site.push([action, f]);
      if (action === 'zml_list') { st.loads++; return { items: o.items || [], has_more: false, offset: 0, scope: f.scope }; }
      if (action === 'zml_item') { return { item: o.fresh && o.fresh(site.filter((s) => s[0] === 'zml_item').length) }; }
      if (st.refuse.length) { throw Object.assign(new Error(st.refuse.shift()), { kind: 'app' }); }
      if (action === 'zml_3d_begin') { return { gate: GATE, ticket: 'ticket-' + ++st.next, key: 'v1/2027/03/file' + st.next + f.name.slice(f.name.lastIndexOf('.')), part: PART, kind: '' }; }
      return { item: { id: 41 }, batch_id: f.batch_id };
    },
    async request(url, r) {
      const at = url.slice(GATE.length), text = typeof r.body === 'string' ? JSON.parse(r.body) : null;
      gate.push({ at, method: r.method, state: (r.headers || {})['X-Zdz-State'], body: text });
      const fail = st.busy.find((b) => at.startsWith(b.at));
      if (fail) {
        if (!--fail.times) { st.busy.splice(st.busy.indexOf(fail), 1); }
        if (fail.offline) { throw trouble('offline'); }
        if (fail.status >= 500) { throw trouble('server', fail.status, JSON.stringify({ ok: false, error: fail.error })); }
        return { ok: false, error: fail.error };
      }
      if (at === '/up/begin') { const id = 'st-' + text.t; store.set(id, { parts: new Map(), whole: null }); return { ok: true, st: id, part: PART, parts: Math.ceil(o.sizes[text.t] / PART) }; }
      const up = store.get(text ? text.st : r.headers['X-Zdz-State']);
      if (at === '/up/finish') { up.whole = Buffer.concat(text.parts.map((p) => up.parts.get(p.n))); return { ok: true, n: up.whole.length }; }
      if (at === '/up/abort') { up.gone = true; return { ok: true }; }
      const n = +at.split('n=')[1];
      up.parts.set(n, Buffer.from(await r.body.arrayBuffer()));
      return { ok: true, n, etag: 'e' + n };
    },
  };
  class Picture { constructor() { images.push(this); Object.assign(this, { naturalWidth: 4032, naturalHeight: 3024 }); } set src(v) { this.url = v; if (v.startsWith('blob:')) { setImmediate(() => this.onload && this.onload()); } } get src() { return this.url; } }
  const full = read('zorderz-apps/apps/media/inc/class-zml-fullscreen-app.php'), from = full.indexOf('<div class="zml-fs"');
  const p = page({
    html: '<div id="app-body">' + full.slice(from, full.indexOf('<?php\n\t}', from)).replace(/<\?php[\s\S]*?\?>/g, '') + '</div>',
    globals: {
      Image: Picture, zdzData: { l10n: o.l10n || { decimal: '.', thousands: ',' } },
      exifr: { parse: async () => { const w = p.win; return o.exif ? o.exif(w) : null; } },
      zmlApp: Object.assign({ ajaxurl: '/ajax', nonce: 'n', user_id: 7, is_admin: '', pageSize: '40', maxUploadBytes: '0', fullscreenAppId: 'zdz-media-all', d3: Object.assign(D3, o.d3 || {}) }, o.cfg || {}),
      ZDZ: { ui },
    },
  });
  p.run('zorderz-apps/apps/media/assets/js/media.js');
  p.win.ZMLMedia.mountFullscreen(p.$('#zml-fs'));
  if (o.late !== true) { p.run('zorderz-apps/apps/media/assets/js/zml-3d.js'); }
  await p.after(200);
  const a = {
    p, $: p.$, site, gate, said, store, st, images,
    rows: () => p.$$('.zml3d-row').map((r) => r.seen),
    go: () => p.$('#zml3d-go'),
    /** Let the page work until this is so (or a page's minute has gone by with no change). */
    async until(cond, why) { for (let i = 0; i < 400 && !cond(); i++) { await p.after(500); } assert.ok(cond(), why + ': ' + JSON.stringify(a.rows())); },
    async open() { p.$('[data-action="add3d"]').click(); await p.after(10); },
    async pick(...files) { p.$('#zml3d-in-media').files = files; p.$('#zml3d-in-media').dispatchEvent(new p.win.Event('change')); await a.until(() => a.rows().every((r) => !/Reading/.test(r)), 'the files are read'); },
    async send() { a.go().click(); await a.until(() => a.go().textContent !== 'Uploading…', 'the upload ends'); },
    calls: (at) => gate.filter((g) => g.at.startsWith(at)),
    dones: () => site.filter((s) => s[0] === 'zml_3d_done').map((s) => s[1]),
  };
  return a;
}

test('each file is read on the page, and the list says whether its 3D is there', async () => {
  const a = await app();
  const said = async (bytes, name) => (await a.p.win.ZML3D.inspect(file(bytes, name)));
  const v = await said(video({ inside: BOTH }), 'IMG_1001.MOV');
  assert.deepEqual([v.kind, v.views, v.baseline_mm, v.fov_deg, v.disparity, v.duration_ms, v.sound, v.frame, v.codec, v.model, v.location], ['spatial_video', 2, 19.24, 63.4, 2, 12500, true, '1920x1080', 'hvc1', 'Phone Model 12', true]);
  assert.deepEqual([...v.verdict], ['kept', '3D kept: both eyes', 'Lenses 19.2 mm apart']);
  const words = async (bytes, name) => [...(await said(bytes, name)).verdict].join(' | ');
  assert.match(await words(video({ codec: 'avc1' }), 'a.mov'), /^lost \| Flat: this copy was converted \| Only one view/);
  assert.match(await words(video(), 'a.mov'), /^lost \| Flat video/);
  assert.match(await words(video({ inside: [BOTH[0]] }), 'a.mov'), /^info \| Two views/);
  assert.match(await words(heic({ pair: 2, props: [box('cmin', zero(8))] }), 'a.heic'), /^kept \| 3D kept: both pictures \| With the lens/);
  assert.match(await words(heic({ props: [DEPTH] }), 'a.heic'), /^kept \| Depth kept/);
  assert.match(await words(heic(), 'a.heic'), /^lost \| Flat photo/);
  assert.match(await words(ply(1234567), 'a.ply'), /^kept \| 3D scan: 1,234,567 points/);
  assert.match(await words(las(5000), 'a.las'), /^kept \| 3D scan: 5,000 points/);
  assert.match(await words(Buffer.from([0xff, 0xd8, 0xff, 0xe0, 1, 2, 3, 4, 5, 6, 7, 8]), 'a.jpg'), /^lost \| Flat: converted to JPEG/);
  for (const [bytes, name] of [[video({ inside: BOTH }), 'a.avi'], [Buffer.from('hello'), 'a.txt'], [Buffer.alloc(0), 'a.mov'], [box('ftyp', 'heic', zero(4)).subarray(0, 14), 'a.heic']]) {
    const i = await said(bytes, name);
    assert.ok(!i.kind || i.verdict[0] === 'info', name + ' is not said to be 3D');
  }
});

test('a camera\'s name is taken from the file only when it is a plain name; numbers are written as the business writes them', async () => {
  const a = await app({ l10n: { decimal: ',', thousands: '.' } });
  const odd = await a.p.win.ZML3D.inspect(file(video({ inside: BOTH, notes: { 'com.apple.quicktime.model': '<img src=x>' } }), 'a.mov'));
  assert.equal(odd.model, undefined);
  assert.equal(odd.verdict[2], 'Lenses 19,2 mm apart');
  assert.equal((await a.p.win.ZML3D.inspect(file(ply(1234567), 'a.ply'))).verdict[1], '3D scan: 1.234.567 points');
});

test('a file goes to the gateway whole, in parts, and never to the site', async () => {
  const MOV = pad(video({ inside: BOTH }), PART + 3 * MiB + 5), PLY = ply(123456);
  const a = await app({ sizes: { 'ticket-1': MOV.length, 'ticket-2': PLY.length } });
  await a.open();
  await a.pick(file(MOV, 'IMG_1001.MOV'), file(Buffer.from([0xff, 0xd8, 0xff, 0xe0, 1, 2, 3, 4, 5, 6, 7, 8]), 'IMG_1002.JPG'), file(PLY, 'shelf A.ply'));
  assert.match(a.rows()[1], /IMG_1002\.JPG .*Flat: converted to JPEG.*Left out/);
  assert.equal(a.go().textContent, 'Upload 2', 'only what can go is counted');
  a.$('#zml3d-note').value = 'Front porch';
  a.st.busy.push({ at: '/up/part?n=2', status: 503, times: 2 });
  await a.send();
  const kept = [...a.store.values()].map((u) => u.whole);
  assert.ok(MOV.equals(kept[0]) && PLY.equals(kept[1]), 'the store holds the very same bytes');
  assert.equal(a.calls('/up/part?n=2').length, 3, 'a part refused for a moment is sent again by itself');
  assert.ok(a.calls('/up/part').every((g) => g.method === 'PUT' && /^st-ticket-/.test(g.state)), 'each part carries the upload\'s own state');
  const [one, two] = a.dones();
  const facts = JSON.parse(one.inspect);
  assert.deepEqual([one.key, one.captured_at, one.gps_lat, one.gps_lng, one.note, facts.views, facts.sound], ['v1/2027/03/file1.MOV', '2027-03-09 09:15:00', '10.2500000', '20.5000000', 'Front porch', 2, true]);
  assert.deepEqual([two.captured_at, two.gps_lat, JSON.parse(two.inspect).points, JSON.parse(two.inspect).sound], ['', '', 123456, false], 'a scan has no date or place of its own, and no sound');
  assert.ok(one.batch_id === two.batch_id && one.batch_seq === '0' && two.batch_seq === '1' && one.batch_count === '2', 'one batch of two');
  for (const [, f] of a.site) { for (const v of Object.values(f)) { assert.ok(!(v instanceof Blob) || (v.type === 'image/jpeg' && v.size < 1000), 'the site is sent nothing but the preview drawn here'); } }
  assert.deepEqual([facts.flat, 'flat' in JSON.parse(two.inspect)], [false, false]);
  assert.deepEqual(a.said, ['Added 2 3D files. 1 file left out.']);
  assert.equal(a.$('#zml3d').style.display, 'none');
  assert.equal(a.st.loads, 2, 'the list is read again');
});

test('a file whose 3D is gone is left out, unless somebody adds it anyway, and then it is called flat', async () => {
  const FLAT = video({ codec: 'avc1' }), PIC = heic();
  const a = await app({ sizes: { 'ticket-1': FLAT.length, 'ticket-2': PIC.length } });
  await a.open();
  await a.pick(file(FLAT, 'IMG_1.MOV'), file(PIC, 'IMG_2.HEIC'));
  assert.equal(a.go().textContent, 'Upload');
  assert.equal(a.go().disabled, true, 'nothing goes by itself');
  assert.match(a.rows()[0], /Flat: this copy was converted.*Left out: there is no 3D in it\..*Add anyway.*Remove/);
  a.p.$$('[data-d3="anyway"]')[0].click();
  assert.match(a.rows()[0], /Will be added as a flat video\./);
  assert.match(a.rows()[1], /Left out/);
  assert.equal(a.go().textContent, 'Upload 1');
  await a.send();
  assert.equal(a.dones().length, 1);
  assert.equal(JSON.parse(a.dones()[0].inspect).flat, true);
  assert.deepEqual(a.said, ['Added 1 flat file. 1 file left out.']);
  assert.equal((await a.p.win.ZML3D.inspect(file(video({ inside: [box('vexu', box('eyes', box('stri', zero(4), Buffer.from([3]))))] }), 'a.mov'))).views, 2, 'both eyes in one track are two views');
  assert.equal(a.$('#zml3d').style.display, 'none');
});

test('a photo\'s date, place and camera come from its own details, and it never has sound', async () => {
  const a = await app({ sizes: { 'ticket-1': 500 }, exif: (w) => ({ DateTimeOriginal: new w.Date(2027, 2, 9, 9, 15, 0), latitude: 10.25, longitude: 20.5, Model: 'Phone Model 12' }) });
  await a.open();
  await a.pick(file(pad(heic({ pair: 2 }), 500), 'IMG_1001.HEIC'));
  await a.send();
  const [d] = a.dones(), facts = JSON.parse(d.inspect);
  assert.deepEqual([d.captured_at, d.gps_lat, facts.model, facts.sound, facts.views], ['2027-03-09 09:15:00', '10.2500000', 'Phone Model 12', false, 2]);
});

test('Try again sends only what is still missing', async () => {
  const MOV = pad(video({ inside: BOTH }), 2 * PART + 9);
  const a = await app({ sizes: { 'ticket-1': MOV.length, 'ticket-2': MOV.length } });
  const retry = async () => { a.$('[data-d3="retry"]').click(); await a.until(() => a.go().textContent !== 'Uploading…', 'the upload ends'); };
  await a.open();
  await a.pick(file(MOV, 'IMG_1001.MOV'));
  a.st.busy.push({ at: '/up/part?n=3', offline: true, times: 6 });
  await a.send();
  assert.match(a.rows()[0], /Not added: Could not reach the 3D store.*Try again/);
  a.st.refuse.push('The preview picture could not be saved. Try again.');
  const before = a.calls('/up/part?n=1').length + a.calls('/up/part?n=2').length;
  await retry();
  assert.equal(a.calls('/up/part?n=1').length + a.calls('/up/part?n=2').length, before, 'parts already sent are not sent again');
  assert.match(a.rows()[0], /Not added: The preview picture could not be saved/, 'the save was refused, in the site\'s own words');
  const sent = a.gate.length;
  await retry();
  assert.equal(a.gate.length, sent, 'a file the store has whole is not sent again: only the save is');
  assert.equal(a.site.filter((s) => s[0] === 'zml_3d_begin').length, 1);
  assert.equal(new Set(a.dones().map((d) => d.key + d.batch_id)).size, 1);
  assert.ok(MOV.equals([...a.store.values()][0].whole));
});

test('a finish whose answer was lost is asked again; an upload that cannot go on is begun afresh', async () => {
  const MOV = pad(video({ inside: BOTH }), 1000);
  const a = await app({ sizes: { 'ticket-1': 1000, 'ticket-2': 1000 } });
  await a.open();
  await a.pick(file(MOV, 'IMG_1001.MOV'));
  a.st.busy.push({ at: '/up/finish', offline: true, times: 1 }, { at: '/up/finish', status: 409, error: 'gone', times: 1 });
  await a.send();
  assert.match(a.rows()[0], /Not added: The 3D store no longer has this upload/);
  a.$('[data-d3="retry"]').click();
  await a.until(() => a.dones().length === 1, 'the second upload is saved');
  assert.deepEqual([a.calls('/up/begin').length, a.calls('/up/finish').length, a.dones()[0].key], [2, 3, 'v1/2027/03/file2.MOV']);
});

test('Cancel, pressed twice, stops the upload and lets it go; no other file is begun', async () => {
  const MOV = pad(video({ inside: BOTH }), 1000);
  const a = await app({ sizes: { 'ticket-1': 1000, 'ticket-2': 1000 } });
  await a.open();
  await a.pick(file(MOV, 'IMG_1001.MOV'), file(MOV, 'IMG_1002.MOV'));
  a.st.busy.push({ at: '/up/part', offline: true, times: 99 });
  a.go().click();
  await a.until(() => a.calls('/up/part').length > 0, 'the first part is on its way');
  const cancel = a.$('.zml3d .zml-up-back');
  cancel.click();
  assert.match(a.said.join(), /Press Cancel again to stop it/);
  assert.equal(a.$('#zml3d').style.display, 'flex');
  cancel.click();
  assert.equal(a.$('#zml3d').style.display, 'none');
  await a.open();
  assert.match(a.said.join(), /still going or stopping/);
  assert.equal(a.rows().length, 2, 'opened while it stops: the same sheet, never a second upload beside it');
  await a.until(() => a.go().textContent !== 'Uploading…', 'it stops');
  assert.deepEqual([a.calls('/up/begin').length, a.calls('/up/abort').length, a.dones().length], [1, 1, 0]);
});

test('Add 3D is offered only to someone the server says may use it', async () => {
  assert.equal((await app()).$('[data-action="add3d"]').getAttribute('aria-label'), 'Add 3D files');
  for (const no of [{ d3: { on: false } }, { d3: { on: '' } }, { d3: { on: '0' } }, { cfg: { d3: undefined } }, { cfg: { pv: '1' } }]) {
    const a = await app(no);
    assert.ok(a.$('[data-action="add3d"]') === null, JSON.stringify(no));
    a.p.win.ZML3D.open(null);
    if (!no.cfg || !no.cfg.pv) { assert.ok(a.$('#zml3d') === null, 'nor by asking its script: ' + JSON.stringify(no)); }
  }
  const early = await app({ late: true });
  await early.open();
  assert.deepEqual(early.said, ['Add 3D is still loading. Try again in a moment.']);
});

test('the viewer says what a 3D file holds, and asks for fresh addresses before the old ones run out', async () => {
  const get = (n) => GATE + '/get?g=grant-' + n;
  const item = { id: 41, title: 'IMG_1001.MOV', note: '', media_type: 'spatial_video', source_app: 'zdz-media', thumbnail_url: 'https://app.example.com/t.jpg', file_url: get('play-0'), privacy: 'private', created_at: '2027-03-09 09:00:00', captured_at: null,
    tags: [], marks_n: 0, notes_n: 0, is_video: true, duration_ms: 12500, d3: { kind: 'spatial_video', label: '3D video, both eyes · <b>24.8 MB</b>', size: 26000000, open: get('open-0') } };
  const flat = Object.assign({}, item, { id: 42, media_type: 'photo', is_video: false, file_url: 'https://app.example.com/p.jpg', d3: undefined });
  const a = await app({ items: [item, flat], fresh: (n) => (n > 2 ? null : { is_video: true, file_url: get('play-' + n), d3: Object.assign({}, item.d3, { open: get('open-' + n) }) }) });
  const line = () => a.$('#zml-lb-3d'), link = () => a.$('.zml-lb-3d-open'), asked = () => a.site.filter((s) => s[0] === 'zml_item').length;
  assert.deepEqual(a.p.$$('.zml-cell-badge').map((b) => b.textContent), ['3D video', 'Photo']);
  a.p.$$('.zml-cell')[0].click();
  await a.p.after(100);
  assert.equal(line().textContent, '3D video, both eyes · <b>24.8 MB</b> Open the original', 'its words are words, never markup');
  assert.deepEqual([asked(), a.$('#zml-lb-video').getAttribute('src'), link().getAttribute('href')], [1, get('play-1'), get('open-1')], 'opened, it takes fresh addresses for both');
  link().click();
  await a.p.after(100);
  assert.equal(asked(), 1, 'pressed soon: the address it has is good');
  await a.p.after(13 * 60000);
  link().click();
  await a.p.after(100);
  assert.deepEqual([asked(), a.p.win.location.href], [2, get('open-2')], 'pressed 13 minutes later: asked again first');
  await a.p.after(13 * 60000);
  link().click();
  await a.p.after(100);
  assert.match(a.said.join(), /Could not open it just now/);
  a.$('#zml-lb-next').click();
  await a.p.after(100);
  assert.ok(line().hidden && line().textContent === '', 'a photo has no such line');
});
