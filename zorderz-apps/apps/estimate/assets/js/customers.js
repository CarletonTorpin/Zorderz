/*
 * The customers of somebody who works alone (ZEST_Customers): found by name in the search on home, and each on one sheet with how
 * to reach them, what was written for them, and the two things one does next: an estimate, and a visit.
 *
 *   window.ZDZFind             the search on home asks every function in it: q => a promise of [ { name, more, icon, run } ]
 *   event zest_customers       all of them
 *   ZESTCustomers.open( key )  one of them
 *
 * All words are the server's (zestCustomers.text), and all of it is written as text, never as markup.
 */
( function () {
	'use strict';

	var d = document, T = ( window.zestCustomers || {} ).text || {};

	function ui() { return window.ZDZ && window.ZDZ.ui; }
	function el( tag, cls, text ) { var n = d.createElement( tag ); if ( cls ) { n.className = cls; } if ( text !== undefined && text !== null ) { n.textContent = text; } return n; }
	function ask( action, data ) { return ui().ajax( action, Object.assign( { nonce: ( window.zestWidget || {} ).nonce }, data || {} ) ); }
	function fill( s, v ) { return String( s || '' ).replace( '%s', v ); }
	function icon( name ) { var i = el( 'i' ); i.setAttribute( 'data-lucide', name ); i.setAttribute( 'aria-hidden', 'true' ); return i; }
	function icons() { if ( typeof window.refreshIcons === 'function' ) { window.refreshIcons(); } }
	function line( p ) { return [ p.street, p.city, [ p.state, p.zip ].filter( Boolean ).join( ' ' ) ].filter( Boolean ).join( ', ' ); }
	function go( api, fn ) { return function () { api.close( 'go' ); setTimeout( fn, 280 ); }; }

	function row( title, sub, side, loud, fn ) {
		var b = el( 'button', 'zest-cu-row' ), words = el( 'span', 'zest-cu-words' );
		b.type = 'button';
		words.appendChild( el( 'span', 'zest-cu-name', title ) );
		if ( sub ) { words.appendChild( el( 'span', 'zdz-day-sub', sub ) ); }
		b.appendChild( words );
		if ( side ) { b.appendChild( el( 'span', 'zest-cu-side' + ( loud ? ' is-loud' : '' ), side ) ); }
		b.appendChild( icon( 'chevron-right' ) );
		b.addEventListener( 'click', fn );
		return b;
	}

	function open( key ) {
		var body = el( 'div', 'zest-cu' ), api = ui().sheet( { title: T.customer, body: body } );
		body.appendChild( el( 'p', 'zdz-day-sub', T.loading ) );
		ask( 'zest_customer', { key: key } ).then( function ( c ) {
			var p = c.person, at = line( p ), tel = String( p.phone || '' ).replace( /[^\d+*#,;]/g, '' ), title = api.el.querySelector( '.zdz-sheet-title' );
			body.innerHTML = '';
			title.textContent = p.name || p.phone || p.email;
			if ( at ) { body.appendChild( el( 'p', 'zdz-day-sub', at ) ); }
			if ( p.phone || p.email ) { body.appendChild( el( 'p', 'zdz-day-sub', [ p.phone, p.email ].filter( Boolean ).join( ' · ' ) ) ); }
			if ( c.paid || c.owed ) { body.appendChild( el( 'p', 'zest-cu-sums', [ c.owed ? fill( T.owed, c.owed ) : '', c.paid ? fill( T.paid, c.paid ) : '' ].filter( Boolean ).join( ' · ' ) ) ); }
			var reach = el( 'div', 'zest-cu-acts' );
			[ [ tel && 'tel:' + tel, T.call ], [ tel && 'sms:' + tel, T.text ], [ at && window.zdzMapsUrl && window.zdzMapsUrl( at, { directions: true } ), T.directions, true ], [ ! tel && p.email && 'mailto:' + p.email, T.email ] ].forEach( function ( x ) {
				if ( ! x[ 0 ] ) { return; }
				var a = el( 'a', 'zdz-btn zdz-btn--secondary', x[ 1 ] );
				a.href = x[ 0 ];
				if ( x[ 2 ] ) { a.target = '_blank'; a.rel = 'noopener'; }
				reach.appendChild( a );
			} );
			if ( reach.children.length ) { body.appendChild( reach ); }
			var acts = el( 'div', 'zest-cu-acts' ), make = el( 'button', 'zdz-btn zdz-btn--primary', T.estimate );
			make.type = 'button';
			make.addEventListener( 'click', go( api, function () { window.openApp( 'estimate-creator', { tab: 'new', person: p } ); } ) );
			acts.appendChild( make );
			if ( window.ZJOBBook ) {
				var book = el( 'button', 'zdz-btn zdz-btn--secondary', T.book );
				book.type = 'button';
				book.addEventListener( 'click', go( api, function () { d.dispatchEvent( new CustomEvent( 'zjob_book', { detail: { person: p } } ) ); } ) );
				acts.appendChild( book );
			}
			body.appendChild( acts );
			if ( c.papers.length ) {
				body.appendChild( el( 'h3', 'zest-cu-head', T.papers ) );
				c.papers.forEach( function ( x ) { body.appendChild( row( x.what || '#' + x.number, [ x.number ? '#' + x.number : '', x.says ].filter( Boolean ).join( ' · ' ), x.total, x.owes, go( api, function () { window.openApp( 'estimate-creator', { estimate_id: x.id } ); } ) ) ); } );
			}
			if ( c.visits.length ) {
				body.appendChild( el( 'h3', 'zest-cu-head', T.visits ) );
				c.visits.forEach( function ( v ) { body.appendChild( row( v.what || T.visit, [ v.when, v.status === 'done' ? T.done : T.booked ].filter( Boolean ).join( ' · ' ), '', false, go( api, function () { window.openApp( 'jobs', { job: v.job } ); } ) ) ); } );
			}
			icons();
		}, function ( e ) { body.innerHTML = ''; body.appendChild( el( 'p', 'zdz-day-sub', ( e && e.message ) || T.failed ) ); } );
		return api;
	}

	function all() {
		var body = el( 'div', 'zest-cu' ), api = ui().sheet( { title: T.title, body: body } );
		body.appendChild( el( 'p', 'zdz-day-sub', T.titleSays ) );
		ask( 'zest_customers' ).then( function ( r ) {
			( r.people || [] ).forEach( function ( p ) { body.appendChild( row( p.name, p.more === p.name ? '' : p.more, '', false, go( api, function () { open( p.key ); } ) ) ); } );
			icons();
		}, function ( e ) { body.appendChild( el( 'p', 'zdz-day-sub', ( e && e.message ) || T.failed ) ); } );
	}

	( window.ZDZFind = window.ZDZFind || [] ).push( function ( q ) {
		return ask( 'zest_customer_find', { q: q } ).then( function ( r ) {
			return ( r.people || [] ).map( function ( p ) { return { name: p.name, more: p.more === p.name ? '' : p.more, icon: 'user', run: function () { open( p.key ); } }; } );
		} );
	} );
	d.addEventListener( 'zest_customers', all );
	window.ZESTCustomers = { open: open, all: all };
}() );
