/**
 * Route Planner's page for an account in Privacy View: the same panel, over ten requests of its own and nothing else.
 *
 * The fields each request may carry are read from the class that holds the site to them, so the page and the site cannot
 * come to differ without a test failing here.
 *
 * Run: node --test tests/js/route-planner-pv.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { page, settle, log, start } from './support/route-planner-page.mjs';

const php = readFileSync( new URL( '../../zorderz-apps/apps/route-planner/includes/class-zrp-privacy-view.php', import.meta.url ), 'utf8' );
const FIELDS = Object.fromEntries( [ .../const FIELDS = array\((.*?)\n\t\);/s.exec( php )[ 1 ].matchAll( /'(zrp_pv_\w+)'\s*=> array\(([^)]*)\)/g ) ]
	.map( ( m ) => [ m[ 1 ], [ ...m[ 2 ].matchAll( /'(\w+)'/g ) ].map( ( x ) => x[ 1 ] ) ] ) );
const plain = ( x ) => JSON.parse( JSON.stringify( x ) );
const T = { key: 't2', name: 'Test Customer flatbed', brand: '', color: '', banner: '' }, U = { key: 't3', name: 'Test Customer box', brand: '', color: '', banner: '' };
const can = { act: true, pickup: true, undo: true, again: false, remove: true };
const trailer = ( id, more = {} ) => log( id, Object.assign( { title: T.name, trailer: 't2', pin: null, test: 1, where: 'Test Customer spot', can }, more ) );
const drop = ( id, signs, more = {} ) => log( id, Object.assign( { kind: 'signs', title: 'Test Customer yard signs', pin: null, test: 1, where: 'Test Customer corner 1', can, signs, count: { total: signs.length, out: signs.length, back: 0, missing: 0, incomplete: 0, live: signs.length, planned: 0, asking: 0, due: 0 }, next: { do: 'pickup', label: 'Pick up the signs', role: '' } }, more ) );
const sign = ( id, more = {} ) => Object.assign( { id, n: id, where: 'Test Customer corner ' + id, city: 'Exampleton', state: 'out', proof: true, missing_what: '', at_home: false, due: 'Mon, Feb 2', overdue: false, due_now: false, back: '', pin: null }, more );
const boot = ( items = [], more = {} ) => start( Object.assign( { pv: 1, camera: 0, trailers: [ T, U ], trailer: 't2', designs: undefined, design: undefined, book: undefined, today: undefined, front: undefined, setup: undefined, see_mine: undefined,
	city: 'EX', cities: [ { code: 'EX', name: 'Exampleton' }, { code: 'NT', name: 'Northtown' } ], hint: '', note: 'Only you and your administrator see these test logs.', list: { items, everyone: false, test: 1 } }, more ) );

/** The account's card on a page. answers: by request, a value, a function of what was sent, or an Error. */
function card( answers = {}, { win = {}, scripts = [ 'marketing.js', 'pv.js' ], drawn = true } = {} ) {
	const sent = [], camera = [], place = [];
	const p = page( scripts, { camera: false, win: Object.assign( {
		ZRP_CONFIG: undefined,
		ZRP_PV: { ajax: 'https://app.example.com/wp-admin/admin-ajax.php', nonce: 'n1', fields: FIELDS },
		Bridge: { loadApp( app, options ) { camera.push( { app, options } ); } },
		navigator: { geolocation: { getCurrentPosition() { place.push( 1 ); }, watchPosition() { place.push( 1 ); } }, userAgent: 'test' },
		fetch() { throw new Error( 'asked past the kit' ); },
		ZDZ: { ui: { units: () => 'us', locale: () => 'en-US', post( url, body, opts ) {
			sent.push( { url, body: plain( body ), opts: plain( opts || {} ) } );
			const a = answers[ body.action ], r = 'function' === typeof a ? a( body ) : a;
			return r instanceof Error ? Promise.reject( r ) : Promise.resolve( r );
		} } },
	}, win ) } );
	const put = () => { const el = p.body.appendChild( new p.El( 'div' ) ); el.id = 'zrp-app'; p.document.dispatch( 'zdz_widgets_rendered' ); return el; };
	const root = drawn ? put() : null;
	const see = ( sel ) => p.document.querySelector( sel );
	return Object.assign( p, {
		sent, camera, place, put, root, see,
		of: ( action ) => sent.filter( ( s ) => s.body.action === 'zrp_pv_' + action ).map( ( s ) => { const { action: a, nonce, ...rest } = s.body; return rest; } ),
		words: () => p.document.getElementById( 'zrp-app' ).textContent,
		press( words ) { const all = p.document.querySelectorAll( 'button' ), b = all.find( ( x ) => x.textContent.trim() === words ); assert.ok( b, 'a button says "' + words + '" (there are: ' + all.map( ( x ) => x.textContent ).join( ' | ' ) + ')' ); b.click(); },
		has: ( words ) => p.document.querySelectorAll( 'button' ).some( ( x ) => x.textContent.trim() === words ),
		launch: ( options, appId = 'route-planner' ) => p.document.dispatch( 'zdz_app_launch', { appId, options } ),
	} );
}
/** Every request sent is one of the ten, to the site's own address, with its own fields as plain words. */
function lawful( p ) {
	assert.ok( p.sent.length > 0 );
	for ( const s of p.sent ) {
		assert.ok( s.body.action in FIELDS, s.body.action );
		assert.equal( s.url, 'https://app.example.com/wp-admin/admin-ajax.php' );
		assert.equal( s.body.nonce, 'n1' );
		assert.deepEqual( s.opts, { ajaxAuth: true } );
		assert.deepEqual( Object.keys( s.body ).filter( ( k ) => ! [ 'action', 'nonce', ...FIELDS[ s.body.action ] ].includes( k ) ), [], s.body.action );
		assert.ok( Object.values( s.body ).every( ( v ) => 'string' === typeof v ), JSON.stringify( s.body ) );
	}
	assert.deepEqual( [ p.place.length, p.camera.length, p.document.getElementById( 'zrp-mkt-file' ) ], [ 0, 0, null ], 'no place, no camera, no file' );
}

