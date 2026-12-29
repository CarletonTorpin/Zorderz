/**
 * Route Planner: a sentence on the page. It is read by the server, the plan starts by itself, the best route is picked and
 * checked with Doorhangers, and one press is left. Nothing is made without that press, and no press makes two routes.
 *
 * Run: node --test tests/js/route-planner-sentence.test.mjs
 *
 * The app itself (app.js, plan.js, marketing.js) with Doorhangers' walks.js, in a made-up town.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { app, boot, hood, reading, row, WX } from './support/route-planner-town.mjs';

const SAY = 'two routes in Northtown on Saturday from 9';
const refused = ( http, code, message ) => ( { http, json: { code, message } } );
const edge = ( http, head ) => ( { http, head } );   // the host's edge: no words of the site's
const texts = ( els ) => els.map( ( e ) => e.textContent.trim() );
/** The app after a sentence whose reading is `r`. */
async function said( r = reading(), o = {} ) {
	const p = await app( { ...o, answers: { 'POST ask': r, ...( o.answers || {} ) } } );
	await p.say( SAY );
	await p.after( 50 );
	return p;
}

/* ── one sentence, one press ──────────────────────────────────────────────────── */

test( 'the sentence is read, the plan starts, the best route is checked, and nothing is made', async () => {
	const p = await said();
	assert.deepEqual( p.bodies( 'POST ask' ), [ { text: SAY } ] );
	assert.deepEqual( p.bodies( 'POST plan' ), [ { area: 'Northtown', date: '2027-03-13', count: 2, hours: 2, start: 9, product: '', wishes: [] } ] );
	assert.equal( p.count( 'POST plan/send' ), 1, 'Doorhangers checked the picked one' );
	assert.equal( p.count( 'POST plan/create' ), 0 );
	assert.deepEqual( texts( p.all( '.zrp-chiprow button' ) ), [ '2 routes', 'Northtown', 'Sat, Mar 13', 'from 9 am', 'Change' ] );
	assert.ok( p.see( '#zrp-planwrap' ).classList.contains( 'is-compact' ) && ! p.see( '#zrp-planwrap' ).classList.contains( 'is-form-open' ), 'the form is folded: the chips are the form' );
	assert.ok( p.button( 'Make this route' ) && p.button( '1 other route' ) );
	assert.match( p.see( '.zrp-wx1 summary' ).textContent, /^Good for hanging, 10 am–12 pm$/ );
} );

test( 'one press makes one route, however often it is pressed', async () => {
	let land;
	const p = await said( reading(), { answers: { 'POST plan/create': () => new Promise( ( go ) => { land = go; } ) } } );
	p.button( 'Make this route' ).click();
	p.button( 'Make this route' ).click();
	await p.settle();
	assert.deepEqual( p.bodies( 'POST plan/create' ), [ { token: 'tok-1' } ] );
	land( { success: true, id: 41, logged: 1, message: 'Route #41 is planned in Doorhangers.' } );
	await p.settle();
	assert.ok( p.words().includes( 'Route #41 is planned in Doorhangers.' ) );
	await p.press( 'Start walking' );
	assert.deepEqual( p.opened, [ { id: 'doorhangers', options: { drop_id: 41 } } ] );
} );

test( 'neighbourhoods are read three at a time and kept in rank order', async () => {
	const open = [], o = { hoods: 5, answers: { 'POST plan/area': ( q ) => new Promise( ( go ) => open.push( { n: Math.round( ( q.envelope.ymin + 0.001 - 40 ) / 0.02 ), go } ) ) } };
	const p = await said( reading( { count: 3 } ), o );
	assert.deepEqual( open.map( ( x ) => x.n ), [ 0, 1, 2 ], 'three at once' );
	for ( const i of [ 2, 1, 0 ] ) { open[ i ].go( hood( open[ i ].n ) ); await p.settle(); }   // answered last to first
	open.slice( 3 ).forEach( ( x ) => x.go( hood( x.n ) ) );
	await p.settle();
	assert.equal( open.length, 4 );
	assert.match( p.bodies( 'POST plan/send' )[ 0 ].walks[ 0 ][ 0 ], /^0:/, 'the best is still the first ranked' );
} );

