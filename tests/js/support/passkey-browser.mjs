/**
 * A stand-in browser for the passkey scripts: just enough of a page, a fetch() that asks the real PHP class
 * (passkey-endpoint.php), and a software authenticator made from Node's own crypto. Keys are made fresh on every run.
 */
import { execFileSync } from 'node:child_process';
import crypto from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

const here = path.dirname( fileURLToPath( import.meta.url ) );
export const root = path.resolve( here, '../../..' );
export const ORIGIN = 'https://app.example.com';

/** Is there a PHP here to answer with? */
export const php = ( () => {
	try {
		execFileSync( 'php', [ '-r', 'exit( extension_loaded( "openssl" ) ? 0 : 1 );' ], { stdio: 'ignore' } );
		return true;
	} catch ( e ) {
		return false;
	}
} )();

/** One site, with its own state: ask( { do: 'page' } ). */
export function site() {
	const state = path.join( os.tmpdir(), 'zdz-pk-' + crypto.randomBytes( 6 ).toString( 'hex' ) + '.json' );
	const ask = ( req ) => JSON.parse( execFileSync( 'php', [ path.join( here, 'passkey-endpoint.php' ) ], { input: JSON.stringify( { state, ...req } ), encoding: 'utf8', stdio: [ 'pipe', 'pipe', 'ignore' ] } ) );
	ask( { do: 'start' } );
	return { ask, close: () => fs.rmSync( state, { force: true } ) };
}

const slice = ( b ) => b.buffer.slice( b.byteOffset, b.byteOffset + b.byteLength );
const b64u = ( b ) => Buffer.from( b ).toString( 'base64url' );
const sha = ( b ) => crypto.createHash( 'sha256' ).update( b ).digest();
export const fault = ( name ) => Object.assign( new Error( name ), { name } );

function cbor( v ) {
	const head = ( major, n ) => ( n < 24 ? Buffer.from( [ ( major << 5 ) | n ] ) : ( n < 256 ? Buffer.from( [ ( major << 5 ) | 24, n ] ) : Buffer.from( [ ( major << 5 ) | 25, n >> 8, n & 255 ] ) ) );
	if ( Number.isInteger( v ) ) {
		return v >= 0 ? head( 0, v ) : head( 1, -1 - v );
	}
	if ( Buffer.isBuffer( v ) ) {
		return Buffer.concat( [ head( 2, v.length ), v ] );
	}
	if ( 'string' === typeof v ) {
		return Buffer.concat( [ head( 3, Buffer.byteLength( v ) ), Buffer.from( v ) ] );
	}
	return Buffer.concat( [ head( 5, v.size ), ...[ ...v ].flatMap( ( [ k, x ] ) => [ cbor( k ), cbor( x ) ] ) ] );
}

/** A computer that keeps passkeys. kind: the only kind of key it makes (-7 or -257). says: what it answers with instead (an error's name). */
export class Computer {
	constructor( kind = -7 ) {
		this.kind = kind;
		this.id = crypto.randomBytes( 20 );
		this.keys = null;
		this.origin = ORIGIN;
		this.says = '';
		this.asked = [];
	}
	client( type, challenge ) {
		return Buffer.from( JSON.stringify( { type, challenge: b64u( Buffer.from( challenge ) ), origin: this.origin, crossOrigin: false } ) );
	}
	async create( { publicKey } ) {
		this.asked.push( publicKey );
		if ( this.says ) {
			throw fault( this.says );
		}
		if ( ! publicKey.pubKeyCredParams.some( ( p ) => p.alg === this.kind ) ) {
			throw fault( 'NotSupportedError' );
		}
		if ( this.keys && publicKey.excludeCredentials.some( ( c ) => Buffer.from( c.id ).equals( this.id ) ) ) {
			throw fault( 'InvalidStateError' );
		}
		this.keys = -7 === this.kind ? crypto.generateKeyPairSync( 'ec', { namedCurve: 'P-256' } ) : crypto.generateKeyPairSync( 'rsa', { modulusLength: 2048 } );
		const jwk = this.keys.publicKey.export( { format: 'jwk' } );
		const bytes = ( s ) => Buffer.from( s, 'base64url' );
		const cose = cbor( new Map( -7 === this.kind ? [ [ 1, 2 ], [ 3, -7 ], [ -1, 1 ], [ -2, bytes( jwk.x ) ], [ -3, bytes( jwk.y ) ] ] : [ [ 1, 3 ], [ 3, -257 ], [ -1, bytes( jwk.n ) ], [ -2, bytes( jwk.e ) ] ] ) );
		this.handle = Buffer.from( publicKey.user.id );
		const auth = Buffer.concat( [ sha( publicKey.rp.id || new URL( this.origin ).hostname ), Buffer.from( [ 0x45 ] ), Buffer.alloc( 20 ), Buffer.from( [ 0, this.id.length ] ), this.id, cose ] );
		return { rawId: slice( this.id ), response: { clientDataJSON: slice( this.client( 'webauthn.create', publicKey.challenge ) ), attestationObject: slice( cbor( new Map( [ [ 'fmt', 'none' ], [ 'attStmt', new Map() ], [ 'authData', auth ] ] ) ) ) } };
	}
	async get( { publicKey } ) {
		this.asked.push( publicKey );
		if ( this.says ) {
			throw fault( this.says );
		}
		const auth = Buffer.concat( [ sha( publicKey.rpId || new URL( ORIGIN ).hostname ), Buffer.from( [ 0x05 ] ), Buffer.alloc( 4 ) ] );
		const client = this.client( 'webauthn.get', publicKey.challenge );
		const sig = crypto.sign( 'sha256', Buffer.concat( [ auth, sha( client ) ] ), this.keys.privateKey );
		return { rawId: slice( this.id ), response: { clientDataJSON: slice( client ), authenticatorData: slice( auth ), signature: slice( sig ), userHandle: slice( this.handle ) } };
	}
}

