/**
 * Zorderz Prep - what a person is told about the reading of a job's notes, above its rows.
 *
 * FOR THE OFFICE: one line, "For the office", that says whether anything waits to be read, and Details behind a press:
 * the lines of the note the Ai was not shown, word for word, and what else was noted about these rows. The server sends
 * those lines to the office only (the key "check"), so nothing here decides who the office is.
 * FOR ANYONE ELSE: one sentence, when there is something the office should look at ("ask_office"), and the rows.
 * With Debug on: who read the notes, and for the office why each quoted line was held.
 *
 * Whatever the server says is drawn as text, never as markup.
 *
 * window.ZPREPReader = {
 *   draw( host, ai, { debug } )   above the rows in host (.zprep-w-m-grid), or above what is said when there are none
 *   said( ai )                    the same news as one sentence, for a form ('' when there is none)
 *   json( response )              -> Promise of a reply's JSON, or an ordinary failure when it is not JSON
 * }
 * The words are the site's (zprepWidgetData.reader).
 *
 * @package Zorderz\Prep
 */
(function (root) {
	'use strict';

	var open = false; // is Details open? Kept while the page is, and nowhere else.
	var SIGN = '⚠ ';

	function words() { return (root.zprepWidgetData && root.zprepWidgetData.reader) || {}; }
	function say(key, n) { return String(words()[key] || '').replace('%d', String(n)); }

	function el(tag, cls, text) {
		var e = root.document.createElement(tag);
		e.className = cls;
		if (text != null) { e.textContent = text; }
		return e;
	}

	/** One line and Details, with the notes inside. */
	function box(notes, toRead) {
		var b = el('div', 'zprep-r-office'), head = el('div', 'zprep-r-head'), body = el('div', 'zprep-r-body'), more = el('button', 'zprep-r-more');
		var label = function () { return open ? say('hide') : say('details', notes.length); };
		head.appendChild(el('span', 'zprep-r-title', say('office')));
		head.appendChild(toRead ? el('span', 'zprep-r-line zprep-r-toread', SIGN + say('to_read', 1)) : el('span', 'zprep-r-line', say('nothing')));
		more.type = 'button';
		more.setAttribute('aria-controls', 'zprep-r-body');
		more.setAttribute('aria-expanded', open ? 'true' : 'false');
		more.textContent = label();
		more.addEventListener('click', function () {
			open = !open;
			body.hidden = !open;
			more.setAttribute('aria-expanded', open ? 'true' : 'false');
			more.textContent = label();
		});
		head.appendChild(more);
		body.id = 'zprep-r-body';
		body.hidden = !open;
		notes.forEach(function (n) { n.forEach(function (p) { body.appendChild(p); }); });
		b.appendChild(head);
		b.appendChild(body);
		return b;
	}

	function draw(host, ai, opts) {
		var grid = host ? (host.querySelector('.zprep-w-m-grid') || host.children[0]) : null;
		if (!grid || !ai) { return; }
		var debug = !!(opts && opts.debug);
		if (typeof ai.check === 'string') {
			// what the review already says above its rows goes into the same box
			var notes = Array.prototype.slice.call(host.querySelectorAll('.zprep-w-adj-hint')).map(function (p) { return [p]; });
			if (ai.check) {
				var mine = [el('p', 'zprep-r-check', SIGN + ai.check)];
				if (debug && Array.isArray(ai.held) && ai.held.length) {
					mine.push(el('p', 'zprep-w-hint zprep-r-why', say('why') + ' ' + ai.held.map(function (h, i) { return (i + 1) + '. ' + h; }).join(' ◆ ')));
				}
				notes.push(mine);
			}
			if (notes.length) { host.insertBefore(box(notes, !!ai.check), grid); }
		} else if (ai.ask_office) {
			host.insertBefore(el('p', 'zprep-r-ask', SIGN + ai.ask_office), grid);
		}
		if (debug && ai.label) { host.insertBefore(el('p', 'zprep-w-hint zprep-r-by', ai.label), grid); }
	}

	function said(ai) {
		var s = ai && (ai.check || ai.ask_office);
		return s ? SIGN + s : '';
	}

	/** A host that gives up on a request answers with a page of its own: that is a failure with a plain reason, not a broken script. */
	function json(r) {
		return r.text().then(function (t) {
			try { return JSON.parse(t); } catch (e) {
				var late = t === '' || [502, 503, 504, 524].indexOf(r.status) !== -1;
				return { success: false, data: { http_status: r.status, message: say(late ? 'late' : 'odd', r.status) } };
			}
		});
	}

	root.ZPREPReader = { draw: draw, said: said, json: json };
})(window);
