/**
 * The walk planner (zorderz-apps/apps/doorhangers/assets/walks.js), which Doorhangers and the Route Planner share.
 * Every street, corner and house here is made up, on a grid that is nowhere in particular.
 *
 * Run: node --test tests/js/doorhangers-walks.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import crypto from 'node:crypto';
import { fileURLToPath } from 'node:url';

const HERE = path.dirname( fileURLToPath( import.meta.url ) );
const FILE = path.join( HERE, '../../zorderz-apps/apps/doorhangers/assets/walks.js' );
const CODE = fs.readFileSync( FILE, 'utf8' );

const LAT = 40, LNG = -100;
const M_LAT = 1 / 110540;
const M_LNG = 1 / ( 111320 * Math.cos( LAT * Math.PI / 180 ) );

/** The planner with nothing but an empty window: no page, no map, no network. */
function load( page = {} ) {
	const window = { ...page };
	vm.runInNewContext( CODE, { window } );
	return window.ZDH_WALKS;
}
const W = load();
const plain = ( v ) => JSON.parse( JSON.stringify( v ) );

function distM( a, b ) {
	const x = ( b[1] - a[1] ) * Math.cos( ( a[0] + b[0] ) / 2 * Math.PI / 180 ) * 111320, y = ( b[0] - a[0] ) * 110540;
	return Math.sqrt( x * x + y * y );
}
function distToSeg( p, a, b ) {
	const c = Math.cos( p[0] * Math.PI / 180 ) * 111320, ax = ( a[1] - p[1] ) * c, ay = ( a[0] - p[0] ) * 110540, bx = ( b[1] - p[1] ) * c, by = ( b[0] - p[0] ) * 110540;
	const dx = bx - ax, dy = by - ay, l = dx * dx + dy * dy, u = l ? Math.max( 0, Math.min( 1, -( ax * dx + ay * dy ) / l ) ) : 0;
	return Math.hypot( ax + u * dx, ay + u * dy );
}
function distToPath( p, line ) {
	let d = Infinity;
	for ( let i = 1; i < line.length; i++ ) { d = Math.min( d, distToSeg( p, line[ i - 1 ], line[ i ] ) ); }
	return d;
}
const tobler = ( s ) => 6 * Math.exp( -3.5 * Math.abs( s + 0.05 ) );
const bare = ( houses ) => houses.map( ( h ) => ( { k: h.k, lat: h.lat, lng: h.lng, seg: h.seg, street: h.street, street_key: h.street_key } ) );
const keysOf = ( r ) => r.walks.flatMap( ( w ) => [ ...w.keys ] );
const everyHouseOnce = ( r, n ) => { const all = keysOf( r ); return all.length === n && new Set( all ).size === n; };

/** Houses along a segment: `n` a side, 15 m from the centre line. side 1 = left of the way it runs, -1 = right. */
function housesOn( out, s, n, sides ) {
	const a = s.path[0], b = s.path[ s.path.length - 1 ], dy = ( b[0] - a[0] ) / M_LAT, dx = ( b[1] - a[1] ) / M_LNG, len = Math.hypot( dx, dy );
	sides.forEach( ( side ) => {
		for ( let i = 1; i <= n; i++ ) {
			const t = i / ( n + 1 );
			out.push( { k: 'h' + out.length, lat: +( a[0] + ( b[0] - a[0] ) * t + dx / len * 15 * side * M_LAT ).toFixed( 7 ), lng: +( a[1] + ( b[1] - a[1] ) * t - dy / len * 15 * side * M_LNG ).toFixed( 7 ), seg: s.id, street: s.name, street_key: s.key, side } );
		}
	} );
}

/**
 * A neighbourhood with one of everything: a 5 x 5 grid cut in two by a busy road, a street with houses on one side, a
 * cul-de-sac, a private loop, a street on the map that was never built, and a street the map does not join.
 */
function neighbourhood() {
	const segs = [], houses = [], DY = 0.0010, DX = 0.0013, P = {}, node = ( x, y ) => 100 + y * 10 + x;
	for ( let y = 0; y < 5; y++ ) { for ( let x = 0; x < 5; x++ ) { P[ node( x, y ) ] = [ +( LAT + y * DY ).toFixed( 6 ), +( LNG + x * DX ).toFixed( 6 ) ]; } }
	let id = 1;
	const add = ( name, a, b, o = {} ) => { const s = { id: id++, name, key: name.toLowerCase(), fnode: a, tnode: b, path: [ P[ a ], P[ b ] ], kind: 'local', busy: 0, ...o }; segs.push( s ); return s; };
	for ( let y = 0; y < 5; y++ ) {
		for ( let x = 0; x < 4; x++ ) {
			const main = 2 === y, s = add( main ? 'Main Blvd' : 'Row ' + y + ' St', node( x, y ), node( x + 1, y ), main ? { kind: 'major', busy: 1 } : {} );
			housesOn( houses, s, main ? 2 : 4, [ 1, -1 ] );
		}
	}
	for ( let x = 0; x < 5; x++ ) { for ( let y = 0; y < 4; y++ ) { housesOn( houses, add( 'Col ' + x + ' Ave', node( x, y ), node( x, y + 1 ) ), 4, 0 === x ? [ 1 ] : [ 1, -1 ] ); } }
	P[200] = [ P[ node( 4, 0 ) ][0], +( P[ node( 4, 0 ) ][1] + 0.0011 ).toFixed( 6 ) ];
	const bay = add( 'Bay Ct', node( 4, 0 ), 200 ); housesOn( houses, bay, 3, [ 1, -1 ] );
	P[300] = [ +( LAT - 0.0008 ).toFixed( 6 ), +( LNG - 0.0005 ).toFixed( 6 ) ]; P[301] = [ +( LAT - 0.0008 ).toFixed( 6 ), +( LNG + 0.0005 ).toFixed( 6 ) ];
	const gate = [ add( 'Gate Ct', node( 0, 0 ), 300, { kind: 'private' } ), add( 'Gate Ct', 300, 301, { kind: 'private' } ), add( 'Gate Ct', 301, node( 0, 0 ), { kind: 'private' } ) ];
	gate.forEach( ( s ) => housesOn( houses, s, 3, [ 1, -1 ] ) );
	const paper = add( 'Paper Way', node( 1, 1 ), node( 3, 3 ), { kind: 'unbuilt' } );
	P[400] = [ +( LAT + 3.2 * DY ).toFixed( 6 ), +( LNG + 4 * DX + 0.0017 ).toFixed( 6 ) ]; P[401] = [ +( LAT + 3.8 * DY ).toFixed( 6 ), P[400][1] ];
	const lost = add( 'Lost Ln', 400, 401 ); housesOn( houses, lost, 3, [ 1, -1 ] );
	return { segs, houses, P, node, bay: bay.id, paper: paper.id, lost: lost.id, gate: gate.map( ( s ) => s.id ), mainLat: P[ node( 0, 2 ) ][0] };
}
const N = neighbourhood(), HS = bare( N.houses ), SIZE = 60, byId = {}, byKey = {};
N.segs.forEach( ( s ) => { byId[ s.id ] = s; } );
N.houses.forEach( ( h ) => { byKey[ h.k ] = h; } );
const R = W.planWalks( HS, N.segs, { size: SIZE, perHour: 40 } );

