/**
 * Zorderz Prep - the sizes of a customer's job, typed on the page or read off a photo of the sheet they are on.
 *
 * For a job whose CRM lead holds no measurements, or that has no lead at all (it came from billing or from Jobs). What is
 * saved is the job's measurements for everybody who opens it (ZPREP_Job_Sizes), until its lead has some of its own.
 *
 * A photo only fills the rows in: each says what it was read as, one that is not sure asks to be checked, and nothing is
 * saved until the person ticks that they compared the rows with the photo (shop-orders.js; the server asks again).
 *
 * window.ZPREPSizes = {
 *   form( host, o )     draws the form in host
 *        o.post( action, data ) -> Promise
 *        o.job              { lead_id, source_job, customer_name }: whose sizes these are, fixed when the form is drawn
 *        o.kinds            [ { id, label, standard } ]; standard: the kind has a size of its own, and may be left without one
 *        o.headed           the page has its heading above the form already
 *        o.colors           the colours of the rolls
 *        o.photo            may this person have a photo read?
 *        o.typed            { rows, version } as they are saved now, or null
 *        o.saved( typed )   they are saved; o.closed(): the person put the form away
 *   typing()            is something typed in the form that is not saved?
 *   close()             puts the form away without asking
 * }
 *
 * @package Zorderz\Prep
 */
