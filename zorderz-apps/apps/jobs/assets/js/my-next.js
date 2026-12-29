/**
 * Zorderz Jobs - "My next": the steps that are this person's to do now, what is coming up, and what they finished lately.
 *
 * The server works every step out (ZJOB_My_Next) and sends only this person's; this file draws them. Start opens the
 * app the step happens in (a Project in Projects, a job in Prep, a route in Doorhangers, a group of leads in Leads).
 * Nothing here decides who owns a step. What is coming up stands below today's steps, by its day, and is never counted.
 *
 * window.ZJOBMyNext = { load( listEl, post, got ), render( listEl, data ), count( data ) }
 * got( data ) is told what came (null when nothing did) before it is drawn, and answers false to keep it off the page.
 *
 * @package Zorderz\Jobs
 */
(function () {
	'use strict';

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}

	/* A moment by the business's clock (zjobWidget.tz, a zone's name or "+05:30"), as Projects and Schedule show it: a phone that
	   goes by another zone shows the same hour. Without a zone this browser knows, by its own clock. */
	function written(d, how) {
		var tz = (window.zjobWidget && window.zjobWidget.tz) || '', off = /^([+-])(\d\d):(\d\d)$/.exec(tz);
		if (off) { d = new Date(d.getTime() + (off[1] === '-' ? -1 : 1) * (off[2] * 60 + +off[3]) * 60000); }
		how.timeZone = off ? 'UTC' : (tz || undefined);
		try {
			return d.toLocaleString(undefined, how);
		} catch (e) {
			delete how.timeZone;
			return d.toLocaleString(undefined, how);
		}
	}

	/* A stored UTC time ("2026-01-15 18:05:00") as a day and an hour; the clock as the business writes it, where the page knows. */
	function when(utc) {
		var d = new Date(String(utc || '').replace(' ', 'T') + 'Z');
		if (isNaN(d.getTime())) { return ''; }
		var how = { weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }, own = (window.zdzData && window.zdzData.l10n) || {};
		if (typeof own.hour12 === 'boolean') { how.hour12 = own.hour12; }
		return written(d, how);
	}

	/* A stored UTC time as a day alone; a day ("2026-01-15") as that day, whatever any clock says. */
	function day(v) {
		var how = { weekday: 'short', month: 'short', day: 'numeric' }, whole = /^\d{4}-\d{2}-\d{2}$/.test(String(v || ''));
		var d = new Date(whole ? v + 'T12:00:00' : String(v || '').replace(' ', 'T') + 'Z');
		return isNaN(d.getTime()) ? '' : (whole ? d.toLocaleDateString(undefined, how) : written(d, how));
	}

	/* A word the server sent in the person's language (zjobWidget.words), else the plain English one. */
	function word(key, plain) {
		var w = (window.zjobWidget && window.zjobWidget.words) || {};
		return typeof w[key] === 'string' && w[key] !== '' ? w[key] : plain;
	}
	function say(key, plain, v) { return v ? word(key, plain).replace('%s', v) : ''; }

	var ICON = { install: 'hammer', cut: 'scissors', order: 'package', schedule: 'calendar-plus', walk: 'footprints', invoice: 'file-text', payment: 'wallet',
		follow: 'reply', leads: 'users', signs_pickup: 'signpost', signs_place: 'signpost', trailer_move: 'truck', trailer_drop: 'truck', mkt_finish: 'camera', zone_goal: 'target', see_ask: 'circle-help' };

	/* When: a visit's day and time; the day a route is due by; since when a group of leads has been waiting. */
	function whenOf(it) {
		if (it.step === 'walk') { return say('dueBy', 'by %s', day(it.due_by)); }
		if (it.step === 'leads') { return say('since', 'since %s', day(it.when)); }
		return it.when ? when(it.when) : '';
	}

	/* A small photo another app gave: only from this site's own photo server, which decides who is shown it. */
	function thumb(u) {
		return typeof u === 'string' && /^https?:\/\/[^\s"'<>?#]+\?(?:[^\s"'<>#]*&)?zdz_media=\d+(?:&[^\s"'<>#]*)?$/.test(u) && u.indexOf(window.location.protocol + '//' + window.location.host + '/') === 0;
	}

	/* Whose it is and in which town, with a Project's code beside it. A step of no Project names itself in the same words
	   (its street, its town, its paper), so none of them is said twice, and its code only when there is nothing else. */
	function whose(p) {
		var town = p.id || String(p.customer || '').indexOf(p.city) < 0 ? p.city : '';
		var said = [p.customer, town].filter(Boolean).join(' · ');
		var code = p.code && (p.id || !said) ? '<span class="zjob-next-code">' + esc(p.code) + '</span>' : '';
		return said || code ? '<div class="zjob-next-where">' + esc(said) + (said && code ? ' ' : '') + code + '</div>' : '';
	}

	function item(it, past) {
		var meta = past ? when(it.at) : whenOf(it);
		var pic = !past && thumb(it.thumb) ? '<img class="zjob-next-pic" src="' + esc(it.thumb) + '" alt="" width="40" height="40" loading="lazy" decoding="async">' : '<i data-lucide="' + esc(ICON[it.step] || 'circle') + '"></i>';
		var start = !past && it.start && it.start.app
			? '<button type="button" class="zjob-mini" data-next-start="' + esc(it.key) + '"><span>' + esc(it.start.label || 'Open') + '</span></button>' : '';
		return '<div class="zjob-next' + (it.held ? ' is-held' : '') + (it.top ? ' is-top' : '') + (it.upcoming ? ' is-later' : '') + (past ? ' is-past' : '') + '">' +
			'<div class="zjob-next-top">' + pic + '<strong>' + esc(it.label) + '</strong>' +
			(meta ? '<span class="zjob-next-when">' + esc(meta) + '</span>' : '') + '</div>' +
			whose(it.project || {}) +
			(!past && it.why ? '<div class="zjob-next-why">' + esc(it.why) + (it.cut_by ? ' ' + esc('Prepared by ' + it.cut_by + '.') : '') + '</div>' : '') +
			(start ? '<div class="zjob-next-act">' + start + '</div>' : '') + '</div>';
	}

	function render(listEl, data) {
		var present = (data && data.present) || [];
		var later = (data && data.later) || [];
		var past = (data && data.past) || [];
		var html = '';
		if (!present.length) {
			html += '<div class="zjob-empty">Nothing is waiting on you right now.</div>';
		} else {
			html += present.map(function (it) { return item(it, false); }).join('');
		}
		if (later.length) {
			html += '<h4 class="zjob-next-h">' + esc(word('comingUp', 'Coming up')) + '</h4>' + later.map(function (it) { return item(it, false); }).join('');
		}
		if (past.length) {
			html += '<h4 class="zjob-next-h">Done lately</h4>' + past.map(function (it) { return item(it, true); }).join('');
		}
		listEl.innerHTML = html;
		listEl._next = present.concat(later);
		if (window.lucide && typeof window.lucide.createIcons === 'function') {
			try { window.lucide.createIcons(); } catch (e) { /* non-fatal */ }
		}
	}

	function start(listEl, key) {
		var it = (listEl._next || []).filter(function (x) { return x.key === key; })[0];
		if (!it || !it.start || typeof window.openApp !== 'function') { return; }
		var opts = it.start.options || {};
		if (it.start.app === 'projects' && opts.project_id) {
			window.zjobOpenProject = { id: String(opts.project_id), at: opts.at ? String(opts.at) : (it.step === 'order' ? 'orders' : '') };
		}
		window.openApp(it.start.app, opts);
	}

	/* How many steps are waiting now. What is only coming is never counted. */
	function count(data) { return ((data && data.present) || []).length; }

	function load(listEl, post, got) {
		listEl.innerHTML = '<div class="zjob-empty zjob-loading">Loading&hellip;</div>';
		if (!listEl._nextWired) {
			listEl._nextWired = true;
			listEl.addEventListener('click', function (e) {
				var b = e.target.closest('[data-next-start]');
				if (b) { e.stopPropagation(); start(listEl, b.getAttribute('data-next-start')); }
			});
		}
		return post('zjob_my_next', {}).then(function (res) {
			var ok = !!(res && res.success);
			if (typeof got === 'function' && got(ok ? res.data : null) === false) { return; }
			if (!ok) {
				listEl.innerHTML = '<div class="zjob-empty">' + esc((res && res.data && res.data.message) || 'Your next steps could not be loaded.') + '</div>';
				return;
			}
			render(listEl, res.data);
		}).catch(function () {
			if (typeof got === 'function' && got(null) === false) { return; }
			listEl.innerHTML = '<div class="zjob-empty">Your next steps could not be loaded.</div>';
		});
	}

	window.ZJOBMyNext = { load: load, render: render, count: count };
})();
