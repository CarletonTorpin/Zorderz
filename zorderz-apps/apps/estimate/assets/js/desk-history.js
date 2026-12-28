/*
 * Zorderz Estimates - the Document desk's Admin panel: its part about the sealed history of the billing system
 * (ZEST_History_Copy::panel()). Loaded after desk.js, whose Desk and small tools it uses.
 *
 *   the switch         Off | On | Paused. On asks for the check code of the administrator's own copy of the sealing key,
 *                      unless it was checked for this very key and site
 *   how it stands      one sentence, what holds it up, what is here and what is in the store
 *   what it may do     whether estimates made in the billing system itself may be opened and sent again
 *   one number         looked up in the sealed copy, to read: no email, no payment, no change
 *
 * Every sentence comes with the server's answer; this file holds none. The panel is drawn again whenever an answer comes, and a
 * person may be typing here right then: the look-up stays as it is, with what it found, an open code box keeps what is in
 * it, and the cursor goes back to where it was.
 */
(function () {
	'use strict';
	var D = window.ZESTDesk, U = D && D.ui, Desk = D && D.Desk;
	if (!U || !Desk || Desk.prototype.historyPart) { return; }
	var el = U.el, add = U.add, clear = U.clear, btn = U.btn, btnRow = U.btnRow, text = U.text, status = U.status;
	var SET = 'zest_desk_admin_set';

	/** What is typed here and where the cursor is, before the panel is drawn again; null when this part is not on the page. */
	Desk.prototype.historyTyped = function (body) {
		var was = body.querySelector('.zest-dk-hist');
		if (!was) { return null; }
		var look = was.querySelector('.zest-dk-hist-look'), code = was.querySelector('.zest-dk-hist-code input'), at = document.activeElement;
		at = at && was.contains(at) && at.tagName === 'INPUT' ? at : null;
		return { look: look, code: code ? code.value : null, at: at === code ? null : at, inCode: !!at && at === code, sel: at ? [at.selectionStart, at.selectionEnd] : null };
	};

	/** h: the server's `history`; typed: historyTyped(). */
	Desk.prototype.historyPart = function (body, h, typed) {
		var self = this, W = h.words && typeof h.words === 'object' ? h.words : {}, mode = h.mode === 'on' || h.mode === 'paused' ? h.mode : 'off';
		var box = U.section(text(h.title), 'zest-dk-hist'), line = function (words, cls) { if (text(words)) { box.appendChild(el('p', cls, text(words))); } };
		line(h.about, 'zest-dk-meta');
		line(h.say, 'zest-dk-switch-state is-' + (mode === 'on' && h.good === true ? 'on' : 'off'));
		(Array.isArray(h.notes) ? h.notes : []).forEach(function (n) { line(n, 'zest-dk-hist-note'); });
		self.historySwitch(box, h, W, mode, typed);
		if (h.table && typeof h.table === 'object') { box.appendChild(table(h.table, text(h.title))); }
		(Array.isArray(h.small) ? h.small : []).forEach(function (n) { line(n, 'zest-dk-meta'); });
		if (mode !== 'off') { box.appendChild(self.historyResend(h, W)); }
		if (h.ever) { box.appendChild((typed && typed.look) || self.historyLook(W)); }
		body.appendChild(box);
		if (typed && typed.sel) {   // back to where they were typing
			var i = typed.inCode ? box.querySelector('.zest-dk-hist-code input') : typed.at;
			if (i && box.contains(i)) { i.focus({ preventScroll: true }); i.setSelectionRange(typed.sel[0], typed.sel[1]); }
		}
	};

	/** What is on this site, and what is in the store. t: { heads: [2], rows: [ [label, here, there] ] }, every number in words. */
	function table(t, name) {
		var top = add(el('tr'), el('td')), rows = el('tbody');
		(Array.isArray(t.heads) ? t.heads : []).forEach(function (w) { var th = el('th', '', text(w)); th.setAttribute('scope', 'col'); top.appendChild(th); });
		(Array.isArray(t.rows) ? t.rows : []).forEach(function (r) {
			var th = el('th', '', text(r[0]));
			th.setAttribute('scope', 'row');
			rows.appendChild(add(el('tr'), th, el('td', '', text(r[1])), el('td', '', text(r[2]))));
		});
		var out = add(el('table', 'zest-dk-hist-table'), add(el('thead'), top), rows);
		out.setAttribute('aria-label', name);
		return out;
	}

	/** The switch, and "Check everything again" while it is on. */
	Desk.prototype.historySwitch = function (box, h, W, mode, typed) {
		var self = this, host = el('div'), st = U.statusLine();
		var redraw = function (r) { var b = self.root.querySelector('.zest-dk-admin'); if (b) { self.drawAdmin(b, r); } };
		var on = function (code) { var a = { history: 'on' }; if (code != null) { a.history_code = code; } return a; };
		/** The code of their own copy of the key: On works only with the one this site's key has. */
		var askCode = function (was) {
			var f = el('div', 'zest-dk-hist-code'), fst = U.statusLine(), inp = U.input('text', was, { maxlength: '40', autocomplete: 'off', autocapitalize: 'characters', spellcheck: 'false' });
			var go = btn(text(W.go), 'primary', function () {
				status(fst, '');
				self.adminPress(go, fst, SET, on(inp.value), { words: function () { return text(h.ever ? W.on_again : W.on); } });
			}, 'zest-dk-hist-go');
			inp.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); go.click(); } });
			add(clear(host), add(f, el('p', '', text(W.ask)), U.field(text(W.code), inp), btnRow(go), fst));
			if (was == null) { U.focus(inp); }
		};
		var seg = U.segment('zest-dk-sched-seg zest-dk-hist-seg', text(h.title), Array.isArray(W.modes) ? W.modes : [], mode, false, function (m, b) {
			if (m === mode || b.__zestBusy || b.__zestLocked) { return; }
			status(st, '');
			clear(host);
			if (m === 'off') {
				U.ask(host, text(W.off_ask), text(W.off_yes), 'danger', function () { return self.post(SET, { history: 'off' }).then(redraw); });
			} else if (m === 'on' && h.need_code !== false) {
				askCode(null);
			} else {
				self.adminPress(b, st, SET, m === 'on' ? on(null) : { history: m }, { refused: function (e) {
					if (e.code !== 'history_need_code') { return false; }
					askCode(null);   // the key or the site changed since this was drawn
					return true;
				} });
			}
		});
		if (mode === 'off') { Array.prototype.forEach.call(seg.children, function (b) { if (b.getAttribute('data-value') === 'paused') { U.lock(b); } }); }   // nothing to pause yet
		add(box, seg, host, st);
		if (mode === 'on') {
			var again = btn(text(W.again), 'secondary', function () {
				U.ask(host, text(W.again_ask), text(W.again), 'primary', function () { return self.post(SET, { history: 'again' }).then(redraw); });
			}, 'zest-dk-hist-again');
			box.appendChild(btnRow(again));
		}
		if (typed && typed.code != null && mode !== 'on' && h.need_code !== false) { askCode(typed.code); }
	};

	/** May estimates made in the billing system itself be opened and sent again? */
	Desk.prototype.historyResend = function (h, W) {
		var self = this, may = h.resend === true, st = U.statusLine();
		var b = btn(text(may ? W.forbid : W.allow), 'secondary', function () { self.adminPress(b, st, SET, { history_resend: may ? 'off' : 'on' }); }, 'zest-dk-hist-resend');
		return add(el('div', 'zest-dk-owing'), el('p', 'zest-dk-switch-name', text(W.resend)), el('p', 'zest-dk-switch-state is-' + (may ? 'on' : 'off'), text(may ? W.resend_on : W.resend_off)),
			el('p', 'zest-dk-meta', text(W.resend_about)), btnRow(b), st);
	};

	/** One number of the billing system in the sealed copy. */
	Desk.prototype.historyLook = function (W) {
		var self = this, kind = 'estimate', box = el('div', 'zest-dk-owing zest-dk-hist-look'), out = el('div', 'zest-dk-hist-found'), st = U.statusLine();
		var inp = U.input('text', '', { maxlength: '40', autocomplete: 'off', spellcheck: 'false' });
		var seg = U.segment('zest-dk-sched-seg', text(W.look), Array.isArray(W.kinds) ? W.kinds : [], kind, false, function (k) { kind = k; seg.__zestMark(k); });
		/** was: the kind and number that were looked up (the boxes may say something else by now). */
		var show = function (r, was) {
			clear(out);
			if (Array.isArray(r.pick)) {
				out.appendChild(el('p', '', text(r.say)));
				U.listOf(r.pick).forEach(function (p) {
					var b = btn([text(p.number), text(p.name), U.shortDate(p.issued), U.showMoney(p.total)].filter(Boolean).join(' · '), 'secondary', function () { find(b, text(p.fb_id), was); }, 'zest-dk-hist-pick');
					out.appendChild(b);
				});
				return;
			}
			var f = r.found && typeof r.found === 'object' ? r.found : {}, label = U.titled(f.kind, text(f.number));
			out.appendChild(el('p', 'zest-dk-meta', text(f.say)));
			if (f.summary || !r.paper) {
				add(out, el('p', '', text(W.summary)), el('p', 'zest-dk-meta', [label, text(f.customer), U.shortDate(f.issued), [U.showMoney(f.total), text(f.currency)].filter(Boolean).join(' ')].filter(Boolean).join(' · ')));
				return;
			}
			out.appendChild(self.paper(r, label));
		};
		var find = function (b, id, was) {
			var args = was || { kind: kind, number: text(inp.value).trim() };
			if (!args.number) { U.focus(inp); return; }
			status(st, '');
			U.press(b, function () {
				return self.post('zest_desk_history_get', id ? { kind: args.kind, number: args.number, fb_id: id } : args).then(function (r) { show(r, args); }, function (e) { clear(out); status(st, e.message, 'error'); });
			});
		};
		var go = btn(text(W.look_go), 'secondary', function () { find(go, '', null); }, 'zest-dk-hist-find');
		inp.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); go.click(); } });
		return add(box, U.field(text(W.look), inp), seg, btnRow(go), st, out);
	};
}());
