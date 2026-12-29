/*
 * The Email app's page script (zib-connections.js), run whole over its card with a made-up mailbox behind it.
 *
 *   - an answer that comes late is never drawn over something else: not over an email being written, not into another folder;
 *   - what is written is kept when the reader goes to another message, or the page is opened anew, until Send or Cancel;
 *   - "Sent" for one email leaves the next one alone, and a failure says so without taking the reader;
 *   - an email that may have gone is never "try again";
 *   - Sent shows whom each email went to; an empty list says why; a signed-out mailbox says what to do;
 *   - back from Microsoft, the page says how the sign-in went.
 *
 * Run: node --test tests/js/inbox-mail.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { page, PageEvent } from './support/mini-dom.mjs';

const CONN = { id: 3, email_label: 'alex@example.com', status: 'ok', index_mode: 'all', backfill_status: 'done', can_send: true, can_triage: true };
const mail = (id, o = {}) => ({ id, from: 'Sam Example <sam' + id + '@example.com>', subject: 'Subject ' + id, snippet: 'Words ' + id, received_at: '2027-03-10 17:00:00', has_attachments: 0, unread: 0, ...o });

/** The card, open. `hold`: paths (a piece of them) whose answers wait for release(); `answers`: a piece of a path => answer. */
async function inbox(o = {}) {
  const calls = [], toasts = [], held = [], hold = new Set(), answers = { ...o.answers };
  const folders = { inbox: Array.from({ length: 34 }, (x, i) => mail(100 - i)), sent: Array.from({ length: 34 }, (x, i) => mail(200 - i, { to: 'Customer ' + (34 - i) })) };
  const reply = (path, body) => {
    const own = Object.keys(answers).find((k) => path.includes(k));
    if (own) { const a = answers[own]; return typeof a === 'function' ? a(path, body) : a; }
    const u = new URL('https://x.example/' + path.replace(/^\//, ''));
    if (u.pathname === '/connection') { return { connection: { ...CONN, ...o.conn }, write: true, reading: true, ...o.state }; }
    if (u.pathname === '/browse') { const at = +u.searchParams.get('offset'); return { results: (o.folders || folders)[u.searchParams.get('folder')].slice(at, at + 30) }; }
    if (/^\/message\/\d+$/.test(u.pathname)) { const id = +u.pathname.split('/')[2]; return { message: { ...mail(id), to: ['Alex Example <alex@example.com>'], cc: [], body_text: 'Body ' + id, direction: id > 100 ? 'out' : 'in' } }; }
    return { ok: true };
  };
  const p = page({ html: '<div id="zib-card" class="zib-card" data-zib-rest="R" data-zib-nonce="n" data-zib-start="S" data-zib-modeopts="&lt;option value=&quot;none&quot;&gt;x&lt;/option&gt;&lt;option value=&quot;all&quot;&gt;y&lt;/option&gt;"></div>', url: o.url, globals: { innerWidth: 1280 } });
  if (o.kept) { for (const [k, v] of Object.entries(o.kept)) { p.win.sessionStorage.setItem(k, v); } }
  p.win.ZDZ = { ui: {
    rest: (url, r) => { const path = url.slice(1); calls.push([r.method, path, r.body]); const give = () => { const a = reply(path, r.body); return a instanceof Error || (a && a.kind) ? Promise.reject(a) : Promise.resolve(a); }; if ([...hold].some((h) => path.includes(h))) { return new Promise((ok, no) => held.push([path, () => give().then(ok, no)])); } return give(); },
    loading: (el, t) => { el.innerHTML = '<p class="busy">' + t + '</p>'; return { label() {} }; }, loadingHtml: (t) => '<p>' + t + '</p>', busy: (b, fn) => fn(),
    toast: (t, r = {}) => { toasts.push(t); return { close() {}, r }; }, toastError: (e) => toasts.push(e.message), sheet() {},
  } };
  p.win.openApp = (id) => toasts.push('open ' + id);
  p.run('zorderz-apps/apps/inbox/assets/js/zib-connections.js');
  await p.after(20);
  const s = {
    ...p, calls, toasts, hold,
    async press(sel) { const e = typeof sel === 'string' ? p.$(sel) : sel; assert.ok(e, 'no ' + sel); e.click(); await p.after(5); },
    async type(sel, t) { const e = p.$(sel); e.value = t; e.dispatchEvent(new PageEvent('input', { bubbles: true })); await p.after(700); },
    async folder(f) { const e = p.$('#zib-folsel'); e.options = p.$$('#zib-folsel option'); e.selectedIndex = f === 'sent' ? 1 : 0; e.value = f; e.dispatchEvent(new PageEvent('change', { bubbles: true })); await p.after(5); },
    async release() { hold.clear(); for (const [, go] of held.splice(0)) { go(); await p.after(5); } },
    rows: () => p.$$('.zib-hit').map((e) => e.querySelector('.zib-hit-subj').textContent.trim()),
    bars: () => p.$$('.zib-draftbar-t').map((e) => e.textContent),
    said: () => p.$('.zib-c-status').textContent,
  };
  return s;
}
async function write(s, to, subj, body) { await s.press('#zib-new'); await s.type('#zib-to-chips input', to); await s.type('.zib-c-subj', subj); await s.type('.zib-c-body', body); }

test('a message that opens late does not wipe the email being written', async () => {
  const s = await inbox();
  s.hold.add('/message/99');
  await s.press('.zib-hit[data-id="99"]');
  await s.press('#zib-new');
  await s.type('.zib-c-body', 'A long new email');
  await s.release();
  assert.equal(s.$('.zib-c-body').value, 'A long new email');
});

test('another folder while the first still loads: Load more leaves nothing out', async () => {
  const s = await inbox();
  s.hold.add('folder=inbox');
  await s.folder('inbox');
  await s.folder('sent');
  await s.release();
  assert.equal(s.rows()[0], 'Subject 200');
  await s.press('#zib-loadmore');
  assert.equal(s.rows().length, 34);
  assert.equal(s.rows()[33], 'Subject 167');
  assert.match(s.$('.zib-hit-from').textContent, /^To: Customer 34$/, 'in Sent, whom it went to');
});

test('a draft left for another message is kept, also over a reload, and goes with Cancel', async () => {
  const s = await inbox();
  await write(s, 'jo@example.com', 'Offer', 'Dear Jo');
  assert.deepEqual(s.bars(), [], 'not while it is on screen');
  await s.press('.zib-hit[data-id="98"]');
  assert.deepEqual(s.bars(), ['Unfinished: Offer']);
  await write(s, 'kim@example.com', 'Second', 'Dear Kim');
  await s.press('.zib-hit[data-id="97"]');
  assert.deepEqual(s.bars(), ['Unfinished: Second', 'Unfinished: Offer'], 'a second one does not push the first out');

  const again = await inbox({ kept: { zibDrafts: s.win.sessionStorage.getItem('zibDrafts') } });
  assert.deepEqual(again.bars(), ['Unfinished: Second', 'Unfinished: Offer']);
  await again.press(again.$$('.zib-draftbar')[1].querySelector('[data-d="on"]'));
  assert.deepEqual([again.$('.zib-c-subj').value, again.$('.zib-c-body').value, again.$('.zib-chip-tag').getAttribute('data-addr')], ['Offer', 'Dear Jo', 'jo@example.com']);
  await again.press('#zib-c-cancel');
  assert.deepEqual(again.bars(), ['Unfinished: Second']);
});

test('opened and left empty, nothing is kept', async () => {
  const s = await inbox();
  await s.press('#zib-new');
  await s.press('.zib-hit[data-id="98"]');
  assert.deepEqual(s.bars(), []);
});

test('the first email goes while the second is written', async () => {
  const s = await inbox();
  await write(s, 'jo@example.com', 'First', 'One');
  await s.press('#zib-c-send');
  await write(s, 'kim@example.com', 'Second', 'Two');
  await s.after(6000);
  assert.deepEqual(s.calls.filter((c) => c[1] === '/send').map((c) => c[2].subject), ['First']);
  assert.equal(s.$('.zib-c-body').value, 'Two');
  assert.ok(s.toasts.includes('Sent.'));
  await s.press('#zib-c-cancel');
  assert.deepEqual(s.bars(), [], 'and the sent one is not offered as unfinished');
});

test('it fails while the second is written: said, and the first waits', async () => {
  const s = await inbox({ answers: { '/send': { kind: 'server', message: 'x', body: { data: { reason: 'busy' } } } } });
  await write(s, 'jo@example.com', 'First', 'One');
  await s.press('#zib-c-send');
  await write(s, 'kim@example.com', 'Second', 'Two');
  await s.after(6000);
  assert.equal(s.$('.zib-c-body').value, 'Two');
  assert.deepEqual(s.bars(), ['Unfinished: First']);
  assert.ok(s.toasts.some((t) => /^An email was not sent\. Mail server is busy/.test(t)));
});

test('no answer after it left: "check Sent", never "try again"', async () => {
  for (const err of [{ kind: 'server', message: 'x', body: '<html>502</html>' }, { kind: 'offline', message: 'x' }, { kind: 'server', message: 'x', body: { data: { reason: 'unsure' } } }]) {
    const s = await inbox({ answers: { '/send': err } });
    await write(s, 'jo@example.com', 'First', 'One');
    await s.press('#zib-c-send'); await s.press('#zib-sendnow');
    assert.equal(s.said(), 'It may have gone. Check Sent before sending again.');
    assert.equal(s.$('.zib-c-body').value, 'One', 'and the words are still there');
  }
  const off = await inbox();
  await write(off, 'jo@example.com', 'First', 'One');
  off.win.navigator.onLine = false;
  await off.press('#zib-c-send'); await off.press('#zib-sendnow');
  assert.match(off.said(), /no signal/);
  assert.equal(off.calls.filter((c) => c[1] === '/send').length, 0);
});

test('an empty list says why, and a signed-out mailbox what to do', async () => {
  const empty = { folders: { inbox: [], sent: [] } };
  const text = async (o) => (await inbox({ ...empty, ...o })).$('.zib-empty').textContent;
  const fresh = await inbox({ ...empty, conn: { index_mode: 'none', backfill_status: 'pending' } });
  assert.match(fresh.$('.zib-empty').textContent, /^Nothing from your mailbox is read yet\. Choose above/);
  assert.ok(!fresh.$('#zib-settings').classList.contains('zib-hide'), 'and the choice is on screen');
  assert.match(await text({ conn: { backfill_status: 'pending' } }), /being read/);
  assert.match(await text({ state: { reading: false } }), /not turned on/);
  assert.equal(await text({}), 'No mail here.');
  const out = await inbox({ conn: { status: 'reauth_needed' } });
  assert.match(out.$('.zib-again').textContent, /signed this mailbox out.*Reconnect/);
});

test('back from Microsoft', async () => {
  const s = await inbox({ url: 'https://app.example.com/?zib_connected=cancel' });
  await s.after(500);
  assert.deepEqual(s.toasts, ['open inbox', 'The sign-in at Microsoft was cancelled, so nothing was connected.']);
});

// ── every folder of the mailbox ──
const FOLDERS = [
  { hash: 'h-in', name: 'Posteingang', known: 'inbox', count: 34, read: true }, { hash: 'h-se', name: 'Gesendet', known: 'sentitems', count: 0, read: true },
  { hash: 'h-ar', name: 'Archiv', known: 'archive', count: 2, read: true }, { hash: 'h-ku', name: 'Kunden / <b>Springfield</b>', known: '', count: 1, read: true },
  { hash: 'h-empty', name: 'Leer', known: '', count: 0, read: true }, { hash: 'h-no', name: 'Privat', known: '', count: 0, read: false },
];
const every = (o = {}) => inbox({ state: { folders: true }, ...o, answers: { '/folders': { ok: true, folders: FOLDERS }, ...o.answers },
  folders: { inbox: Array.from({ length: 5 }, (x, i) => mail(100 - i)), sent: [], 'h-ar': [mail(100), mail(50)], 'h-ku': [mail(51)] } });
const options = (s, sel) => s.$$(sel + ' option').map((e) => [e.getAttribute('value'), e.textContent]);
async function choose(s, sel, value) { const e = s.$(sel); e.options = s.$$(sel + ' option'); e.selectedIndex = e.options.findIndex((o) => o.getAttribute('value') === value); e.value = value; e.dispatchEvent(new PageEvent('change', { bubbles: true })); await s.after(5); }
async function openMove(s, id) { await s.press('.zib-hit[data-id="' + id + '"]'); await s.press('#zib-ovf-btn'); await s.press('[data-tri="move"]'); }

test('Inbox and Sent only: no other folder is asked for, and there is no "Move to"', async () => {
  const s = await inbox();
  assert.deepEqual(options(s, '#zib-folsel'), [['inbox', 'Inbox'], ['sent', 'Sent']]);
  await s.press('.zib-hit[data-id="99"]');
  assert.deepEqual(s.$$('.zib-ovf-item').map((e) => e.getAttribute('data-tri')), ['unread', 'archive', 'junkemail', 'deleteditems']);
  assert.equal(s.calls.filter((c) => c[1] === '/folders').length, 0);
});

test('every folder: the switcher lists those with mail, and Inbox opens without waiting for the list', async () => {
  const s = await every();
  assert.deepEqual(options(s, '#zib-folsel'), [['inbox', 'Posteingang (34)'], ['sent', 'Gesendet'], ['h-ar', 'Archiv (2)'], ['h-ku', 'Kunden / <b>Springfield</b> (1)']]);
  assert.equal(s.$$('#zib-folsel b').length, 0, 'a name is text, never a tag');
  await choose(s, '#zib-folsel', 'h-ku');
  assert.deepEqual(s.rows(), ['Subject 51']);

  const slow = await every({ answers: { '/folders': new Promise(() => {}) } });
  assert.equal(slow.rows().length, 5);
});

test('the list of folders comes late or not at all: what is open stays open', async () => {
  const s = await every({ answers: { '/folders': { kind: 'offline', message: 'No signal.' } } });
  assert.equal(s.rows().length, 5);
  assert.ok(s.toasts.includes('Couldn’t load your folders. No signal.'));
  assert.deepEqual(options(s, '#zib-folsel').map((o) => o[0]), ['inbox', 'sent']);
});

test('Move to: any folder but the one on screen, held behind Undo, then the message is found in its new folder', async () => {
  const s = await every();
  await openMove(s, 100);
  assert.deepEqual(options(s, '.zib-move-sel').map((o) => o[1]), ['Choose a folder…', 'Gesendet', 'Archiv', 'Kunden / <b>Springfield</b>', 'Leer', 'Privat (not shown here)']);
  await s.press('#zib-move-go');
  assert.deepEqual(s.toasts, [], 'no folder chosen: nothing happens');
  s.$('.zib-move-sel').value = 'h-ar';
  await s.press('#zib-move-go');
  assert.ok(s.toasts.includes('Moved to Archiv'));
  const moves = () => s.calls.filter((c) => c[1].endsWith('/move')).map((c) => [c[1], c[2].to]);
  assert.deepEqual(moves(), [], 'nothing is sent while Undo is there');
  await s.after(5200);
  assert.deepEqual(moves(), [['/message/100/move', 'h-ar']]);
  await choose(s, '#zib-folsel', 'inbox');
  assert.ok(!s.rows().includes('Subject 100'), 'not where it was, though the index may still say so');
  await choose(s, '#zib-folsel', 'h-ar');
  assert.deepEqual(s.rows(), ['Subject 100', 'Subject 50']);
});

test('Move to: the folders do not load, and Cancel moves nothing', async () => {
  let bad = true;
  const s = await every({ answers: { '/folders': () => (bad ? { kind: 'server', message: 'Trouble.' } : { ok: true, folders: FOLDERS }) } });
  await openMove(s, 100);
  assert.match(s.$('.zib-movepick').textContent, /Couldn’t load folders\. Trouble\./);
  bad = false;
  await s.press('#zib-move-retry');
  await s.press('#zib-move-cancel');
  await s.after(6000);
  assert.equal(s.calls.filter((c) => c[1].endsWith('/move')).length, 0);
});

test('a search says which folder a message was found in', async () => {
  const s = await every({ answers: { '/search': { results: [mail(1, { folder: 'inbox', folder_name: 'Posteingang' }), mail(2, { folder: 'other', folder_name: 'Junk' })] } } });
  await s.type('#zib-q', 'lamp');
  assert.deepEqual(s.$$('.zib-hit').map((e) => (e.querySelector('.zib-hit-in') || { textContent: '' }).textContent), ['', 'Junk']);
});

test('an email handed over by the chat or by another app opens in the composer, with its documents', async () => {
  const TOKEN = 'ab'.repeat(16);
  for (const options of [{ handoff: TOKEN }, { zibHandoff: TOKEN }]) {
    const s = await inbox({ answers: { ['/compose/handoff/' + TOKEN]: { to: 'casey@example.com', subject: 'The care sheet', body: 'Hi Casey', docs: [{ id: 4, title: 'Care sheet', how: 'attach' }] } } });
    s.doc.dispatchEvent(new PageEvent('zdz_app_launch', { detail: { appId: 'inbox', options } }));
    await s.after(20);
    assert.equal(s.$('.zib-c-subj').value, 'The care sheet', JSON.stringify(options));
    assert.match(s.$('#zib-card').textContent, /Care sheet/);
  }
  let down = true;
  const slow = await inbox({ answers: { '/connection': () => (down ? new Error('Too slow') : { connection: CONN, write: true, reading: true }), ['/compose/handoff/' + TOKEN]: { to: '', subject: 'It waited', body: '', docs: [] } } });
  slow.doc.dispatchEvent(new PageEvent('zdz_app_launch', { detail: { appId: 'inbox', options: { handoff: TOKEN } } }));
  await slow.after(20);
  down = false;
  await slow.press('#zib-conn-retry');
  await slow.after(20);
  assert.equal(slow.$('.zib-c-subj').value, 'It waited', 'the mailbox was not there at first');
  const other = await inbox();
  other.doc.dispatchEvent(new PageEvent('zdz_app_launch', { detail: { appId: 'inbox', options: { handoff: 'nonsense' } } }));
  other.doc.dispatchEvent(new PageEvent('zdz_app_launch', { detail: { appId: 'leads', options: { handoff: TOKEN } } }));
  await other.after(20);
  assert.equal(other.$('.zib-c-subj'), null);
});
