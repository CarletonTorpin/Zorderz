/**
 * What a person gives to the reader, and how it comes back. For every screen that has something read: a new estimate, several
 * at once, a change said in words, measurements.
 *
 *   ZESTPhotos.send( file )            one photo, turned upright and made smaller on the phone; answers as the server does, with
 *                                      { url } for the reader
 *   ZESTPhotos.box( host, input, t )   the small pictures of what was chosen in a file box, each with a way to take it out:
 *                                      { count(), clear(), send( say ) }. send() gives { ok, urls } or { ok: false, message };
 *                                      a photo that has arrived is not sent again when a later one fails
 *   ZESTReading.key()                  names one press of a button: sent again on a weak line, it finds what it began
 *   ZESTReading.ask( t, action, data, json )  a request that begins a reading: given up after a while on a line that does not
 *                                      answer, and sent again with the same key
 *   ZESTReading.follow( t, job, say, off )    how a reading stands, until it is there: { ok, result, reading } or { ok: false,
 *                                      message, gone }. say( words ) with the time so far; off() true ends the asking
 *
 * An iPhone keeps its photos in a format of its own (HEIC). Its own browser can open them, and then a JPEG is sent; another
 * browser sends the file as it is, and a server that cannot open it says so in plain words.
 *
 * t: the helpers of the estimate screens (dashboard.js, ZESTDash.kit). T( 'a sentence' ) says it in the site's language where the
 * site has one (window.zestWords, from ZEST_Script_Words).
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

	var SIDE = 2000;   // pixels on the long side: a page of handwriting stays readable, and a phone's photo goes through
	var MOST = 20;     // photos at once, as many as an estimate keeps

	/** Something a canvas can draw: the photo turned upright, or null when this browser cannot open it. */
	function opened( file ) {
		var other = function () {
			return new Promise( function ( done ) {
				if ( ! window.Image || ! window.URL || ! window.URL.createObjectURL ) { done( null ); return; }
				var im = new window.Image(), at = window.URL.createObjectURL( file );
				var end = function ( got ) { window.URL.revokeObjectURL( at ); done( got ); };
				im.onload = function () { end( im.naturalWidth ? im : null ); };
				im.onerror = function () { end( null ); };
				im.src = at;
			} );
		};
		if ( ! window.createImageBitmap ) { return Promise.resolve( null ); }
		return window.createImageBitmap( file, { imageOrientation: 'from-image' } ).catch( other );
	}

	/** A chosen photo made smaller; the file itself when this browser cannot open it. */
	function smaller( file ) {
		if ( ! document.createElement( 'canvas' ).toBlob ) { return Promise.resolve( file ); }
		return opened( file ).then( function ( pic ) {
			if ( ! pic ) { return file; }
			var w = pic.naturalWidth || pic.width, h = pic.naturalHeight || pic.height, by = Math.min( 1, SIDE / Math.max( w, h ) ), c = document.createElement( 'canvas' );
			c.width = Math.max( 1, Math.round( w * by ) );
			c.height = Math.max( 1, Math.round( h * by ) );
			c.getContext( '2d' ).drawImage( pic, 0, 0, c.width, c.height );
			return new Promise( function ( done ) { c.toBlob( function ( b ) { done( b || file ); }, 'image/jpeg', 0.85 ); } );
		} ).catch( function () { return file; } );
	}

	function send( file ) {
		var cfg = window.zestWidget || {};
		return smaller( file ).then( function ( pic ) {
			var body = new FormData();
			body.append( 'action', 'zest_photo' );
			body.append( 'nonce', cfg.nonce );
			body.append( 'photo', pic, pic === file ? file.name : String( file.name || 'note' ).replace( /\.[^.]*$/, '' ) + '.jpg' );
			return fetch( cfg.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( r ) { return r.json(); } );
		} ).catch( function () { return { success: false, data: { message: T( 'The photo could not be sent. Check the connection and try again.' ) } }; } );
	}

	/** t: { h, btn, errText }; changed(): something was added or taken out. */
	function box( host, input, t, changed ) {
		var all = [], label = input.parentNode && input.parentNode.querySelector( 'span' ), first = label ? label.textContent : '';

		function draw() {
			host.innerHTML = '';
			host.hidden = ! all.length;
			all.forEach( function ( p, i ) {
				var one = t.h( 'div', 'zest-shot' ), im = t.h( 'img', 'zest-thumb' );
				im.src = p.at;
				im.alt = T( 'Photo %s', i + 1 );
				im.addEventListener( 'error', function () {   // a format this browser cannot show: its name stands there
					if ( im.parentNode ) { one.replaceChild( t.h( 'span', 'zest-shot-name', p.file.name || T( 'Photo %s', i + 1 ) ), im ); }
				} );
				one.appendChild( im );
				var x = t.btn( '\u00d7', 'zest-btn-secondary zest-shot-out', function () {
					window.URL.revokeObjectURL( p.at );
					all = all.filter( function ( y ) { return y !== p; } );
					draw();
				} );
				x.setAttribute( 'aria-label', T( 'Leave photo %s out', i + 1 ) );
				one.appendChild( x );
				host.appendChild( one );
			} );
			if ( label ) { label.textContent = all.length ? ( all.length === 1 ? T( '1 photo chosen' ) : T( '%s photos chosen', all.length ) ) : first; }
			if ( changed ) { changed(); }
		}

		input.addEventListener( 'change', function () {
			Array.prototype.slice.call( input.files || [] ).forEach( function ( f ) {
				if ( all.length < MOST ) { all.push( { file: f, at: window.URL.createObjectURL( f ), url: '' } ); }
			} );
			input.value = '';   // the same file can be chosen again after it was left out
			draw();
		} );

		return {
			count: function () { return all.length; },
			clear: function () { all.forEach( function ( p ) { window.URL.revokeObjectURL( p.at ); } ); all = []; draw(); },
			send: function ( say ) {
				var list = all.slice();
				return ( function next( i ) {
					if ( i >= list.length ) { return Promise.resolve( { ok: true, urls: list.map( function ( p ) { return p.url; } ) } ); }
					if ( list[ i ].url ) { return next( i + 1 ); }
					say( T( 'Sending photo %1$s of %2$s…', i + 1, list.length ) );
					return send( list[ i ].file ).then( function ( res ) {
						if ( ! res || ! res.success || ! res.data.url ) { return { ok: false, message: t.errText( res, T( 'The photo could not be sent. Try again.' ) ) }; }
						list[ i ].url = res.data.url;
						return next( i + 1 );
					} );
				}( 0 ) );
			}
		};
	}

	/* ------------------------------------------------------------ the reading */

	var GIVE_UP = 25000;    // milliseconds a request that begins a reading may take: the reader works after it, not in it
	var READS_IT = 90000;   // and one that waits for short words to be read
	var TRIES = 3;
	var QUICK = 45000;      // this long it is asked every 1.5 seconds, then every 3
	var MOST_LOST = 60;     // questions in a row without any answer (three minutes) before it is left to the cards

	function key() {
		var a = new Uint8Array( 16 );
		window.crypto.getRandomValues( a );
		return Array.prototype.map.call( a, function ( b ) { return ( '0' + b.toString( 16 ) ).slice( -2 ); } ).join( '' );
	}

	function wait( ms ) { return new Promise( function ( done ) { setTimeout( done, ms ); } ); }

	function ask( t, action, data, json, tried ) {
		return t.post( action, data, json, action === 'zest_parse' ? READS_IT : GIVE_UP ).then( function ( res ) {
			if ( ! res || ! res.lost || ( tried || 0 ) + 1 >= TRIES ) { return res; }
			return wait( 1500 * ( ( tried || 0 ) + 1 ) ).then( function () { return ask( t, action, data, json, ( tried || 0 ) + 1 ); } );
		} );
	}

	/** "Reading the photos… 0:47": how long it has been, so that a long one never looks stuck. */
	function sofar( words, since ) {
		var s = Math.max( 0, Math.round( ( Date.now() - since ) / 1000 ) );
		return words + ' ' + Math.floor( s / 60 ) + ':' + ( '0' + s % 60 ).slice( -2 );
	}

	function stage( d ) {
		var at = ( d.progress && d.progress.stage ) || '';
		return at === 'pricing' ? T( 'Working out the prices…' ) : ( at === 'reading' ? T( 'Reading what you gave…' ) : T( 'Waiting for the reader…' ) );
	}

	function follow( t, job, say, off ) {
		var since = Date.now(), words = T( 'Reading what you gave…' ), lost = 0, clock = null;
		return new Promise( function ( done ) {
			var end = function ( res ) { clearInterval( clock ); done( res ); };
			clock = setInterval( function () { if ( ! off() ) { say( sofar( words, since ) ); } }, 1000 );
			say( sofar( words, since ) );
			( function again() {
				if ( off() ) { end( { ok: false, gone: true, message: '' } ); return; }
				t.post( 'zest_job_status', { job: job }, null, READS_IT ).then( function ( res ) {
					if ( off() ) { end( { ok: false, gone: true, message: '' } ); return; }
					if ( res && res.lost ) {
						if ( ++lost > MOST_LOST ) { end( { ok: false, message: T( 'There is no connection. What you gave is kept: it waits here when you are back.' ) } ); return; }
						words = T( 'No connection. Trying again…' );
						setTimeout( again, 3000 );
						return;
					}
					lost = 0;
					if ( ! res || ! res.success ) { end( { ok: false, message: t.errText( res, T( 'It could not be read. Try again.' ) ) } ); return; }
					var d = res.data;
					if ( d.status === 'done' && d.result ) { end( { ok: true, result: d.result, reading: d.reading } ); return; }
					if ( d.status === 'error' ) { end( { ok: false, message: d.error || T( 'It could not be read. Try again.' ), reading: d.reading } ); return; }
					if ( d.status !== 'queued' && d.status !== 'running' ) { end( { ok: false, gone: true, message: T( 'That reading is not here any more.' ) } ); return; }
					words = stage( d );
					setTimeout( again, Date.now() - since > QUICK ? 3000 : 1500 );
				} );
			}() );
		} );
	}

	window.ZESTPhotos = { send: send, box: box };
	window.ZESTReading = { key: key, ask: ask, follow: follow };
}() );
