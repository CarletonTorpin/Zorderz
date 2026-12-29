/* Team Roles — the company's vehicles and trailers on the app's page (window.ZROVehicles; app.js draws the page around it).
   Three places, each from what the server sent:
     rowsHtml()      on one person's page: what they may take and why; for the admin tier Can / Can't / By the rule
     openCompany()   the admin tier's list: add, rename, measure, assign, take off the list; and the ability that decides
                     who may take a vehicle nobody marked them for
     openTest()      for an account in Privacy View: the company's list to look at, and test vehicles of its own
   Lengths are kept in feet and shown and typed in the business's own units. Who may see or change what is the server's
   decision; the builders below are plain functions of their input, so they can be tested without a page.
   T('a sentence') says it in the site's language where the site has one (window.zroWords, from zro_vehicle_words()); H(…)
   is the same, escaped for markup. */
(function (w) {
	'use strict';

	/** A sentence in the site's language, its blanks filled in: %s, or %1$s and %2$s. */
	function T(text) {
		var own = (w.zroWords || {})[text], given = arguments, n = 0;
		return (typeof own === 'string' && own !== '' ? own : text).replace(/%(?:(\d)\$)?s/g, function (m, at) {
			var v = given[at ? +at : ++n];
			return v === null || v === undefined ? '' : String(v);
		});
	}
	/** The same as markup: everything in it is escaped. */
	function H() { return esc(T.apply(null, arguments)); }

	var FT_TO_M = 0.3048;
	var MAX_FT = 80;
	var LEVELS = [['can', T('Can'), '✓'], ['cannot', T('Can’t'), '✕'], ['unset', T('By the rule'), '']];

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
	}

	/* ------------------------------------------------------------------ what was sent */

	function box(data) { return (data && data.vehicles) || {}; }
	function list(data) { return box(data).list || []; }
	function find(rows, key) { for (var i = 0; i < rows.length; i++) { if (rows[i].key === key) { return rows[i]; } } return null; }
	function kindsOf(data) { return box(data).kinds || { truck: T('Truck'), van: T('Van'), car: T('Car'), trailer: T('Trailer') }; }
	/** The ability that decides when there is no mark: { key, label, add }. */
	function general(data) { return box(data).general || { key: '', label: '', add: '' }; }
	function mayOf(data, pid) { var m = box(data).may; return (m && m[pid]) || null; }

	/** Put one person's answers, or one answer of theirs, into what was sent. */
	function setMay(data, pid, answers) {
		var b = box(data);
		if (!b.may || Array.isArray(b.may)) { b.may = {}; }
		b.may[pid] = Object.assign({}, b.may[pid] || {}, answers);
	}

	/* ------------------------------------------------------------------ lengths */

	/** Feet as the business writes them in the length box: 20 -> "20", or "6.1" in meters. Not known: "". */
	function shown(ft, metric) {
		var n = Number(ft);
		if (!ft || !isFinite(n) || n <= 0) { return ''; }
		return String(Math.round((metric ? n * FT_TO_M : n) * 10) / 10);
	}

	/** What was typed in the length box, in feet for the server. Empty stays empty; anything that is no number goes as typed, for the server to refuse. */
	function toFeet(typed, metric) {
		var t = String(typed == null ? '' : typed).trim();
		if (t === '' || !isFinite(Number(t))) { return t; }
		return metric ? String(Math.round(Number(t) / FT_TO_M * 100) / 100) : t;
	}

	/* ------------------------------------------------------------------ one person's page */

	/** The rule in words, with the name of the ability that decides. */
	function ruleText(data) {
		var g = general(data).label;
		return g ? H('Owners and administrators may take any. One assigned to someone is theirs alone. Otherwise a mark here decides, and with no mark, “%s” does.', g)
			: H('Owners and administrators may take any. One assigned to someone is theirs alone. Otherwise a mark here decides. With no mark, nobody else may take it.');
	}

	/**
	 * One person's vehicles. person: { id, cells }; canEdit: the admin tier's switches. '' when there is no vehicle, and
	 * when the server sent no answers for this person: a crew lead on a member's page gets no section rather than a row
	 * of wrong answers.
	 */
	function rowsHtml(data, person, canEdit) {
		var may = mayOf(data, person.id);
		if (!list(data).length || !may) { return ''; }
		return '<section class="zro-group zro-vehicles" aria-label="' + H('Vehicles and trailers') + '"><h3 class="zro-group-title">' + H('Vehicles and trailers') + '</h3>'
			+ '<p class="zro-help zro-vehicles-rule">' + ruleText(data) + '</p>'
			+ list(data).map(function (v) {
				var a = may[v.key] || { can: false, why: '' };
				var cell = (person.cells && person.cells[v.cell]) || null;
				var level = cell ? cell.level : 'unset';
				var side = canEdit
					? '<div class="zro-seg" role="group" aria-label="' + esc(v.name) + '">' + LEVELS.map(function (L) {
						return '<button type="button" class="is-' + L[0] + '" data-vset="' + L[0] + '" data-v="' + esc(v.key) + '" aria-pressed="' + (level === L[0]) + '">' + (L[2] ? '<span aria-hidden="true">' + L[2] + '</span> ' : '') + esc(L[1]) + '</button>';
					}).join('') + '</div>'
					: '<span class="zro-mark zdz-pair zro-mark--' + (a.can ? 'can' : 'cannot') + '"><span class="zro-glyph" aria-hidden="true">' + (a.can ? '✓' : '✕') + '</span><span>' + (a.can ? H('May take it') : H('May not')) + '</span></span>';
				return '<div class="zro-row" data-vrow="' + esc(v.key) + '"><div class="zro-row-main"><span class="zro-row-label">' + esc(nameOf(v)) + '</span>'
					+ '<span class="zro-row-sub">' + esc((canEdit ? (a.can ? T('May take it.') : T('May not take it.')) + ' ' : '') + (a.why || '')) + '</span></div><div class="zro-row-side">' + side + '</div></div>';
			}).join('') + '</section>';
	}

	function nameOf(v) { var n = v.name + (v.brand ? ' · ' + v.brand : ''); return v.on ? n : T('%s (off the list)', n); }

	/* ------------------------------------------------------------------ the lists */

	function itemHtml(v, who, buttons) {
		return '<li class="' + (v.on ? '' : 'is-retired') + '"><span class="zro-ab-name">' + esc(v.on ? v.name : T('%s (off)', v.name))
			+ '<small>' + esc([v.kind_label, v.brand, v.length, who].filter(function (x) { return !!x; }).join(' · ')) + '</small></span>' + (buttons || '') + '</li>';
	}

	function button(attr, key, label, name) {
		return '<button type="button" class="zdz-btn zdz-btn--secondary zdz-btn--sm" ' + attr + '="' + esc(key) + '" aria-label="' + esc(label + ' ' + name) + '">' + esc(label) + '</button>';
	}

	function options(map, chosen) {
		return Object.keys(map).map(function (k) { return '<option value="' + esc(k) + '"' + (String(k) === String(chosen) ? ' selected' : '') + '>' + esc(map[k]) + '</option>'; }).join('');
	}

	/** The boxes for one vehicle. v: the one to change, or null; id: what the boxes' ids start with; o: { data, metric, test }. */
	function formHtml(v, id, o) {
		var kinds = kindsOf(o.data);
		if (v && !kinds[v.kind]) { // a kind the site no longer offers stays this vehicle's until someone chooses another
			kinds = Object.assign({}, kinds);
			kinds[v.kind] = v.kind_label;
		}
		var h = '<label for="' + id + '-kind">' + H('Kind') + '</label><select id="' + id + '-kind">' + options(kinds, v ? v.kind : 'trailer') + '</select>';
		h += o.test
			? '<label for="' + id + '-name">' + H('Name (“%s” always comes first)', o.data.test_mark || '') + '</label><input type="text" id="' + id + '-name" maxlength="32" value="' + esc(v ? v.bare : '') + '" placeholder="' + H('For example: big trailer') + '">'
			: '<label for="' + id + '-name">' + H('Name') + '</label><input type="text" id="' + id + '-name" maxlength="40" value="' + esc(v ? v.name : '') + '" placeholder="' + H('For example: White truck') + '">'
				+ '<label for="' + id + '-brand">' + H('Name painted on it') + '</label><input type="text" id="' + id + '-brand" maxlength="40" value="' + esc(v ? v.brand : '') + '" placeholder="' + H('Leave empty for none') + '">';
		h += '<div data-lenwrap><label for="' + id + '-len">' + (o.metric ? H('Length with the tongue, in meters') : H('Length with the tongue, in feet')) + '</label><input type="number" inputmode="decimal" min="0" max="' + shown(MAX_FT, o.metric) + '" step="0.1" id="' + id + '-len" value="' + esc(v ? shown(v.length_ft, o.metric) : '') + '" placeholder="' + H('Not known') + '"></div>';
		if (!o.test) {
			var people = o.data.people || [];
			var to = v ? +v.assigned_to : 0;
			// someone it is assigned to who is not on the page stays chosen until an administrator chooses again
			var gone = to && !people.some(function (p) { return +p.id === to; });
			h += '<label for="' + id + '-who">' + H('Assigned to') + '</label><select id="' + id + '-who"><option value="0">' + H('Nobody (anyone allowed may take it)') + '</option>'
				+ (gone ? '<option value="' + to + '" selected>' + H('%s (not on the team now)', v.assigned_name || T('Someone')) + '</option>' : '')
				+ people.map(function (p) { return '<option value="' + (+p.id) + '"' + (+p.id === to ? ' selected' : '') + '>' + esc(p.name) + '</option>'; }).join('') + '</select>';
		}
		return h + '<label class="zro-check"><input type="checkbox" id="' + id + '-on"' + (!v || v.on ? ' checked' : '') + '> ' + (o.test ? H('In use (off: the Route Planner does not offer it)') : H('On the list (off: nobody may take it)')) + '</label>';
	}

	/** What the boxes hold, as the server takes it. get( name ): the box's value, or true/false for the tick box. */
	function readForm(get, o) {
		var out = { kind: get('kind'), name: String(get('name')).trim(), length_ft: get('kind') === 'trailer' ? toFeet(get('len'), o.metric) : '', on: get('on') ? 1 : 0 };
		if (!o.test) {
			out.brand = String(get('brand')).trim();
			out.assigned_to = get('who');
		}
		return out;
	}

	/** The choices for the ability that decides: none, one of the abilities in use, or add one. */
	function ruleOptions(data) {
		var g = general(data);
		var own = (data.abilities || []).filter(function (a) { return a.group !== 'item' && !a.retired && !(a.merged && a.merged.length); });
		var there = own.some(function (a) { return String(a.label).toLowerCase() === String(g.add || '').toLowerCase(); });
		return '<option value=""' + (g.key ? '' : ' selected') + '>' + H('Only people marked Can for it') + '</option>'
			+ own.map(function (a) { return '<option value="' + esc(a.key) + '"' + (a.key === g.key ? ' selected' : '') + '>' + H('Anyone marked Can for “%s”', a.label) + '</option>'; }).join('')
			+ (g.add && !there ? '<option value="+">' + H('Add the ability “%s” and use it', g.add) + '</option>' : '');
	}

	/** The admin tier's list, the ability that decides, and the boxes to add one. */
	function companyHtml(data, metric) {
		var rows = list(data);
		return '<p class="zro-help">' + H('Assigned to someone: only they and the administrators may take it, even while they are learning; marks on their page do not apply to it. Not assigned: a mark on a person’s page decides. Names can change any time; marks and history stay.') + '</p>'
			+ (rows.length ? '<ul class="zro-ab-list">' + rows.map(function (v) {
				return itemHtml(v, v.assigned_to ? T('assigned to %s', v.assigned_name) : T('not assigned'), button('data-vedit', v.key, T('Edit'), v.name));
			}).join('') + '</ul>' : '<p class="zro-muted">' + H('None yet. Add the first one below.') + '</p>')
			+ '<label for="zro-v-rule">' + H('Who may take one that is not assigned, with no mark of their own') + '</label><select id="zro-v-rule">' + ruleOptions(data) + '</select>'
			+ '<h3 class="zro-ab-group">' + H('Add a vehicle or trailer') + '</h3>' + formHtml(null, 'zro-v-new', { data: data, metric: metric })
			+ '<p><button type="button" class="zdz-btn zdz-btn--primary" data-vadd>' + H('Add') + '</button></p>';
	}

	/** For an account in Privacy View: the company's list to look at, and its own test vehicles. */
	function testHtml(data, metric) {
		var own = data.test_vehicles || [];
		var max = data.test_max || 5;
		var who = { yours: T('assigned to you'), someone: T('assigned to someone') };
		return '<p class="zro-help">' + H('Privacy View: the company’s list is to look at, and whoever has a vehicle is “someone”. Below are your own test vehicles. Nobody on the team sees them, and the Route Planner offers you the trailers among them for test records.') + '</p>'
			+ (list(data).length ? '<ul class="zro-ab-list">' + list(data).map(function (v) { return itemHtml(v, who[v.assigned] || T('not assigned'), ''); }).join('') + '</ul>' : '<p class="zro-muted">' + H('The company has no vehicles on the list.') + '</p>')
			+ '<h3 class="zro-ab-group">' + H('Your test vehicles') + '</h3>'
			+ (own.length ? '<ul class="zro-ab-list">' + own.map(function (v) {
				return itemHtml(v, '', button('data-tedit', v.key, T('Edit'), v.name) + button('data-tdel', v.key, T('Remove'), v.name));
			}).join('') + '</ul>' : '<p class="zro-muted">' + H('None yet.') + '</p>')
			+ (own.length < max
				? '<h3 class="zro-ab-group">' + H('Add a test vehicle') + '</h3>' + formHtml(null, 'zro-pv-new', { data: data, metric: metric, test: true }) + '<p><button type="button" class="zdz-btn zdz-btn--primary" data-tadd>' + H('Add') + '</button></p>'
				: '<p class="zro-help">' + H('You have %s test vehicles, the most there can be. Remove one to add another.', max) + '</p>');
	}

	/* ------------------------------------------------------------------ requests of an account in Privacy View */

	var PV_ACTIONS = { grid: 'zro_pv_grid', 'pv-vehicle': 'zro_pv_vehicle', 'pv-vehicle-remove': 'zro_pv_vehicle_remove' };

	/**
	 * The one request a path stands for, with only the fields the server takes for it: { action, nonce, ... }. Null for any
	 * other path, so nothing else is ever sent. config: { nonce, fields: { action: [ field, ... ] } }.
	 */
	function pvRequest(config, path, body) {
		var action = Object.prototype.hasOwnProperty.call(PV_ACTIONS, path) ? PV_ACTIONS[path] : '';
		if (!action) { return null; }
		var allowed = (config.fields && config.fields[action]) || [];
		var out = { action: action, nonce: config.nonce || '' };
		Object.keys(body || {}).forEach(function (k) {
			var v = body[k];
			if (allowed.indexOf(k) !== -1 && v != null && typeof v !== 'object') { out[k] = String(v); }
		});
		return out;
	}

	/* ------------------------------------------------------------------ the two sheets */

	/** ctx: { kit, api( path, opts ), data() } and what to do when the sheet closes, done(). */
	function sheetFor(ctx) {
		var body = document.createElement('div');
		body.className = 'zro-form';
		var sheet = ctx.kit.sheet({ title: T('Vehicles and trailers'), body: body, actions: [{ label: T('Done') }], onClose: ctx.done });
		return {
			body: body,
			metric: !!(ctx.kit.units && ctx.kit.units() === 'metric'),
			status: function (m, k) { sheet.status(m, k); },
			/** Reads the boxes whose ids start with this. */
			read: function (id, o) {
				return readForm(function (n) { var e = body.querySelector('#' + id + '-' + n); return e ? (e.type === 'checkbox' ? e.checked : e.value) : ''; }, o);
			},
			/** A length only for a trailer. */
			follow: function (id) {
				var kind = body.querySelector('#' + id + '-kind');
				var len = body.querySelector('[data-lenwrap]');
				var f = function () { len.hidden = kind.value !== 'trailer'; };
				kind.addEventListener('change', f);
				f();
			},
			on: function (sel, ev, f) { Array.prototype.forEach.call(body.querySelectorAll(sel), function (b) { b.addEventListener(ev, function () { f(b); }); }); },
			/** Send with the button busy; then( reply ) redraws, and focus lands on what the person was at. Gives whether it went through. */
			send: function (btn, path, data, then, back) {
				sheet.status('', '');
				return ctx.kit.busy(btn, function () { return ctx.api(path, { method: 'POST', body: data }); }).then(function (r) {
					then(r);
					var to = back && body.querySelector(back);
					if (to && to.focus) { to.focus({ preventScroll: true }); }
					sheet.status(r.message || T('Saved.'), 'success');
					return true;
				}).catch(function (e) { sheet.status(e.message, 'error'); return false; });
			}
		};
	}

	function openCompany(ctx) {
		var s = sheetFor(ctx);
		var o = function () { return { data: ctx.data(), metric: s.metric }; };
		function took(r) {
			ctx.data().vehicles = r.vehicles;
			if (r.abilities) { ctx.data().abilities = r.abilities; }
			render();
		}
		function render() {
			s.body.innerHTML = companyHtml(ctx.data(), s.metric);
			s.follow('zro-v-new');
			s.on('[data-vadd]', 'click', function (b) {
				var d = s.read('zro-v-new', o());
				if (!d.name) { s.status(T('Give it a name.'), 'error'); return; }
				s.send(b, 'vehicle', d, took, '#zro-v-new-name');
			});
			s.on('[data-vedit]', 'click', function (b) { edit(b.getAttribute('data-vedit')); });
			s.on('#zro-v-rule', 'change', function (sel) {
				s.send(null, 'vehicle/rule', { ability: sel.value }, took, '#zro-v-rule').then(function (ok) {
					if (!ok) { sel.value = general(ctx.data()).key; } // back to the one that is in force
				});
			});
		}
		function edit(key) {
			var v = find(list(ctx.data()), key);
			if (!v) { return; }
			s.status('', '');
			s.body.innerHTML = formHtml(v, 'zro-v-ed', o()) + '<p class="zro-help">' + H('Key: %s (never changes).', v.key) + '</p>'
				+ '<p><button type="button" class="zdz-btn zdz-btn--primary" data-vsave>' + H('Save') + '</button> <button type="button" class="zdz-btn zdz-btn--secondary" data-vback>' + H('Back') + '</button></p>';
			s.follow('zro-v-ed');
			s.on('[data-vback]', 'click', render);
			s.on('[data-vsave]', 'click', function (b) {
				var d = s.read('zro-v-ed', o());
				d.key = key;
				s.send(b, 'vehicle', d, took, '[data-vedit="' + key + '"]');
			});
		}
		render();
	}

	function openTest(ctx) {
		var s = sheetFor(ctx);
		var o = function () { return { data: ctx.data(), metric: s.metric, test: true }; };
		function took(r) { ctx.data().test_vehicles = r.test_vehicles || []; render(); }
		function render() {
			s.body.innerHTML = testHtml(ctx.data(), s.metric);
			if (s.body.querySelector('[data-tadd]')) { s.follow('zro-pv-new'); }
			s.on('[data-tadd]', 'click', function (b) { s.send(b, 'pv-vehicle', s.read('zro-pv-new', o()), took, '#zro-pv-new-name'); });
			s.on('[data-tedit]', 'click', function (b) { edit(b.getAttribute('data-tedit')); });
			s.on('[data-tdel]', 'click', function (b) { s.send(b, 'pv-vehicle-remove', { vehicle: b.getAttribute('data-tdel') }, took, '#zro-pv-new-name'); });
		}
		function edit(key) {
			var v = find(ctx.data().test_vehicles || [], key);
			if (!v) { return; }
			s.status('', '');
			s.body.innerHTML = formHtml(v, 'zro-pv-ed', o()) + '<p><button type="button" class="zdz-btn zdz-btn--primary" data-tsave>' + H('Save') + '</button> <button type="button" class="zdz-btn zdz-btn--secondary" data-tback>' + H('Back') + '</button></p>';
			s.follow('zro-pv-ed');
			s.on('[data-tback]', 'click', render);
			s.on('[data-tsave]', 'click', function (b) {
				var d = s.read('zro-pv-ed', o());
				d.vehicle = key;
				s.send(b, 'pv-vehicle', d, took, '[data-tedit="' + key + '"]');
			});
		}
		render();
	}

	w.ZROVehicles = {
		list: list, find: find, general: general, setMay: setMay,
		shown: shown, toFeet: toFeet,
		rowsHtml: rowsHtml, formHtml: formHtml, readForm: readForm, ruleOptions: ruleOptions, companyHtml: companyHtml, testHtml: testHtml,
		pvRequest: pvRequest,
		openCompany: openCompany, openTest: openTest
	};
}(window));
