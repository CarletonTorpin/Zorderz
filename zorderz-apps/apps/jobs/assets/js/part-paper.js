/**
 * Zorderz Jobs - the day the paperwork names (ZJOB_Part_Paper), on a card and at the head of an opened Project. All its words
 * are the server's; it is a suggestion, so it has no button: a visit is booked with the next step.
 *
 * @package Zorderz\Jobs
 */
(function () {
	'use strict';

	(window.zjobProjectParts = window.zjobProjectParts || []).push({
		name: 'paper',
		place: 'head',
		card: function (data, row, ctx) {
			return data && data.line ? '<span class="zprj-meta zprj-suggested">' + ctx.esc(data.line) + '</span>' : '';
		},
		html: function (data, ctx) {
			if (!data || !data.when) { return ''; }
			return '<div class="zprj-paper' + (data.passed ? ' is-past' : '') + '"><div class="zprj-row"><span>' + ctx.esc(data.title) + '</span><strong>' + ctx.esc(data.when) + '</strong></div>' +
				'<div class="zprj-meta">' + ctx.esc(data.note) + '</div>' +
				((data.crm || []).length ? '<ul class="zprj-paper-crm">' + data.crm.map(function (l) { return '<li>' + ctx.esc(l) + '</li>'; }).join('') + '</ul>' : '') + '</div>';
		}
	});
})();
