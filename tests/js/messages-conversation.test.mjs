/*
 * Messages' page script (widget.js), run whole over its own markup with a made-up site behind it.
 *
 *   - two people write at the same moment: neither message is passed over, and they stand in order;
 *   - Enter pressed twice sends once, words typed while a message is on its way stay in the box, and a message never goes
 *     without the file that is still being added to it;
 *   - an answer that comes late is never drawn in another conversation, and "Tap to retry" asks again;
 *   - deleted messages read as deleted at once, on both sides, and nothing is drawn twice;
 *   - an edit or a deletion by somebody else reaches a conversation that is open;
 *   - an administrator adds people to a channel from the channel;
 *   - in a channel every message carries its writer's name and stands on the same side;
 *   - a video plays from the fixed address of a site the business chose, and from nowhere else.
 *
 * Run: node --test tests/js/messages-conversation.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { page, PageEvent } from './support/mini-dom.mjs';

const T0 = Date.UTC(2027, 2, 10, 18);
const ME = { id: 7, name: 'Alex Example', login: 'alex' }, SAM = { id: 8, name: 'Sam Example', login: 'sam' };
const ids = (s) => [...s.matchAll(/id="([\w-]+)"/g)].map((m) => m[1]);
const HTML = `<div id="zim-widget" class="zim-w">
  <button id="zim-w-new-dm"></button><button id="zim-w-new-channel"></button><button id="zim-w-settings-btn"></button>
  <ul class="zim-w-list" id="zim-w-channels"></ul><ul class="zim-w-list" id="zim-w-dms"></ul>
  <button id="zim-w-back-btn"></button><button id="zim-w-sidebar-toggle"></button><h3 id="zim-w-main-title"></h3>
  <div class="zim-w-main-actions"><button id="zim-w-search-btn"></button><button id="zim-w-push-btn"></button></div>
  <div id="zim-w-search-bar" hidden><input id="zim-w-search-input"></div><div id="zim-w-messages"></div>
  <footer id="zim-w-composer"><div id="zim-w-attach-chips"></div><div class="zim-w-composer-row"><button id="zim-w-attach-btn"></button><input type="file" id="zim-w-file-input"><textarea id="zim-w-input"></textarea><button id="zim-w-send-btn"></button></div><div id="zim-w-mention-pop"></div></footer>
  <div id="zim-w-settings"><input id="zim-w-quiet-start"><input id="zim-w-quiet-end"><button id="zim-w-quiet-save"></button><p id="zim-w-quiet-said"></p><button id="zim-w-settings-close"></button></div>
  <div id="zim-w-channel-modal"><input id="zim-w-channel-slug"><input id="zim-w-channel-desc"><input type="checkbox" id="zim-w-channel-private"><button id="zim-w-channel-create"></button><button id="zim-w-channel-close"></button></div>
  <div id="zim-w-dm-modal"><h4 id="zim-w-dm-title"></h4><input id="zim-w-dm-search"><ul id="zim-w-dm-candidates"></ul><p id="zim-w-dm-said"></p><button id="zim-w-dm-close"></button></div>
  <div id="zim-w-preview-panel"><h4 id="zim-w-preview-title"></h4><div id="zim-w-preview-body"></div><button id="zim-w-preview-close"></button></div></div>`;

/** The app open, with conversation 1 (Sam), channel 2 (#front-desk) and announcements 3; `hold` names requests that wait. */
async function messages(o = {}) {
  const site = { last: 0, rows: [], sent: [], hold: null, held: [], fail: null, dms: o.dms || [{ id: 1, other_name: SAM.name, unread: 0 }], channels: [{ id: 3, name: '#announcements', is_announcements: 1, unread: 0 }, { id: 2, name: '#front-desk', is_announcements: 0, unread: 0 }] };
  let clock;
  const now = () => new Date(clock ? clock.now : T0).toISOString();
  const write = (conv, who, body) => { const m = { id: ++site.last, conversation_id: conv, author: who, body, body_raw: body, created_at: now(), edited_at: null, deleted: false, attachments: [], touched: 0, can_edit_until: new Date((clock ? clock.now : T0) + 3e5).toISOString() }; site.rows.push(m); return m; };
  const out = (m) => ({ ...m, body: m.deleted ? '*[deleted by user at 18:00]*' : m.body });
  const answer = (q) => {
    const conv = +q.conversation_id, of = site.rows.filter((m) => m.conversation_id === conv);
    switch (q.action) {
      case 'zim_sidebar': return { channels: site.channels, dms: site.dms };
      case 'zim_fetch_before': return { messages: of.filter((m) => !+q.before || m.id < +q.before).slice(-50).map(out), server_time: now() };
      case 'zim_poll': { const m = of.filter((x) => x.id > +q.since).map(out); return { messages: m, changed: +q.changed_since ? of.filter((x) => x.id <= +q.since && x.touched >= +q.changed_since * 1000).map(out) : [], latest_id: m.length ? m[m.length - 1].id : 0, server_time: now() }; }
      case 'zim_post': { const mine = write(conv, ME, q.body); return { message_id: mine.id, messages: of.concat(mine).filter((x) => x.id > ('since' in q ? +q.since : mine.id - 1)).map(out) }; }
      case 'zim_bulk_delete': { const done = String(q.message_ids).split(',').map(Number); done.forEach((id) => { const m = site.rows.find((x) => x.id === id); m.deleted = true; m.touched = clock.now; }); return { deleted: done, errors: [], count: done.length }; }
      case 'zim_user_search': return { users: [{ user_id: SAM.id, name: SAM.name, login: SAM.login }] };
      case 'zim_member_add': case 'zim_mark_read': case 'zim_set_quiet_hours': return {};
      default: throw new Error('no answer for ' + q.action);
    }
  };
  const fetch = (url, opt = {}) => {
    const q = Object.fromEntries(opt.body ? [...opt.body.entries()].map(([k, v]) => [k, v]) : new URL(url).searchParams);
    site.sent.push(q);
    const reply = () => (site.fail === q.action ? { status: 503, json: () => Promise.reject(new Error('not JSON')) } : { status: 200, json: () => Promise.resolve({ success: true, data: answer(q) }) });
    if (site.hold === q.action) { return new Promise((go) => site.held.push(() => go(reply()))); }
    return Promise.resolve(reply());
  };
  const p = page({ html: HTML, now: T0, globals: { fetch, innerWidth: 1280, confirm: () => true } });
  clock = p.clock;
  p.win.zimData = { ajaxUrl: 'https://app.example.com/wp-admin/admin-ajax.php', nonce: 'n', userId: ME.id, isAdmin: true, pollIntervalMs: 10000, maxUploadBytes: 5e6, ...o.data };
  p.$('#zim-widget').rect = { left: 0, top: 0, right: 1200, bottom: 700, width: 1200, height: 700 };
  p.$('#zim-widget').offsetParent = p.doc.body; p.doc.documentElement.clientHeight = 844; p.doc.documentElement.clientWidth = 1280;
  p.win.console.error = (...a) => { throw a[1] || new Error(a.join(' ')); };
  p.$('#zim-w-settings').hidden = p.$('#zim-w-channel-modal').hidden = p.$('#zim-w-dm-modal').hidden = true;
  p.run('zorderz-apps/apps/messaging/assets/js/widget.js');
  p.doc.dispatchEvent(new PageEvent('DOMContentLoaded')); await p.after(50);
  const s = {
    ...p, site, write,
    shown: () => p.$$('#zim-w-messages .zim-w-msg').map((e) => [+e.getAttribute('data-id'), e.querySelector('.zim-w-msg-text').textContent.trim()]),
    of: (a) => site.sent.filter((q) => q.action === a),
    async open(name) { p.$$('.zim-w-list li').find((li) => li.textContent.includes(name)).click(); await p.after(20); },
    type(t) { const i = p.$('#zim-w-input'); i.value += t; i.dispatchEvent(new PageEvent('input', { bubbles: true })); },
    async enter() { p.$('#zim-w-input').dispatchEvent(new PageEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true })); await p.after(5); },
    async release() { site.hold = null; const h = site.held; site.held = []; for (const go of h) { go(); await p.after(5); } },
  };
  return s;
}

