/*
 * Zorderz Estimates - one document of the Document desk over the screen it was opened from: its email, its invoice, a payment
 * on it, its PDF. The screen in the layer is the desk's own (desk.js, ZESTDesk.mount()), with the desk's requests and rules;
 * nothing is drawn twice, and nobody has to look the paper up on the desk.
 *
 *   ZESTDeskLayer.can()                       is the desk on this page?
 *   ZESTDeskLayer.open( what, onClose )       what: { doc: the desk's id } or { old: { kind, id } } for a document of the billing
 *                                             system. onClose( { did } ): did, something was done to it meanwhile
 *
 * Back on the screen, the browser's or the phone's Back, or Escape closes it; what is typed there and not saved is asked about
 * first. The page underneath is out of reach while it is open: to Tab, to a screen reader, to a press.
 */
( function () {
	'use strict';

	var layer = null;

	function can() { return !! ( window.ZESTDesk && window.ZESTDesk.mount && window.zestDesk && window.zestDesk.nonce ); }

	function el( tag, cls ) {
		var n = document.createElement( tag );
		n.className = cls;
		return n;
	}

	/** An entry of its own in the browser's history: Back then closes the layer, not the app under it (app.js, "popstate"). */
	function enter( l ) {
		try { window.history.pushState( Object.assign( {}, window.history.state, { zestLayer: 1 } ), '' ); l.entry = true; } catch ( e ) { l.entry = false; }
	}

	/** The layer was closed on the screen: its entry goes too, and the shell takes no notice of that. */
	function spend( l ) {
		if ( ! l.entry ) { return; }
		l.entry = false;
		var B = window.Bridge;
		if ( B ) { B._skipPops = ( B._skipPops || 0 ) + 1; }
		try { window.history.back(); } catch ( e ) { if ( B ) { B._skipPops--; } }
	}

	/** Back of the browser or the phone: what the desk's own Back does. The entry is there again while the layer stays. */
	function popped() {
		var l = layer;
		if ( ! l || ! l.entry ) { return; }
		l.entry = false;
		l.leave();
		if ( layer === l ) { enter( l ); }
	}

	function shut( tell ) {
		var l = layer;
		if ( ! l ) { return; }
		layer = null;
		window.removeEventListener( 'popstate', popped );
		spend( l );
		l.covered.forEach( function ( n ) { n.inert = false; } );
		if ( l.box.parentNode ) { l.box.parentNode.removeChild( l.box ); }
		document.documentElement.classList.remove( 'zest-layer-open' );
		if ( l.last && l.last.isConnected && l.last.focus ) { l.last.focus( { preventScroll: true } ); }
		if ( tell && l.onClose ) { l.onClose( { did: l.drawn > 1 } ); }
	}

	function open( what, onClose ) {
		if ( ! can() || ! what || ! ( what.doc || what.old ) ) { return false; }
		shut( false );
		var box = el( 'div', 'zest-layer' ), root = el( 'div', 'zest-desk' ), me = { box: box, last: document.activeElement, onClose: onClose || null, covered: [], drawn: 0, entry: false, leave: function () { if ( desk ) { desk.leave(); } } }, desk = null;
		box.setAttribute( 'role', 'dialog' );
		box.setAttribute( 'aria-modal', 'true' );
		box.setAttribute( 'aria-label', window.ZESTDesk.say( 'title' ) );
		box.setAttribute( 'tabindex', '-1' );
		box.appendChild( root );
		layer = me;
		window.addEventListener( 'popstate', popped );
		enter( me );
		document.body.appendChild( box );
		document.documentElement.classList.add( 'zest-layer-open' );
		Array.prototype.forEach.call( document.body.children, function ( n ) {
			if ( n !== box && ! n.inert && ! /^(SCRIPT|STYLE|LINK)$/.test( n.tagName ) && n.id !== 'toast-container' ) { n.inert = true; me.covered.push( n ); }
		} );
		box.addEventListener( 'keydown', function ( e ) {
			if ( e.key !== 'Escape' ) { return; }
			e.stopPropagation();   // the sheet underneath stays open
			var t = e.target;
			if ( e.defaultPrevented || ! desk ) { return; }
			if ( t !== box && /^(INPUT|TEXTAREA|SELECT)$/.test( t.tagName ) ) { t.blur(); box.focus( { preventScroll: true } ); return; }   // out of a box first
			desk.leave();
		} );
		box.focus( { preventScroll: true } );
		desk = window.ZESTDesk.mount( root, what, function () { if ( layer === me ) { shut( true ); } }, function () { me.drawn++; } );
		return true;
	}

	window.ZESTDeskLayer = { can: can, open: open };
}() );
