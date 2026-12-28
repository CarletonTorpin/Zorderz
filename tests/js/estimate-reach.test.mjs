/*
 * Send an email, Send a text and Call them, as the person uses them (assets/js/reach.js), the line and the buttons on
 * Estimates' own list (followup.js) and its folded groups (widget.js). The scripts run as they ship, over a small page.
 *
 *   - nothing goes while Undo cannot be pressed: covered, scrolled away, hidden, closed, another app in front;
 *   - an email that may have gone is never offered again: the person says whether it went;
 *   - every string from the server is text, never markup; a draft's words are values;
 *   - what the person did in the phone's own app is asked about, also after the page was drawn again.
 *
 * Run: node --test tests/js/estimate-reach.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { El, Page, settled } from './support/estimate-reach-page.mjs';

const EVIL = '<img src=x onerror="alert(1)">';
const META = {
	v: 1, max_note: 1000,
	actions: [ { kind: 'email', label: 'Send an email' }, { kind: 'text', label: 'Send a text' }, { kind: 'call', label: 'Call them' } ],
	how: {
		call: [ { code: 'talked', label: 'Talked with them' }, { code: 'voicemail', label: 'Left a message' }, { code: 'no_answer', label: 'No answer' } ],
		text: [ { code: 'sent', label: 'Sent' }, { code: 'not_sent', label: 'Did not send' } ],
		email: [ { code: 'sent', label: 'Sent it' }, { code: 'not_sent', label: 'Did not send' } ]
	},
	outcomes: [ { code: 'deciding', label: 'Still deciding', declined: false }, { code: 'not_needed', label: 'No longer needs the work', declined: true }, { code: 'other', label: 'Something else', declined: false } ]
};
const MAIL = { kind: 'email', draft_id: 77, to: 'morgan@example.com', to_label: 'Morgan Example <morgan@example.com>', first_name: 'Morgan', subject: 'Estimate 1001', body: 'Hi Morgan,\n\nAny questions?\n\nAlex',
	send: { ready: true, why: '', label: 'Send' }, unique: { close: false }, voice_state: 'full', rules_used: 2, heads_up: '' };
const TEXT = { kind: 'text', draft_id: 78, to: '+15555550142', to_label: 'Morgan Example', body: 'Hi Morgan, this is Alex.', unique: {}, voice_state: 'fallback', text_max: 480 };

/** The three buttons for estimate 501, with the panel open on `kind` (or closed). */
async function on( kind, answer, page = new Page() ) {
	if ( ! page.window.ZESTReach ) { page.load( 'reach.js' ); }
	const R = page.window.ZESTReach;
	page.document.body.innerHTML = '<div class="sheet"><div class="row">' + R.html( META ) + '</div></div>';
	const root = page.document.body.querySelector( '.row' );
	page.done = page.done || [];
	R.wire( root, { tap: { id: 501, expect: '7:tried:1:0:0' }, meta: META, name: 'estimate #1001', post: ( a, f ) => page.server( a, f ), done: r => page.done.push( r ) } );
	const ui = {
		page, root, $: s => root.querySelector( s ), $$: s => root.querySelectorAll( s ),
		press: async s => { const e = root.querySelector( s ); assert.ok( e, 'there is ' + s + ' to press' ); e.fire( 'click' ); await settled(); },
		act: a => ui.press( '[data-rc-act="' + a + '"]' ),
		acts: () => ui.$$( '[data-rc-panel] [data-rc-act]' ).map( b => b.getAttribute( 'data-rc-act' ) ),
		text: () => ui.$( '[data-rc-panel]' ).textContent,
		said: () => page.toasts.join( ' | ' )
	};
	if ( kind ) {
		page.replies.zest_reach_open = answer;
		await ui.press( '[data-rc-kind="' + kind + '"]' );
	}
	return ui;
}
/** The five seconds, and the answer. */
async function wait( ui, ms = 5000 ) { ui.page.tick( ms ); await settled(); }

