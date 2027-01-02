/**
 * Zorderz Scheduler: the week, one row a person.
 *
 *   ZSCHBoard.mount( element )   draws the week into the element and gives { refresh(), root }; the same element again
 *                                just reads the week again
 *
 * A visit shows its times, its street and town, and what kind it is. Tapping it opens its Project; an appointment that
 * belongs to no Project opens in the calendar's own editor. Other people's own appointments are gray busy time, with no
 * words. A dashed card is a day a job suggests and nobody has booked: Confirm opens the booking sheet, Not right hides
 * it. Under the week, "Needs a day" lists sold jobs with no visit, when the Projects app says which they are.
 *
 * On a phone (600 px or less) it shows one day at a time, with arrows, day buttons and a swipe.
 *
 * Reads GET /board and writes only "Not right"; booking, moving and cancelling are the sheet's (book.js). What a person
 * may see and do is in the answer. The week and today are the business's own, never the phone's.
 */
(function () {
	'use strict';

	var V = window.ZSCHVisits;
	if (window.ZSCHBoard || !V) { return; }

	var t = V.t, el = V.el, btn = V.btn;
	var PHONE = 600;

	/* ── where a tap goes ──────────────────────────────────────────── */

	function openProject(id) {
		id = String(id || '');
		if (!id) { return; }
		if (typeof window.openApp === 'function') {
			window.zjobOpenProject = { id: id, at: '' };   // what the Projects app opens on
			window.openApp('projects', { project_id: id });
			return;
		}
		var to = String(V.data().home || '/');
		window.location.href = to + (to.indexOf('?') >= 0 ? '&' : '?') + 'zprj=' + encodeURIComponent(id);
	}

	function sheet(args) { return !!window.ZSCHBook && window.ZSCHBook.open(args); }

	/** A Project's booking sheet, on the visit it has when one is given. */
	function book(project, appt) { sheet({ ns: project ? 'project' : '', ref: String(project || ''), appt: appt || 0 }); }

	/* ── one board ─────────────────────────────────────────────────── */

	function mount(host) {
		if (!host) { return null; }
		if (host._zschBoard) { host._zschBoard.refresh(); return host._zschBoard; }

		var week = '';          // the first day asked for; '' = this week, which the server knows
		var pick = 'today';     // the day a phone shows: a date, or 'today', 'first', 'last' of the week that comes
		var got = null;         // the last answer
		var turn = 0;
		var names = {};

		host.textContent = '';
		var root = el('div', 'zsch-bd');
		host.appendChild(root);

		var bar = el('div', 'zsch-bd-bar');
		var arrows = el('div', 'zsch-bd-arrows');
		var label = el('span', 'zsch-bd-week');
		label.setAttribute('aria-live', 'polite');
		arrows.appendChild(arrow(-1, 'prev_week', function () { go(-7, 'first'); }));
		arrows.appendChild(label);
		arrows.appendChild(arrow(1, 'next_week', function () { go(7, 'first'); }));
		bar.appendChild(arrows);
		var side = el('div', 'zsch-bd-side');
		var now = btn('zsch-bd-btn', t('this_week'), { 'data-bd': 'today' });
		now.hidden = true;
		now.addEventListener('click', function () { week = ''; pick = 'today'; load(); });
		var add = btn('zsch-bd-btn zsch-bd-btn--go', t('add'), { 'data-bd': 'book' });
		add.hidden = true;
		add.addEventListener('click', function () { if (window.ZSCHBook) { window.ZSCHBook.find(); } });
		side.appendChild(now);
		side.appendChild(add);
		bar.appendChild(side);
		root.appendChild(bar);

		var note = el('p', 'zsch-bd-note');
		note.setAttribute('role', 'status');
		root.appendChild(note);
		var grid = el('div', 'zsch-bd-grid');
		root.appendChild(grid);
		var needs = el('section', 'zsch-bd-needs');
		needs.hidden = true;
		root.appendChild(needs);
		say(t('loading'));

		function say(words) { note.textContent = words; note.hidden = !words; }

		function arrow(way, word, fn) {
			var b = btn('zsch-bd-btn zsch-bd-arrow', way < 0 ? '‹' : '›', { 'aria-label': t(word), 'data-bd': word });
			b.addEventListener('click', fn);
			return b;
		}

		function phone() { return (host.clientWidth || window.innerWidth || 1000) <= PHONE; }

		/** Another week, and the day of it a phone starts on. */
		function go(days, day) {
			var from = week || (got && got.start);
			if (!from) { return; }
			week = V.addDays(from, days);
			pick = day;
			label.textContent = V.week(week, V.addDays(week, 6));
			load();
		}

		function load() {
			var mine = ++turn;
			return V.api('/board?days=7' + (week ? '&start=' + week : '')).then(function (r) {
				if (mine !== turn) { return; }
				if (!r || !r.success) {
					say((r && r.error) || t('not_loaded'));
					return;
				}
				say('');
				got = r;
				names = V.shortNames(r.people);
				draw();
			});
		}

		/* ── what is on one person's day ───────────────────────────── */

		function hints(day) {
			return (got.hints || []).filter(function (h) { return h.date === day; });
		}

		function at(x) { return x.all_day ? -1 : (V.toMin(x.start) < 0 ? 1440 : V.toMin(x.start)); }

		function cardsFor(id, day) {
			var out = [];
			(got.visits || []).forEach(function (v) {
				if (v.date === day && (+v.owner_id === id || (v.crew || []).map(Number).indexOf(id) >= 0)) {
					out.push({ at: at(v), node: visit(v, +v.owner_id === id) });
				}
			});
			(got.busy || []).forEach(function (b) {
				if (b.date === day && +b.user_id === id) { out.push({ at: at(b), node: busy(b) }); }
			});
			hints(day).forEach(function (h) {
				if (+h.assignee_user_id === id && onTeam(id)) { out.push({ at: at(h), node: hint(h) }); }
			});
			return sorted(out);
		}

		/** Can this person do a job that is suggested? Not one who only has a row for a visit they still stand on. */
		function onTeam(id) {
			return (got.people || []).some(function (p) { return +p.user_id === id && !p.former; });
		}

		/** Suggested days with nobody on this board to do them. */
		function loose(day) {
			return sorted(hints(day).filter(function (h) { return !onTeam(+h.assignee_user_id); }).map(function (h) { return { at: at(h), node: hint(h) }; }));
		}

		function sorted(list) {
			return list.sort(function (a, b) { return a.at - b.at; }).map(function (x) { return x.node; });
		}

		/* ── the cards ─────────────────────────────────────────────── */

		function busy(b) { return el('div', 'zsch-bd-busy', b.off ? t('off') : t('busy', V.range(b.start, b.end))); }

		function visit(v, lead) {
			var card = el('div', 'zsch-bd-card zsch-bd-card--' + (v.kind || 'other') + (lead ? '' : ' is-helper'));
			card.setAttribute('data-visit', String(v.id));
			var tap = v.job_id && typeof window.openApp === 'function'
				? function () { window.openApp('jobs', { job: v.job_id }); }   // one person: the visit is its job
				: v.project_id
				? function () { openProject(v.project_id); }
				: (!got.read_only && !v.test && typeof window.zschOpenAppointment === 'function'
					? function () { window.zschOpenAppointment(v.id, v.date); }
					: null);
			var face = tap ? btn('zsch-bd-face', '', { 'data-bd': 'open' }) : el('div', 'zsch-bd-face');
			if (tap) { face.addEventListener('click', tap); }
			face.appendChild(el('span', 'zsch-bd-time', V.range(v.start, v.end)));
			face.appendChild(el('span', 'zsch-bd-place', v.title));
			var with_ = '';
			if (!lead) {
				var who = (got.people || []).filter(function (p) { return +p.user_id === +v.owner_id; })[0];
				with_ = t('with', who ? V.initials(who) : t('the_crew'));
			}
			var more = [v.test ? t('test') : '', V.kind(v.kind).label, with_].filter(Boolean).join(' · ');
			if (more) { face.appendChild(el('span', 'zsch-bd-more', more)); }
			if (tap) { face.setAttribute('aria-label', [V.range(v.start, v.end), v.title, more].filter(Boolean).join(', ')); }
			card.appendChild(face);
			// An appointment that is not a booked visit keeps the calendar's editor, which knows all of its fields.
			// A time somebody else set is asked about, not moved; whoever may say yes or no is told on the visit, too.
			var a = v.ask && v.ask.status === 'open' ? v.ask : null, want = a ? (a.wants || {}).label || '' : '';
			if (a) {
				var off = a.kind === 'cancel', who_ = a.who || t('somebody');
				card.appendChild(el('span', 'zsch-bd-asked', a.mine ? (off ? t('ask_yours_off') : t('ask_yours', want)) : (off ? t('ask_wants_off', who_) : t('ask_wants', who_, want))));
			}
			if (window.ZSCHBook && !got.read_only && (v.asks || (v.can_move && (v.project_id || v.kind !== 'other' || (a && a.can_answer))))) {
				var m = btn('zsch-bd-link', t(v.asks ? 'ask_title' : (a && a.can_answer ? 'answer' : 'move')), { 'data-bd': v.asks ? 'ask' : 'move' });
				m.addEventListener('click', function () { book(v.project_id, v.id); });
				card.appendChild(m);
			}
			return card;
		}

		function hint(h) {
			var card = el('div', 'zsch-bd-hint');
			card.setAttribute('data-project', String(h.project_id));
			card.appendChild(el('span', 'zsch-bd-tag', t('hint')));
			if (V.toMin(h.start) >= 0) { card.appendChild(el('span', 'zsch-bd-time', V.toMin(h.end) >= 0 ? V.range(h.start, h.end) : V.clock(V.toMin(h.start)))); }
			card.appendChild(el('span', 'zsch-bd-place', V.place(h)));
			if (h.basis) { card.appendChild(el('span', 'zsch-bd-more', h.basis)); }
			var row = el('div', 'zsch-bd-acts');
			if (got.can_book && window.ZSCHBook) {
				var yes = btn('zsch-bd-btn zsch-bd-btn--go', t('confirm'), { 'data-bd': 'confirm' });
				yes.addEventListener('click', function () { book(h.project_id, 0); });
				row.appendChild(yes);
			}
			// Not right hides it for everyone, so only somebody who books for others is asked.
			if (got.can_book_others && !V.data().pv) {
				var not = btn('zsch-bd-btn', t('not_right'), { 'data-bd': 'dismiss' });
				not.addEventListener('click', function () {
					not.disabled = true;
					V.api('/board/hint/' + encodeURIComponent(String(h.project_id)) + '/dismiss', { method: 'POST', body: { date: h.date } }).then(function (r) {
						if (!r || !r.success) {
							not.disabled = false;
							say((r && r.error) || t('not_hidden'));
							return;
						}
						say('');
						got.hints = (got.hints || []).filter(function (x) { return x !== h; });
						draw();
					});
				});
				row.appendChild(not);
			}
			if (row.children.length) { card.appendChild(row); }
			return card;
		}

		/* ── the week ──────────────────────────────────────────────── */

		/** One person, whose visits are booked with the button at the top: no second one, and no name above each day. */
		function alone() { return !!window.ZJOBBook && (got.people || []).length < 2; }

		function person(p) {
			var h = el('div', 'zsch-bd-who');
			var dot = el('span', 'zsch-bd-dot', V.initials(p));
			if (/^#[0-9a-fA-F]{6}$/.test(p.color || '')) { dot.style.setProperty('--zsch-bd-dot', p.color); }
			h.appendChild(dot);
			var name = el('span', 'zsch-bd-name', names[+p.user_id]);
			if (p.former) { name.appendChild(el('span', 'zsch-bd-former', t('former'))); }
			h.appendChild(name);
			return h;
		}

		function cell(tag, cards, empty) {
			var c = el(tag, 'zsch-bd-cell');
			if (!cards.length && empty) { c.appendChild(el('span', 'zsch-bd-free', empty)); }
			cards.forEach(function (n) { c.appendChild(n); });
			return c;
		}

		function draw() {
			var days = got.days || [], people = got.people || [];
			if (!days.length) { return; }
			label.textContent = V.week(days[0].date, days[days.length - 1].date);
			now.hidden = days.some(function (d) { return d.date === got.today; });   // the way back, for another week only
			add.hidden = alone() || !(got.can_book && got.can_search && window.ZSCHBook);
			var one = phone(), side = grid.scrollLeft;
			root.classList.toggle('is-phone', one);
			grid.textContent = '';
			if (!people.length) {
				grid.appendChild(el('p', 'zsch-bd-note', t('no_team')));
			} else {
				(one ? drawDay : drawWeek)(days, people);
				grid.scrollLeft = side;
			}
			drawNeeds();
		}

		function drawWeek(days, people) {
			var table = el('table', 'zsch-bd-table');
			var head = el('tr', '');
			var corner = el('th', 'zsch-bd-corner');
			corner.setAttribute('scope', 'col');
			corner.appendChild(el('span', 'zsch-bd-hidden', t('people')));
			head.appendChild(corner);
			days.forEach(function (d) {
				var h = el('th', 'zsch-bd-day' + (d.date === got.today ? ' is-today' : ''), d.label);
				h.setAttribute('scope', 'col');
				if (d.date === got.today) { h.setAttribute('aria-current', 'date'); }
				head.appendChild(h);
			});
			var top = el('thead', '');
			top.appendChild(head);
			table.appendChild(top);

			var body = el('tbody', '');
			var row = function (who, id, cards) {
				var r = el('tr', '');
				if (id) { r.setAttribute('data-user', String(id)); }
				var h = el('th', 'zsch-bd-person');
				h.setAttribute('scope', 'row');
				h.appendChild(who);
				r.appendChild(h);
				days.forEach(function (d) {
					var c = cell('td', cards(d.date), '');
					c.setAttribute('data-date', d.date);
					if (d.date === got.today) { c.classList.add('is-today'); }
					r.appendChild(c);
				});
				body.appendChild(r);
			};
			people.forEach(function (p) { row(person(p), +p.user_id, function (day) { return cardsFor(+p.user_id, day); }); });
			if (days.some(function (d) { return loose(d.date).length > 0; })) { row(el('div', 'zsch-bd-who', t('unassigned')), 0, loose); }
			table.appendChild(body);
			grid.appendChild(table);
		}

		/** Which of these days a phone shows. */
		function shown(days) {
			var i = -1;
			days.forEach(function (d, n) { if (d.date === (pick === 'today' ? got.today : pick)) { i = n; } });
			if (i < 0) { i = pick === 'last' ? days.length - 1 : 0; }
			pick = days[i].date;
			return i;
		}

		function step(n) {
			var days = got.days, i = shown(days) + n;
			if (i < 0) { go(-7, 'last'); return; }
			if (i >= days.length) { go(7, 'first'); return; }
			pick = days[i].date;
			draw();
		}

		function drawDay(days, people) {
			var i = shown(days), day = days[i];
			var row = el('div', 'zsch-bd-days');
			row.setAttribute('role', 'group');
			row.setAttribute('aria-label', label.textContent);
			days.forEach(function (d) {
				var on = d === day;
				var b = btn('zsch-bd-tab' + (on ? ' is-on' : '') + (d.date === got.today ? ' is-today' : ''), '', { 'data-day': d.date, 'aria-pressed': on ? 'true' : 'false', 'aria-label': d.label });
				b.appendChild(el('span', 'zsch-bd-tab-day', String(d.label).split(' ')[0]));
				b.appendChild(el('span', 'zsch-bd-tab-n', String(+d.date.slice(8))));
				b.addEventListener('click', function () { pick = d.date; draw(); });
				row.appendChild(b);
			});
			grid.appendChild(row);

			var head = el('div', 'zsch-bd-dayhead');
			head.appendChild(arrow(-1, 'prev_day', function () { step(-1); }));
			head.appendChild(el('span', 'zsch-bd-dayname', day.label));
			head.appendChild(arrow(1, 'next_day', function () { step(1); }));
			grid.appendChild(head);

			root.setAttribute('data-shows', day.date);   // "+ Book" begins on it
			var list = el('div', 'zsch-bd-list');
			people.forEach(function (p) {
				var cards = cardsFor(+p.user_id, day.date);
				if (p.former && !cards.length) { return; }   // here for the visit alone
				var r = el('div', 'zsch-bd-row');
				r.setAttribute('data-user', String(p.user_id));
				if (!alone()) { r.appendChild(person(p)); }
				r.appendChild(cell('div', cards, t('free')));
				list.appendChild(r);
			});
			var extra = loose(day.date);
			if (extra.length) {
				var u = el('div', 'zsch-bd-row');
				u.appendChild(el('div', 'zsch-bd-who', t('unassigned')));
				u.appendChild(cell('div', extra, ''));
				list.appendChild(u);
			}
			swipe(list);
			grid.appendChild(list);
		}

		/** A sideways swipe is the arrow; anything else is a scroll. */
		function swipe(node) {
			var from = null;
			node.addEventListener('touchstart', function (e) {
				var p = e.touches && e.touches.length === 1 ? e.touches[0] : null;
				from = p ? { x: p.clientX, y: p.clientY } : null;
			}, { passive: true });
			node.addEventListener('touchend', function (e) {
				var p = e.changedTouches && e.changedTouches[0];
				if (!p || !from) { return; }
				var dx = p.clientX - from.x, dy = p.clientY - from.y;
				from = null;
				if (Math.abs(dx) > 60 && Math.abs(dx) > Math.abs(dy) * 1.5) { step(dx < 0 ? 1 : -1); }
			}, { passive: true });
		}

		/* ── sold work with no visit ───────────────────────────────── */

		function drawNeeds() {
			var list = got.needs_day || [];   // null: no app says, so neither does the page
			needs.textContent = '';
			needs.hidden = !list.length;
			if (!list.length) { return; }
			needs.appendChild(el('h3', 'zsch-bd-needs-h', t('needs', list.length)));
			var ul = el('ul', 'zsch-bd-needs-list');
			list.forEach(function (n) {
				var li = el('li', 'zsch-bd-need');
				li.setAttribute('data-project', String(n.project_id));
				var face = btn('zsch-bd-face', '', { 'data-bd': 'open' });
				face.appendChild(el('span', 'zsch-bd-place', V.place(n)));
				var more = [n.street || n.city ? n.code : '', n.kind_label, n.sold_label ? t('sold', n.sold_label) : ''].filter(Boolean).join(' · ');
				if (more) { face.appendChild(el('span', 'zsch-bd-more', more)); }
				face.setAttribute('aria-label', [V.place(n), more].filter(Boolean).join(', '));
				face.addEventListener('click', function () { openProject(n.project_id); });
				li.appendChild(face);
				if (got.can_book && window.ZSCHBook) {
					var b = btn('zsch-bd-btn zsch-bd-btn--go', V.kind(n.stage).book || t('book'), { 'data-bd': 'book' });
					b.addEventListener('click', function () { book(n.project_id, 0); });
					li.appendChild(b);
				}
				ul.appendChild(li);
			});
			needs.appendChild(ul);
		}

		/* ── keeping up ────────────────────────────────────────────── */

		// A visit was booked, moved or cancelled anywhere on this page.
		document.addEventListener('zdz:schedule-changed', function () { load(); });
		var was = null;
		window.addEventListener('resize', function () {
			var is = phone();
			if (is !== was) { was = is; if (got) { draw(); } }
		});

		host._zschBoard = { refresh: load, root: root };
		(window.zdzWhenShown || function (el, fn) { fn(); })(host, function () { if (!turn) { load(); } });
		return host._zschBoard;
	}

	window.ZSCHBoard = { mount: mount };
}());