test( 'the file is pure: it runs with nothing but an empty window, and carries every name another app calls', () => {
	[ 'planWalks', 'planWalksBlocks', 'planLoops', 'pathThrough', 'isBusy', 'isPrivate', 'busyAt', 'schoolDay', 'rules', 'clock', 'slowBy', 'doorExtraS', 'walkCost', 'roadGraph', 'projectOnPath', 'dijkstra', 'traceFaces', 'bearingDeg', 'distM', 'pathLengthM', 'offsetLine' ]
		.forEach( ( k ) => assert.equal( typeof W[ k ], 'function', k ) );
} );

/* ------------------------------------------------------------------ park and loop */

test( 'the loop style is park and loop, and every house is in exactly one walk', () => {
	assert.equal( R.v, 2 );
	assert.equal( R.fallback, undefined );
	assert.equal( R.style, 'loop' );
	assert.ok( everyHouseOnce( R, HS.length ) );
	R.walks.forEach( ( w ) => w.keys.forEach( ( k, i ) => { assert.equal( R.walkOf[ k ], w.n ); assert.equal( R.orderOf[ k ], i ); } ) );
} );

test( 'each walk is one closed loop from its parking corner and back, its pieces joined at corners', () => {
	R.walks.forEach( ( w ) => {
		for ( let i = 1; i < w.pieces.length; i++ ) {
			const a = w.pieces[ i - 1 ].pts, b = w.pieces[ i ].pts;
			assert.ok( distM( a[ a.length - 1 ], b[0] ) < 13, 'walk ' + w.n + ', piece ' + i + ' starts where the last one ended' );
		}
		const first = w.pieces[0].pts[0], last = w.pieces[ w.pieces.length - 1 ].pts;
		assert.ok( distM( last[ last.length - 1 ], first ) < 13, 'walk ' + w.n + ' ends where it began' );
		assert.ok( distM( w.park, first ) < 8, 'walk ' + w.n + ' begins where the car is' );
	} );
} );

test( 'nobody parks on a busy road, and a busy road is a border', () => {
	R.walks.forEach( ( w ) => {
		const at = N.segs.filter( ( s ) => distM( s.path[0], w.park ) < 1 || distM( s.path[1], w.park ) < 1 );
		assert.ok( at.length && at.every( ( s ) => 'major' !== s.kind ), 'walk ' + w.n + ' parks on a quiet corner' );
		const sides = new Set( w.keys.map( ( k ) => byKey[ k ] ).filter( ( h ) => 'major' !== byId[ h.seg ].kind ).map( ( h ) => h.lat > N.mainLat ? 'north' : 'south' ) );
		assert.ok( sides.size < 2, 'walk ' + w.n + ' holds quiet streets on one side of Main Blvd only' );
		w.pieces.forEach( ( p ) => { if ( 'work' === p.kind && byId[ p.seg ] && 'major' === byId[ p.seg ].kind ) { assert.ok( w.keys.some( ( k ) => byKey[ k ].seg === p.seg ) ); } } );
	} );
} );

test( 'the size is a ceiling, walks come out full, and no walk is a house or two', () => {
	const counts = R.walks.map( ( w ) => w.count );
	assert.ok( Math.max( ...counts ) <= SIZE, counts.join( ' ' ) );
	assert.ok( counts.filter( ( n ) => n >= SIZE * 0.75 ).length >= Math.floor( HS.length / SIZE ) - 1, counts.join( ' ' ) );
	const small = W.planWalks( HS, N.segs, { size: 15, perHour: 40 } );
	assert.equal( small.fallback, undefined );
	small.walks.forEach( ( w ) => {
		if ( w.count > 15 ) { assert.equal( new Set( w.keys.map( ( k ) => byKey[ k ].seg ) ).size, 1, 'only a single street with more houses than the size makes a bigger walk' ); }
		assert.ok( w.count >= 6, 'a piece under 0.4 x the size joins a neighbour with room' );
	} );
} );

test( 'a street that was never built is not walked, unless a house stands on it', () => {
	assert.ok( ! R.walks.some( ( w ) => w.pieces.some( ( p ) => p.seg === N.paper ) ) );
	const s = byId[ N.paper ], extra = [];
	housesOn( extra, s, 2, [ 1 ] );
	const r = W.planWalks( HS.concat( bare( extra ).map( ( h ) => ( { ...h, k: 'p' + h.k } ) ) ), N.segs, { size: SIZE, perHour: 40 } );
	assert.ok( r.walks.some( ( w ) => w.pieces.some( ( p ) => p.seg === N.paper && 'work' === p.kind ) ) );
} );

test( 'a street the map does not join is still reached, by a line marked as a gap', () => {
	const w = R.walks.filter( ( x ) => x.keys.some( ( k ) => byKey[ k ].seg === N.lost ) );
	assert.equal( w.length, 1 );
	assert.ok( w[0].pieces.some( ( p ) => p.gap ) );
} );

test( 'a cul-de-sac goes in on one side and out on the other, the houses always on the right', () => {
	const w = R.walks.find( ( x ) => x.pieces.some( ( p ) => p.seg === N.bay ) );
	const at = w.pieces.map( ( p, i ) => ( p.seg === N.bay && 'work' === p.kind ? i : -1 ) ).filter( ( i ) => i >= 0 );
	assert.equal( at.length, 2 );
	assert.equal( at[1], at[0] + 1, 'one straight after the other: the turn is at the dead end' );
	const from = at.map( ( i ) => ( distM( w.pieces[ i ].pts[0], byId[ N.bay ].path[0] ) < distM( w.pieces[ i ].pts[0], byId[ N.bay ].path[1] ) ? 'corner' : 'end' ) );
	assert.deepEqual( plain( from ), [ 'corner', 'end' ] );
	at.forEach( ( i ) => assert.equal( w.pieces[ i ].side, 'right' ) );
} );

test( 'one side out, the other side back: a street with houses on both sides is walked in both directions', () => {
	let two = 0, opposite = 0;
	R.walks.forEach( ( w ) => {
		const by = {};
		w.pieces.forEach( ( p ) => { if ( 'work' === p.kind ) { ( by[ p.seg ] = by[ p.seg ] || [] ).push( p.pts ); } } );
		Object.keys( by ).forEach( ( id ) => {
			if ( 2 !== by[ id ].length || 'local' !== byId[ id ].kind ) { return; }
			two++;
			const [ a, b ] = by[ id ];
			if ( distM( a[0], b[ b.length - 1 ] ) < distM( a[0], b[0] ) ) { opposite++; }
		} );
	} );
	assert.ok( two > 10 );
	assert.equal( opposite, two );
} );

