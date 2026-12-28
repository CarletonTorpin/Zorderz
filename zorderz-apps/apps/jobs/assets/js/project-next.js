/**
 * Zorderz Jobs - an opened Project's next step, in its `next` holder: the one thing the Project waits for and whose move
 * that is, the visit on the calendar, and the follow-up line of an open quote with its three buttons.
 *
 * The server works it out (ZJOB_Project_Next) and says what a press may open; this file draws it. Every press goes to the
 * app that owns the step: Jobs (on this Project's jobs), Estimates (on its estimate), the Schedule's sheet (its own `data-zdz-schedule` button), or the orders
 * further down the same page. The three follow-up buttons are Estimates' own (ZESTReach), and post to Estimates.
 *
 * window.ZJOBProjectNext = { busy() }: a follow-up is being written or a gate code is being read, so the Project must not
 * be drawn over it now.
 *
 * @package Zorderz\Jobs
 */
(function () {
	'use strict';

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}
	function word(key, plain) {
		var w = (window.zjobProjects && window.zjobProjects.words) || {};
		return typeof w[key] === 'string' && w[key] !== '' ? w[key] : plain;
	}

	var here = null; // the holder drawn last

	function text(s) { return '<span>' + esc(s.label) + '</span>' + (s.hint ? '<em>' + esc(s.hint) + '</em>' : ''); }

	/* One step: a button where a press opens something, else a line that is only said, with Move beside a visit. */
	function step(s, pid, cls) {
		if (!s) { return ''; }
		var sched = ' data-zdz-schedule data-ns="project" data-ref="' + esc(pid) + '"';
		if (s.go) {
			return '<button type="button" class="zprj-step ' + cls + '"' + (s.go === 'book' ? sched : ' data-next-go="' + esc(s.go) + '"') + '>' + text(s) + '</button>';
		}
		return '<div class="zprj-step is-said ' + cls + '">' + text(s) + '</div>' +
			(parseInt(s.appt, 10) > 0 ? '<button type="button" class="zprj-step zprj-step-move"' + sched + ' data-appt="' + parseInt(s.appt, 10) + '"><span>' + esc(word('move', 'Move')) + '</span></button>' : '');
	}

	/* May the three buttons be drawn: Estimates gave this person its tap, and its script is on the page. */
	function reaches(f) {
		return !!(f && f.line && f.line.tap && f.reach && window.ZESTReach && typeof window.ZESTReach.html === 'function');
	}

	function draw(el, pid, next) {
		if (!next || (!next.main && !(next.more || []).length && !next.follow)) {
			el.innerHTML = '';
			el.classList.remove('zprj-sec');
			return;
		}
		var f = next.follow;
		el.classList.add('zprj-sec');
		el.innerHTML = '<h4 tabindex="-1">' + esc(word('nextStep', 'Next step')) + '</h4>' +
			(next.main ? '<div class="zprj-next">' + step(next.main, pid, 'is-main') + '</div>' : (f && f.line ? '' : '<div class="zprj-meta">' + esc(word('noStep', 'Nothing is waiting for you here.')) + '</div>')) +
			(f && f.line ? '<div class="zprj-followbox"><span class="zprj-follow' + (f.line.due ? ' is-due' : '') + '">' + esc(f.line.line) + '</span>' + (reaches(f) ? window.ZESTReach.html(f.reach) : '') + '</div>' : '') +
			((next.more || []).length ? '<div class="zprj-next is-more">' + next.more.map(function (s) { return step(s, pid, 'is-link'); }).join('') + '</div>' : '');
		if (reaches(f)) { wire(el, pid, f); }
	}

	/* The three buttons, posting to Estimates with the nonces it gave for this estimate alone. */
	function wire(el, pid, f) {
		var tap = f.line.tap;
		window.ZESTReach.wire(el.querySelector('.zprj-followbox'), {
			tap: { id: tap.id, expect: tap.expect },
			meta: f.reach,
			name: word('thisQuote', 'this project\'s estimate'),
			post: function (action, data) {
				var ui = window.ZDZ && window.ZDZ.ui;
				if (!ui || typeof ui.ajax !== 'function') { return Promise.reject(new Error(word('reload', 'Reload the app and try again.'))); }
				var body = {};
				Object.keys(data || {}).forEach(function (k) { body[k] = data[k]; });
				body.nonce = action === 'zest_fu_tap' ? tap.nonce : tap.reach_nonce;
				return ui.ajax(action, body, { timeout: 60000 });
			},
			done: function () { if (window.ZJOBProjects) { window.ZJOBProjects.refresh(pid); } }
		});
	}

	/* What a press opens: Jobs on this Project's jobs, Estimates on its estimate, or the orders on this page. */
	function go(el, to, pid, next) {
		if (to === 'orders') {
			var orders = (el.closest('.zprj-detail') || document).querySelector('.zprj-orders');
			if (!orders) { return; }
			if (orders.scrollIntoView) { orders.scrollIntoView(); }
			var first = orders.querySelector('button, select, input, a');
			if (first) { try { first.focus({ preventScroll: true }); } catch (e) { first.focus(); } }
			return;
		}
		if (typeof window.openApp !== 'function') { return; }
		var est = parseInt((next || {}).estimate, 10) || 0;
		if (to === 'jobs') { window.openApp('jobs', { project_id: pid }); }
		if (to === 'estimate') { window.openApp('estimate-creator', est ? { estimate_id: est } : {}); }
	}

	document.addEventListener('zjob_project_drawn', function (e) {
		var d = (e && e.detail) || {};
		var el = d.el && d.el.querySelector('.zprj-slot[data-slot="next"]');
		if (!el) { return; }
		here = el;
		draw(el, String(d.projectId || ''), (d.data || {}).next);
		el.addEventListener('click', function (ev) {
			var b = ev.target.closest('[data-next-go]');
			if (b) { go(el, b.getAttribute('data-next-go'), String(d.projectId || ''), (d.data || {}).next); }
		});
	});

	window.ZJOBProjectNext = {
		busy: function () {
			var p = here && document.contains(here) ? here.querySelector('[data-rc-panel]') : null;
			var code = document.querySelector('.zprj-detail .zdz-sealed-code.is-open, .zprj-detail .zdz-sealed-show[aria-busy="true"]');
			return (!!p && !p.hidden) || !!code;
		}
	};
})();
