/**
 * Route Planner's front and "Park the trailer": three spots on a map.
 *
 * What the page is answered here is what the app's own classes answer (support/route-planner-trailer.php), played back.
 * Run: node --test tests/js/route-planner-trailer.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { page, settle, start } from './support/route-planner-page.mjs';

/** What the server answers to these steps, by their tags. */
function server( steps ) {
	const r = spawnSync( 'php', [ fileURLToPath( new URL( './support/route-planner-trailer.php', import.meta.url ) ) ], { input: JSON.stringify( steps ), encoding: 'utf8' } );
	if ( r.error && 'ENOENT' === r.error.code ) { return null; }
	if ( r.error || r.status !== 0 ) { throw new Error( 'php: ' + ( r.stderr || r.stdout || r.error ) ); }
	return JSON.parse( r.stdout );
}
const areas = ( of ) => [ 'a0', 'a1', 'a2' ].map( ( key ) => ( { tag: of + key, call: 'area', body: { ask: '$ask', key } } ) );
const search = ( n, body ) => [ { tag: 'ask' + n, call: 'ask', body }, ...areas( n ), { tag: 'pick' + n, call: 'pick', body: { ask: '$ask' } } ];
const A = server( [ { tag: 'boot', call: 'boot' }, ...search( 1, {} ), { tag: 'wait', call: 'rules', body: { jur: 'NT' } }, { tag: 'read', call: 'read', body: { jur: 'NT' } }, { tag: 'done', call: 'rules', body: { jur: 'NT' } },
	{ tag: 'pick1b', call: 'pick', body: { ask: '$ask' } }, ...search( 2, { near: [ 'entrances' ] } ), { tag: 'plan', call: 'ask', body: { text: 'hang door hangers in Northtown' } }, { tag: 'hello', call: 'ask', body: { text: 'hello' } },
	{ tag: 'down', call: 'forecast', body: { down: true } }, ...search( 3, {} ), { tag: 'refused', call: 'ask', body: { where: '4100 Example Dr' } } ] );
const skip = A ? false : 'needs php on the path';
const plain = ( x ) => JSON.parse( JSON.stringify( x ) );
const refusal = ( message, more = {} ) => Object.assign( new Error( message ), more );

