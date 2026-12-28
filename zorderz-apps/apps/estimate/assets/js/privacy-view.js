/*
 * Zorderz Estimates - for an account in Privacy View: one estimate to look at, and its own test estimates.
 *
 * Loaded only for that account (ZEST_Privacy_View::render_widget()). On the theme's kit of parts (ZDZ.ui: ajax, sheet,
 * busy, loadingHtml). Everything the server sends is escaped.
 *
 *   ZESTPrivacyView.open( id )             asks zest_pv_estimate { id } - this site's copy of the estimate, already made
 *                                          safe by the server (the customer, the number and every team member are codes;
 *                                          no email, phone, town, price, or anything a person typed or dictated is sent:
 *                                          a line is its quantity, not its words) - and draws it, with no control that
 *                                          changes anything.
 *   ZESTPrivacyView.tests( data, reload )  where an administrator switched them on: the panel that dictates a test
 *                                          estimate, shows what was read and makes it, and under it the ones the account
 *                                          has (the open list's `tests`), each to look at, to send to its administrator
 *                                          and to remove. Without the panel's holder in the page nothing is drawn.
 *
 * The page brings the panel as an empty holder and every fixed word of it is written here: the platform reads the page
 * itself for names, and would code a word of it that is also a customer's name. It does not read this file.
 */
