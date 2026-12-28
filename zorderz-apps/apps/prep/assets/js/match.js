/**
 * Zorderz Prep - the office's box under the list of jobs: what the check of each job against its invoice or estimate
 * found (ZPREP_Match_Desk), and what the Ai was not shown when it read a job's notes.
 *
 * The server sends these answers to a manager only. For anyone else there is nothing here to draw: while waiting jobs
 * are kept from the shop, such a job is simply not in their list.
 *
 * One line and "Details". Only a job that waits is in sight without being asked for, because it needs a press; what
 * settled itself, the notices and the hiding switch are under Details. All of it is written as text, never as markup
 * (the first words of people's notes are shown here), and no browser dialog is used: a release, the switch and "read"
 * each take a second press on the page.
 *
 * window.ZPREPMatch = {
 *   draw( host, match, jobs, ctx )   ctx = { post( action, data ) -> Promise, reload() }
 *   sort( jobs, match )              { waiting, settled, read }: which job goes where, and how many notices there are
 *   line( match, read )              the one line
 *   cardTag( job )                   the mark on a waiting or released job's card, as markup
 * }
 * T( 'a sentence' ) says it in the site's language where the site has one (window.zprepWords, from ZPREP_Script_Words).
 *
 * @package Zorderz\Prep
 */