test( 'the three buttons, and none where there is nothing to draw', async () => {
	const ui = await on();
	assert.deepEqual( ui.$$( '[data-rc-kind]' ).map( b => [ b.getAttribute( 'data-rc-kind' ), b.textContent, b.getAttribute( 'aria-expanded' ) ] ),
		[ [ 'email', 'Send an email', 'false' ], [ 'text', 'Send a text', 'false' ], [ 'call', 'Call them', 'false' ] ] );
	assert.ok( ui.$( '[data-rc-panel]' ).hidden );
	const R = ui.page.window.ZESTReach;
	assert.deepEqual( [ R.html( null ), R.html( {} ), R.html( { actions: [] } ) ], [ '', '', '' ] );
	assert.ok( ! R.html( { actions: [ { kind: 'call', label: EVIL } ] } ).includes( '<img' ) );
	R.wire( ui.root, { tap: { id: 501 }, meta: META, post() {} } );
	await ui.press( '[data-rc-kind="call"]' );
	assert.equal( ui.page.calls.length, 1, 'wired once, however often it is asked' );
} );

test( 'Call them dials, then asks how it went; one press records the try', async () => {
	const ui = await on( 'call', { to: '+15555550142', to_label: '(555) 555-0142', first_name: EVIL } );
	assert.deepEqual( ui.page.last( 'zest_reach_open' ), { action: 'zest_reach_open', id: 501, kind: 'call', again: '0' } );
	assert.deepEqual( ui.page.opened, [ 'tel:+15555550142' ] );
	assert.equal( ui.$( '[data-rc-panel] img' ), null, 'a name is text' );
	assert.equal( ui.$( '.zest-rc-tel' ).getAttribute( 'href' ), 'tel:+15555550142', 'the number stays a link' );
	assert.equal( ui.page.last( 'zest_fu_tap' ), null, 'nothing is recorded yet' );
	ui.page.replies.zest_fu_tap = { follow: { line: 'Tried to call today' } };
	await ui.press( '[data-rc-how="no_answer"]' );
	assert.deepEqual( ui.page.last( 'zest_fu_tap' ), { action: 'zest_fu_tap', id: 501, kind: 'call', expect: '7:tried:1:0:0' } );
	assert.equal( ui.said(), 'Tried to call: recorded on estimate #1001. Tried to call today.' );
	assert.equal( ui.page.done.length, 1, 'the row is drawn again' );
	const two = await on( 'call', { to: '+15555550142' } );
	await two.press( '[data-rc-how="voicemail"]' );
	assert.equal( two.page.last( 'zest_fu_tap' ).kind, 'voicemail' );
} );

