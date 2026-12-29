/* Route Planner: the front ("What are you planning?") and "Park the trailer", three spots on a map.
 *
 *   ONE TAP    the big button runs with last time's settings, which are written on it. There is no Find button.
 *   ONE LINE   a sentence goes when the speaking stops, or on Enter. The site reads it and the page shows what was read as
 *              chips; a chip pressed changes that one thing, and the spots come again. A sentence about another job opens
 *              the screen that does it.
 *   THE CARDS  everything on them comes from the site: the spot, its score, its reasons, the day, and what the place's own
 *              rules were read to say, with the section as a link. "Not this one" puts in a spare the site already chose.
 *   RULES      a place whose rules are still being read shows its spots and waits; the page asks every 8 seconds, for 4
 *              minutes at most, and draws them again when the reading is done. Nothing here says that anything is legal.
 *   DO IT      where the site books trailers: one tap books the spot (the page sends the card's id; the site kept the rest
 *              and checks it again). The card turns into the booking, with Undo on it for 10 seconds. Change picks another
 *              trailer or, for whoever may, someone else to tow it. A trailer already booked then: the card says so and
 *              offers the free one in one tap.
 *
 * app.js hands this script its helpers: ZRP_Trailer.render( element, { api, esc, toast, root, cfg(), mk(), hasPlan(), isFront(),
 * go( tab, options ) } ). Yard signs (ZRP_SignFind) and zones (ZRP_Zones) draw in this tab when they are there. Nothing is kept
 * in the browser. */
