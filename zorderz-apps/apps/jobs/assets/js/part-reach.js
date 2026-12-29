/**
 * Zorderz Jobs - reaching the customer of a sold Project: "Email the customer" and "Call" beside the next step, and "Call or
 * email" on the customer's row of the People block.
 *
 * The server says who may, and gives the phone number; the email address is never on the page. Email opens a draft: the
 * server writes it (its words are Estimates' own) and hands it to the person's mailbox in the Email app, or, where none is
 * connected, answers with a link the phone's own mail program opens. Nothing is sent until the person sends it there.
 *
 * A part of the Projects hub (projects.js, PARTS), after the next step.
 *
 * window.ZJOBReach = { row(data): the customer's row as markup, '' for none; wire(section, projectId) }, for part-people.js.
 *
 * @package Zorderz\Jobs
 */
(function () {
	'use strict';

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
	}
	function cfg() { return window.zjobProjects || {}; }
	function word(key, plain) {
		var w = cfg().words || {};
		return typeof w[key] === 'string' && w[key] !== '' ? w[key] : plain;
	}
	function post(action, data) {
		var body = new URLSearchParams();
		body.append('action', action);
		body.append('nonce', cfg().nonce || '');
		Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
		var bad = { success: false, data: { message: word('draftFailed', 'The draft could not be opened. Try again.') } };
		return fetch(cfg().ajaxurl, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) { return r.json().catch(function () { return bad; }); }).catch(function () { return bad; });
	}

	/* The buttons for a contact { phone, phone_label, can_email, about }: '' when there is nothing to press. */
	function buttons(c, cls) {
		var tel = String((c && c.phone) || '').replace(/[^0-9+]/g, '');
		var about = (c && c.can_email && c.about) || [];
		return (about.length ? '<button type="button" class="' + cls + '" data-cust-email' + (about.length > 1 ? ' aria-expanded="false"' : '') + '>' + esc(word('emailCustomer', 'Email the customer')) + '</button>' : '') +
			(tel.length >= 6 ? '<a class="' + cls + '" href="tel:' + esc(tel) + '">' + esc(word('call', 'Call')) + (c.phone_label ? ' ' + esc(c.phone_label) : '') + '</a>' : '');
	}
	/* What the email is about: one press each, when there is more than one. */
	function abouts(c) {
		return '<div class="zprj-actions" data-cust-about hidden><span class="zprj-meta">' + esc(word('emailAbout', 'What about?')) + '</span>' + c.about.map(function (a) {
			return '<button type="button" class="zprj-btn" data-cust-go="' + esc(a.key) + '">' + esc(a.label) + '</button>';
		}).join('') + '</div>';
	}
	function box(c, cls) {
		var b = buttons(c, cls);
		return b ? '<div class="zprj-actions">' + b + '</div>' + (c.about && c.about.length > 1 ? abouts(c) : '') : '';
	}

	/* A real link, pressed: the phone's own mail program opens the draft. */
	function follow(href) {
		var a = document.createElement('a');
		a.href = href;
		a.rel = 'noopener';
		a.style.display = 'none';
		document.body.appendChild(a);
		a.click();
		document.body.removeChild(a);
	}

	/* The presses inside `el`, which holds the buttons and a [data-cust-msg]. */
	function wire(el, pid, contact) {
		var sending = false;
		var say = function (t) { var m = el.querySelector('[data-cust-msg]'); if (m) { m.textContent = t || ''; } };
		var go = function (about) {
			if (sending) { return; }
			sending = true;
			say(word('writingDraft', 'Writing the draft') + '\u2026');
			post('zjob_contact_email', { project_id: pid, about: about }).then(function (res) {
				sending = false;
				if (!document.contains(el)) { return; } // another Project is open now: its page is not this answer's
				var r = (res && res.success && res.data) || {};
				var bridge = window.Bridge;
				if (r.mode === 'inbox' && /^[a-f0-9]{32}$/.test(String(r.token || '')) && bridge && typeof bridge.loadApp === 'function') {
					say('');
					bridge.loadApp('inbox', { zibHandoff: r.token });
				} else if (r.mode === 'mailto' && /^mailto:/.test(String(r.href || ''))) {
					say(word('draftOpened', 'The draft is in your mail program. It goes when you send it there.'));
					follow(r.href);
				} else {
					say((res && res.data && res.data.message) || word('draftFailed', 'The draft could not be opened. Try again.'));
				}
			});
		};
		el.addEventListener('click', function (ev) {
			var t = ev.target.closest ? ev.target.closest('[data-cust-email], [data-cust-go]') : null;
			if (!t || !el.contains(t)) { return; }
			ev.stopPropagation();
			if (t.hasAttribute('data-cust-go')) { go(t.getAttribute('data-cust-go')); return; }
			var more = el.querySelector('[data-cust-about]');
			if (!more) { go(contact().about[0].key); return; }
			more.hidden = !more.hidden;
			t.setAttribute('aria-expanded', more.hidden ? 'false' : 'true');
		});
	}

	/* ---- the customer's row of the People block ---------------------------------------------------------------- */

	function row(data) {
		var p = data.project || {};
		if (!((data.parts || {}).reach || {}).people) { return ''; }
		return '<div class="zprj-person" data-cust-row><span class="zprj-person-step">' + esc(word('customer', 'Customer')) + '</span>' +
			'<span class="zprj-person-who"><strong>' + esc(p.customer_name || p.customer_business || word('theCustomer', 'The customer')) + '</strong></span>' +
			'<div data-cust-box><div class="zprj-actions"><button type="button" class="zprj-btn" data-cust-ask>' + esc(word('callOrEmail', 'Call or email')) + '</button></div></div>' +
			'<p class="zprj-person-msg" data-cust-msg role="status" aria-live="polite"></p></div>';
	}

	function wireRow(sec, pid) {
		var r = sec.querySelector('[data-cust-row]');
		if (!r) { return; }
		var got = null;
		wire(r, pid, function () { return got; });
		var b = r.querySelector('[data-cust-ask]'), msg = r.querySelector('[data-cust-msg]');
		b.addEventListener('click', function (ev) {
			ev.stopPropagation();
			b.disabled = true;
			msg.textContent = word('askingEstimate', 'Asking Estimates') + '\u2026';
			post('zjob_customer_reach', { project_id: pid }).then(function (res) {
				if (!document.contains(r)) { return; }
				if (!res || !res.success) {
					b.disabled = false;
					msg.textContent = (res && res.data && res.data.message) || '';
					return;
				}
				got = res.data;
				msg.textContent = '';
				r.querySelector('[data-cust-box]').innerHTML = box(got, 'zprj-btn');
				var first = r.querySelector('[data-cust-box] button, [data-cust-box] a');
				if (first) { first.focus(); }
			});
		});
	}

	window.ZJOBReach = { row: row, wire: wireRow };

	/* ---- after the next step ----------------------------------------------------------------------------------- */

	(window.zjobProjectParts = window.zjobProjectParts || []).push({
		name: 'reach',
		place: 'next',
		html: function (r) {
			var b = r.next ? box(r.next, 'zprj-step') : '';
			return b ? '<div class="zprj-reach">' + b + '<p class="zprj-person-msg" data-cust-msg role="status" aria-live="polite"></p></div>' : '';
		},
		mount: function (el, r, ctx) { wire(el, String(ctx.id), function () { return r.next; }); }
	});
})();
