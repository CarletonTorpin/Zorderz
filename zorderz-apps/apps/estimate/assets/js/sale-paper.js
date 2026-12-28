/**
 * Zorderz -> Settings, "Your paper sale form": choose the PDF, say what goes in each of its boxes, save (ZEST_Sale_Paper).
 *
 * The PDF is read here in the browser: its boxes are listed with a choice of facts for each. A box whose name says what it is
 * ("Phone", "item_1") gets that fact as a first guess; nothing is kept before Save. The second form, for a buyer of 65 or older,
 * has the same boxes, so it is only checked against the first.
 */
( function () {
	'use strict';

	var C = window.zestSalePaper || {}, W = C.words || {}, lib = null;

	function el( tag, text, parent ) { var n = document.createElement( tag ); if ( text ) { n.textContent = text; } if ( parent ) { parent.appendChild( n ); } return n; }

	function tool() {
		if ( window.PDFLib ) { return Promise.resolve( window.PDFLib ); }
		lib = lib || new Promise( function ( ok, no ) {
			var s = document.createElement( 'script' );
			s.src = C.tool;
			s.onload = function () { ok( window.PDFLib ); };
			s.onerror = function () { lib = null; no( new Error( 'tool' ) ); };
			document.head.appendChild( s );
		} );
		return lib;
	}

	function post( data ) {
		var b = new FormData();
		b.append( 'action', 'zest_sale_paper' );
		b.append( 'nonce', C.nonce );
		Object.keys( data ).forEach( function ( k ) { b.append( k, data[ k ] ); } );
		return fetch( C.ajaxurl, { method: 'POST', credentials: 'same-origin', body: b } ).then( function ( r ) { return r.json(); } ).catch( function () { return { success: false, data: { message: W.failed } }; } );
	}

	/** The names of the boxes one can type in, as they stand on the pages. */
	function boxes( bytes ) {
		return tool().then( function ( P ) { return P.PDFDocument.load( bytes ).then( function ( doc ) {
			return doc.getForm().getFields().filter( function ( f ) { return f instanceof P.PDFTextField; } ).map( function ( f ) { return f.getName(); } );
		} ); } );
	}

	var HINTS = [ [ /buyer.?name|customer.?name|^name|prepared/, 'prepared' ], [ /phone|tel/, 'phone' ], [ /mail/, 'email' ], [ /street|address/, 'street' ], [ /city|town/, 'city' ], [ /state|region/, 'state' ], [ /zip|post.?code|postal/, 'zip' ], [ /sales.?(person|rep)/, 'salesperson' ],
		[ /cancel/, 'cancel_by' ], [ /est(imate)?.?(no|num|#)/, 'number' ], [ /contract.?price|total.?price/, 'contract' ], [ /down/, 'down' ], [ /final|balance/, 'final' ], [ /discount/, 'discount' ], [ /tax/, 'tax' ] ];

	/** A first guess by the box's name, '' for the pen: what somebody signs, dates, or decides is never guessed. */
	function guess( name ) {
		var n = String( name ).toLowerCase(), row = /^(item|line|desc(?:ription)?|qty|quantity|amt|amount|price)[ _.-]*(\d{1,2})$/.exec( n );
		if ( row && +row[ 2 ] > 0 && +row[ 2 ] <= 40 ) { return 'items.' + ( row[ 2 ] - 1 ) + '.' + ( /^q/.test( row[ 1 ] ) ? 'qty' : ( /^(amt|amount|price)/.test( row[ 1 ] ) ? 'price' : ( /^desc/.test( row[ 1 ] ) ? 'notes' : 'what' ) ) ); }
		if ( /sign|initial|date|licen|regist|second|buyer.?2|print|^co_|_b$/.test( n ) ) { return ''; }
		var hit = HINTS.filter( function ( h ) { return h[ 0 ].test( n ); } )[ 0 ];
		return hit ? hit[ 1 ] : '';
	}

	function part( host ) {
		var which = host.getAttribute( 'data-zest-paper' ), input = host.querySelector( 'input[type=file]' ), said = host.querySelector( '[data-say]' ), list = host.querySelector( '[data-boxes]' ), file = null;
		function say( w ) { said.textContent = w || ''; }

		function save( fields ) {
			say( W.saving );
			var data = { step: 'save', which: which, fields: JSON.stringify( fields || {} ) };
			if ( file ) { data.blank = file; }
			post( data ).then( function ( r ) { say( ( r.data && r.data.message ) || W.failed ); if ( r.success ) { window.location.reload(); } } );
		}

		function table( names, was ) {
			list.innerHTML = '';
			var t = el( 'table', '', list ), got = {};
			t.className = 'widefat striped';
			t.style.maxWidth = '700px';
			names.forEach( function ( n ) {
				var tr = el( 'tr', '', t ), s = document.createElement( 'select' );
				el( 'td', n, tr ).style.overflowWrap = 'anywhere';
				el( 'option', W.leave, s ).value = '';
				Object.keys( C.facts ).forEach( function ( k ) { el( 'option', C.facts[ k ], s ).value = k; } );
				s.setAttribute( 'aria-label', n );
				s.style.maxWidth = '100%';
				s.value = was ? ( was[ n ] || '' ) : guess( n );
				got[ n ] = s;
				el( 'td', '', tr ).appendChild( s );
			} );
			var b = el( 'button', W.save, el( 'p', '', list ) );
			b.type = 'button';
			b.className = 'button button-primary';
			b.addEventListener( 'click', function () {
				var out = {};
				Object.keys( got ).forEach( function ( n ) { if ( got[ n ].value ) { out[ n ] = got[ n ].value; } } );
				save( out );
			} );
		}

		function show( bytes, was ) {
			say( W.reading );
			boxes( bytes ).then( function ( names ) {
				if ( ! names.length ) { say( W.none ); return; }
				say( '' );
				if ( which === 'own' ) { table( names, was ); return; }
				var not = Object.keys( C.fields || {} ).filter( function ( n ) { return names.indexOf( n ) === -1; } );
				if ( not.length ) { say( W.differs.replace( '%s', function () { return not.join( ', ' ); } ) ); return; }
				save();
			} ).catch( function () { say( W.bad ); } );
		}

		if ( input ) {
			input.addEventListener( 'change', function () {
				file = input.files && input.files[ 0 ];
				if ( ! file ) { return; }
				var same = Object.keys( C.fields || {} ).length ? C.fields : null;   // another version of the form keeps what was chosen
				file.arrayBuffer().then( function ( b ) { show( b, same ); } );
				input.value = '';
			} );
		}
		host.addEventListener( 'click', function ( e ) {
			var what = e.target.getAttribute && e.target.getAttribute( 'data-do' );
			if ( what === 'show' ) {
				say( W.reading );
				post( { step: 'read', which: which } ).then( function ( r ) {
					if ( ! r.success ) { say( ( r.data && r.data.message ) || W.bad ); return; }
					var s = window.atob( r.data.pdf ), a = new Uint8Array( s.length );
					for ( var i = 0; i < s.length; i++ ) { a[ i ] = s.charCodeAt( i ); }
					show( a, C.fields );
				} );
			}
			if ( what === 'remove' && window.confirm( W.sure ) ) { post( { step: 'remove', which: which } ).then( function ( r ) { if ( r.success ) { window.location.reload(); } else { say( ( r.data && r.data.message ) || W.failed ); } } ); }
		} );
	}

	Array.prototype.forEach.call( document.querySelectorAll( '[data-zest-paper]' ), part );
	window.ZESTSalePaper = { guess: guess };
}() );
