// A line of an estimate is known again by its signature: the page works one out, the server another, and they have to be the
// same text. The cases stand in one file that JobsHalfQuantitiesTest.php reads, too.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const src = readFileSync( new URL( '../../zorderz-apps/apps/jobs/assets/js/estimate-bridge.js', import.meta.url ), 'utf8' );
const cases = JSON.parse( readFileSync( new URL( './support/line-signatures.json', import.meta.url ), 'utf8' ) );
const cut = ( name ) => src.match( new RegExp( '\\tfunction ' + name + '\\([\\s\\S]*?\\}(?=\\n\\n|\\n\\t/\\*|\\n\\tfunction)' ) )[ 0 ];
const lineSig = new Function( cut( 'countOf' ) + '\n' + cut( 'lineSig' ) + '\nreturn lineSig;' )();

test( 'the page signs a line as the server does', () => {
	for ( const [ desc, sub, dims, qty, sig ] of cases ) {
		assert.equal( lineSig( desc, sub, dims, qty ), sig );
	}
} );

test( 'a long line is cut by whole letters', () => {
	assert.equal( Array.from( lineSig( '🔌'.repeat( 300 ), '', '', 1 ) ).length, 191 );
	assert.equal( lineSig( '🔌'.repeat( 300 ), '', '', 1 ), '🔌'.repeat( 191 ) );
	assert.equal( lineSig( 'é'.repeat( 300 ), '', '', 1 ), 'é'.repeat( 191 ) );
} );
