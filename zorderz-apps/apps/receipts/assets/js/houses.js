/**
 * Zorderz Receipts - "Which house?" in the photo picker, and the list of photos to sort.
 *
 * The server places every photo against this customer's house (ZRCPT_Houses) and sends, per set, a status, how many
 * photos need a person, and the houses to choose from: a letter, a street line, how far the photos are from it, and how
 * exactly its place is known, in words. Never a coordinate, and so no map. This module draws that under each set:
 *   - a question for the photos that need a person: tap a photo to leave it out of the answer, then "This house",
 *     "House B" or "Neither"; the others can be answered next;
 *   - the same again for photos somebody has filed, with who did it and when;
 *   - "Include anyway" for a set taken away from the address.
 * The server checks every photo again at Generate.
 *
 * Photos to sort: the person's own recent sets that could be of more than one house, at the top of the widget, so that
 * whoever took them can say so while they remember, before anybody makes a receipt.
 *
 * window.ZRCPTHouses = { setHtml( s ), wire( el, reload ), vouched(), reset(), sort( box ) }
 *
 * @package Zorderz\Receipts
 */
(function () {
	'use strict';

	var vouch = {};
	var sets = {};   // the sets as they were last drawn
	var out = {};    // photos left out of the next answer: number => true
	var again = {};  // sets whose filed photos are being answered for again: 'sid|status' => true

	function word(key, vars) {
		var s = String(((window.zrcptWidgetData || {}).words || {})[key] || '');
		return Object.keys(vars || {}).reduce(function (t, k) { return t.split('{' + k + '}').join(String(vars[k])); }, s);
	}

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}

	function withStatus(s, list) {
		return (s.photos || []).filter(function (p) { return p.place && p.place_media_id && list.indexOf(p.place.status) !== -1; });
	}

	/** The photos of a set that need a person. */
	function needing(s) { return withStatus(s, ['which_house', 'near_other', 'job_unverified']); }

	/* ── the question ── */

	function picked(photos) { return photos.filter(function (p) { return !out[p.place_media_id]; }); }

	function note(photos) {
		var n = picked(photos).length;
		return n === photos.length ? word('wh_all', { n: n }) : word('wh_some', { n: n, all: photos.length });
	}

	/** The photos to answer for (each can be left out), one button per house, and "Neither". which: the statuses it is about. */
	function question(s, photos, which) {
		var none = !picked(photos).length;
		var button = function (key, label, address, name, sub) {
			return '<button type="button" class="zrcpt-wh-btn" data-wh-file="' + esc(key) + '" data-wh-label="' + esc(label) + '" data-wh-addr="' + esc(address) + '"' + (none ? ' disabled' : '') + '>' +
				'<span>' + esc(name) + '</span>' + (sub ? '<small>' + esc(sub) + '</small>' : '') + '</button>';
		};
		return '<div data-wh-sid="' + esc(s.id) + '" data-wh-for="' + esc(which) + '">' +
			(photos.length > 1 ? '<div class="zrcpt-wh-pics" role="group" aria-label="' + esc(word('wh_pics')) + '">' + photos.map(function (p, i) {
				var on = !out[p.place_media_id];
				return '<button type="button" class="zrcpt-wh-pic" data-wh-pic="' + esc(p.place_media_id) + '" aria-pressed="' + on + '" aria-label="' + esc(word('wh_pic', { n: i + 1 })) + '"><img src="' + esc(p.thumb || p.url || '') + '" alt="" loading="lazy"></button>';
			}).join('') + '</div><p class="zrcpt-wh-why" role="status">' + esc(note(photos)) + '</p>' : '') +
			'<div class="zrcpt-wh-btns">' + (s.houses || []).map(function (h) {
				return button(h.key, h.label, h.address, (h.is_target ? word('wh_this') : word('wh_house', { x: h.letter })) + (h.address ? ': ' + h.address : ''), [h.away, h.exact].filter(Boolean).join('. '));
			}).join('') + button('none', '', '', word('wh_neither'), '') + '</div>' +
			'<p class="zrcpt-wh-why">' + esc(word('wh_kept')) + '</p><p class="zrcpt-wh-err" role="alert"></p></div>';
	}

	/** Photos somebody filed: how many, by whom, and "Answer again". */
	function filed(s, status, key) {
		var photos = withStatus(s, [status]);
		if (!photos.length) { return ''; }
		var who = photos.map(function (p) { return p.place.filed; }).filter(function (w, i, all) { return w && typeof w === 'string' && all.indexOf(w) === i; });
		return '<div class="zrcpt-wh zrcpt-wh-note">' + esc(word(key, { n: photos.length })) + (who.length ? '<div class="zrcpt-wh-why">' + who.map(esc).join('<br>') + '</div>' : '') +
			(!(s.houses || []).length ? '' : again[s.id + '|' + status] ? question(s, photos, status)
				: '<div class="zrcpt-wh-btns"><button type="button" class="zrcpt-wh-btn" data-wh-again="' + esc(s.id + '|' + status) + '">' + esc(word('file_again')) + '</button></div>') + '</div>';
	}

	function setHtml(s) {
		if (!s || !s.house_status) { return ''; }
		sets[s.id] = s;
		var html = '';
		var ask = needing(s);
		if (s.house_status === 'which_house' && ask.length && (s.houses || []).length) {
			var why = ask.map(function (p) { return p.place.why; }).filter(Boolean)[0] || '';
			html += '<div class="zrcpt-wh"><strong>' + esc(1 === ask.length ? word('wh_ask_one') : word('wh_ask', { n: ask.length })) + '</strong>' +
				(why ? '<div class="zrcpt-wh-why">' + esc(why) + '</div>' : '') + question(s, ask, 'ask') + '</div>';
		} else if (s.house_status === 'off_site') {
			var off = withStatus(s, ['off_site']);
			var ids = off.map(function (p) { return p.place_media_id; });
			var far = off.map(function (p) { return p.place.away; }).filter(Boolean)[0];
			html += '<div class="zrcpt-wh"><label><input type="checkbox" data-wh-vouch="' + esc(ids.join(',')) + '"' + (ids.length && ids.every(function (m) { return vouch[m]; }) ? ' checked' : '') + '> <span>' +
				esc(word('wh_anyway') + (far ? ' ' + word('wh_away', { d: far }) : '')) + '</span></label></div>';
		}
		return html + filed(s, 'filed_other', 'filed_away') + filed(s, 'filed_this', 'filed_here');
	}

	function asked(box) {
		var s = sets[box.getAttribute('data-wh-sid')];
		var which = box.getAttribute('data-wh-for');
		return !s ? [] : which === 'ask' ? needing(s) : withStatus(s, [which]);
	}

	function post(action, data) {
		var cfg = window.zrcptWidgetData || {};
		var fd = new FormData();
		fd.append('action', action);
		fd.append('nonce', cfg.nonce || '');
		Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
		return fetch(cfg.ajaxurl || '/wp-admin/admin-ajax.php', { method: 'POST', credentials: 'same-origin', body: fd }).then(function (r) { return r.json(); });
	}

	function wire(el, reload) {
		if (!el || el._whWired) { return; }
		el._whWired = true;
		el.addEventListener('click', function (e) {
			var pic = e.target.closest('[data-wh-pic]');
			var more = e.target.closest('[data-wh-again]');
			var b = e.target.closest('[data-wh-file]');
			if (!pic && !more && !b) { return; }
			e.stopPropagation();
			e.preventDefault();
			if (more) {
				var id = more.getAttribute('data-wh-again');
				again[id] = true;
				var s = sets[id.slice(0, id.lastIndexOf('|'))];
				var st = id.slice(id.lastIndexOf('|') + 1);
				var box = more.closest('.zrcpt-wh');
				if (s && box) { box.innerHTML = question(s, withStatus(s, [st]), st); }
				return;
			}
			var part = (pic || b).closest('[data-wh-sid]');
			var photos = part ? asked(part) : [];
			if (pic) {
				var mid = pic.getAttribute('data-wh-pic');
				if (out[mid]) { delete out[mid]; } else { out[mid] = true; }
				pic.setAttribute('aria-pressed', String(!out[mid]));
				part.querySelector('[role="status"]').textContent = note(photos);
				part.querySelectorAll('[data-wh-file]').forEach(function (x) { x.disabled = !picked(photos).length; });
				return;
			}
			var ids = picked(photos).map(function (p) { return Number(p.place_media_id); });
			if (!ids.length) { return; }
			var all = part.querySelectorAll('[data-wh-file]');
			var fail = function (text) {
				all.forEach(function (x) { x.disabled = false; });
				part.querySelector('[role="alert"]').textContent = text || word('wh_failed');
			};
			all.forEach(function (x) { x.disabled = true; }); // one answer at a time
			post('zrcpt_file_photos', { media_ids: JSON.stringify(ids), house_key: b.getAttribute('data-wh-file'), house_label: b.getAttribute('data-wh-label') || '', house_address: b.getAttribute('data-wh-addr') || '' })
				.then(function (res) {
					if (!res || !res.success) { fail(res && res.data && res.data.message); return; }
					Object.keys(again).forEach(function (k) { if (k.indexOf(part.getAttribute('data-wh-sid') + '|') === 0) { delete again[k]; } });
					photos.forEach(function (p) { delete out[p.place_media_id]; });
					if (typeof reload === 'function') { reload(ids, part.getAttribute('data-wh-sid')); }
				}).catch(function () { fail(); });
		});
		el.addEventListener('change', function (e) {
			var c = e.target.closest('[data-wh-vouch]');
			if (!c) { return; }
			e.stopPropagation();
			String(c.getAttribute('data-wh-vouch') || '').split(',').filter(Boolean).forEach(function (m) {
				if (c.checked) { vouch[m] = true; } else { delete vouch[m]; }
			});
		});
	}

	/* ── photos to sort ── */

	var list = [];
	var open = false;

	function drawList(box) {
		list = list.filter(function (s) { return s.photos.length; });
		box.style.display = list.length ? '' : 'none';
		box.innerHTML = !list.length ? '' : '<button type="button" class="zrcpt-w-sort-head" aria-expanded="' + open + '"><strong>' + esc(word('sort_title', { n: list.length })) + '</strong><span>' + esc(word('sort_sub')) + '</span></button>' +
			(!open ? '' : list.map(function (s) { return '<div class="zrcpt-w-sort-set"><span>' + esc(s.date_display) + '</span>' + setHtml(s) + '</div>'; }).join(''));
	}

	/** Ask for this person's photos to sort, and show them in this box. Nothing to sort, or no answer: the box stays away. */
	function sort(box) {
		if (!box) { return; }
		post('zrcpt_photos_to_sort', {}).then(function (res) {
			list = (res && res.success && res.data && res.data.sets) || [];
			drawList(box);
		}).catch(function () {});
		box.addEventListener('click', function (e) {
			if (e.target.closest('.zrcpt-w-sort-head')) { open = !open; drawList(box); }
		});
		wire(box, function (ids, sid) { // filed: they leave the list; the rest of the set stays to be answered for
			list.forEach(function (s) { if (s.id === sid) { s.photos = s.photos.filter(function (p) { return ids.indexOf(Number(p.place_media_id)) === -1; }); } });
			drawList(box);
		});
	}

	window.ZRCPTHouses = {
		setHtml: setHtml,
		wire: wire,
		vouched: function () { return Object.keys(vouch).map(Number); },
		reset: function () { vouch = {}; out = {}; again = {}; },
		sort: sort
	};
})();
