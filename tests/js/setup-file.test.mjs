/*
 * What somebody who works alone has built up, and the file they can take along (zorderz/assets/js/zdz-mine.js): out of a copy they
 * tried, into another one or into their own site. Nothing of it happens before they saw what is in it.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, read } from './support/mini-dom.mjs';

const php = read('zorderz/inc/class-zdz-setup-file.php');
const TEXT = Object.fromEntries([...php.matchAll(/^\t{3}'(\w+)'\s*=> __\( '((?:[^'\\]|\\.)*)', 'zorderz' \)/gm)].map((m) => [m[1], m[2].replace(/\\'/g, "'")]));
const words = (n) => (n ? n.textContent.replace(/\u00a0/g, ' ') : '');
const FILE = { zorderz_data_bundle: { format_version: 1 }, mine: { first_name: 'Jo' } };
const NAME = 'Oak Street Handyman - Zorderz setup.json';

function site(o = {}) {
  const asked = [], said = [], saved = [], reloads = [0];
  const p = page({ html: '<div id="sv-dash"><div id="app-grid-container"></div></div><div id="settings-mine" hidden></div>', globals: {
    zdzData: { locale: 'en-US', mine: { url: 'https://app.example.com/wp-json/zorderz/v1/setup', text: TEXT }, home: { now: { built: o.built || [] } } },
    showToast: (t) => said.push(t), refreshIcons() {}, zdzDeviceClass: () => (o.computer ? 'desktop' : 'phone'), openApp: (a, x) => saved.push([a, x]),
  } });
  p.run('zorderz/assets/js/zdz-kit.js');
  p.win.location.reload = () => { reloads[0]++; };
  p.win.navigator.canShare = () => !!o.share;
  p.win.navigator.share = o.share;
  p.win.ZDZ.ui.rest = (url, q) => { const path = url.replace(/^.*\/setup/, ''), body = q && q.body; asked.push(JSON.parse(JSON.stringify(body ? [path, body] : [path]))); const v = o.reply ? o.reply(path, body) : null; if (v instanceof Error) { return Promise.reject(v); } return Promise.resolve(v || (path === '/so-far' ? { name: 'Oak Street Handyman', rows: [{ key: 'customers', says: '4', label: 'customers', event: 'zest_customers' }, { key: 'prices', says: '3', label: 'prices', screen: 'prices' }] } : body ? { success: true, says: ['Oak Street Handyman', '3 prices'], left: o.left || [] } : { file: FILE, name: NAME })); };
  p.run('zorderz/assets/js/zdz-mine.js');
  p.doc.dispatchEvent(new p.win.Event('DOMContentLoaded'));
  const click = p.win.HTMLElement.prototype.click;
  p.win.HTMLElement.prototype.click = function () { if (this.tagName === 'A' && this.download) { saved.push([this.download, this.href]); return; } click.call(this); };
  const sheet = () => [...p.doc.querySelectorAll('.zdz-sheet')].pop();
  const press = async (t, ms = 60) => { const b = [...(sheet() || p.doc.body).querySelectorAll('button')].filter((x) => words(x) === t).pop(); assert.ok(b, 'no "' + t + '" in: ' + words(sheet() || p.doc.body)); b.click(); await p.after(ms); };
  const choose = async (text, size) => { const x = sheet().querySelector('input[type="file"]'); x.files = [{ size: size || text.length, text: async () => text }]; x.dispatchEvent(new p.win.Event('change')); await p.after(40); };
  return { p, asked, said, saved, reloads, sheet, press, choose, M: p.win.ZDZMine };
}

test('the file goes out under the business\'s own name; on a phone that can, over its share sheet', async () => {
  const s = site({ computer: true });
  s.M.take();
  await s.p.after(20);
  assert.match(words(s.sheet()), /Your name, logo, prices, and how customers pay you, in one file\..*Customers, estimates, and photos stay here\./s);
  await s.press('Save the file');
  assert.equal(s.saved[0][0], NAME);
  assert.deepEqual(JSON.parse(await s.p.urls.made[0].b.text()), FILE);
  assert.match(s.said[0], /Saved/);
  const shared = [];
  const phone = site({ share: async (x) => { shared.push(x.files[0].name); } });
  phone.M.take();
  await phone.p.after(20);
  await phone.press('Save the file');
  assert.deepEqual([shared, phone.saved.length], [[NAME], 0]);
});

test('a page around it may take the file instead, and a share that is closed again is nothing', async () => {
  const s = site();
  const got = [];
  s.p.win.zdzTakeAway = (text, name) => { got.push([JSON.parse(text).mine.first_name, name]); return true; };
  s.M.take();
  await s.p.after(20);
  await s.press('Save the file');
  assert.deepEqual([got, s.saved.length], [[['Jo', NAME]], 0]);
  const off = site({ share: async () => { throw Object.assign(new Error('x'), { name: 'AbortError' }); } });
  off.M.take();
  await off.p.after(20);
  await off.press('Save the file');
  assert.deepEqual([off.said.length, off.saved.length], [0, 0]);
  assert.ok(off.sheet(), 'the sheet stands there still');
});

test('a file comes in: first what is in it, then a press, then the page begins with it', async () => {
  const s = site();
  s.M.bring();
  await s.p.after(20);
  const use = () => [...s.sheet().querySelectorAll('button')].find((b) => words(b) === 'Use it');
  assert.equal(use().style.display, 'none', 'nothing to use yet');
  await s.choose(JSON.stringify(FILE));
  assert.deepEqual(s.asked[0], ['/file', { file: FILE, dry: true }], 'looked at, and nothing changed');
  assert.match(words(s.sheet()), /In it:Oak Street Handyman3 prices/);
  await s.press('Use it', 1200);
  assert.deepEqual([s.asked[1], s.reloads[0]], [['/file', { file: FILE }], 1]);
  const some = site({ left: ['the logo'] });
  some.M.bring();
  await some.p.after(20);
  await some.choose(JSON.stringify(FILE));
  await some.press('Use it', 200);
  assert.match(some.said[0], /without: the logo/, 'what was left out is named');
});

test('what is no setup file is said, and changes nothing', async () => {
  const s = site({ reply: (path, body) => (body ? Object.assign(new Error('That is not a Zorderz setup file, or nothing is in it.'), { body: {} }) : null) });
  s.M.bring();
  await s.p.after(20);
  for (const text of ['not json', '{"a":1}']) {
    await s.choose(text);
    assert.match(words(s.sheet()), /not a Zorderz setup file/);
  }
  await s.choose('{}', 9000000);
  assert.match(words(s.sheet()), /not a Zorderz setup file/, 'nor one that is far too large');
  assert.equal(s.asked.filter((x) => x[1] && !x[1].dry).length, 0);
});

test('what was built up stands under the apps in one line, and opens in full', async () => {
  const s = site({ built: [{ says: '$95.00', label: 'came in' }, { says: '4', label: 'customers' }, { says: '2', label: 'jobs done' }, { says: '3', label: 'prices' }] });
  const line = s.p.doc.getElementById('zdz-mine');
  assert.equal(words(line), 'Your business so far$95.00 came in · 4 customers · 2 jobs done');
  line.click();
  await s.p.after(40);
  assert.match(words(s.sheet()), /^Oak Street Handyman.*4customers.*3prices/s);
  const heard = [];
  s.p.doc.addEventListener('zest_customers', () => heard.push(1));
  await s.press('4customers', 400);
  assert.equal(heard.length, 1);
  s.M.strip([]);
  assert.equal(s.p.doc.getElementById('zdz-mine'), null, 'with nothing yet there is no line');
  assert.match(words(s.p.doc.getElementById('settings-mine')), /^Your business.*Take it with you.*Bring in a setup file/s);
});
