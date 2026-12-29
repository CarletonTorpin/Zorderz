/**
 * The customer's page of an estimate or invoice (ZEST_Desk_View) tells the desk it was viewed and read.
 *
 * Opening the link counts as "opened", and that is the server's own. This file sends the other two, once each per page:
 * "viewed" after the page has loaded, "engaged" on the first real scroll (the page moved down by more than 100 px or a
 * quarter of its height, whichever is smaller).
 *
 * Plain ES5, no inline script (the page's Content-Security-Policy runs this file only and lets it post to its own
 * address). It reads the page's token, the version and the address from data- attributes on <body>; it sends nothing
 * else, reads nothing back and keeps nothing in the browser.
 */
(function () {
	'use strict';

	var body = document.body;
	if (!body || !body.getAttribute) { return; }
	var pt = body.getAttribute('data-pt') || '';
	var v = body.getAttribute('data-v') || '';
	var url = body.getAttribute('data-url') || '';
	if (!pt || !url) { return; }
	var sent = {};

	function send(level) {
		if (sent[level]) { return; }
		sent[level] = true;
		var fd;
		try {
			fd = new FormData();
			fd.append('act', 'seen');
			fd.append('level', level);
			fd.append('pt', pt);
			fd.append('v', v);
		} catch (e) { return; }
		// sendBeacon survives the page closing; fetch with keepalive where it is not there. Either way, best effort.
		try {
			var nav = window.navigator || {};
			if (nav.sendBeacon && nav.sendBeacon(url, fd)) { return; }
		} catch (e2) { /* fall through to fetch */ }
		try {
			if (window.fetch) {
				var p = window.fetch(url, { method: 'POST', body: fd, keepalive: true, credentials: 'same-origin', redirect: 'manual' });
				if (p && p['catch']) { p['catch'](function () {}); }
			}
		} catch (e3) { /* nothing more to do */ }
	}

	function scrollY() {
		var d = document.documentElement || {};
		return window.pageYOffset || d.scrollTop || 0;
	}

	function pageHeight() {
		var d = document.documentElement || {};
		return Math.max(d.scrollHeight || 0, body.scrollHeight || 0);
	}

	var start = 0;
	function onScroll() {
		var need = Math.min(100, pageHeight() * 0.25);
		if (scrollY() - start > need) {
			send('engaged');
			window.removeEventListener('scroll', onScroll);
		}
	}

	function onLoad() {
		if (sent.viewed) { return; }
		send('viewed');
		start = scrollY();   // a page reopened part-way down counts from where it opened
		window.addEventListener('scroll', onScroll, { passive: true });
	}

	if (document.readyState === 'complete') {
		onLoad();
	} else {
		window.addEventListener('load', onLoad);
	}
}());
