/* Route Planner: Place yard signs, the corners on a map and one tap that books the whole drop.
 *
 *   ONE TAP    the big button runs with last time's settings, which are written on it. A chip changes one thing and asks again.
 *   THE PINS   everything on them comes from the site: the corner, its score and reasons, what its place's rules for signs were
 *              read to say, whether the sign fits them and how long it stays. "Not this one" puts in a spare the site already
 *              chose. Where the rules are still being read the pins are grey until they are: the page asks every 8 seconds,
 *              for 4 minutes at most. Where they are not clear the pins stay grey, and Do it leaves them out.
 *   HOMES      up to three customers' homes near those corners, H1 to H3: the street alone, when the work was finished, and that
 *              the homeowner is asked first.
 *   DO IT      one tap books what is ready, for the day on the button. The page sends the ids; the site kept the rest and checks
 *              each one again. The cards then show the booking, with Undo for 10 seconds. Change picks another day and, for
 *              whoever may, someone else to place them.
 *
 * trailer.js draws this in the Start tab: ZRP_SignFind.bind( { api, esc, toast, root, cfg(), isFront() }, { showing(), back(),
 * says( words ) } ), then draw( element ), run( what to change ) and took( the site's answer to a sentence about yard signs ).
 * A Project's id is text and is only ever handed on. Nothing is kept in the browser. */
