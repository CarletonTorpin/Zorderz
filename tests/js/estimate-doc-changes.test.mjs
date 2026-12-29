/*
 * What a document's own screen asks and shows about changes (assets/js/doc-changes.js): the size of each extra piece, the
 * saved changes, those made in the billing system itself, and "Tell the CRM again".
 * Run: node --test tests/js/estimate-doc-changes.test.mjs
 * The page's own script is loaded as it ships, over a small stand-in for the page.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const read = ( f ) => readFileSync( fileURLToPath( new URL( '../../zorderz-apps/apps/estimate/assets/js/' + f, import.meta.url ) ), 'utf8' );

class El {
	constructor( tag ) {
		const cls = new Set();
		Object.assign( this, { tag, children: [], attrs: {}, on: {}, own: '', value: '', disabled: false, checked: false, focused: 0 } );
		this.classList = { add: ( c ) => cls.add( c ), remove: ( c ) => cls.delete( c ), contains: ( c ) => cls.has( c ) };
	}
	set innerHTML( v ) { this.children = []; this.own = ''; }
	set textContent( v ) { this.own = String( v ); }
	get textContent() { return this.own; }
	appendChild( c ) { this.children.push( c ); return c; }
	setAttribute( k, v ) { this.attrs[ k ] = String( v ); }
	addEventListener( t, fn ) { ( this.on[ t ] ||= [] ).push( fn ); }
	fire( t ) { ( this.on[ t ] || [] ).forEach( ( fn ) => fn( { type: t } ) ); }
	focus() { this.focused++; }
	/** Every element below this one, itself first. */
	all() { return [ this, ...this.children.flatMap( ( c ) => c.all() ) ]; }
	words() { return this.all().map( ( e ) => e.own ).filter( Boolean ); }
	inputs() { return this.all().filter( ( e ) => e.tag === 'input' && e.type === 'text' ); }
	tick() { return this.all().find( ( e ) => e.type === 'checkbox' ); }
}

function kit( answer ) {
	const posted = [];
	const h = ( tag, cls, text ) => { const e = new El( tag ); e.cls = cls; if ( text !== undefined ) { e.textContent = text; } return e; };
	return {
		posted, h,
		btn: ( label, cls, fn ) => { const b = h( 'button', cls, label ); b.press = fn; return b; },
		note: ( parent, text ) => parent.appendChild( h( 'div', 'zest-note', text ) ),
		post: ( action, data ) => { posted.push( [ action, data ] ); return Promise.resolve( answer ); },
		errText: ( res, or ) => ( res && res.data && res.data.message ) || or
	};
}
const load = () => { const win = {}; new Function( 'window', read( 'doc-changes.js' ) )( win ); return win.ZESTDocChanges; };
const settle = () => new Promise( ( r ) => setImmediate( r ) );

const LINES = [ { name: 'Location', qty: 1, piece: '' }, { name: 'Widget', qty: 5, piece: 'widget' }, { name: 'Gadget', qty: 2, piece: 'gadget' } ];
const qty = ( line, to ) => ( { type: 'qty', line, to: String( to ) } );
/** The question these changes raise: { box, ask } (ask null when there is none). */
function question( changes, doc = {} ) {
	const t = kit(), box = t.h( 'div' );
	return { box, ask: load().sizes( box, { lines: LINES, size_limits: [ 1, 240 ], ...doc }, changes, t ) };
}
const type = ( box, ...v ) => box.inputs().forEach( ( i, n ) => { i.value = v[ n ] ?? ''; } );

test( 'only a raised count of a piece asks for a size', () => {
	for ( const none of [ [ qty( 0, 3 ) ], [ qty( 1, 4 ) ], [ qty( 1, 5 ) ], [ qty( 1, 6 ), { type: 'remove', line: 1 } ], [ { type: 'rate', line: 1, to: '9' } ], [] ] ) {
		const { box, ask } = question( none );
		assert.equal( ask, null );
		assert.equal( box.children.length, 0 );
	}
	const { box } = question( [ qty( 2, 3 ), qty( 1, 7 ) ] );
	assert.deepEqual( box.children.map( ( c ) => c.children[ 0 ].own ), [ 'Line 2 (Widget): 5 to 7. What sizes are the 2 extra ones?', 'Line 3 (Gadget): 2 to 3. What size is the extra one?' ], 'in the order of the lines' );
	assert.equal( question( [ qty( 1, 6 ) ], { lines: LINES.map( ( l ) => ( { ...l, piece: '' } ) ) } ).ask, null, 'nobody says what a piece is: nothing is asked' );
} );

test( 'a size for each extra piece, an empty row being the same as the one above', () => {
	const { box, ask } = question( [ qty( 1, 8 ) ] );
	assert.equal( box.inputs().length, 6 );
	type( box, '20', ' 10,5 ', '', '', '30.25', '40' );
	assert.deepEqual( ask(), { sizes: { 1: { sizes: [ [ '20', '10.5' ], [ '20', '10.5' ], [ '30.25', '40' ] ] } } } );
	assert.deepEqual( box.inputs().map( ( i ) => i.attrs[ 'aria-label' ] ).slice( 0, 3 ), [ 'Width in inches, extra piece 1, line 2', 'Height in inches, extra piece 1, line 2', 'Width in inches, extra piece 2, line 2' ] );
} );

