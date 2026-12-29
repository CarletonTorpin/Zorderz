/**
 * Route Planner: how a door-hanger route is cut, drawn, timed and scored (assets/plan.js on Doorhangers' own walks.js).
 *
 * Run: node --test tests/js/route-planner-routes.test.mjs
 *
 * A made-up town.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { planner, hood, pockets, row } from './support/route-planner-town.mjs';

const { P, W } = planner();
const plain = ( v ) => JSON.parse( JSON.stringify( v ) );
const THU = '2027-03-11', SAT = '2027-03-13', SUN = '2027-03-14';
const ALL = [ 'example ln', 'quiet way', 'alder ct', 'model rd' ];
const every = ( v ) => Object.fromEntries( ALL.map( ( k ) => [ k, v ] ) );
const build = ( areas, more = {} ) => P.buildRoutes( areas, { count: 2, minutes: 120, perHour: 40, maxStreets: 12, when: { date: THU, start: 10, hours: 2 }, ...more } );
/* ── along the streets ────────────────────────────────────────────────────────── */

test( 'a route is walked along the streets, from a corner and back to the car', () => {
	const r = build( [ hood( 0 ) ] ).routes[ 0 ];
	assert.equal( r.nloops, 1 );
	assert.equal( r.parks.length, 1 );
	const first = r.path[ 0 ], last = r.path[ r.path.length - 1 ], far = ( a, b ) => Math.hypot( ( a[ 0 ] - b[ 0 ] ) * 110540, ( a[ 1 ] - b[ 1 ] ) * 85000 );
	assert.ok( far( first, r.parks[ 0 ] ) < 40 && far( last, r.parks[ 0 ] ) < 40, 'it starts and ends where the car is' );
	assert.ok( r.pieces.some( ( p ) => 'work' === p.kind ) && r.pieces.some( ( p ) => 'between' === p.kind ), 'the houses, and the walking between' );
	assert.ok( r.length_m > 1500 && r.est_min > r.houses / 40 * 60, 'its time is the doors and the walking' );
} );

test( 'no two routes share a house, and none is on more streets than Doorhangers takes', () => {
	const out = build( [ hood( 0 ), hood( 1 ) ], { count: 5 } );
	const keys = out.routes.flatMap( ( r ) => [ ...r.keys ] );
	assert.equal( new Set( keys ).size, keys.length );
	assert.ok( out.routes.length >= 3 );
	assert.ok( build( [ hood( 0 ) ], { maxStreets: 2 } ).routes.every( ( r ) => r.streets.length <= 2 ) );
} );

test( 'what was hung lately and a No-Solicit house are left out', () => {
	const a = hood( 0, { hung: [ { key: 'quiet way', street: 'Quiet Way', date: '2027-02-01', status: 'done', low: null, high: null } ] } );
	a.houses.find( ( h ) => 'example ln' === h.street_key ).no_solicit = 1;
	const keys = build( [ a ], { count: 5 } ).routes.flatMap( ( r ) => [ ...r.keys ] );
	assert.ok( ! keys.some( ( k ) => k.includes( 'quiet way' ) ) );
	assert.ok( ! keys.includes( a.houses.find( ( h ) => h.no_solicit ).k ) );
} );

/* ── two loops and a drive ────────────────────────────────────────────────────── */

test( 'two pockets, each well short of the time, are one route of two loops and a drive', () => {
	const out = build( [ pockets() ], { count: 5 } ), two = out.routes.filter( ( x ) => 2 === x.nloops ), r = two[ 0 ];
	assert.deepEqual( [ two.length, r.houses, r.parks.length ], [ 1, 78, 2 ] );
	assert.ok( ! out.routes.some( ( x ) => x !== r && [ ...x.keys ].some( ( k ) => / (cir|pl):/.test( k ) ) ), 'neither pocket on its own beside it' );
	assert.ok( r.drive_m > 400 && r.drive_m < 700, 'from one parking corner to the other, by road' );
	assert.equal( r.pieces.filter( ( p ) => 'drive' === p.kind ).length, 1 );
	assert.equal( r.est_min, Math.round( r.loops[ 0 ].walk.est_min + r.loops[ 1 ].walk.est_min + P.driveMin( r.drive_m ) ), 'the drive counts' );
	const body = plain( P.sendBody( r, { area: 'Northtown', date: THU, start: 10, hours: 2 } ) );
	assert.equal( body.walks.length, 2, 'Doorhangers gets two walks' );
	assert.deepEqual( body.walk_meta.map( ( m ) => Object.keys( m ).sort() ), [ [ 'len_m', 'park', 'private' ], [ 'len_m', 'park', 'private' ] ] );
	assert.ok( body.walk_segs.length >= 6 && body.walk_segs.every( ( id ) => Number.isInteger( id ) ) );
	assert.ok( build( [ pockets( 3500 ) ], { count: 3 } ).routes.every( ( x ) => 1 === x.nloops ), 'too far apart to drive between' );
	assert.ok( build( [ pockets() ], { count: 3, minutes: 240 } ).routes.every( ( x ) => 1 === x.nloops ), 'the two together still well short' );
} );

