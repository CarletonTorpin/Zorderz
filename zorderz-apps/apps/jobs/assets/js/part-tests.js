/**
 * Zorderz Jobs - an opened Project that is a test, or could be one, for an administrator of a business that keeps tests out
 * of its lists: what is so now, and a button for each thing that can be said (ZJOB_Part_Tests decides, and checks again).
 *
 * @package Zorderz\Jobs
 */
(function () {
	'use strict';

	function html(d, ctx) {
		var b = function (say, label) { return '<button type="button" class="zprj-btn zprj-btn-ghost" data-say-test="' + say + '">' + ctx.esc(label) + '</button>'; };
		return '<section class="zprj-sec zprj-tests">' + (d.line ? '<p class="zprj-meta">' + ctx.esc(d.line) + '</p>' : '') +
			'<div class="zprj-actions">' + (d.say === 'real' ? b('real', ctx.word('testsReal', 'Not a test')) : b('test', ctx.word('testsOn', 'This is a test'))) +
			(d.auto ? b('auto', ctx.word('testsAuto', 'Go by the name again')) : '') + '</div><p class="zprj-meta" role="alert"></p></section>';
	}

	(window.zjobProjectParts = window.zjobProjectParts || []).push({
		name: 'tests',
		place: 'photos',
		html: function (data, ctx) { return ctx.readOnly || !data ? '' : html(data, ctx); },
		mount: function (el, data, ctx) {
			el.addEventListener('click', function (e) {
				var b = e.target.closest('[data-say-test]');
				if (!b) { return; }
				e.stopPropagation();
				var box = el.querySelector('.zprj-tests');
				if (box.getAttribute('data-busy')) { return; }
				box.setAttribute('data-busy', '1');
				box.querySelector('[role="alert"]').textContent = '';
				ctx.post('zjob_project_say_test', { project_id: ctx.id, say: b.getAttribute('data-say-test') }).then(function (res) {
					box.removeAttribute('data-busy');
					if (!res || !res.success) {
						box.querySelector('[role="alert"]').textContent = (res && res.data && res.data.message) || '';
						return;
					}
					el.innerHTML = html(res.data.tests, ctx);
					var next = el.querySelector('[data-say-test]');
					if (next) { next.focus(); }
					ctx.refresh();
				});
			});
		}
	});
})();
