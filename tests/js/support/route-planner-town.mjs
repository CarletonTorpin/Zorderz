/**
 * A made-up town for the Route Planner's own scripts: neighbourhoods of four streets and five cross streets, the answers the
 * site gives about them, and the app on a page. Nothing here is a real place.
 */
import { page as miniPage, settle, read } from './mini-dom.mjs';
import vm from 'node:vm';

const APPS = 'zorderz-apps/apps/';
const M_LAT = 1 / 110540;
const LAT = 40, LNG = -100;
const lngM = 1 / ( 111320 * Math.cos( LAT * Math.PI / 180 ) );
const STREETS = [ 'Example Ln', 'Quiet Way', 'Alder Ct', 'Model Rd' ];

/** walks.js and plan.js on an empty window: no page, no map, no network. */
export function planner( more = {} ) {
	const w = { ...more };
	w.window = w;
	vm.createContext( w );
	vm.runInContext( read( APPS + 'doorhangers/assets/walks.js' ), w );
	vm.runInContext( read( APPS + 'route-planner/assets/plan.js' ), w );
	return { P: w.ZRP_PLAN, W: w.ZDH_WALKS, window: w };
}

/**
 * One neighbourhood as POST plan/area answers it, the n-th to the north. o.houses: how many on each side of a block (4);
 * o.kind: { 'quiet way': 'private' } a street's kind of road; o.wf: { 'quiet way': { schools: [ [ 'E', 90 ] ] } } what the map
 * knows of it; o.gates, o.hung, o.tags: as the site sends them; o.zip.
 */
export function hood( n = 0, o = {} ) {
	const segments = [], houses = [], lat0 = LAT + n * 0.02, zip = o.zip || '12345', corner = ( x, y ) => 1000 * ( n + 1 ) + y * 10 + x;
	const at = ( x, y ) => [ +( lat0 + y * 90 * M_LAT ).toFixed( 6 ), +( LNG + x * 110 * lngM ).toFixed( 6 ) ];
	let id = 100 * ( n + 1 );
	const add = ( name, a, b ) => {
		const key = name.toLowerCase(), s = { id: ++id, name, key, fnode: corner( ...a ), tnode: corner( ...b ), path: [ at( ...a ), at( ...b ) ], kind: ( o.kind || {} )[ key ] || 'local', busy: 0 };
		if ( ( o.wf || {} )[ key ] ) { s.wf = o.wf[ key ]; }
		segments.push( s );
		return s;
	};
	const each = o.houses || 4;
	for ( let y = 0; y < 4; y++ ) {
		for ( let x = 0; x < 4; x++ ) {
			const s = add( STREETS[ y ], [ x, y ], [ x + 1, y ] );
			for ( const side of [ 1, -1 ] ) {
				for ( let i = 1; i <= each; i++ ) {
					const number = 100 * ( x + 1 ) + i * 2 + ( side > 0 ? 0 : 1 );
					houses.push( { k: n + ':' + s.key + ':' + number, lat: +( s.path[ 0 ][ 0 ] + side * 15 * M_LAT ).toFixed( 7 ), lng: +( s.path[ 0 ][ 1 ] + ( 110 * i / ( each + 1 ) ) * lngM ).toFixed( 7 ), seg: s.id, street: STREETS[ y ], street_key: s.key, zip, city: 'Northtown', number: String( number ) } );
				}
			}
		}
	}
	for ( let x = 0; x < 5; x++ ) { for ( let y = 0; y < 3; y++ ) { add( 'ABCDE'[ x ] + ' St', [ x, y ], [ x, y + 1 ] ); } }
	return { ok: true, holder: true, houses, segments, gates: o.gates || {}, streets: STREETS, counts: {}, truncated: false, tags: o.tags || {}, hung: o.hung || [], notes: [], wx: { status: 'ok' }, row: o.row || row( n ) };
}

/**
 * A neighbourhood with, south of it, two pockets of three streets each, `apart` metres from one another along a busy road that
 * nobody walks down: about an hour's houses in each. o.kind: the kind of the second one's streets; o.gates.
 */
