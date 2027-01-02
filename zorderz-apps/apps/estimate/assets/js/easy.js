/**
 * New estimate for whoever works alone: what makes it quick, and what makes it know more each time it is used.
 *
 *   usual( host, input )     what they do most, with its price, from the estimates they already wrote: a tap puts it in the box
 *   mark( c ), row( c, i )   a line that has no words or no price yet asks for it where it stands, and nowhere else; one at a price by the
 *                            hour or the foot asks how many, where nobody said so
 *   missing( c ), to( c, i ) the first line that still waits for one, and the box it waits for
 *   people( c, o )           customers they wrote to before, while a name or a number is typed: a tap fills in the rest
 *   town( c )                the state that went with this town the last time
 *   tax( c, again )          a tax that was typed ("tax 8%") and is not charged yet: one press, and it stands on every estimate. Of
 *                            "plus tax" nobody knows how much: that is asked
 *
 * new.js asks these where ZESTEasy.on() says so, and draws the page; the server knows what is known (ZEST_Usual, ZDZ_Setup).
 * Text is written as text, never as markup. T( 'a sentence' ) says it in the site's language (ZEST_Script_Words).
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

	function K() { return window.ZESTDash.kit; }
	function cfg() { return window.zestWidget || {}; }
	function yes( v ) { return v === true || v === 1 || v === '1'; }
	function right( r ) { var p = cfg().permissions || {}; return p[ r ] === undefined || yes( p[ r ] ); }
	function on() { return yes( cfg().solo ) && ! yes( cfg().billing ) && right( 'view_pricing' ) && right( 'edit_pricing' ) && right( 'edit_wording' ); }
	function digits( s ) { return String( s || '' ).replace( /\D/g, '' ); }

	/* ------------------------------------------------------------ what they do most */

	/** Drawn above the button, once there is something to offer. */
	function usual( host, input ) {
		if ( ! on() ) { return; }
		K().post( 'zest_usual', {} ).then( function ( res ) {
			var list = ( res && res.success && res.data.lines ) || [];
			host.innerHTML = '';
			host.hidden = ! list.length;
			if ( ! list.length ) { return; }
			host.appendChild( K().h( 'div', 'zest-label', T( 'What you do most' ) ) );
			var row = K().h( 'div', 'zest-usual-row' );
			list.forEach( function ( l ) {
				var b = K().btn( '', 'zest-chip', function () {
					var has = input.value.replace( /[\s,]+$/, '' );
					input.value = ( has ? has + '\n' : '' ) + l.name + ' ' + K().money( l.price );
					input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
				} );
				b.appendChild( K().h( 'span', '', l.name ) );
				b.appendChild( K().h( 'span', 'zest-chip-price', K().money( l.price ) ) );
				row.appendChild( b );
			} );
			host.appendChild( row );
		} );
	}

	/* ------------------------------------------------------------ a line that waits for its words or its price */

	function mark( c ) {
		if ( ! on() ) { return; }
		c.est.line_items.forEach( function ( li, i ) {
			if ( li.pb || li.is_discount || li.included || ( c.marks[ i ] && c.marks[ i ].ask ) ) { return; }
			var words = ! String( li.description || '' ).trim(), price = ! Number( li.unit_price ), many = li.how_many || '';
			if ( words || price || many ) { ( c.marks[ i ] = c.marks[ i ] || {} ).ask = { words: words, price: price, many: many, typed: '' }; }
		} );
	}

	/** The first one that still waits: { i, what: 'words', 'price' or 'many' }, or null. */
	function missing( c ) {
		if ( ! on() ) { return null; }
		for ( var i = 0; i < c.est.line_items.length; i++ ) {
			var li = c.est.line_items[ i ], a = ( c.marks[ i ] || {} ).ask;
			if ( ! a || li.included ) { continue; }
			if ( ! String( li.description || '' ).trim() ) { return { i: i, what: 'words' }; }
			if ( ! Number( li.unit_price ) ) { return { i: i, what: 'price' }; }
			if ( li.how_many ) { return { i: i, what: 'many' }; }
		}
		return null;
	}

	function to( c, m ) {
		var box = m && c.s.lines.querySelector( '[data-ask="' + m.i + ':' + m.what + '"]' );
		if ( ! box ) { return false; }
		box.focus();
		if ( box.scrollIntoView ) { box.scrollIntoView( { block: 'center' } ); }
		return true;
	}

	/** "New bulb 8": the number at the end may be what it costs: { words, price }, or null. */
	function atEnd( li ) {
		var m = /^(.*[^\d\s].*?)\s+(\d+(?:[.,]\d{1,2})?)$/.exec( String( li.description || '' ).trim() ), n = m ? Number( K().figure( m[ 2 ], true ) ) : 0;
		return n > 0 ? { words: m[ 1 ], price: n } : null;
	}

	/** Are they typing in one of these boxes? Then nothing is drawn over it. */
	function typing( c ) { var a = document.activeElement; return !! ( a && a.getAttribute && a.getAttribute( 'data-ask' ) && c.s.lines.contains( a ) ); }

	/**
	 * o: { sum(): the total again, again(): worked out by the server, lines(): the lines again, who( name ): that is the customer }.
	 * The boxes stay while the line is looked at, so that nothing moves under a finger.
	 */
	function row( c, i, o ) {
		var a = ( c.marks[ i ] || {} ).ask, li = c.est.line_items[ i ];
		if ( ! a || ! li ) { return null; }
		var f = K().h( 'div', 'zest-ask' ), now = function () { return c.est.line_items[ i ]; };
		function box( what, label, value, like ) {
			var l = K().h( 'label', 'zest-ask-' + what ), x = K().h( 'input', 'zest-input' );
			l.appendChild( K().h( 'span', 'zest-label', label ) );
			x.type = 'text';
			x.autocomplete = 'off';
			x.value = value;
			x.placeholder = like;
			x.maxLength = what === 'words' ? 200 : 20;
			if ( what !== 'words' ) { x.inputMode = 'decimal'; }
			x.setAttribute( 'data-ask', i + ':' + what );
			x.addEventListener( 'input', function () {
				var l_ = now();
				if ( ! l_ ) { return; }
				if ( what === 'words' ) { l_.description = x.value.trim(); delete l_.maybe_name; delete l_.said; } else if ( what === 'many' ) {
					var q = Number( K().figure( x.value, false ) );
					l_.quantity = q > 0 ? q : 1;
					if ( q > 0 ) { delete l_.how_many; } else { l_.how_many = a.many; }
				} else {
					var n = K().figure( x.value, true );
					a.typed = x.value;
					l_.unit_price = n === '' ? 0 : Math.max( 0, Number( n ) );
					l_.own_price = l_.unit_price > 0;
				}
				l_.confidence = 100;
				o.sum();
			} );
			x.addEventListener( 'change', function () {
				var l_ = now(), e = what === 'price' && l_ ? atEnd( l_ ) : null;
				if ( e && e.price === Number( l_.unit_price ) ) { l_.description = e.words; }   // it was the price: it is no part of the words any more
				o.again();
			} );
			x.addEventListener( 'blur', function () { setTimeout( function () { if ( ! typing( c ) && c.drawLater ) { o.lines(); } }, 150 ); } );
			x.addEventListener( 'keydown', function ( e ) {
				if ( e.key !== 'Enter' ) { return; }
				e.preventDefault();
				var next = missing( c );
				if ( next && ! ( next.i === i && next.what === what ) ) { to( c, next ); } else { x.blur(); }
			} );
			l.appendChild( x );
			f.appendChild( l );
			return x;
		}
		if ( a.words ) { box( 'words', T( 'What is it for?' ), li.description || '', T( 'Fix the fence' ) ); }
		var unit = /\(per (hour|day)\)$/.exec( String( li.description || '' ).trim() );
		if ( a.price ) { box( 'price', unit ? ( unit[ 1 ] === 'hour' ? T( 'What does one hour cost?' ) : T( 'What does one day cost?' ) ) : ( Number( li.quantity ) > 1 ? T( 'What does one cost?' ) : T( 'What does it cost?' ) ), a.typed || ( Number( li.unit_price ) ? K().typed( String( li.unit_price ) ) : '' ), K().money( 120 ) ); }
		if ( a.many ) { box( 'many', T( 'How many %s?', a.many ), li.how_many ? '' : K().typed( String( li.quantity ) ), '3' ); }
		if ( li.how_many ) {
			f.appendChild( K().btn( T( 'Just one' ), 'zest-btn-secondary', function () {
				delete now().how_many;
				delete c.marks[ i ].ask;
				o.lines();
				o.again();
			} ) );
		}
		var last = a.price && ! Number( li.unit_price ) ? atEnd( li ) : null;
		if ( last ) {
			f.appendChild( K().btn( T( 'It is %s', K().money( last.price ) ), 'zest-btn-secondary', function () {
				var l = now();
				l.description = last.words;
				l.unit_price = last.price;
				l.own_price = true;
				l.confidence = 100;
				delete c.marks[ i ].ask;
				o.lines();
				o.again();
			} ) );
		}
		if ( a.price && ! Number( li.unit_price ) && c.est.line_items.some( function ( x ) { return Number( x.unit_price ) > 0; } ) ) {   // "and haul it away"
			f.appendChild( K().btn( T( 'It is included' ), 'zest-btn-secondary', function () {
				var l = now();
				l.included = true;
				l.unit_price = 0;
				l.sub_description = l.sub_description || T( 'Included' );
				delete l.own_price;
				delete c.marks[ i ].ask;
				o.lines();
				o.again();
			} ) );
		}
		if ( li.maybe_name && ! c.est.customer.name ) {
			f.appendChild( K().btn( T( '%s is the customer', li.description ), 'zest-btn-secondary', function () {
				var name = li.description;
				li.description = '';
				delete li.maybe_name;
				a.words = true;
				o.who( name );
				to( c, { i: i, what: 'words' } );
			} ) );
		}
		return f;
	}

	/* ------------------------------------------------------------ for whom */

	var KEYS = [ 'email', 'phone', 'street', 'city', 'state', 'zip' ];

	/**
	 * o: { typed: what stands in the box they are in, or undefined when the estimate was just read; box: which one; host(): the place
	 * under it; fill(): the boxes are drawn again; off(): this question is an old one }. By the very number or address, or by a whole name that only one of them has, the rest is filled in at once, and that is said,
	 * with a way back; by a part of a name it is a tap: two customers can have the same one.
	 */
	function people( c, o ) {
		var w = c.est.customer, q = o.typed !== undefined ? o.typed : ( digits( w.phone ).length >= 7 ? w.phone : ( w.email || w.name || '' ) );
		if ( String( q ).trim().length < 2 ) { o.host().innerHTML = ''; return; }
		K().post( 'zest_people', { q: q } ).then( function ( res ) {
			if ( o.off() ) { return; }
			var all = ( ( res && res.success && res.data.people ) || [] ).filter( function ( p ) {
				return KEYS.some( function ( k ) { return p[ k ] && ! w[ k ]; } ) || ( p.name && p.name.toLowerCase() !== String( w.name || '' ).toLowerCase() );
			} );
			var host = o.host();
			host.innerHTML = '';
			if ( ! all.length ) { return; }
			var sure = all.filter( function ( p ) { return p.sure; } );
			var named = ! w.name || ( sure.length === 1 && sure[ 0 ].name.toLowerCase().indexOf( String( w.name ).toLowerCase() ) === 0 );
			if ( sure.length === 1 && named ) {
				var was = Object.assign( {}, w );
				take( sure[ 0 ] );
				host = o.host();   // the boxes were drawn again
				var line = K().h( 'div', 'zest-picked' );
				line.appendChild( K().h( 'span', '', sure[ 0 ].number ? T( 'Filled in from estimate #%s.', sure[ 0 ].number ) : T( 'Filled in from an earlier visit.' ) ) );
				line.appendChild( K().btn( T( 'Undo' ), 'zest-btn-secondary', function () { Object.keys( w ).forEach( function ( k ) { delete w[ k ]; } ); Object.assign( w, was ); o.fill(); } ) );
				host.appendChild( line );
				return;
			}
			var row = K().h( 'div', 'zest-usual-row' );
			host.appendChild( K().h( 'div', 'zest-label', T( 'Somebody you wrote to before?' ) ) );
			all.forEach( function ( p ) {
				var b = K().btn( '', 'zest-chip is-person', function () { take( p ); } );
				b.appendChild( K().h( 'span', '', p.name || p.email || p.phone ) );
				var more = [ p.name ? p.email || p.phone : '', p.street ].filter( Boolean ).join( ', ' );
				if ( more ) { b.appendChild( K().h( 'span', 'zest-chip-price', more ) ); }
				row.appendChild( b );
			} );
			host.appendChild( row );
		} );
		function take( p ) {
			if ( p.name ) { w.name = p.name; }
			[ 'email', 'phone' ].forEach( function ( k ) { if ( p[ k ] && ( ! w[ k ] || k === o.box ) ) { w[ k ] = p[ k ]; } } );
			if ( ! w.street || ! p.street || w.street.toLowerCase() === p.street.toLowerCase() ) { [ 'street', 'city', 'state', 'zip' ].forEach( function ( k ) { if ( p[ k ] && ! w[ k ] ) { w[ k ] = p[ k ]; } } ); }   // never the town of another street
			o.fill();
		}
	}

	function town( c, then ) {
		var w = c.est.customer;
		if ( ! on() || ! w.city || w.state ) { return; }
		K().post( 'zest_town', { city: w.city } ).then( function ( res ) { if ( res && res.success && res.data.state && ! w.state ) { w.state = res.data.state; then(); } } );
	}

	/* ------------------------------------------------------------ a tax that was typed */

	function tax( c, again ) {
		var t = c.taxTyped, S = window.ZDZSetup, has = ( c.tax && c.tax.rows ) || [], n = null;
		if ( ! t || ( ! t.percent && has.length ) ) { return null; }   // "plus tax", and it is on it already
		if ( ! t.percent ) {
			if ( ! S || ! S.tax || ! S.may() ) { return null; }
			n = K().h( 'input', 'zest-input zest-tax-much' );
			n.type = 'text';
			n.inputMode = 'decimal';
			n.maxLength = 7;
			n.setAttribute( 'aria-label', T( 'How much is the tax, in percent?' ) );
			n.placeholder = '8.25';
		}
		var pct = K().typed( String( t.percent ) ) + '%';
		if ( has.length ) { return has.some( function ( r ) { return String( r.label ).indexOf( pct ) !== -1 || String( r.label ).indexOf( pct.replace( '%', ' %' ) ) !== -1; } ) ? null : K().h( 'div', 'zest-hint', T( 'You typed a tax of %1$s. What you charge is on it: %2$s.', pct, has.map( function ( r ) { return r.label; } ).join( ', ' ) ) ); }
		if ( ! S || ! S.tax || ! S.may() ) { return null; }
		var row = K().h( 'div', 'zest-picked' + ( n ? ' zest-tax-ask' : '' ) ), b, said = K().h( 'div', '' );
		row.appendChild( K().h( 'span', '', n ? T( 'You wrote "plus tax". How much is it, in percent?' ) : T( '%1$s (%2$s) is not on it yet.', t.name, pct ) ) );
		if ( n ) { row.appendChild( n ); n.addEventListener( 'keydown', function ( e ) { if ( e.key === 'Enter' ) { e.preventDefault(); b.click(); } } ); }
		b = K().btn( T( 'Put it on my estimates' ), 'zest-btn-secondary', function () {
			var much = n ? Number( K().figure( n.value.replace( '%', '' ).trim(), false ) ) : t.percent;
			said.innerHTML = '';
			if ( ! ( much > 0 && much <= 30 ) ) { said.appendChild( K().h( 'div', 'zest-note is-error', T( 'Type a number like 8 or 8.25.' ) ) ); n.focus(); return; }
			b.disabled = true;
			S.tax( t.name, much ).then( function () { again(); }, function ( e ) { b.disabled = false; said.innerHTML = ''; said.appendChild( K().h( 'div', 'zest-note is-error', ( e && e.message ) || T( 'That did not save. Try again.' ) ) ); } );
		} );
		row.appendChild( b );
		row.appendChild( said );
		return row;
	}

	window.ZESTEasy = { on: on, usual: usual, mark: mark, missing: missing, to: to, row: row, typing: typing, people: people, town: town, tax: tax };
}() );
