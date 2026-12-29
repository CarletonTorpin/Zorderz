/**
 * An opened Project, on the page: the people of its steps with Confirm, somebody else, Clear and Message; what was sold and its
 * sizes; Email the customer and Call; and the notes on its photos.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/jobs-dom.mjs';

const APP = 'zorderz-apps/apps/jobs/assets/js/';
const PID = '01J8ZQ4T7M0000000000000001';
const TWO = '01J8ZQ4T7M0000000000000002';
const ok = (data) => ({ success: true, data });
const no = (message) => ({ success: false, data: { message } });
const who = (user_id, name, more = {}) => ({ user_id, name, can_message: true, ...more });
const cand = (user_id, name, why, more = {}) => ({ ...who(user_id, name), why, level: '', can_open: true, ...more });
const step = (role, label, more = {}) => ({ role, label, confirmed: null, candidates: [], territories: null, used_roles: false, can_confirm: true, ...more });
const people = (roles, everyone = []) => ({ roles, everyone });
const INSTALL = step('installer', 'Installer', { candidates: [cand(45, 'Sam Example', ['Holds the job: Install', 'Works in the field']), cand(46, 'Robin Example', ['Works in the field'])] });

const detail = (id, parts, more = {}) => ({
  project: { id, code: 'P-1', status: 'open', customer_name: 'Casey Exampleton', customer_address: '1 Sample Ln' }, install: {}, jobs: [], people: [{ label: 'Salesperson', name: 'Alex Example' }], said: null, home: null, gate: null,
  orders: { orders: [], forms: [], kinds: {}, can_start: false, sold_needs: false }, next: null, parts, ...more,
});
const photo = (media_id, more = {}) => ({ media_id, url: 'https://app.example.com/m/' + media_id + '?zprj_g=g' + media_id + '&zprj_e=9', thumb_url: 'https://app.example.com/t/' + media_id, title: 'Photo ' + media_id, ...more });

/** A promise the test answers when it wants to. */
const later = () => { const x = {}; x.p = new Promise((r) => { x.say = r; }); return x; };

async function opened(parts, { answers = {}, globals = {}, more = {} } = {}) {
  const loaded = [];
  const went = [];
  const viewed = [];
  const answersNow = { parts };
  const p = page({
    scripts: ['photos', 'part-sold', 'part-people', 'part-marks', 'part-reach', 'projects'].map((f) => APP + f + '.js'),
    answers: { zdz_jobs_projects_list: ok({ rows: [PID, TWO].map((id) => ({ id, code: 'P-1', status: 'open', customer: 'Casey Exampleton', install: {}, orders: {}, parts: [] })), follow: null }),
      zdz_jobs_project_detail: (d) => ok(detail(d.project_id, answersNow.parts, more)), ...answers },
    globals: {
      zjobProjects: { ajaxurl: '/ajax', nonce: 'n1' }, zjobPhotos: { ajaxurl: '/ajax', nonce: 'n2' }, location: { search: '', assign: (u) => went.push(u) },
      Bridge: { loadApp: (app, o) => loaded.push([app, o]) }, ZMLMedia: { openItems: (items, i) => { viewed.push([items, i]); return true; } },
      ZDZ: { ui: { money: (v) => 'S' + Number(v).toFixed(2), marks: { outline: (el, n, notes) => { el.setAttribute('data-drawn', n + '/' + notes); }, grantFrom: (u) => ({ zprj_g: /zprj_g=([^&]*)/.exec(u)[1] }) } } }, ...globals,
    },
  });
  p.doc.body.innerHTML = '<div class="zprj" id="zjob-projects"><div class="zprj-bar"><button class="zprj-tab is-active" data-view="mine">Mine</button><button class="zprj-tab" data-view="all">All</button><button class="zprj-tab zprj-follow-only" aria-pressed="false" hidden></button><input class="zprj-search"></div><div class="zprj-list"></div><div class="zprj-detail" hidden></div><div class="zprj-desk" hidden></div></div>';
  await p.tell('zdz_widgets_rendered');
  await p.click(p.doc.querySelector('.zprj-card'));
  Object.assign(p, { loaded, went, viewed, answersNow });
  p.$ = (sel) => p.doc.querySelector('.zprj-detail').querySelector(sel);
  p.$$ = (sel) => p.doc.querySelector('.zprj-detail').querySelectorAll(sel);
  p.pick = async (sel, value) => { const e = p.$(sel); e.value = value; const Ev = p.w.CustomEvent; e.dispatchEvent(new Ev('change', { target: e })); await p.settle(); };
  return p;
}

