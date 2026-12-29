/**
 * Commission settings, "Errors and omissions" (ZCC_Errors): each thing opens underneath the one before it: a kind of problem,
 * the people it touches, their sales, what the app said beside what the invoice says, and the invoice itself.
 *
 * It asks through the theme's kit (ZDZ.ui.request), which turns a lost connection, a timeout, or a page of an error into one
 * plain sentence. Nothing from a record or an invoice is read as HTML. What is being typed is kept in S.draft, so that an
 * answer that comes in meanwhile, and draws the page again, does not lose it.
 *
 * @package Zorderz\Commission
 */
( function () {
	'use strict';

	var cfg = window.zccErrors || {}, W = cfg.words || {}, root = document.getElementById( 'zcc-errors' );
	if ( ! root ) { return; }
	var S = { data: null, open: {}, detail: {}, draft: {}, done: false, look: null, number: '', busy: false, note: '' };

	function ui() { return ( window.ZDZ && window.ZDZ.ui ) || {}; }
	function money( n ) { return ui().money( Number( n || 0 ) ); }
	function say( text ) {
		var given = arguments;
		return String( text || '' ).replace( /%(?:(\d)\$)?s/g, function ( m, at ) { return given[ at ? +at : 1 ]; } );
	}
	function el( tag, cls, kids ) {
		var e = document.createElement( tag );
		if ( cls ) { e.className = cls; }
		[].concat( kids === undefined || kids === null ? [] : kids ).forEach( function ( k ) {
			if ( k !== null && k !== undefined && k !== '' ) { e.appendChild( k.nodeType ? k : document.createTextNode( String( k ) ) ); }
		} );
		return e;
	}
	function button( cls, text, press ) {
		var b = el( 'button', cls, text );
		b.type = 'button';
		b.addEventListener( 'click', press );
		return b;
	}
	function status( text ) {
		var p = el( 'p', 'zcc-err-wait', text );
		p.setAttribute( 'role', 'status' );
		return p;
	}
	function why( e ) { return ( e && e.message ) || W.failed; }

	function ask( params, send ) {
		var o = { headers: { 'X-WP-Nonce': cfg.nonce || '' }, timeout: 120000 }, url = cfg.url;
		if ( send ) {
			o.method = 'POST';
			o.headers[ 'Content-Type' ] = 'application/json';
			o.body = JSON.stringify( send );
		} else {
			var q = Object.keys( params ).map( function ( k ) { return encodeURIComponent( k ) + '=' + encodeURIComponent( params[ k ] ); } ).join( '&' );
			url += q ? ( url.indexOf( '?' ) === -1 ? '?' : '&' ) + q : '';
		}
		return ui().request( url, o );
	}

	/* ── the sums, in words ──────────────────────────────────────────────────────────────────────────────────────── */

	/** Money the other way round (a credit counted twice) is said the other way round. */
	function sum( dir, n ) {
		if ( dir === 'look' || ! ( Math.abs( n ) > 0.004 ) ) { return ''; }
		return say( ( dir === 'over' ) === ( n > 0 ) ? W.over : W.under, money( Math.abs( n ) ) );
	}

	/* ── a row that opens something underneath ───────────────────────────────────────────────────────────────────── */

	function opener( id, cls, cells, make ) {
		var on = !! S.open[ id ], under = 'zcc-err-' + id.replace( /[^a-z0-9]+/gi, '-' );
		var caret = el( 'span', 'zcc-err-caret' );
		caret.setAttribute( 'aria-hidden', 'true' );
		var b = button( 'zcc-err-row ' + cls, null, function () {
			if ( S.open[ id ] ) { delete S.open[ id ]; } else { S.open[ id ] = true; }
			draw( id );
		} );
		[ caret ].concat( cells ).forEach( function ( c ) { if ( c ) { b.appendChild( c ); } } );
		b.setAttribute( 'aria-expanded', on ? 'true' : 'false' );
		b.setAttribute( 'data-id', id );
		var box = el( 'div', 'zcc-err-item ' + cls + '-item', b );
		if ( on ) {
			var u = el( 'div', 'zcc-err-under', make() );
			u.id = under;
			b.setAttribute( 'aria-controls', under );
			box.appendChild( u );
		}
		return box;
	}

	function counts( open, done ) {
		return [ open ? say( W.open, open ) : '', done ? say( W.done, done ) : '' ].filter( Boolean ).join( ', ' );
	}

	/** What stands where the number of problems would: "Nothing found." only where everything was looked at. */
	function nothing( k ) {
		return ! k.said ? W.unsaid : k.note ? W.notall : W.none;
	}

	function kindRow( k ) {
		var list = S.data.items.filter( function ( i ) { return i.k === k.k && ( i.open || S.done ); } );
		return opener( 'k/' + k.k, 'is-kind' + ( k.open ? '' : ' is-empty' ), [
			el( 'span', 'zcc-err-title', k.title ),
			el( 'span', 'zcc-err-n', counts( k.open, k.done ) ? [ counts( k.open, k.done ), k.note ? W.notall : '' ].filter( Boolean ).join( '. ' ) : nothing( k ) ),
			el( 'span', 'zcc-err-sum', k.open ? sum( k.dir, k.sum ) || ( k.dir === 'look' ? W.tolook : '' ) : '' )
		], function () {
			var out = [ el( 'p', 'zcc-err-what', k.what ), k.note ? el( 'p', 'zcc-err-msg', k.note ) : null ].filter( Boolean ), by = {}, order = [];
			if ( ! list.length ) { return out.concat( el( 'p', '', k.done ? W.alldone : nothing( k ) ) ); }
			list.forEach( function ( i ) {
				if ( ! by[ i.uid ] ) { by[ i.uid ] = []; order.push( i.uid ); }
				by[ i.uid ].push( i );
			} );
			function total( u ) { return by[ u ].reduce( function ( t, i ) { return t + ( i.open ? i.diff : 0 ); }, 0 ); }
			order.sort( function ( a, b ) { return Math.abs( total( b ) ) - Math.abs( total( a ) ) || by[ b ].length - by[ a ].length; } );
			return out.concat( order.map( function ( u ) { return personRow( k, u, by[ u ], total( u ) ); } ) );
		} );
	}

	function personRow( k, uid, list, total ) {
		var open = list.filter( function ( i ) { return i.open; } ).length;
		return opener( 'p/' + k.k + '/' + uid, 'is-person', [
			el( 'span', 'zcc-err-title', list[ 0 ].name ), el( 'span', 'zcc-err-n', counts( open, list.length - open ) ), el( 'span', 'zcc-err-sum', sum( k.dir, total ) )
		], function () {
			var out = list.map( function ( i ) { return saleRow( k, i ); } );
			if ( open > 1 ) {
				out.push( el( 'div', 'zcc-err-all', form( 'all/' + k.k + '/' + uid, say( W.all, open, list[ 0 ].name ), { kind: k.k, uid: String( uid ) } ) ) );
			}
			return out;
		} );
	}

	function saleRow( k, i ) {
		var said = i.said === null || k.dir === 'under' ? '' : i.right !== null ? say( W.said, money( i.said ), money( i.right ) ) : i.said ? money( i.said ) : '';
		return opener( 'i/' + i.key, 'is-sale' + ( i.open ? '' : ' is-done' ), [
			el( 'span', 'zcc-err-title', [ el( 'strong', '', i.num ? '#' + i.num : W.nonumber ), ' ', i.cust ? el( 'span', 'zcc-err-soft', i.cust ) : null ] ),
			el( 'span', 'zcc-err-n', i.when ),
			el( 'span', 'zcc-err-sum', [ said ? el( 'span', 'zcc-err-soft', said ) : null, el( 'span', '', sum( k.dir, i.diff ) ) ] ),
			i.mark && ! i.open ? el( 'span', 'zcc-err-tag', i.mark.label ) : null
		], function () {
			var d = S.detail[ i.key ], out = [ el( 'p', 'zcc-err-why', i.why ) ];
			if ( ! d ) {
				d = S.detail[ i.key ] = { wait: true };
				ask( { key: i.key } ).then( function ( r ) { S.detail[ i.key ] = r; draw(); }, function ( e ) { S.detail[ i.key ] = { fail: why( e ) }; draw(); } );
			}
			if ( d.wait ) {
				out.push( status( W.reading ) );
			} else if ( d.fail ) {
				out.push( failed( d.fail, function () { delete S.detail[ i.key ]; draw(); } ) );
			} else {
				out = out.concat( beside( d, 'x/' + i.key ) );
			}
			return out.concat( marking( i ) );
		} );
	}

	/* ── the app beside the invoice ──────────────────────────────────────────────────────────────────────────────── */

	function beside( d, id ) {
		var out = [];
		if ( d.message ) { out.push( el( 'p', 'zcc-err-msg', d.message ) ); }
		if ( ( d.compare || [] ).length ) {
			out.push( table( W.beside, [ '', d.page ? W.app + ' (' + d.page + ')' : W.app, d.live ? W.now : W.then ], d.compare.map( function ( r ) {
				return { differs: r.differs, cells: [ r.what, r.app, el( 'span', '', [ r.inv, r.differs ? ' ' : '', r.differs ? el( 'span', 'zcc-err-differs', W.differs ) : null ] ) ] };
			} ), true ) );
		}
		if ( ( d.timeline || [] ).length ) {
			out.push( table( W.history, [ W.when, W.page, W.it, W.state ], d.timeline.map( function ( t ) {
				return { cells: [ t.when + ( t.by ? ', ' + t.by : '' ), t.page + ( t.who ? ', ' + t.who : '' ), money( t.said ), t.state ] };
			} ) ) );
		} else {
			out.push( el( 'p', '', W.nopage ) );
		}
		if ( ( d.lines || [] ).length ) {
			out.push( table( W.lines, [ W.line, W.qty, W.price, W.did, W.cost ], d.lines.map( function ( l ) {
				return { differs: l.left || l.gone, cells: [ el( 'span', 'zcc-err-line', ( l.gone ? W.gone + ' ' : '' ) + l.text ), l.qty, l.amount === null ? '' : money( l.amount ), l.did, l.cost === null ? '' : money( l.cost ) ] };
			} ) ) );
		}
		if ( d.doc && ui().paper ) {
			out.push( opener( id, 'is-paper', [ el( 'span', 'zcc-err-title', W.paper ), el( 'span', 'zcc-err-n', '#' + d.num ) ], function () {
				d.doc.kind = 'invoice';
				return ui().paper( d.doc, { label: '#' + d.num } );
			} ) );
		}
		return out;
	}

	/** heads: the columns; `beside`: the first cell of a row is its name. On a phone a cell has its column's name before it. */
	function table( caption, heads, rows, named ) {
		var t = el( 'table', 'zcc-err-table', el( 'caption', '', caption ) );
		t.appendChild( el( 'thead', '', el( 'tr', '', heads.map( function ( h ) {
			var th = el( 'th', '', h );
			th.setAttribute( 'scope', 'col' );
			return th;
		} ) ) ) );
		t.appendChild( el( 'tbody', '', rows.map( function ( r ) {
			return el( 'tr', r.differs ? 'is-differs' : '', r.cells.map( function ( c, n ) {
				var head = named && n === 0, cell = el( head ? 'th' : 'td', '', c );
				if ( head ) { cell.setAttribute( 'scope', 'row' ); } else { cell.setAttribute( 'data-label', heads[ n ].replace( / \(.*$/, '' ) ); }
				return cell;
			} ) );
		} ) ) );
		return el( 'div', 'zcc-err-scroll', t );
	}

	/* ── marking ─────────────────────────────────────────────────────────────────────────────────────────────────── */

	function form( id, words, what ) {
		var kept = S.draft[ id ] = S.draft[ id ] || {}, name = 'zcc-err-f-' + id.replace( /[^a-z0-9]+/gi, '-' );
		var f = el( 'form', 'zcc-err-form', el( 'span', 'zcc-err-formtitle', words ) ), pick = el( 'select' ), note = el( 'input' ), save = el( 'button', 'button button-primary', W.save ), said = el( 'span', 'zcc-err-soft' );
		Object.keys( cfg.states || {} ).forEach( function ( s ) {
			var o = el( 'option', '', cfg.states[ s ] );
			o.setAttribute( 'value', s );
			pick.appendChild( o );
		} );
		pick.id = name;
		if ( kept.state ) { pick.value = kept.state; }
		pick.addEventListener( 'change', function () { kept.state = pick.value; } );
		note.type = 'text';
		note.id = name + '-note';
		note.setAttribute( 'maxlength', '300' );
		note.value = kept.note || '';
		note.addEventListener( 'input', function () { kept.note = note.value; } );
		save.type = 'submit';
		said.setAttribute( 'role', 'status' );
		[ [ W.markas, pick ], [ W.note, note ] ].forEach( function ( l ) {
			var label = el( 'label', '', l[ 0 ] );
			label.setAttribute( 'for', l[ 1 ].id );
			f.appendChild( label );
			f.appendChild( l[ 1 ] );
		} );
		f.appendChild( save );
		f.appendChild( said );
		f.addEventListener( 'submit', function ( ev ) {
			ev.preventDefault();
			if ( save.disabled ) { return; }
			save.disabled = true;
			said.textContent = W.saving;
			ask( null, Object.assign( { state: pick.value, note: note.value }, what ) ).then( function ( r ) {
				delete S.draft[ id ];
				S.data = r;
				draw();
			}, function ( e ) {
				save.disabled = false;
				said.textContent = why( e );
			} );
		} );
		return f;
	}

	function marking( i ) {
		var m = i.mark;
		if ( ! m || i.open ) {
			var f = form( i.key, W.dealt, { key: i.key } );
			return m && m.moved ? [ el( 'p', 'zcc-err-msg', say( W.moved, m.label, m.at ) ), f ] : f;
		}
		var said = el( 'span', 'zcc-err-soft' );
		said.setAttribute( 'role', 'status' );
		return el( 'div', 'zcc-err-mark', [ el( 'p', '', say( W.marked, m.label, m.who, m.at ) + ( m.note ? ' “' + m.note + '”' : '' ) ), button( 'button', W.reopen, function ( ev ) {
			var b = ev.currentTarget;
			b.disabled = true;
			ask( null, { key: i.key, state: '' } ).then( function ( r ) { S.data = r; draw(); }, function ( e ) { b.disabled = false; said.textContent = why( e ); } );
		} ), said ] );
	}

	/* ── the page ────────────────────────────────────────────────────────────────────────────────────────────────── */

	function failed( words, again ) {
		var box = el( 'div', 'zcc-err-fail', [ el( 'p', '', words ), button( 'button', W.again, again ) ] );
		box.setAttribute( 'role', 'alert' );
		return box;
	}

	function lookUp() {
		var f = el( 'form', 'zcc-err-look' ), label = el( 'label', '', W.number ), inp = el( 'input' ), go = el( 'button', 'button', W.look );
		inp.type = 'text';
		inp.id = 'zcc-err-number';
		inp.setAttribute( 'autocomplete', 'off' );
		inp.value = S.number;
		inp.addEventListener( 'input', function () { S.number = inp.value; } );
		label.setAttribute( 'for', inp.id );
		go.type = 'submit';
		[ label, inp, go ].forEach( function ( n ) { f.appendChild( n ); } );
		f.addEventListener( 'submit', function ( ev ) {
			ev.preventDefault();
			var number = inp.value.trim();
			if ( ! number ) { inp.focus(); return; }
			var mine = S.look = { wait: true };
			delete S.open[ 'x/look' ];
			draw( inp.id );
			ask( { number: number } ).then( function ( r ) { if ( S.look === mine ) { S.look = r; draw(); } }, function ( e ) { if ( S.look === mine ) { S.look = { fail: why( e ) }; draw(); } } );
		} );
		var out = [ f ], L = S.look;
		if ( L ) {
			var kids = L.wait ? [ status( W.searching ) ] : L.fail ? [ el( 'p', 'zcc-err-msg', L.fail ) ]
				: [ el( 'p', 'zcc-err-why', ( L.found || [] ).length ? say( W.listed, L.num, L.found.join( '; ' ) ) : say( W.unlisted, L.num ) ) ].concat( beside( L, 'x/look' ) );
			if ( L.fail ) { kids[ 0 ].setAttribute( 'role', 'alert' ); }
			kids.push( button( 'button', W.close, function () { S.look = null; S.number = ''; draw( inp.id ); } ) );
			out.push( el( 'div', 'zcc-err-under is-look', kids ) );
		}
		return el( 'div', '', out );
	}

	/** The page again, whole; the focus stays where it was, or goes to `focus`: a row's data-id, or an id. */
	function draw( focus ) {
		var had = document.activeElement, D = S.data;
		had = had && root.contains( had ) ? had.getAttribute( 'data-id' ) || had.id : '';
		root.textContent = '';
		if ( ! D ) { root.appendChild( status( W.wait ) ); return; }
		var check = button( 'button', S.busy ? W.checking : W.check, function () { load( true ); } );
		check.disabled = S.busy;
		check.id = 'zcc-err-check';
		root.appendChild( el( 'div', 'zcc-err-bar', [ el( 'p', 'zcc-err-soft', ( D.pages ? say( W.checked, D.at, D.pages, D.since ) : say( W.nopages, D.at ) ) + ( D.copy.ok ? ' ' + say( W.asof, D.copy.at ) : '' ) ), check ] ) );
		if ( S.note ) {
			root.appendChild( el( 'p', 'zcc-err-msg', S.note ) ).setAttribute( 'role', 'alert' );
		}
		if ( ! D.copy.ok ) {
			var tab = el( 'a', '', W.copytab );
			tab.setAttribute( 'href', cfg.copy );
			root.appendChild( el( 'p', 'zcc-err-msg', [ ( D.copy.read ? W.cannot : W.cannotoff ) + ' ' + D.copy.why + ' ', tab ] ) );
		}
		root.appendChild( lookUp() );
		root.appendChild( el( 'div', 'zcc-err-list', D.kinds.map( kindRow ) ) );
		var done = D.items.filter( function ( i ) { return ! i.open; } ).length;
		if ( done ) {
			var tick = el( 'input' ), label = el( 'label', '', say( W.showdone, done ) );
			tick.type = 'checkbox';
			tick.id = 'zcc-err-done';
			tick.checked = S.done;
			tick.addEventListener( 'change', function () { S.done = tick.checked; draw( tick.id ); } );
			label.setAttribute( 'for', tick.id );
			root.appendChild( el( 'p', '', [ tick, ' ', label ] ) );
		}
		var want = focus || had;
		if ( ! want ) { return; }
		var to = document.getElementById( want ) || Array.prototype.filter.call( root.querySelectorAll( '[data-id]' ), function ( n ) { return n.getAttribute( 'data-id' ) === want; } )[ 0 ];
		if ( to && to.focus ) { to.focus( { preventScroll: true } ); }
	}

	function load( fresh ) {
		if ( S.busy ) { return; }
		S.busy = true;
		S.note = '';
		draw();
		ask( fresh ? { fresh: 1 } : {} ).then( function ( r ) {
			S.busy = false;
			S.data = r;
			if ( fresh ) { S.detail = {}; }
			draw();
		}, function ( e ) {
			S.busy = false;
			if ( S.data ) {
				S.note = why( e );
				draw();
				return;
			}
			root.textContent = '';
			root.appendChild( failed( why( e ), function () { load( fresh ); } ) );
		} );
	}
	load( false );
}() );
