/*
 * The note under a field for a person's short code: a code that is also a word on paperwork (EA, NA, PO) says so while
 * it is typed. The words and what is said come from the server (ZDZ_Doc_Conventions::code_warnings(), window.zdzCodeNote).
 * On the user profile and on Zorderz → User Management, whose panel is drawn later: so one listener for the page.
 */
( function () {
	'use strict';
	var FIELDS = '#zdz_user_initials,#zdz_salesperson_initials,#zdz_profile_salesperson_code,#zdz-panel-initials';
	var words  = ( window.zdzCodeNote && window.zdzCodeNote.words ) || {};

	function note( input, make ) {
		var next = input.nextElementSibling;
		if ( next && next.hasAttribute( 'data-zdz-code-note' ) ) { return next; }
		if ( ! make ) { return null; }
		var p = document.createElement( 'p' );
		p.className = 'description';
		p.setAttribute( 'data-zdz-code-note', '' );
		p.setAttribute( 'role', 'status' );
		p.style.fontWeight = '600';
		input.parentNode.insertBefore( p, input.nextSibling );
		return p;
	}

	function look( input ) {
		var code = String( input.value || '' ).trim().toUpperCase();
		var say  = Object.prototype.hasOwnProperty.call( words, code ) ? String( words[ code ] ) : '';
		var p    = note( input, '' !== say );
		if ( p ) { p.textContent = say; p.hidden = '' === say; }
	}

	function on( e ) {
		var t = e.target;
		if ( t && t.matches && t.matches( FIELDS ) ) { look( t ); }
	}

	document.addEventListener( 'input', on );
	document.addEventListener( 'focusin', on );
	function start() { Array.prototype.forEach.call( document.querySelectorAll( FIELDS ), look ); }
	if ( 'loading' === document.readyState ) { document.addEventListener( 'DOMContentLoaded', start ); } else { start(); }
}() );