/* ── a press whose answer is lost ─────────────────────────────────────────────── */

const row1 = ( name, more = {} ) => ( { id: 7, at: '2027-03-10 18:00:20', by: 'Ann Example', by_id: 8, for: '', drop_id: 52, houses: 80, name, date: '2027-03-13', hours: '9-11', kind: 'planned', weather: 'ok', ...more } );

test( 'a lost answer is looked for in the list, and found', async () => {
	const p = await said( reading(), { answers: { 'POST plan/create': new Error( 'the line dropped' ) } } );
	p.site[ 'GET plan/sends' ] = { sends: [ row1( p.bodies( 'POST plan/send' )[ 0 ].streets.join( ' / ' ) ) ], planned: [] };
	await p.press( 'Make this route' );
	assert.equal( p.count( 'POST plan/create' ), 1, 'never pressed again by the page' );
	assert.ok( p.words().includes( 'Route #52 is planned in Doorhangers.' ) );
	assert.ok( ! p.button( 'Make this route' ) );
} );

test( 'not in the list: looked for three times before it is offered again', async () => {
	const p = await said( reading(), { answers: { 'POST plan/create': new Error( 'the line dropped' ) } } );
	await p.press( 'Make this route' );
	assert.match( p.words(), /No answer came back\. .*looking again in a moment/ );
	assert.ok( ! p.button( 'Make this route' ) && ! p.button( 'Send to Doorhangers' ), 'nothing is offered while it may still be being made' );
	await p.after( 60000 );
	assert.ok( ! p.button( 'Send to Doorhangers' ) );
	await p.after( 90000 );
	assert.match( p.words(), /is not in the list of sent routes, so it was most likely not made\. Send it again if you still want it\./ );
	assert.ok( p.button( 'Send to Doorhangers' ) );
	assert.equal( p.count( 'POST plan/create' ), 1 );
} );

test( 'somebody else\'s route of the same name is not this press', async () => {
	const p = await said( reading(), { answers: { 'POST plan/create': new Error( 'the line dropped' ) } } );
	p.site[ 'GET plan/sends' ] = { sends: [ row1( p.bodies( 'POST plan/send' )[ 0 ].streets.join( ' / ' ), { by_id: 9 } ) ], planned: [] };
	await p.press( 'Make this route' );
	assert.ok( ! p.words().includes( 'Route #52 is planned' ) );
} );

test( 'a route of the same name made before is not this press', async () => {
	const lost = { 'POST plan/create': new Error( 'the line dropped' ) };
	const p = await said( reading(), { answers: lost } ), name = p.bodies( 'POST plan/send' )[ 0 ].streets.join( ' / ' );
	p.site[ 'GET plan/sends' ] = { sends: [ row1( name, { at: '2027-03-10 16:00:00' } ) ], planned: [] };   // two hours old, and new to this page
	await p.press( 'Make this route' );
	assert.ok( ! p.words().includes( 'Route #52 is planned' ) );
	const q = await said( reading(), { answers: { ...lost, 'GET plan/sends': { sends: [ row1( name ) ], planned: [] } } } );   // in the list before the press
	await q.press( 'Make this route' );
	assert.ok( ! q.words().includes( 'Route #52 is planned' ) );
} );

test( 'one route in the list answers for one press', async () => {
	const p = await said( reading(), { answers: { 'POST plan/create': new Error( 'the line dropped' ), 'POST plan/send': ( q, n ) => ( { ok: true, token: 'tok-' + n, summary: { name: 'Example Ln', houses: 80, streets: q.streets, for: { is_you: true, name: '' }, due_by: q.date, due_text: q.date, hours_text: '9-11', walks: 1, lookup: [] } } ) } } );
	await p.press( 'Make this route' );
	await p.press( '1 other route' );
	await p.press( 'Pick' );
	await p.press( 'Make this route' );
	assert.equal( p.count( 'POST plan/create' ), 2, 'two routes of one name, and no answer to either' );
	p.site[ 'GET plan/sends' ] = { sends: [ row1( 'Example Ln' ) ], planned: [] };
	await p.after( 140000 );
	assert.deepEqual( p.all( '.zrp-route' ).map( ( r ) => [ r.textContent.includes( 'Sent to Doorhangers' ), r.textContent.includes( 'is not in the list of sent routes' ) ] ), [ [ true, false ], [ false, true ] ] );
} );

