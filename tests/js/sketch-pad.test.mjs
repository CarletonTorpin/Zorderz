/*
 * The Sketch pad (zorderz-apps/apps/sketch/assets/js/widget.js), the functions that ship over a stand-in canvas:
 * the bin can be undone, a tap leaves a dot (the point in 12.5), and an empty sheet says so instead of nothing.
 * Run: node --test tests/js/sketch-pad.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const SRC = readFileSync( fileURLToPath( new URL( '../../zorderz-apps/apps/sketch/assets/js/widget.js', import.meta.url ) ), 'utf8' );
const lift = ( name ) => {
	const at = SRC.search( new RegExp( 'function ' + name + '\\s*\\(' ) );
	assert.notEqual( at, -1, 'widget.js has a function ' + name );
	for ( let j = SRC.indexOf( '}', at ); j !== -1; j = SRC.indexOf( '}', j + 1 ) ) {
		try { new Function( SRC.slice( at, j + 1 ) ); return SRC.slice( at, j + 1 ); } catch ( e ) { /* not complete yet */ }
	}
	throw new Error( name + ' never closes' );
};

const pad = () => {
	const els = { 'zsp-w-undo': {}, 'zsp-fs-status': { textContent: '' } }, kept = new Map();
	const body = 'var SK="k", st={strokes:[],redo:[],cur:[],cleared:null,busy:false}; function el(id){return els[id]||null;} function updPH(){} function redraw(){}' +
		[ 'updCtrl', 'undo', 'redo2', 'wipe', 'clr', 'keepDraft', 'schedSave', 'handleSave' ].map( lift ).join( '\n' ) + ';return {st,undo,redo2,wipe,clr,updCtrl,handleSave};';
	const store = { setItem: ( k, v ) => kept.set( k, v ), removeItem: ( k ) => kept.delete( k ), getItem: ( k ) => kept.get( k ) ?? null };
	return { ...new Function( 'els', 'sessionStorage', 'setTimeout', 'clearTimeout', body )( els, store, ( f ) => { f(); return 1; }, () => {} ), els, kept };
};
const A = [ { x: 1, y: 1 }, { x: 5, y: 5 } ], B = [ { x: 2, y: 9 }, { x: 8, y: 9 } ];

test( 'the bin is undone with one press, also after a new line was begun', () => {
	const p = pad();
	p.st.strokes = [ A, B ];
	p.wipe();
	assert.deepEqual( p.st.strokes, [] );
	assert.equal( p.els[ 'zsp-w-undo' ].disabled, false, 'Undo is there to press' );
	p.undo();
	assert.deepEqual( p.st.strokes, [ A, B ] );
	assert.equal( JSON.parse( p.kept.get( 'k' ) ).length, 2, 'and the draft with it' );
	p.wipe();
	p.st.strokes.push( B );
	p.undo();
	p.undo();
	assert.deepEqual( p.st.strokes, [ A, B ] );
	p.clr();
	p.undo();
	assert.deepEqual( p.st.strokes, [], 'what was saved does not come back' );
	assert.equal( p.els[ 'zsp-w-undo' ].disabled, true );
} );

test( 'undo and redo of single lines are as they were', () => {
	const p = pad();
	p.st.strokes = [ A, B ];
	p.undo();
	assert.deepEqual( p.st.strokes, [ A ] );
	p.redo2();
	assert.deepEqual( p.st.strokes, [ A, B ] );
} );

test( 'a tap is a dot', () => {
	const log = [];
	const x = { beginPath() {}, moveTo: ( a, b ) => log.push( [ 'm', a, b ] ), lineTo: ( a, b ) => log.push( [ 'l', a, b ] ), stroke: () => log.push( [ 's' ] ) };
	const trace = new Function( lift( 'trace' ) + 'return trace;' )();
	trace( x, [ { x: 10, y: 20 } ], 1, 5, 0 );
	assert.deepEqual( log, [ [ 'm', 15, 20 ], [ 'l', 15.1, 20 ], [ 's' ] ], 'a line of some length: one of none is not drawn' );
	log.length = 0;
	trace( x, A, 2, 0, 0 );
	assert.deepEqual( log, [ [ 'm', 2, 2 ], [ 'l', 10, 10 ], [ 's' ] ] );
	assert.ok( ! /length < 2\) continue/.test( SRC ), 'neither the page nor the picture leaves dots out' );
} );

