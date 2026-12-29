/*
 * The Leads tab of Estimates.
 *
 *   Mine    the leads the Leads app gave this person. "Start an estimate" puts the customer on the first line of the New
 *           estimate box, above whatever stands there already, and opens it. The server remembers which lead it was: the
 *           estimate that is then made for that customer is the lead's.
 *   Queue   for administrators: the CRM's newest open leads. One press makes a $0 estimate for the salesperson that was picked.
 *
 * What a person may not see of a lead is taken out on the server. Its words come with the page (zestLeads.words), translated.
 */
( function () {
	'use strict';

	var W = ( window.zestLeads && window.zestLeads.words ) || {};
	var panel = null, view = '', seq = 0;

	function t( key, a, b ) { return String( W[ key ] || key ).replace( '%1$s', a ).replace( '%2$s', b ).replace( '%s', a ); }
	function el( tag, cls, text ) { var e = document.createElement( tag ); if ( cls ) { e.className = cls; } if ( text !== undefined ) { e.textContent = text; } return e; }
	function btn( text, cls, press ) { var b = el( 'button', 'zest-btn ' + cls, text ); b.type = 'button'; b.addEventListener( 'click', press ); return b; }

	function post( action, data ) {
		var cfg = window.zestWidget || {}, body = new FormData();
		body.append( 'action', action );
		body.append( 'nonce', cfg.nonce );
		Object.keys( data || {} ).forEach( function ( k ) { body.append( k, data[ k ] ); } );
		return fetch( cfg.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( r ) { return r.json(); } ).catch( function () { return null; } );
	}
	function why( res ) { return ( res && res.data && ( res.data.message || ( typeof res.data === 'string' && res.data ) ) ) || t( 'failed' ); }
	function show( node ) { panel.lastChild.innerHTML = ''; ( Array.isArray( node ) ? node : [ node ] ).forEach( function ( n ) { panel.lastChild.appendChild( n ); } ); }

	/* ---- the person's own ---- */

	function card( l ) {
		var name = [ l.first_name, l.last_name ].filter( Boolean ).join( ' ' ) || l.organization || t( 'noname' );
		var c = el( 'div', 'zest-lead' );
		c.appendChild( el( 'div', 'zest-row-name', name ) );
		c.appendChild( el( 'div', 'zest-row-sub', [ l.city, W[ 'is_' + l.contact_status ] || '', l.estimate ? t( 'has', l.estimate ) : '' ].filter( Boolean ).join( ' · ' ) ) );
		if ( l.purchase_summary ) { c.appendChild( el( 'div', 'zest-lead-why', l.purchase_summary ) ); }
		var acts = el( 'div', 'zest-lead-acts' );
		var go = btn( l.estimate ? t( 'another' ) : t( 'start' ), 'zest-btn-primary', function () { start( l, go, c ); } );
		go.setAttribute( 'aria-label', go.textContent + ': ' + name );
		acts.appendChild( go );
		[ [ l.phone && 'tel:' + String( l.phone ).replace( /[^0-9+]/g, '' ), 'call' ], [ l.email && 'mailto:' + l.email, 'email' ] ].forEach( function ( x ) {
			if ( ! x[ 0 ] ) { return; }
			var a = el( 'a', 'zest-btn zest-btn-secondary', t( x[ 1 ] ) );
			a.href = x[ 0 ];
			a.setAttribute( 'aria-label', a.textContent + ': ' + name );
			acts.appendChild( a );
		} );
		c.appendChild( acts );
		return c;
	}

	function say( box, text ) {
		var s = box.querySelector( '.zest-lead-say' ) || box.appendChild( el( 'div', 'zest-lead-say' ) );
		s.setAttribute( 'role', 'status' );
		s.textContent = text;
	}

	function start( l, go, box ) {
		var my = ++seq;
		go.disabled = true;
		post( 'zest_lead_start', { lead: l.id } ).then( function ( res ) {
			go.disabled = false;
			if ( ! res || ! res.success ) { say( box, why( res ) ); return; }
			if ( my !== seq ) { return; }   // another tab or another lead was opened meanwhile
			var root = document.getElementById( 'zest-widget' ), input = document.getElementById( 'zest-input' );
			var tab = root && root.querySelector( '.zest-w-tab[data-tab="new"]' );
			if ( ! input || ! tab ) { return; }
			root.dispatchEvent( new CustomEvent( 'zest_compose' ) );   // an estimate that is being looked at waits meanwhile
			var first = input.value.split( '\n' )[ 0 ];
			if ( first !== res.data.text ) { input.value = res.data.text + '\n' + input.value; }
			input.dispatchEvent( new CustomEvent( 'input' ) );
			tab.click();
			input.focus();
			if ( input.setSelectionRange ) { input.setSelectionRange( res.data.text.length + 1, res.data.text.length + 1 ); }   // under the customer, where the work is described
		} );
	}

	/* ---- the CRM's queue ---- */

	function row( l, people, me ) {
		var c = el( 'div', 'zest-lead' );
		c.appendChild( el( 'div', 'zest-row-name', l.name || t( 'noname' ) ) );
		c.appendChild( el( 'div', 'zest-row-sub', [ l.number ? t( 'number', l.number ) : '', l.milestone, l.appt_label ? l.appt_label : t( 'noappt' ) ].filter( Boolean ).join( ' · ' ) ) );
		if ( l.linked ) { c.appendChild( el( 'div', 'zest-row-sub', t( 'has', l.linked.est_num ) ) ); return c; }
		var acts = el( 'div', 'zest-lead-acts' ), pick = el( 'select', 'zest-input' );
		pick.setAttribute( 'aria-label', t( 'who' ) );
		[ { id: '', label: t( 'who' ) } ].concat( people ).forEach( function ( p ) {
			pick.appendChild( el( 'option', '', p.label ) ).value = String( p.id );
		} );
		pick.value = people.some( function ( p ) { return String( p.id ) === String( me ); } ) ? String( me ) : '';
		var go = btn( t( 'make' ), 'zest-btn-primary', function () {
			if ( ! pick.value ) { say( c, t( 'pickone' ) ); pick.focus(); return; }
			go.disabled = pick.disabled = true;
			say( c, t( 'making' ) );
			post( 'zest_lead_to_stub', { lead_id: l.id, assignee_id: pick.value } ).then( function ( res ) {
				if ( ! res || ! res.success ) { go.disabled = pick.disabled = false; say( c, why( res ) ); return; }
				acts.remove();
				say( c, res.data.message || t( 'made', res.data.estimate_num, res.data.assignee ) );
				var root = document.getElementById( 'zest-widget' );
				if ( root ) { root.dispatchEvent( new CustomEvent( 'zest_open_changed' ) ); }
			} );
		} );
		acts.appendChild( pick );
		acts.appendChild( go );
		c.appendChild( acts );
		return c;
	}

	/* ---- the tab ---- */

	var VIEWS = {
		mine: { ask: 'zest_my_leads', none: 'nomine', draw: function ( d ) { return ( d.leads || [] ).map( card ); } },
		queue: { ask: 'zest_list_ns_leads', none: 'noqueue', draw: function ( d ) { return ( d.leads || [] ).map( function ( l ) { return row( l, d.assignables || [], d.current_user ); } ); } }
	};

	function load( which ) {
		var my = ++seq;
		view = which;
		panel.querySelectorAll( '.zest-leads-view' ).forEach( function ( b ) { b.setAttribute( 'aria-pressed', b.getAttribute( 'data-view' ) === which ? 'true' : 'false' ); } );
		show( el( 'div', 'zest-empty zest-loading', t( 'loading' ) ) );
		post( VIEWS[ which ].ask ).then( function ( res ) {
			if ( my !== seq ) { return; }
			var cards = res && res.success ? VIEWS[ which ].draw( res.data || {} ) : null;
			show( cards && cards.length ? cards : el( 'div', 'zest-empty', cards ? t( VIEWS[ which ].none ) : why( res ) ) );
		} );
	}

	function open( p ) {
		var has = [ 'mine', 'queue' ].filter( function ( v ) { return p.getAttribute( 'data-' + v ) === '1'; } );
		if ( ! has.length ) { return; }
		if ( panel !== p || ! p.firstChild ) {
			panel = p;
			p.innerHTML = '';
			var bar = el( 'div', 'zest-leads-bar' );
			has.forEach( function ( v ) {
				if ( has.length < 2 ) { return; }
				var b = btn( t( v ), 'zest-btn-secondary zest-leads-view', function () { load( v ); } );
				b.setAttribute( 'data-view', v );
				bar.appendChild( b );
			} );
			p.appendChild( bar );
			p.appendChild( el( 'div', 'zest-w-list' ) ).setAttribute( 'aria-live', 'polite' );
			view = has[ 0 ];
		}
		load( view );
	}

	document.addEventListener( 'click', function ( e ) {
		var tab = e.target && e.target.closest ? e.target.closest( '#zest-widget .zest-w-tab' ) : null;
		if ( ! tab ) { return; }
		seq++;   // an answer to what was left behind is not drawn
		if ( tab.getAttribute( 'data-tab' ) === 'leads' ) { open( document.querySelector( '#zest-widget .zest-w-panel[data-panel="leads"]' ) ); }
	} );
}() );