test( 'a walk that fills the time is never made to drive to a second one', () => {
	assert.ok( build( [ hood( 0 ), hood( 1 ) ], { count: 5 } ).routes.every( ( r ) => 1 === r.nloops ) );
} );

test( 'a block taken off one loop leaves the other as it was', () => {
	const areas = [ pockets() ], r = build( areas, { count: 5 } ).routes.find( ( x ) => 2 === x.nloops );
	const second = [ ...r.loops[ 1 ].keys ], seg = areas[ 0 ].houses.find( ( h ) => h.k === r.loops[ 0 ].keys[ 0 ] ).seg, before = r.houses;
	P.toggleBlock( r, areas, seg, { perHour: 40 }, {} );
	assert.equal( r.nloops, 2 );
	assert.ok( r.houses < before );
	assert.deepEqual( [ ...r.loops[ 1 ].keys ], second );
	assert.equal( r.kind, 'edited' );
} );

/* ── a school, a place of worship ─────────────────────────────────────────────── */

test( 'a route by a school at its bell is left for another hour while others fit', () => {
	const areas = () => [ hood( 0, { wf: every( { schools: [ [ 'E', 90 ] ] } ) } ), hood( 1 ) ];
	const bell = build( areas(), { when: { date: THU, start: 8, hours: 2 } } );
	assert.deepEqual( plain( bell.routes.map( ( r ) => r.area ) ), [ 1, 1 ] );
	assert.ok( bell.moved >= 1, 'and the page is told how many' );
	const later = build( areas(), { when: { date: THU, start: 10, hours: 2 } } );
	assert.deepEqual( [ later.moved, later.routes.some( ( r ) => 0 === r.area ), later.routes[ 0 ].timing ], [ 0, true, null ] );
	assert.equal( build( areas(), { when: { date: SAT, start: 8, hours: 2 } } ).moved, 0, 'no school on a Saturday' );
} );

test( 'with nothing else to offer it is offered, and says when to come', () => {
	const r = build( [ hood( 0, { wf: every( { schools: [ [ 'E', 90 ] ] } ) } ) ], { count: 1, when: { date: THU, start: 8, hours: 2 } } ).routes[ 0 ];
	assert.match( r.timing.line, /^An elementary school is 90 m away: drop-off 7:30\sAM to 9:00\sAM\. Better at another hour\.$/ );
	assert.ok( [ ...r.why ].some( ( w ) => /^school drop-off/.test( w ) ) );
} );

test( 'a school a little further, and a place of worship, cost a share of the score', () => {
	const score = ( wf, when ) => build( [ hood( 0, { wf } ) ], { count: 1, when } ).routes[ 0 ];
	const plainThu = score( {}, { date: THU, start: 8, hours: 2 } ).score;
	const near = score( every( { schools: [ [ 'H', 300 ] ] } ), { date: THU, start: 8, hours: 2 } );
	assert.equal( near.score, Math.round( plainThu * 0.9 ) );
	assert.match( near.timing.line, /^A high school is nearby: drop-off/ );
	const sunday = score( every( { church: 40 } ), { date: SUN, start: 9, hours: 2 } );
	assert.equal( sunday.score, Math.round( score( {}, { date: SUN, start: 9, hours: 2 } ).score * 0.85 ) );
	assert.match( sunday.timing.line, /^A place of worship nearby is busy 8:00\sAM to 1:00\sPM\.$/ );
	assert.equal( score( every( { church: 40 } ), { date: THU, start: 9, hours: 2 } ).timing, null, 'not on a Thursday' );
} );

