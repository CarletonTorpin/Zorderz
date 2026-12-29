<?php
/**
 * ZEST_Desk_Earlier - the Document desk's part about documents that began in the billing system: the Earlier tab's list,
 * opening one, and bringing one onto the desk to send it again or to take a payment on it.
 *
 * Who may see one is Estimates' rule for that very document (ZEST_Desk_Old), never "sees every document". Its figures are
 * the billing system's, as this site's saved copy has them; that system is not asked.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_Desk_Earlier {

	/** One of ZEST_Desk_Old's own sentences ('' when it has none by that name). */
	private static function old_words( string $key ): string {
		$w = method_exists( 'ZEST_Desk_Old', 'say' ) ? (string) ZEST_Desk_Old::say( $key ) : '';
		return '' === $w && class_exists( 'ZEST_Desk_Old' ) && defined( 'ZEST_Desk_Old::' . $key ) ? (string) constant( 'ZEST_Desk_Old::' . $key ) : $w;
	}

	/** May this person use the Earlier tab at all? Ends the request when not. */
	private static function old_gate(): int {
		$uid = self::gate();
		if ( ! class_exists( 'ZEST_Desk_Old' ) || ! ZEST_Desk_Old::allowed( $uid ) ) {
			$words = self::old_words( 'NOT_ALLOWED' );
			self::fail( '' !== $words ? $words : __( 'That document was not found.', 'zorderz' ), 200, 'not_allowed' );
		}
		return $uid;
	}

	/** The kind and the billing system's id a request names; ends the request when they are not one. */
	private static function old_args(): array {
		$kind = self::arg( 'kind', 10 );
		$id   = self::arg( 'fb_id', 64 );
		if ( ! in_array( $kind, array( 'estimate', 'invoice' ), true ) || ! self::fb_id_ok( $id ) ) {
			self::not_found();
		}
		return array( $kind, $id );
	}

	/** This site's copy of the billing system's documents could not be read, or there is none. */
	private static function fail_copy( string $kind, bool $none ): void {
		if ( $none ) {
			$words = 'invoice' === $kind ? __( 'This site has no copy of the billing system\'s invoices yet.', 'zorderz' ) : __( 'This site has no copy of the billing system\'s estimates yet.', 'zorderz' );
		} else {
			$words = 'invoice' === $kind ? __( 'The site\'s copy of the billing system\'s invoices could not be read just now. Try again in a moment.', 'zorderz' )
				: __( 'The site\'s copy of the billing system\'s estimates could not be read just now. Try again in a moment.', 'zorderz' );
		}
		self::fail( $words, 200, $none ? 'no_copy' : 'read_failed' );
	}

	/* ------------------------------------------------------------------ the address each was last sent to */

	/**
	 * The addresses linked records were last sent to: desk id => sealed { to }. Kept sealed on this site (an address typed
	 * for a re-send may be nowhere else), at most OLD_SENT_TO_MAX, the oldest dropped.
	 */
	public static function old_sent_to_sealed(): array {
		$all = get_option( self::OLD_SENT_TO, array() );
		return is_array( $all ) ? $all : array();
	}

	private static function old_sent_to( string $id, string $to ): void {
		$all = self::old_sent_to_sealed();
		unset( $all[ $id ] );
		$sealed = ZEST_Docs_Gate::seal( array( 'to' => $to ) );
		if ( '' !== $sealed ) {   // never kept in plain text
			$all[ $id ] = $sealed;
		}
		update_option( self::OLD_SENT_TO, count( $all ) > self::OLD_SENT_TO_MAX ? array_slice( $all, - self::OLD_SENT_TO_MAX, null, true ) : $all, false );
	}

	/** The address a linked record was last sent to, or ''; asked only once this person may open the document. */
	private static function old_sent_to_of( string $id ): string {
		$o = ZEST_Docs_Gate::unseal( self::old_sent_to_sealed()[ $id ] ?? null );
		return is_array( $o ) && is_string( $o['to'] ?? null ) ? $o['to'] : '';
	}

	/**
	 * The address typed for a re-send, exactly as typed: '' when none was. Ends the request for one that is not an address or
	 * that would have to be changed to be one (nothing goes to an address the person did not type), and for none when one is
	 * $required.
	 */
	private static function typed_or_fail( bool $required ): string {
		$typed = trim( self::arg( 'to', 300 ) );
		if ( '' === $typed ) {
			if ( $required ) {
				self::fail( ZEST_Desk_Words::say( 'OLD_NEED_EMAIL' ), 200, 'no_email' );
			}
			return '';
		}
		$clean = strlen( $typed ) <= 254 && is_email( $typed ) ? sanitize_email( $typed ) : '';
		if ( '' === $clean || strtolower( $clean ) !== strtolower( $typed ) ) {
			self::fail( ZEST_Desk_Words::say( 'OLD_BAD_EMAIL' ), 200, 'bad_email' );
		}
		return $clean;
	}

	/* ------------------------------------------------------------------ what a re-send and a payment ask first */

	/** Has the billing system's document moved since it came onto the desk: its total; an invoice's paid and owed too? */
	private static function old_changed( array $old, array $doc ): bool {
		$same = (int) $doc['amount_cents'] === (int) ( $old['amount_cents'] ?? -1 );
		if ( 'invoice' === (string) $old['kind'] ) {
			$same = $same && (int) $doc['outstanding_cents'] === (int) ( $old['outstanding_cents'] ?? -1 ) && (int) $doc['paid_cents'] === (int) ( $old['paid_before_cents'] ?? -1 );
		}
		return ! $same;
	}

	/** Would Email refuse this linked record as it stands? Email's own tests, without ending the request. */
	private static function old_refused( int $uid, array $row, array $body, array $old ): bool {
		$doc = ZEST_Desk_Old::doc( $uid, (string) $old['kind'], (string) $old['id'], true );
		return null === $doc || null !== ZEST_Desk_Old::refusal( $doc, 'send' ) || self::old_changed( $old, $doc ) || ZEST_Desk_Old::history_reworded( $doc, $body ) || self::invoice_held( $row, $body );
	}

	/** The older document behind something ($old: old_of_body(), [] before it has a record) cannot be read: ends the request with why, when it is known; else "not found". */
	private static function old_none( int $uid, array $old = array() ): void {
		$why = ZEST_Desk_Old::history_none( $uid, $old );
		if ( '' !== $why ) {
			self::fail( $why, 200, 'read_failed' );
		}
		self::not_found();
	}

	/**
	 * Why no payment may be recorded on this linked invoice now ({ code, message }), or null; $cap is then the most that may
	 * still be recorded: what this site's copy says is owed, less the payments recorded here.
	 */
	private static function old_pay_no( int $uid, array $body, array $pays, ?int &$cap = null ): ?array {
		$cap = null;
		$old = ZEST_Desk_Old::old_of_body( $body );
		$doc = null !== $old ? ZEST_Desk_Old::doc( $uid, 'invoice', (string) $old['id'] ) : null;
		if ( null === $doc ) {
			return array( 'code' => 'deleted', 'message' => self::old_words( 'DELETED_INV' ) );
		}
		$no = ZEST_Desk_Old::refusal( $doc, 'pay' );
		if ( null !== $no ) {
			return $no;
		}
		if ( self::old_changed( array( 'kind' => 'invoice' ) + $old, $doc ) ) {
			return array( 'code' => 'changed_since', 'message' => self::old_words( 'CHANGED_PAY' ) );
		}
		$here = 0;
		foreach ( $pays as $p ) {
			$here += empty( $p['void'] ) ? (int) ( $p['amount_cents'] ?? 0 ) : 0;
		}
		$cap = max( 0, (int) $doc['outstanding_cents'] - $here );
		return $cap > 0 ? null : array( 'code' => 'nothing_owed', 'message' => self::old_words( 'NOTHING_OWED' ) );
	}

	/** An invoice the billing system had as a draft, now sent or paid from the desk: on the list of those to be marked sent there. */
	private static function mark_old_draft( string $id, ?array $old, bool $emailed ): void {
		if ( null === $old || 'invoice' !== (string) $old['kind'] || 'draft' !== strtolower( (string) ( $old['status'] ?? '' ) ) || ! is_callable( array( 'ZEST_Desk_Catchup', 'old_mark_add' ) ) ) {
			return;
		}
		try {
			ZEST_Desk_Catchup::old_mark_add( $id, (string) $old['id'], (string) ( $old['number'] ?? '' ), $emailed );
		} catch ( \Throwable $e ) {
			self::log( 'invoice ' . self::safe_number( (string) ( $old['number'] ?? '' ) ) . ' was not put on the list of those to mark as sent (' . get_class( $e ) . ').' );
		}
	}

	/**
	 * After a sure email of a linked estimate, Estimates knows it too: its newest row is stamped as sent (unless a newer send
	 * is there), the send is counted as Estimates' own Send counts it, the follow-up clock hears of it, and
	 * zest_estimate_sent ( int $row_id, int $user_id ) is fired once. A linked invoice: mark_old_draft(). Nothing here
	 * changes the answer to the press.
	 */
	private static function old_sent_counts( int $uid, string $id, array $old ): void {
		if ( 'invoice' === (string) $old['kind'] ) {
			self::mark_old_draft( $id, $old, true );
			return;
		}
		$number = self::safe_number( (string) ( $old['number'] ?? '' ) );
		$fb_id  = (string) $old['id'];
		try {
			$row = is_callable( array( 'ZEST_Desk_Old', 'newest_real_row' ) ) ? ZEST_Desk_Old::newest_real_row( $fb_id ) : null;
			if ( null === $row ) {
				self::log( 'estimate ' . $number . ' was sent again from the desk; Estimates has no row of it to stamp.' );
				return;
			}
			$row_id = (int) $row['id'];
			$before = '' !== (string) ( $row['sent_at'] ?? '' ) || 'sent' === (string) ( $row['status'] ?? '' );   // read before the stamp, as Estimates' own Send does
			$now    = (string) current_time( 'mysql', true );
			list( , $wrote ) = ZEST_Desk_Old::stamp_desk_send( $fb_id, $now );
			if ( $wrote && is_callable( array( 'ZEST_Follow_Clock', 'forget_due' ) ) ) {
				ZEST_Follow_Clock::forget_due();
			}
			if ( is_callable( array( 'ZEST_Follow_Clock', 'desk_mark' ) ) ) {
				ZEST_Follow_Clock::desk_mark( $fb_id, 'sent', $now );
			}
			if ( function_exists( 'zest_usage' ) ) {
				zest_usage( $before ? 'estimate_resent' : 'estimate_sent', $row_id );
			}
			do_action( 'zest_estimate_sent', $row_id, $uid );
		} catch ( \Throwable $e ) {
			self::log( 'the re-send of estimate ' . $number . ' was not counted in Estimates (' . get_class( $e ) . ').' );
		}
	}

	/* ------------------------------------------------------------------ the Earlier tab */

	/**
	 * zest_desk_old_list: the billing system's estimates or invoices this person may open, each with its status as of the site's
	 * copy and what the desk has of it. q finds by number or by the customer's name, of any date. Rows they may not open are
	 * never in the answer, nor counted.
	 */
	public static function ajax_old_list(): void {
		$uid = self::gate();
		if ( ! class_exists( 'ZEST_Desk_Old' ) || ! ZEST_Desk_Old::allowed( $uid ) ) {
			self::answer( array( 'allowed' => false, 'message' => self::old_words( 'NOT_ALLOWED' ), 'rows' => array() ) );
		}
		$kind  = 'invoice' === self::arg( 'kind', 10 ) ? 'invoice' : 'estimate';
		$typed = trim( self::arg( 'q', 60 ) );
		$q     = trim( (string) preg_replace( '/[^\p{L}\p{N}.,\'&\-]+/u', ' ', $typed ) );
		if ( '' !== $typed && preg_match_all( '/[\p{L}\p{N}]/u', $q ) < 2 ) {   // signs alone are never "the whole list"
			self::fail( __( 'Type at least two letters or digits to find.', 'zorderz' ), 200, 'short' );
		}
		$r = 'invoice' === $kind ? ZEST_Desk_Old::invoices( $uid, $q ) : ZEST_Desk_Old::estimates( $uid, $q );
		if ( empty( $r['ok'] ) ) {
			self::fail_copy( $kind, 'no_copy' === (string) ( $r['why'] ?? '' ) );
		}
		$ids = array();
		foreach ( $r['rows'] as $row ) {
			if ( empty( $row['fb_only'] ) || ! empty( $row['in_copy'] ) ) {
				$ids[] = (string) $row['fb_id'];
			}
		}
		$states = ZEST_Desk_Old::desk_states( $kind, $ids );
		if ( $states && method_exists( 'ZEST_Desk_Old', 'desk_extras' ) ) {
			$states = ZEST_Desk_Old::desk_extras( $kind, $states );
		}
		$rows = array();
		foreach ( $r['rows'] as $row ) {
			$known       = empty( $row['fb_only'] ) || ! empty( $row['in_copy'] );
			$row['desk'] = $known && is_array( $states ) ? ( $states[ (string) $row['fb_id'] ] ?? null ) : null;
			if ( 'estimate' === $kind && $known && method_exists( 'ZEST_Desk_Old', 'shown_status' ) ) {
				// the billing system's own word, until it has been told of an approval the desk has
				$was                  = (string) $row['status'];
				$row['marked_here']   = method_exists( 'ZEST_Desk_Old', 'marked_here' ) && ZEST_Desk_Old::marked_here( $row, $row['desk'] );
				$row['status']        = ZEST_Desk_Old::shown_status( $row, $row['desk'] );
				$row['accepted_here'] = $was !== $row['status'];
			}
			unset( $row['acc_manual'] );   // what marked_here was read from
			$rows[] = $row;
		}
		self::answer( array(
			'allowed'    => true,
			'kind'       => $kind,
			'q'          => $q,
			'rows'       => $rows,
			'more'       => ! empty( $r['more'] ),
			'capped'     => ! empty( $r['capped'] ),
			'as_of'      => (string) ( $r['as_of'] ?? '' ),
			'desk_known' => is_array( $states ),
		) );
	}

	/** The billing system's document for the screens: what it is, what may be done with it and why not, and its paper. */
	private static function old_view( int $uid, array $d, ?array $desk ): array {
		$est     = 'estimate' === $d['kind'];
		$row     = array( 'id' => '', 'kind' => $d['kind'], 'number' => '', '_old_view' => true, 'status' => 'draft', 'fb_state' => 'done' );
		$send_no = ZEST_Desk_Old::refusal( $d, 'send' );
		$pay_no  = $est ? null : ZEST_Desk_Old::refusal( $d, 'pay' );
		$shape   = self::shape( $uid, $row, ZEST_Desk_Old::body_of( $uid, $d, (string) $d['email'], '' ), array(), false );
		if ( 'history' === $d['source'] ) {
			$shape = self::billing_totals( $shape, $d );   // to read, with the billing system's own total
			if ( null === $send_no && is_array( $desk ) ) {
				// on the desk already, and changed there since: Email would refuse it, so it is said here
				$g = ZEST_Docs_Gate::call( 'doc.get', array( 'id' => (string) ( $desk['id'] ?? '' ) ) );
				$b = ! empty( $g['ok'] ) ? ZEST_Docs_Gate::unseal( (string) ( $g['result']['body'] ?? '' ) ) : null;
				if ( is_array( $b ) && ( self::old_changed( (array) ZEST_Desk_Old::old_of_body( $b ) + array( 'kind' => 'estimate' ), $d ) || ZEST_Desk_Old::history_reworded( $d, $b ) ) ) {
					$send_no = array( 'code' => 'changed_since', 'message' => self::old_words( 'H_REWORDED' ) );
				}
			}
		}
		$paper = null !== $send_no && 'accepted' === $send_no['code'] ? ZEST_Desk_Old::paper_refusal( $d ) : $send_no;   // why no invoice and no PDF is made of it
		return array(
			'old'  => array(
				'kind'        => (string) $d['kind'],
				'fb_id'       => (string) $d['fb_id'],
				'number'      => (string) $d['number'],
				'status'      => $est && method_exists( 'ZEST_Desk_Old', 'shown_status' ) ? ZEST_Desk_Old::shown_status( $d, $desk ) : (string) $d['status'],
				'fb_word'     => (string) ( $d['fb_word'] ?? $d['status'] ),
				'marked_here' => $est && method_exists( 'ZEST_Desk_Old', 'marked_here' ) && ZEST_Desk_Old::marked_here( $d, $desk ),
				'open'        => ! empty( $d['open'] ),
				'overdue'     => ! empty( $d['overdue'] ),
				'as_of'       => (string) $d['as_of'],
				'changed_at'  => (string) ( $d['changed_at'] ?? '' ),
				'source'      => (string) $d['source'],
				'email'       => (string) $d['email'],
				'declined'    => ! empty( $d['declined'] ),
				'stale'       => ! empty( $d['stale'] ),   // an invoice's two copies disagree on money
				'customer'    => (string) $d['customer']['name'],
				'total'       => ZEST_Docs_Gate::money( (int) $d['amount_cents'] ),
				'paid'        => ZEST_Docs_Gate::money( (int) $d['paid_cents'] ),
				'owed'        => ZEST_Docs_Gate::money( (int) $d['outstanding_cents'] ),
				'can_resend'  => null === $send_no,
				'can_paper'   => null === $paper,   // an invoice of it, and its PDF
				'resend_no'   => null === $send_no ? '' : (string) ( $paper ?? $send_no )['message'],
				'resend_code' => null === $send_no ? '' : (string) $send_no['code'],
				'can_pay'     => ! $est && null === $pay_no,
				'pay_no'      => null === $pay_no ? '' : (string) $pay_no['message'],
				'can_new'     => $est && empty( $d['fb_only'] ) && is_array( $d['row'] ?? null ),   // exactly when zest_desk_prefill will fill it in
			),
			'desk' => $desk,
		) + $shape;
	}

	/**
	 * A document from the sealed history as the team reads it (never a customer): shape() draws an estimate's total from its lines, so
	 * one with a tax or a discount of the billing system's own gets that system's total, with both said; and its currency.
	 */
	private static function billing_totals( array $s, array $d ): array {
		$total = ZEST_Docs_Gate::money( (int) $d['amount_cents'] );
		if ( 'estimate' === $d['kind'] && ( $s['doc']['totals']['total'] !== $total || 0 !== (int) $d['discount_cents'] ) ) {
			$s['doc']['totals'] = array_merge( $s['doc']['totals'], array( 'total' => $total, 'due' => $total, 'discount' => ZEST_Docs_Gate::money( (int) $d['discount_cents'] ), 'tax' => ZEST_Docs_Gate::money( (int) $d['adjust_cents'] + (int) $d['discount_cents'] ) ) );
			$s['paper']         = self::paper( $s['doc'] );
			$s['print']         = self::cut_doc( $s['doc'] );
		}
		if ( '' !== (string) $d['currency'] ) {
			$s['paper']['currency'] = (string) $d['currency'];
		}
		return $s;
	}

	/** Does this row of the store stand for that very document? Two ids can share a linked number: the row's sealed label says whose it is. */
	private static function stands_for( ?array $row, string $kind, string $fb_id ): bool {
		$label = null !== $row ? ZEST_Docs_Gate::unseal( (string) ( $row['label'] ?? '' ) ) : null;
		$old   = is_array( $label ) ? ZEST_Desk_Old::old_of_label( $label ) : null;
		return null !== $old && $kind === (string) ( $old['kind'] ?? '' ) && $fb_id === (string) ( $old['id'] ?? '' );
	}

	/** What the desk has of a document of the billing system, as the store has it now, or null. */
	private static function old_record( string $kind, string $fb_id ): ?array {
		$row = null;
		foreach ( ZEST_Desk_Old::linked_numbers( $kind, $fb_id ) as $number ) {
			$found = '' !== (string) $number ? self::find_number( (string) $number )[0] : null;
			if ( self::stands_for( $found, $kind, $fb_id ) ) {
				$row = $found;
				break;
			}
		}
		if ( null === $row ) {
			return null;
		}
		$state                 = ZEST_Desk_Old::state_of( $row );
		$state['pays_waiting'] = 0;
		$g                     = ZEST_Docs_Gate::call( 'doc.get', array( 'id' => (string) $row['id'] ) );
		foreach ( ! empty( $g['ok'] ) ? (array) ( $g['result']['pays'] ?? array() ) : array() as $p ) {
			$state['pays_waiting'] += is_array( $p ) && empty( $p['void'] ) && in_array( (string) ( $p['fb_state'] ?? '' ), array( 'waiting', 'sending', 'check' ), true ) ? 1 : 0;
		}
		$state['sent_to'] = self::old_sent_to_of( (string) $row['id'] );
		return $state;
	}

	/** zest_desk_old_get: one of them, read only, with whether it can be sent again or paid on from the desk, and if not, why. */
	public static function ajax_old_get(): void {
		$uid                  = self::old_gate();
		list( $kind, $fb_id ) = self::old_args();
		$d                    = ZEST_Desk_Old::doc( $uid, $kind, $fb_id, true );
		if ( null === $d ) {
			if ( '' === ZEST_Desk_Old::none_words() && method_exists( 'ZEST_Desk_Old', 'read_failed' ) && ZEST_Desk_Old::read_failed() ) {
				self::fail_copy( $kind, false );   // what decides whose it is could not be read: said so
			}
			self::old_none( $uid );
		}
		$desk = self::old_record( $kind, $fb_id );
		if ( null !== $desk && method_exists( 'ZEST_Desk_Old', 'desk_extras' ) ) {
			$desk = ZEST_Desk_Old::desk_extras( $kind, array( $fb_id => $desk ) )[ $fb_id ];   // the same words as the list
		}
		self::answer( self::old_view( $uid, $d, $desk ) );
	}

	/**
	 * zest_desk_old_link: brings one onto the desk, before it is sent again (for: send, with the address typed), paid on (for:
	 * pay), or an invoice or a PDF is made of it (for: paper). One record per document of the billing system, found again when there is one. It is refused, with the
	 * reason, when it may not be sent or paid on. The page then sends it (zest_desk_email) or records the payment
	 * (zest_desk_pay).
	 */
	public static function ajax_old_link(): void {
		$uid                  = self::old_gate();
		list( $kind, $fb_id ) = self::old_args();
		$for                  = self::arg( 'for', 10 );
		$purpose              = 'pay' === $for ? 'pay' : 'send';   // for an invoice or a PDF too: what may not go to the customer has none, but one they accepted has both
		$d                    = ZEST_Desk_Old::doc( $uid, $kind, $fb_id, 'send' === $purpose );
		if ( null === $d ) {
			self::old_none( $uid );
		}
		$no = 'paper' === $for ? ZEST_Desk_Old::paper_refusal( $d ) : ZEST_Desk_Old::refusal( $d, $purpose );
		if ( null !== $no ) {
			self::fail( (string) $no['message'], 200, (string) $no['code'] );
		}
		$email = (string) $d['email'];
		if ( self::sent( 'to' ) ) {
			$typed = self::typed_or_fail( 'send' === $purpose );
			$email = '' !== $typed ? $typed : $email;
		}
		$l = ZEST_Desk_Old::link( $uid, $d, $email );
		if ( empty( $l['ok'] ) ) {
			self::fail( (string) ( $l['message'] ?? __( 'It could not be recorded on the desk. Try again.', 'zorderz' ) ), 200, (string) ( $l['code'] ?? '' ) );
		}
		$made   = ! empty( $l['made'] );
		$number = self::safe_number( (string) $d['number'] );
		self::audit( $uid, 'old_link', 'the billing system\'s ' . $kind . ' #' . $number . ( $made ? ' brought onto the desk' : ' opened on the desk' ) . ( 'pay' === $purpose ? ' for a payment' : ( 'paper' === $for ? ' for an invoice or a PDF' : ' to send again' ) ), array( 'kind' => $kind, 'number' => $number, 'made' => $made ) );
		list( $row, $body, $pays ) = self::open_doc( $uid, (string) $l['id'] );
		self::answer( array( 'id' => (string) $l['id'], 'made' => $made, 'to' => $email ) + self::shape( $uid, $row, $body, $pays ) );
	}
}
