/**
 * Route Planner's zones: circled on a map with one finger, named, kept, changed and removed.
 *
 * What the page is answered here is what the app's own classes answer (support/route-planner-signs.json, made by the .php of
 * that name, which the last test holds it to).
 * Run: node --test tests/js/route-planner-zones.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { page, settle, start } from './support/route-planner-page.mjs';
import { leaflet, esc, plain, refusal, shape } from './support/route-planner-map.mjs';

const kept = JSON.parse( readFileSync( new URL( './support/route-planner-signs.json', import.meta.url ), 'utf8' ) );
const A = kept.zones;
const CENTRE = { mapCenter: { point: [ 40.1, -90.1 ] } };

/** The zones on a page of their own. more: answers, cfg (what the front started with), o (what the front hands over), win, config. */
async function zones( { answers = {}, cfg = {}, o = {}, win = {}, config = CENTRE } = {} ) {
	const said = [], went = [], { L, maps } = leaflet();
	const all = Object.assign( { 'GET zones': () => A.list, 'POST zones/name': ( b ) => ( b.shape_only ? A.shape : A.name ), 'POST zones': () => A.created, 'POST zones/4/delete': () => A.deleted, 'POST zones/4/undo': () => A.undone }, answers );
	for ( const k of Object.keys( all ) ) { const was = all[ k ]; all[ k ] = ( b ) => { const r = 'function' === typeof was ? was( b ) : was; return r instanceof Error || r instanceof Promise ? r : plain( r ); }; }
	const p = page( [ 'zones.js' ], { answers: all, config, win: Object.assign( { L, getComputedStyle: () => ( { getPropertyValue: ( k ) => ' ' + k + ' ' } ) }, win ) } );
	p.El.prototype.getBoundingClientRect = () => ( { left: 10, top: 20 } );
	const root = p.body.appendChild( new p.El( 'div' ) ), main = root.appendChild( new p.El( 'div' ) );
	const c = Object.assign( { park: 1, says: '3 spots', yard: { on: 1, says: '6 signs' }, zones: { on: 1, list: [], team: 0 } }, cfg );
	const x = { api: p.api, esc, toast: ( m ) => said.push( m ), root, cfg: () => c };
	const hooks = Object.assign( { back: () => went.push( 'back' ), park: ( w ) => went.push( w ), logSigns: () => went.push( 'log' ), says: ( w ) => went.push( 'says ' + w ), changed: () => went.push( 'changed' ) }, o );
	const Z = p.window.ZRP_Zones;
	Z.render( main, x, hooks );
	await settle();
	const out = Object.assign( p, {
		Z, S: Z._state(), main, x, c, hooks, said, went, maps, map: () => maps[ maps.length - 1 ],
		see: ( s ) => main.querySelector( s ), words: () => main.textContent, button: ( w ) => main.querySelectorAll( 'button' ).find( ( b ) => b.textContent.trim() === w ),
		press( w ) { const b = out.button( w ); assert.ok( b, 'a button says "' + w + '" (there are: ' + main.querySelectorAll( 'button' ).map( ( e ) => e.textContent ).join( ' | ' ) + ')' ); b.click(); },
		posted: ( path ) => plain( p.asked.filter( ( a ) => a.path === 'POST ' + path ).map( ( a ) => a.body ) ),
		row: ( id ) => main.querySelector( '[data-zone="' + id + '"]' ), shapes: ( kind ) => out.S.shapes.layers.filter( ( l ) => l.kind === kind ), alert: () => ( main.querySelector( '[role="alert"]' ) || { textContent: '' } ).textContent,
		type( id, v ) { const el = main.querySelector( id ); el.value = v; el.fire( 'input' ); },
		touch: ( type, x1, y1, id = 1, more = {} ) => out.map().el.fire( type, Object.assign( { pointerId: id, clientX: 10 + x1, clientY: 20 + y1, button: 0 }, more ) ),
		/** One finger round a circle of r pixels; up: whether it lifts at the end. */
		circle( r = 30, up = true, n = 12 ) {
			const at = ( i ) => [ 100 + r * Math.cos( 2 * Math.PI * i / n ), 100 + r * Math.sin( 2 * Math.PI * i / n ) ];
			out.touch( 'pointerdown', ...at( 0 ) );
			for ( let i = 1; i <= n; i++ ) { out.touch( 'pointermove', ...at( i ) ); }
			if ( up ) { out.touch( 'pointerup', ...at( n ) ); }
		},
		async draw() { out.press( 'Draw a zone' ); out.circle(); await settle(); },
	} );
	return out;
}
const only = ( r, more ) => Object.assign( plain( r ), more );

