/**
 * Zorderz Jobs - the Marketing side of Projects: door-hanger walks, trailers and yard signs, from the apps that keep them.
 *
 * READ ONLY. One request, zjob_marketing: the server asks each app, checks every item and decides who sees which
 * (ZJOB_Marketing). Here it is drawn: this week in one line, whose parts are filters; the kinds, and for whoever sees
 * everybody's also Mine (asked of the server) and one person; Now, Coming up, Done and Older; and a sheet that only
 * shows, with one button into the app the item is kept in, the photos taken there and its notes. The words are the
 * server's (window.zjobMarketing.words).
 *
 * window.ZJOBMarketing = { show( element ), refresh() }
 *
 * @package Zorderz\Jobs
 */
(function () {
	'use strict';

	function cfg() { return window.zjobMarketing || {}; }

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}

	/* A word of the page in the person's language, with what belongs in it: t('signsOf', 6, 4, 2). */
	function t(key) {
		var a = Array.prototype.slice.call(arguments, 1);
		var i = 0;
		var s = (cfg().words || {})[key];
		return String(s == null ? key : s).replace(/%(?:(\d)\$)?s/g, function (m, n) { var v = a[n ? n - 1 : i++]; return v == null ? '' : String(v); });
	}
	function many(n, one, more) { return t(n === 1 ? one : more, n); }

	function post(data) {
		var hub = window.zjobProjects || {};
		var body = new URLSearchParams();
		body.append('action', 'zjob_marketing');
		body.append('nonce', hub.nonce || '');
		Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
		return fetch(hub.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) { return r.json().catch(function () { return { success: false, data: { message: t('unread') } }; }); })
			.catch(function () { return { success: false, data: { message: t('noConn') } }; });
	}

	/* ---- what is known --------------------------------------------------------------------------------------------- */

	/* mineOnly: the list on the page is only the person's own, as the server said; mineAsked: what the Mine button asks
	   for. They differ while that list is on its way, or after it failed: the words follow the cards, not the button. */
	var st = { items: [], loaded: false, loading: false, err: '', everyone: false, mineOnly: false, mineAsked: false, older: false, partial: false, week: '', kind: '', who: '', asked: 0 };
	var box = null;

	var KINDS = [['hangers', 'hangers'], ['trailer', 'trailers'], ['signs', 'signs']];
	var SECTIONS = [['now', 'now', 'nowNote'], ['coming', 'coming', 'comingNote'], ['done', 'done', 'doneNote'], ['older', 'olderHead', 'olderNote']];
	/* How each kind says when it was placed, is due and came back. */
	var WHEN = {
		trailer: { placed: 'parked', due: 'dueBack', back: 'wasBack' },
		signs: { placed: 'placed', due: 'pickUp', back: 'pickedUp' },
		hangers: { placed: 'scheduled', due: 'dueBy', back: 'finished' }
	};
	var PLAIN = { placed: 'placed', due: 'due', back: 'wasBack' };
	var STATUS = { overdue: 'overdue', incomplete: 'incomplete', due: 'dueToday', walking: 'walking', out: 'out', planned: 'planned', back: 'isBack', done: 'done', called_off: 'calledOff' };
	var TONE = { overdue: 'need', incomplete: 'need', planned: 'plan', called_off: 'plan', back: 'done', done: 'done' };
	var APPS = { 'route-planner': 'planner', doorhangers: 'doors' };

	function isTest(it) { return /^pvtest:/.test(String(it.key || '')); } // a log somebody made to try things out: never counted
	function when(it) { return WHEN[it.kind] || PLAIN; }
	function kindName(it) { return it.kind === 'hangers' ? t('hangers') : (it.kind === 'signs' ? t('signs') : (it.title || (it.kind === 'trailer' ? t('trailer') : it.kind))); }
	function appName(app) { return APPS[app] ? t(APPS[app]) : t('itsApp'); }
	function ofPerson() { return st.items.filter(function (it) { return !st.who || it.who === st.who; }); }
	function join(a) { return a.filter(Boolean).join(' \u00b7 '); }

	function load() {
		var mine = ++st.asked;
		st.loading = true;
		st.err = '';
		draw();
		return post({ older: st.older ? 1 : 0, mine: st.mineAsked ? 1 : 0 }).then(function (r) {
			if (mine !== st.asked) { return; } // a newer question is out
			st.loading = false;
			if (!r || !r.success || !r.data) {
				st.err = (r && r.data && r.data.message) || t('unread');
				st.mineAsked = st.mineOnly; // the button goes back to what is on the page
			} else {
				var d = r.data;
				st.loaded = true;
				st.items = Array.isArray(d.items) ? d.items : [];
				st.everyone = d.everyone === true;
				st.mineOnly = st.mineAsked = st.everyone && d.mine === true;
				st.partial = d.partial === true;
				st.week = /^\d{4}-\d\d-\d\d$/.test(String(d.week_start || '')) ? d.week_start : '';
				if (!st.everyone || !st.items.some(function (it) { return it.who === st.who; })) { st.who = ''; }
			}
			draw();
		});
	}

	/* ---- the page -------------------------------------------------------------------------------------------------- */

	/* An unfinished log says so and what is missing, never that it is late: its times wait for its photo. */
	function pill(it) {
		var s = it.incomplete ? 'incomplete' : (it.overdue ? 'overdue' : String(it.status || ''));
		return STATUS[s] ? '<span class="zprj-pill is-' + (TONE[s] || 'live') + '">' + esc(t(STATUS[s])) + '</span>' : '';
	}

	/* One line of how many and when, in the kind's own words. */
	function line(it) {
		var w = when(it);
		var at = function (k) { return it[k] ? t(w[k], it[k]) : ''; };
		var out = it.out_for ? t('outFor', it.out_for) : '';
		if (it.status === 'called_off') { return it.line; } // it says when, and why, itself
		if (it.section === 'done' || it.section === 'older') { return join([it.line, out, at('back')]); }
		if (it.section === 'coming') { return join([at('placed'), it.line]); }
		if (it.incomplete) { return join([it.line, out]); }
		return join([it.line, out, it.left, at('due') || (it.kind === 'hangers' ? at('placed') : '')]);
	}

	/* A small photo another app gave: only from this site's own photo server, which decides who is shown it. */
	function thumb(it) {
		var u = it.thumb;
		return typeof u === 'string' && /^https?:\/\/[^\s"'<>?#]+\?(?:[^\s"'<>#]*&)?zdz_media=\d+(?:&[^\s"'<>#]*)?$/.test(u) && u.indexOf(window.location.protocol + '//' + window.location.host + '/') === 0
			? '<img class="zprj-mkt-pic" src="' + esc(u) + '" alt="" width="44" height="44" loading="lazy" decoding="async">' : '';
	}

	function card(it) {
		var pic = thumb(it);
		return '<button type="button" class="zprj-card zprj-mkt-card' + (it.incomplete || it.overdue ? ' is-need' : '') + (pic ? ' has-pic' : '') + '" data-mk="' + esc(it.key) + '">' + pic +
			'<span class="zprj-card-top"><span class="zprj-code">' + esc(kindName(it)) + '</span>' + pill(it) + '</span>' +
			'<strong>' + esc(it.where || it.streets || t('noPlace')) + '</strong>' +
			(it.city ? '<span class="zprj-addr">' + esc(it.city) + '</span>' : '') +
			(it.incomplete && it.missing_what ? '<span class="zprj-mkt-miss">' + esc(it.missing_what) + '</span>' : '') +
			(line(it) ? '<span class="zprj-mkt-line">' + esc(line(it)) + '</span>' : '') +
			(it.who || it.promoting ? '<span class="zprj-meta">' + esc(join([it.who, it.promoting])) + '</span>' : '') + '</button>';
	}

	/* This week in one line: walks finished and what was hung, trailers and signs out now, and what still waits for its
	   photo. Counted over the person picked, whatever kind is picked; each part picks its kind. */
	function week() {
		var walks = 0, hung = 0, signs = 0, finish = 0, trailers = [];
		ofPerson().filter(function (it) { return !isTest(it); }).forEach(function (it) {
			var c = it.count || {};
			if (it.kind === 'hangers' && (it.section === 'done' || it.section === 'older') && st.week && String(it.back_at || '').slice(0, 10) >= st.week) {
				walks++;
				hung += typeof c.hung === 'number' ? c.hung : 0;
			}
			if (it.section !== 'now') { return; }
			if (it.incomplete) { finish++; }
			if (it.kind === 'trailer' && !it.incomplete && it.status !== 'back') { trailers.push(it); }
			if (it.kind === 'signs' && typeof c.live === 'number') { signs += c.live; }
		});
		var parts = [];
		if (walks) { parts.push(['hangers', join([many(walks, 'walk', 'walks'), t('hung', hung)])]); }
		if (trailers.length) { parts.push(['trailer', trailers.length > 1 ? t('trailersOut', trailers.length) : kindName(trailers[0]) + ' ' + t('outFor', trailers[0].out_for)]); }
		if (signs) { parts.push(['signs', many(signs, 'signOut', 'signsOut')]); }
		var html = parts.map(function (p) {
			return '<button type="button" class="zprj-mkt-wk' + (st.kind === p[0] ? ' is-active' : '') + '" data-mk-kind="' + p[0] + '">' + esc(p[1].trim()) + '</button>';
		});
		if (finish) { html.push('<span class="zprj-mkt-need">' + esc(t('toFinish', finish)) + '</span>'); }
		return '<p class="zprj-mkt-week"><b>' + esc(st.who ? t('theirWeek', st.who) : t(st.everyone && !st.mineOnly ? 'thisWeek' : 'yourWeek')) + '</b> \u00b7 ' + (html.length ? html.join(' \u00b7 ') : esc(t('quiet'))) + '</p>';
	}

	function filters() {
		var items = ofPerson();
		var n = function (k) { return items.filter(function (it) { return it.kind === k; }).length; };
		var chip = function (attr, on, label, count) {
			return '<button type="button" class="zprj-tab' + (on ? ' is-active' : '') + '" ' + attr + ' aria-pressed="' + (on ? 'true' : 'false') + '">' + esc(label) + (count == null ? '' : ' \u00b7 ' + count) + '</button>';
		};
		var html = chip('data-mk-kind=""', !st.kind, t('all'));
		var named = {};
		KINDS.forEach(function (k) {
			named[k[0]] = true;
			if (n(k[0]) || st.kind === k[0]) { html += chip('data-mk-kind="' + k[0] + '"', st.kind === k[0], t(k[1]), n(k[0])); }
		});
		items.forEach(function (it) { // another app's own kind, by its first item's name
			if (named[it.kind]) { return; }
			named[it.kind] = true;
			html += chip('data-mk-kind="' + esc(it.kind) + '"', st.kind === it.kind, kindName(it), n(it.kind));
		});
		html = '<div class="zprj-bar" role="group" aria-label="' + esc(t('which')) + '">' + html + '</div>';
		if (!st.everyone) { return html; }
		var people = {};
		st.items.forEach(function (it) { if (it.who) { people[it.who] = true; } });
		people = Object.keys(people).sort();
		return html + '<div class="zprj-bar" role="group" aria-label="' + esc(t('whose')) + '">' + chip('data-mk-mine', st.mineAsked, t('mine')) +
			(!st.mineOnly && (people.length > 1 || st.who) ? '<select class="zprj-form" data-mk-who aria-label="' + esc(t('person')) + '"><option value="">' + esc(t('everyone')) + '</option>' + people.map(function (w) {
				return '<option value="' + esc(w) + '"' + (w === st.who ? ' selected' : '') + '>' + esc(w) + '</option>';
			}).join('') + '</select>' : '') + '</div>';
	}

	function retry(msg, cls) { return '<div class="' + cls + '" role="alert">' + esc(msg) + ' <button type="button" class="zprj-ord-morebtn" data-mk-retry>' + esc(t('again')) + '</button></div>'; }

	function draw() {
		if (!box) { return; }
		if (!st.loaded) {
			box.innerHTML = st.err ? retry(st.err, 'zprj-empty') : '<div class="zprj-empty">' + esc(t('loading')) + '&hellip;</div>';
			return;
		}
		var shown = ofPerson().filter(function (it) { return !st.kind || it.kind === st.kind; });
		var unread = !st.items.length && st.partial; // nothing could be read: nothing is claimed
		var html = '<div class="zprj-meta">' + esc(t('about')) + '</div>' + filters() + (unread ? '' : week());
		if (st.err) { html += retry(st.err, 'zprj-why'); }
		if (unread) {
			html += st.err ? '' : retry(t('unread'), 'zprj-empty');
		} else if (st.partial) {
			html += '<div class="zprj-why">' + esc(t('part')) + '</div>';
		}
		if (!unread && !st.items.length) {
			html += '<div class="zprj-empty">' + esc(t(st.older ? 'noneEver' : 'none') + ' ' + t('noneHow')) + '</div>';
		} else if (!unread && !shown.length) {
			html += '<div class="zprj-empty">' + esc(t('noneHere')) + '</div>';
		}
		SECTIONS.forEach(function (s) {
			var rows = shown.filter(function (it) { return it.section === s[0]; });
			if (rows.length) {
				html += '<section class="zprj-sec" data-mk-sec="' + s[0] + '"><h4>' + esc(t(s[1])) + ' \u00b7 ' + rows.length + '</h4><div class="zprj-meta">' + esc(t(s[2])) + '</div><div class="zprj-list">' + rows.map(card).join('') + '</div></section>';
			}
		});
		if (!st.older) { html += '<button type="button" class="zprj-btn zprj-btn-ghost" data-mk-older' + (st.loading ? ' disabled' : '') + '>' + esc(t('older')) + '</button>'; }
		var on = box.contains(document.activeElement) ? document.activeElement : null; // the keyboard stays where it was
		var was = on && ['data-mk-kind', 'data-mk-mine', 'data-mk-who'].filter(function (a) { return on.hasAttribute ? on.hasAttribute(a) : on.getAttribute(a) != null; })[0];
		was = was && '[' + was + (was === 'data-mk-kind' ? '="' + on.getAttribute(was) + '"' : '') + ']';
		box.innerHTML = html;
		var again = was && box.querySelector(was);
		if (again) { again.focus(); }
	}

	/* ---- one item: a sheet that only shows ------------------------------------------------------------------------- */

	function sheetBody(it) {
		var c = it.count || {};
		var w = when(it);
		var row = function (k, v) { return v ? '<div class="zprj-row"><span class="zprj-meta">' + esc(t(k)) + '</span><b>' + esc(v) + '</b></div>' : ''; };
		var off = it.status === 'called_off';
		var how = '';
		if (it.kind === 'hangers' && typeof c.hung === 'number') { how = c.total ? t('hungOf', c.hung, c.total) : t('hung', c.hung); }
		else if (it.kind === 'signs' && c.total) { how = join([t('signsOf', c.total, c.out || 0, c.back || 0), c.missing ? t('missing', c.missing) : '']); }
		else if (!off) { how = it.line; }
		var url = it.pin && typeof window.zdzMapsUrl === 'function' ? window.zdzMapsUrl([it.where, it.city].filter(Boolean).join(', ') || kindName(it), { point: { lat: it.pin[0], lng: it.pin[1] } }) : '';
		return '<div class="zprj zprj-mkt-sheet"><div class="zprj-head-meta">' + pill(it) + (it.left && it.section === 'now' && !it.incomplete ? '<span class="zprj-meta">' + esc(it.left) + '</span>' : '') + '</div>' +
			(it.incomplete && it.missing_what ? '<p class="zprj-mkt-miss">' + esc(it.missing_what) + '</p>' : '') + (off && it.line ? '<p>' + esc(it.line) + '</p>' : '') +
			row('where', it.where) + (it.streets !== it.where ? row('streets', it.streets) : '') + row('city', it.city) +
			row('when', join(['placed', 'due', 'back'].map(function (k) { return it[k] && !(off && k === 'back') && !(k === 'due' && it.incomplete) ? t(w[k], it[k]) : ''; }).concat(it.out_for ? t('outFor', it.out_for) : ''))) +
			row('count', how) + row('promoting', it.promoting) + row('who', it.who) + row('photos', it.photos ? String(it.photos) : '') +
			(url ? '<a class="zprj-map" href="' + esc(url) + '" target="_blank" rel="noopener"><i data-lucide="map-pin"></i>' + esc(t('maps')) + '</a>' : '') +
			'<p class="zprj-meta">' + esc(t('kept', appName(it.app))) + '</p>' +
			(isTest(it) ? '' : '<div class="zprj-sec" data-mk-photos></div><div class="zprj-sec" data-mk-notes></div>') + '</div>';
	}

	/* Into the item's own app, with its own options and what comes next there. */
	function into(it) {
		var o = {};
		Object.keys(it.open.options || {}).forEach(function (k) { o[k] = it.open.options[k]; });
		if (it.next && o['do'] === undefined) { o['do'] = it.next['do']; }
		if (!window.Bridge || typeof window.Bridge.loadApp !== 'function') { return false; }
		window.Bridge.loadApp(it.open.app, o);
		return true;
	}

	function open(key) {
		var it = st.items.filter(function (x) { return x.key === key; })[0];
		var ui = window.ZDZ && window.ZDZ.ui;
		if (!it) { return; }
		if (!ui || typeof ui.sheet !== 'function') { if (it.open) { into(it); } return; }
		var sheet = null;
		sheet = ui.sheet({
			title: kindName(it),
			body: sheetBody(it),
			actions: it.open && it.open.app ? [{ label: it.next && it.next.label ? it.next.label : t('openIn', appName(it.app)), kind: 'primary', onClick: function () {
				if (!window.Bridge || typeof window.Bridge.loadApp !== 'function') { sheet.status(t('cannot'), 'error'); return false; }
				sheet.close(); // first: the app must not open under this sheet
				into(it);
				return undefined;
			} }] : []
		});
		var at = function (n) { return sheet && sheet.body ? sheet.body.querySelector('[data-mk-' + n + ']') : null; };
		if (at('photos') && window.ZJOBPhotos && typeof window.ZJOBPhotos.around === 'function') { window.ZJOBPhotos.around(at('photos'), it.key); }
		if (at('notes') && window.ZDZNotes && typeof window.ZDZNotes.slot === 'function') {
			at('notes').innerHTML = window.ZDZNotes.slot('mkt', it.key);
			if (typeof window.ZDZNotes.mount === 'function') { window.ZDZNotes.mount(at('notes')); }
		}
		if (window.lucide && typeof window.lucide.createIcons === 'function') { try { window.lucide.createIcons(); } catch (e) { /* non-fatal */ } }
	}

	/* ---- what a press does ------------------------------------------------------------------------------------------ */

	function press(e) {
		var b = e.target.closest('[data-mk],[data-mk-kind],[data-mk-mine],[data-mk-retry],[data-mk-older]');
		if (!b || !box.contains(b)) { return; }
		e.preventDefault(); // taken: what is drawn next replaces the button, and the hub around it must not read the press
		var has = function (a) { return b.getAttribute(a) != null; };
		if (has('data-mk')) { open(b.getAttribute('data-mk')); return; }
		if (has('data-mk-kind')) {
			var k = b.getAttribute('data-mk-kind');
			st.kind = st.kind === k ? '' : k;
			draw();
			return;
		}
		if (has('data-mk-mine')) { st.mineAsked = !st.mineAsked; st.who = ''; }
		if (has('data-mk-older')) { st.older = true; }
		load();
	}

	window.ZJOBMarketing = {
		/* Draw the side here. What is known already stands there at once while it is read again. */
		show: function (el) {
			if (box !== el) {
				box = el;
				el.addEventListener('click', press);
				el.addEventListener('change', function (e) {
					if (e.target.getAttribute && e.target.getAttribute('data-mk-who') != null) { st.who = String(e.target.value || ''); draw(); }
				});
			}
			load();
		},
		refresh: function () { if (box) { load(); } }
	};
})();
