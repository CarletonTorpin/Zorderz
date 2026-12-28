/**
 * Zorderz Jobs - an opened Project: close out and reopen, and the history of what people marked (ZJOB_Part_Closeout on the
 * server decides who may, and asks again). Somebody who may not sees only that it was closed out, and why.
 *
 * @package Zorderz\Jobs
 */
(function () {
	'use strict';

	function html(d, ctx) {
		var e = ctx.esc, w = d.words || {};
		return '<div class="zprj-close" data-token="' + e(d.token || '') + '">' +
			(d.said ? '<span class="zprj-meta">' + e(d.said) + '</span> ' : '') +
			(d.can_reopen ? '<button type="button" class="zprj-btn zprj-btn-ghost" data-close="reopen">' + e(w.reopen) + '</button>' : '') +
			(d.can_close ? '<button type="button" class="zprj-btn zprj-btn-ghost" data-close="open" aria-expanded="false">' + e(w.close) + '</button>' +
				'<div class="zprj-close-form" role="group" aria-label="' + e(w.close) + '" hidden><p class="zprj-meta">' + e(d.now) + '</p><fieldset><legend>' + e(w.why) + '</legend>' +
				(d.reasons || []).map(function (r) {
					return '<label class="zprj-pick"><input type="radio" name="zprj-close-' + e(ctx.id) + '" value="' + e(r.key) + '"' + (r.day ? ' data-day="1"' : '') + (r.on ? ' checked="checked"' : '') + '> ' + e(r.label) + '</label>';
				}).join('') + '</fieldset>' +
				'<label class="zprj-close-day">' + e(w.day) + ' <input type="date" class="zprj-in" min="2000-01-01" max="' + e(d.today) + '" value="' + e(d.day || '') + '"></label>' +
				'<div class="zprj-actions"><button type="button" class="zprj-btn zprj-btn-primary" data-close="save">' + e(w.save) + '</button>' +
				'<button type="button" class="zprj-btn zprj-btn-ghost" data-close="cancel">' + e(w.cancel) + '</button></div></div>' : '') +
			((d.history || []).length ? '<details class="zprj-close-log"><summary>' + e(w.history) + ' (' + d.history.length + ')</summary><ul>' + d.history.map(function (h) { return '<li>' + e(h) + '</li>'; }).join('') + '</ul></details>' : '') +
			'<p class="zprj-msg" role="status" aria-live="polite"></p></div>';
	}

	function mount(el, d, ctx) {
		var box = el.querySelector('.zprj-close'), form = el.querySelector('.zprj-close-form'), open = el.querySelector('[data-close="open"]');
		var msg = el.querySelector('.zprj-msg'), line = el.querySelector('.zprj-close-day'), day = line && line.querySelector('input'), w = d.words || {}, sending = false;
		var picked = function () { return Array.prototype.filter.call(el.querySelectorAll('input[type="radio"]'), on)[0]; };
		var on = function (r) { return !!r.checked; };
		var sync = function () { var r = picked(); line.hidden = !(r && r.getAttribute('data-day')); };
		var show = function (is) { form.hidden = !is; open.hidden = is; open.setAttribute('aria-expanded', is ? 'true' : 'false'); msg.textContent = ''; if (is) { box.setAttribute('data-busy', '1'); } else { box.removeAttribute('data-busy'); open.focus(); } };
		var send = function (data) {
			if (sending) { return; } // a second press does nothing twice
			sending = true;
			box.setAttribute('data-busy', '1');
			msg.textContent = w.saving + '\u2026';
			data.project_id = ctx.id;
			data.expect = box.getAttribute('data-token') || '';
			ctx.post('zjob_project_close_out', data).then(function (res) {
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
		if (line) { sync(); }
		el.addEventListener('change', function () { if (line) { sync(); } });
		el.addEventListener('click', function (e) {
			var b = e.target.closest('[data-close]');
			if (!b) { return; }
			e.preventDefault();
			e.stopPropagation();
			var what = b.getAttribute('data-close');
			if (what === 'open' || what === 'cancel') { show(what === 'open'); return; }
			if (what === 'reopen') { send({ reason: 'reopen' }); return; }
			var r = picked();
			if (!r) { msg.textContent = w.pick; return; }
			if (!line.hidden && (!/^\d{4}-\d{2}-\d{2}$/.test(day.value) || day.value > d.today)) { msg.textContent = w.badDay; day.focus(); return; }
			send(line.hidden ? { reason: r.value } : { reason: r.value, day: day.value });
		});
	}

	(window.zjobProjectParts = window.zjobProjectParts || []).push({ name: 'closeout', place: 'next', html: html, mount: mount });
})();
