/* Doorhangers: the decisions of a walk, with no page, no network and no storage (window.ZDH_FIELD). app.js draws, asks the
   server and keeps the phone's own copy; what counts as what is decided here, so it can be tested on its own.

   Points are [lat, lng]; distances metres. A house is a row of the route: { id, lat, lng, road_seg_id, no_solicit, ... }.
   Which side of a street a point is on, and whether a road is private, come from the walk planner (window.ZDH_WALKS). */
(function () {
	'use strict';

	function planner() { return window.ZDH_WALKS || null; }
	function distM(a, b) {
		var x = (b[1] - a[1]) * Math.cos((a[0] + b[0]) / 2 * Math.PI / 180) * 111320, y = (b[0] - a[0]) * 110540;
		return Math.sqrt(x * x + y * y);
	}

	/* ------------------------------------------------------------ the route that waits for you */

	/* The earliest due of this person's own routes that are still to be done, today's or earlier or with no due date; null when
	   there is none. A route for a later day does not ask yet. */
	function waitingRoute(drops, me, today) {
		me = +me || 0;
		if (!me) { return null; }
		var when = function (d) { return String(d.due_by || d.drop_date || '9999').slice(0, 10); };
		return (drops || []).filter(function (d) {
			return d && d.status === 'planned' && +d.assigned_uid === me && (!d.due_by || String(d.due_by).slice(0, 10) <= today);
		}).sort(function (a, b) { return when(a) < when(b) ? -1 : (when(a) > when(b) ? 1 : a.id - b.id); })[0] || null;
	}

	/* ------------------------------------------------------------ what is kept of a plan */

	/* One planned walk as it is saved: the server keeps the same fields and drops anything else. */
	function walkMeta(w) {
		return {
			n: w.n, count: w.count, est_min: w.est_min, streets: w.streets.join(', '), status: 'planned',
			park: w.park ? [+(+w.park[0]).toFixed(6), +(+w.park[1]).toFixed(6)] : undefined,
			len_m: w.len_m || undefined, private: w.private ? 1 : undefined
		};
	}
	/* One road segment as it is saved: its line, its corners and its kind, so the walk can be drawn and weighed again. */
	function segmentOut(s) {
		return { id: s.id, name: s.name, path: s.path, fnode: s.fnode != null ? s.fnode : undefined, tnode: s.tnode != null ? s.tnode : undefined, kind: s.kind || undefined, busy: s.busy ? 1 : undefined };
	}
	/* The segments a plan draws: those its houses are on, and those its loops only walk along. */
	function segmentsWalked(houses, walks) {
		var on = {};
		(houses || []).forEach(function (h) { if (h.seg != null) { on[h.seg] = true; } });
		(walks || []).forEach(function (w) { (w.pieces || []).forEach(function (pc) { if (pc.seg != null) { on[pc.seg] = true; } }); });
		return on;
	}
	/* Does any of these segments climb: a grade over 4 percent, or a bank of 2 metres or more on a side? `on`: ids. */
	function hilly(segments, on) {
		return (segments || []).some(function (s) {
			var f = s && s.wf;
			return !!f && !!on[s.id] && ((+f.gmax || 0) > 4 || Math.abs(+f.cl || 0) >= 2 || Math.abs(+f.cr || 0) >= 2);
		});
	}

	/* ------------------------------------------------------------ private streets and their gates */

	var GATE_FOUND = { locked: 'gate locked', open: 'gate open', code_worked: 'got in with the code', turned_away: 'turned away' };

	function isPrivate(s) { var W = planner(); return !!(s && W && typeof W.isPrivate === 'function' && W.isPrivate(s)); }

	/* The private streets some houses ({ street_key, zip, seg }) are on: { streets: [{ street_key, zip }] (10 at most), segments }. */
	function privateStreets(houses, segments, zip) {
		var byId = {}, seen = {}, streets = [], priv = [];
		(segments || []).forEach(function (s) { if (s && s.id != null) { byId[String(s.id)] = s; } });
		(houses || []).forEach(function (h) {
			var s = h.seg != null ? byId[String(h.seg)] : null;
			if (!s || !h.street_key || !isPrivate(s)) { return; }
			if (priv.indexOf(s) === -1) { priv.push(s); }
			var z = String(h.zip || zip || ''), k;
			z = /^\d{5}-\d{4}$/.test(z) ? z.slice(0, 5) : z; // a ZIP+4 is its ZIP; the server reads every other code
			k = h.street_key + '|' + z;
			if (!seen[k] && streets.length < 10) { seen[k] = true; streets.push({ street_key: h.street_key, zip: z }); }
		});
		return { streets: streets, segments: priv };
	}
	/* Where a private road meets a public one: the way in. Else the private road's first point, else null. */
	function wayIn(priv, segments) {
		var at = {};
		(segments || []).forEach(function (s) { [s.fnode, s.tnode].forEach(function (n) { if (n != null) { (at[n] = at[n] || []).push(s); } }); });
		for (var i = 0; i < priv.length; i++) {
			var s = priv[i], path = s.path || [], ends = [[s.fnode, path[0]], [s.tnode, path[path.length - 1]]];
			for (var j = 0; j < 2; j++) {
				if (ends[j][0] != null && ends[j][1] && (at[ends[j][0]] || []).some(function (o) { return !isPrivate(o); })) { return ends[j][1]; }
			}
		}
		return priv[0] && priv[0].path && priv[0].path.length ? priv[0].path[0] : null;
	}
	/* What is known about getting in, in words, from the server's rows for a walk's private streets: the newest code on file,
	   the last report, how many customers live inside, the last walk there. "Not known" is never said as "none".
	   words: { day(ymd), month(ym) }, the page's own way of writing a day and a month. */
	function gateLine(answer, words) {
		var rows = (answer && answer.streets) || [], code = null, report = null, walked = '', customers = 0, few = false;
		rows.forEach(function (r) {
			if (r.customers === 'few') { few = true; } else if (typeof r.customers === 'number' && r.customers > 0) { customers += r.customers; }
			if (r.code && r.code.on_file && (!code || (code.old && !r.code.old) || (code.old === r.code.old && r.code.from > code.from))) { code = r.code; }
			if (r.report && GATE_FOUND[r.report.kind] && (!report || r.report.at > report.at)) { report = r.report; }
			if (r.walked && r.walked > walked) { walked = r.walked; }
		});
		var asked = !!(answer && answer.codes), say;
		if (code) { say = 'Gated. Code on file' + (code.old ? ', may have changed' + (code.from ? ' (from ' + words.month(code.from) + ')' : '') : ''); }
		else if (report && report.kind !== 'open') { say = asked ? 'Gated. No code on file' : 'Gated'; }
		else if (report) { say = 'Private road. The gate was open'; }
		else { say = asked ? 'Private road. No gate code on file' : 'Private road. Gate not known'; }
		return say + '.' +
			(customers > 0 ? ' We have ' + customers + (few ? ' or more' : '') + ' customers inside.' : (few ? ' We have a few customers inside.' : '')) +
			(report ? ' Last report: ' + GATE_FOUND[report.kind] + ', ' + words.day(report.at) + '.' : '') +
			(walked ? ' We walked there ' + words.day(walked) + '.' : '');
	}

	/* ------------------------------------------------------------ ticking houses */

	/* Which side of its street each house of a walk is on: { sideOf: {id}, segOf: {id}, across: {'seg:side': [points]} }.
	   Null for a route walked both sides at once, and for streets that are not known: every house then ticks as it is passed. */
	function sides(houses, segments, style) {
		var W = planner(), paths = {}, P = { sideOf: {}, segOf: {}, at: {} };
		if (style === 'street' || !W || typeof W.projectOnPath !== 'function') { return null; }
		(segments || []).forEach(function (s) { if (s && s.id != null && s.path && s.path.length > 1) { paths[s.id] = s.path; } });
		(houses || []).forEach(function (a) {
			var path = a.lat != null ? paths[a.road_seg_id] : null;
			if (!path) { return; }
			var side = W.projectOnPath([+a.lat, +a.lng], path).side, k = a.road_seg_id + ':' + side;
			P.sideOf[a.id] = side; P.segOf[a.id] = a.road_seg_id;
			(P.at[k] = P.at[k] || []).push([+a.lat, +a.lng]);
		});
		return P;
	}
	/* Is this house across the street from the walker? It is when any house on the other side of the same street is nearer. So
	   walking up one side never ticks the houses across, and they tick on the way back; it holds whichever side comes first, when
	   a house is skipped, and for somebody who crosses back and forth. */
	function acrossTheStreet(house, P, fix) {
		if (!P || !P.sideOf[house.id]) { return false; }
		var other = P.at[P.segOf[house.id] + ':' + (-P.sideOf[house.id])] || [], d = distM(fix, [+house.lat, +house.lng]);
		return other.some(function (ll) { return distM(fix, ll) < d; });
	}
	/* The house a tap that hit no dot was meant for, or null: the nearest dot within `reach` pixels, and nearer to it than half
	   the way to that dot's own nearest neighbour, so a tap between two houses never picks one. dots: [{ id, x, y }]. */
	var REACH_PX = 22;
	function nearTap(tap, dots, reach) {
		var best = null, bd = Infinity, gap = Infinity, px = function (a, b) { return Math.sqrt((a.x - b.x) * (a.x - b.x) + (a.y - b.y) * (a.y - b.y)); };
		(dots || []).forEach(function (k) { var d = px(k, tap); if (d < bd) { bd = d; best = k; } });
		if (!best || bd > (reach || REACH_PX)) { return null; }
		dots.forEach(function (k) { if (k !== best) { gap = Math.min(gap, px(k, best)); } });
		return bd < gap / 2 ? best.id : null;
	}

	/* ------------------------------------------------------------ No Soliciting: a press, and taking it back

	   The phone keeps, per house, that it was pressed on this walk (noted), where (notedAt), the server's record once it is known,
	   and whether the house was already red before the press (prior). Presses and undos wait in the outbox when there is no signal.
	   `busy` is the outbox item being sent at this moment: it can no longer be taken back, only answered. */

	var SIGN_M = 40, NEXT_DOOR_M = 25, MOVED_M = 8;

	/* The house a press is about: { house, m } (m: metres from the walker), { noted: house } when it is one already noted, or null
	   when no house is near. Next door to a house already noted, the nearest one that is not yet, on the walker's own side of the
	   street, is meant only once they have moved on: pressed twice where they stand, it is the same house. In the pocket nobody
	   can see which house a guess would be, so `mayGuess` is false there. */
	function signHouse(o) {
		var near = (o.houses || []).filter(function (a) { return a.lat != null; })
			.map(function (a) { return { m: distM(o.fix, [+a.lat, +a.lng]), house: a }; })
			.filter(function (x) { return x.m <= SIGN_M; })
			.sort(function (x, y) { return x.m - y.m || x.house.id - y.house.id; });
		if (!near.length) { return null; }
		var first = near[0], noted = o.noted || {}, at = (o.notedAt || {})[first.house.id];
		if (!noted[first.house.id]) { return first; }
		if (o.mayGuess && at && o.sides && distM(o.fix, at) >= MOVED_M) {
			for (var i = 1; i < near.length; i++) {
				var x = near[i], ll = [+x.house.lat, +x.house.lng];
				if (x.m <= NEXT_DOOR_M && !noted[x.house.id] && o.sides.sideOf[x.house.id] && !acrossTheStreet(x.house, o.sides, o.fix) && x.m < distM(at, ll)) { return x; }
			}
		}
		return { noted: first.house };
	}

	function about(it, kind, drop, house) { return !!it && it.kind === kind && !!it.body && +it.body.address_id === +house && +it.body.drop_id === +drop; }

	/* A press on a house: an undo for it that has not gone yet is taken out of the outbox (the two cancel out), and `behind` says
	   whether something about this house is still waiting or being sent, so the press must wait its turn. `held`: the server may
	   have this house's sign already, so taking the press back must still tell it. */
	function press(box, busy, drop, house) {
		var left = box.filter(function (it) { return it === busy || !about(it, 'nosolicit_undo', drop, house); });
		return {
			box: left,
			held: left.length < box.length,
			behind: left.some(function (it) { return about(it, 'nosolicit', drop, house) || about(it, 'nosolicit_undo', drop, house); })
		};
	}

	/* Taking a press back. o: { box, busy, drop, house, here (pressed on this walk), prior (it was red before that press),
	   record (the server's id, or 0) }. Returns { say, red, box, send }:
	     say    'asked'   it was asked already and waits for signal
	            'asking'  the server decides: the house stays red until it answers
	            'off'     taken off here at once
	     red    does the house stay red for now?
	     box    the outbox afterwards
	     send   the undo to send ({ id, drop_id, address_id }), or null when the server never heard of the press */
	function undo(o) {
		var send = { id: +o.record || 0, drop_id: o.drop, address_id: o.house };
		if (!o.here) {
			var asked = o.box.some(function (it) { return about(it, 'nosolicit_undo', o.drop, o.house); });
			return { say: asked ? 'asked' : 'asking', red: true, box: o.box, send: asked ? null : { id: 0, drop_id: o.drop, address_id: o.house } };
		}
		var waiting = o.box.filter(function (it) { return it !== o.busy && about(it, 'nosolicit', o.drop, o.house); });
		var box = o.box.filter(function (it) { return waiting.indexOf(it) === -1; });
		if (o.prior) { return { say: 'asking', red: true, box: box, send: send }; }
		// a press that never left the phone needs no undo; one that was tried, or that the server may already hold, does
		var never = waiting.length > 0 && !about(o.busy, 'nosolicit', o.drop, o.house) && !waiting.some(function (it) { return it.held || it.tries > 0; });
		return { say: 'off', red: false, box: box, send: never ? null : send };
	}

	/* ------------------------------------------------------------ finishing a walk */

	/* A walk's houses at the finish: ticked, left off for a No Soliciting sign (never "the rest"), and the rest. */
	function finishCounts(houses, delivered, noted) {
		var done = 0, signs = 0;
		(houses || []).forEach(function (a) {
			if (delivered[a.id]) { done++; } else if (a.no_solicit || (noted && noted[a.id])) { signs++; }
		});
		return { done: done, signs: signs, rest: (houses || []).length - done - signs };
	}
	/* Is the phone's own track the whole walk? Only then is its length told. It spans at least 80 percent of the walk's minutes;
	   a walk resumed after a break, or on another phone, has only a part. */
	function wholeWalk(track, minutes) {
		var t = track || [], span = t.length > 1 ? (+t[t.length - 1][2] || 0) - (+t[0][2] || 0) : 0;
		return +minutes > 0 && span >= 0.8 * (+minutes) * 60000;
	}

	window.ZDH_FIELD = {
		waitingRoute: waitingRoute,
		walkMeta: walkMeta, segmentOut: segmentOut, segmentsWalked: segmentsWalked, hilly: hilly,
		GATE_FOUND: GATE_FOUND, isPrivate: isPrivate, privateStreets: privateStreets, wayIn: wayIn, gateLine: gateLine,
		sides: sides, acrossTheStreet: acrossTheStreet, nearTap: nearTap,
		signHouse: signHouse, press: press, undo: undo,
		finishCounts: finishCounts, wholeWalk: wholeWalk
	};
})();