test('two people write at the same moment: both messages are there, in order', async () => {
  const s = await messages();
  s.write(1, SAM, 'Morning');
  await s.open('Sam');
  s.write(1, SAM, 'They want Thursday instead');   // after this page's last poll
  s.type('Great, thanks'); await s.enter();
  assert.deepEqual(s.shown(), [[1, 'Morning'], [2, 'They want Thursday instead'], [3, 'Great, thanks']]);
  await s.after(25000);
  assert.equal(s.shown().length, 3, 'and the polls after it draw nothing twice');
});

test('Enter twice sends once; what is typed while it is on its way stays', async () => {
  const s = await messages();
  await s.open('Sam');
  s.site.hold = 'zim_post';
  s.type('On my way'); await s.enter(); await s.enter();
  s.type(' and I bring the keys');
  await s.release();
  assert.equal(s.of('zim_post').length, 1);
  assert.deepEqual(s.shown(), [[1, 'On my way']]);
  assert.equal(s.$('#zim-w-input').value, 'and I bring the keys');
  await s.enter();
  assert.deepEqual(s.shown().map((r) => r[1]), ['On my way', 'and I bring the keys']);
});

test('sent, then another conversation opened: the message stays where it was written', async () => {
  const s = await messages();
  s.write(2, SAM, 'Desk is open');
  await s.open('Sam');
  s.site.hold = 'zim_post';
  s.type('Only for Sam'); await s.enter();
  await s.open('#front-desk');
  s.type('For the desk');
  await s.release();
  assert.deepEqual(s.shown(), [[1, 'Desk is open']]);
  assert.equal(s.$('#zim-w-input').value, 'For the desk', 'what is typed here is not cleared by the other answer');
  await s.open('Sam');
  assert.equal(s.$('#zim-w-input').value, '', 'and what was sent is not offered again');
});