test( 'the list that cannot be read offers to be read again, not to send again', async () => {
	const p = await said( reading(), { answers: { 'POST plan/create': new Error( 'the line dropped' ) } } );
	p.site[ 'GET plan/sends' ] = new Error( 'no signal' );
	await p.press( 'Make this route' );
	assert.match( p.words(), /could not be read to check/ );
	assert.ok( p.button( 'Read the list again' ) && ! p.button( 'Send to Doorhangers' ) );
	p.site[ 'GET plan/sends' ] = { sends: [ row1( p.bodies( 'POST plan/send' )[ 0 ].streets.join( ' / ' ) ) ], planned: [] };
	await p.press( 'Read the list again' );
	assert.ok( p.words().includes( 'Route #52 is planned in Doorhangers.' ) );
} );

test( 'a check that ran out is made again once, and the press is still the person\'s', async () => {
	const p = await said( reading(), { answers: { 'POST plan/create': ( b, n ) => ( 1 === n ? refused( 400, 'expired', 'That check has run out.' ) : { success: true, id: 43, logged: 2 } ) } } );
	await p.after( 700000 );
	await p.press( 'Make this route' );
	assert.deepEqual( [ p.count( 'POST plan/send' ), p.count( 'POST plan/create' ) ], [ 2, 1 ] );
	assert.match( p.words(), /That check had run out \(10 minutes\), so it was made again\. Press Make this route\./ );
	await p.press( 'Make this route' );
	assert.deepEqual( p.bodies( 'POST plan/create' ).map( ( b ) => b.token ), [ 'tok-1', 'tok-2' ] );
} );

test( 'a check that runs out a second time is not made a third time: the press may have been used', async () => {
	const p = await said( reading(), { answers: { 'POST plan/create': refused( 400, 'expired', 'That check has run out.' ) } } );
	await p.after( 700000 );
	await p.press( 'Make this route' );
	await p.after( 700000 );
	await p.press( 'Make this route' );
	assert.deepEqual( [ p.count( 'POST plan/send' ), p.count( 'POST plan/create' ) ], [ 2, 2 ] );
	assert.match( p.words(), /Doorhangers no longer holds that check\. The route may already have been made\.|is not in the list of sent routes/ );
} );

test( 'a refusal of the site\'s own is shown as it is', async () => {
	const p = await said( reading(), { answers: { 'POST plan/create': refused( 400, 'hung', 'Quiet Way was hung this morning.' ) } } );
	await p.press( 'Make this route' );
	assert.ok( p.words().includes( 'Quiet Way was hung this morning.' ) );
	assert.equal( p.count( 'POST plan/create' ), 1 );
} );

/* ── the chips are the form ───────────────────────────────────────────────────── */

test( 'a chip opens the form at its own field, and a change plans the sentence again', async () => {
	const p = await said();
	p.see( '.zrp-chiprow [data-k="count"]' ).click();
	assert.ok( p.see( '#zrp-planwrap' ).classList.contains( 'is-form-open' ) );
	assert.equal( p.doc.activeElement.id, 'zrp-p-count' );
	p.see( '#zrp-p-count' ).value = '3';
	await p.press( 'Plan routes' );
	await p.after( 50 );
	assert.equal( p.bodies( 'POST plan' )[ 1 ].count, 3 );
	assert.deepEqual( texts( p.all( '.zrp-chiprow button' ) ), [ '3 routes', 'Northtown', 'Sat, Mar 13', 'from 9 am', 'Change' ], 'the chip says what is planned now' );
	assert.ok( p.see( '.zrp-chiprow [data-k="count"]' ).classList.contains( 'is-soft' ), 'and that it was not said' );
	assert.ok( p.button( 'Make this route' ), 'still one press' );
} );

