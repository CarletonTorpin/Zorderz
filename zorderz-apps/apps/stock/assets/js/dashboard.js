/**
 * Zorderz Stock — full admin dashboard (WP-Admin → Stock → Dashboard).
 * Renders into #zstock-dashboard-root. Vanilla JS. Reads window.zstockData.
 *
 * @package Zorderz\Stock
 */
(function () {
	'use strict';

	var DATA = window.zstockData || {};
	var AJAX = DATA.ajaxUrl || '/wp-admin/admin-ajax.php';
	var NONCE = DATA.nonce || '';
	var root = null;
	var OPEN = '';     // the item whose sheet is open
	var TURN = 0;      // an answer that comes late never lands on another item's sheet

	function init() {
		root = document.getElementById('zstock-dashboard-root');
		if (!root || root.getAttribute('data-ready') === '1') { return; }
		root.setAttribute('data-ready', '1');
		root.innerHTML = ''
			+ '<div class="zstock-d-bar">'
			+ '  <button class="button button-primary" data-d="refresh">Refresh</button>'
			+ '  <button class="button" data-d="forecast">Forecast</button>'
			+ '  <button class="button" data-d="sync">Deduct from billed jobs</button>'
			+ '</div>'
			+ '<p data-d="said" role="status"></p>'
			+ '<div class="zstock-d-stats" data-d="stats"></div>'
			+ '<section class="zstock-d-item" data-d="item" aria-label="Item" hidden></section>'
			+ '<div data-d="needs"></div>'
			+ '<h2>Inventory</h2><div data-d="items"><p class="description">Loading…</p></div>'
			+ '<h2>Recent supplier orders</h2><div data-d="orders"><p class="description">Loading…</p></div>'
			+ '<div data-d="forecast-out"></div>';

		root.addEventListener('click', function (e) {
			var b = e.target.closest('[data-d]');
			if (!b) { return; }
			var k = b.getAttribute('data-d');
			if (k === 'refresh') { load(); }
			else if (k === 'open') { openItem(b.getAttribute('data-id')); }
			else if (k === 'forecast') { loadForecast(); }
			else if (k === 'sync') { sync(b); }
		});

		load();
	}

	/** An amount in the business's money: through the theme's kit, else by the marks the server sent. */
	function money(v) {
		var n = parseFloat(v) || 0, k = window.ZDZ && window.ZDZ.ui, m = DATA.money || { sign: '$', point: '.', group: ',', places: 2 };
		if (k && typeof k.money === 'function') { return k.money(n); }
		var p = Math.abs(n).toFixed(m.places).split('.');
		return (n < 0 ? '-' : '') + m.sign + p[0].replace(/\B(?=(\d{3})+$)/g, m.group) + (p[1] ? m.point + p[1] : '');
	}

	document.addEventListener('DOMContentLoaded', init);
	if (document.readyState !== 'loading') { init(); }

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

	function load() {
		ajax('zstock_get_stock_summary').then(function (res) {
			if (!res || !res.success) { return; }
			var d = res.data;
			var stats = root.querySelector('[data-d="stats"]');
			stats.innerHTML = tile('Total items', d.total_items || 0)
				+ tile('Low stock', d.low_stock_count || 0)
				+ tile('Incoming', d.pending_orders || 0)
				+ (has(d, 'total_value') ? tile('Inventory value', money(d.total_value)) : '');   // money comes only for those who may see it
			renderItems(d.all_items || [], d.catalog_empty);
			renderOrders(d.recent_orders || []);
		});
		ajax('zstock_get_low_stock').then(function (res) { renderNeeds((res && res.success && res.data.items) || []); }).catch(function () { /* the list below still shows what is low */ });
	}

	function has(o, k) { return !!o && Object.prototype.hasOwnProperty.call(o, k); }
	function num(n) { n = parseFloat(n) || 0; return (Math.round(n * 100) / 100).toString(); }
	/** An item's name as the button that opens its sheet. */
	function link(id, name) { return '<button type="button" class="button-link zstock-d-link" data-d="open" data-id="' + esc(id) + '">' + esc(name) + '</button>'; }

	/** What to order: counted items at or under their order level, the emptiest first, with how many fill the shelf again. */
	function renderNeeds(items) {
		var box = root.querySelector('[data-d="needs"]');
		if (!items.length) { box.innerHTML = ''; return; }
		var cost = items.some(function (it) { return has(it, 'estimated_cost'); }), rows = '';
		items.slice().sort(function (a, b) { return (b.reorder_point - b.current_stock) - (a.reorder_point - a.current_stock); }).forEach(function (it) {
			rows += '<tr><td>' + link(it.id, it.name) + '</td><td>' + esc(amount(it.current_stock, it)) + '</td><td>' + num(it.reorder_point) + '</td><td>'
				+ (it.order_qty > 0 ? num(it.order_qty) : 'say up to how many to fill') + '</td>' + (cost ? '<td>' + esc(money(it.estimated_cost)) + '</td>' : '') + '</tr>';
		});
		box.innerHTML = '<h2>To order</h2><table class="widefat striped"><thead><tr><th>Item</th><th>Stock</th><th>Order at</th><th>Order</th>' + (cost ? '<th>About</th>' : '') + '</tr></thead><tbody>' + rows + '</tbody></table>';
	}

	/** "1 box", "7 boxes": how many of an item, in its own unit word. "each" is no word to count with. */
	function amount(n, it) {
		var u = (parseFloat(n) || 0) === 1 ? it.unit : (it.units || it.unit);
		return num(parseFloat(n) || 0) + (u && u !== 'each' ? ' ' + u : '');
	}

	function tile(label, val) {
		return '<div class="zstock-d-tile"><span class="zstock-d-tile-val">' + esc(val) + '</span><span class="zstock-d-tile-label">' + esc(label) + '</span></div>';
	}

	function statusOf(it) {
		if (!it.counted) { return 'uncounted'; } // nobody has counted it: never called low or out
		var s = parseFloat(it.current_stock) || 0, r = parseFloat(it.reorder_point) || 0, p = parseFloat(it.par_level) || 0;
		if (s <= 0) { return 'out'; }
		if (s <= r) { return 'critical'; }
		if (s <= p) { return 'low'; }
		return 'good';
	}

	function renderItems(items, empty) {
		var box = root.querySelector('[data-d="items"]');
		if (empty || !items.length) {
			box.innerHTML = '<p class="description">' + (empty ? 'The catalog is empty. Define items, and what each is made of, in Zorderz → Item Engine.' : 'No stock items.') + '</p>';
			return;
		}
		var rows = '', cost = items.some(function (it) { return has(it, 'unit_cost'); });
		for (var i = 0; i < items.length; i++) {
			var it = items[i];
			rows += '<tr>'
				+ '<td><span class="zstock-d-dot zstock-d-dot--' + statusOf(it) + '"></span> ' + link(it.id, it.name) + '</td>'
				+ '<td>' + esc(it.sku || '') + '</td>'
				+ '<td>' + esc(it.category || '') + '</td>'
				+ '<td>' + (!it.counted && !(parseFloat(it.current_stock) > 0) ? 'not counted yet' : esc(amount(it.current_stock, it))) + '</td>'
				+ '<td>' + (parseFloat(it.reorder_point) || 0) + '</td>'
				+ '<td>' + (parseFloat(it.par_level) || 0) + '</td>'
				+ (cost ? '<td>' + (parseFloat(it.unit_cost) > 0 ? esc(money(it.unit_cost)) : '') + '</td>' : '')
				+ '</tr>';
		}
		box.innerHTML = '<table class="widefat striped"><thead><tr><th>Item</th><th>SKU</th><th>Category</th><th>Stock</th><th>Order at</th><th>Fill up to</th>' + (cost ? '<th>Cost each</th>' : '') + '</tr></thead><tbody>' + rows + '</tbody></table>';
	}

	/** An order's state as people say it. */
	function statusWord(s) {
		var words = { draft: 'Incoming', incoming: 'Incoming', partial: 'Part came', received: 'Received', approved: 'Received', rejected: 'Not ours' };
		return has(words, s) ? words[s] : String(s || '');
	}

	/** The day of a stored time ("2026-03-04 09:00:00"), written the business's way. */
	function day(v) {
		var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(v || '')), lang = (window.zdzData || {}).locale;
		if (!m || m[1] === '0000') { return ''; }
		try { return new Date(Date.UTC(+m[1], +m[2] - 1, +m[3])).toLocaleDateString(lang || undefined, { timeZone: 'UTC', year: 'numeric', month: '2-digit', day: '2-digit' }); } catch (e) { return m[0]; }
	}

	function renderOrders(orders) {
		var box = root.querySelector('[data-d="orders"]');
		if (!orders.length) { box.innerHTML = '<p class="description">No recent orders.</p>'; return; }
		var rows = '', total = orders.some(function (o) { return has(o, 'total'); });
		for (var i = 0; i < orders.length; i++) {
			var o = orders[i];
			rows += '<tr><td>' + esc(o.supplier_name || '') + '</td><td>' + esc(o.invoice_number || '') + '</td><td>' + esc(statusWord(o.status)) + '</td>' + (total ? '<td>' + (parseFloat(o.total) ? esc(money(o.total)) : '') + '</td>' : '') + '<td>' + esc(day(o.created_at)) + '</td></tr>';
		}
		box.innerHTML = '<table class="widefat striped"><thead><tr><th>Supplier</th><th>Invoice</th><th>Status</th>' + (total ? '<th>Total</th>' : '') + '<th>Created</th></tr></thead><tbody>' + rows + '</tbody></table>';
	}

	/* ---- One item: its levels, a change by hand, its log ---- */

	/** What can be written by hand: how it is said => [ the kind, which way ]. A count is made in the app. */
	var CHANGES = [
		['WASTE', -1, 'Waste (takes away)'],
		['DAMAGE', -1, 'Damaged (takes away)'],
		['RETURN', 1, 'Came back to the shelf (adds)'],
		['RETURN', -1, 'Sent back to the supplier (takes away)'],
		['TRANSFER', -1, 'Moved to another place (takes away)'],
		['TRANSFER', 1, 'Came from another place (adds)'],
		['MANUAL_ADJUST', 1, 'Correction: more than Stock says (adds)'],
		['MANUAL_ADJUST', -1, 'Correction: fewer than Stock says (takes away)']
	];

	function sheet() { return root.querySelector('[data-d="item"]'); }
	/** Is something typed in the sheet and not saved? */
	function typed() {
		return Array.prototype.some.call(sheet().querySelectorAll('input'), function (b) { return b.value.trim() !== (b.getAttribute('data-was') || ''); });
	}
	function mayLeave() { return !OPEN || !typed() || window.confirm('What you typed here is not saved. Leave it?'); }
	function closeItem() { OPEN = ''; TURN++; sheet().hidden = true; sheet().innerHTML = ''; }

	function openItem(id) {
		if (!id || !mayLeave()) { return; }
		var box = sheet(), turn = ++TURN;
		OPEN = id;
		box.hidden = false;
		box.innerHTML = '<p class="description">Loading…</p>';
		if (box.scrollIntoView) { box.scrollIntoView({ block: 'start' }); }
		ajax('zstock_get_item_detail', { item_id: id }).then(function (res) {
			if (turn !== TURN) { return; }
			if (!res || !res.success) { closeItem(); say((res && res.data && res.data.message) || 'The item could not be opened.', true); return; }
			drawItem(res.data);
		}).catch(function () { if (turn === TURN) { closeItem(); say('Could not reach the server.', true); } });
	}

	function level(key, label, l) {
		var v = l && l.own !== null && l.own !== undefined ? num(l.own) : '', cat = num(l && l.catalog);
		return '<label>' + label + '<input type="number" min="0" step="any" inputmode="decimal" data-level="' + key + '" data-was="' + esc(v) + '" value="' + esc(v) + '" placeholder="' + esc(cat) + '"></label>';
	}

	function drawItem(d) {
		var it = d.item, box = sheet(), html = '';
		html += '<div class="zstock-d-item-head"><h2 tabindex="-1">' + esc(it.name) + '</h2><button type="button" class="button" data-i="close">Close</button></div>'
			+ '<p data-i="now"></p>';
		if (DATA.canWrite) {
			html += '<div class="zstock-d-item-form">' + level('reorder_point', 'Order when down to', d.levels.reorder) + level('par_level', 'Fill up to', d.levels.par)
				+ '<button type="button" class="button button-primary" data-i="levels">Save levels</button></div>'
				+ '<p class="description">An empty box takes the number of the catalog (Zorderz → Item Engine), shown in gray. An item is called low once somebody has counted it.</p>'
				+ '<div class="zstock-d-item-form"><label class="zstock-d-wide">What happened<select data-i="kind">' + CHANGES.map(function (c, i) { return '<option value="' + i + '">' + c[2] + '</option>'; }).join('') + '</select></label>'
				+ '<label>How many<input type="number" min="0" step="any" inputmode="decimal" data-i="qty"></label>'
				+ '<label>Note<input type="text" maxlength="200" data-i="note"></label>'
				+ '<button type="button" class="button" data-i="change">Write it down</button></div>';
		}
		html += '<p data-i="said" role="status"></p><h3>The last changes</h3><div data-i="log"></div>';
		box.innerHTML = html;
		drawNow(it);
		drawLog(d.log || []);
		box.querySelector('[data-i="close"]').addEventListener('click', function () { if (mayLeave()) { closeItem(); } });
		if (DATA.canWrite) { bindItem(it.id, box); }
		var h = box.querySelector('h2');
		if (h && h.focus) { h.focus(); }
	}

	function drawNow(it) {
		sheet().querySelector('[data-i="now"]').textContent = (!it.counted && !(parseFloat(it.current_stock) > 0) ? 'Not counted yet' : amount(it.current_stock, it) + (it.counted ? '' : ' (not counted yet)'))
			+ (it.sku ? ' · ' + it.sku : '') + (parseFloat(it.unit_cost) > 0 ? ' · ' + money(it.unit_cost) + ' each' : '');
	}

	function drawLog(log) {
		var names = log.some(function (r) { return has(r, 'who'); });
		sheet().querySelector('[data-i="log"]').innerHTML = !log.length ? '<p class="description">Nothing has happened to this item yet.</p>'
			: '<table class="widefat striped"><thead><tr><th>When</th><th>What</th><th>Change</th>' + (names ? '<th>Who</th><th>For</th><th>Note</th>' : '') + '</tr></thead><tbody>'
			+ log.map(function (r) {
				return '<tr><td>' + esc(r.when) + '</td><td>' + esc(r.what) + '</td><td>' + (r.qty > 0 ? '+' : '') + num(r.qty) + '</td>'
					+ (names ? '<td>' + esc(r.who) + '</td><td>' + esc(r.label) + '</td><td>' + esc(r.notes) + '</td>' : '') + '</tr>';
			}).join('') + '</tbody></table>';
	}

	/** One line in the sheet: what was saved, or why not. */
	function tell(words, bad) {
		var out = sheet().querySelector('[data-i="said"]');
		if (out) { out.textContent = words; out.className = bad ? 'notice notice-error inline' : 'notice notice-success inline'; }
	}

	function bindItem(id, box) {
		var turn = TURN, busy = false, key = '', sent = '';
		/** Send, one at a time; an answer for an item that is no longer open is not shown. */
		function send(btn, action, data, ok) {
			if (busy) { return; }
			busy = true;
			btn.disabled = true;
			ajax(action, data).then(function (res) {
				busy = false;
				btn.disabled = false;
				if (turn === TURN) {
					if (!res || !res.success) { tell((res && res.data && res.data.message) || 'That could not be saved.', true); return; }
					ok(res.data);
				}
				if (res && res.success) { load(); }
			}).catch(function () { busy = false; btn.disabled = false; if (turn === TURN) { tell('No answer from the server. Press again: it is not written twice.', true); } });
		}
		box.querySelector('[data-i="levels"]').addEventListener('click', function () {
			var data = { item_id: id }, n = 0;
			box.querySelectorAll('[data-level]').forEach(function (b) {
				if (b.value.trim() !== (b.getAttribute('data-was') || '')) { data[b.getAttribute('data-level')] = b.value.trim(); n++; }
			});
			if (!n) { tell('Nothing was changed.', false); return; }
			send(this, 'zstock_set_policy', data, function (d) {
				[['reorder_point', d.levels.reorder], ['par_level', d.levels.par]].forEach(function (l) {
					var b = box.querySelector('[data-level="' + l[0] + '"]'), v = l[1].own === null ? '' : num(l[1].own);
					b.value = v;
					b.setAttribute('data-was', v);
				});
				drawNow(d.item);
				tell('Saved.', false);
			});
		});
		box.querySelector('[data-i="change"]').addEventListener('click', function () {
			var c = CHANGES[parseInt(box.querySelector('[data-i="kind"]').value, 10) || 0], q = parseFloat(box.querySelector('[data-i="qty"]').value);
			if (!(q > 0)) { tell('Enter how many: more than 0.', true); return; }
			var note = box.querySelector('[data-i="note"]').value.trim(), same = [c[0], q * c[1], note].join('|');
			if (busy) { return; }
			if (same !== sent) { key = newKey(); sent = same; }   // the same words again are a retry of the same change
			send(this, 'zstock_manual_adjust', { item_id: id, type: c[0], quantity: String(q * c[1]), notes: note, form_key: key }, function () {
				sent = '';
				box.querySelector('[data-i="qty"]').value = '';
				box.querySelector('[data-i="note"]').value = '';
				tell('Written down.', false);
				ajax('zstock_get_item_detail', { item_id: id }).then(function (res) { if (turn === TURN && res && res.success) { drawNow(res.data.item); drawLog(res.data.log || []); } }).catch(function () { /* saved; the log is read again at the next opening */ });
			});
		});
	}

	/** A one-time key for a form: the same form sent again after no answer is the same change. */
	function newKey() {
		var out = '';
		for (var i = 0; i < 24; i++) { out += Math.floor(Math.random() * 16).toString(16); }
		return out;
	}

	function loadForecast() {
		var out = root.querySelector('[data-d="forecast-out"]');
		out.innerHTML = '<p class="description">Loading forecast…</p>';
		ajax('zstock_get_forecast', { lookback_days: 90, forecast_days: 30 }).then(function (res) {
			if (!res || !res.success) { out.innerHTML = ''; return; }
			var items = (res.data && res.data.items) || [];
			if (!items.length) { out.innerHTML = '<h2>Forecast</h2><p class="description">Not enough usage history yet.</p>'; return; }
			var rows = '';
			for (var i = 0; i < items.length; i++) {
				var it = items[i];
				rows += '<tr><td>' + esc(it.name) + '</td><td>' + it.avg_daily_usage + '</td><td>' + it.days_of_supply + '</td><td>' + it.recommended_order + '</td></tr>';
			}
			out.innerHTML = '<h2>Forecast (30 days)</h2><table class="widefat striped"><thead><tr><th>Item</th><th>Avg/day</th><th>Days of supply</th><th>Recommended order</th></tr></thead><tbody>' + rows + '</tbody></table>';
		});
	}

	function sync(btn) {
		btn.disabled = true;
		ajax('zstock_sync_consumption').then(function (res) {
			btn.disabled = false;
			say((res && res.data && res.data.message) || 'Sync failed. Please try again.', !(res && res.success));
			if (res && res.success) { load(); }
		}).catch(function () { btn.disabled = false; say('Sync failed. Please try again.', true); });
	}

	/** One line under the buttons: what the last read of billed jobs did, or why it could not. */
	function say(words, bad) {
		var out = root.querySelector('[data-d="said"]');
		out.textContent = words;
		out.className = bad ? 'notice notice-error inline' : 'notice notice-success inline';
	}

	function esc(str) {
		if (str === null || str === undefined) { return ''; }
		var d = document.createElement('div');
		d.appendChild(document.createTextNode(String(str)));
		return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
	}
})();