/* ── the map ──────────────────────────────────────────────────────────────── */

test( 'every zone is on the map with its name, its kind in words as well as in colour, the team\'s solid and one\'s own dashed', async () => {
	const p = await zones();
	assert.deepEqual( p.shapes( 'polygon' ).map( ( l ) => [ l.tip, l.o.color, l.o.dashArray ] ), [ [ 'Quarry · Focus here', '--zrp-zone-focus', '8 6' ], [ 'Old mill · Keep out', '--zrp-zone-keepout', '8 6' ], [ 'Model Estates · Focus here', '--zrp-zone-focus', null ] ] );
	assert.deepEqual( p.S.dots.layers.map( ( l ) => [ l.o.fillColor, l.o.interactive ] ), [ [ '--zrp-zone-trailer', false ], [ '--zrp-zone-sign', false ] ], 'what is out now' );
	assert.deepEqual( plain( p.map().bounds ), [ [ A.list.view.ymin, A.list.view.xmin ], [ A.list.view.ymax, A.list.view.xmax ] ] );
	assert.deepEqual( p.map().tiles, [ 'https://tile.openstreetmap.org/{z}/{x}/{y}.png', '&copy; OpenStreetMap contributors' ] );
} );

test( 'with nothing drawn yet the map starts at the business\'s own centre, or shows the world', async () => {
	const empty = only( A.list, { zones: [], view: null, pins: [] } );
	const p = await zones( { answers: { 'GET zones': empty } } );
	assert.deepEqual( [ plain( p.map().view ), p.map().bounds ], [ [ [ 40.1, -90.1 ], 11 ], undefined ] );
	assert.ok( p.words().includes( 'No zones yet. Draw one' ) );
	const q = await zones( { answers: { 'GET zones': empty }, config: { mapCenter: { point: null } } } );
	assert.deepEqual( plain( q.map().view ), [ [ 20, 0 ], 2 ] );
} );

test( 'where the site has no map the zones are still listed, and none is drawn', async () => {
	const p = await zones( { win: { L: undefined } } );
	assert.ok( p.words().includes( 'The map comes with Doorhangers' ) );
	assert.deepEqual( [ p.button( 'Draw a zone' ), p.button( 'Show it' ), p.main.querySelectorAll( '.zrp-zrow' ).length ], [ undefined, undefined, 3 ] );
	p.press( 'Edit' );
	assert.deepEqual( [ p.button( 'Redraw the shape' ), !! p.button( 'Save' ) ], [ undefined, true ] );
} );

/* ── drawing ──────────────────────────────────────────────────────────────── */

test( 'one tap, one circle: the map holds still while a finger draws, and the shape is asked about at once', async () => {
	const p = await zones();
	p.press( 'Draw a zone' );
	assert.deepEqual( [ Object.values( p.map().moves ), p.map().el.style.touchAction ], [ [ false, false, false, false, false ], 'none' ] );
	assert.ok( p.words().includes( 'Circle the area with one finger. Lift to finish.' ) );
	p.circle( 30, false );
	assert.equal( p.map().layers[ 0 ].at.length, 13, 'the line follows the finger' );
	p.touch( 'pointerup', 130, 100 );
	assert.deepEqual( [ Object.values( p.map().moves ), p.map().el.style.touchAction, p.map().layers.length ], [ [ true, true, true, true, true ], '', 0 ] );
	const [ first, second ] = p.posted( 'zones/name' );
	assert.deepEqual( [ first.shape_only, first.poly.length, first.mpp > 8 && first.mpp < 9, 'shape_only' in second ], [ 1, 13, true, false ], 'the shape on its own first, then the name' );
	assert.deepEqual( [ p.see( '#zrp-z-save' ).textContent, p.see( '#zrp-z-save' ).disabled ], [ 'Checking the shape…', true ] );
	await settle();
	assert.deepEqual( [ p.see( '#zrp-z-save' ).textContent, p.see( '#zrp-z-save' ).disabled, p.see( '#zrp-z-name' ).value ], [ 'Save', false, A.name.name ] );
	assert.deepEqual( plain( p.S.drafts.layers.map( ( l ) => l.at ) ), [ A.shape.poly ], 'the shape shown is the one that will be kept' );
} );

