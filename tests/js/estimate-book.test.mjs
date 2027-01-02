/*
 * The owner's lists in Estimates (assets/js/book.js): which rows a count means, what a row and the summary line say, and
 * the list as it is drawn, filtered, paged and read again. Run: node --test tests/js/estimate-book.test.mjs
 * The page's own script is loaded as it ships, over a small stand-in for the page.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const SRC = readFileSync( fileURLToPath( new URL( '../../zorderz-apps/apps/estimate/assets/js/book.js', import.meta.url ) ), 'utf8' );

class El {
	constructor( tag ) { Object.assign( this, { tag, children: [], attrs: {}, on: {}, className: '', html: '', text: '', value: '', parent: null } ); }
	get innerHTML() { return this.html; }
	set innerHTML( v ) { this.html = String( v ); this.children = []; }
	get textContent() { return this.text; }
	set textContent( v ) { this.text = String( v ); }
	appendChild( c ) { this.children.push( c ); c.parent = this; return c; }
	insertBefore( c, ref ) { const i = ref ? this.children.indexOf( ref ) : -1; this.children.splice( i < 0 ? this.children.length : i, 0, c ); c.parent = this; return c; }
	setAttribute( k, v ) { this.attrs[ k ] = String( v ); }
	getAttribute( k ) { return this.attrs[ k ] ?? null; }
	addEventListener( t, fn ) { ( this.on[ t ] ||= [] ).push( fn ); }
	fire( t, target ) { ( this.on[ t ] || [] ).forEach( ( fn ) => fn( { type: t, target, preventDefault() {} } ) ); }
	contains() { return false; }
	querySelector() { return null; }
	querySelectorAll() { return []; }
}
/** Something pressed inside a list: it answers closest() for the classes it stands for. */
const pressed = ( attrs, ...classes ) => ( { getAttribute: ( k ) => attrs[ k ] ?? null, closest( s ) { return classes.includes( s ) ? this : null; } } );

function load( { answer, cfg = {} } = {} ) {
	const asked = [], opened = [], decorated = [];
	const win = {
		zestWidget: { nonce: 'n', book: '1', invoiceView: 'https://example.com/?zest_inv=', ...cfg },
		open: ( url ) => opened.push( url ),
		ZDZ: { ui: { money: ( n ) => '$' + Number( n ).toFixed( 2 ), ajax: ( a, b ) => { asked.push( [ a, b.nonce ] ); return answer ? answer( a ) : Promise.resolve( {} ); } } },
		ZESTDash: { openDocument: ( kind, ref, done ) => opened.push( { kind, ref, done } ) },
		ZESTFollowup: { decorate: ( el, d ) => decorated.push( d ) }
	};
	new Function( 'window', 'document', SRC )( win, { createElement: ( t ) => new El( t ), activeElement: null } );
	return { B: win.ZESTBook, _: win.ZESTBook._, asked, opened, decorated, win };
}
const settle = () => new Promise( ( r ) => setImmediate( r ) );
const est = ( o ) => ( { id: 1, customer: 'Morgan Example', number: '1001', st: 2, word: 'Sent', open: true, recent: true, declined: false, is_stub: false, total: 100, when: 'Jan 5, 2026', ...o } );
const inv = ( o ) => ( { id: '7001', customer: 'Morgan Example', number: '7001', state: 'unpaid', total: 100, paid: 0, owed: 100, ...o } );

test( 'each estimate is under the counts it belongs to', () => {
	const { _ } = load();
	const under = ( r ) => _.estimateGroups( [ { follow: {} } ] ).map( ( g ) => g[ 0 ] ).filter( ( g ) => _.inGroup( r, g ) );
	assert.deepEqual( under( est() ), [ 'open', 'recent' ] );
	assert.deepEqual( under( est( { is_stub: true, recent: false } ) ), [ 'stub' ] );
	assert.deepEqual( under( est( { declined: true, is_stub: true } ) ), [ 'declined', 'recent' ] );
	assert.deepEqual( under( est( { open: false, st: 5 } ) ), [ 'accepted', 'recent' ] );
	assert.deepEqual( under( est( { open: false, st: 6 } ) ), [ 'recent' ], 'invoiced: no longer accepted and waiting' );
	assert.deepEqual( under( est( { open: false, st: 2, word: 'Archived' } ) ), [ 'recent' ] );
	assert.deepEqual( under( est( { follow: { line: 'x', on_list: true, due: true } } ) ), [ 'open', 'follow', 'recent' ] );
	assert.deepEqual( under( est( { follow: { line: 'x', on_list: false } } ) ), [ 'resting', 'recent' ] );
} );

