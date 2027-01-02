/*
 * Zorderz Estimates — widget behaviour.
 *
 * Drives the tab shell and the open/history lists (New estimate is new.js).
 * All money/scope/convention decisions happen SERVER-SIDE.
 * No product, price, customer or place literal lives here — everything is data from the
 * server, which reads it from the Item Engine, Party and Doc Conventions.
 *
 * Each estimate on a list is one box: its row and, under it, its follow-up (followup.js draws
 * that part: ZESTFollowup.decorate). Estimates a customer declined fold into "Declined estimates"
 * at the foot of Open, and those resting in the follow-up rhythm (or older) into "Resting". A row says what the estimate
 * comes to, its day, how it stands, and what is missing (a price, an email address); the ones without prices come first,
 * and a list that holds several people's can be narrowed to one of them. What the billing system has not taken (row.apart)
 * is folded apart, and a line says what the Open list leaves out (`left`). An earlier version of an estimate (row.older, on
 * the history) opens the estimate as it is now.
 *
 * For the owner and administrators (zestWidget.book) History is an overview and there is an Invoices tab: book.js
 * draws both, and the rows of Open say who sold each estimate, where, and the main thing sold.
 *
 * For an account in Privacy View (zestWidget.privacyView) the widget is look-only: it sends
 * nothing but the two list reads, and a row opens the look-only sheet (privacy-view.js).
 *
 * Test estimates (the open list's `tests`) are never among the rows: the account that makes them has them in its own
 * panel (privacy-view.js), its administrator folded at the foot of Open. Such a row carries data-test, by which another
 * app that adds a button to the rows knows to leave it alone.
 */
