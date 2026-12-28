/* Route Planner: zones, areas circled on a map that the searches then use.
 *
 *   THE MAP    every zone this person's searches use, with its name on it: Focus here in green, Keep out in red; the team's
 *              drawn solid, a person's own dashed. The dots are the trailers and the yard signs out now that they may see.
 *   DRAW       one tap on Draw a zone, then circle the area with one finger. The map holds still meanwhile; lifting finishes.
 *   THE SHEET  under the map: the name (the site suggests one, from the road at its middle), Focus here or Keep out, for a
 *              focus zone what to promote there and a sign goal, and Team zone for whoever may. Most zones are two taps:
 *              circle, Save.
 *   EACH ZONE  what it says and what stands in it now; Park the trailer here; Log yard signs; Show it; Edit (rename, change,
 *              redraw, remove). Undo is above the map for 10 seconds, then in the list for as long as the site keeps what
 *              was removed.
 *
 * The site decides everything: it simplifies, checks and names a shape, and says what each zone does. Nothing is kept in the
 * browser.
 *
 * trailer.js draws this in the Start tab: ZRP_Zones.render( element, { api, esc, toast, root, cfg() }, { focus, back(),
 * park( where ), logSigns(), says( words ), changed() } ). Where the Start tab is app.js's own, front() draws the line that
 * opens it and open() asks for one zone. paint() puts zones on another map. */
