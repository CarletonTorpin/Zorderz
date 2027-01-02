/**
 * Zorderz Jobs - Inline Dashboard Widget JS
 *
 * Vanilla JS (no jQuery), on the widget contract every app follows:
 *   - Idempotent init fired three ways: immediate (already in DOM),
 *     the SPA shell's `zdz_widgets_rendered` event, and DOMContentLoaded.
 *   - AJAX via fetch() + URLSearchParams against admin-ajax.php.
 *   - Server is authoritative: this UI only mirrors what the caller
 *     may do; every write is re-checked server-side and failures surface inline.
 *
 * It opens on My next, with how many steps wait on its chip; when none does, on Present.
 *
 * ONE PROJECT'S JOBS. openApp('jobs', { project_id: id }) shows that Project's jobs alone, whatever their bucket, with a line
 * that says so and "Show all jobs". The server decides which of them this person sees.
 *
 * WHAT TO DO THERE. With it, or with { bucket: 'present' } alone: set_time: a job's id, or 'first' for the first one without a
 * time, opens its time; finish: a job's id opens "Finish the job". Home and My next lead straight to the thing to do.
 *
 * Globals via wp_localize_script (zjobWidget):
 *   ajaxurl, nonce, version, canHandoff (bool), isLead (bool)
 *
 * @package Zorderz\Jobs
 */
