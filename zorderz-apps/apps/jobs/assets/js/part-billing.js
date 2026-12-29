/**
 * Zorderz Jobs - the billing part of an opened Project, and the search's estimates that are only in the billing system.
 *
 * ON A PROJECT. ZJOB_Part_Billing says what there is, in words and only for whoever may see it; this file draws it:
 *   invoices   each invoice of the Project, newest first: what it comes to, what is paid, what is still due, and what happened to
 *              it, by day (sent, opened by the customer, reminded, paid)
 *   po         a job with two different invoices: which one its material orders go by, asked of somebody who works on them
 *   suppliers  the supplier invoices matched to this job
 *
 * UNDER THE SEARCH. Whoever searches the Projects is also shown the estimates of that name, town or number that were made
 * straight in the billing system and are no Project yet (ZJOB_Billing_Offers: this site's own copy, only those the person may
 * have). One press makes the Project and opens it; nothing is made before. An answer that comes late for words that are no
 * longer in the box is dropped, and a second press while one is on its way does nothing. While the billing system does not
 * answer the Project is made from the copy, and says so (waits) until its estimate has come.
 *
 * @package Zorderz\Jobs
 */
(function () {
	'use strict';

	function cfg() { return window.zjobProjects || {}; }
	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}
	function word(key, plain) {
		var w = cfg().words || {};
		return typeof w[key] === 'string' && w[key] !== '' ? w[key] : plain;
	}
	function failed(res) { return (res && res.data && res.data.message) || word('billingFail', 'That did not work. Try again.'); }

	/* ---- on an opened Project -------------------------------------------------------------------------------- */

	function invoiceHtml(v) {
		var money = (v.money || []).map(function (m) {
			return '<div class="zprj-row"><span class="zprj-meta">' + esc(m[0]) + '</span><span>' + esc(m[1]) + '</span></div>';
		}).join('');
		var events = (v.events || []).map(function (e) { return '<li>' + (e.day ? esc(e.day) + ': ' : '') + esc(e.what) + '</li>'; }).join('');
		return '<div class="zprj-bill" data-state="' + esc(v.state || 'known') + '"><div class="zprj-row"><strong>' + esc(v.title) + '</strong><span class="zprj-bill-state">' + esc(v.word) + '</span></div>' +
			(v.note ? '<div class="zprj-meta">' + esc(v.note) + '</div>' : '') + money + (events ? '<ul class="zprj-units">' + events + '</ul>' : '') +
			(v.none ? '<div class="zprj-meta">' + esc(v.none) + '</div>' : '') + '</div>';
	}

	function poHtml(po, ro) {
		if (!po || ro) { return ''; }
		return '<div class="zprj-bill-po"><div class="zprj-why">' + esc(word('poWhich', 'This job has more than one invoice. Which one do its material orders go by?')) + '</div>' +
			(po.numbers || []).map(function (n) {
				var is = String(n) === String(po.number || '');
				return '<div class="zprj-row"><span>' + esc(n) + '</span>' + (is ? '<span class="zprj-meta">' + esc(word('poChosen', 'Its material orders go by this one.')) + '</span>'
					: '<button type="button" class="zprj-btn" data-bill="po" data-number="' + esc(n) + '">' + esc(word('poUse', 'Use this one')) + '</button>') + '</div>';
			}).join('') + '</div>';
	}

	function supplierHtml(v, asking) {
		return '<li data-bill-row="' + parseInt(v.id, 10) + '"><strong>' + esc([v.supplier, v.number].filter(Boolean).join(' ')) + '</strong>' +
			[v.day, v.amount, v.po ? 'PO ' + v.po : '', v.how].filter(Boolean).map(function (x) { return ' \u00b7 ' + esc(x); }).join('') +
			(!v.may_undo ? '' : (asking
				? '<p class="zprj-why">' + esc(word('supNotSure', 'Take this invoice off the job? It goes back to the materials desk, to be matched again.')) + '</p>' +
					'<div class="zprj-actions"><button type="button" class="zprj-btn zprj-btn-primary" data-bill="off">' + esc(word('supNotThis', 'Not this job')) + '</button>' +
					'<button type="button" class="zprj-btn zprj-btn-ghost" data-bill="keep">' + esc(word('cancel', 'Cancel')) + '</button></div>'
				: '<div class="zprj-actions"><button type="button" class="zprj-btn zprj-btn-ghost" data-bill="ask">' + esc(word('supNotThis', 'Not this job')) + '</button></div>')) + '</li>';
	}

	function partHtml(d, ctx) {
		var ro = !!ctx.readOnly;
		var bill = d.invoices ? (d.invoices.length ? d.invoices.map(invoiceHtml).join('') : '<div class="zprj-meta">' + esc(d.say) + '</div>') + (d.as_of ? '<div class="zprj-meta">' + esc(d.as_of) + '</div>' : '') : '';
		var po = poHtml(d.po, ro);
		bill = (d.waits ? '<div class="zprj-meta" role="status">' + esc(d.waits) + '</div>' : '') + bill;
		var sup = d.suppliers || [];
		return (bill || po ? '<section class="zprj-sec"><h4>' + esc(word('billing', 'Billing')) + '</h4>' + bill + po + '<div class="zprj-msg" data-bill-msg="po" aria-live="polite"></div></section>' : '') +
			(sup.length ? '<section class="zprj-sec"><h4>' + esc(word('supBills', 'Supplier invoices for this job')) + '</h4><ul class="zprj-units">' + sup.map(function (v) {
				return supplierHtml(ro ? Object.assign({}, v, { may_undo: false }) : v, false);
			}).join('') + '</ul><div class="zprj-msg" data-bill-msg="sup" aria-live="polite"></div></section>' : '');
	}

	function mount(el, d, ctx) {
		var busy = false;
		var rowOf = function (b) {
			var li = b.closest('[data-bill-row]');
			return li ? { li: li, v: (d.suppliers || []).filter(function (x) { return String(x.id) === li.getAttribute('data-bill-row'); })[0] } : null;
		};
		var redraw = function (r, asking) {
			var box = document.createElement('div');
			box.innerHTML = supplierHtml(r.v, asking);
			var li = box.firstChild;
			r.li.parentNode.replaceChild(li, r.li);
			var b = li.querySelector('button');
			if (b && b.focus) { b.focus(); }
		};
		var send = function (b, where, action, data) {
			if (busy) { return; }
			busy = true;
			b.disabled = true;
			ctx.post(action, data).then(function (res) {
				busy = false;
				if (res && res.success) { ctx.refresh(); return; }
				b.disabled = false;
				var m = el.querySelector('[data-bill-msg="' + where + '"]');
				if (m) { m.textContent = failed(res); }
			});
		};
		el.addEventListener('click', function (e) {
			var b = e.target.closest('[data-bill]');
			if (!b) { return; }
			e.preventDefault();
			e.stopPropagation();
			var what = b.getAttribute('data-bill');
			if (what === 'po') { send(b, 'po', 'zjob_po_invoice', { project_id: ctx.id, number: b.getAttribute('data-number') }); return; }
			var r = rowOf(b);
			if (!r || !r.v) { return; }
			if (what === 'off') { send(b, 'sup', 'zjob_supinv', { op: 'unmatch', id: r.v.id }); } else { redraw(r, what === 'ask'); }
		});
	}

	(window.zjobProjectParts = window.zjobProjectParts || []).push({ name: 'billing', place: 'billing', instead: 'billing', html: partHtml, mount: mount });

	/* ---- under the search: only in the billing system --------------------------------------------------------- */
	var offers = { words: '', asked: 0, rows: [], busy: '', said: {}, timer: 0 };

	function post(action, data) {
		var body = new URLSearchParams();
		body.append('action', action);
		body.append('nonce', cfg().nonce || '');
		Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
		return fetch(cfg().ajaxurl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) { return r.json(); })
			.catch(function () { return { success: false, data: null }; });
	}

	/* Enough to look for: three letters, or a document's number. */
	function enough(q) { return q.length >= 3 || /^\d+$/.test(q); }

	function holder(root) {
		var list = root.querySelector('.zprj-list');
		var h = root.querySelector('.zprj-offers');
		if (!h && list && list.parentNode) {
			h = document.createElement('div');
			h.className = 'zprj-offers';
			h.setAttribute('aria-live', 'polite');
			list.parentNode.insertBefore(h, list.nextSibling);
			h.addEventListener('click', function (e) {
				var b = e.target.closest('[data-offer]');
				if (!b) { return; }
				e.preventDefault();
				e.stopPropagation();
				bring(root, b.getAttribute('data-offer'));
			});
		}
		return h;
	}

	function drawOffers(root) {
		var h = holder(root);
		if (!h) { return; }
		h.innerHTML = !offers.rows.length ? '' : '<h4 class="zprj-offers-h">' + esc(word('offersTitle', 'In the billing system, not a project yet')) + '</h4>' +
			'<p class="zprj-meta">' + esc(word('offersNote', 'Made straight in the billing system. Tap one to make it a project. Its lines and address come from there.')) + '</p>' +
			offers.rows.map(function (r) {
				var mine = offers.busy === String(r.id);
				return '<button type="button" class="zprj-offer" data-offer="' + esc(r.id) + '"' + (offers.busy ? ' disabled' : '') + (mine ? ' aria-busy="true"' : '') + '>' +
					'<span class="zprj-card-top"><strong>' + esc(r.customer) + '</strong><span class="zprj-status">' + esc(mine ? word('offersBusy', 'Making the project') : word('offersGo', 'Make it a project')) + '</span></span>' +
					(r.city ? '<span class="zprj-addr">' + esc(r.city) + '</span>' : '') +
					'<span class="zprj-meta">' + esc([r.title, r.day, r.status, r.seller].filter(Boolean).join(' \u00b7 ')) + '</span>' +
					(r.same_name ? '<span class="zprj-why">' + esc(word('offersSame', 'There is a project for this name already. Check that it is not the same job.')) + '</span>' : '') +
					(offers.said[r.id] ? '<span class="zprj-why" role="alert">' + esc(offers.said[r.id]) + '</span>' : '') + '</button>';
			}).join('');
	}

	function look(root, q) {
		if (offers.busy) { return; } // one is being made: what is on the screen stands until it is
		var mine = ++offers.asked;
		offers.words = q;
		offers.said = {};
		if (!enough(q)) {
			offers.rows = [];
			drawOffers(root);
			return;
		}
		post('zjob_billing_offers', { q: q }).then(function (res) {
			if (mine !== offers.asked) { return; } // other words were typed meanwhile
			offers.rows = (res && res.success && res.data && res.data.rows) || [];
			drawOffers(root);
		});
	}

	function bring(root, id) {
		if (!id || offers.busy) { return; }
		offers.busy = String(id);
		offers.said = {};
		offers.asked++; // a search on its way must not draw over this
		drawOffers(root);
		post('zjob_project_from_billing', { estimate: id }).then(function (res) {
			offers.busy = '';
			if (!res || !res.success || !res.data || !res.data.project_id) {
				offers.said[id] = failed(res);
				drawOffers(root);
				return;
			}
			offers.rows = offers.rows.filter(function (r) { return String(r.id) !== String(id); });
			drawOffers(root);
			var list = root.querySelector('.zprj-list');
			if (list && list.hidden) { return; } // they went to something else meanwhile: it is in the list when they come back
			document.dispatchEvent(new CustomEvent('zdz_app_launch', { detail: { appId: 'projects', options: { project_id: String(res.data.project_id) } } }));
		});
	}

	document.addEventListener('input', function (e) {
		var box = e.target && e.target.matches && e.target.matches('.zprj-search') ? e.target : null;
		var root = box ? box.closest('#zjob-projects') : null;
		if (!root || cfg().readOnly) { return; }
		clearTimeout(offers.timer);
		var q = String(box.value || '').trim();
		if (q === offers.words && !enough(q)) { return; }
		offers.timer = setTimeout(function () { look(root, q); }, enough(q) ? 350 : 0);
	});
})();
