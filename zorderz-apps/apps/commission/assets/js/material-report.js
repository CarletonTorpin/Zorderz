/**
 * Commission settings, "What would change": each salesperson's material cost and commission without the material cost rules
 * and with them, over some months.
 *
 * One month of one person is asked for at a time, because each is a read of the billing system; the sums grow as the
 * answers come. A month that cannot be read is counted and left out, and the line under the button says so. The server
 * writes nothing for any of it.
 *
 * @package Zorderz\Commission
 */
( function () {
	'use strict';

	var MOST = 24;   // months in one go
	var cfg = window.zccReport || {}, words = cfg.words || {};
	var button = document.getElementById( 'zcc-mr-run' );
	if ( ! button ) { return; }

	function say( text ) {
		var given = arguments;
		document.getElementById( 'zcc-mr-status' ).textContent = String( text || '' ).replace( /%(?:(\d)\$)?s/g, function ( m, at ) { return given[ at ? +at : 1 ]; } );
	}
	function money( n ) { return window.ZDZ.ui.money( Number( n || 0 ) ); }

	/** The months from one "YYYY-MM" to another; none when they are not two months in order, or too many. */
	function months( from, to ) {
		var out = [], y = +from.slice( 0, 4 ), m = +from.slice( 5, 7 );
		if ( ! /^\d{4}-\d{2}$/.test( from ) || ! /^\d{4}-\d{2}$/.test( to ) || from > to ) { return out; }
		for ( var ym = from; ym <= to; ym = y + '-' + ( m < 10 ? '0' : '' ) + m ) {
			out.push( ym );
			if ( out.length > MOST ) { return []; }
			m++;
			if ( m > 12 ) { m = 1; y++; }
		}
		return out;
	}

	function draw( body, sums ) {
		body.textContent = '';
		( cfg.people || [] ).forEach( function ( p ) {
			var t = sums[ p.id ];
			if ( ! t ) { return; }
			// Cents, so that adding many months leaves no crumbs behind the decimal point.
			var change = ( Math.round( t.after.commission * 100 ) - Math.round( t.before.commission * 100 ) ) / 100, tr = document.createElement( 'tr' );
			[ p.name, t.before.invoices, money( t.before.cogs ), money( t.after.cogs ), money( t.before.commission ), money( t.after.commission ), ( change > 0 ? '+' : '' ) + money( change ) ].forEach( function ( v ) {
				var td = document.createElement( 'td' );
				td.textContent = String( v );
				tr.appendChild( td );
			} );
			body.appendChild( tr );
		} );
	}

	button.addEventListener( 'click', function () {
		var list = months( document.getElementById( 'zcc-mr-from' ).value, document.getElementById( 'zcc-mr-to' ).value );
		var table = document.getElementById( 'zcc-mr-table' ), body = table.querySelector( 'tbody' ), jobs = [], sums = {}, failed = 0, at = 0;
		if ( ! list.length ) { say( words.bad ); return; }
		if ( ! ( cfg.people || [] ).length ) { say( words.nobody ); return; }
		cfg.people.forEach( function ( p ) { list.forEach( function ( ym ) { jobs.push( { p: p, ym: ym } ); } ); } );
		button.disabled = true;
		table.hidden = false;
		body.textContent = '';
		( function next() {
			if ( at >= jobs.length ) {
				button.disabled = false;
				say( failed ? words.failed : words.done, failed );
				return;
			}
			var j = jobs[ at++ ];
			say( words.reading, j.p.name, j.ym, at, jobs.length );
			var url = cfg.url + ( cfg.url.indexOf( '?' ) === -1 ? '?' : '&' ) + 'user_id=' + encodeURIComponent( j.p.id ) + '&month=' + encodeURIComponent( j.ym );
			window.ZDZ.ui.request( url, { headers: { 'X-WP-Nonce': cfg.nonce || '' }, timeout: 120000 } ).then( function ( d ) {
				if ( ! d || ! d.ok ) { failed++; return; }
				var t = sums[ j.p.id ] = sums[ j.p.id ] || { before: { commission: 0, cogs: 0, invoices: 0 }, after: { commission: 0, cogs: 0, invoices: 0 } };
				[ 'before', 'after' ].forEach( function ( k ) { [ 'commission', 'cogs', 'invoices' ].forEach( function ( f ) { t[ k ][ f ] += Number( d[ k ][ f ] ) || 0; } ); } );
				draw( body, sums );
			}, function () { failed++; } ).then( next );
		}() );
	} );
}() );
