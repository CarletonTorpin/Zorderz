/**
 * A page small enough to test the Route Planner's scripts on: elements made from innerHTML, the selectors those scripts use,
 * clicks that bubble, and a record of every request and of every app opened. No packages: Node's own modules only.
 */
import { readFileSync } from 'node:fs';
import { createContext, runInContext } from 'node:vm';

const ASSETS = new URL( '../../../zorderz-apps/apps/route-planner/assets/', import.meta.url );
const VOID = new Set( [ 'input', 'img', 'br', 'hr' ] );
const text = ( s ) => s.replace( /&lt;/g, '<' ).replace( /&gt;/g, '>' ).replace( /&quot;/g, '"' ).replace( /&#39;/g, '\'' ).replace( /&amp;/g, '&' );

class El {
	constructor( tag ) { this.tagName = tag.toUpperCase(); this.attrs = {}; this.kids = []; this.parentNode = null; this.on = {}; this.style = {}; this.value = ''; this.files = []; this.open = false; }
	get id() { return this.attrs.id || ''; }
	set id( v ) { this.attrs.id = v; }
	get className() { return this.attrs.class || ''; }
	set className( v ) { this.attrs.class = v; }
	get disabled() { return 'disabled' in this.attrs; }
	set disabled( v ) { if ( v ) { this.attrs.disabled = ''; } else { delete this.attrs.disabled; } }
	get classList() { return { toggle: () => {}, add: () => {}, remove: () => {}, contains: ( c ) => this.className.split( /\s+/ ).includes( c ) }; }
	get isConnected() { let n = this; while ( n.parentNode ) { n = n.parentNode; } return 'HTML' === n.tagName; }
	get textContent() { return this.kids.map( ( k ) => 'string' === typeof k ? k : k.textContent ).join( '' ); }
	set textContent( v ) { this.kids = [ String( v ) ]; }
	get innerHTML() { return this.html || ''; }
	set innerHTML( v ) { this.html = String( v ); this.kids = []; parse( this, this.html ); }
	getAttribute( k ) { return k in this.attrs ? this.attrs[ k ] : null; }
	setAttribute( k, v ) { this.attrs[ k ] = String( v ); }
	appendChild( k ) { k.parentNode = this; this.kids.push( k ); return k; }
	get firstChild() { return this.kids[ 0 ] || null; }
	replaceChild( k, was ) { this.kids[ this.kids.indexOf( was ) ] = k; k.parentNode = this; was.parentNode = null; return was; }
	remove() { if ( this.parentNode ) { this.parentNode.kids = this.parentNode.kids.filter( ( k ) => k !== this ); this.parentNode = null; } }
	contains( n ) { while ( n ) { if ( n === this ) { return true; } n = n.parentNode; } return false; }
	all() { return this.kids.flatMap( ( k ) => 'string' === typeof k ? [] : [ k, ...k.all() ] ); }
	is( sel ) {
		const m = /^([a-z0-9]*)((?:[#.][\w-]+|\[[\w-]+(?:="[^"]*")?\])*)$/i.exec( sel.trim() );
		if ( ! m ) { throw new Error( 'selector not known here: ' + sel ); }
		return ( ! m[ 1 ] || m[ 1 ].toUpperCase() === this.tagName ) && ( m[ 2 ].match( /[#.][\w-]+|\[[^\]]+\]/g ) || [] ).every( ( p ) => {
			if ( '#' === p[ 0 ] ) { return this.id === p.slice( 1 ); }
			if ( '.' === p[ 0 ] ) { return this.classList.contains( p.slice( 1 ) ); }
			const a = /^\[([\w-]+)(?:="([^"]*)")?\]$/.exec( p );
			return a[ 1 ] in this.attrs && ( undefined === a[ 2 ] || this.attrs[ a[ 1 ] ] === a[ 2 ] );
		} );
	}
	querySelectorAll( sel ) {
		return this.all().filter( ( e ) => sel.split( ',' ).some( ( one ) => {
			const parts = one.trim().split( /\s+/ );
			if ( ! e.is( parts.pop() ) ) { return false; }
			let up = e.parentNode;
			while ( parts.length && up ) { if ( up.is( parts[ parts.length - 1 ] ) ) { parts.pop(); } up = up.parentNode; }
			return ! parts.length;
		} ) );
	}
	querySelector( sel ) { return this.querySelectorAll( sel )[ 0 ] || null; }
	closest( sel ) { let n = this; while ( n ) { if ( n.is( sel ) ) { return n; } n = n.parentNode; } return null; }
	addEventListener( type, fn ) { ( this.on[ type ] = this.on[ type ] || [] ).push( fn ); }
	fire( type, more ) {
		const e = Object.assign( { type, target: this, preventDefault() {} }, more );
		for ( let n = this; n; n = n.parentNode ) { ( n.on[ type ] || [] ).slice().forEach( ( fn ) => fn( e ) ); }
	}
	click() { if ( ! this.disabled ) { this.clicks = ( this.clicks || 0 ) + 1; this.fire( 'click' ); } }
	focus() {}
	scrollIntoView() { this.seen = true; }
}

function parse( root, html ) {
	const at = [ root ];
	let read = 0;
	for ( const m of html.matchAll( /<\/([a-z0-9]+)>|<([a-z0-9]+)((?:\s+[\w-]+(?:=(?:"[^"]*"|[^\s"'>]+))?)*)\s*\/?>|([^<]+)/gi ) ) {
		if ( m.index !== read ) { break; }
		read += m[ 0 ].length;
		const top = at[ at.length - 1 ];
		if ( m[ 1 ] ) { if ( top.tagName !== m[ 1 ].toUpperCase() ) { throw new Error( 'badly nested: </' + m[ 1 ] + '> closes <' + top.tagName + '>' ); } at.pop(); continue; }
		if ( m[ 4 ] ) { top.kids.push( text( m[ 4 ] ) ); continue; }
		const el = new El( m[ 2 ] );
		for ( const a of m[ 3 ].matchAll( /([\w-]+)(?:=(?:"([^"]*)"|([^\s"'>]+)))?/g ) ) { el.attrs[ a[ 1 ] ] = text( a[ 2 ] || a[ 3 ] || '' ); }
		el.open = 'open' in el.attrs;
		el.value = el.attrs.value || '';
		top.appendChild( el );
		if ( ! VOID.has( m[ 2 ].toLowerCase() ) ) { at.push( el ); }
	}
	if ( read < html.length ) { throw new Error( 'a stray "<" at: ' + html.slice( read, read + 40 ) ); }   // text that was never escaped
	if ( at.length > 1 ) { throw new Error( 'never closed: <' + at[ at.length - 1 ].tagName + '>' ); }
}

/**
 * A page with these scripts on it. answers: what the site answers, 'GET mkt' or 'POST mkt/5/undo' => a value, a function of the
 * body, or an Error to refuse with. config: ZRP_CONFIG. win: anything else on window.
 */
export function page( scripts, { answers = {}, config = {}, win = {}, units = 'us', camera = true } = {} ) {
	const html = new El( 'html' ), body = html.appendChild( new El( 'body' ) ), asked = [], opened = [], timers = [], order = [];
	const document = {
		documentElement: html, body, activeElement: body, on: {},
		createElement: ( t ) => new El( t ),
		getElementById: ( id ) => html.querySelector( '#' + id ),
		querySelector: ( s ) => html.querySelector( s ),
		querySelectorAll: ( s ) => html.querySelectorAll( s ),
		addEventListener( type, fn ) { ( this.on[ type ] = this.on[ type ] || [] ).push( fn ); },
		dispatch( type, detail ) { ( this.on[ type ] || [] ).slice().forEach( ( fn ) => fn( { type, detail } ) ); },
	};
	const reply = ( method, path, sent ) => {
		asked.push( { path: method + ' ' + path, body: sent } );
		order.push( method + ' ' + path );
		const a = answers[ method + ' ' + path ];
		return 'function' === typeof a ? a( sent ) : a;
	};
	const api = ( path, opts ) => {
		const a = reply( ( opts && opts.method ) || 'GET', path, opts && opts.body );
		return a instanceof Error ? Promise.reject( a ) : Promise.resolve( a );
	};
	const window = {
		document, ZRP_CONFIG: Object.assign( { rest: 'https://app.example.com/wp-json/zorderz/v1/route-planner/', nonce: 'n1', ajax: 'https://app.example.com/wp-admin/admin-ajax.php' }, config ),
		ZDZ: { ui: { units: () => units, locale: () => 'en-US' } },
		location: { origin: 'https://app.example.com' },
		navigator: { geolocation: null, userAgent: 'test' },
		setTimeout: ( fn, ms ) => timers.push( { fn, ms } ), clearTimeout() {}, setInterval() {}, clearInterval() {},
		localStorage: { getItem: () => null, setItem() {}, removeItem() {} },
		addEventListener() {}, console, Promise, Object, Array, Date, Math, JSON, FormData: class { constructor() { this.sent = {}; } append( k, v ) { this.sent[ k ] = v; } },
		crypto: { getRandomValues: ( b ) => b.fill( 7 ) }, Uint8Array,
		fetch: async ( url, init = {} ) => {
			const path = url.replace( window.ZRP_CONFIG.rest, '' ), a = reply( init.method || 'GET', path, init.body && init.body.sent ? init.body.sent : ( init.body ? JSON.parse( init.body ) : undefined ) );
			const r = a && a.http ? a : { http: 200, json: a };
			return { ok: r.http < 400, status: r.http, headers: { get: () => '' }, json: async () => r.json, text: async () => r.text || '' };
		},
	};
	if ( camera ) { window.Bridge = { loadApp( app, options ) { opened.push( { app, options } ); order.push( 'open ' + app ); document.dispatch( 'zdz_app_launch', { appId: app, options } ); } }; }
	Object.assign( window, win );
	window.window = window;
	const context = createContext( window );
	const run = ( name ) => runInContext( readFileSync( new URL( name, ASSETS ), 'utf8' ), context, { filename: name } );
	scripts.forEach( run );
	return { window, document, body, asked, opened, order, timers, api, run, El };
}

/** Let every answer waiting land. */
export async function settle() { for ( let i = 0; i < 30; i++ ) { await Promise.resolve(); } await new Promise( ( go ) => setImmediate( go ) ); }

/** A log as the server sends it to this app's page. */
export function log( id, more = {} ) {
	const trailer = 'signs' !== more.kind;
	return Object.assign( {
		id, key: ( trailer ? 'trailer:' : 'signs:' ) + id, kind: trailer ? 'trailer' : 'signs', title: trailer ? 'Big trailer' : 'Yard signs', trailer: trailer ? 'big' : '', color: '', where: 'Example Pkwy & Model Rd', city: 'Exampleton',
		who: 'AE', mine: true, placed: 'today 9 am', due: 'Wed, Jan 7, 9 am', back: '', promoting: 'Lamp repair', status: 'out', section: 'now', overdue: false, incomplete: false, missing_what: '', line: '', left: '2 d left', out_for: '3 h',
		pin: [ 40, -90 ], next: { do: 'pickup', label: 'Pick up or move it', role: 'end' }, can: { act: true, pickup: true, undo: true, leave: false, again: false },
		count: trailer ? null : { total: 1, out: 1, back: 0, missing: 0, incomplete: 0, live: 1, planned: 0, asking: 0, due: 0 }, signs: trailer ? undefined : [],
	}, more );
}

/** What the panel starts from. */
export function start( more = {} ) {
	return Object.assign( {
		may: { log: 1, tow: 1, admin: 0 }, trailers: [ { key: 'big', name: 'Big trailer', brand: 'Example Co' }, { key: 'demo', name: 'Demo trailer', brand: '' } ], trailer: 'big',
		promote: [ 'Rug cleaning', 'Lamp repair' ], promoting: 'Rug cleaning', camera: 1, check: 1, days: { home: 14, world: 28 }, book: 0, today: '2026-01-05',
		designs: [ { key: 'corner', name: 'Corner sign', promotes: 'Lamp repair', free: 3, owned: 5 }, { key: 'yard', name: 'Small sign', promotes: 'Rug cleaning', free: null, owned: null } ], design: 'corner',
		see_mine: 0, front: 1, setup: '', list: { items: [], everyone: false, asks: [], undone: [] },
	}, more );
}
