/**
 * Zorderz Prep - Upcoming production: the sold work coming up, each job's prep sheets and the day it must be ready by,
 * and a printable prep sheet (the estimate number, the town, the install day, what was sold, the sheet's steps, its boxes to
 * fill in for the job, and a row of them for each piece sold).
 *
 * The server works it all out (ZPREP_Upcoming); this draws it when the section is opened. Each job starts on its own sheet;
 * any other can be picked. "Refresh" reads the list again; what was picked stays, and so does the list when that fails.
 * Who it is for is offered from Team Roles and never chosen here: left blank, the paper has a line
 * to write the name on. Printing a prep sheet records nothing.
 *
 * @package Zorderz\Prep
 */
(function () {
	'use strict';

	function cfg() { return window.zprepWidgetData || {}; }
	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}
	function day(ymd) {
		var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(ymd || ''));
		if (!m) { return ''; }
		var d = new Date(+m[1], +m[2] - 1, +m[3]);
		try { return d.toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric' }); } catch (e) { return ymd; }
	}
	function post(action, data) {
		var body = new URLSearchParams();
		body.append('action', action);
		body.append('nonce', cfg().nonce || '');
		Object.keys(data || {}).forEach(function (k) { body.append(k, data[k]); });
		return fetch(cfg().ajaxurl || (window.ajaxurl || '/wp-admin/admin-ajax.php'), { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) { return r.json(); });
	}

	var S = { data: null, pick: {}, at: null, busy: false }; // pick: a job's key => { sheet, who } as somebody set them, kept while the page is; at: when the list was read

	function sheets() { return (S.data && S.data.sheets) || []; }
	function sheetOf(k) { return sheets().filter(function (x) { return x.key === k; })[0] || null; }
	function sheetLabel(k) { var s = sheetOf(k); return s ? s.label : k; }
	function option(value, text, chosen) { return '<option value="' + esc(value) + '"' + (String(value) === String(chosen) ? ' selected' : '') + '>' + esc(text) + '</option>'; }
	function group(label, inner) { return inner ? '<optgroup label="' + esc(label) + '">' + inner + '</optgroup>' : ''; }

	/* The sheets a job can have: its own first, then every other one. */
	function sheetOptions(it, chosen) {
		var own = (it.sheets || []).filter(sheetOf);
		var of = function (list) { return list.map(function (k) { return option(k, sheetLabel(k), chosen); }).join(''); };
		var rest = of(sheets().map(function (s) { return s.key; }).filter(function (k) { return own.indexOf(k) < 0; }));
		return (own.length ? '' : option('', 'Choose a sheet…', chosen)) + of(own) + (own.length ? group('Another sheet', rest) : rest);
	}
	function people(key) { return ((S.data && S.data.people) || {})[key] || { state: 'unset', can: [], learning: [] }; }
	function whoOptions(key, chosen) {
		var p = people(key), of = function (list) { return (list || []).map(function (x) { return option(x.id, x.name, chosen); }).join(''); };
		return option('', 'Leave blank (write it in)', chosen) + of(p.can) + group('Learning', of(p.learning));
	}
	function whoHint(key) {
		return { none: 'Nobody is marked for this in Team Roles yet.', missing: 'Team Roles did not say who can.' }[people(key).state] || '';
	}
	function whoName(key, id) {
		var p = people(key), hit = (p.can || []).concat(p.learning || []).filter(function (x) { return String(x.id) === String(id); })[0];
		return id && hit ? hit.name : '';
	}
	/* What is picked for a job now. A sheet that is no longer there falls back to the job's own first one. */
	function picked(it) {
		var p = S.pick[it.key] || {}, key = p.sheet && sheetOf(p.sheet) ? p.sheet : ((it.sheets || []).filter(sheetOf)[0] || '');
		return { sheet: key, who: p.sheet === key || !p.sheet ? (p.who || '') : '' };
	}
	function pickHtml(it, i) {
		var p = picked(it), hint = whoHint(p.sheet);
		return '<div class="zprep-up-pick" data-up="' + i + '"><label>Prep sheet<select data-up-sheet>' + sheetOptions(it, p.sheet) + '</select></label>' +
			'<label>For<select data-up-who' + (p.sheet ? '' : ' disabled') + '>' + whoOptions(p.sheet, p.who) + '</select></label>' +
			'<button type="button" class="zprep-w-btn zprep-w-btn-secondary" data-up-print' + (p.sheet ? '' : ' disabled') + '>Print the sheet</button>' +
			'<span class="zprep-up-when" data-up-hint' + (hint ? '' : ' hidden') + '>' + esc(hint) + '</span></div>';
	}

	function clock(t) {
		try { return t.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' }); } catch (e) { return ''; }
	}
	function bar(words, press) {
		return '<div class="zprep-up-bar"><span class="zprep-up-when" data-up-said role="status">' + esc(words) + '</span>' +
			'<button type="button" class="zprep-w-btn zprep-w-btn-secondary" data-up-refresh>' + esc(press) + '</button></div>';
	}

	function render(box) {
		var d = S.data;
		var days = (d.days || []).filter(function (r) {
			return Object.keys(r.sheets).some(function (k) { return r.sheets[k].over; });
		}).map(function (r) {
			return '<div class="zprep-up-over">' + esc(day(r.day)) + ': ' + Object.keys(r.sheets).filter(function (k) { return r.sheets[k].over; }).map(function (k) {
				return esc(sheetLabel(k)) + ' ' + r.sheets[k].count + ' of ' + r.sheets[k].capacity;
			}).join(', ') + '</div>';
		}).join('');
		var items = (d.items || []).map(function (it, i) {
			return '<div class="zprep-up-item' + (it.late ? ' is-late' : '') + '"><div class="zprep-up-top"><strong>' + esc(it.number ? '#' + it.number : 'Project') + '</strong>' +
				'<span>' + esc([it.city, it.installer].filter(Boolean).join(' · ')) + '</span></div>' +
				'<div class="zprep-up-when">' + (it.install_day ? 'Install ' + esc(day(it.install_day)) : 'Not booked yet') +
				(it.prep_by ? ' · ready by ' + esc(day(it.prep_by)) + (it.late ? ' (late)' : '') : '') + '</div>' +
				((it.sheets || []).length ? '' : '<div class="zprep-up-when">No sheet is set for this kind of work. Pick one, if one fits.</div>') +
				(sheets().length ? pickHtml(it, i) : '') + '</div>';
		}).join('');
		box.innerHTML = bar(clock(S.at) ? 'As of ' + clock(S.at) : '', 'Refresh') + days + (items || '<div class="zprep-w-hint">Nothing sold is coming up.</div>');
	}

	/* How many rows a sheet gets for its pieces: one for each sold, and a few to spare. */
	function unitRows(it) {
		var n = (it.lines || []).reduce(function (sum, l) { var q = Math.round(Number(l.qty)); return sum + (q > 0 ? q : 1); }, 0);
		return Math.max(3, Math.min(24, n));
	}
	function boxes(s, it) {
		var out = '';
		if ((s.fields || []).length) {
			out += '<h2>This job</h2><table class="f"><tbody>' + s.fields.map(function (f) { return '<tr><th>' + esc(f) + '</th><td></td></tr>'; }).join('') + '</tbody></table>';
		}
		if ((s.unit_fields || []).length) {
			var row = '<td></td>' + s.unit_fields.map(function () { return '<td></td>'; }).join(''), body = '';
			for (var i = 1, n = unitRows(it); i <= n; i++) { body += '<tr>' + row.replace('<td></td>', '<td class="n">' + i + '</td>') + '</tr>'; }
			out += '<h2>' + esc(s.unit ? 'Each ' + s.unit : 'Each piece') + '</h2><table class="u"><thead><tr><th class="n">#</th>' + s.unit_fields.map(function (f) { return '<th>' + esc(f) + '</th>'; }).join('') + '</tr></thead><tbody>' + body + '</tbody></table>';
		}
		return out;
	}

	function printSheet(it, key, who) {
		var s = sheetOf(key) || { label: key, steps: [] };
		var w = window.open('', '_blank');
		if (!w) { return; }
		var html = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' + esc(s.label) + '</title><style>' +
			'body{font:14px/1.4 -apple-system,Segoe UI,Roboto,sans-serif;margin:24px;color:#111}h1{font-size:20px;margin:0 0 4px}' +
			'.m{color:#444;margin-bottom:12px}table{border-collapse:collapse;width:100%}td,th{border:1px solid #999;padding:6px;text-align:left;vertical-align:top}' +
			'.f th{width:35%;font-weight:600}.f td,.u td{height:22px}.n{width:24px}tr{break-inside:avoid}' +
			'ol{padding-left:20px}.sig{margin-top:24px;display:flex;gap:32px}</style></head><body>' +
			'<h1>' + esc((cfg().letterhead ? cfg().letterhead + ' · ' : '') + s.label) + '</h1>' +
			'<div class="m">' + esc(it.number ? 'Estimate #' + it.number : '') + (it.city ? ' · ' + esc(it.city) : '') +
			(it.install_day ? ' · Install ' + esc(day(it.install_day)) : '') + (it.prep_by ? ' · Ready by ' + esc(day(it.prep_by)) : '') + '</div>' +
			'<div class="m"><strong>For:</strong> ' + (who ? esc(who) : '____________________') + '</div>' +
			'<h2>What was sold</h2><table><thead><tr><th>Qty</th><th>Item</th><th>Details</th></tr></thead><tbody>' +
			(it.lines || []).map(function (l) { return '<tr><td>' + esc(l.qty) + '</td><td>' + esc(l.name) + '</td><td>' + esc(l.description) + '</td></tr>'; }).join('') +
			'</tbody></table>' + boxes(s, it) + ((s.steps || []).length ? '<h2>Steps</h2><ol>' + s.steps.map(function (x) { return '<li>' + esc(x) + '</li>'; }).join('') + '</ol>' : '') +
			'<div class="sig"><div>Prepared by: ________________</div><div>Date: __________</div></div></body></html>';
		w.document.open();
		w.document.write(html);
		w.document.close();
		w.focus();
		try { w.print(); } catch (e) { /* the person prints from the window */ }
	}

	/* Reads the list, once at a time. A list that is there stays there until the next one is. */
	function load(box) {
		if (S.busy) { return; }
		S.busy = true;
		var btn = box.querySelector('[data-up-refresh]'), held = !!btn && document.activeElement === btn;
		if (S.data && btn) {
			btn.disabled = true;
			btn.textContent = 'Refreshing…';
		} else {
			box.innerHTML = '<div class="zprep-w-hint">Loading…</div>';
		}
		var failed = function (words) {
			if (S.data) {
				render(box);
				box.querySelector('[data-up-said]').textContent = 'Could not be refreshed.' + (clock(S.at) ? ' This is from ' + clock(S.at) + '.' : '');
				return;
			}
			box.innerHTML = '<div class="zprep-w-error" style="display:block">' + esc(words || 'Upcoming production could not be loaded.') + '</div>' + bar('', 'Try again');
		};
		post('zprep_upcoming', {}).then(function (res) {
			if (!res || !res.success) { failed(res && res.data && res.data.message); return; }
			S.data = res.data;
			S.at = new Date();
			render(box);
		}).catch(function () { failed(''); }).then(function () {
			S.busy = false;
			btn = box.querySelector('[data-up-refresh]');
			if (held && btn) { btn.focus(); }
		});
	}

	function init() {
		var det = document.getElementById('zprep-w-upcoming');
		if (!det || det.dataset.zupInited) { return; }
		det.dataset.zupInited = '1';
		var box = document.getElementById('zprep-w-upcoming-body');
		det.addEventListener('toggle', function () { if (det.open && !S.data) { load(box); } });
		var jobOf = function (el) {
			var row = el.closest ? el.closest('.zprep-up-pick') : null;
			return row && S.data ? { row: row, it: S.data.items[parseInt(row.getAttribute('data-up'), 10)] } : null;
		};
		box.addEventListener('click', function (e) {
			if (e.target.closest('[data-up-refresh]')) { load(box); return; }
			var j = e.target.closest('[data-up-print]') && jobOf(e.target);
			if (!j || !j.it) { return; }
			var p = picked(j.it);
			if (p.sheet) { printSheet(j.it, p.sheet, whoName(p.sheet, p.who)); }
		});
		box.addEventListener('change', function (e) {
			var j = jobOf(e.target);
			if (!j || !j.it) { return; }
			if (e.target.hasAttribute('data-up-who')) { S.pick[j.it.key] = { sheet: picked(j.it).sheet, who: e.target.value }; return; }
			if (!e.target.hasAttribute('data-up-sheet')) { return; }
			S.pick[j.it.key] = { sheet: e.target.value, who: '' }; // another sheet asks for another skill
			var who = j.row.querySelector('[data-up-who]'), hint = j.row.querySelector('[data-up-hint]'), said = whoHint(e.target.value);
			who.innerHTML = whoOptions(e.target.value, '');
			who.disabled = !e.target.value;
			j.row.querySelector('[data-up-print]').disabled = !e.target.value;
			hint.textContent = said;
			hint.hidden = !said;
		});
	}

	document.addEventListener('zdz_widgets_rendered', init);
	document.addEventListener('DOMContentLoaded', init);
	init();
})();