( function () {
	'use strict';

	var STATUS = { created: 'Created', stub: 'Stub', open: 'Open', updated: 'Updated', sent: 'Sent', accepted: 'Accepted', imported: 'Imported', converted: 'Invoiced' };

	function kit() { return ( window.ZDZ && window.ZDZ.ui ) ? window.ZDZ.ui : null; }
	function esc( s ) {
		return String( s == null ? '' : s ).replace( /[&<>"']/g, function ( c ) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ]; } );
	}
	/** A stored date and time, to the minute, as it is stored. */
	function at( s ) {
		var m = /^(\d{4}-\d{2}-\d{2})(?:[ T](\d{2}:\d{2}))?/.exec( String( s || '' ) );
		return m ? m[ 1 ] + ( m[ 2 ] ? ' ' + m[ 2 ] : '' ) : '';
	}
	function fact( label, value ) {
		return value ? '<div class="zest-pv-fact"><dt>' + esc( label ) + '</dt><dd>' + value + '</dd></div>' : '';
	}
	function qtyText( q ) {
		var n = Number( q );
		return isFinite( n ) ? String( Math.round( n * 1000 ) / 1000 ) : '';
	}

	function bodyHtml( e ) {
		e = e || {};
		var h = '<div class="zest-pv">';
		h += '<p class="zest-pv-head">' + ( e.kind === 'invoice' ? 'Invoice' : 'Estimate' ) + ( e.number ? ' #' + esc( e.number ) : '' )
			+ ( e.customer ? ' <span>&middot; ' + esc( e.customer ) + '</span>' : '' )
			+ ( e.test ? ' <span class="zest-w-pv-test">test</span>' : '' ) + '</p>';
		var place = [ e.street, e.state ].filter( function ( x ) { return !! x; } ).map( esc ).join( ', ' );
		h += '<dl class="zest-pv-facts">'
			+ fact( 'Salesperson', esc( e.salesperson || '' ) )
			+ fact( 'Status', esc( STATUS[ e.status ] || '' ) )
			+ fact( 'Created', esc( at( e.created ) ) )
			+ fact( 'Sent', esc( at( e.sent_at ) ) )
			+ fact( 'Approved', esc( at( e.approved_at ) ) + ( e.approved_at && e.approved_by ? ' by ' + esc( e.approved_by ) : '' ) )
			+ fact( 'Accepted', esc( at( e.accepted_at ) ) )
			+ fact( 'Place', place )
			+ fact( 'Email on file', e.has_email ? 'Yes' : 'No' )
			+ fact( 'Phone on file', e.has_phone ? 'Yes' : 'No' )
			+ fact( 'Billing system', e.in_billing ? 'Has this estimate' : 'Does not have it' )
			+ fact( 'CRM', e.in_crm ? 'Has a lead for it' : 'No lead on record' )
			+ '</dl>';
		if ( e.review ) {   // a test estimate of the account's own: what was made, as it was shown before
			return h + '<h3 class="zest-pv-sub">What was made</h3>' + reviewHtml( e.review ) + '<p class="zest-pv-muted">It stays on this site, and is not changed or followed up.</p></div>';
		}

		var lines = e.lines || [];
		if ( lines.length ) {
			h += '<div class="zest-pv-scroll"><table class="zest-pv-lines"><thead><tr><th scope="col">Line</th><th scope="col" class="zest-pv-num">Qty</th></tr></thead><tbody>';
			lines.forEach( function ( l, i ) {
				h += '<tr><td>' + ( i + 1 ) + ( l.words ? '' : ' <span class="zest-pv-muted">(no words)</span>' ) + '</td>'
					+ '<td class="zest-pv-num">' + esc( qtyText( l.qty ) ) + '</td></tr>';
			} );
			h += '</tbody></table></div>';
			h += '<p class="zest-pv-muted">What each line says, and its price, are not shown in Privacy View.</p>';
		} else {
			h += '<p class="zest-pv-muted">No lines on this site\'s copy of it.</p>';
		}
		if ( e.left_out ) { h += '<p class="zest-pv-muted">' + esc( e.left_out ) + ( e.left_out === 1 ? ' item was' : ' items were' ) + ' left off when it was read.</p>'; }

		h += '<h3 class="zest-pv-sub">Follow-up</h3>';
		var f = e.followup;
		if ( f && f.words ) {
			h += '<p>' + ( f.declined ? '<span class="zest-fu-tag">Declined</span> ' : '' ) + esc( f.words ) + '</p>';
			if ( f.doc_state === 'failed' ) { h += '<p class="zest-pv-muted">The line on the billing estimate was not written' + ( f.doc_why ? ' (' + esc( f.doc_why ) + ')' : '' ) + '.</p>'; }
			else if ( f.doc_state === 'skipped' ) { h += '<p class="zest-pv-muted">The billing system was left as it is' + ( f.doc_why ? ': ' + esc( f.doc_why ) : '' ) + '.</p>'; }
			else if ( f.doc_state === 'written' ) { h += '<p class="zest-pv-muted">The billing estimate has the short line.</p>'; }
		} else {
			h += '<p class="zest-pv-muted">None showing on the list.</p>';
		}
		var ours = e.followup_lines || [];
		if ( ours.length ) {
			h += '<p class="zest-pv-muted">In this site\'s copy of the notes:</p><ul class="zest-pv-ours">'
				+ ours.map( function ( l ) { return '<li>' + esc( l ) + '</li>'; } ).join( '' ) + '</ul>';
		}
		if ( e.notes_hidden ) {
			h += '<p class="zest-pv-muted">' + esc( e.notes_hidden ) + ( e.notes_hidden === 1 ? ' other line of notes is' : ' other lines of notes are' ) + ' not shown in Privacy View.</p>';
		}
		return h + '</div>';
	}

	function open( id ) {
		var k = kit();
		id = String( id == null ? '' : id );
		if ( ! k || ! /^[1-9]\d*$/.test( id ) ) { return; }
		var W = window.zestWidget || {};
		var sh = k.sheet( {
			title: 'Estimate, to look at',
			body: '<div data-pv-body>' + ( k.loadingHtml ? k.loadingHtml( 'Loading' ) : '<p>Loading</p>' ) + '</div>',
			actions: [ { label: 'Close' } ]
		} );
		k.ajax( 'zest_pv_estimate', { nonce: W.nonce || '', id: id }, { timeout: 30000 } ).then( function ( r ) {
			var b = sh && sh.el ? sh.el.querySelector( '[data-pv-body]' ) : null;
			if ( b ) { b.innerHTML = bodyHtml( ( r && r.estimate ) || {} ); }
		} ).catch( function ( err ) {
			var b = sh && sh.el ? sh.el.querySelector( '[data-pv-body]' ) : null;
			if ( b ) { b.innerHTML = '<p class="zest-fu-err" role="alert">' + esc( ( err && err.message ) || 'That did not open. Try again.' ) + '</p>'; }
		} );
	}

	/* ------------------------------------------------------------ test estimates */

	var T = { busy: false, key: '', job: '', ready: '', reload: null };   // job: being read; ready: read, and not made yet
	var NOT_READ = 'Those notes could not be worked through just now. Try again.';

	function el( id ) { return document.getElementById( id ); }

	/** A test estimate as the server says it back: { name, street, lines: [ { qty, product, size, priced } ], words_left_out }. */
	function reviewHtml( rv ) {
		rv = rv || {};
		var lines = rv.lines || [], left = parseInt( rv.words_left_out, 10 ) || 0;
		var h = '<dl class="zest-pv-facts">' + fact( 'Customer', esc( rv.name || '' ) ) + fact( 'Street', esc( rv.street || '' ) ) + '</dl>';
		if ( lines.length ) {
			h += '<div class="zest-pv-scroll"><table class="zest-pv-lines"><thead><tr><th scope="col" class="zest-pv-num">Qty</th><th scope="col">Product</th><th scope="col">Size</th><th scope="col">Price</th></tr></thead><tbody>'
				+ lines.map( function ( l ) {
					return '<tr><td class="zest-pv-num">' + esc( l.qty == null ? '' : qtyText( l.qty ) ) + '</td><td>' + esc( l.product || '' ) + '</td><td>' + esc( l.size || '' ) + '</td>'
						+ '<td>' + ( l.priced ? 'Yes' : '<strong>None</strong>' ) + '</td></tr>';
				} ).join( '' ) + '</tbody></table></div>';
		} else {
			h += '<p class="zest-pv-muted">No lines were read.</p>';
		}
		if ( left ) { h += '<p class="zest-pv-muted">' + left + ( left === 1 ? ' line of words is' : ' lines of words are' ) + ' not shown in Privacy View.</p>'; }
		return h;
	}

	/** One of the account's test estimates, with what may be done with it. */
	function mineHtml( r ) {
		var which = r.number ? ' #' + r.number : '';
		var b = function ( what, label, cls ) {
			return '<button type="button" class="zest-btn ' + cls + '" data-pvt-do="' + what + '" aria-label="' + esc( label + ', test estimate' + which ) + '">' + esc( label ) + '</button>';
		};
		return '<div class="zest-pvt-row" data-pvt-id="' + esc( r.id ) + '"><div><strong>' + esc( 'Test estimate' + which ) + '</strong>'
			+ ' <span class="zest-w-pv-test">' + ( r.accepted ? 'Accepted' : ( r.sent ? 'Sent' : 'Not sent' ) ) + '</span><div class="zest-pv-muted">' + esc( at( r.created ) ) + '</div></div>'
			+ '<div class="zest-action-row">' + b( 'look', 'Look', 'zest-btn-secondary' )
			+ ( r.sent || r.accepted ? '' : b( 'send', 'Send to my administrator', 'zest-btn-primary' ) )
			+ ( r.accepted ? '' : b( 'remove', 'Remove', 'zest-btn-secondary' ) ) + '</div></div>';
	}

	/** The panel, drawn once a page; null where the page has no holder for it. */
	function panel() {
		var root = el( 'zest-pvt' );
		if ( ! root || root.getAttribute( 'data-zest-pvt-on' ) === '1' ) { return root; }
		root.setAttribute( 'data-zest-pvt-on', '1' );
		root.setAttribute( 'aria-labelledby', 'zest-pvt-title' );
		root.innerHTML = '<h2 class="zest-pvt-title" id="zest-pvt-title">Test estimate</h2>'
			+ '<p class="zest-pv-muted">Dictate one as you would a real estimate. It is for a test customer and stays on this site, and only you and your administrator see it.</p>'
			+ '<label class="zest-pvt-label" for="zest-pvt-text">Your notes</label>'
			+ '<textarea class="zest-textarea" id="zest-pvt-text" rows="5" maxlength="6000" autocomplete="off" spellcheck="true"></textarea>'
			+ '<div class="zest-action-row"><button type="button" class="zest-btn zest-btn-primary" id="zest-pvt-read">Read it</button></div>'
			+ '<p class="zest-pvt-status" id="zest-pvt-status" role="status" aria-live="polite"></p>'
			+ '<div id="zest-pvt-review" hidden></div>'
			+ '<div class="zest-action-row" id="zest-pvt-next" hidden><button type="button" class="zest-btn zest-btn-primary" id="zest-pvt-create">Create test estimate</button></div>'
			+ '<div id="zest-pvt-mine" hidden></div>';
		T.ready = '';
		el( 'zest-pvt-text' ).addEventListener( 'input', function () { T.key = ''; } );   // other words are another press
		el( 'zest-pvt-read' ).addEventListener( 'click', function () { read( el( 'zest-pvt-read' ) ); } );
		el( 'zest-pvt-create' ).addEventListener( 'click', function () { create( el( 'zest-pvt-create' ) ); } );
		el( 'zest-pvt-mine' ).addEventListener( 'click', function ( e ) {
			var b = e.target && e.target.closest ? e.target.closest( '[data-pvt-do]' ) : null;
			var row = b ? b.closest( '[data-pvt-id]' ) : null;
			if ( row ) { ( { look: open, send: send, remove: remove } )[ b.getAttribute( 'data-pvt-do' ) ]( row.getAttribute( 'data-pvt-id' ), b ); }
		} );
		root.hidden = false;
		var note = document.querySelector( '#zest-widget [data-zest-pv-note]' );
		if ( note ) {
			note.textContent = 'Privacy View: the estimates here are to look at, and test estimates are made below. Customers and team members are shown as codes; emails, phones, prices and anything people typed or dictated are not shown.';
			note.hidden = false;
		}
		return root;
	}

	function say( msg, kind ) {
		var s = el( 'zest-pvt-status' );
		if ( ! s ) { return; }
		s.textContent = msg || '';
		s.className = 'zest-pvt-status' + ( kind ? ' is-' + kind : '' );
		if ( kind && s.scrollIntoView ) { s.scrollIntoView( { block: 'nearest' } ); }   // what was pressed may be further down
	}

	/** What was read or made (markup), and whether it may be made now. */
	function show( html, create ) {
		var box = el( 'zest-pvt-review' ), next = el( 'zest-pvt-next' );
		if ( box ) { box.innerHTML = html; box.hidden = ! html; }
		if ( next ) { next.hidden = ! create; }
	}

	function errText( err ) { return ( err && err.message ) ? String( err.message ) : 'That did not work. Try again.'; }

	/** No answer came back (the signal, the wait or the server): what was asked may have been done anyway. */
	function lost( err ) { return !! err && [ 'offline', 'timeout', 'server', 'response' ].indexOf( err.kind ) !== -1; }

	function ask( action, fields, ms ) {
		var k = kit(), body = { nonce: ( window.zestWidget || {} ).nonce || '' };
		if ( ! k ) { return Promise.reject( new Error( 'This needs a newer Zorderz theme. Reload the app.' ) ); }
		Object.keys( fields ).forEach( function ( f ) { body[ f ] = fields[ f ]; } );
		return k.ajax( action, body, { timeout: ms || 45000 } );
	}

	/**
	 * One thing at a time: `btn` shows it is working until the answer is there. Making and sending wait longer (90 s) than
	 * a host lets a request run, so its answer, or its end, comes first.
	 */
	function press( btn, action, fields, ms, done, failed ) {
		var k = kit(), work = function () { return ask( action, fields, ms ); };
		T.busy = true;
		( k && k.busy ? k.busy( btn, work ) : work() ).then( function ( r ) { T.busy = false; done( r || {} ); }, function ( err ) { T.busy = false; failed( err ); } );
	}

	/** Letters and digits the server knows a press by, so the same one sent again is read once. */
	function pressKey() {
		var s = '';
		while ( s.length < 24 ) { s += Math.random().toString( 36 ).slice( 2 ); }
		return s.slice( 0, 24 );
	}

	function read( btn ) {
		var box = el( 'zest-pvt-text' ), text = box ? String( box.value || '' ).trim() : '';
		if ( T.busy || T.job ) { return; }
		if ( ! text ) {
			say( 'Write the test estimate first, then try again.', 'err' );
			if ( box ) { box.focus(); }
			return;
		}
		T.ready = '';
		show( '', false );
		T.key = T.key || pressKey();
		say( 'Sending your notes…' );
		press( btn, 'zest_pv_parse', { text: text, client_key: T.key }, 0, function ( r ) {
			T.key = '';
			if ( ! r.job_id ) { say( NOT_READ, 'err' ); return; }
			T.job = String( r.job_id );
			say( 'Waiting to be read…' );
			poll( T.job, Date.now() );
		}, function ( err ) {
			if ( ! lost( err ) ) { T.key = ''; }   // after a lost answer the next press is the same one
			say( errText( err ), 'err' );
		} );
	}

	/**
	 * How the reading stands: every 1.5 s for 45 s, then every 3 s, for six minutes at most. A question that got no answer is
	 * asked again: the reading goes on without it.
	 */
	function poll( job, since ) {
		if ( job !== T.job ) { return; }
		var age = Date.now() - since;
		var again = function () { setTimeout( function () { poll( job, since ); }, age < 45000 ? 1500 : 3000 ); };
		var over = function ( msg ) { T.job = ''; say( msg, 'err' ); };
		if ( age > 360000 ) { over( 'The reading is taking too long. Try again in a minute.' ); return; }
		ask( 'zest_pv_status', { job_id: job } ).then( function ( r ) {
			if ( job !== T.job ) { return; }
			var st = r && r.status;
			if ( st === 'queued' || st === 'running' ) {
				say( st === 'running' ? 'Reading your notes…' : 'Waiting to be read…' );
				again();
			} else if ( st === 'done' ) {
				T.job = '';
				T.ready = job;
				show( '<h3 class="zest-pv-sub">What was read</h3>' + reviewHtml( r.review ), true );
				say( 'Read. Check it, then press Create test estimate.', 'ok' );
			} else {
				over( ( r && r.message ) || NOT_READ );
			}
		}, function ( err ) {
			if ( job !== T.job ) { return; }
			if ( lost( err ) ) { again(); } else { over( errText( err ) ); }
		} );
	}

	function create( btn ) {
		if ( T.busy || ! T.ready ) { return; }
		say( 'Making the test estimate…' );
		press( btn, 'zest_pv_create', { job_id: T.ready }, 90000, function ( r ) {
			T.ready = '';
			show( '<h3 class="zest-pv-sub">' + esc( 'Test estimate' + ( r.number ? ' #' + r.number : '' ) + ', made' ) + '</h3>' + reviewHtml( r.review ), false );
			say( 'Made. It is with your test estimates below.', 'ok' );
			refresh();
		}, function ( err ) {
			if ( ! lost( err ) ) { say( errText( err ), 'err' ); return; }
			T.ready = '';   // never asked for twice from here
			show( '', false );
			say( 'No answer came back, so it may have been made anyway. Look at your test estimates below before you read it again.', 'err' );
			refresh();
		} );
	}

	function send( id, btn ) {
		if ( T.busy ) { return; }
		say( 'Sending it to your administrator…' );
		press( btn, 'zest_pv_send', { estimate_id: id }, 90000, function ( r ) {
			say( r.sent ? 'Sent to your administrator only.' : 'It was not sent.', r.sent ? 'ok' : 'err' );
			refresh();
		}, function ( err ) {
			say( lost( err ) ? 'No answer came back, so it may have been sent anyway. Ask your administrator before you send it again.' : errText( err ), 'err' );
			if ( lost( err ) ) { refresh(); }
		} );
	}

	function remove( id, btn ) {
		if ( T.busy ) { return; }
		press( btn, 'zest_pv_remove', { estimate_id: id }, 0, function ( r ) {
			say( r.removed ? 'Removed.' : 'It was not removed.', r.removed ? 'ok' : 'err' );
			if ( ! T.ready && ! T.job ) { show( '', false ); }   // what was made goes with it; a reading made since stays
			refresh();
		}, function ( err ) {
			say( errText( err ), 'err' );
			if ( lost( err ) ) { refresh(); }
		} );
	}

	/** The open list is read again: it brings the account's test estimates, as the server has them. */
	function refresh() { if ( T.reload ) { T.reload(); } }

	function tests( data, reload ) {
		if ( typeof reload === 'function' ) { T.reload = reload; }
		var box = panel() ? el( 'zest-pvt-mine' ) : null;
		if ( ! box ) { return; }
		var here = box.contains( document.activeElement ), rows = ( data && data.tests ) || [];
		box.innerHTML = rows.length ? '<h3 class="zest-pv-sub" tabindex="-1">Your test estimates</h3>' + rows.map( mineHtml ).join( '' ) : '';
		box.hidden = ! rows.length;
		if ( here ) { ( box.querySelector( 'h3' ) || el( 'zest-pvt-read' ) ).focus(); }   // the button that was pressed is gone
	}

	// The page's widgets can arrive after this file has run.
	panel();
	document.addEventListener( 'zdz_widgets_rendered', panel );
	document.addEventListener( 'DOMContentLoaded', panel );

	window.ZESTPrivacyView = { open: open, tests: tests, _html: bodyHtml, _review: reviewHtml };
}() );
