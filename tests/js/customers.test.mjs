/*
 * The customers of somebody who works alone (zorderz-apps/apps/estimate/assets/js/customers.js): found by name from the search on
 * home, and one of them on a sheet with how to reach them and the two things one does next.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, read } from './support/mini-dom.mjs';

const php = read('zorderz-apps/apps/estimate/includes/class-zest-customers.php');
const TEXT = Object.fromEntries([...php.matchAll(/^\t{3}'(\w+)'\s*=> __\( '((?:[^'\\]|\\.)*)', 'zorderz' \)/gm)].map((m) => [m[1], m[2].replace(/\\'/g, "'")]));
const words = (n) => (n ? n.textContent.replace(/\u00a0/g, ' ') : '');
const PAT = { name: 'Pat Example', phone: '701 555 0123', email: 'pat@example.com', street: '22 Oak Ave', city: 'Fargo', state: 'ND', zip: '58102' };
const ONE = { person: PAT, paid: '$95.00', owed: '$260.00', papers: [{ id: 12, number: 'EST-0001', what: 'Hang <b>3</b> shelves', says: 'Sent', total: '$260.00', owes: true }], visits: [{ job: 7, what: 'Fix the gate', when: 'Jan 1', status: 'done' }, { job: 8, what: '', when: 'Jan 5', status: 'open' }] };

function site(reply = {}, o = {}) {
  const asked = [], opened = [], booked = [];
  const p = page({ globals: { zdzData: { locale: 'en-US' }, zestWidget: { nonce: 'e' }, zestCustomers: { text: TEXT }, ZJOBBook: o.jobs === false ? undefined : {}, openApp: (id, x) => opened.push([id, x]), zdzMapsUrl: (a) => 'https://maps.example.com/?q=' + encodeURIComponent(a) } });
  p.run('zorderz/assets/js/zdz-kit.js');
  p.win.ZDZ.ui.ajax = (a, d) => { asked.push([a, { ...d }]); const v = { zest_customer: ONE, zest_customers: { people: [{ key: 'e12', name: 'Pat Example', more: '22 Oak Ave' }, { key: 'j9', name: '701 555 0144', more: '701 555 0144' }] }, zest_customer_find: { people: [{ key: 'e12', name: 'Pat Example', more: '22 Oak Ave' }] }, ...reply }[a]; return v instanceof Error ? Promise.reject(v) : Promise.resolve(v); };
  p.doc.addEventListener('zjob_book', (e) => booked.push(e.detail.person.name));
  p.run('zorderz-apps/apps/estimate/assets/js/customers.js');
  const sheet = () => [...p.doc.querySelectorAll('.zdz-sheet')].pop();
  const press = async (t) => { const b = [...sheet().querySelectorAll('button')].filter((x) => words(x).includes(t)).pop(); assert.ok(b, 'no "' + t + '" in: ' + words(sheet())); b.click(); await p.after(400); };
  return { p, asked, opened, booked, sheet, press };
}

test('the search on home finds a customer, and a press opens them', async () => {
  const s = site();
  const found = await s.p.win.ZDZFind[0]('pat');
  assert.deepEqual([found.length, found[0].name, found[0].more], [1, 'Pat Example', '22 Oak Ave']);
  found[0].run();
  await s.p.after(20);
  assert.deepEqual(s.asked, [['zest_customer_find', { nonce: 'e', q: 'pat' }], ['zest_customer', { nonce: 'e', key: 'e12' }]]);
  assert.match(words(s.sheet()), /^Pat Example.*22 Oak Ave, Fargo, ND 58102.*701 555 0123 · pat@example\.com/s);
});

test('one sheet says what they owe and paid, how to reach them, what was written, and when somebody was there', async () => {
  const s = site();
  s.p.win.ZESTCustomers.open('e12');
  await s.p.after(20);
  const links = [...s.sheet().querySelectorAll('a')].map((a) => a.href);
  assert.deepEqual(links.slice(0, 2), ['tel:7015550123', 'sms:7015550123']);
  assert.match(links[2], /maps\.example\.com.*22%20Oak/);
  assert.match(words(s.sheet()), /\$260\.00.*\$95\.00/s);
  assert.match(words(s.sheet()), /Hang <b>3<\/b> shelves/, 'a customer\'s words are text');
  assert.equal(s.sheet().querySelector('b'), null);
  await s.press('shelves');
  await s.p.win.ZESTCustomers.open('e12');
  await s.p.after(20);
  await s.press('Fix the gate');
  assert.deepEqual(s.opened.map(([a, x]) => [a, JSON.stringify(x)]), [['estimate-creator', '{"estimate_id":12}'], ['jobs', '{"job":7}']]);
});

test('an estimate and a visit begin with them', async () => {
  const s = site();
  s.p.win.ZESTCustomers.open('e12');
  await s.p.after(20);
  await s.press('New estimate');
  assert.deepEqual([s.opened[0][0], s.opened[0][1].tab, s.opened[0][1].person.name], ['estimate-creator', 'new', 'Pat Example']);
  s.p.win.ZESTCustomers.open('e12');
  await s.p.after(20);
  await s.press('Book a visit');
  assert.deepEqual(s.booked, ['Pat Example']);
  const none = site({}, { jobs: false });
  none.p.win.ZESTCustomers.open('e12');
  await none.p.after(20);
  assert.doesNotMatch(words(none.sheet()), /Book a visit/, 'without Jobs there is nothing to book with');
});

test('all of them are a list, and one that cannot be read says so', async () => {
  const s = site();
  s.p.doc.dispatchEvent(new s.p.win.CustomEvent('zest_customers'));
  await s.p.after(20);
  assert.equal((words(s.sheet()).match(/701 555 0144/g) || []).length, 1, 'what is known of somebody is said once');
  await s.press('Pat Example');
  await s.p.after(20);
  assert.match(words(s.sheet()), /22 Oak Ave, Fargo/);
  const bad = site({ zest_customer: new Error('That customer is not there any more.') });
  bad.p.win.ZESTCustomers.open('e99');
  await bad.p.after(20);
  assert.match(words(bad.sheet()), /not there any more/);
});
