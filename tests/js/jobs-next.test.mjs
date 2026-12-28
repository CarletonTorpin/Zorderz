/**
 * Whose move it is, on the page: an opened Project's next step and what a press opens, the follow-up line with Estimates'
 * three buttons, the Follow up filter of the list, and a Project opened by another app.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/jobs-dom.mjs';

const APP = 'zorderz-apps/apps/jobs/assets/js/';
const PID = '01J8ZQ4T7M0000000000000001';
const TWO = '01J8ZQ4T7M0000000000000002';
const ok = (data) => ({ success: true, data });
const s = (key, label, go = '', hint = '', appt = 0) => ({ key, label, go, hint, appt });
const line = (more = {}) => ({ stage: 'due', due: true, on_list: true, line: 'Opened, no answer in 8 days', back_on: '', ...more });
const TAP = { id: 7, expect: '0', nonce: 'tap-nonce', reach_nonce: 'reach-nonce' };
const REACH = { v: 1, actions: [{ kind: 'call', label: 'Call them' }], how: {}, outcomes: [], max_note: 1000 };

const detail = (id, next, more = {}) => ({
  project: { id, code: 'P-1', status: 'open', customer_name: 'Casey Exampleton', customer_address: '1 Sample Ln' }, install: { line: 'Unscheduled', status: 'unscheduled' },
  jobs: [], people: [], said: null, home: null, gate: null, orders: { orders: [], forms: [{ key: 'materials', label: 'Materials' }], kinds: {}, can_start: true, sold_needs: true }, next, ...more,
});
const row = (id, more = {}) => ({ id, code: 'P-1', status: 'open', customer: 'Casey Exampleton', install: {}, orders: {}, parts: [], ...more });

/** Estimates' own script, as far as this page asks it: its markup, and what it was wired with. */
const reachScript = (wired) => ({ html: (r) => (r.actions.length ? '<div class="rc" data-rc><button type="button" data-rc-kind="call">Call them</button><div data-rc-panel hidden></div></div>' : ''), wire: (el, ctx) => { wired.push({ el, ctx }); } });

async function hub({ next = null, answers = {}, globals = {}, open = true, more = {} } = {}) {
  const opened = [];
  const posted = [];
  const wired = [];
  const p = page({
    scripts: [APP + 'project-orders.js', APP + 'projects.js', APP + 'project-next.js'],
    answers: { zdz_jobs_projects_list: ok({ rows: [row(PID), row(TWO)], follow: null }), zdz_jobs_project_detail: (d) => ok(detail(d.project_id, typeof next === 'function' ? next() : next, more)), ...answers },
    globals: { zjobProjects: { ajaxurl: '/ajax', nonce: 'n1' }, openApp: (app, o) => opened.push([app, o]), ZESTReach: reachScript(wired), ZDZ: { ui: { ajax: async (a, d, o) => { posted.push([a, { ...d }, o]); return {}; } } }, ...globals },
  });
  p.doc.body.innerHTML = '<div class="zprj" id="zjob-projects"><div class="zprj-bar"><button class="zprj-tab is-active" data-view="mine">Mine</button><button class="zprj-tab" data-view="all">All</button><button class="zprj-tab zprj-follow-only" aria-pressed="false" hidden></button><input class="zprj-search"></div><div class="zprj-list"></div><div class="zprj-detail" hidden></div><div class="zprj-desk" hidden></div></div>';
  await p.tell('zdz_widgets_rendered');
  Object.assign(p, { opened, posted, wired });
  if (open) { await p.click(p.doc.querySelector('.zprj-card')); }
  p.det = p.doc.querySelector('.zprj-detail');
  p.next = () => p.det.querySelector('.zprj-slot[data-slot="next"]');
  p.reads = () => p.to('zdz_jobs_project_detail').length;
  return p;
}

