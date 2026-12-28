<?php
/**
 * ZEST_Desk_Catchup_Pays - one desk payment recorded on its invoice in the billing system. Its customer is told nothing.
 *
 * Its note there carries the payment's own id, which is how a second try finds it. Unless the invoice was made by this very
 * run, the invoice's payments are read first: this payment already there is recorded, not made again; one of the same
 * amount that the desk did not record may be the same money entered by hand, so a person looks. Never more than the invoice
 * still owes.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_Desk_Catchup_Pays {

	/**
	 * One payment: { to done | back | check | skipped, stop, found? }.
	 *
	 * @param array      $p     The payment as the store has it, with doc_fb_id and doc_number.
	 * @param bool       $fresh Its invoice was made by this very claim: nothing can be on it yet.
	 * @param array|null $done  The billing ids of the invoice's other desk payments, when the caller has them.
	 */
	private static function one_pay( ZEST_Desk_Billing $billing, array $p, bool $fresh = false, ?array $done = null ): array {
		self::$twins = 1 <= preg_match_all( '/(?:\A|\s)twin=(' . self::BILL_ID . ')(?=\s|\z)/', (string) ( $p['fb_note'] ?? '' ), $m ) ? array_values( array_unique( $m[1] ) ) : array();
		$id          = (string) ( $p['id'] ?? '' );
		if ( '' === $id ) {
			return array( 'to' => 'skipped', 'stop' => '' );
		}
		$c = self::gate( 'fb.claim', array( 'kind' => 'pay', 'id' => $id ) );
		if ( empty( $c['ok'] ) || empty( $c['result']['claimed'] ) ) {
			return array( 'to' => 'skipped', 'stop' => empty( $c['ok'] ) ? 'store_unreachable' : '' );
		}
		$tries  = (int) ( $c['result']['tries'] ?? 0 );
		$ref    = 'payment ' . $id;
		$inv    = (string) ( $p['doc_fb_id'] ?? '' );
		$cents  = (int) ( $p['amount_cents'] ?? 0 );
		$date   = self::ymd( $p['paid_on'] ?? '' );
		$method = (string) ( $p['method'] ?? '' );
		$way    = self::pay_way( $method );
		$back   = static function ( string $code, string $words, string $stop ) use ( $id, $ref, $tries ): array {
			return self::back( 'pay', $id, $ref, $tries, $code, $words, $stop );
		};
		$check  = static function ( string $note, string $stop = '' ) use ( $id, $ref, $tries ): array {
			return self::move( 'check', 'pay', $id, $ref, $tries, $note, $stop );
		};

		$by_hand = 'manual' === $inv;
		if ( $by_hand ) {
			// Its invoice was entered in the billing system by a person: which one is it?
			$r = self::invoice_by_hand( $billing, $p );
			if ( 'out_of_time' === $r['state'] ) {
				return $back( 'out_of_time', self::words( 'OUT_OF_TIME' ), 'budget' );
			}
			if ( 'failed' === $r['state'] ) {
				return $back( 'lookup_failed', __( 'the billing system could not say which invoice the hand-entered number is; nothing was sent.', 'zorderz' ), 'billing_down' );
			}
			if ( 'found' !== $r['state'] ) {
				return $check( 'manual_invoice_unclear: ' . ( '' !== $r['number']
					/* translators: %s: an invoice number a person typed */
					? sprintf( __( 'the invoice entered by hand (#%s) is not plainly this one; nothing was sent. Record this payment by hand, then press Entered by hand.', 'zorderz' ), $r['number'] )
					: __( 'the invoice entered by hand is not plainly this one; nothing was sent. Record this payment by hand, then press Entered by hand.', 'zorderz' ) ) );
			}
			$inv = $r['id'];
		}
		$inv = self::bill_id( $inv );
		if ( '' === $inv || $cents <= 0 || '' === $way['billing'] || '' === $date ) {
			return $check( 'not_sendable: ' . __( 'this payment cannot be sent as it is (its invoice, amount, date or method); nothing was sent.', 'zorderz' ) );
		}
		$sealed = self::unseal( $p['sealed'] ?? '' );
		if ( ! is_array( $sealed ) ) {
			return $back( 'cannot_unlock', __( 'the app could not unlock this payment; nothing was sent.', 'zorderz' ), 'unseal_failed' );
		}
		$number = (string) ( $p['doc_number'] ?? '' );
		if ( '' === $number ) {
			$g      = self::gate( 'doc.get', array( 'id' => (string) ( $p['doc_id'] ?? '' ) ) );
			$number = (string) ( $g['result']['doc']['number'] ?? '' );
		}
		$marker = self::PAY_MARK . $id;
		$note   = self::pay_note( $marker, $number, $way['number'] ? (string) ( $sealed['check_no'] ?? '' ) : '' );

		$kept   = self::record_of( $id );
		$looked = ! array_key_exists( 'fb_checked', $p ) || 0 !== (int) $p['fb_checked'];
		if ( 'unreadable' === ( $kept['state'] ?? '' ) ) {
			return $back( 'no_record', self::words( 'NO_RECORD' ), 'no_record' );
		}
		if ( null !== $kept && 'made' !== $kept['state'] && ! $looked && ! self::is_unsure( $id ) ) {
			return $check( 'tried_before: ' . __( 'this site has sent this payment before and never learned whether it was recorded; nothing was sent now. Send again first checks whether it is already there.', 'zorderz' ) );
		}
		if ( ! $fresh || $tries > 1 || $by_hand || null !== $kept ) {
			$r = self::pay_look_first( $billing, $p, $inv, $marker, $cents, $date, $number, $done, $kept, $looked, $back, $check, $id, $ref, $tries );
			if ( null !== $r ) {
				return $r;
			}
		}

		$bal = self::balance_of( $billing, $inv );
		if ( null === $bal ) {
			return $back( 'out_of_time', self::words( 'OUT_OF_TIME' ), 'budget' );
		}
		if ( 'ok' !== $bal['state'] ) {
			return $billing->last_not_found()
				? $check( 'invoice_gone: ' . self::words( 'GONE' ) )
				: $back( 'lookup_failed', __( 'the billing system did not say what is owing on the invoice; nothing was sent.', 'zorderz' ), 'billing_down' );
		}
		if ( $bal['gone'] ) {
			return $check( 'invoice_gone: ' . self::words( 'GONE' ) );
		}
		if ( $cents > $bal['outstanding'] ) {
			return $check( 'over_outstanding: ' . __( 'the payment is more than the billing system shows owing on the invoice (it may already be recorded); nothing was sent.', 'zorderz' ) );
		}
		if ( ! self::write_ok() ) {
			return $back( 'out_of_time', self::words( 'OUT_OF_TIME' ), 'budget' );
		}
		if ( ! self::record_sending( $id, 'pay', $number ) ) {
			return $back( 'no_record', self::words( 'NO_RECORD' ), 'no_record' );
		}
		$amount = number_format( $cents / 100, 2, '.', '' );
		$type   = $way['billing'];
		$made   = $billing->with_timeout( self::REQ_S, static function ( $b ) use ( $inv, $amount, $date, $type, $note ) {
			return $b->create_payment( $inv, $amount, $date, $type, $note );
		} );
		if ( null !== $made ) {
			self::record_made( $id, 'pay', $number, $made, '' );
			self::wrote_clean();
			return self::done_pay( $id, $ref, $tries, (string) $made['id'], false );
		}
		$o = $billing->last_outcome();
		if ( ZEST_Desk_Billing::OUTCOME_NOT_SENT === $o ) {
			self::record_drop( $id );
			return $back( 'not_sent', self::words( 'NOT_REACHED' ), 'billing_down' );
		}
		if ( ZEST_Desk_Billing::OUTCOME_REFUSED === $o ) {
			self::record_drop( $id );
			$said = $billing->last_refusal_note();
			if ( self::refused_again( $billing ) ) {
				/* translators: %s: codes the billing system answered with */
				return self::move( 'back', 'pay', $id, $ref, $tries, 'billing_refusing: ' . sprintf( __( 'the billing system refused this payment the same way as the one before it (%s); nothing was recorded. It waits for the next run.', 'zorderz' ), $said ), 'billing_refusing' );
			}
			/* translators: %s: codes the billing system answered with */
			return $check( 'refused: ' . sprintf( __( 'the billing system refused the payment (%s).', 'zorderz' ), $said ) );
		}
		if ( self::looks_again( $id, array() ) ) {
			return self::move( 'back', 'pay', $id, $ref, $tries, 'unsure: ' . __( 'the billing system did not answer clearly; the payment may have been recorded. It is looked for again by itself.', 'zorderz' ), 'billing_down' );
		}
		return $check( 'unknown: ' . __( 'the billing system did not answer clearly; the payment may have been recorded. Send again first checks whether it is already there.', 'zorderz' ), 'billing_down' );
	}

	/** Its note in the billing system: where it came from, its marker, and the check's number. */
	private static function pay_note( string $marker, string $number, string $check_no ): string {
		$from  = '' !== $number
			/* translators: %s: a document number */
			? sprintf( __( 'Recorded on the Document desk, %s', 'zorderz' ), $number )
			: __( 'Recorded on the Document desk', 'zorderz' );
		$check_no = substr( (string) preg_replace( '/[^0-9A-Za-z\-]/', '', $check_no ), 0, 20 );
		/* translators: %s: a check number */
		return $from . ' (' . $marker . ')' . ( '' !== $check_no ? '; ' . sprintf( __( 'check %s', 'zorderz' ), $check_no ) : '' );
	}

	/** This way of paying, from the business's own list: { billing: the billing system's word ('' none), number: it takes a check number }. */
	private static function pay_way( string $method ): array {
		$desk = self::part( 'desk', 'pay_method' );
		$m    = '' !== $desk && 1 === preg_match( '/\A[a-z][a-z0-9_]{0,23}\z/', $method ) ? $desk::pay_method( $method ) : null;
		return array( 'billing' => is_array( $m ) ? trim( (string) ( $m['billing'] ?? '' ) ) : '', 'number' => is_array( $m ) && ! empty( $m['number'] ) );
	}

	/** Is this payment on the invoice already, or money that may be it? null: plainly not, so it may be recorded. */
	private static function pay_look_first( ZEST_Desk_Billing $billing, array $p, string $inv, string $marker, int $cents, string $date, string $number, ?array $done, ?array $kept, bool $looked, callable $back, callable $check, string $id, string $ref, int $tries ): ?array {
		$linked = array( 'state' => 'plain', 'since' => '', 'before' => 0 );
		if ( '' !== self::part( 'old' ) && ( '' === $number || self::is_linked_no( $number ) ) ) {
			if ( ! self::store_ok() ) {
				return $back( 'out_of_time', self::words( 'OUT_OF_TIME' ), 'budget' );
			}
			$linked = self::linked_pay( $p, $date );
			if ( 'store' === $linked['state'] ) {
				return $back( 'record_unread', __( 'the desk\'s record of this invoice could not be read; nothing was sent.', 'zorderz' ), 'store_unreachable' );
			}
			if ( 'body' === $linked['state'] ) {
				return $back( 'cannot_unlock', __( 'the app could not unlock the desk\'s record of this older invoice; nothing was sent.', 'zorderz' ), 'unseal_failed' );
			}
		}
		$t = self::t_for( 1 );
		if ( $t < 2 ) {
			return $back( 'out_of_time', self::words( 'OUT_OF_TIME' ), 'budget' );
		}
		// Never taken for this one: what a person has already seen, and the desk's other payments on the invoice.
		$others = array_merge( self::$twins, null !== $done ? $done : self::pays_done_of( (string) ( $p['doc_id'] ?? '' ), $id ) );
		$mine   = null !== $kept ? $kept['bill_id'] : '';
		$others = array_values( array_diff( $others, array( $mine ) ) );
		$have   = $billing->with_timeout( (int) $t, static function ( $b ) use ( $inv, $marker, $cents, $others, $linked, $mine ) {
			return $b->find_payment( $inv, $marker, $cents, $others, $linked['since'], $mine );
		} );
		if ( 'found' === $have['state'] ) {
			self::record_made( $id, 'pay', $number, array( 'id' => $have['id'] ), '' );
			return self::done_pay( $id, $ref, $tries, $have['id'], true );
		}
		if ( 'failed' === $have['state'] ) {
			return $billing->last_not_found()
				? $check( 'invoice_gone: ' . self::words( 'GONE' ) )
				: $back( 'lookup_failed', __( 'the billing system could not say whether this payment is already there; nothing was sent.', 'zorderz' ), 'billing_down' );
		}
		if ( 'twin' === $have['state'] ) {
			if ( '' !== self::bill_id( $have['id'] ) ) {
				self::$twins[] = $have['id'];
			}
			if ( $linked['before'] > 0 ) {
				return $check( 'maybe_entered_by_hand: ' . ( '' !== $have['date']
					/* translators: %s: a date */
					? sprintf( __( 'the invoice already has a payment of this amount, dated %s, that the app did not record; nothing was sent.', 'zorderz' ), $have['date'] )
					: __( 'the invoice already has a payment of this amount that the app did not record; nothing was sent.', 'zorderz' ) )
					/* translators: %s: an amount of money */
					. ' ' . sprintf( __( 'It had %s paid before it came onto the desk: if that payment is one of those, Send again. Press Entered by hand only for this very payment.', 'zorderz' ), self::money( $linked['before'] ) ) );
			}
			return $check( 'maybe_entered_by_hand: ' . __( 'the invoice already has a payment of this amount that the app did not record; nothing was sent. If it is this one, press Entered by hand; if not, Send again.', 'zorderz' ) );
		}
		if ( null !== $kept && 'made' === $kept['state'] && ! $looked ) {
			return $check( 'tried_before: ' . __( 'this payment was recorded before, and the billing system no longer has it; nothing was sent. Send again only if it is to be recorded once more.', 'zorderz' ) );
		}
		return null;
	}

	private static function money( int $cents ): string {
		return class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::money( $cents / 100 ) : number_format( $cents / 100, 2 );
	}

	/**
	 * The invoice a person entered in the billing system for this desk invoice, by the number they typed: taken only when it
	 * is plainly this one. It carries the desk's temporary number; or it has the desk invoice's very total and its customer.
	 * { state found | none | unknown | failed | out_of_time, id, number }.
	 */
	private static function invoice_by_hand( ZEST_Desk_Billing $billing, array $p ): array {
		$say = static function ( string $state, string $id = '', string $number = '' ): array {
			return array( 'state' => $state, 'id' => $id, 'number' => $number );
		};
		$g = self::gate( 'doc.get', array( 'id' => (string) ( $p['doc_id'] ?? '' ) ) );
		if ( empty( $g['ok'] ) || ! is_array( $g['result']['doc'] ?? null ) ) {
			return $say( 'failed' );
		}
		$doc = $g['result']['doc'];
		$no  = self::bill_no( ltrim( (string) ( $p['doc_fb_number'] ?? ( $doc['fb_number'] ?? '' ) ), '#' ) );
		if ( '' === $no ) {
			return $say( 'none' );
		}
		$t = self::t_for( 1 );
		if ( $t < 2 ) {
			return $say( 'out_of_time', '', $no );
		}
		$r = $billing->with_timeout( (int) $t, static function ( $b ) use ( $no ) {
			return $b->find_invoice( $no );
		} );
		if ( 'found' !== $r['state'] ) {
			return $say( $r['state'], '', $no );
		}
		$bill = $r['doc'];
		$temp = (string) ( $doc['number'] ?? '' );
		if ( '' !== $temp && false !== stripos( $bill['po'], $temp ) ) {
			return $say( 'found', $bill['id'], $no );
		}
		if ( '' === $bill['total'] || (int) round( (float) $bill['total'] * 100 ) !== (int) ( $doc['total_cents'] ?? -1 ) ) {
			return $say( 'unknown', '', $no );
		}
		$body = self::unseal( $g['result']['body'] ?? '' );
		$c    = self::customer( is_array( $body ) ? (array) ( $body['customer'] ?? array() ) : array() );
		$who  = self::plain_name( $c['first_name'] . ' ' . $c['last_name'] );
		if ( '' !== $who && in_array( $who, array( self::plain_name( $bill['person'] ), self::plain_name( $bill['company'] ) ), true ) ) {
			return $say( 'found', $bill['id'], $no );
		}
		if ( '' === $c['email'] ) {
			return $say( 'unknown', '', $no );
		}
		$t = self::t_for( 1 );
		if ( $t < 2 ) {
			return $say( 'out_of_time', '', $no );
		}
		$cl = $billing->with_timeout( (int) $t, static function ( $b ) use ( $c ) {
			return $b->find_client( $c['email'] );
		} );
		if ( 'unknown' === $cl['state'] ) {
			return $say( 'failed', '', $no );
		}
		return 'found' === $cl['state'] && $cl['id'] === $bill['client_id'] ? $say( 'found', $bill['id'], $no ) : $say( 'unknown', '', $no );
	}

	/** The billing ids of the payments that are done. */
	private static function pay_ids_done( array $pays ): array {
		$ids = array();
		foreach ( $pays as $q ) {
			if ( is_array( $q ) && 'done' === (string) ( $q['fb_state'] ?? '' ) && '' !== self::bill_id( $q['fb_id'] ?? '' ) ) {
				$ids[] = (string) $q['fb_id'];
			}
		}
		return $ids;
	}

	/** The same, of a document's other payments, from the store. */
	private static function pays_done_of( string $doc_id, string $but ): array {
		if ( '' === $doc_id || ! self::store_ok() ) {
			return array();
		}
		$g = self::gate( 'doc.get', array( 'id' => $doc_id ) );
		return self::pay_ids_done( array_filter( (array) ( $g['result']['pays'] ?? array() ), static function ( $q ) use ( $but ) {
			return is_array( $q ) && (string) ( $q['id'] ?? '' ) !== $but;
		} ) );
	}

	private static function done_pay( string $id, string $ref, int $tries, string $fid, bool $found ): array {
		$d = self::gate( 'fb.done', array( 'kind' => 'pay', 'id' => $id, 'tries' => $tries, 'fb_id' => $fid ) );
		self::sure_now( $id );
		if ( ! empty( $d['ok'] ) ) {
			return array( 'to' => 'done', 'stop' => '', 'found' => $found );
		}
		if ( 'bad_state' === (string) ( $d['error'] ?? '' ) ) {
			self::log( $ref . ' is another claim\'s now; left alone.' );
			return array( 'to' => 'skipped', 'stop' => '' );
		}
		self::log( $ref . ' is payment ' . $fid . ' in the billing system; the store did not record it (it will show under Check by hand).' );
		return array( 'to' => 'skipped', 'stop' => 'store_unreachable' );
	}

	/**
	 * A payment on an older invoice of the billing system's own: { state plain | linked | store | body, since, before }.
	 * since: nothing dated before it can be this payment (the day the invoice came onto the desk, or this payment's own day
	 * when that is earlier). before: what had been paid by then, in cents.
	 */
	private static function linked_pay( array $p, string $paid_on ): array {
		$say = static function ( string $state, string $since = '', int $before = 0 ): array {
			return array( 'state' => $state, 'since' => $since, 'before' => $before );
		};
		$g = self::gate( 'doc.get', array( 'id' => (string) ( $p['doc_id'] ?? '' ) ) );
		if ( empty( $g['ok'] ) || ! is_array( $g['result']['doc'] ?? null ) ) {
			return $say( 'store' );
		}
		$doc = $g['result']['doc'];
		if ( ! self::is_linked_no( (string) ( $doc['number'] ?? '' ) ) ) {
			return $say( 'plain' );
		}
		$body = self::unseal( $g['result']['body'] ?? '' );
		$is   = is_array( $body ) ? self::part( 'old' )::old_of_body( $body ) : null;
		if ( null === $is ) {
			return $say( 'body' );
		}
		$made = strtotime( (string) ( $doc['created_at'] ?? '' ) );
		$day  = false !== $made ? self::ymd( function_exists( 'wp_date' ) ? wp_date( 'Y-m-d', $made ) : gmdate( 'Y-m-d', $made ) ) : '';
		if ( '' !== $day && '' !== $paid_on && $paid_on < $day ) {
			$day = $paid_on;
		}
		return $say( 'linked', $day, max( 0, (int) ( $is['paid_before_cents'] ?? 0 ) ) );
	}
}