test( 'the ten are read from the class', () => {
	assert.equal( Object.keys( FIELDS ).length, 10 );
	assert.deepEqual( FIELDS.zrp_pv_log, [ 'kind', 'trailer', 'city', 'promoting', 'client' ] );
} );

test( 'the card asks once what it starts from, and says what it is', async () => {
	const p = card( { zrp_pv_boot: boot() } );
	p.document.dispatch( 'zdz_widgets_rendered' );
	await settle();
	p.document.dispatch( 'zdz_widgets_rendered' );
	assert.deepEqual( p.of( 'boot' ), [ {} ] );
	for ( const words of [ 'Route Planner · test logs', 'Nothing here asks where this device is.', 'Only you and your administrator see these test logs.', 'Nothing out.' ] ) {
		assert.ok( p.words().includes( words ), words );
	}
	assert.deepEqual( p.document.querySelectorAll( '#zrp-mkt-city option' ).map( ( o ) => o.textContent ), [ 'Exampleton', 'Northtown' ] );
	lawful( p );
} );

test( 'a trailer: logged, placed, picked up and left, with test photos', async () => {
	const p = card( {
		zrp_pv_boot: boot(),
		zrp_pv_log: { item: trailer( 4, { incomplete: true, status: 'incomplete', missing_what: 'No photo of the trailer where it stands yet.', next: { do: 'photo', role: 'start' } } ) },
		zrp_pv_test_photo: ( b ) => ( { item: 'start' === b.role ? trailer( 4 ) : trailer( 4, { status: 'back', section: 'done', next: null } ) } ),
		zrp_pv_pickup: { item: trailer( 4, { incomplete: true, status: 'incomplete', missing_what: 'Picked up: no photo of where you left it yet.', next: { do: 'photo', role: 'end' } } ) },
	} );
	await settle();
	p.see( '[data-trailer="t3"]' ).click();
	const city = p.see( '#zrp-mkt-city' );
	city.value = 'NT';
	city.fire( 'change' );
	p.see( '#zrp-mkt-trailer' ).click();
	await settle();
	const { client, ...asked } = p.of( 'log' )[ 0 ];
	assert.deepEqual( asked, { kind: 'trailer', trailer: 't3', city: 'NT' } );
	assert.match( client, /^[A-Za-z0-9]{8,36}$/ );
	p.press( 'Use a test photo' );
	await settle();
	p.see( '[data-act="pickup"]' ).click();
	await settle();
	p.press( 'Use a test photo' );
	await settle();
	assert.deepEqual( [ p.of( 'test_photo' ), p.of( 'pickup' ) ], [ [ { id: '4', role: 'start' }, { id: '4', role: 'end' } ], [ { id: '4' } ] ] );
	lawful( p );
} );

