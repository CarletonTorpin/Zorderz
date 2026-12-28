/**
 * The held page's script (zorderz/assets/js/passkey.js): one button asks the computer for the account's passkey and sends
 * its answer. The script is the real one, and so is the PHP that answers it (support/passkey-endpoint.php): the page, its
 * replies and the masking they go through. The computer is a software one.
 *
 * Run: node --test tests/js/passkey.test.mjs
 */
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { Computer, attr, heldPage, php, root, site } from './support/passkey-browser.mjs';

const skip = php ? false : 'no PHP with OpenSSL here';
const HEX = /^(?:[0-9a-f]{2})*$/;

/** A site whose account has $computer's passkey: added the way an administrator's browser does. */
function withPasskey( computer ) {
	const s = site();
	const nonce = s.ask( { do: 'look' } ).nonce;
	const ask = s.ask( { do: 'admin', post: { action: 'zdz_pk_admin_options', zdz_pk_uid: '3', nonce } } ).body.data;
	return computer.create( { publicKey: { rp: {}, user: { id: Buffer.from( ask.user_id, 'hex' ) }, challenge: Buffer.from( ask.challenge_token, 'hex' ), pubKeyCredParams: ask.algs.map( ( alg ) => ( { alg } ) ), excludeCredentials: [] } } ).then( ( cred ) => {
		const hex = ( b ) => Buffer.from( b ).toString( 'hex' );
		const r = s.ask( { do: 'admin', post: { action: 'zdz_pk_admin_register', zdz_pk_uid: '3', nonce, pk_client: hex( cred.response.clientDataJSON ), pk_att: hex( cred.response.attestationObject ) } } );
		assert.equal( r.body.success, true, JSON.stringify( r ) );
		computer.asked = [];
		return s;
	} );
}
const open = ( s, computer, more = {} ) => heldPage( s.ask( { do: 'page' } ).html, { computer, answer: ( fields ) => s.ask( { do: 'send', post: fields } ), ...more } );

for ( const [ name, kind ] of [ [ 'ES256', -7 ], [ 'RS256', -257 ] ] ) {
	test( `the button asks the computer, sends its answer and opens the app (${ name })`, { skip }, async ( t ) => {
		const computer = new Computer( kind );
		const s = await withPasskey( computer );
		t.after( s.close );
		const page = open( s, computer );
		assert.equal( s.ask( { do: 'look' } ).held, true );
		await page.button.press();
		assert.equal( page.says(), page.words.confirmed );
		assert.deepEqual( page.went, [ 'https://app.example.com/' ] );
		assert.equal( s.ask( { do: 'look' } ).held, false );
		assert.deepEqual( page.posts.map( ( p ) => p.names ), [ [ 'action', 'nonce' ], [ 'action', 'nonce', 'pk_id', 'pk_client', 'pk_auth', 'pk_sig', 'pk_user' ] ], 'exactly the fields the gate lets by' );
		for ( const p of page.posts ) {
			assert.deepEqual( [ p.url, p.method, p.credentials, p.type ], [ 'https://app.example.com/wp-admin/admin-ajax.php', 'POST', 'same-origin', 'application/x-www-form-urlencoded; charset=UTF-8' ] );
			assert.equal( p.fields.nonce, attr( page.main, 'data-nonce' ) );
		}
		assert.ok( Object.entries( page.posts[ 1 ].fields ).filter( ( [ k ] ) => k.startsWith( 'pk_' ) ).every( ( [ , v ] ) => HEX.test( v ) && v.length > 0 ), 'every value as hex' );
		const asked = computer.asked[ 0 ];
		assert.equal( asked.userVerification, 'required' );
		assert.equal( asked.timeout, 90000 );
		assert.deepEqual( asked.allowCredentials.map( ( c ) => [ c.type, Buffer.from( c.id ).equals( computer.id ) ] ), [ [ 'public-key', true ] ] );
		assert.equal( asked.challenge.byteLength, 32 );
		assert.equal( page.button.disabled, true, 'nothing more to press while the app opens' );
	} );
}

test( 'the computer says no: the page says so, sends nothing, and can be tried again', { skip }, async ( t ) => {
	const computer = new Computer();
	const s = await withPasskey( computer );
	t.after( s.close );
	const page = open( s, computer );
	for ( const [ says, key ] of [ [ 'NotAllowedError', 'cancelled' ], [ 'SecurityError', 'wrong_place' ], [ 'UnknownError', 'trouble' ] ] ) {
		computer.says = says;
		await page.button.press();
		assert.equal( page.says(), page.words[ key ], says );
		assert.equal( page.button.disabled, false );
	}
	assert.equal( page.posts.length, 3, 'three times a challenge, no answer' );
	assert.equal( s.ask( { do: 'look' } ).held, true );
	computer.says = '';
	await page.button.press();
	assert.equal( s.ask( { do: 'look' } ).held, false );
} );

