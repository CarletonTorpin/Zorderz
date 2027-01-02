/*
 * Zorderz Estimates - around the lines of an opened estimate: the paper it is drawn on, where it stands and what comes next,
 * its customer, what it was made from, and "Signed on paper". dashboard.js opens the sheet and calls these:
 *
 *   ZESTSheet.head( body, paper, kit )          who it is for, its number, day and reference, as the customer reads them
 *   ZESTSheet.foot( body, paper, kit )          how the total is made up, the notes and the terms
 *   ZESTSheet.stand( body, est, kit )           where it stands: approved by whom and when, changed since, sent when, accepted;
 *                                               the tick, Approve, Send, Mark accepted, and a box for a missing email address
 *   ZESTSheet.more( body, est, kit )            correct the customer, ask the billing system, what it was made from, and for
 *                                               an administrator: off the lists and back
 *   ZESTSheet.paperSigning( out, id, kit )      "Signed on paper": the day, the questions, the photos (taken here, with the
 *                                               camera app, or chosen)
 *   est: { id, number, d: what the server sent, busy(): unsaved changes, reopen( said ), saved() }
 *
 * "Sync and totals" at the foot of History (the admin tier) is drawn here too.
 *
 * The home bar opens the app with something to do ("Record that the customer accepted"): the estimate is looked up among the
 * person's own and opened at that question. Nothing is recorded before they answer it.
 *
 * Every decision is the server's. A press that writes asks first or can be taken back, and is not taken twice while it is
 * under way; an answer that arrives after the sheet was closed changes nothing on another one. Text from the server is
 * written as text, never as markup.
 */
