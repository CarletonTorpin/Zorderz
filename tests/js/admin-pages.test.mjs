// Zorderz' pages in wp-admin: a table that does not fit is shown as a list, every value under the name of its column.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const SRC = readFileSync( new URL( '../../zorderz/assets/js/admin-pages.js', import.meta.url ), 'utf8' );

function cell( text, more = {} ) {
	const c = { textContent: text, colSpan: 1, attrs: {}, classes: new Set(), querySelector: () => null, ...more };
	c.setAttribute = ( k, v ) => { c.attrs[ k ] = v; };
	c.classList = { toggle: ( k, on ) => { on ? c.classes.add( k ) : c.classes.delete( k ); } };
	return c;
}
function table( width, room, { heads = [ 'Pack', 'Files', '' ], rows, overflowX = 'visible' } ) {
	const t = { offsetWidth: width, classes: new Set(), tHead: { rows: [ { cells: heads.map( ( h ) => ( typeof h === 'string' ? cell( h ) : h ) ) } ] }, tBodies: [ { rows: rows.map( ( cells ) => ( { cells } ) ) } ], parentElement: { clientWidth: room, look: { overflowX, paddingLeft: '0px', paddingRight: '0px' } } };
	t.classList = { add: ( c ) => t.classes.add( c ), remove: ( c ) => t.classes.delete( c ) };
	return t;
}
function page( tables, phone = 390 ) {
	const on = {};
	const document = { readyState: 'complete', documentElement: { clientWidth: phone }, querySelectorAll: () => tables, addEventListener: ( n, f ) => { on[ n ] = f; } };
	const window = { innerWidth: phone, addEventListener: ( n, f ) => { on[ n ] = f; }, getComputedStyle: ( e ) => e.look };
	vm.runInNewContext( SRC, { window, document, parseFloat, Math, clearTimeout: () => {}, setTimeout: ( f ) => { f(); return 1; } } );
	return { window, document, on };
}

test( 'a table that is wider than its place becomes a list, and its values carry the names of their columns', () => {
	const row = [ cell( 'Example Lamps' ), cell( 'profile.yml' ), cell( 'Look' ) ];
	const t = table( 484, 370, { rows: [ row ] } );
	page( [ t ] );
	assert.ok( t.classes.has( 'zdz-stack' ) );
	assert.deepEqual( row.map( ( c ) => c.attrs[ 'data-column' ] ), [ 'Pack', 'Files', undefined ], 'a column without a name gives none' );
} );

test( 'a table that fits, one in a box that scrolls, and one inside a closed fold stay tables', () => {
	const small = table( 300, 370, { rows: [ [ cell( 'a' ) ] ] } );
	const scrolls = table( 900, 370, { rows: [ [ cell( 'a' ) ] ], overflowX: 'auto' } );
	const folded = table( 0, 370, { rows: [ [ cell( 'a' ) ] ] } );
	page( [ small, scrolls, folded ] );
	for ( const t of [ small, scrolls, folded ] ) { assert.ok( ! t.classes.has( 'zdz-stack' ) ); }
} );

test( 'a sentence over the whole table has no column, and a value after a wide cell keeps its own', () => {
	const none = cell( 'No packs yet.', { colSpan: 3 } );
	const after = cell( 'x' );
	const wide = table( 484, 370, { heads: [ cell( 'Name' ), cell( 'When', { colSpan: 2 } ), cell( 'Why' ) ], rows: [ [ none ], [ cell( 'a' ), cell( 'b', { colSpan: 2 } ), after ] ] } );
	page( [ wide ] );
	assert.equal( none.attrs[ 'data-column' ], undefined );
	assert.equal( after.attrs[ 'data-column' ], 'Why' );
} );

test( 'an empty value takes no room unless it holds a box or a button, and the table comes back when there is room', () => {
	const empty = cell( ' ' ), box = cell( '', { querySelector: () => ( {} ) } );
	const t = table( 484, 370, { rows: [ [ empty, box ] ] } );
	const { window, document, on } = page( [ t ] );
	assert.ok( empty.classes.has( 'zdz-stack-empty' ) );
	assert.ok( ! box.classes.has( 'zdz-stack-empty' ) );
	t.parentElement.clientWidth = 1000;
	document.documentElement.clientWidth = window.innerWidth = 1200;
	on.resize();
	assert.ok( ! t.classes.has( 'zdz-stack' ) );
} );

