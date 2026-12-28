/* Route Planner: the trailers and the yard signs, logged in two taps and proven by a photo.
 *
 *   LOG THE TRAILER   one tap makes the log and opens the camera in the same tap, carrying which log its photo is for
 *                     (options.for: this page's own key until the log has an id). The shutter is the second tap.
 *   LOG YARD SIGNS    one tap, then one photo at each sign: each photo is a sign, where it stands.
 *   INCOMPLETE        a log with no photo that counts stays at the top, with one line saying what is missing and two
 *                     buttons: Take the photo, Upload the photo (one taken earlier; the site checks it, and it must say
 *                     where it was taken).
 *   PICK UP           a trailer: the camera, for the photo where it is left. Signs: the list, those due first, then the
 *                     nearest; Got it at each (one position fix, taken on that press only) or Not there.
 *   UNDO, CHANGE      on the line at the top, never a confirm box.
 *   BOOKED            what is booked ahead: Drop it off or Start, Move, Call it off; the pins still to place; a customer's
 *                     home among them says to ask the homeowner first, and the answer is saved on its Project.
 *   FROM A PHOTO      a log made from a person's own photo waits for them to confirm it, or they answer one question.
 *
 * Everything shown comes from the server, shaped for whoever asks. A button for a part of the app that is not on this site
 * never appears, because only the server's own answer brings it (can, book, see_mine, asks). Nothing is kept in the
 * browser. A Project's id is text and is only ever handed on, never made a number.
 *
 * app.js hands this script its helpers and an element to draw in: ZRP_Marketing.mount( el, { api, esc, toast, mk() } ),
 * where mk() answers what the panel starts from. For the account in Privacy View (cfg.pv) its own page mounts the same
 * panel over its own requests: test logs only, a place picked from a list, "Use a test photo" in place of the camera and
 * the upload, and Remove on every card. Then nothing here asks where the device is, and no file is ever read. */