test( 'yard signs are logged with what was picked for them, in the place that was picked', async () => {
	const p = card( { zrp_pv_boot: boot(), zrp_pv_log: { item: drop( 6, [] ) } } );
	await settle();
	p.press( 'Lamp repair' );
	p.see( '#zrp-mkt-signs' ).click();
	p.see( '#zrp-mkt-signs' ).click();
	await settle();
	const { client, ...asked } = p.of( 'log' )[ 0 ];
	assert.deepEqual( [ p.of( 'log' ).length, asked ], [ 1, { kind: 'signs', city: 'EX', promoting: 'Lamp repair' } ], 'two taps are one log' );
	assert.ok( p.words().includes( 'Test yard signs logged. Add one test photo for each sign.' ) );
	lawful( p );
} );

test( 'yard signs: one test photo a sign, ticked in and taken back, with no place asked', async () => {
	const two = [ sign( 1 ), sign( 2 ) ];
	const p = card( {
		zrp_pv_boot: boot( [ drop( 6, two ) ] ),
		zrp_pv_test_photo: { item: drop( 6, [ ...two, sign( 3 ) ] ) },
		zrp_pv_sign: ( b ) => ( { item: drop( 6, two.map( ( s ) => String( s.id ) === b.sid && 'got' === b.act ? sign( s.id, { state: 'back', back: 'just now' } ) : s ) ) } ),
	} );
	await settle();
	p.see( '[data-open="6"]' ).click();
	p.press( 'Add a test sign' );
	await settle();
	assert.deepEqual( p.of( 'test_photo' ), [ { id: '6', role: 'sign' } ] );
	p.see( '[data-act="pickup"]' ).click();
	await settle();
	p.press( 'Got it' );
	await settle();
	assert.deepEqual( p.of( 'sign' ), [ { sid: '1', act: 'got' } ], 'not how far, not how sure' );
	assert.equal( p.has( 'Log a sign here without a photo' ), false );
	assert.equal( p.has( 'At a customer\'s home (14 days)' ), false );
	lawful( p );
} );

test( 'a test log is removed by its number, and it alone', async () => {
	const p = card( {
		zrp_pv_boot: boot( [ trailer( 4 ), trailer( 5, { title: U.name, trailer: 't3' } ) ] ),
		zrp_pv_remove: { ok: true, id: 4 },
		zrp_pv_list: { items: [], everyone: false, test: 1 },
	} );
	await settle();
	p.see( '[data-open="4"]' ).click();
	p.press( 'Remove test log' );
	await settle();
	assert.deepEqual( p.of( 'remove' ), [ { id: '4' } ] );
	assert.ok( ! p.see( '[data-mkt="4"]' ) && p.see( '[data-mkt="5"]' ), 'that one alone has gone' );
	assert.ok( p.words().includes( 'Test log removed.' ) );
	lawful( p );
} );

/* ── what the panel may ask through ───────────────────────────────────────── */

/** The page with a panel that only hands over what it was given. */
async function door( answers = {} ) {
	let x = null;
	const launched = [];
	const p = card( Object.assign( { zrp_pv_boot: boot() }, answers ), { scripts: [ 'pv.js' ], win: { ZRP_Marketing: { mount( slot, given ) { x = given; }, launch( o ) { launched.push( plain( o ) ); } } } } );
	await settle();
	p.sent.length = 0;
	return Object.assign( p, { x, launched } );
}

