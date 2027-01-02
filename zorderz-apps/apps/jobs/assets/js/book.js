/*
 * Jobs, for whoever works alone: book a visit, and go on from it (ZJOB_Book).
 *
 *   event zjob_book  { day, time, person, what }   opens "Book a visit". Home, Jobs, the Schedule, and a customer's own page ask for
 *                    it so, and none of them needs to know where it is kept
 *   ZJOBBook.next( job )                           a job was finished: one question about what comes next
 *   ZJOBBook.told( { id, when, name, phone, email } )   it is on the calendar: the customer can be told at once, from their own phone,
 *                                                  or by email where there is no number
 *   ZJOBBook.when( job )                           another day or time for it, and the customer can be told that too; who it is for, where,
 *                                                  and what it is about are put right in the same place
 *   ZJOBBook.pause( job )                          enough for today: the clock stops, and the next day is asked for
 *   event zjob_over  { job, done, home }           somebody said of an earlier day's work that it is done, or goes on (Hours). home:
 *                    they have a moment for what comes next; else they just began another job
 *   ZJOBBook.off( job )                            it does not take place: off the calendar, and the words for the customer
 *   ZJOBBook.free( start, minutes )                what stands there already, as a question, or ''
 *   ZJOBBook.billed( job, estimate )               its work was written up as that estimate
 *
 * The first box takes a name or a customer's whole message: who wrote, the number, the address, and the work go where they belong.
 * All words are the server's (zjobBook.text), and all of it is written as text, never as markup.
 */