test( 'the hours are the business\'s own', () => {
	const own = planner( { ZDH_WALK_RULES: { weekdays: [ 1, 2, 3, 4, 5 ], closed: [ { from: THU, to: THU } ], hours: { E: [ [ 600, 660 ] ] }, worship: [ { weekday: 4, from: 600, to: 720 } ] } } );
	const R = own.W.rules();
	assert.deepEqual( plain( R.worship ), [ { weekday: 4, from: 600, to: 720 } ] );
	const at = ( date, wf ) => own.P.buildRoutes( [ hood( 0, { wf } ) ], { count: 1, minutes: 120, perHour: 40, maxStreets: 12, when: { date, start: 10, hours: 2 } } ).routes[ 0 ].timing;
	assert.equal( at( THU, every( { schools: [ [ 'E', 90 ] ] } ) ), null, 'a day the schools are closed' );
	assert.equal( at( THU, every( { church: 40 } ) ).church, true );
} );

test( 'without a day, an hour or a map that knows of schools, nothing is said', () => {
	assert.equal( P.when( { date: '2027-3-1', start: 9, hours: 2 } ), null );
	assert.deepEqual( plain( P.when( { date: THU, start: 9, hours: 1.5 } ) ), { date: THU, from: 540, to: 630 } );
	assert.equal( build( [ hood( 0 ) ], { when: null } ).routes[ 0 ].timing, null );
} );

/* ── a private road and its gate ──────────────────────────────────────────────── */

test( 'a walk through a private road says what is known of its gate, never a code', () => {
	const gate = ( g ) => build( [ hood( 0, { kind: { 'quiet way': 'private' }, gates: g ? { 'quiet way|12345': g } : {} } ) ], { count: 1 } ).routes[ 0 ].gate;
	assert.deepEqual( [ gate( { on_file: true, from: '2026-05', old: false } ).state, gate( { on_file: true, from: '2024-05', old: true } ).state, gate( { on_file: false, from: '', old: false } ).state, gate( null ).state ], [ 'code', 'old', 'none', 'unknown' ] );
	const g = plain( gate( { on_file: true, from: '2026-05', old: false, customers: 'few', code: '2580' } ) );
	assert.deepEqual( Object.keys( g ).sort(), [ 'at', 'customers', 'from', 'more', 'private', 'state' ] );
	assert.ok( ! JSON.stringify( g ).includes( '2580' ), 'even one that was sent by mistake' );
	assert.equal( build( [ hood( 0 ) ], { count: 1 } ).routes[ 0 ].gate, null, 'no private road, nothing to say' );
} );

test( 'the way in is where the private road meets a public one', () => {
	const area = hood( 0, { kind: { 'quiet way': 'private' } } ), r = build( [ area ], { count: 1 } ).routes[ 0 ];
	const publicEnds = area.segments.filter( ( s ) => 'private' !== s.kind ).flatMap( ( s ) => s.path.map( String ) );
	assert.ok( publicEnds.includes( String( [ ...r.gate.at ] ) ) );
} );

test( 'customers inside: a number, a few, both, or not known', () => {
	const at = ( a, b ) => {
		const g = {};
		if ( a !== undefined ) { g[ 'quiet way|12345' ] = { on_file: false, from: '', old: false, customers: a }; }
		if ( b !== undefined ) { g[ 'alder ct|12345' ] = { on_file: false, from: '', old: false, customers: b }; }
		const r = build( [ hood( 0, { kind: { 'quiet way': 'private', 'alder ct': 'private' }, gates: g } ) ], { count: 1 } ).routes[ 0 ].gate;
		return [ r.customers, r.more ];
	};
	assert.deepEqual( [ at( 12, 'few' ), at( 'few', 'few' ), at( 0, 0 ), at() ], [ [ 12, true ], [ 'few', false ], [ 0, false ], [ null, false ] ] );
} );

/* ── what it was ranked for ───────────────────────────────────────────────────── */

test( 'a neighbourhood ranked by the plan\'s own mix is scored by that mix alone', () => {
	const score = ( mix, mixed, customers ) => build( [ hood( 0, { row: row( 0, { mix, mixed, customers } ) } ) ], { count: 1 } ).routes[ 0 ].score;
	assert.ok( score( 90, true, 0 ) > score( 20, true, 0 ) );
	assert.equal( score( 40, true, 0 ), score( 40, true, 9 ), 'past customers nearby pull neither way: the mix already said what they count' );
	assert.ok( score( 40, false, 9 ) > score( 40, false, 0 ), 'ranked by the usual mix they count as before' );
} );

test( 'the walker\'s pace is the site\'s own', () => {
	const at = ( perHour ) => planner( { ZRP_CONFIG: { perHour } } ).P.buildRoutes( [ hood( 0 ) ], { count: 1, minutes: 120 } ).size;
	assert.deepEqual( [ at( 30 ), at( 50 ), at( undefined ) ], [ 60, 100, 100 ] );
} );