(function () {
	'use strict';

	var STATUS = {
		open:          { label: 'Open',               cls: 'is-open' },
		in_progress:   { label: 'In progress',        cls: 'is-progress' },
		pending_close: { label: 'Awaiting close-out', cls: 'is-pending-close' },
		done:          { label: 'Done',               cls: 'is-done' },
		cancelled:     { label: 'Cancelled',          cls: 'is-cancelled' }
	};
	var COMPONENT = (window.zjobWidget && window.zjobWidget.components) ? window.zjobWidget.components : { service: 'Service', other: 'Other' };
	var ERRORS = {
		not_permitted:  'You do not have permission to assign jobs.',
		bad_assignee:   'Pick a valid specialist.',
		kiosk_forbidden:'Not available on the shared device.',
		create_failed:  'Could not save the job.',
		reassign_failed:'That change was not permitted.',
		status_failed:  'That change was not permitted.',
		not_logged_in:  'Please sign in again.',
		bad_time:       'Pick a valid date and time.',
		bad_request:    'Missing info for scheduling.',
		schedule_failed:'Could not set the time.',
		must_ask:       'Somebody else set this time. You can ask for another one.',
		unschedule_failed:'Could not clear the time.',
		scheduler_unavailable:'The Scheduler app is unavailable right now.',
		photos_required:  'Add at least one finish photo first.',
		bad_state:        'This job can no longer be completed.',
		bad_job:          'That job could not be found.',
		not_found:        'That job could not be found.',
		not_pending_close:'That job is not awaiting close-out.',
		two_party_required:'A second person is available - use Close out instead.',
		reason_required:  'Please write a reason to extend the deadline.',
		bad_eta:          'Pick a valid ETA signal.',
		duplicate:        'That photo was already uploaded - take a fresh one.',
		not_image:        'That file is not an image.',
		no_file:          'No photo received - try again.',
		upload_failed:    'The photo upload failed - try again.',
		save_failed:      'Could not save the photo - try again.',
		media_unavailable:'The photo library is unavailable right now.',
		moved:            'This job changed on another device. The list has been refreshed.'
	};

	function cfg() { return window.zjobWidget || {}; }
	/* Photos a finish needs: 0 where the business lets a job be finished without one. */
	function minPhotos() { var n = parseInt(cfg().minPhotos, 10); return n >= 0 ? n : 1; }

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}

	function humanErr(code) { return ERRORS[code] || (code ? String(code) : 'Something went wrong.'); }

	/** A quantity as somebody of this business writes it: "1.5", or "1,5" where the decimal mark is a comma. */
	function typed(n) { var K = window.ZDZ && window.ZDZ.ui; return K && K.typedNumber ? K.typedNumber(String(n)) : String(n); }

	/* A word the server sent in the person's language (zjobWidget.words), else the plain English one. `value` takes the place of %s. */
	function word(key, plain, value) {
		var w = cfg().words || {};
		var s = typeof w[key] === 'string' && w[key] !== '' ? w[key] : plain;
		return value === undefined ? s : s.replace('%s', String(value));
	}

	/* The same for a sentence with two of them: %1$s and %2$s. */
	function words(key, plain, a, b) { return word(key, plain).replace('%1$s', String(a)).replace('%2$s', String(b)); }

	/* tel: needs digits (keep a leading +). "(555) 555-0123" -> "5555550123". */
	function digits(s) { return String(s == null ? '' : s).replace(/[^\d+]/g, ''); }

	/* Deep-link an address to the native maps app for turn-by-turn directions.
	   Delegates to the ONE shared helper window.zdzMapsUrl() (theme
	   app.js) so the Apple/Google map-URL rule can't drift across surfaces; the
	   dossier wants DIRECTIONS (daddr / dir), so it passes { directions: true }.
	   Falls back to the same rule inline when the shared helper is not on the page.
	   Apple platforms (iPhone/iPad/Mac) -> Apple Maps daddr; everyone else ->
	   Google Maps dir/?api=1&destination. Empty address -> ''.
	   point: the address's own checked place ({ lat, lng }, r.map), so the route ends at the house. */
	function mapsHref(addr, point) {
		if (typeof window !== 'undefined' && typeof window.zdzMapsUrl === 'function') {
			return window.zdzMapsUrl(addr, { directions: true, point: point || null });
		}
		var q = encodeURIComponent(String(addr == null ? '' : addr).trim());
		if (!q) { return ''; }
		var ua = navigator.userAgent || '';
		var isApple = /iPhone|iPad|iPod|Macintosh/i.test(ua);
		return isApple
			? 'https://maps.apple.com/?daddr=' + q
			: 'https://www.google.com/maps/dir/?api=1&destination=' + q;
	}

	/* ---- scheduling helpers ---------------------------------------------- */
	/* Parse a MySQL UTC datetime ("2026-07-16 16:00:00") into a Date. */
	function parseUtc(mysqlUtc) {
		if (!mysqlUtc) { return null; }
		var s = String(mysqlUtc).trim().replace(' ', 'T');
		if (!/[zZ]|[+\-]\d\d:?\d\d$/.test(s)) { s += 'Z'; }
		var d = new Date(s);
		return isNaN(d.getTime()) ? null : d;
	}
	/* This device's own clock as the media library keeps a photo's time, like the time in a camera's file: "2026-07-16 11:00:00". */
	function wallClock(d) {
		function two(n) { return ('0' + n).slice(-2); }
		return d.getFullYear() + '-' + two(d.getMonth() + 1) + '-' + two(d.getDate()) + ' ' + two(d.getHours()) + ':' + two(d.getMinutes()) + ':' + two(d.getSeconds());
	}
	/* The clock as the business writes it (the Locale settings, zdzData.l10n), where the page knows it. */
	function clocked(o) {
		var x = (window.zdzData && window.zdzData.l10n) || {};
		if (typeof x.hour12 === 'boolean') { o.hour12 = x.hour12; }
		return o;
	}
	/* Friendly wall-clock in the job's tz, e.g. "Thu Jul 16, 9:00 AM". */
	function fmtWhen(utc, tz) {
		var d = parseUtc(utc);
		if (!d) { return ''; }
		try {
			var opts = clocked({ weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
			if (tz) { opts.timeZone = tz; }
			return new Intl.DateTimeFormat(undefined, opts).format(d);
		} catch (e) { return d.toLocaleString(); }
	}
	/* Short local clock, e.g. "9:05 AM" (for the ETA chip). */
	function fmtClock(utc, tz) {
		var d = parseUtc(utc);
		if (!d) { return ''; }
		var how = clocked({ hour: 'numeric', minute: '2-digit' });
		try { return new Intl.DateTimeFormat(undefined, Object.assign({}, how, tz ? { timeZone: tz } : {})).format(d); }
		catch (e) { return new Intl.DateTimeFormat(undefined, how).format(d); }
	}
	/* UTC -> a datetime-local input value ("YYYY-MM-DDTHH:mm") in the job's tz. */
	function toLocalInput(utc, tz) {
		var d = parseUtc(utc);
		if (!d) { return ''; }
		try {
			var opts = { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hour12: false };
			if (tz) { opts.timeZone = tz; }
			var p = {};
			new Intl.DateTimeFormat('en-CA', opts).formatToParts(d).forEach(function (x) { p[x.type] = x.value; });
			if (!p.year) { return ''; }
			var hh = (p.hour === '24') ? '00' : p.hour; // some engines emit 24
			return p.year + '-' + p.month + '-' + p.day + 'T' + hh + ':' + p.minute;
		} catch (e) { return ''; }
	}
	/* A sensible default when opening the picker on an unscheduled job: next hour,
	   in the BROWSER's local tz (the admin will adjust as needed). */
	function defaultLocalInput() {
		var d = new Date(Date.now() + 3600 * 1000), early = d.getHours() < 7;
		d.setMinutes(0, 0, 0);
		if (early || d.getHours() > 18) {   // nobody plans a job for the night: the next morning
			if (!early) { d.setDate(d.getDate() + 1); }
			d.setHours(8);
		}
		var p = function (n) { return String(n).length < 2 ? '0' + n : '' + n; };
		return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + 'T' + p(d.getHours()) + ':' + p(d.getMinutes());
	}
	/* Due-soon / overdue flag for an active scheduled job. */
	function dueFlag(utc, status) {
		if (status === 'done' || status === 'cancelled' || status === 'pending_close') { return null; }   // the work is done, or off
		var d = parseUtc(utc);
		if (!d) { return null; }
		var diff = d.getTime() - Date.now();
		if (diff < 0) { return { cls: 'over', label: 'Overdue' }; }
		if (solo()) { return null; }   // one person's card stands under its day
		if (diff < 24 * 3600 * 1000) { return { cls: 'soon', label: 'Due soon' }; }
		return null;
	}

	function drawIcons() {
		if (window.lucide && typeof window.lucide.createIcons === 'function') {
			try { window.lucide.createIcons(); } catch (e) { /* non-fatal */ }
		}
	}

	/* POST an admin-ajax action; resolves the parsed JSON envelope. */
	function post(action, data) {
		var body = new URLSearchParams();
		body.set('action', action);
		body.set('nonce', cfg().nonce || '');
		if (data) {
			Object.keys(data).forEach(function (k) {
				var v = data[k];
				if (v !== undefined && v !== null) { body.set(k, v); }
			});
		}
		return fetch(cfg().ajaxurl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'X-Requested-With': 'XMLHttpRequest' },
			body: body
		}).then(function (r) {
			return r.json().catch(function () { return { success: false, data: { message: 'bad_response' } }; });
		});
	}

	/* ---- init ------------------------------------------------------------ */
	function initWidget() {
		var root = document.getElementById('zjob-widget');
		if (!root || root.dataset.tsjInited) { return; }
		root.dataset.tsjInited = '1';

		// One delegated click handler for tabs, chips, and item actions.
		root.addEventListener('click', function (e) {
			var tab = e.target.closest('.zjob-w-tab');
			if (tab && root.contains(tab)) { switchTab(root, tab.getAttribute('data-tab')); return; }

			var chip = e.target.closest('.zjob-chip');
			if (chip && root.contains(chip)) { setFilter(root, chip); return; }

			var act = e.target.closest('[data-act]');
			if (act && root.contains(act)) { handleAct(root, act); return; }
		});

		var createBtn = root.querySelector('#zjob-create');
		if (createBtn) { createBtn.addEventListener('click', function () { doCreate(root); }); }

		if (root.getAttribute('data-can-handoff') === '1') { loadAssignees(root); }
		if (wanted) { focusProject(root, wanted); }
		else if (listed) { pickChip(root, 'present'); loadList(root, 'present'); }
		else {
			(window.zdzWhenShown || function (el, fn) { fn(); })(root, function () {
				if (asked) { return; }   // a link opened the app on a list of its own
				if (currentFilter(root) === 'next') { loadNext(root, true); } else { loadList(root, currentFilter(root)); }
			});
		}
		drawIcons();

		// A job changed on another device should not wait for a manual refresh: reload
		// quietly when the app comes back to the front, and once a minute while it is
		// in front (never while a form on the list is open).
		document.addEventListener('visibilitychange', function () {
			if (document.visibilityState === 'visible') { quietRefresh(root); }
		});
		setInterval(function () {
			if (document.visibilityState === 'visible') { quietRefresh(root); }
		}, 60000);
		// A job's photos changed (the camera closed, or somebody said Yes or No): its card shows it now.
		document.addEventListener('zjob_job_photos', function () { quietRefresh(root); });
	}

	/* Reload the list without the loading placeholder, unless someone is mid-edit or reading a code. */
	function quietRefresh(root) {
		if (!asked || !root || !document.body.contains(root)) { return; }   // not opened yet: there is nothing to bring up to date
		var editing = root.querySelector('.zjob-sched-form:not([hidden]), .zjob-ask-no:not([hidden]), .zjob-ext-form:not([hidden]), .zjob-att-form:not([hidden])');
		if (editing || root.querySelector('.zdz-sealed-code.is-open, .zdz-sealed-show[aria-busy="true"]')) { return; } // or a code is being read
		var listEl = root.querySelector('#zjob-list');
		if (!listEl) { return; }
		var turn = asked; // a list asked for meanwhile wins
		if (currentFilter(root) === 'next' && !focused(root)) {
			if (window.ZJOBMyNext) {
				post('zjob_my_next', {}).then(function (res) {
					if (!res || !res.success || turn !== asked) { return; }
					chipCount(root, 'next', window.ZJOBMyNext.count(res.data));
					window.ZJOBMyNext.render(listEl, res.data);
				}).catch(function () { /* quiet: the next refresh tries again */ });
			}
			return;
		}
		post('zjob_list', wantedList(root, currentFilter(root))).then(function (res) {
			if (res && res.success && turn === asked) { drawList(root, res.data); }
		}).catch(function () { /* quiet: the next refresh tries again */ });
	}

	function switchTab(root, name) {
		root.querySelectorAll('.zjob-w-tab').forEach(function (t) {
			t.classList.toggle('is-active', t.getAttribute('data-tab') === name);
		});
		root.querySelectorAll('.zjob-w-panel').forEach(function (p) {
			p.classList.toggle('is-active', p.getAttribute('data-panel') === name);
		});
	}

	function currentFilter(root) {
		var a = root.querySelector('.zjob-chip.is-active');
		return a ? (a.getAttribute('data-bucket') || 'present') : 'present';
	}

	function hasChip(root, bucket) { return !!root.querySelector('.zjob-chip[data-bucket="' + bucket + '"]'); }

	function pickChip(root, bucket) {
		root.querySelectorAll('.zjob-chip').forEach(function (c) { c.classList.toggle('is-active', c.getAttribute('data-bucket') === bucket); });
	}

	function setFilter(root, chip) {
		var bucket = chip.getAttribute('data-bucket') || 'present';
		todo = null;
		pickChip(root, bucket);
		loadList(root, bucket);
	}

	/* A number on a chip: the steps waiting (My next), the jobs waiting for this person to close them (Present). */
	function chipCount(root, bucket, count) {
		var chip = root.querySelector('.zjob-chip[data-bucket="' + bucket + '"]');
		if (!chip) { return; }
		count = parseInt(count, 10) || 0;
		var b = chip.querySelector('.zjob-chip-count');
		if (count > 0) {
			if (!b) { b = document.createElement('span'); b.className = 'zjob-chip-count'; chip.appendChild(b); }
			b.textContent = String(count);
		} else if (b) {
			b.parentNode.removeChild(b);
		}
	}

	/* ---- one Project's jobs ----------------------------------------------- */
	var wanted = ''; // a Project asked for before this widget was on the page

	function focused(root) { return root.getAttribute('data-project') || ''; }

	/* Show one Project's jobs ('' for all jobs again). Its id is text. */
	function focusProject(root, id) {
		wanted = '';
		if (id) { root.setAttribute('data-project', id); } else { root.removeAttribute('data-project'); }
		switchTab(root, 'list');
		if (currentFilter(root) === 'next') { pickChip(root, 'present'); } // a Project's jobs are a list of jobs, and so is what comes after them
		loadList(root, currentFilter(root));
	}

	/* The line over the list: which Project's jobs these are, or whose. The chips do nothing to one Project's jobs, so they are away. */
	function drawAbove(root, data) {
		var one = focused(root), box = root.querySelector('#zjob-focus'), whose = root.querySelector('#zjob-scope'), chips = root.querySelector('.zjob-w-filters');
		if (chips) { chips.hidden = !!one; }
		if (box) {
			var p = (data && data.project) || null;
			var name = p ? (solo() && p.name ? [p.name] : [p.code, p.name]).filter(Boolean).join(' \u00b7 ') : '';
			box.hidden = !one;
			box.querySelector('.zjob-focus-txt').textContent = word('showing', 'Showing the jobs of %s', name || word('aProject', 'one project'));
		}
		if (whose) {
			whose.textContent = (!one && !solo() && data && data.scope) || '';
			whose.hidden = !whose.textContent;
		}
	}

	document.addEventListener('zdz_app_launch', function (e) {
		var d = (e && e.detail) || {}, o = d.options || {}, id = String(o.project_id || ''), list = o.bucket === 'present' || !!o.job || !!id;
		if (d.appId !== 'jobs' || !list) { return; }
		var root = document.getElementById('zjob-widget');
		if (root && !hasChip(root, 'present')) { return; } // My next alone (Privacy View): no list of jobs here
		looked = [];
		todo = o.set_time || o.finish || o.job ? { time: String(o.set_time || ''), finish: parseInt(o.finish, 10) || 0, job: parseInt(o.job, 10) || 0 } : null;
		if (!root || !root.dataset.tsjInited) { wanted = id; listed = true; initWidget(); return; } // shown as the widget starts
		if (!id) { pickChip(root, 'present'); }
		focusProject(root, id);
	});

	/* What somebody came here to do, once their list is there: set a time, or finish a job. Done once. */
	var todo = null, listed = false;
	function begin(root) {
		var t = todo;
		todo = null;
		if (!t) { return; }
		if (t.time && books()) {
			var none = root.querySelector('.zjob-sched-edit.is-set-time');
			window.ZJOBBook.when(t.time === 'first' ? parseInt(none ? none.getAttribute('data-id') : 0, 10) || 0 : parseInt(t.time, 10) || 0);
			return;
		}
		var form = t.time ? root.querySelector(t.time === 'first' ? '.zjob-sched-form[data-cur=""]:not(.zjob-ask-form)' : '.zjob-sched-form[data-id="' + (parseInt(t.time, 10) || 0) + '"]') : null;
		if (form) {
			schedEdit(root, form.getAttribute('data-id'), true);
			var card = form.closest('.zjob-item');
			if (card && card.scrollIntoView) { card.scrollIntoView({ block: 'nearest' }); }
		} else if (t.finish && root.querySelector('[data-act="complete"][data-id="' + t.finish + '"]')) {
			openComplete(root, t.finish);
		} else if (t.job) { show(root, t.job); }
	}

	/* The card of one job, in front. It may stand under "Later" or "Done": each of them is asked for once. On none: today's list. */
	var looked = [];
	function show(root, id) {
		var card = root.querySelector('.zjob-item[data-id="' + id + '"]'), here = currentFilter(root), next;
		if (card) { looked = []; if (card.scrollIntoView) { card.scrollIntoView({ block: 'start' }); } return; }
		looked.push(here);
		next = focused(root) ? '' : ['present', 'future', 'past'].filter(function (b) { return looked.indexOf(b) < 0 && hasChip(root, b); })[0];
		if (next) { todo = { time: '', finish: 0, job: id }; } else { looked = []; next = focused(root) || here === 'present' ? '' : 'present'; }
		if (next) { pickChip(root, next); loadList(root, next); }
	}

	/* ---- list ------------------------------------------------------------ */
	var asked = 0; // the list asked for last: an answer to an earlier one is not drawn over it

	function wantedList(root, bucket) { return focused(root) ? { project_id: focused(root) } : { bucket: bucket || 'present' }; }

	/* ready: the same list, asked for already. */
	function loadList(root, bucket, ready) {
		var listEl = root.querySelector('#zjob-list');
		if (!listEl) { return; }
		if (bucket === 'next' && !focused(root)) { loadNext(root, false); return; }
		var turn = ++asked;
		drawAbove(root, null);
		listEl.innerHTML = '<div class="zjob-empty zjob-loading">Loading&hellip;</div>';
		(ready || post('zjob_list', wantedList(root, bucket))).then(function (res) {
			if (turn !== asked) { return; }
			if (!res || !res.success) {
				listEl.innerHTML = '<div class="zjob-empty">Could not load jobs.</div>';
				return;
			}
			drawList(root, res.data);
		}).catch(function () {
			if (turn === asked) { listEl.innerHTML = '<div class="zjob-empty">Could not load jobs.</div>'; }
		});
	}

	function drawList(root, data) {
		drawAbove(root, data);
		renderList(root, (data && data.jobs) || []);
		chipCount(root, 'present', data ? data.pending_close_count : 0);
		begin(root);
	}

	/* My next. `first`: the widget has just opened, so with nothing waiting it goes on to Present, asked for at the same
	   time so that nobody waits for one answer after the other. */
	function loadNext(root, first) {
		var listEl = root.querySelector('#zjob-list');
		if (!listEl || !window.ZJOBMyNext) { return; }
		var turn = ++asked;
		var present = first && hasChip(root, 'present') ? post('zjob_list', { bucket: 'present' }) : null;
		if (present) {
			present.then(function (res) { if (res && res.success && res.data) { chipCount(root, 'present', res.data.pending_close_count); } }).catch(function () { /* said when the list is drawn */ });
		}
		drawAbove(root, null);
		window.ZJOBMyNext.load(listEl, post, function (data) {
			var n = window.ZJOBMyNext.count(data);
			chipCount(root, 'next', n);
			if (turn !== asked) { return false; }
			if (present && !n) { pickChip(root, 'present'); loadList(root, 'present', present); return false; }
			return true;
		});
	}

	/* The day of a moment, as a count of days, on the clock its hour is shown in (fmtWhen): the job's, else this phone's. */
	function dayNo(d, tz) {
		var p = { year: d.getFullYear(), month: d.getMonth() + 1, day: d.getDate() };
		if (tz) {
			try {
				new Intl.DateTimeFormat('en-US', { timeZone: tz, year: 'numeric', month: 'numeric', day: 'numeric' }).formatToParts(d)
					.forEach(function (x) { if (x.type in p) { p[x.type] = +x.value; } });
			} catch (e) { /* a zone this browser does not know: the phone's day */ }
		}
		return Date.UTC(p.year, p.month - 1, p.day) / 86400000;
	}
	/* Worker inbox: which day-bucket a job belongs to. */
	function jobDayGroup(r) {
		if (r.status === 'cancelled') { return { o: 10, key: 'cancelled', label: word('cancelled', 'Cancelled') }; } // work that is off is not work that is done
		if (r.status === 'done' && solo() && parseInt(r.to_bill, 10) > 0) { return { o: 4.5, key: 'tobill', label: word('toBill', 'Finished, no invoice yet') }; }
		if (r.status === 'done') { return { o: 9, key: 'done', label: 'Completed' }; }
		if (r.status === 'pending_close') { return { o: 5, key: 'closeout', label: 'Awaiting close-out' }; }
		var scheduled = parseInt(r.scheduled_appt_id || 0, 10) > 0 && r.scheduled_start_utc;
		var d = scheduled ? parseUtc(r.scheduled_start_utc) : null;
		if (!d) { return { o: 8, key: 'unsched', label: 'Not scheduled' }; }
		var diff = dayNo(d, r.scheduled_tz) - dayNo(new Date(), r.scheduled_tz);
		if (diff < 0) { return { o: 0, key: 'overdue', label: 'Overdue' }; }
		if (diff === 0) { return { o: 1, key: 'today', label: 'Today' }; }
		if (diff === 1) { return { o: 2, key: 'tomorrow', label: 'Tomorrow' }; }
		if (diff <= 7) { return { o: 3, key: 'week', label: 'This week' }; }
		return { o: 4, key: 'later', label: 'Later' };
	}
	function schedMs(r) {
		var d = (parseInt(r.scheduled_appt_id || 0, 10) > 0) ? parseUtc(r.scheduled_start_utc) : null;
		return d ? d.getTime() : 0;
	}

	function renderList(root, rows) {
		var listEl = root.querySelector('#zjob-list');
		if (!listEl) { return; }
		if (!rows.length) {
			listEl.innerHTML = '<div class="zjob-empty">' + (focused(root) ? esc(word('noneHere', 'No jobs of this project that you can open.')) : (solo() ? esc(word('none_' + currentFilter(root), 'Nothing here.')) : 'Nothing here; you&rsquo;re all caught up')) + '</div>';
			return;
		}
		var isLead = root.getAttribute('data-is-lead') === '1';
		// Group by scheduled day (Today near the top), sorted by scheduled time within each group.
		var groups = {};
		rows.forEach(function (r) {
			var g = jobDayGroup(r);
			if (!groups[g.key]) { groups[g.key] = { o: g.o, label: g.label, rows: [] }; }
			groups[g.key].rows.push(r);
		});
		var ordered = Object.keys(groups).map(function (k) { return groups[k]; }).sort(function (a, b) { return a.o - b.o; });
		ordered.forEach(function (g) {
			g.rows.sort(function (a, b) {
				var ta = schedMs(a), tb = schedMs(b);
				if (ta && tb) { return ta - tb; }
				if (ta) { return -1; }
				if (tb) { return 1; }
				return (parseInt(b.id, 10) || 0) - (parseInt(a.id, 10) || 0);
			});
		});
		listEl.innerHTML = ordered.map(function (g) {
			return '<div class="zjob-group-head">' + esc(g.label) +
				'<span class="zjob-group-count">' + g.rows.length + '</span></div>' +
				g.rows.map(function (r) { return itemHtml(r, isLead); }).join('');
		}).join('');
		drawIcons();
	}

	function statusBtn(id, status, label, icon, variant, from) {
		return '<button class="zjob-mini' + (variant ? ' zjob-mini-' + variant : '') + '"' +
			' data-act="status" data-id="' + id + '" data-status="' + status + '"' +
			(from ? ' data-from="' + esc(from) + '"' : '') + '>' +
			'<i data-lucide="' + icon + '"></i><span>' + label + '</span></button>';
	}

	/* One person runs everything here (single-operator mode): they start and finish a job; nobody is told, nobody signs it off. */
	function solo() { var s = cfg().solo; return s === true || s === 1 || s === '1'; }

	/* The worker completes THEIR part through the photo-gated capture flow
	   (not a plain status flip). Shown only on their own active job. */
	function completeBtn(id, later) {
		return '<button class="zjob-mini' + (later ? '' : ' zjob-mini-primary') + '" data-act="complete" data-id="' + parseInt(id, 10) + '">' +
			'<i data-lucide="camera"></i><span>' + (solo() ? 'Finish the job' : 'Mark my part complete') + '</span></button>';
	}

	/* The originator's close-out button (only where can_close). */
	function closeBtn(id) {
		return '<button class="zjob-mini zjob-mini-primary" data-act="close" data-id="' + parseInt(id, 10) + '">' +
			'<i data-lucide="check-check"></i><span>Close out</span></button>';
	}

	/* Worker inbox: ETA taps on the worker's own active job. "On my way" doubles as the
	   auto-start (open -> in_progress). "Running late" flags the dispatcher. */
	function etaBtn(id, type) {
		if (type === 'on_my_way') {
			return '<button class="zjob-mini zjob-mini-primary" data-act="eta" data-id="' + parseInt(id, 10) + '" data-eta="on_my_way">' +
				'<i data-lucide="navigation"></i><span>On my way</span></button>';
		}
		return '<button class="zjob-mini zjob-mini-warn" data-act="eta" data-id="' + parseInt(id, 10) + '" data-eta="running_late">' +
			'<i data-lucide="clock"></i><span>Running late</span></button>';
	}

	/* The ETA chip a dispatcher/viewer sees on the card (on-the-way / running-late + when). */
	function etaChipHtml(r) {
		if (r.eta_status !== 'on_my_way' && r.eta_status !== 'running_late') { return ''; }
		if (r.status !== 'open' && r.status !== 'in_progress') { return ''; }   // they have been there
		var when = fmtClock(r.eta_at, r.scheduled_tz || cfg().tz);
		var late = (r.eta_status === 'running_late');
		return '<div class="zjob-eta-chip ' + (late ? 'is-late' : 'is-otw') + '">' +
			'<i data-lucide="' + (late ? 'clock' : 'navigation') + '"></i>' +
			(late ? 'Running late' : 'On the way') +
			(when ? ' <span class="zjob-eta-when">&middot; ' + esc(when) + '</span>' : '') +
			'</div>';
	}

	/* Auto-close countdown from close_deadline: {cls,label} or null. Neutral when far
	   out, warning within closeSoonDays, danger once due. */
	function autoCloseFlag(deadline) {
		var d = parseUtc(deadline);
		if (!d) { return null; }
		var days = Math.ceil((d.getTime() - Date.now()) / 86400000);
		var soon = parseInt(cfg().closeSoonDays, 10) || 7;
		if (days <= 0) { return { cls: 'over', label: 'Auto-closing' }; }
		return { cls: (days <= soon) ? 'soon' : 'ok', label: 'Auto-closes in ' + days + ' day' + (days === 1 ? '' : 's') };
	}

	/* The originator's "extend the deadline" button (pending_close, can_close). */
	function extendBtn(id) {
		return '<button class="zjob-mini" data-act="extend" data-id="' + parseInt(id, 10) + '">' +
			'<i data-lucide="calendar-plus"></i><span>Extend</span></button>';
	}

	/* Inline extend form: a REQUIRED written reason + a days field (default 60). */
	function extendForm(id) {
		var d = parseInt(cfg().closeMaxDays, 10) || 60;
		return '<div class="zjob-ext-form" data-id="' + parseInt(id, 10) + '" hidden>' +
				'<label class="zjob-ext-label">Push out the auto-close deadline. A written reason is required.</label>' +
				'<textarea class="zjob-ext-reason" rows="2" placeholder="Why does this need more time? (required)"></textarea>' +
				'<div class="zjob-ext-row">' +
					'<label class="zjob-ext-days-l">Days<input type="number" class="zjob-ext-days" min="1" max="3650" value="' + d + '" inputmode="numeric" /></label>' +
					'<button class="zjob-mini zjob-mini-primary" data-act="extend-save" data-id="' + parseInt(id, 10) + '"><i data-lucide="check"></i><span>Extend</span></button>' +
					'<button class="zjob-mini" data-act="extend-cancel" data-id="' + parseInt(id, 10) + '"><span>Cancel</span></button>' +
				'</div>' +
				'<span class="zjob-ext-msg" aria-live="polite"></span>' +
			'</div>';
	}

	/* Safety floor: a SOLO operator (no distinct second party) closes their own job
	   with a RECORDED single-party attestation. Recorded as single_party_attested,
	   never laundered into two_party. Shown only when the server says can_self_attest. */
	function selfAttestBtn(id) {
		return '<button class="zjob-mini zjob-mini-primary" data-act="attest" data-id="' + parseInt(id, 10) + '">' +
			'<i data-lucide="user-check"></i><span>Close it myself</span></button>';
	}

	/* Inline attestation form: a REQUIRED written statement (the server rejects an
	   empty reason). The copy makes clear this is a solo close, not a two-party sign-off. */
	function attestForm(id) {
		return '<div class="zjob-att-form" data-id="' + parseInt(id, 10) + '" hidden>' +
				'<label class="zjob-att-label">Nobody else is here to sign off. Write one line that says the work is done. It is kept with the job as your own word, not as a sign-off by two.</label>' +
				'<textarea class="zjob-att-reason" rows="2" placeholder="For example: finished on site, the customer has seen it."></textarea>' +
				'<div class="zjob-att-row">' +
					'<button class="zjob-mini zjob-mini-primary" data-act="attest-save" data-id="' + parseInt(id, 10) + '"><i data-lucide="check"></i><span>Close the job</span></button>' +
					'<button class="zjob-mini" data-act="attest-cancel" data-id="' + parseInt(id, 10) + '"><span>Cancel</span></button>' +
				'</div>' +
				'<span class="zjob-att-msg" aria-live="polite"></span>' +
			'</div>';
	}

	/* Once the worker has submitted, show their finish photos + the location badge.
	   Photos open full-size via the login-free token URL (clickable from anywhere). */
	function finishHtml(r) {
		if (r.status !== 'pending_close' && r.status !== 'done') { return ''; }
		var photos = Array.isArray(r.finish_photos) ? r.finish_photos : [];
		var self = solo() && r.status === 'done';   // nobody checks on somebody who works alone: the photos, and no word about proof
		if (self && !photos.length) { return ''; }
		var thumbs = photos.map(function (p) {
			var full = esc(p.url || '');
			var th   = esc(p.thumb_url || p.url || '');
			return '<a class="zjob-fp" href="' + full + '" target="_blank" rel="noopener">' +
				'<img src="' + th + '" alt="Finish photo" loading="lazy" /></a>';
		}).join('');
		var verified = (r.finish_verified === true || r.finish_verified === 1 || r.finish_verified === '1');
		var when = r.worker_done_at ? fmtWhen(r.worker_done_at, null) : '';
		var badge = '<span class="zjob-fp-badge ' + (verified ? 'is-ok' : 'is-warn') + '">' +
			'<i data-lucide="' + (verified ? 'map-pin' : 'map-pin-off') + '"></i>' +
			(verified ? 'Location verified' : 'Location unverified') + '</span>';
		var none = r.no_photo ? '<span class="zjob-fp-badge is-warn"><i data-lucide="camera-off"></i>' + esc((cfg().words || {}).noPhoto || 'Finished without a photo') + '</span>' : '';
		var label = (r.status === 'done') ? (r.no_photo ? 'Finish' : 'Finish photos') : ('Submitted' + (when ? ' &middot; ' + esc(when) : ''));
		var head = '<div class="zjob-fp-head"><i data-lucide="camera"></i><span>' + label + '</span>' + (self ? '' : none + badge) + '</div>';
		var strip = thumbs ? '<div class="zjob-fp-strip">' + thumbs + '</div>' : '';
		var note = '';
		if (r.status === 'pending_close') {
			var af = autoCloseFlag(r.close_deadline);
			var flag = af ? ' <span class="zjob-sla-flag is-' + af.cls + '">' + esc(af.label) + '</span>' : '';
			var extc = parseInt(r.close_extended_count, 10) || 0;
			var ext = extc > 0 ? ' <span class="zjob-ext-badge">Extended ' + extc + '&times;</span>' : '';
			var alone = r.can_self_attest === true || r.can_self_attest === 1 || r.can_self_attest === '1'; // nobody else is there to close it
			note = '<div class="zjob-fp-note">' + (alone ? 'Finished. Close it when nothing is left to do.' : 'Awaiting originator close-out.') + flag + ext + '</div>';
		} else if (r.status === 'done' && r.closed_by_name && !self) {
			note = '<div class="zjob-fp-note">Closed out by ' + esc(r.closed_by_name) + '.</div>';
		}
		return '<div class="zjob-finish">' + head + strip + note + '</div>';
	}

	/* The (initially hidden) date/time editor for a job. isReschedule and canClear =>
	   a Clear button is offered (the visit booked for a whole project is taken off in
	   the Schedule). data-cur carries the current time as a datetime-local
	   value so the picker opens on it. */
	function schedForm(id, curLocal, isReschedule, canClear) {
		return '<div class="zjob-sched-form" data-id="' + parseInt(id, 10) + '" data-cur="' + esc(curLocal || '') + '" hidden>' +
				'<input type="datetime-local" class="zjob-sched-input" aria-label="Job date and time" />' +
				'<div class="zjob-sched-factions">' +
					'<button class="zjob-mini zjob-mini-primary" data-act="sched-save" data-id="' + parseInt(id, 10) + '">' +
						'<i data-lucide="check"></i><span>' + (isReschedule ? 'Save time' : 'Schedule') + '</span></button>' +
					'<button class="zjob-mini" data-act="sched-cancel" data-id="' + parseInt(id, 10) + '"><span>Cancel</span></button>' +
					(isReschedule && canClear ? '<button class="zjob-mini zjob-mini-ghost" data-act="sched-clear" data-id="' + parseInt(id, 10) + '"><i data-lucide="x"></i><span>Clear</span></button>' : '') +
				'</div>' +
			'</div>';
	}

	/* Somebody else set this job's time: whoever does the job asks for another one, with the time they would like and a word
	   why. It stays until somebody in charge says yes (ZJOB_Set_Time; the Schedule keeps the ask and shows it, too). */
	function askForm(id, curLocal) {
		id = parseInt(id, 10);
		return '<div class="zjob-sched-form zjob-ask-form" data-id="' + id + '" data-cur="' + esc(curLocal || '') + '" hidden>' +
				'<input type="datetime-local" class="zjob-sched-input" aria-label="' + esc(word('askTime', 'The time you would like')) + '" />' +
				'<input type="text" class="zjob-sched-input zjob-ask-why" maxlength="300" placeholder="' + esc(word('askWhy', 'Why (optional)')) + '" aria-label="' + esc(word('askWhy', 'Why (optional)')) + '" />' +
				'<p class="zjob-ask-err" role="alert" hidden></p>' +
				'<div class="zjob-sched-factions">' +
					'<button class="zjob-mini zjob-mini-primary" data-act="ask-send" data-id="' + id + '"><i data-lucide="send"></i><span>' + esc(word('ask', 'Ask')) + '</span></button>' +
					'<button class="zjob-mini" data-act="sched-cancel" data-id="' + id + '"><span>' + esc(word('cancel', 'Cancel')) + '</span></button>' +
				'</div>' +
			'</div>';
	}

	/* The open ask: their own, with "Take it back", or one this person may answer, with Yes and No. */
	function askHtml(r) {
		var a = r.ask && typeof r.ask === 'object' ? r.ask : null;
		if (!a) { return ''; }
		var off = a.kind === 'cancel', was = (a.was && a.was.label) || '', want = (a.wants && a.wants.label) || '', who = a.who || word('somebody', 'Somebody');
		var data = ' data-id="' + parseInt(r.id, 10) + '" data-ask="' + parseInt(a.id, 10) + '"';
		var why = esc(word('askNoWhy', 'Why not (optional)'));
		var head = a.mine ? (off ? word('youAskOff', 'You asked to have this taken off the calendar') : word('youAsk', 'You asked for %s', want))
			: (off ? word('asksOff', '%s asks to have this taken off the calendar', who) : words('asks', '%1$s asks for %2$s', who, want));
		var sub = a.mine ? word('askStays', 'Until somebody says yes, it stays at %s.', was) : (off ? was : word('askInstead', 'Instead of %s', was));
		return '<div class="zjob-ask' + (a.can_answer ? ' is-yours' : '') + '"' + data + '>' +
				'<p class="zjob-ask-head">' + esc(head) + '</p>' +
				'<p>' + esc(sub) + '</p>' +
				(a.note && !a.mine ? '<p class="zjob-ask-word">\u201c' + esc(a.note) + '\u201d</p>' : '') +
				'<p class="zjob-ask-err" role="alert" hidden></p>' +
				(a.can_answer ? '<div class="zjob-sched-factions zjob-ask-yesno">' +
						'<button class="zjob-mini zjob-mini-primary" data-act="ask-yes"' + data + '><i data-lucide="check"></i><span>' + esc(word('yes', 'Yes')) + '</span></button>' +
						'<button class="zjob-mini" data-act="ask-no"' + data + '><i data-lucide="x"></i><span>' + esc(word('no', 'No')) + '</span></button>' +
					'</div>' +
					'<div class="zjob-ask-no" hidden>' +
						'<input type="text" class="zjob-sched-input" maxlength="300" placeholder="' + why + '" aria-label="' + why + '" />' +
						'<button class="zjob-mini zjob-mini-primary" data-act="ask-no-go"' + data + '><span>' + esc(word('sayNo', 'Say no')) + '</span></button>' +
						'<button class="zjob-mini" data-act="ask-no-back"' + data + '><span>' + esc(word('back', 'Back')) + '</span></button>' +
					'</div>' : '') +
				(a.mine ? '<div class="zjob-sched-factions"><button class="zjob-mini" data-act="ask-back"' + data + '><i data-lucide="undo-2"></i><span>' + esc(word('askBack', 'Take it back')) + '</span></button></div>' : '') +
			'</div>';
	}

	/* Whoever works alone sets a time as they book a visit: in the same sheet, with the same questions (book.js). */
	function books() { return solo() && !!(window.ZJOBBook && window.ZJOBBook.when); }
	function over(r) { return r.status === 'done' || r.status === 'cancelled'; }   // there is nothing left to move

	/* The schedule block: a "when" chip once scheduled, and whose the time is: Edit for whoever may set it, "Ask for another
	   time" for whoever does the job when somebody else did. The server says which (can_schedule, asks). */
	function schedHtml(r, canSchedule) {
		var scheduled = parseInt(r.scheduled_appt_id || 0, 10) > 0 && r.scheduled_start_utc;
		if (scheduled) {
			var when = fmtWhen(r.scheduled_start_utc, r.scheduled_tz);
			var flag = dueFlag(r.scheduled_start_utc, r.status);
			var cur  = toLocalInput(r.scheduled_start_utc, r.scheduled_tz);
			var head = '<div class="zjob-sched is-set">' +
					'<i data-lucide="calendar-clock"></i>' +
					'<span class="zjob-sched-when">' + esc(when) + '</span>' +
					(flag ? '<span class="zjob-sched-flag is-' + flag.cls + '">' + esc(flag.label) + '</span>' : '') +
					(canSchedule && !(books() && over(r)) ? '<button class="zjob-sched-edit" data-act="sched-edit" data-id="' + parseInt(r.id, 10) + '">' + (books() ? esc(word('changeTime', 'Change')) : '<i data-lucide="pencil"></i>Edit') + '</button>' : '') +
				'</div>';
			var theirs = !canSchedule && r.asks && !r.ask ? '<div class="zjob-sched-by"><span>' + esc(r.time_set || '') + '</span>' +
				'<button class="zjob-sched-edit is-set-time" data-act="sched-edit" data-id="' + parseInt(r.id, 10) + '"><i data-lucide="calendar-clock"></i>' + esc(word('askTitle', 'Ask for another time')) + '</button></div>' : '';
			return head + theirs + askHtml(r) + (canSchedule && !books() ? schedForm(r.id, cur, true, !r.time_of_project) : '') + (theirs ? askForm(r.id, cur) : '');
		}
		if (canSchedule && !(books() && over(r))) {
			return '<div class="zjob-sched">' +
					'<span class="zjob-sched-none"><i data-lucide="calendar-off"></i>' + (books() ? esc(word('noDay', 'No day yet')) : 'Not scheduled') + '</span>' +
					'<button class="zjob-sched-edit is-set-time" data-act="sched-edit" data-id="' + parseInt(r.id, 10) + '"><i data-lucide="calendar-plus"></i>' + (books() ? esc(word('pickDay', 'Pick a day')) : 'Set time') + '</button>' +
				'</div>' + (books() ? '' : schedForm(r.id, '', false));
		}
		return '';
	}

	function itemHtml(r, isLead) {
		var st   = STATUS[r.status] || { label: r.status, cls: '' };
		var comp = r.component_label || COMPONENT[r.component] || r.component;
		var saidNotes = String(r.notes || '');
		if (solo()) {   // one person's job is called after the work, not after its kind
			var own = saidNotes.split('\n').map(function (x) { return x.trim(); }).filter(function (x) { return x && !/^(?:Size|Note|Email):/.test(x); });
			if (own.length) { comp = own[0]; if (own.length === 1) { saidNotes = saidNotes.split('\n').filter(function (x) { return x.trim() !== own[0]; }).join('\n'); } }
			else if (!r.of_estimate) { comp = word('visit', 'Visit'); }
		}
		var mine = (r.is_mine === true || r.is_mine === 1 || r.is_mine === '1');
		var canSchedule = (r.can_schedule === true || r.can_schedule === 1 || r.can_schedule === '1');

		// Customer + business.
		var who = [];
		if (r.customer_name)     { who.push('<span class="zjob-c-name">' + esc(r.customer_name) + '</span>'); }
		if (r.customer_business) { who.push('<span class="zjob-c-biz">' + esc(r.customer_business) + '</span>'); }
		var whoLine = who.length
			? '<div class="zjob-card-who">' + who.join('<span class="zjob-dot">&middot;</span>') + '</div>'
			: '<div class="zjob-card-who"><span class="zjob-muted">No customer</span></div>';

		// What the job heard before its visit: the shop is done, the stage its lead is in.
		var heard = [r.ready ? ['package-check', r.ready, ''] : null, r.stage && r.stage.says ? ['signpost', r.stage.says, r.stage.stage] : null].filter(Boolean).map(function (x) {
			return '<span class="zjob-heard-one"' + (x[2] && x[2] !== x[1] ? ' title="' + esc(x[2]) + '"' : '') + '><i data-lucide="' + x[0] + '"></i>' + esc(x[1]) + '</span>';
		}).join('');
		var heardRow = heard ? '<div class="zjob-heard">' + heard + '</div>' : '';

		// Tappable address -> native maps (directions).
		var addrRow = '';
		if (r.customer_address) {
			addrRow = '<a class="zjob-tap" href="' + esc(mapsHref(r.customer_address, r.map)) + '" target="_blank" rel="noopener" data-tap="map">' +
				'<i data-lucide="map-pin"></i>' +
				'<span class="zjob-tap-txt">' + esc(r.customer_address) + '</span>' +
				'<i class="zjob-tap-go" data-lucide="corner-up-right"></i>' +
				'</a>';
		}

		// Tap-to-call.
		var phoneRow = '';
		if (r.customer_phone) {
			phoneRow = '<a class="zjob-tap" href="tel:' + esc(digits(r.customer_phone)) + '" data-tap="call">' +
				'<i data-lucide="phone"></i>' +
				'<span class="zjob-tap-txt">' + esc(r.customer_phone) + '</span>' +
				'<i class="zjob-tap-go" data-lucide="phone-outgoing"></i>' +
				'</a>';
		}

		// Site / access notes callout (what the worker needs to get on site). A code in them reads "[gate code sealed]"; the
		// platform's Show code buttons open it for whoever may, on the day.
		var codes = window.ZDZSealed ? window.ZDZSealed.buttons(r.sealed) : '';
		var accessRow = r.access_notes || codes
			? '<div class="zjob-access"><i data-lucide="key-round"></i><div>' + esc(r.access_notes || word('codeKept', 'A code for this job is kept sealed.')) + codes + '</div></div>'
			: '';

		// Component meta.
		var meta = [];
		if (r.brand) { meta.push(esc(r.brand)); }
		if (r.qty && !(solo() && parseFloat(r.qty) === 1)) { meta.push('&times;' + esc(typed(r.qty))); }
		if (r.source_ref) { meta.push(esc(r.source_ref)); }
		var metaRow = meta.length
			? '<div class="zjob-item-meta">' + meta.join('<span class="zjob-dot">&middot;</span>') + '</div>'
			: '';

		// People + CRM link.
		var nut = r.child_lead_id
			? '<span class="zjob-item-crm" title="CRM lead #' + parseInt(r.child_lead_id, 10) + '">' +
			  '<i data-lucide="link-2"></i>Lead #' + parseInt(r.child_lead_id, 10) + '</span>'
			: '';
		var people = '<div class="zjob-item-people">' +
				(mine && solo() ? '' : '<span title="Doing it"><i data-lucide="user"></i>' + (mine ? 'You' : esc(r.assignee_name)) + '</span>') +
				(r.creator_name ? '<span title="Handed off by"><i data-lucide="user-plus"></i>' + esc(r.creator_name) + '</span>' : '') +
				nut +
			'</div>';

		var notes = saidNotes.trim() ? '<div class="zjob-item-notes">' + esc(saidNotes.trim()) + '</div>' : '';

		// Status actions.
		var canComplete = (r.can_complete === true || r.can_complete === 1 || r.can_complete === '1');
		var active = (r.status === 'open' || r.status === 'in_progress');
		var actions = [];
		// Worker inbox: the worker's own OPEN job starts via "On my way" (no separate Start);
		// a manager viewing someone else's open job keeps the plain Start.
		if (r.status === 'open' && (!mine || solo())) { actions.push(statusBtn(r.id, 'in_progress', 'Start', 'play', solo() && mine ? 'primary' : '', r.status)); }
		if (mine && active && !solo()) {
			if (r.eta_status !== 'on_my_way') { actions.push(etaBtn(r.id, 'on_my_way')); }
			if (r.eta_status !== 'running_late') { actions.push(etaBtn(r.id, 'running_late')); }
		}
		// The worker finishes their own active job via the photo-gated flow; a manager or
		// originator viewing someone else's active job keeps the interim "Mark done" close
		// (the server still enforces who may set each status).
		if (active && canComplete && mine) {
			actions.push(completeBtn(r.id, solo() && r.status === 'open'));   // one person presses Start first
			if (r.status === 'in_progress' && books()) { actions.push('<button class="zjob-mini" data-act="pause" data-id="' + parseInt(r.id, 10) + '"><i data-lucide="moon"></i><span>' + esc(word('pause', 'Stop for today')) + '</span></button>'); }   // the work takes another day
		} else if (active) {
			actions.push(statusBtn(r.id, 'done', 'Mark done', 'check', '', r.status));
		}
		var canClose = (r.can_close === true || r.can_close === 1 || r.can_close === '1');
		var canSelfAttest = (r.can_self_attest === true || r.can_self_attest === 1 || r.can_self_attest === '1');
		if (r.status === 'pending_close' && canClose) { actions.push(closeBtn(r.id)); actions.push(extendBtn(r.id)); }
		// Solo operator: no distinct second party, so the two-party Close is not offered;
		// the worker records a single-party attestation instead (server-gated + logged).
		else if (r.status === 'pending_close' && canSelfAttest) { actions.push(selfAttestBtn(r.id)); }
		if (parseInt(r.to_bill, 10) > 0) {   // the work is done and nobody was asked for the money yet
			actions.push('<button class="zjob-mini zjob-mini-primary" data-act="bill" data-id="' + parseInt(r.id, 10) + '" data-est="' + parseInt(r.to_bill, 10) + '"><i data-lucide="file-text"></i><span>' + esc(word('bill', 'Make the invoice')) + '</span></button>');
		}
		if (solo() && r.status === 'done' && window.ZJOBBook && !r.of_estimate) {   // a visit that led nowhere yet
			actions.push('<button class="zjob-mini zjob-mini-primary" data-act="next" data-id="' + parseInt(r.id, 10) + '"><i data-lucide="arrow-right"></i><span>' + esc(word('next', 'What comes next?')) + '</span></button>');
		}
		if (r.status === 'done' || r.status === 'cancelled' || r.status === 'pending_close') { actions.push(statusBtn(r.id, 'open', 'Reopen', 'rotate-ccw', '', r.status)); }
		if (active) { actions.push(statusBtn(r.id, 'cancelled', esc(books() && !r.of_estimate ? word('cancelVisit', 'Cancel the visit') : word('cancelJob', 'Cancel the job')), 'x', 'ghost', r.status)); }
		var actionsRow = actions.length ? '<div class="zjob-item-actions">' + actions.join('') + '</div>' : '';
		var extForm = ( r.status === 'pending_close' && canClose ) ? extendForm(r.id) : '';
		var attForm = ( r.status === 'pending_close' && !canClose && canSelfAttest ) ? attestForm(r.id) : '';

		var mineChip = mine && !solo() ? '<span class="zjob-mine">Yours</span>' : '';
		var finish = finishHtml(r);
		var etaChip = etaChipHtml(r);

		return '' +
			'<div class="zjob-item zjob-card' + (mine ? ' is-mine' : '') + '" data-id="' + parseInt(r.id, 10) + '" data-status="' + esc(r.status) + '">' +
				'<div class="zjob-card-head">' +
					'<span class="zjob-card-title">' + esc(comp) + '</span>' +
					mineChip +
					(solo() && r.status === 'open' ? '' : '<span class="zjob-badge ' + st.cls + '">' + esc(st.label) + '</span>') +
				'</div>' +
				whoLine +
				schedHtml(r, canSchedule) +
				heardRow +
				etaChip +
				addrRow +
				phoneRow +
				accessRow +
				metaRow +
				people +
				notes +
				finish +
				(window.ZJOBPhotos ? window.ZJOBPhotos.jobButtons(r) : '') +
				actionsRow +
				extForm +
				attForm +
			'</div>';
	}

	function handleAct(root, el) {
		var act = el.getAttribute('data-act');
		var id  = el.getAttribute('data-id');
		if (act === 'status')       { return doStatus(root, el, id); }
		if (act === 'clear-tests')  { return clearTests(root, el); }
		if (act === 'all-jobs')     { return focusProject(root, ''); }
		if (act === 'complete')     { return openComplete(root, id); }
		if (act === 'book')         { document.dispatchEvent(new CustomEvent('zjob_book', { detail: {} })); return; }
		if (act === 'next')         { if (window.ZJOBBook) { window.ZJOBBook.next(id); } return; }
		if (act === 'pause')        { if (books()) { window.ZJOBBook.pause(id); } return; }
		if (act === 'bill')         { if (typeof window.openApp === 'function') { window.openApp('estimate-creator', { estimate_id: parseInt(el.getAttribute('data-est'), 10), 'do': 'bill' }); } return; }
		if (act === 'eta')          { return doEta(root, el, id); }
		if (act === 'close')        { return doClose(root, el, id); }
		if (act === 'extend')        { return extendToggle(root, id, true); }
		if (act === 'extend-cancel') { return extendToggle(root, id, false); }
		if (act === 'extend-save')   { return doExtend(root, el, id); }
		if (act === 'attest')        { return attestToggle(root, id, true); }
		if (act === 'attest-cancel') { return attestToggle(root, id, false); }
		if (act === 'attest-save')   { return doAttest(root, el, id); }
		if (act === 'sched-edit')   { if (books()) { window.ZJOBBook.when(id); return; } return schedEdit(root, id, true); }
		if (act === 'sched-cancel') { return schedEdit(root, id, false); }
		if (act === 'sched-save')   { return schedSave(root, el, id); }
		if (act === 'sched-clear')  { return schedClear(root, el, id); }
		if (act === 'ask-send')     { return askSend(root, el, id); }
		if (act === 'ask-no' || act === 'ask-no-back') { return askNo(el, act === 'ask-no'); }
		if (act === 'ask-back' || act === 'ask-yes' || act === 'ask-no-go') { return askSay(root, el, id, act); }
	}

	/* Worker inbox: post an ETA signal (on_my_way / running_late) then refresh. */
	function doEta(root, el, id) {
		var eta = el.getAttribute('data-eta');
		el.disabled = true;
		post('zjob_set_eta', { id: id, eta: eta }).then(function (res) {
			if (res && res.success) { loadList(root, currentFilter(root)); }
			else { el.disabled = false; flashRow(root, id, (res && res.data && res.data.message) || 'status_failed'); }
		}).catch(function () { el.disabled = false; flashRow(root, id, 'status_failed'); });
	}

	/* Reveal/hide the extend-deadline form. */
	function extendToggle(root, id, show) {
		var form = root.querySelector('.zjob-ext-form[data-id="' + parseInt(id, 10) + '"]');
		if (!form) { return; }
		form.hidden = !show;
		if (show) { var t = form.querySelector('.zjob-ext-reason'); if (t) { try { t.focus(); } catch (e) { /* non-fatal */ } } }
	}

	/* Submit an extension. The server REQUIRES a non-empty reason; we pre-check too. */
	function doExtend(root, el, id) {
		var form = root.querySelector('.zjob-ext-form[data-id="' + parseInt(id, 10) + '"]');
		if (!form) { return; }
		var reason = (form.querySelector('.zjob-ext-reason') || {}).value || '';
		var days   = (form.querySelector('.zjob-ext-days') || {}).value || '';
		var msg    = form.querySelector('.zjob-ext-msg');
		function say(t, kind) { if (msg) { msg.textContent = t; msg.className = 'zjob-ext-msg' + (kind ? ' is-' + kind : ''); } }
		if (!String(reason).trim()) { say('A written reason is required.', 'err'); return; }
		el.disabled = true;
		say('Extending\u2026', '');
		post('zjob_extend_close', { id: id, reason: reason, days: days }).then(function (res) {
			if (res && res.success) {
				loadList(root, currentFilter(root));
			} else {
				el.disabled = false;
				say(humanErr(res && res.data && res.data.message), 'err');
			}
		}).catch(function () {
			el.disabled = false;
			say('Network error - try again.', 'err');
		});
	}

	/* Reveal/hide the solo single-party attestation form. */
	function attestToggle(root, id, show) {
		var form = root.querySelector('.zjob-att-form[data-id="' + parseInt(id, 10) + '"]');
		if (!form) { return; }
		form.hidden = !show;
		if (show) { var t = form.querySelector('.zjob-att-reason'); if (t) { try { t.focus(); } catch (e) { /* non-fatal */ } } }
	}

	/* Submit a solo single-party attestation close. The server REQUIRES a non-empty
	   statement and records assurance = single_party_attested (never two_party); we
	   pre-check the reason so an empty submit never round-trips. */
	function doAttest(root, el, id) {
		var form = root.querySelector('.zjob-att-form[data-id="' + parseInt(id, 10) + '"]');
		if (!form) { return; }
		var reason = (form.querySelector('.zjob-att-reason') || {}).value || '';
		var msg    = form.querySelector('.zjob-att-msg');
		function say(t, kind) { if (msg) { msg.textContent = t; msg.className = 'zjob-att-msg' + (kind ? ' is-' + kind : ''); } }
		if (!String(reason).trim()) { say('Write one line first.', 'err'); return; }
		el.disabled = true;
		say('Recording…', '');
		post('zjob_self_attest_close', { id: id, reason: reason }).then(function (res) {
			if (res && res.success) {
				loadList(root, currentFilter(root));
			} else {
				el.disabled = false;
				say(humanErr(res && res.data && res.data.message), 'err');
			}
		}).catch(function () {
			el.disabled = false;
			say('Network error - try again.', 'err');
		});
	}

	/* Close-out. Two-click confirm (a CRM lead gets closed) then post. */
	function doClose(root, el, id) {
		if (el.getAttribute('data-confirm') !== '1') {
			el.setAttribute('data-confirm', '1');
			el.classList.add('is-confirm');
			var s = el.querySelector('span');
			if (s) { el.setAttribute('data-label', s.textContent); s.textContent = 'Confirm close?'; }
			setTimeout(function () {
				if (el && el.getAttribute('data-confirm') === '1') {
					el.setAttribute('data-confirm', '0'); el.classList.remove('is-confirm');
					var s2 = el.querySelector('span'); if (s2) { s2.textContent = el.getAttribute('data-label') || 'Close out'; }
				}
			}, 4000);
			return;
		}
		el.disabled = true;
		post('zjob_close_job', { id: id }).then(function (res) {
			if (res && res.success) {
				loadList(root, currentFilter(root));
			} else {
				el.disabled = false; el.classList.remove('is-confirm'); el.setAttribute('data-confirm', '0');
				var s3 = el.querySelector('span'); if (s3) { s3.textContent = el.getAttribute('data-label') || 'Close out'; }
				flashRow(root, id, (res && res.data && res.data.message) || 'status_failed');
			}
		}).catch(function () {
			el.disabled = false;
			flashRow(root, id, 'status_failed');
		});
	}

	/* The first press asks, the second one does it; after four seconds it is a first press again. */
	function sure(el, question) {
		if (el.getAttribute('data-confirm') === '1') { return true; }
		var s = el.querySelector('span'), was = s ? s.textContent : '';
		el.setAttribute('data-confirm', '1');
		el.classList.add('is-confirm');
		if (s) { s.textContent = question; }
		setTimeout(function () {
			if (!el.parentNode || el.disabled) { return; }
			el.setAttribute('data-confirm', '0');
			el.classList.remove('is-confirm');
			if (s) { s.textContent = was; }
		}, 4000);
		return false;
	}

	function doStatus(root, el, id) {
		var status = el.getAttribute('data-status');
		var from = el.getAttribute('data-from') || '';
		if (status === 'cancelled' && !sure(el, books() ? word('cancelSureIt', 'Press again to cancel it') : word('cancelSure', 'Press again to cancel the job'))) { return; }
		el.disabled = true;
		if (status === 'cancelled' && books()) {   // off the calendar too, and the customer can be told
			window.ZJOBBook.off(id).then(function () { loadList(root, currentFilter(root)); }, function (e) { el.disabled = false; flashRow(root, id, (e && e.message) || 'status_failed'); });
			return;
		}
		post('zjob_set_status', { id: id, status: status, expected: from }).then(function (res) {
			if (res && res.success) {
				loadList(root, currentFilter(root));
				if (status === 'in_progress') { document.dispatchEvent(new CustomEvent('zjob_started', { detail: { job: id } })); }
			} else if (res && res.data && res.data.message === 'moved') {
				// The job moved on another device: show where it is now, then say so.
				loadList(root, currentFilter(root));
				setTimeout(function () { flashRow(root, id, 'moved'); }, 600);
			} else {
				el.disabled = false;
				flashRow(root, id, (res && res.data && res.data.message) || 'status_failed');
			}
		}).catch(function () {
			el.disabled = false;
			flashRow(root, id, 'status_failed');
		});
	}

	/* Administrators: cancel and hide every job whose customer name has the word "test" (never deleted). */
	function clearTests(root, el) {
		el.disabled = true;
		post('zjob_test_jobs', {}).then(function (res) {
			var n = res && res.success && res.data ? parseInt(res.data.count, 10) || 0 : 0;
			if (!n) { el.disabled = false; window.alert('No test jobs to clear.'); return; }
			var names = (res.data.names || []).join(', ');
			if (!window.confirm('Clear these test jobs (' + n + ')? ' + names + '\nThey are cancelled and hidden, never deleted.')) { el.disabled = false; return; }
			return post('zjob_clear_test_jobs', {}).then(function () {
				el.disabled = false;
				loadList(root, currentFilter(root));
			});
		}).catch(function () { el.disabled = false; });
	}

	/* Reveal/hide a job's date/time editor, prefilling the picker. */
	function schedEdit(root, id, show) {
		var form = root.querySelector('.zjob-sched-form[data-id="' + parseInt(id, 10) + '"]');
		if (!form) { return; }
		if (show) {
			var input = form.querySelector('.zjob-sched-input');
			if (input && !input.value) { input.value = form.getAttribute('data-cur') || defaultLocalInput(); }
			form.hidden = false;
			if (input) { try { input.focus(); } catch (e) { /* non-fatal */ } }
		} else {
			form.hidden = true;
		}
	}

	/* An ask goes out, is taken back, or gets its answer. The server decides; a refusal stands where the person pressed. */
	function timeAsk(root, box, data, done) {
		var err = box.querySelector('.zjob-ask-err'), all = box.querySelectorAll('button');
		var hold = function (yes) { Array.prototype.forEach.call(all, function (b) { b.disabled = yes; }); };
		var fail = function (why) { hold(false); err.textContent = why; err.hidden = false; };
		err.hidden = true;
		hold(true);
		post('zjob_time_ask', data).then(function (res) {
			if (!res || !res.success) { fail(humanErr(res && res.data && res.data.message)); return; }
			var K = window.ZDZ && window.ZDZ.ui;
			if (K && K.toast) { K.toast(done, { kind: 'success' }); }
			scheduleChanged(data.id);
			loadList(root, currentFilter(root));
		}).catch(function () { fail(word('askFailed', 'That was not sent. Try again.')); });
	}
	function askSend(root, el, id) {
		var form = el.closest('.zjob-ask-form'), when = String(form.querySelector('.zjob-sched-input').value).trim();
		if (!when) { flashRow(root, id, 'bad_time'); return; }
		timeAsk(root, form, { id: id, op: 'ask', start_local: when, note: String(form.querySelector('.zjob-ask-why').value).trim() }, word('askSent', 'Sent. Until somebody says yes, the time stays as it is.'));
	}
	function askNo(el, on) {   // a word why, if they like; then it goes. "Back" has Yes and No again
		var box = el.closest('.zjob-ask'), no = box.querySelector('.zjob-ask-no'), both = box.querySelector('.zjob-ask-yesno');
		both.hidden = on;
		no.hidden = !on;
		try { (on ? no.querySelector('input') : both.querySelector('[data-act="ask-no"]')).focus(); } catch (e) { /* non-fatal */ }
	}
	function askSay(root, el, id, act) {
		var box = el.closest('.zjob-ask'), op = { 'ask-back': 'back', 'ask-yes': 'yes', 'ask-no-go': 'no' }[act];
		timeAsk(root, box, { id: id, op: op, ask_id: el.getAttribute('data-ask'), note: op === 'no' ? String(box.querySelector('.zjob-ask-no input').value).trim() : '' },
			op === 'yes' ? word('askYesDone', 'Done. Whoever asked is told.') : (op === 'no' ? word('askNoDone', 'The time stays as it is. Whoever asked is told.') : word('askBackDone', 'Taken back. The time stays as it is.')));
	}

	/* Save a job's time (whoever may set it: ZJOB_Set_Time, on the server). */
	function schedSave(root, el, id) {
		var form  = root.querySelector('.zjob-sched-form[data-id="' + parseInt(id, 10) + '"]');
		var input = form ? form.querySelector('.zjob-sched-input') : null;
		var val   = input ? String(input.value).trim() : '';
		if (!val) { flashRow(root, id, 'bad_time'); return; }
		el.disabled = true;
		post('zjob_set_schedule', { id: id, start_local: val }).then(function (res) {
			if (res && res.success) {
				scheduleChanged(id);
				loadList(root, currentFilter(root));
			} else {
				el.disabled = false;
				flashRow(root, id, (res && res.data && res.data.message) || 'schedule_failed');
			}
		}).catch(function () {
			el.disabled = false;
			flashRow(root, id, 'schedule_failed');
		});
	}

	/* A job's appointment was made, moved or removed: an open Schedule reads its events again (zdz:schedule-changed). */
	function scheduleChanged(id) {
		try { document.dispatchEvent(new CustomEvent('zdz:schedule-changed', { detail: { app: 'jobs', id: parseInt(id, 10) } })); } catch (e) { /* a browser without CustomEvent: Schedule catches up on its own */ }
	}

	/* Clear a job's schedule (delete the linked appointment). */
	function schedClear(root, el, id) {
		el.disabled = true;
		post('zjob_clear_schedule', { id: id }).then(function (res) {
			if (res && res.success) {
				scheduleChanged(id);
				loadList(root, currentFilter(root));
			} else {
				el.disabled = false;
				flashRow(root, id, (res && res.data && res.data.message) || 'unschedule_failed');
			}
		}).catch(function () {
			el.disabled = false;
			flashRow(root, id, 'unschedule_failed');
		});
	}

	function flashRow(root, id, code) {
		var item = root.querySelector('.zjob-item[data-id="' + parseInt(id, 10) + '"]');
		if (!item) { return; }
		var host = item.querySelector('.zjob-item-actions') || item;
		var old = host.querySelector('.zjob-mini-msg');
		if (old) { old.parentNode.removeChild(old); }
		var span = document.createElement('span');
		span.className = 'zjob-mini-msg';
		span.textContent = humanErr(code);
		host.appendChild(span);
		setTimeout(function () { if (span.parentNode) { span.parentNode.removeChild(span); } }, 4000);
	}

	/* ---- assignees ------------------------------------------------------- */
	function loadAssignees(root) {
		var sel = root.querySelector('#zjob-assignee');
		if (!sel) { return; }
		post('zjob_assignees', {}).then(function (res) {
			if (!res || !res.success) { sel.innerHTML = '<option value="">(could not load)</option>'; return; }
			var list = (res.data && res.data.assignees) || [];
			sel.innerHTML = '<option value="">Select a specialist&hellip;</option>' +
				list.map(function (a) { return '<option value="' + parseInt(a.id, 10) + '">' + esc(a.name) + '</option>'; }).join('');
			sel._only = list.length === 1 && list[0].me ? String(parseInt(list[0].id, 10)) : ''; // one person runs everything: nothing to choose
			if (sel._only) { sel.value = sel._only; }
		}).catch(function () { sel.innerHTML = '<option value="">(could not load)</option>'; });
	}

	/* ---- create ---------------------------------------------------------- */
	function val(root, id) { var el = root.querySelector('#' + id); return el ? String(el.value).trim() : ''; }

	function setStatus(el, msg, kind) {
		if (!el) { return; }
		el.textContent = msg;
		el.className = 'zjob-inline-status is-visible' + (kind ? ' zjob-is-' + kind : '');
	}

	function doCreate(root) {
		var statusEl = root.querySelector('#zjob-create-status');
		var assignee = val(root, 'zjob-assignee');
		if (!assignee) { setStatus(statusEl, 'Pick a specialist to assign to.', 'warn'); return; }

		var payload = {
			assigned_user_id:  assignee,
			component:         val(root, 'zjob-component'),
			customer_name:     val(root, 'zjob-customer'),
			customer_business: val(root, 'zjob-business'),
			customer_address:  val(root, 'zjob-address'),
			customer_phone:    val(root, 'zjob-phone'),
			access_notes:      val(root, 'zjob-access'),
			brand:             val(root, 'zjob-brand'),
			qty:               val(root, 'zjob-qty'),
			source_ref:        val(root, 'zjob-source'),
			parent_lead_id:    val(root, 'zjob-parent'),
			notes:             val(root, 'zjob-notes')
		};

		var btn = root.querySelector('#zjob-create');
		if (btn) { btn.disabled = true; }
		setStatus(statusEl, 'Saving…', 'busy');

		post('zjob_create', payload).then(function (res) {
			if (btn) { btn.disabled = false; }
			if (res && res.success) {
				var d = res.data || {};
				setStatus(statusEl, d.message || 'Job created.', 'ok');
				resetForm(root);
				pickChip(root, 'present');
				focusProject(root, '');
			} else {
				setStatus(statusEl, humanErr(res && res.data && res.data.message), 'err');
			}
		}).catch(function () {
			if (btn) { btn.disabled = false; }
			setStatus(statusEl, 'Network error - try again.', 'err');
		});
	}

	function resetForm(root) {
		['zjob-customer', 'zjob-business', 'zjob-address', 'zjob-phone', 'zjob-access', 'zjob-brand', 'zjob-source', 'zjob-parent', 'zjob-notes'].forEach(function (id) {
			var el = root.querySelector('#' + id); if (el) { el.value = ''; }
		});
		var q = root.querySelector('#zjob-qty'); if (q) { q.value = '1'; }
		var a = root.querySelector('#zjob-assignee'); if (a) { a.value = a._only || ''; }
		var c = root.querySelector('#zjob-component'); if (c) { c.selectedIndex = 0; }
	}

	/* ---- completion capture modal ------------------------------------------ */
	/* One modal at a time. State: the job, the uploaded photos (each with its own
	   fix), the best fix seen (for the job-level verified flag), and a busy latch. */
	var cState = null;

	function openComplete(root, id) {
		var jobId = parseInt(id, 10);
		if (!jobId) { return; }
		closeComplete();
		cState = { root: root, jobId: jobId, photos: [], bestGps: null, busy: false, ov: null };

		var minP = minPhotos();
		var ov = document.createElement('div');
		ov.className = 'zjobc-overlay';
		ov.innerHTML =
			'<div class="zjobc-dialog" role="dialog" aria-modal="true" aria-label="' + (solo() ? 'Finish the job' : 'Mark my part complete') + '">' +
				'<div class="zjobc-head">' +
					'<span class="zjobc-title">' + (solo() ? 'Finish the job' : 'Finish photos') + '</span>' +
					'<button class="zjobc-x" type="button" aria-label="Close">&times;</button>' +
				'</div>' +
				'<div class="zjobc-sub">' + (minP ? 'Add at least ' + minP + ' photo' + (minP === 1 ? '' : 's') +
					' taken on site. Your location is recorded with each photo to confirm you were there.'
					: esc((cfg().words || {}).photoIfYouCan || 'Add a photo if one may be taken here. Without one, the job is marked as finished without a photo.')) + '</div>' +
				'<div class="zjobc-body">' +
					'<div class="zjobc-grid" id="zjobc-grid"></div>' +
					'<button class="zjobc-add" type="button" id="zjobc-add"><i data-lucide="camera"></i><span>Add photo</span></button>' +
					(books() && began(root, jobId) ? '<button class="zjobc-later" type="button"><span>' + esc(word('pauseAsk', 'Not done yet? Stop for today')) + '</span></button>' : '') +
					'<input type="file" accept="image/*" capture="environment" class="zjobc-file" id="zjobc-file" hidden />' +
				'</div>' +
				'<div class="zjobc-foot">' +
					'<span class="zjobc-status" id="zjobc-status" aria-live="polite"></span>' +
					'<button class="zjobc-cancel" type="button">Cancel</button>' +
					'<button class="zjobc-go" type="button" id="zjobc-go" disabled><i data-lucide="check"></i><span>' + (solo() ? 'Finish' : 'Complete job') + '</span></button>' +
				'</div>' +
			'</div>';
		document.body.appendChild(ov);
		cState.ov = ov;

		ov.addEventListener('click', function (e) { if (e.target === ov) { closeComplete(); } });
		ov.querySelector('.zjobc-x').addEventListener('click', closeComplete);
		ov.querySelector('.zjobc-cancel').addEventListener('click', closeComplete);
		var later = ov.querySelector('.zjobc-later');
		if (later) { later.addEventListener('click', function () { if (cState && cState.busy) { return; } closeComplete(); window.ZJOBBook.pause(jobId); }); }
		var fileInput = ov.querySelector('#zjobc-file');
		ov.querySelector('#zjobc-add').addEventListener('click', function () {
			if (cState && cState.busy) { return; }
			fileInput.click();
		});
		fileInput.addEventListener('change', function () {
			var f = fileInput.files && fileInput.files[0];
			fileInput.value = '';
			if (f) { addPhoto(f); }
		});
		ov.querySelector('#zjobc-go').addEventListener('click', submitComplete);
		refreshGo();
		drawIcons();
	}

	/* Is this job being done now? Its card says so. */
	function began(root, id) { var c = root ? root.querySelector('.zjob-item[data-id="' + parseInt(id, 10) + '"]') : null; return !!c && c.getAttribute('data-status') === 'in_progress'; }

	function closeComplete() {
		if (cState && cState.ov && cState.ov.parentNode) { cState.ov.parentNode.removeChild(cState.ov); }
		cState = null;
	}

	function cStatus(msg, kind) {
		if (!cState || !cState.ov) { return; }
		var el = cState.ov.querySelector('#zjobc-status');
		if (!el) { return; }
		el.textContent = msg || '';
		el.className = 'zjobc-status' + (kind ? ' is-' + kind : '');
	}

	function refreshGo() {
		if (!cState || !cState.ov) { return; }
		var minP = minPhotos();
		var go = cState.ov.querySelector('#zjobc-go');
		if (go) { go.disabled = cState.busy || cState.photos.length < minP; }
		var add = cState.ov.querySelector('#zjobc-add');
		if (add) { add.disabled = cState.busy; }
	}

	/* Ask the browser for a location fix. Resolves { lat, lng, accuracy } or null
	   (denied/unavailable/timeout) - a null fix still uploads, just marked unverified. */
	function getFix() {
		return new Promise(function (resolve) {
			if (!navigator.geolocation) { resolve(null); return; }
			var done = false;
			var t = setTimeout(function () { if (!done) { done = true; resolve(null); } }, 12000);
			function fin(v) { if (done) { return; } done = true; clearTimeout(t); resolve(v); }
			try {
				navigator.geolocation.getCurrentPosition(
					function (pos) { fin({ lat: pos.coords.latitude, lng: pos.coords.longitude, accuracy: pos.coords.accuracy }); },
					function () { fin(null); },
					{ enableHighAccuracy: true, timeout: 10000, maximumAge: 0 }
				);
			} catch (e) { fin(null); }
		});
	}

	function addBusyTile() {
		var grid = cState.ov.querySelector('#zjobc-grid');
		var tile = document.createElement('div');
		tile.className = 'zjobc-tile is-busy';
		tile.innerHTML = '<span class="zjobc-tile-spin"></span>';
		grid.appendChild(tile);
		return tile;
	}

	function addPhoto(file) {
		if (!cState) { return; }
		if (!/^image\//.test(file.type || '')) { cStatus(humanErr('not_image'), 'err'); return; }
		cState.busy = true;
		refreshGo();
		var alone = solo();   // nobody asks somebody who works alone where they were, and their phone does not either
		if (!alone) { cStatus('Getting your location\u2026', 'busy'); }
		var tile = addBusyTile();

		(alone ? Promise.resolve(null) : getFix()).then(function (fix) {
			cStatus('Uploading photo\u2026', 'busy');
			var fd = new FormData();
			fd.append('action', 'zjob_upload_photo');
			fd.append('nonce', cfg().nonce || '');
			fd.append('job_id', String(cState.jobId));
			fd.append('photo', file, file.name || ('job-' + cState.jobId + '.jpg'));
			if (fix) {
				fd.append('gps_lat', String(fix.lat));
				fd.append('gps_lng', String(fix.lng));
				fd.append('gps_accuracy', String(Math.round(fix.accuracy)));
			}
			fd.append('captured_at', wallClock(new Date()));
			return fetch(cfg().ajaxurl, {
				method: 'POST', credentials: 'same-origin',
				headers: { 'X-Requested-With': 'XMLHttpRequest' },
				body: fd
			}).then(function (r) {
				return r.json().catch(function () { return { success: false, data: { message: 'upload_failed' } }; });
			}).then(function (res) {
				if (!cState) { return; }
				if (res && res.success && res.data) {
					var d = res.data;
					cState.photos.push({ media_id: d.media_id, thumb: d.thumb_url, url: d.url, verified: !!d.verified, gps: fix || null });
					if (fix && (cState.bestGps === null || fix.accuracy < cState.bestGps.accuracy)) { cState.bestGps = fix; }
					tile.className = 'zjobc-tile is-done ' + (alone ? '' : (d.verified ? 'is-verified' : 'is-unverified'));
					tile.innerHTML = '<img src="' + esc(d.thumb_url || d.url || '') + '" alt="Finish photo" />' +
						'<button class="zjobc-tile-x" type="button" aria-label="Remove photo">&times;</button>' +
						(alone ? '' : '<span class="zjobc-tile-badge">' + (d.verified ? 'Verified' : 'Unverified') + '</span>');
					tile.querySelector('.zjobc-tile-x').addEventListener('click', function () { removePhoto(d.media_id, tile); });
					var n = cState.photos.length;
					cStatus(n + ' photo' + (n === 1 ? '' : 's') + ' added.' + (fix || alone ? '' : ' Location unavailable - marked unverified.'), fix || alone ? 'ok' : 'warn');
				} else {
					var code = (res && res.data && res.data.message) || 'upload_failed';
					if (tile.parentNode) { tile.parentNode.removeChild(tile); }
					cStatus(humanErr(code), 'err');
				}
			});
		}).catch(function () {
			if (tile.parentNode) { tile.parentNode.removeChild(tile); }
			cStatus(humanErr('upload_failed'), 'err');
		}).then(function () {
			if (cState) { cState.busy = false; refreshGo(); }
		});
	}

	function removePhoto(mid, tile) {
		if (!cState || cState.busy) { return; }
		mid = parseInt(mid, 10);
		cState.photos = cState.photos.filter(function (p) { return parseInt(p.media_id, 10) !== mid; });
		cState.bestGps = cState.photos.reduce(function (best, p) {
			if (!p.gps) { return best; }
			return (best === null || p.gps.accuracy < best.accuracy) ? p.gps : best;
		}, null);
		if (tile && tile.parentNode) { tile.parentNode.removeChild(tile); }
		refreshGo();
		cStatus('', '');
	}

	function submitComplete() {
		if (!cState || cState.busy) { return; }
		var minP = minPhotos();
		if (cState.photos.length < minP) { cStatus('Add at least ' + minP + ' photo' + (minP === 1 ? '' : 's') + '.', 'warn'); return; }
		cState.busy = true;
		refreshGo();
		if (cState.photos.length || cState.bestGps || solo()) { sendComplete(); return; }   // nobody asks somebody who works alone where they were
		// No photo carries where they are, so it is asked for by itself.
		var mine = cState;
		cStatus('Getting your location\u2026', 'busy');
		getFix().then(function (fix) {
			if (cState !== mine) { return; }
			cState.bestGps = fix;
			sendComplete();
		});
	}

	function sendComplete() {
		cStatus('Completing\u2026', 'busy');

		var mids = cState.photos.map(function (p) { return parseInt(p.media_id, 10); });
		var g = cState.bestGps;
		var payload = { id: cState.jobId, media_ids: JSON.stringify(mids) };
		if (g) {
			payload.gps_lat = g.lat;
			payload.gps_lng = g.lng;
			payload.gps_accuracy = Math.round(g.accuracy);
		}
		post('zjob_worker_complete', payload).then(function (res) {
			if (!cState) { return; }
			if (res && res.success) {
				var rootEl = cState.root;
				closeComplete();
				if (rootEl) { loadList(rootEl, currentFilter(rootEl)); }
				if (solo() && window.ZJOBBook) { window.ZJOBBook.next(payload.id); }   // one question: what comes after it
			} else {
				cState.busy = false;
				refreshGo();
				cStatus(humanErr(res && res.data && res.data.message), 'err');
			}
		}).catch(function () {
			if (cState) { cState.busy = false; refreshGo(); cStatus('Network error - try again.', 'err'); }
		});
	}

	/* ---- bootstrap (3 triggers, idempotent) ------------------------------ */
	if (document.getElementById('zjob-widget')) { initWidget(); }
	document.addEventListener('zdz_widgets_rendered', initWidget);
	document.addEventListener('DOMContentLoaded', initWidget);
})();
