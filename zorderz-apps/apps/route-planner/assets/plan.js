/* Route Planner — choosing and scoring door-hanger routes. Pure functions: no
   DOM, no Leaflet, no network. The walks themselves are Doorhangers' own planWalks (window.ZDH_WALKS, assets/walks.js):
   shared code, not shared data. The page (assets/app.js) and the tests read this as window.ZRP_PLAN.

   An AREA is one neighborhood the ranker ranked, with what POST plan/area read for it:
     { row: the ranker's row | null (a drawn area), houses: [{k, lat, lng, seg, street, street_key, zip, city,
       number?, unit?, no_solicit?}], segments: [{id, name, key, path, fnode, tnode, kind?, wf?}], tags: {"<street key>|<zip>":
       {tags: {slug: {level, product, label, notes}}, likely: {slug: {product, label}}}} | null, hung: [{key, street,
       date, status, low, high}], gates: {"<street key>|<zip>": {on_file, from, old, customers?}},
       wx: the day's forecast for it ({status: ok | flagged | none | error, ...}) }
   A ROUTE is a walk through one area's houses, in walking order:
     { area: index, keys: [house key, ...], kind: planned | edited | drawn, ... measured and scored by measure() }

   The score (0-100) weighs six things, each 0..1:
     tags       the survey's confirmed tags on the route's streets that match a product (a street said for the whole
                street or neighborhood counts fully, a block 0.8, one home seen 0.5, "likely" from a hard-to-see feature
                nearby 0.3), averaged over the route's houses
     census     the ranker's own mix for the neighborhood and its owners / older homes / single-family scores
     fresh      how long since anyone hung there (never: 1; a year or more: 1) -- streets hung within the re-hang
                window are already left out of the route
     customers  the business's past customers nearby (the ranker's count, never a name): 5 or more = 1
                A row ranked by this plan's own mix (row.mixed, set by POST plan) is scored on census and customers by that
                mix alone, so the best route follows what was asked for ("few customers yet", "near our customers") and no
                fixed average or bonus pulls the other way
     clean      No-Solicit houses skipped on the route's blocks, and streets the survey said are gated or post
                no-soliciting signs, count against it
     weather    the forecast for that day's walking window: good 1, no forecast yet 0.6, over the limits 0.1;
                good but GUSTY (gusts over their limit, under 1.5 x it) 0.4, with the warning "Gusty: hangers
                may blow off doors". Steady wind over its limit, or gusts over 1.5 x theirs, is "over the limits".
                With the weather's weight 0.10, gusts cost a route 6 points of 100 and a flagged day 9.

   A ROUTE IS DRAWN AND MEASURED ALONG THE STREETS, the way Doorhangers' park-and-loop planner walks it: from a parking corner
   and back, one side out and the other back. Its pieces, its parking corner, its length back to the car and its time (doors,
   the walking between, the hills) come with it; one edited or drawn by hand is drawn along the streets too. Where busy roads
   wall an area into small pockets, a walk well short of the time asked is offered with a nearby one as ONE route of two loops
   and a short drive between. A walk through a private road says so, and what is known of its gate (area.gates).

   THE HOUR COUNTS. For the route's own day and hours Doorhangers' busyAt() says whether a school or a place of worship makes
   its streets busy, by the business's own hours: a school right beside it at its drop-off or pick-up is not suggested while
   another route fits (the card says when, so it can be walked at another hour, and the list says how many were left for one);
   a school a little further costs a tenth of the score and a place of worship 15 %, each with its line under Why. */