test( 'what may have mattered waits for a press, and says so', async () => {
	const note = 'Not understood, and it may matter: “4100 example dr”. Check the form, then Plan routes.';
	const p = await said( reading( { go: false, hold: 'words', unread: [ '4100 example dr' ], notes: [ note ], asks: [ note ] } ) );
	assert.equal( p.count( 'POST plan' ), 0 );
	assert.ok( p.see( '#zrp-planwrap' ).classList.contains( 'is-form-open' ) );
	assert.match( p.words(), /Not used: “4100 example dr”/ );
	assert.ok( p.words().includes( note ) );
	await p.press( 'Plan routes' );
	await p.after( 50 );
	assert.equal( p.count( 'POST plan' ), 1 );
	assert.ok( ! p.words().includes( note ), 'what was asked for is answered' );
	assert.ok( p.button( 'Make this route' ) );
} );

test( 'a day that was ruled out is never filled in for the person', async () => {
	const p = await said( reading( { go: false, hold: 'day', date: '', day_open: true, asks: [ 'Pick the day.' ], notes: [ 'Pick the day.' ], chips: [ { k: 'area', text: 'Northtown' } ] } ) );
	assert.equal( p.see( '#zrp-p-date' ).value, '' );
	await p.press( 'Plan routes' );
	assert.equal( p.count( 'POST plan' ), 0 );
	assert.ok( p.words().includes( 'Pick the day, then Plan routes.' ) );
	p.see( '#zrp-p-date' ).value = '2027-03-15';
	await p.press( 'Plan routes' );
	assert.equal( p.bodies( 'POST plan' )[ 0 ].date, '2027-03-15' );
} );

test( 'who walks it: the person named is checked for, two named are asked about', async () => {
	const start = boot( {}, { people: [ { id: 8, name: 'Ann Example' }, { id: 9, name: 'Bo Sample' } ] } );
	const p = await said( reading( { for: 'Bo Sample' } ), { start } );
	assert.equal( p.bodies( 'POST plan/send' )[ 0 ].for, 'Bo Sample' );
	const q = await said( reading( { ask_who: true, notes: [ 'More than one person was named.' ] } ), { start } );
	assert.equal( q.count( 'POST plan/send' ), 0, 'nothing is checked for "you" meanwhile' );
	assert.ok( q.see( '#zrp-for' ) && q.button( 'Send to Doorhangers' ) );
} );

/* ── no place said: where the phone is ────────────────────────────────────────── */

const NOWHERE = 'Where? Say the town or the ZIP, or type it in the box below.';
const noPlace = () => reading( { area: '', go: false, hold: 'where', where_note: NOWHERE, near_ok: true, asks: [ NOWHERE ], notes: [ NOWHERE ], chips: [ { k: 'count', text: '2 routes' } ] } );
const phone = ( geolocation ) => ( { navigator: { onLine: true, userAgent: 'test', geolocation } } );

test( 'the phone\'s ZIP code is used, asked for once and to 11 metres', async () => {
	let asked = 0;
	const p = await said( noPlace(), { win: phone( { getCurrentPosition( yes ) { asked++; yes( { coords: { latitude: 40.00123456, longitude: -100.00098765 } } ); } } ), answers: { 'POST plan/near': { ok: true, zip: '12345' } } } );
	assert.equal( asked, 1 );
	assert.deepEqual( p.bodies( 'POST plan/near' ), [ { lat: 40.0012, lng: -100.001 } ] );
	assert.equal( p.bodies( 'POST plan' )[ 0 ].area, '12345' );
	assert.ok( texts( p.all( '.zrp-chiprow button' ) ).includes( 'near you, 12345' ) );
	assert.ok( ! p.words().includes( NOWHERE ) );
} );

test( 'the phone is not asked where it is while something else is asked', async () => {
	let asked = 0;
	const words = 'Not understood, and it may matter: “not on saturday”. Check the form, then Plan routes.';
	const p = await said( reading( { ...noPlace().plan, near_ok: false, asks: [ NOWHERE, words ], notes: [ NOWHERE, words ] } ), { win: phone( { getCurrentPosition() { asked++; } } ) } );
	assert.equal( asked + p.count( 'POST plan/near' ) + p.count( 'POST plan' ), 0 );
	assert.ok( p.words().includes( NOWHERE ) && p.words().includes( words ) );
} );