test( 'a refused answer is shown in the site\'s own words', { skip }, async ( t ) => {
	const computer = new Computer();
	const s = await withPasskey( computer );
	t.after( s.close );
	const page = open( s, computer );
	computer.origin = 'https://app.example.net';
	await page.button.press();
	assert.equal( page.says(), 'That answer came from another address.' );
	assert.deepEqual( page.went, [] );
	assert.equal( page.button.disabled, false );
	assert.deepEqual( s.ask( { do: 'look' } ).events.slice( -1 ), [ 'failed: origin' ] );
} );

test( 'a page from another sign-in is told it is out of date', { skip }, async ( t ) => {
	const computer = new Computer();
	const s = await withPasskey( computer );
	t.after( s.close );
	const page = heldPage( s.ask( { do: 'page' } ).html.replace( /data-nonce="[^"]*"/, 'data-nonce="abcdef0123"' ), { computer, answer: ( fields ) => s.ask( { do: 'send', post: fields } ) } );
	await page.button.press();
	assert.equal( page.says(), 'This page is out of date. Reload it and try again.' );
	assert.deepEqual( computer.asked, [], 'the computer was not asked' );
} );

test( 'pressing twice asks once', { skip }, async ( t ) => {
	const computer = new Computer();
	const s = await withPasskey( computer );
	t.after( s.close );
	const page = open( s, computer );
	await page.button.press( 2 );
	assert.equal( page.posts.length, 2 );
	assert.equal( computer.asked.length, 1 );
} );

/* The rest needs no site: a page as the class writes it, with a made-up answer. */
const words = { asking: 'Asking.', checking: 'Checking.', confirmed: 'Confirmed.', not_started: 'Not started.', not_passed: 'Not passed.', cancelled: 'Cancelled.', wrong_place: 'Wrong place.', trouble: 'Trouble.', unsupported: 'Unsupported.', offline: 'Offline.' };
const html = ( button = '<button type="button" data-pk="get">Confirm</button>' ) => `<main id="zdz-pk" data-ajax="/a" data-home="/h" data-nonce="n" data-words="${ JSON.stringify( words ).replace( /"/g, '&quot;' ) }">${ button }</main>`;
const good = { status: 200, body: { success: true, data: { step: 'get', challenge_token: 'ab'.repeat( 32 ), ids: [ 'cd' ] } } };

test( 'a site that cannot be reached, or answers with something else, is said so', async () => {
	for ( const [ answer, says ] of [
		[ () => null, words.offline ],
		[ () => ( { status: 502, body: '<html>Bad gateway</html>' } ), words.not_started ],
		[ () => ( { status: 200, body: { success: true, data: { step: 'other' } } } ), words.not_started ],
		[ () => ( { status: 200, body: { success: true, data: { step: 'get', challenge_token: 'not hex', ids: [] } } } ), words.trouble ],
		[ ( f ) => ( 'zdz_pk_options' === f.action ? good : { status: 403, body: { success: false, data: {} } } ), words.not_passed ],
	] ) {
		const computer = new Computer();
		computer.get = async () => ( { rawId: new ArrayBuffer( 1 ), response: { clientDataJSON: new ArrayBuffer( 1 ), authenticatorData: new ArrayBuffer( 1 ), signature: new ArrayBuffer( 1 ), userHandle: null } } );
		const page = heldPage( html(), { computer, answer } );
		await page.button.press();
		assert.equal( page.says(), says );
		assert.equal( page.button.disabled, false );
		assert.deepEqual( page.went, [] );
	}
} );

test( 'a computer that sends no handle sends an empty one', async () => {
	const computer = new Computer();
	computer.get = async () => ( { rawId: new Uint8Array( [ 1, 171 ] ).buffer, response: { clientDataJSON: new Uint8Array( [ 2 ] ), authenticatorData: new Uint8Array( [ 3 ] ).buffer, signature: new Uint8Array( [ 4 ] ).buffer, userHandle: null } } );
	const page = heldPage( html(), { computer, answer: ( f ) => ( 'zdz_pk_options' === f.action ? good : { status: 200, body: { success: true, data: { step: 'done' } } } ) } );
	await page.button.press();
	const { action, nonce, ...sent } = page.posts[ 1 ].fields;
	assert.deepEqual( sent, { pk_id: '01ab', pk_client: '02', pk_auth: '03', pk_sig: '04', pk_user: '' } );
	assert.deepEqual( page.went, [ '/h' ] );
} );

test( 'a browser without passkeys says so, and only where there is a button to press', () => {
	const page = heldPage( html(), { computer: new Computer(), answer: () => null, passkeys: false } );
	assert.equal( page.says(), words.unsupported );
	assert.equal( page.button.disabled, true );
	assert.equal( heldPage( html( '' ), { computer: new Computer(), answer: () => null, passkeys: false } ).says(), '' );
} );

test( 'the script does nothing on another page', () => {
	assert.deepEqual( heldPage( '<p>Another page</p>', { computer: new Computer(), answer: () => null } ).posts, [] );
} );

test( 'the held page\'s script has no way to add a passkey', () => {
	const code = fs.readFileSync( path.join( root, 'zorderz/assets/js/passkey.js' ), 'utf8' ).replace( /\/\*[\s\S]*?\*\/|\/\/[^\n]*/g, '' );
	assert.doesNotMatch( code, /credentials\.create|zdz_pk_admin|attestation/ );
} );
