/*
 * "Fill it all in" and the one thing that is asked when it is needed (zorderz/assets/js/zdz-setup.js), with the card and the
 * line on home that lead to it (zdz-home.js). Everything can be passed by, each screen is saved by itself, and no step leads
 * out of the app.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, read } from './support/mini-dom.mjs';

const php = read('zorderz/inc/class-zdz-setup.php');
const TEXT = Object.fromEntries([...php.matchAll(/^\t{3}'(\w+)'\s*=> __\( '((?:[^'\\]|\\.)*)', 'zorderz' \)/gm)].map((m) => [m[1], m[2].replace(/\\'/g, "'")]));
TEXT.ways = ['Check', 'Cash', 'Card', 'Bank transfer'];
const words = (n) => (n ? n.textContent.replace(/\u00a0/g, ' ') : '');
const PARTS = [['business', 'Your business name and phone'], ['address', 'Your address'], ['logo', 'Your logo'], ['prices', 'Your prices'], ['pay', 'How customers pay you'], ['clock', 'Your clock']];
const steps = (done = []) => PARTS.map(([key, label]) => ({ key, screen: key, label, done: done.includes(key), says: '' }));
const FIRST = { key: 'estimate', label: 'Write your first estimate', done: false, app: 'estimate-creator', open: { tab: 'new' } };

/** A page with the setup: `server(path, body)` answers what follows /setup, and says what is done from then on. */
function site(o = {}) {
  const sent = [], said = [], store = {}, state = { done: o.done || [], named: !!o.named };
  const all = () => ({ success: true, steps: steps(state.done), named: state.named, left: 4 - state.done.length, initials: 'OSH', business: { name: o.name || '', phone: '', email: '' }, address: {}, labels: { region: 'State', postal: 'ZIP' }, logo: '', prices: o.prices || [], pay: [], due: o.due, zone: o.zone || '' });
  const p = page({ html: '<div id="sv-dash"><div id="dash-top"></div></div><div class="bnav">' + (o.corner || '<button id="bnav-logo" class="bnav-logo"><span class="bnav-logo-text">MWW</span></button>') + '</div><button id="zdz-install-how"></button>', globals: {
    zdzData: { locale: 'en-US', currencySign: '$', l10n: { decimal: '.', thousands: ',' }, userId: 5, apiUrl: 'https://app.example.com/wp-json/zorderz/v1/', nonce: 'n', apps: [{ id: 'estimate-creator', nm: 'Estimates' }],
      setup: o.may === false ? null : { url: 'https://app.example.com/wp-json/zorderz/v1/setup', named: state.named, pays: !!o.pays, left: 4, parts: Object.fromEntries(PARTS), text: TEXT },
      home: { apps: ['estimate-creator'], may: true, ask: false, day: true, now: { visit: null, later: 0, notes: [], tiles: [], steps: o.home || [] }, list: [], url: 'https://app.example.com/wp-json/zorderz/v1/home', text: { free: 'Nothing booked yet', freeSays: 'f', newOne: 'New estimate', phone: 'Put this app on your phone' } } },
    localStorage: { getItem: (k) => (k in store ? store[k] : null), setItem: (k, v) => { store[k] = String(v); }, removeItem: (k) => { delete store[k]; } },
    openApp() {}, refreshIcons() {}, showToast: (t) => said.push(t), zdzDeviceClass: () => (o.computer ? 'desktop' : 'phone'),
    fetch: async (url, q) => {
      const path = String(url).replace(/^.*\/setup/, ''), body = q.body && typeof q.body === 'string' ? JSON.parse(q.body) : null;
      if (/home\/day$/.test(url)) { sent.push(['day']); const a = { visit: null, later: 0, notes: [], tiles: [], steps: o.home || [] }; return { ok: true, status: 200, headers: { get: () => 'application/json' }, text: async () => JSON.stringify(a), json: async () => a }; }
      if (body) { sent.push([path, body]); }
      const no = o.server ? o.server(path, body) : null;
      if (body && !no) { const key = path.slice(1); if (PARTS.some((x) => x[0] === key)) { state.done = [...state.done, key]; } if (key === 'business') { state.named = true; } }
      const a = no ? { code: 'no', message: no.message, data: { status: 400, field: no.field } } : { ...all(), kept: 2, ...(body && path === '/business' ? { me: body.me, called: body.name } : {}) };
      return { ok: !no, status: no ? 400 : 200, headers: { get: () => 'application/json' }, text: async () => JSON.stringify(a), json: async () => a };
    },
  } });
  p.run('zorderz/assets/js/zdz-kit.js').run('zorderz/assets/js/zdz-setup.js').run('zorderz/assets/js/zdz-home.js');
  p.doc.dispatchEvent(new p.win.Event('DOMContentLoaded'));
  const sheet = () => [...p.doc.querySelectorAll('.zdz-sheet')].pop();
  const press = async (t) => { const b = [...(sheet() || p.doc.body).querySelectorAll('button')].filter((x) => words(x) === t || words(x).startsWith(t)).pop(); assert.ok(b, 'no button "' + t + '" in: ' + words(sheet() || p.doc.body)); b.click(); await p.after(60); };
  const box = (name) => sheet().querySelector('[name="' + name + '"]');
  const title = () => words(sheet() && sheet().querySelector('.zdz-sheet-title'));
  return { p, sent, said, store, sheet, press, box, title, setup: p.win.ZDZSetup, at: () => p.doc.getElementById('zdz-day') };
}
const open = async (s) => { s.p.win.ZDZSetup.open(); await s.p.after(60); return s; };

