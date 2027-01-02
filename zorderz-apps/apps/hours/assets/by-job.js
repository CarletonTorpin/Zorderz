/*
 * Hours, for whoever works alone (ZHR_By_Job): one question when the first job is started, whether Start and Finish may keep the
 * hours, asked once, with a switch in Hours; and one when a clock was never stopped: when did you finish? That one comes after the
 * next Start, and from the line on home (event zhr_finish). Its two buttons say whether the job is done (event zjob_over, for Jobs).
 * zhrByJob: the words, and where the answers go.
 */
(function () {
	'use strict';
	var C = window.zhrByJob, d = document, asked = false, open = false;
	if (!C) { return; }
	function kit() { return window.ZDZ && window.ZDZ.ui; }
	function el(tag, cls, text) { var n = d.createElement(tag); if (cls) { n.className = cls; } if (text) { n.textContent = text; } return n; }
	function toast(words) { if (words && window.showToast) { window.showToast(words, 3500); } }

	function ask(job) {
		var K = kit();
		if (asked || !K || !job) { return; }
		asked = true;
		var body = el('div');
		[C.says, C.why].forEach(function (t) { body.appendChild(el('p', 'zdz-day-sub', t)); });
		function say(on) { return K.rest(C.path, { method: 'POST', body: { on: on, job: job } }).then(function () { C.ask = ''; C.on = on ? '1' : ''; if (on) { toast(C.done); } }); }
		K.sheet({ title: C.title, body: body, actions: [
			{ label: C.no, kind: 'secondary', onClick: function () { return say(false); } },
			{ label: C.yes, kind: 'primary', onClick: function () { return say(true); } }
		] });
	}

	/** A clock that still runs from before: nothing is filled in for them. home: the line there was pressed. */
	function finish(home) {
		var K = kit();
		if (!K || open) { return; }
		open = true;
		K.rest(C.path + '/open').then(function (r) {
			open = false;
			if (!r || !r.open) { if (home) { again(); } return; }   // answered on another device
			var body = el('div', 'zdz-set'), l = el('label', 'zdz-set-field'), at = el('input', 'zdz-set-input');
			at.type = 'time';
			at.name = 'finished';
			body.appendChild(el('p', 'zdz-day-sub', r.open.says));
			l.appendChild(el('span', 'zdz-set-label', C.at));
			l.appendChild(at);
			body.appendChild(l);
			body.appendChild(el('p', 'zdz-day-sub', C.set));
			var job = parseInt(r.open.job, 10) || 0;
			function save(done) {
				if (!at.value) { at.focus(); throw new Error(C.first); }
				return K.rest(C.path + '/finish', { method: 'POST', body: { id: r.open.id, time: at.value } }).then(function (x) {
					toast(x.says);
					again();
					if (job) { setTimeout(function () { d.dispatchEvent(new CustomEvent('zjob_over', { detail: { job: job, done: done, home: home } })); }, 280); }   // that sheet is gone by then
				});
			}
			K.sheet({ title: C.when, body: body, actions: [
				job ? { label: C.goes, kind: 'secondary', onClick: function () { return save(false); } } : { label: C.later, kind: 'secondary' },
				{ label: job ? C.over : C.save, kind: 'primary', onClick: function () { return save(true); } }
			] });
		}, function () { open = false; });
	}
	function again() { if (window.ZDZHome && window.ZDZHome.load) { window.ZDZHome.load(true); } }

	d.addEventListener('zjob_started', function (e) { var j = parseInt(((e && e.detail) || {}).job, 10) || 0; setTimeout(function () { if (C.ask) { ask(j); } else if (C.on) { finish(false); } }, 350); });
	d.addEventListener('zhr_finish', function () { finish(true); });
})();