test( 'a second finger draws nothing, and a stroke too short or taken over by the phone is no zone', async () => {
	const p = await zones();
	p.press( 'Draw a zone' );
	p.circle( 30, false );
	p.touch( 'pointerdown', 5, 5, 2 );
	p.touch( 'pointermove', 9, 9, 2 );
	p.touch( 'pointerup', 9, 9, 2 );
	assert.equal( p.map().layers[ 0 ].at.length, 13 );
	p.touch( 'pointercancel', 0, 0 );
	assert.deepEqual( [ p.said, p.S.drawing, p.map().layers.length ], [ [ 'Keep your finger down and circle the whole area.' ], true, 0 ], 'still drawing: try again' );
	p.circle( 2 );
	p.touch( 'pointerdown', 50, 50, 1, { button: 2 } );
	assert.deepEqual( [ p.said.length, p.S.drawing, p.posted( 'zones/name' ).length, p.S.stroke ], [ 2, true, 0, null ] );
	p.press( 'Cancel' );
	assert.deepEqual( [ p.S.drawing, !! p.button( 'Draw a zone' ), p.see( '.zrp-zsheet' ) ], [ false, true, null ] );
} );

test( 'a name typed is kept: the one the site suggests never goes over it', async () => {
	let land;
	const p = await zones( { answers: { 'POST zones/name': ( b ) => ( b.shape_only ? A.shape : new Promise( ( go ) => { land = go; } ) ) } } );
	await p.draw();
	p.type( '#zrp-z-name', 'Mill end' );
	land( A.name );
	await settle();
	p.press( 'Save' );
	assert.equal( p.posted( 'zones' )[ 0 ].name, 'Mill end' );
} );

test( 'typing goes on while the shape is being checked', async () => {
	let land;
	const p = await zones( { answers: { 'POST zones/name': ( b ) => ( b.shape_only ? new Promise( ( go ) => { land = go; } ) : A.name ) } } );
	await p.draw();
	const at = [], El = p.El.prototype;
	Object.assign( El, { focus() { at.push( this.id ); }, setSelectionRange( a, b ) { at.push( a, b ); } } );
	const name = p.see( '#zrp-z-name' );
	name.value = 'Mil'; name.selectionStart = 3; name.selectionEnd = 3;
	name.fire( 'input' );
	p.document.activeElement = name;
	land( A.shape );
	await settle();
	assert.deepEqual( [ at, p.see( '#zrp-z-name' ).value ], [ [ 'zrp-z-name', 3, 3 ], 'Mil' ] );
	delete El.setSelectionRange;
	El.focus = () => {};
	p.document.activeElement = p.body;
} );

test( 'a shape the site refuses is not saved, and one lost on the way is asked about again', async () => {
	const answers = [ refusal( 'That is too small for a zone: circle at least a block or two.', { status: 400, code: 'small' } ), refusal( 'offline', { net: true } ), refusal( 'HTTP 502', { status: 502, bare: true } ), A.shape ];
	const p = await zones( { answers: { 'POST zones/name': ( b ) => ( b.shape_only ? answers.shift() : A.name ) } } );
	await p.draw();
	assert.deepEqual( [ p.alert(), p.see( '#zrp-z-save' ).disabled, p.button( 'Check again' ) ], [ 'That is too small for a zone: circle at least a block or two.', true, undefined ] );
	p.press( 'Draw again' );
	p.circle();
	await settle();
	assert.equal( p.alert(), 'No connection: the shape was not checked.' );
	p.press( 'Check again' );
	await settle();
	assert.equal( p.alert(), 'The site did not answer: the shape was not checked.' );
	p.press( 'Check again' );
	await settle();
	assert.deepEqual( [ p.alert(), p.see( '#zrp-z-save' ).disabled, p.posted( 'zones/name' ).filter( ( b ) => b.shape_only ).length ], [ '', false, 4 ] );
} );