(function () {
	'use strict';
	var UNDO_MS = 10000, STEP_M = 3, MIN_POINTS = 6, MIN_M = 200, WORLD = [20, 0], WHOLE = 'Keep your finger down and circle the whole area.';
	/* sel: the zone picked out on the map and in the list. sheet: the zone being made or changed. draft: the shape drawn for it,
	   mpp: the map's metres a pixel when it was drawn; ok: the site has checked it, and kept is the shape it will save; prev: the
	   drawing that Draw again replaces; check: the last question asked about a shape, so an older answer changes nothing.
	   stroke, line, finger: the drawing under way. undo: the removal the line above the map takes back. */
	var Z = { zones: [], mayTeam: false, promotes: [], limits: {}, view: null, pins: [], removed: [], loaded: false, loading: false, err: '', sel: 0,
		sheet: null, saving: false, removing: false, draft: null, mpp: 0, ok: false, kept: null, prev: null, check: 0,
		map: null, dots: null, shapes: null, drafts: null, fitted: false, drawing: false, stroke: null, line: null, finger: null,
		undo: null, undoing: {}, undoT: null, goneT: null };
	/* Where the Start tab is app.js's own: whether the map is open there, and on which zone; cfg is that page's list of zones */
	var F = { open: false, focus: 0, cfg: null };
	var X = null, host = null, O = {};

	function esc(s) { return X.esc(s); }
	function cfg() { return (X && X.cfg && X.cfg()) || {}; }
	function q(sel) { return host ? host.querySelector(sel) : null; }
	function on(root, sel, fn, type) { Array.prototype.slice.call(root.querySelectorAll(sel)).forEach(function (el) { el.addEventListener(type || 'click', function () { fn(el); }); }); }
	function byId(id) { return Z.zones.filter(function (z) { return z.id === id; })[0] || null; }
	function kindWords(k) { return k === 'keepout' ? 'Keep out' : 'Focus here'; }
	function words(e, fallback) { return (e && e.message) || fallback; }
	function show(el, where) { if (el && el.scrollIntoView) { el.scrollIntoView({ block: where || 'center' }); } }
	/* The colours are names in zones.css, read off the map they are drawn on */
	function colour(el, name) {
		var v = '';
		try { v = window.getComputedStyle(el).getPropertyValue('--zrp-zone-' + name).trim(); } catch (e) { v = ''; }
		return v || 'currentColor';
	}
	/* Drawing a part again keeps the focus where it was, and the place in a name being typed */
	function fill(box, html) {
		var a = document.activeElement, was = '', from = null, to = null, el;
		if (a && a.getAttribute && box.contains(a)) {
			was = a.id ? '#' + a.id : ['data-zkind', 'data-zgoal', 'data-zpark', 'data-zlog', 'data-zshow', 'data-zedit'].map(function (k) { var v = a.getAttribute(k); return v === null ? '' : '[' + k + '="' + v + '"]'; }).filter(Boolean)[0] || '';
			try { from = a.selectionStart; to = a.selectionEnd; } catch (e) { from = null; }
		}
		box.innerHTML = html;
		el = was ? box.querySelector(was) : null;
		if (!el || !el.focus) { return; }
		try { el.focus({ preventScroll: true }); } catch (e) { el.focus(); }
		if (typeof from === 'number' && el.setSelectionRange) { try { el.setSelectionRange(from, to); } catch (e) {} }
	}

	/* ------------------------------------------------------------ the site */
	function load(then) {
		if (Z.loading) { return; }
		Z.loading = true; Z.err = ''; paintList();
		X.api('zones').then(function (r) {
			r = r || {};
			Z.loading = false; Z.loaded = true;
			Z.zones = r.zones || []; Z.mayTeam = !!r.may_team; Z.promotes = r.promotes || []; Z.limits = r.limits || {}; Z.view = r.view || null; Z.pins = r.pins || [];
			Z.removed = (r.removed || []).map(function (x) { return { id: x.id, name: x.name, until: Date.now() + 1000 * (+x.left_s || 0) }; });
			changed(r);
			paintZones(); paintList();
			if (then) { then(); }
		}, function (e) { Z.loading = false; Z.err = words(e, 'The zones could not be read just now.'); paintList(); });
	}
	/* The front's line and the place chips read the zones the page started with, and the big buttons may name one that is gone or
	   renamed since: both are kept in step with what the site says now */
	function changed(r) {
		var c = cfg(), list = Z.zones.map(function (z) { return { id: z.id, name: z.name, kind: z.kind, team: z.team, goal: z.goal }; });
		if (c.zones) { c.zones.list = list; }
		if (F.cfg) { F.cfg.list = list; }
		if (r && typeof r.says === 'string' && r.says) { c.says = r.says; if (O.says) { O.says(r.says); } }
		if (r && typeof r.yard === 'string' && r.yard && c.yard) { c.yard.says = r.yard; if (window.ZRP_SignFind && window.ZRP_SignFind.now) { window.ZRP_SignFind.now(r.yard); } }
		if (O.changed) { O.changed(); }
	}

	/* ------------------------------------------------------------ the frame and the map */
	function frame() {
		var L = window.L;
		host.innerHTML = '<div class="zrp-card zrp-zones"><div class="zrp-zhead"><h2>Zones</h2><button type="button" class="zrp-link" id="zrp-z-back">Back</button></div>' +
			'<p class="zrp-help">Circle an area on the map and say what it is. <strong>Focus here</strong>: searches look there first. <strong>Keep out</strong>: nothing there is ever offered.</p>' +
			'<div id="zrp-z-bar"></div>' +
			(L ? '<div class="zrp-zmap" id="zrp-zmap" role="region" aria-label="The zones on a map"></div>' : '<p class="zrp-err">The map comes with Doorhangers, which is not on this site. The zones below still work.</p>') +
			'<div id="zrp-z-sheet"></div><div id="zrp-z-list"></div></div>';
		on(host, '#zrp-z-back', function () { var back = O.back; leave(); if (back) { back(); } });
		if (L) { makeMap(L, q('#zrp-zmap')); }
		paintBar(); paintSheet(); paintList();
	}
	function makeMap(L, el) {
		var c = ((window.ZRP_CONFIG || {}).mapCenter || {}).point;
		try {
			Z.map = L.map(el, { zoomControl: true, attributionControl: true });
			L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap contributors' }).addTo(Z.map);
			Z.dots = L.layerGroup().addTo(Z.map); Z.shapes = L.layerGroup().addTo(Z.map); Z.drafts = L.layerGroup().addTo(Z.map);
			if (c && c.length === 2 && isFinite(+c[0]) && isFinite(+c[1])) { Z.map.setView([+c[0], +c[1]], 11); } else { Z.map.setView(WORLD, 2); }
			wireDraw(L, Z.map, Z.map.getContainer());
		} catch (e) { Z.map = null; el.style.display = 'none'; }
	}
	function fit() {
		var z = Z.sel ? byId(Z.sel) : null, b = z ? z.box : Z.view;
		if (Z.map && b) { Z.map.fitBounds([[b.ymin, b.xmin], [b.ymax, b.xmax]], { padding: [24, 24], maxZoom: 16 }); }
	}
	/* A zone on a map: the team's solid, a person's own dashed. Inside is counted as the site counts it, a crossed line and all. */
	function shape(el, z, weight, focus, out) {
		var c = colour(el, z.kind === 'keepout' ? 'keepout' : 'focus');
		return { color: c, fillColor: c, weight: weight, fillOpacity: z.kind === 'keepout' ? out : focus, dashArray: z.team ? null : '8 6', fillRule: 'nonzero' };
	}
	function paintZones() {
		var L = window.L, box; if (!Z.map) { return; }
		box = Z.map.getContainer(); Z.shapes.clearLayers(); Z.dots.clearLayers();
		Z.pins.forEach(function (p) {
			L.circleMarker(p.p, { radius: p.k === 'trailer' ? 7 : 5, color: colour(box, 'dot-edge'), weight: 2, fillColor: colour(box, p.k === 'trailer' ? 'trailer' : 'sign'), fillOpacity: 1, interactive: false }).addTo(Z.dots);
		});
		Z.zones.forEach(function (z) {
			var poly = L.polygon(z.poly, shape(box, z, Z.sel === z.id ? 5 : 3, 0.1, 0.18));
			poly.bindTooltip(esc(z.name) + ' · ' + kindWords(z.kind), { permanent: true, direction: 'center', className: 'zrp-ztip zrp-ztip-' + z.kind });
			poly.on('click', function () { if (!Z.drawing) { select(z.id, true); } });
			poly.addTo(Z.shapes);
		});
		if (!Z.fitted) { Z.fitted = true; fit(); }
	}

	/* ------------------------------------------------------------ drawing */
	function setDrawing(yes) {
		var m = Z.map, box; if (!m) { return; }
		Z.drawing = yes; box = m.getContainer();
		['dragging', 'touchZoom', 'doubleClickZoom', 'scrollWheelZoom', 'boxZoom'].forEach(function (k) { if (m[k]) { m[k][yes ? 'disable' : 'enable'](); } });
		box.classList[yes ? 'add' : 'remove']('zrp-drawing'); box.style.touchAction = yes ? 'none' : '';
		paintBar();
	}
	function wireDraw(L, m, box) {
		var at = function (ev) { var r = box.getBoundingClientRect(), p = m.containerPointToLatLng([ev.clientX - r.left, ev.clientY - r.top]); return [p.lat, p.lng]; };
		var mine = function (ev) { return !!Z.stroke && ev.pointerId === Z.finger; };   // the finger that draws: another one's moves and lift are not its own
		var over = function () { var pts = Z.stroke; Z.stroke = null; Z.finger = null; if (Z.line) { Z.line.remove(); Z.line = null; } return pts; };
		box.addEventListener('pointerdown', function (ev) {
			if (!Z.drawing || ev.button > 0 || Z.stroke) { return; }
			ev.preventDefault(); try { box.setPointerCapture(ev.pointerId); } catch (e) {}
			Z.finger = ev.pointerId; Z.stroke = [at(ev)];
			Z.line = L.polyline(Z.stroke, { color: colour(box, 'draft'), weight: 6, opacity: 0.9, lineCap: 'round', lineJoin: 'round' }).addTo(m);
		});
		box.addEventListener('pointermove', function (ev) {
			var p; if (!mine(ev)) { return; }
			ev.preventDefault(); p = at(ev);
			if (m.distance(Z.stroke[Z.stroke.length - 1], p) < STEP_M) { return; }
			Z.stroke.push(p); Z.line.setLatLngs(Z.stroke);
		});
		box.addEventListener('pointerup', function (ev) {
			var pts, len = 0, i; if (!mine(ev)) { return; }
			pts = over();
			for (i = 1; i < pts.length; i++) { len += m.distance(pts[i - 1], pts[i]); }
			if (pts.length < MIN_POINTS || len < MIN_M) { X.toast(WHOLE); return; }
			setDrawing(false);
			drafted(pts, metresAPixel(m));
		});
		/* The browser took the finger over (a call, a swipe from the edge): half a circle is no zone */
		box.addEventListener('pointercancel', function (ev) { if (mine(ev)) { over(); X.toast(WHOLE); } });
	}
	/* The site joins up a circle not quite closed by a finger's width on the screen it was drawn on, so it is told the scale */
	function metresAPixel(m) {
		try { var c = m.getSize(); return Math.round(m.distance(m.containerPointToLatLng([c.x / 2, c.y / 2]), m.containerPointToLatLng([c.x / 2 + 100, c.y / 2]))) / 100; } catch (e) { return 0; }
	}
	function drawDraft(poly) {
		var c; if (!Z.map) { return; }
		c = colour(Z.map.getContainer(), 'draft'); Z.drafts.clearLayers();
		window.L.polygon(poly, { color: c, fillColor: c, weight: 4, fillOpacity: 0.15, fillRule: 'nonzero' }).addTo(Z.drafts);
	}
	function noDraft() { Z.draft = null; Z.ok = false; Z.kept = null; Z.prev = null; Z.check++; if (Z.drafts) { Z.drafts.clearLayers(); } }
	/* A shape just drawn: the sheet opens for it, a new zone's or the one of the zone being drawn again. The shape is asked about
	   first, on its own, which is quick; Save waits for that answer, so it never keeps a shape the map did not show. Then, for a
	   new zone, a name to start from, never over one that was typed. */
	function drafted(pts, mpp) {
		noDraft();
		Z.draft = pts; Z.mpp = +mpp || 0;
		drawDraft(pts);
		if (!Z.sheet) { Z.sheet = { id: 0, name: '', named: false, kind: 'focus', promote: '', goal: 0, note: '', team: Z.mayTeam, err: '', retry: false }; }
		ask();
		paintBar();
	}
	function ask() {
		var s = Z.sheet;
		Z.check++; s.err = ''; s.retry = false; paintSheet();
		askShape(s, Z.draft, Z.check);
		if (!s.id && !s.named && !s.name) { askName(s, Z.draft, Z.check); }
	}
	function askShape(s, pts, n) {
		X.api('zones/name', { method: 'POST', body: { poly: pts, mpp: Z.mpp, shape_only: 1 } }).then(function (r) {
			if (n !== Z.check || Z.sheet !== s || !r || !r.poly || r.poly.length < 3) { return; }
			Z.kept = r.poly; Z.ok = true;
			drawDraft(r.poly); paintSheet();
		}, function (e) {
			if (n !== Z.check || Z.sheet !== s) { return; }
			s.retry = !!(e && (e.net || e.bare));   // lost on the way: the same drawing may be asked about again
			s.err = e && e.net ? 'No connection: the shape was not checked.' : (s.retry ? 'The site did not answer: the shape was not checked.' : words(e, 'The shape could not be checked just now. Draw it again.'));
			paintSheet();
		});
	}
	function askName(s, pts, n) {
		X.api('zones/name', { method: 'POST', body: { poly: pts, mpp: Z.mpp } }).then(function (r) {
			var el; if (n !== Z.check || Z.sheet !== s || s.named || !r || !r.name) { return; }
			s.name = r.name; el = q('#zrp-z-name'); if (el && !el.value) { el.value = r.name; }
		}, function () { /* no name to start from: the site names it as it is saved */ });
	}
	function startDraw() {
		if (!Z.map) { return; }
		Z.sel = 0; paintZones();
		setDrawing(true);
		show(q('#zrp-zmap'));
	}
	/* Cancel while drawing again: the drawing it was to replace comes back, with its name */
	function stopDraw() {
		var p = Z.prev, s = Z.sheet;
		setDrawing(false); Z.prev = null;
		if (p && s && !Z.draft) {
			if (!s.named) { s.name = p.name; }
			Z.draft = p.pts; Z.mpp = p.mpp; Z.ok = p.ok; Z.kept = p.kept;
			drawDraft(p.kept || p.pts);
			if (!p.ok) { ask(); } else if (!s.id && !s.named && !s.name) { askName(s, p.pts, Z.check); }   // an answer still on its way was given up: asked again
		} else if (!Z.draft && s && !s.id) { Z.sheet = null; }
		paintSheet(); paintBar();
	}

	/* ------------------------------------------------------------ the line above the map */
	function paintBar() {
		var b = q('#zrp-z-bar'), h = ''; if (!b) { return; }
		if (Z.undo && Date.now() < Z.undo.until) { h += '<div class="zrp-row zrp-zundo" role="status"><span>' + esc(Z.undo.line) + '</span><button type="button" class="zrp-btn zrp-btn-quiet" id="zrp-z-undo">Undo</button></div>'; }
		if (Z.map && Z.drawing) { h += '<div class="zrp-row zrp-zdraw" role="status"><span><strong>Circle the area with one finger.</strong> Lift to finish.</span><button type="button" class="zrp-btn zrp-btn-quiet" id="zrp-z-stop">Cancel</button></div>'; }
		else if (Z.map && !Z.sheet) { h += '<div class="zrp-row"><button type="button" class="zrp-btn zrp-btn-primary" id="zrp-z-draw">Draw a zone</button></div>'; }
		fill(b, h);
		on(b, '#zrp-z-draw', startDraw);
		on(b, '#zrp-z-stop', stopDraw);
		on(b, '#zrp-z-undo', function () { if (Z.undo) { undoIt(Z.undo.id); } });
	}

	/* ------------------------------------------------------------ the sheet */
	function button(id, label, more) { return '<button type="button" class="zrp-btn ' + (more === 'primary' ? 'zrp-btn-primary' : 'zrp-btn-quiet') + '" id="' + id + '"' + (more === 'off' ? ' disabled' : '') + '>' + esc(label) + '</button>'; }
	function paintSheet() {
		var box = q('#zrp-z-sheet'), s = Z.sheet, focus, waits, limits = Z.limits; if (!box) { return; }
		if (!s) { box.innerHTML = ''; return; }
		focus = s.kind !== 'keepout'; waits = !!Z.draft && !Z.ok;
		fill(box, '<div class="zrp-zsheet" role="group" aria-label="' + (s.id ? 'Change the zone' : 'The zone you drew') + '">' +
			'<label class="zrp-zfield">Name <input id="zrp-z-name" type="text" maxlength="' + (+limits.name || 60) + '" autocomplete="off" value="' + esc(s.name) + '"' + (s.id ? '' : ' placeholder="Naming it from the map…"') + '></label>' +
			'<div class="zrp-zkinds" role="group" aria-label="What it says">' + ['focus', 'keepout'].map(function (k) { return '<button type="button" class="zrp-btn zrp-btn-quiet" data-zkind="' + k + '" aria-pressed="' + (k === s.kind ? 'true' : 'false') + '">' + kindWords(k) + '</button>'; }).join('') + '</div>' +
			'<p class="zrp-help">' + (focus ? 'Searches look here first, and what they find here says so.' : 'Nothing inside is ever offered. A log made inside says so, and is still kept.') + '</p>' +
			(focus ? promoteHtml(s) + goalHtml(s) : '<label class="zrp-zfield">Why, if you like <input id="zrp-z-note" type="text" maxlength="' + (+limits.note || 140) + '" autocomplete="off" value="' + esc(s.note) + '" placeholder="The residents asked us not to"></label>' +
				'<p class="zrp-help">Say why, not who: no names or addresses. Everyone whose searches use the zone can read it.</p>') +
			(Z.mayTeam ? '<label class="zrp-zteam"><input type="checkbox" id="zrp-z-team"' + (s.team ? ' checked' : '') + '> Team zone: used in everyone\'s searches</label>' : '') +
			'<div class="zrp-row"><button type="button" class="zrp-btn zrp-btn-primary" id="zrp-z-save"' + (Z.saving || waits || (!s.id && !Z.draft) ? ' disabled' : '') + '>' + (Z.saving ? 'Saving…' : (waits && !s.err ? 'Checking the shape…' : 'Save')) + '</button>' +
			(waits && s.retry ? button('zrp-z-check', 'Check again') : '') + (waits && s.id && s.err ? button('zrp-z-old', 'Keep the old shape') : '') +
			(Z.map ? (s.id ? button('zrp-z-redraw', 'Redraw the shape') : button('zrp-z-again', 'Draw again')) : '') + (s.id ? button('zrp-z-remove', 'Remove', Z.removing ? 'off' : '') : '') + button('zrp-z-cancel', 'Cancel') + '</div>' +
			(s.err ? '<p class="zrp-err" role="alert">' + esc(s.err) + '</p>' : '') + '</div>');
		wireSheet(box, s);
	}
	/* What to promote there: only where the business has written what it promotes; one that left the list since stays the zone's own */
	function promoteHtml(s) {
		var gone = s.promote && Z.promotes.indexOf(s.promote) === -1;
		if (!Z.promotes.length && !gone) { return ''; }
		return '<label class="zrp-zfield">Promote here <select id="zrp-z-promote"><option value="">Whatever the search says</option>' + (gone ? '<option value="' + esc(s.promote) + '" selected>' + esc(s.promote) + ' (no longer listed)</option>' : '') +
			Z.promotes.map(function (p) { return '<option value="' + esc(p) + '"' + (p === s.promote ? ' selected' : '') + '>' + esc(p) + '</option>'; }).join('') + '</select></label>';
	}
	function goalHtml(s) {
		var n = +s.goal || 0;
		return '<div class="zrp-zgoal"><span id="zrp-z-goal-l">Sign goal</span><button type="button" class="zrp-btn zrp-btn-quiet" data-zgoal="-1" aria-label="One sign fewer">−</button>' +
			'<output id="zrp-z-goal" aria-labelledby="zrp-z-goal-l">' + n + '</output><button type="button" class="zrp-btn zrp-btn-quiet" data-zgoal="1" aria-label="One sign more">+</button>' +
			'<small>' + (n ? 'Keep ' + n + ' yard sign' + (n === 1 ? '' : 's') + ' out here. My next says when fewer are.' : 'None') + '</small></div>';
	}
	function wireSheet(box, s) {
		on(box, '#zrp-z-name', function (el) { s.name = el.value; s.named = true; }, 'input');
		on(box, '#zrp-z-note', function (el) { s.note = el.value; }, 'input');
		on(box, '#zrp-z-promote', function (el) { s.promote = el.value; }, 'change');
		on(box, '#zrp-z-team', function (el) { s.team = !!el.checked; }, 'change');
		on(box, '[data-zkind]', function (el) { s.kind = el.getAttribute('data-zkind'); paintSheet(); });
		on(box, '[data-zgoal]', function (el) { s.goal = Math.max(0, Math.min(+Z.limits.goal || 99, (+s.goal || 0) + (+el.getAttribute('data-zgoal')))); paintSheet(); });
		on(box, '#zrp-z-save', save);
		on(box, '#zrp-z-cancel', closeSheet);
		on(box, '#zrp-z-check', ask);
		on(box, '#zrp-z-old', function () { noDraft(); s.err = ''; s.retry = false; paintSheet(); paintBar(); });
		on(box, '#zrp-z-redraw', startDraw);
		on(box, '#zrp-z-remove', function () { remove(s.id); });
		/* What is being drawn again is kept until the new drawing is lifted, so Cancel gives it back; its name, unless typed, was the first drawing's */
		on(box, '#zrp-z-again', function () {
			var was = Z.draft ? { pts: Z.draft, mpp: Z.mpp, ok: Z.ok, kept: Z.kept, name: s.name } : null;
			noDraft(); Z.prev = was;
			if (!s.named) { s.name = ''; }
			startDraw(); paintSheet();
		});
	}
	function closeSheet() {
		var box = q('#zrp-z-sheet'), here = !!box && box.contains(document.activeElement), next;
		Z.sheet = null; noDraft(); if (Z.drawing) { setDrawing(false); }
		paintSheet(); paintBar();
		next = here ? q('#zrp-z-draw') : null;   // the button pressed is gone: a keyboard goes on from the next one
		if (next && next.focus) { try { next.focus({ preventScroll: true }); } catch (e) { next.focus(); } }
	}
	/* Said on the sheet, or in passing when the sheet is not there any more */
	function refused(s, text) { if (Z.sheet && Z.sheet === s) { s.err = text; paintSheet(); } else { X.toast(text); } }
	function save() {
		var s = Z.sheet, body, failed;
		if (!s || Z.saving || (Z.draft && !Z.ok) || (!s.id && !Z.draft)) { return; }
		failed = function (e) { Z.saving = false; refused(s, words(e, 'The zone could not be saved just now.')); };
		body = { name: s.name, kind: s.kind, note: s.kind === 'keepout' ? s.note : '' };
		if (s.kind !== 'keepout') { body.promote = s.promote; body.goal = +s.goal || 0; }
		if (Z.mayTeam) { body.team = s.team ? 1 : 0; }
		if (Z.draft) { body.poly = Z.draft; body.mpp = Z.mpp; }
		Z.saving = true; s.err = ''; paintSheet();
		X.api(s.id ? 'zones/' + s.id : 'zones', { method: 'POST', body: body }).then(function (r) {
			var z = r && r.zone, known; if (!z) { failed(null); return; }
			Z.saving = false; known = !!byId(z.id);
			Z.zones = known ? Z.zones.map(function (x) { return x.id === z.id ? z : x; }) : [z].concat(Z.zones);
			Z.sel = z.id; Z.fitted = true;
			if (Z.sheet === s) { closeSheet(); }
			paintZones(); paintList();
			if (r.line) { X.toast(r.line); }
			changed(r);
		}, failed);
	}
	function edit(id) {
		var z = byId(id); if (!z || !z.can_edit) { return; }
		if (Z.drawing) { setDrawing(false); }
		Z.sel = id; noDraft();
		Z.sheet = { id: z.id, name: z.name, named: true, kind: z.kind, promote: z.promote || '', goal: +z.goal || 0, note: z.note || '', team: !!z.team, err: '', retry: false };
		paintZones(); paintSheet(); paintBar(); fit();
		show(q('#zrp-z-sheet'), 'nearest');
	}

	/* ------------------------------------------------------------ removing, and Undo */
	function remove(id) {
		var z = byId(id), s = Z.sheet; if (!z || Z.removing) { return; }
		Z.removing = true; paintSheet();
		X.api('zones/' + id + '/delete', { method: 'POST', body: {} }).then(function (r) {
			r = r || {};
			Z.removing = false;
			Z.zones = Z.zones.filter(function (x) { return x.id !== id; });
			if (Z.sel === id) { Z.sel = 0; }
			Z.undo = { id: id, line: r.line || 'Removed.', until: Date.now() + UNDO_MS };
			Z.removed = [{ id: id, name: r.name || z.name, until: Date.now() + 1000 * (+r.undo_s || 0) }].concat(Z.removed.filter(function (x) { return x.id !== id; }));
			if (Z.sheet === s) { closeSheet(); } else { paintBar(); }
			paintZones(); paintList();
			if (Z.undoT) { clearTimeout(Z.undoT); }
			Z.undoT = setTimeout(function () { Z.undo = null; Z.undoT = null; paintBar(); }, UNDO_MS + 100);
			changed(r);
		}, function (e) { Z.removing = false; refused(s, words(e, 'The zone could not be removed just now.')); });
	}
	/* Undo, from the line above the map or from the list: for one zone, one request at a time */
	function undoIt(id) {
		var drop = function () { Z.removed = Z.removed.filter(function (x) { return x.id !== id; }); };
		if (Z.undoing[id]) { return; }
		Z.undoing[id] = true;
		if (Z.undo && Z.undo.id === id) { Z.undo = null; paintBar(); }
		X.api('zones/' + id + '/undo', { method: 'POST', body: {} }).then(function (r) {
			var z = r && r.zone;
			delete Z.undoing[id]; drop();
			// someone else's own zone, removed in Settings, goes back to them and never into this list
			if (z && (z.team || z.mine)) { Z.zones = [z].concat(Z.zones.filter(function (x) { return x.id !== z.id; })); Z.sel = z.id; paintZones(); }
			paintList();
			if (r && r.line) { X.toast(r.line); }
			changed(r);
		}, function (e) {
			var code = (e && e.code) || '';
			delete Z.undoing[id];
			if (code === 'late' || code === 'back' || code === 'not_found') { drop(); }
			paintList();
			if (code === 'back') { load(); }   // done by the site before, its answer lost on the way: shown now
			X.toast(e && e.net ? 'No connection: tap Undo again in a moment.' : words(e, 'It could not be undone just now.'));
		});
	}

	/* ------------------------------------------------------------ the list */
	function select(id, scroll) {
		var row; Z.sel = id; paintZones(); paintList();
		row = scroll ? q('[data-zone="' + id + '"]') : null;
		if (row && row.scrollIntoView) { row.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); }
	}
	/* What this person removed lately, each with Undo for as long as the site keeps it */
	function goneHtml() {
		var now = Date.now(), next;
		if (Z.goneT) { clearTimeout(Z.goneT); Z.goneT = null; }
		Z.removed = Z.removed.filter(function (x) { return x.until > now; });
		if (!Z.removed.length) { return ''; }
		next = Math.min.apply(null, Z.removed.map(function (x) { return x.until; }));
		Z.goneT = setTimeout(function () { Z.goneT = null; paintList(); }, Math.max(1000, next - now + 200));
		return '<div class="zrp-zgone"><p class="zrp-help">Removed in the last ' + Math.max(1, Math.round((+Z.limits.undo_s || 900) / 60)) + ' minutes:</p>' + Z.removed.map(function (x) {
			return '<div class="zrp-row zrp-zgone-row"><span>' + esc(x.name) + '</span><button type="button" class="zrp-btn zrp-btn-quiet" data-zundo="' + (+x.id) + '"' + (Z.undoing[x.id] ? ' disabled' : '') + '>Undo</button></div>';
		}).join('') + '</div>';
	}
	function rowHtml(z) {
		var goal = z.kind === 'focus' && +z.goal > 0, id = +z.id;
		var act = function (attr, label, first) { return '<button type="button" class="zrp-btn ' + (first ? 'zrp-btn-primary' : 'zrp-btn-quiet') + '" ' + attr + '="' + id + '">' + label + '</button>'; };
		return '<article class="zrp-zrow is-' + esc(z.kind) + (Z.sel === z.id ? ' is-sel' : '') + '" data-zone="' + id + '"><header><span class="zrp-zbadge">' + kindWords(z.kind) + '</span><h3>' + esc(z.name) + '</h3></header>' +
			'<p class="zrp-help' + (goal && +z.out < +z.goal ? ' zrp-zshort' : '') + '">' + esc(z.words) + '</p><div class="zrp-row">' +
			(z.kind === 'focus' && O.park && cfg().park ? act('data-zpark', 'Park the trailer here', true) : '') + (goal && O.logSigns ? act('data-zlog', 'Log yard signs') : '') +
			(Z.map ? act('data-zshow', 'Show it') : '') + (z.can_edit ? act('data-zedit', 'Edit') : '') + '</div></article>';
	}
	function paintList() {
		var box = q('#zrp-z-list'), id = function (el, k) { return +el.getAttribute(k); }; if (!box) { return; }
		if (Z.err) { fill(box, '<p class="zrp-err" role="alert">' + esc(Z.err) + '</p><div class="zrp-row">' + button('zrp-z-reload', 'Try again') + '</div>'); on(box, '#zrp-z-reload', function () { load(); }); return; }
		if (!Z.loaded) { box.innerHTML = '<p class="zrp-help" role="status"><span class="zdz-loading-spinner" aria-hidden="true"></span> Reading the zones…</p>'; return; }
		fill(box, (Z.zones.length ? Z.zones.map(rowHtml).join('') : '<p class="zrp-help">No zones yet. Draw one: an area you want to be seen in, or one to keep out of.</p>') + goneHtml());
		on(box, '[data-zpark]', function (el) { var park = O.park; leave(); park('zone:' + id(el, 'data-zpark')); });
		on(box, '[data-zlog]', function () { var log = O.logSigns; leave(); log(); });
		on(box, '[data-zshow]', function (el) { select(id(el, 'data-zshow')); fit(); show(q('#zrp-zmap')); });
		on(box, '[data-zedit]', function (el) { edit(id(el, 'data-zedit')); });
		on(box, '[data-zundo]', function (el) { el.disabled = true; undoIt(id(el, 'data-zundo')); });
	}

	/* ------------------------------------------------------------ coming and going */
	function leave() {
		var m = Z.map;
		if (Z.undoT) { clearTimeout(Z.undoT); Z.undoT = null; }
		if (Z.goneT) { clearTimeout(Z.goneT); Z.goneT = null; }
		Z.map = Z.dots = Z.shapes = Z.drafts = null; Z.fitted = false; Z.drawing = false;
		Z.stroke = null; Z.line = null; Z.finger = null; Z.undo = null; Z.undoing = {}; Z.sheet = null; noDraft();
		F.open = false;
		// a zoom still moving finishes on the map's own clock: taken down after it, never under it
		if (m) { setTimeout(function () { try { m.remove(); } catch (e) {} }, 400); }
	}
	function render(m, x, o) {
		leave();
		X = x; host = m; O = o || {};
		Z.sel = +O.focus || 0;
		frame();
		load(function () {
			if (Z.sel && !byId(Z.sel)) { Z.sel = 0; }
			if (Z.sel) { fit(); select(Z.sel, true); }
		});
	}
	/* The Start tab that app.js draws itself: the zones' line in it, or the map in its place. again() draws the tab afresh. */
	function front(m, x, list, again) {
		var card = m.querySelector('.zrp-front'), el, names, box;
		F.cfg = list;
		if (F.open) {
			render(m, x, { focus: F.focus, back: again, logSigns: function () { again(); if (window.ZRP_Marketing && window.ZRP_Marketing.launch) { window.ZRP_Marketing.launch({ log: 'signs' }); } } });
			F.open = true; F.focus = 0;
			return;
		}
		if (!card) { return; }
		names = (list.list || []).slice(0, 3).map(function (z) { return z.name + (z.kind === 'keepout' ? ' (keep out)' : ''); });
		if ((list.list || []).length > 3) { names.push((list.list.length - 3) + ' more'); }
		box = document.createElement('div'); box.className = 'zrp-row zrp-zfront';
		box.innerHTML = '<button type="button" class="zrp-btn zrp-btn-quiet" id="zrp-go-zones">Zones</button> <span class="zrp-help">' + x.esc(names.join(' · ') || 'Circle an area to focus on, or to keep out of') + '</span>';
		card.appendChild(box);
		el = box.querySelector('#zrp-go-zones');
		el.addEventListener('click', function () { open(0); again(); });
	}
	function open(id) { F.open = true; F.focus = +id || 0; }

	window.ZRP_Zones = {
		render: render, leave: leave, front: front, open: open,
		/* The zones near what another map shows, under its pins and never in the way of a tap */
		paint: function (map, zones) {
			var L = window.L; if (!map || !L) { return; }
			(zones || []).forEach(function (z) { L.polygon(z.poly, Object.assign(shape(map.getContainer(), z, 2, 0.08, 0.16), { interactive: false })).addTo(map); });
		},
		_state: function () { return Z; }
	};
})();