test( 'a walk through a private street says so, with how many houses are on it', () => {
	const inside = new Set( N.gate );
	R.walks.forEach( ( w ) => {
		const n = w.keys.filter( ( k ) => inside.has( byKey[ k ].seg ) ).length;
		assert.equal( w.private, n > 0 );
		assert.equal( w.private_houses, n );
	} );
	assert.ok( R.walks.some( ( w ) => w.private ) );
} );

test( 'nothing is drawn over back yards: every point is on its street, or 6 m to the side being worked', () => {
	R.walks.forEach( ( w ) => w.pieces.forEach( ( p ) => {
		const s = byId[ p.seg ];
		if ( ! s ) { return; }
		p.pts.forEach( ( pt ) => assert.ok( distToPath( pt, s.path ) <= 7, 'walk ' + w.n + ' on ' + s.name ) );
	} ) );
} );

test( 'the length is the walk along the streets, back to the car, and the time is doors plus walking between', () => {
	R.walks.forEach( ( w ) => {
		const drawn = w.pieces.reduce( ( t, p ) => t + p.pts.slice( 1 ).reduce( ( l, pt, i ) => l + distM( p.pts[ i ], pt ), 0 ), 0 );
		assert.ok( Math.abs( w.len_m - drawn ) < w.len_m * 0.08 + 20 );
		assert.ok( Math.abs( w.len_m - w.work_m - w.dead_m ) <= 1 );
		assert.equal( w.est_min, Math.round( w.count / 40 * 60 + w.dead_m / 1.25 / 60 ) );
	} );
} );

test( 'the same houses give the same walks, every time', () => {
	assert.equal( JSON.stringify( W.planWalks( HS, N.segs, { size: SIZE, perHour: 40 } ) ), JSON.stringify( R ) );
} );

test( 'a number of routes asked for is the number given', () => {
	[ 3, 5 ].forEach( ( routes ) => {
		const r = W.planWalks( HS, N.segs, { routes, perHour: 40 } );
		assert.equal( r.walks.length, routes );
		assert.ok( everyHouseOnce( r, HS.length ) );
	} );
} );

test( 'a plan is never lost: when the loops do not hold every house once, the block planner answers', () => {
	const twice = HS.slice( 0, 20 ).concat( [ { ...HS[0] } ] ), r = W.planWalks( twice, N.segs, { size: SIZE, perHour: 40 } );
	assert.equal( r.fallback, true );
	assert.equal( r.v, undefined );
	assert.equal( r.walks.reduce( ( t, w ) => t + w.keys.length, 0 ), twice.length );
} );

test( 'no houses, no streets, or a house on no known street: an answer all the same', () => {
	assert.equal( W.planWalks( [], [], { size: 40 } ).walks[0].count, 0 );
	const r = W.planWalks( [ { k: 'a', lat: LAT, lng: LNG, seg: null, street: 'Lost Ln' }, { k: 'b', lat: LAT, lng: LNG + 0.001, seg: 999, street: 'Lost Ln' } ], [], { size: 40 } );
	assert.ok( everyHouseOnce( r, 2 ) );
} );

test( 'busy and private are read from the closed list of kinds, never from a region\'s codes', () => {
	[ 'freeway', 'highway', 'major', 'ramp' ].forEach( ( kind ) => assert.equal( W.isBusy( { kind } ), true, kind ) );
	[ 'collector', 'local', 'alley', 'unpaved', 'private', 'walkway', 'unbuilt', '', undefined, 'constructor' ].forEach( ( kind ) => assert.equal( W.isBusy( { kind } ), false, String( kind ) ) );
	assert.equal( W.isBusy( { kind: 'collector', busy: 1 } ), true );
	assert.equal( W.isBusy( { segment_class: '3', road_class: '4', speed: 60 } ), false );
	assert.equal( W.isPrivate( { kind: 'private' } ), true );
	assert.equal( W.isPrivate( { kind: 'local' } ), false );
	assert.equal( W.isPrivate( {} ), false );
} );

test( 'pathThrough draws houses already in order along the streets', () => {
	const w = R.walks[0], r = W.pathThrough( w.keys.map( ( k ) => byKey[ k ] ), N.segs );
	assert.ok( r.pieces.length && r.len_m > 0 );
	r.pieces.forEach( ( p ) => {
		assert.ok( 'walk' === p.kind || w.pieces.some( ( x ) => x.gap ), 'a straight line only where the map does not join' );
		p.pts.forEach( ( pt ) => assert.ok( Math.min( ...N.segs.map( ( s ) => distToPath( pt, s.path ) ) ) < 1 ) );
	} );
	const loose = W.pathThrough( [ { lat: LAT, lng: LNG, seg: 99999 }, { lat: LAT + 0.001, lng: LNG, seg: 99998 } ], N.segs );
	assert.deepEqual( plain( loose.pieces.map( ( p ) => p.kind ) ), [ 'gap' ] );
} );

test( 'seven times the houses still plan quickly', () => {
	const big = [];
	for ( let i = 0; i < 7; i++ ) { N.houses.forEach( ( h ) => big.push( { ...h, k: h.k + '_' + i, lat: h.lat + ( i - 3 ) * 1e-6 } ) ); }
	const t0 = Date.now(), r = W.planWalks( big, N.segs, { size: 96, perHour: 48 } );
	assert.equal( r.fallback, undefined );
	assert.ok( everyHouseOnce( r, big.length ) );
	assert.ok( Date.now() - t0 < 8000 );
} );

