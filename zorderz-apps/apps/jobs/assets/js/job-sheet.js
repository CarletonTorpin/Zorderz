/**
 * Zorderz Jobs - an opened job, in four parts: Overview (who, where, when, what was sold, where the customer came from),
 * Photos (photos.js draws them), Notes and History.
 *
 * It opens inside the platform's own sheet (ZDZ.ui.sheet), so Back, Escape and a tap beside it close it, and the focus goes
 * back to the button that opened it. The server decides who may open a job and what it says (ZJOB_Job_Sheet); this draws it.
 *
 * NOTES. Where the job is in a Project and the Notes app is on the page, the notes are that app's (window.ZDZNotes). Else the
 * job's own form is there. What somebody has typed and not saved is kept for as long as the page is, also when the sheet is
 * closed by mistake, and stands there again the next time. Notes other apps left on the job stand below, to read.
 *
 * WHERE THE CUSTOMER CAME FROM is asked of the CRM once, after the job is drawn (zjob_job_source): nobody waits for it.
 *
 * An answer for a job that is no longer open here is dropped, and one that changes nothing that is being typed.
 *
 * window.ZJOBSheet = { open( id, { tab: 'overview' | 'photos' | 'notes' | 'history', title, back, project } ) }, false on a
 * page without the platform's sheet. `project`: the Project it was opened from, so that the way there is not offered.
 *
 * @package Zorderz\Jobs
 */
