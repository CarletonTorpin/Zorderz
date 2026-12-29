/**
 * Route Planner's "Place yard signs": corners on a map, and one tap that books the whole drop.
 *
 * What the page is answered here is what the app's own classes answer (support/route-planner-signs.json, made by the .php of
 * that name; the last test holds its shape to theirs where the search for places is on the site).
 * Run: node --test tests/js/route-planner-place-signs.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { page, settle } from './support/route-planner-page.mjs';
import { leaflet, esc, plain, refusal, shape } from './support/route-planner-map.mjs';

const A = JSON.parse( readFileSync( new URL( './support/route-planner-signs.json', import.meta.url ), 'utf8' ) ).signs;
const PROJECT = '01J8ZQ4T7M0000000000000001';
const KEY = '07'.repeat( 12 );
const only = ( r, more ) => Object.assign( plain( r ), more );
const ids = ( list ) => list.map( ( p ) => p.id );
/** The kept corners with some of them changed: { a0-31: { state: 'reading' } }. */
const pick = ( change = {}, more = {} ) => { const r = plain( A.pick ); r.pins.concat( r.spares ).forEach( ( p ) => Object.assign( p, change[ p.id ] || {} ) ); return Object.assign( r, more ); };
const FIRST = A.pick.pins[ 0 ].id;
const spare = ( n ) => only( A.pick.pins[ 0 ], { id: 'a9-' + n, title: 'Spare ' + n, lat: 40.01, lng: -90.01 * n } );

/** Yard signs in the front's place. cfg: over what the page started with; bridge: whether other apps can be opened. */
function signs( { answers = {}, cfg = {}, win = {}, bridge = true } = {} ) {
	const said = [], front = [], logs = [], { L, maps } = leaflet();
	const all = Object.assign( { 'POST signs/ask': () => A.ask, 'POST trailer/area': () => ( { ok: true } ), 'POST signs/pick': () => A.pick, 'POST signs/book': () => A.book, [ 'POST mkt/' + A.book.item.id + '/undo' ]: () => ( { ok: true } ) }, answers );
	for ( const k of Object.keys( all ) ) { const was = all[ k ]; all[ k ] = ( b ) => { const r = 'function' === typeof was ? was( b ) : was; return r instanceof Error || r instanceof Promise ? r : plain( r ); }; }
	const p = page( [ 'signs.js' ], { answers: all, camera: bridge, win: Object.assign( { L, ZRP_Marketing: { refresh: () => logs.push( 'read' ) }, ZRP_Zones: { paint: ( m, z ) => { m.zones = z; } } }, win ) } );
	const root = p.body.appendChild( new p.El( 'div' ) ), main = root.appendChild( new p.El( 'div' ) );
	main.id = 'zrp-main';
	const yard = Object.assign( {}, A.boot, cfg ), F = p.window.ZRP_SignFind;
	const x = { api: p.api, esc, toast: ( m ) => said.push( m ), root, cfg: () => ( { yard } ), isFront: () => p.front };
	p.front = true;
	p.showing = true;
	F.bind( x, { showing: () => p.showing, back() { p.showing = false; front.push( 'back' ); }, says: ( w ) => front.push( w ) } );
	const out = Object.assign( p, {
		F, main, x, said, front_said: front, logs, maps, map: () => maps[ maps.length - 1 ],
		S: () => F._state(), see: ( s ) => main.querySelector( s ), seeAll: ( s ) => main.querySelectorAll( s ), words: () => main.textContent,
		button: ( w ) => main.querySelectorAll( 'button' ).find( ( b ) => b.textContent.trim() === w ),
		press( w ) { const b = out.button( w ); assert.ok( b, 'a button says "' + w + '" (there are: ' + main.querySelectorAll( 'button' ).map( ( e ) => e.textContent ).join( ' | ' ) + ')' ); b.click(); },
		posted: ( path ) => plain( p.asked.filter( ( a ) => a.path === 'POST ' + path ).map( ( a ) => a.body ) ),
		card: ( id ) => main.querySelector( '[data-pin="' + id + '"]' ) || main.querySelector( '[data-home="' + id + '"]' ),
		cards: () => main.querySelectorAll( '[data-pin]' ).map( ( c ) => c.getAttribute( 'data-pin' ) ), chips: () => main.querySelectorAll( '.zrp-chip' ).map( ( c ) => c.textContent + ( 'true' === c.getAttribute( 'aria-pressed' ) ? '*' : '' ) ),
		alert: () => ( main.querySelector( '[role="alert"]' ) || { textContent: '' } ).textContent, doIt: () => main.querySelector( '#zrp-sg-doit' ),
		waiting: ( ms ) => p.timers.filter( ( t ) => t.ms === ms && ! t.ran ).length,
		async timer( ms ) { const t = p.timers.find( ( x2 ) => x2.ms === ms && ! x2.ran ); assert.ok( t, 'something waits ' + ms + ' ms' ); t.ran = true; t.fn(); await settle(); },
		async run( extra ) { F.draw( main ); F.run( extra ); await settle(); },
	} );
	return out;
}
async function found( more ) { const p = signs( more ); await p.run( {} ); return p; }