/* sixty made-up neighbourhoods: a jittered grid with a busy road, cut streets, cul-de-sacs, empty streets, a private loop */
test( 'in sixty made-up neighbourhoods every house is planned once and walks come out full', () => {
	let seed = 11;
	const rnd = () => ( seed = ( seed * 16807 ) % 2147483647 ) / 2147483647;
	const all = { walks: 0, tiny: 0, over: 0, missed: 0, fallback: 0, houses: 0, asked: 0 };
	for ( let t = 0; t < 60; t++ ) {
		const rows = 3 + Math.floor( rnd() * 6 ), cols = 3 + Math.floor( rnd() * 6 ), sp = 90 + rnd() * 80, pos = {}, nd = ( r, q ) => r * 100 + q;
		for ( let r = 0; r < rows; r++ ) { for ( let q = 0; q < cols; q++ ) { pos[ nd( r, q ) ] = [ LAT + r * sp * M_LAT + ( rnd() - 0.5 ) * 20 * M_LAT, LNG + q * sp * M_LNG + ( rnd() - 0.5 ) * 20 * M_LNG ]; } }
		const segs = [], houses = [], main = rnd() < 0.7 ? Math.floor( rnd() * rows ) : -1;
		let id = 1, ex = 9000, hk = 0;
		const add = ( a, b, name, kind ) => segs.push( { id: id++, name, path: [ pos[ a ], pos[ b ] ], fnode: a, tnode: b, kind } );
		for ( let r = 0; r < rows; r++ ) { for ( let q = 0; q + 1 < cols; q++ ) { if ( r !== main && rnd() < 0.12 ) { continue; } add( nd( r, q ), nd( r, q + 1 ), 'Row ' + r + ' St', r === main ? 'highway' : 'local' ); } }
		for ( let q = 0; q < cols; q++ ) { for ( let r = 0; r + 1 < rows; r++ ) { if ( rnd() < 0.12 ) { continue; } add( nd( r, q ), nd( r + 1, q ), 'Col ' + q + ' Ave', 'local' ); } }
		for ( let k = 0; k < 3; k++ ) { if ( rnd() < 0.5 ) { continue; } const r = Math.floor( rnd() * rows ), q = Math.floor( rnd() * cols ); pos[ ex ] = [ pos[ nd( r, q ) ][0] - 70 * M_LAT, pos[ nd( r, q ) ][1] + 40 * M_LNG ]; add( nd( r, q ), ex++, 'Court ' + k, 'local' ); }
		if ( rnd() < 0.3 ) { const r = Math.floor( rnd() * rows ), q = Math.floor( rnd() * cols ), e1 = ex++, e2 = ex++; pos[ e1 ] = [ pos[ nd( r, q ) ][0] + 60 * M_LAT, pos[ nd( r, q ) ][1] - 60 * M_LNG ]; pos[ e2 ] = [ pos[ e1 ][0] + 60 * M_LAT, pos[ e1 ][1] ]; add( nd( r, q ), e1, 'Gate Ct', 'private' ); add( e1, e2, 'Gate Ct', 'private' ); add( e2, nd( r, q ), 'Gate Ct', 'private' ); }
		segs.forEach( ( sg ) => {
			if ( rnd() < 0.15 ) { return; }
			const a = sg.path[0], b = sg.path[1], dy = ( b[0] - a[0] ) / M_LAT, dx = ( b[1] - a[1] ) / M_LNG, L = Math.hypot( dx, dy );
			[ -1, 1 ].forEach( ( side ) => { if ( rnd() < 0.2 ) { return; } const n = Math.floor( rnd() * 10 ); for ( let i = 0; i < n; i++ ) { const f = ( i + 0.5 ) / n; houses.push( { k: 'f' + ( hk++ ), lat: a[0] + ( b[0] - a[0] ) * f + side * dx / L * 15 * M_LAT, lng: a[1] + ( b[1] - a[1] ) * f - side * dy / L * 15 * M_LNG, seg: sg.id, street: sg.name } ); } } );
		} );
		if ( ! houses.length ) { continue; }
		const size = [ 20, 30, 48, 60, 96 ][ Math.floor( rnd() * 5 ) ], r = W.planWalks( houses, segs, { size, perHour: 48 } ), segOf = {};
		houses.forEach( ( h ) => { segOf[ h.k ] = h.seg; } );
		r.walks.forEach( ( w ) => { all.walks++; all.asked += size; if ( w.count < size * 0.4 ) { all.tiny++; } if ( w.count > size && new Set( w.keys.map( ( k ) => segOf[ k ] ) ).size > 1 ) { all.over++; } } );
		all.houses += houses.length;
		if ( ! everyHouseOnce( r, houses.length ) ) { all.missed++; }
		if ( r.fallback ) { all.fallback++; }
	}
	assert.ok( all.walks > 250, JSON.stringify( all ) );
	assert.deepEqual( [ all.missed, all.fallback, all.over ], [ 0, 0, 0 ], JSON.stringify( all ) );
	assert.ok( all.tiny / all.walks < 0.03, JSON.stringify( all ) );
	assert.ok( all.houses / all.asked > 0.8, JSON.stringify( all ) );
} );

/* two small pockets on one street with nothing between: near enough to walk there and back, or not */
test( 'two small pockets are one walk when the way between is short for the houses it brings, else two', () => {
	const line = ( gap ) => {
		const xs = [ 0, 100, 200, 300, 400, 650, 750, 750 + gap, 850 + gap ], pos = xs.map( ( x ) => [ LAT, LNG + x * M_LNG ] );
		const defs = [ [ 'Far West Ln', 0, 1, 14 ], [ 'Far West Ln', 1, 2, 14 ], [ 'West Ln', 2, 3, 14 ], [ 'West Ln', 3, 4, 14 ], [ 'Empty Rd', 4, 5, 0 ], [ 'Mid Ln', 5, 6, 12 ], [ 'Empty Rd', 6, 7, 0 ], [ 'East Ln', 7, 8, 12 ] ];
		const segs = [], houses = [];
		defs.forEach( ( d, i ) => {
			segs.push( { id: i + 1, name: d[0], path: [ pos[ d[1] ], pos[ d[2] ] ], fnode: d[1] + 1, tnode: d[2] + 1, kind: 'local' } );
			for ( let j = 0; j < d[3]; j++ ) { const f = ( Math.floor( j / 2 ) + 0.5 ) / Math.ceil( d[3] / 2 ), side = j % 2 ? 1 : -1; houses.push( { k: 'j' + i + '_' + j, lat: LAT + side * 15 * M_LAT, lng: pos[ d[1] ][1] + ( pos[ d[2] ][1] - pos[ d[1] ][1] ) * f, seg: i + 1, street: d[0] } ); }
		} );
		return W.planWalks( houses, segs, { size: 30, perHour: 48 } ).walks.map( ( w ) => w.count + ' ' + [ ...w.streets ].join( ',' ) );
	};
	const near = line( 220 ), far = line( 260 );
	assert.ok( near.some( ( x ) => /^24 /.test( x ) && /Mid Ln/.test( x ) && /East Ln/.test( x ) ), near.join( ' | ' ) );
	assert.equal( far.filter( ( x ) => /^12 /.test( x ) ).length, 2, far.join( ' | ' ) );
} );

/* ------------------------------------------------------------------ the block planner: the street style, and the stand-in */

