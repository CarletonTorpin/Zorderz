/**
 * Zorderz Surveys — dashboard widget.
 *
 * Reads stats + recent follow-ups, and drives the batch / sync / send / check-reviews actions and
 * the Google reviews panel. All business decisions (status guard, review routing, safety floor,
 * one email per customer, which customer a Google review may be recorded on) are server-side;
 * this file is presentation + transport only, and what it decides about the screen comes from
 * widget-logic.js.
 *
 * It runs on the theme's kit of parts when the theme has it (window.ZDZ.ui): requests go
 * through ZDZ.ui.ajax, so a lost signal, a timeout or a server problem shows as a plain
 * sentence in the progress slot, and the buttons that send use ZDZ.ui.busy (one press at a
 * time). Without the kit it falls back to a plain fetch and its own busy state.
 *
 * Review emails are sent only after a question that says how many, with a tick for each customer. They go ONE customer
 * per request, in order, with "Sending 2 of 6": a slow CRM on
 * one customer never stops the rest. One summary of the press is sent back for the log. This
 * page never asks the site to email a customer again: only the settings screen can, after a
 * person has answered a question.
 *
 * A batch is worked through by the site in short steps; this page only asks for the next one until
 * it waits for somebody to say who gets a follow-up (widget-batch.js), or is done. A press goes on with
 * a batch that was left waiting.
 *
 * A customer nobody has handled is listed with the call notes showing; a tap opens the rest (widget-card.js).
 * The list comes page by page, the newest first, or for one earlier batch, or for the ones waiting too long.
 * One press of "Check reviews" keeps checking until nothing is left, and its last line is a
 * plain sentence. Everything shown is text: names, notes and reviews are never treated as markup.
 */