/* ---- people ------------------------------------------------------------------------------------------------- */

test('without the part, the plain list of names stands', async () => {
  const p = await opened({});
  assert.match(p.doc.querySelector('.zprj-detail').textContent, /PeopleSalespersonAlex Example/);
  assert.equal(p.$('.zprj-people'), null);
});

test('a step says who is suggested and why; Confirm is one press, and the answer is drawn', async () => {
  const done = people([{ ...INSTALL, confirmed: { ...who(45, 'Sam Example'), by: 'Alex Example', when: 'today', able: true } }]);
  const wait = later();
  const p = await opened({ people: people([INSTALL]) }, { answers: { zjob_project_person: () => wait.p } });
  const sec = p.$('.zprj-people');
  assert.match(sec.textContent, /InstallerSuggested: Sam ExampleHolds the job: Install . Works in the field/);
  assert.doesNotMatch(p.doc.querySelector('.zprj-detail').textContent, /SalespersonAlex/, 'the plain list is not there beside it');
  await p.click(sec.querySelector('.zprj-btn-primary'));
  assert.equal(sec.getAttribute('data-busy'), '1');
  await p.click(sec.querySelector('.zprj-btn-primary'));
  await p.pick('.zprj-person-pick', '46');
  const asked = p.to('zjob_project_person');
  assert.deepEqual(asked.map((a) => [a.project_id, a.role, a.user_id, a.nonce]), [[PID, 'installer', '45', 'n1']], 'pressed twice, sent once');
  wait.say(ok({ people: done }));
  await p.settle();
  assert.match(sec.textContent, /Sam ExampleConfirmed by Alex Example, today/);
  assert.equal(sec.querySelector('.zprj-person-msg').textContent, 'Saved.');
  assert.equal(sec.hasAttribute('data-busy'), false);
  assert.deepEqual(sec.querySelectorAll('button').map((b) => b.textContent), ['Clear', 'Message']);
});

test('a refusal is said, and nothing changes', async () => {
  const p = await opened({ people: people([INSTALL]) }, { answers: { zjob_project_person: no('That person cannot open this project.') } });
  await p.pick('.zprj-person-pick', '46');
  assert.equal(p.to('zjob_project_person')[0].user_id, '46');
  assert.equal(p.$('.zprj-person-msg').textContent, 'That person cannot open this project.');
  assert.match(p.$('.zprj-people').textContent, /Suggested: Sam/);
  assert.equal(p.$('.zprj-btn-primary').disabled, false);
});

test('an answer that comes late lands on no other Project', async () => {
  const wait = later();
  const p = await opened({ people: people([INSTALL]) }, { answers: { zjob_project_person: () => wait.p } });
  await p.click(p.$('.zprj-btn-primary'));
  await p.click(p.$('.zprj-back'));
  await p.click(p.doc.querySelectorAll('.zprj-card')[1]);
  wait.say(ok({ people: people([{ ...INSTALL, confirmed: { ...who(45, 'Sam Example'), by: 'AE', when: 'today', able: true } }]) }));
  await p.settle();
  assert.match(p.$('.zprj-people').textContent, /Suggested: Sam/);
  assert.doesNotMatch(p.$('.zprj-people').textContent, /Confirmed by/);
});

test('who only reads has no button to change it; who cannot get there is not offered', async () => {
  const p = await opened({ people: people([{ ...INSTALL, can_confirm: false }]) });
  assert.equal(p.$$('.zprj-btn-primary').length + p.$$('.zprj-person-pick').length, 0);
  const q = await opened({ people: people([step('installer', 'Installer', { candidates: [cand(46, 'Robin Example', ['Works in the field'], { can_open: false })] })]) });
  assert.equal(q.$('.zprj-btn-primary'), null);
  assert.match(q.$('.zprj-why').textContent, /Robin Example cannot open this project yet/);
});

