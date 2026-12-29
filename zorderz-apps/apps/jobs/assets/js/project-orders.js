/**
 * Zorderz Jobs - material orders, and the materials desk.
 *
 * The order panel of an opened Project (and of the shop's own stock on the desk), and the desk itself: shop stock,
 * supplier invoices, our details on supplier forms, who orders, and how PO numbers read. The server decides every
 * button; this draws them and sends what the person did.
 *
 * The row that starts an order shows straight away only where what was sold calls for a supplier's order (the server
 * says: orders.sold_needs). On any other job the order panel is one line, "Order something for this job", and a press
 * opens exactly what was there. Hidden, never removed; nothing the server checks depends on it.
 *
 * Its words come with the page (zjobProjects.words, ZJOB_Project_Orders::screen_words()); the plain English beside each key
 * here is only what stands in when a word did not come.
 *
 * window.ZJOBProjectOrders, which projects.js asks:
 *   panel( view, readOnly, projectId )  the panel's markup
 *   bind( el, view, done )              once it is on the page: done( view ) hears of every answer of the server
 *   act( section, button )              a press inside it
 *   busy()                              is somebody in the middle of an order?
 *   loadDesk( root ), deskAct( root, button )
 *   html, state                         the panel's markup without its place, and which Project's line was pressed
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

	/* startOpen: the Project on which "Order something for this job" was pressed. */
	var state = { startOpen: '' };

	/* ---- material orders (a Project's, or the shop's own stock on the desk) ------------------------------------
	   One panel per section: <section class="zprj-orders" data-project="...">. The server decides every button and says
	   what comes next; this draws it and sends what the person did.

	   EDITING. An open order may be edited (each field as the form defines it). What was filled in from the estimate is
	   marked until somebody changes it, and a field that says something else than the other side confirmed says what
	   theirs was. An edit is kept here, with the revision it began at, until it is saved or given up: reading the page
	   again never takes it away, and when somebody else saved the order meanwhile the person is asked whose stands. */
	var edits = {}; // order id => { rev, body, stale }
	var says = {};  // order id (or '') => { text, html, bad }
	var infos = {}; // Project id => what a start said of the estimate's lines
	var answers = {}; // order id + ':' + check => an answer being written
	var lastDay = {}; // order id => the day it was ordered, before "Ordered" was taken back
	var found = {}; // order id => jobs a warranty order may name

	/* The server's words with %s, %1$s, %d filled in. */
	function t(key, plain) {
		var args = Array.prototype.slice.call(arguments, 2), n = 0;
		return word(key, plain).replace(/%(?:(\d)\$)?[sd]/g, function (m, at) { var v = args[at ? at - 1 : n++]; return v == null ? '' : String(v); });
	}

	function money(v) {
		if (v == null) { return ''; }
		return window.ZDZ && window.ZDZ.ui && typeof window.ZDZ.ui.money === 'function' ? window.ZDZ.ui.money(v) : Number(v).toFixed(2);
	}

	function clone(x) { return JSON.parse(JSON.stringify(x)); }

	function shown(f, v) {
		if (v === '' || v == null) { return ''; }
		if (f.type === 'choice') { for (var i = 0; i < (f.options || []).length; i++) { if (String(f.options[i][0]) === String(v)) { return f.options[i][1]; } } }
		return String(v);
	}

	function btn(act, o, label, more, cls) {
		return '<button type="button" class="zprj-btn' + (cls ? ' ' + cls : '') + '" data-act="' + act + '"' + (o ? ' data-order="' + esc(o.id) + '"' : '') + (more || '') + '>' + esc(label) + '</button>';
	}

	/* ---- where it stands ------------------------------------------------- */
	function stepsHtml(o) {
		if (o.track && o.track.length) {
			return '<ol class="zprj-track">' + o.track.map(function (x) {
				return '<li class="is-' + esc(x.state) + '"><b>' + esc(x.label) + '</b> <span>' + esc(x.said) + '</span></li>';
			}).join('') + '</ol>';
		}
		var s = o.steps || {};
		return '<div class="zprj-steps">' +
			'<span class="' + (s.first ? 'is-done' : '') + '">' + esc(o.stock ? t('ordApproved', 'Approved') : t('ordSold', 'Sold')) + '</span>' +
			'<span class="' + (s.checked ? 'is-done' : '') + '">' + esc(t('ordChecked', 'Checked')) + '</span>' +
			'<span class="' + (s.ordered ? 'is-done' : '') + '">' + esc(t('ordOrdered', 'Ordered')) + '</span></div>';
	}

	/* Shop stock: who asked and why, and the answer, or the buttons to give one. */
	function approvalHtml(o, v, ro) {
		var a = o.approval;
		if (!a) { return ''; }
		var html = '<div class="zprj-ord-apv"><p>' + esc(t('ordAskedBy', 'Asked for by %s:', a.asked_by || t('ordSomebody', 'somebody'))) + ' ' + esc(a.why) + '</p>';
		if (a.changed) {
			html += '<p class="zprj-why">' + esc(t('ordChanged', 'It was changed after it was approved, so it needs a yes again.')) + '</p>';
		} else if (a.state !== 'asked') {
			html += '<p>' + esc(a.state === 'approved' ? t('ordYes', 'Approved.') : t('ordNo', 'Declined.')) + (a.answer ? ' ' + esc(a.answer) : '') + '</p>';
		}
		if (!ro && v.approver && o.status === 'open' && !edits[o.id]) {
			html += '<div class="zprj-actions"><input type="text" class="zprj-in zprj-apv-why" maxlength="300" data-order="' + esc(o.id) + '" aria-label="' + esc(t('ordAnswer', 'Your answer')) + '" placeholder="' + esc(t('ordAnswerHint', 'A word to whoever asked (needed to decline)')) + '">' +
				(a.state === 'approved' ? '' : btn('approve', o, t('ordApprove', 'Approve'), ' data-yes="1" data-rev="' + esc(o.rev) + '"', 'zprj-btn-primary')) +
				(a.state === 'declined' ? '' : btn('approve', o, t('ordDecline', 'Decline'), ' data-yes="" data-rev="' + esc(o.rev) + '"', 'zprj-btn-ghost')) + '</div>';
		}
		return html + '</div>';
	}

	/* ---- check before you confirm ----------------------------------------
	   Each item is ticked (struck through) or answered, and taken back; who and on which day are kept on the server. */
	function checksHtml(o, ro) {
		var list = o.checks || [];
		if (!list.length) { return ''; }
		var open = list.filter(function (c) { return !c.done; }).length;
		return '<div class="zprj-checks' + (open ? '' : ' is-done') + '"><b>' + esc(open ? t('ordCheck', 'Check before you confirm') + ' (' + (open < list.length ? t('ordOf', '%1$s of %2$s', open, list.length) : open) + ')' : t('ordAllChecked', 'All checked')) + '</b><ul>' + list.map(function (c) {
			var at = ' data-order="' + esc(o.id) + '" data-key="' + esc(c.key) + '"';
			var says = '<span class="zprj-check-t">' + (c.name ? '<i>' + esc(c.name) + '</i>: ' : '') + esc(c.why) + '</span>';
			if (c.done) {
				return '<li class="is-done">' + says + '<div class="zprj-meta">' + (c.done.state === 'answered' ? esc(t('ordAnswered', 'Answer: %s', c.done.note)) + ' \u00b7 ' : '') + esc([c.done.by, c.done.at].filter(Boolean).join(', ')) +
					(o.can_tick && !ro ? ' <button type="button" class="zprj-link" data-act="chk-undo"' + at + '>' + esc(t('ordUndo', 'Undo')) + '</button>' : '') + '</div></li>';
			}
			if (!o.can_tick || ro) { return '<li>' + says + '</li>'; }
			var typing = answers[o.id + ':' + c.key];
			return '<li>' + says + '<div class="zprj-check-do"><label class="zprj-tick"><input type="checkbox" data-act="chk-done"' + at + '> ' + esc(t('ordDone', 'Checked')) + '</label>' +
				(typing == null ? '<button type="button" class="zprj-link" data-act="chk-answer"' + at + '>' + esc(t('ordAnswerIt', 'Answer it')) + '</button></div>'
					: '</div><div class="zprj-actions"><input type="text" class="zprj-in zprj-check-in" maxlength="300"' + at + ' value="' + esc(typing) + '" aria-label="' + esc(t('ordAnswer', 'Your answer')) + '">' +
						'<button type="button" class="zprj-btn" data-act="chk-save"' + at + '>' + esc(t('ordSaveAnswer', 'Save the answer')) + '</button></div>') + '</li>';
		}).join('') + '</ul></div>';
	}

	/* ---- the lines ------------------------------------------------------- */
	/* What this record says differently from the one the other side confirmed: "units|u3|size" => what theirs says. */
	function marks(o, body) {
		var a = o.against, out = {};
		if (!a) { return out; }
		[['units', o.fields], ['parts', o.part_fields]].forEach(function (spec) {
			var list = spec[0], theirs = {};
			(a[list] || []).forEach(function (r) { theirs[r.k] = r; });
			(body[list] || []).forEach(function (r) {
				if (!theirs[r.k]) { out[list + '|' + r.k] = true; return; }
				(spec[1] || []).forEach(function (f) {
					var was = theirs[r.k][f.k] == null ? '' : String(theirs[r.k][f.k]), now = r[f.k] == null ? '' : String(r[f.k]);
					if (was !== now) { out[list + '|' + r.k + '|' + f.k] = shown(f, was) || t('ordBlank', 'blank'); }
				});
			});
		});
		['notes', 'date', 'kind'].forEach(function (k) {
			var was = String(a[k] || ''), now = String(body[k] || '');
			if (was !== now) { out[k] = was || t('ordBlank', 'blank'); }
		});
		return out;
	}

	function wasHtml(o, was) { return was ? '<em class="zprj-ed-was">' + esc((o.against.who || t('ordOther', 'The other side')) + ': ' + was) + '</em>' : ''; }

	function srcOf(r, k) { return !r.src ? '' : (typeof r.src === 'string' ? r.src : r.src[k] || ''); }

	function fieldInput(o, f, r, list, i, diff) {
		var v = r[f.k] == null ? '' : r[f.k], src = srcOf(r, f.k), was = diff[list + '|' + r.k + '|' + f.k];
		var a = ' data-list="' + list + '" data-i="' + i + '" data-k="' + esc(f.k) + '" data-order="' + esc(o.id) + '"';
		var hint = { estimate: t('ordSrcEstimate', 'From the estimate'), derived: t('ordSrcDerived', 'Worked out from the estimate'), text: t('ordSrcText', 'Read from the estimate\'s words') }[src] || f.hint || '';
		var input = f.type === 'choice'
			? '<select class="zprj-in"' + a + '><option value=""></option>' + (f.options || []).map(function (x) {
				return '<option value="' + esc(x[0]) + '"' + (String(x[0]) === String(v) ? ' selected' : '') + '>' + esc(x[1]) + '</option>';
			}).join('') + '</select>'
			: '<input class="zprj-in" type="' + (f.type === 'number' ? 'number' : 'text') + '"' + (f.type === 'number' ? ' step="any" min="0"' : '') + a + ' value="' + esc(v) + '"' + (f.max ? ' maxlength="' + parseInt(f.max, 10) + '"' : '') + (f.hint ? ' placeholder="' + esc(f.hint) + '"' : '') + '>';
		return '<label class="zprj-ed-f' + (src && v !== '' ? ' is-src' : '') + (was ? ' is-diff' : '') + '"' + (hint ? ' title="' + esc(hint) + '"' : '') + '><span>' + esc(f.label) + '</span>' + input + wasHtml(o, was) + '</label>';
	}

	function editorHtml(o, v) {
		var e = edits[o.id].body, diff = marks(o, e), room = o.room || {};
		var fromEstimate = (e.units || []).some(function (r) { return r.src && Object.keys(r.src).length; });
		var block = function (list, fields, title, one, add) {
			if (!(fields || []).length) { return ''; }
			return '<div class="zprj-ed-list"><div class="zprj-ed-h">' + esc(title) + '</div>' + (e[list] || []).map(function (r, i) {
				return '<fieldset class="zprj-ed-row' + (diff[list + '|' + r.k] ? ' is-diff' : '') + '"><legend>' + esc(one + ' ' + (i + 1)) + (diff[list + '|' + r.k] ? ' <em class="zprj-ed-was">' + esc(t('ordNotTheirs', 'not in what %s confirmed', o.against.who || t('ordOtherIn', 'the other side'))) + '</em>' : '') +
					' <button type="button" class="zprj-ed-x" data-act="ed-del" data-list="' + list + '" data-i="' + i + '" data-order="' + esc(o.id) + '" aria-label="' + esc(t('ordRemove', 'Remove %s', one + ' ' + (i + 1))) + '">&times;</button></legend>' +
					'<div class="zprj-ed-fields">' + fields.map(function (f) { return fieldInput(o, f, r, list, i, diff); }).join('') + '</div></fieldset>';
			}).join('') + ((e[list] || []).length < (room[list] || 40) ? btn('ed-add', o, add, ' data-list="' + list + '"', 'zprj-btn-ghost') : '') + '</div>';
		};
		var kinds = v.kinds || {};
		var html = '<div class="zprj-editor" data-order="' + esc(o.id) + '">';
		if (edits[o.id].stale) {
			html += '<div class="zprj-ord-stale" role="alert"><p>' + esc(t('ordStale', 'Somebody else saved this order after you began. What you typed is still here.')) + '</p><div class="zprj-actions">' +
				btn('ed-theirs', o, t('ordTheirs', 'Take theirs, drop mine')) + btn('ed-mine', o, t('ordMine', 'Keep mine and save it over theirs')) + '</div></div>';
		}
		if (fromEstimate) { html += '<p class="zprj-meta">' + esc(t('ordLegend', 'Dashed boxes were filled in from the estimate. Check them.')) + '</p>'; }
		html += block('units', o.fields, t('ordLines', 'Lines'), t('ordLine', 'Line'), t('ordAddLine', 'Add a line')) + block('parts', o.part_fields, t('ordParts', 'Parts'), t('ordPart', 'Part'), t('ordAddPart', 'Add a part'));
		html += '<div class="zprj-ed-top">' + (o.stock || !Object.keys(kinds).length ? '' : '<label class="zprj-ed-f' + (diff.kind ? ' is-diff' : '') + '"><span>' + esc(t('ordFor', 'For')) + '</span><select class="zprj-in" data-list="kind" data-order="' + esc(o.id) + '">' + Object.keys(kinds).map(function (k) {
			return '<option value="' + esc(k) + '"' + (k === (e.kind || 'new') ? ' selected' : '') + '>' + esc(kinds[k]) + '</option>';
		}).join('') + '</select>' + wasHtml(o, diff.kind ? kinds[diff.kind] || diff.kind : '') + '</label>') +
			'<label class="zprj-ed-f' + (diff.date ? ' is-diff' : '') + '"><span>' + esc(t('ordDate', 'Date on the form')) + '</span><input type="date" class="zprj-in" data-list="date" data-order="' + esc(o.id) + '" value="' + esc(e.date || '') + '">' + wasHtml(o, diff.date) + '</label></div>' +
			(room.notes === 0 && !e.notes ? '' : '<label class="zprj-ed-notes' + (diff.notes ? ' is-diff' : '') + '">' + esc(t('ordNotes', 'Notes for the supplier')) + '<textarea class="zprj-in" data-list="notes" data-order="' + esc(o.id) + '" rows="2" maxlength="' + (room.notes || 600) + '">' + esc(e.notes || '') + '</textarea>' + wasHtml(o, diff.notes) + '</label>');
		var sides = offered(o, true);
		html += '<div class="zprj-actions">' + (edits[o.id].stale ? '' : btn('save', o, t('ordSave', 'Save')) +
			(sides.length ? btn('save-confirm', o, t('ordSaveConfirm', 'Save and confirm: %s', sideWords(sides)), ' data-sides="' + sides.join(',') + '"', 'zprj-btn-primary') : '')) +
			btn('ed-cancel', o, t('ordCancel', 'Cancel'), '', 'zprj-btn-ghost') + '</div></div>';
		return html;
	}

	function rowsHtml(o) {
		var cost = o.cost || {};
		var li = function (list, fields) {
			return ((o.body || {})[list] || []).map(function (r) {
				var c = (cost[list] || {})[r.k];
				return '<li>' + esc((fields || []).map(function (f) { return shown(f, r[f.k]); }).filter(Boolean).join(' \u00b7 ')) +
					(c ? ' <span class="zprj-meta">' + esc(c.each != null ? t('ordEach', '%s each', money(c.each)) : (c.several ? t('ordSeveral', 'several costs for this code') : t('ordNoCost', 'no cost in the price book'))) + '</span>' : '') + '</li>';
			}).join('');
		};
		var rows = li('units', o.fields) + li('parts', o.part_fields), b = o.body || {};
		return (rows ? '<ul class="zprj-units">' + rows + '</ul>' : '<div class="zprj-meta">' + esc(t('ordEmpty', 'Nothing on it yet.')) + '</div>') +
			(b.notes ? '<div class="zprj-meta">' + esc(b.notes) + '</div>' : '') +
			(o.cost ? '<div class="zprj-meta zprj-ord-cost">' + esc(t('ordCost', 'What the supplier charges: %s', money(o.cost.total))) + (o.cost.missing ? ' \u00b7 ' + esc(t('ordCostMissing', '%s without a cost in the price book', o.cost.missing)) : '') + '</div>' : '');
	}

	/* ---- the original job of a warranty order ---------------------------- */
	function origHtml(o, ro) {
		var kind = edits[o.id] ? edits[o.id].body.kind : (o.body || {}).kind;
		if (o.stock || kind !== 'warranty') { return ''; }
		var html = '<div class="zprj-ord-orig"><p class="zprj-meta">' + esc(o.orig ? t('ordOrig', 'A warranty or service order goes out on the original job\'s PO. This one names %s.', o.orig.code) : t('ordOrigNone', 'A warranty or service order goes out on the original job\'s PO. If that is not this job, name it here.')) + '</p>';
		if (ro || !o.can_edit) { return html + '</div>'; }
		if ((o.body || {}).kind !== 'warranty') { return html + '<p class="zprj-meta">' + esc(t('ordOrigSave', 'Save first, then name the original job.')) + '</p></div>'; }
		html += '<div class="zprj-actions"><input type="search" class="zprj-in zprj-orig-in" data-order="' + esc(o.id) + '" maxlength="60" aria-label="' + esc(t('ordOrigFind', 'The original job: its code, its customer, or its address')) + '" placeholder="' + esc(t('ordOrigHint', 'Code, customer, or address')) + '">' +
			btn('orig-find', o, t('ordFind', 'Find')) + (o.orig ? btn('orig', o, t('ordOrigThis', 'It is this job'), ' data-orig=""', 'zprj-btn-ghost') : '') + '</div>';
		if (found[o.id]) {
			html += found[o.id].length ? '<div class="zprj-orig-list">' + found[o.id].map(function (p) {
				return '<button type="button" class="zprj-btn" data-act="orig" data-order="' + esc(o.id) + '" data-orig="' + esc(p.id) + '"><b>' + esc(p.code) + '</b> ' + esc([p.customer, p.address].filter(Boolean).join(', ')) + '</button>';
			}).join('') + '</div>' : '<p class="zprj-meta">' + esc(t('ordOrigNo', 'No job like that whose orders you may work on.')) + '</p>';
		}
		return html + '</div>';
	}

	/* ---- the buttons ----------------------------------------------------- */
	/* The sides this person may confirm: reading, only one that does not stand yet; after an edit, their own again too. */
	function offered(o, edited) {
		var c = o.can_confirm || {}, s = o.steps || {};
		return ['seller', 'operator'].filter(function (k) { return c[k] && (edited || !(k === 'seller' ? s.first : s.checked)); });
	}

	function sideWords(list) {
		return list.map(function (s) { return s === 'seller' ? t('ordAsSold', 'as sold') : t('ordAsChecked', 'as checked'); }).join(' + ');
	}

	/* The supplier's own form: the filled spreadsheet (a download), a filled PDF (drawn here), and a draft of the email that
	   carries it. Only for someone who may act on the order; the server checks the go sign and the PO again. */
	function paperBtns(o) {
		var p = o.paper || {};
		if ((!p.pdf && !p.xlsx) || !(o.can_print || o.can_edit) || !window.ZJOBOrderPaper) { return ''; }
		var held = o.status === 'open' ? o.agreement || o.po_refusal || '' : '';
		var off = held ? ' disabled title="' + esc(held) + '"' : '';
		var out = '';
		if (p.xlsx) {
			out += held ? btn('xlsx', o, t('ordExcel', 'Excel file'), off, 'zprj-btn-ghost') : '<a class="zprj-btn zprj-btn-ghost" href="' + esc(window.ZJOBOrderPaper.xlsxUrl(o.id)) + '">' + esc(t('ordExcel', 'Excel file')) + '</a>';
		}
		if (p.pdf) { out += btn('pdf', o, t('ordPdf', 'PDF'), off, 'zprj-btn-ghost'); }
		if (p.email && window.ZJOBOrderPaper.email) { out += btn('email', o, t('ordEmail', 'Email'), off, 'zprj-btn-ghost'); }
		return '<div class="zprj-ord-out"><span class="zprj-meta">' + esc(t('ordForm', 'Supplier\'s form')) + '</span>' + out + '</div>';
	}

	/* Who placed it, how, and on which day. */
	function placeBox(o, v) {
		var via = cfg().via || {}, people = (v.placers || []).slice(), me = v.me || 0;
		if (me && !people.some(function (p) { return p.id === me; })) { people.unshift({ id: me, name: t('ordMe', 'Me') }); }
		var today = v.today || '';
		return '<div class="zprj-ord-place"><b>' + esc(o.po ? t('ordPlaceOn', 'Mark it ordered on %s', o.po) : t('ordPlace', 'Mark it ordered')) + '</b><div class="zprj-ed-fields">' +
			'<label class="zprj-ed-f"><span>' + esc(t('ordPlacedBy', 'Placed or picked up by')) + '</span><select class="zprj-in zprj-by">' + people.map(function (p) {
				return '<option value="' + esc(p.id) + '"' + (p.id === me ? ' selected' : '') + '>' + esc(p.name) + '</option>';
			}).join('') + '</select></label>' +
			'<label class="zprj-ed-f"><span>' + esc(t('ordHow', 'How')) + '</span><select class="zprj-in zprj-via"><option value="">' + esc(t('ordPick', 'Pick one')) + '</option>' + Object.keys(via).map(function (k) {
				return '<option value="' + esc(k) + '">' + esc(via[k]) + '</option>';
			}).join('') + '</select></label>' +
			'<label class="zprj-ed-f"><span>' + esc(t('ordOn', 'On')) + '</span><input type="date" class="zprj-in zprj-on" value="' + esc(lastDay[o.id] || today) + '" max="' + esc(today) + '"></label></div>' +
			btn('ordered', o, t('ordMark', 'Mark ordered'), ' data-rev="' + esc(o.rev) + '"', 'zprj-btn-primary') + '</div>';
	}

	function sayHtml(id) {
		var m = says[id];
		return '<div class="zprj-msg' + (m && !m.bad ? ' is-ok' : '') + '" data-say="' + esc(id) + '" aria-live="polite">' + (m ? (m.html || esc(m.text)) : '') + '</div>';
	}

	/* ---- order forms only where there is something to order ------------------------------------------------------
	   needsOrder(): what was sold calls for a supplier's order. The server decides (the kinds of work the business
	   orders materials for, the one test My next's "order" step asks too); only an explicit false hides anything, so an
	   older reply with no such field, a Project whose kinds are not known and the shop's own stock all show the start
	   row as before.
	   formsTucked(): the start row is behind the line - this person could start an order, the job does not call for one
	   and nobody has pressed the line on this Project.
	   ordersQuiet(): the WHOLE panel is that one line - there is no order on the job to show either. */
	function needsOrder(v) { return !!v.stock || v.sold_needs !== false; }
	function canStart(v, ro) { return !ro && !!v.can_start && (v.forms || []).length > 0; }
	function formsTucked(v, ro, pid) { return canStart(v, ro) && !needsOrder(v) && state.startOpen !== String(pid); }
	function ordersQuiet(v, ro, pid) { return formsTucked(v, ro, pid) && !(v.orders || []).length; }
	function moreLine() {
		return '<p class="zprj-ord-more"><button type="button" class="zprj-ord-morebtn" data-act="more" aria-expanded="false">' +
			esc(word('orderMore', 'Order something for this job')) + '</button></p>';
	}

	/* What a start made of the estimate: how many lines were filled in, what was left out and why, what is on another order. */
	function infoHtml(s, v) {
		if (!s || (v.stock && !s.over && !(s.also_on || []).length && !(s.left_out || []).length)) { return ''; }
		var html = '<div class="zprj-ord-info"><button type="button" class="zprj-ed-x" data-act="info-close" aria-label="' + esc(t('ordClose', 'Close')) + '">&times;</button>';
		if (!v.stock) { html += '<p><b>' + esc(s.used ? (s.used === 1 ? t('ordUsedOne', 'Filled in from one line of the estimate.') : t('ordUsed', 'Filled in from %s lines of the estimate.', s.used)) : t('ordUsedNone', 'No line of the estimate belongs on this form. Add its lines yourself.')) + '</b></p>'; }
		if (s.over) { html += '<p>' + esc(t('ordOver', '%s did not fit on one form. Start a second order for them.', s.over)) + '</p>'; }
		(s.also_on || []).forEach(function (a) {
			html += '<p class="zprj-why">' + esc(a.ordered ? t('ordAlsoOrdered', 'Ordered already, on the order "%2$s": %1$s of these lines. Do not order them twice.', a.lines, a.form) : t('ordAlso', 'On the open order "%2$s" too: %1$s of these lines. Do not order them twice.', a.lines, a.form)) + '</p>';
		});
		if ((s.left_out || []).length) {
			html += '<p>' + esc(t('ordLeftOut', 'Left out:')) + '</p><ul>' + s.left_out.map(function (x) { return '<li><i>' + esc(x.name) + '</i>: ' + esc(x.why) + '</li>'; }).join('') + '</ul>';
		}
		return html + '</div>';
	}

	function poHtml(v, ro) {
		if (!v.po) { return ''; }
		return '<div class="zprj-ord-po"><span>' + esc(t('ordJobPo', 'This job\'s PO:')) + ' <strong>' + esc(v.po) + '</strong></span>' +
			(ro ? '' : '<button type="button" class="zprj-btn" data-act="counter" data-po="' + esc(v.po) + '"' + (v.gate ? ' disabled' : '') + '>' + esc(t('ordCounter', 'Show at the counter')) + '</button>') +
			(v.gate && !ro ? '<span class="zprj-meta">' + esc(v.gate) + '</span>' : '') + '</div>';
	}

	function orderHtml(o, v, ro) {
		var e = edits[o.id], open = o.status === 'open';
		if (e && !open) { delete edits[o.id]; e = null; }
		if (e && e.rev !== o.rev) { e.stale = true; } // somebody saved it meanwhile: asked, not decided
		var kind = (o.body || {}).kind || 'new';
		var html = '<div class="zprj-order" data-id="' + esc(o.id) + '"><div class="zprj-order-top"><strong>' + esc(o.form_label) + '</strong>' +
			'<span class="zprj-chip">' + esc(o.status === 'ordered' ? t('ordOrdered', 'Ordered') : (o.po_refusal ? (o.stock ? t('ordWaits', 'Waits for a yes') : t('ordDraft', 'Draft, no PO')) : t('ordOpen', 'Open'))) + '</span></div>';
		html += '<div class="zprj-meta">' + esc([o.started_by ? t('ordStartedBy', 'started by %s', o.started_by) : '', !o.stock && kind !== 'new' ? (v.kinds || {})[kind] || '' : ''].filter(Boolean).join(' \u00b7 ')) + '</div>';
		html += stepsHtml(o) + approvalHtml(o, v, ro);
		if (o.po && (o.stock || o.orig || o.po !== v.po || !open)) {
			html += '<div class="zprj-ord-po"><span>PO <strong>' + esc(o.po) + '</strong></span>' + (open && !ro && o.po !== v.po && !o.agreement && !o.po_refusal ? '<button type="button" class="zprj-btn" data-act="counter" data-po="' + esc(o.po) + '">' + esc(t('ordCounter', 'Show at the counter')) + '</button>' : '') + '</div>';
		}
		if (open && o.next && !e) { html += '<div class="zprj-ord-next"><b>' + esc(t('ordNext', 'Next:')) + '</b> ' + esc(o.next) + '</div>'; }
		if (o.diff_words) { html += '<div class="zprj-why">' + esc(t('ordDiffer', 'The two confirmations differ:')) + ' ' + esc(o.diff_words) + '</div>'; }
		else if (o.agreed && open) { html += '<div class="zprj-meta">' + esc(t('ordAgree', 'Both sides confirmed the same order.')) + '</div>'; }
		html += checksHtml(o, ro) + (e && !ro ? editorHtml(o, v) : rowsHtml(o)) + origHtml(o, ro);
		if (!ro && !e) {
			var btns = o.can_edit ? btn('edit', o, t('ordEdit', 'Edit')) : '';
			var sides = open ? offered(o, false) : [];
			if (sides.length) { btns += btn('confirm', o, t('ordConfirm', 'Confirm: %s', sideWords(sides)), ' data-sides="' + sides.join(',') + '" data-rev="' + esc(o.rev) + '"', 'zprj-btn-primary'); }
			if (o.can_undo) { btns += btn('undo', o, t('ordUndoOrdered', 'Undo "Ordered"'), '', 'zprj-btn-ghost'); }
			if (o.can_discard) { btns += btn('discard', o, t('ordDiscard', 'Discard'), '', 'zprj-btn-ghost'); }
			html += (btns ? '<div class="zprj-actions">' + btns + '</div>' : '') + paperBtns(o) + (o.can_order ? placeBox(o, v) : '');
		}
		return html + sayHtml(String(o.id)) + '</div>';
	}

	function ordersHtml(v, ro, pid) {
		if (!v) { return ''; }
		var quiet = ordersQuiet(v, ro, pid);
		var html = '<section class="zprj-sec zprj-orders' + (quiet ? ' is-quiet' : '') + '" data-project="' + esc(pid) + '">';
		if (quiet) { return html + moreLine() + sayHtml('') + '</section>'; }
		html += '<h4>' + esc(v.stock ? t('ordStockTitle', 'Shop stock orders') : t('ordTitle', 'Material orders')) + '</h4>' + poHtml(v, ro);
		html += (v.orders || []).map(function (o) { return orderHtml(o, v, ro); }).join('') + (ro ? '' : infoHtml(infos[pid], v));
		if (formsTucked(v, ro, pid)) {
			html += moreLine(); // a job with nothing to order keeps the start row one press away
		} else if (canStart(v, ro)) {
			html += '<div class="zprj-start"><select class="zprj-form" aria-label="' + esc(t('ordWhichForm', 'Which form')) + '">' + v.forms.map(function (f) {
				return '<option value="' + esc(f.key) + '">' + esc(f.label) + '</option>';
			}).join('') + '</select>' + (v.stock ? '<input type="text" class="zprj-reason" maxlength="300" aria-label="' + esc(t('ordWhy', 'Why the shop needs it')) + '" placeholder="' + esc(t('ordWhy', 'Why the shop needs it')) + '">'
				: '<select class="zprj-kind" aria-label="' + esc(t('ordFor', 'For')) + '">' + Object.keys(v.kinds || {}).map(function (k) {
					return '<option value="' + esc(k) + '">' + esc(v.kinds[k]) + '</option>';
				}).join('') + '</select>') + '<button type="button" class="zprj-btn" data-act="start">' + esc(v.stock ? t('ordAskStock', 'Ask for stock') : t('ordStart', 'Start an order')) + '</button></div>';
		}
		return html + sayHtml('') + '</section>';
	}

	/* ---- the PO in large type, to show at a supplier's counter ----------- */
	function counterSheet(po, v) {
		var old = document.getElementById('zprj-counter');
		if (old && old._close) { old._close(); }
		var back = document.activeElement, el = document.createElement('div');
		el.setAttribute('id', 'zprj-counter');
		el.className = 'zprj-counter';
		el.setAttribute('role', 'dialog');
		el.setAttribute('aria-modal', 'true');
		el.setAttribute('aria-label', t('ordCounterTitle', 'PO for the counter'));
		el.innerHTML = '<div class="zprj-counter-in"><p>PO</p><p class="zprj-counter-n">' + esc(po) + '</p><p>' + esc([v.us, v.customer].filter(Boolean).join(' \u00b7 ')) + '</p><button type="button" class="zprj-btn zprj-btn-primary" data-counter-close>' + esc(t('ordCounterDone', 'Done')) + '</button></div>';
		var key = function (e) {
			if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(); } // this screen only: the Project under it stays
			else if (e.key === 'Tab') { e.preventDefault(); el.querySelector('[data-counter-close]').focus(); } // the one thing to reach
		};
		function close() {
			if (window.removeEventListener) { window.removeEventListener('keydown', key, true); }
			if (el.parentNode) { el.parentNode.removeChild(el); }
			if (back && back.focus && document.body.contains(back)) { back.focus(); }
		}
		el._close = close;
		el.addEventListener('click', function (e) { if (e.target === el || e.target.closest('[data-counter-close]')) { close(); } });
		if (window.addEventListener) { window.addEventListener('keydown', key, true); }
		document.body.appendChild(el);
		el.querySelector('[data-counter-close]').focus();
	}

	/* ---- what a press does ----------------------------------------------- */
	function say(sec, id, text, bad, html) {
		says[id] = { text: text, bad: !!bad, html: html || '' };
		var el = sec.querySelector('[data-say="' + id + '"]');
		if (!el) { return; }
		el.classList.toggle('is-ok', !bad);
		if (html) { el.innerHTML = html; } else { el.textContent = text; }
	}

	function orderById(sec, id) {
		return ((sec._v && sec._v.orders) || []).filter(function (o) { return String(o.id) === String(id); })[0] || null;
	}

	function redrawOrders(sec, v) {
		var wrap = document.createElement('div');
		wrap.innerHTML = ordersHtml(v, !!cfg().readOnly, sec.getAttribute('data-project'));
		var fresh = wrap.firstChild;
		fresh._v = v;
		fresh._done = sec._done;
		if (sec.parentNode) { sec.parentNode.replaceChild(fresh, sec); }
		wire(fresh);
		if (typeof fresh._done === 'function') { fresh._done(v); }
		if (v.badge) { setBadge(v.badge); }
		drawIcons();
		return fresh;
	}

	/* What is typed goes into the edit as it is typed; a field that was filled in for the person is theirs from then on. */
	function typed(sec, el) {
		var id = el.getAttribute('data-order'), e = edits[id], list = el.getAttribute('data-list');
		if (el.classList.contains('zprj-check-in')) { answers[id + ':' + el.getAttribute('data-key')] = el.value; return; }
		if (!e || !list) { return; }
		if (list === 'notes' || list === 'kind' || list === 'date') { e.body[list] = el.value; if (list === 'kind') { redrawOrders(sec, sec._v); } return; }
		var r = (e.body[list] || [])[parseInt(el.getAttribute('data-i'), 10)], k = el.getAttribute('data-k');
		if (!r) { return; }
		r[k] = el.value;
		if (r.src) { if (typeof r.src === 'string') { delete r.src; } else { delete r.src[k]; } }
		var label = el.closest('label'), o = orderById(sec, id);
		if (!label || !o) { return; }
		label.classList.remove('is-src');
		var was = marks(o, e.body)[list + '|' + r.k + '|' + k], em = label.querySelector('.zprj-ed-was');
		label.classList.toggle('is-diff', !!was);
		if (em) { label.removeChild(em); }
		if (was) {
			em = document.createElement('em');
			em.className = 'zprj-ed-was';
			em.textContent = (o.against.who || t('ordOther', 'The other side')) + ': ' + was;
			label.appendChild(em);
		}
	}

	function wire(sec) {
		if (sec._wired) { return; }
		sec._wired = true;
		['input', 'change'].forEach(function (name) {
			sec.addEventListener(name, function (e) {
				var el = e.target;
				if (el && el.closest && (name === 'input') === (el.tagName !== 'SELECT') && el.getAttribute('data-order') && (el.classList.contains('zprj-in'))) { typed(sec, el); }
			});
		});
	}

	function bodyOf(o) {
		var b = o.body || {};
		return clone({ units: b.units || [], parts: b.parts || [], notes: b.notes || '', kind: b.kind || 'new', date: b.date || '' });
	}

	function openEditor(o) { edits[o.id] = { rev: o.rev, body: bodyOf(o) }; }

	/* One request about the orders of this section. Resolves to { ok, sec, v } with the section as it is now; the answer of a
	   section that has left the page is drawn nowhere. */
	function send(sec, data, id) {
		data.project_id = sec.getAttribute('data-project');
		return post('zjob_order_act', data).then(function (res) {
			if (!sec.isConnected && sec.isConnected !== undefined) { return { ok: false, gone: true, sec: sec }; }
			if (res && res.success) { return { ok: true, sec: sec, v: res.data }; }
			var why = (res && res.data && res.data.message) || t('ordFailed', 'That did not work. Try again.');
			if (res && res.data && res.data.raced && data.op !== 'view') {
				return send(sec, { op: 'view' }, id).then(function (r) { // see what the other one saved; what was typed stays
					var now = r.ok ? redrawOrders(sec, r.v) : sec;
					say(now, id, why, true);
					return { ok: false, sec: now };
				});
			}
			busy(sec, false);
			say(sec, id, why, true);
			return { ok: false, sec: sec };
		});
	}

	function busy(sec, on) {
		sec.querySelectorAll('button[data-act]').forEach(function (b) {
			if (on) { b._was = b.disabled; b.disabled = true; } else if (b._was !== undefined) { b.disabled = b._was; b._was = undefined; }
		});
	}

	function told(v) { return v.told ? ' ' + (v.told === 1 ? t('ordToldOne', 'One person was told.') : t('ordTold', '%s people were told.', v.told)) : ''; }

	/* Confirm these sides one after the other, each on the order as the last answer left it. */
	function confirmSides(sec, id, sides, rev) {
		var done = [], people = 0;
		var next = function (now, at) {
			if (!sides.length) {
				says[id] = { text: t('ordConfirmed', 'Confirmed: %s.', sideWords(done)) + told({ told: people }) };
				redrawOrders(now, now._v);
				return;
			}
			var side = sides.shift();
			send(now, { op: 'confirm', order_id: id, side: side, rev: at }, id).then(function (r) {
				if (!r.ok) { return; }
				done.push(side);
				people = Math.max(people, r.v.told || 0);
				now = redrawOrders(r.sec, r.v);
				next(now, (orderById(now, id) || {}).rev);
			});
		};
		busy(sec, true);
		next(sec, rev);
	}

	function save(sec, id, sides) {
		var e = edits[id], sent = JSON.stringify(e.body);
		busy(sec, true);
		say(sec, id, t('ordSaving', 'Saving\u2026'));
		send(sec, { op: 'save', order_id: id, rev: e.rev, body: sent }, id).then(function (r) {
			if (!r.ok) { return; }
			if (edits[id] === e && JSON.stringify(e.body) !== sent) { // typed on while it was being saved: that is not saved yet
				e.rev = ((r.v.orders || []).filter(function (x) { return String(x.id) === String(id); })[0] || e).rev;
				sides = [];
			} else if (edits[id] === e) { delete edits[id]; }
			says[id] = { text: t('ordSaved', 'Saved.') + told(r.v) };
			var now = redrawOrders(r.sec, r.v), o = orderById(now, id);
			if (sides.length && o) { confirmSides(now, id, sides, o.rev); }
		});
	}

	function start(sec, el) {
		var stock = !!(sec._v && sec._v.stock), reason = sec.querySelector('.zprj-reason'), pid = sec.getAttribute('data-project');
		if (stock && reason && reason.value.trim().length < 5) { say(sec, '', t('ordSayWhy', 'Say why the shop needs this stock: the approver reads it.'), true); reason.focus(); return; }
		busy(sec, true);
		send(sec, { op: 'start', form: (sec.querySelector('.zprj-form') || {}).value || 'materials', why: reason ? reason.value : '', body: JSON.stringify({ kind: (sec.querySelector('.zprj-kind') || {}).value || 'new' }) }, '').then(function (r) {
			if (!r.ok) { return; }
			delete says[''];
			infos[pid] = r.v.started || null;
			var o = r.v.started ? (r.v.orders || []).filter(function (x) { return x.id === r.v.started.id; })[0] : null;
			if (o && o.can_edit) { openEditor(o); } // straight to its fields: what was filled in is there to be checked
			if (r.v.told) { says[''] = { text: told(r.v).trim() }; }
			redrawOrders(r.sec, r.v);
		});
	}

	function makePdf(sec, id) {
		busy(sec, true);
		say(sec, id, t('ordFilling', 'Filling the form\u2026'));
		window.ZJOBOrderPaper.pdf(id).then(function (r) {
			busy(sec, false);
			say(sec, id, '', false, '<a href="' + esc(r.url) + '" download="' + esc(r.name) + '" target="_blank" rel="noopener">' + esc(t('ordOpenFile', 'Open %s', r.name)) + '</a>' + problems(r.problems));
		}).catch(function (e) {
			busy(sec, false);
			say(sec, id, (e && e.message) || t('ordNoForm', 'The form could not be filled.'), true);
		});
	}

	function problems(list) {
		return (list || []).length ? '<ul class="zprj-problems">' + list.map(function (p) { return '<li>' + esc(p) + '</li>'; }).join('') + '</ul>' : '';
	}

	/* The email to the supplier: a draft in the person's own mailbox with the form on it, or their mail program and the file. */
	function email(sec, id, o) {
		busy(sec, true);
		say(sec, id, t('ordDrafting', 'Making the draft\u2026'));
		window.ZJOBOrderPaper.email(id, o.paper.email).then(function (r) {
			busy(sec, false);
			var html = '';
			if (r.ok) {
				html = '<p>' + esc(t('ordDrafted', 'The email is in your Drafts folder, with %s on it. Nothing was sent: read it and send it from your mailbox.', r.name)) + '</p>' + (/^https:\/\//.test(r.link || '') ? '<a class="zprj-btn zprj-btn-primary" href="' + esc(r.link) + '" target="_blank" rel="noopener">' + esc(t('ordOpenDraft', 'Open the draft')) + '</a>' : '');
			} else {
				var m = r.mail || {};
				html = '<p>' + esc(r.why) + '</p><a class="zprj-btn" href="mailto:' + esc(encodeURIComponent(m.to || '').replace(/%40/g, '@')) + '?subject=' + esc(encodeURIComponent(m.subject || '')) + '&amp;body=' + esc(encodeURIComponent(m.body || '')) + '">' + esc(t('ordOpenMail', 'Open in Mail')) + '</a> ' +
					(r.file ? '<a class="zprj-btn" href="' + esc(r.file) + '" download="' + esc(r.name) + '">' + esc(t('ordSaveFile', 'Save %s', r.name)) + '</a>' : '');
			}
			if (r.draft) { html += '<p class="zprj-why">' + esc(t('ordIsDraft', 'The form is marked DRAFT: the order is not confirmed as it stands now.')) + '</p>'; }
			say(sec, id, '', !r.ok, html + problems(r.problems));
		}).catch(function (e) {
			busy(sec, false);
			say(sec, id, (e && e.message) || t('ordFailed', 'That did not work. Try again.'), true);
		});
	}

	function orderAct(sec, el) {
		var act = el.getAttribute('data-act');
		var id = el.getAttribute('data-order') || '';
		var o = orderById(sec, id);
		var pid = String(sec.getAttribute('data-project') || '');
		var redraw = function () { return redrawOrders(sec, sec._v); };
		var one = function (data, after) {
			busy(sec, true);
			send(sec, data, id).then(function (r) {
				if (r.ok) {
					var m = after ? after(r.v) : '';
					if (m) { says[id] = { text: m + told(r.v) }; } else { delete says[id]; }
					redrawOrders(r.sec, r.v);
				} else if (!r.gone && data.op === 'check') { redrawOrders(r.sec, r.sec._v); } // a tick that was not saved is drawn as it is
			});
		};
		switch (act) {
			case 'more':
				// Show what this panel always showed, here, and put the keyboard on the start row. Nothing is asked of the
				// server: starting an order is still the start row's own button.
				state.startOpen = String(sec.getAttribute('data-project') || '');
				var first = redraw().querySelector('.zprj-start select, .zprj-start input, .zprj-start button');
				if (first && typeof first.focus === 'function') { try { first.focus(); } catch (e) { /* not focusable here */ } }
				return;
			case 'info-close': delete infos[pid]; redraw(); return;
			case 'counter': counterSheet(el.getAttribute('data-po'), sec._v || {}); return;
			case 'start': start(sec, el); return;
			case 'pdf': makePdf(sec, id); return;
			case 'email': if (o) { email(sec, id, o); } return;
			case 'edit': if (o) { openEditor(o); delete says[id]; redraw(); } return;
			case 'ed-cancel':
				if (o && edits[id] && JSON.stringify(edits[id].body) !== JSON.stringify(bodyOf(o)) && el.getAttribute('data-sure') !== '1') {
					el.setAttribute('data-sure', '1'); // what was typed goes only on a second press
					el.textContent = t('ordCancelSure', 'Yes, drop what I typed');
					return;
				}
				delete edits[id]; delete says[id]; redraw(); return;
			case 'ed-theirs': delete edits[id]; redraw(); return;
			case 'ed-mine': if (o && edits[id]) { edits[id].rev = o.rev; edits[id].stale = false; save(sec, id, []); } return;
			case 'ed-add':
			case 'ed-del':
				var list = el.getAttribute('data-list'), rows = edits[id].body[list];
				if (act === 'ed-add') {
					var row = { k: 'n' + Date.now().toString(36) + rows.length }, prev = rows[rows.length - 1];
					// A new line of the same form carries on what every line of it says: the tag, the project.
					if (prev && list === 'units') { ((o || {}).fields || []).forEach(function (f) { if (f.same && prev[f.k]) { row[f.k] = prev[f.k]; } }); }
					rows.push(row);
				} else { rows.splice(parseInt(el.getAttribute('data-i'), 10), 1); }
				redraw();
				return;
			case 'save': save(sec, id, []); return;
			case 'save-confirm': save(sec, id, (el.getAttribute('data-sides') || '').split(',').filter(Boolean)); return;
			case 'confirm': confirmSides(sec, id, (el.getAttribute('data-sides') || '').split(',').filter(Boolean), el.getAttribute('data-rev')); return;
			case 'ordered':
				var by = sec.querySelector('.zprj-order[data-id="' + id + '"] .zprj-by'), via = sec.querySelector('.zprj-order[data-id="' + id + '"] .zprj-via'), on = sec.querySelector('.zprj-order[data-id="' + id + '"] .zprj-on');
				if (!via || !via.value) { say(sec, id, t('ordPickHow', 'Pick how it was placed.'), true); if (via) { via.focus(); } return; }
				if (!on || !on.value) { say(sec, id, t('ordPickDay', 'Pick the day it was ordered.'), true); return; }
				one({ op: act, order_id: id, rev: o.rev, via: via.value, placed_by: by ? by.value : '', on: on.value }, function () { delete lastDay[id]; return t('ordIsOrdered', 'Marked ordered.'); });
				return;
			case 'undo': lastDay[id] = o ? o.ordered_on : ''; one({ op: act, order_id: id }, function () { return t('ordIsOpen', 'It is open again.'); }); return;
			case 'approve':
				var yes = el.getAttribute('data-yes') || '', word1 = sec.querySelector('.zprj-order[data-id="' + id + '"] .zprj-apv-why');
				if (!yes && (!word1 || word1.value.trim().length < 3)) { say(sec, id, t('ordSayNo', 'Say why it is declined: whoever asked for it reads that.'), true); if (word1) { word1.focus(); } return; }
				one({ op: act, order_id: id, rev: el.getAttribute('data-rev'), yes: yes, answer: word1 ? word1.value : '' }, function () { return yes ? t('ordYes', 'Approved.') : t('ordNo', 'Declined.'); });
				return;
			case 'discard':
				if (el.getAttribute('data-sure') !== '1') { el.setAttribute('data-sure', '1'); el.textContent = t('ordDiscardSure', 'Yes, discard this order'); return; }
				one({ op: act, order_id: id }, function () { delete edits[id]; });
				return;
			case 'chk-answer':
				answers[id + ':' + el.getAttribute('data-key')] = '';
				var box = redraw().querySelector('.zprj-check-in[data-key="' + el.getAttribute('data-key') + '"]');
				if (box) { box.focus(); }
				return;
			case 'chk-done':
			case 'chk-undo':
			case 'chk-save':
				var key = el.getAttribute('data-key');
				one({ op: 'check', order_id: id, key: key, do: { 'chk-done': 'done', 'chk-undo': 'undo', 'chk-save': 'answer' }[act], note: act === 'chk-save' ? answers[id + ':' + key] || '' : '' }, function () { delete answers[id + ':' + key]; });
				return;
			case 'orig-find':
				var what = sec.querySelector('.zprj-orig-in[data-order="' + id + '"]');
				busy(sec, true);
				send(sec, { op: 'find', words: what ? what.value : '' }, id).then(function (r) { busy(r.sec, false); if (r.ok) { found[id] = r.v.found || []; redrawOrders(r.sec, r.sec._v); } });
				return;
			case 'orig': one({ op: act, order_id: id, orig: el.getAttribute('data-orig') || '' }, function () { delete found[id]; return t('ordOrigSet', 'Saved.'); }); return;
		}
	}

	/* The number on the desk's tab: what waits there for this person. */
	function setBadge(b) {
		var tab = document.querySelector('.zprj-tab[data-view="desk"]'), n = tab && tab.querySelector('.zprj-desk-n');
		if (!n) { return; }
		n.textContent = b.n || '';
		n.hidden = !b.n;
		n.setAttribute('title', b.says || '');
		n.setAttribute('aria-label', b.says || '');
	}

	/* ---- the materials desk ------------------------------------------------------------------------------------
	   Shop-stock orders (the same order panel, on the shop's own "project"), supplier invoices matched to a job by the
	   PO printed on them (anything else waits, with the reason, for a person who names the job and says how they
	   know), our details as printed on supplier forms, and (administrators) who orders and how PO numbers read. */
	function lines5(name, list) {
		var out = '';
		for (var i = 0; i < 5; i++) {
			out += '<input type="text" class="zprj-in" maxlength="60" data-co="' + name + '" data-i="' + i + '" value="' + esc((list || [])[i] || '') + '" aria-label="' + esc(('ship' === name ? t('dskShipLine', 'Ship to, line %s', i + 1) : t('dskBillLine', 'Bill to, line %s', i + 1))) + '">';
		}
		return out;
	}

	function deskHtml(d) {
		var html = '';
		if (d.stock) {
			html += ordersHtml(d.stock, !!cfg().readOnly, 'stock');
		}
		if (d.invoices) {
			html += '<section class="zprj-sec zprj-inv"><h4>' + esc(t('dskInvoices', 'Supplier invoices')) + '</h4>' + (d.invoices.length ? '<ul class="zprj-units">' + d.invoices.map(function (v) {
				var head = esc(v.supplier) + ' ' + esc(v.number) + ' · ' + esc(v.day || v.date) + (v.amount != null ? ' · ' + esc(money(v.amount)) : '') + ' · ' + esc(t('dskPo', 'PO %s', v.po || t('dskNone', 'none')));
				if (v.state === 'flagged') {
					return '<li class="is-flagged">' + head + '<div class="zprj-why">' + esc(v.why || t('dskNotMatched', 'Not matched.')) + '</div>' +
						'<div class="zprj-actions"><input type="text" class="zprj-in" data-inv-code="' + v.id + '" maxlength="40" placeholder="' + esc(t('dskCode', 'Project code')) + '">' +
						'<input type="text" class="zprj-in" data-inv-note="' + v.id + '" maxlength="250" placeholder="' + esc(t('dskHow', 'How you know')) + '">' +
						'<button type="button" class="zprj-btn" data-desk="match" data-id="' + v.id + '">' + esc(t('dskMatch', 'Match')) + '</button></div></li>';
				}
				return '<li>' + head + ' <span class="zprj-meta">' + esc(v.how === 'hand' ? t('dskByHand', 'matched by hand') : t('dskByPo', 'matched by its PO')) + '</span></li>';
			}).join('') + '</ul>' : '<div class="zprj-meta">' + esc(t('dskNoInvoices', 'No supplier invoices recorded yet.')) + '</div>') +
				'<div class="zprj-actions zprj-inv-add"><input type="text" class="zprj-in" data-inv="supplier" maxlength="40" placeholder="' + esc(t('dskSupplier', 'Supplier')) + '">' +
				'<input type="text" class="zprj-in" data-inv="number" maxlength="40" placeholder="' + esc(t('dskInvNo', 'Invoice number')) + '">' +
				'<input type="date" class="zprj-in" data-inv="date" aria-label="' + esc(t('dskInvDate', 'Invoice date')) + '">' +
				'<input type="text" class="zprj-in" data-inv="po" maxlength="48" placeholder="' + esc(t('dskInvPo', 'PO printed on it')) + '">' +
				'<input type="number" step="0.01" class="zprj-in" data-inv="amount" placeholder="' + esc(t('dskAmount', 'Amount')) + '">' +
				'<button type="button" class="zprj-btn" data-desk="add">' + esc(t('dskRecord', 'Record')) + '</button></div></section>';
		}
		if (d.company) {
			html += '<section class="zprj-sec zprj-co"><h4>' + esc(t('dskOurs', 'Our details on supplier forms')) + '</h4>' +
				'<div class="zprj-co-cols"><div><div class="zprj-ed-h">' + esc(t('dskShip', 'Ship to')) + '</div>' + lines5('ship', d.company.ship) + '</div>' +
				'<div class="zprj-co-bill"' + (d.company.same ? ' hidden' : '') + '><div class="zprj-ed-h">' + esc(t('dskBill', 'Bill to')) + '</div>' + lines5('bill', d.company.same ? d.company.ship : d.company.bill) + '</div></div>' +
				'<label class="zprj-pick"><input type="checkbox" data-co-same' + (d.company.same ? ' checked' : '') + '> ' + esc(t('dskSame', 'Bill to is the same as ship to')) + '</label>' +
				(d.company.set ? '' : '<div class="zprj-meta">' + esc(t('dskFromProfile', 'Not saved yet: these come from the business profile until someone saves them.')) + '</div>') +
				'<div class="zprj-actions"><button type="button" class="zprj-btn" data-desk="company">' + esc(t('dskSaveOurs', 'Save our details')) + '</button></div></section>';
		}
		if (d.admin && d.operators) {
			var pick = function (key, chosen) {
				return '<div class="zprj-picks">' + d.operators.candidates.map(function (c) {
					return '<label class="zprj-pick"><input type="checkbox" data-pick="' + key + '" value="' + c.id + '"' + (chosen.indexOf(c.id) !== -1 ? ' checked' : '') + '> ' + esc(c.name) + '</label>';
				}).join('') + '</div>';
			};
			html += '<section class="zprj-sec zprj-ops"><h4>' + esc(t('dskWho', 'Who checks and orders materials')) + '</h4>' + pick('ids', d.operators.ids) +
				(d.operators.blind && d.operators.blind.length ? '<div class="zprj-why">' + esc(t('ordBlind', 'These people cannot open other people\'s projects yet, so they would not see the orders: %s. Give them "Every project\'s basic info" on their account.', d.operators.blind.join(', '))) + '</div>' : '') +
				'<label class="zprj-pick"><input type="checkbox" data-see-costs' + (d.operators.see_costs ? ' checked' : '') + '> ' + esc(t('ordSeeCosts', 'They see what the supplier charges')) + '</label>' +
				'<h4>' + esc(t('dskSelfOk', 'May sign off their own sales')) + '</h4>' + pick('self_ok', d.operators.self_ok) +
				'<h4>' + esc(t('dskApprovers', 'Approves shop-stock requests')) + '</h4>' + pick('approvers', d.operators.approvers) +
				'<div class="zprj-meta">' + esc(t('dskNobody', 'With nobody named, administrators do each of these.')) + '</div>' +
				'<div class="zprj-actions"><button type="button" class="zprj-btn" data-desk="operators">' + esc(t('dskSave', 'Save')) + '</button></div></section>';
		}
		if (d.admin && d.po) {
			html += '<section class="zprj-sec zprj-po"><h4>' + esc(t('dskPoNumbers', 'Purchase order numbers')) + '</h4><div class="zprj-actions">' +
				'<input type="text" class="zprj-in" data-po="prefix" maxlength="12" value="' + esc(d.po.prefix) + '" aria-label="' + esc(t('dskPrefix', 'Prefix')) + '">' +
				'<select class="zprj-in" data-po="sep" aria-label="' + esc(t('dskSep', 'Separator')) + '">' + ['-', '_', ''].map(function (s) { return '<option value="' + s + '"' + (s === d.po.sep ? ' selected' : '') + '>' + (s || esc(t('dskNone', 'none'))) + '</option>'; }).join('') + '</select>' +
				'<input type="text" class="zprj-in" data-po="stock_prefix" maxlength="16" value="' + esc(d.po.stock_prefix) + '" aria-label="' + esc(t('dskStockWord', 'Shop stock word')) + '">' +
				'<label class="zprj-pick"><input type="checkbox" data-po="drop_zeros"' + (d.po.drop_zeros ? ' checked' : '') + '> ' + esc(t('dskZeros', 'Drop leading zeros')) + '</label>' +
				('bills_to_all' in d.po ? '<label class="zprj-pick"><input type="checkbox" data-po="bills_to_all"' + (d.po.bills_to_all ? ' checked' : '') + '> ' + esc(word('supToAll', 'Show a job\'s supplier invoices to everybody who may open it (without the amounts)')) + '</label>' : '') + '</div>' +
				((d.po.suppliers || []).length ? '<div class="zprj-meta">' + esc(t('ordPoFor', 'An order stays a draft until it has a PO, for:')) + '</div><div>' + d.po.suppliers.map(function (s) {
					return '<label class="zprj-pick"><input type="checkbox" data-po-req="' + esc(s.key) + '"' + (s.required ? ' checked' : '') + '> ' + esc(s.label) + '</label>';
				}).join('') + '</div>' : '') + '<div class="zprj-actions">' +
				'<button type="button" class="zprj-btn" data-desk="po">' + esc(t('dskSave', 'Save')) + '</button></div><div class="zprj-meta">' + esc(t('dskExample', 'An invoice numbered 01234 gives %s.', d.po.example)) + '</div></section>';
		}
		return html + '<div class="zprj-msg zprj-desk-msg" aria-live="polite"></div>';
	}

	function renderDesk(root, d) {
		var box = root.querySelector('.zprj-desk');
		box.innerHTML = deskHtml(d);
		box._data = d;
		bind(box, d.stock, function (v) { box._data.stock = v; });
		var same = box.querySelector('[data-co-same]'), bill = box.querySelector('.zprj-co-bill');
		if (same && bill) { same.addEventListener('change', function () { bill.hidden = same.checked; }); }
		if (d.badge) { setBadge(d.badge); }
		drawIcons();
	}

	function loadDesk(root) {
		var box = root.querySelector('.zprj-desk');
		box.innerHTML = '<div class="zprj-empty">Loading&hellip;</div>';
		return post('zjob_materials_desk', { op: 'view' }).then(function (res) {
			if (!res || !res.success) {
				box.innerHTML = '<div class="zprj-empty">' + esc((res && res.data && res.data.message) || t('dskFailed', 'The desk could not be loaded.')) + '</div>';
				return;
			}
			renderDesk(root, res.data);
		});
	}

	function deskAct(root, el) {
		var box = root.querySelector('.zprj-desk');
		var what = el.getAttribute('data-desk');
		var say = function (m) { var x = box.querySelector('.zprj-desk-msg'); if (x) { x.textContent = m; } };
		var val = function (sel) { var x = box.querySelector(sel); return x ? x.value : ''; };
		var req;
		if (what === 'match') {
			var id = el.getAttribute('data-id');
			req = post('zjob_supinv', { op: 'match', id: id, project_id: val('[data-inv-code="' + id + '"]'), note: val('[data-inv-note="' + id + '"]') });
		} else if (what === 'add') {
			req = post('zjob_supinv', { op: 'add', supplier: val('[data-inv="supplier"]'), number: val('[data-inv="number"]'), date: val('[data-inv="date"]'), po: val('[data-inv="po"]'), amount: val('[data-inv="amount"]') });
		} else if (what === 'company') {
			var c = { ship: [], bill: [], same: !!(box.querySelector('[data-co-same]') || {}).checked };
			box.querySelectorAll('[data-co]').forEach(function (x) { c[x.getAttribute('data-co')][+x.getAttribute('data-i')] = x.value; });
			req = post('zjob_order_paper', { op: 'company', company: JSON.stringify(c) });
		} else if (what === 'operators') {
			var picked = { ids: [], self_ok: [], approvers: [] };
			box.querySelectorAll('[data-pick]:checked').forEach(function (x) { picked[x.getAttribute('data-pick')].push(parseInt(x.value, 10)); });
			req = post('zjob_materials_desk', { op: 'operators', ids: JSON.stringify(picked.ids), self_ok: JSON.stringify(picked.self_ok), approvers: JSON.stringify(picked.approvers), see_costs: (box.querySelector('[data-see-costs]') || {}).checked ? '1' : '' });
		} else if (what === 'po') {
			var want = [];
			box.querySelectorAll('[data-po-req]').forEach(function (x) { if (x.checked) { want.push(x.getAttribute('data-po-req')); } });
			req = post('zjob_materials_desk', { op: 'po', required: JSON.stringify(want), prefix: val('[data-po="prefix"]'), sep: val('[data-po="sep"]'), stock_prefix: val('[data-po="stock_prefix"]'), drop_zeros: (box.querySelector('[data-po="drop_zeros"]') || {}).checked ? '1' : '', bills_to_all: (box.querySelector('[data-po="bills_to_all"]') || {}).checked ? '1' : '' });
		} else {
			return;
		}
		el.disabled = true;
		req.then(function (res) {
			el.disabled = false;
			if (!res || !res.success) { say((res && res.data && res.data.message) || 'That did not work. Try again.'); return; }
			loadDesk(root).then(function () { var x = root.querySelector('.zprj-desk-msg'); if (x) { x.textContent = 'Saved.'; } });
		});
	}

	/* ---- for projects.js ------------------------------------------------- */
	function panel(v, ro, pid) {
		// The line was pressed on one Project: another Project opens with the line again.
		if (state.startOpen !== String(pid)) { state.startOpen = ''; }
		says = {}; // the Project was read again: what an earlier press said is old
		found = {};
		Object.keys(infos).forEach(function (k) { if (k !== String(pid)) { delete infos[k]; } });
		return ordersHtml(v, ro, pid);
	}

	function bind(el, v, done) {
		var sec = el.querySelector('.zprj-orders');
		if (sec) {
			sec._v = v;
			sec._done = done;
			wire(sec);
		}
	}

	/* Is an order on the page being filled in, a check being answered, or the PO on show? */
	function isBusy() {
		return !!document.querySelector('.zprj-editor') || Array.prototype.some.call(document.querySelectorAll('.zprj-check-in'), function (x) { return x.value !== ''; }) || !!document.getElementById('zprj-counter');
	}

	window.ZJOBProjectOrders = { panel: panel, bind: bind, act: orderAct, busy: isBusy, loadDesk: loadDesk, deskAct: deskAct, html: ordersHtml, state: state };
})();
