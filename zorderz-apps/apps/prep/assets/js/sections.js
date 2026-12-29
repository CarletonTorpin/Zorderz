/**
 * Zorderz Prep - field measurements of a long run ("sections"), and how a long run prints.
 *
 * A run is a length the estimate sold as one line: the plan prints it as "needs a field measurement".
 * The person at the site measures each panel here, in order along the run; the server keeps the panels
 * (ZPREP_Sections) and the next plan cuts them on one continuous pull with cumulative tape marks. The verdict on the
 * total against the quoted run uses the same thresholds as the server (ok / a few inches over / over).
 *
 * The sheet they wrote on can be photographed (photo.js): its panels are added below, in the page's order, under the photo.
 * One the reader was not sure of, or that is not on the page as it was read, asks to be checked, and nothing is saved until
 * each is, and the person ticks that they compared the panels with the photo. The server asks for that word again.
 *
 * The lengths can also be typed in one go, pasted, or said ("72, 68, 64", "30x72 x2"): the page reads them itself.
 *
 * Saving always keeps the numbers. The plan waits for a person where the panels come to more than was taken out plus the
 * leeway, or where one is higher than the run: they change the panels, or say to go ahead.
 *
 * window.ZPREPSections = { tolerance( measured, quoted, grace ), fromText( text, height, comma ), runButton( d ), pageExtra( page ),
 *                          open( ctx ), close(), typing() }
 *   ctx = { post( action, data ) -> Promise, job: { lead_id, source_job }, colors: [], run: deliverable|null, photo: bool, comma: bool, done() }
 *
 * @package Zorderz\Prep
 */
