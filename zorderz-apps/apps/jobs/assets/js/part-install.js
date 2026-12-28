/**
 * Zorderz Jobs - an opened Project: "Mark installed" with a day, and Undo (ZJOB_Part_Install on the server decides who may,
 * and asks again). The press carries what this screen showed; a Project that changed since is not written over.
 *
 * @package Zorderz\Jobs
 */
(function () {
	'use strict';

	function html(d, ctx) {
		var e = ctx.esc, w = d.words || {};
		return '<div class="zprj-mark" data-token="' + e(d.token || '') + '">' +
			(d.said ? '<span class="zprj-meta">' + e(d.said) + '</span> ' : '') +
			(d.can_undo ? '<button type="button" class="zprj-btn zprj-btn-ghost" data-mark="undo">' + e(w.undo) + '</button>' : '') +
			(d.can_mark ? '<button type="button" class="zprj-btn" data-mark="open" aria-expanded="false">' + e(w.mark) + '</button>' +
				'<div class="zprj-actions zprj-mark-form" hidden><label>' + e(w.day) + ' <input type="date" class="zprj-in" min="2000-01-01" max="' + e(d.today) + '" value="' + e(d.today) + '"></label>' +
				'<button type="button" class="zprj-btn zprj-btn-primary" data-mark="save">' + e(w.save) + '</button>' +
				'<button type="button" class="zprj-btn zprj-btn-ghost" data-mark="cancel">' + e(w.cancel) + '</button></div>' : '') +
			'<p class="zprj-msg" role="status" aria-live="polite"></p></div>';
	}

	function mount(el, d, ctx) {
		var box = el.querySelector('.zprj-mark'), form = el.querySelector('.zprj-mark-form'), open = el.querySelector('[data-mark="open"]');
		var msg = el.querySelector('.zprj-msg'), day = el.querySelector('input'), w = d.words || {}, sending = false;
		var show = function (on) { form.hidden = !on; open.hidden = on; open.setAttribute('aria-expanded', on ? 'true' : 'false'); msg.textContent = ''; if (on) { box.setAttribute('data-busy', '1'); day.focus(); } else { box.removeAttribute('data-busy'); open.focus(); } };
		var send = function (on) {
			if (sending) { return; } // a second press does nothing twice
			sending = true;
			box.setAttribute('data-busy', '1');
			msg.textContent = w.saving + '\u2026';
			ctx.post('zjob_project_mark_installed', { project_id: ctx.id, on: on, expect: box.getAttribute('data-token') || '' }).then(function (res) {
				sending = false;
				if (!res || !res.success) {
					msg.textContent = (res && res.data && res.data.message) || '';
					if (!form || form.hidden) { box.removeAttribute('data-busy'); }
					return;
				}
				box.removeAttribute('data-busy');
				msg.textContent = '';
				ctx.refresh();
			});
		};
		el.addEventListener('click', function (e) {
			var b = e.target.closest('[data-mark]');
			if (!b) { return; }
			e.preventDefault();
			e.stopPropagation();
			var what = b.getAttribute('data-mark');
			if (what === 'open' || what === 'cancel') { show(what === 'open'); return; }
			if (what === 'undo') { send('undo'); return; }
			if (!/^\d{4}-\d{2}-\d{2}$/.test(day.value) || day.value > d.today) { msg.textContent = w.badDay; day.focus(); return; }
			send(day.value);
		});
	}

	(window.zjobProjectParts = window.zjobProjectParts || []).push({ name: 'install', place: 'next', html: html, mount: mount });
})();
