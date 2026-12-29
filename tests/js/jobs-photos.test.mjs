/**
 * Photos on a job's card, in a job's photo sheet and on an opened Project: what is drawn, what is asked of the server,
 * and how one camera session is followed.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, El } from './support/jobs-dom.mjs';

const APP = 'zorderz-apps/apps/jobs/assets/js/';
const PID = '01J8ZQ4T7M0000000000000001';
const url = (id) => 'https://app.example.com/?zdz_media=' + id + '&t=k';
const photo = (id, more = {}) => ({ media_id: id, url: url(id), thumb_url: url(id) + '&s=thumb', title: 'Photo ' + id, captured_at: '2026-10-14 10:05:00', photographer: 'Sam Example', confidence: 'confirmed', ...more });
const ok = (data) => ({ success: true, data });

function start(answers = {}, more = {}) {
  const launched = [];
  const p = page({
    scripts: [APP + 'photos.js'],
    answers,
    globals: {
      zjobPhotos: { ajaxurl: '/ajax', nonce: 'n1', words: { take: 'Take photos' } },
      zdzData: { apps: [{ id: 'zdz-camera' }, { id: 'jobs' }] },
      Bridge: { loadApp: (app, o) => { launched.push([app, o]); p.doc.dispatchEvent({ type: 'zdz_app_launch', detail: { appId: app } }); } },
      ...more,
    },
  });
  p.launched = launched;
  p.put = (html) => { const d = p.doc.createElement('div'); d.innerHTML = html; p.doc.body.appendChild(d); return d; };
  return p;
}
const card = { id: 12, photos: 3, photos_ask: 1, photos_open: true, can_photo: true };

test('a card has the camera and its photos, and nothing for someone with neither', () => {
  const p = start();
  const d = p.put(p.w.ZJOBPhotos.jobButtons(card));
  assert.equal(d.querySelector('[data-ph="shoot"]').getAttribute('data-job'), '12');
  assert.match(d.textContent, /Take photos.*Photos \(3\) \u00b7 1 to check/);
  assert.equal(p.w.ZJOBPhotos.jobButtons({ id: 12, photos: 3 }), '');
  assert.equal(p.w.ZJOBPhotos.jobButtons({ ...card, can_photo: false }).includes('Take photos'), false);
  const none = start({}, { zdzData: { apps: [{ id: 'jobs' }] } });
  assert.equal(none.w.ZJOBPhotos.jobButtons(card).includes('Take photos'), false, 'no camera on the page');
});

test('one tap opens the camera for that job, and its photos show when it has closed', async () => {
  let media = [];
  const p = start({ zjob_job_photos: () => ok({ id: 12, media, media_reason: '' }) });
  const d = p.put(p.w.ZJOBPhotos.jobButtons(card));
  await p.click(d.querySelector('[data-ph="shoot"]'));
  assert.deepEqual(JSON.parse(JSON.stringify(p.launched)), [['zdz-camera', { job_id: 12 }]]);
  const live = p.put('<div id="zcam-live" class="zcam-live-open"></div>').querySelector('#zcam-live');
  for (const u of ['a', 'b', 'c']) { await p.tell('zcam_photo_saved', { _capture_uid: u }); }
  await p.pass(60000);
  assert.equal(p.to('zjob_job_photos').length, 0, 'nothing is read while it is open');
  live.classList.remove('zcam-live-open');
  media = [photo(5), photo(6)];
  await p.tell('zcam_live_closed', { capture_uids: ['a', 'b', 'c', 'd'], shots: 4 });
  await p.pass(1000);
  assert.equal(p.to('zjob_job_photos').length, 1, 'once when it closed');
  assert.match(p.w.ZJOBPhotos.jobButtons(card), /zdz_media=6&amp;t=k/, 'the card shows them');
  await p.tell('zcam_photo_saved', { _capture_uid: 'other session' });
  await p.pass(10000);
  assert.equal(p.to('zjob_job_photos').length, 1, 'another session is not ours');
  await p.tell('zcam_photo_saved', { _capture_uid: 'd' });
  await p.pass(1000);
  assert.equal(p.to('zjob_job_photos').length, 1, 'a late one waits until the saves stop');
  await p.pass(4000);
  assert.equal(p.to('zjob_job_photos').length, 2);
});

test('a camera that never says it closed is read once its saves stop; one closed without a photo is not read', async () => {
  const p = start({ zjob_job_photos: () => ok({ id: 12, media: [], media_reason: '' }) });
  const d = p.put(p.w.ZJOBPhotos.jobButtons(card));
  await p.click(d.querySelector('[data-ph="shoot"]'));
  await p.tell('zcam_photo_saved', {});
  await p.pass(3000);
  await p.tell('zcam_photo_saved', {});
  await p.pass(3900);
  assert.equal(p.to('zjob_job_photos').length, 0);
  await p.pass(200);
  assert.equal(p.to('zjob_job_photos').length, 1);
  await p.click(d.querySelector('[data-ph="shoot"]'));
  await p.tell('zcam_live_closed', { shots: 0, capture_uids: [] });
  await p.pass(100000);
  assert.equal(p.to('zjob_job_photos').length, 1);
  await p.click(d.querySelector('[data-ph="shoot"]'));
  await p.tell('zdz_app_launch', { appId: 'zdz-camera' }); // somebody opened it for something else
  await p.tell('zcam_photo_saved', {});
  await p.pass(100000);
  assert.equal(p.to('zjob_job_photos').length, 1);
});

test('the sheet: Yes, No, take off and look, each answered with the job\'s photos again', async () => {
  const list = [photo(5), photo(6, { confidence: 'suggested', why: '18 m from the address', can_attach: true }), photo(7, { confidence: 'suggested', can_attach: false })];
  const p = start({
    zjob_job_photos: () => ok({ id: 12, media: list, media_reason: 'Some photos here could not be checked just now, so they are not shown.' }),
    zjob_attach_media: () => ok({ id: 12, media: [photo(5), photo(6)], media_reason: '' }),
    zjob_detach_media: () => ok({ id: 12, media: [photo(6)], media_reason: '' }),
    zjob_find_media: () => ok({ id: 12, media: [photo(6), photo(8)], media_reason: '', message: '1 photo added.' }),
  });
  const d = p.put(p.w.ZJOBPhotos.jobButtons(card));
  const opener = d.querySelector('[data-ph="job"]');
  await p.click(opener);
  const s = p.doc.querySelector('.zjobp-overlay');
  assert.equal(s.querySelector('.zjobp-dialog').getAttribute('role'), 'dialog');
  assert.match(s.textContent, /could not be checked/);
  assert.match(s.textContent, /18 m from the address/);
  assert.equal(s.querySelectorAll('[data-ph="yes"]').length, 1, 'no Yes where the server would refuse it');
  assert.equal(s.querySelectorAll('[data-ph="no"]').length, 2);
  await p.click(s.querySelector('[data-ph="yes"]'));
  assert.deepEqual({ ...p.to('zjob_attach_media')[0] }, { action: 'zjob_attach_media', nonce: 'n1', id: '12', media_id: '6' });
  assert.match(s.textContent, /Added to this job\./);
  const off = s.querySelector('[data-ph="off"]');
  await p.click(off);
  assert.equal(p.to('zjob_detach_media').length, 0, 'the first press only asks');
  assert.equal(off.textContent, 'Take it off?');
  await p.pass(4100);
  assert.equal(off.textContent, 'Take off', 'and forgets after a moment');
  await p.click(off);
  await p.click(off);
  assert.equal(p.to('zjob_detach_media')[0].media_id, '5');
  await p.click(s.querySelector('[data-ph="find"]'));
  assert.match(s.textContent, /1 photo added\./);
  assert.equal(p.w.ZJOBPhotos.busy(), true);
  await p.key('Escape');
  assert.equal(p.doc.querySelector('.zjobp-overlay'), null);
  assert.equal(p.doc.activeElement, opener, 'the keyboard goes back to where it was');
});

test('a refusal is said in words, never as a code', async () => {
  const p = start({ zjob_job_photos: () => ({ success: false, data: { message: 'not_permitted' } }) });
  p.w.ZJOBPhotos.openJob(12, {});
  await p.settle();
  assert.match(p.doc.querySelector('.zjobp-body').textContent, /You cannot change the photos of this job\./);
});

const media = (more = {}) => ({
  linked: { on: true, can_link: true, items: [photo(1, { can_unlink: true, project_id: PID }), photo(2, { can_unlink: false, project_id: PID })] },
  record: { items: [photo(3, { role: 'finish' })], confirmed: 4, suggested: 2, reason: '' },
  near: { located: true, address: '1 Sample Ln', items: [photo(4, { why: 'At the address' }), photo(5, { why: '40 m from the address', can_add: false })], more: 7, reason: '' },
  named: [],
  docs: { items: [{ media_id: 9, url: url(9), title: 'plan.pdf', kind: 'PDF', captured_at: '2026-10-01 09:00:00' }], more: 0, reason: '' },
  camera_jobs: [{ id: 12, label: 'Service' }, { id: 13, label: 'Repair' }],
  ...more,
});

test('an opened Project: every photo with its reason, and only the buttons the server allows', async () => {
  const p = start({ zjob_project_photo_link: () => ok({ linked: true }), zjob_project_photos: () => ok({ project_id: PID, media: media({ near: { located: true, address: 'x', items: [], more: 0, reason: 'No photos at this address to show you.' } }) }) });
  const el = p.put('<div class="zprj-slot"></div>').querySelector('.zprj-slot');
  p.w.ZJOBPhotos.drawProject(el, media(), { id: PID });
  assert.equal(el.querySelectorAll('[data-ph="unlink"]').length, 1);
  assert.equal(el.querySelectorAll('[data-ph="add"]').length, 1, 'none on a photo that may not go here');
  assert.match(el.textContent, /At the address/);
  assert.match(el.textContent, /7 more not shown here\./);
  assert.match(el.textContent, /3 more not shown here\. 2 more may be a job's/);
  assert.match(el.textContent, /plan\.pdf/);
  await p.click(el.querySelector('[data-ph="add"]'));
  assert.deepEqual({ ...p.to('zjob_project_photo_link')[0] }, { action: 'zjob_project_photo_link', nonce: 'n1', project_id: PID, media_id: '4' }, 'the Project id goes as the text it is');
  assert.equal(p.to('zjob_project_photos')[0].project_id, PID);
  assert.match(el.textContent, /Added to this project\./);
  assert.match(el.textContent, /No photos at this address to show you\./);
  const off = el.querySelector('[data-ph="unlink"]');
  await p.click(off);
  await p.click(off);
  assert.equal(p.to('zjob_project_photo_link')[1].remove, '1');
});

test('an opened Project: the camera beside one of its jobs, and its photos read when that closed', async () => {
  const p = start({ zjob_project_photos: () => ok({ project_id: PID, media: media() }) });
  const el = p.put('<div class="zprj-slot"></div>').querySelector('.zprj-slot');
  p.w.ZJOBPhotos.drawProject(el, media(), { id: PID });
  const row = p.put(p.w.ZJOBPhotos.shootButton(13)); // beside the job, outside the photos
  await p.click(row.querySelector('button'));
  assert.equal(p.launched[0][1].job_id, 13);
  await p.tell('zcam_photo_saved', {});
  await p.pass(5000);
  assert.equal(p.to('zjob_project_photos').length, 1, 'it is this Project\'s photos that are read again');
  assert.equal(p.to('zjob_job_photos').length, 0);
});

test('an address nobody has placed can be looked up; a reader gets no buttons', async () => {
  const lost = media({ near: { located: false, address: '1 Sample Ln', items: [], more: 0, reason: 'This address has not been located yet, so photos cannot be matched to it.' } });
  let where = { located: false, message: 'Please wait a few seconds and try again.' };
  const p = start({ zjob_project_locate: () => ok(where), zjob_project_photos: () => ok({ project_id: PID, media: media() }) });
  const el = p.put('<div class="zprj-slot"></div>').querySelector('.zprj-slot');
  p.w.ZJOBPhotos.drawProject(el, lost, { id: PID });
  await p.click(el.querySelector('[data-ph="locate"]'));
  assert.match(el.textContent, /Please wait a few seconds/);
  where = { located: true, message: 'Found.' };
  await p.click(el.querySelector('[data-ph="locate"]'));
  assert.equal(p.to('zjob_project_photos').length, 1);
  assert.match(el.textContent, /Found\./);
  p.w.ZJOBPhotos.drawProject(el, media(), { id: PID, readOnly: true });
  assert.equal(el.querySelectorAll('button').length, 0);
});

test('a photo opens in the one viewer, borrowed: nothing in it can be edited', async () => {
  const opened = [];
  const p = start({}, { ZMLMedia: { openItems: (items, i) => { opened.push([items, i]); return true; } } });
  const el = p.put('<div class="zprj-slot"></div>').querySelector('.zprj-slot');
  p.w.ZJOBPhotos.drawProject(el, media({ linked: { items: [photo(1, { url: '' }), photo(2)] } }), { id: PID });
  const e = await p.click(el.querySelector('[data-list="linked"]'));
  assert.equal(e.defaultPrevented, true);
  assert.equal(opened[0][0].length, 1, 'a photo with no address is not in it');
  assert.equal(opened[0][0][opened[0][1]].id, 2);
  assert.equal(opened[0][0][0].is_owner, false);
  assert.equal(opened[0][0][0].can_delete, false);
  delete p.w.ZMLMedia;
  assert.equal((await p.click(el.querySelector('[data-list="linked"]'))).defaultPrevented, undefined, 'without it the link opens the photo');
});

test('photos taken around a sign: drawn from its own answer, or not at all', async () => {
  let reply = ok({ items: [photo(1, { why: 'Proof' }), photo(2, { why: '3 m from sign 2' })], more: 4, capped: false, cut: false, reason: '' });
  const opened = [];
  const p = start({ zjob_marketing_photos: () => reply }, { ZMLMedia: { openItems: (items, i) => { opened.push(i); return true; } } });
  const el = p.put('<div class="card"></div>').querySelector('.card');
  assert.equal(await p.w.ZJOBPhotos.around(el, 'signs:60'), true);
  assert.equal(p.to('zjob_marketing_photos')[0].key, 'signs:60');
  assert.match(el.textContent, /Photos taken here.*Proof.*3 m from sign 2.*4 more not shown here\./);
  assert.equal(el.querySelectorAll('button').length, 0);
  await p.click(el.querySelectorAll('[data-ph="open"]')[1]);
  assert.deepEqual(opened, [1]);
  reply = { success: false, data: { message: 'Photos cannot be matched to this one.' } };
  assert.equal(await p.w.ZJOBPhotos.around(el, 'signs:60'), false);
  assert.equal(el.innerHTML, '');
});

test('nothing from a photo becomes markup, and only a plain address is opened', () => {
  const p = start();
  const el = p.put('<div class="zprj-slot"></div>').querySelector('.zprj-slot');
  const bad = '"><img src=x onerror=alert(1)>';
  p.w.ZJOBPhotos.drawProject(el, media({ linked: { items: [photo(1, { title: bad, photographer: bad, why: bad, url: 'javascript:alert(1)', thumb_url: 'javascript:alert(1)' })] }, docs: { items: [{ title: bad, kind: bad, url: 'javascript:alert(1)' }] } }), { id: PID });
  assert.equal(el.all().some((x) => x instanceof El && 'onerror' in x.attrs), false);
  assert.equal(el.innerHTML.includes('javascript:'), false);
});

test('whom a photo belongs to, with Move, is in the viewer for whoever the server named the owner to; a move is read again', async () => {
  const opened = [];
  let who = 'Sam Example';
  const media = () => ({ linked: { items: [photo(5, { photographer: who, owner_id: 4, uploaded_by: who === 'Sam Example' ? '' : 'Sam Example', added_by: 'Alex Example', project_id: PID }), photo(6)], can_link: true }, record: { items: [] }, near: {}, named: {}, docs: {} });
  const p = start({ zjob_project_photos: () => ok({ project_id: PID, media: media() }) }, { ZMLMedia: { openItems: (items, i) => { opened.push([items, i]); return true; } } });
  const el = p.put('<div></div>');
  p.w.ZJOBPhotos.drawProject(el, media(), { id: PID });
  await p.click(el.querySelector('[data-ph="open"]'));
  const [mine, other] = opened[0][0];
  assert.deepEqual([mine.can_move, mine.owner_id, mine.note], [true, 4, 'Sam Example \u00b7 Added here by Alex Example']);
  assert.deepEqual([other.can_move, other.owner_id], [false, 0]);
  assert.deepEqual([mine.is_owner, mine.can_delete], [false, false], 'and nothing else is given with it');
  who = 'Riley Sample';
  await p.tell('zml_photo_moved', { id: 99 });
  assert.equal(p.to('zjob_project_photos').length, 0, 'not one of these');
  await p.tell('zml_photo_moved', { id: 5 });
  assert.equal(p.to('zjob_project_photos').length, 1);
  assert.match(el.textContent, /Riley Sample/);
});

test('a job\'s sheet reads its photos again after a move', async () => {
  const p = start({ zjob_job_photos: () => ok({ id: 12, media: [photo(5, { owner_id: 4 })], media_reason: '' }) });
  p.w.ZJOBPhotos.openJob(12, {});
  await p.settle();
  await p.tell('zml_photo_moved', { id: 5 });
  assert.equal(p.to('zjob_job_photos').length, 2);
});
