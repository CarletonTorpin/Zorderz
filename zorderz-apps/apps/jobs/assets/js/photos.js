/**
 * Zorderz Jobs - photos, on both screens.
 *
 * A JOB'S CARD has "Open" and "Photos", which open the job (job-sheet.js) at its overview or at its photos, and "Take
 * photos" (the camera for that job, in one tap). A job's photos are the job's own, the ones that may be its own with Yes and
 * No under each, and "Look for photos of this job". On a page without job-sheet.js they open in a sheet of their own, with
 * the way in (its access notes, with a Show code button for each code this person may open now) above them.
 * AN OPENED PROJECT has the photos people put on it, those on its jobs, those taken at its address and those naming its
 * customer, and the documents recorded there.
 *
 * The server decides which photos a person is shown and which buttons they get; this only draws what it sent. A photo's
 * address is always the photo server's. A tap opens it in Media's own viewer, so there is one viewer in the product; on
 * a page without Media the link opens the photo itself. An administrator is shown there whom a photo belongs to, with Move.
 *
 * THE CAMERA saves in the background and often after it has closed. So one session is followed: nothing is read while it
 * is open, then once when it has closed and its saves have stopped.
 *
 * AROUND A SIGN, A TRAILER OR A WALK: around(element, key) draws the photos taken there while it was out, for a card of
 * the marketing page.
 *
 * window.ZJOBPhotos: jobButtons(row), shootButton(jobId), openJob(id, options), jobPanel(element, id, options, data),
 * drawProject(element, media, options), around(element, key), strip(photos), view(photos, i), shoot(jobId, read), busy()
 *
 * @package Zorderz\Jobs
 */
