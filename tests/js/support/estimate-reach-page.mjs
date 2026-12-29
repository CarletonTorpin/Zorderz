/*
 * A small page for the tests of Estimates' screens (reach.js, followup.js, widget.js, privacy-view.js, dashboard.js): elements made from the scripts' own
 * markup, events that travel as a browser's do, a clock the test turns by hand, and the parts of a browser those scripts
 * ask about what is on screen. Nothing here waits and nothing leaves the process.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const JS_DIR = path.join( path.dirname( fileURLToPath( import.meta.url ) ), '../../../zorderz-apps/apps/estimate/assets/js' );
const VOID = new Set( [ 'input', 'br', 'img', 'hr' ] );
const decode = s => s.replace( /&lt;/g, '<' ).replace( /&gt;/g, '>' ).replace( /&quot;/g, '"' ).replace( /&#39;/g, "'" ).replace( /&middot;/g, '·' ).replace( /&hellip;/g, '…' ).replace( /&amp;/g, '&' );

const encode = s => s.replace( /&/g, '&amp;' ).replace( /</g, '&lt;' ).replace( />/g, '&gt;' );

/** One simple selector: tag, .class, [attr], [attr="v"], :checked, joined; lists by comma, no combinators but a space. */
function matchesOne( el, sel ) {
	const parts = sel.match( /[a-z]+(?=[.[:]|$)|\.[\w-]+|\[[^\]]+\]|:checked|#[\w-]+/gi ) || [];
	return parts.length > 0 && parts.every( p => {
		if ( p[ 0 ] === '.' ) { return el.classList.contains( p.slice( 1 ) ); }
		if ( p[ 0 ] === '#' ) { return el.getAttribute( 'id' ) === p.slice( 1 ); }
		if ( p === ':checked' ) { return !! el.checked; }
		if ( p[ 0 ] === '[' ) {
			const m = p.match( /^\[([\w-]+)(?:="([^"]*)")?\]$/ );
			return el.hasAttribute( m[ 1 ] ) && ( m[ 2 ] === undefined || el.getAttribute( m[ 1 ] ) === m[ 2 ] );
		}
		return el.tagName === p.toLowerCase();
	} );
}
function matches( el, sel ) {
	return sel.split( ',' ).some( one => {
		const chain = one.trim().split( /\s+/ );
		if ( ! matchesOne( el, chain.pop() ) ) { return false; }
		let up = el.parentNode;
		while ( chain.length ) {
			while ( up && ! ( up instanceof El && matchesOne( up, chain[ chain.length - 1 ] ) ) ) { up = up.parentNode; }
			if ( ! up ) { return false; }
			chain.pop();
			up = up.parentNode;
		}
		return true;
	} );
}

export class El {
	constructor( page, tag ) {
		this.page = page; this.tagName = tag; this.nodes = []; this.parentNode = null; this.attrs = {}; this.on = []; this.style = {};
		this.value = ''; this.checked = false; this.disabled = false; this.readOnly = false; this.open = false; this.offscreen = false;
		const has = c => ( this.attrs.class || '' ).split( /\s+/ ).includes( c );
		this.classList = {
			contains: has,
			add: c => { if ( ! has( c ) ) { this.attrs.class = ( ( this.attrs.class || '' ) + ' ' + c ).trim(); } },
			remove: c => { this.attrs.class = ( this.attrs.class || '' ).split( /\s+/ ).filter( x => x !== c ).join( ' ' ); },
			toggle: ( c, on ) => { ( on === undefined ? ! has( c ) : on ) ? this.classList.add( c ) : this.classList.remove( c ); }
		};
	}
	get className() { return this.attrs.class || ''; }
	set className( v ) { this.attrs.class = String( v ); }
	get hidden() { return this.hasAttribute( 'hidden' ); }
	set hidden( v ) { if ( v ) { this.attrs.hidden = ''; } else { delete this.attrs.hidden; } }
	get id() { return this.attrs.id || ''; }
	get href() { return this.attrs.href || ''; }
	set href( v ) { this.attrs.href = String( v ); }
	get children() { return this.nodes.filter( n => n instanceof El ); }
	hasAttribute( k ) { return Object.prototype.hasOwnProperty.call( this.attrs, k ); }
	getAttribute( k ) { return this.hasAttribute( k ) ? this.attrs[ k ] : null; }
	setAttribute( k, v ) { this.attrs[ k ] = String( v ); }
	removeAttribute( k ) { delete this.attrs[ k ]; }
	get textContent() { return this.nodes.map( n => ( n instanceof El ? n.textContent : n ) ).join( '' ); }
	set textContent( v ) { this.clear(); this.html = null; this.nodes = [ String( v ) ]; }
	clear() { this.children.forEach( c => { c.parentNode = null; } ); this.nodes = []; }
	appendChild( c ) { c.parentNode = this; this.nodes.push( c ); return c; }
	removeChild( c ) { this.nodes = this.nodes.filter( n => n !== c ); c.parentNode = null; return c; }
	get innerHTML() { return this.html || encode( this.textContent ); }
	set innerHTML( v ) { this.clear(); this.html = String( v ); parse( this.page, this, this.html ); }
	insertAdjacentHTML( where, h ) { parse( this.page, this, h ); }
	all( out = [] ) { this.children.forEach( c => { out.push( c ); c.all( out ); } ); return out; }
	querySelectorAll( sel ) { return this.all().filter( e => matches( e, sel ) ); }
	querySelector( sel ) { return this.querySelectorAll( sel )[ 0 ] || null; }
	matches( sel ) { return matches( this, sel ); }
	closest( sel ) { for ( let e = this; e instanceof El; e = e.parentNode ) { if ( matches( e, sel ) ) { return e; } } return null; }
	contains( e ) { for ( ; e; e = e.parentNode ) { if ( e === this ) { return true; } } return false; }
	addEventListener( type, fn, opt ) { this.on.push( { type, fn, capture: opt === true || !! ( opt && opt.capture ) } ); }
	removeEventListener( type, fn, opt ) { const c = opt === true || !! ( opt && opt.capture ); this.on = this.on.filter( l => ! ( l.type === type && l.fn === fn && l.capture === c ) ); }
	focus() { this.page.document.activeElement = this; }
	/** Laid out: in the page, and neither it nor anything around it hidden. */
	laidOut() { for ( let e = this; e instanceof El; e = e.parentNode ) { if ( e.hidden || e.style.display === 'none' ) { return false; } if ( e === this.page.document.body ) { return true; } } return false; }
	getClientRects() { return this.laidOut() ? [ {} ] : []; }
	checkVisibility() { for ( let e = this; e instanceof El; e = e.parentNode ) { if ( e.style.visibility === 'hidden' ) { return false; } } return this.laidOut(); }
	getBoundingClientRect() { return this.offscreen ? { left: 10, top: 5000, width: 80, height: 44 } : { left: 10, top: 10, width: 80, height: 44 }; }
	dispatchEvent( ev ) { this.fire( ev.type ); return true; }
	click() { if ( this.tagName === 'a' ) { this.page.opened.push( this.href ); } else { this.fire( 'click' ); } }
	/** An event here, down through the page and up again. Returns the event. */
	fire( type, init = {} ) {
		const ev = Object.assign( { type, target: this, cancelable: true, defaultPrevented: false, stopped: false, now: false,
			preventDefault() { this.defaultPrevented = true; }, stopPropagation() { this.stopped = true; }, stopImmediatePropagation() { this.stopped = this.now = true; } }, init );
		const line = [ this.page.document ];
		const chain = [];
		for ( let e = this; e; e = e.parentNode ) { chain.unshift( e ); }
		if ( chain[ 0 ] === this.page.document.body ) { chain.unshift( ...line ); }
		const run = ( node, capture ) => node.on.slice().forEach( l => { if ( ! ev.now && l.type === type && l.capture === capture ) { l.fn.call( node, ev ); } } );
		for ( const n of chain ) { if ( ! ev.stopped ) { run( n, true ); } }
		for ( const n of chain.slice().reverse() ) { if ( ! ev.stopped ) { run( n, false ); } }
		return ev;
	}
}

function parse( page, into, html ) {
	const stack = [ into ];
	const re = /<(\/?)([a-z0-9]+)((?:\s+[\w-]+(?:=(?:"[^"]*"|[^\s">]+))?)*)\s*\/?>|([^<]+)|</gi;
	for ( let m; ( m = re.exec( html ) ); ) {
		const top = stack[ stack.length - 1 ];
		if ( ! m[ 2 ] ) { top.nodes.push( decode( m[ 4 ] || '<' ) ); continue; }
		if ( m[ 1 ] ) { if ( stack.length > 1 && top.tagName === m[ 2 ] ) { stack.pop(); } continue; }
		const el = top.appendChild( new El( page, m[ 2 ].toLowerCase() ) );
		for ( const a of m[ 3 ].matchAll( /([\w-]+)(?:=(?:"([^"]*)"|([^\s">]+)))?/g ) ) { el.attrs[ a[ 1 ] ] = decode( a[ 2 ] || a[ 3 ] || '' ); }
		el.value = el.attrs.value || '';
		el.checked = 'checked' in el.attrs;
		el.open = 'open' in el.attrs;
		if ( ! VOID.has( el.tagName ) ) { stack.push( el ); }
	}
}

