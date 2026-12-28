/**
 * "Add a passkey" on Zorderz -> Privacy View (zorderz/assets/js/passkey-admin.js): the administrator's own browser makes the
 * account's passkey. The script is the real one, and so is the PHP that answers it (support/passkey-endpoint.php). The
 * computer is a software one.
 *
 * Run: node --test tests/js/passkey-admin.test.mjs
 */
import assert from 'node:assert/strict';
import test from 'node:test';
import { Computer, php, sectionPage, site } from './support/passkey-browser.mjs';

const skip = php ? false : 'no PHP with OpenSSL here';
const AJAX = 'https://app.example.com/wp-admin/admin-ajax.php';

/** The section on a fresh site, opened by the administrator. */
function open( computer, more = {} ) {
	const s = site();
	const look = s.ask( { do: 'look' } );
	const page = sectionPage( { computer, accounts: [ { uid: 3, nonce: look.nonce } ], settings: { ajax: AJAX, site: 'Example Co', words: look.words }, answer: ( fields ) => s.ask( { do: 'admin', post: fields } ), ...more } );
	return { s, page, words: look.words };
}

for ( const [ name, kind ] of [ [ 'ES256', -7 ], [ 'RS256', -257 ] ] ) {
	test( `the administrator's computer makes the passkey, and the site keeps it (${ name })`, { skip }, async ( t ) => {
		const computer = new Computer( kind );
		const { s, page } = open( computer );
		t.after( s.close );
		await page.buttons[ 0 ].press();
		assert.equal( page.buttons[ 0 ].says(), 'Added. The account can now confirm its sign-ins with it.' );
		const now = s.ask( { do: 'look' } );
		assert.deepEqual( [ now.keys, now.held, now.events ], [ 1, true, [ 'added passkey 1' ] ], 'kept, and the account still waits' );
		assert.deepEqual( now.mails, [ '[Example Co] Devin Example: Passkey 1 was added', '[Example Co] Devin Example: Passkey 1 was added' ], 'both administrators are told' );
		assert.deepEqual( page.posts.map( ( p ) => p.names ), [ [ 'action', 'zdz_pk_uid', 'nonce' ], [ 'action', 'zdz_pk_uid', 'nonce', 'pk_client', 'pk_att' ] ] );
		assert.ok( page.posts.every( ( p ) => AJAX === p.url && 'POST' === p.method && 'same-origin' === p.credentials ) );
		const asked = computer.asked[ 0 ];
		assert.deepEqual( { ...asked.rp }, { name: 'Example Co' }, 'the business\'s own name, and this address' );
		assert.deepEqual( [ asked.user.name, asked.user.displayName, asked.user.id.byteLength ], [ 'devin.example', 'devin.example', 16 ] );
		assert.deepEqual( Array.from( asked.pubKeyCredParams, ( p ) => p.alg ), [ -7, -257 ] );
		assert.deepEqual( { ...asked.authenticatorSelection }, { authenticatorAttachment: 'platform', residentKey: 'preferred', userVerification: 'required' } );
		assert.deepEqual( [ asked.attestation, asked.timeout, asked.challenge.byteLength ], [ 'none', 90000, 32 ] );
		assert.deepEqual( page.went, [ 'https://app.example.com/wp-admin/admin.php?page=zdz-privacy-view' ], 'the page is opened again, not reloaded: a reload would send the last form twice' );
	} );
}

test( 'a computer that already holds the account\'s passkey says so', { skip }, async ( t ) => {
	const computer = new Computer();
	const { s, page, words } = open( computer );
	t.after( s.close );
	await page.buttons[ 0 ].press();
	page.buttons[ 0 ].disabled = false;   // the page opened again
	await page.buttons[ 0 ].press();
	assert.equal( page.buttons[ 0 ].says(), words.already );
	assert.equal( s.ask( { do: 'look' } ).keys, 1 );
} );

test( 'what goes wrong on the computer is said in plain words, and nothing is kept', { skip }, async ( t ) => {
	const computer = new Computer();
	const { s, page, words } = open( computer );
	t.after( s.close );
	for ( const [ says, key ] of [ [ 'NotAllowedError', 'cancelled' ], [ 'NotSupportedError', 'no_kind' ], [ 'SecurityError', 'wrong_place' ], [ 'constructor', 'trouble' ] ] ) {
		computer.says = says;
		await page.buttons[ 0 ].press();
		assert.equal( page.buttons[ 0 ].says(), words[ key ], says );
		assert.equal( page.buttons[ 0 ].disabled, false );
	}
	assert.equal( s.ask( { do: 'look' } ).keys, 0 );
} );

test( 'a refusal is shown in the site\'s own words', { skip }, async ( t ) => {
	const computer = new Computer();
	const { s, page } = open( computer );
	t.after( s.close );
	computer.origin = 'https://app.example.net';
	await page.buttons[ 0 ].press();
	assert.equal( page.buttons[ 0 ].says(), 'That answer came from another address.' );
	const other = open( computer, { accounts: [ { uid: 11, nonce: 'abcdef0123' } ] } );
	t.after( other.s.close );
	await other.page.buttons[ 0 ].press();
	assert.equal( other.page.buttons[ 0 ].says(), 'Only an administrator, signed in as themselves, can add a passkey, and only for an account in Privacy View.' );
	assert.equal( computer.asked.length, 1, 'and the computer is not asked' );
} );

test( 'each account\'s button works for that account, and speaks beside it', async () => {
	const settings = { ajax: '/a', words: { asking: 'Asking.', offline: 'Offline.' } };
	const page = sectionPage( { computer: new Computer(), accounts: [ { uid: 3, nonce: 'n3' }, { uid: 4, nonce: 'n4' } ], settings, answer: () => null } );
	await page.buttons[ 1 ].press();
	assert.deepEqual( page.posts.map( ( p ) => [ p.fields.zdz_pk_uid, p.fields.nonce ] ), [ [ '4', 'n4' ] ] );
	assert.deepEqual( page.buttons.map( ( b ) => b.says() ), [ '', 'Offline.' ] );
	assert.equal( page.buttons[ 1 ].disabled, false );
} );

test( 'a browser without passkeys says so and sends nothing', async () => {
	const page = sectionPage( { computer: new Computer(), accounts: [ { uid: 3, nonce: 'n' } ], settings: { words: { unsupported: 'Unsupported.' } }, answer: () => null, passkeys: false } );
	await page.buttons[ 0 ].press();
	assert.equal( page.buttons[ 0 ].says(), 'Unsupported.' );
	assert.deepEqual( page.posts, [] );
} );

test( 'the section the site draws and the script it loads agree', { skip }, async ( t ) => {
	const s = site();
	t.after( s.close );
	const drawn = s.ask( { do: 'section' } );
	if ( drawn.skip ) {
		t.skip( drawn.skip );
		return;
	}
	const tag = drawn.html.match( /<button\b[^>]*data-pk-admin="3"[^>]*>/ );
	assert.ok( tag, 'the button' );
	assert.match( drawn.html, /<span class="zdz-pk-admin-status" role="status" aria-live="polite">/ );
	const settings = JSON.parse( drawn.script.replace( /^window\.zdzPkAdmin = /, '' ).replace( /;$/, '' ) );
	assert.deepEqual( [ settings.ajax, settings.site ], [ AJAX, 'Example Co' ] );
	const used = [ 'asking', 'saving', 'added', 'not_started', 'not_added', 'cancelled', 'already', 'no_kind', 'wrong_place', 'trouble', 'unsupported', 'offline' ];
	assert.deepEqual( Object.keys( settings.words ).sort(), used.sort() );
} );
