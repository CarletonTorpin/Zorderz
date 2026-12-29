<?php
/**
 * ZEST_Desk_Catchup_Accept - an estimate the customer approved on the desk's own page: marked accepted in the billing
 * system, and stamped on its row in Estimates (which announces it once).
 *
 * Only the version the customer approved is ever marked. What the billing system holds, and what Estimates' row holds, are
 * each compared with it first; one that has changed since is left alone and a person is told. The approval itself, on the
 * desk, always stands.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_Desk_Catchup_Accept {

	/* ─────────────────────────── the approvals that wait ─────────────────────────── */

	/** Passes the waiting approvals on, one by one; those put off last time come last. */
	private static function accept_pass( ZEST_Desk_Billing $billing, array &$out ): void {
		if ( self::left() < self::CLAIM_MIN_S || ! self::store_ok() ) {
			return;
		}
		$q = self::gate( 'fb.accept_queue', array( 'limit' => 25 ) );
		if ( empty( $q['ok'] ) ) {
			$err = (string) ( $q['error'] ?? '' );
			if ( in_array( $err, self::TRANSPORT, true ) ) {
				$out['why'] = in_array( $out['why'], array( '', 'no_progress' ), true ) ? 'store_unreachable' : $out['why'];
			} else {
				self::log( 'the store did not answer with the approvals (' . substr( (string) preg_replace( '/[^a-z_]/', '', $err ), 0, 30 ) . ').' );
			}
			return;
		}
		$later = array_filter( self::list_of( self::ACCEPT_LATER ), static function ( $t ) {
			return (int) $t > time() - 86400;
		} );
		$mw    = self::list_of( self::ACCEPT_MW );
		$was   = array( $later, $mw );
		$items = array();
		foreach ( array_values( (array) ( $q['result']['items'] ?? array() ) ) as $i => $it ) {
			if ( is_array( $it ) && 1 === preg_match( self::DOC_ID, (string) ( $it['id'] ?? '' ) ) ) {
				$items[] = array( isset( $later[ $it['id'] ] ) ? 1 : 0, (int) ( $later[ $it['id'] ] ?? 0 ), $i, $it );
			}
		}
		usort( $items, static function ( $a, $b ) {
			return array( $a[0], $a[1], $a[2] ) <=> array( $b[0], $b[1], $b[2] );
		} );
		$items = array_column( $items, 3 );
		$bad   = 0;
		try {
			foreach ( $items as $k => $it ) {
				if ( ! self::still_on() ) {
					$out['why'] = 'off';
					return;
				}
				if ( self::left() < self::CLAIM_MIN_S ) {
					$out['why'] = 'budget';
					return;
				}
				$id = (string) $it['id'];
				$r  = self::accept_one( $billing, $it, $mw );
				switch ( $r ) {
					case 'budget':
						$out['why'] = 'budget';
						return;
					case 'store':
						$out['why'] = 'store_unreachable';
						return;
					case 'later':
					case 'down':
						$out['accept_later']++;
						$later[ $id ] = time();
						if ( 'down' === $r ) {
							$out['why'] = 'billing_down';
						}
						if ( 'down' === $r || ++$bad >= 2 ) {
							// It does not answer: the rest wait, but their rows are stamped by the rows' own pass.
							self::pend_rest( array_slice( $items, $k + 1 ) );
							return;
						}
						continue 2;
				}
				unset( $later[ $id ], $mw[ $id ] );
				$bad = 0;
				$out[ 'done' === $r ? 'accepted' : 'accept_failed' ]++;
				$out['accept_manual'] += 'manual' === $r ? 1 : 0;
			}
		} finally {
			if ( $later !== $was[0] ) {
				update_option( self::ACCEPT_LATER, array_slice( $later, -100, null, true ), false );
			}
			if ( $mw !== $was[1] ) {
				update_option( self::ACCEPT_MW, array_slice( $mw, -100, null, true ), false );
			}
		}
	}

	/**
	 * One approval. done | failed | manual (its document was entered by hand: a person marks it) | later (not clear: tried
	 * again) | down (the billing system was not reached) | budget | store (the store did not take the answer).
	 *
	 * @param array $mw Desk id => the date read just before a status write that was not plainly answered.
	 */
	private static function accept_one( ZEST_Desk_Billing $billing, array $it, array &$mw ): string {
		$id  = (string) $it['id'];
		$num = (string) ( $it['number'] ?? '' );
		$fid = self::bill_id( $it['fb_id'] ?? '' );
		if ( '' === $fid ) {
			return self::accepted( $id, $num, 'failed', 'manual' ) ? 'manual' : 'store';
		}
		if ( ! self::write_ok() ) {
			return 'budget';
		}
		$t    = (int) floor( min( (float) self::REQ_S, ( self::left() - self::STORE_S - self::MARGIN_S ) / 5 ) );
		$cur  = $billing->estimate( $fid, max( 2, $t ), true );
		// Deleted there: its own "not found", or the estimate itself, answered as deleted (one that already reads accepted is recorded so)
		$gone = null === $cur ? $billing->last_not_found() : ! empty( $cur['gone'] ) && ! $billing->reads_accepted( $cur );
		$down = null === $cur && ZEST_Desk_Billing::OUTCOME_NOT_SENT === $billing->last_outcome();
		$old  = self::is_linked_no( $num );

		$held   = false;
		$row_ok = null;
		$row_id = 0;
		if ( ! $gone ) {
			// Is it still what the customer approved: there, and on Estimates' row?
			$ap       = self::approved_of( $id, $fid, $old );
			$there_ok = null;
			if ( null !== $ap ) {
				$row_ok = $ap['skip'] ? true : self::row_same( $id, $fid, $ap['body'], $row_id );
				if ( null !== $cur ) {
					$there_ok = $ap['skip'] ? true : self::part( 'old' )::fb_still( $ap['cents'], $ap['seen'], $cur['raw'], $old );
				}
			}
			if ( null === $row_ok || null === $there_ok ) {
				if ( true === $row_ok ) {
					self::desk_stamp( $fid, $num, $id, $row_id );
				}
				return $down ? 'down' : 'later';
			}
			$held = ! ( $there_ok && $row_ok );
		}

		if ( null !== $cur && $billing->reads_accepted( $cur ) ) {
			$say = array( 'done', $held ? 'changed_since' : '' );
			if ( isset( $mw[ $id ] ) ) {
				// An earlier write of the app's did land after all: did it move the date?
				$before = self::ymd( $mw[ $id ] );
				self::settle_date( $billing, 'estimate', $fid, $num, false, $before, $cur['date'], '' === $before && ! $old ? self::want_of( $id ) : '', 'unclear_write', $old );
			}
		} elseif ( $gone ) {
			$say = array( 'failed', 'not_found' );
		} elseif ( $held ) {
			$say = array( 'failed', 'changed_since' );
		} else {
			if ( ! self::write_ok() ) {
				return 'budget';
			}
			unset( $mw[ $id ] );   // it does not read accepted: whatever was sent before did not land
			$t   = (int) floor( min( (float) self::REQ_S, ( self::left() - self::STORE_S - self::MARGIN_S ) / 4 ) );
			$r   = $billing->with_timeout( max( 2, $t ), static function ( $b ) use ( $fid ) {
				return $b->mark_accepted( $fid );
			} );
			$say = self::accept_answer( $billing, $r, $cur, $id, $num, $fid, $old );
			if ( null === $say ) {
				if ( $r['sent_unclear'] ) {
					$mw[ $id ] = $cur['date'];
				}
				self::desk_stamp( $fid, $num, $id, $row_id );
				return ! $r['answered'] && ZEST_Desk_Billing::OUTCOME_NOT_SENT === $billing->last_outcome() ? 'down' : 'later';
			}
		}
		if ( ! self::accepted( $id, $num, $say[0], $say[1] ) ) {
			return 'store';
		}
		if ( 'not_found' === $say[1] ) {
			self::row_unpend( $id );
			$here = self::rows_kept() ? self::accept_row( $fid ) : null;
			self::admin_note( 'estimate_gone', $num, $fid, null !== $here && ! empty( $here['accepted_at'] )
				? __( 'The billing system no longer has this estimate, so it was not marked accepted there. The customer approved it on the desk, so it stays accepted here.', 'zorderz' )
				: __( 'The billing system no longer has this estimate, so it was neither marked accepted there nor recorded as accepted here.', 'zorderz' ) );
		} elseif ( $held ) {
			if ( true === $row_ok ) {
				self::desk_stamp( $fid, $num, $id, $row_id );
			}
			self::approved_changed( $num, $fid, $id, 'done' === $say[0] );
		} else {
			self::desk_stamp( $fid, $num, $id, $row_id );
			if ( ! $old ) {
				self::agreement_after_accept( $id, $num, $fid, self::bill_no( $it['fb_number'] ?? '' ) );
			}
		}
		return $say[0];
	}

	/** What the billing system made of a mark, as [ done | failed, note ]; null: not clear. Its date is settled on the way. */
	private static function accept_answer( ZEST_Desk_Billing $billing, array $r, array $cur, string $id, string $num, string $fid, bool $old ): ?array {
		if ( $r['put_ok'] || ( $r['verified'] && $r['sent_unclear'] ) ) {
			self::settle_date( $billing, 'estimate', $fid, $num, $r['put_ok'], $cur['date'], $r['date'], '' === $cur['date'] && ! $old ? self::want_of( $id ) : '', $r['put_ok'] ? 'no_read_before' : 'unclear_write', $old );
		}
		if ( $r['verified'] ) {
			return array( 'done', '' );
		}
		if ( $r['gone'] ) {
			return array( 'failed', 'not_found' );
		}
		return ( $r['put_ok'] || $r['refused'] ) && $r['read_back'] ? array( 'failed', 'not_verified' ) : null;
	}

	/** Approvals this run did not come to: their rows are stamped here all the same, by the rows' own pass. */
	private static function pend_rest( array $items ): void {
		foreach ( self::rows_kept() ? $items : array() as $it ) {
			$id  = (string) $it['id'];
			$fid = self::bill_id( $it['fb_id'] ?? '' );
			if ( '' !== $fid && ! isset( self::$seen[ 'row:' . $id ] ) ) {
				self::row_pend( $id, $fid, (string) ( $it['number'] ?? '' ) );
			}
		}
	}

	/** The store told of one approval's result. true: taken, or it has moved on by itself since. */
	private static function accepted( string $id, string $num, string $result, string $note ): bool {
		$args = array( 'id' => $id, 'result' => $result );
		if ( '' !== $note ) {
			$args['note'] = $note;
		}
		$r = self::gate( 'fb.accepted', $args );
		if ( ! empty( $r['ok'] ) ) {
			self::log( 'done' === $result ? $num . ' is accepted in the billing system.' : $num . ' was not marked accepted in the billing system (' . $note . '); the desk\'s approval stands.' );   // sentinel:allow the words "billing system (" in a sentence, no call
			return true;
		}
		if ( 'bad_state' === (string) ( $r['error'] ?? '' ) ) {
			return true;
		}
		self::log( 'the store did not take fb.accepted for ' . $num . '.' );
		return false;
	}

	/* ─────────────────────────── is it still what the customer approved? ─────────────────────────── */

	/** Is this the number of a record that stands for one of the billing system's own documents? Its month is none of a year's. */
	private static function is_linked_no( string $num ): bool {
		$old = self::part( 'old', 'is_linked_number' );
		if ( '' !== $old ) {
			return (bool) $old::is_linked_number( $num );
		}
		$month = 1 === preg_match( self::TEMP, $num ) ? (int) substr( $num, 7, 2 ) : 1;
		return $month < 1 || $month > 12;
	}

	/**
	 * What the customer approved: { skip, body, seen, cents }; skip: its record says nothing to compare with. null: it could
	 * not be read (or nothing here can compare), so nothing is marked on a guess.
	 */
	private static function approved_of( string $doc_id, string $fid, bool $linked ): ?array {
		$old = self::part( 'old', 'fb_still' );
		if ( '' === $old || ! method_exists( $old, 'approved_seen' ) || ! self::store_ok() ) {
			return null;
		}
		$g    = self::gate( 'doc.get', array( 'id' => $doc_id ) );
		$body = ! empty( $g['ok'] ) ? self::unseal( $g['result']['body'] ?? '' ) : null;
		if ( ! is_array( $body ) ) {
			return null;
		}
		$is   = $old::old_of_body( $body );
		$skip = $linked ? null === $is || 'estimate' !== (string) $is['kind'] || (string) $is['id'] !== $fid : null !== $is;
		return array( 'skip' => $skip, 'body' => $body, 'seen' => $skip ? array() : $old::approved_seen( $doc_id, $body ), 'cents' => $skip ? 0 : $old::seen_cents( $body ) );
	}

	/** Does Estimates' row still hold what the customer approved? null: it cannot be told now. $row_id: the row that does. */
	private static function row_same( string $doc_id, string $fid, array $body, ?int &$row_id = null ): ?bool {
		$row_id = 0;
		if ( ! self::rows_kept() ) {
			return true;
		}
		$old = self::part( 'old', 'row_still' );
		if ( '' === $old ) {
			return null;
		}
		$is = $old::old_of_body( $body );
		if ( null === $is ) {
			$row = self::accept_row( $fid );
			return null === $row || ! empty( $row['accepted_at'] ) ? true : $old::row_holds( $row, $old::seen_cents( $body ), $old::approved_seen( $doc_id, $body ) );
		}
		if ( 'estimate' !== (string) $is['kind'] || (string) $is['id'] !== $fid ) {
			return true;
		}
		return $old::row_still( $fid, $old::seen_cents( $body ), $old::approved_seen( $doc_id, $body ), true, $row_id );
	}

	/** Is it accepted in the billing system already, as far as this site knows? */
	private static function accepted_there( array $doc, string $fid ): bool {
		if ( 'done' === (string) ( $doc['fb_accept'] ?? '' ) ) {
			return true;
		}
		$old = self::part( 'old', 'fb_copy_accepted' );
		try {
			return '' !== $old && $old::fb_copy_accepted( $fid );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** The note for a person when an approved estimate has changed since, worded by what is accepted where. */
	private static function approved_changed( string $num, string $fid, string $doc_id, bool $there ): void {
		$row  = self::rows_kept() ? self::accept_row( $fid ) : null;
		$here = null !== $row && ! empty( $row['accepted_at'] );
		if ( $here ) {
			$words = $there
				? __( 'The customer approved this estimate as it was sent from the desk, and it is accepted here. It has changed since; the billing system already shows it accepted. It waits for a person.', 'zorderz' )
				: __( 'The customer approved this estimate as it was sent from the desk, and it is accepted here. It has changed since, so it was not marked accepted in the billing system; it waits for a person.', 'zorderz' );
		} else {
			$words = $there
				? __( 'The customer approved this estimate as it was sent from the desk. It has changed since, so it was not marked accepted here; the billing system already shows it accepted. It waits for a person.', 'zorderz' )
				: __( 'The customer approved this estimate as it was sent from the desk. It has changed since, so it was not marked accepted, here or in the billing system; it waits for a person.', 'zorderz' );
		}
		self::admin_note( 'approved_changed', $num, $fid, $words, $doc_id );
	}

	/** An approval held back there, whose row was stamped here since: the note says so. */
	private static function held_note_again( array $doc, string $num, string $fid ): void {
		if ( '' !== (string) ( $doc['approved_at'] ?? '' ) && 'changed_since' === (string) ( $doc['fb_note'] ?? '' ) && 1 === preg_match( self::DOC_ID, (string) ( $doc['id'] ?? '' ) ) ) {
			self::approved_changed( $num, $fid, (string) $doc['id'], self::accepted_there( $doc, $fid ) );
		}
	}

	/* ─────────────────────────── the stamp on Estimates' row ─────────────────────────── */

	/** The row stamped now, or put on the list for a later run. */
	private static function desk_stamp( string $fid, string $num, string $doc_id, int $row_id = 0 ): void {
		self::$seen[ 'row:' . $doc_id ] = true;
		if ( ! self::rows_kept() ) {
			return;
		}
		$st = self::stamp_accepted( $fid, $num, $doc_id, $row_id );
		if ( 'no_row' === $st && self::is_linked_no( $num ) ) {
			self::log( $num . ' was approved on the desk; Estimates has no row of estimate ' . $fid . ' to stamp.' );
			return;
		}
		if ( ! in_array( $st, array( 'stamped', 'held' ), true ) ) {
			self::row_pend( $doc_id, $fid, $num );
		}
	}

	/**
	 * Estimates' row stamped accepted, by the customer (ZEST_Accept_Watch::stamp() does it once and announces it once).
	 * stamped | held (it changed since it was approved) | no_row | later (no time left) | failed.
	 *
	 * @param string $doc_id The desk's estimate, when its row may still have to be added first.
	 * @param int    $row_id The very row that holds what was approved, when it is known.
	 */
	private static function stamp_accepted( string $fid, string $num, string $doc_id = '', int $row_id = 0 ): string {
		if ( '' === self::bill_id( $fid ) || ! self::rows_kept() || '' === self::part( 'watch', 'stamp' ) ) {
			return 'failed';
		}
		try {
			$row = self::accept_row( $fid );
			if ( null === $row && '' !== $doc_id && ! self::is_linked_no( $num ) ) {
				if ( ! self::store_ok() ) {
					return 'later';
				}
				$r = self::settle_from_store( $doc_id, $fid );
				if ( 'settled' === $r || 'held' === $r ) {
					return 'settled' === $r ? 'stamped' : 'held';
				}
				$row = self::accept_row( $fid );
			}
			if ( null === $row ) {
				return $row_id > 0 ? 'failed' : 'no_row';
			}
			if ( ! empty( $row['accepted_at'] ) ) {
				return 'stamped';
			}
			if ( self::left() < self::CREATE_MIN_S ) {
				return 'later';
			}
			return self::stamp_row( $row, $row_id, $num ) ? 'stamped' : 'failed';
		} catch ( \Throwable $e ) {
			self::log( 'the approval of ' . $num . ' could not be stamped on its row (' . get_class( $e ) . ').' );
			return 'failed';
		}
	}

	/** One row stamped; true when it is accepted now, by this or by anything else. */
	private static function stamp_row( array $row, int $row_id, string $num ): bool {
		global $wpdb;
		if ( $row_id > 0 && $row_id !== (int) $row['id'] ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}zest_estimates WHERE id = %d", $row_id ), ARRAY_A );
			if ( ! is_array( $row ) ) {
				return false;
			}
		}
		$watch = self::part( 'watch', 'stamp' );
		$first = $watch::stamp( $row, 'desk', 0 );
		self::follow_ups_changed();
		$at    = (string) $wpdb->get_var( $wpdb->prepare( "SELECT accepted_at FROM {$wpdb->prefix}zest_estimates WHERE id = %d", (int) $row['id'] ) );
		self::log( $num . ' (row ' . (int) $row['id'] . '): approved on the desk; ' . ( $first ? 'stamped accepted and announced.' : ( '' !== $at ? 'accepted already.' : 'not stamped.' ) ) );
		return '' !== $at;
	}

	/* ─────────────────────────── an older estimate, sent again from the desk ─────────────────────────── */

	/**
	 * Cron zest_desk_old_accept ( the estimate's id in the billing system, try ): a customer approved an older estimate that
	 * was sent again from the desk, so its row is stamped within minutes, whether or not the line is on. Nothing is asked of
	 * the billing system here. Tried OLD_ACCEPT_TRIES times.
	 */
	public static function old_accept( $fb_id = '', $try = 0 ): void {
		$fid = self::bill_id( $fb_id );
		$try = (int) $try;
		if ( '' === $fid || '' === self::part( 'old' ) || ! self::rows_kept() ) {
			return;
		}
		$lock = '_zest_desk_old_accept_' . md5( $fid );
		$mine = self::take_named( $lock, self::OLD_ACCEPT_LOCK_S );
		if ( '' === $mine ) {
			return;
		}
		try {
			$again = self::old_accept_now( $fid );
		} catch ( \Throwable $e ) {
			$again = true;
			self::log( 'the approval of estimate ' . $fid . ' was not stamped (' . get_class( $e ) . ').' );
		} finally {
			self::drop_named( $lock, $mine );
		}
		if ( $again && $try + 1 < self::OLD_ACCEPT_TRIES ) {
			wp_schedule_single_event( time() + self::OLD_ACCEPT_RETRY_S, self::OLD_ACCEPT_HOOK, array( $fid, $try + 1 ) );
		}
	}

	/** true: to be tried again in a few minutes. */
	private static function old_accept_now( string $fid ): bool {
		$old = self::part( 'old' );
		$doc = null;
		$num = '';
		foreach ( (array) $old::linked_numbers( 'estimate', $fid ) as $n ) {
			$f = self::gate( 'doc.find', array( 'number' => (string) $n ) );
			if ( ! empty( $f['ok'] ) && is_array( $f['result']['doc'] ?? null ) ) {
				$doc = $f['result']['doc'];
				$num = (string) $n;
				break;
			}
			if ( empty( $f['ok'] ) && 'not_found' !== (string) ( $f['error'] ?? '' ) ) {
				return true;
			}
		}
		if ( null === $doc ) {
			self::log( 'no desk record of estimate ' . $fid . '; its approval is not stamped.' );
			return false;
		}
		$id = (string) ( $doc['id'] ?? '' );
		$g  = self::gate( 'doc.get', array( 'id' => $id ) );
		if ( empty( $g['ok'] ) ) {
			return in_array( (string) ( $g['error'] ?? '' ), self::TRANSPORT, true );
		}
		$row  = is_array( $g['result']['doc'] ?? null ) ? $g['result']['doc'] : array();
		$body = self::unseal( $g['result']['body'] ?? '' );
		$is   = is_array( $body ) ? $old::old_of_body( $body ) : null;
		if ( 'estimate' !== (string) ( $row['kind'] ?? '' ) || 'void' === (string) ( $row['status'] ?? '' ) || null === $is || 'estimate' !== (string) $is['kind'] || (string) $is['id'] !== $fid ) {
			self::log( $num . ' is not the desk record of estimate ' . $fid . '; nothing stamped.' );
			return false;
		}
		if ( '' === (string) ( $row['approved_at'] ?? '' ) ) {
			self::log( $num . ' is not approved on the desk; nothing stamped.' );
			return false;
		}
		if ( 'failed' === (string) ( $row['fb_accept'] ?? '' ) && 'not_found' === (string) ( $row['fb_note'] ?? '' ) ) {
			self::log( 'the billing system no longer has the estimate of ' . $num . '; nothing stamped.' );
			return false;
		}
		$row_id = 0;
		$same   = self::row_same( $id, $fid, $body, $row_id );
		if ( null === $same ) {
			self::log( 'the row of ' . $num . ' could not be read just now; its approval is stamped later.' );
			return true;
		}
		if ( false === $same ) {
			self::approved_changed( $num, $fid, $id, self::accepted_there( $row, $fid ) );
			return false;
		}
		$here = self::accept_row( $fid );
		if ( null === $here ) {
			self::log( $num . ' was approved on the desk; Estimates has no row of estimate ' . $fid . ' to stamp.' );
			return $row_id > 0;
		}
		if ( ! empty( $here['accepted_at'] ) ) {
			return false;
		}
		if ( '' === self::part( 'watch', 'stamp' ) || ! self::stamp_row( $here, $row_id, $num ) ) {
			return true;
		}
		self::held_note_again( $row, $num, $fid );
		return false;
	}
}