/* ── what was typed, when a form is refused ── */

const box = ( name, type, value, checked = false ) => ( { name, type, value, checked, disabled: false, closest: () => null, focus() { this.focused = true; } } );
/** One load of a page: its forms, its notices, and the tab's own memory, which outlives the page. */
function load( { forms, notices = [], store, search = '?page=zdz-core-settings' } ) {
	const on = {}, put = [];
	const el = ( tag ) => ( { tag, children: [], textContent: '', appendChild( c ) { this.children.push( c ); }, addEventListener( n, f ) { this[ 'on' + n ] = f; }, remove() { this.gone = true; } } );
	const said = notices.map( ( textContent ) => ( { textContent, insertAdjacentElement: ( where, e ) => put.push( e ) } ) );
	const document = {
		readyState: 'complete', documentElement: { clientWidth: 1280 }, createElement: el, createTextNode: ( t ) => ( { textContent: t } ), addEventListener: ( n, f ) => { on[ n ] = f; },
		querySelectorAll: ( s ) => ( s === '.wrap form' ? forms : ( s.startsWith( '.notice-error' ) ? said : [] ) ),
	};
	const window = {
		innerWidth: 1280, location: { pathname: '/wp-admin/admin.php', search }, addEventListener() {}, zdzAdminPages: { kept: 'Not lost.', back: 'Put it back' },
		sessionStorage: { getItem: ( k ) => store.get( k ) ?? null, setItem: ( k, v ) => store.set( k, v ), removeItem: ( k ) => store.delete( k ) },
	};
	vm.runInNewContext( SRC, { window, document, Array, JSON, parseFloat, Math, clearTimeout() {}, setTimeout() {} } );
	return { send: ( form ) => on.submit( { target: form, defaultPrevented: false } ), put, press: () => put[ 0 ].children[ 0 ].children[ 1 ].onclick() };
}
const form = ( ...elements ) => ( { elements } );

test( 'a refused form offers what was typed, and puts it back only when it is asked to', () => {
	const store = new Map();
	const typed = form( box( 'days', 'number', '12' ), box( 'every', 'checkbox', '1', true ), box( 'unit', 'select-one', 'money' ) );
	load( { forms: [ form(), typed ], store } ).send( typed );
	const [ days, every, unit ] = [ box( 'days', 'number', '' ), box( 'every', 'checkbox', '1', false ), box( 'unit', 'select-one', 'money' ) ];
	const back = load( { forms: [ form(), form( days, every, unit ) ], notices: [ 'The days were not changed.' ], store, search: '?page=zdz-core-settings&settings-updated=true' } );
	assert.equal( back.put.length, 1 );
	assert.equal( days.value, '', 'nothing by itself' );
	back.press();
	assert.deepEqual( [ days.value, every.checked, days.focused ], [ '12', true, true ] );
	assert.equal( store.size, 0, 'and it is forgotten after that page' );
} );

test( 'no offer when it was saved, when the notice was there before, or on another page', () => {
	const typed = form( box( 'days', 'number', '12' ) ), other = () => form( box( 'days', 'number', '' ) );
	for ( const [ before, after ] of [
		[ {}, { notices: [] } ],
		[ { notices: [ 'This is a copy.' ] }, { notices: [ 'This is a copy.' ] } ],
		[ {}, { notices: [ 'No.' ], search: '?page=zsm' } ],
	] ) {
		const store = new Map();
		load( { forms: [ typed ], store, ...before } ).send( typed );
		assert.equal( load( { forms: [ other() ], store, ...after } ).put.length, 0 );
	}
	const store = new Map();
	load( { forms: [ typed ], store } ).send( typed );
	assert.equal( load( { forms: [ form( box( 'days', 'number', '12' ) ) ], notices: [ 'Something else.' ], store } ).put.length, 0, 'the boxes hold what was typed already' );
} );

test( 'a key, a password, a file, and a hidden mark are never kept', () => {
	const store = new Map();
	const secret = form( box( 'key', 'password', 'secret-value' ), box( '_wpnonce', 'hidden', 'nonce-value' ), box( 'file', 'file', 'C:\\list.txt' ), box( 'name', 'text', 'Alex' ) );
	load( { forms: [ secret ], store } ).send( secret );
	const kept = [ ...store.values() ].join();
	assert.match( kept, /Alex/ );
	assert.doesNotMatch( kept, /secret-value|nonce-value|list\.txt/ );
} );
