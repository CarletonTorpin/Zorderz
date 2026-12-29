/**
 * Zorderz' pages in wp-admin: a table that is wider than its place becomes a list, one block for each row, every value
 * under the name of its column (assets/css/admin-pages.css). A table that fits is left as it is, and it comes back when
 * the window grows. WordPress' own lists (wp-list-table) know this already.
 *
 * And what somebody typed is not lost when a form is refused: the boxes are remembered in this tab when a form is sent, and
 * if the page then comes back with a new error and other values, it offers to put them back. Nothing is put back unasked, a
 * password or a key (type=password) and a file are never remembered, and what was remembered is gone after the next page.
 */
( function () {
	'use strict';

	/** The names of a table's columns, one for each column: a head cell over two columns names both. */
	function columns( table ) {
		var names = [], row = table.tHead && table.tHead.rows[ table.tHead.rows.length - 1 ], i, n;
		for ( i = 0; row && i < row.cells.length; i++ ) {
			for ( n = 0; n < ( row.cells[ i ].colSpan || 1 ); n++ ) {
				names.push( row.cells[ i ].textContent.trim() );
			}
		}
		return names;
	}

	/** Give every value the name of its column. A cell over the whole row ("Nothing here yet.") has none. */
	function name( table ) {
		var names = columns( table ), b, r, c, at, row, cell;
		for ( b = 0; b < table.tBodies.length; b++ ) {
			for ( r = 0; r < table.tBodies[ b ].rows.length; r++ ) {
				row = table.tBodies[ b ].rows[ r ];
				for ( c = 0, at = 0; c < row.cells.length; c++ ) {
					cell = row.cells[ c ];
					if ( 1 === ( cell.colSpan || 1 ) && names[ at ] ) {
						cell.setAttribute( 'data-column', names[ at ] );
					}
					cell.classList.toggle( 'zdz-stack-empty', ! cell.textContent.trim() && ! cell.querySelector( 'input,select,textarea,button,img,svg,a' ) );
					at += cell.colSpan || 1;
				}
			}
		}
	}

	/** Does the table fit where it stands? One in a box that scrolls by itself does. */
	function fits( table ) {
		var box = table.parentElement, look = window.getComputedStyle( box ), room;
		if ( /auto|scroll/.test( look.overflowX ) ) {
			return true;
		}
		room = Math.min( box.clientWidth, document.documentElement.clientWidth ) - parseFloat( look.paddingLeft || 0 ) - parseFloat( look.paddingRight || 0 );
		return table.offsetWidth <= room + 1;
	}

	function look() {
		var all = document.querySelectorAll( '.wrap table.widefat:not(.wp-list-table)' ), i, table;
		for ( i = 0; i < all.length; i++ ) {
			table = all[ i ];
			table.classList.remove( 'zdz-stack' );
			if ( table.tHead && table.offsetWidth && ! fits( table ) ) {
				name( table );
				table.classList.add( 'zdz-stack' );
			}
		}
	}

	/* ── what was typed ── */

	var KEEP = 'zdz-typed', words = window.zdzAdminPages || {};

	/** This page, whatever else its address carries ("&settings-updated=true"). */
	function here() {
		return window.location.pathname + ( ( window.location.search || '' ).match( /[?&](?:page|post_type)=[^&]*/g ) || [] ).join( '' );
	}

	/** Every form on the page is known by its place: most of them have no name. */
	function forms() {
		return Array.prototype.slice.call( document.querySelectorAll( '.wrap form' ) );
	}

	function told() {
		return Array.prototype.map.call( document.querySelectorAll( '.notice-error, .notice-warning, div.error' ), function ( n ) { return n.textContent.trim(); } );
	}

	/** The boxes a person fills in, each as [ name, number of its kind, value ]. */
	function typed( form ) {
		var out = [], count = {}, i, e, tick;
		for ( i = 0; i < form.elements.length; i++ ) {
			e = form.elements[ i ];
			if ( ! e.name || e.disabled || /^(?:hidden|password|file|submit|button|reset|image|fieldset)$/.test( e.type ) ) {
				continue;
			}
			tick = 'checkbox' === e.type || 'radio' === e.type;
			count[ e.name ] = ( count[ e.name ] || 0 ) + 1;
			out.push( [ e.name, count[ e.name ], tick ? e.checked : e.value, e ] );
		}
		return out;
	}

	function remember( event ) {
		var at = forms().indexOf( event.target );
		if ( at < 0 || event.defaultPrevented ) {
			return;
		}
		try {
			window.sessionStorage.setItem( KEEP, JSON.stringify( { page: here(), at: at, told: told(), boxes: typed( event.target ).map( function ( b ) { return b.slice( 0, 3 ); } ) } ) );
		} catch ( e ) {} // a browser that keeps nothing: as before
	}

	/** The boxes that now hold something else than what was typed: [ [ element, value ], ... ]. */
	function changed( form, boxes ) {
		var had = {}, out = [];
		boxes.forEach( function ( b ) { had[ b[ 0 ] + '#' + b[ 1 ] ] = b[ 2 ]; } );
		typed( form ).forEach( function ( b ) {
			var was = had[ b[ 0 ] + '#' + b[ 1 ] ];
			if ( undefined !== was && was !== b[ 2 ] ) {
				out.push( [ b[ 3 ], was ] );
			}
		} );
		return out;
	}

	function putBack( list ) {
		var first = null;
		list.forEach( function ( l ) {
			var e = l[ 0 ], fold = e.closest ? e.closest( 'details' ) : null;
			if ( 'boolean' === typeof l[ 1 ] ) {
				e.checked = l[ 1 ];
			} else {
				e.value = l[ 1 ];
			}
			if ( fold ) {
				fold.open = true;
			}
			first = first || e;
		} );
		if ( first ) {
			first.focus();
		}
	}

	function offer() {
		var kept, form, list, fresh, box, p, button;
		try {
			kept = JSON.parse( window.sessionStorage.getItem( KEEP ) || 'null' );
			window.sessionStorage.removeItem( KEEP );
		} catch ( e ) {
			return;
		}
		if ( ! kept || ! words.kept || kept.page !== here() ) {
			return;
		}
		fresh = Array.prototype.filter.call( document.querySelectorAll( '.notice-error, .notice-warning, div.error' ), function ( n ) { return kept.told.indexOf( n.textContent.trim() ) < 0; } );
		form  = forms()[ kept.at ];
		list  = form && fresh.length ? changed( form, kept.boxes ) : [];
		if ( ! list.length ) {
			return;
		}
		box = document.createElement( 'div' );
		box.className = 'notice notice-info inline zdz-kept';
		p = document.createElement( 'p' );
		p.appendChild( document.createTextNode( words.kept + ' ' ) );
		button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'button';
		button.textContent = words.back;
		button.addEventListener( 'click', function () {
			box.remove();
			putBack( list );
		} );
		p.appendChild( button );
		box.appendChild( p );
		fresh[ fresh.length - 1 ].insertAdjacentElement( 'afterend', box );
	}

	var wait = 0, width = 0;
	function again() {
		if ( window.innerWidth === width ) {
			return; // a phone's address bar came or went
		}
		width = window.innerWidth;
		clearTimeout( wait );
		wait = setTimeout( look, 150 );
	}

	function start() {
		width = window.innerWidth;
		look();
		offer();
		document.addEventListener( 'submit', remember );
		window.addEventListener( 'resize', again );
		document.addEventListener( 'toggle', look, true ); // a table inside a fold has no width until it opens
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
	window.ZDZAdminPages = { look: look, offer: offer };
} )();
