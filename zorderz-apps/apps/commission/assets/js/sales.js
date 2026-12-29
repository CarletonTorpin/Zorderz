/**
 * Commission on the page: "What was sold", for whoever may see everybody's commission (ZCC_Sales).
 *
 * The server counts and adds up; nothing is added up here. An answer can be read three ways without asking again: invoice by
 * invoice with a column for each kind of goods, or the totals by kind or by brand; and in pieces or in money. An invoice opens
 * to everything that is on it, and its number to the invoice itself.
 *
 *   - Only the newest question is answered: a slow answer to an earlier one is dropped, and so is one for a file.
 *   - The file is made by the server from the billing system as it is at that moment, for the days that are shown.
 *
 * It is built with the pieces of widget.js (window.zccPage), which is loaded before it.
 *
 * @package Zorderz\Commission
 */
( function () {
	'use strict';

	var page = window.zccPage;
	if ( ! page ) { return; }
	var T = page.T, el = page.el, button = page.button, money = page.money, number = page.number, have = page.have;
	var postcode = ( window.zccSales || {} ).postcode || '';

	/** Pieces, or money; a dash for none. */
	function value( cell, way ) {
		var v = cell ? cell[ way === 'money' ? 1 : 0 ] : 0;
		return v ? ( way === 'money' ? money( v ) : number( v ) ) : '–';
	}

	/** Two or three buttons of which one is on. choices: [ key, words ] each. */
	function choice( label, choices, now, pick ) {
		var box = el( 'div', 'zcc-choice' );
		box.setAttribute( 'role', 'group' );
		box.setAttribute( 'aria-label', label );
		choices.forEach( function ( c ) {
			var b = button( 'zdz-btn zdz-btn--sm ' + ( c[ 0 ] === now ? 'zdz-btn--primary' : 'zdz-btn--secondary' ), c[ 1 ], function () { pick( c[ 0 ] ); } );
			b.setAttribute( 'aria-pressed', c[ 0 ] === now ? 'true' : 'false' );
			box.appendChild( b );
		} );
		return box;
	}

	function cell( row, tag, cls, text, label ) {
		var c = el( tag, cls, text );
		if ( label ) { c.setAttribute( 'data-label', label ); }
		row.appendChild( c );
		return c;
	}

	/** The words for whose sale it is. */
	function whose( r ) {
		return ! r.nobody ? r.who : ( r.who ? T( 'Nobody: the code %s is not known', r.who ) : T( 'Nobody' ) );
	}

	/* ── invoice by invoice ──────────────────────────────────────────────────────────────────────────────────────── */

	/** What is on one invoice, under its row. */
	function open( r, columns, o ) {
		var tr = el( 'tr', 'zcc-sales-more' ), td = cell( tr, 'td' );
		td.setAttribute( 'colspan', String( columns ) );
		td.appendChild( el( 'div', 'zcc-small', [ r.status === 'partial' ? T( 'Partly paid' ) : T( 'Paid' ), whose( r ) ].filter( have ).join( ' · ' ) ) );
		var list = el( 'table', 'zcc-pay-table' ), head = el( 'tr' );
		[ T( 'Item' ), T( 'Pieces' ), T( 'Billed' ) ].forEach( function ( h, i ) { cell( head, 'th', i ? 'zcc-num' : '', h ); } );
		list.appendChild( head );
		( r.rows || [] ).forEach( function ( x ) {
			var row = el( 'tr' ), name = cell( row, 'td', '', x.label );
			if ( x.brand ) { name.appendChild( el( 'span', 'zcc-small', ' · ' + x.brand ) ); }
			cell( row, 'td', 'zcc-num', x.pieces ? number( x.pieces ) : '–' );
			cell( row, 'td', 'zcc-num', money( x.sum ) );
			list.appendChild( row );
		} );
		td.appendChild( list );
		td.appendChild( o.place );
		return tr;
	}

	function invoices( d, state, again ) {
		var kinds = d.kinds || [], columns = 5 + ( postcode ? 1 : 0 ) + kinds.length;
		var rows = ( d.invoices || [] ).filter( function ( r ) { return ! state.nobody || r.nobody; } );
		var box = el( 'div', 'zcc-sales-scroll' ), t = el( 'table', 'zcc-sales-table' ), head = el( 'tr' ), body = el( 'tbody' ), top = el( 'thead' );
		box.setAttribute( 'tabindex', '0' );   // wider than the page with many kinds: it can be moved with the keys then
		box.setAttribute( 'role', 'region' );
		box.setAttribute( 'aria-label', T( 'Invoice by invoice' ) );
		[ T( 'Invoice' ), T( 'Date' ), T( 'Customer' ) ].concat( postcode ? [ postcode ] : [] ).concat( [ T( 'Sold by' ) ] ).forEach( function ( h ) { cell( head, 'th', '', h ).setAttribute( 'scope', 'col' ); } );
		kinds.forEach( function ( k ) { cell( head, 'th', 'zcc-num', k.label ).setAttribute( 'scope', 'col' ); } );
		cell( head, 'th', 'zcc-num', T( 'Billed' ) ).setAttribute( 'scope', 'col' );
		top.appendChild( head );
		t.appendChild( top );
		var list = { open: null };
		rows.forEach( function ( r ) {
			var tr = el( 'tr', 'zcc-sales-row' + ( r.nobody ? ' is-nobody' : '' ) ), first = cell( tr, 'td', 'zcc-sales-number' ), more = null;
			var o = page.opener( r.number, 'sales', 0, list );
			var toggle = button( 'zcc-sales-toggle', '', function () {
				if ( more ) {
					if ( list.open && list.open.button === o.button ) { list.open.close(); }
					body.removeChild( more );
					more = null;
				} else {
					more = open( r, columns, o );
					body.insertBefore( more, tr.nextSibling );
				}
				toggle.setAttribute( 'aria-expanded', more ? 'true' : 'false' );
			} );
			toggle.setAttribute( 'aria-expanded', 'false' );
			toggle.setAttribute( 'aria-label', T( 'What is on invoice %s', r.number ) );
			o.button.addEventListener( 'click', function () { if ( ! more ) { toggle.click(); } } );   // the invoice opens inside the opened row
			first.appendChild( toggle );
			first.appendChild( o.button );
			cell( tr, 'td', 'zcc-sales-date', r.date ? page.day( r.date ) : '', r.date_is === 'paid' ? '' : T( 'Dated' ) );
			cell( tr, 'td', 'zcc-sales-customer', r.customer );
			if ( postcode ) { cell( tr, 'td', 'zcc-sales-postcode', r.postcode ); }
			cell( tr, 'td', 'zcc-sales-who', whose( r ) );
			kinds.forEach( function ( k ) {
				var c = ( r.kinds || {} )[ k.key ];
				cell( tr, 'td', 'zcc-num zcc-sales-kind' + ( c && c[ state.way === 'money' ? 1 : 0 ] ? '' : ' is-none' ), value( c, state.way ), k.label );
			} );
			cell( tr, 'td', 'zcc-num zcc-sales-sum', money( r.sum ) );
			body.appendChild( tr );
		} );
		t.appendChild( body );
		if ( ! state.nobody ) {
			var foot = el( 'tfoot' ), sum = el( 'tr' );
			cell( sum, 'th', '', T( 'Total' ) ).setAttribute( 'colspan', String( columns - kinds.length - 1 ) );
			( d.by_kind || [] ).forEach( function ( k ) { cell( sum, 'td', 'zcc-num zcc-sales-kind' + ( value( [ k.pieces, k.sum ], state.way ) === '–' ? ' is-none' : '' ), value( [ k.pieces, k.sum ], state.way ), k.label ); } );
			cell( sum, 'td', 'zcc-num zcc-sales-sum', money( d.total.sum ) );
			foot.appendChild( sum );
			t.appendChild( foot );
		}
		box.appendChild( t );
		if ( state.nobody ) { box.insertBefore( button( 'zdz-btn zdz-btn--quiet zdz-btn--sm', T( 'Show every invoice' ), function () { state.nobody = false; again(); } ), t ); }
		return box;
	}

	/* ── the totals ──────────────────────────────────────────────────────────────────────────────────────────────── */

	function totals( groups ) {
		var t = el( 'table', 'zcc-pay-table zcc-sales-totals' ), row = function ( cells, tag, cls ) {
			var tr = el( 'tr', cls || '' );
			cells.forEach( function ( c, i ) { cell( tr, tag, i ? 'zcc-num' : '', c ); } );
			t.appendChild( tr );
		};
		row( [ '', T( 'Pieces' ), T( 'Billed' ), T( 'Invoices' ) ], 'th' );
		( groups || [] ).forEach( function ( g ) {
			row( [ g.label, g.pieces ? number( g.pieces ) : '–', money( g.sum ), number( g.jobs ) ], 'td', 'is-total' );
			( g.items || [] ).forEach( function ( i ) { row( [ i.label, i.pieces ? number( i.pieces ) : '–', money( i.sum ), number( i.jobs ) ], 'td', 'is-part' ); } );
		} );
		return t;
	}

	function lookAt( look ) {
		var box = el( 'div', 'zcc-flags' ), list = { open: null }, shown = look.lines || [];
		shown.forEach( function ( l ) {
			var row = el( 'div', 'zcc-flag is-soft' ), head = el( 'div', 'zcc-flag-head' ), o = page.opener( l.number, 'sales', 0, list );
			head.appendChild( o.button );
			head.appendChild( el( 'span', '', l.text ) );
			row.appendChild( head );
			row.appendChild( el( 'div', 'zcc-small', l.why ) );
			row.appendChild( o.place );
			box.appendChild( row );
		} );
		if ( look.count > shown.length ) { box.appendChild( el( 'p', 'zcc-note', T( 'These are the first %s.', shown.length ) ) ); }
		return page.fold( 'zcc-look', T( 'Lines that count no piece: %s', look.count ), box );
	}

	/** Give the browser a file to save. */
	function save( name, text ) {
		var url = window.URL.createObjectURL( new window.Blob( [ text ], { type: 'text/csv;charset=utf-8' } ) ), a = el( 'a' );
		a.href = url;
		a.setAttribute( 'download', name );
		document.body.appendChild( a );
		a.click();
		document.body.removeChild( a );
		setTimeout( function () { window.URL.revokeObjectURL( url ); }, 60000 );
	}

	/* ── the section ─────────────────────────────────────────────────────────────────────────────────────────────── */

	function wire( widget ) {
		var section = widget.querySelector( '.zcc-sales' );
		if ( ! section || section.zcc ) { return; }
		section.zcc = true;
		var q = function ( c ) { return section.querySelector( c ); };
		var from = q( '.zcc-sales-from' ), to = q( '.zcc-sales-to' ), run = q( '.zcc-sales-run' ), box = q( '.zcc-sales-result' );
		var today = widget.getAttribute( 'data-today' ), asked = 0;
		var state = { view: 'invoice', way: 'pieces', nobody: false };

		function note( text ) {
			box.textContent = '';
			box.appendChild( el( 'p', 'zcc-note', text ) );
		}

		function draw( d ) {
			var again = function () { draw( d ); };
			box.textContent = '';
			var line = el( 'div', 'zcc-for' );
			line.appendChild( el( 'strong', '', T( '%1$s to %2$s', page.day( d.date_start ), page.day( d.date_end ) ) ) );
			box.appendChild( line );
			if ( ! d.total || ! d.total.invoices ) {
				box.appendChild( el( 'p', 'zcc-note', T( 'No invoice was paid on these days.' ) ) );
				return;
			}
			box.appendChild( el( 'div', 'zcc-figure', money( d.total.sum ) ) );
			box.appendChild( el( 'div', 'zcc-small', T( 'Billed before tax. Invoices: %1$s, pieces: %2$s.', number( d.total.invoices ), number( d.total.pieces ) ) ) );
			if ( d.nobody.invoices ) {
				var w = el( 'div', 'zcc-warn', T( 'Nobody is named as the salesperson of %1$s of them, %2$s in all.', number( d.nobody.invoices ), money( d.nobody.sum ) ) + ' ' );
				w.appendChild( button( 'zcc-inv-num', T( 'Show only these' ), function () { state.view = 'invoice'; state.nobody = true; again(); } ) );
				box.appendChild( w );
			}
			var bar = el( 'div', 'zcc-sales-bar' ), csv;
			bar.appendChild( choice( T( 'How to read it' ), [ [ 'invoice', T( 'Invoice by invoice' ) ], [ 'kind', T( 'By kind' ) ], [ 'brand', T( 'By brand' ) ] ], state.view, function ( v ) { state.view = v; again(); } ) );
			if ( state.view === 'invoice' ) {
				bar.appendChild( choice( T( 'Pieces or money' ), [ [ 'pieces', T( 'Pieces' ) ], [ 'money', T( 'Money' ) ] ], state.way, function ( v ) { state.way = v; again(); } ) );
			}
			csv = button( 'zdz-btn zdz-btn--secondary zdz-btn--sm', T( 'Save as CSV' ), function () {
				var mine = asked;
				page.ui().busy( csv, function () {
					return page.ask( 'sales', { date_start: d.date_start, date_end: d.date_end, format: 'csv' } ).then( function ( r ) {
						if ( mine === asked && r && r.csv ) { save( r.name, r.csv ); }
					}, function ( e ) { page.ui().toast( page.why( e ), { kind: 'error' } ); } );
				} );
			} );
			bar.appendChild( csv );
			box.appendChild( bar );
			box.appendChild( state.view === 'invoice' ? invoices( d, state, again ) : totals( state.view === 'kind' ? d.by_kind : d.by_brand ) );
			if ( d.look && d.look.count ) { box.appendChild( lookAt( d.look ) ); }
		}

		function go() {
			var mine = ++asked;
			if ( ! from.value || ! to.value ) { note( T( 'Choose both days first.' ) ); return; }
			page.ui().loading( box, T( 'Reading the invoices…' ) );
			page.ask( 'sales', { date_start: from.value, date_end: to.value } ).then( function ( d ) {
				if ( mine !== asked ) { return; }   // something newer was asked for
				state.nobody = false;
				draw( d || {} );
			}, function ( e ) {
				if ( mine !== asked ) { return; }
				note( page.why( e ) );
				box.lastChild.setAttribute( 'role', 'alert' );
			} );
		}

		run.addEventListener( 'click', go );
		Array.prototype.forEach.call( section.querySelectorAll( '.zcc-sales-month' ), function ( b ) {
			b.addEventListener( 'click', function () {
				var y = +today.slice( 0, 4 ), m = +today.slice( 5, 7 ) - 1 + ( +b.getAttribute( 'data-month' ) );
				from.value = new Date( Date.UTC( y, m, 1 ) ).toISOString().slice( 0, 10 );
				to.value = b.getAttribute( 'data-month' ) === '0' ? today : new Date( Date.UTC( y, m + 1, 0 ) ).toISOString().slice( 0, 10 );
				go();
			} );
		} );
	}

	function init() {
		page.widgets( wire );
		[ 'zdz_app_launch', 'zdz_app_focus', 'zdz_widgets_rendered' ].forEach( function ( ev ) { document.addEventListener( ev, function () { page.widgets( wire ); } ); } );
	}
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
