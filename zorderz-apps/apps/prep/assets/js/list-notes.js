/**
 * Zorderz Prep - what stands around the list of jobs, and is not a card: when billing was read, how many jobs there are when
 * not all are shown, and the paid jobs that left the list, each with a press that puts it back.
 *
 * window.ZPREPList = {
 *   draw( host, d, ctx )   d: the server's answer to zprep_approved_to_cut; ctx = { post( action, data ) -> Promise, all(), reload() }
 *   age( seconds )         "Billing was read 3 min ago.", or ''
 *   area( job )            a card's sold material in words, as markup, or ''
 * }
 * All of it is written as text: names and numbers in it are other people's words.
 *
 * @package Zorderz\Prep
 */
(function (root) {
	'use strict';

	var doc = root.document;
	var open = false; // are the paid jobs shown? Kept over a reload

	function el(tag, cls, text) {
		var e = doc.createElement(tag);
		if (cls) { e.className = cls; }
		if (text != null) { e.textContent = text; }
		return e;
	}
	function press(text, run) {
		var b = el('button', 'zprep-w-btn zprep-w-btn-ghost', text);
		b.type = 'button';
		b.addEventListener('click', function () { run(b); });
		return b;
	}

	function age(s) {
		if (s == null || isNaN(s)) { return ''; }
		var m = Math.floor(Number(s) / 60);
		return 'Billing was read ' + (m < 1 ? 'just now' : (m < 60 ? m + ' min ago' : Math.floor(m / 60) + ' h ago')) + '.';
	}

	/* How much was sold, for a job nobody has planned yet: the plan's own area takes its place once there is one. */
	function area(j) {
		var a = j && j.sold_area;
		if (!a || !(Number(a.area) > 0) || (j.plan_preview && j.plan_preview.pieces > 0) || j.billing_possible) { return ''; }
		var e = el('span', 'zprep-w-atc-preview', '≈ ' + Math.round(Number(a.area)) + ' sq ft' + (j.paper_color && j.paper_color.color ? ' ' + j.paper_color.color : '') + ' sold');
		return e.outerHTML;
	}

	function cleared(list, ctx) {
		var box = el('details', 'zprep-w-atc-cleared');
		box.open = open;
		box.addEventListener('toggle', function () { open = box.open; });
		box.appendChild(el('summary', '', list.length === 1 ? '1 paid job left this list' : list.length + ' paid jobs left this list'));
		box.appendChild(el('p', 'zprep-w-hint', 'They are paid in full, and their cut sheets were printed or their install day is over.'));
		list.forEach(function (c) {
			var row = el('div', 'zprep-w-atc-gone'), msg = el('span', 'zprep-w-hint');
			row.appendChild(el('span', '', [c.customer, c.number ? (c.invoice ? 'Invoice #' : 'Est #') + c.number : ''].filter(Boolean).join(' · ')));
			row.appendChild(press('Keep in the list', function (b) {
				b.disabled = true;
				ctx.post('zprep_keep_in_queue', { key: c.key }).then(function (res) {
					if (res && res.success) { ctx.reload(); return; }
					b.disabled = false;
					msg.textContent = (res && res.data && res.data.message) || 'That did not work. Try again.';
				}).catch(function () { b.disabled = false; msg.textContent = 'Network error. Try again.'; });
			}));
			row.appendChild(msg);
			box.appendChild(row);
		});
		return box;
	}

	function draw(host, d, ctx) {
		if (!host) { return; }
		host.textContent = '';
		if (Number(d.total) > Number(d.shown)) {
			var line = el('div', 'zprep-w-atc-count-line');
			line.appendChild(el('span', '', d.shown + ' of ' + d.total + ' jobs are listed, the soonest first.'));
			if (ctx.all) { line.appendChild(press('List all ' + d.total, function (b) { b.disabled = true; ctx.all(); })); }
			host.appendChild(line);
		}
		if (d.more) { host.appendChild(el('p', 'zprep-w-hint', 'The CRM has more jobs in this stage than Prep reads at once. Look up one that is missing.')); }
		if (d.cleared && d.cleared.length) { host.appendChild(cleared(d.cleared, ctx)); }
		var when = age(d.billing_age_s);
		if (when) { host.appendChild(el('p', 'zprep-w-hint zprep-w-atc-age', when)); }
	}

	root.ZPREPList = { draw: draw, age: age, area: area };
})(window);
