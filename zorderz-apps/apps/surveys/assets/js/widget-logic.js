/**
 * Zorderz Surveys — the widget's decisions and sentences, with no page in them.
 *
 * Everything here is a plain function of what the site answered: which customer's notes are shown
 * without a tap, whether a review check should ask again by itself, and what each last line says.
 * The page (widget.js) draws and sends; nothing here touches the page or the network, so the same
 * file runs in a test. What may be SENT is never decided here: the site decides, every time.
 */
( function ( root, factory ) {
	var api = factory();
	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
	} else {
		root.ZSVLogic = api;
	}
} )( typeof self !== 'undefined' ? self : this, function () {
	'use strict';

	/** Call outcomes whose customers may get the review email (the site checks again). */
	var SENDABLE = { satisfied: 1, no_primary_account: 1 };

	function countOf( n, one, many ) {
		return n + ' ' + ( n === 1 ? one : many );
	}

	function esc( s ) {
		return String( s == null ? '' : s ).replace( /[&<>"']/g, function ( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ];
		} );
	}

	/* ── which customer's notes are showing ─────────────────────────────────────────── */

	/**
	 * Has anybody dealt with this customer yet? Handled = the review email went (on this follow-up or
	 * to the same address on another one), or a review is recorded, or the lead is closed in the CRM
	 * (any outcome). Display only: it decides what is open on the screen, never what may be sent.
	 */
	function isHandled( row ) {
		return !! ( row && ( row.invited || row.reviewed || row.closed || row.elsewhere_at ) );
	}

	/**
	 * What the list says about a customer whose ADDRESS was emailed on another follow-up: '' when it was
	 * not, or when this follow-up was emailed itself. The site marks it; it refuses the send as well.
	 */
	function elsewhereText( row ) {
		if ( ! row || ! row.elsewhere_at || row.invited ) { return ''; }
		return 'emailed before, on another follow-up (' + String( row.elsewhere_day || row.elsewhere_at ) + ')';
	}

	function notesOf( row ) {
		return row && row.notes ? String( row.notes ).trim() : '';
	}

	/**
	 * A customer nobody has handled, with call notes, is listed with those notes showing: reading
	 * them is what the list is opened for. A stored message from a failed sync ("Error: …") is not
	 * the operator's note, so it is not drawn open as one.
	 */
	function notesFirst( row ) {
		var notes = notesOf( row );
		if ( ! notes || notes.indexOf( 'Error: ' ) === 0 ) {
			return false;
		}
		return ! isHandled( row );
	}

	function hasDetails( row ) {
		return !! ( row && ( row.work || row.date || row.emailed_at ) );
	}

	/** The line under a customer that opens and closes the panel; '' when there is nothing to open. */
	function hintLabel( row, open ) {
		if ( open ) { return 'Tap to close'; }
		if ( notesFirst( row ) ) { return 'Call notes \u00B7 Tap for job details'; }
		if ( notesOf( row ) ) { return 'Tap for call notes'; }
		return hasDetails( row ) ? 'Tap for job details' : '';
	}

	/**
	 * The customers the Send button offers: never one already emailed (on any follow-up) or reviewed. noCall: the
	 * business emails without a call, so a customer nobody has called yet is offered too.
	 */
	function sendable( rows, noCall ) {
		return ( rows || [] ).filter( function ( r ) {
			return r && ! r.invited && ! r.elsewhere_at && ! r.reviewed && ( SENDABLE[ r.status ] || ( !! noCall && ( ! r.status || r.status === 'not_contacted' ) ) );
		} );
	}

	/* ── the list: outcomes, badges, earlier batches ────────────────────────────────── */

	function statusText( status ) {
		return status === 'left_vm' ? 'left voicemail' : ( status ? String( status ).replace( /_/g, ' ' ) : 'not contacted' );
	}

	/** What is worth knowing about a follow-up at a glance, beside its outcome. */
	function badges( r ) {
		return [
			r.late && ! isHandled( r ) ? 'waiting too long' : '',
			r.picked ? 'added by hand' : '',
			r.unscreened ? 'not screened' : '',
			r.jobs > 1 ? r.jobs + ' jobs' : ''
		].filter( Boolean );
	}

	/** One batch in a sentence: "14 follow-ups: 5 satisfied, 9 not contacted. 4 emailed, 1 reviewed." */
	function batchText( b ) {
		var by = b.by || {};
		var parts = Object.keys( by ).filter( function ( k ) { return by[ k ] > 0; } ).sort( function ( x, y ) { return by[ y ] - by[ x ]; } ).map( function ( k ) { return by[ k ] + ' ' + statusText( k ); } );
		return ( b.follow_ups ? countOf( b.follow_ups, 'follow-up', 'follow-ups' ) + ': ' + parts.join( ', ' ) + '. ' + b.emailed + ' emailed, ' + b.reviewed + ' reviewed.' : 'No follow-ups.' ) +
			( b.status === 'running' ? ' It is not finished.' : '' );
	}

	/**
	 * The line above the list, and the earlier batches when they are open.
	 *
	 * view: { batch, day, waiting, open }; late: how many wait too long; list: { batches, more } or null while it is loading.
	 */
	function viewsHtml( view, late, list ) {
		function b( what, label, on ) {
			return '<button type="button" class="zsv-link-btn" data-view="' + what + '"' + ( on === undefined ? '' : ' aria-expanded="' + ( on ? 'true' : 'false' ) + '"' ) + '>' + esc( label ) + '</button>';
		}
		var html = '<div class="zsv-views-line">' +
			( view.batch ? '<strong>' + esc( 'Batch #' + view.batch + ( view.day ? ', ' + view.day : '' ) ) + '</strong> ' : ( view.waiting ? '<strong>Waiting too long</strong> ' : '' ) ) +
			( view.batch || view.waiting ? b( 'all', 'Back to the newest' ) : '' ) +
			b( 'batches', 'Earlier batches', !! view.open ) +
			( late > 0 && ! view.waiting ? b( 'waiting', 'Waiting too long (' + late + ')' ) : '' ) + '</div>';
		if ( ! view.open ) { return html; }
		if ( ! list ) { return html + '<p class="zsv-form-note">Loading\u2026</p>'; }
		return html + '<div class="zsv-batches">' + ( list.batches.length ? list.batches.map( function ( x ) {
			return '<button type="button" class="zsv-batch" data-batch="' + ( parseInt( x.id, 10 ) || 0 ) + '"' + ( x.id === view.batch ? ' aria-current="true"' : '' ) + '><strong>' + esc( '#' + x.id + ', ' + x.day ) + '</strong><span>' + esc( batchText( x ) ) + '</span></button>';
		} ).join( '' ) : '<p class="zsv-form-note">No batches yet.</p>' ) + ( list.more ? b( 'older', 'Show older batches' ) : '' ) + '</div>';
	}

	/* ── the question before anything is sent ───────────────────────────────────────── */

	/** The customers ticked in the question: every one offered but those somebody took the tick off. */
	function ticked( rows, off ) {
		return ( rows || [] ).filter( function ( r ) { return ! ( off || {} )[ r.id ]; } );
	}

	function askSendTitle( n ) {
		return n ? 'Send survey emails to ' + countOf( n, 'customer', 'customers' ) + '?' : 'Nobody is ticked.';
	}

	/**
	 * "Send survey emails to 3 customers?", with a tick for each. Nothing has been sent while this is on the page: only its
	 * Send button sends, and only to the ones ticked then.
	 */
	function askSendHtml( rows, off ) {
		var n = ticked( rows, off ).length;
		return '<p class="zsv-ask-q" tabindex="-1">' + esc( askSendTitle( n ) ) + '</p>' +
			'<p class="zsv-ask-note">One email each. Their leads are also marked as Won in the CRM.</p>' +
			'<div class="zsv-ask-all"><button type="button" class="zsv-link-btn zsv-ask-every">Select all</button> <button type="button" class="zsv-link-btn zsv-ask-none">Select none</button></div>' +
			'<div class="zsv-ask-list">' + rows.map( function ( r ) {
				return '<label class="zsv-tick"><input type="checkbox" data-id="' + ( parseInt( r.id, 10 ) || 0 ) + '"' + ( ( off || {} )[ r.id ] ? '' : ' checked' ) + '> <span>' +
					esc( r.name || ( '#' + r.id ) ) + ( r.city ? ' <span class="zsv-tick-more">' + esc( r.city ) + '</span>' : '' ) + '</span></label>';
			} ).join( '' ) + '</div>' +
			'<div class="zsv-ask-do"><button type="button" class="zsv-btn zsv-btn-primary zsv-ask-go"' + ( n ? '' : ' disabled' ) + '>' + esc( 'Send ' + n ) + '</button> ' +
			'<button type="button" class="zsv-btn zsv-btn-secondary zsv-ask-cancel">Cancel</button></div>';
	}

	/* ── one press of Sync operator notes, to the end ───────────────────────────────── */

	/*
	 * The site asks the CRM about a few follow-ups in one request and says how far it got (`after`); the page asks for
	 * the next ones until `done`. `stopped`: the CRM is not answering, so asking at once would get no further.
	 */
	function newSyncRun() {
		return { after: 0, synced: 0, missed: 0, looked: 0, total: 0, over: false, stopped: false };
	}

	function addSyncStep( run, d ) {
		d = d || {};
		run.synced += parseInt( d.synced, 10 ) || 0;
		run.missed += parseInt( d.missed, 10 ) || 0;
		run.looked += parseInt( d.looked, 10 ) || 0;
		run.total = parseInt( d.total, 10 ) || run.total;
		run.stopped = !! d.stopped;
		run.over = d.done !== false || run.stopped || ! ( d.looked > 0 );
		run.after = parseInt( d.after, 10 ) || 0;
		return run;
	}

	function syncProgress( run ) {
		return 'Reading call notes from the CRM: ' + run.looked + ' of ' + Math.max( run.total, run.looked ) + '\u2026';
	}

	/** The last line of a sync: the customers the CRM gave no answer for keep what was known. */
	function syncText( d ) {
		var missed = parseInt( d.missed, 10 ) || 0;
		var synced = parseInt( d.synced, 10 ) || 0;
		if ( synced === 0 && ( missed || d.stopped ) ) { return 'The CRM did not answer. Nothing was changed. Try again in a minute.'; }
		if ( d.stopped ) { return 'The CRM stopped answering: ' + synced + ' of ' + d.total + ' were synced. The rest are as they were. Try again in a few minutes.'; }
		return missed ? 'Call notes synced. The CRM gave no answer for ' + missed + ' of them: those are as they were.' : 'Call notes synced.';
	}

	/* ── the send line ──────────────────────────────────────────────────────────────── */

	var SKIP_WORDS = {
		lock_unavailable: 'Could not make sure a customer is emailed only once just now: not sent. Try again in a minute.',
		others_unreadable: 'Could not make sure a customer is emailed only once just now: not sent. Try again in a minute.',
		row_unreadable: 'Could not read a customer\'s record just now: not sent.',
		crm_closed: 'A lead closed as lost or cancelled in the CRM was not emailed.',
		no_email: 'A customer has no usable email address.',
		no_review_destination: 'No review destination is set up yet.',
		not_found: 'A customer is no longer in the list. Reload.'
	};

	/**
	 * The last line of a press of Send. When the site refused a second email it says so (the page
	 * was loaded before another device sent, or a send to that customer was running). This button
	 * never asks to send again.
	 */
	function sendSummary( results, total ) {
		var sent = 0, failed = 0, already = 0, running = 0, held = 0, why = '';
		( results || [] ).forEach( function ( r ) {
			if ( ! r ) { return; }
			if ( r.result === 'sent' ) { sent++; return; }
			if ( r.result === 'failed' ) { failed++; return; }
			if ( r.already_emailed ) { already++; return; }
			if ( r.in_progress ) { running++; return; }
			if ( r.reason && SKIP_WORDS[ r.reason ] ) {
				if ( ! why ) { why = SKIP_WORDS[ r.reason ]; }   // the first such reason is said; one sentence is enough
				return;
			}
			held++;
		} );
		var msg = 'Sent ' + sent + ' of ' + total + '.';
		if ( already ) { msg += ' ' + ( already === 1 ? '1 was already emailed and was not sent again.' : already + ' were already emailed and were not sent again.' ); }
		if ( running ) { msg += ' A send to ' + running + ' of them was already running: not sent again.'; }
		if ( failed ) { msg += ' ' + failed + ' could not be sent: check ' + ( failed === 1 ? 'that one' : 'those' ) + ' before sending again.'; }
		if ( why ) { msg += ' ' + why; }
		if ( held ) { msg += ' ' + ( held === 1 ? '1 was held back; see the list.' : held + ' were held back; see the list.' ); }
		return msg;
	}

	/* ── one press of Run batch, to the end ─────────────────────────────────────────── */

	/*
	 * The site works through a batch in short steps, one request each, and keeps its place. The page asks for the
	 * next step until the site says `done`. Every answer says where the batch stands; the last one is all that is
	 * read here, except `resumed`, which only the first answer of a press can say.
	 */

	/** Answers in a row that may leave the batch where it was (a slow lookup is kept for the next step) before the page stops. */
	var BATCH_STALLS = 3;

	function newBatchRun() {
		return { id: '', at: -1, stalls: 0, resumed: false, over: false, waiting: false, stuck: false, last: {} };
	}

	/** Add the site's answer to one step. After it: `over` (nothing more to ask for), `waiting` (for a person to look it over), or `stuck` (it does not move on). */
	function addBatchStep( run, d ) {
		d = d || {};
		var at = d.moved != null ? d.moved : d.processed || 0;
		run.resumed = run.resumed || !! d.resumed;
		run.stalls = at > run.at ? 0 : run.stalls + 1;
		run.at = Math.max( run.at, at );
		run.id = String( d.batch || '' );
		run.over = !! d.done || ! run.id;
		run.waiting = ! run.over && !! d.waiting;
		run.stuck = ! run.over && ! run.waiting && run.stalls >= BATCH_STALLS;
		run.last = d;
		return run;
	}

	/** Why the billing system did not give the list: as it is now, and as it was when the batch started. */
	var BILLING_WHY = {
		down: [ 'the billing system is not answering', 'the billing system was not answering when the batch started' ],
		refused: [ 'the billing system refused the request; its connection may need to be renewed', 'the billing system refused the request when the batch started; its connection may need to be renewed' ],
		not_connected: [ 'the billing system is not connected', 'the billing system was not connected when the batch started' ],
		slow: [ 'the billing system was too slow to answer', 'the billing system was too slow to answer when the batch started' ],
		error: [ 'the billing system answered with an error', 'the billing system answered with an error when the batch started' ]
	};

	function billingWhy( why, past ) {
		return ( BILLING_WHY[ why ] || BILLING_WHY.down )[ past ? 1 : 0 ];
	}

	/** Where the invoices came from, in brackets after a progress line: '' when it was the billing system itself. */
	function batchSource( d ) {
		if ( d.source === 'copy' ) { return ' (invoices from the site\'s own copy)'; }
		if ( d.source !== 'copy_stale' ) { return ''; }
		return ' (invoices from the site\'s own copy' + ( d.as_of ? ' as of ' + d.as_of : '' ) + '; ' + billingWhy( d.why, false ) + ')';
	}

	function batchProgress( run ) {
		var d = run.last;
		if ( d.phase === 'screen' ) { return 'Checking which customers are companies\u2026'; }
		if ( d.phase === 'create' && d.chosen > 0 ) { return 'Opening follow-ups: ' + ( d.opened || 0 ) + ' of ' + d.chosen + '\u2026'; }
		return ( run.resumed ? 'Going on with the batch that was waiting' : 'Looking up customers' ) + batchSource( d ) + ': ' +
			( d.processed || 0 ) + ' of ' + ( d.total || 0 ) +
			( d.created > 0 ? ', ' + countOf( d.created, 'follow-up', 'follow-ups' ) + ' opened' : ( d.chosen > 0 ? ', ' + d.chosen + ' chosen' : '' ) ) + '\u2026';
	}

	/** An older list, said again when the batch is done; '' when the list was current. */
	function staleListText( d ) {
		if ( d.source !== 'copy_stale' ) { return ''; }
		return 'The invoice list was the site\'s own copy' + ( d.as_of ? ' as of ' + d.as_of : '' ) + ' (' + billingWhy( d.why, true ) + '); jobs paid since are not in it yet.' +
			( d.days > 0 ? ' It goes back ' + countOf( d.days, 'day', 'days' ) + '.' : '' ) +
			( d.back ? ' The billing system answered again during this batch, so the next one asks it for the newest list.' : '' );
	}

	/** The customers nobody could be asked about: how many, why, and that they are not lost. '' when there were none. */
	function leftOutText( d ) {
		var n = d.lookup_failed || 0;
		if ( n <= 0 ) { return ''; }
		var why = d.lookup_why === 'refused' ? 'the billing system refused the lookups; its connection may need to be renewed'
			: ( d.lookup_why === 'not_connected' ? 'the billing system is not connected' : '' );
		var copy = d.contacts === 'copy' ? 'not in the site\'s own copy, or no email there, and ' : '';
		return countOf( n, 'customer', 'customers' ) + ' could not be looked up just now (' + copy + ( why || 'the billing system could not be asked' ) + ') and ' +
			( n === 1 ? 'was' : 'were' ) + ' left out of this batch; the next batch asks again' + ( why ? ' once it is connected.' : '.' );
	}

	/** The last line of a batch. */
	function batchDoneText( run ) {
		var d = run.last;
		var failed = ( d.stats && d.stats.create_failed ) || 0;
		return [
			'Batch done: ' + ( d.created > 0 ? countOf( d.created, 'follow-up', 'follow-ups' ) + ' opened.' : 'no new follow-ups.' ),
			failed > 0 ? countOf( failed, 'follow-up', 'follow-ups' ) + ' could not be opened in the CRM; the next batch tries again.' : '',
			staleListText( d ),
			leftOutText( d )
		].filter( Boolean ).join( ' ' );
	}

	function batchStuckText( run ) {
		return 'The batch is not getting any further just now (' + ( run.last.processed || 0 ) + ' of ' + ( run.last.total || 0 ) + '). Try again in a few minutes: Run batch goes on from there.';
	}

	/* ── one press of Check reviews, to the end ─────────────────────────────────────── */

	/*
	 * The site checks for a limited time on each request and reports who it had no time
	 * for (`deferred`). The page asks again by itself for as long as the last pass got somewhere and
	 * time was the only thing in the way. It stops, and says what is left, when:
	 *   - the review site gave no answer for somebody (`errors`: a rate limit or an outage; asking
	 *     again at once is only refused again);
	 *   - a pass checked nobody;
	 *   - the check could not run at all; or
	 *   - REVIEW_MAX_PASSES passes have run, so a press always ends.
	 * A checked customer is stamped by the site and does not come back in the same press, so those
	 * are added up. Customers left waiting DO come back, so they are read from the LAST pass only.
	 */
	var REVIEW_MAX_PASSES = 8;

	function newTotals() {
		return { checked: 0, found: 0, passes: 0 };
	}

	function addPass( tot, d ) {
		d = d || {};
		tot.passes++;
		tot.checked += d.checked || 0;
		tot.found += d.found || 0;
		return tot;
	}

	/** After a pass was added to the totals: should the page ask again by itself? */
	function shouldCheckAgain( tot, d ) {
		d = d || {};
		return ! d.error && ! ( d.errors > 0 ) && ( d.deferred || 0 ) > 0 && ( d.checked || 0 ) > 0 && tot.passes < REVIEW_MAX_PASSES;
	}

	/** The last line of a review check: what was checked, what was found, what is left and why. */
	function reviewResultText( tot, last ) {
		var d = last || {};
		if ( d.error ) {
			return 'Review check unavailable: ' + d.error;
		}
		var errors = d.errors || 0;
		var left = d.deferred || 0;
		if ( tot.checked === 0 && errors === 0 && left === 0 ) {
			return 'No customers to check right now.';
		}
		var msg = 'Checked ' + countOf( tot.checked, 'customer', 'customers' ) + '.' +
			( tot.found > 0 ? ' ' + countOf( tot.found, 'new review', 'new reviews' ) + '.' : ' No new reviews.' );
		if ( errors > 0 ) {
			msg += ' ' + errors + ' could not be checked just now (no answer from the review site) and ' +
				( errors === 1 ? 'is' : 'are' ) + ' checked again automatically.';
		}
		if ( left > 0 ) {
			msg += ' ' + left + ( left === 1 ? ' was' : ' were' ) + ' not checked this time' +
				( left === 1 ? ' and is' : ' and are' ) + ' checked again automatically.';
		}
		return msg;
	}

	/** A later pass failed or could not run: what the earlier passes did is still said. */
	function reviewStoppedText( tot, why ) {
		return 'Checked ' + countOf( tot.checked, 'customer', 'customers' ) + ', ' +
			( tot.found > 0 ? countOf( tot.found, 'new review', 'new reviews' ) : 'no new reviews' ) +
			', then the check stopped: ' + String( why || 'no answer' ).replace( /[.\s]+$/, '' ) + '. Press Check reviews again.';
	}

	/** A first pass that failed, in a sentence. The site answers 'Unauthorized' to anyone who is not an administrator. */
	function reviewFailedText( why ) {
		if ( why === 'Unauthorized' ) {
			return 'Only an administrator can check reviews.';
		}
		return 'Review check failed: ' + ( why || 'no answer' );
	}

	/** A pass that failed outright: after earlier passes did their work, that is said first. */
	function reviewErrorText( tot, why ) {
		return tot && tot.passes > 0 ? reviewStoppedText( tot, why ) : reviewFailedText( why );
	}

	/* ── the Google reviews panel ───────────────────────────────────────────────────── */

	var GR_WHY = {
		not_ready: 'not connected',
		not_approved: 'waiting for Google to approve access',
		no_token: 'the Google sign-in needs reconnecting',
		no_location: 'no location picked yet',
		denied: 'Google refused',
		unreachable: 'Google could not be reached',
		staging: 'not asked on a copy of the site',
		busy: 'another check was running',
		more_next_run: 'more to read next hour'
	};

	/** Why the last check did not run, in words. An unknown word from the site is shown as letters only. */
	function grWhy( code ) {
		var c = String( code || '' );
		return GR_WHY[ c ] || c.replace( /[^a-z0-9_]/gi, '' ).replace( /_/g, ' ' );
	}

	function grModeText( automatic ) {
		return automatic ? 'Automatic: a sure match is recorded' : 'Watch-only: nothing is recorded until confirmed';
	}

	/** The "checked …" line, or '' before the first check. */
	function grLastText( last ) {
		if ( ! last || ! last.at ) { return ''; }
		return 'checked ' + last.at + ( last.why && ! last.ran ? ' \u00B7 ' + grWhy( last.why ) : '' );
	}

	/**
	 * What one listed review shows: { kind, text, offer }.
	 *   kind  done | none | ask
	 *   text  the words
	 *   offer for kind 'ask': the customers offered, each { id, name, reviewed } (a customer who
	 *         already has a review is named, never offered as a button)
	 */
	function grStatus( item ) {
		var it = item || {};
		if ( ( it.status === 'recorded' || it.status === 'confirmed' ) && it.lead ) {
			return { kind: 'done', text: 'Recorded on ' + it.lead.name + ( it.status === 'recorded' ? ' (automatic)' : '' ), offer: [] };
		}
		if ( it.status === 'dismissed' ) {
			return { kind: 'none', text: 'Not a surveyed customer', offer: [] };
		}
		if ( it.status === 'would' || it.status === 'possible' ) {
			var offer = ( it.cands || [] ).filter( function ( c ) { return c && c.id; } );
			if ( offer.length ) {
				return { kind: 'ask', text: it.status === 'would' ? 'Would record on:' : 'Could be:', offer: offer };
			}
		}
		return { kind: 'none', text: 'No surveyed customer matched', offer: [] };
	}

	/**
	 * How one offered customer is named on a button: the name and the day their follow-up was
	 * opened, as the list shows it. Two customers of one name opened the same day also get their
	 * number, so no two buttons of one review ever read the same.
	 */
	function grOfferLabel( c, cands ) {
		var base = function ( x ) { return String( ( x && x.name ) || '' ) + ( x && x.added ? ' \u00B7 added ' + x.added : '' ); };
		var label = base( c );
		var twins = ( cands || [] ).filter( function ( x ) { return x && base( x ) === label; } ).length;
		return twins > 1 ? label + ' \u00B7 #' + ( parseInt( c.id, 10 ) || 0 ) : label;
	}

	function stars( n ) {
		n = Math.max( 0, Math.min( 5, parseInt( n, 10 ) || 0 ) );
		var s = '';
		for ( var i = 0; i < 5; i++ ) { s += i < n ? '\u2605' : '\u2606'; }
		return s;
	}

	return {
		SENDABLE: SENDABLE,
		REVIEW_MAX_PASSES: REVIEW_MAX_PASSES,
		countOf: countOf,
		esc: esc,
		isHandled: isHandled,
		elsewhereText: elsewhereText,
		notesFirst: notesFirst,
		hasDetails: hasDetails,
		hintLabel: hintLabel,
		sendable: sendable,
		statusText: statusText,
		badges: badges,
		batchText: batchText,
		viewsHtml: viewsHtml,
		ticked: ticked,
		askSendTitle: askSendTitle,
		askSendHtml: askSendHtml,
		newSyncRun: newSyncRun,
		addSyncStep: addSyncStep,
		syncProgress: syncProgress,
		syncText: syncText,
		sendSummary: sendSummary,
		newBatchRun: newBatchRun,
		addBatchStep: addBatchStep,
		batchProgress: batchProgress,
		batchDoneText: batchDoneText,
		batchStuckText: batchStuckText,
		newTotals: newTotals,
		addPass: addPass,
		shouldCheckAgain: shouldCheckAgain,
		reviewResultText: reviewResultText,
		reviewStoppedText: reviewStoppedText,
		reviewFailedText: reviewFailedText,
		reviewErrorText: reviewErrorText,
		grWhy: grWhy,
		grModeText: grModeText,
		grLastText: grLastText,
		grStatus: grStatus,
		grOfferLabel: grOfferLabel,
		stars: stars
	};
} );
