/**
 * Zorderz Prep - the shop's own orders on the page: one read off a photo, one that waits, and taking a job off every list.
 *
 * READING A PHOTO FILLS THE FORM IN; it saves nothing. Each row says what it was read as, under the photo. A row the
 * reader could not finish, or that does not agree with what it read, carries its question in a whole sentence, and the
 * order cannot be saved until the question is answered and the person ticks that they compared the rows with the photo.
 * The server asks for both again.
 *
 * AN ORDER THE SHOP SENDS WAITS for the person shop orders go to. They cut it or give it to someone (accept()); until
 * then the one who sent it can take it back (strip()).
 *
 * REMOVE is one thing wherever it stands (remover()): two presses, in place, and the second button is dead for a moment, so
 * a double tap removes nothing. No browser dialog is used. Everything typed by a person is written as text, never as markup.
 *
 * Who may do what is the server's to say: it sends the rights with the page and checks them again at each request.
 *
 * window.ZPREPShop = {
 *   form( o )                     the photo part of an order form (see there)
 *   openQuestion( row )           a row's question while it is unanswered, else ''
 *   remover( o ), removeJob( card, ctx, done )
 *   accept( host, card, ctx ), strip( card, ctx )
 *   askedTag( card, takes ), cardSays( button, text )
 *   stockWords( sheet, roll, auto ), asTyped( sheet, w, l )
 * }
 * ctx = { post( action, data ) -> Promise, fmt( inches ) -> text, ... }
 *
 * @package Zorderz\Prep
 */