test('the next step: a button where a press opens something, words where somebody else has the move', async () => {
  const p = await hub({ next: { main: s('send', 'Send the estimate', 'estimate', 'in Estimates'), more: [s('jobs', 'Open Jobs', 'jobs'), s('visit', 'Site visit booked', '', 'Fri Nov 27, 2 to 4 PM', 5), s('book', 'Book install', 'book')], follow: null, estimate: 7 } });
  assert.equal(p.next().querySelector('h4').textContent, 'Next step');
  const main = p.next().querySelector('.is-main');
  assert.deepEqual([main.tagName, main.textContent], ['BUTTON', 'Send the estimatein Estimates']);
  await p.click(main);
  await p.click(p.next().querySelector('[data-next-go="jobs"]'));
  assert.deepEqual(p.opened.map(([app, o]) => [app, { ...o }]), [['estimate-creator', { estimate_id: 7 }], ['jobs', { project_id: PID }]], 'that estimate, and that Project\'s jobs');
  const said = p.next().querySelector('.is-said');
  assert.deepEqual([said.tagName, said.textContent], ['DIV', 'Site visit bookedFri Nov 27, 2 to 4 PM']);
  const sched = p.next().querySelectorAll('[data-zdz-schedule]').map((b) => [b.textContent, b.getAttribute('data-ns'), b.getAttribute('data-ref'), b.getAttribute('data-appt')]);
  assert.deepEqual(sched, [['Move', 'project', PID, '5'], ['Book install', 'project', PID, null]], 'the Schedule\'s own buttons, with the Project\'s whole text id');
});

test('nothing to say, nothing drawn; and what the server sends is text', async () => {
  const p = await hub({ next: null });
  assert.equal(p.next().innerHTML, '');
  const q = await hub({ next: { main: s('book', '<img src=x>', 'book', '"><b>'), more: [], follow: { line: line({ line: '<i>x</i>' }), reach: null } } });
  assert.equal(q.next().querySelectorAll('img').length + q.next().querySelectorAll('b').length + q.next().querySelectorAll('i').length, 0);
});

test('the orders are further down the same page: a press goes there, with the keyboard', async () => {
  const p = await hub({ next: { main: s('orders', 'Order the materials', 'orders', 'no material order yet'), more: [], follow: null } });
  await p.click(p.next().querySelector('.is-main'));
  assert.equal(p.doc.activeElement.closest('.zprj-orders') !== null, true);
  assert.deepEqual(p.opened, []);
});

test('the follow-up: Estimates\' line and its buttons, posting to Estimates with the nonces it gave', async () => {
  const p = await hub({ next: { main: s('accept', 'Waiting for the customer to accept'), more: [], follow: { line: { ...line(), tap: TAP }, reach: REACH } } });
  assert.equal(p.next().querySelector('.zprj-follow').textContent, 'Opened, no answer in 8 days');
  assert.equal(p.next().querySelector('.zprj-follow').classList.contains('is-due'), true);
  const { el, ctx } = p.wired[0];
  assert.equal(el.classList.contains('zprj-followbox'), true);
  assert.deepEqual([{ ...ctx.tap }, ctx.meta.actions[0].kind, ctx.name], [{ id: 7, expect: '0' }, 'call', 'this project\'s estimate']);
  await ctx.post('zest_fu_tap', { id: 7, kind: 'call' });
  await ctx.post('zest_reach_open', { id: 7, kind: 'email' });
  assert.deepEqual(p.posted.map(([a, d]) => [a, d.id, d.kind, d.nonce]), [['zest_fu_tap', 7, 'call', 'tap-nonce'], ['zest_reach_open', 7, 'email', 'reach-nonce']]);
  const n = p.reads();
  ctx.done({});
  await p.settle();
  assert.equal(p.reads(), n + 1, 'recorded: the Project is read again');
  assert.equal(p.det.textContent.includes('Loading'), false, 'and nothing blinks');
});