/** The front on a page of its own; more: cfg (over what the page starts with), answers, win, back: what app.js would be told. */
function front( { cfg = {}, answers = {}, win = {}, ...opts } = {} ) {
	const went = [], said = [], pins = [], maps = [];
	const L = {
		map: () => { const m = { gone: false, setView: ( at, z ) => { m.view = [ at, z ]; }, fitBounds: ( b ) => { m.bounds = b; }, remove() { m.gone = true; } }; maps.push( m ); return m; },
		tileLayer: ( url, o ) => ( { addTo: () => { said.tiles = [ url, o.attribution ]; } } ), divIcon: ( o ) => o,
		marker: ( at, o ) => { const p = { at, o, addTo: () => p, on: ( t, fn ) => { p.press = fn; return p; } }; pins.push( p ); return p; },
	};
	const all = Object.assign( { 'POST trailer/ask': () => A.ask1, 'POST trailer/area': ( b ) => A[ 1 + b.key ], 'POST trailer/pick': () => A.pick1, 'GET trailer/rules?jur=NT': () => A.wait }, answers );
	// Every answer is a new one, as it is from a server.
	const fresh = ( r ) => ( r instanceof Error || r instanceof Promise ? r : plain( r ) );
	for ( const k of Object.keys( all ) ) { const was = all[ k ]; all[ k ] = ( b ) => fresh( 'function' === typeof was ? was( b ) : was ); }
	const p = page( [ 'trailer.js' ], { answers: all, win: Object.assign( { L }, win ), ...opts } );
	const root = p.body.appendChild( new p.El( 'div' ) ), main = root.appendChild( new p.El( 'div' ) );
	main.id = 'zrp-main';
	const c = Object.assign( {}, A.boot, cfg );
	const x = { api: p.api, esc: ( s ) => String( null == s ? '' : s ).replace( /[&<>"']/g, ( ch ) => ( { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', '\'': '&#39;' }[ ch ] ) ), toast: ( m ) => said.push( m ), root, cfg: () => c, mk: () => null, hasPlan: () => true, isFront: () => p.front, go: ( tab, o ) => went.push( [ tab, o ] ) };
	p.front = true;
	const Z = p.window.ZRP_Trailer;
	Z.render( main, x );
	return Object.assign( p, {
		Z, T: Z._state(), main, x, c, went, said, pins, maps, L,
		see: ( s ) => main.querySelector( s ), seeAll: ( s ) => main.querySelectorAll( s ), words: () => main.textContent,
		posted: ( path ) => plain( p.asked.filter( ( a ) => a.path === 'POST ' + path ).map( ( a ) => a.body ) ),
		cards: () => main.querySelectorAll( '.zrp-spot' ),
		card: ( id ) => main.querySelector( '[data-spot="' + id + '"]' ),
		press( words ) { const b = main.querySelectorAll( 'button' ).find( ( e ) => e.textContent.trim() === words ); assert.ok( b, 'a button says "' + words + '" (there are: ' + main.querySelectorAll( 'button' ).map( ( e ) => e.textContent ).join( ' | ' ) + ')' ); b.click(); },
		chip: ( k ) => main.querySelector( '[data-chip="' + k + '"]' ),
		timer( ms ) { const at = p.timers.findIndex( ( t ) => t.ms === ms && ! t.ran ); assert.ok( at !== -1, 'something waits ' + ms + ' ms' ); p.timers[ at ].ran = true; p.timers[ at ].fn(); },
		waiting: ( ms ) => p.timers.filter( ( t ) => t.ms === ms && ! t.ran ).length,
		async say( text ) { const i = main.querySelector( '#zrp-say' ); i.value = text; i.fire( 'input' ); i.fire( 'keydown', { key: 'Enter' } ); await settle(); },
		async park() { main.querySelector( '#zrp-park' ).click(); await settle(); },
	} );
}

/* ── the front ────────────────────────────────────────────────────────────── */

test( 'the front: one line to say it in, and the big button says what it will do', { skip }, () => {
	const mounted = [], p = front( { win: { ZRP_Marketing: { mount: ( el ) => mounted.push( el.id ) } } } );
	assert.ok( p.words().startsWith( 'What are you planning?' ) );
	assert.equal( p.see( '#zrp-park' ).textContent, 'Park the trailer3 spots · schools + entrances · 2 days · Rug cleaning' );
	assert.deepEqual( mounted, [ 'zrp-mkt-slot' ], 'the logs stand above the planning' );
	assert.ok( ! p.seeAll( 'button' ).some( ( b ) => /find/i.test( b.textContent ) ), 'no Find button' );
	p.press( 'Plan door hangers' );
	p.press( 'Drive-by survey' );
	assert.deepEqual( plain( p.went ), [ [ 'plan', {} ], [ 'survey', null ] ] );
} );

test( 'what the site cannot do is not offered', { skip }, () => {
	const none = front( { cfg: { park: 0 } } );
	assert.equal( none.see( '#zrp-park' ), null, 'no trailer: no such button' );
	const later = front( { cfg: { ready: 0, zones: { on: 0, list: [] } } } );
	assert.ok( later.see( '#zrp-park' ).disabled );
	assert.ok( later.words().includes( 'Finding places needs Doorhangers, for the road map, and the Charts app with its hub connected.' ) );
	assert.ok( front( { cfg: { ready: 0, zones: { on: 1, list: [] } } } ).words().includes( 'with its hub connected, or a focus zone.' ) );
	assert.equal( front( { cfg: { zones: { on: 1, list: [] }, yard: { on: 1 } } } ).see( '#zrp-go-zones, #zrp-place' ), null, 'zones and yard signs draw only with their own scripts' );
} );

/* ── one tap ──────────────────────────────────────────────────────────────── */

test( 'one tap from the front to three cards and three numbered pins', { skip }, async () => {
	const p = front();
	await p.park();
	assert.deepEqual( p.order, [ 'POST trailer/ask', 'POST trailer/area', 'POST trailer/area', 'POST trailer/area', 'POST trailer/pick' ], 'the areas at once, then the choice' );
	assert.deepEqual( p.posted( 'trailer/area' ).map( ( b ) => [ b.ask, b.key ] ), [ 'a0', 'a1', 'a2' ].map( ( k ) => [ A.ask1.ask, k ] ) );
	assert.deepEqual( p.cards().map( ( c ) => c.querySelector( 'h3' ).textContent ), [ 'Sample Way', 'Example Pkwy', 'Test Ave' ].map( ( s, i ) => s + ' just inside the entrance from Model Rd · the ' + ( 2 === i ? 'east' : 'west' ) + ' side' ) );
	assert.deepEqual( plain( p.pins.map( ( m ) => [ m.at, m.o.icon.html, m.o.icon.className ] ) ), A.pick1.spots.map( ( s, i ) => [ [ s.lat, s.lng ], '<span class="zdz-pair">' + ( i + 1 ) + '</span>', 'zrp-tpin' + ( 2 === i ? ' is-grey' : '' ) ] ) );
	assert.ok( p.said.tiles[ 1 ].includes( 'OpenStreetMap' ) );
	assert.equal( p.maps[ p.maps.length - 1 ].bounds.length, 3 );
	p.pins[ p.pins.length - 1 ].press();
	assert.ok( p.card( 'a2-401' ).seen, 'a pin brings its card up' );
} );

test( 'a card: the reason first, the rule with its section as a link, and why', { skip }, async () => {
	const p = front();
	await p.park();
	const c = p.card( 'a1-301' );
	assert.equal( c.querySelector( '.zrp-lead' ).textContent, A.pick1.spots[ 0 ].reasons[ 0 ].text );
	const a = c.querySelector( '.zrp-rule a' );
	assert.deepEqual( [ a.textContent, a.getAttribute( 'href' ), a.getAttribute( 'rel' ) ], [ 'Section 45.21', 'https://www.exampleton.gov/code/title4.pdf', 'noopener noreferrer' ] );
	assert.equal( c.querySelector( '.zrp-rule' ).textContent, A.pick1.spots[ 0 ].rule.line );
	assert.deepEqual( [ c.querySelector( '.zrp-why' ).open, p.card( 'a0-101' ).querySelector( '.zrp-why' ).open ], [ true, false ], 'the first card says why at once' );
	assert.ok( c.querySelector( '.zrp-why' ).textContent.includes( 'Example Elementary is 200 ft from here' ) );
	const clear = ( card ) => card.querySelectorAll( '.zrp-why li' ).pop().textContent;
	assert.equal( clear( c ), 'About 60 ft clear of each cross street (its width is an estimate). Road map and home counts' );
	const only = front( { answers: { 'POST trailer/pick': () => Object.assign( {}, A.pick1, { spots: [ Object.assign( {}, A.pick1.spots[ 0 ], { reasons: A.pick1.spots[ 0 ].reasons.slice().sort( ( a ) => ( 'school' === a.k ? -1 : 1 ) ) } ) ] } ) } } );
	await only.park();
	assert.match( only.see( '.zrp-lead' ).textContent, /Elementary/, 'led by the school' );
	assert.match( clear( only.card( 'a1-301' ) ), / Road map and home counts$/, 'and still said by the road map, not the school map' );
	assert.ok( c.querySelector( 'footer a' ).getAttribute( 'href' ).startsWith( 'https://www.google.com/maps/@' ) );
} );

test( 'nothing says it is the law, and every place\'s rule says who read it and when', { skip }, async () => {
	const p = front();
	await p.park();
	const rules = p.see( '.zrp-rules' );
	const li = rules.querySelectorAll( 'li' ).map( ( x ) => x.textContent );
	assert.equal( li.length, 3 );
	assert.match( li[ 0 ], /^Exampleton · lets a trailer stand · Section 45\.21 · read by Ai, \w{3} \d+, \d{4}$/ );
	assert.equal( li[ 1 ], 'Northtown · being read…' );
	assert.match( li[ 2 ], /^Sampletown · no trailer on its streets · Section 10\.40 · read by Ai, / );
	assert.ok( rules.textContent.includes( 'This is not legal advice.' ) );
	assert.equal( ( p.words().replace( 'This is not legal advice.', '' ).match( /legal|lawful/gi ) || [] ).length, 0 );
	assert.doesNotMatch( p.words(), /[\u2013\u2014]/, 'no long dashes' );
} );

/* ── a place still being read ─────────────────────────────────────────────── */

test( 'a place being read waits and says so; the page asks again by itself and the card unlocks', { skip }, async () => {
	let reads = 0, picks = 0;
	const p = front( { answers: { 'GET trailer/rules?jur=NT': () => ( reads++ ? A.done : A.wait ), 'POST trailer/pick': () => ( picks++ ? A.pick1b : A.pick1 ) } } );
	await p.park();
	const c = p.card( 'a2-401' );
	assert.ok( c.classList.contains( 'is-grey' ) );
	assert.equal( c.querySelector( '.zrp-off' ).textContent, 'Waits until the rules of Northtown are read.' );
	assert.equal( p.waiting( 8000 ), 1, 'one question at a time' );
	p.timer( 8000 ); await settle();
	assert.deepEqual( [ picks, p.waiting( 8000 ) ], [ 1, 1 ], 'still being read: asked again later, nothing drawn' );
	p.timer( 8000 ); await settle();
	assert.deepEqual( [ picks, p.waiting( 8000 ) ], [ 2, 0 ] );
	assert.ok( ! p.card( 'a2-401' ).classList.contains( 'is-grey' ) );
	assert.ok( p.see( '.zrp-rules' ).textContent.includes( 'Northtown · lets a trailer stand' ) );
} );

test( 'what is known of the places shows while the road map is still being read', { skip }, async () => {
	const p = front( { answers: { 'POST trailer/area': () => new Promise( () => {} ) } } );
	await p.park();
	assert.ok( p.words().includes( 'Reading the road map… (0 of 3)' ) );
	assert.deepEqual( p.see( '.zrp-rules' ).querySelectorAll( 'li strong' ).map( ( x ) => x.textContent ), Object.values( A.ask1.rules ).map( ( r ) => r.name ).sort() );
	assert.equal( p.waiting( 8000 ), 1, 'a reading under way is asked about from the start' );
	p.timer( 8000 ); await settle();
	assert.equal( p.posted( 'trailer/pick' ).length, 0, 'and nothing is chosen before the map has answered' );
} );

test( 'the page stops asking after four minutes, on another tab, and goes on when it is back', { skip }, async () => {
	const p = front();
	await p.park();
	p.Z.leave();
	p.front = false;
	p.Z.render( p.main, p.x );
	assert.ok( p.T.poll !== null );
	p.timer( 8000 ); p.timer( 8000 ); await settle();
	assert.equal( p.asked.filter( ( a ) => a.path.startsWith( 'GET trailer/rules' ) ).length, 0, 'another tab is shown' );
	p.front = true;
	p.Z.render( p.main, p.x );
	p.T.pollUntil = Date.now() - 1;
	p.timer( 8000 ); await settle();
	assert.equal( p.asked.filter( ( a ) => a.path.startsWith( 'GET trailer/rules' ) ).length, 0, 'long enough' );
} );

test( 'a place that can be read again is, with one press; without a reader it is not offered', { skip }, async () => {
	const rule = Object.assign( {}, A.pick1.rules.NT, { status: 'failed', wait: false, line: 'Northtown: its rules could not be read.' } );
	const pick = Object.assign( {}, A.pick1, { rules: Object.assign( {}, A.pick1.rules, { NT: rule } ), waiting: {}, spots: [ Object.assign( {}, A.pick1.spots[ 2 ], { rule, state: 'unclear', off: 'Not offered.' } ) ] } );
	const ask = Object.assign( {}, A.ask1, { waiting: {}, rules: {} } ), area = () => Object.assign( {}, A[ '1a0' ], { waiting: {}, rules: {} } );
	const answers = { 'POST trailer/ask': ask, 'POST trailer/area': area, 'POST trailer/pick': () => pick, 'POST trailer/rules/read': { ok: true, status: 'queued', rule: Object.assign( {}, rule, { wait: true } ) } };
	const p = front( { answers } );
	await p.park();
	assert.ok( p.see( '.zrp-rules' ).textContent.includes( 'Northtown · could not be read' ) );
	p.press( 'Read its rules again' );
	await settle();
	assert.deepEqual( p.posted( 'trailer/rules/read' ), [ { jur: 'NT' } ] );
	assert.deepEqual( p.said.slice(), [ 'Reading the rules of Northtown again…' ] );
	const q = front( { cfg: { rules: 0 }, answers } );
	await q.park();
	assert.equal( q.see( '[data-reread]' ), null );
} );

/* ── changing the search ──────────────────────────────────────────────────── */

test( 'a chip sends only its own thing', { skip }, async () => {
	const p = front();
	await p.park();
	assert.deepEqual( [ p.chip( 'near-schools' ).getAttribute( 'aria-pressed' ), p.chip( 'stay' ).textContent, p.chip( 'where' ).textContent, p.chip( 'sign' ).textContent ], [ 'true', '2 days ▾', 'Best areas ▾', 'Rug cleaning' ] );
	for ( const [ k, body ] of [ [ 'near-schools', { near: [ 'entrances' ] } ], [ 'stay', { hours: 72, weekend: 0 } ], [ 'sign', { sign: 'Lamp repair' } ] ] ) {
		p.chip( k ).click();
		await settle();
		assert.deepEqual( p.posted( 'trailer/ask' ).pop(), body );
	}
	p.chip( 'where' ).click();
	p.see( '#zrp-where' ).value = 'Northtown';
	p.chip( 'where-go' ).click();
	await settle();
	assert.deepEqual( p.posted( 'trailer/ask' ).pop(), { where: 'Northtown' } );
	p.chip( 'where' ).click();
	p.see( '#zrp-where' ).value = '00001';
	p.see( '#zrp-where' ).fire( 'keydown', { key: 'Enter' } );
	await settle();
	assert.deepEqual( p.posted( 'trailer/ask' ).pop(), { where: '00001' } );
	assert.equal( p.see( '#zrp-where' ), null );
} );

test( 'schools off: no school is said on any card; no school map: no such chip', { skip }, async () => {
	const p = front( { answers: { 'POST trailer/ask': () => A.ask2, 'POST trailer/area': ( b ) => A[ 2 + b.key ], 'POST trailer/pick': () => A.pick2 } } );
	await p.park();
	assert.equal( p.chip( 'near-schools' ).getAttribute( 'aria-pressed' ), 'false' );
	assert.ok( ! p.cards().some( ( c ) => /school/i.test( c.textContent ) ) );
	const q = front( { cfg: { schools: 0 } } );
	await q.park();
	assert.equal( q.chip( 'near-schools' ), null );
} );

test( 'Not this one puts in the spare the site chose, and says when there is none left', { skip }, async () => {
	const p = front();
	await p.park();
	p.card( 'a1-301' ).querySelector( '[data-not]' ).click();
	assert.deepEqual( p.cards().map( ( c ) => c.getAttribute( 'data-spot' ) ), [ 'a2-451', 'a0-101', 'a2-401' ] );
	const asked = p.asked.length;
	p.card( 'a0-101' ).querySelector( '[data-not]' ).click();
	assert.deepEqual( [ p.cards().length, p.asked.length, p.said[ 0 ] ], [ 3, asked, 'No more spots here that keep apart from the others.' ] );
} );

test( 'what was opened stays open, and the finger stays where it was, when the page draws again', { skip }, async () => {
	const p = front();
	await p.park();
	p.card( 'a0-101' ).querySelector( '.zrp-why' ).open = true;
	p.card( 'a1-301' ).querySelector( '.zrp-why' ).open = false;
	const focused = [], focus = p.El.prototype.focus;
	p.document.activeElement = p.card( 'a0-101' ).querySelector( '[data-not]' );
	p.El.prototype.focus = function () { focused.push( this.attrs[ 'data-not' ] ); };
	p.Z.render( p.main, p.x );
	p.El.prototype.focus = focus;
	assert.deepEqual( [ p.card( 'a0-101' ).querySelector( '.zrp-why' ).open, p.card( 'a1-301' ).querySelector( '.zrp-why' ).open, focused ], [ true, false, [ 'a0-101' ] ] );
} );

/* ── a sentence ───────────────────────────────────────────────────────────── */

test( 'a sentence is sent as it was typed; one about another job opens the screen that does it and leaves the box', { skip }, async () => {
	const p = front( { answers: { 'POST trailer/ask': ( b ) => ( /hangers/.test( b.text ) ? A.plan : ( /hello/.test( b.text ) ? A.hello : ( /plan it/.test( b.text ) ? { ok: true, route: 'plan', plan: { area: '00001' } } : A.ask1 ) ) ) } } );
	await p.say( 'park the trailer near schools' );
	assert.deepEqual( p.posted( 'trailer/ask' )[ 0 ], { text: 'park the trailer near schools' } );
	assert.equal( p.cards().length, 3 );
	p.press( 'Start over' );
	assert.equal( p.see( '#zrp-say' ).value, 'park the trailer near schools', 'a trailer search keeps its sentence' );
	await p.say( 'hang door hangers in Northtown' );
	// the place, or the whole plan where a part of the app reads one from the sentence
	assert.deepEqual( plain( p.went.pop() ), [ 'plan', A.plan.plan ? { hang: A.plan.plan, said: 'hang door hangers in Northtown' } : { area: 'Northtown' } ] );
	assert.equal( p.see( '#zrp-say' ).value, '' );
	await p.say( 'plan it' );
	assert.deepEqual( plain( p.went.pop() ), [ 'plan', { hang: { area: '00001' }, said: 'plan it' } ] );
	await p.say( 'hello' );
	assert.ok( p.words().includes( 'What should I plan? Tap one.' ) );
	assert.equal( p.see( '#zrp-say' ).value, 'hello' );
	await p.say( '   ' );
	assert.equal( p.posted( 'trailer/ask' ).length, 4, 'nothing said, nothing sent' );
} );

test( 'a sentence said aloud goes when the speaking stops, in the business\'s own language', { skip }, async () => {
	const mics = [];
	class Mic { constructor() { mics.push( this ); } start() { this.on = true; } }
	const p = front( { win: { SpeechRecognition: Mic, ZDZ: { ui: { locale: () => 'en-GB' } } } } );
	p.see( '#zrp-mic' ).click();
	assert.deepEqual( [ mics[ 0 ].lang, mics[ 0 ].on, p.see( '#zrp-mic' ).textContent ], [ 'en-GB', true, 'Listening…' ] );
	p.see( '#zrp-mic' ).click();
	assert.equal( mics.length, 1 );
	mics[ 0 ].onresult( { results: [ [ { transcript: 'park the trailer ' } ], [ { transcript: 'tomorrow' } ] ] } );
	assert.equal( p.see( '#zrp-say' ).value, 'park the trailer tomorrow' );
	assert.equal( p.asked.length, 0 );
	mics[ 0 ].onend();
	await settle();
	assert.deepEqual( p.posted( 'trailer/ask' ), [ { text: 'park the trailer tomorrow' } ] );
	const q = front();
	q.see( '#zrp-mic' ).click();
	assert.deepEqual( q.said.slice(), [ 'This browser cannot listen. Type it instead.' ] );
} );

/* ── when something does not answer ───────────────────────────────────────── */

test( 'the weather service down: said, and asked again once by itself', { skip }, async () => {
	let picks = 0;
	const p = front( { answers: { 'POST trailer/ask': () => A.ask3, 'POST trailer/area': ( b ) => A[ 3 + b.key ], 'POST trailer/pick': () => { picks++; return A.pick3; } } } );
	await p.park();
	assert.ok( p.words().includes( 'The weather service did not answer. Asking again in a minute…' ) );
	assert.equal( p.cards()[ 0 ].querySelector( '.zrp-when' ).textContent, 'The forecast could not be read' );
	p.timer( 50000 ); await settle();
	assert.deepEqual( [ picks, p.waiting( 50000 ), p.words().includes( 'Asking again' ) ], [ 2, 0, false ], 'once, not for ever' );
} );

test( 'one area that fails is said and the others go on; a refusal is said as it came', { skip }, async () => {
	const p = front( { answers: { 'POST trailer/area': ( b ) => ( 'a1' === b.key ? refusal( 'The road map did not answer. Try again in a minute.' ) : A[ 1 + b.key ] ) } } );
	await p.park();
	assert.ok( p.see( '.zrp-tr-notes' ).textContent.includes( 'Sample Park: The road map did not answer. Try again in a minute.' ) );
	assert.equal( p.posted( 'trailer/pick' ).length, 1 );
	const q = front( { answers: { 'POST trailer/ask': refusal( A.refused.message ) } } );
	await q.park();
	assert.equal( q.see( '.zrp-err' ).textContent, 'Give a ZIP, or a neighborhood or town, here: an address is not kept.' );
	q.press( 'Start over' );
	assert.equal( q.see( '.zrp-err' ), null );
	const none = front( { answers: { 'POST trailer/pick': { ok: true, spots: [], spares: [], notes: [ 'No spot here has 40 or more homes passing.' ], rules: {}, waiting: {} } } } );
	await none.park();
	assert.ok( none.words().includes( 'No spots found.' ) && none.words().includes( '40 or more homes' ) );
	assert.equal( none.see( '#zrp-tmap' ).style.display, 'none' );
} );

test( 'a search given up changes nothing when its answers come, and another starts at once', { skip }, async () => {
	const late = [];
	const p = front( { answers: { 'POST trailer/ask': ( b ) => ( b.near ? A.ask1 : new Promise( ( go ) => late.push( go ) ) ) } } );
	p.see( '#zrp-park' ).click();
	assert.ok( p.words().includes( 'Reading what you asked…' ) );
	p.press( 'Start over' );
	p.Z.park( { near: [] } );
	await settle();
	assert.equal( p.cards().length, 3 );
	const asked = p.asked.length;
	late[ 0 ]( A.plan );
	await settle();
	assert.deepEqual( [ p.asked.length, p.went.length, p.cards().length ], [ asked, 0, 3 ] );
} );

/* ── words from the site are words ────────────────────────────────────────── */

test( 'names are never markup, and only an https page is a link', { skip }, async () => {
	const bad = '<img src=x onerror=alert(1)>', s = A.pick1.spots[ 0 ];
	const rule = Object.assign( {}, s.rule, { name: bad, line: bad + ' · Section 1', section: 'Section 1', url: 'javascript:alert(1)' } );
	const pick = Object.assign( {}, A.pick1, { notes: [ bad ], rules: { EX: rule }, waiting: {}, spots: [ Object.assign( {}, s, { id: '"><b>', street: bad, at: bad, side: bad, off: bad, under: bad, when: bad, clear: bad, street_view: 'javascript:alert(2)', rule, reasons: [ { k: 'x', text: bad, src: bad }, { k: 'y', text: bad, src: bad } ], zone: { name: bad, promote: bad } } ) ] } );
	const p = front( { cfg: { says: bad }, answers: { 'POST trailer/pick': pick, 'POST trailer/ask': Object.assign( {}, A.ask1, { waiting: {}, rules: {} } ), 'POST trailer/area': { ok: true, rules: {}, waiting: {} } } } );
	assert.equal( p.see( '#zrp-park span' ).textContent, bad );
	await p.park();
	assert.deepEqual( [ p.seeAll( 'img' ).length, p.seeAll( 'b' ).length ], [ 0, 0 ] );
	assert.ok( p.words().split( bad ).length > 12, 'each stands there as it was written' );
	assert.deepEqual( p.seeAll( 'a' ).map( ( a ) => a.getAttribute( 'href' ) ), [ '' ], 'the look at the street, with nowhere to go, and no page for the rule' );
	assert.equal( p.cards()[ 0 ].getAttribute( 'data-spot' ), '"><b>' );
} );

/* ── booking ──────────────────────────────────────────────────────────────── */

const BOOK = { on: 1, trailers: [ { key: 'big', name: 'Big trailer' }, { key: 'demo', name: 'Demo trailer' } ], people: [ { id: 8, name: 'Ann Example', who: 'AE', me: true }, { id: 9, name: 'Bo Sample', who: 'BS', me: false } ] };
const bookable = ( answers ) => front( { win: { ZRP_Marketing: { mount() {}, refresh() { this.again = ( this.again || 0 ) + 1; } } }, answers: Object.assign( { 'POST trailer/pick': () => Object.assign( {}, A.pick1, { booking: true, book: BOOK } ) }, answers ) } );
const booking = { item: { id: 31, title: 'Big trailer', placed: 'Mon, Jan 5, 7 am', due: 'Mon, Jan 5, 8 pm', can: { undo: true }, booked: { for: 'AE', by: 'AE' } }, line: 'Booked.' };

test( 'without booking on the site the day is said and no button pretends', { skip }, async () => {
	const p = front( { answers: { 'POST trailer/pick': () => Object.assign( {}, A.pick1, { booking: false, book: { on: 0 } } ) } } );
	await p.park();
	assert.equal( p.see( '.zrp-doit' ), null );
	const c = p.card( 'a1-301' );
	assert.equal( c.querySelector( '.zrp-when' ).textContent, A.pick1.spots[ 0 ].when );
	assert.ok( c.textContent.includes( 'back by 8 pm' ) && ! c.textContent.includes( 'You tow' ) );
} );

test( 'one tap books the spot: the page sends the card\'s id and a key, nothing else', { skip }, async () => {
	const p = bookable( { 'POST trailer/book': booking, 'POST mkt/31/undo': {} } );
	await p.park();
	assert.deepEqual( p.seeAll( '[data-doit]' ).map( ( b ) => b.getAttribute( 'data-doit' ) ), [ 'a1-301', 'a0-101' ], 'the one still being read cannot be' );
	assert.equal( p.card( 'a1-301' ).querySelector( '.zrp-under' ).textContent.startsWith( 'You tow · back by 8 pm' ), true );
	p.card( 'a1-301' ).querySelector( '[data-doit]' ).click();
	assert.equal( p.card( 'a1-301' ).querySelector( '[data-doit]' ).textContent, 'Booking…' );
	p.card( 'a0-101' ).querySelector( '[data-doit]' ).click();
	await settle();
	assert.deepEqual( p.posted( 'trailer/book' ), [ { ask: A.ask1.ask, card: 'a1-301', client: '07'.repeat( 12 ) } ], 'one at a time' );
	assert.equal( p.card( 'a1-301' ).querySelector( '.zrp-booked' ).textContent, 'Booked · Big trailer · Mon, Jan 5, 7 am · back Mon, Jan 5, 8 pmUndoSee it with your bookings' );
	assert.equal( p.window.ZRP_Marketing.again, 1 );
	p.press( 'Undo' );
	await settle();
	assert.deepEqual( [ p.see( '.zrp-booked' ), p.posted( 'mkt/31/undo' ).length ], [ null, 1 ] );
	p.card( 'a1-301' ).querySelector( '[data-doit]' ).click();
	await settle();
	p.T.bk.done[ 'a1-301' ].undo_until = Date.now() - 1;
	p.timer( 10100 );
	assert.equal( p.see( '[data-undo]' ), null, 'after ten seconds it is undone where the logs are' );
} );

test( 'a lost answer is asked for with the same key; a clear refusal ends it, and the free trailer is one tap away', { skip }, async () => {
	let n = 0, last = 0;
	const said = [ refusal( 'No answer.', { status: 502 } ), refusal( 'Big trailer is booked then.', { status: 409, data: { alt: { key: 'demo', name: 'Demo trailer' } } } ), booking ];
	const p = bookable( { 'POST trailer/book': () => said[ n++ ] } );
	p.window.crypto.getRandomValues = ( b ) => b.fill( ++last );
	await p.park();
	const press = async () => { p.card( 'a1-301' ).querySelector( '[data-doit]' ).click(); await settle(); };
	await press();
	assert.ok( p.see( '.zrp-book-err' ).textContent.includes( 'No answer.' ) );
	await press();
	p.press( 'Do it with Demo trailer' );
	await settle();
	const [ a, b, c ] = p.posted( 'trailer/book' );
	assert.equal( a.client, b.client );
	assert.notEqual( b.client, c.client );
	assert.deepEqual( [ a.trailer, c.trailer ], [ undefined, 'demo' ] );
	assert.ok( p.see( '.zrp-booked' ) );
} );

test( 'while one spot is being booked no other press books a second', { skip }, async () => {
	const alt = refusal( 'Big trailer is booked then.', { status: 409, data: { alt: { key: 'demo', name: 'Demo trailer' } } } );
	const p = bookable( { 'POST trailer/book': ( b ) => ( 'a1-301' === b.card ? alt : new Promise( () => {} ) ) } );
	await p.park();
	p.card( 'a1-301' ).querySelector( '[data-doit]' ).click();
	await settle();
	p.card( 'a0-101' ).querySelector( '[data-doit]' ).click();
	p.press( 'Do it with Demo trailer' );
	await settle();
	assert.deepEqual( p.posted( 'trailer/book' ).map( ( b ) => b.card ), [ 'a1-301', 'a0-101' ] );
} );

test( 'Change picks the trailer and who tows it', { skip }, async () => {
	const p = bookable( { 'POST trailer/book': booking } );
	await p.park();
	p.card( 'a1-301' ).querySelector( '[data-change]' ).click();
	p.press( 'Demo trailer' );
	const who = p.see( '[data-who]' );
	who.value = '9';
	who.fire( 'change' );
	assert.ok( p.card( 'a1-301' ).querySelector( '.zrp-under' ).textContent.startsWith( 'BS tows · back by 8 pm' ) );
	p.card( 'a1-301' ).querySelector( '[data-doit]' ).click();
	await settle();
	assert.deepEqual( [ p.posted( 'trailer/book' )[ 0 ].trailer, p.posted( 'trailer/book' )[ 0 ].for ], [ 'demo', 9 ] );
	const q = bookable();
	await q.park();
	q.card( 'a1-301' ).querySelector( '[data-change]' ).click();
	q.see( '[data-who]' ).value = '8';
	q.see( '[data-who]' ).fire( 'change' );
	assert.equal( q.T.bk.who, 0, 'oneself is nobody else' );
} );

/* ── zones and yard signs, where the site has them ────────────────────────── */

test( 'zones: their line on the front, their chips, and Park the trailer in one', { skip }, async () => {
	const drew = [], zones = { on: 1, team: 1, list: [ { id: 12, name: 'Old Town', kind: 'focus', team: true }, { id: 13, name: 'Mill Hill area', kind: 'keepout', team: false } ] };
	const Zones = { render: ( m, x, o ) => { drew.push( o ); m.innerHTML = '<p>the map</p>'; }, leave() {}, paint: ( map, list ) => drew.push( list ) };
	const p = front( { cfg: { zones }, win: { ZRP_Zones: Zones }, answers: { 'POST trailer/ask': ( b ) => Object.assign( {}, A.ask1, { zones: [ zones.list[ 0 ] ], set: Object.assign( {}, A.ask1.set, b.where ? { where: { kind: 'zone', text: 'Old Town', zone: 12 } } : {} ) } ), 'POST trailer/pick': () => Object.assign( {}, A.pick1, { set: undefined, zones: [ { id: 12 } ] } ) } } );
	assert.equal( p.see( '#zrp-go-zones' ).textContent, 'ZonesOld Town · Mill Hill area (keep out)Map ›' );
	p.see( '#zrp-say' ).value = 'half a sent';
	zones.list.push( { id: 14, name: 'New', kind: 'focus' } );
	p.see( '#zrp-go-zones' ).click();
	drew[ 0 ].changed();
	drew[ 0 ].back();
	assert.ok( p.see( '#zrp-go-zones' ).textContent.includes( 'New' ) );
	drew[ 0 ].park( 'zone:12' );
	await settle();
	assert.deepEqual( p.posted( 'trailer/ask' ), [ { where: 'zone:12' } ] );
	assert.equal( p.chip( 'where' ).textContent, 'Old Town zone ▾' );
	assert.deepEqual( plain( drew[ drew.length - 1 ] ), [ { id: 12 } ], 'drawn on the spots\' map' );
	p.chip( 'where' ).click();
	assert.deepEqual( p.seeAll( '[data-zone]' ).map( ( b ) => [ b.textContent, b.getAttribute( 'aria-pressed' ) ] ), [ [ 'Old Town', 'true' ], [ 'All focus zones', 'false' ] ] );
	p.see( '[data-zone="0"]' ).click();
	await settle();
	assert.deepEqual( p.posted( 'trailer/ask' ).pop(), { where: '' } );
	assert.equal( p.chip( 'where' ).textContent, 'Focus zones ▾' );
	p.Z.zone( '12' );
	assert.equal( drew.filter( ( d ) => d.back ).pop().focus, 12 );
} );

test( 'zones read again while the front is shown leave what is being typed', { skip }, () => {
	const zones = { on: 1, list: [ { id: 1, name: 'Old Town', kind: 'focus' } ] };
	let told;
	const p = front( { cfg: { zones }, win: { ZRP_Zones: { render: ( m, x, o ) => { told = o; }, leave() {} } } } );
	p.see( '#zrp-go-zones' ).click();
	told.back();
	const box = p.see( '#zrp-say' );
	box.value = 'half a sent';
	zones.list[ 0 ].name = 'Mill Hill';
	told.says( '3 spots · Mill Hill zone' );
	told.changed();
	assert.ok( p.see( '#zrp-say' ) === box && 'half a sent' === box.value, 'the same box' );
	assert.deepEqual( [ p.see( '#zrp-go-zones' ).textContent, p.see( '#zrp-park span' ).textContent ], [ 'ZonesMill HillMap ›', '3 spots · Mill Hill zone' ] );
	p.see( '#zrp-go-zones' ).click();
	assert.equal( p.T.view, 'zones', 'the new line still opens the map' );
} );

test( 'yard signs draw in the same tab and are handed a yard-sign sentence', { skip }, async () => {
	const did = [];
	const SignFind = { bind: ( x, h ) => { SignFind.h = h; }, draw: ( m ) => { did.push( 'draw' ); m.innerHTML = '<p>signs</p>'; }, run: ( e ) => did.push( e ), took: ( r ) => did.push( r.route ), says: () => '6 signs', leave: () => did.push( 'left' ) };
	const p = front( { cfg: { park: 0, yard: { on: 1 } }, win: { ZRP_SignFind: SignFind }, answers: { 'POST trailer/ask': { ok: true, route: 'signs' } } } );
	assert.equal( p.see( '#zrp-place' ).textContent, 'Place yard signs6 signs' );
	p.see( '#zrp-place' ).click();
	assert.deepEqual( plain( did ), [ 'draw', {} ] );
	assert.equal( SignFind.h.showing(), true );
	SignFind.h.back();
	await p.say( 'six yard signs in Northtown' );
	assert.deepEqual( plain( did.slice( 2 ) ), [ 'draw', 'signs' ] );
	p.Z.signs( { zone: 12 } );
	assert.deepEqual( plain( did.pop() ), { zone: 12 } );
	p.Z.toFront();
	assert.deepEqual( [ did.pop(), p.T.view ], [ 'left', 'front' ] );
} );

/* ── in the app ───────────────────────────────────────────────────────────── */

test( 'the app opens on Start, drawn by this script, and leaves it whole', { skip }, async () => {
	const p = page( [], { answers: { 'GET audio': { audio: [] }, 'GET boot': { vocab: [], pending: [], drives: [], audio: [], plan: { today: '2026-01-05', negative: [], send: 0 }, marketing: start(), trailer: A.boot }, 'POST trailer/ask': A.plan } } );
	const root = p.body.appendChild( new p.El( 'div' ) );
	root.id = 'zrp-app';
	[ 'plan.js', 'marketing.js', 'trailer.js', 'app.js' ].forEach( p.run );
	await settle();
	const tab = () => root.querySelector( '.zrp-tab[aria-selected="true"]' ).textContent;
	assert.equal( tab(), 'Start' );
	assert.equal( root.querySelector( '.zrp-sub' ).textContent, 'Park the trailer, plan routes, survey a street.' );
	assert.ok( root.querySelector( '#zrp-mkt-slot #zrp-mkt-trailer' ) && root.querySelector( '#zrp-park' ), 'the logs and the planning on one tab' );
	const say = root.querySelector( '#zrp-say' );
	say.value = 'hang door hangers in Northtown';
	say.fire( 'input' );
	say.fire( 'keydown', { key: 'Enter' } );
	await settle();
	assert.equal( tab(), 'Plan', 'a door-hanger sentence opens the Plan tab' );
	assert.equal( root.querySelector( '#zrp-p-area' ).value, 'Northtown' );
} );

test( 'in the app a refused booking offers the trailer that is free', { skip }, async () => {
	const refused = { http: 409, json: { code: 'taken', message: 'Big trailer is booked then.', data: { status: 409, alt: { key: 'demo', name: 'Demo trailer' } } } };
	const answers = { 'GET audio': { audio: [] }, 'GET boot': { vocab: [], pending: [], drives: [], audio: [], plan: { today: '2026-01-05', negative: [], send: 0 }, marketing: start(), trailer: A.boot },
		'POST trailer/ask': A.ask1, 'POST trailer/area': ( b ) => A[ 1 + b.key ], 'POST trailer/pick': Object.assign( {}, A.pick1, { booking: true, book: BOOK, waiting: {} } ), 'POST trailer/book': ( b ) => ( b.trailer ? booking : refused ) };
	const p = page( [], { answers } );
	const root = p.body.appendChild( new p.El( 'div' ) );
	root.id = 'zrp-app';
	[ 'plan.js', 'marketing.js', 'trailer.js', 'app.js' ].forEach( p.run );
	await settle();
	root.querySelector( '#zrp-park' ).click();
	await settle();
	root.querySelector( '[data-doit="a1-301"]' ).click();
	await settle();
	assert.equal( root.querySelector( '.zrp-book-err' ).textContent, 'Big trailer is booked then.Do it with Demo trailer' );
	root.querySelector( '[data-doalt]' ).click();
	await settle();
	assert.ok( root.querySelector( '.zrp-booked' ) );
} );
