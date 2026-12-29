/**
 * "Add measurements", under one estimate: what somebody measured after it was made goes on its lead in the CRM.
 *   open()   first asks the server which lead that is (nothing is typed or photographed for a lead that cannot be found);
 *            then the words, photos, or both; then the block as it will stand on the lead; then one press puts it there.
 * When no lead names the estimate, the person chooses one of the customer's own, or has one made: the server says which.
 * dashboard.js hands over its own helpers ({ h, btn, note, post, errText }); widget.js sends the photos (window.ZESTPhotos).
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

	var WAIT = 1500;    // milliseconds between two questions how the reading stands
	var LOST = 10;      // questions without an answer before it is given up

	/**
	 * @param out where it is drawn (a second press on the button draws it anew, never twice)
	 * @param its { id } this app's estimate, or { doc } one that only the billing system has, by its id there
	 */
	function open( out, its, t ) {
		var had = out.querySelector( '.zest-measure' );
		if ( had ) { had.parentNode.removeChild( had ); }
		var box = t.h( 'div', 'zest-confirm zest-measure' ), choice = '', turn = 0;
		var gone = function () { return ! box.parentNode; };
		out.appendChild( box );
		var said = t.note( box, T( 'Looking for its lead in the CRM…' ) );
		ask( { step: 'check' } ).then( function ( r ) {
			if ( gone() ) { return; }
			box.removeChild( said );
			if ( ! r || ! r.success ) { t.note( box, t.errText( r ), 'is-error' ); return; }
			t.note( box, r.data.lead.words );
			if ( r.data.lead.state === 'choose' ) { choices( r.data.lead ); }
			form( r.data.ref );
		} );

		function ask( data ) {
			var all = {};
			[ its, data ].forEach( function ( o ) { Object.keys( o ).forEach( function ( k ) { all[ k ] = o[ k ]; } ); } );
			return t.post( 'zest_add_measurements', all );
		}

		/** The customer's own leads, and a new one: one of them has to be picked before anything can be added. */
		function choices( lead ) {
			var set = t.h( 'div', 'zest-measure-leads' );
			set.setAttribute( 'role', 'radiogroup' );
			set.setAttribute( 'aria-label', T( 'Its lead in the CRM' ) );
			function one( value, words, more ) {
				var l = t.h( 'label', 'zest-measure-lead' ), i = t.h( 'input', '' ), w = t.h( 'span', '' );
				i.type = 'radio';
				i.name = 'zest-measure-lead';
				i.value = value;
				i.addEventListener( 'change', function () { choice = value; box.dispatchEvent( new window.CustomEvent( 'zest_chosen' ) ); } );
				w.appendChild( t.h( 'span', '', words ) );
				if ( more ) { w.appendChild( t.h( 'span', 'zest-line-meta', ' ' + more ) ); }
				l.appendChild( i );
				l.appendChild( w );
				set.appendChild( l );
			}
			lead.leads.forEach( function ( l ) { one( l.id, l.words ); } );
			if ( lead.make && lead.make.ok ) { one( 'new', T( 'Make its lead now' ), lead.make.words ); }
			box.appendChild( set );
			if ( lead.make && ! lead.make.ok ) { t.note( box, lead.make.words ); }
			choice = null;   // asked, and not answered yet
		}

		function form( ref ) {
			var words = t.h( 'textarea', 'zest-textarea' );
			words.rows = 4;
			words.placeholder = T( 'Type or say the measurements' );
			words.setAttribute( 'aria-label', T( 'Type or say the measurements' ) );
			box.appendChild( words );
			var files = null, pick = null;
			if ( window.ZESTPhotos ) {
				pick = t.h( 'label', 'zest-upload' );
				files = t.h( 'input', '' );
				files.type = 'file'; files.accept = 'image/*'; files.multiple = true; files.hidden = true;
				var label = t.h( 'span', '', T( 'Photos of a note' ) );
				pick.appendChild( files );
				pick.appendChild( label );
				files.addEventListener( 'change', function () {
					var n = files.files ? files.files.length : 0;
					label.textContent = n === 0 ? T( 'Photos of a note' ) : ( n === 1 ? T( '1 photo chosen' ) : T( '%s photos chosen', n ) );
				} );
			}
			var row = t.h( 'div', 'zest-action-row' ), see = t.btn( T( 'See it first' ), 'zest-btn-secondary', look ), shown = t.h( 'div', 'zest-measure-shown' );
			if ( pick ) { row.appendChild( pick ); }
			row.appendChild( see );
			box.appendChild( row );
			box.appendChild( shown );

			function say( text, wrong ) {
				shown.innerHTML = '';
				if ( text ) { t.note( shown, text, wrong ? 'is-error' : '' ); }
			}
			function done( text ) { see.disabled = false; say( text, true ); }

			function look() {
				var mine = ++turn, typed = words.value, list = files && files.files ? Array.prototype.slice.call( files.files ) : [];
				if ( ! typed.trim() && ! list.length ) { say( T( 'Type the measurements, or choose a photo of them.' ), true ); return; }
				see.disabled = true;
				say( T( 'Reading…' ) );
				if ( ! list.length ) { ask( { step: 'preview', text: typed } ).then( function ( r ) { show( r, mine, typed ); } ); return; }
				send( list, 0, [], mine, function ( urls ) {
					t.post( 'zest_enqueue_parse', { mode: 'measure', 'for': ref, text: typed, images: urls } ).then( function ( r ) {
						if ( gone() || mine !== turn ) { return; }
						if ( ! r || ! r.success ) { done( t.errText( r ) ); return; }
						wait( r.data.job, mine, typed, 0 );
					} );
				} );
			}

			function send( list, i, urls, mine, then ) {
				if ( gone() || mine !== turn ) { return; }
				if ( i >= list.length ) { then( urls ); return; }
				say( T( 'Sending photo %1$s of %2$s…', i + 1, list.length ) );
				window.ZESTPhotos.send( list[ i ] ).then( function ( r ) {
					if ( gone() || mine !== turn ) { return; }
					if ( ! r || ! r.success || ! r.data.url ) { done( t.errText( r ) ); return; }
					send( list, i + 1, urls.concat( r.data.url ), mine, then );
				} );
			}

			function wait( job, mine, typed, missed ) {
				t.post( 'zest_job_status', { job: job } ).then( function ( r ) {
					if ( gone() || mine !== turn ) { return; }
					if ( ! r || ! r.success ) {
						if ( missed < LOST ) { setTimeout( function () { wait( job, mine, typed, missed + 1 ); }, WAIT * 2 ); return; }
						done( t.errText( r ) );
						return;
					}
					if ( r.data.status === 'error' ) { done( r.data.error || T( 'The photo could not be read.' ) ); return; }
					if ( r.data.status !== 'done' ) { say( T( 'Reading the photos…' ) ); setTimeout( function () { wait( job, mine, typed, 0 ); }, WAIT ); return; }
					ask( { step: 'preview', job: job, text: typed } ).then( function ( p ) { show( p, mine, typed ); } );
				} );
			}

			/** The block as it will stand on the lead, and the press that puts it there. */
			function show( r, mine, typed ) {
				if ( gone() || mine !== turn ) { return; }
				if ( ! r || ! r.success ) { done( t.errText( r ) ); return; }
				see.disabled = false;
				say( '' );
				( r.data.warnings || [] ).forEach( function ( w ) { t.note( shown, w ); } );
				shown.appendChild( t.h( 'div', 'zest-confirm-q', T( 'This goes on the lead' ) ) );
				shown.appendChild( t.h( 'pre', 'zest-pre', r.data.note ) );
				var told = t.h( 'div', '' ), add = t.btn( T( 'Add to the lead' ), 'zest-btn-primary', function () {
					if ( choice === null ) { return; }
					add.disabled = true;
					told.innerHTML = '';
					ask( { step: 'apply', token: r.data.token, text: typed, choice: choice } ).then( function ( a ) {
						if ( gone() ) { return; }
						if ( a && a.success ) {
							box.innerHTML = '';
							t.note( box, a.data.message );
							return;
						}
						add.disabled = false;
						t.note( told, t.errText( a ), 'is-error' );
					} );
				} );
				add.disabled = choice === null;
				box.addEventListener( 'zest_chosen', function () { add.disabled = false; } );
				if ( choice === null ) { t.note( shown, T( 'Choose the lead above first.' ), 'zest-measure-ask' ); }
				box.addEventListener( 'zest_chosen', function () { var n = shown.querySelector( '.zest-measure-ask' ); if ( n ) { shown.removeChild( n ); } } );
				shown.appendChild( add );
				shown.appendChild( told );
				words.addEventListener( 'input', function () { if ( words.value !== typed && mine === turn ) { turn++; say( T( 'The words changed. Look at it again, then add it.' ) ); } } );
			}
		}
	}

	window.ZESTMeasure = { open: open };
}() );
