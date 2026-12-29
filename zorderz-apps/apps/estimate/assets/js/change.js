/**
 * An estimate changed with words, a photo of a note, or both: "make the lamps four, and take the delivery off".
 *   ZESTChange.open( out, est, t, done )        the box under an opened estimate; then what it would change, old and new; then one
 *                                               press makes the change
 *   ZESTChange.show( out, r, est, t, done )     what a change that was read would do, r: { job, res: the server's answer }
 *   est: { id, number, busy(), here() }; t: the helpers of the estimate screens (ZESTDash.kit); done( words ): the change is made
 *
 * The words are read in the background and kept until the change is made or put away, so they are not lost when the sheet is
 * closed: the change then waits under New estimate. Nothing is written before the press, which writes exactly what was shown.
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

	function fresh( out ) {
		var had = out.querySelector( '.zest-said-change' );
		if ( had ) { had.parentNode.removeChild( had ); }
		return out.appendChild( document.createElement( 'div' ) );
	}

	function open( out, est, t, done ) {
		var box = fresh( out ), turn = 0;
		box.className = 'zest-confirm zest-said-change';
		var gone = function () { return ! box.parentNode; };
		var words = t.h( 'textarea', 'zest-textarea' ), files = t.h( 'input', '' ), pick = t.h( 'label', 'zest-upload' ), small = t.h( 'div', 'zest-shots' ), row = t.h( 'div', 'zest-action-row' ), said = t.h( 'div', 'zest-note' );
		box.appendChild( t.h( 'div', 'zest-confirm-q', T( 'What changes on it?' ) ) );
		words.rows = 3;
		words.placeholder = T( 'Such as: make the lamps four, and take the delivery off' );
		words.setAttribute( 'aria-label', T( 'What changes on it?' ) );
		box.appendChild( words );
		small.hidden = true;
		box.appendChild( small );
		files.type = 'file'; files.accept = 'image/*'; files.multiple = true; files.className = 'zest-hidden-file';
		pick.appendChild( files );
		pick.appendChild( t.h( 'span', '', T( 'Photos of a note' ) ) );
		var shots = window.ZESTPhotos.box( small, files, t );
		var see = t.btn( T( 'See the change first' ), 'zest-btn-primary', look );
		row.appendChild( pick );
		row.appendChild( see );
		row.appendChild( t.btn( T( 'Cancel' ), 'zest-btn-secondary', function () { turn++; box.parentNode.removeChild( box ); } ) );
		box.appendChild( row );
		said.setAttribute( 'role', 'status' );
		box.appendChild( said );
		words.focus();

		function say( text, bad ) { said.className = 'zest-note' + ( bad ? ' is-error' : '' ); said.textContent = text || ''; }
		function stop( text ) { see.disabled = false; say( text, true ); }

		function look() {
			var mine = ++turn, off = function () { return gone() || mine !== turn; };
			if ( ! words.value.trim() && ! shots.count() ) { say( T( 'Say what changes, or choose a photo of a note.' ), true ); words.focus(); return; }
			if ( est.busy && est.busy() ) { say( T( 'You have changes to the lines that are not saved. Save them first.' ), true ); return; }
			see.disabled = true;
			say( T( 'Sending…' ) );
			var key = window.ZESTReading.key();
			shots.send( function ( w ) { if ( ! off() ) { say( w ); } } ).then( function ( sent ) {
				if ( off() ) { return; }
				if ( ! sent.ok ) { stop( sent.message ); return; }
				var data = { mode: 'modify', estimate_id: est.id, instruction: words.value.trim(), key: key };
				if ( sent.urls.length ) { data.images = sent.urls; }
				window.ZESTReading.ask( t, 'zest_enqueue_parse', data ).then( function ( res ) {
					if ( off() ) { return; }
					if ( ! res || ! res.success ) { stop( t.errText( res, T( 'It could not be read. Try again.' ) ) ); return; }
					var job = Number( res.data.job );
					window.ZESTReading.follow( t, job, function ( w ) { if ( ! off() ) { say( w ); } }, off ).then( function ( r ) {
						if ( off() ) { return; }
						if ( ! r.ok ) {
							if ( r.reading && r.reading.status === 'error' ) { t.post( 'zest_reading_away', { job: job } ); }   // said here, and the words are still in the box
							stop( r.message );
							return;
						}
						box.parentNode.removeChild( box );
						show( out, { job: job, res: r.result }, est, t, done, function () { t.post( 'zest_reading_away', { job: job } ); open( out, est, t, done ).value = data.instruction; } );
					} );
				} );
			} );
		}
		return words;
	}

	function amount( t, li ) { return t.lineSum( li.quantity === undefined || li.quantity === null || li.quantity === '' ? 1 : li.quantity, li.unit_price ); }

	/** back(): the words again, to say them another way; without it (opened from a card) there is only putting it away. */
	function show( out, r, est, t, done, back ) {
		var box = fresh( out ), res = r.res, doc = res.preview || {}, saving = false;
		box.className = 'zest-confirm zest-said-change';
		var none = ! ( res.said || [] ).length;
		box.appendChild( t.h( 'div', 'zest-confirm-q', none ? T( 'This changes nothing on the lines' ) : T( 'This is what changes' ) ) );
		var list = t.h( 'ul', 'zest-list' );
		( res.said || [] ).forEach( function ( w ) { list.appendChild( t.h( 'li', '', w ) ); } );
		if ( ! none ) { box.appendChild( list ); }
		if ( res.was && typeof res.total === 'number' ) {
			var sum = t.h( 'div', 'zest-row-name' );
			if ( res.was.total !== res.total ) { sum.appendChild( t.h( 's', 'zest-was', t.money( res.was.total ) ) ); sum.appendChild( document.createTextNode( ' ' + t.money( res.total ) ) ); } else { sum.textContent = T( 'It still comes to %s', t.money( res.total ) ); }
			box.appendChild( sum );
		}
		( res.rounded || [] ).concat( res.warnings || [] ).forEach( function ( w ) { box.appendChild( t.h( 'div', 'zest-hint', w ) ); } );
		var after = t.h( 'details', '' );
		after.appendChild( t.h( 'summary', '', T( 'All the lines as they will be' ) ) );
		( doc.line_items || [] ).forEach( function ( li ) {
			var one = t.h( 'div', 'zest-line' ), left = t.h( 'div', 'zest-line-words' );
			left.appendChild( t.h( 'div', '', li.description || '' ) );
			if ( li.sub_description ) { left.appendChild( t.h( 'div', 'zest-line-meta', li.sub_description ) ); }
			if ( li.dimensions && ! Array.isArray( li.dimensions ) ) { left.appendChild( t.h( 'div', 'zest-team-only', T( 'Team only:' ) + ' ' + li.dimensions ) ); }
			one.appendChild( left );
			one.appendChild( t.h( 'div', 'zest-line-price', 'x ' + t.typed( String( li.quantity === undefined || li.quantity === null || li.quantity === '' ? 1 : li.quantity ) ) + ( Number( li.unit_price ) ? ', ' + t.money( amount( t, li ) ) : '' ) ) );
			after.appendChild( one );
		} );
		box.appendChild( after );
		var row = t.h( 'div', 'zest-action-row' ), said = t.h( 'div', 'zest-note' ), go = t.btn( T( 'Make this change' ), 'zest-btn-primary', write );
		said.setAttribute( 'role', 'status' );
		if ( ! none || ( doc.measurement_rows || [] ).length ) { row.appendChild( go ); }
		if ( back ) { row.appendChild( t.btn( T( 'Say it another way' ), 'zest-btn-secondary', function () { if ( ! saving ) { box.parentNode.removeChild( box ); back(); } } ) ); }
		row.appendChild( t.btn( T( 'Leave it as it is' ), 'zest-btn-secondary', function () { if ( ! saving ) { t.post( 'zest_reading_away', { job: r.job } ); box.parentNode.removeChild( box ); } } ) );
		box.appendChild( row );
		box.appendChild( said );
		if ( box.scrollIntoView ) { box.scrollIntoView( { block: 'nearest' } ); }

		function write( e, tried ) {
			if ( saving && ! tried ) { return; }
			if ( est.busy && est.busy() ) { said.textContent = T( 'You have changes to the lines that are not saved. Save them first.' ); return; }
			saving = true;
			go.disabled = true;
			said.className = 'zest-note';
			said.textContent = T( 'Saving…' );
			var data = { estimate_id: res.id || est.id, confirm_hash: res.confirm_hash, doc: doc, job: r.job };
			if ( ( res.image_urls || [] ).length ) { data.images = res.image_urls; }
			t.post( 'zest_update', data, [ 'doc' ], 120000 ).then( function ( a ) {
				if ( a && a.success ) { done( a.data.message || T( 'Estimate #%s is changed.', a.data.number || est.number ) ); return; }
				if ( a && ( a.lost || ( a.data && a.data.code === 'busy' ) ) && r.job && ( tried || 0 ) < 40 ) {   // the change is made once, however often it is asked for
					said.textContent = a.lost ? T( 'No connection. Trying again…' ) : T( 'Saving…' );
					setTimeout( function () { write( null, ( tried || 0 ) + 1 ); }, 3000 );
					return;
				}
				saving = false;
				go.disabled = false;
				said.className = 'zest-note is-error';
				said.textContent = t.errText( a, T( 'Nothing was changed.' ) );
			} );
		}
	}

	window.ZESTChange = { open: open, show: show };
}() );