test('a file still being added is waited for', async () => {
  const s = await messages();
  await s.open('Sam');
  s.site.hold = 'zim_upload';
  s.$('#zim-w-file-input').files = [{ name: 'plan.png', type: 'image/png', size: 100 }];
  s.win.FormData = class { constructor() { this.m = new Map(); } append(k, v) { this.m.set(k, v); } set(k, v) { this.m.set(k, v); } entries() { return this.m.entries(); } };
  s.win.FormData.prototype[Symbol.toStringTag] = 'FormData';
  s.$('#zim-w-file-input').dispatchEvent(new PageEvent('change', { bubbles: true }));
  s.type('Here is the plan'); await s.enter();
  assert.equal(s.of('zim_post').length, 0);
  assert.equal(s.$('#zim-w-input').value, 'Here is the plan');
});

test('a slow answer is never drawn in another conversation', async () => {
  const s = await messages();
  s.write(1, SAM, 'Between us'); s.write(2, SAM, 'Desk is open');
  s.site.hold = 'zim_fetch_before';
  await s.open('Sam');
  const slow = s.site.held; s.site.held = []; s.site.hold = null;
  await s.open('#front-desk');
  for (const go of slow) { go(); await s.after(5); }
  assert.equal(s.$('#zim-w-main-title').textContent, '#front-desk');
  assert.deepEqual(s.shown(), [[2, 'Desk is open']]);
});

test('Tap to retry asks again', async () => {
  const s = await messages();
  s.write(1, SAM, 'Morning');
  s.site.fail = 'zim_fetch_before';
  await s.open('Sam');
  assert.match(s.$('#zim-w-messages').textContent, /Tap to retry/);
  s.site.fail = null;
  s.$('#zim-w-messages .zim-w-empty').click(); await s.after(20);
  assert.deepEqual(s.shown(), [[1, 'Morning']]);
});

test('several deleted at once: said at once, once', async () => {
  const s = await messages();
  s.write(1, ME, 'one'); s.write(1, ME, 'two'); s.write(1, SAM, 'three');
  await s.open('Sam');
  const button = s.$$('.zim-w-select-btn').find((b) => b.textContent === 'Select');
  button.click();
  s.$('.zim-w-msg[data-id="1"]').click(); s.$('.zim-w-msg[data-id="2"]').click();
  s.$('.zim-w-bulk-bar').click(); await s.after(20);
  assert.deepEqual(s.shown(), [[1, '[deleted]'], [2, '[deleted]'], [3, 'three']]);
  await s.after(25000);
  assert.equal(s.shown().length, 3);
  assert.equal(s.$$('.zim-w-msg--selected').length, 0);
});

