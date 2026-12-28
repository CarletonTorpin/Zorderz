/**
 * Zorderz Surveys — who is in the next batch: customers searched for and added by hand (or left out of surveys, also
 * when they never had a follow-up), how many, whose go first; and the question once
 * the batch has chosen, "Open follow-ups for 8 customers?", with a tick for each.
 *
 * While the question is on the page nothing has been made: no lead in the CRM and no follow-up. The batch waits on the
 * site, so a closed page loses nothing: the next press of Run batch, on any screen, brings the same customers back.
 *
 * The first part makes HTML from what the site answered and touches nothing. attach() is the second part. What a search
 * found is kept on the site; this page sends back only the numbers of the jobs that were ticked.
 */
( function () {
	'use strict';

	var L = window.ZSVLogic;
	if ( ! L ) { return; }
	var esc = L.esc;

	function dots( parts ) { return parts.filter( Boolean ).join( ' \u00B7 ' ); }

	/* ── the question ───────────────────────────────────────────────────────────────── */

	/**
	 * Whose tick is off to begin with: somebody added by hand whom something speaks against. A person decides. Not when it was
	 * said as they were added and the person said yes (sure): the question is asked once.
	 */
	function offAtFirst( list ) {
		var off = {};
		( list || [] ).forEach( function ( c ) { if ( c.picked && c.warn && ! c.sure ) { off[ c.n ] = true; } } );
		return off;
	}

	function ticked( list, off ) { return ( list || [] ).filter( function ( c ) { return ! off[ c.n ]; } ); }

	function lookTitle( n ) {
		return n ? 'Open follow-ups for ' + L.countOf( n, 'customer', 'customers' ) + '?' : 'Nobody is ticked.';
	}

	/** d: the site's answer (candidates, companies); off: numbers whose tick is off; said: what the last press said. */
	function lookHtml( d, off, said ) {
		var list = d.candidates || [], n = ticked( list, off ).length, firms = d.companies || [];
		return '<p class="zsv-ask-q" tabindex="-1">' + esc( lookTitle( n ) ) + '</p>' +
			'<p class="zsv-ask-note">Nothing has been made yet. Each one gets a lead in the CRM and a place on the call list.</p>' +
			'<div class="zsv-ask-all"><button type="button" class="zsv-link-btn" data-all="1">Select all</button> <button type="button" class="zsv-link-btn" data-all="0">Select none</button></div>' +
			'<div class="zsv-ask-list">' + list.map( function ( c ) {
				var marks = dots( [ c.picked ? 'added by hand' : '', c.unscreened ? 'not screened' : '', c.jobs > 1 ? c.jobs + ' jobs' : '' ] );
				return '<label class="zsv-tick"><input type="checkbox" data-n="' + ( parseInt( c.n, 10 ) || 0 ) + '"' + ( off[ c.n ] ? '' : ' checked' ) + '> <span><strong>' + esc( c.name || c.email ) + '</strong>' +
					( marks ? ' <span class="zsv-tick-mark">' + esc( marks ) + '</span>' : '' ) +
					'<span class="zsv-tick-line">' + esc( dots( [ c.city, c.service, c.amount, c.salesperson ] ) ) + '</span>' +
					'<span class="zsv-tick-line">' + esc( dots( [ c.work, c.email, c.phone ] ) ) + '</span>' +
					( c.warn ? '<span class="zsv-tick-warn">' + esc( c.warn ) + '</span>' : '' ) + '</span></label>';
			} ).join( '' ) + '</div>' +
			( firms.length ? '<p class="zsv-ask-note">' + esc( 'Left out as companies: ' + firms.join( ', ' ) + '. Add one by hand if that is wrong.' ) + '</p>' : '' ) +
			'<p class="zsv-form-say" role="status">' + esc( said || '' ) + '</p>' +
			'<div class="zsv-ask-do"><button type="button" class="zsv-btn zsv-btn-primary" data-open="1"' + ( n ? '' : ' disabled' ) + '>' + esc( 'Open ' + n ) + '</button> ' +
			'<button type="button" class="zsv-btn zsv-btn-secondary" data-drop="1">Cancel this batch</button></div>';
	}

	/* ── before the batch ───────────────────────────────────────────────────────────── */

	function jobLine( j ) { return dots( [ j.day, j.number ? 'invoice ' + j.number : '', j.work, j.amount ] ); }

	/** The customers a search found, each with every job of theirs. */
	function people( results ) {
		var by = {}, out = [];
		( results || [] ).forEach( function ( r ) {
			var k = String( r.email || r.name || r.id ).toLowerCase();
			if ( ! by[ k ] ) { by[ k ] = { who: r, jobs: [] }; out.push( by[ k ] ); }
			by[ k ].jobs.push( r );
		} );
		return out;
	}

	/** The customers with a ticked job whom the page asks about first: surveyed within the year, and not on the list yet. */
	function askFirst( results, on, pinned ) {
		return people( results ).filter( function ( p ) {
			return p.who.before && p.who.before.ask && ! p.who.listed && p.jobs.some( function ( j ) { return on[ j.id ]; } ) && ! p.jobs.some( function ( j ) { return pinned[ j.id ]; } );
		} );
	}

	/** The question about them: what is on record, and what adding them does. */
	function askText( list ) {
		var one = list.length === 1, mailed = list.filter( function ( p ) { return p.who.before.emailed; } ).length;
		return list.map( function ( p ) { return ( p.who.name || p.who.firm || p.who.email ) + ': ' + p.who.before.line + '.'; } ).join( '\n' ) +
			'\n\nAdding ' + ( one ? 'them makes a second follow-up, and a second call.' : 'them makes a second follow-up for each, and a second call.' ) +
			( mailed ? ' The site does not email ' + ( mailed === list.length ? 'them' : 'those who were emailed' ) + ' a second time.' : '' ) + '\n\nAdd them anyway?';
	}

	function beforeHtml( line, warn ) { return line ? '<span class="' + ( warn ? 'zsv-tick-warn' : 'zsv-tick-line' ) + '">' + esc( line ) + '</span>' : ''; }

	/** Leaving somebody out who may have no follow-up at all. out: { email, reason, permanent, say } while a person fills it in. */
	function leaveHtml( w, out ) {
		if ( ! w.email || w.left ) { return ''; }
		if ( ! out || out.email !== w.email ) { return '<button type="button" class="zsv-link-btn" data-leave="' + esc( w.email ) + '">Leave out of surveys</button>'; }
		return '<div class="zsv-card-form"><label class="zsv-field"><span>' + esc( 'Why should ' + ( w.name || w.email ) + ' get no survey?' ) + '</span><textarea data-out="reason" rows="2" maxlength="1000">' + esc( out.reason || '' ) + '</textarea></label>' +
			'<label class="zsv-tick"><input type="checkbox" data-out="permanent"' + ( out.permanent ? ' checked' : '' ) + '> <span>Also after later jobs, for good</span></label>' +
			'<p class="zsv-form-say" role="status">' + esc( out.say || '' ) + '</p>' +
			'<div class="zsv-ask-do"><button type="button" class="zsv-btn zsv-btn-primary zsv-btn-sm" data-leave-go="1">Leave out</button><button type="button" class="zsv-btn zsv-btn-secondary zsv-btn-sm" data-leave="">Cancel</button></div></div>';
	}

	/** s: { results, note } or null before a search; on: numbers ticked; pinned: numbers that are on the list already; out: leaveHtml()'s. */
	function foundHtml( s, on, pinned, out ) {
		if ( ! s ) { return ''; }
		if ( s.error ) { return '<p class="zsv-form-note">' + esc( s.error ) + '</p>'; }
		var n = Object.keys( on ).length;
		return ( s.results.length ? people( s.results ).map( function ( p ) {
			var w = p.who;
			return '<div class="zsv-found"><strong>' + esc( w.name || w.firm || w.email ) + '</strong>' +
				( w.sounds ? ' <span class="zsv-tick-mark">sounds like it</span>' : '' ) +
				'<span class="zsv-tick-line">' + esc( dots( [ w.city, w.email, w.phone ] ) ) + '</span>' +
				( w.warn ? '<span class="zsv-tick-warn">' + esc( w.warn ) + '</span>' : '' ) +
				( w.before ? beforeHtml( w.before.line, w.before.ask ) : '' ) +
				p.jobs.map( function ( j ) {
					if ( pinned[ j.id ] ) { return '<span class="zsv-tick-line">' + esc( jobLine( j ) + ' \u00B7 on the list' ) + '</span>'; }
					if ( ! j.usable ) { return '<span class="zsv-tick-line">' + esc( jobLine( j ) + ' \u00B7 no email address, so it cannot be added' ) + '</span>'; }
					return '<label class="zsv-tick"><input type="checkbox" data-job="' + ( parseInt( j.id, 10 ) || 0 ) + '"' + ( on[ j.id ] ? ' checked' : '' ) + '> <span>' + esc( jobLine( j ) ) + '</span></label>';
				} ).join( '' ) + leaveHtml( w, out ) + '</div>';
		} ).join( '' ) + '<div class="zsv-ask-do"><button type="button" class="zsv-btn zsv-btn-secondary zsv-btn-sm" data-add="1"' + ( n ? '' : ' disabled' ) + '>' + esc( n ? 'Add ' + L.countOf( n, 'job', 'jobs' ) : 'Tick a job to add it' ) + '</button></div>'
			: '<p class="zsv-form-note">No paid job found.</p>' ) + ( s.note ? '<p class="zsv-form-note">' + esc( s.note ) + '</p>' : '' );
	}

	function pinnedHtml( picks ) {
		if ( ! ( picks || [] ).length ) { return ''; }
		return '<h4 class="zsv-card-h">' + esc( 'Added by hand (' + picks.length + ')' ) + '</h4>' + picks.map( function ( p ) {
			return '<div class="zsv-found"><strong>' + esc( p.name ) + '</strong><span class="zsv-tick-line">' + esc( dots( [ p.city, p.by ? 'added by ' + p.by : '' ] ) ) + '</span>' + beforeHtml( p.before, p.lately ) +
				p.jobs.map( function ( j ) {
					return '<div class="zsv-pin"><span>' + esc( jobLine( j ) ) + '</span><button type="button" class="zsv-link-btn" data-unpin="' + ( parseInt( j.id, 10 ) || 0 ) + '" aria-label="' + esc( 'Take ' + p.name + ( j.number ? ', invoice ' + j.number : '' ) + ' off the list' ) + '">Remove</button></div>';
				} ).join( '' ) + '</div>';
		} ).join( '' );
	}

	/* ── on the page ────────────────────────────────────────────────────────────────── */

	/**
	 * page: look and prep (elements), request(), busy(), go( data ) (goes on with the batch), size, word.
	 * Answers { ask(), show( d ), said( text ) }.
	 */
	function attach( page ) {
		var d = null, off = {};                                   // the question
		var found = null, on = {}, picks = [], run = 0, out = null; // the search, and somebody who is being left out
		var body = page.prep ? page.prep.querySelector( '.zsv-prep-body' ) : null;
		var part = function ( cls ) { return body ? body.querySelector( cls ) : null; };

		function drawLook( said, focus ) {
			if ( ! page.look ) { return; }
			page.look.hidden = ! d;
			page.look.innerHTML = d ? lookHtml( d, off, said ) : '';
			var q = d && focus ? page.look.querySelector( '.zsv-ask-q' ) : null;
			if ( q ) { q.focus(); }
		}
		function drawFound() { var e = part( '.zsv-prep-found' ); if ( e ) { e.innerHTML = foundHtml( found, on, pinned(), out ); } }
		function drawPicks() {
			var e = part( '.zsv-prep-picks' ), s = page.prep ? page.prep.querySelector( 'summary' ) : null;
			if ( e ) { e.innerHTML = pinnedHtml( picks ); }
			if ( s ) { s.textContent = 'Next batch: add a customer, how many, who first' + ( picks.length ? ' (' + picks.length + ' added)' : '' ); }
		}
		function pinned() {
			var out = {};
			picks.forEach( function ( p ) { p.jobs.forEach( function ( j ) { out[ j.id ] = true; } ); } );
			return out;
		}
		function took( a ) { picks = ( a && a.picks ) || []; drawPicks(); drawFound(); }
		function say( words ) { var e = part( '.zsv-form-say' ); if ( e ) { e.textContent = words || ''; } }
		function why( e ) { return ( e && e.message ) || 'That did not work. Try again.'; }

		if ( page.look ) {
			page.look.addEventListener( 'change', function ( e ) {
				var n = d && e.target ? parseInt( e.target.getAttribute( 'data-n' ), 10 ) || 0 : 0;
				if ( ! n ) { return; }
				if ( e.target.checked ) { delete off[ n ]; } else { off[ n ] = true; }
				var c = ticked( d.candidates, off ).length, q = page.look.querySelector( '.zsv-ask-q' ), go = page.look.querySelector( '[data-open]' );
				q.textContent = lookTitle( c );
				go.textContent = 'Open ' + c;
				go.disabled = c === 0;
			} );
			page.look.addEventListener( 'click', function ( e ) {
				var b = d && e.target && e.target.closest ? e.target.closest( 'button' ) : null;
				if ( ! b || b.disabled ) { return; }
				if ( b.getAttribute( 'data-all' ) ) {
					off = {};
					if ( b.getAttribute( 'data-all' ) === '0' ) { d.candidates.forEach( function ( c ) { off[ c.n ] = true; } ); }
					drawLook( '', true );
				} else if ( b.getAttribute( 'data-open' ) ) {
					page.busy( b, function () { return page.go( { batch: d.batch, keep: ticked( d.candidates, off ).map( function ( c ) { return c.n; } ) } ); } );
				} else if ( b.getAttribute( 'data-drop' ) ) {
					var id = d.batch;
					page.busy( b, function () {
						return page.request( 'zsv_run_batch', { batch: id, cancel: 1 } ).then( function () { return 'The batch was cancelled. Nothing was made.'; }, why ).then( function ( words ) {
							d = null;
							drawLook();
							page.say( words );
						} );
					} );
				}
			} );
		}

		if ( body ) {
			body.innerHTML = '<div class="zsv-prep-two"><label class="zsv-field"><span>Customers in the batch</span><input type="number" inputmode="numeric" min="1" max="50" data-prep="size" value="' + esc( page.size || '' ) + '"></label>' +
				'<label class="zsv-field"><span>Take these first (a town, a kind of work, a name)</span><input type="text" maxlength="100" data-prep="word" value="' + esc( page.word || '' ) + '"></label></div>' +
				'<div class="zsv-prep-search"><label class="zsv-field"><span>Add a customer: invoice number, name, email, or phone</span><input type="search" maxlength="100" data-prep="q" autocomplete="off"></label>' +
				'<button type="button" class="zsv-btn zsv-btn-secondary" data-find="1">Search</button></div>' +
				'<p class="zsv-form-say" role="status"></p><div class="zsv-prep-found"></div><div class="zsv-prep-picks"></div>';

			var find = function () {
				var q = String( part( '[data-prep="q"]' ).value || '' ).trim(), btn = part( '[data-find]' ), mine = ++run;
				if ( q.length < 2 ) { say( 'Type at least two letters or digits.' ); return; }
				say( 'Searching paid jobs\u2026' );
				page.busy( btn, function () {
					return page.request( 'zsv_find_customer', { q: q } ).then( function ( a ) {
						if ( mine !== run ) { return; }
						found = { results: ( a && a.results ) || [], note: ( a && a.note ) || '' };
					}, function ( e ) {
						if ( mine === run ) { found = { error: why( e ) }; }
					} ).then( function () { if ( mine === run ) { on = {}; out = null; say( '' ); drawFound(); } } );
				} );
			};
			body.addEventListener( 'keydown', function ( e ) {
				if ( e.key === 'Enter' && e.target && e.target.getAttribute( 'data-prep' ) === 'q' ) { e.preventDefault(); find(); }
			} );
			var typed = function ( e ) {
				var what = e.target && e.target.getAttribute ? e.target.getAttribute( 'data-out' ) : '';
				if ( what && out ) { out[ what ] = what === 'permanent' ? !! e.target.checked : e.target.value; }
			};
			body.addEventListener( 'input', typed );
			body.addEventListener( 'change', typed );
			body.addEventListener( 'change', function ( e ) {
				var id = e.target ? parseInt( e.target.getAttribute( 'data-job' ), 10 ) || 0 : 0;
				if ( ! id ) { return; }
				if ( e.target.checked ) { on[ id ] = true; } else { delete on[ id ]; }
				var b = part( '[data-add]' ), n = Object.keys( on ).length;
				b.disabled = n === 0;
				b.textContent = n ? 'Add ' + L.countOf( n, 'job', 'jobs' ) : 'Tick a job to add it';
			} );
			body.addEventListener( 'click', function ( e ) {
				var b = e.target && e.target.closest ? e.target.closest( 'button' ) : null;
				if ( ! b || b.disabled ) { return; }
				if ( b.getAttribute( 'data-find' ) ) { find(); }
				if ( b.getAttribute( 'data-add' ) ) {
					var ask = askFirst( found.results, on, pinned() );
					if ( ask.length && ! window.confirm( askText( ask ) ) ) { return; }
					page.busy( b, function () {
						return page.request( 'zsv_pick', { ids: Object.keys( on ), anyway: ask.length ? 1 : '' } ).then( function ( a ) { on = {}; say( 'Added. They are first in the next batch.' ); took( a ); }, function ( x ) { say( why( x ) ); } );
					} );
				}
				if ( b.getAttribute( 'data-leave' ) !== null ) {
					out = b.getAttribute( 'data-leave' ) ? { email: b.getAttribute( 'data-leave' ), reason: '', permanent: false, say: '' } : null;
					drawFound();
					var first = part( '[data-out="reason"]' );
					if ( first ) { first.focus(); }
				}
				if ( b.getAttribute( 'data-leave-go' ) && out ) {
					var who = out;
					var tell = function ( t ) { who.say = t; if ( out === who ) { drawFound(); } };
					if ( ! String( who.reason || '' ).trim() ) { tell( 'Please write a reason.' ); return; }
					var row = found.results.filter( function ( r ) { return r.email === who.email; } );
					page.busy( b, function () {
						return page.request( 'zsv_exclude', { email: who.email, name: row.length ? row[ 0 ].name : '', reason: who.reason, permanent: who.permanent ? 1 : '', job_ref: row.length === 1 ? row[ 0 ].number : '' } ).then( function ( a ) {
							row.forEach( function ( r ) { r.warn = ( a && a.message ) || 'Left out of surveys.'; r.left = true; } );
							if ( out === who ) { out = null; }
							drawFound();
						}, function ( x ) { tell( why( x ) ); } );
					} );
				}
				if ( b.getAttribute( 'data-unpin' ) ) {
					page.busy( b, function () {
						return page.request( 'zsv_unpick', { id: b.getAttribute( 'data-unpin' ) } ).then( function ( a ) { say( '' ); took( a ); }, function ( x ) { say( why( x ) ); } );
					} );
				}
			} );
			page.prep.addEventListener( 'toggle', function () { if ( page.prep.open ) { load(); } } );
		}

		function load() {
			return body ? page.request( 'zsv_picks', {} ).then( took, function () { /* the list stays as it was */ } ) : Promise.resolve();
		}

		return {
			/** What a new batch is asked for. */
			ask: function () {
				var size = part( '[data-prep="size"]' ), word = part( '[data-prep="word"]' ), out = { look: 1 };
				if ( size && parseInt( size.value, 10 ) > 0 ) { out.size = parseInt( size.value, 10 ); }
				if ( word ) { out.word = String( word.value || '' ).trim(); }
				return out;
			},
			/** The batch waits for a person: show its customers. With anything else the question goes. */
			show: function ( answer ) {
				var same = d && answer && answer.waiting && d.batch === answer.batch;
				d = answer && answer.waiting ? answer : null;
				off = same ? off : offAtFirst( d && d.candidates );
				drawLook( '', true );
			},
			/** Is the question on the page? Then what went wrong is said there, and the ticks stay. */
			said: function ( words ) {
				if ( ! d ) { return false; }
				drawLook( words );
				return true;
			},
			load: load
		};
	}

	window.ZSVBatch = {
		offAtFirst: offAtFirst,
		lookHtml: lookHtml,
		foundHtml: foundHtml,
		askFirst: askFirst,
		askText: askText,
		pinnedHtml: pinnedHtml,
		attach: attach
	};
} )();