/* ---- home: never in the way */

test('before the first estimate home says that somebody can start, and asks for nothing', async () => {
  const s = site({ home: [...steps(['clock']), FIRST] });
  assert.match(words(s.at()), /^New estimateYou can start right away.*Zorderz asks for the rest when you need it\.Fill it all in$/);
  assert.equal(s.at().querySelector('input'), null);
  await s.press('Fill it all in');
  assert.match(words(s.sheet()), /1 of 7 done.*Your business name and phone.*Your address.*Your logo.*Your prices.*How customers pay you.*Your clock.*Put this app on your phone/);
  assert.doesNotMatch(words(s.sheet()), /first estimate/, 'work is no part of the setup');
});

test('after it one line is left, which goes when everything is in, or when it is taken off', async () => {
  const s = site({ home: [...steps(['clock', 'business']), { ...FIRST, done: true }] });
  assert.match(words(s.at()), /Nothing booked yet.*New estimateFill it all in2 of 7 done$/);
  await s.press('Fill it all in');
  await s.press('Take this off my home screen');
  assert.deepEqual(s.store, { zdz_steps_off_5: '1' });
  await s.p.after(400);
  assert.doesNotMatch(words(s.at()), /Fill it all in/);
  assert.doesNotMatch(words(site({ computer: true, home: [...steps(PARTS.map((x) => x[0])), { ...FIRST, done: true }] }).at()), /Fill it all in/);
  assert.doesNotMatch(words(site({ may: false, home: [] }).at()), /Fill it all in/, 'nobody else hears of it');
});

/* ---- one short screen at a time */

test('"Go through them" takes one after the other, and Skip and Save both go on', async () => {
  const s = await open(site({ done: ['clock'] }));
  assert.equal(s.title(), 'Fill it all in');
  await s.press('Go through them');
  assert.equal(s.title(), 'Who is it from?');
  s.box('name').value = 'Oak Street Handyman'; s.box('phone').value = '555-0142';
  await s.press('Save');
  assert.deepEqual(s.sent, [['/business', { name: 'Oak Street Handyman', phone: '555-0142', me: '', email: '' }]]);
  assert.equal(words(s.p.doc.querySelector('.bnav-logo-text')), 'OSH', 'the letters at the bottom are the business\'s own at once');
  assert.equal(s.title(), 'Your address');
  await s.press('Skip'); assert.equal(s.title(), 'Your logo');
  await s.press('Skip'); assert.equal(s.title(), 'Your prices');
  await s.press('Skip'); assert.equal(s.title(), 'How customers pay you');
  const ways = [...s.sheet().querySelectorAll('input')].filter((x) => x.type === 'checkbox');
  ways[1].checked = true; s.box('other').value = 'Zelle, Venmo';
  await s.press('Save');
  assert.deepEqual(s.sent[1], ['/pay', { ways: ['Cash', 'Zelle', ' Venmo'] }]);
  assert.equal(s.title(), 'Fill it all in', 'at the end the list, with what is left');
  assert.match(words(s.sheet()), /3 of 6 done/);
  assert.equal(s.sent.length, 2, 'what was skipped was not sent');
});

