/* Doorhangers: the walk planner, shared by every app that plans walks (the Plan tab, the walk screen, the Route Planner).
   Pure functions: no DOM, no Leaflet, no network, no data. Shared CODE, not shared data: the houses and roads a caller
   passes in come to it through Doorhangers' own read verb, doorhangers.area_houses. Read as window.ZDH_WALKS.

   Points are [lat, lng] in degrees, lengths metres, times seconds unless a name says min.

   planWalks(houses, segments, opts)
     houses   [{k, lat, lng, seg, street, street_key}]   seg = the id of the road segment the house is on, or null
     segments [{id, name, path: [[lat,lng],...], fnode, tnode, kind?, busy?, wf?}]
              kind  what sort of road (ZDH_Geo::ROAD_KINDS; see isBusy and isPrivate), busy 1 = hard to cross
              wf    what is known of the street underfoot (ZDH_Walk_Facts; see "What a street is like to walk")
     opts     {size, style: 'loop'|'street', perHour, start: [lat,lng], routes, walkSpeed}
     returns  {walks: [{n, keys, count, est_min, streets, path}], walkOf, orderOf, size, style, perHour}
              In loop style (park and loop) each walk also has pieces [{kind: 'work'|'between', side, seg, pts}], passes
              (where each pass starts in keys), park [lat,lng], len_m, work_m, dead_m, private, private_houses and hill_s
              (the seconds its hills add), and the answer has v: 2. The 'street' style, and a loop plan that fails, are
              the block planner (planWalksBlocks), which says fallback: true when it stands in for the other.

   What the business may state (window.ZDH_WALK_RULES, printed with this file): its school days and school hours, and when
   its places of worship are busy. rules() is what holds now. */