test( 'a location that is not shared: the sentence waits and says why', async () => {
	const p = await said( noPlace(), { win: phone( { getCurrentPosition( yes, no ) { no( { code: 1 } ); } } ) } );
	assert.equal( p.count( 'POST plan' ) + p.count( 'POST plan/near' ), 0 );
	assert.ok( p.words().includes( 'Your phone\'s location was not shared. ' + NOWHERE ) );
} );

test( 'a phone that never answers is not waited for', async () => {
	const p = await said( noPlace(), { win: phone( { getCurrentPosition() {} } ) } );
	assert.match( p.words(), /No place said: finding the ZIP your phone is in/ );
	await p.after( 13000 );
	assert.match( p.words(), /Your phone did not say where it is in time\./ );
} );

/* ── what it is ranked for, the weather, the gate ─────────────────────────────── */

test( 'For and Count most go with the plan; a wish the form does not offer keeps its own words', async () => {
	const p = await said( reading( { product: 'mailboxes', wishes: [ 'owners', 'lot_size', 'not_a_wish' ], chips: [ { k: 'product', text: 'Mailboxes' }, { k: 'wish', key: 'owners', text: 'Homeowners' }, { k: 'wish', key: 'lot_size', text: 'Big lots' } ] } ) );
	assert.deepEqual( [ p.bodies( 'POST plan' )[ 0 ].product, p.bodies( 'POST plan' )[ 0 ].wishes ], [ 'mailboxes', [ 'owners', 'lot_size' ] ] );
	p.see( '.zrp-chiprow [data-key="lot_size"]' ).click();
	assert.equal( p.doc.activeElement.id, 'zrp-p-wish-lot_size' );
	assert.ok( p.see( '.zrp-wishes' ).open, 'its fold is opened' );
	p.doc.activeElement.click();
	assert.equal( p.see( '#zrp-p-wish-lot_size' ).getAttribute( 'aria-pressed' ), 'false' );
	assert.equal( p.count( 'POST plan' ), 1, 'nothing runs until Plan routes' );
	await p.press( 'Plan routes' );
	assert.deepEqual( p.bodies( 'POST plan' )[ 1 ].wishes, [ 'owners' ] );
} );

test( 'not a hanging day: said before the press, with the better day one tap away', async () => {
	const bad = { ...WX, status: 'flagged', reasons: [ 'Rain chance 80% (over 30%)' ], suggest: { date: '2027-03-15' } };
	const p = await app( { answers: { 'POST ask': reading() } } );
	const plan = p.site[ 'POST plan' ];
	p.site[ 'POST plan' ] = ( q ) => ( { ...plan( q ), forecast: '2027-03-13' === q.date ? bad : WX } );
	await p.say( SAY );
	await p.after( 50 );
	assert.match( p.see( '.zrp-wx1 summary' ).textContent, /^Not a hanging day: Rain chance 80% \(over 30%\)$/ );
	await p.press( 'Plan Mon, Mar 15 instead' );
	await p.after( 50 );
	assert.equal( p.bodies( 'POST plan' )[ 1 ].date, '2027-03-15' );
	assert.ok( texts( p.all( '.zrp-chiprow button' ) ).includes( 'Mon, Mar 15' ) );
} );

test( 'a private road: the card says what is on file, how old, and who is inside', async () => {
	const gates = { 'quiet way|12345': { on_file: true, from: '2025-01', old: true, customers: 'few' } };
	const p = await said( reading(), { town: { 0: { kind: { 'quiet way': 'private' }, gates } } } );
	const card = p.see( '.zrp-route.is-picked' );
	assert.match( card.seen, /Gated\. Code on file, may have changed \(from Jan 2025\)\. We have a few customers inside\. Look at the gate/ );
	assert.match( card.querySelector( '.zrp-rgate a' ).href, /^https:\/\/www\.google\.com\/maps\/@\?api=1&map_action=pano&viewpoint=40\.\d{6},-(?:99|100)\.\d{6}$/ );
} );

/* ── when the site is busy ────────────────────────────────────────────────────── */