test('Territories: Yes, or Another, which opens the others', async () => {
  const t = { user_id: 46, name: 'Robin Example', why: 'Covers 10001', others: [{ user_id: 45, name: 'Sam Example' }], can_open: true };
  const p = await opened({ people: people([{ ...INSTALL, territories: t }]) }, { answers: { zjob_project_person: ok({ people: people([INSTALL]) }) } });
  assert.match(p.$('.zprj-people').textContent, /Territories suggests: Robin ExampleCovers 10001/);
  const box = p.$('[data-person-others]');
  assert.equal(box.hidden, true);
  await p.click(p.$('[data-person-other]'));
  assert.equal(box.hidden, false);
  assert.deepEqual(box.querySelectorAll('option').map((o) => o.value), ['', '45'], 'each person once, never the one suggested');
  await p.click(p.$('[data-person-set="46"]'));
  assert.equal(p.to('zjob_project_person')[0].user_id, '46');
});

test('the marks of Team Roles group the choices, and an administrator has everybody', async () => {
  const c = [cand(46, 'Robin Example', ['Works in the field'], { level: 'can' }), cand(45, 'Sam Example', ['Works in the field'], { level: 'learning' }), cand(48, 'Blake Example', ['Works in the field'])];
  const p = await opened({ people: people([step('installer', 'Installer', { candidates: c, used_roles: true }), step('seller', 'Salesperson')], [{ user_id: 46, name: 'Robin Example', seller: false }, { user_id: 31, name: 'Alex Example', seller: true }]) });
  assert.match(p.$('.zprj-person-who').textContent, /Robin Example Can/);
  const [a, b] = p.$$('.zprj-person-pick');
  assert.deepEqual(a.querySelectorAll('optgroup').map((g) => [g.getAttribute('label'), g.querySelectorAll('option').map((o) => o.value).join()]), [['Learning (Team Roles)', '45'], ['Not marked in Team Roles', '48'], ['Everyone else', '31']]);
  assert.deepEqual(b.querySelectorAll('option').map((o) => o.value), ['', '31'], 'only who can sell is offered for the sale');
});

test('Message opens their conversation, and only an address of this site or the web', async () => {
  const p = await opened({ people: people([INSTALL]) }, { answers: { zjob_people_message: ok({ url: 'https://app.example.com/?zim_page=1&c=9' }) } });
  await p.click(p.$('[data-person-msg]'));
  assert.deepEqual([p.to('zjob_people_message')[0].user_id, p.went], ['45', ['https://app.example.com/?zim_page=1&c=9']]);
  const q = await opened({ people: people([INSTALL]) }, { answers: { zjob_people_message: ok({ url: 'javascript:alert(1)' }) } });
  await q.click(q.$('[data-person-msg]'));
  assert.deepEqual(q.went, []);
});

test('a name is text', async () => {
  const p = await opened({ people: people([step('installer', '<b>x</b>', { candidates: [cand(45, '<img src=x>', ['"><i>y</i>'])] })]) });
  assert.equal(p.$('.zprj-people').querySelectorAll('img').length + p.$('.zprj-people').querySelectorAll('b').length + p.$('.zprj-people').querySelectorAll('i').length, 0);
});

/* ---- what was sold ------------------------------------------------------------------------------------------ */

const LINE = { name: 'Desk lamp', detail: 'Kitchen', note: 'Brass base', size: '12 x 24', qty: 3, unit: '', rate: null, total: null };
const TOTALS = { subtotal: 333, discount: 33, tax: 24, shipping: 0, total: 324 };

test('the sizes first, then the lines; no amount where none was sent', async () => {
  const p = await opened({ sold: { sold: true, papers: [{ estimate_num: '1001', lines: [LINE], totals: null }], more: 0 } });
  assert.equal(p.$('.zprj-measure-size').textContent, '12 x 24 \u00d7 3');
  assert.match(p.$('.zprj-soldsec').textContent, /What was soldDesk lampQty 312 x 24\nKitchen\nBrass baseAmounts are left out here\./);
  assert.equal(p.$('.zprj-sold-totals'), null);
});

