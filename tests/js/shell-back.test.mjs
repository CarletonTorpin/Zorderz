/*
 * Back in the platform's page (zorderz/assets/js/app.js) while an app is open. An app may put a layer of its own over itself
 * with an entry of its own (Sketch full screen, a photo in Media, Charts full screen). Back takes that layer away, lands on
 * the app's own entry, and the app stays; the next Back closes the app. Both listeners are cut out of the scripts that ship.
 * Run: node --test tests/js/shell-back.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const read = ( p ) => readFileSync( fileURLToPath( new URL( '../../' + p, import.meta.url ) ), 'utf8' );
const SHELL = read( 'zorderz/assets/js/app.js' ).match( /window\.addEventListener\('popstate', (\(e\) => \{[\s\S]*?\n  \})\);/ )[ 1 ];
const MEDIA = read( 'zorderz-apps/apps/media/assets/js/media.js' ).match( /window\.addEventListener\('popstate', (function \(e\) \{[\s\S]*?\n  \})\);/ )[ 1 ];

const shell = ( bridge, kit = null ) => {
	const did = [];
	const Bridge = { closeApp: () => did.push( 'app' ), closeDoc: () => did.push( 'doc' ), ...bridge };
	const ZDZ = kit && { ui: kit };
	const back = new Function( 'window', 'Bridge', 'ZDZ', 'return ' + SHELL )( { Bridge, ZDZ }, Bridge, ZDZ );
	return { did, Bridge, back: ( state ) => { back( { state } ); return did.splice( 0 ); } };
};

test( 'Back from a layer of the open app leaves the app open; the next one closes it', () => {
	const s = shell( { currentApp: { id: 'zdz-sketch-pad' } } );
	assert.deepEqual( s.back( { zdzApp: 'zdz-sketch-pad', zdzFocus: 1 } ), [], 'landed on the app\'s own entry' );
	assert.deepEqual( s.back( null ), [ 'app' ], 'landed on Home' );
	assert.deepEqual( s.back( { zdzApp: 'jobs' } ), [ 'app' ], 'landed on another app\'s entry: as before' );
} );

test( 'what had its own Back keeps it', () => {
	assert.deepEqual( shell( { currentApp: { id: 'jobs' }, docOpen: true } ).back( { zdzApp: 'jobs' } ), [ 'doc' ] );
	assert.deepEqual( shell( { currentApp: { id: 'jobs' } }, { _popLayer: () => true } ).back( { zdzApp: 'jobs' } ), [], 'a sheet' );
	const s = shell( { currentApp: { id: 'zdz-camera' }, _skipNextPop: true } );
	assert.deepEqual( s.back( { zdzApp: 'zdz-camera' } ), [], 'the camera asks for one Back to be left to it' );
	assert.deepEqual( s.back( null ), [ 'app' ] );
	assert.deepEqual( shell( {} ).back( null ), [], 'no app open' );
} );

test( 'a photo in Media stays when what closed was over it', () => {
	const viewer = ( state, shown = true ) => {
		let closed = 0;
		new Function( 'byId', 'Lightbox', 'return ' + MEDIA )( () => ( { style: { display: shown ? '' : 'none' } } ), { teardown: () => { closed++; } } )( { state } );
		return closed;
	};
	assert.equal( viewer( { zdzApp: 'zdz-media' } ), 1 );
	assert.equal( viewer( { zmlLB: 1 } ), 0, 'landed on the photo\'s own entry' );
	assert.equal( viewer( null, false ), 0 );
} );

/* Each opening of an app has its own number: the entry it left before the page was loaded again is not the open app's. */
test( 'after the page is loaded again, the first Back closes the app that was opened since', () => {
	const src = read( 'zorderz/assets/js/bridge.js' ).match( /\n  (_history\(stateObj, replace\) \{[\s\S]*?\n  \}),/ )[ 1 ];
	const past = [ { state: null } ];
	const load = () => {
		const bridge = new Function( 'history', 'return ({ ' + src + ' })' )( {
			get state() { return past[ past.length - 1 ].state; },
			pushState: ( state ) => { past.push( { state } ); },
			replaceState: ( state ) => { past[ past.length - 1 ] = { state }; }
		} );
		const s = shell( bridge );
		return {
			open: ( id, wasOpen = false ) => { s.Bridge._history( { zdzApp: id }, wasOpen ); s.Bridge.currentApp = { id }; },
			back: () => { past.pop(); return s.back( past[ past.length - 1 ].state ); }
		};
	};
	const first = load();
	first.open( 'jobs' );
	first.open( 'zdz-notes', true );
	assert.equal( past.length, 2, 'one page follows another in the same entry' );
	past.push( { state: { zspFS: 1 } } );
	assert.deepEqual( first.back(), [], 'a layer of the app: the app stays' );

	const again = load();
	again.open( 'zdz-notes' );
	assert.equal( past.length, 2, 'the entry left behind is taken over' );
	assert.deepEqual( again.back(), [ 'app' ] );

	past.push( { state: { zdzApp: 'zdz-notes', zdzEntry: 'x-1' } }, { state: { zdzSheet: 'zdz-sheet-1' } } );   // loaded again with a sheet open
	const third = load();
	third.open( 'zdz-notes' );
	past.splice( 2, 1 );
	assert.deepEqual( third.back(), [ 'app' ], 'the same app, from before' );
} );