test( 'drawing again and thinking better of it gives the first drawing back, with its name', async () => {
	const p = await zones();
	await p.draw();
	p.press( 'Draw again' );
	assert.deepEqual( [ p.see( '#zrp-z-name' ).value, p.S.drafts.layers.length, p.see( '#zrp-z-save' ).disabled ], [ '', 0, true ], 'its name was the first drawing\'s' );
	p.press( 'Cancel' );
	assert.deepEqual( [ p.see( '#zrp-z-name' ).value, plain( p.S.drafts.layers[ 0 ].at ), p.see( '#zrp-z-save' ).disabled ], [ A.name.name, A.shape.poly, false ] );
} );

/* ── saving ───────────────────────────────────────────────────────────────── */

test( 'circle, Save: two taps make a zone, and the front is kept in step', async () => {
	const heard = [], p = await zones( { win: { ZRP_SignFind: { now: ( w ) => heard.push( w ) } } } );
	p.went.length = heard.length = 0;
	await p.draw();
	p.press( 'Save' );
	assert.equal( p.see( '#zrp-z-save' ).textContent, 'Saving…' );
	await settle();
	const sent = p.posted( 'zones' );
	assert.deepEqual( [ sent.length, Object.keys( sent[ 0 ] ).sort(), sent[ 0 ].kind, sent[ 0 ].poly.length ], [ 1, [ 'goal', 'kind', 'mpp', 'name', 'note', 'poly', 'promote' ], 'focus', 13 ], 'no word of the team from someone who may not draw for it' );
	assert.deepEqual( [ p.see( '.zrp-zsheet' ), p.S.sel, p.main.querySelector( '.zrp-zrow h3' ).textContent, p.said ], [ null, 4, 'New field', [ A.created.line ] ] );
	assert.deepEqual( plain( p.c.zones.list.map( ( z ) => z.name ) ), [ 'New field', 'Quarry', 'Old mill', 'Model Estates' ] );
	assert.deepEqual( [ p.c.says, p.c.yard.says, p.went, heard ], [ A.created.says, A.created.yard, [ 'says ' + A.created.says, 'changed' ], [ A.created.yard ] ] );
} );

test( 'a keep-out zone promotes nothing and says why; whoever may draws for the team', async () => {
	const p = await zones( { answers: { 'GET zones': A.owner } } );
	await p.draw();
	assert.equal( 'checked' in p.see( '#zrp-z-team' ).attrs, true, 'the team\'s, unless it is changed' );
	p.see( '[data-zgoal="1"]' ).click();
	p.see( '[data-zgoal="1"]' ).click();
	assert.ok( p.words().includes( 'Keep 2 yard signs out here. My next says when fewer are.' ) );
	p.see( '[data-zkind="keepout"]' ).click();
	assert.deepEqual( [ p.see( '#zrp-z-goal' ), p.see( '#zrp-z-promote' ) ], [ null, null ] );
	assert.ok( p.words().includes( 'Say why, not who: no names or addresses.' ) );
	p.type( '#zrp-z-note', 'The residents asked us not to' );
	p.press( 'Save' );
	const b = p.posted( 'zones' )[ 0 ];
	assert.deepEqual( [ b.kind, b.note, b.team, 'goal' in b, 'promote' in b ], [ 'keepout', 'The residents asked us not to', 1, false, false ] );
} );

test( 'a zone that could not be saved stays on the sheet, with why', async () => {
	const p = await zones( { answers: { 'POST zones': () => refusal( 'You have 30 zones: remove one first.', { status: 409, code: 'enough' } ) } } );
	await p.draw();
	p.press( 'Save' );
	await settle();
	assert.deepEqual( [ p.alert(), p.see( '#zrp-z-save' ).textContent, p.see( '#zrp-z-save' ).disabled, p.S.zones.length ], [ 'You have 30 zones: remove one first.', 'Save', false, 3 ] );
} );

