/**
 * Commission on the page: a person's statement for any days, and the pay sheet of somebody paid by the piece.
 *
 * The server works everything out and decides who may see what: a figure that is not in its answer is not on the page, and
 * nothing is added up here. Text from an invoice is always set as text, never as markup.
 *
 *   - Opening the app shows one's own figure for this month, unless it was opened for somebody ("Open in Commission").
 *   - "This month" and "Last month" answer at once. Under "Another month or person" the choices are made first, and
 *     Calculate answers. When a choice changes while an answer stands, a line says that the answer is not for it.
 *   - Only the newest question is answered on the page: a slow answer to an earlier one is dropped.
 *   - An invoice number is a button. The invoice opens under its row, read from the billing system at that moment, with
 *     what Commission holds of it; one at a time in a list.
 *   - Whoever pays sees what is locked, may lock a month that has ended, and reads what a person has to look at.
 *
 * The section "What was sold" under it is sales.js's, which builds with the same pieces: window.zccPage.
 *
 * T( 'a sentence' ) says it in the site's language where the site has one (window.zccWords, from ZCC_Script_Words).
 *
 * @package Zorderz\Commission
 */
( function () {
	'use strict';

	var cfg = window.zccCfg || {};
	var WAIT_MS = 90000;   // a year of invoices is many pages of the billing system

	/** A sentence in the site's language, its blanks filled in: %s, or %1$s and %2$s. */
	function T( text ) {
		var own = ( window.zccWords || {} )[ text ], given = arguments, n = 0;
		return ( typeof own === 'string' && own !== '' ? own : text ).replace( /%(?:(\d)\$)?s/g, function ( m, at ) {
			var v = given[ at ? +at : ++n ];
			return v === null || v === undefined ? '' : String( v );
		} );
	}

	function ui() { return ( window.ZDZ && window.ZDZ.ui ) || {}; }
	function money( n ) { return ui().money( Number( n || 0 ) ); }
	function number( n ) { return ui().typedNumber( String( n === null || n === undefined ? 0 : n ) ); }
	function day( v ) { return ui().ymd( v ); }
	function have( v ) { return v !== null && v !== undefined && v !== ''; }

	function el( tag, cls, text ) {
		var e = document.createElement( tag );
		if ( cls ) { e.className = cls; }
		if ( text !== undefined && text !== null ) { e.textContent = String( text ); }
		return e;
	}
	function button( cls, text, press ) {
		var b = el( 'button', cls, text );
		b.type = 'button';
		b.addEventListener( 'click', press );
		return b;
	}
	/** Something that opens: a summary line, and what is under it. */
	function fold( cls, label, body ) {
		var d = el( 'details', 'zcc-fold ' + cls );
		d.appendChild( el( 'summary', '', label ) );
		if ( body ) { d.appendChild( body ); }
		return d;
	}

	/** Ask the app's own address. GET takes `params` in the address, POST in the body. A failure rejects with { message }. */
	function ask( path, params, method ) {
		var url = cfg.restUrl + path, o = { headers: { 'X-WP-Nonce': cfg.nonce || '' }, method: method || 'GET', timeout: WAIT_MS };
		if ( o.method === 'GET' ) {
			var q = Object.keys( params || {} ).map( function ( k ) { return encodeURIComponent( k ) + '=' + encodeURIComponent( params[ k ] ); } ).join( '&' );
			url += q ? ( url.indexOf( '?' ) === -1 ? '?' : '&' ) + q : '';
		} else {
			o.headers[ 'Content-Type' ] = 'application/json';
			o.body = JSON.stringify( params || {} );
		}
		return ui().request( url, o );
	}
	function why( e ) { return ( e && e.message ) || T( 'That could not be loaded just now. Try again in a minute.' ); }

	/* ── one invoice, under its row ──────────────────────────────────────────────────────────────────────────────── */

	/**
	 * The button for an invoice, and the place it opens in: { button, place }. `list` holds what is open in one list, so
	 * that opening another closes it.
	 */
	function opener( number, where, target, list ) {
		var place = el( 'div', 'zcc-inv-sheet' );
		var b = button( 'zcc-inv-num', '#' + number, function () {
			if ( list.open && list.open.button === b ) { list.open.close(); return; }
			if ( list.open ) { list.open.close(); }
			var here = { button: b, close: function () {
				place.textContent = '';
				b.setAttribute( 'aria-expanded', 'false' );
				if ( list.open === here ) { list.open = null; }
			} };
			list.open = here;
			b.setAttribute( 'aria-expanded', 'true' );
			place.appendChild( ui().paperGhost( T( 'Opening invoice %s…', number ) ) );
			ask( 'invoice', { number: number, where: where, target: target || 0 } ).then( function ( d ) {
				if ( list.open === here ) { drawInvoice( place, d || {}, number, where, target, here ); }
			}, function ( e ) {
				if ( list.open === here ) { drawInvoice( place, { message: why( e ) }, number, where, target, here ); }
			} );
		} );
		b.setAttribute( 'aria-expanded', 'false' );
		b.setAttribute( 'aria-label', T( 'Open invoice %s here', number ) );
		return { button: b, place: place };
	}

	function drawInvoice( place, d, number, where, target, here ) {
		place.textContent = '';
		if ( d.ok ) {
			var opts = { label: T( 'Invoice %s', number ) };
			if ( d.can_share ) {
				opts.copy = function () {
					return ask( 'invoice-link', { number: number, where: where, target: target || 0 }, 'POST' ).then( function ( r ) {
						if ( r && r.ok && r.link ) { return r.link; }
						throw { text: ( r && r.message ) || '' };
					} );
				};
			}
			var doc = d.doc || {};
			doc.kind = 'invoice';
			place.appendChild( ui().paper( doc, opts ) );
		} else {
			place.appendChild( el( 'p', 'zcc-note', d.message || T( 'That could not be loaded just now. Try again in a minute.' ) ) );
		}
		if ( d.strip ) { place.appendChild( strip( d.strip ) ); }
		place.appendChild( button( 'zdz-btn zdz-btn--quiet zdz-btn--sm zcc-close', T( 'Close' ), function () {
			here.close();
			if ( here.button.focus ) { here.button.focus(); }
		} ) );
	}

	/** What Commission holds of an invoice, for under its sheet: a row for each part of it. */
	function strip( s ) {
		var box = el( 'div', 'zcc-strip' );
		box.appendChild( el( 'div', 'zcc-strip-title', T( 'In Commission' ) ) );
		( s.rows || [] ).forEach( function ( r ) {
			box.appendChild( el( 'div', 'zcc-strip-month', r.month + ( 'locked' in r ? ' · ' + ( r.locked ? T( 'Locked' ) : T( 'Not locked yet' ) ) : '' ) ) );
			box.appendChild( figures( r ) );
			if ( r.part ) { box.appendChild( el( 'div', 'zcc-small', r.part ) ); }
			if ( r.shared ) { box.appendChild( shared( r.shared ) ); }
			if ( r.shares_lost ) { box.appendChild( el( 'div', 'zcc-small', r.shares_lost ) ); }
			if ( ( r.lines || [] ).length ) { box.appendChild( lines( r.lines ) ); }
		} );
		return box;
	}

	/* ── the statement ───────────────────────────────────────────────────────────────────────────────────────────── */

	/** Billed, costs, what is left, and the commission: those that are in the answer. */
	function figures( r ) {
		var box = el( 'div', 'zcc-figs' );
		[ [ 'billed', T( 'Billed' ) ], [ 'costs', T( 'Costs' ) ], [ 'net', T( 'Left after costs' ) ], [ 'commission', T( 'Commission' ) ] ].forEach( function ( f ) {
			if ( ! have( r[ f[ 0 ] ] ) ) { return; }
			var one = el( 'div', 'zcc-fig zcc-fig-' + f[ 0 ] );
			one.appendChild( el( 'span', 'zcc-fig-name', f[ 1 ] ) );
			one.appendChild( el( 'span', 'zcc-fig-sum', money( r[ f[ 0 ] ] ) ) );
			box.appendChild( one );
		} );
		return box;
	}

	function lines( list ) {
		var box = el( 'div', 'zcc-lines' );
		list.forEach( function ( l ) {
			var row = el( 'div', 'zcc-line' );
			row.appendChild( el( 'span', 'zcc-line-text', l.text ) );
			row.appendChild( el( 'span', 'zcc-line-sum', money( l.amount ) ) );
			if ( ! l.counts ) {
				row.appendChild( el( 'span', 'zcc-small zcc-line-cost', T( 'Does not count' ) ) );
			} else if ( have( l.cost ) ) {
				row.appendChild( el( 'span', 'zcc-small zcc-line-cost', T( 'Cost %s', money( l.cost ) ) ) );
			}
			if ( ( l.how || [] ).length ) {
				var steps = el( 'ol', 'zcc-steps' );
				l.how.forEach( function ( s ) { steps.appendChild( el( 'li', '', s ) ); } );
				row.appendChild( fold( 'zcc-how', T( 'How' ), steps ) );
			}
			box.appendChild( row );
		} );
		return fold( 'zcc-lines-fold', T( 'Lines (%s)', list.length ), box );
	}

	function shared( s ) {
		var box = el( 'div', 'zcc-shared' );
		box.appendChild( el( 'div', 'zcc-small', have( s.pool )
			? ( s.rate ? T( 'Shared sale (%1$s): %2$s at %3$s, divided', s.codes, money( s.pool ), s.rate ) : T( 'Shared sale (%1$s): %2$s, divided', s.codes, money( s.pool ) ) )
			: T( 'Shared sale (%s): each at their own rate', s.codes ) ) );
		( s.shares || [] ).forEach( function ( x ) {
			var row = el( 'div', 'zcc-share' + ( x.own ? ' is-own' : '' ) );
			row.appendChild( el( 'span', '', x.name + ( x.code && x.code !== x.name ? ' (' + x.code + ')' : '' ) + ' · ' + x.label ) );
			row.appendChild( el( 'span', 'zcc-num', have( x.amount ) ? money( x.amount ) : T( 'by their tiers' ) ) );
			box.appendChild( row );
		} );
		return box;
	}

	function invoice( r, target, list ) {
		var box = el( 'div', 'zcc-inv' );
		var head = el( 'div', 'zcc-inv-head' );
		var o = opener( r.number, 'commission', target, list );
		head.appendChild( o.button );
		head.appendChild( el( 'span', 'zcc-inv-who', [ r.customer, r.place ].filter( have ).join( ' · ' ) ) );
		box.appendChild( head );
		var tags = el( 'div', 'zcc-tags' );
		if ( r.status === 'paid' ) { tags.appendChild( el( 'span', 'zcc-tag is-paid', T( 'Paid' ) ) ); }
		if ( r.status === 'partial' ) { tags.appendChild( el( 'span', 'zcc-tag is-part', T( 'Partly paid' ) ) ); }
		if ( 'locked' in r ) { tags.appendChild( el( 'span', 'zcc-tag', r.locked ? T( 'Locked' ) : T( 'Not locked yet' ) ) ); }
		if ( r.date ) { tags.appendChild( el( 'span', 'zcc-small', r.date_is === 'paid' ? T( 'Paid on %s', day( r.date ) ) : T( 'Dated %s', day( r.date ) ) ) ); }
		box.appendChild( tags );
		box.appendChild( figures( r ) );
		if ( r.part ) { box.appendChild( el( 'div', 'zcc-small', r.part ) ); }
		if ( r.full ) {
			box.appendChild( el( 'div', 'zcc-small', have( r.full.commission )
				? T( 'The whole invoice: %1$s billed, %2$s of costs, %3$s of commission.', money( r.full.billed ), money( r.full.costs ), money( r.full.commission ) )
				: T( 'The whole invoice: %1$s billed, %2$s of costs.', money( r.full.billed ), money( r.full.costs ) ) ) );
		}
		if ( r.least ) { box.appendChild( el( 'div', 'zcc-small', r.least ) ); }
		if ( r.shared ) { box.appendChild( shared( r.shared ) ); }
		if ( r.shares_lost ) { box.appendChild( el( 'div', 'zcc-small', r.shares_lost ) ); }
		if ( r.card_fee > 0 ) { box.appendChild( el( 'div', 'zcc-small', T( 'Card fee, left out: %s', money( r.card_fee ) ) ) ); }
		if ( r.discount > 0 ) { box.appendChild( el( 'div', 'zcc-small', T( 'Discount, taken off: %s', money( r.discount ) ) ) ); }
		if ( have( r.owed ) ) {
			box.appendChild( el( 'div', 'zcc-small', r.part ? T( 'Still owed by the customer: %s.', money( r.owed ) ) : T( 'Still owed by the customer: %s. The commission is on the whole invoice.', money( r.owed ) ) ) );
		}
		if ( ( r.lines || [] ).length ) { box.appendChild( lines( r.lines ) ); }
		box.appendChild( o.place );
		return box;
	}

	/** Rows of a name and a figure; one without a figure is left out. */
	function table( rows ) {
		var box = el( 'div', 'zcc-sums' );
		rows.forEach( function ( r ) {
			if ( ! have( r[ 1 ] ) ) { return; }
			var row = el( 'div', 'zcc-sum' + ( r[ 2 ] ? ' is-total' : '' ) );
			row.appendChild( el( 'span', '', r[ 0 ] ) );
			row.appendChild( el( 'span', 'zcc-num', r[ 1 ] ) );
			box.appendChild( row );
		} );
		return box;
	}

	function summary( s ) {
		var m = s.sums || {}, cash = function ( v, always ) { return have( v ) && ( always || Number( v ) ) ? money( v ) : null; };
		return table( [
			[ T( 'Invoices' ), number( s.count ) ],
			[ T( 'Billed' ), cash( m.billed, true ) ],
			[ T( 'Discounts, taken off' ), cash( m.discount ) ],
			[ T( 'Card fees, left out' ), cash( m.card_fees ) ],
			[ T( 'Costs' ), cash( m.costs, true ) ],
			[ T( 'Left after costs' ), cash( m.net, true ) ],
			[ T( 'Rate' ), s.rate ],
			[ T( 'Earns on' ), s.rate ? s.earns_on : '' ],
			[ T( 'Commission' ), cash( m.commission, true ), true ],
			[ T( 'Base pay' ), cash( s.base_pay ) ],
			[ T( 'Total pay' ), cash( s.total_pay ), true ],
			[ T( 'Locked' ), s.locked && s.locked.count ? T( '%1$s, invoices: %2$s', money( s.locked.commission ), s.locked.count ) : null ],
			[ T( 'Not locked yet' ), s.open && s.open.count ? T( '%1$s, invoices: %2$s', money( s.open.commission ), s.open.count ) : null ]
		] );
	}

	/** Things for a person to look at: rows of { invoice, title, text, soft }. Their invoices open here. */
	function toLookAt( label, rows, where, target ) {
		var box = el( 'div', 'zcc-flags' ), list = { open: null };
		rows.forEach( function ( f ) {
			var row = el( 'div', 'zcc-flag' + ( f.soft ? ' is-soft' : '' ) ), head = el( 'div', 'zcc-flag-head' ), o = null;
			if ( f.invoice ) {
				o = opener( f.invoice, where, target, list );
				head.appendChild( o.button );
			}
			head.appendChild( el( 'span', '', f.title ) );
			row.appendChild( head );
			if ( f.text ) { row.appendChild( el( 'div', 'zcc-small', f.text ) ); }
			if ( o ) { row.appendChild( o.place ); }
			box.appendChild( row );
		} );
		return fold( 'zcc-look', label, box );
	}

	/** An invoice that earns nothing yet, in a line. */
	function waits( w, target, list, payer ) {
		var row = el( 'div', 'zcc-flag is-soft' ), head = el( 'div', 'zcc-flag-head' ), o = null;
		if ( payer ) {
			o = opener( w.invoice_number, 'review', target, list );
			head.appendChild( o.button );
		} else {
			head.appendChild( el( 'span', '', '#' + w.invoice_number ) );   // a sale without commission is not in their Commission yet
		}
		head.appendChild( el( 'span', '', [ w.customer_name, w.date ? day( w.date ) : '' ].filter( have ).join( ' · ' ) ) );
		row.appendChild( head );
		row.appendChild( el( 'div', 'zcc-small', w.why === 'part'
			? T( 'Partly paid: %1$s of %2$s still owed. It counts once it is paid in full.', money( w.owed ), money( w.total ) )
			: T( 'Not paid yet: %s. It counts once it is paid.', money( w.total ) ) ) );
		if ( o ) { row.appendChild( o.place ); }
		return row;
	}

	/**
	 * The sales in question. With several, one decision after another is taken in place, and the figure is worked out again
	 * once at the end, or when somebody asks for it: it reads the whole month again. Until then the month cannot be locked
	 * here, because the lock is for the figure that is shown.
	 */
	function questions( held, target, ctx ) {
		var all = el( 'div', 'zcc-flags' ), one = { open: null }, left = held.filter( function ( h ) { return h.settle; } ).length;
		var fresh = button( 'zdz-btn zdz-btn--secondary zcc-fresh', T( 'Show the new figure' ), function () { ctx.again( true ); } );
		fresh.hidden = true;
		held.forEach( function ( h ) {
			all.appendChild( inQuestion( h, target, one, ctx, function ( n ) {
				left += n;
				fresh.hidden = false;
				ctx.old();
				return left;
			} ) );
		} );
		all.alike = function ( name ) { return Array.prototype.filter.call( all.querySelectorAll( '.zcc-no-cost' ), function ( b ) { return b.getAttribute( 'data-name' ) === name; } ); };
		all.appendChild( fresh );
		return all;
	}

	/**
	 * A sale with something in question: it is in no figure, and why. What stands here is what the server sent for this
	 * reader: an administrator has each question, the amount, and the two answers; a salesperson one sentence.
	 */
	function inQuestion( h, target, list, ctx, count ) {
		var row = el( 'div', 'zcc-flag' ), head = el( 'div', 'zcc-flag-head' ), o = null;
		if ( ctx.payer ) {
			o = opener( h.number, 'review', target, list );
			head.appendChild( o.button );
		} else {
			head.appendChild( el( 'span', '', '#' + h.number ) );
		}
		head.appendChild( el( 'span', '', [ h.customer, h.date ? day( h.date ) : '' ].filter( have ).join( ' · ' ) ) );
		row.appendChild( head );
		if ( h.why ) { row.appendChild( el( 'div', 'zcc-small', h.why ) ); }
		if ( have( h.commission ) ) { row.appendChild( el( 'div', 'zcc-small', T( 'As it was worked out: %1$s of commission on %2$s billed.', money( h.commission ), money( h.billed ) ) ) ); }
		( h.asks || [] ).forEach( function ( q ) {
			row.appendChild( el( 'div', 'zcc-small', ( q.line ? q.line + ( have( q.amount ) ? ' · ' + money( q.amount ) : '' ) + ': ' : '' ) + q.text ) );
			if ( q.name ) { row.appendChild( noCost( q.name, row, count ) ); }
		} );
		if ( h.settle ) {
			var said = el( 'div', 'zcc-small' ), keys = el( 'div', 'zcc-settle' ), both = [];
			var settle = function ( say ) { return ask( 'settle', { user_id: target, invoice_id: h.settle.invoice_id, asked: h.settle.asked, say: say }, 'POST' ); };
			var undo = button( 'zdz-btn zdz-btn--quiet zcc-undo', T( 'Undo' ), function () {
				ui().busy( undo, function () {
					return settle( 'back' ).then( function () {
						count( 1 );
						ui().toast( T( 'Taken back.' ), {} );
						said.textContent = '';
						keys.hidden = false;
						both[ 0 ].focus();
					}, function ( e ) { said.firstChild.textContent = why( e ) + ' '; } );
				} );
			} );
			said.setAttribute( 'role', 'status' );
			[ [ 'pay', T( 'Pay it as it was worked out' ), 'zdz-btn--secondary' ], [ 'not', T( 'Pay nothing on it' ), 'zdz-btn--quiet' ] ].forEach( function ( k ) {
				var b = button( 'zdz-btn ' + k[ 2 ] + ' zcc-settle-' + k[ 0 ], k[ 1 ], function () {
					ui().busy( b, function () {
						both.forEach( function ( x ) { x.disabled = x !== b; } );   // the one that was pressed keeps the place
						return settle( k[ 0 ] ).then( function ( r ) {
							var text = ( r && r.message ) || '';
							both.forEach( function ( x ) { x.disabled = false; } );
							if ( count( -1 ) > 0 && row.isConnected ) {
								keys.hidden = true;
								said.textContent = '';
								said.appendChild( el( 'span', '', text + ' ' ) );
								said.appendChild( undo );
								undo.focus();
								return;
							}
							ui().toast( text, { action: T( 'Undo' ), onAction: function () {
								settle( 'back' ).then( function ( r ) {
									ui().toast( ( r && r.message ) || T( 'Taken back.' ), {} );
									ctx.now();
								}, function ( e ) { ui().toast( why( e ), { kind: 'error' } ); } );
							} } );
							ctx.again( true );
						}, function ( e ) {
							both.forEach( function ( x ) { x.disabled = false; } );
							said.textContent = why( e );
						} );
					} );
				} );
				b.setAttribute( 'aria-label', k[ 1 ] + ' (#' + h.number + ')' );
				both.push( b );
				keys.appendChild( b );
			} );
			row.appendChild( keys );
			row.appendChild( said );
		}
		if ( o ) { row.appendChild( o.place ); }
		return row;
	}

	/** Lines of a name are work or a fee: said once, for all of them, and taken back in the same place. */
	function noCost( name, row, count ) {
		var place = el( 'div', 'zcc-small zcc-named' ), said = el( 'span' ), b = button( 'zdz-btn zdz-btn--quiet zcc-no-cost', '', function () {
			ui().busy( b, function () {
				var back = b.zccSaid;
				return ask( 'no-cost', back ? { name: name, take_back: true } : { name: name }, 'POST' ).then( function ( r ) {
					var list = row.parentNode;
					count( 0 );
					( list && list.alike ? list.alike( name ) : [ b ] ).forEach( function ( x ) { x.zccShow( ! back, back ? '' : ( r && r.message ) || '' ); } );
				}, function ( e ) { said.textContent = why( e ) + ' '; } );
			} );
		} );
		b.zccShow = function ( is, text ) {
			b.zccSaid = is;
			b.textContent = is ? T( 'Undo' ) : T( 'Lines called "%s" cost us nothing', name );
			said.textContent = text ? text + ' ' : '';
		};
		b.zccShow( false, '' );
		b.setAttribute( 'data-name', name );
		said.setAttribute( 'role', 'status' );
		place.appendChild( said );
		place.appendChild( b );
		return place;
	}

	function lock( l, again ) {
		var box = el( 'div', 'zcc-lock' );
		if ( l.locked ) {
			var when = l.locked.at ? new Date( l.locked.at * 1000 ).toLocaleDateString() : '';
			box.appendChild( el( 'div', '', l.locked.by_name
				? T( '%1$s is locked. %2$s locked it on %3$s, at %4$s. These numbers no longer change.', l.month_name, l.locked.by_name, when, money( l.locked.commission ) )
				: T( '%1$s is locked, since %2$s, at %3$s. These numbers no longer change.', l.month_name, when, money( l.locked.commission ) ) ) );
			if ( l.open > 0 ) { box.appendChild( el( 'div', 'zcc-small', T( 'Invoices paid since then and not locked yet: %s. Lock again after you pay them.', l.open ) ) ); }
		} else if ( l.needs_paid ) {
			box.appendChild( el( 'div', 'zcc-small', T( 'To lock %s, choose the paid and partly paid invoices.', l.month_name ) ) );
		} else {
			box.appendChild( el( 'div', 'zcc-small', T( 'Once you have paid this commission, lock the month. Later changes to these invoices cannot change these numbers then.' ) ) );
		}
		if ( ! l.can_lock ) { return box; }
		var said = el( 'div', 'zcc-small' );
		said.setAttribute( 'role', 'status' );
		var press = button( 'zdz-btn zdz-btn--secondary zcc-lock-btn', l.label, function () { sure.hidden = false; press.hidden = true; } );
		var sure = el( 'div', 'zcc-sure' );
		sure.hidden = true;
		sure.appendChild( el( 'p', '', l.ask ) );
		var yes = button( 'zdz-btn zdz-btn--primary zcc-lock-yes', T( 'Yes, lock it' ), function () {
			ui().busy( yes, function () {
				no.disabled = true;
				return ask( 'lock-month', { user_id: l.user_id, month: l.month, shown: l.shown }, 'POST' ).then( function ( r ) {
					no.disabled = false;
					said.textContent = ( r && r.message ) || T( 'Nothing was locked.' );
					if ( r && r.ok ) {
						ui().toast( r.message || '', {} );
						again();
					}
				}, function ( e ) {
					// The answer did not come: the month may be locked all the same, so what stands is asked for again.
					no.disabled = false;
					said.textContent = why( e );
				} );
			} );
		} );
		var no = button( 'zdz-btn zdz-btn--quiet zcc-lock-no', T( 'Cancel' ), function () { sure.hidden = true; press.hidden = false; } );
		sure.appendChild( yes );
		sure.appendChild( no );
		box.appendChild( press );
		box.appendChild( sure );
		box.appendChild( said );
		return box;
	}

	/** Which months of this person are locked. Asked for when it is opened; a month opens its own statement. */
	function lockedMonths( target, show ) {
		var body = el( 'div', 'zcc-months' ), asked = false;
		var f = fold( 'zcc-months-fold', T( 'Months so far' ), body );
		f.addEventListener( 'toggle', function () {
			if ( ! f.open || asked ) { return; }
			asked = true;
			ui().loading( body, T( 'Loading…' ) );
			ask( 'locked', { user_id: target } ).then( function ( d ) {
				body.textContent = '';
				var months = ( d && d.months ) || [];
				if ( ! months.length ) { body.appendChild( el( 'p', 'zcc-note', T( 'Nothing was worked out for this person yet.' ) ) ); }
				months.forEach( function ( m ) {
					var row = el( 'div', 'zcc-month-row' );
					row.appendChild( button( 'zcc-inv-num', m.name, function () { show( m.month ); } ) );
					row.appendChild( el( 'span', 'zcc-small', ! m.locked ? T( 'Not locked' )
						: ( m.locked < m.invoices ? T( '%1$s locked, invoices: %2$s; not locked: %3$s', money( m.commission ), m.locked, m.invoices - m.locked ) : T( '%1$s locked, invoices: %2$s', money( m.commission ), m.locked ) )
							+ ( m.by_name ? ' · ' + m.by_name : '' ) ) );
					body.appendChild( row );
				} );
			}, function ( e ) {
				asked = false;   // opening it again asks again
				body.textContent = '';
				body.appendChild( el( 'p', 'zcc-note', why( e ) ) );
			} );
		} );
		return f;
	}

	function whose( box, name, from, to ) {
		var line = el( 'div', 'zcc-for' );
		line.appendChild( el( 'strong', '', name ) );
		if ( from ) { line.appendChild( el( 'span', '', ' · ' + ( from === to ? day( from ) : T( '%1$s to %2$s', day( from ), day( to ) ) ) ) ); }
		box.appendChild( line );
	}

	/** ctx: { payer, again(), month( 'YYYY-MM' ) } */
	function drawCommission( box, d, ctx ) {
		box.textContent = '';
		if ( ! d || d.denied || d.error || ! d.success || ! have( d.amount ) ) {
			box.appendChild( el( 'p', 'zcc-note', ( d && ( d.error || d.message ) ) || T( 'That could not be loaded just now. Try again in a minute.' ) ) );
			return;
		}
		var s = d.statement || {}, rows = s.invoices || [], wait = s.waiting || [], target = d.subject_uid;
		whose( box, d.subject || '', d.date_start, d.date_end );
		box.appendChild( el( 'div', 'zcc-figure', money( d.amount ) ) );
		if ( d.basis ) { box.appendChild( el( 'div', 'zcc-small', d.basis ) ); }
		if ( d.notice ) { box.appendChild( el( 'div', 'zcc-warn', d.notice ) ); }
		if ( s.empty ) { box.appendChild( el( 'p', 'zcc-note', s.empty ) ); }
		if ( rows.length ) { box.appendChild( summary( s ) ); }
		if ( ( s.held || [] ).length ) {
			var q = fold( 'zcc-look zcc-held', T( 'In question, and not in this figure: %s', s.held.length ), questions( s.held, target, ctx ) );
			q.open = true;
			box.appendChild( q );
		}
		if ( s.outside ) { box.appendChild( el( 'p', 'zcc-small zcc-outside', s.outside ) ); }
		if ( ( s.refused || [] ).length ) {
			var no = el( 'div', 'zcc-flags' );
			s.refused.forEach( function ( h ) { no.appendChild( inQuestion( h, target, { open: null }, ctx ) ); } );
			box.appendChild( fold( 'zcc-look zcc-refused', T( 'Looked at, and nothing is paid on them here: %s', s.refused.length ), no ) );
		}
		if ( ( d.review || [] ).length ) {
			box.appendChild( toLookAt( T( 'In nobody’s figure: %s', d.review.length ), d.review.map( function ( r ) {
				return { invoice: r.invoice_number, title: '', text: r.why };
			} ), 'review', target ) );
		}
		if ( ( s.flags || [] ).length ) {
			box.appendChild( toLookAt( T( 'To look at: %s', s.flags.length ), s.flags.map( function ( f ) {
				return { invoice: f.invoice, title: f.line + ( have( f.amount ) ? ' · ' + money( f.amount ) : '' ), text: f.reason, soft: f.severity === 'info' };
			} ), 'review', target ) );
		}
		if ( rows.length ) {
			var list = { open: null }, all = el( 'div', 'zcc-invoices' );
			rows.forEach( function ( r ) { all.appendChild( invoice( r, target, list ) ); } );
			box.appendChild( all );
		}
		if ( wait.length ) {
			var held = el( 'div', 'zcc-flags' ), open = { open: null };
			wait.forEach( function ( w ) { held.appendChild( waits( w, target, open, ctx.payer ) ); } );
			box.appendChild( fold( 'zcc-waits', T( 'Waiting to be paid: %s', wait.length ), held ) );
		}
		if ( d.lock ) { box.appendChild( lock( d.lock, ctx.again ) ); }
		if ( ctx.payer ) { box.appendChild( lockedMonths( target, ctx.month ) ); }
	}

	/* ── pay per piece ───────────────────────────────────────────────────────────────────────────────────────────── */

	function drawPay( box, d, ctx ) {
		box.textContent = '';
		var pc = d && d.paycheck;
		if ( ! pc ) {
			box.appendChild( el( 'p', 'zcc-note', ( d && d.message ) || T( 'That could not be loaded just now. Try again in a minute.' ) ) );
			return;
		}
		whose( box, d.subject || '', d.date_start, d.date_end );
		var sheet = el( 'div', 'zcc-pay' ), guess = !! d.estimate;   // nobody is paid from it: every word on the sheet says so
		if ( guess ) { box.appendChild( el( 'p', 'zcc-note', d.estimate ) ); }
		// Without the prices the sheet can be shown to somebody whose business the pay is not.
		var tick = el( 'input' ), sw = el( 'label', 'zcc-switch' );
		tick.type = 'checkbox';
		tick.checked = ! box.zccNoPrices;
		tick.addEventListener( 'change', function () { box.zccNoPrices = ! tick.checked; draw(); } );
		sw.appendChild( tick );
		sw.appendChild( el( 'span', '', T( 'Show prices' ) ) );
		box.appendChild( sw );
		box.appendChild( sheet );
		var draw = function () {
			box.classList.toggle( 'is-no-prices', ! tick.checked );
			var prices = tick.checked, t = el( 'table', 'zcc-pay-table' ), row = function ( cells, tag, cls ) {
				var tr = el( 'tr', cls || '' );
				cells.forEach( function ( c, i ) { if ( prices || i < 2 ) { tr.appendChild( el( tag, i ? 'zcc-num' : '', c ) ); } } );
				t.appendChild( tr );
			};
			sheet.textContent = '';
			if ( prices ) { sheet.appendChild( el( 'div', 'zcc-figure', money( pc.total_pay ) ) ); }
			row( [ T( 'Kind' ), T( 'Pieces' ), T( 'Rate' ), guess ? T( 'Estimate' ) : T( 'Pay' ) ], 'th' );
			Object.keys( pc.lines || {} ).forEach( function ( k ) {
				var l = pc.lines[ k ];
				row( [ l.label, number( l.qty ), have( l.rate ) ? money( l.rate ) : T( 'not set' ), have( l.pay ) ? money( l.pay ) : '?' ], 'td' );
			} );
			row( [ T( 'Total' ), number( pc.units_total ), '', money( pc.total_pay ) ], 'td', 'is-total' );
			sheet.appendChild( t );
		};
		draw();
		// A piece that was counted and has no rate is said: the total is not the whole pay then.
		if ( pc.resolved === false && ( pc.missing_rates || [] ).length ) {
			box.appendChild( el( 'div', 'zcc-warn', T( 'No rate is set for: %s. This sum is not whole until there is one.', pc.missing_rates.map( function ( k ) { return ( ( pc.lines || {} )[ k ] || {} ).label || k; } ).join( ', ' ) ) ) );
		}
		if ( ( d.review || [] ).length ) {
			box.appendChild( toLookAt( T( 'Not counted yet, for a person to look at: %s', d.review.length ), d.review.map( function ( r ) {
				return { invoice: r.invoice_number, title: r.item_id && ( pc.lines || {} )[ r.item_id ] ? pc.lines[ r.item_id ].label : '', text: r.why };
			} ), 'installer', d.subject_uid ) );
		} else if ( d.review_count > 0 ) {
			box.appendChild( el( 'div', 'zcc-warn', T( 'Not counted yet, for a person to look at: %s', d.review_count ) ) );
		}
		if ( d.short ) { box.appendChild( el( 'div', 'zcc-warn', d.short ) ); }
		if ( d.waiting ) { box.appendChild( fold( 'zcc-jobs zcc-not-yet', d.waiting.text, jobList( d.waiting.invoices || [], d.waiting.labels, d.subject_uid ) ) ); }
		if ( d.team_roles_note ) { box.appendChild( el( 'p', 'zcc-note', d.team_roles_note ) ); }
		( d.count_notes || [] ).forEach( function ( n ) { box.appendChild( el( 'p', 'zcc-note', n ) ); } );
		var jobs = d.invoices || [], names = {};
		Object.keys( pc.lines || {} ).forEach( function ( k ) { names[ k ] = pc.lines[ k ].label; } );
		if ( jobs.length ) {
			box.appendChild( fold( 'zcc-jobs', T( 'Jobs: %s', number( d.invoice_count || jobs.length ) ), jobList( jobs, names, d.subject_uid ) ) );
		} else {
			box.appendChild( el( 'p', 'zcc-note', T( 'No job of these days counts a piece.' ) ) );
		}
		if ( d.check ) { box.appendChild( check( d.check, d.subject_uid ) ); }
	}

	/** Jobs of a pay sheet, each with its pieces; the number opens the invoice under it. */
	function jobList( jobs, names, target ) {
		var all = el( 'div', 'zcc-flags' ), list = { open: null };
		jobs.forEach( function ( j ) {
			var r = el( 'div', 'zcc-flag is-soft' ), head = el( 'div', 'zcc-flag-head' ), o = opener( j.invoice_number, 'installer', target, list );
			head.appendChild( o.button );
			head.appendChild( el( 'span', '', [ j.customer_name, j.date_paid ? T( 'Paid on %s', day( j.date_paid ) ) : ( j.date ? T( 'Dated %s', day( j.date ) ) : '' ) ].filter( have ).join( ' · ' ) ) );
			r.appendChild( head );
			r.appendChild( el( 'div', 'zcc-small', pieces( j.counts, names ) ) );
			r.appendChild( o.place );
			all.appendChild( r );
		} );
		return all;
	}

	/** Pieces in words: "Benches: 2 · Lamps: 1". */
	function pieces( counts, labels ) {
		var said = Object.keys( counts || {} ).map( function ( k ) { return ( ( labels || {} )[ k ] || k ) + ': ' + number( counts[ k ] ); } );
		return said.length ? said.join( ' · ' ) : T( 'nothing' );
	}
	function signed( n, words ) { return ( n > 0 ? '+' : '' ) + words( n ); }

	/** The same jobs counted once more with care, for whoever pays (ZCC_Pieces_Check). Pay goes by its own count. */
	function check( c, target ) {
		var box = el( 'div', 'zcc-check' );
		if ( c.failed ) {
			box.appendChild( el( 'p', 'zcc-note', T( 'The second count could not be made this time. The sheet stands as it is.' ) ) );
			return box;
		}
		if ( c.used !== 'careful' ) {
			box.appendChild( el( 'h4', 'zcc-check-title', T( 'Counted again with care (to compare; the sum above does not go by it)' ) ) );
			var t = el( 'table', 'zcc-pay-table' ), row = function ( cells, tag, cls ) {
				var tr = el( 'tr', cls || '' );
				cells.forEach( function ( v, i ) { tr.appendChild( el( tag, i ? 'zcc-num' : '', v ) ); } );
				t.appendChild( tr );
			};
			row( [ T( 'Kind' ), T( 'Counted above' ), T( 'With care' ), T( 'Difference' ) ], 'th' );
			( c.kinds || [] ).forEach( function ( k ) { row( [ k.label, number( k.now ), number( k.careful ), signed( Math.round( ( k.careful - k.now ) * 100 ) / 100, number ) ], 'td' ); } );
			row( [ T( 'At today’s rates' ), have( c.pay_now ) ? money( c.pay_now ) : '?', have( c.pay_careful ) ? money( c.pay_careful ) : '?',
				have( c.pay_now ) && have( c.pay_careful ) ? signed( Math.round( ( c.pay_careful - c.pay_now ) * 100 ) / 100, money ) : '' ], 'td', 'is-total zcc-with-prices' );
			box.appendChild( t );
			box.appendChild( el( 'p', 'zcc-small', T( 'The same invoices, read once more by their prices and the facts of each item. The sum above stays on its own count until a month is named under Settings, Commission, Goods on invoices.' ) ) );
			if ( c.many ) {
				box.appendChild( el( 'p', 'zcc-note', T( 'There are many jobs here. Choose a shorter time to see each one that was counted differently.' ) ) );
			} else if ( ! ( c.jobs || [] ).length ) {
				box.appendChild( el( 'p', 'zcc-note', T( 'The two counts agree on every job.' ) ) );
			} else {
				box.appendChild( listOf( T( 'Jobs counted differently: %s', c.jobs.length ), c.jobs, target, function ( j, r ) {
					r.appendChild( el( 'div', 'zcc-small', T( 'Counted above: %s', pieces( j.now, c.labels ) ) ) );
					r.appendChild( el( 'div', 'zcc-small', T( 'With care: %s', pieces( j.careful, c.labels ) ) ) );
					if ( have( j.pay ) ) { r.appendChild( el( 'div', 'zcc-small zcc-with-prices', T( 'In money: %s', signed( j.pay, money ) ) ) ); }
				} ) );
			}
		}
		if ( ( c.lines || [] ).length ) {
			box.appendChild( listOf( T( 'Lines to read by eye: %s', c.lines_count ), c.lines, target, function ( l, r ) {
				r.appendChild( el( 'div', 'zcc-line-text', l.text ) );
				r.appendChild( el( 'div', 'zcc-small', l.why ) );
			} ) );
		}
		return box;
	}

	/** Jobs under a line that opens, each with its invoice. more( job, row ) adds what is said of it. */
	function listOf( label, rows, target, more ) {
		var all = el( 'div', 'zcc-flags' ), list = { open: null };
		rows.forEach( function ( j ) {
			var r = el( 'div', 'zcc-flag is-soft' ), head = el( 'div', 'zcc-flag-head' ), o = opener( j.invoice_number, 'installer', target, list );
			head.appendChild( o.button );
			head.appendChild( el( 'span', '', j.customer_name ) );
			r.appendChild( head );
			more( j, r );
			r.appendChild( o.place );
			all.appendChild( r );
		} );
		return fold( 'zcc-check-list', label, all );
	}

	/* ── what to choose, and asking ──────────────────────────────────────────────────────────────────────────────── */

	function wire( widget ) {
		if ( widget.zcc ) { return; }
		var q = function ( c ) { return widget.querySelector( c ); };
		var run = q( '.zcc-run' ), box = q( '.zcc-result' ), stale = q( '.zcc-stale' ), more = q( '.zcc-more' );
		var who = q( '.zcc-who' ), month = q( '.zcc-month' ), from = q( '.zcc-from' ), to = q( '.zcc-to' ), status = q( '.zcc-status' ), plan = q( '.zcc-plan' );
		if ( ! run || ! box || ! who ) { return; }
		var today = widget.getAttribute( 'data-today' ), payer = widget.getAttribute( 'data-payer' ) === '1';
		var asked = 0, shown = null;

		/** The option of a list that has this value, or null. */
		function option( list, value ) { return Array.prototype.filter.call( list.querySelectorAll( 'option' ), function ( o ) { return o.getAttribute( 'value' ) === value; } )[ 0 ] || null; }
		function chosen() { return { who: who.value, from: from.value, to: to.value, status: status.value }; }
		function same( a, b ) { return a.who === b.who && a.from === b.from && a.to === b.to && ( a.status === b.status || a.who.charAt( 0 ) === 'p' ); }
		function endOf( ym ) {
			var last = ym + '-' + String( new Date( Date.UTC( +ym.slice( 0, 4 ), +ym.slice( 5, 7 ), 0 ) ).getUTCDate() );
			return ym === today.slice( 0, 7 ) ? today : last;
		}
		function setMonth( ym ) { from.value = ym + '-01'; to.value = endOf( ym ); }
		/** The choices say the same thing in every field: the month of the two days, and the plan of the person. */
		function tidy() {
			var ym = String( from.value ).slice( 0, 7 ), whole = from.value === ym + '-01' && ym && to.value === endOf( ym );
			month.value = whole && option( month, ym ) ? ym : '';
			plan.textContent = ( option( who, who.value ) || who ).getAttribute( 'data-plan' ) || '';   // one person only: a field without a list
			var piece = who.value.charAt( 0 ) === 'p';
			Array.prototype.forEach.call( widget.querySelectorAll( '.zcc-only-commission' ), function ( e ) { e.hidden = piece; } );
			var old = shown && ! same( shown, chosen() );
			stale.hidden = ! old;
			stale.textContent = old ? T( 'The answer below is not for these choices. Calculate again.' ) : '';
			box.classList.toggle( 'is-old', !! old );
		}

		/** The place of whoever uses the keyboard, once what they pressed is gone. */
		function place( e ) {
			if ( ! e ) { return; }
			e.setAttribute( 'tabindex', '-1' );
			e.focus();
		}

		function go( choice, params, to ) {
			var mine = ++asked, piece = ! params && choice.who.charAt( 0 ) === 'p';
			shown = null;
			ui().loading( box, piece ? T( 'Counting pieces…' ) : T( 'Reading the invoices…' ) );
			tidy();
			if ( ! params ) {
				params = { subject: choice.who.slice( 2 ), date_start: choice.from, date_end: choice.to };
				if ( ! piece ) { params.status = choice.status; }
			}
			var ctx = {
				payer: payer,
				/** The same once more, unless something else was asked for since. to: put the place on the new figure. */
				again: function ( to ) { if ( mine === asked ) { go( choice, null, to ); } },
				/** The figure is not that of what was settled since: nothing can be locked by it. */
				old: function () {
					var l = box.querySelector( '.zcc-lock' );
					if ( l ) { l.hidden = true; }
				},
				/** Whatever is shown by now, once more. */
				now: function () { if ( shown ) { go( shown, null, true ); } },
				month: function ( ym ) { setMonth( ym ); status.value = 'paid,partial'; go( chosen() ); }
			};
			return ask( piece ? 'pay' : 'calculate', params ).then( function ( d ) {
				if ( mine !== asked ) { return; }   // something newer was asked for
				if ( choice === null ) { choice = take( d ); }
				shown = choice;
				( piece ? drawPay : drawCommission )( box, d, ctx );
				tidy();
				if ( to ) { place( box.querySelector( '.zcc-figure, .zcc-note' ) ); }
			}, function ( e ) {
				if ( mine !== asked ) { return; }
				box.textContent = '';
				box.appendChild( el( 'p', 'zcc-note', why( e ) ) );
				box.lastChild.setAttribute( 'role', 'alert' );
				if ( to ) { place( box.lastChild ); }
				tidy();
			} );
		}

		/** An answer that was asked for in other words puts its person and days into the fields. */
		function take( d ) {
			var key = 'c:' + ( ( d && d.subject_uid ) || '' );
			if ( option( who, key ) ) { who.value = key; }
			if ( d && d.date_start ) { from.value = d.date_start; to.value = d.date_end; }
			status.value = ( d && d.status ) || 'paid,partial';
			var c = chosen();
			c.who = d && d.subject_uid ? key : c.who;
			return c;
		}

		function press() {
			var c = chosen();
			if ( ! c.who || ! c.from || ! c.to ) {
				asked++;
				box.textContent = '';
				box.appendChild( el( 'p', 'zcc-note', c.who ? T( 'Choose both days first.' ) : T( 'Choose a person first.' ) ) );
				if ( more ) { more.open = true; }
				return;
			}
			go( c );
		}

		run.addEventListener( 'click', press );
		Array.prototype.forEach.call( widget.querySelectorAll( '.zcc-chip' ), function ( b ) {
			b.addEventListener( 'click', function () {
				var at = new Date( Date.UTC( +today.slice( 0, 4 ), +today.slice( 5, 7 ) - 1 + ( +b.getAttribute( 'data-month' ) ), 1 ) );
				setMonth( at.toISOString().slice( 0, 7 ) );
				press();
			} );
		} );
		month.addEventListener( 'change', function () { if ( month.value ) { setMonth( month.value ); } tidy(); } );
		[ who, from, to, status ].forEach( function ( f ) { f.addEventListener( 'change', tidy ); } );
		tidy();

		widget.zcc = {
			/** The app was opened: one's own figure for this month, once. */
			open: function () { if ( ! asked && who.value ) { press(); } },
			/** It was opened for somebody: { user_id, date_start, date_end }, or the words that were typed. */
			launch: function ( o ) {
				var p = {};
				if ( o.user_id && o.date_start && o.date_end ) {
					p = { subject: String( o.user_id ), date_start: o.date_start, date_end: o.date_end };
				} else if ( o.salesperson || o.period ) {
					p = { subject: o.salesperson || 'me' };
					if ( o.period ) { p.period = o.period; }
				} else {
					return false;
				}
				// The server decides whether this person may see that figure. A refusal is shown as it is, and nobody else's
				// figure is put in its place.
				go( null, p );
				return true;
			}
		};
	}

	function widgets( fn ) { Array.prototype.forEach.call( document.querySelectorAll( '.zcc-widget' ), fn ); }

	function onOpen( ev ) {
		var d = ev && ev.detail;
		if ( ! d || d.appId !== cfg.appId ) { return; }
		widgets( function ( w ) {
			wire( w );
			if ( w.zcc && ! w.zcc.launch( d.options || {} ) ) { w.zcc.open(); }
		} );
	}

	function init() {
		widgets( wire );
		document.addEventListener( 'zdz_app_launch', onOpen );
		document.addEventListener( 'zdz_app_focus', onOpen );
		document.addEventListener( 'zdz_widgets_rendered', function () { widgets( wire ); } );
	}

	window.zccPage = { T: T, ui: ui, money: money, number: number, day: day, have: have, el: el, button: button, fold: fold, ask: ask, why: why, opener: opener, widgets: widgets };

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