test( 'a size that cannot be read is said, marked, and nothing is given', () => {
	for ( const [ typed, at ] of [ [ [ '', '' ], 0 ], [ [ '20', '' ], 1 ], [ [ '0.5', '10' ], 0 ], [ [ '20', '241' ], 1 ], [ [ '20x10', '10' ], 0 ], [ [ '20.125', '10' ], 0 ], [ [ '-3', '10' ], 0 ] ] ) {
		const { box, ask } = question( [ qty( 1, 6 ) ] );
		type( box, ...typed );
		assert.deepEqual( ask(), { error: 'Line 2: give the size in inches, from 1 to 240, or tick "Not measured yet".' }, typed.join( ' x ' ) );
		assert.deepEqual( box.inputs().map( ( i ) => i.classList.contains( 'is-bad' ) ), [ at === 0, at === 1 ] );
		assert.equal( box.inputs()[ at ].focused, 1 );
		assert.ok( box.children[ 0 ].words().includes( ask().error ), 'said beside the size' );
		box.inputs()[ at ].fire( 'input' );
		assert.equal( box.inputs()[ at ].classList.contains( 'is-bad' ), false, 'typing again takes the mark off' );
	}
	const own = question( [ qty( 1, 6 ) ], { size_limits: [ 4, 60 ] } );
	type( own.box, '3', '8' );
	assert.match( own.ask().error, /from 4 to 60/, 'a business has its own smallest and largest' );
	const two = question( [ qty( 1, 6 ), qty( 2, 3 ) ] );
	type( two.box, 'x', 'x', 'x', 'x' );
	assert.match( two.ask().error, /^Line 2:/, 'one fault at a time' );
	assert.equal( two.box.inputs().filter( ( i ) => i.classList.contains( 'is-bad' ) ).length, 1 );
	type( two.box, '4', '4', 'x', '4' );
	assert.match( two.ask().error, /^Line 3:/ );
	assert.ok( ! two.box.children[ 0 ].words().some( ( w ) => w.startsWith( 'Line 2: give' ) ), 'and it goes once it is put right' );
} );

test( 'not measured yet is an answer', () => {
	const { box, ask } = question( [ qty( 1, 6 ), qty( 2, 3 ) ] );
	const tick = box.children[ 0 ].tick();
	tick.checked = true;
	tick.fire( 'change' );
	assert.deepEqual( box.inputs().map( ( i ) => i.disabled ), [ true, true, false, false ] );
	type( box, '', '', '4', '4' );
	assert.deepEqual( ask(), { sizes: { 1: { skip: true }, 2: { sizes: [ [ '4', '4' ] ] } } } );
} );

test( 'many at once: one size for all, and past the most the server takes only "not measured yet"', () => {
	const many = question( [ qty( 1, 12 ) ] );
	assert.equal( many.box.inputs().length, 2 );
	assert.ok( many.box.words().some( ( w ) => w.startsWith( 'One size for all 7' ) ) );
	type( many.box, '20', '10' );
	assert.equal( many.ask().sizes[ 1 ].sizes.length, 7 );
	const far = question( [ qty( 1, 56 ) ] );
	assert.deepEqual( [ far.box.tick().checked, far.box.tick().disabled, far.ask() ], [ true, true, { sizes: { 1: { skip: true } } } ] );
} );

const HIST = [
	{ save: 'b2', when: 'Jan 6, 2026 9:00 am', who: 'Alex Example (AB)', what: 'Line 3 (Gadget): price changed', reason: '', crm: 'On the CRM lead.', sizes: '' },
	{ save: 'b2', when: 'Jan 6, 2026 9:00 am', who: 'Alex Example (AB)', what: 'Line 2 (Widget): quantity 5 to 6', reason: '', crm: 'On the CRM lead.', sizes: '' },
	{ save: 'a1', when: 'Jan 5, 2026 9:00 am', who: 'Alex Example (AB)', what: 'Line 1: name reworded', reason: 'Typed wrong', crm: '', sizes: 'Not measured yet.' }
];
function shown( d, answer ) {
	const t = kit( answer ), box = t.h( 'div' );
	load().draw( box, { kind: 'estimate', id: '501', ...d }, t );
	return { t, box, words: () => box.words() };
}

test( 'changes saved together are one, in the order they stand on the document', () => {
	assert.deepEqual( shown( { history: HIST } ).words(), [
		'Changes',
		'Jan 6, 2026 9:00 am - Alex Example (AB)', 'Line 2 (Widget): quantity 5 to 6', 'Line 3 (Gadget): price changed', 'On the CRM lead.',
		'Jan 5, 2026 9:00 am - Alex Example (AB)', 'Line 1: name reworded', 'Why: Typed wrong', 'Not measured yet.'
	] );
	assert.deepEqual( shown( { history: HIST.map( ( x ) => ( { ...x, save: undefined } ) ) } ).box.children[ 0 ].children.length, 4, 'rows that name no save stand alone' );
	assert.deepEqual( shown( {} ).words(), [], 'nothing changed: nothing is drawn' );
	assert.deepEqual( shown( { history: [], outside: null, untold: 0 } ).words(), [] );
} );

