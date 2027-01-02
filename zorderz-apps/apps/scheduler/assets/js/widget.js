/**
 * Zorderz Scheduler — calendar widget.
 *
 * Vanilla JS (no build step, matches the platform). Talks to zorderz/v1/scheduler REST.
 * The tabs:
 *   • Week     — one row a person, drawn by board.js; it opens here.
 *   • Month    — appointments (personal + shared), click to add/edit.
 *   • Days off — paint your own free/busy hours; dictation flow.
 *   • Team     — everyone's free/busy as rows (only where a site turns the tab on).
 *
 * Two doors for the rest of the page:
 *   zschOpenEditor( bundle )            a new appointment filled in from a job (schedule-button.js)
 *   zschOpenAppointment( id, day )      one appointment in the editor (board.js)
 *
 * All times are handled as UTC ISO on the wire; the UI renders in the
 * configured tz (zschData.tz) and sends wall-clock "local" strings the server
 * converts back to UTC.
 */
(function () {
	'use strict';

	var D = window.zschData || {};
	if (!D.restUrl) { return; }
	var root = document.getElementById('zsch-widget');

	// Idempotency guard: the inline boot fallback may inject a second
	// copy of this file if the first didn't initialize. If the widget is already
	// mounted, do nothing — prevents double event listeners / double render.
	if (root && root.getAttribute('data-zsch-mounted') === '1') { return; }

	// If the widget HTML hasn't been injected into the dashboard zone yet (this
	// script can evaluate before the theme's renderWidgets() runs), wait for it
	// rather than bailing out permanently. We re-check on the theme's
	// "zdz_widgets_rendered" event and on a short poll, then boot once present.
	if (!root) {
		var booted = false;
		var tryBoot = function () {
			if (booted) { return; }
			root = document.getElementById('zsch-widget');
			if (root) { booted = true; start(); }
		};
		document.addEventListener('zdz_widgets_rendered', tryBoot);
		document.addEventListener('DOMContentLoaded', tryBoot);
		var polls = 0;
		var iv = setInterval(function () {
			tryBoot();
			if (booted || ++polls > 40) { clearInterval(iv); } // ~10s max
		}, 250);
		return;
	}
	start();

	// Everything below is wrapped so it can be invoked either immediately (the
	// common case: widget HTML already in the DOM) or deferred (race above).
	function start() {

	// Mark mounted immediately so a second (fallback-injected) copy of this file
	// no-ops at the idempotency guard above instead of double-initializing.
	if (root) {
		if (root.getAttribute('data-zsch-mounted') === '1') { return; }
		root.setAttribute('data-zsch-mounted', '1');
	}

	// ── tiny helpers ───────────────────────────────────────────────
	function $(sel, ctx) { return (ctx || root).querySelector(sel); }
	function $all(sel, ctx) { return Array.prototype.slice.call((ctx || root).querySelectorAll(sel)); }
	function el(tag, cls, txt) { var e = document.createElement(tag); if (cls) e.className = cls; if (txt != null) e.textContent = txt; return e; }
	function pad(n) { return (n < 10 ? '0' : '') + n; }

	// A page's nonce dies in 12 to 24 hours while the person stays signed in, and saving would
	// quietly stop. So it is renewed every 6 hours, and a 403 is tried once more with a fresh one.
	function freshNonce() {
		var fd = new FormData();
		fd.append('action', 'zdz_fresh_nonce');
		return fetch(D.ajaxUrl || D.restUrl.replace(/wp-json.*$/, 'wp-admin/admin-ajax.php'), {
			method: 'POST', body: fd, credentials: 'same-origin'
		})
		.then(function (r) { return r.json().catch(function () { return null; }); })
		.then(function (j) {
			if (j && j.success && j.data && j.data.rest) { D.nonce = j.data.rest; return true; }
			return false;
		})
		.catch(function () { return false; });
	}
	var lastNonceRefresh = Date.now();
	setInterval(function () { lastNonceRefresh = Date.now(); freshNonce(); }, 6 * 60 * 60 * 1000);
	document.addEventListener('visibilitychange', function () {
		if (!document.hidden && (Date.now() - lastNonceRefresh) > 6 * 60 * 60 * 1000) {
			lastNonceRefresh = Date.now(); freshNonce();
		}
	});

	// A site on plain links serves the API at ?rest_route=/…, so a path's own query joins with & (one ? only).
	function restUrl(path) {
		var base = String(D.restUrl || '');
		if (base.indexOf('?') >= 0) { path = String(path).replace('?', '&'); }
		return base + path;
	}

	function api(path, opts, _retried) {
		opts = opts || {};
		var headers = { 'Content-Type': 'application/json', 'X-WP-Nonce': D.nonce };
		return fetch(restUrl(path), {
			method: opts.method || 'GET',
			credentials: 'same-origin',
			headers: headers,
			body: opts.body ? JSON.stringify(opts.body) : undefined
		})
		.then(function (r) {
			// An expired nonce: ONE retry with a fresh one, then give up softly.
			if (r.status === 403 && !_retried) {
				return r.json().catch(function () { return {}; }).then(function (body) {
					if (body && body.code === 'rest_cookie_invalid_nonce') {
						return freshNonce().then(function (ok) {
							return ok ? api(path, opts, true) : {};
						});
					}
					return body || {};
				});
			}
			return r.json().catch(function () { return {}; });
		})
		// Never reject: a network/REST error must not break the render chain.
		// Callers always get an object; they treat missing keys as "no data".
		.catch(function () { return {}; });
	}

	function toast(msg, isErr, ms) {
		var t = document.getElementById('zsch-toast');   // not $(): after the first message it is no longer inside the widget
		if (!t) return;
		/* Portal the toast to <body>. position:fixed is defeated when
		 * any widget ancestor gains a transform/contain (theme card animations),
		 * which clipped save confirmations inside the dashboard widget. */
		if (t.parentNode !== document.body) document.body.appendChild(t);
		t.textContent = msg;
		t.classList.toggle('is-err', !!isErr);
		t.hidden = false;
		clearTimeout(t._t);
		t._t = setTimeout(function () { t.hidden = true; }, ms || 3200);
	}

	// ── date utilities ─────────────────────────────────────────────
	// Every time on this page is the BUSINESS's clock (D.tz), whatever zone the phone is in: a Date here carries that
	// clock in its local fields. The server reads what the form sends in the same zone, so a visit opened and saved on a
	// phone one zone over stays where it was.
	var clock = null;
	try {
		clock = new Intl.DateTimeFormat('en-US', { timeZone: D.tz || undefined, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit' });
	} catch (e) { clock = null; /* a zone this browser has no name for: "+05:30" is read below, any other is the phone's own */ }
	var fixed = /^([+-])(\d{2}):?(\d{2})$/.exec(String(D.tz || ''));

	/** A moment as the business's clock reads it: a Date whose local year, month, day, hours and minutes are that clock's. */
	function wall(d) {
		if (fixed) {
			var t = new Date(d.getTime() + (fixed[1] === '-' ? -1 : 1) * ((+fixed[2]) * 60 + (+fixed[3])) * 60000);
			return new Date(t.getUTCFullYear(), t.getUTCMonth(), t.getUTCDate(), t.getUTCHours(), t.getUTCMinutes(), t.getUTCSeconds());
		}
		if (!clock) { return d; }
		var p = {};
		clock.formatToParts(d).forEach(function (x) { p[x.type] = +x.value; });
		return new Date(p.year, p.month - 1, p.day, p.hour % 24, p.minute, p.second);
	}
	function clockNow() { return wall(new Date()); }

	// We keep a "cursor" Date at local noon to avoid DST edge slips.
	var state = {
		view: 'board',          // board (the Week tab) | month | availability (Days off) | team
		scope: 'all',           // all | personal | shared
		cursor: startOfMonth(clockNow()),
		paintKind: 'open',
		events: [],
		availability: [],
		team: [],
		roster: [],
		// Coerce to int: REST returns owner_user_id as a number, but PHP localizes
		// userId as a string. A === / !== mismatch (e.g. 2 !== "2") was filtering out
		// every saved availability block from the grid and breaking the paint toggle.
		me: parseInt(D.userId, 10) || 0,
		editingId: null
	};

	function startOfMonth(d) { return new Date(d.getFullYear(), d.getMonth(), 1, 12, 0, 0, 0); }
	function endOfMonth(d) { return new Date(d.getFullYear(), d.getMonth() + 1, 0, 12, 0, 0, 0); }
	function addMonths(d, n) { return new Date(d.getFullYear(), d.getMonth() + n, 1, 12, 0, 0, 0); }
	function ymd(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
	function sameDay(a, b) { return a.getFullYear() === b.getFullYear() && a.getMonth() === b.getMonth() && a.getDate() === b.getDate(); }

	// Parse a UTC ISO (….Z) into a Date on the business's clock.
	var read = {};   // iso => ms: a month asks for the same few hundred times over and over
	function parseUTC(iso) {
		if (!iso) return null;
		if (read[iso] === undefined) {
			var d = new Date(iso);
			read[iso] = isNaN(d.getTime()) ? null : wall(d).getTime();
		}
		return read[iso] === null ? null : new Date(read[iso]);
	}
	// Format a Date as a datetime-local input value (its wall clock).
	function toInputLocal(d) {
		return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + 'T' + pad(d.getHours()) + ':' + pad(d.getMinutes());
	}
	// A datetime-local string is already the business's wall clock: sent as it is.
	function fromInputLocal(v) { return v ? v.replace('T', ' ') + ':00' : ''; }
	// Parse a 'YYYY-MM-DD' key back into a local noon Date (noon avoids
	// any DST edge that midnight could hit). Used by availability drag commit.
	function parseYmd(s) {
		var p = String(s).split('-');
		return new Date(parseInt(p[0], 10), parseInt(p[1], 10) - 1, parseInt(p[2], 10), 12, 0, 0, 0);
	}

	var MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
	var DOW = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
	var DOW_FULL = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

	// The business's way, as the Week has it (zschVisits): its first day of the week, whether the month or the day
	// comes first, and its clock.
	var WEEK_START = Math.max(0, Math.min(6, parseInt(D.weekStart, 10) || 0));   // 0 = Sunday
	function sinceWeekStart(d) { return (d.getDay() - WEEK_START + 7) % 7; }
	function dayFirst() { return !!(window.zschVisits && window.zschVisits.day_first); }
	/** "June 28" or "28 June"; short: "Jun 28" or "28 Jun". */
	function monthDay(d, short) {
		var m = short ? MONTHS[d.getMonth()].slice(0, 3) : MONTHS[d.getMonth()];
		return dayFirst() ? d.getDate() + ' ' + m : m + ' ' + d.getDate();
	}
	/** 14 as "2 PM", or "14:00". */
	function hourText(h) { return window.ZSCHVisits ? window.ZSCHVisits.clock(h * 60) : pad(h) + ':00'; }

	// ── data loading ───────────────────────────────────────────────
	function windowParams() {
		// Pad the month with the leading/trailing days shown in the grid.
		var first = startOfMonth(state.cursor);
		var gridStart = new Date(first); gridStart.setDate(first.getDate() - sinceWeekStart(first));
		var last = endOfMonth(state.cursor);
		var gridEnd = new Date(last); gridEnd.setDate(last.getDate() + (6 - sinceWeekStart(last)));
		return 'start=' + ymd(gridStart) + '&end=' + ymd(gridEnd);
	}

	function loading(on) { $('#zsch-loading').hidden = !on; }

	function loadEvents() {
		loading(true);
		return api('/events?' + windowParams() + '&scope=' + state.scope).then(function (res) {
			state.events = (res && res.events) || [];
			lastDataLoad = Date.now(); // Freshness stamp
			loading(false);
		});
	}

	function loadAvailabilityMine() {
		return api('/availability?' + windowParams() + '&user_ids=' + state.me).then(function (res) {
			state.availability = (res && res.availability) || [];
		});
	}

	function loadTeam() {
		loading(true);
		return api('/availability/team?' + windowParams()).then(function (res) {
			state.team = (res && res.members) || [];
			loading(false);
		});
	}

	function loadRoster() {
		return api('/team').then(function (res) {
			state.roster = (res && res.members) || [];
			if (jobLine) { jobLine(); drawPeople(); }   // an appointment opened from a job names its people
			if (res && typeof res.is_admin !== 'undefined') { D.isAdmin = res.is_admin; }
			renderLegend();
			return res;
		});
	}

	function colorForOwner(id) {
		for (var i = 0; i < state.roster.length; i++) {
			if (parseInt(state.roster[i].user_id, 10) === parseInt(id, 10)) return state.roster[i].color;
		}
		return 'hsl(' + ((id * 47) % 360) + ' 70% 50%)';
	}

	// ── rendering: header ──────────────────────────────────────────
	function renderPeriod() {
		$('#zsch-period').textContent = MONTHS[state.cursor.getMonth()] + ' ' + state.cursor.getFullYear();
	}

	function renderLegend() {
		var leg = $('#zsch-legend');
		leg.innerHTML = '';
		if (state.scope === 'personal' || state.view === 'availability') return;
		// Whose colors are on the calendar now: everybody with something on it, and nobody else.
		var has = {}, seen = {};
		state.events.forEach(function (ev) { if (ev.scope === 'shared') { has[parseInt(ev.owner_user_id, 10)] = 1; } });
		state.roster.forEach(function (m) {
			if (seen[m.user_id] || !has[parseInt(m.user_id, 10)]) return; seen[m.user_id] = 1;
			var chip = el('span', 'zsch-w-legchip');
			var dot = el('span', 'zsch-w-legdot'); dot.style.background = m.color;
			chip.appendChild(dot); chip.appendChild(document.createTextNode(m.name.split(' ')[0]));
			leg.appendChild(chip);
		});
	}

	// ── rendering: month grid (Calendar view) ──────────────────────
	function renderGridHead(headId) {
		var head = $(headId);
		head.innerHTML = '';
		for (var i = 0; i < 7; i++) { head.appendChild(el('div', 'zsch-w-doh', DOW[(WEEK_START + i) % 7])); }
	}

	function buildGridDays() {
		var first = startOfMonth(state.cursor);
		var gridStart = new Date(first); gridStart.setDate(first.getDate() - sinceWeekStart(first));
		var days = [];
		for (var i = 0; i < 42; i++) {
			var d = new Date(gridStart); d.setDate(gridStart.getDate() + i);
			days.push(d);
		}
		return days;
	}

	function eventsOnDay(d) {
		return state.events.filter(function (ev) {
			var s = parseUTC(ev.start_utc), e = parseUTC(ev.end_utc);
			if (!s || !e) return false;
			// Overlaps the day.
			var dayStart = new Date(d.getFullYear(), d.getMonth(), d.getDate(), 0, 0, 0);
			var dayEnd = new Date(d.getFullYear(), d.getMonth(), d.getDate(), 23, 59, 59);
			return s <= dayEnd && (e > dayStart || s >= dayStart);   // one that ends at midnight is not on the day that begins then
		});
	}

	function renderMonth() {
		// Every repaint of the Month (refreshActiveView, scope chips, editor
		// save/delete) comes through here, whichever way the Month is drawn.
		renderLegend();
		if (V2) { renderCascade(); return; }
		renderGridHead('#zsch-grid-head');
		var grid = $('#zsch-grid');
		grid.innerHTML = '';
		var today = clockNow();
		buildGridDays().forEach(function (d) {
			var cell = el('div', 'zsch-w-cell');
			if (d.getMonth() !== state.cursor.getMonth()) cell.classList.add('is-out');
			if (sameDay(d, today)) cell.classList.add('is-today');
			cell.dataset.date = ymd(d);

			var head = el('div', 'zsch-w-cellhd');
			head.appendChild(el('span', 'zsch-w-cellnum', String(d.getDate())));
			cell.appendChild(head);
			if (window.ZSCHDaysOff && window.ZSCHDaysOff.on(ymd(d))) { head.appendChild(el('span', 'zsch-w-celloff', word('off'))); cell.classList.add('is-off'); }

			var dayEvents = sortEvents(eventsOnDay(d));
			var CAP = 3; // show up to 3 chips, the rest go behind "+N more"
			var list = el('div', 'zsch-w-cellevts');
			dayEvents.slice(0, CAP).forEach(function (ev) {
				list.appendChild(buildEventChip(ev));
			});
			var more = dayEvents.length - CAP;
			if (more > 0) {
				var moreBtn = el('button', 'zsch-w-more', '+' + more + ' more');
				moreBtn.type = 'button';
				moreBtn.setAttribute('aria-label', more + ' more events on ' + monthDay(d));
				(function (dd) {
					moreBtn.addEventListener('click', function (e) { e.stopPropagation(); openDayDetail(dd); });
				})(d);
				list.appendChild(moreBtn);
			}
			cell.appendChild(list);

			// Clicking empty space in the cell: if there are events, show the day
			// detail (least astonishment — a populated day opens its list); if the
			// day is empty and the user can write, start a new appointment.
			(function (dd, hasEvents) {
				cell.addEventListener('click', function () {
					if (hasEvents) { openDayDetail(dd); }
					else if (D.canWrite) { openEditorNew(dd); }
				});
			})(d, dayEvents.length > 0);
			grid.appendChild(cell);
		});
	}

	// Sort a day's events: all-day first, then by start time, then by owner name.
	function sortEvents(events) {
		return events.slice().sort(function (a, b) {
			if (!!a.is_all_day !== !!b.is_all_day) { return a.is_all_day ? -1 : 1; }
			var sa = parseUTC(a.start_utc), sb = parseUTC(b.start_utc);
			if (sa && sb && sa.getTime() !== sb.getTime()) { return sa - sb; }
			return (a.owner_name || '').localeCompare(b.owner_name || '');
		});
	}

	// Build one compact event chip for the month grid. Shared events lead with the
	// owner's first name (so "who" is readable at a glance, never color-alone).
	function buildEventChip(ev) {
		var pill = el('button', 'zsch-w-evt');
		pill.type = 'button';
		pill.classList.add(ev.scope === 'shared' ? 'is-shared' : 'is-personal');
		if (ev.busy_status === 'free') pill.classList.add('is-free');
		pill.disabled = !!ev.busy_only;   // time somebody is busy, and nothing to open
		var dot = el('span', 'zsch-w-evtdot');
		dot.style.background = ev.scope === 'shared' ? colorForOwner(ev.owner_user_id) : 'var(--zsch-personal, #0ea5e9)';
		pill.appendChild(dot);
		var t = parseUTC(ev.start_utc);
		var time = ev.is_all_day ? '' : (window.ZSCHVisits ? window.ZSCHVisits.clock(t.getHours() * 60 + t.getMinutes()) : pad(t.getHours()) + ':' + pad(t.getMinutes())) + ' ';   // as the Week writes it
		var who = (ev.scope === 'shared' && ev.owner_name && !D.one) ? (firstName(ev.owner_name) + ': ') : '';
		pill.appendChild(document.createTextNode(time + who + (ev.title || '(untitled)')));
		pill.title = (ev.owner_name ? ev.owner_name + ' · ' : '') + (ev.is_all_day ? 'All day' : fmtTimeRange(ev)) + ' · ' + (ev.title || '');
		pill.addEventListener('click', function (e) { e.stopPropagation(); openEditor(ev); });
		return pill;
	}

	function firstName(name) { return String(name || '').trim().split(/\s+/)[0] || name; }

	function fmtTimeRange(ev) {
		var s = parseUTC(ev.start_utc), e = parseUTC(ev.end_utc);
		if (!s) { return ''; }
		var a = pad(s.getHours()) + ':' + pad(s.getMinutes());
		if (!e) { return a; }
		var b = pad(e.getHours()) + ':' + pad(e.getMinutes());
		return window.ZSCHVisits ? window.ZSCHVisits.range(a, b) : a + ' to ' + b;   // as the Week writes it
	}

	// ── day-detail popover: all events for a day, per person ───────────
	function openDayDetail(d) {
		var title = $('#zsch-day-title');
		var body = $('#zsch-day-body');
		if (!title || !body) { return; }
		title.textContent = DOW_FULL[d.getDay()] + ', ' + monthDay(d);
		body.innerHTML = '';

		var events = sortEvents(eventsOnDay(d));
		if (!events.length) {
			body.appendChild(el('div', 'zsch-w-empty', 'Nothing scheduled.'));
		} else {
			events.forEach(function (ev) {
				var row = el('button', 'zsch-w-dayrow');
				row.type = 'button';
				row.disabled = !!ev.busy_only;
				var dot = el('span', 'zsch-w-daydot');
				dot.style.background = ev.scope === 'shared' ? colorForOwner(ev.owner_user_id) : 'var(--zsch-personal, #0ea5e9)';
				row.appendChild(dot);
				var main = el('div', 'zsch-w-daymain');
				var top = el('div', 'zsch-w-daytitle', ev.title || '(untitled)');
				main.appendChild(top);
				var metaText = (ev.is_all_day ? 'All day' : fmtTimeRange(ev));
				if (ev.scope === 'shared' && ev.owner_name && !D.one) { metaText += ' · ' + ev.owner_name; }
				if (ev.location) { metaText += ' · ' + ev.location; }
				main.appendChild(el('div', 'zsch-w-daymeta', metaText));
				row.appendChild(main);
				// Tag: shared vs mine (text, not color-only).
				var tag = el('span', 'zsch-w-daytag ' + (ev.scope === 'shared' ? 'is-shared' : 'is-personal'), ev.scope === 'shared' ? 'Team' : 'Mine');
				if (!D.one) { row.appendChild(tag); }   // one person: everything is theirs
				row.addEventListener('click', function () { hideModal('#zsch-day-modal'); openEditor(ev); });
				body.appendChild(row);
			});
		}

		// "Add on this day" action (write users only).
		var addBtn = $('#zsch-day-add');
		if (addBtn) {
			addBtn.style.display = D.canWrite ? '' : 'none';
			if (books()) { addBtn.textContent = word('own_add'); }
			addBtn.onclick = function () { hideModal('#zsch-day-modal'); openEditorNew(d); };
		}
		showModal('#zsch-day-modal');
	}

	// ── rendering: availability painting ───────────────────────────
	// ── Availability as an hour grid ───────────────────────────────────────
	// Each day is modelled as DAY_SLOTS one-hour slots from DAY_START_H
	// to DAY_END_H (ZSCH_Visits::paint_hours(): 8 to 20, wider where the business
	// works longer). A slot is 'open', 'busy', or null (unset).
	var PAINT       = D.paint || {};
	var DAY_START_H = parseInt(PAINT.first, 10) >= 0 ? parseInt(PAINT.first, 10) : 8;
	var DAY_END_H   = parseInt(PAINT.last, 10) > DAY_START_H ? parseInt(PAINT.last, 10) : 20;
	var DAY_SLOTS   = DAY_END_H - DAY_START_H;

	function blocksOnDay(d, ownerId) {
		return state.availability.filter(function (b) {
			if (ownerId && parseInt(b.owner_user_id, 10) !== parseInt(ownerId, 10)) return false;
			var s = parseUTC(b.start_utc), e = parseUTC(b.end_utc);
			if (!s || !e) return false;
			var dayStart = new Date(d.getFullYear(), d.getMonth(), d.getDate(), 0, 0, 0);
			var dayEnd = new Date(d.getFullYear(), d.getMonth(), d.getDate(), 23, 59, 59);
			return s <= dayEnd && e >= dayStart;
		});
	}

	// Build the per-hour state array for a day from its stored blocks. Each
	// block is clamped to the window and rasterised onto the slots.
	// Later blocks win on overlap (last-writer), which matches how we re-save.
	function dayHourState(d, ownerId) {
		var slots = new Array(DAY_SLOTS).fill(null);
		var dayMid = new Date(d.getFullYear(), d.getMonth(), d.getDate(), 0, 0, 0).getTime();
		blocksOnDay(d, ownerId).forEach(function (b) {
			var s = parseUTC(b.start_utc), e = parseUTC(b.end_utc);
			if (!s || !e) return;
			// Hour offset from local midnight; clamp to the [START,END] window.
			var startH = (s.getTime() - dayMid) / 3600000;
			var endH   = (e.getTime() - dayMid) / 3600000;
			// All-day blocks (00:00–23:59:59) cover the whole window.
			var loSlot = Math.max(0, Math.floor(startH - DAY_START_H + 0.001));
			var hiSlot = Math.min(DAY_SLOTS, Math.ceil(endH - DAY_START_H - 0.001));
			for (var i = loSlot; i < hiSlot; i++) {
				if (i >= 0 && i < DAY_SLOTS) slots[i] = (b.kind === 'busy') ? 'busy' : 'open';
			}
		});
		return slots;
	}

	// Paint the colored segments of a day's bar from its slot array.
	function renderDayBar(track, slots) {
		// Clear existing segments (keep tick marks, which carry class is-tick).
		Array.prototype.slice.call(track.querySelectorAll('.zsch-w-seg')).forEach(function (n) { n.remove(); });
		var i = 0;
		while (i < DAY_SLOTS) {
			var v = slots[i], j = i;
			while (j < DAY_SLOTS && slots[j] === v) j++;
			if (v) {
				var seg = el('div', 'zsch-w-seg ' + (v === 'busy' ? 'is-busy' : 'is-open'));
				seg.style.top = (i / DAY_SLOTS * 100) + '%';
				seg.style.height = ((j - i) / DAY_SLOTS * 100) + '%';
				track.appendChild(seg);
			}
			i = j;
		}
	}

	function renderAvailability() {
		renderGridHead('#zsch-avail-head');
		var grid = $('#zsch-avail-grid');
		grid.innerHTML = '';
		var today = clockNow();
		buildGridDays().forEach(function (d) {
			var cell = el('div', 'zsch-w-cell zsch-w-cell--avail');
			cell.dataset.date = ymd(d); // Needed for drag hit-testing
			if (d.getMonth() !== state.cursor.getMonth()) cell.classList.add('is-out');
			if (sameDay(d, today)) cell.classList.add('is-today');

			var head = el('div', 'zsch-w-cellhd');
			head.appendChild(el('span', 'zsch-w-cellnum', String(d.getDate())));
			cell.appendChild(head);

			// The hour track, the first hour at the top, with a tick every 3 hours.
			var track = el('div', 'zsch-w-track');
			for (var t = 3; t < DAY_SLOTS; t += 3) {
				var tick = el('div', 'zsch-w-tick');
				tick.style.top = (t / DAY_SLOTS * 100) + '%';
				track.appendChild(tick);
			}
			cell.appendChild(track);

			renderDayBar(track, dayHourState(d, state.me));
			grid.appendChild(cell);
		});
		// (Re)bind the grid-level drag once the cells exist.
		bindAvailDrag();
	}

	// ── Drag-to-paint across the hour grid ─────────────────────────────────
	// Pointer drag on the availability grid paints hour-slots within the day it
	// began on. On pointerup that day is re-saved (its blocks replaced with clean
	// contiguous runs).
	var availDrag = { on: false, startCell: null, startSlot: null, dirty: {}, bound: false };

	function slotFromPointer(cell, clientY) {
		var track = cell.querySelector('.zsch-w-track');
		if (!track) return 0;
		var r = track.getBoundingClientRect();
		var f = Math.max(0, Math.min(0.9999, (clientY - r.top) / r.height));
		return Math.floor(f * DAY_SLOTS);
	}

	function paintModeVal() {
		// state.paintKind is 'open' | 'busy' | 'clear'
		return state.paintKind === 'clear' ? null : (state.paintKind === 'busy' ? 'busy' : 'open');
	}

	// Apply a slot range to a cell's LIVE slot model + repaint (no server yet).
	function applyPaint(cell, a, b) {
		if (!cell || !cell.dataset.date) return;
		var key = cell.dataset.date;
		if (!availDrag.dirty[key]) {
			// Snapshot the current slots for this day so we can re-save it whole.
			var d = parseYmd(key);
			var cur = dayHourState(d, state.me);
			// Keep the PRE-gesture model too — it powers the
			// overwrite-confirm chip and the 5s Undo toast (WCAG 2.5.2 abort/undo).
			availDrag.dirty[key] = { d: d, slots: cur, orig: cur.slice() };
		}
		var model = availDrag.dirty[key].slots;
		var lo = Math.min(a, b), hi = Math.max(a, b);
		var val = paintModeVal();
		for (var i = lo; i <= hi; i++) if (i >= 0 && i < DAY_SLOTS) model[i] = val;
		var track = cell.querySelector('.zsch-w-track');
		if (track) renderDayBar(track, model);
	}

	// ═════════════════════════════════════════════════════════════════
	// Availability interaction support module
	// ═════════════════════════════════════════════════════════════════

	function prettyDate(key) {
		var d = parseYmd(key);
		return window.ZSCHVisits ? window.ZSCHVisits.day(key) : DOW[d.getDay()] + ' ' + monthDay(d, true);
	}

	// ── press-progress ring (visual stand-in for haptics; iOS Safari has no
	//    Vibration API). A small ring that fills over LP_MS at the touch point. ──
	var pressRingEl = null;
	function showPressRing(cell, x, y) {
		hidePressRing();
		var r = document.createElement('div');
		r.className = 'zsch-press-ring';
		r.style.left = x + 'px';
		r.style.top  = y + 'px';
		document.body.appendChild(r);
		pressRingEl = r;
	}
	function hidePressRing() {
		if (pressRingEl && pressRingEl.parentNode) pressRingEl.parentNode.removeChild(pressRingEl);
		pressRingEl = null;
	}

	// ── one-time long-press hint (discoverability; shown max twice) ──
	function showLongPressHintOnce() {
		var n = 0;
		try { n = parseInt(localStorage.getItem('zsch_lp_hint') || '0', 10) || 0; } catch (e) {}
		if (n >= 2) return;
		try { localStorage.setItem('zsch_lp_hint', String(n + 1)); } catch (e) {}
		actionToast('Tip: press & hold any day to edit its hours precisely.', [], 6000);
	}

	// ── action toast: message + optional buttons, auto-dismiss ──
	var actionToastEl = null;
	function actionToast(msg, actions, ttlMs) {
		dismissActionToast();
		var t = document.createElement('div');
		t.className = 'zsch-action-toast';
		t.setAttribute('role', 'status');
		var span = document.createElement('span');
		span.textContent = msg;
		t.appendChild(span);
		(actions || []).forEach(function (a) {
			var b = document.createElement('button');
			b.type = 'button';
			b.className = 'zsch-at-btn';
			b.textContent = a.label;
			b.addEventListener('click', function () { dismissActionToast(); a.fn(); });
			t.appendChild(b);
		});
		document.body.appendChild(t);
		actionToastEl = t;
		setTimeout(function () { if (actionToastEl === t) dismissActionToast(); }, ttlMs || 5000);
	}
	function dismissActionToast() {
		if (actionToastEl && actionToastEl.parentNode) actionToastEl.parentNode.removeChild(actionToastEl);
		actionToastEl = null;
	}

	// ── save ONE day's slot model (delete existing blocks → POST contiguous
	//    runs): a painted day, the Day Editor's Save and Undo all go this way. ──
	function saveDayModel(d, slots) {
		var existing = blocksOnDay(d, state.me);
		var del = existing.map(function (b) { return api('/availability/' + b.id, { method: 'DELETE' }); });
		return Promise.all(del).then(function () {
			var creates = [];
			var i = 0;
			while (i < DAY_SLOTS) {
				var v = slots[i], j = i;
				while (j < DAY_SLOTS && slots[j] === v) j++;
				if (v) {
					var startLocal = ymd(d) + ' ' + pad(DAY_START_H + i) + ':00';
					var endLocal   = ymd(d) + ' ' + pad(DAY_START_H + j) + ':00';
					creates.push(api('/availability', {
						method: 'POST',
						body: {
							kind: (v === 'busy') ? 'busy' : 'open',
							start_local: startLocal,
							end_local: endLocal,
							is_all_day: false,
							time_zone: D.tz
						}
					}));
				}
				i = j;
			}
			return Promise.all(creates);
		});
	}

	// ── overwrite guard: if this gesture REPLACES previously-set hours, ask
	//    with an inline chip before saving; otherwise commit immediately.
	//    (WCAG 2.5.2 — completion on explicit up-event, plus abort/undo.) ──
	function maybeConfirmThenCommit(cell) {
		var key = cell && cell.dataset ? cell.dataset.date : '';
		var entry = key ? availDrag.dirty[key] : null;
		if (!entry) { commitDirtyDays(); return; }
		var origHad = false, changed = false;
		for (var i = 0; i < DAY_SLOTS; i++) {
			if (entry.orig[i]) origHad = true;
			if (entry.slots[i] !== entry.orig[i]) changed = true;
		}
		if (!changed) { availDrag.dirty = {}; return; } // no-op gesture
		if (!origHad) { commitDirtyDays(); return; }    // blank day — nothing to overwrite

		// Replacing existing hours → 1-tap confirm chip on the cell.
		var old = cell.querySelector('.zsch-confirm-chip');
		if (old) old.parentNode.removeChild(old);
		var chip = document.createElement('div');
		chip.className = 'zsch-confirm-chip';
		var q = document.createElement('span');
		q.textContent = 'Overwrite?';
		var ok = document.createElement('button');
		ok.type = 'button'; ok.className = 'zsch-chip-ok'; ok.textContent = '✓';
		ok.setAttribute('aria-label', 'Confirm overwrite');
		var no = document.createElement('button');
		no.type = 'button'; no.className = 'zsch-chip-no'; no.textContent = '✕';
		no.setAttribute('aria-label', 'Cancel');
		chip.appendChild(q); chip.appendChild(ok); chip.appendChild(no);
		cell.appendChild(chip);
		var cleanup = function () { if (chip.parentNode) chip.parentNode.removeChild(chip); };
		var restore = function () {
			var track = cell.querySelector('.zsch-w-track');
			if (track) renderDayBar(track, entry.orig);
			delete availDrag.dirty[key];
			cleanup();
		};
		ok.addEventListener('click', function () { cleanup(); commitDirtyDays(); });
		no.addEventListener('click', restore);
		setTimeout(function () { if (chip.parentNode) restore(); }, 6000); // timeout = safe default: keep what was there
	}

	// ── DAY EDITOR ("press on 2 and hold it… a big box where I can now drag
	//    more granularly"). Full-width hour track, Open/Busy/Clear kinds,
	//    explicit Save/Cancel — nothing writes until Save. ──
	function openDayEditor(key) {
		var d     = parseYmd(key);
		var model = dayHourState(d, state.me);
		var orig  = model.slice();
		var kind  = (state.paintKind === 'clear') ? 'open' : state.paintKind; // editor default: paint something

		var back = document.createElement('div');
		back.className = 'zsch-de-backdrop';
		var panel = document.createElement('div');
		panel.className = 'zsch-de';
		panel.setAttribute('role', 'dialog');
		panel.setAttribute('aria-label', 'Edit hours for ' + prettyDate(key));

		var head = document.createElement('div');
		head.className = 'zsch-de-head';
		var title = document.createElement('strong');
		title.textContent = prettyDate(key);
		var close = document.createElement('button');
		close.type = 'button'; close.className = 'zsch-de-close'; close.textContent = '✕';
		close.setAttribute('aria-label', 'Cancel');
		head.appendChild(title); head.appendChild(close);

		var kinds = document.createElement('div');
		kinds.className = 'zsch-de-kinds';
		[['open', 'Open'], ['busy', 'Busy'], ['clear', 'Clear']].forEach(function (k) {
			var b = document.createElement('button');
			b.type = 'button';
			b.className = 'zsch-de-kind' + (k[0] === kind ? ' is-on' : '');
			b.dataset.kind = k[0];
			b.textContent = k[1];
			b.addEventListener('click', function () {
				kind = k[0];
				kinds.querySelectorAll('.zsch-de-kind').forEach(function (x) { x.classList.remove('is-on'); });
				b.classList.add('is-on');
			});
			kinds.appendChild(b);
		});

		var track = document.createElement('div');
		track.className = 'zsch-de-track';
		var rows = [];
		for (var i = 0; i < DAY_SLOTS; i++) {
			var row = document.createElement('div');
			row.className = 'zsch-de-slot';
			row.dataset.slot = String(i);
			var lab = document.createElement('span');
			lab.className = 'zsch-de-lab';
			var h = DAY_START_H + i;
			lab.textContent = hourText(h);
			row.appendChild(lab);
			track.appendChild(row);
			rows.push(row);
		}
		function paintRows() {
			rows.forEach(function (row, i) {
				row.classList.toggle('is-open', model[i] === 'open');
				row.classList.toggle('is-busy', model[i] === 'busy');
			});
		}
		paintRows();

		var deDrag = { on: false, anchor: 0, snap: null };
		function slotFromY(y) {
			var r = track.getBoundingClientRect();
			var f = Math.min(0.999, Math.max(0, (y - r.top) / r.height));
			return Math.floor(f * DAY_SLOTS);
		}
		function applyRange(a, b) {
			var lo = Math.min(a, b), hi = Math.max(a, b);
			for (var i = 0; i < DAY_SLOTS; i++) model[i] = (i >= lo && i <= hi)
				? (kind === 'clear' ? null : kind)
				: deDrag.snap[i];
			paintRows();
		}
		track.addEventListener('pointerdown', function (e) {
			deDrag.on = true;
			deDrag.anchor = slotFromY(e.clientY);
			deDrag.snap = model.slice();
			applyRange(deDrag.anchor, deDrag.anchor);
			try { track.setPointerCapture(e.pointerId); } catch (x) {}
			e.preventDefault();
		});
		track.addEventListener('pointermove', function (e) {
			if (!deDrag.on) return;
			e.preventDefault();
			applyRange(deDrag.anchor, slotFromY(e.clientY));
		});
		var deEnd = function () { deDrag.on = false; deDrag.snap = null; };
		track.addEventListener('pointerup', deEnd);
		track.addEventListener('pointercancel', deEnd);

		var note = document.createElement('div');
		note.className = 'zsch-de-note';
		note.textContent = 'Drag across hours to paint. Appointments are not shown here.';

		var foot = document.createElement('div');
		foot.className = 'zsch-de-foot';
		var cancel = document.createElement('button');
		cancel.type = 'button'; cancel.className = 'zsch-de-cancel'; cancel.textContent = 'Cancel';
		var save = document.createElement('button');
		save.type = 'button'; save.className = 'zsch-de-save'; save.textContent = 'Save';
		foot.appendChild(cancel); foot.appendChild(save);

		panel.appendChild(head); panel.appendChild(kinds); panel.appendChild(track);
		panel.appendChild(note); panel.appendChild(foot);
		back.appendChild(panel);
		document.body.appendChild(back);

		var over = layer(function () { if (back.parentNode) back.parentNode.removeChild(back); });
		var closeAll = function () { over.close(); };
		close.addEventListener('click', closeAll);
		cancel.addEventListener('click', closeAll);
		back.addEventListener('click', function (e) { if (e.target === back) closeAll(); });

		save.addEventListener('click', function () {
			save.disabled = true;
			save.textContent = 'Saving…';
			saveDayModel(d, model)
				.then(function () { return loadAvailabilityMine(); })
				.then(renderAvailability)
				.then(function () {
					closeAll();
					actionToast(prettyDate(key) + ' saved', [
						{ label: 'Undo', fn: function () {
							saveDayModel(d, orig)
								.then(function () { return loadAvailabilityMine(); })
								.then(renderAvailability)
								.then(function () { toast('Restored'); });
						} }
					], 5000);
				})
				.catch(function () {
					save.disabled = false;
					save.textContent = 'Save';
					toast('Could not save hours', true);
				});
		});
	}

	// The drag is bound to each cell with pointer capture: once it begins on a
	// cell, every move/up goes to that cell, whatever lies above it (hit-testing
	// fails inside the theme's nested overflow:clip scrollers).
	//
	// ONE DAY PER GESTURE + LONG-PRESS DAY EDITOR + OVERWRITE GUARD.
	// A finger dragged across the grid would select many days and could overwrite
	// other ones, so it is one press per day: lift the thumb to get the next day.
	// A gesture affects ONLY the day it started on; a vertical
	// drag sets the hour range within that day. Press-and-hold
	// (500ms, 10px slop) opens the full-width DAY EDITOR (the pressed day as a big
	// box to drag in more finely);
	// a ✎ Edit-hours chip after any paint is the always-visible route to the
	// same editor (long-press is never the only path — discoverability). iOS
	// practice: implicit capture on the pressed cell only (never transferred to
	// a container — WebKit retargeting is unreliable); -webkit-touch-callout +
	// user-select suppressed in CSS; a visual press-progress ring stands in for
	// haptics (no Vibration API in iOS Safari); pointercancel = Safari claimed
	// the gesture for scrolling → abort with NOTHING painted or saved.
	var LP_MS      = 500; // long-press trigger (iOS system default ≈0.5s)
	var LP_SLOP_PX = 10;  // movement that cancels the long-press (iOS allowableMovement)

	function bindAvailDrag() {
		if (!D.canWrite) return;
		var cells = document.querySelectorAll('#zsch-avail-grid .zsch-w-cell--avail');
		Array.prototype.forEach.call(cells, function (cell) {
			if (cell._zschBound) return;
			cell._zschBound = true;

			// VoiceOver — name the day and both interactions.
			if (cell.dataset.date && !cell.getAttribute('aria-label')) {
				cell.setAttribute('role', 'button');
				cell.setAttribute('aria-label', prettyDate(cell.dataset.date) +
					' availability. Tap or drag to paint hours. Press and hold to edit hours precisely.');
			}

			var lp = { timer: null, fired: false, x0: 0, y0: 0, painted: false };

			// Android long-press context menu; iOS never fires contextmenu (the
			// CSS -webkit-touch-callout:none handles the iOS callout instead).
			cell.addEventListener('contextmenu', function (e) { e.preventDefault(); });

			cell.addEventListener('pointerdown', function (e) {
				if (cell.classList.contains('is-out') || !cell.dataset.date) return;
				availDrag.on        = true;
				availDrag.startCell = cell;
				availDrag.startSlot = slotFromPointer(cell, e.clientY);
				lp.fired = false; lp.painted = false; lp.x0 = e.clientX; lp.y0 = e.clientY;
				try { cell.setPointerCapture(e.pointerId); } catch (x) {}
				// Paint is DEFERRED until the press proves it's a paint (moves or
				// lifts) rather than a long-press — opening the editor must never
				// half-paint the day underneath it.
				showPressRing(cell, e.clientX, e.clientY);
				lp.timer = setTimeout(function () {
					lp.fired            = true;
					availDrag.on        = false;
					availDrag.startCell = null;
					availDrag.dirty     = {};
					hidePressRing();
					openDayEditor(cell.dataset.date);
				}, LP_MS);
				e.preventDefault();
			});

			cell.addEventListener('pointermove', function (e) {
				if (!availDrag.on || lp.fired) return;
				e.preventDefault();
				var moved = Math.abs(e.clientX - lp.x0) > LP_SLOP_PX
					|| Math.abs(e.clientY - lp.y0) > LP_SLOP_PX;
				if (!moved && !lp.painted) return; // still a candidate long-press
				if (lp.timer) { clearTimeout(lp.timer); lp.timer = null; hidePressRing(); }
				if (!lp.painted) {
					lp.painted = true;
					applyPaint(cell, availDrag.startSlot, availDrag.startSlot);
				}
				// ONE DAY PER GESTURE: movement outside the origin cell is ignored;
				// vertical drag adjusts the hour range WITHIN the pressed day only.
				applyPaint(availDrag.startCell, availDrag.startSlot, slotFromPointer(availDrag.startCell, e.clientY));
			});

			var end = function (e) {
				if (lp.timer) { clearTimeout(lp.timer); lp.timer = null; }
				hidePressRing();
				if (lp.fired) return;      // the Day Editor owns this gesture
				if (!availDrag.on) return;
				availDrag.on = false;
				var origin = availDrag.startCell || cell;
				availDrag.startCell = null;
				try { cell.releasePointerCapture(e.pointerId); } catch (x) {}
				if (e.type === 'pointercancel') {
					// Safari claimed the gesture (scroll) — abort with no changes.
					availDrag.dirty = {};
					return;
				}
				if (!lp.painted) {
					// Clean tap (no movement, released before the long-press fired):
					// paint the tapped hour slot.
					applyPaint(origin, availDrag.startSlot, availDrag.startSlot);
				}
				maybeConfirmThenCommit(origin);
			};
			cell.addEventListener('pointerup', end);
			cell.addEventListener('pointercancel', end);
		});
		showLongPressHintOnce();
	}

	// Re-save every day touched by the drag: delete its existing blocks, then
	// create one block per contiguous run of the same kind (open/busy). Cleared
	// slots become no block at all.
	function commitDirtyDays() {
		var keys = Object.keys(availDrag.dirty);
		if (!keys.length) return;
		var work = availDrag.dirty;
		availDrag.dirty = {};

		// The per-day delete+create wire logic lives in
		// saveDayModel() (shared with the Day Editor's Save and with Undo).
		var ops = keys.map(function (key) {
			var entry = work[key];
			return saveDayModel(entry.d, entry.slots);
		});

		Promise.all(ops)
			.then(function () { return loadAvailabilityMine(); })
			.then(renderAvailability)
			.then(function () {
				// The saved toast has UNDO (the hours as they were before the
				// gesture: WCAG 2.5.2 abort/undo) and ✎ EDIT HOURS (the always-visible route to the Day Editor,
				// so long-press is never the only path).
				var label = keys.length === 1 ? prettyDate(keys[0]) + ' saved' : 'Availability saved';
				actionToast(label, [
					{ label: '✎ Edit hours', fn: function () { openDayEditor(keys[0]); } },
					{ label: 'Undo', fn: function () {
						var undos = keys.map(function (key) {
							return saveDayModel(work[key].d, work[key].orig);
						});
						Promise.all(undos)
							.then(function () { return loadAvailabilityMine(); })
							.then(renderAvailability)
							.then(function () { toast('Restored'); })
							.catch(function () { toast('Could not restore', true); });
					} }
				], 5000);
			})
			.catch(function () { toast('Could not save availability', true); loadAvailabilityMine().then(renderAvailability); });
	}

	// ── rendering: team grid ───────────────────────────────────────
	function renderTeam() {
		var wrap = $('#zsch-team');
		wrap.innerHTML = '';

		// Glyph legend (color + symbol, so it's readable without color).
		var leg = el('div', 'zsch-w-glyphlegend');
		[['✓', 'is-open', 'Open'], ['✕', 'is-busy', 'Busy'], ['◐', 'is-mixed', 'Both']].forEach(function (g) {
			var item = el('span', 'zsch-w-glyphitem');
			var box = el('span', 'zsch-w-teamcell ' + g[1]);
			box.appendChild(el('span', 'zsch-w-teamglyph', g[0]));
			item.appendChild(box);
			item.appendChild(document.createTextNode(' ' + g[2]));
			leg.appendChild(item);
		});
		wrap.appendChild(leg);

		// Header row: day-of-month columns for the current month.
		var first = startOfMonth(state.cursor), last = endOfMonth(state.cursor);
		var nDays = last.getDate();

		var headRow = el('div', 'zsch-w-teamrow zsch-w-teamrow--head');
		headRow.appendChild(el('div', 'zsch-w-teamname', ''));
		var track = el('div', 'zsch-w-teamtrack');
		for (var i = 1; i <= nDays; i++) {
			var c = el('div', 'zsch-w-teamcol', String(i));
			track.appendChild(c);
		}
		headRow.appendChild(track);
		wrap.appendChild(headRow);

		if (!state.team.length) {
			wrap.appendChild(el('div', 'zsch-w-empty', 'No teammates have the Schedule app yet. Once they do, their open and busy days show here.'));
			return;
		}

		state.team.forEach(function (member) {
			var row = el('div', 'zsch-w-teamrow');
			var nameCell = el('div', 'zsch-w-teamname');
			var dot = el('span', 'zsch-w-legdot'); dot.style.background = colorForOwner(member.user_id);
			nameCell.appendChild(dot);
			nameCell.appendChild(document.createTextNode(member.name));
			row.appendChild(nameCell);

			var tr = el('div', 'zsch-w-teamtrack');
			for (var day = 1; day <= nDays; day++) {
				var dd = new Date(first.getFullYear(), first.getMonth(), day, 12, 0, 0);
				var blocks = (member.blocks || []).filter(function (b) {
					var s = parseUTC(b.start_utc), e = parseUTC(b.end_utc);
					if (!s || !e) return false;
					var ds = new Date(dd.getFullYear(), dd.getMonth(), dd.getDate(), 0, 0, 0);
					var de = new Date(dd.getFullYear(), dd.getMonth(), dd.getDate(), 23, 59, 59);
					return s <= de && e >= ds;
				});
				var cell = el('div', 'zsch-w-teamcell');
				var hasOpen = blocks.some(function (b) { return b.kind === 'open'; });
				var hasBusy = blocks.some(function (b) { return b.kind === 'busy'; });
				if (hasOpen) cell.classList.add('is-open');
				if (hasBusy) cell.classList.add('is-busy');
				// Never rely on color ALONE (accessibility): put a glyph in the cell
				// so open/busy is distinguishable without seeing color.
				//   ✓ = open, ✕ = busy, ◐ = both.
				if (hasOpen || hasBusy) {
					var glyph = (hasOpen && hasBusy) ? '◐' : (hasOpen ? '✓' : '✕');
					cell.appendChild(el('span', 'zsch-w-teamglyph', glyph));
					var stateWord = hasBusy && !hasOpen ? 'busy' : (hasOpen && !hasBusy ? 'open' : 'partly available');
					var stateCap  = hasBusy && !hasOpen ? 'Busy' : (hasOpen && !hasBusy ? 'Open' : 'Open & busy');
					var when      = monthDay(dd);

					/* WHAT, not just WHEN, for work calendars. The server decides
					 * disclosure; this only renders what it was given. A personal
					 * account's blocks arrive with no title at all, so this list is
					 * empty for them and the tooltip is unchanged. Deduped because
					 * two feeds on one account can mirror the same meeting twice.
					 * Set as attribute text only, never parsed as HTML. */
					var titles = [];
					blocks.forEach(function (b) {
						var t = String(b.title || '').trim();
						if (t && titles.indexOf(t) === -1) { titles.push(t); }
					});

					cell.setAttribute('aria-label', member.name + ' ' + stateWord + ' ' + when + (titles.length ? ': ' + titles.join(', ') : ''));
					cell.title = member.name + ': ' + stateCap + ' · ' + when
						+ (titles.length ? '\n• ' + titles.join('\n• ') : '');
				}
				tr.appendChild(cell);
			}
			row.appendChild(tr);
			wrap.appendChild(row);
		});
	}

	// ── event editor modal ─────────────────────────────────────────

	/* Idempotency key for a create. Minted when the editor OPENS, not when Save
	 * is pressed, and NOT cleared on a failed save: every attempt at the same
	 * intended appointment — the first tap, an impatient second tap, a retry
	 * after the phone came back from the background — carries the same key, so
	 * the server resolves them to one appointment. Cleared once a save SUCCEEDS
	 * or a new editor opens. crypto.randomUUID() is missing on older mobile
	 * browsers, hence the fallbacks; uniqueness is all that is required — it is
	 * never a secret and never a token. */
	function newRequestId() {
		try {
			if (window.crypto && typeof window.crypto.randomUUID === 'function') {
				return window.crypto.randomUUID();
			}
			if (window.crypto && window.crypto.getRandomValues) {
				var b = new Uint8Array(16);
				window.crypto.getRandomValues(b);
				return Array.prototype.map.call(b, function (x) {
					return ('0' + x.toString(16)).slice(-2);
				}).join('');
			}
		} catch (e) {}
		return 'r' + Date.now().toString(36) + Math.random().toString(36).slice(2, 12);
	}

	/* ── Repeats ──────────────────────────────────────────────────────
	 * The dropdown's VALUE is the RRULE itself, so what the browser sends is
	 * exactly what the server validates. The presets are rebuilt whenever the
	 * start date changes, because "the second Tuesday of the month" has no
	 * meaning until there is a date. */
	var RRULE_DAYS = ['SU', 'MO', 'TU', 'WE', 'TH', 'FR', 'SA'];
	var DAY_NAMES = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
	var ORDINALS = ['', 'first', 'second', 'third', 'fourth'];

	/** The editor's start field as a local Date (datetime-local or date), or null. */
	function editorStartDate() {
		var f = $('#zsch-f-start');
		var v = f ? String(f.value || '') : '';
		var m = /^(\d{4})-(\d{2})-(\d{2})(?:T(\d{2}):(\d{2}))?/.exec(v);
		if (!m) { return null; }
		return new Date(+m[1], +m[2] - 1, +m[3], m[4] ? +m[4] : 12, m[5] ? +m[5] : 0, 0, 0);
	}

	/* Each has a kind (k), so that moving the date can keep "every week" and change the weekday with it. */
	function repeatPresets(d) {
		if (!d || isNaN(d.getTime())) { return [{ k: '', v: '', t: 'Does not repeat' }]; }
		var dow = d.getDay();
		var dom = d.getDate();
		var tok = RRULE_DAYS[dow];
		var nth = Math.ceil(dom / 7);
		var out = [
			{ k: '', v: '', t: 'Does not repeat' },
			{ k: 'day', v: 'FREQ=DAILY', t: 'Every day' },
			{ k: 'week', v: 'FREQ=WEEKLY;BYDAY=' + tok, t: 'Every week on ' + DAY_NAMES[dow] },
			{ k: 'weeks', v: 'FREQ=WEEKLY;INTERVAL=2;BYDAY=' + tok, t: 'Every 2 weeks on ' + DAY_NAMES[dow] },
			{ k: 'month', v: 'FREQ=MONTHLY;BYMONTHDAY=' + dom, t: 'Every month on day ' + dom }
		];
		/* The "nth weekday" preset only exists for the first four weeks: a fifth
		 * occurrence does not happen every month, so offering it would make a
		 * series that skips months without anybody being told. */
		if (nth <= 4) {
			out.push({ k: 'nth', v: 'FREQ=MONTHLY;BYDAY=' + nth + tok, t: 'Every month on the ' + ORDINALS[nth] + ' ' + DAY_NAMES[dow] });
		}
		out.push({ k: 'last', v: 'FREQ=MONTHLY;BYMONTHDAY=-1', t: 'Every month on the last day' });
		out.push({ k: 'year', v: 'FREQ=YEARLY', t: 'Every year on this date' });
		return out;
	}

	/** A rule in two: what it does (`base`, its parts in one order) and when it stops (`tail`: ";UNTIL=…" or ";COUNT=…"). */
	function ruleParts(rule) {
		var tail = '', base = String(rule || '').split(';').filter(function (p) {
			if (/^(UNTIL|COUNT)=/.test(p)) { tail += ';' + p; return false; }
			return p !== '';
		});
		return { base: base.sort().join(';'), tail: tail };
	}

	/** The kind of repeat a rule is for an appointment that starts on this day: one of the kinds above, or null. */
	function repeatKind(rule, d) {
		var base = ruleParts(rule).base;
		var o = repeatPresets(d).filter(function (x) { return ruleParts(x.v).base === base; })[0];
		return o ? o.k : null;
	}

	/** ", until Dec 16" or ", 10 times": when a rule stops, in words. */
	function tailWords(tail) {
		var u = /UNTIL=(\d{4})(\d{2})(\d{2})(?:T(\d{2})(\d{2})(\d{2})Z)?/.exec(tail), n = /COUNT=(\d+)/.exec(tail);
		if (n) { return ', ' + n[1] + (n[1] === '1' ? ' time' : ' times'); }
		if (!u) { return ''; }
		var d = u[4] ? parseUTC(u[1] + '-' + u[2] + '-' + u[3] + 'T' + u[4] + ':' + u[5] + ':' + u[6] + 'Z') : new Date(+u[1], +u[2] - 1, +u[3], 12);
		return ', until ' + monthDay(d, true) + (d.getFullYear() === clockNow().getFullYear() ? '' : ', ' + d.getFullYear());
	}

	var repeatFor = null;                 // the start the choices were last written for

	function buildRepeatOptions(keepRule) {
		var sel = $('#zsch-f-repeat');
		if (!sel) { return; }
		var d = editorStartDate(), opts = repeatPresets(d);
		var want = (typeof keepRule === 'string') ? keepRule : sel.value;
		if (typeof keepRule !== 'string' && want && d && repeatFor) {
			// The start was moved: "every week on Wednesday" goes along to the new weekday.
			var k = repeatKind(want, repeatFor);
			var to = opts.filter(function (o) { return o.k === k; })[0] || (k === 'nth' ? opts.filter(function (o) { return o.k === 'month'; })[0] : null);
			if (k && to) { want = to.v + ruleParts(want).tail; }
		}
		if (d) { repeatFor = d; }
		var parts = ruleParts(want), matched = !want;
		while (sel.firstChild) { sel.removeChild(sel.firstChild); }
		opts.forEach(function (o) {
			var is = o.v && ruleParts(o.v).base === parts.base;
			if (is) { matched = true; }
			var opt = document.createElement('option');
			opt.value = is ? want : o.v;      // as it is stored, with the day it stops
			opt.textContent = o.t + (is ? tailWords(parts.tail) : '');
			sel.appendChild(opt);
		});
		/* A rule none of the presets match (written by another calendar) is
		 * kept verbatim rather than snapped to the nearest preset, which would
		 * silently change when the job happens. */
		if (!matched) {
			var custom = document.createElement('option');
			custom.value = want;
			custom.textContent = 'As it was set in another calendar';
			sel.appendChild(custom);
		}
		sel.value = want || '';
		repeatNote();
	}

	function repeatNote() {
		var note = $('#zsch-f-repeat-note');
		var sel = $('#zsch-f-repeat');
		if (!note || !sel) { return; }
		var ev = state.editingEvent;
		if (ev && ev.is_instance) {
			note.hidden = false;
			note.textContent = 'This is one occurrence of a repeating appointment. Saving will ask what it should apply to.';
			return;
		}
		if (sel.value && !state.editingId) {
			note.hidden = false;
			note.textContent = 'Creates a repeating appointment. You can change or cancel single occurrences afterwards.';
			return;
		}
		note.hidden = true;
	}

	/* Rebuilt on every start change so moving the date moves the presets with
	 * it; the chosen rule is carried across rather than reset. Wired once. */
	function wireRepeatRebuild() {
		var f = $('#zsch-f-start');
		if (!f || f.dataset.zschRepeatWired) { return; }
		f.dataset.zschRepeatWired = '1';
		f.addEventListener('change', function () { buildRepeatOptions(); });
		var sel = $('#zsch-f-repeat');
		if (sel) { sel.addEventListener('change', repeatNote); }
	}

	/**
	 * Which occurrences does this apply to? Asked rather than assumed, with the
	 * SMALLEST scope first and focused: guessing "all" is how somebody moves a
	 * year of a job by accident. A delete asks in its own words. Built with DOM
	 * text only, inside the widget so it inherits the widget's colours.
	 */
	function askScope(cb, words) {
		words = words || {};
		var prompt = words.prompt || 'Apply your change to:';
		var lbl = words.labels || {};
		var wrap = el('div', 'zsch-scope-ask');
		var card = el('div', 'zsch-scope-card');
		card.setAttribute('role', 'dialog');
		card.setAttribute('aria-modal', 'true');
		card.setAttribute('aria-label', prompt);
		card.appendChild(el('h3', null, 'This appointment repeats'));
		card.appendChild(el('p', null, prompt));
		[['instance', lbl.instance || 'Just this one'],
			['following', lbl.following || 'This and all following'],
			['series', lbl.series || 'Every one'],
			['', 'Cancel']].forEach(function (pair) {
			var b = el('button', pair[0] ? null : 'zsch-scope-cancel', pair[1]);
			b.type = 'button';
			b.setAttribute('data-scope', pair[0]);
			card.appendChild(b);
		});
		wrap.appendChild(card);
		(root || document.body).appendChild(wrap);
		var picked = '', over = layer(function () {
			document.removeEventListener('keydown', onKey);
			if (wrap.parentNode) { wrap.parentNode.removeChild(wrap); }
			cb(picked);
		});
		function done(scope) { picked = scope; over.close(); }
		function onKey(e) { if (e.key === 'Escape') { done(''); } }
		document.addEventListener('keydown', onKey);
		wrap.addEventListener('click', function (e) {
			var b = e.target.closest ? e.target.closest('button[data-scope]') : null;
			if (!b && e.target !== wrap) { return; }
			done(b ? b.getAttribute('data-scope') : '');
		});
		var first = card.querySelector('button[data-scope="instance"]');
		if (first) { first.focus(); }
	}

	/* The two time fields. A field's type goes first: a date field drops a value with hours in it, and the other way round. */
	var timed = { start: '', end: '' };   // the hours that stood there before All day was ticked
	var from = '';                        // the start the end was set against

	/** Put a start and an end ('YYYY-MM-DDTHH:MM', or '') in the form, as days when it is all day. */
	function setTimes(start, end, allDay) {
		$('#zsch-f-allday').checked = !!allDay;
		[['#zsch-f-start', start], ['#zsch-f-end', end]].forEach(function (x) {
			var f = $(x[0]);
			f.type = allDay ? 'date' : 'datetime-local';
			f.value = allDay ? x[1].slice(0, 10) : x[1];
		});
		from = $('#zsch-f-start').value;
	}

	/** The start was changed: the end moves with it, so the appointment stays as long as it was. */
	function startMoved() {
		var f = $('#zsch-f-end'), at = function (v) { return v ? new Date(v.length > 10 ? v : v + 'T12:00').getTime() : NaN; };
		var was = at(from), is = at($('#zsch-f-start').value), end = at(f.value);
		if (isNaN(is)) { return; }           // half typed
		if (end >= was) { f.value = toInputLocal(new Date(end + is - was)).slice(0, f.value.length); }
		from = $('#zsch-f-start').value;
	}

	var seated = null;                    // an existing appointment's fields as the form was opened with them

	/**
	 * What somebody changed in the form, field by field. Only that is sent: the time a colleague gave the visit while this
	 * form stood open is not put back by a note, and a new title for a whole series leaves its days alone.
	 */
	function changed(data) {
		var out = {}, was = seated || {};
		Object.keys(data).forEach(function (k) {
			if (JSON.stringify(data[k]) !== JSON.stringify(was[k])) { out[k] = data[k]; }
		});
		if ('start_local' in out || 'end_local' in out || 'is_all_day' in out) {
			['start_local', 'end_local', 'is_all_day', 'time_zone'].forEach(function (k) { out[k] = data[k]; });
		}
		return out;
	}

	/** One person: an empty place on the calendar is for a visit (Jobs asks who, where, and when). Something of their own is this form. */
	function books() { var b = $('#zsch-add'); return !!(b && b.getAttribute('data-book') && window.ZJOBBook); }
	function bookVisit(day, hour) {
		var p = function (n) { return ('0' + n).slice(-2); };
		document.dispatchEvent(new CustomEvent('zjob_book', { detail: { day: day.getFullYear() + '-' + p(day.getMonth() + 1) + '-' + p(day.getDate()), time: typeof hour === 'number' && hour >= 0 && hour <= 23 ? p(hour) + ':00' : '' } }));
	}

	function openEditorNew(day, hour, own) {
		if (!own && books()) { bookVisit(day, hour); return; }
		seated = null;
		timed = { start: '', end: '' };
		if (!D.canWrite) return;
		fromJob(null);
		state.editingId = null;
		state.editingEvent = null;
		state.requestId = newRequestId();
		$('#zsch-modal-title').textContent = books() ? word('own_new') : 'New appointment';
		$('#zsch-delete').hidden = true;
		$('#zsch-f-title').value = '';
		// The day-tier's empty hour rows pass the tapped hour.
		var h = (typeof hour === 'number' && hour >= 0 && hour <= 23) ? hour : 9;
		var start = new Date(day.getFullYear(), day.getMonth(), day.getDate(), h, 0, 0), now = clockNow();
		if (typeof hour !== 'number' && start < now) {   // today, and no hour tapped: the next one offered, not this morning's
			var step = window.ZSCHVisits ? window.ZSCHVisits.times().step : 30;
			var soon = new Date(now.getFullYear(), now.getMonth(), now.getDate(), 0, Math.ceil((now.getHours() * 60 + now.getMinutes()) / step) * step);
			if (ymd(soon) === ymd(start)) { start = soon; }
		}
		var end = new Date(start); end.setHours(start.getHours() + 1);
		setTimes(toInputLocal(start), toInputLocal(end), false);
		$('#zsch-f-location').value = '';
		$('#zsch-f-scope').value = (state.scope === 'shared') ? 'shared' : 'personal';
		$('#zsch-f-busy').value = 'busy';
		$('#zsch-f-body').value = '';
		setInvites([], false);
		buildRepeatOptions('');
		wireRepeatRebuild();
		setEditorDisabled(false);
		lockTime(null);
		syncNote();
		setPeople([], state.me, '');
		projectFor(0, D.canWrite);
		showModal('#zsch-modal');
	}

	/* ── opened from a job ──────────────────────────────────────────────
	 * What a launch carries beside the fields: the token that says what the
	 * appointment is for, and whose calendar it goes on. Neither has a field in
	 * the form, so both are held here and sent when the appointment is made; the
	 * line at the top of the form says whose calendar it is. */
	var job = null;   // { token, owner } while the editor is open for a job
	var jobLine = null;   // writes the line at the top of the form, again when the people are known

	function word(key, value) { return String((D.words || {})[key] || '').replace('%s', value === undefined ? '' : String(value)); }

	/** Say what the form was filled in from and offer the free times, or take both away. */
	function fromJob(bundle) {
		var box = $('#zsch-from'), line = $('#zsch-from-line'), slots = $('#zsch-from-slots');
		job = null; jobLine = null;
		if (!box || !line || !slots) { return; }
		slots.textContent = '';
		box.hidden = !bundle;
		if (!bundle) { return; }
		var p = bundle.prefill || {}, owner = parseInt(p.owner_id, 10) || 0;
		job = { token: String(bundle.token || ''), owner: owner };
		var code = (bundle.facts || []).filter(function (f) { return f && f.label === 'code' && f.value; })[0];
		jobLine = function () {
			var who = state.roster.filter(function (m) { return parseInt(m.user_id, 10) === owner; })[0];
			line.textContent = [code ? word('from', code.value) : word('from_job'),
				who && owner !== state.me ? word('for_owner', who.name) : '',
				(bundle.suggest || []).length ? word('free') : ''].filter(Boolean).join(' ');
		};
		jobLine();
		var V = window.ZSCHVisits;
		(bundle.suggest || []).forEach(function (s) {
			var from = String(s.start_local || ''), to = String(s.end_local || '');
			var b = el('button', 'zsch-w-slot', V ? V.day(from.slice(0, 10)) + ', ' + V.range(from.slice(11, 16), to.slice(11, 16)) : from);
			b.type = 'button';
			b.addEventListener('click', function () { seat(from, to); });
			slots.appendChild(b);
		});
	}

	/** Put a start and an end ('Y-m-d H:i') in the form; without an end, so many minutes later. */
	function seat(from, to, minutes) {
		var at = function (s) { return /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/.test(String(s || '')) ? String(s).slice(0, 16).replace(' ', 'T') : ''; };
		var s = at(from), e = at(to);
		if (!s) { return false; }
		if (!e || e <= s) { e = toInputLocal(new Date(new Date(s).getTime() + (minutes || 60) * 60000)); }
		setTimes(s, e, false);
		buildRepeatOptions();
		return true;
	}

	/** Is the Schedule on the screen now, or parked behind another app's page? */
	function onScreen() {
		var r = root.getBoundingClientRect();
		return r.height > 0 && r.bottom > 0 && r.top < (window.innerHeight || 9999);
	}

	/**
	 * A new appointment filled in from a job. Everything in the bundle is a
	 * suggestion in a form a person still reads and saves. false: this page
	 * cannot, and the caller says so.
	 */
	window.zschOpenEditor = function (bundle) {
		if (!D.canWrite || D.pv || !bundle || !bundle.ok) { return false; }
		if (!onScreen() && typeof window.openApp === 'function') { window.openApp(D.appId); }
		var p = bundle.prefill || {}, free = (bundle.suggest || [])[0] || {};
		var minutes = parseInt(p.duration_min, 10) || 60;
		openEditorNew(clockNow());
		$('#zsch-f-title').value = p.title || '';
		$('#zsch-f-location').value = p.location || '';
		$('#zsch-f-body').value = p.body || '';
		setInvites(p.attendees || [], false);
		$('#zsch-f-scope').value = 'shared';   // a job's visit is the team's
		if (!seat(p.start_local, p.end_local, minutes) && !seat(free.start_local, free.end_local, minutes)) {
			seat($('#zsch-f-start').value, '', minutes);
		}
		fromJob(bundle);
		setPeople((p.participant_user_ids || []).map(byId), parseInt(p.owner_id, 10) || state.me, '');
		projectFor(0, false);   // it is that job's once it is saved
		syncNote();
		return true;
	};

	/** One appointment in the editor, by its id and a day it is on. */
	window.zschOpenAppointment = function (id, day) {
		api('/events?start=' + day + '&end=' + day + '&scope=all').then(function (res) {
			var ev = ((res && res.events) || []).filter(function (x) { return parseInt(x.id, 10) === parseInt(id, 10); })[0];
			if (ev && !ev.busy_only) { openEditor(ev); } else { toast(word('gone'), true); }
		});
	};

	function openEditor(ev) {
		if (ev.busy_only) { return; }
		if (ev.job_id && typeof window.openApp === 'function') { window.openApp('jobs', { job: ev.job_id }); return; }   // one person: a visit is its job, with who, where, and what to do next
		timed = { start: '', end: '' };
		fromJob(null);
		// Read-only viewers can open to view but not edit.
		state.editingId = ev.id;
		$('#zsch-modal-title').textContent = D.canWrite ? (books() ? word('own_edit') : 'Edit appointment') : 'Appointment';
		$('#zsch-delete').hidden = !D.canWrite;
		$('#zsch-f-title').value = ev.title || '';
		var s = parseUTC(ev.start_utc), e = parseUTC(ev.end_utc);
		setTimes(s ? toInputLocal(s) : '', e ? toInputLocal(e) : '', !!ev.is_all_day);
		$('#zsch-f-location').value = ev.location || '';
		$('#zsch-f-scope').value = ev.scope || 'personal';
		$('#zsch-f-busy').value = ev.busy_status || 'busy';
		$('#zsch-f-body').value = ev.body || '';
		setInvites(ev.attendees || [], true);
		/* Remembered so saveEditor knows whether it is holding ONE occurrence of
		 * a series — which changes what the save means, not just where it goes. */
		state.editingEvent = ev;
		buildRepeatOptions(ev.rrule || '');
		wireRepeatRebuild();
		seated = collectEditor();
		seated.kind = repeatKind(seated.rrule, editorStartDate());
		setEditorDisabled(!D.canWrite);
		syncNote();
		setPeople((ev.participant_ids || []).map(byId), parseInt(ev.owner_user_id, 10) || 0, ev.owner_name || '');
		if (ofSeries(ev) && !ev.is_override && D.canWrite) { sayPeople(word('every_day')); }
		lockTime(ev);
		if (D.calendars || crew.on.some(function (p) { return !p.name; })) { readPeople(); }   // whose calendar has it, or somebody the roster does not know
		projectFor(ev.id, false);
		showModal('#zsch-modal');
	}

	/** A time somebody else set is seen here, and asked about in the booking sheet; everything else is edited as before. */
	function lockTime(ev) {
		var asks = !!(ev && ev.asks && window.ZSCHBook), on = !!(ev && D.canWrite && (asks || ev.stays)), box = $('#zsch-ask-time');
		if (box) { box.hidden = !on; }
		if (!on) { return; }
		$('#zsch-ask-time-line').textContent = asks ? (ev.set_words ? ev.set_words + ' ' : '') + word('time_stays') : ev.stays;
		$('#zsch-ask-time-go').hidden = !asks;
		$('#zsch-ask-time-go').onclick = function () {
			hideModal('#zsch-modal');
			window.ZSCHBook.open({ appt: ev.id });
		};
		['#zsch-f-start', '#zsch-f-end', '#zsch-f-allday', '#zsch-f-repeat'].forEach(function (id) { $(id).disabled = true; });
		$('#zsch-delete').hidden = true;
	}

	/** Who asks for another time, and what became of what this person asked for: above every view. book.js draws it. */
	function drawAsks() {
		var host = $('#zsch-asks');
		if (host && window.ZSCHBook) { window.ZSCHBook.asks(host)(); }
	}

	function setEditorDisabled(disabled) {
		['#zsch-f-title', '#zsch-f-start', '#zsch-f-end', '#zsch-f-allday', '#zsch-f-location',
			'#zsch-f-scope', '#zsch-f-busy', '#zsch-f-body', '#zsch-f-attendees', '#zsch-f-repeat'].forEach(function (id) {
			var node = $(id);
			if (node) { node.disabled = disabled; }
		});
		$('#zsch-save').hidden = disabled;
	}

	/* ── invited by email ───────────────────────────────────────────────
	 * The box is there unless the business took it off. Without it nothing about
	 * the invitations is sent, so the ones made before stay, and are said. */
	function setInvites(list, made) {
		var box = $('#zsch-f-attendees'), line = $('#zsch-invited');
		if (box) { box.value = list.join(', '); }
		if (line) {
			line.textContent = !box && made && list.length ? word('invited', list.join(', ')) : '';
			line.hidden = !line.textContent;
		}
	}

	/* ── who is on it ───────────────────────────────────────────────────
	 * People with an account. On an appointment that is there already a press
	 * adds or removes them at once, at the participants' own doors; on a new one
	 * they go along with the save. Whoever is added sees the appointment, a
	 * private one too, and the hint says so before the press. The server decides
	 * who may change this and who can be added. `turn` counts what the editor was
	 * opened for: an answer that comes when it holds something else is dropped. */
	var crew = { on: [], owner: 0, ownerName: '', ownerCal: '', all: null, open: false, turn: 0, asked: 0, sending: false, touched: false };

	/** A person by id, from whoever was read last: { user_id, name, initials }. */
	function byId(id) {
		id = parseInt(id, 10);
		var is = function (p) { return parseInt(p.user_id, 10) === id; };
		var p = (crew.all || []).filter(is)[0] || crew.on.filter(is)[0] || state.roster.filter(is)[0];
		return { user_id: id, name: (p && p.name) || '', initials: (p && p.initials) || '' };
	}

	function setPeople(on, owner, ownerName) {
		crew.turn++;
		crew.on = on.filter(function (p) { return p.user_id !== owner; });
		crew.owner = owner;
		crew.ownerName = ownerName;
		crew.ownerCal = '';
		crew.all = null;
		crew.open = false;
		crew.sending = false;
		sayPeople('');
		drawPeople();
	}

	function sayPeople(text, isErr) {
		var n = $('#zsch-people-note');
		if (!n) { return; }
		n.textContent = text;
		n.classList.toggle('is-err', !!isErr);
	}

	/** Who is on the open appointment, as the server has it now. */
	function readPeople() {
		var turn = crew.turn, id = state.editingId;
		return api('/events/' + id + '/participants').then(function (res) {
			if (turn !== crew.turn || !res || !res.participants) { return; }
			crew.on = res.participants.map(function (p) { return { user_id: parseInt(p.user_id, 10), name: p.name || '', initials: p.initials || '', cal: p.writeback || 'off' }; });
			crew.ownerCal = res.owner_writeback || '';
			drawPeople();
		});
	}

	/** Who could be added, and who is free at the time in the form. The answer for an earlier time is dropped. */
	function readFree() {
		var turn = crew.turn, asked = ++crew.asked;
		sayPeople(word('checking'));
		return api('/people/free?start=' + encodeURIComponent($('#zsch-f-start').value) + '&end=' + encodeURIComponent($('#zsch-f-end').value) + '&exclude=' + (parseInt(state.editingId, 10) || 0)).then(function (res) {
			if (turn !== crew.turn || asked !== crew.asked) { return; }
			crew.all = res && res.success && res.people ? res.people : null;
			sayPeople(crew.all ? '' : word('no_people'), !crew.all);
			drawPeople();
		});
	}

	/** "Free", "Busy 9 to 10 AM", "Day off", or '' where nobody has said yet. */
	function freeWords(id) {
		var p = (crew.all || []).filter(function (x) { return parseInt(x.user_id, 10) === id; })[0], V = window.ZSCHVisits;
		if (!p || !p.state) { return ''; }
		if (p.state !== 'busy') { return word(p.state === 'off' ? 'day_off' : 'free_word'); }
		if (!V || (p.start === '00:00' && p.end === '24:00')) { return word('busy_word'); }
		return word('busy_at', (p.date !== $('#zsch-f-start').value.slice(0, 10) ? V.day(p.date) + ', ' : '') + V.range(p.start, p.end));
	}

	/** One person: a card on the appointment, or (`press`) a button that adds them. */
	function personCard(p, press) {
		var name = p.name || byId(p.user_id).name || (state.roster.length ? '#' + p.user_id : '\u2026'), says = freeWords(p.user_id), V = window.ZSCHVisits;
		var card = el(press ? 'button' : 'span', 'zsch-w-person');
		card.setAttribute('data-user', String(p.user_id));
		card.appendChild(el('span', 'zsch-w-person-dot', p.initials || (V ? V.initials({ name: name }) : name.charAt(0))));
		card.appendChild(el('span', 'zsch-w-person-name', p.user_id === state.me ? word('you', name) : name));
		if (says && (press || says !== word('free_word'))) {
			card.appendChild(el('span', 'zsch-w-person-more' + (says === word('free_word') ? '' : ' is-busy'), says));
		}
		/* Is it in this person's own calendar? Said for everybody, not only when it is: a blank would read as "fine". */
		if (!press && D.calendars && p.cal) {
			card.classList.add('has-cal');
			card.appendChild(el('span', 'zsch-w-person-cal is-' + p.cal, word('cal_' + p.cal) || word('cal_off')));
		}
		if (press) {
			card.type = 'button';
			card.disabled = crew.sending;
			card.addEventListener('click', press);
		}
		return card;
	}

	function drawPeople() {
		var on = $('#zsch-people-on'), add = $('#zsch-people-add'), list = $('#zsch-people-list'), hint = $('#zsch-people-hint');
		if (!on) { return; }
		on.textContent = '';
		if (crew.owner) { on.appendChild(personCard({ user_id: crew.owner, name: byId(crew.owner).name || crew.ownerName, cal: crew.ownerCal }, null)); }
		crew.on.forEach(function (p) {
			var card = personCard(p, null);
			if (D.canWrite) {
				var x = el('button', 'zsch-w-person-x', '\u2715');
				x.type = 'button';
				x.disabled = crew.sending;
				x.setAttribute('aria-label', word('remove', p.name || byId(p.user_id).name));
				x.addEventListener('click', function () { removePerson(p); });
				card.classList.add('has-x');
				card.appendChild(x);
			}
			on.appendChild(card);
		});
		if (!add || !list) { return; }
		add.setAttribute('aria-expanded', crew.open ? 'true' : 'false');
		list.hidden = hint.hidden = !crew.open;
		list.textContent = '';
		if (!crew.open || !crew.all) { return; }
		var there = [crew.owner].concat(crew.on.map(function (p) { return p.user_id; }));
		var left = crew.all.filter(function (p) { return there.indexOf(parseInt(p.user_id, 10)) < 0; });
		if (!left.length) { list.appendChild(el('p', 'zsch-w-hint', word('all_on'))); }
		left.forEach(function (p) {
			var who = { user_id: parseInt(p.user_id, 10), name: p.name || '', initials: p.initials || '' };
			list.appendChild(personCard(who, function () { addPerson(who); }));
		});
	}

	/** Keep the keyboard near where it was once the cards are new: the next person to add, else the button above them. */
	function backToPeople() {
		var next = crew.open ? $('#zsch-people-list').querySelector('button') : null, to = next || $('#zsch-people-add');
		if (to) { try { to.focus({ preventScroll: true }); } catch (e) { to.focus(); } }
	}

	/** Why a door refused, in words. */
	function whyNot(res, plain) {
		var said = String((res && (res.error || res.message)) || ''), known = { forbidden: 'not_yours', no_appointment: 'gone', test_visit: 'test_two' };
		return known[said] ? word(known[said]) : (/\s/.test(said) ? said : plain);
	}

	function sendPerson(path, opts, plain, landed) {
		if (crew.sending) { return; }
		var turn = crew.turn;
		crew.sending = true;
		sayPeople('');
		drawPeople();
		api(path, opts).then(function (res) {
			var ok = !!(res && res.ok && landed(res));
			if (ok) { crew.touched = true; }   // what is on the screen behind is read again when the editor closes
			if (turn !== crew.turn) { return; }
			crew.sending = false;
			if (!ok) { sayPeople(whyNot(res, plain), true); drawPeople(); backToPeople(); return; }
			readPeople().then(function () { if (turn === crew.turn) { drawPeople(); backToPeople(); } });
		});
	}

	function addPerson(p) {
		if (!state.editingId) {
			crew.on.push(p);
			drawPeople();
			backToPeople();
			return;
		}
		sendPerson('/events/' + state.editingId + '/participants', { method: 'POST', body: { user_ids: [p.user_id] } }, word('not_added', p.name), function (res) {
			return (res.skipped || []).map(Number).indexOf(p.user_id) < 0;
		});
	}

	function removePerson(p) {
		if (!state.editingId) {
			crew.on = crew.on.filter(function (x) { return x.user_id !== p.user_id; });
			drawPeople();
			backToPeople();
			return;
		}
		sendPerson('/events/' + state.editingId + '/participants/' + p.user_id, { method: 'DELETE' }, word('not_removed', p.name), function () { return true; });
	}

	/* ── which Project it is for ────────────────────────────────────────
	 * Asked once the editor is open. Nothing is attached without a press: what
	 * the title suggests is a question, never an answer. A Project's id is text. */
	var proj = { turn: 0, sending: false, touched: false, timer: 0 };

	/** The line for one appointment; for a new one (id 0) only that it has to be saved first, where that is worth saying. */
	function projectFor(id, sayWhy) {
		var box = $('#zsch-project'), turn = ++proj.turn;
		proj.sending = false;
		clearTimeout(proj.timer);
		if (!box) { return; }
		box.textContent = '';
		box.hidden = true;
		if (!D.projects) { return; }
		if (!id) {
			if (sayWhy) { projectHead(box); box.appendChild(el('p', 'zsch-w-hint', word('save_first'))); }
			return;
		}
		api('/events/' + id + '/project').then(function (res) {
			if (turn === proj.turn && res && res.success) { drawProject(id, res); }
		});
	}

	function projectHead(box) {
		box.textContent = '';
		box.hidden = false;
		box.appendChild(el('span', '', word('project')));
	}

	function drawProject(id, d) {
		var box = $('#zsch-project');
		projectHead(box);
		if (d.linked) {
			var row = el('div', 'zsch-w-prj-row');
			row.appendChild(el('span', 'zsch-w-prj-is', [d.linked.name, d.linked.code, d.linked.name ? '' : d.linked.place].filter(Boolean).join(' \u00b7 ')));
			if (d.can && D.canWrite) {
				var off = el('button', 'zsch-w-btn zsch-w-btn--ghost', word('take_off'));
				off.type = 'button';
				off.addEventListener('click', function () { sendProject(id, { method: 'DELETE' }); });
				row.appendChild(off);
			}
			box.appendChild(row);
			return;
		}
		if (d.held) { box.appendChild(el('p', 'zsch-w-hint', word('held'))); return; }
		if (!d.can || !D.canWrite) { box.hidden = true; return; }
		var q = el('input', '');
		q.type = 'search';
		q.id = 'zsch-f-project';
		q.placeholder = word('find_hint');
		q.setAttribute('aria-label', word('find'));
		q.setAttribute('autocomplete', 'off');
		box.appendChild(q);
		var list = el('div', 'zsch-w-prj-list');
		list.setAttribute('aria-live', 'polite');
		box.appendChild(list);
		var maybe = function () {
			list.textContent = '';
			if ((d.suggestions || []).length) {
				list.appendChild(el('p', 'zsch-w-hint', word('one_of')));
				projectRows(id, list, d.suggestions);
			}
		};
		maybe();
		var turn = proj.turn, last = 0;
		q.addEventListener('input', function () {
			var words = q.value.trim(), mine = ++last;
			clearTimeout(proj.timer);
			if (words.length < 2) { maybe(); return; }
			proj.timer = setTimeout(function () {
				api('/projects/search?q=' + encodeURIComponent(words)).then(function (res) {
					if (turn !== proj.turn || mine !== last) { return; }
					list.textContent = '';
					var found = (res && res.results) || [];
					if (!found.length) { list.appendChild(el('p', 'zsch-w-hint', word(res && res.success ? 'no_match' : 'not_saved'))); }
					projectRows(id, list, found);
				});
			}, 220);
		});
	}

	function projectRows(id, list, rows) {
		rows.forEach(function (p) {
			var b = el('button', 'zsch-w-prj-hit', p.name || p.code);
			b.type = 'button';
			b.setAttribute('data-project', String(p.id));
			// One that has its visit already would have it moved to this appointment: said before the press.
			b.appendChild(el('span', 'zsch-w-person-more', [p.name ? p.code : '', p.address, p.appointment_id ? word('has_visit') : ''].filter(Boolean).join(' \u00b7 ')));
			b.addEventListener('click', function () { sendProject(id, { method: 'POST', body: { project_id: String(p.id) } }); });
			list.appendChild(b);
		});
	}

	/** Attach or take off. The answer is the line as it is now; a refusal leaves it as it was and says why. */
	function sendProject(id, opts) {
		if (proj.sending) { return; }
		var turn = proj.turn, box = $('#zsch-project');
		proj.sending = true;
		api('/events/' + id + '/project', opts).then(function (res) {
			if (res && res.success) { proj.touched = true; }
			if (turn !== proj.turn) { return; }
			proj.sending = false;
			if (res && res.success) {
				Object.keys(res.filled || {}).forEach(function (k) {   // a place nobody had typed: in the form as well, and not a change of theirs
					var f = $({ title: '#zsch-f-title', location: '#zsch-f-location' }[k] || '#zsch-f-none');
					if (f && !f.value.trim()) { f.value = res.filled[k]; if (seated) { seated[k] = res.filled[k].trim(); } }
				});
				drawProject(id, res);
				var first = box.querySelector('button, input');
				if (first) { try { first.focus({ preventScroll: true }); } catch (e) { first.focus(); } }
				return;
			}
			var old = box.querySelector('.is-err'), p = el('p', 'zsch-w-hint is-err', whyNot(res, word('not_saved')));
			if (old) { old.parentNode.removeChild(old); }
			p.setAttribute('role', 'alert');
			box.appendChild(p);
		});
	}

	/** The editor is closed: when something was written while it stood open, what is on the screen behind is read again. */
	function editorClosed() {
		var again = crew.touched || proj.touched;
		crew.touched = proj.touched = false;
		crew.turn++;
		proj.turn++;
		clearTimeout(proj.timer);
		if (again) { refreshActiveView(); }
	}

	/** Where the appointment goes besides. Outlook is promised only to whose calendar goes there: a mailbox an administrator confirmed. */
	function syncNote() {
		var note = $('#zsch-sync-note'), team = $('#zsch-f-scope').value === 'shared';
		var owner = parseInt(state.editingEvent ? state.editingEvent.owner_user_id : (job && team ? job.owner : 0), 10) || state.me;
		if (!D.syncOn && !D.syncCompany) { note.textContent = 'Saved in Zorderz. The company\'s Outlook sync is off.'; return; }
		if (owner !== state.me) { note.textContent = team ? 'Will appear on the team calendar.' : 'Saved in Zorderz.'; return; }
		if (!D.syncOn) { note.textContent = (team ? 'Will appear on the team calendar.' : 'Saved in Zorderz.') + ' It does not go into your Outlook: an administrator has not confirmed your mailbox.'; return; }
		note.textContent = team
			? 'Will appear on the team calendar and sync to your Outlook.'
			: 'Will sync to your Outlook / Exchange calendar.';
	}

	function collectEditor() {
		var allDay = $('#zsch-f-allday').checked;
		var startV = $('#zsch-f-start').value;
		var endV = $('#zsch-f-end').value;
		var invites = $('#zsch-f-attendees');   // not there: nothing about the invitations is sent, and they stay as they are
		return {
			title: $('#zsch-f-title').value.trim(),
			body: $('#zsch-f-body').value.trim(),
			location: $('#zsch-f-location').value.trim(),
			start_local: fromInputLocal(startV),
			end_local: fromInputLocal(endV),
			is_all_day: allDay,
			calendar_scope: $('#zsch-f-scope').value,
			busy_status: $('#zsch-f-busy').value,
			attendees: invites ? invites.value.split(',').map(function (x) { return x.trim(); }).filter(Boolean) : undefined,
			time_zone: D.tz,
			// The rule as chosen in the dropdown. A rule the server refuses comes
			// back with the parser's own reason; it is never stored half-valid.
			rrule: ($('#zsch-f-repeat') ? $('#zsch-f-repeat').value : '')
		};
	}

	function saveEditor() {
		var data = collectEditor();
		if (!data.title && books()) { data.title = word('own_blank'); }   // one person: what it is need not be said
		if (!data.title) { toast('Give it a title', true); return; }
		if (!data.start_local || !data.end_local) { toast('Set a start and end', true); return; }

		// Only a CREATE needs the key: a PATCH already names the row it changes.
		if (!state.editingId) {
			data.client_request_id = state.requestId || (state.requestId = newRequestId());
			data.people = crew.on.map(function (p) { return p.user_id; });
			if (job) {
				data.intake_token = job.token;
				if (job.owner && data.calendar_scope === 'shared') { data.owner_id = job.owner; }
			}
		}

		/* ONE OCCURRENCE OR THE SERIES? Asked, never inferred, before the request
		 * goes out; the smallest scope is the default. */
		var ev = state.editingEvent, only = state.editingId ? changed(data) : null;
		if (only && !Object.keys(only).length) { hideModal('#zsch-modal'); return; }   // nothing to save
		if (state.editingId && ofSeries(ev)) {
			askScope(function (scope) {
				if (!scope) { return; }              // cancelled; nothing sent
				if (scope !== 'series' && (['calendar_scope', 'busy_status', 'attendees', 'is_all_day'].some(function (k) {
					return JSON.stringify(data[k]) !== JSON.stringify(seated[k]);
				}) || repeatKind(data.rrule, editorStartDate()) !== seated.kind)) {
					toast('Calendar, Show as, Repeats, All day, and Invite are the same for the whole series. Choose "Every one", or put them back.', true, 7000);
					return;
				}
				sendEditorSave(data, scope, ev, only);
			});
			return;
		}
		sendEditorSave(data, 'series', ev, only);
	}

	/** One day of a repeating appointment that is still there (a day that was moved outlives a series that is gone). */
	function ofSeries(ev) { return !!(ev && ev.is_instance && (!ev.is_override || ev.series_id)); }

	/** Whose row the three choices are about: the series', also from a day that was moved and has a row of its own. */
	function seriesRow(ev) { return parseInt(ev.series_id, 10) || state.editingId; }

	/**
	 * Did a write land? ONE answer, used by every write path in this file. The
	 * server answers every scoped write in one envelope carrying both `success`
	 * and `ok`; a bare appointment row (`id`) is accepted too, so the editor
	 * tells the truth about a write whatever shape the server it talks to uses.
	 */
	function wroteOk(res) {
		if (!res) { return false; }
		return !!(res.success || res.ok || res.id);
	}

	/**
	 * Send the save at the chosen scope. Three scopes are three different
	 * WRITES on three endpoints: "just this one" writes an override row, "this
	 * and following" splits the series, "every one" edits the master.
	 */
	function sendEditorSave(data, scope, ev, only) {
		var p;
		if (scope === 'instance') {
			p = api('/events/' + seriesRow(ev) + '/instance', {
				method: 'POST',
				/* recurrence_id is the occurrence's ORIGINAL start and is sent back
				 * UNCHANGED; sending the new time would leave a ghost at the old
				 * slot plus a duplicate at the new one. */
				body: {
					recurrence_id: ev.recurrence_id,
					start_local: data.start_local,
					end_local: data.end_local,
					title: data.title,
					body: data.body,
					location: data.location
				}
			});
		} else if (scope === 'following') {
			p = api('/events/' + seriesRow(ev) + '/split', {
				method: 'POST',
				body: {
					recurrence_id: ev.recurrence_id,
					start_local: data.start_local,
					end_local: data.end_local,
					rrule: 'rrule' in only ? data.rrule : undefined,   // the weekday it moved to
					title: data.title,
					body: data.body,
					location: data.location
				}
			});
		} else {
			// The form shows ONE day of a series: `recurrence_id` says which, so the server moves the others by as much.
			if (only && ofSeries(ev)) { only.recurrence_id = ev.recurrence_id; }
			p = state.editingId
				? api('/events/' + (ofSeries(ev) ? seriesRow(ev) : state.editingId), { method: 'PATCH', body: only })
				: api('/events', { method: 'POST', body: data });
		}

		$('#zsch-save').disabled = true;
		p.then(function (res) {
			$('#zsch-save').disabled = false;
			if (wroteOk(res)) {
				// The intent landed — the next save is a different appointment.
				state.requestId = null;
				crew.touched = proj.touched = false;   // everything is read again below
				hideModal('#zsch-modal');
				// Somebody picked for a new appointment who is not on it (they left meanwhile) is named.
				var there = data.people && res.appointment && res.appointment.participant_ids ? res.appointment.participant_ids.map(Number).concat(parseInt(res.appointment.owner_user_id, 10)) : null;
				var missing = !there ? '' : data.people.filter(function (id) { return there.indexOf(id) < 0; }).map(function (id) { return word('not_added', byId(id).name); }).join(' ');
				var synced = res.graph && res.graph.success && !res.graph.skipped;
				/* The confirmation says WHAT and WHEN, for 5 seconds. */
				var when = '';
				try {
					var sd = new Date(data.start_local), ed = new Date(data.end_local);
					if (!isNaN(sd) && !isNaN(ed)) {
						var from = pad(sd.getHours()) + ':' + pad(sd.getMinutes()), till = pad(ed.getHours()) + ':' + pad(ed.getMinutes());
						when = ': ' + prettyDate(ymd(sd)) + ', ' + (window.ZSCHVisits ? window.ZSCHVisits.range(from, till) : from + ' to ' + till);
					}
				} catch (e) {}
				var verb = state.editingId ? 'Updated' : 'Saved';
				toast(verb + when + (synced ? ' \u00b7 synced to Outlook' : '') + (missing ? '. ' + missing : ''), false, missing ? 8000 : 5000);
				refreshActiveView();
			} else {
				toast((res && (res.error || res.message)) || 'Could not save', true);
			}
		});
	}

	/**
	 * A DELETE ASKS WHICH, EXACTLY AS AN EDIT DOES. An expanded occurrence
	 * carries its series' id, so a plain delete from one occurrence would
	 * remove the whole series. The scope prompt replaces the confirm for a
	 * repeating appointment; a one-off still gets the plain confirm.
	 */
	function deleteEditor() {
		if (!state.editingId) return;
		var ev = state.editingEvent;
		if (ofSeries(ev)) {
			askScope(function (scope) {
				if (!scope) { return; }          // cancelled; nothing sent
				sendEditorDelete(scope, ev);
			}, {
				prompt: 'Delete:',
				labels: {
					instance: 'Just this one',
					following: 'This and all following',
					series: 'Every one in the series'
				}
			});
			return;
		}
		if (!window.confirm('Delete this appointment?')) return;
		sendEditorDelete('series', ev);
	}

	/**
	 * The sentence for `kept_split_off` on a delete answer. Built from a NUMBER:
	 * anything that is not a positive whole number says nothing, so a stray or
	 * hostile value can never reach the page. Mirrors
	 * ZSCH_Appointments::split_off_notice().
	 */
	function splitOffNote(n) {
		if (typeof n !== 'number' && typeof n !== 'string') { return ''; }
		if (typeof n === 'string' && !/^[0-9]+$/.test(n)) { return ''; }
		n = Number(n);
		if (!isFinite(n) || n < 1 || Math.floor(n) !== n) { return ''; }
		return n === 1
			? '1 split-off appointment from this series was kept.'
			: n + ' split-off appointments from this series were kept.';
	}

	/**
	 * Three scopes, three writes — the same rule the save path follows. Removing
	 * ONE occurrence is a cancellation (an EXDATE plus a cancelled override row),
	 * not a row delete, because the row it would delete belongs to the series.
	 */
	function sendEditorDelete(scope, ev) {
		var p;
		if (scope === 'instance') {
			p = api('/events/' + seriesRow(ev) + '/instance', {
				method: 'POST',
				// A REST body field of the /instance route (not an admin-ajax action).
				body: { 'action': 'cancel', recurrence_id: ev.recurrence_id }
			});
		} else if (scope === 'following') {
			p = api('/events/' + seriesRow(ev) + '/following', {
				method: 'DELETE',
				body: { recurrence_id: ev.recurrence_id }
			});
		} else {
			p = api('/events/' + (ofSeries(ev) ? seriesRow(ev) : state.editingId), { method: 'DELETE' });
		}
		p.then(function (res) {
			if (wroteOk(res)) {
				hideModal('#zsch-modal');
				/* A visit a "for all" edit split off this series is its own
				 * appointment now and survives the delete; say so, with the
				 * server's exact count. toast() sets text, never HTML. */
				var note = splitOffNote(res && res.kept_split_off);
				var done = scope === 'series' ? 'Deleted' : 'Removed';
				toast(note ? done + ' \u00b7 ' + note : done, false, note ? 8000 : undefined);
				refreshActiveView();
			} else {
				toast((res && res.error) || (res && res.message) || 'Could not delete', true);
			}
		});
	}

	// ── dictation ──────────────────────────────────────────────────
	var dictationSegments = [];

	function openDictate() {
		$('#zsch-dictate-input').value = '';
		$('#zsch-dictate-preview').innerHTML = '';
		dictationSegments = [];

		// Device-aware tip for the DEVICE's own dictation (no in-app recorder).
		var tip = $('#zsch-dictate-tip');
		if (tip) { tip.textContent = nativeDictationTip(); }

		showModal('#zsch-dictate-modal');

		// Auto-focus the field so the device keyboard opens. On iPad/iPhone the
		// keyboard's microphone key is right there; on a Mac the user presses
		// their own Dictation shortcut. We do NOT run any in-app speech recorder.
		// A short delay lets the modal paint before focusing (iOS needs this, and
		// it must be inside the user-gesture that opened the modal to pop the
		// keyboard reliably).
		var input = $('#zsch-dictate-input');
		if (input) {
			setTimeout(function () { try { input.focus(); } catch (e) {} }, 60);
		}
	}

	// A one-line hint telling the user how to start their device's dictation.
	function nativeDictationTip() {
		var ua = navigator.userAgent || '';
		var isiOS = /iPad|iPhone|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
		var isMac = /Macintosh|Mac OS X/.test(ua) && !isiOS;
		if (isiOS) {
			return 'Tip: tap the 🎤 on your keyboard, then speak. Tap Apply when done.';
		}
		if (isMac) {
			return 'Tip: press your Dictation key (Fn Fn, or 🎤) and speak, then Apply.';
		}
		return 'Tip: use your keyboard\'s voice-typing button and speak, then Apply.';
	}

	/* What somebody says about their days, read strictly: a phrase it does not know gives no date, never a guess. */
	var NOT_THERE = /\b(?:busy|book(?:ed)?|block(?:ed)?|unavailable|out|off|away|gone|holidays?|vacation|leave|sick|cannot|not (?:available|free|open|working|in|there)|(?:can|won|don|isn|aren)['’]?t)\b/;
	var THERE = /\b(?:open|free|available|working|work|not (?:busy|booked|out|off|away))\b/;
	var DAYS3 = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];
	var MONTHS3 = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];

	/**
	 * "off Monday and Thursday", "vacation Jan 4 to Jan 8", "busy until Friday": [ { kind, start_local, end_local, hours } ].
	 * `hours`: a time of day was said too. Days are whole here, and the page says so.
	 */
	function parseDictation(text) {
		text = String(text || '').toLowerCase().replace(/\b(\d{1,2}),\s*(\d{4})\b/g, '$1 $2').trim();
		var out = [], kinds = [];
		text.split(/\s*(?:[,;]|\.(?=\s|$)|\band\b|\bthen\b|\bbut\b)\s*/).forEach(function (part) {
			if (!part) { return; }
			var kind = /\bnot (?:busy|booked|out|off|away)\b/.test(part) ? 'open' : (NOT_THERE.test(part) ? 'busy' : (THERE.test(part) ? 'open' : ''));
			var seg = dictatedDays(part);
			if (!seg) {                      // "Dec 31, all day off": the word goes with the day before it
				if (kind && out.length && !out[out.length - 1].kind) { out[out.length - 1].kind = kind; }
				return;
			}
			seg.kind = kind;
			out.push(seg);
		});
		// A day without a word of its own goes with the one before it, else with the first word there is.
		var first = out.filter(function (s) { return s.kind; })[0];
		out.forEach(function (s, i) { if (!s.kind) { s.kind = i && out[i - 1].kind ? out[i - 1].kind : (first ? first.kind : 'open'); } });
		return out;
	}

	/** The day or days one part of a phrase names, or null. */
	function dictatedDays(part) {
		var clock = /\b(?:from\s+)?\d{1,2}(?::\d{2})?\s*(?:[ap]\.?m\.?)?\s*(?:to|until|till|-|–|—)\s*\d{1,2}(?::\d{2})?\s*[ap]\.?m\b\.?|\b\d{1,2}(?::\d{2})?\s*[ap]\.?m\b\.?|\b\d{1,2}:\d{2}\b|\b(?:morning|afternoon|evening|noon|night)s?\b/g;
		var plain = part.replace(clock, ' '), hours = plain !== part;
		plain = plain.replace(/\b(\d{4})-(\d{1,2})-(\d{1,2})\b/g, '$1_$2_$3');   // a date's own dashes are no "to"
		var today = clockNow();
		today = new Date(today.getFullYear(), today.getMonth(), today.getDate(), 12, 0, 0, 0);
		var give = function (a, b) { return { kind: '', start_local: ymd(a), end_local: ymd(b), hours: hours }; };

		var week = /\b(this|next) week\b/.exec(plain);
		if (week) {
			var ws = startOfWeek(today);
			if (week[1] === 'next') { ws = addDays(ws, 7); }
			return give(ws < today ? today : ws, addDays(ws < today ? startOfWeek(today) : ws, 6));
		}
		var two = /^(.*?)(?:\b(?:to|through|thru|until|till)\b|\s[-–—]\s|(\d)\s*[-–—]\s*(?=\d))(.+)$/.exec(plain);
		if (two) {
			var a = softDate(two[1] + (two[2] || ''), today), b = softDate(two[3], today, a);
			if (!a && b && /\b(?:until|till|through|thru)\b/.test(plain)) { a = { d: today }; }
			if (a && b) {
				while (b.d < a.d && b.week) { b.d = addDays(b.d, 7); }
				if (b.d < a.d && b.bare) { b.d = new Date(b.d.getFullYear() + 1, b.d.getMonth(), b.d.getDate(), 12); }
				return b.d < a.d ? null : give(a.d, b.d);
			}
			if (b && !a) { return give(b.d, b.d); }
			if (a) { return null; }               // half of a range was not understood
		}
		var one = softDate(plain, today);
		return one ? give(one.d, one.d) : null;
	}

	/** One day: { d, week: a weekday, bare: no year was said }, or null. `after`: the first day of a range this one ends. */
	function softDate(frag, today, after) {
		var m, i, day = null, month = null, year = null;
		frag = String(frag || '');
		var pick = function (y, mo, dy) {
			var d = new Date(y, mo, dy, 12, 0, 0, 0);
			return dy >= 1 && d.getMonth() === mo && d.getDate() === dy ? d : null;
		};
		if (/\btoday\b|\btonight\b/.test(frag)) { return { d: today }; }
		if (/\btomorrow\b/.test(frag)) { return { d: addDays(today, 1) }; }
		if ((m = /\b(\d{4})_(\d{1,2})_(\d{1,2})\b/.exec(frag))) { day = pick(+m[1], m[2] - 1, +m[3]); return day ? { d: day } : null; }
		m = /\b(sun|mon|tue|wed|thu|fri|sat)(?:day|sday|nesday|rsday|urday|s|rs|r)?\b/.exec(frag);
		if (m) {                              // the next one coming; "next Friday" is the one after it
			var diff = (DAYS3.indexOf(m[1]) - today.getDay() + 7) % 7 || 7;
			return { d: addDays(today, diff + (/\bnext\b/.test(frag) ? 7 : 0)), week: true };
		}
		if ((m = /\b(\d{1,2})[\/.](\d{1,2})(?:[\/.](\d{2,4}))?\b/.exec(frag))) {
			month = +(dayFirst() ? m[2] : m[1]) - 1; day = +(dayFirst() ? m[1] : m[2]); year = m[3] ? +m[3] : null;
		} else if ((m = /\b(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\.?\b/.exec(frag))) {
			month = MONTHS3.indexOf(m[1]);
			var rest = frag.slice(0, m.index) + ' ' + frag.slice(m.index + m[0].length);
			year = /\b(\d{4})\b/.exec(rest); year = year ? +year[1] : null;
			day = /\b(\d{1,2})(?:st|nd|rd|th)?\b/.exec(rest); day = day ? +day[1] : 0;
		} else if ((m = /\b(\d{1,2})(?:st|nd|rd|th)\b/.exec(frag)) || (after && (m = /^\s*(\d{1,2})\s*$/.exec(frag)))) {
			day = +m[1];                      // "the 24th": this month's, or the next one that has it
			var from = after ? after.d : today;
			for (i = 0; i < 3; i++) {
				var d = pick(from.getFullYear(), from.getMonth() + i > 11 ? from.getMonth() + i - 12 : from.getMonth() + i, day);
				if (d && from.getMonth() + i > 11) { d = pick(from.getFullYear() + 1, d.getMonth(), day); }
				if (d && d >= from) { return { d: d }; }
			}
			return null;
		}
		if (month === null || month < 0 || month > 11 || !day) { return null; }
		if (year !== null) { d = pick(year < 100 ? 2000 + year : year, month, day); return d ? { d: d } : null; }
		d = pick(today.getFullYear(), month, day);
		// One gone by for more than a month is meant for next year.
		if (d && (today - d) / 86400000 > 32) { d = pick(today.getFullYear() + 1, month, day); }
		return d ? { d: d, bare: true } : null;
	}

	function renderDictatePreview() {
		var box = $('#zsch-dictate-preview');
		box.innerHTML = '';
		if (!dictationSegments.length) { box.appendChild(el('span', 'zsch-w-hint', 'No dates detected yet.')); return; }
		dictationSegments.forEach(function (s) {
			var chip = el('div', 'zsch-w-segchip is-' + s.kind);
			var day = function (ymd) { return window.ZSCHVisits ? window.ZSCHVisits.day(ymd) : ymd; };
			chip.textContent = (s.kind === 'busy' ? 'Busy ' : 'Free ') + day(s.start_local) + (s.end_local !== s.start_local ? ' to ' + day(s.end_local) : '') + (s.hours ? ', the whole day' : '');
			box.appendChild(chip);
		});
		if (dictationSegments.some(function (s) { return s.hours; })) {
			box.appendChild(el('span', 'zsch-w-hint', 'Hours are not read here. For part of a day, press and hold it on the calendar.'));
		}
	}

	function applyDictation() {
		var text = $('#zsch-dictate-input').value;
		if (!dictationSegments.length) { dictationSegments = parseDictation(text); }
		if (!dictationSegments.length) { toast('Could not understand those dates. Try "off Friday" or "busy June 16 to June 18".', true, 5000); return; }
		api('/availability/dictate', {
			method: 'POST',
			body: { segments: dictationSegments, text: text, time_zone: D.tz }
		}).then(function (res) {
			if (res && res.success && res.created > 0) {
				hideModal('#zsch-dictate-modal');
				toast('Set ' + res.created + ' availability block' + (res.created > 1 ? 's' : ''));
				if (state.view === 'availability') { loadAvailabilityMine().then(renderAvailability); }
				else if (state.view === 'team') { loadTeam().then(renderTeam); }
			} else {
				toast((res && res.error) || 'Could not understand those dates', true);
			}
		});
	}

	// NOTE: We intentionally do NOT use the Web Speech API / any in-app speech
	// recorder. Dictation is delegated to the DEVICE's native input (the keyboard
	// microphone on iPad/iPhone, the Dictation shortcut on macOS). The text the
	// device produces lands in #zsch-dictate-input via its normal 'input' event,
	// which we already parse. This is more reliable, more private, and follows the
	// principle of least astonishment (it's the dictation users already know).

	// ── modal plumbing ─────────────────────────────────────────────
	/* What lies over the Schedule is a layer of the page (ZDZ.ui.layer()): Back closes it, and not the Schedule under it. */
	function layer(shut) {
		var ui = window.ZDZ && window.ZDZ.ui;
		return ui && ui.layer ? ui.layer(shut) : { close: shut, leave: function () {} };
	}
	var layers = {};
	function showModal(sel) {
		$(sel).hidden = false;
		document.addEventListener('keydown', escClose);
		if (!layers[sel]) { layers[sel] = layer(function () { layers[sel] = null; hideModal(sel); }); }
	}
	function hideModal(sel) {
		if (layers[sel]) { layers[sel].close(); return; }   // comes back here once its entry is taken care of
		var was = !$(sel).hidden;
		$(sel).hidden = true;
		document.removeEventListener('keydown', escClose);
		if (was && sel === '#zsch-modal') { editorClosed(); }
	}
	function escClose(e) {
		if (e.key !== 'Escape' || document.querySelector('.zsch-scope-ask')) { return; }   // the question over the editor hears it alone
		$all('.zsch-w-modal').forEach(function (m) { if (!m.hidden) { hideModal('#' + m.id); } });
	}
	/* Another app opens over this one with a dialog open: it goes along with the Schedule, or it would stand over that app and
	 * take Back from it, and it is there again with the Schedule, with what was typed. */
	var away = [];
	function ours(e) { return !!(root && e.detail && e.detail.container && e.detail.container.contains(root)); }
	document.addEventListener('zdz_app_blur', function (e) {
		if (!ours(e)) { return; }
		Object.keys(layers).forEach(function (sel) {
			if (!layers[sel]) { return; }
			layers[sel].leave();
			layers[sel] = null;
			$(sel).hidden = true;
			away.push(sel);
		});
	});
	document.addEventListener('zdz_app_focus', function (e) { if (ours(e)) { away.splice(0).forEach(showModal); } });

	// ── view switching ─────────────────────────────────────────────
	var PANES = { board: '#zsch-pane-board', month: '#zsch-pane-month', availability: '#zsch-pane-availability', team: '#zsch-pane-team' };

	function setView(v) {
		// The week is board.js's: a page kept from before it had one opens on the month.
		if (v === 'board' && !(window.ZSCHBoard && $('#zsch-board'))) { v = 'month'; }
		state.view = v;
		$all('.zsch-w-tab').forEach(function (t) {
			var on = t.dataset.view === v;
			t.classList.toggle('is-active', on);
			t.setAttribute('aria-selected', on ? 'true' : 'false');
		});
		$all('.zsch-w-pane').forEach(function (p) { p.classList.remove('is-active'); p.hidden = true; });
		var filters = $('#zsch-filters'), nav = $('.zsch-w-nav');
		if (filters) { filters.style.display = (v === 'month') ? '' : 'none'; }
		if (nav) { nav.style.display = (v === 'board' || (v === 'availability' && window.ZSCHDaysOff)) ? 'none' : ''; }   // the week has its own arrows, and days off need none
		var paneEl = $(PANES[v] || PANES.month);
		if (paneEl) { paneEl.classList.add('is-active'); paneEl.hidden = false; }
		refreshActiveView();
	}

	function refreshActiveView() {
		renderPeriod();
		if (state.view === 'board') {
			lastDataLoad = Date.now();
			window.ZSCHBoard.mount($('#zsch-board'));   // draws it the first time, reads it again after that
			return;
		}
		// Draw the structure SYNCHRONOUSLY first so the grid always appears even
		// before (or without) data — then overlay data when it arrives. This is
		// why the calendar can never render blank again: the cells exist
		// immediately; events just populate into them.
		if (state.view === 'month') {
			renderMonth();                              // empty grid now
			loadEvents().then(renderMonth);             // repaint with events
			if (window.ZSCHDaysOff) { window.ZSCHDaysOff.load().then(renderMonth); }
		} else if (state.view === 'availability' && window.ZSCHDaysOff) {
			window.ZSCHDaysOff.draw($('#zsch-days-off'));   // one person: which days, and no hours to paint
		} else if (state.view === 'availability') {
			renderAvailability();
			loadAvailabilityMine().then(renderAvailability);
		} else {
			renderTeam();
			loadTeam().then(renderTeam);
		}
	}

	// ── wire up ────────────────────────────────────────────────────
	function bind() {
		$('#zsch-prev').addEventListener('click', function () {
			if (V2 && state.view === 'month') { cascMonthStep(-1); return; }
			state.cursor = addMonths(state.cursor, -1); refreshActiveView();
		});
		$('#zsch-next').addEventListener('click', function () {
			if (V2 && state.view === 'month') { cascMonthStep(1); return; }
			state.cursor = addMonths(state.cursor, 1); refreshActiveView();
		});
		$('#zsch-today').addEventListener('click', function () {
			if (V2 && state.view === 'month') { cascToday(); return; }
			state.cursor = startOfMonth(clockNow()); refreshActiveView();
		});
		bindCascade();

		$all('.zsch-w-tab').forEach(function (t) { t.addEventListener('click', function () { setView(t.dataset.view); }); });

		$all('.zsch-w-chip').forEach(function (c) {
			c.addEventListener('click', function () {
				$all('.zsch-w-chip').forEach(function (x) { x.classList.remove('is-active'); });
				c.classList.add('is-active');
				state.scope = c.dataset.scope;
				renderLegend();
				loadEvents().then(renderMonth);
			});
		});

		var addBtn = $('#zsch-add');
		if (addBtn) addBtn.addEventListener('click', function () {
			var on = document.querySelector('.zsch-bd'), m = state.view === 'board' && on ? /^(\d{4})-(\d\d)-(\d\d)$/.exec(on.getAttribute('data-shows') || '') : null;   // the day they look at
			openEditorNew(m ? new Date(+m[1], +m[2] - 1, +m[3]) : clockNow());
		});
		document.addEventListener('zdz_app_launch', function (e) {   // openApp( 'scheduler', { own: '2027-01-05' } ): something of their own on that day
			var x = (e && e.detail) || {}, m = x.appId === 'scheduler' ? /^(\d{4})-(\d\d)-(\d\d)$/.exec((x.options || {}).own || '') : null;
			if (m) { setTimeout(function () { openEditorNew(new Date(+m[1], +m[2] - 1, +m[3]), undefined, true); }, 60); }
		});

		var syncBtn = $('#zsch-sync');
		if (syncBtn) syncBtn.addEventListener('click', function () {
			syncBtn.classList.add('is-spinning');
			api('/sync/now', { method: 'POST' }).then(function (res) {
				syncBtn.classList.remove('is-spinning');
				if (res && res.success) { toast('Pulled ' + (res.pulled || 0) + ' from Outlook'); refreshActiveView(); }
				else { toast((res && res.error) || 'Sync failed', true); }
			});
		});

		// Day-detail modal
		var dayClose = $('#zsch-day-close'), dayDone = $('#zsch-day-done');
		if (dayClose) { dayClose.addEventListener('click', function () { hideModal('#zsch-day-modal'); }); }
		if (dayDone) { dayDone.addEventListener('click', function () { hideModal('#zsch-day-modal'); }); }

		// Editor modal
		$('#zsch-modal-close').addEventListener('click', function () { hideModal('#zsch-modal'); });
		var addWho = $('#zsch-people-add');
		if (addWho) {
			addWho.addEventListener('click', function () {
				crew.open = !crew.open;
				if (crew.open) { crew.all = null; readFree(); } else { crew.asked++; sayPeople(''); }
				drawPeople();
			});
			['#zsch-f-start', '#zsch-f-end', '#zsch-f-allday'].forEach(function (f) {   // another time: free is asked again
				$(f).addEventListener('change', function () { if (crew.open) { setTimeout(readFree, 0); } });
			});
		}
		$('#zsch-cancel').addEventListener('click', function () { hideModal('#zsch-modal'); });
		$('#zsch-save').addEventListener('click', saveEditor);
		$('#zsch-delete').addEventListener('click', deleteEditor);
		$('#zsch-f-scope').addEventListener('change', syncNote);
		$('#zsch-f-allday').addEventListener('change', function () {
			var on = $('#zsch-f-allday').checked, a = $('#zsch-f-start').value, b = $('#zsch-f-end').value;
			if (on) { timed = { start: a.slice(10), end: b.slice(10) }; setTimes(a, b, true); return; }
			// Back to hours: the ones that stood there before, else 9 to 10.
			setTimes(a ? a + (timed.start || 'T09:00') : '', b ? b + (timed.end || 'T10:00') : '', false);
		});
		$('#zsch-f-start').addEventListener('change', startMoved);
		$('#zsch-f-end').addEventListener('change', function () { from = $('#zsch-f-start').value; });

		// Availability paint mode pills: open / busy / clear
		$('#zsch-paint-open').addEventListener('click', function () { setPaint('open'); });
		$('#zsch-paint-busy').addEventListener('click', function () { setPaint('busy'); });
		var clearBtn = $('#zsch-paint-clear');
		if (clearBtn) clearBtn.addEventListener('click', function () { setPaint('clear'); });
		$('#zsch-dictate').addEventListener('click', openDictate);

		// Dictation modal (native device dictation — no in-app recorder)
		$('#zsch-dictate-close').addEventListener('click', function () { hideModal('#zsch-dictate-modal'); });
		$('#zsch-dictate-cancel').addEventListener('click', function () { hideModal('#zsch-dictate-modal'); });
		$('#zsch-dictate-apply').addEventListener('click', applyDictation);
		var dictateInput = $('#zsch-dictate-input');
		if (dictateInput) {
			dictateInput.addEventListener('input', function () {
				dictationSegments = parseDictation(this.value);
				renderDictatePreview();
			});
			// Enter applies (so after speaking, the keyboard "done"/return submits).
			dictateInput.addEventListener('keydown', function (e) {
				if (e.key === 'Enter') { e.preventDefault(); applyDictation(); }
			});
		}
	}

	function setPaint(kind) {
		// Three paint modes — open (Available) | busy | clear (unset).
		state.paintKind = kind;
		var map = { open: '#zsch-paint-open', busy: '#zsch-paint-busy', clear: '#zsch-paint-clear' };
		Object.keys(map).forEach(function (k) {
			var btn = $(map[k]);
			if (btn) {
				var active = (k === kind);
				btn.classList.toggle('is-active', active);
				btn.setAttribute('aria-pressed', active ? 'true' : 'false');
			}
		});
		var label = $('#zsch-avail-mode');
		if (label) {
			label.textContent = 'Painting: ' + (kind === 'open' ? 'Free' : (kind === 'busy' ? 'Busy' : 'Clearing'));
		}
	}


	// ═════════════════════════════════════════════════════════════════
	// CASCADE CALENDAR.
	//   Line 1: month strip — 6 week-span buttons of day ticks. Tap a week
	//           → it loads into line 2. ‹ › step months.
	//   Line 2: the selected week as a 7-day row. Tap a day → line 3.
	//   Line 3: day agenda expands IN-FLOW beneath (no modal, no internal
	//           scroll — the widget grows downward per the overflow contract).
	// One padded month window from /events (windowParams unchanged),
	// re-projected three ways client-side. No new endpoints.
	// Tap-driven; swipe is enhancement-only (iOS edge guard, scroll-wins).
	// ═════════════════════════════════════════════════════════════════
	var V2 = !!(D.viewsV2 && D.viewsV2 !== '0' && D.viewsV2 !== 'no');
	var casc = { weekStart: null, openDay: null };

	function startOfWeek(d) {
		var x = new Date(d.getFullYear(), d.getMonth(), d.getDate(), 12, 0, 0, 0);
		x.setDate(x.getDate() - sinceWeekStart(x));
		return x;
	}
	function addDays(d, n) { var x = new Date(d); x.setDate(x.getDate() + n); return x; }

	// Which month "owns" a week = the month of its middle day (weekStart+3): the
	// one that holds 4 or more of its days.
	function owningMonth(weekStart) { return startOfMonth(addDays(weekStart, 3)); }

	function cascPersist() {
		try {
			localStorage.setItem('zsch_casc_v1', JSON.stringify({
				w: ymd(casc.weekStart), d: casc.openDay ? ymd(casc.openDay) : null
			}));
		} catch (e) { /* private mode — view state just won't persist */ }
	}
	function cascRestore() {
		var now = clockNow();
		casc.weekStart = startOfWeek(now);
		casc.openDay = null;
		try {
			var raw = localStorage.getItem('zsch_casc_v1');
			if (raw) {
				var st = JSON.parse(raw);
				var w = st && st.w ? parseYmd(st.w) : null;
				// Only restore recent context — a months-old stored week is
				// worse than defaulting to today (62d ≈ two month windows).
				if (w && !isNaN(w.getTime()) && Math.abs(w - now) / 86400000 <= 62) {
					casc.weekStart = startOfWeek(w);
					if (st.d) {
						var dd = parseYmd(st.d);
						if (dd && !isNaN(dd.getTime()) && startOfWeek(dd).getTime() === casc.weekStart.getTime()) {
							casc.openDay = dd;
						}
					}
				}
			}
		} catch (e) { /* corrupt storage → today */ }
		// The week with today in it: today's month, as the Today button says. (On January 1 the week is mostly December's.)
		state.cursor = casc.weekStart.getTime() === startOfWeek(now).getTime() && !casc.openDay ? startOfMonth(now) : owningMonth(casc.weekStart);
	}

	function cascWeeks() {
		var days = buildGridDays(), weeks = [];
		for (var i = 0; i < days.length; i += 7) { weeks.push(days.slice(i, i + 7)); }
		return weeks;
	}

	function renderCascade() {
		var wrap = $('#zsch-casc');
		if (!wrap) { return; }
		wrap.hidden = false;
		var gh = $('#zsch-grid-head'), gg = $('#zsch-grid');
		if (gh) { gh.hidden = true; }
		if (gg) { gg.hidden = true; }
		if (!casc.weekStart) { cascRestore(); }
		var weeks = cascWeeks();
		// Invariant (acceptance): the strip highlight ALWAYS matches line 2.
		// If the selected week isn't in the cursor month's 6-week grid (month
		// was stepped externally), snap to the week containing the 1st.
		var inGrid = false;
		for (var i = 0; i < weeks.length; i++) {
			if (weeks[i][0].getTime() === casc.weekStart.getTime()) { inGrid = true; break; }
		}
		if (!inGrid) {
			casc.weekStart = startOfWeek(startOfMonth(state.cursor));
			if (casc.openDay && startOfWeek(casc.openDay).getTime() !== casc.weekStart.getTime()) {
				casc.openDay = null;
			}
		}
		renderStrip(weeks);
		renderWeekRow();
		renderDayTier();
		cascPersist();
	}

	// ── Line 1: month strip ────────────────────────────────────────
	function renderStrip(weeks) {
		var strip = $('#zsch-casc-strip');
		if (!strip) { return; }
		strip.innerHTML = '';
		var today = clockNow();
		weeks.forEach(function (w) {
			var btn = el('button', 'zsch-cs-wk');
			btn.type = 'button';
			var isSel = (w[0].getTime() === casc.weekStart.getTime());
			if (isSel) { btn.classList.add('is-sel'); }
			var evCount = 0;
			// The week's first day and the 1st stand on each other when they are neighbors: the month on the page has its number.
			var first = w.map(function (d) { return d.getDate(); }).indexOf(1), close = first > 0 && first < 3;
			w.forEach(function (d) {
				var tick = el('span', 'zsch-cs-tick');
				if (d.getMonth() !== state.cursor.getMonth()) { tick.classList.add('is-out'); }
				var n = eventsOnDay(d).length;
				evCount += n;
				if (n > 0) { tick.classList.add('has-ev'); }
				if (n > 2) { tick.classList.add('has-many'); }
				if (sameDay(d, today)) { tick.classList.add('is-today'); }
				if ((d.getDay() === WEEK_START || d.getDate() === 1) && !(close && tick.classList.contains('is-out'))) {
					tick.classList.add('is-lbl');
					tick.appendChild(el('span', 'zsch-cs-num', String(d.getDate())));
				}
				btn.appendChild(tick);
			});
			btn.setAttribute('aria-label', 'Week of ' + monthDay(w[0], true) +
				(evCount ? ', ' + evCount + ' event' + (evCount > 1 ? 's' : '') : ', no events'));
			btn.setAttribute('aria-pressed', isSel ? 'true' : 'false');
			btn.addEventListener('click', function () {
				if (casc.weekStart.getTime() !== w[0].getTime()) {
					casc.weekStart = w[0];
					casc.openDay = null; // changing weeks closes the day tier
					renderCascade();
				}
			});
			strip.appendChild(btn);
		});
	}

	// ── Line 2: week row ───────────────────────────────────────────
	function renderWeekRow() {
		var row = $('#zsch-casc-week');
		if (!row) { return; }
		row.innerHTML = '';
		var today = clockNow();
		var wEnd = addDays(casc.weekStart, 6);
		var lbl = $('#zsch-casc-wklabel');
		if (lbl) {
			var oneMonth = wEnd.getMonth() === casc.weekStart.getMonth();
			lbl.textContent = (oneMonth && dayFirst() ? casc.weekStart.getDate() : monthDay(casc.weekStart, true)) +
				' to ' + (oneMonth && !dayFirst() ? wEnd.getDate() : monthDay(wEnd, true));
		}
		for (var i = 0; i < 7; i++) {
			(function (d) {
				var cell = el('button', 'zsch-cw-day');
				cell.type = 'button';
				cell.appendChild(el('span', 'zsch-cw-dow', DOW[d.getDay()].charAt(0)));
				cell.appendChild(el('span', 'zsch-cw-num', String(d.getDate())));
				var evs = sortEvents(eventsOnDay(d));
				var dots = el('span', 'zsch-cw-dots');
				evs.slice(0, 3).forEach(function (ev) {
					var dot = el('span', 'zsch-cw-dot');
					dot.style.background = (ev.scope === 'shared') ? colorForOwner(ev.owner_user_id) : 'var(--zsch-personal, #0ea5e9)';
					dots.appendChild(dot);
				});
				if (evs.length > 3) { dots.appendChild(el('span', 'zsch-cw-more', '+')); }
				cell.appendChild(dots);
				if (sameDay(d, today)) { cell.classList.add('is-today'); }
				if (d.getMonth() !== state.cursor.getMonth()) { cell.classList.add('is-out'); }
				var open = !!(casc.openDay && sameDay(d, casc.openDay));
				if (open) { cell.classList.add('is-open'); }
				cell.setAttribute('aria-expanded', open ? 'true' : 'false');
				cell.setAttribute('aria-label', DOW_FULL[d.getDay()] + ' ' + monthDay(d) +
					(evs.length ? ', ' + evs.length + ' event' + (evs.length > 1 ? 's' : '') : ', no events'));
				cell.addEventListener('click', function () {
					// Re-tap the open day → collapse (plan: collapse rules).
					casc.openDay = open ? null : d;
					renderCascade();
				});
				row.appendChild(cell);
			})(addDays(casc.weekStart, i));
		}
	}

	// ── Line 3: day drill-down (in-flow, no modal) ─────────────────
	function renderDayTier() {
		var tier = $('#zsch-casc-day');
		if (!tier) { return; }
		if (!casc.openDay) { tier.hidden = true; tier.innerHTML = ''; return; }
		tier.hidden = false;
		tier.innerHTML = '';
		var d = casc.openDay;
		tier.setAttribute('aria-label', 'Day agenda: ' + DOW_FULL[d.getDay()] + ' ' + monthDay(d));

		var hdr = el('div', 'zsch-cd-hdr');
		var prev = el('button', 'zsch-cd-nav'); prev.type = 'button';
		prev.setAttribute('aria-label', 'Previous day');
		prev.appendChild(chevSvg(true));
		var next = el('button', 'zsch-cd-nav'); next.type = 'button';
		next.setAttribute('aria-label', 'Next day');
		next.appendChild(chevSvg(false));
		var ttl = el('span', 'zsch-cd-title', DOW_FULL[d.getDay()] + ', ' + monthDay(d, true));
		var close = el('button', 'zsch-cd-close', '✕'); close.type = 'button';
		close.setAttribute('aria-label', 'Close day view');
		prev.addEventListener('click', function () { cascDayStep(-1); });
		next.addEventListener('click', function () { cascDayStep(1); });
		close.addEventListener('click', function () { casc.openDay = null; renderCascade(); });
		hdr.appendChild(prev); hdr.appendChild(ttl); hdr.appendChild(next); hdr.appendChild(close);
		tier.appendChild(hdr);

		var evs = sortEvents(eventsOnDay(d));
		var dayStart = new Date(d.getFullYear(), d.getMonth(), d.getDate(), 0, 0, 0);
		var pinned = [], timed = [];
		evs.forEach(function (ev) {
			var st = parseUTC(ev.start_utc);
			if (ev.is_all_day || (st && st < dayStart)) { pinned.push(ev); } else { timed.push(ev); }
		});
		if (pinned.length) {
			var prow = el('div', 'zsch-cd-row zsch-cd-row--pinned');
			prow.appendChild(el('span', 'zsch-cd-hlabel', 'All day'));
			var plane = el('div', 'zsch-cd-lane');
			pinned.forEach(function (ev) { plane.appendChild(cdChip(ev, true)); });
			prow.appendChild(plane);
			tier.appendChild(prow);
		}
		// 7am–8pm baseline; auto-extend so an outlier event is never hidden.
		var h0 = 7, h1 = 20;
		timed.forEach(function (ev) {
			var st = parseUTC(ev.start_utc);
			if (st) {
				if (st.getHours() < h0) { h0 = st.getHours(); }
				if (st.getHours() > h1) { h1 = st.getHours(); }
			}
		});
		var canAdd = D.canWrite && !D.isReadOnly;
		for (var h = h0; h <= h1; h++) {
			(function (h) {
				var rowl = el('div', 'zsch-cd-row');
				rowl.appendChild(el('span', 'zsch-cd-hlabel', hourText(h)));
				var inHour = timed.filter(function (ev) {
					var st = parseUTC(ev.start_utc);
					return st && st.getHours() === h;
				});
				if (inHour.length) {
					var lane = el('div', 'zsch-cd-lane');
					inHour.forEach(function (ev) { lane.appendChild(cdChip(ev, false)); });
					rowl.appendChild(lane);
				} else if (canAdd) {
					// Empty hour = a real button (visible affordance + a11y).
					var add = el('button', 'zsch-cd-lane zsch-cd-lane--add', '+');
					add.type = 'button';
					add.setAttribute('aria-label', 'Add appointment at ' + hourText(h) + ' on ' + monthDay(d, true));
					add.addEventListener('click', function () { openEditorNew(d, h); });
					rowl.appendChild(add);
					rowl.classList.add('is-empty');
				} else {
					rowl.appendChild(el('div', 'zsch-cd-lane zsch-cd-lane--blank'));
					rowl.classList.add('is-empty');
				}
				tier.appendChild(rowl);
			})(h);
		}
	}

	function cdChip(ev, pinnedFlag) {
		var b = el('button', 'zsch-cd-ev');
		b.type = 'button';
		b.disabled = !!ev.busy_only;
		var dot = el('span', 'zsch-cd-evdot');
		dot.style.background = (ev.scope === 'shared') ? colorForOwner(ev.owner_user_id) : 'var(--zsch-personal, #0ea5e9)';
		b.appendChild(dot);
		var t = pinnedFlag ? (ev.is_all_day ? 'All day' : 'Continues') : fmtTimeRange(ev);
		b.appendChild(el('span', 'zsch-cd-evtime', t));
		var who = (ev.scope === 'shared' && ev.owner_name) ? firstName(ev.owner_name) + ': ' : '';
		b.appendChild(el('span', 'zsch-cd-evttl', who + (ev.title || '(untitled)')));
		b.addEventListener('click', function () { openEditor(ev); });
		return b;
	}

	function chevSvg(left) {
		var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
		svg.setAttribute('width', '16'); svg.setAttribute('height', '16');
		svg.setAttribute('viewBox', '0 0 24 24'); svg.setAttribute('fill', 'none');
		svg.setAttribute('stroke', 'currentColor'); svg.setAttribute('stroke-width', '2.4');
		svg.setAttribute('stroke-linecap', 'round'); svg.setAttribute('stroke-linejoin', 'round');
		svg.setAttribute('aria-hidden', 'true');
		var pl = document.createElementNS('http://www.w3.org/2000/svg', 'polyline');
		pl.setAttribute('points', left ? '15 18 9 12 15 6' : '9 18 15 12 9 6');
		svg.appendChild(pl);
		return svg;
	}

	// ── navigation ─────────────────────────────────────────────────
	// Structure paints synchronously from date math; events repaint when the
	// new window resolves (same sync-then-async pattern as refreshActiveView).
	function cascReload() { renderMonth(); loadEvents().then(renderMonth); }

	function cascMonthStep(n) {
		state.cursor = addMonths(state.cursor, n);
		casc.weekStart = startOfWeek(startOfMonth(state.cursor));
		casc.openDay = null;
		renderPeriod();
		cascReload();
	}
	function cascWeekStep(n) {
		var ns = addDays(casc.weekStart, 7 * n);
		casc.weekStart = ns;
		casc.openDay = null;
		var owner = owningMonth(ns);
		if (owner.getTime() !== startOfMonth(state.cursor).getTime()) {
			state.cursor = owner;
			renderPeriod();
			cascReload();
		} else {
			renderCascade();
		}
	}
	function cascDayStep(n) {
		if (!casc.openDay) { return; }
		var nd = addDays(casc.openDay, n);
		casc.openDay = nd;
		var ws = startOfWeek(nd);
		if (ws.getTime() !== casc.weekStart.getTime()) {
			casc.weekStart = ws;
			var owner = owningMonth(ws);
			if (owner.getTime() !== startOfMonth(state.cursor).getTime()) {
				state.cursor = owner;
				renderPeriod();
				cascReload();
				return;
			}
		}
		renderCascade();
	}
	function cascToday() {
		var now = clockNow();
		var wasOpen = !!casc.openDay;
		state.cursor = startOfMonth(now);
		casc.weekStart = startOfWeek(now);
		casc.openDay = wasOpen ? new Date(now.getFullYear(), now.getMonth(), now.getDate(), 12, 0, 0, 0) : null;
		renderPeriod();
		cascReload();
	}

	// ── swipe (enhancement-only; chevrons are the guaranteed path) ─
	function cascSwipe(elm, fn) {
		if (!elm) { return; }
		var sx = null, sy = null, on = false, swallow = false;
		elm.addEventListener('pointerdown', function (e) {
			if (e.pointerType === 'mouse') { return; }
			var vw = window.innerWidth || 9999;
			// iOS edge-back-swipe guard: never claim gestures born at the
			// screen edges — Safari owns those.
			if (e.clientX < 24 || e.clientX > vw - 24) { return; }
			sx = e.clientX; sy = e.clientY; on = true; swallow = false;
		});
		elm.addEventListener('pointermove', function (e) {
			if (!on || sx === null) { return; }
			var dx = e.clientX - sx, dy = e.clientY - sy;
			if (Math.abs(dy) > 30 && Math.abs(dy) > Math.abs(dx)) { on = false; return; } // scroll wins
			if (Math.abs(dx) >= 48) {
				on = false; swallow = true;
				fn(dx < 0 ? 1 : -1);
			}
		});
		elm.addEventListener('pointercancel', function () { on = false; });
		elm.addEventListener('pointerup', function () { on = false; });
		// A 48px drag that ends over a child button would still click it —
		// swallow exactly one click after a fired swipe.
		elm.addEventListener('click', function (e) {
			if (swallow) { swallow = false; e.stopPropagation(); e.preventDefault(); }
		}, true);
	}

	function bindCascade() {
		if (!V2) { return; }
		var mp = $('#zsch-casc-mprev'), mn = $('#zsch-casc-mnext');
		var wp = $('#zsch-casc-wprev'), wn = $('#zsch-casc-wnext');
		if (mp) { mp.addEventListener('click', function () { cascMonthStep(-1); }); }
		if (mn) { mn.addEventListener('click', function () { cascMonthStep(1); }); }
		if (wp) { wp.addEventListener('click', function () { cascWeekStep(-1); }); }
		if (wn) { wn.addEventListener('click', function () { cascWeekStep(1); }); }
		cascSwipe($('#zsch-casc-strip'), cascMonthStep);
		cascSwipe($('#zsch-casc-week'), cascWeekStep);
	}

	// ── CROSS-APP AUTO-REFRESH ─────────────────────────────
	// A booking made in CHAT (the [ZSCH_BOOK] bridge) lands server-side with
	// no client signal, so the widget kept re-projecting its in-memory window
	// until a manual Today-tap/chevron.
	// Fix: reload the active view's data when it's STALE (>60s) and the user
	// plausibly just came back to it — (a) the widget re-enters the viewport,
	// (b) the PWA returns to the foreground, (c) a gentle 5-minute tick while
	// on screen. Never while the user is MID-SOMETHING: any open modal, the
	// day-hours editor, or uncommitted availability paint blocks the refresh
	// (their in-progress work must never repaint out from under them).
	var lastDataLoad = 0;

	function uiBusy() {
		if ($('#zsch-modal') && !$('#zsch-modal').hidden) { return true; }
		if ($('#zsch-day-modal') && !$('#zsch-day-modal').hidden) { return true; }
		if ($('#zsch-dictate-modal') && !$('#zsch-dictate-modal').hidden) { return true; }
		if (document.querySelector('.zsch-de-backdrop')) { return true; }        // day-hours editor open
		if (window.ZSCHBook && window.ZSCHBook.isOpen()) { return true; }        // somebody is booking a visit
		if (availDrag && availDrag.dirty && Object.keys(availDrag.dirty).length) { return true; } // uncommitted paint
		return false;
	}

	function autoRefresh() {
		// Staleness debounce 60s → 180s. The calendar auto-refresh is
		// driven by THREE overlapping triggers (5-min tick + IntersectionObserver
		// on-enter + every visibilitychange-visible); on a dashboard where the
		// calendar is usually in view, tab-focus/scroll churn was firing a
		// zorderz/v1/scheduler/events fetch as often as once a minute. Collapsing that to once
		// per 3 minutes cuts the events-endpoint volume ~50-65% — part of the
		// platform-wide request-rate reduction (WP Engine GES edge rate limiting).
		if ((Date.now() - lastDataLoad) <= 180000 || uiBusy()) { return; }
		drawAsks();
		lastDataLoad = Date.now(); // debounce concurrent triggers (IO + foreground can fire together)
		// On failure, push the next allowed refresh further out (error
		// backoff) so a struggling/ratelimited origin gets breathing room instead
		// of being retried at every trigger. Success paths re-stamp lastDataLoad.
		var onErr = function () { lastDataLoad = Date.now() + 180000; };
		if (state.view === 'board') {
			refreshActiveView();
		} else if (state.view === 'month') {
			loadEvents().then(renderMonth).catch(onErr);
		} else if (state.view === 'availability') {
			loadAvailabilityMine().then(renderAvailability).catch(onErr);
		} else {
			loadTeam().then(renderTeam).catch(onErr);
		}
	}

	if ('IntersectionObserver' in window && root) {
		try {
			new IntersectionObserver(function (entries) {
				for (var i = 0; i < entries.length; i++) {
					if (entries[i].isIntersecting && entries[i].intersectionRatio >= 0.25) { autoRefresh(); break; }
				}
			}, { threshold: [0.25] }).observe(root);
		} catch (e) { /* a browser without it: the other two triggers still cover */ }
	}
	document.addEventListener('visibilitychange', function () {
		if (!document.hidden) { autoRefresh(); }
	});
	// Another app made, moved or removed an appointment (Jobs sets a job's time): the events are stale now. A calendar
	// on screen reads them again at once; one out of view does so when it comes into view.
	document.addEventListener('zdz:schedule-changed', function () {
		if (state.view === 'board') { drawAsks(); return; }   // the week listens for itself
		lastDataLoad = 0;
		if (!root) { return; }
		var r = root.getBoundingClientRect();
		if (r.height > 0 && r.bottom > 0 && r.top < (window.innerHeight || 9999)) { autoRefresh(); }
	});
	setInterval(function () {
		if (!root) { return; }
		var r = root.getBoundingClientRect();
		if (r.bottom > 0 && r.top < (window.innerHeight || 9999)) { autoRefresh(); }
	}, 5 * 60 * 1000);

	// ── boot ───────────────────────────────────────────────────────
	// Render the calendar IMMEDIATELY — do not gate the first paint on any
	// network call. The roster (team colors/legend) loads in the background and
	// triggers a cheap re-render when it arrives; if it fails, the calendar
	// still works (events fall back to a default color).
	bind();
	if (V2) { cascRestore(); }         // restore selected week/day BEFORE the first load window is computed
	setView('board');                  // the week; without board.js, the month grid right away
	// (An account in Privacy View has the week alone, which brings its own people.)
	if (!D.pv) {
		(window.zdzWhenShown || function (el, fn) { fn(); })(root, function () {
			if (window.ZSCHBook) { drawAsks(); } else { window.addEventListener('load', drawAsks); }
			loadRoster().then(function () {
				renderLegend();
				// Repaint the active view so owner colors apply once the roster is known. The week has its own.
				if (state.view !== 'board') { refreshActiveView(); }
			});
		});
	}

	// ── self-healing render guard ──────────────────────────────────
	// Defence in depth: if for ANY reason the month grid is still empty a beat
	// after boot (a cached/!=expected asset, a race where this script ran before
	// the widget HTML was injected into the dashboard zone, an exception swallowed
	// upstream), force a re-render. This guarantees the calendar never sits blank.
	function ensureGridPainted(attempt) {
		attempt = attempt || 0;
		var grid = V2 ? document.getElementById('zsch-casc-strip') : document.getElementById('zsch-grid');
		if (grid && grid.children.length === 0 && state.view === 'month') {
			renderMonth();
		}
		// Retry a couple of times to cover slow DOM insertion, then stop.
		if (attempt < 3) {
			setTimeout(function () { ensureGridPainted(attempt + 1); }, 300);
		}
	}
	setTimeout(function () { ensureGridPainted(0); }, 250);

	// The theme fires this after it injects inline-widget HTML into the dashboard
	// zone. If our script happened to evaluate before that insertion, re-run the
	// active view now that our DOM is definitely present.
	document.addEventListener('zdz_widgets_rendered', function () {
		if (document.getElementById('zsch-grid') && !(state.view === 'board' && $('#zsch-board').firstChild)) {
			refreshActiveView();
		}
	});

	} // end start()

})();