( function () {
	'use strict';

	/** The widget, once its markup is on the page. */
	function widget() {
		var cfg = window.zsvWidget || {}, noCall = String( cfg.no_call ) === '1';   // the page hands every number over as text, and "0" is true here
		var L = window.ZSVLogic;
		if ( ! cfg.ajaxurl || ! L ) {
			return;
		}
		var kit = ( window.ZDZ && window.ZDZ.ui && typeof window.ZDZ.ui.ajax === 'function' ) ? window.ZDZ.ui : null;

		function encode( data ) {
			var body = new URLSearchParams();
			Object.keys( data || {} ).forEach( function ( k ) {
				var v = data[ k ];
				if ( Array.isArray( v ) ) {
					v.forEach( function ( item ) { body.append( k + '[]', item ); } );
				} else {
					body.append( k, v );
				}
			} );
			return body;
		}

		/** One request; resolves with the `data` of {success:true,data}, rejects with a plain sentence. */
		function request( action, data ) {
			data = Object.assign( { nonce: cfg.nonce || '' }, data || {} );
			if ( kit ) {
				return kit.ajax( action, encode( data ), { timeout: 70000 } );
			}
			var body = encode( data );
			body.append( 'action', action );
			return fetch( cfg.ajaxurl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: body.toString()
			} ).then( function ( r ) {
				return r.json().catch( function () { throw new Error( 'The server did not answer properly. Try again in a minute.' ); } );
			} ).then( function ( res ) {
				if ( ! res || ! res.success ) {
					throw new Error( ( res && typeof res.data === 'string' ) ? res.data : 'That did not work.' );
				}
				return res.data;
			} );
		}

		function busy( btn, work ) {
			if ( kit && typeof kit.busy === 'function' ) {
				return kit.busy( btn, work );
			}
			if ( ! btn ) { return Promise.resolve( work() ); }
			if ( btn.disabled ) { return Promise.resolve(); }
			btn.disabled = true;
			btn.setAttribute( 'aria-busy', 'true' );
			var done = function () { btn.disabled = false; btn.removeAttribute( 'aria-busy' ); };
			return Promise.resolve().then( work ).then( function ( v ) { done(); return v; }, function ( e ) { done(); throw e; } );
		}

		var progress = document.getElementById( 'zsv-progress' );
		function say( text ) {
			if ( progress ) { progress.textContent = text || ''; }
		}
		function sayError( e ) {
			say( ( e && e.message ) ? e.message : 'That did not work. Try again in a minute.' );
		}

		function setText( id, val ) {
			var el = document.getElementById( id );
			if ( el ) { el.textContent = String( val ); }
		}

		function loadStats() {
			return request( 'zsv_stats', {} ).then( function ( d ) {
				d = d || {};
				setText( 'zsv-st-batches', d.batches != null ? d.batches : 0 );
				setText( 'zsv-st-leads', d.leads != null ? d.leads : 0 );
				setText( 'zsv-st-invited', d.invited != null ? d.invited : 0 );
				setText( 'zsv-st-reviews', d.reviews != null ? d.reviews : 0 );
			} ).catch( function () {} );
		}

		function statusChip( status ) {
			return '<span class="zsv-chip zsv-chip-' + escapeHtml( status || 'none' ) + '">' + escapeHtml( L.statusText( status ) ) + '</span>';
		}

		var escapeHtml = L.esc;

		var recent = [];
		var opened = {};   // customers whose panel a person opened: kept open when the list is drawn again
		var view = { batch: 0, day: '', waiting: false, open: false, pages: 1 };   // what the list shows, and how many pages of it
		var more = false, total = 0, late = 0, batches = null, batchPage = 1;
		var listRun = 0;   // the last list that was asked for: an earlier one that answers later is not drawn
		var listEl = document.getElementById( 'zsv-list' );
		var ownOnly = !! listEl && ( listEl.dataset || {} ).own === '1';   // somebody the site shows no customers: only their own tasks are asked for
		var viewsEl = document.getElementById( 'zsv-views' );
		var card = null;   // widget-card.js: everything in a customer's panel but the notes

		function rowOf( id ) {
			return recent.filter( function ( r ) { return ( parseInt( r.id, 10 ) || 0 ) === id; } )[ 0 ] || null;
		}

		function refreshSendButton() {
			var btn = document.getElementById( 'zsv-send' );
			if ( ! btn ) { return; }
			var n = L.sendable( recent, noCall ).length;
			btn.hidden = n === 0;
			btn.textContent = n === 1 ? 'Send 1 review email' : 'Send ' + n + ' review emails';
		}

		/** What is in a customer's panel: the job, the notes, and, once somebody opened it, the card. */
		function panelHtml( r, open ) {
			var details = [
				r.work ? 'Work: ' + r.work : '',
				r.date ? 'Added ' + String( r.added || r.date ) : '',
				r.emailed_at ? 'Emailed ' + String( r.emailed_text || r.emailed_at ) : ''
			].filter( Boolean ).join( ' \u00B7 ' );
			var body = card && open ? card.body( r ) : { before: '', after: '' };
			return ( details ? '<div class="zsv-row-details">' + escapeHtml( details ) + '</div>' : '' ) + body.before +
				( r.notes ? '<div class="zsv-row-notes">' + escapeHtml( r.notes ) + '</div>' : '' ) + body.after;
		}

		function hintText( r, open ) {
			return L.hintLabel( r, open ) || ( card ? 'Tap for details' : '' );
		}

		/**
		 * One customer. A customer nobody has handled yet is drawn with the call notes showing (the
		 * panel carries zsv-notes-first: laid out, notes only); the rest of the panel waits for the tap.
		 */
		function rowHtml( r ) {
			var id = parseInt( r.id, 10 ) || 0;
			var meta = [ r.city, r.reviewed ? 'reviewed' : ( r.invited ? 'invited' : L.elsewhereText( r ) ) ].concat( L.badges( r ) ).filter( Boolean ).join( ' \u00B7 ' );
			var first = L.notesFirst( r );
			var open = !! opened[ id ];
			var hint = hintText( r, open );
			var html = '<div class="zsv-row" data-id="' + id + '">' +
				'<div class="zsv-row-main"><span class="zsv-row-name">' + escapeHtml( r.name ) + '</span>' + statusChip( r.status ) + '</div>' +
				'<div class="zsv-row-meta">' + escapeHtml( meta ) + '</div>';
			if ( hint ) {
				html += '<button type="button" class="zsv-row-hint" aria-expanded="' + ( open ? 'true' : 'false' ) + '" aria-controls="zsv-panel-' + id + '">' + escapeHtml( hint ) + '</button>' +
					'<div class="zsv-row-panel' + ( first ? ' zsv-notes-first' : '' ) + ( open ? ' zsv-expanded' : '' ) + '" id="zsv-panel-' + id + '">' + panelHtml( r, open ) + '</div>';
			}
			return html + '</div>';
		}

		/** Draw something again without taking the field somebody is typing in away from them. */
		function keepFocus( draw ) {
			var a = document.activeElement, field = a && a.getAttribute ? a.getAttribute( 'data-field' ) : '';
			var box = field ? a.closest( '.zsv-passed' ) || a.closest( '.zsv-row' ) : null;
			var task = box ? box.getAttribute( 'data-task' ) : '', at = box ? [ a.selectionStart, a.selectionEnd ] : null;
			draw();
			if ( ! box ) { return; }
			var el = document.querySelector( '#zsv-widget ' + ( task ? '.zsv-passed[data-task="' + task + '"]' : '.zsv-row[data-id="' + box.getAttribute( 'data-id' ) + '"]' ) + ' [data-field="' + field + '"]' );
			if ( ! el || el === document.activeElement ) { return; }
			el.focus();
			try { if ( at[ 0 ] != null ) { el.setSelectionRange( at[ 0 ], at[ 1 ] ); } } catch ( e ) { /* a list has no cursor */ }
		}

		function drawViews() {
			if ( ! viewsEl ) { return; }
			viewsEl.hidden = false;
			viewsEl.innerHTML = L.viewsHtml( view, late, batches );
		}

		function drawList() {
			if ( ! listEl ) { return; }
			keepFocus( function () {
				listEl.innerHTML = recent.length
					? recent.map( rowHtml ).join( '' ) + ( more ? '<button type="button" class="zsv-btn zsv-btn-secondary" data-more="1">' + escapeHtml( 'Show more (' + recent.length + ' of ' + total + ' shown)' ) + '</button>' : '' )
					: '<div class="zsv-empty">' + escapeHtml( view.waiting ? 'Nobody has waited too long.' : 'No follow-ups yet.' ) + '</div>';
			} );
			refreshSendButton();
			drawViews();
			if ( card ) {
				recent.forEach( function ( r ) { if ( opened[ parseInt( r.id, 10 ) || 0 ] ) { card.opened( parseInt( r.id, 10 ) ); } } );
			}
		}

		/** Ask for one page of the list. Resolves with the page, or null when another list was asked for meanwhile. */
		function askPage( run, n ) {
			var ask = {};
			if ( n > 1 ) { ask.page = n; }
			if ( view.batch ) { ask.batch = view.batch; }
			if ( view.waiting ) { ask.waiting = 1; }
			return request( 'zsv_recent', ask ).then( function ( d ) {
				if ( run !== listRun ) { return null; }
				d = Array.isArray( d ) ? { rows: d } : d || {};
				more = !! d.more;
				late = parseInt( d.waiting, 10 ) || 0;
				total = parseInt( d.total, 10 ) || ( d.rows || [] ).length;
				return d;
			} );
		}

		/** Add a page to what is there: a customer who moved a page on because newer ones came is not listed twice. */
		function addPage( rows, d ) {
			var had = {};
			rows.forEach( function ( r ) { had[ r.id ] = true; } );
			return rows.concat( ( d.rows || [] ).filter( function ( r ) { return ! had[ r.id ]; } ) );
		}

		/** The list again, as many pages as were showing. */
		function loadRecent() {
			if ( ! listEl ) { return Promise.resolve(); }
			var run = ++listRun, rows = [];
			function next( n ) {
				return askPage( run, n ).then( function ( d ) {
					if ( ! d ) { return null; }
					rows = addPage( rows, d );
					if ( d.more && n < view.pages ) { return next( n + 1 ); }
					recent = rows;
					drawList();
					return null;
				} );
			}
			return next( 1 ).catch( function ( e ) {
				if ( run !== listRun ) { return; }
				var why = ( e && e.message ) || 'Could not load follow-ups.';
				if ( recent.length ) { say( why ); return; }   // the list that was there stays
				listEl.innerHTML = '<div class="zsv-empty">' + escapeHtml( why === 'Unauthorized' ? 'The survey list is not open to you.' : why ) + '</div>';
			} );
		}

		/** Another list: a batch, the ones waiting too long, or the newest again. */
		function show( next, btn ) {
			view = Object.assign( { batch: 0, day: '', waiting: false, open: false, pages: 1 }, next );
			drawViews();
			return busy( btn, loadRecent );
		}

		function loadBatches() {
			var page = batchPage;
			return request( 'zsv_batches', page > 1 ? { page: page } : {} ).then( function ( d ) {
				if ( page !== batchPage ) { return; }
				batches = { batches: ( page > 1 && batches ? batches.batches : [] ).concat( ( d && d.batches ) || [] ), more: !! ( d && d.more ) };
				drawViews();
			} ).catch( function ( e ) { view.open = false; batches = null; drawViews(); sayError( e ); } );
		}

		if ( viewsEl ) {
			viewsEl.addEventListener( 'click', function ( e ) {
				var b = e.target && e.target.closest ? e.target.closest( 'button' ) : null;
				if ( ! b || b.disabled ) { return; }
				var what = b.getAttribute( 'data-view' ), id = parseInt( b.getAttribute( 'data-batch' ), 10 ) || 0;
				if ( id ) {
					var one = ( ( batches && batches.batches ) || [] ).filter( function ( x ) { return x.id === id; } )[ 0 ] || {};
					show( { batch: id, day: one.day || '' }, b );
				} else if ( what === 'all' ) {
					show( {}, b );
				} else if ( what === 'waiting' ) {
					show( { waiting: true }, b );
				} else if ( what === 'older' ) {
					batchPage++;
					busy( b, loadBatches );
				} else if ( what === 'batches' ) {
					view.open = ! view.open;
					batches = null;
					batchPage = 1;
					drawViews();
					if ( view.open ) { loadBatches(); }
				}
			} );
		}

		// A tap on the hint opens the whole panel; a second tap folds it back (to its notes, where they were showing).
		if ( listEl ) {
			listEl.addEventListener( 'click', function ( e ) {
				var next = e.target && e.target.closest ? e.target.closest( '[data-more]' ) : null;
				if ( next ) {
					var run = ++listRun;
					busy( next, function () {
						return askPage( run, view.pages + 1 ).then( function ( d ) {
							if ( ! d ) { return; }
							view.pages++;
							recent = addPage( recent, d );
							drawList();
						} ).catch( sayError );
					} );
					return;
				}
				var hint = e.target && e.target.closest ? e.target.closest( '.zsv-row-hint' ) : null;
				if ( ! hint ) { return; }
				var row = hint.closest( '.zsv-row' );
				var panel = row ? row.querySelector( '.zsv-row-panel' ) : null;
				if ( ! panel ) { return; }
				var id = parseInt( row.getAttribute( 'data-id' ), 10 ) || 0;
				var open = ! panel.classList.contains( 'zsv-expanded' );
				panel.classList.toggle( 'zsv-expanded', open );
				hint.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
				if ( open ) { opened[ id ] = true; } else { delete opened[ id ]; }
				var data = rowOf( id ) || {};
				hint.textContent = hintText( data, open );
				if ( card && data.id ) {
					panel.innerHTML = panelHtml( data, open );
					if ( open ) { card.opened( id ); }
				}
			} );
		}

		if ( window.ZSVCard && listEl ) {
			card = window.ZSVCard.attach( {
				list: listEl,
				tasks: document.getElementById( 'zsv-tasks' ),
				request: request,
				busy: busy,
				row: rowOf,
				keepFocus: keepFocus,
				reload: function () { return Promise.all( [ loadStats(), loadRecent() ] ); },
				places: cfg.review_places || {}
			} );
		}

		/** Hold these buttons while something else runs; what comes back lets go of the ones it held. */
		function hold( ids ) {
			var held = ids.map( function ( id ) { return document.getElementById( id ); } ).filter( function ( b ) { return b && ! b.disabled; } );
			held.forEach( function ( b ) { b.disabled = true; } );
			return function () { held.forEach( function ( b ) { b.disabled = false; } ); };
		}

		/* Sync operator notes: step after step until every follow-up of the window was asked about. */
		var syncBtn = document.getElementById( 'zsv-sync' );
		if ( syncBtn ) {
			syncBtn.addEventListener( 'click', function () {
				busy( syncBtn, function () {
					var run = L.newSyncRun();
					var release = hold( [ 'zsv-run-batch', 'zsv-check-reviews', 'zsv-send' ] );
					function step() {
						return request( 'zsv_sync', run.after ? { after: run.after } : {} ).then( function ( d ) {
							L.addSyncStep( run, d );
							if ( run.over ) { say( L.syncText( run ) ); return null; }
							say( L.syncProgress( run ) );
							return step();
						} );
					}
					say( 'Reading call notes from the CRM\u2026' );
					return step().catch( sayError ).then( function () {
						release();
						return Promise.all( [ loadStats(), loadRecent() ] );   // after an error too: what was read is there
					} );
				} );
			} );
		}

		/*
		 * Run batch: step after step until the site says it is done or waits for somebody to look over its customers
		 * (widget-batch.js), or an error says why it stopped. go() is used by the press and by the answer to that question.
		 */
		var batchBtn = document.getElementById( 'zsv-run-batch' );
		var lookOver = null;
		function go( first ) {
			var run = L.newBatchRun();
			var release = hold( [ 'zsv-sync', 'zsv-check-reviews', 'zsv-send', 'zsv-run-batch' ] );
			run.id = first.batch || '';
			function step( data ) {
				return request( 'zsv_run_batch', data ).then( function ( d ) {
					L.addBatchStep( run, d );
					if ( lookOver && ( run.waiting || run.over || d.phase === 'create' ) ) { lookOver.show( run.waiting ? d : null ); }
					if ( run.waiting ) { say( '' ); return null; }
					if ( run.over ) { view = { batch: 0, day: '', waiting: false, open: false, pages: 1 }; say( L.batchDoneText( run ) ); return null; }
					if ( run.stuck ) { throw new Error( L.batchStuckText( run ) ); }
					say( L.batchProgress( run ) );
					return step( { batch: run.id } );
				} );
			}
			if ( ! run.id ) { say( 'Reading paid invoices\u2026' ); }
			return step( first ).catch( function ( e ) {
				var words = ( e && e.message ) || 'That did not work. Try again in a minute.';
				if ( lookOver && lookOver.said( words ) ) { say( '' ); } else { say( words ); }
			} ).then( function () {
				release();
				if ( lookOver ) { lookOver.load(); }
				return Promise.all( [ loadStats(), loadRecent() ] );   // after an error too: what was opened is there
			} );
		}
		if ( window.ZSVBatch && ! ownOnly ) {
			lookOver = window.ZSVBatch.attach( {
				look: document.getElementById( 'zsv-look' ),
				prep: document.getElementById( 'zsv-prep' ),
				request: request,
				busy: busy,
				say: say,
				go: go,
				size: cfg.batch_size,
				word: cfg.prefer_word
			} );
		}
		if ( batchBtn ) {
			batchBtn.addEventListener( 'click', function () {
				busy( batchBtn, function () { return go( lookOver ? lookOver.ask() : {} ); } );
			} );
		}

		/*
		 * Check reviews: one press checks until nothing is left (L.shouldCheckAgain), every pass its
		 * own request, never repeated by the kit. The last line stays under the buttons until the
		 * next check. Nothing here sends an email.
		 */
		var checkBtn = document.getElementById( 'zsv-check-reviews' );
		var checkStatus = document.getElementById( 'zsv-review-status' );
		if ( checkBtn ) {
			checkBtn.addEventListener( 'click', function () {
				var tot = L.newTotals();
				function show( text ) {
					say( '' );
					if ( checkStatus ) {
						checkStatus.textContent = text;
						checkStatus.hidden = false;
					} else {
						say( text );
					}
				}
				function pass() {
					return request( 'zsv_check_reviews', {} ).then( function ( d ) {
						d = d || {};
						L.addPass( tot, d );
						// A later pass that cannot run at all: what the earlier passes did is still said.
						if ( d.error && tot.passes > 1 ) { throw new Error( String( d.error ) ); }
						if ( L.shouldCheckAgain( tot, d ) ) {
							say( 'Checking for new reviews\u2026 ' + L.countOf( tot.checked, 'customer', 'customers' ) + ' checked so far' );
							return pass();
						}
						show( L.reviewResultText( tot, d ) );
					} );
				}
				say( 'Checking for new reviews\u2026' );
				var release = hold( [ 'zsv-run-batch', 'zsv-sync' ] );
				busy( checkBtn, function () {
					return pass().catch( function ( e ) {
						show( L.reviewErrorText( tot, ( e && e.message ) || '' ) );
					} ).then( function () {
						release();
						return tot.found > 0 ? Promise.all( [ loadStats(), loadRecent() ] ) : null;
					} );
				} );
			} );
		}

		/** One customer per request, in order; one summary of the press for the log. */
		var sendBtn = document.getElementById( 'zsv-send' );
		function sendTo( ids ) {
			var results = [];
			busy( sendBtn, function () {
				var release = hold( [ 'zsv-run-batch', 'zsv-sync' ] );
				var chain = Promise.resolve();
				ids.forEach( function ( id, i ) {
					chain = chain.then( function () {
						say( 'Sending ' + ( i + 1 ) + ' of ' + ids.length + '\u2026' );
						// No send_again here, ever: a customer the site says was emailed stays emailed once.
						return request( 'zsv_send_invite', { lead_id: id } ).then( function ( r ) {
							results.push( r && r.result ? r : { id: id, result: 'failed', reason: 'no_answer' } );
						}, function () {
							results.push( { id: id, result: 'failed', reason: 'request_failed' } );
						} );
					} );
				} );
				return chain.then( function () {
					release();
					say( L.sendSummary( results, ids.length ) );
					request( 'zsv_send_log', { results: JSON.stringify( results ) } ).catch( function () {} );
					return Promise.all( [ loadStats(), loadRecent() ] );
				} );
			} );
		}

		/*
		 * The question comes first: "Send survey emails to 3 customers?", with a tick for each. The customers are the ones
		 * the list showed when the button was pressed; the list may be drawn again meanwhile and the question stays as it is.
		 */
		var askEl = document.getElementById( 'zsv-ask' );
		var asking = null;
		function drawAsk() {
			if ( ! askEl ) { return; }
			askEl.innerHTML = asking ? L.askSendHtml( asking.rows, asking.off ) : '';
			askEl.hidden = ! asking;
			var q = asking && askEl.querySelector( '.zsv-ask-q' );
			if ( q && q.focus ) { q.focus(); }
		}
		if ( sendBtn && askEl ) {
			sendBtn.addEventListener( 'click', function () {
				var rows = L.sendable( recent, noCall ).filter( function ( r ) { return parseInt( r.id, 10 ) > 0; } );
				asking = asking || ! rows.length ? null : { rows: rows, off: {} };   // a second press folds the question away
				drawAsk();
			} );
			askEl.addEventListener( 'change', function ( e ) {
				var id = asking && e.target ? parseInt( e.target.getAttribute( 'data-id' ), 10 ) || 0 : 0;
				if ( ! id ) { return; }
				if ( e.target.checked ) { delete asking.off[ id ]; } else { asking.off[ id ] = true; }
				var n = L.ticked( asking.rows, asking.off ).length;
				var q = askEl.querySelector( '.zsv-ask-q' ), go = askEl.querySelector( '.zsv-ask-go' );
				if ( q ) { q.textContent = L.askSendTitle( n ); }
				if ( go ) { go.textContent = 'Send ' + n; go.disabled = n === 0; }
			} );
			askEl.addEventListener( 'click', function ( e ) {
				var b = asking && e.target && e.target.closest ? e.target.closest( 'button' ) : null;
				if ( ! b || b.disabled ) { return; }
				if ( b.classList.contains( 'zsv-ask-go' ) ) {
					var ids = L.ticked( asking.rows, asking.off ).map( function ( r ) { return parseInt( r.id, 10 ); } );
					asking = null;   // first, so that a second press finds no question to answer
					drawAsk();
					if ( ids.length ) { sendTo( ids ); }
					return;
				}
				if ( b.classList.contains( 'zsv-ask-cancel' ) ) {
					asking = null;
				} else if ( b.classList.contains( 'zsv-ask-every' ) ) {
					asking.off = {};
				} else if ( b.classList.contains( 'zsv-ask-none' ) ) {
					asking.rows.forEach( function ( r ) { asking.off[ r.id ] = true; } );
				}
				drawAsk();
			} );
		}

		/*
		 * Google reviews: the business's own reviews, read hourly by the site and matched there to a
		 * surveyed customer by the reviewer's public name. Watch-only until an administrator turns
		 * automatic recording on. A person can Confirm one of the customers the site offered, or say
		 * "Not them". Hidden until the site is connected to Google.
		 */
		var grEl = document.getElementById( 'zsv-greviews' );

		function grRender( d ) {
			if ( ! grEl ) { return; }
			if ( ! d || ! d.ready ) { grEl.hidden = true; grEl.innerHTML = ''; return; }
			var last = L.grLastText( d.last );
			var html = '<div class="zsv-gr-head"><strong>Google reviews</strong>' +
				'<span class="zsv-gr-mode">' + escapeHtml( L.grModeText( !! d.automatic ) ) + '</span>' +
				( last ? '<span class="zsv-gr-last">' + escapeHtml( last ) + '</span>' : '' ) + '</div>';
			var rows = '';
			( d.items || [] ).slice( 0, 10 ).forEach( function ( it ) {
				var st = L.grStatus( it );
				var what;
				if ( st.kind === 'ask' ) {
					what = '<span class="zsv-gr-q">' + escapeHtml( st.text ) + '</span> ' + st.offer.map( function ( c ) {
						var who = L.grOfferLabel( c, st.offer );
						return c.reviewed
							? '<span class="zsv-gr-none">' + escapeHtml( who + ' (already has a review)' ) + '</span>'
							: '<button type="button" class="zsv-btn zsv-btn-secondary zsv-btn-sm zsv-gr-confirm" data-review="' + escapeHtml( it.id ) + '" data-lead="' + ( parseInt( c.id, 10 ) || 0 ) + '" data-name="' + escapeHtml( who ) + '">' + escapeHtml( 'Confirm: ' + who ) + '</button>';
					} ).join( ' ' ) +
					' <button type="button" class="zsv-btn zsv-btn-secondary zsv-btn-sm zsv-gr-dismiss" data-review="' + escapeHtml( it.id ) + '">Not them</button>';
				} else {
					what = '<span class="zsv-gr-' + ( st.kind === 'done' ? 'done' : 'none' ) + '">' + escapeHtml( st.text ) + '</span>';
				}
				var n = parseInt( it.stars, 10 ) || 0;
				rows += '<div class="zsv-gr-row"><div class="zsv-gr-top"><span class="zsv-gr-stars" role="img" aria-label="' + n + ' stars">' + L.stars( n ) + '</span> ' +
					'<strong>' + escapeHtml( it.reviewer || 'A Google user' ) + '</strong> <span class="zsv-gr-date">' + escapeHtml( it.date ) + '</span></div>' +
					( it.snippet ? '<div class="zsv-gr-snip">\u201C' + escapeHtml( it.snippet ) + '\u201D</div>' : '' ) +
					'<div class="zsv-gr-what">' + what + '</div></div>';
			} );
			if ( ! rows ) {
				rows = '<p class="zsv-gr-none">' + escapeHtml( 'No new Google reviews in the last ' + ( parseInt( d.lookback, 10 ) || 60 ) + ' days yet.' ) + '</p>';
			}
			var admin = d.can_admin
				? '<div class="zsv-gr-admin"><button type="button" class="zsv-btn zsv-btn-secondary zsv-btn-sm" id="zsv-gr-now">Check Google now</button> ' +
					'<button type="button" class="zsv-btn zsv-btn-secondary zsv-btn-sm" id="zsv-gr-mode" data-on="' + ( d.automatic ? '0' : '1' ) + '">' +
					( d.automatic ? 'Turn off automatic recording' : 'Turn on automatic recording' ) + '</button></div>'
				: '';
			grEl.innerHTML = html + rows + admin;
			grEl.hidden = false;
		}

		function grLoad() {
			if ( ! grEl ) { return; }
			request( 'zsv_greviews_list', {} ).then( grRender, function () { /* the panel stays as it was */ } );
		}

		if ( grEl ) {
			grEl.addEventListener( 'click', function ( e ) {
				var b = e.target && e.target.closest ? e.target.closest( 'button' ) : null;
				if ( ! b || b.disabled ) { return; }
				var act = null, data = {};
				if ( b.classList.contains( 'zsv-gr-confirm' ) ) {
					if ( ! window.confirm( 'Record this Google review on ' + ( b.getAttribute( 'data-name' ) || 'this customer' ) + '?\n\nTheir survey lead will also be closed as Won in the CRM.' ) ) { return; }
					act = 'zsv_greviews_confirm';
					data = { review_id: b.getAttribute( 'data-review' ), lead_id: b.getAttribute( 'data-lead' ) };
				} else if ( b.classList.contains( 'zsv-gr-dismiss' ) ) {
					act = 'zsv_greviews_dismiss';
					data = { review_id: b.getAttribute( 'data-review' ) };
				} else if ( b.id === 'zsv-gr-now' ) {
					act = 'zsv_greviews_check_now';
				} else if ( b.id === 'zsv-gr-mode' ) {
					var on = b.getAttribute( 'data-on' ) === '1';
					if ( on && ! window.confirm( 'Record sure matches automatically from now on?\n\nA sure match is a full name (or first name and last initial) that fits exactly one surveyed customer. The review is recorded on that customer; their lead is closed as Won only where the auto-close policy allows it, and is otherwise left for a person.\n\nWhat is listed now is not recorded: it stays for a person to confirm.' ) ) { return; }
					act = 'zsv_greviews_mode';
					data = { automatic: on ? '1' : '0' };
				}
				if ( ! act ) { return; }
				busy( b, function () {
					return request( act, data ).then( function ( d ) {
						grRender( d );
						if ( act === 'zsv_greviews_confirm' ) { return Promise.all( [ loadStats(), loadRecent() ] ); }
					} ).catch( sayError );
				} );
			} );
		}

		( window.zdzWhenShown || function ( el, fn ) { fn(); } )( document.getElementById( 'zsv-widget' ), function () {
			if ( card ) { card.loadTasks(); }
			if ( ownOnly ) { return; }
			loadStats();
			loadRecent();
			if ( lookOver ) { lookOver.load(); }
			grLoad();
		} );
	}

	/*
	 * The theme draws the apps' markup after this file has run and then says so (zdz_widgets_rendered). Whichever comes
	 * last, the widget starts then, and once for each piece of markup.
	 */
	function start() {
		var root = document.getElementById( 'zsv-widget' );
		if ( ! root || root.getAttribute( 'data-zsv-started' ) ) {
			return;
		}
		root.setAttribute( 'data-zsv-started', '1' );
		widget();
	}
	document.addEventListener( 'zdz_widgets_rendered', start );
	document.addEventListener( 'DOMContentLoaded', start );
	start();
} )();
