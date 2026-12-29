/*
 * Zorderz Estimates - Send an email, Send a text and Call them, on an open estimate.
 *
 * One script for every page that draws them: Estimates' own lists (followup.js) and any other app's page that asked
 * Estimates where an estimate stands (filter zdz_estimate_followups). The server decides everything: who may, the
 * customer's address and number, the words (ZEST_Reach_Ajax). This file asks, draws, escapes, counts down, and opens the
 * phone's own Mail, Messages or dialler.
 *
 *   ZESTReach.html( meta )         the three buttons and an empty panel; '' when meta has none
 *   ZESTReach.wire( root, ctx )    ctx = { tap: { id, expect }, meta, name: 'estimate #1001',
 *                                    post( action, data ) -> Promise( data ), done( reply ) }
 *
 * A press opens the panel under the buttons, one at a time. Every string from the server is escaped; a draft's words go
 * into the inputs as values, never as markup.
 *
 * SEND WAITS FIVE SECONDS, AND ONLY WHILE UNDO CAN BE PRESSED. Leaving the page, another app, the phone locked, the panel
 * closed or hidden: not sent, and it says so. Something laid over Undo, or Undo scrolled away: the wait holds and starts
 * again from five once Undo can be reached, and after a minute like that it is not sent. Undo works the moment it is
 * touched, not when the finger lifts. An email that may have gone is never offered again: the person says whether it went.
 */
