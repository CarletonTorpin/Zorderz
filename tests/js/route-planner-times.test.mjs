/*
 * Route Planner's lists (drives, recordings, routes sent): a time the site keeps in UTC is written on the phone's clock.
 * The function is cut out of the script that ships. Run: node --test tests/js/route-planner-times.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

process.env.TZ = 'America/Chicago';
const SRC = readFileSync( fileURLToPath( new URL( '../../zorderz-apps/apps/route-planner/assets/app.js', import.meta.url ) ), 'utf8' );
const stamp = new Function( SRC.match( /function stamp\(utc\) \{[\s\S]*?\n\t\t\}/ )[ 0 ] + 'return stamp;' )();

test( 'a kept time is this phone\'s time', () => {
	assert.match( stamp( '2026-12-26 21:04:31' ), /Dec 26.*3:04/ );
	assert.match( stamp( '2026-07-02T02:30' ), /Jul 1.*9:30/, 'the evening before, in summer time' );
	assert.equal( stamp( '' ), '' );
	assert.equal( stamp( 'soon' ), 'soon' );
} );

test( 'no list shows the kept time as it is', () => {
	for ( const what of [ 'a.at', 'd.started_at', 'x.at', 'n.at' ] ) {
		assert.ok( ! SRC.includes( `String(${ what }).slice(0, 16)` ), what );
	}
} );

test( 'a position that comes back takes "GPS: no position" away', () => {
	const said = [];
	const onFix = new Function( 'S', 'panelSay', 'more', SRC.match( /function onFix\(pos\) \{[\s\S]*?var c = pos\.coords/ )[ 0 ].replace( /var c = pos\.coords$/, 'more(); }' ) + 'return onFix;' );
	const S = { survey: { gpsLost: true } };
	const fix = onFix( S, ( heard, noted ) => said.push( [ heard, noted ] ), () => {} );
	fix( { coords: {} } );
	fix( { coords: {} } );
	assert.deepEqual( said, [ [ null, '' ] ], 'once' );
	assert.ok( SRC.includes( 'S.survey.gpsLost = true' ), 'an error of the watch sets it' );
} );
