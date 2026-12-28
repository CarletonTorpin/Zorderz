/**
 * Zorderz Jobs - the people on an opened Project: for each step who is confirmed, or who is suggested and why, with Confirm,
 * somebody else, Clear and Message; and the customer first, for those who may reach them (part-reach.js).
 *
 * A part of the Projects hub (projects.js, PARTS) that takes the place of its plain list of names, which stays when the
 * server did not send this one. The server decides who is suggested, who may confirm and who may be messaged
 * (ZJOB_Project_People), and checks every press again.
 *
 * AN ANSWER THAT COMES LATE never lands on another Project: it is drawn only while the same one is open. While a press is
 * on its way the block says so (data-busy), so the Project is not drawn again under it and nothing is sent twice.
 *
 * @package Zorderz\Jobs
 */
(function () {
	'use strict';

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
	}
	function cfg() { return window.zjobProjects || {}; }
	/* A word in the person's language, else the plain one; what is given takes the places of %s, or of %1$s and %2$s. */
	function word(key, plain, a, b) {
		var w = cfg().words || {};
		var s = typeof w[key] === 'string' && w[key] !== '' ? w[key] : plain;
		return a === undefined ? s : s.replace(/%1\$s|%s/, String(a)).replace('%2$s', String(b === undefined ? '' : b));
	}
	function post(action, data) {
		var body = new URLSearchParams();
		body.append('action', action);
		body.append('nonce', cfg().nonce || '');
		Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
		var bad = { success: false, data: { message: word('didNotWork', 'That did not work. Try again.') } };
		return fetch(cfg().ajaxurl, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) { return r.json().catch(function () { return bad; }); }).catch(function () { return bad; });
	}
	function says(res) { return (res && res.data && res.data.message) || word('didNotWork', 'That did not work. Try again.'); }

	/* ---- drawing ---------------------------------------------------------------------------------------------- */

	function name(x) { return x.name || word('someone', 'Someone'); }
	function level(x) {
		var t = { can: word('levelCan', 'Can'), learning: word('levelLearning', 'Learning') }[x.level];
		return t ? ' <span class="zprj-chip">' + esc(t) + '</span>' : '';
	}
	function messageBtn(x) {
		return x.can_message ? '<button type="button" class="zprj-btn zprj-btn-ghost" data-person-msg="' + parseInt(x.user_id, 10) + '" aria-label="' + esc(word('messageName', 'Message %s in Messages', name(x))) + '">' + esc(word('message', 'Message')) + '</button>' : '';
	}
	function option(x) { return '<option value="' + parseInt(x.user_id, 10) + '">' + esc(name(x) + (x.why && x.why.length ? ': ' + x.why[0] : '')) + '</option>'; }
	function group(label, list) { return list.length ? '<optgroup label="' + esc(label) + '">' + list.map(option).join('') + '</optgroup>' : ''; }

	/* The choices of a step, in groups; `known` are the people already named on the row. */
	function choices(r, everyone, known, ter) {
		var left = function (list) { return (list || []).filter(function (x) { if (known[x.user_id]) { return false; } known[x.user_id] = 1; return true; }); };
		var first = left(ter), usual = left(r.candidates);
		var rest = left((everyone || []).filter(function (x) { return r.role !== 'seller' || x.seller; }));
		var html = group(word('terOthers', 'Territories: can do it too'), first);
		if (r.used_roles) {
			html += [['can', 'rolesCan', 'Can (Team Roles)'], ['learning', 'rolesLearning', 'Learning (Team Roles)'], ['', 'rolesNone', 'Not marked in Team Roles']].map(function (g) {
				return group(word(g[1], g[2]), usual.filter(function (x) { return (x.level || '') === g[0]; }));
			}).join('');
		} else {
			html += first.length || rest.length ? group(word('alsoSuggested', 'Also suggested'), usual) : usual.map(option).join('');
		}
		return html + group(word('everyoneElse', 'Everyone else'), rest);
	}
	function picker(r, label, html) {
		return html ? '<select class="zprj-via zprj-person-pick" aria-label="' + esc(label + ' (' + r.label + ')') + '"><option value="">' + esc(label) + '\u2026</option>' + html + '</select>' : '';
	}

	/* Territories named somebody: Yes, or Another, which opens the others. */
	function suggested(r, everyone) {
		var t = r.territories, known = {};
		known[t.user_id] = 1;
		var more = choices(r, everyone, known, t.others);
		return '<span class="zprj-person-who">' + esc(word('terSuggests', 'Territories suggests:')) + ' <strong>' + esc(name(t)) + '</strong></span>' +
			(t.why ? '<span class="zprj-meta">' + esc(t.why) + '</span>' : '') +
			(t.can_open ? '' : '<span class="zprj-why">' + esc(word('terClosed', '%s cannot open this project yet, so Yes is not offered. Give them a job or a visit on it, or pick another.', name(t))) + '</span>') +
			'<div class="zprj-actions">' + (t.can_open ? '<button type="button" class="zprj-btn zprj-btn-primary" data-person-set="' + parseInt(t.user_id, 10) + '">' + esc(word('terYes', 'Yes')) + '</button>' : '') +
			'<button type="button" class="zprj-btn" data-person-other aria-expanded="false">' + esc(word('terAnother', 'Another')) + '</button></div>' +
			'<div class="zprj-actions" data-person-others hidden>' + (picker(r, word('someoneElse', 'Someone else'), more) || '<span class="zprj-meta">' + esc(word('noOther', 'Nobody else is suggested yet.')) + '</span>') + '</div>';
	}

	/* Why somebody is suggested; what the step is called already stands over it. */
	function why(x, label) {
		var says = (x.why || []).filter(function (w) { return String(w).toLowerCase() !== String(label).toLowerCase(); }).join(' \u00b7 ');
		return says ? '<span class="zprj-meta">' + esc(says) + '</span>' : '';
	}

	function step(r, everyone) {
		var c = r.confirmed, top = (r.candidates || [])[0] || null, known = {}, who = c || top;
		var html = '<div class="zprj-person" data-role="' + esc(r.role) + '"><span class="zprj-person-step">' + esc(r.label) + '</span>';
		if (r.territories && !c && r.can_confirm) { return html + suggested(r, everyone) + '</div>'; }
		if (c) {
			html += '<span class="zprj-person-who"><strong>' + esc(name(c)) + '</strong></span>' +
				(c.by ? '<span class="zprj-meta">' + esc(word('confirmedBy', 'Confirmed by %1$s, %2$s', c.by, c.when)) + '</span>' : '') +
				(c.able === false ? '<span class="zprj-why">' + esc(word('cannotNow', 'Can no longer do this. The step goes to the usual people until somebody else is confirmed.')) + '</span>' : '');
		} else if (top) {
			html += '<span class="zprj-person-who">' + esc(word('suggested', 'Suggested:')) + ' <strong>' + esc(name(top)) + '</strong>' + level(top) + '</span>' + why(top, r.label) +
				(r.can_confirm && top.can_open === false ? '<span class="zprj-why">' + esc(word('topClosed', '%s cannot open this project yet. Give them a job or a visit on it first, or pick another.', name(top))) + '</span>' : '');
		} else {
			html += '<span class="zprj-meta">' + esc(word('noneSuggested', 'Nobody suggested yet.')) + '</span>';
		}
		if (who) { known[who.user_id] = 1; }
		var acts = '';
		if (r.can_confirm) {
			if (!c && top && top.can_open !== false) { acts += '<button type="button" class="zprj-btn zprj-btn-primary" data-person-set="' + parseInt(top.user_id, 10) + '">' + '<span aria-hidden="true">' + esc(word('confirm', 'Confirm')) + '</span><span class="zprj-sr">' + esc(word('confirmName', 'Confirm %s', name(top))) + '</span></button>'; }
			acts += picker(r, r.role === 'orderer' ? word('handOrdering', 'Hand the ordering to') : (c ? word('changeTo', 'Change to') : word('someoneElse', 'Someone else')), choices(r, everyone, known, []));
			if (c) { acts += '<button type="button" class="zprj-btn zprj-btn-ghost" data-person-set="0">' + esc(word('clearPerson', 'Clear')) + '</button>'; }
		}
		if (who) { acts += messageBtn(who); }
		return html + (acts ? '<div class="zprj-actions">' + acts + '</div>' : '') + '</div>';
	}

	function html(d) {
		var pp = (d.parts || {}).people || {};
		var reach = window.ZJOBReach && window.ZJOBReach.row ? window.ZJOBReach.row(d) : '';
		return '<h4>' + esc(word('people', 'People')) + '</h4>' + reach + (pp.roles || []).map(function (r) { return step(r, pp.everyone); }).join('') +
			'<p class="zprj-person-msg" data-people-msg role="status" aria-live="polite"></p>';
	}

	/* ---- pressing --------------------------------------------------------------------------------------------- */

	var here = null; // { sec, pid, data }: the People block drawn last

	/* Is this the Project a press was made on, still open? */
	function still(h) { return here === h && document.contains(h.sec); }
	function say(h, t, bad) {
		var m = h.sec.querySelector('[data-people-msg]');
		if (m) { m.textContent = t || ''; m.classList.toggle('is-bad', !!bad); }
	}
	function busy(h, on) {
		if (on) { h.sec.setAttribute('data-busy', '1'); } else { h.sec.removeAttribute('data-busy'); }
		Array.prototype.forEach.call(h.sec.querySelectorAll('[data-person-set], .zprj-person-pick, [data-person-msg]'), function (b) { b.disabled = on; });
	}
	function draw(h) {
		h.sec.innerHTML = html(h.data);
		if (window.ZJOBReach && window.ZJOBReach.wire) { window.ZJOBReach.wire(h.sec, h.pid); }
	}

	function set(h, role, uid) {
		if (h.sec.hasAttribute('data-busy')) { return; } // a press is on its way already
		busy(h, true);
		say(h, word('savingPerson', 'Saving') + '\u2026');
		post('zjob_project_person', { project_id: h.pid, role: role, user_id: uid }).then(function (res) {
			if (!still(h)) { return; }
			busy(h, false);
			if (!res || !res.success || !res.data || !res.data.people) { say(h, says(res), true); return; }
			h.data.parts.people = res.data.people;
			draw(h);
			say(h, uid ? word('personSaved', 'Saved.') : word('personCleared', 'Cleared.'));
			var m = h.sec.querySelector('[data-people-msg]'); // what was pressed is gone: the keyboard goes to what came of it
			m.setAttribute('tabindex', '-1');
			try { m.focus({ preventScroll: true }); } catch (e) { m.focus(); }
		});
	}

	function message(h, uid) {
		if (h.sec.hasAttribute('data-busy')) { return; }
		busy(h, true);
		say(h, word('openingMsg', 'Opening Messages') + '\u2026');
		post('zjob_people_message', { project_id: h.pid, user_id: uid }).then(function (res) {
			if (!still(h)) { return; }
			busy(h, false);
			var url = String((res && res.success && res.data && res.data.url) || '');
			if (!/^(?:https?:\/\/|\/(?!\/))/i.test(url)) { say(h, says(res), true); return; }
			say(h, '');
			window.location.assign(url);
		});
	}

	function wire(h) {
		h.sec.addEventListener('click', function (ev) {
			var t = ev.target.closest ? ev.target.closest('[data-person-set], [data-person-other], [data-person-msg]') : null;
			if (!t || t.disabled) { return; }
			ev.stopPropagation();
			var row = t.closest('.zprj-person');
			if (t.hasAttribute('data-person-other')) {
				var box = row.querySelector('[data-person-others]');
				box.hidden = !box.hidden;
				t.setAttribute('aria-expanded', box.hidden ? 'false' : 'true');
				var sel = !box.hidden && box.querySelector('select');
				if (sel) { sel.focus(); }
				return;
			}
			if (t.hasAttribute('data-person-msg')) { message(h, t.getAttribute('data-person-msg')); return; }
			set(h, row.getAttribute('data-role'), parseInt(t.getAttribute('data-person-set'), 10) || 0);
		});
		h.sec.addEventListener('change', function (ev) {
			var sel = ev.target;
			if (sel && sel.classList && sel.classList.contains('zprj-person-pick') && parseInt(sel.value, 10) > 0) { set(h, sel.closest('.zprj-person').getAttribute('data-role'), parseInt(sel.value, 10)); }
		});
	}

	(window.zjobProjectParts = window.zjobProjectParts || []).push({
		name: 'people',
		place: 'people',
		instead: 'people',
		html: function (pp, ctx) {
			return (pp.roles || []).length ? '<section class="zprj-sec zprj-people">' + html(ctx.d) + '</section>' : '';
		},
		mount: function (el, pp, ctx) {
			here = { sec: el.querySelector('.zprj-people'), pid: String(ctx.id), data: ctx.d };
			if (window.ZJOBReach && window.ZJOBReach.wire) { window.ZJOBReach.wire(here.sec, here.pid); }
			wire(here);
		}
	});
})();
