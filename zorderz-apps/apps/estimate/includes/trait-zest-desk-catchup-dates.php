<?php
/**
 * ZEST_Desk_Catchup_Dates - a document keeps the day its customer was given it, and gets its reference.
 *
 * A write to a document (its reference, its mark as sent, its acceptance) can move its date to today. The rule, for every
 * such write (date_rule()): a date is put back only when the app's OWN write clearly moved it, that is, the write was
 * plainly answered and the date was read just before it. In every other case a person may have changed the date, so it is
 * left as the billing system shows it and the document goes on "Dates to check".
 *
 * The reference takes the place of the temporary number only once the document is recorded done: until then that number is
 * how a second try finds it.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_Desk_Catchup_Dates {

	/* ─────────────────────────── the day it carries ─────────────────────────── */

	/**
	 * The date a document is made with: the day it was given to its customer, else today. Filter zest_desk_create_date
	 * ( $date, $body ): a site that keeps its test documents out of the real days gives them another.
	 */
	private static function create_date( array $body ): string {
		$date = self::ymd( $body['issued'] ?? '' );
		$date = '' !== $date ? $date : self::today();
		$own  = self::ymd( apply_filters( 'zest_desk_create_date', $date, $body ) );
		return '' !== $own ? $own : $date;
	}

	private static function today(): string {
		$d = function_exists( 'wp_date' ) ? self::ymd( wp_date( 'Y-m-d' ) ) : '';
		return '' !== $d ? $d : gmdate( 'Y-m-d' );
	}

	/** The date the document should show: the one it was made with, else (its text names no day) the one it came back with. */
	private static function want_date( array $ctx, array $bill ): string {
		$body = is_array( $ctx['body'] ?? null ) ? $ctx['body'] : array();
		return '' !== self::ymd( $body['issued'] ?? '' ) ? self::create_date( $body ) : self::ymd( $bill['date'] ?? '' );
	}

	/** The same, from the store: '' when it cannot be read now. */
	private static function want_of( string $doc_id ): string {
		if ( ! self::store_ok() ) {
			return '';
		}
		$g    = self::gate( 'doc.get', array( 'id' => $doc_id ) );
		$body = ! empty( $g['ok'] ) ? self::unseal( $g['result']['body'] ?? '' ) : null;
		return is_array( $body ) ? self::want_date( array( 'body' => $body ), array() ) : '';
	}

	/** Days from its own date to its due date, for an invoice that has one; never below 0. null: not said. */
	private static function due_days( string $kind, array $body ): ?int {
		$due = 'invoice' === $kind ? self::ymd( $body['due'] ?? '' ) : '';
		if ( '' === $due ) {
			return null;
		}
		$from = self::ymd( $body['issued'] ?? '' );
		$from = '' !== $from ? $from : self::today();
		return max( 0, (int) round( ( strtotime( $due . ' 00:00:00 UTC' ) - strtotime( $from . ' 00:00:00 UTC' ) ) / 86400 ) );
	}

	/* ─────────────────────────── after a write ─────────────────────────── */

	/**
	 * What to do about a document's date after a write. Pure.
	 *
	 * @param bool   $clear  The write was plainly answered.
	 * @param string $before The date read just before it ('' none).
	 * @param string $after  The date in its answer, or read since ('' none).
	 * @param string $desk   The desk's own date for it ('' none).
	 * @return array{put_back:bool, want:string, list:bool, knew:string} put_back: to $want; list: to "Dates to check".
	 */
	public static function date_rule( bool $clear, string $before, string $after, string $desk = '' ): array {
		$before = self::ymd( $before );
		$after  = self::ymd( $after );
		$desk   = self::ymd( $desk );
		if ( $clear && '' !== $before ) {
			$moved = '' !== $after && $after !== $before;
			return array( 'put_back' => $moved, 'want' => $moved ? $before : '', 'list' => '' === $after, 'knew' => $before );
		}
		$knew = '' !== $before ? $before : $desk;
		$list = $clear ? '' === $after || ( '' !== $knew && $after !== $knew ) : '' === $knew || '' === $after || $after !== $knew;
		return array( 'put_back' => false, 'want' => '', 'list' => $list, 'knew' => $knew );
	}

	/**
	 * The rule, done. held | fixed | moved | unknown | no_time | listed.
	 *
	 * @param string $why   Why it goes on "Dates to check", if it does.
	 * @param bool   $old   One of the billing system's own older documents: its date is told, never written.
	 * @param bool   $later The caller will put it back in a later run when there is no time now.
	 */
	private static function settle_date( ZEST_Desk_Billing $billing, string $kind, string $fid, string $num, bool $clear, string $before, string $after, string $desk, string $why, bool $old = false, bool $later = false ): string {
		$before = self::ymd( $before );
		$after  = self::ymd( $after );
		if ( $clear && '' !== $before && '' !== $after ) {
			return self::keep_date( $billing, $kind, $fid, $before, $after, $num, $old, $later );
		}
		$d = self::date_rule( $clear, $before, $after, $desk );
		if ( ! $d['list'] ) {
			return 'held';
		}
		self::date_check( $kind, $num, $fid, $d['knew'], $after, $clear && '' === $after && '' !== $d['knew'] ? 'no_date_in_answer' : $why );
		return 'listed';
	}

	/** Its date put back to $want after the app's own write moved it to $got, with a note either way. */
	private static function keep_date( ZEST_Desk_Billing $billing, string $kind, string $fid, string $want, string $got, string $num, bool $old, bool $later = false ): string {
		$kind = 'invoice' === $kind ? 'invoice' : 'estimate';
		if ( '' === self::ymd( $want ) || '' === self::ymd( $got ) ) {
			return 'unknown';
		}
		if ( $got === $want ) {
			return 'held';
		}
		if ( $old ) {
			/* translators: 1, 2: dates */
			self::admin_note( 'date_moved', $num, $fid, sprintf( __( 'The billing system moved this older document\'s date from %1$s to %2$s. It is the billing system\'s own document, so the app did not change it back.', 'zorderz' ), $want, $got ) );
			return 'moved';
		}
		$r  = $billing->with_timeout( self::REQ_S, static function ( $b ) use ( $kind, $fid, $want, $got ) {
			return $b->keep_date( $kind, $fid, $want, $got, static function (): bool {
				if ( ! self::write_ok() ) {
					return false;
				}
				self::$writes++;
				return true;
			} );
		} );
		$st = (string) $r['state'];
		if ( 'fixed' === $st ) {
			self::put_back_note( $kind, $num, $fid, $want, $got );
		} elseif ( 'moved' === $st ) {
			/* translators: 1, 2: dates */
			self::admin_note( 'date_moved', $num, $fid, sprintf( __( 'The billing system moved this document\'s date from %1$s to %2$s and did not take it back.', 'zorderz' ), $want, (string) $r['got'] ) );
		} elseif ( 'no_time' === $st && ! $later ) {
			/* translators: 1, 2: dates */
			self::admin_note( 'date_moved', $num, $fid, sprintf( __( 'The billing system moved this document\'s date from %1$s to %2$s; there was no time to put it back in this run.', 'zorderz' ), $want, (string) $r['got'] ) );
		}
		return $st;
	}

	/** One document as the billing system has it now: { date, po, total, status, gone }, or null when it did not say. */
	private static function bill_now( ZEST_Desk_Billing $billing, string $kind, string $fid ): ?array {
		if ( '' === self::bill_id( $fid ) ) {
			return null;
		}
		$t = (int) max( 2, min( 5, self::t_for( 1 ) ) );
		if ( 'invoice' === $kind ) {
			$b = $billing->with_timeout( $t, static function ( $b ) use ( $fid ) {
				return $b->invoice_balance( $fid );
			} );
			return 'ok' === $b['state'] ? array( 'date' => $b['date'], 'po' => $b['po'], 'total' => '', 'status' => 0, 'gone' => $b['gone'] ) : null;
		}
		$b = $billing->estimate( $fid, $t );
		return null !== $b ? array( 'date' => $b['date'], 'po' => $b['po'], 'total' => $b['total'], 'status' => $b['status'], 'gone' => $b['gone'] ) : null;
	}

	/* ─────────────────────────── the reference ─────────────────────────── */

	/** Does this read like one of the desk's temporary numbers? Such a text never goes in the reference field. */
	public static function temp_like( string $s ): bool {
		return 1 === preg_match( '/DESK-(?:E|I)-\d{4}-[ABCDEFGHJKMNPQRSTUVWXYZ23456789]{4}/i', $s );
	}

	/** Noted before the document is recorded done: the reference that is still to be set, and the date that goes with it. */
	private static function ref_pend( string $doc_id, string $kind, string $fid, string $num, string $ref, string $date, string $desk, bool $read_first ): array {
		$ref = trim( $ref );
		if ( '' === $ref || '' === self::bill_id( $fid ) ) {
			return array();
		}
		if ( self::temp_like( $ref ) ) {
			self::admin_note( 'reference_not_set', $num, $fid, __( 'The reference reads like a temporary number, so it was not put in the reference field.', 'zorderz' ) );
			return array();
		}
		try {
			$ref = trim( self::cut_codes( $ref ) );   // it leaves the site like every other word of the document
		} catch ( \Throwable $e ) {
			self::admin_note( 'reference_not_set', $num, $fid, __( 'The reference could not be checked for gate codes, so it was not put in the reference field.', 'zorderz' ) );
			return array();
		}
		$e = array( 'kind' => $kind, 'fb_id' => $fid, 'reference' => $ref, 'tries' => 0, 'number' => $num, 'date' => self::ymd( $date ), 'at' => self::now() );
		if ( '' !== self::ymd( $desk ) ) {
			$e['desk'] = $desk;
		}
		if ( $read_first ) {
			$e['read_first'] = true;   // it was there already, and came without a date: it is read before anything is written
		}
		$p            = self::list_of( self::REF_PENDING );
		$p[ $doc_id ] = $e;
		self::save_list( self::REF_PENDING, $p, 'reference_not_set', __( 'its reference was not set.', 'zorderz' ) );
		return $e;
	}

	/** Set right after the document was recorded done; what does not work out waits for the next run. */
	private static function reference( ZEST_Desk_Billing $billing, string $doc_id, array $e ): void {
		if ( ! $e || ! empty( $e['read_first'] ) || ! self::pass_write_ok() ) {
			return;
		}
		self::$seen[ 'ref:' . $doc_id ] = true;
		$r = self::put_reference( $billing, $e );
		if ( 'set' === $r ) {
			self::unlist( self::REF_PENDING, $doc_id );
			return;
		}
		if ( 'date' === $r ) {
			$e['po_set'] = true;
		} else {
			self::log( 'the reference of ' . $e['number'] . ' was not taken (' . $e['kind'] . ' ' . $e['fb_id'] . '); it waits for the next run.' );
		}
		$p = self::list_of( self::REF_PENDING );
		if ( isset( $p[ $doc_id ] ) ) {
			unset( $p[ $doc_id ] );
			$p[ $doc_id ] = $e;
			update_option( self::REF_PENDING, $p, false );
		}
	}

	/**
	 * One reference written: 'set' (nothing more to do), 'date' (it is in; its date is still to be put back) or 'failed'.
	 * A later try ($deferred) first reads the document: a person may have changed it since.
	 */
	private static function put_reference( ZEST_Desk_Billing $billing, array &$e, bool $deferred = false ): string {
		$kind = 'invoice' === ( $e['kind'] ?? '' ) ? 'invoice' : 'estimate';
		$fid  = (string) ( $e['fb_id'] ?? '' );
		$ref  = trim( (string) ( $e['reference'] ?? '' ) );
		$date = self::ymd( $e['date'] ?? '' );
		$num  = (string) ( $e['number'] ?? '' );
		$desk = self::ymd( $e['desk'] ?? '' );
		if ( $deferred ) {
			$now = self::bill_now( $billing, $kind, $fid );
			if ( null === $now ) {
				return 'failed';
			}
			if ( ! empty( $e['read_first'] ) ) {
				unset( $e['read_first'] );
				if ( '' !== $now['date'] && '' !== $desk && $now['date'] !== $desk ) {
					self::date_check( $kind, $num, $fid, $desk, $now['date'], 'found_again' );
				}
			}
			if ( '' !== $ref && trim( $now['po'] ) === $ref ) {
				return self::reference_is_in( $billing, $e, $kind, $fid, $num, $date, $desk, $now['date'] );
			}
			unset( $e['unsure'], $e['po_set'], $e['got'] );
			$date = $now['date'];
		}
		$e['date'] = $date;
		$r         = $billing->with_timeout( self::REQ_S, static function ( $b ) use ( $kind, $fid, $ref, $date ) {
			return $b->set_po( $kind, $fid, $ref, $date );
		} );
		if ( empty( $r['ok'] ) ) {
			// Sent and not plainly answered: it may have landed, and moved the date.
			if ( in_array( $billing->last_outcome(), array( ZEST_Desk_Billing::OUTCOME_UNKNOWN, ZEST_Desk_Billing::OUTCOME_OK ), true ) ) {
				$e['unsure'] = true;
			} else {
				unset( $e['unsure'] );
			}
			return 'failed';
		}
		unset( $e['unsure'] );
		$after = null !== $r['doc'] ? $r['doc']['date'] : '';
		if ( 'no_time' === self::settle_date( $billing, $kind, $fid, $num, true, $date, $after, $desk, 'no_read_before', false, true ) ) {
			$e['got'] = $after;
			return 'date';
		}
		return 'set';
	}

	/** A later look finds the reference in: only its date may still need putting back. */
	private static function reference_is_in( ZEST_Desk_Billing $billing, array &$e, string $kind, string $fid, string $num, string $date, string $desk, string $now ): string {
		$unsure = ! empty( $e['unsure'] );
		$got    = self::ymd( $e['got'] ?? '' );
		unset( $e['unsure'] );
		if ( ! empty( $e['po_set'] ) ) {
			if ( '' !== $date && '' !== $got && $got !== $date && $now === $got ) {
				// Still where the app's own write moved it: put back. Anywhere else: a person's.
				return 'no_time' === self::keep_date( $billing, $kind, $fid, $date, $got, $num, false, true ) ? 'date' : 'set';
			}
			if ( $now !== $date ) {
				self::date_check( $kind, $num, $fid, $date, $now, 'changed_since' );
			}
		} elseif ( $unsure ) {
			self::settle_date( $billing, $kind, $fid, $num, false, $date, $now, $desk, 'unclear_write' );
		}
		return 'set';
	}

	/** The references earlier runs left. How many were set. */
	private static function ref_pass( ZEST_Desk_Billing $billing ): int {
		$was = self::list_of( self::REF_PENDING );
		$p   = $was;
		$set = 0;
		foreach ( $was as $doc_id => $e ) {
			$doc_id = (string) $doc_id;
			if ( self::$writes >= self::PENDING_WRITES || ! self::still_on() || ! self::pass_on() ) {
				break;
			}
			if ( ! is_array( $e ) || '' === self::bill_id( $e['fb_id'] ?? '' ) || '' === trim( (string) ( $e['reference'] ?? '' ) ) || self::temp_like( (string) $e['reference'] ) ) {
				unset( $p[ $doc_id ] );
				continue;
			}
			if ( self::resting( $e ) || isset( self::$seen[ 'ref:' . $doc_id ] ) ) {
				continue;
			}
			$note = static function ( string $why ) use ( $e ): void {
				self::admin_note( 'reference_not_set', (string) ( $e['number'] ?? '' ), (string) ( $e['fb_id'] ?? '' ), $why );
			};
			self::$looks++;
			$st = self::doc_state( $doc_id, (string) $e['fb_id'] );
			if ( 'stop' === $st ) {
				unset( $p[ $doc_id ] );
				$p[ $doc_id ] = $e;
				break;
			}
			if ( 'wait' === $st || 'gone' === $st ) {
				self::$seen[ 'ref:' . $doc_id ] = true;
				unset( $p[ $doc_id ] );
				$w = 'wait' === $st ? self::waited( $e ) : null;
				if ( null !== $w ) {
					$p[ $doc_id ] = $w;
				} else {
					$note( 'wait' === $st
						? __( 'Its document was still not done after 7 days of waiting, so its reference was not set.', 'zorderz' )
						: __( 'Its document is no longer the one sent to the billing system (void, gone, or done another way), so its reference was not set.', 'zorderz' ) );   // sentinel:allow the words "billing system (" in a sentence, no call
				}
				continue;
			}
			if ( 'done' === $st ) {
				if ( ! self::pass_write_ok() ) {
					break;
				}
				self::$seen[ 'ref:' . $doc_id ] = true;
				self::$writes++;
				$had = ! empty( $e['po_set'] );
				$r   = self::put_reference( $billing, $e, true );
				if ( 'failed' !== $r ) {
					$set += $had ? 0 : 1;
					unset( $p[ $doc_id ] );
					if ( 'date' === $r ) {
						$e['po_set']  = true;
						$p[ $doc_id ] = $e;
					}
					continue;
				}
				if ( ZEST_Desk_Billing::OUTCOME_NOT_SENT === $billing->last_outcome() ) {
					break;
				}
			}
			self::$seen[ 'ref:' . $doc_id ] = true;
			$e['tries']                     = (int) ( $e['tries'] ?? 0 ) + 1;
			unset( $p[ $doc_id ] );
			if ( $e['tries'] < self::REF_TRIES ) {
				$p[ $doc_id ] = $e;
				continue;
			}
			$note( 'error' === $st
				? __( 'The desk\'s storage could not read its document after three more tries, so its reference was not set; it still carries the temporary number.', 'zorderz' )
				: __( 'The billing system did not take its reference after three more tries; it still carries the temporary number.', 'zorderz' ) );
		}
		if ( $p !== $was ) {
			update_option( self::REF_PENDING, $p, false );
		}
		return $set;
	}
}
