/*!
 * Zorderz Theme — Dashboard Personalization
 *
 *   (1) Drag-to-reorder number cards: the order is kept with the person (/user-prefs).
 *   (2) The Personal Records strip below them (/user-records).
 *
 * It can never hold the page up: a fixed number of tries (0, 2, 5, and 10 s after the preferences arrive), every
 * request given up after 8 s, and an error anywhere here switches this script off for the rest of the session.
 * By hand, in the browser's console: zdzDashboardPersonalization.disable() or .enable(), then reload.
 */
( function () {
	'use strict';

	try {
		if ( window.sessionStorage && sessionStorage.getItem( 'zdz_disable_personalization' ) === '1' ) {
			console.info( '[zdz] personalization disabled by kill switch' );
			return;
		}
	} catch ( _ ) {}

	var T;
	try { T = window.zdzData; } catch ( _ ) { T = null; }
	if ( ! T || ! T.apiUrl || ! T.nonce ) { return; }

	var API   = String( T.apiUrl ).replace( /\/$/, '' );
	var NONCE = T.nonce;
	var FETCH_TIMEOUT_MS = 8000;

	var state = {
		cardOrder:   [],
		records:     {},
		prefsLoaded: false
	};

	function tripKillSwitch( err ) {
		try {
			console.warn( '[zdz] personalization tripped — disabling for this session', err );
			sessionStorage.setItem( 'zdz_disable_personalization', '1' );
		} catch ( _ ) {}
	}

	function safe( fn ) {
		return function () {
			try { return fn.apply( this, arguments ); }
			catch ( err ) { tripKillSwitch( err ); }
		};
	}

	function restFetch( path, opts ) {
		opts = opts || {};
		opts.headers = opts.headers || {};
		opts.headers[ 'X-WP-Nonce' ] = NONCE;
		opts.credentials = 'same-origin';

		var ctrl, timer = null;
		try { ctrl = new AbortController(); opts.signal = ctrl.signal; } catch ( _ ) { ctrl = null; }
		if ( ctrl ) {
			timer = setTimeout( function () { try { ctrl.abort(); } catch ( _ ) {} }, FETCH_TIMEOUT_MS );
		}

		return fetch( API + path, opts )
			.then( function ( r ) {
				if ( timer ) { clearTimeout( timer ); timer = null; }
				if ( ! r.ok ) { throw new Error( 'HTTP ' + r.status ); }
				return r.json();
			} )
			.catch( function () {
				if ( timer ) { clearTimeout( timer ); timer = null; }
				return null;
			} );
	}

	/* ── Prefs + records fetch ────────────────────────────────── */

	function loadPrefs() {
		return restFetch( '/user-prefs' ).then( function ( res ) {
			if ( res && res.success && res.data ) {
				if ( Array.isArray( res.data.card_order ) ) {
					state.cardOrder = res.data.card_order.slice();
				}
			}
			state.prefsLoaded = true;
		} );
	}

	function savePrefs() {
		// Fire-and-forget; never block UI.
		restFetch( '/user-prefs', {
			method:  'POST',
			headers: { 'Content-Type': 'application/json' },
			body:    JSON.stringify( { card_order: state.cardOrder } )
		} );
	}

	// Is this an account in Privacy View? The flag arrives as WordPress writes a true: the string "1".
	function inPrivacyView() {
		var v = window.zdzData ? window.zdzData.privacyView : null;
		return v === true || v === 1 || ( typeof v === 'string' && v !== '' && v !== '0' && v.toLowerCase() !== 'false' );
	}

	function loadRecords() {
		if ( inPrivacyView() ) { return Promise.resolve(); }   // its figures are never asked for
		return restFetch( '/user-records' ).then( function ( res ) {
			if ( res && res.success && res.data && res.data.records ) {
				state.records = res.data.records;
			}
		} );
	}

	/* ── DOM helpers ──────────────────────────────────────────── */

	function findGrid() {
		try { return document.querySelector( '.kpi-grid' ); } catch ( _ ) { return null; }
	}
	function cardId( card ) {
		var slot = card && card.querySelector ? card.querySelector( '[data-zdz-kpi]' ) : null;
		return slot ? slot.getAttribute( 'data-zdz-kpi' ) : null;
	}

	/* ── Drag handle per card ─────────────────────────────────── */

	function augmentCard( card ) {
		if ( card.__zdzAugmented ) { return; }
		var cid = cardId( card );
		if ( ! cid ) { return; }
		card.__zdzAugmented = true;
		card.setAttribute( 'data-zdz-card-id', cid );

		var handle = document.createElement( 'button' );
		handle.className = 'zdz-drag-handle';
		handle.type = 'button';
		handle.setAttribute( 'aria-label', 'Drag to reorder card' );
		handle.innerHTML = '<span aria-hidden="true">⋮⋮</span>';
		// a click on the handle never opens the card's sheet
		handle.addEventListener( 'click', function ( e ) { e.stopPropagation(); } );
		card.insertBefore( handle, card.firstChild );
	}

	function applyOrder( grid ) {
		if ( ! state.cardOrder.length ) { return; }
		var cards   = grid.querySelectorAll( '.kpi-card' );
		var current = [];
		for ( var i = 0; i < cards.length; i++ ) {
			current.push( cards[ i ].getAttribute( 'data-zdz-card-id' ) || cardId( cards[ i ] ) );
		}
		var needs = false;
		for ( var j = 0; j < state.cardOrder.length; j++ ) {
			if ( current[ j ] !== state.cardOrder[ j ] ) { needs = true; break; }
		}
		if ( ! needs ) { return; }
		for ( var k = 0; k < state.cardOrder.length; k++ ) {
			var card = grid.querySelector( '[data-zdz-card-id="' + state.cardOrder[ k ] + '"]' );
			if ( card ) { grid.appendChild( card ); }
		}
	}

	function bindDrag( grid ) {
		if ( grid.__zdzDragBound ) { return; }
		grid.__zdzDragBound = true;

		var dragging = null;
		var placeholder = null;

		grid.addEventListener( 'pointerdown', safe( function ( ev ) {
			var handle = ev.target && ev.target.closest ? ev.target.closest( '.zdz-drag-handle' ) : null;
			if ( ! handle ) { return; }
			var card = handle.closest( '.kpi-card' );
			if ( ! card ) { return; }
			ev.preventDefault();
			ev.stopPropagation();
			try { handle.setPointerCapture( ev.pointerId ); } catch ( _ ) {}
			dragging = card;
			placeholder = document.createElement( 'div' );
			placeholder.className = 'zdz-card-placeholder';
			placeholder.style.height = card.offsetHeight + 'px';
			card.classList.add( 'is-dragging' );
			card.parentNode.insertBefore( placeholder, card.nextSibling );
		} ) );

		grid.addEventListener( 'pointermove', safe( function ( ev ) {
			if ( ! dragging ) { return; }
			var after = getDragAfterElement( grid, ev.clientY );
			if ( after == null ) {
				grid.appendChild( placeholder );
				grid.appendChild( dragging );
			} else {
				grid.insertBefore( placeholder, after );
				grid.insertBefore( dragging, after );
			}
		} ) );

		function finish() {
			try {
				if ( ! dragging ) { return; }
				dragging.classList.remove( 'is-dragging' );
				if ( placeholder && placeholder.parentNode ) {
					placeholder.parentNode.removeChild( placeholder );
				}
				dragging = null;
				placeholder = null;
				var cards = grid.querySelectorAll( '.kpi-card' );
				var order = [];
				for ( var i = 0; i < cards.length; i++ ) {
					var cid = cards[ i ].getAttribute( 'data-zdz-card-id' ) || cardId( cards[ i ] );
					if ( cid ) { order.push( cid ); }
				}
				state.cardOrder = order;
				savePrefs();
			} catch ( err ) { tripKillSwitch( err ); }
		}

		grid.addEventListener( 'pointerup',     finish );
		grid.addEventListener( 'pointercancel', finish );
	}

	function getDragAfterElement( grid, y ) {
		var cards = grid.querySelectorAll( '.kpi-card:not(.is-dragging)' );
		var closestEl  = null;
		var closestOff = -Infinity;
		for ( var i = 0; i < cards.length; i++ ) {
			var box = cards[ i ].getBoundingClientRect();
			var offset = y - box.top - box.height / 2;
			if ( offset < 0 && offset > closestOff ) {
				closestOff = offset;
				closestEl  = cards[ i ];
			}
		}
		return closestEl;
	}

	/* ── Personal Records strip ───────────────────────────────── */

	function injectRecordsStrip( grid ) {
		if ( document.querySelector( '.zdz-records-strip' ) ) { return; }
		var strip = document.createElement( 'section' );
		strip.className = 'zdz-records-strip is-empty';
		strip.setAttribute( 'aria-label', 'Personal records' );
		strip.innerHTML =
			'<h4 class="zdz-records-title">Personal Records</h4>' +
			'<div class="zdz-records-grid" data-zdz-personal-records></div>';
		grid.parentNode.insertBefore( strip, grid.nextSibling );
		renderRecords();
	}

	function renderRecords() {
		/** The day of a record (kept in UTC, "2026-12-06 01:14:00") on this device's clock. */
		function recordDay( utc ) {
			var d = new Date( String( utc ).replace( ' ', 'T' ) + 'Z' );
			return isNaN( d.getTime() ) ? '' : d.getFullYear() + '-' + ( '0' + ( d.getMonth() + 1 ) ).slice( -2 ) + '-' + ( '0' + d.getDate() ).slice( -2 );
		}

		var el = document.querySelector( '[data-zdz-personal-records]' );
		if ( ! el ) { return; }
		// Counts of work done, no money. The two marked "only when kept" wait for an app that tells of finished jobs and
		// answered surveys (zdz_job_completed, zdz_survey_completed): an empty tile nobody can fill is not shown.
		var order = [
			[ 'most_jobs_in_week',          'Most Jobs/Week',       function ( v ) { return Math.round( v ); }, 'only when kept' ],
			[ 'most_estimates_in_month',    'Most Estimates/Mo',    function ( v ) { return Math.round( v ); } ],
			[ 'most_new_clients_in_month',  'New Clients/Mo',       function ( v ) { return Math.round( v ); } ],
			[ 'longest_activity_streak',    'Longest Streak',       function ( v ) { return v + ' days'; } ],
			[ 'most_surveys_in_month',      'Surveys/Mo',           function ( v ) { return Math.round( v ); }, 'only when kept' ]
		];
		var any  = false;
		var html = '';
		for ( var i = 0; i < order.length; i++ ) {
			var p   = order[ i ];
			var rec = state.records[ p[0] ];
			if ( rec ) { any = true; } else if ( p[3] ) { continue; }
			html += '<div class="zdz-record-tile">' +
				'<div class="zdz-record-label">' + p[1] + '</div>' +
				'<div class="zdz-record-value">' + ( rec ? p[2]( Number( rec.record_value ) ) : '–' ) + '</div>' +
				( rec && rec.achieved_at ? '<div class="zdz-record-date">' + recordDay( rec.achieved_at ) + '</div>' : '' ) +
			'</div>';
		}
		el.innerHTML = html;
		var strip = document.querySelector( '.zdz-records-strip' );
		// An account in Privacy View is shown the strip, never a figure in it.
		if ( inPrivacyView() ) {
			el.innerHTML = '<div class="personal-records-empty">Hidden in Privacy View</div>';
			if ( strip ) { strip.classList.add( 'is-empty' ); }
			return;
		}
		if ( strip ) {
			strip.classList.toggle( 'is-empty', ! any );
			// no records yet
			if ( ! any ) {
				el.innerHTML = '<div class="personal-records-empty">' +
					'<div class="personal-records-empty-icon">🏆</div>' +
					'Your personal bests will appear here as you use Zorderz. ' +
					'Create estimates, win new customers, and build your streak!' +
				'</div>';
			}
		}
	}

	/* ── Orchestration ────────────────────────────────────────── */

	function personalizeGrid( grid ) {
		if ( grid.__zdzPersonalized ) { return; }
		grid.__zdzPersonalized = true;

		var cards = grid.querySelectorAll( '.kpi-card' );
		for ( var i = 0; i < cards.length; i++ ) { augmentCard( cards[ i ] ); }
		applyOrder( grid );
		bindDrag( grid );
		injectRecordsStrip( grid );
	}

	// A fixed number of tries; after the last one, nothing runs.
	var attemptTimes = [ 0, 2000, 5000, 10000 ];

	function tryAugment() {
		try {
			if ( ! state.prefsLoaded ) { return; }
			var grid = findGrid();
			if ( grid ) { personalizeGrid( grid ); }
		} catch ( err ) {
			tripKillSwitch( err );
		}
	}

	function init() {
		try {
			Promise.all( [ loadPrefs(), loadRecords() ] ).then( safe( function () {
				attemptTimes.forEach( function ( ms ) { setTimeout( tryAugment, ms ); } );
			} ) );
		} catch ( err ) { tripKillSwitch( err ); }
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}

	// for the browser's console
	window.zdzDashboardPersonalization = {
		getState: function () { return state; },
		disable:  function () { try { sessionStorage.setItem( 'zdz_disable_personalization', '1' ); } catch ( _ ) {} },
		enable:   function () { try { sessionStorage.removeItem( 'zdz_disable_personalization' ); } catch ( _ ) {} },
		reloadRecords: function () { return loadRecords().then( renderRecords ); }
	};
} )();