(function (root) {
	'use strict';

	var doc = root.document;
	var S = null; // the form on the page: { host, o, first: how it looked when it was drawn }

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}
	function options(list, chosen, blank) {
		return (blank == null ? '' : '<option value="">' + esc(blank) + '</option>') + list.map(function (o) {
			return '<option value="' + esc(o.v) + '"' + (o.v === chosen ? ' selected' : '') + '>' + esc(o.t) + '</option>';
		}).join('');
	}

	/* One row. Its classes are the internal order's, so that the photo part fills both alike. */
	function rowHtml(o, r) {
		r = r || {};
		var kinds = (o.kinds || []).map(function (k) { return { v: k.id, t: k.label }; });
		if (r.kind && !kinds.some(function (k) { return k.v === r.kind; })) { kinds.push({ v: r.kind, t: r.kind }); } // one that has left the list since
		return '<div class="zprep-io-row zprep-sz-row">' +
			'<label class="zprep-io-f zprep-io-f-kind"><span>Kind</span><select class="zprep-w-input zprep-io-v-kind">' + options(kinds, r.kind) + '</select></label>' +
			'<label class="zprep-io-f"><span>Qty</span><input class="zprep-w-input zprep-io-v-qty" type="number" inputmode="numeric" min="1" value="' + esc(r.qty || 1) + '"></label>' +
			'<label class="zprep-io-f"><span>Width, in.</span><input class="zprep-w-input zprep-io-v-w" type="number" inputmode="decimal" step="any" min="0" value="' + esc(r.width) + '"></label>' +
			'<label class="zprep-io-f"><span>Height, in.</span><input class="zprep-w-input zprep-io-v-h" type="number" inputmode="decimal" step="any" min="0" value="' + esc(r.height) + '"></label>' +
			'<label class="zprep-io-f"><span>Color</span><select class="zprep-w-input zprep-io-v-color">' + options((o.colors || []).map(function (c) { return { v: c, t: c }; }), r.color, 'The usual') + '</select></label>' +
			'<button type="button" class="zprep-w-btn zprep-w-btn-ghost zprep-io-v-del" aria-label="Remove this row">×</button>' +
			'<label class="zprep-io-f zprep-io-f-notes"><span>Notes</span><input class="zprep-w-input zprep-io-v-notes" type="text" maxlength="191" value="' + esc(r.notes) + '"></label>' +
			'</div>';
	}

	function collect(host) {
		return Array.prototype.map.call(host.querySelectorAll('.zprep-sz-row'), function (r) {
			var v = function (cls) { var e = r.querySelector(cls); return e ? String(e.value).trim() : ''; };
			return { kind: v('.zprep-io-v-kind') || 'custom', qty: v('.zprep-io-v-qty'), width: v('.zprep-io-v-w'), height: v('.zprep-io-v-h'), color: v('.zprep-io-v-color'), notes: v('.zprep-io-v-notes') };
		});
	}
	/* A row nobody has put anything in is no row. */
	function empty(r) { return r.width === '' && r.height === '' && r.notes === ''; }

	/* Why the rows cannot be saved yet, or ''. The server checks again. */
	function problem(o, rows) {
		if (!rows.length) { return 'Add at least one row.'; }
		var why = '';
		rows.some(function (r, i) {
			var at = 'Row ' + (i + 1) + ' ';
			var own = (o.kinds || []).some(function (k) { return k.id === r.kind && k.standard; });
			if (!(parseInt(r.qty, 10) > 0)) { why = at + 'needs a quantity.'; }
			else if ((r.width === '') !== (r.height === '') || (r.width === '' && !own)) { why = at + 'needs a width and a height.'; }
			else if (r.width !== '' && (!(Number(r.width) > 0) || !(Number(r.height) > 0))) { why = at + 'has a size that is not a number.'; }
			return why !== '';
		});
		return why;
	}

	function say(text, kind) {
		var m = S && S.host.querySelector('.zprep-sz-msg');
		if (m) { m.className = 'zprep-io-msg zprep-sz-msg' + (kind ? ' ' + kind : ''); m.textContent = text || ''; }
	}
	function now() { return S ? JSON.stringify(collect(S.host)) : ''; }
	function typing() { return !!S && now() !== S.first; }
	function close() { if (S) { S.host.textContent = ''; S.host.hidden = true; S = null; } }

	function form(host, o) {
		var rows = (o.typed && o.typed.rows) || [];
		host.hidden = false;
		host.innerHTML = '<div class="zprep-w-form zprep-sz">' +
			(o.headed ? '' : '<h4>The sizes of this job</h4>') +
			'<p class="zprep-w-hint">Type each piece as it is to be cut. Everybody who opens the job then plans from these.</p>' +
			(o.photo ? '<div class="zprep-sz-photo"></div>' : '') +
			'<div><div class="zprep-sz-rows">' + (rows.length ? rows : [{}]).map(function (r) { return rowHtml(o, r); }).join('') + '</div>' +
			'<button type="button" class="zprep-w-btn zprep-w-btn-ghost zprep-sz-add">Add a row</button><div class="zprep-sz-sure"></div></div>' +
			'<div class="zprep-io-msg zprep-sz-msg" role="status"></div>' +
			'<div class="zprep-w-form-row"><button type="button" class="zprep-w-btn zprep-w-btn-primary zprep-sz-save">Save and use these sizes</button>' +
			' <button type="button" class="zprep-w-btn zprep-w-btn-ghost zprep-sz-no">Cancel</button></div></div>';
		S = { host: host, o: o, first: '' };
		S.first = now();
		var mine = S, holder = host.querySelector('.zprep-sz-rows'), photo = null;
		var add = function () { holder.insertAdjacentHTML('beforeend', rowHtml(o)); return holder.lastElementChild; };
		if (o.photo && root.ZPREPShop && root.ZPREPPhoto) {
			photo = root.ZPREPShop.form({
				photo: host.querySelector('.zprep-sz-photo'), sure: host.querySelector('.zprep-sz-sure'), rows: holder, addRow: add,
				button: '📷 Read a photo of the sizes', hint: 'Fills in the rows from a photo of the sheet. The photo is not kept.', instead: 'Or type the sizes.',
				action: 'zprep_job_photo_read', data: { lead_id: o.job.lead_id || 0, source_job: o.job.source_job || '' }, post: o.post
			});
		}
		host.querySelector('.zprep-sz-add').addEventListener('click', add);
		holder.addEventListener('click', function (e) {
			var b = e.target && e.target.closest ? e.target.closest('.zprep-io-v-del') : null, row = b && b.closest('.zprep-sz-row');
			if (row) { holder.removeChild(row); if (!holder.querySelector('.zprep-sz-row')) { add(); } }
		});
		var no = host.querySelector('.zprep-sz-no'), sure = false;
		no.addEventListener('click', function () {
			if (typing() && !sure) { sure = true; no.textContent = 'Throw away what I typed'; say('What you typed is not saved.', 'err'); return; }
			close();
			if (o.closed) { o.closed(); }
		});
		host.addEventListener('input', function () { if (sure) { sure = false; no.textContent = 'Cancel'; say(''); } });
		var save = host.querySelector('.zprep-sz-save');
		save.addEventListener('click', function () {
			var got = collect(host).filter(function (r) { return !empty(r) || (o.kinds || []).some(function (k) { return k.id === r.kind && k.standard; }); });
			var why = (photo && photo.problem()) || problem(o, got);
			if (why) { say(why, 'err'); return; }
			var data = { lead_id: o.job.lead_id || 0, source_job: o.job.source_job || '', customer_name: o.job.customer_name || '', rows: got, version: (o.typed && o.typed.version) || '' };
			var more = photo ? photo.args() : {};
			Object.keys(more).forEach(function (k) { data[k] = more[k]; });
			save.disabled = true; save.textContent = 'Saving…'; say('');
			var back = function () { save.disabled = false; save.textContent = 'Save and use these sizes'; };
			o.post('zprep_job_sizes_save', data).then(function (res) {
				if (S !== mine) { return; } // the form was put away, or another job's is open
				back();
				if (!res || !res.success) { say((res && res.data && res.data.message) || 'The sizes were not saved. Try again.', 'err'); return; }
				close();
				o.saved((res.data && res.data.typed) || null);
			}).catch(function () { if (S === mine) { back(); say('Network error. The sizes were not saved.', 'err'); } });
		});
	}

	root.ZPREPSizes = { form: form, typing: typing, close: close, problem: problem };
})(window);