(function () {
	'use strict';

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}
	function fmt(n) {
		n = Number(n) || 0;
		return Math.abs(n - Math.round(n)) < 0.001 ? String(Math.round(n)) : String(Math.round(n * 100) / 100);
	}
	function feet(inches) {
		var ft = Math.floor(inches / 12);
		return ft + "' " + fmt(inches - ft * 12) + '"';
	}

	/* The same three verdicts as ZPREP_Sections::tolerance(). */
	function tolerance(measured, quoted, grace) {
		grace = Math.max(0, Number(grace) || 0);
		if (!(quoted > 0)) { return { level: 'none', over_in: 0, remaining_in: 0 }; }
		var over = Math.round((measured - quoted) * 100) / 100;
		var level = over <= 0 ? 'ok' : (over <= grace ? 'warn' : 'over');
		return { level: level, over_in: Math.max(0, over), remaining_in: Math.round(Math.max(0, quoted - measured) * 100) / 100 };
	}

	/* Panels from a line of field notes. "72, 68, 64" (or 72 68 64, as speech writes it): three lengths at the height given;
	 * "30x72": 30 high, 72 long; "x2" after a size, or after a length and a space: two of them. comma: the business writes 72,5 for
	 * 72.5, so its lengths are parted by a space, a semicolon or a new line. */
	function fromText(text, height, comma) {
		var out = [], h = Number(height) > 0 ? Number(height) : '';
		var t = String(text || '').toLowerCase();
		if (comma) { t = t.replace(/(\d),(\d)/g, '$1.$2'); }
		t = t.replace(/\bby\b|[×*]/g, 'x').replace(/\btimes\s*(\d)/g, ' x$1').replace(/["”″]|\b(?:inches|inch|in)\b/g, ' ');
		t.split(/[\n,;]+/).forEach(function (part) {
			var re = /(\d+(?:\.\d+)?)(?:(\s*)x(\s*)(\d+(?:\.\d+)?))?(?:\s*x\s*(\d{1,3})(?![\d.]))?/g, m;
			while ((m = re.exec(part)) !== null) {
				var a = Number(m[1]), b = m[4] ? Number(m[4]) : 0, many = m[5] ? Number(m[5]) : 1;
				var times = b > 0 && !m[5] && m[2] !== '' && m[3] === '' && b <= 20 && b === Math.floor(b); // "72 x2": two, not 72 by 2
				if (times) { many = b; b = 0; }
				if (a > 0) { out.push(b > 0 ? { h: a, w: b, qty: many || 1, label: '' } : { h: h, w: a, qty: many || 1, label: '' }); }
			}
		});
		return out;
	}

	function runButton(d) {
		if (!d || !d.is_run) { return ''; }
		var dims = Object.keys(d.dimensions || {})[0] || '';
		return '<button type="button" class="zprep-w-btn zprep-w-btn-secondary zprep-sec-open" data-run-dims="' + esc(dims) + '" data-run-key="' + esc(d.run_key || '') + '">Measure the panels</button>';
	}

	/* A long run's page: how wide to cut it, and the tape marks from the same end; or "needs a field measurement". */
	function pageExtra(page) {
		if (!page || !page.compressed) { return ''; }
		if (page.needs_sections) {
			return '<div class="zprep-sec-note">Needs a field measurement: about ' + esc(feet(page.run_length_in || 0)) + ' set aside, ' +
				esc(fmt(page.run_height_in || 0)) + '" high. Measure the panels, then plan again.</div>';
		}
		var cuts = (page.crosscuts || []).map(function (c, i) {
			return '<li>Mark ' + (i + 1) + ': ' + esc(feet(c.at_in)) + ' (' + esc(fmt(c.at_in)) + '") → panel ' + esc(fmt(c.piece)) + '"' + (c.label ? ' ' + esc(c.label) : '') + '</li>';
		}).join('');
		return '<div class="zprep-sec-note">One continuous pull of ' + esc(feet(page.sheet_length || 0)) + '. Rip to ' + esc(fmt(page.trim_to_in || 0)) +
			'" wide, then cut across at each mark, measured from the same end:</div><ol class="zprep-sec-cuts">' + cuts + '</ol>';
	}

	var S = { ctx: null, list: [], grace: 6, high: 2, edit: null, photo: null, turn: 0, text: '', first: '', mic: null };

	/* Nothing read from a photo yet. */
	function noPhoto() { S.turn++; S.photo = { urls: [], said: '', kind: '', written: '', used: false, sure: false }; }

	function box() {
		var b = document.getElementById('zprep-sec-panel');
		if (!b) {
			b = document.createElement('div');
			b.id = 'zprep-sec-panel';
			b.className = 'zprep-sec-panel';
			b.setAttribute('role', 'dialog');
			b.setAttribute('aria-label', 'Field measurements');
			document.body.appendChild(b);
			b.addEventListener('click', onClick);
			b.addEventListener('input', onInput);
		}
		return b;
	}

	function blank(run) {
		var dims = String((run && run.dims) || '').match(/([\d.]+)"\s*[x×]\s*([\d.]+)"/);
		return { id: 0, name: '', color: (S.ctx.colors || [])[0] || '', run_length_in: dims ? dims[1] : '', run_height_in: dims ? dims[2] : '', panels: [{ h: dims ? dims[2] : '', w: '', qty: 1, label: '' }], notes: '' };
	}

	/* Is something typed here that is not saved? */
	function state() { return S.edit ? JSON.stringify([S.edit.name, S.edit.notes, S.edit.run_length_in, S.edit.run_height_in, S.edit.panels.map(function (p) { return [String(p.h), String(p.w), String(p.qty), String(p.label || '')]; }), S.text]) : ''; }
	function typing() {
		var b = document.getElementById('zprep-sec-panel');
		if (!S.edit || !b || b.hidden) { return false; }
		readForm();
		return state() !== S.first;
	}
	function start(edit) { S.edit = edit; S.text = ''; S.first = state(); }

	/* Said aloud, where the browser can write speech down: into the box, for the person to look at before it is added. */
	function hears() { return window.SpeechRecognition || window.webkitSpeechRecognition || null; }
	function stopMic() {
		var m = S.mic; S.mic = null;
		if (m) { m.onend = null; try { m.stop(); } catch (e) { /* it had stopped */ } }
		var b = document.getElementById('zprep-sec-panel'), k = b && b.querySelector('[data-a="mic"]');
		if (k) { k.textContent = '🎤 Say them'; }
	}
	function mic() {
		if (S.mic) { stopMic(); return; }
		var Hear = hears(), m = new Hear(), had = S.text;
		m.continuous = true; m.interimResults = true;
		if (document.documentElement && document.documentElement.lang) { m.lang = document.documentElement.lang; }
		m.onresult = function (ev) {
			if (S.mic !== m) { return; }
			var fresh = '';
			for (var i = 0; i < ev.results.length; i++) { fresh += ev.results[i][0].transcript + ' '; }
			S.text = (had + ' ' + fresh).replace(/\s+/g, ' ').trim();
			var t = box().querySelector('[data-f="text"]'); if (t) { t.value = S.text; }
		};
		m.onerror = function () { if (S.mic === m) { stopMic(); say('The microphone did not answer. Type or paste the lengths.'); } };
		m.onend = function () { if (S.mic === m) { stopMic(); } };
		S.mic = m;
		try { m.start(); } catch (e) { stopMic(); say('The microphone did not answer. Type or paste the lengths.'); return; }
		var k = box().querySelector('[data-a="mic"]'); if (k) { k.textContent = '● Listening. Tap to stop'; }
	}

	/* The panels that are higher than the run they come out of, by more than the leeway: their numbers in the list. */
	function tooHigh(e) {
		var run = parseFloat(e.run_height_in) || 0;
		return run > 0 ? e.panels.map(function (p, i) { return parseFloat(p.h) > run + S.high ? i + 1 : 0; }).filter(Boolean) : [];
	}
	/* Why the plan waits for a person, or ''. */
	function held(e) {
		var m = 0, high = tooHigh(e), why = [];
		e.panels.forEach(function (p) { var w = parseFloat(p.w); if (w > 0) { m += w * (parseInt(p.qty, 10) || 1); } });
		var t = tolerance(m, parseFloat(e.run_length_in) || 0, S.grace);
		if (t.level === 'over') { why.push('The panels come to ' + feet(t.over_in) + ' more than was taken out.'); }
		if (high.length) { why.push((high.length === 1 ? 'Panel ' + high[0] + ' is' : 'Panels ' + high.join(', ') + ' are') + ' higher than the ' + fmt(e.run_height_in) + '" of the run.'); }
		return why.join(' ');
	}

	function readForm() {
		var b = box(), e = S.edit;
		var val = function (sel) { var x = b.querySelector(sel); return x ? x.value : ''; };
		e.name = val('[data-f="name"]');
		e.color = val('[data-f="color"]');
		e.run_length_in = val('[data-f="run_length_in"]');
		e.run_height_in = val('[data-f="run_height_in"]');
		e.notes = val('[data-f="notes"]');
		S.text = val('[data-f="text"]');
		b.querySelectorAll('[data-p]').forEach(function (x) {
			var i = parseInt(x.getAttribute('data-i'), 10);
			if (e.panels[i]) { e.panels[i][x.getAttribute('data-p')] = x.value; }
		});
		b.querySelectorAll('[data-ok]').forEach(function (x) {
			var p = e.panels[parseInt(x.getAttribute('data-i'), 10)];
			if (p) { p.ok = !!x.checked; }
		});
		var sure = b.querySelector('[data-sure]');
		if (sure) { S.photo.sure = !!sure.checked; }
	}

	/* Does a panel read from the photo still wait for a person? A number that is missing is typed; one to check is ticked. */
	function hasSize(p) { return parseFloat(p.h) > 0 && parseFloat(p.w) > 0; }
	function isOpen(p) { return !!p.check && (!hasSize(p) || (!p.missing && !p.ok)); }
	function checkHtml(p, i) {
		if (!p.check) { return ''; }
		return '<div class="zprep-sec-check' + (isOpen(p) ? '' : ' is-answered') + '" data-check="' + i + '"><span>Panel ' + (i + 1) +
			(p.missing ? ': a number could not be read. Type it from the sheet.</span>' : ': check it against the photo.</span><label><input type="checkbox" data-ok data-i="' + i + '"' + (p.ok ? ' checked' : '') + '> Checked</label>') + '</div>';
	}

	/* The photo's part of the form: its button, what is said, the photos, and what is written on them. */
	function photoHtml() {
		if (!S.ctx.photo || !window.ZPREPPhoto) { return ''; }
		return '<div class="zprep-sec-photo"><div class="zprep-io-msg ' + esc(S.photo.kind) + '" role="status">' + esc(S.photo.said) + '</div></div><div class="zprep-ph-shelf" hidden></div>' +
			(S.photo.written ? '<div class="zprep-sec-written">On the page: ' + esc(S.photo.written) + '</div>' : '');
	}
	function mountPhoto() {
		var at = box().querySelector('.zprep-sec-photo');
		if (!at) { return; }
		at.insertBefore(window.ZPREPPhoto.button('📷 Read a photo of the sheet', readPhoto), at.firstChild);
		window.ZPREPPhoto.shelf(box().querySelector('.zprep-ph-shelf'), S.photo.urls);
	}
	function readPhoto(files) {
		readForm();
		var e = S.edit, mine = ++S.turn, job = S.ctx.job || {};
		window.ZPREPPhoto.read({
			files: files, most: 6, post: S.ctx.post, action: 'zprep_section_transcribe', instead: 'Or type the measurements.',
			data: { lead_id: job.lead_id || 0, source_job: job.source_job || '', run_length_in: e.run_length_in || '', run_height_in: e.run_height_in || '', hint: e.notes || '' },
			alive: function () { return mine === S.turn && S.edit === e && !box().hidden; },
			show: function (urls) { S.photo.urls = S.photo.urls.concat(urls); window.ZPREPPhoto.shelf(box().querySelector('.zprep-ph-shelf'), S.photo.urls); },
			say: function (t, k) { S.photo.said = t; S.photo.kind = k || ''; var m = box().querySelector('.zprep-sec-photo .zprep-io-msg'); if (m) { m.className = 'zprep-io-msg ' + S.photo.kind; m.textContent = t; } },
			done: function (d) {
				readForm(); // what was typed while the page was read stays
				e.panels = e.panels.filter(function (p) { return p.check || String(p.w).trim() !== '' || String(p.label || '').trim() !== ''; }); // blank rows go
				(d.panels || []).forEach(function (p) {
					e.panels.push({ h: p.h, w: p.w, qty: p.qty || 1, label: p.label || '', check: !!p.check, missing: !hasSize(p), ok: false });
				});
				var n = (d.panels || []).length, asks = e.panels.filter(isOpen).length;
				S.photo.used = true;
				S.photo.sure = false; // another page: the person looks again
				S.photo.written = [S.photo.written, d.transcription || ''].filter(Boolean).join('\n');
				S.photo.kind = asks ? 'err' : 'ok';
				S.photo.said = 'Read ' + n + ' panel' + (n === 1 ? '' : 's') + '. ' + (asks ? asks + (asks === 1 ? ' needs' : ' need') + ' a look, marked below. ' : '') + 'Compare each panel with the photo.' +
					(d.reader && d.reader.said ? ' ' + d.reader.said : '');
				render();
			}
		});
	}

	function totals() {
		var e = S.edit, m = 0;
		e.panels.forEach(function (p) { var w = parseFloat(p.w), q = parseInt(p.qty, 10) || 1; if (w > 0) { m += w * q; } });
		var t = tolerance(m, parseFloat(e.run_length_in) || 0, S.grace);
		var words = { ok: 'Covered' + (t.remaining_in > 0 ? ', ' + feet(t.remaining_in) + ' to spare' : '') + '.',
			warn: feet(t.over_in) + ' over the quoted run: within the usual crosscut loss. Go ahead, but it may come up short.',
			over: feet(t.over_in) + ' over the quoted run: more than was taken out. Check the stock before cutting.',
			none: 'No quoted run to measure against.' };
		var high = tooHigh(e);
		return '<div class="zprep-sec-total is-' + (high.length ? 'over' : t.level) + '">Measured ' + esc(feet(m)) + '. ' + esc(words[t.level]) +
			(high.length ? ' ' + esc((high.length === 1 ? 'Panel ' + high[0] + ' is' : 'Panels ' + high.join(', ') + ' are') + ' higher than the run.') : '') + '</div>';
	}

	function render() {
		var b = box(), e = S.edit;
		var html = '<div class="zprep-sec-head"><strong>Field measurements</strong><button type="button" class="zprep-w-btn zprep-w-btn-secondary" data-a="close">Close</button></div>';
		html += S.list.map(function (s) {
			return '<div class="zprep-sec-item"><span>' + esc(s.name || 'Section') + ' · ' + esc(s.panel_count) + (1 === Number(s.panel_count) ? ' panel · ' : ' panels · ') + esc(feet(s.measured_in || 0)) + '</span>' +
				'<button type="button" class="zprep-w-btn zprep-w-btn-secondary" data-a="edit" data-id="' + s.id + '">Edit</button>' +
				'<button type="button" class="zprep-w-btn zprep-w-btn-secondary" data-a="del" data-id="' + s.id + '">Delete</button></div>';
		}).join('');
		if (e) {
			html += '<div class="zprep-sec-form"><input type="text" data-f="name" maxlength="128" placeholder="Name (e.g. north side)" value="' + esc(e.name) + '">' +
				'<label>Color <select data-f="color">' + (S.ctx.colors || []).map(function (c) { return '<option value="' + esc(c) + '"' + (c === e.color ? ' selected' : '') + '>' + esc(c) + '</option>'; }).join('') + '</select></label>' +
				'<label>Quoted run (in) <input type="number" step="0.25" data-f="run_length_in" value="' + esc(e.run_length_in) + '"></label>' +
				'<label>Height (in) <input type="number" step="0.25" data-f="run_height_in" value="' + esc(e.run_height_in) + '"></label>' +
				photoHtml() +
				'<label class="zprep-sec-text">Lengths in one go<textarea data-f="text" rows="2" placeholder="72' + (S.ctx.comma ? '; 68; 64' : ', 68, 64') + ' or 30x72 x2">' + esc(S.text) + '</textarea></label>' +
				'<div class="zprep-sec-actions"><button type="button" class="zprep-w-btn zprep-w-btn-secondary" data-a="text">Add these panels</button>' +
				(hears() ? '<button type="button" class="zprep-w-btn zprep-w-btn-secondary" data-a="mic">🎤 Say them</button>' : '') + '</div>' +
				'<div class="zprep-sec-panels"><div class="zprep-sec-ph"><span>Height</span><span>Length</span><span>Qty</span><span>Label</span></div>' +
				e.panels.map(function (p, i) {
					return '<div class="zprep-sec-row"><input type="number" step="0.25" data-p="h" data-i="' + i + '" value="' + esc(p.h) + '" aria-label="Height">' +
						'<input type="number" step="0.25" data-p="w" data-i="' + i + '" value="' + esc(p.w) + '" aria-label="Length">' +
						'<input type="number" min="1" data-p="qty" data-i="' + i + '" value="' + esc(p.qty || 1) + '" aria-label="Quantity">' +
						'<input type="text" maxlength="64" data-p="label" data-i="' + i + '" value="' + esc(p.label || '') + '" aria-label="Label">' +
						'<button type="button" data-a="rm" data-i="' + i + '" aria-label="Remove">&times;</button></div>' + checkHtml(p, i);
				}).join('') + '<button type="button" class="zprep-w-btn zprep-w-btn-secondary" data-a="add">Add a panel</button></div>' +
				'<div class="zprep-sec-live">' + totals() + '</div>' +
				'<textarea data-f="notes" rows="2" maxlength="2000" placeholder="Notes">' + esc(e.notes) + '</textarea>' +
				(S.photo.used ? '<label class="zprep-ph-sure"><input type="checkbox" data-sure' + (S.photo.sure ? ' checked' : '') + '> I compared each panel with the photo</label>' : '') +
				(e.held ? '<div class="zprep-sec-held" role="alert">Saved, but not planned: ' + esc(e.held) + ' Check the numbers, or the stock.</div>' : '') +
				'<div class="zprep-sec-actions"><button type="button" class="zprep-w-btn zprep-w-btn-primary" data-a="save">Save and plan again</button>' +
				(e.held ? '<button type="button" class="zprep-w-btn zprep-w-btn-secondary" data-a="ahead">Go ahead anyway</button>' : '') + '</div></div>';
		} else {
			html += '<button type="button" class="zprep-w-btn zprep-w-btn-secondary" data-a="new">Measure another run</button>';
		}
		html += '<div class="zprep-sec-msg" aria-live="polite"></div>';
		b.innerHTML = html;
		b.hidden = false;
		mountPhoto();
	}

	function say(m) { var x = box().querySelector('.zprep-sec-msg'); if (x) { x.textContent = m; } }

	function onInput(ev) {
		if (!S.edit || !ev.target.closest('[data-p],[data-f],[data-ok]')) { return; }
		readForm();
		var live = box().querySelector('.zprep-sec-live');
		if (live) { live.innerHTML = totals(); }
		box().querySelectorAll('[data-check]').forEach(function (x) {
			var p = S.edit.panels[parseInt(x.getAttribute('data-check'), 10)];
			x.className = 'zprep-sec-check' + (p && isOpen(p) ? '' : ' is-answered');
		});
	}

	function onClick(ev) {
		var a = ev.target.closest('[data-a]');
		if (!a) { return; }
		var act = a.getAttribute('data-a');
		if (act === 'close') {
			if (typing() && a.getAttribute('data-sure') !== '1') { a.setAttribute('data-sure', '1'); a.textContent = 'Close without saving'; say('What you typed is not saved.'); return; }
			close();
			return;
		}
		if (S.edit) { readForm(); }
		if (act === 'new') { noPhoto(); start(blank(null)); render(); return; }
		if (act === 'mic') { mic(); return; }
		if (act === 'text') {
			stopMic();
			var rows = S.edit.panels, prev = rows[rows.length - 1] || {};
			var got = fromText(S.text, parseFloat(prev.h) || parseFloat(S.edit.run_height_in) || 0, !!S.ctx.comma);
			if (!got.length) { say('No lengths were found in that. Type them like this: 72' + (S.ctx.comma ? '; 68; 64' : ', 68, 64') + '.'); return; }
			S.edit.panels = rows.filter(function (p) { return p.check || String(p.w).trim() !== '' || String(p.label || '').trim() !== ''; }).concat(got); // blank rows go
			S.text = '';
			render();
			say('Added ' + got.length + (got.length === 1 ? ' panel.' : ' panels.') + ' Check them above, then save.');
			return;
		}
		if (act === 'ahead' && typing()) { say('You changed something since. Press "Save and plan again" first.'); return; }
		if (act === 'ahead') { S.edit = null; close(); if (typeof S.ctx.done === 'function') { S.ctx.done(); } return; }
		if (act === 'add') { S.edit.panels.push({ h: (S.edit.panels[S.edit.panels.length - 1] || {}).h || '', w: '', qty: 1, label: '' }); render(); return; }
		if (act === 'rm') { S.edit.panels.splice(parseInt(a.getAttribute('data-i'), 10), 1); render(); return; }
		if (act === 'edit') {
			var s = S.list.filter(function (x) { return String(x.id) === a.getAttribute('data-id'); })[0];
			if (s) { noPhoto(); start(JSON.parse(JSON.stringify({ id: s.id, name: s.name, color: s.color, run_length_in: s.run_length_in || '', run_height_in: s.run_height_in || '', panels: s.panels.length ? s.panels : [{ h: '', w: '', qty: 1 }], notes: s.notes || '' }))); render(); }
			return;
		}
		var ctx = S.ctx, job = ctx.job || {};
		if (act === 'del') {
			a.disabled = true;
			S.ctx.post('zprep_section_delete', { lead_id: job.lead_id || 0, source_job: job.source_job || '', id: a.getAttribute('data-id') }).then(function () { if (S.ctx === ctx) { load(); } }).catch(function () { if (S.ctx === ctx) { a.disabled = false; say('Network error. It was not deleted.'); } });
			return;
		}
		if (act === 'save') {
			var e = S.edit, open = e.panels.filter(isOpen).length;
			if (open) { say(open + (open === 1 ? ' panel read from the photo still needs' : ' panels read from the photo still need') + ' a look: type the missing number, or tick Checked.'); return; }
			if (S.photo.used && !S.photo.sure) { say('Compare each panel with the photo, then tick that you have.'); return; }
			if (S.text.trim() !== '') { say('Some lengths are still in the box. Press "Add these panels", or empty it.'); return; }
			var half = e.panels.map(function (p, i) { return !hasSize(p) && (String(p.w).trim() !== '' || String(p.label || '').trim() !== '') ? i + 1 : 0; }).filter(Boolean);
			if (half.length) { say('Panel ' + half.join(', ') + (half.length === 1 ? ' needs' : ' need') + ' a height and a length.'); return; }
			stopMic();
			e.held = '';
			var data = {
				lead_id: job.lead_id || 0, source_job: job.source_job || '', id: e.id || 0, name: e.name, color: e.color,
				run_length_in: e.run_length_in, run_height_in: e.run_height_in, notes: e.notes,
				panels: JSON.stringify(e.panels.filter(hasSize).map(function (p) { return { h: p.h, w: p.w, qty: p.qty, label: p.label || '', note: p.note || '' }; }))
			};
			if (S.photo.used) { data.source = 'photo'; data.photo_checked = '1'; }
			a.disabled = true;
			ctx.post('zprep_section_save', data).then(function (res) {
				if (S.ctx !== ctx) { return; } // the panel is another job's by now
				a.disabled = false;
				if (!res || !res.success) { say((res && res.data && res.data.message) || 'The section could not be saved.'); return; }
				var why = held(e);
				if (why) { // the numbers are kept; whether to cut by them is a person's to say
					e.id = (res.data && res.data.id) || e.id;
					e.held = why;
					start(e);
					noPhoto();
					load(); // the list above the form then holds this one too
					return;
				}
				S.edit = null;
				close();
				if (typeof ctx.done === 'function') { ctx.done(); }
			}).catch(function () { if (S.ctx === ctx) { a.disabled = false; say('Network error. The panels were not saved.'); } });
		}
	}

	function load() {
		var ctx = S.ctx, job = ctx.job || {};
		return ctx.post('zprep_section_list', { lead_id: job.lead_id || 0, source_job: job.source_job || '' }).then(function (res) {
			if (S.ctx !== ctx) { return; } // a slow answer for the job before this one
			S.list = (res && res.success && res.data && res.data.sections) || [];
			S.grace = (res && res.data && res.data.grace_in != null) ? res.data.grace_in : 6;
			S.high = (res && res.data && res.data.height_grace_in != null) ? Number(res.data.height_grace_in) : 2;
			if (S.edit) { readForm(); } // what was typed while the list was on its way stays
			render();
		}).catch(function () { if (S.ctx === ctx) { say('The panels saved before could not be loaded. Close this and open it again.'); } });
	}

	function open(ctx) {
		stopMic();
		S.ctx = ctx;
		S.list = []; // never the panels of the job before this one
		noPhoto();
		start(ctx.run ? blank(ctx.run) : null);
		render();
		load();
	}
	/* Put the panel away. What is typed in it is gone: whoever closes it for a person has asked them (typing()). */
	function close() {
		stopMic();
		S.edit = null;
		var b = document.getElementById('zprep-sec-panel');
		if (b) { b.hidden = true; }
	}

	window.ZPREPSections = { tolerance: tolerance, fromText: fromText, runButton: runButton, pageExtra: pageExtra, open: open, close: close, typing: typing };
})();
