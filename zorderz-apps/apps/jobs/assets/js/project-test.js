/**
 * Zorderz Jobs - an opened Project that is a test for an account in Privacy View, in its `ask` holder: the line that says so,
 * and for an administrator the control that marks an ordinary Project as one, or takes that mark off.
 *
 * The server decides all of it (ZJOB_Project_PV_Test::view(): { line, can_mark, marked, accounts }) and checks the press
 * again; this file draws it. Marking asks once more first, and says what the account may then do.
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
	function cfg() { return window.zjobProjects || {}; }
	function word(key, plain) {
		var w = cfg().words || {};
		return typeof w[key] === 'string' && w[key] !== '' ? w[key] : plain;
	}
	function btn(act, label, cls) { return '<button type="button" class="zprj-btn ' + cls + '" data-test-act="' + act + '">' + esc(label) + '</button>'; }

	function html(t, asking) {
		var many = t.accounts || [];
		var out = t.line ? '<p class="zprj-meta">' + esc(t.line) + '</p>' : '';
		if (!t.can_mark) { return out; }
		if (!asking) {
			return out + '<div class="zprj-actions">' + (t.marked > 0
				? btn('ask', word('testOff', 'No longer a test'), 'zprj-btn-ghost')
				: (many.length ? btn('ask', word('testOn', 'Mark as a test'), 'zprj-btn-ghost') : '')) + '</div>';
		}
		if (t.marked > 0) {
			return out + '<p>' + esc(word('testOffAsk', 'Take the mark off? The account can then no longer write here, and sees its photos as gray squares again.')) + '</p>' +
				'<div class="zprj-actions">' + btn('off', word('testOff', 'No longer a test'), 'zprj-btn-primary') + btn('no', word('cancel', 'Cancel'), 'zprj-btn-ghost') + '</div>';
		}
		return out + '<p>' + esc(word('testOnAsk', 'Everybody goes on seeing this project. The Privacy View account can open it, write notes, book a visit, make a receipt and see its photos as they are. Mark only a project with nothing real on it.')) + '</p>' +
			(many.length > 1 ? '<label class="zprj-meta">' + esc(word('testFor', 'For')) + ' <select data-test-for>' + many.map(function (a) {
				return '<option value="' + parseInt(a.id, 10) + '">' + esc(a.name) + '</option>';
			}).join('') + '</select></label>' : '') +
			'<div class="zprj-actions">' + btn('on', word('testOn', 'Mark as a test'), 'zprj-btn-primary') + btn('no', word('cancel', 'Cancel'), 'zprj-btn-ghost') + '</div>';
	}

	function send(box, pid, t, account) {
		var ui = window.ZDZ && window.ZDZ.ui;
		var fail = function (err) {
			box.innerHTML = html(t, true) + '<p class="zprj-meta" role="alert">' + esc((err && err.message) || word('reload', 'Reload the app and try again.')) + '</p>';
		};
		if (!ui || typeof ui.ajax !== 'function') { fail(null); return; }
		box.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
		ui.ajax('zjob_project_test_mark', { nonce: cfg().nonce, project_id: pid, account: account }).then(function (d) {
			draw(box, (d && d.test) || null);
			var b = box.querySelector('[data-test-act]');
			if (b) { b.focus(); }
			if (window.ZJOBProjects) { window.ZJOBProjects.refresh(pid); }
		}).catch(fail);
	}

	function draw(box, t) {
		box.said = t;
		box.innerHTML = t && (t.line || t.can_mark) ? html(t, false) : '';
	}

	function press(box, pid, b) {
		var t = box.said;
		var act = b.getAttribute('data-test-act');
		if (act === 'ask' || act === 'no') {
			box.innerHTML = html(t, act === 'ask');
			var next = box.querySelector('[data-test-act]');
			if (next) { next.focus(); }
			return;
		}
		var sel = box.querySelector('[data-test-for]');
		send(box, pid, t, act === 'off' ? 0 : parseInt(sel ? sel.value : t.accounts[0].id, 10));
	}

	document.addEventListener('zjob_project_drawn', function (e) {
		var d = (e && e.detail) || {};
		var slot = d.el && d.el.querySelector('.zprj-slot[data-slot="ask"]');
		var t = (d.data || {}).test;
		if (!slot || !t) { return; }
		var box = document.createElement('div');
		box.className = 'zprj-sec zprj-testbox';
		box.addEventListener('click', function (ev) {
			var b = ev.target.closest('[data-test-act]');
			if (b) { press(box, String(d.projectId || ''), b); }
		});
		slot.appendChild(box);
		draw(box, t);
	});
})();