test('with nothing to do the page says so, and keeps its links', async () => {
  let p = await hub({ next: { main: null, more: [s('jobs', 'Open Jobs', 'jobs')], follow: null } });
  assert.equal(p.next().textContent, 'Next stepNothing is waiting for you here.Open Jobs');
  p = await hub({ next: { main: null, more: [], follow: { line: line(), reach: null } } });
  assert.equal(p.next().textContent, 'Next stepOpened, no answer in 8 days', 'a quote to follow up is something to do');
  p = await hub({ next: null });
  assert.equal(p.next().innerHTML, '');
});

test('the line alone where there is no tap, no script or no kit to post with', async () => {
  const f = { line: { ...line(), tap: TAP }, reach: REACH };
  const main = s('accept', 'Waiting');
  for (const o of [{ next: { main, more: [], follow: { line: line(), reach: null } } }, { next: { main, more: [], follow: f }, globals: { ZESTReach: undefined } }]) {
    const p = await hub(o);
    assert.equal(p.next().querySelector('.zprj-follow').textContent, 'Opened, no answer in 8 days');
    assert.deepEqual([p.next().querySelector('[data-rc]'), p.wired.length], [null, 0]);
  }
  const p = await hub({ next: { main, more: [], follow: f }, globals: { ZDZ: undefined } });
  await assert.rejects(p.wired[0].ctx.post('zest_fu_tap', {}), /Reload the app/);
});

test('a visit booked, moved or cancelled is read at once; never over a follow-up being written', async () => {
  let main = s('book', 'Book install', 'book');
  const p = await hub({ next: () => ({ main, more: [], follow: { line: { ...line(), tap: TAP }, reach: REACH } }) });
  main = s('visit', 'Install booked', '', 'Fri Nov 27', 5);
  await p.tell('zsch_booked', { appointment: { id: 5, project_id: PID }, origin: { ns: 'project', ref_id: PID } });
  assert.match(p.next().textContent, /Install bookedFri Nov 27Move/);
  let n = p.reads();
  await p.tell('zsch_booked', { appointment: { id: 6, project_id: TWO }, origin: { ns: 'project', ref_id: TWO } });
  assert.equal(p.reads(), n, 'another Project\'s visit changes nothing here');
  p.next().querySelector('[data-rc-panel]').hidden = false;
  await p.tell('zsch_booking_cancelled', { id: 5, origin: { ns: 'project', ref_id: PID } });
  assert.equal(p.reads(), n, 'somebody is writing to the customer');
  p.next().querySelector('[data-rc-panel]').hidden = true;
  await p.tell('zsch_booking_cancelled', { id: 5, origin: { ns: 'project', ref_id: PID } });
  assert.equal(p.reads(), n + 1);
});

test('another app opens a Project, though the hub is on the page already', async () => {
  const p = await hub({ next: { main: s('book', 'Book install', 'book'), more: [], follow: null }, open: false });
  assert.equal(p.det.hidden, true);
  await p.tell('zdz_app_launch', { appId: 'projects', options: { project_id: TWO, at: 'next' } });
  assert.equal(p.to('zdz_jobs_project_detail').at(-1).project_id, TWO);
  assert.equal(p.det.hidden, false);
  assert.equal(p.doc.activeElement === p.next().querySelector('h4'), true, 'at its next step, with the keyboard there');
  p.w.zjobOpenProject = { id: PID, at: 'orders' };
  await p.tell('zdz_app_launch', { appId: 'projects', options: {} });
  assert.equal(p.to('zdz_jobs_project_detail').at(-1).project_id, PID, 'or as the page was told before the launch');
  assert.equal(p.w.zjobOpenProject, null, 'once');
  const n = p.reads();
  await p.tell('zdz_app_launch', { appId: 'projects', options: {} });
  await p.tell('zdz_app_launch', { appId: 'leads', options: { project_id: TWO } });
  assert.equal(p.reads(), n, 'the tile alone leaves it as it was, and another app\'s launch is not ours');
});