/* ── changing and removing ────────────────────────────────────────────────── */

test( 'a zone is changed without drawing it again', async () => {
	const p = await zones( { answers: { 'GET zones': A.owner, 'POST zones/1': ( b ) => ( { ok: true, zone: Object.assign( plain( A.owner.zones[ 0 ] ), { name: b.name, goal: b.goal } ), line: 'Saved.', says: '', yard: '' } ) } } );
	p.press( 'Edit' );
	assert.deepEqual( [ p.see( '#zrp-z-name' ).value, p.see( '#zrp-z-goal' ).textContent, p.see( '#zrp-z-promote' ).querySelectorAll( 'option' ).map( ( o ) => o.textContent + ( 'selected' in o.attrs ? '*' : '' ) ) ], [ 'Model Estates', '2', [ 'Whatever the search says', 'Rug cleaning', 'Lamp repair*' ] ] );
	p.see( '[data-zgoal="-1"]' ).click();
	p.type( '#zrp-z-name', 'Estates' );
	p.press( 'Save' );
	await settle();
	assert.deepEqual( p.posted( 'zones/1' ), [ { name: 'Estates', kind: 'focus', note: '', promote: 'Lamp repair', goal: 1, team: 1 } ] );
	assert.deepEqual( [ p.main.querySelectorAll( '.zrp-zrow' ).length, p.see( '.zrp-zrow h3' ).textContent, p.c.says ], [ 1, 'Estates', A.owner.says ], 'no words sent: those there stay' );
} );

test( 'what a zone promotes stays its own after it leaves the list, and a business that promotes nothing is not asked', async () => {
	const z = only( A.owner.zones[ 0 ], { promote: 'Old line' } );
	const p = await zones( { answers: { 'GET zones': only( A.owner, { zones: [ z ] } ) } } );
	p.press( 'Edit' );
	assert.deepEqual( [ p.see( '#zrp-z-promote' ).querySelectorAll( 'option' )[ 1 ].textContent ], [ 'Old line (no longer listed)' ] );
	const q = await zones( { answers: { 'GET zones': only( A.list, { promotes: [] } ) } } );
	await q.draw();
	assert.equal( q.see( '#zrp-z-promote' ), null );
} );

test( 'redrawing keeps the old shape until the new one is known to hold', async () => {
	const p = await zones( { answers: { 'POST zones/name': () => refusal( 'That is too small for a zone: circle at least a block or two.', { status: 400 } ) } } );
	p.row( 3 ).querySelector( '[data-zedit]' ).click();
	p.press( 'Redraw the shape' );
	p.circle();
	await settle();
	assert.deepEqual( [ p.posted( 'zones/name' ).length, p.see( '#zrp-z-save' ).disabled ], [ 1, true ], 'it has a name' );
	p.press( 'Keep the old shape' );
	assert.deepEqual( [ p.alert(), p.see( '#zrp-z-save' ).disabled, p.S.drafts.layers.length ], [ '', false, 0 ] );
	p.press( 'Save' );
	assert.equal( 'poly' in p.posted( 'zones/3' )[ 0 ], false );
} );

test( 'a zone removed comes back with Undo: above the map for a while, then from the list', async () => {
	const list = only( A.list, { zones: [ A.created.zone, ...A.list.zones ] } );
	const p = await zones( { answers: { 'GET zones': list } } );
	const remove = async () => { p.row( 4 ).querySelector( '[data-zedit]' ).click(); p.press( 'Remove' ); await settle(); };
	await remove();
	assert.deepEqual( [ p.row( 4 ), p.see( '.zrp-zundo' ).textContent, p.see( '.zrp-zgone' ).textContent, p.see( '.zrp-zsheet' ) ], [ null, 'Removed: New field.Undo', 'Removed in the last 15 minutes:New fieldUndo', null ] );
	p.see( '#zrp-z-undo' ).click();
	p.see( '[data-zundo="4"]' ).click();
	await settle();
	assert.deepEqual( [ p.posted( 'zones/4/undo' ).length, !! p.row( 4 ), p.see( '.zrp-zgone' ), p.said.pop() ], [ 1, true, null, 'Back: New field.' ], 'both pressed: one is sent' );
	await remove();
	p.timers.filter( ( t ) => 10100 === t.ms ).pop().fn();
	assert.equal( p.see( '.zrp-zundo' ), null );
	assert.ok( p.see( '[data-zundo="4"]' ), 'the list keeps it for as long as the site does' );
} );

