/**
 * The Jobs list as a person meets it: what it opens on, one Project's jobs, whose jobs they are, work that is off, and the
 * codes to get in on a job's card, on the opened job and on the opened Project.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/jobs-dom.mjs';

const APP = 'zorderz-apps/apps/jobs/assets/js/';
const SHOW = 'zorderz/assets/js/zdz-sealed-show.js';
const PID = '01J8ZQ4T7M0000000000000001';
const ok = (data) => ({ success: true, data });
const job = (id, more = {}) => ({ id, status: 'open', component: 'service', customer_name: 'Casey Exampleton', assignee_name: 'Sam Example', creator_name: 'Alex Example', photos_open: true, ...more });
const code = (id, more = {}) => ({ id, kind: 'gate', label: '[gate code sealed]', added: '2026-10-14', may_open: true, ...more });
const waiting = (n) => ok({ present: Array.from({ length: n }, (_, i) => ({ key: 'job:' + i, step: 'install', label: 'Finish the work ' + i, project: {} })), later: [{ key: 'x', step: 'walk', label: 'Later', project: {}, upcoming: true }], past: [] });
const kit = (opens) => ({ ui: { rest: async (path, o) => { opens.push([path, o.method]); return { code: '4821' }; } } });

const BODY = (chips) => '<div id="zjob-widget" data-can-handoff="0"><div class="zjob-w-panel is-active" data-panel="list"><div class="zjob-w-filters">' +
  chips.map((b, i) => '<button class="zjob-chip' + (i ? '' : ' is-active') + '" data-bucket="' + b + '">' + b + '</button>').join('') + '</div>' +
  '<div id="zjob-focus" class="zjob-focus" hidden><span class="zjob-focus-txt"></span><button data-act="all-jobs">Show all jobs</button></div><p id="zjob-scope" hidden></p><div id="zjob-list"></div></div></div>';

async function jobs({ next = waiting(0), list = {}, chips = ['next', 'present', 'future', 'past'], globals = {}, start = true, answers = {} } = {}) {
  const p = page({
    scripts: [SHOW, APP + 'my-next.js', APP + 'photos.js', APP + 'widget.js'],
    answers: { zjob_my_next: next, zjob_list: typeof list === 'function' ? list : () => ok({ jobs: [job(12)], scope: 'You and your crew', ...list }), ...answers },
    globals: { zjobWidget: { ajaxurl: '/ajax', nonce: 'n1' }, zjobPhotos: { ajaxurl: '/ajax', nonce: 'n1' }, ...globals },
  });
  if (start) { p.doc.body.innerHTML = BODY(chips); await p.tell('zdz_widgets_rendered'); }
  p.list = () => p.doc.getElementById('zjob-list');
  p.chip = (b) => p.doc.querySelector('.zjob-chip[data-bucket="' + b + '"]');
  p.on = () => p.doc.querySelectorAll('.zjob-chip').filter((c) => c.classList.contains('is-active')).map((c) => c.getAttribute('data-bucket')).join();
  return p;
}

test('it opens on My next with how many steps wait, and on Present when none does', async () => {
  const p = await jobs({ next: waiting(2), list: { pending_close_count: 3 } });
  assert.equal(p.on(), 'next');
  assert.equal(p.chip('next').querySelector('.zjob-chip-count').textContent, '2', 'what is only coming is not counted');
  assert.equal(p.chip('present').querySelector('.zjob-chip-count').textContent, '3');
  assert.match(p.list().textContent, /Finish the work 0/);

  const q = await jobs();
  assert.equal(q.on(), 'present');
  assert.equal(q.chip('next').querySelector('.zjob-chip-count'), null);
  assert.match(q.list().textContent, /Casey Exampleton/);
  assert.equal(q.to('zjob_list').length, 1, 'Present is asked for once');
  await q.click(q.chip('next'));
  assert.equal(q.on(), 'next', 'whoever presses My next stays there, empty or not');
  assert.match(q.list().textContent, /Nothing is waiting on you right now/);

  const failed = await jobs({ next: { success: false, data: {} } });
  assert.equal(failed.on(), 'present', 'no answer is no reason to show nothing');
});

test('where there is only My next it stays there, and asks for no list of jobs', async () => {
  const p = await jobs({ chips: ['next'] });
  assert.match(p.list().textContent, /Nothing is waiting on you right now/);
  await p.tell('zdz_app_launch', { appId: 'jobs', options: { project_id: PID } });
  assert.equal(p.to('zjob_list').length, 0);
});

test('whose jobs these are is said over a list, and not over somebody\'s own steps', async () => {
  const p = await jobs({ next: waiting(1) });
  const line = p.doc.getElementById('zjob-scope');
  assert.equal(line.hidden, true);
  await p.click(p.chip('future'));
  assert.deepEqual([line.hidden, line.textContent], [false, 'You and your crew']);
  await p.click(p.chip('next'));
  assert.equal(line.hidden, true);
});

test('cancelled jobs stand under a heading of their own, after the finished ones', async () => {
  const p = await jobs({ list: { jobs: [job(1, { status: 'cancelled' }), job(2, { status: 'done' }), job(3, { status: 'done' })] } });
  assert.deepEqual(p.list().querySelectorAll('.zjob-group-head').map((h) => h.textContent), ['Completed2', 'Cancelled1']);
});

test('one Project\'s jobs: asked for by its whole id, said, kept through a refresh, and all jobs a press away', async () => {
  const p = await jobs({ next: waiting(1), list: (d) => (d.project_id ? ok({ jobs: [job(7, { status: 'done' })], project: { id: PID, code: 'P-1', name: 'Casey <b>Exampleton</b>' }, scope: 'All jobs' }) : ok({ jobs: [job(12), job(13)], scope: 'All jobs' })) });
  await p.tell('zdz_app_launch', { appId: 'estimate-creator', options: { project_id: PID } });
  await p.tell('zdz_app_launch', { appId: 'jobs', options: {} });
  assert.equal(p.to('zjob_list').some((d) => d.project_id), false, 'another app\'s launch, or one that names no Project, changes nothing');
  await p.tell('zdz_app_launch', { appId: 'jobs', options: { project_id: PID } });
  const last = () => { const all = p.to('zjob_list'); return all[all.length - 1]; };
  assert.deepEqual([last().project_id, last().bucket], [PID, undefined]);
  const box = p.doc.getElementById('zjob-focus');
  assert.deepEqual([box.hidden, box.querySelector('.zjob-focus-txt').textContent, p.doc.querySelector('.zjob-w-filters').hidden, p.doc.getElementById('zjob-scope').hidden],
    [false, 'Showing the jobs of P-1 · Casey <b>Exampleton</b>', true, true]);
  assert.equal(p.list().querySelectorAll('.zjob-card').length, 1);
  p.doc.dispatchEvent({ type: 'visibilitychange' });
  await p.settle();
  assert.equal(last().project_id, PID);
  await p.click(box.querySelector('[data-act="all-jobs"]'));
  assert.deepEqual([last().project_id, last().bucket, box.hidden, p.doc.querySelector('.zjob-w-filters').hidden, p.on()], [undefined, 'present', true, false, 'present']);
  assert.equal(p.list().querySelectorAll('.zjob-card').length, 2);
});

test('a Project asked for before the widget is there is shown when it starts, in one request', async () => {
  const p = await jobs({ start: false, list: (d) => ok({ jobs: [], project: null, asked: d.project_id }) });
  await p.tell('zdz_app_launch', { appId: 'jobs', options: { project_id: PID } });
  p.doc.body.innerHTML = BODY(['next', 'present']);
  await p.tell('zdz_widgets_rendered');
  assert.deepEqual(p.to('zjob_list').map((d) => d.project_id), [PID]);
  assert.equal(p.to('zjob_my_next').length, 0);
  assert.match(p.list().textContent, /No jobs of this project that you can open/);
  assert.match(p.doc.getElementById('zjob-focus').textContent, /Showing the jobs of one project/);
});

test('an answer that comes late is not drawn over the list asked for since', async () => {
  let let1;
  const slow = new Promise((r) => { let1 = r; });
  const p = await jobs({ next: waiting(1), list: (d) => (d.bucket === 'past' ? slow : ok({ jobs: [job(5, { customer_name: 'Riley Sample' })] })) });
  await p.click(p.chip('past'));
  await p.click(p.chip('future'));
  let1(ok({ jobs: [job(6, { customer_name: 'Devin Late' })] }));
  await p.settle();
  assert.match(p.list().textContent, /Riley Sample/);
  assert.doesNotMatch(p.list().textContent, /Devin Late/);
});

test('a job\'s card shows a code to whoever may open it now, and a refresh does not take it away meanwhile', async () => {
  const opens = [];
  const p = await jobs({
    list: { jobs: [job(1, { access_notes: '[gate code sealed], dog in the yard', sealed: [code(41), code(42, { kind: 'lockbox' }), code(43, { may_open: false })] }), job(2, { sealed: [code(44)] }), job(3, { access_notes: 'Ring twice', sealed: [] })] },
    globals: { ZDZ: kit(opens) },
  });
  const cards = p.list().querySelectorAll('.zjob-card');
  assert.equal(p.list().querySelectorAll('[data-zdz-sealed]').length, 3);
  const first = cards.find((c) => c.getAttribute('data-id') === '1');
  assert.deepEqual(first.querySelectorAll('[data-zdz-sealed]').map((b) => b.textContent), ['Show gate code', 'Show lockbox code'], 'none for the one they may not open');
  assert.match(cards.find((c) => c.getAttribute('data-id') === '2').textContent, /A code for this job is kept sealed\./, 'written in the job\'s notes');
  assert.match(cards.find((c) => c.getAttribute('data-id') === '3').textContent, /Ring twice/);
  await p.click(first.querySelector('[data-zdz-sealed="41"]'));
  assert.deepEqual(opens, [['zorderz/v1/sealed/41/open', 'POST']], 'the platform\'s own door opens it');
  assert.equal(first.querySelector('.zdz-sealed-code').textContent, '4821');
  const pressed = first.querySelector('[data-zdz-sealed="41"]');
  assert.deepEqual([!!pressed.hidden, pressed.disabled], [false, true], 'beside another code it keeps saying which one this is');
  await p.click(cards.find((c) => c.getAttribute('data-id') === '2').querySelector('[data-zdz-sealed]'));
  assert.equal(p.list().querySelector('[data-zdz-sealed="44"]').hidden, true, 'the only one makes room for the code');
  const n = p.to('zjob_list').length;
  p.doc.dispatchEvent({ type: 'visibilitychange' });
  await p.settle();
  assert.equal(p.to('zjob_list').length, n, 'not while it is being read');
});

test('the opened job says how to get in, above its photos', async () => {
  let access = { notes: '[gate code sealed] <i>', sealed: [code(41)] };
  const p = await jobs({ answers: { zjob_job_photos: () => ok({ id: 12, media: [], media_reason: '', access }) } });
  await p.click(p.list().querySelector('[data-ph="job"]'));
  const box = () => p.doc.querySelector('.zjobp-dialog .zjobp-access');
  assert.match(box().textContent, /\[gate code sealed\] <i>/);
  assert.equal(box().querySelector('[data-zdz-sealed]').getAttribute('data-zdz-sealed'), '41');
  access = { notes: '', sealed: [] };
  await p.click(p.doc.querySelector('[data-ph="close"]'));
  await p.click(p.list().querySelector('[data-ph="job"]'));
  assert.equal(box(), null);
});

test('the viewer\'s words come in the site\'s language, and what it is given is text', () => {
  const p = page({ scripts: [SHOW], globals: { zdzSealedText: { gate: 'Code <portail>', added: 'le %s' } } });
  const html = p.w.ZDZSealed.buttons([code(41, { added: '"><b>' }), code(5, { kind: 'odd' }), code(0)]);
  assert.equal((html.match(/<button/g) || []).length, 2);
  assert.match(html, /Code &lt;portail&gt;/);
  assert.match(html, /\(le &quot;&gt;&lt;b&gt;\)/);
  assert.equal(p.w.ZDZSealed.buttons([code(1, { may_open: false })]), '');
  assert.equal(p.w.ZDZSealed.buttons(undefined), '');
});

test('an opened Project: a button for each code by what it belongs to, and no new drawing while one is read', async () => {
  const opens = [];
  const groups = [{ of: '', sealed: [code(50)] }, { of: 'Service', sealed: [code(41), code(42, { kind: 'alarm' })] }, { of: 'Estimate', sealed: [code(9, { may_open: false })] }];
  const hub = async (more = {}) => {
    const p = page({
      scripts: [SHOW, APP + 'photos.js', APP + 'project-next.js', APP + 'part-codes.js', APP + 'projects.js'],
      answers: {
        zdz_jobs_projects_list: ok({ rows: [{ id: PID, customer: 'Casey Exampleton', status: 'open', install: {}, orders: {} }] }),
        zdz_jobs_project_detail: ok({ project: { id: PID, code: 'P-1', status: 'open' }, install: {}, jobs: [], people: [], parts: { codes: { groups } } }),
      },
      globals: { zjobProjects: { ajaxurl: '/ajax', nonce: 'n1', ...more }, zjobPhotos: {}, ZDZ: kit(opens) },
    });
    p.doc.body.innerHTML = '<div class="zprj" id="zjob-projects"><div class="zprj-bar"><button class="zprj-tab is-active" data-view="mine">Mine</button><input class="zprj-search"></div><div class="zprj-list"></div><div class="zprj-detail" hidden></div><div class="zprj-desk" hidden></div></div>';
    await p.tell('zdz_widgets_rendered');
    await p.click(p.doc.querySelector('.zprj-card'));
    return p;
  };
  const p = await hub();
  const box = p.doc.querySelector('.zprj-codes');
  assert.deepEqual(box.querySelectorAll('.zprj-code-row').map((r) => r.textContent), ['This projectShow gate code', 'ServiceShow gate codeShow alarm code']);
  await p.click(box.querySelector('[data-zdz-sealed="42"]'));
  assert.deepEqual(opens, [['zorderz/v1/sealed/42/open', 'POST']]);
  const n = p.to('zdz_jobs_project_detail').length;
  p.doc.dispatchEvent({ type: 'visibilitychange' });
  await p.settle();
  assert.equal(p.to('zdz_jobs_project_detail').length, n);
  await p.pass(31000);
  assert.equal(p.doc.querySelector('.zprj-codes .is-open'), null, 'hidden again after half a minute');
  assert.equal(box.querySelector('[data-zdz-sealed="42"]').disabled, false, 'and can be pressed again');
  p.doc.dispatchEvent({ type: 'visibilitychange' });
  await p.settle();
  assert.equal(p.to('zdz_jobs_project_detail').length, n + 1);
  assert.equal((await hub({ readOnly: true })).doc.querySelector('.zprj-codes'), null);
});
