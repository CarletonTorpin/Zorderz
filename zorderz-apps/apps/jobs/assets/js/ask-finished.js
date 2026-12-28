/**
 * Zorderz Jobs - "At 12 Sample Street. Service finished?", once, after Done in the camera.
 *
 * The camera says when it closes and why (zcam_live_closed { reason, capture_uids }) and, one by one as they save, each photo
 * (zcam_photo_saved, whose detail carries media_id and _capture_uid). Photos often save after Done, so this waits a little
 * for that session's photos, then asks the server once with their ids. The server answers a line or nothing
 * (ZJOB_Ask_Finished); everything is decided there.
 *
 * The line is the platform's own message with one button, over whatever page the person is on, gone by itself; or, when the
 * very Project is open, it stands in that Project's `ask` holder until it is answered. Finished marks it, and the answer
 * offers Undo. Leaving it changes nothing. Only Done counts: not Back, the close button or a camera that stopped. Nothing is
 * shown once the page has gone away, or when the person has opened a Project since: they have moved on.
 *
 * Without the platform's kit nothing is shown.
 *
 * @package Zorderz\Jobs
 */
(function (w, d) {
	'use strict';
	if (w.zjobAskFinishedOn) { return; }
	w.zjobAskFinishedOn = true;

	var SETTLE_MS = 8000;    // after Done, wait this long for the rest of the session's photos
	var GIVE_UP_MS = 90000;  // and this long for the first one; then nothing
	var SHOW_MS = 20000;     // the message stays this long
	var ARM_MS = 800;        // its button takes no press this soon: a tap meant for what was there lands on nothing

	var saved = {};          // capture id -> media id
	var order = [];
	var wait = null;         // { uids, t0, timer, open }
	var hub = null;          // { el, id }: the Project drawn last

	function cfg() { return w.zjobAskFinished || {}; }
	function word(key, plain) {
		var x = cfg().words || {};
		return typeof x[key] === 'string' && x[key] !== '' ? x[key] : plain;
	}
	function kit() {
		var ui = w.ZDZ && w.ZDZ.ui;
		return ui && typeof ui.toast === 'function' && typeof ui.ajax === 'function' ? ui : null;
	}
	function cameraOpen() {
		var v = d.getElementById('zcam-live');
		return !!(v && v.classList.contains('zcam-live-open'));
	}
	/* The Project on the screen now, or ''. */
	function openProject() {
		return hub && !hub.el.hidden && d.contains(hub.el) && hub.el.getClientRects().length > 0 ? hub.id : '';
	}

	d.addEventListener('zjob_project_drawn', function (e) {
		var x = (e && e.detail) || {};
		if (x.el) { hub = { el: x.el, id: String(x.projectId || '') }; }
	});

	d.addEventListener('zcam_photo_saved', function (e) {
		var x = e && e.detail;
		if (!x || typeof x !== 'object') { return; }
		var id = parseInt(x.media_id, 10);
		var uid = typeof x._capture_uid === 'string' ? x._capture_uid : '';
		if (!uid || !(id > 0) || saved[uid]) { return; }
		saved[uid] = id;
		order.push(uid);
		if (order.length > 300) { delete saved[order.shift()]; }
		if (wait) { check(); }
	});

	d.addEventListener('zcam_live_closed', function (e) {
		var x = e && e.detail;
		if (!x || x.reason !== 'done') { return; }
		var uids = Array.isArray(x.capture_uids) ? x.capture_uids.filter(function (u) { return typeof u === 'string' && u !== ''; }).slice(-60) : [];
		if (!uids.length) { return; }
		stop();
		wait = { uids: uids, t0: Date.now(), timer: null, open: openProject() };
		check();
	});

	function stop() {
		if (wait && wait.timer) { clearTimeout(wait.timer); }
		wait = null;
	}
	/* Gone from the page, back in the camera, or in another Project since: no question. */
	function gone(was) { return d.visibilityState !== 'visible' || cameraOpen() || (openProject() !== '' && openProject() !== was); }

	function check() {
		if (!wait) { return; }
		if (gone(wait.open)) { stop(); return; }
		var ids = [];
		wait.uids.forEach(function (u) { if (saved[u]) { ids.push(saved[u]); } });
		var age = Date.now() - wait.t0;
		if (ids.length && (ids.length === wait.uids.length || age >= SETTLE_MS)) {
			var open = wait.open;
			stop();
			ask(ids, open);
			return;
		}
		if (age >= GIVE_UP_MS) { stop(); return; }
		if (wait.timer) { clearTimeout(wait.timer); }
		wait.timer = setTimeout(check, 1000);
	}

	function post(action, data) {
		var body = { nonce: cfg().nonce };
		Object.keys(data).forEach(function (k) { body[k] = data[k]; });
		return kit().ajax(action, body);
	}

	function ask(ids, open) {
		if (!kit()) { return; }
		post('zjob_ask_finished', { media_ids: ids.join(',') }).then(function (r) {
			var line = r && r.line;
			if (!line || !line.text || !(parseInt(line.job_id, 10) > 0) || gone(open)) { return; }
			var slot = line.project_id && openProject() === line.project_id ? hub.el.querySelector('.zprj-slot[data-slot="ask"]') : null;
			if (slot) { inProject(slot, line); } else { message(line); }
		}).catch(function () { /* no answer: no question */ });
	}

	/* The platform's own message; its button is deaf for a moment. */
	function say(text, action, on, ms) {
		var t = kit().toast(text, { action: action, onAction: on, duration: ms });
		if (t && t.el && t.el.style) {
			t.el.style.pointerEvents = 'none';
			setTimeout(function () { t.el.style.pointerEvents = ''; }, ARM_MS);
		}
		return t;
	}
	function message(line) { say(line.text, word('finished', 'Finished'), function () { finish(line); }, SHOW_MS); }

	function inProject(slot, line) {
		var old = slot.querySelector('.zprj-askbox');
		if (old) { old.parentNode.removeChild(old); }
		var box = d.createElement('div');
		box.className = 'zprj-sec zprj-askbox';
		box.setAttribute('role', 'status');
		var p = d.createElement('p');
		p.textContent = line.text;
		var b = d.createElement('button');
		b.type = 'button';
		b.className = 'zprj-btn zprj-btn-primary';
		b.textContent = word('finished', 'Finished');
		b.addEventListener('click', function () {
			b.disabled = true;
			finish(line, function () { if (box.parentNode) { box.parentNode.removeChild(box); } }, function () { b.disabled = false; });
		});
		box.appendChild(p);
		box.appendChild(b);
		slot.appendChild(box);
	}

	/* Whoever shows the job reads it again. */
	function changed(line) {
		if (w.ZJOBProjects && line.project_id) { w.ZJOBProjects.refresh(line.project_id); }
		try { d.dispatchEvent(new CustomEvent('zjob_job_photos', { detail: { job_id: line.job_id } })); } catch (e) { /* an old browser: the next refresh shows it */ }
	}

	function finish(line, done, failed) {
		post('zjob_ask_finished_yes', { job_id: line.job_id }).then(function (r) {
			if (done) { done(); }
			changed(line);
			say(r.message, r.undo ? word('undo', 'Undo') : '', function () {
				post('zjob_ask_finished_undo', { job_id: line.job_id }).then(function (u) {
					changed(line);
					kit().toast(u.message || word('undone', 'Undone. The job is as it was.'));
				}).catch(function (err) { kit().toastError(err); });
			}, 8000);
		}).catch(function (err) {
			if (failed) { failed(); }
			kit().toastError(err);
		});
	}
})(window, document);