(function () {
	'use strict';

	function cfg() { return window.zjobPhotos || {}; }

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}

	/* A word the server sent in the person's language, else the plain English one. `value` takes the place of %s. */
	function word(key, plain, value) {
		var w = cfg().words || {};
		var s = typeof w[key] === 'string' && w[key] !== '' ? w[key] : plain;
		return value === undefined ? s : s.replace('%s', String(value));
	}

	function post(action, data) {
		var body = new URLSearchParams();
		body.append('action', action);
		body.append('nonce', cfg().nonce || '');
		Object.keys(data || {}).forEach(function (k) { body.append(k, data[k] == null ? '' : data[k]); });
		var bad = function (m) { return { success: false, data: { message: m } }; };
		return fetch(cfg().ajaxurl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) { return r.json().catch(function () { return bad(word('noAnswer', 'The server did not answer. Try again.')); }); })
			.catch(function () { return bad(word('noNet', 'No connection. Try again.')); });
	}

	function drawIcons() {
		if (window.lucide && typeof window.lucide.createIcons === 'function') {
			try { window.lucide.createIcons(); } catch (e) { /* non-fatal */ }
		}
	}

	/* ---- one photo, and a row of them ------------------------------------------------------------------------- */

	/* An address the server made: https, http or this site's own path. Anything else is not opened. */
	function safe(u) { return /^(?:https?:\/\/|\/(?!\/))/i.test(String(u || '')) ? String(u) : ''; }

	/* When it was taken, by the clock of the place: "14 Oct", or "14 Oct, 10:05" with `clock`; the year when it is not this one. */
	function when(at, clock) {
		var m = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/.exec(String(at || ''));
		if (!m || m[1] === '0000') { return ''; }
		var d = new Date(+m[1], +m[2] - 1, +m[3], +(m[4] || 0), +(m[5] || 0));
		var o = { day: 'numeric', month: 'short' };
		if (d.getFullYear() !== new Date().getFullYear()) { o.year = 'numeric'; }
		if (m[4] && clock) {
			o.hour = 'numeric'; o.minute = '2-digit';
			var own = (window.zdzData && window.zdzData.l10n) || {}; // the business's clock, where the page knows it
			if (typeof own.hour12 === 'boolean') { o.hour12 = own.hour12; }
		}
		try { return d.toLocaleString(undefined, o); } catch (e) { return m[0]; }
	}

	function button(act, label, more, cls) {
		var a = '';
		Object.keys(more || {}).forEach(function (k) { a += ' ' + k + '="' + esc(more[k]) + '"'; });
		return '<button type="button" class="zjobp-btn' + (cls ? ' ' + cls : '') + '" data-ph="' + act + '"' + a + '>' + esc(label) + '</button>';
	}

	function tile(it, list, i, acts) {
		var line = function (t, c) { return t ? '<span class="' + c + '">' + esc(t) + '</span>' : ''; };
		var says = [it.why, it.role === 'finish' ? word('finish', 'Completion photo') : ''].filter(Boolean).join(' \u00b7 ');
		var label = [it.title || word('photo', 'Photo'), says, it.photographer, when(it.captured_at, true)].filter(Boolean).join(', ');
		var thumb = safe(it.thumb_url) || safe(it.url);
		var pic = thumb ? '<img src="' + esc(thumb) + '" alt="" loading="lazy" decoding="async">' : '<i data-lucide="image"></i>';
		return '<li class="zjobp-tile">' +
			(safe(it.url)
				? '<a class="zjobp-shot" href="' + esc(safe(it.url)) + '" target="_blank" rel="noopener" data-ph="open" data-media="' + (parseInt(it.media_id, 10) || 0) + '" data-list="' + list + '" data-i="' + i + '" aria-label="' + esc(label) + '">' + pic + '</a>'
				: '<span class="zjobp-shot is-none" role="img" aria-label="' + esc(label) + '">' + pic + '</span>') +
			line(says, 'zjobp-says') + line(it.photographer, 'zjobp-who') + line(when(it.captured_at), 'zjobp-who') +
			(acts ? '<span class="zjobp-tileacts">' + acts + '</span>' : '') + '</li>';
	}

	/* A row of photos. `acts(photo)` gives the buttons under one. */
	function strip(items, list, acts) {
		return '<ul class="zjobp-strip">' + items.map(function (it, i) { return tile(it, list, i, acts ? acts(it) : ''); }).join('') + '</ul>';
	}

	/* Open a list of photos at one of them in Media's viewer. False when that is not on the page: the link opens. */
	function view(items, i) {
		if (!window.ZMLMedia || typeof window.ZMLMedia.openItems !== 'function') { return false; }
		var shown = (items || []).filter(function (it) { return safe(it.url); });
		return window.ZMLMedia.openItems(shown.map(function (it) {
			return Object.assign({
				id: it.media_id, file_url: safe(it.url), thumbnail_url: safe(it.thumb_url) || safe(it.url), title: it.title || '',
				note: [it.note, it.why, it.photographer, it.uploaded_by ? word('uploadedBy', 'Uploaded by %s', it.uploaded_by) : '', it.added_by ? word('addedBy', 'Added here by %s', it.added_by) : ''].filter(Boolean).join(' \u00b7 '),
				captured_at: it.captured_at, created_at: it.captured_at,
				media_type: it.type || 'photo', source_app: it.source || '', is_owner: false, can_delete: false, can_rotate: false,
				can_move: !!it.owner_id, owner_id: it.owner_id || 0 // "Belongs to", with Move: for whoever the server named the owner to
			}, window.ZJOBMarks ? window.ZJOBMarks.of(it) : {}); // its drawings, for one on the opened Project (part-marks.js)
		}), Math.max(0, shown.indexOf(items[i]))) !== false;
	}

	/* A photo was given to somebody else in the viewer: the list it stands in says so. */
	document.addEventListener('zml_photo_moved', function (e) {
		var id = parseInt(((e && e.detail) || {}).id, 10) || 0;
		var has = function (lists) { return Object.keys(lists || {}).some(function (k) { return lists[k].some(function (it) { return it.media_id === id; }); }); };
		if (!id) { return; }
		if (sheet && has(sheet.lists)) { readJob(sheet.id); }
		if (drawn && document.contains(drawn) && drawn._ph && has(drawn._ph.lists)) { readProject(drawn); }
	});

	/* ---- the camera ------------------------------------------------------------------------------------------- */

	var QUIET_MS = 4000;             // no save for this long: they have stopped
	var OPEN_MS = 1500;              // the camera is still open: look again
	var AFTER_MS = 90000;            // saves this long after it closed are still its own
	var TTL_MS = 30 * 60 * 1000;     // a session forgotten about
	var cam = null;
	var launching = false;

	/* Is the camera on this page for this person? */
	function camOk() {
		if (!window.Bridge || typeof window.Bridge.loadApp !== 'function') { return false; }
		var apps = window.zdzData && window.zdzData.apps;
		return !Array.isArray(apps) || apps.some(function (a) { return a && a.id === 'zdz-camera'; });
	}

	function camOpen() {
		var v = document.getElementById('zcam-live');
		return !!(v && v.classList.contains('zcam-live-open'));
	}

	function camSession() {
		if (cam && (Date.now() - cam.t0 > TTL_MS || (cam.closed && Date.now() > cam.until))) { cam = null; }
		return cam;
	}

	function camSoon(c, ms) {
		clearTimeout(c.timer);
		c.timer = setTimeout(function () {
			if (cam !== c) { return; }
			if (camOpen()) { camSoon(c, OPEN_MS); return; }
			if (c.read() === false) { camSoon(c, OPEN_MS * 2); return; } // someone is busy on that screen: shortly
			c.dirty = false;
		}, ms);
	}

	/* Open the camera for a job; `read` is called once its photos are saved, and answers false while it cannot draw. */
	function shoot(jobId, read) {
		var id = parseInt(jobId, 10) || 0;
		if (!id || !camOk()) { return false; }
		if (cam) { clearTimeout(cam.timer); }
		var c = cam = { job: id, read: read || function () {}, t0: Date.now(), closed: false, until: 0, uids: null, dirty: false, timer: 0 };
		launching = true;
		try {
			window.Bridge.loadApp('zdz-camera', { job_id: id });
		} catch (e) {
			if (cam === c) { cam = null; }
			return false;
		} finally {
			launching = false;
		}
		return true;
	}

	document.addEventListener('zcam_photo_saved', function (e) {
		var c = camSession();
		var d = (e && e.detail) || {};
		if (!c || (c.uids && d._capture_uid && !c.uids[d._capture_uid])) { return; } // none followed, or another session's photo
		c.dirty = true;
		camSoon(c, QUIET_MS);
	});
	document.addEventListener('zcam_live_closed', function (e) {
		var c = camSession();
		var d = (e && e.detail) || {};
		if (!c || c.closed) { return; }
		var uids = (Array.isArray(d.capture_uids) ? d.capture_uids : []).filter(function (u) { return typeof u === 'string' && u !== ''; });
		if (!uids.length && !(parseInt(d.shots, 10) > 0)) { cam = null; return; } // no photo taken
		c.closed = true;
		c.until = Date.now() + AFTER_MS;
		if (uids.length) {
			c.uids = {};
			uids.forEach(function (u) { c.uids[u] = 1; });
		}
		if (c.dirty) { camSoon(c, 300); }
	});
	document.addEventListener('zdz_app_launch', function (e) {
		if (!launching && e && e.detail && e.detail.appId === 'zdz-camera') { cam = null; } // opened from somewhere else
	});

	/* ---- a job's card ----------------------------------------------------------------------------------------- */

	var fresh = {}; // job id => its photos, as read after the camera closed on it

	/* The newest of them that are the job's, for its card. */
	function newest(id) {
		return (fresh[id] || []).filter(function (m) { return m.confidence === 'confirmed'; }).slice(-6).reverse();
	}

	/* "Take photos" for one job, '' where there is no camera. Works wherever it is put. */
	function shootButton(jobId) {
		var id = parseInt(jobId, 10) || 0;
		return id && camOk() ? '<button type="button" class="zjobp-btn is-camera" data-ph="shoot" data-job="' + id + '"><i data-lucide="camera"></i><span>' + esc(word('take', 'Take photos')) + '</span></button>' : '';
	}

	function jobButtons(r) {
		var id = parseInt(r && r.id, 10) || 0;
		var take = !!(r && r.can_photo) && camOk();
		if (!id || (!take && !r.photos_open)) { return ''; }
		var n = parseInt(r.photos, 10) || 0;
		var ask = parseInt(r.photos_ask, 10) || 0;
		var got = newest(id);
		var sheetIs = !!(r.photos_open && window.ZJOBSheet); // the opened job has its photos too: a button of their own once there are some
		return '<div class="zjobp zjobp-card" data-job="' + id + '"><div class="zjobp-acts">' +
			(sheetIs ? '<button type="button" class="zjobp-btn" data-ph="job" data-tab="overview" data-job="' + id + '" data-take="' + (take ? '1' : '') + '"><i data-lucide="maximize-2"></i><span>' + esc(word('open', 'Open')) + '</span></button>' : '') +
			(take ? shootButton(id) : '') +
			(r.photos_open && (!sheetIs || n || ask) ? '<button type="button" class="zjobp-btn" data-ph="job" data-tab="photos" data-job="' + id + '" data-take="' + (take ? '1' : '') + '"><i data-lucide="images"></i><span>' +
				esc(n ? word('photosN', 'Photos (%s)', n) : word('photos', 'Photos')) + (ask ? ' \u00b7 ' + esc(word('toCheck', '%s to check', ask)) : '') + '</span></button>' : '') +
			'</div>' + (got.length ? strip(got, 'fresh') : '') + '</div>';
	}

	/* The photos of a job were read again: its card shows the newest, and the list its number. */
	function jobChanged(id, media) {
		fresh[id] = media || [];
		try { document.dispatchEvent(new CustomEvent('zjob_job_photos', { detail: { id: id, media: media || [] } })); } catch (e) { /* an old browser: at the next refresh */ }
	}

	function readJob(id) {
		return post('zjob_job_photos', { id: id }).then(function (res) {
			if (res && res.success) {
				jobChanged(id, res.data.media);
				if (sheet && sheet.id === id) { fillSheet(res.data); }
			}
			return res;
		});
	}

	/* ---- a job's photos, in a sheet ---------------------------------------------------------------------------- */

	var sheet = null; // { ov, id, take, lists, back, hosted }: hosted, in somebody else's page, who opens and closes it

	/* Draw a job's photos into `el`, a part of another page. o: { take }. data: { media, media_reason }, as read already. */
	function jobPanel(el, id, o, data) {
		closeSheet();
		el.classList.add('zjobp');
		el.innerHTML = '<div class="zjobp-body"></div>';
		sheet = { ov: el, id: parseInt(id, 10) || 0, take: !!(o && o.take), lists: {}, back: null, hosted: true };
		fillSheet({ media: (data && data.media) || [], media_reason: (data && data.media_reason) || '' });
	}

	function openJob(id, o) {
		id = parseInt(id, 10) || 0;
		if (!id) { return; }
		o = o || {};
		if (window.ZJOBSheet && window.ZJOBSheet.open(id, { tab: o.tab || 'photos', title: o.title, back: o.back || document.activeElement, project: o.project })) { return; }
		closeSheet();
		var ov = document.createElement('div');
		ov.className = 'zjobp zjobp-overlay';
		ov.setAttribute('data-zdz-overlay', '');
		ov.innerHTML = '<div class="zjobp-dialog" role="dialog" aria-modal="true" aria-labelledby="zjobp-title">' +
			'<div class="zjobp-head"><h3 id="zjobp-title">' + esc(word('jobPhotos', 'Photos of this job')) + '</h3>' +
			'<button type="button" class="zjobp-x" data-ph="close" aria-label="' + esc(word('close', 'Close')) + '">&times;</button></div>' +
			(o.title ? '<p class="zjobp-note">' + esc(o.title) + '</p>' : '') +
			'<div class="zjobp-body"><p class="zjobp-note">' + esc(word('loading', 'Loading')) + '&hellip;</p></div></div>';
		document.body.appendChild(ov);
		sheet = { ov: ov, id: id, take: !!o.take, lists: {}, back: o.back || document.activeElement };
		ov.addEventListener('click', function (e) { if (e.target === ov) { closeSheet(); } });
		focusOn(ov.querySelector('.zjobp-x'));
		readJob(id).then(function (res) {
			if ((!res || !res.success) && sheet && sheet.id === id) {
				ov.querySelector('.zjobp-body').innerHTML = '<p class="zjobp-note" role="alert">' + esc(says(res)) + '</p>';
			}
		});
	}

	function closeSheet() {
		if (!sheet) { return; }
		var s = sheet;
		sheet = null;
		if (s.hosted) { return; }
		if (s.ov.parentNode) { s.ov.parentNode.removeChild(s.ov); }
		// Back to the button that opened it: in a list drawn again since (reading the photos does that), the same job's.
		focusOn(s.back && document.contains(s.back) ? s.back : document.querySelector('[data-ph="job"][data-job="' + s.id + '"]'));
	}

	function focusOn(el) {
		if (el && typeof el.focus === 'function' && document.contains(el)) { try { el.focus(); } catch (e) { /* gone */ } }
	}

	/* What a refused request said, in words a person can use. */
	function says(res) {
		var m = String((res && res.data && res.data.message) || '');
		var known = { not_permitted: word('notYours', 'You cannot change the photos of this job.'), not_found: word('noJob', 'That job could not be found.'), kiosk_forbidden: word('kiosk', 'Not available on the shared device.'), not_logged_in: word('signIn', 'Please sign in again.') };
		return known[m] || (/\s/.test(m) ? m : word('failed', 'That did not work. Try again.'));
	}

	/* How to get in: the job's access notes, and its Show code buttons (the platform's own, ZDZSealed). */
	function accessHtml(a) {
		var codes = a && window.ZDZSealed ? window.ZDZSealed.buttons(a.sealed) : '';
		if (!a || (!a.notes && !codes)) { return ''; }
		return '<div class="zjobp-access"><i data-lucide="key-round"></i><div><span class="zjobp-notes">' + esc(a.notes || word('codeKept', 'A code for this job is kept sealed.')) + '</span>' + codes + '</div></div>';
	}

	function fillSheet(data, line) {
		var media = (data && data.media) || [];
		var sure = media.filter(function (m) { return m.confidence === 'confirmed'; });
		var maybe = media.filter(function (m) { return m.confidence !== 'confirmed'; });
		sheet.lists = { sure: sure, maybe: maybe };
		var ids = function (m) { return { 'data-media': m.media_id }; };
		sheet.ov.querySelector('.zjobp-body').innerHTML = accessHtml(data.access) +
			'<div class="zjobp-acts">' + (sheet.take && camOk() ? button('shoot', word('take', 'Take photos'), { 'data-job': sheet.id }, 'is-main') : '') +
				button('find', word('find', 'Look for photos of this job')) + '</div>' +
			'<p class="zjobp-msg" role="status" aria-live="polite" tabindex="-1">' + esc(line || '') + '</p>' +
			(data.media_reason ? '<p class="zjobp-note">' + esc(data.media_reason) + '</p>' : '') +
			(maybe.length ? '<section class="zjobp-sec"><h4>' + esc(word('maybe', 'May be this job\'s')) + '</h4><p class="zjobp-note">' + esc(word('sayYesNo', 'Say Yes or No. A No is remembered.')) + '</p>' +
				strip(maybe, 'maybe', function (m) {
					return (m.can_attach === false ? '' : button('yes', word('yes', 'Yes'), ids(m), 'is-main')) + button('no', word('no', 'No'), ids(m));
				}) + '</section>' : '') +
			'<section class="zjobp-sec"><h4>' + esc(word('thisJob', 'This job\'s photos')) + '</h4>' +
				(sure.length ? strip(sure, 'sure', function (m) { return button('off', word('off', 'Take off'), ids(m), 'is-quiet'); })
					: '<p class="zjobp-note">' + esc(word('noneYet', 'No photos on this job yet.')) + '</p>') + '</section>';
		drawIcons();
		if (line) { focusOn(sheet.ov.querySelector('.zjobp-msg')); }
	}

	/* One request of the sheet; its answer is the job's photos again. */
	function sheetAsk(action, data, el, done) {
		var s = sheet;
		el.disabled = true;
		post(action, data).then(function (res) {
			if (!sheet || sheet !== s) { return; }
			if (res && res.success) {
				jobChanged(s.id, res.data.media);
				fillSheet(res.data, done || res.data.message || '');
				return;
			}
			el.disabled = false;
			var m = s.ov.querySelector('.zjobp-msg');
			if (m) { m.textContent = says(res); }
		});
	}

	/* A second press within a few seconds means it: the first only asks. */
	function armed(el, ask) {
		if (el.getAttribute('data-sure') === '1') { return true; }
		var was = el.textContent;
		el.setAttribute('data-sure', '1');
		el.textContent = ask;
		setTimeout(function () {
			if (el.getAttribute('data-sure') === '1' && !el.disabled) { el.removeAttribute('data-sure'); el.textContent = was; }
		}, 4000);
		return false;
	}

	/* ---- an opened Project ------------------------------------------------------------------------------------- */

	var drawn = null; // where the opened Project's photos are

	/* Draw a Project's photos into `el`. o: { id: the Project's id (text), readOnly }. */
	function drawProject(el, media, o, line) {
		if (!el || !media) { return; }
		o = o || {};
		var get = function (k) { var x = media[k]; return x && !Array.isArray(x) ? x : {}; };
		var on = get('linked'), rec = get('record'), near = get('near'), named = get('named'), docs = get('docs');
		var can = !!on.can_link && !o.readOnly;
		var lists = { linked: on.items || [], record: rec.items || [], near: near.items || [], named: named.items || [] };
		var add = function (m) { return can && m.can_add !== false ? button('add', word('add', 'Add'), { 'data-media': m.media_id, 'aria-label': word('addLong', 'Add to this project') }) : ''; };
		var note = function (t, more) { return t || more ? '<p class="zjobp-note">' + esc(t || '') + (more || '') + '</p>' : ''; };
		var part = function (title, items, list, acts, says, more) {
			if (!items.length && !says && !more) { return ''; }
			return '<div class="zjobp-part"><h5>' + esc(title) + '</h5>' + (items.length ? strip(items, list, acts) : '') + note(says, more) + '</div>';
		};
		var plus = function (n) { return n > 0 ? word('more', '%s more not shown here.', n) : ''; };
		var find = near.located === false && near.address && !o.readOnly ? ' ' + button('locate', word('locate', 'Find this address now')) : '';
		var html = '<p class="zjobp-msg" role="status" aria-live="polite" tabindex="-1">' + esc(line || '') + '</p>' +
			part(word('onProject', 'On this project'), lists.linked, 'linked', function (m) {
				return m.can_unlink && !o.readOnly ? button('unlink', word('off', 'Take off'), { 'data-media': m.media_id, 'data-project': m.project_id || o.id }, 'is-quiet') : '';
			}, on.unchecked ? on.reason : '') +
			part(word('fromJobs', 'From its jobs'), lists.record, 'record', null,
				[rec.reason, plus((rec.confirmed || 0) - lists.record.length), rec.suggested ? word('jobAsks', '%s more may be a job\'s: open the job\'s photos to say.', rec.suggested) : ''].filter(Boolean).join(' ')) +
			part(word('atAddress', 'At this address'), lists.near, 'near', add, [near.reason, plus(near.more)].filter(Boolean).join(' '), find) +
			part(word('named', 'Named after the customer'), lists.named, 'named', add, [lists.named.length || named.unchecked ? named.reason : '', plus(named.more)].filter(Boolean).join(' '));
		if ((docs.items || []).length || docs.unchecked) {
			html += '<div class="zjobp-part"><h5>' + esc(word('docs', 'Documents at this address')) + '</h5><ul class="zjobp-docs">' + (docs.items || []).map(function (d) {
				var name = d.title || d.kind || word('document', 'Document');
				return '<li>' + (safe(d.url) ? '<a href="' + esc(safe(d.url)) + '" target="_blank" rel="noopener">' + esc(name) + '</a>' : esc(name)) +
					' <span class="zjobp-who">' + esc([d.kind, when(d.captured_at), d.why].filter(Boolean).join(' \u00b7 ')) + '</span></li>';
			}).join('') + '</ul>' + note([docs.reason, plus(docs.more)].filter(Boolean).join(' ')) + '</div>';
		}
		el.classList.add('zjobp');
		el.innerHTML = '<h4>' + esc(word('photos', 'Photos')) + '</h4>' + html;
		drawn = el;
		el._ph = { id: String(o.id || ''), o: o, lists: lists };
		drawIcons();
		if (line) { focusOn(el.querySelector('.zjobp-msg')); }
		document.dispatchEvent(new CustomEvent('zjob_photos_drawn', { detail: { el: el, id: el._ph.id, media: media } })); // the drawings on them are asked for again (part-marks.js)
	}

	function readProject(el, line) {
		var p = el._ph;
		return post('zjob_project_photos', { project_id: p.id }).then(function (res) {
			if (res && res.success && el._ph === p && document.contains(el)) { drawProject(el, res.data.media, p.o, line); }
			return res;
		});
	}

	function projectAsk(el, btn, action, data, done) {
		btn.disabled = true;
		post(action, data).then(function (res) {
			var ok = res && res.success && !(res.data && res.data.located === false);
			if (ok) { readProject(el, done); return; }
			btn.disabled = false;
			var m = el.querySelector('.zjobp-msg');
			if (m) { m.textContent = res && res.success ? res.data.message : says(res); }
		});
	}

	/* Is someone in the middle of something that a new drawing would take away? */
	function busy() {
		return (!!sheet && document.contains(sheet.ov)) || !!document.querySelector('.zjobp-btn[data-sure="1"]');
	}

	/* ---- around a sign, a trailer or a walk ---------------------------------------------------------------------- */

	/* Draw "Photos taken here" for a marketing item ("signs:60") into `el`; nothing when it is not theirs to ask about. */
	function around(el, key) {
		if (!el) { return Promise.resolve(false); }
		el.classList.add('zjobp');
		return post('zjob_marketing_photos', { key: key }).then(function (res) {
			if (!res || !res.success) { el.innerHTML = ''; return false; }
			var d = res.data, items = d.items || [];
			var says = [d.reason, d.more > 0 ? word('more', '%s more not shown here.', d.more) : '',
				d.capped || d.cut ? word('notAll', 'Not every photo could be looked at.') : ''].filter(Boolean).join(' ');
			el.innerHTML = '<h4>' + esc(word('takenHere', 'Photos taken here')) + '</h4>' + (items.length ? strip(items, 'around') : '') + (says ? '<p class="zjobp-note">' + esc(says) + '</p>' : '');
			el._ph = { id: '', o: { readOnly: true }, lists: { around: items } };
			drawIcons();
			return true;
		});
	}

	/* ---- taps and keys ------------------------------------------------------------------------------------------ */

	document.addEventListener('click', function (e) {
		var el = e.target && e.target.closest ? e.target.closest('[data-ph]') : null;
		if (!el || el.disabled) { return; }
		var act = el.getAttribute('data-ph');
		var box = el.closest('.zjobp');
		var pro = box ? (box._ph ? box : null) : drawn; // a button outside any photos belongs to the opened Project
		var mid = parseInt(el.getAttribute('data-media'), 10) || 0;
		var job = parseInt(el.getAttribute('data-job'), 10) || 0;
		if (act === 'open') {
			var list = el.getAttribute('data-list');
			var lists = pro ? pro._ph.lists : (sheet && sheet.ov === box ? sheet.lists : { fresh: newest(box ? box.getAttribute('data-job') : 0) });
			if (view(lists[list] || [], parseInt(el.getAttribute('data-i'), 10) || 0)) { e.preventDefault(); }
			return;
		}
		if (act === 'close') { closeSheet(); return; }
		if (act === 'job') { openJob(job, { tab: el.getAttribute('data-tab') || 'photos', take: el.getAttribute('data-take') === '1', back: el }); return; }
		if (act === 'shoot') {
			var read = pro ? function () { return document.contains(pro) ? (busy() ? false : (readProject(pro), true)) : true; } : function () { readJob(job); return true; };
			if (!shoot(job, read)) {
				var m = box && box.querySelector('.zjobp-msg');
				if (m) { m.textContent = word('noCamera', 'The camera could not be opened here.'); }
			}
			return;
		}
		if (sheet && sheet.ov === box) {
			if (act === 'find') { sheetAsk('zjob_find_media', { id: sheet.id }, el); }
			if (act === 'yes') { sheetAsk('zjob_attach_media', { id: sheet.id, media_id: mid }, el, word('added', 'Added to this job.')); }
			if (act === 'no') { sheetAsk('zjob_detach_media', { id: sheet.id, media_id: mid }, el, word('notThis', 'Not this job\'s. It will not be offered again.')); }
			if (act === 'off' && armed(el, word('offSure', 'Take it off?'))) { sheetAsk('zjob_detach_media', { id: sheet.id, media_id: mid }, el, word('taken', 'Taken off this job.')); }
			return;
		}
		if (pro) {
			if (act === 'add') { projectAsk(pro, el, 'zjob_project_photo_link', { project_id: pro._ph.id, media_id: mid }, word('addedProject', 'Added to this project.')); }
			if (act === 'unlink' && armed(el, word('offSure', 'Take it off?'))) { projectAsk(pro, el, 'zjob_project_photo_link', { project_id: el.getAttribute('data-project'), media_id: mid, remove: 1 }, word('takenProject', 'Taken off this project.')); }
			if (act === 'locate') { projectAsk(pro, el, 'zjob_project_locate', { project_id: pro._ph.id }, word('located', 'Found.')); }
		}
	});

	document.addEventListener('keydown', function (e) {
		if (!sheet || sheet.hosted) { return; }
		var over = document.getElementById('zml-lb'); // the viewer is on top: its keys are its own
		if (over && window.getComputedStyle && window.getComputedStyle(over).display !== 'none') { return; }
		if (e.key === 'Escape') { closeSheet(); return; }
		if (e.key !== 'Tab') { return; }
		var can = Array.prototype.filter.call(sheet.ov.querySelectorAll('a[href], button'), function (x) { return !x.disabled; });
		var first = can[0], last = can[can.length - 1];
		if (!first) { return; }
		if (!sheet.ov.contains(document.activeElement)) { e.preventDefault(); focusOn(first); return; }
		if (e.shiftKey && document.activeElement === first) { e.preventDefault(); focusOn(last); } else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); focusOn(first); }
	});

	window.ZJOBPhotos = {
		jobButtons: jobButtons, shootButton: shootButton, openJob: openJob, jobPanel: jobPanel, closePanel: closeSheet, drawProject: drawProject, around: around,
		strip: function (photos) { return '<div class="zjobp">' + strip(photos || [], 'plain') + '</div>'; }, view: view, shoot: shoot, busy: busy
	};
})();
