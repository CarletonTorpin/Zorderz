/**
 * Zorderz Jobs - "Recent activity" over the Projects list (ZJOB_Part_Activity): a sheet with what was added last, who added it
 * and when, and the Project each is of. A photo opens in Media's viewer and turns the pages of the photos in the list; a
 * document opens by its link; a Project opens in the hub. Whoever sees everybody's may choose one person.
 *
 * An answer for a person who is no longer chosen, or for a sheet that was closed, is dropped.
 *
 * @package Zorderz\Jobs
 */
(function () {
	'use strict';

	function cfg() { return window.zjobProjects || {}; }
	function word(k, plain) { var w = cfg().words || {}; return typeof w[k] === 'string' && w[k] !== '' ? w[k] : plain; }
	function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
	function safe(u) { return /^(?:https?:\/\/|\/(?!\/))/i.test(String(u || '')) ? String(u) : ''; }

	function post(action, data) {
		var body = new URLSearchParams();
		body.append('action', action);
		body.append('nonce', cfg().nonce || '');
		Object.keys(data || {}).forEach(function (k) { body.append(k, data[k]); });
		return fetch(cfg().ajaxurl, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) { return r.json(); }).catch(function () { return null; });
	}

	/* Local wall clock, as it is kept: "14 Oct, 10:05", by the business's clock where the page knows it. */
	function when(at) {
		var m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(String(at || ''));
		if (!m || m[1] === '0000') { return ''; }
		var own = (window.zdzData && window.zdzData.l10n) || {};
		var o = { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' };
		if (typeof own.hour12 === 'boolean') { o.hour12 = own.hour12; }
		try { return new Date(+m[1], +m[2] - 1, +m[3], +m[4], +m[5]).toLocaleString(undefined, o); } catch (e) { return m[0]; }
	}

	var S = null; // the open sheet: { sheet, items, people, who, title, more, asked }

	function row(it, i) {
		var pic = safe(it.thumb_url);
		var name = it.title || (it.doc ? word('actDoc', 'Document') : word('actPhoto', 'Photo'));
		var meta = [it.photographer, it.app, when(it.captured_at)].filter(Boolean).join(' \u00b7 ');
		var shot = it.doc || !pic ? '<span class="zprj-act-doc"><i data-lucide="' + (it.doc ? 'file-text' : 'image') + '"></i></span>' : '<img src="' + esc(pic) + '" alt="" loading="lazy" decoding="async">';
		return '<li class="zprj-act-row">' +
			(safe(it.url) ? '<a class="zprj-act-pic" href="' + esc(safe(it.url)) + '" target="_blank" rel="noopener"' + (it.doc ? '' : ' data-act-photo="' + i + '"') + ' aria-label="' + esc([name, meta].filter(Boolean).join(', ')) + '">' + shot + '</a>' : '<span class="zprj-act-pic">' + shot + '</span>') +
			'<div class="zprj-act-main"><strong>' + esc(name) + '</strong><span class="zprj-meta">' + esc(meta) + '</span>' +
			(it.projects || []).map(function (p) { return '<button type="button" class="zprj-btn zprj-btn-ghost" data-act-project="' + esc(p.id) + '">' + esc([p.street, p.code].filter(Boolean).join(' \u00b7 ')) + '</button>'; }).join('') + '</div></li>';
	}

	function draw() {
		var html = '';
		if (S.people.length) {
			html += '<label class="zprj-act-who">' + esc(word('actWho', 'Show')) + ' <select class="zprj-kind" data-act-who><option value="0">' + esc(word('actAll', 'Everyone')) + '</option>' + S.people.map(function (p) {
				return '<option value="' + (parseInt(p.id, 10) || 0) + '"' + (p.id === S.who ? ' selected' : '') + '>' + esc(p.name) + ' (' + (parseInt(p.n, 10) || 0) + ')</option>';
			}).join('') + '</select></label>';
		} else { html += '<p class="zprj-meta">' + esc(S.title) + '</p>'; }
		html += S.items.length ? '<ul class="zprj-act">' + S.items.map(row).join('') + '</ul>' : '<p class="zprj-empty">' + esc(word('actNone', 'Nothing has been added yet.')) + '</p>';
		if (S.more) { html += '<button type="button" class="zprj-btn" data-act-more>' + esc(word('actMore', 'Show more')) + '</button>'; }
		S.sheet.body.innerHTML = '<div class="zprj zprj-act-sheet">' + html + '<div class="zprj-msg" role="status" aria-live="polite" data-act-msg></div></div>';
		var sel = S.sheet.body.querySelector('[data-act-who]');
		if (sel) { sel.addEventListener('change', function () { load(parseInt(sel.value, 10) || 0, false); }); }
		if (window.lucide && window.lucide.createIcons) { try { window.lucide.createIcons(); } catch (e) { /* the rows stand */ } }
	}

	function load(who, more) {
		var me = S, mine = ++S.asked;
		post('zjob_recent_activity', { user: who, offset: more ? S.items.length : 0 }).then(function (res) {
			if (S !== me || mine !== me.asked) { return; }
			var d = res && res.success ? res.data : null;
			if (!d) {
				var say = me.sheet.body.querySelector('[data-act-msg]');
				var text = (res && res.data && res.data.message) || word('actFail', 'That could not be read just now. Try again.');
				if (say) { say.textContent = text; } else { me.sheet.body.innerHTML = '<div class="zprj zprj-act-sheet"><div class="zprj-msg" role="alert" data-act-msg>' + esc(text) + '</div></div>'; }
				return;
			}
			var had = {};
			(more ? me.items : []).forEach(function (it) { had[it.media_id] = true; });
			me.items = (more ? me.items : []).concat((d.items || []).filter(function (it) { return !had[it.media_id]; }));
			me.people = d.people || []; me.who = d.who || 0; me.title = d.title || ''; me.more = !!d.more;
			draw();
		});
	}

	function open() {
		var ui = window.ZDZ && window.ZDZ.ui;
		if (!ui || typeof ui.sheet !== 'function') { return; }
		S = { items: [], people: [], who: 0, title: '', more: false, asked: 0, sheet: null };
		var me = S;
		me.sheet = ui.sheet({ title: word('actOpen', 'Recent activity'), body: '<div class="zprj zprj-act-sheet"><p class="zprj-empty">' + esc(word('actLoad', 'Loading.')) + '</p></div>', onClose: function () { if (S === me) { S = null; } } });
		me.sheet.body.addEventListener('click', function (e) {
			var p = e.target.closest('[data-act-project]');
			if (p) {
				me.sheet.close();
				document.dispatchEvent(new CustomEvent('zdz_app_launch', { detail: { appId: 'projects', options: { project_id: p.getAttribute('data-act-project') } } }));
				return;
			}
			var a = e.target.closest('[data-act-photo]');
			if (a && window.ZJOBPhotos && typeof window.ZJOBPhotos.view === 'function') {
				var photos = me.items.filter(function (it) { return !it.doc; });
				if (window.ZJOBPhotos.view(photos, photos.indexOf(me.items[parseInt(a.getAttribute('data-act-photo'), 10)]))) { e.preventDefault(); }
				return;
			}
			if (e.target.closest('[data-act-more]')) { load(me.who, true); }
		});
		load(0, false);
	}

	/* The button over the list, once for each time the hub is drawn. */
	function start() {
		var bar = document.querySelector('#zjob-projects .zprj-bar');
		if (!bar || cfg().readOnly || bar.querySelector('.zprj-act-open')) { return; }
		var b = document.createElement('button');
		b.setAttribute('type', 'button');
		b.className = 'zprj-btn zprj-tool zprj-act-open';
		b.textContent = word('actOpen', 'Recent activity');
		b.addEventListener('click', function (e) { e.stopPropagation(); open(); });
		bar.appendChild(b);
	}

	document.addEventListener('zdz_widgets_rendered', start);
	document.addEventListener('DOMContentLoaded', start);
	start();
})();
