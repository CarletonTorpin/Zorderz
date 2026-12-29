/**
 * Zorderz Scheduler: what the booking sheet (book.js) and the week board (board.js) share.
 *
 *   ZSCHVisits.t( 'booked_for', 'Fri Nov 27', '2 to 4 PM' )   a sentence, in the site's language
 *   ZSCHVisits.api( '/board?start=2026-11-23' )               one question to the Schedule
 *   ZSCHVisits.day / range / week / clock                     days and times, written as the server writes them
 *
 * api() never fails: it gives the route's own answer, { success, … }, or { success: false, error } with a sentence to
 * show. It goes through the platform's kit (ZDZ.ui), so a lost signal and a slow server read the same everywhere.
 *
 * An account in Privacy View may send no REST request. Its page asks the same questions through admin-ajax: one listed
 * action for each, with plain fields only.
 *
 * Everything the page needs to know comes from zschVisits (ZSCH_Book_Assets::page_data()). A Project's id is text: it
 * is kept as it came and never read as a number.
 */
(function () {
	'use strict';

	if (window.ZSCHVisits) { return; }

	function data() { return window.zschVisits || {}; }

	/* ── words ─────────────────────────────────────────────────────── */

	/** One of the page's words, with its %s, %d or %1$s filled in. */
	function t(key) {
		var args = Array.prototype.slice.call(arguments, 1), next = 0;
		var s = (data().words || {})[key];
		return String(s === undefined ? '' : s).replace(/%(?:(\d+)\$)?[sd]/g, function (all, n) {
			var v = args[n ? n - 1 : next++];
			return v === undefined || v === null ? '' : String(v);
		});
	}

	/** What the business calls a kind of visit: kind( 'install' ).label, .book. */
	function kind(k) {
		var all = data().kinds || {};
		return all[k] || { label: '', book: '' };
	}

	/* ── elements: text is always text ─────────────────────────────── */

	function el(tag, cls, text) {
		var n = document.createElement(tag);
		if (cls) { n.className = cls; }
		if (text !== undefined && text !== null) { n.textContent = String(text); }
		return n;
	}

	function btn(cls, text, attrs) {
		var b = el('button', cls, text);
		b.type = 'button';
		Object.keys(attrs || {}).forEach(function (k) { b.setAttribute(k, attrs[k]); });
		return b;
	}

	/* ── times: minutes since midnight ─────────────────────────────── */

	/** '14:30' as 870, '24:00' as 1440; -1 for anything that is not a time. */
	function toMin(hm) {
		var m = /^(\d{1,2}):(\d{2})$/.exec(String(hm === undefined || hm === null ? '' : hm));
		var n = m && +m[2] < 60 ? (+m[1]) * 60 + (+m[2]) : -1;
		return n > 1440 ? -1 : n;
	}

	function two(n) { return (n < 10 ? '0' : '') + n; }
	function hhmm(n) { return two(Math.floor(n / 60)) + ':' + two(n % 60); }

	/** The times a visit may start and end: { first, last, step, usual }. */
	function times() {
		var g = data().times || {};
		return { first: +g.first || 0, last: +g.last || 1410, step: +g.step || 30, usual: +g.usual || +g.first || 0 };
	}

	/** 870 as "2:30 PM", or "14:30" where the clock has 24 hours; half false leaves AM and PM out. */
	function clock(n, half) {
		if (n >= 1440) { return t('midnight'); }
		if (+data().clock === 24) { return hhmm(n); }
		var h = Math.floor(n / 60), m = n % 60;
		return (h % 12 || 12) + (m ? ':' + two(m) : '') + (half === false ? '' : ' ' + t(h < 12 ? 'am' : 'pm'));
	}

	/** "2 to 4 PM", "11 AM to 1 PM", "14:00 to 16:00", "all day". */
	function range(a, b) {
		var x = toMin(a), y = toMin(b);
		if (x < 0 || y < 0 || (x === 0 && y === 1440)) { return t('all_day'); }
		var same = y < 1440 && (x < 720) === (y < 720);
		return t('to', clock(x, !same), clock(y));
	}

	/**
	 * Two times on the grid the sheet offers: the start rounded down, the end rounded up, both inside the offered
	 * hours. [ start, end ] as HH:MM, the end '' when there is none after the start; null without a start.
	 */
	function snap(a, b) {
		var g = times(), x = toMin(a), y = toMin(b);
		if (x < 0) { return null; }
		x = g.first + Math.floor((x - g.first) / g.step) * g.step;
		x = Math.max(g.first, Math.min(g.last - g.step, x));
		y = y < 0 ? -1 : Math.min(g.last, g.first + Math.ceil((y - g.first) / g.step) * g.step);
		return [hhmm(x), y > x ? hhmm(y) : ''];
	}

	/* ── days: 'YYYY-MM-DD', worked out in UTC so no clock change moves one ── */

	function parse(ymd) {
		var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(ymd || ''));
		var d = m ? new Date(Date.UTC(+m[1], +m[2] - 1, +m[3], 12)) : null;
		return d && d.getUTCMonth() === +m[2] - 1 ? d : null;
	}

	function write(d) { return d.getUTCFullYear() + '-' + two(d.getUTCMonth() + 1) + '-' + two(d.getUTCDate()); }

	function addDays(ymd, n) {
		var d = parse(ymd);
		if (!d) { return ''; }
		d.setUTCDate(d.getUTCDate() + n);
		return write(d);
	}

	/** One part of a day in the business's language: 'weekday', 'month'. */
	function part(d, what) {
		var how = { timeZone: 'UTC' };
		how[what] = 'short';
		try { return new Intl.DateTimeFormat(data().locale || 'en-US', how).format(d); } catch (e) { /* a language the browser refuses */ }
		return new Intl.DateTimeFormat('en-US', how).format(d);
	}

	/** "Nov 27", or "27 Nov" where the day comes first. */
	function monthDay(d) {
		var m = part(d, 'month'), n = d.getUTCDate();
		return data().day_first ? n + ' ' + m : m + ' ' + n;
	}

	/** "Fri Nov 27", or "Fri 27 Nov". */
	function day(ymd) {
		var d = parse(ymd);
		return d ? part(d, 'weekday') + ' ' + monthDay(d) : String(ymd || '');
	}

	/** The days from one to another: "Nov 23 to 29", "Nov 30 to Dec 6", "23 to 29 Nov". */
	function week(first, last) {
		var a = parse(first), b = parse(last);
		if (!a || !b) { return ''; }
		if (a.getUTCMonth() !== b.getUTCMonth()) { return t('to', monthDay(a), monthDay(b)); }
		return data().day_first ? t('to', a.getUTCDate(), monthDay(b)) : t('to', monthDay(a), b.getUTCDate());
	}

	/** Now, on the business's clock: { date: 'YYYY-MM-DD', min: minutes since midnight }. */
	function now() {
		var d = new Date();
		try {
			var p = {};
			new Intl.DateTimeFormat('en-US', { timeZone: data().tz || undefined, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' })
				.formatToParts(d).forEach(function (x) { p[x.type] = x.value; });
			return { date: p.year + '-' + p.month + '-' + p.day, min: (+p.hour % 24) * 60 + (+p.minute) };
		} catch (e) { /* a time zone the browser does not know: its own clock */ }
		return { date: d.getFullYear() + '-' + two(d.getMonth() + 1) + '-' + two(d.getDate()), min: d.getHours() * 60 + d.getMinutes() };
	}

	/* ── people ────────────────────────────────────────────────────── */

	function initials(p) {
		if (p && p.initials) { return String(p.initials); }
		var n = String((p && p.name) || '').trim().split(/\s+/);
		return ((n[0] || '').charAt(0) + (n.length > 1 ? n[n.length - 1].charAt(0) : '')).toUpperCase() || '?';
	}

	/**
	 * What to call each of these people in a small space, by id: the first name, with the next name's first letter where
	 * two share it. For an account in Privacy View the names are labels already ("Your administrator") and are kept whole,
	 * and so are the name of somebody who is no longer on the Schedule and "Someone who left", for an account that is gone.
	 */
	function shortNames(people) {
		var seen = {}, out = {};
		var parts = function (p) { return String(p.name || '').trim().split(/\s+/); };
		(people || []).forEach(function (p) { var f = parts(p)[0]; if (!p.former && !p.gone) { seen[f] = (seen[f] || 0) + 1; } });
		(people || []).forEach(function (p) {
			var n = parts(p), s = n[0];
			if (data().pv || p.former || p.gone) { out[+p.user_id] = String(p.name || ''); return; }
			if (seen[s] > 1 && n[1]) { s += ' ' + n[1].charAt(0); }
			out[+p.user_id] = p.me ? t('you', s) : s;
		});
		return out;
	}

	/** Street and town in one line, else the code. */
	function place(x) { return [x && x.street, x && x.city].filter(Boolean).join(', ') || String((x && x.code) || ''); }

	/* ── asking the server ─────────────────────────────────────────── */

	function kit(what) {
		var ui = window.ZDZ && window.ZDZ.ui;
		return ui && typeof ui[what] === 'function' ? ui : null;
	}

	function no(why) { return { success: false, error: String(why || '') || t('failed') }; }

	/** A site on plain links serves the API at ?rest_route=/…, so a path's own query joins with &. */
	function address(path) {
		var base = String(data().restUrl || '');
		return base + (base.indexOf('?') >= 0 ? String(path).replace('?', '&') : path);
	}

	function api(path, opts) {
		opts = opts || {};
		if (data().pv) { return byAjax(path, opts.body || {}); }
		var ui = kit('request');
		if (!ui || !data().restUrl) { return Promise.resolve(no(t('no_kit'))); }

		var send = function (again) {
			return ui.request(address(path), {
				method: opts.method || 'GET',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': data().nonce || '' },
				body: opts.body ? JSON.stringify(opts.body) : undefined,
				raw: true
			}).then(function (j) {
				if (!j || typeof j !== 'object') { return no(t('odd')); }
				return j.success === undefined && (j.code || j.message) ? no(j.message) : j;
			}, function (e) {
				/* The page has been open longer than its key lasts. A request turned away for that has done nothing, so a
				 * fresh key and one more try are safe. */
				if (!again && kit('ajax') && /rest_cookie_invalid_nonce/.test(String((e && e.body) || ''))) {
					return ui.ajax('zdz_fresh_nonce', {}).then(function (r) {
						if (!r || !r.rest) { return no(e.message); }
						data().nonce = r.rest;
						return send(true);
					}, function () { return no(e.message); });
				}
				return no(e && e.message);
			});
		};
		return send(false);
	}

	/** The admin-ajax action that asks what a path asks, with its fields; null when Privacy View has none. */
	function ajaxFor(path, body) {
		var u = String(path).split('?'), q = {}, m;
		(u[1] || '').split('&').filter(Boolean).forEach(function (kv) {
			var i = kv.indexOf('=');
			q[decodeURIComponent(i < 0 ? kv : kv.slice(0, i))] = i < 0 ? '' : decodeURIComponent(kv.slice(i + 1));
		});
		var when = { date: body.date || '', start: body.start || '', end: body.end || '', crew: (body.crew || []).slice() };
		if (u[0] === '/board') { return ['zsch_pv_board', { start: q.start || '', days: q.days || '' }]; }
		if (u[0] === '/book/options') { return ['zsch_pv_options', { ns: q.ns || '', ref: q.ref || '', appt: q.appt || '' }]; }
		if (u[0] === '/book/days') {
			return ['zsch_pv_days', { user_ids: String(q.user_ids || '').split(',').filter(Boolean), from: q.from || '', count: q.count || '', exclude: q.exclude || '' }];
		}
		if (u[0] === '/book') {
			var s = body.shown || {};
			when.sheet = body.token || '';
			when.note = body.note || '';
			when.client_request_id = body.client_request_id || '';
			when.shown_date = s.date || '';
			when.shown_start = s.start || '';
			when.shown_end = s.end || '';
			return ['zsch_pv_book', when];
		}
		if ((m = /^\/book\/(\d+)\/move$/.exec(u[0]))) {
			when.id = m[1];
			when.client_request_id = body.client_request_id || '';
			return ['zsch_pv_move', when];
		}
		if ((m = /^\/book\/(\d+)\/cancel$/.exec(u[0]))) { return ['zsch_pv_cancel', { id: m[1] }]; }
		return null;
	}

	function byAjax(path, body) {
		var ui = kit('ajax'), ask = ajaxFor(path, body);
		if (!ui) { return Promise.resolve(no(t('no_kit'))); }
		if (!ask) { return Promise.resolve(no(t('pv_closed'))); }
		ask[1].nonce = data().pvNonce || '';
		return ui.ajax(ask[0], ask[1]).then(function (j) {
			return j && typeof j === 'object' ? j : no(t('odd'));
		}, function (e) { return no(e && e.message); });
	}

	/* ── telling the rest of the page ──────────────────────────────── */

	/** One event of ours, and the one every calendar on the page listens for; that one alone without a name. */
	function tell(name, detail) {
		[[name, detail], ['zdz:schedule-changed', { source: 'scheduler' }]].forEach(function (e) {
			if (!e[0]) { return; }
			try { document.dispatchEvent(new CustomEvent(e[0], { detail: e[1], bubbles: true })); } catch (x) { /* a very old browser */ }
		});
	}

	window.ZSCHVisits = {
		data: data, t: t, kind: kind, el: el, btn: btn,
		toMin: toMin, hhmm: hhmm, times: times, clock: clock, range: range, snap: snap,
		addDays: addDays, day: day, week: week, now: now,
		initials: initials, shortNames: shortNames, place: place,
		kit: kit, api: api, tell: tell
	};
}());
