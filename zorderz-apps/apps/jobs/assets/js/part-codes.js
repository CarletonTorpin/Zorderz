/**
 * Zorderz Jobs - the codes of an opened Project: a "Show code" button for each gate, lockbox or alarm code this person may
 * open now, by what it belongs to. The server sends which there are (ZJOB_Part_Codes), never a code; the buttons are the
 * platform's own (window.ZDZSealed), and so is the press.
 *
 * @package Zorderz\Jobs
 */
(function () {
	'use strict';

	(window.zjobProjectParts = window.zjobProjectParts || []).push({
		name: 'codes',
		place: 'next',
		html: function (data, ctx) {
			if (ctx.readOnly || !window.ZDZSealed) { return ''; }
			var rows = ((data && data.groups) || []).map(function (g) {
				var buttons = window.ZDZSealed.buttons(g.sealed);
				return buttons ? '<div class="zprj-code-row"><span>' + ctx.esc(g.of || ctx.word('codesHere', 'This project')) + '</span>' + buttons + '</div>' : '';
			}).join('');
			return rows ? '<section class="zprj-sec zprj-codes"><h4>' + ctx.esc(ctx.word('codes', 'Gate and lockbox codes')) + '</h4>' + rows + '</section>' : '';
		}
	});
})();
