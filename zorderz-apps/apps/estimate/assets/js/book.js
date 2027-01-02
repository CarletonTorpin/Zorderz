/*
 * Zorderz Estimates - the owner's lists: History as an overview, and the Invoices tab.
 *
 * For the people the server says (zestWidget.book: the admin tier, never the shared device, never Privacy View; each
 * request is checked again on its own). Everyone else's History is widget.js's, unchanged.
 *
 *   ZESTBook.history( panel )    counts to filter by (Open, Accepted, Needs pricing, Declined, All recent), one group at a
 *                                time, opening on Open; a box to find a name, a number, a code, a place or a thing sold;
 *                                and one row per estimate that says who sold it, where, the main thing sold, its amount and
 *                                its status, with its follow-up under it (followup.js draws that part). An estimate made in
 *                                the billing system itself says so and opens as the billing system has it. Each estimate is
 *                                counted once: a row that is not its newest (row.older: which one is) is only listed among
 *                                the newest, and opens the estimate as it is now. Under the figure stands what it leaves
 *                                out; what the billing system never took (row.apart) is a count of its own, in no figure.
 *   ZESTBook.invoices( panel )   the same for invoices: where the money stands in one line, counts to filter by (Owed,
 *                                Nothing paid, Deposit paid, Part paid, Overdue, Paid, Drafts, All), and one row per
 *                                invoice with a bar of how much is paid. It reads this site's own copy, so it works
 *                                while the billing system does not, and says how old the copy is.
 *   ZESTBook.facts( row )        the two lines that say who, where and what (widget.js uses them on the Open list)
 *   ZESTBook.reload()            read again whichever list is on the screen (a save changed something)
 *
 * When a row carries where the estimate stands in the follow-up rhythm (row.follow { line, due, on_list }), two more counts
 * appear: Follow up (due now) and Resting (left the open list until its next check).
 *
 * Every word from the server is written as text (esc()). Needs zestWidget { nonce, book, invoiceView } and the theme's kit.
 */