( function () {
	'use strict';

	var UNDO_S = 5;
	var TICK_MS = 250;
	var HOLD_MAX_MS = 60000;
	var PENDING_KEY = 'zestReachPending';   // a phone that reloads the app on the way back still asks how it went
	var PENDING_S = 1800;
	var uid = 0;

	/* The countdowns running now, for one listener on the page. */
	var live = [];
	function running() { live = live.filter( function ( c ) { return c.running(); } ); return live.slice(); }
	document.addEventListener( 'visibilitychange', function () {
		if ( document.visibilityState && document.visibilityState !== 'visible' ) { running().forEach( function ( c ) { c.left( 'Not sent: you left the screen before it went.' ); } ); }
	} );
	window.addEventListener( 'pagehide', function () { running().forEach( function ( c ) { c.left( '' ); } ); } );

	function pendingAll() {
		try { return JSON.parse( window.sessionStorage.getItem( PENDING_KEY ) || '{}' ) || {}; } catch ( e ) { return {}; }
	}
	function pendingGet( id ) {
		var p = pendingAll()[ id ];
		return p && ( Date.now() - ( +p.at || 0 ) ) < PENDING_S * 1000 ? p : null;
	}
	/** Remember (or, with no kind, forget) that this estimate's customer was called or written to from here. */
	function pendingSet( id, kind, draft ) {
		try {
			var all = pendingAll();
			if ( kind ) { all[ id ] = { kind: kind, at: Date.now(), draft: +draft || 0 }; } else { delete all[ id ]; }
			window.sessionStorage.setItem( PENDING_KEY, JSON.stringify( all ) );
		} catch ( e ) { /* storage refused: the panel still asks while it is on screen */ }
	}

	function esc( s ) {
		return String( s == null ? '' : s ).replace( /[&<>"']/g, function ( c ) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ]; } );
	}
	function kit() { return ( window.ZDZ && window.ZDZ.ui ) ? window.ZDZ.ui : null; }
	function loading( label ) { var k = kit(); return k && k.loadingHtml ? k.loadingHtml( label ) : '<p class="zest-rc-muted">' + esc( label ) + '</p>'; }
	function toast( t, kind ) { var k = kit(); if ( k && k.toast ) { k.toast( t, kind ? { kind: kind, duration: 7000 } : {} ); } }
	function qs( sel, el ) { return el.querySelector( sel ); }
	function each( list, fn ) { Array.prototype.forEach.call( list, fn ); }
	function focusOn( el ) { if ( el && el.focus ) { try { el.focus( { preventScroll: true } ); } catch ( e ) { el.focus(); } } }

	/** What a refusal carried beside its sentence ({ code, unsure, settle, draft_id, ... }), or {}. */
	function errData( err ) {
		try {
			var b = err && err.body ? ( typeof err.body === 'string' ? JSON.parse( err.body ) : err.body ) : null;
			return b && b.data && typeof b.data === 'object' ? b.data : {};
		} catch ( e ) { return {}; }
	}
	function errWords( err, fallback ) { return errData( err ).message || ( err && err.message ) || fallback; }
	/** Did the request itself get no answer, so that what it asked for may have happened? */
	function noAnswer( err ) { return [ 'timeout', 'offline', 'server' ].indexOf( err && err.kind ) !== -1; }

	/** A message box as tall as its words, up to a screen's worth, so all of it is read before it goes. Only ever grown. */
	function grow( t ) {
		if ( t && t.scrollHeight > t.clientHeight ) { t.style.height = Math.min( t.scrollHeight + 4, 520 ) + 'px'; }
	}
	function growing( t ) {
		var fit = function () { grow( t ); };
		fit();
		t.addEventListener( 'input', fit );
		if ( document.fonts && document.fonts.ready && document.fonts.ready.then ) { document.fonts.ready.then( fit ); }   // the page's own letters may be wider
	}

	/** A real link, pressed: the phone's own app opens (an installed web app handles this best). */
	function follow( href ) {
		var a = document.createElement( 'a' );
		a.href = href; a.rel = 'noopener'; a.style.display = 'none';
		document.body.appendChild( a ); a.click(); document.body.removeChild( a );
	}
	function digits( to ) { return String( to || '' ).replace( /[^\d+]/g, '' ); }
	function smsHref( to, body ) { return 'sms:' + digits( to ) + '?&body=' + encodeURIComponent( body ); }   // the one form both kinds of phone read
	function mailHref( to, subject, body ) { return 'mailto:' + encodeURIComponent( to ) + '?subject=' + encodeURIComponent( subject ) + '&body=' + encodeURIComponent( body ); }

	/**
	 * Is it on the person's screen? In the page, laid out, painted (a view that was left is parked far above the page with
	 * visibility:hidden), not inside anything hidden from them, and the page itself shown.
	 */
	function seen( el ) {
		if ( ! el || ! document.body.contains( el ) || ! el.getClientRects().length ) { return false; }
		if ( document.visibilityState && document.visibilityState !== 'visible' ) { return false; }
		if ( typeof el.checkVisibility === 'function' ) {
			if ( ! el.checkVisibility( { visibilityProperty: true, opacityProperty: true, checkVisibilityCSS: true, checkOpacity: true } ) ) { return false; }
		} else if ( window.getComputedStyle( el ).visibility === 'hidden' ) { return false; }
		return ! ( el.closest && el.closest( '[aria-hidden="true"], [inert]' ) );
	}

	/**
	 * Can the person press this button right now? The page has the focus, the button's centre is inside the part of the
	 * page that is shown (pinch zoom and the phone's keyboard shrink it), and the topmost thing there is the button itself,
	 * not a sheet, a viewer or a toast laid over it.
	 */
	function pressable( btn ) {
		if ( ! btn || ! seen( btn ) ) { return false; }
		if ( typeof document.hasFocus === 'function' && ! document.hasFocus() ) { return false; }
		var r = btn.getBoundingClientRect();
		var x = r.left + r.width / 2, y = r.top + r.height / 2;
		var v = window.visualViewport || { offsetLeft: 0, offsetTop: 0, width: window.innerWidth || 0, height: window.innerHeight || 0 };
		if ( x < v.offsetLeft || y < v.offsetTop || x >= v.offsetLeft + v.width || y >= v.offsetTop + v.height ) { return false; }
		var t = document.elementFromPoint( x, y );
		return !! t && ( t === btn || btn.contains( t ) );
	}

	/* ------------------------------------------------------------------ the markup */

	function button( act, label, cls ) {
		return '<button type="button" class="' + ( cls || 'zest-rc-link' ) + '" data-rc-act="' + act + '">' + esc( label ) + '</button>';
	}
	var GO = 'zdz-btn zdz-btn--primary zest-rc-go';
	var GO2 = 'zdz-btn zdz-btn--secondary zest-rc-go';
	function row( buttons ) { return '<div class="zest-rc-row">' + buttons + '</div>'; }
	function wentRow() { return button( 'went', 'It went', GO2 ) + button( 'not-went', 'It did not go', GO2 ) + button( 'close', 'Close' ); }

	function html( meta ) {
		var acts = ( meta && Array.isArray( meta.actions ) ) ? meta.actions : [];
		if ( ! acts.length ) { return ''; }
		var id = 'zest-rc-p' + ( ++uid );
		return '<div class="zest-rc" data-rc>'
			+ '<div class="zest-rc-acts" role="group" aria-label="Reach the customer">'
			+ acts.map( function ( a ) {
				return '<button type="button" class="zest-rc-btn" data-rc-kind="' + esc( a.kind ) + '" aria-expanded="false" aria-controls="' + id + '">' + esc( a.label ) + '</button>';
			} ).join( '' )
			+ '</div><div class="zest-rc-panel" id="' + id + '" role="region" aria-label="Reach the customer" data-rc-panel hidden></div></div>';
	}

	/* ------------------------------------------------------------------ one estimate's buttons and panel */

	function wire( root, ctx ) {
		var box = root && ( root.matches && root.matches( '[data-rc]' ) ? root : root.querySelector( '[data-rc]' ) );
		if ( ! box || box._zestRc || ! ctx || ! ctx.tap || typeof ctx.post !== 'function' ) { return; }
		box._zestRc = true;
		var panel = qs( '[data-rc-panel]', box );
		var meta = ctx.meta || {};
		var est = ctx.tap.id;
		var name = ctx.name || 'this estimate';
		var fid = 'zest-rc-f' + ( ++uid );   // the panel's fields are named by it, so two estimates' never share an id
		var open = '';          // which kind the panel shows
		var draft = null;       // the draft on screen, as the server gave it
		var earlier = null;     // an earlier email that may have gone, asked about before the draft on screen
		var timer = null;       // the wait before a Send
		var gen = 0;            // a newer press makes an older answer stale
		var flying = false;     // a Send is with the server: nothing else in here may be pressed till it answers
		var swallow = 0;        // clicks in here are dropped until this time (ms)

		/** After a touch on Undo, the click that the lifted finger makes must not press what is drawn under it. */
		function swallowClicks() {
			swallow = Date.now() + 1500;   // a press that never reports its lift holds this long at most
			var ends = [ 'pointerup', 'pointercancel', 'touchend', 'touchcancel', 'mouseup', 'keyup' ];
			var up = function () {
				swallow = Date.now() + 500;
				ends.forEach( function ( t ) { document.removeEventListener( t, up, true ); } );
			};
			ends.forEach( function ( t ) { document.addEventListener( t, up, true ); } );
		}
		box.addEventListener( 'click', function ( ev ) {
			if ( Date.now() < swallow ) { ev.preventDefault(); ev.stopPropagation(); ev.stopImmediatePropagation(); }
		}, true );

		function setOpen( kind ) {
			open = kind;
			each( box.querySelectorAll( '[data-rc-kind]' ), function ( b ) {
				b.setAttribute( 'aria-expanded', b.getAttribute( 'data-rc-kind' ) === kind ? 'true' : 'false' );
				b.classList.toggle( 'is-open', b.getAttribute( 'data-rc-kind' ) === kind );
			} );
		}
		function stopTimer() { if ( timer ) { clearInterval( timer ); timer = null; } }
		function close() {
			if ( timer ) { toast( 'Not sent.', 'error' ); }   // a wait stopped any way says so
			stopTimer();
			gen++;
			earlier = null;
			pendingSet( est, '' );
			panel.hidden = true; panel.innerHTML = '';
			setOpen( '' );
		}
		/** Draw the panel and take the person to what was drawn, never scrolled away from it. */
		function show( h, focus ) {
			panel.innerHTML = h; panel.hidden = false;
			if ( focus ) { focusOn( qs( focus, panel ) ); }
		}
		function fail( m ) { show( '<p class="zest-rc-err" role="alert">' + esc( m ) + '</p>' + row( button( 'close', 'Close' ) ) ); }
		function finished( r, words ) {
			close();
			if ( words ) { toast( words, 'success' ); }
			if ( typeof ctx.done === 'function' ) { ctx.done( r || {} ); }
		}
		function wait( btn, on ) {
			btn.disabled = on;
			if ( on ) { btn.setAttribute( 'aria-busy', 'true' ); } else { btn.removeAttribute( 'aria-busy' ); }
		}
		/** " Texted today.": where the estimate stands now, as a sentence of its own. */
		function lineNow( r ) {
			var l = r && r.follow && r.follow.line ? String( r.follow.line ) : '';
			return l ? ' ' + l + ( /[.?!]$/.test( l ) ? '' : '.' ) : '';
		}

		/* -------------------------------------------------------- how did it go? */

		function asking( kind, lead ) {
			pendingSet( est, kind, kind === 'email' && draft ? draft.draft_id : 0 );
			setOpen( kind );
			var how = ( meta.how && meta.how[ kind ] ) || [];
			show( lead + '<p class="zest-rc-q" id="' + fid + '-q">How did it go?</p>'
				+ '<div class="zest-rc-row" role="group" aria-labelledby="' + fid + '-q">'
				+ how.map( function ( h ) { return '<button type="button" class="zest-rc-btn zest-rc-how" data-rc-how="' + esc( h.code ) + '" data-rc-kind-of="' + esc( kind ) + '">' + esc( h.label ) + '</button>'; } ).join( '' )
				+ '</div>' + row( button( 'close', 'Close' ) ), '[data-rc-how]' );
		}
		function answerHow( code, kindOf, btn ) {
			if ( code === 'not_sent' ) { close(); return; }
			if ( code === 'talked' ) { talked(); return; }
			var what = { voicemail: [ 'voicemail', 'Left a message' ], no_answer: [ 'call', 'Tried to call' ], sent: kindOf === 'email' ? [ 'email', 'Emailed' ] : [ 'text', 'Texted' ] }[ code ];
			if ( ! what ) { return; }
			var body = { id: est, kind: what[ 0 ], expect: ctx.tap.expect };
			// "Sent it" after Open in Mail names the draft that went, so it counts for the customer's address too.
			if ( kindOf === 'email' && draft && draft.draft_id ) { body.draft_id = String( draft.draft_id ); }
			wait( btn, true );
			ctx.post( 'zest_fu_tap', body ).then( function ( r ) {
				finished( r, what[ 1 ] + ': recorded on ' + name + '.' + lineNow( r ) );
			}, function ( err ) {
				wait( btn, false );
				if ( errData( err ).code === 'changed' ) {
					// What the person did is not lost: the question is kept for the row drawn again, as the estimate is now.
					var kept = kindOf === 'email' && draft ? draft.draft_id : 0;
					finished( {}, '' );
					pendingSet( est, kindOf, kept );
					toast( 'That estimate changed since it was drawn. It was drawn again: say once more how it went.', 'error' );
					return;
				}
				toast( errWords( err, 'That could not be recorded. Nothing was written. Try again.' ), 'error' );
			} );
		}

		/** "Talked with them": what the customer said, as Record a follow-up asks it. */
		function talked() {
			show( '<fieldset class="zest-rc-set"><legend>What did they say?</legend>'
				+ ( meta.outcomes || [] ).map( function ( o ) {
					return '<label class="zest-rc-check"><input type="radio" name="' + fid + '-out" value="' + esc( o.code ) + '" data-declined="' + ( o.declined ? 1 : 0 ) + '"> ' + esc( o.label ) + '</label>';
				} ).join( '' ) + '</fieldset>'
				+ '<p class="zest-rc-banner" data-rc-declines hidden>This moves the estimate to Declined estimates. It can be reopened.</p>'
				+ '<label class="zest-rc-label" for="' + fid + '-note">In your words (optional; needed for "Something else")</label>'
				+ '<textarea id="' + fid + '-note" class="zest-rc-text" rows="3" maxlength="' + ( +meta.max_note || 1000 ) + '"></textarea>'
				+ '<p class="zest-rc-muted">Your words stay in the app and, when a CRM is connected, on the estimate\'s lead there. The billing estimate gets only one short fixed line.</p>'
				+ row( button( 'save-talk', 'Save', GO ) + button( 'close', 'Cancel' ) ) );
			each( panel.querySelectorAll( 'input[type="radio"]' ), function ( r ) {
				r.addEventListener( 'change', function () { qs( '[data-rc-declines]', panel ).hidden = r.getAttribute( 'data-declined' ) !== '1'; } );
			} );
		}
		function saveTalk( btn ) {
			var pick = qs( 'input[type="radio"]:checked', panel );
			var note = ( qs( 'textarea', panel ) || {} ).value || '';
			if ( ! pick ) { toast( 'Pick what the customer said.', 'error' ); return; }
			if ( pick.value === 'other' && ! note.trim() ) { toast( 'For "Something else", say what they said.', 'error' ); return; }
			wait( btn, true );
			ctx.post( 'zest_fu_answer', { id: est, answer: 'reached', outcome: pick.value, channel: 'call', note: note, expect: ctx.tap.expect } ).then( function ( r ) {
				var doc = ( r && r.doc ) || {};
				finished( r, 'Saved on ' + name + '.' + ( doc.state === 'written' ? ' The billing estimate has the short line.' : ( doc.state === 'failed' ? ' The line on the billing estimate was not written: use "Try again" in Estimates.' : '' ) ) );
			}, function ( err ) {
				wait( btn, false );
				if ( errData( err ).code === 'changed' ) { finished( {}, '' ); toast( 'That estimate changed since it was drawn. It was drawn again: look once more.', 'error' ); return; }
				toast( errWords( err, 'That could not be saved. Nothing was written. Try again.' ), 'error' );
			} );
		}

		/* -------------------------------------------------------- the three */

		function start( kind, again ) {
			if ( timer ) { toast( 'Not sent.', 'error' ); }
			stopTimer();
			pendingSet( est, '' );
			var my = ++gen;
			setOpen( kind );
			show( loading( kind === 'call' ? 'Finding their number' : ( kind === 'text' ? 'Writing the text' : 'Writing the email' ) ) );
			ctx.post( 'zest_reach_open', { id: est, kind: kind, again: again ? '1' : '0' } ).then( function ( r ) {
				if ( my !== gen ) { return; }
				r = r || {};
				draft = r;
				earlier = null;
				if ( kind === 'call' ) { drawCall( r ); } else if ( r.settle ) { drawSettle( r ); } else if ( kind === 'text' ) { drawText( r ); } else { drawEmail( r ); }
			}, function ( err ) {
				if ( my === gen ) { fail( errWords( err, 'That did not work. Try again.' ) ); }
			} );
		}

		function drawCall( r ) {
			var href = 'tel:' + digits( r.to );
			// The phone is asked to dial; the number stays a link, for a phone that wants the press itself.
			asking( 'call', '<p class="zest-rc-to">Call ' + ( r.first_name ? esc( r.first_name ) + ': ' : '' ) + '<a class="zest-rc-tel" href="' + esc( href ) + '">' + esc( r.to_label || r.to ) + '</a></p>'
				+ '<p class="zest-rc-muted">If your phone did not start the call, tap the number.</p>' );
			follow( href );
		}

		/** An email of this person's on this estimate may have gone: they say whether it did, first. */
		function drawSettle( r ) {
			show( '<p class="zest-rc-err">' + esc( r.message || 'An email you sent on this estimate may have gone.' ) + '</p>'
				+ ( r.subject ? '<p class="zest-rc-muted">Its subject: ' + esc( r.subject ) + '</p>' : '' ) + row( wentRow() ), '[data-rc-act="went"]' );
		}

		function voiceNote( r ) {
			var bits = [ r.voice_state === 'fallback' ? 'Written with the app\'s plain rules.'
				: 'Written in your business\'s own voice' + ( r.rules_used ? ', with ' + r.rules_used + ' of your own style rule' + ( r.rules_used === 1 ? '' : 's' ) : '' ) + '.' ];
			if ( r.unique && r.unique.close ) { bits.push( 'It reads close to another message: change a line before it goes, or press Try another.' ); }
			return '<p class="zest-rc-muted">' + esc( bits.join( ' ' ) ) + ' Read it before it goes.</p>';
		}
		function field( key, label, input ) {
			return '<label class="zest-rc-label" for="' + fid + '-' + key + '">' + label + '</label>' + input.replace( '%id', 'id="' + fid + '-' + key + '"' );
		}

		function drawText( r ) {
			var max = +r.text_max || 480;
			show( '<p class="zest-rc-to">To ' + esc( r.to_label || r.to ) + '</p>'
				+ field( 'body', 'Text', '<textarea %id class="zest-rc-text" rows="4" maxlength="' + max + '" data-rc-body></textarea>' )
				+ '<p class="zest-rc-muted" data-rc-count></p>' + voiceNote( r )
				+ row( button( 'sms', 'Open Messages', GO ) + button( 'again', 'Try another' ) + button( 'close', 'Close' ) ) );
			var t = qs( '[data-rc-body]', panel ), c = qs( '[data-rc-count]', panel );
			var count = function () { c.textContent = t.value.length + ' of ' + max + ' characters'; };
			t.value = String( r.body || '' );
			t.addEventListener( 'input', count );
			count();
			growing( t );
			focusOn( t );
		}

		function sendRow( r ) {
			var send = r.send || {};
			return ( send.ready ? button( 'send', send.label || 'Send', GO ) : '' ) + button( 'mail', 'Open in Mail', send.ready ? '' : GO ) + button( 'again', 'Try another' ) + button( 'close', 'Close' );
		}
		function drawEmail( r, w ) {
			var send = r.send || {};
			earlier = null;
			show( '<p class="zest-rc-to">To ' + esc( r.to_label || r.to ) + '</p>'
				+ field( 'subj', 'Subject', '<input %id class="zest-rc-input" type="text" maxlength="200" data-rc-subject>' )
				+ field( 'body', 'Message', '<textarea %id class="zest-rc-text" rows="9" maxlength="10000" data-rc-body></textarea>' )
				+ voiceNote( r )
				+ ( r.heads_up ? '<p class="zest-rc-err" data-rc-heads>' + esc( r.heads_up ) + '</p>' : '' )
				+ ( send.ready ? '' : '<p class="zest-rc-muted" data-rc-why>' + esc( send.why || 'Sending from here is not ready.' ) + '</p>' )
				+ '<div class="zest-rc-row" data-rc-sendrow>' + sendRow( r ) + '</div>'
				+ '<p class="zest-rc-status" role="status" aria-live="polite" data-rc-status></p>' );
			qs( '[data-rc-subject]', panel ).value = String( w ? w.subject : ( r.subject || '' ) );
			qs( '[data-rc-body]', panel ).value = String( w ? w.body : ( r.body || '' ) );
			growing( qs( '[data-rc-body]', panel ) );
			if ( ! w ) { focusOn( qs( '[data-rc-subject]', panel ) ); }
		}

		function words() {
			return { subject: ( ( qs( '[data-rc-subject]', panel ) || {} ).value || '' ).trim(), body: ( ( qs( '[data-rc-body]', panel ) || {} ).value || '' ).trim() };
		}
		/** What stops these words from going, or ''. The server checks all of it again. */
		function gap( w, email ) {
			if ( ! w.body || ( email && ! w.subject ) ) { return email ? 'Write a subject and a message first.' : 'Write the text first.'; }
			if ( /\[[^\]\n]{1,40}\]/.test( w.subject + '\n' + w.body ) ) { return 'Fill in or take out the [bracketed] part first.'; }
			var r = draft || {};
			var flat = function ( x ) { return String( x || '' ).replace( /\s+/g, ' ' ).trim(); };   // changed in words, not in spaces
			if ( r.unique && r.unique.close && flat( w.body ) === flat( r.body ) && ( ! email || flat( w.subject ) === flat( r.subject ) ) ) {
				return 'This draft reads too close to another message. Change a line, or press Try another.';
			}
			return '';
		}

		/* -------------------------------------------------------- Send: five seconds to undo, then the person's own mailbox */

		function sendEmail( resend ) {
			var r = draft || {}, w = words(), g = gap( w, true );
			if ( g ) { toast( g, 'error' ); return; }
			var line = qs( '[data-rc-sendrow]', panel ), st = qs( '[data-rc-status]', panel );
			var inputs = panel.querySelectorAll( 'input, textarea' );
			each( inputs, function ( x ) { x.readOnly = true; } );
			var my = gen, shown = 0, hidden = 0;
			line.innerHTML = '<span class="zest-rc-count" role="status" aria-live="polite" data-rc-left>Sending in ' + UNDO_S + '</span>' + button( 'undo', 'Undo', GO2 );
			var undoBtn = qs( '[data-rc-act="undo"]', line ), left = qs( '[data-rc-left]', line );
			focusOn( undoBtn );
			// Undo acts the moment a finger or a key goes down on it, and that touch never becomes a click on what is drawn next.
			var stopNow = function ( ev ) {
				if ( ev.type === 'keydown' && ev.key !== ' ' && ev.key !== 'Enter' ) { return; }
				if ( ev.cancelable ) { ev.preventDefault(); }
				if ( ! timer || my !== gen ) { return; }
				swallowClicks();
				undo();
			};
			[ 'pointerdown', 'mousedown', 'keydown' ].forEach( function ( t ) { undoBtn.addEventListener( t, stopNow ); } );
			undoBtn.addEventListener( 'touchstart', stopNow, { passive: false } );
			var ctl = {
				running: function () { return !! timer && my === gen; },
				left: function ( why ) { if ( ctl.running() ) { undo(); if ( why ) { toast( why, 'error' ); } } }
			};
			running();
			live.push( ctl );
			timer = setInterval( function () {
				if ( ! seen( panel ) || ! panel.contains( line ) || ! document.body.contains( undoBtn ) ) {
					stopTimer(); gen++;
					if ( document.body.contains( panel ) ) { undo(); }   // hidden, not gone: drawn back as not sent
					toast( 'Not sent: it was closed before it went. Press Send an email again.', 'error' );
					return;
				}
				if ( ! pressable( undoBtn ) ) {
					shown = 0;   // out of reach starts the five seconds again: the person always gets all of them
					hidden += TICK_MS;
					left.textContent = 'Waiting: keep this on screen to send';
					if ( hidden >= ( +ZESTReach.holdMs || HOLD_MAX_MS ) ) {
						stopTimer(); gen++;
						undo();
						toast( 'Not sent: Undo was out of sight for a minute.', 'error' );
					}
					return;
				}
				hidden = 0;
				shown += TICK_MS;
				if ( shown < UNDO_S * 1000 ) { left.textContent = 'Sending in ' + Math.ceil( ( UNDO_S * 1000 - shown ) / 1000 ); return; }
				stopTimer();
				if ( my === gen ) { goes( r, w, resend, { line: line, st: st, inputs: inputs } ); }
			}, TICK_MS );
		}

		/** The five seconds are over: it goes to the server, and its answer is shown whatever happened to the panel meanwhile. */
		function goes( r, w, resend, on ) {
			var req = { draft_id: r.draft_id, subject: w.subject, body: w.body };
			if ( resend ) { req.resend = '1'; }
			flying = true;
			box.classList.add( 'is-sending' );
			on.line.innerHTML = '<span class="zest-rc-count" role="status" aria-live="polite">Sending</span>';
			ctx.post( 'zest_reach_send', req ).then( function ( s ) {
				flying = false; box.classList.remove( 'is-sending' );
				s = s || {};
				finished( s, 'Sent from your mailbox to ' + ( r.first_name || 'the customer' ) + '.' + ( s.logged ? ' Recorded on ' + name + ': Emailed.' : ( s.log_why ? ' ' + s.log_why : '' ) ) );
			}, function ( err ) {
				flying = false; box.classList.remove( 'is-sending' );
				var d = errData( err );
				if ( d.done ) { finished( {}, errWords( err, 'That email was already sent.' ) ); return; }
				var other = d.settle && d.draft_id && +d.draft_id !== +r.draft_id;   // an EARLIER email of theirs may have gone
				var unsure = ! other && ( !! d.unsure || noAnswer( err ) );
				var m = unsure && ! d.message ? 'It may have gone. Check your Sent folder before sending again.' : errWords( err, 'The email could not be sent. Try again, or use Open in Mail.' );
				if ( ! seen( panel ) ) {
					// Hidden or gone: said in a toast too, so an answer that it may have gone is never lost.
					toast( other ? 'Not sent: an earlier email of yours on this estimate may have gone. Press Send an email on it to say whether it did.'
						: ( unsure ? 'It may have gone. Check your Sent folder, then press Send an email on that estimate to say whether it went.' : m ), 'error' );
					if ( ! document.body.contains( panel ) ) { return; }
				}
				each( on.inputs, function ( x ) { x.readOnly = unsure; } );
				if ( other ) {
					earlier = { draft_id: d.draft_id, words: w };
					drawSettle( { subject: d.subject || '', message: 'Your earlier email on this estimate may have gone. Check your Sent folder: did it go? Then this one can be sent.' } );
					return;
				}
				on.st.textContent = m;
				on.st.className = 'zest-rc-err zest-rc-status';
				// It may have gone: never offered again, the person says whether it went. Emailed within a day: only on their say.
				on.line.innerHTML = unsure ? wentRow() : ( d.recent ? button( 'send-anyway', 'Send another anyway', GO ) + button( 'close', 'Close' ) : sendRow( r ) );
			} );
		}

		function undo() {
			var w = words();
			stopTimer();
			gen++;
			drawEmail( draft || {}, w );
			var st = qs( '[data-rc-status]', panel );
			st.textContent = 'Not sent.';
			// The focus goes to these words: not into a box (a held key would type there) nor onto Send (it would start again).
			st.setAttribute( 'tabindex', '-1' );
			focusOn( st );
		}

		function settle( went, btn ) {
			var was = earlier, id = was ? was.draft_id : ( draft || {} ).draft_id;
			wait( btn, true );
			ctx.post( 'zest_reach_settle', { draft_id: id, went: went ? '1' : '0' } ).then( function ( s ) {
				s = s || {};
				if ( was ) {   // the earlier one is settled: the draft on screen comes back as it was
					toast( went ? 'Marked as sent.' + ( s.logged ? ' Recorded: Emailed.' : '' ) : 'Marked as not sent.', 'success' );
					drawEmail( draft || {}, was.words );
					return;
				}
				finished( s, went ? 'Marked as sent.' + ( s.logged ? ' Recorded on ' + name + ': Emailed.' : ( s.log_why ? ' ' + s.log_why : '' ) ) : 'Marked as not sent. Write a new one when you are ready.' );
			}, function ( err ) {
				wait( btn, false );
				toast( errWords( err, 'That could not be recorded. Try again.' ), 'error' );
			} );
		}

		/** The phone's own app takes the words; the person sends them there, then says here how it went. */
		function handOver( kind ) {
			var email = kind === 'email', w = words(), g = gap( w, email ), to = ( draft || {} ).to || '';
			if ( g ) { toast( g, 'error' ); return; }
			follow( email ? mailHref( to, w.subject, w.body ) : smsHref( to, w.body ) );
			asking( kind, '<p class="zest-rc-muted">' + ( email ? 'Your mail app has the email. Send it there, then say here.' : 'Messages has the text. Send it there, then say here.' ) + '</p>' );
		}

		/* -------------------------------------------------------- presses */

		box.addEventListener( 'click', function ( ev ) {
			ev.stopPropagation();   // nothing pressed in here opens the estimate around it
			var t = ev.target && ev.target.closest ? ev.target.closest( '[data-rc-kind], [data-rc-act], [data-rc-how]' ) : null;
			if ( ! t || ! box.contains( t ) ) { return; }
			ev.preventDefault();
			if ( flying ) { return; }
			var kind = t.getAttribute( 'data-rc-kind' ), how = t.getAttribute( 'data-rc-how' );
			if ( kind ) {
				if ( open === kind && ! panel.hidden ) { close(); } else { start( kind, false ); }   // a second press folds it away
				return;
			}
			if ( how ) { answerHow( how, t.getAttribute( 'data-rc-kind-of' ), t ); return; }
			var act = {
				close: close, undo: undo,
				again: function () { start( open, true ); },
				send: function () { sendEmail( false ); },
				'send-anyway': function () { sendEmail( true ); },
				went: function () { settle( true, t ); },
				'not-went': function () { settle( false, t ); },
				mail: function () { handOver( 'email' ); },
				sms: function () { handOver( 'text' ); },
				'save-talk': function () { saveTalk( t ); }
			}[ t.getAttribute( 'data-rc-act' ) ];
			if ( act ) { act(); }
		} );
		box.addEventListener( 'keydown', function ( ev ) {
			if ( ev.key !== 'Escape' || panel.hidden ) { return; }
			ev.stopPropagation();   // Escape folds this panel, never the sheet around it
			if ( flying ) { return; }
			if ( timer ) { undo(); return; }
			close();
		} );

		// Back from the phone's dialler, Messages or Mail in an app that reloaded meanwhile: ask how it went.
		var pend = pendingGet( est );
		if ( pend && meta.how && meta.how[ pend.kind ] ) {
			if ( pend.draft ) { draft = { draft_id: pend.draft }; }
			asking( pend.kind, '<p class="zest-rc-muted">' + ( pend.kind === 'call' ? 'You called them from here.' : ( pend.kind === 'text' ? 'You opened a text to them from here.' : 'You opened an email to them from here.' ) ) + '</p>' );
		}
	}

	/** holdMs: how long Undo may be out of reach before the email is not sent (a minute when 0). */
	var ZESTReach = window.ZESTReach = { v: 1, html: html, wire: wire, holdMs: 0 };
} )();