test( 'a read the host turned away is asked again; a check or a press never is', async () => {
	const p = await said( reading(), { answers: { 'POST plan': ( q, n ) => ( 1 === n ? edge( 503 ) : undefined ) } } );
	const first = await app();
	p.site[ 'POST plan' ] = first.site[ 'POST plan' ];
	await p.after( 3000 );
	assert.equal( p.count( 'POST plan' ), 2 );
	assert.ok( p.button( 'Make this route' ) );
	const q = await said( reading(), { answers: { 'POST plan/send': edge( 503 ) } } );
	await q.after( 60000 );
	assert.equal( q.count( 'POST plan/send' ), 1 );
	assert.match( q.words(), /Doorhangers could not be asked: the site did not answer \(HTTP 503\)/ );
} );

test( 'a refusal the site itself worded is an answer', async () => {
	const p = await said( reading(), { answers: { 'POST plan': refused( 503, 'no_ranker', 'Ranking neighborhoods needs a ranker.' ) } } );
	await p.after( 60000 );
	assert.equal( p.count( 'POST plan' ), 1 );
	assert.ok( p.words().includes( 'Ranking neighborhoods needs a ranker.' ) );
} );

test( 'a neighbourhood that could not be read is not "too few houses"', async () => {
	const p = await said( reading(), { answers: { 'POST plan/area': refused( 502, 'map_down', 'The address map is down.' ) } } );
	assert.ok( p.words().includes( 'None of the neighborhoods could be read, so no route was cut.' ) );
	assert.ok( p.words().includes( 'The address map is down.' ) );
} );

/* ── from another app, and from Start ─────────────────────────────────────────── */

test( 'a sentence from the ask bar opens the Plan tab, once', async () => {
	const p = await app( { answers: { 'POST ask': reading() } } );
	await p.launch( { ask: SAY } );
	await p.after( 50 );
	assert.deepEqual( p.bodies( 'POST ask' ), [ { text: SAY } ] );
	assert.ok( p.button( 'Make this route' ) );
	p.all( '.zrp-tab' ).find( ( t ) => 'Survey' === t.textContent ).click();
	p.all( '.zrp-tab' ).find( ( t ) => 'Plan' === t.textContent ).click();
	await p.settle();
	assert.equal( p.count( 'POST ask' ), 1, 'a redraw does not read it again' );
} );

test( 'a sentence as long as the bar hands over is marked as cut', async () => {
	const p = await app( { answers: { 'POST ask': reading() } } );
	await p.launch( { ask: 'two routes '.repeat( 40 ) } );
	assert.deepEqual( [ p.bodies( 'POST ask' )[ 0 ].cut, p.bodies( 'POST ask' )[ 0 ].text.length ], [ 1, 300 ] );
} );

test( 'another launch lets the last sentence go: its chips, its open check and its day', async () => {
	const p = await said();
	await p.launch( { mode: 'plan', area: 'Exampleton' } );
	assert.ok( ! p.see( '.zrp-chiprow' ) && ! p.button( 'Make this route' ) );
	assert.deepEqual( [ p.see( '#zrp-p-area' ).value, p.see( '#zrp-p-date' ).value ], [ 'Exampleton', '2027-03-11' ], 'tomorrow again' );
} );

test( 'a newer sentence wins over an answer that comes late', async () => {
	const land = [];
	const p = await app( { answers: { 'POST ask': () => new Promise( ( go ) => land.push( go ) ) } } );
	await p.launch( { ask: 'two routes in Exampleton' } );
	await p.launch( { ask: SAY } );
	land[ 1 ]( reading() );
	await p.after( 50 );
	land[ 0 ]( reading( { area: 'Exampleton' } ) );
	await p.after( 50 );
	assert.deepEqual( p.bodies( 'POST plan' ).map( ( b ) => b.area ), [ 'Northtown' ] );
} );

test( 'a sentence that is no door-hanger plan', async () => {
	const p = await said( { ok: true, route: 'choose' } );
	assert.ok( p.words().includes( 'That did not read as a door-hanger plan.' ) );
	const q = await said( { ok: true, route: 'survey' } );
	assert.equal( q.all( '.zrp-tab' ).find( ( t ) => 'true' === t.getAttribute( 'aria-selected' ) ).textContent, 'Survey' );
} );