test('the corner that opens Settings has a gear until the business has a name, then its letters, then its logo; the word stays', async () => {
  const corner = '<button id="bnav-logo" class="bnav-logo is-one"><i data-lucide="settings"></i><span class="ni-label">Settings</span></button>';
  let answer = { named: false };
  const s = await open(site({ corner, server: () => null }));
  const at = () => s.p.doc.getElementById('bnav-logo');
  const fetched = s.p.win.fetch;
  s.p.win.fetch = async (url, q) => { const r = await fetched(url, q), all = JSON.parse(await r.text()), a = { ...all, ...(q.body ? answer : {}) }; return { ...r, text: async () => JSON.stringify(a), json: async () => a }; };
  await s.press('Your clock');
  await s.press('Save');
  assert.ok(at().querySelector('i'), 'the site\'s own letters say nothing: the gear stays until the business has a name');
  answer = { named: true };
  await s.press('Your business name and phone');
  s.box('name').value = 'Oak Street Handyman';
  await s.press('Save');
  assert.equal(words(at()), 'OSHSettings');
  assert.equal(at().querySelector('i'), null);
  answer = { named: true, logo: 'https://app.example.com/logo.png' };
  await s.press('Your address');
  await s.press('Save');
  assert.equal(at().querySelector('img').src, 'https://app.example.com/logo.png');
  assert.equal(words(at()), 'Settings');
});

test('one that was picked from the list goes back to the list', async () => {
  const s = await open(site());
  await s.press('Your address');
  assert.equal(s.title(), 'Your address');
  assert.match(words(s.sheet()), /State.*ZIP/, 'in the words of the country');
  await s.press('Back');
  assert.equal(s.title(), 'Fill it all in');
  await s.press('Your address');
  s.box('street').value = '1 Oak St';
  await s.press('Save');
  assert.equal(s.title(), 'Fill it all in');
});

test('what is refused is said on the same screen, at its box, and nothing typed is lost', async () => {
  const s = await open(site({ server: (path, body) => (path === '/business' && body && !body.name ? { message: 'Type what your business is called.', field: 'name' } : null) }));
  await s.press('Your business name');
  s.box('phone').value = '555-0142';
  await s.press('Save');
  assert.equal(s.title(), 'Who is it from?');
  assert.match(words(s.sheet().querySelector('.zdz-sheet-status')), /Type what your business is called/);
  assert.equal(s.box('phone').value, '555-0142');
});

test('a screen that did not come is asked for once more, and can be left', async () => {
  let off = true;
  const s = site({ server: (path, body) => (off && !body ? { message: 'no' } : null) });
  s.setup.screen('business');
  await s.p.after(60);
  assert.match(words(s.sheet()), /Check the signal and try again/);
  await s.press('Save');
  assert.equal(s.sent.length, 0);
  off = false;
  await s.press('Save');
  s.box('name').value = 'Oak Street Handyman';
  await s.press('Save');
  assert.deepEqual(s.sent, [['/business', { name: 'Oak Street Handyman', phone: '', me: '' }]]);
});

