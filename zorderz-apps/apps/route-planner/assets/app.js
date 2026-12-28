/* Route Planner — planned routes and the survey drive. Vanilla JS; Leaflet is Doorhangers' own copy, the walks are Doorhangers' planWalks (walks.js), the
 * scoring is assets/plan.js.
 *
 *   START: log the trailer or yard signs, and see what is out (assets/marketing.js draws the panel). With the trailer
 *     planner here too (assets/trailer.js), that script draws the tab and holds the same panel.
 *   PLAN: where, which day, how many, how long -> the ranker ranks, Doorhangers cuts, the planner scores; pick, edit
 *     block by block, or draw; Send to Doorhangers shows Doorhangers' own preview, and Make the route is the press.
 *   The survey. Two ways to drive, chosen by the site (Zorderz -> Route Planner, "record"):
 *   RECORDED: Start -> GPS (watchPosition) and the microphone recording like a voice memo
 *     (MediaRecorder), in parts: Pause, or the phone taking the microphone away, ends a part; Resume starts the next.
 *     Each part knows the moment it started, and its pieces are kept on the phone (IndexedDB) as they come, so a
 *     closed tab loses nothing. At End the parts go up in 1 MB pieces (resumable); the transcription service the
 *     platform connects transcribes them, its model reads them with the streets the car was on ("scratch that" taken
 *     as far back as the words meant), and the notes land on the drive by time. The same upload can serve a native
 *     recorder later.
 *   LIVE: the browser's SpeechRecognition, one note per sentence, placed where the speaking started.
 *   A voice-memo file recorded during a drive can be added afterwards: its start time is read from the file and
 *   nudged by the person, then it goes the same way as a recording.
 *   Nothing is confirmed here without a person. While the car moves (Doorhangers' rule: ZDH_PACE) the panel is
 *   voice-only: two 96 px buttons (pause / end), no typing, no small targets. Read-back is off by default.
 *   Gate codes are sealed on the server the moment they arrive and open only for the admin tier or the walker assigned
 *   a route there that day; this page never keeps one (a revealed code is shown for 30 s, then gone).
 *   The start-up read (GET boot) waits and asks again when the host turns it away (429, 502 to
 *     504, 520 to 524), when it never arrives, and when it is not answered in 30 s; a start that still fails has a
 *     Try again button and heals when the app is opened. See api() and boot(). */