export function pockets( apart = 400, o = {} ) {
	const main = hood( 0.5 ), segments = main.segments, houses = main.houses, at = ( x, y ) => [ +( LAT + y * M_LAT ).toFixed( 6 ), +( LNG + x * lngM ).toFixed( 6 ) ];
	let id = 900, corner = 9000;
	const seg = ( a, b, name, kind, from, to ) => { const s = { id: ++id, name, key: name.toLowerCase(), fnode: from, tnode: to, path: [ at( ...a ), at( ...b ) ], kind, busy: 'major' === kind ? 1 : 0 }; segments.push( s ); return s; };
	const pocket = ( x, names, kind ) => {
		const c = [ ++corner, ++corner, ++corner ], p = [ [ x, 0 ], [ x + 120, 150 ], [ x, 300 ] ];
		[ 0, 1, 2 ].forEach( ( i ) => {
			const a = p[ i ], b = p[ ( i + 1 ) % 3 ], s = seg( a, b, names[ i ], kind, c[ i ], c[ ( i + 1 ) % 3 ] ), len = Math.hypot( b[ 0 ] - a[ 0 ], b[ 1 ] - a[ 1 ] );
			for ( let j = 1; j <= 13; j++ ) {
				const t = j / 14, side = j % 2 ? 1 : -1;
				const [ lat, lng ] = at( a[ 0 ] + ( b[ 0 ] - a[ 0 ] ) * t - side * 15 * ( b[ 1 ] - a[ 1 ] ) / len, a[ 1 ] + ( b[ 1 ] - a[ 1 ] ) * t + side * 15 * ( b[ 0 ] - a[ 0 ] ) / len );
				houses.push( { k: s.key + ':' + j, lat, lng, seg: s.id, street: names[ i ], street_key: s.key, zip: '12345', city: 'Northtown', number: String( j ) } );
			}
		} );
		return c[ 0 ];
	};
	const a = pocket( 0, [ 'Example Cir', 'Quiet Cir', 'Alder Cir' ], 'local' ), b = pocket( apart, [ 'Example Pl', 'Quiet Pl', 'Alder Pl' ], o.kind || 'local' );
	seg( [ 0, 0 ], [ apart, 0 ], 'Sample Pkwy', 'major', a, b );
	return { ...main, houses, segments, gates: o.gates || {} };
}

/** The ranker's row for that neighbourhood. */
export function row( n, more = {} ) {
	const lat = LAT + n * 0.02;
	return Object.assign( { name: 'Northtown ' + ( n + 1 ), lat, lon: LNG, score: 90 - n * 10, homes: 300 + n, customers: 0, reason: 'Mostly owners, few customers yet.', streets: STREETS, wx: 'c',
		envelope: { xmin: LNG - 0.001, ymin: +( lat - 0.001 ).toFixed( 6 ), xmax: LNG + 0.006, ymax: +( lat + 0.004 ).toFixed( 6 ) }, ingredients: { owners: { value: 80 - n } } }, more );
}

export const WX = { status: 'ok', date: '2027-03-11', window: '10-12', rain_pct: 5, rain_in: 0, wind_mph: 6, gust_mph: 9, gusty: false, reasons: [], warnings: [] };

/** What the site answers when the app starts. today: 10 March 2027, a Wednesday, at 18:00. */
export function boot( more = {}, plan = {} ) {
	return Object.assign( {
		vocab: [], pending: [], retracted: [], drives: [], audio: [], readback: 0, snap: 1, record: 0, reads: 0, codes: 0, invoice_codes: 0,
		plan: Object.assign( { rank: 1, houses: 1, send: 1, rehang: 90, limits: { rain_pct: 30, rain_in: 0.1, wind_mph: 15, gust_mph: 25, gust_flag: 1.5 }, per_hour: 40, today: '2027-03-10', day_secs: 18 * 3600,
			choices: { hours: [ 1, 1.5, 2, 3, 4 ], start: [ 8, 9, 10, 11, 12, 13, 14, 15, 16 ] }, check_secs: 600, people: [], negative: [], max: { streets: 12, houses: 400, count: 5, hours: 4 },
			rank_for: { products: [ { slug: 'mailboxes', label: 'Mailboxes', charts: true }, { slug: 'storm_lamps', label: 'Storm lamps', charts: true } ], wishes: [ { key: 'owners', label: 'Homeowners' }, { key: 'older_homes', label: 'Older homes' } ] } }, plan ),
	}, more );
}

/** The site's reading of a sentence (ZRP_Hang::answer's `plan`), whole unless changed. */
export function reading( more = {} ) {
	return { ok: true, route: 'plan', plan: Object.assign( { area: 'Northtown', count: 2, date: '2027-03-13', start: 9, hours: null, for: '', product: '', wishes: [], later: [], go: true, hold: '', asks: [], where_note: '', near_ok: false, day_open: false, ask_who: false,
		chips: [ { k: 'count', text: '2 routes' }, { k: 'area', text: 'Northtown' }, { k: 'date', text: 'Sat, Mar 13' }, { k: 'start', text: 'from 9 am' } ], unread: [], unread_more: 0, notes: [] }, more ) };
}

/**
 * The app on a page, with a site that answers. answers: 'POST plan' => a value, a function ( body, how often asked ) or an Error (it
 * never arrives); { http, json, head } for a refusal. config: ZRP_CONFIG; win: more window properties; hoods: how many
 * neighbourhoods the ranker ranks, and o for hood().
 */
