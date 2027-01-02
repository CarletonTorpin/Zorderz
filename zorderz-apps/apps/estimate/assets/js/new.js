/**
 * New estimate: what a person types, says, or photographs is read, looked at, put right, and made into one estimate.
 *
 *   the box        the customer (found in the billing system's list as you type), the words, photos, and the number of an estimate
 *                  they are for when there is one
 *   the readings   every press of "Read it" is kept on the site until it is an estimate or is put away: being read, ready, or
 *                  stopped. They stand above the box, also after the app was closed. Several sent together stand in one group
 *                  (many.js)
 *   the review     whose it is, the lines with everything on them that can be changed, what was left out, what it comes to.
 *                  A change counts at once on the screen and is kept with the reading; nothing is saved as an estimate before
 *                  the button is pressed
 *   made           the estimate opens in its own sheet (dashboard.js), where it is approved and sent
 *
 * For whoever works alone, easy.js adds what makes it quick: see there.
 *
 * A slow answer never lands on another estimate: each belongs to the reading, or the review, it was asked for, and is dropped
 * when that is not the one on the screen. One press makes one estimate: the server gives a reading to one press only, so a press
 * whose answer was lost is asked again without making a second one.
 *
 * Every decision is the server's. Text from the server is written as text, never as markup. T( 'a sentence' ) says it in the
 * site's language where the site has one (window.zestWords, from ZEST_Script_Words).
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

	var LONG = 1500;     // characters: more is read in the background
	var KEEP_MS = 900;   // after the last key, a change goes to the site
	var LOOK_MS = 350;   // after the last key, the customer is looked for

	var K = null;        // the helpers of the estimate screens (ZESTDash.kit)
	var E = {};          // the elements of the panel
	var shots = null;    // the photos chosen
	var pick = null;     // the customer picked for what is typed: { id, name, place, withheld, mail, tel, c }
	var whom = null;     // somebody Zorderz knows from a visit or an earlier estimate: { person, billed: the visit whose work is done }
	var named = null;    // the estimate whose number stands in the box, as the server says it: { number, state, ... }
	var flight = null;   // what is being read for this screen
	var cur = null;      // what is reviewed
	var cards = [];      // the readings that wait
	var people = null;   // whom an administrator can make an estimate for

	function cfg() { return window.zestWidget || {}; }
	function on( v ) { return v === true || v === 1 || v === '1'; }
	function may( right ) { var p = cfg().permissions || {}; return p[ right ] === undefined || on( p[ right ] ); }
	function sees() { return may( 'view_pricing' ); }
	function good( res ) { return !! ( res && res.success ); }
	function el( id ) { return document.getElementById( id ); }
	function easy() { var Z = window.ZESTEasy; return Z && Z.on() ? Z : null; }   // one person, who sees and sets the prices
	function wipe( host ) { host.innerHTML = ''; return host; }

	/* ------------------------------------------------------------ the box */

	function say( words, bad ) {
		E.status.hidden = ! words;
		E.said.textContent = words || '';
		E.status.classList.toggle( 'is-error', !! bad );
		if ( ! words || ! flight || ! flight.job ) { E.more.hidden = true; }
	}

	function draftKey() { return 'zest_draft_' + ( cfg().me || 0 ); }

	/** The words stay when the page is loaded again, and whom they are for; on this device, until the tab is closed. */
	function draft() {
		try {
			if ( E.input.value ) { sessionStorage.setItem( draftKey(), E.input.value ); } else { sessionStorage.removeItem( draftKey() ); }
			if ( E.input.value && whom ) { sessionStorage.setItem( draftKey() + '_for', JSON.stringify( whom ) ); } else { sessionStorage.removeItem( draftKey() + '_for' ); }
		} catch ( e ) { /* they stand in the box */ }
	}
	/** A phone that answered a call in between loads the page again: the words come back with their customer. */
	function draftBack() {
		try {
			if ( ! E.input.value ) { E.input.value = sessionStorage.getItem( draftKey() ) || ''; }
			var w = E.input.value && ! whom ? JSON.parse( sessionStorage.getItem( draftKey() + '_for' ) || 'null' ) : null;
			if ( w && w.person && typeof w.person === 'object' ) { whom = { person: w.person, billed: parseInt( w.billed, 10 ) || 0 }; drawPick(); }
		} catch ( e ) { /* an empty box */ }
	}
	function low( s ) { return String( s || '' ).trim().toLowerCase().replace( /\s+/g, ' ' ); }
	/** Can these two be one customer? "Riley" and "Riley Reed" can, "Mike" and "Riley Reed" cannot. */
	function one_( a, b ) { a = ' ' + low( a ) + ' '; b = ' ' + low( b ) + ' '; return ! a.trim() || ! b.trim() || a.indexOf( b ) !== -1 || b.indexOf( a ) !== -1; }

	function emptyBox() {
		E.input.value = '';
		E.number.value = '';
		named = null;
		pick = null;
		whom = null;
		shots.clear();
		draft();
		drawPick();
		drawNamed();
	}

	/** The box is on the screen; a review, if one was, waits with the others. */
	function compose() {
		E.box.hidden = false;
		E.view.hidden = true;
		wipe( E.view );
	}

	function drawPick() {
		wipe( E.pick );
		var search = E.panel.querySelector( '.zest-client-search' );
		if ( search ) { search.hidden = !! ( pick || whom ); }
		E.like = E.like || E.input.placeholder || ' ';
		if ( cfg().likeFor ) { E.input.placeholder = whom ? cfg().likeFor : E.like.trim(); }   // no example of a name where somebody is named
		if ( whom ) {
			var w = whom.person, line = K.h( 'div', 'zest-picked' ), who = [ w.name || w.phone, w.street ].filter( Boolean ).join( ', ' );
			line.appendChild( K.h( 'span', '', whom.billed ? T( 'The invoice for %s. What did you do, and what does it cost?', who ) : T( 'For %s. What will you do, and what does it cost?', who ) ) );
			line.appendChild( K.btn( T( 'Somebody else' ), 'zest-btn-secondary', function () { whom = null; draft(); drawPick(); E.input.focus(); } ) );
			E.pick.appendChild( line );
			return;
		}
		if ( ! pick ) { return; }
		var row = K.h( 'div', 'zest-picked' );
		row.appendChild( K.h( 'span', '', T( 'For %s', [ pick.name, pick.place ].filter( Boolean ).join( ', ' ) ) ) );
		row.appendChild( K.btn( T( 'Change' ), 'zest-btn-secondary', function () { pick = null; drawPick(); var q = E.panel.querySelector( '.zest-client-search input' ); if ( q ) { q.focus(); } } ) );
		E.pick.appendChild( row );
	}

	/** A match card as this screen keeps it. */
	function picked( c, name ) {
		return { id: String( c.id || '' ), name: name || c.organization || '', place: [ c.city, c.state ].filter( Boolean ).join( ', ' ), withheld: !! c.withheld, mail: !! ( c.email || c.has_email ), tel: !! ( c.phone || c.has_phone ), c: c };
	}

	/* ---- the estimate it is for */

	function drawNamed() {
		wipe( E.named );
		E.read.textContent = named && named.how === 'change' ? T( 'Read the change' ) : E.read.getAttribute( 'data-words' );
		if ( ! named || ! named.state ) { return; }
		var n = named;
		if ( n.state !== 'mine' ) {
			K.note( E.named, n.message, 'is-error' );
			if ( n.state === 'not_yours' ) { K.askAccess( E.named, 0, n.number, function () { look( n.number ); } ); return; }
			K.note( E.named, T( 'One that only your billing system has is changed under Documents. Read here, this becomes a new estimate with that number as its reference.' ) );
			return;
		}
		K.note( E.named, T( 'Estimate #%s', n.number ) + ': ' + [ n.customer, typeof n.total === 'number' && n.priced ? K.money( n.total ) : ( n.priced ? '' : T( 'no price yet' ) ), n.word, n.when ].filter( Boolean ).join( ' \u00b7 ' ) );
		if ( n.closed || n.blind ) { K.note( E.named, n.closed || T( 'Prices are hidden from you. Change its lines on the estimate itself.' ), 'is-error' ); return; }
		if ( ! n.priced ) { K.note( E.named, T( 'What you give here becomes its lines.' ) ); return; }
		var set = K.h( 'div', 'zest-ways' );
		set.setAttribute( 'role', 'radiogroup' );
		set.setAttribute( 'aria-label', T( 'What to do with estimate #%s', n.number ) );
		[ [ 'change', T( 'Change it as I say here' ) ], [ 'lines', T( 'Put new lines in place of the ones it has' ) ] ].forEach( function ( w ) {
			var l = K.h( 'label', 'zest-tick' ), i = K.h( 'input', '' );
			i.type = 'radio'; i.name = 'zest-way'; i.value = w[ 0 ]; i.checked = n.how === w[ 0 ];
			i.addEventListener( 'change', function () { n.how = w[ 0 ]; E.read.textContent = n.how === 'change' ? T( 'Read the change' ) : E.read.getAttribute( 'data-words' ); } );
			l.appendChild( i );
			l.appendChild( K.h( 'span', '', w[ 1 ] ) );
			set.appendChild( l );
		} );
		E.named.appendChild( set );
	}

	/** Whose estimate has this number? The answer counts only while the number stands in the box. */
	function look( number ) {
		var mine = named = { number: number };
		return K.post( 'zest_for_number', { number: number } ).then( function ( res ) {
			if ( named !== mine ) { return null; }
			if ( ! good( res ) ) { named = null; drawNamed(); K.note( E.named, K.errText( res ), 'is-error' ); return null; }
			named = Object.assign( { typed: number, how: res.data.priced ? 'change' : 'lines' }, res.data );
			if ( ! named.number ) { named.number = number; }
			drawNamed();
			return named;
		} );
	}

	/** An estimate's number in the words themselves: "estimate 1031", or a text that begins with #1031. */
	function mentioned( text ) {
		var m = /(?:^|\s)est(?:imate|\.)?\s*(?:number\s*|no\.?\s*)?#?\s*([A-Z]{2,5}-\d{2,}|\d{3,})\b/i.exec( text ) || /^\s*#\s*([A-Z]{2,5}-\d{2,}|\d{3,})\b/i.exec( text );
		return m ? m[ 1 ] : '';
	}

	/* ------------------------------------------------------------ reading */

	/** A question under the box, with a button for each answer. */
	function ask( question, answers ) {
		wipe( E.asks );
		var f = K.h( 'div', 'zest-confirm' ), row = K.h( 'div', 'zest-action-row' );
		f.appendChild( K.h( 'div', 'zest-confirm-q', question ) );
		answers.forEach( function ( a, i ) { row.appendChild( K.btn( a[ 0 ], i ? 'zest-btn-secondary' : 'zest-btn-primary', function () { wipe( E.asks ); a[ 1 ](); } ) ); } );
		f.appendChild( row );
		E.asks.appendChild( f );
		if ( f.scrollIntoView ) { f.scrollIntoView( { block: 'nearest' } ); }
	}

	/** settled: questions that were answered already: { number, several }. */
	function read( settled ) {
		if ( flight ) { return; }
		var text = E.input.value.trim(), number = E.number.value.trim().replace( /^#/, '' ), done = settled || {};
		wipe( E.asks );
		if ( ! text && ! shots.count() ) { say( on( cfg().reader ) ? T( 'Type or say what the estimate is for, or choose a photo of a note.' ) : T( 'Type what the estimate is for.' ), true ); E.input.focus(); return; }
		if ( number && ( ! named || ! named.state || named.typed !== number ) ) {
			say( T( 'Looking for estimate #%s…', number ) );
			look( number ).then( function ( n ) { say( '' ); if ( n && n.state !== 'mine' ) { return; } if ( n && ! n.closed && ! n.blind && ! n.priced ) { read( done ); } } );
			return;   // one that has prices, or is not theirs: they look first, and press again
		}
		if ( number && ( named.state === 'not_yours' || named.closed || named.blind ) ) { say( T( 'Take the number out to make a new estimate.' ), true ); return; }
		var parts = ! number && ! done.several && window.ZESTMany ? window.ZESTMany.split( text ) : [];
		if ( parts.length > 1 ) {
			ask( T( 'This looks like %s estimates. Read them one by one?', parts.length ) + ( shots.count() ? ' ' + T( 'Your photos go with them: afterwards you tap which one belongs to which.' ) : '' ), [
				[ T( 'Yes, %s estimates', parts.length ), function () { several( parts ); } ],
				[ T( 'No, it is one' ), function () { read( { several: true, number: done.number } ); } ] ] );
			return;
		}
		var said = ! number && ! done.number ? mentioned( text ) : '';
		if ( said ) {
			say( T( 'Looking for estimate #%s…', said ) );
			var typed = E.input.value;
			K.post( 'zest_for_number', { number: said } ).then( function ( res ) {
				if ( flight || E.input.value !== typed ) { say( '' ); return; }
				say( '' );
				if ( ! good( res ) || res.data.state !== 'mine' || res.data.closed || res.data.blind ) { read( { several: done.several, number: true } ); return; }
				ask( T( 'Is this for estimate #%1$s (%2$s)?', res.data.number, res.data.customer ), [
					[ T( 'Yes' ), function () { E.number.value = res.data.number; named = Object.assign( { typed: res.data.number, how: res.data.priced ? 'change' : 'lines' }, res.data ); drawNamed(); if ( ! named.priced ) { read( { several: true, number: true } ); } } ],
					[ T( 'No, a new one' ), function () { read( { several: done.several, number: true } ); } ] ] );
			} );
			return;
		}
		begin( text, number ? named : null );
	}

	/** Several in one text: their photos first, which wait for all of them together, then each part by itself (many.js). */
	function several( parts ) {
		var words = E.input.value, pics = shots.count();
		E.read.disabled = true;
		shots.send( function ( w ) { say( w ); } ).then( function ( sent ) {
			if ( ! sent.ok ) { E.read.disabled = false; say( sent.message, true ); return; }
			say( '' );
			window.ZESTMany.begin( parts, E.asks, K, sent.urls ).then( function ( rest ) {
				E.read.disabled = false;
				if ( E.input.value === words && shots.count() === pics ) {   // typed or chosen meanwhile: it stays
					if ( rest ) { E.input.value = rest; draft(); } else { emptyBox(); }   // what was taken in is not read a second time
				}
				loadCards();
			} );
		} );
	}

	function begin( text, its ) {
		var target = its && its.state === 'mine' ? its : null, f = flight = { key: window.ZESTReading.key(), words: E.input.value, target: target, ref: its && its.state === 'none' ? its.number : '', pick: pick, whom: whom, job: 0, since: Date.now() };
		var change = target && target.how === 'change', off = function () { return flight !== f; };
		E.read.disabled = true;
		say( T( 'Sending…' ) );
		shots.send( function ( w ) { if ( ! off() ) { say( w ); } } ).then( function ( sent ) {
			if ( off() ) { return; }
			if ( ! sent.ok ) { land( f, sent.message ); return; }
			var data = { key: f.key }, action = change || sent.urls.length || text.length > LONG ? 'zest_enqueue_parse' : 'zest_parse';
			if ( sent.urls.length ) { data.images = sent.urls; }
			if ( change ) { data.mode = 'modify'; data.estimate_id = target.id; data.instruction = text; } else { data.text = text; if ( target ) { data.for_id = target.id; } }
			var tick = setInterval( function () { if ( off() ) { clearInterval( tick ); } else { say( ticking( f ) ); } }, 1000 );
			say( ticking( f ) );
			window.ZESTReading.ask( K, action, data ).then( function ( res ) {
				clearInterval( tick );
				if ( off() ) { return; }
				if ( ! good( res ) ) {
					if ( res && res.data && res.data.job ) { K.post( 'zest_reading_away', { job: res.data.job } ); }   // said here, and the words are still in the box
					land( f, res && res.lost ? T( 'There is no connection. Your words are still here: try again when there is one.' ) : K.errText( res, T( 'It could not be read. Try again.' ) ) );
					return;
				}
				f.job = Number( res.data.job ) || 0;
				if ( res.data.estimate ) { arrive( f, res.data ); return; }
				E.more.hidden = false;
				window.ZESTReading.follow( K, f.job, function ( w ) { if ( ! off() ) { say( w ); E.more.hidden = false; } }, off ).then( function ( r ) {
					if ( off() ) { return; }
					if ( r.ok ) { arrive( f, r.result ); return; }
					if ( r.reading && r.reading.status === 'error' ) { K.post( 'zest_reading_away', { job: f.job } ); }
					land( f, r.message );
				} );
			} );
		} );
	}

	function ticking( f ) {
		var s = Math.max( 0, Math.round( ( Date.now() - f.since ) / 1000 ) );
		return T( 'Reading what you gave…' ) + ' ' + Math.floor( s / 60 ) + ':' + ( '0' + s % 60 ).slice( -2 );
	}

	/** It came to nothing: why, under the box, with everything still in it. */
	function land( f, why ) {
		if ( flight !== f ) { return; }
		flight = null;
		E.read.disabled = false;
		say( why, true );
	}

	/** It is read. On the screen, unless another one is being looked at: then it waits with the others. */
	function arrive( f, res ) {
		flight = null;
		E.read.disabled = false;
		say( '' );
		if ( cur ) { loadCards(); return; }
		if ( res.preview ) { changed( f.job, res, f.target, f.words ); return; }
		review( { job: f.job, res: res, words: f.words, target: f.target, ref: f.ref, pick: f.pick, whom: f.whom } );
	}

	/** The box is free for the next one; what is being read goes on, and waits above. */
	function meanwhile() {
		if ( ! flight || ! flight.job ) { return; }
		flight = null;
		E.read.disabled = false;
		say( '' );
		emptyBox();
		E.input.focus();
		loadCards();
	}

	/** A change to an estimate that is there, read from words: its own screen shows it. */
	function changed( job, res, target, words ) {
		window.ZESTDash.openEstimate( res.id || ( target && target.id ), res.number || ( target && target.number ) || '', { ready: function ( est, out, done ) {
			window.ZESTChange.show( out, { job: job, res: res }, est, K, function ( said ) {
				if ( words !== undefined && E.input.value === words ) { emptyBox(); }
				done( said );
				loadCards();
			} );
		}, closed: loadCards } );
	}

	/* ------------------------------------------------------------ the review */

	/** r: { job, res: the reader's answer, words: what stood in the box, target, ref, pick, card: its card, for one of several with photos } */
	function review( r ) {
		var est = Object.assign( {}, r.res.estimate ), c = cur = { job: r.job || 0, est: est, warnings: r.res.warnings || [], left: ( r.res.rejected || [] ).slice(), tax: r.res.tax || null, taxTyped: r.res.tax_typed || null, deposit: r.res.deposit_typed || '', house: r.res.house || [], words: r.words, target: r.target || null, over: false,
			pick: null, whose: '', editing: false, form: null, rev: 0, stale: false, lineSays: [], asked: '', busy: false, key: window.ZESTReading.key(), pending: null, s: {} };
		est.line_items = ( est.line_items || [] ).slice();
		est.customer = Object.assign( {}, est.customer && typeof est.customer === 'object' && ! Array.isArray( est.customer ) ? est.customer : {} );
		if ( ! est.customer.name && est.customer_name ) { est.customer.name = est.customer_name; }
		if ( ! est.customer.email && est.customer_email ) { est.customer.email = est.customer_email; }
		if ( ! est.customer.street && est.customer.address ) { est.customer.street = est.customer.address; }
		if ( ! est.reference && r.ref ) { est.reference = r.ref; }
		c.billed = parseInt( est.billed, 10 ) || 0;   // kept with the reading
		delete est.billed;
		if ( r.whom && one_( est.customer.name, r.whom.person.name ) ) {   // what the words say of the customer goes first; what is known fills the rest, and never the town of another street
			var there = est.customer.street && r.whom.person.street && est.customer.street.toLowerCase() !== r.whom.person.street.toLowerCase();
			[ 'name', 'email', 'phone', 'street', 'city', 'state', 'zip' ].forEach( function ( k ) { if ( ! est.customer[ k ] && r.whom.person[ k ] && ! ( there && [ 'city', 'state', 'zip' ].indexOf( k ) !== -1 ) ) { est.customer[ k ] = r.whom.person[ k ]; } } );
			c.billed = r.whom.billed || 0;
			keep( c, true );   // the site knows whom it is for, whatever becomes of this page
		}
		if ( easy() && c.job && r.words !== undefined ) { try { sessionStorage.removeItem( draftKey() ); sessionStorage.removeItem( draftKey() + '_for' ); } catch ( e ) { /* the box says it */ } }   // it waits on the site now, and not in the box as well
		c.marks = est.line_items.map( function () { return {}; } );
		if ( easy() ) { easy().mark( c ); }
		if ( c.target && c.target.priced ) { c.over = true; }
		if ( r.card && r.card.pool ) { est.image_urls = window.ZESTMany.given( r.card ); }
		E.box.hidden = true;
		wipe( E.view ).hidden = false;
		[ 'head', 'same', 'found', 'who', 'lines', 'sum', 'left', 'words', 'photos', 'acts', 'go' ].forEach( function ( k ) { c.s[ k ] = E.view.appendChild( K.h( 'div', 'zest-new-' + k ) ); } );
		if ( r.pick ) { take( c, r.pick ); }
		else if ( est.billing_cust_id ) { c.pick = est.picked && est.picked.id ? est.picked : { id: String( est.billing_cust_id ), name: est.customer.name || '', place: '' }; }
		drawHead( c ); drawSame( c ); drawWho( c ); drawLines( c ); drawSum( c ); drawLeft( c ); drawWords( c ); drawActs( c );
		if ( r.card && r.card.pool ) { c.s.photos.appendChild( window.ZESTMany.photos( r.card, K, function ( list ) { est.image_urls = list; } ) ); }
		drawCards();
		if ( ! c.pick && ! c.target ) { find( c, true ); }
		same( c );
		if ( E.view.scrollIntoView ) { E.view.scrollIntoView( { block: 'start' } ); }
		if ( easy() && easy().missing( c ) ) { easy().to( c, easy().missing( c ) ); }   // the one thing that is still to be said
	}

	/** The estimate as it goes to the server. */
	function out( c ) { return Object.assign( {}, c.est, { customer_name: c.est.customer.name || '', customer_email: c.est.customer.email || '', rejected: c.left } ); }

	/** Changes that need no working out (the customer, the notes) are kept with the reading a moment after the last key. */
	function keep( c, now ) {
		clearTimeout( c.later );
		if ( ! c.job ) { return Promise.resolve( true ); }
		var go = function () {
			c.dirty = false;
			return K.post( 'zest_reading_keep', { job: c.job, estimate: Object.assign( out( c ), c.billed ? { billed: c.billed } : {} ) }, [ 'estimate' ], 20000 ).then( function ( res ) { if ( ! good( res ) ) { c.dirty = true; } return good( res ); } );
		};
		c.dirty = true;
		if ( now ) { return go(); }
		c.later = setTimeout( go, KEEP_MS );
		return null;
	}

	function drawHead( c ) {
		var h = wipe( c.s.head );
		h.appendChild( K.h( 'div', 'zest-row-name', T( 'Look it over' ) ) );
		h.appendChild( K.btn( T( 'Put it aside' ), 'zest-btn-secondary', aside ) );
	}

	/** Away from the screen and among the waiting ones: nothing of it is lost. */
	function aside() {
		var c = cur;
		if ( ! c || c.busy ) { return Promise.resolve( false ); }
		var leave = function () {
			if ( cur === c ) { cur = null; compose(); if ( easy() && c.words !== undefined && E.input.value === c.words ) { emptyBox(); } }   // it stands above the box now
			loadCards();
			return true;
		};
		if ( ! c.job ) {   // the site could not keep it: only this screen has it
			return new Promise( function ( done ) {
				var h = wipe( c.s.head );
				K.confirmBox( h, T( 'This one could not be kept on the site. Leave it anyway?' ), T( 'Yes, leave it' ), function () { done( leave() ); }, function () { drawHead( c ); done( false ); } );
			} );
		}
		if ( ! c.dirty ) { return Promise.resolve( leave() ); }
		return keep( c, true ).then( function ( kept ) {
			if ( cur !== c ) { return false; }
			if ( kept ) { return leave(); }
			sayMake( c, T( 'Your last changes could not be kept on the site just now. Try again in a moment.' ), true );
			return false;
		} );
	}

	/* ---- whose it is */

	/** The customer who was picked: name, email address, and phone are theirs; of the address only what is missing. */
	function take( c, p ) {
		var w = c.est.customer, from = p.c || {};
		c.pick = { id: p.id, name: p.name, place: p.place, withheld: p.withheld, mail: p.mail, tel: p.tel };
		c.est.billing_cust_id = p.id;
		c.est.picked = c.pick;
		if ( p.name ) { w.name = p.name; }
		if ( from.email ) { w.email = from.email; } else if ( p.withheld && p.mail ) { w.email = ''; }
		if ( from.phone ) { w.phone = from.phone; } else if ( p.withheld && p.tel ) { w.phone = ''; }
		[ 'street', 'city', 'state', 'zip' ].forEach( function ( k ) { if ( from[ k ] && ! w[ k ] ) { w[ k ] = from[ k ]; } } );
		wipe( c.s.found );
		keep( c );
	}

	function use( c, found, name ) {
		take( c, picked( found, name ) );
		drawWho( c );
		same( c );
	}

	function drawWho( c ) {
		var host = wipe( c.s.who ), U = ( window.ZDZ && window.ZDZ.ui ) || {}, set = K.h( 'fieldset', 'zest-whom' ), w = c.est.customer;
		set.appendChild( K.h( 'legend', 'zest-row-name', T( 'Customer' ) ) );
		if ( c.pick && ! c.target ) {
			var row = K.h( 'div', 'zest-picked' );
			row.appendChild( K.h( 'span', '', T( 'Your customer already: %s', [ c.pick.name, c.pick.place ].filter( Boolean ).join( ', ' ) ) ) );
			row.appendChild( K.btn( T( 'Not them' ), 'zest-btn-secondary', function () { c.pick = null; delete c.est.billing_cust_id; delete c.est.picked; c.asked = ''; drawWho( c ); drawSame( c ); keep( c ); } ) );
			set.appendChild( row );
		}
		// Whoever works alone needs a name, and an email or a phone number to send it to: the address is a press away, and the job asks for it.
		var more = on( cfg().solo ) && ! c.pick && ! c.target ? K.h( 'details', 'zest-who-more' ) : null, rest = K.h( 'div', 'zest-who' );
		var known = !! ( c.pick || c.target ), whole = !! ( more && w.name );   // whole: one person sees on one line whom it is for, and the work and its price stand right under it. Where it goes is asked when it goes.
		var boxes = K.h( 'div', 'zest-who' + ( more ? ' is-short' : '' ) ), fold = known || whole ? K.h( 'details', whole ? 'zest-who-one' : '' ) : null, head = fold ? fold.appendChild( K.h( 'summary', '' ) ) : null, sum = head ? head.appendChild( K.h( 'span', '' ) ) : null;
		if ( whole ) { head.appendChild( K.h( 'span', 'zest-who-change', T( 'Change' ) ) ); }
		function facts() {   // what is known of them, on one line
			var held = c.pick && c.pick.withheld;
			return [ c.pick ? '' : ( ( c.target && c.target.customer ) || w.name ), w.email || ( held && c.pick.mail ? T( 'email on file' ) : '' ), w.phone || ( held && c.pick.tel ? T( 'phone on file' ) : '' ), w.street, [ w.city, [ w.state, w.zip ].filter( Boolean ).join( ' ' ) ].filter( Boolean ).join( ', ' ) ].filter( Boolean ).join( ' \u00b7 ' ) || T( 'Email, phone, and address' );
		}
		[ [ 'name', T( 'Name' ), 'text' ], [ 'email', T( 'Email' ), 'email' ], [ 'phone', T( 'Phone' ), 'tel' ], [ 'street', T( 'Address' ), 'text' ], [ 'city', T( 'City' ), 'text' ], [ 'state', T( 'State' ), 'text' ], [ 'zip', T( 'ZIP' ), 'text' ] ].forEach( function ( b ) {
			var own = b[ 0 ] === 'zip' ? U.postcodeLabel : ( b[ 0 ] === 'state' ? U.regionLabel : null ), l = K.h( 'label', 'zest-who-' + b[ 0 ] ), i = K.h( 'input', 'zest-input' );
			var kept = c.pick && c.pick.withheld && ( ( b[ 0 ] === 'email' && c.pick.mail ) || ( b[ 0 ] === 'phone' && c.pick.tel ) );
			l.appendChild( K.h( 'span', 'zest-label', own ? own() : b[ 1 ] ) );
			i.type = b[ 2 ];
			i.autocomplete = 'off';
			i.maxLength = 200;
			i.setAttribute( 'data-who', b[ 0 ] );
			i.value = w[ b[ 0 ] ] || '';
			if ( kept ) { i.placeholder = T( 'On file' ); }
			if ( b[ 0 ] === 'city' ) { i.addEventListener( 'change', function () { if ( easy() ) { easy().town( c, function () { var at = host.querySelector( '[data-who="state"]' ); if ( at && ! at.value ) { at.value = w.state; } keep( c ); } ); } } ); }
			i.addEventListener( 'input', function () {
				w[ b[ 0 ] ] = i.value.trim();
				if ( sum ) { sum.textContent = facts(); }
				keep( c );
				c.box = b[ 0 ];
				if ( ! c.pick && ! c.target && [ 'name', 'email', 'phone' ].indexOf( b[ 0 ] ) !== -1 ) { find( c, false ); }
			} );
			l.appendChild( i );
			( more && [ 'name', 'email', 'phone' ].indexOf( b[ 0 ] ) === -1 ? rest : boxes ).appendChild( l );
		} );
		if ( more ) {
			more.appendChild( K.h( 'summary', '', T( 'Address' ) ) );
			more.open = c.moreOpen === undefined ? !! ( w.street || w.city || w.zip ) : c.moreOpen;
			more.addEventListener( 'toggle', function () { c.moreOpen = more.open; } );
			more.appendChild( rest );
		}
		if ( fold ) {
			sum.textContent = facts();
			fold.open = whole ? !! c.whoOpen : c.whoOpen === undefined ? ! ( w.email || ( c.pick && c.pick.withheld && c.pick.mail ) || ( c.target && c.target.priced !== undefined ) ) : c.whoOpen;   // nothing to write to them by: the boxes stand open
			fold.addEventListener( 'toggle', function () { c.whoOpen = fold.open; } );
			fold.appendChild( boxes );
			if ( more ) { fold.appendChild( more ); }
			set.appendChild( fold );
		} else { set.appendChild( boxes ); if ( more ) { set.appendChild( more ); } }
		if ( c.pick && c.pick.withheld && ( c.pick.mail || c.pick.tel ) ) { set.appendChild( K.h( 'div', 'zest-note', T( 'What is on file is kept for their salesperson. The estimate still goes to them.' ) ) ); }
		host.appendChild( set );
	}

	/** Is this customer in the billing system already? Asked by itself after a reading (live), and as somebody types (its copy here). */
	function find( c, live ) {
		clearTimeout( c.looking );
		if ( easy() ) { before( c, live ); return; }
		if ( ! on( cfg().billing ) ) { here( c, live ); return; }
		var w = c.est.customer, words = String( w.name || '' ).trim().split( /\s+/ ).filter( Boolean );
		var q = { fname: words.length > 1 ? words[ 0 ] : '', lname: words.length > 1 ? words.slice( 1 ).join( ' ' ) : ( words[ 0 ] || '' ), email: K.cleanEmail( w.email ), phone: String( w.phone || '' ).trim() };
		var worth = q.lname.replace( /[^a-z\u00c0-\u024f]/gi, '' ).length >= 3 || q.email || q.phone.replace( /\D/g, '' ).length >= 7;
		if ( ! worth ) { wipe( c.s.found ); return; }
		q[ live ? 'auto' : 'quick' ] = 1;
		var mine = c.search = ( c.search || 0 ) + 1;
		c.looking = setTimeout( function () {
			K.post( 'zest_search_clients', q ).then( function ( res ) {
				if ( cur !== c || mine !== c.search || c.pick || c.target ) { return; }   // another one is on the screen, or the words changed since
				var found = ( good( res ) && res.data.results ) || [], key = K.match.key( q.fname, q.lname ), sure = found.filter( function ( x ) { return x.auto_fill && K.match.near( K.match.key( x.fname, x.lname ), key ); } );
				if ( live && sure.length === 1 ) { use( c, sure[ 0 ], [ sure[ 0 ].fname, sure[ 0 ].lname ].filter( Boolean ).join( ' ' ) ); return; }   // their own address or number, and their name
				var host = wipe( c.s.found );
				if ( ! found.length ) { return; }
				var likely = found.some( function ( x ) { return x.auto_fill || K.match.near( K.match.key( x.fname, x.lname ), key ); } );
				var list = K.h( 'div', 'zest-w-list' ), draw = function () {
					wipe( host ).appendChild( K.h( 'div', 'zest-label', T( 'Is this one of your customers?' ) ) );
					host.appendChild( list );
					K.match.draw( list, found, q, { open: false }, function ( x, name ) { if ( cur === c ) { use( c, x, name ); } } );
					host.appendChild( K.btn( T( 'No, somebody new' ), 'zest-btn-secondary', function () { c.search++; wipe( host ); } ) );
				};
				if ( likely ) { draw(); return; }
				host.appendChild( K.btn( found.length === 1 ? T( 'One customer has a name like this. See who' ) : T( '%s customers have a name like this. See who', found.length ), 'zest-btn-secondary', draw ) );   // nobody under this very name: they look only if they want to
			} );
		}, live ? 0 : LOOK_MS );
	}

	/** The place right under one of the customer's boxes: what stands there moves nothing that is being typed in. */
	function under( c, box ) {
		var at = c.s.who.querySelector( '[data-who="' + box + '"]' ), l = at && at.parentNode, n = c.s.who.querySelector( '.zest-who-found' ) || K.h( 'div', 'zest-who-found' ), one = c.s.who.querySelector( '.zest-who-one' );
		if ( one && ! one.open ) { l = one; }   // under the line that stands for the boxes
		if ( l && l.nextSibling !== n ) { l.parentNode.insertBefore( n, l.nextSibling ); }
		return n;
	}

	/** For one person: the customers they wrote to before, by what stands in the box they are typing in, or by what was just read. */
	function before( c, live ) {
		var mine = c.search = ( c.search || 0 ) + 1, w = c.est.customer, box = live ? '' : c.box;
		c.looking = setTimeout( function () {
			easy().people( c, { typed: box ? w[ box ] || '' : undefined, box: box, host: function () { return under( c, box || 'name' ); }, off: function () { return cur !== c || mine !== c.search || !! c.target; }, fill: function () { c.search++; drawWho( c ); keep( c ); } } );
		}, live ? 0 : LOOK_MS );
	}

	/** Without a billing system: did this customer have an estimate here before? What is missing in the boxes is offered from it. */
	function here( c, live ) {
		var w = c.est.customer, q = { name: String( w.name || '' ).trim(), email: K.cleanEmail( w.email ) }, mine = c.search = ( c.search || 0 ) + 1;
		if ( q.name.length < 3 && ! q.email ) { wipe( c.s.found ); return; }
		c.looking = setTimeout( function () {
			K.post( 'zest_known_here', q ).then( function ( res ) {
				if ( cur !== c || mine !== c.search || c.target ) { return; }
				var host = wipe( c.s.found ), f = good( res ) && res.data.found, from = ( f && f.customer ) || {};
				var missing = [ 'email', 'phone', 'street', 'city', 'state', 'zip' ].filter( function ( k ) { return from[ k ] && ! w[ k ]; } );
				if ( ! missing.length ) { return; }
				var row = K.h( 'div', 'zest-picked' );
				row.appendChild( K.h( 'span', '', T( '%1$s, from estimate #%2$s: %3$s', from.name, f.number, missing.map( function ( k ) { return from[ k ]; } ).join( ', ' ) ) ) );
				row.appendChild( K.btn( T( 'Use this' ), 'zest-btn-secondary', function () {
					missing.forEach( function ( k ) { if ( ! w[ k ] ) { w[ k ] = from[ k ]; } } );
					if ( ! w.name ) { w.name = from.name; }
					wipe( host );
					drawWho( c );
					keep( c );
				} ) );
				host.appendChild( row );
			} );
		}, live ? 0 : LOOK_MS );
	}

	/* ---- is it for one they have? */

	/** The same customer's estimates that wait for prices: asked about once for each customer. */
	function same( c ) {
		var w = c.est.customer, mail = K.cleanEmail( w.email ), who = ( c.pick ? c.pick.id : '' ) + '|' + mail;
		if ( c.target || ! sees() || who === '|' || c.asked === who ) { return; }
		c.asked = who;
		K.post( 'zest_waiting', { client: c.pick ? c.pick.id : '', email: mail, street: w.street || '' } ).then( function ( res ) {
			if ( cur !== c || c.target || c.asked !== who || ! good( res ) || ! res.data.estimates.length ) { return; }
			var all = res.data.estimates, f = K.h( 'div', 'zest-confirm' ), row = K.h( 'div', 'zest-action-row' );
			var about = function ( e ) { return [ e.when, e.place ].filter( Boolean ).join( ', ' ); };
			f.appendChild( K.h( 'div', 'zest-confirm-q', all.length === 1 ? T( 'Is this for estimate #%1$s (%2$s)? It has no price yet.', all[ 0 ].number, about( all[ 0 ] ) ) : T( 'Is this for one of this customer\'s estimates without a price?' ) ) );
			all.forEach( function ( e ) {
				row.appendChild( K.btn( all.length === 1 ? T( 'Yes, put it there' ) : '#' + e.number + ' (' + about( e ) + ')', 'zest-btn-secondary', function () {
					c.target = { id: e.id, bill: e.bill || '', number: e.number, customer: w.name || '', priced: false };   // bill: it stands only in the billing system
					wipe( c.s.found );
					drawSame( c ); drawWho( c ); drawSum( c ); drawActs( c );
				} ) );
			} );
			row.appendChild( K.btn( T( 'No, a new one' ), 'zest-btn-secondary', function () { drawSame( c ); } ) );
			f.appendChild( row );
			wipe( c.s.same ).appendChild( f );
		} );
	}

	function drawSame( c ) {
		var host = wipe( c.s.same );
		if ( ! c.target ) { return; }
		var t = c.target, row = K.h( 'div', 'zest-picked' );
		row.appendChild( K.h( 'span', '', t.priced ? T( 'These lines go in place of the ones on estimate #%s.', t.number ) + ( typeof t.total === 'number' ? ' ' + T( 'It comes to %s now.', K.money( t.total ) ) : '' ) : T( 'These lines go on estimate #%s.', t.number ) ) );
		row.appendChild( K.btn( T( 'Make a new one instead' ), 'zest-btn-secondary', function () { c.target = null; c.over = false; drawSame( c ); drawWho( c ); drawSum( c ); drawActs( c ); if ( ! c.pick ) { find( c, true ); } if ( on( cfg().rounds ) || on( cfg().house ) ) { again( c ); } } ) );
		host.appendChild( row );
	}

	/* ---- the lines */

	/** A line's amount, rounded as it is billed. */
	function sum( li ) { return K.lineSum( li.quantity === undefined || li.quantity === null || li.quantity === '' ? 1 : li.quantity, li.unit_price ); }
	function count( li ) { return K.typed( String( li.quantity === undefined || li.quantity === null || li.quantity === '' ? 1 : li.quantity ) ); }
	function size( li ) { return Array.isArray( li.dimensions ) ? li.dimensions.join( ' x ' ) : String( li.dimensions || '' ); }

	function was( host, old, now ) {
		host.appendChild( K.h( 's', 'zest-was', old ) );
		host.appendChild( document.createTextNode( ' ' + now ) );
	}

	/** What the customer never sees of a line: its size where sizes are the team's, a side, what an extra takes; and a note, where notes are not printed. */
	function beside( left, li ) {
		var note = String( li.notes || '' ).trim(), team = [ size( li ), ( li.side && li.side.text ) || '' ].concat( ( li.pb && li.pb.kind === 'package' && li.pb.team ) || [] ).filter( Boolean );
		if ( note ) { left.appendChild( K.h( 'div', cfg().lineNotes === 'paper' ? 'zest-line-meta' : 'zest-team-only', ( cfg().lineNotes === 'paper' ? '' : T( 'CRM only:' ) + ' ' ) + note ) ); }
		team.forEach( function ( t ) { left.appendChild( K.h( 'div', 'zest-team-only', T( 'Team only:' ) + ' ' + t ) ); } );
	}

	/** The lines as the server worked them out: not over the box they are typing in, but once they leave it. */
	function linesAgain( c ) { if ( easy() && easy().typing( c ) ) { c.drawLater = true; } else { drawLines( c ); } }

	function drawLines( c ) {
		c.drawLater = false;
		var focus = c.form && c.form.node.contains( document.activeElement ) ? document.activeElement : null, host = wipe( c.s.lines ), items = c.est.line_items, n = items.length + c.house.length;
		var top = K.h( 'div', 'zest-new-lines-head' );
		top.appendChild( K.h( 'span', 'zest-row-name', n === 1 ? T( '1 line' ) : T( '%s lines', n ) ) );
		if ( may( 'edit_wording' ) || may( 'edit_quantity' ) || may( 'edit_pricing' ) ) {
			top.appendChild( K.btn( c.editing ? T( 'Done' ) : T( 'Change the lines' ), 'zest-btn-secondary', function () { c.editing = ! c.editing; c.form = null; drawLines( c ); } ) );
		}
		host.appendChild( top );
		c.house.forEach( function ( li ) { if ( li.first ) { host.appendChild( ours( c, li ) ); } } );
		items.forEach( function ( li, i ) {
			var m = c.marks[ i ] || {}, row = K.h( 'div', 'zest-line' + ( m.added || m.name !== undefined || m.qty !== undefined || m.price !== undefined ? ' is-changed' : '' ) ), left = K.h( 'div', 'zest-line-words' ), right = K.h( 'div', 'zest-line-price' );
			var nm = K.h( 'div', '' );
			if ( m.name !== undefined && m.name !== ( li.description || '' ) ) { was( nm, m.name, li.description || '' ); } else { nm.textContent = li.description || ''; }
			left.appendChild( nm );
			if ( li.sub_description ) { left.appendChild( K.h( 'div', 'zest-line-meta', li.sub_description ) ); }
			beside( left, li );
			var priced = Number( li.unit_price ) || 0, ask = li.unit_price === null && sees(), n = K.h( 'div', 'zest-line-meta' ), old = m.qty !== undefined ? K.typed( String( m.qty ) ) : '', much = K.h( 'div', '', ask ? '…' : ( priced ? K.money( sum( li ) ) : '\u2013' ) );
			if ( sees() ) { right.appendChild( much ); }
			if ( m.qty !== undefined && old !== count( li ) ) { was( n, old, count( li ) ); } else { n.textContent = priced && sees() ? count( li ) : 'x ' + count( li ); }
			if ( priced && sees() ) {
				n.appendChild( document.createTextNode( ' x ' ) );
				if ( Number( m.price ) && Number( m.price ) !== priced ) { was( n, K.money( Number( m.price ) || 0 ), K.money( priced ) ); } else { n.appendChild( document.createTextNode( K.money( priced ) ) ); }
			}
			if ( ! easy() || m.qty !== undefined || m.price !== undefined || count( li ) !== '1' ) { right.appendChild( n ); }   // one person does not need "1 x $120.00" under $120.00
			row.appendChild( left );
			row.appendChild( right );
			if ( c.editing ) { row.appendChild( tools( c, li, i ) ); }
			host.appendChild( row );
			var asks = easy() && ! c.editing ? easy().row( c, i, { sum: function () { var now = c.est.line_items[ i ]; c.dirty = true; if ( now ) { much.textContent = Number( now.unit_price ) ? K.money( sum( now ) ) : '\u2013'; } drawSum( c ); offerKeep( c ); answered( c ); }, again: function () { again( c ); answered( c ); }, lines: function () { drawLines( c ); drawSum( c ); }, who: function ( name ) { c.est.customer.name = name; drawWho( c ); drawLines( c ); find( c, true ); keep( c ); } } ) : null;
			if ( asks ) { host.appendChild( asks ); }
			if ( c.form && c.form.i === i ) { host.appendChild( c.form.node ); }
		} );
		if ( ! items.length ) { host.appendChild( K.h( 'div', 'zest-empty', T( 'There are no lines on it yet.' ) ) ); }
		c.house.forEach( function ( li ) { if ( ! li.first ) { host.appendChild( ours( c, li ) ); } } );
		if ( c.editing && may( 'edit_quantity' ) && ( may( 'edit_pricing' ) || ! sees() ) ) {
			var foot = K.h( 'div', 'zest-action-row' );
			foot.appendChild( K.btn( T( 'Add a line' ), 'zest-btn-secondary', function () { lineForm( c, -1, 'add' ); } ) );
			host.appendChild( foot );
		}
		if ( c.form && c.form.i === -1 ) { host.appendChild( c.form.node ); }
		if ( focus && focus.focus ) { focus.focus(); }
		offerKeep( c );
	}

	/**
	 * Prices somebody typed for things the price list does not have: not the ones that the list or an Ai put there. Whoever works alone fills the list this way, by writing estimates
	 * (ZDZSetup.keep()); a team's list is kept by whoever keeps it.
	 */
	function typedPrices( c ) {
		if ( ! on( cfg().solo ) || ! window.ZDZSetup || ! window.ZDZSetup.may() || ! sees() ) { return []; }
		return c.est.line_items.filter( function ( li ) { return li.own_price && ! li.said && ! li.item_id && ! li.pb && ! li.is_discount && li.description && Number( li.unit_price ) > 0; } ).map( function ( li ) { return { name: li.description, price: Number( li.unit_price ) }; } );
	}
	/** Prices of the list that were changed on this estimate: [ { id, name, price } ]. For once, unless they say that it costs so from now on. */
	function otherPrices( c ) {
		if ( ! easy() || ! window.ZDZSetup || ! window.ZDZSetup.may() ) { return []; }
		return c.est.line_items.filter( function ( li ) { return li.own_price && li.item_id && ! li.pb && ! li.is_discount && Number( li.unit_price ) > 0; } ).map( function ( li ) { return { id: String( li.item_id ), name: li.description, price: Number( li.unit_price ) }; } );
	}
	function offerKeep( c ) {
		if ( c.keepRow ) { c.keepRow.hidden = ! typedPrices( c ).length; }
		if ( c.usualRow ) {
			var other = otherPrices( c );
			c.usualRow.hidden = ! other.length;
			c.usualRow.querySelector( 'span' ).textContent = window.ZDZSetup.text.usual.replace( '%s', other.map( function ( p ) { return p.name + ' ' + K.money( p.price ); } ).join( ', ' ) );
		}
	}

	/** A line with a price that the business puts on each of its estimates: the server puts it on when this is saved, so there is nothing to change on it here. */
	function ours( c, li ) {
		var row = K.h( 'div', 'zest-line' ), left = K.h( 'div', 'zest-line-words' ), right = K.h( 'div', 'zest-line-price' );
		left.appendChild( K.h( 'div', '', li.description || '' ) );
		if ( li.sub_description ) { left.appendChild( K.h( 'div', 'zest-line-meta', li.sub_description ) ); }
		left.appendChild( K.h( 'div', 'zest-line-meta', T( 'Your business puts this on every estimate.' ) ) );
		if ( c.editing && sees() && may( 'edit_quantity' ) && may( 'edit_pricing' ) ) { left.appendChild( K.h( 'div', 'zest-line-meta', T( 'For another price, add a line of your own with this name.' ) ) ); }
		if ( sees() ) { right.appendChild( K.h( 'div', '', K.money( sum( li ) ) ) ); }
		if ( ! easy() || count( li ) !== '1' ) { right.appendChild( K.h( 'div', 'zest-line-meta', sees() ? count( li ) + ' x ' + K.money( Number( li.unit_price ) || 0 ) : 'x ' + count( li ) ) ); }
		row.appendChild( left );
		row.appendChild( right );
		return row;
	}

	function tools( c, li, i ) {
		var row = K.h( 'div', 'zest-action-row zest-line-tools' ), one = function ( label, kind ) { row.appendChild( K.btn( label, 'zest-btn-secondary', function () { lineForm( c, i, kind ); } ) ); };
		if ( may( 'edit_wording' ) ) { one( T( 'Reword' ), 'words' ); }
		if ( may( 'edit_quantity' ) ) { one( T( 'Quantity' ), 'qty' ); }
		if ( may( 'edit_pricing' ) && sees() ) { one( T( 'Price' ), 'price' ); }
		if ( may( 'edit_wording' ) && ( on( cfg().sizesApart ) || size( li ) ) ) { one( T( 'Size' ), 'size' ); }
		if ( may( 'edit_quantity' ) && ( may( 'edit_pricing' ) || ! sees() ) ) {
			row.appendChild( K.btn( T( 'Remove' ), 'zest-btn-secondary', function () {
				seen( c, li );
				c.est.line_items.splice( i, 1 );
				c.marks.splice( i, 1 );
				c.form = null;
				again( c );
			} ) );
		}
		return row;
	}

	/** A person looked at this line and settled it: what the reader was unsure of about it is said no longer. */
	function seen( c, li ) { if ( li.description ) { c.warnings = c.warnings.filter( function ( w ) { return w.indexOf( '"' + li.description + '"' ) === -1; } ); } }

	/** The form of one change, under its line. "Use it" counts at once: nothing is saved before the estimate is made. */
	function lineForm( c, i, kind ) {
		var li = i < 0 ? {} : c.est.line_items[ i ], f = K.h( 'div', 'zest-confirm' ), told = K.h( 'div', 'zest-note is-error' ), get = {};
		var asks = { words: T( 'The new wording' ), qty: T( 'The new quantity' ), price: T( 'The new price' ), size: T( 'Its size, for the team' ), add: T( 'What is the line?' ) };
		f.appendChild( K.h( 'div', 'zest-confirm-q', asks[ kind ] ) );
		function box( name, label, value, tag, number ) {
			var l = K.h( 'label', '' ), x = K.h( tag || 'input', tag ? 'zest-textarea' : 'zest-input' );
			l.appendChild( K.h( 'span', 'zest-label', label ) );
			if ( tag ) { x.rows = 2; } else { x.type = 'text'; }
			if ( number ) { x.inputMode = 'decimal'; }
			x.value = value;
			l.appendChild( x );
			f.appendChild( l );
			get[ name ] = x;
			if ( ! tag ) { x.addEventListener( 'keydown', function ( e ) { if ( e.key === 'Enter' ) { e.preventDefault(); go(); } } ); }
			return x;
		}
		if ( kind === 'words' || kind === 'add' ) { box( 'name', T( 'Name' ), li.description || '' ); box( 'text', T( 'Description' ), li.sub_description || '', 'textarea' ); }
		if ( kind === 'qty' || kind === 'add' ) { box( 'qty', T( 'Quantity' ), i < 0 ? '1' : count( li ), '', true ); }
		if ( kind === 'price' || ( kind === 'add' && sees() ) ) { box( 'price', kind === 'add' ? T( 'Price, or nothing for the one in your catalog' ) : T( 'Price of one' ), i < 0 ? '' : K.typed( String( Number( li.unit_price ) || 0 ) ), '', true ); }
		if ( kind === 'size' || ( kind === 'add' && on( cfg().sizesApart ) ) ) { box( 'size', T( 'Size' ), size( li ) ); }
		told.setAttribute( 'role', 'alert' );
		f.appendChild( told );
		var row = K.h( 'div', 'zest-action-row' );
		row.appendChild( K.btn( T( 'Cancel' ), 'zest-btn-secondary', function () { c.form = null; drawLines( c ); } ) );
		row.appendChild( K.btn( kind === 'add' ? T( 'Add it' ) : T( 'Use it' ), 'zest-btn-primary', go ) );
		f.appendChild( row );
		c.form = { i: i, node: f };
		drawLines( c );
		var first = f.querySelector( 'input, textarea' );
		if ( first ) { first.focus(); }

		/** A typed figure as it is sent, or null, said under the boxes. */
		function figure( x, price ) {
			var v = K.figure( x.value, price );
			if ( v !== '' ) { return v; }
			told.textContent = [ price ? T( 'The price does not look right.' ) : T( 'The quantity does not look right.' ), K.like( price, x.value ) ].filter( Boolean ).join( ' ' );
			x.focus();
			return null;
		}

		function go() {
			told.textContent = '';
			var now = Object.assign( {}, li ), m = i < 0 ? { added: true } : c.marks[ i ];
			if ( get.name ) {
				if ( ! get.name.value.trim() ) { get.name.focus(); return; }
				if ( i >= 0 ) {
					if ( m.name === undefined ) { m.name = li.description || ''; }
					if ( ! sees() && now.was_words === undefined ) { now.was_words = String( li.description || '' ).trim() + '\n' + String( li.sub_description || '' ).trim(); }   // by which the server knows its price
				}
				now.description = get.name.value.trim();
				delete now.said;   // in their own words now
				now.sub_description = get.text.value.trim();
			}
			if ( get.qty ) {
				var q = figure( get.qty, false );
				if ( q === null ) { return; }
				if ( i >= 0 && m.qty === undefined ) { m.qty = li.quantity === undefined || li.quantity === null || li.quantity === '' ? 1 : li.quantity; }
				now.quantity = Number( q );
			}
			if ( get.price ) {
				var p = i < 0 && ! get.price.value.trim() ? '' : figure( get.price, true );
				if ( p === null ) { return; }
				if ( i >= 0 && m.price === undefined ) { m.price = Number( li.unit_price ) || 0; }
				if ( Number( p ) > 0 ) { delete now.included; }
				if ( p !== '' && ( i < 0 || Number( p ) !== ( Number( li.unit_price ) || 0 ) ) ) { now.own_price = true; }   // see typedPrices()
				now.unit_price = p === '' ? null : Number( p );   // null: the server looks for one
			} else if ( i < 0 ) { now.unit_price = null; }
			if ( get.size ) { now.dimensions = get.size.value.trim(); }
			now.confidence = 100;   // a person said so
			seen( c, li );
			if ( i < 0 ) { c.est.line_items.push( now ); c.marks.push( m ); } else { c.est.line_items[ i ] = now; }
			c.form = null;
			again( c );
		}
	}

	/** The lines changed: on the screen at once, and worked out by the server (a price from the catalog, a job at one price, the taxes). put: one that was left out came on at the end. */
	function again( c, put ) {
		var mine = ++c.rev;
		clearTimeout( c.later );
		if ( put ) { drawLines( c ); } else { linesAgain( c ); }
		drawSum( c );
		c.dirty = true;
		var ask = { estimate: out( c ), job: c.job };
		if ( ( on( cfg().rounds ) || on( cfg().house ) ) && c.target && c.target.id ) { ask[ 'for' ] = c.target.id; }   // a line that stands there keeps its price
		c.pending = K.post( 'zest_lines_again', ask, [ 'estimate' ], 30000 ).then( function ( res ) {
			if ( cur !== c || mine !== c.rev ) { return; }   // changed again since: the answer to that one counts
			if ( ! good( res ) ) { c.stale = true; c.no = res && ! res.lost && res.data && res.data.message ? String( res.data.message ) : ''; drawSum( c ); return; }
			c.dirty = false;
			c.stale = false;
			if ( res.data.line_items.length !== c.est.line_items.length ) { c.marks = res.data.line_items.map( function () { return {}; } ); }
			c.est.line_items = res.data.line_items;
			if ( easy() ) { easy().mark( c ); }
			if ( res.data.price_hold ) { c.est.price_hold = res.data.price_hold; }
			if ( res.data.seal_hold ) { c.est.seal_hold = res.data.seal_hold; }
			c.tax = res.data.tax || null;
			c.house = res.data.house || [];
			c.lineSays = res.data.warnings || [];
			if ( put ) { drawLines( c ); } else { linesAgain( c ); }
			drawSum( c );
			var last = c.est.line_items.length - 1;
			if ( put && easy() ) { easy().to( c, easy().missing( c ) ); } else if ( put && ! c.form && last >= 0 && ! Number( c.est.line_items[ last ].unit_price ) ) { priceOf( c, last ); }   // nobody has a price for it but them
		} );
	}

	/** Ask for the price of line i, where this person may type one. */
	function priceOf( c, i ) {
		if ( ! sees() || ! may( 'edit_pricing' ) || ! c.est.line_items[ i ] ) { return false; }
		c.editing = true;
		lineForm( c, i, 'price' );
		if ( c.form && c.form.node.scrollIntoView ) { c.form.node.scrollIntoView( { block: 'center' } ); }
		return true;
	}

	/** The lines without a price that the business puts on each of its new estimates, those that somebody typed aside. */
	function always( c ) {
		var key = function ( w ) { return String( w || '' ).trim().toLowerCase(); }, have = c.est.line_items.map( function ( li ) { return key( li.description ); } );
		var priced = sees() && c.est.line_items.some( function ( li ) { return Number( li.unit_price ) > 0; } );
		return c.target ? [] : ( cfg().always || [] ).filter( function ( l ) { return ( ! on( l.priced ) || priced ) && have.indexOf( key( l.text ) ) === -1; } ).map( function ( l ) { return l.text.replace( /\.$/, '' ); } );
	}

	function drawSum( c ) {
		var host = wipe( c.s.sum ), all = c.est.line_items.concat( c.house ).reduce( function ( n, li ) { return n + sum( li ); }, 0 ), t = c.stale ? null : c.tax;
		var levy = easy() && ! c.stale ? easy().tax( c, function () { again( c ); } ) : null;
		if ( all && sees() ) {
			var box = K.h( 'div', 'zest-totals' );
			( ( t && t.rows ) || [] ).forEach( function ( r ) { box.appendChild( K.h( 'div', '', r.label + ': ' + K.money( r.amount ) ) ); } );
			box.appendChild( K.h( 'div', 'zest-row-name', T( 'Total %s', K.money( t && typeof t.total === 'number' ? t.total : Math.round( all * 100 ) / 100 ) ) ) );
			if ( c.deposit && String( c.est.notes || '' ).indexOf( c.deposit ) !== -1 ) { box.appendChild( K.h( 'div', 'zest-line-meta', c.deposit ) ); }
			host.appendChild( box );
		}
		if ( levy ) { host.appendChild( levy ); }
		var too = always( c );
		if ( too.length ) { host.appendChild( K.h( 'div', 'zest-line-meta', T( 'Also on it, as always: %s.', too.join( '; ' ) ) ) ); }
		if ( c.stale ) { host.appendChild( K.h( 'div', 'zest-hint', c.no || T( 'There was no answer just now, so prices and taxes were not worked out again. They are when you save.' ) ) ); }
		c.warnings.concat( c.lineSays ).filter( function ( w, i, l ) { return l.indexOf( w ) === i; } ).forEach( function ( w ) { host.appendChild( K.h( 'div', 'zest-hint', w ) ); } );
	}

	/* ---- what was left out */

	function leftWords( r ) {
		if ( r.text ) { return String( r.text ).trim(); }
		var q = Number( r.quantity );
		return [ ( q && q !== 1 ? K.typed( String( r.quantity ) ) + ' x ' : '' ) + String( r.description || '' ).trim(), String( r.sub_description || '' ).trim(), size( r ) ].filter( Boolean ).join( ', ' );
	}

	function drawLeft( c ) {
		var host = wipe( c.s.left ), there = c.left.filter( leftWords );
		if ( ! there.length ) { return; }
		host.appendChild( K.h( 'div', 'zest-list-head', T( 'Not on this estimate' ) ) );
		if ( sees() && may( 'edit_pricing' ) ) { host.appendChild( K.h( 'div', 'zest-hint', T( 'To add one, put it on here and type its price. Or type the price after it, like "fix the stairs %s".', K.money( 120 ) ) ) ); }
		there.forEach( function ( r ) {
			var one = K.h( 'div', 'zest-leftout' ), why = String( r.reason || r.reject_reason || '' ).trim(), said = K.h( 'div', 'zest-line-meta', why );
			said.setAttribute( 'role', 'status' );
			one.appendChild( K.h( 'div', '', leftWords( r ) ) );
			one.appendChild( said );
			var row = K.h( 'div', 'zest-action-row' );
			if ( r.maybe_name && ! c.est.customer.name ) {
				row.appendChild( K.btn( T( 'It is the customer' ), 'zest-btn-secondary', function () {
					c.est.customer.name = leftWords( r ).replace( /(^|\s)\S/g, function ( x ) { return x.toUpperCase(); } );
					gone( r );
					drawWho( c );
					find( c, true );
					keep( c );
				} ) );
			}
			var put = K.btn( T( 'Put it on' ), 'zest-btn-secondary', function () {
				var li = Object.assign( {}, r ), text = leftWords( r ), q = Number( li.quantity );
				[ 'text', 'reason', 'reject_reason', 'tier', 'maybe_name' ].forEach( function ( k ) { delete li[ k ]; } );
				li.description = String( li.description || text ).trim();
				li.sub_description = String( li.sub_description || '' ).trim();
				li.quantity = q > 0 ? q : 1;
				li.unit_price = Number( li.unit_price ) ? Number( li.unit_price ) : null;   // below zero: money coming off
				li.notes = String( li.notes || '' ).replace( /OUT_OF_SCOPE\s*:.*$/i, '' ).trim();
				li.confidence = 100;
				gone( r );
				c.est.line_items.push( li );
				c.marks.push( { added: true } );
				again( c, true );
			} );
			var word = K.h( 'input', 'zest-input' ), go = K.btn( T( 'Read it again' ), 'zest-btn-secondary', function () {
				if ( word.hidden ) { word.hidden = false; word.focus(); return; }
				go.disabled = put.disabled = true;
				said.textContent = T( 'Reading…' );
				K.post( 'zest_left_out', { item: r, word: word.value }, [ 'item' ], 90000 ).then( function ( res ) {
					if ( cur !== c || c.left.indexOf( r ) === -1 ) { return; }
					go.disabled = put.disabled = false;
					if ( ! good( res ) ) { said.textContent = K.errText( res ); return; }
					if ( ! res.data.lines.length ) { said.textContent = res.data.why; return; }
					gone( r );
					res.data.lines.forEach( function ( li ) { c.est.line_items.push( li ); c.marks.push( { added: true } ); } );
					c.warnings = c.warnings.concat( res.data.warnings || [] );
					again( c );
				} );
			} );
			word.hidden = true;
			word.maxLength = 300;
			word.placeholder = T( 'A word that helps, or nothing' );
			word.setAttribute( 'aria-label', T( 'A word that helps the reader' ) );
			word.addEventListener( 'keydown', function ( e ) { if ( e.key === 'Enter' ) { e.preventDefault(); go.click(); } } );
			row.appendChild( put );
			if ( on( cfg().reader ) ) { row.appendChild( go ); }
			one.appendChild( word );
			one.appendChild( row );
			host.appendChild( one );
		} );
		function gone( r ) { c.left = c.left.filter( function ( x ) { return x !== r; } ); drawLeft( c ); }
	}

	/* ---- the reference and the notes */

	function drawWords( c ) {
		var host = wipe( c.s.words ), e = c.est;
		if ( ! may( 'edit_wording' ) ) {
			[ [ T( 'Reference' ), e.reference ], [ T( 'Notes' ), e.notes ] ].forEach( function ( w ) { if ( w[ 1 ] ) { host.appendChild( K.h( 'div', 'zest-label', w[ 0 ] ) ); host.appendChild( K.h( 'div', 'zest-pre', w[ 1 ] ) ); } } );
			return;
		}
		var fold = K.h( 'details', '' ), inside = K.h( 'div', '' );
		fold.open = !! ( e.reference || e.notes );
		fold.appendChild( K.h( 'summary', '', T( 'Reference and notes' ) ) );
		[ [ 'reference', T( 'Reference' ), 'input' ], [ 'notes', T( 'Notes the customer reads' ), 'textarea' ] ].forEach( function ( w ) {
			var l = K.h( 'label', '' ), x = K.h( w[ 2 ], w[ 2 ] === 'input' ? 'zest-input' : 'zest-textarea' );
			l.appendChild( K.h( 'span', 'zest-label', w[ 1 ] ) );
			if ( w[ 2 ] === 'input' ) { x.type = 'text'; x.maxLength = 100; } else { x.rows = 3; }
			x.setAttribute( 'data-words', w[ 0 ] );
			x.value = e[ w[ 0 ] ] || '';
			x.addEventListener( 'input', function () { e[ w[ 0 ] ] = x.value; keep( c ); } );
			l.appendChild( x );
			inside.appendChild( l );
		} );
		fold.appendChild( inside );
		host.appendChild( fold );
	}

	/* ------------------------------------------------------------ made */

	/** For an administrator: whom the estimate is made for. The server decides who that can be. */
	function whose( host, had, set ) {
		if ( ! on( cfg().isAdminTier ) ) { return; }
		var l = K.h( 'label', 'zest-whose' ), sel = K.h( 'select', 'zest-input' );
		l.appendChild( K.h( 'span', 'zest-label', T( 'Whose estimate it is' ) ) );
		l.appendChild( sel );
		host.appendChild( l );
		sel.addEventListener( 'change', function () { set( sel.value ); } );
		function fill() {
			wipe( sel );
			[ { id: '', name: T( 'Mine' ) } ].concat( ( people || [] ).filter( function ( p ) { return p.initials && String( p.id ) !== String( cfg().me ); } ) ).forEach( function ( p ) {
				var o = K.h( 'option', '', p.name + ( p.initials ? ' (' + p.initials + ')' : '' ) );
				o.value = String( p.id );
				o.selected = String( p.id ) === String( had );
				sel.appendChild( o );
			} );
			l.hidden = sel.children.length < 2;
		}
		fill();
		if ( people ) { return; }
		K.post( 'zest_assignables', {} ).then( function ( res ) { people = ( good( res ) && res.data.people ) || []; fill(); } );
	}

	function sayMake( c, words, bad ) {
		if ( ! c.say ) { return; }
		c.say.className = 'zest-note' + ( bad ? ' is-error' : '' );
		c.say.textContent = words || '';
		wipe( c.ways );
	}

	function drawActs( c ) {
		var host = wipe( c.s.acts ), row = K.h( 'div', 'zest-action-row' ), foot = easy() ? wipe( c.s.go ) : host;   // one person's button stays in reach at the foot of the screen
		if ( ! c.target ) { whose( host, c.whose, function ( id ) { c.whose = id; } ); }
		c.go = K.btn( c.target ? T( 'Put it on #%s', c.target.number ) : ( on( cfg().billing ) ? T( 'Send to billing' ) : ( easy() ? ( c.billed ? T( 'Make the invoice' ) : T( 'Save and send it' ) ) : T( 'Save the estimate' ) ) ), 'zest-btn-primary', function () { c.sends = !! easy() && ! c.target; press( c, false ); } );
		c.go.id = 'zest-create';
		c.later_ = easy() && ! c.target ? K.btn( T( 'Save for later' ), 'zest-btn-secondary', function () { c.sends = false; press( c, false ); } ) : null;
		if ( window.ZDZSetup ) {
			var tick = K.h( 'input', '' );
			c.keepRow = K.h( 'label', 'zest-tick zest-keep-prices' );
			tick.type = 'checkbox';
			tick.checked = c.keepIt !== false;
			tick.addEventListener( 'change', function () { c.keepIt = tick.checked; } );
			c.keepRow.appendChild( tick );
			c.keepRow.appendChild( K.h( 'span', '', window.ZDZSetup.text.keep ) );
			host.appendChild( c.keepRow );
			if ( easy() ) {
				var so = K.h( 'input', '' );
				c.usualRow = K.h( 'label', 'zest-tick zest-usual-price' );
				so.type = 'checkbox';
				so.checked = !! c.usualIt;
				so.addEventListener( 'change', function () { c.usualIt = so.checked; } );
				c.usualRow.appendChild( so );
				c.usualRow.appendChild( K.h( 'span', '', '' ) );
				host.appendChild( c.usualRow );
			}
			offerKeep( c );
		}
		row.appendChild( c.go );
		if ( c.later_ ) { row.appendChild( c.later_ ); }
		foot.appendChild( row );
		c.say = K.h( 'div', 'zest-note' );
		c.say.id = 'zest-create-say';
		c.say.setAttribute( 'role', 'status' );
		foot.appendChild( c.say );
		c.ways = foot.appendChild( K.h( 'div', '' ) );   // the ways on, when it was not saved
		host.appendChild( K.h( 'div', 'zest-line-meta', easy() ? ( c.billed ? T( 'You see the invoice before it goes.' ) : T( 'You see it once more before it goes.' ) ) : T( 'Nothing is sent to the customer before you approve it and send it.' ) ) );
	}

	/**
	 * One reading becomes one estimate: { ok, data } or { ok: false, message, ask }. Sent again while the server is at it, and when
	 * its answer was lost: the reading is given to one press only, so nothing is made twice.
	 */
	function make( its, tried ) {
		its.est = Object.assign( {}, its.est, { line_items: ( its.est.line_items || [] ).map( function ( li ) { li = Object.assign( {}, li ); [ 'own_price', 'said', 'maybe_name', 'how_many' ].forEach( function ( k ) { delete li[ k ]; } ); return li; } ) } );   // they say who typed what, for this screen only
		var n = tried || 0, data = its.target ? { id: its.target.id, estimate: its.est, job: its.job, over: its.over ? '1' : '' } : { estimate: its.est, job: its.job };
		if ( its.target && its.target.bill ) { data.bill = its.target.bill; }
		if ( ! its.target && its.whose ) { data.for_user = its.whose; }
		if ( its.zero ) { data.zero_ok = '1'; }
		return K.post( its.target ? 'zest_put_lines' : 'zest_create', data, [ 'estimate' ], 120000 ).then( function ( res ) {
			var d = ( res && res.data ) || {};
			if ( good( res ) ) { return { ok: true, data: d }; }
			if ( ( d.code === 'busy' || ( res && res.lost ) ) && its.job && n < 40 ) {
				if ( res.lost && its.waits ) { its.waits( T( 'No connection. Trying again…' ) ); }
				return new Promise( function ( done ) { setTimeout( done, 3000 ); } ).then( function () { return make( its, n + 1 ); } );
			}
			if ( res && res.lost ) { return { ok: false, message: T( 'No answer came, so it may have been made. Look at Open before you press again.' ) }; }
			return { ok: false, message: K.errText( res, T( 'It was not saved.' ) ), ask: d.code === 'ask_zero', bare: d.code === 'no_price' ? d.lines : null };
		} );
	}

	function prices( c ) { return c.est.line_items.concat( c.house ).map( function ( li ) { return Number( li.unit_price ) || 0; } ).join( '|' ); }

	/** What the button asked for is there: its words go, and so does "Save without that line", which would take a line off that has its price now. */
	function answered( c ) {
		if ( c.waited && ! easy().missing( c ) ) { c.waited = false; sayMake( c, '' ); }
	}

	function press( c, zero ) {
		if ( cur !== c || c.busy ) { return; }
		if ( c.form ) { sayMake( c, T( 'Finish the line you are changing first.' ), true ); return; }
		var waits = easy() ? easy().missing( c ) : null;
		if ( waits ) {
			sayMake( c, waits.what === 'words' ? T( 'Say what it is for first.' ) : ( waits.what === 'many' ? T( 'Type how many first.' ) : T( 'Type what it costs first.' ) ), true );
			if ( waits.what !== 'many' ) { withoutPrice( c, [ { at: waits.i } ], true ); }
			if ( c.editing ) { c.editing = false; drawLines( c ); }
			c.waited = true;
			easy().to( c, waits );
			return;
		}
		c.busy = true;
		c.go.disabled = true;
		if ( c.later_ ) { c.later_.disabled = true; }
		clearTimeout( c.later );
		sayMake( c, T( 'Saving…' ) );
		var shown = prices( c );
		Promise.resolve( c.pending ).then( function () {
			if ( ( on( cfg().rounds ) || on( cfg().house ) ) && cur === c && prices( c ) !== shown ) { return { ok: false, message: on( cfg().rounds ) ? T( 'Your business rounds its prices. Look at the total, then press again.' ) : T( 'The total is another one now. Look at it, then press again.' ) }; }
			return make( { est: out( c ), job: c.job, target: c.target, over: c.over, whose: c.whose, zero: zero, waits: function ( w ) { sayMake( c, w ); } } );
		} ).then( function ( r ) {
			c.busy = false;
			if ( r.ok ) { made( c, r.data ); return; }
			c.go.disabled = false;
			if ( c.later_ ) { c.later_.disabled = false; }
			sayMake( c, r.message, ! r.ask );
			if ( r.ask && ! zero ) {
				var b = K.btn( T( 'Save without prices' ), 'zest-btn-secondary', function () { press( c, true ); } );
				b.id = 'zest-create-yes';
				c.say.appendChild( document.createTextNode( ' ' ) );
				c.say.appendChild( b );
			}
			if ( r.bare ) { withoutPrice( c, r.bare ); }
		} );
	}

	/** Some lines have no price, which stops the save: type it, or save the rest. bare: { at, name } of each, as they were sent. there_: the box for it is on the screen. */
	function withoutPrice( c, bare, there_ ) {
		var all = c.est.line_items, there = bare.filter( function ( b ) { return all[ b.at ] && ( there_ || ! Number( all[ b.at ].unit_price ) ); } ), row = K.h( 'div', 'zest-action-row' );
		if ( ! there.length ) { return; }
		if ( ! there_ && sees() && may( 'edit_pricing' ) ) { row.appendChild( K.btn( T( 'Type the price' ), 'zest-btn-primary', function () { sayMake( c, '' ); priceOf( c, there[ 0 ].at ); } ) ); }
		if ( all.length > there.length && may( 'edit_quantity' ) && ( may( 'edit_pricing' ) || ! sees() ) ) {
			row.appendChild( K.btn( there.length === 1 ? T( 'Save without that line' ) : T( 'Save without those lines' ), 'zest-btn-secondary', function () {
				var off = there.map( function ( b ) { return all[ b.at ]; } );
				c.marks = c.marks.filter( function ( m, i ) { return off.indexOf( all[ i ] ) === -1; } );
				c.est.line_items = all.filter( function ( li ) { return off.indexOf( li ) === -1; } );
				c.left = c.left.concat( off.map( function ( li ) { return Object.assign( {}, li, { reason: T( 'It had no price.' ) } ); } ) );   // it stays with the estimate as left out
				drawLeft( c );
				again( c );
				press( c, false );
			} ) );
		}
		if ( row.children.length ) { c.ways.appendChild( row ); }
	}

	/** It is an estimate now: its own sheet opens, and the box is empty for the next one. */
	function made( c, d ) {
		var kept = c.keepRow && c.keepIt !== false ? typedPrices( c ) : [], so = c.usualRow && c.usualIt ? otherPrices( c ) : [];
		if ( kept.length || so.length ) { window.ZDZSetup.keep( kept, so ); }
		if ( cur === c ) { cur = null; compose(); }
		if ( c.words !== undefined && E.input.value === c.words ) { emptyBox(); }
		wipe( E.asks );
		var row = K.h( 'div', 'zest-picked' ), said = d.message || ( c.target ? T( 'The lines are on estimate #%s.', d.number ) : T( 'Estimate #%s is made.', d.number ) );
		row.appendChild( K.h( 'span', '', said ) );
		var bare = sees() && ! c.est.line_items.some( function ( li ) { return Number( li.unit_price ); } );
		row.appendChild( K.btn( T( 'Open it' ), 'zest-btn-secondary', open ) );
		E.asks.appendChild( row );
		K.listsAgain();
		loadCards();
		if ( E.usual ) { window.ZESTEasy.usual( E.usual, E.input ); }   // it knows one more
		if ( c.sends && c.billed && ! d.bill && ! bare ) {   // the work is done: the visit is this estimate's job, and the invoice is next
			var J = window.ZJOBBook;
			( J && J.billed ? J.billed( c.billed, d.row_id ) : Promise.resolve() ).then( function () {
				window.ZESTDash.openEstimate( d.row_id, d.number, { said: said, todo: 'billnow' } );
			} );
			return;
		}
		if ( c.sends && ! d.bill && ! bare ) { window.ZESTDash.openEstimate( d.row_id, d.number, { said: [ said, d.note ].filter( Boolean ).join( ' ' ), bad: !! d.message, stay: true, press: 'next' } ); return; }
		open();
		function open() {
			if ( d.bill ) { window.ZESTDash.openDocument( 'estimate', { id: d.bill, number: d.number } ); return; }
			window.ZESTDash.openEstimate( d.row_id, d.number, { said: [ said, d.note, d.message ? '' : ( bare ? T( 'It has no prices yet: put them on before it goes to the customer.' ) : ( on( cfg().solo ) ? T( 'Check it, then send it.' ) : T( 'Check it, approve it, then send it.' ) ) ) ].filter( Boolean ).join( ' ' ), bad: !! d.message && ! c.target } );
		}
	}

	/* ------------------------------------------------------------ the readings that wait */

	var polling = null;

	function loadCards() {
		return K.post( 'zest_readings', {} ).then( function ( res ) {
			if ( ! good( res ) ) { return; }
			cards = res.data.readings || [];
			window.ZESTMany.know( cards );
			drawCards();
		} );
	}

	function going( r ) { return r.status === 'queued' || r.status === 'running'; }

	/** Those that are not on the screen already. */
	function waiting() { return cards.filter( function ( r ) { return ! ( cur && cur.job === r.job ) && ! ( flight && flight.job === r.job ) && ! ( easy() && r.twin && r.status === 'done' ); } ); }   // one person who wrote that estimate since has no use for it

	function drawCards() {
		var host = wipe( E.cards ), all = waiting(), groups = {}, order = [];
		all.forEach( function ( r ) {
			if ( ! r.group ) { order.push( r ); return; }
			if ( ! groups[ r.group ] ) { groups[ r.group ] = []; order.push( groups[ r.group ] ); }
			groups[ r.group ].unshift( r );   // as they were written
		} );
		order.forEach( function ( r, i ) {
			if ( easy() && i === 1 ) {   // the newest stands there, the rest is a press away: the box is what they came for
				var more = K.h( 'details', 'zest-original' );
				more.appendChild( K.h( 'summary', '', order.length === 2 ? T( '1 more is waiting' ) : T( '%s more are waiting', order.length - 1 ) ) );
				host = host.appendChild( more );
			}
			if ( ! Array.isArray( r ) || r.length === 1 ) { host.appendChild( card( Array.isArray( r ) ? r[ 0 ] : r ) ); return; }   // the last one of several stands by itself
			host.appendChild( window.ZESTMany.group( r, K, { card: card, make: make, whose: whose, done: function () { K.listsAgain(); loadCards(); }, left: mark, result: result } ) );
		} );
		E.cards.hidden = ! all.length;
		mark( all.length );
		clearTimeout( polling );
		if ( all.some( going ) ) { polling = setTimeout( poll, 4000 ); }
	}

	/** How many wait, on the tab. */
	function mark( n ) {
		var tab = E.root.querySelector( '.zest-w-tab[data-tab="new"]' ), m = tab && tab.querySelector( '.zest-w-count' );
		if ( m ) { m.parentNode.removeChild( m ); }
		if ( tab && n ) { m = K.h( 'span', 'zest-w-count', n ); m.setAttribute( 'aria-label', T( '%s waiting', n ) ); tab.appendChild( m ); }
	}

	/** Those that are being read are asked how they stand, one after the other. */
	function poll() {
		if ( document.hidden ) { polling = setTimeout( poll, 4000 ); return; }
		var list = waiting().filter( going );
		( function next() {
			var r = list.shift();
			if ( ! r ) { drawCards(); return; }
			K.post( 'zest_job_status', { job: r.job }, null, 90000 ).then( function ( res ) {
				if ( good( res ) && res.data.reading ) { cards = cards.map( function ( x ) { return x.job === r.job ? res.data.reading : x; } ); }
				next();
			} );
		}() );
	}

	function about( r ) { return [ r.name || ( r.words ? '\u201C' + r.words + '\u201D' : ( r.photos === 1 ? T( '1 photo' ) : T( '%s photos', r.photos ) ) ), r.status === 'done' && ! r.mode ? ( r.items === 1 ? T( '1 line' ) : T( '%s lines', r.items ) ) : '', r.when ].filter( Boolean ).join( ' \u00b7 ' ); }

	/** The reader's answer of a finished one, or null, said on its card. */
	function result( r, said ) {
		return K.post( 'zest_job_status', { job: r.job } ).then( function ( res ) {
			if ( good( res ) && res.data.status === 'done' && res.data.result ) { return res.data.result; }
			if ( good( res ) && [ 'used', 'away' ].indexOf( res.data.status ) !== -1 ) { loadCards(); return null; }   // closed in another window
			said.textContent = K.errText( res, T( 'It could not be opened just now. Try again.' ) );
			return null;
		} );
	}

	function card( r ) {
		var box = K.h( 'div', 'zest-reading is-' + r.status ), row = K.h( 'div', 'zest-action-row' ), said = K.h( 'div', 'zest-note is-error' );
		var to = r[ 'for' ] ? ' ' + T( 'for #%s', r[ 'for' ].number ) : '';
		box.setAttribute( 'data-job', r.job );
		box.appendChild( K.h( 'div', 'zest-row-name', ( going( r ) ? T( 'Being read' ) : ( r.status === 'error' ? T( 'It could not be read' ) : ( r.status === 'making' ? T( 'Being saved' ) : ( r.mode === 'modify' ? T( 'A change, ready to look at' ) : T( 'Ready to look at' ) ) ) ) ) + to ) );
		box.appendChild( K.h( 'div', 'zest-row-sub', about( r ) ) );
		if ( r.number && ! r[ 'for' ] ) { box.appendChild( K.h( 'div', 'zest-row-sub', T( 'New, with #%s as its reference', r.number ) ) ); }
		if ( going( r ) ) { box.appendChild( K.h( 'div', 'zest-row-sub', T( 'You can leave: it waits here for you.' ) ) ); }
		if ( r.error ) { box.appendChild( K.h( 'div', 'zest-note is-error', r.error ) ); }
		if ( r.twin && r.status === 'done' ) { box.appendChild( K.h( 'div', 'zest-hint', T( 'You made estimate #%s for them since.', r.twin ) ) ); }
		if ( r.status === 'done' ) { var o = K.btn( T( 'Open' ), 'zest-btn-primary', function () { o.disabled = true; openCard( r, said ).then( function () { o.disabled = false; } ); } ); row.appendChild( o ); }
		if ( r.status === 'error' ) {
			row.appendChild( K.btn( T( 'Read it again' ), 'zest-btn-primary', function ( e ) { e.target.disabled = true; K.post( 'zest_reading_again', { job: r.job } ).then( function ( res ) { if ( ! good( res ) ) { said.textContent = K.errText( res ); e.target.disabled = false; return; } loadCards(); } ); } ) );
		}
		var pics = r.pool && r.status === 'done' && on( cfg().reader ) ? window.ZESTMany.reading( r, K, loadCards ) : null;
		if ( pics ) { row.appendChild( pics.button ); }
		if ( r.status === 'done' || r.status === 'error' ) { row.appendChild( K.btn( T( 'Dismiss' ), 'zest-btn-secondary', function () { dismiss( r, box, said ); } ) ); }
		if ( r.pool && r.status !== 'making' ) { box.appendChild( window.ZESTMany.photos( r, K ) ); }
		if ( row.children.length ) { box.appendChild( row ); }
		if ( pics ) { box.appendChild( pics.asks ); }
		said.setAttribute( 'role', 'alert' );
		box.appendChild( said );
		return box;
	}

	function dismiss( r, box, said ) {
		var go = function () { K.post( 'zest_reading_away', { job: r.job } ).then( function ( res ) { if ( ! good( res ) ) { said.textContent = K.errText( res ); return; } cards = cards.filter( function ( x ) { return x.job !== r.job; } ); drawCards(); } ); };
		if ( r.status === 'error' || box.querySelector( '.zest-confirm' ) ) { if ( r.status === 'error' ) { go(); } return; }
		K.confirmBox( box, T( 'Put it away? No estimate was made from it.' ), T( 'Yes, put it away' ), go );
	}

	/** A waiting one onto the screen; what is there now goes among the waiting ones first. */
	function openCard( r, said ) {
		return ( cur ? aside() : Promise.resolve( true ) ).then( function ( free ) {
			if ( ! free ) { return null; }
			return result( r, said ).then( function ( res ) {
				if ( ! res || cur ) { return; }
				if ( r.mode === 'modify' ) { changed( r.job, res, r[ 'for' ] ); return; }
				var to = r[ 'for' ];
				if ( ! to ) { review( { job: r.job, res: res, ref: r.number, card: r } ); return; }
				K.post( 'zest_for_number', { number: to.number } ).then( function ( n ) {   // it may have got prices since, or somebody else's now
					if ( cur ) { return; }
					review( { job: r.job, res: res, card: r, target: good( n ) && n.data.state === 'mine' && ! n.data.closed && ! n.data.blind ? n.data : null } );
				} );
			} );
		} );
	}

	/* ------------------------------------------------------------ the panel */

	function boot() {
		var root = el( 'zest-widget' ), input = el( 'zest-input' );
		if ( ! root || ! input || ! window.ZESTDash || ! window.ZESTReading || ! el( 'zest-cards' ) ) { return false; }
		if ( root.getAttribute( 'data-zest-new' ) === '1' ) { return true; }
		root.setAttribute( 'data-zest-new', '1' );
		K = window.ZESTDash.kit;
		E = { root: root, panel: root.querySelector( '.zest-w-panel[data-panel="new"]' ), input: input, cards: el( 'zest-cards' ), box: el( 'zest-box' ), pick: el( 'zest-pick' ), number: el( 'zest-number' ), named: el( 'zest-named' ), read: el( 'zest-parse' ),
			status: el( 'zest-status' ), said: el( 'zest-status-text' ), more: el( 'zest-more' ), asks: el( 'zest-asks' ), usual: el( 'zest-usual' ), view: el( 'zest-preview' ) };
		E.read.setAttribute( 'data-words', E.read.textContent );
		shots = window.ZESTPhotos.box( el( 'zest-shots' ), el( 'zest-file' ), K );
		draftBack();
		input.addEventListener( 'input', draft );
		E.read.addEventListener( 'click', function () { read(); } );
		E.more.addEventListener( 'click', meanwhile );
		E.number.addEventListener( 'input', function () { if ( named ) { named = null; drawNamed(); } wipe( E.asks ); } );
		E.number.addEventListener( 'change', function () { var n = E.number.value.trim().replace( /^#/, '' ); if ( n && ( ! named || named.typed !== n ) ) { look( n ); } } );
		/* another screen puts words in the box (a lead's customer): the box has to be there, and a review waits meanwhile */
		root.addEventListener( 'zest_compose', function () {
			if ( cur ) { aside(); }
			pick = whom = null;   // whoever was picked, and the number that stood there, belong to what was typed before
			named = null;
			E.number.value = '';
			drawPick();
			drawNamed();
		} );
		document.addEventListener( 'visibilitychange', function () { if ( document.hidden ) { if ( cur && cur.dirty && ! cur.busy ) { keep( cur, true ); } } else if ( cards.some( going ) ) { loadCards(); } } );
		( window.zdzWhenShown || function ( el, fn ) { fn(); } )( root, function () { loadCards(); if ( E.usual && window.ZESTEasy ) { window.ZESTEasy.usual( E.usual, E.input ); } } );
		return true;
	}

	window.ZESTNew = {
		/** A customer was found above the box: the estimate is for them. */
		pick: function ( c, name ) { pick = picked( c, name ); drawPick(); E.input.focus(); },
		/** o: { person, what, billed }: a visit is over, or somebody looked a customer up. What they typed before stays theirs: it is only for somebody now. */
		for_: function ( o ) {
			if ( cur ) { aside(); }
			pick = named = null;
			whom = { person: o.person || {}, billed: parseInt( o.billed, 10 ) || 0 };
			E.number.value = '';
			if ( o.what ) { E.input.value = o.what; }
			draft();
			compose();
			drawPick();
			drawNamed();
			E.input.focus();
		},
		/**
		 * "New estimate" was pressed: what is on the screen goes among those that wait, and nobody stands above an empty box. With the
		 * number of a reading (home says that one was begun) that one opens. Only for one person: on a team the screen stays as it was left.
		 */
		fresh: function ( reading ) {
			if ( ! easy() ) { return; }
			if ( reading ) {
				if ( cur && cur.job === reading ) { return; }
				loadCards().then( function () { var r = cards.filter( function ( x ) { return x.job === reading && x.status === 'done'; } )[ 0 ]; if ( r ) { openCard( r, K.h( 'div' ) ); } } );
				return;
			}
			if ( cur ) { aside(); }
			if ( whom && ! E.input.value.trim() ) { whom = null; draft(); drawPick(); }
		},
		_: { mentioned: mentioned }
	};
	document.addEventListener( 'zdz_app_launch', function ( e ) {   // openApp( 'estimate-creator', { tab: 'new', person: { name, ... }, what, billed } )
		var d = ( e && e.detail ) || {}, o = d.options || {};
		if ( d.appId !== 'estimate-creator' ) { return; }
		if ( o.person && typeof o.person === 'object' ) { setTimeout( function () { if ( boot() ) { window.ZESTNew.for_( o ); } }, 30 ); return; }
		if ( o.tab === 'new' ) { setTimeout( function () { if ( boot() ) { window.ZESTNew.fresh( parseInt( o.reading, 10 ) || 0 ); } }, 30 ); }
	} );

	if ( ! boot() ) {
		var tries = 0, iv = setInterval( function () { if ( boot() || ++tries > 40 ) { clearInterval( iv ); } }, 250 );
		document.addEventListener( 'zdz_widgets_rendered', boot );
	}
}() );
