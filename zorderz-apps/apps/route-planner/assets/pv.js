/* Route Planner: the page of an account in Privacy View. Test logs of its own, and nothing else of the app.
 *
 * Loaded in place of app.js for that account (ZRP_Privacy_View::widget()): no survey, no routes, no map, no codes, no REST
 * address. It mounts the same panel as the app (marketing.js) over requests of its own: each path the panel asks for is
 * sent as one of the ten the site answers for this account, with only that request's fields (ZRP_PV.fields, the list the
 * site holds it to). A path that is not one of them is refused here and never sent, and so is a field that is not on the
 * list. Nothing is kept in the browser, nothing asks where the device is, and no file is read. */
(function () {
	'use strict';
	var C = window.ZRP_PV || {};
	var cfg = null, booting = false, root = null, slot = null, waiting = null;

	/* A path of the panel's, the request it becomes, and the field its number goes in */
	var ROUTES = [
		[/^pv-boot$/, 'zrp_pv_boot'],
		[/^mkt$/, 'zrp_pv_list'],
		[/^mkt\/log$/, 'zrp_pv_log'],
		[/^mkt\/(\d+)$/, 'zrp_pv_one', 'id'],
		[/^mkt\/(\d+)\/test-photo$/, 'zrp_pv_test_photo', 'id'],
		[/^mkt\/(\d+)\/pickup$/, 'zrp_pv_pickup', 'id'],
		[/^mkt\/(\d+)\/change$/, 'zrp_pv_change', 'id'],
		[/^mkt\/(\d+)\/undo$/, 'zrp_pv_undo', 'id'],
		[/^mkt\/(\d+)\/remove$/, 'zrp_pv_remove', 'id'],
		[/^mkt\/sign\/(\d+)$/, 'zrp_pv_sign', 'sid']
	];

	function ui() { return (window.ZDZ && window.ZDZ.ui) || {}; }
	function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }

	function api(path, opts) {
		var hit = ROUTES.filter(function (r) { return r[0].test(String(path)); })[0];
		if (!hit) { return Promise.reject(new Error('Not available in Privacy View.')); }
		if (typeof ui().post !== 'function') { return Promise.reject(new Error('This page did not load completely. Reload it.')); }
		var fields = (C.fields && C.fields[hit[1]]) || [], given = (opts && opts.body) || {}, body = { action: hit[1], nonce: C.nonce || '' };
		fields.forEach(function (k) {
			var v = k === hit[2] ? hit[0].exec(String(path))[1] : given[k];
			if (v != null && typeof v !== 'object') { body[k] = String(v); }
		});
		return ui().post(C.ajax || '/wp-admin/admin-ajax.php', body, { ajaxAuth: true });   // the refusal's own words come back as the error's
	}

	var X = { api: api, esc: esc, toast: function (m) { if (ui().toast) { ui().toast(m); } }, mk: function () { return cfg; } };

	function mount() {
		if (!root || !cfg || !window.ZRP_Marketing) { return; }
		if (!slot || !root.contains(slot)) {
			root.innerHTML = '<div class="zrp-main"><div class="zrp-card zrp-front"><h2>Route Planner · test logs</h2><p class="zrp-help">Nothing here asks where this device is.</p><div data-zrp-pv="1"></div></div></div>';
			slot = root.querySelector('[data-zrp-pv]');
		}
		window.ZRP_Marketing.mount(slot, X);
		if (waiting) { var o = waiting; waiting = null; window.ZRP_Marketing.launch(o); }
	}
	function failed(e) {
		booting = false;
		if (!root) { return; }
		root.innerHTML = '<div class="zrp-main"><p class="zrp-err" role="alert">' + esc('Your test logs could not load. ' + ((e && e.message) || '')) + '</p><p><button type="button" class="zrp-btn zrp-btn-primary" data-zrp-again="1">Try again</button></p></div>';
		root.querySelector('[data-zrp-again]').addEventListener('click', boot);
	}
	function boot() {
		if (cfg) { mount(); return; }
		if (booting) { return; }
		booting = true;
		api('pv-boot').then(function (b) {
			booting = false;
			if (!b || !b.pv) { failed(); return; }
			cfg = b;
			mount();
		}, failed);
	}
	function start() {
		var el = document.getElementById('zrp-app');
		if (!el) { return; }
		if (el !== root) { root = el; slot = null; }   // the card drawn again: the one panel moves into it
		boot();
	}

	/* Opened from Projects or My next: { mkt: id, do } or { log: 'trailer' | 'signs' }, and nothing else */
	document.addEventListener('zdz_app_launch', function (e) {
		var d = (e && e.detail) || {}, o = d.options || {}, id = parseInt(o.mkt, 10), keep = null;
		if (d.appId !== 'route-planner') { return; }
		if (o.log === 'trailer' || o.log === 'signs') { keep = { log: o.log }; }
		else if (id > 0) { keep = { mkt: id, 'do': o['do'] === 'photo' || o['do'] === 'pickup' ? o['do'] : 'open' }; }
		if (!keep) { return; }
		if (cfg && slot && window.ZRP_Marketing) { window.ZRP_Marketing.launch(keep); } else { waiting = keep; start(); }
	});

	document.addEventListener('zdz_widgets_rendered', start);
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
})();
