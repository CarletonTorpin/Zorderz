/**
 * Zorderz Jobs - Estimates bridge (UI).
 *
 * Adds a "Send as jobs" control to the Estimates app from this side, the way the
 * Jobs item is added to the main bar, so Estimates works without Jobs. On a
 * saved estimate (History row) it opens a picker: choose line items, an assignee,
 * and a per-line component, then POSTs to the Jobs `create_from_estimate`
 * endpoint (which owns job creation + the CRM mirror + address/phone resolve).
 *
 * Data flow (all structured, no DOM scraping of line data):
 *   history row  --data-id-->  zest_detail (the Estimates app's own AJAX)
 *                --lines+customer+ns_lead+ns_contact-->  zjob_create_from_estimate
 *
 * Requires window.zjob (localized by the Jobs app) and window.zestWidget (the
 * Estimates app's localized config, for its nonce). Degrades to a no-op if either
 * is absent.
 *
 * ONE PERSON (zjob.solo): the whole estimate becomes one job. One sheet says what the work is and asks when, how long, and
 * for a note: no list of lines to tick, nobody to assign it to. The time can wait.
 *
 * @package Zorderz\Jobs
 */
(function () {
	'use strict';

	var J = window.zjob || null;         // { ajaxurl, nonce, canHandoff }
	if (!J || !J.ajaxurl || !J.nonce) { return; }
	if (J.canHandoff !== '1' && J.canHandoff !== true && J.canHandoff !== 1) { return; }

	var COMPONENTS = (function () {
		var c = (J && J.components) ? J.components : { service: 'Service', other: 'Other' };
		return Object.keys(c).map(function (k) { return [k, c[k]]; });
	})();

	var STATUS_LABEL = { open: 'Open', in_progress: 'In progress', done: 'Done', cancelled: 'Cancelled' };

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}

	/* A repair/service line is treated as service work; the server re-classifies
	   via the Item Engine filter. */
	function guessComponent(text) {
		var t = (text || '').toLowerCase();
		if (/repair|service|\bfix\b/.test(t)) { return 'service'; }
		return 'other';
	}

	/* Stable line signature - MUST match ZJOB_Jobs::line_sig() in PHP. Used to
	   match a current estimate line to an already-created job (dedup) and to flag
	   orphans (a job whose source line no longer exists). */
	function lineSig(desc, sub, dims, qty) {
		var norm = function (s) { return String(s == null ? '' : s).toLowerCase().trim().replace(/\s+/g, ' '); };
		return Array.from(norm((desc || '') + ' ' + (sub || '')) + '||' + norm(dims) + '||q' + countOf(qty)).slice(0, 191).join('');   // by whole letters
	}

	/* How many, as a job keeps it (ZJOB_Jobs::count_of): 1.5 hours are 1.5. */
	function countOf(v) { return Math.max(0, Math.round((parseFloat(v) || 0) * 100) / 100); }

	/* The same as somebody of this business writes it: "1,5" where the decimal mark is a comma. */
	function typed(n) { var K = window.ZDZ && window.ZDZ.ui; return K && K.typedNumber ? K.typedNumber(String(n)) : String(n); }

	function estCfg() { return window.zestWidget || null; }
	/* One person runs everything here, and this page has the sheet. WordPress hands a yes over as "1". */
	function solo() { return (J.solo === '1' || J.solo === true || J.solo === 1) && !!(window.ZDZ && window.ZDZ.ui && window.ZDZ.ui.sheet); }

	function jobsPost(action, data) {
		var body = new URLSearchParams();
		body.set('action', action);
		body.set('nonce', J.nonce);
		Object.keys(data || {}).forEach(function (k) { body.set(k, data[k]); });
		return fetch(J.ajaxurl, {
			method: 'POST', credentials: 'same-origin',
			headers: { 'X-Requested-With': 'XMLHttpRequest' }, body: body
		}).then(function (r) { return r.json(); });
	}

	function estPost(action, data) {
		var T = estCfg();
		if (!T || !T.ajaxurl) { return Promise.reject(new Error('no estimates config')); }
		var body = new URLSearchParams();
		body.set('action', action);
		body.set('nonce', T.nonce || '');
		Object.keys(data || {}).forEach(function (k) { body.set(k, data[k]); });
		return fetch(T.ajaxurl, {
			method: 'POST', credentials: 'same-origin',
			headers: { 'X-Requested-With': 'XMLHttpRequest' }, body: body
		}).then(function (r) { return r.json(); });
	}

	/* ---- assignee roster (cached) ------------------------------------------ */
	var assigneesCache = null;
	function loadAssignees() {
		if (assigneesCache) { return Promise.resolve(assigneesCache); }
		return jobsPost('zjob_assignees', {}).then(function (res) {
			assigneesCache = (res && res.success && res.data && res.data.assignees) || [];
			return assigneesCache;
		}).catch(function () { return []; });
	}

	/* ---- inject the "Send as jobs" button into history action rows -------- */
	function injectHistory() {
		// History rows render as .zest-row[data-id] inside #zest-history-list; append a
		// "Send as job" control to each (idempotent). The row itself is clickable, so the
		// button stops propagation on click.
		var rows = document.querySelectorAll('#zest-history-list .zest-row[data-id], .zest-w-list .zest-row[data-id]');
		for (var i = 0; i < rows.length; i++) {
			var row = rows[i];
			if (row.hasAttribute('data-test')) { continue; } // a Privacy View account's test estimate is nobody's job
			if (row.querySelector('.zjobx-send')) { continue; } // idempotent
			var id = row.getAttribute('data-id');
			if (!id) { continue; }
			var b = document.createElement('button');
			b.type = 'button';
			b.className = 'zest-btn zjobx-send';
			b.setAttribute('data-id', id);
			if (solo()) {
				if (!/^\d+$/.test(id) || !look(row, id)) { continue; }
				var says = label(id, row.closest('#zest-open-list'), row.hasAttribute('data-unsent'));
				if (!says) { done(row, id); continue; }   // not known yet, or nothing is left to do: a later look puts it here
				b.textContent = says;
			} else {
				b.innerHTML = '<span class="zjobx-send-ic">&rarr;</span> Send as job';
			}
			(function (eid) {
				b.addEventListener('click', function (e) {
					e.preventDefault(); e.stopPropagation();
					if (solo() && e.currentTarget.textContent === SEND && window.ZESTDash) { window.ZESTDash.openEstimate(parseInt(eid, 10), '', { todo: 'send' }); return; }
					openPicker(eid);
				});
			})(id);
			row.appendChild(b);
		}
	}

	/* ---- the opened estimate ----------------------------------------------- */
	/* Its sheet has a place for what other apps can do with it, marked with its id. */
	function injectSheet() {
		var places = document.querySelectorAll('.zest-beside[data-estimate]');
		for (var i = 0; i < places.length; i++) {
			if (places[i].querySelector('.zjobx-send')) { continue; } // idempotent
			var b = document.createElement('button');
			b.type = 'button';
			b.className = 'zest-btn zjobx-send zjobx-send-sheet';
			if (solo()) {
				var eidS = places[i].getAttribute('data-estimate'), saysS = look(places[i], eidS) ? label(eidS, null) : '';
				if (!saysS || saysS === SEND || (saysS === YES && document.querySelector('.zest-said-yes'))) { done(places[i], eidS); continue; }   // "They said yes" stands under "Where it stands" already
				b.textContent = saysS;
			} else {
				b.innerHTML = '<span class="zjobx-send-ic">&rarr;</span> Send as job';
			}
			(function (eid) { b.addEventListener('click', function (e) { e.preventDefault(); openPicker(eid); }); })(places[i].getAttribute('data-estimate'));
			places[i].appendChild(b);
		}
	}

	/* One person: the button says what it does, by where the estimate stands. All the estimates on the page are asked about in one request. */
	var YES = 'They said yes', SEND = 'Send it', stands = {}, wanted = [], asking = null;
	/* One look for each row as it is drawn: what was known a moment ago may have changed since. false: nothing goes here. */
	function look(n, id) {
		var was = n.getAttribute('data-zjobx');
		if (was === 'none') { return false; }
		if (!was) { n.setAttribute('data-zjobx', 'asked'); if (stands[id] && Date.now() - stands[id].t > 3000) { delete stands[id]; } }
		ask(id);
		return true;
	}
	function done(n, id) { if (stands[id]) { n.setAttribute('data-zjobx', 'none'); } }
	function ask(id) {
		if (stands[id] || wanted.indexOf(id) !== -1) { return; }
		wanted.push(id);
		if (asking) { return; }
		asking = setTimeout(function () {
			var ids = wanted.slice(0, 120);
			jobsPost('zjob_of_estimates', { ids: ids.join(',') }).then(function (r) {
				var at = (r && r.success && r.data && r.data.at) || {};
				ids.forEach(function (i) { stands[i] = at[i] || { job: 0, yes: '' }; stands[i].t = Date.now(); });
			}).catch(function () { ids.forEach(function (i) { stands[i] = { job: 0, yes: '', t: Date.now() }; }); }).then(function () {
				wanted = wanted.filter(function (i) { return ids.indexOf(i) === -1; });
				asking = null;
				document.querySelectorAll('.zjobx-send[data-id]').forEach(function (b) { var says = label(b.getAttribute('data-id'), null); if (says) { b.textContent = says; } else if (b.parentNode) { b.parentNode.removeChild(b); } });
				tick();
			});
		}, 40);
	}
	/* open: it stands among the ones that wait for a yes, so that is the word until the answer is here; unsent: for a yes it has to go out first. '': nothing is left to do, or it is not known. */
	function label(id, open, unsent) {
		var s = stands[id];
		if (!s) { return open ? (unsent ? SEND : YES) : ''; }
		return s.job ? 'Open the job' : (s.yes === 'unsent' ? SEND : s.yes === 'billed' || s.yes === 'no' || s.yes === 'off' ? '' : (s.yes ? 'Make it a job' : YES));
	}
	/* "They said yes" on an opened estimate (Estimates, sheet.js): the day is asked for here, and the yes is recorded with it. */
	window.ZJOBYes = function (id) { if (!solo()) { return false; } openPicker(id); return true; };
	function alive(rollup) { return ((rollup && rollup.jobs) || []).filter(function (j) { return j.status !== 'cancelled'; }); }

	/* Jobs, on this estimate's own job. It opens under an estimate: that goes first, by its own button, which asks when something is not saved. */
	function openJob(rollup) {
		var above = document.querySelector('.zest-sheet-wrap'), x = above ? above.querySelector('.zest-sheet-close') : null;
		if (x) { x.click(); if (above.parentNode) { return; } }
		var one = alive(rollup)[0];
		window.openApp('jobs', one ? { job: one.id } : (rollup && rollup.project_id ? { project_id: rollup.project_id } : { bucket: 'present' }));
	}

	/* ---- picker modal ------------------------------------------------------ */
	/* types: the kind of work of each line, from the catalog, '' where it knows none. */
	function parseItems(d, types) {
		var items = d.items || d.items_json || d.line_items;
		if (typeof items === 'string') { try { items = JSON.parse(items); } catch (e) { items = []; } }
		if (!Array.isArray(items)) { items = []; }
		return items.map(function (it, i) {
			var desc = it.description || '';
			var sub = it.sub_description || '';
			var dims = it.dimensions || '';
			var qty = countOf(it.quantity || it.qty || 0);
			var known = (types && types[i]) || '';
			var comp = known || guessComponent(desc + ' ' + sub);
			var price = parseFloat(it.unit_price || it.price || 0) || 0;
			return {
				i: i, description: desc, sub: sub, dims: dims, qty: qty,
				skip: !price && isBookkeeping(desc), // where the work is, at no price: nothing to send
				price: price, component: comp,
				sig: lineSig(desc, sub, dims, qty),
				whole: lineSig(desc, sub, dims, Math.floor(qty)), // how a job made when counts were whole knows this line
				// default-check the handoff-likely lines (a kind of work the catalog names, priced)
				checked: (!!known || comp !== 'other') && price > 0
			};
		});
	}

	/* The same rule as the server's: a line that begins with one of these words. */
	function isBookkeeping(desc) {
		var d = String(desc || '').trim().toLowerCase();
		return ((window.zjob && window.zjob.bookkeeping) || []).some(function (w) {
			w = String(w).toLowerCase();
			return d.indexOf(w) === 0 && !/[\p{L}\p{N}]/u.test(d.charAt(w.length));
		});
	}

	function compSelect(idx, selected) {
		var there = COMPONENTS.some(function (c) { return c[0] === selected; });
		var opts = (there ? COMPONENTS : [[selected, selected === 'service' ? 'Service' : 'Other']].concat(COMPONENTS)).map(function (c) {
			return '<option value="' + c[0] + '"' + (c[0] === selected ? ' selected' : '') + '>' + esc(c[1]) + '</option>';
		}).join('');
		return '<select class="zjobx-comp" aria-label="Job type" data-idx="' + idx + '">' + opts + '</select>';
	}

	function closeModal() {
		var m = document.getElementById('zjobx-modal');
		if (m && m.parentNode) { m.parentNode.removeChild(m); }
		document.removeEventListener('keydown', onEsc);
	}
	function onEsc(e) { if (e.key === 'Escape') { closeModal(); } }

	function renderModal(d, items, assignees, rollup) {
		closeModal();
		var estNum = d.fb_estimate_num || d.estimate_number || '';
		var cust = d.customer_name || '';

		// Map already-created jobs by line signature (dedup + status badge + orphans).
		var jobs = (rollup && rollup.jobs) ? rollup.jobs : [];
		var sentBySig = {};
		jobs.forEach(function (jb) { if (jb.line_sig) { sentBySig[jb.line_sig] = jb; } });
		var currentSigs = {};
		items.forEach(function (it) {
			if (!sentBySig[it.sig] && sentBySig[it.whole]) { it.sent = sentBySig[it.whole]; currentSigs[it.whole] = true; }
			currentSigs[it.sig] = true;
		});
		var whole = jobs.filter(function (jb) { return jb.line_sig === '*' && jb.status !== 'cancelled'; })[0]; // made while one person ran everything: it holds every line
		var orphans = jobs.filter(function (jb) { return jb.line_sig && jb.line_sig !== '*' && !currentSigs[jb.line_sig]; }); // '*': a job of the whole estimate

		var rowsHtml = items.map(function (it) {
			if (it.skip) { return ''; }
			var sentJob = sentBySig[it.sig] || it.sent || whole;
			var checked = it.checked && !sentJob; // never default-check a line already sent
			var label = esc(it.description) + (it.sub ? ' <span class="zjobx-sub">' + esc(it.sub) + '</span>' : '');
			var meta = [];
			if (it.dims) { meta.push(esc(it.dims)); }
			if (it.qty) { meta.push('&times;' + esc(typed(it.qty))); }
			var sentBadge = sentJob
				? '<span class="zjobx-sent">Sent &middot; ' + esc(STATUS_LABEL[sentJob.status] || sentJob.status) + '</span>'
				: '';
			return '<tr class="zjobx-row' + (sentJob ? ' is-sent' : '') + '" data-idx="' + it.i + '">' +
				'<td class="zjobx-c-check"><input type="checkbox" class="zjobx-pick" data-idx="' + it.i + '"' + (checked ? ' checked' : '') + ' /></td>' +
				'<td class="zjobx-c-desc">' + label + sentBadge + (meta.length ? '<span class="zjobx-meta">' + meta.join(' &middot; ') + '</span>' : '') + '</td>' +
				'<td class="zjobx-c-comp">' + compSelect(it.i, it.component) + '</td>' +
				'</tr>';
		}).join('');

		var summaryHtml = '';
		if (rollup && rollup.total > 0) {
			var doneN = (rollup.counts && rollup.counts.done) || 0;
			var plural = rollup.total === 1 ? '' : 's';
			var bits = rollup.all_done
				? ('All ' + rollup.total + ' job' + plural + ' done')
				: (doneN + ' of ' + rollup.total + ' job' + plural + ' done');
			var orphanNote = orphans.length
				? ' &middot; <span class="zjobx-orphan">' + orphans.length + ' from changed/removed line' + (orphans.length === 1 ? '' : 's') + '</span>'
				: '';
			summaryHtml = '<div class="zjobx-rollup' + (rollup.all_done ? ' is-done' : '') + '">This estimate: ' + esc(bits) + orphanNote + '</div>';
		}

		var alone = assignees.length === 1 && assignees[0].me; // one person runs everything: nothing to choose
		var asnOpts = (alone ? '' : '<option value="">Select a specialist&hellip;</option>') + assignees.map(function (a) {
			return '<option value="' + parseInt(a.id, 10) + '"' + (alone ? ' selected' : '') + '>' + esc(a.name) + '</option>';
		}).join('');

		var html =
			'<div class="zjobx-overlay" id="zjobx-modal">' +
			'<div class="zjobx-dialog" role="dialog" aria-label="Send estimate lines as jobs">' +
				'<div class="zjobx-head">' +
					'<div class="zjobx-title">Send as jobs</div>' +
					'<button type="button" class="zjobx-x" aria-label="Close">&times;</button>' +
				'</div>' +
				'<div class="zjobx-subhead">' + esc(cust) + (estNum ? ' &middot; estimate #' + esc(estNum) : '') + '</div>' +
				summaryHtml +
				'<div class="zjobx-body">' +
					'<table class="zjobx-table"><thead><tr>' +
						'<th></th><th>Line item</th><th>Job type</th>' +
					'</tr></thead><tbody>' + rowsHtml + '</tbody></table>' +
					'<div class="zjobx-field"><label>Assign to</label>' +
						'<select class="zjobx-assignee">' + asnOpts + '</select></div>' +
					'<div class="zjobx-field"><label>' + (alone ? 'Note for the job' : 'Note for the specialist') + ' <span class="zjobx-opt">(optional)</span></label>' +
						'<textarea class="zjobx-note" rows="2" placeholder="' + (alone ? 'Access, timing, what to bring.' : 'Access, timing, anything they need.') + '"></textarea></div>' +
				'</div>' +
				'<div class="zjobx-foot">' +
					'<span class="zjobx-status" aria-live="polite"></span>' +
					'<button type="button" class="zjobx-cancel">Cancel</button>' +
					'<button type="button" class="zjobx-send-go">Send jobs</button>' +
				'</div>' +
			'</div></div>';

		var wrap = document.createElement('div');
		wrap.innerHTML = html;
		var modal = wrap.firstChild;
		document.body.appendChild(modal);
		document.addEventListener('keydown', onEsc);

		modal.querySelector('.zjobx-x').addEventListener('click', closeModal);
		modal.querySelector('.zjobx-cancel').addEventListener('click', closeModal);
		modal.addEventListener('click', function (e) { if (e.target === modal) { closeModal(); } });
		modal.querySelector('.zjobx-send-go').addEventListener('click', function () {
			submit(d, items, modal);
		});
	}

	/* ---- one person: the whole estimate is one job ------------------------- */

	/* The hours a customer is charged for are how long it takes; without any, what the business usually takes. In half hours, a day at the most. */
	function hoursOf(items) {
		var h = items.reduce(function (sum, it) { return sum + (/\b(hours?|hrs?)\b/i.test(it.description + ' ' + it.sub) ? it.qty : 0); }, 0);
		return Math.min(12, Math.max(0.5, Math.ceil((h || (parseInt(J.usual_min, 10) || 60) / 60) * 2) / 2));
	}

	function field(label, node) {
		var l = document.createElement('label'), s = document.createElement('span');
		l.className = 'zjobx-one-field';
		s.textContent = label;
		l.appendChild(s);
		l.appendChild(node);
		return l;
	}

	function oneJob(d, items, rollup) {
		var ui = window.ZDZ.ui, above = document.querySelector('.zest-sheet-wrap'), num = d.fb_estimate_num || d.estimate_number || '';
		var work = items.filter(function (it) { return !it.skip && it.description; });
		if (alive(rollup).length) { openJob(rollup); return; }
		var body = document.createElement('div'), who = document.createElement('p'), list = document.createElement('ul');
		body.className = 'zjobx-one';
		who.className = 'zjobx-one-who';
		who.textContent = [d.customer_name || '', num ? 'Estimate #' + num : ''].filter(Boolean).join(' \u00b7 ');
		body.appendChild(who);
		work.forEach(function (it) {
			var li = document.createElement('li');
			var per = /^(.*\S) \(per (hour|day|sq ft|sq yd|linear ft|ft|yard|gallon|bag|sheet|load|bundle|mile)\)$/.exec(it.description);   // "Labor (3 hours)", as it was said
			li.textContent = (per && it.qty ? per[1] + ' (' + typed(it.qty) + ' ' + per[2] + (it.qty === 1 || /(?:ft|yd)$/.test(per[2]) ? '' : 's') + ')' : (it.qty && it.qty !== 1 ? typed(it.qty) + ' \u00d7 ' : '') + it.description) + (it.sub ? ' (' + it.sub + ')' : '');
			list.appendChild(li);
		});
		body.appendChild(list);
		if (!work.length) { flashError(humanErr('no_lines')); return; }

		var day = document.createElement('input'), time = document.createElement('input'), long = document.createElement('select'), note = document.createElement('textarea'), row = document.createElement('div');
		day.type = 'date'; time.type = 'time'; time.step = (parseInt(J.step, 10) || 15) * 60; time.value = J.usual || '09:00';
		var now = new Date();
		day.min = now.getFullYear() + '-' + ('0' + (now.getMonth() + 1)).slice(-2) + '-' + ('0' + now.getDate()).slice(-2);
		if (ui.emptyDate) { ui.emptyDate(day, 'Choose a day'); }
		var chose = false;
		time.addEventListener('change', function () { chose = true; });
		day.addEventListener('change', function () {   // the usual hour is over by the evening: a job for today would be late the moment it is made
			if (chose) { return; }
			var t = new Date(), step = parseInt(J.step, 10) || 15, at = Math.ceil((t.getHours() * 60 + t.getMinutes() + 1) / step) * step, usual = J.usual || '09:00';
			var next = ('0' + Math.floor(at / 60)).slice(-2) + ':' + ('0' + at % 60).slice(-2);
			time.value = day.value === day.min && next > usual && at < 1440 ? next : usual;
		});
		var want = hoursOf(work);
		for (var h = 0.5; h <= 12; h += 0.5) {
			var o = document.createElement('option');
			o.setAttribute('value', String(h * 60));
			o.textContent = h < 1 ? '30 minutes' : typed(h) + (h === 1 ? ' hour' : ' hours');
			long.appendChild(o);
		}
		long.value = String(want * 60);
		note.rows = 2;
		note.placeholder = 'Access, parking, what to bring';
		row.className = 'zjobx-one-row';
		row.appendChild(field('Day', day));
		row.appendChild(field('Time', time));
		row.appendChild(field('How long', long));
		body.appendChild(row);
		var where = null;
		if (d.has_address === false) {   // nobody was asked for it before: it is needed from here on, for "Directions"
			where = document.createElement('input');
			where.type = 'text'; where.maxLength = 200; where.autocomplete = 'off';
			body.appendChild(field('Address (optional)', where));
		}
		body.appendChild(field('Note for the job (optional)', note));

		var make = function (on) {
			return jobsPost('zjob_create_from_estimate', {
				whole: 1, assigned_user_id: J.me, context_note: note.value || '',
				customer_name: d.customer_name || '', ns_lead_id: d.ns_lead_id || '', ns_contact_id: d.ns_contact_id || '',
				customer_address: where ? where.value.trim() : '',
				estimate_id: d.id || '', estimate_num: num,
				start_local: on ? day.value + ' ' + time.value : '', duration_min: long.value,
				lines_json: JSON.stringify(work.map(function (it) {
					return { description: it.description, sub_description: it.sub, dimensions: it.dims, quantity: it.qty, unit_price: it.price, component: it.component, line_index: it.i };
				}))
			}).then(function (res) {
				if (!res || !res.success) { throw new Error(humanErr(res && res.data && res.data.message)); }
				var id = String(parseInt(d.id, 10) || '');
				stands[id] = { job: res.data.id || 1, yes: 'yes', t: Date.now() };
				document.querySelectorAll('.zest-beside[data-estimate="' + id + '"] .zjobx-send, .zjobx-send[data-id="' + id + '"]').forEach(function (b) { b.textContent = 'Open the job'; });
				document.dispatchEvent(new CustomEvent('zjob_estimate_job', { detail: { estimate_id: id, job: res.data.id || 0 } }));   // the estimate reads itself again: its customer said yes
				if (res.data.visit && window.ZJOBBook && window.ZJOBBook.told) { window.ZJOBBook.told(res.data.visit, document.querySelector('.zest-sheet-wrap')); }   // over the estimate as it was drawn anew
				 else if (window.showToast) { window.showToast(res.data.message, 4000); }
			});
		};
		var asked = '', main;   // the time they were asked about: what stands there already is said once, as where a visit is booked
		[day, time, long].forEach(function (n) { n.addEventListener('change', function () { asked = ''; if (main) { main.textContent = 'Book it'; } }); });
		main = ui.sheet({ title: 'When do you go?', body: body, above: above, actions: [
			{ label: 'No day yet', kind: 'secondary', onClick: function () { return make(false); } },
			{ label: 'Book it', kind: 'primary', onClick: function () {
				if (!day.value) { throw new Error('Pick the day first, or press "No day yet".'); }
				if (!time.value) { throw new Error('Pick a time for that day.'); }
				var at = day.value + ' ' + time.value, B = window.ZJOBBook;
				if (asked === at || !B || !B.free) { return make(true); }
				return B.free(at, long.value).then(function (there) {
					if (!there) { return make(true); }
					asked = at;
					main.textContent = 'Book it anyway';
					throw new Error(there);
				});
			} }
		] }).el.querySelector('.zdz-sheet-actions .zdz-btn--primary');
	}

	function setStatus(modal, msg, kind) {
		var el = modal.querySelector('.zjobx-status');
		if (el) { el.textContent = msg; el.className = 'zjobx-status' + (kind ? ' is-' + kind : ''); }
	}

	function submit(d, items, modal) {
		var assignee = modal.querySelector('.zjobx-assignee').value;
		if (!assignee) { setStatus(modal, 'Pick a specialist to send to.', 'warn'); return; }

		// Gather checked lines + their (possibly overridden) component.
		var picked = [];
		modal.querySelectorAll('.zjobx-pick').forEach(function (cb) {
			if (!cb.checked) { return; }
			var idx = parseInt(cb.getAttribute('data-idx'), 10);
			var it = items[idx];
			if (!it) { return; }
			var sel = modal.querySelector('.zjobx-comp[data-idx="' + idx + '"]');
			picked.push({
				description: it.description, sub_description: it.sub, dimensions: it.dims,
				quantity: it.qty, unit_price: it.price,
				component: sel ? sel.value : it.component,
				line_index: it.i
			});
		});
		if (!picked.length) { setStatus(modal, 'Check at least one line to send.', 'warn'); return; }

		var btn = modal.querySelector('.zjobx-send-go');
		btn.disabled = true;
		setStatus(modal, 'Sending…', 'busy');

		jobsPost('zjob_create_from_estimate', {
			assigned_user_id: assignee,
			context_note: modal.querySelector('.zjobx-note').value || '',
			customer_name: d.customer_name || '',
			ns_lead_id: d.ns_lead_id || '',
			ns_contact_id: d.ns_contact_id || '',
			estimate_id: d.id || '',
			estimate_num: d.fb_estimate_num || d.estimate_number || '',
			lines_json: JSON.stringify(picked)
		}).then(function (res) {
			btn.disabled = false;
			if (res && res.success) {
				var d2 = res.data || {};
				setStatus(modal, (d2.message || 'Sent.'), 'ok');
				setTimeout(closeModal, 1400);
			} else {
				setStatus(modal, humanErr(res && res.data && res.data.message), 'err');
			}
		}).catch(function () {
			btn.disabled = false;
			setStatus(modal, 'Network error - try again.', 'err');
		});
	}

	function humanErr(code) {
		var m = {
			not_permitted: 'You do not have permission to send jobs.',
			bad_assignee: 'Pick a valid specialist.',
			no_lines: 'No lines to send.',
			not_job_lines: 'Those lines only say where the work is. Pick a line of work to send.',
			job_there: 'This estimate is a job already. Open Jobs to see it.',
			kiosk_forbidden: 'Not available on the shared device.'
		};
		return m[code] || (code ? String(code) : 'Something went wrong.');
	}

	/* What the catalog says each line is; none when it does not answer: then the plain guess counts. */
	function lineTypes(d) {
		var texts = parseItems(d).map(function (it) { return (it.description + ' ' + it.sub).trim(); });
		if (!texts.length) { return Promise.resolve([]); }
		return jobsPost('zjob_line_types', { lines_json: JSON.stringify(texts) }).then(function (r) {
			return (r && r.success && r.data && r.data.types) || [];
		}).catch(function () { return []; });
	}

	function openPicker(estimateId) {
		Promise.all([
			estPost('zest_detail', { id: estimateId }).then(function (res) {
				// fall back: try the alternate param name once
				return res && res.success && res.data ? res : estPost('zest_detail', { estimate_id: estimateId });
			}).then(function (res) {
				if (!res || !res.success || !res.data) { return null; }
				return lineTypes(res.data).then(function (types) { return { d: res.data, types: types }; });
			}),
			loadAssignees(),
			jobsPost('zjob_estimate_rollup', { estimate_id: estimateId }).catch(function () { return null; })
		]).then(function (r) {
			var rollup = (r[2] && r[2].success) ? r[2].data : null;
			if (!r[0]) { flashError('Could not load that estimate.'); return; }
			if (solo()) { oneJob(r[0].d, parseItems(r[0].d, r[0].types), rollup); return; }
			renderModal(r[0].d, parseItems(r[0].d, r[0].types), r[1], rollup);
		}).catch(function () { flashError('Could not load that estimate.'); });
	}

	function flashError(msg) {
		var t = document.createElement('div');
		t.className = 'zjobx-toast'; t.textContent = msg;
		document.body.appendChild(t);
		setTimeout(function () { if (t.parentNode) { t.parentNode.removeChild(t); } }, 3000);
	}

	/* ---- bootstrap (idempotent, mirrors nav.js) ---------------------------- */
	var mo = null;
	function tick() { injectHistory(); injectSheet(); }
	var due = false;
	function soon() { if (due) { return; } due = true; setTimeout(function () { due = false; tick(); }, 60); } // a page draws in many steps: look once after them
	function start() {
		tick();
		if (!mo) {
			mo = new MutationObserver(soon);
			try { mo.observe(document.body, { childList: true, subtree: true }); } catch (e) { /* non-fatal */ }
		}
	}

	if (document.readyState !== 'loading') { start(); }
	document.addEventListener('DOMContentLoaded', start);
	document.addEventListener('zdz_widgets_rendered', start);
	setTimeout(start, 800);
	setTimeout(start, 2000);
})();
