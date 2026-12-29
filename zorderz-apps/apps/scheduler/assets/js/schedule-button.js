/**
 * Zorderz Scheduler: the launch button.
 *
 * Any surface adds attributes and nothing else; this one listener hears them all:
 *
 *   <button data-zdz-schedule data-ns="project" data-ref="<project id>">Book install</button>
 *   … data-appt="111"           opens on the visit that is booked already
 *   … data-zdz-schedule-more    (instead of data-zdz-schedule) goes to the calendar's full editor
 *
 * A launch carries context, never authority: a reference, with no customer and no address in it. The booking sheet
 * (book.js) answers the press. The full editor is for "More options" and for a page that cannot open the sheet: the
 * server gathers the details and keeps what the visit is for under a token that is this person's alone; the editor
 * sends the token back when it saves, and the server reads the rest from it.
 */
(function () {
	'use strict';

	var V = window.ZSCHVisits;
	if (!V || window.zschLaunchHeard) { return; }
	window.zschLaunchHeard = true;

	var busy = false;

	function say(words) {
		var ui = V.kit('toast');
		if (ui) { ui.toast(words, { kind: 'error' }); }
	}

	/** Why not, in words: a code is for the log, not for a person. */
	function why(r) {
		var s = String((r && r.error) || '');
		return s && !/^[a-z0-9_]+$/.test(s) ? s : V.t('no_editor');
	}

	function editor(ns, ref) {
		return V.api('/intake', { method: 'POST', body: { ns: ns, ref_id: ref } }).then(function (r) {
			if (r && r.ok && r.refused) {
				// Booked already: the sheet moves that visit; without the sheet, the sentence says so.
				if (!(window.ZSCHBook && window.ZSCHBook.open({ ns: ns, ref: ref, appt: r.appt_id }))) { say(why(r)); }
				return;
			}
			if (!r || !r.ok || typeof window.zschOpenEditor !== 'function' || window.zschOpenEditor(r) === false) { say(why(r)); }
		});
	}

	document.addEventListener('click', function (e) {
		var b = e.target && e.target.closest ? e.target.closest('[data-zdz-schedule], [data-zdz-schedule-more]') : null;
		if (!b) { return; }
		var ns = b.getAttribute('data-ns') || '', ref = b.getAttribute('data-ref') || '', appt = b.getAttribute('data-appt') || 0;
		if (!appt && (!ns || !ref)) { return; }
		e.preventDefault();
		if (busy || b.disabled) { return; }
		if (!b.hasAttribute('data-zdz-schedule-more') && window.ZSCHBook && window.ZSCHBook.open({ ns: ns, ref: ref, appt: appt })) { return; }
		if (!ns || !ref) { say(V.t('no_editor')); return; }

		busy = true;
		var ui = V.kit('busy'), work = editor(ns, ref);
		(ui ? ui.busy(b, work) : work).then(function () { busy = false; }, function () { busy = false; });
	}, true);   // on the way down, so a surface that keeps its own clicks to itself is heard too
}());