test( 'a path that is not one of the ten is refused here and never sent', async () => {
	const p = await door();
	for ( const path of [ 'mkt/4/photo', 'mkt/4/captures', 'mkt/4/again', 'mkt/4/seen', 'mkt/ask/4', 'mkt/see-mine', 'mkt/home', 'mkt/4/here', 'mkt/4/undo?x=1', 'mkt/4/undo/', 'x/mkt', 'mkt/four', 'MKT', '', 'plan', 'trailer/ask', 'codes/reveal', '__proto__' ] ) {
		await assert.rejects( p.x.api( path, { method: 'POST', body: { id: 4 } } ), /Not available in Privacy View\./, path );
	}
	assert.equal( p.sent.length, 0 );
} );

test( 'only a request\'s own fields are sent, and its number is the path\'s', async () => {
	const p = await door();
	await p.x.api( 'mkt/log', { body: { kind: 'signs', lat: 40.0, lng: -90.0, acc: 5, uids: [ 'a' ], city: { x: 1 }, promoting: null, client: 'abcdefgh', design: 'corner', user_id: 3 } } );
	await p.x.api( 'mkt/7/undo', { body: { id: 9, nonce: 'other', action: 'zrp_pv_remove', confirm: 1 } } );
	await p.x.api( 'mkt/sign/8', { body: { sid: 1, act: 'got', sure: 1, lat: 40.0 } } );
	assert.deepEqual( p.sent.map( ( s ) => s.body ), [
		{ action: 'zrp_pv_log', nonce: 'n1', kind: 'signs', client: 'abcdefgh' },
		{ action: 'zrp_pv_undo', nonce: 'n1', id: '7' },
		{ action: 'zrp_pv_sign', nonce: 'n1', sid: '8', act: 'got' },
	] );
} );

test( 'the panel is handed a launch\'s own words and nothing else', async () => {
	const p = await door();
	p.launch( { mkt: '4', do: 'remove', id: 9, lat: 40.0 } );
	p.launch( { mkt: 5, do: 'pickup', x: 1 } );
	p.launch( { mkt: 6, do: 'photo' } );
	p.launch( { mkt: 7 } );
	p.launch( { log: 'signs', mkt: 8, design: 'corner' } );
	assert.deepEqual( p.launched, [ { mkt: 4, do: 'open' }, { mkt: 5, do: 'pickup' }, { mkt: 6, do: 'photo' }, { mkt: 7, do: 'open' }, { log: 'signs' } ] );
} );

test( 'told of no fields, it sends none', async () => {
	const p = card( { zrp_pv_boot: boot( [ trailer( 4 ) ] ) }, { win: { ZRP_PV: { ajax: 'https://app.example.com/wp-admin/admin-ajax.php', nonce: 'n1' } } } );
	await settle();
	p.see( '#zrp-mkt-signs' ).click();
	assert.deepEqual( p.of( 'log' ), [ {} ] );
} );

/* ── opened from another app ──────────────────────────────────────────────── */

test( 'My next opens the log that was pressed, once the card is there', async () => {
	const p = card( { zrp_pv_boot: boot( [ trailer( 4 ) ] ), zrp_pv_one: { item: trailer( 4 ) }, zrp_pv_pickup: { item: trailer( 4 ) } }, { drawn: false } );
	p.launch( { mkt: 4, do: 'pickup' } );
	await settle();
	assert.equal( p.sent.length, 0, 'there is no card yet' );
	p.put();
	await settle();
	assert.deepEqual( [ p.of( 'one' ), p.of( 'pickup' ) ], [ [ { id: '4' } ], [] ], 'opened; nothing is written until it is pressed' );
	p.press( 'Pick up' );
	await settle();
	assert.deepEqual( p.of( 'pickup' ), [ { id: '4' } ] );
	p.launch( { mkt: '4', do: 'open' } );
	await settle();
	assert.equal( p.of( 'one' ).length, 2, 'and at once when the card is there' );
	lawful( p );
} );

