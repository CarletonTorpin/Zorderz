/**
 * The two Jobs screens around the photos: an opened Project's places and its quiet second reading, and a job's card.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { page } from './support/jobs-dom.mjs';

const APP = 'zorderz-apps/apps/jobs/assets/js/';
const PID = '01J8ZQ4T7M0000000000000001';
const ok = (data) => ({ success: true, data });
const POINT = { lat: 40.1, lng: -100.2 };
const maps = (calls) => (a, o) => { calls.push([a, o]); return 'https://maps.example.com/?to=' + encodeURIComponent(o.point ? o.point.lat + ',' + o.point.lng : a); };
const camera = { zdzData: { apps: [{ id: 'zdz-camera' }] }, Bridge: { loadApp() {} }, zjobPhotos: { ajaxurl: '/ajax', nonce: 'n1' } };

const detail = (more = {}) => ({
  project: { id: PID, code: 'P-1', status: 'open', customer_name: 'Casey Exampleton', customer_address: '1 Sample Ln, Springfield', map: POINT },
  install: { line: 'Unscheduled', status: 'unscheduled' }, people: [], orders: null, gate: null, home: null, said: null,
  jobs: [{ id: 12, kind: 'Service', status: 'open', assignee: 'Sam Example', scheduled: true }, { id: 13, kind: 'Repair', status: 'open', assignee: 'Robin Example', scheduled: true }],
  media: { linked: { items: [], can_link: true }, record: { items: [] }, near: { located: true, items: [], reason: 'No photos at this address to show you.' }, named: [], docs: [], camera_jobs: [{ id: 12, label: 'Service' }] },
  ...more,
});

async function projects(answers, globals = {}) {
  const p = page({
    scripts: [APP + 'photos.js', APP + 'project-orders.js', APP + 'projects.js'],
    answers: { zdz_jobs_projects_list: ok({ rows: [{ id: PID, customer: 'Casey Exampleton', status: 'open', install: {}, orders: {} }] }), zdz_jobs_project_detail: () => ok(detail()), ...answers },
    globals: { zjobProjects: { ajaxurl: '/ajax', nonce: 'n1' }, ...camera, ...globals },
  });
  p.doc.body.innerHTML = '<div class="zprj" id="zjob-projects"><div class="zprj-bar"><button class="zprj-tab is-active" data-view="mine">Mine</button><input class="zprj-search"></div><div class="zprj-list"></div><div class="zprj-detail" hidden></div><div class="zprj-desk" hidden></div></div>';
  await p.tell('zdz_widgets_rendered');
  await p.click(p.doc.querySelector('.zprj-card'));
  p.det = p.doc.querySelector('.zprj-detail');
  return p;
}

test('an opened Project has its places, in order, and says so when it is drawn', async () => {
  const drawn = [];
  const notes = { slot: (k, id) => '<section class="znote" data-kind="' + k + '" data-key="' + id + '"></section>', mount: (el) => { notes.mounted = el; } };
  const calls = [];
  const p = await projects({}, { ZDZNotes: notes, zdzMapsUrl: maps(calls) });
  p.doc.addEventListener('zjob_project_drawn', (e) => drawn.push(e.detail));
  assert.deepEqual(p.det.querySelectorAll('.zprj-slot').map((x) => x.getAttribute('data-slot')), ['ask', 'next', 'notes', 'photos']);
  assert.equal(p.det.querySelector('.znote').getAttribute('data-key'), PID, 'a note is kept with the Project\'s whole text id');
  assert.equal(notes.mounted.getAttribute('data-slot'), 'notes');
  assert.equal(calls[0][1].point, POINT);
  assert.equal(p.det.querySelector('.zprj-map').getAttribute('href'), 'https://maps.example.com/?to=40.1%2C-100.2');
  assert.match(p.det.querySelector('[data-slot="photos"]').textContent, /No photos at this address to show you\./);
  assert.deepEqual(p.det.querySelectorAll('.zprj-sec [data-ph="shoot"]').map((x) => x.getAttribute('data-job')), ['12'], 'the camera beside the one job they may photograph');
  p.doc.dispatchEvent({ type: 'visibilitychange' });
  await p.settle();
  assert.equal(drawn[0].projectId, PID);
});

test('a name with accents is found by its plain letters, and the other way round', async () => {
  const row = (id, customer) => ({ id, customer, status: 'open', install: {}, orders: {} });
  const p = await projects({ zdz_jobs_projects_list: ok({ rows: [row(PID, 'Zoë Exámple'), row(PID.replace(/1$/, '2'), 'Sam Sample')] }) });
  const box = p.doc.querySelector('.zprj-search');
  for (const [q, n] of [['zoe example', 1], ['ZOË', 1], ['sámple', 1], ['ample', 2], ['robin', 0]]) {
    box.value = q;
    box.dispatchEvent({ type: 'input' });
    assert.equal(p.doc.querySelectorAll('.zprj-card').length, n, q);
  }
});

test('read again quietly: nothing blinks, and nothing is drawn over what someone is doing', async () => {
  let name = 'Casey Exampleton';
  const p = await projects({ zdz_jobs_project_detail: () => ok(detail({ project: { ...detail().project, customer_name: name } })) });
  name = 'Changed';
  p.doc.dispatchEvent({ type: 'visibilitychange' });
  assert.equal(p.det.textContent.includes('Loading'), false);
  await p.settle();
  assert.match(p.det.textContent, /Changed/);
  p.w.ZJOBPhotos.openJob(12, {});
  const n = p.to('zdz_jobs_project_detail').length;
  p.doc.dispatchEvent({ type: 'visibilitychange' });
  await p.settle();
  assert.equal(p.to('zdz_jobs_project_detail').length, n, 'not while a sheet is open');
});

test('Privacy View: a plain address and no buttons; an older reply without photos still opens', async () => {
  const p = await projects({}, { zjobProjects: { ajaxurl: '/ajax', nonce: 'n1', readOnly: true }, zdzMapsUrl: maps([]) });
  assert.equal(p.det.querySelector('.zprj-map'), null);
  assert.equal(p.det.querySelectorAll('[data-ph]').length, 0);
  const q = await projects({ zdz_jobs_project_detail: () => ok(detail({ media: undefined })) });
  assert.match(q.det.textContent, /Casey Exampleton/);
  assert.equal(q.det.querySelector('[data-slot="photos"]').textContent, '');
});

test('a job\'s card: its photos, a route that ends at the house, and a fresh count when they change', async () => {
  const calls = [];
  let photos = 1;
  const row = () => ({ id: 12, status: 'open', component: 'service', customer_name: 'Casey Exampleton', customer_address: '1 Sample Ln, Springfield', assignee_name: 'Sam Example', creator_name: 'Alex Example', photos, photos_ask: 0, photos_open: true, can_photo: true, map: POINT });
  const p = page({ scripts: [APP + 'photos.js', APP + 'widget.js'], answers: { zjob_list: () => ok({ jobs: [row()] }) }, globals: { zjobWidget: { ajaxurl: '/ajax', nonce: 'n1' }, zdzMapsUrl: maps(calls), ...camera } });
  p.doc.body.innerHTML = '<div id="zjob-widget" data-can-handoff="0"><div id="zjob-list"></div></div>';
  await p.tell('zdz_widgets_rendered');
  const list = p.doc.getElementById('zjob-list');
  assert.equal(list.querySelector('[data-tap="map"]').getAttribute('href'), 'https://maps.example.com/?to=40.1%2C-100.2');
  assert.match(list.textContent, /Take photos.*Photos \(1\)/);
  photos = 2;
  await p.tell('zjob_job_photos', { id: 12 });
  assert.match(list.textContent, /Photos \(2\)/);
});

test('finished work is neither due soon nor running late', async () => {
  const soon = '2026-10-14 14:00:00';   // two hours on, by the page's clock
  const card = async (status) => {
    const row = { id: 12, status, component: 'service', customer_name: 'Casey Exampleton', customer_address: '', assignee_name: 'Sam Example', creator_name: 'Alex Example', scheduled_appt_id: 5, scheduled_start_utc: soon, scheduled_tz: 'UTC', eta_status: 'running_late', eta_at: soon, photos: 0 };
    const p = page({ scripts: [APP + 'photos.js', APP + 'widget.js'], answers: { zjob_list: () => ok({ jobs: [row] }) }, globals: { zjobWidget: { ajaxurl: '/ajax', nonce: 'n1' }, zdzMapsUrl: maps([]), ...camera } });
    p.doc.body.innerHTML = '<div id="zjob-widget" data-can-handoff="0"><div id="zjob-list"></div></div>';
    await p.tell('zdz_widgets_rendered');
    const list = p.doc.getElementById('zjob-list');
    return [/Due soon/.test(list.textContent), !!list.querySelector('.zjob-eta-chip')];
  };
  assert.deepEqual(await card('in_progress'), [true, true]);
  assert.deepEqual(await card('pending_close'), [false, false]);
});

test('"on the way" says the hour of the place of work, not the phone\'s', async () => {
  const row = { id: 12, status: 'in_progress', component: 'service', customer_name: 'Casey Exampleton', customer_address: '', assignee_name: 'Sam Example', creator_name: 'Alex Example', scheduled_appt_id: 5, scheduled_start_utc: '2026-10-14 14:00:00', scheduled_tz: 'Asia/Tokyo', eta_status: 'on_my_way', eta_at: '2026-10-14 01:05:00', photos: 0 };
  const chip = async (more, cfg = {}) => {
    const p = page({ scripts: [APP + 'photos.js', APP + 'widget.js'], answers: { zjob_list: () => ok({ jobs: [{ ...row, ...more }] }) }, globals: { zjobWidget: { ajaxurl: '/ajax', nonce: 'n1', ...cfg }, zdzMapsUrl: maps([]), ...camera } });
    p.doc.body.innerHTML = '<div id="zjob-widget" data-can-handoff="0"><div id="zjob-list"></div></div>';
    await p.tell('zdz_widgets_rendered');
    return p.doc.getElementById('zjob-list').querySelector('.zjob-eta-when').textContent;
  };
  assert.match(await chip({}), /10:05/);
  assert.match(await chip({ scheduled_tz: '' }, { tz: 'Asia/Kolkata' }), /6:35/);
  assert.match(await chip({ scheduled_tz: 'No/Such' }), /\d:05/, 'a zone this browser does not know: its own clock');
});

test('work may be finished without a photo only where the business says so, and then says so itself', async () => {
  const mine = { id: 12, status: 'open', component: 'service', customer_name: 'Casey Exampleton', customer_address: '', assignee_name: 'Sam Example', creator_name: 'Alex Example', photos: 0, can_complete: true, is_mine: true };
  const open = async (minPhotos, jobs = [mine]) => {
    const fix = (yes) => yes({ coords: { latitude: 40.1, longitude: -100.2, accuracy: 12 } });
    const p = page({ scripts: [APP + 'photos.js', APP + 'widget.js'], answers: { zjob_list: () => ok({ jobs }), zjob_worker_complete: ok({}) }, globals: { zjobWidget: { ajaxurl: '/ajax', nonce: 'n1', minPhotos }, zdzMapsUrl: maps([]), ...camera, navigator: { userAgent: 'test', geolocation: { getCurrentPosition: fix } } } });
    p.doc.body.innerHTML = '<div id="zjob-widget" data-can-handoff="0"><div id="zjob-list"></div></div>';
    await p.tell('zdz_widgets_rendered');
    return p;
  };
  for (const n of [1, undefined]) {
    const p = await open(n);
    await p.click(p.doc.querySelector('[data-act="complete"]'));
    assert.ok(p.doc.getElementById('zjobc-go').disabled, 'one photo at least');
  }
  const p = await open(0);
  await p.click(p.doc.querySelector('[data-act="complete"]'));
  assert.match(p.doc.querySelector('.zjobc-sub').textContent, /marked as finished without a photo/);
  await p.click(p.doc.getElementById('zjobc-go'));
  await p.settle();
  const [sent] = p.to('zjob_worker_complete');
  assert.deepEqual([sent.media_ids, sent.gps_lat, sent.gps_accuracy], ['[]', '40.1', '12'], 'where they were is still kept');
  const done = await open(0, [{ ...mine, status: 'done', can_complete: false, no_photo: true, worker_done_at: '2026-10-14 10:00:00', finish_photos: [] }]);
  assert.match(done.doc.getElementById('zjob-list').textContent, /Finished without a photo/);
});

test('closing a job\'s photos goes back to that job\'s button, though the list was drawn again meanwhile', async () => {
  const row = (id) => ({ id, status: 'open', component: 'service', customer_name: 'Casey Exampleton', customer_address: '1 Sample Ln, Springfield', assignee_name: 'Sam Example', creator_name: 'Alex Example', photos: 1, photos_ask: 0, photos_open: true, can_photo: true });
  const p = page({ scripts: [APP + 'photos.js', APP + 'widget.js'], answers: { zjob_list: () => ok({ jobs: [row(11), row(12)] }), zjob_job_photos: (d) => ok({ id: +d.id, media: [], media_reason: '' }) }, globals: { zjobWidget: { ajaxurl: '/ajax', nonce: 'n1' }, zdzMapsUrl: maps([]), ...camera } });
  p.doc.body.innerHTML = '<div id="zjob-widget" data-can-handoff="0"><div id="zjob-list"></div></div>';
  await p.tell('zdz_widgets_rendered');
  const button = () => p.doc.querySelector('[data-ph="job"][data-job="12"]');
  const first = button();
  first.focus();
  await p.click(first);
  assert.equal(p.doc.contains(first), false, 'the list is a new one');
  await p.click(p.doc.querySelector('[data-ph="close"]'));
  assert.equal(p.doc.activeElement === button(), true, 'the same job\'s button in it');
});

/** What a button with these classes gets for one property, by the cascade: more classes win, then the later rule. */
function cascade(css, classes, state, prop) {
  let best = [-1, ''];
  for (const m of css.replace(/\/\*[\s\S]*?\*\//g, '').matchAll(/([^{}]+)\{([^{}]*)\}/g)) {
    const v = new RegExp('(?:^|;)\\s*' + prop + '\\s*:\\s*([^;]+)').exec(m[2]);
    for (const sel of m[1].split(',').map((x) => x.trim())) {
      const own = sel.replace(/:hover|:not\(:disabled\)/g, '');
      if (!v || !/^(\.[\w-]+)+$/.test(own) || (sel.includes(':hover') && state !== 'hover') || !own.slice(1).split('.').every((c) => classes.includes(c))) { continue; }
      const weight = own.split('.').length - 1 + (sel.match(/:/g) || []).length;
      if (weight >= best[0]) { best = [weight, v[1].trim()]; }
    }
  }
  return best[1];
}

test('the filled buttons on a job\'s card stay readable under a finger', async () => {
  const css = readFileSync(new URL('../../zorderz-apps/apps/jobs/assets/css/widget.css', import.meta.url), 'utf8');
  for (const kind of ['zjob-mini-primary', 'zjob-mini-warn']) {
    for (const state of ['', 'hover']) {
      const at = (prop) => cascade(css, ['zjob-mini', kind], state, prop);
      assert.equal(at('color'), '#FFFFFF', kind + ' ' + state);
      assert.match(at('background'), /brand-[56]00|warning|#B45309/, kind + ' ' + state);
    }
  }
});

test('a part of its own draws in its own holder, takes the place it asked for, and one that fails is left out', async () => {
  const seen = [];
  const part = (name, more) => ({ name, place: 'jobs', html: (d, ctx) => '<b>' + ctx.esc(name + ' ' + d.n) + '</b>', ...more });
  const zjobProjectParts = [
    part('people', { instead: 'people', mount: (el, d, ctx) => seen.push([el.querySelector('b').textContent, d.n, ctx.id, ctx.readOnly]), card: (d, row, ctx) => '<i class="who">' + ctx.esc(d.who) + '</i>' }),
    part('sold', { place: 'said', html: () => { throw new Error('no'); }, mount: () => seen.push('never') }),
    part('history', { html: () => '' }), part('unasked', { mount: () => seen.push('never') }),
  ];
  const p = await projects({
    zdz_jobs_projects_list: ok({ rows: [{ id: PID, customer: 'Casey Exampleton', status: 'open', install: {}, orders: {}, parts_said: { people: { who: 'Sam <b>' }, sold: {} } }] }),
    zdz_jobs_project_detail: () => ok(detail({ parts: { people: { n: 2 }, sold: { n: 1 }, history: { n: 0 } } })),
  }, { zjobProjectParts });
  assert.deepEqual(p.det.querySelectorAll('.zprj-part').map((x) => x.getAttribute('data-part-name')), ['people']);
  assert.deepEqual(seen, [['people 2', 2, PID, false]]);
  assert.deepEqual(p.det.querySelectorAll('.zprj-sec h4').map((x) => x.textContent).filter((x) => x === 'People' || x === 'Jobs'), ['Jobs'], 'it stands in the place of the section it named');
  assert.equal(p.doc.querySelector('.zprj-card .who').textContent, 'Sam <b>');
});