(function () {
	'use strict';

	function cfg() { return window.zjobSheet || {}; }

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}

	/** A quantity as somebody of this business writes it: "1.5", or "1,5" where the decimal mark is a comma. */
	function typed(n) { var K = window.ZDZ && window.ZDZ.ui; return K && K.typedNumber ? K.typedNumber(String(n)) : String(n); }

	/* A word the server sent in the person's language, else the plain English one. `value` takes the place of %s. */
	function word(key, plain, value) {
		var w = cfg().words || {};
		var s = typeof w[key] === 'string' && w[key] !== '' ? w[key] : plain;
		return value === undefined ? s : s.replace('%s', String(value));
	}

	function post(action, data) {
		var body = new URLSearchParams();
		body.append('action', action);
		body.append('nonce', cfg().nonce || '');
		Object.keys(data || {}).forEach(function (k) { body.append(k, data[k] == null ? '' : data[k]); });
		return fetch(cfg().ajaxurl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) { return r.json().catch(function () { return { success: false, data: { message: '' } }; }); })
			.catch(function () { return { success: false, data: { message: 'no_net' } }; });
	}

	/* What a refused request said, in words a person can use. */
	function says(res) {
		var m = String((res && res.data && res.data.message) || '');
		var known = { not_permitted: word('notShared', 'This job is not shared with you.'), not_found: word('gone', 'That job could not be found.'), kiosk_forbidden: word('kiosk', 'Not available on the shared device.'),
			not_logged_in: word('signIn', 'Please sign in again.'), no_net: word('noNet', 'No connection. Try again.') };
		return known[m] || (/\s/.test(m) ? m : word('failed', 'That did not work. Try again.'));
	}

	function kit() { var ui = window.ZDZ && window.ZDZ.ui; return ui && typeof ui.sheet === 'function' ? ui : null; }

	function money(v) { var ui = window.ZDZ && window.ZDZ.ui; return ui && typeof ui.money === 'function' ? ui.money(v) : Number(v).toFixed(2); }

	function icons() {
		if (window.lucide && typeof window.lucide.createIcons === 'function') {
			try { window.lucide.createIcons(); } catch (e) { /* the words stand */ }
		}
	}

	var S = null;      // the open job: { id, sheet, tab, d, o, turn }
	var drafts = {};   // job id => { words, team, crm }: typed and not saved

	/* ---- the frame -------------------------------------------------------------------------------------------- */

	var TABS = [['overview', 'Overview'], ['photos', 'Photos'], ['notes', 'Notes'], ['history', 'History']];
	var STATUS = { open: 'Open', in_progress: 'In progress', pending_close: 'Awaiting close-out', done: 'Done', cancelled: 'Cancelled' };

	function part(sel) { return S && S.sheet.body.querySelector(sel); }

	function open(id, o) {
		var ui = kit();
		id = parseInt(id, 10) || 0;
		if (!id || !ui) { return false; }
		if (S) { S.sheet.close(); }
		o = o || {};
		var me = S = { id: id, tab: o.tab || 'overview', d: null, o: o, sheet: null };
		me.sheet = ui.sheet({
			title: o.title || word('job', 'Job'),
			body: '<div class="zjobs"><div class="zjobs-top" hidden></div><div class="zjobs-tabs" role="tablist"></div><p class="zjobs-msg" role="status" aria-live="polite" tabindex="-1"></p><div class="zjobs-part" role="tabpanel"></div></div>',
			onClose: function () {
				keepDraft(me);
				if (S === me) { S = null; }
				if (window.ZJOBPhotos && window.ZJOBPhotos.closePanel) { window.ZJOBPhotos.closePanel(); }
				backTo(me);
			}
		});
		me.sheet.el.classList.add('zjobs-sheet');
		me.sheet.body.addEventListener('click', function (e) { if (S === me) { pressed(e); } });
		me.sheet.body.addEventListener('change', function (e) { if (S === me && e.target.matches && e.target.matches('[data-note-team]')) { ticks(); } });
		me.sheet.body.addEventListener('keydown', function (e) { if (S === me) { arrows(e); } });
		drawTabs();
		part('.zjobs-part').innerHTML = '<p class="zjobs-quiet">' + esc(word('loading', 'Loading')) + '&hellip;</p>';
		post('zjob_job_sheet', { id: id }).then(function (res) {
			if (S !== me) { return; }
			if (!res || !res.success) {
				part('.zjobs-tabs').innerHTML = '';
				part('.zjobs-part').innerHTML = '<p class="zjobs-quiet" role="alert">' + esc(says(res)) + '</p>';
				return;
			}
			take(res.data);
			if (me.d.source && me.d.source.ask) { askSource(me); }
		});
		return true;
	}

	/* Back to the button that opened it: in a list drawn again since, the same job's. */
	function backTo(me) {
		var b = me.o.back;
		if (b && document.contains(b)) { return; } // the sheet gives the focus back itself
		setTimeout(function () {
			var same = document.querySelector('[data-ph="job"][data-job="' + me.id + '"]');
			if (same && !S) { try { same.focus(); } catch (e) { /* gone */ } }
		}, 0);
	}

	/* The job as the server has it now. */
	function take(d) {
		S.d = d;
		var h = S.sheet.el.querySelector('.zdz-sheet-title');
		if (h) { h.textContent = d.customer || d.business || word('job', 'Job'); }
		var top = part('.zjobs-top');
		top.hidden = false;
		top.innerHTML = '<span class="zjobs-kind">' + esc(d.kind) + '</span><span class="zjobs-badge is-' + esc(String(d.status).replace(/_/g, '-')) + '">' + esc(word('st_' + d.status, STATUS[d.status] || d.status)) + '</span>';
		drawTabs();
		draw();
	}

	function sure(media) { return (media || []).filter(function (m) { return m.confidence === 'confirmed'; }); }

	function drawTabs() {
		var box = part('.zjobs-tabs');
		if (!box) { return; }
		var n = S.d ? { photos: sure(S.d.media).length, notes: notesHere() ? 0 : (S.d.notes || []).length } : {};
		box.innerHTML = TABS.map(function (t) {
			var on = S.tab === t[0];
			return '<button type="button" class="zjobs-tab" role="tab" data-tab="' + t[0] + '" aria-selected="' + (on ? 'true' : 'false') + '" tabindex="' + (on ? '0' : '-1') + '">' + esc(word(t[0], t[1])) + (n[t[0]] ? ' <span class="zjobs-n">' + n[t[0]] + '</span>' : '') + '</button>';
		}).join('');
	}

	function show(tab, focus) {
		if (!S.d || S.tab === tab) { return; }
		keepDraft(S);
		S.tab = tab;
		say('');
		drawTabs();
		draw();
		var b = focus ? part('.zjobs-tab[data-tab="' + tab + '"]') : null;
		if (b) { b.focus(); }
	}

	function arrows(e) {
		var t = e.target.closest ? e.target.closest('.zjobs-tab') : null;
		var step = { ArrowRight: 1, ArrowLeft: -1 }[e.key];
		if (!t || !step) { return; }
		var i = TABS.map(function (x) { return x[0]; }).indexOf(S.tab);
		e.preventDefault();
		show(TABS[(i + step + TABS.length) % TABS.length][0], true);
	}

	function draw() {
		var el = part('.zjobs-part');
		if (window.ZJOBPhotos && window.ZJOBPhotos.closePanel) { window.ZJOBPhotos.closePanel(); }
		if (S.tab === 'photos' && window.ZJOBPhotos && window.ZJOBPhotos.jobPanel) {
			el.innerHTML = '<div class="zjobs-photos"></div>';
			window.ZJOBPhotos.jobPanel(el.querySelector('.zjobs-photos'), S.id, { take: S.d.take }, S.d);
			return;
		}
		el.innerHTML = S.tab === 'notes' ? notes(S.d) : (S.tab === 'history' ? history(S.d) : overview(S.d));
		if (S.tab === 'notes') {
			if (notesHere() && typeof window.ZDZNotes.mount === 'function') { window.ZDZNotes.mount(el); }
			ticks();
		}
		icons();
	}

	function say(text, bad) {
		var m = part('.zjobs-msg');
		if (!m) { return; }
		m.textContent = text || '';
		m.classList.toggle('is-bad', !!bad);
	}

	/* ---- overview --------------------------------------------------------------------------------------------- */

	function row(label, html) { return html ? '<div class="zjobs-row"><dt>' + esc(label) + '</dt><dd>' + html + '</dd></div>' : ''; }
	function text(v) { return v ? esc(v) : ''; }

	function mapUrl(d) {
		return d.address && typeof window.zdzMapsUrl === 'function' ? window.zdzMapsUrl(d.address, { directions: true, point: d.map || null }) : '';
	}

	function source(d) {
		var s = d.source || {};
		var said = s.source ? '<span class="zjobs-source">' + esc(s.source) + '</span>' + (s.more ? ' <span class="zjobs-quiet">' + esc(s.more) + '</span>' : '') : '';
		var btn = s.can ? '<button type="button" class="zjobs-link" data-do="source">' + esc(said ? word('change', 'Change') : word('writeDown', 'Write down where they came from')) + '</button>' : '';
		return said || btn ? said + (said && btn ? ' ' : '') + btn : '';
	}

	function access(a) {
		var codes = a && window.ZDZSealed ? window.ZDZSealed.buttons(a.sealed) : '';
		return a && (a.notes || codes) ? '<div class="zjobs-access"><i data-lucide="key-round"></i><div><span class="zjobs-lines">' + esc(a.notes) + '</span>' + codes + '</div></div>' : '';
	}

	function scope(s) {
		if (!s || !(s.lines || []).length) { return ''; }
		return '<section class="zjobs-sec"><h3>' + esc(word('scope', 'What was sold')) + (s.estimate_num ? ' <span class="zjobs-quiet">' + esc(word('estimate', 'Estimate %s', s.estimate_num)) + '</span>' : '') + '</h3><ul class="zjobs-sold">' +
			s.lines.map(function (l) {
				var n = l.qty === null || l.qty === undefined ? '' : '\u00d7 ' + typed(l.qty) + (l.unit ? ' ' + l.unit : '');
				var priced = l.total !== null && l.total !== undefined;
				var more = [l.size && String(l.detail || '').indexOf(l.size) === -1 ? l.size : '', l.detail].filter(Boolean);
				return '<li' + (l.mine ? ' class="is-mine"' : '') + '><div class="zjobs-line"><span class="zjobs-line-n">' + esc(l.name || l.detail) + (l.mine ? ' <span class="zjobs-this">' + esc(word('thisJob', 'This job')) + '</span>' : '') + '</span>' +
					(n ? '<span class="zjobs-line-q">' + esc(n) + '</span>' : '') + (priced ? '<span class="zjobs-line-a">' + esc(money(l.total)) + '</span>' : '') + '</div>' +
					(l.name && more.length ? '<p class="zjobs-lines zjobs-quiet">' + more.map(esc).join('\n') + '</p>' : '') + '</li>';
			}).join('') + '</ul>' +
			(s.total !== null && s.total !== undefined ? '<div class="zjobs-line is-total"><span class="zjobs-line-n">' + esc(word('total', 'Total')) + '</span><span class="zjobs-line-a">' + esc(money(s.total)) + '</span></div>' : '') + '</section>';
	}

	function overview(d) {
		var url = mapUrl(d);
		var link = function (u, t) { return '<a href="' + esc(u) + '" target="_blank" rel="noopener">' + esc(t) + '</a>'; };
		var tel = String(d.phone || '').replace(/[^\d+]/g, '');
		// One person: the address above opens the map, and that it "is not on the map yet" helps nobody.
		var place = !d.address || (d.solo && !d.placed) ? '' : '<section class="zjobs-sec"><h3>' + esc(word('place', 'Location')) + '</h3><p>' +
			esc([d.map ? word('onMap', 'The address is on the map.') : word('offMap', 'The address is not on the map yet. "Look for photos of this job" finds it.'), d.placed ? word('withPlace', 'Photos that know where they were taken: %s.', d.placed) : ''].filter(Boolean).join(' ')) + '</p>' +
			(url ? '<p><a class="zjobs-btn" href="' + esc(url) + '" target="_blank" rel="noopener"><i data-lucide="map-pin"></i><span>' + esc(word('openMaps', 'Open in Maps')) + '</span></a></p>' : '') + '</section>';
		var way = d.project && String(d.project.id) !== String(S.o.project || '') && typeof window.openApp === 'function'
			? '<p><button type="button" class="zjobs-btn" data-do="project"><i data-lucide="folder-open"></i><span>' + esc(word('openProject', 'Open the project')) + (d.project.code ? ' \u00b7 ' + esc(d.project.code) : '') + '</span></button></p>' : '';
		return access(d.access) + '<dl class="zjobs-facts">' +
			row(word('customer', 'Customer'), text(d.customer)) +
			row(word('business', 'Business'), text(d.business)) +
			row(word('address', 'Address'), d.address ? (url ? link(url, d.address) : esc(d.address)) : '') +
			row(word('phone', 'Phone'), d.phone ? (tel ? '<a href="tel:' + esc(tel) + '">' + esc(d.phone) + '</a>' : esc(d.phone)) : '') +
			row(word('when', 'When'), text(d.when || word('noWhen', 'Not scheduled')) + (d.moves && window.ZJOBBook && window.ZJOBBook.when ? ' <button type="button" class="zjobs-link" data-do="when">' + esc(d.when ? word('change', 'Change') : word('pickDay', 'Pick a day')) + '</button>' : '')) +
			row(word('shop', 'Shop'), text(d.ready)) +
			row(word('crm', 'In the CRM'), d.stage ? esc(d.stage.says) + (d.stage.says !== d.stage.stage ? ' <span class="zjobs-quiet">' + esc(d.stage.stage) + '</span>' : '') : '') +
			row(word('does', 'Does the work'), text(d.does)) +
			row(word('handed', 'Handed off by'), text(d.handed)) +
			row(word('cameFrom', 'Came from'), source(d)) +
			row(word('brand', 'Brand'), text(d.brand)) +
			row(word('qty', 'Quantity'), d.qty ? typed(d.qty) : '') +
			row(word('from', 'From'), text(d.from)) +
			row(word('words', 'About the job'), d.words ? '<span class="zjobs-lines">' + esc(d.words) + '</span>' : '') +
			'</dl>' + way + scope(d.scope) + place;
	}

	/* ---- where the customer came from --------------------------------------------------------------------------- */

	function askSource(me) {
		post('zjob_job_source', { id: me.id }).then(function (res) {
			if (S !== me || !res || !res.success || !res.data || !res.data.source || me.d.source.source) { return; }
			me.d.source.source = res.data.source;
			me.d.source.more = res.data.more || '';
			if (me.tab === 'overview') { draw(); }
		});
	}

	function pickSource() {
		var ui = kit(), me = S;
		var pick = ui.sheet({ title: word('whereFrom', 'Where did this customer come from?'), body: '<div class="zjobs"><p class="zjobs-quiet">' + esc(word('loading', 'Loading')) + '&hellip;</p></div>', actions: [{ label: word('cancel', 'Cancel') }] });
		var box = pick.body.firstChild;
		post('zjob_job_sources', { id: me.id }).then(function (res) {
			var d = res && res.success ? res.data : null;
			var names = (d && d.names) || [];
			if (!names.length) {
				box.innerHTML = '<p role="alert">' + esc(d ? word('noSources', 'There is no list to choose from. An administrator can write one in Settings → Zorderz Jobs.') : says(res)) + '</p>';
				return;
			}
			var now = String((me.d.source || {}).source || '').toLowerCase();
			box.innerHTML = (names.length > 8 ? '<input type="search" class="zjobs-find" aria-label="' + esc(word('filter', 'Type to find one')) + '" placeholder="' + esc(word('filter', 'Type to find one')) + '">' : '') +
				'<div class="zjobs-names">' + names.map(function (n) { return '<button type="button" class="zjobs-name" data-name="' + esc(n) + '" aria-pressed="' + (n.toLowerCase() === now ? 'true' : 'false') + '">' + esc(n) + '</button>'; }).join('') + '</div>' +
				(d.crm ? '<p class="zjobs-quiet">' + esc(word('toLead', 'It is written on the customer\'s lead in the CRM, so it counts there too.')) + '</p>' : '');
			var find = box.querySelector('.zjobs-find');
			if (find) {
				find.addEventListener('input', function () {
					var q = String(find.value || '').toLowerCase();
					box.querySelectorAll('.zjobs-name').forEach(function (b) { b.hidden = q !== '' && b.textContent.toLowerCase().indexOf(q) === -1; });
				});
			}
		});
		box.addEventListener('click', function (e) {
			var b = e.target.closest ? e.target.closest('.zjobs-name') : null;
			if (!b || b.disabled) { return; }
			box.querySelectorAll('.zjobs-name').forEach(function (x) { x.disabled = true; });
			pick.status(word('saving', 'Saving'), '');
			post('zjob_job_source_set', { id: me.id, source: b.getAttribute('data-name') }).then(function (res) {
				if (!res || !res.success) {
					pick.status(says(res), 'error');
					box.querySelectorAll('.zjobs-name').forEach(function (x) { x.disabled = false; });
					return;
				}
				pick.close();
				if (S !== me) { return; }
				me.d.source = { source: res.data.source, more: '', ask: false, can: true };
				if (me.tab === 'overview') { draw(); }
				say(res.data.message);
			});
		});
	}

	/* ---- notes ------------------------------------------------------------------------------------------------ */

	/* The Notes app's block for this job's Project, or '' where there is none. */
	function notesHere() {
		var N = window.ZDZNotes, d = S && S.d;
		return d && d.notes_on && N && typeof N.slot === 'function' ? N.slot('project', d.notes_on, { job: d.notes_crm ? S.id : 0 }) : '';
	}

	function note(n, more) {
		return '<div class="zjobs-note"><div class="zjobs-note-top"><strong>' + esc(n.by) + '</strong>' + (n.team ? ' <span class="zjobs-this">' + esc(word('team', 'Team')) + '</span>' : '') + (n.crm ? ' <span class="zjobs-this">' + esc(word('inCrm', 'In the CRM')) + '</span>' : '') + '<span class="zjobs-quiet">' + esc(n.when) + '</span></div>' +
			'<p class="zjobs-lines">' + esc(n.words) + '</p>' + (n.can_remove ? '<button type="button" class="zjobs-link" data-do="note-remove" data-note="' + (parseInt(n.id, 10) || 0) + '">' + esc(word('remove', 'Remove')) + '</button>' : '') + (more || '') + '</div>';
	}

	function notes(d) {
		var slot = notesHere();
		var kept = d.notes || [];
		var was = drafts[S.id] || {};
		var form = slot ? '' : '<div class="zjobs-form"><label for="zjobs-words">' + esc(word('addNote', 'Add a note')) + '</label>' +
			'<textarea id="zjobs-words" data-zdz-typed="no" rows="3" maxlength="2000" placeholder="' + esc(word('noteHint', 'What happened, what is needed, what to watch out for')) + '">' + esc(was.words || '') + '</textarea>' +
			(d.solo && !d.notes_crm ? '' : '<label class="zjobs-tick"><input type="checkbox" data-note-team' + (was.team ? ' checked' : '') + '><span>' + esc(word('shareTeam', 'Share with the team')) + '</span></label>') +
			(d.notes_crm ? '<label class="zjobs-tick"><input type="checkbox" data-note-crm' + (was.crm ? ' checked' : '') + '><span>' + esc(word('copyCrm', 'Copy it to the CRM too')) + '</span></label>' : '') +
			(d.solo && !d.notes_crm ? '' : '<p class="zjobs-quiet">' + esc(d.notes_crm ? word('noteCrm', 'A note is for the people of this job, unless you share it. Only a shared one can be copied to the CRM.') : word('notePlain', 'A note is for the people of this job, unless you share it.')) + '</p>') +
			'<button type="button" class="zjobs-btn is-main" data-do="note-save">' + esc(word('saveNote', 'Save the note')) + '</button></div>';
		return (slot || form) + (kept.length ? '<section class="zjobs-sec">' + (slot ? '<h3>' + esc(word('keptHere', 'Kept with this job')) + '</h3>' : '') + kept.map(function (n) {
			return note(n, (n.answers || []).length ? '<div class="zjobs-answers">' + n.answers.map(function (a) { return note(a); }).join('') + '</div>' : '');
		}).join('') + '</section>' : (slot ? '' : '<p class="zjobs-quiet">' + esc(word('noNotes', 'No notes yet.')) + '</p>'));
	}

	/* Only a shared note can go to the CRM. */
	function ticks() {
		var team = part('[data-note-team]'), crm = part('[data-note-crm]');
		if (!team || !crm) { return; }
		crm.disabled = !team.checked;
		if (!team.checked) { crm.checked = false; }
	}

	/* What was typed and not saved stays, for the next time this job's notes are drawn. */
	function keepDraft(me) {
		var t = me && me.sheet ? me.sheet.body.querySelector('#zjobs-words') : null;
		if (!t) { return; }
		var tick = function (k) { var x = me.sheet.body.querySelector('[data-note-' + k + ']'); return !!(x && x.checked); };
		if (String(t.value || '').trim()) { drafts[me.id] = { words: t.value, team: tick('team'), crm: tick('crm') }; } else { delete drafts[me.id]; }
	}

	function saveNote(b) {
		var me = S, t = part('#zjobs-words');
		if (!t || !String(t.value || '').trim()) { say(word('writeFirst', 'Write something first.'), true); return; }
		keepDraft(me);
		var was = drafts[me.id];
		b.disabled = true;
		say(word('saving', 'Saving') + '\u2026');
		post('zjob_job_note_add', { id: me.id, words: was.words, team: was.team ? 1 : '', crm: was.crm ? 1 : '' }).then(function (res) {
			var ok = !!(res && res.success);
			var typed = me.sheet.body.querySelector('#zjobs-words');
			if (ok && (!typed || typed.value === was.words)) { // more typed meanwhile is another note
				if (typed) { typed.value = ''; }
				delete drafts[me.id];
			}
			if (S !== me) { return; }
			b.disabled = false;
			if (!ok) { say(says(res), true); return; }
			keepDraft(me);
			take(res.data);
			say(res.data.message);
		});
	}

	function removeNote(b) {
		var me = S;
		if (b.getAttribute('data-sure') !== '1') {
			b.setAttribute('data-sure', '1');
			b.textContent = word('removeSure', 'Remove it?');
			setTimeout(function () { if (!b.disabled) { b.removeAttribute('data-sure'); b.textContent = word('remove', 'Remove'); } }, 4000);
			return;
		}
		b.disabled = true;
		post('zjob_job_note_remove', { id: me.id, note: b.getAttribute('data-note') }).then(function (res) {
			if (S !== me) { return; }
			if (!res || !res.success) { b.disabled = false; say(says(res), true); return; }
			keepDraft(me);
			take(res.data);
			say(res.data.message);
		});
	}

	/* ---- history ----------------------------------------------------------------------------------------------- */

	function history(d) {
		var all = d.history || [];
		if (!all.length) { return '<p class="zjobs-quiet">' + esc(word('noHistory', 'Nothing has happened on this job yet.')) + '</p>'; }
		return '<ol class="zjobs-time">' + all.map(function (l) {
			return '<li><span class="zjobs-lines">' + esc(l.words) + '</span><span class="zjobs-quiet">' + esc([l.by, l.when].filter(Boolean).join(' \u00b7 ')) + '</span></li>';
		}).join('') + '</ol>';
	}

	/* ---- presses ----------------------------------------------------------------------------------------------- */

	function pressed(e) {
		var t = e.target.closest ? e.target.closest('.zjobs-tab') : null;
		if (t) { show(t.getAttribute('data-tab')); return; }
		var b = e.target.closest ? e.target.closest('[data-do]') : null;
		if (!b || b.disabled) { return; }
		var what = b.getAttribute('data-do');
		if (what === 'note-save') { saveNote(b); }
		if (what === 'note-remove') { removeNote(b); }
		if (what === 'source') { pickSource(); }
		if (what === 'when') { window.ZJOBBook.when(S.id); }
		if (what === 'project') { toProject(String(S.d.project.id)); }
	}

	/* The sheet takes its entry out of the browser's history as it closes; the app is opened once that is through. */
	function toProject(id) {
		var done = false;
		var go = function () {
			if (done) { return; }
			done = true;
			window.removeEventListener('popstate', go);
			setTimeout(function () { window.openApp('projects', { project_id: id }); }, 0);
		};
		window.addEventListener('popstate', go);
		setTimeout(go, 400);
		S.sheet.close();
	}

	/* Its day changed while it is open here. */
	document.addEventListener('zdz:schedule-changed', function (e) {
		var me = S, x = (e && e.detail) || {};
		if (!me || !me.d || !me.d.moves || String(x.id) !== String(me.id)) { return; }
		post('zjob_job_sheet', { id: me.id }).then(function (res) {
			if (S !== me || !res || !res.success) { return; }
			keepDraft(me);
			take(res.data);
		});
	});

	/* A photo was taken, added or taken off: the number on the tab, and the photos when the job is opened there again. */
	document.addEventListener('zjob_job_photos', function (e) {
		var x = (e && e.detail) || {};
		if (!S || !S.d || S.id !== x.id || !Array.isArray(x.media)) { return; }
		S.d.media = x.media;
		drawTabs();
	});

	window.ZJOBSheet = { open: open };
})();
