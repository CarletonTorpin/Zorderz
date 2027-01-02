/*
 * Test estimates on screen: the panel of an account in Privacy View (assets/js/privacy-view.js), where the open list puts
 * them (widget.js), and the sheet of the account's administrator (dashboard.js). The scripts run as they ship, over a
 * small page.
 *
 *   - each request carries its own fields and nothing else, and one press is one request;
 *   - a lost answer never makes a second estimate, and never reads the same press twice;
 *   - a test estimate is never among the rows of a list;
 *   - every string from the server is text, never markup; no amount is ever drawn.
 *
 * Run: node --test tests/js/estimate-test-estimates.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { Page, settled } from './support/estimate-reach-page.mjs';

const EVIL = '<img src=x onerror="alert(1)">';
const REVIEW = { name: 'Test Customer Alex', street: '[street]', words_left_out: 2, lines: [
	{ qty: 2, product: 'Widget ' + EVIL, size: '12 x 24', priced: true }, { qty: null, product: '[other item]', size: '', priced: false } ] };
const ROW = { id: 41, number: 'Est·K7Q2P', customer: 'Customer·AB12C', created: '2026-01-05 10:00:00', test: true, state: 'Not sent', sent: false, accepted: false };
const HOLDERS = '<p class="zest-w-pv-note" data-zest-pv-note hidden></p><section class="zest-pvt" id="zest-pvt" hidden></section>';
const LISTS = '<div class="zest-w-panel" data-panel="open"><div class="zest-w-list" id="zest-open-list"></div></div><div class="zest-w-panel" data-panel="history"><div class="zest-w-list" id="zest-history-list"></div></div>';

/** The panel on a page, with what the test needs to press and read. */
function onPage( { holders = HOLDERS } = {} ) {
	const page = new Page();
	page.document.body.innerHTML = '<div id="zest-widget">' + holders + '</div>';
	page.load( 'privacy-view.js' );
	const at = id => page.document.getElementById( id );
	const ui = {
		page, at, V: page.window.ZESTPrivacyView, reloads: 0,
		say: () => at( 'zest-pvt-status' ).textContent,
		sent: a => page.calls.filter( c => c.action === a ),
		press: async e => { ( typeof e === 'string' ? at( e ) : e ).fire( 'click' ); await settled(); },
		wait: async ms => { for ( let t = 0; t < ms; t += 1500 ) { page.tick( 1500 ); await settled(); } },
		type: words => { at( 'zest-pvt-text' ).value = words; at( 'zest-pvt-text' ).fire( 'input' ); },
		mine: rows => ui.V.tests( { tests: rows }, () => { ui.reloads++; } ),
		row: what => at( 'zest-pvt-mine' ).querySelector( '[data-pvt-do="' + what + '"]' )
	};
	return ui;
}
/** The panel with a dictation read and shown. */
async function readOne() {
	const ui = onPage();
	ui.mine( [] );
	Object.assign( ui.page.replies, { zest_pv_parse: { job_id: '7', status: 'queued' }, zest_pv_status: { status: 'done', review: REVIEW } } );
	ui.type( 'Estimate for Alex: 2 widgets 12x24' );
	await ui.press( 'zest-pvt-read' );
	return ui;
}
const lost = kind => ( { kind, fail: { message: 'The server took too long to answer. Try again.' } } );
const no = message => ( { kind: 'app', fail: { message } } );

test( 'without a holder in the page there is no panel, and nothing is asked', () => {
	const ui = onPage( { holders: '<p class="zest-w-pv-note">Privacy View</p>' } );
	ui.mine( [ ROW ] );
	assert.equal( ui.at( 'zest-pvt-text' ), null );
	assert.equal( ui.page.document.querySelector( '.zest-w-pv-note' ).textContent, 'Privacy View' );
	assert.deepEqual( ui.page.calls, [] );
} );