test( 'the street style is the block planner: both sides of a street, then the next one', () => {
	const A = [ 40.0000, -100.0000 ], B = [ 40.0000, -99.9980 ], C = [ 40.0018, -99.9980 ], D = [ 40.0018, -100.0000 ];
	const segs = [ { id: 1, name: 'Example Rd', fnode: 1, tnode: 2, path: [ A, B ] }, { id: 2, name: 'Sample Ct', fnode: 2, tnode: 3, path: [ B, C ] }, { id: 3, name: 'Model Way', fnode: 3, tnode: 4, path: [ C, D ] }, { id: 4, name: 'Test Ave', fnode: 4, tnode: 1, path: [ D, A ] } ];
	const houses = [];
	segs.forEach( ( s ) => { for ( let i = 1; i <= 3; i++ ) { const t = i / 4, a = s.path[0], b = s.path[1], dl = b[0] - a[0], dg = b[1] - a[1], n = Math.hypot( dl, dg ); [ [ 'in', 1 ], [ 'out', -1 ] ].forEach( ( [ w, sg ] ) => houses.push( { k: s.id + '-' + i + w, lat: a[0] + dl * t - sg * dg / n * 0.00008, lng: a[1] + dg * t + sg * dl / n * 0.00008, seg: s.id, street: s.name, street_key: s.name.toLowerCase() } ) ); } } );
	const street = W.planWalks( houses, segs, { size: 12, style: 'street', perHour: 40, start: A } );
	assert.equal( street.v, undefined );
	assert.deepEqual( plain( street ), plain( W.planWalksBlocks( houses, segs, { size: 12, style: 'street', perHour: 40, start: A } ) ) );
	assert.deepEqual( plain( street.walks.map( ( w ) => w.streets ) ), [ [ 'Example Rd', 'Sample Ct' ], [ 'Model Way', 'Test Ave' ] ] );
	assert.deepEqual( plain( street.walks[0].keys ), [ '1-1out', '1-1in', '1-2out', '1-2in', '1-3out', '1-3in', '2-1in', '2-1out', '2-2in', '2-2out', '2-3in', '2-3out' ] );
	const round = W.planWalksBlocks( houses, segs, { size: 12, style: 'loop', perHour: 40, start: A } );
	assert.deepEqual( plain( round.walks[0].keys ), [ '1-1in', '1-2in', '1-3in', '2-1in', '2-2in', '2-3in', '3-1in', '3-2in', '3-3in', '4-1in', '4-2in', '4-3in' ] );
} );

test( 'the block planner answers 480 made-up neighbourhoods exactly as it always has', () => {
	let seed = 7;
	const rnd = () => { seed = ( seed * 16807 ) % 2147483647; return seed / 2147483647; };
	const grid = ( nx, ny, jit ) => {
		const segs = [], houses = [], P = {}, node = ( i, j ) => i * 100 + j;
		let id = 1, k = 0;
		for ( let i = 0; i < nx; i++ ) { for ( let j = 0; j < ny; j++ ) { P[ node( i, j ) ] = [ 40 + j * 0.0012 + ( rnd() - 0.5 ) * jit, -100 + i * 0.0014 + ( rnd() - 0.5 ) * jit ]; } }
		for ( let i = 0; i < nx; i++ ) {
			for ( let j = 0; j < ny; j++ ) {
				if ( i + 1 < nx && rnd() > 0.1 ) { segs.push( { id: id++, name: 'Row ' + j + ' St', fnode: node( i, j ), tnode: node( i + 1, j ), path: [ P[ node( i, j ) ], P[ node( i + 1, j ) ] ] } ); }
				if ( j + 1 < ny && rnd() > 0.1 ) { segs.push( { id: id++, name: 'Col ' + i + ' Ave', fnode: node( i, j ), tnode: node( i, j + 1 ), path: [ P[ node( i, j ) ], P[ node( i, j + 1 ) ] ] } ); }
			}
		}
		segs.forEach( ( s ) => { const n = Math.floor( rnd() * 14 ); for ( let h = 0; h < n; h++ ) { const t = rnd(), side = rnd() > 0.5 ? 1 : -1, a = s.path[0], b = s.path[1]; houses.push( { k: 'h' + ( k++ ), lat: a[0] + ( b[0] - a[0] ) * t + side * 0.00012 * rnd(), lng: a[1] + ( b[1] - a[1] ) * t - side * 0.00012 * rnd(), seg: s.id, street: s.name, street_key: s.name.toLowerCase() } ); } } );
		for ( let o = 0; o < 3; o++ ) { houses.push( { k: 'o' + o, lat: 40 + rnd() * 0.005, lng: -100 + rnd() * 0.005, seg: 999999, street: 'Lost Ln', street_key: 'lost ln' } ); }
		return { segs, houses };
	};
	const h = crypto.createHash( 'sha256' );
	let n = 0;
	for ( let r = 0; r < 40; r++ ) {
		const g = grid( 2 + Math.floor( rnd() * 5 ), 2 + Math.floor( rnd() * 5 ), rnd() * 0.0004 );
		for ( const style of [ 'loop', 'street' ] ) { for ( const size of [ 10, 40, 500 ] ) { for ( const start of [ null, [ 40.001, -99.999 ] ] ) { h.update( JSON.stringify( W.planWalksBlocks( g.houses, g.segs, { size, style, perHour: 40, start } ) ) ); n++; } } }
	}
	assert.equal( n, 480 );
	assert.equal( h.digest( 'hex' ), '03d3ff2289b26fc145075ff2b1e496eb9bdc88d92c2abd3d6ef8aa9a8e44ffda' );
} );

/* ------------------------------------------------------------------ hills, sidewalks, shop fronts */

/** A 5 x 5 grid on a slope rising to the east: `grade` metres up for each metre east. `lone`: one block of the top row
 *  has houses on its south side only, which the walker would have on the right going east, uphill. */
function hillGrid( grade, known, lone = false ) {
	const segs = [], houses = [], DY = 0.0010, DX = 0.0013, P = {}, node = ( x, y ) => 100 + y * 10 + x;
	for ( let y = 0; y < 5; y++ ) { for ( let x = 0; x < 5; x++ ) { P[ node( x, y ) ] = [ +( LAT + y * DY ).toFixed( 6 ), +( LNG + x * DX ).toFixed( 6 ) ]; } }
	const z = ( p ) => 100 + grade * ( p[1] - LNG ) / M_LNG;
	let id = 1;
	const add = ( name, a, b ) => {
		const s = { id: id++, name, key: name.toLowerCase(), fnode: a, tnode: b, path: [ P[ a ], P[ b ] ], kind: 'local' };
		if ( known ) {
			const L = distM( s.path[0], s.path[1] ), dz = z( s.path[1] ) - z( s.path[0] ), g = dz / L;
			s.wf = { z0: z( s.path[0] ), z1: z( s.path[1] ), rise: Math.max( 0, dz ), fall: Math.max( 0, -dz ), ta: +( tobler( 0 ) / tobler( g ) ).toFixed( 3 ), tb: +( tobler( 0 ) / tobler( -g ) ).toFixed( 3 ), gmax: Math.abs( g ) * 100, cl: 0, cr: 0 };
			// beside a street running north on ground that rises to the east, the right side is up and the left side down
			if ( Math.abs( s.path[0][1] - s.path[1][1] ) < 1e-9 ) { s.wf.cl = +( -grade * 18 ).toFixed( 2 ); s.wf.cr = +( grade * 18 ).toFixed( 2 ); }
		}
		segs.push( s );
		return s;
	};
	for ( let y = 0; y < 5; y++ ) { for ( let x = 0; x < 4; x++ ) { housesOn( houses, add( 'Row ' + y + ' St', node( x, y ), node( x + 1, y ) ), 5, lone && 4 === y && 1 === x ? [ -1 ] : [ 1, -1 ] ); } }
	for ( let x = 0; x < 5; x++ ) { for ( let y = 0; y < 4; y++ ) { housesOn( houses, add( 'Col ' + x + ' Ave', node( x, y ), node( x, y + 1 ) ), 4, [ 1, -1 ] ); } }
	return { segs, houses, P, node, z };
}