(function (root) {
'use strict';
var WEIGHTS = { tags: 0.30, census: 0.25, fresh: 0.15, customers: 0.10, clean: 0.10, weather: 0.10 };
var LEVEL = { neighborhood: 1, street: 1, block: 0.8, seen: 0.5 };
var LIKELY = 0.3;
var WX = { ok: 1, gusty: 0.4, none: 0.6, error: 0.6, flagged: 0.1 }; // gusty, a good day with gusts over their limit
var COLORS = ['#E69F00', '#0072B2', '#009E73', '#CC79A7', '#56B4E9']; // Okabe-Ito, told apart by most eyes (vermilion stays the kit's "needs you"; black vanishes in dark mode)
var INK = { '#E69F00': '#000000', '#0072B2': '#FFFFFF', '#009E73': '#000000', '#CC79A7': '#000000', '#56B4E9': '#000000' }; // the badge's text: 4.5:1 or better on each
var NEGATIVE = ['no_solicit_signs', 'hoa_gated']; // the Core canvassing tags; configure() adds the site's own
/* Houses an hour when the caller says none: the site's planning pace (ZRP_CONFIG.perHour), else 40. */
function perHourDefault() { var c = root.ZRP_CONFIG; return (c && +c.perHour > 0) ? +c.perHour : 50; }
var SHORT = 0.6;          // a walk under this share of the time asked is "well short": offered with a neighbour
var DRIVE_MAX_M = 3000;   // two loops at most this far apart (parking to parking, as the crow flies)
var DRIVE_ROAD = 1.3;     // the drive is about this much longer than the straight line
function driveMin(m) { return Math.round(3 + m / 1000 * 2.4); }   // 3 minutes to move and park again, then about 25 km/h
var CENSUS = ['owners', 'older_homes', 'single_family'];
var SCHOOL_ZONE = 0.9;    // a school within 400 m in the route's hours: the score x this
var WORSHIP = 0.85;       // a place of worship beside it, in the hours it is busy: the score x this

function W() { return root.ZDH_WALKS; }
function distM(a, b) {
	var x = (b[1] - a[1]) * Math.cos((a[0] + b[0]) / 2 * Math.PI / 180) * 111320, y = (b[0] - a[0]) * 110540;
	return Math.sqrt(x * x + y * y);
}
/* A distance as the business reads it (the page's own helper). */
function wind(mph) { var k = root.ZDZ && root.ZDZ.ui; return k && k.units && k.units() === 'metric' ? Math.round(Number(mph) * 1.609344) + ' km/h' : mph + ' mph'; }
function far(m) { var M = root.ZRP_Marketing; return M && typeof M.far === 'function' ? M.far(m) : Math.round(m) + ' m'; }
function skey(h) { return (h.street_key || '') + '|' + (h.zip || ''); }
function clamp(v) { return Math.max(0, Math.min(1, v)); }
function num(v) { return typeof v === 'number' && isFinite(v) ? v : (typeof v === 'string' && v !== '' && isFinite(+v) ? +v : null); }

/* The houses of an area a route may use: mapped houses with a position, minus No-Solicit houses and any stretch
   hung (or planned) within the re-hang window. A hung row with a number range leaves out only those numbers on that
   street; without one (or a house without a number) the whole street. */
function prepare(area) {
	if (area._prep) { return area._prep; }
	var hung = {}, byKey = {}, bySeg = {}, usable = [], ns = [], hungOut = [], hungStreets = {};
	(area.hung || []).forEach(function (r) { (hung[r.key] = hung[r.key] || []).push(r); });
	(area.houses || []).forEach(function (h) {
		if (h.lat == null || h.lng == null || !h.k) { return; }
		byKey[h.k] = h;
		var on = hung[h.street_key || '']; // by the street alone: Doorhangers files a route's streets under one ZIP
		if (on) {
			var n = parseInt(h.number, 10), hit = on.filter(function (r) { var lo = num(r.low), hi = num(r.high); return lo == null || hi == null || !isFinite(n) || (n >= lo && n <= hi); })[0];
			if (hit) { hungOut.push(h); hungStreets[h.street] = hit; return; }
		}
		if (+h.no_solicit) { ns.push(h); return; }
		usable.push(h);
		if (h.seg != null) { (bySeg[h.seg] = bySeg[h.seg] || []).push(h.k); }
	});
	area._prep = { usable: usable, byKey: byKey, bySeg: bySeg, ns: ns, hungOut: hungOut, hungStreets: hungStreets };
	return area._prep;
}

/* The best product tag on a house's street (0..1), and whether the survey said the street is gated or posted. */
function tagOf(area, h) {
	var t = area.tags && area.tags[skey(h)], w = 0, neg = false, slugs = [];
	if (!t) { return { w: 0, neg: false, slugs: slugs }; }
	Object.keys(t.tags || {}).forEach(function (slug) {
		var i = t.tags[slug];
		if (NEGATIVE.indexOf(slug) !== -1) { neg = true; return; }
		if (i.product) { w = Math.max(w, LEVEL[i.level] || LEVEL.seen); slugs.push(slug); }
	});
	Object.keys(t.likely || {}).forEach(function (slug) { var i = t.likely[slug]; if (i.product && NEGATIVE.indexOf(slug) === -1) { w = Math.max(w, LIKELY); if (slugs.indexOf(slug) === -1) { slugs.push(slug); } } });
	return { w: w, neg: neg, slugs: slugs };
}

/* At most `max` streets, the route's order kept: a house on a street past the cap is left out (Doorhangers' 12). */
function capStreets(keys, byKey, max) {
	var seen = {}, n = 0, out = [];
	keys.forEach(function (k) {
		var h = byKey[k]; if (!h) { return; }
		var s = skey(h);
		if (!seen[s]) { if (n >= max) { return; } seen[s] = true; n++; }
		out.push(k);
	});
	return out;
}

/* Walking order for a set of houses: Doorhangers' loops over the map's roads (one walk; no doubling back where the
   blocks allow). Without walks.js the order given is kept. */
function order(area, keys, start) { return orderWalk(area, keys, start).keys; }
/* The order, and the walk itself when it is one loop (its pieces, parking corner and length come with it). */
function orderWalk(area, keys, start, perHour) {
	var p = prepare(area), hs = keys.map(function (k) { return p.byKey[k]; }).filter(Boolean);
	var Wk = W(); if (!Wk || !hs.length) { return { keys: hs.map(function (h) { return h.k; }), walk: null }; }
	var r = Wk.planWalks(hs, area.segments || [], { size: 500, style: 'loop', perHour: perHour || perHourDefault(), start: start || undefined });
	var out = []; r.walks.forEach(function (w) { out = out.concat(w.keys); });
	return { keys: out, walk: r.walks.length === 1 && !r.fallback ? walkFacts(r.walks[0]) : null };
}
/* What a Doorhangers walk tells a card and a map (null when the walk has none, as in the street style). */
function walkFacts(w) {
	if (!w || !w.pieces || !w.pieces.length) { return null; }
	return { keys: w.keys.slice(), pieces: w.pieces, park: w.park || null, len_m: w.len_m || 0, est_min: w.est_min, private: !!w.private, hill_s: w.hill_s || 0 };
}
function sameKeys(a, b) { if (!a || !b || a.length !== b.length) { return false; } for (var i = 0; i < a.length; i++) { if (a[i] !== b[i]) { return false; } } return true; }
/* The route along the streets: {pieces, len, est (or null: doors at the walker's rate), parks, private, segIds,
   drive_m, loops}. Two loops when the route is still the pair it was made as; its own loop while its houses are the loop's;
   otherwise Doorhangers' pathThrough over the area's roads; null without walks.js or roads. */
function alongStreets(route, area, hs) {
	var Wk = W(), out = null;
	var segIdsOf = function (pieces) { var o = {}; pieces.forEach(function (pc) { if (pc.seg != null && !pc.gap && pc.kind !== 'drive') { o[pc.seg] = true; } }); return o; };
	if (route.loops && route.loops.length === 2 && route.loops.every(function (l) { return l.walk && l.walk.park; }) && sameKeys(route.keys, route.loops[0].keys.concat(route.loops[1].keys))) {
		var a = route.loops[0].walk, b = route.loops[1].walk, dm = Math.round(distM(a.park, b.park) * DRIVE_ROAD);
		var pcs = a.pieces.concat([{ kind: 'drive', pts: [a.park, b.park] }], b.pieces);
		out = { pieces: pcs, len: a.len_m + b.len_m, est: a.est_min + driveMin(dm) + b.est_min, parks: [a.park, b.park], private: a.private || b.private, segIds: segIdsOf(pcs), drive_m: dm, loops: 2 };
	} else if (route.walk && sameKeys(route.walk.keys, route.keys)) {
		out = { pieces: route.walk.pieces, len: route.walk.len_m, est: route.walk.est_min, parks: route.walk.park ? [route.walk.park] : [], private: route.walk.private, segIds: segIdsOf(route.walk.pieces), drive_m: 0, loops: 1 };
	} else if (Wk && typeof Wk.pathThrough === 'function' && (area.segments || []).length && hs.length) {
		var pt = Wk.pathThrough(hs, area.segments);
		if (pt && pt.pieces && pt.pieces.length) {
			var ids = {}, priv = false, byId = {};
			(area.segments || []).forEach(function (s) { byId[s.id] = s; });
			hs.forEach(function (h) { if (h.seg != null) { ids[h.seg] = true; if (Wk.isPrivate && byId[h.seg] && Wk.isPrivate(byId[h.seg])) { priv = true; } } });
			out = { pieces: pt.pieces, len: pt.len_m, est: null, parks: [], private: priv, segIds: ids, drive_m: 0, loops: 1 };
		}
	}
	return out;
}
/* Where a walk's private road meets a public one (the way in, for "Look at the gate"): an end of one of its
   private segments that a public segment shares; else the first point of its first private piece. */
function gateAt(route, area) {
	var Wk = W(); if (!Wk || !Wk.isPrivate) { return null; }
	var segs = area.segments || [], byId = {}, at = {};
	segs.forEach(function (s) { byId[s.id] = s; [s.fnode, s.tnode].forEach(function (n) { if (n != null) { (at[n] = at[n] || []).push(s); } }); });
	var mine = Object.keys(route.segIds || {}).map(function (id) { return byId[id]; }).filter(function (s) { return s && Wk.isPrivate(s) && s.path && s.path.length; });
	for (var i = 0; i < mine.length; i++) {
		var s = mine[i], ends = [[s.fnode, s.path[0]], [s.tnode, s.path[s.path.length - 1]]];
		for (var j = 0; j < 2; j++) { if (ends[j][0] != null && (at[ends[j][0]] || []).some(function (o) { return !Wk.isPrivate(o); })) { return ends[j][1]; } }
	}
	for (var k = 0; route.pieces && k < route.pieces.length; k++) { var pc = route.pieces[k]; if (pc.seg != null && byId[pc.seg] && Wk.isPrivate(byId[pc.seg]) && pc.pts && pc.pts.length) { return pc.pts[0]; } }
	return mine[0] ? mine[0].path[0] : null;
}
/* What is known about getting in, from area.gates (the server's: is a gate code on file and since when, never a code; and how
   many customers live there) for the route's private streets. {private, state: 'code' | 'old' | 'none' | 'unknown', from,
   at: [lat, lng] | null, customers, more} or null (no private road). customers is the sum of the numbers, else 'few' (1 to 4),
   else 0, else null (not known); more is true when a number is given and another street said 'few' ("12 or more"). Each
   street's entry is counted once. */
function gateOf(route, area, hs) {
	if (!route.private) { return null; }
	var Wk = W(), byId = {}, seen = {}, best = null, counted = {}, sum = 0, few = false, any = false;
	(area.segments || []).forEach(function (s) { byId[s.id] = s; });
	var zipOf = {}; hs.forEach(function (h) { if (h.seg != null && h.zip) { zipOf[h.seg] = h.zip; } });
	var zip0 = (hs[0] && hs[0].zip) || '';
	Object.keys(route.segIds || {}).forEach(function (id) {
		var sg = byId[id]; if (!sg || !Wk || !Wk.isPrivate || !Wk.isPrivate(sg)) { return; }
		var k = (sg.key || '') + '|' + (zipOf[id] || zip0); if (seen[k]) { return; } seen[k] = true;
		var gs = area.gates || {}, gk = gs[k] ? k : (gs[(sg.key || '') + '|'] ? (sg.key || '') + '|' : null);
		// a private road with no houses (an entrance road) may be keyed by another ZIP of the area
		if (!gk) { Object.keys(gs).some(function (x) { if (x.indexOf((sg.key || '') + '|') === 0) { gk = x; return true; } return false; }); }
		var g = gk ? gs[gk] : null;
		if (!g) { return; }
		if (!counted[gk] && g.customers != null) {
			counted[gk] = true;
			if (g.customers === 'few') { few = true; any = true; }
			else if (typeof g.customers === 'number' && isFinite(g.customers) && g.customers >= 0) { sum += g.customers; any = true; }
		}
		var st = g.on_file ? (g.old ? 'old' : 'code') : 'none';
		var rank = { code: 3, old: 2, none: 1 };
		if (!best || rank[st] > rank[best.state]) { best = { state: st, from: g.from || '' }; }
	});
	return { private: true, state: best ? best.state : 'unknown', from: best ? best.from : '', at: gateAt(route, area),
		customers: sum > 0 ? sum : (few ? 'few' : (any ? 0 : null)), more: sum > 0 && few };
}

/* Everything a card shows about a route, and its score. ctx: {perHour, size} */
function measure(route, areas, ctx) {
	var area = areas[route.area], p = prepare(area), row = area.row || null, hs = route.keys.map(function (k) { return p.byKey[k]; }).filter(Boolean);
	var n = hs.length, perHour = (ctx && ctx.perHour) || perHourDefault();
	var streets = {}, zips = {}, towns = {}, segs = {}, tagH = 0, negH = 0, tagCount = {}, len = 0;
	hs.forEach(function (h, i) {
		streets[h.street] = (streets[h.street] || 0) + 1;
		if (h.zip) { zips[h.zip] = (zips[h.zip] || 0) + 1; }
		if (h.city) { towns[h.city] = (towns[h.city] || 0) + 1; }
		if (h.seg != null) { segs[h.seg] = true; }
		var t = tagOf(area, h); tagH += t.w; if (t.neg) { negH++; }
		t.slugs.forEach(function (s) { tagCount[s] = (tagCount[s] || 0) + 1; });
		if (i) { len += distM([hs[i - 1].lat, hs[i - 1].lng], [h.lat, h.lng]); }
	});
	var nsOn = p.ns.filter(function (h) { return h.seg != null && segs[h.seg]; }).length;
	var top = function (o) { return Object.keys(o).sort(function (a, b) { return o[b] - o[a]; }); };
	// the six parts
	var f = {};
	f.tags = n ? clamp(tagH / n) : 0;
	var mix = row && num(row.mix) != null ? clamp(num(row.mix) / 100) : null, ing = [];
	CENSUS.forEach(function (k) { var s = row && row.ingredients && row.ingredients[k] ? num(row.ingredients[k].score) : null; if (s != null) { ing.push(clamp(s / 100)); } }); // the ranker's scores are 0-100 (a 1 is 1 %)
	var ingM = ing.length ? ing.reduce(function (a, b) { return a + b; }, 0) / ing.length : null;
	f.census = mix != null && ingM != null ? (mix + ingM) / 2 : (mix != null ? mix : (ingM != null ? ingM : 0.5));
	var lh = row ? num(row.last_hung_days) : null;
	f.fresh = lh == null ? 1 : clamp(lh / 365);
	// distance from recent coverage: streets hung within the window are left out; a route walking right
	// beside them is fresher the further it keeps away (full marks from 400 m)
	var near = Infinity;
	if (p.hungOut.length) { hs.forEach(function (h) { p.hungOut.forEach(function (o) { var d = distM([h.lat, h.lng], [o.lat, o.lng]); if (d < near) { near = d; } }); }); }
	if (isFinite(near)) { f.fresh = Math.min(f.fresh, 0.5 + 0.5 * clamp(near / 400)); }
	f.customers = row ? clamp((num(row.customers) || 0) / 5) : 0;
	if (row && row.mixed === true && mix != null) { f.census = mix; f.customers = mix; }   // the mix that was asked for decides
	f.clean = n ? clamp(1 - nsOn / (n + nsOn) - 0.5 * (negH / n)) : 0;
	var wx = area.wx || { status: 'error' };
	var gusty = wx.status === 'ok' && !!wx.gusty;
	f.weather = gusty ? WX.gusty : (WX[wx.status] != null ? WX[wx.status] : WX.error);
	var total = 0; Object.keys(WEIGHTS).forEach(function (k) { total += WEIGHTS[k] * f[k]; });
	// why, in words (counts and places only: never a customer, never a house number)
	var why = [];
	var tagged = Object.keys(tagCount).sort(function (a, b) { return tagCount[b] - tagCount[a]; });
	if (tagged.length) { why.push('survey: ' + tagged.slice(0, 3).map(function (s) { return labelOf(area, s) + ' (' + tagCount[s] + ' houses)'; }).join(', ')); }
	if (row && row.customers) { why.push(row.customers + ' past customer' + (row.customers === 1 ? '' : 's') + ' nearby'); }
	if (lh == null && row) { why.push('never hung'); } else if (lh != null) { why.push('last hung ' + lh + ' days ago'); }
	if (isFinite(near) && near < 400) { why.push(far(near) + ' from a street hung lately'); }
	if (nsOn) { why.push(nsOn + ' No-Solicit house' + (nsOn === 1 ? '' : 's') + ' skipped'); }
	if (negH) { why.push(negH + ' houses on streets noted as gated or no-soliciting'); }
	if (gusty) { why.push('gusty: hangers may blow off doors' + (wx.gust_mph != null ? ' (gusts to ' + wind(wx.gust_mph) + ')' : '')); }
	route.houses = n;
	var along = alongStreets(route, area, hs);   // along the streets, back at the car
	route.est_min = along && along.est != null ? Math.round(along.est) : Math.round(n / perHour * 60);
	route.length_m = Math.round(along ? along.len : len);
	route.pieces = along ? along.pieces : null;
	route.parks = along ? along.parks : [];
	route.private = !!(along && along.private);
	route.segIds = along ? along.segIds : segs;
	route.drive_m = along ? along.drive_m : 0;
	route.nloops = along ? along.loops : 1;
	route.streets = top(streets).map(function (s) { return { name: s, count: streets[s] }; });
	route.zip = top(zips)[0] || (row && row.zip) || '';
	route.city = top(towns)[0] || (row && row.town) || '';
	route.segs = segs;
	route.nsSkipped = nsOn;
	route.tagged = tagged.map(function (s) { return { slug: s, label: labelOf(area, s), product: productOf(area, s), houses: tagCount[s] }; });
	route.f = f;
	route.score = Math.round(total * 100);
	route.why = why;
	route.path = along ? [].concat.apply([], along.pieces.map(function (pc) { return pc.pts || []; })) : hs.map(function (h) { return [h.lat, h.lng]; });
	route.gate = gateOf(route, area, hs);
	route.wx = wx;
	route.gusty = gusty;
	// a school or a place of worship in the route's own hours (Doorhangers' rules, busyAt)
	route.timing = timingOf(route, area, ctx && ctx.when);
	if (route.timing) {
		if (route.timing.school && !route.timing.school.near) { route.score = Math.round(route.score * SCHOOL_ZONE); }
		if (route.timing.church) { route.score = Math.round(route.score * WORSHIP); }
		route.why.push(route.timing.why);
	}
	return route;
}
var LEVEL_WORD = { E: 'An elementary school', M: 'A middle school', H: 'A high school', O: 'A school' };
/* A plan's day and hours as Doorhangers' busyAt() asks for them: {date, from, to} in minutes; null when they are not known. */
function when(req) {
	if (!req || !/^\d{4}-\d{2}-\d{2}$/.test(String(req.date || ''))) { return null; }
	var a = Math.round(+req.start * 60), b = Math.round(a + Math.max(0.5, +req.hours || 2) * 60);
	return isFinite(a) && a >= 0 && a < 1440 ? { date: req.date, from: a, to: Math.min(b, 1440) } : null;
}
/* {school: {level, m, near, from, to, at} | null, church, line, why} for the route's streets in its hours, or null when nothing
   is busy, or the day or hours are not known. The hours are the business's (Doorhangers' settings). */
function timingOf(route, area, w) {
	var Wk = W(); if (!w || !Wk || typeof Wk.busyAt !== 'function') { return null; }
	var byId = {}; (area.segments || []).forEach(function (s) { byId[s.id] = s; });
	var segs = Object.keys(route.segIds || {}).map(function (id) { return byId[id]; }).filter(Boolean);
	var b = Wk.busyAt(segs, w);
	if (!b.school && !b.church) { return null; }
	var out = { school: b.school, church: !!b.church, line: '', why: '' };
	if (b.school) {
		var s = b.school, drop = s.from < 720, span = Wk.clock(s.from) + ' to ' + Wk.clock(s.to);
		out.line = LEVEL_WORD[s.level] + ' ' + (s.near ? 'is ' + far(s.m) + ' away' : 'is nearby') + ': ' + (drop ? 'drop-off' : 'pick-up') + ' ' + span + '.' + (s.near ? ' Better at another hour.' : '');
		out.why = (s.near ? 'school ' : 'school nearby: ') + (drop ? 'drop-off ' : 'pick-up ') + span;
	}
	if (b.church) {
		var day = new Date(w.date + 'T12:00:00Z').getUTCDay();
		var open = (typeof Wk.rules === 'function' ? Wk.rules().worship : []).filter(function (x) { return x.weekday === day && x.from < w.to && x.to > w.from; })[0];
		var hours = open ? ' ' + Wk.clock(open.from) + ' to ' + Wk.clock(open.to) : ' in these hours';
		out.line = (out.line ? out.line + ' ' : '') + 'A place of worship nearby is busy' + hours + '.';
		out.why = (out.why ? out.why + '; ' : '') + 'a place of worship nearby, busy' + hours;
	}
	return out;
}
/* How full a walk is -- its houses and the houses its hills cost at the walker's rate (Doorhangers'
   own measure for cutting walks), so a hilly walk of the right time is not taken for a short one. */
function effort(c, perHour) {
	var hill = c.loops && c.loops.length ? c.loops.reduce(function (t, l) { return t + ((l.walk && l.walk.hill_s) || 0); }, 0) : ((c.walk && c.walk.hill_s) || 0);   // a pair's two loops
	return c.keys.length + hill * (perHour || perHourDefault()) / 3600;
}
function labelOf(area, slug) {
	var out = slug;
	Object.keys(area.tags || {}).some(function (k) { var t = area.tags[k], i = (t.tags && t.tags[slug]) || (t.likely && t.likely[slug]); if (i && i.label) { out = i.label; return true; } return false; });
	return out;
}
function productOf(area, slug) {
	var out = '';
	Object.keys(area.tags || {}).some(function (k) { var t = area.tags[k], i = (t.tags && t.tags[slug]) || (t.likely && t.likely[slug]); if (i && i.product) { out = i.product; return true; } return false; });
	return out;
}

/* Candidate walks: each area cut into walks of about the walker's time (Doorhangers' planWalks, loop style), at most
   12 streets each. o: {minutes, perHour, maxStreets, start: [lat, lng] | null} */
function candidates(areas, o) {
	var Wk = W(), perHour = o.perHour || perHourDefault(), size = Math.max(5, Math.round((o.minutes || 120) / 60 * perHour)), out = [];
	if (!Wk) { return out; }
	areas.forEach(function (area, ai) {
		if (!area || area.error) { return; }
		var p = prepare(area);
		if (p.usable.length < 5) { return; }
		var row = area.row, start = o.start || (row && row.lat ? [row.lat, row.lon] : null);
		var r = Wk.planWalks(p.usable, area.segments || [], { size: size, style: 'loop', perHour: perHour, start: start || undefined });
		r.walks.forEach(function (w) {
			var keys = capStreets(w.keys, p.byKey, o.maxStreets || 12);
			// the walk's loop comes with it while the street cap left its houses whole
			if (keys.length) { out.push({ area: ai, keys: keys, kind: 'planned', walk: keys.length === w.keys.length && !r.fallback ? walkFacts(w) : null }); }
		});
	});
	return out;
}

/* N distinct routes: the best scores first, never two that share a house; a second route from the same neighborhood
   gives way (x 0.85 for each one already chosen there) so the three are real alternatives, not three walks of one block; a walk under 40 % of the
   walker's time is chosen only when nothing fuller is left. */
function choose(cands, count, size, minutes, perHour, anyHour) {   // anyHour: schools not minded
	var picked = [], used = {};
	// how far a route is from the time asked (its own time: doors and the walking between), or from
	// the size when no time was given
	var off = function (c) { return minutes && c.est_min != null ? Math.abs(c.est_min - minutes) : Math.abs(c.keys.length - size); };
	function free(c) { return c.keys.every(function (k) { return !used[k]; }); }
	function same(c) { return picked.filter(function (p) { return p.area === c.area; }).length; }
	while (picked.length < count) {
		var full = function (c) { return effort(c, perHour) >= 0.4 * size; };
		var near = function (c) { return !!(c.timing && c.timing.school && c.timing.school.near); };
		var fullLeft = cands.some(function (c) { return picked.indexOf(c) === -1 && free(c) && full(c); });
		// a route by a school at its bell is not suggested while one that is not fits as well
		var calmLeft = !anyHour && cands.some(function (c) { return picked.indexOf(c) === -1 && free(c) && !near(c) && (full(c) || !fullLeft); });
		var best = null, bestV = -1;
		cands.forEach(function (c) {
			if (picked.indexOf(c) !== -1 || !free(c)) { return; }
			if (fullLeft && !full(c)) { return; }
			if (calmLeft && near(c)) { return; }
			var v = c.score * Math.pow(0.85, same(c));
			// of two that fit as well, the one nearer the time asked
			if (v > bestV || (v === bestV && best && off(c) < off(best))) { bestV = v; best = c; }
		});
		if (!best) { break; }
		picked.push(best);
		best.keys.forEach(function (k) { used[k] = true; });
	}
	return picked;
}

/* A walk well short of the time asked (under SHORT x size) and the walk of its area that fills the time best with it -- both
   loops' houses within the size, parking spots within DRIVE_MAX_M, the two together on at most the street cap -- become one
   route of two loops and a drive between. The short walk then gives way (the pair stands for it), and so does its partner when
   it is short too. A partner that is not short stays a route of its own as well: two loops only when one loop alone is well
   short, so a walk that fills the time is never made to drive to a second one. A walk is in one pair at most; the shortest
   walks are paired first. */
function pairs(cands, size, maxStreets, areas, perHour) {
	var out = [], inPair = [];
	var ef = function (c) { return effort(c, perHour); };   // houses, and the houses its hills cost
	var shorts = cands.map(function (c, ci) { return ci; }).filter(function (ci) { var c = cands[ci]; return c.walk && c.walk.park && ef(c) < SHORT * size; })
		.sort(function (a, b) { return ef(cands[a]) - ef(cands[b]) || a - b; });
	shorts.forEach(function (ci) {
		var c = cands[ci];
		if (inPair[ci]) { return; }
		var best = null, bv = -Infinity;
		cands.forEach(function (d, di) {
			if (di === ci || inPair[di] || d.area !== c.area || !d.walk || !d.walk.park) { return; }
			var tot = ef(c) + ef(d);
			if (tot > size || tot < SHORT * size) { return; }
			var dm = distM(c.walk.park, d.walk.park);
			if (dm > DRIVE_MAX_M) { return; }
			var v = tot - dm / 100;   // the fullest pair, then the nearer
			if (v > bv) { bv = v; best = { d: d, di: di, dm: dm }; }
		});
		if (!best) { return; }
		var p = prepare(areas[c.area]), keys = c.keys.concat(best.d.keys);
		if (capStreets(keys, p.byKey, maxStreets).length !== keys.length) { return; }   // Doorhangers keeps 12 streets a route
		inPair[ci] = inPair[best.di] = true;
		c.paired = true;
		if (ef(best.d) < SHORT * size) { best.d.paired = true; }
		out.push({ area: c.area, keys: keys, kind: 'planned', loops: [c, best.d] });
	});
	return out;
}

/* The whole step: candidates, measured and scored, the N chosen, numbered and colored. */
function buildRoutes(areas, o) {
	var perHour = o.perHour || perHourDefault(), size = Math.max(5, Math.round((o.minutes || 120) / 60 * perHour));
	var cands = candidates(areas, o);
	cands = cands.concat(pairs(cands, size, o.maxStreets || 12, areas, perHour)).filter(function (c) { return !c.paired; });   // two loops and a drive
	var wh = when(o.when);   // the route's day and hours, for the schools and places of worship beside it
	cands.forEach(function (c) { measure(c, areas, { perHour: perHour, when: wh }); });
	var routes = choose(cands, o.count || 3, size, o.minutes || 120, perHour);
	// the routes by a school at its bell that would have been offered at any other hour
	var moved = cands.some(function (c) { return c.timing && c.timing.school && c.timing.school.near; }) ?
		choose(cands, o.count || 3, size, o.minutes || 120, perHour, true).filter(function (c) { return routes.indexOf(c) === -1 && c.timing && c.timing.school && c.timing.school.near; }).length : 0;
	routes.forEach(function (r, i) { r.n = i + 1; r.color = COLORS[i % COLORS.length]; r.ink = INK[r.color]; });
	return { routes: routes, candidates: cands.length, size: size, moved: moved };
}

/* Edit: a block (a road segment) in or out. In: the usable houses on it join; out: they leave. Then the walking
   order is worked out again and the route measured again. */
function toggleBlock(route, areas, segId, ctx, taken) {
	// taken: the houses other routes on the page hold -- a block put in brings only the ones nobody has
	var area = areas[route.area], p = prepare(area), on = (p.bySeg[segId] || []).filter(function (k) { return !(taken && taken[k]); });
	var has = route.keys.some(function (k) { var h = p.byKey[k]; return h && String(h.seg) === String(segId); });
	var keys = has ? route.keys.filter(function (k) { var h = p.byKey[k]; return !(h && String(h.seg) === String(segId)); }) : route.keys.concat(on.filter(function (k) { return route.keys.indexOf(k) === -1; }));
	// a route of two loops stays two loops. The block's houses leave (or join) the loop they are
	// on (or nearest), and only that loop is walked again from its own parking corner; a loop left empty leaves the other
	// alone. Never one walk over the busy road between them. If a loop can no longer be walked as one, it is one route.
	var two = route.loops && route.loops.length === 2 && route.loops.every(function (l) { return l.walk && l.walk.park; }) ? route.loops : null;
	if (two) {
		var onSeg = function (k) { var h = p.byKey[k]; return h && String(h.seg) === String(segId); };
		var Ls = two.map(function (l) { return { keys: l.keys.slice(), walk: l.walk, changed: false }; });
		if (has) {
			Ls.forEach(function (l) { var n0 = l.keys.length; l.keys = l.keys.filter(function (k) { return !onSeg(k); }); l.changed = l.keys.length !== n0; });
		} else {
			var add = on.filter(function (k) { return route.keys.indexOf(k) === -1; }), h0 = add.length ? p.byKey[add[0]] : null;
			if (h0) {
				var near = function (l) { var m = Infinity; l.keys.forEach(function (k) { var h = p.byKey[k]; if (h) { m = Math.min(m, distM([h.lat, h.lng], [h0.lat, h0.lng])); } }); return m; };
				var li = near(Ls[0]) <= near(Ls[1]) ? 0 : 1;
				Ls[li].keys = Ls[li].keys.concat(add); Ls[li].changed = true;
			}
		}
		var left = Ls.filter(function (l) { return l.keys.length; }), whole = true;
		left.forEach(function (l) { if (l.changed) { var o = orderWalk(area, l.keys, l.walk.park, ctx && ctx.perHour); l.keys = o.keys; l.walk = o.walk; if (!o.walk || !o.walk.park) { whole = false; } } });
		if (whole && left.length === 2) {
			route.loops = left.map(function (l) { return { keys: l.keys, walk: l.walk }; });
			route.keys = left[0].keys.concat(left[1].keys); route.walk = null;
			route.kind = route.kind === 'drawn' ? 'drawn' : 'edited';
			return measure(route, areas, ctx);
		}
		if (whole && left.length === 1) {
			route.loops = null; route.keys = left[0].keys; route.walk = left[0].walk;
			route.kind = route.kind === 'drawn' ? 'drawn' : 'edited';
			return measure(route, areas, ctx);
		}
	}
	var ow = keys.length ? orderWalk(area, keys, route.path && route.path[0], ctx && ctx.perHour) : { keys: [], walk: null };
	route.keys = ow.keys; route.walk = ow.walk; route.loops = null;   // an edited route of one loop is walked again as one
	route.kind = route.kind === 'drawn' ? 'drawn' : 'edited';
	return measure(route, areas, ctx);
}

/* The blocks worth offering in Edit: the route's own and the ones touching them (sharing a road node). */
function nearBlocks(route, areas) {
	var area = areas[route.area], p = prepare(area), segs = area.segments || [], mine = {}, nodes = {};
	route.keys.forEach(function (k) { var h = p.byKey[k]; if (h && h.seg != null) { mine[h.seg] = true; } });
	segs.forEach(function (s) { if (mine[s.id]) { if (s.fnode != null) { nodes[s.fnode] = true; } if (s.tnode != null) { nodes[s.tnode] = true; } } });
	return segs.filter(function (s) { return (mine[s.id] || (s.fnode != null && nodes[s.fnode]) || (s.tnode != null && nodes[s.tnode])) && (p.bySeg[s.id] || []).length; }).map(function (s) {
		var hs = (p.bySeg[s.id] || []).map(function (k) { return p.byKey[k]; }), ns = hs.map(function (h) { return parseInt(h.number, 10); }).filter(isFinite);
		return { id: s.id, name: s.name || (hs[0] && hs[0].street) || 'Block', houses: hs.length, low: ns.length ? Math.min.apply(null, ns) : null, high: ns.length ? Math.max.apply(null, ns) : null, on: !!mine[s.id], path: s.path };
	});
}

/* Draw: the houses a drawn stroke covers -- within `buf` metres of a traced line, or inside a circled loop. */
function within(pt, path, buf) {
	var cos = Math.cos(pt[0] * Math.PI / 180);
	for (var i = 0; i < path.length - 1; i++) {
		var a = path[i], b = path[i + 1];
		var px = (pt[1] - a[1]) * cos * 111320, py = (pt[0] - a[0]) * 110540, bx = (b[1] - a[1]) * cos * 111320, by = (b[0] - a[0]) * 110540;
		var l2 = bx * bx + by * by, u = l2 ? Math.max(0, Math.min(1, (px * bx + py * by) / l2)) : 0;
		var dx = px - u * bx, dy = py - u * by;
		if (dx * dx + dy * dy <= buf * buf) { return true; }
	}
	return path.length === 1 && distM(pt, path[0]) <= buf;
}
function inside(pt, poly) {
	var c = false;
	for (var i = 0, j = poly.length - 1; i < poly.length; j = i++) {
		var yi = poly[i][0], xi = poly[i][1], yj = poly[j][0], xj = poly[j][1];
		if (((yi > pt[0]) !== (yj > pt[0])) && (pt[1] < (xj - xi) * (pt[0] - yi) / ((yj - yi) || 1e-12) + xi)) { c = !c; }
	}
	return c;
}
/* A block is TRACED when at least half of it lies within `buf` of a stroke (sampled every ~10 m): a line drawn along
   one block does not take the corner houses of the next one, which a plain 30 m buffer would. */
function traced(seg, strokes, buf) {
	var path = seg && seg.path; if (!path || path.length < 2) { return false; }
	var pts = [];
	for (var i = 0; i < path.length - 1; i++) {
		var n = Math.max(1, Math.round(distM(path[i], path[i + 1]) / 10));
		for (var j = 0; j < n; j++) { pts.push([path[i][0] + (path[i + 1][0] - path[i][0]) * j / n, path[i][1] + (path[i + 1][1] - path[i][1]) * j / n]); }
	}
	pts.push(path[path.length - 1]);
	var near = pts.filter(function (pt) { return strokes.some(function (s) { return within(pt, s.type === 'loop' ? s.points.concat([s.points[0]]) : s.points, buf); }); }).length;
	return near / pts.length >= 0.5;
}
/* The houses a drawing covers: inside a circled loop; or within `buf` m of a line (or a loop's edge) on a block the
   drawing traces. segments: the area's roads (a house with no known block is judged by distance alone). */
function selectByStrokes(houses, strokes, buf, segments) {
	buf = buf || 30;
	var segById = {}, memo = {};
	(segments || []).forEach(function (s) { segById[s.id] = s; });
	function onTraced(h) {
		if (h.seg == null || !segById[h.seg]) { return true; }
		if (memo[h.seg] == null) { memo[h.seg] = traced(segById[h.seg], strokes, buf); }
		return memo[h.seg];
	}
	return houses.filter(function (h) {
		if (h.lat == null) { return false; }
		var pt = [h.lat, h.lng];
		if (strokes.some(function (s) { return s.type === 'loop' && inside(pt, s.points); })) { return true; }
		var close = strokes.some(function (s) { return within(pt, s.type === 'loop' ? s.points.concat([s.points[0]]) : s.points, buf); });
		return close && onTraced(h);
	}).map(function (h) { return h.k; });
}
/* A stroke: a loop when it ends near where it began (Doorhangers' own rule). */
function strokeOf(points) {
	var len = 0; for (var i = 1; i < points.length; i++) { len += distM(points[i - 1], points[i]); }
	var closed = len > 80 && distM(points[0], points[points.length - 1]) < Math.max(25, len * 0.12);
	return { type: closed ? 'loop' : 'path', points: points, length: len };
}
/* A drawn route over an area: the usable houses the strokes cover, in walking order. */
function drawnRoute(areas, ai, strokes, ctx, taken) {
	var area = areas[ai], p = prepare(area);
	var keys = capStreets(selectByStrokes(p.usable, strokes, 30, area.segments).filter(function (k) { return !(taken && taken[k]); }), p.byKey, (ctx && ctx.maxStreets) || 12);
	var start = strokes[0] && strokes[0].points[0];
	var ow = keys.length ? orderWalk(area, keys, start, ctx && ctx.perHour) : { keys: [], walk: null };
	var r = { area: ai, keys: ow.keys, walk: ow.walk, kind: 'drawn' };
	return measure(r, areas, ctx);
}

/* The houses the other routes hold (for edit and draw: no house in two routes). */
function takenBy(routes, except) {
	var t = {}; routes.forEach(function (r) { if (r !== except) { r.keys.forEach(function (k) { t[k] = true; }); } }); return t;
}

/* "10-12": Doorhangers' hours for a walk starting at `start` that lasts up to `hours` (as ZRP_Weather::window). */
function hoursWindow(start, hours) {
	var a = Math.max(0, Math.min(22, parseInt(start, 10) || 0)), b = Math.max(a + 1, Math.min(23, Math.ceil(a + Math.max(0.5, +hours || 2))));
	return a + '-' + b;
}

/* What Send to Doorhangers posts for a route: its houses as one walk, in the card's order, and its streets. */
function sendBody(route, req) {
	var names = route.streets.map(function (s) { return s.name; });
	// a route of two loops goes as two walks; each walk's parking corner, length and private flag, and
	// the road segments the loops walk, go with it (Doorhangers draws only what the map has for those ids)
	var two = route.nloops === 2 && route.loops && route.loops.length === 2;
	var walks = two ? [route.loops[0].keys.slice(), route.loops[1].keys.slice()] : [route.keys.slice()];
	var facts = two ? [route.loops[0].walk, route.loops[1].walk] : [route.walk && sameKeys(route.walk.keys, route.keys) ? route.walk : null];
	var meta = facts.map(function (w) { return w ? { park: w.park, len_m: w.len_m, private: !!w.private } : {}; });
	var body = { walks: walks, streets: names, zip: route.zip, city: route.city, date: req.date, hours: hoursWindow(req.start, req.hours),
		kind: route.kind, score: route.score, weather: route.wx && route.wx.status, area: req.area };
	if (meta.some(function (m) { return m.park; })) { body.walk_meta = meta; }
	var ids = Object.keys(route.segIds || {}).map(Number).filter(function (v) { return v > 0; });
	if (ids.length) { body.walk_segs = ids.slice(0, 400); }
	return body;
}

/* The site's own settings: which tags count against a route. The two Core canvassing tags always stay on the list. */
function configure(o) { if (o && Array.isArray(o.negative)) { NEGATIVE = ['no_solicit_signs', 'hoa_gated'].concat(o.negative.map(String).filter(function (t) { return t !== 'no_solicit_signs' && t !== 'hoa_gated'; })); } }

root.ZRP_PLAN = { when: when, timingOf: timingOf, effort: effort, configure: configure, WEIGHTS: WEIGHTS, COLORS: COLORS, INK: INK, prepare: prepare, tagOf: tagOf, capStreets: capStreets, order: order, measure: measure, candidates: candidates,
	choose: choose, buildRoutes: buildRoutes, pairs: pairs, alongStreets: alongStreets, gateOf: gateOf, gateAt: gateAt, orderWalk: orderWalk, driveMin: driveMin, toggleBlock: toggleBlock, nearBlocks: nearBlocks, selectByStrokes: selectByStrokes, strokeOf: strokeOf,
	drawnRoute: drawnRoute, takenBy: takenBy, hoursWindow: hoursWindow, sendBody: sendBody, distM: distM };
})(typeof window !== 'undefined' ? window : this);