test( 'Follow up and Resting are there only when rows say where they stand', () => {
	const { _ } = load();
	const keys = ( rows ) => _.estimateGroups( rows ).map( ( g ) => g[ 0 ] );
	assert.deepEqual( keys( [ est() ] ), [ 'open', 'accepted', 'stub', 'declined', 'recent' ] );
	assert.deepEqual( keys( [ est( { follow: { line: 'x' } } ) ] ), [ 'open', 'follow', 'accepted', 'stub', 'declined', 'resting', 'recent' ] );
} );

test( 'an estimate counts once: an earlier version is only listed among the newest, and opens the newest', () => {
	const { _ } = load();
	const under = ( r ) => _.estimateGroups( [ { follow: {} } ], 'apart' ).map( ( g ) => g[ 0 ] ).filter( ( g ) => _.inGroup( r, g ) );
	const old = est( { id: 7, older: 9, open: false } );
	assert.deepEqual( under( old ), [ 'recent' ] );
	assert.deepEqual( under( { ...old, st: 5 } ), [ 'recent' ], 'accepted: the newest says so for all of them' );
	assert.deepEqual( under( { ...old, declined: true } ), [ 'recent' ] );
	const h = _.estimateHtml( old, true );
	assert.ok( h.includes( 'data-id="9"' ) && h.includes( 'an earlier version' ) && ! h.includes( 'data-fu-id' ), 'no follow-up of its own' );
	const all = [ old, est( { id: 9, total: 150 } ) ];
	assert.match( _.estimateSummary( { prices: true }, all, 'recent', '' ), /The 1 most recent</ );
	assert.match( _.estimateSummary( { prices: true }, all, 'open', '' ), /1 open estimate<.*\$150\.00/ );
} );

test( 'what the billing system never took is a count of its own, and in no figure', () => {
	const { _ } = load();
	const apart = est( { id: 3, apart: true, st: 1, number: '', total: 900 } ), rows = [ est(), apart ];
	const under = ( r ) => _.estimateGroups( rows ).map( ( g ) => g[ 0 ] ).filter( ( g ) => _.inGroup( r, g ) );
	assert.deepEqual( under( apart ), [ 'apart', 'recent' ] );
	assert.deepEqual( under( { ...apart, is_stub: true } ), [ 'apart', 'recent' ], 'nor is it under Needs pricing' );
	assert.deepEqual( under( { ...apart, declined: true } ), [ 'declined', 'recent' ] );
	assert.ok( ! _.estimateGroups( [ est() ] ).some( ( g ) => g[ 0 ] === 'apart' ), 'no such count while there is none' );
	assert.ok( _.estimateGroups( [ est() ], 'apart' ).some( ( g ) => g[ 0 ] === 'apart' ), 'but it stays while somebody looks at it' );
	const open = _.estimateSummary( { prices: true }, rows, 'open', '' );
	assert.ok( open.includes( '1 open estimate<' ) && open.includes( '$100.00' ) && ! open.includes( '900' ) );
	assert.match( _.estimateSummary( { prices: true }, rows, 'apart', '' ), /1 estimate is not in the billing system.*in no figure here/ );
} );

