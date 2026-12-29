/**
 * Dot Plot on the home screen and as its own page: the shelf of saved plots, the form, and a plot.
 *
 * The card has one view at a time (shelf, form, plot). On the home screen it is the shelf; opening the app, or a plot on
 * the shelf, makes the same card the page (Bridge.loadApp), and closing the page brings the shelf back. What was put
 * together in the form stays.
 *
 * The server decides everything: who sees which rows and marks, what may stand on one plot, and why not. This file asks
 * and draws. An answer that comes after the person went on to something else is dropped (`turn`).
 *
 * How a dot looks: up to three marks are three shapes in three of the theme's colours, so they can be told apart without
 * the colour; steps of one thing are one shape that fills up, step by step; "darker for more" is one shape in four
 * strengths. A press on a dot says in words what it is.
 *
 * Words: T( 'a sentence' ) and H (the same as markup) look the English up in what the server sent (ZDP_Script_Words).
 */
( function () {
	'use strict';

	var cfg = window.zdpWidget || {};
	var root = null, view = null;
	var turn = 0;           // the view now; an answer for an older one is dropped
	var B = null;           // the plot being put together in the form
	var O = null, oAt = 0;  // what may be put on a plot, and when that was asked
	var G = null;           // the plot on the screen
	var mic = null;         // the microphone while it listens
	var page = false;       // the card is the page now
	var FRESH = 60000;

	/* ── small helpers ── */

	function T( text ) {
		var own = ( cfg.words || {} )[ text ], given = arguments, n = 0;
		return ( typeof own === 'string' && own !== '' ? own : text ).replace( /%(?:(\d)\$)?s/g, function ( m, at ) {
			var v = given[ at ? +at : ++n ];
			return v === null || v === undefined ? '' : String( v );
		} );
	}
	function H() { return esc( T.apply( null, arguments ) ); }
	function esc( v ) {
		return String( v === null || v === undefined ? '' : v ).replace( /[&<>"']/g, function ( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ];
		} );
	}
	function kit() { return window.ZDZ && window.ZDZ.ui ? window.ZDZ.ui : null; }
	function $( sel ) { return view ? view.querySelector( sel ) : null; }
	function each( sel, fn ) { if ( view ) { Array.prototype.forEach.call( view.querySelectorAll( sel ), fn ); } }
	function on( sel, type, fn ) { each( sel, function ( e ) { e.addEventListener( type, fn ); } ); }
	function locale() { return ( window.zdzData && window.zdzData.locale ) || document.documentElement.lang || undefined; }
	function num( n ) { try { return Number( n ).toLocaleString( locale() ); } catch ( e ) { return String( n ); } }
	/** A calendar day in words; the day itself, whatever clock this device has. */
	function dayWords( ymd, how ) {
		var d = new Date( ymd + 'T12:00:00Z' );
		try { return d.toLocaleDateString( locale(), Object.assign( { timeZone: 'UTC' }, how || { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' } ) ); } catch ( e ) { return ymd; }
	}

	/** Ask the server. Gives its answer, or fails with a sentence; what the server said stands on the error as `said`. */
	function ask( path, body ) {
		var o = { method: body ? 'POST' : 'GET', credentials: 'same-origin', headers: { 'X-WP-Nonce': cfg.nonce || '' } };
		if ( body ) { o.headers[ 'Content-Type' ] = 'application/json'; o.body = JSON.stringify( body ); }
		return fetch( cfg.rest + path, o ).then( function ( r ) {
			return r.json().catch( function () { throw new Error( T( 'The server had a problem. Try again in a moment.' ) ); } );
		}, function () { throw new Error( T( 'No connection. Check your signal and try again.' ) ); } ).then( function ( j ) {
			var e;
			if ( j && j.ok ) { return j; }
			e = new Error( ( j && j.message ) || T( 'The server had a problem. Try again in a moment.' ) );
			e.said = j;
			throw e;
		} );
	}
	/** The same, with this button showing that it is under way; a second press meanwhile does nothing. */
	function askFrom( button, path, body ) {
		if ( button.disabled ) { return new Promise( function () {} ); }
		button.disabled = true;
		var free = function () { button.disabled = false; };
		var p = ask( path, body );
		p.then( free, free );
		return p;
	}
	function toast( text, bad ) {
		var k = kit();
		if ( k && k.toast ) { k.toast( text, bad ? { kind: 'error' } : { kind: 'success' } ); }
	}

	function show( html ) {
		stopMic();
		turn++;
		view.innerHTML = html;
		return turn;
	}
	function wait( title ) { return show( head( title ) + '<p class="zdp-quiet" role="status">' + H( 'Loading…' ) + '</p>' ); }
	function head( title ) {
		return '<div class="zdp-head"><button type="button" class="zdz-btn zdz-btn--quiet zdz-btn--sm" data-go="shelf">' + H( 'All plots' ) + '</button><h3 class="zdp-title">' + esc( title ) + '</h3></div>';
	}
	function trouble( title, e, again ) {
		var at = show( head( title ) + '<p class="zdp-note is-warn" role="alert">' + esc( e.message ) + '</p><button type="button" class="zdz-btn zdz-btn--secondary" data-again>' + H( 'Try again' ) + '</button>' );
		wireHead();
		on( '[data-again]', 'click', again );
		return at;
	}
	function wireHead() { on( '[data-go="shelf"]', 'click', function () { shelf( true ); } ); }

	/** Leave the home screen for the app's page, if the card stands on it. */
	function toPage() {
		if ( ! page && window.Bridge && typeof window.Bridge.loadApp === 'function' ) { window.Bridge.loadApp( cfg.app ); }
	}

	/* ── the shelf ── */

	function shelf( all ) {
		var at = ++turn;
		G = null;
		stopMic();
		if ( ! view.querySelector( '.zdp-shelf' ) ) { view.innerHTML = '<p class="zdp-quiet" role="status">' + H( 'Loading…' ) + '</p>'; }
		ask( '/plots' + ( all ? '?all=1' : '' ) ).then( function ( r ) {
			if ( at !== turn ) { return; }
			var html = '<div class="zdp-shelf">' + r.plots.map( function ( p ) {
				return '<button type="button" class="zdp-row" data-code="' + esc( p.code ) + '"><b>' + esc( p.title ) + '</b><span>' + esc( p.sub ) + '</span></button>';
			} ).join( '' ) + '</div>';
			if ( ! r.plots.length ) { html = '<div class="zdp-shelf"><p class="zdp-quiet">' + ( r.can_save ? H( 'No saved plots yet. Make one, look at it, and keep it if it shows something.' ) : H( 'Nobody has saved a plot for the team yet. You can still make one to look at.' ) ) + '</p></div>'; }
			html += '<div class="zdp-acts"><button type="button" class="zdz-btn zdz-btn--' + ( r.plots.length ? 'secondary' : 'primary' ) + '" data-new>' + H( 'New plot' ) + '</button>'
				+ ( r.total > r.plots.length ? '<button type="button" class="zdz-btn zdz-btn--quiet" data-all>' + H( 'All %s plots', num( r.total ) ) + '</button>' : '' ) + '</div>';
			show( html );
			on( '[data-code]', 'click', function ( ev ) { toPage(); open( ev.currentTarget.getAttribute( 'data-code' ), ev.currentTarget.querySelector( 'b' ).textContent ); } );
			on( '[data-new]', 'click', function () { toPage(); form(); } );
			on( '[data-all]', 'click', function () { toPage(); shelf( true ); } );
		} ).catch( function ( e ) {
			if ( at !== turn ) { return; }
			show( '<p class="zdp-note is-warn" role="alert">' + esc( e.message ) + '</p><button type="button" class="zdz-btn zdz-btn--secondary" data-again>' + H( 'Try again' ) + '</button>' );
			on( '[data-again]', 'click', function () { shelf( all ); } );
		} );
	}

	/* ── the form ── */

	function options() {
		if ( O && Date.now() - oAt < FRESH ) { return Promise.resolve( O ); }
		return ask( '/options' ).then( function ( r ) { O = r; oAt = Date.now(); return r; } );
	}
	function kind( key ) { return ( O.rows.filter( function ( r ) { return r.key === key; } )[ 0 ] ) || null; }
	function blank( k ) { return { rows: k.key, marks: k.marks.length ? [ k.marks[ 0 ].key ] : [], group: [], sort: 'first', last: 84, from: '', to: '', draw: 'dots', title: '' }; }

	function form() {
		var at = wait( T( 'New plot' ) );
		options().then( function () {
			if ( at !== turn ) { return; }
			if ( ! O.rows.length ) {
				show( head( T( 'New plot' ) ) + '<p class="zdp-note">' + H( 'There is nothing to plot yet. What a dot can mean comes from the apps: estimates, jobs, photos, hours. Switch one on and use it.' ) + '</p>' );
				wireHead();
				return;
			}
			if ( ! B || ! kind( B.rows ) ) { B = blank( O.rows[ 0 ] ); }
			paint();
		} ).catch( function ( e ) { if ( at === turn ) { trouble( T( 'New plot' ), e, form ); } } );
	}

	/** What all the picked marks are steps of, or ''. */
	function family( keys ) {
		var k = kind( B.rows ), of = null;
		if ( keys.length < 2 ) { return ''; }
		keys.forEach( function ( key ) {
			var m = k.marks.filter( function ( x ) { return x.key === key; } )[ 0 ] || {};
			of = of === null || of === m.family ? ( m.family || '' ) : '';
		} );
		return of || '';
	}
	function picks( list, value ) {
		return list.map( function ( o ) { return '<option value="' + esc( o[ 0 ] ) + '"' + ( String( o[ 0 ] ) === String( value ) ? ' selected' : '' ) + '>' + esc( o[ 1 ] ) + '</option>'; } ).join( '' );
	}
	function pairs( o ) { return Object.keys( o || {} ).map( function ( k ) { return [ k, o[ k ] ]; } ); }

	function paint( note ) {
		var k = kind( B.rows ), fam = family( B.marks ), groups = pairs( k.groups );
		var ways = [ [ 'dots', T( 'Dots, one a day' ) ] ];
		if ( fam ) { ways.push( [ 'spans', T( 'The wait between the steps' ) ] ); }
		if ( B.marks.length === 1 ) { ways.push( [ 'density', T( 'Darker for more' ) ] ); }
		if ( ! ways.some( function ( w ) { return w[ 0 ] === B.draw; } ) ) { B.draw = 'dots'; }
		if ( ! k.sorts[ B.sort ] ) { B.sort = 'first'; }
		var html = head( T( 'New plot' ) ) + sayHtml()
			+ '<label class="zdp-f"><span>' + H( 'A row is' ) + '</span><select data-f="rows">' + picks( O.rows.map( function ( r ) { return [ r.key, r.label ]; } ), B.rows ) + '</select></label>'
			+ '<fieldset class="zdp-f"><legend>' + H( 'A dot means' ) + '</legend><div class="zdp-chips">' + k.marks.map( function ( m ) {
				var i = B.marks.indexOf( m.key );
				return '<button type="button" class="zdp-chip" aria-pressed="' + ( i > -1 ) + '" data-mark="' + esc( m.key ) + '">' + ( i > -1 ? dot( i, B.marks.length, !! fam ) : '' ) + '<span>' + esc( m.label ) + '</span></button>';
			} ).join( '' ) + '</div>' + ( note ? '<p class="zdp-note is-warn" role="alert">' + esc( note ) + '</p>' : '' ) + '</fieldset>';
		if ( groups.length ) {
			html += '<label class="zdp-f"><span>' + H( 'Group the rows by' ) + '</span><select data-f="g1">' + picks( [ [ '', T( 'Nothing' ) ] ].concat( groups ), B.group[ 0 ] || '' ) + '</select></label>';
			if ( B.group.length && groups.length > 1 ) {
				html += '<label class="zdp-f"><span>' + H( 'And then by' ) + '</span><select data-f="g2">' + picks( [ [ '', T( 'Nothing' ) ] ].concat( groups.filter( function ( g ) { return g[ 0 ] !== B.group[ 0 ]; } ) ), B.group[ 1 ] || '' ) + '</select></label>';
			}
		}
		html += '<label class="zdp-f"><span>' + H( 'Sort the rows by' ) + '</span><select data-f="sort">' + picks( pairs( k.sorts ), B.sort ) + '</select></label>'
			+ '<label class="zdp-f"><span>' + H( 'Days' ) + '</span><select data-f="last">' + picks( [ 28, 56, 84, 120, 365 ].map( function ( n ) { return [ n, T( 'The last %s days', num( n ) ) ]; } ).concat( [ [ 0, T( 'From one date to another' ) ] ] ), B.last ) + '</select></label>';
		if ( ! B.last ) {
			html += '<div class="zdp-two"><label class="zdp-f"><span>' + H( 'From' ) + '</span><input type="date" data-f="from" value="' + esc( B.from ) + '"></label><label class="zdp-f"><span>' + H( 'To' ) + '</span><input type="date" data-f="to" value="' + esc( B.to ) + '"></label></div>';
		}
		html += ( ways.length > 1 ? '<label class="zdp-f"><span>' + H( 'Draw it as' ) + '</span><select data-f="draw">' + picks( ways, B.draw ) + '</select></label>' : '' )
			+ '<label class="zdp-f"><span>' + H( 'Call it' ) + '</span><input type="text" maxlength="200" data-f="title" value="' + esc( B.title ) + '" placeholder="' + H( 'It names itself if you leave this empty' ) + '"></label>'
			+ '<div class="zdp-acts"><button type="button" class="zdz-btn zdz-btn--primary" data-draw' + ( B.marks.length ? '' : ' disabled' ) + '>' + H( 'Draw it' ) + '</button>'
			+ ( O.can_save ? '<button type="button" class="zdz-btn zdz-btn--secondary" data-save' + ( B.marks.length ? '' : ' disabled' ) + '>' + H( 'Save it for the team' ) + '</button>' : '' ) + '</div>';
		show( html );
		wireHead();
		wireSay();
		on( '[data-f]', 'change', function ( ev ) { set( ev.currentTarget.getAttribute( 'data-f' ), ev.currentTarget.value ); } );
		on( '[data-f="title"]', 'input', function ( ev ) { B.title = ev.currentTarget.value; } );
		on( '[data-mark]', 'click', function ( ev ) { toggle( ev.currentTarget.getAttribute( 'data-mark' ) ); } );
		on( '[data-draw]', 'click', draw );
		on( '[data-save]', 'click', function ( ev ) { save( ev.currentTarget ); } );
	}

	function set( f, v ) {
		if ( f === 'rows' ) { B = blank( kind( v ) ); }
		else if ( f === 'g1' ) { B.group = v ? [ v ] : []; }
		else if ( f === 'g2' ) { B.group = v ? [ B.group[ 0 ], v ] : [ B.group[ 0 ] ]; }
		else if ( f === 'last' ) { B.last = +v; }
		else { B[ f ] = v; return; }   // nothing else on the form depends on it
		paint();
	}

	function toggle( key ) {
		var next = B.marks.indexOf( key ) > -1 ? B.marks.filter( function ( k ) { return k !== key; } ) : B.marks.concat( [ key ] );
		var steps = family( next ), most = steps ? O.most.steps : O.most.marks;
		if ( next.length > most ) {
			paint( steps ? T( 'Four steps are the most one plot can show.' ) : T( 'Three things are the most one plot can show, or four when they are steps of one thing.' ) );
			return;
		}
		// in the server's order: the steps of one thing always stand in their order
		B.marks = kind( B.rows ).marks.map( function ( m ) { return m.key; } ).filter( function ( k ) { return next.indexOf( k ) > -1; } );
		paint();
	}

	function spec() {
		return {
			rows: B.rows, marks: B.marks, draw: B.draw, group: B.group, title: B.title,
			window: B.last ? { last: B.last } : { from: B.from, to: B.to },
			sort: { by: B.sort, dir: [ 'first', 'name', 'joined', 'created' ].indexOf( B.sort ) > -1 ? 'asc' : 'desc' }
		};
	}
	function take( s ) {
		B = { rows: s.rows, marks: s.marks.slice(), group: ( s.group || [] ).slice(), sort: s.sort.by, last: s.window.last || 0, from: s.window.from || '', to: s.window.to || '', draw: s.draw, title: s.title || '' };
	}

	function save( button ) {
		var at = turn;
		askFrom( button, '/plots', { spec: spec() } ).then( function ( r ) {
			toast( T( 'Saved. Everybody who has Dot Plot can open it.' ) );
			if ( at === turn ) { open( r.plot.code, r.plot.title ); }
		} ).catch( function ( e ) { if ( at === turn ) { paint( e.message ); } else { toast( e.message, true ); } } );
	}

	/* ── said, not picked ── */

	function sayHtml() {
		var ai = O.ai || {}, SR = window.SpeechRecognition || window.webkitSpeechRecognition;
		if ( ai.state !== 'ready' ) {
			if ( ai.state === 'off' && ! ai.why ) { return ''; }
			return '<div class="zdp-say"><p class="zdp-note">' + esc( ai.why ) + ( ai.state === 'paused' ? ' ' + H( 'It is asked again in %s minutes.', num( ai.minutes ) ) : '' ) + '</p>'
				+ ( ai.state === 'paused' && ai.can_retry ? '<button type="button" class="zdz-btn zdz-btn--secondary zdz-btn--sm" data-retry>' + H( 'Ask it again now' ) + '</button>' : '' ) + '</div>';
		}
		return '<div class="zdp-say"><label class="zdp-f"><span>' + H( 'Say what you want to see, or fill in the form' ) + '</span>'
			+ '<textarea rows="2" maxlength="600" data-words placeholder="' + H( 'Each person’s estimates by day, grouped by role' ) + '"></textarea></label>'
			+ '<div class="zdp-acts"><button type="button" class="zdz-btn zdz-btn--secondary zdz-btn--sm" data-read>' + H( 'Draw that' ) + '</button>'
			+ ( SR ? '<button type="button" class="zdz-btn zdz-btn--quiet zdz-btn--sm" data-mic aria-pressed="false">' + H( 'Speak' ) + '</button>' : '' ) + '</div><p class="zdp-note is-warn" data-said role="alert" hidden></p></div>';
	}

	/** The microphone ends when its button goes: what listens on after its page is gone nobody can see. */
	function stopMic() {
		var m = mic;
		mic = null;
		if ( m ) { m.onresult = m.onend = m.onerror = null; try { m.abort(); } catch ( e ) {} }
	}

	function wireSay() {
		var words = $( '[data-words]' ), SR = window.SpeechRecognition || window.webkitSpeechRecognition;
		on( '[data-retry]', 'click', function ( ev ) {
			var at = turn;
			askFrom( ev.currentTarget, '/retry', {} ).then( function ( r ) { O.ai = r.ai; if ( at === turn ) { paint(); } } ).catch( function ( e ) { toast( e.message, true ); } );
		} );
		if ( ! words ) { return; }
		if ( words.value === '' && wireSay.kept ) { words.value = wireSay.kept; }
		words.addEventListener( 'input', function () { wireSay.kept = words.value; } );
		words.addEventListener( 'keydown', function ( ev ) { if ( ev.key === 'Enter' && ! ev.shiftKey ) { ev.preventDefault(); read(); } } );
		on( '[data-read]', 'click', read );
		on( '[data-mic]', 'click', function ( ev ) {
			var b = ev.currentTarget, m;
			if ( mic ) { mic.stop(); return; }
			m = mic = new SR();
			m.lang = document.documentElement.lang || 'en-US';
			m.interimResults = true;
			m.onresult = function ( r ) {
				var done = '', tail = '', i;
				for ( i = 0; i < r.results.length; i++ ) { if ( r.results[ i ].isFinal ) { done += r.results[ i ][ 0 ].transcript; } else { tail = r.results[ i ][ 0 ].transcript; } }
				wireSay.kept = words.value = ( done + tail ).replace( /\s+/g, ' ' ).trim();
			};
			m.onerror = function () { stopMic(); b.setAttribute( 'aria-pressed', 'false' ); };
			m.onend = function () { stopMic(); b.setAttribute( 'aria-pressed', 'false' ); if ( words.value.trim() ) { read(); } };
			b.setAttribute( 'aria-pressed', 'true' );
			try { m.start(); } catch ( e ) { stopMic(); b.setAttribute( 'aria-pressed', 'false' ); }
		} );
	}

	function read() {
		var words = $( '[data-words]' ), said = $( '[data-said]' ), at = turn;
		var text = words.value.trim();
		stopMic();
		if ( ! text ) { words.focus(); return; }
		said.hidden = true;
		askFrom( $( '[data-read]' ), '/dictate', { say: text } ).then( function ( r ) {
			if ( at !== turn ) { return; }
			wireSay.kept = '';
			take( r.spec );
			draw();
		} ).catch( function ( e ) {
			if ( e.said && e.said.ai ) { O.ai = e.said.ai; }
			if ( at !== turn ) { return; }
			if ( O.ai && O.ai.state !== 'ready' ) { paint(); return; }
			said.textContent = e.message;
			said.hidden = false;
		} );
	}

	/* ── a plot ── */

	function draw() {
		var at = wait( B.title || T( 'Dot plot' ) );
		wireHead();
		ask( '/draw', { spec: spec() } ).then( function ( r ) { if ( at === turn ) { plot( r.plot ); } } )
			.catch( function ( e ) { if ( at === turn ) { options().then( function () { paint( e.message ); }, function () { trouble( T( 'Dot plot' ), e, draw ); } ); } } );
	}
	function open( code, title ) {
		var at = wait( title || T( 'Dot plot' ) );
		wireHead();
		ask( '/draw', { code: code } ).then( function ( r ) { if ( at === turn ) { plot( r.plot ); } } )
			.catch( function ( e ) { if ( at === turn ) { trouble( title || T( 'Dot plot' ), e, function () { open( code, title ); } ); } } );
	}

	/** One mark's shape. $i: its place among the marks; $of: how many; $steps: they are steps of one thing. */
	function dot( i, of, steps, more ) {
		return '<i class="zdp-d ' + ( steps ? 'is-step' : 'is-m' + i ) + ( more || '' ) + '"' + ( steps ? ' style="--fill:' + Math.round( ( i + 1 ) / of * 100 ) + '%"' : '' ) + '></i>';
	}
	function howMany( m, n ) {
		if ( m.unit !== 'minutes' ) { return num( n ); }
		return T( '%1$s h %2$s min', num( Math.floor( n / 60 ) ), num( n % 60 ) );
	}
	/** What a cell is, in words. */
	function cellWords( label, day, cell ) {
		return label + ' · ' + dayWords( day ) + ': ' + Object.keys( cell ).map( function ( i ) { return G.marks[ i ].label + ' ' + howMany( G.marks[ i ], cell[ i ] ); } ).join( ', ' );
	}

	function plot( g ) {
		G = g;
		var n = g.days.length, w = n > 240 ? 11 : n > 120 ? 14 : 20, s = g.spec, steps = !! s.family, spans = s.draw === 'spans';
		var html = head( g.title );
		if ( g.empty || ! g.bands.length ) {
			html += '<p class="zdp-note">' + esc( g.empty || T( 'Nothing happened in these days.' ) ) + '</p>';
		} else {
			html += legend( g, steps, spans )
				+ '<div class="zdp-scroll" tabindex="0" role="region" aria-label="' + esc( g.title ) + '"><div class="zdp-grid" style="--w:' + w + 'px;--n:' + n + ';--sat:' + ( 6 - new Date( g.days[ 0 ] + 'T12:00:00Z' ).getUTCDay() ) + '">' + top( g, w )
				+ g.bands.map( function ( b ) {
					return ( b.path.length ? '<div class="zdp-band"><b>' + esc( b.path.join( ' · ' ) ) + '</b> ' + num( b.rows.length ) + '</div>' : '' ) + b.rows.map( function ( r ) {
						return '<div class="zdp-line' + ( b.nobody ? ' is-nobody' : '' ) + '"><div class="zdp-lab"><b>' + esc( r.label ) + '</b>' + ( r.sub ? '<span>' + esc( r.sub ) + '</span>' : '' ) + '</div>' + ( spans ? waits( g, r ) : cells( g, r, steps ) ) + '</div>';
					} ).join( '' );
				} ).join( '' ) + '</div></div><p class="zdp-tell" data-tell role="status">' + H( 'Press a dot to read what it is.' ) + '</p>';
		}
		html += ( g.notes || [] ).map( function ( x ) { return '<p class="zdp-note' + ( x.kind ? ' is-' + esc( x.kind ) : '' ) + '">' + esc( x.text ) + '</p>'; } ).join( '' )
			+ '<div class="zdp-acts"><button type="button" class="zdz-btn zdz-btn--secondary" data-change>' + H( 'Change it' ) + '</button>'
			+ ( g.saved && g.saved.archive ? '<button type="button" class="zdz-btn zdz-btn--quiet" data-away>' + H( 'Put it away' ) + '</button>' : '' ) + '</div>'
			+ ( g.bands.length ? '<p class="zdp-foot">' + H( '%1$s of %2$s rows, %3$s days', num( g.shown ), num( g.total ), num( n ) ) + ( g.saved ? ' · ' + esc( g.saved.code ) : '' ) + '</p>' : '' );
		show( html );
		wireHead();
		on( '[data-change]', 'click', function () { take( s ); form(); } );
		on( '[data-away]', 'click', function () { away( g.saved ); } );
		on( '.zdp-grid', 'click', function ( ev ) {
			var c = ev.target.closest ? ev.target.closest( '[data-r]' ) : null, r, d;
			if ( ! c ) { return; }
			r = c.getAttribute( 'data-r' );
			d = c.getAttribute( 'data-d' );
			tell( c.getAttribute( 'data-w' ) || cellWords( label( r ), g.days[ d ], g.cells[ r ][ d ] ), c );
		} );
		var scroll = $( '.zdp-scroll' );
		if ( scroll ) { scroll.scrollLeft = scroll.scrollWidth; }   // the newest days first
	}
	function label( key ) {
		var l = '';
		G.bands.forEach( function ( b ) { b.rows.forEach( function ( r ) { if ( r.key === key ) { l = r.label; } } ); } );
		return l;
	}
	function tell( words, c ) {
		var t = $( '[data-tell]' );
		each( '.is-told', function ( e ) { e.classList.remove( 'is-told' ); } );
		if ( c ) { c.classList.add( 'is-told' ); }
		if ( t ) { t.textContent = words; }
	}

	/** Months, and the day of each Monday where there is room for it. */
	function top( g, w ) {
		var out = '', last = '';
		g.days.forEach( function ( d, i ) {
			var m = d.slice( 0, 7 ), day = new Date( d + 'T12:00:00Z' ).getUTCDay();
			if ( m !== last && ( i === 0 ? +d.slice( 8 ) < 24 : true ) ) { out += '<b style="--i:' + i + '">' + esc( dayWords( d, { month: 'short' } ) ) + '</b>'; }
			last = m;
			if ( day === 1 && w >= 14 ) { out += '<span style="--i:' + i + '">' + +d.slice( 8 ) + '</span>'; }
		} );
		return '<div class="zdp-line zdp-top" aria-hidden="true"><div class="zdp-lab"></div><div class="zdp-track">' + out + '</div></div>';
	}

	function cells( g, r, steps ) {
		var row = g.cells[ r.key ] || {}, st = g.stats[ r.key ] || {}, dense = g.spec.draw === 'density', most = 1, n = g.marks.length;
		if ( dense ) { Object.keys( row ).forEach( function ( d ) { most = Math.max( most, row[ d ][ 0 ] || 0 ); } ); }
		return '<div class="zdp-track">' + Object.keys( row ).map( function ( d ) {
			var c = row[ d ], keys = Object.keys( c );
			var say = cellWords( r.label, g.days[ d ], c );
			return '<button type="button" class="zdp-c n' + keys.length + ( +d === st.first && ! dense ? ' is-first' : '' ) + '" style="--i:' + d + '" data-r="' + esc( r.key ) + '" data-d="' + d + '" title="' + esc( say ) + '" aria-label="' + esc( say ) + '">'
				+ keys.map( function ( i ) { return dot( +i, n, steps, ( g.marks[ i ].now ? ' is-now' : '' ) + ( dense ? ' s' + Math.min( 4, Math.ceil( c[ i ] / most * 4 ) ) : '' ) ); } ).join( '' ) + '</button>';
		} ).join( '' ) + '</div>';
	}

	/** The wait from each step to the next: from the first dot of the one to the first dot of the other after it. */
	function waits( g, r ) {
		var row = g.cells[ r.key ] || {}, days = Object.keys( row ).map( Number ).sort( function ( a, b ) { return a - b; } ), end = g.days.length - 1, from = 0;
		var at = g.marks.map( function ( m, i ) {
			var d = days.filter( function ( x ) { return row[ x ][ i ] && x >= from; } )[ 0 ];
			if ( d !== undefined ) { from = d; }
			return d === undefined ? null : d;
		} );
		var out = '';
		at.forEach( function ( a, i ) {
			if ( a === null ) { return; }
			var b = null, j, words;
			for ( j = i + 1; j < at.length && b === null; j++ ) { b = at[ j ]; }
			if ( i < at.length - 1 && ( b === null || b > a ) ) {
				words = b === null
					? T( '%1$s: %2$s on %3$s, and nothing after it for %4$s days', r.label, g.marks[ i ].label, dayWords( g.days[ a ] ), num( end - a ) )
					: T( '%1$s: %2$s days from “%3$s” to “%4$s”', r.label, num( b - a ), g.marks[ i ].label, g.marks[ at.indexOf( b, i + 1 ) ].label );
				out += '<button type="button" class="zdp-wait' + ( b === null ? ' is-open' : '' ) + '" style="--i:' + a + ';--l:' + Math.max( 1, ( b === null ? end : b ) - a ) + '" data-r="' + esc( r.key ) + '" data-w="' + esc( words ) + '" title="' + esc( words ) + '" aria-label="' + esc( words ) + '"></button>';
			}
			words = r.label + ' · ' + dayWords( g.days[ a ] ) + ': ' + g.marks[ i ].label;
			out += '<button type="button" class="zdp-c n1" style="--i:' + a + '" data-r="' + esc( r.key ) + '" data-w="' + esc( words ) + '" title="' + esc( words ) + '" aria-label="' + esc( words ) + '">' + dot( i, at.length, true ) + '</button>';
		} );
		return '<div class="zdp-track">' + out + '</div>';
	}

	function legend( g, steps, spans ) {
		return '<ul class="zdp-legend">' + g.marks.map( function ( m, i ) {
			var off = m.state === 'withheld' || m.state === 'unread';
			return '<li' + ( off ? ' class="is-off"' : '' ) + '>' + dot( i, g.marks.length, steps ) + esc( m.label ) + ( off ? ' (' + H( 'not shown' ) + ')' : '' ) + '</li>';
		} ).join( '' ) + ( spans ? '<li><i class="zdp-key is-wait"></i>' + H( 'waiting' ) + '</li><li><i class="zdp-key is-wait is-open"></i>' + H( 'still waiting' ) + '</li>' : g.spec.draw === 'density' ? '' : '<li><i class="zdp-key is-first"></i>' + H( 'the first in these days' ) + '</li>' ) + '</ul>';
	}

	function away( saved ) {
		var k = kit(), at = turn;
		function go() {
			return ask( '/plots/' + saved.code + '/archive', {} ).then( function () { toast( T( 'Put away.' ) ); if ( at === turn ) { shelf( true ); } } );
		}
		if ( k && k.sheet ) {
			k.sheet( { title: T( 'Put this plot away?' ), body: '<p>' + H( '“%s” leaves everybody’s list. Nothing it shows is changed.', saved.title ) + '</p>', actions: [ { label: T( 'Keep it' ) }, { label: T( 'Put it away' ), kind: 'primary', onClick: go } ] } );
		} else if ( window.confirm( T( 'Put this plot away?' ) ) ) {
			go().catch( function ( e ) { tell( e.message ); } );
		}
	}

	/* ── start ── */

	/** The home draws the apps after this file has run, and says so with `zdz_widgets_rendered`, each time it draws them. */
	function start() {
		var el = document.getElementById( 'zdp-widget' );
		if ( ! el || el === root || ! cfg.rest ) { return; }
		root = el;
		view = el.querySelector( '.zdp-view' ) || el;
		var at = turn;
		( window.zdzWhenShown || function ( el, fn ) { fn(); } )( el, function () { if ( el === root && at === turn ) { shelf( false ); } } );   // not over a plot that a link opened
	}
	function mine( ev ) { return ev && ev.detail && ev.detail.appId === cfg.app; }

	start();
	document.addEventListener( 'zdz_widgets_rendered', start );
	document.addEventListener( 'DOMContentLoaded', start );
	document.addEventListener( 'zdz_app_focus', function ( ev ) { if ( mine( ev ) ) { page = true; } } );
	document.addEventListener( 'zdz_app_blur', function ( ev ) { if ( mine( ev ) ) { page = false; if ( view ) { stopMic(); shelf( false ); } } } );
	/** A link or a tile may name a plot: { code: 'DP-2026-0001' }. The card itself becomes the page, so the launch goes on. */
	document.addEventListener( 'zdz_app_launch', function ( ev ) {
		var code = mine( ev ) && ev.detail.options && ev.detail.options.code;
		if ( code && view ) { open( String( code ), '' ); }
	} );
}() );
