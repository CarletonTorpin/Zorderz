/*
 * Stock's panel (zorderz-apps/apps/stock/assets/js/widget.js): a form opened before the items had come gets its lists
 * when they do, and keeps what was chosen. The functions are cut out of the script that ships.
 * Run: node --test tests/js/stock-widget.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const SRC = readFileSync( fileURLToPath( new URL( '../../zorderz-apps/apps/stock/assets/js/widget.js', import.meta.url ) ), 'utf8' );
const lift = ( name ) => {
	const at = SRC.search( new RegExp( 'function ' + name + '\\s*\\(' ) );
	assert.notEqual( at, -1, 'widget.js has a function ' + name );
	for ( let j = SRC.indexOf( '}', at ); j !== -1; j = SRC.indexOf( '}', j + 1 ) ) {
		try { new Function( SRC.slice( at, j + 1 ) ); return SRC.slice( at, j + 1 ); } catch ( e ) { /* not complete yet */ }
	}
	throw new Error( name + ' never closes' );
};
const select = ( html, was = '' ) => ( { innerHTML: html, get options() { return this.innerHTML.match( /<option/g ) || []; }, getAttribute: () => was } );
const EMPTY = '<option value="">(not a stock item)</option>';

const run = ( selects, list ) => {
	const root = { querySelectorAll: () => selects, querySelector: () => list };
	new Function( 'root', 'ITEMS', 'SUPPLIERS', 'esc', lift( 'itemOptions' ) + lift( 'fillOpenForm' ) + 'fillOpenForm();' )( root, [ { id: 'pads', name: 'Pads' }, { id: 'pens', name: 'Pens' } ], [ 'A & B' ], ( s ) => String( s ).replace( /&/g, '&amp;' ) );
};

test( 'a form opened too early gets the items and the suppliers', () => {
	const fresh = select( EMPTY ), received = select( EMPTY, 'pens' ), list = { innerHTML: '' };
	run( [ fresh, received ], list );
	assert.equal( fresh.options.length, 3 );
	assert.match( received.innerHTML, /value="pens" selected/ );
	assert.equal( list.innerHTML, '<option value="A &amp; B">' );
} );

test( 'a list that was there already is left alone, with what was chosen in it', () => {
	const chosen = select( EMPTY + '<option value="pads">Pads</option>' ), was = chosen.innerHTML;
	run( [ chosen ], null );
	assert.equal( chosen.innerHTML, was );
} );
