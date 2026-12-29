/**
 * Zorderz Jobs - the homeowner of an opened Project (ZJOB_Part_Homes): their other estimates and repairs at this house as
 * tabs, their other properties, every invoice of theirs for whoever the server sends them to, and for an administrator the
 * button that takes one out of the home or puts it back. The server decides all of it again.
 *
 * @package Zorderz\Jobs
 */
(function () {
	'use strict';

	function tabs(d, ctx) {
		var w = ctx.word, esc = ctx.esc;
		if (!(d.tabs || []).length) { return ''; }
		var follow = {}; // where a quote stands with its customer, as Estimates says it
		(((ctx.d || {}).home || {}).parts || []).forEach(function (p) { if (p.follow && p.follow.line) { follow[p.id] = p.follow; } });
		return '<h4>' + esc(w('homeTitle', 'This customer here: %d').replace('%d', d.tabs.length + (d.more || 0))) + '</h4>' +
			'<div class="zprj-home-tabs">' + d.tabs.map(function (t) {
				return '<button type="button" class="zprj-home-tab' + (t.on ? ' is-on' : '') + '"' + (t.on ? ' aria-current="true"' : ' data-home-open="' + esc(t.id) + '"') + '><strong>' + esc(t.name) + '</strong>' +
					(t.sub ? '<span class="zprj-meta">' + esc(t.sub) + '</span>' : '') +
					(follow[t.id] ? '<span class="zprj-follow' + (follow[t.id].due ? ' is-due' : '') + '">' + esc(follow[t.id].line) + '</span>' : '') + '</button>';
			}).join('') + '</div>' +
			(d.more > 0 ? '<div class="zprj-meta">' + esc(w('homeMore', '%d older ones are not shown here. The search finds them by name.').replace('%d', d.more)) + '</div>' : '');
	}

	function places(d, ctx) {
		if (!(d.places || []).length) { return ''; }
		return '<div class="zprj-home-places"><span class="zprj-meta">' + ctx.esc(ctx.word('homePlaces', 'Other properties')) + '</span>' + d.places.map(function (p) {
			return '<button type="button" class="zprj-btn zprj-btn-ghost" data-home-open="' + ctx.esc(p.id) + '">' + ctx.esc(p.address) + '</button>';
		}).join('') + '</div>';
	}

	function admin(d, ctx) {
		var w = ctx.word, esc = ctx.esc;
		if (!d.can_split || ctx.readOnly || (!d.split && !(d.tabs || []).length)) { return ''; }
		return '<div class="zprj-home-admin">' + (d.split
			? '<span class="zprj-meta">' + esc(w('homeApart', 'Shown by itself.')) + '</span><button type="button" class="zprj-btn zprj-btn-ghost" data-home-apart="0">' + esc(w('homeBack', 'Put it back with this customer')) + '</button>'
			: '<button type="button" class="zprj-btn zprj-btn-ghost" data-home-apart="1">' + esc(w('homeSplit', 'Show this one by itself')) + '</button><span class="zprj-meta">' + esc(w('homeWhy', 'It is with the others because it is the same customer at the same street.')) + '</span>') +
			'</div><div class="zprj-msg" role="status" aria-live="polite" data-home-msg></div>';
	}

	function bills(d, ctx) {
		var w = ctx.word, esc = ctx.esc;
		if (!Array.isArray(d.invoices) || !d.invoices.length) { return ''; }
		var th = function (k, plain, num) { return '<th' + (num ? ' class="is-num"' : '') + '>' + esc(w(k, plain)) + '</th>'; };
		return '<details class="zprj-home-bills"><summary>' + esc(w('homeBills', 'Every invoice of this customer')) + ' (' + d.invoices.length + ')</summary>' +
			'<p class="zprj-meta">' + esc(d.inv_note || '') + '</p><div class="zprj-home-scroll"><table><thead><tr>' + th('homeInvoice', 'Invoice') + th('homeDay', 'Date') + th('homeTotal', 'Total', 1) + th('homeDue', 'Due', 1) + th('homeStatus', 'Status') + '</tr></thead><tbody>' +
			d.invoices.map(function (i) {
				return '<tr><td>#' + esc(i.number) + '</td><td>' + esc(i.day) + '</td><td class="is-num">' + esc(i.amount) + '</td><td class="is-num">' + esc(i.due) + '</td><td>' + esc(i.status) + '</td></tr>';
			}).join('') + '</tbody></table></div></details>';
	}

	(window.zjobProjectParts = window.zjobProjectParts || []).push({
		name: 'homes',
		place: 'head',
		instead: 'home',
		html: function (d, ctx) {
			var html = d ? tabs(d, ctx) + places(d, ctx) + admin(d, ctx) + bills(d, ctx) : '';
			return html ? '<section class="zprj-sec zprj-home">' + html + '</section>' : '';
		},
		mount: function (el, d, ctx) {
			var on = el.querySelector('.zprj-home-tab.is-on');
			if (on && on.parentNode.scrollWidth > on.parentNode.clientWidth) { on.parentNode.scrollLeft = Math.max(0, on.offsetLeft - on.parentNode.offsetLeft - 16); }
			el.addEventListener('click', function (e) {
				var go = e.target.closest('[data-home-open]');
				if (go) { e.stopPropagation(); ctx.open(go.getAttribute('data-home-open')); return; }
				var b = e.target.closest('[data-home-apart]');
				if (!b) { return; }
				e.stopPropagation();
				if (b.disabled) { return; }
				b.disabled = true;
				ctx.post('zjob_home_split', { project_id: ctx.id, apart: b.getAttribute('data-home-apart') }).then(function (res) {
					if (res && res.success) { ctx.refresh(); if (ctx.reload) { ctx.reload(); } return; } // the list may show other cards now
					b.disabled = false;
					var msg = el.querySelector('[data-home-msg]');
					if (msg) { msg.textContent = (res && res.data && res.data.message) || ctx.word('homeFailed', 'That did not work. Try again.'); }
				});
			});
		}
	});
})();