(function (root) {
'use strict';
function distM(a, b) { // [lat,lng] pairs, equirectangular approximation (fine at street scale)
	var x = (b[1] - a[1]) * Math.cos((a[0] + b[0]) / 2 * Math.PI / 180) * 111320;
	var y = (b[0] - a[0]) * 110540;
	return Math.sqrt(x * x + y * y);
}
function pathLengthM(path) {
	var l = 0;
	for (var i = 1; i < path.length; i++) { l += distM(path[i - 1], path[i]); }
	return l;
}
/* where a point sits along a road centerline: t = 0..1 by length, side = +1 left / -1 right of the path direction */
function projectOnPath(p, path) {
	var cos = Math.cos(p[0] * Math.PI / 180), cum = [0], total = 0, i;
	for (i = 0; i < path.length - 1; i++) { total += distM(path[i], path[i + 1]); cum.push(total); }
	var best = { dist: Infinity, t: 0, side: 1 };
	for (i = 0; i < path.length - 1; i++) {
		var a = path[i], b = path[i + 1];
		var px = (p[1] - a[1]) * cos * 111320, py = (p[0] - a[0]) * 110540, bx = (b[1] - a[1]) * cos * 111320, by = (b[0] - a[0]) * 110540;
		var l2 = bx * bx + by * by; if (!l2) { continue; }
		var u = Math.max(0, Math.min(1, (px * bx + py * by) / l2));
		var dx = px - u * bx, dy = py - u * by, d = Math.sqrt(dx * dx + dy * dy);
		if (d < best.dist) { best = { dist: d, t: total ? (cum[i] + u * Math.sqrt(l2)) / total : 0, side: (bx * py - by * px) >= 0 ? 1 : -1 }; }
	}
	return best;
}
function bearingDeg(from, to) { var cos = Math.cos(from[0] * Math.PI / 180); return Math.atan2((to[1] - from[1]) * cos, to[0] - from[0]) * 180 / Math.PI; } // 0 = north, clockwise
/* road graph: nodes are the road layer's node ids when present, else snapped endpoint coordinates */
function roadGraph(segments) {
	var nodes = {}, edges = [], byId = {};
	function nid(id, pt) { var k = id != null ? 'n' + id : 'c' + pt[0].toFixed(5) + ',' + pt[1].toFixed(5); if (!nodes[k]) { nodes[k] = { k: k, ll: pt, edges: [] }; } return k; }
	segments.forEach(function (s, idx) {
		if (!s.path || s.path.length < 2) { return; }
		var e = { i: idx, seg: s, a: nid(s.fnode, s.path[0]), b: nid(s.tnode, s.path[s.path.length - 1]), len: pathLengthM(s.path) };
		if (e.a === e.b) { return; }
		edges.push(e); nodes[e.a].edges.push(e); nodes[e.b].edges.push(e); byId[s.id] = e;
	});
	return { nodes: nodes, edges: edges, byId: byId, keys: Object.keys(nodes) };
}
function dijkstra(G, src) { // O(V²): a few hundred nodes at most
	var dist = {}, done = {}, keys = G.keys, n, j;
	for (j = 0; j < keys.length; j++) { dist[keys[j]] = Infinity; }
	dist[src] = 0;
	for (n = 0; n < keys.length; n++) {
		var best = null, bd = Infinity;
		for (j = 0; j < keys.length; j++) { var k = keys[j]; if (!done[k] && dist[k] < bd) { bd = dist[k]; best = k; } }
		if (best === null) { break; }
		done[best] = 1;
		G.nodes[best].edges.forEach(function (e) { var o = e.a === best ? e.b : e.a, d2 = bd + e.len; if (d2 < dist[o]) { dist[o] = d2; } });
	}
	return dist;
}
/* faces of the road graph by the right-hand rule: the face to the right of directed edge e (dir 1 = path forward) */
function traceFaces(G) {
	var faceOf = {}, faces = [];
	function outBearing(e, from) { var p = e.seg.path, q = from === e.a ? p[1] : p[p.length - 2]; return bearingDeg(G.nodes[from].ll, q); }
	G.edges.forEach(function (e0) {
		[1, -1].forEach(function (dir0) {
			if (faceOf[e0.i + ':' + dir0] != null) { return; }
			var face = { id: faces.length, dedges: [] }, cur = e0, cdir = dir0, steps = 0;
			while (steps++ < 3000) {
				var k = cur.i + ':' + cdir;
				if (faceOf[k] != null) { break; }
				faceOf[k] = face.id; face.dedges.push({ e: cur, dir: cdir, from: cdir === 1 ? cur.a : cur.b, to: cdir === 1 ? cur.b : cur.a });
				var to = cdir === 1 ? cur.b : cur.a, back = outBearing(cur, to), bestE = null, bestAng = 361;
				G.nodes[to].edges.forEach(function (c) { // the sharpest right turn = smallest counter-clockwise angle from the way back
					var ang = (back - outBearing(c, to) + 360) % 360;
					if (c === cur && ang < 1e-6) { ang = 360; } // turn around only at a dead end
					if (ang < bestAng) { bestAng = ang; bestE = c; }
				});
				if (!bestE) { break; }
				cur = bestE; cdir = bestE.a === to ? 1 : -1;
			}
			faces.push(face);
		});
	});
	return { faceOf: faceOf, faces: faces };
}
/* The block planner: both sides of a street, then the next street ('street' style), or round the blocks in chunks. It is
   the street style, and what answers if the loop planner below ever fails. houses: [{k, lat, lng, seg, street,
   street_key}]; segments: road segments; opts {size, style, perHour, start}. Returns {walks: [{n, keys, count, est_min,
   streets, path}], walkOf, orderOf}. */
function planWalksBlocks(houses, segments, opts) {
	var size = Math.max(5, Math.min(500, +opts.size || 50)), perHour = Math.max(5, Math.min(300, +opts.perHour || 50)), style = opts.style === 'street' ? 'street' : 'loop';
	var G = roadGraph(segments || []);
	var units = {}, orphans = [];
	houses.forEach(function (h) {
		var e = h.seg != null ? G.byId[h.seg] : null;
		if (!e || h.lat == null) { orphans.push(h); return; }
		var pr = projectOnPath([h.lat, h.lng], e.seg.path);
		var uk = style === 'street' ? String(e.i) : e.i + ':' + (pr.side === -1 ? 1 : -1); // loop style: side -1 (right of forward) is the face of the forward direction
		if (!units[uk]) { units[uk] = { key: uk, e: e, side: pr.side, houses: [] }; }
		units[uk].houses.push({ h: h, t: pr.t });
	});
	var ukeys = Object.keys(units);
	var tour = []; // ordered list of {unit, dir}
	if (ukeys.length) {
		// starting point: the house nearest the first thing drawn, else the north-western house
		var start = opts.start, firstH = null, bestD = Infinity;
		houses.forEach(function (h) { if (h.lat == null) { return; } var d = start ? distM(start, [h.lat, h.lng]) : -(h.lat - h.lng); if (d < bestD) { bestD = d; firstH = h; } });
		var curNode = null;
		if (firstH && firstH.seg != null && G.byId[firstH.seg]) { var fe = G.byId[firstH.seg], pr0 = projectOnPath([firstH.lat, firstH.lng], fe.seg.path); curNode = pr0.t < 0.5 ? fe.a : fe.b; }
		else { curNode = G.keys[0]; }
		var visited = {};
		if (style === 'street') {
			while (tour.length < ukeys.length) {
				var dist = dijkstra(G, curNode), pick = null, pickCost = Infinity, pickDir = 1;
				ukeys.forEach(function (uk) {
					if (visited[uk]) { return; }
					var u = units[uk], da = dist[u.e.a], db = dist[u.e.b];
					if (!isFinite(da)) { da = distM(G.nodes[curNode].ll, G.nodes[u.e.a].ll) * 1.5; }
					if (!isFinite(db)) { db = distM(G.nodes[curNode].ll, G.nodes[u.e.b].ll) * 1.5; }
					var c = Math.min(da, db); if (c < pickCost) { pickCost = c; pick = u; pickDir = da <= db ? 1 : -1; }
				});
				visited[pick.key] = 1; tour.push({ unit: pick, dir: pickDir });
				curNode = pickDir === 1 ? pick.e.b : pick.e.a;
			}
		} else {
			var F = traceFaces(G), loops = {};
			ukeys.forEach(function (uk) { var u = units[uk], dir = +uk.split(':')[1], fid = F.faceOf[u.e.i + ':' + dir]; if (fid == null) { fid = 'x' + uk; } (loops[fid] = loops[fid] || { fid: fid, units: {} }).units[uk] = 1; });
			var loopIds = Object.keys(loops), doneLoops = {};
			while (Object.keys(doneLoops).length < loopIds.length) {
				var dist2 = dijkstra(G, curNode), bestL = null, bestC = Infinity, entryIdx = 0;
				loopIds.forEach(function (fid) {
					if (doneLoops[fid]) { return; }
					var face = F.faces[fid], seq = face ? face.dedges : [];
					if (!seq.length) { // unit without a face (isolated): treat as its own loop
						var u1 = units[Object.keys(loops[fid].units)[0]], d1 = Math.min(dist2[u1.e.a], dist2[u1.e.b]); if (!isFinite(d1)) { d1 = distM(G.nodes[curNode].ll, G.nodes[u1.e.a].ll) * 1.5; }
						if (d1 < bestC) { bestC = d1; bestL = fid; entryIdx = 0; }
						return;
					}
					seq.forEach(function (de, idx) { if (!loops[fid].units[de.e.i + ':' + de.dir]) { return; } var d3 = dist2[de.from]; if (!isFinite(d3)) { d3 = distM(G.nodes[curNode].ll, G.nodes[de.from].ll) * 1.5; } if (d3 < bestC) { bestC = d3; bestL = fid; entryIdx = idx; } });
				});
				doneLoops[bestL] = 1;
				var face2 = F.faces[bestL], seq2 = face2 ? face2.dedges : [];
				if (!seq2.length) { var u2 = units[Object.keys(loops[bestL].units)[0]]; tour.push({ unit: u2, dir: 1 }); curNode = u2.e.b; continue; }
				for (var s = 0; s < seq2.length; s++) { var de2 = seq2[(entryIdx + s) % seq2.length], uk2 = de2.e.i + ':' + de2.dir; if (loops[bestL].units[uk2]) { tour.push({ unit: units[uk2], dir: de2.dir }); } }
				curNode = seq2[(entryIdx + seq2.length - 1) % seq2.length].to;
			}
		}
	}
	// ordered houses per unit, then chunks of about `size` (balanced, cut at street/side boundaries)
	var total = houses.length - orphans.length, k = Math.max(1, Math.ceil(total / size));
	var ordered = tour.map(function (t) { return t.unit.houses.slice().sort(function (x, y) { return t.dir === 1 ? x.t - y.t : y.t - x.t; }).map(function (x) { return x.h; }); });
	function chunk(target) {
		var out = [], cur = { keys: [], count: 0 };
		function closeWalk() { if (cur.count) { out.push(cur); } cur = { keys: [], count: 0 }; }
		ordered.forEach(function (unitHouses) {
			var hs = unitHouses.slice();
			while (hs.length) {
				var room = size - cur.count;
				if (cur.count && (hs.length > room || (cur.count >= target * 0.85 && Math.abs(cur.count + hs.length - target) > Math.abs(cur.count - target)))) {
					if (hs.length > size) { var part = hs.splice(0, room); part.forEach(function (h) { cur.keys.push(h.k); }); cur.count += part.length; }
					closeWalk(); continue;
				}
				var take = hs.splice(0, Math.min(hs.length, size - cur.count));
				take.forEach(function (h) { cur.keys.push(h.k); }); cur.count += take.length;
				if (cur.count >= size) { closeWalk(); }
			}
		});
		closeWalk();
		return out;
	}
	function spread(ws) { var c = ws.map(function (w) { return w.count; }); return Math.max.apply(null, c) - Math.min.apply(null, c); }
	var walks = chunk(total / k);
	for (var pass = 0; pass < 3 && walks.length > 1; pass++) { // the unit sizes rarely pack exactly: re-aim at the number of walks we actually got
		var again = chunk(total / walks.length);
		if (again.length === walks.length && spread(again) < spread(walks)) { walks = again; } else { break; }
	}
	if (!walks.length) { walks.push({ keys: [], count: 0 }); }
	var byKey = {}; houses.forEach(function (h) { byKey[h.k] = h; });
	orphans.forEach(function (o) { // a house with no road nearby joins the walk of its nearest house
		var bw = walks[0], bi = -1, bd = Infinity;
		walks.forEach(function (w) { w.keys.forEach(function (key, idx) { var h = byKey[key]; if (h && h.lat != null && o.lat != null) { var d = distM([h.lat, h.lng], [o.lat, o.lng]); if (d < bd) { bd = d; bw = w; bi = idx; } } }); });
		bw.keys.splice(bi + 1, 0, o.k); bw.count++;
	});
	var walkOf = {}, orderOf = {};
	walks.forEach(function (w, i) {
		w.n = i + 1; w.est_min = Math.round(w.count / perHour * 60);
		var sc = {}; w.keys.forEach(function (key, idx) { walkOf[key] = w.n; orderOf[key] = idx; var h = byKey[key]; if (h) { sc[h.street] = (sc[h.street] || 0) + 1; } });
		w.streets = Object.keys(sc).sort(function (a, b) { return sc[b] - sc[a]; }).slice(0, 3);
		w.path = w.keys.map(function (key) { var h = byKey[key]; return h && h.lat != null ? [h.lat, h.lng] : null; }).filter(Boolean);
	});
	return { walks: walks, walkOf: walkOf, orderOf: orderOf, size: size, style: style, perHour: perHour };
}

/* ---------------------------------------------------------------------------------------------------------------------
   Park and loop: how a route is made so that a person on foot can walk it in one go. One planner for every app that plans
   walks; all of them reach it through planWalks().

   1. Busy roads are borders. The streets are split into cells by the busy roads: two halves of a side street that meet
      on a main road are in different cells, because they meet at a corner on the main road.
   2. Pieces. Each cell gets pieces of about `size` houses, grown together from seeds in the middle of their share
      (the smallest piece takes the nearest street it touches), then evened out. A quiet street's two sides stay in one
      piece; a busy road's two sides may go to different pieces.
   3. Each piece is one closed walk from a parking corner and back to it: every side with houses is one pass of its
      street; the parts of the piece are joined, and the corners left with an odd number of passes paired, by the shortest
      walks between them (a rural-postman heuristic), so the walk can be done in one go.
   4. The order, one side out and the other side back: at each corner the next pass is work before walking between, then
      the sharpest right turn, so the block stays on the walker's right; a U-turn only at a dead end. Each pass works the
      side on the walker's right, so a street is walked up one side and later back down the other.
   5. The drawing and the length follow the streets: each pass is offset 6 m to the side being worked, the walking
      between is its own kind of piece, and the length is the real walk, back to the car included.
   Private streets are planned like any street and flagged: there may be a gate.
   --------------------------------------------------------------------------------------------------------------------- */

/* A road that is hard to cross between corners. The server has already read the region's own road codes, or the open
   map's, into one closed list of kinds (ZDH_Geo), and says busy: 1 for a road the region counts as busy whatever its
   kind. Nothing known of a road: quiet. */
var BUSY_KINDS = { freeway: 1, highway: 1, major: 1, ramp: 1 };
function isBusy(seg) { return +seg.busy === 1 || (Object.prototype.hasOwnProperty.call(BUSY_KINDS, String(seg.kind)) && BUSY_KINDS[seg.kind] === 1); }
/* A private street: often behind a gate. */
function isPrivate(seg) { return seg.kind === 'private'; }

/* ---------------------------------------------------------------------------------------------------------------------
   What a street is like to walk. The business's own hub keeps each road segment's facts and Doorhangers puts them on the
   segment as `wf` (ZDH_Walk_Facts, turned to run the way the segment's path runs). They are weights, never settings: the
   walker sees a truer time, not a list of hills. THE RULES LIVE HERE, in one place:

     time       walking a segment takes wf.ta (forward) or wf.tb (back) times as long as on flat ground (Tobler's hiking
                function, worked out on the hub), between doors and between streets alike; and each house on a side whose
                ground is above or below the street (wf.cl left, wf.cr right) costs the climb to its door and back,
                over 18 m, by the same function (doorExtraS)
     size       a street's houses plus the houses its hills cost in time (at the walker's rate) are what a walk is cut
                by, so a hilly walk has fewer doors for the same minutes
     direction  the parking corner is the lowest of the quiet corners near the middle of a piece (1 m lower is worth
                15 m nearer the middle; a busy corner gains nothing by being low), so the loop climbs first and walks
                down to the car; a one-sided street steeper than 4 % is worked downhill where turning it round adds no
                walking between
     sidewalks  the walk between streets avoids a busy road known to have no sidewalk (twice its length)
     shops      and walks along a shopping centre's frontage only when it is clearly shorter (1.2 times its length)
     schools    (busyAt, for a caller that knows a route's day and hours) a school within 150 m makes a route unwelcome
                during its drop-off or pick-up on a school day; within 400 m, less welcome
     worship    a church within 150 m, less welcome in the hours it is busy
   A segment without `wf` (nothing is known of it, or the hub did not answer) is walked as if flat, with no schools.
   --------------------------------------------------------------------------------------------------------------------- */
var DOOR_M = 18;          // the hub measures the ground beside the street this far out: about a front path
var LOW_M = 15;           // parking: 1 m lower is worth this many metres nearer the middle of the piece
var DOWNHILL = 0.04;      // a one-sided street steeper than this (net) is worked downhill
function wfOf(seg) { var f = seg && seg.wf; return f && typeof f === 'object' ? f : null; }
function fnum(v, lo, hi) { return typeof v === 'number' && isFinite(v) && v >= lo && v <= hi ? v : null; }
function toblerMs(s) { return 6 * Math.exp(-3.5 * Math.abs(s + 0.05)) / 3.6; }
/* how much longer than flat ground it takes to walk a segment, forward (path first -> last) or back; 1 when not known */
function slowBy(seg, fwd) { var f = wfOf(seg); if (!f) { return 1; } var v = fnum(fwd ? f.ta : f.tb, 0.5, 5); return v == null ? 1 : v; }
/* the seconds one house on a side adds for the climb to its door and back (side +1 left, -1 right of forward) */
function doorExtraS(seg, side) {
	var f = wfOf(seg); if (!f) { return 0; }
	var c = fnum(side === 1 ? f.cl : f.cr, -50, 50); if (c == null) { return 0; }
	var g = Math.max(-0.5, Math.min(0.5, c / DOOR_M));
	return Math.max(0, DOOR_M / toblerMs(g) + DOOR_M / toblerMs(-g) - 2 * DOOR_M / toblerMs(0));
}
/* the metres a segment climbs net walking it forward (negative: down); null when not known */
function netClimb(seg, fwd) { var f = wfOf(seg); if (!f) { return null; } var r = fnum(f.rise, 0, 5000), d = fnum(f.fall, 0, 5000); if (r == null || d == null) { return null; } return fwd ? r - d : d - r; }
/* the height of a corner: the end of a segment there ([a, b] = path first, last) */
function endZ(seg, atStart) { var f = wfOf(seg); return f ? fnum(atStart ? f.z0 : f.z1, -500, 9000) : null; }
/* the seconds a lane's hills add (its walking against flat, and each house's door), walked forward or back */
function laneExtraS(e, fwd, side, houses, walkSpeed) {
	return e.len * (slowBy(e.seg, fwd) - 1) / walkSpeed + houses * doorExtraS(e.seg, side);
}
/* the walk between: what a step along a segment costs, by its kind, its hill, its sidewalks and its frontage */
function walkCost(e, from) {
	var s = e.seg, c = e.len * (s.gap ? 2 : isBusy(s) ? 1.3 : 1) * slowBy(s, from == null || from === e.a), f = wfOf(s);
	if (f && !s.gap) {
		if (f.sw === 0 && isBusy(s)) { c *= 2; }
		if (fnum(f.shop, 0, 30) != null) { c *= 1.2; }
	}
	return c;
}

/* School hours and days are the business's to state (its pack or Doorhangers' settings, as window.ZDH_WALK_RULES). These
   are only where a business starts: one wide drop-off and one wide pick-up for every level, minutes after midnight, on
   Monday to Friday. A day off nobody stated counts as a school day: the safe way round. */
var BELLS = {
	E: [[450, 540], [840, 960]],   // elementary: 7:30 to 9:00, 14:00 to 16:00
	M: [[450, 540], [840, 960]],   // middle
	H: [[450, 540], [840, 960]],   // high
	O: [[450, 540], [840, 960]]    // any other school
};
var WORSHIP = [{ weekday: 0, from: 480, to: 780 }];   // Sunday 8:00 to 13:00
function has(o, k) { return Object.prototype.hasOwnProperty.call(o, k); }
function windowsOf(list) { // [[from, to], ...] in minutes, the unreadable ones dropped
	return (Array.isArray(list) ? list : []).filter(function (w) { return Array.isArray(w) && w.length === 2 && fnum(w[0], 0, 1440) != null && fnum(w[1], 0, 1440) != null && w[0] < w[1]; });
}
/* What holds now: {weekdays: [1..5], closed: [rule, ...], hours: {E, M, H, O}, worship: [{weekday, from, to}]}. A level the
   business did not state keeps the starting hours; an empty list for a level says it has none. */
function rules() {
	var r = root.ZDH_WALK_RULES && typeof root.ZDH_WALK_RULES === 'object' ? root.ZDH_WALK_RULES : {}, h = r.hours && typeof r.hours === 'object' ? r.hours : {}, hours = {};
	Object.keys(BELLS).forEach(function (lv) { hours[lv] = has(h, lv) && Array.isArray(h[lv]) ? windowsOf(h[lv]) : BELLS[lv]; });
	return {
		weekdays: Array.isArray(r.weekdays) ? r.weekdays.filter(function (d) { return fnum(d, 0, 6) != null; }) : [1, 2, 3, 4, 5],
		closed: Array.isArray(r.closed) ? r.closed : [],
		hours: hours,
		worship: (Array.isArray(r.worship) ? r.worship : WORSHIP).filter(function (w) { return w && fnum(w.weekday, 0, 6) != null && windowsOf([[w.from, w.to]]).length; })
	};
}
var DAY_MS = 86400000;
function dayNo(y, mo, d) { return Math.round(Date.UTC(y, mo - 1, d) / DAY_MS); }
function dateOf(v) { // 'YYYY-MM-DD' -> {y, mo, d, n: day number, wd: 0 Sunday..6}, or null when it is not a day
	var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(v || '')); if (!m) { return null; }
	var y = +m[1], mo = +m[2], d = +m[3], t = new Date(Date.UTC(y, mo - 1, d));
	if (t.getUTCMonth() !== mo - 1 || t.getUTCDate() !== d) { return null; }
	return { y: y, mo: mo, d: d, n: dayNo(y, mo, d), wd: t.getUTCDay() };
}
/* Is a day one of a rule's days off? Three kinds of rule:
     {from: 'MM-DD', to: 'MM-DD'}                every year, over the new year too; or with years, once
     {date: 'MM-DD', observed: 1}                every year; observed: on a weekend it is kept on the Friday or the Monday
     {month, nth, weekday, before?, after?}      the nth weekday of a month (-1 = the last), with days before and after */
function offBy(rule, day) {
	if (!rule || typeof rule !== 'object') { return false; }
	var md = day.mo * 100 + day.d, a, b;
	if (rule.month) {
		var mo = +rule.month, nth = +rule.nth, wd = +rule.weekday, bef = Math.max(0, +rule.before || 0), aft = Math.max(0, +rule.after || 0);
		if (!(mo >= 1 && mo <= 12) || !(wd >= 0 && wd <= 6) || !nth) { return false; }
		return [day.y - 1, day.y, day.y + 1].some(function (y) {
			var n;
			if (nth > 0) { var first = new Date(Date.UTC(y, mo - 1, 1)).getUTCDay(); n = dayNo(y, mo, 1 + (wd - first + 7) % 7 + (nth - 1) * 7); if (new Date(n * DAY_MS).getUTCMonth() !== mo - 1) { return false; } }
			else { var dl = new Date(Date.UTC(y, mo, 0)).getUTCDate(), l = new Date(Date.UTC(y, mo - 1, dl)).getUTCDay(); n = dayNo(y, mo, dl - (l - wd + 7) % 7); }
			return day.n >= n - bef && day.n <= n + aft;
		});
	}
	if (rule.date) {
		var once = dateOf(rule.date); if (once) { return once.n === day.n; }
		a = /^(\d{2})-(\d{2})$/.exec(String(rule.date)); if (!a) { return false; }
		return [day.y - 1, day.y, day.y + 1].some(function (y) {
			var n = dayNo(y, +a[1], +a[2]), t = new Date(n * DAY_MS), w = t.getUTCDay();
			if (t.getUTCMonth() !== +a[1] - 1) { return false; } // 29 February, in a year without one
			return day.n === n || (!!rule.observed && ((w === 6 && day.n === n - 1) || (w === 0 && day.n === n + 1)));
		});
	}
	if (rule.from && rule.to) {
		a = dateOf(rule.from); b = dateOf(rule.to); if (a && b) { return day.n >= a.n && day.n <= b.n; }
		a = /^(\d{2})-(\d{2})$/.exec(String(rule.from)); b = /^(\d{2})-(\d{2})$/.exec(String(rule.to)); if (!a || !b) { return false; }
		var f = +a[1] * 100 + +a[2], t = +b[1] * 100 + +b[2];
		return f <= t ? md >= f && md <= t : md >= f || md <= t;
	}
	return false;
}
/* Is this day ('YYYY-MM-DD') a school day, by the rules in force? */
function schoolDay(date) {
	var day = dateOf(date), r = rules();
	return !!day && r.weekdays.indexOf(day.wd) !== -1 && !r.closed.some(function (x) { return offBy(x, day); });
}
/* A time of day (minutes after midnight) the way the business writes its times. */
function clock(min) {
	var h = Math.floor(min / 60) % 24, m = Math.round(min) % 60;
	try { return new Date(Date.UTC(2000, 0, 1, h, m)).toLocaleTimeString((root.zdzData && root.zdzData.locale) || undefined, { timeZone: 'UTC', hour: 'numeric', minute: '2-digit' }).replace(/[\u202f\u00a0]/g, ' '); }
	catch (e) { return (h < 10 ? '0' : '') + h + ':' + (m < 10 ? '0' : '') + m; }
}
/* What makes a set of segments busy in a window. when: {date: 'YYYY-MM-DD', from, to} (minutes after midnight).
   {school: {level, m, near: within 150 m, from, to, at: its start as a time of day} | null, church: true | false}: the
   nearest school whose drop-off or pick-up falls in the window. */
function busyAt(segs, when) {
	var out = { school: null, church: false };
	if (!when || !/^\d{4}-\d{2}-\d{2}$/.test(String(when.date || ''))) { return out; }
	var a = +when.from, b = +when.to; if (!isFinite(a) || !isFinite(b) || b <= a) { return out; }
	var day = dateOf(when.date); if (!day) { return out; }
	var R = rules(), school = schoolDay(when.date), best = null;
	var worship = R.worship.some(function (w) { return w.weekday === day.wd && w.from < b && w.to > a; });
	(segs || []).forEach(function (s) {
		var f = wfOf(s); if (!f) { return; }
		if (school && Array.isArray(f.schools)) {
			f.schools.forEach(function (x) {
				var lv = Array.isArray(x) ? x[0] : null, m = Array.isArray(x) ? fnum(x[1], 0, 400) : null;
				if (!has(R.hours, lv) || m == null) { return; }
				R.hours[lv].forEach(function (w) {
					if (w[0] < b && w[1] > a && (!best || m < best.m)) { best = { level: lv, m: m, near: m <= 150, from: w[0], to: w[1], at: clock(w[0]) }; }
				});
			});
		}
		if (worship && fnum(f.church, 0, 150) != null) { out.church = true; }
	});
	out.school = best;
	return out;
}

/* A road map leaves some streets unjoined (a private court, a street cut by the edge of the area). Each loose part is
   joined to the nearest corner of the biggest part by a straight "gap" link, so every house can be reached. A gap costs
   double, so it is walked only when nothing else reaches. Farther than 800 m is not one neighbourhood. */
function joinGaps(segments) {
	var G = roadGraph(segments), par = {};
	function f(x) { if (par[x] === undefined) { par[x] = x; } while (par[x] !== x) { par[x] = par[par[x]]; x = par[x]; } return x; }
	G.edges.forEach(function (e) { var ra = f(e.a), rb = f(e.b); if (ra !== rb) { par[ra] = rb; } });
	var comp = {}; G.keys.forEach(function (n) { var r = f(n); (comp[r] = comp[r] || []).push(n); });
	var cs = Object.keys(comp).map(function (r) { return comp[r]; }).sort(function (a, b) { return b.length - a.length; });
	if (cs.length < 2) { return segments; }
	var out = segments.slice(), main = cs[0], gid = 0;
	function idOf(k) { return k.charAt(0) === 'n' ? k.slice(1) : null; } // roadGraph keys a corner the map numbers as 'n' + its number
	cs.slice(1).forEach(function (c) {
		var best = null, bd = Infinity;
		c.forEach(function (n) { main.forEach(function (m) { var d = distM(G.nodes[n].ll, G.nodes[m].ll); if (d < bd) { bd = d; best = [n, m]; } }); });
		if (!best || bd > 800) { return; }
		var na = G.nodes[best[0]], nb = G.nodes[best[1]];
		out.push({ id: 'gap' + (gid++), name: '', path: [na.ll, nb.ll], fnode: idOf(na.k), tnode: idOf(nb.k), gap: true });
		main = main.concat(c);
	});
	return out;
}

/* Shortest walks from one corner or several (cost per edge), with the way back. A binary heap: a few thousand corners. */
function spFrom(G, srcs, costOf) {
	var dist = {}, prev = {}, heap = [];
	function push(d, k) { heap.push([d, k]); var i = heap.length - 1; while (i > 0) { var p = (i - 1) >> 1; if (heap[p][0] <= heap[i][0]) { break; } var t = heap[p]; heap[p] = heap[i]; heap[i] = t; i = p; } }
	function pop() {
		var top = heap[0], last = heap.pop();
		if (heap.length) { heap[0] = last; var i = 0; for (;;) { var l = 2 * i + 1, r = l + 1, m = i; if (l < heap.length && heap[l][0] < heap[m][0]) { m = l; } if (r < heap.length && heap[r][0] < heap[m][0]) { m = r; } if (m === i) { break; } var t = heap[m]; heap[m] = heap[i]; heap[i] = t; i = m; } }
		return top;
	}
	(Array.isArray(srcs) ? srcs : [srcs]).forEach(function (s) { dist[s] = 0; push(0, s); });
	while (heap.length) {
		var cur = pop(), d = cur[0], n = cur[1];
		if (d > dist[n]) { continue; }
		G.nodes[n].edges.forEach(function (e) {
			var o = e.a === n ? e.b : e.a, d2 = d + costOf(e, n);   // which way matters: a hill
			if (dist[o] === undefined || d2 < dist[o]) { dist[o] = d2; prev[o] = { e: e, from: n }; push(d2, o); }
		});
	}
	return { dist: dist, prev: prev, d: function (k) { return dist[k] === undefined ? Infinity : dist[k]; } };
}
function stepsTo(S, to) { // [{e, from, to}] from the nearest source to `to`
	var out = [], cur = to, guard = 0;
	while (S.prev[cur] && guard++ < 20000) { var p = S.prev[cur]; out.unshift({ e: p.e, from: p.from, to: cur }); cur = p.from; }
	return out;
}

/* The walk through every lane once, from the parking corner and back (Hierholzer on the one-way lanes), choosing at
   each corner by the walker's rules: a lane with houses before a walk between; the sharpest right turn, so the block
   stays on the right; back the way you came only at a dead end. */
function circuitFrom(G, out, start) {
	function outB(t) { var p = t.e.seg.path, q = t.from === t.e.a ? p[1] : p[p.length - 2]; return bearingDeg(G.nodes[t.from].ll, q); }
	function backB(t) { var p = t.e.seg.path, q = t.to === t.e.a ? p[1] : p[p.length - 2]; return bearingDeg(G.nodes[t.to].ll, q); }
	function pick(n, inT) {
		var cand = (out[n] || []).filter(function (t) { return !t.used; });
		if (!cand.length) { return null; }
		var back = inT ? backB(inT) : null;
		function score(t) {
			var s = t.kind === 'work' ? 0 : 1000;
			if (inT) {
				if (t.e === inT.e) { s += G.nodes[n].edges.length === 1 ? -500 : 400; } // a U-turn: only at a dead end
				else { s += (back - outB(t) + 360) % 360; } // 0 = straight back; small = a sharp right
			}
			return s;
		}
		cand.sort(function (x, y) { return score(x) - score(y) || x.id - y.id; });
		return cand[0];
	}
	var stack = [{ n: start, t: null }], circuit = [];
	while (stack.length) {
		var top = stack[stack.length - 1], t = pick(top.n, top.t);
		if (t) { t.used = true; stack.push({ n: t.to, t: t }); }
		else { var done = stack.pop(); if (done.t) { circuit.push(done.t); } }
	}
	circuit.reverse();
	return circuit;
}

/* A line moved m metres to its right (negative: left), for drawing a pass on the side being worked. */
function offsetLine(pts, m) {
	if (!m) { return pts; }
	return pts.map(function (p, i) {
		var a = pts[Math.max(0, i - 1)], b = pts[Math.min(pts.length - 1, i + 1)];
		var cos = Math.cos(p[0] * Math.PI / 180), dx = (b[1] - a[1]) * cos * 111320, dy = (b[0] - a[0]) * 110540, l = Math.sqrt(dx * dx + dy * dy) || 1;
		var rx = dy / l * m, ry = -dx / l * m;
		return [+(p[0] + ry / 110540).toFixed(6), +(p[1] + rx / (cos * 111320)).toFixed(6)];
	});
}

/* One piece walked as a closed loop. units: [{e, side, houses: [{h, t}]}].
   Each side with houses is a one-way lane, walked with its houses on the walker's right, so a street with houses on
   both sides is two lanes in opposite directions: up one side and back down the other, by construction.
   A side whose other side has no houses may be walked either way: it is turned round where that balances the corners.
   The corners left with more lanes in than out (or out than in) are joined by the shortest walks between them, and the
   parts of the piece by a walk there and back, so the walk can be done in one go and ends where it began.
   walkSpeed (m/s) is for the seconds its hills add. */
function loopOf(G, units, costOf, walkSpeed) {
	var A = [], out = {};
	function addA(e, from, kind, unit) { var t = { id: A.length, e: e, from: from, to: from === e.a ? e.b : e.a, kind: kind, unit: unit || null, used: false }; A.push(t); (out[from] = out[from] || []).push(t); return t; }
	var byEdge = {}; units.forEach(function (u) { (byEdge[u.e.i] = byEdge[u.e.i] || []).push(u); });
	var single = [];
	Object.keys(byEdge).sort(function (a, b) { return a - b; }).forEach(function (ei) {
		var us = byEdge[ei];
		us.forEach(function (u) {
			var from = u.side === -1 ? u.e.a : u.e.b; // side -1 is right of a->b
			var t = addA(u.e, from, 'work', u); if (us.length === 1) { single.push(t); }
		});
	});
	function bal() { var d = {}; A.forEach(function (t) { d[t.to] = (d[t.to] || 0) + 1; d[t.from] = (d[t.from] || 0) - 1; }); return d; } // in - out
	// a one-sided street turned round where that balances its two corners
	for (var pass = 0; pass < 3; pass++) {
		var d0 = bal(), flipped = 0;
		single.forEach(function (t) {
			var df = d0[t.from] || 0, dt = d0[t.to] || 0;
			if (Math.abs(df + 2) + Math.abs(dt - 2) < Math.abs(df) + Math.abs(dt)) {
				var f = t.from; out[f].splice(out[f].indexOf(t), 1); t.from = t.to; t.to = f; (out[t.from] = out[t.from] || []).push(t);
				d0[f] = df + 2; d0[t.from] = dt - 2; flipped++;
			}
		});
		if (!flipped) { break; }
	}
	// a one-sided street steeper than 4 % is worked downhill, turned round only where that adds no walking between (the
	// corners stay as balanced as they were), so a ring of one-sided streets is never broken into out-and-back walks for it
	var dH = bal();
	single.forEach(function (t) {
		var up = netClimb(t.e.seg, t.from === t.e.a); if (up == null || !(t.e.len > 0) || up / t.e.len <= DOWNHILL) { return; }
		var df = dH[t.from] || 0, dt = dH[t.to] || 0;
		if (Math.abs(df + 2) + Math.abs(dt - 2) <= Math.abs(df) + Math.abs(dt)) {
			var f = t.from; out[f].splice(out[f].indexOf(t), 1); t.from = t.to; t.to = f; (out[t.from] = out[t.from] || []).push(t);
			dH[f] = df + 2; dH[t.from] = dt - 2;
		}
	});
	// where to park: a corner of quiet streets near the middle of the piece, a real crossing if one is close
	var nodesIn = {}; A.forEach(function (t) { nodesIn[t.from] = true; nodesIn[t.to] = true; });
	var nk0 = Object.keys(nodesIn).sort(), mid = [0, 0];
	nk0.forEach(function (nk) { mid[0] += G.nodes[nk].ll[0]; mid[1] += G.nodes[nk].ll[1]; }); mid[0] /= nk0.length; mid[1] /= nk0.length;
	// the lowest of them, so the loop climbs first and walks down to the car (1 m lower is worth LOW_M m nearer the middle);
	// only when the height of most of the corners is known, a corner with no known height counting as the highest
	var zOf = {}, zk = 0;
	nk0.forEach(function (nk) {
		var zs = []; G.nodes[nk].edges.forEach(function (e) { var z = endZ(e.seg, e.a === nk); if (z != null) { zs.push(z); } });
		if (zs.length) { zOf[nk] = zs.reduce(function (x, y) { return x + y; }, 0) / zs.length; zk++; }
	});
	var zl = Infinity, zh = -Infinity; Object.keys(zOf).forEach(function (k) { zl = Math.min(zl, zOf[k]); zh = Math.max(zh, zOf[k]); });
	var useZ = zk >= Math.max(2, nk0.length / 2);
	var park = nk0[0], pd = Infinity;
	nk0.forEach(function (nk) {
		var es = G.nodes[nk].edges, quiet = es.every(function (e) { return !isBusy(e.seg) && !e.seg.gap; });
		var d = distM(mid, G.nodes[nk].ll) * (quiet ? 1 : 3) * (es.length >= 3 ? 1 : 1.5);
		if (useZ) { d += LOW_M * ((quiet && zOf[nk] != null ? zOf[nk] : zh) - zl); }   // a busy corner never wins by being low
		if (d < pd) { pd = d; park = nk; }
	});
	// join the parts of the piece: from everything joined so far, the shortest walk to the nearest part, there and back
	function parts() {
		var par = {}; function f(x) { while (par[x] !== x) { par[x] = par[par[x]]; x = par[x]; } return x; }
		Object.keys(nodesIn).forEach(function (n) { par[n] = n; });
		A.forEach(function (t) { var ra = f(t.from), rb = f(t.to); if (ra !== rb) { par[ra] = rb; } });
		var cs = {}; Object.keys(nodesIn).forEach(function (n) { var r = f(n); (cs[r] = cs[r] || []).push(n); });
		var list = Object.keys(cs).map(function (r) { return cs[r].sort(); });
		list.sort(function (a, b) { return (b.indexOf(park) !== -1) - (a.indexOf(park) !== -1) || b.length - a.length || (a[0] < b[0] ? -1 : 1); });
		return list;
	}
	var cs = parts(), guard = 0, unjoined = [];
	while (cs.length > 1 && guard++ < 500) {
		var S = spFrom(G, cs[0], costOf), best = null, bd = Infinity;
		for (var ci = 1; ci < cs.length; ci++) { cs[ci].forEach(function (m) { var d = S.d(m); if (d < bd) { bd = d; best = m; } }); }
		if (best === null || !isFinite(bd)) { unjoined = cs.slice(1); break; }
		var steps = stepsTo(S, best);
		steps.forEach(function (st) { addA(st.e, st.from, 'dead'); nodesIn[st.from] = true; nodesIn[st.to] = true; });
		steps.slice().reverse().forEach(function (st) { addA(st.e, st.to, 'dead'); });
		cs = parts();
	}
	if (unjoined.length) { // a part no street reaches: its lanes leave the circuit (the caller re-homes their houses)
		var drop = {}; unjoined.forEach(function (c) { c.forEach(function (n) { drop[n] = true; }); });
		A = A.filter(function (t) { return !drop[t.from]; });
		Object.keys(drop).forEach(function (n) { delete out[n]; delete nodesIn[n]; });
	}
	// balance the corners: from each with more lanes in than out, the shortest walk to one with more out than in
	var d1 = bal(), plus = [], minus = [];
	Object.keys(d1).sort().forEach(function (n) { var v = d1[n]; for (var i = 0; i < v; i++) { plus.push(n); } for (var j = 0; j < -v; j++) { minus.push(n); } });
	var SP = {}; plus.forEach(function (n) { if (!SP[n]) { SP[n] = spFrom(G, n, costOf); } });
	var dd = function (a, b) { return SP[a].d(b); };
	var pairs = [], left = minus.slice();
	plus.forEach(function (p) { var bi = 0, bv = Infinity; left.forEach(function (m, i) { var v = dd(p, m); if (v < bv) { bv = v; bi = i; } }); pairs.push([p, left.splice(bi, 1)[0]]); });
	for (var sw = 0; sw < 4; sw++) {
		var better = false;
		for (var x = 0; x < pairs.length; x++) { for (var y = x + 1; y < pairs.length; y++) {
			var px = pairs[x], py = pairs[y];
			if (dd(px[0], py[1]) + dd(py[0], px[1]) < dd(px[0], px[1]) + dd(py[0], py[1]) - 1e-6) { var tm = px[1]; px[1] = py[1]; py[1] = tm; better = true; }
		} }
		if (!better) { break; }
	}
	pairs.forEach(function (pr) { stepsTo(SP[pr[0]], pr[1]).forEach(function (st) { addA(st.e, st.from, 'dead'); }); });
	var circuit = circuitFrom(G, out, park);
	// the houses in walking order; each lane drawn 6 m to the side its houses are on
	var keys = [], pieces = [], passes = [], work = 0, dead = 0, priv = 0, done = {}, hill = 0, ws = walkSpeed || 1.25;
	circuit.forEach(function (t) {
		var e = t.e, fwd = t.from === e.a, pts = e.seg.path.slice(); if (!fwd) { pts.reverse(); }
		hill += laneExtraS(e, fwd, 0, 0, ws);   // every step's hill, work and between alike
		if (t.kind === 'work') {
			var u = t.unit, onRight = fwd ? u.side === -1 : u.side === 1;
			hill += u.houses.length * doorExtraS(e.seg, u.side);
			passes.push(keys.length);
			u.houses.slice().sort(function (x, y) { return fwd ? x.t - y.t : y.t - x.t; }).forEach(function (x) { if (!done[x.h.k]) { done[x.h.k] = true; keys.push(x.h.k); } });
			if (isPrivate(e.seg)) { priv += u.houses.length; }
			pieces.push({ kind: 'work', side: onRight ? 'right' : 'left', seg: e.seg.id, pts: offsetLine(pts, onRight ? 6 : -6) });
			work += e.len;
		} else {
			pieces.push({ kind: 'between', seg: e.seg.id, gap: !!e.seg.gap, pts: pts });
			dead += e.len;
		}
	});
	return { keys: keys, pieces: pieces, passes: passes, park: G.nodes[park].ll, len_m: Math.round(work + dead), work_m: Math.round(work), dead_m: Math.round(dead), private_houses: priv, hill_s: Math.max(0, Math.round(hill)) };
}

/* Park and loop. Same arguments as planWalks; also opts.routes (exactly N pieces) and opts.walkSpeed (m/s, 1.25). */
function planLoops(houses, segments, opts) {
	opts = opts || {};
	var size = Math.max(5, Math.min(500, +opts.size || 50)), perHour = Math.max(5, Math.min(300, +opts.perHour || 50)), walkSpeed = +opts.walkSpeed || 1.25;
	// a street on the map that may never have been built is walked only when a house is on it
	var onSeg = {}; houses.forEach(function (h) { if (h.seg != null) { onSeg[h.seg] = true; } });
	var G = roadGraph(joinGaps((segments || []).filter(function (s) { return s.kind !== 'unbuilt' || onSeg[s.id]; })));
	var costOf = walkCost;
	// 1. the sides of the streets with houses; a house on no known street waits for the end
	var units = {}, orphans = [];
	houses.forEach(function (h) {
		var e = h.seg != null ? G.byId[h.seg] : null;
		if (!e || h.lat == null) { orphans.push(h); return; }
		var pr = projectOnPath([h.lat, h.lng], e.seg.path), side = pr.side === -1 ? -1 : 1, uk = e.i + ':' + side;
		if (!units[uk]) { units[uk] = { key: uk, e: e, side: side, houses: [] }; }
		units[uk].houses.push({ h: h, t: pr.t });
	});
	// items: a quiet street's two sides travel together; a busy road's sides travel apart
	var items = {};
	Object.keys(units).sort().forEach(function (uk) {
		var u = units[uk], ik = isBusy(u.e.seg) ? uk : String(u.e.i);
		if (!items[ik]) { var p = u.e.seg.path; items[ik] = { key: ik, units: [], count: 0, e: u.e, mid: p[Math.floor(p.length / 2)] }; }
		// a street counts as its houses and the houses its hills cost in time at the walker's rate, so a hilly walk is cut
		// with fewer doors for the same minutes (the side's lane walked the way its houses are on the right)
		var extra = Math.max(0, laneExtraS(u.e, u.side === -1, u.side, u.houses.length, walkSpeed)) * perHour / 3600;
		items[ik].units.push(u); items[ik].count += u.houses.length + extra;
	});
	var ikeys = Object.keys(items).sort();
	ikeys.forEach(function (ik) { var la = 0, ln = 0, n = 0; items[ik].units.forEach(function (u) { u.houses.forEach(function (x) { la += x.h.lat; ln += x.h.lng; n++; }); }); items[ik].hc = [la / n, ln / n]; }); // where its houses are
	var total = ikeys.reduce(function (a, ik) { return a + items[ik].count; }, 0);
	var k = opts.routes ? Math.max(1, +opts.routes) : Math.max(1, Math.ceil(total / size));
	// 2. cells: quiet streets join only at corners that are not on a busy road
	var par = {}; function f(x) { if (par[x] === undefined) { par[x] = x; } while (par[x] !== x) { par[x] = par[par[x]]; x = par[x]; } return x; }
	G.keys.forEach(function (nk) {
		var es = G.nodes[nk].edges; if (es.some(function (e) { return isBusy(e.seg); })) { return; }
		for (var q = 1; q < es.length; q++) { var ra = f(es[0].i), rb = f(es[q].i); if (ra !== rb) { par[ra] = rb; } }
	});
	var cells = {};
	ikeys.forEach(function (ik) {
		var it = items[ik], ck;
		if (!isBusy(it.e.seg)) { ck = 'c' + f(it.e.i); }
		else { // a busy road's side goes with the quiet street nearest its houses
			var hs = it.units[0].houses, c = [0, 0]; hs.forEach(function (x) { c[0] += x.h.lat; c[1] += x.h.lng; }); c[0] /= hs.length; c[1] /= hs.length;
			var best = null, bd = Infinity;
			ikeys.forEach(function (jk) { if (isBusy(items[jk].e.seg)) { return; } var d = distM(c, items[jk].mid); if (d < bd) { bd = d; best = jk; } });
			ck = best ? 'c' + f(items[best].e.i) : 'b' + ik;
		}
		(cells[ck] = cells[ck] || { items: [], count: 0 }).items.push(ik); cells[ck].count += it.count;
	});
	function nearestCell(ck, keys) { // the other cell whose street is nearest one of ck's
		var to = null, td = Infinity;
		keys.forEach(function (ok) { if (ok === ck) { return; } cells[ok].items.forEach(function (jk) { cells[ck].items.forEach(function (ik) { var d = distM(items[ik].mid, items[jk].mid); if (d < td || (d === td && ok < to)) { td = d; to = ok; } }); }); });
		return to;
	}
	function merge(from, to) { cells[to].items = cells[to].items.concat(cells[from].items); cells[to].count += cells[from].count; delete cells[from]; }
	var cks = Object.keys(cells).sort();
	// a cell too small for a walk of its own joins its nearest neighbour; never more cells than walks
	cks.slice().sort(function (a, b) { return cells[a].count - cells[b].count || (a < b ? -1 : 1); }).forEach(function (ck) {
		var keysNow = Object.keys(cells).sort();
		if (!cells[ck] || keysNow.length < 2 || cells[ck].count >= size * 0.4) { return; }
		var to = nearestCell(ck, keysNow); if (to) { merge(ck, to); }
	});
	cks = Object.keys(cells).sort();
	while (cks.length > k) {
		cks.sort(function (a, b) { return cells[a].count - cells[b].count || (a < b ? -1 : 1); });
		var to2 = nearestCell(cks[0], cks); if (!to2) { break; } merge(cks[0], to2); cks = Object.keys(cells).sort();
	}
	// streets that meet only through a short quiet street with no houses on it (under 150 m) are still neighbours when
	// the pieces grow
	var hasItem = {}; ikeys.forEach(function (ik) { hasItem[items[ik].e.i] = true; });
	var hop = {}; // a corner -> the corners one such street away (one hop only: a chain of them would make every street everyone's neighbour)
	G.edges.forEach(function (e) { if (!hasItem[e.i] && !isBusy(e.seg) && !e.seg.gap && e.len < 150) { (hop[e.a] = hop[e.a] || []).push(e.b); (hop[e.b] = hop[e.b] || []).push(e.a); } });
	// 3. pieces in each cell
	var piece = {}, pieceN = 0, kLeft = k, cellOfItem = {};
	cks.sort(function (a, b) { return cells[b].count - cells[a].count || (a < b ? -1 : 1); }).forEach(function (ck, ci) {
		var c = cells[ck], kc;
		if (opts.routes) { kc = ci === cks.length - 1 ? kLeft : Math.round(k * c.count / total); kc = Math.max(1, Math.min(kc, kLeft - (cks.length - 1 - ci))); }
		else { kc = Math.max(1, Math.ceil(c.count / size)); }
		kc = Math.max(1, Math.min(kc, c.items.length)); kLeft -= kc;
		c.items.sort();
		// the size is a ceiling (a caller may size a walk by the time asked for). The cell is cut once; a walk of more than
		// one street that is still over the size is cut again on its own streets, because cutting the whole cell again would
		// make every other walk smaller. A street with more houses than the size is never split (its two sides are one lane
		// each), so only such a street can make a walk bigger.
		var res = cutCell(c, kc), groups = groupsOf(res);
		if (!opts.routes) { groups = [].concat.apply([], groups.map(function (g) { return splitOver(g, 0); })); }
		groups.forEach(function (g) { g.forEach(function (ik) { piece[ik] = pieceN; cellOfItem[ik] = ck; }); pieceN++; });
	});
	function groupsOf(res) { var by = {}; res.assign.forEach(function (pr) { if (pr[1] !== undefined) { (by[pr[1]] = by[pr[1]] || []).push(pr[0]); } }); return Object.keys(by).map(function (k) { return by[k]; }).filter(function (g) { return g.length; }); }
	function countOf(g) { return g.reduce(function (a, ik) { return a + items[ik].count; }, 0); }
	function splitOver(g, depth) {
		var n = countOf(g);
		if (n <= size || g.length < 2 || depth >= 4) { return [g]; }
		var sub = cutCell({ items: g.slice().sort(), count: n }, Math.min(g.length, Math.ceil(n / size)));
		return [].concat.apply([], groupsOf(sub).map(function (x) { return splitOver(x, depth + 1); }));
	}
	// fuller walks: a walk under 0.6 x size joins a walk it touches when the two fit within the size, the fullest result
	// first. Touching includes meeting at a corner on a busy road, so a remainder may cross a busy road at a corner; whole
	// walks never do, and nothing walks along one without houses on it.
	if (!opts.routes && pieceN > 1) {
		var pItems = {}, pCnt = {}, byNodeAll = {};
		ikeys.forEach(function (ik) { if (piece[ik] !== undefined) { (pItems[piece[ik]] = pItems[piece[ik]] || []).push(ik); } [items[ik].e.a, items[ik].e.b].forEach(function (nd) { (byNodeAll[nd] = byNodeAll[nd] || []).push(ik); }); });
		Object.keys(pItems).forEach(function (pk) { pCnt[pk] = countOf(pItems[pk]); });
		var touching = function (pk) {
			var out = {};
			pItems[pk].forEach(function (ik) { [items[ik].e.a, items[ik].e.b].forEach(function (nd) { [nd].concat(hop[nd] || []).forEach(function (m) { (byNodeAll[m] || []).forEach(function (jk) { var q = piece[jk]; if (q !== undefined && String(q) !== String(pk)) { out[q] = true; } }); }); }); });
			return Object.keys(out);
		};
		// full walks first: the fullest walk not yet full takes border streets from walks it touches in the same cell,
		// nearest its middle first, while it stays within the size; what that leaves smaller joins a neighbour in the merge
		// below
		var full = {}, nbrItems = function (ik) { var out = []; [items[ik].e.a, items[ik].e.b].forEach(function (nd) { [nd].concat(hop[nd] || []).forEach(function (m) { (byNodeAll[m] || []).forEach(function (jk) { if (jk !== ik) { out.push(jk); } }); }); }); return out; };
		// a walk that gives a street away stays in one piece
		var inOne = function (list) {
			if (list.length < 2) { return true; }
			var set = {}, seen = {}, todo = [list[0]], n = 0; list.forEach(function (x) { set[x] = true; }); seen[list[0]] = true;
			while (todo.length) { var x = todo.pop(); n++; nbrItems(x).forEach(function (y) { if (set[y] && !seen[y]) { seen[y] = true; todo.push(y); } }); }
			return n === list.length;
		};
		for (var fl = 0; fl < 400; fl++) {
			var tgt = null, tv = -1;
			Object.keys(pItems).forEach(function (pk) { if (!full[pk] && pCnt[pk] < size && pCnt[pk] > tv) { tv = pCnt[pk]; tgt = pk; } });
			if (tgt === null) { break; }
			var la = 0, ln = 0; pItems[tgt].forEach(function (ik) { la += items[ik].hc[0]; ln += items[ik].hc[1]; }); var mid = [la / pItems[tgt].length, ln / pItems[tgt].length];
			for (var take = 0; take < 200; take++) {
				var fc = [], seenC = {};
				pItems[tgt].forEach(function (ik) { nbrItems(ik).forEach(function (jk) { var q = piece[jk]; if (seenC[jk] || q === undefined || String(q) === String(tgt) || full[q] || cellOfItem[jk] !== cellOfItem[ik] || pCnt[tgt] + items[jk].count > size || pItems[q].length < 2) { return; } seenC[jk] = true; fc.push(jk); }); });
				fc.sort(function (x, y) { return distM(mid, items[x].hc) - distM(mid, items[y].hc) || (x < y ? -1 : 1); });
				var best = null;
				for (var fi = 0; fi < fc.length && best === null; fi++) { var fq = String(piece[fc[fi]]); if (inOne(pItems[fq].filter(function (x) { return x !== fc[fi]; }))) { best = fc[fi]; } }
				if (best === null) { break; }
				var from = String(piece[best]);
				pItems[from] = pItems[from].filter(function (x) { return x !== best; }); pCnt[from] -= items[best].count;
				piece[best] = +tgt; pItems[tgt].push(best); pCnt[tgt] += items[best].count;
			}
			full[tgt] = true;
		}
		var stuck = {};
		for (var mg = 0; mg < 5000; mg++) {
			var small = null, sv = Infinity;
			Object.keys(pItems).forEach(function (pk) { if (!stuck[pk] && pCnt[pk] < size * 0.6 && pCnt[pk] < sv) { sv = pCnt[pk]; small = pk; } });
			if (small === null) { break; }
			var into = null, iv = -1;
			touching(small).forEach(function (q) { var t = pCnt[q] + pCnt[small]; if (t <= size && t > iv) { iv = t; into = q; } });
			if (into === null) { // touches no walk with room: the nearest walk in its cell by the walk between them along streets
				// with no houses, when that walk there and back is short for the houses it adds (20 m each way a house, at most 500 m)
				var sck = cellOfItem[pItems[small][0]], lim = Math.min(500, pCnt[small] * 20), wd = {}, todo = [], nd = Infinity;
				pItems[small].forEach(function (ik) { [items[ik].e.a, items[ik].e.b].forEach(function (n0) { wd[n0] = 0; todo.push(n0); }); });
				while (todo.length) {
					var n1 = todo.shift();
					G.nodes[n1].edges.forEach(function (e) { if (e.seg && e.seg.gap) { return; } var o = e.a === n1 ? e.b : e.a, d2 = wd[n1] + e.len; if (d2 <= lim && (wd[o] === undefined || d2 < wd[o])) { wd[o] = d2; todo.push(o); } });
				}
				Object.keys(pItems).forEach(function (q) {
					if (q === small || pCnt[q] + pCnt[small] > size || !pItems[q].some(function (jk) { return cellOfItem[jk] === sck; })) { return; }
					pItems[q].forEach(function (jk) { [items[jk].e.a, items[jk].e.b].forEach(function (n2) { if (wd[n2] !== undefined && wd[n2] < nd) { nd = wd[n2]; into = q; } }); });
				});
			}
			if (into === null) { stuck[small] = true; continue; }
			pItems[small].forEach(function (ik) { piece[ik] = +into; });
			pItems[into] = pItems[into].concat(pItems[small]); pCnt[into] += pCnt[small]; delete pItems[small]; delete pCnt[small];
		}
		// a walk still under 0.6 x size that could not join anyone takes border streets from the walks it touches, nearest its
		// middle first, while each giver keeps at least 0.6 x size and stays in one piece and the taker stays within the size
		Object.keys(pItems).sort(function (x, y) { return pCnt[x] - pCnt[y]; }).forEach(function (lo) {
			if (!pItems[lo] || pCnt[lo] >= size * 0.6) { return; }
			for (var lt = 0; lt < 200 && pCnt[lo] < size * 0.6; lt++) {
				var la2 = 0, ln2 = 0; pItems[lo].forEach(function (ik) { la2 += items[ik].hc[0]; ln2 += items[ik].hc[1]; }); var mid2 = [la2 / pItems[lo].length, ln2 / pItems[lo].length];
				var cands = [];
				pItems[lo].forEach(function (ik) { nbrItems(ik).forEach(function (jk) { var q = piece[jk]; if (q === undefined || String(q) === String(lo) || cellOfItem[jk] !== cellOfItem[ik] || pCnt[lo] + items[jk].count > size || pCnt[q] - items[jk].count < size * 0.6) { return; } cands.push(jk); }); });
				cands.sort(function (x, y) { return distM(items[x].hc, mid2) - distM(items[y].hc, mid2); });
				var got = null;
				for (var ci = 0; ci < cands.length && got === null; ci++) { var jk = cands[ci], q = String(piece[jk]); if (String(piece[jk]) !== String(lo) && inOne(pItems[q].filter(function (x) { return x !== jk; }))) { got = jk; } }
				if (got === null) { break; }
				var gq = String(piece[got]);
				pItems[gq] = pItems[gq].filter(function (x) { return x !== got; }); pCnt[gq] -= items[got].count;
				piece[got] = +lo; pItems[lo].push(got); pCnt[lo] += items[got].count;
			}
		});
	}
	function cutCell(c, kc) {
		var piece = {}, pieceN = 0;
		// seeds: the street nearest the start (else the north-west one), then the farthest from those chosen, then each
		// moved to the middle of what it gathers (three rounds, by houses)
		var seeds = [], first = null, bd0 = Infinity;
		c.items.forEach(function (ik) { var d = opts.start ? distM(opts.start, items[ik].mid) : -items[ik].mid[0] + items[ik].mid[1]; if (d < bd0) { bd0 = d; first = ik; } });
		seeds.push(first);
		var isSeed = {}, minD = {}; isSeed[first] = true; // farthest-point seeds, each street's distance to its nearest seed kept as they are added
		c.items.forEach(function (ik) { minD[ik] = distM(items[first].mid, items[ik].mid); });
		while (seeds.length < kc) {
			var far = null, fd = -1;
			c.items.forEach(function (ik) { if (!isSeed[ik] && minD[ik] > fd) { fd = minD[ik]; far = ik; } });
			if (!far) { break; } seeds.push(far); isSeed[far] = true;
			c.items.forEach(function (ik) { var d = distM(items[far].mid, items[ik].mid); if (d < minD[ik]) { minD[ik] = d; } });
		}
		for (var round = 0; round < 3 && seeds.length > 1; round++) { // each seed moved to the street nearest the middle of what it gathers
			var sum = seeds.map(function () { return [0, 0, 0]; }), members = seeds.map(function () { return []; });
			c.items.forEach(function (ik) { var bi = 0, bv = Infinity; seeds.forEach(function (sd, si) { var d = distM(items[sd].mid, items[ik].mid); if (d < bv) { bv = d; bi = si; } }); var w = items[ik].count; sum[bi][0] += items[ik].mid[0] * w; sum[bi][1] += items[ik].mid[1] * w; sum[bi][2] += w; members[bi].push(ik); });
			var taken = {}; seeds.forEach(function (sd) { taken[sd] = true; });
			seeds = seeds.map(function (sd, si) {
				if (!sum[si][2]) { return sd; }
				var m = [sum[si][0] / sum[si][2], sum[si][1] / sum[si][2]], nb = sd, nv = distM(m, items[sd].mid);
				members[si].forEach(function (ik) { if (taken[ik]) { return; } var d = distM(m, items[ik].mid); if (d < nv) { nv = d; nb = ik; } });
				if (nb !== sd) { delete taken[sd]; taken[nb] = true; }
				return nb;
			});
		}
		// grow together: the smallest piece takes the nearest street it touches
		var byNode = {}; c.items.forEach(function (ik) { [items[ik].e.a, items[ik].e.b].forEach(function (n) { (byNode[n] = byNode[n] || []).push(ik); }); });
		var nbr = {}; // each street's neighbours in the cell: streets meeting it at a corner, or one short empty street away
		c.items.forEach(function (ik) {
			var seen = {}, out = [];
			[items[ik].e.a, items[ik].e.b].forEach(function (n) { [n].concat(hop[n] || []).forEach(function (m) { (byNode[m] || []).forEach(function (jk) { if (jk !== ik && !seen[jk]) { seen[jk] = true; out.push(jk); } }); }); });
			nbr[ik] = out;
		});
		var pid = seeds.map(function () { return pieceN++; }), cnt = seeds.map(function () { return 0; }), front = seeds.map(function () { return {}; });
		function take(si, ik) { piece[ik] = pid[si]; cnt[si] += items[ik].count; [0].forEach(function () { nbr[ik].forEach(function (jk) { if (piece[jk] === undefined) { front[si][jk] = true; } }); }); }
		seeds.forEach(function (s, si) { if (piece[s] === undefined) { take(si, s); } });
		var left = c.items.filter(function (ik) { return piece[ik] === undefined; }).length, guard = 0;
		while (left > 0 && guard++ < 200000) {
			var order = cnt.map(function (v, si) { return si; }).sort(function (a, b) { return cnt[a] - cnt[b] || a - b; }), moved = false;
			for (var oi = 0; oi < order.length && !moved; oi++) {
				var si = order[oi], best = null, bd = Infinity, ctr = items[seeds[si]].mid;
				Object.keys(front[si]).sort().forEach(function (jk) { if (piece[jk] !== undefined) { delete front[si][jk]; return; } var d = distM(ctr, items[jk].mid); if (d < bd) { bd = d; best = jk; } });
				if (best) { take(si, best); left--; moved = true; } // a piece hemmed in by the others stops growing
			}
			if (!moved) { // a street no piece touches: it joins the piece of the nearest street already taken, one at a time
				var bi2 = -1, bj = null, bv2 = Infinity;
				c.items.forEach(function (ik) { if (piece[ik] !== undefined) { return; } c.items.forEach(function (jk) { if (piece[jk] === undefined) { return; } var d = distM(items[ik].mid, items[jk].mid); if (d < bv2) { bv2 = d; bj = ik; bi2 = pid.indexOf(piece[jk]); } }); });
				if (bj === null) { break; } take(bi2, bj); left--;
			}
		}
		// even out: a piece over 15 % above the cell's average (or over the size) hands a street on its border to a
		// smaller neighbour
		var target = c.count / seeds.length, cap = opts.routes ? target * 1.15 : Math.min(target * 1.15, size);
		var room = opts.routes ? cap : size; // a piece may take a street while it stays within this
		function borderMoves(from) { // [item, to] for each street of piece `from` that touches another piece
			var out = [];
			c.items.forEach(function (ik) {
				if (piece[ik] !== pid[from]) { return; }
				[0].forEach(function () { nbr[ik].forEach(function (jk) { var to = pid.indexOf(piece[jk]); if (to >= 0 && to !== from) { out.push([ik, to]); } }); });
			});
			return out;
		}
		function moveTo(ik, from, to) { piece[ik] = pid[to]; cnt[from] -= items[ik].count; cnt[to] += items[ik].count; }
		for (var bal = 0; bal < 600; bal++) {
			var big = cnt.indexOf(Math.max.apply(null, cnt)); if (cnt[big] <= cap) { break; }
			var mv = null, mvD = Infinity;
			// a street on its border to a neighbour with room for it (nearest that neighbour's middle)
			borderMoves(big).forEach(function (m) { var ik = m[0], to = m[1]; if (cnt[to] + items[ik].count > room || cnt[to] + items[ik].count >= cnt[big]) { return; } var d = distM(items[seeds[to]].mid, items[ik].mid); if (d < mvD) { mvD = d; mv = m; } });
			if (mv) { moveTo(mv[0], big, mv[1]); continue; }
			// else a full neighbour first passes one of its own border streets on to a piece with room (a chain of two)
			var chain = null, chD = Infinity;
			borderMoves(big).forEach(function (m) { var nb = m[1]; borderMoves(nb).forEach(function (m2) { var ik2 = m2[0], to2 = m2[1]; if (to2 === big || cnt[to2] + items[ik2].count > room) { return; } var d = distM(items[seeds[to2]].mid, items[ik2].mid); if (d < chD) { chD = d; chain = [ik2, nb, to2]; } }); });
			if (!chain) { break; }
			moveTo(chain[0], chain[1], chain[2]);
		}
		// a piece under 0.4 x size joins the touching piece with the fewest houses, when that stays within the size (no
		// walk of one house with its own parking, Start and Finish)
		if (!opts.routes) {
			for (var fold = 0; fold < 200; fold++) {
				var tiny = -1, tv = Infinity;
				cnt.forEach(function (v, si) { if (v > 0 && v < size * 0.4 && v < tv) { tv = v; tiny = si; } });
				if (tiny < 0) { break; }
				var into = -1, iv = Infinity;
				c.items.forEach(function (ik) { if (piece[ik] !== pid[tiny]) { return; } [0].forEach(function () { nbr[ik].forEach(function (jk) { var to = pid.indexOf(piece[jk]); if (to >= 0 && to !== tiny && cnt[to] + cnt[tiny] <= size && cnt[to] < iv) { iv = cnt[to]; into = to; } }); }); });
				if (into < 0) { // nothing touching has room within the size: a very small piece (under 0.15 x size) joins a piece whose houses are within 400 m, the one with the fewest houses, up to 1.15 x size
					var mineIt = c.items.filter(function (ik) { return piece[ik] === pid[tiny]; });
					c.items.forEach(function (jk) { var to = pid.indexOf(piece[jk]); if (to < 0 || to === tiny || cnt[to] <= 0 || cnt[tiny] >= size * 0.15 || cnt[to] + cnt[tiny] > size * 1.15) { return; } var near = mineIt.some(function (ik) { return distM(items[ik].hc, items[jk].hc) < 400; }); if (near && cnt[to] < iv) { iv = cnt[to]; into = to; } });
				}
				if (into < 0) { cnt[tiny] = -cnt[tiny]; continue; } // nothing near has room: it stays (marked so it is not tried again)
				c.items.forEach(function (ik) { if (piece[ik] === pid[tiny]) { piece[ik] = pid[into]; } });
				cnt[into] += cnt[tiny]; cnt[tiny] = 0;
			}
			cnt = cnt.map(function (v) { return Math.abs(v); });
		}
		var nItems = cnt.map(function () { return 0; }); c.items.forEach(function (ik) { var si = pid.indexOf(piece[ik]); if (si >= 0) { nItems[si]++; } });
		var overBy = 0; cnt.forEach(function (v, si) { if (v > size && nItems[si] > 1) { overBy += v - size; } });
		return { cnt: cnt, overMulti: overBy > 0, overBy: overBy, assign: c.items.map(function (ik) { return [ik, piece[ik]]; }) };
	}
	// 4. a loop for each piece; houses the loop could not reach wait with the orphans
	var byKey = {}; houses.forEach(function (h) { byKey[h.k] = h; });
	var walks = [];
	for (var pi = 0; pi < pieceN; pi++) {
		var mine = [];
		ikeys.forEach(function (ik) { if (piece[ik] === pi) { items[ik].units.forEach(function (u) { mine.push(u); }); } });
		if (!mine.length) { continue; }
		var lp = loopOf(G, mine, costOf, walkSpeed), got = {};
		lp.keys.forEach(function (key) { got[key] = true; });
		mine.forEach(function (u) { u.houses.forEach(function (x) { if (!got[x.h.k]) { orphans.push(x.h); } }); });
		if (lp.keys.length) { walks.push(lp); }
	}
	if (!walks.length) { walks.push({ keys: [], pieces: [], passes: [], park: null, len_m: 0, work_m: 0, dead_m: 0, private_houses: 0, hill_s: 0 }); }
	orphans.forEach(function (o) { // a house with no street it can be reached by joins the walk of its nearest house
		var bw = walks[0], bi = -1, bd = Infinity;
		walks.forEach(function (w) { w.keys.forEach(function (key, idx) { var h = byKey[key]; if (h && h.lat != null && o.lat != null) { var d = distM([h.lat, h.lng], [o.lat, o.lng]); if (d < bd) { bd = d; bw = w; bi = idx; } } }); });
		bw.keys.splice(bi + 1, 0, o.k);
		bw.passes = bw.passes.map(function (p) { return p > bi ? p + 1 : p; });
	});
	var walkOf = {}, orderOf = {};
	walks.forEach(function (w, i) {
		w.n = i + 1; w.count = w.keys.length;
		w.est_min = Math.round(w.count / perHour * 60 + w.dead_m / walkSpeed / 60 + (w.hill_s || 0) / 60);
		w.private = w.private_houses > 0;
		var sc = {}; w.keys.forEach(function (key, idx) { walkOf[key] = w.n; orderOf[key] = idx; var h = byKey[key]; if (h) { sc[h.street] = (sc[h.street] || 0) + 1; } });
		w.streets = Object.keys(sc).sort(function (a, b) { return sc[b] - sc[a] || (a < b ? -1 : 1); }).slice(0, 3);
		var path = []; w.pieces.forEach(function (p) { p.pts.forEach(function (pt) { path.push(pt); }); });
		w.path = path.length ? path : w.keys.map(function (key) { var h = byKey[key]; return h && h.lat != null ? [h.lat, h.lng] : null; }).filter(Boolean);
	});
	return { walks: walks, walkOf: walkOf, orderOf: orderOf, size: size, style: 'loop', perHour: perHour, v: 2 };
}

/* The line along the streets through houses already in walking order: for the walk map and the Route
   Planner, so a route is never drawn as straight lines over back yards. Between two houses on the same street segment,
   along it; else out of the first one's segment, the shortest walk between, and into the next one's. Where the streets
   given do not join, a straight line (kind 'gap'). hs: [{lat, lng, seg}]; returns {pieces: [{kind: 'walk'|'gap', pts}],
   len_m}. */
function subPath(path, t0, t1) { // the points of a path between two fractions of its length, in that direction
	var cum = [0], i; for (i = 1; i < path.length; i++) { cum.push(cum[i - 1] + distM(path[i - 1], path[i])); }
	var L = cum[cum.length - 1] || 1;
	function at(t) { var d = Math.max(0, Math.min(1, t)) * L; for (var j = 1; j < path.length; j++) { if (cum[j] >= d) { var seg = cum[j] - cum[j - 1] || 1, u = (d - cum[j - 1]) / seg; return [path[j - 1][0] + (path[j][0] - path[j - 1][0]) * u, path[j - 1][1] + (path[j][1] - path[j - 1][1]) * u]; } } return path[path.length - 1]; }
	var lo = Math.min(t0, t1), hi = Math.max(t0, t1), out = [at(lo)];
	for (i = 1; i < path.length - 1; i++) { var f = cum[i] / L; if (f > lo && f < hi) { out.push(path[i]); } }
	out.push(at(hi));
	if (t0 > t1) { out.reverse(); }
	return out;
}
function pathThrough(hs, segments) {
	var G = roadGraph(joinGaps(segments || [])), pieces = [], len = 0, cur = null;
	var costOf = function (e) { return e.len * (e.seg.gap ? 2 : 1); };
	function put(kind, pts) {
		if (!pts || pts.length < 2) { return; }
		for (var i = 1; i < pts.length; i++) { len += distM(pts[i - 1], pts[i]); }
		if (cur && cur.kind === kind) { cur.pts = cur.pts.concat(pts.slice(1)); } else { cur = { kind: kind, pts: pts.slice() }; pieces.push(cur); }
	}
	var feet = hs.map(function (h) {
		var e = h.seg != null ? G.byId[h.seg] : null, pt = [+h.lat, +h.lng];
		if (!e) { return { e: null, pt: pt }; }
		var pr = projectOnPath(pt, e.seg.path);
		return { e: e, t: pr.t, pt: subPath(e.seg.path, pr.t, pr.t)[0] };
	});
	var cache = {};
	function sp(n) { return cache[n] || (cache[n] = spFrom(G, n, costOf)); }
	for (var i = 1; i < feet.length; i++) {
		var a = feet[i - 1], b = feet[i];
		if (!a.e || !b.e) { put('gap', [a.pt, b.pt]); continue; }
		if (a.e === b.e) { put('walk', subPath(a.e.seg.path, a.t, b.t)); continue; }
		var best = null, bc = Infinity;
		[[a.e.a, 0], [a.e.b, 1]].forEach(function (x) {
			var S = sp(x[0]), out = (x[1] ? 1 - a.t : a.t) * a.e.len;
			[[b.e.a, 0], [b.e.b, 1]].forEach(function (y) { var c = out + S.d(y[0]) + (y[1] ? 1 - b.t : b.t) * b.e.len; if (c < bc) { bc = c; best = [x, y, S]; } });
		});
		if (!best || !isFinite(bc)) { put('gap', [a.pt, b.pt]); continue; }
		put('walk', subPath(a.e.seg.path, a.t, best[0][1]));
		stepsTo(best[2], best[1][0]).forEach(function (st) { var pts = st.e.seg.path.slice(); if (st.from !== st.e.a) { pts.reverse(); } put(st.e.seg.gap ? 'gap' : 'walk', pts); });
		put('walk', subPath(b.e.seg.path, best[1][1], b.t));
	}
	return { pieces: pieces, len_m: Math.round(len) };
}

/* Every house exactly once, or the answer is not used. */
function coversAll(houses, r) {
	var seen = {}, n = 0, ok = true;
	r.walks.forEach(function (w) { w.keys.forEach(function (k) { if (seen[k]) { ok = false; } seen[k] = true; n++; }); });
	houses.forEach(function (h) { if (!seen[h.k]) { ok = false; } });
	return ok && n === houses.length;
}

/* Plan the walks: the 'street' style is the block planner; every other style is park and loop. If the loop planner fails,
   or misses or repeats a house, the block planner answers instead, so a plan is never lost. */
function planWalks(houses, segments, opts) {
	opts = opts || {};
	if (opts.style === 'street') { return planWalksBlocks(houses, segments, opts); }
	try {
		var r = planLoops(houses, segments, opts);
		if (coversAll(houses, r)) { return r; }
	} catch (e) { /* fall through to the block planner */ }
	var old = planWalksBlocks(houses, segments, { size: opts.size, style: 'loop', perHour: opts.perHour, start: opts.start });
	old.fallback = true;
	return old;
}

root.ZDH_WALKS = { planWalks: planWalks, planWalksBlocks: planWalksBlocks, planLoops: planLoops, pathThrough: pathThrough, isBusy: isBusy, isPrivate: isPrivate,
	busyAt: busyAt, schoolDay: schoolDay, rules: rules, clock: clock, BELLS: BELLS, slowBy: slowBy, doorExtraS: doorExtraS, walkCost: walkCost,
	roadGraph: roadGraph, projectOnPath: projectOnPath, dijkstra: dijkstra, traceFaces: traceFaces, bearingDeg: bearingDeg, distM: distM, pathLengthM: pathLengthM, offsetLine: offsetLine };
})(typeof window !== 'undefined' ? window : this);
