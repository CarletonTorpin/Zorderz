/**
 * Zorderz Jobs - "Log a repair" (ZJOB_Part_Repair, ZJOB_Repair_Log): the button over the Projects list and its sheet, a logged
 * repair's line on its card, and its section when it is opened.
 *
 * THE SHEET. The person's photos of today, in visits: tap a visit for all of it, or one photo to pick it or leave it out.
 * Half a second after the last tap the server is asked which houses near them the business has worked at, and says them by
 * their street. Then what was repaired and what was done. "Type it instead" asks for the customer, the street, and what
 * needs fixing. The server checks every choice again.
 *
 * NOTHING IS LOST. What was picked and typed stays until it is saved: a closed sheet opens with it again, and both ways share
 * the same boxes. An answer about photos that are no longer the picked ones is dropped. The same words sent a second time
 * carry the same token, so the server makes one repair of them.
 *
 * @package Zorderz\Jobs
 */
(function () {
	'use strict';

	function cfg() { return window.zjobProjects || {}; }
	function word(k, plain) { var w = cfg().words || {}; return typeof w[k] === 'string' && w[k] !== '' ? w[k] : plain; }
	function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
	function kit() { return (window.ZDZ && window.ZDZ.ui) || null; }
	function safe(u) { return /^(?:https?:\/\/|\/(?!\/))/i.test(String(u || '')) ? String(u) : ''; }

	/* Resolves to the answer's data; fails with the server's words. */
	function ask(action, data, plain) {
		var body = new URLSearchParams();
		body.append('action', action);
		body.append('nonce', cfg().nonce || '');
		Object.keys(data || {}).forEach(function (k) { body.append(k, data[k]); });
		return fetch(cfg().ajaxurl, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) { return r.json(); }).catch(function () { return null; }).then(function (res) {
			if (res && res.success) { return res.data || {}; }
			throw new Error((res && res.data && res.data.message) || plain);
		});
	}

	/* "10:05" of a local wall clock, as the business writes it. */
	function clock(at) {
		var m = /[ T](\d{2}):(\d{2})/.exec(String(at || ''));
		if (!m) { return ''; }
		var own = (window.zdzData && window.zdzData.l10n) || {};
		var o = { hour: 'numeric', minute: '2-digit' };
		if (typeof own.hour12 === 'boolean') { o.hour12 = own.hour12; }
		try { return new Date(2000, 0, 1, +m[1], +m[2]).toLocaleTimeString(undefined, o); } catch (e) { return m[1] + ':' + m[2]; }
	}

	/* Metres, in the units the business reads. */
	function far(m) {
		var k = window.ZDZ || {};
		var own = (window.zdzData && window.zdzData.l10n) || {};
		var metric = typeof k.units === 'function' ? k.units() === 'metric' : own.units === 'metric';
		return metric ? Math.round(m) + ' m' : Math.round(m * 3.28084) + ' ft';
	}

	/* ---- what is being logged -------------------------------------------- */
	var D = null; // what was picked and typed: it outlives its sheet
	var S = null; // the open sheet

	function fresh() {
		return { way: 'photos', state: '', trouble: '', photos: [], visits: [], products: [], work: [], max: 6, picked: {}, houses: null, more: 0, fix: '',
			house: '', none: false, product: '', did: {}, f: { street: '', customer: '', what: '', note: '' }, busy: false, msg: '', timer: 0, sent: '', token: '' };
	}
	function ids() { return Object.keys(D.picked).filter(function (k) { return D.picked[k]; }).map(Number); }
	function photo(id) { return D.photos.filter(function (p) { return p.media_id === id; })[0] || null; }
	function freeOf(v) { return (v.media_ids || []).filter(function (id) { var p = photo(id); return p && !p.on; }); }
	function typing() { return Array.isArray(D.houses) && (D.none || !D.house); } // is the street typed?
	function touched() { return ids().length > 0 || D.product !== '' || Object.keys(D.did).some(function (k) { return D.did[k]; }) || Object.keys(D.f).some(function (k) { return D.f[k].trim() !== ''; }); }

	/* ---- drawing --------------------------------------------------------- */
	function head(n, plain) { return '<h4>' + esc(word(n, plain)) + '</h4>'; }
	function say(text) { return text ? '<p class="zprj-meta">' + esc(text) + '</p>' : ''; }
	function box(name, label, max, more) {
		return '<label class="zprj-rep-l"><span>' + esc(label) + (more ? ' <span class="zprj-meta">' + esc(more) + '</span>' : '') + '</span><input type="text" class="zprj-in" data-rep-f="' + name + '" maxlength="' + max + '" autocomplete="off" value="' + esc(D.f[name]) + '"></label>';
	}
	function area(label) {
		return '<label class="zprj-rep-l"><span>' + esc(label) + '</span><textarea class="zprj-in" data-rep-f="what" rows="3" maxlength="600">' + esc(D.f.what) + '</textarea></label>';
	}
	function pick(kind, value, on, inner, radio, cls) {
		return '<button type="button" class="' + cls + (on ? ' is-on' : '') + '" data-rep="' + kind + '" data-v="' + esc(value) + '"' + (radio ? ' role="radio" aria-checked="' : ' aria-pressed="') + (on ? 'true' : 'false') + '">' + inner + '</button>';
	}

	function photosHtml() {
		var html = '<section class="zprj-sec">' + head('repStep1', '1. Your photos of today') + say(word('repStep1Say', 'Tap a visit to pick all of it, or a photo to pick it or leave it out. Up to %d.').replace('%d', D.max));
		D.visits.forEach(function (v, i) {
			var from = clock(v.from), to = clock(v.to);
			html += '<button type="button" class="zprj-btn zprj-rep-visit" data-rep="visit" data-v="' + i + '"' + (freeOf(v).length ? '' : ' disabled') + '>' + esc(from + (to !== from ? ' \u2013 ' + to : '') + ' \u00b7 ' + word('repPhotos', 'Photos: %d').replace('%d', (v.media_ids || []).length)) + '</button><div class="zprj-rep-grid">' +
				(v.media_ids || []).map(function (id) {
					var p = photo(id);
					if (!p) { return ''; }
					var on = !!D.picked[id], pic = safe(p.thumb);
					var why = p.on ? word('repOn', 'Already on %s').replace('%s', p.on) : (p.fix === 'none' ? word('repNoPlace', 'No location') : (p.fix === 'vague' ? word('repVague', 'Location vague') : ''));
					return '<button type="button" class="zprj-rep-photo' + (on ? ' is-on' : '') + '" data-rep="photo" data-v="' + id + '"' + (p.on ? ' disabled' : '') + ' aria-pressed="' + (on ? 'true' : 'false') + '" aria-label="' + esc(word('repPhotoAt', 'Photo at %s').replace('%s', clock(p.at)) + (why ? ', ' + why : '')) + '">' +
						(pic ? '<img src="' + esc(pic) + '" alt="" loading="lazy" decoding="async">' : '<span class="zprj-rep-nopic">' + esc(clock(p.at)) + '</span>') +
						(why ? '<span class="zprj-rep-tag">' + esc(why) + '</span>' : '') + '</button>';
				}).join('') + '</div>';
		});
		return html + '<p class="zprj-meta" aria-live="polite" data-rep-count>' + esc(word('repPicked', 'Picked: %d').replace('%d', ids().length)) + '</p></section>';
	}

	function houseHtml() {
		var html = '<section class="zprj-sec">' + head('repStep2', '2. The house');
		if (!ids().length) { return html + say(word('repPickFirst', 'Pick photos first: where they were taken finds the house.')) + '</section>'; }
		if (D.houses === 'busy') { return html + '<p class="zprj-meta" role="status">' + esc(word('repNear', 'Looking near your photos.')) + '</p></section>'; }
		if (!Array.isArray(D.houses)) { return html + '<button type="button" class="zprj-btn" data-rep="find" data-v="">' + esc(word('repFind', 'Find the house')) + '</button></section>'; }
		var typed = typing();
		var none = D.more ? word('repNoHouse2', 'No house you have worked at and may see is near these photos') : word('repNoHouse', 'No house you have worked at is near these photos');
		var fix = { good: word('repGood', 'The location of your photos is good.'), vague: word('repTooVague', 'The location of your photos is too vague to be sure.'), unknown: word('repUnknown', 'Your photos have a location, but not how exact it is.'), none: word('repNone', 'Your photos have no location, so type the street.') }[D.fix] || '';
		html += say(fix) + '<div class="zprj-rep-houses" role="radiogroup" aria-label="' + esc(word('repStep2', '2. The house')) + '">' + D.houses.map(function (h) {
			return pick('house', h.key, !typed && D.house === h.key, '<strong>' + esc(h.street) + '</strong><span class="zprj-meta">' + esc((h.verdict === 'match' ? word('repWorked', 'You have worked here') : word('repWorkedBy', 'You have worked near here')) + ' \u00b7 ' + word('repFrom', '%s from your photos').replace('%s', far(h.distance_m))) + '</span>', true, 'zprj-rep-house');
		}).join('') + pick('none', '', typed, '<strong>' + esc(D.houses.length ? word('repOther', 'None of these') : word('repTypeIt', 'Type the street')) + '</strong><span class="zprj-meta">' + esc(D.houses.length ? word('repOtherSay', 'Type the street and the customer\'s name') : none) + '</span>', true, 'zprj-rep-house') + '</div>';
		return html + (typed ? box('street', word('repStreet', 'Street'), 200) : '') + box('customer', word('repCustomer', 'Customer\'s name'), 120, typed ? '' : word('repOptional', '(optional)')) + '</section>';
	}

	function chips(kind, list, on, radio, label) {
		return '<div class="zprj-rep-chips" role="' + (radio ? 'radiogroup' : 'group') + '" aria-label="' + esc(label) + '">' + list.map(function (x) { return pick(kind, x.slug, on(x.slug), esc(x.label), radio, 'zprj-btn zprj-rep-chip'); }).join('') + '</div>';
	}
	function whatHtml() {
		return '<section class="zprj-sec">' + head('repStep3', '3. What you repaired') +
			(D.products.length ? chips('product', D.products, function (s) { return s === D.product; }, true, word('repStep3', '3. What you repaired')) : area(word('repFix', 'What needs fixing'))) +
			(D.work.length ? head('repDid', 'What you did') + chips('did', D.work, function (s) { return !!D.did[s]; }, false, word('repDid', 'What you did')) : '') +
			box('note', word('repNote', 'A note, one line (optional)'), 200) + '</section>';
	}

	var PARTS = { house: houseHtml, what: whatHtml };

	/* The picked photos marked where they stand: their pictures are not fetched again. */
	function markPhotos() {
		if (!S) { return; }
		Array.prototype.forEach.call(S.body.querySelectorAll('[data-rep="photo"]'), function (b) {
			var on = !!D.picked[b.getAttribute('data-v')];
			b.classList.toggle('is-on', on);
			b.setAttribute('aria-pressed', on ? 'true' : 'false');
		});
		var n = S.body.querySelector('[data-rep-count]');
		if (n) { n.textContent = word('repPicked', 'Picked: %d').replace('%d', ids().length); }
	}

	/* Draw one part again; the button that was pressed keeps its place. */
	function draw(part) {
		var at = S && S.body.querySelector('[data-rep-part="' + part + '"]');
		if (!at) { return; }
		var act = document.activeElement, key = act && at.contains(act) && act.getAttribute('data-rep') ? [act.getAttribute('data-rep'), act.getAttribute('data-v')] : null;
		at.innerHTML = PARTS[part]();
		var back = key ? at.querySelector('[data-rep="' + key[0] + '"][data-v="' + key[1] + '"]') : null;
		if (back) { back.focus(); }
	}
	function tell(text) {
		D.msg = text || '';
		var at = S && S.body.querySelector('[data-rep-msg]');
		if (at) { at.textContent = D.msg; }
	}
	function busy(on) {
		D.busy = on;
		var b = S && S.body.querySelector('[data-rep="save"]');
		if (b) { b.disabled = on; }
	}

	function drawAll() {
		if (!S) { return; }
		var other = '<button type="button" class="zprj-btn zprj-btn-ghost" data-rep="way" data-v="' + (D.way === 'typed' ? 'photos' : 'typed') + '">' + esc(D.way === 'typed' ? word('repFromPhotos', 'From my photos') : word('repTyped', 'Type it instead')) + '</button>';
		var save = '<div class="zprj-actions"><button type="button" class="zprj-btn zprj-btn-primary" data-rep="save"' + (D.busy ? ' disabled' : '') + '>' + esc(word('repSave', 'Save the repair')) + '</button>' + other + '</div>';
		var html = say(word('repHead', 'It becomes a project of yours.'));
		if (S.again) { html += '<div class="zprj-actions"><span class="zprj-meta">' + esc(word('repKept', 'What you picked and typed before is still here.')) + '</span><button type="button" class="zprj-btn zprj-btn-ghost" data-rep="fresh">' + esc(word('repFresh', 'Start again')) + '</button></div>'; }
		if (D.way === 'typed') {
			html += box('customer', word('repCustomer', 'Customer\'s name'), 120) + box('street', word('repAddress', 'Street address'), 200) + area(word('repFix', 'What needs fixing')) + save;
		} else if (D.state === 'read' && D.photos.length) {
			html += '' + photosHtml() + '<div data-rep-part="house">' + houseHtml() + '</div><div data-rep-part="what">' + whatHtml() + '</div>' + save;
		} else {
			html += '<p class="zprj-empty" role="status">' + esc(D.state === 'read' ? word('repNoPhotos', 'No photos from you today yet. Take them with the camera first, then come back here.') : (D.state === 'failed' ? D.trouble : word('repLooking', 'Finding your photos.'))) + '</p><div class="zprj-actions">' + other + '</div>';
		}
		S.body.innerHTML = '<div class="zprj zprj-rep">' + html + '<div class="zprj-msg" role="status" aria-live="polite" data-rep-msg>' + esc(D.msg) + '</div></div>';
	}

	/* ---- asking ---------------------------------------------------------- */
	function readPhotos() {
		var me = D;
		D.state = 'busy';
		ask('zjob_repair_photos', {}, word('repUnread', 'That could not be read just now. Try again.')).then(function (d) {
			if (D !== me) { return; }
			['photos', 'visits', 'products', 'work'].forEach(function (k) { D[k] = Array.isArray(d[k]) ? d[k] : []; });
			D.max = d.max || 6;
			D.state = 'read';
			var had = ids().length;
			ids().forEach(function (id) { var p = photo(id); if (!p || p.on) { delete D.picked[id]; } }); // gone, or on a repair by now
			if (ids().length !== had) { D.houses = null; D.house = ''; if (ids().length) { find(); } }
			if (D.way === 'photos') { drawAll(); }
		}).catch(function (e) {
			if (D !== me) { return; }
			D.state = 'failed'; D.trouble = e.message;
			if (D.way === 'photos') { drawAll(); }
		});
	}

	function find() {
		window.clearTimeout(D.timer);
		if (!ids().length) { return; }
		var me = D, asked = ids().join(',');
		D.houses = 'busy';
		draw('house');
		ask('zjob_repair_houses', { media_ids: asked }, word('repUnread', 'That could not be read just now. Try again.')).then(function (d) {
			if (D !== me || ids().join(',') !== asked) { return; } // other photos by now: their own answer is on its way
			D.houses = Array.isArray(d.houses) ? d.houses : [];
			D.more = d.more || 0; D.fix = d.fix || '';
			D.none = false;
			D.house = D.houses.length && D.houses[0].verdict === 'match' && !D.f.street.trim() ? D.houses[0].key : '';
			draw('house');
		}).catch(function (e) {
			if (D !== me || ids().join(',') !== asked) { return; }
			D.houses = null;
			draw('house');
			tell(e.message);
		});
	}

	function picksChanged() {
		window.clearTimeout(D.timer);
		D.houses = null; D.house = ''; D.none = false;
		if (ids().length) { D.houses = 'busy'; D.timer = window.setTimeout(find, 500); }
		tell('');
		markPhotos();
		draw('house');
	}

	/* What is still missing, in words, or ''. */
	function missing(did) {
		var f = D.f;
		if (D.way === 'typed') { return f.customer.trim() && f.street.trim() && f.what.trim() ? '' : word('repNeedAll', 'Say whose house it is, its street address, and what needs fixing.'); }
		if (!ids().length) { return word('repNeedPhoto', 'Pick at least one of your photos.'); }
		if (!Array.isArray(D.houses)) { return word('repNeedHouse', 'Wait until the house was looked for, or tap Find the house.'); }
		if (typing() && !f.street.trim()) { return word('repNeedStreet', 'Type the street, or pick a house.'); }
		if (typing() && !f.customer.trim()) { return word('repNeedName', 'Type the customer\'s name, as they give it to you.'); }
		if (D.products.length && !D.product) { return word('repNeedWhat', 'Tap what you repaired.'); }
		if (D.work.length && !did.length) { return word('repNeedDid', 'Tap what you did.'); }
		return !D.products.length && !D.work.length && !f.what.trim() ? word('repNeedSay', 'Say what you repaired.') : '';
	}

	function save() {
		if (D.busy) { return; }
		var did = D.work.filter(function (w) { return D.did[w.slug]; }).map(function (w) { return w.slug; });
		var miss = missing(did);
		if (miss) { tell(miss); return; }
		var f = D.f, me = D;
		var data = D.way === 'typed' ? { customer: f.customer, street: f.street, what: f.what } : {
			photos: 1, media_ids: ids().join(','), house: typing() ? '' : D.house, street: typing() ? f.street : '', customer: f.customer,
			product: D.products.length ? D.product : '', work: did.join(','), what: D.products.length ? '' : f.what, note: f.note
		};
		var sent = JSON.stringify(data);
		if (sent !== D.sent) { D.sent = sent; D.token = (Date.now().toString(36) + Math.random().toString(36).replace(/[^a-z0-9]/g, '') + 'zzzzzzzz').slice(0, 20); }
		data.token = D.token;
		busy(true);
		tell(word('repSaving', 'Saving.'));
		ask('zjob_log_repair', data, word('repFailed', 'The repair could not be saved. Try again.')).then(function (r) {
			var here = S && D === me ? S : null;
			if (D === me) { D = null; }
			if (here) { S = null; here.close(); }
			if (kit() && kit().toast) { kit().toast(r.joined ? word('repSavedHome', 'Saved, with this home\'s history.') : word('repSaved', 'Saved.')); }
			if (window.ZJOBProjects) { window.ZJOBProjects.refresh(''); }
			if (here && r.project_id) { document.dispatchEvent(new CustomEvent('zdz_app_launch', { detail: { appId: 'projects', options: { project_id: r.project_id } } })); }
		}).catch(function (e) {
			if (D !== me) { return; }
			busy(false);
			tell(e.message);
		});
	}

	/* ---- the sheet ------------------------------------------------------- */
	function press(b) {
		var kind = b.getAttribute('data-rep'), v = b.getAttribute('data-v') || '';
		if (D.busy) { return; } // what is on its way is not changed under it
		if (kind === 'photo') {
			var id = parseInt(v, 10);
			if (!D.picked[id] && ids().length >= D.max) { tell(word('repStep1Say', 'Tap a visit to pick all of it, or a photo to pick it or leave it out. Up to %d.').replace('%d', D.max)); return; }
			if (D.picked[id]) { delete D.picked[id]; } else { D.picked[id] = true; }
			picksChanged();
		} else if (kind === 'visit') {
			D.picked = {};
			freeOf(D.visits[parseInt(v, 10)] || {}).slice(0, D.max).forEach(function (one) { D.picked[one] = true; });
			picksChanged();
		} else if (kind === 'find') { tell(''); find(); } else if (kind === 'house') { D.house = v; D.none = false; draw('house'); } else if (kind === 'none') { D.none = true; draw('house'); } else if (kind === 'product') { D.product = v; draw('what'); } else if (kind === 'did') { D.did[v] = !D.did[v]; draw('what'); } else if (kind === 'way') {
			D.way = v; tell(''); drawAll();
			if (v === 'photos' && (D.state === '' || D.state === 'failed')) { readPhotos(); drawAll(); }
		} else if (kind === 'fresh') { window.clearTimeout(D.timer); D = fresh(); S.again = false; readPhotos(); drawAll(); } else if (kind === 'save') { save(); }
	}

	function open() {
		if (!cfg().canRepair || !kit() || typeof kit().sheet !== 'function') { return; }
		var again = !!D && touched();
		if (!D) { D = fresh(); }
		var me = kit().sheet({ title: word('repLog', 'Log a repair'), body: '<div class="zprj zprj-rep"></div>', saves: true, onClose: function () { if (S === me) { S = null; } } });
		S = me;
		S.again = again;
		S.body.addEventListener('click', function (e) {
			var b = S === me && D ? e.target.closest('[data-rep]') : null;
			if (b && !b.disabled) { press(b); }
		});
		S.body.addEventListener('input', function (e) {
			var k = D && e.target.getAttribute('data-rep-f');
			if (k) { D.f[k] = String(e.target.value || ''); }
		});
		if (!D.busy && D.state !== 'busy') { readPhotos(); }
		drawAll();
	}

	/* The button over the list, once for each time the hub is drawn. */
	function start() {
		var bar = document.querySelector('#zjob-projects .zprj-bar');
		if (!bar || !cfg().canRepair || cfg().readOnly || bar.querySelector('.zprj-rep-open')) { return; }
		var b = document.createElement('button');
		b.setAttribute('type', 'button');
		b.className = 'zprj-btn zprj-tool zprj-rep-open';
		b.textContent = word('repLog', 'Log a repair');
		b.addEventListener('click', function (e) { e.stopPropagation(); open(); });
		bar.appendChild(b);
	}
	document.addEventListener('zdz_widgets_rendered', start);
	document.addEventListener('DOMContentLoaded', start);
	start();

	/* ---- on its card and in its Project ---------------------------------- */
	(window.zjobProjectParts = window.zjobProjectParts || []).push({
		name: 'repair',
		place: 'head',
		card: function (d, row, ctx) { return d && d.line ? '<span class="zprj-meta zprj-rep-line">' + ctx.esc(d.line) + '</span>' : ''; },
		html: function (d, ctx) {
			if (!d) { return ''; }
			var w = ctx.word, e = ctx.esc;
			var html = '<h4>' + e(w('repTitle', 'Repair')) + '</h4>' + (d.did ? '<strong>' + e(d.did) + '</strong>' : '') + (d.said ? '<p class="zprj-rep-said">' + e(d.said) + '</p>' : '') + (d.name ? '<div>' + e(d.name) + '</div>' : '') +
				'<div class="zprj-meta">' + e([d.by ? w('repBy', 'Repaired by %1$s, %2$s').replace('%1$s', d.by).replace('%2$s', d.day) : d.day, d.joined ? w('repWith', 'With this home\'s history.') : [w('repAlone', 'On a card of its own.'), d.why].filter(Boolean).join(' ')].filter(Boolean).join(' \u00b7 ')) + '</div>';
			if (d.can_join && !ctx.readOnly) {
				html += (d.homes || []).length ? '<div class="zprj-rep-l"><span>' + e(w('repJoin', 'Join it to a home')) + '</span><div class="zprj-rep-houses">' + d.homes.map(function (h) {
					return '<button type="button" class="zprj-rep-house" data-rep-join="' + e(h.id) + '"><strong>' + e(h.street) + '</strong><span class="zprj-meta">' + e(h.about) + '</span></button>';
				}).join('') + '</div></div>' : '<div class="zprj-meta">' + e(w('repJoinNone', 'No home with this street, or near its photos, to join it to.')) + '</div>';
				html += '<div class="zprj-msg" role="status" aria-live="polite" data-rep-say></div>';
			}
			return '<section class="zprj-sec zprj-rep-sec">' + html + '</section>';
		},
		mount: function (el, d, ctx) {
			var going = false;
			el.addEventListener('click', function (ev) {
				var b = ev.target.closest('[data-rep-join]');
				if (!b) { return; }
				ev.stopPropagation();
				if (going) { return; }
				going = true;
				var line = el.querySelector('[data-rep-say]');
				line.textContent = ctx.word('repJoining', 'Joining.');
				ctx.post('zjob_repair_join', { project_id: ctx.id, to: b.getAttribute('data-rep-join') }).then(function (res) {
					if (res && res.success) { ctx.refresh(); if (ctx.reload) { ctx.reload(); } return; } // the list may show other cards now
					going = false;
					line.textContent = (res && res.data && res.data.message) || ctx.word('homeFailed', 'That did not work. Try again.');
				});
			});
		}
	});
})();