(function () {
	'use strict';

	var d = document, T = (window.zjobBook || {}).text || {};

	function ui() { return window.ZDZ && window.ZDZ.ui; }
	function J() { return window.zjob || {}; }
	function el(tag, cls, text) { var n = d.createElement(tag); if (cls) { n.className = cls; } if (text !== undefined && text !== null) { n.textContent = text; } return n; }
	function fill(s, v) { return String(s || '').replace('%s', v); }
	function two(n) { return ('0' + n).slice(-2); }
	function ymd(t) { return t.getFullYear() + '-' + two(t.getMonth() + 1) + '-' + two(t.getDate()); }
	function typed(n) { var K = ui(); return K.typedNumber ? K.typedNumber(String(n)) : String(n); }
	function ask(action, data) { return ui().ajax(action, Object.assign({ nonce: J().nonce }, data)); }
	function fromEstimates(action, data) {
		var Z = window.zestWidget || {};
		return Z.nonce ? ui().ajax(action, Object.assign({ nonce: Z.nonce }, data)) : Promise.reject(new Error(''));
	}
	function button(label, kind, fn) { var b = el('button', 'zdz-btn zdz-btn--' + kind, label); b.type = 'button'; b.addEventListener('click', function () { fn(b); }); return b; }
	function first(r) { return String(r.first || r.name || '').trim(); }
	/** Home, the list of jobs, and the Schedule look again. */
	function again(id) { if (window.ZDZHome && window.ZDZHome.load) { window.ZDZHome.load(true); } d.dispatchEvent(new CustomEvent('zdz:schedule-changed', { detail: { app: 'jobs', id: id } })); d.dispatchEvent(new CustomEvent('zjob_job_photos')); }

	function field(label, node, o) {
		var l = el('label', 'zdz-set-field' + (o && o.half ? ' is-half' : '')), head = el('span', 'zdz-set-label', label);
		if (o && o.maybe) { head.appendChild(el('span', 'zdz-set-maybe', ' (' + T.optional + ')')); }
		node.className = 'zdz-set-input';
		l.appendChild(head);
		l.appendChild(node);
		return l;
	}
	function input(type, like, max) { var x = el('input'); x.type = type; if (like) { x.placeholder = like; } x.maxLength = max || 200; x.autocomplete = 'off'; return x; }

	/** Where a customer's street, town, state, and postal code are one line. */
	function line(p) { return [p.street, p.city, [p.state, p.zip].filter(Boolean).join(' ')].filter(Boolean).join(', '); }

	/** Day, time, and how long: three boxes that belong together. at: { day, time, min }, each where it is known; its: a visit has that time already. */
	function clock(at, changed) {
		var day = input('date'), time = input('time'), long = el('select'), chose = !!at.time;
		day.name = 'day'; time.name = 'time';
		var now = new Date(), step = Math.max(5, parseInt(J().step, 10) || 15), usual = J().usual || '09:00';
		day.min = ymd(now);
		time.step = step * 60;
		function free() {   // the usual hour, or for today the next one that is not over
			var next = Math.ceil((now.getHours() * 60 + now.getMinutes() + 1) / 30) * 30, soon = two(Math.floor(next / 60)) + ':' + two(next % 60);
			return day.value === day.min && soon > usual && next < 1440 ? soon : usual;
		}
		day.value = at.day && at.day >= day.min ? at.day : ymd(now.getHours() >= 16 ? new Date(now.getTime() + 86400000) : now);   // late in the day a visit is for tomorrow
		time.value = at.time || free();
		time.addEventListener('change', function () { chose = true; });
		day.addEventListener('change', function () { if (!chose) { time.value = free(); } });
		var is = parseInt(at.min, 10) || 0, all = [];
		for (var m = 30; m <= 720; m += 30) { if (is > m - 30 && is < m) { all.push(is); } all.push(m); }   // one that takes 45 minutes stays as long as it was
		all.forEach(function (n) { var x = el('option', '', n < 60 ? fill(T.mins, n) : (n === 60 ? T.hour : fill(T.hours, typed(Math.round(n / 0.6) / 100)))); x.value = String(n); long.appendChild(x); });
		long.value = String(is > 0 && is <= 720 ? is : Math.min(720, Math.max(30, Math.round((parseInt(J().usual_min, 10) || 60) / 30) * 30)));
		[day, time, long].forEach(function (n) { n.addEventListener('change', changed); });
		var row = el('div', 'zdz-set-grid');
		row.appendChild(field(T.day, day, { half: true }));
		row.appendChild(field(T.time, time, { half: true }));
		return {
			day: day, row: row, long: field(T.long, long),
			/** What goes to the server; a time that is over is said, unless they are sure, or it is the one it had. */
			said: function (sure) {
				var same = at.its && day.value === at.day && time.value === at.time;
				if (day.value && time.value && new Date(day.value + 'T' + time.value) < new Date(Date.now() - 15 * 60000) && !sure && !same) { throw new Error(T.past); }
				return { start_local: day.value && time.value ? day.value + ' ' + time.value : '', duration_min: long.value, sure: sure ? 1 : 0 };
			}
		};
	}
	/** What went wrong, in words: the server has some answers that are only a code. */
	function why(e) { var s = String((e && e.message) || ''); return /\s/.test(s) ? s : T.failed; }
	/** Was it "no" because that time is taken? */
	function taken(e) { var b = (e && (e.body || e.data)) || {}; return b.data || b; }

	/* ------------------------------------------------------------ book a visit */

	function open(o) {
		o = o || {};
		if (!ui()) { return; }
		var who = el('textarea'), phone = input('tel', '', 48), where = input('text', '', 250), what = input('text', T.whatLike, 500);
		var hints = el('div', 'zjbk-hints'), body = el('div', 'zdz-set zjbk'), mail = '', sure = false, asked = 0, wait = null, main, at = clock({ day: o.day, time: o.time }, reset);
		who.rows = 1; who.maxLength = 2000; who.placeholder = T.whoLike; who.name = 'name'; who.autocomplete = 'off';
		phone.inputMode = 'tel'; phone.name = 'phone'; where.name = 'address'; what.name = 'what';

		function put(p) {
			if (p.name) { who.value = p.name; }
			if (p.phone) { phone.value = p.phone; }
			if (line(p)) { where.value = line(p); }
			if (p.email) { mail = p.email; }
			hints.innerHTML = '';
			tall();
			reset();
		}
		function reset() { sure = false; if (main) { main.textContent = T.book; } }
		function tall() { who.style.height = 'auto'; who.style.height = Math.min(160, who.scrollHeight + 2) + 'px'; }

		/** Customers they know, while a name is typed; a tap fills in the rest. */
		function known() {
			var q = who.value.trim(), mine = ++asked;
			if (q.length < 2 || q.length > 40) { hints.innerHTML = ''; return; }
			fromEstimates('zest_people', { q: q }).then(function (r) {
				if (mine !== asked) { return; }
				var all = ((r && r.people) || []).filter(function (p) { return p.name !== q || (!phone.value && p.phone) || (!where.value && line(p)); });
				hints.innerHTML = '';
				if (!all.length) { return; }
				hints.appendChild(el('span', 'zdz-day-sub', T.known));
				all.forEach(function (p) {
					var b = el('button', 'zjbk-chip');
					b.type = 'button';
					b.appendChild(el('span', '', p.name || p.phone || p.email));
					if (p.name && (p.street || p.phone)) { b.appendChild(el('span', 'zdz-day-sub', p.street || p.phone)); }
					b.addEventListener('click', function () { put(p); });
					hints.appendChild(b);
				});
			}, function () { /* the boxes are there */ });
		}
		/** More than a name stands there: a number, an address, or a whole message. */
		function read() {
			var said = who.value.trim();
			if (!/\d{3}|@|\n|[.!?,:]\s/.test(said) && said.length <= 40) { return Promise.resolve(); }
			asked++;
			return fromEstimates('zest_read_person', { words: said }).then(function (r) {
				if (who.value.trim() !== said || !r || !r.person) { return; }
				var p = r.person;
				if (!p.name && !p.phone && !line(p) && !p.email) { return; }
				who.value = p.name || '';
				put(p);
				if (r.what && !what.value) { what.value = r.what; }
			}, function () { /* it stays as it was typed */ });
		}
		who.addEventListener('input', function () { tall(); reset(); clearTimeout(wait); wait = setTimeout(known, 250); });
		who.addEventListener('paste', function () { setTimeout(read, 30); });
		who.addEventListener('change', read);
		who.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); phone.focus(); } });

		body.appendChild(field(T.who, who));
		body.appendChild(hints);
		body.appendChild(at.row);   // who and when come first, and on a phone both are in sight of "Book it"
		body.appendChild(at.long);
		body.appendChild(field(T.phone, phone));
		body.appendChild(field(T.address, where, { maybe: true }));
		body.appendChild(field(T.what, what, { maybe: true }));
		if (!o.person && !o.what && typeof window.openApp === 'function') {
			body.appendChild(button(T.own, 'quiet', function () { api.saved(); api.close('own'); window.openApp('scheduler', { own: at.day.value }); }));
		}

		var api = ui().sheet({ title: T.title, body: body, above: o.above || null, actions: [
			{ label: T.cancel, kind: 'secondary' },
			{ label: T.book, kind: 'primary', onClick: function () {
				return read().then(function () {
					return ask('zjob_book', Object.assign({ name: who.value.trim(), phone: phone.value.trim(), address: where.value.trim(), what: what.value.trim(), email: mail }, o.after ? { after: o.after } : {}, at.said(sure)));
				}).then(function (r) {
					api.saved();
					again(r.id);
					setTimeout(function () { told(r); }, 280);
				}, function (e) {
					var more = taken(e), box = more.field && body.querySelector('[name="' + more.field + '"]');
					if (more.taken) { sure = true; main.textContent = T.anyway; }
					if (box) { box.focus(); }
					throw new Error((e && e.message) || T.failed);
				});
			} }
		] });
		main = api.el.querySelector('.zdz-sheet-actions .zdz-btn--primary');
		if (o.person) { put(o.person); }
		if (o.what) { what.value = o.what; }
		api.saved();
		setTimeout(function () { if (!o.person) { who.focus(); } }, 320);
	}

	/* ------------------------------------------------------------ another day, or not at all */

	/**
	 * When do you go? For a job that has its day already or none yet; what is taken is said first, as when it is booked. One that has
	 * its day shows all of the visit, as it was booked: a wrong number or another address is put right in the same place. on: it was
	 * begun, and goes on another day; 'soon': today, if there is still time.
	 */
	function when(job, above, on) {
		return ask('zjob_visit', { id: job }).then(function (v) {
			var had = !!v.day && !on, body = el('div', 'zdz-set zjbk'), sure = false, main, label = had ? T.save : T.book, who = null;
			var at = clock(on === 'soon' ? { min: v.min } : { day: on ? ymd(new Date(Date.now() + 86400000)) : v.day, time: v.time, min: v.min, its: had }, function () { sure = false; main.textContent = label; });
			if (had) {
				who = { name: input('text', '', 190), phone: input('tel', '', 48), address: input('text', '', 250) };
				who.name.value = v.person.name; who.phone.value = v.person.phone; who.address.value = v.address || '';
				who.phone.inputMode = 'tel';
				if (!v.estimate) { who.what = input('text', T.whatLike, 500); who.what.value = v.what.split('\n').join(' '); }
				Object.keys(who).forEach(function (k) { who[k].name = k; });
				body.appendChild(field(T.who, who.name));
			} else {
				body.appendChild(el('p', 'zdz-day-sub', [v.person.name, v.what.split('\n')[0]].filter(Boolean).join(' · ')));
				if (on && v.took) { body.appendChild(el('p', 'zdz-day-sub', fill(T.soFar, v.took))); }
			}
			body.appendChild(at.row);
			body.appendChild(at.long);
			if (who) {
				body.appendChild(field(T.phone, who.phone));
				body.appendChild(field(T.address, who.address, { maybe: true }));
				if (who.what) { body.appendChild(field(T.what, who.what, { maybe: true })); }
			}
			function none() { return ask('zjob_clear_schedule', { id: job }).then(function () { api.saved(); again(job); if (window.showToast) { window.showToast(T.dayGone, 4000); } }); }
			if (had) {
				body.appendChild(button(T.noDay, 'quiet', function (b) {
					b.disabled = true;
					none().then(function () { api.close('none'); }, function (e) { b.disabled = false; api.status(why(e), 'error'); });
				}));
			}
			/** Only what was changed here goes along: nobody's number is written over by opening this. */
			function right() {
				var out = {};
				Object.keys(who || {}).forEach(function (k) { if (who[k].value !== who[k].defaultValue) { out[k] = who[k].value.trim(); } });
				return out;
			}
			Object.keys(who || {}).forEach(function (k) { who[k].defaultValue = who[k].value; });
			var api = ui().sheet({ title: on ? T.goOn : (had ? T.change : T.whenGo), body: body, above: above || null, actions: [
				on ? { label: T.noDay, kind: 'secondary', onClick: function () { return none().catch(function (e) { throw new Error(why(e)); }); } } : { label: T.cancel, kind: 'secondary' },
				{ label: label, kind: 'primary', onClick: function () {
					return Promise.resolve().then(function () { return ask('zjob_move', Object.assign({ id: job, how: on ? 'on' : (had ? 'moved' : '') }, right(), at.said(sure))); }).then(function (r) {
						api.saved();
						again(job);
						if (had && !r.moved) { if (window.showToast) { window.showToast(r.note || T.saved, r.note ? 9000 : 3000); } return; }
						setTimeout(function () { told(r, above, on ? 'on' : (had ? 'moved' : '')); }, 280);
					}, function (e) {
						var more = taken(e), box = more.field && body.querySelector('[name="' + more.field + '"]');
						if (more.taken) { sure = true; main.textContent = T.anyway; }
						if (box) { box.focus(); }
						throw new Error(why(e));
					});
				} }
			] });
			main = api.el.querySelector('.zdz-sheet-actions .zdz-btn--primary');
			api.saved();
		}, oops);
	}

	/** Enough for today, and the work is not done: its hours stop, and the next day is asked for. */
	function pause(job, above) {
		return ask('zjob_pause', { id: job }).then(function () { again(job); return when(job, above, true); }, oops);
	}
	function oops(e) { if (window.showToast) { window.showToast(why(e), 4000); } }

	/** The work of an earlier day, which nobody finished then. */
	function over(job, done, home) {
		return ask(done ? 'zjob_worker_complete' : 'zjob_pause', { id: job }).then(function () {
			again(job);
			return home ? (done ? next(job) : when(job, null, 'soon')) : null;
		}, oops);
	}

	function off(job, above) {
		return ask('zjob_off', { id: job }).then(function (r) {
			again(job);
			if (window.showToast) { window.showToast(T.off, 4000); }
			if (r.tell) { tell(r, above, r.tell, '', 'off'); }
		});
	}

	function free(start, minutes) { return ask('zjob_free', { start_local: start, duration_min: minutes }).then(function (r) { return (r && r.asks) || ''; }, function () { return ''; }); }

	/* ------------------------------------------------------------ tell the customer */

	function number(r) { return String(r.phone || '').replace(/\D/g, '') ? String(r.phone).replace(/[^\d+]/g, '') : ''; }

	/** how: 'moved' when it had another time before, 'on' when the work goes on that day. */
	function told(r, above, how) {
		var can = !!(number(r) || r.email), knows = !!(window.zdzData && window.zdzData.setup && window.zdzData.setup.named), says = fill(how === 'moved' ? T.moved : T.booked, r.when);
		if (window.showToast && !(can && knows)) { window.showToast(says, 4000); }   // else the next sheet begins with it
		if (window.showToast && r.note) { window.showToast(r.note, 9000); }
		if (!can) { return; }
		var named = window.ZDZSetup && window.ZDZSetup.need ? window.ZDZSetup.need('name', above || null, first(r) ? fill(number(r) ? T.whyName : T.whyMail, first(r)) : T.whyNameAny) : Promise.resolve();
		named.then(function () { return knows && r.text ? r : ask('zjob_visit', { id: r.id, how: how || '' }); }).then(function (v) { tell(r, above, v.text, says, how); }, function () { /* it is booked, and that was said */ });   // the words came with the booking, unless the name they begin with was only just typed
	}

	/** The words, in a box that can be changed, and the phone's own Messages behind one press. Without a number they go by email, from here. */
	function tell(r, above, text, says, how) {
		var tel = number(r), go = null, b = null, acts = [{ label: T.notNow, kind: 'secondary' }];
		if (!tel && !r.email) { return; }
		var body = el('div', 'zdz-set zjbk zjbk-told'), words = el('textarea');
		words.rows = 5;
		words.className = 'zdz-set-input';
		words.value = text;
		words.setAttribute('aria-label', tel ? T.open : T.mail);
		if (says) { body.appendChild(el('p', 'zdz-day-sub', says)); }
		body.appendChild(words);
		if (tel) {
			go = el('a', 'zdz-btn zdz-btn--primary zdz-btn--block', T.open);
			var href = function () { go.href = 'sms:' + tel + '?&body=' + encodeURIComponent(words.value); };
			words.addEventListener('input', href);
			href();
			body.appendChild(go);
			go.addEventListener('click', function () { if (b) { b.textContent = T.done; } });
		} else {
			acts.push({ label: T.mail, kind: 'primary', onClick: function () {
				return ask('zjob_tell', { id: r.id, how: how || '', to: r.email, text: words.value.trim() }).then(function (x) { if (window.showToast) { window.showToast(x.message, 4000); } }, function (e) { throw new Error(why(e)); });
			} });
		}
		setTimeout(function () { words.style.height = (words.scrollHeight + 4) + 'px'; }, 30);
		body.appendChild(el('p', 'zdz-day-sub', tel ? T.tellSays : fill(T.mailSays, r.email)));
		var api = ui().sheet({ title: first(r) ? fill(T.tell, first(r)) : T.tellThem, body: body, saves: true, above: above || null, actions: acts });
		b = api.el.querySelector('.zdz-sheet-actions .zdz-btn');
	}

	/* ------------------------------------------------------------ what comes next */

	function choice(label, says, fn) {
		var b = el('button', 'zdz-who');
		b.type = 'button';
		b.appendChild(el('span', 'zdz-who-name', label));
		if (says) { b.appendChild(el('span', 'zdz-day-sub', says)); }
		b.addEventListener('click', fn);
		return b;
	}

	/** job: its id. Work from an estimate leads to its invoice, or to the money where that went out already; a visit without one may lead anywhere. */
	function next(job, above) {
		return ask('zjob_visit', { id: job }).then(function (v) {
			if (!v.done) { return; }
			var body = el('div', 'zdz-set zjbk'), api, go = function (fn) { return function () { api.close('next'); setTimeout(fn, 280); }; };
			var write = function (billed) {
				window.openApp('estimate-creator', { tab: 'new', person: v.person, what: billed ? v.work : '', billed: billed ? v.id : 0 });
			};
			if (v.took) { body.appendChild(el('p', 'zdz-day-sub', fill(T.took, v.took))); }
			if (v.estimate) {
				var b = v.bill, out = !!(b && b.sent);
				if (b && !(b.owed > 0)) { if (window.showToast) { window.showToast(T.allPaid, 4000); } return; }
				if (v.what) { body.appendChild(el('p', 'zdz-day-sub', v.what.split('\n').slice(0, 4).join(' · '))); }
				if (b) { body.appendChild(el('p', 'zdz-day-sub', fill(T.toCome, b.says))); }
				body.appendChild(button(T.add, 'quiet', go(function () { window.openApp('estimate-creator', { estimate_id: v.estimate, 'do': 'add' }); })));   // the moment it is still known
				api = ui().sheet({ title: out ? T.didPay : (b ? T.sendNow : T.billNow), body: body, above: above || null, actions: [
					{ label: out ? T.notYet : T.later, kind: 'secondary' },
					{ label: out ? T.record : (b ? T.sendIt : T.bill), kind: 'primary', onClick: function () { setTimeout(function () { window.openApp('estimate-creator', { estimate_id: v.estimate, 'do': out ? 'paid' : 'bill' }); }, 280); } }
				] });
				return;
			}
			var list = el('div', 'zjbk-next');
			var price = choice(T.estimate, T.estimateSays, go(function () { write(false); })), bill = choice(T.bill, T.billSays, go(function () { write(true); }));
			(v.work ? [bill, price] : [price, bill]).forEach(function (b) { list.appendChild(b); });   // "Fix the gate" is likely done, "Look at the gate" likely wants a price
			list.appendChild(choice(T.again, T.againSays, go(function () { open({ person: v.person, what: v.what, after: v.id }); })));
			body.appendChild(list);
			api = ui().sheet({ title: v.person.name ? fill(T.nextFor, v.person.name) : T.next, body: body, above: above || null, actions: [{ label: T.nothing, kind: 'secondary', onClick: function () {
				return ask('zjob_settled', { id: v.id }).then(function () { if (window.ZDZHome && window.ZDZHome.load) { window.ZDZHome.load(true); } }, function () { /* home asks once more */ });
			} }] });
		}, function () { /* the job's card has its buttons */ });
	}

	/** The work of a visit was written up as an estimate (Estimates, new.js): that visit is its job. It never stands in the way of the invoice. */
	function billed(id, estimate) { return ask('zjob_billed', { id: id, estimate_id: estimate }).catch(function () { /* the estimate is there, and its invoice can be made */ }); }

	d.addEventListener('zjob_book', function (e) { open((e && e.detail) || {}); });
	d.addEventListener('zjob_over', function (e) { var o = (e && e.detail) || {}, j = parseInt(o.job, 10); if (j) { over(j, !!o.done, !!o.home); } });
	d.addEventListener('zjob_next', function (e) { var j = parseInt(e && e.detail && e.detail.job, 10); if (j) { next(j); } });
	window.ZJOBBook = { open: open, next: next, told: told, when: when, pause: pause, off: off, free: free, billed: billed, _: { line: line, first: first } };
})();
