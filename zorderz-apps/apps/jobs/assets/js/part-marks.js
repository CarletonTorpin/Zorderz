/**
 * Zorderz Jobs - the drawings and notes on an opened Project's photos: an outline on each photo that has some, and "Notes on
 * photos", every note this person may read, each opening its photo.
 *
 * Asked for once the Project is drawn, so opening one never waits for it. The platform decides who sees which drawing and the
 * server who may open the Project (ZJOB_Part_Marks). A photo opened from here, or from the Project's own photos, is drawn on
 * as part of this Project: of() gives the viewer the photo's context, and hears back when a drawing on it changed.
 *
 * A part of the Projects hub (projects.js, PARTS), after the photos.
 *
 * window.ZJOBMarks = { of(photo): what the viewer needs beside the photo itself, {} for one that is not on the opened Project }
 *
 * @package Zorderz\Jobs
 */
(function () {
	'use strict';

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
	}
	function cfg() { return window.zjobProjects || {}; }
	function word(key, plain, value) {
		var w = cfg().words || {};
		var s = typeof w[key] === 'string' && w[key] !== '' ? w[key] : plain;
		return value === undefined ? s : s.replace('%s', String(value));
	}
	function safe(u) { return /^(?:https?:\/\/|\/(?!\/))/i.test(String(u || '')) ? String(u) : ''; }
	function kit() { return (window.ZDZ && window.ZDZ.ui && window.ZDZ.ui.marks) || null; }

	var here = null; // { el, pid, photos: [the Project's photos], marks: { media id: counts }, notes, box }

	function open() { return here && document.contains(here.box) && !here.el.hidden ? here : null; }

	/* Every photo of the Project, each once, in the order they are shown. */
	function photosOf(media) {
		var seen = {}, out = [];
		['linked', 'record', 'near', 'named'].forEach(function (k) {
			(((media || {})[k] || {}).items || []).forEach(function (it) { if (it && it.media_id && !seen[it.media_id]) { seen[it.media_id] = 1; out.push(it); } });
		});
		return out;
	}

	function of(photo) {
		var h = open(), id = photo && parseInt(photo.media_id, 10);
		if (!h || !id || !h.photos.some(function (p) { return p.media_id === id; })) { return {}; }
		var m = h.marks[id] || {}, k = kit();
		return {
			marks_n: m.marks_n || 0, notes_n: m.notes_n || 0, can_mark: !!m.can_mark,
			mark_context: 'project:' + h.pid,
			mark_query: k && k.grantFrom ? k.grantFrom(safe(photo.url)) : null, // a private work photo opens with its own grant, and so do its drawings
			on_marks: function (n, notes, saved) {
				if (here !== h || (!saved && (m.marks_n || 0) === n && (m.notes_n || 0) === notes)) { return; }
				m = h.marks[id] = { marks_n: n, notes_n: notes, can_mark: m.can_mark };
				outline(h);
				ask(h);
			}
		};
	}

	function outline(h) {
		var k = kit();
		if (!k || !k.outline) { return; }
		Array.prototype.forEach.call(h.el.querySelectorAll('.zjobp-shot[data-media]'), function (a) {
			var m = h.marks[a.getAttribute('data-media')];
			if (m) { k.outline(a, m.marks_n | 0, m.notes_n | 0); }
		});
	}

	function list(h) {
		var n = h.notes;
		h.box.hidden = !n.length;
		h.box.innerHTML = !n.length ? '' : '<h4>' + esc(word('photoNotes', 'Notes on photos')) + '</h4><div class="zprj-meta">' + esc(word('photoNotesHint', 'Written on this Project\'s photos. Tap one to see it on its photo.')) + '</div>' +
			'<ul class="zprj-pnotes">' + n.map(function (x, i) {
				var who = [x.mine ? word('photoNoteYou', 'You') : x.name, x.step, x.when, x.unshared ? word('photoNoteAdmin', 'Not shared: you see it as an administrator') : ''].filter(Boolean).join(' \u00b7 ');
				return '<li><button type="button" class="zprj-pnote" data-pnote="' + i + '">' + (safe(x.thumb_url) ? '<img src="' + esc(safe(x.thumb_url)) + '" alt="" loading="lazy" decoding="async">' : '') +
					'<span><span class="zprj-pnote-text">' + esc(x.text) + '</span><span class="zprj-meta">' + esc(who) + '</span></span></button></li>';
			}).join('') + '</ul>' + (h.more > 0 ? '<div class="zprj-meta">' + esc(word('photoNotesMore', '%s more not shown.', h.more)) + '</div>' : '') +
			'<p class="zprj-person-msg" role="status" aria-live="polite"></p>';
	}

	function ask(h) {
		var mine = h.asked = (h.asked || 0) + 1;
		var body = new URLSearchParams();
		body.append('action', 'zjob_photo_marks');
		body.append('nonce', cfg().nonce || '');
		body.append('project_id', h.pid);
		return fetch(cfg().ajaxurl, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) { return r.json(); }).then(function (res) {
			if (here !== h || h.asked !== mine || !res || !res.success) { return; } // another Project is open, or a newer answer is on its way
			h.marks = res.data.photos && !Array.isArray(res.data.photos) ? res.data.photos : {};
			h.notes = res.data.notes || [];
			h.more = parseInt(res.data.more, 10) || 0;
			outline(h);
			list(h);
		}).catch(function () { /* the photos are shown without them */ });
	}

	function openNote(h, i) {
		var n = h.notes[i], at = -1;
		h.photos.forEach(function (p, k) { if (n && p.media_id === n.media_id) { at = k; } });
		if (at === -1 || !window.ZJOBPhotos || !window.ZJOBPhotos.view(h.photos, at)) {
			h.box.querySelector('.zprj-person-msg').textContent = word('photoNoteGone', 'That photo is not on this Project now. Open the Project again.');
		}
	}

	(window.zjobProjectParts = window.zjobProjectParts || []).push({
		name: 'marks',
		place: 'photos',
		html: function (m, ctx) { return m.on && photosOf(ctx.d.media).length ? '<section class="zprj-sec zprj-pnotesec" hidden></section>' : ''; },
		mount: function (el, m, ctx) {
			var box = el.querySelector('.zprj-pnotesec');
			var h = here = { el: el.closest('.zprj-detail') || el, pid: String(ctx.id), photos: photosOf(ctx.d.media), marks: {}, notes: [], more: 0, box: box };
			box.addEventListener('click', function (ev) {
				var b = ev.target.closest ? ev.target.closest('[data-pnote]') : null;
				if (b) { ev.stopPropagation(); openNote(h, parseInt(b.getAttribute('data-pnote'), 10) || 0); }
			});
			ask(h);
		}
	});

	// The photos were read again (one was added or taken off): their outlines and notes too.
	document.addEventListener('zjob_photos_drawn', function (e) {
		var h = open(), d = (e && e.detail) || {};
		if (!h || String(d.id) !== h.pid || !h.el.contains(d.el)) { return; }
		h.photos = photosOf(d.media);
		outline(h);
		ask(h);
	});

	window.ZJOBMarks = { of: of };
})();
