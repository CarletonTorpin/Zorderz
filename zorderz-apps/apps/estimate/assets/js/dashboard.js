/*
 * Zorderz Estimates - the estimate screens: one estimate opened from a list, the billing documents view, and the
 * admin tools.
 *
 *   ZESTDash.openEstimate(id)        one of this app's estimates, drawn as the customer reads it: its lines (codes cut), the
 *                                    deposit check with its fix, Show code, Edit lines (wording, quantities, prices,
 *                                    press-and-hold choices, the reference and the notes), the sale form, Add
 *                                    measurements; around the lines, sheet.js: where it stands with Approve, Send and Mark
 *                                    accepted, the customer, Signed on paper. "Ask an admin" when it is not yours. A
 *                                    Privacy View account's test estimate, for the account's administrator: its paper,
 *                                    the customer's yes, and Remove, and nothing else
 *   ZESTDash.openDocument(kind, ref, done)  a billing estimate or invoice that is yours (or any, for the admin tier),
 *                                    opened as the billing system has it, with the same editor; when the billing system
 *                                    does not answer, the copy this site keeps, to read only, and it says so. done(saved)
 *                                    runs when it is closed. Also window.ZESTBillingView.open({ kind, id, number, onClose }).
 *   the Documents tab                your documents, and "Open #"
 *   the Tools tab (admin tier)       re-assigning stubs (preview, apply, finish, past batches, undo) and the deposit list
 *   the New tab                      a customer lookup as you type: at most two matches at once, the name searched
 *                                    for first, the rest behind "More matches (n)"; whoever is picked is the estimate's
 *                                    customer (new.js)
 *
 * Every decision is the server's: this file shows what the server sends and sends back what the person chose. Nothing
 * changes on a tap: a change starts with a deliberate press (or a press and hold on a word), and nothing is written
 * until the person reviews the list of changes and saves. Text from the server is always written as text, never as
 * markup.
 *
 * Needs window.zestWidget { ajaxurl, nonce, restBase, restNonce, isAdminTier }.
 */
