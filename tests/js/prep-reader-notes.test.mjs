/*
 * What the person is told about the reading of a job's notes (Prep, assets/js/reader-notes.js), and how the page hands it
 * over (assets/js/widget.js): the office's one line with Details, the one sentence anyone else gets, Debug's lines, and a
 * host's own error page said plainly. Run: node --test tests/js/prep-reader-notes.test.mjs
 * Both scripts are the ones that ship, over a small stand-in for the page.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const file = ( p ) => readFileSync( fileURLToPath( new URL( '../../zorderz-apps/apps/prep/' + p, import.meta.url ) ), 'utf8' );
const READER = file( 'assets/js/reader-notes.js' );
const WIDGET = file( 'assets/js/widget.js' );

const WORDS = { office: 'For the office', to_read: '%d to read', nothing: 'Nothing to read', details: 'Details (%d)', hide: 'Hide details', why: 'Why (Debug mode):', late: 'Too long (HTTP %d).', odd: 'Unreadable (HTTP %d).' };
const CHECK = 'The Ai was not shown all of 1 line of this note: Read it: lampp 12 x 24 <i>not markup</i>';
const HELD = [ '“lampp” is not a word Prep knows <b>not markup</b>' ];
const LABEL = 'Read by the Ai (example-large-1) in 12.3 s. Customer details were coded.';
const office = ( o ) => ( { via: 'router', label: LABEL, check: '', held: [], ...o } );
const cutter = ( o ) => ( { via: 'router', label: LABEL, ask_office: '', ...o } );

/** An element: its children, its text, its attributes, its listeners. Text is never parsed as markup here, and innerHTML is refused. */
class El {
	constructor( tag, cls = '', text = '' ) { Object.assign( this, { tag, className: cls, own: text, children: [], attrs: {}, on: {}, hidden: false, parent: null } ); }
	set innerHTML( v ) { throw new Error( 'markup was written: ' + v ); }
	get textContent() { return this.own + this.children.map( ( c ) => c.textContent ).join( '' ); }
	set textContent( v ) { this.own = String( v ); this.children = []; }
	take( c ) { if ( c.parent ) { c.parent.children.splice( c.parent.children.indexOf( c ), 1 ); } c.parent = this; return c; }
	appendChild( c ) { this.take( c ); this.children.push( c ); return c; }
	insertBefore( c, ref ) { this.take( c ); const i = this.children.indexOf( ref ); assert.notEqual( i, -1, 'put before something that is there' ); this.children.splice( i, 0, c ); return c; }
	setAttribute( k, v ) { this.attrs[ k ] = String( v ); }
	addEventListener( t, fn ) { ( this.on[ t ] ||= [] ).push( fn ); }
	press() { this.on.click.forEach( ( fn ) => fn( {} ) ); }
	all( cls ) { return this.children.flatMap( ( c ) => [ ...( c.className.split( ' ' ).includes( cls ) ? [ c ] : [] ), ...c.all( cls ) ] ); }
	querySelectorAll( s ) { return this.all( s.replace( /^\./, '' ) ); }
	querySelector( s ) { return this.querySelectorAll( s )[ 0 ] || null; }
	/** In sight: neither it nor anything it stands in is hidden. */
	get shown() { return ! this.hidden && ( ! this.parent || this.parent.shown ); }
}

function reader() {
	const win = { zprepWidgetData: { reader: WORDS }, document: { createElement: ( t ) => new El( t ) } };
	new Function( 'window', READER )( win );
	return win.ZPREPReader;
}
/** The review as the widget draws it: hints of its own, then the rows. */
function review( ...hints ) {
	const host = new El( 'div' );
	hints.forEach( ( h ) => host.appendChild( new El( 'p', 'zprep-w-hint zprep-w-adj-hint', h ) ) );
	host.appendChild( new El( 'div', 'zprep-w-m-grid', '3 rows' ) );
	return host;
}
const head = ( host ) => host.all( 'zprep-r-head' ).flatMap( ( h ) => h.children.map( ( c ) => c.textContent ) );

