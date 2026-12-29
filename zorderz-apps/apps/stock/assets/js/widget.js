/**
 * Zorderz Stock — inline dashboard widget.
 * Vanilla JS, no framework. Hydrates the server-rendered #zstock-widget skeleton.
 * Field names mirror ZSTOCK_Engine::get_stock_summary(); AJAX actions are the zstock_* handlers.
 *
 * @package Zorderz\Stock
 */
(function () {
	'use strict';

	var DATA = window.zstockWidgetData || {};
	var AJAX = DATA.ajaxUrl || '/wp-admin/admin-ajax.php';
	var NONCE = DATA.nonce || '';
	var TOAST_MS = 3000;

	var root = null;
	var busy = false;
	var SAID = null;         // the last short message, taken away when the next one comes
	var ITEMS = [];          // stock items for the pickers: { id, name, unit }
	var SUPPLIERS = [];      // supplier names for the New order form
	var EMAIL = false;       // the Email app answers "Look in my email"
	var ALL_ITEMS = [];      // every item view from the summary (for a search sent from the ask bar)
	var PENDING_QUERY = '';  // a search that arrived before the widget had its items

	function init() {
		root = document.getElementById('zstock-widget');
		if (!root || root.getAttribute('data-ready') === '1') {
			return;
		}
		root.setAttribute('data-ready', '1');
		bind();
		(window.zdzWhenShown || function (el, fn) { fn(); })(root, loadSummary);
	}

	document.addEventListener('DOMContentLoaded', init);
	document.addEventListener('zdz_widgets_rendered', init);
	if (document.getElementById('zstock-widget')) {
		init();
	}

	/* ---- AJAX helpers ---- */

	function ajax(action, data) {
		data = data || {};
		data.action = action;
		data.nonce = NONCE;
		return fetch(AJAX, {
			method: 'POST',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: new URLSearchParams(data)
		}).then(function (r) {
			if (!r.ok) { throw new Error('HTTP ' + r.status); }
			return r.json();
		});
	}

	function ajaxUpload(action, formData) {
		formData.append('action', action);
		formData.append('nonce', NONCE);
		return fetch(AJAX, { method: 'POST', body: formData }).then(function (r) {
			if (!r.ok) { throw new Error('HTTP ' + r.status); }
			return r.json();
		});
	}

	/* ---- Events ---- */

	function bind() {
		root.addEventListener('click', function (e) {
			var btn = e.target.closest('[data-action]');
			if (!btn) { return; }
			var action = btn.getAttribute('data-action');
			if (action === 'upload') { openUpload(); }
			else if (action === 'suppliers') { openSuppliers(); }
			else if (action === 'cycle') { toggleCycle(true); }
			else if (action === 'cancel-cycle') { toggleCycle(false); }
			else if (action === 'submit-cycle') { submitCycle(); }
			else if (action === 'sync') { syncConsumption(); }
			else if (action === 'new-order') { openNewOrder(); }
			else if (action === 'look-email') { lookInEmail(btn); }
			else if (action === 'receive') { openReceive(btn.getAttribute('data-id')); }
			else if (action === 'not-ours') { notOurs(btn.getAttribute('data-id')); }
			else if (action === 'close-rest') { closeRest(btn.getAttribute('data-id')); }
			else if (action === 'close-nothing') { closeNothing(btn.getAttribute('data-id')); }
			else if (action === 'panel-cancel') { if (mayLeavePanel()) { closePanel(); } }
		});

		var item = root.querySelector('.zstock-w-cycle-item');
		if (item) { item.addEventListener('change', pickItem); }

		// Typed in the panel and not saved: another panel, or Cancel, asks before it goes.
		var p = panel();
		if (p) { p.addEventListener('input', function () { p.setAttribute('data-typed', '1'); }); }

		var input = root.querySelector('.zstock-w-upload-input');
		if (input) {
			input.addEventListener('change', function (e) {
				var file = e.target.files && e.target.files[0];
				if (file) { uploadInvoice(file); }
			});
		}
	}

	/* ---- Summary ---- */

	function loadSummary() {
		ajax('zstock_get_stock_summary').then(function (res) {
			if (!res || !res.success) {
				toast((res && res.data && res.data.message) || 'Failed to load stock summary.', 'error');
				return;
			}
			var d = res.data;
			setStat('total', d.total_items || 0);
			setStat('low', d.low_stock_count || 0);
			setStat('pending', d.pending_orders || 0);
			renderAlerts(d.low_stock_items || [], d.catalog_empty, d.uncounted_count || 0);
			renderOrders(d.recent_orders || []);
			renderIncoming(d.incoming || []);
			ALL_ITEMS = d.all_items || [];
			fillCycle(ALL_ITEMS);
			if (PENDING_QUERY) { var q = PENDING_QUERY; PENDING_QUERY = ''; showMatches(q); }
			loadIncomingMeta();
		}).catch(function (err) {
			toast('Could not connect to server.', 'error');
			if (window.console) { console.error('[ZStock]', err); }
		});
	}

	function setStat(key, val) {
		var el = root.querySelector('[data-stat="' + key + '"] .zstock-w-stat-val');
		if (el) { el.textContent = String(val); }
		var card = root.querySelector('[data-stat="' + key + '"]');
		if (card && key === 'low') { card.classList.toggle('zstock-w-stat--warn', (val || 0) > 0); }
	}

	/** "1 box", "7 boxes": how many of an item, in its own unit word. "each" is no word to count with. */
	function amount(n, it) {
		var u = (parseFloat(n) || 0) === 1 ? it.unit : (it.units || it.unit);
		return num(parseFloat(n) || 0) + (u && u !== 'each' ? ' ' + u : '');
	}

	function statusOf(item) {
		if (!item.counted) { return 'uncounted'; } // nobody has counted it: never called low or out
		var s = parseFloat(item.current_stock) || 0;
		var r = parseFloat(item.reorder_point) || 0;
		var p = parseFloat(item.par_level) || 0;
		if (s <= 0) { return 'out'; }
		if (s <= r) { return 'critical'; }
		if (s <= p) { return 'low'; }
		return 'good';
	}

	function renderAlerts(items, catalogEmpty, uncounted) {
		var box = root.querySelector('[data-list="alerts"]');
		if (!box) { return; }
		var note = uncounted ? '<p class="zstock-w-empty zstock-w-uncounted">' + uncounted + (uncounted === 1 ? ' item is' : ' items are') + ' not counted yet; Stock does not call those low.</p>' : '';
		if (!items.length) {
			box.innerHTML = '<p class="zstock-w-empty">' + (catalogEmpty ? 'No catalog items yet. Define items in the Item Engine.' : 'No low-stock alerts right now.') + '</p>' + note;
			return;
		}
		var html = note;
		for (var i = 0; i < items.length; i++) {
			var it = items[i];
			html += '<div class="zstock-w-row">'
				+ '<span class="zstock-w-dot zstock-w-dot--' + statusOf(it) + '"></span>'
				+ '<span class="zstock-w-row-name">' + esc(it.name) + '</span>'
				+ '<span class="zstock-w-row-meta">' + esc(amount(it.current_stock, it) + (statusOf(it) === 'low' ? ', fill up to ' + num(it.par_level) : ', order at ' + num(it.reorder_point))) + '</span>'
				+ '</div>';
		}
		box.innerHTML = html;
	}

	function renderOrders(orders) {
		var box = root.querySelector('[data-list="orders"]');
		if (!box) { return; }
		if (!orders.length) {
			box.innerHTML = '<p class="zstock-w-empty">No recent orders.</p>';
			return;
		}
		var html = '';
		for (var i = 0; i < orders.length; i++) {
			var o = orders[i];
			var total = parseFloat(o.total) > 0 ? (window.ZDZ && window.ZDZ.ui && window.ZDZ.ui.money ? esc(window.ZDZ.ui.money(parseFloat(o.total))) : ((window.zdzData && window.zdzData.currencySign) || '$') + parseFloat(o.total).toFixed(2)) : '';
			html += '<div class="zstock-w-row">'
				+ '<span class="zstock-w-row-name">' + esc(o.supplier_name || 'Supplier') + '</span>'
				+ '<span class="zstock-w-row-meta">' + esc(day(o.created_at)) + (total ? ' · ' + total : '') + ' <span class="zstock-w-badge zstock-w-badge--' + esc((o.status || 'draft')) + '">' + esc(statusWord(o.status)) + '</span></span>'
				+ '</div>';
		}
		box.innerHTML = html;
	}

	/** An order's state as people say it. */
	function statusWord(s) {
		var words = { draft: 'Incoming', incoming: 'Incoming', partial: 'Part came', received: 'Received', approved: 'Received', rejected: 'Not ours' };
		s = String(s || 'draft');
		return Object.prototype.hasOwnProperty.call(words, s) ? words[s] : s;
	}

	/** The day of a stored time ("2026-03-04 09:00:00"), written the business's way. */
	function day(v) {
		var ui = window.ZDZ && window.ZDZ.ui, m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(v || ''));
		if (!m || m[1] === '0000') { return ''; }
		return ui && typeof ui.ymd === 'function' ? ui.ymd(m[0]) : m[0];
	}

	function fillCycle(items) {
		var sel = root.querySelector('.zstock-w-cycle-item');
		if (!sel) { return; }
		var was = sel.value;
		var html = '<option value="">-- Select item --</option>';
		for (var i = 0; i < items.length; i++) {
			html += '<option value="' + esc(items[i].id) + '">' + esc(items[i].name || items[i].id) + (items[i].counted ? '' : ' (not counted yet)') + '</option>';
		}
		sel.innerHTML = html;
		if (was) { sel.value = was; }   // the list is read again while somebody is counting: their item stays picked
	}

	/** One item of the summary by its id. */
	function itemOf(id) {
		for (var i = 0; i < ALL_ITEMS.length; i++) { if (String(ALL_ITEMS[i].id) === String(id)) { return ALL_ITEMS[i]; } }
		return null;
	}

	/** Another item is picked for a count. Levels typed for the last one, and not saved, ask before they go. */
	function pickItem() {
		var sel = root.querySelector('.zstock-w-cycle-item'), typed = false;
		root.querySelectorAll('.zstock-w-cycle-level').forEach(function (box) { if (box.value.trim() !== (box.getAttribute('data-was') || '')) { typed = true; } });
		if (typed && sel.getAttribute('data-picked') && !window.confirm('The levels you typed are not saved. Leave them?')) {
			sel.value = sel.getAttribute('data-picked');
			return;
		}
		fillLevels();
	}

	/** The two level boxes show what counts now for the picked item; each remembers it, so that only a change is sent. */
	function fillLevels() {
		var sel = root.querySelector('.zstock-w-cycle-item'), it = sel && itemOf(sel.value);
		if (sel) { sel.setAttribute('data-picked', sel.value); }
		root.querySelectorAll('.zstock-w-cycle-level').forEach(function (box) {
			var v = it ? num(it[box.getAttribute('data-level')]) : '';
			box.value = v;
			box.setAttribute('data-was', v);
		});
	}

	/* ---- Incoming ---- */

	function loadIncomingMeta() {
		ajax('zstock_get_incoming').then(function (res) {
			if (!res || !res.success) { return; }
			ITEMS = res.data.items || [];
			SUPPLIERS = res.data.suppliers || [];
			EMAIL = !!res.data.email;
			var b = root.querySelector('[data-action="look-email"]');
			if (b) { b.hidden = !(EMAIL && DATA.canWrite); }
			fillOpenForm();
			INCOMING = res.data.orders || INCOMING;
			renderIncoming(INCOMING);
		}).catch(function () { /* the summary already showed the list */ });
	}

	var INCOMING = [];
	function findOrder(id) {
		for (var i = 0; i < INCOMING.length; i++) { if (String(INCOMING[i].id) === String(id)) { return INCOMING[i]; } }
		return null;
	}

	function renderIncoming(orders) {
		INCOMING = orders || [];
		var box = root.querySelector('[data-list="incoming"]');
		if (!box) { return; }
		if (!INCOMING.length) {
			box.innerHTML = '<p class="zstock-w-empty">Nothing incoming. An order shows here until someone taps Received.</p>';
			return;
		}
		var html = '';
		for (var i = 0; i < INCOMING.length; i++) {
			var o = INCOMING[i];
			var part = o.status === 'partial';
			var lines = '';
			for (var j = 0; j < o.lines.length; j++) {
				var l = o.lines[j];
				var its = ITEMS.filter(function (x) { return l.item_id && String(x.id) === String(l.item_id) && String(x.unit).toLowerCase() === String(l.unit).toLowerCase(); })[0];
				lines += '<li>' + esc(l.description) + ': ' + esc(amount(l.qty, its || l))
					+ (l.item_name && l.item_name !== l.description ? ' <span class="zstock-w-row-meta zstock-w-match">→ ' + esc(l.item_name) + '</span>' : '')
					+ (l.received > 0 ? ' <span class="zstock-w-row-meta">(' + num(l.received) + ' came, ' + num(l.remaining) + ' to come)</span>' : '') + '</li>';
			}
			html += '<div class="zstock-w-order">'
				+ '<div class="zstock-w-order-head"><b>' + esc(o.supplier) + '</b>' + (o.ref ? ' #' + esc(o.ref) : '')
				+ ' <span class="zstock-w-badge zstock-w-badge--' + (part ? 'partial' : 'incoming') + '">' + (part ? 'Part came' : 'Incoming') + '</span>'
				+ ' <span class="zstock-w-row-meta zstock-w-order-day">' + esc(day(o.source === 'email' && o.date ? o.date : o.created_at)) + '</span></div>'   // an order from email: the day of the email
				+ (o.source === 'email' ? '<div class="zstock-w-row-meta">From email' + (o.from ? ' · ' + esc(o.from) : '') + '</div>' : '')
				+ '<ul class="zstock-w-order-lines">' + lines + '</ul>'
				+ (DATA.canWrite ? '<div class="zstock-w-actions">'
					+ '<button class="zstock-w-btn zstock-w-btn-primary" data-action="receive" data-id="' + o.id + '" type="button">' + (part ? 'More came…' : 'Received…') + '</button>'
					+ (part ? '<button class="zstock-w-btn" data-action="close-rest" data-id="' + o.id + '" type="button">Nothing more coming</button>'
						: '<button class="zstock-w-btn" data-action="not-ours" data-id="' + o.id + '" type="button">Not ours</button>'
						+ (o.receipts === 0 ? '<button class="zstock-w-btn" data-action="close-nothing" data-id="' + o.id + '" type="button">It came, nothing for stock</button>' : ''))
					+ '</div>' : '')
				+ '</div>';
		}
		box.innerHTML = html;
	}

	function panel() { return root.querySelector('.zstock-w-panel'); }
	var FORM = 0;   // which form is in the panel: an answer that comes late closes only the form it was for
	function closePanel(form) {
		var p = panel();
		if (!p || (form && form !== FORM)) { return; }
		p.hidden = true;
		p.innerHTML = '';
		p.removeAttribute('data-typed');
	}
	/** May what is in the panel go? Asks when somebody typed there and has not saved it. */
	function mayLeavePanel() {
		var p = panel();
		return !p || p.hidden || p.getAttribute('data-typed') !== '1' || window.confirm('What you typed here is not saved. Leave it?');
	}
	/** Put a new form in the panel; false when what is there stays. */
	function openPanel(html) {
		var p = panel();
		if (!p || !mayLeavePanel()) { return null; }
		FORM++;
		p.innerHTML = html;
		p.removeAttribute('data-typed');
		p.hidden = false;
		return p;
	}

	/**
	 * A question before something is written: the lines it is about, and what to look at twice. On the app's own sheet; the
	 * browser's box where the kit is not there. Answers true or false.
	 */
	function ask(title, lines, warnings, ok) {
		var ui = window.ZDZ && window.ZDZ.ui;
		if (!ui || typeof ui.sheet !== 'function') {
			return Promise.resolve(window.confirm([title].concat(lines, warnings).join('\n')));
		}
		return new Promise(function (answer) {
			var yes = false;
			ui.sheet({
				title: title,
				body: '<ul class="zstock-ask-lines">' + lines.map(function (l) { return '<li>' + esc(l) + '</li>'; }).join('') + '</ul>'
					+ warnings.map(function (w) { return '<p class="zstock-ask-warn">' + esc(w) + '</p>'; }).join(''),
				actions: [{ label: 'Go back' }, { label: ok, kind: 'primary', onClick: function () { yes = true; } }],
				onClose: function () { answer(yes); }
			});
		});
	}

	function itemOptions(selected) {
		var html = '<option value="">(not a stock item)</option>';
		for (var i = 0; i < ITEMS.length; i++) {
			html += '<option value="' + esc(ITEMS[i].id) + '"' + (String(ITEMS[i].id) === String(selected || '') ? ' selected' : '') + '>' + esc(ITEMS[i].name) + '</option>';
		}
		return html;
	}

	/* A form opened before the items had come: its lists are filled when they do. */
	function fillOpenForm() {
		root.querySelectorAll('.zstock-w-no-item, .zstock-w-rcv-item').forEach(function (sel) {
			if (sel.options.length < 2) { sel.innerHTML = itemOptions(sel.getAttribute('data-was') || ''); }
		});
		var dl = root.querySelector('#zstock-w-sup-list');
		if (dl) { dl.innerHTML = SUPPLIERS.map(function (s) { return '<option value="' + esc(s) + '">'; }).join(''); }
	}

	/* Received: per line, which stock item and how many came. Fewer than ordered ticks "still coming" (until the
	   person touches it). "+ Another item that came" adds what the order's lines did not say. */
	function openReceive(id) {
		var o = findOrder(id);
		if (!o) { return; }
		var rows = '';
		for (var i = 0; i < o.lines.length; i++) {
			var l = o.lines[i];
			if (l.remaining <= 0) { continue; }
			rows += '<div class="zstock-w-rcv-line" data-line="' + l.id + '" data-remaining="' + l.remaining + '">'
				+ '<div class="zstock-w-rcv-desc">' + esc(l.description) + ' <span class="zstock-w-row-meta">(' + num(l.remaining) + ' to come)</span></div>'
				+ '<select class="zstock-w-rcv-item" data-was="' + esc(l.item_id || '') + '">' + itemOptions(l.item_id) + '</select>'
				+ '<input class="zstock-w-rcv-qty" type="number" min="0" step="any" value="' + num(l.remaining) + '" aria-label="How many came">'
				+ '</div>';
		}
		var p = openPanel('<h4 class="zstock-w-section-title">Received: ' + esc(o.supplier) + (o.ref ? ' #' + esc(o.ref) : '') + '</h4>'
			+ rows
			+ '<div class="zstock-w-rcv-extra"></div>'
			+ '<button class="zstock-w-btn" type="button" data-rcv="add">+ Another item that came</button>'
			+ '<label class="zstock-w-rcv-more"><input type="checkbox" class="zstock-w-rcv-more-cb"> Some of it is still coming</label>'
			+ '<div class="zstock-w-actions"><button class="zstock-w-btn zstock-w-btn-primary" type="button" data-rcv="confirm">Add to stock…</button>'
			+ '<button class="zstock-w-btn" type="button" data-action="panel-cancel">Cancel</button></div>');
		if (!p) { return; }
		var more = p.querySelector('.zstock-w-rcv-more-cb');
		var touched = false;
		more.addEventListener('change', function () { touched = true; });
		function autoMore() {
			if (touched) { return; }
			var fewer = false;
			p.querySelectorAll('.zstock-w-rcv-line').forEach(function (r) {
				var q = parseFloat(r.querySelector('.zstock-w-rcv-qty').value) || 0;
				if (q < (parseFloat(r.getAttribute('data-remaining')) || 0)) { fewer = true; }
			});
			more.checked = fewer;
		}
		p.addEventListener('input', autoMore);
		p.querySelector('[data-rcv="add"]').addEventListener('click', function () {
			var x = document.createElement('div');
			x.className = 'zstock-w-rcv-line zstock-w-rcv-x';
			x.innerHTML = '<select class="zstock-w-rcv-item">' + itemOptions('') + '</select><input class="zstock-w-rcv-qty" type="number" min="0" step="any" placeholder="How many">';
			p.querySelector('.zstock-w-rcv-extra').appendChild(x);
		});
		var asking = false, form = FORM;
		p.querySelector('[data-rcv="confirm"]').addEventListener('click', function () {
			var said = readReceive(p);
			if (said.why) { toast(said.why, 'error'); return; }
			if (busy || asking) { return; }
			asking = true;
			ask('Add to stock?', said.used, (said.over ? ['That is more than the order says is still to come. Check the numbers.'] : []).concat(more.checked ? ['The order stays open for the rest.'] : []), 'Add to stock').then(function (yes) {
				asking = false;
				if (!yes || busy) { return; }
				busy = true;
				ajax('zstock_receive_order', { order_id: o.id, picks: JSON.stringify(said.picks), extra: JSON.stringify(said.extra), more: more.checked ? '1' : '', seen: String(o.receipts) }).then(function (res) {
					busy = false;
					if (!res || !res.success) { toast((res && res.data && res.data.message) || 'Stock could not be updated.', 'error'); if (res && res.data && res.data.already) { closePanel(form); loadSummary(); } return; }
					closePanel(form);
					toast(res.data.status === 'partial' ? 'Received. The order stays open for the rest.' : 'Received. Stock updated.', 'success');
					loadSummary();
				}).catch(function () { busy = false; toast('No answer from the server. Look at Incoming before you try again: it may have been added.', 'error'); loadSummary(); });
			});
		});
	}

	/**
	 * What the Received panel says: picks (line => item and how many) and extra for the server, used (the same in words, for
	 * the question), over (more came than was still to come), and why it cannot be saved yet ('' when it can).
	 */
	function readReceive(p) {
		var out = { picks: {}, extra: [], used: [], over: false, why: '' }, half = false;
		p.querySelectorAll('.zstock-w-rcv-line').forEach(function (r) {
			var sel = r.querySelector('.zstock-w-rcv-item'), item = sel.value, raw = r.querySelector('.zstock-w-rcv-qty').value.trim();
			var qty = raw === '' ? 0 : parseFloat(raw), added = r.classList.contains('zstock-w-rcv-x');
			if (isNaN(qty) || qty < 0) { out.why = 'How many came must be 0 or more.'; return; }
			if (added) {
				if (!item && !qty) { return; }   // an empty row
				if (!item || !qty) { half = true; return; }
				out.extra.push({ item_id: item, qty: qty });
			} else {
				out.picks[r.getAttribute('data-line')] = { item_id: item, qty: qty };
				if (!item || !qty) { return; }   // not a stock item, or it did not come: skipped
				if (qty > (parseFloat(r.getAttribute('data-remaining')) || 0)) { out.over = true; }
			}
			var name = '';
			for (var i = 0; i < ITEMS.length; i++) { if (String(ITEMS[i].id) === String(item)) { name = ITEMS[i].name + (ITEMS[i].unit ? ' (' + ITEMS[i].unit + ')' : ''); } }
			out.used.push(num(qty) + ' × ' + (name || item) + (added ? ', added' : ''));
		});
		if (!out.why && half) { out.why = 'Each added item needs the stock item and how many came.'; }
		if (!out.why && !out.used.length) { out.why = 'Pick the stock item for at least one line and how many came.'; }
		return out;
	}

	function simpleOrderAction(action, id, confirmText, okText) {
		if (confirmText && !window.confirm(confirmText)) { return; }
		if (busy) { return; }
		busy = true;
		var o = findOrder(id);
		ajax(action, { order_id: id, seen: o ? String(o.receipts) : '' }).then(function (res) {
			busy = false;
			if (!res || !res.success) { toast((res && res.data && res.data.message) || 'That did not work.', 'error'); return; }
			toast(okText, 'success');
			loadSummary();
		}).catch(function () { busy = false; toast('Could not reach the server.', 'error'); });
	}
	function notOurs(id) { simpleOrderAction('zstock_reject_order', id, 'Not ours, or not coming? It closes without touching stock.', 'Marked Not ours.'); }
	function closeRest(id) { simpleOrderAction('zstock_close_rest', id, 'Nothing more is coming for this order? It closes; stock does not change.', 'Order closed.'); }
	function closeNothing(id) { simpleOrderAction('zstock_close_nothing', id, 'It came, but nothing in it goes into stock? It closes; stock does not change.', 'Order closed.'); }

	/* New order by hand. A one-time form key makes a retry after "no answer" the same order. */
	function openNewOrder() {
		var key = '';
		for (var i = 0; i < 16; i++) { key += Math.floor(Math.random() * 16).toString(16); }
		var dl = '';
		for (var j = 0; j < SUPPLIERS.length; j++) { dl += '<option value="' + esc(SUPPLIERS[j]) + '">'; }
		var p = openPanel('<h4 class="zstock-w-section-title">New order</h4>'
			+ '<input class="zstock-w-no-sup" list="zstock-w-sup-list" placeholder="Supplier" maxlength="120"><datalist id="zstock-w-sup-list">' + dl + '</datalist>'
			+ '<input class="zstock-w-no-ref" placeholder="Order number (optional)" maxlength="100">'
			+ '<input class="zstock-w-no-date" type="date">'
			+ '<div class="zstock-w-no-lines"></div>'
			+ '<button class="zstock-w-btn" type="button" data-no="add">+ Line</button>'
			+ '<div class="zstock-w-actions"><button class="zstock-w-btn zstock-w-btn-primary" type="button" data-no="save">Save to Incoming</button>'
			+ '<button class="zstock-w-btn" type="button" data-action="panel-cancel">Cancel</button></div>');
		if (!p) { return; }
		var form = FORM;
		function addLine() {
			var r = document.createElement('div');
			r.className = 'zstock-w-no-line';
			r.innerHTML = '<input class="zstock-w-no-desc" placeholder="What was ordered" maxlength="500"><input class="zstock-w-no-qty" type="number" min="0" step="any" placeholder="How many"><select class="zstock-w-no-item">' + itemOptions('') + '</select>';
			p.querySelector('.zstock-w-no-lines').appendChild(r);
		}
		addLine();
		p.querySelector('[data-no="add"]').addEventListener('click', addLine);
		p.querySelector('[data-no="save"]').addEventListener('click', function () {
			var lines = [];
			p.querySelectorAll('.zstock-w-no-line').forEach(function (r) {
				var d = r.querySelector('.zstock-w-no-desc').value.trim(), q = parseFloat(r.querySelector('.zstock-w-no-qty').value) || 0, it = r.querySelector('.zstock-w-no-item').value;
				if (d || it) { lines.push({ description: d, qty: q, item_id: it }); }
			});
			if (busy) { return; }
			busy = true;
			ajax('zstock_new_order', { supplier: p.querySelector('.zstock-w-no-sup').value, ref: p.querySelector('.zstock-w-no-ref').value, date: p.querySelector('.zstock-w-no-date').value, lines: JSON.stringify(lines), form_key: key }).then(function (res) {
				busy = false;
				if (!res || !res.success) { toast((res && res.data && res.data.message) || 'The order could not be saved.', 'error'); return; }
				closePanel(form);
				toast('Saved under Incoming.', 'success');
				loadSummary();
			}).catch(function () { busy = false; toast('No answer from the server. Try Save again; it will not make a second order.', 'error'); });
		});
	}

	/* Look in my email: your own mailbox, last 30 days, for orders from listed suppliers. */
	function lookInEmail(btn) {
		if (busy) { return; }
		busy = true;
		if (btn) { btn.disabled = true; }
		ajax('zstock_look_in_email').then(function (res) {
			busy = false;
			if (btn) { btn.disabled = false; }
			if (!res || !res.success) { toast((res && res.data && res.data.message) || 'Your email could not be read just now.', 'error'); return; }
			var d = res.data;
			toast(d.message || 'Done.', 'info', 8000);   // how many, and why the others made no order
			if (d.created) { loadSummary(); }
		}).catch(function () { busy = false; if (btn) { btn.disabled = false; } toast('Your email could not be read just now.', 'error'); });
	}

	/* The supplier list, for those who keep it (the server checks again). It is saved whole; an address that is no
	   supplier's stops the save and is named. */
	function openSuppliers() {
		var p = openPanel('<h4 class="zstock-w-section-title">Suppliers</h4>'
			+ '<p class="zstock-w-row-meta">Mail from these senders can add orders under Incoming. Use an address (orders@example.com) or a whole domain (@example.com).</p>'
			+ '<div class="zstock-w-sup-rows"><p class="zstock-w-empty">Loading…</p></div>'
			+ '<button class="zstock-w-btn" type="button" data-sup="add" hidden>+ Supplier</button>'
			+ '<div class="zstock-w-actions"><button class="zstock-w-btn zstock-w-btn-primary" type="button" data-sup="save" hidden>Save suppliers</button>'
			+ '<button class="zstock-w-btn" type="button" data-action="panel-cancel">Close</button></div>');
		if (!p) { return; }
		var rows = p.querySelector('.zstock-w-sup-rows'), stamp = '';
		function addRow(name, match) {
			if (rows.children.length >= 100) { toast('Up to 100 suppliers.', 'error'); return; }
			var r = document.createElement('div');
			r.className = 'zstock-w-sup-row';
			r.innerHTML = '<input class="zstock-w-sup-name" type="text" maxlength="120" aria-label="Supplier name" placeholder="Supplier">'
				+ '<input class="zstock-w-sup-match" type="text" maxlength="120" aria-label="Their email address or @domain" placeholder="@example.com" autocapitalize="off" spellcheck="false">'
				+ '<button class="zstock-w-btn" type="button" data-sup="remove" aria-label="Remove this supplier">×</button>';
			r.querySelector('.zstock-w-sup-name').value = name || '';
			r.querySelector('.zstock-w-sup-match').value = match || '';
			rows.appendChild(r);
		}
		function show(list) {
			rows.innerHTML = '';
			list.forEach(function (s) { addRow(s.name, s.match); });
			if (!list.length) { addRow('', ''); }
		}
		ajax('zstock_get_suppliers').then(function (res) {
			if (!rows.isConnected) { return; }   // the panel shows something else by now
			if (!res || !res.success) { closePanel(); toast((res && res.data && res.data.message) || 'The supplier list could not be loaded.', 'error'); return; }
			stamp = res.data.stamp || '';
			show(res.data.suppliers || []);
			p.querySelector('[data-sup="add"]').hidden = false;
			p.querySelector('[data-sup="save"]').hidden = false;
		}).catch(function () { if (rows.isConnected) { closePanel(); } toast('Could not reach the server.', 'error'); });
		p.querySelector('[data-sup="add"]').addEventListener('click', function () { addRow('', ''); });
		rows.addEventListener('click', function (e) {
			var b = e.target.closest('[data-sup="remove"]');
			if (b) { rows.removeChild(b.closest('.zstock-w-sup-row')); p.setAttribute('data-typed', '1'); }
		});
		p.querySelector('[data-sup="save"]').addEventListener('click', function () {
			var list = [], half = false;
			rows.querySelectorAll('.zstock-w-sup-row').forEach(function (r) {
				var n = r.querySelector('.zstock-w-sup-name').value.trim(), m = r.querySelector('.zstock-w-sup-match').value.trim();
				if (!n && !m) { return; }
				if (!n || !m) { half = true; return; }
				list.push({ name: n, match: m });
			});
			if (half) { toast('Each supplier needs a name and an address or @domain.', 'error'); return; }
			if (busy) { return; }
			busy = true;
			ajax('zstock_save_suppliers', { rows: JSON.stringify(list), seen: stamp }).then(function (res) {
				busy = false;
				if (!res || !res.success) { toast((res && res.data && res.data.message) || 'The list could not be saved.', 'error', 8000); return; }
				toast(res.data.message || 'Saved.', 'success');
				SUPPLIERS = (res.data.suppliers || []).map(function (s) { return s.name; });
				if (!rows.isConnected) { return; }
				stamp = res.data.stamp || '';
				show(res.data.suppliers || []);
				p.removeAttribute('data-typed');
			}).catch(function () { busy = false; toast('No answer from the server. Save again.', 'error'); });
		});
	}

	/* A search sent from the ask bar: items whose NAME holds every word first; the ones found only through their
	   category or SKU after them, under "Also in <category>"; those alone when no name fits. Quantities only. */
	var STOP = ['the', 'a', 'an', 'any', 'some', 'our', 'of', 'for', 'in', 'on', 'we', 'do', 'have', 'got', 'is', 'are', 'there', 'how', 'many', 'much', 'left', 'stock', 'available', 'hand', 'inventory'];
	function singular(w) { return (w.length > 3 && w.slice(-1) === 's' && w.slice(-2) !== 'ss') ? w.slice(0, -1) : w; }
	function words(q) {
		var out = [];
		String(q || '').toLowerCase().replace(/[^a-z0-9\s\-]/g, ' ').split(/\s+/).forEach(function (w) {
			if (!w || STOP.indexOf(w) >= 0 || w.length < 3) { return; }
			w = singular(w);
			if (out.indexOf(w) < 0) { out.push(w); }
		});
		return out;
	}
	function holds(item, ws, fields) {
		var toks = {};
		fields.forEach(function (f) { String(item[f] || '').toLowerCase().split(/[^a-z0-9]+/).forEach(function (t) { if (t) { toks[singular(t)] = true; } }); });
		if (fields.indexOf('sku') >= 0 && item.sku) { toks[singular(String(item.sku).toLowerCase())] = true; }
		for (var i = 0; i < ws.length; i++) { if (!toks[ws[i]]) { return false; } }
		return ws.length > 0;
	}
	function showMatches(q) {
		var box = root.querySelector('[data-list="matches"]');
		var sec = root.querySelector('.zstock-w-matches');
		if (!box || !sec) { return; }
		if (!ALL_ITEMS.length) { PENDING_QUERY = q; return; }
		var ws = words(q), named = [], also = [];
		ALL_ITEMS.forEach(function (it) {
			if (holds(it, ws, ['name'])) { named.push(it); } else if (holds(it, ws, ['name', 'category', 'sku'])) { also.push(it); }
		});
		function row(it) {
			var st = statusOf(it);
			var on = (!it.counted && !(parseFloat(it.current_stock) > 0)) ? 'not counted yet' : esc(amount(it.current_stock, it));
			return '<div class="zstock-w-row"><span class="zstock-w-dot zstock-w-dot--' + st + '"></span><span class="zstock-w-row-name">' + esc(it.name) + '</span><span class="zstock-w-row-meta">' + on + '</span></div>';
		}
		var html = '';
		(named.length ? named : also).forEach(function (it) { html += row(it); });
		if (named.length && also.length) {
			var byCat = {};
			also.forEach(function (it) { var c = it.category || 'Other'; (byCat[c] = byCat[c] || []).push(it); });
			Object.keys(byCat).forEach(function (c) {
				html += '<p class="zstock-w-section-title zstock-w-match-also">Also in ' + esc(c) + '</p>';
				byCat[c].forEach(function (it) { html += row(it); });
			});
		}
		box.innerHTML = html || '<p class="zstock-w-empty">Nothing in the stock list matches “' + esc(q) + '”.</p>';
		sec.hidden = false;
	}
	document.addEventListener('zdz_app_launch', function (ev) {
		var d = ev && ev.detail;
		if (!d || d.appId !== (DATA.appId || 'stock') || !d.options || !d.options.query) { return; }
		if (!root) { PENDING_QUERY = String(d.options.query); return; }
		showMatches(String(d.options.query));
	});

	function num(n) { n = parseFloat(n) || 0; return (Math.round(n * 100) / 100).toString(); }

	/* ---- Cycle count ---- */

	function toggleCycle(show) {
		var box = root.querySelector('.zstock-w-cycle');
		if (box) { box.style.display = show ? '' : 'none'; }
		if (show) { fillLevels(); }
	}

	/** Save the count, the two levels, or both: whichever was typed. The count goes first; a level that was not changed is not sent. */
	function submitCycle() {
		var sel = root.querySelector('.zstock-w-cycle-item');
		var cnt = root.querySelector('.zstock-w-cycle-count');
		var id = sel ? sel.value : '';
		var count = cnt ? cnt.value.trim() : '';
		var levels = {}, changed = false, wrong = false;
		root.querySelectorAll('.zstock-w-cycle-level').forEach(function (box) {
			var v = box.value.trim();
			if (v === (box.getAttribute('data-was') || '')) { return; }
			if (v !== '' && !(parseFloat(v) >= 0)) { wrong = true; }
			levels[box.getAttribute('data-level')] = v;
			changed = true;
		});
		if (!id) { toast('Select an item.', 'error'); return; }
		if (count === '' ? !changed : !(parseFloat(count) >= 0)) { toast(changed || count !== '' ? 'Enter a valid count.' : 'Enter how many are there, or when to order.', 'error'); return; }
		if (wrong) { toast('A level is a number: 0 or more.', 'error'); return; }
		if (busy) { return; }
		busy = true;
		var counted = false;
		function check(res) { if (!res || !res.success) { throw { said: (res && res.data && res.data.message) || '' }; } }
		(count === '' ? Promise.resolve() : ajax('zstock_count_item', { item_id: id, count: count }).then(function (res) { check(res); counted = true; cnt.value = ''; })).then(function () {
			levels.item_id = id;
			return changed ? ajax('zstock_set_policy', levels).then(check) : null;
		}).then(function () {
			busy = false;
			toggleCycle(false);
			toast(counted ? 'Count saved.' : 'Saved.', 'success');
			loadSummary();
		}).catch(function (e) {
			busy = false;
			toast((counted ? 'The count is saved, the levels are not. ' : '') + ((e && e.said) || 'Could not reach the server.'), 'error');
			if (counted) { loadSummary(); }
		});
	}

	/* ---- Invoice upload ---- */

	function openUpload() {
		var input = root.querySelector('.zstock-w-upload-input');
		if (input) { input.value = ''; input.click(); }
	}

	function uploadInvoice(file) {
		if (busy) { return; }
		busy = true;
		toast('Parsing invoice…', 'info');
		var fd = new FormData();
		fd.append('invoice_file', file);
		ajaxUpload('zstock_upload_invoice', fd).then(function (res) {
			busy = false;
			if (!res || !res.success) { toast((res && res.data && res.data.message) || 'Invoice upload failed.', 'error'); return; }
			var d = res.data;
			toast('Lines read: ' + ((d.items && d.items.length) || 0) + ', matched: ' + (d.matched_count || 0) + '. The order waits under Incoming until someone taps Received.', 'info');
			loadSummary();
		}).catch(function () { busy = false; toast('Upload failed. Please try again.', 'error'); });
	}

	/* ---- Consumption sync ---- */

	function syncConsumption() {
		if (busy) { return; }
		busy = true;
		ajax('zstock_sync_consumption').then(function (res) {
			busy = false;
			if (!res || !res.success) { toast((res && res.data && res.data.message) || 'Sync failed.', 'error'); return; }
			toast((res.data && res.data.message) || 'Sync complete.', 'success');
			loadSummary();
		}).catch(function () { busy = false; toast('Sync failed. Please try again.', 'error'); });
	}

	/* ---- Utils ---- */

	/** A short message: the app's own, which stands over the page wherever it is scrolled; else one at the foot of the widget. */
	function toast(message, type, ms) {
		if (!root) { return; }
		var ui = window.ZDZ && window.ZDZ.ui;
		if (ui && typeof ui.toast === 'function') {
			if (SAID) { SAID.close(); }
			SAID = ui.toast(message, { kind: type === 'info' ? '' : (type || 'success'), duration: ms || (type === 'error' ? 5000 : TOAST_MS) });
			return;
		}
		var old = root.querySelector('.zstock-w-toast');
		if (old) { old.remove(); }
		var t = document.createElement('div');
		t.className = 'zstock-w-toast zstock-w-toast--' + (type || 'success');
		t.setAttribute('role', 'status');
		t.textContent = message;
		root.appendChild(t);
		setTimeout(function () { if (t.parentNode) { t.parentNode.removeChild(t); } }, ms || TOAST_MS);
	}

	function esc(str) {
		if (str === null || str === undefined) { return ''; }
		var d = document.createElement('div');
		d.appendChild(document.createTextNode(String(str)));
		return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
	}
})();
