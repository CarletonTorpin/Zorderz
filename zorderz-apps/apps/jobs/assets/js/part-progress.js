/**
 * Zorderz Jobs - the progress bar of an opened Project. ZJOB_Part_Progress on the server decides the steps, their order and
 * their days; this only draws them. A step's state is said in words for somebody who does not see its colour.
 *
 * @package Zorderz\Jobs
 */
(function () {
	'use strict';

	function html(d, ctx) {
		var e = ctx.esc;
		if (d.off) { return '<p class="zprj-meta">' + e(d.off) + '</p>'; }
		if (!(d.steps || []).length) { return ''; }
		return '<ol class="zprj-bar-steps" aria-label="' + e(d.title) + '">' + d.steps.map(function (s) {
			return '<li class="zprj-bar-step is-' + e(s.at) + '" data-step="' + e(s.key) + '"' + (s.at === 'now' ? ' aria-current="step"' : '') + '><span class="zprj-bar-dot" aria-hidden="true"></span>' +
				'<span class="zprj-bar-label">' + e(s.label) + '<span class="zprj-sr">: ' + e((d.said || {})[s.at] || '') + '</span></span>' + (s.note ? '<span class="zprj-bar-note">' + e(s.note) + '</span>' : '') + '</li>';
		}).join('') + '</ol>';
	}

	(window.zjobProjectParts = window.zjobProjectParts || []).push({ name: 'progress', place: 'head', html: html });
})();