test('a link and a launch for the same Project are one opening', async () => {
  const p = page({ scripts: [APP + 'project-orders.js', APP + 'projects.js', APP + 'project-next.js'], answers: { zdz_jobs_projects_list: ok({ rows: [] }), zdz_jobs_project_detail: (d) => ok(detail(d.project_id, { main: s('book', 'Book install', 'book'), more: [], follow: null })) }, globals: { zjobProjects: { ajaxurl: '/ajax', nonce: 'n1' }, location: { search: '?zprj=' + PID } } });
  p.doc.body.innerHTML = '<div id="zjob-projects"><div class="zprj-bar"><input class="zprj-search"></div><div class="zprj-list"></div><div class="zprj-detail" hidden></div><div class="zprj-desk" hidden></div></div>';
  p.doc.dispatchEvent({ type: 'zdz_widgets_rendered' });
  p.doc.dispatchEvent({ type: 'zdz_app_launch', detail: { appId: 'projects', options: { project_id: PID, at: 'next' } } });
  await p.settle();
  assert.equal(p.to('zdz_jobs_project_detail').length, 1);
  assert.equal(p.doc.activeElement.textContent, 'Next step');
});

test('the list says where a quote stands, and Follow up asks the server for only those', async () => {
  const p = await hub({ open: false, answers: { zdz_jobs_projects_list: (d) => ok(/-due$/.test(d.view) ? { rows: [row(PID, { follow: line() })], follow: { on: true, n: 1 } } : { rows: [row(PID, { follow: line() }), row(TWO, { follow: line({ due: false, line: 'Sent yesterday' }) })], follow: { on: false, n: 1 } }) } });
  const cards = () => p.doc.querySelectorAll('.zprj-card').map((c) => c.querySelector('.zprj-follow').textContent);
  const b = p.doc.querySelector('.zprj-follow-only');
  assert.deepEqual([b.hidden, b.textContent, b.getAttribute('aria-pressed'), cards()], [false, 'Follow up \u00b7 1', 'false', ['Opened, no answer in 8 days', 'Sent yesterday']]);
  await p.click(b);
  assert.deepEqual([b.getAttribute('aria-pressed'), b.classList.contains('is-active'), cards()], ['true', true, ['Opened, no answer in 8 days']]);
  await p.click(p.doc.querySelector('.zprj-tab[data-view="all"]'));
  assert.deepEqual([p.to('zdz_jobs_projects_list').at(-1).view, b.classList.contains('is-active')], ['all-due', true], 'it stays on when the list changes');
  await p.click(b);
  assert.deepEqual([cards().length, p.to('zdz_jobs_projects_list').at(-1).view], [2, 'all']);
  for (const sent of p.to('zdz_jobs_projects_list')) {
    assert.deepEqual(Object.keys(sent).sort(), ['action', 'nonce', 'view'], 'the list asks with one field: an account in Privacy View is refused any other');
  }
});

test('no Follow up button where Estimates says nothing; and none left is said', async () => {
  const p = await hub({ open: false });
  assert.equal(p.doc.querySelector('.zprj-follow-only').hidden, true);
  const q = await hub({ open: false, answers: { zdz_jobs_projects_list: (d) => ok({ rows: /-due$/.test(d.view) ? [] : [row(PID)], follow: { on: /-due$/.test(d.view), n: 0 } }) } });
  await q.click(q.doc.querySelector('.zprj-follow-only'));
  assert.equal(q.doc.querySelector('.zprj-list').textContent, 'No estimate here has to be followed up now.');
});

test('an older list that answers late is not drawn over a newer one', async () => {
  let wait = null;
  const p = await hub({ open: false });
  p.w.fetch = async (url, o) => {
    const d = Object.fromEntries(o.body.entries());
    if (d.view === 'mine') { await new Promise((r) => { wait = r; }); }
    return { json: async () => ok({ rows: [row(d.view === 'all' ? TWO : PID)], follow: null }) };
  };
  p.doc.dispatchEvent({ type: 'visibilitychange' });
  await p.click(p.doc.querySelector('.zprj-tab[data-view="all"]'));
  wait();
  await p.settle();
  assert.deepEqual(p.doc.querySelectorAll('.zprj-card').map((c) => c.getAttribute('data-id')), [TWO]);
});