/* ── the search ───────────────────────────────────────────────────────────── */

test( 'one tap: what was asked, each area\'s roads, then the corners, said as it goes', async () => {
	const lands = [];
	const p = signs( { answers: { 'POST trailer/area': () => new Promise( ( go ) => { lands.push( go ); } ) } } );
	p.F.draw( p.main );
	p.F.run( {} );
	assert.ok( p.words().includes( 'Reading what you asked…' ) );
	await settle();
	assert.ok( p.words().includes( 'Reading the road map… (0 of 2)' ) );
	assert.deepEqual( p.posted( 'trailer/area' ), [ { ask: A.ask.ask, key: 'a0' }, { ask: A.ask.ask, key: 'a1' } ] );
	lands[ 1 ]( {} );
	await settle();
	assert.ok( p.words().includes( 'Reading the road map… (1 of 2)' ) );
	assert.equal( p.posted( 'signs/pick' ).length, 0 );
	lands[ 0 ]( {} );
	await settle();
	assert.deepEqual( p.posted( 'signs/pick' ), [ { ask: A.ask.ask } ] );
	assert.deepEqual( [ p.cards(), p.see( '[role="status"]' ), p.F.says(), p.front_said ], [ ids( A.pick.pins ), null, A.pick.says, [ A.ask.says, A.pick.says ] ], 'the front\'s button says what was asked last' );
	assert.equal( p.doIt().textContent, A.pick.drop.button, 'the button\'s words are the site\'s own' );
	assert.ok( p.words().includes( A.pick.notes[ 0 ] ) && p.words().includes( A.ask.notes[ 0 ] ) );
} );

test( 'a card says the corner, its reasons, its place\'s rule with the section linked, and how long it stays', async () => {
	const p = await found(), c = p.card( FIRST ), pin = A.pick.pins[ 0 ];
	assert.equal( c.querySelector( 'h3' ).textContent, pin.title + ' ' + pin.side + ', ' + pin.in );
	assert.deepEqual( [ c.querySelector( '.zrp-pin' ).textContent, c.querySelector( '.zrp-tscore' ).textContent, c.querySelector( '.zrp-zon' ).textContent ], [ '1', String( pin.score ), 'Quarry zone' ] );
	assert.equal( c.querySelector( '.zrp-lead' ).textContent, pin.reasons[ 0 ].text + ' ' + pin.reasons[ 0 ].src );
	assert.equal( c.querySelectorAll( '.zrp-why li' ).length, pin.reasons.length - 1 );
	const a = c.querySelector( '.zrp-rule a' );
	assert.deepEqual( [ c.querySelector( '.zrp-rule' ).textContent, a.textContent, a.getAttribute( 'href' ), a.getAttribute( 'rel' ) ], [ pin.rule.line, 'Section 1.10', pin.rule.url, 'noopener noreferrer' ] );
	assert.ok( c.textContent.includes( 'Stays 4 weeks' ) );
	assert.equal( c.querySelector( 'a.zrp-btn' ).getAttribute( 'href' ), pin.street_view );
	assert.ok( p.see( '.zrp-rules' ).textContent.includes( 'Exampleton · lets a sign stand · Section 1.10' ) && p.see( '.zrp-rules' ).textContent.includes( 'This is not legal advice.' ) );
} );