(function () {
	'use strict';
	var PENDING_MODE = null, PENDING_OPTS = {};
	/* {mode: 'plan', zip} from Doorhangers' "Plan with Route Planner", {when: 'saturday'} from the ask bar's "plan
	   routes for Saturday", {ask: "three door-hanger routes in Exampleton"} from the ask bar or another app: the Plan tab, where the
	   server reads the sentence and the plan starts by itself; {mode: 'survey'} from "Drive-by survey", {mkt: id, do} or
	   {log: 'trailer' | 'signs'} for a log. Nothing asked: the Start tab once the business logs trailers or signs, else the
	   Plan tab (the survey when one runs). */
	document.addEventListener('zdz_app_launch', function (e) {
		var d = e && e.detail;
		if (d && d.appId === 'route-planner') {
			var o = (d.options && typeof d.options === 'object') ? d.options : {};
			PENDING_OPTS = o; PENDING_MODE = o.mode === 'survey' || o.mode === 'plan' ? o.mode : (o.mkt || o.log ? 'mkt' : (o.when || o.zip || o.area || o.ask ? 'plan' : 'default'));
			if (window.__zrpOpen) { window.__zrpOpen(PENDING_MODE, o); }
		}
	});

	function start() {
		var root = document.getElementById('zrp-app');
		if (!root || root.getAttribute('data-zrp-init')) { return; }
		root.setAttribute('data-zrp-init', '1');
		// a card drawn again (the dashboard re-rendered) attaches to the one running app, so a survey's
		// GPS, microphone and timers are never left running behind a second copy
		if (window.__zrpAttach) { window.__zrpAttach(root); return; }
		var C = window.ZRP_CONFIG || {};
		/* Where a map opens when nothing on it says where to look: the business's map centre, else null (a world view). */
		function homePoint() { var c = C.mapCenter && C.mapCenter.point; return (c && c.length === 2 && isFinite(+c[0]) && isFinite(+c[1])) ? [+c[0], +c[1]] : null; }
		var SR = window.SpeechRecognition || window.webkitSpeechRecognition || null;
		var MR = window.MediaRecorder || null;
		var PALETTE = ['#E69F00', '#009E73', '#0072B2', '#CC79A7', '#56B4E9', '#7F5F00', '#5D3A9B', '#3B6E00'];
		var SCOPE_WORDS = { here: 'a home here', house: 'this house', side: 'this side', block: 'the whole block', street: 'the whole street', neighborhood: 'the whole neighborhood', segment: 'this block' };
		var SCOPES = ['here', 'house', 'side', 'block', 'street', 'neighborhood'];
		var QKEY = 'zrp_queue_' + (C.userId || 0);
		var CHUNK = 1048576;
		var S = { tab: 'survey', planCfg: null, trCfg: null, mkCfg: null, pmap: null, vocab: [], pending: [], retracted: [], drives: [], audio: [], codes: [], codesReady: 0, invoiceCodes: 0, record: false, reads: 0, readback: false, snap: 1, booted: false, err: '', errRef: '', wait: '', pressed: false, safety: false, survey: null, map: null, mapLayer: null, filter: {}, memo: null, uploading: false, showTaken: false };

		/* ------------------------------------------------------------ utils */
		function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
		function store(k, v) { try { if (v == null) { localStorage.removeItem(k); } else { localStorage.setItem(k, v); } } catch (e) {} }
		function recall(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
		function toast(msg, ms) {
			var k = window.ZDZ && window.ZDZ.ui;
			if (k && typeof k.toast === 'function') { try { k.toast(msg); return; } catch (e) {} }
			var t = document.createElement('div'); t.className = 'zrp-toast'; t.setAttribute('role', 'status'); t.textContent = msg; document.body.appendChild(t);
			setTimeout(function () { t.remove(); }, ms || 3500);
		}
		/* what the business calls a postal code, inside a sentence */
		function zipWhole(z) { var c = (window.ZRP_CONFIG || {}).postcode; return new RegExp(c && c.re ? c.re : '^\\d{5}$').test(String(z || '')); }
		function zipWord() { var k = window.ZDZ && window.ZDZ.ui; return k && k.postcodeWord ? k.postcodeWord() : 'ZIP'; }
		var nonceTried = 0;
		/* a tab left open overnight has an expired REST nonce; ask WordPress for a fresh one once, then
		   retry. Still refused = signed out: said on the page, the notes stay on the phone. */
		function freshNonce() {
			if (!C.ajax || Date.now() - nonceTried < 60000) { return Promise.reject(new Error('signed out')); }
			nonceTried = Date.now();
			return fetch(C.ajax + '?action=rest-nonce', { credentials: 'same-origin' }).then(function (r) { return r.text(); }).then(function (t) {
				t = String(t || '').trim(); if (!/^[a-f0-9]{6,20}$/i.test(t)) { throw new Error('signed out'); } C.nonce = t; return t;
			});
		}
		/* A refusal such as HTTP 429 can come from in front of the site (the host's edge turning requests away for a
		   moment) rather than from WordPress, so it carries no message. A read marked `patient` waits and asks again: after about 2, 5 and 10 seconds (each a little apart), or as long as the reply's
		   Retry-After asks, on 429, on 502, 503, 504 and the edge's own 520 to 524, and on a request that never arrived
		   or was not answered within 30 seconds (what the theme's kit gives an ordinary answer). Up to four asks (a
		   refreshed nonce, as before, is one more), then the caller is told. A 429 that asks for more than 30 seconds
		   is not asked again at all: the caller is told at once, with how long. On the other statuses a Retry-After
		   over 30 seconds is the server's guess, not a count (WordPress's own "briefly unavailable" during an update
		   sends 600 and is over in seconds), so the usual waits stand. Only a GET waits like this, only the start-up
		   read is marked, and this waiting never repeats a POST. */
		var WAITS = [2000, 5000, 10000], WAIT_MAX = 30000, ANSWER_MS = 30000;
		var BUSY = [429, 502, 503, 504, 520, 521, 522, 523, 524];
		function busy(e) { return !!e && (e.net === true || BUSY.indexOf(e.status) !== -1); }
		/* The request never arrived, or the host's edge answered it and not the site (no WordPress words came with the
		   refusal). A refusal the site itself worded (a 503 with its message) is an answer, and is never asked again. */
		function edge(e) { return !!e && (e.net === true || (e.bare === true && BUSY.indexOf(e.status) !== -1)); }
		function tooLong(e) { return !!e && e.status === 429 && e.wait * 1000 > WAIT_MAX; }
		function waitMs(e, n) {
			var ms = WAITS[n];
			if (e && e.wait > 0 && e.wait * 1000 <= WAIT_MAX) { ms = Math.max(ms, e.wait * 1000); } // never sooner than the reply asked
			return ms + Math.round(Math.random() * 800); // a little apart, so phones refused together do not come back together
		}
		function api(path, opts, again, n) {
			opts = opts || {}; n = n || 0;
			return apiOnce(path, opts).then(null, function (e) {
				if (!again && (e.status === 401 || e.status === 403) && /nonce|cookie/i.test(e.code || '')) { return freshNonce().then(function () { return api(path, opts, true, n); }); }
				// opts.safe marks a POST that only reads (ask, plan, plan/area): asking it again changes nothing, so one the edge
				// turned away is tried again like a patient GET. Never set on a POST that writes (send, create).
				if (((opts.patient && (!opts.method || opts.method === 'GET') && busy(e)) || (opts.safe === true && edge(e))) && !tooLong(e) && n < WAITS.length) {
					var ms = waitMs(e, n);
					if (typeof opts.onwait === 'function') { try { opts.onwait(e, ms); } catch (x) {} }
					return new Promise(function (go) { setTimeout(go, ms); }).then(function () { return api(path, opts, again, n + 1); });
				}
				throw e;
			});
		}
		function head(r, k) { try { return String((r && r.headers && typeof r.headers.get === 'function' && r.headers.get(k)) || ''); } catch (e) { return ''; } }
		/* Retry-After: a number of seconds, or a date. Anything else is no answer (0). */
		function retryAfter(v) {
			v = String(v || '').trim();
			if (!v) { return 0; }
			if (/^\d+$/.test(v)) { return Math.min(+v, 1e9); }
			var t = Date.parse(v);
			return isNaN(t) ? 0 : Math.max(0, Math.round((t - Date.now()) / 1000));
		}
		function apiOnce(path, opts) {
			var raw = opts.raw != null;
			var init = {
				method: opts.method || 'GET', credentials: 'same-origin',
				headers: { 'Content-Type': raw ? 'application/octet-stream' : 'application/json', 'X-WP-Nonce': C.nonce || '' },
				body: raw ? opts.raw : (opts.body ? JSON.stringify(opts.body) : undefined)
			};
			// A patient read gives the site 30 seconds to answer in full; after that it is dropped and counts as a
			// request that never arrived (slow), so a stalled connection cannot hold "Loading…" with no way on
			var ctl = opts.patient && typeof AbortController !== 'undefined' ? new AbortController() : null, clock = null;
			if (ctl) { init.signal = ctl.signal; }
			var work = fetch((C.rest || '/wp-json/zorderz/v1/route-planner/') + path, init).then(function (r) {
				return r.json().catch(function () { return {}; }).then(function (j) { return { r: r, j: j }; });
			});
			if (opts.patient) {
				work = Promise.race([work, new Promise(function (yes, no) {
					clock = setTimeout(function () {
						if (ctl) { try { ctl.abort(); } catch (x) {} }
						var late = new Error('no answer in time'); late.slow = true; no(late);
					}, ANSWER_MS);
				})]);
			}
			return work.then(function (a) {
				clearTimeout(clock);
				var r = a.r, j = a.j;
				if (!r.ok) {
					var e = new Error((j && j.message) || ('HTTP ' + r.status)); e.status = r.status; e.code = (j && j.code) || '';
					// What a refusal says about itself. bare: no WordPress message came with it (the host's edge or
					// its web server answered, not the site); wait: its Retry-After, in seconds; ray: the edge's own id for
					// the request, which the host can look up; at: when
					e.data = (j && j.data && typeof j.data === 'object') ? j.data : null;   // a refusal's own facts
					e.bare = !(j && j.message); e.wait = retryAfter(head(r, 'retry-after')); e.ray = head(r, 'cf-ray'); e.at = Date.now();
					throw e;
				}
				return j;
			}, function (x) {
				// The request never arrived (no connection, the line dropped, or no answer in time). The same error
				// as before, marked; one that cannot be marked is replaced by a new one with its words.
				clearTimeout(clock);
				var e = (x && typeof x === 'object') ? x : new Error(String(x || 'no answer'));
				try { e.net = true; } catch (z) {}
				if (e.net !== true) { e = new Error(String((x && x.message) || 'no answer')); e.net = true; }
				throw e;
			});
		}
		function distM(a, b) { var x = (b[1] - a[1]) * Math.cos((a[0] + b[0]) / 2 * Math.PI / 180) * 111320, y = (b[0] - a[0]) * 110540; return Math.sqrt(x * x + y * y); }
		function bearing(a, b) { var cos = Math.cos(a[0] * Math.PI / 180); return (Math.atan2((b[1] - a[1]) * cos, b[0] - a[0]) * 180 / Math.PI + 360) % 360; }
		function vocabOf(slug) { for (var i = 0; i < S.vocab.length; i++) { if (S.vocab[i].slug === slug) { return S.vocab[i]; } } return null; }
		function colorOf(slug) { for (var i = 0; i < S.vocab.length; i++) { if (S.vocab[i].slug === slug) { return PALETTE[i % PALETTE.length]; } } return '#6B7280'; }
		function labelOf(slug) { var v = vocabOf(slug); return v ? v.label : slug; }
		function hasFlag(slug, f) { var v = vocabOf(slug); return !!(v && v.flags && v.flags.indexOf(f) !== -1); }
		function describe(n) {
			var tags = (n.status === 'confirmed' ? n.tags : n.suggested) || [];
			var what = tags.length ? tags.map(labelOf).join(', ') : 'Noted (no tag heard)';
			var where = n.snapped ? n.street : 'street not known yet';
			return what + ' · ' + (SCOPE_WORDS[n.scope] || 'a home here') + (n.house ? ' (' + n.house + ')' : '') + ' · ' + where;
		}
		function cid() { return 'n' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8); }
		/* what was heard is shown on the screen; a code in it never is (any form of "gate", "code",
		   "lockbox", "keypad": its digits and spoken numbers become dots) */
		var NUMW = '(?:zero|oh|one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|thirteen|fourteen|fifteen|sixteen|seventeen|eighteen|nineteen|twenty|thirty|forty|fifty|sixty|seventy|eighty|ninety|pound|star)';
		function maskCode(t) {
			t = String(t == null ? '' : t);
			if (!/(gate|gait|code|lock ?box|key ?pad|combo|keybox)/i.test(t)) { return t; }
			return t.replace(/\d/g, '•').replace(new RegExp('\\b' + NUMW + '(?:[\\s,.-]+' + NUMW + ')+\\b', 'gi'), '••••');
		}
		function heardLine(text, more) { return '“' + maskCode(text) + (more ? '…' : '') + '”'; }
		/* a time the site keeps in UTC, on this phone's clock: "Dec 26, 3:04 PM" */
		function stamp(utc) {
			var m = /^(\d{4})-(\d\d)-(\d\d)[T ](\d\d):(\d\d)/.exec(String(utc || '')); if (!m) { return String(utc || ''); }
			try { return new Date(Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5])).toLocaleString([], { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }); } catch (e) { return m[0].replace('T', ' ') + ' UTC'; }
		}
		function clock(ms) { try { return new Date(ms).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit', second: '2-digit' }); } catch (e) { return String(new Date(ms)); } }
		function mmss(s) { s = Math.max(0, Math.round(s)); return Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2); }

		/* ------------------------------------------------------------ the queue (no signal), live mode */
		/* an outbox, not an archive -- a note still on the phone after 14 days (spoken words, perhaps a
		   code the server would have sealed) is let go */
		function queue() { try { var q = JSON.parse(recall(QKEY) || '[]'); if (!Array.isArray(q)) { return []; } var cut = Date.now() - 14 * 86400000, k = q.filter(function (x) { return !x.said_at_ms || x.said_at_ms > cut; }); if (k.length !== q.length) { saveQueue(k); } return k; } catch (e) { return []; } }
		var QMAX = 1000; // notes waiting on this phone: past this the phone refuses a new one out loud, never drops an old one
		function saveQueue(q) { store(QKEY, q.length ? JSON.stringify(q) : null); }
		var flushing = false, inflight = null, scratched = {}, signedOut = false;
		function flushQueue() {
			if (flushing) { return Promise.resolve(); }
			var q = queue(); if (!q.length) { return Promise.resolve(); }
			flushing = true;
			var item = q[0];
			inflight = item.client_id;
			return api('notes', { method: 'POST', body: item }).then(function (n) {
				saveQueue(queue().filter(function (x) { return x.client_id !== item.client_id; }));
				inflight = null; signedOut = false;
				if (scratched[item.client_id]) {
					// "scratch that" while it was on its way: it landed, so it is taken back now (an Undo on Review), never read back
					delete scratched[item.client_id];
					if (n && n.id) { api('notes/' + n.id, { method: 'POST', body: { op: 'retract' } }).then(function (r) { S.retracted.unshift(r); paintBadge(); }, function () { if (n.status === 'pending') { S.pending.unshift(n); paintBadge(); } }); }
				} else {
					onNoteSaved(n);
				}
				flushing = false;
				return flushQueue();
			}, function (e) {
				flushing = false; inflight = null;
				if (e.status === 401 || e.status === 403 || /signed out/.test(e.message)) {
					signedOut = true;
					panelSay(null, 'Signed out. Notes waiting on this phone: ' + queue().length + '. Sign in again and they will go.');
					paintBadge();
					return;
				}
				if (e.status && e.status >= 400 && e.status < 500 && e.status !== 429) {
					saveQueue(queue().filter(function (x) { return x.client_id !== item.client_id; })); // the server refused it for good
					panelSay('', 'Not noted: ' + e.message);
				} else if (S.survey) {
					panelSay(null, 'Saved on the phone; it goes when there is signal (' + queue().length + ' waiting).');
				}
			});
		}
		window.addEventListener('online', function () { flushQueue(); uploadAll(); if (!S.booted) { boot(); } else if (typeof window.__zrpSends === 'function') { window.__zrpSends(); } }); // a start that failed with no signal is tried again when it is back
		setInterval(function () { if (queue().length && !signedOut) { flushQueue(); } }, 20000);

		function onNoteSaved(n) {
			if (!n || !n.id) { return; }
			if (n.status === 'pending' && !S.pending.some(function (p) { return p.id === n.id; })) { S.pending.unshift(n); }
			if (n.status === 'retracted') { S.retracted.unshift(n); }
			if (S.survey && n.drive_id === S.survey.id) {
				if (n.status === 'pending') { S.survey.lastId = n.id; S.survey.count++; }
				var line = n.status === 'retracted' ? 'Taken back (Undo on Review).' : describe(n) + (n.negated && n.negated.length ? ' (not: ' + n.negated.map(labelOf).join(', ') + ')' : '') + (n.removed ? ' · took back “' + n.removed + '”' : '') + (n.code ? ' · code sealed' : '');
				panelSay(null, line);
				if (n.status === 'pending') { speak(((n.suggested || []).map(labelOf).join(', ') || 'Noted') + ', ' + (SCOPE_WORDS[n.scope] || 'a home here') + (n.snapped ? ', ' + n.street : '')); }
			}
			paintBadge();
		}

		/* ------------------------------------------------------------ speech out (read-back: off unless the site turns it on) */
		function speak(text) {
			var sv = S.survey;
			if (!S.readback || !window.speechSynthesis || !window.SpeechSynthesisUtterance || !text) { return; }
			try {
				var u = new SpeechSynthesisUtterance(text);
				u.rate = 1.05;
				// cancel() ends the utterance it interrupts with onerror; only the LATEST utterance may give
				// the microphone back, or the phone hears its own read-back
				var tok = sv ? (sv.speakTok = (sv.speakTok || 0) + 1) : 0;
				if (sv) { sv.speaking = true; try { if (sv.rec) { sv.rec.abort(); } } catch (e) {} } // the phone must not hear itself
				u.onend = u.onerror = function () { var cur = S.survey; if (cur && cur === sv && cur.speakTok === tok) { cur.speaking = false; listen(); } };
				window.speechSynthesis.cancel();
				window.speechSynthesis.speak(u);
			} catch (e) { if (sv) { sv.speaking = false; } }
		}

		/* ------------------------------------------------------------ commands (live mode) */
		var COMMANDS = [
			['end', /^(?:stop|end|finish) (?:the )?(?:survey|drive|driving)(?: survey)?$/],
			['scratch', /^(?:scratch that|delete that|undo(?: that)?|cancel that|never ?mind|forget that|strike that)$/],
			['keep', /^(?:keep (?:that|it)|confirm(?: that| it)?|yes,? keep (?:it|that)|save that)$/],
			['pause', /^(?:pause(?: notes| listening)?|stop listening|mute)$/],
			['resume', /^(?:resume(?: notes| listening)?|start listening|unmute|listen again)$/]
		];
		function command(text) {
			var t = String(text).toLowerCase().replace(/[^a-z' ]+/g, ' ').replace(/\s+/g, ' ').trim();
			for (var i = 0; i < COMMANDS.length; i++) { if (COMMANDS[i][1].test(t)) { return COMMANDS[i][0]; } }
			return null;
		}
		function runCommand(c) {
			var sv = S.survey; if (!sv) { return; }
			if (c === 'end') { endSurvey(); return; }
			if (c === 'pause') { pauseSurvey(true); speak('Paused. Say resume to go on.'); return; }
			if (c === 'resume') { pauseSurvey(false); speak('Listening.'); return; }
			if (c === 'scratch' || c === 'keep') {
				var q = queue();
				var open = q.filter(function (x) { return x.drive_id === sv.id && !x.retracted && !scratched[x.client_id]; });
				if (c === 'scratch' && open.length) {
					var last = open[open.length - 1]; // a second "scratch that" takes back the one before
					// never dropped without a trace -- it still goes, as words taken back, with an Undo on Review
					if (last.client_id === inflight) { scratched[last.client_id] = true; } else { last.retracted = 1; saveQueue(q); }
					panelSay('', 'Took back the last note (Undo on Review).'); speak('Taken back.'); return;
				}
				if (c === 'keep' && q.some(function (x) { return x.drive_id === sv.id; })) { speak('The last note has not gone yet. Keep it on the Review list.'); return; } // never confirm the one before
				if (!sv.lastId) { speak('There is no note to ' + (c === 'keep' ? 'keep' : 'take back') + ' yet.'); return; }
				var id = sv.lastId;
				api('notes/' + id, { method: 'POST', body: { op: c === 'keep' ? 'confirm' : 'retract' } }).then(function (n) {
					S.pending = S.pending.filter(function (p) { return p.id !== id; });
					if (c === 'scratch') { S.retracted.unshift(n); }
					paintBadge();
					panelSay('', c === 'keep' ? 'Kept: ' + describe(n) : 'Took back the last note (Undo on Review).');
					speak(c === 'keep' ? 'Kept.' : 'Taken back.');
					if (c === 'scratch') { sv.lastId = null; sv.count = Math.max(0, sv.count - 1); }
				}, function (e) { panelSay('', 'Could not ' + (c === 'keep' ? 'keep' : 'take back') + ' it: ' + e.message); });
			}
		}

		/* ------------------------------------------------------------ the phone's store for recordings (IndexedDB) */
		var IDB = null;
		function idb() {
			if (IDB) { return IDB; }
			IDB = new Promise(function (res, rej) {
				if (!window.indexedDB) { rej(new Error('no IndexedDB')); return; }
				var r = indexedDB.open('zrp-audio-' + (C.userId || 0), 1);
				r.onupgradeneeded = function () {
					var db = r.result;
					if (!db.objectStoreNames.contains('parts')) { db.createObjectStore('parts', { keyPath: 'k' }); }
					if (!db.objectStoreNames.contains('pieces')) { var p = db.createObjectStore('pieces', { keyPath: ['k', 'seq'] }); p.createIndex('k', 'k'); }
				};
				r.onsuccess = function () { res(r.result); };
				r.onerror = function () { rej(r.error || new Error('IndexedDB')); };
			});
			IDB.catch(function () { IDB = null; });
			return IDB;
		}
		function tx(stores, mode, fn) {
			return idb().then(function (db) {
				return new Promise(function (res, rej) {
					var t = db.transaction(stores, mode), out;
					t.oncomplete = function () { res(out); };
					t.onerror = t.onabort = function () { rej(t.error || new Error('IndexedDB')); };
					out = fn(t);
				});
			});
		}
		function putPart(p) { return tx(['parts'], 'readwrite', function (t) { t.objectStore('parts').put(p); }); }
		function putPiece(k, seq, blob) { return tx(['pieces'], 'readwrite', function (t) { t.objectStore('pieces').put({ k: k, seq: seq, blob: blob }); }); }
		function allParts() {
			return idb().then(function (db) { return new Promise(function (res, rej) { var r = db.transaction('parts').objectStore('parts').getAll(); r.onsuccess = function () { res(r.result || []); }; r.onerror = function () { rej(r.error); }; }); }, function () { return []; });
		}
		function piecesOf(k) {
			return idb().then(function (db) { return new Promise(function (res, rej) { var r = db.transaction('pieces').objectStore('pieces').index('k').getAll(k); r.onsuccess = function () { res((r.result || []).sort(function (a, b) { return a.seq - b.seq; })); }; r.onerror = function () { rej(r.error); }; }); });
		}
		/* only the pieces that were sent */
		function dropPart(k, seqs) {
			return piecesOf(k).then(function (ps) {
				var gone = seqs ? ps.filter(function (p) { return seqs.indexOf(p.seq) !== -1; }) : ps, rest = ps.length - gone.length;
				return tx(['parts', 'pieces'], 'readwrite', function (t) { if (!rest) { t.objectStore('parts').delete(k); } gone.forEach(function (p) { t.objectStore('pieces').delete([k, p.seq]); }); });
			});
		}

		/* ------------------------------------------------------------ recording (a part at a time) */
		function pickMime() {
			var c = ['audio/webm;codecs=opus', 'audio/mp4;codecs=mp4a.40.2', 'audio/mp4', 'audio/webm', 'audio/aac'];
			for (var i = 0; i < c.length; i++) { try { if (MR && MR.isTypeSupported && MR.isTypeSupported(c[i])) { return c[i]; } } catch (e) {} }
			return '';
		}
		function canRecord() { return !!(S.record && MR && navigator.mediaDevices && navigator.mediaDevices.getUserMedia && window.indexedDB); }
		function recStart() {
			var sv = S.survey; if (!sv || sv.mode !== 'record' || sv.paused || sv.part) { return; }
			var part = { n: sv.parts++, k: sv.id + '-' + (sv.parts - 1) + '-rec', seq: 0, started: 0, mime: '', recorder: null, stream: null, closing: false };
			sv.part = part;
			navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true } }).then(function (stream) {
				if (S.survey !== sv || sv.part !== part || sv.paused) { stream.getTracks().forEach(function (t) { t.stop(); }); return; }
				var mime = pickMime(), rec;
				try { rec = new MR(stream, mime ? { mimeType: mime, audioBitsPerSecond: 32000 } : { audioBitsPerSecond: 32000 }); } catch (e) { rec = new MR(stream); }
				part.recorder = rec; part.stream = stream; part.mime = rec.mimeType || mime || 'audio/webm';
				level(stream);
				rec.onstart = function () {
					part.started = Date.now();
					part.mime = rec.mimeType || part.mime; // Safari may name its type only once it has started
					sv.micTries = 0;
					putPart({ k: part.k, drive_id: sv.id, part: part.n, kind: 'rec', mime: part.mime, started_ms: part.started, offset_ms: 0, closed: false });
					sv.micErr = ''; paintPanel();
				};
				rec.ondataavailable = function (ev) {
					if (ev.data && ev.data.size) { var seq = part.seq++; putPiece(part.k, seq, ev.data).then(null, function () { sv.micErr = 'The phone is full: the recording could not be kept.'; paintPanel(); }); }
				};
				rec.onstop = function () {
					try { stream.getTracks().forEach(function (t) { t.stop(); }); } catch (e) {}
					if (part.started) { putPart({ k: part.k, drive_id: sv.id, part: part.n, kind: 'rec', mime: part.mime, started_ms: part.started, offset_ms: 0, closed: true }); }
					if (sv.part === part) { sv.part = null; }
					stopLevel();
					// the phone took the microphone away (a call, the screen locked): start the next part when it can
					if (S.survey === sv && !sv.paused && !part.closing) { setTimeout(function () { if (!document.hidden) { recStart(); } }, 800); }
					paintPanel();
				};
				rec.onerror = function () { sv.micErr = 'The recording stopped; it starts again by itself.'; paintPanel(); };
				rec.start(5000); // a piece every 5 s, each kept on the phone as it comes
			}, function (e) {
				if (sv.part === part) { sv.part = null; }
				var denied = e && (e.name === 'NotAllowedError' || e.name === 'SecurityError');
				if (denied) { sv.micBlocked = true; sv.micErr = 'The microphone is blocked. Allow it for this site.'; paintPanel(); return; }
				// busy after a call, or not ready yet: try again, a little later each time
				sv.micTries = (sv.micTries || 0) + 1;
				sv.micErr = 'The microphone is busy (' + ((e && e.name) || 'error') + '); trying again…';
				paintPanel();
				setTimeout(function () { if (S.survey === sv && !sv.paused && !sv.part && !document.hidden) { recStart(); } }, Math.min(30000, 1500 * sv.micTries));
			});
		}
		function recStop() {
			var sv = S.survey, part = sv && sv.part; if (!part) { return Promise.resolve(); }
			part.closing = true;
			sv.part = null; // Resume while this one is still finishing starts the next part at once
			return new Promise(function (res) {
				var r = part.recorder;
				if (!r || r.state === 'inactive') { try { if (part.stream) { part.stream.getTracks().forEach(function (t) { t.stop(); }); } } catch (e) {} res(); return; }
				var old = r.onstop;
				r.onstop = function () { old && old(); setTimeout(res, 300); }; // the last piece is written first
				try { r.stop(); } catch (e) { res(); }
			});
		}
		document.addEventListener('visibilitychange', function () {
			var sv = S.survey;
			if (!sv || sv.mode !== 'record') { return; }
			if (document.hidden) { try { if (sv.part && sv.part.recorder && sv.part.recorder.state === 'recording') { sv.part.recorder.requestData(); } } catch (e) {} }
			else if (!sv.part && !sv.paused && !sv.micBlocked) { recStart(); }
		});
		/* the browser lets the screen lock go whenever the page is hidden; ask again on return */
		document.addEventListener('visibilitychange', function () {
			var sv = S.survey;
			if (!sv || document.hidden) { return; }
			try { if (navigator.wakeLock && navigator.wakeLock.request && (!sv.wake || sv.wake.released)) { navigator.wakeLock.request('screen').then(function (w) { if (S.survey === sv) { sv.wake = w; } }, function () {}); } } catch (e) {}
		});
		/* a dot that moves with the voice: the driver can see the phone is hearing them */
		var LV = null;
		function level(stream) {
			stopLevel();
			try {
				var AC = window.AudioContext || window.webkitAudioContext; if (!AC) { return; }
				var ac = S.ac || new AC(); S.ac = null;
				if (ac.state === 'suspended' && ac.resume) { ac.resume(); }
				var src = ac.createMediaStreamSource(stream), an = ac.createAnalyser(); an.fftSize = 512; src.connect(an);
				var buf = new Uint8Array(an.fftSize);
				LV = { ac: ac, t: setInterval(function () {
					an.getByteTimeDomainData(buf); var m = 0; for (var i = 0; i < buf.length; i++) { m = Math.max(m, Math.abs(buf[i] - 128)); }
					var d = root.querySelector('#zrp-state .zrp-dot'); if (d) { d.style.transform = 'scale(' + (1 + Math.min(1.2, m / 40)).toFixed(2) + ')'; }
				}, 150) };
			} catch (e) { LV = null; }
		}
		function stopLevel() { if (LV) { clearInterval(LV.t); try { LV.ac.close(); } catch (e) {} LV = null; } }

		/* ------------------------------------------------------------ upload (resumable, a part at a time) */
		function uploadPart(p, given) {
			return (given ? Promise.resolve(given) : piecesOf(p.k)).then(function (ps) {
				if (!ps.length) { return dropPart(p.k); }
				var seqs = ps.map(function (x) { return x.seq; });
				var blob = new Blob(ps.map(function (x) { return x.blob; }), { type: p.mime });
				return api('audio', { method: 'POST', body: { drive_id: p.drive_id, part: p.part, kind: p.kind, mime: p.mime, started_ms: p.started_ms, offset_ms: p.offset_ms || 0, bytes: blob.size } }).then(function (row) {
					function next(r) {
						if (r.status !== 'uploading') { return r; }
						if (r.got >= blob.size) { return api('audio/' + r.id + '/done', { method: 'POST' }); }
						var piece = blob.slice(r.got, Math.min(blob.size, r.got + CHUNK));
						paintUploads(p, r.got, blob.size);
						return api('audio/' + r.id + '/chunk?seq=' + r.chunks, { method: 'POST', raw: piece }).then(next, function (e) {
							if (e.status === 409) { return api('audio', { method: 'POST', body: { drive_id: p.drive_id, part: p.part, kind: p.kind, mime: p.mime, started_ms: p.started_ms, offset_ms: p.offset_ms || 0, bytes: blob.size } }).then(next); }
							throw e;
						});
					}
					return next(row);
				}).then(function (r) {
					upsertAudio(r);
					return given ? null : dropPart(p.k, seqs); // on the site, sealed: the pieces it was sent go
				}, function (e) {
					if (e.status && e.status >= 400 && e.status < 500 && e.status !== 409 && e.status !== 429 && e.status !== 401 && e.status !== 403) {
						toast('A recording was refused: ' + e.message); return given ? null : dropPart(p.k, seqs);
					}
					throw e;
				});
			});
		}
		/* one uploader across every tab of this person (navigator.locks); a part goes only once it is
		   closed (or abandoned: started over 6 hours ago and never closed, a tab that died); one stuck part does not hold
		   up the ones behind it */
		function uploadAll() {
			if (S.uploading) { return Promise.resolve(); }
			S.uploading = true;
			var run = function () {
				return allParts().then(function (parts) {
					var stale = Date.now() - 6 * 3600000;
					var todo = parts.filter(function (p) { return p.closed || (p.started_ms && p.started_ms < stale && p.kind === 'rec'); });
					var errs = [];
					var chain = Promise.resolve();
					todo.forEach(function (p) {
						chain = chain.then(function () { return uploadPart(p); }).then(null, function (e) {
							errs.push(e);
							p.tries = (p.tries || 0) + 1; p.lastErr = e.message;
							return putPart(p).then(null, function () {});
						});
					});
					return chain.then(function () { if (errs.length) { throw errs[0]; } });
				});
			};
			var locked = navigator.locks && navigator.locks.request ? navigator.locks.request('zrp-upload-' + (C.userId || 0), { ifAvailable: true }, function (lock) { return lock ? run() : null; }) : run();
			return Promise.resolve(locked).then(function () { S.uploading = false; S.upMsg = ''; refreshAudio(); if (S.tab === 'review' || S.tab === 'survey') { paintRecs(); } }, function (e) {
				S.uploading = false; S.upMsg = 'Recordings wait on this phone (' + e.message + '); they go when there is signal.'; paintRecs();
			});
		}
		setInterval(function () { if (!S.survey && navigator.onLine !== false) { uploadAll(); } }, 120000);
		function paintUploads(p, got, size) { S.upMsg = 'Sending the recording: ' + Math.round(100 * got / Math.max(1, size)) + '%'; paintRecs(); }
		function upsertAudio(r) {
			if (!r || !r.id) { return; }
			var i = S.audio.findIndex(function (a) { return a.id === r.id; });
			if (i === -1) { S.audio.unshift(r); } else { S.audio[i] = r; }
		}
		var audioTimer = null;
		function refreshAudio() {
			clearTimeout(audioTimer);
			if (document.hidden) { audioTimer = setTimeout(refreshAudio, 60000); return; }
			return api('audio').then(function (r) {
				var before = S.audio.filter(function (a) { return a.status === 'done'; }).length;
				S.audio = r.audio || [];
				var after = S.audio.filter(function (a) { return a.status === 'done'; }).length;
				if (after > before) { reloadPending(); }
				paintRecs();
				if (S.audio.some(function (a) { return ['ready', 'submitted', 'reading'].indexOf(a.status) !== -1; })) { audioTimer = setTimeout(refreshAudio, 60000); }
			}, function () { audioTimer = setTimeout(refreshAudio, 120000); });
		}
		function reloadPending() {
			api('boot').then(function (b) { S.pending = b.pending || []; S.retracted = b.retracted || []; S.drives = b.drives || []; paintBadge(); if (!S.survey || !moving()) { if (S.tab === 'review') { render(); } } });
		}

		/* ------------------------------------------------------------ a Voice Memos file: its start from the file itself */
		function mp4Created(file) {
			// the mp4 'mvhd' box: creation time in seconds since 1904 (Voice Memos and most phones write it, in UTC)
			return new Promise(function (res) {
				var pos = 0, guard = 0;
				function rd(a, b) { return (file.slice(a, b).arrayBuffer ? file.slice(a, b).arrayBuffer() : new Response(file.slice(a, b)).arrayBuffer()); }
				function step() {
					if (pos + 8 > file.size || guard++ > 64) { res(null); return; }
					rd(pos, pos + 16).then(function (b) {
						if (b.byteLength < 8) { res(null); return; }
						var d = new DataView(b), size = d.getUint32(0), type = String.fromCharCode(d.getUint8(4), d.getUint8(5), d.getUint8(6), d.getUint8(7)), hdr = 8;
						if (size === 1 && b.byteLength >= 16) { size = d.getUint32(8) * 4294967296 + d.getUint32(12); hdr = 16; } else if (size === 0) { size = file.size - pos; }
						if (type === 'moov') {
							return rd(pos + hdr, Math.min(pos + size, pos + hdr + 65536)).then(function (m) {
								try {
								var v = new DataView(m), q = 0;
								while (q + 8 <= m.byteLength) {
									var s = v.getUint32(q), t = String.fromCharCode(v.getUint8(q + 4), v.getUint8(q + 5), v.getUint8(q + 6), v.getUint8(q + 7));
									if (t === 'mvhd') {
										var ver = v.getUint8(q + 8), secs = ver === 1 ? v.getUint32(q + 12) * 4294967296 + v.getUint32(q + 16) : v.getUint32(q + 12);
										res(secs > 2082844800 ? (secs - 2082844800) * 1000 : null); return;
									}
									if (s < 8) { break; } q += s;
								}
								} catch (e) { /* a cut-off file */ }
								res(null);
							}, function () { res(null); });
						}
						if (size < 8) { res(null); return; }
						pos += size; step();
					}, function () { res(null); });
				}
				step();
			});
		}
		function durationOf(file) {
			return new Promise(function (res) {
				try {
					var a = document.createElement('audio'), url = URL.createObjectURL(file), done = false;
					var fin = function (v) { if (!done) { done = true; URL.revokeObjectURL(url); res(v); } };
					a.preload = 'metadata'; a.onloadedmetadata = function () { fin(isFinite(a.duration) ? a.duration : null); }; a.onerror = function () { fin(null); };
					setTimeout(function () { fin(null); }, 8000); a.src = url;
				} catch (e) { res(null); }
			});
		}
		function driveSpan(d) {
			var s = Date.parse(String(d.started_at).replace(' ', 'T') + 'Z'), e = d.ended_at ? Date.parse(String(d.ended_at).replace(' ', 'T') + 'Z') : s + 4 * 3600000;
			return [s, e];
		}
		function pickMemo(file, drive) {
			S.memo = { file: file, drive: drive, base: 0, nudge: 0, from: '', dur: null };
			Promise.all([mp4Created(file), durationOf(file)]).then(function (r) {
				var created = r[0], dur = r[1], span = driveSpan(drive), m = S.memo; if (!m || m.file !== file) { return; }
				m.dur = dur;
				var near = function (t) { return t && t > span[0] - 2 * 3600000 && t < span[1] + 2 * 3600000; };
				if (near(created)) { m.base = created; m.from = 'from the file'; }
				else if (dur && near(file.lastModified - dur * 1000)) { m.base = file.lastModified - Math.round(dur * 1000); m.from = 'from when the file was saved'; }
				else { m.base = span[0]; m.from = 'the drive\'s start (the file did not say)'; }
				render();
			});
			render();
		}
		function sendMemo() {
			var m = S.memo; if (!m || !m.base) { return; }
			// one stable part number per memo of a drive: the next one not yet used here or on the site
			allParts().then(function (parts) {
				var used = S.audio.filter(function (a) { return a.kind === 'memo' && a.drive_id === m.drive.id; }).map(function (a) { return a.part; })
					.concat(parts.filter(function (p) { return p.kind === 'memo' && p.drive_id === m.drive.id; }).map(function (p) { return p.part; }));
				var n = used.length ? Math.max.apply(null, used) + 1 : 0;
				var p = { k: m.drive.id + '-' + n + '-memo', drive_id: m.drive.id, part: n, kind: 'memo', mime: m.file.type || 'audio/mp4', started_ms: m.base, offset_ms: m.nudge, closed: true };
				S.memo = null; render();
				return putPart(p).then(function () { return putPiece(p.k, 0, m.file); }).then(function () { toast('Sending the voice memo…'); return uploadAll(); }, function () {
					// no room on the phone for a copy: straight from the file
					return uploadPart(p, [{ blob: m.file, seq: 0 }]).then(function () { refreshAudio(); }, function (e) { toast('The voice memo could not be sent: ' + e.message); });
				});
			});
		}

		/* ------------------------------------------------------------ the survey */
		/* Voice-only unless the car is KNOWN to be stopped: Doorhangers' rule says "walk", the last fix is
		   good (within its accuracy limit) and recent, and there have been 12 s of good fixes in a row. Loose GPS in a car,
		   the first seconds of a drive, GPS refused, or no rule at all: voice-only, the safe side. */
		function moving() {
			var sv = S.survey; if (!sv) { return false; }
			if (!sv.pace) { return true; }
			var L = sv.pace.limits || { accM: 15 }, g = sv.lastGood, now = Date.now();
			if (!g || !sv.last || sv.last.acc > L.accM || now - g.t > 15000 || g.t - sv.goodSince < 12000) { return true; }
			return sv.pace.state() === 'drive';
		}
		function startSurvey() {
			if (recall('zrp_safety_ok') !== '1') { S.safety = true; render(); return; }
			if (!navigator.geolocation) { toast('This phone gives no position, so notes cannot be placed.'); return; }
			// iOS starts an AudioContext only inside a tap: made here, used by the level dot once the microphone is on
			try { var AC = window.AudioContext || window.webkitAudioContext; if (AC && canRecord() && !S.ac) { S.ac = new AC(); } } catch (e) { S.ac = null; }
			api('drives', { method: 'POST' }).then(function (d) {
				var P = window.ZDH_PACE;
				S.survey = { id: d.id, mode: canRecord() ? 'record' : 'live', started: Date.now(), watch: null, rec: null, paused: false, speaking: false, micBlocked: false, micErr: '', last: null, prev: null, lastGood: null, goodSince: 0, speakTok: 0, fails: 0, lastErr: '',
					atSpeech: null, track: [], count: 0, lastId: null, heard: '', noted: '', wake: null, part: null, parts: 0,
					pace: P && typeof P.detector === 'function' ? P.detector(C.pace || {}) : null, wasMoving: null, timer: null };
				S.survey.noted = S.survey.mode === 'record' ? 'Say what you see: “every house on this street has a porch”. It is read after the drive.' : 'Say what you see: “every house on this street has a porch”.';
				S.tab = 'survey';
				S.survey.watch = navigator.geolocation.watchPosition(onFix, function (e) { if (S.survey) { S.survey.gpsLost = true; } panelSay(null, 'GPS: ' + (e && e.message ? e.message : 'no position')); }, { enableHighAccuracy: true, maximumAge: 2000, timeout: 30000 });
				S.survey.timer = setInterval(function () { sendTrack(); paintPanel(); }, 60000);
				try { if (navigator.wakeLock && navigator.wakeLock.request) { navigator.wakeLock.request('screen').then(function (w) { if (S.survey) { S.survey.wake = w; } }, function () {}); } } catch (e) {}
				render();
				if (S.survey.mode === 'record') { recStart(); } else { listen(); }
			}, function (e) { toast('The survey could not start: ' + e.message); });
		}
		function pauseSurvey(on) {
			var sv = S.survey; if (!sv) { return; }
			sv.paused = !!on;
			if (sv.mode === 'record') { if (on) { recStop(); } else { sv.micBlocked = false; recStart(); } }
			else if (!on && sv.micStopped) { sv.micStopped = false; sv.fails = 0; listen(); }
			paintPanel();
		}
		/* every minute while driving: the points so far (put back if they did not go) */
		function sendTrack() {
			var sv = S.survey; if (!sv || !sv.track.length) { return; }
			var id = sv.id, pts = sv.track.splice(0);
			api('drives/' + id, { method: 'POST', body: { track: pts } }).then(null, function () { if (S.survey && S.survey.id === id) { S.survey.track = pts.concat(S.survey.track); } });
		}
		function endSurvey() {
			var sv = S.survey; if (!sv) { return; }
			var stopped = sv.mode === 'record' ? recStop() : Promise.resolve();
			var wasMoving = moving();
			S.survey = null;
			S.ended = wasMoving; // ended while moving -- no Review controls until the driver says they have stopped
			try { if (sv.rec) { sv.rec.onend = null; sv.rec.abort(); } } catch (e) {}
			try { navigator.geolocation.clearWatch(sv.watch); } catch (e) {}
			clearInterval(sv.timer);
			try { if (sv.wake) { sv.wake.release(); } } catch (e) {}
			stopLevel();
			var pts = sv.track.splice(0);
			api('drives/' + sv.id, { method: 'POST', body: { track: pts, end: true } }).then(function (r) {
				toast('Survey ended: ' + driveFar(r.distance_m) + (sv.mode === 'record' ? '. Sending the recording to be read…' : ', ' + (r.note_count || 0) + ' notes.'));
				var have = S.drives.some(function (d) { return d.id === sv.id; });
				if (!have) { S.drives.unshift({ id: sv.id, started_at: new Date(sv.started).toISOString().slice(0, 19).replace('T', ' '), ended_at: new Date().toISOString().slice(0, 19).replace('T', ' '), note_count: r.note_count, distance_m: r.distance_m }); }
			}, function () { toast('Survey ended. The last stretch of the drive could not be saved.'); }).then(function () { return stopped; }).then(function () { if (sv.mode === 'record') { uploadAll(); } });
			flushQueue();
			S.tab = wasMoving ? 'survey' : (S.pending.length || sv.mode === 'record' ? 'review' : 'survey');
			try { if (window.speechSynthesis) { window.speechSynthesis.cancel(); } } catch (e) {}
			render();
		}
		function onFix(pos) {
			var sv = S.survey; if (!sv || !pos || !pos.coords) { return; }
			if (sv.gpsLost) { sv.gpsLost = false; panelSay(null, ''); }   // it is back: the line that said it was gone goes too
			var c = pos.coords, t = pos.timestamp || Date.now();
			var fix = { lat: c.latitude, lng: c.longitude, acc: c.accuracy || 0, speed: (c.speed != null && isFinite(c.speed) && c.speed >= 0) ? c.speed : null, heading: null, t: t };
			// heading: the phone's own while moving, else the bearing of the last 15 m or more
			if (c.heading != null && isFinite(c.heading) && fix.speed != null && fix.speed > 1) { fix.heading = c.heading; }
			else if (sv.prev && distM([sv.prev.lat, sv.prev.lng], [fix.lat, fix.lng]) >= 15) { fix.heading = bearing([sv.prev.lat, sv.prev.lng], [fix.lat, fix.lng]); }
			else if (sv.last) { fix.heading = sv.last.heading; }
			if (!sv.prev || distM([sv.prev.lat, sv.prev.lng], [fix.lat, fix.lng]) >= 15) { sv.prev = fix; }
			sv.last = fix;
			var accL = (sv.pace && sv.pace.limits && sv.pace.limits.accM) || 15;
			if (fix.acc <= accL) { if (!sv.lastGood || t - sv.lastGood.t > 45000) { sv.goodSince = t; } sv.lastGood = fix; } else { sv.goodSince = t; } // a loose fix breaks the run
			if (fix.acc <= 50) { sv.track.push([fix.lat, fix.lng, Math.round(t / 1000)]); }
			if (sv.pace) { sv.pace.update(fix.lat, fix.lng, t, fix.acc, fix.speed); }
			var mv = moving();
			if (mv && S.tab !== 'survey') { S.tab = 'survey'; sv.wasMoving = mv; render(); return; } // any tab, back to voice-only
			if (mv !== sv.wasMoving) { sv.wasMoving = mv; render(); }
			else { paintPanel(); }
		}

		/* ------------------------------------------------------------ listening (live mode) */
		function listen() {
			var sv = S.survey; if (!sv || sv.mode !== 'live' || !SR || sv.micBlocked || sv.micStopped || sv.speaking || document.hidden) { return; }
			if (sv.rec && sv.recOn) { return; }
			var rec = sv.rec || new SR();
			if (!sv.rec) {
				rec.lang = (window.ZDZ && window.ZDZ.ui && window.ZDZ.ui.locale) ? window.ZDZ.ui.locale() : 'en-US'; rec.continuous = true; rec.interimResults = true; rec.maxAlternatives = 1;
				rec.onstart = function () { sv.recOn = true; paintPanel(); };
				/* the position for a sentence: the first sign of it (speech start, or its first partial words); a sentence
				   that was a command or said while paused clears it too (Chrome sends speechstart once a
				   session, so a stale position was carried to the next note) */
				var mark = function () { if (sv.last && !sv.atSpeech) { sv.atSpeech = { lat: sv.last.lat, lng: sv.last.lng, acc: sv.last.acc, speed: sv.last.speed, heading: sv.last.heading, t: Date.now() }; } };
				rec.onspeechstart = mark;
				rec.onresult = function (ev) {
					sv.fails = 0; sv.lastErr = '';
					for (var i = ev.resultIndex; i < ev.results.length; i++) {
						var r = ev.results[i], text = (r[0] && r[0].transcript || '').trim();
						if (!text) { continue; }
						mark();
						if (r.isFinal) { heardFinal(text); } else { panelSay(heardLine(text, true), null); }
					}
				};
				rec.onerror = function (e) {
					sv.lastErr = (e && e.error) || 'error';
					if (sv.lastErr === 'not-allowed' || sv.lastErr === 'service-not-allowed') {
						sv.micBlocked = true; panelSay('', 'The microphone is blocked. Allow it for this site, or type notes when parked.'); paintPanel();
					}
				};
				/* iOS and Chrome end recognition on their own: carry on, but back off on errors (a "network"
				   or "audio-capture" error restarted every 300 ms forever); after 8 failures in a row, stop and say so */
				rec.onend = function () {
					sv.recOn = false;
					if (S.survey !== sv || sv.speaking || sv.micBlocked) { paintPanel(); return; }
					var benign = !sv.lastErr || sv.lastErr === 'no-speech' || sv.lastErr === 'aborted';
					sv.fails = benign ? 0 : sv.fails + 1;
					if (sv.fails >= 8) { sv.micStopped = true; panelSay('', sv.lastErr === 'network' ? 'Listening needs signal. Tap Resume to try again.' : 'The microphone keeps stopping (' + sv.lastErr + '). Tap Resume to try again.'); paintPanel(); return; }
					paintPanel();
					setTimeout(listen, benign ? 300 : Math.min(30000, 300 * Math.pow(2, sv.fails)));
					sv.lastErr = '';
				};
				sv.rec = rec;
			}
			try { rec.start(); } catch (e) { /* already started */ }
		}
		document.addEventListener('visibilitychange', function () { if (!document.hidden) { listen(); } });
		function heardFinal(text) {
			var sv = S.survey; if (!sv) { return; }
			var c = command(text);
			if (c) { sv.atSpeech = null; panelSay(heardLine(text), null); runCommand(c); return; }
			if (sv.paused) { sv.atSpeech = null; panelSay(heardLine(text), 'Paused: say “resume” to note again.'); return; }
			addNote(text, false);
		}
		function addNote(text, typed) {
			var sv = S.survey, at = (sv && sv.atSpeech && !typed) ? sv.atSpeech : (sv && sv.last) || null;
			if (sv) { sv.atSpeech = null; }
			if (!at) { panelSay(heardLine(text), 'No GPS position yet: say it again in a moment.'); speak('No position yet. Say it again.'); return; }
			if (queue().length >= QMAX) { panelSay(heardLine(text), 'This phone is holding ' + QMAX + ' notes waiting for signal: not noted.'); speak('Not noted. The phone is full.'); return; }
			var item = { client_id: cid(), drive_id: sv ? sv.id : 0, lat: at.lat, lng: at.lng, acc: Math.round(at.acc || 0), speed: at.speed, heading: at.heading, said: text, said_at_ms: at.t || Date.now(), typed: typed ? 1 : 0 };
			var q = queue(); q.push(item); saveQueue(q);
			panelSay(heardLine(text), 'Noting…'); // a code is not shown on the screen
			flushQueue();
		}

		/* ------------------------------------------------------------ painting */
		function badge() { var n = S.pending.length + queue().length; return n ? '<span class="zrp-badge" aria-label="' + n + ' to review">' + n + '</span>' : ''; }
		function paintBadge() { var b = root.querySelector('[data-tab="review"]'); if (b) { b.innerHTML = 'Review' + badge(); } }
		function panelSay(heard, noted) {
			var sv = S.survey; if (!sv) { return; }
			if (heard !== null && heard !== undefined) { sv.heard = heard; }
			if (noted !== null && noted !== undefined) { sv.noted = noted; }
			paintPanel();
		}
		function paintPanel() {
			var sv = S.survey; if (!sv) { return; }
			var st = root.querySelector('#zrp-state'), he = root.querySelector('#zrp-heard'), no = root.querySelector('#zrp-noted'), me = root.querySelector('#zrp-meta'), pb = root.querySelector('#zrp-pause');
			if (!st) { return; }
			var secs = Math.round((Date.now() - sv.started) / 1000), q = queue().length, label, live;
			if (sv.mode === 'record') {
				live = !!(sv.part && sv.part.started && !sv.paused);
				label = sv.micBlocked ? 'Microphone blocked' : sv.paused ? 'Paused (not recording)' : live ? 'Recording' : 'Starting the microphone…';
				he.textContent = sv.micErr || (live ? 'Speak your notes as you drive.' : '');
			} else {
				live = SR && sv.recOn && !sv.paused && !sv.micBlocked;
				label = sv.micBlocked ? 'Microphone blocked' : sv.micStopped ? 'Not listening' : !SR ? 'This browser cannot listen' : sv.paused ? 'Paused' : sv.speaking ? 'Reading back…' : live ? 'Listening' : 'Starting the microphone…';
				he.textContent = sv.heard || '';
			}
			st.innerHTML = '<span class="zrp-dot' + (live ? ' is-live' : '') + '" aria-hidden="true"></span><span>' + esc(label) + '</span>';
			no.textContent = sv.noted || '';
			me.textContent = (sv.mode === 'record' ? 'Part ' + Math.max(1, sv.parts) : sv.count + ' note' + (sv.count === 1 ? '' : 's')) + ' · ' + Math.floor(secs / 60) + ' min' + (sv.last ? ' · GPS ±' + Math.round(sv.last.acc) + ' m' : ' · waiting for GPS') + (q ? ' · ' + q + ' waiting for signal' : '');
			var off = sv.paused || sv.micStopped;
			if (pb) { pb.textContent = off ? 'Resume' : 'Pause'; pb.classList.toggle('is-on', !!off); pb.setAttribute('aria-pressed', off ? 'true' : 'false'); }
		}
		function render() {
			var tabs = (hasStart() ? [['start', 'Start']] : []).concat(S.planCfg ? [['plan', 'Plan']] : []).concat([['survey', 'Survey'], ['review', 'Review' + badge()], ['map', 'Map']]);
			if (S.tab !== 'start' && window.ZRP_Trailer && window.ZRP_Trailer.leave) { window.ZRP_Trailer.leave(); }
			if (S.tab !== 'start' && S.zones && !S.trCfg) { window.ZRP_Zones.leave(); }
			if (S.codesReady) { tabs.push(['codes', 'Codes']); }
			root.innerHTML = '<div class="zrp-head"><h2 class="zrp-title">Route Planner</h2><p class="zrp-sub">' + (S.trCfg && S.trCfg.park !== 0 ? 'Park the trailer, plan routes, survey a street.' : S.planCfg ? 'Plan door-hanger routes, or drive a neighborhood and say what you see.' : 'Drive a neighborhood and say what you see.') + '</p>' +
				'<div class="zrp-tabs' + (hasStart() ? ' has-start' : '') + '" role="tablist">' + tabs.map(function (t) { return '<button type="button" class="zrp-tab" role="tab" data-tab="' + t[0] + '" aria-selected="' + (S.tab === t[0]) + '">' + t[1] + '</button>'; }).join('') + '</div></div>' +
				'<div class="zrp-main" id="zrp-main"></div><div class="zrp-sr" aria-live="polite" id="zrp-live"></div>';
			root.querySelectorAll('.zrp-tab').forEach(function (b) { b.addEventListener('click', function () { if (S.ended && b.getAttribute('data-tab') !== 'survey') { toast('Tap “I have pulled over” first.'); return; } if (S.survey && moving() && b.getAttribute('data-tab') !== 'survey') { toast('Voice only while driving. Pull over to use the other tabs.'); return; } S.tab = b.getAttribute('data-tab'); render(); }); });
			if (S.tab !== 'map' && S.map) { try { S.map.remove(); } catch (e) {} S.map = null; }
			if (S.pmap) { try { S.pmap.remove(); } catch (e) {} S.pmap = null; if (S.plan) { S.plan.layers = null; } } // the Plan tab builds its map again
			var main = root.querySelector('#zrp-main');
			if (!S.booted) {
				// A start that failed says so with a way on (Try again) and, when the answer came from in front of
				// the site, a line to pass on; a start that is waiting to ask again says that, not "Loading…". Only the
				// sentence is the alert, so the line under it is not read out again each time the card is drawn.
				main.innerHTML = S.err
					? '<div class="zrp-card"><p role="alert">' + esc(S.err) + '</p><div class="zrp-row"' + (S.errRef ? ' style="margin-bottom:.7rem"' : '') + '><button type="button" class="zrp-btn zrp-btn-primary" id="zrp-again">Try again</button></div>' + (S.errRef ? '<p class="zrp-help">' + esc(S.errRef) + '</p>' : '') + '</div>'
					: (S.wait ? '<div class="zrp-card" role="status"><p class="zrp-help"><span class="zdz-loading-spinner" aria-hidden="true"></span> ' + esc(S.wait) + '</p></div>' : '<div class="zrp-card"><p class="zrp-help">Loading…</p></div>');
				var ag = main.querySelector('#zrp-again');
				if (ag) { ag.addEventListener('click', function () { S.pressed = true; boot(); }); }
				// the press took the button away: keep the place for a keyboard or a screen reader (the card while it
				// loads, the button again if it comes back)
				if (S.pressed) {
					if (ours()) {
						if (!ag) { main.setAttribute('tabindex', '-1'); }
						try { (ag || main).focus({ preventScroll: true }); } catch (x) {}
					}
					if (ag) { S.pressed = false; }
				}
				return;
			}
			if (S.tab === 'start' && hasStart()) { renderStart(main); }
			else if (S.tab === 'plan' && S.planCfg) { renderPlan(main); }
			else if (S.tab === 'review') { renderReview(main); }
			else if (S.tab === 'map') { renderMap(main); }
			else if (S.tab === 'codes') { renderCodes(main); }
			else { renderSurvey(main); }
		}
		function recsHtml() {
			var mine = S.audio.slice(0, 8);
			if (!mine.length && !S.upMsg && !S.uploading) { return '<div id="zrp-recs"></div>'; }
			return '<div class="zrp-card" id="zrp-recs"><h2>Recordings</h2>' + (S.uploading && !S.upMsg ? '<p class="zrp-help">Sending…</p>' : '') + (S.upMsg ? '<p class="zrp-help">' + esc(S.upMsg) + '</p>' : '') +
				(S.reads ? '' : '<p class="zrp-help">Reading recordings needs a transcription service connected to the site; they wait on the site until then.</p>') +
				mine.map(function (a) {
					return '<p class="zrp-rec" data-id="' + (+a.id) + '"><strong>' + esc(a.kind === 'memo' ? 'Voice memo' : 'Drive recording, part ' + ((+a.part) + 1)) + '</strong> · ' + esc(stamp(a.at)) + ' · ' + esc(a.says) +
						(a.status === 'done' ? ' · ' + (+a.notes) + ' note' + (a.notes === 1 ? '' : 's') + (a.how === 'rules' ? ' (read by rules: the reader\'s model was not available)' : '') : '') +
						(a.error && a.status !== 'done' ? '<br><small>' + esc(a.error) + '</small>' : '') +
						(a.status === 'failed' ? ' <button type="button" class="zrp-chip" data-retry="' + (+a.id) + '">Try again</button>' : '') + '</p>';
				}).join('') + '</div>';
		}
		function paintRecs() {
			var el = root.querySelector('#zrp-recs');
			if (!el || (S.survey && moving())) { return; }
			var tmp = document.createElement('div'); tmp.innerHTML = recsHtml();
			if (tmp.firstChild) { el.replaceWith(tmp.firstChild); wireRecs(); }
		}
		function wireRecs() {
			root.querySelectorAll('[data-retry]').forEach(function (b) { b.addEventListener('click', function () { b.disabled = true; api('audio/' + b.getAttribute('data-retry'), { method: 'POST', body: { op: 'retry' } }).then(function (r) { upsertAudio(r); refreshAudio(); }, function (e) { b.disabled = false; toast(e.message); }); }); });
		}
		function memoHtml() {
			var m = S.memo;
			var drives = S.drives.filter(function (d) { return d.status !== 'running'; }).slice(0, 8);
			if (!m) {
				if (!drives.length) { return ''; }
				return '<div class="zrp-card"><h2>Add a voice memo</h2><p class="zrp-help">Recorded the drive with Voice Memos instead? Pick the drive, then the file: it is placed on the drive by time.</p>' +
					'<div class="zrp-row"><label class="zrp-sr" for="zrp-memo-drive">Drive</label><select class="zrp-scope" id="zrp-memo-drive">' + drives.map(function (d) { return '<option value="' + (+d.id) + '">' + esc(stamp(d.started_at)) + ' · ' + driveFar(d.distance_m) + '</option>'; }).join('') + '</select>' +
					'<label class="zrp-btn zrp-btn-quiet" for="zrp-memo-file">Choose the file</label><input class="zrp-sr" id="zrp-memo-file" type="file" accept="audio/*,.m4a,.mp3,.wav,.aac,.caf"></div></div>';
			}
			var span = driveSpan(m.drive);
			return '<div class="zrp-card"><h2>Voice memo</h2><p>' + esc(m.file.name) + (m.dur ? ' · ' + mmss(m.dur) : '') + '</p>' +
				(m.base ? '<p>Starts at <strong>' + esc(clock(m.base + m.nudge)) + '</strong> <small>(' + esc(m.from) + (m.nudge ? ', moved ' + (m.nudge > 0 ? '+' : '−') + mmss(Math.abs(m.nudge) / 1000) : '') + ')</small>. The drive began ' + esc(clock(span[0])) + '.</p>' +
					'<p class="zrp-help">Check the start before sending: it decides which street each sentence lands on.</p>' +
					'<div class="zrp-row">' + [[-60000, '−1 min'], [-10000, '−10 s'], [10000, '+10 s'], [60000, '+1 min']].map(function (x) { return '<button type="button" class="zrp-chip" data-nudge="' + x[0] + '">' + x[1] + '</button>'; }).join('') +
					'<button type="button" class="zrp-chip" data-nudge="start">Drive\'s start</button></div>' +
					'<div class="zrp-row" style="margin-top:.6rem"><button type="button" class="zrp-btn zrp-btn-primary" id="zrp-memo-send">Send to be read</button><button type="button" class="zrp-btn zrp-btn-quiet" id="zrp-memo-cancel">Cancel</button></div>'
					: '<p class="zrp-help">Reading the file…</p>') + '</div>';
		}
		function wireMemo(main) {
			var f = main.querySelector('#zrp-memo-file');
			if (f) { f.addEventListener('change', function () { var file = f.files && f.files[0], id = +main.querySelector('#zrp-memo-drive').value, d = S.drives.filter(function (x) { return x.id === id; })[0]; if (file && d) { pickMemo(file, d); } }); }
			main.querySelectorAll('[data-nudge]').forEach(function (b) { b.addEventListener('click', function () { var v = b.getAttribute('data-nudge'), m = S.memo; if (!m) { return; } if (v === 'start') { m.nudge = driveSpan(m.drive)[0] - m.base; } else { m.nudge += +v; } render(); }); });
			var s = main.querySelector('#zrp-memo-send'); if (s) { s.addEventListener('click', sendMemo); }
			var c = main.querySelector('#zrp-memo-cancel'); if (c) { c.addEventListener('click', function () { S.memo = null; render(); }); }
		}
		function renderSurvey(main) {
			var sv = S.survey;
			var rec = canRecord();
			if (S.safety && !sv) {
				main.innerHTML = '<div class="zrp-card zrp-safety" role="alertdialog" aria-labelledby="zrp-safety-h"><h2 id="zrp-safety-h">Before you drive</h2>' +
					'<p><strong>Only speak while the car moves. Never type or tap</strong> (the two big buttons are the only ones). The screen goes voice-only when you are moving.</p><ul>' +
					'<li>Say what you see: “every house on this street has a porch”, “this side is gated”, “this house has a no soliciting sign”.</li>' +
					(rec ? '<li>The phone records the drive like a voice memo; it is read after the drive. Say “scratch that” to take back what you just said.</li>'
						: '<li>Say “scratch that” to take back the last note, “keep that” to confirm it, “pause listening”, “resume”, “end survey”.</li>') +
					'<li>A gate code: “the gate code is 1 2 3 4”. It is sealed at once and never shown on a note.</li>' +
					'<li>Describe homes, never people: no names, plates or faces.</li></ul>' +
					'<div class="zrp-row"><button type="button" class="zrp-btn zrp-btn-primary" id="zrp-safety-ok">I understand, start</button><button type="button" class="zrp-btn zrp-btn-quiet" id="zrp-safety-no">Not now</button></div></div>';
				main.querySelector('#zrp-safety-ok').addEventListener('click', function () { store('zrp_safety_ok', '1'); S.safety = false; startSurvey(); });
				main.querySelector('#zrp-safety-no').addEventListener('click', function () { S.safety = false; render(); });
				return;
			}
			if (!sv && S.ended) {
				main.innerHTML = '<div class="zrp-drive zdz-pair" role="region" aria-label="Drive ended"><div class="zrp-drive-state"><span>Drive ended</span></div>' +
					'<p class="zrp-noted">' + (S.upMsg ? esc(S.upMsg) : 'The recording is being sent to be read.') + ' Review your notes once you have pulled over.</p>' +
					'<div class="zrp-drive-btns" style="grid-template-columns:1fr"><button type="button" class="zrp-big" id="zrp-parked">I have pulled over</button></div></div>';
				main.querySelector('#zrp-parked').addEventListener('click', function () { S.ended = false; S.tab = 'review'; render(); });
				return;
			}
			if (!sv) {
				main.innerHTML = '<div class="zrp-card"><h2>Survey drive</h2><p>Drive through a neighborhood and say what the homes have: the features your survey listens for (Zorderz → Route Planner), a gated HOA, no-soliciting signs. Each note lands on the street you said it on, ready for planning door-hanger routes.</p>' +
					(rec ? '<p class="zrp-help">The phone records the drive; the transcription service reads it afterwards and places every sentence on the street you were on.</p>'
						: (SR ? '' : '<p class="zrp-help"><strong>This browser cannot listen</strong> (Safari on an iPhone or Chrome can). You can still type notes when parked.</p>')) +
					(S.snap ? '' : '<p class="zrp-help">Streets come from Doorhangers. Until it is on, notes are kept where they were said and placed on their street later.</p>') +
					'<button type="button" class="zrp-btn zrp-btn-primary zrp-btn-start" id="zrp-start">Start survey drive</button></div>' +
					recsHtml() + memoHtml() +
					(S.drives.length ? '<div class="zrp-card"><h2>Recent drives</h2>' + S.drives.slice(0, 5).map(function (d) { return '<p class="zrp-help">' + esc(stamp(d.started_at)) + ' · ' + (+d.note_count || 0) + ' notes · ' + driveFar(d.distance_m) + '</p>'; }).join('') + '</div>' : '');
				main.querySelector('#zrp-start').addEventListener('click', startSurvey);
				wireRecs(); wireMemo(main);
				return;
			}
			var mv = moving();
			main.innerHTML = '<div class="zrp-drive zdz-pair" role="region" aria-label="Survey drive">' +
				'<div class="zrp-drive-state" id="zrp-state"></div>' +
				'<p class="zrp-heard" id="zrp-heard" aria-live="polite"></p><p class="zrp-noted" id="zrp-noted" aria-live="polite"></p><p class="zrp-drive-meta" id="zrp-meta"></p>' +
				'<div class="zrp-drive-btns"><button type="button" class="zrp-big" id="zrp-pause" aria-pressed="false">Pause</button><button type="button" class="zrp-big" id="zrp-end">End survey</button></div>' +
				(mv ? '<p class="zrp-voice-only">Moving: voice only. Just speak.</p>' : '<p class="zrp-says">' + (sv.mode === 'record' ? 'Say “scratch that” to take back what you just said. Pause stops the recording.' : 'Say “scratch that”, “keep that”, “pause listening”, “resume” or “end survey”.') + '</p>') + '</div>' +
				(mv || sv.mode === 'record' ? '' : '<div class="zrp-card"><h2>Parked</h2><p class="zrp-help">You can type a note while the car is stopped.</p><form class="zrp-row" id="zrp-typeform"><input class="zrp-type" id="zrp-type" type="text" maxlength="300" placeholder="e.g. no sidewalk on this side" aria-label="Type a note"><button class="zrp-btn" type="submit">Note it</button></form></div>');
			main.querySelector('#zrp-pause').addEventListener('click', function () { var v = S.survey; if (!v) { return; } if (v.mode === 'record') { pauseSurvey(!v.paused); } else { runCommand(v.paused || v.micStopped ? 'resume' : 'pause'); } });
			main.querySelector('#zrp-end').addEventListener('click', endSurvey);
			var tf = main.querySelector('#zrp-typeform');
			if (tf) { tf.addEventListener('submit', function (e) { e.preventDefault(); if (moving()) { toast('Voice only while driving.'); return; } var i = main.querySelector('#zrp-type'), v = i.value.trim(); if (v) { addNote(v, true); i.value = ''; } }); }
			paintPanel();
		}
		function renderReview(main) {
			if (S.survey && moving()) { main.innerHTML = '<div class="zrp-pull">Pull over to review your notes. While the car moves the Route Planner only listens.</div>'; return; }
			var q = queue();
			var html = '<div class="zrp-card"><h2>Review</h2><p class="zrp-help">Tags count only once you confirm them. Tap a tag to keep or drop it.</p></div>';
			html += recsHtml();
			if (q.length) { html += '<div class="zrp-card"><p>' + q.length + ' note' + (q.length === 1 ? '' : 's') + ' waiting on this phone for signal.</p><button type="button" class="zrp-btn" id="zrp-flush">Send now</button></div>'; }
			if (!S.pending.length) { html += '<p class="zrp-empty">Nothing to review.</p>'; }
			html += S.pending.map(function (n) {
				var chosen = n._pick || n.suggested || [];
				var chips = S.vocab.filter(function (v) { return chosen.indexOf(v.slug) !== -1 || (n._more); }).map(function (v) {
					return '<button type="button" class="zrp-chip" data-tag="' + esc(v.slug) + '" aria-pressed="' + (chosen.indexOf(v.slug) !== -1) + '">' + esc(v.label) + (v.product_label ? ' <small>' + esc(v.product_label) + '</small>' : '') + '</button>';
				}).join('');
				// a tag flagged "ask" leaves the kind open: an unsaid one asks
				// a tag flagged "ask" names its own choices (the vocabulary row's choice slugs): the person says which
				var askTag = chosen.filter(function (t) { return hasFlag(t, 'ask'); })[0], askV = askTag ? vocabOf(askTag) : null;
				var askChoices = askV && askV.choices ? askV.choices.filter(function (c) { return !!vocabOf(c); }) : [];
				var ask = askChoices.length ? '<div class="zrp-ask" role="group" aria-label="Which kind?"><span>Which kind?</span> ' + askChoices.map(function (c) { return '<button type="button" class="zrp-chip" data-swap="' + esc(c) + '">' + esc(vocabOf(c).label) + '</button>'; }).join(' ') + '</div>' : '';
				var gated = chosen.filter(function (t) { return hasFlag(t, 'code'); }).length && S.codesReady && !/code sealed/.test(n.said) ? '<form class="zrp-row zrp-codeform" autocomplete="off"><label class="zrp-sr" for="zrp-code-' + (+n.id) + '">Gate code</label><input class="zrp-type zrp-secret" id="zrp-code-' + (+n.id) + '" type="text" inputmode="text" autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false" data-lpignore="true" data-1p-ignore="true" data-bwignore="true" maxlength="20" placeholder="Gate code, if you know it"><button type="submit" class="zrp-btn zrp-btn-quiet">Seal it</button></form>' : '';
				var scopes = SCOPES.map(function (s) { return '<option value="' + s + '"' + (n.scope === s ? ' selected' : '') + '>' + esc(SCOPE_WORDS[s]) + '</option>'; }).join('');
				if (SCOPES.indexOf(n.scope) === -1) { scopes = '<option value="' + esc(n.scope) + '" selected>' + esc(SCOPE_WORDS[n.scope] || n.scope) + '</option>' + scopes; }
				return '<div class="zrp-note" data-id="' + n.id + '"><p class="zrp-note-said">“' + esc(n.said) + '”' + (n.source === 'audio' ? ' <small class="zrp-src">from the recording</small>' : '') + '</p>' +
					'<p class="zrp-note-where' + (n.snapped ? '' : ' is-unknown') + '">' + (n.snapped ? esc(n.street) + (n.house ? ' · ' + esc(n.house) : '') + (n.zip ? ' · ' + esc(n.zip) : '') : 'Street not known yet') + ' · ' + esc(stamp(n.at)) + '</p>' +
					'<div class="zrp-chips">' + (chips || '<span class="zrp-help">No tag heard.</span>') + (n._more ? '' : ' <button type="button" class="zrp-chip" data-more="1">+ Tag</button>') + '</div>' + ask + gated +
					'<div class="zrp-row"><label class="zrp-sr" for="zrp-sc-' + n.id + '">Scope</label><select class="zrp-scope" id="zrp-sc-' + n.id + '">' + scopes + '</select>' +
					'<button type="button" class="zrp-btn zrp-btn-primary" data-act="confirm">Confirm</button><button type="button" class="zrp-btn zrp-btn-quiet" data-act="discard">Discard</button></div></div>';
			}).join('');
			if (S.retracted.length) {
				html += '<div class="zrp-card"><button type="button" class="zrp-btn zrp-btn-quiet" id="zrp-taken" aria-expanded="' + S.showTaken + '">Taken back (' + S.retracted.length + ')</button>' +
					(S.showTaken ? '<p class="zrp-help">Words a “scratch that” took back. Undo puts one back on the list; they go by themselves after 30 days.</p>' + S.retracted.map(function (n) {
						return '<p class="zrp-taken" data-id="' + n.id + '">“' + esc(n.said) + '”' + (n.why ? ' <small>' + esc(n.why) + '</small>' : '') + ' <button type="button" class="zrp-chip" data-undo="' + n.id + '">Undo</button></p>';
					}).join('') : '') + '</div>';
			}
			main.innerHTML = html;
			wireRecs();
			var fl = main.querySelector('#zrp-flush'); if (fl) { fl.addEventListener('click', function () { flushQueue().then(function () { render(); }); }); }
			var tk = main.querySelector('#zrp-taken'); if (tk) { tk.addEventListener('click', function () { S.showTaken = !S.showTaken; render(); }); }
			main.querySelectorAll('[data-undo]').forEach(function (b) {
				b.addEventListener('click', function () {
					var id = +b.getAttribute('data-undo'); b.disabled = true;
					api('notes/' + id, { method: 'POST', body: { op: 'restore' } }).then(function (n) { S.retracted = S.retracted.filter(function (x) { return x.id !== id; }); S.pending.unshift(n); toast('Put back.'); render(); }, function (e) { b.disabled = false; toast(e.message); });
				});
			});
			main.querySelectorAll('.zrp-note').forEach(function (el) {
				var id = +el.getAttribute('data-id'), n = S.pending.filter(function (p) { return p.id === id; })[0];
				if (!n) { return; }
				el.querySelectorAll('.zrp-chip[data-tag], .zrp-chip[data-more]').forEach(function (b) {
					b.addEventListener('click', function () {
						if (b.getAttribute('data-more')) { n._more = true; n._pick = (n._pick || (n.suggested || []).slice()); render(); return; }
						var t = b.getAttribute('data-tag'), pick = n._pick || (n.suggested || []).slice(), i = pick.indexOf(t);
						if (i === -1) { pick.push(t); } else { pick.splice(i, 1); }
						n._pick = pick; b.setAttribute('aria-pressed', i === -1 ? 'true' : 'false');
						if (hasFlag(t, 'ask') || hasFlag(t, 'code')) { render(); }
					});
				});
				el.querySelectorAll('[data-swap]').forEach(function (b) {
					b.addEventListener('click', function () {
						var pick = (n._pick || (n.suggested || []).slice()).filter(function (t) { return !hasFlag(t, 'ask'); });
						if (pick.indexOf(b.getAttribute('data-swap')) === -1) { pick.push(b.getAttribute('data-swap')); }
						n._pick = pick; render();
					});
				});
				var cf = el.querySelector('.zrp-codeform');
				if (cf) {
					cf.addEventListener('submit', function (e) {
						e.preventDefault(); var inp = cf.querySelector('input'), v = inp.value.trim(); if (!v) { return; }
						inp.value = ''; // never kept on the page
						api('codes', { method: 'POST', body: { code: v, kind: 'gate', note_id: n.id, label: n.street || '' } }).then(function (c) { S.codes.unshift(c); n.said = n.said + ' [gate code sealed]'; toast('Sealed. It opens for the administrators and for whoever walks a route there that day.'); render(); }, function (er) { toast('Not sealed: ' + er.message); });
					});
				}
				el.querySelectorAll('[data-act]').forEach(function (b) {
					b.addEventListener('click', function () {
						var act = b.getAttribute('data-act'), body = { op: act, scope: el.querySelector('.zrp-scope').value };
						if (act === 'confirm') { body.tags = n._pick || n.suggested || []; }
						b.disabled = true;
						api('notes/' + id, { method: 'POST', body: body }).then(function (r) {
							S.pending = S.pending.filter(function (p) { return p.id !== id; });
							toast(act === 'confirm' ? 'Kept: ' + describe(r) : 'Discarded.');
							render();
						}, function (e) { b.disabled = false; toast('Not saved: ' + e.message); });
					});
				});
			});
		}
		function renderCodes(main) {
			if (S.survey && moving()) { main.innerHTML = '<div class="zrp-pull">Pull over to see gate codes.</div>'; return; }
			main.innerHTML = '<div class="zrp-card"><h2>Gate codes</h2><p class="zrp-help">Codes said on a drive or typed on Review are sealed on the site. One opens for the administrators, and for whoever is walking a Doorhangers route through that street that day. Every opening is written down. A code is never printed on an invoice, an estimate or the website.</p></div>' +
				(S.invoiceCodes ? '<div id="zrp-inv"></div>' : '') +
				'<div id="zrp-codes"><p class="zrp-help">Loading…</p></div>';
			if (S.invoiceCodes) { invoiceStatus(main); }
			api('codes').then(function (r) {
				S.codes = r.codes || [];
				var box = main.querySelector('#zrp-codes'); if (!box) { return; }
				box.innerHTML = S.codes.length ? S.codes.map(function (c) {
					var when = c.source === 'invoice' ? ' · written on an invoice of ' + esc(fullDay(c.added)) + (c.by ? ', brought in by ' + esc(c.by) : '') : ' · added ' + esc(c.added) + (c.by ? ' by ' + esc(c.by) : '');
					return '<div class="zrp-note" data-id="' + (+c.id) + '"><p class="zrp-note-said">' + esc(c.label || c.street || 'Gate') + ' <small>' + esc(c.kind) + ' code</small></p>' +
						'<p class="zrp-note-where">' + esc(c.street || 'Street not known') + (c.zip ? ' · ' + esc(c.zip) : '') + when + (c.opened != null ? ' · opened ' + (+c.opened) + '×' : '') + '</p>' +
						'<p class="zrp-code-shown" aria-live="polite"></p><div class="zrp-row">' + (c.may_open ? '<button type="button" class="zrp-btn" data-reveal="' + (+c.id) + '">Show code</button>' : '<span class="zrp-help">Opens on the day you walk a route here.</span>') +
						(C.isAdmin ? ' <button type="button" class="zrp-btn zrp-btn-quiet" data-del="' + (+c.id) + '">Delete</button>' : '') + '</div></div>';
				}).join('') : '<p class="zrp-empty">No codes on file.</p>';
				box.querySelectorAll('[data-reveal]').forEach(function (b) {
					b.addEventListener('click', function () {
						var id = b.getAttribute('data-reveal'), out = b.closest('.zrp-note').querySelector('.zrp-code-shown');
						b.disabled = true;
						api('codes/' + id + '/reveal', { method: 'POST' }).then(function (r) {
							out.textContent = r.code; out.classList.add('is-on');
							setTimeout(function () { out.textContent = ''; out.classList.remove('is-on'); b.disabled = false; }, 30000); // shown for 30 s, never kept
						}, function (e) { b.disabled = false; toast(e.message); });
					});
				});
				box.querySelectorAll('[data-del]').forEach(function (b) {
					b.addEventListener('click', function () { b.disabled = true; api('codes/' + b.getAttribute('data-del') + '/delete', { method: 'POST' }).then(function () { render(); }, function (e) { b.disabled = false; toast(e.message); }); });
				});
			}, function (e) { var box = main.querySelector('#zrp-codes'); if (box) { box.innerHTML = '<p>' + esc('The codes could not be loaded: ' + e.message) + '</p>'; } });
		}
		/* The administrators bring in the codes that the business's own invoices hold for homes on private streets. The Charts hub
		   prepares them, sealed to this site. Check changes nothing: it lists the streets a code was found on, with its kind and
		   the invoice's date, never the code. A street can be left out. Bring them in, offered only after a check of the same
		   preparation, seals the rest into the vault, a page at a time. */
		var CODE_KIND = { gate: 'gate', lockbox: 'lockbox', alarm: 'alarm', door: 'door', keypad: 'keypad' };
		function kindsText(k) { return Object.keys(CODE_KIND).filter(function (x) { return k && k[x]; }).map(function (x) { return k[x] + ' ' + CODE_KIND[x]; }).join(', '); }
		/* A day with its year: how old a code is is what matters here */
		function fullDay(ymd) { try { var d = new Date(String(ymd) + 'T12:00:00'); return isNaN(d.getTime()) ? String(ymd) : d.toLocaleDateString([], { year: 'numeric', month: 'short', day: 'numeric' }); } catch (e) { return String(ymd); } }
		function plural(n, one, more) { return n + ' ' + (n === 1 ? one : (more || one + 's')); }
		function invoiceCounts(c, brought) {
			if (!c) { return ''; }
			var said = c.codes ? (brought ? 'Brought in ' : 'Found ') + plural(c.codes, 'new code') + ' on ' + plural(c.streets, 'private street') + ' (' + kindsText(c.by_kind) + ').' : (brought ? 'Nothing new to bring in.' : 'No new codes.');
			if (c.known) { said += ' ' + c.known + ' already on file.'; }
			if (c.more) { said += ' ' + c.more + ' more are past what one review shows: they come up in the next one.'; }
			if (c.lost || c.failed) { said += ' ' + (c.lost + c.failed) + ' could not be kept.'; }
			return said;
		}
		/* The review: one row for each street, with its switch */
		function invoiceQueue(rows) {
			if (!rows || !rows.length) { return ''; }
			return '<ul class="zrp-inv-list" aria-label="Codes to review, by street">' + rows.map(function (x) {
				return '<li class="zrp-row' + (x.out ? ' is-out' : '') + '"><span><strong>' + esc(x.street) + '</strong>' + (x.zip ? ' ' + esc(x.zip) : '') + '<br><span class="zrp-help">' + esc(kindsText(x.by_kind)) + (x.newest ? ' · invoice of ' + esc(fullDay(x.newest)) : '') + '</span></span>' +
					'<button type="button" class="zrp-btn zrp-btn-quiet" data-leave="' + esc(x.key) + '" aria-pressed="' + !!x.out + '">' + (x.out ? 'Left out. Put back' : 'Leave out') + '</button></li>';
			}).join('') + '</ul>';
		}
		function invoiceStatus(main) {
			var slot = main.querySelector('#zrp-inv'); if (!slot) { return; }
			var card = function (html) { slot.innerHTML = '<div class="zrp-card zrp-inv"><h2>Gate codes from invoices</h2>' + html + '</div>'; };
			api('codes/invoices').then(function (r) {
				if (!main.querySelector('#zrp-inv') || !r.available) { return; }
				var p = r.prepared || {}, rows = r.queue || [], html = '';
				if (r.failed) {   // not read: never "nothing prepared"
					card('<p class="zrp-help">' + esc(r.message || 'Not read just now.') + '</p><div class="zrp-row"><button type="button" class="zrp-btn zrp-btn-quiet" data-inv-again>Try again</button></div>');
				} else if (!r.ready) {
					card('<p class="zrp-help">' + (r.expired ? 'The codes prepared on the Charts hub have expired.' : 'Nothing is prepared yet.') + ' On the Charts hub, run “gates scan”, then come back here.</p>');
				} else {
					var todo = rows.filter(function (x) { return !x.out; }).reduce(function (n, x) { return n + (+x.codes || 0); }, 0), again = r.brought && r.brought.counts && (r.brought.counts.failed || r.brought.counts.lost);
					html += '<p class="zrp-help">The Charts hub found ' + plural(+p.passages || 0, 'note') + ' that may hold a code, on ' + plural(+p.streets || 0, 'private street') + ' (prepared ' + esc(dayText(String(r.made || '').slice(0, 10))) + (r.expires ? ', good until ' + esc(dayText(r.expires)) : '') + '). Check lists them by street and changes nothing.</p>' +
						(r.checked ? '<p class="zrp-inv-said">Checked: ' + esc(invoiceCounts(r.checked.counts, false)) + '</p>' : '') +
						(r.brought ? '<p class="zrp-inv-said">' + esc(invoiceCounts(r.brought.counts, true)) + '</p>' : '') +
						(r.vault ? '' : '<p class="zrp-help">The site’s code vault is not ready, so no code can be read or kept.</p>') + invoiceQueue(rows) +
						'<p class="zrp-help">A gate code opens for the administrators, and for whoever walks a Doorhangers route through that street that day. Every other code opens for the administrators only.</p>' +
						'<p class="zrp-inv-run" aria-live="polite"></p><div class="zrp-row">' +
						'<button type="button" class="zrp-btn' + (r.checked ? ' zrp-btn-quiet' : '') + '" data-inv="check"' + (r.vault ? '' : ' disabled') + '>' + (r.checked ? 'Check again' : 'Check (changes nothing)') + '</button>' +
						(r.checked && r.vault && (todo || again) ? ' <button type="button" class="zrp-btn" data-inv="bring">' + (again ? 'Bring them in again' : 'Bring them in (' + todo + ')') + '</button>' : '') + '</div>';
					card(html);
				}
				slot.querySelectorAll('[data-inv]').forEach(function (b) { b.addEventListener('click', function () { invoiceRun(main, b.getAttribute('data-inv')); }); });
				slot.querySelectorAll('[data-leave]').forEach(function (b) { b.addEventListener('click', function () {
					b.disabled = true;
					api('codes/invoices/leave', { method: 'POST', body: { street: b.getAttribute('data-leave'), out: b.getAttribute('aria-pressed') !== 'true' } }).then(function () { invoiceStatus(main); }, function (e) { b.disabled = false; toast(e.message); });
				}); });
				var ag = slot.querySelector('[data-inv-again]'); if (ag) { ag.addEventListener('click', function () { invoiceStatus(main); }); }
			}, function (e) { if (main.querySelector('#zrp-inv')) { card('<p>' + esc('Not available just now: ' + e.message) + '</p>'); } });
		}
		function invoiceRun(main, mode) {
			var slot = main.querySelector('#zrp-inv'); if (!slot) { return; }
			var said = slot.querySelector('.zrp-inv-run'), word = mode === 'bring' ? 'Bringing in' : 'Checking';
			slot.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
			var step = function (page) {
				if (said) { said.textContent = word + '… page ' + (page + 1); }
				return api('codes/invoices', { method: 'POST', body: { mode: mode, page: page } }).then(function (r) {
					if (said) { said.textContent = word + '… page ' + (page + 1) + ' of ' + (+r.pages); }
					return r.done ? r : step(r.next);
				});
			};
			step(0).then(function (r) {
				toast(invoiceCounts(r.counts, mode === 'bring'));
				if (mode === 'bring') { render(); } else { invoiceStatus(main); }
			}, function (e) {
				if (said) { said.textContent = (mode === 'bring' ? 'Stopped: ' : 'Not checked: ') + e.message; }
				slot.querySelectorAll('button').forEach(function (b) { b.disabled = false; });
			});
		}
		function renderMap(main) {
			if (!window.L || !C.map) { main.innerHTML = '<div class="zrp-card"><p>The map needs Doorhangers (it carries the map). Notes are still kept and listed under Review.</p></div>'; return; }
			main.innerHTML = '<div class="zrp-card"><h2>Notes on the map</h2><div id="zrp-map" class="zrp-map" role="region" aria-label="Map of survey notes"></div><div class="zrp-legend" id="zrp-legend"></div>' +
				'<p class="zrp-help" style="margin-top:.5rem">Filled: confirmed (everyone\'s). Hollow: yours, not confirmed yet.</p></div>';
			if (S.map) { try { S.map.remove(); } catch (e) {} S.map = null; }
			if (C.leafletImages) { L.Icon.Default.imagePath = C.leafletImages; }
			var first = S.pending.filter(function (p) { return p.lat != null; })[0];
			var start = (S.survey && S.survey.last) ? [S.survey.last.lat, S.survey.last.lng] : (first ? [first.lat, first.lng] : homePoint());
			S.map = L.map(main.querySelector('#zrp-map'), { zoomControl: true }).setView(start || [20, 0], start ? 15 : 2);
			L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap contributors' }).addTo(S.map);
			S.mapLayer = L.layerGroup().addTo(S.map);
			var leg = main.querySelector('#zrp-legend');
			leg.innerHTML = S.vocab.map(function (v) { return '<button type="button" class="zrp-chip" data-tag="' + esc(v.slug) + '" aria-pressed="' + (S.filter[v.slug] === false ? 'false' : 'true') + '"><span class="zrp-swatch" style="background:' + colorOf(v.slug) + '"></span>' + esc(v.label) + '</button>'; }).join('');
			leg.querySelectorAll('.zrp-chip').forEach(function (b) { b.addEventListener('click', function () { var t = b.getAttribute('data-tag'); S.filter[t] = S.filter[t] === false; b.setAttribute('aria-pressed', S.filter[t] === false ? 'false' : 'true'); loadMapNotes(); }); });
			var tmr = null;
			S.map.on('moveend', function () { clearTimeout(tmr); tmr = setTimeout(loadMapNotes, 300); });
			loadMapNotes();
		}
		function loadMapNotes() {
			if (!S.map) { return; }
			var b = S.map.getBounds(), box = [b.getWest(), b.getSouth(), b.getEast(), b.getNorth()].map(function (x) { return x.toFixed(5); }).join(',');
			api('notes?status=confirmed&box=' + box).then(function (r) {
				if (!S.map) { return; }
				S.mapLayer.clearLayers();
				var all = (r.notes || []).concat(S.pending.filter(function (p) { return p.lat != null; }));
				all.forEach(function (n) {
					if (n.lat == null || n.lng == null) { return; }
					var tags = (n.status === 'confirmed' ? n.tags : n.suggested) || [];
					var shown = tags.filter(function (t) { return S.filter[t] !== false; });
					if (tags.length && !shown.length) { return; }
					var col = shown.length ? colorOf(shown[0]) : '#6B7280', conf = n.status === 'confirmed';
					var m = L.circleMarker([n.lat, n.lng], { radius: conf ? 8 : 7, color: col, weight: 3, fillColor: col, fillOpacity: conf ? 0.85 : 0.1 });
					m.bindPopup('<strong>' + esc(tags.map(labelOf).join(', ') || 'No tag') + '</strong><br>' + esc((n.street || 'Street not known yet') + ' · ' + (SCOPE_WORDS[n.scope] || '')) + '<br>“' + esc(n.said) + '”<br><small>' + esc(stamp(n.at)) + (conf ? '' : ' · not confirmed') + '</small>');
					S.mapLayer.addLayer(m);
				});
			}, function (e) { toast('The notes could not be loaded: ' + e.message); });
		}

		/* ============================================================ Plan N routes
		   The form (where, which day, how many, how long, from what hour) -> POST plan (the ranker's ranking and the
		   forecast) -> POST plan/area for each neighborhood in rank order until there is enough to choose from ->
		   ZRP_PLAN.buildRoutes (Doorhangers' planWalks, scored here) -> a map with the routes in their colors and a card
		   each: Pick, Edit blocks, or Draw my own -> Send to Doorhangers (Doorhangers' preview) -> Make the route (the
		   press: Doorhangers writes it; the server logs who pressed). The map is built once per visit and painted over,
		   so a pick or an edit never moves it. */
		var P = window.ZRP_PLAN || null;
		var DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
		function ymd(d) { return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); }
		function dayAfter(s, n) { var d = new Date(s + 'T12:00:00'); d.setDate(d.getDate() + n); return ymd(d); }
		/* The site's today. A page left open over midnight still knows the day: the site's day when the page loaded and how far
		   into it the site was (day_secs), plus the time gone by on this device since. */
		function today() {
			var c = S.planCfg, t = (c && c.today) || ymd(new Date(Date.now()));
			if (c && c.today && typeof c.day_secs === 'number' && S.bootAt) {
				var over = Math.floor((c.day_secs + (Date.now() - S.bootAt) / 1000) / 86400);
				if (over > 0 && over < 400) { t = dayAfter(c.today, over); }
			}
			return t;
		}
		function dayText(s) { try { return new Date(s + 'T12:00:00').toLocaleDateString([], { weekday: 'short', month: 'short', day: 'numeric' }); } catch (e) { return s; } }
		/* "9 am", or "09:00" where the business reads a 24-hour clock */
		function hourText(h) { h = +h; var l = (window.zdzData || {}).l10n; return l && l.hour12 === false ? ('0' + h).slice(-2) + ':00' : (h % 12 || 12) + (h < 12 ? ' am' : ' pm'); }
		function winText(w) { var p = String(w || '').split('-'); return p.length === 2 ? hourText(p[0]) + '–' + hourText(p[1]) : ''; }
		/* "Saturday", "tomorrow", "today" (the ask bar's period words) -> a date; anything else: tomorrow */
		function whenToDate(w) {
			var t = String(w || '').toLowerCase(), base = today();
			if (t === 'today') { return base; }
			if (t === 'tomorrow' || !t) { return dayAfter(base, 1); }
			for (var i = 0; i < 7; i++) { var dn = DAYS[i].toLowerCase(); if (t === dn || t === dn.slice(0, 3) || t === dn + 's') { var d = new Date(base + 'T12:00:00'), add = (i - d.getDay() + 7) % 7; return dayAfter(base, add); } }
			return dayAfter(base, 1);
		}
		/* The form's Walking and From lists are the server's (ZRP_Plan::HOURS, START_MIN to START_MAX, sent as `choices`); the form
		   and a sentence's reading both use these, and nothing else lists them. */
		function planChoices() {
			var c = (S.planCfg && S.planCfg.choices) || {};
			return { hours: Array.isArray(c.hours) && c.hours.length ? c.hours.map(Number) : [1, 1.5, 2, 3, 4], start: Array.isArray(c.start) && c.start.length ? c.start.map(Number) : [8, 9, 10, 11, 12, 13, 14, 15, 16] };
		}
		S.plan = { req: { area: recall('zrp_plan_area') || '', date: '', count: 3, hours: 2, start: 10, product: '', wishes: [] }, stage: 'form', busy: '', err: '', notes: [], res: null, areas: [], routes: [], sel: null, edit: false, draw: null, send: null, sends: null, layers: null, heard: null };   // heard: what a sentence said, or null
		function pr() { return S.plan; }
		/* A plan that came from a sentence (the box on Start, or the ask bar) is shown short and large, for somebody standing on a
		   street: the chips are the form ("Change" opens it), one placeholder holds the result's place while it is made, the picked
		   route comes first with Make this route under its name, the weather is one line, and the rest folds away. A plan made on
		   the form shows everything. */
		function compact() { return !!pr().heard; }
		/* Who the routes are ranked for: the For list (what is being sold) and the wishes ("Count most"), from the server's one list
		   (ZRP_Hang_Rank::boot). A sentence fills them, the person may change them, and the server checks them again. A wish that
		   was said and that the form does not offer is kept, with its words from the sentence. */
		function rankFor() { var r = (S.planCfg && S.planCfg.rank_for) || {}; return { products: Array.isArray(r.products) ? r.products : [], wishes: Array.isArray(r.wishes) ? r.wishes : [] }; }
		function knownProduct(slug) { return rankFor().products.some(function (x) { return x && x.slug === slug; }) ? slug : ''; }
		function wishRow(k) { return rankFor().wishes.concat(S.saidWishes || []).filter(function (x) { return x && x.key === k; })[0]; }
		function knownWishes(list) { return (Array.isArray(list) ? list : []).map(String).filter(function (k, i, a) { return !!wishRow(k) && a.indexOf(k) === i; }).slice(0, 12); }
		function wishLabel(k) { var w = wishRow(k); return w ? String(w.label) : k; }
		/* The form's wishes, and any other the sentence asked for */
		function wishesShown(q) { var shown = rankFor().wishes; return shown.concat((S.saidWishes || []).filter(function (x) { return (q.wishes || []).indexOf(x.key) !== -1 && !shown.some(function (y) { return y.key === x.key; }); })); }
		function areaRow(a) { return a && a.row; }
		function routeTitle(r) {
			var names = r.streets.slice(0, 2).map(function (s) { return s.name; });
			return (names.join(' & ') || 'Route') + (r.city ? ', ' + r.city : '') + (r.kind === 'drawn' ? ' (drawn)' : r.kind === 'edited' ? ' (edited)' : '');
		}
		function pct(v, unit) { v = +v; if (!isFinite(v)) { return ''; } return unit === '%' ? Math.round(v <= 1 ? v * 100 : v) + '%' : String(Math.round(v * 10) / 10) + (unit ? ' ' + unit : ''); }
		function profileText(area) {
			var row = areaRow(area), res = pr().res; if (!row) { return 'Drawn on the map: no neighborhood profile from the ranker.'; }
			var bits = [], ing = (res && res.ingredients) || {};   // the neighborhood's homes are said under Other counts, not beside the route's houses
			['owners', 'older_homes', 'single_family'].forEach(function (k) { var v = row.ingredients && row.ingredients[k]; if (v && v.value != null) { bits.push((ing[k] && ing[k].label ? ing[k].label : k.replace('_', ' ')) + ' ' + pct(v.value, (ing[k] && ing[k].unit) || '%')); } });
			bits.push(row.customers ? row.customers + ' past customer' + (row.customers === 1 ? '' : 's') + ' nearby' : 'no past customers nearby');
			bits.push(row.last_hung_days == null ? 'never hung' : 'last hung ' + row.last_hung_days + ' days ago');
			return bits.join(' · ');
		}
		/* Why the ranker put this neighborhood here, in its own words (its three strongest reasons for this mix) */
		function whyHtml(area) {
			var row = areaRow(area), why = row && typeof row.reason === 'string' ? row.reason.trim() : '';
			return why ? '<p class="zrp-rline zrp-rwhy"><span class="zrp-rlabel">Why here</span> ' + esc(why.slice(0, 240)) + '</p>' : '';
		}
		/* What the routes were ranked for ("Ranked for Storm lamps by homeowners, big lots, ...", "Counted most, as asked: big lots.",
		   the ranker's own notes), as lines; a sentence's short plan says it inside the picked route's "Why this one", where the
		   form's long plan has its own card (paintPlan) */
		function rankedHtml() {
			var res = pr().res; if (!res || !Array.isArray(res.ranked) || !res.ranked.length) { return ''; }
			return '<p class="zrp-help zrp-ranked">' + res.ranked.slice(0, 8).map(function (x) { return esc(String(x)); }).join('<br>') + '</p>';
		}
		function vocabProduct(slug) { var v = vocabOf(slug); return v && v.product_label ? v.product_label : ''; }
		function surveyText(r, area) {
			if (area.tags === null) { return 'The survey\'s notes could not be read just now.'; }
			if (!r.tagged.length) { return 'No survey notes on these streets yet.'; }
			return r.tagged.slice(0, 4).map(function (t) { var pl = vocabProduct(t.slug); return t.label + ' on ' + t.houses + ' houses' + (pl ? ' (' + pl + ')' : ''); }).join(' · ');
		}
		function skippedText(r, area) {
			var p = P.prepare(area), bits = [];
			if (r.nsSkipped) { bits.push(r.nsSkipped + ' No-Solicit house' + (r.nsSkipped === 1 ? '' : 's')); }
			Object.keys(p.hungStreets).forEach(function (s) { var h = p.hungStreets[s]; bits.push(s + ' (' + (h.status === 'done' ? 'hung ' + dayText(h.date) : 'already planned') + ')'); });
			return bits.length ? 'Left out: ' + bits.join(' · ') : '';
		}
		// the two winds named as the settings name them: "steady wind 8 mph, gusts to 24 mph"
		function wxFig(wx) {
			return 'rain ' + (wx.rain_pct != null ? wx.rain_pct + '%' : '?') + (wx.rain_in ? ', ' + rainText(wx.rain_in) : '') + ' · steady wind ' + (wx.wind_mph != null ? windText(wx.wind_mph) : '?') + (wx.gust_mph != null ? ', gusts to ' + windText(wx.gust_mph) : '');
		}
		function wxLine(wx, withDay) {
			if (!wx) { return ''; }
			var when = (withDay ? dayText(wx.date) + ' · ' : '') + winText(wx.window);
			if (wx.status === 'ok' || wx.status === 'flagged') { return when + ': ' + wxFig(wx); }
			return wx.message || '';
		}
		function mphText(n) { return String(Math.round(Number(n) * 10) / 10); }
		/* wind and rain as the business reads them (Business Profile → Locale → Units); limits are kept in mph and inches */
		/* how far a drive went, one decimal: "3.2 mi" or "5.1 km" */
		function driveFar(m) { m = +m || 0; return metricUnits() ? (m / 1000).toFixed(1) + ' km' : (m / 1609.34).toFixed(1) + ' mi'; }
		function metricUnits() { var k = window.ZDZ && window.ZDZ.ui; return !!(k && k.units && k.units() === 'metric'); }
		function windText(mph) { return metricUnits() ? Math.round(Number(mph) * 1.609344) + ' km/h' : mphText(mph) + ' mph'; }
		function rainText(inch) { return metricUnits() ? Math.round(Number(inch) * 25.4) + ' mm' : inch + ' in'; }
		/* The weather of a sentence's plan in one line on its picked card: "Good for hanging, 1–3 pm"; the rain and wind, and the
		   limits, behind a tap; not a hanging day, one line saying why, and the better day's button */
		function wxOne() {
			var res = pr().res; if (!res || !res.forecast) { return ''; }
			var wx = res.forecast, lim = res.limits || {}, gusty = wx.status === 'ok' && !!wx.gusty, win = winText(wx.window);
			var line = wx.status === 'ok' ? 'Good for hanging, ' + win + (gusty ? ', but gusty' : '') : wx.status === 'flagged' ? 'Not a hanging day: ' + ((wx.reasons || []).join('; ') || 'over the limits') : (wx.message || 'No forecast yet');
			var gl = Number(lim.gust_mph) || 0, gf = Number(lim.gust_flag) || 1.5;
			var more = (wx.status === 'ok' || wx.status === 'flagged' ? '<p>' + esc(dayText(wx.date) + ': ' + wxFig(wx)) + '</p>' : '') + ((wx.warnings || []).length ? '<p>' + esc(wx.warnings.join(' · ')) + '</p>' : '') +
				'<p class="zrp-help">Limits: rain chance over ' + esc(lim.rain_pct) + '%, over ' + esc(rainText(lim.rain_in)) + ' of rain, or steady wind over ' + esc(windText(lim.wind_mph)) + ' in the walking window.' + (gl > 0 ? ' Gusts over ' + esc(windText(gl)) + ' lower a route\'s score; over ' + esc(windText(gl * gf)) + ', not a hanging day.' : '') + '</p>';
			var cls = wx.status === 'flagged' ? 'flag' : (gusty ? 'gust' : (wx.status === 'ok' ? 'ok' : 'none'));
			return '<details class="zrp-wx1 zrp-wx1-' + cls + '"><summary>' + esc(line) + '</summary>' + more + '</details>' +
				(wx.status === 'flagged' && wx.suggest ? '<p class="zrp-wx1-day"><button type="button" class="zrp-btn zrp-btn-primary" data-day="' + esc(wx.suggest.date) + '">Plan ' + esc(dayText(wx.suggest.date)) + ' instead</button></p>' : '');
		}
		function wxBanner() {
			var res = pr().res; if (!res) { return ''; }
			var wx = res.forecast, gusty = wx.status === 'ok' && !!wx.gusty, lim = res.limits || {};
			var cls = gusty ? 'gust' : (wx.status === 'ok' ? 'ok' : (wx.status === 'flagged' ? 'flag' : 'none'));
			var head = gusty ? 'Good for hanging, but gusty' : (wx.status === 'ok' ? 'Good for hanging' : (wx.status === 'flagged' ? 'Not a hanging day' : (wx.status === 'none' ? 'No forecast yet' : 'No forecast')));
			var html = '<div class="zrp-wx zrp-wx-' + cls + ' zdz-pair" role="status"><p><strong>' + esc(head) + '</strong> · ' + esc(dayText(wx.date)) + ', ' + esc(winText(wx.window)) + '</p>';
			if (wx.status === 'ok' || wx.status === 'flagged') { html += '<p>' + esc(wxLine(wx, false).replace(/^[^:]*: /, '')) + '</p>'; }
			if (wx.reasons && wx.reasons.length) { html += '<p>' + esc(wx.reasons.join(' · ')) + '</p>'; }
			if (wx.warnings && wx.warnings.length) { html += '<p>' + esc(wx.warnings.join(' · ')) + '</p>'; }
			if (wx.status === 'flagged') {
				html += wx.suggest ? '<p><button type="button" class="zrp-btn zrp-btn-primary" data-day="' + esc(wx.suggest.date) + '">Plan ' + esc(dayText(wx.suggest.date)) + ' instead</button> <small>' + esc(wxFig(wx.suggest) + (wx.suggest.gusty ? ' · gusty' : '')) + '</small></p>'
					: '<p>No good day within a week either side in the forecast.</p>';
			} else if (wx.status !== 'ok') { html += '<p>' + esc(wx.message || '') + '</p>'; }
			var gl = Number(lim.gust_mph) || 0, gf = Number(lim.gust_flag) || 1.5;
			html += '<p class="zrp-help">Limits: rain chance over ' + esc(lim.rain_pct) + '%, over ' + esc(rainText(lim.rain_in)) + ' of rain, or steady wind over ' + esc(windText(lim.wind_mph)) + ' in the walking window.' +
				(gl > 0 ? ' Gusts over ' + esc(windText(gl)) + ' lower a route\'s score; over ' + esc(windText(gl * gf)) + ', not a hanging day.' : '') + '</p></div>';
			return html;
		}
		function formHtml() {
			var q = pr().req, cfg = S.planCfg || {}, t = today(), max = dayAfter(t, 60);
			var opt = function (vals, cur, fmt) { return vals.map(function (v) { return '<option value="' + v + '"' + (String(v) === String(cur) ? ' selected' : '') + '>' + esc(fmt(v)) + '</option>'; }).join(''); };
			return '<div class="zrp-card zrp-formcard"><h2>Plan door-hanger routes</h2>' +
				'<p class="zrp-help">Charts ranks the neighborhoods, Doorhangers cuts them into walks, and the survey notes and the forecast decide which walks come first.</p>' +
				(cfg.rank ? '' : '<p class="zrp-help"><strong>Ranking needs the Charts app with its hub connected.</strong> You can still draw a route.</p>') +
				(cfg.rank && !(S.mkCfg && S.mkCfg.front) && !S.trCfg ? sayHtml() : '') +
				'<form class="zrp-planform" id="zrp-planform" novalidate>' +
				'<label class="zrp-field zrp-field-wide" for="zrp-p-area">Where<input class="zrp-type" id="zrp-p-area" type="text" maxlength="80" autocomplete="off" value="' + esc(q.area) + '" placeholder="A ' + esc(zipWord()) + ', a neighborhood, or an address"></label>' +
				'<label class="zrp-field" for="zrp-p-date">Day<input class="zrp-type" id="zrp-p-date" type="date" min="' + t + '" max="' + max + '" value="' + esc(q.date && q.date >= t ? q.date : (dayHeld() ? '' : dayAfter(t, 1))) + '"></label>' +
				'<label class="zrp-field" for="zrp-p-count">Routes<select class="zrp-scope" id="zrp-p-count">' + opt([1, 2, 3, 4, 5], q.count, String) + '</select></label>' +
				'<label class="zrp-field" for="zrp-p-hours">Walking<select class="zrp-scope" id="zrp-p-hours">' + opt(planChoices().hours, q.hours, function (v) { return v + ' h'; }) + '</select></label>' +
				'<label class="zrp-field" for="zrp-p-start">From<select class="zrp-scope" id="zrp-p-start">' + opt(planChoices().start, q.start, hourText) + '</select></label>' +
				forHtml(q) +
				'<div class="zrp-row zrp-field-wide"><button type="submit" class="zrp-btn zrp-btn-primary" id="zrp-p-go">Plan routes</button>' +
				(window.L && C.map ? '<button type="button" class="zrp-btn zrp-btn-quiet" id="zrp-p-draw">Draw my own</button>' : '') + '</div></form></div>';
		}
		function forHtml(q) {
			var rf = rankFor(), wishes = wishesShown(q); if (!rf.products.length && !wishes.length) { return ''; }
			return (rf.products.length ? '<label class="zrp-field zrp-field-wide" for="zrp-p-product">For<select class="zrp-scope" id="zrp-p-product"><option value="">Any product</option>' +
					rf.products.map(function (x) { return '<option value="' + esc(x.slug) + '"' + (x.slug === q.product ? ' selected' : '') + '>' + esc(x.label) + '</option>'; }).join('') + '</select></label>' : '') +
				(wishes.length ? '<details class="zrp-field zrp-field-wide zrp-wishes"' + ((q.wishes || []).length ? ' open' : '') + '><summary>' + wishSummary(q) + '</summary><div class="zrp-chips" role="group" aria-label="Count most">' +
					wishes.map(function (w) { var on = (q.wishes || []).indexOf(w.key) !== -1, wid = wishField(w.key); return '<button type="button" class="zrp-chip" data-wish="' + esc(w.key) + '"' + (wid ? ' id="' + wid + '"' : '') + ' aria-pressed="' + on + '">' + esc(w.label) + '</button>'; }).join('') + '</div></details>' : '');
		}
		/* The form's own place for a wish, so its chip in a sentence's row opens the form there ("the chips are the form"); '' for a
		   key the page does not know or that is not a plain name */
		function wishField(k) { k = String(k || ''); return /^[a-z][a-z0-9_]{0,39}$/.test(k) && knownWishes([k]).length ? 'zrp-p-wish-' + k : ''; }
		/* The wishes fold away on a phone; folded, the line still says what counts most */
		function wishSummary(q) {
			var w = knownWishes(q.wishes);
			return 'Count most: <span class="zrp-wsum">' + (w.length ? esc(w.map(wishLabel).join(', ')) : 'nothing extra (the usual mix)') + '</span>';
		}
		function readForm(main) {
			var q = pr().req, g = function (id) { var el = main.querySelector('#' + id); return el ? el.value : ''; };
			q.area = g('zrp-p-area').trim(); q.date = g('zrp-p-date') || (dayHeld() ? '' : dayAfter(today(), 1)); q.count = +g('zrp-p-count') || 3; q.hours = +g('zrp-p-hours') || 2; q.start = +g('zrp-p-start') || 10;
			if (main.querySelector('#zrp-p-product')) { q.product = knownProduct(g('zrp-p-product')); }   // the wishes are kept on q as their chips are pressed
			store('zrp_plan_area', q.area || null);
		}
		/* A sentence whose day could not be planned or was turned round ("not tomorrow") is waiting for the person to pick one. Until
		   they have, the Day field is empty: no day is put there for them, least of all the one they ruled out. */
		function dayHeld() { var h = pr().heard; return !!(h && h.read && !h.ran && (h.hold === 'day' || h.dayOpen)); }
		function dayPicked(main) {
			if (!dayHeld() || pr().req.date) { return true; }
			pr().err = 'Pick the day, then Plan routes.'; paintPlan();
			var d = main.querySelector('#zrp-p-date'); if (d && ours()) { try { d.focus({ preventScroll: true }); } catch (e) {} }
			return false;
		}
		function renderPlan(main) {
			if (S.survey && moving()) { main.innerHTML = '<div class="zrp-pull">Pull over to plan routes. While the car moves the Route Planner only listens.</div>'; return; }
			main.innerHTML = '<div class="zrp-plan" id="zrp-planwrap">' + formHtml() + '<div id="zrp-pbody"></div>' +
				(window.L && C.map ? '<div class="zrp-card zrp-pmapcard" id="zrp-pmapcard"' + (pr().routes.length || pr().draw ? '' : ' hidden') + '><div id="zrp-pdraw"></div><div id="zrp-pmap" class="zrp-map zrp-pmap" role="region" aria-label="Map of the planned routes"></div></div>' : '') +
				'<div id="zrp-proutes" class="zrp-routes"></div><div id="zrp-psends"></div></div>';   // one wrapper, so a sentence's plan can be laid out short (compact)
			var f = main.querySelector('#zrp-planform');
			wireSay(main);
			f.addEventListener('submit', function (e) {
				e.preventDefault(); readForm(main);
				var p = pr(), h = p.heard;
				// the very same plan is already on its way (a double tap, Enter held down): nothing more to do
				if (p.stage === 'busy' && p.ran && p.ran === JSON.stringify(p.req)) { return; }
				// a sentence that is waiting for this press (no place said, a day to pick, words to check) is still the sentence's plan:
				// its chips, who it named and the one-press lane stay (settleHeard, once the plan really starts). Any other press of Plan
				// routes is the form's own plan, with the form's own steps
				if (h && h.read && !h.ran) {
					if (!dayPicked(main)) { return; }
					h.formed = true;
				} else if (h && h.read && compact()) {
					// the chips are the form: a chip changed after the sentence's plan ran is that sentence's plan again, short and picked, with
					// the chips for what changed taken down
					h.formed = true; h.ran = false; h.hold = '';
				} else { p.heard = null; }
				runPlan();
			});
			var d = main.querySelector('#zrp-p-draw'); if (d) { d.addEventListener('click', function () {
				readForm(main);
				var h = pr().heard;
				if (h && h.read && !h.ran) {
					if (!dayPicked(main)) { return; }
					pr().heard = null;   // a drawing is the person's own: the sentence that was waiting is let go
					if (pr().stage === 'busy') { pr().token = {}; pr().stage = 'form'; pr().busy = ''; paintPlan(); }   // and the ZIP it was finding with it
				}
				startDraw();
			}); }
			main.querySelectorAll('[data-wish]').forEach(function (b) { b.addEventListener('click', function () {   // nothing runs until Plan routes
				var q = pr().req, k = b.getAttribute('data-wish'), on = (q.wishes || []).indexOf(k) !== -1;
				q.wishes = knownWishes(on ? q.wishes.filter(function (x) { return x !== k; }) : (q.wishes || []).concat([k]));
				b.setAttribute('aria-pressed', String(!on));
				var sum = main.querySelector('.zrp-wishes summary'); if (sum) { sum.innerHTML = wishSummary(q); }
			}); });
			if (S.pmap) { try { S.pmap.remove(); } catch (e) {} S.pmap = null; pr().layers = null; }
			pr().fitted = false; pr().focused = null;
			paintPlan();
			loadSends();
		}
		/* What a sentence said, shown back: the words, what was read from them (chips), what was not said and so is the usual (the day:
		   tomorrow; 2 h from 10 am) or, once the person has pressed Plan routes on a sentence that waited for them, what the form says;
		   then the words that were not used, and the notes. */
		function heardHtml() {
			var p = pr(), h = p.heard, q = p.req; if (!h) { return ''; }
			var said = {}, chips = (h.chips || []).map(function (c) { said[c.k] = 1; return '<span class="zrp-said" data-k="' + esc(c.k || '') + '">' + esc(c.text || '') + '</span>'; }).join('');
			var soft = [], read = !!h.read;   // read: the server's reading is in (until then only the sentence shows)
			if (read && h.formed && !said.area && q.area) { soft.push(q.area); }   // typed on the form after "Where?"
			if (read && !said.count) { soft.push(q.count + ' route' + (q.count === 1 ? '' : 's')); }
			if (read && !said.date && q.date && h.hold !== 'day') { soft.push(dayText(q.date) + (q.date === dayAfter(today(), 1) ? ' (tomorrow)' : '')); }
			if (read && !said.hours && !said.start) { soft.push(q.hours + ' h from ' + hourText(q.start)); }
			var n = p.routes.length;
			if (compact()) {   // the chips are the form; the sentence itself is not shown again (screen readers still get it)
				var all = (h.chips || []).map(function (c) { return { k: c.k, key: c.key || '', text: c.text, soft: false }; });
				if (read) {
					if (!said.count) { all.unshift({ k: 'count', text: q.count + ' route' + (q.count === 1 ? '' : 's'), soft: true }); }
					if (!said.area && q.area) { all.splice(1, 0, { k: 'area', text: q.area, soft: true }); }
					if (!said.date && q.date && h.hold !== 'day') { all.push({ k: 'date', text: dayText(q.date), soft: true }); }
					if (!said.hours && !said.start) { all.push({ k: 'start', text: hourText(q.start), soft: true }); }
					// what the routes are ranked for is in the one chips row too. A product or a wish that was not said (chosen after Change, or the
					// focus zone's product) is a soft chip, as the day and the hour are: folded away, the form's For and Count most show nowhere else
					var said2 = {}; all.forEach(function (c) { if (c.k === 'wish') { said2[c.key] = 1; } });
					var pl = rankFor().products.filter(function (x) { return x && x.slug === q.product; })[0];
					if (!said.product && pl) { all.push({ k: 'product', text: String(pl.label), soft: true }); }
					knownWishes(q.wishes).forEach(function (k) { if (!said2[k]) { all.push({ k: 'wish', key: k, text: wishLabel(k), soft: true }); } });
				}
				var FIELD = { count: 'zrp-p-count', area: 'zrp-p-area', date: 'zrp-p-date', hours: 'zrp-p-hours', start: 'zrp-p-start' };
				if (rankFor().products.length) { FIELD.product = 'zrp-p-product'; }   // the For list, when the page has one
				var field = function (c) { return c.k === 'wish' ? wishField(c.key) : (FIELD[c.k] || ''); };   // a wish opens Count most at its own chip
				return '<div class="zrp-card zrp-asked is-compact" role="group" aria-label="What was understood">' +
					(h.said ? '<p class="zrp-asked-said zrp-sr">\u201c' + esc(h.said) + (h.cut ? '\u2026' : '') + '\u201d</p>' : '') +
					'<p class="zrp-saids zrp-chiprow">' + all.map(function (c) {
						return '<button type="button" class="zrp-said' + (c.soft ? ' is-soft' : '') + '" data-k="' + esc(c.k || '') + '"' + (c.k === 'wish' && c.key ? ' data-key="' + esc(c.key) + '"' : '') + (field(c) ? ' data-field="' + field(c) + '"' : '') + '>' + esc(c.text || '') + '</button>';
					}).join('') + (read ? '<button type="button" class="zrp-btn zrp-btn-quiet zrp-change" id="zrp-change" aria-expanded="' + !!p.formOpen + '">Change</button>' : '') + '</p>' +
					(h.unread && h.unread.length ? '<p class="zrp-help zrp-unread"><strong>Not used:</strong> ' + h.unread.map(function (u) { return '\u201c' + esc(u) + '\u201d'; }).join(', ') + (h.more > 0 ? ', and ' + h.more + ' more' : '') + '</p>' : '') +
					(h.notes && h.notes.length ? '<p class="zrp-help zrp-asked-notes">' + h.notes.map(esc).join('<br>') + '</p>' : '') + '</div>';
			}
			return '<div class="zrp-card zrp-asked" role="group" aria-label="What was understood">' +
				(h.said ? '<p class="zrp-asked-said">\u201c' + esc(h.said) + (h.cut ? '\u2026' : '') + '\u201d</p>' : '') +
				(chips ? '<p class="zrp-saids">' + chips + '</p>' : '') +
				(soft.length ? '<p class="zrp-saids zrp-saids-soft"><span class="zrp-help">' + (h.formed ? 'From the form:' : 'Not said, so:') + '</span> ' + soft.map(function (t) { return '<span class="zrp-said is-soft">' + esc(t) + '</span>'; }).join('') + '</p>' : '') +
				(h.unread && h.unread.length ? '<p class="zrp-help zrp-unread"><strong>Not used:</strong> ' + h.unread.map(function (u) { return '\u201c' + esc(u) + '\u201d'; }).join(', ') + (h.more > 0 ? ', and ' + h.more + ' more' : '') + '</p>' : '') +
				(h.notes && h.notes.length ? '<p class="zrp-help zrp-asked-notes">' + h.notes.map(esc).join('<br>') + '</p>' : '') +
				(h.ms && n && p.stage === 'ready' ? '<p class="zrp-help zrp-took"><span>' + n + ' route' + (n === 1 ? '' : 's') + ' in ' + (h.ms / 1000).toFixed(1) + ' s</span>' + (p.sel != null ? ' <button type="button" class="zrp-btn zrp-btn-quiet zrp-jump" id="zrp-jump">Show the picked one</button>' : '') + '</p>' : '') + '</div>';
		}
		/* What the placeholder says: the plan in one line ("Planning 2 routes in Exampleton…"), never a count of neighborhoods read;
		   while the sentence is read or the phone's ZIP is found, that */
		function bigBusy() {
			var p = pr(), h = p.heard, q = p.req;
			if (!h || !h.read || /^No place said/.test(p.busy || '')) { return p.busy || 'Reading what you asked\u2026'; }
			return 'Planning ' + q.count + ' route' + (q.count === 1 ? '' : 's') + (q.area ? ' in ' + q.area : '') + '\u2026';
		}
		/* "Change" pressed again: closed without Plan routes, the wishes go back to what the plan on screen was ranked for */
		function closeForm() {
			var p = pr(); p.formOpen = false;
			if (p.ranWishes) {
				p.req.wishes = p.ranWishes.slice();
				root.querySelectorAll('[data-wish]').forEach(function (b) { b.setAttribute('aria-pressed', String(p.req.wishes.indexOf(b.getAttribute('data-wish')) !== -1)); });
				var sum = root.querySelector('.zrp-wishes summary'); if (sum) { sum.innerHTML = wishSummary(p.req); }
			}
			paintPlan();
		}
		/* "Change", or a chip tapped: the form opens, with that field ready */
		function openForm(id) {
			var p = pr(); p.formOpen = true; paintPlan();
			var f = root.querySelector('#zrp-planform'); if (f) { bringUp(f); }
			var el = root.querySelector('#' + id); if (el) {
				var fold = el.closest ? el.closest('details') : null; if (fold && !fold.open) { fold.open = true; }   // a wish's chip opens Count most
				try { el.focus({ preventScroll: true }); } catch (e) {}
			}
		}
		/* the forecast's better day, tapped (the banner, or a sentence's one-line weather): planned for that day */
		function pickDay(d) {
			var q = pr().req, h = pr().heard; q.date = d; var di = root.querySelector('#zrp-p-date'); if (di) { di.value = q.date; }
			if (h) { h.chips = (h.chips || []).filter(function (c) { return c.k !== 'date'; }).concat([{ k: 'date', text: dayText(q.date) }]); if (h.vals) { h.vals.date = d; } }   // the day tapped is the day now, and stays the day when a chip is changed
			runPlan();
		}
		function showHeard() {
			bringUp(root.querySelector('.zrp-asked'));
		}
		function bringUp(el) {
			if (!el || typeof el.scrollIntoView !== 'function') { return; }
			var calm = false; try { calm = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches); } catch (e) {}
			try { el.scrollIntoView({ block: 'start', behavior: calm ? 'auto' : 'smooth' }); } catch (e2) {}
		}
		function paintPlan() {
			var body = root.querySelector('#zrp-pbody'); if (!body) { return; }
			var p = pr(), html = heardHtml(), small = compact();
			var wrap = root.querySelector('#zrp-planwrap');
			if (wrap) { wrap.classList.toggle('is-compact', small); wrap.classList.toggle('is-form-open', !small || !!p.formOpen || !!(p.heard && p.heard.read && !p.heard.ran && p.heard.hold && p.stage !== 'busy') || p.stage === 'form' && !!p.err || (p.stage === 'ready' && !p.routes.length && !p.draw)); }   // nothing came out: the form, to try again
			if (p.stage === 'busy' && small) {   // one placeholder, the finished card's size, where the picked route will be; one big line, no running count
				html += '<div class="zrp-card zrp-rwait" role="status"><p class="zrp-rwait-big"><span class="zdz-loading-spinner" aria-hidden="true"></span> ' + esc(bigBusy()) + '</p></div>';
			} else if (p.stage === 'busy') { html += '<div class="zrp-card" role="status"><p class="zrp-help"><span class="zdz-loading-spinner" aria-hidden="true"></span> ' + esc(p.busy) + '</p></div>'; }
			if (p.err) { html += '<div class="zrp-card zrp-perr" role="alert"><p>' + esc(p.err) + '</p></div>'; }
			if (!small) { html += wxBanner(); }   // a sentence's plan says the weather on its picked card, in one line
			if (!small && p.res && Array.isArray(p.res.ranked) && p.res.ranked.length) { html += '<div class="zrp-card zrp-ranked"><p class="zrp-help">' + p.res.ranked.slice(0, 8).map(function (x) { return esc(String(x)); }).join('<br>') + '</p></div>'; }   // what the routes were ranked for (a sentence's short plan says it under the picked route's Why this one: rankedHtml)
			if (p.notes.length && !small) { html += '<div class="zrp-card"><p class="zrp-help">' + p.notes.map(esc).join('<br>') + '</p></div>'; }
			if (p.stage === 'ready' && !p.routes.length && !p.draw && p.areas.length && p.areas.every(function (a) { return a && a.error; })) { html += '<div class="zrp-card"><p>None of the neighborhoods could be read, so no route was cut. Press Plan routes to try again.</p></div>'; }   // not "too few houses" when nothing was read
			else if (p.stage === 'ready' && !p.routes.length && !p.draw) { html += '<div class="zrp-card"><p>No walkable route came out of these neighborhoods (too few mapped houses once the hung streets and No-Solicit houses are left out). Try another area or draw one.</p></div>'; }
			if (body.__html === html) { paintRoutes(); paintMap(); return; }   // the same screen again: not rebuilt, so a tap on a chip is not lost
			body.__html = html;
			body.innerHTML = html;
			body.querySelectorAll('[data-field]').forEach(function (b) { b.addEventListener('click', function () { openForm(b.getAttribute('data-field')); }); });
			var ch = body.querySelector('#zrp-change'); if (ch) { ch.addEventListener('click', function () { if (pr().formOpen) { closeForm(); } else { openForm('zrp-p-area'); } }); }
			var jump = body.querySelector('#zrp-jump');   // the cards are below the map; the picked one is brought up and given the focus
			if (jump) { jump.addEventListener('click', function () { var c = root.querySelector('.zrp-route.is-picked'); if (!c) { return; } bringUp(c); c.setAttribute('tabindex', '-1'); try { c.focus({ preventScroll: true }); } catch (e) {} }); }
			body.querySelectorAll('[data-day]').forEach(function (b) { b.addEventListener('click', function () { pickDay(b.getAttribute('data-day')); }); });
			paintRoutes();
			paintMap();
		}
		/* One house count per route: Doorhangers' own, the houses that will be walked, once its check (or the route made) has said it;
		   the map's count from the plan until then. The other counts are said only when asked (countsText). */
		function walkHouses(r) {
			var s = pr().send, n = r.sent && +r.sent.houses > 0 ? +r.sent.houses : null;
			if (s && s.preview && pr().routes[pr().sel] === r && s.preview.summary && +s.preview.summary.houses > 0) { n = +s.preview.summary.houses; }
			return n != null ? n : r.houses;
		}
		function countsText(r, area) {
			var w = walkHouses(r), row = areaRow(area), bits = [];
			if (w !== r.houses) { bits.push(r.houses + ' houses were planned; Doorhangers walks ' + w + ' (it leaves out houses it cannot place on the map)'); }
			if (row && +row.homes > 0) { bits.push((bits.length ? 'the' : 'The') + ' whole neighborhood has ' + (+row.homes) + ' homes'); }
			return bits.length ? bits.join('; ') + '.' : '';
		}
		function countsHtml(r, area) { var t = countsText(r, area); return t ? '<details class="zrp-counts"><summary>Other counts</summary><p class="zrp-help">' + esc(t) + '</p></details>' : ''; }
		/* A length walked, in the business's units */
		function walkFar(m) { var M = window.ZRP_Marketing; return M && typeof M.far === 'function' ? M.far(m) : (m / 1609.34).toFixed(1) + ' mi'; }
		function walkTime(r) { return 'about ' + (r.est_min >= 90 ? (Math.round(r.est_min / 30) / 2) + ' h' : r.est_min + ' min'); }
		/* Two loops and the drive between; the length is walked along the streets, back at the car */
		function loopsText(r) { return r.nloops === 2 ? ' · 2 loops, a ' + P.driveMin(r.drive_m || 0) + '-min drive between' : ''; }
		/* A walk through a private road: what is known about the gate (never a code), and a link for a person to look at the entrance
		   on Street View (its terms rule out the app reading the picture) */
		function gateHtml(r) {
			var g = r.gate; if (!g || !g.private) { return ''; }
			var say = { code: 'Gated. Code on file', old: 'Gated. Code on file, may have changed' + (g.from ? ' (from ' + monthText(g.from) + ')' : ''), none: 'Private road. No gate code on file', unknown: 'Private road. Gate not known' }[g.state] || 'Private road. Gate not known';
			var look = g.at ? ' <a class="zrp-link" href="' + esc(streetViewUrl(g.at)) + '" target="_blank" rel="noopener">Look at the gate</a>' : '';
			return '<p class="zrp-rline zrp-rgate"><span class="zrp-rlabel">Gate</span> ' + esc(say) + '.' + esc(insideText(g)) + look + '</p>';
		}
		/* Customers inside the gate: 'few' stands for one to four */
		function insideText(g) {
			if (g.customers === 'few') { return ' We have a few customers inside.'; }
			if (typeof g.customers === 'number' && g.customers > 0) { return ' We have ' + g.customers + (g.more ? ' or more' : '') + ' customers inside.'; }
			return '';
		}
		/* A school or a place of worship beside the route in its own hours */
		function timeHtml(r) {
			var t = r.timing; if (!t || !t.line) { return ''; }
			return '<p class="zrp-rline zrp-rtime' + (t.school && t.school.near ? ' zrp-rgate' : '') + '"><span class="zrp-rlabel">' + (t.school ? 'School' : 'Worship') + '</span> ' + esc(t.line) + '</p>';
		}
		function streetViewUrl(at) { return 'https://www.google.com/maps/@?api=1&map_action=pano&viewpoint=' + (+at[0]).toFixed(6) + ',' + (+at[1]).toFixed(6); }
		function monthText(ym) { var m = /^(\d{4})-(\d{2})/.exec(String(ym || '')); try { return m ? new Date(+m[1], +m[2] - 1, 1).toLocaleDateString([], { month: 'short', year: 'numeric' }) : String(ym || ''); } catch (e) { return String(ym || ''); } }
		/* A sentence's route card: its name, one line ("77 houses · about 2 h · 0.8 mi"), then for the picked one Make this route right
		   under it and the day's weather in one line; the neighborhood, the survey, the card's own weather and the other counts behind
		   "Why this one". The others fold under "N other routes". */
		function routeCardShort(r, i) {
			var p = pr(), area = p.areas[r.area], picked = p.sel === i, sk = skippedText(r, area), ct = countsText(r, area), wxs = '';
			if (r.wx && (r.wx.status === 'ok' || r.wx.status === 'flagged')) { wxs = '<p class="zrp-rline zrp-rwx"><span class="zrp-rlabel">Weather</span> ' + esc(wxFig(r.wx)) + '</p>'; }
			var html = '<article class="zrp-route' + (picked ? ' is-picked' : '') + '" data-r="' + i + '" style="--rc:' + r.color + '" aria-label="Route ' + r.n + '">' +
				'<header class="zrp-rhead"><span class="zrp-rnum zdz-pair" style="background:' + r.color + ';color:' + (r.ink || '#000000') + '">' + r.n + '</span><h3>' + esc(routeTitle(r)) + '</h3><span class="zrp-score zrp-sr" title="How well it fits, out of 100">' + r.score + '</span></header>' +
				'<p class="zrp-rfacts"><strong>' + walkHouses(r) + ' houses</strong> · ' + walkTime(r) + ' · ' + walkFar(r.length_m) + loopsText(r) + '</p>' +
				(r.gusty ? '<p class="zrp-rline zrp-rgust zdz-pair"><strong>Gusty:</strong> hangers may blow off doors</p>' : '') + gateHtml(r) + timeHtml(r);
			if (picked) { var fl = p.res && p.res.forecast && p.res.forecast.status === 'flagged'; html += fl ? wxOne() + sendHtml(r) : sendHtml(r) + wxOne(); }   // not a hanging day: said before the press
			html += '<details class="zrp-why"><summary>Why this one</summary>' +
				whyHtml(area) + (picked ? rankedHtml() : '') +   // and, on the picked route, what the plan was ranked for: behind the tap, never above the card
				'<p class="zrp-rline"><span class="zrp-rlabel">Neighborhood</span> ' + esc(profileText(area)) + '</p>' +
				'<p class="zrp-rline"><span class="zrp-rlabel">Survey</span> ' + esc(surveyText(r, area)) + '</p>' +
				(sk ? '<p class="zrp-rline"><span class="zrp-rlabel">Skipped</span> ' + esc(sk.replace(/^Left out: /, '')) + '</p>' : '') + wxs +
				'<p class="zrp-help">' + esc(r.streets.map(function (s) { return s.name + ' (' + s.count + ')'; }).join(', ')) + '</p>' +
				(ct ? '<p class="zrp-help zrp-counts">' + esc(ct) + '</p>' : '') +
				'<p class="zrp-help">Fit ' + r.score + ' out of 100.</p>' +
				(r.sent ? '' : '<div class="zrp-row"><button type="button" class="zrp-btn zrp-btn-quiet" data-edit="' + i + '" aria-expanded="' + (picked && p.edit) + '">' + (picked && p.edit ? 'Done editing' : 'Edit blocks') + '</button></div>') + '</details>';
			if (!picked) { html += '<div class="zrp-row"><button type="button" class="zrp-btn" data-pick="' + i + '" aria-pressed="false">Pick</button>' + (r.sent ? '<span class="zrp-help">Sent to Doorhangers</span>' : '') + '</div>'; }
			if (picked && p.edit && !r.sent) { html += blocksHtml(r); }
			return html + '</article>';
		}
		function routeCard(r, i) {
			if (compact() && pr().sel != null) { return routeCardShort(r, i); }
			var p = pr(), area = p.areas[r.area], picked = p.sel === i, wxs = '';
			// every card says its weather, the steady wind and the gusts each named; a gusty one warns.
			//
			if (r.wx) {
				var differs = p.res && p.res.forecast && (r.wx.status !== p.res.forecast.status || r.wx.date !== p.res.forecast.date || !!r.wx.gusty !== !!p.res.forecast.gusty);
				var wtx = (r.wx.status === 'ok' || r.wx.status === 'flagged') ? (differs ? wxLine(r.wx, true) : wxFig(r.wx)) : (differs ? wxLine(r.wx, true) : '');
				if (wtx) { wxs += '<p class="zrp-rline zrp-rwx"><span class="zrp-rlabel">Weather</span> ' + esc(wtx) + '</p>'; }
				if (r.gusty) { wxs += '<p class="zrp-rline zrp-rgust zdz-pair"><strong>Gusty:</strong> hangers may blow off doors</p>'; }
			}
			var sk = skippedText(r, area);
			var html = '<article class="zrp-route' + (picked ? ' is-picked' : '') + '" data-r="' + i + '" style="--rc:' + r.color + '" aria-label="Route ' + r.n + '">' +
				'<header class="zrp-rhead"><span class="zrp-rnum zdz-pair" style="background:' + r.color + ';color:' + (r.ink || '#000000') + '">' + r.n + '</span><h3>' + esc(routeTitle(r)) + '</h3><span class="zrp-score" title="How well it fits, out of 100">' + r.score + '</span></header>' +
				'<p class="zrp-rfacts"><strong>' + walkHouses(r) + ' houses</strong> · about ' + (r.est_min >= 90 ? (Math.round(r.est_min / 30) / 2) + ' h' : r.est_min + ' min') + ' · ' + walkFar(r.length_m) + ' · ' + r.streets.length + ' street' + (r.streets.length === 1 ? '' : 's') + loopsText(r) + '</p>' +   // Doorhangers' count once it has said it
				gateHtml(r) + timeHtml(r) + whyHtml(area) +
				'<p class="zrp-rline"><span class="zrp-rlabel">Neighborhood</span> ' + esc(profileText(area)) + '</p>' +
				'<p class="zrp-rline"><span class="zrp-rlabel">Survey</span> ' + esc(surveyText(r, area)) + '</p>' +
				(sk ? '<p class="zrp-rline"><span class="zrp-rlabel">Skipped</span> ' + esc(sk.replace(/^Left out: /, '')) + '</p>' : '') + wxs +
				'<p class="zrp-help">' + esc(r.streets.map(function (s) { return s.name + ' (' + s.count + ')'; }).join(', ')) + '</p>' + countsHtml(r, area) +
				'<div class="zrp-row"><button type="button" class="zrp-btn' + (picked ? ' zrp-btn-primary' : '') + '" data-pick="' + i + '" aria-pressed="' + picked + '">' + (picked ? 'Picked' : 'Pick') + '</button>' +
				(r.sent ? '<span class="zrp-help">Sent to Doorhangers</span>' : '<button type="button" class="zrp-btn zrp-btn-quiet" data-edit="' + i + '" aria-expanded="' + (picked && p.edit) + '">' + (picked && p.edit ? 'Done editing' : 'Edit blocks') + '</button>') + '</div>';
			if (picked && p.edit && !r.sent) { html += blocksHtml(r); }
			if (picked) { html += sendHtml(r); }
			return html + '</article>';
		}
		function blocksHtml(r) {
			var bl = P.nearBlocks(r, pr().areas);
			return '<div class="zrp-blocks" role="group" aria-label="Blocks in this route"><p class="zrp-help">Tap a block to take it out or put it in (on the map too). The walking order is worked out again each time.</p>' +
				bl.map(function (b) { return '<button type="button" class="zrp-chip" data-block="' + esc(b.id) + '" aria-pressed="' + b.on + '">' + esc(b.name) + (b.low != null ? ' ' + b.low + '–' + b.high : '') + ' <small>' + b.houses + '</small></button>'; }).join('') + '</div>';
		}
		function sendHtml(r) {
			held(r);   // a twin settles here once its first press has (and may set the send box)
			var cfg = S.planCfg || {}, s = pr().send || {};
			if (!cfg.send) { return '<p class="zrp-help zrp-send">Sending a route needs Doorhangers on your account.</p>'; }
			if (r.sent) { // a route sent stays sent -- one press, one Doorhangers route
				return '<div class="zrp-send zrp-sent zdz-pair" role="status"><p><strong>' + esc(r.sent.message || ('Route #' + r.sent.id + ' is planned in Doorhangers.')) + '</strong></p>' +
					'<div class="zrp-row"><button type="button" class="zrp-btn zrp-btn-primary" id="zrp-open-dh">Start walking</button></div><p class="zrp-help">Opens this route in Doorhangers. Press Start delivering there.</p></div>';   // the one button after Make
			}
			if (r.twin) {   // the same route, pressed in an earlier plan: nothing is offered until that press is settled
				var tw = r.twin, other = (tw.pressFor || '') !== (r.twinFor || '') ? ' It was pressed for ' + whoWords(tw.pressFor) + '.' : '';
				return '<div class="zrp-send zrp-unsure"><p class="zrp-perr" role="alert">' + esc((tw.unsure ? tw.unsure.msg : 'This route was just pressed, and its answer is not back yet. Nothing more is sent for it until it is.') + other) + '</p></div>';
			}
			if (r.unsure) {   // its press went unanswered: nothing is offered until the list of sent routes has said whether it was made
				return '<div class="zrp-send zrp-unsure"><p class="zrp-perr" role="alert">' + esc(r.unsure.msg) + '</p></div>';
			}
			if (!r.houses) { return '<p class="zrp-help zrp-send">This route has no houses. Put a block back in.</p>'; }
			if (s.step === 'done' && s.result) {
				return '<div class="zrp-send zrp-sent zdz-pair" role="status"><p><strong>' + esc(s.result.message || ('Route #' + s.result.id + ' is planned in Doorhangers.')) + '</strong></p>' +
					'<div class="zrp-row"><button type="button" class="zrp-btn zrp-btn-primary" id="zrp-open-dh">Start walking</button></div><p class="zrp-help">Opens this route in Doorhangers. Press Start delivering there.</p></div>';   // the one button after Make
			}
			var people = cfg.people || [];
			if (s.auto && s.busy && !s.preview) {   // the check is on its way
				return '<div class="zrp-send zrp-checking" role="status"><p class="zrp-help"><span class="zdz-loading-spinner" aria-hidden="true"></span> Checking this route with Doorhangers\u2026</p></div>';
			}
			if (s.step === 'preview' && s.preview) {
				var sm = s.preview.summary || {};
				var best = pr().routes.every(function (x) { return x.score <= r.score; });
				if (compact()) {   // Make this route first, full width; what Doorhangers will plan behind a tap
					return '<div class="zrp-send zrp-preview" role="group" aria-label="Check the route before it is made">' +
						(s.auto && s.stale ? '<p class="zrp-help" role="status">That check had run out (' + Math.round(checkMs() / 60000) + ' minutes), so it was made again. Press Make this route.</p>' : '') +
						(r.missed ? '<p class="zrp-help" role="status">' + esc(r.missed) + '</p>' : '') +
						'<button type="button" class="zrp-btn zrp-btn-primary zrp-make-big" id="zrp-make"' + (s.busy ? ' disabled' : '') + '>' + (s.auto ? 'Make this route' : 'Make the route') + '</button>' +
						(s.err ? '<p class="zrp-perr" role="alert">' + esc(s.err) + '</p>' : '') +
						'<details class="zrp-pdetail"><summary>What Doorhangers will plan</summary>' +
						'<p>' + esc((sm.name || '') + ': ' + (sm.houses || 0) + ' houses on ' + (sm.streets || []).join(', ')) + '</p>' +
						'<p>' + esc('For ' + (sm.for && sm.for.is_you ? 'you' : ((sm.for && sm.for.name) || 'you')) + (sm.due_text ? ', by ' + sm.due_text : '') + (sm.hours_text ? ', ' + sm.hours_text : '') + (sm.walks > 1 ? ', ' + sm.walks + ' walks' : '')) + '</p>' +
						((sm.lookup || []).length ? '<ul class="zrp-help">' + sm.lookup.map(function (l) { return '<li>' + esc(l) + '</li>'; }).join('') + '</ul>' : '') +
						'<button type="button" class="zrp-btn zrp-btn-quiet" id="zrp-unsend"' + (s.busy ? ' disabled' : '') + '>' + (people.filter(function (x) { return String(x.id) !== String(C.userId); }).length ? 'Change who walks it, or add a note' : 'Add a note for the walker') + '</button></details></div>';
				}
				return '<div class="zrp-send zrp-preview" role="group" aria-label="Check the route before it is made">' +
					(s.auto && pr().routes.length > 1 ? '<p class="zrp-help zrp-autopick">' + (best ? 'The best fit of these ' + pr().routes.length + '. ' : '') + 'Pick another card to check that one instead.</p>' : '') +
					(s.auto && s.stale ? '<p class="zrp-help" role="status">That check had run out (' + Math.round(checkMs() / 60000) + ' minutes), so it was made again. Press Make this route.</p>' : '') +
					(r.missed ? '<p class="zrp-help" role="status">' + esc(r.missed) + '</p>' : '') +
					'<p><strong>Doorhangers will plan:</strong> ' + esc(sm.name || '') + '</p>' +
					'<p>' + esc((sm.houses || 0) + ' houses on ' + (sm.streets || []).join(', ')) + (sm.partial && sm.partial.length ? ' <small>(part of ' + esc(sm.partial.join(', ')) + ')</small>' : '') + '</p>' +
					'<p>' + esc('For ' + (sm.for && sm.for.is_you ? 'you' : ((sm.for && sm.for.name) || 'you')) + (sm.due_text ? ', by ' + sm.due_text : '') + (sm.hours_text ? ', ' + sm.hours_text : '') + (sm.walks > 1 ? ', ' + sm.walks + ' walks' : '')) + '</p>' +
					((sm.lookup || []).length ? '<ul class="zrp-help">' + sm.lookup.map(function (l) { return '<li>' + esc(l) + '</li>'; }).join('') + '</ul>' : '') +
					'<div class="zrp-row"><button type="button" class="zrp-btn zrp-btn-primary" id="zrp-make"' + (s.busy ? ' disabled' : '') + '>' + (s.auto ? 'Make this route' : 'Make the route') + '</button><button type="button" class="zrp-btn zrp-btn-quiet" id="zrp-unsend"' + (s.busy ? ' disabled' : '') + '>' + (s.auto ? (people.filter(function (x) { return String(x.id) !== String(C.userId); }).length ? 'Change who walks it, or add a note' : 'Add a note for the walker') : 'Cancel') + '</button></div>' +
					(s.err ? '<p class="zrp-perr" role="alert">' + esc(s.err) + '</p>' : '') + '</div>';
			}
			return '<div class="zrp-send">' +
				(people.length ? '<label class="zrp-field" for="zrp-for">Who walks it<select class="zrp-scope" id="zrp-for"><option value="">Me</option>' + people.filter(function (x) { return String(x.id) !== String(C.userId); }).map(function (x) { return '<option value="' + esc(x.name) + '"' + (s.for === x.name ? ' selected' : '') + '>' + esc(x.name) + '</option>'; }).join('') + '</select></label>' : '') +
				'<label class="zrp-field zrp-field-wide" for="zrp-snote">Note for the walker<input class="zrp-type" id="zrp-snote" type="text" maxlength="200" value="' + esc(s.notes || '') + '" placeholder="optional"></label>' +
				'<div class="zrp-row"><button type="button" class="zrp-btn zrp-btn-primary" id="zrp-send"' + (s.busy ? ' disabled' : '') + '>Send to Doorhangers</button></div>' +
				(s.err ? '<p class="zrp-perr" role="alert">' + esc(s.err) + '</p>' : (r.missed ? '<p class="zrp-perr" role="alert">' + esc(r.missed) + '</p>' : '')) + '</div>';
		}
		function paintRoutes() {
			var box = root.querySelector('#zrp-proutes'); if (!box) { return; }
			var p = pr();
			var short = compact() && p.sel != null && p.routes.length > 1;
			var opened = Array.prototype.map.call(box.querySelectorAll('details[open]'), function (d) { var a = d.closest('[data-r]'); return (a ? a.getAttribute('data-r') : '') + '|' + d.className; });   // what was open stays open
			box.innerHTML = p.routes.map(routeCard).join('') +
				(short ? '<button type="button" class="zrp-btn zrp-btn-quiet zrp-others" id="zrp-others" aria-expanded="' + !!p.othersOpen + '">' + (p.othersOpen ? 'Hide the other routes' : (p.routes.length - 1) + ' other route' + (p.routes.length === 2 ? '' : 's')) + '</button>' : '') +
				(compact() && p.notes.length ? '<div class="zrp-card zrp-pnotes"><p class="zrp-help">' + p.notes.map(esc).join('<br>') + '</p></div>' : '');   // a sentence's notes go below its routes, never above them
			box.querySelectorAll('details').forEach(function (d) { var a = d.closest('[data-r]'); if (opened.indexOf((a ? a.getAttribute('data-r') : '') + '|' + d.className) !== -1) { d.open = true; } });
			box.classList.toggle('is-short', short); box.classList.toggle('others-open', short && !!p.othersOpen);
			var ot = box.querySelector('#zrp-others'); if (ot) { ot.addEventListener('click', function () { p.othersOpen = !p.othersOpen; paintRoutes(); }); }
			box.querySelectorAll('[data-day]').forEach(function (b) { b.addEventListener('click', function () { pickDay(b.getAttribute('data-day')); }); });
			box.querySelectorAll('[data-pick]').forEach(function (b) { b.addEventListener('click', function () { var i = +b.getAttribute('data-pick'); if (p.sel !== i) { if (held(p.routes[i])) { p.sel = i; p.edit = false; p.send = p.routes[i].press || null; paintRoutes(); paintMap(); return; } if (p.heard) { autoPick(i); return; } p.sel = i; p.edit = false; p.send = null; } paintRoutes(); paintMap(); }); });
			box.querySelectorAll('[data-edit]').forEach(function (b) { b.addEventListener('click', function () { var i = +b.getAttribute('data-edit'); if (held(p.routes[i])) { return; } if (p.sel !== i) { p.sel = i; p.send = freshSend(); p.edit = true; } else { p.edit = !p.edit; } paintRoutes(); paintMap(); }); });
			box.querySelectorAll('[data-block]').forEach(function (b) { b.addEventListener('click', function () { toggle(b.getAttribute('data-block')); }); });
			var sd = box.querySelector('#zrp-send'); if (sd) { sd.addEventListener('click', function () {
				var s = p.send = p.send || {}, fo = box.querySelector('#zrp-for'), no = box.querySelector('#zrp-snote'), h = p.heard;
				s.for = fo ? fo.value : ''; s.notes = no ? no.value : '';
				if (fo && h) {   // who the person chose is who the sentence's plan is for now: a chip changed and planned again, or another card picked, keeps it
					h.for = s.for; h.askWho = false;
					h.chips = (h.chips || []).filter(function (c) { return c.k !== 'for'; }).concat(s.for ? [{ k: 'for', text: 'for ' + s.for }] : []);
					paintPlan();
				}
				sendRoute();
			}); }
			var mk = box.querySelector('#zrp-make'); if (mk) { mk.addEventListener('click', makeRoute); }
			var un = box.querySelector('#zrp-unsend'); if (un) { un.addEventListener('click', function () { if ((p.send && p.send.busy) || held(p.routes[p.sel])) { return; } p.send = { for: (p.send || {}).for, notes: (p.send || {}).notes }; paintRoutes(); }); }
			var od = box.querySelector('#zrp-open-dh'); if (od) { od.addEventListener('click', function () { var rr = p.routes[p.sel], id = (rr && rr.sent && rr.sent.id) || (p.send && p.send.result && p.send.result.id); if (window.Bridge && typeof window.Bridge.loadApp === 'function') { window.Bridge.loadApp('doorhangers', id ? { drop_id: id } : {}); } else { toast('Open Doorhangers from the launcher.'); } }); }
		}
		/* A route whose press is out, or whose answer was lost, is held as it is until the answer is in: it is not checked again, edited
		   or sent again, by a pick, a tap, an edit or a button. The same route in a later plan (the sentence said again while a press is
		   out or unanswered) is held with it: its "twin". When the first press is settled, the twin shows what it showed. */
		var OUT = [];        // routes whose press is out or unanswered
		var MADE = {};       // routes made in this page, by houses and day: the same route in a later plan says so
		var ROW_USED = {};   // rows of the sent list that have settled a lost press
		function routeKey(r) { return r && r.keys && r.keys.length ? r.keys.map(String).sort().join(',') + '|' + String((r.req || pr().req || {}).date || '') : ''; }
		function twinOf(r) {
			OUT = OUT.filter(function (x) { return x.pressing || x.unsure; });
			if (!r || r.pressing || r.unsure || r.sent) { return null; }
			var k = routeKey(r); if (!k) { return null; }
			for (var i = 0; i < OUT.length; i++) { if (OUT[i] !== r && OUT[i].pressKey === k) { return OUT[i]; } }
			return null;
		}
		function whoWords(f) { return f ? f : 'you'; }
		function syncTwin(r) {
			var t = r && r.twin; if (!t || t.pressing || t.unsure) { return; }
			var mine = r.twinFor || '', theirs = t.pressFor || '';
			if (t.sent && mine === theirs) { r.sent = t.sent; }
			else if (t.sent) { r.missed = 'This route is already planned in Doorhangers for ' + whoWords(theirs) + ' (Route #' + (t.sent.id || '') + '). Send it for ' + whoWords(mine) + ' only if ' + (mine ? 'they' : 'you') + ' should walk the same houses too.'; }
			else if (t.missed) { r.missed = t.missed; }
			else if (t.refused) { r.missed = 'Doorhangers refused the press for this route before: ' + t.refused; }
			r.twin = null;
			var p = pr(); if (p.routes[p.sel] === r && !r.sent) { p.send = freshSend() || { for: mine, notes: '' }; }   // who the sentence named stays
		}
		function held(r) {
			if (!r) { return false; }
			syncTwin(r);
			if (!r.twin) { var t = twinOf(r); if (t) { r.twin = t; r.twinFor = forSaid(); } }
			if (!r.twin && !r.sent && !r.missed && !r.pressing && !r.unsure) { var mk = routeKey(r), m = mk && MADE[mk]; if (m && m !== r) { r.twin = m; r.twinFor = forSaid(); syncTwin(r); } }
			return !!(r.pressing || r.unsure || r.twin);
		}
		function toggle(segId) {
			var p = pr(), r = p.routes[p.sel]; if (!r) { return; }
			if (r.sent) { toast('This route is already in Doorhangers. Edit it there.'); return; }
			if (held(r)) { return; }
			P.toggleBlock(r, p.areas, segId, { perHour: (p.res && p.res.per_hour) || (C.perHour ? +C.perHour : 50), when: P.when ? P.when(r.req || p.req) : null }, P.takenBy(p.routes, r));   // its own hours
			p.send = freshSend();
			paintRoutes(); paintMap();
		}
		/* ---------------------------------------------- the map (Doorhangers' Leaflet; painted over, never rebuilt) */
		function ensureMap() {
			var el = root.querySelector('#zrp-pmap'); if (!el || !window.L) { return null; }
			var card = root.querySelector('#zrp-pmapcard'); if (card) { card.hidden = false; }
			if (S.pmap && S.pmap.getContainer() === el) { return S.pmap; }
			if (C.leafletImages) { L.Icon.Default.imagePath = C.leafletImages; }
			var c = (pr().res && pr().res.rows && pr().res.rows[0]) ? [pr().res.rows[0].lat, pr().res.rows[0].lon] : homePoint();
			S.pmap = L.map(el, { zoomControl: true }).setView(c || [20, 0], c ? 16 : 2);
			el.__zrpMap = S.pmap; // the suites reach the map through its element
			L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap contributors' }).addTo(S.pmap);
			pr().layers = { routes: L.layerGroup().addTo(S.pmap), blocks: L.layerGroup().addTo(S.pmap), draw: L.layerGroup().addTo(S.pmap) };
			wireDraw(S.pmap);
			pr().fitted = false;
			if (pr().draw) { paintStrokes(); setDrawing(pr().draw.on); } // a map built again keeps the drawing (a tab switch)
			return S.pmap;
		}
		function paintMap() {
			var p = pr(); if (!p.routes.length && !p.draw) { var card = root.querySelector('#zrp-pmapcard'); if (card) { card.hidden = true; } return; }
			var map = ensureMap(); if (!map) { return; }
			var Ly = p.layers; Ly.routes.clearLayers(); Ly.blocks.clearLayers();
			var all = [];
			p.routes.forEach(function (r, i) {
				if (!r.path.length) { return; }
				var on = p.sel === null || p.sel === i;
				// along the streets: solid where houses are worked, dashed where it walks between (and for a gap the map does not join), a
				// thin dash for the drive between two loops; P where to park
				var pieces = r.pieces && r.pieces.length ? r.pieces : [{ kind: 'work', pts: r.path }];
				var line = L.featureGroup(pieces.filter(function (pc) { return pc.pts && pc.pts.length > 1; }).map(function (pc) {
					var work = pc.kind === 'work' || pc.kind === 'walk', drive = pc.kind === 'drive';
					return L.polyline(pc.pts, { color: r.color, weight: drive ? 2 : (work ? (p.sel === i ? 6 : 4) : 3), opacity: on ? (work ? 0.95 : 0.8) : 0.35, dashArray: work ? null : (drive ? '4 8' : '2 7'), lineJoin: 'round', className: 'zrp-rline zrp-rline-' + i + (drive ? ' zrp-rdrive' : '') });
				}));
				(r.parks || []).forEach(function (pk) { if (pk) { Ly.routes.addLayer(L.marker(pk, { icon: L.divIcon({ className: 'zrp-pmark', html: 'P', iconSize: [22, 22] }), keyboard: false, interactive: false })); } });
				line.on('click', function () { if (held(p.routes[i])) { if (p.sel !== i) { p.sel = i; p.edit = false; p.send = p.routes[i].press || null; paintRoutes(); paintMap(); } return; } if (p.heard && p.sel !== i) { autoPick(i); return; } if (p.heard && p.sel === i && !p.edit) { return; } p.sel = i; p.edit = false; p.send = freshSend(); paintRoutes(); paintMap(); });   // in the sentence's lane a tap on a route is a pick
				Ly.routes.addLayer(line);
				Ly.routes.addLayer(L.circleMarker(r.path[0], { radius: 9, color: '#fff', weight: 2, fillColor: r.color, fillOpacity: 1 }).bindTooltip('Route ' + r.n + ' starts here'));
				all = all.concat(r.path);
			});
			if (p.edit && p.routes[p.sel]) {
				var r = p.routes[p.sel];
				P.nearBlocks(r, p.areas).forEach(function (b) {
					var seg = L.polyline(b.path, { color: b.on ? r.color : '#6B7280', weight: 12, opacity: b.on ? 0.55 : 0.4, dashArray: b.on ? null : '6 8', className: 'zrp-rseg' });
					seg.on('click', function () { toggle(b.id); });
					seg.bindTooltip(esc(b.name + (b.low != null ? ' ' + b.low + '–' + b.high : '') + ': ' + (b.on ? 'tap to take out' : 'tap to put in')));
					Ly.blocks.addLayer(seg);
				});
			}
			// all the routes at first; a route picked (or just drawn) brings the map to it, once per pick. No animation: a
			// theme rule that turns transitions off leaves Leaflet waiting for a transitionend that never comes
			var focus = p.sel !== null && p.routes[p.sel] && p.routes[p.sel].path.length ? p.sel : null;
			if (focus !== null && p.focused !== focus) { try { map.fitBounds(L.latLngBounds(p.routes[focus].path).pad(0.25), { maxZoom: 18, animate: false }); p.focused = focus; p.fitted = true; } catch (e) {} }
			else if (all.length && !p.fitted) { try { map.fitBounds(L.latLngBounds(all).pad(0.15), { animate: false }); p.fitted = true; } catch (e) {} }
			if (focus === null) { p.focused = null; }
		}
		/* ---------------------------------------------- Draw my own (Doorhangers' own way: Move map / Draw route, its stroke color) */
		/* every way out of drawing comes through here, so the map never stays frozen */
		function endDraw() {
			var p = pr(), map = S.pmap;
			if (map) { map.dragging.enable(); map.touchZoom.enable(); map.doubleClickZoom.enable(); map.scrollWheelZoom.enable(); var c = map.getContainer(); c.classList.remove('zrp-drawing'); c.style.touchAction = ''; }
			p.draw = null; paintStrokes(); paintDraw();
		}
		function startDraw() {
			var p = pr(); p.draw = { on: true, strokes: [] }; p.sel = null; p.edit = false; p.send = null;
			var map = ensureMap(); if (!map) { toast('Drawing needs the map (Doorhangers carries it).'); p.draw = null; return; }
			paintDraw(); setDrawing(true); paintRoutes(); paintMap();
		}
		function paintDraw() {
			var box = root.querySelector('#zrp-pdraw'), p = pr(); if (!box) { return; }
			if (!p.draw) { box.innerHTML = ''; return; }
			box.innerHTML = '<div class="zrp-modeseg" role="group" aria-label="Map mode"><button type="button" id="zrp-d-pan" aria-pressed="' + !p.draw.on + '">Move map</button><button type="button" id="zrp-d-draw" aria-pressed="' + p.draw.on + '">Draw route</button></div>' +
				'<p class="zrp-help" id="zrp-d-hint">' + (p.draw.on ? '<strong>Drawing:</strong> drag along the streets you\'ll walk (lift between streets) or circle a block.' : '<strong>Moving the map:</strong> drag and zoom to the block, then tap <strong>Draw route</strong>.') + '</p>' +
				'<div class="zrp-row"><button type="button" class="zrp-btn zrp-btn-primary" id="zrp-d-use"' + (p.draw.strokes.length ? '' : ' disabled') + '>Use my route</button><button type="button" class="zrp-btn zrp-btn-quiet" id="zrp-d-undo"' + (p.draw.strokes.length ? '' : ' disabled') + '>Undo</button><button type="button" class="zrp-btn zrp-btn-quiet" id="zrp-d-cancel">Cancel</button></div>';
			box.querySelector('#zrp-d-pan').addEventListener('click', function () { setDrawing(false); });
			box.querySelector('#zrp-d-draw').addEventListener('click', function () { setDrawing(true); });
			box.querySelector('#zrp-d-undo').addEventListener('click', function () { if (p.draw) { p.draw.strokes.pop(); } paintStrokes(); paintDraw(); });
			box.querySelector('#zrp-d-cancel').addEventListener('click', function () { endDraw(); paintMap(); });
			box.querySelector('#zrp-d-use').addEventListener('click', useDrawing);
		}
		function setDrawing(on) {
			var p = pr(), map = S.pmap; if (!p.draw || !map) { return; }
			p.draw.on = on;
			var c = map.getContainer();
			if (on) { map.dragging.disable(); map.touchZoom.disable(); map.doubleClickZoom.disable(); map.scrollWheelZoom.disable(); c.classList.add('zrp-drawing'); c.style.touchAction = 'none'; }
			else { map.dragging.enable(); map.touchZoom.enable(); map.doubleClickZoom.enable(); map.scrollWheelZoom.enable(); c.classList.remove('zrp-drawing'); c.style.touchAction = ''; }
			paintDraw();
		}
		function paintStrokes() {
			var p = pr(); if (!p.layers) { return; } p.layers.draw.clearLayers();
			((p.draw && p.draw.strokes) || []).forEach(function (s) { p.layers.draw.addLayer(s.type === 'loop' ? L.polygon(s.points, { color: '#F2812A', weight: 4, fillOpacity: 0.12 }) : L.polyline(s.points, { color: '#F2812A', weight: 8, opacity: 0.75, lineCap: 'round', lineJoin: 'round' })); });
		}
		function wireDraw(map) {
			var box = map.getContainer(), cur = null, curLayer = null;
			function ll(ev) { var r = box.getBoundingClientRect(); return map.containerPointToLatLng([ev.clientX - r.left, ev.clientY - r.top]); }
			box.addEventListener('pointerdown', function (ev) {
				var p = pr(); if (!p.draw || !p.draw.on || ev.button > 0 || cur) { return; } // one finger draws
				ev.preventDefault(); try { box.setPointerCapture(ev.pointerId); } catch (e) {}
				var q = ll(ev); cur = [[q.lat, q.lng]];
				curLayer = L.polyline(cur, { color: '#F2812A', weight: 8, opacity: 0.75, lineCap: 'round' }).addTo(map);
			});
			box.addEventListener('pointermove', function (ev) {
				if (!cur) { return; } ev.preventDefault();
				var q = ll(ev), last = cur[cur.length - 1]; if (P.distM(last, [q.lat, q.lng]) < 2) { return; }
				cur.push([q.lat, q.lng]); curLayer.setLatLngs(cur);
			});
			function finish() {
				if (!cur) { return; }
				var pts = cur; cur = null; if (curLayer) { curLayer.remove(); curLayer = null; }
				var s = P.strokeOf(pts), p = pr();
				if (pts.length < 3 || s.length < 15 || !p.draw) { return; }
				p.draw.strokes.push(s); paintStrokes(); paintDraw();
			}
			box.addEventListener('pointerup', finish);
			box.addEventListener('pointercancel', finish);
		}
		function strokesBox(strokes, padM) {
			var la = [], ln = []; strokes.forEach(function (s) { s.points.forEach(function (q) { la.push(q[0]); ln.push(q[1]); }); });
			var lat = (Math.min.apply(null, la) + Math.max.apply(null, la)) / 2, py = padM / 110540, px = padM / (111320 * Math.cos(lat * Math.PI / 180));
			return { xmin: Math.min.apply(null, ln) - px, ymin: Math.min.apply(null, la) - py, xmax: Math.max.apply(null, ln) + px, ymax: Math.max.apply(null, la) + py };
		}
		function useDrawing() {
			var p = pr(), strokes = p.draw && p.draw.strokes; if (!strokes || !strokes.length) { return; }
			var ctx = { perHour: (p.res && p.res.per_hour) || (S.planCfg && S.planCfg.per_hour) || (C.perHour ? +C.perHour : 50), when: P.when ? P.when(p.req) : null }, sb = strokesBox(strokes, 0), token = p.token;
			// a neighborhood already read is used only when its box holds the WHOLE drawing; otherwise the
			// map is read under the drawing (one house in a padded edge is not a reason to cut the rest off)
			var best = -1;
			p.areas.forEach(function (a, ai) { var b = a && !a.error && a._box; if (best === -1 && b && b.xmin <= sb.xmin && b.ymin <= sb.ymin && b.xmax >= sb.xmax && b.ymax >= sb.ymax) { best = ai; } });
			var done = function (ai) {
				var r = P.drawnRoute(p.areas, ai, strokes, ctx, P.takenBy(p.routes, null));
				if (!r.keys.length) { toast('No mapped houses along that drawing that another route does not already have. Draw along the houses.'); return; }
				r.n = p.routes.length + 1; r.color = P.COLORS[(p.routes.length) % P.COLORS.length]; r.ink = P.INK[r.color];
				r.req = { area: p.req.area, date: p.req.date, start: p.req.start, hours: p.req.hours };
				p.routes.push(r); p.sel = p.routes.length - 1; p.edit = false; p.send = freshSend();
				endDraw(); p.fitted = false; paintRoutes(); paintMap();
				var card = root.querySelector('.zrp-route[data-r="' + p.sel + '"]'); if (card && card.scrollIntoView) { try { card.scrollIntoView({ block: 'nearest' }); } catch (e) {} }
			};
			if (best !== -1) { done(best); return; }
			var btn = root.querySelector('#zrp-d-use'); if (btn) { btn.disabled = true; btn.textContent = 'Finding the houses…'; }
			var box = strokesBox(strokes, 60);
			api('plan/area', { method: 'POST', body: { envelope: box } }).then(function (a) {
				if (p.token !== token || !p.draw) { return; } // re-planned or cancelled meanwhile
				a.row = null; a._box = box; a.drawn = true;
				a.wx = (p.res && p.res.forecast && p.res.forecast.date === p.req.date) ? p.res.forecast : { status: 'none', date: p.req.date, window: P.hoursWindow(p.req.start, p.req.hours), message: 'Plan routes for this day to see its forecast.' };
				(a.notes || []).forEach(function (n) { if (p.notes.indexOf(n) === -1) { p.notes.push(n); } });
				p.areas.push(a); done(p.areas.length - 1);
			}, function (e) { toast(e.message); paintDraw(); });
		}
		/* ---------------------------------------------- planning */
		function runPlan() {
			var p = pr(), q = p.req;
			if (!q.area) { p.err = 'Where? Give a ' + zipWord() + ', a neighborhood or town, or an address.'; paintPlan(); return; }
			if (p.draw) { endDraw(); }
			// asked to plan with no day said (another app's "Open in Route Planner"): tomorrow, as the form shows
			if (!q.date) { q.date = dayAfter(today(), 1); }
			if (p.heard && p.heard.formed && !p.heard.ran) { settleHeard(); }
			p.ran = JSON.stringify(q);   // the plan now on its way: pressing Plan routes again for the very same one does nothing
			p.ranWishes = (q.wishes || []).slice();   // the wishes this plan was ranked for
			p.othersOpen = false; if (p.heard) { p.formOpen = false; }   // a new plan starts folded
			p.stage = 'busy'; p.busy = 'Asking for the best neighborhoods near ' + q.area + '…'; p.err = ''; p.notes = []; p.res = null; p.areas = []; p.routes = []; p.sel = null; p.edit = false; p.send = null; p.fitted = false;
			if (p.heard) { if (p.heard.ran || !p.heard.t0) { p.heard.t0 = Date.now(); } p.heard.ran = true; p.heard.ms = 0; }
			paintPlan();
			var token = p.token = {};
			api('plan', { method: 'POST', safe: true, onwait: function (e) { if (p.token === token) { p.busy = waitSays(e); paintPlan(); } }, body: { area: q.area, date: q.date, count: q.count, hours: q.hours, start: q.start, product: q.product || '', wishes: knownWishes(q.wishes) } }).then(function (res) {
				if (p.token !== token) { return; }
				// an answer that is not a plan (no list of neighborhoods) is a failed plan, said so
				if (!res || typeof res !== 'object' || !Array.isArray(res.rows) || !res.request) { var odd = new Error('The plan did not come back in a form the page can read. Try again.'); odd.said = true; throw odd; }
				p.res = res;
				return loadAreas(token, 0);
			}).then(function () {
				if (p.token !== token || !p.res) { return; }
				build();
			}, function (e) {
				if (p.token !== token) { return; }
				p.res = null; p.areas = []; p.routes = [];
				p.stage = 'form'; p.err = planErr(e); paintPlan();
			});
		}
		/* Why a plan failed, in plain words. The site's own words stay as they are; a request that never arrived or that the host's
		   edge answered is said the way the start-up read says it; a fault of the page's own is never shown as code. */
		function plain(e) { return !!e && (e.net === true || e.slow === true || e.bare === true); }
		function planErr(e) {
			if (plain(e)) { return 'The plan could not be made: ' + loadSays(e); }
			return e && (e.status || e.said) && e.message ? e.message : 'The plan could not be read. Try again.';
		}
		/* A sentence that waited for the person's press is settled as its plan starts: the notes that asked come down, and
		   a chip for something the person has since changed on the form comes down too (a chip says what was said; the
		   form's own value then shows under "From the form:"). */
		function settleHeard() {
			var p = pr(), q = p.req, h = p.heard, v = h.vals || {};
			h.notes = (h.notes || []).filter(function (n) { return (h.asks || []).indexOf(n) === -1; });
			h.hold = ''; h.t0 = Date.now();
			h.chips = (h.chips || []).filter(function (c) {
				if (c.k === 'count') { return q.count === v.count; }
				if (c.k === 'area') { return q.area === v.area; }
				if (c.k === 'date') { return q.date === v.date; }
				if (c.k === 'hours' || c.k === 'start') { return (v.hours == null || q.hours === v.hours) && (v.start == null || q.start === v.start); }
				if (c.k === 'product') { return (q.product || '') === (v.product || ''); }   // changed on the form, it shows there
				if (c.k === 'wish') { return (q.wishes || []).indexOf(c.key) !== -1; }
				return true;
			});
		}
		/* Neighborhoods in rank order until there are enough houses for N walks (and one spare neighborhood). The first ones, count + 1
		   of them, are asked for three at a time and put in place in rank order as they come back. Past those, one by one. A read
		   the host's edge turned away is asked again (api's opts.safe) rather than dropping its neighborhood. */
		var AREA_POOL = 3;
		function enoughAreas(i) {
			var p = pr(), rows = p.res.rows, q = p.req, size = Math.round(q.hours * ((p.res && p.res.per_hour) || (C.perHour ? +C.perHour : 50)));
			var have = p.areas.filter(function (a) { return a && !a.error; });
			var houses = have.reduce(function (n, a) { return n + P.prepare(a).usable.length; }, 0);
			return i >= rows.length || (have.length >= Math.min(rows.length, q.count + 1) && houses >= size * q.count * 1.3) || i >= 8;
		}
		/* one neighborhood's houses: resolves to the area; a failed read is an area too (its error said), never a rejection */
		function readArea(token, i) {
			var p = pr(), res = p.res, row = res.rows[i];   // res: this plan's own answer, whatever p.res is by the time the read is back
			var body = row.envelope ? { envelope: row.envelope } : { streets: row.streets, zip: row.zip };
			return api('plan/area', { method: 'POST', safe: true, onwait: function (e) { if (p.token === token) { p.busy = waitSays(e); paintPlan(); } }, body: body }).then(function (a) {
				a.row = row; a.wx = (res.forecasts || {})[row.wx] || res.forecast; a._box = row.envelope || null;
				return a;
			}, function (e) { return { row: row, error: plain(e) ? loadSays(e) : e.message, houses: [], segments: [] }; });
		}
		function placeArea(a) {
			var p = pr();
			if (a.error) { p.areas.push(a); p.notes.push((a.row.name || 'A neighborhood') + ': ' + a.error); return; }
			(a.notes || []).forEach(function (n) { if (p.notes.indexOf(n) === -1) { p.notes.push(n); } });
			if (!a.holder) { var m = 'Doorhangers is not on your account: houses are shown without numbers or No-Solicit signs, and routes cannot be sent.'; if (p.notes.indexOf(m) === -1) { p.notes.push(m); } }
			p.areas.push(a);
		}
		function loadWave(token, n) {
			var p = pr(), got = [], placed = 0, started = 0, done = 0;
			return new Promise(function (finish) {
				function say() { p.busy = 'Reading the map\'s houses: ' + (done ? done + ' of ' + n + ' neighborhoods read…' : n + ' neighborhoods…'); paintPlan(); }
				function pump() {
					while (started < n && started - done < AREA_POOL) {
						(function (k) {
							readArea(token, k).then(function (a) {
								if (p.token !== token) { finish(); return; }
								got[k] = a; done++;
								while (got[placed]) { placeArea(got[placed]); placed++; }   // in rank order, whatever order they came back in
								if (done === n) { finish(); } else { say(); pump(); }
							});
						})(started++);
					}
				}
				say(); pump();
			});
		}
		function loadAreas(token, i) {
			var p = pr(), rows = p.res.rows, q = p.req;
			if (enoughAreas(i)) { return Promise.resolve(); }
			var first = i === 0 ? Math.min(rows.length, q.count + 1, 8) : 0;
			if (first > 1) { return loadWave(token, first).then(function () { if (p.token === token) { return loadAreas(token, first); } }); }
			var row = rows[i];
			p.busy = 'Reading the map\'s houses: ' + (row.name || ('neighborhood ' + (i + 1))) + ' (' + (i + 1) + ' of ' + Math.min(rows.length, Math.max(q.count + 1, i + 1)) + ')…'; paintPlan();
			return readArea(token, i).then(function (a) {
				if (p.token !== token) { return; }
				placeArea(a);
				return loadAreas(token, i + 1);
			});
		}
		function build() {
			var p = pr(), q = p.req;
			p.busy = 'Cutting the walks…'; paintPlan();
			var start = p.res.request && p.res.request.point ? p.res.request.point : null;
			var rq = p.res.request;
			var out = P.buildRoutes(p.areas.map(function (a) { return a.drawn ? null : a; }), { count: q.count, minutes: q.hours * 60, perHour: p.res.per_hour || (C.perHour ? +C.perHour : 50), maxStreets: (S.planCfg && S.planCfg.max && S.planCfg.max.streets) || 12, start: start,
				when: { date: rq.date, start: rq.start, hours: rq.hours } });   // the day and hours, for the schools and places of worship
			out.routes.forEach(function (r) { r.req = { area: rq.area, date: rq.date, start: rq.start, hours: rq.hours }; });
			p.routes = out.routes; p.stage = 'ready'; p.busy = '';
			if (rq.place) { p.notes.unshift('Planned near ' + rq.place + ' (found on the address map).'); }
			if (out.routes.length && out.routes.length < q.count) { p.notes.push('Only ' + out.routes.length + ' distinct route' + (out.routes.length === 1 ? '' : 's') + ' fit here (no two share a house). Draw another, or try a wider area.'); }
			// routes by a school at its drop-off or pick-up were left for another hour
			if (out.moved) { p.notes.push(out.moved + ' route' + (out.moved === 1 ? '' : 's') + ' by a school ' + (out.moved === 1 ? 'was' : 'were') + ' left out for these hours (drop-off or pick-up). Plan another hour to see ' + (out.moved === 1 ? 'it' : 'them') + '.'); }
			var card = root.querySelector('#zrp-pmapcard'); if (card) { card.hidden = !out.routes.length; }
			if (p.heard) { p.heard.ms = Math.max(1, Date.now() - (p.heard.t0 || Date.now())); }
			paintPlan();
			if (p.heard && out.routes.length) { autoPick(); }
		}
		/* A plan asked for in a sentence comes back with its best route picked and Doorhangers' own check of it open, so the one press left
		   is Make this route; picking another card checks that one instead. Nothing is made before the press. A plan asked for on the
		   form keeps the form's steps: Pick, Send to Doorhangers, Make the route. */
		/* What a card's send box starts from after a pick or an edit: in the sentence's lane, who the sentence named
		   (so "for Sam" does not turn into "for me" by tapping a block); on the form's lane, nothing, as before. */
		function freshSend() { var p = pr(); return p.heard ? { for: forSaid(), notes: (p.send && p.send.notes) || '' } : null; }
		function forSaid() {
			var f = (pr().heard && pr().heard.for) || '', people = (S.planCfg && S.planCfg.people) || [];
			return f && people.some(function (x) { return x.name === f && String(x.id) !== String(C.userId); }) ? f : '';
		}
		function autoPick(i) {
			var p = pr(), cfg = S.planCfg || {};
			if (i == null) { i = 0; p.routes.forEach(function (r, k) { if (r.score > p.routes[i].score) { i = k; } }); }
			var r = p.routes[i]; if (!r) { return; }
			if (held(r)) { p.sel = i; p.edit = false; p.send = r.press || null; paintRoutes(); paintMap(); return; }   // its press is out: shown as it stands, never checked again
			var first = p.sel == null;
			p.sel = i; p.edit = false; p.send = { for: forSaid(), notes: '', auto: true };
			if (first) { paintPlan(); } else { paintRoutes(); paintMap(); }   // the first pick also shows "Show the picked one" on the card above
			var ae = document.activeElement;
			if (first && compact() && !(ae && root.contains(ae) && /^(INPUT|SELECT|TEXTAREA)$/.test(ae.tagName))) { bringUp(root.querySelector('.zrp-route.is-picked')); }   // the answer first: the picked route comes into view by itself, never while the person is typing
			if (p.heard && p.heard.askWho) { p.send = { for: '', notes: '' }; paintRoutes(); return; }   // who walks it is the person's to say first
			if (cfg.send && !r.sent && !r.missed && r.houses) { sendRoute(); }   // a card that says it is already planned (or was not made) waits for the person
		}
		/* ---------------------------------------------- Send to Doorhangers: its preview, then the press */
		function sendRoute() {
			var p = pr(), r = p.routes[p.sel], s = p.send = p.send || {}; if (!r) { return; }
			if (r.sent || held(r) || s.busy) { return; }
			var body = P.sendBody(r, r.req || p.req); body.for = s.for || ''; body.notes = s.notes || ''; // the day it was planned for
			s.busy = true; s.err = ''; paintRoutes();
			api('plan/send', { method: 'POST', body: body }).then(function (pv) { s.busy = false; s.step = 'preview'; s.preview = pv; s.at = Date.now(); paintRoutes(); }, function (e) { s.busy = false; s.err = plain(e) ? 'Doorhangers could not be asked: ' + loadSays(e) : e.message; paintRoutes(); });
		}
		function makeRoute() {
			var p = pr(), s = p.send; if (!s || !s.preview || s.busy) { return; }   // one press at a time
			var r = p.routes[p.sel], sm = s.preview.summary || {};
			if (r && held(r)) { return; }
			s.busy = true; s.err = ''; if (r) { r.pressing = true; r.press = s; r.pressKey = routeKey(r); r.pressTop = S.sendTop || 0; r.pressFor = s.for || ''; r.pressAt = Date.now(); r.pressT = upNow(); OUT.push(r); } paintRoutes();
			api('plan/create', { method: 'POST', body: { token: s.preview.token } }).then(function (res) {
				if (r) { r.pressing = false; }
				s.busy = false; s.step = 'done'; s.result = res; if (r) { r.sent = res; if (r.pressKey) { MADE[r.pressKey] = r; } }
				if (+res.logged > (S.sendTop || 0)) { S.sendTop = +res.logged; }
				toast(res.message || 'Planned in Doorhangers.'); paintRoutes(); loadSends();
			}, function (e) {
				/* In the sentence's lane the check was made by the page, not asked for. Doorhangers holds a checked route for a set time
				   (checkMs) and has no rule against the same route being made twice, so:
				   - a check that has plainly run out (by the page's own clock it is as old as Doorhangers holds one, or older) is made
				     again by the page, once; the press is still the person's;
				   - a check Doorhangers no longer holds SOONER than that was used: a press whose answer was lost made the route. The same
				     when no answer came back, or the host's edge answered and not the site. Nothing is made again. The list of sent routes
				     is read, and the card says what it shows (settleSends);
				   - anything else is the site's own refusal, shown as it is; after it, a later "expired" is no reason to check again. */
				if (r) { r.pressing = false; }
				var lane = !!(s.auto && r && !r.sent), here = p.send === s, twins = p.routes.some(function (x) { return x.twin === r; });
				if (lane && here && e.code === 'expired' && !s.stale && !s.tried && s.at && Date.now() - s.at >= checkMs()) { s.stale = true; s.busy = false; s.err = ''; s.step = ''; s.preview = null; sendRoute(); return; }
				s.busy = false;
				if (r && !r.sent && (lane || e.code !== 'expired' || twins || !here) && (e.code === 'expired' || edge(e))) {   // the form's lost press too: it may have made the route
					var why = edge(e) ? 'No answer came back.' : 'Doorhangers no longer holds that check.';
					r.unsure = { why: why, msg: why + ' The route may already have been made. Looking in the list of sent routes…', name: String(sm.name || ''), houses: +sm.houses || 0, date: String(sm.due_by || ''), after: r.pressTop || 0, since: r.pressAt || Date.now(), t0: upNow() };   // the looks are timed from the failure: the site may still be making it
					s.step = ''; s.preview = null; s.auto = false; s.err = '';
					UNSURE.push(r);
					if (here) { paintRoutes(); } else { toast(why + ' The route you pressed may have been made. Looking in the list of sent routes…'); }
					loadSends(); return;
				}
				s.tried = true;   // a press that was refused another way: a later "expired" is not a reason to make the check again
				s.err = e.message; if (r) { r.refused = e.message; }
				if (here || twins) { paintRoutes(); }
			});
		}
		/* How long Doorhangers holds a checked route before the press, in ms (ZRP_Plan::CHECK_SECS, sent at boot; 10 minutes on a server that does not say). */
		function checkMs() { var c = S.planCfg && +S.planCfg.check_secs; return (c >= 60 && c <= 86400 ? c : 600) * 1000; }
		/* Presses whose answer was lost. Once the list of sent routes has been read, each is settled: the route is in the list (made after
		   the last one this page knew of, the same name, houses and day) and the card says it is planned; or it is not, and the card says
		   so and offers to send it again. While the list cannot be read nothing is offered but to read it again: sending again blind is how
		   a second route gets made. */
		var UNSURE = [];   // routes whose press went unanswered
		var LOOK_AGAIN = Array.isArray(C.lookAgain) && C.lookAgain.length ? C.lookAgain.map(Number) : [10000, 30000, 90000];   // (C.lookAgain: the page tests' shorter waits)   // the press may still be being made on the server: look again before saying it was not
		/* Time since the press, by a clock that a phone's time correction does not move */
		function upNow() { try { if (window.performance && typeof performance.now === 'function') { return performance.now(); } } catch (e) {} return Date.now(); }
		var LOOK_ALL = LOOK_AGAIN.reduce(function (a, b) { return a + b; }, 0);
		var lookTimer = null;
		function settleSends(list) {
			if (!UNSURE.length) { return; }
			var p = pr(), again = [];
			// the press made first takes the row made first: presses oldest first, rows oldest first
			var rows = (list || []).slice().sort(function (a, b) { return (+a.id || 0) - (+b.id || 0); });
			UNSURE.splice(0).sort(function (a, b) { return ((a.unsure && a.unsure.since) || 0) - ((b.unsure && b.unsure.since) || 0); }).forEach(function (r) {
				var u = r.unsure; if (!u) { return; }
				var hit = null, shown = p.routes.indexOf(r) !== -1;
				rows.forEach(function (x) {
					if (hit || ROW_USED[x.id] || String(x.name || '') !== u.name || (+x.houses || 0) !== u.houses || String(x.date || '') !== u.date) { return; }
					if (x.by_id != null && String(x.by_id) !== String(C.userId)) { return; }   // someone else's route of the same name is not this press
					var t = Date.parse(String(x.at || '').replace(' ', 'T') + 'Z');
					if (u.after ? +x.id > u.after : (!isNaN(t) && Math.abs(u.since - t) < 1800000)) { hit = x; }
				});
				if (hit) {
					ROW_USED[hit.id] = true;   // one row settles one press: a second lost press of the same name is not "planned" by it
					r.unsure = null;
					r.sent = { id: hit.drop_id, message: 'Route #' + hit.drop_id + ' is planned in Doorhangers.' };
					if (r.pressKey) { MADE[r.pressKey] = r; }
					toast('The route was made: it is in the list of sent routes.');
				} else if (upNow() - (u.t0 != null ? u.t0 : upNow()) < LOOK_ALL) {   // by the clock, not by how many reads: any read may find it, only time says it is not there
					u.msg = u.why + ' The route is not in the list of sent routes yet. It may still be being made: looking again in a moment…';
					again.push(r);
				} else {
					r.unsure = null;
					r.missed = u.why + ' The route is not in the list of sent routes, so it was most likely not made. Send it again if you still want it.';
					if (!shown) { toast('The route you pressed is not in the list of sent routes, so it was most likely not made.'); }
				}
			});
			if (again.length) {
				UNSURE = UNSURE.concat(again);
				if (lookTimer) { clearTimeout(lookTimer); }
				var now = upNow(), due = again.map(function (r) {   // the next of its looks: 10 s, 40 s and 130 s after the press
					var c = 0, t0 = r.unsure.t0 != null ? r.unsure.t0 : now; for (var i = 0; i < LOOK_AGAIN.length; i++) { c += LOOK_AGAIN[i]; if (t0 + c > now) { return t0 + c - now; } }
					return 0;
				});
				lookTimer = setTimeout(function () { lookTimer = null; loadSends(); }, Math.max(50, Math.min.apply(null, due) + 50));
			}
			if (p.routes.length) { paintRoutes(); }
		}
		window.__zrpSends = function () { if (UNSURE.length) { loadSends(); } };   // the signal is back: a list someone is waiting on is read again
		function loadSends() {
			if (!S.planCfg || !S.planCfg.send) { return; }
			api('plan/sends').then(function (r) {
				var all = r.sends || [];
				settleSends(all);
				all.forEach(function (x) { if (+x.id > (S.sendTop || 0)) { S.sendTop = +x.id; } });
				var box = root.querySelector('#zrp-psends'); if (!box) { return; }
				var ss = all.slice(0, 6);
				box.innerHTML = ss.length ? '<div class="zrp-card"><h2>Sent to Doorhangers</h2>' + ss.map(function (x) { return '<p class="zrp-help">' + esc(stamp(x.at)) + ' · ' + esc(x.name) + ' · ' + (+x.houses) + ' houses' + (x.date ? ' · ' + esc(dayText(x.date)) : '') + (x.by ? ' · sent by ' + esc(x.by) : '') + (x.for && x.for !== x.by ? ' for ' + esc(x.for) : '') + '</p>'; }).join('') + '</div>' : '';
				// the routes planned in Doorhangers itself and not walked yet, each one tap from walking
				var pl = Array.isArray(r.planned) ? r.planned : [];
				if (pl.length) {
					box.insertAdjacentHTML('beforeend', '<div class="zrp-card" id="zrp-dhplanned"><h2>Planned in Doorhangers</h2>' + pl.map(function (x, i) {
						return '<div class="zrp-row zrp-dhp"><p class="zrp-help">' + esc(x.name) + ' · ' + (+x.houses) + ' houses' + (x.est_min ? ' · about ' + (x.est_min >= 90 ? (Math.round(x.est_min / 30) / 2) + ' h' : (+x.est_min) + ' min') : '') + (x.date ? ' · ' + esc(dayText(x.date)) : '') + (x.hours ? ' · ' + esc(x.hours) : '') + (x.for ? ' · for ' + esc(x.for) : '') + '</p>' +
							'<button type="button" class="zrp-btn" data-dhp="' + i + '">Start walking</button></div>';
					}).join('') + '</div>');
					box.querySelectorAll('[data-dhp]').forEach(function (b) { b.addEventListener('click', function () { var x = pl[+b.getAttribute('data-dhp')]; if (window.Bridge && typeof window.Bridge.loadApp === 'function') { window.Bridge.loadApp('doorhangers', { drop_id: +x.drop_id }); } else { toast('Open Doorhangers from the launcher.'); } }); });
				}
			}, function () {
				// only when someone is waiting on this list does its failure show: the card says so, and the list's own place offers to read it
				// again (it is read again by itself when the signal comes back)
				if (!UNSURE.length) { return; }
				UNSURE.forEach(function (r) { if (r.unsure) { r.unsure.msg = r.unsure.why + ' The route may already have been made, and the list of sent routes could not be read to check. Read the list again (below) before sending this route again.'; } });
				var box = root.querySelector('#zrp-psends');
				if (box) {
					box.innerHTML = '<div class="zrp-card"><h2>Sent to Doorhangers</h2><p class="zrp-help" role="status">This list could not be read just now.</p><div class="zrp-row"><button type="button" class="zrp-btn zrp-btn-primary" id="zrp-sends-again">Read the list again</button></div></div>';
					var again = box.querySelector('#zrp-sends-again'); if (again) { again.addEventListener('click', loadSends); }
				}
				if (pr().routes.length) { paintRoutes(); }
			});
		}
		/* a launch's options (Doorhangers' button, the ask bar, later the chat's "Open in Route Planner"):
		   area | zip, date | when, count, go. The server re-checks all of it. */
		function applyLaunch(o) {
			o = o || {}; var q = pr().req;
			if (o.hang && typeof o.hang === 'object') { return applyHang(o.hang, o.said); }   // the server's reading of a sentence
			// any other launch is its own command: what the last sentence said (its chips, who it named)
			// goes, and so does the last plan's day unless this launch gives one (an old day could be a day gone by)
			var p = pr(), was = p.heard;
			p.heard = null;
			if (was) {   // the sentence's plan goes with its chips: its cards, its open check ("Make this route" for whoever it named), and a reading or a plan still on its way
				p.token = {}; p.stage = 'form'; p.busy = ''; p.err = ''; p.notes = []; p.res = null; p.areas = []; p.routes = []; p.sel = null; p.edit = false; p.send = null; p.fitted = false; p.ran = ''; p.ranWishes = null;
			}
			if (!(o.date && /^\d{4}-\d{2}-\d{2}$/.test(String(o.date))) && !o.when) { q.date = ''; }
			if (o.zip && zipWhole(o.zip)) { q.area = String(o.zip); }
			if (o.area && typeof o.area === 'string') { q.area = o.area.slice(0, 80); }
			if (o.date && /^\d{4}-\d{2}-\d{2}$/.test(String(o.date))) { q.date = String(o.date); } else if (o.when) { q.date = whenToDate(o.when); }
			if (o.count && +o.count >= 1 && +o.count <= 5) { q.count = Math.round(+o.count); }
			q.product = typeof o.product === 'string' ? knownProduct(o.product) : ''; q.wishes = [];   // the last sentence's For and wishes go too
			return !!(o.go && q.area);
		}
		/* What the server read in a door-hanger sentence (ZRP_Hang::answer's `plan`), put on the form. A fresh command: what was not said is
		   the usual (tomorrow, 2 h, from 10 am), never what the last plan happened to use. The server checks every value again when the
		   plan is asked for. True when the plan should start by itself. */
		function applyHang(h, said) {
			var p = pr(), q = p.req, max = (S.planCfg && S.planCfg.max && S.planCfg.max.count) || 5, n = Math.round(+h.count);
			if (p.draw) { endDraw(); }
			p.formOpen = false; p.othersOpen = false;   // a new sentence starts folded
			p.token = {};   // a plan still loading belongs to the sentence before: its answers are dropped
			p.stage = 'form'; p.busy = ''; p.err = ''; p.notes = []; p.res = null; p.areas = []; p.routes = []; p.sel = null; p.edit = false; p.send = null; p.fitted = false;
			var wn = typeof h.where_note === 'string' ? h.where_note : '', alt = '';
			if (typeof h.area === 'string' && h.area.trim()) { q.area = h.area.trim().slice(0, 80); store('zrp_plan_area', q.area); }
			else if (!wn) { q.area = ''; }   // a place was named that cannot be planned yet (a zone with no city): the last place used must not stand in for it
			// no place said, and the Where box still holds the last one used: say that, so one press can use it (never by itself)
			else if (q.area) { alt = 'No place said. \u201c' + q.area + '\u201d is the last one you used: press Plan routes to use it, or change it first.'; }
			var swap = function (list) { return (Array.isArray(list) ? list : []).slice(0, 6).map(String).map(function (n) { return alt && n === wn ? alt : n; }); };
			q.count = n >= 1 && n <= max ? n : 3;
			var dated = /^\d{4}-\d{2}-\d{2}$/.test(String(h.date || ''));
			q.date = dated ? String(h.date) : ((h.hold === 'day' || h.day_open === true) ? '' : dayAfter(today(), 1));   // a day being asked about is left empty: none is put there for the person
			p.ran = ''; p.ranWishes = null;
			q.start = h.start != null && planChoices().start.indexOf(+h.start) !== -1 ? +h.start : 10;
			q.hours = h.hours != null && planChoices().hours.indexOf(+h.hours) !== -1 ? +h.hours : 2;
			// what the routes are ranked for; a wish the form does not offer comes with its own words
			S.saidWishes = (Array.isArray(h.chips) ? h.chips : []).filter(function (c) { return c && c.k === 'wish' && c.key; }).map(function (c) { return { key: String(c.key), label: String(c.text || c.key) }; });
			q.product = knownProduct(typeof h.product === 'string' ? h.product : ''); q.wishes = knownWishes(h.wishes);
			var was = p.heard;
			p.heard = {
				said: String(said || '').slice(0, 300),
				chips: (Array.isArray(h.chips) ? h.chips : []).slice(0, 20).map(function (c) { return { k: String((c && c.k) || ''), key: String((c && c.key) || ''), text: String((c && c.text) || '') }; }),
				unread: (Array.isArray(h.unread) ? h.unread : []).slice(0, 6).map(String),
				notes: swap(h.notes),
				for: typeof h.for === 'string' ? h.for : '', ms: 0, ran: false, read: true,
				hold: typeof h.hold === 'string' ? h.hold : '', dayOpen: h.day_open === true, askWho: h.ask_who === true, nearOk: h.near_ok === true, whereNote: alt || wn,
				more: Math.max(0, Math.round(+h.unread_more) || 0), cut: !!(was && was.reading && was.cut),
				vals: { count: q.count, area: typeof h.area === 'string' ? h.area.trim().slice(0, 80) : '', date: dated ? String(h.date) : '', start: h.start != null ? +h.start : null, hours: h.hours != null ? +h.hours : null, product: q.product },   // what the reading itself gave, to tell later what the person changed on the form
				asks: swap(h.asks),   // the notes that ask for something: they come down once the person has pressed Plan routes
				t0: was && was.reading && was.t0 ? was.t0 : Date.now()   // counted from when the page was asked (the ask bar's sentence), else from now
			};
			return !!(h.go && q.area);
		}
		function afterHang(go) {
			showHeard();
			if (go && S.planCfg) { runPlan(); return; }
			if (S.planCfg && pr().heard && pr().heard.nearOk && nearMe()) { return; }   // no place said: where the phone is
			var a = root.querySelector('#zrp-p-area');
			var h = pr().heard, d = root.querySelector('#zrp-p-date');
			if (h && h.hold === 'day' && d && ours()) { try { d.focus({ preventScroll: true }); } catch (e) {} }   // the day is what is asked for
			else if (a && (!pr().req.area || (h && h.hold === 'where')) && ours()) { try { a.focus({ preventScroll: true }); } catch (e2) {} }
		}
		/* A sentence that named no place, and asked nothing else: the ZIP the phone is in. One location read, on this sentence only; the
		   point goes to plan/near and nowhere else, and is not kept here either. The ZIP is shown as a chip ("near you, 12345") and put in
		   the Where box, where it can be changed; then the plan starts. No location (refused, no GPS, too slow, no houses there): the
		   sentence waits for a place, and says why. */
		var NEAR_MS = 12000;
		function nearMe() {
			var p = pr(), h = p.heard, geo = navigator.geolocation;
			if (!h || !geo || typeof geo.getCurrentPosition !== 'function') { return false; }
			var token = p.token;   // a newer sentence or launch replaces p.token: this answer is then dropped
			var whereWas = p.req.area || '';   // a place typed while the ZIP is found wins over it
			h.nearOk = false; p.stage = 'busy'; p.busy = 'No place said: finding the ' + zipWord() + ' your phone is in…'; paintPlan();
			var settled = false;
			var settle = function (zip, why) {
				if (settled || p.token !== token || p.heard !== h) { return; }
				settled = true;
				p.stage = 'form'; p.busy = '';
				var aBox = root.querySelector('#zrp-p-area'), typed = !!(aBox && aBox.value.trim() && aBox.value.trim() !== whereWas);
				if (zip && (typed || p.formOpen)) {   // the person is at the form: what they typed wins; nothing starts by itself
					var said2 = typed ? 'Your phone is in ' + zip + '. Plan routes uses the place in the Where box.' : 'Your phone is in ' + zip + ': it is in the Where box. Press Plan routes.', old2 = h.whereNote;
					if (!typed) { p.err = ''; p.req.area = zip; if (aBox) { aBox.value = zip; } h.chips = (h.chips || []).filter(function (c) { return c.k !== 'area'; }).concat([{ k: 'area', key: '', text: 'near you, ' + zip }]); h.vals.area = zip; }
					h.notes = (h.notes || []).map(function (n) { return n === old2 ? said2 : n; }); h.asks = (h.asks || []).map(function (n) { return n === old2 ? said2 : n; }); h.whereNote = said2;
					paintPlan(); return;
				}
				if (zip) {
					var q = p.req; q.area = zip;
					h.chips = (h.chips || []).filter(function (c) { return c.k !== 'area'; }).concat([{ k: 'area', key: '', text: 'near you, ' + zip }]);
					h.notes = (h.notes || []).filter(function (n) { return n !== h.whereNote; }); h.asks = (h.asks || []).filter(function (n) { return n !== h.whereNote; });
					h.vals.area = zip; h.hold = '';
					var a = root.querySelector('#zrp-p-area'); if (a) { a.value = zip; }
					runPlan();
					return;
				}
				var old = h.whereNote, said = why + ' ' + old;   // what it would have said with no phone at all, after why (the last place used, when the Where box has one)
				h.notes = (h.notes || []).map(function (n) { return n === old ? said : n; }); h.asks = (h.asks || []).map(function (n) { return n === old ? said : n; }); h.whereNote = said;
				paintPlan();
				var a2 = root.querySelector('#zrp-p-area'); if (a2 && ours()) { try { a2.focus({ preventScroll: true }); } catch (e) {} }
			};
			var done = false, timer = setTimeout(function () { if (!done) { done = true; settle('', 'Your phone did not say where it is in time.'); } }, NEAR_MS);
			var late = false;   // the ZIP itself is given 20 s; a later answer is dropped
			setTimeout(function () { if (!late) { late = true; settle('', 'Finding your ' + zipWord() + ' took too long.'); } }, NEAR_MS + 20000);
			try {
				geo.getCurrentPosition(function (pos) {
					if (done) { return; } done = true; clearTimeout(timer);
					var c = pos && pos.coords; if (!c || !isFinite(c.latitude) || !isFinite(c.longitude)) { settle('', 'Your phone did not say where it is.'); return; }
					api('plan/near', { method: 'POST', body: { lat: Math.round(c.latitude * 1e4) / 1e4, lng: Math.round(c.longitude * 1e4) / 1e4 } }).then(function (r) {
						var z = r && zipWhole(r.zip) ? String(r.zip) : '';
						settle(z, z ? '' : 'Your ' + zipWord() + ' could not be found.');
					}, function (e) { settle('', e && /^(no_houses|no_point|near|no_doorhangers)$/.test(String(e.code || '')) && e.message ? e.message : 'Your ' + zipWord() + ' could not be found just now.'); });   // only plan/near's own words: a host's answer is said plainly
				}, function () { if (done) { return; } done = true; clearTimeout(timer); settle('', 'Your phone\'s location was not shared.'); },
				{ enableHighAccuracy: false, timeout: NEAR_MS - 1000, maximumAge: 30000 });   // a fix no older than 30 s: driving between towns changes the ZIP
			} catch (e) { if (!done) { done = true; clearTimeout(timer); settle('', 'Your phone\'s location was not shared.'); } }
			return true;
		}
		/* A sentence from the ask bar ({ask}), another app, or the box here. The server reads it, by one table: through the front's own
		   route where the trailer stands on Start (it may be about the trailer, yard signs or a survey, and the front carries on with
		   it), else through this app's. A door-hanger sentence comes back as a plan and starts by itself. */
		var ASK_MAX = 300;   // the most the ask bar hands over: a sentence this long may have lost its end
		function readSentence(text) {
			text = String(text == null ? '' : text).replace(/\s+/g, ' ').trim();
			var cut = Array.from(text).length >= ASK_MAX;
			text = text.slice(0, ASK_MAX);
			if (!text || !S.planCfg) { return false; }
			var p = pr();
			if (p.draw) { endDraw(); }
			var token = p.token = {};
			p.formOpen = false; p.othersOpen = false;   // a new sentence starts folded
			p.stage = 'busy'; p.busy = 'Reading what you asked…'; p.err = ''; p.notes = []; p.res = null; p.areas = []; p.routes = []; p.sel = null; p.edit = false; p.send = null; p.fitted = false;
			p.heard = { said: text, chips: [], unread: [], notes: [], for: '', ms: 0, ran: false, read: false, reading: true, cut: cut, t0: Date.now() };
			p.ran = ''; p.ranWishes = null;
			S.tab = 'plan'; render(); showHeard();
			var front = !!(S.trCfg && window.ZRP_Trailer && typeof window.ZRP_Trailer.park === 'function');
			api(front ? 'trailer/ask' : 'ask', { method: 'POST', safe: !front, body: cut ? { text: text, cut: 1 } : { text: text } }).then(function (r) {
				if (p.token !== token) { return; }
				p.stage = 'form'; p.busy = '';
				if (r && r.route === 'plan' && r.plan && typeof r.plan === 'object') { var go = applyHang(r.plan, text); render(); afterHang(go); return; }
				p.heard = null;
				if (front && r) { S.tab = 'start'; render(); window.ZRP_Trailer.park({ text: text }, r); return; }   // with the answer in hand: the server is not asked twice
				if (r && r.route === 'survey') { S.tab = 'survey'; render(); return; }
				p.err = 'That did not read as a door-hanger plan. Fill in the form, or say it another way.'; render();
			}, function (e) {
				if (p.token !== token) { return; }
				p.stage = 'form'; p.busy = ''; p.err = 'The sentence could not be read: ' + loadSays(e); render();
			});
			return true;
		}
		function openPlan(o) {
			if (o && typeof o.ask === 'string' && o.ask.trim() && S.planCfg) { if (readSentence(o.ask)) { return; } }
			var go = applyLaunch(o);
			if (S.survey && moving()) { return; }
			S.tab = 'plan'; render();
			if (o && o.hang && typeof o.hang === 'object') { afterHang(go); return; }   // from Start's sentence
			if (go && S.planCfg) { runPlan(); }
		}

		/* ------------------------------------------------------------ the Start tab */
		function hasStart() { return !!(S.mkCfg || S.trCfg); }
		/* What the Start tab's scripts may use of the app: its requests, its words, its tabs */
		function startCtx() {
			return {
				api: api, esc: esc, toast: toast, root: root,
				cfg: function () { return S.trCfg; },
				mk: function () { return S.mkCfg; },
				hasPlan: function () { return !!S.planCfg; },
				isFront: function () { return S.tab === 'start'; },
				go: function (tab, o) { if (tab === 'plan' && S.planCfg) { openPlan(o || {}); } else if (tab === 'survey') { S.tab = 'survey'; render(); } }
			};
		}
		/* The sentence box ("three door-hanger routes in Exampleton on Saturday"): on Start; or on the Plan form, where the app opens until
		   there is something to log. With the trailer on Start, its own front draws the box. */
		function sayHtml() {
			return '<div class="zrp-say-row"><label class="zrp-sr" for="zrp-say">Say or type what to plan</label><input id="zrp-say" type="text" maxlength="' + ASK_MAX + '" autocomplete="off" enterkeyhint="send" placeholder="Three routes near Exampleton on Saturday…">' +
				'<button type="button" class="zrp-btn zrp-btn-quiet" id="zrp-say-go">Plan it</button>' +
				(SR ? '<button type="button" class="zrp-btn zrp-btn-quiet zrp-mic" id="zrp-mic" aria-label="Say it" aria-pressed="false">Say it</button>' : '') + '</div>';
		}
		function wireSay(box) {
			var el = box.querySelector('#zrp-say'); if (!el) { return; }
			var send = function () { var v = el.value.trim(); if (v) { el.value = ''; readSentence(v); } };
			el.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); send(); } });
			box.querySelector('#zrp-say-go').addEventListener('click', send);
			var mic = box.querySelector('#zrp-mic'); if (mic) { mic.addEventListener('click', function () { sayListen(el, mic, send); }); }
		}
		/* One sentence by voice; it goes when the speaking stops */
		function sayListen(el, mic, send) {
			var r; if (mic.getAttribute('aria-pressed') === 'true') { return; }
			try { r = new SR(); } catch (e) { toast('The microphone could not start.'); return; }
			var end = function () { mic.setAttribute('aria-pressed', 'false'); mic.textContent = 'Say it'; };
			r.lang = (window.ZDZ && window.ZDZ.ui && window.ZDZ.ui.locale) ? window.ZDZ.ui.locale() : 'en-US'; r.interimResults = true; r.continuous = false;
			r.onresult = function (ev) { var t = ''; for (var i = 0; i < ev.results.length; i++) { t += ev.results[i][0].transcript; } el.value = t; };
			r.onerror = end;
			r.onend = function () { end(); if (el.isConnected) { send(); } };
			mic.setAttribute('aria-pressed', 'true'); mic.textContent = 'Listening…';
			try { r.start(); } catch (e) { end(); }
		}
		function renderStart(main) {
			var x = startCtx();
			if (S.trCfg) { window.ZRP_Trailer.render(main, x); return; }
			main.innerHTML = '<div class="zrp-card zrp-front"><div id="zrp-mkt-slot"></div>' + (S.planCfg ? '<h2>What are you planning?</h2>' + sayHtml() : '') + '<div class="zrp-two">' + (S.planCfg ? '<button type="button" class="zrp-btn zrp-btn-quiet" id="zrp-go-plan">Plan door hangers</button>' : '') + '<button type="button" class="zrp-btn zrp-btn-quiet" id="zrp-go-survey">Drive-by survey</button></div></div>';
			window.ZRP_Marketing.mount(main.querySelector('#zrp-mkt-slot'), x);
			wireSay(main);
			['plan', 'survey'].forEach(function (t) { var b = main.querySelector('#zrp-go-' + t); if (b) { b.addEventListener('click', function () { x.go(t, {}); }); } });
			if (S.zones) { window.ZRP_Zones.front(main, x, S.zones, render); }
		}
		/* Opened with nothing asked (the tile): Start, once there is something of the business's to log or a trailer to park */
		function plainLaunch(mode, o) { return !!((S.mkCfg && S.mkCfg.front) || (S.trCfg && S.trCfg.ready)) && (mode == null || mode === 'default') && !(o && Object.keys(o).length); }
		/* One log ({mkt: id, do}) or a new one ({log: kind}) from another app: the Start tab, then the panel does what was asked */
		function logLaunch(o) {
			if (!S.mkCfg || S.survey) { return false; }
			if (S.trCfg && window.ZRP_Trailer.toFront) { window.ZRP_Trailer.toFront(); }
			S.tab = 'start'; render();
			window.ZRP_Marketing.launch(o);
			return true;
		}
		/* A zone from another app: {zone: id} opens its map, {zone: id, signs: N} looks for corners in it, {zones: 1} every zone */
		function zoneAsked(o) { return !!(S.zones && hasStart() && !S.survey && o && (+o.zone > 0 || o.zones)); }
		function zoneGo(o) {
			var id = +o.zone > 0 ? +o.zone : 0, n = Math.max(0, Math.floor(+o.signs || 0));
			S.tab = 'start';
			if (!S.trCfg) { window.ZRP_Zones.open(id); render(); return; }
			render();
			if (id && n && S.trCfg.yard && S.trCfg.yard.on && window.ZRP_SignFind) { window.ZRP_Trailer.signs({ where: 'zone:' + id, count: n }); } else { window.ZRP_Trailer.zone(id); }
		}

		window.__zrpOpen = function (mode, o) {
			// A start that failed is tried again when the app is opened. What was asked for (the mode, the day, the
			// ZIP) waits in PENDING_MODE / PENDING_OPTS and lands when the answer comes, as it does on a first load.
			if (!S.booted) { boot(); return; }
			// a survey drive keeps its screen whatever is launched; a sentence that lands mid-drive is not read, and says so
			if (mode === 'survey' || S.survey) { if (!S.survey) { S.tab = 'survey'; render(); } else if (o && typeof o.ask === 'string' && o.ask.trim()) { toast('A survey drive is on. End the drive, then ask again.'); } return; }
			if (mode === 'mkt' && logLaunch(o)) { return; }
			if (zoneAsked(o)) { zoneGo(o); return; }
			if (plainLaunch(mode, o)) { if (S.tab !== 'start') { S.tab = 'start'; render(); } return; }
			if (S.planCfg) { openPlan(o); }
		};
		window.__zrpAttach = function (r) { root = r; if (S.map) { try { S.map.remove(); } catch (e) {} S.map = null; } render(); if (!S.booted) { boot(); } }; // And when the theme draws the card again
		window.addEventListener('pagehide', function () { var sv = S.survey; try { if (sv && sv.part && sv.part.recorder && sv.part.recorder.state === 'recording') { sv.part.recorder.requestData(); } } catch (e) {} });

		/* The start-up read. One ask at a time (`booting`),
		   asked patiently (see api()); if it still fails the card says why in plain words with a Try again button, and
		   opening the app, a redrawn card or the phone coming back online each try again by themselves. Nothing here
		   asks on a timer: left alone, a failed start stays failed and quiet. */
		var booting = false;
		/* The focus is ours to place only when our own redraw lost it (it fell to the page) or it is still inside the
		   card: a person who has moved on to another field keeps it. */
		function ours() { var a = document.activeElement; return !a || a === document.body || root.contains(a); }
		function about(secs) { var m = Math.ceil(secs / 60); return m <= 1 ? 'about a minute' : (m <= 90 ? 'about ' + m + ' minutes' : (m <= 36 * 60 ? 'about ' + Math.round(m / 60) + ' hours' : 'more than a day')); }
		function loadSays(e) {
			var then = e && tooLong(e) ? 'The site asks for ' + about(e.wait) + ' before another try.' : 'Wait a moment, then try again.';
			if (e && e.slow) { return 'the site did not answer in time. Wait a moment, then try again.'; }
			if (e && e.net) { return 'this device could not reach the site. Check the connection, then try again.'; }
			if (e && e.bare && e.status === 429) { return 'too many requests reached the site at once, and this one was turned away (HTTP 429). ' + then; }
			if (e && e.bare && BUSY.indexOf(e.status) !== -1) { return 'the site did not answer (HTTP ' + e.status + '). ' + then; }
			if (e && e.bare && e.status) { return 'the site sent an answer the app could not read (HTTP ' + e.status + ').'; }
			return String((e && e.message) || 'no answer'); // WordPress's own words, as before
		}
		/* A line to pass on, so the host can look a refusal up: the edge's id for the request, when it gave one that
		   looks like one, and the minute (UTC). Only for an answer that did not come from WordPress. */
		function loadRef(e) {
			if (!e || !e.bare || !e.status) { return ''; }
			var ray = /^[A-Za-z0-9-]{8,40}$/.test(e.ray || '') ? e.ray : '';
			var at = '';
			try { at = new Date(e.at || Date.now()).toISOString().slice(0, 16).replace('T', ' ') + ' UTC'; } catch (x) {}
			return 'If this keeps happening, tell whoever looks after the site: ' + (ray ? 'request id ' + ray + ' · ' : '') + at;
		}
		function waitSays(e) {
			if (e && e.slow) { return 'The site is slow to answer. Trying again in a moment…'; }
			if (e && e.net) { return 'No connection to the site. Trying again in a moment…'; }
			return 'The site is busy. Trying again in a moment…';
		}
		function bootFailed(e) {
			booting = false; S.wait = '';
			S.err = 'The Route Planner could not load: ' + loadSays(e); S.errRef = loadRef(e);
			// a launch that asked to plan at once (a sentence, "plan 3 routes for Saturday in …") is not carried out later by a start
			// that heals with nobody pressing: the day and the place stay filled in, the press is the person's
			if (PENDING_OPTS && (PENDING_OPTS.go || PENDING_OPTS.ask)) { var keep = {}; Object.keys(PENDING_OPTS).forEach(function (k) { if (k !== 'go' && k !== 'ask') { keep[k] = PENDING_OPTS[k]; } }); PENDING_OPTS = keep; }
			render();
		}
		function boot() {
			if (S.booted || booting) { return; }
			booting = true; S.err = ''; S.errRef = ''; S.wait = '';
			render();
			api('boot', { patient: true, onwait: function (e) { S.wait = waitSays(e); if (!S.booted) { render(); } } }).then(function (b) {
				// an answer that is not the start-up data (a sign-in or "checking your browser" page sent as 200) is a
				// failed start, not an empty app
				if (!b || typeof b !== 'object' || !('vocab' in b)) { var odd = new Error('HTTP 200'); odd.status = 200; odd.bare = true; odd.at = Date.now(); bootFailed(odd); return; }
				var pressed = S.pressed; // Try again was pressed: the focus goes to the app when it is drawn (below)
				booting = false; S.wait = ''; S.pressed = false;
				S.booted = true; S.vocab = b.vocab || []; S.pending = b.pending || []; S.retracted = b.retracted || []; S.drives = b.drives || []; S.audio = b.audio || [];
				S.readback = !!b.readback; S.snap = b.snap ? 1 : 0; S.record = !!b.record; S.reads = b.reads ? 1 : 0; S.codesReady = b.codes ? 1 : 0; S.invoiceCodes = b.invoice_codes ? 1 : 0;
				S.planCfg = b.plan && P ? b.plan : null;
				S.bootAt = Date.now(); // today() counts on from here
				if (S.planCfg) { P.configure({ negative: S.planCfg.negative || [] }); }
				S.trCfg = b.trailer && window.ZRP_Trailer ? b.trailer : null;
				S.mkCfg = b.marketing && window.ZRP_Marketing ? b.marketing : null;
				S.zones = b.zones && b.zones.on && window.ZRP_Zones ? b.zones : null;
				var logNow = PENDING_MODE === 'mkt' && S.mkCfg ? PENDING_OPTS : null;
				var zoneNow = zoneAsked(PENDING_OPTS) ? PENDING_OPTS : null;
				if (logNow || zoneNow || plainLaunch(PENDING_MODE, PENDING_OPTS)) { S.tab = 'start'; }
				else if (PENDING_MODE === 'survey' || !S.planCfg) { S.tab = 'survey'; }
				else {
					S.tab = 'plan';
					var askNow = PENDING_OPTS && typeof PENDING_OPTS.ask === 'string' && PENDING_OPTS.ask.trim() ? PENDING_OPTS.ask : '';
					var goNow = askNow ? false : applyLaunch(PENDING_OPTS);
				}
				render();
				if (pressed && ours()) { var m = root.querySelector('#zrp-main'); if (m) { m.setAttribute('tabindex', '-1'); try { m.focus({ preventScroll: true }); } catch (x) {} } }
				if (S.planCfg && S.tab === 'plan' && goNow) { runPlan(); } flushQueue(); uploadAll();
				if (askNow) { PENDING_OPTS = {}; PENDING_MODE = null; readSentence(askNow); }   // read once, never again on a redraw
				if (logNow) { PENDING_OPTS = {}; PENDING_MODE = null; window.ZRP_Marketing.launch(logNow); }   // once, never again on a redraw
				if (zoneNow) { PENDING_OPTS = {}; PENDING_MODE = null; zoneGo(zoneNow); }
				if (S.audio.some(function (a) { return ['ready', 'submitted', 'reading'].indexOf(a.status) !== -1; })) { refreshAudio(); }
			}, bootFailed);
		}
		// What waits on this phone to be sent goes at once, and a launch is answered at once; else the app starts when it is opened.
		if (queue().length || PENDING_MODE) { boot(); }
		else {
			allParts().then(function (p) { if (p.length) { boot(); } }, function () { /* no store on this phone: nothing waits */ });
			(window.zdzWhenShown || function (el, fn) { fn(); })(root, boot);
		}
	}
	if (document.getElementById('zrp-app')) { start(); }
	document.addEventListener('zdz_widgets_rendered', start);
	document.addEventListener('DOMContentLoaded', start);
})();
