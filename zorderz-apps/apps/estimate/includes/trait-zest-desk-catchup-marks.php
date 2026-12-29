<?php
/**
 * ZEST_Desk_Catchup_Marks - an invoice the customer already has is marked as sent in the billing system, without sending
 * anything. Reports there count an invoice only once it is sent.
 *
 * Marking an invoice that still owes can wake the billing system's own late reminders, and those write to the customer. So:
 *   - paid in full: marked;
 *   - still owing and never emailed from the desk: stays a draft until it is paid in full;
 *   - still owing: marked only when the business says so (owing_sent(), off by default) AND the billing system plainly says
 *     its late reminders are off for this invoice;
 *   - anything not clear: looked at again later, a few times, then left a draft with a note.
 * A mark that was sent and not plainly answered may have landed: the next look tells by the invoice itself, and where even
 * that cannot tell (a payment hides it) it is marked once more and never again.
 *
 * Three lists: the desk's invoices still to be marked (MARK_SENT), those left a draft (LEFT_DRAFTS while they may be marked
 * later though owing, PAID_WATCH while only a full payment changes anything), and older draft invoices of the billing
 * system's own that were emailed or paid on from the desk (OLD_MARKS).
 *
 * An entry: fb_id, number?, tries, at, and when there: want (its own date), gap / next (it rests), unsure (a mark was sent
 * and not plainly answered) with pre (its date just before it), last_try (it could not be told: one more mark, no more),
 * refused (marks it refused with its own error).
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_Desk_Catchup_Marks {

	/* ─────────────────────────── the desk's own invoices ─────────────────────────── */

	private static function pend_mark( string $doc_id, string $fid, string $want ): void {
		$p            = self::list_of( self::MARK_SENT );
		$p[ $doc_id ] = array( 'fb_id' => $fid, 'tries' => 0, 'at' => self::now() );
		if ( '' !== self::ymd( $want ) ) {
			$p[ $doc_id ]['want'] = $want;
		}
		update_option( self::MARK_SENT, $p, false );
	}

	private static function unpend_mark( string $doc_id ): void {
		self::unlist( self::MARK_SENT, $doc_id );
	}

	/** One entry of the list, or null when it is none. */
	private static function mark_entry( string $doc_id ): ?array {
		$e = self::list_of( self::MARK_SENT )[ $doc_id ] ?? null;
		return is_array( $e ) && '' !== self::bill_id( $e['fb_id'] ?? '' ) ? $e : null;
	}

	/** The invoices earlier runs left to mark. */
	private static function mark_pending( ZEST_Desk_Billing $billing ): array {
		$out = array( 'marked' => 0, 'left_draft' => 0 );
		foreach ( array_keys( self::list_of( self::MARK_SENT ) ) as $doc_id ) {
			if ( ! self::write_ok() || ! self::still_on() ) {
				break;
			}
			$doc_id = (string) $doc_id;
			$e      = self::mark_entry( $doc_id );
			if ( null === $e || isset( self::$seen[ 'mark:' . $doc_id ] ) || self::resting( $e ) ) {
				continue;
			}
			$r = self::mark_one( $billing, $doc_id, (string) $e['fb_id'] );
			if ( isset( $out[ $r ] ) ) {
				$out[ $r ]++;
			}
		}
		return $out;
	}

	/** One desk invoice: marked | left_draft | later | dropped. */
	private static function mark_one( ZEST_Desk_Billing $billing, string $doc_id, string $fid ): string {
		self::$seen[ 'mark:' . $doc_id ] = true;
		$e      = self::mark_entry( $doc_id );
		$unsure = ! empty( $e['unsure'] );
		$last   = ! empty( $e['last_try'] );
		$want   = self::ymd( $e['want'] ?? '' );
		$knew   = $unsure ? self::ymd( $e['pre'] ?? '' ) : '';
		if ( ! self::store_ok() ) {
			return 'later';
		}
		$g  = self::gate( 'doc.get', array( 'id' => $doc_id ) );
		$st = self::state_in( $g, $fid );
		if ( 'gone' === $st ) {
			self::unpend_mark( $doc_id );
			self::mark_not_ours( $g, $fid, $doc_id, '' );
			return 'dropped';
		}
		if ( 'stop' === $st ) {
			return 'later';
		}
		$doc = is_array( $g['result']['doc'] ?? null ) ? $g['result']['doc'] : array();
		$num = (string) ( $doc['number'] ?? '' );
		if ( 'done' !== $st || self::pays_waiting( $g ) ) {
			return self::mark_waits( $doc_id, $num );
		}
		if ( $unsure && '' === $knew && '' === $want ) {
			$body = self::unseal( $g['result']['body'] ?? '' );
			$want = is_array( $body ) ? self::want_date( array( 'body' => $body ), array() ) : '';
		}
		$bal = self::balance_of( $billing, $fid );
		if ( null === $bal ) {
			return 'later';
		}
		if ( 'ok' !== $bal['state'] ) {
			return ZEST_Desk_Billing::OUTCOME_NOT_SENT === $billing->last_outcome() ? 'later' : self::mark_again( $doc_id, $num );
		}
		if ( $unsure ) {
			// Did the last mark land?
			if ( false === $bal['draft'] ) {
				self::unpend_mark( $doc_id );
				self::settle_date( $billing, 'invoice', $fid, $num, false, $knew, $bal['date'], $want, 'unclear_write' );
				return 'marked';
			}
			if ( null === $bal['draft'] ) {
				self::settle_date( $billing, 'invoice', $fid, $num, false, $knew, $bal['date'], $want, 'cannot_tell' );
				$last = true;
			}
			self::mark_told( $doc_id, $last );
		} elseif ( false === $bal['draft'] ) {
			self::unpend_mark( $doc_id );   // it reads as sent already: nothing to write
			return 'marked';
		}
		if ( $bal['outstanding'] > 0 ) {
			if ( ! self::was_emailed( $doc ) ) {
				self::unpend_mark( $doc_id );
				self::left_draft( $fid, $num, 'not_emailed', $want );
				self::admin_note( 'not_emailed', $num, $fid, self::words( 'NOT_EMAILED' ), $doc_id );
				return 'left_draft';
			}
			if ( ! self::owing_sent() ) {
				self::unpend_mark( $doc_id );
				self::left_draft( $fid, $num, 'owing_off', $want );
				self::log( 'invoice ' . $fid . ' (' . $num . ') still has a balance; left a draft, so no late reminder goes out.' );
				return 'left_draft';
			}
			$rem = self::reminders_of( $billing, $fid );
			if ( null === $rem ) {
				return 'later';
			}
			if ( 'unknown' === $rem['state'] ) {
				return ZEST_Desk_Billing::OUTCOME_NOT_SENT === $billing->last_outcome() ? 'later' : self::mark_again( $doc_id, $num );
			}
			if ( 'off' !== $rem['state'] ) {
				self::unpend_mark( $doc_id );
				self::left_draft( $fid, $num, 'reminders_on', $want );
				self::admin_note( 'reminders_on', $num, $fid, self::reminder_words( $rem ) );
				return 'left_draft';
			}
		}
		if ( ! self::write_ok() ) {
			return 'later';
		}
		$mk = self::mark_sent( $billing, $fid );
		if ( ! empty( $mk['ok'] ) ) {
			self::unpend_mark( $doc_id );
			self::settle_date( $billing, 'invoice', $fid, $num, true, $bal['date'], $mk['doc']['date'], $want, 'no_read_before' );
			return 'marked';
		}
		$o = $billing->last_outcome();
		if ( ZEST_Desk_Billing::OUTCOME_NOT_SENT === $o ) {
			return 'later';
		}
		if ( $last ) {
			self::unpend_mark( $doc_id );
			self::mark_gave_up( $fid, $num, $bal['date'], $doc_id );
			return 'dropped';
		}
		return self::mark_again( $doc_id, $num, ZEST_Desk_Billing::OUTCOME_REFUSED !== $o, $bal['date'], ZEST_Desk_Billing::OUTCOME_REFUSED === $o );
	}

	/** What an earlier unclear mark did is known now. */
	private static function mark_told( string $doc_id, bool $last ): void {
		$p = self::list_of( self::MARK_SENT );
		if ( is_array( $p[ $doc_id ] ?? null ) ) {
			unset( $p[ $doc_id ]['unsure'], $p[ $doc_id ]['pre'] );
			if ( $last ) {
				$p[ $doc_id ]['last_try'] = true;
			}
			update_option( self::MARK_SENT, $p, false );
		}
	}

	/** Its document or one of its payments is not in the billing system yet: it waits, up to WAIT_DROP_S. */
	private static function mark_waits( string $doc_id, string $num ): string {
		$p = self::list_of( self::MARK_SENT );
		$e = self::mark_entry( $doc_id );
		if ( null === $e ) {
			return 'later';
		}
		if ( ! is_numeric( $e['at'] ?? null ) ) {
			$e['at'] = self::now();
		}
		unset( $p[ $doc_id ] );
		if ( self::now() - (float) $e['at'] > self::WAIT_DROP_S ) {
			update_option( self::MARK_SENT, $p, false );
			self::admin_note( 'not_marked_sent', $num, (string) $e['fb_id'], self::words( 'MARK_WAITED' ), $doc_id );
			return 'dropped';
		}
		$p[ $doc_id ] = $e;
		update_option( self::MARK_SENT, $p, false );
		return 'later';
	}

	/**
	 * A look or a mark that was not plainly answered: tried again later, MARK_TRIES times, then watched until it is paid.
	 *
	 * @param bool   $sent    A mark was sent, and may have landed; $pre: the date read just before it.
	 * @param bool   $refused It was refused with the billing system's own error.
	 */
	private static function mark_again( string $doc_id, string $num, bool $sent = false, string $pre = '', bool $refused = false ): string {
		$p = self::list_of( self::MARK_SENT );
		$e = self::mark_entry( $doc_id );
		if ( null === $e ) {
			return 'later';
		}
		unset( $p[ $doc_id ] );
		$e = self::mark_tried( $e, $sent, $pre, $refused );
		if ( $e['tries'] < self::MARK_TRIES ) {
			$p[ $doc_id ] = self::rest( $e );
			update_option( self::MARK_SENT, $p, false );
			return 'later';
		}
		update_option( self::MARK_SENT, $p, false );
		if ( (int) ( $e['refused'] ?? 0 ) >= self::MARK_TRIES ) {
			self::admin_note( 'not_marked_sent', $num, (string) $e['fb_id'], self::refused_words( (int) $e['refused'] ), $doc_id );
			return 'dropped';
		}
		self::left_draft( (string) $e['fb_id'], $num, 'unclear', (string) ( $e['want'] ?? '' ), $e );
		self::admin_note( 'not_marked_sent', $num, (string) $e['fb_id'], self::unclear_words( ! empty( $e['unsure'] ) ), $doc_id );
		return 'left_draft';
	}

	/** One more try written on an entry (of any of the lists). */
	private static function mark_tried( array $e, bool $sent, string $pre, bool $refused ): array {
		$e['tries'] = (int) ( $e['tries'] ?? 0 ) + 1;
		if ( $sent ) {
			$e['unsure'] = true;
			if ( ! isset( $e['pre'] ) && '' !== self::ymd( $pre ) ) {
				$e['pre'] = $pre;
			}
		}
		if ( $refused ) {
			$e['refused'] = (int) ( $e['refused'] ?? 0 ) + 1;
		}
		return $e;
	}

	/* ─────────────────────────── one invoice, asked and marked ─────────────────────────── */

	private static function pays_waiting( array $g ): bool {
		foreach ( (array) ( $g['result']['pays'] ?? array() ) as $p ) {
			if ( is_array( $p ) && 0 === (int) ( $p['void'] ?? 0 ) && 'done' !== (string) ( $p['fb_state'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	private static function was_emailed( array $doc ): bool {
		return 'emailed' === (string) ( $doc['status'] ?? '' ) || '' !== (string) ( $doc['emailed_at'] ?? '' );
	}

	/** The invoice's balance, or null when there is no time left to ask and still mark it. */
	private static function balance_of( ZEST_Desk_Billing $billing, string $fid ): ?array {
		$t = self::t_for( 1 );
		return ! self::write_ok() || $t < 2 ? null : $billing->with_timeout( (int) min( $t, 5.0 ), static function ( $b ) use ( $fid ) {
			return $b->invoice_balance( $fid );
		} );
	}

	/** Its late reminders, or null when there is no time left to ask and still mark it. */
	private static function reminders_of( ZEST_Desk_Billing $billing, string $fid ): ?array {
		$t = self::t_for( 1 );
		return ! self::write_ok() || $t < 2 ? null : $billing->with_timeout( (int) min( $t, 5.0 ), static function ( $b ) use ( $fid ) {
			return $b->invoice_reminders( $fid );
		} );
	}

	private static function mark_sent( ZEST_Desk_Billing $billing, string $fid ): array {
		return $billing->with_timeout( self::REQ_S, static function ( $b ) use ( $fid ) {
			return $b->mark_sent( $fid );
		} );
	}

	private static function reminder_words( array $rem ): string {
		return self::words( array( 'enabled' => 'REMINDERS', 'empty' => 'REMINDERS_NONE' )[ (string) ( $rem['why'] ?? '' ) ] ?? 'REMINDERS_UNSURE' );
	}

	private static function unclear_words( bool $sent ): string {
		return $sent
			/* translators: %d: how many tries */
			? sprintf( __( 'The billing system gave no clear answer about this invoice after %d tries. Its last mark may have been taken, so it may already show as sent; if not, it stays a draft, so nobody is emailed.', 'zorderz' ), self::MARK_TRIES )
			/* translators: %d: how many tries */
			: sprintf( __( 'The billing system gave no clear answer about this invoice after %d tries, so it was not marked sent; it stays a draft, so nobody is emailed. It is marked sent once the billing system shows it paid in full.', 'zorderz' ), self::MARK_TRIES );
	}

	private static function refused_words( int $times ): string {
		/* translators: %d: how many times */
		return sprintf( __( 'The billing system refused to mark this invoice sent %d times, so the app sends nothing more for it; it stays a draft and nobody is emailed.', 'zorderz' ), $times );
	}

	/** The store no longer has this invoice as that one: it is not the desk's to mark. */
	private static function mark_not_ours( array $g, string $fid, string $doc_id, string $num ): void {
		$doc = is_array( $g['result']['doc'] ?? null ) ? $g['result']['doc'] : array();
		if ( empty( $g['ok'] ) ) {
			/* translators: %s: an invoice's id in the billing system */
			$words = __( 'This invoice is no longer in the desk\'s storage, so invoice %s in the billing system was not marked sent.', 'zorderz' );
		} elseif ( 'void' === (string) ( $doc['status'] ?? '' ) ) {
			/* translators: %s: an invoice's id in the billing system */
			$words = __( 'This invoice was voided on the desk, so invoice %s in the billing system was not marked sent.', 'zorderz' );
		} else {
			/* translators: %s: an invoice's id in the billing system */
			$words = __( 'The desk\'s storage shows this invoice done another way, not as invoice %s in the billing system, so that one was not marked sent.', 'zorderz' );
		}
		self::admin_note( 'not_marked_sent', '' !== $num ? $num : (string) ( $doc['number'] ?? '' ), $fid, sprintf( $words, $fid ), $doc_id );
	}

	/** Whether the mark landed cannot be told, even after one more: nothing more is sent, and a person looks at its date. */
	private static function mark_gave_up( string $fid, string $num, string $date, string $doc_id = '' ): void {
		self::date_check( 'invoice', $num, $fid, $date, $date, 'mark_unclear' );
		self::admin_note( 'mark_unclear', $num, $fid, __( 'The billing system shows this invoice paid, and whether the app\'s mark as sent was taken could not be told, even after one more mark. It may already show as sent. Nothing more is sent for it, and nobody was emailed. It is on Dates to check.', 'zorderz' ), $doc_id );
	}

	/* ─────────────────────────── the drafts that were left ─────────────────────────── */

	/** @param array $was The entry it had on another list, whose unclear or refused marks go with it. */
	private static function left_draft( string $fid, string $num, string $why, string $want = '', array $was = array() ): void {
		if ( '' === self::bill_id( $fid ) ) {
			return;
		}
		$own   = in_array( $why, self::PAID_ONLY, true ) ? self::PAID_WATCH : self::LEFT_DRAFTS;
		$other = self::PAID_WATCH === $own ? self::LEFT_DRAFTS : self::PAID_WATCH;
		$prev  = self::list_of( $other )[ $fid ] ?? null;
		self::unlist( $other, $fid );
		$p = self::list_of( $own );
		$e = is_array( $p[ $fid ] ?? null ) ? $p[ $fid ] : array( 'number' => $num, 'tries' => 0 ) + ( isset( $prev['want'] ) ? array( 'want' => $prev['want'] ) : array() );
		$e['why'] = $why;
		if ( '' !== self::ymd( $want ) ) {
			$e['want'] = $want;
		}
		foreach ( array( 'unsure', 'pre', 'last_try' ) as $k ) {
			if ( ! empty( $was[ $k ] ) ) {
				$e[ $k ] = $was[ $k ];
			}
		}
		if ( ! empty( $was['refused'] ) ) {
			$e['refused'] = max( (int) ( $e['refused'] ?? 0 ), (int) $was['refused'] );
		}
		$p[ $fid ] = $e;
		while ( count( $p ) > self::DRAFTS_CAP ) {
			$k = (string) array_key_first( $p );
			$x = (array) $p[ $k ];
			unset( $p[ $k ] );
			/* translators: %d: how many invoices */
			self::admin_note( 'left_draft', (string) ( $x['number'] ?? '' ), $k, sprintf( __( 'Dropped from the drafts the app looks at again (it keeps %d); it stays a draft.', 'zorderz' ), self::DRAFTS_CAP ) );
		}
		update_option( $own, $p, false );
	}

	/** Every draft that was left: billing invoice id => its entry. */
	public static function left_drafts(): array {
		return self::list_of( self::LEFT_DRAFTS ) + self::list_of( self::PAID_WATCH );
	}

	/** Looks at the drafts that were left again: PENDING_WRITES of them in a run. How many were marked. */
	private static function drafts_pass( ZEST_Desk_Billing $billing ): int {
		$owing = self::owing_sent();
		$left  = self::list_of( self::LEFT_DRAFTS );
		$paid  = self::list_of( self::PAID_WATCH );
		$was   = $left + $paid;
		$p     = $was;
		$n     = 0;
		$done  = 0;
		foreach ( $was as $fid => $e ) {
			$fid  = (string) $fid;
			$e    = is_array( $e ) ? $e : array();
			$only = ! in_array( (string) ( $e['why'] ?? '' ), array( 'owing_off', 'reminders_on' ), true );   // only a full payment changes anything
			if ( $only ? self::resting( $e ) : ! $owing ) {
				continue;
			}
			if ( $n >= self::PENDING_WRITES || ! self::still_on() || ! self::write_ok() || self::t_for( 1 ) < 2 ) {
				break;
			}
			$n++;
			$r = self::draft_one( $billing, $fid, $e, $only );
			if ( 'stop' === $r ) {
				if ( is_array( $was[ $fid ] ) && $e !== $was[ $fid ] ) {
					$p[ $fid ] = $e;
				}
				break;
			}
			unset( $p[ $fid ] );
			if ( 'keep' === $r ) {
				$p[ $fid ] = $e;
			}
			$done += 'marked' === $r ? 1 : 0;
		}
		if ( $p !== $was ) {
			$to_paid = array_filter( $p, static function ( $k ) use ( $left, $paid ) {
				return isset( $paid[ $k ] ) && ! isset( $left[ $k ] );
			}, ARRAY_FILTER_USE_KEY );
			$to_left = array_diff_key( $p, $to_paid );
			if ( $to_left !== $left ) {
				update_option( self::LEFT_DRAFTS, $to_left, false );
			}
			if ( $to_paid !== $paid ) {
				update_option( self::PAID_WATCH, $to_paid, false );
			}
		}
		return $done;
	}

	/** One draft that was left: marked | keep ($e as it is now) | gone (off the list) | stop (the billing system is not reached). */
	private static function draft_one( ZEST_Desk_Billing $billing, string $fid, array &$e, bool $only ): string {
		$num = (string) ( $e['number'] ?? '' );
		$bal = self::balance_of( $billing, $fid );
		if ( null === $bal || ( 'ok' !== $bal['state'] && ZEST_Desk_Billing::OUTCOME_NOT_SENT === $billing->last_outcome() ) ) {
			return 'stop';
		}
		if ( 'ok' !== $bal['state'] ) {
			return self::draft_again( $fid, $e, $only, 'unclear' );
		}
		if ( ! empty( $e['unsure'] ) ) {
			$knew = self::ymd( $e['pre'] ?? '' );
			$knew = '' !== $knew ? $knew : self::ymd( $e['want'] ?? '' );
			if ( false === $bal['draft'] ) {
				self::settle_date( $billing, 'invoice', $fid, $num, false, $knew, $bal['date'], '', 'unclear_write' );
				return 'marked';
			}
			if ( null === $bal['draft'] ) {
				self::settle_date( $billing, 'invoice', $fid, $num, false, $knew, $bal['date'], '', 'cannot_tell' );
				$e['last_try'] = true;
			}
			unset( $e['unsure'], $e['pre'] );
		}
		if ( $bal['outstanding'] > 0 ) {
			if ( $only ) {
				$e = self::rest( $e );
				return 'keep';
			}
			$rem = self::reminders_of( $billing, $fid );
			if ( null === $rem || ( 'unknown' === $rem['state'] && ZEST_Desk_Billing::OUTCOME_NOT_SENT === $billing->last_outcome() ) ) {
				return 'stop';
			}
			if ( 'off' !== $rem['state'] ) {
				return self::draft_again( $fid, $e, $only, 'unknown' === $rem['state'] ? 'unclear' : 'reminders_on' );
			}
		}
		if ( ! self::write_ok() ) {
			return 'stop';
		}
		$mk = self::mark_sent( $billing, $fid );
		if ( ! empty( $mk['ok'] ) ) {
			self::settle_date( $billing, 'invoice', $fid, $num, true, $bal['date'], $mk['doc']['date'], (string) ( $e['want'] ?? '' ), 'no_read_before' );
			return 'marked';
		}
		$o = $billing->last_outcome();
		if ( ZEST_Desk_Billing::OUTCOME_NOT_SENT === $o ) {
			return 'stop';
		}
		if ( ! empty( $e['last_try'] ) ) {
			self::mark_gave_up( $fid, $num, $bal['date'] );
			return 'gone';
		}
		if ( ZEST_Desk_Billing::OUTCOME_REFUSED === $o ) {
			$e['refused'] = (int) ( $e['refused'] ?? 0 ) + 1;
			if ( $e['refused'] >= self::DRAFT_TRIES ) {
				self::admin_note( 'not_marked_sent', $num, $fid, self::refused_words( $e['refused'] ) );
				return 'gone';
			}
		} else {
			$e['unsure'] = true;
			if ( '' !== $bal['date'] ) {
				$e['pre'] = $bal['date'];
			}
		}
		return self::draft_again( $fid, $e, $only, 'unclear' );
	}

	/** Looked at again later; one that may be marked though owing only DRAFT_TRIES times. */
	private static function draft_again( string $fid, array &$e, bool $only, string $why ): string {
		if ( $only ) {
			$e = self::rest( $e );
			return 'keep';
		}
		$e['tries'] = (int) ( $e['tries'] ?? 0 ) + 1;
		if ( $e['tries'] < self::DRAFT_TRIES ) {
			return 'keep';
		}
		$num = (string) ( $e['number'] ?? '' );
		if ( 'reminders_on' === $why ) {
			self::admin_note( 'reminders_on', $num, $fid, self::still_on_words() );
		} else {
			/* translators: %d: how many times */
			self::admin_note( 'left_draft', $num, $fid, sprintf( __( 'The billing system gave no clear answer about this invoice after %d more looks; it stays a draft so nobody is emailed.', 'zorderz' ), self::DRAFT_TRIES ) );
		}
		return 'gone';
	}

	private static function still_on_words(): string {
		/* translators: %d: how many times */
		return sprintf( __( 'The billing system still has late reminders on for this invoice after %d more looks; it stays a draft so nobody is emailed.', 'zorderz' ), self::DRAFT_TRIES );
	}

	/* ─────────────────────────── older draft invoices of the billing system's own ─────────────────────────── */

	/** That list, read past the cache: the desk's screens add to it at any time. */
	private static function old_marks(): array {
		self::fresh_option( self::OLD_MARKS );
		return self::list_of( self::OLD_MARKS );
	}

	/** One change to it under its own lock, on the stored list. $f( list ) answers [ the list to keep or null, its answer ]. */
	private static function old_marks_change( callable $f ) {
		return self::locked( self::OLD_MARKS_LOCK, static function () use ( $f ) {
			list( $p, $answer ) = $f( self::old_marks() );
			if ( is_array( $p ) ) {
				update_option( self::OLD_MARKS, $p, false );
			}
			return $answer;
		} );
	}

	/**
	 * An older draft invoice was emailed ($emailed) or paid on from the desk: it is to be marked sent. true when it was not on
	 * the list yet.
	 */
	public static function old_mark_add( string $doc_id, string $fb_id, string $number, bool $emailed ): bool {
		if ( 1 !== preg_match( self::DOC_ID, $doc_id ) || '' === self::bill_id( $fb_id ) ) {
			return false;
		}
		$dropped = array();
		$added   = (bool) self::old_marks_change( static function ( array $p ) use ( $doc_id, $fb_id, $number, $emailed, &$dropped ) {
			if ( isset( $p[ $doc_id ] ) ) {
				$e = is_array( $p[ $doc_id ] ) ? $p[ $doc_id ] : array();
				if ( ! $emailed || ! empty( $e['emailed'] ) || ! empty( $e['done'] ) ) {
					return array( null, false );
				}
				$e['emailed'] = true;
				if ( 'not_emailed' === (string) ( $e['why'] ?? '' ) ) {
					unset( $e['why'], $e['gap'], $e['next'] );   // the one reason it waited for is gone
				}
				$p[ $doc_id ] = $e;
				return array( $p, false );
			}
			$p[ $doc_id ] = array( 'fb_id' => $fb_id, 'number' => (string) preg_replace( '/[^0-9A-Za-z_-]/', '', substr( $number, 0, 40 ) ), 'at' => self::now(), 'emailed' => $emailed, 'tries' => 0 );
			while ( count( $p ) > self::OLD_MARKS_MAX ) {
				$finished = array_keys( array_filter( $p, static function ( $x ) {
					return ! empty( $x['done'] );
				} ) );
				$k        = $finished ? $finished[0] : array_key_first( $p );
				if ( ! $finished ) {
					$dropped[ $k ] = $p[ $k ];
				}
				unset( $p[ $k ] );
			}
			return array( $p, true );
		} );
		foreach ( $dropped as $k => $e ) {
			/* translators: %d: how many invoices */
			self::admin_note( 'not_marked_sent', (string) ( $e['number'] ?? '' ), (string) ( $e['fb_id'] ?? '' ), sprintf( __( 'Dropped from the waiting list (the list holds at most %d); this older draft invoice was not marked sent, so it stays a draft and nobody is emailed.', 'zorderz' ), self::OLD_MARKS_MAX ), (string) $k );
		}
		return $added;
	}

	/** For the desk's screens: desk document id => 'marked' (it reads as sent) or 'draft' (it stays one for now). */
	public static function old_marks_view(): array {
		$out = array();
		foreach ( self::old_marks() as $k => $e ) {
			$done = is_array( $e ) ? (string) ( $e['done'] ?? '' ) : 'none';
			$why  = is_array( $e ) ? (string) ( $e['why'] ?? '' ) : '';
			if ( in_array( $done, array( 'marked', 'sent_already' ), true ) ) {
				$out[ (string) $k ] = 'marked';
			} elseif ( ( '' === $done && '' !== $why && ! ( 'unclear' === $why && ! empty( $e['unsure'] ) ) )
				|| ( 'dropped' === $done && in_array( (string) ( $e['dropped_for'] ?? '' ), array( 'reminders_on', 'waited' ), true ) ) ) {
				$out[ (string) $k ] = 'draft';
			}
		}
		return $out;
	}

	/** Values of one entry changed; null takes one off. */
	private static function old_mark_set( string $doc_id, array $set ): void {
		self::old_marks_change( static function ( array $p ) use ( $doc_id, $set ) {
			if ( ! is_array( $p[ $doc_id ] ?? null ) ) {
				return array( null, null );
			}
			$p[ $doc_id ] = array_filter( array_merge( $p[ $doc_id ], $set ), static function ( $v ) {
				return null !== $v;
			} );
			return array( $p, null );
		} );
	}

	/** It is finished: marked | sent_already | dropped (and what for). It stays on the list, so it is not added again. */
	private static function old_mark_finish( string $doc_id, string $done, ?string $for = null ): void {
		self::old_mark_set( $doc_id, array( 'done' => $done, 'done_at' => self::now(), 'next' => null, 'gap' => null, 'dropped_for' => $for ) );
	}

	/** It stays a draft for this reason, looked at again later (owing_off: as soon as the business says so). */
	private static function old_mark_left( string $doc_id, string $why, array $more = array() ): void {
		$e = self::old_marks()[ $doc_id ] ?? null;
		if ( is_array( $e ) ) {
			$r = 'owing_off' === $why ? array( 'gap' => null, 'next' => null ) : self::rest( $e );
			self::old_mark_set( $doc_id, array( 'why' => $why, 'gap' => $r['gap'], 'next' => $r['next'] ) + $more );
		}
	}

	private static function old_mark_waits( string $doc_id, string $num ): string {
		$e = self::old_marks()[ $doc_id ] ?? null;
		if ( ! is_array( $e ) ) {
			return 'later';
		}
		if ( self::now() - (float) ( $e['at'] ?? self::now() ) > self::WAIT_DROP_S ) {
			self::old_mark_finish( $doc_id, 'dropped', 'waited' );
			self::admin_note( 'not_marked_sent', $num, (string) ( $e['fb_id'] ?? '' ), self::words( 'MARK_WAITED' ), $doc_id );
			return 'dropped';
		}
		$r = self::rest( $e );
		self::old_mark_set( $doc_id, array( 'gap' => $r['gap'], 'next' => $r['next'] ) );
		return 'later';
	}

	private static function old_mark_again( string $doc_id, string $num, bool $sent = false, string $pre = '', bool $refused = false ): string {
		$e = self::old_marks()[ $doc_id ] ?? null;
		if ( ! is_array( $e ) ) {
			return 'later';
		}
		$e   = self::mark_tried( $e, $sent, $pre, $refused );
		$set = array_intersect_key( $e, array_flip( array( 'tries', 'unsure', 'pre', 'refused' ) ) );
		if ( $e['tries'] < self::MARK_TRIES ) {
			$r = self::rest( $e );
			self::old_mark_set( $doc_id, $set + array( 'gap' => $r['gap'], 'next' => $r['next'] ) );
			return 'later';
		}
		self::old_mark_set( $doc_id, $set );
		if ( (int) ( $e['refused'] ?? 0 ) >= self::MARK_TRIES ) {
			self::old_mark_finish( $doc_id, 'dropped', 'refused' );
			self::admin_note( 'not_marked_sent', $num, (string) ( $e['fb_id'] ?? '' ), self::refused_words( (int) $e['refused'] ), $doc_id );
			return 'dropped';
		}
		self::old_mark_left( $doc_id, 'unclear' );
		self::admin_note( 'not_marked_sent', $num, (string) ( $e['fb_id'] ?? '' ), self::unclear_words( ! empty( $e['unsure'] ) ), $doc_id );
		return 'left_draft';
	}

	/** OLD_MARKS_PER_RUN of them in a run. */
	private static function old_marks_pass( ZEST_Desk_Billing $billing ): array {
		$out   = array( 'marked' => 0, 'left_draft' => 0 );
		$owing = self::owing_sent();
		$n     = 0;
		foreach ( self::old_marks() as $doc_id => $e ) {
			if ( ! self::write_ok() || ! self::still_on() || self::$write_stop ) {
				break;
			}
			$doc_id = (string) $doc_id;
			if ( ! is_array( $e ) || ! empty( $e['done'] ) || isset( self::$seen[ 'oldmark:' . $doc_id ] ) || self::resting( $e ) ) {
				continue;
			}
			if ( ! $owing && in_array( (string) ( $e['why'] ?? '' ), array( 'owing_off', 'reminders_on' ), true ) ) {
				continue;
			}
			if ( ++$n > self::OLD_MARKS_PER_RUN ) {
				break;
			}
			$r = self::old_mark_one( $billing, $doc_id );
			if ( isset( $out[ $r ] ) ) {
				$out[ $r ]++;
			}
		}
		return $out;
	}

	/** One older draft invoice: marked | left_draft | later | dropped. Its date is never written, only told. */
	private static function old_mark_one( ZEST_Desk_Billing $billing, string $doc_id ): string {
		self::$seen[ 'oldmark:' . $doc_id ] = true;
		$e   = self::old_marks()[ $doc_id ] ?? null;
		$old = self::part( 'old' );
		if ( ! is_array( $e ) || '' === $old || ! self::store_ok() ) {
			return 'later';
		}
		$fid = self::bill_id( $e['fb_id'] ?? '' );
		$why = (string) ( $e['why'] ?? '' );
		$g   = self::gate( 'doc.get', array( 'id' => $doc_id ) );
		$st  = self::state_in( $g, $fid );
		$doc = is_array( $g['result']['doc'] ?? null ) ? $g['result']['doc'] : array();
		$num = (string) ( $doc['number'] ?? ( $e['number'] ?? '' ) );
		if ( 'stop' === $st ) {
			return 'later';
		}
		$body = ! empty( $g['ok'] ) ? self::unseal( $g['result']['body'] ?? '' ) : null;
		$is   = is_array( $body ) ? $old::old_of_body( $body ) : null;
		$ours = null !== $is && 'invoice' === (string) $is['kind'] && (string) $is['id'] === $fid && 'invoice' === (string) ( $doc['kind'] ?? '' ) && $old::is_linked_number( (string) ( $doc['number'] ?? '' ) );
		if ( 'gone' === $st || ( ! empty( $g['ok'] ) && ! $ours ) ) {
			self::old_mark_finish( $doc_id, 'dropped', 'gone' );
			self::mark_not_ours( $g, $fid, $doc_id, $num );
			return 'dropped';
		}
		if ( 'done' !== $st || self::pays_waiting( $g ) ) {
			return self::old_mark_waits( $doc_id, $num );
		}
		$bal = self::balance_of( $billing, $fid );
		if ( null === $bal ) {
			return 'later';
		}
		if ( 'ok' !== $bal['state'] ) {
			return ZEST_Desk_Billing::OUTCOME_NOT_SENT === $billing->last_outcome() ? 'later' : self::old_mark_again( $doc_id, $num );
		}
		if ( $bal['gone'] ) {
			self::old_mark_finish( $doc_id, 'dropped', 'deleted' );
			self::log( 'invoice ' . $fid . ' (' . $num . ') is deleted in the billing system; nothing written.' );
			return 'dropped';
		}
		$last = ! empty( $e['last_try'] );
		if ( ! empty( $e['unsure'] ) ) {
			$knew = self::ymd( $e['pre'] ?? '' );
			if ( false === $bal['draft'] ) {
				self::old_mark_finish( $doc_id, 'marked' );
				self::settle_date( $billing, 'invoice', $fid, $num, false, $knew, $bal['date'], '', 'unclear_write', true );
				return 'marked';
			}
			if ( null === $bal['draft'] ) {
				self::settle_date( $billing, 'invoice', $fid, $num, false, $knew, $bal['date'], '', 'cannot_tell', true );
				$last = true;
			}
			self::old_mark_set( $doc_id, array( 'unsure' => null, 'pre' => null, 'last_try' => $last ? true : null ) );
		} elseif ( false === $bal['draft'] ) {
			self::old_mark_finish( $doc_id, 'sent_already' );
			self::log( 'invoice ' . $fid . ' (' . $num . ') is no longer a draft in the billing system; nothing written.' );
			return 'dropped';
		} elseif ( null === $bal['draft'] && ! $last ) {
			$last = true;   // a payment hides whether it was ever sent: one mark, and no more
			self::old_mark_set( $doc_id, array( 'last_try' => true ) );
		}
		$emailed = self::was_emailed( $doc );
		if ( $emailed && 'not_emailed' === $why ) {
			$why = '';
			self::old_mark_set( $doc_id, array( 'why' => null, 'gap' => null, 'next' => null ) );
		}
		if ( $bal['outstanding'] > 0 ) {
			if ( ! $emailed || in_array( $why, self::PAID_ONLY, true ) ) {
				self::old_mark_left( $doc_id, $emailed ? $why : 'not_emailed' );
				if ( ! $emailed && 'not_emailed' !== $why ) {
					self::admin_note( 'not_emailed', $num, $fid, self::words( 'NOT_EMAILED' ), $doc_id );
				}
				return 'left_draft';
			}
			if ( ! self::owing_sent() ) {
				self::old_mark_left( $doc_id, 'owing_off' );
				self::log( 'invoice ' . $fid . ' (' . $num . ') still has a balance; left a draft, so no late reminder goes out.' );
				return 'left_draft';
			}
			$rem = self::reminders_of( $billing, $fid );
			if ( null === $rem ) {
				return 'later';
			}
			if ( 'unknown' === $rem['state'] ) {
				return ZEST_Desk_Billing::OUTCOME_NOT_SENT === $billing->last_outcome() ? 'later' : self::old_mark_again( $doc_id, $num );
			}
			if ( 'off' !== $rem['state'] ) {
				$looks = (int) ( $e['looks'] ?? 0 ) + 1;
				if ( 'reminders_on' === $why && $looks >= self::DRAFT_TRIES ) {
					self::old_mark_finish( $doc_id, 'dropped', 'reminders_on' );
					self::admin_note( 'reminders_on', $num, $fid, self::still_on_words() );
					return 'dropped';
				}
				self::old_mark_left( $doc_id, 'reminders_on', array( 'looks' => $looks ) );
				if ( 'reminders_on' !== $why ) {
					self::admin_note( 'reminders_on', $num, $fid, self::reminder_words( $rem ) );
				}
				return 'left_draft';
			}
		}
		if ( ! self::write_ok() ) {
			return 'later';
		}
		$mk = self::mark_sent( $billing, $fid );
		if ( ! empty( $mk['ok'] ) ) {
			self::old_mark_finish( $doc_id, 'marked' );
			self::settle_date( $billing, 'invoice', $fid, $num, true, $bal['date'], $mk['doc']['date'], '', 'no_read_before', true );
			self::log( 'invoice ' . $fid . ' (' . $num . ') marked sent (no email).' );
			return 'marked';
		}
		$o = $billing->last_outcome();
		if ( ZEST_Desk_Billing::OUTCOME_NOT_SENT === $o ) {
			return 'later';
		}
		if ( $last ) {
			self::old_mark_finish( $doc_id, 'dropped', 'gave_up' );
			self::mark_gave_up( $fid, $num, $bal['date'], $doc_id );
			return 'dropped';
		}
		return self::old_mark_again( $doc_id, $num, ZEST_Desk_Billing::OUTCOME_REFUSED !== $o, $bal['date'], ZEST_Desk_Billing::OUTCOME_REFUSED === $o );
	}
}