test( 'uphill is slower, a door up a bank costs its climb there and back, and what is not known costs nothing', () => {
	const up = { wf: { ta: 1.42, tb: 1.0, rise: 20, fall: 0, z0: 100, z1: 120, cl: 3, cr: -3 } };
	assert.deepEqual( [ W.slowBy( up, true ), W.slowBy( up, false ), W.slowBy( {}, true ), W.slowBy( { wf: { ta: 99 } }, true ) ], [ 1.42, 1, 1, 1 ] );
	const want = 18 / ( tobler( 3 / 18 ) / 3.6 ) + 18 / ( tobler( -3 / 18 ) / 3.6 ) - 2 * 18 / ( tobler( 0 ) / 3.6 );
	assert.ok( Math.abs( W.doorExtraS( up, 1 ) - want ) < 0.01 && want > 10 && want < 20 );
	assert.equal( W.doorExtraS( up, -1 ), W.doorExtraS( up, 1 ), 'down to a door is up again on the way back' );
	assert.equal( W.doorExtraS( { wf: { cl: 0 } }, 1 ), 0 );
	assert.equal( W.doorExtraS( {}, 1 ), 0 );
	const e = { len: 100, seg: up, a: 'n1', b: 'n2' };
	assert.ok( Math.abs( W.walkCost( e, 'n1' ) - 142 ) < 0.01 && W.walkCost( e, 'n2' ) === 100 );
} );

test( 'the way between: a busy road without a sidewalk costs twice as much, a shop front a fifth more', () => {
	const cost = ( seg ) => W.walkCost( { len: 100, seg, a: 'a', b: 'b' }, 'a' );
	assert.equal( cost( { kind: 'local' } ), 100 );
	assert.equal( cost( { kind: 'major', wf: { sw: 2 } } ), 130 );
	assert.equal( cost( { kind: 'major', wf: { sw: 0 } } ), 260 );
	assert.ok( Math.abs( cost( { kind: 'local', wf: { shop: 10 } } ) - 120 ) < 1e-9 );
	assert.equal( cost( { gap: true, kind: 'major', wf: { sw: 0 } } ), 200 );
} );

test( 'on a hill a walk takes longer and parks low, so it climbs first', () => {
	const flat = hillGrid( 0.10, false ), hill = hillGrid( 0.10, true ), o = { size: 40, perHour: 40 };
	const f = W.planWalks( bare( flat.houses ), flat.segs, o ), h = W.planWalks( bare( hill.houses ), hill.segs, o );
	assert.ok( everyHouseOnce( f, flat.houses.length ) && everyHouseOnce( h, hill.houses.length ) && ! f.fallback && ! h.fallback );
	const mins = ( r ) => r.walks.reduce( ( t, w ) => t + w.est_min, 0 );
	assert.ok( mins( h ) > mins( f ) * 1.05 );
	assert.ok( h.walks.every( ( w ) => w.hill_s > 0 ) && f.walks.every( ( w ) => 0 === w.hill_s ) );
	const above = ( r ) => r.walks.map( ( w ) => hill.z( w.park ) - Math.min( ...w.pieces.flatMap( ( p ) => p.pts.map( ( pt ) => hill.z( pt ) ) ) ) );
	assert.ok( above( h ).every( ( d ) => d <= 13 ), above( h ).map( Math.round ).join( ' ' ) );
	assert.ok( above( f ).reduce( ( a, b ) => a + b, 0 ) > above( h ).reduce( ( a, b ) => a + b, 0 ) );
	assert.equal( JSON.stringify( W.planWalks( bare( hill.houses ), hill.segs, o ) ), JSON.stringify( h ) );
} );

test( 'on a steep hillside a walk has fewer doors for the same minutes', () => {
	const steep = hillGrid( 0.25, true ), level = hillGrid( 0.25, false );
	const few = ( g ) => bare( g.houses.filter( ( x ) => [ 'Row 0 St', 'Row 1 St', 'Col 0 Ave', 'Col 1 Ave', 'Col 2 Ave' ].includes( x.street ) && x.lng < LNG + 0.0027 && x.lat < LAT + 0.0012 ) );
	const a = few( level ), b = few( steep ), size = a.length;
	const f = W.planWalks( a, level.segs, { size, perHour: 40 } ), s = W.planWalks( b, steep.segs, { size, perHour: 40 } );
	assert.equal( f.walks.length, 1 );
	assert.equal( s.walks.length, 2 );
	assert.ok( everyHouseOnce( s, b.length ) );
	assert.ok( s.walks.every( ( w ) => w.est_min <= f.walks[0].est_min ) );
} );

test( 'a steep street with houses on one side is worked downhill, where turning it round adds no walking', () => {
	const pass = ( known ) => {
		const g = hillGrid( 0.10, known, true ), r = W.planWalks( bare( g.houses ), g.segs, { size: 400, perHour: 40 } );
		assert.ok( everyHouseOnce( r, g.houses.length ) );
		const lone = g.segs.filter( ( s ) => 'Row 4 St' === s.name )[1], p = r.walks.flatMap( ( w ) => w.pieces ).filter( ( x ) => x.seg === lone.id && 'work' === x.kind );
		assert.equal( p.length, 1 );
		return { down: g.z( p[0].pts[ p[0].pts.length - 1 ] ) < g.z( p[0].pts[0] ), side: p[0].side };
	};
	assert.deepEqual( pass( false ), { down: false, side: 'right' }, 'flat, or not known: the houses are on the right' );
	assert.deepEqual( pass( true ), { down: true, side: 'left' } );
} );

