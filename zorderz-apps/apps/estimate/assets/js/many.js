/**
 * Several estimates in one text: a page of notes with one customer after the other, each begun by its number or set apart by a
 * line of dashes. Each part becomes a reading of its own (new.js), and they stand together in one group: looked at one by one,
 * then made all at once.
 *   ZESTMany.split( text )              its parts, [ { number, text } ]; [] when it is one estimate
 *   ZESTMany.begin( parts, host, t, pool )  looks up the numbers and has the first MOST parts read; answers the words of the parts
 *                                       that were not taken in, for the box ('': all were). pool: the addresses of photos that
 *                                       were sent with them
 *   ZESTMany.group( list, t, its )      the group's card: list, the readings as the server says them; its, the ways of new.js
 *                                       { card, make, whose, done, result }
 *   ZESTMany.know( list )               every reading that waits, whenever they were asked for
 *   ZESTMany.photos( r, t, changed )    the group's photos on one of its readings: a tap gives one to it or takes it back.
 *                                       changed( addresses ): for the review of it
 *   ZESTMany.given( r )                 the photos it has now, by their addresses
 *   ZESTMany.reading( r, t, again )     { button, asks }: "Read its photos too", there while it has one that was not read
 *
 * A number that is somebody else's estimate is never read and never sent. One that is the person's own gets the lines; one
 * that nobody knows becomes a new estimate with that number as its reference.
 *
 * Photos come with all of them together and belong to nobody until they are given. Only the words are read at first: the
 * reader sees a photo when the person asks for it on the card that has it.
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

	var MOST = 10;

	/** A line that begins an estimate: "#1031", "Estimate 1031:", "est. #EST-0012 -", or the number alone. "1031 Oak Street" does not. */
	var BEGINS = /^[ \t]*(?:(?:#[ \t]*|(?:est(?:imate|\.)?|number|no\.)[ \t]*#?[ \t]*)([A-Z]{2,5}-\d{2,}|\d{3,})\b[ \t]*[:.,\-\u2013]?|(\d{3,})[ \t]*(?:[:\-\u2013][ \t]|$))/i;
	var APART = /^[ \t]*(?:-{3,}|={3,}|\*{3,}|_{3,})[ \t]*$/;

	function split( text ) {
		var parts = [], now = { number: '', text: '' }, numbers = 0, lines = 0;
		String( text ).split( /\r\n|\r|\n/ ).forEach( function ( line ) {
			if ( APART.test( line ) ) { parts.push( now ); now = { number: '', text: '' }; lines++; return; }
			var m = BEGINS.exec( line );
			if ( m ) { parts.push( now ); now = { number: ( m[ 1 ] || m[ 2 ] ).toUpperCase(), text: line.slice( m[ 0 ].length ).trim() }; numbers++; return; }
			now.text += ( now.text ? '\n' : '' ) + line;
		} );
		parts.push( now );
		if ( numbers < 2 && ! lines ) { return []; }
		var out = [], at = {};
		parts.forEach( function ( p ) {
			p.text = p.text.trim();
			if ( p.number && at[ p.number ] ) { at[ p.number ].text = ( at[ p.number ].text + '\n' + p.text ).trim(); return; }   // the same one again further down
			if ( ! p.text ) { return; }
			if ( p.number ) { at[ p.number ] = p; }
			out.push( p );
		} );
		return out.length > 1 ? out : [];
	}

	/** Parts as they can be typed again: each with its number, else set apart by a line of dashes. */
	function together( parts ) { return parts.map( function ( p ) { return ( p.number ? '#' + p.number + '\n' : '' ) + p.text; } ).join( '\n---\n' ); }

	function begin( all, host, t, pool ) {
		host.innerHTML = '';
		var parts = all.slice( 0, MOST ), more = all.slice( MOST ), said = t.note( host, '' ), left = [], group = window.ZESTReading.key(), taken = 0;
		said.setAttribute( 'role', 'status' );
		return ( function next( i ) {
			if ( i >= parts.length ) { return Promise.resolve(); }
			var p = parts[ i ];
			said.textContent = T( 'Sending estimate %1$s of %2$s…', i + 1, parts.length );
			return ( p.number ? t.post( 'zest_for_number', { number: p.number } ) : Promise.resolve( null ) ).then( function ( n ) {
				var its = n && n.success ? n.data : null;
				if ( p.number && ! its ) { left.push( { p: p, why: t.errText( n ) } ); return next( i + 1 ); }
				if ( its && its.state === 'not_yours' ) { left.push( { p: p, why: its.message, ask: true } ); return next( i + 1 ); }
				if ( its && its.closed ) { left.push( { p: p, why: its.closed } ); return next( i + 1 ); }
				var data = { text: p.text, group: group, number: p.number, key: window.ZESTReading.key() };
				if ( its && its.state === 'mine' ) { data.for_id = its.id; }
				if ( pool && pool.length ) { data.pool = pool; }
				return window.ZESTReading.ask( t, 'zest_enqueue_parse', data ).then( function ( res ) {
					if ( res && res.success ) { taken++; } else { left.push( { p: p, why: t.errText( res ) } ); }
					return next( i + 1 );
				} );
			} );
		}( 0 ) ).then( function () {
			host.innerHTML = '';
			left.forEach( function ( l ) {
				var one = t.h( 'div', 'zest-confirm' );
				one.appendChild( t.h( 'div', 'zest-confirm-q', l.p.number ? T( 'Estimate #%s was not read', l.p.number ) : T( 'One part was not read' ) ) );
				one.appendChild( t.h( 'div', 'zest-note is-error', l.why ) );
				one.appendChild( t.h( 'div', 'zest-pre', l.p.text ) );   // what was typed of it stays on the screen
				if ( l.ask ) { t.askAccess( one, 0, l.p.number, null ); }
				host.appendChild( one );
			} );
			if ( more.length ) { t.note( host, T( 'At most %1$s are read at a time. The other %2$s are still in the box: press again for them.', MOST, more.length ) ); }
			return together( left.map( function ( l ) { return l.p; } ).concat( more ) );
		} );
	}

	/* ------------------------------------------------------------ the photos */

	var FEW = 8;       // more photos than this wait behind their line until they are wanted

	var tapped = {};   // reading => the photos it has, as they were tapped here last
	var asking = {};   // reading => they are on their way to the site
	var unfolded = {}; // reading => are its photos to be seen, once somebody said so
	var strips = {};   // what is on the screen, by its place, to be put right after a tap
	var waiting = [];  // every reading that waits, the one on the screen too (know())

	function given( r ) { return tapped[ r.job ] || r.given || []; }

	/** Is it on another reading of the group, or on an estimate that was made of one? */
	function elsewhere( r, p ) { return !! p.gone || waiting.some( function ( o ) { return o.group === r.group && o.job !== r.job && given( o ).indexOf( p.url ) !== -1; } ); }

	/** The photos of this reading's group that were given to none. */
	function free( r ) { return ( r.pool || [] ).filter( function ( p ) { return given( r ).indexOf( p.url ) === -1 && ! elsewhere( r, p ); } ); }

	function redraw() { Object.keys( strips ).forEach( function ( k ) { strips[ k ](); } ); }

	function photos( r, t, changed ) {
		var box = t.h( 'details', 'zest-pool' ), sum = t.h( 'summary', '' ), said = t.h( 'div', 'zest-note is-error' ), row = t.h( 'div', 'zest-shots' ), thumbs = [];
		box.open = unfolded[ r.job ] === undefined ? r.pool.length <= FEW : unfolded[ r.job ];
		box.addEventListener( 'toggle', function () { unfolded[ r.job ] = box.open; } );
		box.appendChild( sum );
		box.appendChild( t.h( 'div', 'zest-line-meta', T( 'Tap a photo to put it on this estimate, or to take it off. It is for your team: the customer does not see it.' ) ) );
		r.pool.forEach( function ( p, i ) {
			var b = t.h( 'button', 'zest-shot zest-shot-pick' ), im = t.h( 'img', 'zest-thumb' );
			b.type = 'button';
			im.src = p.thumb;
			im.alt = '';
			im.loading = 'lazy';
			im.addEventListener( 'error', function () { if ( im.parentNode ) { b.replaceChild( t.h( 'span', 'zest-shot-name', T( 'Photo %s', i + 1 ) ), im ); } } );
			b.appendChild( im );
			b.appendChild( t.h( 'span', 'zest-shot-mark' ) );
			b.addEventListener( 'click', function () { tap( p ); } );
			row.appendChild( b );
			thumbs.push( b );
		} );
		box.appendChild( row );
		said.setAttribute( 'role', 'alert' );
		box.appendChild( said );
		strips[ ( changed ? 'review ' : 'card ' ) + r.job ] = draw;
		draw();
		return box;

		/** What a tap changed, put right where it stands: the picture stays under the finger. */
		function draw() {
			var has = given( r );
			sum.textContent = T( 'Photos for this estimate: %1$s of %2$s selected', has.length, r.pool.length );
			r.pool.forEach( function ( p, i ) {
				var on = has.indexOf( p.url ) !== -1, other = ! on && elsewhere( r, p ), b = thumbs[ i ];
				b.classList.toggle( 'is-on', on );
				b.classList.toggle( 'is-elsewhere', other );
				b.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
				b.setAttribute( 'aria-label', other ? T( 'Photo %s, on another estimate', i + 1 ) : T( 'Photo %s', i + 1 ) );
				b.lastChild.textContent = on ? '\u2713' : '';
			} );
		}

		function tap( p ) {
			var has = given( r ).slice(), at = has.indexOf( p.url );
			if ( at === -1 ) { has.push( p.url ); } else { has.splice( at, 1 ); }
			tapped[ r.job ] = has;
			said.textContent = '';
			redraw();
			if ( changed ) { changed( has ); }
			send();
		}

		/** One request at a time, and the last tap has the last word. */
		function send() {
			if ( asking[ r.job ] ) { return; }
			var now = given( r );
			asking[ r.job ] = true;
			t.post( 'zest_reading_photos', { job: r.job, photos: now }, null, 20000 ).then( function ( res ) {
				asking[ r.job ] = false;
				if ( ! res || ! res.success ) { said.textContent = t.errText( res ); return; }
				r.given = now;
				if ( given( r ) !== now ) { send(); }
			} );
		}
	}

	/** The way to have a photo read that a card was given since: its words once more, with its photos. */
	function reading( r, t, again ) {
		var box = t.h( 'div', '' ), b = t.btn( T( 'Read its photos too' ), 'zest-btn-secondary', function () {
			box.innerHTML = '';
			t.confirmBox( box, T( 'Read this one again, its words together with its photos? What was changed on it since it was read is replaced.' ), T( 'Yes, read it again' ), function () {
				b.disabled = true;
				t.post( 'zest_reading_photos', { job: r.job, photos: given( r ), read: '1' } ).then( function ( res ) {
					b.disabled = false;
					if ( ! res || ! res.success ) { t.note( box, t.errText( res ), 'is-error' ); return; }
					looked[ r.job ] = false;
					again();
				} );
			} );
		} );
		strips[ 'read ' + r.job ] = show;
		show();
		return { button: b, asks: box };
		function show() { b.hidden = ! given( r ).some( function ( u ) { return ( r.read || [] ).indexOf( u ) === -1; } ); }
	}

	/* ------------------------------------------------------------ the group */

	var looked = {};   // readings of a group that were opened, by their number
	var whose = {};    // group => whom they are made for

	function group( list, t, its ) {
		var id = list[ 0 ].group, box = t.h( 'section', 'zest-many' ), ready = list.filter( function ( r ) { return r.status === 'done'; } ), busy = list.some( function ( r ) { return r.status === 'queued' || r.status === 'running'; } );
		box.appendChild( t.h( 'div', 'zest-list-head', T( '%s estimates together', list.length ) + ( busy ? ', ' + T( '%1$s of %2$s read', list.length - list.filter( function ( r ) { return r.status === 'queued' || r.status === 'running'; } ).length, list.length ) : '' ) ) );
		var cards = {};
		list.forEach( function ( r ) {
			var c = cards[ r.job ] = its.card( r );
			c.addEventListener( 'click', function ( e ) { if ( e.target.closest && e.target.closest( '.zest-btn-primary' ) ) { looked[ r.job ] = true; } } );
			box.appendChild( c );
		} );
		if ( ready.length < 2 ) { return box; }
		var foot = t.h( 'div', '' ), row = t.h( 'div', 'zest-action-row' ), out = t.h( 'div', '' );
		its.whose( foot, whose[ id ] || '', function ( v ) { whose[ id ] = v; } );
		var all = t.btn( T( 'Make all %s', ready.length ), 'zest-btn-primary', function () {
			var not = ready.filter( function ( r ) { return ! looked[ r.job ]; } ).length, alone = free( list[ 0 ] ).length;
			out.innerHTML = '';
			t.confirmBox( out, T( 'Make these %s estimates now?', ready.length ) + ( not ? ' ' + ( not === 1 ? T( 'One you have not looked at.' ) : T( '%s you have not looked at.', not ) ) : '' )
				+ ( alone ? ' ' + ( alone === 1 ? T( 'One photo is on none of them. Without an estimate it stays in your Media.' ) : T( '%s photos are on none of them. Without an estimate they stay in your Media.', alone ) ) : '' ) + ' ' + T( 'Nothing is sent to a customer.' ), T( 'Yes, make them' ), run );
		} );
		row.appendChild( all );
		foot.appendChild( row );
		foot.appendChild( out );
		box.appendChild( foot );
		return box;

		/** One after the other. One that cannot be made says why on its card, and the rest go on. */
		function run() {
			var made = 0;
			all.disabled = true;
			box.querySelectorAll( '.zest-reading button' ).forEach( function ( b ) { b.disabled = true; } );
			var said = t.note( out, '' );
			said.setAttribute( 'role', 'status' );
			( function next( i ) {
				var r = ready[ i ];
				if ( ! r ) {
					said.textContent = T( '%1$s of %2$s are made. They are on Open.', made, ready.length );
					t.listsAgain();
					if ( made === ready.length ) { its.done(); return; }
					its.left( list.length - made );
					box.querySelectorAll( '.zest-reading button' ).forEach( function ( b ) { b.disabled = false; } );
					return;
				}
				var fault = cards[ r.job ].querySelector( '[role="alert"]' );
				said.textContent = T( 'Making estimate %1$s of %2$s…', i + 1, ready.length );
				its.result( r, fault ).then( function ( res ) {
					if ( ! res ) { return next( i + 1 ); }
					var est = Object.assign( {}, res.estimate, { rejected: res.rejected || [] } );
					if ( r.pool ) { est.image_urls = given( r ); }   // what the screen says
					if ( ! est.reference && r.number && ! r[ 'for' ] ) { est.reference = r.number; }
					return its.make( { est: est, job: r.job, target: r[ 'for' ] || null, over: false, whose: whose[ id ] || '' } ).then( function ( a ) {
						if ( a.ok ) { made++; cards[ r.job ].innerHTML = ''; cards[ r.job ].appendChild( t.h( 'div', 'zest-row-name', a.data.message || T( 'Estimate #%s is made.', a.data.number ) ) ); }
						else { fault.textContent = a.message + ' ' + T( 'Open it to put that right.' ); }
						return next( i + 1 );
					} );
				} );
			}( 0 ) );
		}
	}

	window.ZESTMany = { MOST: MOST, split: split, begin: begin, group: group, know: function ( list ) { waiting = list; redraw(); }, photos: photos, given: given, reading: reading };
}() );