test( 'under the open figure stands what it leaves out, and nothing when it leaves out nothing', () => {
	const { _ } = load();
	const say = ( d, rows, find = '' ) => _.estimateSummary( { prices: true, ...d }, rows, 'open', find );
	const s = say( { left: { done: 2, gone: 1 } }, [ est(), est( { id: 3, apart: true } ) ] );
	assert.ok( s.includes( 'Each estimate is counted once. Left out: 2 accepted or invoiced &middot; 1 deleted or archived in the billing system &middot; 1 the billing system has not taken' ), s );
	assert.ok( ! say( {}, [ est() ] ).includes( 'Left out' ) );
	assert.ok( ! say( { left: { done: 2 } }, [ est() ], 'morgan' ).includes( 'Left out' ), 'it is of the whole list' );
	assert.ok( ! _.estimateSummary( { left: { done: 2 } }, [ est() ], 'recent', '' ).includes( 'Left out' ) );
} );

test( 'the box finds every word typed, anywhere in the row', () => {
	const { _ } = load();
	const r = est( { sp_code: 'AB', area: 'Springfield', main_item: 'Widget 12x24' } );
	for ( const q of [ '', 'morgan', '#1001', 'ab spring', '12X24', ' example  widget ' ] ) { assert.ok( _.estimateMatches( r, q ), q ); }
	assert.ok( ! _.estimateMatches( r, 'morgan northtown' ) );
	assert.ok( _.invoiceMatches( inv( { sp: 'CD', area: 'Northtown', item: 'Widget' } ), 'cd widget 7001' ) );
} );

test( 'a row says who, where and what, and never passes a code off as the salesperson', () => {
	const { B, _ } = load();
	const h = _.estimateHtml( est( { sp_code: 'AB', area: 'Springfield', main_item: 'Widget', more_items: 2 } ), true );
	for ( const w of [ 'data-id="1"', 'data-fu-id="1"', '>AB<', '>Springfield<', 'Widget', '+2 more', '#1001', 'Jan 5, 2026', '$100.00', '>Sent<' ] ) { assert.ok( h.includes( w ), w ); }
	assert.ok( B.facts( { sp_code: 'CD', sp_entered: true } ).includes( 'Entered by' ) );
	assert.ok( B.facts( { sp_code: 'CD', sp_copy: true } ).includes( 'per billing' ) );
	assert.equal( B.facts( {} ), '' );
	const fb = _.estimateHtml( est( { id: 'fb601', fb_only: true, billing_id: '601' } ), true );
	assert.ok( fb.includes( 'data-bill="601"' ) && fb.includes( 'made in billing' ) );
	assert.ok( ! /data-id=|data-fu-id=/.test( fb ), 'not a row of this app: no editor, no follow-up' );
	assert.ok( ! _.estimateHtml( est(), false ).includes( '$' ), 'no amount for someone who sees none' );
	assert.ok( _.estimateHtml( est( { is_stub: true, total: 0 } ), true ).includes( 'No price' ) );
} );

test( 'words from the server are text, never markup', () => {
	const { _ } = load();
	const bad = '<img src=x onerror=1>"';
	const all = _.estimateHtml( est( { customer: bad, number: bad, area: bad, main_item: bad, sp_code: bad, word: bad, when: bad } ), true )
		+ _.invoiceHtml( inv( { id: bad, customer: bad, number: bad, sp: bad, area: bad, item: bad, issued_text: bad, due_text: bad, overdue: true } ) )
		+ _.estimateSummary( { prices: true }, [], 'open', bad );
	assert.ok( ! all.includes( '<img' ) );
} );

test( 'the summary line', () => {
	const { _ } = load();
	const rows = [ est(), est( { id: 2, st: 3, total: 50 } ), est( { id: 3, st: 1 } ), est( { id: 4, follow: { line: 'x', on_list: false } } ), est( { id: 5, open: false, st: 5, total: 900 } ) ];
	const s = _.estimateSummary( { prices: true }, rows, 'open', '' );
	for ( const w of [ '3 open estimates', '$250.00', '1 viewed by the customer', '1 not sent yet', '1 resting, not counted here' ] ) { assert.ok( s.includes( w ), w ); }
	assert.ok( _.estimateSummary( { prices: true }, rows, 'accepted', '' ).includes( '1 accepted estimate</strong>, not invoiced yet' ) );
	assert.ok( ! _.estimateSummary( { prices: false }, rows, 'open', '' ).includes( '$' ) );
	assert.ok( _.estimateSummary( { prices: true, more: true }, rows, 'open', 'ab' ).includes( 'Older ones are not listed' ) );
} );