test( 'a ring of one-sided streets on a slope stays one ring', () => {
	const ring = ( known ) => {
		const B = 150, P = { 1: [ LAT, LNG ], 2: [ LAT, LNG + B * M_LNG ], 3: [ LAT + B * M_LAT, LNG + B * M_LNG ], 4: [ LAT + B * M_LAT, LNG ] };
		const z = ( p ) => 100 + 0.08 * ( ( p[0] - LAT ) / M_LAT + ( p[1] - LNG ) / M_LNG ), mid = [ LAT + B / 2 * M_LAT, LNG + B / 2 * M_LNG ], segs = [], houses = [];
		[ [ 1, 2 ], [ 2, 3 ], [ 3, 4 ], [ 4, 1 ] ].forEach( ( [ a, b ], i ) => {
			const s = { id: i + 1, name: 'Ring ' + i, key: 'ring ' + i, fnode: a, tnode: b, path: [ P[ a ], P[ b ] ], kind: 'local' };
			if ( known ) { const dz = z( P[ b ] ) - z( P[ a ] ), g = dz / distM( P[ a ], P[ b ] ); s.wf = { z0: z( P[ a ] ), z1: z( P[ b ] ), rise: Math.max( 0, dz ), fall: Math.max( 0, -dz ), ta: tobler( 0 ) / tobler( g ), tb: tobler( 0 ) / tobler( -g ), gmax: 8 }; }
			segs.push( s );
			for ( let k = 1; k <= 6; k++ ) { const t = k / 7, q = [ P[ a ][0] + ( P[ b ][0] - P[ a ][0] ) * t, P[ a ][1] + ( P[ b ][1] - P[ a ][1] ) * t ]; houses.push( { k: 'r' + houses.length, lat: q[0] + ( mid[0] - q[0] ) * 0.15, lng: q[1] + ( mid[1] - q[1] ) * 0.15, seg: s.id, street: s.name, street_key: s.key } ); }
		} );
		return W.planWalks( houses, segs, { size: 100, perHour: 40 } ).walks[0];
	};
	const flat = ring( false ), sloped = ring( true );
	assert.equal( sloped.len_m, flat.len_m );
	assert.equal( sloped.dead_m, 0 );
} );

test( 'a low corner on a busy road is not where to park', () => {
	const P = {}, segs = [], houses = [], node = ( x, y ) => 100 + y * 10 + x;
	for ( let y = 0; y < 3; y++ ) { for ( let x = 0; x < 4; x++ ) { P[ node( x, y ) ] = [ LAT + y * 120 * M_LAT, LNG + x * 120 * M_LNG ]; } }
	const z = ( q ) => 100 + 0.20 * ( q[0] - LAT ) / M_LAT;
	const add = ( a, b, kind, name ) => {
		const s = { id: segs.length + 1, name, key: name.toLowerCase(), fnode: a, tnode: b, path: [ P[ a ], P[ b ] ], kind }, dz = z( P[ b ] ) - z( P[ a ] ), g = dz / distM( P[ a ], P[ b ] );
		s.wf = { z0: z( P[ a ] ), z1: z( P[ b ] ), rise: Math.max( 0, dz ), fall: Math.max( 0, -dz ), ta: tobler( 0 ) / tobler( g ), tb: tobler( 0 ) / tobler( -g ), gmax: Math.abs( g ) * 100 };
		segs.push( s );
		return s;
	};
	for ( let x = 0; x < 3; x++ ) { add( node( x, 0 ), node( x + 1, 0 ), 'major', 'Main Blvd' ); }
	for ( let y = 1; y < 3; y++ ) { for ( let x = 0; x < 3; x++ ) { housesOn( houses, add( node( x, y ), node( x + 1, y ), 'local', 'Row ' + y + ' St' ), 4, [ 1, -1 ] ); } }
	for ( let x = 0; x < 4; x++ ) { for ( let y = 0; y < 2; y++ ) { housesOn( houses, add( node( x, y ), node( x, y + 1 ), 'local', 'Col ' + x + ' Ave' ), 4, [ 1, -1 ] ); } }
	const r = W.planWalks( bare( houses ), segs, { size: 200, perHour: 40 } );
	assert.ok( everyHouseOnce( r, houses.length ) );
	assert.ok( ! r.walks.some( ( w ) => [ 0, 1, 2, 3 ].some( ( x ) => distM( P[ node( x, 0 ) ], w.park ) < 1 ) ) );
} );

test( 'a busy road with no sidewalk is walked round by a quiet street, and walked along when it has one', () => {
	const between = ( sw ) => {
		const P = { 1: [ LAT, LNG ], 2: [ LAT, LNG + 0.0023 ], 3: [ LAT + 0.0018, LNG + 0.0023 ], 4: [ LAT + 0.0018, LNG ], 5: [ LAT, LNG + 0.0047 ], 6: [ LAT + 0.0018, LNG + 0.0047 ], 7: [ LAT, LNG + 0.0071 ], 8: [ LAT + 0.0018, LNG + 0.0071 ] };
		const segs = [], houses = [], add = ( a, b, o = {} ) => { const s = { id: segs.length + 1, name: 'Block ' + segs.length + ' St', key: 'block', fnode: a, tnode: b, path: [ P[ a ], P[ b ] ], kind: 'local', ...o }; segs.push( s ); return s; };
		const one = add( 1, 2 ); add( 2, 3 ); add( 3, 4 ); add( 4, 1 );
		const two = add( 5, 7 ); add( 7, 8 ); add( 8, 6 ); add( 6, 5 );
		const busy = add( 2, 5, { kind: 'major', wf: { sw } } ), quiet = add( 2, 5, { wf: { sw: 2 } } );
		quiet.path = [ P[2], [ LAT - 0.0015, LNG + 0.0035 ], P[5] ];
		[ one, two ].forEach( ( s ) => housesOn( houses, s, 4, [ -1 ] ) );
		const r = W.planLoops( bare( houses ), segs, { routes: 1, perHour: 40 } ), uses = ( s ) => r.walks.some( ( w ) => w.pieces.some( ( p ) => p.seg === s.id ) );
		return [ r.walks.length, uses( busy ), uses( quiet ) ];
	};
	assert.deepEqual( between( 0 ), [ 1, false, true ] );
	assert.deepEqual( between( 2 ).slice( 0, 2 ), [ 1, true ] );
} );

/* ------------------------------------------------------------------ school hours, and places of worship */

const SCHOOL = [ { wf: { schools: [ [ 'E', 100 ] ] } } ];
const at = ( date, from, to ) => ( { date, from: from * 60, to: to * 60 } );

test( 'with nothing stated, every weekday is a school day and every level has one wide drop-off and pick-up', () => {
	assert.equal( W.schoolDay( '2026-07-01' ), true, 'a day off nobody stated counts as a school day' );
	assert.equal( W.schoolDay( '2026-07-04' ), false, 'a Saturday' );
	[ 'x', '2026-02-30', '', null ].forEach( ( d ) => assert.equal( W.schoolDay( d ), false ) );
	const b = W.busyAt( SCHOOL, at( '2026-03-04', 14, 16 ) );
	assert.deepEqual( [ b.school.level, b.school.m, b.school.near, b.school.from, b.school.to, b.church ], [ 'E', 100, true, 840, 960, false ] );
	assert.equal( W.busyAt( SCHOOL, at( '2026-03-04', 10, 12 ) ).school, null );
	assert.equal( W.busyAt( SCHOOL, at( '2026-03-07', 14, 16 ) ).school, null );
	assert.deepEqual( Object.keys( W.BELLS ), [ 'E', 'M', 'H', 'O' ] );
} );