const plain = ( s ) => s.replace( /&quot;/g, '"' ).replace( /&#0?39;/g, '\'' ).replace( /&lt;/g, '<' ).replace( /&gt;/g, '>' ).replace( /&amp;/g, '&' );
export const attr = ( tag, name ) => {
	const m = tag.match( new RegExp( '\\s' + name + '="([^"]*)"' ) );
	return m ? plain( m[ 1 ] ) : null;
};

/** A button of the page: press() clicks it, and settles once everything it set off has. */
function button( tag, more = {} ) {
	const b = { disabled: false, getAttribute: ( n ) => attr( tag, n ), clicks: [], addEventListener: ( type, fn ) => b.clicks.push( fn ), ...more };
	b.press = async ( times = 1 ) => {
		for ( let i = 0; i < times; i++ ) {
			b.clicks.forEach( ( fn ) => fn( { currentTarget: b } ) );
		}
		for ( let i = 0; i < 60; i++ ) {
			await new Promise( ( r ) => setImmediate( r ) );
		}
	};
	return b;
}

/**
 * Runs one of the theme's scripts in a page. answer( fields ): the site's reply, { status, body } (body: an object, or
 * the text of a page that is not JSON), or null when it cannot be reached. passkeys: false for a browser that has none.
 */
function run( file, { html, computer, answer, passkeys = true, window: more = {}, document: doc } ) {
	const posts = [];
	const went = [];
	const waits = [];
	const sandbox = {
		document: doc,
		navigator: passkeys ? { credentials: { get: ( o ) => computer.get( o ), create: ( o ) => computer.create( o ) } } : {},
		URLSearchParams, Uint8Array, ArrayBuffer, Array, Object, String, JSON, Error, Promise, parseInt,
		fetch: async ( url, init ) => {
			const body = new URLSearchParams( init.body );
			const fields = Object.fromEntries( body );
			posts.push( { url, method: init.method, credentials: init.credentials, type: init.headers[ 'Content-Type' ], names: [ ...body.keys() ], fields } );
			const r = answer( fields );
			if ( ! r ) {
				throw new TypeError( 'Failed to fetch' );
			}
			return { ok: r.status >= 200 && r.status < 300, status: r.status, text: async () => ( 'string' === typeof r.body ? r.body : JSON.stringify( r.body ) ) };
		},
	};
	sandbox.window = {
		...( passkeys ? { PublicKeyCredential: function () {} } : {} ),
		location: { href: ORIGIN + '/wp-admin/admin.php?page=zdz-privacy-view#top', replace: ( u ) => went.push( u ), reload: () => went.push( 'reload' ) },
		setTimeout: ( fn, ms ) => { waits.push( ms ); fn(); },
		...more,
	};
	vm.runInContext( fs.readFileSync( path.join( root, 'zorderz/assets/js', file ), 'utf8' ), vm.createContext( sandbox ), { filename: file } );
	return { posts, went, waits, html };
}

/** The held page, opened: its button, its status line, and what it sent and where it went. */
export function heldPage( html, options = {} ) {
	const main = ( html.match( /<main\b[^>]*>/ ) || [ '' ] )[ 0 ];
	const status = { textContent: '' };
	const buttons = [ ...html.matchAll( /<button\b[^>]*data-pk="[^>]*>/g ) ].map( ( m ) => button( m[ 0 ] ) );
	const el = { getAttribute: ( n ) => attr( main, n ), querySelector: ( s ) => ( '.zdz-pk-status' === s ? status : null ), querySelectorAll: ( s ) => ( 'button[data-pk]' === s ? buttons : [] ) };
	const page = run( 'passkey.js', { html, ...options, document: { getElementById: ( id ) => ( main && 'zdz-pk' === id ? el : null ) } } );
	return { ...page, button: buttons[ 0 ], says: () => status.textContent, words: main ? JSON.parse( attr( main, 'data-words' ) ) : {}, main };
}

/** The section on Zorderz -> Privacy View, opened. accounts: [ { uid, nonce } ], one "Add a passkey" button each. */
export function sectionPage( { accounts, settings, ...options } ) {
	const buttons = accounts.map( ( a ) => {
		const status = { textContent: '' };
		return button( ` data-pk-admin="${ a.uid }" data-nonce="${ a.nonce }"`, { says: () => status.textContent, parentNode: { querySelector: ( s ) => ( '.zdz-pk-admin-status' === s ? status : null ) } } );
	} );
	const page = run( 'passkey-admin.js', { ...options, window: { zdzPkAdmin: settings }, document: { title: 'Privacy View', querySelectorAll: ( s ) => ( 'button[data-pk-admin]' === s ? buttons : [] ) } } );
	return { ...page, buttons };
}
