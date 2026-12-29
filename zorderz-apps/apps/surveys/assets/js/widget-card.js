/**
 * Zorderz Surveys — one customer's card in the widget's list, and the person's own tasks.
 *
 * The first part makes HTML from what the site answered and touches nothing: the steps, the facts, the three forms
 * (pass a note on, record a review, leave the customer out), what was passed on, and a task. Everything a person or a
 * customer wrote is escaped.
 *
 * attach() is the second part: it listens inside the list, asks the site, and draws again only the piece that changed. The
 * words somebody types are kept by customer and by form, so drawing the list again, folding a card or a failed request
 * never loses them. An answer is put on the customer it was asked for, however late it comes.
 *
 * Who may do what is decided by the site for every request.
 */
( function () {
	'use strict';

	var L = window.ZSVLogic;
	if ( ! L ) { return; }
	var esc = L.esc;

	/* ── the pieces of a card ───────────────────────────────────────────────────────── */

	function stepsHtml( r ) {
		var called = !! r.status && r.status !== 'not_contacted';
		var steps = [ [ 'Created', true ], [ 'Called', called ], [ 'Emailed', !! ( r.invited || r.elsewhere_at ) ], [ 'Reviewed', !! r.reviewed ] ];
		return '<ol class="zsv-steps">' + steps.map( function ( s ) {
			return '<li class="' + ( s[ 1 ] ? 'zsv-step-done' : 'zsv-step-open' ) + '">' + s[ 0 ] + '<span class="zsv-sr"> ' + ( s[ 1 ] ? '(done)' : '(not yet)' ) + '</span></li>';
		} ).join( '' ) + '</ol>';
	}

	function whyHtml( r ) {
		if ( ! r.why ) { return ''; }
		return '<p class="zsv-why"><strong>' + ( r.status === 'follow_up' ? 'Why this needs a follow-up:' : 'Why this needs attention:' ) + '</strong> ' + esc( r.why ) + '</p>';
	}

	/** What the site keeps of the customer; a line without a value is left out. */
	function factsHtml( c ) {
		var crm = '';
		if ( c.crm ) {
			crm = ( c.crm_url ? '<a href="' + esc( c.crm_url ) + '" target="_blank" rel="noopener">Lead ' + esc( c.crm ) + '</a>' : 'Lead ' + esc( c.crm ) ) +
				( c.crm_status ? ', ' + esc( c.crm_status ) : '' ) + ( c.synced ? '<span class="zsv-fact-more"> checked ' + esc( c.synced ) + '</span>' : '' );
		}
		var work = ( c.work || [] ).length > 1 ? '<ul>' + c.work.map( function ( w ) { return '<li>' + esc( w ) + '</li>'; } ).join( '' ) + '</ul>' : esc( ( c.work || [] )[ 0 ] || '' );
		var review = c.review ? esc( c.review.place || 'yes' ) + ( c.review.day ? ', ' + esc( c.review.day ) : '' ) + ( c.review.words ? '<br>\u201C' + esc( c.review.words ) + '\u201D' : '' ) : '';
		var html = [
			[ 'Email', esc( c.email ) ], [ 'Amount', esc( c.amount ) ], [ 'Salesperson', esc( c.salesperson ) ], [ 'Service', esc( c.service ) ],
			[ 'Work', work ], [ 'Invoices', esc( c.invoices ) ], [ 'CRM', crm ], [ 'Review', review ], [ 'Left out because', esc( c.excluded ) ]
		].filter( function ( f ) { return f[ 1 ]; } ).map( function ( f ) {
			return '<div><dt>' + f[ 0 ] + '</dt><dd>' + f[ 1 ] + '</dd></div>';
		} ).join( '' );
		return html ? '<dl class="zsv-facts">' + html + '</dl>' : '';
	}

	/** The buttons under the notes. What makes no sense any more is not offered. */
	function toolsHtml( r, open ) {
		function b( form, label ) {
			return '<button type="button" class="zsv-btn zsv-btn-secondary zsv-btn-sm" data-form="' + form + '" aria-expanded="' + ( open === form ? 'true' : 'false' ) + '">' + label + '</button>';
		}
		return b( 'forward', 'Forward a note' ) + ( r.reviewed ? '' : b( 'review', 'Record a review' ) ) + ( r.status === 'excluded' ? '' : b( 'exclude', 'Leave out of surveys' ) );
	}

	/** The end of every form: what the last press said, the button, and Cancel. */
	function formEnd( go, d ) {
		return '<p class="zsv-form-say" role="status">' + esc( d.say || '' ) + '</p>' +
			'<div class="zsv-ask-do"><button type="button" class="zsv-btn zsv-btn-primary zsv-btn-sm" data-go="1">' + go + '</button>' +
			'<button type="button" class="zsv-btn zsv-btn-secondary zsv-btn-sm" data-cancel="1">Cancel</button></div>';
	}

	function tick( field, on, words ) {
		return '<label class="zsv-tick"><input type="checkbox" data-field="' + field + '"' + ( on ? ' checked' : '' ) + '> <span>' + words + '</span></label>';
	}

	/** team: the colleagues, null while they are being asked for, false when that failed. */
	function forwardHtml( d, team ) {
		var pick = Array.isArray( team )
			? '<select data-field="to"><option value="">Choose a colleague</option>' + team.map( function ( p ) {
				return '<option value="' + esc( p.id ) + '"' + ( String( p.id ) === String( d.to || '' ) ? ' selected' : '' ) + '>' + esc( p.name ) + '</option>';
			} ).join( '' ) + '</select>'
			: ( team === null ? '<span class="zsv-form-note">Loading your colleagues\u2026</span>' : '<button type="button" class="zsv-link-btn" data-team="1">Your colleagues could not be loaded. Try again</button>' );
		return '<label class="zsv-field"><span>To</span>' + pick + '</label>' +
			'<label class="zsv-field"><span>Words to send</span><textarea data-field="text" rows="5" maxlength="4000">' + esc( d.text || '' ) + '</textarea></label>' +
			'<p class="zsv-form-note">Take out what they do not need. Select a part of the notes first to send only that.</p>' +
			tick( 'task', d.task, 'It is a task: it stays open until it is marked complete' ) + formEnd( 'Send', d );
	}

	function excludeHtml( r, d ) {
		return '<label class="zsv-field"><span>' + esc( 'Why should ' + ( r.name || 'this customer' ) + ' get no survey?' ) + '</span><textarea data-field="reason" rows="2" maxlength="1000">' + esc( d.reason || '' ) + '</textarea></label>' +
			tick( 'permanent', d.permanent, 'Also after later jobs, for good' ) +
			'<p class="zsv-form-note">No survey email goes to them. The reason is noted in the CRM too.</p>' + formEnd( 'Leave out', d );
	}

	function reviewHtml( d, places ) {
		return '<label class="zsv-field"><span>Where did they leave it?</span><select data-field="source"><option value="">Choose a place</option>' +
			Object.keys( places || {} ).map( function ( k ) {
				return '<option value="' + esc( k ) + '"' + ( k === d.source ? ' selected' : '' ) + '>' + esc( places[ k ] ) + '</option>';
			} ).join( '' ) + '</select></label>' +
			'<p class="zsv-form-note">Their lead is also marked as Won in the CRM.</p>' + formEnd( 'Record review', d );
	}

	/** One thing that was passed on. d: what somebody is typing to end it, when they are. customer: named only among one's own tasks. */
	function passedHtml( f, d, customer ) {
		var kind = f.task ? ( f.auto ? 'Task, made from the call note' : 'Task' ) : 'Note';
		var who = f.auto ? ( customer ? '' : 'for ' + f.to ) : 'from ' + f.from + ( customer ? '' : ' to ' + f.to );   // nobody wrote one the site made
		return '<div class="zsv-passed" data-task="' + ( parseInt( f.id, 10 ) || 0 ) + '">' +
			'<div class="zsv-passed-head"><strong>' + esc( customer || kind ) + '</strong> <span>' + esc( [ customer ? kind : '', who ].filter( Boolean ).join( ' ' ) + ', ' + f.day ) + '</span></div>' +
			'<div class="zsv-passed-text">' + esc( f.text ) + '</div>' +
			( f.task && ! f.open ? '<div class="zsv-passed-done">' + esc( 'Complete' + ( f.done_on ? ', ' + f.done_on : '' ) + ( f.note ? ': ' + f.note : '' ) ) + '</div>' : '' ) +
			( f.open && ! f.mine ? '<div class="zsv-passed-open">Open</div>' : '' ) +
			( f.mine ? '<label class="zsv-field"><span>What was done (optional)</span><input type="text" data-field="note" maxlength="1000" value="' + esc( ( d || {} ).note || '' ) + '"></label>' +
				'<p class="zsv-form-say" role="status">' + esc( ( d || {} ).say || '' ) + '</p>' +
				'<button type="button" class="zsv-btn zsv-btn-secondary zsv-btn-sm" data-complete="1">Mark complete</button>' : '' ) + '</div>';
	}

	function historyHtml( list, notes ) {
		if ( ! ( list || [] ).length ) { return ''; }
		return '<h4 class="zsv-card-h">' + esc( 'Passed on (' + list.length + ')' ) + '</h4>' + list.map( function ( f ) { return passedHtml( f, ( notes || {} )[ f.id ] ); } ).join( '' );
	}

	/** The words after a note was passed on: who has it, and which way they were told. */
	function forwardedText( d ) {
		var how = d.notified && d.messaged ? ' They got a notice and a direct message.' : ( d.notified ? ' They got a notice.' : ( d.messaged ? ' They got a direct message.' : ' They could not be told: tell them yourself.' ) );
		return ( d.task ? 'Given to ' : 'Sent to ' ) + ( d.to || 'your colleague' ) + ( d.task ? ' as a task.' : '.' ) + how;
	}

	/* ── on the page ────────────────────────────────────────────────────────────────── */

	/**
	 * page: list and tasks (elements), request(), busy(), row( id ), reload(), places.
	 * Answers { body( row ), opened( id ), loadTasks() }.
	 */
	function attach( page ) {
		var cards = {};    // customer => what the site keeps of them, false while it is asked for, or { error }
		var drafts = {};   // customer => { open, forward: {}, exclude: {}, review: {} }
		var ends = {};     // task => { note, say }
		var team = null, asked = false;
		var picked = { id: 0, text: '', gone: 0 };

		function draft( id ) {
			return drafts[ id ] || ( drafts[ id ] = { open: '', forward: {}, exclude: {}, review: {} } );
		}
		function num( el, name ) { return el ? parseInt( el.getAttribute( name ), 10 ) || 0 : 0; }
		function idOf( el ) { return num( el.closest( '.zsv-row' ), 'data-id' ); }
		function mark() {
			var s = '';
			while ( s.length < 20 ) { s += Math.random().toString( 36 ).slice( 2 ); }
			return s.slice( 0, 20 );
		}

		function cardHtml( id ) {
			var c = cards[ id ];
			if ( ! c ) { return '<p class="zsv-form-note">Loading\u2026</p>'; }
			return c.error ? '<button type="button" class="zsv-link-btn" data-again="1">' + esc( c.error + ' Try again' ) + '</button>' : factsHtml( c );
		}
		function formHtml( r ) {
			var d = draft( r.id );
			if ( d.open === 'forward' ) { return forwardHtml( d.forward, team ); }
			if ( d.open === 'exclude' ) { return excludeHtml( r, d.exclude ); }
			return d.open === 'review' ? reviewHtml( d.review, page.places ) : ( d.say ? '<p class="zsv-form-say" role="status">' + esc( d.say ) + '</p>' : '' );
		}
		function historyOf( id ) { return cards[ id ] && ! cards[ id ].error ? historyHtml( cards[ id ].forwards, ends ) : ''; }

		/** Draw one piece of a customer's card again; nothing when the customer is not on the page any more. */
		function draw( id, piece ) {
			var row = page.list.querySelector( '.zsv-row[data-id="' + id + '"]' ), r = page.row( id );
			var el = row ? row.querySelector( '.zsv-card-' + piece ) : null;
			if ( ! el || ! r ) { return null; }
			el.innerHTML = piece === 'facts' ? cardHtml( id ) : ( piece === 'form' ? formHtml( r ) : ( piece === 'tools' ? toolsHtml( r, draft( id ).open ) : historyOf( id ) ) );
			return el;
		}

		function load( id ) {
			if ( cards[ id ] === false ) { return Promise.resolve(); }   // it is being asked for
			var had = cards[ id ];
			cards[ id ] = false;
			if ( ! had ) { draw( id, 'facts' ); }
			return page.request( 'zsv_card', { lead_id: id } ).then( function ( d ) {
				cards[ id ] = d || {};
			}, function ( e ) {
				cards[ id ] = had && ! had.error ? had : { error: ( e && e.message ) || 'The details could not be loaded.' };
			} ).then( function () { draw( id, 'facts' ); draw( id, 'history' ); } );
		}

		function loadTeam( id ) {
			if ( asked ) { return; }
			asked = true;
			team = null;
			page.request( 'zsv_team', {} ).then( function ( d ) { team = Array.isArray( d ) ? d : []; }, function () { team = false; asked = false; } ).then( function () {
				Object.keys( drafts ).forEach( function ( k ) { if ( drafts[ k ].open === 'forward' ) { page.keepFocus( function () { draw( parseInt( k, 10 ), 'form' ); } ); } } );
			} );
			draw( id, 'form' );
		}

		function openForm( id, form ) {
			var d = draft( id ), r = page.row( id ) || {};
			d.say = '';
			d.open = d.open === form ? '' : form;
			if ( d.open === 'forward' ) {
				var f = d.forward;
				var part = picked.id === id && ( ! picked.gone || Date.now() - picked.gone < 1500 ) ? picked.text : '';
				if ( ! f.typed || ( part && window.confirm( 'Replace the words you wrote with the part you selected?' ) ) ) {
					f.text = part || r.notes || '';
					f.typed = false;
				}
				f.press = f.press || mark();
				loadTeam( id );
			}
			if ( d.open === 'exclude' && d.exclude.permanent === undefined ) { d.exclude.permanent = false; }
			draw( id, 'tools' );
			var el = draw( id, 'form' );
			var first = d.open && el ? el.querySelector( '[data-field]' ) : null;
			if ( first && first.focus ) { first.focus(); }
		}

		/** Say something in the open form of a customer without drawing it again: what is typed stays under the cursor. */
		function tell( id, d, words ) {
			d.say = words;
			var row = page.list.querySelector( '.zsv-row[data-id="' + id + '"]' ), p = row ? row.querySelector( '.zsv-card-form .zsv-form-say' ) : null;
			if ( p ) { p.textContent = words; }
		}

		/** A form's button. The answer goes to the customer the form was for. */
		function go( id, btn ) {
			var all = draft( id ), form = all.open, d = all[ form ];
			if ( ! d ) { return; }
			var job = null;
			if ( form === 'forward' ) {
				if ( ! d.to || ! String( d.text || '' ).trim() ) { tell( id, d, 'Choose a colleague and the words to send.' ); return; }
				var full = String( d.text ).trim() === String( ( page.row( id ) || {} ).notes || '' ).trim();
				job = [ 'zsv_forward_note', { lead_id: id, to: d.to, text: d.text, full: full ? 1 : '', task: d.task ? 1 : '', press: d.press } ];
			} else if ( form === 'exclude' ) {
				if ( ! String( d.reason || '' ).trim() ) { tell( id, d, 'Please write a reason.' ); return; }
				job = [ 'zsv_exclude', { lead_id: id, reason: d.reason, permanent: d.permanent ? 1 : '' } ];
			} else {
				if ( ! d.source ) { tell( id, d, 'Choose where the review was left.' ); return; }
				job = [ 'zsv_mark_reviewed', { lead_id: id, source: d.source } ];
			}
			tell( id, d, '' );
			page.busy( btn, function () {
				return page.request( job[ 0 ], job[ 1 ] ).then( function ( a ) {
					a = a || {};
					all[ form ] = {};
					if ( all.open === form ) { all.open = ''; }
					all.say = form === 'forward' ? forwardedText( a ) : ( form === 'exclude' ? a.message || 'Left out of surveys.' : 'Review recorded.' + ( a.won === false ? ' The CRM is told later.' : '' ) );
					if ( form === 'forward' ) {
						draw( id, 'tools' ); draw( id, 'form' );
						return Promise.all( [ load( id ), loadTasks() ] );
					}
					delete cards[ id ];
					return page.reload();
				}, function ( e ) {
					tell( id, d, ( e && e.message ) || 'That did not work. Nothing was lost: try again.' );
				} );
			} );
		}

		/* ── a person's own tasks ── */

		var mine = [];
		function drawTasks() {
			if ( ! page.tasks ) { return; }
			page.tasks.hidden = ! mine.length;
			page.tasks.innerHTML = mine.length ? '<h4 class="zsv-card-h">' + esc( mine.length === 1 ? 'You have 1 open task' : 'You have ' + mine.length + ' open tasks' ) + '</h4>' + mine.map( function ( f ) { return passedHtml( f, ends[ f.id ], f.customer ); } ).join( '' ) : '';
		}
		function loadTasks() {
			if ( ! page.tasks ) { return Promise.resolve(); }
			return page.request( 'zsv_my_tasks', {} ).then( function ( d ) {
				mine = Array.isArray( d ) ? d : [];
				page.keepFocus( drawTasks );
			}, function () { /* what is shown stays */ } );
		}

		function complete( btn ) {
			var box = btn.closest( '.zsv-passed' ), id = num( box, 'data-task' ), d = ends[ id ] || ( ends[ id ] = {} );
			var row = btn.closest( '.zsv-row' ), lead = row ? num( row, 'data-id' ) : ( mine.filter( function ( f ) { return f.id === id; } )[ 0 ] || {} ).lead;
			page.busy( btn, function () {
				return page.request( 'zsv_complete_task', { id: id, note: d.note || '' } ).then( function () {
					delete ends[ id ];
					return Promise.all( [ loadTasks(), lead && cards[ lead ] ? load( lead ) : null ] );
				}, function ( e ) {
					d.say = ( e && e.message ) || 'That did not work. Try again.';
					var p = box.querySelector( '.zsv-form-say' );
					if ( p ) { p.textContent = d.say; }
				} );
			} );
		}

		/* ── what a person does ── */

		function typed( e ) {
			var el = e.target, field = el && el.getAttribute ? el.getAttribute( 'data-field' ) : '';
			if ( ! field ) { return; }
			var value = el.type === 'checkbox' ? !! el.checked : el.value;
			var box = el.closest( '.zsv-passed' );
			if ( box ) {
				var t = num( box, 'data-task' );
				( ends[ t ] || ( ends[ t ] = {} ) )[ field ] = value;
				return;
			}
			var all = draft( idOf( el ) );
			if ( ! all.open ) { return; }
			all[ all.open ][ field ] = value;
			if ( field === 'text' ) { all.forward.typed = true; }
			if ( all.open === 'forward' ) { all.forward.press = mark(); }   // other words are another press
		}
		function clicked( e ) {
			var b = e.target && e.target.closest ? e.target.closest( 'button' ) : null;
			if ( ! b || b.disabled ) { return; }
			if ( b.getAttribute( 'data-complete' ) ) { complete( b ); return; }
			if ( ! b.closest( '.zsv-row' ) ) { return; }
			var id = idOf( b );
			if ( b.getAttribute( 'data-form' ) ) { openForm( id, b.getAttribute( 'data-form' ) ); }
			else if ( b.getAttribute( 'data-cancel' ) ) { openForm( id, draft( id ).open ); }
			else if ( b.getAttribute( 'data-go' ) ) { go( id, b ); }
			else if ( b.getAttribute( 'data-again' ) ) { load( id ); }
			else if ( b.getAttribute( 'data-team' ) ) { loadTeam( id ); }
		}
		[ page.list, page.tasks ].forEach( function ( el ) {
			if ( ! el ) { return; }
			el.addEventListener( 'click', clicked );
			el.addEventListener( 'input', typed );
			el.addEventListener( 'change', typed );
		} );

		// A part of the notes that is selected. Pressing a button lets a phone's selection go a moment before the press counts.
		document.addEventListener( 'selectionchange', function () {
			var s = window.getSelection ? window.getSelection() : null, text = s ? String( s ).trim() : '';
			var node = s ? s.anchorNode : null;
			var at = node && node.nodeType === 3 ? node.parentNode : node;
			var notes = text && at && at.closest ? at.closest( '.zsv-row-notes' ) : null;
			if ( notes ) {
				picked = { id: idOf( notes ), text: text, gone: 0 };
			} else if ( ! picked.gone ) {
				picked.gone = Date.now();
			}
		} );

		return {
			/** The parts of a customer's panel around the notes: { before, after }. */
			body: function ( r ) {
				return {
					before: '<div class="zsv-card-steps">' + stepsHtml( r ) + whyHtml( r ) + '</div>',
					after: '<div class="zsv-card-tools">' + toolsHtml( r, draft( r.id ).open ) + '</div><div class="zsv-card-form">' + formHtml( r ) + '</div>' +
						'<div class="zsv-card-facts">' + cardHtml( r.id ) + '</div><div class="zsv-card-history">' + historyOf( r.id ) + '</div>'
				};
			},
			/** The panel was opened, or drawn open again. */
			opened: load,
			loadTasks: loadTasks
		};
	}

	window.ZSVCard = {
		stepsHtml: stepsHtml,
		factsHtml: factsHtml,
		toolsHtml: toolsHtml,
		passedHtml: passedHtml,
		forwardedText: forwardedText,
		attach: attach
	};
} )();