test( 'the office: one line and Details, and the rows under it', () => {
	const R = reader(), host = review( 'Adjustments were applied.' );
	R.draw( host, office( { check: CHECK, held: HELD } ), {} );
	assert.deepEqual( head( host ), [ 'For the office', '⚠ 1 to read', 'Details (2)' ] );
	assert.deepEqual( host.children.map( ( c ) => c.className ), [ 'zprep-r-office', 'zprep-w-m-grid' ], 'the line stands above the rows' );
	const check = host.all( 'zprep-r-check' )[ 0 ], more = host.all( 'zprep-r-more' )[ 0 ];
	assert.equal( check.textContent, '⚠ ' + CHECK, 'the whole sentence, drawn as text' );
	assert.equal( check.shown, false, 'closed: the lines of the note are not in sight' );
	assert.equal( host.all( 'zprep-w-adj-hint' )[ 0 ].shown, false, 'nor is what the review said above its rows' );
	assert.deepEqual( [ more.attrs[ 'aria-expanded' ], more.attrs[ 'aria-controls' ], host.all( 'zprep-r-body' )[ 0 ].id, more.type ], [ 'false', 'zprep-r-body', 'zprep-r-body', 'button' ] );
	more.press();
	assert.deepEqual( [ check.shown, more.textContent, more.attrs[ 'aria-expanded' ] ], [ true, 'Hide details', 'true' ] );
	more.press();
	assert.deepEqual( [ check.shown, more.textContent, more.attrs[ 'aria-expanded' ] ], [ false, 'Details (2)', 'false' ] );
	assert.equal( host.all( 'zprep-r-why' ).length + host.all( 'zprep-r-by' ).length, 0, 'Debug is off' );
} );

test( 'a redraw keeps Details as it was, with one press', () => {
	const R = reader(), first = review();
	R.draw( first, office( { check: CHECK } ), {} );
	first.all( 'zprep-r-more' )[ 0 ].press();
	const again = review();
	R.draw( again, office( { check: CHECK } ), {} );
	assert.equal( again.all( 'zprep-r-check' )[ 0 ].shown, true );
	assert.equal( again.all( 'zprep-r-more' )[ 0 ].on.click.length, 1 );
	again.all( 'zprep-r-more' )[ 0 ].press();
	assert.equal( again.all( 'zprep-r-check' )[ 0 ].shown, false );
} );

test( 'nothing to read: the line says so, and with no note at all there is no line', () => {
	const R = reader(), host = review( 'Adjustments were applied.' ), bare = review();
	R.draw( host, office(), {} );
	assert.deepEqual( head( host ), [ 'For the office', 'Nothing to read', 'Details (1)' ] );
	R.draw( bare, office(), {} );
	assert.deepEqual( bare.children.map( ( c ) => c.className ), [ 'zprep-w-m-grid' ] );
	R.draw( bare, null, { debug: true } );
	R.draw( new El( 'div' ), office( { check: CHECK } ), {} );
	assert.equal( bare.children.length, 1, 'no answer about the read: the rows alone' );
} );

test( 'no rows at all: what was not read is said above that', () => {
	const R = reader(), none = () => { const h = new El( 'div' ); h.appendChild( new El( 'p', 'zprep-w-hint', 'No measurements found in the note.' ) ); return h; };
	const mine = none(), theirs = none();
	R.draw( mine, office( { check: CHECK } ), {} );
	R.draw( theirs, cutter( { ask_office: 'Ask the office.' } ), {} );
	assert.deepEqual( [ mine, theirs ].map( ( h ) => h.children.map( ( c ) => c.className ) ), [ [ 'zprep-r-office', 'zprep-w-hint' ], [ 'zprep-r-ask', 'zprep-w-hint' ] ] );
} );

