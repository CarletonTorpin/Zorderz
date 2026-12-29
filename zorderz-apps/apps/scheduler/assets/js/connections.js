/**
 * Zorderz Scheduler — Connected Calendars card.
 *
 * Separate small bundle so the core calendar JS is untouched. Loads only when
 * the feature flag + provider config are live and the user can write (the
 * kiosk never gets this file). Talks to zorderz/v1/scheduler/connections* — all
 * owner-scoped server-side; nothing here is trusted for permissions.
 *
 * Under the accounts: which calendar takes copies of this person's appointments,
 * and how much a copy says (POST /connections/writeback). A block of its own, not
 * a third state of the busy ticks: reading somebody's calendar and writing into it
 * are two decisions.
 *
 * Rendering rule: every provider-supplied string (account label, calendar
 * name) goes through textContent — never innerHTML.
 */
(function () {
	'use strict';

	var D = window.zschData || {};
	var CC = D.conncal || {};
	if (!CC.enabled || !D.restUrl) { return; }

	function boot() {
		var root = document.getElementById('zsch-widget');
		var btn = document.getElementById('zsch-conncal-btn');
		var modal = document.getElementById('zsch-conncal-modal');
		if (!root || !btn || !modal) { return false; }
		if (btn.getAttribute('data-zsch-cc-wired') === '1') { return true; }
		btn.setAttribute('data-zsch-cc-wired', '1');
		wire(btn, modal);
		handleReturnFlag(modal);
		handleConnectDeepLink(modal);
		return true;
	}

	// The widget HTML can arrive after this script (theme renderWidgets race,
	// same as widget.js) — retry briefly.
	if (!boot()) {
		var polls = 0;
		var iv = setInterval(function () {
			if (boot() || ++polls > 40) { clearInterval(iv); }
		}, 250);
		document.addEventListener('zdz_widgets_rendered', boot);
	}

	// ── tiny helpers (self-contained; widget.js internals aren't exported) ──
	function el(tag, cls, txt) {
		var e = document.createElement(tag);
		if (cls) { e.className = cls; }
		if (txt != null) { e.textContent = txt; }
		return e;
	}

	function api(path, opts) {
		opts = opts || {};
		return fetch(D.restUrl + path, {
			method: opts.method || 'GET',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': D.nonce },
			body: opts.body ? JSON.stringify(opts.body) : undefined
		})
		.then(function (r) { return r.json().catch(function () { return {}; }); })
		.catch(function () { return {}; });
	}

	function toast(msg, isErr) {
		var t = document.getElementById('zsch-toast');
		if (!t) { return; }
		if (t.parentNode !== document.body) { document.body.appendChild(t); }
		t.textContent = msg;
		t.classList.toggle('is-err', !!isErr);
		t.hidden = false;
		clearTimeout(t._t);
		t._t = setTimeout(function () { t.hidden = true; }, 3800);
	}

	// CROSS-COMPONENT CONTRACT — deep-link from the theme's Settings → App
	// Authorizations "Connect a Calendar" card. The theme deep-links with EXACTLY
	// ?zdz_connect_calendar=open (see the theme's app.js); we strip the param and
	// open the connect modal so that button routes straight into the existing
	// OAuth flow. The query var is theme-owned and must match verbatim.
	function handleConnectDeepLink(modal) {
		if (!/[?&]zdz_connect_calendar=open/.test(window.location.search)) { return; }
		try {
			var url = new URL(window.location.href);
			url.searchParams.delete('zdz_connect_calendar');
			window.history.replaceState({}, '', url.toString());
		} catch (e) { /* old browser: harmless leftover param */ }
		openModal(modal);
	}

	// ── OAuth return flag (?zsch_connected=…) → toast + open card ──
	function handleReturnFlag(modal) {
		var m = /[?&]zsch_connected=([a-z]+)/.exec(window.location.search);
		if (!m) { return; }
		try {
			var url = new URL(window.location.href);
			url.searchParams.delete('zsch_connected');
			window.history.replaceState({}, '', url.toString());
		} catch (e) { /* old browser: harmless leftover param */ }
		var flag = m[1];
		if (flag === 'ok') {
			toast('Calendar connected ✓, pulling your busy times…');
			openModal(modal);
			// Kick an immediate sync so busy times show within seconds
			// instead of waiting up to 5 min for the cron. Fire-and-forget;
			// owner-scoped + rate-gated server-side.
			api('/connections/sync', { method: 'POST' });
		} else if (flag === 'cancel') {
			toast('Connection cancelled', true);
		} else if (flag === 'rate') {
			toast('Too many connection attempts. Try again in an hour', true);
		} else if (flag === 'login') {
			toast('Please sign in, then connect again', true);
		} else if (flag === 'err') {
			toast("Connection didn't complete. Try again", true);
		}
	}

	// ── wiring ─────────────────────────────────────────────────────
	function wire(btn, modal) {
		btn.addEventListener('click', function () { openModal(modal); });

		var close = document.getElementById('zsch-conncal-close');
		var done = document.getElementById('zsch-conncal-done');
		if (close) { close.addEventListener('click', function () { shut(modal); }); }
		if (done) { done.addEventListener('click', function () { shut(modal); }); }
		// Another app opens over the Schedule: the card goes along with it (widget.js does the same with its dialogs).
		document.addEventListener('zdz_app_blur', function () {
			if (layer) { layer.leave(); layer = null; modal.hidden = true; }
		});

		var g = document.getElementById('zsch-conncal-google');
		var ms = document.getElementById('zsch-conncal-ms');
		if (g && CC.providers && CC.providers.google) {
			g.hidden = false;
			g.addEventListener('click', function () { goStart(CC.startGoogle); });
		}
		if (ms && CC.providers && CC.providers.microsoft) {
			ms.hidden = false;
			ms.addEventListener('click', function () { goStart(CC.startMicrosoft); });
		}
	}

	// Navigate to an OAuth start URL. Defensive decode of '&amp;' → '&': a JS
	// location assignment navigates to the string verbatim, so an HTML-encoded
	// URL would corrupt the query params.
	function goStart(u) {
		if (!u) { return; }
		window.location.href = String(u).replace(/&amp;/g, '&');
	}

	/* The card is a layer of the page: Back closes it, and not the Schedule under it. */
	var layer = null;

	function openModal(modal) {
		var ui = window.ZDZ && window.ZDZ.ui;
		modal.hidden = false;
		if (!layer && ui && ui.layer) { layer = ui.layer(function () { layer = null; modal.hidden = true; }); }
		loadAccounts();
	}

	function shut(modal) { if (layer) { layer.close(); } else { modal.hidden = true; } }

	// ── data + render ──────────────────────────────────────────────
	var turn = 0;   // which reading of the list is the newest: a late answer of an older one is dropped

	function loadAccounts() {
		var list = document.getElementById('zsch-conncal-list');
		if (!list) { return; }
		var mine = ++turn;
		list.textContent = '';
		list.appendChild(el('p', 'zsch-conncal-empty', 'Loading…'));

		api('/connections').then(function (res) {
			if (mine !== turn) { return; }
			list.textContent = '';
			COPY = (res && res.writeback) || {};
			copies = null;
			var accounts = (res && res.accounts) || [];
			if (!accounts.length) {
				list.appendChild(el('p', 'zsch-conncal-empty',
					'No calendars connected yet. Use a Connect button below; you’ll sign in with that account and pick which calendars count as busy time.'));
				return;
			}
			accounts.forEach(function (a) { list.appendChild(renderAccount(a)); });
			placeCopies(list, accounts);
		});
	}

	// ── my appointments in my own calendar ─────────────────────────
	var COPY = {};
	var copies = null;   // the block on the page
	var copyNo = 0;

	/** Put the block under the accounts, in the place of the one that is there. */
	function placeCopies(list, accounts) {
		var was = copies;
		copies = (COPY.enabled || COPY.there > 0) ? renderCopies(accounts) : null;
		if (was && was.parentNode) {
			if (copies) { was.parentNode.replaceChild(copies, was); } else { was.parentNode.removeChild(was); }
		} else if (copies) {
			list.appendChild(copies);
		}
	}

	/** The block as the server has it now, without reading every account's calendars again. */
	function readCopies() {
		var mine = turn, list = document.getElementById('zsch-conncal-list');
		api('/connections').then(function (res) {
			if (mine !== turn || !list || !res || !res.accounts) { return; }
			COPY = res.writeback || {};
			placeCopies(list, res.accounts);
		});
	}

	/** A sentence in the site's language (ZSCH_Writeback::words()), with its number or name put in. */
	function T(s, v) {
		var t = (COPY.words && COPY.words[s]) || s;
		return v === undefined ? t : t.replace(/%[ds]/, function () { return String(v); });
	}

	function button(cls, words, press) {
		var b = el('button', 'zsch-w-btn zsch-w-btn--ghost zsch-conncal-mini' + (cls ? ' ' + cls : ''), words);
		b.type = 'button';
		b.addEventListener('click', press);
		return b;
	}

	/** One box with its name over it. */
	function choice(box, name, options, value) {
		var sel = document.createElement('select');
		sel.className = 'zsch-conncal-wb-sel';
		sel.id = 'zsch-conncal-wb-' + (++copyNo);
		options.forEach(function (o) {
			var opt = el('option', null, o[1]);
			opt.value = String(o[0]);
			sel.appendChild(opt);
		});
		sel.value = String(value);
		var lab = el('label', 'zsch-conncal-wb-lab', name);
		lab.setAttribute('for', sel.id);
		box.appendChild(lab);
		box.appendChild(sel);
		return sel;
	}

	function renderCopies(accounts) {
		var box = el('div', 'zsch-conncal-wb');
		box.appendChild(el('h4', 'zsch-conncal-wb-h', T('My appointments in my own calendar')));
		var say = el('p', 'zsch-conncal-empty');
		var boxes = [];

		function lock(on) { boxes.forEach(function (b) { b.disabled = on; }); }

		/* One request at a time, the boxes shut meanwhile. Then the block is read again, so it shows what the server has,
		 * also after an answer that did not come or said no. */
		function save(body) {
			lock(true);
			api('/connections/writeback', { method: 'POST', body: body }).then(function (res) {
				var ok = !!(res && res.success);
				if (!ok) {
					toast((res && res.error) || T('That could not be saved. Try again.'), true);
				} else if (res.queued > 0) {
					toast(T('On their way into your calendar: %d', res.queued));
				} else if (res.cancelling > 0) {
					toast(T('Being taken out of your calendar: %d', res.cancelling));
				} else if (body.on) {
					toast(T('Nothing to add yet. New appointments will be copied from now on.'));
				} else {
					toast(T('Saved'));
				}
				readCopies();
			});
		}

		/** Taking them out is asked for twice: the entries are gone from the calendar then. */
		function takeOut(feedId) {
			var b = button('', T('Take my appointments out again'), function () {
				if (b.getAttribute('data-armed') !== '1') {
					b.setAttribute('data-armed', '1');
					b.textContent = T('Press again to take them out');
					b.classList.add('is-danger');
					setTimeout(function () {
						b.setAttribute('data-armed', '0');
						b.textContent = T('Take my appointments out again');
						b.classList.remove('is-danger');
					}, 4000);
					return;
				}
				save({ feed_id: feedId, on: false });
			});
			boxes.push(b);
			return b;
		}

		if (!COPY.enabled) {
			say.textContent = T('Copying was switched off here. Still in your calendar: %d', COPY.there);
			box.appendChild(say);
			if (COPY.target) { box.appendChild(takeOut(COPY.target)); }
			return box;
		}

		function again(a) {
			return button('', T('Connect %s again and allow adding', a.email_label || a.provider), function () {
				goStart((COPY.start || {})[a.provider]);
			});
		}

		var can = accounts.filter(function (a) { return a.can_write && a.status === 'ok'; });
		if (!can.length && !COPY.target) {
			box.appendChild(el('p', 'zsch-conncal-empty', T('Your accounts are connected for reading only. Connect one again and allow adding to your calendar; then your appointments can be copied into it.')));
			accounts.forEach(function (a) { box.appendChild(again(a)); });
			return box;
		}

		// Every calendar ticked above whose account may be written to, and the one that is chosen in any case.
		var places = [[0, T('No calendar')]];
		accounts.forEach(function (a) {
			(a.feeds || []).forEach(function (f) {
				if ((a.can_write && a.status === 'ok') || f.id === COPY.target) {
					var of = a.email_label || a.provider;
					places.push([f.id, f.name && f.name !== of ? f.name + ' (' + of + ')' : of]);   // a first calendar is often called what the account is
				}
			});
		});
		var where = choice(box, T('Copy my appointments into'), places, COPY.target || 0);
		var much = choice(box, T('A copy says'), [
			['title_time', T('Title and time only (recommended)')],
			['full', T('Everything: title, place, and notes')],
			['busy_only', T('Only that I am busy')]
		], COPY.detail || 'title_time');

		var own = document.createElement('input');
		own.type = 'checkbox';
		own.checked = !!COPY.own;
		var ownLab = el('label', 'zsch-conncal-cal');
		ownLab.appendChild(own);
		ownLab.appendChild(el('span', null, T('Also the appointments I own, not only those I was added to')));
		box.appendChild(ownLab);
		boxes.push(where, much, own);

		say.textContent = copiesSay();
		box.appendChild(say);
		if (COPY.waiting) {
			box.appendChild(el('p', 'zsch-conncal-empty', T('This account has to be connected again. Until then nothing is added or taken out.')));
			accounts.forEach(function (a) {
				if ((a.feeds || []).some(function (f) { return f.id === COPY.target; })) { box.appendChild(again(a)); }
			});
		} else if (COPY.company) {
			box.appendChild(el('p', 'zsch-conncal-empty', T('Appointments you own are in this mailbox already, through the company\'s connection. Only the others are copied.')));
		}
		if (COPY.target) { box.appendChild(takeOut(COPY.target)); }

		where.addEventListener('change', function () {
			var next = parseInt(where.value, 10) || 0;
			if (next) { save({ feed_id: next, on: true, detail: much.value }); }
			else if (COPY.target) { save({ feed_id: COPY.target, on: false }); }
		});
		// Before a calendar is picked this is only the answer that goes with the pick.
		much.addEventListener('change', function () { if (COPY.target) { save({ feed_id: COPY.target, detail: much.value }); } });
		own.addEventListener('change', function () { save({ own: own.checked }); });
		return box;
	}

	function copiesSay() {
		if (!COPY.target) { return T('Your appointments are not copied into any calendar.'); }
		var bits = [];
		if (COPY.synced) { bits.push(T('%d in your calendar', COPY.synced)); }
		if (COPY.pending) { bits.push(T('%d on the way', COPY.pending)); }
		if (COPY.error) { bits.push(T('%d did not work', COPY.error)); }
		if (COPY.orphan) { bits.push(T('%d deleted there', COPY.orphan)); }
		return bits.length ? bits.join(' · ') : T('Nothing copied yet.');
	}

	/** Said when a calendar is forgotten and some copies could not be taken out of it. */
	function sayLeft(res) {
		if (res && res.left > 0) { toast(T('Copies of appointments that could not be taken out of that calendar: %d. Please delete them there.', res.left), true); return true; }
		return false;
	}

	function renderAccount(a) {
		var row = el('div', 'zsch-conncal-acct');
		var head = el('div', 'zsch-conncal-acct-head');

		var ico = el('span', 'zsch-conncal-provider zsch-conncal-provider--' + a.provider,
			a.provider === 'google' ? 'G' : 'M');
		var label = el('span', 'zsch-conncal-label', a.email_label || '(account)');
		var chip = el('span', 'zsch-conncal-chip', a.status === 'ok' ? 'Connected ✓' : 'Reconnect needed');
		chip.classList.add(a.status === 'ok' ? 'is-ok' : 'is-warn');

		head.appendChild(ico);
		head.appendChild(label);
		head.appendChild(chip);

		var actions = el('span', 'zsch-conncal-actions');
		if (a.status !== 'ok') {
			var re = el('button', 'zsch-w-btn zsch-w-btn--ghost zsch-conncal-mini', 'Reconnect');
			re.type = 'button';
			re.addEventListener('click', function () {
				// Whoever allowed writing is asked for the same again, not for less.
				var again = a.can_write && COPY.enabled && (COPY.start || {})[a.provider];
				goStart(again || ((a.provider === 'google') ? CC.startGoogle : CC.startMicrosoft));
			});
			actions.appendChild(re);
		}
		var del = el('button', 'zsch-w-btn zsch-w-btn--ghost zsch-conncal-mini', 'Disconnect');
		del.type = 'button';
		del.addEventListener('click', function () {
			if (del.getAttribute('data-armed') !== '1') {
				del.setAttribute('data-armed', '1');
				del.textContent = 'Really disconnect?';
				del.classList.add('is-danger');
				setTimeout(function () {
					del.setAttribute('data-armed', '0');
					del.textContent = 'Disconnect';
					del.classList.remove('is-danger');
				}, 4000);
				return;
			}
			del.disabled = true;
			api('/connections/' + a.id, { method: 'DELETE' }).then(function (res) {
				if (sayLeft(res)) { loadAccounts(); return; }
				if (res && res.success) { toast('Calendar disconnected'); }
				else { toast('Could not disconnect', true); }
				loadAccounts();
			});
		});
		actions.appendChild(del);
		head.appendChild(actions);
		row.appendChild(head);

		// Calendar picker: live provider list merged with enabled feeds.
		var cals = el('div', 'zsch-conncal-cals');
		cals.appendChild(el('p', 'zsch-conncal-empty', 'Loading calendars…'));
		row.appendChild(cals);

		api('/connections/' + a.id + '/calendars').then(function (res) {
			cals.textContent = '';
			if (!res || !res.success) {
				var msg = (res && res.error) || 'Could not load the calendar list.';
				cals.appendChild(el('p', 'zsch-conncal-empty', msg));
				return;
			}
			var enabled = {};
			(a.feeds || []).forEach(function (f) { enabled[f.external_cal_id] = f.id; });
			(res.calendars || []).forEach(function (c) {
				cals.appendChild(renderCalRow(a, c, enabled[c.id] || 0));
			});
			if (!(res.calendars || []).length) {
				cals.appendChild(el('p', 'zsch-conncal-empty', 'No calendars visible on this account.'));
			}
		});

		return row;
	}

	function renderCalRow(a, c, feedId) {
		var lab = el('label', 'zsch-conncal-cal');
		var cb = document.createElement('input');
		cb.type = 'checkbox';
		cb.checked = feedId > 0;
		var dot = el('span', 'zsch-conncal-dot');
		if (c.color) { dot.style.background = c.color; }
		var name = el('span', 'zsch-conncal-calname', c.name + (c.primary ? ' (primary)' : ''));
		lab.appendChild(cb);
		lab.appendChild(dot);
		lab.appendChild(name);

		var sure = false;
		cb.addEventListener('change', function () {
			// The calendar my appointments are copied into: unticking it takes them out, so it is asked for twice.
			if (!cb.checked && feedId && feedId === COPY.target && !sure) {
				sure = true;
				cb.checked = true;
				toast(T('Your appointments in it will be taken out. Press again.'), true);
				setTimeout(function () { sure = false; }, 6000);
				return;
			}
			cb.disabled = true;
			var body = cb.checked
				? { on: true, external_cal_id: c.id, name: c.name, color: c.color || '' }
				: { on: false, feed_id: feedId };
			api('/connections/' + a.id + '/feeds', { method: 'POST', body: body }).then(function (res) {
				cb.disabled = false;
				if (res && res.success) {
					if (cb.checked) {
						feedId = res.feed_id || 0;
						toast('Added as a conflict calendar');
						// Pull the newly-enabled calendar right away.
						api('/connections/sync', { method: 'POST' });
					} else {
						feedId = 0;
						if (!sayLeft(res)) { toast('Removed'); }
					}
					// The choice of a calendar for copies has one more, or one less.
					if (COPY.enabled || COPY.there > 0) { readCopies(); }
				} else {
					cb.checked = !cb.checked; // revert
					toast((res && res.error) || 'Could not save', true);
				}
			});
		});
		return lab;
	}
})();
