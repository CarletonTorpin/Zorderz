/**
 * Route Planner: the card on the Codes tab where an administrator reviews the gate codes that the business's invoices hold.
 *
 * Run: node --test tests/js/route-planner-codes.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { app, boot } from './support/route-planner-town.mjs';

const COUNTS = { codes: 3, streets: 2, known: 1, left: 0, more: 0, lost: 0, failed: 0, passages: 9, read: 4, not_read: 5, by_kind: { gate: 2, lockbox: 0, alarm: 1, door: 0, keypad: 0 } };
const street = ( key, name, codes, by_kind, more = {} ) => ( { key: key + '|12345', street: name, zip: '12345', codes, by_kind, newest: '2025-06-10', out: false, ...more } );
const QUEUE = [ street( 'quiet way', 'Quiet Way', 1, { gate: 1 } ), street( 'sample gate ct', 'Sample <b>Gate Ct', 2, { gate: 1, alarm: 1 } ) ];
const prepared = ( more = {} ) => ( { available: true, ready: true, expired: false, made: '2026-12-17T10:00:00', expires: '2026-12-31', pages: 2, prepared: { passages: 9, streets: 2 }, checked: null, brought: null, queue: [], vault: true, ...more } );
const checked = ( more = {} ) => prepared( { checked: { made: '2026-12-17T10:00:00', at: '2027-03-10 18:00:00', counts: COUNTS }, queue: QUEUE, ...more } );
const page = ( mode, n, counts = COUNTS ) => ( { mode, page: n, pages: 2, next: n + 1, done: 1 === n, counts, queue: [] } );

async function codes( status, answers = {}, start = { codes: 1, invoice_codes: 1 } ) {
	const p = await app( { start: boot( start ), answers: { 'GET codes/invoices': status, 'GET codes': { ready: true, codes: [] }, ...answers } } );
	p.all( '.zrp-tab' ).find( ( t ) => 'Codes' === t.textContent.trim() ).click();
	await p.settle();
	return p;
}
const buttons = ( p ) => p.see( '#zrp-inv' ).querySelectorAll( 'button' ).map( ( b ) => b.textContent.trim() );

test( 'it is there only for those the site says, and only when the hub has it', async () => {
	assert.equal( ( await codes( prepared(), {}, { codes: 1, invoice_codes: 0 } ) ).count( 'GET codes/invoices' ), 0 );
	assert.equal( ( await codes( { available: false } ) ).see( '#zrp-inv' ).seen, '' );
	assert.match( ( await codes( { available: true, ready: false, expired: false } ) ).see( '#zrp-inv' ).seen, /Nothing is prepared yet\. On the Charts hub, run “gates scan”/ );
	assert.match( ( await codes( { available: true, ready: false, failed: true, message: 'Charts is asleep.' } ) ).see( '#zrp-inv' ).seen, /Charts is asleep\. Try again/ );
} );

test( 'before a check there is nothing to bring in', async () => {
	const p = await codes( prepared() );
	assert.deepEqual( buttons( p ), [ 'Check (changes nothing)' ] );
	assert.match( p.see( '#zrp-inv' ).seen, /found 9 notes that may hold a code, on 2 private streets/ );
} );

test( 'a check runs page by page, then lists the streets', async () => {
	const p = await codes( prepared(), { 'POST codes/invoices': ( b ) => page( b.mode, b.page ) } );
	p.site[ 'GET codes/invoices' ] = checked();
	await p.press( 'Check (changes nothing)' );
	assert.deepEqual( p.bodies( 'POST codes/invoices' ), [ { mode: 'check', page: 0 }, { mode: 'check', page: 1 } ] );
	const words = p.see( '#zrp-inv' ).seen;
	assert.match( words, /Checked: Found 3 new codes on 2 private streets \(2 gate, 1 alarm\)\. 1 already on file\./ );
	assert.match( words, /Quiet Way 12345 1 gate · invoice of Jun 10, 2025/ );
	assert.ok( words.includes( 'Sample <b>Gate Ct' ), 'a name is text' );
	assert.deepEqual( buttons( p ), [ 'Leave out', 'Leave out', 'Check again', 'Bring them in (3)' ] );
} );

test( 'a street is left out, and what is left is counted', async () => {
	const p = await codes( checked(), { 'POST codes/invoices/leave': { queue: [] } } );
	p.site[ 'GET codes/invoices' ] = checked( { queue: [ QUEUE[ 0 ], { ...QUEUE[ 1 ], out: true } ] } );
	p.all( '[data-leave]' )[ 1 ].click();
	await p.settle();
	assert.deepEqual( p.bodies( 'POST codes/invoices/leave' ), [ { street: 'sample gate ct|12345', out: true } ] );
	assert.deepEqual( buttons( p ), [ 'Leave out', 'Left out. Put back', 'Check again', 'Bring them in (1)' ] );
	p.all( '[data-leave]' )[ 1 ].click();
	await p.settle();
	assert.equal( p.bodies( 'POST codes/invoices/leave' )[ 1 ].out, false );
} );

test( 'a run that stops says so and can be started again', async () => {
	const p = await codes( checked(), { 'POST codes/invoices': ( b ) => ( 0 === b.page ? page( b.mode, 0 ) : { http: 409, json: { code: 'busy', message: 'Codes are being brought in already.' } } ) } );
	await p.press( 'Bring them in (3)' );
	assert.match( p.see( '.zrp-inv-run' ).textContent, /^Stopped: Codes are being brought in already\.$/ );
	assert.ok( p.see( '#zrp-inv' ).querySelectorAll( 'button' ).every( ( b ) => ! b.disabled ) );
} );

test( 'codes that could not be filed are offered again', async () => {
	const p = await codes( checked( { brought: { made: '2026-12-17T10:00:00', at: '', counts: { ...COUNTS, codes: 1, failed: 2 } } } ) );
	assert.ok( buttons( p ).includes( 'Bring them in again' ) );
	assert.match( p.see( '#zrp-inv' ).seen, /2 could not be kept\./ );
} );

test( 'without a vault nothing can be read or kept', async () => {
	const p = await codes( checked( { vault: false } ) );
	assert.ok( p.see( '[data-inv="check"]' ).disabled );
	assert.ok( ! p.see( '[data-inv="bring"]' ) );
} );

test( 'a code from an invoice says so, and when it was written down', async () => {
	const row = { id: 4, label: 'From an invoice', kind: 'gate', street: 'Quiet Way', zip: '12345', digits: 4, added: '2025-06-10', by: 'Olive Owner', source: 'invoice', may_open: true };
	const p = await codes( { available: false }, { 'GET codes': { ready: true, codes: [ row, { ...row, id: 5, label: 'Front gate', source: 'typed' } ] } } );
	assert.match( p.words(), /written on an invoice of Jun 10, 2025, brought in by Olive Owner/ );
	assert.match( p.words(), /added 2025-06-10 by Olive Owner/ );
} );