test( 'anyone else: the rows, and one sentence when there is something to ask', () => {
	const R = reader(), host = review( 'Adjustments were applied.' ), quiet = review();
	R.draw( host, cutter( { ask_office: 'Ask the office <b>first</b>.' } ), {} );
	assert.deepEqual( host.children.map( ( c ) => c.className ), [ 'zprep-w-hint zprep-w-adj-hint', 'zprep-r-ask', 'zprep-w-m-grid' ] );
	assert.equal( host.all( 'zprep-r-ask' )[ 0 ].textContent, '⚠ Ask the office <b>first</b>.' );
	assert.equal( host.all( 'zprep-r-office' ).length, 0 );
	R.draw( quiet, cutter(), { debug: true } );
	assert.deepEqual( quiet.children.map( ( c ) => c.className ), [ 'zprep-w-hint zprep-r-by', 'zprep-w-m-grid' ], 'Debug still says who read it' );
} );

test( 'Debug: who read the notes, and for the office why each line was held', () => {
	const R = reader(), host = review();
	R.draw( host, office( { check: CHECK, held: [ ...HELD, 'it names a town' ] } ), { debug: true } );
	assert.equal( host.all( 'zprep-r-by' )[ 0 ].textContent, LABEL );
	assert.equal( host.all( 'zprep-r-by' )[ 0 ].shown, true );
	const why = host.all( 'zprep-r-why' )[ 0 ];
	assert.equal( why.textContent, 'Why (Debug mode): 1. ' + HELD[ 0 ] + ' ◆ 2. it names a town' );
	assert.equal( why.shown, false, 'under Details, with the lines it is about' );
	assert.deepEqual( head( host ).slice( 2 ), [ 'Details (1)' ], 'the reasons belong to the one note' );
	const older = review();
	R.draw( older, office( { check: CHECK, held: undefined } ), { debug: true } );
	assert.equal( older.all( 'zprep-r-why' ).length, 0 );
} );

test( 'a form gets the same news as one sentence', () => {
	const R = reader();
	assert.deepEqual( [ R.said( office( { check: 'x' } ) ), R.said( cutter( { ask_office: 'y' } ) ), R.said( office() ), R.said( null ) ], [ '⚠ x', '⚠ y', '', '' ] );
} );

test( 'a reply that is not JSON is a failure with a reason', async () => {
	const R = reader(), reply = ( status, body ) => R.json( { status, text: () => Promise.resolve( body ) } );
	assert.deepEqual( await reply( 200, '{"success":true,"data":{"ok":1}}' ), { success: true, data: { ok: 1 } } );
	for ( const [ status, body, said ] of [ [ 504, '<html>Gateway Time-out</html>', 'Too long (HTTP 504).' ], [ 200, '', 'Too long (HTTP 200).' ], [ 500, '<p>critical error', 'Unreadable (HTTP 500).' ] ] ) {
		assert.deepEqual( await reply( status, body ), { success: false, data: { http_status: status, message: said } } );
	}
} );

/* ── the page's own script ──────────────────────────────────────────────── */

/** One function of widget.js, cut at the first closing brace where it is whole. */
function lift( name ) {
	const at = new RegExp( 'function ' + name + '\\s*\\(' ).exec( WIDGET );
	assert.ok( at, 'widget.js has a function ' + name );
	for ( let j = WIDGET.indexOf( '}', at.index ); j !== -1; j = WIDGET.indexOf( '}', j + 1 ) ) {
		const cut = WIDGET.slice( at.index, j + 1 );
		try { new Function( cut ); return cut; } catch { /* not whole yet */ }
	}
	throw new Error( name + ' never closes' );
}
/** Some of the page's functions over a page where every other name is a call that is written down. */
function widget( names, own ) {
	const calls = [];
	const scope = new Proxy( own, {
		has: ( t, k ) => typeof k === 'string' && ! [ 'Object', 'Array', 'Number', 'String', 'JSON', 'Math', 'Date', 'isNaN', 'parseInt', 'undefined', 'Promise', 'RegExp' ].includes( k ),
		get: ( t, k ) => ( k === Symbol.unscopables ? undefined : k in t ? t[ k ] : ( ...a ) => { calls.push( [ k, ...a ] ); return ''; } )
	} );
	const run = new Function( 'scope', 'with ( scope ) { ' + names.map( lift ).join( '\n' ) + '\nreturn { ' + names.join( ', ' ) + ' }; }' )( scope );
	return { run, calls, called: ( n ) => calls.filter( ( c ) => c[ 0 ] === n ) };
}
const settle = () => new Promise( ( r ) => setImmediate( r ) );

