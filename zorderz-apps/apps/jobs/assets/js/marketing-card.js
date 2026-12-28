/**
 * Zorderz Jobs - the small Marketing card on the home screen.
 *
 * The server draws its buttons (ZJOB_Marketing_Card); each opens the app that owns the step with options that app already
 * takes. This file wires them and fills the line that says what is out now, from the Marketing side's own list, where that
 * side is open to this person. A press on the line opens the Marketing side of Projects. It writes nothing.
 *
 * window.ZJOBMarketingCard = { scan() }
 *
 * @package Zorderz\Jobs
 */
(function () {
	'use strict';

	function cfg() { return window.zjobMarketingCard || {}; }
	function t(key, v) {
		var s = (cfg().words || {})[key];
		return String(s == null ? key : s).replace(/%s/, v == null ? '' : String(v));
	}
	function many(n, one, more) { return t(n === 1 ? one : more, n); }

	/* "Big trailer out 2 d · 6 signs out · 1 walk under way · 1 to finish · 1 late", of what is out now. */
	function line(items) {
		var now = items.filter(function (it) { return it && it.section === 'now' && !/^pvtest:/.test(String(it.key || '')); });
		var of = function (f) { return now.filter(f).length; };
		var trailers = now.filter(function (it) { return it.kind === 'trailer' && !it.incomplete; });
		var signs = now.reduce(function (n, it) { return n + (it.kind === 'signs' && it.count && typeof it.count.live === 'number' ? it.count.live : 0); }, 0);
		var walks = of(function (it) { return it.kind === 'hangers' && it.status === 'walking'; });
		var finish = of(function (it) { return it.incomplete; });
		var late = of(function (it) { return it.overdue && !it.incomplete; });
		return [
			trailers.length > 1 ? t('trailersOut', trailers.length) : (trailers.length ? ((trailers[0].title || t('trailer')) + ' ' + t('outFor', trailers[0].out_for)).trim() : ''),
			signs ? many(signs, 'signOut', 'signsOut') : '',
			walks ? many(walks, 'walkOn', 'walksOn') : '',
			finish ? t('toFinish', finish) : '',
			late ? t('late', late) : ''
		].filter(Boolean).join(' \u00b7 ') || t('nothingOut');
	}

	function open(root, app, options) {
		var can = window.Bridge && typeof window.Bridge.loadApp === 'function';
		root.querySelector('.zjob-mc-msg').textContent = can ? '' : t('cannot');
		if (can) { window.Bridge.loadApp(app, options); }
	}

	function load(btn) {
		var c = cfg();
		if (!btn || !c.line) { return; }
		var body = new URLSearchParams();
		body.append('action', 'zjob_marketing');
		body.append('nonce', c.nonce || '');
		body.append('now', '1'); // only what is out now: no app has to read its whole list for one line
		fetch(c.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) { return r.json(); }).then(function (r) {
			if (!r || !r.success || !r.data || !Array.isArray(r.data.items)) { return; }
			btn.textContent = t(r.data.everyone === true ? 'outAll' : 'outNow') + ': ' + line(r.data.items);
			btn.hidden = false;
		}).catch(function () { /* the buttons still work; the line stays away */ });
	}

	function wire(root) {
		if (root.getAttribute('data-ready') === '1') { return; }
		root.setAttribute('data-ready', '1');
		root.addEventListener('click', function (e) {
			var b = e.target.closest('[data-mc-app],[data-mc-line]');
			if (!b) { return; }
			if (b.getAttribute('data-mc-app') == null) { open(root, 'projects', { side: 'marketing' }); return; }
			var o = {};
			try { o = JSON.parse(b.getAttribute('data-mc-options') || '{}') || {}; } catch (x) { o = {}; }
			open(root, b.getAttribute('data-mc-app'), o);
		});
		(window.zdzWhenShown || function (el, fn) { fn(); })(root, function () { load(root.querySelector('[data-mc-line]')); });
	}

	function scan() { document.querySelectorAll('.zjob-mc[data-mount="marketing-card"]').forEach(wire); }

	document.addEventListener('zdz_widgets_rendered', scan);
	document.addEventListener('DOMContentLoaded', scan);
	scan();
	window.ZJOBMarketingCard = { scan: scan };
})();
