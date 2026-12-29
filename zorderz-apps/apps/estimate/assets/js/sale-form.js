/**
 * The paper sale form of an estimate: what the salesperson decides (the signing day, the down payment, a buyer's age where the
 * law asks), then the business's own blank PDF filled in, to print or to save. Without a blank a plain sheet with the same
 * facts is printed.
 *
 * window.ZESTSaleForm = {
 *   open( out, id, t )                    the questions and the buttons, in out. t: the helpers of the estimate screens
 *   fill( PDFLib, bytes, fields )      -> Promise<{ bytes, left }>: the words in their boxes; left: boxes whose words do not fit,
 *                                         or that are not on the form (for the pen)
 * }
 *
 * The server decides every word and which box it goes in (ZEST_Sale_Paper); this file only puts them there with pdf-lib, which
 * is loaded the first time somebody fills a form. The filled form exists only here: it is never sent anywhere. What the app
 * wrote is dark blue and cannot be typed over; every other box stays open. T( 'a sentence' ) says it in the site's language.
 */
( function () {
	'use strict';

	function T( text ) {
		var own = ( window.zestWords || {} )[ text ], given = arguments, n = 0;
		return ( typeof own === 'string' && own !== '' ? own : text ).replace( /%(?:(\d)\$)?s/g, function ( m, at ) {
			var v = given[ at ? +at : ++n ];
			return v === null || v === undefined ? '' : String( v );
		} );
	}

	var SIZE = 10, LEAST = 6;   // points: as the form is printed, and the smallest that is still read on paper

	/** The letters the form's own font has: typed quotes, dashes, and the like become plain ones. */
	function plain( s ) {
		return String( s === null || s === undefined ? '' : s ).replace( /[\u2018\u2019\u2032]/g, "'" ).replace( /[\u201C\u201D\u2033]/g, '"' ).replace( /[\u2013\u2014\u2212]/g, '-' ).replace( /\u00d7/g, 'x' ).replace( /\u2026/g, '...' );
	}

	/** How wide the words are drawn, each letter by itself, as a form's box draws them. */
	function wide( font, text, size ) { return text.split( '' ).reduce( function ( w, c ) { return w + font.widthOfTextAtSize( c, size ); }, 0 ); }

	/** The largest size at which the words fit their box, or 0. In a box of several lines they are broken at spaces. */
	function fits( font, text, box, lines ) {
		for ( var size = SIZE; size >= LEAST; size -= 0.5 ) {
			if ( ! lines ) { if ( wide( font, text, size ) <= box.width - 4 ) { return size; } continue; }
			var n = 1, at = 0;
			text.split( /\s+/ ).forEach( function ( word ) {
				var w = wide( font, word + ' ', size );
				if ( at && at + w > box.width - 4 ) { n++; at = 0; }
				at += w;
			} );
			if ( n * size * 1.2 <= box.height - 2 ) { return size; }
		}
		return 0;
	}

	function fill( PDFLib, bytes, fields ) {
		return PDFLib.PDFDocument.load( bytes ).then( function ( doc ) {
			var form = doc.getForm(), left = [];
			return doc.embedFont( PDFLib.StandardFonts.Helvetica ).then( function ( font ) {
				Object.keys( fields ).forEach( function ( name ) {
					var box = null, text = plain( fields[ name ] ), size = 0;
					try { box = form.getTextField( name ); size = fits( font, text, box.acroField.getWidgets()[ 0 ].getRectangle(), box.isMultiline() ); } catch ( e ) { box = null; }
					if ( ! box || ! size ) { left.push( name ); return; }
					try { box.removeMaxLength(); } catch ( e ) { /* it had none */ }
					var ink = '/Helv ' + size + ' Tf 0 0 0.45 rg';
					box.acroField.setDefaultAppearance( ink );
					box.setText( text );
					box.enableReadOnly();
					box.updateAppearances( font );   // drawn here too, for a printer or a viewer that does not draw boxes itself
					box.acroField.setDefaultAppearance( ink );   // and for one that does, which looks for the form's own font
				} );
				return doc.save( { updateFieldAppearances: false } ).then( function ( out ) { return { bytes: out, left: left }; } );
			} );
		} );
	}

	var tool = null;
	function load() {
		if ( window.PDFLib ) { return Promise.resolve( window.PDFLib ); }
		tool = tool || new Promise( function ( ok, no ) {
			var s = document.createElement( 'script' );
			s.src = ( window.zestWidget || {} ).pdfTool || '';
			s.onload = function () { if ( window.PDFLib ) { ok( window.PDFLib ); } else { no( new Error( 'tool' ) ); } };
			s.onerror = function () { tool = null; no( new Error( 'tool' ) ); };
			document.head.appendChild( s );
		} );
		return tool;
	}

	function unpacked( b64 ) {
		var s = window.atob( b64 ), a = new Uint8Array( s.length );
		for ( var i = 0; i < s.length; i++ ) { a[ i ] = s.charCodeAt( i ); }
		return a;
	}

	/** A phone does not print a PDF from inside a page: there it is opened, and printed or shared from the phone's own viewer. */
	function printsHere() {
		return window.navigator.pdfViewerEnabled !== false && ! ( window.matchMedia && window.matchMedia( '(pointer: coarse)' ).matches );
	}

	function print( at ) {
		var f = document.getElementById( 'zest-sale-print' );
		if ( f ) { f.parentNode.removeChild( f ); }
		f = document.createElement( 'iframe' );
		f.id = 'zest-sale-print';
		f.title = T( 'Sale form' );
		f.style.cssText = 'position:fixed;right:0;bottom:0;width:1px;height:1px;border:0;opacity:0;';
		f.onload = function () { try { f.contentWindow.focus(); f.contentWindow.print(); } catch ( e ) { window.open( at, '_blank', 'noopener' ); } };
		f.src = at;
		document.body.appendChild( f );
	}

	/** The filled form: Print and Save PDF, and what is left for the pen. */
	function filled( host, t, d ) {
		var saying = t.note( host, T( 'Filling in your form…' ) );
		saying.setAttribute( 'role', 'status' );
		return load().then( function ( lib ) { return fill( lib, unpacked( d.form.pdf ), d.form.fields ); } ).then( function ( r ) {
			saying.textContent = T( 'Your form is filled in. Read it before anybody signs.' );
			var at = window.URL.createObjectURL( new Blob( [ r.bytes ], { type: 'application/pdf' } ) ), row = t.h( 'div', 'zest-action-row' );
			setTimeout( function () { window.URL.revokeObjectURL( at ); }, 15 * 60000 );
			if ( printsHere() ) { row.appendChild( t.btn( T( 'Print' ), 'zest-btn-primary', function () { print( at ); } ) ); } else {
				var o = t.h( 'a', 'zest-btn zest-btn-primary zest-btn-link', T( 'Open it to print' ) );
				o.href = at; o.target = '_blank'; o.rel = 'noopener';
				row.appendChild( o );
			}
			var s = t.h( 'a', 'zest-btn zest-btn-secondary zest-btn-link', T( 'Save PDF' ) );
			s.href = at; s.download = d.form.name;
			row.appendChild( s );
			host.appendChild( row );
			var say = ( d.say || [] ).slice();
			if ( r.left.length ) { say.push( T( 'These boxes were left for the pen, because the words do not fit or the box is not on the form: %s.', r.left.join( ', ' ) ) ); }
			say.forEach( function ( w ) { host.appendChild( t.h( 'div', 'zest-hint', w ) ); } );
		} ).catch( function () {
			saying.textContent = T( 'Your form could not be filled in on this device. This is the plain sheet.' );
			saying.className = 'zest-note is-error';
			sheet( host, t, d );
		} );
	}

	/* ------------------------------------------------------------ the plain sheet */

	/** What stands on it, in its order; the working figures are not for paper. */
	function facts( d ) {
		var f = d.facts || {}, K = ( window.ZDZ && window.ZDZ.ui ) || {}, out = [], day = function ( v ) { return v && K.ymd ? K.ymd( v ) : v; };
		[ [ T( 'Estimate' ), f.number ], [ T( 'Signing day' ), day( f.signing ) ], [ T( 'Last day to cancel' ), day( f.cancel_by ) ], [ T( 'Salesperson' ), f.salesperson ], [ T( 'Customer' ), f.prepared ], [ T( 'Phone' ), f.phone ], [ T( 'Email' ), f.email ],
			[ T( 'Address' ), f.street ], [ T( 'City' ), f.city ], [ K.regionLabel ? K.regionLabel() : T( 'State' ), f.state ], [ K.postcodeLabel ? K.postcodeLabel() : T( 'ZIP' ), f.zip ], [ T( 'Country' ), f.country ] ].forEach( function ( x ) { if ( x[ 1 ] ) { out.push( x ); } } );
		( f.items || [] ).forEach( function ( it, i ) { out.push( [ T( 'Line %s', i + 1 ), [ it.what, it.notes, T( 'quantity %s', it.qty ), it.price ].filter( Boolean ).join( ', ' ) ] ); } );
		[ [ T( 'Contract price' ), f.contract ], [ T( 'Down payment' ), f.down ], [ T( 'Final payment' ), f[ 'final' ] ] ].forEach( function ( x ) { out.push( [ x[ 0 ], x[ 1 ] || '____________________' ] ); } );   // a figure left out is a line for the pen
		( f.notes || [] ).forEach( function ( n ) { out.push( [ T( 'Note' ), n ] ); } );
		return out;
	}

	function sheet( host, t, d ) {
		( d.form ? [] : d.say || [] ).forEach( function ( w ) { host.appendChild( t.h( 'div', 'zest-hint', w ) ); } );
		var row = t.h( 'div', 'zest-action-row' );
		row.appendChild( t.btn( T( 'Print the sheet' ), 'zest-btn-primary', function () {
			var w = window.open( '', '_blank' );
			if ( ! w ) { t.note( host, T( 'This browser did not open the sheet. Allow windows of this site, then press again.' ), 'is-error' ); return; }
			var doc = w.document, root = doc.createElement( 'div' );
			doc.title = T( 'Sale form' );
			root.style.font = '14px sans-serif';
			facts( d ).forEach( function ( x ) {
				var p = doc.createElement( 'p' ), b = doc.createElement( 'strong' );
				b.textContent = x[ 0 ] + ': ';
				p.appendChild( b );
				p.appendChild( doc.createTextNode( x[ 1 ] ) );
				root.appendChild( p );
			} );
			doc.body.appendChild( root );
			w.focus();
			w.print();
		} ) );
		host.appendChild( row );
	}

	/* ------------------------------------------------------------ the questions */

	function picks( host, t, name, about, list, set ) {
		var g = t.h( 'div', 'zest-ways' );
		g.setAttribute( 'role', 'radiogroup' );
		g.setAttribute( 'aria-label', about );
		host.appendChild( t.h( 'div', 'zest-label', about ) );
		list.forEach( function ( x, i ) {
			var l = t.h( 'label', 'zest-tick' ), b = t.h( 'input', '' );
			b.type = 'radio'; b.name = name; b.value = x[ 0 ]; b.checked = x[ 2 ] === true;
			b.addEventListener( 'change', function () { set( x[ 0 ] ); } );
			l.appendChild( b );
			l.appendChild( t.h( 'span', '', x[ 1 ] ) );
			g.appendChild( l );
		} );
		host.appendChild( g );
	}

	function open( out, id, t ) {
		out.innerHTML = '';
		var wait = t.note( out, T( 'Loading…' ) );
		return t.post( 'zest_sale_form', { id: id, step: 'check' } ).then( function ( res ) {
			if ( wait.parentNode !== out ) { return; }   // something else was opened here since
			out.innerHTML = '';
			if ( ! res || ! res.success ) { t.note( out, t.errText( res ), 'is-error' ); return; }
			var d = res.data, f = t.h( 'div', 'zest-confirm zest-sale' ), down = d.locked ? '' : ( d.fill || '' ), older = '', done = t.h( 'div', 'zest-sale-done' );
			f.appendChild( t.h( 'div', 'zest-confirm-q', T( 'Sale form: contract price %s', d.price || d.contract ) ) );
			if ( d.old ) { t.note( f, d.old ); }
			var l = t.h( 'label', '' ), day = t.h( 'input', 'zest-input' );
			day.type = 'date'; day.value = d.today || '';
			l.appendChild( t.h( 'span', 'zest-label', T( 'Signing day' ) ) );
			l.appendChild( day );
			f.appendChild( l );
			if ( d.locked ) { t.note( f, T( 'The estimate has a line for money already paid or a deposit, so the contract price and the payments are left for you to write.' ) ); }
			else if ( d.fill ) { picks( f, t, 'zest-sale-down', T( 'Down payment' ), [ [ d.fill, T( 'Fill in %s', d.down || d.fill ), true ], [ '', T( 'Leave it for the pen' ) ] ], function ( v ) { down = v; } ); }
			else { t.note( f, T( 'No down payment is set for this business, so it is left for you to write.' ) ); }
			if ( d.asks_age ) { picks( f, t, 'zest-sale-age', T( 'Is any buyer 65 or older?' ), [ [ 'yes', T( 'Yes' ) ], [ 'no', T( 'No' ) ] ], function ( v ) { older = v; } ); }
			( d.words || [] ).forEach( function ( w ) { f.appendChild( t.h( 'div', 'zest-hint', w.where + ': ' + w.text ) ); } );
			var row = t.h( 'div', 'zest-action-row' ), go = t.btn( T( 'Fill in the form' ), 'zest-btn-primary', function () {
				go.disabled = true;
				done.innerHTML = '';
				var say = { id: id, signing: day.value, down: down, seen: d.seen || '', older: older };
				if ( d.as_of ) { say.as_of = d.as_of; }   // how old the estimate on it is, as the person has read
				t.post( 'zest_sale_form', say ).then( function ( r ) {
					go.disabled = false;
					if ( ! r || ! r.success ) { t.note( done, t.errText( r ), 'is-error' ); return; }
					if ( r.data.form ) { filled( done, t, r.data ); } else { sheet( done, t, r.data ); }
				} );
			} );
			[ 'change', 'input' ].forEach( function ( e ) { f.addEventListener( e, function () { done.innerHTML = ''; } ); } );   // what was filled in is not what the boxes say now
			row.appendChild( t.btn( T( 'Close' ), 'zest-btn-secondary', function () { out.innerHTML = ''; } ) );
			row.appendChild( go );
			f.appendChild( row );
			f.appendChild( done );
			out.appendChild( f );
		} );
	}

	window.ZESTSaleForm = { open: open, fill: fill, _: { facts: facts, plain: plain } };
}() );