test( 'the corners and the homes are on the map by their numbers, over the zones', async () => {
	const p = await found(), pins = p.map().layers.filter( ( l ) => 'marker' === l.kind );
	assert.deepEqual( pins.map( ( l ) => [ l.o.icon.html, l.o.icon.className ] ), [ [ '<span class="zdz-pair">1</span>', 'zrp-tpin' ], [ '<span class="zdz-pair">2</span>', 'zrp-tpin' ], [ '<span class="zdz-pair">3</span>', 'zrp-tpin' ], [ '<span class="zdz-pair">H1</span>', 'zrp-tpin is-home' ], [ '<span class="zdz-pair">H2</span>', 'zrp-tpin is-home' ] ] );
	assert.deepEqual( [ p.map().bounds.length, p.map().zones.map( ( z ) => z.name ) ], [ 5, A.pick.zones.map( ( z ) => z.name ) ] );
	pins[ 1 ].press();
	assert.ok( p.card( A.pick.pins[ 1 ].id ).seen );
	pins[ 3 ].press();
	assert.ok( p.card( A.pick.homes[ 0 ].id ).seen );
} );

test( 'a chip changes one thing and asks again; the rest stays the site\'s to keep', async () => {
	const p = await found();
	assert.deepEqual( p.chips(), [ '−', '+', '2 weeks', '4 weeks*', 'Near schools*', 'Corner sign (3 free)', 'Small sign*', 'Focus zones ▾' ] );
	for ( const [ sel, body ] of [ [ '[data-count="1"]', { count: 4 } ], [ '[data-count="-1"]', { count: 2 } ], [ '[data-days="14"]', { days: 14 } ], [ '[data-near]', { near: [] } ], [ '[data-design="corner"]', { design: 'corner' } ] ] ) {
		p.see( sel ).click();
		assert.deepEqual( p.posted( 'signs/ask' ).pop(), body );
		p.see( sel ).click();
		await settle();
		assert.equal( p.S().busy, false );
	}
	assert.equal( p.posted( 'signs/ask' ).length, 6, 'a second press while one is asked is not sent' );
} );

test( 'where: a place typed, a focus zone, or all of them', async () => {
	const p = await found();
	const open = () => p.see( '#zrp-sg-place' ).click();
	open();
	assert.deepEqual( p.chips().slice( -4 ), [ 'Go', 'Quarry', 'Model Estates', 'All focus zones*' ] );
	p.see( '#zrp-sg-where' ).value = ' Northtown ';
	p.see( '#zrp-sg-where' ).fire( 'keydown', { key: 'x' } );
	p.see( '#zrp-sg-where' ).fire( 'keydown', { key: 'Enter' } );
	await settle();
	open();
	p.see( '#zrp-sg-where' ).value = '00001';
	p.press( 'Go' );
	await settle();
	open();
	p.press( 'Quarry' );
	await settle();
	open();
	p.press( 'All focus zones' );
	await settle();
	assert.deepEqual( p.posted( 'signs/ask' ).slice( 1 ), [ { where: 'Northtown' }, { where: '00001' }, { where: 'zone:3' }, { where: '' } ] );
} );

