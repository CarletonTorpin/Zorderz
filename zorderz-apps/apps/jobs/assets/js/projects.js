/**
 * Zorderz Jobs - the Projects hub.
 *
 * Mine first, then everything the person may see; each card with where the Project stands, its kinds of work, the jobs
 * done, who sold it, its last activity and its install chip (the date the install-date
 * resolver prints, or "Unscheduled" / "Unknown" - never a raw date). Tapping a card opens the Project: where it
 * stands, its jobs, its people, what its estimates say in words (their notes and what the salesperson wrote or said,
 * whole) and its material orders, with only the buttons the server said this person may use
 * (it checks every action again). /?zprj=<id>[&at=orders|next] opens a Project straight away, and so does any other
 * app: openApp('projects', { project_id: id, at: 'orders' or 'next' }), or { side: 'marketing' }. The list and an opened Project are read again
 * when the app comes back to the front and when a visit is booked, moved or cancelled.
 *
 * SECTIONS. The server sorts the list: sold and in progress, open quotes, finished lately, older; each with how many it has
 * and its first cards. "Show more" asks for the next ones of that section alone. Kind and Stage narrow the list, each
 * there only where it has something to choose from. The search shows what is on the page at once and then asks the server,
 * which looks in every Project this person may open, whatever is on the page; an answer to words typed before is dropped.
 *
 * FOLLOW UP. A card says where its quote stands with the customer, in Estimates' own words, and the Follow up button
 * asks the server for only those somebody has to get back to now. Neither is there when Estimates says nothing.
 *
 * Material orders and the materials desk are project-orders.js (window.ZJOBProjectOrders), on the page before this file.
 *
 * THE MARKETING SIDE. Where the page has the switch, Marketing puts everything of the customers away and hands
 * window.ZJOBMarketing its place (marketing.js); which side a person used last is remembered in their own browser.
 *
 * PARTS. A subject of its own ("people", "sold", "billing") has a script of its own, assets/js/part-<name>.js, which is
 * on the page before this one and adds itself:
 *
 *     (window.zjobProjectParts = window.zjobProjectParts || []).push({
 *         name: 'people',                      // what the server calls it: its data is d.parts.people
 *         place: 'jobs',                       // it stands after: head | next | jobs | people | notes | home | billing | said | orders | photos
 *         instead: 'people',                   // optional: a section of this file it takes the place of (jobs | people | home | billing | said)
 *         html: function (data, ctx) {},       // its markup, or '' for nothing; ctx = { id, project, d, readOnly, esc, word, post, refresh, open }
 *         mount: function (el, data, ctx) {},  // optional: el is its own holder, drawn and on the page
 *         card: function (data, row, ctx) {}   // optional: a line on its card in the list (markup)
 *     });
 *
 * A part draws in its own holder, <div class="zprj-part" data-part="people">, listens for presses there only (and stops
 * them), and asks ctx.refresh() to read the Project again. One that throws is left out; the rest is drawn. While a press is
 * on its way it puts data-busy on what it drew: the Project is then not drawn again under it. The same while somebody is
 * filling a form in it. A Project the person has left is not opened again.
 *
 * PLACES FOR OTHERS. An opened Project has four holders, <div class="zprj-slot" data-slot="ask|next|notes|photos">. Its
 * photos are drawn by photos.js, its notes by the Notes app when that is on the page. Once it is drawn the event
 * `zjob_project_drawn` { el, projectId, data } is fired on document, for whatever else belongs on it. Such a script
 * asks window.ZJOBProjects.refresh(id) to read that Project again, quietly.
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

	function post(action, data) {
		var body = new URLSearchParams();
		body.append('action', action);
		body.append('nonce', cfg().nonce || '');
		Object.keys(data || {}).forEach(function (k) { body.append(k, data[k] == null ? '' : data[k]); });
		return fetch(cfg().ajaxurl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) { return r.json().catch(function () { return { success: false, data: { message: 'The server did not answer. Try again.' } }; }); })
			.catch(function () { return { success: false, data: { message: 'No connection. Try again.' } }; });
	}

	/* A word the server sent in the person's language (zjobProjects.words), else the plain English one. */
	function word(key, plain) {
		var w = cfg().words || {};
		return typeof w[key] === 'string' && w[key] !== '' ? w[key] : plain;
	}

	function drawIcons() {
		if (window.lucide && typeof window.lucide.createIcons === 'function') {
			try { window.lucide.createIcons(); } catch (e) { /* non-fatal */ }
		}
	}

	var STATUS = { open: 'Open', active: 'In progress', waiting: 'Waiting', completed: 'Completed', cancelled: 'Cancelled' };

	function chip(install) {
		var st = (install && install.status) || 'unknown';
		var line = st === 'unknown' ? word('dayUnknown', 'Day not known') : ((install && install.line) || '');
		var time = install && install.time ? ' ' + install.time : '';
		var more = install && install.spread ? ' +1 more' : '';
		return '<span class="zprj-chip zprj-chip-' + esc(st) + '"><i data-lucide="calendar"></i>' + esc(line + time + more) + '</span>';
	}

	/* Where a Project stands, in the server's words. */
	function stageChip(stage, status) {
		return '<span class="zprj-status' + (stage ? ' zprj-st-' + esc(String(stage.key).replace(/_/g, '-')) : '') + '">' + esc(stage ? stage.label : (STATUS[status] || status)) + '</span>';
	}

	/* The day it was finished takes the place of the booked one; what was called off needs no day, nor does a quote without one. */
	function dayChip(said, stage, install) {
		if (said) { return '<span class="zprj-chip zprj-chip-done"><i data-lucide="check"></i>' + esc(said) + '</span>'; }
		var no = stage && (stage.key === 'cancelled' || stage.key === 'closed' || (stage.key === 'quote' && !(install && install.status !== 'unknown')));
		return no ? '' : chip(install);
	}

	/* The same in the head of an opened Project, from its `stage` part. The day it was finished says that it is. */
	function standsHtml(d, p) {
		var st = (d.parts || {}).stage || null;
		return '<div class="zprj-head-meta">' + (st && st.installed && st.key === 'installed' ? '' : stageChip(st, p.status)) + dayChip(st && st.installed, st, d.install) + '<span class="zprj-code">' + esc(p.code) + '</span></div>' +
			(st && (st.kinds || []).length ? '<div class="zprj-kinds">' + esc(st.kinds.join(' \u00b7 ')) + '</div>' : '') + (st && st.about ? '<div class="zprj-meta">' + esc(st.about) + '</div>' : '');
	}

	/* ---- list ------------------------------------------------------------ */
	var begun = false; // the hub has been on the screen: from then on it keeps itself up to date
	var state = { side: 'customers', view: 'mine', rows: [], open: '', opening: '', at: '', follow: null, followOn: false, asked: 0,
		sections: null, kinds: [], kind: '', stage: '', found: null, looked: 0, timer: 0 };

	/* What the list is asked for: the view, and only the filters that are on. */
	function asking(more) {
		var d = { view: state.view + (state.followOn ? '-due' : '') };
		if (state.kind) { d.kind = state.kind; }
		if (state.stage) { d.stage = state.stage; }
		Object.keys(more || {}).forEach(function (k) { d[k] = more[k]; });
		return d;
	}

	function inSection(key) { return state.rows.filter(function (r) { return r.section === key; }); }

	function loadList(root, quiet) {
		var list = root.querySelector('.zprj-list');
		var mine = ++state.asked;
		if (!quiet) { list.innerHTML = '<div class="zprj-empty">Loading&hellip;</div>'; }
		return post('zdz_jobs_projects_list', asking()).then(function (res) {
			if (mine !== state.asked) { return; } // another list was asked for meanwhile
			if (!res || !res.success) {
				if (!quiet) { list.innerHTML = '<div class="zprj-empty">Could not load projects.</div>'; }
				return;
			}
			var d = res.data || {};
			var rows = d.rows || [];
			state.rows = quiet ? withOpened(rows, d.sections) : rows;
			state.sections = Array.isArray(d.sections) ? d.sections : null; // null: one plain list
			if (Array.isArray(d.kinds)) { state.kinds = d.kinds; }
			if ('follow' in d || !state.stage) {
				state.follow = d.follow || null; // null: there is nothing to filter by
				state.followOn = !!(state.follow && state.follow.on);
			}
			drawFollowButton(root);
			drawPicks(root);
			renderList(root);
			if (quiet && typed(root)) { find(root); }
		});
	}

	/* The same list read again: the further cards somebody had opened stay under the new ones, as far as they still count. */
	function withOpened(rows, sections) {
		var there = {};
		rows.forEach(function (r) { there[r.id] = true; });
		return (sections || []).reduce(function (all, s) {
			var now = rows.filter(function (r) { return r.section === s.section; }).length;
			var had = inSection(s.section).filter(function (r) { return !there[r.id]; });
			var most = Math.min(inSection(s.section).length, s.n) - now;
			return most > 0 ? all.concat(had.slice(0, most)) : all;
		}, rows.slice());
	}

	/* The next cards of a section, or of what was found, under the ones that are there. */
	function showMore(root, b) {
		var key = b.getAttribute('data-more');
		var found = key === 'found' ? state.found : null;
		var mine = state.asked, looked = state.looked;
		b.disabled = true;
		post('zdz_jobs_projects_list', found ? { view: state.view, q: found.q, offset: found.rows.length } : asking({ stage: key, offset: inSection(key).length })).then(function (res) {
			if (found ? looked !== state.looked || state.found !== found : mine !== state.asked) { return; } // the list is another one now
			b.disabled = false;
			var d = (res && res.success && res.data) || null;
			if (!d) {
				b.textContent = word('moreFailed', 'Could not load more. Try again.');
				return;
			}
			var there = {};
			(found ? found.rows : state.rows).forEach(function (r) { there[r.id] = true; });
			var rows = (d.rows || []).filter(function (r) { return !there[r.id]; });
			if (found) {
				found.rows = found.rows.concat(rows);
				found.n = rows.length ? parseInt(d.found, 10) || 0 : found.rows.length;
			} else {
				state.rows = state.rows.concat(rows);
				(state.sections || []).forEach(function (s) {
					(d.sections || []).forEach(function (x) { if (x.section === s.section) { s.n = x.n; } });
					if (s.section === key && !rows.length) { s.n = inSection(key).length; } // there are no more
				});
			}
			renderList(root);
			var next = rows.length ? root.querySelector('.zprj-card[data-id="' + rows[0].id + '"]') : null;
			if (next) { next.focus(); }
		});
	}

	/* The Follow up button, with how many cards it leaves in this list. */
	function drawFollowButton(root) {
		var b = root.querySelector('.zprj-follow-only');
		if (!b) { return; }
		b.hidden = !state.follow;
		b.classList.toggle('is-active', state.followOn);
		b.setAttribute('aria-pressed', state.followOn ? 'true' : 'false');
		b.textContent = word('followUp', 'Follow up') + (state.follow ? ' \u00b7 ' + (parseInt(state.follow.n, 10) || 0) : '');
	}

	/* Kind and Stage: each is there while it has two things to choose from, or is on. */
	function drawPicks(root) {
		var fill = function (sel, all, on, list) {
			var box = root.querySelector(sel);
			if (!box) { return; }
			var html = '<option value="">' + esc(all) + '</option>' + list.map(function (x) {
				return '<option value="' + esc(x[0]) + '"' + (x[0] === on ? ' selected' : '') + '>' + esc(x[1]) + ' (' + (parseInt(x[2], 10) || 0) + ')</option>';
			}).join('');
			if (box._html !== html) { box._html = html; box.innerHTML = html; }
			box.value = on;
			box.hidden = state.view === 'desk' || (!on && list.length < 2);
		};
		fill('.zprj-kind-only', word('allKinds', 'All kinds'), state.kind, state.kinds.map(function (k) { return [k.key, k.label, k.n]; }));
		fill('.zprj-stage-only', word('allStages', 'All stages'), state.stage, (state.sections || []).filter(function (s) { return s.n > 0 || s.section === state.stage; }).map(function (s) { return [s.section, s.label, s.n]; }));
	}

	/* Where a quote stands with its customer: Estimates' own words. One that is due is marked by more than its colour. */
	function followLine(f) {
		return f && f.line ? '<span class="zprj-follow' + (f.due ? ' is-due' : '') + '">' + esc(f.line) + '</span>' : '';
	}

	/** Words as they are looked for: small letters without their accents ("jose" finds "José"). */
	function fold(s) {
		s = String(s).toLowerCase();
		try { s = s.normalize('NFD').replace(/[\u0300-\u036f]/g, ''); } catch (e) { /* an old browser: accents stay */ }
		return s;
	}

	function typed(root) { return String(root.querySelector('.zprj-search').value || '').replace(/\s+/g, ' ').trim(); }

	/* Ask the server for the Projects the typed words name. An account that only looks has no such search. */
	function find(root) {
		var q = typed(root);
		var mine = ++state.looked;
		if (q.length < 2 || cfg().readOnly) { return; }
		post('zdz_jobs_projects_list', { view: state.view, q: q }).then(function (res) {
			if (mine !== state.looked || typed(root) !== q) { return; } // other words since
			var d = (res && res.success && res.data) || null;
			state.found = d && 'found' in d ? { q: q, rows: d.rows || [], n: parseInt(d.found, 10) || 0 } : { q: q, rows: null, n: 0 };
			renderList(root);
		});
	}

	function onType(root) {
		clearTimeout(state.timer);
		state.looked++;
		renderList(root);
		if (typed(root).length >= 2) { state.timer = setTimeout(function () { find(root); }, 250); }
	}

	function cardHtml(root, r) {
		var orders = r.orders && r.orders.count
			? '<span class="zprj-meta">Materials: ' + parseInt(r.orders.placed, 10) + ' of ' + parseInt(r.orders.count, 10) + ' ordered</span>' : '';
		return '<button type="button" class="zprj-card" data-id="' + esc(r.id) + '">' +
			'<span class="zprj-card-top"><strong>' + esc(r.customer || r.business || r.code) + '</strong>' + stageChip(r.stage, r.status) + '</span>' +
			(r.address ? '<span class="zprj-addr">' + esc(r.address) + '</span>' : '') +
			((r.kinds || []).length ? '<span class="zprj-kinds">' + esc(r.kinds.join(' \u00b7 ')) + '</span>' : '') +
			(r.about ? '<span class="zprj-meta">' + esc(r.about) + '</span>' : '') + followLine(r.follow) + cardParts(root, r) +
			'<span class="zprj-card-foot">' + (r.test ? '<span class="zprj-chip">' + esc(word('test', 'Test')) + '</span>' : '') + dayChip(r.installed, r.stage, r.install) + '<span class="zprj-code">' + esc(r.code) + '</span>' + orders +
			((r.parts || []).length ? '<span class="zprj-meta">+' + r.parts.length + ' more estimate' + (r.parts.length === 1 ? '' : 's') + ' at this home</span>' : '') + '</span>' +
			'</button>';
	}

	function moreButton(key, plain, left) {
		return '<button type="button" class="zprj-btn zprj-btn-ghost zprj-more" data-more="' + esc(key) + '">' + esc(plain + ' (' + left + ')') + '</button>';
	}

	/* What was typed: what the server found, or until it answers what of it is on the page. */
	function foundHtml(root, q) {
		var cards = function (rows) { return rows.map(function (r) { return cardHtml(root, r); }).join(''); };
		var f = state.found && state.found.q === typed(root) ? state.found : null;
		if (f && f.rows) {
			return '<p class="zprj-meta zprj-found">' + esc(word('found', 'Found: %d').replace('%d', f.n)) + '</p>' + (f.n ? cards(f.rows) : '<div class="zprj-empty">' + esc(word('foundNone', 'No project matches that.')) + '</div>') +
				(f.n > f.rows.length ? moreButton('found', word('showMore', 'Show more'), f.n - f.rows.length) : '');
		}
		var here = state.rows.filter(function (r) { return fold([r.customer, r.business, r.address, r.code].join(' ')).indexOf(q) !== -1; });
		var asks = !f && !cfg().readOnly && q.length >= 2;
		var note = asks ? word('looking', 'Looking in every project.') : (f ? word('foundHere', 'The search could not be reached. These are the matches on this page.') : '');
		return (note ? '<p class="zprj-meta zprj-found">' + esc(note) + '</p>' : '') + (here.length || asks ? cards(here) : '<div class="zprj-empty">' + esc(word('foundNone', 'No project matches that.')) + '</div>');
	}

	function renderList(root) {
		var list = root.querySelector('.zprj-list');
		var q = fold(typed(root));
		var older = word('showOlder', 'Show older'), more = word('showMore', 'Show more');
		var html = '';
		if (q) {
			html = foundHtml(root, q);
		} else if (state.sections) {
			html = state.sections.map(function (s) {
				var rows = inSection(s.section);
				if (!(s.n > 0) || (state.stage && s.section !== state.stage)) { return ''; }
				return '<section class="zprj-group" data-section="' + esc(s.section) + '"><h3 class="zprj-group-h">' + esc(s.label) + ' <span class="zprj-group-n">' + (parseInt(s.n, 10) || 0) + '</span></h3>' +
					(s.note ? '<p class="zprj-meta">' + esc(s.note) + '</p>' : '') + rows.map(function (r) { return cardHtml(root, r); }).join('') +
					(s.n > rows.length ? moreButton(s.section, rows.length ? more : (s.section === 'tests' ? word('showTests', 'Show tests') : older), s.n - rows.length) : '') + '</section>';
			}).join('');
		} else {
			html = state.rows.map(function (r) { return cardHtml(root, r); }).join('');
		}
		list.innerHTML = html || '<div class="zprj-empty">' + (state.kind || state.stage ? esc(word('pickedNone', 'Nothing of this kind here.')) : (state.followOn ? esc(word('followNone', 'No estimate here has to be followed up now.')) : (state.view === 'mine'
			? 'Nothing of yours here yet. Try "All I can see".'
			: 'No projects to show.'))) + '</div>';
		drawIcons();
	}

	/* ---- detail ---------------------------------------------------------- */
	/* quiet: the same Project read again; what is on the screen stays there until the answer is in. */
	function openProject(root, id, at, quiet) {
		if (state.open === id && state.opening === id) { state.at = at || state.at; return; } // on its way already
		var det = root.querySelector('.zprj-detail');
		quiet = !!quiet && state.open === id && !!det._data;
		state.open = id;
		state.opening = quiet ? '' : id;
		state.at = at || '';
		if (!quiet) {
			showSide(root, 'customers');
			hide(root, '.zprj-side', true);
			root.querySelector('.zprj-list').hidden = true;
			root.querySelector('.zprj-bar').hidden = true;
			det.hidden = false;
			det._data = null;
			det.innerHTML = '<div class="zprj-empty">Loading&hellip;</div>';
		}
		post('zdz_jobs_project_detail', { project_id: id }).then(function (res) {
			if (state.open !== id || (quiet && (state.opening || !res || !res.success || busy()))) { return; } // left, or no reason to draw over it
			state.opening = '';
			if (!res || !res.success) {
				det.innerHTML = backBtn() + '<div class="zprj-empty">' + esc((res && res.data && res.data.message) || 'That project is not available.') + '</div>';
				return;
			}
			renderDetail(root, res.data);
			land(det, quiet ? '' : state.at);
		});
	}

	/* Opened for one part of it: take the person there, and the keyboard with them. */
	function land(det, at) {
		var to = at === 'orders' ? det.querySelector('.zprj-orders') : (at === 'next' ? det.querySelector('.zprj-slot[data-slot="next"]') : null);
		if (!to || !to.firstChild) { return; }
		if (to.scrollIntoView) { to.scrollIntoView(); }
		var h = to.querySelector('h4[tabindex]');
		if (h) { try { h.focus({ preventScroll: true }); } catch (e) { h.focus(); } }
	}

	/* Is someone typing, choosing or looking at something here that a new drawing would take away? */
	function busy() {
		return !!document.querySelector('.zprj-part [data-busy]') || !!(window.ZJOBProjectOrders && window.ZJOBProjectOrders.busy()) || !!(window.ZJOBPhotos && window.ZJOBPhotos.busy()) || !!(window.ZJOBProjectNext && window.ZJOBProjectNext.busy());
	}

	/* The address as a link that starts a route to the house, where the page has the platform's map links. */
	function addrHtml(p, ro) {
		if (!p.customer_address) { return ''; }
		var url = !ro && typeof window.zdzMapsUrl === 'function' ? window.zdzMapsUrl(p.customer_address, { directions: true, point: p.map || null }) : '';
		return '<div class="zprj-addr">' + (url ? '<a class="zprj-map" href="' + esc(url) + '" target="_blank" rel="noopener"><i data-lucide="map-pin"></i>' + esc(p.customer_address) + '</a>' : esc(p.customer_address)) + '</div>';
	}

	function slot(name) { return '<div class="zprj-slot" data-slot="' + name + '"></div>'; }

	/* Fill the holders, and tell whoever else draws on an opened Project. */
	function fillSlots(det, d, ro) {
		var id = String((d.project || {}).id || '');
		var at = function (name) { return det.querySelector('.zprj-slot[data-slot="' + name + '"]'); };
		if (window.ZJOBPhotos && d.media) {
			at('photos').classList.add('zprj-sec');
			window.ZJOBPhotos.drawProject(at('photos'), d.media, { id: id, readOnly: ro });
		}
		if (window.ZDZNotes && typeof window.ZDZNotes.slot === 'function') {
			at('notes').innerHTML = window.ZDZNotes.slot('project', id);
			if (at('notes').innerHTML) { at('notes').classList.add('zprj-sec'); }
			if (typeof window.ZDZNotes.mount === 'function') { window.ZDZNotes.mount(at('notes')); }
		}
		try { document.dispatchEvent(new CustomEvent('zjob_project_drawn', { detail: { el: det, projectId: id, data: d } })); } catch (e) { /* an old browser: nothing else draws here */ }
	}

	function closeProject(root) {
		state.open = '';
		state.opening = '';
		root.querySelector('.zprj-detail').hidden = true;
		hide(root, '.zprj-side', false);
		root.querySelector('.zprj-list').hidden = false;
		root.querySelector('.zprj-bar').hidden = false;
		loadList(root, true);
	}

	/* ---- customers or marketing ------------------------------------------ */
	function hide(root, sel, on) { var e = root.querySelector(sel); if (e) { e.hidden = on; } }

	function sideKey() { return 'zjob_projects_side_' + ((window.zjobMarketing && window.zjobMarketing.me) || 0); }

	/* Put one side on the page and the other away. False where there is no Marketing side here. */
	function showSide(root, side) {
		var place = root.querySelector('.zprj-mkt');
		if (!place || !window.ZJOBMarketing) { return false; }
		var mkt = side === 'marketing';
		root.querySelectorAll('[data-side]').forEach(function (b) {
			var on = (b.getAttribute('data-side') === 'marketing') === mkt;
			b.classList.toggle('is-active', on);
			b.setAttribute('aria-pressed', on ? 'true' : 'false');
		});
		place.hidden = !mkt;
		root.querySelector('.zprj-bar').hidden = mkt;
		root.querySelector('.zprj-list').hidden = mkt || state.view === 'desk';
		root.querySelector('.zprj-desk').hidden = mkt || state.view !== 'desk';
		if (mkt && state.open) { state.open = ''; state.opening = ''; hide(root, '.zprj-side', false); }
		if (mkt) { root.querySelector('.zprj-detail').hidden = true; window.ZJOBMarketing.show(place); }
		state.side = mkt ? 'marketing' : 'customers';
		return true;
	}

	function pickSide(root, side) {
		if (!showSide(root, side)) { return; }
		try { window.localStorage.setItem(sideKey(), state.side); } catch (e) { /* not remembered */ }
	}

	/* ---- parts ------------------------------------------------------------ */
	function parts() { return Array.isArray(window.zjobProjectParts) ? window.zjobProjectParts : []; }

	function ctxOf(root, d) {
		var id = String(((d || {}).project || {}).id || '');
		return { id: id, project: (d || {}).project || null, d: d || null, readOnly: !!cfg().readOnly, esc: esc, word: word, post: post, icons: drawIcons,
			refresh: function () { return state.open === id ? openProject(root, id, '', true) : null; }, reload: function () { return loadList(root, true); }, open: function (other, at) { openProject(root, String(other), at || ''); } };
	}

	/* The parts that have something to say of this Project: their markup, by the place they stand after. */
	function drawParts(root, d) {
		var said = d.parts || {}, ctx = ctxOf(root, d), out = { at: {}, instead: {}, mounts: [], ctx: ctx };
		parts().forEach(function (p) {
			if (!p || !p.name || typeof p.html !== 'function' || !said[p.name]) { return; }
			var html = '';
			try { html = p.html(said[p.name], ctx) || ''; } catch (e) { return; }
			if (!html) { return; }
			var at = p.place || 'said';
			out.at[at] = (out.at[at] || '') + '<div class="zprj-part" data-part-name="' + esc(p.name) + '">' + html + '</div>';
			if (p.instead) { out.instead[p.instead] = true; }
			out.mounts.push(p);
		});
		return out;
	}

	function mountParts(det, d, drawn) {
		drawn.mounts.forEach(function (p) {
			var el = det.querySelector('.zprj-part[data-part-name="' + p.name + '"]');
			if (!el || typeof p.mount !== 'function') { return; }
			try { p.mount(el, d.parts[p.name], drawn.ctx); } catch (e) { /* its markup stands; the rest goes on */ }
		});
	}

	function cardParts(root, r) {
		var said = r.parts_said || {};
		return parts().map(function (p) {
			if (!p || typeof p.card !== 'function' || !said[p.name]) { return ''; }
			try { return p.card(said[p.name], r, ctxOf(root, null)) || ''; } catch (e) { return ''; }
		}).join('');
	}

	function backBtn() {
		return '<button type="button" class="zprj-back" data-act="back"><i data-lucide="chevron-left"></i>Projects</button>';
	}

	/* What can be done with a job from its Project: open it, and the camera. */
	function jobActs(j, shoot, ro) {
		var open = j.opens && !ro && window.ZJOBSheet ? '<button type="button" class="zprj-btn" data-act="job" data-job="' + esc(j.id) + '" aria-label="' + esc(word('openJobNamed', 'Open the job: %s').replace('%s', j.kind)) + '">' + esc(word('openJob', 'Open the job')) + '</button>' : '';
		return open || shoot ? '<div class="zprj-actions">' + open + shoot + '</div>' : '';
	}

	/* Where a job stands, in words. */
	function jobState(s) {
		return { open: word('jobOpen', 'open'), in_progress: word('jobGoing', 'in progress'), pending_close: word('jobWaits', 'waiting to be signed off'), closed: word('jobClosed', 'closed'), cancelled: word('jobOff', 'cancelled') }[s] || String(s || '').replace('_', ' ');
	}

	function renderDetail(root, d) {
		var p = d.project || {};
		var det = root.querySelector('.zprj-detail');
		var ro = !!cfg().readOnly;
		var html = backBtn() +
			'<div class="zprj-head"><h3>' + esc(p.customer_name || p.customer_business || p.code) + '</h3>' +
			addrHtml(p, ro) +
			standsHtml(d, p) + '</div>';

		var drawn = drawParts(root, d);
		var after = function (place) { return drawn.at[place] || ''; };
		html += after('head');
		if (d.gate) {
			html += '<div class="zprj-gate ' + (d.gate.ok_to_order ? 'is-ok' : 'is-wait') + '">' +
				esc(d.gate.ok_to_order ? d.gate.chip : d.gate.message) + '</div>';
		}
		html += slot('ask') + slot('next') + after('next');

		// The jobs this person may take photos from have the camera beside them: one tap.
		var shoot = {};
		((d.media && d.media.camera_jobs) || []).forEach(function (j) { shoot[j.id] = window.ZJOBPhotos && !ro ? window.ZJOBPhotos.shootButton(j.id) : ''; });
		if (!drawn.instead.jobs) { html += '<section class="zprj-sec"><h4>' + esc(word('headJobs', 'Jobs')) + '</h4>' + ((d.jobs || []).length ? (d.jobs || []).map(function (j) {
			return '<div class="zprj-row"><span>' + esc(j.kind) + '</span><span class="zprj-meta">' + esc(j.assignee) +
				' &middot; ' + esc(jobState(j.status)) + (j.scheduled || ['open', 'in_progress'].indexOf(j.status) === -1 ? '' : ' &middot; ' + esc(word('notScheduled', 'not scheduled'))) + '</span></div>' + jobActs(j, shoot[j.id] || '', ro);
		}).join('') : '<div class="zprj-meta">' + esc(word('noJobs', 'No jobs you can open yet.')) + '</div>') + '</section>'; }
		html += after('jobs');

		if (!drawn.instead.people) { html += '<section class="zprj-sec"><h4>' + esc(word('headPeople', 'People')) + '</h4>' + ((d.people || []).length ? (d.people || []).map(function (x) {
			return '<div class="zprj-row"><span>' + esc(x.label) + '</span><span class="zprj-meta">' + esc(x.name) + '</span></div>';
		}).join('') : '<div class="zprj-meta">' + esc(word('noPeople', 'Nobody confirmed yet.')) + '</div>') + '</section>'; }
		html += after('people') + slot('notes') + after('notes');

		if (!drawn.instead.home && d.home && (d.home.parts || []).length) {
			html += '<section class="zprj-sec"><h4>' + esc(word('headHome', 'This home\'s other estimates')) + '</h4><div class="zprj-actions">' + d.home.parts.map(function (x) {
				return '<button type="button" class="zprj-btn zprj-btn-ghost" data-act="part" data-part="' + esc(x.id) + '">' + esc(x.code || 'Project') + ' \u00b7 ' + esc(x.stage || STATUS[x.status] || x.status) + followLine(x.follow) + '</button>';
			}).join('') + '</div></section>';
		}
		html += after('home');
		if (!drawn.instead.billing && d.home && d.home.billing) { html += billingHtml(d.home.billing); }
		html += after('billing');
		if (!drawn.instead.said) { html += saidHtml(d.said); }
		html += after('said');
		html += (window.ZJOBProjectOrders ? window.ZJOBProjectOrders.panel(d.orders, ro, p.id) : '') + after('orders');
		html += slot('photos') + after('photos');
		det.innerHTML = html;
		det._data = d;
		fillSlots(det, d, ro);
		mountParts(det, d, drawn);
		if (window.ZJOBProjectOrders) { window.ZJOBProjectOrders.bind(det, d.orders, function (v) { det._data.orders = v; }); }
		drawIcons();
	}

	/* ---- what the estimate says in words ----------------------------------------------------------------------
	   Its notes, and what the salesperson wrote or said to make it: what whoever orders or installs the work reads
	   first. Whole: the server sends up to 60,000 characters of each and, past that, ends with a sentence saying
	   where the rest is. Amounts are left out on the server. Line breaks are kept (the stylesheet). */
	function saidHtml(s) {
		var list = (s && s.estimates) || [];
		if (!list.length) { return ''; }
		var more = parseInt(s.more, 10) || 0;
		var many = list.length > 1 || more > 0;
		return '<section class="zprj-sec zprj-said"><h4>' + esc(word('saidTitle', 'From the estimate')) + '</h4>' + list.map(function (e) {
			return (many && e.estimate_num ? '<div class="zprj-meta">' + esc(word('estimate', 'Estimate')) + ' ' + esc(e.estimate_num) + '</div>' : '') +
				(e.notes ? '<div class="zprj-said-part"><h5 class="zprj-said-h">' + esc(word('estimateNotes', 'Estimate notes')) + '</h5><p>' + esc(e.notes) + '</p></div>' : '') +
				(e.said ? '<div class="zprj-said-part"><h5 class="zprj-said-h">' + esc(word('saidWords', 'What the salesperson wrote or said')) + '</h5><p>' + esc(e.said) + '</p></div>' : '');
		}).join('') +
			(more > 0 ? '<div class="zprj-meta">' + esc(word('moreEstimates', 'This project has more estimates. Their notes are on the estimates themselves.')) + '</div>' : '') +
			'<div class="zprj-meta">' + esc(word('noAmounts', 'Amounts are left out here.')) + '</div></section>';
	}

	/* The Project's invoices as the billing system kept them: sent, viewed, reminded, paid; for money viewers only. */
	function billingHtml(list) {
		if (!list.length) { return '<section class="zprj-sec"><h4>' + esc(word('headBilling', 'Billing')) + '</h4><div class="zprj-meta">' + esc(word('noInvoices', 'No invoices on file yet.')) + '</div></section>'; }
		var money = function (v) { return v == null ? '' : Number(v).toFixed(2); };
		return '<section class="zprj-sec"><h4>' + esc(word('headBilling', 'Billing')) + '</h4>' + list.map(function (h) {
			var s = h.summary || {};
			var bits = [];
			if (s.sent_count) { bits.push('sent ' + s.sent_count + 'x, last ' + String(s.last_sent).slice(0, 10)); }
			if (s.viewed_count) { bits.push('viewed ' + String(s.last_viewed).slice(0, 10)); }
			if (s.reminders) { bits.push('reminders: ' + s.reminders); }
			if (s.last_payment) { bits.push('last paid ' + s.last_payment); }
			if (!h.log) { bits.push('history not read yet'); }
			return '<div class="zprj-row"><span>' + esc(h.number ? '#' + h.number : 'Invoice') + ' \u00b7 ' + esc(h.status || '') + '</span><span class="zprj-meta">' +
				esc([h.amount != null ? 'total ' + money(h.amount) : '', h.due != null ? 'due ' + money(h.due) : ''].filter(Boolean).join(' \u00b7 ')) + '</span></div>' +
				(bits.length ? '<div class="zprj-meta">' + esc(bits.join(' \u00b7 ')) + '</div>' : '');
		}).join('') + '</section>';
	}

	/* The materials desk, by its own tab. False where this person has none. */
	function openDesk(root) {
		var tab = root.querySelector('.zprj-tab[data-view="desk"]');
		if (!tab) { return false; }
		showSide(root, 'customers');
		tab.click();
		return true;
	}

	/* ---- boot ------------------------------------------------------------ */
	/* want: the Project to start with, when another app asked for one. */
	function start(want) {
		var root = document.getElementById('zjob-projects');
		if (!root || root.dataset.zprjInited) { return; }
		root.dataset.zprjInited = '1';

		root.addEventListener('click', function (e) {
			if (e.defaultPrevented || e.target.closest('.zprj-mkt')) { return; } // the other side minds its own presses
			var side = e.target.closest('[data-side]');
			if (side) { pickSide(root, side.getAttribute('data-side')); return; }
			if (e.target.closest('.zprj-follow-only')) {
				state.followOn = !state.followOn;
				loadList(root);
				return;
			}
			var tab = e.target.closest('.zprj-tab');
			if (tab) {
				root.querySelectorAll('.zprj-tab[data-view]').forEach(function (t) { t.classList.toggle('is-active', t === tab); });
				state.view = tab.getAttribute('data-view') || 'mine';
				var desk = state.view === 'desk';
				root.querySelector('.zprj-desk').hidden = !desk;
				root.querySelector('.zprj-list').hidden = desk;
				root.querySelector('.zprj-search').hidden = desk;
				drawPicks(root);
				if (desk) { state.follow = null; drawFollowButton(root); window.ZJOBProjectOrders.loadDesk(root); } else { loadList(root); }
				return;
			}
			var more = e.target.closest('[data-more]');
			if (more) { showMore(root, more); return; }
			var card = e.target.closest('.zprj-card');
			if (card) { openProject(root, card.getAttribute('data-id'), ''); return; }
			var dk = e.target.closest('[data-desk]');
			if (dk) { window.ZJOBProjectOrders.deskAct(root, dk); return; }
			var act = e.target.closest('[data-act]');
			if (!act) { return; }
			if (act.getAttribute('data-act') === 'back') { closeProject(root); return; }
			if (act.getAttribute('data-act') === 'job') {
				if (window.ZJOBSheet) { window.ZJOBSheet.open(act.getAttribute('data-job'), { tab: 'overview', project: state.open, back: act }); }
				return;
			}
			if (act.getAttribute('data-act') === 'part') { openProject(root, act.getAttribute('data-part'), ''); return; }
			var sec = act.closest('.zprj-orders');
			if (sec) { window.ZJOBProjectOrders.act(sec, act); }
		});
		root.querySelector('.zprj-search').addEventListener('input', function () { onType(root); });
		root.addEventListener('change', function (e) {
			var kind = e.target.closest('.zprj-kind-only'), stage = e.target.closest('.zprj-stage-only');
			if (!kind && !stage) { return; }
			state[kind ? 'kind' : 'stage'] = String(e.target.value || '');
			loadList(root);
		});

		// Back to the front, or a visit booked, moved or cancelled: read again, so the chips and the next step say so.
		var again = function (id) {
			if (!begun || busy() || (!state.open && state.view === 'desk')) { return; } // not opened yet, or under someone's typing
			if (state.side === 'marketing') {
				if (!id) { window.ZJOBMarketing.refresh(); }
			} else if (state.open) {
				if (!id || id === state.open) { openProject(root, state.open, '', true); }
			} else { loadList(root, true); }
		};
		document.addEventListener('visibilitychange', function () {
			if (document.visibilityState === 'visible') { again(''); }
		});
		['zsch_booked', 'zsch_booking_cancelled'].forEach(function (name) {
			document.addEventListener(name, function (e) {
				var d = (e && e.detail) || {};
				again(String((d.origin && d.origin.ref_id) || (d.appointment && d.appointment.project_id) || ''));
			});
		});
		window.ZJOBProjects = { refresh: function (id) { again(String(id || '')); } };

		want = want || window.zjobOpenProject || null;
		if (!want) {
			try {
				var qs = new URLSearchParams(window.location.search);
				if (qs.get('zprj')) { want = { id: qs.get('zprj'), at: qs.get('at') || '' }; }
			} catch (e) { /* older browser: the list still opens */ }
		}
		window.zjobOpenProject = null;
		if (want && want.id === 'desk') { // a notice about shop stock: the desk, for whoever has one
			if (openDesk(root)) { return; }
			want = null;
		}
		if (want && want.id) { openProject(root, String(want.id), want.at || ''); }
		else if (want && want.side) { pickSide(root, want.side); }
		(window.zdzWhenShown || function (el, fn) { fn(); })(root, function () {
			begun = true;
			var last = '';
			try { last = window.localStorage.getItem(sideKey()); } catch (e) { /* nothing remembered */ }
			if (!want && !state.open && last === 'marketing' && state.side !== last) { showSide(root, last); }
			loadList(root);
		});
	}

	/* Opened by another app with a Project to show, when the hub is on the page already. */
	document.addEventListener('zdz_app_launch', function (e) {
		var d = (e && e.detail) || {};
		if (d.appId !== 'projects') { return; }
		var o = d.options || {};
		var said = window.zjobOpenProject || {};
		var id = String(o.project_id || said.id || '');
		var want = id ? { id: id, at: String(o.at || (String(said.id || '') === id ? said.at : '') || '') } : null;
		var side = !want && (o.side === 'marketing' || o.side === 'customers') ? o.side : '';
		var root = document.getElementById('zjob-projects');
		if (!root) { return; } // not drawn yet: it starts with window.zjobOpenProject, where that is set
		window.zjobOpenProject = null;
		if (!root.dataset.zprjInited) { start(want || (side ? { side: side } : null)); }
		else if (want && want.id === 'desk') { if (state.open) { closeProject(root); } openDesk(root); }
		else if (want) { openProject(root, want.id, want.at); }
		else if (side) { if (state.open) { closeProject(root); } pickSide(root, side); }
	});

	function init() { start(null); }
	document.addEventListener('zdz_widgets_rendered', init);
	document.addEventListener('DOMContentLoaded', init);
	init();
})();