test('Select says Cancel on its own button, and "Add people" stays what it is', async () => {
  const s = await messages();
  s.write(2, SAM, 'Thanks');
  await s.open('#front-desk');
  const select = s.$$('.zim-w-select-btn').find((b) => b.textContent === 'Select'), add = s.$('.zim-w-add-people');
  select.click();
  assert.deepEqual([select.textContent, add.textContent], ['Cancel', 'Add people']);
  select.click();
  assert.deepEqual([select.textContent, add.textContent], ['Select', 'Add people']);
});

test('an empty list of direct messages says so', async () => {
  const s = await messages({ dms: [] });
  assert.match(s.$('#zim-w-dms').textContent, /^Nobody yet\./);
});

test('somebody else corrects a message: an open conversation shows it', async () => {
  const s = await messages();
  const m = s.write(1, SAM, 'Friday at nine');
  await s.open('Sam');
  await s.after(11000);
  Object.assign(m, { body: 'Thursday at nine', edited_at: new Date(s.clock.now).toISOString(), touched: s.clock.now });
  await s.after(11000);
  assert.deepEqual(s.shown(), [[1, 'Thursday at nine']]);
  assert.ok(s.$('.zim-w-edited'));
});

test('new messages do not run into search results', async () => {
  const s = await messages();
  s.write(1, SAM, 'Morning');
  await s.open('Sam');
  s.$('#zim-w-search-btn').click(); await s.after(10);
  s.win.fetch = ((was) => (url, o) => (String(url).includes('zim_search') ? Promise.resolve({ status: 200, json: () => Promise.resolve({ success: true, data: { hits: [] } }) }) : was(url, o)))(s.win.fetch);
  s.$('#zim-w-search-input').value = 'nothing like it';
  s.$('#zim-w-search-input').dispatchEvent(new PageEvent('input', { bubbles: true })); await s.after(300);
  s.write(1, SAM, 'A new one');
  await s.after(12000);
  assert.deepEqual(s.shown(), []);
  s.$('#zim-w-search-btn').click(); await s.after(20);
  assert.deepEqual(s.shown().map((r) => r[1]), ['Morning', 'A new one']);
});

test('in a channel every message has its writer and stands on the left; an administrator adds people there', async () => {
  const s = await messages();
  s.write(2, ME, 'Desk is open'); s.write(2, SAM, 'Thanks');
  await s.open('#front-desk');
  assert.deepEqual(s.$$('.zim-w-msg').map((e) => [e.classList.contains('zim-w-msg--channel'), e.classList.contains('zim-w-msg--mine'), e.querySelector('.zim-w-msg-name').textContent]), [[true, false, ME.name], [true, false, SAM.name]]);
  const add = s.$('.zim-w-add-people');
  assert.equal(add.style.display, '');
  add.click(); await s.after(20);
  assert.equal(s.$('#zim-w-dm-title').textContent, 'Add people to #front-desk');
  s.$('#zim-w-dm-candidates li').click(); await s.after(20);
  assert.deepEqual(s.of('zim_member_add').map((q) => [q.conversation_id, q.user_id]), [['2', '8']]);
  assert.equal(s.$('#zim-w-dm-said').textContent, 'Sam Example is in #front-desk.');
  s.$('#zim-w-dm-close').click();
  await s.open('#announcements');
  assert.equal(add.style.display, 'none', 'everyone is in announcements already');
});

test('quiet hours say that they were saved; the markup has every part the script asks for', async () => {
  const s = await messages();
  s.$('#zim-w-quiet-save').click(); await s.after(20);
  assert.equal(s.$('#zim-w-quiet-said').textContent, 'Saved.');
  const { read } = await import('./support/mini-dom.mjs');
  const real = ids(read('zorderz-apps/apps/messaging/includes/class-zim-widget.php'));
  for (const id of ['zim-w-quiet-said', 'zim-w-dm-said', 'zim-w-dm-title', 'zim-w-dm-candidates', 'zim-w-send-btn']) { assert.ok(real.includes(id), id); }
});