test( 'an Undo that comes too late, or whose answer was lost, leaves the list right', async () => {
	const gone = only( A.list, { removed: A.removed } );
	const late = await zones( { answers: { 'GET zones': gone, 'POST zones/4/undo': () => refusal( 'It was removed more than 15 minutes ago.', { status: 409, code: 'late' } ) } } );
	late.see( '[data-zundo="4"]' ).click();
	await settle();
	assert.deepEqual( [ late.see( '.zrp-zgone' ), late.said ], [ null, [ 'It was removed more than 15 minutes ago.' ] ] );
	let line = refusal( 'offline', { net: true } );
	const lost = await zones( { answers: { 'GET zones': gone, 'POST zones/4/undo': () => line } } );
	lost.see( '[data-zundo="4"]' ).click();
	await settle();
	assert.deepEqual( [ lost.said, lost.see( '[data-zundo="4"]' ).disabled ], [ [ 'No connection: tap Undo again in a moment.' ], false ] );
	line = refusal( 'That zone is back already.', { status: 409, code: 'back' } );
	lost.see( '[data-zundo="4"]' ).click();
	await settle();
	assert.equal( lost.asked.filter( ( a ) => 'GET zones' === a.path ).length, 2, 'read again: it is there' );
} );

test( 'someone else\'s own zone put back by an administrator is not taken into their list', async () => {
	const p = await zones( { answers: { 'GET zones': only( A.owner, { removed: A.removed } ), 'POST zones/4/undo': () => ( { ok: true, zone: Object.assign( plain( A.undone.zone ), { mine: false } ), line: 'Back: New field.', says: '', yard: '' } ) } } );
	p.see( '[data-zundo="4"]' ).click();
	await settle();
	assert.deepEqual( [ p.row( 4 ), p.see( '.zrp-zgone' ), p.said ], [ null, null, [ 'Back: New field.' ] ] );
} );

/* ── each zone in the list ────────────────────────────────────────────────── */

test( 'a zone offers what can be done in it: park there, log signs, see it, change it', async () => {
	const p = await zones();
	const acts = ( id ) => p.row( id ).querySelectorAll( 'button' ).map( ( b ) => b.textContent );
	assert.deepEqual( [ acts( 3 ), acts( 2 ), acts( 1 ) ], [ [ 'Park the trailer here', 'Show it', 'Edit' ], [ 'Show it', 'Edit' ], [ 'Park the trailer here', 'Log yard signs', 'Show it' ] ], 'the team\'s is not theirs to change' );
	assert.deepEqual( [ p.row( 1 ).querySelector( '.zrp-help' ).textContent, p.row( 1 ).querySelector( '.zrp-help' ).className ], [ A.list.zones[ 2 ].words, 'zrp-help zrp-zshort' ] );
	p.row( 2 ).querySelector( '[data-zshow]' ).click();
	const box = A.list.zones[ 1 ].box;
	assert.deepEqual( [ plain( p.map().bounds ), p.row( 2 ).className ], [ [ [ box.ymin, box.xmin ], [ box.ymax, box.xmax ] ], 'zrp-zrow is-keepout is-sel' ] );
	p.shapes( 'polygon' )[ 2 ].press();
	assert.deepEqual( [ p.S.sel, p.row( 1 ).seen, p.shapes( 'polygon' ).map( ( l ) => l.o.weight ) ], [ 1, true, [ 3, 3, 5 ] ], 'pressed on the map: found in the list' );
	const map = p.map();
	p.row( 3 ).querySelector( '[data-zpark]' ).click();
	assert.deepEqual( [ p.went.pop(), p.S.map, map.gone ], [ 'zone:3', null, false ] );
	p.timers.filter( ( t ) => 400 === t.ms ).pop().fn();
	assert.equal( map.gone, true, 'taken down once a zoom has ended' );
} );