(function () {
	'use strict';

	/** A sentence in the site's language, its blanks filled in: %s, or %1$s and %2$s. */
	function T(text) {
		var own = (window.zprepWords || {})[text], given = arguments, n = 0;
		return (typeof own === 'string' && own !== '' ? own : text).replace(/%(?:(\d)\$)?s/g, function (m, at) {
			var v = given[at ? +at : ++n];
			return v === null || v === undefined ? '' : String(v);
		});
	}

	var open = false; // are the details open? Kept while the page is
	var said = '';    // what a refused press answered: shown once, after the reload it causes

	var NOT_RUNNING = {
		billing: T('Not running: billing is not connected to Prep, so there is nothing to check a job against.'),
		kinds: T('Not running: Prep settings list no kinds of piece, so a job’s pieces cannot be told apart.'),
		failed: T('The check stopped while this list was loading, so no job was checked. Load the list again.')
	};
	var ALL_KEPT = ' ' + T('Until it runs, customer jobs are kept from the shop.');

	function el(tag, cls, text) {
		var e = document.createElement(tag);
		if (cls) { e.className = cls; }
		if (text != null) { e.textContent = text; }
		return e;
	}
	function press(cls, text, run) {
		var b = el('button', 'zprep-m-press ' + cls, text);
		b.type = 'button';
		b.addEventListener('click', run);
		return b;
	}
	/** Text for the one piece of markup this file gives (cardTag). */
	function plain(s) { return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;'); }
	function hasNotice(j) { return !!(j && j.ai_notice && j.ai_notice.say); }

	/* Which job goes where. A job is "waiting" when it is neither matched nor released. */
	function sort(jobs, match) {
		var out = { waiting: [], settled: [], read: 0 };
		(jobs || []).forEach(function (j) {
			if (!j) { return; }
			var m = (match && match.active && j.match) || null;
			if (hasNotice(j)) { out.read++; }
			if (m && !m.ok && !m.released) {
				out.waiting.push(j);
			} else if (hasNotice(j) || (m && (m.released || (m.follows || []).length))) {
				out.settled.push(j);
			}
		});
		return out;
	}

	function line(match, read) {
		var toRead = read ? T('%s to read', read) : '';
		if (match && !match.active) {
			return (NOT_RUNNING[match.why] || NOT_RUNNING.failed) +
				(match.hide ? ALL_KEPT : ' ' + T('No job is hidden.')) + (toRead ? ' ' + toRead + '.' : '');
		}
		var parts = [];
		if (match) {
			parts.push(match.matched === 1 ? T('%s job matches', match.matched) : T('%s jobs match', match.matched));
			if (match.released) { parts.push(T('%s released by the office', match.released)); }
			parts.push(match.cant ? T('%1$s waiting (%2$s not checked)', match.waiting, match.cant) : T('%s waiting', match.waiting));
		}
		if (toRead) { parts.push(toRead); }
		return parts.join(' · ');
	}

	function cardTag(j) {
		var m = j && j.match;
		if (!m || (m.ok && !m.released)) { return ''; }
		return '<span class="zprep-w-atc-billtag zprep-m-tag' + (m.released ? ' is-released' : '') + '">'
			+ plain(m.released ? T('Released by the office') : (m.answer === 'cant' ? T('Not checked against billing') : T('Does not match billing'))) + '</span>';
	}

	/* The question and its two answers, on the page. onYes( fail ) is handed a function to call with why it did not work. */
	function ask(row, from, question, yesText, onYes) {
		var old = row.querySelector('.zprep-m-ask');
		if (old) { old.parentNode.removeChild(old); }
		var box = el('div', 'zprep-m-ask');
		box.setAttribute('role', 'group');
		box.setAttribute('aria-label', question);
		box.appendChild(el('span', 'zprep-m-ask-q', question));
		var no = press('zprep-m-no', T('No'), function () {
			if (box.parentNode) { box.parentNode.removeChild(box); }
			from.focus();
		});
		var yes = press('zprep-m-yes', yesText, function () {
			if (yes.disabled) { return; }
			yes.disabled = no.disabled = true;
			yes.textContent = T('Working…');
			onYes(function (why) {
				yes.disabled = no.disabled = false;
				yes.textContent = yesText;
				var m = box.querySelector('.zprep-m-err') || box.appendChild(el('span', 'zprep-m-err'));
				m.setAttribute('role', 'status');
				m.textContent = why || T('That did not work. Try again.');
			});
		});
		box.appendChild(yes);
		box.appendChild(no);
		row.appendChild(box);
		yes.focus();
	}

	function send(ctx, action, data, fail) {
		ctx.post(action, data).then(function (res) {
			if (res && res.success) { said = ''; ctx.reload(); return; }
			var d = (res && res.data) || {};
			if (d.reload) {
				said = d.message || T('That did not work. The list was loaded again.');
				ctx.reload();
			}
			fail(d.message || '');
		}).catch(function () { fail(''); });
	}

	function jobLine(j) {
		var row = el('div', 'zprep-m-job');
		row.appendChild(el('strong', '', (j.estimate_number ? '#' + j.estimate_number + ' ' : '') + (j.customer || j.description || '')));
		var when = (j.install_fallback && j.install_fallback.line) || '';
		if (when) { row.appendChild(el('span', 'zprep-m-when', ' · ' + T('Install %s', when))); }
		return row;
	}
	function says(row, texts, cls, before) {
		(texts || []).forEach(function (t) { row.appendChild(el('div', cls, (before || '') + t)); });
	}

	/* What the Ai was not shown when this job's notes were read: on the job's own row, until a manager marks it read. */
	function notice(row, j, ctx) {
		if (!hasNotice(j)) { return; }
		row.appendChild(el('div', 'zprep-m-diff zprep-m-toread', '⚠ ' + j.ai_notice.say));
		var b = press('zprep-m-read', T('Mark as read'), function () {
			ask(row, b, T('Have the rows been checked against those lines? This notice goes until the job’s notes change.'), T('Yes, it is read'), function (fail) {
				send(ctx, 'zprep_ai_notice_read', { lead_id: j.lead_id || 0, est: j.estimate_number || '', mark: j.ai_notice.mark }, fail);
			});
		});
		row.appendChild(b);
	}

	function waitingRow(j, ctx) {
		var m = j.match;
		var row = el('div', 'zprep-m-row is-waiting');
		row.appendChild(jobLine(j));
		says(row, m.diffs, 'zprep-m-diff');
		says(row, m.follows, 'zprep-m-diff');
		says(row, m.notes, 'zprep-m-note', T('Note:') + ' ');
		notice(row, j, ctx);
		if (!m.can_release) {
			if (m.open_first) {
				says(row, [T('Open this job once, here in Prep, so that its lead and its measurements are found. Then load the list again.')], 'zprep-m-diff');
			}
			return row;
		}
		if (!m.read_known) {
			says(row, [T('Prep has not read this job as it stands now. Open the job once before you release it, so that what Prep reads is checked too.')], 'zprep-m-diff');
		}
		var b = press('zprep-m-release', T('Release to the shop'), function () {
			ask(row, b, T('The shop will get this job as Prep reads it from the notes, with these differences as they stand. Release it?'), T('Yes, release it'), function (fail) {
				send(ctx, 'zprep_match_release', { key: m.key, release_fp: m.release_fp }, fail);
			});
		});
		row.appendChild(b);
		return row;
	}

	function settledRow(j, match, ctx) {
		var m = (match && match.active && j.match) || null;
		var row = el('div', 'zprep-m-row');
		row.appendChild(jobLine(j));
		if (m && m.released) {
			says(row, [(m.released_by && m.released_on ? T('Released by %1$s on %2$s.', m.released_by, m.released_on) : (m.released_by ? T('Released by %s.', m.released_by) : (m.released_on ? T('Released on %s.', m.released_on) : T('Released.'))))
				+ ' ' + T('If anything about it changes, it waits again.')], 'zprep-m-diff');
			says(row, m.diffs, 'zprep-m-diff');
		}
		if (m) { says(row, m.follows, 'zprep-m-diff'); }
		notice(row, j, ctx);
		if (m && m.released) {
			var b = press('zprep-m-back', T('Take back'), function () {
				ask(row, b, T('This job will wait for the office again. Take the release back?'), T('Yes, take it back'), function (fail) {
					send(ctx, 'zprep_match_release', { key: m.key, undo: '1' }, fail);
				});
			});
			row.appendChild(b);
		}
		return row;
	}

	/* Are waiting jobs kept from the shop? Everyone here is told; only an administrator may change it. */
	function hidingRow(match, ctx) {
		var row = el('div', 'zprep-m-head zprep-m-hiding');
		row.appendChild(el('span', 'zprep-m-line', match.hide ? T('A job that waits is hidden from the shop.') : T('Hiding is off: the shop sees every job, matched or not.')));
		if (!match.may_hide) { return row; }
		var n = match.waiting || 0;
		var question = match.hide ? T('The shop will see every job again, matched or not. Turn the hiding off?')
			: (n === 0 ? T('No job is waiting now. From now on a job that does not match stays out of the shop’s list until it matches or you release it. Turn the hiding on?')
				: (n === 1 ? T('One job will leave the shop’s list until it matches or you release it. Turn the hiding on?')
					: T('%s jobs will leave the shop’s list until they match or you release them. Turn the hiding on?', n)));
		var b = press('zprep-m-hide', match.hide ? T('Show every job to the shop') : T('Hide waiting jobs from the shop'), function () {
			ask(row, b, question, match.hide ? T('Yes, show every job') : T('Yes, hide them'), function (fail) {
				send(ctx, 'zprep_match_hide', { on: match.hide ? '0' : '1' }, fail);
			});
		});
		row.appendChild(b);
		return row;
	}

	function draw(host, match, jobs, ctx) {
		if (!host) { return; }
		var s = sort(jobs, match);
		host.textContent = '';
		host.style.display = (match || s.read || said) ? '' : 'none';
		if (said) {
			var answer = el('div', 'zprep-m-err', said);
			answer.setAttribute('role', 'status');
			answer.setAttribute('tabindex', '-1');
			host.appendChild(answer);
			said = '';
			answer.focus();
		}
		if (!match && !s.read) { return; }

		var head = el('div', 'zprep-m-head');
		head.appendChild(el('span', 'zprep-m-title', match ? T('Checked against billing') : T('For the office')));
		head.appendChild(el('span', 'zprep-m-line', line(match, s.read)));
		host.appendChild(head);
		if (match && match.active && NOT_RUNNING[match.why]) {
			host.appendChild(el('div', 'zprep-m-diff', NOT_RUNNING[match.why] + ALL_KEPT));
		}
		s.waiting.forEach(function (j) { host.appendChild(waitingRow(j, ctx)); });

		var more = el('div', 'zprep-m-more');
		more.id = 'zprep-w-atc-match-more';
		if (match && match.active && !match.answered && !match.why) {
			more.appendChild(el('div', 'zprep-m-diff', T('Billing did not answer just now. A recent answer stands for a while; a job without one is not checked.')));
		}
		if (match) { more.appendChild(hidingRow(match, ctx)); }
		s.settled.forEach(function (j) { more.appendChild(settledRow(j, match, ctx)); });
		if (!more.children.length) { return; }
		var toggle = press('zprep-m-toggle', '', function () { open = !open; paint(); });
		toggle.setAttribute('aria-controls', more.id);
		function paint() {
			toggle.textContent = open ? T('Hide details') : (s.settled.length ? T('Details (%s)', s.settled.length) : T('Details'));
			toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
			more.hidden = !open;
		}
		paint();
		head.appendChild(toggle);
		host.appendChild(more);
	}

	window.ZPREPMatch = { draw: draw, sort: sort, line: line, cardTag: cardTag };
})();