test( 'a launch that is not one of its two shapes does nothing', async () => {
	const p = card( { zrp_pv_boot: boot( [ trailer( 4 ) ] ), zrp_pv_one: { item: trailer( 4 ) } } );
	await settle();
	p.sent.length = 0;
	for ( const o of [ undefined, null, {}, { mkt: 0 }, { mkt: 'x' }, { mkt: -4 }, { log: 'ask', see: 3 }, { log: 'survey' }, { text: 'find a spot' }, { walk: 'plan' } ] ) {
		p.launch( o );
	}
	p.launch( { mkt: 4, do: 'open' }, 'projects' );
	p.document.dispatch( 'zdz_app_launch', undefined );
	await settle();
	assert.equal( p.sent.length, 0 );
	p.launch( { mkt: 4, do: 'remove' } );
	await settle();
	assert.deepEqual( [ p.of( 'one' ), p.of( 'remove' ) ], [ [ { id: '4' } ], [] ], 'a step it does not know only opens the log' );
} );

/* ── when it cannot ───────────────────────────────────────────────────────── */

test( 'a start that fails says why in plain words, and can be tried again', async () => {
	let n = 0;
	const p = card( { zrp_pv_boot: () => ( ++n < 2 ? new Error( 'Not <b>now</b>.' ) : ( n < 3 ? null : boot() ) ) } );
	await settle();
	assert.ok( p.words().startsWith( 'Your test logs could not load. Not <b>now</b>.' ) );
	assert.equal( p.root.querySelectorAll( 'b' ).length, 0, 'a refusal\'s words are never markup' );
	p.press( 'Try again' );
	await settle();
	assert.ok( p.words().startsWith( 'Your test logs could not load.' ), 'an answer that is not the account\'s page is no start' );
	p.press( 'Try again' );
	await settle();
	assert.ok( p.words().includes( 'Route Planner · test logs' ) );
	assert.equal( p.of( 'boot' ).length, 3 );
} );

test( 'what the site refuses is said', async () => {
	const p = card( { zrp_pv_boot: boot(), zrp_pv_log: new Error( 'In Privacy View, at most 20 test logs a day. Try again tomorrow.' ) } );
	await settle();
	p.see( '#zrp-mkt-signs' ).click();
	await settle();
	assert.ok( p.words().includes( 'at most 20 test logs a day' ) );
} );

test( 'without the theme\'s kit it says to reload, and sends nothing', async () => {
	const p = card( {}, { win: { ZDZ: {} } } );
	await settle();
	assert.ok( p.words().includes( 'This page did not load completely. Reload it.' ) );
	assert.equal( p.sent.length, 0 );
} );

test( 'no trailer: how to add one is said, and signs can still be logged; no places: none is asked for', async () => {
	const p = card( { zrp_pv_boot: boot( [], { trailers: [], trailer: '', may: { log: 1, tow: 0, admin: 0 }, cities: [], city: '', hint: 'To log a trailer, first add a test vehicle in Team Roles.' } ), zrp_pv_log: { item: drop( 6, [] ) } } );
	await settle();
	assert.deepEqual( [ p.see( '#zrp-mkt-trailer' ), p.see( '#zrp-mkt-city' ) ], [ null, null ] );
	assert.ok( p.words().includes( 'To log a trailer, first add a test vehicle in Team Roles.' ) );
	p.see( '#zrp-mkt-signs' ).click();
	await settle();
	assert.equal( p.of( 'log' )[ 0 ].kind, 'signs' );
	lawful( p );
} );

test( 'the card drawn again holds the one panel, and what was open in it', async () => {
	const p = card( { zrp_pv_boot: boot( [ trailer( 4 ) ] ) } );
	await settle();
	p.see( '[data-open="4"]' ).click();
	p.root.remove();
	p.put();
	await settle();
	assert.equal( p.of( 'boot' ).length, 1 );
	assert.ok( p.has( 'Remove test log' ), 'still open' );
} );