test( 'where no trailer is on, no zone offers to park one', async () => {
	const p = await zones( { cfg: { park: 0 } } );
	assert.equal( p.see( '[data-zpark]' ), null );
	p.see( '[data-zlog]' ).click();
	assert.equal( p.went.pop(), 'log' );
} );

test( 'what people wrote is shown as they wrote it, and never as markup', async () => {
	const bad = '<img src=x onerror="a">';
	const p = await zones( { answers: { 'GET zones': only( A.list, { zones: [ only( A.list.zones[ 1 ], { name: bad, note: bad, words: bad, kind: 'keepout' } ) ], removed: [ { id: 9, name: bad, left_s: 60 } ] } ) } } );
	p.press( 'Edit' );
	assert.deepEqual( [ p.main.querySelectorAll( 'img' ).length, p.see( '#zrp-z-name' ).value, p.see( '#zrp-z-note' ).value, p.see( '.zrp-zrow h3' ).textContent ], [ 0, bad, bad, bad ] );
	assert.ok( p.shapes( 'polygon' )[ 0 ].tip.startsWith( '&lt;img' ), 'a tooltip is markup to the map' );
} );

/* ── coming and going ─────────────────────────────────────────────────────── */

test( 'opened on one zone, it is shown and picked out; a zone that is gone picks nothing', async () => {
	const p = await zones( { o: { focus: 2 } } );
	assert.deepEqual( [ p.S.sel, p.row( 2 ).seen, plain( p.map().bounds[ 0 ] ) ], [ 2, true, [ A.list.zones[ 1 ].box.ymin, A.list.zones[ 1 ].box.xmin ] ] );
	assert.equal( ( await zones( { o: { focus: 77 } } ) ).S.sel, 0 );
} );

test( 'zones that could not be read say so, with a way to try again', async () => {
	const answers = [ refusal( 'The zones are not ready on this site yet.', { status: 503 } ), A.list ];
	const p = await zones( { answers: { 'GET zones': () => answers.shift() } } );
	assert.equal( p.alert(), 'The zones are not ready on this site yet.' );
	p.press( 'Try again' );
	await settle();
	assert.deepEqual( [ p.alert(), p.main.querySelectorAll( '.zrp-zrow' ).length ], [ '', 3 ] );
} );

test( 'left while an answer is on its way, nothing is drawn where another screen is now', async () => {
	let land;
	const p = await zones( { answers: { 'POST zones': () => new Promise( ( go, no ) => { land = no; } ) } } );
	await p.draw();
	p.press( 'Save' );
	p.press( 'Back' );
	assert.equal( p.went.pop(), 'back' );
	p.main.innerHTML = '<p>another screen</p>';
	land( refusal( 'The zone could not be saved just now.', { status: 500 } ) );
	await settle();
	assert.deepEqual( [ p.words(), p.said ], [ 'another screen', [ 'The zone could not be saved just now.' ] ], 'said in passing' );
} );

test( 'on another map the zones lie under its pins and are never in the way of a tap', async () => {
	const p = await zones(), { L, maps } = leaflet(), map = L.map( new p.El( 'div' ) );
	p.window.L = L;
	p.Z.paint( map, A.list.zones );
	p.Z.paint( map, null );
	p.Z.paint( null, A.list.zones );
	assert.deepEqual( maps[ 0 ].layers.map( ( l ) => [ l.o.interactive, l.o.fillRule, l.o.dashArray ] ), [ [ false, 'nonzero', '8 6' ], [ false, 'nonzero', '8 6' ], [ false, 'nonzero', null ] ] );
} );

/* ── in the app ───────────────────────────────────────────────────────────── */