(function (root) {
	'use strict';

	var doc = root.document;
	var WAIT_MS = 700;

	function el(tag, cls, text) {
		var e = doc.createElement(tag);
		if (cls) { e.className = cls; }
		if (text != null) { e.textContent = text; }
		return e;
	}
	function press(cls, text, run) {
		var b = el('button', 'zprep-w-btn ' + cls, text);
		b.type = 'button';
		b.addEventListener('click', run);
		return b;
	}
	function line() {
		var p = el('div', 'zprep-io-msg');
		p.setAttribute('role', 'status');
		return p;
	}
	/* A box to tick, with its words after it. */
	function tickBox(cls, text, boxCls) {
		var l = el('label', cls), box = el('input', boxCls);
		box.type = 'checkbox';
		l.appendChild(box);
		l.appendChild(el('span', '', text));
		return { label: l, box: box };
	}
	function say(p, text, kind) {
		if (!p) { return; }
		p.className = 'zprep-io-msg' + (kind ? ' ' + kind : '');
		p.textContent = text || '';
	}
	function plural(n, one, many) { return n + ' ' + (n === 1 ? one : many); }
	function why(res, otherwise) { return (res && res.data && res.data.message) || otherwise; }

	/* ── a row that came from a photo ─────────────────────────────────── */

	function value(row, cls) { var e = row.querySelector(cls); return e ? Number(e.value) : 0; }

	/* size: both sizes typed; qty: a whole count typed; check: ticked. */
	function answered(row) {
		switch (row.getAttribute('data-needs') || '') {
			case 'size': return value(row, '.zprep-io-v-w') > 0 && value(row, '.zprep-io-v-h') > 0;
			case 'qty': return value(row, '.zprep-io-v-qty') >= 1;
			case 'check': var c = row.querySelector('.zprep-io-v-ok'); return !!c && !!c.checked;
		}
		return true;
	}
	function openQuestion(row) {
		if (answered(row)) { return ''; }
		var q = row.querySelector('.zprep-io-v-qtext');
		return (q && q.textContent) || 'A row still has a question.';
	}

	/* What an order is cut from, in words. sheet: { w, l } or null; roll: its width, or 0 for one that is picked (auto says how). */
	function stockWords(sheet, roll, auto) {
		if (sheet) { return (sheet.w || '?') + '" × ' + (sheet.l || '?') + '" sheets'; }
		return Number(roll) ? 'the ' + Number(roll) + '" roll' : 'a roll (' + (auto || 'picked for you') + ')';
	}
	/* A saved order's sheet, said the way round it was typed: the server keeps the shorter side first, and a right save must
	   not read as a wrong one. */
	function asTyped(sheet, w, l) {
		if (!sheet) { return null; }
		var a = Number(sheet.w), b = Number(sheet.l);
		w = Number(w); l = Number(l);
		return w > l && l > 0 && Math.floor(l) === a && Math.abs(w - b) < 0.5 ? { w: b, l: a } : { w: a, l: b };
	}

	/* A row nobody has typed a size or a note in. */
	function isBlank(row) {
		return ['.zprep-io-v-w', '.zprep-io-v-h', '.zprep-io-v-notes'].every(function (cls) {
			var e = row.querySelector(cls);
			return !e || String(e.value).trim() === '';
		});
	}

	/* Put one row of a reading into a blank row of the form. */
	function fillRow(row, r) {
		row.setAttribute('data-photo', '1');
		var set = function (cls, v) { var e = row.querySelector(cls); if (e) { e.value = (v == null) ? '' : String(v); } };
		set('.zprep-io-v-kind', r.kind || 'custom');
		set('.zprep-io-v-qty', r.qty);
		set('.zprep-io-v-w', r.width);
		set('.zprep-io-v-h', r.height);
		set('.zprep-io-v-notes', r.notes);
		var cut = row.querySelector('.zprep-io-v-cut');
		if (cut) { cut.checked = !!r.cut_before; }
		if (r.read_as) { row.appendChild(el('div', 'zprep-io-v-read', 'Read from the photo as: ' + r.read_as)); }
		if (r.question) {
			var q = el('div', 'zprep-io-v-q');
			q.setAttribute('role', 'note');
			q.appendChild(el('span', 'zprep-io-v-qtext', r.question));
			if (r.needs === 'check') { q.appendChild(tickBox('zprep-io-v-checked', 'Checked', 'zprep-io-v-ok').label); }
			row.appendChild(q);
			row.setAttribute('data-needs', r.needs || '');
		}
	}

	/**
	 * The photo part of an order form.
	 *
	 * o.photo     where the button goes, and what is said about the reading (the photos themselves stand above the rows)
	 * o.sure      where the person's tick goes, beside the button that saves
	 * o.rows      the element that holds the rows; o.addRow() adds a blank one and returns it
	 * o.name, o.purpose   the fields a reading may fill when they are empty; o.purposes: [ { key, label, customer } ]
	 * o.stockChosen()     did the person pick the stock themselves? Then a reading leaves it alone.
	 * o.toRoll()          set the stock to a roll, picked for them; o.stockWords(): the stock as the form holds it, in words.
	 *                     A form without a stock of its own (job-sizes.js) hands neither these nor stockChosen.
	 * o.post; o.action and o.data: which request reads the photo, and what goes with it (an internal order's when left out)
	 * o.button, o.hint, o.instead   its words, where they are not an order's
	 * Returns { problem() -> why it cannot be saved yet, or ''; args() -> what the saving request carries; clear() }.
	 */
	function form(o) {
		var used = false, tick = null, turn = 0;
		var note = line(), shelf = el('div', 'zprep-ph-shelf');
		var rows = function () { return Array.prototype.slice.call(o.rows.querySelectorAll('.zprep-io-row')); };
		var paint = function () {
			rows().forEach(function (r) {
				if (r.getAttribute('data-needs')) { r.classList[openQuestion(r) ? 'remove' : 'add']('is-answered'); }
			});
		};
		var clear = function () {
			used = false;
			tick = null;
			turn++;
			o.sure.textContent = '';
			root.ZPREPPhoto.shelf(shelf, []);
			say(note, '');
		};
		var askTick = function () {
			var t = tickBox('zprep-ph-sure', 'I compared each row with the photo', 'zprep-ph-tick');
			tick = t.box;
			o.sure.textContent = '';
			o.sure.appendChild(t.label);
		};
		var fill = function (d) {
			var got = d.rows || [], pieces = 0, cut = 0, said = [], more = [];
			rows().forEach(function (r) { // what a person typed stays; blank rows, and what an earlier photo gave, go
				if (r.getAttribute('data-photo') || isBlank(r)) { o.rows.removeChild(r); }
			});
			got.forEach(function (r) {
				var q = Number(r.qty) || 0;
				pieces += q;
				if (r.cut_before) { cut += q; }
				fillRow(o.addRow(), r);
			});
			used = true;
			askTick();
			if (o.name && !String(o.name.value).trim() && d.label_seen) { o.name.value = d.label_seen; }
			var theirs = d.names_a_customer ? (o.purposes || []).filter(function (p) { return p.customer; })[0] : null;
			var set = theirs && o.purpose && !o.purpose.value;
			if (set) { o.purpose.value = theirs.key; }
			var kept = !o.stockChosen || o.stockChosen();
			if (!kept) { o.toRoll(); }
			var asks = rows().filter(function (r) { return openQuestion(r) !== ''; }).length;
			said.push('Read ' + plural(got.length, 'row', 'rows') + ' (' + plural(pieces, 'piece', 'pieces') + (cut ? ', ' + cut + ' already cut' : '') + ').');
			said.push((asks ? 'Answer the ' + (asks === 1 ? 'question' : asks + ' questions') + ' marked below, then compare' : 'Compare') + ' each row with the photo.');
			if (set) { more.push('Set to "' + theirs.label + '": change it if that is wrong.'); }
			if (o.stockWords) { more.push(kept ? 'Cut from ' + o.stockWords() + ', as you set it.' : 'Cut from ' + o.stockWords() + ': change it if that is wrong.'); }
			if (d.info && d.info.length) { more.push('Also on the page: ' + d.info.join(' · ') + '.'); }
			if (d.reader && d.reader.said) { more.push(d.reader.said); }
			say(note, said.join(' ') + '\n' + more.join(' '), asks ? 'err' : 'ok'); // first what to do, then what was set for them
			paint();
		};
		var take = function (files) {
			var mine = ++turn;
			root.ZPREPPhoto.read({
				files: files, most: 3, post: o.post, action: o.action || 'zprep_internal_photo_read', data: o.data, instead: o.instead || 'Or type the order in.',
				// a second photo was picked meanwhile, or the form was cleared or closed: that reply is nobody's
				alive: function () { return mine === turn && o.rows.isConnected !== false; },
				show: function (urls) { root.ZPREPPhoto.shelf(shelf, urls); },
				say: function (t, k) { say(note, t, k); },
				done: fill
			});
		};
		o.photo.appendChild(root.ZPREPPhoto.button(o.button || '📷 Read a handwritten order', take));
		o.photo.appendChild(el('div', 'zprep-w-hint', o.hint || 'Fills in the rows from a photo of the page. The photo is not kept.'));
		o.photo.appendChild(note);
		o.rows.parentNode.insertBefore(shelf, o.rows); // beside the rows, so it stays in sight while they are compared
		shelf.hidden = true;
		['input', 'change'].forEach(function (t) { o.rows.addEventListener(t, paint); });
		return {
			problem: function () {
				if (!used) { return ''; }
				var open = rows().map(openQuestion).filter(function (q) { return q !== ''; });
				paint();
				if (open.length) { return (open.length === 1 ? 'One row still has a question: ' : open.length + ' rows still have a question. The first: ') + open[0]; }
				return tick && tick.checked ? '' : 'Compare each row with the photo, then tick that you have.';
			},
			args: function () { return used ? { source: 'photo', photo_checked: tick && tick.checked ? '1' : '' } : {}; },
			clear: clear
		};
	}

	/* ── removing ─────────────────────────────────────────────────────── */

	/* o = { text, ask, yes, no, run( fail ) }: a button, then the question and its two answers in the same place. */
	function remover(o) {
		var box = el('div', 'zprep-io-remove'), ask = el('div', 'zprep-io-voidask'), said = line();
		var first = press('zprep-w-btn-secondary zprep-io-void', o.text, function () {
			ask.hidden = false;
			first.disabled = true;
			yes.disabled = true;
			say(said, '');
			if (ask.scrollIntoView) { ask.scrollIntoView({ block: 'nearest' }); } // on a phone it opens below the fold
			root.setTimeout(function () { yes.disabled = false; }, WAIT_MS);
		});
		var yes = press('zprep-w-btn-primary zprep-io-void-yes', o.yes, function () {
			if (yes.disabled) { return; }
			yes.disabled = no.disabled = true;
			o.run(function (text) {
				yes.disabled = no.disabled = false;
				say(said, text, 'err');
			});
		});
		var no = press('zprep-w-btn-secondary zprep-io-void-no', o.no, function () { ask.hidden = true; first.disabled = false; });
		ask.hidden = true;
		ask.appendChild(el('span', '', o.ask));
		ask.appendChild(yes);
		ask.appendChild(no);
		[first, ask, said].forEach(function (e) { box.appendChild(e); });
		return box;
	}

	/* Send what a remover's second press asks for; done() when the server did it. */
	function sends(ctx, action, data, otherwise, done) {
		return function (fail) {
			ctx.post(action, data).then(function (res) {
				if (!res || !res.success) { fail(why(res, otherwise)); return; }
				done();
			}).catch(function () { fail('Network error. ' + otherwise); });
		};
	}

	/* Remove a remake or an internal order: it leaves every list, and its assignment goes with it. The record is kept. */
	function removeJob(card, ctx, done) {
		var internal = card.kind === 'internal';
		return remover({
			text: internal ? 'Remove this order' : 'Remove this remake',
			ask: internal ? 'Remove ' + (card.ref_code || 'this order') + '? It leaves every list and the year-end page. Its number is not used again.' : 'Remove this remake? It leaves every list.',
			yes: 'Remove it', no: 'Keep it',
			run: sends(ctx, 'zprep_remake_set_status', { remake_id: card.remake_id, status: 'void' }, 'It was not removed.', done)
		});
	}

	/* ── an order that waits ──────────────────────────────────────────── */

	function askedTag(card, takes) {
		return takes ? 'From the shop' + (card.sent_by_name ? ' (' + card.sent_by_name + ')' : '') + ': cut it or assign it'
			: 'Sent to ' + (card.sent_to_name || 'the office') + ', waiting';
	}

	/* A line on a card that does not open. */
	function cardSays(btn, text) {
		var p = btn.querySelector('.zprep-io-cardmsg');
		if (!p) {
			p = el('span', 'zprep-io-cardmsg');
			p.setAttribute('role', 'status');
			(btn.querySelector('.zprep-w-atc-card-body') || btn).appendChild(p);
		}
		p.textContent = text;
	}

	/* Beside the card of an order this person sent and nobody has taken: whom it waits for, and taking it back. */
	function strip(card, ctx) {
		var to = card.sent_to_name || 'the office', box = el('div', 'zprep-io-strip');
		box.appendChild(el('span', 'zprep-w-hint', 'Waiting for ' + to + '.'));
		box.appendChild(remover({
			text: 'Take it back', ask: 'Take back ' + (card.ref_code || 'this order') + '? It leaves every list.', yes: 'Take it back', no: 'Leave it',
			run: sends(ctx, 'zprep_internal_take_back', { remake_id: card.remake_id }, 'It was not taken back.', ctx.gone)
		}));
		return box;
	}

	/**
	 * The panel in which a waiting order is taken: cut it oneself, or give it to somebody with Prep.
	 * ctx also: users( cb ), kindLabel( kind ), mayRemove, taken( card ), gone().
	 */
	function accept(host, card, ctx) {
		var cutBefore = Number(card.pieces_cut_before) || 0, rows = card.measurements || [];
		host.textContent = '';
		host.className = 'zprep-w-form zprep-io-mgr';
		var h = el('h3', '', card.title || 'Order from the shop');
		if (card.ref_code) { h.appendChild(el('span', 'zprep-io-ref', ' ' + card.ref_code)); }
		host.appendChild(h);
		host.appendChild(el('p', 'zprep-w-hint', ['Sent by ' + (card.sent_by_name || 'the shop'), card.purpose_label, card.for_whom ? 'for ' + card.for_whom : ''].filter(Boolean).join(' · ')));
		host.appendChild(el('h4', '', 'Still to cut'));
		if (rows.length) {
			var ul = el('ul', 'zprep-io-tocut');
			rows.forEach(function (m) {
				var size = ctx.fmt(m.width_in) + '" × ' + ctx.fmt(m.height_in) + '"';
				if (m.as_cut && m.cut_w_in != null) { size = ctx.fmt(m.cut_w_in) + '" × ' + ctx.fmt(m.cut_h_in) + '" (as cut; written ' + size + ')'; }
				ul.appendChild(el('li', '', m.qty + ' × ' + size + ' ' + ctx.kindLabel(m.kind) + (m.notes ? ': ' + m.notes : '')));
			});
			host.appendChild(ul);
		} else {
			host.appendChild(el('p', 'zprep-w-hint', 'Nothing: every piece was cut before the order was sent.'));
		}
		if (cutBefore) {
			host.appendChild(el('p', 'zprep-w-hint', plural(cutBefore, 'piece was', 'pieces were') + ' cut before it was sent, and ' + (cutBefore === 1 ? 'is' : 'are') + ' counted.'));
		}
		host.appendChild(el('h4', '', 'Who cuts it'));
		var said = line(), who = el('select', 'zprep-w-input zprep-io-who'), row = el('div', 'zprep-io-item-actions');
		who.setAttribute('aria-label', 'Give it to');
		var option = function (v, t) { var x = el('option', '', t); x.value = v; who.appendChild(x); };
		option('0', 'Loading people…');
		ctx.users(function (users) {
			who.textContent = '';
			option('0', 'Pick a person…');
			(users || []).forEach(function (u) { option(String(u.id), u.name + (u.role_label ? ' (' + u.role_label + ')' : '')); });
		});
		var take = function (uid) {
			mine.disabled = give.disabled = true;
			say(said, 'Saving…');
			ctx.post('zprep_internal_accept', { remake_id: card.remake_id, assignee_id: uid }).then(function (res) {
				if (!res || !res.success) {
					mine.disabled = give.disabled = false;
					say(said, why(res, 'It was not taken.'), 'err');
					return;
				}
				var c = (res.data && res.data.remake) || {};
				ctx.taken(c); // it is taken: neither button is offered again
				say(said, res.data.note || ('Done. ' + (c.assignee_name ? 'It is in ' + c.assignee_name + '’s list to cut.' : 'It is open to cut.')), res.data.note ? 'err' : 'ok');
			}).catch(function () { mine.disabled = give.disabled = false; say(said, 'Network error. Nothing changed.', 'err'); });
		};
		var mine = press('zprep-w-btn-primary zprep-io-take-me', 'I’ll cut it', function () { take(0); });
		var give = press('zprep-w-btn-secondary zprep-io-take-give', 'Give it to them', function () {
			var uid = parseInt(who.value, 10) || 0;
			if (uid <= 0) { say(said, 'Pick a person first, or press "I’ll cut it".', 'err'); return; }
			take(uid);
		});
		host.appendChild(mine);
		row.appendChild(who);
		row.appendChild(give);
		host.appendChild(row);
		host.appendChild(said);
		if (ctx.mayRemove) { host.appendChild(removeJob(card, ctx, ctx.gone)); }
	}

	root.ZPREPShop = {
		form: form, openQuestion: openQuestion, remover: remover, removeJob: removeJob, accept: accept, strip: strip,
		askedTag: askedTag, cardSays: cardSays, stockWords: stockWords, asTyped: asTyped, WAIT_MS: WAIT_MS
	};
})(window);
