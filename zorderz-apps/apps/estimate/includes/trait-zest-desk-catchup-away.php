<?php
/**
 * ZEST_Desk_Catchup_Away - the line's part for documents that stand for an estimate of Estimates (ZEST_Away): they go in as
 * Estimates wrote them, whoever they are for, with or without an email address, and nobody has to press anything.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_Desk_Catchup_Away {

	/** Does this document stand for an estimate of Estimates? */
	private static function of_estimates( array $body ): bool {
		return is_array( $body['est'] ?? null ) && (int) ( $body['est']['row'] ?? 0 ) > 0 && class_exists( 'ZEST_Away' );
	}

	/** An estimate nobody has been given yet: it goes in without a salesperson, as it would have on any day. So does a change: whose the estimate is stands there. */
	private static function nobodys( array $body ): bool {
		return self::of_estimates( $body ) && ( ! empty( $body['est']['un'] ) || self::is_change( $body ) );
	}

	/** Is this a change of an estimate the billing system has? It is never made there, only put in (ZEST_Away::put_in()). */
	private static function is_change( array $body ): bool {
		return self::of_estimates( $body ) && is_array( $body['est']['into'] ?? null );
	}

	/** A change goes into its estimate: the same one, the same number. */
	private static function one_change( ZEST_Desk_Billing $billing, string $id, string $num, int $tries, int $counted, array $row, array $body ): array {
		if ( ! self::write_ok() ) {
			return self::back( 'doc', $id, $num, $tries, 'out_of_time', self::words( 'OUT_OF_TIME' ), 'budget' );
		}
		$r = ZEST_Away::put_in( $body, 0 !== (int) ( $row['fb_checked'] ?? 0 ) );
		if ( 'back' === $r['to'] ) {
			return self::back( 'doc', $id, $num, $tries, $r['code'], $r['note'], $r['silent'] ? 'billing_down' : '', $counted );
		}
		if ( 'check' === $r['to'] ) {
			return self::move( 'check', 'doc', $id, $num, $tries, $r['code'] . ': ' . $r['note'], '' );
		}
		$fid  = (string) $body['est']['into']['id'];
		$bill = array( 'id' => $fid, 'number' => (string) ( $r['bill']['estimate_number'] ?? $body['est']['into']['num'] ), 'date' => (string) ( $r['bill']['create_date'] ?? '' ), 'status' => ZEST_FreshBooks::status_int( $r['bill'] ), 'total' => isset( $r['total'] ) ? number_format( $r['total'], 2, '.', '' ) : '' );
		$ctx  = array( 'sp' => null, 'customer' => self::customer( (array) ( $body['customer'] ?? array() ) ), 'out' => self::outgoing( $body, null, $num, array(), 'estimate' ), 'body' => array( 'issued' => $bill['date'] ) + $body, 'link' => '', 'reference' => '' );
		self::wrote_clean();
		return self::done_doc( $billing, $id, $num, $tries, 'estimate', $bill, self::bill_id( $r['bill']['customerid'] ?? '' ), true, $row, $ctx );
	}

	/** After an outage: does the billing system answer about documents too, not only at all? Nothing is taken off the line before it does. */
	private static function documents_answer( ZEST_Desk_Billing $billing ): bool {
		$t = self::t_for( 1 );
		return $t >= 2 && in_array( $billing->with_timeout( (int) $t, static function ( $b ) {
			return $b->find_by_po( 'estimate', 'DESK-E-0101-AAAA' );   // whoever has it: an answer is all that is asked for
		} )['state'], array( 'found', 'none', 'unknown' ), true );
	}

	/**
	 * The front of the line is QUEUE_LIMIT documents this run cannot take (no email, not settled yet, waiting for something), and
	 * the store gives the oldest first. The ones behind them are found by its list and read one by one, so that nobody's
	 * document is held up by somebody else's. BATCH at most. $front: the ids the queue gave.
	 */
	private static function behind( array $front ): array {
		$rows = array();
		$args = array( 'limit' => 200, 'open_only' => 1 );
		for ( $page = 0; $page < 3 && self::left() >= self::CLAIM_MIN_S; $page++ ) {
			$l = self::gate( 'doc.list', $args );
			foreach ( ! empty( $l['ok'] ) ? (array) ( $l['result']['docs'] ?? array() ) : array() as $d ) {
				$id = is_array( $d ) ? (string) ( $d['id'] ?? '' ) : '';
				if ( '' !== $id && 'waiting' === (string) ( $d['fb_state'] ?? '' ) && 'void' !== (string) ( $d['status'] ?? '' ) && ! in_array( $id, $front, true )
					&& ! isset( self::$backed[ 'doc:' . $id ] ) && ! isset( self::$backed[ 'noemail:' . $id ] ) && ! isset( self::$backed[ 'passed:' . $id ] ) ) {
					$rows[] = $d;
				}
			}
			if ( empty( $l['ok'] ) || ! is_string( $l['result']['next'] ?? null ) ) {
				break;
			}
			$args['before'] = $l['result']['next'];
		}
		usort( $rows, static function ( $a, $b ) {
			return strcmp( (string) ( $a['created_at'] ?? '' ) . (string) $a['id'], (string) ( $b['created_at'] ?? '' ) . (string) $b['id'] );
		} );
		$out = array();
		foreach ( array_slice( $rows, 0, 15 ) as $d ) {
			if ( count( $out ) >= self::BATCH || self::left() < self::CLAIM_MIN_S ) {
				break;
			}
			$g    = self::gate( 'doc.get', array( 'id' => (string) $d['id'] ) );
			$it   = array( 'doc' => is_array( $g['result']['doc'] ?? null ) ? $g['result']['doc'] : $d, 'body' => (string) ( $g['result']['body'] ?? '' ) );
			$take = ! empty( $g['ok'] ) && '' !== $it['body'] ? self::take( array( $it ) )[0] : array();
			if ( $take ) {
				$out[] = $take[0];
			} else {
				self::$backed[ 'passed:' . (string) $d['id'] ] = true;   // not again in this run
			}
		}
		return $out;
	}

	/** Was the estimate this one stands for changed since? Then it waits until it is brought up to date (ZEST_Away::follow()). */
	private static function lags_behind( array $item ): bool {
		$body = self::unseal( $item['body'] ?? '' );
		return is_array( $body ) && self::of_estimates( $body ) && ZEST_Away::holds_back( (array) ( $item['doc'] ?? array() ), $body, true );
	}

	/** The corrected details of its customer, which wait to be told there, go before a new estimate of theirs: is it that estimate's turn to wait for them (once)? */
	private static function customer_first( array $item ): bool {
		$body = class_exists( 'ZEST_Away_Client' ) && ZEST_Away_Client::any() ? self::unseal( $item['body'] ?? '' ) : null;
		if ( ! is_array( $body ) || ! self::of_estimates( $body ) || self::is_change( $body ) || self::left() < self::CLAIM_MIN_S + 2 * ZEST_Away_Client::ASK_S ) {
			return false;
		}
		return ! ZEST_Away_Client::first( self::picked( $body ), (string) ( self::customer( (array) ( $body['customer'] ?? array() ) )['email'] ?? '' ) );
	}

	/**
	 * A run that was cut off leaves its document "being sent", and the storage puts it to "Check by hand" a while later. One that
	 * stands for an estimate is looked for again by itself, like any whose answer was lost. How many went back on the line.
	 */
	private static function take_up_again(): int {
		$n = 0;
		$r = self::gate( 'fb.checklist', array( 'limit' => 100 ) );
		foreach ( ! empty( $r['ok'] ) ? (array) ( $r['result']['docs'] ?? array() ) : array() as $d ) {
			$id  = is_array( $d ) ? (string) ( $d['id'] ?? '' ) : '';
			$row = 0 === strpos( (string) ( $d['fb_note'] ?? '' ), 'interrupted' ) ? ZEST_Away::row_of( $id ) : 0;
			if ( $row > 0 && self::looks_again( $id, array( 'est' => array( 'row' => $row ) ) ) && ! empty( self::gate( 'fb.retry', array( 'kind' => 'doc', 'id' => $id, 'by' => 0 ) )['ok'] ) ) {
				$n++;
			}
		}
		return $n;
	}

	/** ZEST_Away's way to the notes an administrator reads: its own codes only. */
	public static function away_note( string $code, string $number, string $fb_id, string $message ): void {
		if ( in_array( $code, self::AWAY_CODES, true ) ) {
			self::admin_note( $code, $number, $fb_id, $message );
		}
	}

	/** Lines and notes as they are: Estimates put the house style on them. Only the number its customer has read is added, when it was emailed under it. */
	private static function as_estimates_wrote( array $body, array $lines, string $num ): array {
		$notes = (string) ( $body['notes'] ?? '' );
		return array( 'lines' => self::lines( $lines ), 'location' => '', 'added' => false, 'mixed' => false, 'shared' => false, 'desk_lines' => $lines )
			+ ( empty( $body['est']['told'] ) ? array( 'notes' => trim( $notes ), 'tail' => '' ) : self::notes_out( $notes, null, $num ) );
	}

	/**
	 * Its row has a document in the billing system already (the save itself got through after all): recorded done as that one,
	 * and nothing is made. null: go on.
	 */
	private static function there_already( string $id, string $num, int $tries, array $body ): ?array {
		$row = self::is_change( $body ) ? null : ZEST_Access::row( (int) $body['est']['row'] );
		$fid = null !== $row ? self::bill_id( $row['billing_doc_id'] ?? '' ) : '';
		if ( '' === $fid ) {
			return null;
		}
		$fno  = self::bill_no( $row['billing_doc_num'] ?? '' );
		$args = array( 'kind' => 'doc', 'id' => $id, 'tries' => $tries, 'fb_id' => $fid ) + ( '' !== $fno ? array( 'fb_number' => $fno ) : array() )
			+ ( '' !== self::bill_id( $row['billing_cust_id'] ?? '' ) ? array( 'fb_client_id' => self::bill_id( $row['billing_cust_id'] ) ) : array() );
		$d    = self::gate( 'fb.done', $args );
		if ( empty( $d['ok'] ) ) {
			return array( 'to' => 'skipped', 'stop' => 'bad_state' === (string) ( $d['error'] ?? '' ) ? '' : 'store_unreachable' );
		}
		self::forget_counts( $id );
		ZEST_Away::landed( $id, $body, $fid, $fno, self::bill_id( $row['billing_cust_id'] ?? '' ) );
		self::log( $num . ' is estimate ' . $fid . ' of the billing system already; recorded done, nothing sent.' );
		return array( 'to' => 'done', 'stop' => '', 'found' => true, 'also' => array(), 'fb_number' => $fno );
	}

	/**
	 * The customer of an estimate without an email address. The billing system is asked for the same name with the same phone
	 * or street first, where it can be (ZEST_Desk_Billing_Changes), so that a customer who was made a moment ago, and whose
	 * answer was lost, is not made twice; then one is made.
	 */
	private static function client_without_email( ZEST_Desk_Billing $billing, array $customer, callable $say, callable $late ): array {
		$fields = self::new_client( $customer );
		if ( $billing instanceof ZEST_Desk_Billing_Changes ) {
			$t = self::t_for( 1 );
			if ( $t < 2 ) {
				return $late();
			}
			$f = $billing->with_timeout( (int) $t, static function ( $b ) use ( $fields ) {
				return $b->find_client_like( $fields );
			} );
			if ( 'found' === $f['state'] ) {
				return array( 'state' => 'ok', 'id' => $f['id'] );
			}
			if ( 'none' !== $f['state'] ) {
				return $say( 'back', 'client_unknown', __( 'the billing system did not answer the customer search; nothing was made or sent.', 'zorderz' ), 'billing_down' );
			}
		}
		if ( ! self::write_ok() ) {
			return $late();
		}
		$id = $billing->with_timeout( self::REQ_S, static function ( $b ) use ( $fields ) {
			return $b->create_client( $fields );
		} );
		if ( '' !== $id ) {
			return array( 'state' => 'ok', 'id' => $id );
		}
		if ( ZEST_Desk_Billing::OUTCOME_REFUSED === $billing->last_outcome() ) {
			/* translators: %s: codes the billing system answered with */
			return $say( 'check', 'client_refused', sprintf( __( 'the billing system refused the customer (%s); nothing was sent.', 'zorderz' ), $billing->last_refusal_note() ), '' );
		}
		return $say( 'back', 'client_unknown', __( 'the billing system did not answer clearly while making the customer; nothing was sent.', 'zorderz' ), 'billing_down' );
	}

	/* ------------------------------------------------------------------ an answer that was lost */

	/**
	 * A create, or a payment, went out and no clear answer came. While Estimates counts on this line (ZEST_Away is on, or the
	 * document stands for an estimate), it is looked for again after UNSURE_S, up to UNSURE_MAX times, before a person is asked. true: it rests.
	 */
	private static function looks_again( string $id, array $body ): bool {
		if ( ! self::of_estimates( $body ) && ! ( class_exists( 'ZEST_Away' ) && ZEST_Away::on() ) ) {
			return false;
		}
		$all = get_option( self::UNSURE, array() );
		$all = is_array( $all ) ? $all : array();
		$n   = (int) ( $all[ $id ][0] ?? 0 ) + 1;
		unset( $all[ $id ] );
		if ( self::of_estimates( $body ) ) {
			ZEST_Away::may_be_there( (int) $body['est']['row'] );
		}
		if ( $n <= self::UNSURE_MAX ) {
			$all[ $id ] = array( $n, (int) self::now() + self::UNSURE_S );
		}
		update_option( self::UNSURE, array_slice( $all, -self::LIST_CAP, null, true ), false );
		return $n <= self::UNSURE_MAX;
	}

	/** Was this document or payment sent, and its answer lost, and has the line not found out yet? */
	public static function is_unsure( string $id ): bool {
		$all = get_option( self::UNSURE, array() );
		return is_array( $all ) && isset( $all[ $id ] );
	}

	/** Is this one resting before it is looked for again? */
	private static function rests( string $id ): bool {
		$all = get_option( self::UNSURE, array() );
		return is_array( $all ) && isset( $all[ $id ] ) && (int) ( $all[ $id ][1] ?? 0 ) > (int) self::now();
	}

	private static function sure_now( string $id ): void {
		$all = get_option( self::UNSURE, array() );
		if ( is_array( $all ) && isset( $all[ $id ] ) ) {
			unset( $all[ $id ] );
			update_option( self::UNSURE, $all, false );
		}
	}
}