test( 'the page hands over what the server said about the read, and an old plan goes', async () => {
	const drawn = [], state = { measurements: [], plan: { old: 1 }, debug: false, remake: null, customer: {} };
	const place = { innerHTML: '', disabled: false, style: {}, textContent: '' };
	const w = widget( [ 'startParse', 'renderMeasurementsEditor', 'drawReaderNotes', 'prepareEditableRows', 'esc', 'fmtIn' ], {
		state, turn: 1, nextTurn: () => 1, colorChoice: () => ( { color: '' } ), $: () => place, setTimeout: ( fn ) => fn(), Date, kindLabel: String, window: { ZPREPReader: { draw: ( ...a ) => drawn.push( a ) } },
		document: { querySelector: () => null, createElement: () => ( { set textContent( v ) { this.innerHTML = String( v ); } } ) },
		post: () => Promise.resolve( { success: true, data: { lead_id: 7, ai: { check: 'x' }, parsed: { measurements: [ { kind: 'lamp', qty: 2, width_in: 12, height_in: 24, color: 'black' } ] } } } )
	} );
	w.run.startParse();
	await settle();
	assert.deepEqual( state.ai, { check: 'x' } );
	assert.equal( state.plan, null );
	assert.deepEqual( drawn, [ [ place, { check: 'x' }, { debug: false } ] ] );
	assert.match( place.innerHTML, /zprep-w-m-grid/ );
	state.measurements = [];
	w.run.renderMeasurementsEditor();
	assert.equal( drawn.length, 2, 'with no row found it matters most' );
	state.remake = { remake_id: 4 };
	w.run.renderMeasurementsEditor();
	assert.equal( drawn.length, 2, 'a remake\'s rows were read by nobody' );
} );

test( 'ticking Debug redraws the review, and makes a plan again only when there is one', () => {
	const box = { checked: false, addEventListener( t, fn ) { this.fn = fn; } };
	const state = { debug: false, measurements: [ {} ], plan: null };
	const other = { addEventListener() {}, style: {}, querySelectorAll: () => [] };
	const w = widget( [ 'init' ], {
		state, initialized: false, $: ( id ) => ( id === 'zprep-w-debug-check' ? box : other ), isShopJob: () => false,
		window: { location: { search: '' }, addEventListener() {} }, document: { querySelector: () => ( {} ), querySelectorAll: () => [], addEventListener() {} }
	} );
	w.run.init();
	box.fn( { target: { checked: true } } );
	assert.deepEqual( [ state.debug, w.called( 'renderMeasurementsEditor' ).length, w.called( 'computeCuts' ).length ], [ true, 1, 0 ] );
	state.plan = {};
	box.fn( { target: { checked: false } } );
	assert.deepEqual( [ state.debug, w.called( 'renderMeasurementsEditor' ).length, w.called( 'computeCuts' ).length ], [ false, 2, 1 ] );
} );

test( 'every request of the page reads its reply the plain way', async () => {
	const asked = [];
	const w = widget( [ 'post' ], {
		FormData: class { constructor() { this.f = {}; } append( k, v ) { this.f[ k ] = v; } }, zprepWidgetData: { nonce: 'n', ajaxurl: '/a' },
		fetch: ( url, o ) => { asked.push( [ url, o.body.f ] ); return Promise.resolve( 'reply' ); }, window: { ZPREPReader: { json: ( r ) => 'read ' + r } }
	} );
	assert.equal( await w.run.post( 'zprep_parse_measurements', { customer: { name: 'x' }, lead_id: 7 } ), 'read reply' );
	assert.deepEqual( asked, [ [ '/a', { action: 'zprep_parse_measurements', nonce: 'n', customer: '{"name":"x"}', lead_id: 7 } ] ] );
} );