( function () {
	'use strict';

	var HOLD_MS = 450;
	var MOVE_PX = 8;
	var MAP_KEY = 'zest_line_options_v1';

	function cfg() { return window.zestWidget || {}; }

	function h( tag, cls, text ) {
		var e = document.createElement( tag );
		if ( cls ) { e.className = cls; }
		if ( text !== undefined && text !== null ) { e.textContent = String( text ); }
		return e;
	}

	function btn( label, cls, onClick ) {
		var b = h( 'button', 'zest-btn ' + ( cls || 'zest-btn-secondary' ), label );
		b.type = 'button';
		if ( onClick ) { b.addEventListener( 'click', onClick ); }
		return b;
	}

	// The business's money (Business Profile → Locale), through the theme's kit.
	function money( v ) {
		if ( v === null || v === undefined || v === '' ) { return ''; }
		var n = Number( v ) || 0;
		if ( window.ZDZ && window.ZDZ.ui && typeof window.ZDZ.ui.money === 'function' ) { return window.ZDZ.ui.money( n ); }
		return ( n < 0 ? '-$' : '$' ) + Math.abs( n ).toLocaleString( 'en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 } );
	}

	// A figure in a box, in the business's own number format (Locale -> Number format), through the kit: what is typed becomes
	// a plain number with a point (null: it could be read in two ways), and a plain number becomes what stands in the box.
	// A business that writes "1,234.56" gets both back untouched.
	function readTyped( v, price ) { var K = window.ZDZ && window.ZDZ.ui; return K && K.readNumber ? K.readNumber( v, price ? 2 : 4, price ) : v; }
	function asTyped( v ) { var K = window.ZDZ && window.ZDZ.ui; return K && K.typedNumber ? K.typedNumber( v ) : String( v ); }
	/** " Type it like 1.234,50." for a figure that cannot be read; '' where the business writes "1,234.56" and typed no comma. */
	function typeItLike( price, typed ) {
		var K = window.ZDZ && window.ZDZ.ui;
		return K && K.numberExample && ( K.numberExample() !== '1,234.50' || /,/.test( typed ) ) ? 'Type it like ' + K.numberExample( price ) + '.' : '';
	}
	/**
	 * A typed figure as it is sent: digits and a point, at most two decimals in a price and four in a quantity (an eighth, a third
	 * of something); '' when it is not one. Commas are taken out only
	 * where they stand between thousands ("1,234", "12,34,567"): "1234,50" is not 123450. No cents in a currency without.
	 */
	function plainFigure( typed, price ) {
		var K = window.ZDZ && window.ZDZ.ui, plain = readTyped( typed, price ), mark = K && K.sign ? K.sign().trim() : '';
		if ( plain === null ) { return ''; }
		plain = ( mark ? plain.split( mark ).join( '' ) : plain ).replace( /[$\s]/g, '' );
		if ( ! ( price ? /^-?(?:\d+|\d{1,3}(?:,\d{3})+|\d{1,2}(?:,\d{2})+,\d{3})(?:\.\d{1,2})?$/ : /^-?(?:\d+|\d{1,3}(?:,\d{3})+|\d{1,2}(?:,\d{2})+,\d{3})(?:\.\d{1,4})?$/ ).test( plain ) ) { return ''; }
		plain = plain.replace( /,/g, '' );
		return price && K && K.minorDigits && K.minorDigits() === 0 && /\.\d*[1-9]/.test( plain ) ? '' : plain;
	}

	function rand16() {
		var a = new Uint8Array( 12 );
		( window.crypto || window.msCrypto ).getRandomValues( a );
		return Array.prototype.map.call( a, function ( b ) { return ( '0' + b.toString( 16 ) ).slice( -2 ); } ).join( '' );
	}

	/**
	 * admin-ajax POST. Arrays go as key[] (or key[name] for an object), a file as a file; `json` names fields sent as one JSON
	 * string. ms: give up after so long. An answer with `lost` true never came: nobody knows whether the server did it.
	 */
	function post( action, data, json, ms ) {
		var fd = new FormData();
		fd.append( 'action', action );
		fd.append( 'nonce', cfg().nonce || '' );
		Object.keys( data || {} ).forEach( function ( k ) {
			var v = data[ k ];
			if ( window.Blob && v instanceof window.Blob ) {
				fd.append( k, v, v.name || 'photo.jpg' );
			} else if ( json && json.indexOf( k ) !== -1 ) {
				fd.append( k, JSON.stringify( v ) );
			} else if ( Array.isArray( v ) ) {
				v.forEach( function ( x ) { fd.append( k + '[]', x ); } );
			} else if ( v && typeof v === 'object' ) {
				Object.keys( v ).forEach( function ( kk ) { fd.append( k + '[' + kk + ']', v[ kk ] ); } );
			} else if ( v !== undefined && v !== null ) {
				fd.append( k, v );
			}
		} );
		var stop = ms && window.AbortController ? new window.AbortController() : null, late = stop ? setTimeout( function () { stop.abort(); }, ms ) : null;
		return fetch( cfg().ajaxurl, Object.assign( { method: 'POST', credentials: 'same-origin', body: fd }, stop ? { signal: stop.signal } : {} ) )
			.then( function ( r ) {
				return r.text().then( function ( t ) {
					clearTimeout( late );
					try { return JSON.parse( t ); } catch ( e ) { return { success: false, lost: r.status >= 500, data: { message: 'The server answered in a way the app could not read. Try again.' } }; }
				} );
			} )
			.catch( function () { clearTimeout( late ); return { success: false, lost: true, data: { message: 'Request failed. Please try again.' } }; } );
	}

	function errText( res, fallback ) {
		var d = res && res.data;
		if ( typeof d === 'string' ) { return d; }
		return ( d && d.message ) || fallback || 'That did not work.';
	}

	/* ------------------------------------------------------------ the sheet */

	var sheet = null;

	/** Close, Escape and a tap beside the sheet: asked first when changes would be lost. */
	function leaveSheet() {
		var s = sheet;
		if ( ! s || ! s.busy || ! s.busy() ) { closeSheet(); return; }
		if ( s.asking ) { return; }
		s.asking = true;
		var box = h( 'div', 'zest-sheet-leave' );
		s.body.insertBefore( box, s.body.firstChild );
		confirmBox( box, 'Close without saving your changes?', 'Close without saving', closeSheet, function () { s.asking = false; s.body.removeChild( box ); } );
		if ( box.scrollIntoView ) { box.scrollIntoView( { block: 'nearest' } ); }
	}

	function openSheet( title, onClose ) {
		closeSheet();
		var wrap = h( 'div', 'zest-sheet-wrap' );
		var box = h( 'div', 'zest-sheet' );
		box.setAttribute( 'role', 'dialog' );
		box.setAttribute( 'aria-modal', 'true' );
		var head = h( 'div', 'zest-sheet-head' );
		var t = h( 'div', 'zest-sheet-title', title );
		var x = btn( 'Close', 'zest-btn-secondary zest-sheet-close', leaveSheet );
		head.appendChild( t );
		head.appendChild( x );
		var body = h( 'div', 'zest-sheet-body' );
		box.appendChild( head );
		box.appendChild( body );
		wrap.appendChild( box );
		wrap.addEventListener( 'click', function ( e ) { if ( e.target === wrap ) { leaveSheet(); } } );
		document.body.appendChild( wrap );
		sheet = { wrap: wrap, body: body, title: t, onClose: onClose };
		return sheet;
	}

	function closeSheet() {
		if ( ! sheet ) { return; }
		var s = sheet;
		sheet = null;
		if ( s.onClose ) { try { s.onClose(); } catch ( e ) { /* closing never fails */ } }
		if ( s.wrap.parentNode ) { s.wrap.parentNode.removeChild( s.wrap ); }
	}

	function note( parent, text, cls ) {
		var n = h( 'div', 'zest-note ' + ( cls || '' ), text );
		parent.appendChild( n );
		return n;
	}

	function confirmBox( parent, question, yesLabel, onYes, onNo ) {
		var box = h( 'div', 'zest-confirm' );
		box.appendChild( h( 'div', 'zest-confirm-q', question ) );
		var row = h( 'div', 'zest-action-row' );
		var no = btn( onNo ? 'Not now' : 'Cancel', 'zest-btn-secondary', function () { parent.removeChild( box ); if ( onNo ) { onNo(); } } );
		var yes = btn( yesLabel, 'zest-btn-primary zest-confirm-yes', function () { parent.removeChild( box ); onYes(); } );
		row.appendChild( no );
		row.appendChild( yes );
		box.appendChild( row );
		parent.appendChild( box );
		no.focus();
	}

	function yesNo( parent, question, onAnswer ) {
		var box = h( 'div', 'zest-confirm' );
		box.appendChild( h( 'div', 'zest-confirm-q', question ) );
		var row = h( 'div', 'zest-action-row' );
		row.appendChild( btn( 'No', 'zest-btn-secondary', function () { parent.removeChild( box ); onAnswer( 'no' ); } ) );
		row.appendChild( btn( 'Yes', 'zest-btn-primary', function () { parent.removeChild( box ); onAnswer( 'yes' ); } ) );
		box.appendChild( row );
		parent.appendChild( box );
	}

	/* ------------------------------------------------------------ the option map (press-and-hold menus) */

	var mapCache = null;

	function haveMap() {
		if ( ! mapCache ) {
			try { mapCache = JSON.parse( sessionStorage.getItem( MAP_KEY ) || 'null' ); } catch ( e ) { mapCache = null; }
		}
		return mapCache && mapCache.fp ? mapCache.fp : '';
	}

	function takeMap( d ) {
		if ( d && d.map && d.map_fp ) {
			mapCache = { fp: d.map_fp, map: d.map };
			try { sessionStorage.setItem( MAP_KEY, JSON.stringify( mapCache ) ); } catch ( e ) { /* memory only */ }
		}
		if ( d && ! d.map_fp ) { mapCache = null; }
		return mapCache && d && mapCache.fp === d.map_fp ? mapCache.map : null;
	}

	function norm( s ) {
		return String( s ).toLowerCase().replace( /[“”″]/g, '"' ).replace( /’/g, "'" ).replace( /[–—]/g, '-' );
	}

	function isWordChar( c ) { return !! c && /[a-z0-9]/i.test( c ); }

	function familyOf( text, map ) {
		var t = ' ' + norm( text ) + ' ';
		var fams = ( map && map.families ) || [];
		for ( var i = 0; i < fams.length; i++ ) {
			var words = fams[ i ].match || [];
			for ( var j = 0; j < words.length; j++ ) {
				var w = norm( words[ j ] );
				if ( ! w ) { continue; }
				var at = t.indexOf( w );
				while ( at !== -1 ) {
					var b = at > 0 ? t.charAt( at - 1 ) : '';
					var e = t.charAt( at + w.length );
					if ( ! isWordChar( b ) && ! ( isWordChar( w.slice( -1 ) ) && isWordChar( e ) ) ) { return fams[ i ]; }
					at = t.indexOf( w, at + 1 );
				}
			}
		}
		return null;
	}

	function slotOptions( map, slot ) {
		var s = map.slots && map.slots[ slot ];
		if ( ! s ) { return []; }
		if ( s.kind === 'color' ) {
			return ( map.colors || [] ).map( function ( c ) { return { id: c.id, label: c.label, write: String( c.label ).toLowerCase(), say: c.say || [] }; } );
		}
		return ( s.options || [] ).map( function ( o ) { return { id: o.id, label: o.label, write: o.write, say: o.say || [] }; } );
	}

	function applyCase( original, write ) {
		if ( original.length > 1 && original.toUpperCase() === original && original.toLowerCase() !== original ) { return write.toUpperCase(); }
		var f = original.charAt( 0 );
		if ( f && f.toLowerCase() !== f ) { return write.charAt( 0 ).toUpperCase() + write.slice( 1 ); }
		return write;
	}

	/** The swappable words of a text: [ { start, end, from, slot, option } ] in code points, longest saying first. */
	function tokens( text, map, fam ) {
		if ( ! map || ! fam ) { return []; }
		var chars = Array.from( String( text ) );
		var low = chars.map( function ( c ) { return norm( c ); } );
		var out = [];
		var taken = [];
		( fam.slots || [] ).forEach( function ( slot ) {
			var says = [];
			slotOptions( map, slot ).forEach( function ( o ) { ( o.say || [] ).forEach( function ( s ) { says.push( { s: Array.from( norm( s ) ), id: o.id } ); } ); } );
			says.sort( function ( a, b ) { return b.s.length - a.s.length; } );
			says.forEach( function ( say ) {
				for ( var i = 0; i + say.s.length <= low.length; i++ ) {
					var hit = true;
					for ( var k = 0; k < say.s.length; k++ ) { if ( low[ i + k ] !== say.s[ k ] ) { hit = false; break; } }
					if ( ! hit ) { continue; }
					var end = i + say.s.length;
					if ( isWordChar( chars[ i - 1 ] || '' ) || ( isWordChar( say.s[ say.s.length - 1 ] ) && isWordChar( chars[ end ] || '' ) ) ) { continue; }
					var clash = taken.some( function ( r ) { return i < r[ 1 ] && end > r[ 0 ]; } );
					if ( clash ) { continue; }
					taken.push( [ i, end ] );
					out.push( { start: i, end: end, from: chars.slice( i, end ).join( '' ), slot: slot, option: say.id } );
				}
			} );
		} );
		return out.sort( function ( a, b ) { return a.start - b.start; } );
	}

	/** Press and hold (still) opens; a tap only says so; any movement cancels. */
	function onHold( el, fn ) {
		var timer = null, x = 0, y = 0;
		function cancel() { if ( timer ) { clearTimeout( timer ); timer = null; } }
		el.addEventListener( 'pointerdown', function ( e ) {
			x = e.clientX; y = e.clientY;
			cancel();
			timer = setTimeout( function () { timer = null; fn(); }, HOLD_MS );
		} );
		el.addEventListener( 'pointermove', function ( e ) { if ( Math.abs( e.clientX - x ) > MOVE_PX || Math.abs( e.clientY - y ) > MOVE_PX ) { cancel(); } } );
		[ 'pointerup', 'pointerleave', 'pointercancel' ].forEach( function ( ev ) { el.addEventListener( ev, cancel ); } );
		el.addEventListener( 'contextmenu', function ( e ) { e.preventDefault(); } );
	}

	/* ------------------------------------------------------------ the line editor */

	/** What stands around the editor (doc-changes.js): the sizes of extra pieces, and what was changed. */
	function changesKit() { return { h: h, btn: btn, note: note, post: post, errText: errText }; }

	/** The same save sent again (a double tap, a lost answer) carries the same batch, so the server gives its first answer back. */
	function sameSave() {
		var sent = '', batch = '';
		return function ( what ) {
			var now = JSON.stringify( what );
			if ( now !== sent ) { sent = now; batch = rand16() + rand16(); }
			return batch;
		};
	}

	/**
	 * Draws the lines with their rights and collects changes. adapter: { save(changes, reason, sizes, words) -> Promise<res>, onSaved(res),
	 * beside(bar): another button next to "Edit lines", now(lines, more): what they come to with the changes, null for none:
	 * sheet.js foot() }. doc.closing: so many lines at the end are the business's own, and a new one stands above them.
	 * State: changes by key; the base text is never edited in place, only shown struck through with the new words. doc.words
	 * ({ reference, notes, may }) puts the reference and the notes beside them. Gives { count() }: changes not saved yet.
	 */
	function lineEditor( parent, doc, adapter ) {
		var map = takeMap( doc );
		var rights = doc.rights || {};
		var changes = {};   // key -> change
		var swaps = {};     // "i|field" -> [ swap ]
		var words = {};     // reference | notes -> the new words
		var editing = false;
		var reviewing = null;   // the open review: it goes when the changes it shows do
		var drawn = [];         // each line's place on the page
		var box = h( 'div', 'zest-doc-lines' );
		parent.appendChild( box );
		if ( rights.note ) { note( parent, rights.note ); }
		var bar = h( 'div', 'zest-action-row' );
		parent.appendChild( bar );

		function count() { return Object.keys( words ).length + Object.keys( changes ).length + Object.keys( swaps ).reduce( function ( n, k ) { return n + swaps[ k ].length; }, 0 ); }

		function wordsEl( text, i, field, fam ) {
			var span = h( 'span', 'zest-words' );
			var list = editing && rights.options ? tokens( text, map, fam ) : [];
			var chars = Array.from( String( text ) );
			var at = 0;
			var mine = swaps[ i + '|' + field ] || [];
			list.forEach( function ( t ) {
				if ( t.start > at ) { span.appendChild( document.createTextNode( chars.slice( at, t.start ).join( '' ) ) ); }
				var done = mine.filter( function ( s ) { return s.start === t.start; } )[ 0 ];
				var w = h( 'span', 'zest-token' + ( done ? ' is-changed' : '' ) );
				if ( done ) {
					w.appendChild( h( 's', '', t.from ) );
					w.appendChild( document.createTextNode( ' ' + done.to ) );
				} else {
					w.textContent = t.from;
				}
				w.title = 'Press and hold to change';
				onHold( w, function () { optionMenu( w, t, i, field ); } );
				w.addEventListener( 'click', function () { if ( ! w.classList.contains( 'is-open' ) ) { w.classList.add( 'is-hint' ); setTimeout( function () { w.classList.remove( 'is-hint' ); }, 900 ); } } );
				span.appendChild( w );
				at = t.end;
			} );
			if ( at < chars.length ) { span.appendChild( document.createTextNode( chars.slice( at ).join( '' ) ) ); }
			return span;
		}

		function optionMenu( anchor, t, i, field ) {
			var menu = h( 'div', 'zest-menu' );
			var label = ( map.slots[ t.slot ] && map.slots[ t.slot ].label ) || 'Choice';
			menu.appendChild( h( 'div', 'zest-menu-title', label ) );
			slotOptions( map, t.slot ).forEach( function ( o ) {
				if ( o.id === t.option ) { return; }
				menu.appendChild( btn( o.label, 'zest-btn-secondary', function () {
					var key = i + '|' + field;
					swaps[ key ] = ( swaps[ key ] || [] ).filter( function ( s ) { return s.start !== t.start; } );
					swaps[ key ].push( { type: 'option', line: i, field: field, start: t.start, end: t.end, from: t.from, to: applyCase( t.from, o.write ), slot: t.slot, option: o.id } );
					menu.parentNode.removeChild( menu );
					draw();
				} ) );
			} );
			menu.appendChild( btn( 'Cancel', 'zest-btn-secondary', function () { menu.parentNode.removeChild( menu ); } ) );
			anchor.parentNode.insertBefore( menu, anchor.nextSibling );
		}

		function closeReview() {
			if ( reviewing && reviewing.parentNode ) { reviewing.parentNode.removeChild( reviewing ); }
			reviewing = null;
		}

		function draw() {
			closeReview();
			box.innerHTML = '';
			drawn = [];
			var come = 0, blind = false;
			( doc.lines || [] ).forEach( function ( l, i ) {
				var row = drawn[ i ] = h( 'div', 'zest-doc-line' + ( changes[ 'r' + i ] ? ' is-removed' : '' ) );
				var fam = map ? familyOf( l.name + ' - ' + l.description, map ) : null;
				var left = h( 'div', 'zest-doc-line-words' );
				var nm = h( 'div', 'zest-row-name' );
				nm.appendChild( changes[ 't' + i + 'name' ] ? document.createTextNode( changes[ 't' + i + 'name' ].to ) : wordsEl( l.name, i, 'name', fam ) );
				left.appendChild( nm );
				var ds = h( 'div', 'zest-line-meta' );
				ds.appendChild( changes[ 't' + i + 'description' ] ? document.createTextNode( changes[ 't' + i + 'description' ].to ) : wordsEl( l.description, i, 'description', fam ) );
				left.appendChild( ds );
				row.appendChild( left );
				var right = h( 'div', 'zest-doc-line-nums' );
				var q = changes[ 'q' + i ] ? changes[ 'q' + i ].to : l.qty;
				var r = changes[ 'p' + i ] ? changes[ 'p' + i ].to : l.rate;
				right.appendChild( h( 'div', '', 'x ' + asTyped( q ) ) );
				blind = blind || l.rate === null || l.rate === undefined;
				come += changes[ 'r' + i ] ? 0 : lineSum( q, r );
				if ( l.rate !== null && l.rate !== undefined ) {
					if ( Number( q ) !== 1 && Number( r ) ) { right.appendChild( h( 'div', 'zest-line-price', money( r ) ) ); }   // of one, or of nothing, the line's amount says it already
					right.appendChild( h( 'div', 'zest-line-sum', money( lineSum( q, r ) ) ) );
				}
				row.appendChild( right );
				if ( editing ) {
					var tools = h( 'div', 'zest-action-row zest-line-tools' );
					if ( rights.text ) {
						tools.appendChild( btn( 'Reword', 'zest-btn-secondary', function () { reword( i, l ); } ) );
					}
					if ( rights.qty ) {
						tools.appendChild( btn( 'Quantity', 'zest-btn-secondary', function () { number( i, 'qty', l.qty ); } ) );
					}
					if ( rights.price && l.rate !== null ) {
						tools.appendChild( btn( 'Price', 'zest-btn-secondary', function () { number( i, 'rate', l.rate ); } ) );
					}
					if ( rights.add_remove ) {
						tools.appendChild( btn( changes[ 'r' + i ] ? 'Keep this line' : 'Remove this line', 'zest-btn-secondary', function () {
							if ( changes[ 'r' + i ] ) { delete changes[ 'r' + i ]; } else { changes[ 'r' + i ] = { type: 'remove', line: i }; }
							draw();
						} ) );
					}
					row.appendChild( tools );
				}
				box.appendChild( row );
			} );
			Object.keys( changes ).forEach( function ( k ) {   // a line added and not saved yet stands with the others
				var c = changes[ k ];
				if ( c.type !== 'add' ) { return; }
				var row = h( 'div', 'zest-doc-line is-added' ), left = h( 'div', 'zest-doc-line-words' ), right = h( 'div', 'zest-doc-line-nums' );
				left.appendChild( h( 'div', 'zest-row-name', c.name ) );
				left.appendChild( h( 'div', 'zest-line-meta', c.description ) );
				right.appendChild( h( 'div', '', 'x ' + asTyped( c.qty ) ) );
				right.appendChild( h( 'div', 'zest-line-price', money( c.rate ) ) );
				right.appendChild( h( 'div', 'zest-line-sum', money( lineSum( c.qty, c.rate ) ) ) );
				row.appendChild( left );
				row.appendChild( right );
				var tools = h( 'div', 'zest-action-row zest-line-tools' );
				tools.appendChild( btn( 'Take it off again', 'zest-btn-secondary', function () { delete changes[ k ]; draw(); } ) );
				row.appendChild( tools );
				box.insertBefore( row, drawn[ drawn.length - ( Number( doc.closing ) || 0 ) ] || null );
				come += lineSum( c.qty, c.rate );
			} );
			if ( adapter.now && ! blind ) { adapter.now( count() ? Math.round( come * 100 ) / 100 : null, count() > 0 && jobsSay().length > 0 ); }
			drawBar();
		}

		/** Enter in a box of one line does what the blue button of its form does. In a text of several lines it stays a new line. */
		function enterUses( f ) {
			f.addEventListener( 'keydown', function ( e ) {
				var go = e.key === 'Enter' && ! e.isComposing && e.target.tagName === 'INPUT' ? f.querySelector( '.zest-btn-primary' ) : null;
				if ( go ) { e.preventDefault(); go.click(); }
			} );
		}

		/** The reference or the notes, typed whole. */
		function word( what ) {
			var notes = what === 'notes', f = h( 'div', 'zest-confirm' );
			var t = h( notes ? 'textarea' : 'input', notes ? 'zest-textarea' : 'zest-input' );
			if ( notes ) { t.rows = 6; } else { t.maxLength = doc.words.max_reference || 100; }
			t.value = what in words ? words[ what ] : doc.words[ what ];
			t.setAttribute( 'aria-label', notes ? 'Notes' : 'Reference' );
			f.appendChild( h( 'div', 'zest-confirm-q', notes ? 'The notes the customer reads' : 'The reference' ) );
			f.appendChild( t );
			var row = h( 'div', 'zest-action-row' );
			row.appendChild( btn( 'Cancel', 'zest-btn-secondary', function () { box.removeChild( f ); } ) );
			row.appendChild( btn( 'Use it', 'zest-btn-primary', function () {
				if ( t.value.trim() === String( doc.words[ what ] ).trim() ) { delete words[ what ]; } else { words[ what ] = t.value; }
				draw();
			} ) );
			f.appendChild( row );
			enterUses( f );
			box.appendChild( f );
			t.focus();
		}

		function reword( i, l ) {
			var f = h( 'div', 'zest-confirm' );
			var n = h( 'input', 'zest-input' ); n.value = l.name;
			var d = h( 'textarea', 'zest-textarea' ); d.value = l.description; d.rows = 3;
			f.appendChild( h( 'div', 'zest-confirm-q', 'Line ' + ( i + 1 ) + ': type the new wording' ) );
			f.appendChild( n ); f.appendChild( d );
			var row = h( 'div', 'zest-action-row' );
			row.appendChild( btn( 'Cancel', 'zest-btn-secondary', function () { box.removeChild( f ); } ) );
			row.appendChild( btn( 'Use this wording', 'zest-btn-primary', function () {
				if ( n.value !== l.name ) { changes[ 't' + i + 'name' ] = { type: 'text', line: i, field: 'name', to: n.value }; delete swaps[ i + '|name' ]; }
				if ( d.value !== l.description ) { changes[ 't' + i + 'description' ] = { type: 'text', line: i, field: 'description', to: d.value }; delete swaps[ i + '|description' ]; }
				draw();
			} ) );
			f.appendChild( row );
			enterUses( f );
			box.insertBefore( f, drawn[ i ].nextSibling );
			n.focus();
		}

		function number( i, kind, was ) {
			var f = h( 'div', 'zest-confirm' ), told = false;
			var inp = h( 'input', 'zest-input' ); inp.inputMode = 'decimal'; inp.value = asTyped( was );
			f.appendChild( h( 'div', 'zest-confirm-q', 'Line ' + ( i + 1 ) + ': ' + ( kind === 'qty' ? 'the new quantity' : 'the new price' ) ) );
			f.appendChild( inp );
			var row = h( 'div', 'zest-action-row' );
			row.appendChild( btn( 'Cancel', 'zest-btn-secondary', function () { box.removeChild( f ); } ) );
			row.appendChild( btn( 'Use it', 'zest-btn-primary', function () {
				var v = plainFigure( inp.value, kind === 'rate' ), like = v ? '' : typeItLike( kind === 'rate', inp.value );
				if ( ! v ) {
					inp.focus();
					if ( like && ! told ) { note( f, like ); told = true; }   // said once
					return;
				}
				changes[ ( kind === 'qty' ? 'q' : 'p' ) + i ] = { type: kind, line: i, to: v };
				draw();
			} ) );
			f.appendChild( row );
			enterUses( f );
			box.insertBefore( f, drawn[ i ].nextSibling );
			inp.focus();
		}

		function addLine() {
			var f = h( 'div', 'zest-confirm' );
			var n = h( 'input', 'zest-input' ), d = h( 'textarea', 'zest-textarea' ), q = h( 'input', 'zest-input' ), r = h( 'input', 'zest-input' );
			d.rows = 2;
			q.value = '1'; q.inputMode = 'decimal';
			r.value = '0'; r.inputMode = 'decimal';
			if ( cfg().solo ) { n.placeholder = 'Fix the shelf'; r.value = ''; }
			[ [ 'Name', n ], [ cfg().solo ? 'Description (optional)' : 'Description', d ], [ 'Quantity', q ], [ 'Price of one', r ] ].forEach( function ( x ) {
				var l = h( 'label', '' );
				l.appendChild( h( 'span', 'zest-label', x[ 0 ] ) );
				l.appendChild( x[ 1 ] );
				f.appendChild( l );
			} );
			var row = h( 'div', 'zest-action-row' );
			row.appendChild( btn( 'Cancel', 'zest-btn-secondary', function () { box.removeChild( f ); } ) );
			var told = null;
			row.appendChild( btn( 'Add it', 'zest-btn-primary', function () {
				if ( ! n.value.trim() ) { n.focus(); return; }
				var qty = plainFigure( q.value, false ), rate = plainFigure( r.value, true ), bad = ! qty ? q : ( ! rate ? r : null );
				if ( bad ) {
					var like = typeItLike( bad === r, bad.value );
					if ( ! told ) { told = note( f, '', 'is-error' ); }
					told.textContent = ( bad === q ? 'The quantity does not look right.' : 'The price does not look right.' ) + ( like ? ' ' + like : '' );
					bad.focus();
					return;
				}
				changes[ 'a' + rand16() ] = { type: 'add', name: n.value, description: d.value, qty: qty, rate: rate };
				draw();
			} ) );
			f.appendChild( row );
			enterUses( f );
			box.appendChild( f );
			n.focus();
		}

		function all() {
			var list = Object.keys( changes ).map( function ( k ) { return changes[ k ]; } );
			Object.keys( swaps ).forEach( function ( k ) { list = list.concat( swaps[ k ] ); } );
			return list;
		}

		/** What the one price of a job becomes with these changes, a sentence each. */
		function jobsSay() { return window.ZESTDocChanges ? window.ZESTDocChanges.jobs( doc, all(), money ) : []; }

		function review() {
			closeReview();
			var f = reviewing = h( 'div', 'zest-confirm' );
			f.appendChild( h( 'div', 'zest-confirm-q', count() + ( count() === 1 ? ' change' : ' changes' ) + '. Nothing is saved until you press Save.' ) );
			var ul = h( 'ul', 'zest-list' );
			if ( 'reference' in words ) { ul.appendChild( h( 'li', '', words.reference.trim() ? 'Reference: "' + words.reference.trim() + '"' : 'Reference taken off' ) ); }
			if ( 'notes' in words ) { ul.appendChild( h( 'li', '', words.notes.trim() ? 'Notes changed' : 'Notes taken off' ) ); }
			all().forEach( function ( c ) {
				var l = ( doc.lines || [] )[ c.line ] || {}, at = 'Line ' + ( c.line + 1 ) + ( l.name ? ' (' + l.name + ')' : '' );
				var t = c.type === 'option' ? at + ': "' + c.from + '" to "' + c.to + '"'
					: c.type === 'text' ? at + ': ' + c.field + ' reworded'
					: c.type === 'qty' ? at + ': quantity ' + asTyped( l.qty ) + ' to ' + asTyped( c.to )
					: c.type === 'rate' ? at + ': price ' + money( l.rate ) + ' to ' + money( c.to )
					: c.type === 'remove' ? at + ' removed'
					: 'New line: ' + c.name + ', ' + asTyped( c.qty ) + ' x ' + money( c.rate );
				ul.appendChild( h( 'li', '', t ) );
			} );
			jobsSay().forEach( function ( t ) { ul.appendChild( h( 'li', '', t ) ); } );
			f.appendChild( ul );
			var sizes = window.ZESTDocChanges ? window.ZESTDocChanges.sizes( f, doc, all(), changesKit() ) : null;
			var why = h( 'input', 'zest-input' ); why.placeholder = 'Why (optional)'; why.maxLength = 300;
			if ( ! cfg().solo ) { f.appendChild( why ); }   // whoever works alone has nobody to tell
			var row = h( 'div', 'zest-action-row' );
			var save = btn( 'Save', 'zest-btn-primary', function () {
				var given = sizes ? sizes() : { sizes: {} };
				if ( given.error ) { return; }   // said beside the size: nothing is sent with one that cannot be read
				save.disabled = true;
				var said = {};
				Object.keys( words ).forEach( function ( k ) { said[ k ] = { to: words[ k ], was: doc.words[ k ] }; } );
				adapter.save( all(), why.value, given.sizes, said ).then( function ( res ) {
					if ( res && res.success ) {
						changes = {}; swaps = {}; words = {}; editing = false;
						adapter.onSaved( res.data || {} );
					} else {
						save.disabled = false;
						note( f, errText( res, 'Nothing was saved.' ), 'is-error' );
						if ( res && res.data && res.data.doc ) { adapter.onSaved( { doc: res.data.doc, moved: true, summary: [] } ); }
					}
				} );
			} );
			save.disabled = true;   // wakes after a beat, so a double tap never saves by accident
			setTimeout( function () { save.disabled = false; }, 700 );
			row.appendChild( btn( 'Back', 'zest-btn-secondary', closeReview ) );
			row.appendChild( save );
			f.appendChild( row );
			parent.insertBefore( f, bar.nextSibling );   // under the button that opened it, not under everything else on the sheet
			if ( f.scrollIntoView ) { f.scrollIntoView( { block: 'nearest' } ); }
		}

		function drawBar() {
			bar.innerHTML = '';
			var can = rights.text || rights.qty || rights.price || rights.add_remove, own = doc.words && doc.words.may;
			if ( ! editing ) {
				if ( can ) { bar.appendChild( btn( 'Edit lines', 'zest-btn-secondary', function () { editing = true; draw(); } ) ); }
				if ( adapter.beside ) { adapter.beside( bar ); }
				return;
			}
			if ( rights.add_remove ) { bar.appendChild( btn( 'Add a line', 'zest-btn-secondary', addLine ) ); }
			if ( own ) {
				bar.appendChild( btn( 'Reference', 'zest-btn-secondary', function () { word( 'reference' ); } ) );
				bar.appendChild( btn( 'Notes', 'zest-btn-secondary', function () { word( 'notes' ); } ) );
			}
			bar.appendChild( btn( 'Stop editing', 'zest-btn-secondary', function () { editing = false; changes = {}; swaps = {}; words = {}; draw(); } ) );
			if ( count() ) { bar.appendChild( btn( 'Review & save (' + count() + ')', 'zest-btn-primary', review ) ); }
			if ( map && rights.options ) { note( bar, 'Press and hold a highlighted word to pick another choice.' ); }
		}

		draw();
		return { count: count, add: function () { if ( ! rights.add_remove ) { return false; } editing = true; draw(); addLine(); return true; } };
	}

	/** A line's amount, rounded as it is billed: to the cent, or to the whole unit of a currency without cents. */
	function lineSum( q, r ) {
		var K = window.ZDZ && window.ZDZ.ui, v = ( Number( q ) || 0 ) * ( Number( r ) || 0 ), per = K && K.minorDigits && K.minorDigits() === 0 ? 1 : 100;
		return ( v < 0 ? -1 : 1 ) * Math.round( Math.abs( v ) * per + 1e-7 ) / per;
	}

	/* ------------------------------------------------------------ one of this app's estimates */

	var estimateSaved = false;   // a list that shows this estimate is read again when the sheet closes

	/** What the other scripts of these screens work with (sheet.js, new.js, change.js, many.js, reading.js). */
	var kit = { h: h, btn: btn, note: note, post: post, errText: errText, confirmBox: confirmBox, yesNo: yesNo, money: money, openSheet: openSheet, listsAgain: listsAgain, askAccess: askAccess, cleanEmail: cleanEmail,
		figure: plainFigure, like: typeItLike, typed: asTyped, lineSum: lineSum, match: { key: matchKey, near: namesNearSame, draw: drawMatches } };

	/** The button that opens the Document desk on this very estimate or invoice, in a layer over this window (ZEST_Desk_Door says when); null when there is no such way. again(): draw it as it is now. */
	function deskButton( door, busy, again ) {
		var L = window.ZESTDeskLayer;
		return door && L && L.can() ? btn( door.label, 'zest-btn-secondary', function ( e ) {
			if ( busy && busy() ) { note( e.target.parentNode, 'You have changes that are not saved. Save them, or stop editing first.', 'is-error' ); return; }
			L.open( door.what, function ( info ) { if ( info.did ) { again(); } } );
		} ) : null;
	}

	function listsAgain() {
		var w = document.getElementById( 'zest-widget' );
		if ( w ) { w.dispatchEvent( new Event( 'zest_open_changed' ) ); }
		if ( window.ZESTBook ) { window.ZESTBook.reload(); }
	}

	document.addEventListener( 'zjob_estimate_job', function () { if ( ! sheet ) { listsAgain(); } } );   // pressed on a list: that one is no longer open

	/**
	 * more: { said: words to show on it, bad: they say that something was not done, press: a button of "Where it stands" to
	 * press, ready( est, out, done ): run once it is drawn, out the place under its lines, done( words ) draws it again,
	 * closed(): run when it is closed }.
	 */
	function openEstimate( id, number, more ) {
		var token = '';
		var s = openSheet( number ? 'Estimate #' + number : 'Estimate', function () {
			if ( token ) { post( 'zest_drop_edit_token', { token: token } ); }
			if ( estimateSaved ) { estimateSaved = false; listsAgain(); }
			if ( more && more.closed ) { more.closed(); }
		} );
		var body = s.body, was = more && more.was;
		if ( was ) {   // read again after a press: what stood there stays, out of reach, until the answer is in, and nothing jumps
			while ( was.body.firstChild ) { body.appendChild( was.body.firstChild ); }
			body.setAttribute( 'aria-busy', 'true' );
			body.inert = true;
			body.parentNode.scrollTop = was.at;
		} else { body.appendChild( h( 'div', 'zest-empty zest-loading', 'Loading…' ) ); }
		post( 'zest_line_edits_load', { id: id, have_map: haveMap() } ).then( function ( res ) {
			if ( sheet !== s ) {   // closed meanwhile, or another one opened
				if ( res && res.success && res.data.token ) { post( 'zest_drop_edit_token', { token: res.data.token } ); }
				return;
			}
			body.innerHTML = '';
			if ( was ) {
				body.removeAttribute( 'aria-busy' );
				body.inert = false;
				if ( ! more.stay ) { body.parentNode.scrollTop = 0; }   // what was done is said at the top
			}
			if ( ! res || ! res.success ) {
				if ( res && res.data && res.data.code === 'pv_test' && res.data.test ) { drawTest( body, res.data.test ); return; }
				note( body, errText( res, 'This estimate could not be opened.' ), 'is-error' );
				if ( res && res.data && res.data.code === 'not_yours' ) { askAccess( body, id, '', function () { openEstimate( id, number ); } ); }
				return;
			}
			var d = res.data;
			token = d.token || '';
			if ( more && more.said && ! ( more.stay && window.ZESTSheet && d.state ) ) { saidNote( body, more ); }
			if ( d.lost ) { note( body, d.lost, 'zest-said' ).setAttribute( 'role', 'status' ); }   // a change that got no answer, and is there
			drawEstimate( s, id, number || ( d.paper && d.paper.number ) || '', d, more || {} );
		} );
	}

	/** An opened estimate as it looks now, to stand there while it is read again. */
	function asItIs( s ) { return { body: s.body.cloneNode( true ), at: s.body.parentNode.scrollTop }; }

	function saidNote( host, more ) {
		var n = note( host, more.said, 'zest-said' + ( more.bad ? ' is-error' : '' ) );
		n.setAttribute( 'role', 'status' );
		return n;
	}

	/** A test estimate, for the administrator of the account that made it: { id, number, customer, state, paper, may_accept, may_remove }. */
	function drawTest( body, t ) {
		body.appendChild( h( 'div', 'zest-row-name', t.customer ) );
		body.appendChild( h( 'div', 'zest-line-meta', [ t.number ? '#' + t.number : '', t.state ].filter( Boolean ).join( ', ' ) ) );
		note( body, 'A test estimate. The Privacy View account you administer made it, and only the two of you see it. It is not changed, billed or followed up.' );
		var acts = h( 'div', 'zest-action-row' );
		var out = h( 'div', 'zest-est-out' );
		acts.appendChild( btn( 'Open the paper', 'zest-btn-secondary', function () { window.open( t.paper, '_blank', 'noopener' ); } ) );
		var ask = function ( label, cls, question, yes, action, then ) {
			acts.appendChild( btn( label, cls, function () {
				out.innerHTML = '';
				confirmBox( out, question, yes, function () {
					post( action, { estimate_id: t.id } ).then( function ( res ) {
						if ( ! res || ! res.success ) { note( out, errText( res ), 'is-error' ); return; }
						var w = document.getElementById( 'zest-widget' );
						if ( w ) { w.dispatchEvent( new Event( 'zest_open_changed' ) ); }   // the group on Open is read again
						then();
					} );
				} );
			} ) );
		};
		if ( t.may_accept ) { ask( 'Accept as the customer', 'zest-btn-primary', 'Say yes to this test estimate, as its customer would?', 'Yes, accept it', 'zest_pv_accept', function () { openEstimate( t.id, t.number ); } ); }
		if ( t.may_remove ) { ask( 'Remove', 'zest-btn-secondary', 'Remove this test estimate? It is then gone for both of you.', 'Yes, remove it', 'zest_pv_remove', closeSheet ); }
		body.appendChild( acts );
		body.appendChild( out );
	}

	/** "Ask an admin" for somebody else's estimate, by the app's id or by its number; again(): look whether the answer came. */
	function askAccess( body, id, number, again ) {
		var t = h( 'textarea', 'zest-textarea' ); t.rows = 2; t.placeholder = 'Why do you need it? (optional)';
		t.setAttribute( 'aria-label', 'Why do you need it?' );
		body.appendChild( t );
		var row = h( 'div', 'zest-action-row' ), out = h( 'div', '' );
		row.appendChild( btn( 'Ask an admin', 'zest-btn-primary', function ( e ) {
			e.target.disabled = true;
			post( 'zest_request_access', Object.assign( { note: t.value }, id ? { id: id } : { number: number } ) ).then( function ( res ) {
				var ok = res && res.success;
				if ( ! ok ) { e.target.disabled = false; }
				note( out, ok ? ( ( res.data && res.data.message ) || 'Asked. You will be told the answer.' ) : errText( res ), ok ? '' : 'is-error' );
			} );
		} ) );
		if ( again ) { row.appendChild( btn( 'Check again', 'zest-btn-secondary', again ) ); }
		body.appendChild( row );
		body.appendChild( out );
	}

	function drawEstimate( s, id, number, d, more ) {
		var press = more.press, body = s.body, head = d.head || {}, S = window.ZESTSheet, own = d.paper || {}, at = d.state || {};
		if ( at.alone && s.title ) {   // whoever works alone opens it as what it is by now
			s.title.textContent = at.invoice && at.invoice.id ? 'Invoice #' + at.invoice.number : ( own.number || number ? 'Estimate #' + ( own.number || number ) : 'Estimate' );
		}
		if ( d.from === 'local' && head.billing !== false ) { note( body, 'This is the app\'s own copy: the billing system could not be read just now, or it has none.' ); }
		if ( S && d.paper ) {
			S.head( body, { to: own.to, number: at.alone && at.invoice && at.invoice.id ? '' : own.number || number, date: own.date, reference: ( d.words || {} ).reference }, kit );
			if ( head.contact ) { body.appendChild( h( 'div', 'zest-line-meta', head.contact ) ); }
		} else {
			if ( head.customer ) { body.appendChild( h( 'div', 'zest-row-name', head.customer ) ); }
			[ head.address, head.contact ].filter( Boolean ).forEach( function ( w ) { body.appendChild( h( 'div', 'zest-line-meta', w ) ); } );
		}
		var person = h( 'div', 'zest-person' );
		body.appendChild( person );
		var dep = h( 'div', 'zest-dep' );
		body.appendChild( dep );
		depositCheck( dep, id, function ( words ) { done( words ); } );
		var lines = h( 'div', 'zest-lines-part' );
		body.appendChild( lines );
		var said = h( 'div', '' );   // a change said in words, under the lines it is about
		body.appendChild( said );
		var sums = null, est = null, batch = sameSave(), done = function ( words ) { est.saved(); est.reopen( words ); };
		var editor = lineEditor( lines, { lines: d.lines, closing: d.closing, jobs: d.jobs, rights: d.rights, words: d.words, map: d.map, map_fp: d.map_fp, size_limits: d.size_limits }, {
			now: function ( come, more ) { if ( sums ) { sums( come, more ); } },
			save: function ( changes, reason, sizes, words ) {
				return post( 'zest_line_edits_save', { id: id, token: d.token, base: d.base, changes: changes, reason: reason, sizes: sizes, words: words, batch: batch( [ changes, reason, sizes, words ] ) }, [ 'changes', 'sizes', 'words' ] );
			},
			onSaved: function ( r ) {
				if ( r.moved ) { return; }
				estimateSaved = true;
				openEstimate( id, number, { said: savedWords( r ), stay: more.todo === 'add', was: asItIs( s ) } );   // something was added before the invoice: that is the next button
			},
			beside: function ( bar ) {
				if ( window.ZESTChange && d.may_say ) { bar.appendChild( btn( 'Change it with words', 'zest-btn-secondary', function () { said.innerHTML = ''; window.ZESTChange.open( said, est, kit, done ); } ) ); }
			}
		} );
		s.busy = function () { return editor.count() > 0; };
		if ( S && d.paper ) {
			var sum = ( d.lines || [] ).reduce( function ( n, l ) { return n + lineSum( l.qty, l.rate ); }, 0 ), all = typeof head.total === 'number' ? head.total : null;
			var gap = all === null ? 0 : Math.round( ( all - sum ) * 100 ) / 100;
			sums = S.foot( body, { totals: all === null ? null : { subtotal: Math.round( sum * 100 ) / 100, tax: gap > 0 ? gap : 0, gap: gap < 0 ? gap : 0, total: all }, notes: own.notes, terms: own.terms }, kit );
		} else if ( typeof head.total === 'number' ) {
			var t = h( 'div', 'zest-totals' );
			t.appendChild( h( 'div', 'zest-row-name', 'Total ' + money( head.total ) ) );
			body.appendChild( t );
		}
		( d.codes || [] ).forEach( function ( c ) { showCode( body, c ); } );
		est = {
			id: id, number: number, d: d, busy: s.busy,
			here: function () { return sheet === s; },
			saved: function () { estimateSaved = true; },
			/** Drawn afresh, with what was done in words. press: the next question, asked at once. stay: what was pressed stands under "Where it stands", so the words and the sheet stay there. */
			reopen: function ( said, bad, press, stay ) { if ( sheet === s ) { openEstimate( id, number, { said: said, bad: bad, press: press, stay: stay, was: asItIs( s ) } ); } else if ( estimateSaved ) { estimateSaved = false; listsAgain(); } }
		};
		if ( S && d.state && d.customer ) { S.person( person, est, kit ); }
		var told = S && d.state && more.stay && more.said ? saidNote( body, more ) : null;
		var bar = S && d.state ? S.stand( body, est, kit ) : null;
		var acts = h( 'div', 'zest-action-row' );
		var out = h( 'div', 'zest-est-out' );
		if ( head.paper ) { acts.appendChild( btn( 'Print', 'zest-btn-secondary', function () { window.open( head.paper, '_blank', 'noopener' ); } ) ); }
		if ( window.ZESTSaleForm ) { acts.appendChild( btn( 'Sale form', 'zest-btn-secondary', function () { window.ZESTSaleForm.open( out, id, kit ); } ) ); }
		if ( S ) { acts.appendChild( btn( 'Signed on paper', 'zest-btn-secondary', function () { out.innerHTML = ''; S.paperSigning( out, id, kit, done ); } ) ); }
		var desk = deskButton( d.desk, s.busy, function () { done( '' ); } );
		if ( desk ) { acts.appendChild( desk ); }
		if ( d.may_measure !== false ) { acts.appendChild( btn( 'Add measurements', 'zest-btn-secondary', function () { out.innerHTML = ''; measurements( out, id ); } ) ); }
		var one = S && d.state && d.state.alone;   // for one person the next step stands alone, and the rest is a press away
		if ( ! one ) { body.appendChild( acts ); body.appendChild( out ); }
		var beside = h( 'div', 'zest-action-row zest-beside' );   // what another app can do with it puts its button here ("Send as job")
		beside.setAttribute( 'data-estimate', id );
		if ( one && ( ! d.state.accepted || ( d.state.visit && d.state.visit.done ) ) ) { beside.className += ' is-later'; }   // before the yes it goes out first, and once the work is done the invoice comes first
		body.appendChild( beside );
		if ( one ) {
			var rest = h( 'details', 'zest-original zest-more-ways' );
			rest.appendChild( h( 'summary', '', 'Print and more' ) );
			rest.appendChild( acts );
			rest.appendChild( out );
			body.appendChild( rest );
		}
		if ( more.ready ) { more.ready( est, said, done ); }
		if ( S && d.state ) { S.more( body, est, kit, bar ); }
		if ( d.changes && window.ZESTDocChanges ) { window.ZESTDocChanges.draw( body, d.changes, changesKit() ); }
		if ( bar && ( more.stay || ( more.todo && more.todo !== 'add' ) ) ) { bar.show( told ); }
		if ( ( more.todo === 'bill' || more.todo === 'billnow' ) && bar ) { bar.press( '.zest-make-invoice, .zest-invoice-go' ); }
		if ( more.todo === 'paid' && bar ) { bar.press( '.zest-pay-go' ); }
		if ( more.todo === 'add' ) { editor.add(); }
		if ( more.todo === 'ask' && bar ) { bar.press( '.zest-text-go, .zest-send-go' ); }   // the words stand ready, as a question
		if ( more.todo === 'billnow' && bar ) { bar.press( '.zest-confirm-yes' ); }   // that was the question they just answered
		if ( press && bar && ! bar.press( press ) && d.state.accepted ) { note( body, d.state.accepted + '.' ); }
	}

	/** What a save did, in one note: the changes, what became of the sizes, and whether the copy reads as it should. */
	function savedWords( r ) {
		return [ 'Saved. ' + ( r.summary || [] ).join( '; ' ) + ( r.invoice ? '.' : '' ), r.invoice, r.sizes, r.verify_note ].filter( Boolean ).join( ' ' );
	}

	function showCode( body, c ) {
		var row = h( 'div', 'zest-code-row' );
		row.appendChild( h( 'span', '', ( c.label || 'Code' ) + ' (sealed)' ) );
		if ( c.may_open ) {
			row.appendChild( btn( 'Show code', 'zest-btn-secondary', function ( e ) {
				var b = e.target; b.disabled = true;
				fetch( String( cfg().restBase || '' ).replace( /\/$/, '' ) + '/sealed/' + encodeURIComponent( c.id ) + '/open', { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': cfg().restNonce || '' } } )
					.then( function ( r ) { return r.json(); } )
					.then( function ( j ) {
						var out = h( 'strong', 'zest-code', j && j.code ? j.code : ( ( j && j.message ) || 'Not available.' ) );
						row.replaceChild( out, b );
						setTimeout( function () { if ( out.parentNode ) { out.textContent = '(hidden again)'; } }, 30000 );
					} )
					.catch( function () { b.disabled = false; } );
			} ) );
		}
		body.appendChild( row );
	}

	function depositCheck( box, id, done ) {
		post( 'zest_dep_check', { id: id } ).then( function ( res ) {
			if ( ! res || ! res.success ) { return; }
			var d = res.data;
			if ( d.hint ) { box.className = 'zest-dep is-possible'; box.appendChild( h( 'div', 'zest-hint', d.hint ) ); return; }   // for one person, where nobody knows the place
			if ( ! d.findings || ! d.findings.length ) { return; }
			if ( d.one ) {   // one person: what it may be, and one press
				box.className = 'zest-dep is-possible';
				box.appendChild( h( 'div', 'zest-hint', d.one.says ) );
				var put = btn( d.one.button, 'zest-btn-primary', function () {
					put.disabled = true;
					post( 'zest_dep_fix', { id: id, step: 'one' } ).then( function ( a ) {
						if ( a && a.success ) { done( a.data.message ); return; }
						put.disabled = false;
						note( box, errText( a ), 'is-error' );
					} );
				} );
				box.appendChild( put );
				return;
			}
			box.className = 'zest-dep ' + ( d.sure ? 'is-sure' : 'is-possible' );
			box.appendChild( h( 'div', 'zest-row-name', d.sure ? 'This asks a deposit over the limit' : 'This may ask a deposit over the limit' ) );
			if ( d.limit ) { box.appendChild( h( 'div', 'zest-line-meta', d.limit ) ); }
			d.findings.forEach( function ( f ) { box.appendChild( h( 'div', 'zest-hint', f.where + ': "' + f.words + '" (' + f.why + ')' ) ); } );
			if ( d.may_fix ) {
				box.appendChild( btn( 'Fix the deposit wording', 'zest-btn-secondary', function ( e ) {
					e.target.disabled = true;
					post( 'zest_dep_fix', { id: id, step: 'preview' } ).then( function ( p ) {
						if ( ! p || ! p.success ) { note( box, errText( p ), 'is-error' ); return; }
						var f = p.data;
						var c = h( 'div', 'zest-confirm' );
						c.appendChild( h( 'div', 'zest-confirm-q', 'These words come out:' ) );
						( f.removed || [] ).forEach( function ( r ) { c.appendChild( h( 'div', 'zest-hint', r ) ); } );
						if ( f.wrote ) { c.appendChild( h( 'div', 'zest-confirm-q', 'And this goes in: ' + f.wrote ) ); }
						var row = h( 'div', 'zest-action-row' );
						row.appendChild( btn( 'Cancel', 'zest-btn-secondary', function () { box.removeChild( c ); } ) );
						row.appendChild( btn( 'Make these changes', 'zest-btn-primary', function () {
							post( 'zest_dep_fix', { id: id, step: 'apply', token: f.token } ).then( function ( a ) {
								note( box, a && a.success ? a.data.message : errText( a ), a && a.success ? '' : 'is-error' );
							} );
						} ) );
						c.appendChild( row );
						box.appendChild( c );
					} );
				} ) );
			}
		} );
	}

	/** What was measured afterwards: { id } of this app's estimate, or { doc } of one that only the billing system has (measurements.js). */
	function measurements( out, id, doc ) {
		if ( window.ZESTMeasure ) { window.ZESTMeasure.open( out, doc ? { doc: doc } : { id: id }, { h: h, btn: btn, note: note, post: post, errText: errText } ); }
	}

	/* ------------------------------------------------------------ billing documents */

	function openDocument( kind, ref, done ) {
		var s = openSheet( ( kind === 'invoice' ? 'Invoice' : 'Estimate' ) + ( ref.number ? ' #' + ref.number : '' ), function () { if ( done ) { done( !! s.saved ); } } );
		var body = s.body, asked = 0;
		function read( live ) {
			var turn = ++asked;
			body.innerHTML = '';
			body.appendChild( h( 'div', 'zest-empty zest-loading', 'Loading…' ) );
			post( 'zest_bv_load', { kind: kind, id: ref.id || '', number: ref.number || '', live: live ? '1' : '', have_map: haveMap() } ).then( function ( res ) {
				if ( turn !== asked || sheet !== s ) { return; }   // closed, or asked again since: this answer is not the one wanted
				body.innerHTML = '';
				if ( ! res || ! res.success ) {
					note( body, errText( res, 'It could not be opened.' ), 'is-error' );
					if ( res && res.data && res.data.code === 'not_yours' && kind === 'estimate' && ref.number ) { askAccess( body, 0, ref.number, function () { read( true ); } ); }
					return;
				}
				if ( res.data.lost ) { note( body, res.data.lost, 'zest-said' ).setAttribute( 'role', 'status' ); }
				if ( res.data.saved ) { savedNote( body, res.data, function () { read( true ); }, function () { s.saved = true; read( false ); } ); }
				var paper = h( 'div', 'zest-bv-paper' );
				body.appendChild( paper );
				drawDocument( paper, res.data, s );
			} );
		}
		read( false );
	}

	/** The document is this site's saved copy: why, how old it is, what it does not hold, a way to ask again, and what the Document desk can do with it meanwhile (then after()). */
	function savedNote( body, d, again, after ) {
		var b = h( 'div', 'zest-bv-saved' );
		b.setAttribute( 'role', 'status' );
		b.appendChild( h( 'strong', '', d.saved.why ) );
		b.appendChild( h( 'div', '', 'This is the copy saved on this site' + ( d.saved.at_text ? ', last updated ' + d.saved.at_text : '' ) + ', to read. Changes wait until the billing system is back.' ) );
		if ( ! d.saved.lines ) { b.appendChild( h( 'div', '', 'The copy does not hold this document\'s lines.' ) ); }
		var row = h( 'div', 'zest-action-row' ), desk = deskButton( d.desk, null, after );
		if ( desk ) { row.appendChild( desk ); }
		row.appendChild( btn( 'Try again', 'zest-btn-secondary', again ) );
		b.appendChild( row );
		body.appendChild( b );
	}

	function drawDocument( body, d, s ) {
		body.innerHTML = '';
		var c = d.customer || {}, S = window.ZESTSheet, place = [ c.city, [ c.state, c.zip ].filter( Boolean ).join( ' ' ) ].filter( Boolean ).join( ', ' );
		var K = window.ZDZ && window.ZDZ.ui, day = function ( v ) { return v && K && K.ymd ? K.ymd( v ) : v; };
		if ( S ) {
			S.head( body, { to: [ c.org, c.name, c.street, place ].filter( function ( w, i, all ) { return w && all.indexOf( w ) === i; } ), number: d.number, date: day( d.date ), due: day( d.due ), word: d.word, reference: d.reference }, kit );
		} else {
			body.appendChild( h( 'div', 'zest-row-name', c.org || c.name || '' ) );
			body.appendChild( h( 'div', 'zest-line-meta', [ c.street, c.city, c.state, c.zip ].filter( Boolean ).join( ', ' ) ) );
			if ( d.date ) { body.appendChild( h( 'div', 'zest-line-meta', 'Date of issue ' + d.date + ( d.reference ? ' - Reference ' + d.reference : '' ) ) ); }
		}
		if ( d.saved ) { d.rights.note = ''; }   // the note above the copy says it
		var batch = sameSave(), sums = null;
		var editor = lineEditor( body, d, {
			now: function ( come, more ) { if ( sums ) { sums( come, more ); } },
			save: function ( changes, reason, sizes, words ) {
				return post( 'zest_bv_save', { kind: d.kind, id: d.id, base: d.base, changes: changes, reason: reason, sizes: sizes, words: words, batch: batch( [ changes, reason, sizes, words ] ) }, [ 'changes', 'sizes', 'words' ] );
			},
			onSaved: function ( r ) {
				if ( s && ! r.moved ) { s.saved = true; }
				if ( r.doc ) { drawDocument( body, r.doc, s ); }
				if ( ! r.moved ) { note( body, savedWords( r ) ); }
				else { note( body, 'It changed in the billing system since you opened it. Here it is now: make your change again.', 'is-error' ); }
			}
		} );
		if ( s ) { s.busy = function () { return editor.count() > 0; }; }
		if ( S ) { sums = S.foot( body, { totals: d.totals, invoice: d.kind === 'invoice', notes: d.notes, terms: d.terms }, kit ); }
		else if ( d.totals ) {
			var t = h( 'div', 'zest-totals' );
			t.appendChild( h( 'div', '', 'Subtotal ' + money( d.totals.subtotal ) ) );
			if ( d.totals.tax ) { t.appendChild( h( 'div', '', 'Tax ' + money( d.totals.tax ) ) ); }
			if ( d.totals.gap ) { t.appendChild( h( 'div', '', 'Not in the lines above ' + money( d.totals.gap ) ) ); }
			t.appendChild( h( 'div', 'zest-row-name', 'Total ' + money( d.totals.total ) ) );
			if ( d.kind === 'invoice' ) { t.appendChild( h( 'div', '', 'Paid ' + money( d.totals.paid ) + ' - Due ' + money( d.totals.outstanding ) ) ); }
			body.appendChild( t );
		}
		if ( d.notes && ! S ) { body.appendChild( h( 'pre', 'zest-pre', d.notes ) ); }
		if ( d.row_id ) { body.appendChild( btn( 'Open in Estimates', 'zest-btn-secondary', function () { openEstimate( d.row_id, d.number ); } ) ); }
		if ( d.kind === 'estimate' && ! d.row_id && ! d.saved && ! d.archived ) {
			var late = h( 'div', 'zest-est-out' );
			body.appendChild( btn( 'Add measurements', 'zest-btn-secondary', function () { measurements( late, 0, d.id ); } ) );
			body.appendChild( late );
		}
		if ( window.ZESTDocChanges ) { window.ZESTDocChanges.draw( body, d, changesKit() ); }
	}

	function documentsPanel( panel ) {
		panel.innerHTML = '';
		var row = h( 'div', 'zest-action-row zest-docs-open' );
		var kind = h( 'select', 'zest-input' );
		kind.setAttribute( 'aria-label', 'Estimate or invoice' );
		[ [ 'estimate', 'Estimate' ], [ 'invoice', 'Invoice' ] ].forEach( function ( o ) { var op = h( 'option', '', o[ 1 ] ); op.value = o[ 0 ]; kind.appendChild( op ); } );
		var num = h( 'input', 'zest-input' ); num.placeholder = 'Number'; num.setAttribute( 'aria-label', 'Number' );
		num.addEventListener( 'keydown', function ( e ) { if ( e.key === 'Enter' ) { e.preventDefault(); row.querySelector( 'button' ).click(); } } );
		row.appendChild( kind ); row.appendChild( num );
		row.appendChild( btn( 'Open', 'zest-btn-primary', function () { if ( num.value.trim() ) { openDocument( kind.value, { number: num.value.trim() } ); } } ) );
		if ( ! onOff( cfg().billing ) && cfg().billing !== undefined ) {   // no billing system: this site keeps the documents itself
			if ( ! onOff( cfg().isAdminTier ) || ! cfg().consoleUrl ) {
				note( panel, 'Your estimates are under Open and History. An administrator keeps the invoices.' );
				return;
			}
			note( panel, 'Turn an estimate into an invoice, record a payment, and print either one. This site keeps them itself.' );
			panel.appendChild( btn( 'Open estimates and invoices', 'zest-btn-primary', function () { window.open( cfg().consoleUrl, '_blank', 'noopener' ); } ) );
			return;
		}
		panel.appendChild( row );
		var list = h( 'div', 'zest-w-list' );
		list.appendChild( h( 'div', 'zest-empty zest-loading', 'Loading…' ) );
		panel.appendChild( list );
		post( 'zest_bv_list', {} ).then( function ( res ) {
			list.innerHTML = '';
			var rows = ( res && res.success && res.data.rows ) || [];
			if ( ! rows.length ) { list.appendChild( h( 'div', 'zest-empty', res && res.success ? 'No documents yet.' : errText( res ) ) ); return; }
			rows.forEach( function ( r ) {
				var el = h( 'div', 'zest-row' );
				var l = h( 'div', '' );
				l.appendChild( h( 'div', 'zest-row-name', r.customer || '' ) );
				l.appendChild( h( 'div', 'zest-row-sub', ( r.kind === 'invoice' ? 'Invoice' : 'Estimate' ) + ' #' + r.number + ( r.when || r.date ? ' \u00b7 ' + ( r.when || r.date ) : '' ) ) );
				el.appendChild( l );
				el.appendChild( h( 'span', 'zest-badge', r.word || r.status || '' ) );
				el.addEventListener( 'click', function () { openDocument( r.kind, { id: r.id, number: r.number } ); } );
				list.appendChild( el );
			} );
		} );
	}

	/* ------------------------------------------------------------ admin tools */

	/** A setting of zestWidget that is on or off: WordPress sends true as "1" and false as nothing. */
	function onOff( v ) { return v === true || v === 1 || v === '1'; }

	function toolsPanel( panel ) {
		panel.innerHTML = '';
		if ( ! onOff( cfg().alone ) ) { reassign( panel ); }   // alone, there is nobody to give a stub to
		panel.appendChild( h( 'div', 'zest-row-name' + ( panel.children.length ? ' zest-part' : '' ), 'Deposits over the limit' ) );
		var dep = h( 'div', 'zest-w-list' );
		panel.appendChild( btn( 'List them', 'zest-btn-secondary', function () { depScan( dep ); } ) );
		panel.appendChild( dep );
	}

	function reassign( panel ) {
		panel.appendChild( h( 'div', 'zest-row-name', 'Re-assign stubs' ) );
		note( panel, 'A stub is an estimate without prices yet. Open stubs still waiting for a salesperson, given to the person Territories\' live rules pick. You see each one before anything is written, and a batch can be undone.' );
		var row = h( 'div', 'zest-action-row' );
		var scope = h( 'select', 'zest-input' );
		[ [ 'test', 'Test customers' ], [ 'real', 'Real customers' ] ].forEach( function ( o ) { var op = h( 'option', '', o[ 1 ] ); op.value = o[ 0 ]; scope.appendChild( op ); } );
		var days = h( 'input', 'zest-input' ); days.value = '90'; days.inputMode = 'numeric'; scope.setAttribute( 'aria-label', 'Whose stubs' );
		var back = h( 'label', 'zest-days' );
		back.appendChild( h( 'span', 'zest-label', 'Days back' ) );
		back.appendChild( days );
		row.appendChild( scope ); row.appendChild( back );
		var out = h( 'div', 'zest-rsg' );
		row.appendChild( btn( 'Preview', 'zest-btn-primary', function ( e ) { e.target.disabled = true; rsgStart( out, scope.value, days.value, function () { e.target.disabled = false; } ); } ) );
		row.appendChild( btn( 'Past batches', 'zest-btn-secondary', function () { rsgBatches( out ); } ) );
		panel.appendChild( row );
		panel.appendChild( out );
	}

	/** The papers over the limit, sorted by what can be done about each: [ key, heading ]. One that may not ask at all is looked at first. */
	var DEP_PARTS = [ [ 'maybe', 'May ask: look at these' ], [ 'invoice', 'Unpaid invoices' ], [ 'accepted', 'Accepted estimates' ], [ 'sent', 'Estimates the customer has' ], [ 'draft', 'Estimates not sent yet' ], [ 'other', 'Other estimates' ] ];

	function depParts( host ) {
		var at = {};
		DEP_PARTS.forEach( function ( p ) {
			var box = h( 'div', '' ), list = h( 'div', 'zest-w-list' ), head = h( 'div', 'zest-list-head' ), n = 0;
			box.hidden = true;
			list.appendChild( head );
			box.appendChild( list );
			host.appendChild( box );
			at[ p[ 0 ] ] = function ( r ) { n++; head.textContent = p[ 1 ] + ' (' + n + ')'; box.hidden = false; list.appendChild( depRow( r ) ); };
		} );
		return function ( r ) { ( at[ ! r.sure ? 'maybe' : r.stage || ( r.kind === 'invoice' ? 'invoice' : 'other' ) ] || at.other )( r ); };
	}

	/**
	 * Goes through this app's estimates, then the billing system's own estimates and its invoices with money owing, a
	 * page at a time, and lists what it finds as it finds it. Stop ends it; a page that was not answered can be asked again.
	 */
	var depTurn = 0;
	function depScan( list ) {
		var turn = ++depTurn, found = 0, KINDS = { own: 'this app\'s estimates', estimate: 'the billing system\'s estimates', invoice: 'the billing system\'s invoices' };
		list.innerHTML = '';
		var rows = h( 'div', 'zest-w-list' ), foot = h( 'div', 'zest-action-row' );
		foot.setAttribute( 'aria-live', 'polite' );
		list.appendChild( rows );
		list.appendChild( foot );
		var put = depParts( rows );
		( function read( kind, page ) {
			foot.innerHTML = '';
			note( foot, 'Reading ' + KINDS[ kind ] + ( page ? ', page ' + ( page + 1 ) : '' ) + '…' );
			foot.appendChild( btn( 'Stop', 'zest-btn-secondary', function () { depTurn++; foot.innerHTML = ''; note( foot, 'Stopped. What is listed was found so far.' ); } ) );
			post( 'zest_dep_scan', { kind: kind, page: page } ).then( function ( res ) {
				if ( turn !== depTurn ) { return; }
				if ( ! res || ! res.success ) {
					foot.innerHTML = '';
					note( foot, errText( res ), 'is-error' );
					foot.appendChild( btn( 'Go on from here', 'zest-btn-secondary', function () { read( kind, page ); } ) );
					return;
				}
				res.data.rows.forEach( function ( r ) { found++; put( r ); } );
				if ( res.data.more ) { read( kind, page + 1 ); return; }
				if ( res.data.next ) { read( res.data.next, 0 ); return; }
				foot.innerHTML = '';
				note( foot, found ? 'That is all of them.' : 'None ask a deposit over the limit.' );
			} );
		}( 'own', 0 ) );
	}

	function depRow( r ) {
		var el = h( 'button', 'zest-row zest-which' );
		el.type = 'button';
		var l = h( 'span', '' );
		l.appendChild( h( 'span', 'zest-row-name', r.customer + ( r.kind === 'invoice' ? ' invoice' : '' ) + ' #' + r.number ) );
		l.appendChild( h( 'span', 'zest-row-sub', r.first ) );
		el.appendChild( l );
		el.appendChild( h( 'span', 'zest-badge', r.sure ? 'over' : 'maybe' ) );
		el.addEventListener( 'click', function () { if ( r.kind === 'own' || ! r.kind ) { openEstimate( r.id, r.number ); } else { openDocument( r.kind, { id: r.id, number: r.number } ); } } );
		return el;
	}

	function rsgStart( out, scope, days, done ) {
		out.innerHTML = '';
		var st = note( out, 'Looking…' );
		post( 'zest_rsg_start', { scope: scope, days: days } ).then( function ( res ) {
			if ( ! res || ! res.success ) { st.textContent = errText( res ); done(); return; }
			if ( ! res.data.batch ) { st.textContent = res.data.message; done(); return; }
			var batch = res.data.batch;
			( function read() {
				post( 'zest_rsg_read', { batch: batch } ).then( function ( r ) {
					if ( ! r || ! r.success ) { st.textContent = errText( r ); done(); return; }
					st.textContent = 'Read ' + r.data.read + ' of ' + r.data.of + '...';
					if ( ! r.data.done ) { read(); return; }
					post( 'zest_rsg_propose', { batch: batch } ).then( function ( p ) {
						done();
						if ( ! p || ! p.success ) { st.textContent = errText( p ); return; }
						rsgPreview( out, p.data );
					} );
				} );
			}() );
		} );
	}

	/**
	 * A re-assign step that writes. The server may answer it with what the step does and ask once more (an owner): shown
	 * in its own words, sent again on a plain yes, and not asked again for the same batch. "Not now" answers
	 * { success: false, declined: true }.
	 */
	var rsgYes = {};
	function rsgWrite( box, action, data, json ) {
		var key = action + '|' + data.batch;
		return post( action, Object.assign( {}, data, rsgYes[ key ] ? { owner_sure: '1' } : {} ), json ).then( function ( res ) {
			if ( ! res || res.success || ! res.data || res.data.needs_confirm !== true || rsgYes[ key ] ) { return res; }
			return new Promise( function ( resolve ) {
				confirmBox( box, res.data.message, 'Yes, go ahead', function () {
					rsgYes[ key ] = true;
					rsgWrite( box, action, data, json ).then( resolve );
				}, function () { resolve( { success: false, declined: true, data: { message: 'Nothing was changed.' } } ); } );
			} );
		} );
	}

	function rsgPreview( out, v ) {
		out.innerHTML = '';
		if ( v.summary ) { note( out, v.summary ); }
		var ticks = {};
		var table = h( 'div', 'zest-w-list' );
		v.rows.forEach( function ( r ) {
			var el = h( 'div', 'zest-row' );
			var l = h( 'div', '' );
			l.appendChild( h( 'div', 'zest-row-name', '#' + r.num + ( r.zip ? ' - ' + r.zip : '' ) + ( r.kinds && r.kinds.length ? ' - ' + r.kinds.join( ', ' ) : '' ) ) );
			l.appendChild( h( 'div', 'zest-row-sub', r.state === 'proposed' ? r.from + ' to ' + r.to + ( r.to_name ? ' (' + r.to_name + ')' : '' ) + ( r.rule && r.rule.no ? ' - rule ' + r.rule.no : '' ) : 'keeps ' + r.from + ( r.why ? ' - ' + r.why : '' ) ) );
			el.appendChild( l );
			if ( r.state === 'proposed' ) {
				var cb = h( 'input', '' ); cb.type = 'checkbox';
				cb.addEventListener( 'change', function () { if ( cb.checked ) { ticks[ r.key ] = true; } else { delete ticks[ r.key ]; } } );
				el.appendChild( cb );
			} else {
				el.appendChild( h( 'span', 'zest-badge', r.state ) );
			}
			table.appendChild( el );
		} );
		out.appendChild( table );
		if ( v.skipped && v.skipped.length ) {
			var sk = h( 'details', '' );
			sk.appendChild( h( 'summary', '', v.skipped.length + ' not eligible' ) );
			v.skipped.forEach( function ( s ) { sk.appendChild( h( 'div', 'zest-hint', '#' + s.num + ': ' + s.why ) ); } );
			out.appendChild( sk );
		}
		var res = h( 'div', '' );
		out.appendChild( btn( 'Apply the ticked ones', 'zest-btn-primary', function ( e ) {
			var keys = Object.keys( ticks );
			if ( ! keys.length ) { note( res, 'Nothing is ticked.' ); return; }
			var go = e.target;
			go.disabled = true;
			( function next() {
				var chunk = keys.splice( 0, 4 );
				if ( ! chunk.length ) {
					post( 'zest_rsg_finish', { batch: v.batch } ).then( function ( f ) { rsgResult( res, f && f.success ? f.data : null, errText( f ) ); } );
					return;
				}
				rsgWrite( res, 'zest_rsg_apply', { batch: v.batch, picks: chunk }, [ 'picks' ] ).then( function ( a ) {
					if ( a && a.declined ) { go.disabled = false; note( res, errText( a ) ); return; }   // nothing was written: the preview stays as it is
					if ( ! a || ! a.success ) { note( res, errText( a ), 'is-error' ); post( 'zest_rsg_finish', { batch: v.batch } ); return; }
					a.data.results.forEach( function ( x ) { note( res, '#' + ( x.num || x.key ) + ': ' + ( x.ok ? 'now ' + x.to : x.why ) ); } );
					next();
				} );
			}() );
		} ) );
		out.appendChild( res );
	}

	function rsgResult( el, r, err ) {
		if ( ! r ) { note( el, err, 'is-error' ); return; }
		var c = r.counts || {};
		note( el, 'Batch ' + r.batch + ': ' + ( c.applied || 0 ) + ' re-assigned' + ( c.changed ? ', ' + c.changed + ' changed since' : '' ) + ( c.failed ? ', ' + c.failed + ' failed' : '' ) + '. Each person was told once.' );
	}

	function rsgBatches( out ) {
		out.innerHTML = '';
		post( 'zest_rsg_batches', {} ).then( function ( res ) {
			if ( ! res || ! res.success ) { note( out, errText( res ), 'is-error' ); return; }
			if ( ! res.data.batches.length ) { note( out, 'No batches yet.' ); return; }
			res.data.batches.forEach( function ( b ) {
				var el = h( 'div', 'zest-row' );
				el.appendChild( h( 'div', '', 'Batch ' + b.batch + ' - ' + b.state + ' - ' + b.created + ( b.by ? ' - ' + b.by : '' ) + ' - ' + ( ( b.counts && b.counts.applied ) || 0 ) + ' applied' ) );
				if ( b.state === 'applied' || b.state === 'partly_undone' ) {
					el.appendChild( btn( 'Undo', 'zest-btn-secondary', function ( e ) {
						var bt = e.target;
						confirmBox( out, 'Put batch ' + b.batch + '\'s estimates back as they were?', 'Yes, undo it', function () {
							bt.disabled = true;
							var run = rand16();
							( function again() {
								rsgWrite( out, 'zest_rsg_undo', { batch: b.batch, run: run } ).then( function ( u ) {
									if ( u && u.declined ) { bt.disabled = false; note( out, errText( u ) ); return; }
									if ( ! u || ! u.success ) { note( out, errText( u ), 'is-error' ); return; }
									if ( ! u.data.done ) { again(); return; }
									note( out, 'Batch ' + b.batch + ': ' + u.data.state + '.' );
								} );
							}() );
						} );
					} ) );
				}
				if ( b.stuck ) {
					el.appendChild( btn( 'Finish it', 'zest-btn-secondary', function () { post( 'zest_rsg_finish', { batch: b.batch } ).then( function ( f ) { rsgResult( out, f && f.success ? f.data : null, errText( f ) ); } ); } ) );
				}
				out.appendChild( el );
			} );
		} );
	}

	/* ------------------------------------------------------------ the customer lookup in New */

	/**
	 * An email address as typed, dictated or pasted, without its sentence's punctuation ("... alex@example.com." keeps
	 * no full stop), as the server's own cleaner does it: opening brackets and quotes go from the front, closing
	 * punctuation, brackets and quotes from the end, and a mailto: prefix. "!", "?" and "{" are legal at the front of
	 * an address, so they stay. '' when what is left is no address. The server decides; this keeps a search honest.
	 */
	function cleanEmail( v ) {
		var s = String( v == null ? '' : v ).trim();
		if ( s.length > 320 ) { return ''; }
		var front = /^[\s(\[<"'\u201C\u2018\uFEFF]+/, back = /[\s.,;:!?)\]}>"'\u201D\u2019\uFEFF]+$/;
		s = s.replace( front, '' ).replace( back, '' ).replace( /^mailto:/i, '' );
		s = s.replace( front, '' ).replace( back, '' ).toLowerCase();
		if ( ! s || [ 'unknown', 'n/a', 'na', 'none', 'no email', 'noemail' ].indexOf( s ) !== -1 ) { return ''; }
		return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test( s ) ? s : '';
	}

	/*
	 * Which match cards show before "More matches (n)", and in what order.
	 *
	 * The server's order is a ranking, but not by name alone: a record with an email and a phone on file outranks one
	 * without, and a nickname or a couple's record scores as high as the exact name. So its first is not always the name
	 * that was searched for. The cards are drawn in this order, the server's order kept inside each step:
	 *   1. a record the server marked as a contact match (auto_fill: the email or phone searched for is its own);
	 *   2. records under the name searched for (capitals, spaces and punctuation aside);
	 *   3. records one letter from it (a letter added, dropped or changed);
	 *   4. everything else.
	 * Two cards show; the rest are behind "More matches (n)". One card shows alone when only one came back, or when the
	 * first card carries the name searched for and the next is neither that name, one letter from it, nor a contact
	 * match. Two records under one name may be two people: both show. Display only: the request, the server's answer
	 * and what Use does are unchanged, and nothing is filled in by itself.
	 */
	function matchKey( fname, lname ) {
		var s = ( String( fname == null ? '' : fname ) + String( lname == null ? '' : lname ) ).toLowerCase();
		if ( s.normalize ) { try { s = s.normalize( 'NFC' ); } catch ( e ) { /* kept as typed */ } }
		return s.replace( /[\s.,'\u2019`"&()\-]+/g, '' );
	}

	function matchNameKey( c ) { return matchKey( c && c.fname, c && c.lname ); }

	/** The same, or one letter added, dropped or changed. */
	function namesNearSame( a, b ) {
		if ( a === b ) { return true; }
		var la = a.length, lb = b.length;
		if ( Math.abs( la - lb ) > 1 ) { return false; }
		var i = 0, j = 0, diff = 0;
		while ( i < la && j < lb ) {
			if ( a.charAt( i ) === b.charAt( j ) ) { i++; j++; continue; }
			if ( ++diff > 1 ) { return false; }
			if ( la > lb ) { i++; } else if ( lb > la ) { j++; } else { i++; j++; }
		}
		return diff + ( la - i ) + ( lb - j ) <= 1;
	}

	/** Indexes into clients, in the order the cards are drawn. */
	function matchOrder( clients, key ) {
		var order = [], seen = {};
		function take( test ) {
			for ( var i = 0; i < clients.length; i++ ) {
				if ( ! seen[ i ] && test( clients[ i ] || {} ) ) { seen[ i ] = true; order.push( i ); }
			}
		}
		take( function ( c ) { return !! c.auto_fill; } );
		if ( key ) {
			take( function ( c ) { return matchNameKey( c ) === key; } );
			take( function ( c ) { return namesNearSame( matchNameKey( c ), key ); } );
		}
		take( function () { return true; } );
		return order;
	}

	/** How many cards show before "More matches (n)": one or two. */
	function matchUpFront( clients, order, key ) {
		if ( ! clients.length ) { return 0; }
		if ( clients.length === 1 ) { return 1; }
		var first = clients[ order[ 0 ] ] || {}, next = clients[ order[ 1 ] ] || {};
		var alone = !! key && matchNameKey( first ) === key && ! next.auto_fill && ! namesNearSame( matchNameKey( next ), key );
		return alone ? 1 : 2;
	}

	/**
	 * Draw the match cards. `state.open`: "More matches" was pressed for this search (typing on keeps it open). Each
	 * card carries its own client, so Use always names that client and no neighbour.
	 */
	function drawMatches( list, clients, searched, state, onUse ) {
		clients = clients || [];
		var key = matchKey( searched && searched.fname, searched && searched.lname );
		var order = matchOrder( clients, key );
		var upFront = matchUpFront( clients, order, key );
		var count = state.open ? clients.length : upFront;
		list.innerHTML = '';
		var cards = [];
		order.slice( 0, count ).forEach( function ( i ) {
			var c = clients[ i ] || {};
			var name = ( ( c.fname || '' ) + ' ' + ( c.lname || '' ) ).trim();
			var el = h( 'div', 'zest-row zest-match' );
			el.tabIndex = -1;
			var words = h( 'div', '' );
			words.appendChild( h( 'div', 'zest-row-name', name || c.organization || 'Unnamed customer' ) );
			var kept = c.withheld ? ( c.has_email || c.has_phone ? ' (contact on file, kept for the salesperson)' : ' (details kept for the salesperson)' ) : '';
			words.appendChild( h( 'div', 'zest-row-sub', [ c.city, c.state ].filter( Boolean ).join( ', ' ) + kept ) );
			el.appendChild( words );
			var use = btn( 'Use', 'zest-btn-secondary zest-match-use', function ( e ) { e.stopPropagation(); onUse( c, name ); } );
			use.setAttribute( 'aria-label', 'Use ' + ( name || c.organization || 'this customer' ) );
			el.appendChild( use );
			el.addEventListener( 'click', function () { onUse( c, name ); } );
			list.appendChild( el );
			cards.push( el );
		} );
		if ( clients.length > count ) {
			var more = btn( 'More matches (' + ( clients.length - count ) + ')', 'zest-btn-secondary zest-match-more', function () {
				state.open = true;
				var added = drawMatches( list, clients, searched, state, onUse )[ upFront ];
				// The focus goes to the first card added, never to a Use button: a second Enter or Space must not pick a
				// customer.
				if ( added && added.focus ) { try { added.focus(); } catch ( e ) { /* a browser that will not focus it: nothing lost */ } }
			} );
			list.appendChild( more );
		}
		return cards;
	}

	/** The customers are the billing system's. Without one there is nobody to find: the customer is typed with the items, and the review offers what an estimate made here knows (new.js, here()). */
	function clientSearch( panel ) {
		var input = document.getElementById( 'zest-input' ), there = cfg().billing;
		if ( ! ( there === true || there === 1 || there === '1' ) || ! panel || ! input || panel.querySelector( '.zest-client-search' ) ) { return; }
		var box = h( 'div', 'zest-client-search' );
		var q = h( 'input', 'zest-input' ); q.placeholder = 'Find a customer (name, email or phone)'; q.setAttribute( 'aria-label', 'Find a customer' );
		var list = h( 'div', 'zest-w-list' );
		list.setAttribute( 'aria-live', 'polite' );
		box.appendChild( q ); box.appendChild( list );
		input.parentNode.insertBefore( box, input );
		var timer = null, seq = 0;
		var state = { open: false };
		function use( c, name ) {
			seq++;                    // a late answer never draws the list again after a customer was picked
			clearTimeout( timer );
			state.open = false;       // the next list starts with "More matches" closed
			list.innerHTML = '';
			q.value = '';
			if ( window.ZESTNew ) { window.ZESTNew.pick( c, name ); }
		}
		/** Nobody in this site's copy of the customer list: said, with a look in the billing system itself (it may be a new one). */
		function nobody( res, p, searched, my ) {
			var own = 'Type the name and the email yourself, on the first line.';
			if ( ! res || ! res.success ) { note( list, errText( res ), 'is-error' ); return; }
			note( list, res.data.ready === false ? 'The customer list is still being copied.' : 'Nobody like this in the customer list.' );
			list.appendChild( btn( 'Look in the billing system', 'zest-btn-secondary', function ( e ) {
				e.target.disabled = true;
				var ask = Object.assign( {}, p );
				delete ask.quick;
				post( 'zest_search_clients', ask ).then( function ( r ) {
					if ( my !== seq ) { return; }
					var found = ( r && r.success && r.data.results ) || [];
					drawMatches( list, found, searched, state, use );
					if ( ! found.length ) { note( list, r && r.success ? 'Nobody found. ' + own : errText( r ), r && r.success ? '' : 'is-error' ); }
				} );
			} ) );
		}
		q.addEventListener( 'input', function () {
			clearTimeout( timer );
			var v = q.value.trim();
			if ( v.length < 2 ) { list.innerHTML = ''; state.open = false; return; }
			timer = setTimeout( function () {
				var my = ++seq;
				var p = { quick: 1 };
				var searched = { fname: '', lname: '' };
				if ( v.indexOf( '@' ) !== -1 ) { p.email = cleanEmail( v ) || v; }
				else if ( /^[\d\s()+.\-]{5,}$/.test( v ) ) { p.phone = v; }
				else {
					var parts = v.split( /\s+/ );
					p.fname = parts.length > 1 ? parts[ 0 ] : '';
					p.lname = parts.length > 1 ? parts.slice( 1 ).join( ' ' ) : parts[ 0 ];
					searched = { fname: p.fname, lname: p.lname };
				}
				post( 'zest_search_clients', p ).then( function ( res ) {
					if ( my !== seq ) { return; }
					var found = ( res && res.success && res.data.results ) || [];
					drawMatches( list, found, searched, state, use );
					if ( ! found.length ) { nobody( res, p, searched, my ); }
				} );
			}, 300 );
		} );
	}

	/* ------------------------------------------------------------ boot */

	function boot() {
		var root = document.getElementById( 'zest-widget' );
		if ( ! root || root.getAttribute( 'data-zest-dash' ) === '1' ) { return !! root; }
		root.setAttribute( 'data-zest-dash', '1' );
		clientSearch( root.querySelector( '[data-panel="new"]' ) );
		root.addEventListener( 'click', function ( e ) {
			var tab = e.target.closest ? e.target.closest( '.zest-w-tab' ) : null;
			if ( tab ) {
				var name = tab.getAttribute( 'data-tab' );
				if ( name === 'docs' ) { documentsPanel( root.querySelector( '[data-panel="docs"]' ) ); }
				if ( name === 'tools' ) { toolsPanel( root.querySelector( '[data-panel="tools"]' ) ); }
				return;
			}
			var row = e.target.closest ? e.target.closest( '#zest-open-list .zest-row, #zest-history-list .zest-row' ) : null;
			if ( row && row.getAttribute( 'data-id' ) ) {
				openEstimate( row.getAttribute( 'data-id' ), row.getAttribute( 'data-number' ) || '' );
			}
		} );
		root.addEventListener( 'keydown', function ( e ) {
			if ( e.key !== 'Enter' && e.key !== ' ' ) { return; }
			var row = e.target.closest ? e.target.closest( '#zest-open-list .zest-row, #zest-history-list .zest-row' ) : null;
			if ( row && row.getAttribute( 'data-id' ) ) {
				e.preventDefault();
				openEstimate( row.getAttribute( 'data-id' ), row.getAttribute( 'data-number' ) || '' );
			}
		} );
		return true;
	}

	/** The document view under the name other apps call: open({ kind, id, number, onClose({ saved }) }). */
	window.ZESTBillingView = { open: function ( o ) { openDocument( o.kind === 'invoice' ? 'invoice' : 'estimate', { id: o.id || '', number: o.number || '' }, function ( saved ) { if ( o.onClose ) { o.onClose( { saved: saved } ); } } ); } };
	window.ZESTDash = { openEstimate: openEstimate, openDocument: openDocument, kit: kit, _match: { key: matchKey, near: namesNearSame, order: matchOrder, upFront: matchUpFront, draw: drawMatches }, _cleanEmail: cleanEmail };
	/** Another app opens one estimate: openApp( 'estimate-creator', { estimate_id: 7 } ). Its sheet comes up over this app's page; with do: 'send' where it stands, with do: 'bill' at its invoice, with do: 'paid' at a payment on it, with do: 'ask' at the words that ask the customer once more, with do: 'add' at a new line. */
	document.addEventListener( 'zdz_app_launch', function ( e ) {
		var d = ( e && e.detail ) || {};
		var id = parseInt( ( d.options || {} ).estimate_id, 10 ) || 0;
		if ( d.appId !== 'estimate-creator' ) { return; }
		var todo = ( d.options || {} )[ 'do' ];
		if ( id > 0 ) { setTimeout( function () { openEstimate( id, '', [ 'bill', 'paid', 'send', 'ask', 'add' ].indexOf( todo ) !== -1 ? { todo: todo } : undefined ); }, 0 ); }
		// openApp( 'estimate-creator', { tab: 'new' } ): the day at the top of home leads to one of its lists.
		var tab = String( ( d.options || {} ).tab || '' ), root = /^[a-z]{2,12}$/.test( tab ) ? document.querySelector( '.zest-w-tab[data-tab="' + tab + '"]' ) : null;
		if ( root ) { root.click(); }
	} );
	if ( ! boot() ) {
		var tries = 0;
		document.addEventListener( 'zdz_widgets_rendered', boot );
		var iv = setInterval( function () { if ( boot() || ++tries > 40 ) { clearInterval( iv ); } }, 250 );
	}
	document.addEventListener( 'keydown', function ( e ) { if ( e.key === 'Escape' ) { leaveSheet(); } } );
}() );