test( 'changes made in the billing system itself have their own heading, the newest first', () => {
	const outside = { state: 'held', entries: [
		{ when: 'Jan 5, 2026 9:15 am', what: [ 'Widget: quantity changed from 5 to 6' ], told: true, say: 'On the CRM lead.' },
		{ when: 'Jan 6, 2026 9:15 am', what: [ 'Added: Gadget (quantity 1)', 'Fitting: its price changed' ], told: false, say: 'Kept here.' }
	] };
	const { words } = shown( { history: HIST.slice( 2 ), outside } );
	assert.deepEqual( words().slice( 0, 1 ), [ 'Changes made in the app' ] );
	assert.deepEqual( words().slice( -8 ), [
		'Changes made in the billing system itself',
		'Noticed Jan 6, 2026 9:15 am', 'Added: Gadget (quantity 1)', 'Fitting: its price changed', 'Kept here.',
		'Noticed Jan 5, 2026 9:15 am', 'Widget: quantity changed from 5 to 6', 'On the CRM lead.'
	] );
} );

test( '"Tell the CRM again" is there only when the CRM lacks something, and says what came of it', async () => {
	assert.ok( ! shown( { history: HIST, untold: 0 } ).words().includes( 'Tell the CRM again' ) );
	const s = shown( { history: HIST, untold: 2 }, { success: true, data: { message: 'The CRM has it now.', untold: 0, history: HIST.slice( 0, 2 ), outside: null } } );
	assert.ok( s.words().includes( 'The CRM does not have 2 changes made to this estimate.' ) );
	const b = s.box.all().find( ( e ) => e.press );
	b.press();
	assert.deepEqual( [ b.disabled, b.own ], [ true, 'Telling the CRM…' ] );
	assert.deepEqual( s.t.posted, [ [ 'zest_bv_retell', { kind: 'estimate', id: '501' } ] ] );
	await settle();
	assert.ok( s.words().includes( 'The CRM has it now.' ) );
	assert.ok( ! s.words().includes( 'Tell the CRM again' ) && ! s.words().includes( 'Line 1: name reworded' ), 'drawn again from the answer' );
	const no = shown( { untold: 1 }, { success: false, data: { message: 'Not yours.' } } );
	assert.ok( no.words().includes( 'The CRM does not have one change made to this estimate.' ) );
	const again = no.box.all().find( ( e ) => e.press );
	again.press();
	await settle();
	assert.deepEqual( [ again.disabled, again.own, no.words().includes( 'Not yours.' ) ], [ false, 'Tell the CRM again', true ] );
} );

test( 'words are only ever put in as text', () => {
	assert.doesNotMatch( read( 'doc-changes.js' ).replace( /innerHTML = ''/g, '' ), /innerHTML|insertAdjacentHTML|outerHTML|document\.write/ );
} );

test( 'a job at one price says what its price becomes when a count changes', () => {
	const doc = { lines: [ { name: 'Outdoor lighting', qty: 1, rate: 660 }, { name: 'Path light', qty: 12, rate: 0 }, { name: 'Flood light', qty: 2, rate: 0 }, { name: 'Gate', qty: 1, rate: 50 } ],
		jobs: [ { line: 0, name: 'Outdoor lighting', total: 660, parts: { 1: 40, 2: 90 } } ] };
	const money = ( v ) => '$' + Number( v ).toFixed( 2 );
	const says = ( changes, d = doc ) => load().jobs( d, changes, money );
	// 14 x 40 + 2 x 90 = 740
	assert.deepEqual( says( [ qty( 1, 14 ) ] ), [ 'Line 1 (Outdoor lighting): its price is worked out again: $660.00 to $740.00.' ] );
	// 12 x 40 = 480
	assert.deepEqual( says( [ { type: 'remove', line: 2 } ] ), [ 'Line 1 (Outdoor lighting): its price is worked out again: $660.00 to $480.00.' ] );
	assert.deepEqual( says( [ qty( 3, 2 ) ] ), [], 'another line is not in it' );
	assert.deepEqual( says( [ qty( 1, 14 ), { type: 'rate', line: 0, to: '700' } ] ), [], 'a price the person sets stands' );
	assert.deepEqual( says( [ { type: 'remove', line: 0 } ] ), [] );
	assert.deepEqual( says( [ qty( 1, 12 ) ] ), [] );
	assert.match( says( [ { type: 'add', name: 'Path light' } ] )[ 0 ], /worked out again with the save/, 'a new line may be a part: the server says' );
	assert.match( says( [ qty( 1, 14 ) ], { ...doc, jobs: [ { line: 0, name: 'Outdoor lighting', total: null, parts: { 1: null } } ] } )[ 0 ], /worked out again with the save/, 'no figure for somebody who sees none' );
	assert.deepEqual( says( [ qty( 1, 14 ) ], { lines: doc.lines } ), [], 'a document without one' );
} );