test('the buttons keep their own colours: the reset counts for nothing', async () => {
  const { read } = await import('./support/mini-dom.mjs');
  const css = read('zorderz-apps/apps/messaging/assets/css/widget.css').replace(/\/\*[\s\S]*?\*\//g, '');
  assert.doesNotMatch(css, /(^|[},\s])\.zim-w (button|input|textarea|select)\s*[,{]/, 'a rule like ".zim-w button" beats ".zim-w-send-btn" and paints it over');
});

test('a video plays only at the fixed address of a chosen site; any other is a link or nothing', async () => {
  const mark = (v) => '[zdz-video]' + Buffer.from(JSON.stringify(v)).toString('hex') + '[/zdz-video]';
  const s = await messages({ data: { videoSites: ['youtube'] } });
  s.write(1, SAM, mark({ v: 'abcDEF_-123', h: '', c: [[0, 'Start'], [75, '<b>Part two</b>']], p: 'youtube' }));
  s.write(1, SAM, mark({ v: '123456789', h: 'k1', c: [] }));                                  // Vimeo, not chosen here
  s.write(1, SAM, mark({ v: '123456789', h: '', c: [], p: 'youtube' }));                       // another site's id
  s.write(1, SAM, mark({ v: 'abcDEF_-123', h: '', c: [], p: 'constructor' }) + mark({ v: 'https://example.com', p: 'youtube' }) + 'words');
  await s.open('Sam');
  const frames = s.$$('#zim-w-messages iframe');
  assert.deepEqual(frames.map((f) => f.src), ['https://www.youtube-nocookie.com/embed/abcDEF_-123?rel=0&playsinline=1']);
  const links = s.$$('#zim-w-messages .zim-video-embed a');
  assert.deepEqual(links.map((a) => a.href), ['https://www.youtube.com/watch?v=abcDEF_-123&t=0s', 'https://www.youtube.com/watch?v=abcDEF_-123&t=75s', 'https://vimeo.com/123456789/k1']);
  assert.equal(links[2].textContent, 'Watch the video on Vimeo');
  assert.equal(s.$$('#zim-w-messages .zim-video-embed__title')[1].textContent, '<b>Part two</b>', 'a chapter name is words');
  links[1].click();
  assert.equal(frames[0].src, 'https://www.youtube-nocookie.com/embed/abcDEF_-123?rel=0&playsinline=1&autoplay=1&start=75');
  assert.deepEqual(s.shown().slice(2).map((r) => r[1]), ['', 'words']);
});

test('where nobody chose, Vimeo plays as it always did', async () => {
  const s = await messages();
  s.write(1, SAM, '[zdz-video]' + Buffer.from(JSON.stringify({ v: '123456789', h: 'k1', c: [[75, 'Part two']] })).toString('hex') + '[/zdz-video]');
  await s.open('Sam');
  const f = s.$('#zim-w-messages iframe');
  assert.match(f.src, /^https:\/\/player\.vimeo\.com\/video\/123456789\?dnt=1&badge=0&autopause=0&api=1&player_id=zimvid_\d+&h=k1$/);
  const was = f.src;
  s.$('#zim-w-messages .zim-video-embed__ch').click();
  assert.equal(f.src, was + '#t=1m15s');
});

test('"#1234" opens a document only where one can be read; elsewhere it stays what was written', async () => {
  const chips = async (data) => {
    const s = await messages({ data });
    s.write(1, SAM, 'locker #1204 is free');
    await s.open('Sam');
    s.type('see #1234');
    const line = s.$('.zim-w-share-line');
    return [s.$$('#zim-w-messages .zim-w-preview-chip').length, s.shown()[0][1].includes('#1204'), !!line && !line.hidden];
  };
  assert.deepEqual(await chips({ docShares: true }), [1, true, true]);
  assert.deepEqual(await chips({ docShares: false }), [0, true, false]);
  assert.deepEqual(await chips({}), [0, true, false]);
});