( function () {
	'use strict';

	function lines( parent, kit, words ) {
		words.filter( Boolean ).forEach( function ( w ) { parent.appendChild( kit.h( 'div', 'zest-line-meta', w ) ); } );
	}

	/** One press at a time: the button sleeps until the answer is there. */
	function once( button, ask, then ) {
		if ( button.disabled ) { return; }
		button.disabled = true;
		ask().then( function ( res ) { button.disabled = false; then( res ); } );
	}

	function good( res ) { return !! ( res && res.success ); }

	/* ------------------------------------------------------------ the paper */

	/** paper: { number, to: [], date, due, word, reference } */
	function head( body, p, kit ) {
		var top = kit.h( 'div', 'zest-paper-head' ), to = kit.h( 'div', 'zest-paper-to' ), facts = kit.h( 'dl', 'zest-paper-facts' );
		if ( ( p.to || [] ).length ) {
			to.appendChild( kit.h( 'div', 'zest-label', 'Billed to' ) );
			p.to.forEach( function ( w, i ) { to.appendChild( kit.h( 'div', i ? '' : 'zest-row-name', w ) ); } );
		}
		[ [ 'Number', p.number ? '#' + p.number : '' ], [ 'Date of issue', p.date ], [ 'Due date', p.due ], [ 'Reference', p.reference ], [ 'Status', p.word ] ].forEach( function ( f ) {
			if ( ! f[ 1 ] ) { return; }
			facts.appendChild( kit.h( 'dt', '', f[ 0 ] ) );
			facts.appendChild( kit.h( 'dd', '', f[ 1 ] ) );
		} );
		top.appendChild( to );
		top.appendChild( facts );
		body.appendChild( top );
	}

	/**
	 * paper: { totals: { subtotal, tax, gap, total, paid, outstanding } | null, invoice, notes, terms }
	 * Gives now( lines, more ): what the lines come to with changes that are not saved yet, beside what they came to; null: as
	 * they stand. more: the server works out another price with the save.
	 */
	function foot( body, p, kit ) {
		var t = p.totals, sum = kit.h( 'dl', 'zest-totals zest-paper-sum' ), moves = null, hint = kit.h( 'div', 'zest-hint' );
		if ( t ) {
			var rows = [ [ 'Subtotal', t.subtotal, t.subtotal !== t.total ], [ 'Tax', t.tax, !! t.tax ], [ 'Not in the lines above', t.gap, !! t.gap ], [ 'Total', t.total, true ],
				[ 'Paid', t.paid, !! p.invoice && !! t.paid ], [ 'Amount due', t.outstanding, !! p.invoice ] ];
			rows.forEach( function ( r ) {
				if ( ! r[ 2 ] || r[ 1 ] === null || r[ 1 ] === undefined ) { return; }
				var cls = r[ 0 ] === 'Total' || r[ 0 ] === 'Amount due' ? 'zest-row-name' : '';
				sum.appendChild( kit.h( 'dt', cls, r[ 0 ] ) );
				var dd = sum.appendChild( kit.h( 'dd', cls, kit.money( r[ 1 ] ) ) );
				if ( ! moves && ( r[ 0 ] === 'Subtotal' || r[ 0 ] === 'Total' ) ) { moves = { dd: dd, was: r[ 1 ] }; }   // the lines' own sum: the total, or what stands above a tax
			} );
			body.appendChild( sum );
			hint.hidden = true;
			hint.setAttribute( 'role', 'status' );
			body.appendChild( hint );
		}
		[ [ 'Notes', p.notes ], [ 'Terms', p.terms ] ].forEach( function ( w ) {
			if ( ! w[ 1 ] ) { return; }
			body.appendChild( kit.h( 'div', 'zest-label', w[ 0 ] ) );
			body.appendChild( kit.h( 'div', 'zest-pre', w[ 1 ] ) );
		} );
		return function ( lines, more ) {
			if ( ! moves ) { return; }
			var other = lines !== null && Math.abs( lines - moves.was ) >= 0.005;
			moves.dd.textContent = '';
			if ( other ) { moves.dd.appendChild( kit.h( 's', 'zest-was', kit.money( moves.was ) ) ); moves.dd.appendChild( document.createTextNode( ' ' ) ); }
			moves.dd.appendChild( document.createTextNode( kit.money( other ? lines : moves.was ) ) );
			var rest = lines !== null && ( more || ( other && ( t.subtotal !== t.total || p.invoice ) ) );
			hint.hidden = ! rest;
			hint.textContent = rest ? 'The other amounts are worked out when you save.' : '';
		};
	}

	/* ------------------------------------------------------------ where it stands */

	/** What the state says, one short sentence each. */
	function standing( s ) {
		var by = ( s.approved_by ? ' by ' + s.approved_by : '' ) + ( s.approved_on ? ', ' + s.approved_on : '' ), out = [];
		if ( s.alone && s.approved !== 'unread' ) { if ( s.approved === 'changed' && s.sent_on ) { out.push( 'It changed after you sent it.' ); } }   // nobody approves for somebody else
		else if ( s.approved === 'yes' ) { out.push( 'Approved' + by + '.' ); }
		else if ( s.approved === 'changed' ) { out.push( 'It changed after it was approved' + ( by ? ' (' + by.replace( /^ |^, /, '' ) + ')' : '' ) + '. Check it and approve it again.' ); }
		else if ( s.approved === 'unread' ) { out.push( 'Approved' + by + '. The billing system could not be read just now, so nobody can say whether it changed since.' ); }
		else if ( ! s.accepted ) { out.push( 'Not approved yet.' ); }
		if ( s.sent_on ) { out.push( ( s.sent_desk ? 'Sent again from the Document desk ' : ( s.alone && s.invoice && s.invoice.id ? 'Estimate sent ' : 'Sent ' ) ) + s.sent_on + '.' ); }   // under "Invoice #1001" a bare "Sent" would be read as the invoice
		if ( s.accepted ) { out.push( s.accepted + '.' ); }
		if ( s.visit ) { out.push( s.visit.done ? 'The work is done.' : ( s.visit.started ? 'The work has begun.' : ( s.visit.when ? 'Booked for ' + s.visit.when + '.' : 'It has no day yet.' ) ) ); }
		if ( s.said_no ) { out.push( 'They said no.' ); }
		if ( s.needs_price ) { out.push( 'It has no price yet.' ); }
		return out;
	}

	function stand( body, est, kit ) {
		var box = kit.h( 'section', 'zest-stand' );
		box.setAttribute( 'aria-label', 'Where it stands' );
		body.appendChild( box );
		var last = null;
		/** What was pressed here stays here: its answer, and the next thing to press. */
		function again( words, bad, press ) { est.reopen( words, bad, press, true ); }
		draw( est.d.state );

		function alone() { return !! ( last && last.alone ); }
		function draw( s ) {
			if ( ! s ) { return; }
			last = s;
			box.innerHTML = '';
			var top = kit.h( 'div', 'zest-stand-top' );
			top.appendChild( kit.h( 'div', 'zest-row-name', 'Where it stands' ) );
			var got = s.alone && s.invoice ? s.invoice.facts : null;
			top.appendChild( kit.h( 'span', 'zest-badge', got && got.paid > 0 && ! ( got.owed > 0 ) ? 'Paid' : s.word ) );
			box.appendChild( top );
			var says = kit.h( 'div', 'zest-stand-says' ), acts = kit.h( 'div', 'zest-action-row zest-est-actions' ), out = kit.h( 'div', 'zest-est-out' );
			lines( says, kit, standing( s ) );
			box.appendChild( says );
			var texts = s.by_text && s.may.send;   // whoever works alone can send it from their own phone
			if ( s.needs_email && s.may.person && ! s.said_no && ! ( texts && s.tel ) ) { emailBox( box, est, kit, s ); }
			out.setAttribute( 'aria-live', 'polite' );
			if ( s.may.approve && s.approved !== 'yes' && s.approved !== 'unread' && ! ( s.invoice && s.invoice.id ) && ( ! s.alone || ( s.may.send && ! s.needs_email && ! s.needs_price ) ) ) { approving( box, acts, out, s ); }
			if ( s.may.send && s.approved === 'yes' && ! ( texts && s.tel && s.needs_email ) && ! ( s.alone && s.invoice && s.invoice.id ) ) {   // once one person made the invoice, that is what goes
				var send = kit.btn( s.own_mail ? ( s.sent_on ? 'Email it again' : 'Email it' ) : ( s.sent_on ? 'Send again' : 'Send' ), ( s.accepted || ( s.alone && s.sent_on ) ? 'zest-btn-secondary' : 'zest-btn-primary' ) + ' zest-send-go', function () { ( s.own_mail ? letter : sending )( send, out, s ); } );
				if ( s.needs_email ) { send.disabled = true; }
				acts.appendChild( send );
			}
			var byMail = function () { if ( s.needs_email && s.may.person ) { acts.appendChild( kit.btn( 'Email it instead', 'zest-btn-secondary', function () { out.innerHTML = ''; emailBox( out, est, kit, s ); } ) ); } };
			if ( texts && s.tel && ! s.needs_price && s.approved !== 'unread' && ! ( s.invoice && s.invoice.id ) ) {   // once there is an invoice, that is what goes
				var text = kit.btn( s.sent_on ? 'Text it again' : 'Text it', ( s.needs_email && ! s.sent_on && ! s.accepted ? 'zest-btn-primary' : 'zest-btn-secondary' ) + ' zest-text-go', function () {
					if ( unsaved( out, 'send it' ) ) { return; }
					out.innerHTML = '';
					named( function () {
						if ( s.approved === 'yes' ) { texting( text, out, s.tel ); return; }
						approve( text, out, s, {}, function ( res ) { goOn( res, s, '.zest-text-go' ); } );
					} );
				} );
				acts.appendChild( text );
				byMail();
			}
			if ( s.may.accept ) {
				// Whoever works alone presses what happened: the day is next (Jobs asks for it), and the yes is recorded with it.
				var yes = s.alone ? kit.btn( 'They said yes', ( s.sent_on && ! s.said_no ? 'zest-btn-primary' : 'zest-btn-secondary' ) + ' zest-mark-accepted zest-said-yes', function () { saidYes( yes, out ); } )
					: kit.btn( 'Mark accepted', 'zest-btn-secondary zest-mark-accepted', function () { accepting( yes, out ); } );
				if ( s.alone && s.sent_on ) { acts.insertBefore( yes, acts.firstChild ); } else { acts.appendChild( yes ); }
				if ( s.may.no && ( s.sent_on || s.said_no ) ) {   // else home would name them for ever
					var no = kit.btn( s.said_no ? 'Open it again' : 'They said no', 'zest-btn-secondary zest-said-no', function () { saidNo( no, out, s.said_no ); } );
					acts.insertBefore( no, yes.nextSibling );
				}
			}
			var bill = s.may.invoice && s.invoice && s.invoice.id ? s.invoice.facts : null;   // the invoice this site keeps, sends and tracks itself
			if ( bill ) { lines( says, kit, billed( s.invoice, bill ) ); }
			var early = s.alone && !! s.visit && ! s.visit.done;   // the work comes first, where it has its day: nothing about money stands out before
			var receipt = !! bill && s.alone && bill.paid > 0 && ! ( bill.owed > 0 );   // paid: the same paper says so, and that is what a customer asks for then
			if ( bill && bill.email ) {
				var mail = kit.btn( receipt ? 'Email a receipt' : ( bill.sent_on ? 'Email the invoice again' : 'Email the invoice' ), ( bill.owed > 0 && ! bill.sent_on && ! early ? 'zest-btn-primary' : 'zest-btn-secondary' ) + ' zest-invoice-go', function () { invoiceLetter( mail, out, s.invoice ); } );
				acts.appendChild( mail );
			}
			if ( bill && bill.tel ) {
				var words = kit.btn( receipt ? 'Text a receipt' : ( bill.sent_on ? 'Text the invoice again' : 'Text the invoice' ), ( bill.owed > 0 && ! bill.sent_on && ! bill.email && ! early ? 'zest-btn-primary' : 'zest-btn-secondary' ) + ( bill.email ? '' : ' zest-invoice-go' ), function () {
					if ( unsaved( out, 'send the invoice' ) ) { return; }
					out.innerHTML = '';
					named( function () { first( 'pay', function () { texting( words, out, bill.tel, s.invoice ); } ); } );
				} );
				acts.appendChild( words );
				if ( bill.owed > 0 && ! bill.sent_on ) { byMail(); }
			}
			if ( bill && bill.owed > 0 ) {
				var money = kit.btn( 'Record a payment', ( ( bill.sent_on || ! ( bill.email || bill.tel ) ) && ! early ? 'zest-btn-primary' : 'zest-btn-secondary' ) + ' zest-pay-go', function () { paying( out, bill ); } );
				acts.appendChild( money );
			}
			if ( s.deposit > 0 && s.accepted && ! s.said_no && s.may.invoice && s.invoice && ! ( bill && ( bill.paid > 0 || ! ( bill.owed > 0 ) ) ) ) {   // asked for before the work: it is noted on the invoice, which is made for it
				var down = kit.btn( 'Record the deposit', 'zest-btn-secondary zest-deposit-go', function () { if ( bill ) { paying( out, bill, Math.min( s.deposit, bill.owed ) ); } else { invoicing( down, out, s, '.zest-deposit-go' ); } } );
				acts.insertBefore( down, acts.firstChild );
			}
			if ( s.may.invoice && s.invoice ) {
				var inv = s.invoice.id
					? kit.btn( 'Open invoice #' + s.invoice.number, 'zest-btn-secondary', function () { window.open( s.invoice.url, '_blank', 'noopener' ); } )
					: kit.btn( 'Make the invoice', ( s.accepted && ! early ? 'zest-btn-primary' : 'zest-btn-secondary' ) + ' zest-make-invoice', function () { invoicing( inv, out, s ); } );
				acts.appendChild( inv );
			}
			box.appendChild( acts );
			box.appendChild( out );
			if ( worked && worked.id === est.id && window.ZDZSetup && window.ZDZSetup.after ) { window.ZDZSetup.after( box, worked.way ); }   // it went well: one small question, for next time
			worked = null;
			var left = waiting( est.id );   // a phone that read the page anew on the way back from Messages still asks
			if ( left && ( left.invoice ? bill && bill.tel : texts && s.tel ) ) { wentAsk( out, left.to, left.invoice ? s.invoice : null ); }
		}

		/** The first time something goes to a customer, whoever runs the business is asked what it is called, and before an invoice how it is paid. Once, and nothing waits for the answer. */
		function first( what, go ) {
			var S = window.ZDZSetup;
			if ( ! S || ! S.need ) { go(); return; }
			var who = alone() ? String( ( ( est.d.customer || {} ).boxes || {} ).name || '' ).trim() : '';   // the reason of this moment, by name
			S.need( what, box.closest ? box.closest( '.zest-sheet-wrap' ) : null, who ? ( what === 'pay' ? 'So the invoice tells ' + who + ' how to pay you.' : 'So ' + who + ' sees who it is from.' ) : undefined ).then( function () { go(); }, function () { go(); } );
		}
		function named( go ) { first( 'name', go ); }

		/** Words typed or changed and not saved would be lost, and what is approved or sent is what is saved. */
		function unsaved( out, what ) {
			if ( ! est.busy() ) { return false; }
			out.innerHTML = '';
			kit.note( out, 'You have changes that are not saved. Save them, or stop editing, then ' + what + '.', 'is-error' );
			return true;
		}

		function approving( host, acts, out, s ) {
			// Whoever works alone presses once: it is approved, and the email comes up to be read before it goes.
			var go = kit.btn( s.alone ? ( s.sent_on ? 'Email it again' : 'Email it' ) : ( s.approved === 'changed' ? 'Approve again' : 'Approve' ), s.accepted && s.alone ? 'zest-btn-secondary zest-approve-go' : 'zest-btn-primary zest-approve-go', function () {
				if ( unsaved( out, s.alone ? 'send it' : 'approve it' ) ) { return; }
				out.innerHTML = '';
				var then = function ( res ) { if ( s.alone ) { goOn( res, s, '.zest-send-go' ); } else { again( res.data.message ); } };
				if ( s.alone ) { named( function () { approve( go, out, s, {}, then ); } ); } else { approve( go, out, s, {}, then ); }
			} );
			if ( ! s.alone ) {
				var tick = kit.h( 'input', '' ), wrap = kit.h( 'label', 'zest-tick' );
				tick.type = 'checkbox';
				wrap.appendChild( tick );
				wrap.appendChild( kit.h( 'span', '', 'I have checked it, it is ready for the customer' ) );
				host.appendChild( wrap );
				go.disabled = true;
				tick.addEventListener( 'change', function () { go.disabled = ! tick.checked; } );
			}
			acts.appendChild( go );
		}

		/** One person's press goes on by itself. Where the copy on the screen is the one that was approved, nothing has to be read again for it. */
		function goOn( res, s, cls ) {
			if ( ! res.data.same ) { again( '', false, cls ); return; }
			s.approved = 'yes';
			draw( s );
			press( cls );
		}

		/** The copy on the screen is approved, whatever it still asks is asked, and then it goes on. */
		function approve( go, out, s, answers, then ) {
			var send = { id: est.id, fp: s.fp, answers: answers.more || {} };
			if ( answers.language_ok ) { send.language_ok = answers.language_ok; }
			once( go, function () { return kit.post( 'zest_approve', send ); }, function ( res ) {
				if ( good( res ) ) { est.saved(); then( res ); return; }
				var d = res && res.data;
				if ( d && d.code === 'ask' && d.ask ) {
					kit.yesNo( out, d.message, function ( a ) {
						var next = { language_ok: answers.language_ok, more: Object.assign( {}, answers.more || {} ) };
						if ( d.ask === 'language' ) { next.language_ok = a; } else { next.more[ d.ask ] = a; }
						approve( go, out, s, next, then );
					} );
					return;
				}
				if ( d && d.code === 'moved' ) { again( d.message, true ); return; }
				kit.note( out, kit.errText( res, 'Not approved.' ), 'is-error' );
			} );
		}

		/**
		 * By text, from the phone in their hand: the words stand here to be read and changed, Messages opens with them, and whoever
		 * pressed send there says so when they come back. This site sends nothing and notes nothing before that. inv: its invoice.
		 */
		function texting( button, out, to, inv ) {
			out.innerHTML = '';
			once( button, function () { return kit.post( 'zest_text_preview', Object.assign( { id: est.id }, inv ? { invoice: 1 } : {} ) ); }, function ( res ) {
				out.innerHTML = '';
				if ( ! good( res ) ) { kit.note( out, kit.errText( res, 'The text could not be put together just now.' ), 'is-error' ); return; }
				var d = res.data, f = kit.h( 'div', 'zest-letter zest-text' ), row = kit.h( 'div', 'zest-letter-row' ), words = kit.h( 'textarea', 'zest-textarea' ), acts = kit.h( 'div', 'zest-action-row' );
				row.appendChild( kit.h( 'span', 'zest-label', 'To' ) );
				row.appendChild( kit.h( 'span', '', d.to ) );
				f.appendChild( row );
				words.value = d.text;
				words.rows = Math.min( 14, d.text.split( '\n' ).length + 2 );
				words.setAttribute( 'aria-label', 'The text message' );
				f.appendChild( words );
				var go = kit.h( 'a', 'zest-btn zest-btn-primary zest-open-messages', 'Open Messages' );
				go.href = '#';
				go.addEventListener( 'click', function () {
					go.href = 'sms:' + String( d.to ).replace( /[^\d+]/g, '' ) + '?&body=' + encodeURIComponent( words.value );   // the one form both kinds of phone read
					wait( est.id, d.to, !! inv );
					setTimeout( function () { wentAsk( out, d.to, inv ); }, 400 );
				} );
				acts.appendChild( go );
				if ( window.matchMedia && window.matchMedia( '(pointer: fine)' ).matches && navigator.clipboard ) {   // a computer may have no Messages
					var copy = kit.btn( 'Copy the words', 'zest-btn-secondary', function () {
						navigator.clipboard.writeText( words.value ).then( function () { wait( est.id, d.to, !! inv ); wentAsk( out, d.to, inv, 'Copied. Paste it into a text to ' + d.to + '.' ); }, function () { words.select(); } );
					} );
					acts.appendChild( copy );
				}
				f.appendChild( acts );
				f.appendChild( kit.h( 'div', 'zest-line-meta', 'Messages opens with these words. You press send there.' ) );
				out.appendChild( f );
				withPdf( acts, d, words, function () { wait( est.id, d.to, !! inv ); wentAsk( out, d.to, inv ); } );
				if ( words.scrollHeight > words.clientHeight ) { words.style.height = Math.min( words.scrollHeight + 4, 520 ) + 'px'; }   // all of it is read before it goes
				if ( f.scrollIntoView ) { f.scrollIntoView( { block: 'nearest' } ); }
			} );
		}

		/** Where the phone can hand a file to another app, the PDF goes along: fetched beforehand, since the phone wants the press itself to open its list. */
		function withPdf( acts, d, words, then ) {
			if ( ! window.File || ! navigator.canShare || ! navigator.share ) { return; }
			fetch( d.paper, { credentials: 'same-origin' } ).then( function ( r ) { return r.ok && /pdf/.test( r.headers.get( 'content-type' ) || '' ) ? r.blob() : null; } ).then( function ( b ) {
				var file = b && new File( [ b ], d.file, { type: 'application/pdf' } );
				if ( ! file || ! acts.isConnected || ! navigator.canShare( { files: [ file ] } ) ) { return; }
				acts.appendChild( kit.btn( 'Share the PDF', 'zest-btn-secondary', function () {
					navigator.share( { files: [ file ], text: words.value } ).then( then, function ( e ) { if ( ! e || e.name !== 'AbortError' ) { window.open( d.paper, '_blank', 'noopener' ); } } );   // closed by them: nothing; not allowed here: the paper itself
				} ) );
			} ).catch( function () { /* the words alone do */ } );
		}

		function wentAsk( out, to, inv, said ) {
			out.innerHTML = '';
			if ( said ) { kit.note( out, said ); }
			var f = kit.h( 'div', 'zest-confirm zest-went' ), row = kit.h( 'div', 'zest-action-row' ), told = kit.h( 'div', '' );
			f.appendChild( kit.h( 'div', 'zest-confirm-q', 'Did your text to ' + to + ' go?' ) );
			var yes = kit.btn( 'Yes, it went', 'zest-btn-primary', function () {
				told.innerHTML = '';
				once( yes, function () { return kit.post( 'zest_texted', Object.assign( { id: est.id, to: to }, inv ? { invoice: 1 } : {} ) ); }, function ( res ) {
					if ( ! good( res ) ) { kit.note( told, kit.errText( res, 'Not noted. Try again.' ), 'is-error' ); return; }
					wait( est.id );
					est.saved();
					worked = { id: est.id };
					again( res.data.message );
				} );
			} );
			row.appendChild( yes );
			row.appendChild( kit.btn( 'No', 'zest-btn-secondary', function () { wait( est.id ); out.innerHTML = ''; } ) );
			f.appendChild( row );
			f.appendChild( told );
			out.appendChild( f );
		}

		function sending( button, out, s ) {
			if ( unsaved( out, 'send it' ) ) { return; }
			out.innerHTML = '';
			kit.confirmBox( out, 'Email estimate' + ( est.number ? ' #' + est.number : '' ) + ' to ' + s.email + ( s.sent_on ? ' once more' : '' ) + '? This can\'t be undone.', s.sent_on ? 'Yes, send it again' : 'Yes, send it', function () {
				send( button, out, s.email );
			} );
		}

		/** Off it goes, to the address that was just read here: when the estimate has another one by now, the server sends nothing. */
		function send( button, out, to ) {
			once( button, function () { return kit.post( 'zest_send', { id: est.id, to: to } ); }, function ( res ) {
				if ( good( res ) ) { est.saved(); if ( alone() ) { worked = { id: est.id }; } again( res.data.message ); return; }
				var code = ( ( res && res.data ) || {} ).code;
				if ( res && res.lost ) { est.saved(); again( 'No answer came, so it may have been sent. Look at what stands here before you send it again.', true ); return; }
				if ( code === 'other_address' || code === 'just_sent' || code === 'moved' ) { est.saved(); again( res.data.message, true ); return; }
				out.innerHTML = '';
				kit.note( out, kit.errText( res, 'Not sent.' ), 'is-error' );
			} );
		}

		/** No other way to send exists: the site's own email, shown whole before it goes. */
		function letter( button, out, s ) {
			if ( unsaved( out, 'send it' ) ) { return; }
			out.innerHTML = '';
			named( function () { once( button, function () { return kit.post( 'zest_mail_preview', { id: est.id } ); }, function ( res ) {
				out.innerHTML = '';
				if ( ! good( res ) ) { kit.note( out, kit.errText( res, 'The email could not be shown just now.' ), 'is-error' ); return; }
				shown( out, res.data, 'See the estimate', 'The estimate itself stands under these words.', function () { letter( button, out, s ); } );
				kit.confirmBox( out, 'Send this email to ' + res.data.to + ( s.sent_on ? ' once more' : '' ) + '? This can\'t be undone.', s.sent_on ? 'Yes, send it again' : 'Yes, send it', function () {
					send( button, out, res.data.to );
				}, function () { out.innerHTML = ''; } );
			} ); } );
		}

		/** An email as it would go, whole. afresh: brings it up once more, for whoever adds to it what the business has not said yet. */
		function shown( out, l, look, inside, afresh ) {
			var mail = kit.h( 'div', 'zest-letter' );
			[ [ 'To', l.to ], [ 'From', l.from ], [ 'Answers go to', l.reply ], [ 'Subject', l.subject ] ].forEach( function ( r ) {
				if ( ! r[ 1 ] ) { return; }
				var row = kit.h( 'div', 'zest-letter-row' );
				row.appendChild( kit.h( 'span', 'zest-label', r[ 0 ] ) );
				row.appendChild( kit.h( 'span', '', r[ 1 ] ) );
				mail.appendChild( row );
			} );
			mail.appendChild( kit.h( 'div', 'zest-pre', l.text ) );
			mail.appendChild( kit.h( 'div', 'zest-line-meta', l.file ? 'Attached: ' + l.file : inside ) );
			if ( l.paper ) { mail.appendChild( kit.btn( l.file && look === 'See the estimate' ? 'See the PDF' : look, 'zest-btn-secondary', function () { window.open( l.paper, '_blank', 'noopener' ); } ) ); }
			var S = window.ZDZSetup;   // the paper is the place to miss them
			if ( alone() && afresh && S && S.left && S.left() ) { mail.appendChild( kit.btn( S.text.yours, 'zest-btn-secondary', function () { S.open( null, { above: box.closest( '.zest-sheet-wrap' ), changed: afresh } ); } ) ); }
			out.appendChild( mail );
		}

		/** Where the site's own invoice stands, one short sentence each. */
		function billed( inv, b ) {
			return [ 'Invoice #' + inv.number + ( b.owed > 0 ? ': ' + kit.money( b.owed ) + ' to come' + ( b.due ? ', due ' + b.due : '' ) + '.' : ' is paid.' ), b.moved ? ( alone() ? 'It is paid, so it kept the amount that was paid. For more work, write a new estimate.' : 'The estimate changed after this invoice was made. The invoice still has the old amount.' ) : '', b.sent_on ? ( b.tel ? 'Invoice sent ' : 'Invoice emailed ' ) + b.sent_on + '.' : '' ];
		}

		/** The site's own invoice, by the site's own email, shown whole before it goes. */
		function invoiceLetter( button, out, inv ) {
			if ( unsaved( out, 'send the invoice' ) ) { return; }
			out.innerHTML = '';
			named( function () { first( 'pay', function () { once( button, function () { return kit.post( 'zest_invoice_preview', { id: est.id } ); }, function ( res ) {
				out.innerHTML = '';
				if ( ! good( res ) ) { kit.note( out, kit.errText( res, 'The email could not be shown just now.' ), 'is-error' ); return; }
				shown( out, res.data, 'See the invoice', 'The invoice itself stands under these words.', function () { invoiceLetter( button, out, inv ); } );
				kit.confirmBox( out, 'Send invoice #' + inv.number + ' to ' + res.data.to + ( inv.facts.sent_on ? ' once more' : '' ) + '? This can\'t be undone.', inv.facts.sent_on ? 'Yes, send it again' : 'Yes, send it', function () {
					once( button, function () { return kit.post( 'zest_invoice_send', { id: est.id, to: res.data.to } ); }, function ( r ) {
						if ( good( r ) ) { est.saved(); if ( alone() ) { worked = { id: est.id }; } again( r.data.message ); return; }
						if ( r && r.lost ) { est.saved(); again( 'No answer came, so it may have been sent. Look at what stands here before you send it again.', true ); return; }
						kit.note( out, kit.errText( r, 'Not sent.' ), 'is-error' );
					} );
				}, function () { out.innerHTML = ''; } );
			} ); } ); } );
		}

		/** Money that came in some other way is noted; none is moved. much: what it likely is, else all that is owed. */
		function paying( out, b, much ) {
			var K = ( window.ZDZ && window.ZDZ.ui ) || {};
			out.innerHTML = '';
			var f = kit.h( 'div', 'zest-confirm' ), grid = kit.h( 'div', 'zest-who' ), amount = kit.h( 'input', 'zest-input' ), way = kit.h( 'select', 'zest-input' ), said = kit.h( 'div', '' ), row = kit.h( 'div', 'zest-action-row' );
			f.appendChild( kit.h( 'div', 'zest-confirm-q', 'What came in?' ) );
			amount.type = 'text'; amount.inputMode = 'decimal'; amount.autocomplete = 'off';
			amount.value = K.typedNumber ? K.typedNumber( ( much || b.owed ).toFixed( 2 ) ) : ( much || b.owed ).toFixed( 2 );
			b.ways.forEach( function ( w ) { var o = kit.h( 'option', '', w.label ); o.setAttribute( 'value', w.key ); way.appendChild( o ); } );
			[ [ 'Amount', amount ], [ 'How it was paid', way ] ].forEach( function ( x ) { var l = kit.h( 'label', '' ); l.appendChild( kit.h( 'span', 'zest-label', x[ 0 ] ) ); l.appendChild( x[ 1 ] ); grid.appendChild( l ); } );
			f.appendChild( grid );
			f.appendChild( kit.h( 'div', 'zest-line-meta', 'This is a note that you were paid. It does not charge anybody.' ) );
			var go = kit.btn( 'Record it', 'zest-btn-primary', function () {
				said.innerHTML = '';
				var n = K.readNumber ? K.readNumber( amount.value ) : parseFloat( amount.value );
				if ( ! ( n > 0 ) ) { kit.note( said, 'Type the amount that came in.', 'is-error' ); amount.focus(); return; }
				once( go, function () { return kit.post( 'zest_invoice_paid', { id: est.id, amount: String( n ), method: way.value, owed: String( b.owed ) } ); }, function ( r ) {
					if ( good( r ) ) { est.saved(); if ( alone() ) { worked = { id: est.id, way: r.data.way || '' }; } again( r.data.message ); return; }
					if ( r && r.data && r.data.code === 'moved' ) { est.saved(); again( r.data.message, true ); return; }
					if ( r && r.lost ) { est.saved(); again( 'No answer came, so it may have been recorded. Look at what stands here before you do it again.', true ); return; }
					kit.note( said, kit.errText( r, 'Not recorded.' ), 'is-error' );
				} );
			} );
			row.appendChild( kit.btn( 'Cancel', 'zest-btn-secondary', function () { out.innerHTML = ''; } ) );
			row.appendChild( go );
			f.appendChild( row );
			f.appendChild( said );
			out.appendChild( f );
			amount.focus();
		}

		/** No billing system: this site keeps the invoice itself, with its payments. press: what comes after it. */
		function invoicing( button, out, s, press ) {
			if ( unsaved( out, 'make it' ) ) { return; }
			out.innerHTML = '';
			var make = function () {
				first( 'pay', function () { once( button, function () { return kit.post( 'zest_make_invoice', { id: est.id } ); }, function ( res ) {   // when it is due stands on it: that is asked before
					if ( ! good( res ) ) { kit.note( out, kit.errText( res, 'Not made.' ), 'is-error' ); return; }
					est.saved();
					again( res.data.message, false, press || ( s.alone ? '.zest-invoice-go' : undefined ) );   // whoever works alone goes on to its email
				} ); } );
			};
			if ( s.alone && s.accepted ) { make(); return; }   // the customer said yes, and nobody else is asked: the button does what it says
			kit.confirmBox( out, 'Make the invoice from this estimate? It takes the lines and prices as they are now.', 'Yes, make it', make );
		}

		function saidYes( button, out ) {
			if ( unsaved( out, 'record it' ) ) { return; }
			out.innerHTML = '';
			if ( window.ZJOBYes && window.ZJOBYes( est.id ) ) { return; }
			once( button, function () { return kit.post( 'zest_mark_accepted', { id: est.id } ); }, function ( res ) {
				if ( ! good( res ) ) { kit.note( out, kit.errText( res, 'Not recorded.' ), 'is-error' ); return; }
				est.saved();
				again( res.data.message );
			} );
		}
		/** They said no, or it is open again. Nothing is asked: the same place takes it back. */
		function saidNo( button, out, back ) {
			if ( unsaved( out, 'record it' ) ) { return; }
			out.innerHTML = '';
			once( button, function () { return kit.post( 'zest_said_no', { id: est.id, back: back ? '1' : '' } ); }, function ( res ) {
				if ( ! good( res ) ) { kit.note( out, kit.errText( res, 'Not recorded.' ), 'is-error' ); return; }
				est.saved();
				again( res.data.message );
			} );
		}
		document.addEventListener( 'zjob_estimate_job', function made( e ) {   // it became a job over there: where it stands has changed
			if ( ! box.isConnected ) { document.removeEventListener( 'zjob_estimate_job', made ); return; }
			if ( String( ( e.detail || {} ).estimate_id ) === String( est.id ) ) { est.saved(); again( '', false ); }
		} );

		function accepting( button, out ) {
			if ( unsaved( out, 'record it' ) ) { return; }
			out.innerHTML = '';
			kit.confirmBox( out, 'Did the customer say yes to estimate' + ( est.number ? ' #' + est.number : '' ) + ', in person, by phone or by text? It is then accepted for everybody, and a line in its notes says that you recorded it.', 'Yes, they accepted', function () {
				once( button, function () { return kit.post( 'zest_mark_accepted', { id: est.id } ); }, function ( res ) {
					if ( ! good( res ) ) { kit.note( out, kit.errText( res, 'Not recorded.' ), 'is-error' ); return; }
					est.saved();
					again( res.data.message );
				} );
			} );
		}

		/** Opens the question a button asks, as if it was pressed. */
		function press( cls ) {
			if ( cls === 'next' ) { cls = ! last || last.needs_price ? '.zest-none' : ( last.needs_email ? ( last.tel && last.by_text ? '.zest-text-go' : '.zest-needs-email input' ) : '.zest-approve-go, .zest-send-go' ); }   // whatever sends it
			var b = box.querySelector( cls );
			if ( b && b.tagName === 'INPUT' ) { b.focus(); if ( box.scrollIntoView ) { box.scrollIntoView( { block: 'start' } ); } return true; }
			if ( b && ! b.disabled ) { b.click(); if ( box.scrollIntoView ) { box.scrollIntoView( { block: 'nearest' } ); } }
			return !! b;
		}

		return {
			draw: draw,
			press: press,
			/** Brings it into sight; from: what stands above it, its answer. */
			show: function ( from ) { var n = from || box; if ( n.scrollIntoView ) { n.scrollIntoView( { block: 'start' } ); } }
		};
	}

	/* What just went well on an opened estimate: { id, way: a way to pay that was used for the first time }. */
	var worked = null;

	/* Messages was opened for this estimate, and whether the text went is still to be said: kept in this tab, for half an hour. */
	var WAITS = 'zestTextWaits';
	function waiting( id ) {
		try { var w = JSON.parse( window.sessionStorage.getItem( WAITS ) || 'null' ); return w && w.id === id && Date.now() - w.at < 1800000 ? w : null; } catch ( e ) { return null; }
	}
	function wait( id, to, invoice ) {
		try { if ( to ) { window.sessionStorage.setItem( WAITS, JSON.stringify( { id: id, to: to, invoice: !! invoice, at: Date.now() } ) ); } else { window.sessionStorage.removeItem( WAITS ); } } catch ( e ) { /* it is asked while it is on the screen */ }
	}

	/** Sends the same thing again with sure=1 once the person said yes to what the server asks. */
	function sureOf( kit, out, button, action, data, then ) {
		once( button, function () { return kit.post( action, data ); }, function ( res ) {
			if ( ! good( res ) && res && res.data && res.data.ask && ! data.sure ) {
				kit.confirmBox( out, res.data.message, 'Yes, write it', function () { sureOf( kit, out, button, action, Object.assign( {}, data, { sure: '1' } ), then ); } );
				return;
			}
			then( res );
		} );
	}

	/** Whoever works alone goes from here straight on to the email. A customer without a name can be given one, and does not have to. */
	function emailBox( host, est, kit, s ) {
		var f = kit.h( 'div', 'zest-confirm zest-needs-email' ), inp = kit.h( 'input', 'zest-input' ), out = kit.h( 'div', '' ), who = null, has = ( est.d.customer || {} ).boxes || {};
		var either = s.by_text && ! s.tel;   // a phone number does as well: then it goes by text
		inp.type = either ? 'text' : 'email';
		if ( either ) { inp.inputMode = 'email'; inp.autocapitalize = 'off'; inp.spellcheck = false; }
		inp.autocomplete = 'off';
		inp.setAttribute( 'aria-label', either ? 'The customer\'s email address or mobile number' : 'The customer\'s email address' );
		inp.placeholder = either ? 'Email or mobile number' : 'name@example.com';
		f.appendChild( kit.h( 'div', 'zest-confirm-q', either ? 'Where should it go?' : ( s.by_text ? 'Their email address' : 'It needs an email address before it can be sent' ) ) );
		if ( ! has.name && ! has.org ) {
			who = kit.h( 'input', 'zest-input zest-needs-name' );
			who.type = 'text';
			who.autocomplete = 'off';
			who.maxLength = 200;
			who.placeholder = 'Name (optional)';
			who.setAttribute( 'aria-label', 'The customer\'s name, optional' );
			f.appendChild( who );
		}
		f.appendChild( inp );
		var save = kit.btn( s.alone ? 'Go on' : 'Save the address', 'zest-btn-primary', go );
		[ who, inp ].forEach( function ( i ) { if ( i ) { i.addEventListener( 'keydown', function ( e ) { if ( e.key === 'Enter' ) { e.preventDefault(); go(); } } ); } } );
		f.appendChild( save );
		f.appendChild( out );
		host.appendChild( f );
		function go() {
			out.innerHTML = '';
			if ( ! inp.value.trim() ) { inp.focus(); return; }
			if ( est.busy() ) { kit.note( out, 'You have changes that are not saved. Save them first.', 'is-error' ); return; }
			var data = { id: est.id, email: inp.value };
			if ( who && who.value.trim() ) { data.name = who.value; }
			sureOf( kit, out, save, 'zest_sheet_email', data, function ( res ) {
				if ( ! good( res ) ) { kit.note( out, kit.errText( res, 'Not saved.' ), 'is-error' ); return; }
				est.saved();
				if ( ! s.alone || s.needs_price ) { est.reopen( res.data.message, false, undefined, true ); return; }
				est.reopen( '', false, s.invoice && s.invoice.id ? '.zest-invoice-go' : 'next', true );
			} );
		}
	}

	/* ------------------------------------------------------------ the customer, the news, the original, the lists */

	var BOXES = [ [ 'name', 'Name', 'text' ], [ 'org', 'Company', 'text' ], [ 'email', 'Email', 'email' ], [ 'phone', 'Phone', 'tel' ], [ 'street', 'Address', 'text' ], [ 'city', 'City', 'text' ], [ 'state', 'State', 'text' ], [ 'zip', 'ZIP', 'text' ] ];

	function customerForm( out, est, kit ) {
		var K = ( window.ZDZ && window.ZDZ.ui ) || {}, c = est.d.customer, f = kit.h( 'div', 'zest-confirm' ), grid = kit.h( 'div', 'zest-who' ), said = kit.h( 'div', '' ), inputs = {};
		f.appendChild( kit.h( 'div', 'zest-confirm-q', 'Correct the customer' ) );
		BOXES.forEach( function ( b ) {
			var own = b[ 0 ] === 'zip' ? K.postcodeLabel : ( b[ 0 ] === 'state' ? K.regionLabel : null ), l = kit.h( 'label', 'zest-who-' + b[ 0 ] ), i = kit.h( 'input', 'zest-input' );
			l.appendChild( kit.h( 'span', 'zest-label', own ? own() : b[ 1 ] ) );
			i.type = b[ 2 ];
			i.autocomplete = 'off';
			i.maxLength = 200;
			i.value = c.boxes[ b[ 0 ] ] || '';
			inputs[ b[ 0 ] ] = i;
			l.appendChild( i );
			grid.appendChild( l );
		} );
		f.appendChild( grid );
		var row = kit.h( 'div', 'zest-action-row' ), save = kit.btn( 'Save', 'zest-btn-primary', function () {
			said.innerHTML = '';
			if ( est.busy() ) { kit.note( said, 'You have changes to the lines that are not saved. Save them first.', 'is-error' ); return; }
			var data = { id: est.id, seen: c.print };
			BOXES.forEach( function ( b ) { data[ b[ 0 ] ] = inputs[ b[ 0 ] ].value; } );
			sureOf( kit, said, save, 'zest_sheet_customer', data, function ( res ) {
				if ( ! good( res ) ) { kit.note( said, kit.errText( res, 'Not saved.' ), 'is-error' ); return; }
				est.saved();
				est.reopen( res.data.message );
			} );
		} );
		row.appendChild( kit.btn( 'Cancel', 'zest-btn-secondary', function () { out.innerHTML = ''; } ) );
		row.appendChild( save );
		f.appendChild( row );
		f.appendChild( said );
		out.innerHTML = '';
		out.appendChild( f );
	}

	/** What the billing system answered: what happened to it there, and what was written on it. */
	function news( host, d, kit ) {
		host.innerHTML = '';
		if ( d.message ) { kit.note( host, d.message ); }
		( d.events || [] ).forEach( function ( e ) { host.appendChild( kit.h( 'div', 'zest-line-meta', e.what + ( e.on ? ', ' + e.on : '' ) ) ); } );
		( d.messages || [] ).forEach( function ( m ) {
			var q = kit.h( 'blockquote', 'zest-message' );
			q.appendChild( kit.h( 'div', 'zest-label', ( m.who || 'Message' ) + ( m.on ? ', ' + m.on : '' ) ) );
			q.appendChild( kit.h( 'div', 'zest-pre', m.text ) );
			host.appendChild( q );
		} );
		if ( ! ( d.events || [] ).length && ! ( d.messages || [] ).length && ! d.message ) { kit.note( host, 'Nothing is noted on it in the billing system.' ); }
	}

	function original( host, d, kit ) {
		host.innerHTML = '';
		( d.photos || [] ).forEach( function ( p, i ) {
			var b = kit.btn( '', 'zest-thumb-btn', function () { photo( p.full, kit ); } ), im = kit.h( 'img', 'zest-thumb' );
			b.setAttribute( 'aria-label', 'Show photo ' + ( i + 1 ) + ' large' );
			im.src = p.thumb;
			im.alt = '';
			b.appendChild( im );
			host.appendChild( b );
		} );
		if ( d.words ) { host.appendChild( kit.h( 'div', 'zest-pre', d.words ) ); }
		( d.left_out || [] ).forEach( function ( x, i ) {
			if ( ! i ) { host.appendChild( kit.h( 'div', 'zest-label', 'Left out' ) ); }
			host.appendChild( kit.h( 'div', 'zest-line-meta', x.what + ( x.why ? ' (' + x.why + ')' : '' ) ) );
		} );
		if ( ! host.children.length ) { kit.note( host, 'Nothing is kept of what it was made from.' ); }
	}

	/** One photo over the sheet, inside the app: a tap, Escape or Close puts it away. */
	function photo( src, kit ) {
		var wrap = kit.h( 'div', 'zest-photo' ), im = kit.h( 'img', '' ), was = document.activeElement;
		im.src = src;
		im.alt = 'The photo this estimate was made from';
		wrap.setAttribute( 'role', 'dialog' );
		wrap.setAttribute( 'aria-modal', 'true' );
		wrap.appendChild( im );
		var x = kit.btn( 'Close', 'zest-btn-primary', away );
		wrap.appendChild( x );
		wrap.addEventListener( 'click', function ( e ) { if ( e.target === wrap || e.target === im ) { away(); } } );
		document.addEventListener( 'keydown', key, true );
		document.body.appendChild( wrap );
		x.focus();
		function key( e ) { if ( e.key === 'Escape' ) { e.stopPropagation(); e.preventDefault(); away(); } }
		function away() {
			document.removeEventListener( 'keydown', key, true );
			if ( wrap.parentNode ) { wrap.parentNode.removeChild( wrap ); }
			if ( was && was.focus ) { was.focus(); }
		}
	}

	/** Under the customer: the button that opens their boxes, for who may correct them. */
	function person( host, est, kit ) {
		if ( ! est.d.state.may.person ) { return; }
		var row = kit.h( 'div', 'zest-action-row' ), out = kit.h( 'div', '' );
		row.appendChild( kit.btn( 'Correct the customer', 'zest-btn-secondary', function () { customerForm( out, est, kit ); } ) );
		host.appendChild( row );
		host.appendChild( out );
	}

	function more( body, est, kit, bar ) {
		var s = est.d.state, row = kit.h( 'div', 'zest-action-row' ), out = kit.h( 'div', 'zest-est-out' );
		var act = kit.h( 'div', 'zest-news' );
		function look( quiet, button ) {
			var ask = function () { return kit.post( 'zest_sheet_refresh', { id: est.id } ); };
			var then = function ( res ) {
				if ( ! est.here() ) { return; }
				if ( ! good( res ) ) { if ( ! quiet ) { act.innerHTML = ''; kit.note( act, kit.errText( res ), 'is-error' ); } return; }
				if ( ! quiet || ( res.data.messages || [] ).length || ( res.data.events || [] ).length || res.data.message ) { news( act, res.data, kit ); }
				if ( bar && ! est.busy() && JSON.stringify( res.data.state ) !== JSON.stringify( est.d.state ) ) { est.d.state = res.data.state; bar.draw( res.data.state ); est.saved(); }
			};
			if ( button ) { once( button, ask, then ); } else { ask().then( then ); }
		}
		if ( s.may.refresh ) {
			var b = kit.btn( 'Ask the billing system', 'zest-btn-secondary', function () { look( false, b ); } );
			row.appendChild( b );
			if ( s.sent_on && ! s.accepted ) { look( true ); }   // a sent one: whether they opened it or wrote something is asked while the person reads
		}
		body.appendChild( act );
		if ( row.children.length ) { body.appendChild( row ); }
		body.appendChild( out );

		var from = kit.h( 'details', 'zest-original' ), inside = kit.h( 'div', '' ), read = false;
		from.appendChild( kit.h( 'summary', '', 'What it was made from' ) );
		from.appendChild( inside );
		from.addEventListener( 'toggle', function () {
			if ( ! from.open || read ) { return; }
			read = true;
			kit.note( inside, 'Loading…' );
			kit.post( 'zest_sheet_original', { id: est.id } ).then( function ( res ) {
				if ( good( res ) ) { original( inside, res.data, kit ); return; }
				read = false;
				inside.innerHTML = '';
				kit.note( inside, kit.errText( res ), 'is-error' );
			} );
		} );
		body.appendChild( from );

		if ( ! s.may.off && ! s.may.back ) { return; }
		var last = kit.h( 'div', 'zest-action-row' ), paid = s.invoice && s.invoice.facts ? s.invoice.facts.last : null;
		if ( paid && s.alone ) {   // a slip: on the wrong invoice, or an amount that was not right
			var undo = kit.btn( 'Take a payment back', 'zest-btn-secondary zest-unpaid', function () {
				out.innerHTML = '';
				kit.confirmBox( out, 'Was this payment a mistake? ' + paid.says + '. The invoice is owed again.', 'Yes, take it back', function () {
					once( undo, function () { return kit.post( 'zest_invoice_unpaid', { id: est.id, payment: paid.id } ); }, function ( res ) {
						if ( ! good( res ) ) { kit.note( out, kit.errText( res ), 'is-error' ); return; }
						est.saved();
						est.reopen( res.data.message, false, undefined, true );
					} );
				} );
			} );
			last.appendChild( undo );
		}
		var off = kit.btn( s.may.back ? 'Put it back on the lists' : 'Take it off the lists', 'zest-btn-secondary', function () {
			out.innerHTML = '';
			var go = function () {
				once( off, function () { return kit.post( 'zest_sheet_off', { id: est.id, back: s.may.back ? '1' : '' } ); }, function ( res ) {
					if ( ! good( res ) ) { kit.note( out, kit.errText( res ), 'is-error' ); return; }
					est.saved();
					est.reopen( res.data.message );
				} );
			};
			if ( s.may.back ) { go(); return; }
			// For one person all of it goes, and comes back: nobody else would take the rest off.
			var paidOn = s.invoice && s.invoice.facts && s.invoice.facts.paid > 0, along = s.alone ? [ s.invoice && s.invoice.id ? 'its invoice' : '', paidOn ? 'what was paid on it' : '', s.visit ? 'its job' : '' ].filter( Boolean ) : [];
			var says = along.length > 2 ? along.slice( 0, -1 ).join( ', ' ) + ', and ' + along[ along.length - 1 ] : along.join( ' and ' );
			kit.confirmBox( out, 'Take this estimate off every list?' + ( says ? ' ' + says.charAt( 0 ).toUpperCase() + says.slice( 1 ) + ( along.length > 1 ? ' go' : ' goes' ) + ' with it.' : '' ) + ( s.elsewhere === false ? '' : ' The billing system and the CRM keep what they have.' ) + ' You can put it back.', 'Yes, take it off', go );
		} );
		last.appendChild( off );
		body.appendChild( last );
	}

	/* ------------------------------------------------------------ signed on paper */

	/** Two buttons and the answer that was picked, which can be changed until the form is sent. */
	function choice( f, kit, question, why, was, onPick ) {
		var box = kit.h( 'div', 'zest-choice' ), row = kit.h( 'div', 'zest-action-row' );
		box.setAttribute( 'role', 'group' );
		box.setAttribute( 'aria-label', question );
		box.appendChild( kit.h( 'div', 'zest-confirm-q', question ) );
		if ( why ) { box.appendChild( kit.h( 'div', 'zest-line-meta', why ) ); }
		[ [ 'yes', 'Yes' ], [ 'no', 'No' ] ].forEach( function ( o ) {
			var b = kit.btn( o[ 1 ], 'zest-btn-secondary' + ( was === o[ 0 ] ? ' is-active' : '' ), function () {
				row.querySelectorAll( 'button' ).forEach( function ( x ) { x.classList.toggle( 'is-active', x === b ); x.setAttribute( 'aria-pressed', x === b ? 'true' : 'false' ); } );
				onPick( o[ 0 ] );
			} );
			b.setAttribute( 'aria-pressed', was === o[ 0 ] ? 'true' : 'false' );
			row.appendChild( b );
		} );
		box.appendChild( row );
		f.appendChild( box );
	}

	function paperSigning( out, id, kit, done ) {
		out.innerHTML = '';
		kit.post( 'zest_paper_view', { id: id } ).then( function ( res ) {
			if ( ! good( res ) ) { kit.note( out, kit.errText( res ), 'is-error' ); return; }
			var p = res.data.paper;
			if ( ! p ) { kit.note( out, 'Signed on paper needs the agreements app, and an agreement for this estimate.' ); return; }
			if ( p.paper && p.line ) { kit.note( out, p.line ); return; }
			if ( ! p.can ) { kit.note( out, 'A paper signing can\'t be recorded on this estimate now.' ); return; }
			form( p );
		} );

		function form( p ) {
			var f = kit.h( 'div', 'zest-confirm' ), day = kit.h( 'input', 'zest-input' ), l = kit.h( 'label', '' );
			day.type = 'date'; day.value = p.today; day.min = p.first; day.max = p.today;
			l.appendChild( kit.h( 'span', 'zest-label', 'Signed on' ) );
			l.appendChild( day );
			f.appendChild( l );
			var older = p.buyer_older ? 'yes' : '', lang = p.language_ok || '', answers = {}, asked = [];
			if ( p.asks_age ) {
				asked.push( function () { return older; } );
				choice( f, kit, 'Is any buyer 65 or older?', p.buyer_older ? 'The buyer said so on the agreement.' : '', older, function ( a ) { older = a; } );
			}
			if ( ! lang ) {
				asked.push( function () { return lang; } );
				choice( f, kit, 'Was the sale made in the agreement\'s language?', '', '', function ( a ) { lang = a; } );
			}
			( p.questions || [] ).forEach( function ( q ) {
				asked.push( function () { return answers[ q.id ]; } );
				choice( f, kit, q.label, q.why, '', function ( a ) { answers[ q.id ] = a; } );
			} );

			var picked = [], chosen = kit.h( 'div', 'zest-thumbs' ), offer = kit.h( 'div', 'zest-thumbs' ), said = kit.h( 'div', '' ), row = kit.h( 'div', 'zest-action-row' );
			said.setAttribute( 'aria-live', 'polite' );
			f.appendChild( kit.h( 'div', 'zest-label', 'Photos of the signature page' ) );
			f.appendChild( chosen );
			function add( ph ) {
				if ( picked.some( function ( x ) { return x.id === ph.id; } ) ) { return; }
				picked.push( ph );
				show();
			}
			function show() {
				chosen.innerHTML = '';
				picked.forEach( function ( ph ) {
					var c = kit.h( 'div', 'zest-thumb-with' ), im = kit.h( 'img', 'zest-thumb is-picked' );
					im.src = ph.thumb; im.alt = 'Photo' + ( ph.when ? ', ' + ph.when : '' );
					c.appendChild( im );
					var x = kit.btn( 'Remove', 'zest-btn-secondary', function () { picked = picked.filter( function ( y ) { return y !== ph; } ); show(); } );
					x.setAttribute( 'aria-label', 'Remove this photo' );
					c.appendChild( x );
					chosen.appendChild( c );
				} );
			}
			// a photo taken now, or a file: kept as the person's own private photo, one after the other
			var file = kit.h( 'input', '' ), pick = kit.h( 'label', 'zest-upload' );
			file.type = 'file'; file.accept = 'image/*'; file.multiple = true; file.className = 'zest-hidden-file';
			pick.appendChild( file );
			pick.appendChild( kit.h( 'span', '', 'Take or choose a photo' ) );
			file.addEventListener( 'change', function () {
				var all = Array.prototype.slice.call( file.files || [] );
				file.value = '';
				said.innerHTML = '';
				( function next() {
					var one = all.shift();
					if ( ! one ) { file.disabled = false; return; }
					file.disabled = true;
					var n = kit.note( said, 'Sending the photo…' );
					kit.post( 'zest_paper_upload', { id: id, date: day.value, photo: one } ).then( function ( r ) {
						if ( n.parentNode ) { n.parentNode.removeChild( n ); }
						if ( good( r ) ) { add( r.data.photo ); } else { kit.note( said, kit.errText( r, 'The photo could not be sent.' ), 'is-error' ); }
						next();
					} );
				}() );
			} );
			row.appendChild( pick );
			var following = false;   // the camera was opened from here: only then is a photo it saves one for this form
			if ( window.Bridge && window.Bridge.loadApp && ( ( window.zdzData && window.zdzData.apps ) || [] ).some( function ( a ) { return a && a.id === 'zdz-camera'; } ) ) {
				row.appendChild( kit.btn( 'Open the camera app', 'zest-btn-secondary', function () { following = true; window.Bridge.loadApp( 'zdz-camera', {} ); } ) );
			}
			row.appendChild( kit.btn( 'Choose from today\'s photos', 'zest-btn-secondary', function () {
				offer.innerHTML = '';
				kit.post( 'zest_paper_photos', { id: id, today: 1 } ).then( function ( r ) {
					offer.innerHTML = '';
					( ( good( r ) && r.data.photos ) || [] ).forEach( function ( ph ) {
						var b = kit.btn( '', 'zest-thumb-btn', function () { add( ph ); } ), im = kit.h( 'img', 'zest-thumb' );
						im.src = ph.thumb; im.alt = 'Photo' + ( ph.when ? ', ' + ph.when : '' );
						b.appendChild( im );
						offer.appendChild( b );
					} );
					if ( ! offer.children.length ) { kit.note( offer, good( r ) ? 'No photos of yours from today.' : kit.errText( r ), good( r ) ? '' : 'is-error' ); }
				} );
			} ) );
			f.appendChild( row );
			f.appendChild( offer );
			// the camera app says which photo it saved: it goes on this form while the form is open
			function saved( e ) {
				if ( ! f.isConnected ) { document.removeEventListener( 'zcam_photo_saved', saved ); return; }
				var m = e && e.detail && e.detail.media_id;
				if ( ! m || ! following ) { return; }
				kit.post( 'zest_paper_photos', { id: id, ids: [ m ] } ).then( function ( r ) { ( ( good( r ) && r.data.photos ) || [] ).forEach( add ); } );
			}
			document.addEventListener( 'zcam_photo_saved', saved );

			f.appendChild( said );
			var go = kit.btn( 'Record the paper signing', 'zest-btn-primary', function () {
				said.innerHTML = '';
				if ( asked.some( function ( a ) { return ! a(); } ) ) { kit.note( said, 'Answer every question first.', 'is-error' ); return; }
				if ( ! picked.length ) { kit.note( said, 'Add at least one photo of the signature page.', 'is-error' ); return; }
				once( go, function () {
					return kit.post( 'zest_paper_record', { id: id, date: day.value, older: older, language_ok: lang, answers: answers, photos: picked.map( function ( x ) { return x.id; } ) } );
				}, function ( r ) {
					if ( ! good( r ) ) { kit.note( said, kit.errText( r ), 'is-error' ); return; }
					if ( done ) { done( r.data.message ); } else { out.innerHTML = ''; kit.note( out, r.data.message ); }
				} );
			} );
			f.appendChild( go );
			out.appendChild( f );
		}
	}

	/* ------------------------------------------------------------ Sync and totals, at the foot of History */

	/** How many there are, and the round that otherwise runs twice a day. Read when the fold is opened, never before. */
	function syncFold( fold ) {
		var kit = window.ZESTDash && window.ZESTDash.kit, host = fold.querySelector( 'div' );
		if ( ! kit || ! host ) { return; }
		function draw( res ) {
			var d = ( res && res.data ) || {};
			host.innerHTML = '';
			if ( ! good( res ) ) { kit.note( host, kit.errText( res ), 'is-error' ); return; }
			var sums = kit.h( 'dl', 'zest-sync-sums' );
			[ [ 'Estimates', d.estimates ], [ 'In the billing system', d.billing ], [ 'With a CRM lead', d.crm ] ].forEach( function ( x ) {
				var one = kit.h( 'div', '' );
				one.appendChild( kit.h( 'dd', '', x[ 1 ] ) );
				one.appendChild( kit.h( 'dt', '', x[ 0 ] ) );
				sums.appendChild( one );
			} );
			host.appendChild( sums );
			if ( d.message ) { kit.note( host, d.message ); }
			if ( ! d.can ) { return; }
			var said = kit.h( 'div', '' ), b = kit.btn( 'Compare with the billing system now', 'zest-btn-secondary', function () {
				said.innerHTML = '';
				kit.note( said, 'Asking the billing system about the estimates that are not accepted yet. This can take a minute…' );
				once( b, function () { return kit.post( 'zest_sync_now', {} ); }, function ( r ) {
					if ( good( r ) ) { draw( r ); if ( kit.listsAgain ) { kit.listsAgain(); } return; }
					said.innerHTML = '';
					kit.note( said, kit.errText( r ), 'is-error' );
				} );
			} );
			host.appendChild( b );
			host.appendChild( said );
		}
		host.innerHTML = '';
		kit.note( host, 'Loading…' );
		kit.post( 'zest_sync_counts', {} ).then( draw );
	}

	document.addEventListener( 'toggle', function ( e ) {
		if ( e.target && e.target.id === 'zest-sync' && e.target.open ) { syncFold( e.target ); }
	}, true );

	/* ------------------------------------------------------------ opened from the home bar */

	var ASKED = { estimate_accepted: '.zest-mark-accepted', estimate_sent: '', estimate_resent: '', estimate_approved: '', estimate_edited: '' };

	function launched( o ) {
		if ( ! o || ! Object.prototype.hasOwnProperty.call( ASKED, o.action ) || ! window.ZESTDash || ! window.ZESTDash.kit ) { return; }
		var kit = window.ZESTDash.kit, number = String( o.estimate_number || o.number || '' ), customer = String( o.customer || '' );
		if ( ! number && ! customer ) { return; }
		var open = function ( r ) { window.ZESTDash.openEstimate( r.id, r.number, { press: ASKED[ o.action ] } ); };
		kit.post( 'zest_find_mine', number ? { number: number } : { customer: customer } ).then( function ( res ) {
			var rows = ( good( res ) && res.data.rows ) || [];
			if ( rows.length === 1 ) { open( rows[ 0 ] ); return; }
			var body = kit.openSheet( rows.length ? 'Which one?' : 'Estimates' ).body;
			if ( ! rows.length ) { kit.note( body, good( res ) ? 'No estimate of yours was found for ' + ( number ? '#' + number : customer ) + '. Look for it on the lists.' : kit.errText( res ), good( res ) ? '' : 'is-error' ); return; }
			rows.forEach( function ( r ) {
				var b = kit.btn( '', 'zest-row zest-which', function () { open( r ); } ), l = kit.h( 'span', '' );
				l.appendChild( kit.h( 'span', 'zest-row-name', r.customer || 'Estimate' ) );
				l.appendChild( kit.h( 'span', 'zest-row-sub', '#' + r.number + ( r.when ? ', ' + r.when : '' ) ) );
				b.appendChild( l );
				b.appendChild( kit.h( 'span', 'zest-badge', r.word ) );
				body.appendChild( b );
			} );
		} );
	}

	document.addEventListener( 'zdz_app_launch', function ( e ) {
		var d = ( e && e.detail ) || {};
		if ( d.appId === 'estimate-creator' && d.options && d.options.source === 'ask' ) { launched( d.options ); }
	} );

	window.ZESTSheet = { head: head, foot: foot, stand: stand, person: person, more: more, paperSigning: paperSigning, _: { standing: standing, launched: launched } };
}() );