test( 'Save on an empty sheet says why nothing happens', () => {
	const p = pad();
	p.handleSave();
	assert.equal( p.els[ 'zsp-fs-status' ].textContent, 'Nothing drawn yet.' );
	assert.equal( p.st.busy, false );
} );

test( 'a new sketch opens full screen to draw on, not as a saved one', () => {
	const m = SRC.match( /el\('zsp-w-expand'\)\.addEventListener\('click', ([\s\S]*?)\);[ \t]*(?:\/\/.*)?\n/ );
	assert.ok( m );
	let got = 'not opened';
	const onClick = new Function( 'openFS', 'return ' + m[ 1 ] )( ( opts ) => { got = !! ( opts || {} ).view; } );
	onClick( { type: 'click', view: {} } ); // every click event has the window as its view
	assert.equal( got, false );
} );

test( 'Delete asks first', () => {
	const del = SRC.match( /querySelectorAll\('\.zsp-w-gal-del'\)[\s\S]*?addEventListener\('click', (function \(e\) \{[\s\S]*?\n          \})\);/ );
	assert.ok( del );
	let sent = 0;
	const press = ( yes ) => new Function( 'confirm', 'ajaxPost', 'alert', 'setTimeout', 'return ' + del[ 1 ] )( () => yes, () => { sent++; return new Promise( () => {} ); }, () => {}, () => {} ).call( { dataset: { id: '1' }, closest: () => null }, { stopPropagation() {} } );
	press( false );
	assert.equal( sent, 0 );
	press( true );
	assert.equal( sent, 1 );
} );

test( 'a sketch that was not saved: why, and whether it is safe is looked at before it is said', () => {
	const say = ( store, strokes ) => {
		const said = [];
		const body = 'var SK="k", st={strokes:strokes};' + [ 'keepDraft', 'siteSays', 'sayNotSaved' ].map( lift ).join( '\n' ) + ';return {sayNotSaved,siteSays};';
		const p = new Function( 'sessionStorage', 'alert', 'strokes', body )( store, ( w ) => said.push( w ), strokes );
		p.sayNotSaved( 'It failed.' );
		return { said: said[ 0 ], siteSays: p.siteSays };
	};
	const kept = new Map(), good = { setItem: ( k, v ) => kept.set( k, v ), getItem: ( k ) => kept.get( k ) ?? null, removeItem() {} };
	assert.equal( say( good, [ A ] ).said, 'It failed. Your sketch is kept as long as this window stays open.' );
	assert.deepEqual( JSON.parse( kept.get( 'k' ) ), [ A ] );
	const full = { ...good, setItem() { throw new Error( 'QuotaExceededError' ); } };
	const cut = { ...good, setItem: ( k, v ) => kept.set( k, v.slice( 0, 5 ) ) };
	for ( const store of [ full, cut ] ) {
		assert.match( say( store, [ A, B ] ).said, /Take a screenshot before you leave or reload this page: this sketch could not be kept\./ );
	}
	const { siteSays } = say( good, [ A ] );
	assert.equal( siteSays( { success: false, data: 'You are signed out.' }, 'x' ), 'You are signed out.' );
	assert.equal( siteSays( { success: false, data: { message: 'Not available in Privacy View.' } }, 'x' ), 'Not available in Privacy View.' );
	assert.equal( siteSays( -1, 'x' ), 'This page has been open too long. Please reload it.' );
	for ( const r of [ 0, null, { success: false }, { data: { code: 4 } } ] ) { assert.equal( siteSays( r, 'x' ), 'x' ); }
	assert.ok( ! /Save failed|Failed to load|Network error/.test( SRC ), 'and nothing is left of the short words' );
} );
