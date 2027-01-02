/**
 * days-off.js: the Schedule's "Days off" for one person. Which days, from and to, and the ones ahead, each with a way back.
 * (A team paints hours on that tab: widget.js.)
 *
 * A whole day marked busy is a day off everywhere here (ZSCH_Booking): the Week and the Month write it on the day, and booking a
 * visit asks first.
 *
 *   ZSCHDaysOff.draw( host )    the form and the list
 *   ZSCHDaysOff.load()          reads them; a promise
 *   ZSCHDaysOff.on( 'Y-m-d' )   is that day off?
 */
(function () {
	'use strict';
	var D = window.zschData || {}, V = window.ZSCHVisits, T = D.words || {};
	if (!D.one || !D.restUrl || !V || window.ZSCHDaysOff) { return; }

	var AHEAD = 400, list = [], box = null;

	function el(tag, cls, text) { return V.el(tag, cls, text); }
	function fill(s) { var a = arguments, n = 0; return String(s || '').replace(/%(?:(\d)\$)?s/g, function (m, at) { return String(a[at ? +at : ++n]); }); }
	function today() { return V.now().date; }

	function api(path, how) {
		how = how || {};
		return fetch(D.restUrl + path, {
			method: how.method || 'GET', credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': D.nonce },
			body: how.body ? JSON.stringify(how.body) : undefined
		}).then(function (r) { return r.json(); });
	}
	function q(path, from, to) { return path + (D.restUrl.indexOf('?') >= 0 ? '&' : '?') + 'start=' + from + '&end=' + to; }

	/** The day a moment falls on, on the business's clock. */
	function dayOf(iso) {
		var p = {};
		new Intl.DateTimeFormat('en-US', { timeZone: D.tz, year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(new Date(iso)).forEach(function (x) { p[x.type] = x.value; });
		return p.year + '-' + p.month + '-' + p.day;
	}

	function load() {
		return api(q('/availability', V.addDays(today(), -45), V.addDays(today(), AHEAD)) + '&user_ids=' + D.userId).then(function (r) {
			list = ((r && r.availability) || []).filter(function (b) { return b.kind === 'busy' && b.is_all_day; }).map(function (b) {
				return { id: b.id, from: dayOf(b.start_utc), to: dayOf(new Date(new Date(b.end_utc).getTime() - 1000).toISOString()) };
			}).sort(function (a, b) { return a.from < b.from ? -1 : a.from > b.from ? 1 : 0; });
			return list;
		}).catch(function () { return list; });
	}
	function on(ymd) { return list.some(function (b) { return b.from <= ymd && ymd <= b.to; }); }

	/** "Mon Jan 4", or "Mon Jan 4 to Fri Jan 8". */
	function span(from, to) { return from === to ? V.day(from) : fill(T.off_span, V.day(from), V.day(to)); }

	function field(label, value) {
		var wrap = el('label', 'zsch-w-field'), input = el('input');
		input.type = 'date'; input.value = value; input.min = today();
		wrap.appendChild(el('span', '', label)); wrap.appendChild(input);
		wrap.input = input;
		return wrap;
	}

	/** Which visits stand on those days already: they stay, and are said. */
	function booked(from, to) {
		return api(q('/events', from, to) + '&scope=all').then(function (r) {
			return ((r && r.events) || []).filter(function (e) { return !e.is_all_day && !e.busy_only && e.title; }).map(function (e) { return fill(T.off_visit, e.title, V.day(dayOf(e.start_utc))); });
		}).catch(function () { return []; });
	}

	function draw(host) {
		box = host || box;
		if (!box) { return; }
		box.textContent = '';
		box.appendChild(el('p', 'zsch-w-hint', T.off_says));
		var row = el('div', 'zsch-w-field-row'), first = field(T.off_first, V.addDays(today(), 1)), last = field(T.off_last, V.addDays(today(), 1));
		var go = el('button', 'zsch-w-btn zsch-w-btn--primary zsch-off-go'), note = el('p', 'zsch-w-hint'), rows = el('div', 'zsch-off-list');
		go.type = 'button'; note.setAttribute('role', 'status');
		row.appendChild(first); row.appendChild(last);
		box.appendChild(row); box.appendChild(go); box.appendChild(note); box.appendChild(rows);

		function says() {
			var a = first.input.value, z = last.input.value;
			go.disabled = !a || !z || z < a;
			go.textContent = go.disabled ? T.off_pick : fill(T.off_take, span(a, z));   // the button says which days it takes
		}
		first.input.addEventListener('change', function () { if (!last.input.value || last.input.value < first.input.value) { last.input.value = first.input.value; } last.input.min = first.input.value || today(); says(); });
		last.input.addEventListener('change', says);
		go.addEventListener('click', function () {
			var a = first.input.value, z = last.input.value;
			go.disabled = true;
			api('/availability', { method: 'POST', body: { kind: 'busy', start_local: a, end_local: z, is_all_day: true, time_zone: D.tz } }).then(function (r) {
				if (!r || !r.success) { note.textContent = (r && (r.error || r.message)) || T.off_failed; says(); return; }
				return Promise.all([load(), booked(a, z)]).then(function (got) {
					draw(box);
					var told = box.querySelector('[role="status"]');
					if (told) { told.textContent = fill(T.off_done, span(a, z)) + (got[1].length ? ' ' + fill(T.off_booked, got[1].join(', ')) : ''); }
				});
			}).catch(function () { note.textContent = T.off_failed; says(); });
		});
		says();

		var ahead = list.filter(function (b) { return b.to >= today(); });
		rows.appendChild(el('h4', 'zsch-off-h', T.off_coming));
		if (!ahead.length) { rows.appendChild(el('p', 'zsch-w-hint', T.off_none)); }
		ahead.forEach(function (b) {
			var line = el('div', 'zsch-off-row'), not = el('button', 'zsch-w-btn zsch-w-btn--ghost', T.off_remove);
			not.type = 'button'; not.setAttribute('aria-label', T.off_remove + ': ' + span(b.from, b.to));
			not.addEventListener('click', function () {
				not.disabled = true;
				api('/availability/' + b.id, { method: 'DELETE' }).then(function (r) { if (r && r.success) { return load().then(function () { draw(box); }); } not.disabled = false; note.textContent = T.off_failed; }).catch(function () { not.disabled = false; note.textContent = T.off_failed; });
			});
			line.appendChild(el('span', '', span(b.from, b.to))); line.appendChild(not);
			rows.appendChild(line);
		});
	}

	window.ZSCHDaysOff = { draw: function (host) { draw(host); return load().then(function () { draw(host); }); }, load: load, on: on };
}());