/** A page with a clock, a store, the theme's kit and a server that answers what the test tells it to. */
export class Page {
	constructor() {
		this.opened = [];     // tel:, sms: and mailto: links the page pressed
		this.toasts = [];
		this.calls = [];      // every request: { action, ...fields }
		this.replies = {};    // action => data, a function of the request, or { fail: { message, ... }, kind }
		this.now = 1700000000000;
		this.timers = [];
		this.covered = null;  // an element laid over everything
		const page = this;
		const body = new El( this, 'body' );
		const node = { on: [] };
		this.document = Object.assign( node, {
			body, activeElement: null, visibilityState: 'visible',
			createElement: t => new El( page, t ),
			getElementById: id => body.all().find( e => e.id === id ) || null,
			querySelector: s => body.querySelector( s ), querySelectorAll: s => body.querySelectorAll( s ),
			addEventListener: El.prototype.addEventListener, removeEventListener: El.prototype.removeEventListener,
			hasFocus: () => ! page.elsewhere,
			elementFromPoint: () => page.covered || page.under()
		} );
		const kept = {};
		this.window = {
			on: [], addEventListener: El.prototype.addEventListener, innerWidth: 390, innerHeight: 844,
			sessionStorage: { getItem: k => ( k in kept ? kept[ k ] : null ), setItem: ( k, v ) => { kept[ k ] = String( v ); } },
			getComputedStyle: () => ( {} ),
			zestWidget: { nonce: 'page-nonce' },
			ZDZ: { ui: { toast: t => page.toasts.push( t ), loadingHtml: l => '<p>' + l + '</p>', ajax: ( action, fields ) => page.server( action, fields ) } }
		};
	}
	/** What is on top at the one point anything is asked about: Undo, when it is there and in sight. */
	under() { const u = this.document.body.querySelector( '[data-rc-act="undo"]' ); return u && u.laidOut() ? u : this.document.body; }
	server( action, fields ) {
		this.calls.push( Object.assign( { action }, fields ) );
		let r = this.replies[ action ];
		if ( typeof r === 'function' ) { r = r( fields ); }
		if ( r && r.then ) { return r; }
		if ( r && r.fail ) { return Promise.reject( Object.assign( new Error( r.fail.message || 'x' ), { kind: r.kind || 'response', body: r.kind ? null : { success: false, data: r.fail } } ) ); }
		return Promise.resolve( r === undefined ? {} : r );
	}
	last( action ) { return this.calls.filter( c => c.action === action ).pop() || null; }
	load( file ) {
		const src = fs.readFileSync( path.join( JS_DIR, file ), 'utf8' );
		const page = this;
		const clock = Object.assign( function () {}, { now: () => page.now } );
		const Clock = function ( ...a ) { return new Date( ...a ); };
		Clock.now = clock.now;
		const later = ( fn, ms, once ) => { page.timers.push( { fn, ms, once, at: page.now + ms, id: page.timers.length + 1 } ); return page.timers.length; };
		new Function( 'window', 'document', 'setInterval', 'clearInterval', 'setTimeout', 'Date', 'FormData', 'fetch', src ).call( this.window, this.window, this.document,
			( fn, ms ) => later( fn, ms, false ),
			id => { page.timers.forEach( t => { if ( t.id === id ) { t.gone = true; } } ); }, ( fn, ms ) => later( fn, ms, true ), Clock,
			class { constructor() { this.f = {}; } append( k, v ) { this.f[ k ] = v; } },
			( url, o ) => {
				const { action, nonce, ...rest } = o.body.f;
				const json = () => page.server( action, Object.assign( { nonce }, rest ) ).then( data => ( { success: true, data } ), err => err.body || Promise.reject( err ) );
				return Promise.resolve( { json, text: () => json().then( JSON.stringify ) } );
			} );
		return this.window;
	}
	/** Turn the clock on, running what falls due. */
	tick( ms ) {
		const end = this.now + ms;
		for ( ;; ) {
			const next = this.timers.filter( t => ! t.gone && t.at <= end ).sort( ( a, b ) => a.at - b.at )[ 0 ];
			if ( ! next ) { break; }
			this.now = next.at;
			next.at += next.ms;
			next.gone = next.once;
			next.fn();
		}
		this.now = end;
	}
	hide() { this.document.visibilityState = 'hidden'; this.document.on.filter( l => l.type === 'visibilitychange' ).forEach( l => l.fn() ); }
}

/** Let every answer already on its way arrive. */
export async function settled() { for ( let i = 0; i < 12; i++ ) { await Promise.resolve(); } }