test( 'what this site does not have is not offered: no schools, one design, fewer days', async () => {
	const bare = { designs: [ A.ask.designs[ 1 ] ], zones: [], set: only( A.ask.set, { days: 10, near: [], count: 15 } ) };
	const p = await found( { cfg: { schools: 0, most: { count: 15, days: 21 } }, answers: { 'POST signs/ask': only( A.ask, bare ), 'POST signs/pick': pick( {}, { set: bare.set } ) } } );
	assert.deepEqual( p.chips(), [ '−', '+', '10 days*', '2 weeks', 'Best areas ▾' ] );
	assert.deepEqual( [ p.see( '[data-count="1"]' ).disabled, p.see( '[data-count="-1"]' ).disabled ], [ true, false ] );
	p.see( '#zrp-sg-place' ).click();
	assert.equal( p.see( '#zrp-sg-where' ).getAttribute( 'placeholder' ), 'a ZIP or a place' );
} );

test( 'an area that could not be read is named, and the others still count', async () => {
	const p = await found( { answers: { 'POST trailer/area': ( b ) => ( 'a0' === b.key ? refusal( 'The road map did not answer.' ) : {} ) } } );
	assert.ok( p.words().includes( 'Quarry: The road map did not answer.' ) );
	assert.equal( p.cards().length, 3 );
} );

test( 'a refusal, and nothing found, are said', async () => {
	const p = await found( { answers: { 'POST signs/ask': () => refusal( 'No yard sign is on the list yet. An owner or an administrator adds it.', { status: 409 } ) } } );
	assert.deepEqual( [ p.alert(), p.S().busy ], [ 'No yard sign is on the list yet. An owner or an administrator adds it.', false ] );
	const down = [ A.ask, refusal( 'The road map did not answer.', { status: 502 } ) ], again = await found( { answers: { 'POST signs/ask': () => down.shift() } } );
	again.see( '[data-days="14"]' ).click();
	await settle();
	assert.deepEqual( [ again.alert(), again.cards(), !! again.see( '[data-days="14"]' ) ], [ 'The road map did not answer.', [], true ], 'the chips are there to try another' );
	const q = await found( { answers: { 'POST signs/pick': pick( {}, { pins: [], spares: [], homes: [], notes: [ 'Every corner there is taken.' ] } ) } } );
	assert.ok( q.words().includes( 'No corners found.' ) && q.words().includes( 'Every corner there is taken.' ) );
	assert.deepEqual( [ q.doIt(), q.see( '#zrp-sgmap' ).style.display ], [ null, 'none' ] );
	const r = await found( { answers: { 'POST signs/ask': { ok: true, route: 'plan' } } } );
	assert.equal( r.alert(), 'That did not go through. Try again.' );
} );

test( 'the answers of a search given up change nothing', async () => {
	const lands = [];
	const p = signs( { answers: { 'POST signs/ask': () => new Promise( ( go ) => { lands.push( go ); } ) } } );
	p.F.draw( p.main );
	p.F.run( {} );
	p.press( 'Start over' );
	assert.deepEqual( [ p.front_said, p.S().busy ], [ [ 'back' ], false ] );
	p.showing = true;
	p.F.run( { count: 1 } );
	lands[ 0 ]( plain( A.ask ) );
	await settle();
	assert.deepEqual( [ p.posted( 'trailer/area' ).length, p.S().busy ], [ 0, true ] );
	lands[ 1 ]( plain( A.ask ) );
	await settle();
	assert.equal( p.cards().length, 3 );
} );

test( 'a sentence about yard signs brings its answer with it', async () => {
	const p = signs();
	p.F.draw( p.main );
	p.F.took( plain( A.ask ) );
	await settle();
	assert.deepEqual( [ p.posted( 'signs/ask' ).length, p.posted( 'trailer/area' ).length, p.cards().length ], [ 0, 2, 3 ] );
} );

/* ── taking one off ───────────────────────────────────────────────────────── */