(function () {
	'use strict';
	var POLL_MS = 8000, POLL_FOR = 240000, AGAIN_MS = 50000, UNDO_MS = 10000;
	/* view: front | results | zones | signs. run: which search this is, so the answers of one given up change nothing. found:
	   notes said while searching; notes: those of the spots. rules: each place's rule as read so far; waiting: the places
	   still being read. bk: the bookings (book: who and which may be chosen; done, err, open, keys: by card). */
	var T = { view: 'front', run: 0, busy: false, text: '', ask: '', set: null, says: '', signSays: '', areas: [], signs: [], spots: [], spares: [], found: [], notes: [], rules: {}, waiting: {}, err: '', status: '', choose: '',
		poll: null, pollUntil: 0, again: null, wx: '', map: null, zones: [], chips: null, zone: 0, listening: false, where: false, open: {}, bk: null };
	var X = null;
	bookingsAfresh();

	function bookingsAfresh() { T.bk = { on: false, book: null, done: {}, busy: '', err: {}, open: {}, keys: {}, trailer: '', who: 0 }; }
	function esc(s) { return X.esc(s); }
	function zipWord() { var k = window.ZDZ && window.ZDZ.ui; return k && k.postcodeWord ? k.postcodeWord() : 'ZIP'; }   // what the business calls a postal code
	function cfg() { return (X && X.cfg()) || {}; }
	function main() { return X && X.root ? X.root.querySelector('#zrp-main') : null; }
	function each(root, sel, fn) { Array.prototype.slice.call(root.querySelectorAll(sel)).forEach(fn); }
	function on(m, sel, fn, type) { each(m, sel, function (el) { el.addEventListener(type || 'click', function (e) { fn(el, e); }); }); }
	function unique(list) { return list.filter(function (x, i) { return x && list.indexOf(x) === i; }); }
	function dots(list) { return list.filter(Boolean).join(' · '); }
	function link(url) { return /^https:\/\//i.test(String(url || '')) ? String(url) : ''; }
	function words(e, fallback) { return (e && e.message) || fallback; }
	function waits() { return Object.keys(T.waiting); }
	/* The zones and the yard signs draw themselves; only the front and the spots are drawn here */
	function redraw() { var m = main(); if (m && X.isFront() && (T.view === 'front' || T.view === 'results')) { draw(m); } }

	/* ------------------------------------------------------------ asking */
	/* given: the site's answer to this very sentence, when another screen already has it */
	function park(extra, given) {
		if (T.busy) { return; }
		var run = ++T.run, sent = String((extra && extra.text) || '');
		var mine = function () { return run === T.run; };
		stopPoll(); stopAgain(); bookingsAfresh();
		T.busy = true; T.err = ''; T.choose = ''; T.wx = ''; T.where = false; T.status = 'Reading what you asked…'; T.view = 'results';
		T.spots = []; T.spares = []; T.found = []; T.notes = []; T.rules = {}; T.waiting = {}; T.open = {};
		redraw();
		(given && typeof given === 'object' ? Promise.resolve(given) : X.api('trailer/ask', { method: 'POST', body: extra || {} })).then(function (r) {
			if (!mine()) { return null; }
			r = r || {};
			if (elsewhere(r, sent)) { return null; }
			T.ask = r.ask; T.set = r.set || null; T.says = r.says || ''; T.areas = r.areas || []; T.found = r.notes || []; T.signs = r.signs || [];
			if (r.zones) { T.chips = r.zones; }
			took(r);
			var done = 0, tell = function () { T.status = 'Reading the road map… (' + done + ' of ' + T.areas.length + ')'; redraw(); };
			tell();
			return Promise.all(T.areas.map(function (a) {
				return X.api('trailer/area', { method: 'POST', body: { ask: T.ask, key: a.key } }).then(function (ra) {
					if (mine()) { took(ra); done++; tell(); }
				}, function (e) {
					if (mine()) { T.found = T.found.concat([(a.name || 'One area') + ': ' + words(e, 'no answer.')]); done++; tell(); }
				});
			})).then(function () { return mine() ? pick() : null; });
		}).then(null, function (e) {
			if (mine()) { T.busy = false; T.status = ''; T.err = words(e, 'The spots could not be found just now.'); redraw(); }
		});
	}
	/* An answer that belongs to another screen: opened there. True when it was one. */
	function elsewhere(r, sent) {
		if (r.route === 'trailer') { return false; }
		T.busy = false; T.status = ''; T.view = 'front';
		if (r.route === 'plan') {
			var o = r.plan && typeof r.plan === 'object' ? { hang: r.plan, said: sent || T.text } : (r.where && r.where.text ? { area: r.where.text } : {});
			sentOff(sent); redraw(); X.go('plan', o);
		} else if (r.route === 'survey') {
			sentOff(sent); redraw(); X.go('survey');
		} else if (r.route === 'signs' && yard()) {
			sentOff(sent); T.view = 'signs'; var m = main(); if (m) { draw(m); } yard().took(r);
		} else {
			T.choose = r.note || 'What should I plan? Tap one.'; redraw();
		}
		return true;
	}
	/* A sentence that went on to another screen leaves the box, so the next one is not joined on to it. Only while the box
	   still holds just that sentence. A trailer search keeps its own: the spots are here. */
	function sentOff(v) {
		v = v.trim(); if (!v) { return; }
		if (T.text.trim() === v) { T.text = ''; }
		var el = main() && main().querySelector('#zrp-say');
		if (el && el.value.trim() === v) { el.value = ''; }
	}
	function pick() {
		var run = T.run;
		T.status = 'Choosing the spots…'; redraw();
		return X.api('trailer/pick', { method: 'POST', body: { ask: T.ask } }).then(function (r) {
			if (run !== T.run) { return; }
			r = r || {};
			T.busy = false; T.status = ''; T.err = ''; T.wx = '';
			T.spots = r.spots || []; T.spares = r.spares || []; T.notes = r.notes || []; T.zones = r.zones || []; T.says = r.says || T.says; T.set = r.set || T.set;
			T.bk.on = !!r.booking; T.bk.book = r.book && r.book.on ? r.book : null; T.bk.err = {};   // a booking made stays shown when the spots come again
			T.waiting = {}; took(r);
			if (r.forecast_down && T.again === null) { askAgain(); }
			redraw();
		}, function (e) {
			if (run === T.run) { T.busy = false; T.status = ''; T.err = words(e, 'The spots could not be chosen just now.'); redraw(); }
		});
	}
	/* The weather service did not answer: it is asked again by itself, once, a little later */
	function askAgain() {
		var run = T.run;
		T.wx = 'The weather service did not answer. Asking again in a minute…';
		T.again = window.setTimeout(function () { if (run === T.run && !T.busy && T.view === 'results') { pick(); } }, AGAIN_MS);
	}
	/* The rules an answer brings, and the places in it still being read, which the page then asks about */
	function took(r) {
		var rules = (r && r.rules) || {}, w = (r && r.waiting) || {};
		Object.keys(rules).forEach(function (j) { T.rules[j] = rules[j]; if (rules[j].wait) { T.waiting[j] = rules[j].name; } else { delete T.waiting[j]; } });
		Object.keys(w).forEach(function (j) { T.waiting[j] = w[j]; });
		if (waits().length && T.poll === null) { startPoll(); }
	}
	function startPoll() { stopPoll(); T.pollUntil = Date.now() + POLL_FOR; T.poll = window.setTimeout(tick, POLL_MS); }
	function stopPoll() { if (T.poll !== null) { window.clearTimeout(T.poll); T.poll = null; } }
	function stopAgain() { if (T.again !== null) { window.clearTimeout(T.again); T.again = null; } }
	function tick() {
		var jurs = waits(), run = T.run, more = function () { if (run === T.run && waits().length && Date.now() < T.pollUntil) { T.poll = window.setTimeout(tick, POLL_MS); } };
		T.poll = null;
		if (!jurs.length || Date.now() > T.pollUntil || !X.isFront()) { return; }
		X.api('trailer/rules?jur=' + encodeURIComponent(jurs.join(','))).then(function (r) {
			if (run !== T.run) { return; }
			var rules = (r && r.rules) || {}, done = jurs.filter(function (j) { return rules[j] && !rules[j].wait; });
			Object.keys(rules).forEach(function (j) { T.rules[j] = rules[j]; });
			done.forEach(function (j) { delete T.waiting[j]; });
			more();
			// read while the areas are still loading: only the line changes, the spots come with the pick
			if (done.length) { if (!T.busy && T.spots.length + T.spares.length) { pick(); } else { redraw(); } }
		}, more);
	}
	function send() {
		var el = main() && main().querySelector('#zrp-say'), v = (el ? el.value : T.text).trim();
		if (v) { T.text = v; park({ text: v }); }
	}
	/* The microphone: one sentence, which goes when the speaking stops */
	function listen() {
		var SR = window.SpeechRecognition || window.webkitSpeechRecognition, kit = (window.ZDZ && window.ZDZ.ui) || {}, r, heard = '';
		if (T.listening) { return; }
		if (!SR) { X.toast('This browser cannot listen. Type it instead.'); return; }
		try { r = new SR(); } catch (e) { X.toast('The microphone could not start.'); return; }
		var stop = function () { T.listening = false; redraw(); };
		r.lang = kit.locale ? kit.locale() : 'en-US'; r.interimResults = true; r.continuous = false;
		r.onresult = function (ev) {
			heard = Array.prototype.map.call(ev.results, function (x) { return x[0].transcript; }).join('');
			var el = main() && main().querySelector('#zrp-say'); if (el) { el.value = heard; }
		};
		r.onerror = stop;
		r.onend = function () { stop(); if (heard.trim()) { T.text = heard.trim(); park({ text: T.text }); } };
		T.listening = true; redraw();
		try { r.start(); } catch (e) { stop(); }
	}

	/* ------------------------------------------------------------ yard signs and zones, where the site has them */
	/* Yard signs draw in this tab; they are handed the app's helpers and the way back */
	function yard() {
		var f = window.ZRP_SignFind; if (!f) { return null; }
		f.bind(X, { showing: function () { return T.view === 'signs'; }, back: toFront, says: function (w) { T.signSays = w; } });
		return f;
	}
	function placeSigns(extra) { var f = yard(), m = main(); if (!f) { return; } stopPoll(); T.view = 'signs'; if (m) { draw(m); } f.run(extra || {}); }
	function toFront() { stopPoll(); T.view = 'front'; redraw(); }
	/* The zones on a map: Park the trailer there runs the search on that zone */
	function openZones(m) {
		var focus = T.zone; T.zone = 0;
		window.ZRP_Zones.render(m, X, {
			focus: focus,
			back: toFront,
			park: function (where) { T.view = 'front'; park({ where: where }); },
			logSigns: function () { toFront(); if (window.ZRP_Marketing && window.ZRP_Marketing.launch) { window.ZRP_Marketing.launch({ log: 'signs' }); } },
			says: function (w) { T.says = w; },
			changed: refreshFront
		});
	}
	function zoneChips() { return T.chips || ((cfg().zones || {}).list || []).filter(function (z) { return z.kind === 'focus'; }); }
	/* "Northtown zone"; a name that already says zone or area stays as it is */
	function zoneLabel(name) { return /\b(?:zone|area)\b/i.test(name || '') ? name : name + ' zone'; }

	/* ------------------------------------------------------------ drawing */
	/* Drawing again keeps what is being pressed under the finger, and what was opened open */
	function held(m) {
		var a = document.activeElement;
		if (!a || !m.contains(a) || !a.getAttribute) { return ''; }
		if (a.id) { return '#' + a.id; }
		return ['data-chip', 'data-zone', 'data-not', 'data-doit', 'data-change', 'data-tr'].map(function (k) { var v = a.getAttribute(k); return v === null ? '' : '[' + k + '="' + v.replace(/["\\]/g, '') + '"]'; }).filter(Boolean)[0] || '';
	}
	function draw(m) {
		dropMap();
		if (T.view === 'zones' && window.ZRP_Zones) { openZones(m); return; }
		if (T.view === 'signs' && yard()) { yard().draw(m); return; }
		var was = held(m);
		each(m, '[data-why]', function (d) { T.open[d.getAttribute('data-why')] = d.open; });
		if (T.view === 'results') { m.innerHTML = results(); wireResults(m); drawMap(m); } else { T.view = 'front'; m.innerHTML = front(); wireFront(m); }
		var el = was ? m.querySelector(was) : null;
		if (el && el.focus) { try { el.focus({ preventScroll: true }); } catch (e) { el.focus(); } }
	}
	function dropMap() { if (T.map) { try { T.map.remove(); } catch (e) {} T.map = null; } }

	function big(id, name, line, more) { return '<button type="button" class="zrp-park' + (more || '') + '" id="' + id + '"' + (cfg().ready ? '' : ' disabled') + '><strong>' + esc(name) + '</strong><span>' + esc(line) + '</span></button>'; }
	function front() {
		var c = cfg();
		return '<div class="zrp-card zrp-front"><div id="zrp-mkt-slot"></div><h2>What are you planning?</h2>' +
			'<div class="zrp-say-row"><label class="zrp-sr" for="zrp-say">Say what you are planning</label><input id="zrp-say" type="text" autocomplete="off" enterkeyhint="send" maxlength="600" placeholder="Say it in one line, then Enter" value="' + esc(T.text) + '">' +
			'<button type="button" class="zrp-btn zrp-btn-quiet zrp-mic" id="zrp-mic" aria-pressed="' + (T.listening ? 'true' : 'false') + '">' + (T.listening ? 'Listening…' : 'Say it') + '</button></div>' +
			(T.choose ? '<p class="zrp-help" role="status">' + esc(T.choose) + '</p>' : '') +
			(c.park ? big('zrp-park', 'Park the trailer', T.says || c.says || '') : '') +
			(c.yard && c.yard.on && window.ZRP_SignFind ? big('zrp-place', 'Place yard signs', T.signSays || yard().says() || c.yard.says || '', ' zrp-place') : '') +
			(c.ready ? '' : '<p class="zrp-help">Finding places needs Doorhangers, for the road map, and the Charts app with its hub connected' + (c.zones && c.zones.on ? ', or a focus zone' : '') + '.</p>') +
			zonesLine() +
			'<div class="zrp-two">' + (X.hasPlan() ? '<button type="button" class="zrp-btn zrp-btn-quiet" id="zrp-go-plan">Plan door hangers</button>' : '') +
			'<button type="button" class="zrp-btn zrp-btn-quiet" id="zrp-go-survey">Drive-by survey</button></div>' +
			(T.err ? '<p class="zrp-err" role="alert">' + esc(T.err) + '</p>' : '') + '</div>';
	}
	function wireFront(m) {
		var slot = m.querySelector('#zrp-mkt-slot'), say = m.querySelector('#zrp-say');
		if (slot && window.ZRP_Marketing) { window.ZRP_Marketing.mount(slot, X); }   // the logs, above the planning
		on(m, '#zrp-park', function () { park({}); });
		on(m, '#zrp-place', function () { placeSigns({}); });
		on(m, '#zrp-mic', listen);
		on(m, '#zrp-go-plan', function () { X.go('plan', {}); });
		on(m, '#zrp-go-survey', function () { X.go('survey'); });
		say.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); send(); } });
		say.addEventListener('input', function () { T.text = say.value; });
		wireZones(m);
	}
	function wireZones(m) { on(m, '#zrp-go-zones', function () { T.view = 'zones'; T.zone = 0; draw(m); }); }
	/* The front's line for the zones: a few of their names, or what a zone is for */
	function zonesLine() {
		var z = cfg().zones; if (!z || !z.on || !window.ZRP_Zones) { return ''; }
		var list = z.list || [], some = list.slice(0, 3).map(function (x) { return x.name + (x.kind === 'keepout' ? ' (keep out)' : ''); });
		if (list.length > 3) { some.push((list.length - 3) + ' more'); }
		return '<button type="button" class="zrp-zline" id="zrp-go-zones"><span class="zrp-zline-t"><strong>Zones</strong><span>' + esc(dots(some) || 'Circle an area to focus on, or to keep out of') + '</span></span><span class="zrp-zline-go" aria-hidden="true">Map ›</span></button>';
	}
	/* Zones read again while the front is shown change only their own line and the big button's words: what is being typed stays */
	function refreshFront() {
		var m = main(); if (!m || !X.isFront() || T.view !== 'front') { return; }
		var line = m.querySelector('#zrp-go-zones'), says = m.querySelector('#zrp-park span'), box = document.createElement('div');
		box.innerHTML = zonesLine();
		if (line && box.firstChild) { line.parentNode.replaceChild(box.firstChild, line); wireZones(m); }
		if (says) { says.textContent = T.says || cfg().says || ''; }
	}

	/* ------------------------------------------------------------ the spots */
	function chip(k, label, more) { return '<button type="button" class="zrp-chip' + (k === 'sign' ? ' zrp-chip-sign' : '') + '" data-chip="' + k + '"' + (more || '') + '>' + esc(label) + '</button>'; }
	function chips() {
		var s = T.set; if (!s) { return ''; }
		var near = function (k, label) { return chip('near-' + k, label, ' aria-pressed="' + (s.near.indexOf(k) !== -1 ? 'true' : 'false') + '"'); };
		var zs = zoneChips(), zone = s.where.kind === 'zone', place = zone ? zoneLabel(s.where.text) : (s.where.text || (zs.length ? 'Focus zones' : 'Best areas'));
		return '<div class="zrp-chips" role="group" aria-label="What was read">' + (cfg().schools ? near('schools', 'Schools') : '') + near('entrances', 'Entrances') +
			chip('stay', s.stay.label + ' ▾', ' aria-label="How long: ' + esc(s.stay.label) + '. Tap to change"') +
			(T.where ? whereEdit(s, zs, zone) : chip('where', place + ' ▾', ' aria-label="Where: ' + esc(place) + '. Tap to change"')) +
			(s.sign ? chip('sign', s.sign, ' title="' + esc(s.sign) + '"' + (T.signs.length > 1 ? ' aria-label="What it promotes: ' + esc(s.sign) + '. Tap for the next"' : ' disabled')) : '') + '</div>';
	}
	function whereEdit(s, zs, zone) {
		var one = function (id, name, now) { return '<button type="button" class="zrp-chip" data-zone="' + (+id) + '" aria-pressed="' + (now ? 'true' : 'false') + '">' + esc(name) + '</button>'; };
		return '<span class="zrp-where-edit"><label class="zrp-sr" for="zrp-where">Where</label><input id="zrp-where" type="text" maxlength="80" placeholder="' + esc('a ' + zipWord() + (zs.length ? ', a place or a zone' : ' or a place')) + '" value="' + esc(zone ? '' : s.where.text) + '">' + chip('where-go', 'Go') + '</span>' +
			(zs.length ? '<span class="zrp-chips" role="group" aria-label="Your focus zones">' + zs.map(function (z) { return one(z.id, z.name, zone && +s.where.zone === +z.id); }).join('') + one(0, 'All focus zones', !s.where.text) + '</span>' : '');
	}
	function results() {
		var w = waits().map(function (j) { return T.waiting[j]; }), notes = unique(T.found.concat(T.notes));
		return '<div class="zrp-card zrp-tr"><div class="zrp-tr-head"><h2>Park the trailer</h2><button type="button" class="zrp-link" id="zrp-tr-back">Start over</button></div>' + chips() +
			(T.status ? '<p class="zrp-help" role="status"><span class="zdz-loading-spinner" aria-hidden="true"></span> ' + esc(T.status) + '</p>' : '') +
			(T.err ? '<p class="zrp-err" role="alert">' + esc(T.err) + '</p>' : '') +
			(w.length ? '<p class="zrp-sr" role="status">Reading the rules of ' + esc(w.join(', ')) + '. The spots there unlock when it is done.</p>' : '') +
			(T.wx ? '<p class="zrp-help" role="status">' + esc(T.wx) + '</p>' : '') +
			'<div class="zrp-tmap" id="zrp-tmap" role="region" aria-label="The spots on a map"></div>' +
			T.spots.map(card).join('') +
			(!T.busy && !T.status && !T.spots.length && !T.err ? '<p class="zrp-help">No spots found.</p>' : '') +
			rulesLine() +
			(notes.length ? '<ul class="zrp-tr-notes">' + notes.map(function (n) { return '<li>' + esc(n) + '</li>'; }).join('') + '</ul>' : '') + '</div>';
	}
	/* What each place's rules were read to say, the section a link to the official page, who read it and when. Not legal advice, and it says so. */
	function rulesLine() {
		var say = { allowed: 'lets a trailer stand', no_ban_found: 'no ban found', not_allowed: 'no trailer on its streets', unclear: 'not clear' };
		var js = Object.keys(T.rules).sort(function (a, b) { return String(T.rules[a].name).localeCompare(String(T.rules[b].name)); });
		if (!js.length) { return ''; }
		return '<div class="zrp-rules"><p><strong>What each place\'s own rules were read to say</strong></p><ul>' + js.map(function (j) {
			var r = T.rules[j], url = link(r.url), w = r.wait ? 'being read…' : (say[r.street] || (r.status === 'failed' ? 'could not be read' : 'not read yet'));
			var sec = url && !r.wait ? '<a href="' + esc(url) + '" target="_blank" rel="noopener noreferrer">' + esc(r.section || 'the page') + '</a>' : (r.wait ? '' : esc(r.section || ''));
			return '<li class="' + (r.bookable ? 'is-ok' : 'is-warn') + '"><strong>' + esc(r.name) + '</strong> · ' + dots([esc(w), sec, esc(r.wait ? '' : [r.by, r.on].filter(Boolean).join(', '))]) + '</li>';
		}).join('') + '</ul><p class="zrp-help">This is not legal advice. Open the section, and look at the signs on the street, before you leave the trailer.</p></div>';
	}

	function card(c, i) {
		var rule = c.rule || {}, reasons = c.reasons || [], lead = reasons[0] || {}, why = T.open[c.id] === undefined ? i === 0 : T.open[c.id];
		var roads = reasons.filter(function (r) { return r.k === 'entrance'; })[0] || {};   // whose map the distances come from
		var src = function (s) { return s ? ' <small class="zrp-from">' + esc(s) + '</small>' : ''; };
		return '<article class="zrp-spot' + (c.state === 'ready' ? '' : ' is-grey') + '" data-spot="' + esc(c.id) + '">' +
			'<header class="zrp-spot-head"><span class="zrp-pin zdz-pair" aria-hidden="true">' + (i + 1) + '</span><h3>' + esc(c.street) + ' <small>' + esc(dots([c.at, c.side])) + '</small></h3><span class="zrp-tscore" role="img" aria-label="Score ' + (+c.score) + ' of 100">' + (+c.score) + '</span></header>' +
			(c.zone ? '<p class="zrp-zon">' + esc(dots([zoneLabel(c.zone.name), promotes(c)])) + '</p>' : '') +
			'<p class="zrp-lead">' + esc(lead.text) + '</p>' +
			'<p class="zrp-rule' + (rule.bookable ? '' : ' is-warn') + '">' + ruleLine(rule) + '</p>' +
			(T.bk.done[c.id] ? booked(c, T.bk.done[c.id]) : offer(c)) +
			(c.off ? '<p class="zrp-help zrp-off">' + esc(c.off) + '</p>' : '') +
			'<details class="zrp-why" data-why="' + esc(c.id) + '"' + (why ? ' open' : '') + '><summary>Why it is worth it</summary><ul>' +
			reasons.slice(1).map(function (r) { return '<li>' + esc(r.text) + src(r.src) + '</li>'; }).join('') +
			(c.clear ? '<li>About ' + esc(c.clear) + ' clear of each cross street (its width is an estimate).' + src(roads.src) + '</li>' : '') + '</ul></details>' +
			'<footer class="zrp-row"><a class="zrp-btn zrp-btn-quiet" href="' + esc(link(c.street_view)) + '" target="_blank" rel="noopener noreferrer">See the street ›</a>' +
			'<button type="button" class="zrp-btn zrp-btn-quiet" data-not="' + esc(c.id) + '">Not this one</button>' +
			(!rule.wait && !rule.bookable && rule.jur && cfg().rules && T.rules[rule.jur] ? '<button type="button" class="zrp-btn zrp-btn-quiet" data-reread="' + esc(rule.jur) + '">Read its rules again</button>' : '') + '</footer></article>';
	}
	/* "promotes" only when the card does; when this search says another sign, the zone "asks for" its own */
	function promotes(c) {
		var p = c.zone.promote; if (!p) { return ''; }
		return (c.sign && c.sign.toLowerCase() !== p.toLowerCase() ? 'asks for ' : 'promotes ') + p;
	}
	/* The rule in the site's own words, its section the link to the page it is on */
	function ruleLine(rule) {
		var url = link(rule.url), line = esc(rule.line || ''), sec = esc(rule.section || ''), at = sec ? line.lastIndexOf(sec) : -1;
		if (!url || rule.wait) { return line; }
		var a = '<a href="' + esc(url) + '" target="_blank" rel="noopener noreferrer">';
		return at === -1 ? line + ' ' + a + 'Read it</a>' : line.slice(0, at) + a + sec + '</a>' + line.slice(at + sec.length);
	}

	/* ------------------------------------------------------------ booking, where the site books trailers */
	function may(c) { return T.bk.on && !!T.bk.book && c.state === 'ready'; }
	/* The day, as a button where one tap books it, else in words; and under it when the trailer is back and who tows */
	function offer(c) {
		var can = may(c), err = T.bk.err[c.id];
		return (can ? '<button type="button" class="zrp-btn zrp-btn-primary zrp-doit" data-doit="' + esc(c.id) + '"' + (T.bk.busy ? ' disabled' : '') + '>' + esc(T.bk.busy === c.id ? 'Booking…' : c.button) + '</button>' : '<p class="zrp-when">' + esc(c.when || c.button) + '</p>' + (c.state === 'ready' && !T.bk.on ? '<p class="zrp-help">Log the trailer once it is parked there.</p>' : '')) +
			(c.under || can ? '<p class="zrp-under">' + esc(dots([can ? tows() : '', c.under])) + (can ? ' · <button type="button" class="zrp-link" data-change="' + esc(c.id) + '" aria-expanded="' + (T.bk.open[c.id] ? 'true' : 'false') + '">Change</button>' : '') + '</p>' : '') +
			(can && T.bk.open[c.id] ? change() : '') +
			(err ? '<div class="zrp-row zrp-book-err" role="alert"><span>' + esc(err.text) + '</span>' + (err.alt ? '<button type="button" class="zrp-btn zrp-btn-primary" data-doalt="' + esc(c.id) + '">Do it with ' + esc(err.alt.name) + '</button>' : '') + '</div>' : '');
	}
	function people() { return (T.bk.book && T.bk.book.people) || []; }
	function tows() {
		var p = people().filter(function (x) { return x.id === T.bk.who && !x.me; })[0];
		return p ? (p.who || p.name) + ' tows' : 'You tow';
	}
	function change() {
		var tr = T.bk.book.trailers || [], who = people(), one = function (key, name) { return '<button type="button" class="zrp-chip" data-tr="' + esc(key) + '" aria-pressed="' + (key === T.bk.trailer ? 'true' : 'false') + '">' + esc(name) + '</button>'; };
		return '<div class="zrp-book-change">' +
			(tr.length > 1 ? '<div class="zrp-chips" role="group" aria-label="Which trailer">' + tr.map(function (t) { return one(t.key, t.name); }).join('') + one('', 'Whichever is free') + '</div>' : '') +
			(who.length ? '<label class="zrp-book-who">Who tows <select data-who="1">' + who.map(function (p) { return '<option value="' + (+p.id) + '"' + ((T.bk.who ? T.bk.who === p.id : p.me) ? ' selected' : '') + '>' + esc(p.me ? 'Me (' + p.who + ')' : p.name || p.who) + '</option>'; }).join('') + '</select></label>' : '') +
			(tr.length > 1 || who.length ? '' : '<p class="zrp-help">Nothing to change: there is one trailer you may take.</p>') + '</div>';
	}
	function booked(c, it) {
		var b = it.booked || {}, undo = it.can && it.can.undo && Date.now() < it.undo_until;
		return '<div class="zrp-booked" role="status"><strong>Booked</strong> · ' + esc(dots([it.title, it.placed, it.due ? 'back ' + it.due : '', b['for'] && b.by && b['for'] !== b.by ? b['for'] + ' tows' : ''])) +
			'<div class="zrp-row">' + (undo ? '<button type="button" class="zrp-btn zrp-btn-quiet" data-undo="' + esc(c.id) + '">Undo</button>' : '') +
			'<button type="button" class="zrp-btn zrp-btn-quiet" data-seen="1">See it with your bookings</button></div></div>';
	}
	function key() {
		var a = '';
		try { var b = new Uint8Array(12); window.crypto.getRandomValues(b); for (var i = 0; i < b.length; i++) { a += ('0' + b[i].toString(16)).slice(-2); } } catch (e) { a = String(Date.now()) + String(Math.random()).slice(2, 12); }
		return a.replace(/[^A-Za-z0-9]/g, '').slice(0, 32);
	}
	/* One tap books the spot. The key stays the card's own until the site gives a clear answer, so a tap again after a lost
	   answer is the same booking and never a second one. */
	function doIt(id) {
		var bk = T.bk; if (bk.busy || !T.ask) { return; }
		bk.keys[id] = bk.keys[id] || key();
		var body = { ask: T.ask, card: id, client: bk.keys[id] };
		if (bk.trailer) { body.trailer = bk.trailer; }
		if (bk.who) { body['for'] = bk.who; }
		bk.busy = id; delete bk.err[id]; redraw();
		X.api('trailer/book', { method: 'POST', body: body }).then(function (r) {
			bk.busy = ''; delete bk.keys[id];
			if (r && r.item) {
				r.item.undo_until = Date.now() + UNDO_MS; bk.done[id] = r.item;
				window.setTimeout(redraw, UNDO_MS + 100);
				if (r.line) { X.toast(r.line); }
				logsAgain();
			}
			redraw();
		}, function (e) {
			bk.busy = '';
			if (e && e.status >= 400 && e.status < 500) { delete bk.keys[id]; }   // a clear refusal; a line that broke may still have saved it
			bk.err[id] = { text: words(e, 'The spot could not be booked just now.'), alt: (e && e.data && e.data.alt) || null };
			redraw();
		});
	}
	function undo(id) {
		var bk = T.bk, it = bk.done[id]; if (!it) { return; }
		X.api('mkt/' + (+it.id) + '/undo', { method: 'POST', body: {} }).then(function () { delete bk.done[id]; X.toast('Booking taken back.'); logsAgain(); redraw(); }, function (e) { X.toast(words(e, 'It could not be undone just now.')); });
	}
	function logsAgain() { if (window.ZRP_Marketing && window.ZRP_Marketing.refresh) { window.ZRP_Marketing.refresh(); } }

	/* ------------------------------------------------------------ what a press does */
	var STAYS = [{ hours: 24, weekend: 0 }, { hours: 48, weekend: 0 }, { hours: 72, weekend: 0 }, { weekend: 1 }];
	function pressed(k, m) {
		var s = T.set, near, at;
		if (!s || T.busy) { return; }
		if (k === 'near-schools' || k === 'near-entrances') {
			near = s.near.slice(); at = near.indexOf(k.slice(5));
			if (at === -1) { near.push(k.slice(5)); } else { near.splice(at, 1); }
			park({ near: near });
		} else if (k === 'stay') {
			at = s.stay.weekend ? 3 : (s.stay.hours <= 24 ? 0 : (s.stay.hours <= 48 ? 1 : 2));
			park(STAYS[(at + 1) % STAYS.length]);
		} else if (k === 'where') {
			T.where = true; redraw(); at = m.querySelector('#zrp-where'); if (at) { at.focus(); }
		} else if (k === 'where-go') {
			at = m.querySelector('#zrp-where'); park({ where: at ? at.value : '' });
		} else if (k === 'sign' && T.signs.length > 1) {
			park({ sign: T.signs[(T.signs.indexOf(s.sign) + 1) % T.signs.length] });
		}
	}
	function wireResults(m) {
		var spot = function (id) { return T.spots.map(function (c) { return c.id; }).indexOf(id); };
		on(m, '#zrp-tr-back', function () { T.run++; T.busy = false; T.err = ''; T.status = ''; stopAgain(); toFront(); });   // a search still running is given up
		on(m, '[data-chip]', function (el) { pressed(el.getAttribute('data-chip'), m); });
		on(m, '[data-zone]', function (el) { var id = +el.getAttribute('data-zone'); park({ where: id ? 'zone:' + id : '' }); });
		on(m, '#zrp-where', function (el, e) { if (e.key === 'Enter') { e.preventDefault(); park({ where: el.value }); } }, 'keydown');
		on(m, '[data-not]', function (el) {
			var at = spot(el.getAttribute('data-not')); if (at === -1) { return; }
			if (!T.spares.length) { X.toast('No more spots here that keep apart from the others.'); return; }
			T.spots.splice(at, 1, T.spares.shift()); redraw();
		});
		on(m, '[data-doit]', function (el) { doIt(el.getAttribute('data-doit')); });
		on(m, '[data-doalt]', function (el) { var id = el.getAttribute('data-doalt'), e = T.bk.err[id]; if (e && e.alt) { T.bk.trailer = e.alt.key; doIt(id); } });
		on(m, '[data-change]', function (el) { var id = el.getAttribute('data-change'); T.bk.open[id] = !T.bk.open[id]; redraw(); });
		on(m, '[data-tr]', function (el) { T.bk.trailer = el.getAttribute('data-tr'); redraw(); });
		on(m, '[data-who]', function (el) { var v = parseInt(el.value, 10) || 0; T.bk.who = people().some(function (p) { return p.me && p.id === v; }) ? 0 : v; redraw(); }, 'change');
		on(m, '[data-undo]', function (el) { undo(el.getAttribute('data-undo')); });
		on(m, '[data-seen]', toFront);
		on(m, '[data-reread]', function (el) {
			el.disabled = true;
			X.api('trailer/rules/read', { method: 'POST', body: { jur: el.getAttribute('data-reread') } }).then(function (r) {
				var rule = r && r.rule; if (!rule) { return; }
				X.toast('Reading the rules of ' + rule.name + ' again…');
				var rules = {}; rules[rule.jur] = rule; took({ rules: rules });
				if (rule.wait) { pick(); }
			}, function (e) { el.disabled = false; X.toast(words(e, 'It could not be asked for just now.')); });
		});
	}
	function drawMap(m) {
		var el = m.querySelector('#zrp-tmap'), L = window.L;
		if (!L || !T.spots.length) { el.style.display = 'none'; return; }
		try {
			T.map = L.map(el, { zoomControl: true, attributionControl: true });
			L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap contributors' }).addTo(T.map);
			var at = T.spots.map(function (c, i) {
				L.marker([c.lat, c.lng], { icon: L.divIcon({ className: 'zrp-tpin' + (c.state === 'ready' ? '' : ' is-grey'), html: '<span class="zdz-pair">' + (i + 1) + '</span>', iconSize: [30, 30], iconAnchor: [15, 15] }), title: (i + 1) + '. ' + c.title, keyboard: true }).addTo(T.map)
					.on('click', function () { var a = m.querySelector('[data-spot="' + c.id + '"]'); if (a && a.scrollIntoView) { a.scrollIntoView({ behavior: 'smooth', block: 'start' }); } });
				return [c.lat, c.lng];
			});
			if (at.length === 1) { T.map.setView(at[0], 16); } else { T.map.fitBounds(at, { padding: [28, 28], maxZoom: 16 }); }
			if (window.ZRP_Zones && T.zones.length) { window.ZRP_Zones.paint(T.map, T.zones); }
		} catch (e) { el.style.display = 'none'; }
	}

	window.ZRP_Trailer = {
		/* app.js draws the Start tab with this */
		render: function (m, x) {
			X = x; draw(m);
			if (T.view !== 'results') { return; }   // back on the spots: what was left waiting goes on
			if (waits().length && T.poll === null) { startPoll(); }
			if (T.wx && T.again === null) { askAgain(); }
		},
		/* another tab was opened */
		leave: function () { stopPoll(); stopAgain(); dropMap(); if (window.ZRP_SignFind && window.ZRP_SignFind.leave) { window.ZRP_SignFind.leave(); } if (window.ZRP_Zones && window.ZRP_Zones.leave) { window.ZRP_Zones.leave(); } if (T.view === 'zones') { T.view = 'front'; } },
		/* a zone's own map, or yard signs in it, opened from another app */
		zone: function (id) { stopPoll(); T.view = 'zones'; T.zone = +id || 0; var m = main(); if (m && X.isFront()) { draw(m); } },
		signs: function (extra) { if (X) { placeSigns(extra); } },
		/* a sentence handed on by another screen shows in the box too */
		park: function (extra, given) { if (extra && typeof extra.text === 'string' && extra.text) { T.text = extra.text; } park(extra, given); },
		/* back to the front, where the logs are */
		toFront: function () { stopPoll(); if (window.ZRP_SignFind && window.ZRP_SignFind.leave) { window.ZRP_SignFind.leave(); } T.view = 'front'; },
		_state: function () { return T; }
	};
})();