test('the price list: added one by one, and what still stands in the boxes goes with Save', async () => {
  const prices = [{ id: 'tv-mount', name: 'TV <b>mount</b>', price: 150, plain: true }, { id: 'window', name: 'Window by size', price: null, plain: false }];
  const s = await open(site({ prices }));
  await s.press('Your prices');
  assert.match(words(s.sheet()), /TV <b>mount<\/b>\$150\.00Window by sizeby its own rules/);
  assert.equal(s.sheet().querySelector('b'), null, 'a name is never markup');
  s.box('what').value = 'Shelf'; s.box('price').value = '45';
  await s.press('Add it');
  assert.deepEqual(s.sent.pop(), ['/price', { id: '', name: 'Shelf', price: '45' }]);
  assert.equal(s.box('what').value, '', 'ready for the next one');
  await s.press('TV <b>mount');
  assert.deepEqual([s.box('what').value, s.box('price').value], ['TV <b>mount</b>', '150']);
  const before = s.sent.length;
  await s.press('Remove');
  assert.equal(s.sent.length, before, 'asked once');
  await s.press('Yes, remove it');
  assert.deepEqual(s.sent.pop(), ['/price/remove', { id: 'tv-mount' }]);
  s.box('what').value = 'Faucet'; s.box('price').value = '120';
  await s.press('Save');
  assert.deepEqual(s.sent.pop(), ['/price', { id: '', name: 'Faucet', price: '120' }]);
  assert.equal(s.title(), 'Fill it all in');
});

test('what was typed is not dropped by one press of Back or Skip', async () => {
  const s = await open(site());
  await s.press('Your address');
  const at = s.box('street');
  at.dispatchEvent(new s.p.win.Event('focusin', { bubbles: true }));
  at.value = '1 Oak St';
  at.dispatchEvent(new s.p.win.Event('input', { bubbles: true }));
  await s.press('Back');
  assert.equal(s.title(), 'Your address');
  assert.match(words(s.sheet().querySelector('.zdz-sheet-status')), /not saved yet/);
  await s.press('Back');
  assert.equal(s.title(), 'Fill it all in');
});

test('what leads out of the sheet does not stop the way through it', async () => {
  const home = [...steps(['business', 'address', 'logo', 'prices', 'pay']), { key: 'password', label: 'Set a password', done: false }, { ...FIRST, done: true }];
  const s = site({ home, done: ['business', 'address', 'logo', 'prices', 'pay'] });
  await s.press('Fill it all in');
  await s.press('Go through them');
  assert.equal(s.title(), 'Your clock');
  await s.press('Skip');
  assert.equal(s.title(), 'Fill it all in', 'back on the list, where the password and the phone stand');
});

test('pressed twice it opens once, and a part alone has its name', async () => {
  const s = site();
  s.setup.open(); s.setup.open();
  await s.p.after(80);
  assert.equal(s.p.doc.querySelectorAll('.zdz-sheet').length, 1);
  const t = site();
  t.p.win.zdzData.setup.parts = { clock: 'Your clock' };
  t.setup.screen('clock');
  await t.p.after(60);
  assert.equal(t.title(), 'Your clock');
});

test('a chosen home that still goes by world time says so, until the clock is set', async () => {
  const zone = Intl.DateTimeFormat().resolvedOptions().timeZone, away = !/^(Etc\/|GMT|UTC|UCT)/i.test(zone || 'UTC');
  const say = (done) => words(site({ home: [...steps(done), { ...FIRST, done: true }] }).at());
  assert.equal(/goes by world time/.test(say([])), away);
  assert.doesNotMatch(say(['clock']), /world time/);
});

/* ---- asked when it is needed */

test('the reason is the one of the moment, where somebody gives one', async () => {
  const s = site();
  s.setup.need('name', null, 'So your text to Riley says who is coming.');
  await s.p.after(60);
  assert.match(words(s.sheet()), /^Who is it from\?.*So your text to Riley says who is coming\./s);
  assert.doesNotMatch(words(s.sheet()), /top of the paper/);
  assert.ok(s.box('me'), 'their first name is asked for here too, and can be left out');
});