test( 'Not this one puts a spare in its place, and it stays off when the corners come again', async () => {
	const p = await found( { answers: { 'POST signs/pick': pick( { [ A.pick.pins[ 1 ].id ]: { state: 'reading' } }, { spares: [ spare( 1 ) ], waiting: { ST: 'Sampletown' } } ), 'GET sign/rules?jur=ST': { ok: true, rules: { ST: A.pick.rules.ST } } } } );
	const [ one, two, three ] = ids( A.pick.pins );
	p.card( one ).querySelector( '[data-not]' ).click();
	assert.deepEqual( [ p.cards(), p.card( 'a9-1' ).querySelector( '.zrp-pin' ).textContent ], [ [ 'a9-1', two, three ], '1' ] );
	p.card( three ).querySelector( '[data-not]' ).click();
	assert.deepEqual( p.cards(), [ 'a9-1', two ], 'no spare is left' );
	p.card( A.pick.homes[ 0 ].id ).querySelector( '[data-not]' ).click();
	assert.deepEqual( [ p.seeAll( '[data-home]' ).length, p.see( '[data-home] .zrp-pin' ).textContent ], [ 1, 'H1' ] );
	await p.timer( 8000 );
	assert.equal( p.posted( 'signs/pick' ).length, 2 );
	assert.deepEqual( [ p.cards(), p.seeAll( '[data-home]' ).length ], [ [ 'a9-1', two ], 1 ], 'nothing taken off comes back' );
} );

/* ── a place's rules ──────────────────────────────────────────────────────── */

test( 'corners wait grey while their place\'s rules are read, and unlock by themselves', async () => {
	const ST = A.pick.pins[ 1 ].id, reading = { state: 'reading', rule: { jur: 'ST', name: 'Sampletown', line: 'Reading the sign rules of Sampletown…', url: '', section: '', wait: true } };
	const answers = [ pick( { [ ST ]: reading }, { waiting: { ST: 'Sampletown' } } ), pick() ], rules = [ { ok: true, rules: { ST: only( A.pick.rules.ST, { wait: true } ) } }, refusal( 'offline', { net: true } ), { ok: true, rules: { ST: A.pick.rules.ST } } ];
	const p = await found( { answers: { 'POST signs/pick': () => answers.shift(), 'GET sign/rules?jur=ST': () => rules.shift() } } );
	assert.equal( p.card( ST ).className, 'zrp-spot is-grey' );
	assert.ok( p.card( ST ).textContent.includes( 'It unlocks by itself when the rules are read.' ) && p.words().includes( '1 grey pin is left out.' ) );
	assert.equal( p.doIt().textContent, 'Do it · Tue, Jan 6, 9 am · 2 signs + 2 homes to ask' );
	assert.ok( p.see( '.zrp-sr[role="status"]' ).textContent.startsWith( 'Reading the sign rules of Sampletown.' ) );
	await p.timer( 8000 );
	assert.equal( p.posted( 'signs/pick' ).length, 1, 'not read yet: the corners are left alone' );
	await p.timer( 8000 );
	await p.timer( 8000 );
	assert.deepEqual( [ p.card( ST ).className, p.doIt().textContent, p.waiting( 8000 ) ], [ 'zrp-spot', A.pick.drop.button, 0 ] );
} );

test( 'the page asks for four minutes and no longer, and not at all on another tab', async () => {
	const p = await found( { answers: { 'POST signs/pick': pick( {}, { waiting: { ST: 'Sampletown' } } ), 'GET sign/rules?jur=ST': { ok: true, rules: {} } } } );
	p.F.leave();
	assert.equal( p.S().poll, null );
	p.timers.forEach( ( t ) => { t.ran = true; } );
	p.F.draw( p.main );
	assert.equal( p.waiting( 8000 ), 1, 'back on the corners it goes on' );
	p.S().pollUntil = Date.now() - 1;
	await p.timer( 8000 );
	assert.equal( p.waiting( 8000 ), 0 );
} );

