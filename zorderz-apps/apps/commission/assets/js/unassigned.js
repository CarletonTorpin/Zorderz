/**
 * Commission settings, "Find sales without a salesperson": the paid invoices of any days that nobody is named for, each with
 * the person it may belong to chosen in advance, and a button that gives it to whoever is chosen.
 *
 * A sale is given one at a time, in place, and can be taken back from its row. Two answers never land on another row, and only
 * the newest search is drawn.
 *
 * @package Zorderz\Commission
 */
( function () {
	'use strict';

	var cfg = window.zccUnassigned || {}, W = cfg.words || {}, people = cfg.people || {};
	var run = document.getElementById( 'zcc-un-run' ), status = document.getElementById( 'zcc-un-status' ), box = document.getElementById( 'zcc-un-list' );
	if ( ! run || ! status || ! box ) { return; }
	var asked = 0;

	function say( text ) {
		var given = arguments;
		return String( text || '' ).replace( /%(?:(\d)\$)?s/g, function ( m, at ) { return given[ at ? +at : 1 ]; } );
	}
	function el( tag, cls, text ) {
		var e = document.createElement( tag );
		if ( cls ) { e.className = cls; }
		if ( text !== undefined && text !== null ) { e.textContent = String( text ); }
		return e;
	}
	function request( path, body ) {
		var o = { headers: { 'X-WP-Nonce': cfg.nonce || '' }, timeout: 120000 };
		if ( body ) {
			o.method = 'POST';
			o.headers[ 'Content-Type' ] = 'application/json';
			o.body = JSON.stringify( body );
		}
		return window.ZDZ.ui.request( cfg.url + path, o );
	}

	/** One sale: who it may belong to, and the button. */
	function row( r ) {
		var tr = el( 'tr' );
		[ [ W.invoice, r.number ], [ W.customer, r.customer ], [ W.date, window.ZDZ.ui.ymd( r.date ) ], [ W.amount, window.ZDZ.ui.money( Number( r.amount || 0 ) ) ], [ W.why, r.why ] ].forEach( function ( c ) {
			var td = el( 'td', '', c[ 1 ] );
			td.setAttribute( 'data-label', c[ 0 ] );
			if ( c[ 0 ] !== W.customer && c[ 0 ] !== W.why ) { td.className = 'zcc-short'; }
			tr.appendChild( td );
		} );
		if ( r.hint ) {
			tr.lastChild.appendChild( el( 'br' ) );
			tr.lastChild.appendChild( el( 'strong', '', r.hint ) );
		}
		var act = el( 'td', 'zcc-act' ), pick = el( 'select' ), give = el( 'button', 'button button-primary', W.give ), said = el( 'span', 'zcc-said' ), back = el( 'button', 'button', W.back );
		pick.setAttribute( 'aria-label', W.whose );
		pick.appendChild( el( 'option', '', W.whose ) ).setAttribute( 'value', '' );
		Object.keys( people ).forEach( function ( code ) {
			var o = pick.appendChild( el( 'option', '', people[ code ] + ( code.charAt( 0 ) === '#' ? '' : ' (' + code + ')' ) ) );   // two people with one code go by "#" and their number
			o.setAttribute( 'value', code );
		} );
		pick.value = Object.prototype.hasOwnProperty.call( people, r.code ) ? r.code : '';
		give.type = back.type = 'button';
		back.hidden = true;
		said.setAttribute( 'role', 'status' );

		function send( body, after ) {
			give.disabled = back.disabled = pick.disabled = true;
			said.textContent = '';
			request( 'rep-override', body ).then( function ( d ) {
				give.disabled = back.disabled = pick.disabled = false;
				if ( d && d.ok ) { after( d ); } else { said.textContent = ( d && ( d.error || d.message ) ) || W.failed; }
			}, function ( e ) {
				give.disabled = back.disabled = pick.disabled = false;
				said.textContent = ( e && e.message ) || W.failed;
			} );
		}
		function given( is, text ) {
			give.hidden = pick.hidden = is;
			back.hidden = ! is;
			said.textContent = text;
		}
		give.addEventListener( 'click', function () {
			var code = pick.value;
			if ( ! code ) { pick.focus(); return; }
			send( { invoice_id: r.invoice_id, rep_code: code, note: r.number, codes: r.codes || [], month: String( r.date || '' ).slice( 0, 7 ) }, function ( d ) { given( true, d.message || say( W.given, people[ code ] ) ); } );
		} );
		back.addEventListener( 'click', function () {
			send( { invoice_id: r.invoice_id, take_back: true }, function () { given( false, W.taken ); } );
		} );
		[ pick, give, said, back ].forEach( function ( e ) { act.appendChild( e ); } );
		tr.appendChild( act );
		return tr;
	}

	run.addEventListener( 'click', function () {
		var from = document.getElementById( 'zcc-un-from' ).value, to = document.getElementById( 'zcc-un-to' ).value, mine = ++asked;
		box.textContent = '';
		if ( ! from || ! to || from > to ) { status.textContent = W.dates; return; }
		status.textContent = W.loading;
		run.disabled = true;
		request( 'unassigned' + ( cfg.url.indexOf( '?' ) === -1 ? '?' : '&' ) + 'date_start=' + encodeURIComponent( from ) + '&date_end=' + encodeURIComponent( to ) ).then( function ( d ) {
			if ( mine !== asked ) { return; }
			run.disabled = false;
			var list = ( d && d.invoices ) || [];
			status.textContent = list.length ? say( W.found, list.length, d.read ) : say( W.none, ( d && d.read ) || 0 );
			if ( ! list.length ) { return; }
			if ( ! Object.keys( people ).length ) { box.appendChild( el( 'p', '', W.nobody ) ); }
			var t = el( 'table', 'widefat striped zcc-table' ), head = el( 'tr' ), top = el( 'thead' ), body = el( 'tbody' );
			[ W.invoice, W.customer, W.date, W.amount, W.why, W.whose ].forEach( function ( h ) { head.appendChild( el( 'th', '', h ) ); } );
			top.appendChild( head );
			t.appendChild( top );
			list.forEach( function ( r ) { body.appendChild( row( r ) ); } );
			t.appendChild( body );
			box.appendChild( t );
		}, function ( e ) {
			if ( mine !== asked ) { return; }
			run.disabled = false;
			status.textContent = ( e && e.message ) || W.failed;
		} );
	} );
}() );