test( 'the panel writes its own words into the two holders, once, whenever the page brings them', () => {
	const ui = onPage();
	assert.ok( ! ui.at( 'zest-pvt' ).hidden );
	assert.match( ui.page.document.querySelector( '.zest-w-pv-note' ).textContent, /test estimates are made below/ );
	assert.ok( ! ui.page.document.querySelector( '.zest-w-pv-note' ).hidden );
	assert.match( ui.at( 'zest-pvt' ).textContent, /stays on this site, and only you and your administrator see it/ );
	assert.ok( ui.at( 'zest-pvt-next' ).hidden && ui.at( 'zest-pvt-review' ).hidden && ui.at( 'zest-pvt-mine' ).hidden );
	ui.type( 'words' );
	ui.page.document.on.filter( l => l.type === 'zdz_widgets_rendered' ).forEach( l => l.fn( {} ) );
	assert.equal( ui.at( 'zest-pvt-text' ).value, 'words', 'not drawn over what was typed' );
	ui.page.document.body.innerHTML = '<div id="zest-widget">' + HOLDERS + '</div>';
	ui.page.document.on.filter( l => l.type === 'zdz_widgets_rendered' ).forEach( l => l.fn( {} ) );
	assert.ok( ui.at( 'zest-pvt-text' ), 'a page drawn again gets it again' );
} );

test( 'nothing typed: nothing asked', async () => {
	const ui = onPage();
	await ui.press( 'zest-pvt-read' );
	assert.match( ui.say(), /Write the test estimate first/ );
	assert.equal( ui.page.document.activeElement, ui.at( 'zest-pvt-text' ) );
	assert.deepEqual( ui.page.calls, [] );
} );

test( 'a dictation is sent with its two fields, asked after, and shown as the server says it', async () => {
	const ui = onPage();
	let n = 0;
	Object.assign( ui.page.replies, { zest_pv_parse: { job_id: '7', status: 'queued' }, zest_pv_status: () => ( [ { status: 'queued' }, { status: 'running' } ][ n++ ] || { status: 'done', review: REVIEW } ) } );
	ui.type( 'Estimate for Alex' );
	await ui.press( 'zest-pvt-read' );
	const [ asked ] = ui.sent( 'zest_pv_parse' );
	assert.deepEqual( Object.keys( asked ).sort(), [ 'action', 'client_key', 'nonce', 'text' ] );
	assert.match( asked.client_key, /^[A-Za-z0-9]{12,40}$/ );
	assert.match( ui.say(), /Waiting to be read/ );
	await ui.press( 'zest-pvt-read' );
	assert.equal( ui.sent( 'zest_pv_parse' ).length, 1, 'one reading at a time' );
	await ui.wait( 1500 );
	assert.match( ui.say(), /Reading your notes/ );
	assert.ok( ui.at( 'zest-pvt-next' ).hidden );
	await ui.wait( 1500 );
	assert.deepEqual( ui.sent( 'zest_pv_status' )[ 0 ], { action: 'zest_pv_status', nonce: 'page-nonce', job_id: '7' } );
	assert.ok( ! ui.at( 'zest-pvt-next' ).hidden, 'it may be made now' );
	const said = ui.at( 'zest-pvt-review' );
	assert.equal( said.querySelector( 'img' ), null, 'a product is text' );
	assert.deepEqual( said.querySelectorAll( 'tbody tr' ).map( r => r.querySelectorAll( 'td' ).map( c => c.textContent ) ),
		[ [ '2', 'Widget ' + EVIL, '12 x 24', 'Yes' ], [ '', '[other item]', '', 'None' ] ] );
	assert.match( said.textContent, /2 lines of words are not shown/ );
	assert.ok( ! /\$|Amount|Total/.test( said.textContent ), 'no amount' );
	await ui.wait( 6000 );
	assert.equal( ui.sent( 'zest_pv_status' ).length, 3, 'read: not asked after any more' );
} );

test( 'a question about the reading that got no answer is asked again; a refusal ends it; so do six minutes', async () => {
	const ui = onPage();
	let n = 0;
	Object.assign( ui.page.replies, { zest_pv_parse: { job_id: '7' }, zest_pv_status: () => ( n++ ? { status: 'failed', message: 'Those notes could not be worked through just now. Try again.' } : lost( 'timeout' ) ) } );
	ui.type( 'Estimate' );
	await ui.press( 'zest-pvt-read' );
	await ui.wait( 1500 );
	assert.equal( ui.sent( 'zest_pv_status' ).length, 2 );
	assert.match( ui.say(), /could not be worked through/ );
	assert.ok( ui.at( 'zest-pvt-next' ).hidden );
	ui.page.replies.zest_pv_status = Object.assign( no( 'Not available in Privacy View.' ), { kind: 'auth' } );
	await ui.press( 'zest-pvt-read' );
	assert.equal( ui.say(), 'Not available in Privacy View.' );
	const asked = ui.sent( 'zest_pv_status' ).length;
	await ui.wait( 3000 );
	assert.equal( ui.sent( 'zest_pv_status' ).length, asked, 'over' );
	ui.page.replies.zest_pv_status = { status: 'running' };
	await ui.press( 'zest-pvt-read' );
	await ui.wait( 366000 );
	assert.match( ui.say(), /taking too long/ );
	const total = ui.sent( 'zest_pv_status' ).length - asked;
	assert.ok( total > 100 && total < 150, 'every 1.5 s, then every 3 s: ' + total );
} );