test( 'a corner whose place is not clear stays out, and its rules can be read once more', async () => {
	const change = { [ FIRST ]: { state: 'unclear' } }, waits = only( A.pick.rules.EX, { wait: true } );
	const off = await found( { answers: { 'POST signs/pick': pick( change ) } } );
	assert.equal( off.see( '[data-reread]' ), null, 'nothing reads rules here' );
	const p = await found( { cfg: { rules: 1 }, answers: { 'POST signs/pick': pick( change ), 'POST sign/rules/read': { ok: true, status: 'queued', rule: waits } } } );
	assert.ok( p.card( FIRST ).textContent.includes( 'Left out: what this place says about signs at corners is not clear.' ) );
	p.press( 'Read its rules again' );
	await settle();
	assert.deepEqual( [ p.posted( 'sign/rules/read' ), p.said, p.posted( 'signs/pick' ).length ], [ [ { jur: 'EX' } ], [ 'Reading the sign rules of Exampleton again…' ], 2 ] );
} );

test( 'only a secure address is a link, and a section with no line of its own is added after it', async () => {
	const rule = ( more ) => Object.assign( plain( A.pick.pins[ 0 ].rule ), more );
	const p = await found( { answers: { 'POST signs/pick': pick( { [ FIRST ]: { rule: rule( { url: 'javascript:alert(1)' } ), street_view: 'http://example.com' }, [ A.pick.pins[ 1 ].id ]: { rule: rule( { section: '', line: 'Fine' } ) } } ) } } );
	assert.deepEqual( [ p.card( FIRST ).querySelectorAll( 'a' ).length, p.card( A.pick.pins[ 1 ].id ).querySelector( '.zrp-rule' ).textContent ], [ 0, 'Fine Read it' ] );
} );

/* ── customers' homes ─────────────────────────────────────────────────────── */

test( 'a customer\'s home is its street and a way to its Project, whose id is only handed on', async () => {
	const p = await found(), h = p.card( 'h' + PROJECT );
	assert.equal( h.querySelector( 'h3' ).textContent, 'Near Sample Ave ' + A.pick.homes[ 0 ].near );
	assert.equal( h.querySelector( '.zrp-lead' ).textContent, 'Ask the homeowner first · finished in November' );
	assert.ok( h.textContent.includes( 'Stays 2 weeks (at a home)' ) );
	h.querySelector( '[data-proj]' ).click();
	assert.deepEqual( plain( p.opened ), [ { app: 'projects', options: { project_id: PROJECT } } ] );
	const alone = await found( { bridge: false } );
	assert.equal( alone.see( '[data-proj]' ), null );
	const odd = plain( A.pick );
	odd.homes = [ Object.assign( odd.homes[ 0 ], { project: 12 } ), Object.assign( odd.homes[ 1 ], { project: '"><b>' } ) ];
	assert.equal( ( await found( { answers: { 'POST signs/pick': odd } } ) ).see( '[data-proj]' ), null, 'nothing else is an id' );
} );

test( 'homes alone are still a drop to book', async () => {
	const p = await found( { answers: { 'POST signs/pick': pick( Object.fromEntries( ids( A.pick.pins ).map( ( id ) => [ id, { state: 'unclear' } ] ) ) ) } } );
	assert.deepEqual( [ p.doIt().textContent, p.doIt().disabled ], [ 'Do it · Tue, Jan 6, 9 am · 2 homes to ask', false ] );
} );

/* ── Do it ────────────────────────────────────────────────────────────────── */