( function () {
	'use strict';

	var PAGE = 60;   // rows drawn at a time ("Show more")

	/** A sentence in the site's language (window.zestWords, from ZEST_Script_Words), its blanks filled in: %s, or %1$s and %2$s. */
	function T( text ) {
		var own = ( window.zestWords || {} )[ text ], given = arguments, n = 0;
		return ( typeof own === 'string' && own !== '' ? own : text ).replace( /%(?:(\d)\$)?s/g, function ( m, at ) {
			var v = given[ at ? +at : ++n ];
			return v === null || v === undefined ? '' : String( v );
		} );
	}
	/** The same as markup: everything in it is escaped. */
	function H() { return esc( T.apply( null, arguments ) ); }
	function cfg() { return window.zestWidget || {}; }
	function kit() { return ( window.ZDZ && window.ZDZ.ui && typeof window.ZDZ.ui.ajax === 'function' ) ? window.ZDZ.ui : null; }
	function esc( v ) {
		return String( v === null || v === undefined ? '' : v ).replace( /[&<>"']/g, function ( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ];
		} );
	}
	/** The business's money, through the theme's kit. */
	function money( v ) {
		var n = Number( v ) || 0, k = window.ZDZ && window.ZDZ.ui;
		if ( k && typeof k.money === 'function' ) { return k.money( n ); }
		return ( n < 0 ? '-$' : '$' ) + Math.abs( n ).toLocaleString( 'en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 } );
	}
	/** The theme's request (its own time limit, sign-in and server-error words). Resolves to the reply's data. */
	function ask( action ) {
		var k = kit();
		if ( ! k ) { return Promise.reject( new Error( T( 'This list needs a newer Zorderz theme. Reload the app.' ) ) ); }
		return k.ajax( action, { nonce: cfg().nonce || '' }, { timeout: 60000 } );
	}

	/** Every word typed must be somewhere in the row. */
	function matches( hay, find ) {
		var q = String( find || '' ).trim().toLowerCase();
		if ( ! q ) { return true; }
		hay = String( hay ).toLowerCase();
		return q.split( /\s+/ ).every( function ( w ) { return ! w || hay.indexOf( w.replace( /^#/, '' ) ) !== -1; } );
	}

	/* ------------------------------------------------------------------ what a row says */

	/** Who sold it, where, and the main thing sold; '' when the row says none of them. */
	function facts( r ) {
		var code = r.sp_code || '', area = r.area || '', item = r.main_item || '', more = parseInt( r.more_items, 10 ) || 0, h = '';
		if ( ! code && ! area && ! item ) { return ''; }
		if ( code || area ) {
			h += '<div class="zest-bk-who">';
			if ( code && r.sp_entered ) {
				// no line names a salesperson: the code is whoever typed it in. Said, never passed off.
				h += '<span class="zest-bk-code is-by"><span class="zest-bk-sr">' + H( 'Entered by' ) + ' </span>' + esc( code ) + '<span class="zest-bk-by" aria-hidden="true"> ' + H( 'entered' ) + '</span></span>';
			} else if ( code && r.sp_copy ) {
				h += '<span class="zest-bk-code is-by"><span class="zest-bk-sr">' + H( 'Salesperson or territory:' ) + ' </span>' + esc( code ) + '<span class="zest-bk-by"> ' + H( 'per billing' ) + '</span></span>';
			} else if ( code ) {
				h += '<span class="zest-bk-code"><span class="zest-bk-sr">' + H( 'Salesperson' ) + ' </span>' + esc( code ) + '</span>';
			}
			h += ( area ? '<span class="zest-bk-area">' + esc( area ) + '</span>' : '' ) + '</div>';
		}
		if ( item ) { h += '<div class="zest-bk-thing">' + esc( item ) + ( more > 0 ? ' <span class="zest-bk-plus">' + H( '+%s more', more ) + '</span>' : '' ) + '</div>'; }
		return '<div class="zest-bk-facts">' + h + '</div>';
	}

	function chipsHtml( defs, on, counts, alert ) {
		return defs.map( function ( d ) {
			var n = counts[ d[ 0 ] ];
			return '<button type="button" class="zest-bk-chip' + ( on === d[ 0 ] ? ' is-on' : '' ) + ( alert === d[ 0 ] && n ? ' is-alert' : '' ) + '" data-bk="' + d[ 0 ] + '" aria-pressed="' + ( on === d[ 0 ] ? 'true' : 'false' ) + '">'
				+ '<span class="zest-bk-chip-n">' + ( n === null || n === undefined ? '&hellip;' : n ) + '</span><span class="zest-bk-chip-l">' + esc( d[ 1 ] ) + '</span></button>';
		} ).join( '' );
	}
	function findWords( find ) {
		var q = String( find || '' ).trim();
		return q ? ' <span class="zest-bk-for">' + H( 'matching “%s”', q ) + '</span>' : '';
	}
	function sub( parts ) { return parts.length ? '<span class="zest-bk-sub">' + parts.join( ' &middot; ' ) + '</span>' : ''; }
	function nameOf( defs, key ) { return ( defs.filter( function ( d ) { return d[ 0 ] === key; } )[ 0 ] || [ '', '' ] )[ 1 ]; }

	/* ------------------------------------------------------------------ the estimates */

	var GROUPS = [
		[ 'open', T( 'Open' ) ], [ 'follow', T( 'Follow up' ) ], [ 'accepted', T( 'Accepted' ) ], [ 'stub', T( 'Needs pricing' ) ],
		[ 'declined', T( 'Declined' ) ], [ 'resting', T( 'Resting' ) ], [ 'apart', T( 'Not in billing' ) ], [ 'recent', T( 'All recent' ) ]
	];
	/** Whoever works alone has the open ones under Open: here is everything, and what became of it. */
	var ONE = [ [ 'recent', T( 'All' ) ], [ 'accepted', T( 'Said yes' ) ], [ 'declined', T( 'Said no' ) ] ], OFF = [ 'void', T( 'Off the lists' ) ];
	function one() { return !! cfg().solo; }

	/** An open estimate whose follow-up rhythm has it off the open list for now. */
	function rests( r ) { return ! r.is_stub && !! ( r.follow && r.follow.line && ! r.follow.on_list ); }

	function inGroup( r, g ) {
		if ( one() && ( g === 'void' || r.status === 'void' ) ) { return g === 'void' && r.status === 'void'; }   // what one person took off is counted nowhere else, and can be put back from there
		if ( g === 'recent' ) { return !! r.recent; }
		if ( g === 'accepted' ) { return !! r.recent && ( Number( r.st ) === 5 || ( one() && Number( r.st ) === 6 ) ) && ! r.declined && ! r.older; }   // one person's "Said yes" keeps those that have their invoice
		if ( ! r.open ) { return g === 'declined' && !! r.declined && ! r.older; }
		if ( r.declined ) { return g === 'declined'; }
		if ( r.apart ) { return g === 'apart'; }
		if ( r.is_stub ) { return g === 'stub'; }
		if ( rests( r ) ) { return g === 'resting'; }
		return g === 'open' || ( g === 'follow' && !! ( r.follow && r.follow.due ) );
	}
	/** The counts there are: the rhythm's own while it is on, and "Not in billing" while there is one (or it is the one shown: $on). */
	function estimateGroups( rows, on ) {
		if ( one() ) { return on === 'void' || rows.some( function ( r ) { return r.status === 'void'; } ) ? ONE.concat( [ OFF ] ) : ONE; }
		var rhythm = rows.some( function ( r ) { return !! r.follow; } ), apart = on === 'apart' || rows.some( function ( r ) { return inGroup( r, 'apart' ); } );
		return GROUPS.filter( function ( g ) { return g[ 0 ] === 'apart' ? apart : rhythm || ( g[ 0 ] !== 'follow' && g[ 0 ] !== 'resting' ); } );
	}
	function estimateMatches( r, find ) { return matches( [ r.customer, r.number, r.sp_code, r.area, r.main_item ].join( ' ' ), find ); }

	function estimateHtml( r, prices ) {
		var own = ! r.fb_only;
		var amount = ! prices ? '' : ( r.is_stub ? '<span class="zest-bk-amt is-none">' + H( 'No price' ) + '</span>' : '<span class="zest-bk-amt">' + esc( money( r.total ) ) + '</span>' );
		return '<div class="zest-fu-card zest-bk-item">'
			+ '<div class="zest-row zest-bk-row" ' + ( own ? 'data-id="' + esc( r.older || r.id ) + '"' : 'data-bill="' + esc( r.billing_id ) + '"' ) + ' data-number="' + esc( r.number ) + '" role="button" tabindex="0">'
			+ '<div class="zest-bk-main"><div class="zest-row-name">' + esc( r.customer || T( 'Estimate' ) ) + '</div>' + facts( r )
			+ '<div class="zest-row-sub">' + esc( r.number ? '#' + r.number : T( 'no number yet' ) ) + ( r.when ? ' &middot; ' + esc( r.when ) : '' ) + ( own ? '' : ' &middot; ' + H( 'made in billing' ) ) + ( r.older ? ' &middot; ' + H( 'an earlier version' ) : '' ) + '</div></div>'
			+ '<div class="zest-bk-right">' + amount + ( r.word ? '<span class="zest-badge">' + esc( r.word ) + '</span>' : '' ) + '</div></div>'
			+ ( own && ! r.older && ! ( one() && r.status === 'void' ) ? '<div class="zest-fu-strip" data-fu-id="' + esc( r.id ) + '"></div>' : '' ) + '</div>';
	}

	/** What the figure of the open ones leaves out, so that it explains itself. Of the whole list: not while the box narrows it. */
	function leftWords( d, rows ) {
		var left = d.left || {}, n = rows.filter( function ( r ) { return inGroup( r, 'apart' ); } ).length, out = [];
		if ( left.done ) { out.push( H( '%s accepted or invoiced', left.done ) ); }
		if ( left.gone ) { out.push( H( '%s deleted or archived in the billing system', left.gone ) ); }
		if ( n ) { out.push( H( '%s the billing system has not taken', n ) ); }
		return out.length ? sub( [ H( 'Each estimate is counted once. Left out:' ) + ' ' + out.join( ' &middot; ' ) ] ) : '';
	}

	function estimatesOf( n ) { return n === 1 ? H( '%s estimate', n ) : H( '%s estimates', n ); }

	/** The one line that says what is showing. $pool: the rows the box lets through. */
	function estimateSummary( d, pool, group, find ) {
		var list = pool.filter( function ( r ) { return inGroup( r, group ) && ! r.older; } ), n = list.length, line = '';
		var total = list.reduce( function ( t, r ) { return t + ( Number( r.total ) || 0 ); }, 0 );
		var worth = d.prices && n ? ' &middot; ' + esc( money( total ) ) : '';
		if ( one() ) { return '<strong>' + estimatesOf( n ) + '</strong>' + findWords( find ) + worth; }
		if ( group === 'open' ) {
			var seen = list.filter( function ( r ) { return Number( r.st ) === 3; } ).length, unsent = list.filter( function ( r ) { return Number( r.st ) === 1; } ).length;
			var rest = pool.filter( function ( r ) { return inGroup( r, 'resting' ); } ).length, extra = [];
			if ( seen ) { extra.push( H( '%s viewed by the customer', seen ) ); }
			if ( unsent ) { extra.push( H( '%s not sent yet', unsent ) ); }
			if ( rest ) { extra.push( H( '%s resting, not counted here', rest ) ); }
			line = '<strong>' + ( n === 1 ? H( '%s open estimate', n ) : H( '%s open estimates', n ) ) + '</strong>' + findWords( find ) + worth + sub( extra ) + ( String( find || '' ).trim() ? '' : leftWords( d, pool ) );
		} else if ( group === 'apart' ) {
			line = '<strong>' + ( n === 1 ? H( '%s estimate is not in the billing system', n ) : H( '%s estimates are not in the billing system', n ) ) + '</strong>' + findWords( find )
				+ ( n ? sub( [ H( 'Not taken by the billing system when made, so in no figure here. Open one and approve it to try again.' ) ] ) : '' );
		} else if ( group === 'stub' ) {
			line = '<strong>' + ( n === 1 ? H( '%s estimate needs a price', n ) : H( '%s estimates need a price', n ) ) + '</strong>' + findWords( find ) + ( n ? sub( [ H( 'Press one to price it.' ) ] ) : '' );
		} else if ( group === 'accepted' ) {
			line = '<strong>' + ( n === 1 ? H( '%s accepted estimate', n ) : H( '%s accepted estimates', n ) ) + '</strong>, ' + H( 'not invoiced yet' ) + findWords( find ) + worth + sub( [ H( 'Among the most recent estimates.' ) ] );
		} else if ( group === 'recent' ) {
			line = '<strong>' + ( String( find || '' ).trim() ? estimatesOf( n ) : H( 'The %s most recent', n ) ) + '</strong>' + findWords( find ) + ', ' + H( 'any status, everyone\'s' );
		} else {
			line = '<strong>' + estimatesOf( n ) + '</strong> ' + H( 'under %s', nameOf( one() ? ONE : GROUPS, group ) ) + findWords( find );
		}
		if ( d.more && group !== 'accepted' && group !== 'recent' ) { line += sub( [ H( 'Counted from the newest open estimates. Older ones are not listed.' ) ] ); }
		return line;
	}

	/** What the list says about the estimates that came from the billing system: how many, how old the copy is, or why none. */
	function billingWords( b, drawn, group ) {
		if ( ! b ) { return ''; }
		if ( b.why ) {
			return b.why === 'read_failed'
				? T( 'Estimates made in the billing system itself are not in this list: this site\'s copy of them could not be read just now.' )
				: T( 'Estimates made in the billing system itself are not in this list yet: this site keeps no copy of them. The Chat app keeps one once it has read the billing system\'s history (Zorderz → Settings, Stored-data ledger).' );
		}
		var months = Math.max( 1, Math.round( ( Number( b.days ) || 400 ) / 30.44 ) ), live = group !== 'accepted' && group !== 'recent';
		var here = ! drawn ? '' : ( live
			? ( drawn === 1 ? T( '%1$s estimate here was made in the billing system, not in this app (those of the last %2$s months).', drawn, months ) : T( '%1$s estimates here were made in the billing system, not in this app (those of the last %2$s months).', drawn, months ) )
			: ( drawn === 1 ? T( '%s estimate here was made in the billing system, not in this app.', drawn ) : T( '%s estimates here were made in the billing system, not in this app.', drawn ) ) ) + ' ';
		var copy = here
			? ( b.as_of_text ? T( 'Estimates made there come from this site\'s copy, last updated %s.', b.as_of_text ) : T( 'Estimates made there come from this site\'s copy.' ) )
			: ( b.as_of_text ? T( 'Estimates made in the billing system come from this site\'s copy, last updated %s.', b.as_of_text ) : T( 'Estimates made in the billing system come from this site\'s copy.' ) );
		return here + copy
			+ ( b.cut && live ? ' ' + T( 'There are more open ones there than fit here: these are the newest.' ) : '' );
	}

	/* ------------------------------------------------------------------ the invoices */

	var VIEWS = [
		[ 'owed', T( 'Owed' ) ], [ 'unpaid', T( 'Nothing paid' ) ], [ 'deposit', T( 'Deposit paid' ) ], [ 'part', T( 'Part paid' ) ],
		[ 'overdue', T( 'Overdue' ) ], [ 'paid', T( 'Paid' ) ], [ 'draft', T( 'Drafts' ) ], [ 'all', T( 'All' ) ]
	];
	function inView( r, v ) {
		var owes = r.state !== 'draft' && Number( r.owed ) > 0.004;
		if ( v === 'owed' ) { return owes; }
		if ( v === 'unpaid' ) { return r.state === 'unpaid' && owes; }
		if ( v === 'overdue' ) { return !! r.overdue; }
		return v === 'all' || r.state === v;   // deposit, part, paid, draft: the server's word for it, nothing wider
	}
	function invoiceMatches( r, find ) { return matches( [ r.customer, r.number, r.sp, r.area, r.item ].join( ' ' ), find ); }

	/** What is paid and what is owed, as two short phrases. */
	function payWords( r ) {
		var total = Number( r.total ) || 0, paid = Number( r.paid ) || 0, owed = Number( r.owed ) || 0;
		if ( r.state === 'draft' ) { return [ T( 'Not sent yet' ), '' ]; }
		if ( r.state === 'paid' ) {
			// Nothing is owed. With a payment on it that is "Paid in full"; with none recorded (a credit, a discount to
			// nothing) it is only "Nothing owed": the list never says a payment was made that it cannot see.
			return [ paid > 0.004 ? ( r.paid_on_text ? T( 'Paid in full on %s', r.paid_on_text ) : T( 'Paid in full' ) )
				: ( r.paid_on_text ? T( 'Nothing owed on %s', r.paid_on_text ) : T( 'Nothing owed' ) ), '' ];
		}
		if ( r.state === 'deposit' || r.state === 'part' ) {
			var share = ( total > 0 ? Math.round( paid / total * 100 ) : 0 ) + '%';
			return [ r.state === 'deposit' ? T( 'Deposit paid %1$s (%2$s)', money( paid ), share ) : T( 'Paid %1$s (%2$s)', money( paid ), share ), T( '%s owed', money( owed ) ) ];
		}
		return owed > 0.004 ? [ T( 'Nothing paid yet' ), T( '%s owed', money( owed ) ) ] : [ T( 'Nothing owed' ), '' ];
	}
	function invoiceHtml( r ) {
		var total = Number( r.total ) || 0, paid = Number( r.paid ) || 0, pay = payWords( r );
		var words = { paid: T( 'Paid' ), deposit: T( 'Deposit paid' ), part: T( 'Part paid' ), unpaid: r.unsent ? T( 'Not sent yet' ) : r.seen ? T( 'Viewed' ) : T( 'Sent' ), draft: T( 'Draft' ) };
		var pct = r.state === 'paid' ? 100 : ( total > 0 && r.state !== 'draft' ? Math.max( 0, Math.min( 100, Math.round( paid / total * 100 ) ) ) : 0 );
		return '<div class="zest-fu-card zest-bk-item" data-state="' + esc( r.state ) + '">'
			+ '<div class="zest-row zest-bk-row" data-inv="' + esc( r.id ) + '"' + ( r.of ? ' data-of="' + esc( r.of ) + '"' : '' ) + ' data-number="' + esc( r.number ) + '" role="button" tabindex="0">'
			+ '<div class="zest-bk-main"><div class="zest-row-name">' + esc( r.customer || T( 'Invoice' ) ) + '</div>'
			+ facts( { sp_code: r.sp, area: r.area, main_item: r.item, more_items: r.more } )
			+ '<div class="zest-row-sub">' + esc( r.number ? '#' + r.number : T( 'no number yet' ) ) + ( r.issued_text ? ' &middot; ' + esc( r.issued_text ) : '' ) + '</div>'
			+ '<div class="zest-bk-pay"><span class="zest-bk-bar" aria-hidden="true"><span class="zest-bk-fill" style="width:' + pct + '%"></span></span>'
			+ '<span><strong>' + esc( pay[ 0 ] ) + '</strong>' + ( pay[ 1 ] ? ' &middot; ' + esc( pay[ 1 ] ) : '' ) + '</span></div>'
			+ ( r.overdue && r.due_text ? '<div class="zest-bk-late">' + H( 'Was due %s', r.due_text ) + '</div>' : '' ) + '</div>'
			+ '<div class="zest-bk-right"><span class="zest-bk-amt">' + esc( money( total ) ) + '</span><span class="zest-badge">' + esc( words[ r.state ] || '' ) + '</span>'
			+ ( r.overdue ? '<span class="zest-badge zest-bk-alert">' + H( 'Overdue' ) + '</span>' : '' ) + ( r.desk ? '<span class="zest-badge">' + H( 'Document desk' ) + '</span>' : '' ) + '</div></div></div>';
	}
	/** What the Document desk has to do with this list; '' where the business has never used it. */
	function deskWords( d ) {
		var k = d.desk || {}, n = Number( k.n ) || 0, u = Number( k.unchecked ) || 0;
		if ( k.state === 'unread' ) { return T( 'The Document desk\'s invoices could not be read just now, so they are not in this list or its totals. Press Refresh.' ); }
		if ( k.state === 'closed' ) { return T( 'Invoices made at the Document desk are not in this list or its totals: the desk is off, or this account does not use it.' ); }
		var made = ! n ? '' : ( d.connected
			? ( n === 1 ? T( '%s invoice here was made at the Document desk and is not in this site\'s copy of the billing system yet.', n ) : T( '%s invoices here were made at the Document desk and are not in this site\'s copy of the billing system yet.', n ) )
			: ( n === 1 ? T( '%s invoice here was made at the Document desk.', n ) : T( '%s invoices here were made at the Document desk.', n ) ) );
		var out = ! u ? '' : ( u === 1 ? T( '%s invoice of the Document desk could not be checked just now and is left out.', u ) : T( '%s invoices of the Document desk could not be checked just now and are left out.', u ) );
		return made + ( made && out ? ' ' : '' ) + out;
	}
	function invoiceSummary( d, pool, find ) {
		function some( v ) { return pool.filter( function ( r ) { return inView( r, v ); } ); }
		function owes( list ) { return list.reduce( function ( t, r ) { return t + ( Number( r.owed ) || 0 ); }, 0 ); }
		var owing = some( 'owed' ), dep = some( 'deposit' ).length, part = some( 'part' ).length, late = some( 'overdue' ), extra = [];
		if ( dep ) { extra.push( H( '%s with a deposit paid', dep ) ); }
		if ( part ) { extra.push( H( '%s part paid', part ) ); }
		if ( late.length ) { extra.push( H( '%1$s overdue (%2$s)', late.length, money( owes( late ) ) ) ); }
		// more_owed: the list could not carry every invoice that owes, so what is here is the least it can be
		var k = owing.length, sum = money( owes( owing ) );
		return '<strong>' + ( d.more_owed ? ( k === 1 ? H( 'At least %1$s invoice owes %2$s', k, sum ) : H( 'At least %1$s invoices owe %2$s', k, sum ) )
			: ( k === 1 ? H( '%1$s invoice owes %2$s', k, sum ) : H( '%1$s invoices owe %2$s', k, sum ) ) ) + '</strong>' + findWords( find ) + sub( extra );
	}
	function invoiceFoot( d, stale ) {
		var w = stale ? T( 'Refresh did not get through just now: this is the list from before.' ) + ' ' : '';
		if ( d.copy ) {
			w += ( d.as_of_text ? T( 'From this site\'s copy of the billing system, last updated %s.', d.as_of_text ) : T( 'From this site\'s copy of the billing system.' ) ) + ' ';
		} else if ( d.connected ) {
			w += d.own ? T( 'Only the invoices made in this app: this site keeps no copy of the billing system\'s yet.' ) + ' ' : '';
		}
		w += T( 'Invoices from the last 13 months, and older ones that still owe money.' );
		if ( d.more ) { w += ' ' + ( d.more_owed ? T( 'There are more than fit here: the oldest are not listed.' ) : T( 'There are more than fit here: the oldest paid ones are not listed.' ) ); }
		if ( deskWords( d ) ) { w += ' ' + deskWords( d ); }
		if ( d.copy && d.lines === false ) { w += ' ' + T( 'The salesperson, place and item come from the Charts app\'s copy, which is not on this site.' ); }
		return w;
	}

	/* ------------------------------------------------------------------ one list on the screen */

	/**
	 * A list with its counts, its box and its rows. `o`: { action, start, defs( rows ), has( row, key ), match( row, find ),
	 * row( row, data ), summary( data, pool, key, find ), foot( data, drawn, key, stale ), after( listEl, data, reload ),
	 * alert, empty( data ), hint }.
	 */
	function makeList( o ) {
		var S = { data: null, view: o.start, find: '', shown: PAGE, loading: false, stale: false, els: null };

		function draw() {
			var d = S.data, el = S.els;
			if ( ! d || ! el ) { return; }
			var why = o.empty ? o.empty( d ) : '';
			if ( why ) {
				el.sum.innerHTML = ''; el.chips.innerHTML = ''; el.foot.textContent = '';
				el.list.innerHTML = '<div class="zest-empty">' + esc( why ) + '</div>';
				return;
			}
			var pool = ( d.rows || [] ).filter( function ( r ) { return o.match( r, S.find ); } ), counts = {}, defs = o.defs( d.rows || [], pool, S.view );
			defs.forEach( function ( g ) { counts[ g[ 0 ] ] = pool.filter( function ( r ) { return o.has( r, g[ 0 ] ) && ! r.older; } ).length; } );
			// The counts are drawn again on every press. Whoever pressed one with the keyboard stays on it.
			var at = document.activeElement, held = at && el.chips.contains( at ) ? at.getAttribute( 'data-bk' ) : '';
			el.chips.innerHTML = chipsHtml( defs, S.view, counts, o.alert );
			if ( held ) { var again = el.chips.querySelector( '[data-bk="' + held + '"]' ); if ( again ) { again.focus(); } }
			el.sum.innerHTML = o.summary( d, pool, S.view, S.find );
			var list = pool.filter( function ( r ) { return o.has( r, S.view ); } );
			if ( ! list.length ) {
				el.list.innerHTML = '<div class="zest-empty">' + ( S.find.trim() ? H( 'Nothing matches “%1$s” under %2$s.', S.find.trim(), nameOf( defs, S.view ) ) : H( 'Nothing under %s.', nameOf( defs, S.view ) ) ) + '</div>';
			} else {
				el.list.innerHTML = list.slice( 0, S.shown ).map( function ( r ) { return o.row( r, d ); } ).join( '' )
					+ ( list.length > S.shown ? '<button type="button" class="zest-btn zest-btn-secondary zest-bk-more">' + H( 'Show %1$s more (%2$s left)', Math.min( PAGE, list.length - S.shown ), list.length - S.shown ) + '</button>' : '' );
			}
			el.foot.textContent = o.foot( d, list, S.view, S.stale );
			if ( o.after ) { o.after( el.list, d, function () { load( true ); } ); }
		}

		function load( force ) {
			var el = S.els;
			if ( ! el || S.loading ) { return; }
			if ( S.data && ! force ) { draw(); return; }
			S.loading = true;
			if ( ! S.data ) { el.list.innerHTML = '<div class="zest-empty zest-loading">' + H( 'Loading…' ) + '</div>'; }
			ask( o.action ).then( function ( res ) {
				S.loading = false; S.stale = false; S.data = res || {};
				draw();
			} ).catch( function ( e ) {
				S.loading = false;
				if ( S.data ) { S.stale = true; draw(); return; }   // the list already on the screen stays, and says it is the old one
				el.sum.innerHTML = '<strong>' + H( 'The list could not be loaded.' ) + '</strong>';
				el.list.innerHTML = '<div class="zest-empty">' + esc( ( e && e.message ) || T( 'The connection dropped.' ) ) + ' <button type="button" class="zest-fu-link zest-bk-retry">' + H( 'Try again' ) + '</button></div>';
			} );
		}

		function make( tag, cls, parent ) { var e = document.createElement( tag ); e.className = cls; parent.appendChild( e ); return e; }

		/** Draw into this panel. `listEl`: the list element the page already has (else one is made). */
		function show( panel, listEl ) {
			if ( ! panel ) { return; }
			if ( ! S.els ) {
				if ( ! listEl ) { panel.innerHTML = ''; }
				var head = document.createElement( 'div' ); head.className = 'zest-bk-head';
				panel.insertBefore( head, listEl || null );
				var bar = make( 'div', 'zest-bk-find', head ), box = make( 'input', 'zest-input', bar ), again = make( 'button', 'zest-btn zest-btn-secondary', bar );
				box.type = 'search'; box.placeholder = o.hint; box.setAttribute( 'aria-label', o.hint );
				again.type = 'button'; again.textContent = T( 'Refresh' );
				var els = { chips: make( 'div', 'zest-bk-chips', head ), sum: make( 'div', 'zest-bk-sum', head ), list: listEl || make( 'div', 'zest-w-list', panel ), foot: make( 'div', 'zest-bk-foot', panel ) };
				els.sum.setAttribute( 'role', 'status' );
				els.chips.setAttribute( 'role', 'group' ); els.chips.setAttribute( 'aria-label', T( 'Show' ) );
				S.els = els;
				box.addEventListener( 'input', function () { S.find = box.value || ''; S.shown = PAGE; draw(); } );
				again.addEventListener( 'click', function () { load( true ); } );
				els.chips.addEventListener( 'click', function ( e ) {
					var b = e.target.closest ? e.target.closest( '.zest-bk-chip' ) : null;
					if ( b ) { S.view = b.getAttribute( 'data-bk' ); S.shown = PAGE; draw(); }
				} );
				els.list.addEventListener( 'click', function ( e ) {
					if ( ! e.target.closest ) { return; }
					if ( e.target.closest( '.zest-bk-retry' ) ) { load( true ); return; }
					if ( e.target.closest( '.zest-bk-more' ) ) {
						var was = S.shown;
						S.shown += PAGE;
						draw();
						var added = els.list.querySelectorAll( '.zest-bk-row' )[ was ];   // the button that was pressed is gone: the first row it added takes its place
						if ( added ) { added.focus(); }
						return;
					}
					openRow( e.target.closest( '.zest-bk-row' ) );
				} );
				els.list.addEventListener( 'keydown', function ( e ) {
					if ( ( e.key !== 'Enter' && e.key !== ' ' ) || ! e.target.classList || ! e.target.classList.contains( 'zest-bk-row' ) || e.target.getAttribute( 'data-id' ) ) { return; }
					e.preventDefault();
					openRow( e.target );
				} );
			}
			load( false );
		}

		/** A row that is not one of this app's estimates (dashboard.js opens those): a billing document, or this app's own invoice. */
		function openRow( el ) {
			if ( ! el || el.getAttribute( 'data-id' ) ) { return; }
			var inv = el.getAttribute( 'data-inv' ) || '', bill = el.getAttribute( 'data-bill' ) || '', own = /^own(\d+)$/.exec( inv ), num = el.getAttribute( 'data-number' ) || '';
			if ( /^deskd_/.test( inv ) ) {   // the desk opens on it: over this window, else on its own page (desk.js reads this once)
				if ( window.ZESTDeskLayer && window.ZESTDeskLayer.open( { doc: inv.slice( 4 ) }, function ( info ) { if ( info.did ) { load( true ); } } ) ) { return; }
				if ( typeof window.openApp === 'function' ) { window.ZESTDeskOpen = { id: inv.slice( 4 ), kind: 'invoice' }; window.openApp( 'document-desk' ); }
				return;
			}
			var of = parseInt( el.getAttribute( 'data-of' ), 10 ) || 0;
			if ( own && of && cfg().solo && window.ZESTDash ) {   // one person: what was paid, a reminder, and the paper are all on its estimate
				window.ZESTDash.openEstimate( of, '', { closed: function () { load( true ); } } );
				return;
			}
			if ( own ) {
				if ( cfg().invoiceView ) { window.open( cfg().invoiceView + own[ 1 ], '_blank', 'noopener' ); }
				return;
			}
			if ( ! /^\d+$/.test( inv || bill ) || ! window.ZESTDash ) { return; }
			// A change saved in that view is in the billing system at once and in this site's copy later: the list is read
			// again on the way back, and says how old it is.
			window.ZESTDash.openDocument( inv ? 'invoice' : 'estimate', { id: inv || bill, number: num }, function ( saved ) { if ( saved ) { load( true ); } } );
		}

		return { show: show, reload: function () { if ( S.els ) { load( true ); } }, state: S, draw: draw };
	}

	var estimates = makeList( {
		action: 'zest_book_estimates',
		start: one() ? 'recent' : 'open',
		hint: one() ? T( 'Name or number' ) : T( 'Find a name, number, salesperson or place' ),
		defs: function ( rows, pool, on ) { return estimateGroups( rows, on ); },
		has: inGroup,
		match: estimateMatches,
		row: function ( r, d ) { return estimateHtml( r, d.prices ); },
		summary: estimateSummary,
		foot: function ( d, list, group, stale ) {
			return ( stale ? T( 'Refresh did not get through just now: this is the list from before.' ) + ' ' : '' ) + billingWords( d.billing, list.filter( function ( r ) { return r.fb_only; } ).length, group );
		},
		after: function ( listEl, d, reload ) { if ( d.followups && window.ZESTFollowup ) { window.ZESTFollowup.decorate( listEl, d, reload ); } }
	} );

	var invoices = makeList( {
		action: 'zest_book_invoices',
		start: 'owed',
		alert: 'overdue',
		hint: one() ? T( 'Name or number' ) : T( 'Find a name, number, salesperson or place' ),
		// "Deposit paid" and "Part paid" are there only while something is (a business with no deposit limit has no deposits)
		defs: function ( rows, pool, on ) {
			if ( one() ) { return VIEWS.filter( function ( v ) { return [ 'owed', 'overdue', 'paid', 'all' ].indexOf( v[ 0 ] ) !== -1; } ); }
			return VIEWS.filter( function ( v ) { return ( v[ 0 ] !== 'part' && v[ 0 ] !== 'deposit' ) || v[ 0 ] === on || pool.some( function ( r ) { return inView( r, v[ 0 ] ); } ); } );
		},
		has: inView,
		match: invoiceMatches,
		row: invoiceHtml,
		summary: function ( d, pool, view, find ) { return invoiceSummary( d, pool, find ); },
		foot: function ( d, list, view, stale ) { return invoiceFoot( d, stale ); },
		empty: function ( d ) {
			if ( d.ready && one() && ! ( d.rows || [] ).length ) { return T( 'No invoices yet. Once a job is done, "Make the invoice" puts it here.' ); }
			if ( d.ready ) { return ( d.rows || [] ).length ? '' : T( 'No invoices yet.' ) + ( deskWords( d ) ? ' ' + deskWords( d ) : '' ); }
			return d.why === 'read_failed'
				? T( 'The invoice list could not be read just now. Press Refresh. An invoice can still be opened by its number under Documents.' )
				: T( 'This site keeps no copy of the billing system\'s invoices yet. The Chat app keeps one once it has read the billing system\'s history (Zorderz → Settings, Stored-data ledger). An invoice can be opened by its number under Documents.' );
		}
	} );

	window.ZESTBook = {
		history: function ( panel ) { estimates.show( panel, panel && panel.querySelector( '.zest-w-list' ) ); },
		invoices: function ( panel ) { invoices.show( panel ); },
		show: function ( panel ) { invoices.show( panel ); },
		reload: function () { estimates.reload(); invoices.reload(); },
		facts: facts,
		_: {
			inGroup: inGroup, estimateGroups: estimateGroups, estimateMatches: estimateMatches, estimateHtml: estimateHtml, estimateSummary: estimateSummary, billingWords: billingWords,
			inView: inView, invoiceMatches: invoiceMatches, invoiceHtml: invoiceHtml, invoiceSummary: invoiceSummary, invoiceFoot: invoiceFoot, deskWords: deskWords, payWords: payWords, estimates: estimates, invoices: invoices
		}
	};
}() );