test( 'with the trailer\'s front on the page its own route is asked, and it carries on with the answer in hand', async () => {
	const parked = [], answer = { ok: true, ask: 'a1', areas: [] };
	const p = await app( { start: boot( { trailer: { park: 1, ready: 1 } } ), win: { ZRP_Trailer: { render() {}, park: ( extra, given ) => parked.push( [ extra, given ] ), toFront() {} } }, answers: { 'POST trailer/ask': answer } } );
	await p.launch( { ask: 'park the trailer in Northtown' } );
	assert.deepEqual( [ p.count( 'POST trailer/ask' ), p.count( 'POST ask' ) ], [ 1, 0 ] );
	assert.deepEqual( JSON.parse( JSON.stringify( parked ) ), [ [ { text: 'park the trailer in Northtown' }, answer ] ] );
	p.site[ 'POST trailer/ask' ] = reading();
	await p.launch( { ask: SAY } );
	await p.after( 50 );
	assert.ok( p.button( 'Make this route' ), 'a door-hanger plan is this page\'s' );
	p.site[ 'POST trailer/ask' ] = edge( 503 );
	await p.launch( { ask: SAY } );
	await p.after( 60000 );
	assert.equal( p.count( 'POST trailer/ask' ), 3, 'a search the front keeps is never asked for twice' );
} );

/* ── the form, the clock, the list ────────────────────────────────────────────── */

test( 'a plan made on the form keeps the form\'s own steps', async () => {
	const p = await app();
	p.see( '#zrp-p-area' ).value = 'Northtown';
	await p.press( 'Plan routes' );
	await p.after( 50 );
	assert.equal( p.count( 'POST plan/send' ), 0, 'nothing is picked or checked by itself' );
	assert.ok( ! p.see( '#zrp-planwrap' ).classList.contains( 'is-compact' ) );
	assert.ok( p.words().includes( 'Ranked for any product by homeowners and older homes (most first).' ) );
	await p.press( 'Pick' );
	assert.ok( p.button( 'Send to Doorhangers' ) );
} );

test( 'a page left open over midnight knows the day', async () => {
	const p = await app();
	assert.equal( p.see( '#zrp-p-date' ).value, '2027-03-11' );
	await p.after( 7 * 3600000 );
	await p.launch( { mode: 'plan' } );
	assert.deepEqual( [ p.see( '#zrp-p-date' ).value, p.see( '#zrp-p-date' ).getAttribute( 'min' ) ], [ '2027-03-12', '2027-03-11' ] );
} );

test( 'hours on a 24-hour clock where the business reads one', async () => {
	const p = await app( { win: { zdzData: { l10n: { hour12: false } } } } );
	assert.equal( p.see( '#zrp-p-start' ).querySelector( 'option' ).textContent, '08:00' );
} );

test( 'the routes planned in Doorhangers are one tap from walking', async () => {
	const p = await app( { answers: { 'GET plan/sends': { sends: [], planned: [ { drop_id: 77, name: '<b>Alder Ct</b>', houses: 40, date: '2027-03-11', hours: '9-11', for: 'Ann Example', est_min: 60 } ] } } } );
	assert.match( p.see( '#zrp-dhplanned' ).seen, /<b>Alder Ct<\/b> · 40 houses · about 60 min · Thu, Mar 11 · 9-11 · for Ann Example/ );
	await p.press( 'Start walking' );
	assert.deepEqual( p.opened, [ { id: 'doorhangers', options: { drop_id: 77 } } ] );
} );

test( 'what people typed is shown as text, never as markup', async () => {
	const p = await said( reading( { go: false, hold: 'words', unread: [ '<img src=x onerror=alert(1)>' ], notes: [ '<script>x</script>' ], chips: [ { k: 'area', text: '<i>Northtown</i>' } ] } ) );
	assert.ok( ! p.see( 'img' ) && ! p.see( 'script' ) && ! p.see( 'i' ) );
	assert.ok( p.words().includes( '<img src=x onerror=alert(1)>' ) );
} );
