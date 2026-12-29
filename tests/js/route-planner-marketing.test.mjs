/**
 * Route Planner's panel for the trailers and the yard signs, and the Start tab that holds it.
 *
 * Run: node --test tests/js/route-planner-marketing.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { page, settle, log, start } from './support/route-planner-page.mjs';

const PROJECT = '01J8ZQ4T7M0000000000000001';
const KEY = '07'.repeat( 12 );

/** The panel on a page of its own. */
function panel( cfg = {}, opts = {} ) {
	const p = page( [ 'marketing.js' ], opts ), slot = p.body.appendChild( new p.El( 'div' ) );
	const mk = start( cfg );
	p.window.ZRP_Marketing.mount( slot, { api: p.api, esc: ( s ) => String( null == s ? '' : s ).replace( /[&<>"']/g, ( c ) => ( { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', '\'': '&#39;' }[ c ] ) ), toast() {}, mk: () => mk } );
	return Object.assign( p, {
		slot, mk, M: p.window.ZRP_Marketing._state(), Z: p.window.ZRP_Marketing,
		see: ( sel ) => slot.querySelector( sel ),
		words: () => slot.textContent,
		press( words ) { const b = slot.querySelectorAll( 'button' ).find( ( x ) => x.textContent.trim() === words ); assert.ok( b, 'a button says "' + words + '" (there are: ' + slot.querySelectorAll( 'button' ).map( ( x ) => x.textContent ).join( ' | ' ) + ')' ); b.click(); },
		has: ( words ) => slot.querySelectorAll( 'button' ).some( ( x ) => x.textContent.trim() === words ),
		line: () => ( slot.querySelector( '.zrp-mkt-line' ) || { textContent: '' } ).textContent,
		posted: ( path ) => p.asked.filter( ( a ) => a.path === 'POST ' + path ).map( ( a ) => a.body ),
	} );
}
const sign = ( id, more = {} ) => Object.assign( { id, n: id, where: 'Model Rd', city: 'Exampleton', state: 'out', proof: true, missing_what: '', at_home: false, due: 'Mon, Feb 2', overdue: false, due_now: false, back: '', pin: [ 40, -90 ] }, more );

/* ── two taps ─────────────────────────────────────────────────────────────── */

test( 'the camera opens in the tap itself, before anything is asked of the site', async () => {
	const p = panel( {}, { answers: { 'POST mkt/log': { item: log( 5, { incomplete: true, status: 'incomplete', missing_what: 'No photo yet.' } ) } } } );
	p.see( '#zrp-mkt-trailer' ).click();
	assert.deepEqual( p.order, [ 'open zdz-camera', 'POST mkt/log' ] );
	assert.deepEqual( JSON.parse( JSON.stringify( p.opened[ 0 ].options ) ), { for: { app: 'route-planner', kind: 'trailer_start', ref: 'c' + KEY } } );
	assert.equal( p.posted( 'mkt/log' )[ 0 ].client, KEY, 'the log carries the key the camera was opened with' );
	await settle();
	assert.ok( p.words().includes( 'Example Pkwy & Model Rd, Exampleton' ) );
} );

test( 'a log pressed twice is asked for once', async () => {
	const p = panel( {}, { answers: { 'POST mkt/log': { item: log( 5, { kind: 'signs' } ) } } } );
	p.see( '#zrp-mkt-signs' ).click();
	p.see( '#zrp-mkt-signs' ).click();
	assert.equal( p.posted( 'mkt/log' ).length, 1 );
	assert.deepEqual( [ p.posted( 'mkt/log' )[ 0 ].design, 'promoting' in p.posted( 'mkt/log' )[ 0 ] ], [ 'corner', false ], 'the design says what the signs advertise' );
} );

test( 'photos taken before the log had its number are sent once it does', async () => {
	let land;
	const p = panel( {}, { answers: { 'POST mkt/log': () => new Promise( ( go ) => { land = go; } ), 'POST mkt/6/captures': { item: log( 6, { kind: 'signs' } ), waiting: 1 } } } );
	p.see( '#zrp-mkt-signs' ).click();
	p.document.dispatch( 'zcam_live_closed', { for: p.opened[ 0 ].options.for, capture_uids: [ 'capture-0001', 'x', 5 ] } );
	await settle();
	assert.equal( p.posted( 'mkt/6/captures' ).length, 0 );
	land( { item: log( 6, { kind: 'signs' } ) } );
	await settle();
	assert.deepEqual( JSON.parse( JSON.stringify( p.posted( 'mkt/6/captures' )[ 0 ] ) ), { role: 'sign', sign: 0, uids: [ 'capture-0001' ] } );
	assert.ok( p.line().includes( '1 sign photo taken: each one is a sign where it stands' ) );
} );

test( 'a camera session this page did not open is never this log\'s', async () => {
	const p = panel( {}, { answers: { 'POST mkt/log': { item: log( 5 ) }, 'POST mkt/5/captures': { item: log( 5 ) } } } );
	p.see( '#zrp-mkt-trailer' ).click();
	await settle();
	p.document.dispatch( 'zcam_live_closed', { capture_uids: [ 'capture-0001' ] } );
	p.document.dispatch( 'zcam_live_closed', { for: { app: 'route-planner', kind: 'sign', ref: 'p9' }, capture_uids: [ 'capture-0001' ] } );
	await settle();
	assert.equal( p.posted( 'mkt/5/captures' ).length, 0 );
	p.document.dispatch( 'zdz_app_launch', { appId: 'zdz-camera' } );
	p.document.dispatch( 'zcam_live_closed', { for: p.opened[ 0 ].options.for, capture_uids: [ 'capture-0001' ] } );
	await settle();
	assert.equal( p.posted( 'mkt/5/captures' ).length, 0, 'the camera was opened again by hand: that session is over' );
} );

test( 'closed with no photo: what is missing is said, with both ways to add it', async () => {
	const it = log( 5, { incomplete: true, status: 'incomplete', missing_what: 'No photo of the trailer where it stands yet.', next: { do: 'photo', role: 'start' } } );
	const p = panel( {}, { answers: { 'POST mkt/log': { item: it }, 'GET mkt': { items: [ it ], designs: [] } } } );
	p.see( '#zrp-mkt-trailer' ).click();
	await settle();
	p.document.dispatch( 'zcam_live_closed', { for: p.opened[ 0 ].options.for, capture_uids: [] } );
	await settle();
	assert.ok( p.line().startsWith( 'No photo was taken. No photo of the trailer where it stands yet.' ) );
	assert.ok( p.line().includes( 'Take the photo' ) && p.line().includes( 'Upload the photo' ) );
} );

test( 'without a camera that can carry the log, only Upload is offered', async () => {
	const p = panel( { camera: 0 }, { answers: { 'POST mkt/log': { item: log( 5, { incomplete: true, status: 'incomplete', missing_what: 'No photo yet.', next: { role: 'start' } } ) } } } );
	p.see( '#zrp-mkt-trailer' ).click();
	await settle();
	assert.equal( p.opened.length, 0 );
	assert.equal( p.line(), 'Big trailer logged. No photo yet.Upload the photo' );
} );

/* ── what a business has not set up ───────────────────────────────────────── */

test( 'no trailer, no design, nothing promoted: yard signs can still be logged', () => {
	const p = panel( { trailers: [], trailer: '', may: { log: 1, tow: 0 }, designs: [], design: '', promote: [], promoting: '', setup: 'Not set up yet for this business: its trailers.' } );
	assert.equal( p.see( '#zrp-mkt-trailer' ), null );
	assert.equal( p.see( '#zrp-mkt-signs' ).textContent, 'Log yard signsOne photo at each sign' );
	assert.equal( p.slot.querySelectorAll( '.zrp-chip' ).length, 0 );
	assert.ok( p.words().includes( 'Not set up yet for this business: its trailers.' ) );
	assert.ok( p.words().includes( 'Nothing out.' ) );
} );

test( 'the photo check missing is said', () => {
	assert.ok( panel( { check: 0 } ).words().includes( 'The photo check is not on this site yet' ) );
} );

/* ── names, places, ids ───────────────────────────────────────────────────── */

test( 'names are shown as the business wrote them, and never as markup', () => {
	const p = panel( { trailers: [ { key: 'a', name: '<b>BIG & "Bold"</b>', brand: '' } ], trailer: 'a', list: { items: [ log( 5, { title: '<img src=x>', color: '"><script>' } ) ] } } );
	assert.ok( p.see( '#zrp-mkt-trailer' ).textContent.endsWith( '<b>BIG & "Bold"</b>' ) );
	assert.equal( p.slot.querySelectorAll( 'b' ).length + p.slot.querySelectorAll( 'img' ).length + p.slot.querySelectorAll( 'script' ).length, 0 );
	p.see( '[data-open="5"]' ).click();
	assert.ok( p.words().includes( '<img src=x>' ) );
} );

test( 'a Project\'s id is handed on as the text it is', () => {
	const home = ( project ) => log( 5, { kind: 'signs', status: 'planned', section: 'coming', can: {}, pins: [ { id: 1, n: 1, where: 'Model Rd', city: '', pin: [ 40, -90 ], home: { project, ok: '' } } ] } );
	const p = panel( { list: { items: [ home( PROJECT ) ] } } );
	p.see( '[data-open="5"]' ).click();
	assert.equal( p.see( '[data-proj]' ).getAttribute( 'data-proj' ), PROJECT );
	p.press( 'Open the Project' );
	assert.deepEqual( JSON.parse( JSON.stringify( p.opened ) ), [ { app: 'projects', options: { project_id: PROJECT } } ] );
	for ( const bad of [ 17, '', null, 'a b', '"><x' ] ) {
		const q = panel( { list: { items: [ home( bad ) ] } } );
		q.see( '[data-open="5"]' ).click();
		assert.equal( q.see( '[data-proj]' ), null, String( bad ) );
	}
} );

test( 'distances follow the business\'s units', () => {
	const us = panel().Z.far, metric = panel( {}, { units: 'metric' } ).Z.far;
	assert.deepEqual( [ us( 150 ), us( 1100 ), us( -5 ), us( 'x' ) ], [ '492 ft', '0.7 mi', '0 ft', '0 ft' ] );
	assert.deepEqual( [ metric( 150 ), metric( 1100 ), metric( 999.6 ) ], [ '150 m', '1.1 km', '1000 m' ] );
} );

test( 'a map opens through the theme\'s own choice of maps', () => {
	const p = panel( { list: { items: [ log( 5 ) ] } }, { win: { zdzMapsUrl: ( at, o ) => 'https://maps.example.com/?' + ( o.directions ? 'to=' : 'q=' ) + at } } );
	assert.equal( p.see( '.zrp-mkt-where a' ).getAttribute( 'href' ), 'https://maps.example.com/?q=40,-90' );
	assert.ok( panel( { list: { items: [ log( 5 ) ] } } ).see( '.zrp-mkt-where a' ).getAttribute( 'href' ).startsWith( 'https://www.google.com/maps/search/' ) );
} );

test( 'only the site\'s own small copies of a photo are drawn', () => {
	const shown = ( thumb ) => null !== panel( { list: { items: [ log( 5, { thumb } ) ] } } ).see( 'img' );
	assert.equal( shown( 'https://app.example.com/?zdz_media=5&t=abc&s=thumb' ), true );
	for ( const bad of [ 'https://elsewhere.example.com/?zdz_media=5&t=abc', 'https://app.example.com/x.jpg', 'javascript:alert(1)', 'https://app.example.com/?zdz_media=5&t="onerror=x', '', null ] ) { assert.equal( shown( bad ), false, String( bad ) ); }
} );

/* ── what may be done with a log ──────────────────────────────────────────── */

test( 'only what the server says this person may do has a button', () => {
	const none = panel( { list: { items: [ log( 5, { can: {} } ), log( 6, { status: 'planned', section: 'coming', can: {} } ) ] } } );
	assert.equal( none.slot.querySelectorAll( '[data-act]' ).length, 0 );
	const p = panel( { list: { items: [ log( 6, { status: 'planned', section: 'coming', can: { drop: true, move: true, cancel: true, undo: true } } ) ] } } );
	assert.deepEqual( p.slot.querySelectorAll( '[data-act]' ).map( ( b ) => b.textContent ), [ 'Drop it off', 'Move', 'Call it off', 'Undo' ] );
	p.press( 'Move' );
	assert.deepEqual( p.slot.querySelectorAll( '[data-moveday]' ).slice( 0, 3 ).map( ( b ) => [ b.getAttribute( 'data-moveday' ), b.textContent ] ), [ [ '2026-01-05', 'Today' ], [ '2026-01-06', 'Tomorrow' ], [ '2026-01-07', 'Wed, Jan 7' ] ], 'from the site\'s own day' );
} );

test( 'an undo takes the card away, or gives back the booking it was', async () => {
	const p = panel( { list: { items: [ log( 5, { incomplete: true, status: 'incomplete', missing_what: 'No photo yet.', next: { role: 'start' } } ) ] } }, { answers: { 'POST mkt/5/undo': { ok: true, line: 'Removed.', item: null } } } );
	p.press( 'Remove' );
	await settle();
	assert.deepEqual( [ p.see( '[data-mkt="5"]' ), p.line() ], [ null, 'Removed.' ] );
	const q = panel( { list: { items: [ log( 5, { kind: 'signs', placing: true, line: '0 of 2 placed', count: { total: 0, out: 0, planned: 2 }, can: { act: true, undo: true } } ) ] } }, { answers: { 'POST mkt/5/undo': { line: 'Back to booked.', item: log( 5, { kind: 'signs', status: 'planned', section: 'coming', can: {} } ) } } } );
	q.press( 'Back to booked' );
	await settle();
	assert.ok( q.words().includes( 'Your bookings 1' ) );
} );

test( 'what a refusal says is said, and the next press goes through', async () => {
	let n = 0;
	const p = panel( { list: { items: [ log( 5, { can: { act: true, again: true } } ) ] } }, { answers: { 'POST mkt/5/again': () => ( ++n < 2 ? new Error( 'Not now.' ) : { item: log( 9 ) } ), 'GET mkt': { items: [ log( 9 ) ] } } } );
	p.press( 'Parked it somewhere new? Log it here' );
	p.press( 'Parked it somewhere new? Log it here' );
	await settle();
	assert.deepEqual( [ n, p.line() ], [ 1, 'Not now.' ], 'one press at a time' );
	p.press( 'Parked it somewhere new? Log it here' );
	await settle();
	assert.ok( p.line().startsWith( 'Big trailer logged at its new spot.' ) );
} );

test( 'the wrong trailer is put right by its name', async () => {
	const p = panel( {}, { answers: { 'POST mkt/log': { item: log( 5 ) }, 'POST mkt/5/captures': { item: log( 5 ), waiting: 0 }, 'POST mkt/5/change': { item: log( 5, { trailer: 'demo', title: 'Demo trailer' } ) } } } );
	p.see( '#zrp-mkt-trailer' ).click();
	await settle();
	p.document.dispatch( 'zcam_live_closed', { for: p.opened[ 0 ].options.for, capture_uids: [ 'capture-0001' ] } );
	await settle();
	p.press( 'It was Demo trailer' );
	await settle();
	assert.deepEqual( [ JSON.parse( JSON.stringify( p.posted( 'mkt/5/change' )[ 0 ] ) ), p.line(), p.mk.trailer ], [ { trailer: 'demo' }, 'Changed to Demo trailer.', 'demo' ] );
} );

/* ── picking up signs ─────────────────────────────────────────────────────── */

const drop = ( signs, more = {} ) => log( 7, Object.assign( { kind: 'signs', signs, count: { total: signs.length, out: signs.filter( ( s ) => 'out' === s.state ).length, due: 0, live: 1 } }, more ) );
const phone = ( lat, lng ) => ( { navigator: { geolocation: { getCurrentPosition: ( ok ) => ok( { coords: { latitude: lat, longitude: lng, accuracy: 5 } } ) } } } );

test( 'picking up lists the signs due first, then the nearest, with how far', () => {
	const p = panel( { list: { items: [ drop( [ sign( 1, { pin: [ 40, -90 ] } ), sign( 2, { pin: [ 40.01, -90 ] } ), sign( 3, { pin: [ 40.02, -90 ], due_now: true } ), sign( 4, { state: 'back' } ) ] ) ] } }, { win: phone( 40.01, -90 ) } );
	p.press( 'Pick up the signs' );
	assert.deepEqual( p.slot.querySelectorAll( '.zrp-mkt-sign strong' ).map( ( s ) => s.textContent ), [ 'Sign 3', 'Sign 2', 'Sign 1', 'Sign 4' ] );
	assert.ok( p.words().includes( '0 ft away' ) );
	assert.equal( p.slot.querySelectorAll( '[data-sact="got"]' ).length, 3 );
} );

test( 'Got it far from the sign asks first, and says so to the server only when sure', async () => {
	const p = panel( { list: { items: [ drop( [ sign( 1 ) ] ) ] } }, { win: phone( 41, -90 ), answers: { 'POST mkt/sign/1': ( b ) => ( b.sure ? { item: drop( [ sign( 1, { state: 'back', back: 'today' } ) ], { status: 'back', section: 'done' } ) } : { ask: 'far', message: 'You are 69 mi from it. Got it anyway?' } ) } } );
	p.press( 'Pick up the signs' );
	p.press( 'Got it' );
	await settle();
	assert.ok( p.words().includes( 'You are 69 mi from it.' ) );
	p.press( 'Got it anyway' );
	await settle();
	assert.deepEqual( JSON.parse( JSON.stringify( p.posted( 'mkt/sign/1' ) ) ), [ { act: 'got', lat: 41, lng: -90, acc: 5 }, { act: 'got', lat: 41, lng: -90, acc: 5, sure: 1 } ] );
	assert.ok( p.line().startsWith( 'Sign 1 back. All signs done.' ) );
} );

test( 'a drop with some signs due says how many', () => {
	const p = panel( { list: { items: [ drop( [ sign( 1, { due_now: true } ), sign( 2 ) ], { count: { total: 2, out: 2, due: 1, live: 2 }, status: 'due' } ) ] } } );
	assert.ok( p.has( 'Pick up 1 sign' ) );
	assert.ok( p.words().includes( '2 signs out' ) );
} );

/* ── a customer's home ────────────────────────────────────────────────────── */

test( 'a homeowner\'s no is asked about once more on the line, then saved', async () => {
	const it = log( 5, { kind: 'signs', status: 'planned', section: 'coming', can: {}, pins: [ { id: 3, n: 1, where: 'Model Rd', pin: null, home: { project: PROJECT, ok: '' } } ] } );
	const p = panel( { list: { items: [ it ] } }, { answers: { 'POST signs/home/3/answer': { item: null, line: 'Saved. The drop is called off.' } } } );
	p.see( '[data-open="5"]' ).click();
	assert.ok( p.words().includes( 'Ask the homeowner first.' ) );
	p.press( 'They said no' );
	assert.ok( p.words().includes( 'That home will not be offered for a yard sign again.' ) );
	assert.equal( p.posted( 'signs/home/3/answer' ).length, 0 );
	p.press( 'They said no' );
	await settle();
	assert.deepEqual( [ JSON.parse( JSON.stringify( p.posted( 'signs/home/3/answer' ) ) ), p.see( '[data-mkt="5"]' ), p.line() ], [ [ { answer: 'no' } ], null, 'Saved. The drop is called off.' ] );
} );

/* ── an older photo ───────────────────────────────────────────────────────── */

test( 'an uploaded photo goes with what the page read from it, and once more after a fresh sign-in token', async () => {
	let n = 0;
	const p = panel( { camera: 0, list: { items: [ log( 5, { incomplete: true, status: 'incomplete', missing_what: 'No photo yet.', next: { role: 'start' } } ) ] } }, {
		win: { exifr: { parse: async () => ( { DateTimeOriginal: new Date( 2026, 0, 5, 9, 15, 0 ), latitude: 40.5, longitude: -90.25 } ) } },
		answers: { 'POST mkt/5/photo': () => ( ++n < 2 ? { http: 403, json: { code: 'rest_cookie_invalid_nonce' } } : { ok: true, item: log( 5 ) } ), 'GET https://app.example.com/wp-admin/admin-ajax.php?action=rest-nonce': { http: 200, text: 'abc1234567' } },
	} );
	p.press( 'Upload the photo' );
	const input = p.document.getElementById( 'zrp-mkt-file' );
	assert.deepEqual( [ input.clicks, input.multiple ], [ 1, false ], 'the picker opens in the tap' );
	input.files = [ { name: 'photo.heic' } ];
	input.onchange();
	await settle();
	assert.equal( n, 2 );
	const sent = p.posted( 'mkt/5/photo' )[ 1 ];
	assert.deepEqual( [ sent.role, sent.gps_lat, sent.gps_lng, sent.captured_at, sent.time_source, p.window.ZRP_CONFIG.nonce ], [ 'start', '40.5000000', '-90.2500000', '2026-01-05 09:15:00', 'exif', 'abc1234567' ] );
	assert.equal( p.line(), 'Photo added.' );
} );

test( 'a photo that does not count is said, with another try', async () => {
	const it = log( 5, { incomplete: true, status: 'incomplete', missing_what: 'No photo yet.', next: { role: 'start' } } );
	const p = panel( { camera: 0, list: { items: [ it ] } }, { answers: { 'POST mkt/5/photo': { http: 422, json: { code: 'no_location', message: 'This photo does not say where it was taken.' } } } } );
	p.press( 'Upload the photo' );
	const input = p.document.getElementById( 'zrp-mkt-file' );
	input.files = [ { name: 'a.jpg' } ];
	input.onchange();
	await settle();
	assert.equal( p.line(), 'This photo does not say where it was taken.Upload another' );
} );

/* ── the account in Privacy View ──────────────────────────────────────────── */

test( 'in Privacy View no place is asked of the device and no file is read', async () => {
	const p = panel( { pv: 1, camera: 0, city: 'EX', cities: [ { code: 'EX', name: 'Exampleton' }, { code: 'NT', name: 'Northtown' } ], list: { items: [ log( 5, { incomplete: true, status: 'incomplete', missing_what: 'No photo yet.', next: { role: 'start' }, can: { act: true, remove: true } } ) ] } }, {
		win: { navigator: { geolocation: { getCurrentPosition() { throw new Error( 'asked where the device is' ); } } } },
		answers: { 'POST mkt/5/test-photo': { item: log( 5 ) }, 'POST mkt/log': { item: drop( [ sign( 1 ) ] ) }, 'POST mkt/5/remove': { ok: true } },
	} );
	p.press( 'Use a test photo' );
	await settle();
	assert.deepEqual( [ JSON.parse( JSON.stringify( p.posted( 'mkt/5/test-photo' ) ) ), p.document.getElementById( 'zrp-mkt-file' ) ], [ [ { role: 'start', sign: 0 } ], null ] );
	const city = p.see( '[data-city]' );
	city.value = 'NT';
	city.fire( 'change' );
	p.see( '#zrp-mkt-signs' ).click();
	await settle();
	assert.equal( p.posted( 'mkt/log' )[ 0 ].city, 'NT' );
	p.press( 'Pick up the signs' );
	p.press( 'Got it' );
	assert.ok( p.has( 'Stop picking up' ) );
} );

/* ── what the admin tier sees ─────────────────────────────────────────────── */

test( 'a log\'s history stays open while the list is drawn again', () => {
	const it = log( 5, { history: [ { when: 'today 9 am', what: 'Logged', who: 'AE' } ] } );
	const p = panel( { list: { items: [ it ], everyone: true, undone: [ { id: 4, title: 'Yard signs', who: 'BS', by: 'OO', by_self: false, when: 'today 8 am', history: [] } ] } } );
	p.see( '[data-open="5"]' ).click();
	p.see( '.zrp-mkt-hist' ).open = true;
	p.see( '[data-design="yard"]' ).click();
	assert.ok( 'open' in p.see( '.zrp-mkt-hist' ).attrs );
	assert.ok( p.words().includes( 'today 9 am · Logged · AE' ) );
	assert.ok( p.words().includes( 'BS · undone today 8 am by OO' ) );
	assert.ok( p.words().includes( 'Out now, everyone\'s' ) );
} );

test( 'a question from the person\'s own photo offers only the server\'s answers', async () => {
	const ask = { id: 3, line: 'Is this photo of your sign on Model Rd?', why: '', thumb: '', buttons: [ { do: 'yes', label: 'Yes' }, { do: 'trailer', label: 'It is Big trailer', trailer: 'big' }, { do: 'no', label: 'No' } ] };
	const p = panel( { list: { items: [], asks: [ ask ] } }, { answers: { 'POST mkt/ask/3': { asks: [], line: 'Logged.' }, 'GET mkt': { items: [], asks: [] } } } );
	p.press( 'It is Big trailer' );
	assert.ok( p.see( '[data-askdo]' ).disabled, 'held while it is saved' );
	await settle();
	assert.deepEqual( JSON.parse( JSON.stringify( p.posted( 'mkt/ask/3' ) ) ), [ { do: 'trailer', trailer: 'big' } ] );
	assert.equal( p.see( '[data-askdo]' ), null );
} );

/* ── opened from another app ──────────────────────────────────────────────── */

test( 'an answer that logged something is taken back with Undo on its line, and one that did not offers none', async () => {
	const ask = { id: 3, line: 'Which trailer is in your photo?', why: '', thumb: '', buttons: [ { do: 'trailer', label: 'Big trailer', trailer: 'big' }, { do: 'no', label: 'Not ours' } ] };
	const said = { trailer: { ok: true, line: 'Picked up: Big trailer.', undo: true, asks: [] }, undo: { ok: true, line: 'Put back: the trailer is still out.', undo: false, asks: [] }, no: { ok: true, line: 'Nothing logged.', undo: false, asks: [] } };
	const site = () => panel( { list: { items: [], asks: [ ask ] } }, { answers: { 'POST mkt/ask/3': ( b ) => said[ b.do ], 'GET mkt': { items: [], asks: [] } } } );
	const p = site();
	p.see( '[data-askdo="trailer"]' ).click();
	await settle();
	assert.equal( p.line(), 'Picked up: Big trailer.Undo' );
	p.press( 'Undo' );
	await settle();
	assert.deepEqual( JSON.parse( JSON.stringify( p.posted( 'mkt/ask/3' ) ) ), [ { do: 'trailer', trailer: 'big' }, { do: 'undo' } ] );
	assert.equal( p.line(), 'Put back: the trailer is still out.' );
	const q = site();
	q.press( 'Not ours' );
	await settle();
	assert.equal( q.line(), 'Nothing logged.' );
} );

test( 'a log asked for by another app waits for a tap to open the camera', async () => {
	const p = panel( {}, { answers: { 'POST mkt/log': { item: log( 5, { incomplete: true, status: 'incomplete', missing_what: 'x', next: { role: 'start' } } ) } } } );
	p.Z.launch( { log: 'trailer' } );
	await settle();
	assert.deepEqual( [ p.opened.length, p.line() ], [ 0, 'Big trailer logged: take the photo where it stands.Take the photoUpload the photo' ] );
	p.press( 'Take the photo' );
	assert.equal( p.opened[ 0 ].options.for.ref, 'p5' );
} );

test( 'one log opened at the step that was pressed', async () => {
	const p = panel( {}, { answers: { 'GET mkt/5': { item: log( 5 ) }, 'GET mkt/6': { item: log( 6, { status: 'back', section: 'done', can: {} } ) }, 'GET mkt/8': { item: log( 8, { status: 'planned', section: 'coming', where: '', can: { drop: true } } ) }, 'GET mkt/9': new Error( 'That log is not there.' ), 'POST mkt/5/pickup': { item: log( 5 ) } } } );
	p.Z.launch( { mkt: '5', do: 'pickup' } );
	await settle();
	assert.ok( p.line().startsWith( 'Big trailer: take the photo where you leave it.' ) );
	p.press( 'Take the photo' );
	assert.deepEqual( JSON.parse( JSON.stringify( p.opened[ 0 ].options.for ) ), { app: 'route-planner', kind: 'trailer_end', ref: 'p5' } );
	assert.equal( p.posted( 'mkt/5/pickup' ).length, 1 );
	p.M.line = null;
	p.Z.launch( { mkt: 6, do: 'pickup' } );
	await settle();
	assert.equal( p.line(), '', 'one already back is only shown' );
	p.Z.launch( { mkt: 8, do: 'drop' } );
	await settle();
	assert.ok( p.line().startsWith( 'Drop off Big trailer: take the photo where it stands.' ) );
	p.Z.launch( { mkt: 9 } );
	await settle();
	assert.equal( p.line(), 'That log is not there.' );
	p.Z.launch( { mkt: 'x' } );
	p.Z.launch( null );
} );

/* ── the Start tab ────────────────────────────────────────────────────────── */

const BOOT = { vocab: [], pending: [], drives: [], audio: [], plan: { today: '2026-01-05', negative: [], send: 0 } };
async function app( boot, launch ) {
	const p = page( [], { answers: { 'GET audio': { audio: [] }, 'GET boot': Object.assign( {}, BOOT, boot ), 'GET mkt/5': { item: log( 5 ) }, 'POST mkt/log': { item: log( 6, { kind: 'signs' } ) } } } );
	const root = p.body.appendChild( new p.El( 'div' ) );
	root.id = 'zrp-app';
	if ( launch ) { p.document.on.zdz_app_launch = []; }
	p.run( 'plan.js' );
	p.run( 'marketing.js' );
	p.run( 'app.js' );
	if ( launch ) { p.document.dispatch( 'zdz_app_launch', { appId: 'route-planner', options: launch } ); }
	await settle();
	return Object.assign( p, { root, tab: () => root.querySelector( '.zrp-tab[aria-selected="true"]' ).textContent, tabs: () => root.querySelectorAll( '.zrp-tab' ).map( ( t ) => t.textContent ) } );
}

test( 'the app opens on Start once the business logs trailers or signs, else where it always did', async () => {
	const p = await app( { marketing: start() } );
	assert.deepEqual( [ p.tab(), p.tabs()[ 0 ] ], [ 'Start', 'Start' ] );
	assert.ok( p.root.querySelector( '#zrp-mkt-trailer' ) );
	const q = await app( { marketing: start( { front: 0 } ) } );
	assert.deepEqual( [ q.tab(), q.tabs()[ 0 ] ], [ 'Plan', 'Start' ], 'nothing set up: the tab is there, the app opens on Plan' );
	const r = await app( {} );
	assert.deepEqual( [ r.tab(), r.tabs() ], [ 'Plan', [ 'Plan', 'Survey', 'Review', 'Map' ] ], 'someone who may not log sees no such tab' );
} );

test( 'a log opened from another app lands on Start, now or once the app has loaded', async () => {
	const p = await app( { marketing: start( { front: 0 } ) }, { mkt: 5, do: 'pickup' } );
	assert.equal( p.tab(), 'Start' );
	assert.ok( p.root.textContent.includes( 'Big trailer: take the photo where you leave it.' ) );
	const q = await app( { marketing: start( { front: 0 } ) } );
	q.document.dispatch( 'zdz_app_launch', { appId: 'route-planner', options: { log: 'signs' } } );
	await settle();
	assert.equal( q.tab(), 'Start' );
	assert.ok( q.root.textContent.includes( 'Yard signs logged: one photo at each sign.' ) );
	q.root.querySelector( '#zrp-go-survey' ).click();
	assert.equal( q.tab(), 'Survey' );
} );

test( 'with the trailer planner here, its script draws the tab and holds the panel', async () => {
	const seen = [];
	const p = page( [], { answers: { 'GET audio': { audio: [] }, 'GET boot': Object.assign( {}, BOOT, { marketing: start(), trailer: { ready: 1 } } ) }, win: { ZRP_Trailer: { render( main, x ) { seen.push( [ x.cfg().ready, x.mk().trailer, x.isFront(), x.hasPlan() ] ); main.innerHTML = '<div id="zrp-mkt-slot"></div>'; x.go( 'plan', {} ); }, leave() { seen.push( 'left' ); } } } } );
	const root = p.body.appendChild( new p.El( 'div' ) );
	root.id = 'zrp-app';
	p.run( 'plan.js' );
	p.run( 'marketing.js' );
	p.run( 'app.js' );
	await settle();
	assert.deepEqual( seen.find( Array.isArray ), [ 1, 'big', true, true ] );
	assert.equal( seen[ seen.length - 1 ], 'left', 'told when another tab opens' );
} );
