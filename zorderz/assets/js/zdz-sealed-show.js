/*!
 * zdz-sealed-show.js - "Show code" for gate, lockbox, alarm, door and keypad codes kept in the theme's vault
 * (ZDZ_Sealed). An app that shows codes puts it on its page with ZDZ_Sealed::show_script(); one click handler serves them
 * all. Its words come in the site's language in window.zdzSealedText, and are plain English without them.
 *
 *   ZDZSealed.buttons(list)  list: [{id, kind, may_open, added}] from the app's own payload (never a code). Returns the
 *                            HTML of a "Show gate code" button per code this person may open now, or '' for none.
 *   A press posts to the theme's sealed/<id>/open route through the kit (ZDZ.ui.rest: the page's REST nonce, one
 *   timeout, a lost signal or a 401 said in words; a 403 shows the server's own sentence). The server decides (admins;
 *   the person on that work, on its day; never the kiosk) and logs every opening. The code shows for 30 seconds, then
 *   hides again. The kit is looked for at the press, so load order does not matter, and a page without it says so
 *   instead of trying.
 */
(function () {
	'use strict';
	if (window.ZDZSealed) { return; }

	var SHOW = { gate: 'Show gate code', lockbox: 'Show lockbox code', alarm: 'Show alarm code', door: 'Show door code', keypad: 'Show keypad code' };
	var SHOW_MS = 30000;

	/* A sentence in the site's language, else the plain English one. */
	function word(key, plain) {
		var w = (window.zdzSealedText || {})[key];
		return typeof w === 'string' && w !== '' ? w : plain;
	}

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}

	function kit() {
		return (window.ZDZ && window.ZDZ.ui && typeof window.ZDZ.ui.rest === 'function') ? window.ZDZ.ui : null;
	}

	function buttons(list) {
		if (!Array.isArray(list)) { return ''; }
		var open = list.filter(function (x) { return x && x.may_open && (x.id | 0) > 0; });
		if (!open.length) { return ''; }
		return '<span class="zdz-sealed">' + open.map(function (x) {
			var kind = SHOW[x.kind] ? x.kind : 'gate';
			var says = word(kind, SHOW[kind]);
			var when = x.added ? ' (' + word('added', 'added %s').replace('%s', x.added) + ')' : '';
			return '<span class="zdz-sealed-item">' +
				'<button type="button" class="zdz-sealed-show" data-zdz-sealed="' + (x.id | 0) + '" aria-label="' + esc(says + when) + '">' + esc(says) + '</button>' +
				'<span class="zdz-sealed-code" role="status" aria-live="polite"></span>' +
				'</span>';
		}).join('') + '</span>';
	}

	function say(out, text, cls) {
		out.textContent = text;
		out.className = 'zdz-sealed-code' + (cls ? ' ' + cls : '');
	}

	function onClick(e) {
		var b = e.target && e.target.closest ? e.target.closest('[data-zdz-sealed]') : null;
		if (!b) { return; }
		e.preventDefault();
		e.stopPropagation(); // a card under the button never opens from this press
		if (b.getAttribute('aria-busy') === 'true') { return; }
		var out = b.nextElementSibling;
		var id = parseInt(b.getAttribute('data-zdz-sealed'), 10) || 0;
		var shown = false;
		var ui = kit();
		if (!ui) {
			say(out, word('reload', 'The app has not finished loading. Reload it and try again.'), 'is-error zdz-pair');
			return;
		}
		b.setAttribute('aria-busy', 'true');
		b.disabled = true;
		say(out, word('opening', 'Opening…'), '');
		ui.rest('zorderz/v1/sealed/' + id + '/open', { method: 'POST', headers: { 'Accept': 'application/json' } }).then(function (j) {
			if (j && typeof j.code === 'string') {
				say(out, j.code, 'is-open');
				var row = b.closest('.zdz-sealed');
				// a code beside another one keeps its button, so that nobody reads the gate's at the lockbox
				if (row && row.querySelectorAll('[data-zdz-sealed]').length > 1) { shown = true; } else { b.hidden = true; }
				setTimeout(function () { say(out, '', ''); b.hidden = false; b.disabled = false; }, SHOW_MS);
			} else {
				say(out, word('failed', 'This code could not be opened.'), 'is-error zdz-pair');
			}
		}, function (err) {
			// the kit's words (no signal, too slow, signed out), or on a 403 the server's own sentence
			say(out, (err && err.message) || word('failed', 'This code could not be opened.'), 'is-error zdz-pair');
		}).then(function () {
			b.removeAttribute('aria-busy');
			b.disabled = shown;
		});
	}

	document.addEventListener('click', onClick, true);

	if (!document.getElementById('zdz-sealed-css')) {
		var st = document.createElement('style');
		st.id = 'zdz-sealed-css';
		st.textContent =
			'.zdz-sealed{display:flex;flex-wrap:wrap;gap:8px;margin:6px 0 0}' +
			'.zdz-sealed-item{display:inline-flex;align-items:center;gap:8px;flex-wrap:wrap}' +
			'.zdz-sealed-show{min-height:44px;min-width:44px;padding:0 14px;border-radius:10px;border:1px solid var(--sys-border);' +
				'background:var(--sys-surface);color:var(--sys-text);font:inherit;font-weight:600;cursor:pointer}' +
			'.zdz-sealed-show:focus-visible{outline:2px solid var(--sys-brand);outline-offset:2px}' +
			'.zdz-sealed-show[disabled]{opacity:.7;cursor:default}' +
			'.zdz-sealed-code{color:var(--sys-text-sec)}' +
			'.zdz-sealed-code.is-open{color:var(--sys-text);font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;' +
				'font-size:1.25em;font-weight:700;letter-spacing:.08em}' +
			'.zdz-sealed-code.is-error{background:var(--sys-tint-warning-bg);color:var(--sys-tint-warning-fg);padding:4px 8px;border-radius:8px}';
		(document.head || document.documentElement).appendChild(st);
	}

	window.ZDZSealed = { buttons: buttons, version: '1.1.0' };
})();