test( 'one tap books what is ready; the cards show the booking, with Undo for ten seconds', async () => {
	const p = await found( { answers: { 'POST signs/pick': pick( { [ FIRST ]: { state: 'unclear' } }, { stock: { asked: 3, free: 4, owned: 12, out: 7, missing: 1, planned: 0 } } ) } } );
	assert.ok( p.words().includes( '4 of 12 free · 7 out · 1 missing' ) );
	p.doIt().click();
	p.doIt().click();
	assert.deepEqual( [ p.doIt().textContent, p.doIt().disabled ], [ 'Booking…', true ] );
	await settle();
	const [ , two, three ] = ids( A.pick.pins );
	assert.deepEqual( p.posted( 'signs/book' ), [ { ask: A.ask.ask, pins: [ two, three, ...ids( A.pick.homes ) ], client: KEY } ] );
	assert.equal( p.see( '.zrp-booked strong' ).textContent, A.book.line );
	assert.deepEqual( [ p.cards(), p.card( two ).querySelector( '.zrp-pin' ).textContent, p.see( '[data-not]' ), p.chips(), p.doIt(), p.logs ], [ [ two, three ], '1', null, [], null, [ 'read' ] ] );
	p.press( 'Undo' );
	await settle();
	assert.deepEqual( [ p.posted( 'mkt/' + A.book.item.id + '/undo' ), p.said, p.cards(), p.logs.length ], [ [ {} ], [ 'Undone: nothing is booked.' ], [ two, three, FIRST ], 2 ], 'chosen again as things are now' );
} );

test( 'Undo goes when its time is over, and the logs are one press away', async () => {
	const p = await found();
	p.doIt().click();
	await settle();
	p.S().undoUntil = Date.now() - 1;
	await p.timer( p.timers.filter( ( t ) => ! t.ran ).pop().ms );
	assert.equal( p.button( 'Undo' ), undefined );
	p.press( 'See it with your logs' );
	assert.deepEqual( [ p.front_said.pop(), p.S().booked ], [ 'back', null ] );
} );

test( 'a refusal is said and the next press is a new one; after a lost answer it is the same press', async () => {
	const answers = [ refusal( 'offline', { net: true } ), refusal( 'The corner at Example Rd is taken. Tap Not this one on it, then Do it.', { status: 409, code: 'covered' } ), A.book ];
	let n = 0;
	const p = await found( { answers: { 'POST signs/book': () => answers.shift() }, win: { crypto: { getRandomValues: ( b ) => b.fill( ++n ) } } } );
	p.doIt().click();
	await settle();
	assert.equal( p.alert(), 'offline' );
	p.doIt().click();
	await settle();
	assert.equal( p.alert(), 'The corner at Example Rd is taken. Tap Not this one on it, then Do it.' );
	p.doIt().click();
	await settle();
	assert.deepEqual( p.posted( 'signs/book' ).map( ( b ) => b.client ), [ '01'.repeat( 12 ), '01'.repeat( 12 ), '02'.repeat( 12 ) ] );
} );

test( 'Change: a day of the site\'s own, and someone else to place them', async () => {
	const p = await found();
	assert.ok( p.words().includes( 'You place them' ) );
	p.press( 'Change' );
	const days = p.see( '.zrp-book-change' ).querySelectorAll( '[data-day]' );
	assert.deepEqual( [ days.length, days[ 0 ].textContent, days[ 1 ].textContent, days[ 1 ].getAttribute( 'aria-pressed' ) ], [ 8, 'Today', 'Tomorrow', 'true' ] );
	days[ 0 ].click();
	assert.equal( p.doIt().textContent, 'Do it · today 5 pm · 3 signs + 2 homes to ask' );
	const who = p.see( '[data-for]' );
	assert.ok( who.querySelectorAll( 'option' ).map( ( o ) => o.textContent ).includes( 'Me (AE)' ) );
	who.value = '20';
	who.fire( 'change' );
	assert.ok( p.words().includes( 'Casey Office places them' ) );
	p.doIt().click();
	await settle();
	const b = p.posted( 'signs/book' )[ 0 ];
	assert.deepEqual( [ b.day, b.for ], [ '2026-01-05', 20 ] );
} );

test( 'someone who may not book reads the day, with no button', async () => {
	const p = await found( { answers: { 'POST signs/pick': pick( {}, { booking: false } ) } } );
	assert.deepEqual( [ p.doIt(), p.see( '.zrp-when' ).textContent ], [ null, 'Tue, Jan 6, 9 am' ] );
} );