test( 'the same press sent again after a lost answer has the same key; other words, or an answer, have another', async () => {
	const ui = onPage();
	const key = () => ui.sent( 'zest_pv_parse' ).pop().client_key;
	ui.page.replies.zest_pv_parse = lost( 'offline' );
	ui.type( 'Estimate' );
	await ui.press( 'zest-pvt-read' );
	const first = key();
	await ui.press( 'zest-pvt-read' );
	assert.equal( key(), first, 'the same press' );
	ui.type( 'Estimate two' );
	await ui.press( 'zest-pvt-read' );
	assert.notEqual( key(), first, 'other words' );
	const third = key();
	ui.page.replies.zest_pv_parse = no( "Today's test estimates are used up." );
	await ui.press( 'zest-pvt-read' );
	assert.equal( key(), third );
	assert.equal( ui.say(), "Today's test estimates are used up." );
	await ui.press( 'zest-pvt-read' );
	assert.notEqual( key(), third, 'it was answered: this is a new press' );
} );

test( 'made: from the reading alone, once', async () => {
	const ui = await readOne();
	let answer;
	ui.page.replies.zest_pv_create = () => new Promise( r => { answer = r; } );
	await ui.press( 'zest-pvt-create' );
	await ui.press( 'zest-pvt-create' );
	assert.deepEqual( ui.sent( 'zest_pv_create' ), [ { action: 'zest_pv_create', nonce: 'page-nonce', job_id: '7' } ], 'a second press while it is made asks nothing' );
	answer( { estimate_id: 41, number: EVIL, review: REVIEW } );
	await settled();
	assert.ok( ui.at( 'zest-pvt-next' ).hidden, 'a reading makes one estimate' );
	assert.match( ui.at( 'zest-pvt-review' ).textContent, /Test estimate #<img .*, made/ );
	assert.equal( ui.at( 'zest-pvt-review' ).querySelector( 'img' ), null );
	assert.match( ui.say(), /^Made\./ );
	assert.equal( ui.reloads, 1, 'the open list brings it' );
	await ui.press( 'zest-pvt-create' );
	assert.equal( ui.sent( 'zest_pv_create' ).length, 1 );
} );

test( 'a refusal leaves Create there; a lost answer takes it away and says where to look', async () => {
	const ui = await readOne();
	ui.page.replies.zest_pv_create = no( 'Every line of a test estimate needs a price.' );
	await ui.press( 'zest-pvt-create' );
	assert.equal( ui.say(), 'Every line of a test estimate needs a price.' );
	assert.ok( ! ui.at( 'zest-pvt-next' ).hidden );
	assert.equal( ui.reloads, 0 );
	for ( const kind of [ 'timeout', 'server', 'response', 'offline' ] ) {
		const one = await readOne();
		one.page.replies.zest_pv_create = lost( kind );
		await one.press( 'zest-pvt-create' );
		assert.match( one.say(), /may have been made anyway\. Look at your test estimates below/, kind );
		assert.ok( one.at( 'zest-pvt-next' ).hidden, kind );
		assert.equal( one.reloads, 1, kind );
		await one.press( 'zest-pvt-create' );
		assert.equal( one.sent( 'zest_pv_create' ).length, 1, kind );
	}
} );

test( 'each of its own: looked at, sent until it went, removed until it was accepted', async () => {
	const ui = onPage();
	const does = () => ui.at( 'zest-pvt-mine' ).querySelectorAll( '.zest-pvt-row' ).map( r => [ r.querySelector( '.zest-w-pv-test' ).textContent, ...r.querySelectorAll( 'button' ).map( b => b.getAttribute( 'data-pvt-do' ) ) ] );
	ui.mine( [ ROW, { ...ROW, id: 42, sent: true }, { ...ROW, id: 43, sent: true, accepted: true, number: EVIL } ] );
	assert.deepEqual( does(), [ [ 'Not sent', 'look', 'send', 'remove' ], [ 'Sent', 'look', 'remove' ], [ 'Accepted', 'look' ] ] );
	assert.equal( ui.at( 'zest-pvt-mine' ).querySelector( 'img' ), null );
	assert.equal( ui.row( 'send' ).getAttribute( 'aria-label' ), 'Send to my administrator, test estimate #Est·K7Q2P' );

	let answer;
	ui.page.replies.zest_pv_send = () => new Promise( r => { answer = r; } );
	await ui.press( ui.row( 'send' ) );
	await ui.press( ui.row( 'remove' ) );
	assert.deepEqual( ui.page.calls, [ { action: 'zest_pv_send', nonce: 'page-nonce', estimate_id: '41' } ], 'one thing at a time' );
	answer( { sent: true, to: 'admin' } );
	await settled();
	assert.equal( ui.say(), 'Sent to your administrator only.' );
	assert.equal( ui.reloads, 1 );

	ui.page.replies.zest_pv_send = lost( 'server' );
	await ui.press( ui.row( 'send' ) );
	assert.match( ui.say(), /may have been sent anyway\. Ask your administrator/ );
	assert.equal( ui.reloads, 2, 'what became of it is read again' );
	ui.page.replies.zest_pv_send = no( 'The test estimate was just sent. Try again in a minute.' );
	await ui.press( ui.row( 'send' ) );
	assert.equal( ui.say(), 'The test estimate was just sent. Try again in a minute.' );
	assert.equal( ui.reloads, 2 );

	ui.page.replies.zest_pv_remove = { removed: true };
	const b = ui.row( 'remove' );
	b.focus();
	await ui.press( b );
	assert.deepEqual( ui.sent( 'zest_pv_remove' ), [ { action: 'zest_pv_remove', nonce: 'page-nonce', estimate_id: '41' } ] );
	assert.equal( ui.say(), 'Removed.' );
	ui.mine( [] );
	assert.ok( ui.at( 'zest-pvt-mine' ).hidden );
	assert.equal( ui.page.document.activeElement, ui.at( 'zest-pvt-read' ), 'the button that was pressed is gone' );
} );

test( 'Look opens the look-only sheet: what was made, and no follow-up', async () => {
	const ui = onPage();
	const sheets = [];
	ui.page.window.ZDZ.ui.sheet = o => { const el = ui.page.document.createElement( 'div' ); el.innerHTML = o.body; sheets.push( el ); return { el }; };
	ui.page.replies.zest_pv_estimate = { estimate: { number: 'Est·K7Q2P', test: true, customer: 'Customer·AB12C', lines: [ { qty: 1, words: true } ], review: REVIEW, followup: { words: 'x' } } };
	ui.mine( [ ROW ] );
	await ui.press( ui.row( 'look' ) );
	assert.deepEqual( ui.page.calls, [ { action: 'zest_pv_estimate', nonce: 'page-nonce', id: '41' } ] );
	assert.match( sheets[ 0 ].textContent, /What was made.*Test Customer Alex.*12 x 24/s );
	assert.ok( ! /Follow-up/.test( sheets[ 0 ].textContent ) );
	assert.equal( sheets[ 0 ].querySelector( 'button' ), null, 'nothing there changes anything' );
	assert.match( ui.V._html( { number: 'x', lines: [ { qty: 1 } ] } ), /Follow-up/, 'any other estimate as before' );
} );

/* ── the open list ───────────────────────────────────────────────────── */

async function list( { data, pv = false, followups = true, solo = '' } ) {
	const page = new Page();
	if ( solo ) { page.window.zestWidget.solo = solo; }
	page.document.body.innerHTML = '<div id="zest-widget">' + ( pv ? HOLDERS : '' ) + LISTS + '</div>';
	if ( pv ) { page.window.zestWidget.privacyView = '1'; page.load( 'privacy-view.js' ); }
	if ( followups ) { page.window.ZESTFollowup = { decorate: ( el, d ) => { page.decorated = d; } }; }
	page.replies.zest_list_open = data;
	page.load( 'widget.js' );
	await settled();
	return { page, el: page.document.getElementById( 'zest-open-list' ) };
}
const real = { id: 5, customer: 'Morgan Example', number: '1001', status: 'created', items: 1 };
const forAdmin = { id: 41, customer: 'Test Customer ' + EVIL, number: 'TEST-260105-7', status: 'created', items: 2, test: true, state: 'Not sent', sent: false, accepted: false };

test( 'the administrator has them folded at the foot of Open, apart from the rows', async () => {
	const { page, el } = await list( { data: { rows: [ real ], tests: [ forAdmin ], followups: {} } } );
	const fold = el.querySelector( '.zest-fu-tests' );
	assert.equal( fold.querySelector( 'summary' ).textContent, 'Test estimates (1)' );
	assert.ok( ! fold.open );
	assert.deepEqual( fold.querySelectorAll( '.zest-row' ).map( r => r.getAttribute( 'data-id' ) ), [ '41' ] );
	assert.equal( fold.querySelector( '.zest-badge' ).textContent, 'Not sent' );
	assert.equal( fold.querySelector( '.zest-fu-strip' ), null, 'nothing to follow up' );
	assert.equal( el.querySelector( 'img' ), null );
	assert.equal( el.querySelectorAll( '.zest-fu-card' ).length, 1 );
	assert.deepEqual( page.decorated.rows.map( r => r.id ), [ 5 ] );

	fold.open = true;
	fold.fire( 'toggle' );
	page.document.getElementById( 'zest-widget' ).dispatchEvent( { type: 'zest_open_changed' } );
	await settled();
	assert.equal( page.calls.filter( c => c.action === 'zest_list_open' ).length, 2, 'read again when one was accepted or removed' );
	assert.ok( el.querySelector( '.zest-fu-tests' ).open, 'still open' );
} );

test( 'with no other estimate they are still there; with none there is no group', async () => {
	const alone = await list( { data: { rows: [], tests: [ forAdmin ], followups: {} } } );
	assert.match( alone.el.textContent, /Nothing here yet\..*Test estimates \(1\)/ );
	const none = await list( { data: { rows: [ real ], followups: {} } } );
	assert.equal( none.el.querySelector( '.zest-fu-tests' ), null );
	const plain = await list( { data: { rows: [] }, followups: false } );
	assert.equal( plain.el.textContent, 'Nothing here yet.' );
} );

test( 'one person finds the button that fills an empty list', async () => {
	const { page, el } = await list( { data: { rows: [] }, followups: false, solo: '1' } );
	assert.equal( el.textContent, 'No open estimates.New estimate' );
	let pressed = 0;
	const tab = page.document.createElement( 'button' );
	tab.setAttribute( 'data-tab', 'new' );
	tab.addEventListener( 'click', () => { pressed++; } );
	page.document.getElementById( 'zest-widget' ).appendChild( tab );
	el.querySelector( '[data-first]' ).fire( 'click' );
	assert.equal( pressed, 1 );
} );

test( 'the account has them in its panel, never on the list, and the widget itself asks for nothing but the lists', async () => {
	const { page, el } = await list( { pv: true, data: { rows: [ { ...real, customer: 'Customer·AB12C' } ], tests: [ ROW ], followups: { read_only: true } } } );
	assert.equal( el.querySelector( '.zest-fu-tests' ), null );
	assert.deepEqual( el.querySelectorAll( '.zest-row' ).map( r => r.getAttribute( 'data-id' ) ), [ '5' ] );
	const mine = page.document.getElementById( 'zest-pvt-mine' );
	assert.equal( mine.querySelectorAll( '.zest-pvt-row' ).length, 1 );
	page.replies.zest_pv_remove = { removed: true };
	page.replies.zest_list_open = { rows: [], followups: { read_only: true } };
	mine.querySelector( '[data-pvt-do="remove"]' ).fire( 'click' );
	await settled();
	assert.deepEqual( page.calls.map( c => c.action ), [ 'zest_list_open', 'zest_pv_remove', 'zest_list_open' ] );
	assert.ok( mine.hidden, 'the list that was read again has it no more' );
} );

test( 'the Jobs app offers to send a real estimate as a job, never a test one', async () => {
	const { page, el } = await list( { data: { rows: [ real ], tests: [ forAdmin ], followups: {} } } );
	page.window.zjob = { ajaxurl: '/x', nonce: 'n', canHandoff: '1' };
	let drawn;   // what the script does when the page changed
	globalThis.MutationObserver = class { constructor( fn ) { drawn = fn; } observe() {} };
	try { page.load( '../../../jobs/assets/js/estimate-bridge.js' ); } finally { delete globalThis.MutationObserver; }
	const offers = () => el.querySelectorAll( '.zjobx-send' ).map( b => b.getAttribute( 'data-id' ) );
	assert.deepEqual( offers(), [ '5' ] );
	// An opened estimate has a place for it; the sheet of a test one has none (drawn below without it).
	const sheetOf = page.document.createElement( 'div' );
	sheetOf.innerHTML = '<div class="zest-beside" data-estimate="5"></div>';
	page.document.body.appendChild( sheetOf );
	drawn();
	drawn();
	page.tick( 100 );
	assert.equal( sheetOf.querySelectorAll( '.zjobx-send-sheet' ).length, 1, 'once, however often the page changes' );
} );

/* ── the administrator's sheet ───────────────────────────────────────── */

async function sheet( about ) {
	const page = new Page();
	page.window.open = url => page.opened.push( url );
	page.document.body.innerHTML = '<div id="zest-widget">' + LISTS + '</div>';
	page.load( 'dashboard.js' );
	let changed = 0;
	page.document.getElementById( 'zest-widget' ).addEventListener( 'zest_open_changed', () => { changed++; } );
	page.replies.zest_line_edits_load = { fail: { code: 'pv_test', message: 'A test estimate cannot be changed. Make a new one.', test: about } };
	page.window.ZESTDash.openEstimate( 41, 'TEST-260105-7' );
	await settled();
	const body = () => page.document.querySelector( '.zest-sheet-body' );
	return { page, body, changed: () => changed, press: async label => { const b = body().querySelectorAll( 'button' ).find( x => x.textContent === label ); assert.ok( b, 'there is ' + label ); b.fire( 'click' ); await settled(); },
		labels: () => body().querySelectorAll( 'button' ).map( b => b.textContent ) };
}
const ABOUT = { id: 41, number: 'TEST-260105-7', customer: 'Test Customer ' + EVIL, state: 'Sent', paper: 'https://example.com/?zest_doc=41', may_accept: true, may_remove: true };

test( 'its sheet has the paper, the customer\'s yes and Remove, and nothing that edits, sends or bills', async () => {
	const s = await sheet( ABOUT );
	assert.deepEqual( s.labels(), [ 'Open the paper', 'Accept as the customer', 'Remove' ] );
	assert.equal( s.body().querySelector( 'img' ), null );
	assert.match( s.body().textContent, /#TEST-260105-7, Sent.*only the two of you see it/ );
	await s.press( 'Open the paper' );
	assert.deepEqual( s.page.opened, [ 'https://example.com/?zest_doc=41' ] );
	const bare = await sheet( { ...ABOUT, may_accept: false, may_remove: false } );
	assert.deepEqual( bare.labels(), [ 'Open the paper' ] );
} );

test( 'saying yes and removing are asked first, sent with the one field, and the list is read again', async () => {
	const s = await sheet( ABOUT );
	await s.press( 'Accept as the customer' );
	assert.equal( s.page.last( 'zest_pv_accept' ), null, 'asked first' );
	await s.press( 'Cancel' );
	await s.press( 'Accept as the customer' );
	s.page.replies.zest_pv_accept = { fail: { message: 'That could not be recorded just now. Try again.' } };
	await s.press( 'Yes, accept it' );
	assert.match( s.body().textContent, /could not be recorded/ );
	assert.equal( s.changed(), 0 );
	s.page.replies.zest_pv_accept = { accepted: true };
	await s.press( 'Accept as the customer' );
	await s.press( 'Yes, accept it' );
	assert.deepEqual( s.page.last( 'zest_pv_accept' ), { action: 'zest_pv_accept', nonce: 'page-nonce', estimate_id: 41 } );
	assert.equal( s.changed(), 1 );
	assert.equal( s.page.calls.filter( c => c.action === 'zest_line_edits_load' ).length, 2, 'drawn again as it now stands' );

	await s.press( 'Remove' );
	assert.equal( s.page.last( 'zest_pv_remove' ), null );
	s.page.replies.zest_pv_remove = { removed: true };
	await s.press( 'Yes, remove it' );
	assert.deepEqual( s.page.last( 'zest_pv_remove' ), { action: 'zest_pv_remove', nonce: 'page-nonce', estimate_id: 41 } );
	assert.equal( s.body(), null, 'the sheet is closed' );
	assert.equal( s.changed(), 2 );
} );