export async function app( { answers = {}, config = {}, win = {}, start = boot(), hoods = 3, town = {}, open = null, now } = {} ) {
	const asked = [], opened = [], times = {}, at = Date.UTC( 2027, 2, 10, 18 );
	const site = Object.assign( {
		'GET boot': start,
		'POST plan': ( q ) => ( { ok: true, request: { ...q, kind: 'place', window: q.start + '-' + ( q.start + q.hours ), point: null, place: '' }, rows: Array.from( { length: hoods }, ( x, n ) => row( n ) ), forecasts: { c: WX }, forecast: WX, ingredients: {}, notes: [], read_as: [],
			ranked: [ 'Ranked for any product by homeowners and older homes (most first).' ], data_as_of: '', rehang_days: 90, per_hour: 40, limits: start.plan ? start.plan.limits : {} } ),
		'POST plan/area': ( q ) => { const n = Math.round( ( ( q.envelope.ymin + 0.001 ) - LAT ) / 0.02 ); return JSON.parse( JSON.stringify( hood( n, town[ n ] || {} ) ) ); },
		'POST plan/send': ( q ) => ( { ok: true, token: 'tok-' + ( times[ 'POST plan/send' ] || 1 ), summary: { name: q.streets.join( ' / ' ), houses: q.walks.reduce( ( n, w ) => n + w.length, 0 ), streets: q.streets, for: { is_you: ! q.for, name: q.for }, due_by: q.date, due_text: q.date, hours_text: q.hours, walks: q.walks.length, lookup: [] } } ),
		'POST plan/create': () => ( { success: true, id: 41, logged: 1, message: 'Route #41 is planned in Doorhangers.' } ),
		'GET plan/sends': { sends: [], planned: [] },
	}, answers );
	const REST = 'https://app.example.com/wp-json/zorderz/v1/route-planner/';
	const p = miniPage( { now: now || at, html: '<div id="zrp-app"></div>', globals: Object.assign( {
		ZRP_CONFIG: Object.assign( { rest: REST, nonce: 'n1', ajax: '', userId: 8, map: '', leafletImages: '', pace: {}, perHour: 40 }, config ),
		Bridge: { loadApp( id, options ) { opened.push( JSON.parse( JSON.stringify( { id, options } ) ) ); } },
		Math: Object.create( Math, { random: { value: () => 0 } } ),
		fetch: async ( url, init = {} ) => {
			const key = ( init.method || 'GET' ) + ' ' + url.replace( REST, '' ), sent = init.body ? JSON.parse( init.body ) : undefined;
			times[ key ] = ( times[ key ] || 0 ) + 1;
			asked.push( { key, body: sent } );
			let a = site[ key ];
			if ( 'function' === typeof a ) { a = await a( sent, times[ key ] ); }
			if ( a instanceof Error ) { throw a; }
			const r = a && a.http ? a : { http: 200, json: undefined === a ? {} : a };
			return { ok: r.http < 400, status: r.http, headers: { get: ( h ) => ( r.head || {} )[ h ] || '' }, text: async () => JSON.stringify( r.json ), json: async () => { if ( undefined === r.json ) { throw new Error( 'not JSON' ); } return JSON.parse( JSON.stringify( r.json ) ); } };
		},
	}, win ) } );
	if ( open ) { p.win.__early = open; }
	[ 'doorhangers/assets/walks.js', 'route-planner/assets/plan.js', 'route-planner/assets/marketing.js', 'route-planner/assets/app.js' ].forEach( ( f ) => p.run( APPS + f ) );
	await settle();
	const root = p.doc.getElementById( 'zrp-app' );
	return Object.assign( p, {
		root, asked, opened, site, times,
		/** Everything a person reads now. */
		words: () => root.seen,
		bodies: ( key ) => asked.filter( ( a ) => a.key === key ).map( ( a ) => a.body ),
		count: ( key ) => asked.filter( ( a ) => a.key === key ).length,
		see: ( sel ) => root.querySelector( sel ),
		all: ( sel ) => root.querySelectorAll( sel ),
		button: ( words ) => root.querySelectorAll( 'button' ).filter( ( b ) => ! b.closest( '[hidden]' ) ).find( ( b ) => b.textContent.trim() === words ),
		async press( words ) { const b = this.button( words ); if ( ! b ) { throw new Error( 'no button says "' + words + '": ' + root.querySelectorAll( 'button' ).map( ( x ) => x.textContent.trim() ).join( ' | ' ) ); } b.click(); if ( 'submit' === b.getAttribute( 'type' ) ) { this.submit( b.closest( 'form' ) ); } await settle(); },
		submit: ( form ) => form.dispatchEvent( new p.win.CustomEvent( 'submit', { bubbles: true, cancelable: true } ) ),
		async launch( options ) { p.doc.dispatchEvent( new p.win.CustomEvent( 'zdz_app_launch', { detail: { appId: 'route-planner', options } } ) ); await settle(); },
		async say( text ) { const el = root.querySelector( '#zrp-say' ); el.value = text; root.querySelector( '#zrp-say-go' ).click(); await settle(); },
		settle,
	} );
}