const BOOT = { vocab: [], pending: [], drives: [], audio: [], plan: { today: '2026-01-05', negative: [], send: 0 }, marketing: start( { front: 0 } ), zones: { on: 1, team: 0, list: A.list.zones.map( ( z ) => ( { id: z.id, name: z.name, kind: z.kind, team: z.team, goal: z.goal } ) ) } };
async function app( { boot = {}, launch, win = {} } = {} ) {
	const { L, maps } = leaflet();
	const p = page( [], { answers: { 'GET audio': { audio: [] }, 'GET boot': Object.assign( plain( BOOT ), boot ), 'GET zones': plain( A.list ), 'POST mkt/log': { item: { id: 6, kind: 'signs' } } }, win: Object.assign( { L }, win ) } );
	const root = p.body.appendChild( new p.El( 'div' ) );
	root.id = 'zrp-app';
	[ 'plan.js', 'marketing.js', 'zones.js', 'app.js' ].forEach( p.run );
	if ( launch ) { p.document.dispatch( 'zdz_app_launch', { appId: 'route-planner', options: launch } ); }
	await settle();
	return Object.assign( p, { root, maps, see: ( s ) => root.querySelector( s ), tab: () => root.querySelector( '.zrp-tab[aria-selected="true"]' ).textContent, launch: async ( o ) => { p.document.dispatch( 'zdz_app_launch', { appId: 'route-planner', options: o } ); await settle(); } } );
}

test( 'a business that has neither trailer nor yard signs still has its zones, on the Start tab', async () => {
	const p = await app();
	p.see( '[data-tab="start"]' ).click();
	assert.equal( p.see( '.zrp-zfront' ).textContent, 'Zones Quarry · Old mill (keep out) · Model Estates' );
	p.see( '#zrp-go-zones' ).click();
	await settle();
	assert.deepEqual( [ p.root.querySelectorAll( '.zrp-zrow' ).length, p.see( '[data-zpark]' ), p.maps.length ], [ 3, null, 1 ] );
	p.see( '#zrp-z-back' ).click();
	assert.ok( p.see( '#zrp-mkt-slot' ) && p.see( '#zrp-go-zones' ) );
	p.see( '#zrp-go-zones' ).click();
	p.see( '[data-tab="survey"]' ).click();
	p.see( '[data-tab="start"]' ).click();
	assert.ok( p.see( '#zrp-go-zones' ), 'another tab closes the map' );
} );

test( 'a zone opened from another app lands on its map, now or once the app has loaded', async () => {
	const p = await app( { launch: { zone: 2 } } );
	assert.deepEqual( [ p.tab(), p.see( '.zrp-zrow.is-sel h3' ).textContent ], [ 'Start', 'Old mill' ] );
	const q = await app();
	assert.equal( q.tab(), 'Plan' );
	await q.launch( { zones: 1 } );
	assert.deepEqual( [ q.tab(), q.root.querySelectorAll( '.zrp-zrow' ).length, q.see( '.zrp-zrow.is-sel' ) ], [ 'Start', 3, null ] );
	const off = await app( { boot: { zones: { on: 0, list: [], team: 0 } } } );
	await off.launch( { zone: 2 } );
	assert.equal( off.tab(), 'Plan', 'zones off: opened as ever' );
} );

test( 'with the trailer planner here, a zone or signs in it go to its own front', async () => {
	const did = [], T = { render( m ) { m.innerHTML = '<p>front</p>'; }, leave() {}, zone: ( id ) => did.push( id ), signs: ( o ) => did.push( plain( o ) ) };
	const p = await app( { boot: { trailer: { ready: 1, yard: { on: 1 } } }, win: { ZRP_Trailer: T, ZRP_SignFind: {} }, launch: { zone: 1, signs: 3 } } );
	assert.deepEqual( [ p.tab(), did.splice( 0 ) ], [ 'Start', [ { where: 'zone:1', count: 3 } ] ] );
	await p.launch( { zone: 1 } );
	await p.launch( { zones: 1 } );
	assert.deepEqual( did, [ 1, 0 ] );
} );

/* ── the answers played here ──────────────────────────────────────────────── */

const made = spawnSync( 'php', [ fileURLToPath( new URL( './support/route-planner-signs.php', import.meta.url ) ) ], { encoding: 'utf8' } );
test( 'the answers these tests play are shaped as the site\'s own', { skip: made.error && 'ENOENT' === made.error.code ? 'needs php on the path' : false }, () => {
	assert.equal( made.status, 0, made.stderr );
	const now = JSON.parse( made.stdout );
	assert.deepEqual( shape( now.zones ), shape( A ) );
} );
