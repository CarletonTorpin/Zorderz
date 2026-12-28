/*
 * Media's Add Photos sheet, the shipped script run whole on a small stand-in page and a stand-in site.
 *
 *   a photo the site would not add says why, in the site's own words, beside its name, and the sheet stays open;
 *   the last line blames the connection only when it was the connection;
 *   a limit of 0 is no limit, any other is kept to, and an account in Privacy View gets no sheet at all.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, read } from './support/mini-dom.mjs';

const REAL = 'This doesn\'t look like a real photo, so it wasn\'t added. The file says an Ai model made it.';

/** The gallery on a page, with a site that answers by file name: 'ok', its own words, 'cut' (a lost connection) or 'broken'. */
async function gallery(photos, cfg = {}) {
  const sent = [];
  class Request {
    constructor() { this.upload = {}; }
    open() {}
    send(fd) {
      const name = fd.get('photo').name, answer = photos.find((x) => x[0] === name)[1];
      sent.push(name);
      setImmediate(() => {
        if (answer === 'cut') { this.onerror(); return; }
        this.status = answer === 'broken' ? 500 : 200;
        this.responseText = answer === 'broken' ? '<p>trouble</p>' : JSON.stringify(answer === 'ok' ? { success: true, data: { item: { id: sent.length, day: '2027-03-10' } } } : { success: false, data: answer });
        this.onload();
      });
    }
  }
  const full = read('zorderz-apps/apps/media/inc/class-zml-fullscreen-app.php'), from = full.indexOf('<div class="zml-fs"');
  const p = page({
    html: '<div id="app-body">' + full.slice(from, full.indexOf('<?php\n\t}', from)).replace(/<\?php[\s\S]*?\?>/g, '') + '</div>',
    globals: {
      XMLHttpRequest: Request,
      zmlApp: Object.assign({ ajaxurl: '/ajax', nonce: 'n', user_id: 7, is_admin: '', pageSize: '40', maxUploadBytes: '0', fullscreenAppId: 'zdz-media-all' }, cfg),
      ZDZ: { ui: { ajax: () => Promise.resolve({ items: [], has_more: false, offset: 0, cursor: '', scope: 'mine', today: '2027-03-10' }), rest: () => Promise.reject(new Error('refused')), toast() {}, toastError() {}, busy: (b, w) => Promise.resolve().then(w), loadingHtml: (s) => '<p>' + s + '</p>', personChip: () => '' } },
    },
  });
  p.run('zorderz-apps/apps/media/assets/js/media.js');
  p.win.ZMLMedia.mountFullscreen(p.$('#zml-fs'));
  await p.after(200);
  p.$('#zml-fs [data-action="add"]').click();
  await p.after(10);
  return { p, sent };
}

/** The same with its sheet open and these photos picked and sent. */
async function send(...photos) {
  const { p, sent } = await gallery(photos);
  p.$('#zml-up-input').files = photos.map((x) => new File(['x'], x[0], { type: 'image/jpeg', lastModified: 1800000000000 }));
  p.$('#zml-up-input').dispatchEvent(new p.win.Event('change'));
  const go = async () => { p.$('[data-up="start"]').click(); for (let i = 0; i < 40 && p.$('[data-up="start"]').textContent !== 'Upload'; i++) { await p.after(20); } await p.after(20); };
  await go();
  return { p, sent, go, foot: () => p.$('#zml-up-foot').textContent, rows: () => p.$$('.zml-up-row').map((r) => [r.querySelector('.zml-up-name').textContent, r.querySelector('.zml-up-status').textContent]) };
}

test('a photo the site refused says why beside its name, and the others are added', async () => {
  const s = await send(['shelf.jpg', 'ok'], ['made.jpg', REAL], ['lamp.jpg', 'ok']);
  assert.deepEqual(s.rows(), [['shelf.jpg', 'Added'], ['made.jpg', REAL], ['lamp.jpg', 'Added']]);
  assert.equal(s.foot(), 'Added 2, 1 not added. The reason is in the list above.');
  await s.p.after(2000);
  assert.notEqual(s.p.$('#zml-up-foot').textContent, '', 'and the sheet does not close over it');
});

test('one photo, refused: the last line does not send the person to check the connection', async () => {
  const s = await send(['made.jpg', REAL]);
  assert.equal(s.foot(), 'Nothing was added. The reason is in the list above.');
});

test('tried again and cut off, the same photo is the connection\'s trouble now', async () => {
  const made = ['made.jpg', REAL], s = await send(made);
  made[1] = 'cut';
  await s.go();
  assert.deepEqual([s.rows(), s.foot()], [[['made.jpg', 'Network error']], 'Upload failed. Check your connection and try again.']);
});

test('a lost connection, or an answer that is no answer, is the connection\'s line, and a second try sends only what failed', async () => {
  assert.equal((await send(['a.jpg', 'cut'])).foot(), 'Upload failed. Check your connection and try again.');
  assert.equal((await send(['a.jpg', 'broken'])).foot(), 'Upload failed. Check your connection and try again.');
  assert.equal((await send(['a.jpg', 'cut'], ['made.jpg', REAL])).foot(), 'Upload failed. Check your connection and try again.', 'one of the two is worth another try');
  const s = await send(['a.jpg', 'ok'], ['b.jpg', 'cut']);
  assert.equal(s.foot(), 'Added 1, 1 failed. You can retry the failed ones.');
  await s.go();
  assert.deepEqual(s.sent, ['a.jpg', 'b.jpg', 'b.jpg']);
});

test('all added: it says so and closes', async () => {
  const s = await send(['a.jpg', 'ok']);
  assert.equal(s.foot(), 'Added 1 photo ✓');
  await s.p.after(1000);
  assert.equal(s.p.$('#zml-up').style.display, 'none');
});

test('the site\'s size limit is kept to, and 0 (as WordPress writes it: "0") is no limit', async () => {
  const pick = (p, ...f) => { p.$('#zml-up-input').files = f; p.$('#zml-up-input').dispatchEvent(new p.win.Event('change')); return [p.$$('.zml-up-row').length, p.$('#zml-up-foot').textContent]; };
  const three = new File(['xyz'], 'a.jpg', { type: 'image/jpeg' }), one = new File(['x'], 'b.jpg', { type: 'image/jpeg' });
  assert.deepEqual(pick((await gallery([])).p, three, one), [2, '']);
  assert.deepEqual(pick((await gallery([], { maxUploadBytes: '2' })).p, three, one), [1, 'Skipped 1: a.jpg (over 2 B)']);
});

test('an account in Privacy View gets no sheet, even from a page that still has the button', async () => {
  const { p } = await gallery([], { pv: '1' });
  assert.equal(p.$('#zml-up'), null);
});
