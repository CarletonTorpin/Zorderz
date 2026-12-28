/**
 * Zorderz Scheduler: the booking sheet.
 *
 *   ZSCHBook.open( { ns: 'project', ref: '<project id>' } )   book a visit for a job, or move the one it has
 *   ZSCHBook.open( { appt: 111 } )                            move or cancel a booked visit
 *   ZSCHBook.find()                                           first ask which job, then book it
 *   ZSCHBook.close(), ZSCHBook.isOpen()
 *   ZSCHBook.asks( element )                                  what is asked about times, drawn into the element; gives a
 *                                                             function that reads it again
 *
 * One short sheet: who is going, which day, a start and an end, a note, and one Book press. The server decides who may
 * book whom, what the visit is for and where it is; the sheet only shows it. Busy time and days off are said, never
 * forbidden: the person booking knows more than the calendar does.
 *
 * A TIME SOMEBODY ELSE SET is not moved by whoever the visit is for: the sheet says who set it and asks for another one.
 * The visit stays as it is, and whoever is in charge says yes or no: on the visit's sheet, or above the calendar.
 *
 * It opens in the platform's own sheet (ZDZ.ui.sheet), so Back, Escape and a tap outside close it. Where the kit is
 * missing, open() and find() answer false and the caller goes on without them.
 *
 * Asked of the server (ZSCHVisits.api):
 *   GET  /book/options   who, where, how long, a free time, or the visit that is there already
 *   GET  /book/days      busy times by day for the people picked
 *   POST /book, /book/<id>/move, /book/<id>/cancel
 *   GET  /asks           what waits for this person's yes or no, and what became of what they asked
 *   POST /events/<id>/ask, /asks/<id>/answer, /asks/<id>/back
 *   GET  /projects/search
 *
 * Told to the page, on document: `zsch_booked` { appointment, origin } and `zsch_booking_cancelled` { id, origin }; after
 * every other answer, and after none, only that the Schedule may have changed (ZSCHVisits.tell()): a visit can be written
 * although its answer says otherwise, and every calendar on the page is then read again.
 */
