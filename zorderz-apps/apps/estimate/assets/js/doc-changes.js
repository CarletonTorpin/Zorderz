/**
 * What a document's own screen asks and shows about changes. dashboard.js draws the editor; this is what stands around it.
 *   sizes()  in the review of a save that raises the count of a piece the preparation app makes: the size of each extra
 *            one, or "Not measured yet". Which lines are pieces is the preparation app's own answer (the server sends it as
 *            a line's `piece`); without that app no line has one and nothing is asked.
 *   jobs()   in the same review: what the one price of a job becomes when the count of its parts changes (the server works
 *            it out again when it saves), so nobody is surprised by a figure.
 *   draw()   under the document: the changes saved here, those made in the billing system itself, and "Tell the CRM again".
 * dashboard.js hands over its own helpers ({ h, btn, note, post, errText }). Words go in as text only.
 *
 * T( 'a sentence' ) says it in the site's language where the site has one (window.zestWords, from ZEST_Script_Words).
 */
( function () {
	'use strict';

	/** A sentence in the site's language, its blanks filled in: %s, or %1$s and %2$s. */
	function T( text ) {
		var own = ( window.zestWords || {} )[ text ], given = arguments, n = 0;
		return ( typeof own === 'string' && own !== '' ? own : text ).replace( /%(?:(\d)\$)?s/g, function ( m, at ) {
			var v = given[ at ? +at : ++n ];
			return v === null || v === undefined ? '' : String( v );
		} );
	}

	var ROWS = 6;    // more extra pieces than this: one size for all of them
	var MOST = 50;   // the server takes this many sizes for a line in one save

	/** The raised counts of pieces in these changes: [ { i, name, from, to, k: how many extra } ], by line. */
	function asks( lines, changes ) {
		var gone = {}, out = [];
		changes.forEach( function ( c ) { if ( c.type === 'remove' ) { gone[ c.line ] = true; } } );
		changes.forEach( function ( c ) {
			var l = lines[ c.line ];
			if ( c.type !== 'qty' || ! l || ! l.piece || gone[ c.line ] ) { return; }
			var from = Math.round( Number( l.qty ) ), to = Math.round( Number( c.to ) );
			if ( to > from ) { out.push( { i: c.line, name: l.name, from: from, to: to, k: to - from } ); }
		} );
		return out.sort( function ( a, b ) { return a.i - b.i; } );
	}

	/** What was typed as a number of inches within the limits, as the server reads it, or ''. */
	function inches( v, lim ) {
		v = String( v ).trim().replace( ',', '.' );
		return /^\d{1,3}(\.\d{1,2})?$/.test( v ) && Number( v ) >= lim[ 0 ] && Number( v ) <= lim[ 1 ] ? v : '';
	}

	/** One raised line's question: a row per extra piece (one row for all of them past ROWS), and "Not measured yet". */
	function sizeBox( a, t ) {
		var el = t.h( 'div', 'zest-size' ), rows = [], skip = t.h( 'input', '' );
		el.appendChild( t.h( 'div', 'zest-size-q', ( a.name ? T( 'Line %1$s (%2$s): %3$s to %4$s.', a.i + 1, a.name, a.from, a.to ) : T( 'Line %1$s: %2$s to %3$s.', a.i + 1, a.from, a.to ) ) + ' '
			+ ( a.k === 1 ? T( 'What size is the extra one?' ) : T( 'What sizes are the %s extra ones?', a.k ) ) ) );
		for ( var r = 0; r < ( a.k <= ROWS ? a.k : 1 ); r++ ) {
			var row = t.h( 'div', 'zest-size-row' );
			rows.push( [ T( 'Width' ), T( 'Height' ) ].map( function ( side, n ) {
				var i = t.h( 'input', 'zest-input zest-size-in' );
				i.type = 'text'; i.inputMode = 'decimal'; i.maxLength = 6; i.autocomplete = 'off';
				i.placeholder = r > 0 ? T( 'same' ) : side;
				i.setAttribute( 'aria-label', a.k > ROWS ? T( '%1$s in inches, all %2$s extra pieces, line %3$s', side, a.k, a.i + 1 ) : T( '%1$s in inches, extra piece %2$s, line %3$s', side, r + 1, a.i + 1 ) );
				i.addEventListener( 'input', function () { mark( i, false ); } );
				if ( n ) { row.appendChild( t.h( 'span', 'zest-size-x', 'x' ) ); }
				row.appendChild( i );
				return i;
			} ) );
			row.appendChild( t.h( 'span', 'zest-size-x', T( 'in' ) ) );
			el.appendChild( row );
		}
		el.appendChild( t.h( 'div', 'zest-line-meta', a.k > MOST ? T( 'More than %s at once: raise it in smaller steps to give sizes.', MOST )
			: a.k > ROWS ? T( 'One size for all %s, in inches. Different sizes? Raise the count in smaller steps.', a.k )
			: ( a.k > 1 ? T( 'An empty row is the same size as the one above.' ) + ' ' : '' ) + T( 'Inches. For a round piece, its diameter in both.' ) ) );
		var lab = t.h( 'label', 'zest-size-skip' );
		skip.type = 'checkbox';
		lab.appendChild( skip );
		lab.appendChild( t.h( 'span', '', T( 'Not measured yet' ) ) );
		function sync() { rows.forEach( function ( r ) { r.forEach( function ( i ) { i.disabled = skip.checked; mark( i, false ); } ); } ); }
		skip.addEventListener( 'change', sync );
		if ( a.k > MOST ) { skip.checked = true; skip.disabled = true; sync(); }
		var fault = t.h( 'div', 'zest-note is-error', '' );
		fault.setAttribute( 'role', 'alert' );
		el.appendChild( fault );
		el.appendChild( lab );
		return { a: a, el: el, rows: rows, skip: skip, fault: fault };
	}

	function mark( input, bad ) {
		input.classList[ bad ? 'add' : 'remove' ]( 'is-bad' );
		input.setAttribute( 'aria-invalid', bad ? 'true' : 'false' );
	}

	/** The sizes as the server takes them ({ "<line>": { sizes: [ [w, h], ... ] } | { skip: true } }), or the first fault, said beside its size. */
	function read( boxes, lim ) {
		var out = {}, bad = '';
		boxes.forEach( function ( b ) {
			b.fault.textContent = '';
			if ( bad ) { return; }
			if ( b.skip.checked ) { out[ b.a.i ] = { skip: true }; return; }
			var got = [];
			b.rows.forEach( function ( r ) {
				r.forEach( function ( i ) { mark( i, false ); } );
				if ( bad ) { return; }
				if ( got.length && ! String( r[ 0 ].value ).trim() && ! String( r[ 1 ].value ).trim() ) { got.push( got[ got.length - 1 ] ); return; }
				var w = inches( r[ 0 ].value, lim ), h = inches( r[ 1 ].value, lim );
				if ( w && h ) { got.push( [ w, h ] ); return; }
				var at = w ? r[ 1 ] : r[ 0 ];
				mark( at, true );
				at.focus();
				bad = T( 'Line %1$s: give the size in inches, from %2$s to %3$s, or tick "Not measured yet".', b.a.i + 1, lim[ 0 ], lim[ 1 ] );
				b.fault.textContent = bad;
			} );
			while ( ! bad && got.length < b.a.k ) { got.push( got[ got.length - 1 ] ); }
			out[ b.a.i ] = { sizes: got };
		} );
		return bad ? { error: bad } : { sizes: out };
	}

	/** Ask, where these changes raise a piece. Returns read(), or null when there is nothing to ask. */
	function sizes( parent, doc, changes, t ) {
		var list = asks( doc.lines || [], changes );
		if ( ! list.length ) { return null; }
		var boxes = list.map( function ( a ) { var b = sizeBox( a, t ); parent.appendChild( b.el ); return b; } );
		return function () { return read( boxes, doc.size_limits || [ 1, 240 ] ); };
	}

	/**
	 * One sentence for each job whose price follows these changes. doc.jobs: [ { line, name, total, parts: { "<line>": what one
	 * adds } } ]; without figures for somebody who sees no prices. A line that is new or reworded may be a part or not: that
	 * is the server's to say.
	 */
	function jobs( doc, changes, money ) {
		return ( doc.jobs || [] ).map( function ( j ) {
			var lines = doc.lines || [], sum = 0, blind = j.total === null || j.total === undefined, moved = false, unsure = false, own = false, qty = {}, gone = {};
			changes.forEach( function ( c ) {
				var mine = Object.prototype.hasOwnProperty.call( j.parts, String( c.line ) );
				if ( c.line === j.line && ( c.type === 'rate' || c.type === 'remove' ) ) { own = true; }
				if ( c.type === 'qty' && mine ) { qty[ c.line ] = Number( c.to ); moved = true; }
				if ( c.type === 'remove' && mine ) { gone[ c.line ] = true; moved = true; }
				if ( c.type === 'add' || ( ( c.type === 'text' || c.type === 'option' ) && c.line !== j.line ) ) { unsure = true; }
			} );
			if ( own || ( ! moved && ! unsure ) ) { return ''; }
			if ( blind || unsure ) { return T( '%s has one price for everything in it. When what is in it changes, that price is worked out again with the save.', j.name ); }
			Object.keys( j.parts ).forEach( function ( i ) {
				if ( ! gone[ i ] ) { sum += Number( j.parts[ i ] ) * ( i in qty ? qty[ i ] : Number( ( lines[ i ] || {} ).qty ) ); }
			} );
			return Math.abs( sum - j.total ) < 0.005 ? '' : T( 'Line %1$s (%2$s): its price is worked out again: %3$s to %4$s.', j.line + 1, j.name, money( ( lines[ j.line ] || {} ).rate ), money( Math.round( sum * 100 ) / 100 ) );
		} ).filter( Boolean );
	}

	/* ------------------------------------------------------------ what was changed */

	/** The saved changes, those saved together as one: [ { when, who, reason, crm, sizes, what: [] } ], newest first. */
	function saves( history ) {
		var out = [];
		( history || [] ).forEach( function ( x ) {
			var last = out[ out.length - 1 ];
			if ( ! last || ! x.save || last.save !== x.save ) {
				last = { save: x.save, when: x.when, who: x.who, reason: x.reason, crm: x.crm, sizes: x.sizes, what: [] };
				out.push( last );
			}
			last.what.unshift( x.what );   // the server gives the newest row first, so one save's lines come back to front
		} );
		return out;
	}

	function one( parent, head, lines, foot, t ) {
		var b = t.h( 'div', 'zest-change' );
		b.appendChild( t.h( 'div', 'zest-line-meta', head.filter( Boolean ).join( ' - ' ) ) );
		lines.forEach( function ( w ) { b.appendChild( t.h( 'div', '', w ) ); } );
		foot.filter( Boolean ).forEach( function ( w ) { b.appendChild( t.h( 'div', 'zest-line-meta', w ) ); } );
		parent.appendChild( b );
	}

	/** d: { kind, id, history, outside, untold }. A saved copy has none of them. */
	function draw( parent, d, t ) {
		var box = t.h( 'div', 'zest-changes' );
		parent.appendChild( box );
		fill( box, d, t, '' );
	}

	function fill( box, d, t, said ) {
		var mine = saves( d.history ), outside = ( d.outside && d.outside.entries ) || [], n = Number( d.untold ) || 0;
		box.innerHTML = '';
		if ( mine.length ) {
			box.appendChild( t.h( 'div', 'zest-row-name', outside.length ? T( 'Changes made in the app' ) : T( 'Changes' ) ) );
			mine.forEach( function ( s ) { one( box, [ s.when, s.who ], s.what, [ s.reason && T( 'Why: %s', s.reason ), s.sizes, s.crm ], t ); } );
		}
		if ( outside.length ) {
			box.appendChild( t.h( 'div', 'zest-row-name', T( 'Changes made in the billing system itself' ) ) );
			outside.slice().reverse().forEach( function ( e ) { one( box, [ T( 'Noticed %s', e.when ) ], e.what || [], [ e.say ], t ); } );
		}
		if ( n > 0 ) {
			var w = t.h( 'div', 'zest-bv-saved zest-untold' );
			w.setAttribute( 'role', 'status' );
			w.appendChild( t.h( 'strong', '', d.kind === 'invoice'
				? ( n === 1 ? T( 'The CRM does not have one change made to this invoice.' ) : T( 'The CRM does not have %s changes made to this invoice.', n ) )
				: ( n === 1 ? T( 'The CRM does not have one change made to this estimate.' ) : T( 'The CRM does not have %s changes made to this estimate.', n ) ) ) );
			var b = t.btn( T( 'Tell the CRM again' ), 'zest-btn-secondary', function () {
				b.disabled = true;
				b.textContent = T( 'Telling the CRM…' );
				t.post( 'zest_bv_retell', { kind: d.kind, id: d.id } ).then( function ( res ) {
					if ( ! res || ! res.success ) {
						b.disabled = false;
						b.textContent = T( 'Tell the CRM again' );
						t.note( w, t.errText( res, T( 'That did not work. Try again in a minute.' ) ) );
						return;
					}
					[ 'history', 'outside', 'untold' ].forEach( function ( k ) { d[ k ] = res.data[ k ]; } );
					fill( box, d, t, res.data.message );
				} );
			} );
			w.appendChild( b );
			box.appendChild( w );
		}
		if ( said ) { t.note( box, said ).setAttribute( 'role', 'status' ); }
	}

	window.ZESTDocChanges = { sizes: sizes, jobs: jobs, draw: draw, _: { asks: asks, inches: inches, saves: saves } };
}() );