(function () {
	'use strict';
	var APP = 'route-planner';
	var UNDO_MS = 10000, FOLLOW_MS = 90000, CAM_MS = 30 * 60 * 1000;
	/* cfg: what the panel started from; list: the server's last list; open: the cards open; pick: the drop being picked up and
	   pickFix the phone's place for it; ask: a "far from the sign" question; line: the line at the top; acting: a press on its
	   way (one at a time); cam: the camera session this page opened; clients: this page's keys and the logs they became */
	var M = { cfg: null, list: null, open: {}, pick: 0, pickFix: null, ask: null, line: null, busy: false, acting: false, cam: null, follow: 0, timers: [], moving: 0, designing: 0, now: null, starting: {}, clients: {}, waitClient: null, noAsk: 0, keep: {} };
	var X = null, slot = null, launching = false, input = null;

	function esc(s) { return X ? X.esc(s) : String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
	function C() { return window.ZRP_CONFIG || {}; }
	function kit() { return (window.ZDZ && window.ZDZ.ui) || {}; }
	function pv() { return !!(M.cfg && M.cfg.pv); }
	function count(n, one, many) { return n + ' ' + (n === 1 ? one : many); }
	function dots(list) { return list.filter(Boolean).join(' · '); }
	function place(x) { return [x.where, x.city].filter(Boolean).join(', '); }

	/* A key of this page's own for a log it has not been given an id for yet */
	function key() {
		var a = '';
		try { var b = new Uint8Array(12); window.crypto.getRandomValues(b); for (var i = 0; i < b.length; i++) { a += ('0' + b[i].toString(16)).slice(-2); } } catch (e) { a = String(Date.now()) + String(Math.random()).slice(2, 12); }
		return a.replace(/[^A-Za-z0-9]/g, '').slice(0, 32);
	}
	/* A Project's id: text, exactly as the server sent it; '' for anything else */
	function project(id) { return typeof id === 'string' && /^[A-Za-z0-9_-]{1,64}$/.test(id) ? id : ''; }

	/* ------------------------------------------------------------ units and maps */
	/* Metres in the business's own units: "300 m", "1.2 km", or "500 ft", "0.7 mi" */
	function far(m) {
		m = Math.max(0, Number(m) || 0);
		if (kit().units && kit().units() === 'metric') { return m >= 1000 ? (Math.round(m / 100) / 10) + ' km' : Math.round(m) + ' m'; }
		return m / 1609.34 >= 0.1 ? (Math.round(m / 160.934) / 10) + ' mi' : Math.round(m * 3.28084) + ' ft';
	}
	function dist(a, b) {
		var x = (b[1] - a[1]) * Math.cos((a[0] + b[0]) / 2 * Math.PI / 180) * 111320, y = (b[0] - a[0]) * 110540;
		return Math.sqrt(x * x + y * y);
	}
	function mapLink(pin, words, directions) {
		var at = pin[0] + ',' + pin[1];
		var url = typeof window.zdzMapsUrl === 'function' ? window.zdzMapsUrl(at, { directions: !!directions })
			: 'https://www.google.com/maps/' + (directions ? 'dir/?api=1&destination=' : 'search/?api=1&query=') + encodeURIComponent(at);
		return '<a href="' + esc(url) + '" target="_blank" rel="noopener">' + esc(words) + '</a>';
	}

	/* ------------------------------------------------------------ the server */
	function api(path, body) {
		return X.api(path, body ? { method: 'POST', body: body } : {}).then(function (r) {
			// for the admin tier an answer brings the week's undone logs with it, the one just undone included
			if (r && M.list && Array.isArray(r.undone)) { M.list.undone = r.undone; M.list.undone_more = !!r.undone_more; }
			return r;
		});
	}
	/* One press at a time. again: what to put right before the refusal is said (read the list, when it may have changed) */
	function press(path, body, ok, fallback, again) {
		if (M.acting) { return Promise.resolve(); }
		M.acting = true;
		return api(path, body).then(function (r) { M.acting = false; return ok(r || {}); }, function (e) { M.acting = false; if (again) { again(); } failed(e, fallback); });
	}
	function items() { return (M.list && M.list.items) || []; }
	function byId(id) { return items().filter(function (it) { return it.id === id; })[0] || null; }
	function put(it) {
		if (!it || !M.list) { return; }
		var found = false;
		M.list.items = items().map(function (x) { if (x.id === it.id) { found = true; return it; } return x; });
		if (!found) { M.list.items.unshift(it); }
	}
	function drop(id) { if (M.list) { M.list.items = items().filter(function (x) { return x.id !== id; }); } }
	function later(fn, ms) { M.timers.push(setTimeout(fn, ms)); }

	/* The line at the top: words, buttons { label, primary, run }, and for how long (0: until something else is said) */
	function say(text, buttons, ms) {
		M.line = { text: text, buttons: buttons || [], until: ms ? Date.now() + ms : 0 };
		draw();
		if (ms) { later(function () { if (M.line && M.line.until && Date.now() >= M.line.until) { M.line = null; draw(); } }, ms + 50); }
	}
	function failed(e, fallback) { M.busy = false; say((e && e.message) || fallback || 'That did not go through. Try again.'); }

	/* The list again; answers whether it was read. A failure keeps what is on the screen. */
	function refresh() {
		trailersNow();
		return api('mkt').then(function (l) {
			M.list = l;
			if (l && Array.isArray(l.designs) && M.cfg) { M.cfg.designs = l.designs; }
			draw();
			return true;
		}, function () { return false; });
	}
	/* Where each trailer is and its next booking, as much as this person may know. Only where trailers are booked. */
	function trailersNow() {
		if (pv() || !M.cfg || !M.cfg.book) { return; }
		api('trailer/now').then(function (r) { M.now = (r && r.trailers) || []; draw(); }, function () {});
	}
	/* After the camera the photos land one by one, some after it closed: read again a few times while any are waiting */
	function follow(waiting) {
		M.follow = Date.now() + (waiting ? FOLLOW_MS : 20000);
		[2500, 7000, 15000, 30000, 60000].forEach(function (ms) { later(function () { if (Date.now() < M.follow) { refresh(); } }, ms); });
	}

	/* ------------------------------------------------------------ the camera */
	function cameraOk() { return !!(M.cfg && M.cfg.camera && window.Bridge && typeof window.Bridge.loadApp === 'function'); }
	/* Opens in the tap itself, before any request: a phone opens its camera only from a tap */
	function camera(kind, ref, sess) {
		if (!cameraOk()) { return false; }
		var what = { app: APP, kind: kind, ref: ref };
		M.cam = { id: sess.id || 0, client: sess.client || '', role: sess.role, sign: sess.sign || 0, t0: Date.now(), 'for': what };
		launching = true;
		try { window.Bridge.loadApp('zdz-camera', { 'for': what }); } catch (e) { M.cam = null; return false; } finally { launching = false; }
		return true;
	}
	document.addEventListener('zcam_live_closed', function (e) {
		var s = M.cam, d = (e && e.detail) || {}, f = d['for'];
		if (!s) { return; }
		if (Date.now() - s.t0 > CAM_MS) { M.cam = null; return; }
		// only the session this page opened: one from the camera's own button says nothing of a log, and its photos are not this log's
		if (!f || f.app !== s['for'].app || f.kind !== s['for'].kind || f.ref !== s['for'].ref) { return; }
		M.cam = null;
		var uids = (Array.isArray(d.capture_uids) ? d.capture_uids : []).filter(function (u) { return typeof u === 'string' && /^[A-Za-z0-9-]{8,64}$/.test(u); });
		var id = s.id || M.clients[s.client] || 0;
		if (!uids.length) { closedWithNothing(id, s.role); return; }
		var send = function (pid) {
			return api('mkt/' + pid + '/captures', { role: s.role, sign: s.sign, uids: uids }).then(function (r) {
				put(r && r.item);
				afterCamera(byId(pid), uids.length, s.role);
				follow(r && r.waiting);
			}, function () { follow(1); });
		};
		if (id) { send(id); } else if (s.client) { M.waitClient = { client: s.client, go: send }; }
	});
	document.addEventListener('zcam_photo_saved', function () { if (M.cam || Date.now() < M.follow) { clearTimeout(M.savedT); M.savedT = setTimeout(refresh, 1500); } });
	document.addEventListener('zdz_app_launch', function (e) { if (!launching && e && e.detail && e.detail.appId === 'zdz-camera') { M.cam = null; } });

	function closedWithNothing(id, role) {
		var after = function () { return refresh().then(function () { var it = byId(id); if (it && it.incomplete) { offerProof(it, 'No photo was taken. ' + it.missing_what); } }); };
		var it = byId(id);
		if (role !== 'sign' || !it || it.kind !== 'signs' || !(it.placing || it.waiting_cam || it.status === 'planned')) { after(); return; }
		// a booked drop's camera: nothing more is coming from it. Said after Start's own answer, so the close is never read before the opening
		(M.starting[id] || Promise.resolve()).then(function () { return api('mkt/' + id + '/captures', { role: 'sign', uids: [] }); }).then(function (r) { put(r && r.item); after(); }, after);
	}
	function afterCamera(it, n, role) {
		if (!it) { return; }
		var photos = count(n, 'sign photo', 'sign photos') + ' taken: ';
		if (role === 'sign' && it.placing) { say(photos + 'one near a pin places that sign; one away from every pin adds a sign. They show here as they upload.', [], UNDO_MS); }
		else if (role === 'sign') { say(photos + 'each one is a sign where it stands. They show here as they upload.', undoButton(it), UNDO_MS); }
		else if (role === 'end') { say(it.title + ': pick-up photo taken. It shows as back once the photo arrives.', [], 6000); }
		else if (role === 'start') { say(it.title + ': photo taken.' + (it.incomplete ? ' It counts once the photo arrives.' : ''), trailerChoices(it).concat(undoButton(it)), UNDO_MS); }
	}

	/* ------------------------------------------------------------ logging */
	function logIt(kind) {
		if (M.busy) { return; }
		var trailer = kind === 'trailer', ck = key();
		var opened = camera(trailer ? 'trailer_start' : 'sign', 'c' + ck, { client: ck, role: trailer ? 'start' : 'sign' });
		M.busy = true;
		draw();
		api('mkt/log', logBody(kind, ck)).then(function (r) {
			M.busy = false;
			var it = r && r.item;
			if (!it) { draw(); return; }
			M.clients[ck] = it.id;
			if (M.waitClient && M.waitClient.client === ck) { var w = M.waitClient; M.waitClient = null; w.go(it.id); }   // the camera closed before the log had its id
			put(it);
			if (trailer) { M.cfg.trailer = it.trailer; } else { M.open[it.id] = M.open[it.id] || !opened; }
			if (opened) { draw(); return; }
			offerProof(it, trailer ? it.title + ' logged. ' + it.missing_what : (pv() ? 'Test yard signs logged. Add one test photo for each sign.' : 'Yard signs logged. Add one photo of each sign.'));
		}, function (e) { M.cam = null; failed(e, 'It could not be logged. Try again.'); });
	}
	/* The design decides what the signs advertise; with no design on, what was picked */
	function logBody(kind, ck) {
		var c = M.cfg, b = kind === 'trailer' ? { kind: kind, trailer: c.trailer } : ((c.designs || []).length ? { kind: kind, design: c.design } : { kind: kind, promoting: c.promoting });
		if (ck) { b.client = ck; }
		if (pv()) { b.city = c.city; }
		return b;
	}
	function upLabel() { return pv() ? 'Use a test photo' : 'Upload the photo'; }

	/* One line for something with no photo that counts: what is missing, and the two ways to add it */
	function offerProof(it, text) {
		var words = text || it.missing_what, role = it.next && it.next.role ? it.next.role : (it.kind === 'trailer' ? 'start' : 'sign');
		if (it.next && it.next['do'] === 'remove') {   // nothing was placed: Remove, never a photo
			M.open[it.id] = true;
			say(words, undoButton(it, 'Remove', true));
			return;
		}
		if (role === 'sign_photo') { M.open[it.id] = true; say(words); return; }
		var b = cameraOk() ? [{ label: 'Take the photo', primary: true, run: function () { takeFor(it, role); } }] : [];
		b.push({ label: upLabel(), primary: pv(), run: function () { upload(it, role, 0); } });
		say(words, b);
	}
	function takeFor(it, role, sid) {
		var kind = sid ? 'sign_photo' : { end: 'trailer_end', sign: 'sign' }[role] || 'trailer_start';
		var as = sid ? 'sign_photo' : role;
		if (!camera(kind, sid ? 's' + sid : 'p' + it.id, { id: it.id, role: as, sign: sid || 0 })) { upload(it, as, sid || 0); return; }
		if (as === 'sign' && (it.placing || it.waiting_cam)) { api('mkt/' + it.id + '/captures', { role: 'sign', uids: [], opening: 1 }).then(null, function () {}); }
		if (as === 'end' && it.kind === 'trailer' && !it.incomplete) { api('mkt/' + it.id + '/pickup', {}).then(function (r) { put(r && r.item); draw(); }, function () {}); }
	}

	/* ------------------------------------------------------------ Upload the photo */
	function upload(it, role, sid) {
		if (pv()) { testPhoto(it, role, sid); return; }
		if (!input) {
			input = document.createElement('input');
			input.type = 'file'; input.accept = 'image/*'; input.style.display = 'none'; input.id = 'zrp-mkt-file';
			document.body.appendChild(input);
		}
		input.multiple = role === 'sign';
		input.onchange = function () {
			var files = Array.prototype.slice.call(input.files || []);
			input.value = '';
			if (files.length) { sendFiles(it.id, role, sid, files); }
		};
		input.click();
	}
	function sendFiles(id, role, sid, files) {
		var done = 0, bad = [];
		say('Checking ' + (files.length === 1 ? 'the photo' : files.length + ' photos') + '…');
		return files.reduce(function (chain, f) {
			return chain.then(function () { return sendFile(id, role, sid, f); }).then(function (r) {
				done++;
				put(r && r.item);
				if (r && r.ok === false && r.why) { bad.push(r.why); }
			}, function (e) { bad.push((e && e.message) || 'One photo did not go up.'); });
		}, Promise.resolve()).then(function () {
			var now = byId(id);
			if (!bad.length) { say(done === 1 ? 'Photo added.' : done + ' photos added.', [], 5000); return; }
			say(bad[0] + (bad.length > 1 ? ' (' + bad.length + ' photos)' : ''), now && now.incomplete ? [{ label: 'Upload another', run: function () { upload(now, role, sid); } }] : []);
		});
	}
	/* Where and when an older photo was taken, read here because the site cannot read a HEIC; for a JPEG the site reads the
	   file itself and takes nothing from this page */
	function readExif(file) {
		var ex = window.exifr, out = {};
		if (!ex || typeof ex.parse !== 'function') { return Promise.resolve(out); }
		return ex.parse(file, { tiff: true, exif: true, gps: true, pick: ['DateTimeOriginal', 'CreateDate', 'GPSLatitude', 'GPSLongitude', 'GPSLatitudeRef', 'GPSLongitudeRef'] }).then(function (d) {
			var t = d && (d.DateTimeOriginal instanceof Date ? d.DateTimeOriginal : (d.CreateDate instanceof Date ? d.CreateDate : null));
			if (t && !isNaN(t.getTime())) {
				var p = function (n) { return (n < 10 ? '0' : '') + n; };
				out.captured_at = t.getFullYear() + '-' + p(t.getMonth() + 1) + '-' + p(t.getDate()) + ' ' + p(t.getHours()) + ':' + p(t.getMinutes()) + ':' + p(t.getSeconds());
				out.time_source = 'exif';
			}
			if (d && typeof d.latitude === 'number' && typeof d.longitude === 'number') { out.gps_lat = d.latitude.toFixed(7); out.gps_lng = d.longitude.toFixed(7); }
			return out;
		}).then(null, function () { return out; });
	}
	function sendFile(id, role, sid, file) {
		return readExif(file).then(function (ex) {
			var fd = new FormData();
			fd.append('photo', file, file.name || 'photo.jpg');
			fd.append('role', role);
			if (sid) { fd.append('sign', String(sid)); }
			Object.keys(ex).forEach(function (k) { fd.append(k, ex[k]); });
			return postForm('mkt/' + id + '/photo', fd, false);
		});
	}
	function postForm(path, fd, again) {
		return fetch((C().rest || '/wp-json/zorderz/v1/route-planner/') + path, { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': C().nonce || '' }, body: fd }).then(function (r) {
			return r.json().then(null, function () { return {}; }).then(function (j) {
				if (r.ok) { return j; }
				if (!again && r.status === 403 && /nonce|cookie/i.test((j && j.code) || '') && C().ajax) {
					// a page left open overnight: WordPress gives a fresh nonce once, then the photo goes again
					return fetch(C().ajax + '?action=rest-nonce', { credentials: 'same-origin' }).then(function (x) { return x.text(); }).then(function (t) {
						t = String(t || '').trim();
						if (!/^[a-f0-9]{6,20}$/i.test(t)) { throw new Error('You are signed out. Sign in again, then add the photo.'); }
						C().nonce = t;
						return postForm(path, fd, true);
					});
				}
				throw new Error((j && j.message) || ('HTTP ' + r.status));
			});
		});
	}
	/* The Privacy View account's own: a test photo in place of a file */
	function testPhoto(it, role, sid) {
		if (!it) { return; }
		press('mkt/' + it.id + '/test-photo', { role: role === 'sign_photo' ? 'sign' : role, sign: sid || 0 }, function (r) {
			var t = r.item || it;
			put(r.item);
			if (role === 'sign' || role === 'sign_photo') {
				M.open[t.id] = true;
				say('Test sign added' + (t.count ? ' (' + t.count.total + ' in this drop)' : '') + '.', [{ label: 'Add another', run: function () { testPhoto(byId(t.id) || t, 'sign', 0); } }], UNDO_MS);
			} else if (role === 'end') { say(t.title + ': back. Test photo added.', [], 5000); }
			else { say(t.title + ': placed. Test photo added.', undoButton(t), UNDO_MS); }
		});
	}

	/* ------------------------------------------------------------ a booking */
	/* Drop it off, or Start for signs: the camera (or the picker) opens in the tap, then the booking becomes what it is */
	function dropIt(it, viaUpload) {
		if (!it || M.acting) { return; }
		var signs = it.kind === 'signs', role = signs ? 'sign' : 'start';
		var opened = !viaUpload && camera(signs ? 'sign' : 'trailer_start', 'p' + it.id, { id: it.id, role: role });
		if (viaUpload) { upload(it, role, 0); }
		var started = press('mkt/' + it.id + '/drop', signs && opened ? { camera: 1 } : {}, function (r) {
			var t = r.item;
			if (!t) { return; }
			put(t);
			M.open[t.id] = true;
			if (viaUpload || opened) { draw(); return; }
			if (signs) { say(r.line || 'Place the signs: a photo at each pin.', placeButtons(t)); return; }
			offerProof(t, t.title + ' dropped off. ' + t.missing_what);
		}, signs ? 'It could not be started just now.' : 'It could not be dropped off just now.', function () { M.cam = null; });
		if (signs) { M.starting[it.id] = started; }
	}
	function placeButtons(it) {
		var now = function () { return byId(it.id) || it; };
		var b = cameraOk() ? [{ label: 'Take the photos', primary: true, run: function () { takeFor(now(), 'sign'); } }] : [];
		b.push({ label: 'Upload the photos', primary: !cameraOk(), run: function () { upload(now(), 'sign', 0); } });
		return b;
	}
	/* What a press leaves of a booking: its card, or nothing. A drop with a homeowner still to answer stays, Called off. */
	function left(it, r, words, ms) { if (r.item) { put(r.item); } else { drop(it.id); } say(r.line || words, [], ms); }
	function leaveOff(it) { press('mkt/' + it.id + '/leave', {}, function (r) { left(it, r, 'Left off.', 6000); }, '', refresh); }
	function callOff(it) { press('mkt/' + it.id + '/cancel', {}, function (r) { left(it, r, 'Called off.', 5000); trailersNow(); }); }
	function moveTo(it, day) { press('mkt/' + it.id + '/move', { day: day }, function (r) { M.moving = 0; put(r.item); trailersNow(); say(r.line || 'Moved.', [], 5000); }, 'It could not be moved to that day.'); }
	function answer(it, sid, ans) {
		M.noAsk = 0;
		press('signs/home/' + sid + '/answer', { answer: ans }, function (r) { left(it, r, 'Saved on the Project.', 8000); }, 'The answer could not be saved just now.', refresh);
	}
	/* The next days as chips, from the site's own day (the server checks the place, the wind and the trailer) */
	function days() {
		var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String((M.cfg && M.cfg.today) || '')), d = m ? new Date(+m[1], +m[2] - 1, +m[3]) : new Date();
		var p = function (n) { return (n < 10 ? '0' : '') + n; }, lang = kit().locale ? kit().locale() : undefined, out = [];
		for (var i = 0; i < 8; i++) {
			var x = new Date(d.getFullYear(), d.getMonth(), d.getDate() + i);
			out.push({ v: x.getFullYear() + '-' + p(x.getMonth() + 1) + '-' + p(x.getDate()), t: i === 0 ? 'Today' : (i === 1 ? 'Tomorrow' : x.toLocaleDateString(lang, { weekday: 'short', month: 'short', day: 'numeric' })) });
		}
		return out;
	}

	/* ------------------------------------------------------------ pick up, Got it, Not there */
	function pickup(it) {
		if (it.kind === 'signs') {
			M.pick = it.id; M.open[it.id] = true; M.ask = null;
			draw();
			fix(function (p) { M.pickFix = p; draw(); });
			return;
		}
		if (cameraOk()) { takeFor(it, 'end'); return; }
		if (!pv()) { upload(it, 'end', 0); }   // the picker opens in the tap
		api('mkt/' + it.id + '/pickup', {}).then(function (r) {
			if (r && r.item) { put(r.item); offerProof(r.item, pv() ? 'Picked up: use a test photo for where you left it.' : 'Picked up: add the photo of where you left it.'); }
		}, failed);
	}
	/* One position fix, only on a press, never in the background */
	function fix(done) {
		if (pv() || !navigator.geolocation) { done(null); return; }
		navigator.geolocation.getCurrentPosition(function (p) { done({ lat: p.coords.latitude, lng: p.coords.longitude, acc: p.coords.accuracy }); }, function () { done(null); }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 });
	}
	/* held: this press is already held (Got it takes the position first, which can take seconds) */
	function signAct(it, s, act, extra, held) {
		if (held) { M.acting = false; }
		var body = Object.assign({ act: act }, extra || {});
		return press('mkt/sign/' + s.id, body, function (r) {
			if (r.ask) { M.ask = { sid: s.id, message: r.message, body: body }; draw(); return; }
			M.ask = null;
			put(r.item);
			if (act !== 'got' && act !== 'missing') { draw(); return; }
			var now = byId(it.id), n = now && now.count ? now.count.out : 0;
			if (!n) { M.pick = 0; }
			say('Sign ' + s.n + (act === 'got' ? ' back.' : ' marked missing.') + (n ? ' ' + n + ' to go.' : ' All signs done.'), [{ label: 'Undo', run: function () { signAct(it, s, 'out'); } }], UNDO_MS);
		});
	}
	function got(it, s) {
		if (M.acting) { return; }
		M.acting = true;
		fix(function (p) { M.pickFix = p || M.pickFix; signAct(it, s, 'got', p || {}, true); });
	}
	function addSignHere(it) {
		fix(function (p) {
			if (!p) { say('The phone gave no location. Take the sign\'s photo instead.'); return; }
			api('mkt/' + it.id + '/sign', p).then(function (r) {
				put(r && r.item);
				var sid = r && r.sign, now = byId(it.id) || it;
				var b = cameraOk() ? [{ label: 'Take the photo', primary: true, run: function () { takeFor(now, 'sign_photo', sid); } }] : [];
				b.push({ label: 'Upload the photo', run: function () { upload(now, 'sign_photo', sid); } });
				say('Sign logged without a photo: it doesn\'t count until it has one.', b);
			}, failed);
		});
	}

	/* ------------------------------------------------------------ undo and change */
	function undo(it) {
		press('mkt/' + it.id + '/undo', {}, function (r) {
			if (r.item) { put(r.item); say(r.line || 'Back to booked.', [], 5000); return; }   // a booking started by mistake is booked again
			drop(it.id);
			say(r.line || 'Removed.', [], 4000);
		});
	}
	function undoButton(it, label, primary) {
		return it && it.can && it.can.undo ? [{ label: label || 'Undo', primary: !!primary, run: function () { undo(it); } }] : [];
	}
	function trailerChoices(it) {
		var all = (M.cfg && M.cfg.trailers) || [];
		if (it.kind !== 'trailer' || all.length < 2) { return []; }
		return all.filter(function (t) { return t.key !== it.trailer; }).map(function (t) {
			return { label: 'It was ' + t.name, run: function () { press('mkt/' + it.id + '/change', { trailer: t.key }, function (r) { if (r.item) { put(r.item); M.cfg.trailer = t.key; say('Changed to ' + t.name + '.', [], 4000); } }); } };
		});
	}
	function setDesign(it, k) {
		press('mkt/' + it.id + '/change', { design: k }, function (r) {
			M.designing = 0;
			if (r.item) { put(r.item); if (r.item.mine) { M.cfg.design = k; } }
			refresh();
		}, 'The design could not be changed. Try again.');
	}
	function again(it) { press('mkt/' + it.id + '/again', {}, function (r) { if (r.item) { put(r.item); refresh(); say(r.item.title + ' logged at its new spot.', undoButton(r.item), UNDO_MS); } }); }
	function removeTest(it) { press('mkt/' + it.id + '/remove', {}, function () { drop(it.id); say('Test log removed.', [], 4000); }); }

	/* ------------------------------------------------------------ logs made from a photo */
	function seen(it, what, sid) {
		var body = { 'do': what }, of = it.see && it.see.what;
		if (sid) { body.sign = sid; }
		if (of && of !== 'signs') { body.what = of; }
		press('mkt/' + it.id + '/seen', body, function (r) {
			if (r.item) { put(r.item); } else if (r.ok) { drop(it.id); }
			say(r.line || 'Saved.', [], 4000);
			refresh();
		});
	}
	/* The server reads only the photos of whoever is signed in, whatever this page sends */
	function lookMine() { press('mkt/see-mine', {}, function (r) { say(r.line || 'Asked.', [], 8000); later(refresh, 300000); }); draw(); }
	function answerAsk(id, what, trailer) {
		if (!id) { return; }
		press('mkt/ask/' + id, what === 'trailer' ? { 'do': what, trailer: trailer } : { 'do': what }, function (r) {
			if (M.list && Array.isArray(r.asks)) { M.list.asks = r.asks; }
			say(r.line || 'Done.', r.undo ? [{ label: 'Undo', run: function () { answerAsk(id, 'undo'); } }] : [], UNDO_MS);   // what it logged is one press to take back
			refresh();
		}, '', refresh);
		draw();
	}

	/* ------------------------------------------------------------ drawing */
	/* A button whose press onClick() carries out: data-<k>="<v>" for each of data */
	function button(label, data, look) {
		var cls = look === 'link' ? 'zrp-link' : (look === 'chip' ? 'zrp-chip' : 'zrp-btn ' + (look === 'primary' ? 'zrp-btn-primary' : 'zrp-btn-quiet'));
		return '<button type="button" class="' + cls + '"' + Object.keys(data).map(function (k) { return data[k] === null ? '' : ' ' + (k === 'pressed' ? 'aria-pressed' : (k === 'off' ? 'disabled' : 'data-' + k)) + '="' + esc(data[k]) + '"'; }).join('') + '>' + esc(label) + '</button>';
	}
	function chips(label, list) { return '<div class="zrp-chips" aria-label="' + esc(label) + '">' + list.join('') + '</div>'; }
	function help(text, more) { return text ? '<p class="' + (more || 'zrp-help') + '">' + esc(text) + '</p>' : ''; }
	/* Only the site's own photo server's small copies (?zdz_media=...), never any other address */
	function thumb(u, cls, size) {
		var o = (typeof location !== 'undefined' && location.origin && location.origin !== 'null') ? location.origin + '/' : '';
		var ok = typeof u === 'string' && o !== '' && u.indexOf(o) === 0 && /^https?:\/\/[^\s"'<>]+\?(?:[^\s"'<>]*&)?zdz_media=\d+&[^\s"'<>]*$/.test(u);
		return ok ? '<img class="' + cls + '" src="' + esc(u) + '" alt="" width="' + size + '" height="' + size + '" loading="lazy" decoding="async">' : '';
	}
	/* "Pick up 1 sign" when only some are due, else all of them */
	function pickWords(it) {
		var c = it.count || {}, n = +c.due || 0;
		return n && n < (+c.out || 0) ? 'Pick up ' + count(n, 'sign', 'signs') : 'Pick up the signs';
	}

	function pill(it) {
		var tag = function (cls, words) { return words ? '<span class="zrp-mkt-pill ' + cls + ' zdz-pair">' + esc(words) + '</span>' : ''; };
		if (it.status === 'planned') { return it.overdue ? tag('is-need', 'Didn\'t happen?') : tag('is-plan', 'Booked'); }
		if (it.placing && !it.incomplete && it.status === 'out') { return tag(it.left_off ? 'is-need' : 'is-plan', String(it.line || '').split(' · ')[0]); }
		if (it.incomplete) { return tag('is-need', 'Incomplete'); }
		if (it.status === 'overdue') { return tag('is-need', it.left || 'Overdue'); }
		if (it.status === 'due') { return tag('is-due', 'Due ' + it.due); }
		if (it.status === 'back') { return tag('is-done', 'Back'); }
		if (it.status === 'called_off') { return tag('is-done', 'Called off'); }
		return tag('', it.left);
	}
	/* What the card says under its place: when, who, what it promotes */
	function meta(it) {
		var c = it.count || {}, b = it.booked || {}, other = b['for'] && b.by !== b['for'] ? b['for'] : '', out = [];
		if (it.status === 'planned' && it.kind === 'signs') {
			out.push('start ' + it.placed, count(+c.planned || 0, 'sign', 'signs'), c.asking ? 'ask ' + count(c.asking, 'homeowner', 'homeowners') + ' first' : '', it.due, other ? other + ' places them' : '');
		} else if (it.placing || it.status === 'called_off') { out.push(it.line); }
		else if (it.waiting_cam) { out.push(it.waiting_cam); }
		else if (it.status === 'planned') { out.push('drop-off ' + it.placed, it.due ? 'back ' + it.due : '', other ? other + ' tows' : ''); }
		else if (it.status === 'back') { out.push(it.kind === 'trailer' ? 'out ' + (it.out_for || '') : it.line, it.back ? (it.kind === 'trailer' ? 'back ' : '') + it.back : ''); }
		else if (!it.incomplete) { out.push(it.kind === 'trailer' ? 'out ' + (it.out_for || '') : '', it.due ? (it.kind === 'trailer' ? 'due back ' : 'pick up ') + it.due : ''); }
		if (!it.mine && ((M.list && M.list.everyone) || it.status === 'called_off')) { out.push(it.who); }
		return dots(out.concat(it.promoting));
	}
	function card(it) {
		var need = it.incomplete || it.overdue, open = !!M.open[it.id], signs = it.kind === 'signs', planned = it.status === 'planned';
		var title = it.title + (signs && it.count && it.count.total ? ' · ' + it.count.total : '');
		var h = '<li class="zrp-mkt-item' + (need ? ' is-need' : '') + '" data-mkt="' + it.id + '"' + (it.color && !need ? ' style="border-left-color:' + esc(it.color) + '"' : '') + '>';
		h += '<button type="button" class="zrp-mkt-head" data-open="' + it.id + '" aria-expanded="' + open + '"><span class="zrp-mkt-headl">' + thumb(it.thumb, 'zrp-mkt-thumb', 44) + '<span class="zrp-mkt-title">' + esc(title) + '</span></span>' + pill(it) + '</button>';
		h += '<p class="zrp-mkt-where">' + esc(place(it) || (it.pin ? 'Pin on the map' : (it.incomplete ? 'Where: from its photo' : ''))) + (it.pin ? ' · ' + mapLink(it.pin, 'Map') : '') + '</p>';
		h += '<p class="zrp-mkt-meta">' + esc(meta(it)) + '</p>';
		h += it.incomplete ? help(it.missing_what, 'zrp-mkt-missing') : '';
		h += seeHtml(it);
		if (planned ? it.overdue : (!signs && open)) { h += help(it.line); }   // a booking's line only when it was missed
		if (it.placing && it.left_off) { h += help('Place the rest, or leave them off.', 'zrp-mkt-missing'); }
		if (signs && (it.placing || (planned && open))) { h += pinList(it); }
		h += zonesHtml(it) + actions(it);
		if (planned && M.moving === it.id) {
			h += chips('Move to which day', days().map(function (d) { return button(d.t, { moveday: d.v, id: it.id, pressed: !!it.booked && it.booked.day === d.v }, 'chip'); }));
		}
		if (open && signs) { h += (it.status === 'called_off' ? '' : signTop(it) + (planned ? '' : signRows(it))) + offList(it); }
		return h + (open ? histHtml(it.history, 'h' + it.id) : '') + '</li>';
	}
	/* What may be done with it: only what the server says this person can */
	function actions(it) {
		var can = it.can || {}, b = [], c = it.count || {};
		var add = function (act, label, primary) { b.push(button(label, { act: act, id: it.id }, primary ? 'primary' : '')); };
		var photos = it.next && (it.next.role === 'start' || it.next.role === 'end' || (it.next.role === 'sign' && it.kind === 'signs'));
		if (it.status === 'planned') {
			if (can.drop) { add('drop', it.kind === 'signs' ? 'Start' : 'Drop it off', 1); }
			if (can.move) { add('move', M.moving === it.id ? 'Keep the day' : 'Move'); }
			if (can.cancel) { add('cancel', 'Call it off'); }
			if (can.undo) { add('undo', 'Undo'); }
			if (it.pin) { b.push(mapLink(it.pin, 'Go', true).replace('<a ', '<a class="zrp-btn zrp-btn-quiet" ')); }
		} else if (it.placing && can.act) {
			if (cameraOk()) { add('place', 'Take the photos', 1); }
			add('upload', 'Upload the photos', !cameraOk());
			if (can.leave) { add('leave', 'Leave them off'); }
			if (can.undo && !c.total) { add('undo', 'Back to booked'); }
			if (c.out) { add('pickup', pickWords(it), it.status === 'due' || it.status === 'overdue'); }
		} else if (it.status !== 'back' && can.act) {
			if (it.incomplete && photos) {
				if (cameraOk()) { add('photo', 'Take the photo', 1); }
				add('upload', upLabel(), pv());
			} else if (it.kind === 'trailer') { if (!it.incomplete) { add('pickup', 'Pick up or move it', 1); } }
			else {
				if (c.out) { add('pickup', pickWords(it), !it.incomplete); }
				if ((cameraOk() || pv()) && !(it.next && it.next['do'] === 'remove')) { add('more', pv() ? 'Add a test sign' : 'Add signs'); }
			}
		} else if (it.status !== 'back' && can.pickup && it.kind === 'trailer') { add('pickup', 'Pick up or move it', 1); }
		if (can.again) { add('again', 'Parked it somewhere new? Log it here', 1); }
		if (can.undo && it.incomplete && !pv() && !it.placing) { add('undo', 'Remove'); }
		if (pv() && can.remove) { add('remove', 'Remove test log'); }
		return b.length ? '<div class="zrp-row zrp-mkt-acts">' + b.join('') + '</div>' : '';
	}
	/* What was done to a log, when and by whom: only the admin tier is sent it. It stays open across a redraw. */
	function keep(k) { return ' data-keep="' + esc(k) + '"' + (M.keep[k] ? ' open' : ''); }
	function histHtml(list, k) {
		if (!Array.isArray(list) || !list.length) { return ''; }
		return '<details class="zrp-mkt-hist"' + keep(k) + '><summary>History</summary><ol class="zrp-mkt-histl">' + list.map(function (e) { return '<li>' + esc(dots([e.when, e.what, e.who])) + '</li>'; }).join('') + '</ol></details>';
	}
	function undoneHtml() {
		var u = (M.list && M.list.undone) || [];
		if (!u.length) { return ''; }
		return '<details class="zrp-mkt-done zrp-mkt-undone"' + keep('undone') + '><summary>Undone this week (' + u.length + (M.list.undone_more ? '+' : '') + ')</summary><ul class="zrp-mkt-list">' + u.map(function (x) {
			var when = x.when ? 'undone ' + x.when + (x.by && !x.by_self ? ' by ' + x.by : '') : '';
			return '<li class="zrp-mkt-item" data-undone="' + (+x.id) + '"><p class="zrp-mkt-title">' + esc(x.title) + '</p><p class="zrp-mkt-meta">' + esc(dots([x.who, when])) + '</p>' + histHtml(x.history, 'u' + (+x.id)) + '</li>';
		}).join('') + '</ul></details>';
	}

	/* The pins left to place, nearest first once the phone said where it is; each with directions */
	function pinList(it) {
		var at = M.pickFix ? [M.pickFix.lat, M.pickFix.lng] : null, m = function (p) { return p.pin ? dist(at, p.pin) : 1e9; };
		var pins = (it.pins || []).slice();
		if (!pins.length) { return ''; }
		if (at) { pins.sort(function (a, b) { return m(a) - m(b); }); }
		return '<ol class="zrp-mkt-pins" aria-label="Signs to place">' + pins.map(function (p, i) {
			var cls = ((i === 0 ? 'is-next' : '') + (p.home ? ' is-home' : '')).trim();
			return '<li' + (cls ? ' class="' + cls + '"' : '') + '><span class="zrp-pin-n' + (p.home ? ' is-home' : '') + '">' + (+p.n) + '</span> ' + (i === 0 ? '<strong>Next:</strong> ' : '') + esc(place(p)) + (at && p.pin ? ' · ' + far(m(p)) : '') + (p.pin ? ' · ' + mapLink(p.pin, 'Directions', true) : '') + homeBits(it, p) + '</li>';
		}).join('') + '</ol>';
	}
	/* A customer's home (a pin, a sign placed before the answer was saved, or a home left off): ask first, then the answer.
	   A no can be saved at any time, a yes taken back too, so the home is never offered again; a yes only while a pin waits or
	   a sign stands. */
	function homeBits(it, x) {
		var hm = x && x.home;
		if (!hm) { return ''; }
		var ans = function (what, label, look) { return button(label, { hans: what, sid: x.id, id: it.id }, look); };
		var gone = !!x.off || x.state === 'back' || x.state === 'missing', proj = project(hm.project);
		var go = proj && window.Bridge && typeof window.Bridge.loadApp === 'function' ? button('Open the Project', { proj: proj }, 'link') : '';
		var row = function (words, more) { return '<div class="zrp-row zrp-mkt-home"><span class="zrp-help">' + words + '</span>' + more + '</div>'; };
		if (hm.ok === 'no') { return '<div class="' + (gone ? 'zrp-help' : 'zrp-mkt-missing') + ' zrp-mkt-home">The homeowner said no' + (gone ? '.' : ': pick it up.') + ' ' + go + '</div>'; }
		if (M.noAsk === +x.id) {
			return '<div class="zrp-row zrp-mkt-ask zrp-mkt-home" role="alert"><span>' + (hm.ok === 'yes' ? 'They changed their mind?' : 'They said no?') + ' That home will not be offered for a yard sign again.</span>' + ans('no', 'They said no', 'primary') + ans('back', 'Back') + '</div>';
		}
		if (hm.ok === 'yes') { return row('The homeowner said yes.', go + ans('ask-no', 'They changed their mind', 'link')); }
		if (gone) { return row('Did the homeowner say no?', ans('ask-no', 'They said no') + go); }
		return row('Ask the homeowner first.', ans('yes', 'They said yes', 'primary') + ans('ask-no', 'They said no') + go);
	}
	/* The customers' homes left off or whose sign was removed, so a no that comes later is still saved */
	function offList(it) {
		var off = it.homes_off || [];
		return off.length ? '<div class="zrp-mkt-off">' + off.map(function (x) {
			return '<div class="zrp-mkt-off-row"><span class="zrp-help">' + (x.removed ? 'Removed: ' : 'Left off: ') + esc(place(x)) + '</span>' + homeBits(it, { id: x.id, home: x.home, off: true }) + '</div>';
		}).join('') + '</div>' : '';
	}

	/* The drop's design and how many of it are free, with Change; then what each place's own code says about its signs where
	   they stand: said, never refused. A line that is not a yes is marked. */
	function signTop(it) {
		var ds = (M.cfg && M.cfg.designs) || [], h = '', line = function (words, ok) { return help(words, 'zrp-help zrp-mkt-rule' + (ok ? '' : ' zrp-mkt-missing')); };
		var change = it.can && it.can.act && it.status !== 'back' && it.status !== 'planned' && !it.placing && ds.length > 1;   // a booked design stays
		if (it.design_words) { h += '<p class="zrp-help zrp-mkt-design">' + esc(it.design_words) + (change ? ' · ' + button(M.designing === it.id ? 'Keep it' : 'Change', { act: 'design', id: it.id }, 'link') : '') + '</p>'; }
		else if (change) { h += '<p class="zrp-help zrp-mkt-design">' + button(M.designing === it.id ? 'Not now' : 'Which yard signs are they?', { act: 'design', id: it.id }, 'link') + '</p>'; }
		if (change && M.designing === it.id) { h += chips('Which yard signs are in this drop', ds.map(function (d) { return button(d.name, { setdesign: d.key, id: it.id, pressed: d.key === it.design }, 'chip'); })); }
		(it.rules || []).forEach(function (r) { h += line(r.line, r.ok) + line(r.fit, r.fits); });
		return h;
	}
	function signRows(it) {
		var ss = (it.signs || []).slice(), can = it.can || {}, picking = M.pick === it.id, f = M.pickFix;
		var here = can.act && it.status !== 'back' && !pv() ? button('Log a sign here without a photo', { act: 'here', id: it.id }, 'link') : '';
		if (!ss.length) { return help(pv() ? 'No test signs yet. Add one test photo for each sign.' : 'No signs yet. Take one photo at each sign.') + (here ? '<div class="zrp-row">' + here + '</div>' : ''); }
		if (picking) {   // the signs out first, those due first among them, then the nearest
			var m = function (s) { return f && s.pin ? dist([f.lat, f.lng], s.pin) : 1e9; }, rank = function (s) { return s.state !== 'out' ? 2 : (s.due_now ? 0 : 1); };
			ss.sort(function (a, b) { return rank(a) - rank(b) || m(a) - m(b); });
		}
		var stop = picking ? button('Stop picking up', { act: 'donepick', id: it.id }, 'link') : '';
		return '<ol class="zrp-mkt-signs">' + ss.map(function (s) { return signRow(it, s, picking); }).join('') + '</ol>' + (here || stop ? '<div class="zrp-row">' + here + stop + '</div>' : '');
	}
	function signRow(it, s, picking) {
		var can = it.can || {}, f = M.pickFix, out = s.state === 'out', b = '';
		var act = function (what, label, look) { b += button(label, { sact: what, sid: s.id, id: it.id }, look); };
		var away = picking && f && s.pin ? far(dist([f.lat, f.lng], s.pin)) + ' away' : '';
		var h = '<li class="zrp-mkt-sign is-' + esc(s.state) + (s.missing_what ? ' is-need' : '') + '"><div class="zrp-mkt-srow">' + thumb(s.thumb, 'zrp-mkt-sthumb', 40) + '<div><strong>Sign ' + (+s.n) + '</strong> · ' + esc(dots([s.where || 'pin', away])) + (s.pin ? ' · ' + mapLink(s.pin, 'Map') : '') + '</div></div>';
		if (s.see === 1 && out && can.seen && !(it.see && it.see.sign)) {
			h += '<div class="zrp-row"><span class="zrp-help">From your photo, not confirmed yet.</span>' + button('Not a sign', { act: 'seen-not', sid: s.id, id: it.id }) + '</div>';
		}
		h += '<div class="zrp-help">' + esc(out ? (s.due_now ? 'due ' : 'until ') + s.due + (s.at_home ? ' · at a customer\'s home' : '') : (s.state === 'back' ? 'back ' + s.back : 'missing')) + '</div>';
		h += homeBits(it, s) + help(s.missing_what, 'zrp-mkt-missing');
		if (can.act && !out && s.missing_what) {   // picked up or missing, one never proven can still get its photo, or go
			if (s.state === 'back') { act('upload', upLabel(), 'primary'); }
			act('undo', 'Remove this sign');
		}
		if (can.act && out) {
			if (s.missing_what) {
				if (cameraOk()) { act('photo', 'Take the photo', 'primary'); }
				act('upload', upLabel());
			}
			if (picking) { act('got', 'Got it', 'primary'); act('missing', 'Not there'); }
			else if (!pv()) { act(s.at_home ? 'world' : 'home', s.at_home ? 'Not at a customer\'s home (' + M.cfg.days.world + ' days)' : 'At a customer\'s home (' + M.cfg.days.home + ' days)', 'link'); }
		}
		h += b ? '<div class="zrp-row">' + b + '</div>' : '';
		if (can.act && out && M.ask && M.ask.sid === s.id) {
			b = '';
			act('sure', 'Got it anyway', 'primary');
			act('nosure', 'Not yet');
			h += '<div class="zrp-row zrp-mkt-ask" role="alert"><span>' + esc(M.ask.message) + '</span>' + b + '</div>';
		}
		return h + '</li>';
	}

	/* The zones a log stands in, as the server says them: a Keep out always, marked; a focus zone when the card is open */
	function zonesHtml(it) {
		var open = !!M.open[it.id], ds = (M.cfg && M.cfg.designs) || [];
		return (it.zones || []).filter(function (z) { return z.kind === 'keepout' || open; }).map(function (z) {
			var d = z.use_design && open && it.can && it.can.act && it.status !== 'back' ? ds.filter(function (x) { return x.key === z.use_design; })[0] : null;
			return '<p class="zrp-help zrp-mkt-zone' + (z.mark ? ' zrp-mkt-missing' : '') + '">' + esc(z.line) + (d ? ' ' + button('Use ' + d.name, { setdesign: d.key, id: it.id }, 'link') : '') + '</p>';
		}).join('');
	}
	/* A log made from a photo and not confirmed yet: the line, Confirm, and Not a sign or It wasn't */
	function seeHtml(it) {
		var sx = it.see, b = '';
		if (!sx || !sx.line) { return ''; }
		if (it.can && it.can.seen) {
			b = button('Confirm', { act: 'seen-ok', id: it.id }, 'primary');
			if (sx.what !== 'signs') { b += button('It wasn\'t', { act: 'seen-not', id: it.id }); }
			else if (sx.sign) { b += button('Not a sign', { act: 'seen-not', sid: sx.sign, id: it.id }); }
		}
		return help(sx.line, 'zrp-mkt-see') + (b ? '<div class="zrp-row zrp-mkt-acts">' + b + '</div>' : '');
	}
	/* A question from the person's own photo: its buttons are the server's, and so is what an answer does */
	function askHtml(a) {
		return '<div class="zrp-mkt-item is-need zrp-mkt-ask" data-seeask="' + (+a.id) + '">' + thumb(a.thumb, 'zrp-mkt-askimg', 64) + '<div class="zrp-mkt-askmain">' + help(a.line, 'zrp-mkt-see') + help(a.why) + '<div class="zrp-row zrp-mkt-acts">' +
			(a.buttons || []).map(function (x) { return button(x.label, { askid: +a.id, askdo: x['do'], asktr: x.trailer || '', off: M.acting ? 'disabled' : null }, x['do'] === 'no' ? '' : 'primary'); }).join('') + '</div></div></div>';
	}
	/* Each trailer now: only what this person may know (the server leaves out the rest) */
	function nowHtml() {
		var word = { out: 'out', due: 'due back today', overdue: 'overdue', logging: 'being logged', moving: 'being moved', away: 'not on a street', back: 'back', booked: 'free now' };
		if (!(M.now || []).length) { return ''; }
		return '<details class="zrp-mkt-now"' + keep('now') + '><summary>Trailers now</summary><ul class="zrp-mkt-list">' + M.now.map(function (t) {
			var bits = dots([word[t.state] || t.state, t.where ? 'at ' + t.where : '', t.since ? 'since ' + t.since : '', t.due && t.state !== 'back' ? 'due back ' + t.due : '', t.who]);
			return '<li class="zrp-mkt-item"' + (t.color ? ' style="border-left-color:' + esc(t.color) + '"' : '') + '><p><strong>' + esc(t.name) + '</strong> · ' + esc(bits) + (t.pin ? ' · ' + mapLink(t.pin, 'Take me there', true) : '') + '</p>' +
				(t.next ? help('Next: ' + dots([t.next.at + (t.next.where ? ' at ' + t.next.where : ''), t.next.who])) : '') + '</li>';
		}).join('') + '</ul></details>';
	}

	function logButtons(c) {
		var tr = (c.trailers || []).filter(function (t) { return t.key === c.trailer; })[0], ds = c.designs || [], h = '';
		var d = ds.filter(function (x) { return x.key === c.design; })[0] || ds[0];
		var big = function (id, what, words) { return '<button type="button" class="zrp-mkt-big" id="' + id + '" data-log="' + what + '"' + (M.busy ? ' disabled' : '') + '><strong>' + (what === 'trailer' ? 'Log the trailer' : 'Log yard signs') + '</strong><span>' + esc(words) + '</span></button>'; };
		if (d) { c.design = d.key; }
		h = '<div class="zrp-mkt-log">' + (c.may && c.may.tow && tr ? big('zrp-mkt-trailer', 'trailer', dots([tr.name, tr.brand])) : '') +
			big('zrp-mkt-signs', 'signs', d ? dots([d.name, d.free === null || d.free === undefined ? '' : d.free + ' free']) : (c.promoting || 'One photo at each sign')) + '</div>';
		if (c.see_mine) { h += '<p class="zrp-help zrp-mkt-mine">' + button('Look through my photos from this week', { mine: 1, off: M.busy || M.acting ? 'disabled' : null }) + ' A yard sign or trailer of ours in one of your photos is logged for you to confirm.</p>'; }
		if (c.may && c.may.tow && (c.trailers || []).length > 1) { h += chips('Which trailer', c.trailers.map(function (t) { return button(t.name, { trailer: t.key, pressed: t.key === c.trailer }, 'chip'); })); }
		if (ds.length > 1) { h += chips('Which yard signs', ds.map(function (x) { return button(x.name, { design: x.key, pressed: x.key === c.design }, 'chip'); })); }
		else if (!ds.length && (c.promote || []).length > 1) { h += chips('What the signs advertise', c.promote.map(function (p) { return button(p, { promote: p, pressed: p === c.promoting }, 'chip'); })); }
		h += help(c.setup);
		if (!c.check) { h += help('The photo check is not on this site yet: logs are kept, but no photo counts as proof until it is.', 'zrp-err'); }
		if (c.pv) {
			if ((c.cities || []).length) { h += '<div class="zrp-row zrp-mkt-city"><label for="zrp-mkt-city">Place for the next test log</label> <select id="zrp-mkt-city" data-city="1">' + c.cities.map(function (x) { return '<option value="' + esc(x.code) + '"' + (x.code === c.city ? ' selected' : '') + '>' + esc(x.name) + '</option>'; }).join('') + '</select></div>'; }
			h += help(c.hint) + help(c.note, 'zrp-help zrp-mkt-note');
		}
		return h;
	}
	/* Counted from what is on the screen: an answer changes one card at a time, and the line must agree with the cards */
	function weekWords() {
		var w = { finish: 0, trailers: 0, signs: 0 };
		items().forEach(function (x) {
			if (x.section !== 'now') { return; }
			w.finish += x.incomplete ? 1 : 0;
			w.trailers += x.kind === 'trailer' && !x.incomplete ? 1 : 0;
			w.signs += x.kind === 'signs' && x.count ? x.count.live || 0 : 0;   // out and proven
		});
		return dots([w.finish ? w.finish + ' to finish' : '', w.trailers ? count(w.trailers, 'trailer', 'trailers') + ' out' : '', w.signs ? count(w.signs, 'sign', 'signs') + ' out' : '']);
	}
	function draw() {
		if (!slot || !slot.isConnected || !M.cfg) { return; }
		slot.querySelectorAll('details[data-keep]').forEach(function (d) { M.keep[d.getAttribute('data-keep')] = d.open; });
		var part = function (name) { return items().filter(function (x) { return x.section === name; }); }, all = !!(M.list && M.list.everyone);
		var list = function (rows) { return '<ul class="zrp-mkt-list">' + rows.map(card).join('') + '</ul>'; };
		var title = function (words, more) { return '<h3 class="zrp-mkt-h">' + words + (more ? ' <span>' + esc(more) + '</span>' : '') + '</h3>'; };
		var now = part('now'), coming = part('coming'), done = part('done'), asks = (M.list && M.list.asks) || [];
		var h = '<div class="zrp-mkt">' + logButtons(M.cfg);
		if (M.line) { h += '<div class="zrp-mkt-line" role="status"><span>' + esc(M.line.text) + '</span>' + M.line.buttons.map(function (b, i) { return button(b.label, { line: i }, b.primary ? 'primary' : ''); }).join('') + '</div>'; }
		if (asks.length) { h += '<div class="zrp-mkt-asks" aria-label="Questions from your photos">' + asks.map(askHtml).join('') + '</div>'; }
		h += title(all ? 'Out now, everyone\'s' : 'Yours, out now', weekWords());
		h += now.length ? list(now) : help('Nothing out. Log the trailer where you park it, or a yard sign where you push it in.');
		if (coming.length) { h += title(all ? 'Booked, everyone\'s' : 'Your bookings', String(coming.length)) + list(coming); }
		h += nowHtml();
		if (done.length) { h += '<details class="zrp-mkt-done"' + keep('done') + '><summary>Done lately (' + done.length + ')</summary>' + list(done) + '</details>'; }
		slot.innerHTML = h + undoneHtml() + '</div>';
	}

	/* ------------------------------------------------------------ presses */
	/* Every press inside the panel comes here. It runs in the tap itself, so the camera and the picker may open from it. */
	function onClick(e) {
		var b = e.target && e.target.closest ? e.target.closest('button') : null;
		if (!b || b.disabled || !slot || !slot.contains(b)) { return; }
		var a = function (k) { return b.getAttribute('data-' + k); }, it = byId(+a('id')), sid = +a('sid') || 0;
		if (a('log')) { logIt(a('log')); }
		else if (a('mine')) { lookMine(); }
		else if (a('trailer')) { M.cfg.trailer = a('trailer'); draw(); }
		else if (a('design')) { M.cfg.design = a('design'); draw(); }
		else if (a('promote')) { M.cfg.promoting = a('promote'); draw(); }
		else if (a('line')) { var x = M.line && M.line.buttons[+a('line')]; M.line = null; if (x) { x.run(); } draw(); }
		else if (a('open')) { toggle(+a('open')); }
		else if (a('askdo')) { answerAsk(+a('askid'), a('askdo'), a('asktr')); }
		else if (a('proj')) { window.Bridge.loadApp('projects', { project_id: a('proj') }); }
		else if (!it) { return; }
		else if (a('setdesign')) { setDesign(it, a('setdesign')); }
		else if (a('moveday')) { moveTo(it, a('moveday')); }
		else if (a('hans') && sid) { onHome(it, sid, a('hans')); }
		else if (a('sact')) { onSign(it, sid, a('sact')); }
		else if (a('act')) { onAct(it, a('act'), sid); }
	}
	function toggle(id) {
		var it = byId(id);
		M.open[id] = !M.open[id];
		if (M.open[id] && it && it.incomplete && it.kind === 'trailer') { offerProof(it); } else { draw(); }
	}
	function onHome(it, sid, a) { if (a === 'yes' || a === 'no') { answer(it, sid, a); } else { M.noAsk = a === 'ask-no' ? sid : 0; draw(); } }
	function onAct(it, a, sid) {
		var role = it.next && it.next.role ? it.next.role : 'start';
		var run = {
			photo: function () { takeFor(it, role); },
			upload: function () { upload(it, it.placing ? 'sign' : role, 0); },   // the photos of a drop being placed are its signs
			pickup: function () { pickup(it); },
			more: function () { takeFor(it, 'sign'); },
			place: function () { takeFor(it, 'sign'); },
			here: function () { addSignHere(it); },
			donepick: function () { M.pick = 0; draw(); },
			undo: function () { if (it.can && it.can.undo) { undo(it); } },
			remove: function () { removeTest(it); },
			drop: function () { dropIt(it); },
			move: function () { M.moving = M.moving === it.id ? 0 : it.id; draw(); },
			cancel: function () { callOff(it); },
			leave: function () { leaveOff(it); },
			again: function () { again(it); },
			design: function () { M.designing = M.designing === it.id ? 0 : it.id; draw(); }
		};
		run['seen-ok'] = function () { seen(it, 'confirm', 0); };
		run['seen-not'] = function () { seen(it, 'not', sid); };
		if (run[a]) { run[a](); }
	}
	function onSign(it, sid, a) {
		var s = (it.signs || []).filter(function (x) { return x.id === sid; })[0];
		if (!s) { return; }
		if (a === 'photo') { takeFor(it, 'sign_photo', sid); }
		else if (a === 'upload') { upload(it, 'sign_photo', sid); }
		else if (a === 'got') { got(it, s); }
		else if (a === 'sure') { signAct(it, s, 'got', Object.assign({}, M.ask && M.ask.body, { sure: 1 })); }
		else if (a === 'nosure') { M.ask = null; draw(); }
		else { signAct(it, s, a); }   // missing, home, world, undo
	}
	function onChange(e) { if (e.target && e.target.getAttribute && e.target.getAttribute('data-city')) { M.cfg.city = e.target.value; } }

	/* ------------------------------------------------------------ opened from another app */
	/* {log: 'ask', see: id}: the questions from the person's photos, that one first in view */
	function launchAsk(id) {
		refresh().then(function (read) {
			if (!read) { say('Your questions could not be read just now.', [], 6000); return; }
			if (id && !show('[data-seeask="' + id + '"]')) { say('That question has gone, or your answer to it is still being saved.', [], 6000); }
		});
	}
	/* {log: 'trailer' | 'signs'}: the log is made and its two buttons wait here, because a camera opens only from a tap */
	function launchLog(kind) {
		M.busy = true;
		draw();
		api('mkt/log', logBody(kind, '')).then(function (r) {
			M.busy = false;
			if (r && r.item) { put(r.item); offerProof(r.item, kind === 'trailer' ? r.item.title + ' logged: take the photo where it stands.' : 'Yard signs logged: one photo at each sign.'); }
		}, failed);
	}
	/* {mkt: id, do}: one log, open, with the step that was pressed waiting for its tap */
	function launchOne(id, what) {
		api('mkt/' + id).then(function (r) {
			var it = r && r.item;
			if (!it) { return; }
			put(it);
			M.open[id] = true;
			var now = function () { return byId(id) || it; }, can = it.can || {}, out = it.status !== 'back' && it.status !== 'called_off', cam = cameraOk();
			var two = function (words, take, up) { return (cam ? [{ label: words[0], primary: true, run: take }] : []).concat({ label: words[1], primary: !cam, run: up }); };
			if (it.status === 'planned') { launchBooked(it, what, two); return; }
			if (what === 'pickup' && it.kind === 'signs' && out && (!it.incomplete || it.placing)) { pickup(it); return; }
			if (what === 'pickup' && it.kind === 'trailer' && out && !it.incomplete && can.pickup) {   // still out, proven and theirs to pick up
				if (pv()) { say(it.title + ': pick it up here.', [{ label: 'Pick up', primary: true, run: function () { pickup(now()); } }]); return; }
				say(it.title + ': take the photo where you leave it.', two(['Take the photo', 'Upload the photo'], function () { takeFor(now(), 'end'); }, function () { upload(now(), 'end', 0); }));
				return;
			}
			if (what === 'place' && it.placing && can.act) {
				say(it.line + (it.left_off ? '. Place the rest or leave them off.' : '. A photo at each pin.'), placeButtons(it).concat(can.leave ? { label: 'Leave them off', run: function () { leaveOff(now()); } } : []));
				return;
			}
			if (it.incomplete) { offerProof(it); return; }
			draw();
			show('[data-mkt="' + id + '"]');
		}, function (e) { failed(e, 'That log could not be opened.'); });
	}
	function launchBooked(it, what, two) {
		var signs = it.kind === 'signs', now = function () { return byId(it.id) || it; };
		if (what !== 'drop' || !it.can || !it.can.drop) {
			say((signs ? 'Yard signs are' : it.title + ' is') + ' booked for ' + it.placed + '.' + (it.can && it.can.drop ? '' : (signs ? ' To start sooner, move it to today.' : ' To drop it off sooner, move it to today.')), [], 8000);
			return;
		}
		var n = (it.count && it.count.planned) || 0;
		say(signs ? 'Place ' + count(n, 'sign', 'signs') + ': a photo at each pin.' : 'Drop off ' + it.title + (it.where ? ' at ' + it.where : '') + ': take the photo where it stands.',
			two(signs ? ['Start: take the photos', 'Start: upload the photos'] : ['Take the photo', 'Upload the photo'], function () { dropIt(now()); }, function () { dropIt(now(), true); }));
	}
	function show(sel) {
		var el = slot ? slot.querySelector(sel) : null;
		if (el && el.scrollIntoView) { el.scrollIntoView({ block: 'start' }); }
		return !!el;
	}

	/* ------------------------------------------------------------ what app.js calls */
	window.ZRP_Marketing = {
		mount: function (el, x) {
			var c = x && x.mk ? x.mk() : null;
			X = x;
			if (el && !el.getAttribute('data-zrp-mkt')) { el.setAttribute('data-zrp-mkt', '1'); el.addEventListener('click', onClick); el.addEventListener('change', onChange); }
			slot = el;
			if (!c) { if (el) { el.innerHTML = ''; } return; }
			if (!M.cfg) { M.cfg = c; M.list = c.list || null; trailersNow(); }
			draw();
		},
		launch: function (o) {
			if (!M.cfg || !o) { return; }
			if (o.log === 'ask') { launchAsk(parseInt(o.see, 10) || 0); }
			else if (o.log === 'trailer' || o.log === 'signs') { launchLog(o.log); }
			else if (parseInt(o.mkt, 10) > 0) { launchOne(parseInt(o.mkt, 10), o['do']); }
		},
		refresh: refresh,
		far: far,
		_state: function () { return M; }
	};
})();