(function () {
	'use strict';
	var POLL_MS = 8000, POLL_FOR = 240000, UNDO_MS = 10000;
	/* turn: which search this is, so the answers of one given up change nothing. button: the words of the last search, for the
	   front's big button. In S, found: notes said while searching; notes: those of the corners; off: the ids of what was taken
	   off, which stays off when the corners come again; rules: each place's rules as read so far; waiting: the places still
	   being read; may: whether this person may book; key: one press of Do it, kept until the site has clearly answered it. */
	var S = fresh(), X = null, H = null, turn = 0, button = '';

	function fresh() {
		return { busy: false, status: '', err: '', ask: '', set: null, areas: [], found: [], notes: [], pins: [], spares: [], homes: [], off: {}, open: {}, rules: {}, waiting: {}, chips: [], zones: [], designs: [], stock: null, where: false,
			may: false, drop: null, people: [], change: false, day: '', who: 0, key: '', booking: false, booked: null, line: '', bookErr: '', undoUntil: 0, undoT: null, poll: null, pollUntil: 0, map: null };
	}
	function esc(s) { return X.esc(s); }
	function zipWord() { var k = window.ZDZ && window.ZDZ.ui; return k && k.postcodeWord ? k.postcodeWord() : 'ZIP'; }   // what the business calls a postal code
	function cfg() { return ((X && X.cfg && X.cfg()) || {}).yard || {}; }
	function on(m, sel, fn, type) { Array.prototype.slice.call(m.querySelectorAll(sel)).forEach(function (el) { el.addEventListener(type || 'click', function (e) { fn(el, e); }); }); }
	function dots(list) { return list.filter(Boolean).join(' · '); }
	function count(n, one) { return n + ' ' + one + (n === 1 ? '' : 's'); }
	function link(url) { return /^https:\/\//i.test(String(url || '')) ? String(url) : ''; }
	function words(e, fallback) { return (e && e.message) || fallback; }
	/* A Project's id, exactly as the site sent it; '' for anything that is not one */
	function project(id) { return typeof id === 'string' && /^[A-Za-z0-9_-]{1,64}$/.test(id) ? id : ''; }
	function zoneLabel(name) { return /\b(?:zone|area)\b/i.test(name || '') ? name : name + ' zone'; }
	function waits() { return Object.keys(S.waiting); }
	function redraw() { var m = X && X.root ? X.root.querySelector('#zrp-main') : null; if (m && X.isFront() && H && H.showing()) { draw(m); } }
	function says(w) { if (w) { button = w; if (H && H.says) { H.says(w); } } }

	/* ------------------------------------------------------------ asking */
	/* A new search: the chips stay, to be read and, should this one fail, to be pressed */
	function begin() { var was = S; stop(); S = fresh(); S.set = was.set; S.designs = was.designs; S.chips = was.chips; S.busy = true; return ++turn; }
	function failed(text) { S.busy = false; S.status = ''; S.err = text; redraw(); }
	/* extra: what to change from last time's settings, which the site keeps */
	function run(extra) {
		var my; if (S.busy || S.booking) { return; }
		my = begin(); S.status = 'Reading what you asked…'; redraw();
		X.api('signs/ask', { method: 'POST', body: extra || {} }).then(function (r) { if (my === turn) { took(r); } }, function (e) { if (my === turn) { failed(words(e, 'The corners could not be found just now.')); } });
	}
	/* The search as the site read it: its areas are read one by one, then the corners are chosen */
	function took(r) {
		var my = turn, done = 0, tell = function () { S.status = 'Reading the road map… (' + done + ' of ' + S.areas.length + ')'; redraw(); };
		if (!r || r.route !== 'signs') { failed('That did not go through. Try again.'); return; }
		S.ask = r.ask; S.set = r.set || null; S.areas = r.areas || []; S.found = r.notes || []; S.designs = r.designs || []; S.chips = r.zones || [];
		says(r.says); rulesTook(r); tell();
		Promise.all(S.areas.map(function (a) {
			return X.api('trailer/area', { method: 'POST', body: { ask: S.ask, key: a.key } }).then(null, function (e) {
				if (my === turn) { S.found = S.found.concat([(a.name || 'One area') + ': ' + words(e, 'no answer.')]); }
			}).then(function () { if (my === turn) { done++; tell(); } });
		})).then(function () { if (my === turn) { S.status = 'Choosing the corners…'; redraw(); pick(); } });
	}
	function pick() {
		var my = turn;
		X.api('signs/pick', { method: 'POST', body: { ask: S.ask } }).then(function (r) {
			var kept; if (my !== turn || S.booked) { return; }
			r = r || {}; kept = keep(r.pins || [], r.spares || []);
			S.busy = false; S.status = ''; S.err = '';
			S.pins = kept.pins; S.spares = kept.spares; S.homes = numbered((r.homes || []).filter(function (h) { return !S.off[h.id]; }));
			S.notes = r.notes || []; S.stock = r.stock || null; S.drop = r.drop || null; S.set = r.set || S.set; S.people = r.people || []; S.zones = r.zones || []; S.may = !!r.booking;
			S.rules = {}; S.waiting = {}; says(r.says); rulesTook(r);
			timers(); redraw();
		}, function (e) {
			if (my !== turn || S.booked) { return; }
			if (S.pins.length) { timers(); return; }   // corners are shown already: asked again by itself
			failed(words(e, 'The corners could not be chosen just now.'));
		});
	}
	function rulesTook(r) {
		var rules = (r && r.rules) || {}, w = (r && r.waiting) || {};
		Object.keys(rules).forEach(function (j) { S.rules[j] = rules[j]; if (rules[j].wait) { S.waiting[j] = rules[j].name; } });
		Object.keys(w).forEach(function (j) { S.waiting[j] = w[j]; });
	}
	function numbered(list) { list.forEach(function (p, i) { p.n = i + 1; }); return list; }
	/* The corners come again when a place's rules were read meanwhile. Those on the screen keep their places, each as it now is,
	   what was taken off stays off, and only a gap is filled. */
	function keep(pins, spares) {
		var left = pins.concat(spares).filter(function (p) { return !S.off[p.id]; }), shown = [];
		var take = function (id) { var at = left.map(function (p) { return p.id; }).indexOf(id); if (at !== -1 && shown.length < pins.length) { shown.push(left.splice(at, 1)[0]); } };
		S.pins.forEach(function (p) { take(p.id); });
		left.slice().forEach(function (p) { take(p.id); });
		return { pins: numbered(shown), spares: left };
	}

	/* ------------------------------------------------------------ what goes on by itself */
	function stopPoll() { if (S.poll !== null) { window.clearTimeout(S.poll); S.poll = null; } }
	function stop() { stopPoll(); if (S.undoT !== null) { window.clearTimeout(S.undoT); S.undoT = null; } dropMap(); }
	function dropMap() { if (S.map) { try { S.map.remove(); } catch (e) {} S.map = null; } }
	/* The places still being read are asked about, and Undo is taken away when its time is over */
	function timers() {
		var my = turn, now = Date.now();
		if (waits().length && !S.busy && !S.booked && S.poll === null) {
			S.pollUntil = S.pollUntil || now + POLL_FOR;
			if (now < S.pollUntil) { S.poll = window.setTimeout(tick, POLL_MS); }
		}
		if (S.undoUntil > now && S.undoT === null) { S.undoT = window.setTimeout(function () { S.undoT = null; if (my === turn) { redraw(); } }, S.undoUntil - now + 50); }
	}

	/* Read since: the corners are chosen again */
	function tick() {
		var my = turn, places = waits();
		S.poll = null;
		X.api('sign/rules?jur=' + encodeURIComponent(places.join(','))).then(function (r) {
			var rules = (r && r.rules) || {}, done; if (my !== turn || S.booked) { return; }
			done = places.filter(function (j) { return rules[j] && !rules[j].wait; });
			done.forEach(function (j) { S.rules[j] = rules[j]; delete S.waiting[j]; });
			if (done.length) { pick(); } else { timers(); }
		}, function () { if (my === turn) { timers(); } });
	}
	/* A place whose rules are not clear, read once more */
	function readAgain(el) {
		var my = turn; el.disabled = true;
		X.api('sign/rules/read', { method: 'POST', body: { jur: el.getAttribute('data-reread') } }).then(function (r) {
			var rule = r && r.rule; if (my !== turn || !rule) { return; }
			X.toast('Reading the sign rules of ' + rule.name + ' again…');
			S.rules[rule.jur] = rule; S.pollUntil = 0;
			if (rule.wait) { S.waiting[rule.jur] = rule.name; pick(); }
		}, function (e) { el.disabled = false; X.toast(words(e, 'It could not be asked for just now.')); });
	}

	/* ------------------------------------------------------------ Do it */
	function ready() { return S.pins.filter(function (p) { return p.state === 'ready'; }); }
	function dayNow() { return S.day || (S.drop && S.drop.day) || ''; }
	function when() {
		var d = ((S.drop && S.drop.days) || []).filter(function (x) { return x.day === S.day; })[0];
		return d ? d.when : (S.drop && S.drop.when) || '';
	}
	function doItWords() {
		var n = ready().length, h = S.homes.length, ask = h ? count(h, 'home') + ' to ask' : '';
		return dots(['Do it', when(), h && !n ? ask : count(n, 'sign') + (h ? ' + ' + ask : '')]);
	}
	function key() {
		var a = '';
		try { var b = new Uint8Array(12); window.crypto.getRandomValues(b); for (var i = 0; i < b.length; i++) { a += ('0' + b[i].toString(16)).slice(-2); } } catch (e) { a = String(Date.now()) + String(Math.random()).slice(2, 12); }
		return a.replace(/[^A-Za-z0-9]/g, '').slice(0, 32);
	}
	function doIt() {
		var my = turn, ids = ready().concat(S.homes).map(function (p) { return p.id; }), body;
		if (!ids.length || S.booking || !S.may) { return; }
		S.key = S.key || key();
		body = { ask: S.ask, pins: ids, client: S.key };
		if (S.day) { body.day = S.day; }
		if (S.who) { body['for'] = S.who; }
		S.booking = true; S.bookErr = ''; redraw();
		X.api('signs/book', { method: 'POST', body: body }).then(function (r) {
			if (my !== turn) { if (r && r.line) { X.toast(r.line); } logsAgain(); return; }   // another search since: the logs show it
			S.booking = false; S.key = '';
			if (!r || !r.item) { S.bookErr = 'It could not be booked just now.'; redraw(); return; }
			stopPoll();
			S.booked = r.item; S.line = r.line || 'Booked.'; S.undoUntil = Date.now() + UNDO_MS;
			S.pins = numbered(ready());   // the ones in the booking, by the numbers it gave them
			timers(); logsAgain(); redraw();
		}, function (e) {
			if (my !== turn) { X.toast(words(e, 'The signs could not be booked just now.')); return; }
			S.booking = false; S.bookErr = words(e, 'The signs could not be booked just now.');
			if (e && e.status >= 400 && e.status < 500) { S.key = ''; }   // a clear refusal. After a lost answer the same key makes the next press the same booking
			redraw();
		});
	}
	function undo() {
		var it = S.booked, my = turn; if (!it || S.booking) { return; }
		S.booking = true; redraw();
		X.api('mkt/' + (+it.id) + '/undo', { method: 'POST', body: {} }).then(function () {
			X.toast('Undone: nothing is booked.'); logsAgain();
			if (my !== turn) { return; }
			S.booking = false; S.booked = null; S.line = ''; S.undoUntil = 0;
			redraw(); pick();   // what is free, and what was left out, as it is now
		}, function (e) { X.toast(words(e, 'It could not be undone just now.')); if (my === turn) { S.booking = false; redraw(); } });
	}
	function logsAgain() { if (window.ZRP_Marketing && window.ZRP_Marketing.refresh) { window.ZRP_Marketing.refresh(); } }
	/* A corner or a home taken off, and a spare in a corner's place. Another set of pins is another press of Do it. */
	function notThis(id) {
		var at = S.pins.map(function (p) { return p.id; }).indexOf(id), next;
		S.off[id] = true; S.key = '';
		if (at === -1) { S.homes = numbered(S.homes.filter(function (h) { return h.id !== id; })); }
		else { next = S.spares.shift(); if (next) { S.pins.splice(at, 1, next); } else { S.pins.splice(at, 1); } numbered(S.pins); }
		redraw();
	}
	function changed(what) { Object.assign(S, what); S.key = ''; redraw(); }

	/* ------------------------------------------------------------ drawing */
	/* Drawing again keeps what is being pressed under the finger, and what was opened open */
	function held(m) {
		var a = document.activeElement;
		if (!a || !m.contains(a) || !a.getAttribute) { return ''; }
		if (a.id) { return '#' + a.id; }
		return ['data-count', 'data-days', 'data-near', 'data-design', 'data-where', 'data-day', 'data-for', 'data-not'].map(function (k) { var v = a.getAttribute(k); return v === null ? '' : '[' + k + '="' + v.replace(/["\\]/g, '') + '"]'; }).filter(Boolean)[0] || '';
	}
	function draw(m) {
		var was = held(m), el;
		dropMap();
		Array.prototype.slice.call(m.querySelectorAll('[data-why]')).forEach(function (d) { S.open[d.getAttribute('data-why')] = d.open; });
		m.innerHTML = view(); wire(m); drawMap(m);
		el = was ? m.querySelector(was) : null;
		if (el && el.focus) { try { el.focus({ preventScroll: true }); } catch (e) { el.focus(); } }
	}
	function chip(attr, value, label, now) { return '<button type="button" class="zrp-chip" ' + attr + '="' + esc(value) + '" aria-pressed="' + (now ? 'true' : 'false') + '">' + esc(label) + '</button>'; }
	function chips() {
		var s = S.set, most = cfg().most || {}, top = +most.count || 15, days; if (!s) { return ''; }
		days = [14, 28, +s.days].filter(function (d, i, all) { return d > 0 && (d === +s.days || !most.days || d <= +most.days) && all.indexOf(d) === i; }).sort(function (a, b) { return a - b; });
		return '<div class="zrp-chips" role="group" aria-label="What this search asked for">' +
			'<span class="zrp-stepper" role="group" aria-label="How many signs"><button type="button" class="zrp-chip" data-count="-1" aria-label="One sign fewer"' + (+s.count <= 1 ? ' disabled' : '') + '>−</button><span class="zrp-stepper-n">' + count(+s.count, 'sign') + '</span>' +
			'<button type="button" class="zrp-chip" data-count="1" aria-label="One sign more"' + (+s.count >= top ? ' disabled' : '') + '>+</button></span>' +
			days.map(function (d) { return chip('data-days', d, d % 7 ? count(d, 'day') : count(d / 7, 'week'), d === +s.days); }).join('') +
			(cfg().schools ? chip('data-near', 'schools', 'Near schools', (s.near || []).indexOf('schools') !== -1) : '') +
			(S.designs.length > 1 ? S.designs.map(function (d) { return chip('data-design', d.key, d.name + (d.free === null || d.free === undefined ? '' : ' (' + d.free + ' free)'), d.key === s.design); }).join('') : '') +
			whereHtml(s.where || { kind: '', text: '' }) + '</div>';
	}
	function whereHtml(w) {
		var zone = w.kind === 'zone', place = zone ? zoneLabel(w.text) : (w.text || (S.chips.length ? 'Focus zones' : 'Best areas'));
		if (!S.where) { return '<button type="button" class="zrp-chip" id="zrp-sg-place" aria-label="Where: ' + esc(place) + '. Tap to change">' + esc(place) + ' ▾</button>'; }
		return '<span class="zrp-where-edit"><label class="zrp-sr" for="zrp-sg-where">Where</label><input id="zrp-sg-where" type="text" maxlength="80" enterkeyhint="search" placeholder="' + esc('a ' + zipWord() + (S.chips.length ? ', a place or a zone' : ' or a place')) + '" value="' + esc(zone ? '' : w.text) + '"><button type="button" class="zrp-chip" id="zrp-sg-go">Go</button></span>' +
			(S.chips.length ? '<span class="zrp-chips" role="group" aria-label="Your focus zones">' + S.chips.map(function (z) { return chip('data-where', 'zone:' + (+z.id), z.name, zone && +w.zone === +z.id); }).join('') + chip('data-where', '', 'All focus zones', !w.text) + '</span>' : '');
	}
	function view() {
		var reading = waits().map(function (j) { return S.waiting[j]; }), notes = S.found.concat(S.notes).filter(function (x, i, all) { return x && all.indexOf(x) === i; });
		return '<div class="zrp-card zrp-tr zrp-sg"><div class="zrp-tr-head"><h2>Place yard signs</h2><button type="button" class="zrp-link" id="zrp-sg-back">Start over</button></div>' + (S.booked ? '' : chips()) +
			(S.status ? '<p class="zrp-help" role="status"><span class="zdz-loading-spinner" aria-hidden="true"></span> ' + esc(S.status) + '</p>' : '') +
			(S.err ? '<p class="zrp-err" role="alert">' + esc(S.err) + '</p>' : '') +
			(reading.length && !S.booked ? '<p class="zrp-sr" role="status">Reading the sign rules of ' + esc(reading.join(', ')) + '. The corners there unlock when it is done.</p>' : '') +
			(S.booked ? bookedHtml() : '') +
			'<div class="zrp-tmap zrp-sgmap" id="zrp-sgmap" role="region" aria-label="The signs on a map"></div>' +
			(S.booked ? '' : offerHtml()) + S.pins.map(pinCard).join('') + (S.homes.length ? homesHtml() : '') +
			(S.ask && !S.busy && !S.err && !S.pins.length ? '<p class="zrp-help">No corners found.</p>' : '') +
			rulesHtml() +
			(notes.length ? '<ul class="zrp-tr-notes">' + notes.map(function (n) { return '<li>' + esc(n) + '</li>'; }).join('') + '</ul>' : '') + '</div>';
	}
	/* The stock, the one button, and under it who places them and Change */
	function offerHtml() {
		var n = ready().length, grey = S.pins.length - n, st = S.stock, who;
		if (!S.pins.length && !S.homes.length) { return ''; }
		who = S.people.filter(function (p) { return p.id === S.who && !p.me; })[0];
		return (st ? '<p class="zrp-help">' + esc(dots([st.free + ' of ' + st.owned + ' free', st.out ? st.out + ' out' : '', st.missing ? st.missing + ' missing' : '', st.planned ? st.planned + ' booked' : ''])) + '</p>' : '') +
			(S.may ? '<button type="button" class="zrp-btn zrp-btn-primary zrp-doit" id="zrp-sg-doit"' + (S.booking || !(n + S.homes.length) ? ' disabled' : '') + '>' + esc(S.booking ? 'Booking…' : doItWords()) + '</button>' +
				'<p class="zrp-under">' + esc(who ? (who.name || who.who) + ' places them' : 'You place them') + ' · <button type="button" class="zrp-link" id="zrp-sg-change" aria-expanded="' + (S.change ? 'true' : 'false') + '">Change</button></p>' + (S.change ? changeHtml() : '')
				: '<p class="zrp-when">' + esc(when()) + '</p>') +
			(grey ? '<p class="zrp-help">' + (grey === 1 ? '1 grey pin is' : grey + ' grey pins are') + ' left out.</p>' : '') +
			(S.bookErr ? '<p class="zrp-err" role="alert">' + esc(S.bookErr) + '</p>' : '');
	}
	function changeHtml() {
		return '<div class="zrp-book-change"><div class="zrp-chips" role="group" aria-label="Which day">' + ((S.drop && S.drop.days) || []).map(function (d) { return chip('data-day', d.day, d.label, d.day === dayNow()); }).join('') + '</div>' +
			(S.people.length ? '<label class="zrp-book-who">Who places them <select data-for="1">' + S.people.map(function (p) { return '<option value="' + (+p.id) + '"' + ((S.who ? S.who === p.id : p.me) ? ' selected' : '') + '>' + esc(p.me ? 'Me (' + p.who + ')' : p.name || p.who) + '</option>'; }).join('') + '</select></label>' : '') + '</div>';
	}
	function bookedHtml() {
		return '<div class="zrp-booked" role="status"><strong>' + esc(S.line) + '</strong><p>My next shows it from the evening before. Start it there: a photo at each pin places that sign.</p>' +
			'<div class="zrp-row">' + (Date.now() < S.undoUntil ? '<button type="button" class="zrp-btn zrp-btn-quiet" id="zrp-sg-undo"' + (S.booking ? ' disabled' : '') + '>Undo</button>' : '') + '<button type="button" class="zrp-btn zrp-btn-quiet" id="zrp-sg-done">See it with your logs</button></div></div>';
	}
	/* The rule in the site's own words, its section the link to the page it is on */
	function ruleLine(rule) {
		var url = link(rule.url), line = esc(rule.line || ''), sec = esc(rule.section || ''), at = sec ? line.lastIndexOf(sec) : -1, a;
		if (!url || rule.wait) { return line; }
		a = '<a href="' + esc(url) + '" target="_blank" rel="noopener noreferrer">';
		return at === -1 ? line + ' ' + a + 'Read it</a>' : line.slice(0, at) + a + sec + '</a>' + line.slice(at + sec.length);
	}
	function pinCard(p) {
		var rule = p.rule || {}, reasons = p.reasons || [], ok = p.state === 'ready', src = function (s) { return s ? ' <small class="zrp-from">' + esc(s) + '</small>' : ''; };
		return '<article class="zrp-spot' + (ok ? '' : ' is-grey') + '" data-pin="' + esc(p.id) + '">' +
			'<header class="zrp-spot-head"><span class="zrp-pin zdz-pair" aria-hidden="true">' + (+p.n) + '</span><h3>' + esc(p.title) + ' <small>' + esc([p.side, p['in']].filter(Boolean).join(', ')) + '</small></h3><span class="zrp-tscore" role="img" aria-label="Score ' + (+p.score) + ' of 100">' + (+p.score) + '</span></header>' +
			(p.zone ? '<p class="zrp-zon">' + esc(zoneLabel(p.zone.name)) + '</p>' : '') +
			(reasons.length ? '<p class="zrp-lead">' + esc(reasons[0].text) + src(reasons[0].src) + '</p>' : '') +
			'<p class="zrp-rule' + (ok ? '' : ' is-warn') + '">' + ruleLine(rule) + '</p>' +
			'<p class="zrp-help">' + esc(dots(['Stays ' + p.stay, p.fits])) + '</p>' +
			(ok ? '' : '<p class="zrp-help">' + (p.state === 'reading' ? 'It unlocks by itself when the rules are read.' : 'Left out: what this place says about signs at corners is not clear. An administrator can write it in Settings.') + '</p>') +
			(reasons.length > 1 ? '<details class="zrp-why" data-why="' + esc(p.id) + '"' + (S.open[p.id] ? ' open' : '') + '><summary>Why this corner</summary><ul>' + reasons.slice(1).map(function (r) { return '<li>' + esc(r.text) + src(r.src) + '</li>'; }).join('') + '</ul></details>' : '') +
			'<footer class="zrp-row">' + (link(p.street_view) ? '<a class="zrp-btn zrp-btn-quiet" href="' + esc(link(p.street_view)) + '" target="_blank" rel="noopener noreferrer">See the street ›</a>' : '') +
			(S.booked ? '' : '<button type="button" class="zrp-btn zrp-btn-quiet" data-not="' + esc(p.id) + '">Not this one</button>') +
			(p.state === 'unclear' && cfg().rules && rule.jur && S.rules[rule.jur] ? '<button type="button" class="zrp-btn zrp-btn-quiet" data-reread="' + esc(rule.jur) + '">Read its rules again</button>' : '') + '</footer></article>';
	}
	function homesHtml() {
		return '<h3 class="zrp-sg-homes">Customers\' homes near these corners</h3><p class="zrp-help">' + (S.booked ? 'Each waits until you have asked: They said yes, then place it.' : 'Booked with the corners. Each waits until you have asked: They said yes, then place it.') + '</p>' + S.homes.map(homeCard).join('');
	}
	/* A customer's home: its street alone, never the name or the number. The Project has the rest, for whoever may open it. */
	function homeCard(h) {
		var pid = project(h.project), go = pid && window.Bridge && typeof window.Bridge.loadApp === 'function';
		return '<article class="zrp-spot zrp-sg-home" data-home="' + esc(h.id) + '"><header class="zrp-spot-head"><span class="zrp-pin zdz-pair is-home" aria-hidden="true">H' + (+h.n) + '</span><h3>' + esc(h.title) + ' <small>' + esc(h.near) + '</small></h3></header>' +
			'<p class="zrp-lead">' + esc(dots([h.ask, h.finished])) + '</p><p class="zrp-rule">' + ruleLine(h.rule || {}) + '</p><p class="zrp-help">' + esc(dots(['Stays ' + h.stay, h.fits])) + '</p>' +
			'<footer class="zrp-row">' + (go ? '<button type="button" class="zrp-btn zrp-btn-quiet" data-proj="' + esc(pid) + '">Open the Project</button>' : '') + (S.booked ? '' : '<button type="button" class="zrp-btn zrp-btn-quiet" data-not="' + esc(h.id) + '">Not this one</button>') + '</footer></article>';
	}
	/* What each place's rules were read to say about a sign at a corner. Not legal advice, and it says so. */
	function rulesHtml() {
		var say = { allowed: 'lets a sign stand', no_ban_found: 'no ban found', not_allowed: 'no signs at its corners', unclear: 'not clear' };
		var js = Object.keys(S.rules).sort(function (a, b) { return String(S.rules[a].name).localeCompare(String(S.rules[b].name)); });
		if (!js.length) { return ''; }
		return '<div class="zrp-rules"><p><strong>What each place\'s own rules were read to say of signs at corners</strong></p><ul>' + js.map(function (j) {
			var r = S.rules[j], url = link(r.url), w = r.wait ? 'being read…' : (r.permit ? 'asks for a permit' : (say[r.corner] || (r.status === 'failed' ? 'could not be read' : 'not read yet')));
			var sec = r.wait ? '' : (url ? '<a href="' + esc(url) + '" target="_blank" rel="noopener noreferrer">' + esc(r.section || 'the page') + '</a>' : esc(r.section || ''));
			return '<li class="' + (r.corner_ok ? 'is-ok' : 'is-warn') + '"><strong>' + esc(r.name) + '</strong> · ' + dots([esc(w), sec]) + '</li>';
		}).join('') + '</ul><p class="zrp-help">This is not legal advice. Open the section, and look at the signs on the street, before you leave a sign there.</p></div>';
	}

	/* ------------------------------------------------------------ what a press does */
	function wire(m) {
		var where = function () { var el = m.querySelector('#zrp-sg-where'); if (el) { run({ where: el.value.trim() }); } };
		var away = function () { stop(); turn++; S = fresh(); if (H) { H.back(); } };   // a search still running is given up
		on(m, '#zrp-sg-back', away);
		on(m, '#zrp-sg-done', away);
		on(m, '#zrp-sg-doit', doIt);
		on(m, '#zrp-sg-undo', undo);
		on(m, '#zrp-sg-change', function () { S.change = !S.change; redraw(); });
		on(m, '#zrp-sg-place', function () { var el; S.where = true; redraw(); el = m.querySelector('#zrp-sg-where'); if (el) { el.focus(); } });
		on(m, '#zrp-sg-go', where);
		on(m, '#zrp-sg-where', function (el, e) { if (e.key === 'Enter') { e.preventDefault(); where(); } }, 'keydown');
		on(m, '[data-count]', function (el) { run({ count: Math.max(1, +S.set.count + (+el.getAttribute('data-count'))) }); });
		on(m, '[data-days]', function (el) { run({ days: +el.getAttribute('data-days') }); });
		on(m, '[data-near]', function () { run({ near: (S.set.near || []).indexOf('schools') === -1 ? ['schools'] : [] }); });
		on(m, '[data-design]', function (el) { run({ design: el.getAttribute('data-design') }); });
		on(m, '[data-where]', function (el) { run({ where: el.getAttribute('data-where') }); });
		on(m, '[data-day]', function (el) { changed({ day: el.getAttribute('data-day') }); });
		on(m, '[data-for]', function (el) { var id = parseInt(el.value, 10) || 0; changed({ who: S.people.some(function (p) { return p.me && p.id === id; }) ? 0 : id }); }, 'change');
		on(m, '[data-not]', function (el) { notThis(el.getAttribute('data-not')); });
		on(m, '[data-reread]', readAgain);
		on(m, '[data-proj]', function (el) { window.Bridge.loadApp('projects', { project_id: el.getAttribute('data-proj') }); });
	}
	function drawMap(m) {
		var el = m.querySelector('#zrp-sgmap'), L = window.L, pins = S.pins.concat(S.homes), at = pins.map(function (p) { return [p.lat, p.lng]; });
		if (!L || !pins.length) { el.style.display = 'none'; return; }
		try {
			S.map = L.map(el, { zoomControl: true, attributionControl: true });
			L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap contributors' }).addTo(S.map);
			pins.forEach(function (p, i) {
				var home = p.kind === 'home', n = (home ? 'H' : '') + p.n;
				L.marker(at[i], { icon: L.divIcon({ className: 'zrp-tpin' + (home ? ' is-home' : (p.state === 'ready' ? '' : ' is-grey')), html: '<span class="zdz-pair">' + esc(n) + '</span>', iconSize: [30, 30], iconAnchor: [15, 15] }), title: n + '. ' + p.title, keyboard: true }).addTo(S.map)
					.on('click', function () { var a = m.querySelector((home ? '[data-home="' : '[data-pin="') + p.id + '"]'); if (a && a.scrollIntoView) { a.scrollIntoView({ behavior: 'smooth', block: 'start' }); } });
			});
			if (at.length === 1) { S.map.setView(at[0], 16); } else { S.map.fitBounds(at, { padding: [28, 28], maxZoom: 16 }); }
			if (window.ZRP_Zones) { window.ZRP_Zones.paint(S.map, S.zones); }
		} catch (e) { el.style.display = 'none'; }
	}

	window.ZRP_SignFind = {
		bind: function (x, h) { X = x; H = h; },
		draw: function (m) { draw(m); timers(); },
		run: run,
		took: function (r) { begin(); took(r); },
		/* the words for the front's big button after a search; now() puts them right when a zone they name was changed */
		says: function () { return button; },
		now: says,
		/* another tab was opened: a search under way still lands, and is drawn when this is shown again */
		leave: stop,
		_state: function () { return S; }
	};
})();
