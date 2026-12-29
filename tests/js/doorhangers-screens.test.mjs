/*
 * What two of Doorhangers' screens say (zorderz-apps/apps/doorhangers/assets/app.js): the verdict on an address somebody
 * looks up, and which downloads are offered to whom. The functions are cut out of the script that ships.
 * Run: node --test tests/js/doorhangers-screens.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const SRC = readFileSync( fileURLToPath( new URL( '../../zorderz-apps/apps/doorhangers/assets/app.js', import.meta.url ) ), 'utf8' );
const lift = ( name ) => {
	const at = SRC.search( new RegExp( 'function ' + name + '\\s*\\(' ) );
	assert.notEqual( at, -1, 'app.js has a function ' + name );
	for ( let j = SRC.indexOf( '}', at ); j !== -1; j = SRC.indexOf( '}', j + 1 ) ) {
		try { new Function( SRC.slice( at, j + 1 ) ); return SRC.slice( at, j + 1 ); } catch ( e ) { /* not complete yet */ }
	}
	throw new Error( name + ' never closes' );
};

test( 'the verdict on an address: a house with a sign is never called likely', () => {
	const said = new Function( 'esc', 'nearbyHTML', 'fmtDate', 'fmtTime', lift( 'statusBadge' ) + lift( 'lookupResult' ) + 'return lookupResult;' )( ( s ) => String( s == null ? '' : s ), () => '', () => '', () => '' );
	const r = ( o ) => said( { status: 'likely', parsed: { number: '5', street: 'Oak Avenue' }, matches: [], streets: [], upcoming: [], ...o } );
	const sign = { noted: '2026-01-02', address: '5 Oak Avenue' };
	assert.match( r( {} ), /Likely/ );
	assert.match( r( { no_solicit: sign } ), /No hanger left here/ );
	assert.doesNotMatch( r( { no_solicit: sign } ), /Likely/ );
	assert.match( r( { no_solicit: sign, status: 'delivered' } ), /Delivered/, 'one that got a hanger before the sign was noted did get it' );
	assert.match( r( { status: 'street_partial' } ), /this house is not/ );
} );

test( 'the full backup is offered to an administrator only, as the server gives it', () => {
	const drawn = ( isAdmin ) => {
		const main = { innerHTML: '', querySelector: () => null, querySelectorAll: () => [] };
		try { new Function( 'main', 'C', 'url', 'esc', 'S', 'pcSay', lift( 'renderExport' ) + 'renderExport(main);' )( main, { nonce: 'n', isAdmin }, ( p ) => p, ( s ) => String( s ), {}, ( s ) => s ); } catch ( e ) { /* the buttons under it need a page */ }
		assert.match( main.innerHTML, /Download addresses CSV/ );
		return main.innerHTML;
	};
	assert.match( drawn( '1' ), /full JSON backup/ );
	assert.doesNotMatch( drawn( '' ), /full JSON backup/ );
} );

test( 'the code read off a map: five digits of a ZIP, or another country\'s whole code', () => {
	const win = {};
	new Function( 'window', readFileSync( new URL( '../../zorderz-apps/apps/doorhangers/assets/paper.js', import.meta.url ), 'utf8' ) )( win );
	const P = win.ZDH_PAPER, CA = { digits: false, re: '^(?:[A-Z]\\d[A-Z][ -]?\\d[A-Z]\\d)$', max: 10, take: 0, word: 'postal code' };
	assert.deepEqual( P.zipFor( '00001', '00002-1111', 'high', true ), { zip: '00002', note: 'ZIP 00002 read off the map (not 00001)' } );
	assert.deepEqual( P.zipFor( '00001', '00002', 'low', true ), { zip: '00001', note: '' } );
	assert.deepEqual( P.zipFor( 'K1A 0B1', 'k1a0b1', 'high', true, CA ), { zip: 'K1A 0B1', note: '' }, 'the same code written another way' );
	assert.deepEqual( P.zipFor( '', 'K1A 0B2', 'high', true, CA ), { zip: 'K1A 0B2', note: 'Postal code K1A 0B2 read off the map' } );
	assert.deepEqual( P.zipFor( '', 'K1A', 'high', true, CA ), { zip: '', note: '' } );
	assert.deepEqual( P.mergeNotes( [ 'Oak: ZIP K1A 0B1 had no match; used K1A 0B2', 'Elm: ZIP K1A 0B1 had no match; used K1A 0B2' ] ), [ 'ZIP K1A 0B1 had no match for 2 streets; used K1A 0B2.' ] );
} );