(function () {
	'use strict';

	var V = window.ZSCHVisits;
	if (window.ZSCHBook || !V) { return; }

	var t = V.t, el = V.el, btn = V.btn, toMin = V.toMin, hhmm = V.hhmm;
	var LAYER = '100080';      // above any page or sheet that asks for a booking
	var UNDO_MS = 10000;
	var ARMED_MS = 6000;       // how long "Yes, cancel this visit" waits for its second tap
	var NOTE_MS = 6000;        // how long the page says what became of a visit whose sheet was closed
	var NOTE_MAX = 500;
	var WHY_MAX = 300;
	var IS_DAY = /^\d{4}-\d{2}-\d{2}$/;

	/** The open sheet: one at a time. */
	var cur = null;

	/** A key of its own for each sheet: a press sent twice is one booking. */
	function newKey() {
		try {
			if (window.crypto && typeof window.crypto.randomUUID === 'function') { return window.crypto.randomUUID(); }
		} catch (e) { /* the next line will do */ }
		return 'k' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 12) + Math.random().toString(36).slice(2, 12);
	}

	/* ── the sheet itself ──────────────────────────────────────────── */

	/** Open an empty sheet; null when the page has no kit to open one with. */
	function shell(title) {
		var ui = V.kit('sheet');
		if (!ui || !V.kit('request')) { return null; }
		close();
		var st = { body: el('div', 'zsch-bk'), foot: el('div', 'zdz-sheet-foot zsch-bk-foot'), key: newKey(), timers: [] };
		st.sheet = ui.sheet({
			title: title,
			body: st.body,
			onClose: function () {
				st.timers.forEach(clearTimeout);
				if (cur === st) { cur = null; }
			}
		});
		st.sheet.el.classList.add('zsch-bk-sheet');
		st.sheet.el.appendChild(st.foot);
		if (st.sheet.el.parentNode) { st.sheet.el.parentNode.style.zIndex = LAYER; }
		cur = st;
		return st;
	}

	function close() { if (cur) { cur.sheet.close(); } }

	function title(st, text) {
		var h = st.sheet.el.querySelector('.zdz-sheet-title');
		if (h) { h.textContent = text; }
	}

	function later(st, ms, fn) { st.timers.push(setTimeout(function () { if (cur === st) { fn(); } }, ms)); }

	/** Say what became of a visit whose sheet is closed already, above whatever lies on the page now. */
	function sayAfter(text, bad) {
		var ui = V.kit('toast');
		var said = ui && text ? ui.toast(text, { kind: bad ? 'error' : 'success', duration: NOTE_MS }) : null;
		var host = said && said.el && said.el.parentNode;
		if (!host) { return; }
		host.style.zIndex = String(+LAYER + 40);
		setTimeout(function () { if (!host.children.length) { host.style.zIndex = ''; } }, NOTE_MS + 1000);
	}

	/** Empty the sheet; the footer takes its hairline away while it holds nothing. */
	function clear(st) {
		st.body.textContent = '';
		st.foot.textContent = '';
		st.foot.hidden = true;
	}

	function say(cls, text, role) {
		var p = el('p', cls, text);
		if (role) { p.setAttribute('role', role); }
		return p;
	}

	/** The big button at the bottom, and quiet ones under it. */
	function foot(st, main, quiet) {
		st.foot.textContent = '';
		st.foot.appendChild(main);
		var row = el('div', 'zsch-bk-row');
		(quiet || []).filter(Boolean).forEach(function (b) { row.appendChild(b); });
		if (row.children.length) { st.foot.appendChild(row); }
		st.foot.hidden = false;
	}

	function big(text) { return btn('zdz-btn zdz-btn--primary zdz-btn--block', text); }

	/** One sentence and one button: the job's answer is no, or the work is done. */
	function end(st, heading, line, quiet, cls, role) {
		clear(st);
		if (heading) { title(st, heading); }
		st.body.appendChild(say(cls || 'zsch-bk-done', line, role || 'status'));
		var ok = big(t(role === 'alert' ? 'close' : 'done'));
		ok.addEventListener('click', close);
		foot(st, ok, quiet);
		try { ok.focus({ preventScroll: true }); } catch (e) { /* not on screen yet */ }
	}

	function refuse(st, why) { end(st, '', why, null, 'zsch-bk-err', 'alert'); }

	/** Under the title: the street and the town. */
	function where(st, o) {
		var line = V.place(o.place);
		if (line) { st.body.appendChild(el('p', 'zsch-bk-where', line)); }
	}

	/** Why the last press was refused, where the eye is: above the form. */
	function complain(st, why) {
		st.err.textContent = why;
		st.err.hidden = !why;
		if (why && st.err.scrollIntoView) { st.err.scrollIntoView({ block: 'nearest' }); }
	}

	/* ── which job? ────────────────────────────────────────────────── */

	function find() {
		var st = shell(t('which'));
		if (!st) { return false; }
		st.foot.hidden = true;
		st.body.appendChild(el('p', 'zsch-bk-small', t('which_hint')));
		var q = el('input', 'zsch-bk-input zsch-bk-q');
		q.type = 'search';
		q.setAttribute('aria-label', t('find'));
		q.setAttribute('autofocus', '');
		q.setAttribute('autocomplete', 'off');
		q.setAttribute('enterkeyhint', 'search');
		st.body.appendChild(q);
		var list = el('div', 'zsch-bk-found');
		list.setAttribute('aria-live', 'polite');
		st.body.appendChild(list);

		var wait = 0, turn = 0;
		q.addEventListener('input', function () {
			var words = q.value.trim(), mine = ++turn;
			clearTimeout(wait);
			list.textContent = '';
			if (words.length < 2) { return; }
			wait = setTimeout(function () {
				if (cur !== st) { return; }
				list.appendChild(el('p', 'zsch-bk-small', t('searching')));
				V.api('/projects/search?q=' + encodeURIComponent(words)).then(function (r) {
					if (cur !== st || mine !== turn) { return; }
					list.textContent = '';
					var found = (r && r.results) || [];
					if (!r || !r.success || !found.length) {
						list.appendChild(el('p', 'zsch-bk-small', !r || !r.success ? (r && r.error) || t('failed') : t(r.available === false ? 'no_projects' : 'no_match')));
						return;
					}
					found.forEach(function (p) {
						var b = btn('zsch-bk-job', '', { 'data-project': String(p.id) });
						b.appendChild(el('span', 'zsch-bk-job-name', p.name || p.code));
						b.appendChild(el('span', 'zsch-bk-job-more', [p.name ? p.code : '', p.address, p.appointment_id ? t('is_booked') : ''].filter(Boolean).join(' · ')));
						b.addEventListener('click', function () { begin(st, { ns: 'project', ref: String(p.id), appt: 0 }); });
						list.appendChild(b);
					});
				});
			}, 220);
		});
		return true;
	}

	/* ── opening for one job or one visit ──────────────────────────── */

	function open(args) {
		args = args || {};
		var want = { ns: String(args.ns || ''), ref: String(args.ref || ''), appt: parseInt(args.appt, 10) || 0 };
		if (!want.appt && (!want.ns || !want.ref)) { return false; }
		var st = shell(t(want.appt ? 'move_title' : 'book'));
		if (!st) { return false; }
		begin(st, want);
		return true;
	}

	function begin(st, want) {
		st.want = want;
		clear(st);
		title(st, t(want.appt ? 'move_title' : 'book'));
		st.body.appendChild(say('zsch-bk-small', t('getting'), 'status'));
		V.api('/book/options?ns=' + encodeURIComponent(want.ns) + '&ref=' + encodeURIComponent(want.ref) + (want.appt ? '&appt=' + want.appt : '')).then(function (o) {
			if (cur !== st) { return; }
			if (!o || !o.success) { refuse(st, (o && o.error) || t('no_job')); return; }
			if (want.appt && !(o.booked && o.booked.appt_id)) { refuse(st, t('gone')); return; }
			build(st, o);
		});
	}

	/** The person a visit belongs to, of the ones who can be booked; undefined when they left or lost the Schedule. */
	function leadOf(o) {
		var id = +(((o.booked || {}).crew || [])[0]) || 0;
		return (o.people || []).filter(function (p) { return +p.user_id === id; })[0];
	}

	/**
	 * A visit that is only told: somebody else's, or one whose lead is no longer on the Schedule. The server moves a visit
	 * for its lead only, so that one can be cancelled and booked again, and nothing else is offered.
	 */
	function told(st, o) {
		var b = o.booked, who = leadOf(o), quiet = null;
		title(st, t('already_title'));
		clear(st);
		where(st, o);
		asked(st, b);
		st.body.appendChild(say('zsch-bk-note', who
			? t('already_theirs', V.day(b.date), V.range(b.start, b.end), V.initials(who))
			: t('already', V.day(b.date), V.range(b.start, b.end)), 'status'));
		if (!who && (b.crew || []).length) {
			st.body.appendChild(el('p', 'zsch-bk-small', t(b.can_move ? 'lead_gone' : 'lead_gone_ask')));
			if (b.can_move) {
				st.moving = parseInt(b.appt_id, 10);
				st.origin = o.origin || null;
				quiet = cancelButton(st);
			}
		}
		if (b.stays) { st.body.appendChild(el('p', 'zsch-bk-small', b.stays)); }
		var ok = big(t('close'));
		ok.addEventListener('click', close);
		foot(st, ok, [quiet]);
	}

	/* ── the form ──────────────────────────────────────────────────── */

	function build(st, o) {
		/* The server's answer decides. A job somebody has booked already comes back with its visit and no token, even
		 * when Book was pressed: the sheet then moves that visit and never makes a second one. */
		var booked = o.booked && o.booked.appt_id ? o.booked : null;
		var asks = !!(booked && booked.asks);   // somebody else set the time of this visit of theirs
		if (booked && !asks && (!booked.can_move || !leadOf(o))) { told(st, o); return; }
		var g = V.times();

		st.opt = o;
		st.asks = asks;
		st.moving = booked ? parseInt(booked.appt_id, 10) : 0;
		st.origin = o.origin || { ns: st.want.ns, ref_id: st.want.ref };
		st.len = Math.max(g.step, Math.ceil((parseInt(o.duration_min, 10) || 120) / g.step) * g.step);
		st.others = !!o.can_book_others;
		st.people = o.people || [];
		st.names = V.shortNames(st.people);
		st.byId = {};
		st.me = 0;
		st.people.forEach(function (p) {
			st.byId[+p.user_id] = p;
			if (p.me) { st.me = +p.user_id; }
		});
		st.days = [];
		st.asked = {};   // days looked up on their own, because somebody picked them by date

		// Who: the visit's own people, else the ones the job names, else whoever installs; a person who books only for
		// themselves starts with themselves.
		var hint = !booked && o.hint && o.hint.date >= V.now().date ? o.hint : null;
		var crew = (booked ? booked.crew : o.crew_default || []).map(Number);
		if (!booked && !st.others) { crew = [st.me]; }
		crew = crew.filter(function (id, i) { return st.byId[id] && crew.indexOf(id) === i; });
		if (!crew.length && hint && st.others && st.byId[+hint.assignee_user_id]) { crew = [+hint.assignee_user_id]; }
		st.crew = crew;
		st.lead = booked ? crew[0] || 0 : 0;

		// When: the visit's own times, else the day the job suggests, else the first free time.
		var from = booked || hint || o.suggested || {};
		var at = V.snap(from.start, from.end) || ['', ''];
		st.date = from.date || '';
		st.start = at[0];
		st.end = at[1];
		st.fixed = !!(hint && st.start);        // a time the job names stays when another day is tapped
		st.fits = from === o.suggested && !!st.start;   // the server's free time, looked for in the lead's calendar alone
		st.anyDay = !st.date || st.fits;        // nobody has named the day, or the time: offer() looks for them
		st.anyTime = !st.start || st.fits;

		title(st, asks ? t('ask_title') : (booked ? t('move_title') : V.kind(o.kind).book || t('book')));
		clear(st);
		where(st, o);
		asked(st, booked);
		if (asks) {
			st.body.appendChild(say('zsch-bk-note', (booked.set_words ? booked.set_words + ' ' : '') + t('ask_stays', V.day(booked.date), V.range(booked.start, booked.end))));
		} else if (booked) {
			st.body.appendChild(say('zsch-bk-note', t(st.want.appt ? 'booked_for' : 'already_yours', V.day(booked.date), V.range(booked.start, booked.end))));
		} else if (hint) {
			var who = st.byId[+hint.assignee_user_id];
			var line = V.day(hint.date) + (toMin(hint.start) >= 0 ? ', ' + V.clock(toMin(hint.start)) : '') + (who ? ' · ' + V.initials(who) : '');
			var note = say('zsch-bk-note', t('suggested', line));
			if (hint.basis) { note.appendChild(el('span', 'zsch-bk-basis', hint.basis)); }
			st.body.appendChild(note);
		}
		st.err = say('zsch-bk-err', '', 'alert');
		st.err.hidden = true;
		st.body.appendChild(st.err);

		formWho(st);
		formDay(st);
		formTime(st, g);
		if (!booked || asks) {
			st.note = el('textarea', 'zsch-bk-input');
			st.note.maxLength = asks ? WHY_MAX : NOTE_MAX;
			st.note.rows = 2;
			st.note.placeholder = t(asks ? 'ask_why_hint' : 'note_hint');
			field(st, asks ? 'ask_why' : 'note', st.note);
		}
		formFoot(st);

		drawCrew(st);
		showDays(st);
	}

	/** A heading with what belongs under it. */
	function field(st, word, node, tag) {
		var s = el(tag || 'label', 'zsch-bk-field');
		s.appendChild(el('span', 'zsch-bk-label', t(word)));
		s.appendChild(node);
		st.body.appendChild(s);
		return s;
	}

	function group(word) {
		var g = el('div', 'zsch-bk-chips');
		g.setAttribute('role', 'group');
		g.setAttribute('aria-label', t(word));
		return g;
	}

	function formWho(st) {
		st.crewBox = group('who');
		var s = field(st, 'who', st.crewBox, 'div');
		st.crewNote = el('p', 'zsch-bk-small');
		s.appendChild(st.crewNote);
		s.hidden = st.asks && st.me !== st.lead;   // who helps is the lead's to say
	}

	function formDay(st) {
		st.dayBox = group('day');
		st.dayBox.classList.add('zsch-bk-days');
		var s = field(st, 'day', st.dayBox, 'div');
		var pick = el('label', 'zsch-bk-pick');
		pick.appendChild(el('span', '', t('pick_day')));
		st.dateBox = el('input', 'zsch-bk-input');
		st.dateBox.type = 'date';
		st.dateBox.setAttribute('data-zdz-typed', 'no');   // a day that is picked, not words that would be lost
		st.dateBox.min = V.now().date;
		st.dateBox.addEventListener('change', function () {
			if (IS_DAY.test(st.dateBox.value)) { pickDay(st, st.dateBox.value); }
		});
		pick.appendChild(st.dateBox);
		s.appendChild(pick);
	}

	function timeBox(word, g) {
		var s = el('select', 'zsch-bk-input');
		s.setAttribute('data-time', word);
		for (var n = g.first; n <= g.last; n += g.step) {
			var o = el('option', '', V.clock(n));
			o.value = hhmm(n);
			s.appendChild(o);
		}
		return s;
	}

	function formTime(st, g) {
		var row = el('div', 'zsch-bk-times');
		['start', 'end'].forEach(function (w) {
			st[w + 'Box'] = timeBox(w, g);
			var l = el('label', '');
			l.appendChild(el('span', 'zsch-bk-small', t(w)));
			l.appendChild(st[w + 'Box']);
			row.appendChild(l);
		});
		var s = field(st, 'time', row, 'div');
		st.busyBox = el('ul', 'zsch-bk-busy');
		s.appendChild(st.busyBox);
		st.clash = say('zsch-bk-clash', '', 'status');
		st.clash.hidden = true;
		s.appendChild(st.clash);

		st.startBox.addEventListener('change', function () {
			st.anyDay = st.anyTime = false;
			// The visit keeps its length and moves whole.
			var len = Math.max(g.step, toMin(st.end) - toMin(st.start));
			st.start = st.startBox.value;
			st.end = hhmm(Math.min(g.last, toMin(st.start) + len));
			drawTimes(st);
		});
		st.endBox.addEventListener('change', function () {
			st.anyDay = st.anyTime = false;
			st.end = st.endBox.value;
			drawTimes(st);
		});
	}

	function formFoot(st) {
		st.go = big(t(st.asks ? 'ask_go' : (st.moving ? 'move' : 'book')));
		st.go.setAttribute('data-zsch-book', 'go');
		st.go.addEventListener('click', function () { submit(st); });
		var quiet = null;
		if (st.asks) {
			quiet = btn('zdz-btn zdz-btn--quiet zsch-bk-danger', t('ask_off'), { 'data-zsch-book': 'ask-off' });
			quiet.addEventListener('click', function () { ask(st, quiet, true); });
		} else if (st.moving) {
			quiet = cancelButton(st);
		} else if (!V.data().pv) {
			/* The full editor, for a repeat, a colour or an invitation. The launch button's own listener hears this press
			 * (schedule-button.js); the sheet then gets out of its way. */
			quiet = btn('zdz-btn zdz-btn--quiet', t('more'), { 'data-zdz-schedule-more': '', 'data-ns': st.want.ns, 'data-ref': st.want.ref });
			quiet.addEventListener('click', function () { setTimeout(close, 0); });
		}
		foot(st, st.go, [quiet]);
	}

	function cancelButton(st) {
		var b = btn('zdz-btn zdz-btn--quiet zsch-bk-danger', t('cancel'), { 'data-zsch-book': 'cancel' });
		b.addEventListener('click', function () { askCancel(st, b); });
		return b;
	}

	/* ── who ───────────────────────────────────────────────────────── */

	/**
	 * May this person be tapped? Somebody who books for others picks anyone. Anyone else leads their own visit and may
	 * bring helpers. A moved visit keeps its lead; its helpers are the lead's or a booker's to change. Nobody is added to
	 * a crew that is full.
	 */
	function mayPick(st, id) {
		if (st.crew.length >= (+V.data().crew_max || 8) && st.crew.indexOf(id) < 0) { return false; }
		if (st.moving) { return id !== st.lead && (st.others || st.me === st.lead); }
		return st.others || (st.me > 0 && id !== st.me);
	}

	function drawCrew(st) {
		var box = st.crewBox;
		box.textContent = '';
		var open = st.others || (st.moving ? st.me === st.lead : st.me > 0);   // else only the visit's own people are shown
		var list = st.people.filter(function (p) { return open || st.crew.indexOf(+p.user_id) >= 0; });
		if (!list.length) { box.appendChild(el('p', 'zsch-bk-small', t('nobody'))); }
		list.forEach(function (p) {
			var id = +p.user_id, at = st.crew.indexOf(id), on = at >= 0;
			var chip = btn('zsch-bk-chip' + (on ? ' is-on' : ''), '', { 'data-user': String(id), 'aria-pressed': on ? 'true' : 'false' });
			chip.appendChild(el('span', 'zsch-bk-dot', V.initials(p)));
			chip.appendChild(el('span', 'zsch-bk-name', st.names[id]));
			var role = at === 0 ? 'lead' : (on ? 'helper' : (p.installs ? 'installs' : ''));
			if (role) { chip.appendChild(el('span', 'zsch-bk-role', t(role))); }
			chip.setAttribute('aria-label', st.names[id] + (role ? ', ' + t(role) : ''));
			chip.disabled = !mayPick(st, id);
			chip.addEventListener('click', function () {
				var i = st.crew.indexOf(id);
				if (i >= 0) { st.crew.splice(i, 1); } else { st.crew.push(id); }
				drawCrew(st);
				var again = box.querySelector('[data-user="' + id + '"]');
				if (again) { again.focus(); }
				showDays(st);
			});
			box.appendChild(chip);
		});
		st.crewNote.textContent = st.asks ? '' : st.moving ? t('crew_handover') : (!st.crew.length ? t('crew_pick') : (st.crew.length > 1 ? t('crew_first') : ''));
	}

	/* ── which day ─────────────────────────────────────────────────── */

	/** The days of whoever is picked now, and what is offered for them. */
	function showDays(st) {
		var all = loadDays(st);
		// The server's free time may be on a day past the ones that are asked for: its busy times are read before it is judged.
		all.then(function (now) {
			return now && st.fits && !dayOf(st, st.date) ? loadDays(st, st.date) : now;
		}).then(function (now) {
			if (!now || cur !== st) { return; }
			offer(st);
			setDate(st, st.date);
			st.shown = st.shown || { date: st.date, start: st.start, end: st.end, crew: st.crew.slice() };
		});
	}

	/**
	 * The busy times of the people picked, for the next days offered; with nobody picked the days alone. Gives false when
	 * somebody else was picked meanwhile: an answer about an earlier crew is dropped.
	 */
	function loadDays(st, only) {
		var turn = only ? st.turn : (st.turn = (st.turn || 0) + 1);
		if (!only) { st.asked = {}; }
		return V.api('/book/days?user_ids=' + st.crew.join(',') + '&from=' + (only || '') + '&count=' + (only ? 1 : 10) + (st.moving ? '&exclude=' + st.moving : '')).then(function (r) {
			if (cur !== st || st.turn !== turn) { return false; }
			var read = !!(r && r.success && r.days);
			var days = read ? r.days : [];
			if (only) { st.asked[only] = days[0] || { date: only, busy: [], unread: !read }; } else { st.days = days; }
			return true;
		});
	}

	function dayOf(st, date) {
		return st.days.filter(function (d) { return d.date === date; })[0] || st.asked[date] || null;
	}

	/**
	 * The day and the time that nobody has named: the first where everybody picked has room. Looked for again whenever
	 * somebody else is picked, until a day or a time is chosen by hand; the server's free time stays while it fits.
	 */
	function offer(st) {
		if (st.fits) {
			var d = dayOf(st, st.date);
			if (!(d && d.off) && isFree(st, st.date, toMin(st.start), toMin(st.end))) { return; }
			st.fits = false;
		}
		if (st.anyDay) { st.date = firstOpenDay(st); }
		if (st.anyTime) {
			st.start = st.end = '';
			toFirstFree(st, st.date, st.len);
		}
	}

	/** The first day with room for the visit, else the first that is no day off. */
	function firstOpenDay(st) {
		var open = st.days.filter(function (d) { return !d.off; });
		var one = open.filter(function (d) { return firstFree(st, d.date, st.len); })[0] || open[0] || st.days[0];
		return one ? one.date : V.now().date;
	}

	function isFree(st, date, a, z) {
		return !((dayOf(st, date) || {}).busy || []).some(function (b) { return a < toMin(b.end) && z > toMin(b.start); });
	}

	/** Where to begin looking on a day: the usual start, and today not before now. */
	function lookFrom(date) {
		var g = V.times(), now = V.now();
		return date === now.date && now.min > g.usual ? g.first + Math.ceil((now.min - g.first) / g.step) * g.step : g.usual;
	}

	/** The first start of that day where a visit so long fits around what is busy; '' when there is none. */
	function firstFree(st, date, len) {
		var g = V.times();
		for (var n = lookFrom(date); n + len <= g.last; n += g.step) { if (isFree(st, date, n, n + len)) { return hhmm(n); } }
		return '';
	}

	/** That time into the sheet. A day without one leaves the times as they are, and drawTimes() says so. */
	function toFirstFree(st, date, len) {
		var at = firstFree(st, date, len);
		if (!at) { return; }
		st.start = at;
		st.end = hhmm(toMin(at) + len);
	}

	function fixEnd(st) {
		if (toMin(st.end) <= toMin(st.start)) { st.end = hhmm(Math.min(V.times().last, toMin(st.start) + st.len)); }
	}

	function drawDays(st) {
		st.dayBox.textContent = '';
		var g = V.times();
		st.days.forEach(function (d) {
			var on = d.date === st.date;
			var b = btn('zsch-bk-chip zsch-bk-day' + (on ? ' is-on' : '') + (d.off ? ' is-off' : ''), '', { 'data-date': d.date, 'aria-pressed': on ? 'true' : 'false' });
			var words = String(d.label || V.day(d.date)).split(' ');
			b.appendChild(el('span', 'zsch-bk-name', words[0]));
			b.appendChild(el('span', '', words.slice(1).join(' ')));
			var mins = (d.busy || []).reduce(function (sum, x) {
				return sum + Math.max(0, Math.min(g.last, toMin(x.end)) - Math.max(g.first, toMin(x.start)));
			}, 0);
			var how = !st.crew.length ? '' : (d.off ? t('off') : (mins ? t('hours_busy', Math.round(mins / 30) / 2) : t('free')));
			if (how) { b.appendChild(el('span', 'zsch-bk-role', how)); }
			b.setAttribute('aria-label', words.join(' ') + (how ? ', ' + how : ''));
			b.addEventListener('click', function () { pickDay(st, d.date); });
			st.dayBox.appendChild(b);
		});
		var picked = st.dayBox.querySelector('.is-on');
		if (picked && picked.scrollIntoView) { picked.scrollIntoView({ block: 'nearest', inline: 'nearest' }); }
	}

	function setDate(st, date) {
		st.date = date;
		st.dateBox.value = date || '';
		drawDays(st);
		drawTimes(st);
		if (date && !dayOf(st, date)) {
			loadDays(st, date).then(function () { if (cur === st && st.date === date) { drawTimes(st); } });
		}
	}

	/** Another day, chosen by hand: the visit goes to that day's first free time, unless its own time was given. */
	function pickDay(st, date) {
		var free = function () {
			if (st.moving || st.fixed) { return; }
			toFirstFree(st, date, st.start ? Math.max(V.times().step, toMin(st.end) - toMin(st.start)) : st.len);
		};
		st.anyDay = st.fits = false;
		if (dayOf(st, date)) { free(); setDate(st, date); return; }
		st.date = date;
		loadDays(st, date).then(function () { if (cur === st && st.date === date) { free(); setDate(st, date); } });
	}

	/* ── what time ─────────────────────────────────────────────────── */

	function drawTimes(st) {
		var g = V.times();
		if (toMin(st.start) < 0) { st.start = hhmm(Math.min(g.last - g.step, lookFrom(st.date))); }
		fixEnd(st);
		st.startBox.value = st.start;
		st.endBox.value = st.end;
		Array.prototype.forEach.call(st.startBox.children, function (o) { o.disabled = toMin(o.value) >= g.last; });
		Array.prototype.forEach.call(st.endBox.children, function (o) { o.disabled = toMin(o.value) <= toMin(st.start); });

		var d = dayOf(st, st.date) || {}, a = toMin(st.start), z = toMin(st.end);
		st.busyBox.textContent = '';
		if (d.unread) { st.busyBox.appendChild(el('li', '', t('unread'))); }
		if (d.off) { st.busyBox.appendChild(el('li', '', t('day_off'))); }
		(d.busy || []).forEach(function (b) { st.busyBox.appendChild(el('li', '', t('busy', V.range(b.start, b.end)))); });
		var hit = (d.busy || []).filter(function (b) { return a < toMin(b.end) && z > toMin(b.start); })[0];
		var or = st.asks ? 'ask_' : '';   // what can be done all the same: book it, or ask for it
		var words = d.off ? t(or + 'clash_off') : (hit ? t(or + 'clash', V.range(hit.start, hit.end)) : (gone(st, a) ? t(or + 'passed') : ''));
		if (words && !d.off && !firstFree(st, st.date, z - a)) {
			words = t(st.date === V.now().date && V.now().min > g.usual ? 'no_room_today' : 'no_room', long(z - a), V.clock(g.usual)) + ' ' + words;
		}
		if (st.clash.textContent !== words) { st.clash.textContent = words; }
		st.clash.hidden = !words;
	}

	/** Has today's start gone by, a step ago or more? Not said of a visit under way that is opened to be moved. */
	function gone(st, start) {
		var now = V.now(), b = st.moving ? st.opt.booked : null, at = b && V.snap(b.start, b.end);
		return st.date === now.date && start + V.times().step <= now.min && !(at && b.date === st.date && at[0] === st.start);
	}

	/** "45 minutes", "1 hour", "2.5 hours". */
	function long(min) {
		if (min === 60) { return t('one_hour'); }
		return min > 60 && min % 30 === 0 ? t('n_hours', min / 60) : t('n_minutes', min);
	}

	/* ── booking, moving, cancelling ───────────────────────────────── */

	/** Run one write with its button saying so. A second press while it runs does nothing. */
	function send(st, button, busyWord, path, body, then) {
		if (st.sending) { return; }
		st.sending = true;
		var word = button.textContent;
		button.disabled = true;
		if (busyWord) { button.textContent = busyWord; }
		V.api(path, { method: 'POST', body: body }).then(function (r) {
			st.sending = false;
			if (cur === st) {
				button.disabled = false;
				button.textContent = word;
			}
			then(r || {}, cur === st);
		});
	}

	function submit(st) {
		complain(st, '');
		if (!st.crew.length) { complain(st, t('crew_pick')); return; }
		if (!IS_DAY.test(st.date)) { complain(st, t('need_day')); return; }
		if (toMin(st.end) <= toMin(st.start)) { complain(st, t('need_end')); return; }
		if (st.asks) { ask(st, st.go, false); return; }
		var body = { date: st.date, start: st.start, end: st.end, crew: st.crew.slice(), client_request_id: st.key };
		if (st.moving) {
			var b = st.opt.booked || {};
			body.was = st.was || [b.date, b.start, b.end].join(' ');   // where it was when this sheet opened
		} else {
			body.token = st.opt.token || '';
			body.note = st.note.value.slice(0, NOTE_MAX);
			body.shown = st.shown;
		}
		send(st, st.go, t(st.moving ? 'moving' : 'booking'), st.moving ? '/book/' + st.moving + '/move' : '/book', body, function (r, here) {
			var good = !!(r.success && r.appointment), no = r.error || t(st.moving ? 'not_moved' : 'not_booked');
			V.tell(good ? 'zsch_booked' : '', { appointment: r.appointment, origin: st.origin });
			if (!here) { sayAfter(good ? r.line : no, !good); return; }   // closed while it was on its way
			if (!good) {
				if (r.was) { st.was = r.was; }
				complain(st, no);
				return;
			}
			done(st, r);
		});
	}

	function done(st, r) {
		var undo = null, id = parseInt(r.appointment.id, 10);
		if (!st.moving) {
			undo = btn('zdz-btn zdz-btn--quiet', t('undo'), { 'data-zsch-book': 'undo' });
			undo.addEventListener('click', function () { cancel(st, undo, id, t('undone')); });
			later(st, UNDO_MS, function () { if (undo.parentNode && !undo.disabled) { undo.parentNode.removeChild(undo); } });
		}
		end(st, t(st.moving ? 'moved_title' : 'booked_title'), r.line, [undo]);
		if ((r.warnings || []).length) { st.body.appendChild(el('p', 'zsch-bk-small', t('overlap'))); }
	}

	/** Two taps: the first asks, the second cancels. */
	function askCancel(st, b) {
		if (st.sending) { return; }
		if (b.getAttribute('data-sure') === '1') { cancel(st, b, st.moving, t('cancelled')); return; }
		b.setAttribute('data-sure', '1');
		b.textContent = t('cancel_sure');
		later(st, ARMED_MS, function () {
			if (st.sending) { return; }
			b.setAttribute('data-sure', '0');
			b.textContent = t('cancel');
		});
	}

	function cancel(st, b, id, said) {
		send(st, b, '', '/book/' + id + '/cancel', {}, function (r, here) {
			var no = r.error || t('not_cancelled');
			V.tell(r.success ? 'zsch_booking_cancelled' : '', { id: id, origin: st.origin });
			if (!here) { sayAfter(r.success ? said : no, !r.success); return; }
			if (r.success) { end(st, t('cancelled_title'), said); return; }
			var old = st.body.querySelector('.zsch-bk-late');
			if (old) { old.parentNode.removeChild(old); }
			st.body.appendChild(say('zsch-bk-err zsch-bk-late', no, 'alert'));
		});
	}

	/* ── asking for another time ───────────────────────────────────── */

	/**
	 * What they would like goes to whoever is in charge: another time, or (off) that the visit be taken off. Who helps is the
	 * lead's to say as before, so a changed crew is saved first, at the time the visit has.
	 */
	function ask(st, button, off) {
		var b = st.opt.booked, at = V.snap(b.start, b.end) || [b.start, b.end], why = st.note.value.trim().slice(0, WHY_MAX);
		var ids = function (list) { return (list || []).map(Number).sort().join(); };
		var same = st.date === b.date && st.start === at[0] && st.end === (at[1] || st.end), crew = !off && ids(st.crew) !== ids(b.crew);
		complain(st, '');
		if (off && !why) { complain(st, t('ask_off_why')); st.note.focus(); return; }
		if (!off && same && !crew) { complain(st, t('ask_same')); return; }
		if (crew) {
			send(st, button, t('asking'), '/book/' + st.moving + '/move', { date: b.date, start: b.start, end: b.end, crew: st.crew.slice(), client_request_id: st.key }, function (r, here) {
				V.tell(r.success ? 'zsch_booked' : '', { appointment: r.appointment, origin: st.origin });
				if (!r.success) {
					if (here) { complain(st, r.error || t('failed')); } else { sayAfter(r.error || t('failed'), true); }
					return;
				}
				b.crew = st.crew.slice();
				if (!here) { sayAfter(t('ask_crew_saved')); return; }
				if (same) { end(st, t('ask_title'), t('ask_crew_saved')); } else { ask(st, button, false); }
			});
			return;
		}
		var body = off ? { kind: 'cancel', note: why } : { kind: 'move', date: st.date, start: st.start, end: st.end, note: why };
		body.was = st.was || [b.date, b.start, b.end].join(' ');
		var says = off ? t('ask_sent_off') : t('ask_sent', when(st), when(b));
		send(st, button, t('asking'), '/events/' + st.moving + '/ask', body, function (r, here) {
			V.tell('', null);
			if (!here) { sayAfter(r.success ? says : r.error || t('failed'), !r.success); return; }
			if (r.success) { end(st, t('ask_sent_title'), says); return; }
			if (r.was) { st.was = r.was; }
			complain(st, r.error || t('failed'));
		});
	}

	/** "Fri Nov 27, 2 to 4 PM" of anything with a day and two times. */
	function when(x) { return V.day(x.date) + ', ' + V.range(x.start, x.end); }

	/** The open ask about the visit this sheet shows, for whoever asked and whoever may answer. */
	function asked(st, b) {
		if (b && b.ask) { st.body.appendChild(askRow(b.ask, function (line) { if (cur === st) { end(st, t('ask_title'), line); } })); }
	}

	/**
	 * One ask, as a row: Yes and No for whoever may say so; "Take it back", or what became of it, for whoever asked.
	 * after( what happened, in a sentence ) is called once it is answered or taken back.
	 */
	function askRow(a, after) {
		var off = a.kind === 'cancel', open = a.status === 'open', was = (a.was || {}).label || '', want = (a.wants || {}).label || '';
		var who = a.who || t('somebody'), by = a.answered_by || t('somebody'), head, sub;
		if (!a.mine) {
			head = off ? t('ask_wants_off', who) : t('ask_wants', who, want);
			sub = off ? was : t('ask_instead', was);
		} else if (open) {
			head = off ? t('ask_yours_off') : t('ask_yours', want);
			sub = t('ask_until', was);
		} else {
			head = a.status === 'yes' ? (off ? t('ask_got_off') : t('ask_got', want)) : (a.status === 'no' ? (off ? t('ask_not_off') : t('ask_not', was)) : t(a.status === 'late' ? 'ask_late' : 'ask_gone'));
			sub = a.status === 'yes' || a.status === 'no' ? t('ask_by_' + a.status, by) : (a.status === 'late' ? want || was : '');
		}
		var box = el('div', 'zsch-ask' + (a.can_answer ? ' is-yours' : '')), word = a.mine ? a.answer : a.note;
		box.setAttribute('data-ask', String(a.id));
		box.appendChild(el('p', 'zsch-ask-head', head));
		sub = [a.place, sub].filter(Boolean).join(' · ');
		if (sub) { box.appendChild(el('p', 'zsch-ask-sub', sub)); }
		if (word) { box.appendChild(el('p', 'zsch-ask-word', '\u201c' + word + '\u201d')); }
		if (!open || !(a.can_answer || a.mine)) { return box; }

		var err = say('zsch-bk-err', '', 'alert'), row = el('div', 'zsch-ask-acts');
		err.hidden = true;
		box.appendChild(err);
		box.appendChild(row);
		var act = function (text, does, go, press) {
			var b = btn('zsch-ask-btn' + (go ? ' is-go' : ''), text, { 'data-ask-does': does });
			b.addEventListener('click', press);
			row.appendChild(b);
			return b;
		};
		var tellIt = function (what, body, line) {
			var all = Array.prototype.slice.call(box.querySelectorAll('button'));
			all.forEach(function (b) { b.disabled = true; });
			err.hidden = true;
			V.api('/asks/' + a.id + '/' + what, { method: 'POST', body: body }).then(function (r) {
				var good = !!(r && r.success);
				if (good && after) { after(line); } else { sayAfter(good ? line : (r && r.error) || t('failed'), !good); }
				if (!good) {
					all.forEach(function (b) { b.disabled = false; });
					err.textContent = (r && r.error) || t('failed');
					err.hidden = false;
				}
				V.tell('', null);
			});
		};
		if (a.mine) {
			act(t('ask_back'), 'back', false, function () { tellIt('back', {}, t('ask_was_back', was)); });
			return box;
		}
		var choose = function () {
			row.textContent = '';
			act(t('ask_yes'), 'yes', true, function () { tellIt('answer', { yes: true, note: '' }, off ? t('ask_taken_off', who) : t('ask_moved', want, who)); });
			return act(t('ask_no'), 'no', false, function () {   // a word why, if they like; then it goes
				var why = el('input', 'zsch-bk-input');
				why.type = 'text';
				why.maxLength = WHY_MAX;
				why.placeholder = t('ask_no_why');
				why.setAttribute('aria-label', t('ask_no_why'));
				row.textContent = '';
				row.appendChild(why);
				act(t('ask_say_no'), 'no-go', true, function () { tellIt('answer', { yes: false, note: why.value.trim() }, t('ask_kept', was, who)); });
				act(t('ask_return'), 'return', false, function () { choose().focus(); });
				why.focus();
			});
		};
		choose();
		return box;
	}

	/** What waits for this person, drawn into `host`, which is hidden while there is nothing. Gives a function that reads it again. */
	function asks(host) {
		if (host._zschAsks) { return host._zschAsks; }
		var turn = 0, has = '';
		host._zschAsks = function () {
			var mine = ++turn;
			if (V.data().pv || !V.kit('request') || (host.contains(document.activeElement) && /INPUT/.test(document.activeElement.tagName))) { return; }   // somebody is writing why not
			V.api('/asks').then(function (r) {
				if (mine !== turn || !r || !r.success) { return; }   // not known: what stands there stays
				var list = (r.to_answer || []).concat(r.mine || []), now = JSON.stringify(list);
				if (now === has) { return; }
				has = now;
				host.textContent = '';
				host.hidden = !list.length;
				list.forEach(function (a) { host.appendChild(askRow(a)); });
			});
		};
		return host._zschAsks;
	}

	window.ZSCHBook = { open: open, find: find, close: close, isOpen: function () { return !!cur; }, asks: asks };
}());
