/**
 * Zorderz Receipts - photos of how it looked before the work, in the photo step of the widget.
 *
 * Optional, and shut until somebody opens it: a receipt without them is as it always was. Once open:
 *   - a set that is not on the receipt can be taken as a whole, and the earlier photos of a set that was plainly taken in
 *     two goes (before the work and after it, at least 20 minutes apart) with one tap;
 *   - every photo gets three buttons, After, Before, and Out, so a mixed set is sorted photo by photo;
 *   - photos can be uploaded here.
 * A receipt that is made again keeps the before photos it has until somebody changes them or takes them off.
 *
 * The server decides: every before photo passes the same house check as the others, none of another receipt is taken, and
 * a photo is never both before and after.
 *
 * window.ZRCPTBefore, driven by widget.js: start( host ) once, reset( kept ) for another job, draw(), and what Generate
 * asks for. host: { sets, included, ordered, isIncluded, barred, excluded, cell, changed, send, wireCell, word, esc }.
 *
 * @package Zorderz\Receipts
 */
(function () {
	'use strict';

	var FIRST = 6;                  // sets shown before "more"
	var GAP = 20 * 60 * 1000;       // a pause this long parts a visit in two
	var host = null;
	var st = fresh(0);

	function fresh(kept) {
		return { shown: false, open: false, sets: [], to: {}, uploads: [], all: false, kept: Number(kept) || 0, off: false };
	}

	function el(id) { return document.getElementById(id); }

	function setById(id) {
		return host.sets().filter(function (s) { return s.id === id; })[0] || null;
	}

	/* ── what the widget asks ── */

	/** Where somebody sent this photo: 'after', 'before', or '' for where its set goes. */
	function choice(mid) { return (st.open && st.to[mid]) || ''; }

	function dest(p, home) {
		if (host.barred(p) || host.excluded(p.media_id)) { return 'out'; }
		return choice(p.media_id) || home;
	}

	/** The photos of the before sets, and those of the receipt's sets, that go to one side. */
	function fromSets(sets, home, want) {
		var out = [];
		sets.forEach(function (s) {
			host.ordered(s).forEach(function (p) {
				if (p && p.url && dest(p, home) === want) { out.push(p); }
			});
		});
		return out;
	}

	/** Every before photo of the library, each once. */
	function chosen() {
		if (!st.open) { return []; }
		return fromSets(st.sets.map(setById).filter(Boolean), 'before', 'before').concat(fromSets(host.included(), 'after', 'before'));
	}

	/** Photos of a before set that somebody sent to After: they follow the receipt's own sets. */
	function moved() {
		return st.open ? fromSets(st.sets.map(setById).filter(Boolean), 'before', 'after') : [];
	}

	function ready() { return st.uploads.filter(function (u) { return u.url; }); }

	/** What goes with Generate. Nothing chosen says nothing, so a receipt made again keeps what it has. */
	function payload(fd) {
		var list = st.open ? ready().map(function (u) { return { url: u.url, id: u.id }; }).concat(chosen().map(function (p) {
			return { url: p.url, id: p.attachment_id || 0, library: true };
		})) : [];
		if (list.length) { fd.append('before_photo_data', JSON.stringify(list)); }
		else if (st.off) { fd.append('before_clear', '1'); }
	}

	/* ── choosing ── */

	/** The earlier photos of a set taken in two goes: one pause of 20 minutes or more, at least twice as long as any other. */
	function split(s) {
		var ps = (s.photos || []).map(function (p) {
			return { id: p.media_id, at: Date.parse(String(p.captured_at || '').replace(' ', 'T') + 'Z') };
		}).filter(function (p) { return p.id && !isNaN(p.at); }).sort(function (a, b) { return a.at - b.at; });
		var cut = 0, most = 0, next = 0;
		for (var i = 1; i < ps.length; i++) {
			var g = ps[i].at - ps[i - 1].at;
			if (g > most) { next = most; most = g; cut = i; } else if (g > next) { next = g; }
		}
		if (most < GAP || (next > 0 && most < 2 * next)) { return null; }
		return { before: ps.slice(0, cut).map(function (p) { return p.id; }), after: ps.length - cut };
	}

	function splitOfReceipt() {
		var found = null;
		host.included().forEach(function (s) { found = found || split(s); });
		return found;
	}

	/** Sets that may hold before photos: not on the receipt, not used up, not taken away from this address. Those of this house first. */
	function candidates() {
		var free = host.sets().filter(function (s) {
			return !host.isIncluded(s.id) && s.selectable !== false && s.house_status !== 'off_site' && s.house_status !== 'filed_other';
		});
		function rank(s) { return s.house_status === 'this_house' ? 0 : 1; }
		return free.map(function (s, i) { return { s: s, i: i }; }).sort(function (a, b) { return rank(a.s) - rank(b.s) || a.i - b.i; }).map(function (x) { return x.s; });
	}

	/** Opening takes the likely photos by itself: the next earlier set that is surely of this house, else the earlier photos of this visit. */
	function open() {
		st.open = true;
		st.off = false;
		var sure = candidates().filter(function (s) { return s.house_status === 'this_house'; });
		var latest = host.included().map(function (s) { return String(s.captured_at || ''); }).sort().pop() || '';
		sure = sure.filter(function (s) { return latest && String(s.captured_at || '') < latest; });
		if (sure.length) { st.sets = [sure[0].id]; } else { takeSplit(); }
		host.changed();
	}

	function takeSplit() {
		var two = splitOfReceipt();
		if (two) { two.before.forEach(function (mid) { host.excluded(mid, false); st.to[mid] = 'before'; }); }
	}

	/** One photo to After, Before, or Out. */
	function send(mid, where) {
		host.excluded(mid, where === 'out');
		if (where === 'out') { delete st.to[mid]; } else { st.to[mid] = where; }
		host.changed();
	}

	/* ── on the screen ── */

	function pill(p, home) {
		var now = dest(p, home);
		return '<span class="zrcpt-w-to" role="group" aria-label="' + host.esc(host.word('to_label')) + '">' + ['after', 'before', 'out'].map(function (w) {
			return '<button type="button" class="zrcpt-w-to-b zrcpt-w-to-' + w + '" data-mid="' + host.esc(p.media_id) + '" data-to="' + w + '" aria-pressed="' + (now === w) + '">' + host.esc(host.word('to_' + w)) + '</button>';
		}).join('') + '</span>';
	}

	function button(does, key, vars, cls) {
		return '<button type="button" class="' + (cls || 'zrcpt-wh-btn') + '" data-before="' + does + '">' + host.esc(host.word(key, vars)) + '</button>';
	}

	function strip(photos) {
		return '<span class="zrcpt-w-before-strip">' + photos.slice(0, 5).map(function (p) {
			return '<img src="' + host.esc(p.thumb || p.url) + '" alt="" loading="lazy">';
		}).join('') + (photos.length > 5 ? '<span>+' + (photos.length - 5) + '</span>' : '') + '</span>';
	}

	function option(does, on, title, sub, photos) {
		return '<button type="button" class="zrcpt-w-before-set" data-before="' + host.esc(does) + '" aria-pressed="' + on + '"><span class="zrcpt-w-before-mark" aria-hidden="true">' + (on ? '✓' : '+') + '</span>' +
			'<span class="zrcpt-w-before-what"><strong>' + host.esc(title) + '</strong>' + (sub ? '<span>' + host.esc(sub) + '</span>' : '') + strip(photos) + '</span></button>';
	}

	function shut() {
		var has = st.kept > 0;
		return '<strong class="zrcpt-w-label">' + host.esc(host.word('before_title')) + '</strong>' +
			'<p class="zrcpt-w-hint">' + host.esc(host.word(st.off ? 'before_gone' : has ? 'before_kept' : 'before_sub', { n: st.kept })) + '</p>' +
			'<div class="zrcpt-wh-btns">' + (st.off ? button('keep', 'before_keep') : '') + button('open', has ? 'before_change' : 'before_add') + (has && !st.off ? button('off', 'before_off') : '') + '</div>';
	}

	function drawer() {
		var two = splitOfReceipt();
		var free = candidates();
		var first = st.all ? free : free.filter(function (s, i) { return i < FIRST || st.sets.indexOf(s.id) !== -1; });
		var n = chosen().length + ready().length;
		var html = '<div class="zrcpt-w-before-head"><strong class="zrcpt-w-label">' + host.esc(host.word('before_title')) + '</strong>' + button('shut', 'before_shut') + '</div>' +
			'<p class="zrcpt-w-hint">' + host.esc(host.word(st.kept ? 'before_replace' : 'before_sub', { n: st.kept })) + '</p>';
		if (two) {
			var early = [];
			host.included().forEach(function (s) { (s.photos || []).forEach(function (p) { if (two.before.indexOf(p.media_id) !== -1) { early.push(p); } }); });
			html += option('split', two.before.every(function (m) { return st.to[m] === 'before' && !host.excluded(m); }), host.word('before_split', { n: two.before.length }), host.word('before_split_sub', { n: two.after }), early);
		}
		if (first.length) {
			html += '<p class="zrcpt-w-hint">' + host.esc(host.word('before_sets')) + '</p>' + first.map(function (s) {
				return option('set:' + s.id, st.sets.indexOf(s.id) !== -1, host.word('before_set', { d: s.date_display, n: s.photo_count }), s.by_name ? host.word('taken_by', { name: s.by_name }) : '', s.photos || []);
			}).join('');
			if (first.length < free.length) { html += button('all', 'before_more', { n: free.length - first.length }); }
		}
		st.sets.map(setById).filter(Boolean).forEach(function (s) {
			html += '<div class="zrcpt-w-sess-photos zrcpt-w-sess-photos-lg zrcpt-w-before-grid" data-sid="' + host.esc(s.id) + '">' + host.ordered(s).map(function (p, i) { return host.cell(p, i, 'before'); }).join('') + '</div>';
		});
		html += '<div class="zrcpt-w-dropzone" id="zrcpt-w-before-drop" role="button" tabindex="0"><span class="zrcpt-w-dropzone-text">' + host.esc(host.word('before_upload')) + '</span>' +
			'<input type="file" id="zrcpt-w-before-file" accept="image/*,.heic,.heif" multiple style="display:none;"></div>' +
			'<div class="zrcpt-w-thumbs">' + st.uploads.map(function (u, i) {
				return '<div class="zrcpt-w-thumb' + (u.failed ? ' error' : u.url ? '' : ' loading') + '" title="' + (u.failed ? host.esc(u.failed) : '') + '">' + (u.thumb ? '<img src="' + host.esc(u.thumb) + '" alt="">' : '') +
					(u.url || u.failed ? '<button type="button" class="zrcpt-w-thumb-rm" data-before="drop:' + i + '" aria-label="' + host.esc(host.word('before_remove')) + '">&times;</button>' : '') + '</div>';
			}).join('') + '</div>' +
			(st.uploads.some(function (u) { return u.failed; }) ? '<p class="zrcpt-w-hint">' + host.esc(host.word('before_failed')) + '</p>' : '') +
			'<p class="zrcpt-w-before-sum" role="status">' + host.esc(host.word(n ? 'before_count' : 'before_none', { n: n })) + '</p>';
		return html;
	}

	function draw() {
		var box = el('zrcpt-w-before');
		if (!box || !host) { return; }
		st.sets = st.sets.filter(function (id) { return setById(id) && !host.isIncluded(id); }); // taken onto the receipt since
		box.style.display = st.shown ? '' : 'none';
		box.innerHTML = !st.shown ? '' : st.open ? drawer() : shut();
		if (!st.shown || !st.open) { return; }
		box.querySelectorAll('.zrcpt-w-before-grid').forEach(function (g) { host.wireCell(g, g.getAttribute('data-sid')); });
		var drop = el('zrcpt-w-before-drop');
		var file = el('zrcpt-w-before-file');
		drop.addEventListener('click', function (e) { if (e.target !== file) { file.click(); } });
		drop.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); file.click(); } });
		file.addEventListener('change', function () {
			Array.prototype.slice.call(file.files || []).forEach(upload);
			file.value = '';
		});
	}

	function upload(file) {
		var u = { url: null, id: null, thumb: '', failed: '' };
		var mine = st; // the job this photo is for: after a new lookup its answer has no place here
		st.uploads.push(u);
		host.changed();
		host.send(file).then(function (res) {
			if (res && res.success) {
				u.url = res.data.url;
				u.id = res.data.id;
				u.thumb = res.data.thumbnail || res.data.url;
			} else {
				u.failed = (res && typeof res.data === 'string' && res.data) || host.word('before_failed');
			}
		}).catch(function () { u.failed = host.word('before_failed'); }).then(function () { if (mine === st) { host.changed(); } });
	}

	function onClick(e) {
		var to = e.target.closest('[data-to]');
		var b = to ? null : e.target.closest('[data-before]');
		if (to) { return; } // widget.js answers these, here and in its own sets
		if (!b) { return; }
		var does = b.getAttribute('data-before');
		var arg = does.slice(does.indexOf(':') + 1);
		e.preventDefault();
		if (does === 'open') { open(); return; }
		if (does === 'off') { st.off = true; }
		else if (does === 'keep') { st.off = false; }
		else if (does === 'all') { st.all = true; }
		else if (does === 'shut') { st = Object.assign(fresh(st.kept), { shown: true }); }
		else if (does === 'split') {
			var two = splitOfReceipt();
			var on = two && two.before.every(function (m) { return st.to[m] === 'before'; });
			if (on) { two.before.forEach(function (m) { delete st.to[m]; }); } else { takeSplit(); }
		} else if (does.indexOf('set:') === 0) {
			if (st.sets.indexOf(arg) !== -1) { st.sets = st.sets.filter(function (id) { return id !== arg; }); } else { st.sets.push(arg); }
		} else if (does.indexOf('drop:') === 0) { st.uploads.splice(Number(arg), 1); }
		host.changed();
	}

	window.ZRCPTBefore = {
		start: function (h) {
			host = h;
			var box = el('zrcpt-w-before');
			if (box) { box.addEventListener('click', onClick); }
		},
		/** Another job (or none): nothing chosen. kept: how many before photos its receipt has now. */
		reset: function (shown, kept) { st = fresh(kept); st.shown = !!shown; draw(); },
		draw: draw,
		isOpen: function () { return st.open; },
		choice: choice,
		send: send,
		pill: pill,
		moved: moved,
		chosen: chosen,
		busy: function () { return st.open && st.uploads.some(function (u) { return !u.url && !u.failed; }); },
		payload: payload,
		/** The sets came again from the server under other names: the before sets by their photos, the rest as it was. */
		hold: function () { return st.sets.map(function (id) { var s = setById(id); return s ? s.photos.map(function (p) { return p.media_id; }) : []; }); },
		restore: function (held) {
			st.sets = host.sets().filter(function (s) {
				return held.some(function (mids) { return (s.photos || []).some(function (p) { return mids.indexOf(p.media_id) !== -1; }); });
			}).map(function (s) { return s.id; });
		}
	};
})();