test('the name is asked for once, before the first email, and "Not now" holds nothing up', async () => {
  const s = site();
  let went = null;
  s.setup.need('name').then((x) => { went = x; });
  await s.p.after(60);
  assert.equal(s.title(), 'Who is it from?');
  assert.equal(s.box('email'), null, 'two boxes, no more');
  await s.press('Not now'); await s.p.after(500);
  assert.equal(went, false);
  assert.equal(await s.setup.need('name'), false);
  assert.equal(s.store.zdz_setup_asked_name, '1');
  const t = site(), called = [];
  t.p.win.zdzCallMe = (...names) => called.push(names);
  t.setup.need('name').then((x) => { went = x; });
  await t.p.after(60);
  t.box('name').value = 'Oak Street Handyman';
  await t.press('Save'); await t.p.after(500);
  assert.deepEqual([went, t.said, t.sent], [true, ['Saved'], [['/business', { name: 'Oak Street Handyman', phone: '', me: '' }]]]);
  assert.deepEqual(called, [['', 'Oak Street Handyman']], 'home says it from here on, without loading the page again');
  assert.equal(await t.setup.need('name'), false, 'it is known from here on');
  for (const own of [{ named: true }, { may: false }]) { const q = site(own); assert.equal(await q.setup.need('name'), false); assert.equal(q.sheet(), undefined); }
});

test('how customers pay, and when, is asked for once before the first invoice', async () => {
  const s = site({ due: 30 });
  let went = null;
  s.setup.need('pay').then((x) => { went = x; });
  await s.p.after(60);
  assert.equal(s.title(), 'How customers pay you');
  const due = s.sheet().querySelector('select');
  assert.deepEqual([...due.querySelectorAll('option')].map(words), ['When the customer gets it', 'In 7 days', 'In 14 days', 'In 30 days']);
  s.sheet().querySelectorAll('input')[0].checked = true;
  s.box('other').value = 'Zelle to 555 0100';
  due.value = '0';
  await s.press('Save'); await s.p.after(500);
  assert.deepEqual([went, s.sent], [true, [['/pay', { ways: ['Check', 'Zelle to 555 0100'], due: 0 }]]]);
  assert.equal(await s.setup.need('pay'), false, 'it is known from here on');
  const own = site({ due: 45 });
  own.setup.screen('pay');
  await own.p.after(60);
  assert.deepEqual([...own.sheet().querySelectorAll('option')].map(words).pop(), 'In 45 days', 'a number of the business\'s own stays');
  const none = site();
  none.setup.screen('pay');
  await none.p.after(60);
  assert.equal(none.sheet().querySelector('select'), null, 'no invoices here, nothing to ask about them');
  assert.equal(await site({ pays: true }).setup.need('pay'), false);
  assert.equal(await site().setup.need('something else'), false);
});

test('prices typed on an estimate are sent once, and a site that does not answer takes nothing with it', async () => {
  const s = site();
  assert.equal(await s.setup.keep([]), 0);
  assert.equal(await s.setup.keep([{ name: 'TV mount', price: 150 }, { name: 'Shelves', price: 45 }]), 2);
  assert.deepEqual([s.sent, s.said], [[['/prices', { list: [{ name: 'TV mount', price: 150 }, { name: 'Shelves', price: 45 }] }]], ['Prices remembered: 2']]);
  assert.equal(await site({ server: () => ({ message: 'x' }) }).setup.keep([{ name: 'a', price: 1 }]), 0);
});

test('no part of it, nor what leads to it, opens the backend', () => {
  for (const f of ['zorderz/assets/js/zdz-setup.js', 'zorderz/assets/js/zdz-home.js', 'zorderz/inc/class-zdz-setup.php', 'zorderz/inc/class-zdz-home-start.php']) {
    const code = read(f).replace(/\/\*[\s\S]*?\*\/|\/\/.*$/gm, '');
    assert.doesNotMatch(code, /admin_url\(|adminUrl|wp-admin(?!\/includes)/, f);
  }
});