test('with money: each line, and the sums as the paper has them', async () => {
  const p = await opened({ sold: { sold: false, papers: [{ estimate_num: '1001', lines: [{ ...LINE, rate: 111, total: 333 }], totals: TOTALS }], more: 1 } });
  assert.match(p.$('.zprj-soldsec').textContent, /^What the estimate holdsEstimate 1001Desk lampS333\.00Qty 3 . Rate S111\.00/);
  assert.deepEqual(p.$('.zprj-sold-totals').querySelectorAll('.zprj-row').map((r) => r.textContent), ['SubtotalS333.00', 'DiscountS-33.00', 'TaxS24.00', 'TotalS324.00'], 'a sum of nothing is not a line');
  assert.match(p.$('.zprj-soldsec').textContent, /more estimates/);
});

test('the photos added to the estimate stand with the sizes, and open there', async () => {
  const media = { linked: { items: [photo(5), photo(6, { bucket: 'measurement' })] }, record: { items: [photo(6, { bucket: 'measurement' })] } };
  const p = await opened({ sold: { sold: true, papers: [{ estimate_num: '', lines: [LINE], totals: null }], more: 0 } }, { more: { media } });
  assert.equal(p.$('.zprj-sheets').querySelectorAll('[data-ph="open"]').length, 1);
  const e = await p.click(p.$('.zprj-sheets').querySelector('[data-ph="open"]'));
  assert.deepEqual([e.defaultPrevented, p.viewed.length, [...p.viewed[0][0]].map((x) => x.id), p.viewed[0][1]], [true, 1, [6], 0]);
});

/* ---- reaching the customer ---------------------------------------------------------------------------------- */

const ABOUT = [{ key: 'visit', label: 'Ask for a day' }, { key: 'question', label: 'Ask a question' }];

test('after the next step: Email with what it is about, and Call', async () => {
  const p = await opened({ reach: { people: true, next: { phone: '(555) 555-0101', phone_label: '(555) 555-0101', can_email: true, about: ABOUT } } }, { answers: { zjob_contact_email: ok({ mode: 'inbox', token: 'a1'.repeat(16) }) } });
  assert.equal(p.$('.zprj-reach a').getAttribute('href'), 'tel:5555550101');
  const b = p.$('[data-cust-email]');
  assert.equal(p.$('[data-cust-about]').hidden, true);
  await p.click(b);
  assert.deepEqual([p.$('[data-cust-about]').hidden, b.getAttribute('aria-expanded'), p.to('zjob_contact_email').length], [false, 'true', 0]);
  await p.click(p.$('[data-cust-go="visit"]'));
  assert.deepEqual([p.to('zjob_contact_email')[0].project_id, p.to('zjob_contact_email')[0].about], [PID, 'visit']);
  assert.equal(JSON.stringify(p.loaded), JSON.stringify([['inbox', { zibHandoff: 'a1'.repeat(16) }]]));
});

test('without a mailbox the phone\'s mail program opens the draft; anything else is not followed', async () => {
  const one = { reach: { people: true, next: { phone: '', phone_label: '', can_email: true, about: [ABOUT[1]] } } };
  const p = await opened(one, { answers: { zjob_contact_email: ok({ mode: 'mailto', href: 'mailto:casey%40example.com?subject=x' }) } });
  let href = '';
  const make = p.doc.createElement;
  p.doc.createElement = (t) => { const e = make(t); Object.defineProperty(e, 'href', { set(v) { href = v; } }); e.click = () => { href = 'pressed ' + href; }; return e; };
  await p.click(p.$('[data-cust-email]'));
  assert.equal(href, 'pressed mailto:casey%40example.com?subject=x');
  assert.match(p.$('[data-cust-msg]').textContent, /goes when you send it/);
  assert.equal(p.$('.zprj-reach a'), null, 'no number, no Call');
  const q = await opened(one, { answers: { zjob_contact_email: ok({ mode: 'mailto', href: 'https://evil.example/' }) } });
  await q.click(q.$('[data-cust-email]'));
  assert.match(q.$('[data-cust-msg]').textContent, /could not be opened/);
});