test( 'what is said about the estimates made in the billing system', () => {
	const { _ } = load();
	assert.equal( _.billingWords( null, 0, 'open' ), '', 'no billing system: nothing' );
	assert.match( _.billingWords( { n: 0, why: 'read_failed' }, 0, 'open' ), /could not be read just now/ );
	assert.match( _.billingWords( { n: 0, why: 'no_copy' }, 0, 'open' ), /keeps no copy/ );
	const w = _.billingWords( { n: 9, days: 400, as_of_text: 'Jan 20, 4:00 pm', cut: true }, 1, 'open' );
	assert.match( w, /^1 estimate here was made in the billing system, not in this app \(those of the last 13 months\)/ );
	assert.match( w, /last updated Jan 20, 4:00 pm\. There are more open ones/ );
	assert.ok( ! /13 months|more open ones/.test( _.billingWords( { n: 9, days: 400, cut: true }, 2, 'recent' ) ) );
	// None of them on the list: the line names the place itself, for there is no sentence before it to point back to.
	assert.equal( _.billingWords( { n: 0, days: 400 }, 0, 'open' ), 'Estimates made in the billing system come from this site\'s copy.' );
	assert.match( _.billingWords( { n: 0, days: 400, as_of_text: 'Jan 20, 4:00 pm' }, 0, 'open' ), /^Estimates made in the billing system come from this site's copy, last updated Jan 20, 4:00 pm\.$/ );
} );

test( 'each invoice is under the counts it belongs to, and says what is paid and owed', () => {
	const { _ } = load();
	const under = ( r ) => [ 'owed', 'unpaid', 'deposit', 'part', 'overdue', 'paid', 'draft', 'all' ].filter( ( v ) => _.inView( r, v ) );
	assert.deepEqual( under( inv( { overdue: true } ) ), [ 'owed', 'unpaid', 'overdue', 'all' ] );
	assert.deepEqual( under( inv( { state: 'deposit', paid: 10, owed: 90 } ) ), [ 'owed', 'deposit', 'all' ] );
	assert.deepEqual( under( inv( { state: 'paid', paid: 100, owed: 0 } ) ), [ 'paid', 'all' ] );
	assert.deepEqual( under( inv( { state: 'draft' } ) ), [ 'draft', 'all' ], 'a draft owes nothing yet' );
	assert.deepEqual( _.payWords( inv( { state: 'deposit', paid: 10, owed: 90 } ) ), [ 'Deposit paid $10.00 (10%)', '$90.00 owed' ] );
	assert.deepEqual( _.payWords( inv( { state: 'part', paid: 50, owed: 50 } ) ), [ 'Paid $50.00 (50%)', '$50.00 owed' ] );
	assert.deepEqual( _.payWords( inv( { state: 'paid', paid: 100, owed: 0, paid_on_text: 'Jan 6, 2026' } ) ), [ 'Paid in full on Jan 6, 2026', '' ] );
	assert.deepEqual( _.payWords( inv( { state: 'paid', paid: 0, owed: 0 } ) ), [ 'Nothing owed', '' ], 'never a payment it cannot see' );
	assert.ok( _.invoiceHtml( inv( { state: 'paid', paid: 0, owed: 0 } ) ).includes( 'width:100%' ) );
	const s = _.invoiceSummary( { more_owed: true }, [ inv( { overdue: true } ), inv( { state: 'deposit', paid: 10, owed: 90 } ), inv( { state: 'draft' } ) ], '' );
	for ( const w of [ 'At least 2 invoices owe $190.00', '1 with a deposit paid', '1 overdue ($100.00)' ] ) { assert.ok( s.includes( w ), w ); }
} );

test( 'the list opens on Open, is narrowed by the box, paged, and decorated with its follow-ups', async () => {
	const rows = Array.from( { length: 70 }, ( v, i ) => est( { id: i + 1, number: String( 2000 + i ) } ) ).concat( est( { id: 99, number: '9999', open: false, st: 5 } ) );
	const t = load( { answer: () => Promise.resolve( { rows, prices: true, billing: null, followups: { can_send: true } } ) } );
	const panel = new El( 'div' ), list = new El( 'div' );
	panel.appendChild( list );
	panel.querySelector = () => list;
	t.B.history( panel );
	await settle();
	assert.deepEqual( t.asked, [ [ 'zest_book_estimates', 'n' ] ] );
	const count = () => ( list.html.match( /zest-bk-item/g ) || [] ).length;
	assert.equal( count(), 60 );
	assert.ok( list.html.includes( 'Show 10 more (10 left)' ) && ! list.html.includes( '9999' ) );
	assert.equal( t.decorated.length, 1 );
	list.fire( 'click', pressed( {}, '.zest-bk-more' ) );
	assert.equal( count(), 70 );
	const head = panel.children[ 0 ], box = head.children[ 0 ].children[ 0 ], chips = head.children[ 1 ];
	chips.fire( 'click', pressed( { 'data-bk': 'accepted' }, '.zest-bk-chip' ) );
	assert.equal( count(), 1 );
	box.value = 'nobody';
	box.fire( 'input', box );
	assert.ok( list.html.includes( 'Nothing matches “nobody” under Accepted' ) );
	box.value = '<img src=x>';
	box.fire( 'input', box );
	assert.ok( list.html.includes( '&lt;img src=x&gt;' ) && ! ( list.html + head.children.map( ( c ) => c.html ).join( '' ) ).includes( '<img' ), 'what is typed is never markup' );
	t.B.history( panel );
	await settle();
	assert.equal( t.asked.length, 1, 'opened again: drawn from what is there' );
} );

test( 'a list that cannot be read again stays, and says it is the old one', async () => {
	let ok = true;
	const t = load( { answer: () => ok ? Promise.resolve( { ready: true, copy: true, rows: [ inv() ] } ) : Promise.reject( new Error( 'Offline.' ) ) } );
	const panel = new El( 'div' );
	t.B.invoices( panel );
	await settle();
	const list = panel.children[ 1 ], foot = panel.children[ 2 ];
	assert.ok( list.html.includes( '#7001' ) );
	ok = false;
	t.B.reload();
	await settle();
	assert.ok( list.html.includes( '#7001' ) && foot.text.startsWith( 'Refresh did not get through just now' ) );
	const fresh = load( { answer: () => Promise.reject( new Error( 'Offline.<img>' ) ) } ), p2 = new El( 'div' );
	fresh.B.invoices( p2 );
	await settle();
	assert.ok( p2.children[ 1 ].html.includes( 'Offline.&lt;img&gt;' ) && p2.children[ 1 ].html.includes( 'Try again' ) );
} );

test( 'pressing a row opens the right thing, and a save reads the list again', async () => {
	const t = load( { answer: () => Promise.resolve( { ready: true, copy: true, rows: [ inv() ] } ) } );
	const panel = new El( 'div' );
	t.B.invoices( panel );
	await settle();
	const list = panel.children[ 1 ], press = ( a ) => list.fire( 'click', pressed( a, '.zest-bk-row' ) );
	press( { 'data-inv': '7001', 'data-number': '7001' } );
	assert.deepEqual( [ t.opened[ 0 ].kind, t.opened[ 0 ].ref ], [ 'invoice', { id: '7001', number: '7001' } ] );
	t.opened[ 0 ].done( false );
	assert.equal( t.asked.length, 1 );
	t.opened[ 0 ].done( true );
	assert.equal( t.asked.length, 2 );
	press( { 'data-bill': '601', 'data-number': '1002' } );
	assert.equal( t.opened[ 1 ].kind, 'estimate' );
	press( { 'data-inv': 'own12' } );
	assert.equal( t.opened[ 2 ], 'https://example.com/?zest_inv=12' );
	press( { 'data-id': '5' } );
	press( { 'data-inv': "7' OR 1" } );
	assert.equal( t.opened.length, 3, 'this app\'s estimates open in its own editor; anything that is no id opens nothing' );
} );

test( 'for somebody who works alone an invoice opens in the app, where what was paid is written down', async () => {
	const t = load( { answer: () => Promise.resolve( { ready: true, copy: true, rows: [ inv() ] } ), cfg: { solo: '1' } } ), here = [];
	t.win.ZESTDash.openEstimate = ( id, number, more ) => here.push( [ id, more ] );
	assert.ok( t._.invoiceHtml( inv( { id: 'own12', of: 5 } ) ).includes( 'data-inv="own12" data-of="5"' ) );
	assert.ok( ! t._.invoiceHtml( inv( { id: 'own12', of: 0 } ) ).includes( 'data-of' ) );
	assert.match( t._.invoiceHtml( inv( { id: 'own12', state: 'unpaid', unsent: true } ) ), /zest-badge">Not sent yet</, 'home says the same of it' );
	assert.match( t._.invoiceHtml( inv( { id: 'own12', state: 'unpaid' } ) ), /zest-badge">Sent</ );
	const panel = new El( 'div' );
	t.B.invoices( panel );
	await settle();
	const press = ( a ) => panel.children[ 1 ].fire( 'click', pressed( a, '.zest-bk-row' ) );
	press( { 'data-inv': 'own12', 'data-of': '5' } );
	assert.deepEqual( [ here[ 0 ][ 0 ], t.opened.length ], [ 5, 0 ] );
	here[ 0 ][ 1 ].closed();
	assert.equal( t.asked.length, 2, 'and the list is read again when they come back' );
	press( { 'data-inv': 'own12' } );
	assert.equal( t.opened[ 0 ], 'https://example.com/?zest_inv=12', 'one that came from no estimate here is still its paper' );
} );

test( 'for somebody who works alone History is everything and what became of it, in their words', () => {
	const { _ } = load( { cfg: { solo: '1' } } );
	assert.deepEqual( _.estimateGroups( [ est() ] ).map( ( g ) => g[ 1 ] ), [ 'All', 'Said yes', 'Said no' ] );
	assert.ok( _.inGroup( est( { open: false, st: 6 } ), 'accepted' ), 'a yes stays one when it has its invoice' );
	assert.ok( _.inGroup( est( { open: false, st: 2, declined: true } ), 'declined' ) );
	assert.equal( _.estimateSummary( { prices: true }, [ est(), est( { total: 50 } ) ], 'recent', '' ), '<strong>2 estimates</strong> &middot; $150.00' );
	assert.deepEqual( [ _.estimates.state.view, _.invoices.state.view ], [ 'recent', 'owed' ] );
} );

test( 'what one person took off the lists is counted nowhere, and has its own place, from where it comes back', () => {
	const { _ } = load( { cfg: { solo: '1' } } ), off = est( { id: 9, status: 'void', open: false, st: 5, word: 'Off the lists', total: 70 } );
	const names = ( rows, on ) => _.estimateGroups( rows, on ).map( ( g ) => g[ 1 ] );
	assert.deepEqual( [ names( [ est(), off ] ), names( [ est() ] ), names( [ est() ], 'void' ) ].map( ( n ) => n[ 3 ] ), [ 'Off the lists', undefined, 'Off the lists' ], 'there while there is one, or it is the one shown' );
	assert.deepEqual( _.estimateGroups( [ off ] ).map( ( g ) => g[ 0 ] ).filter( ( g ) => _.inGroup( off, g ) ), [ 'void' ] );
	assert.equal( _.estimateSummary( { prices: true }, [ est(), off ], 'recent', '' ), '<strong>1 estimate</strong> &middot; $100.00' );
	assert.ok( ! _.estimateHtml( off, true ).includes( 'zest-fu-strip' ), 'nobody follows up on it' );
	const team = load()._;
	assert.ok( team.inGroup( off, 'recent' ) && ! team.estimateGroups( [ off ] ).some( ( g ) => g[ 0 ] === 'void' ), 'a team\'s list is as it was' );
} );

test( 'an invoice of the Document desk says so and opens there; what the list does not hold is said', () => {
	const t = load(), { _ } = t;
	assert.ok( _.invoiceHtml( inv( { id: 'deskd_ab12', desk: true, number: 'DESK-I-0110-ABCD' } ) ).includes( '<span class="zest-badge">Document desk</span>' ) );
	assert.ok( ! _.invoiceHtml( inv() ).includes( 'Document desk' ) );
	const foot = ( d ) => _.invoiceFoot( { copy: true, connected: true, lines: true, ...d }, false );
	assert.match( foot( { desk: { state: 'read', n: 3 } } ), /3 invoices here were made at the Document desk and are not in this site's copy of the billing system yet\.$/ );
	assert.match( foot( { copy: false, connected: false, desk: { state: 'read', n: 1 } } ), /1 invoice here was made at the Document desk\.$/ );
	assert.match( foot( { desk: { state: 'unread', n: 0 } } ), /could not be read just now, so they are not in this list or its totals/ );
	assert.match( foot( { desk: { state: 'closed', n: 0 } } ), /are not in this list or its totals: the desk is off/ );
	assert.match( foot( { desk: { state: 'read', n: 0, unchecked: 2 } } ), /2 invoices of the Document desk could not be checked just now and are left out\.$/ );
	assert.doesNotMatch( foot( { desk: { state: 'none' } } ) + foot( {} ), /Document desk/ );
} );

test( 'pressing an invoice of the desk opens the desk on it', async () => {
	const t = load( { answer: () => Promise.resolve( { ready: true, rows: [ inv( { id: 'deskd_ab12', desk: true } ) ] } ) } ), panel = new El( 'div' ), apps = [];
	t.win.openApp = ( id ) => apps.push( id );
	t.B.invoices( panel );
	await settle();
	panel.children[ 1 ].fire( 'click', pressed( { 'data-inv': 'deskd_ab12', 'data-number': 'DESK-I-0110-ABCD' }, '.zest-bk-row' ) );
	assert.deepEqual( apps, [ 'document-desk' ] );
	assert.deepEqual( t.win.ZESTDeskOpen, { id: 'd_ab12', kind: 'invoice' } );
	assert.equal( t.opened.length, 0 );
} );

test( 'where the desk can open over this window, it does, and the list is read again when something was done', async () => {
	let shut, asked = 0;
	const t = load( { answer: () => { asked++; return Promise.resolve( { ready: true, rows: [ inv( { id: 'deskd_ab12', desk: true } ) ] } ); } } ), panel = new El( 'div' ), apps = [], opened = [];
	t.win.openApp = ( id ) => apps.push( id );
	t.win.ZESTDeskLayer = { open: ( what, onClose ) => { opened.push( what.doc ); shut = onClose; return true; } };
	t.B.invoices( panel );
	await settle();
	panel.children[ 1 ].fire( 'click', pressed( { 'data-inv': 'deskd_ab12', 'data-number': 'DESK-I-0110-ABCD' }, '.zest-bk-row' ) );
	assert.deepEqual( [ opened, apps ], [ [ 'd_ab12' ], [] ] );
	shut( { did: false } );
	await settle();
	assert.equal( asked, 1, 'only looked at' );
	shut( { did: true } );
	await settle();
	assert.equal( asked, 2 );
} );

test( 'an empty invoice list says why', () => {
	const { _ } = load();
	const say = ( _, d ) => { _.invoices.state.data = d; const el = { sum: new El(), chips: new El(), foot: new El(), list: new El() }; el.chips.contains = () => false; _.invoices.state.els = el; _.invoices.draw(); return el.list.html; }, why = ( d ) => say( _, d );
	assert.match( say( load( { cfg: { solo: '1' } } )._, { ready: true, rows: [] } ), /No invoices yet\. Once a job is done, .*Make the invoice.* puts it here\./, 'one person is told how one comes there' );
	assert.match( why( { ready: false, why: 'no_copy', rows: [] } ), /keeps no copy/ );
	assert.match( why( { ready: false, why: 'read_failed', rows: [] } ), /could not be read just now/ );
	assert.match( why( { ready: true, rows: [] } ), /No invoices yet/ );
	assert.match( why( { ready: true, rows: [], desk: { state: 'closed' } } ), /No invoices yet\. Invoices made at the Document desk are not in this list/ );
} );