test( 'the business states its own school days: breaks, fixed days and the nth weekday of a month', () => {
	const S = load( { ZDH_WALK_RULES: { closed: [
		{ from: '07-01', to: '08-20' }, { from: '12-22', to: '01-02' }, { from: '2026-04-06', to: '2026-04-10' },
		{ date: '05-08', observed: 1 }, { date: '2026-10-13' }, { month: 1, nth: 3, weekday: 1 }, { month: 5, nth: -1, weekday: 1 }, { month: 11, nth: 4, weekday: 4, before: 1, after: 1 },
	] } } );
	const off = [ '2026-07-01', '2026-08-20', '2026-12-22', '2027-01-01', '2026-04-08', '2026-05-08', '2026-10-13', '2026-01-19', '2026-05-25', '2026-11-25', '2026-11-26', '2026-11-27' ];
	const on = [ '2026-06-30', '2026-08-21', '2026-12-21', '2027-01-04', '2027-04-07', '2026-05-07', '2027-10-13', '2026-01-20', '2026-05-18', '2026-11-24', '2026-11-30' ];
	off.forEach( ( d ) => assert.equal( S.schoolDay( d ), false, d + ' is a day off' ) );
	on.forEach( ( d ) => assert.equal( S.schoolDay( d ), true, d + ' is a school day' ) );
	assert.equal( S.schoolDay( '2027-05-07' ), false, '8 May 2027 is a Saturday: kept on the Friday' );
	assert.equal( S.schoolDay( '2033-05-09' ), false, '8 May 2033 is a Sunday: kept on the Monday' );
	assert.equal( S.schoolDay( '2027-05-10' ), true );
	assert.equal( S.busyAt( SCHOOL, at( '2026-12-23', 14, 16 ) ).school, null );
} );

test( 'a rule that cannot be read closes no school', () => {
	const S = load( { ZDH_WALK_RULES: { closed: [ null, 'summer', {}, { from: 'June', to: 'August' }, { month: 13, nth: 1, weekday: 1 }, { month: 3, nth: 9, weekday: 1 }, { date: '02-29' } ], hours: { E: 'all day' }, weekdays: 'most' } } );
	[ '2026-06-15', '2026-03-02', '2026-03-30', '2027-03-01' ].forEach( ( d ) => assert.equal( S.schoolDay( d ), true, d ) );
	assert.equal( S.busyAt( SCHOOL, at( '2026-03-04', 14, 16 ) ).school.from, 840 );
} );

test( 'the business states its own school hours by level, and the nearest school in the window is the one named', () => {
	const S = load( { ZDH_WALK_RULES: { hours: { E: [ [ 500, 530 ], [ 900, 930 ] ], H: [], O: [ [ 700, 600 ], [ 'a', 1 ] ] } } } );
	assert.equal( S.busyAt( SCHOOL, at( '2026-03-04', 14, 15 ) ).school, null );
	assert.equal( S.busyAt( SCHOOL, at( '2026-03-04', 15, 16 ) ).school.from, 900 );
	assert.equal( S.busyAt( [ { wf: { schools: [ [ 'H', 20 ] ] } } ], at( '2026-03-04', 6, 20 ) ).school, null, 'a level with no hours is never busy' );
	assert.equal( S.busyAt( [ { wf: { schools: [ [ 'O', 20 ] ] } } ], at( '2026-03-04', 6, 20 ) ).school, null, 'hours that end before they begin are not hours' );
	const two = [ { wf: { schools: [ [ 'M', 300 ], [ 'E', 90 ] ] } }, { wf: { schools: [ [ 'M', 40 ] ] } } ];
	assert.deepEqual( [ W.busyAt( two, at( '2026-03-04', 14, 16 ) ).school.level, W.busyAt( two, at( '2026-03-04', 14, 16 ) ).school.m ], [ 'M', 40 ] );
	assert.equal( W.busyAt( [ { wf: { schools: [ [ 'M', 300 ] ] } } ], at( '2026-03-04', 14, 16 ) ).school.near, false );
} );

test( 'an unknown level, a school past 400 m, no window or no facts: nothing, and no crash', () => {
	assert.equal( W.busyAt( [ { wf: { schools: [ [ 'X', 10 ], [ 'constructor', 10 ], [ 'E', 999 ], 'E', null ] } } ], at( '2026-03-04', 14, 16 ) ).school, null );
	assert.equal( W.busyAt( SCHOOL, null ).school, null );
	assert.equal( W.busyAt( SCHOOL, { date: 'soon', from: 1, to: 2 } ).school, null );
	assert.equal( W.busyAt( SCHOOL, at( '2026-03-04', 16, 14 ) ).school, null );
	assert.deepEqual( plain( W.busyAt( [ {} ], at( '2026-03-04', 14, 16 ) ) ), { school: null, church: false } );
	assert.deepEqual( plain( W.busyAt( undefined, at( '2026-03-04', 14, 16 ) ) ), { school: null, church: false } );
} );

test( 'a place of worship is busy in its own hours, Sunday morning unless the business says otherwise', () => {
	const by = [ { wf: { church: 60 } } ];
	assert.equal( W.busyAt( by, at( '2026-03-08', 9, 11 ) ).church, true );
	assert.equal( W.busyAt( by, at( '2026-03-07', 9, 11 ) ).church, false );
	assert.equal( W.busyAt( by, at( '2026-03-08', 14, 16 ) ).church, false );
	const S = load( { ZDH_WALK_RULES: { worship: [ { weekday: 5, from: 720, to: 840 } ] } } );
	assert.equal( S.busyAt( by, at( '2026-03-06', 12, 13 ) ).church, true );
	assert.equal( S.busyAt( by, at( '2026-03-08', 9, 11 ) ).church, false );
	assert.equal( load( { ZDH_WALK_RULES: { worship: [] } } ).busyAt( by, at( '2026-03-08', 9, 11 ) ).church, false );
} );

test( 'a time of day is written in the business\'s own way', () => {
	assert.equal( load( { zdzData: { locale: 'en-US' } } ).clock( 450 ), '7:30 AM' );
	assert.equal( load( { zdzData: { locale: 'en-GB' } } ).clock( 840 ), '14:00' );
	assert.match( load( { zdzData: { locale: 'not a locale' } } ).clock( 450 ), /^0?7:30/ );
	assert.equal( load( { zdzData: { locale: 'en-US' } } ).busyAt( SCHOOL, at( '2026-03-04', 14, 16 ) ).school.at, '2:00 PM' );
} );