( function () {
	'use strict';

	var cfg = window.zestWidget || {};
	var root = document.getElementById( 'zest-widget' );
	// A setting arrives as the server's page sends it: true, 1 or "1".
	var pv = cfg.privacyView === true || cfg.privacyView === 1 || cfg.privacyView === '1';
	var LOOK = [ 'zest_list_open', 'zest_history' ];

	// Idempotency guard: a fallback boot may inject a second copy of this file.
	// If the widget is already mounted, do nothing (no double listeners/renders).
	if ( root && root.getAttribute( 'data-zest-mounted' ) === '1' ) { return; }

	// The theme's renderWidgets() can put the widget on the page after this script ran. Then
	// it waits for the theme's "zdz_widgets_rendered" event (and DOMContentLoaded, and a short
	// poll) and starts once the markup is there.
	if ( ! root ) {
		var booted = false;
		var tryBoot = function () {
			if ( booted ) { return; }
			root = document.getElementById( 'zest-widget' );
			if ( root ) { booted = true; start(); }
		};
		document.addEventListener( 'zdz_widgets_rendered', tryBoot );
		document.addEventListener( 'DOMContentLoaded', tryBoot );
		var polls = 0;
		var iv = setInterval( function () {
			tryBoot();
			if ( booted || ++polls > 40 ) { clearInterval( iv ); } // ~10s max
		}, 250 );
		return;
	}

	start();

	// Everything below is wrapped so it runs either immediately (widget HTML
	// already in the DOM) or deferred (the race above).
	function start() {
		// Mark mounted so a second (fallback-injected) copy no-ops at the guard.
		if ( root.getAttribute( 'data-zest-mounted' ) === '1' ) { return; }
		root.setAttribute( 'data-zest-mounted', '1' );

	function post( action, data ) {
		// Look only: nothing but the two list reads ever leaves this file for an account in Privacy View.
		if ( pv && LOOK.indexOf( action ) === -1 ) {
			return Promise.resolve( { success: false, data: { message: 'Not available in Privacy View.' } } );
		}
		var body = new FormData();
		body.append( 'action', action );
		body.append( 'nonce', cfg.nonce );
		Object.keys( data || {} ).forEach( function ( k ) {
			var v = data[ k ];
			if ( Array.isArray( v ) ) { v.forEach( function ( x ) { body.append( k + '[]', x ); } ); return; }
			body.append( k, typeof v === 'object' ? JSON.stringify( v ) : v );
		} );
		return fetch( cfg.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.json(); } )
			.catch( function () { return { success: false, lost: true, data: { message: 'Request failed. Please try again.' } }; } );
	}

	function esc( s ) {
		var d = document.createElement( 'div' );
		d.textContent = s == null ? '' : String( s );
		return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
	}

	function money( n ) {
		var v = parseFloat( n || 0 );
		if ( isNaN( v ) ) { return ''; }
		if ( window.ZDZ && window.ZDZ.ui && window.ZDZ.ui.money ) { return window.ZDZ.ui.money( v ); }   // the business's own money
		return v.toLocaleString( undefined, { style: 'currency', currency: 'USD' } );
	}

	// The owner's lists: the server's word, asked when needed (their script comes after this one).
	function bookOn() { return ! pv && ( cfg.book === true || cfg.book === 1 || cfg.book === '1' ) && !! window.ZESTBook; }

	/* ---- tabs ---- */
	root.querySelectorAll( '.zest-w-tab' ).forEach( function ( tab ) {
		tab.addEventListener( 'click', function () {
			var name = tab.getAttribute( 'data-tab' );
			root.querySelectorAll( '.zest-w-tab' ).forEach( function ( t ) { t.classList.toggle( 'is-active', t === tab ); } );
			root.querySelectorAll( '.zest-w-panel' ).forEach( function ( p ) {
				p.classList.toggle( 'is-active', p.getAttribute( 'data-panel' ) === name );
			} );
			if ( name === 'open' ) { loadList( 'zest_list_open', 'zest-open-list' ); }
			var panel = root.querySelector( '.zest-w-panel[data-panel="' + name + '"]' );
			if ( name === 'history' && bookOn() ) { window.ZESTBook.history( panel ); }
			else if ( name === 'history' ) { loadList( 'zest_history', 'zest-history-list' ); }
			if ( name === 'invoices' && bookOn() ) { window.ZESTBook.invoices( panel ); }
		} );
	} );

	/* ---- lists ---- */
	var folds = {};   // which folded groups the person left open, kept when the list is drawn again
	var whose = {};   // the person a list is narrowed to, kept likewise

	/** The right side: the amount (for somebody who sees prices), the status in words, and what is missing. */
	function rightHtml( r ) {
		var missing = function ( w ) { return '<span class="zest-badge is-missing">' + w + '</span>'; };
		return '<div class="zest-row-right">'
			+ ( typeof r.total === 'number' && ! r.needs_price ? '<span class="zest-row-amount">' + esc( money( r.total ) ) + '</span>' : '' )
			+ '<span class="zest-badge">' + esc( r.state || r.word || r.status ) + '</span>'
			+ ( r.needs_price && ! pv ? missing( 'Needs a price' ) : '' ) + ( r.needs_email && ! pv ? missing( 'Needs email' ) : '' ) + '</div>';
	}

	function rowHtml( r ) {
		var facts = bookOn() ? window.ZESTBook.facts( r ) : '';
		return '<div class="zest-row" data-id="' + esc( r.older || r.id ) + '" data-number="' + esc( r.number ) + '"' + ( r.state ? ' data-test="1"' : '' ) + ( r.unsent ? ' data-unsent="1"' : '' ) + ' role="button" tabindex="0">'
			+ '<div><div class="zest-row-name">' + esc( r.customer || 'Estimate' ) + ( r.test && pv ? ' <span class="zest-w-pv-test">test</span>' : '' ) + '</div>'
			+ facts
			+ '<div class="zest-row-sub">' + [ r.number ? '#' + r.number : ( r.needs_price ? 'stub' : 'no number yet' ), r.when, r.items + ( Number( r.items ) === 1 ? ' item' : ' items' ), facts ? '' : ( r.who || [] ).join( ', ' ), r.older ? 'an earlier version' : '' ].filter( Boolean ).map( esc ).join( ' &middot; ' ) + '</div></div>'
			+ rightHtml( r ) + '</div>';
	}

	/** One estimate, one box: the row, and under it the strip its follow-up is drawn in. */
	function cardHtml( r ) {
		return '<div class="zest-fu-card">' + rowHtml( r ) + ( r.older ? '' : '<div class="zest-fu-strip" data-fu-id="' + esc( r.id ) + '"></div>' ) + '</div>';
	}

	/** A folded group at the foot of the list, or '' when it has none. */
	function foldHtml( key, title, rows, one ) {
		return rows.length ? '<details class="zest-fu-' + key + '"' + ( folds[ key ] ? ' open' : '' ) + '><summary>' + title + ' (' + rows.length + ')</summary>'
			+ rows.map( one || cardHtml ).join( '' ) + '</details>' : '';
	}

	/**
	 * The list's markup. With follow-ups: a box per estimate, and on Open the declined ones folded at the foot, and the ones
	 * the server says are off the follow-up list (resting, or older) in a group of their own.
	 */
	function listHtml( rows, withFollowups, isOpenList ) {
		if ( ! isOpenList ) { return rows.map( withFollowups ? cardHtml : rowHtml ).join( '' ); }
		var one = withFollowups ? cardHtml : rowHtml, live = [], declined = [], resting = [], apart = [];
		rows.forEach( function ( r ) {
			( r.declined ? declined : r.apart ? apart : ( r.follow && r.follow.line && ! r.follow.on_list && ! r.needs_price ? resting : live ) ).push( r );
		} );
		var unpriced = live.filter( function ( r ) { return r.needs_price; } ), priced = live.filter( function ( r ) { return ! r.needs_price; } );
		return ( unpriced.length ? '<div class="zest-list-head">Needs a price (' + unpriced.length + ')</div>' + unpriced.map( one ).join( '' ) + ( priced.length ? '<div class="zest-list-head">Open (' + priced.length + ')</div>' : '' ) : '' )
			+ priced.map( one ).join( '' ) + foldHtml( 'declined', 'Declined estimates', declined, one ) + foldHtml( 'resting', 'Resting, no answer for a while', resting, one )
			+ foldHtml( 'apart', 'Not in the billing system, not counted', apart, one );
	}

	/** What the Open list leaves out, for the owner and administrators; '' when it leaves out nothing. */
	function leftHtml( left ) {
		var out = [];
		if ( left && left.done ) { out.push( left.done + ' accepted or invoiced' ); }
		if ( left && left.gone ) { out.push( left.gone + ' deleted or archived in the billing system' ); }
		return out.length ? '<div class="zest-empty">Each estimate is here once. Not listed: ' + esc( out.join( ' \u00b7 ' ) ) + '.</div>' : '';
	}

	/** Whose estimates: a choice where the list holds those of two people or more. */
	function whoseHtml( elId, people ) {
		if ( ! people || people.length < 2 ) { return ''; }
		return '<div class="zest-list-tools"><select class="zest-input" data-whose aria-label="Whose estimates"><option value="">Everybody\u2019s</option>'
			+ people.map( function ( p ) { return '<option value="' + esc( p ) + '"' + ( whose[ elId ] === p ? ' selected' : '' ) + '>' + esc( p ) + '</option>'; } ).join( '' ) + '</select></div>';
	}

	function loadList( action, elId, again ) {
		var el = document.getElementById( elId );
		if ( ! el ) { return; }
		// Drawn again after a follow-up was recorded: what is there stays until the new list arrives.
		if ( ! again ) { el.innerHTML = '<div class="zest-empty zest-loading">Loading&hellip;</div>'; }
		post( action, {} ).then( function ( res ) { drawList( res, elId, action ); } );
	}

	/** A sentence in the site's language (window.zestWords, from ZEST_Script_Words). */
	function T( text ) { return ( window.zestWords || {} )[ text ] || text; }

	/** Nothing on it. One person gets the button that fills it: an empty list is the first thing somebody new sees here. */
	function emptyHtml( open ) {
		if ( ! open || pv || ! ( cfg.solo === true || cfg.solo === 1 || cfg.solo === '1' ) ) { return '<div class="zest-empty">Nothing here yet.</div>'; }
		return '<div class="zest-empty">' + esc( T( 'No open estimates.' ) ) + '</div><div class="zest-empty"><button type="button" class="zest-btn zest-btn-primary" data-first>' + esc( T( 'New estimate' ) ) + '</button></div>';
	}

	/** The list as the server answered it, narrowed to whoever was picked. */
	function drawList( res, elId, action ) {
		var el = document.getElementById( elId );
		if ( ! el ) { return; }
		if ( ! res || ! res.success ) {
			el.innerHTML = '<div class="zest-empty">Could not load.</div>';
			return;
		}
		var data = res.data || {};
		var rows = data.rows || [];
		var reload = function () { loadList( action, elId, true ); };
		if ( pv && action === 'zest_list_open' && window.ZESTPrivacyView && window.ZESTPrivacyView.tests ) { window.ZESTPrivacyView.tests( data, reload ); }
		if ( ( data.people || [] ).indexOf( whose[ elId ] ) === -1 ) { whose[ elId ] = ''; }
		var mine = whose[ elId ] ? rows.filter( function ( r ) { return ( r.who || [] ).indexOf( whose[ elId ] ) !== -1; } ) : rows;
		var fu = !! data.followups && !! window.ZESTFollowup && mine.length > 0;
		el.innerHTML = whoseHtml( elId, pv ? [] : data.people )
			+ ( mine.length ? listHtml( mine, fu, action === 'zest_list_open' ) : emptyHtml( action === 'zest_list_open' ) )
			+ ( data.more ? '<div class="zest-empty">Only the newest ' + rows.length + ' are shown.</div>' : '' ) + ( whose[ elId ] ? '' : leftHtml( data.left ) )
			+ foldHtml( 'tests', 'Test estimates', ( ! pv && data.tests ) || [], rowHtml );
		var first = el.querySelector( '[data-first]' );
		if ( first ) { first.addEventListener( 'click', function () { var tab = root.querySelector( '[data-tab="new"]' ); if ( tab ) { tab.click(); } } ); }
		var pick = el.querySelector( '[data-whose]' );
		if ( pick ) { pick.addEventListener( 'change', function () { whose[ elId ] = pick.value; drawList( res, elId, action ); } ); }
		[ 'declined', 'resting', 'apart', 'tests' ].forEach( function ( key ) {
			var fold = el.querySelector( '.zest-fu-' + key );
			if ( fold ) { fold.addEventListener( 'toggle', function () { folds[ key ] = fold.open; } ); }
		} );
		if ( fu ) { window.ZESTFollowup.decorate( el, data, reload ); }
	}

	// Look only: a row opens the look-only sheet. (The editor's script, which opens a row otherwise, is not loaded.)
	if ( pv ) {
		var look = function ( e ) {
			var row = e.target.closest ? e.target.closest( '#zest-open-list .zest-row, #zest-history-list .zest-row' ) : null;
			if ( ! row || ! row.getAttribute( 'data-id' ) || ! window.ZESTPrivacyView ) { return; }
			if ( e.type === 'keydown' ) {
				if ( e.key !== 'Enter' && e.key !== ' ' ) { return; }
				e.preventDefault();
			}
			window.ZESTPrivacyView.open( row.getAttribute( 'data-id' ) );
		};
		root.addEventListener( 'click', look );
		root.addEventListener( 'keydown', look );
	}

	/* initial load, and again when another of this app's screens changed an estimate */
	( window.zdzWhenShown || function ( el, fn ) { fn(); } )( root, function () { loadList( 'zest_list_open', 'zest-open-list' ); } );
	root.addEventListener( 'zest_open_changed', function () {
		loadList( 'zest_list_open', 'zest-open-list', true );
		if ( ! bookOn() && root.querySelector( '.zest-w-panel.is-active[data-panel="history"]' ) ) { loadList( 'zest_history', 'zest-history-list', true ); }
	} );
	}
}() );