test('the customer\'s row under People asks when it is pressed', async () => {
  const p = await opened({ people: people([INSTALL]), reach: { people: true, next: null } }, { answers: { zjob_customer_reach: ok({ phone: '555-0101', phone_label: '555-0101', can_email: false, about: [] }) } });
  assert.equal(p.$('.zprj-reach'), null);
  assert.match(p.$('[data-cust-row]').textContent, /CustomerCasey Exampleton/);
  assert.equal(p.to('zjob_customer_reach').length, 0);
  await p.click(p.$('[data-cust-ask]'));
  assert.equal(p.$('[data-cust-box] a').getAttribute('href'), 'tel:5550101');
  const q = await opened({ people: people([INSTALL]), reach: { people: true, next: null } }, { answers: { zjob_customer_reach: no('Ask the salesperson.') } });
  await q.click(q.$('[data-cust-ask]'));
  assert.deepEqual([q.$('[data-cust-msg]').textContent, q.$('[data-cust-ask]').disabled], ['Ask the salesperson.', false]);
  await q.click(q.$('[data-person-set]'));
  assert.deepEqual([q.$('[data-people-msg]').textContent !== '', q.$('[data-cust-msg]').textContent], [true, 'Ask the salesperson.'], 'what comes of confirming is not said in the customer\'s row');
  const r = await opened({ people: people([INSTALL]) });
  assert.equal(r.$('[data-cust-row]'), null, 'nobody else is shown a customer\'s row');
});

/* ---- notes on photos ---------------------------------------------------------------------------------------- */

const MEDIA = { linked: { items: [photo(5), photo(6)] }, record: { items: [] } };
const NOTE = { media_id: 6, text: 'Cut this side', name: 'Robin Example', step: 'Installer', mine: false, unshared: false, at: '2026-10-12 10:00:00', when: 'Mon, Oct 12', thumb_url: 'https://app.example.com/t/6' };

test('the notes are asked for once the Project is drawn, outline their photos, and open them', async () => {
  const p = await opened({ marks: { on: true } }, { more: { media: MEDIA }, answers: { zjob_photo_marks: ok({ notes: [NOTE], more: 2, photos: { 6: { marks_n: 1, notes_n: 1, can_mark: true } } }) } });
  assert.equal(p.to('zjob_photo_marks').length, 1);
  const sec = p.$('.zprj-pnotesec');
  assert.match(sec.textContent, /Notes on photos.*Cut this sideRobin Example . Installer . Mon, Oct 122 more not shown\./);
  assert.deepEqual(p.$$('.zjobp-shot').map((a) => a.getAttribute('data-drawn')), [null, '1/1']);
  await p.click(sec.querySelector('.zprj-pnote'));
  const [items, i] = p.viewed[0];
  assert.deepEqual([i, items[1].id, items[1].marks_n, items[1].notes_n, items[1].can_mark, items[1].mark_context], [1, 6, 1, 1, true, 'project:' + PID]);
  assert.equal(items[1].mark_query.zprj_g, 'g6', 'its drawings are asked for with the photo\'s own grant');
  assert.equal(items[0].can_mark, false);
});

test('a drawing saved in the viewer is read again; the same count told twice is not', async () => {
  const p = await opened({ marks: { on: true } }, { more: { media: MEDIA }, answers: { zjob_photo_marks: ok({ notes: [NOTE], more: 0, photos: { 6: { marks_n: 1, notes_n: 1, can_mark: true } } }) } });
  await p.click(p.$('.zprj-pnote'));
  const it = p.viewed[0][0][1];
  it.on_marks(1, 1, false);
  await p.settle();
  assert.equal(p.to('zjob_photo_marks').length, 1);
  it.on_marks(1, 1, true);
  await p.settle();
  assert.equal(p.to('zjob_photo_marks').length, 2, 'a note may read otherwise with the same count');
});

test('no notes, no section; and an answer for a Project that was left is dropped', async () => {
  const waits = [];
  const p = await opened({ marks: { on: true } }, { more: { media: MEDIA }, answers: { zjob_photo_marks: () => { const w = later(); waits.push(w); return w.p; } } });
  await p.click(p.$('.zprj-back'));
  await p.click(p.doc.querySelectorAll('.zprj-card')[1]);
  waits[0].say(ok({ notes: [NOTE], more: 0, photos: {} }));
  await p.settle();
  assert.equal(p.$('.zprj-pnotesec').hidden, true);
  waits[1].say(ok({ notes: [], more: 0, photos: [] }));
  await p.settle();
  assert.equal(p.$('.zprj-pnotesec').hidden, true);
  const q = await opened({ marks: { on: true } });
  assert.equal(q.$('.zprj-pnotesec'), null, 'a Project without photos is not asked about');
});