test( 'a booking that lands after its search was given up is told, and the logs are read', async () => {
	let land;
	const p = await found( { answers: { 'POST signs/book': () => new Promise( ( go ) => { land = go; } ) } } );
	p.doIt().click();
	p.press( 'Start over' );
	land( plain( A.book ) );
	await settle();
	assert.deepEqual( [ p.said, p.logs, p.S().booked ], [ [ A.book.line ], [ 'read' ], null ] );
} );

/* ── drawing ──────────────────────────────────────────────────────────────── */

test( 'names are shown as people wrote them, and never as markup', async () => {
	const bad = '<img src=x onerror="a">', zone = { id: 1, name: bad, team: false };
	const p = await found( { answers: { 'POST signs/ask': only( A.ask, { designs: [ { key: 'a"b', name: bad, free: 1 }, A.ask.designs[ 1 ] ], zones: [ zone ], notes: [ bad ] } ), 'POST signs/pick': pick( { [ FIRST ]: { title: bad, side: bad, stay: bad, fits: bad, zone, reasons: [ { text: bad, src: bad }, { text: bad, src: bad } ], rule: { jur: 'EX', name: bad, line: bad, url: '', section: bad } } }, { people: [ { id: 20, who: bad, name: bad, me: false }, { id: 8, who: 'AE', name: 'Ann', me: true } ] } ) } } );
	p.press( 'Change' );
	p.see( '#zrp-sg-place' ).click();
	assert.equal( p.seeAll( 'img' ).length, 0 );
	assert.ok( p.card( FIRST ).textContent.includes( bad ) && p.see( '[data-design]' ).getAttribute( 'data-design' ) === 'a"b' );
} );

test( 'drawn again, what was pressed keeps the focus and what was opened stays open', async () => {
	const p = await found(), focused = [], was = p.El.prototype.focus;
	p.El.prototype.focus = function () { focused.push( this.id || this.getAttribute( 'data-day' ) ); };
	p.see( '[data-why]' ).open = true;
	p.document.activeElement = p.see( '#zrp-sg-change' );
	p.press( 'Change' );
	p.document.activeElement = p.see( '[data-day="2026-01-07"]' );
	p.document.activeElement.click();
	assert.deepEqual( [ focused, p.see( '[data-why]' ).open, p.maps.filter( ( m ) => ! m.gone ).length ], [ [ 'zrp-sg-change', '2026-01-07' ], true, 1 ] );
	p.El.prototype.focus = was;
	p.document.activeElement = p.body;
} );

test( 'nothing is drawn while another screen is shown, and what was found is there on the way back', async () => {
	const p = signs();
	p.F.draw( p.main );
	p.F.run( {} );
	p.front = false;
	p.main.innerHTML = '<p>another tab</p>';
	p.F.leave();
	await settle();
	assert.equal( p.words(), 'another tab' );
	p.front = true;
	p.F.draw( p.main );
	assert.equal( p.cards().length, 3 );
} );

test( 'a zone renamed since puts the front\'s button right', async () => {
	const p = await found();
	p.F.now( '3 signs · Mill Hill zone' );
	assert.deepEqual( [ p.F.says(), p.front_said.pop() ], [ '3 signs · Mill Hill zone', '3 signs · Mill Hill zone' ] );
} );

/* ── the answers played here ──────────────────────────────────────────────── */

const made = spawnSync( 'php', [ fileURLToPath( new URL( './support/route-planner-signs.php', import.meta.url ) ) ], { encoding: 'utf8' } );
const now = 0 === made.status ? JSON.parse( made.stdout ).signs : null;
test( 'the answers these tests play are shaped as the site\'s own', { skip: made.error && 'ENOENT' === made.error.code ? 'needs php on the path' : ( 0 === made.status && ! now ? 'needs the search for places' : false ) }, () => {
	assert.equal( made.status, 0, made.stderr );
	assert.deepEqual( shape( now ), shape( A ) );
} );