test( 'Talked with them asks what they said', async () => {
	const ui = await on( 'call', { to: '+15555550142' } );
	await ui.press( '[data-rc-how="talked"]' );
	await ui.act( 'save-talk' );
	assert.match( ui.said(), /Pick what the customer said/ );
	const radio = v => ui.$$( 'input[type="radio"]' ).find( r => r.value === v );
	const pick = v => { ui.$$( 'input[type="radio"]' ).forEach( r => { r.checked = r.value === v; } ); radio( v ).fire( 'change' ); };
	assert.ok( ui.$( '[data-rc-declines]' ).hidden );
	pick( 'not_needed' );
	assert.ok( ! ui.$( '[data-rc-declines]' ).hidden, 'what declines it says so first' );
	pick( 'other' );
	await ui.act( 'save-talk' );
	assert.match( ui.said(), /say what they said/ );
	assert.equal( ui.page.last( 'zest_fu_answer' ), null );
	ui.$( 'textarea' ).value = 'Wants it in May';
	ui.page.replies.zest_fu_answer = { doc: { state: 'written' } };
	await ui.act( 'save-talk' );
	assert.deepEqual( ui.page.last( 'zest_fu_answer' ), { action: 'zest_fu_answer', id: 501, answer: 'reached', outcome: 'other', channel: 'call', note: 'Wants it in May', expect: '7:tried:1:0:0' } );
	assert.match( ui.said(), /Saved on estimate #1001\. The billing estimate has the short line\./ );
} );

test( 'a text is handed to the phone with the words as edited', async () => {
	const ui = await on( 'text', Object.assign( {}, TEXT, { body: 'Hi ' + EVIL } ) );
	assert.equal( ui.$( '[data-rc-body]' ).value, 'Hi ' + EVIL );
	assert.equal( ui.$( '[data-rc-panel] img' ), null );
	assert.match( ui.text(), /plain rules/ );
	assert.equal( ui.$( '[data-rc-count]' ).textContent, ( 'Hi ' + EVIL ).length + ' of 480 characters' );
	ui.$( '[data-rc-body]' ).value = 'Hi Morgan & co?';
	await ui.act( 'sms' );
	assert.deepEqual( ui.page.opened, [ 'sms:+15555550142?&body=Hi%20Morgan%20%26%20co%3F' ] );
	await ui.press( '[data-rc-how="not_sent"]' );
	assert.ok( ui.$( '[data-rc-panel]' ).hidden );
	assert.equal( ui.page.last( 'zest_fu_tap' ), null, 'not sent: nothing to record' );
	const two = await on( 'text', TEXT );
	await two.act( 'again' );
	assert.equal( two.page.last( 'zest_reach_open' ).again, '1' );
	await two.act( 'sms' );
	await two.press( '[data-rc-how="sent"]' );
	assert.deepEqual( two.page.last( 'zest_fu_tap' ), { action: 'zest_fu_tap', id: 501, kind: 'text', expect: '7:tried:1:0:0' } );
} );

test( 'the message box shows all of its words, up to a screen\'s worth, and never shrinks', async t => {
	const tall = { now: 300 };
	Object.defineProperty( El.prototype, 'scrollHeight', { configurable: true, get() { return this.matches( '[data-rc-body]' ) ? tall.now : 0; } } );
	Object.defineProperty( El.prototype, 'clientHeight', { configurable: true, get() { return parseInt( this.style.height, 10 ) || 200; } } );
	t.after( () => { delete El.prototype.scrollHeight; delete El.prototype.clientHeight; } );
	const ui = await on( 'email', MAIL ), box = ui.$( '[data-rc-body]' );
	assert.equal( box.style.height, '304px' );
	for ( const [ now, want ] of [ [ 250, '304px' ], [ 400, '404px' ], [ 5000, '520px' ] ] ) {
		tall.now = now;
		box.fire( 'input' );
		assert.equal( box.style.height, want );
	}
	assert.equal( ui.$( '[data-rc-subject]' ).style.height, undefined );
} );

test( 'Send waits five seconds, then sends the words as edited and no address', async () => {
	const ui = await on( 'email', Object.assign( {}, MAIL, { heads_up: 'Emailed less than a day ago.' } ) );
	assert.deepEqual( ui.acts(), [ 'send', 'mail', 'again', 'close' ] );
	assert.match( ui.text(), /To Morgan Example <morgan@example\.com>/ );
	assert.match( ui.text(), /with 2 of your own style rules/ );
	assert.match( ui.text(), /Emailed less than a day ago/ );
	ui.$( '[data-rc-subject]' ).value = 'Your estimate';
	await ui.act( 'send' );
	assert.deepEqual( ui.acts(), [ 'undo' ] );
	assert.ok( ui.$( '[data-rc-body]' ).readOnly, 'the words are held' );
	await wait( ui, 4750 );
	assert.equal( ui.$( '[data-rc-left]' ).textContent, 'Sending in 1' );
	assert.equal( ui.page.last( 'zest_reach_send' ), null );
	ui.page.replies.zest_reach_send = { sent: true, logged: true };
	await wait( ui, 250 );
	assert.deepEqual( ui.page.last( 'zest_reach_send' ), { action: 'zest_reach_send', draft_id: 77, subject: 'Your estimate', body: MAIL.body } );
	assert.equal( ui.said(), 'Sent from your mailbox to Morgan. Recorded on estimate #1001: Emailed.' );
	assert.equal( ui.page.done.length, 1 );
} );

test( 'Undo, by a click, a finger going down, a key, or Escape', async () => {
	for ( const how of [ u => u.fire( 'click' ), u => u.fire( 'pointerdown' ), u => u.fire( 'touchstart' ), u => u.fire( 'keydown', { key: 'Enter' } ), u => u.fire( 'keydown', { key: 'Escape' } ) ] ) {
		const ui = await on( 'email', MAIL );
		ui.$( '[data-rc-body]' ).value = 'Changed by hand.';
		await ui.act( 'send' );
		await wait( ui, 3000 );
		how( ui.$( '[data-rc-act="undo"]' ) );
		await wait( ui, 60000 );
		assert.equal( ui.page.last( 'zest_reach_send' ), null );
		assert.equal( ui.$( '[data-rc-status]' ).textContent, 'Not sent.' );
		assert.deepEqual( [ ui.$( '[data-rc-body]' ).value, ui.$( '[data-rc-body]' ).readOnly ], [ 'Changed by hand.', false ] );
		assert.equal( ui.page.document.activeElement, ui.$( '[data-rc-status]' ), 'the focus is on those words, not on Send' );
	}
	const ui = await on( 'email', MAIL );
	await ui.act( 'send' );
	ui.$( '[data-rc-act="undo"]' ).fire( 'keydown', { key: 'Tab' } );
	assert.deepEqual( ui.acts(), [ 'undo' ], 'any other key is not Undo' );
} );

test( 'the click a lifted finger makes after Undo presses nothing', async () => {
	const ui = await on( 'email', MAIL );
	await ui.act( 'send' );
	ui.$( '[data-rc-act="undo"]' ).fire( 'pointerdown' );
	await ui.act( 'send' );
	assert.deepEqual( ui.acts(), [ 'send', 'mail', 'again', 'close' ], 'dropped while the finger is down' );
	ui.page.document.body.fire( 'pointerup' );
	await ui.act( 'send' );
	assert.ok( ! ui.acts().includes( 'undo' ), 'and just after' );
	ui.page.tick( 600 );
	await ui.act( 'send' );
	assert.deepEqual( ui.acts(), [ 'undo' ] );
} );

test( 'covered or out of sight, the five seconds wait and start again', async () => {
	for ( const [ away, back ] of [
		[ p => { p.covered = p.document.body; }, p => { p.covered = null; } ],
		[ p => { p.elsewhere = true; }, p => { p.elsewhere = false; } ],
		[ ( p, ui ) => { ui.$( '[data-rc-act="undo"]' ).offscreen = true; }, ( p, ui ) => { ui.$( '[data-rc-act="undo"]' ).offscreen = false; } ]
	] ) {
		const ui = await on( 'email', MAIL );
		await ui.act( 'send' );
		await wait( ui, 4500 );
		away( ui.page, ui );
		await wait( ui, 30000 );
		assert.equal( ui.$( '[data-rc-left]' ).textContent, 'Waiting: keep this on screen to send' );
		back( ui.page, ui );
		await wait( ui, 4750 );
		assert.equal( ui.page.last( 'zest_reach_send' ), null, 'all five again' );
		await wait( ui, 250 );
		assert.ok( ui.page.last( 'zest_reach_send' ) );
	}
	const ui = await on( 'email', MAIL );
	await ui.act( 'send' );
	ui.page.covered = ui.page.document.body;
	await wait( ui, 61000 );
	assert.match( ui.said(), /Undo was out of sight for a minute/ );
	ui.page.covered = null;
	await wait( ui, 10000 );
	assert.equal( ui.page.last( 'zest_reach_send' ), null );
} );

test( 'leaving, hiding or redrawing during the wait: not sent, and it says so', async () => {
	let ui = await on( 'email', MAIL );
	await ui.act( 'send' );
	ui.page.hide();
	assert.match( ui.said(), /you left the screen before it went/ );
	assert.equal( ui.$( '[data-rc-status]' ).textContent, 'Not sent.' );
	for ( const gone of [
		p => { p.document.body.querySelector( '.sheet' ).style.display = 'none'; }, p => { p.document.body.querySelector( '.sheet' ).style.visibility = 'hidden'; },
		p => { p.document.body.querySelector( '.sheet' ).setAttribute( 'inert', '' ); }, p => { p.document.body.innerHTML = ''; }
	] ) {
		ui = await on( 'email', MAIL );
		await ui.act( 'send' );
		await wait( ui, 1000 );
		gone( ui.page );
		await wait( ui, 60000 );
		assert.match( ui.said(), /Not sent: it was closed before it went/ );
		assert.equal( ui.page.last( 'zest_reach_send' ), null );
	}
	ui = await on( 'email', MAIL );
	await ui.act( 'send' );
	ui.page.replies.zest_reach_open = TEXT;
	await ui.press( '[data-rc-kind="text"]' );
	assert.equal( ui.said(), 'Not sent.', 'another button is a change of mind' );
	await wait( ui, 60000 );
	assert.equal( ui.page.last( 'zest_reach_send' ), null );
} );

test( 'while it is with the server nothing else can be pressed', async () => {
	const ui = await on( 'email', MAIL );
	let answer;
	ui.page.replies.zest_reach_send = () => new Promise( r => { answer = r; } );
	await ui.act( 'send' );
	await wait( ui );
	await ui.press( '[data-rc-kind="text"]' );
	ui.$( '[data-rc-kind="email"]' ).fire( 'keydown', { key: 'Escape' } );
	assert.equal( ui.page.calls.filter( c => c.action === 'zest_reach_open' ).length, 1 );
	assert.ok( ! ui.$( '[data-rc-panel]' ).hidden );
	answer( { sent: true, logged: false, log_why: 'It went, but it was not recorded.' } );
	await settled();
	assert.match( ui.said(), /Sent from your mailbox to Morgan\. It went, but it was not recorded\./ );
} );

test( 'an email that may have gone is never offered again', async () => {
	for ( const fail of [ { fail: { message: 'It may have gone. Check your Sent folder.', unsure: true, draft_id: 77 } }, { fail: { message: 'The server took too long.' }, kind: 'timeout' }, { fail: {}, kind: 'offline' }, { fail: {}, kind: 'server' } ] ) {
		const ui = await on( 'email', MAIL );
		ui.page.replies.zest_reach_send = fail;
		await ui.act( 'send' );
		await wait( ui );
		assert.match( ui.$( '[data-rc-status]' ).textContent, /may have gone/ );
		assert.deepEqual( ui.acts(), [ 'went', 'not-went', 'close' ] );
		assert.ok( ui.$( '[data-rc-body]' ).readOnly );
		ui.page.replies.zest_reach_settle = { went: true, logged: true };
		await ui.act( 'went' );
		assert.deepEqual( ui.page.last( 'zest_reach_settle' ), { action: 'zest_reach_settle', draft_id: 77, went: '1' } );
		assert.match( ui.said(), /Marked as sent\. Recorded on estimate #1001: Emailed\./ );
	}
	const ui = await on( 'email', MAIL );
	ui.page.replies.zest_reach_send = { fail: { message: 'x', unsure: true } };
	await ui.act( 'send' );
	ui.page.tick( 5000 );
	ui.page.document.body.innerHTML = '';
	await settled();
	assert.match( ui.said(), /It may have gone\. Check your Sent folder, then press Send an email/, 'said even when the panel went meanwhile' );
} );

test( 'refused before it went: the words are there to send again', async () => {
	const ui = await on( 'email', MAIL );
	ui.page.replies.zest_reach_send = { fail: { message: 'Your mailbox is busy.' } };
	await ui.act( 'send' );
	await wait( ui );
	assert.equal( ui.$( '[data-rc-status]' ).textContent, 'Your mailbox is busy.' );
	assert.deepEqual( [ ui.acts()[ 0 ], ui.$( '[data-rc-body]' ).readOnly ], [ 'send', false ] );
	ui.page.replies.zest_reach_send = { fail: { message: 'Less than a day ago. Send another anyway?', recent: true } };
	await ui.act( 'send' );
	await wait( ui );
	assert.deepEqual( ui.acts(), [ 'send-anyway', 'close' ] );
	await ui.act( 'send-anyway' );
	await wait( ui );
	assert.equal( ui.page.last( 'zest_reach_send' ).resend, '1' );
	ui.page.replies.zest_reach_send = { fail: { message: 'That email was already sent.', done: true } };
	await ui.act( 'send-anyway' );
	await wait( ui );
	assert.ok( ui.$( '[data-rc-panel]' ).hidden, 'already sent: nothing more to offer' );
} );

test( 'an earlier email that may have gone is asked about first, and the draft comes back', async () => {
	const ui = await on( 'email', { settle: true, draft_id: 51, subject: EVIL, message: 'One may have gone.' } );
	assert.deepEqual( [ ui.acts(), ui.$( '[data-rc-panel] img' ) ], [ [ 'went', 'not-went', 'close' ], null ] );
	await ui.act( 'not-went' );
	assert.deepEqual( [ ui.page.last( 'zest_reach_settle' ).draft_id, ui.page.last( 'zest_reach_settle' ).went ], [ 51, '0' ] );

	const two = await on( 'email', MAIL );
	two.$( '[data-rc-body]' ).value = 'Edited.';
	two.page.replies.zest_reach_send = { fail: { message: 'Another email is going out.', settle: true, unsure: true, draft_id: 52, subject: 'The earlier one' } };
	await two.act( 'send' );
	await wait( two );
	assert.match( two.text(), /Your earlier email.*The earlier one/s );
	await two.act( 'went' );
	assert.equal( two.page.last( 'zest_reach_settle' ).draft_id, 52 );
	assert.equal( two.$( '[data-rc-body]' ).value, 'Edited.' );
	assert.equal( two.acts()[ 0 ], 'send' );
} );

test( 'words that may not go are stopped before the wait', async () => {
	const ui = await on( 'email', Object.assign( {}, MAIL, { unique: { close: true } } ) );
	await ui.act( 'send' );
	assert.match( ui.said(), /too close to another/ );
	ui.$( '[data-rc-body]' ).value = MAIL.body.replace( 'Any questions', 'Any  questions' ) + ' \n';
	await ui.act( 'mail' );
	assert.deepEqual( [ ui.page.opened, ui.acts()[ 0 ] ], [ [], 'send' ], 'spaces are no change, whichever way it goes' );
	ui.$( '[data-rc-body]' ).value = 'Hi [Name],';
	await ui.act( 'send' );
	assert.match( ui.said(), /\[bracketed\]/ );
	ui.$( '[data-rc-body]' ).value = '  ';
	await ui.act( 'send' );
	assert.match( ui.said(), /Write a subject and a message first/ );
	ui.$( '[data-rc-body]' ).value = 'My own words.';
	await ui.act( 'send' );
	assert.deepEqual( ui.acts(), [ 'undo' ] );
} );

test( 'not ready to send from here: the phone\'s mail app takes it, and it is asked about', async () => {
	const ui = await on( 'email', Object.assign( {}, MAIL, { send: { ready: false, why: 'Connect your email.' } } ) );
	assert.deepEqual( ui.acts(), [ 'mail', 'again', 'close' ] );
	assert.match( ui.text(), /Connect your email/ );
	await ui.act( 'mail' );
	assert.deepEqual( ui.page.opened, [ 'mailto:morgan%40example.com?subject=Estimate%201001&body=' + encodeURIComponent( MAIL.body ) ] );
	await ui.press( '[data-rc-how="sent"]' );
	assert.deepEqual( ui.page.last( 'zest_fu_tap' ), { action: 'zest_fu_tap', id: 501, kind: 'email', expect: '7:tried:1:0:0', draft_id: '77' }, 'naming the draft that went' );
} );

test( 'back from the phone\'s app in a page drawn again: still asked how it went', async () => {
	const ui = await on( 'email', Object.assign( {}, MAIL, { send: { ready: false } } ) );
	await ui.act( 'mail' );
	let again = await on( '', null, ui.page );
	assert.match( again.text(), /You opened an email to them from here/ );
	ui.page.replies.zest_fu_tap = { fail: { message: 'x', code: 'changed' } };
	await again.press( '[data-rc-how="sent"]' );
	assert.equal( again.page.last( 'zest_fu_tap' ).draft_id, '77' );
	assert.match( again.said(), /say once more how it went/ );
	again = await on( '', null, ui.page );
	assert.deepEqual( again.$$( '[data-rc-how]' ).map( b => b.textContent ), [ 'Sent it', 'Did not send' ], 'the estimate changed: the question is kept for the row drawn again' );
	await again.act( 'close' );
	again = await on( '', null, ui.page );
	assert.ok( again.$( '[data-rc-panel]' ).hidden, 'closed: not asked again' );
	const late = await on( 'call', { to: '+15555550142' } );
	late.page.tick( 1801 * 1000 );
	assert.ok( ( await on( '', null, late.page ) ).$( '[data-rc-panel]' ).hidden, 'half an hour later it is not asked' );
} );

test( 'a refusal is said in the panel, and an older answer never draws over a newer press', async () => {
	const ui = await on( 'email', { fail: { message: 'There is no email address. ' + EVIL } } );
	assert.equal( ui.$( '[role="alert"]' ).textContent, 'There is no email address. ' + EVIL );
	const slow = await on();
	let first;
	slow.page.replies.zest_reach_open = f => ( f.kind === 'email' ? new Promise( r => { first = r; } ) : TEXT );
	await slow.press( '[data-rc-kind="email"]' );
	await slow.press( '[data-rc-kind="text"]' );
	first( MAIL );
	await settled();
	assert.equal( slow.$( '[data-rc-subject]' ), null );
	await slow.press( '[data-rc-kind="text"]' );
	assert.ok( slow.$( '[data-rc-panel]' ).hidden, 'a second press folds it away' );
} );

test( 'nothing pressed in here reaches the row around it', async () => {
	const ui = await on( 'email', MAIL );
	let opened = 0;
	ui.page.document.body.querySelector( '.sheet' ).addEventListener( 'click', () => { opened++; } );
	await ui.press( '[data-rc-body]' );
	await ui.act( 'again' );
	assert.equal( opened, 0 );
} );

/* ---- on Estimates' own list ---- */

const ROW = ( id, follow, more ) => Object.assign( { id, number: String( 1000 + id ), customer: 'Morgan Example', items: 1, status: 'sent', can_follow: true, follow, followup: null }, more );
const STAND = ( stage, line, on_list, tap ) => ( { stage, line, due: stage === 'due', on_list, tap: tap ? { id: 1, expect: '0' } : null } );

async function list( followups, rows, more = {} ) {
	const page = new Page();
	page.document.body.innerHTML = '<div id="zest-widget"><button class="zest-w-tab is-active" data-tab="open">Open</button><div class="zest-w-panel is-active" data-panel="open"><div id="zest-open-list"></div></div></div>';
	page.replies.zest_list_open = { rows, followups, ...more };
	page.load( 'reach.js' );
	page.load( 'followup.js' );
	page.load( 'widget.js' );
	page.document.body.querySelector( '.zest-w-tab' ).fire( 'click' );
	await settled();
	return page;
}

test( 'the list says where each estimate stands and folds the resting ones', async () => {
	const rows = [ ROW( 1, STAND( 'due', 'Opened, no answer in 5 days · ' + EVIL, true, true ) ), ROW( 2, STAND( 'waiting', 'Sent today', true, false ) ), ROW( 3, STAND( 'resting', 'No answer in 22 days', false, true ) ),
		ROW( 4, STAND( 'draft', '', false, false ) ), ROW( 5, null, { declined: true, followup: { state: 'done', declined: true, words: 'Declined' } } ) ];
	const page = await list( { can_send: false, reach: META }, rows );
	const strip = id => page.document.body.querySelector( '.zest-fu-strip[data-fu-id="' + id + '"]' );
	assert.equal( strip( 1 ).querySelector( '.zest-fu-clock' ).textContent, 'Opened, no answer in 5 days · ' + EVIL );
	assert.ok( strip( 1 ).querySelector( '.zest-fu-clock' ).classList.contains( 'is-due' ) );
	assert.equal( strip( 1 ).querySelector( 'img' ), null );
	assert.deepEqual( strip( 1 ).querySelectorAll( '[data-rc-kind]' ).map( b => b.getAttribute( 'aria-label' ) ), [ 'Send an email, estimate #1001', 'Send a text, estimate #1001', 'Call them, estimate #1001' ] );
	assert.deepEqual( [ 2, 4, 5 ].map( id => strip( id ).querySelectorAll( '[data-rc-kind]' ).length ), [ 0, 0, 0 ], 'only where the server says so' );
	assert.equal( strip( 4 ).querySelector( '.zest-fu-clock' ), null, 'one that was never sent has no line' );
	const folds = page.document.body.querySelectorAll( 'details' ).map( d => [ d.querySelector( 'summary' ).textContent, d.querySelectorAll( '.zest-fu-strip' ).map( s => s.getAttribute( 'data-fu-id' ) ) ] );
	assert.deepEqual( folds, [ [ 'Declined estimates (1)', [ '5' ] ], [ 'Resting, no answer for a while (1)', [ '3' ] ] ] );

	page.replies.zest_reach_open = { to: '+15555550142' };
	strip( 1 ).querySelector( '[data-rc-kind="call"]' ).fire( 'click' );
	await settled();
	assert.equal( page.last( 'zest_reach_open' ).nonce, 'page-nonce', 'with this page\'s own nonce' );
} );

test( 'what the billing system has not taken is folded apart, and a line says what the list leaves out', async () => {
	const rows = [ ROW( 1 ), ROW( 2, undefined, { apart: true, needs_price: true, number: '' } ) ];
	const page = await list( { can_send: false }, rows, { left: { done: 2, gone: 1 } } );
	const folds = page.document.body.querySelectorAll( 'details' ).map( d => [ d.querySelector( 'summary' ).textContent, d.querySelectorAll( '.zest-row' ).map( r => r.getAttribute( 'data-id' ) ) ] );
	assert.deepEqual( folds, [ [ 'Not in the billing system, not counted (1)', [ '2' ] ] ] );
	assert.ok( page.document.body.textContent.includes( 'Each estimate is here once. Not listed: 2 accepted or invoiced \u00b7 1 deleted or archived in the billing system.' ) );
	const none = await list( { can_send: false }, [ ROW( 1 ) ] );
	assert.ok( ! none.document.body.textContent.includes( 'Not listed' ) );
} );

test( 'switched off, or for an account that only looks, there are no buttons', async () => {
	const off = await list( { can_send: false }, [ ROW( 1, undefined ) ] );
	assert.equal( off.document.body.querySelectorAll( '.zest-fu-strip' ).length, 1, 'the list is there' );
	assert.deepEqual( [ off.document.body.querySelectorAll( '.zest-fu-clock' ).length, off.document.body.querySelectorAll( '[data-rc]' ).length ], [ 0, 0 ] );
	const look = await list( { can_send: false, read_only: true, reach: META }, [ ROW( 1, STAND( 'due', 'Opened', true, true ) ) ] );
	assert.equal( look.document.body.querySelectorAll( '.zest-fu-clock' ).length, 1 );
	assert.equal( look.document.body.querySelectorAll( '[data-rc]' ).length, 0 );
} );
