/**
 * Zorderz Jobs - what was sold, on an opened Project: the measurements first (each size large, with what it is of, and the
 * photos that came with the estimate), then the estimate's lines, with the rate and the totals where the server sent them.
 *
 * The server decides what is money and who sees it (ZJOB_Part_Sold): a reply without amounts has none to draw. The photos are
 * the Project's own, already in its reply; a tap opens them in the viewer every photo here opens in.
 *
 * @package Zorderz\Jobs
 */
(function () {
	'use strict';

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
	}
	function word(key, plain) {
		var w = (window.zjobProjects && window.zjobProjects.words) || {};
		return typeof w[key] === 'string' && w[key] !== '' ? w[key] : plain;
	}
	/* A sum in the business's own money, where the page has the platform's kit. */
	function money(v) {
		if (v === null || v === undefined) { return ''; }
		var ui = window.ZDZ && window.ZDZ.ui;
		return ui && typeof ui.money === 'function' ? ui.money(v) : Number(v).toFixed(2);
	}
	/* "3", or "12 ft": nothing for a line with no quantity. */
	function qty(l) { return l.qty === null || l.qty === undefined ? '' : String(l.qty) + (l.unit ? ' ' + l.unit : ''); }

	/* The photos that were added to an estimate, wherever the Project shows them, each once. */
	function sheets(media) {
		var seen = {}, out = [];
		['linked', 'record', 'near', 'named'].forEach(function (k) {
			(((media || {})[k] || {}).items || []).forEach(function (it) {
				if (it && it.bucket === 'measurement' && !seen[it.media_id]) { seen[it.media_id] = 1; out.push(it); }
			});
		});
		return out;
	}

	function measures(papers, photos) {
		var rows = [];
		papers.forEach(function (p) { (p.lines || []).forEach(function (l) { if (l.size) { rows.push(l); } }); });
		if (!rows.length && !photos.length) { return ''; }
		return '<section class="zprj-sec zprj-measures"><h4>' + esc(word('measures', 'Measurements')) + '</h4>' +
			(rows.length ? '<ul class="zprj-measure">' + rows.map(function (l) {
				return '<li><span class="zprj-measure-size">' + esc(l.size) + (l.qty !== null && l.qty !== undefined && l.qty !== 1 ? ' <em>\u00d7 ' + esc(qty(l)) + '</em>' : '') + '</span><span class="zprj-meta">' +
					esc([l.name, l.note].filter(Boolean).join(' \u00b7 ')) + '</span></li>';
			}).join('') + '</ul>' : '') +
			(photos.length && window.ZJOBPhotos && window.ZJOBPhotos.strip ? '<div class="zprj-meta">' + esc(word('measureSheets', 'Photos added to the estimate')) + '</div><div class="zprj-sheets">' + window.ZJOBPhotos.strip(photos) + '</div>' : '') +
			'</section>';
	}

	function paper(p, many) {
		var t = p.totals;
		var row = function (label, v, cls) { return v ? '<div class="zprj-row' + (cls || '') + '"><span>' + esc(label) + '</span><span>' + esc(money(v)) + '</span></div>' : ''; };
		return (many && p.estimate_num ? '<div class="zprj-meta">' + esc(word('estimate', 'Estimate')) + ' ' + esc(p.estimate_num) + '</div>' : '') +
			'<ul class="zprj-sold">' + (p.lines || []).map(function (l) {
				var priced = l.total !== null && l.total !== undefined;
				var small = [l.size && String(l.detail || '').indexOf(l.size) === -1 ? l.size : '', l.detail, l.note].filter(Boolean);
				return '<li><div class="zprj-row"><span class="zprj-sold-name">' + esc(l.name || l.detail) + '</span>' + (priced ? '<span class="zprj-sold-sum">' + esc(money(l.total)) + '</span>' : '') + '</div>' +
					(qty(l) !== '' ? '<div class="zprj-meta">' + esc(word('qty', 'Qty') + ' ' + qty(l) + (priced ? ' \u00b7 ' + word('rate', 'Rate') + ' ' + money(l.rate) : '')) + '</div>' : '') +
					(l.name && small.length ? '<p class="zprj-sold-more">' + small.map(esc).join('\n') + '</p>' : '') + '</li>';
			}).join('') + '</ul>' +
			(t ? '<div class="zprj-sold-totals">' + (t.subtotal !== t.total ? row(word('subtotal', 'Subtotal'), t.subtotal) : '') + row(word('discount', 'Discount'), -t.discount) + row(word('tax', 'Tax'), t.tax) + row(word('shipping', 'Shipping'), t.shipping) +
				row(word('total', 'Total'), t.total || 0, ' is-total') + '</div>' : '');
	}

	function html(s, media) {
		var papers = (s && s.papers) || [];
		var photos = sheets(media);
		var many = papers.length > 1 || (s && s.more > 0);
		var out = measures(papers, photos);
		if (papers.length) {
			out += '<section class="zprj-sec zprj-soldsec"><h4>' + esc(s.sold ? word('soldTitle', 'What was sold') : word('quotedTitle', 'What the estimate holds')) + '</h4>' +
				papers.map(function (p) { return paper(p, many); }).join('') +
				(s.more > 0 ? '<div class="zprj-meta">' + esc(word('moreSold', 'This project has more estimates. Open them in Estimates.')) + '</div>' : '') +
				(papers.some(function (p) { return !p.totals; }) ? '<div class="zprj-meta">' + esc(word('noAmounts', 'Amounts are left out here.')) + '</div>' : '') + '</section>';
		}
		return out;
	}

	(window.zjobProjectParts = window.zjobProjectParts || []).push({
		name: 'sold',
		place: 'notes',
		html: function (s, ctx) { return html(s, ctx.d.media); },
		mount: function (el, s, ctx) {
			var photos = sheets(ctx.d.media);
			el.addEventListener('click', function (ev) {
				var a = ev.target.closest ? ev.target.closest('.zprj-sheets [data-ph="open"]') : null;
				if (a && window.ZJOBPhotos && window.ZJOBPhotos.view(photos, parseInt(a.getAttribute('data-i'), 10) || 0)) { ev.preventDefault(); ev.stopPropagation(); }
			});
		}
	});
})();
