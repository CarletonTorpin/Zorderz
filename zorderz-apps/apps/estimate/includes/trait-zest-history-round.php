<?php
/**
 * ZEST_History_Round - the comparison of everything this site knows with what the store has confirmed. The first round is the
 * first copy; every later one, 20 hours after the last began, is the daily check, and passes over what the store has.
 *
 *   inv   Commission's copy of the invoices, whole
 *   row   Estimates' own newest row of each billing estimate the store has nothing better of
 *   led   every estimate the assistant's ledger knows: not in the store, a summary; there, but older than the version the
 *         ledger saw, or (once the walk is done) still without its lines, marked to be read by its id
 *
 * The place moves on only after the store has answered for everything before it, so a run that is killed at any moment goes on
 * from there. A document deleted in the billing system before the store ever had it is not copied; one the store has is told so.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_History_Round {

	/** What a row of Estimates' says that the body is made of. */
	private static $row_cols = array( 'id', 'status', 'customer_name', 'customer_org', 'customer_email', 'customer_phone', 'customer_street', 'customer_city', 'customer_state', 'customer_zip',
		'billing_doc_id', 'billing_doc_num', 'billing_cust_id', 'billing_invoice_id', 'billing_status', 'items_json', 'notes', 'terms', 'reference', 'created_at', 'accepted_at', 'accepted_source', 'accepted_by',
		'sent_at', 'converted_invoice_id', 'discount_type', 'discount_value', 'tax_amount', 'shipping_amount', 'doc_type' );

	/** What the ledger says of an estimate that a summary is made of. */
	private static $led_cols = array( 'estimate_id', 'estimate_number', 'customer_id', 'customer_name', 'city', 'est_date', 'amount', 'status_label', 'accepted', 'invoiced', 'vis_state', 'fb_updated' );

	private static function round_on(): string {
		while ( true ) {
			$r = self::$st['round'];
			if ( '' === $r['stage'] ) {
				if ( $r['ended'] > 0 && self::now() < $r['began'] + self::ROUND_REST_S ) {
					return '';
				}
				if ( 0 === $r['began'] || $r['ended'] > 0 ) {
					if ( self::left() < self::$reserve ) {
						return 'time';
					}
					$w = self::ask_store();
					if ( '' !== $w ) {
						return $w;
					}
					$r = self::$st['round'] = array( 'began' => self::now() ) + self::fresh_round( (int) $r['n'] + 1 );
				}
				$next = self::next_stage();
				if ( null === $next ) {
					return 'read';
				}
				if ( 'end' === $next ) {
					self::$st['round']['ended'] = self::now();
					self::$st['checked']        = self::now();
					self::$st['full_at']        = self::now();
					self::save();
					return '';
				}
				if ( 'wait' === $next ) {
					// all but the invoices is done, and Commission is still building its copy. A day later the rest is compared again
					if ( self::now() >= $r['began'] + self::ROUND_REST_S ) {
						self::$st['round'] = array( 'began' => self::now(), 'inv' => 'loading' ) + self::fresh_round( (int) $r['n'] + 1 );
					}
					self::save();
					return '';
				}
				self::$st['round']['stage']  = $next;
				self::$st['round']['cursor'] = 0;
				self::save();
			}
			$stage = self::$st['round']['stage'];
			$part  = 'stage_' . $stage;
			$w     = self::$part();
			if ( '' !== $w ) {
				return $w;
			}
			self::$st['round']['did'][]  = $stage;
			self::$st['round']['inv']    = 'inv' === $stage ? 'done' : self::$st['round']['inv'];
			self::$st['round']['stage']  = '';
			self::$st['round']['cursor'] = 0;
			self::save();
		}
	}

	/** inv | row | led | wait (only the invoices are left, and their copy is not ready) | end; null: not read. */
	private static function next_stage(): ?string {
		$did = self::$st['round']['did'];
		if ( ! in_array( 'inv', $did, true ) ) {
			$s = self::copy_state();
			if ( 'failed' === $s ) {
				return null;
			}
			if ( 'yes' === $s ) {
				return 'inv';
			}
			self::$st['round']['inv'] = $s;
			if ( 'absent' === $s ) {
				self::$st['round']['did'][] = 'inv';
				$did[]                      = 'inv';
			}
		}
		foreach ( array( 'row', 'led' ) as $s ) {
			if ( ! in_array( $s, $did, true ) ) {
				return $s;
			}
		}
		return in_array( 'inv', $did, true ) ? 'end' : 'wait';
	}

	/** The round's place, once the store has answered for everything up to it. */
	private static function at( int $cursor ): void {
		self::$st['round']['cursor'] = $cursor;
		self::save();
	}

	/** An entry as the round sends one. */
	private static function by_round( array $e, string $k, string $from = 'round', int $rev = 0 ): array {
		return $e + array( 'k' => $k, 'from' => $from, 'rev' => $rev, 'a' => '' );
	}

	/** Why a document cannot be sent now, when that is not the document's own doing: the run stops with this; '' when it is. */
	private static function not_its_own( string $why ): string {
		return array( 'reader' => 'reader', 'key' => 'reader', 'people' => 'read' )[ $why ] ?? '';
	}

	/** Collects entries up to a request's size; $flush sends what is there. '' or why it stopped. */
	private static function fill( array &$es, int &$size, ?array $e ): string {
		$n = null === $e ? 0 : strlen( (string) wp_json_encode( $e['w'] ) ) + 1;
		if ( null === $e || ( $es && $size + $n > self::BATCH_BYTES ) ) {
			$w    = self::put( $es );
			$es   = array();
			$size = 0;
			if ( '' !== $w || null === $e ) {
				return $w;
			}
		}
		$es[]  = $e;
		$size += $n;
		return '';
	}

	/** Does the store have this very document already: the same grade, stamp, and words? */
	private static function same( array $e, ?array $r ): bool {
		return null !== $r && $r['sent_at'] > 0 && $r['grade'] === (int) $e['w']['grade'] && $r['stamp'] === (string) $e['w']['fb_updated'] && '' !== $r['doc_print'] && $r['doc_print'] === $e['p'];
	}

	/* ─────────────────────────── the invoices, from Commission's copy ─────────────────────────── */

	/** That copy: yes | loading (its first read through the history has never finished) | absent (not here, or switched off) | failed. */
	private static function copy_state(): string {
		if ( ! class_exists( self::$copies ) || ! is_callable( array( self::$copies, 'copy_state' ) ) ) {
			return 'absent';
		}
		try {
			return (string) self::$copies::copy_state();
		} catch ( \Throwable $e ) {
			return 'failed';
		}
	}

	/** One of its reads; null when it failed. */
	private static function copied( callable $read ): ?array {
		try {
			$r = $read( self::$copies );
			return is_array( $r ) ? $r : null;
		} catch ( \Throwable $e ) {
			self::log( 'the invoice copy could not be read (' . get_class( $e ) . ')' );
			return null;
		}
	}

	private static function stage_inv(): string {
		while ( true ) {
			if ( self::left() < self::$reserve ) {
				return 'time';
			}
			$after = (int) self::$st['round']['cursor'];
			$list  = self::copied( static function ( $c ) use ( $after ) {
				return $c::marks_after( $after, self::INV_LIST );
			} );
			$known = $list ? self::known( 'i', array_column( $list, 'id' ) ) : array();
			if ( null === $list || null === $known ) {
				return 'read';
			}
			if ( ! $list ) {
				return '';
			}
			$ids = array();
			foreach ( $list as $c ) {
				$r = $known[ (string) $c['id'] ] ?? null;
				// one changed here that nothing shows as it is now, and that nobody is to read any more (it was set aside): looked at again
				$again = null !== $r && ZEST_History_Row::unseen( $r ) && ! in_array( $r['want'], array( ZEST_History_Row::READ, ZEST_History_Row::SEND ), true );
				$held  = null !== $r && $r['sent_at'] > 0;
				if ( ( ! $again && null !== $r && self::mark_of( $c['hash'] ) === $r['text_mark'] ) || ( 1 === $c['vis'] && ! $held && ! self::$st['more'] ) ) {
					continue;   // the store has this very text, or it is set aside; or it was deleted before the store ever had it
				}
				$ids[] = (string) $c['id'];
			}
			$w = self::invoices( $ids, 'round', static function ( string $id ) {
				self::at( (int) $id );
			} );
			if ( '' !== $w ) {
				return $w;
			}
			self::at( (int) $list[ count( $list ) - 1 ]['id'] );
			if ( count( $list ) < self::INV_LIST ) {
				return '';
			}
		}
	}

	/**
	 * These invoices from Commission's copy, a request at a time: made ready, sealed, sent. $done( the last id ) once the store has
	 * answered for all of a part. $from: round | mark. '' or why it stopped.
	 */
	private static function invoices( array $ids, string $from, ?callable $done ): string {
		foreach ( array_chunk( array_map( 'strval', $ids ), self::BATCH ) as $part ) {
			$have  = self::copied( static function ( $c ) use ( $part ) {
				return $c::marks( $part );
			} );
			$known = self::known( 'i', $part );
			if ( null === $have || null === $known ) {
				return 'read';
			}
			foreach ( $part as $id ) {
				$ok = self::copy_counts( $id, $have[ $id ] ?? null, $known[ $id ] ?? null, $from );
				if ( null === $ok ) {
					return 'read';
				}
				if ( ! $ok ) {
					unset( $have[ $id ] );
				}
			}
			$todo  = array_values( array_filter( $part, static function ( $id ) use ( $have ) {
				return isset( $have[ $id ] );
			} ) );
			$group = array();
			$bytes = 0;
			foreach ( $todo as $i => $id ) {
				$n   = (int) $have[ $id ]['size'];
				$rev = 'mark' === $from && isset( $known[ $id ] ) ? $known[ $id ]['rev'] : null;
				if ( $n > self::DOC_MAX ) {
					if ( ! self::aside( 'i', $id, self::mark_of( $have[ $id ]['hash'] ), '', 'too_large', $rev ) ) {
						return 'read';
					}
				} else {
					$group[] = $id;
					$bytes  += $n;
				}
				if ( $i === count( $todo ) - 1 || $bytes + (int) $have[ $todo[ $i + 1 ] ]['size'] > self::READ_BYTES ) {
					$w = self::invoice_group( $group, $have, $known, $from );
					if ( '' !== $w ) {
						return $w;
					}
					if ( null !== $done ) {
						$done( $id );
					}
					$group = array();
					$bytes = 0;
				}
			}
		}
		return '';
	}

	/** Is Commission's copy of this invoice to be sent? null: a statement failed. $c: its marks, null when it has none; $r: our row, or null. */
	private static function copy_counts( string $id, ?array $c, ?array $r, string $from ): ?bool {
		if ( 'mark' === $from && null !== $r && ZEST_History_Row::READ === $r['want'] ) {
			$there = null === $c ? '' : ZEST_History_Body::stamp( $c['stamp'] );
			if ( $r['item_stamp'] > max( $r['stamp'], $there ) ) {
				// The billing system has a later version than that copy: the mark stays, and is looked at again in an hour. After two days
				// it is somebody's to look at (when the copy has it, the round takes it by its text all the same).
				$due = self::now() + HOUR_IN_SECONDS - 20;
				$ok  = $r['tries'] >= self::MARK_TRIES ? self::aside( 'i', $id, '', $r['item_stamp'], 'not_in_copy', $r['rev'] )
					: null !== self::change( 'i', array( $id ), static function ( array $row ) use ( $r, $due ) {
						return ZEST_History_Row::READ === $row['want'] && $r['rev'] === $row['rev'] ? array( 'due_at' => $due, 'tries' => $row['tries'] + 1 ) : null;
					} );
				return $ok ? false : null;
			}
			if ( null === $c || self::mark_of( $c['hash'] ) === $r['text_mark'] ) {
				return self::unmark( 'i', $id, $r['rev'] ) ? false : null;   // nothing newer there: the mark is answered
			}
		}
		if ( null === $c || null === $r ) {
			return null !== $c;
		}
		switch ( ZEST_History_Row::copy_of( $r, (int) $c['stored'], ZEST_History_Body::stamp( $c['stamp'] ), self::COPY_LATE_S, 'round' === $from ) ) {
			case 'send':
				return ZEST_History_Row::unseen( $r ) && ! self::true_as_of( 'i', $id, (int) $c['stored'] ) ? null : true;   // stored well after our change: it shows it
			case 'hold':
				$mark = self::mark_of( $c['hash'] );   // passed over, its text noted: only another text of that copy is looked at again
				$ok   = 'mark' === $from && ZEST_History_Row::READ === $r['want'] ? self::unmark( 'i', $id, $r['rev'], $mark ) : self::touch( 'i', $id, $mark );
				return $ok ? false : null;
			case 'ask_send':
				return self::ask_for( $id, $r ) ? true : null;
		}
		return self::ask_for( $id, $r ) ? false : null;
	}

	/** The billing system is asked for this invoice itself (unless it is on its way already). */
	private static function ask_for( string $id, array $r ): bool {
		return in_array( $r['want'], array( ZEST_History_Row::READ, ZEST_History_Row::SEND ), true ) || self::mark( 'i', array( $id => '' ), self::now() );
	}

	private static function invoice_group( array $ids, array $have, array $known, string $from ): string {
		if ( ! $ids ) {
			return '';
		}
		if ( self::left() < self::$reserve ) {
			return 'time';
		}
		$docs = self::copied( static function ( $c ) use ( $ids ) {
			return $c::copies( $ids );
		} );
		$src  = self::source();
		if ( null === $src ) {
			return 'read';   // nobody here can say what its documents mean now
		}
		if ( null === $docs || ! self::contacts( array_map( array( $src, 'client_of' ), $docs ) ) ) {
			return 'read';
		}
		$es   = array();
		$size = 0;
		foreach ( $ids as $id ) {
			$r    = $known[ $id ] ?? null;
			$rev  = null !== $r && 'mark' === $from ? $r['rev'] : null;
			$held = null !== $r && $r['sent_at'] > 0;
			$gone = 1 === (int) $have[ $id ]['vis'];
			$mark = self::mark_of( $have[ $id ]['hash'] );
			$b    = ! isset( $docs[ $id ] ) ? null : ( empty( $docs[ $id ]['_bad'] ) ? $src->read( 'invoice', array( 'vis_state' => (int) $docs[ $id ]['_vis'] ) + $docs[ $id ] ) : ZEST_History_Body::no( 'bad_copy', $id ) );
			unset( $docs[ $id ] );
			if ( null === $b || ( $gone && ! $held && ( empty( $b['ok'] ) || ! self::$st['more'] ) ) ) {
				// gone from that copy this moment; or deleted in the billing system, and the store never had it. Its text is not noted
				// as known: the store may have it all the same, and a later round finds that out
				if ( null !== $rev && ! self::unmark( 'i', $id, $rev ) ) {
					return 'read';
				}
				continue;
			}
			$e = ! empty( $b['ok'] ) ? self::entry( $b['body'], 'copy', $mark ) : $b;
			if ( empty( $e['ok'] ) ) {
				$stop = self::not_its_own( (string) $e['why'] );
				if ( '' !== $stop ) {
					return $stop;
				}
				// (deleted, never sent, and it cannot be made: passed over as well; nobody has to look at that one)
				$ok = $gone && ! $held ? null === $rev || self::unmark( 'i', $id, $rev ) : self::aside( 'i', $id, $mark, ZEST_History_Body::stamp( $have[ $id ]['stamp'] ), (string) $e['why'], $rev );
				if ( ! $ok ) {
					return 'read';
				}
				continue;
			}
			if ( self::same( $e, $r ) ) {   // another text, the same document: it reached the store through another door
				if ( ! ( null !== $rev ? self::unmark( 'i', $id, $rev, $mark ) : self::touch( 'i', $id, $mark ) ) ) {
					return 'read';
				}
				continue;
			}
			$w = self::fill( $es, $size, self::by_round( $e, 'i', $from, (int) $rev ) );
			if ( '' !== $w ) {
				return $w;
			}
		}
		return self::fill( $es, $size, null );
	}

	/* ─────────────────────────── Estimates' own rows ─────────────────────────── */

	private static function stage_row(): string {
		global $wpdb;
		$t    = ZEST_DB::estimates_table();
		$real = ZEST_Desk_Old::real_rows();
		while ( true ) {
			if ( self::left() < self::$reserve ) {
				return 'time';
			}
			$after = (int) self::$st['round']['cursor'];
			$list  = self::rows( $wpdb->prepare( "SELECT id, billing_doc_id AS doc FROM {$t} WHERE id > %d AND {$real} ORDER BY id LIMIT %d", $after, self::ROW_LIST ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the app's own table and its fixed clause for a real row
			if ( ! $list ) {
				return null === $list ? 'read' : '';
			}
			$docs   = array_values( array_unique( array_column( $list, 'doc' ) ) );
			$newest = self::rows( $wpdb->prepare( "SELECT MAX( id ) AS id, billing_doc_id AS doc FROM {$t} WHERE billing_doc_id IN ( " . self::places( $docs ) . " ) AND {$real} GROUP BY billing_doc_id", $docs ) ); // phpcs:ignore WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders -- as above, one %s per id
			$known  = self::known( 'e', $docs );
			if ( null === $newest || null === $known ) {
				return 'read';
			}
			$last  = array_column( $newest, 'id', 'doc' );
			$group = array();
			foreach ( $list as $i => $x ) {
				$doc = (string) $x['doc'];
				$r   = $known[ $doc ] ?? null;
				if ( (int) ( $last[ $doc ] ?? 0 ) === (int) $x['id'] && ZEST_Desk::fb_id_ok( $doc ) && ( null === $r || ( $r['grade'] <= ZEST_History_Body::ROW && ZEST_History_Row::SEND !== $r['want'] ) ) ) {
					$group[] = (int) $x['id'];
				}
				if ( $i === count( $list ) - 1 || count( $group ) >= self::BATCH ) {
					$w = self::row_group( $group, $known );
					if ( '' !== $w ) {
						return $w;
					}
					self::at( (int) $x['id'] );
					$group = array();
				}
			}
			if ( count( $list ) < self::ROW_LIST ) {
				return '';
			}
		}
	}

	private static function row_group( array $ids, array $known ): string {
		if ( ! $ids ) {
			return '';
		}
		if ( self::left() < self::$reserve ) {
			return 'time';
		}
		$t    = ZEST_DB::estimates_table();
		$have = self::columns( $t );
		$rows = null === $have ? null : self::rows( 'SELECT ' . implode( ', ', array_intersect( self::$row_cols, $have ) ) . " FROM {$t} WHERE id IN ( " . implode( ', ', array_map( 'intval', $ids ) ) . ' ) ORDER BY id' );
		$led  = null === $rows ? null : self::ledger( array_column( $rows, 'billing_doc_id' ) );
		if ( null === $led || ! self::contacts( array_column( $rows, 'billing_cust_id' ) ) ) {
			return 'read';
		}
		$es   = array();
		$size = 0;
		foreach ( $rows as $row ) {
			$id   = (string) $row['billing_doc_id'];
			$l    = $led[ $id ] ?? null;
			$r    = $known[ $id ] ?? null;
			$word = ZEST_Desk_Old::history_word( $row, $l );
			$mark = self::mark_of( array_merge( array( 'row', $row, null === $l ? null : array_diff_key( $l, array( 'synced_at' => 1 ) ) ), null === $word ? array() : array( $word ) ) );   // when the ledger read it is no part of what it says
			if ( ( null !== $r && $mark === $r['text_mark'] ) || ( null !== $l && 1 === (int) $l['vis_state'] && ! self::$st['more'] && ! ( null !== $r && $r['sent_at'] > 0 ) ) ) {
				continue;   // looked at already; or deleted in the billing system, and the store never had it
			}
			$b = ZEST_History_Body::from_row( $row, $l );
			$w = self::one_of_ours( $id, ! empty( $b['ok'] ) ? self::entry( $b['body'], 'row', $mark ) : $b, $r, $mark, $es, $size );
			if ( '' !== $w ) {
				return $w;
			}
		}
		return self::fill( $es, $size, null );
	}

	/** One estimate of this site's own copies, made ready ($e): sent, passed over, or set aside. '' or why the run stops. */
	private static function one_of_ours( string $id, array $e, ?array $r, string $mark, array &$es, int &$size ): string {
		if ( empty( $e['ok'] ) ) {
			$stop = self::not_its_own( (string) $e['why'] );
			return '' !== $stop ? $stop : ( self::aside( 'e', $id, $mark, '', (string) $e['why'] ) ? '' : 'read' );
		}
		if ( self::same( $e, $r ) ) {
			return self::touch( 'e', $id, $mark ) ? '' : 'read';
		}
		return self::fill( $es, $size, self::by_round( $e, 'e' ) );
	}

	/* ─────────────────────────── the assistant's ledger ─────────────────────────── */

	private static function ledger_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zana_ledger_estimates';
	}

	/** The ledger of the billing system's estimates: yes | absent | failed. */
	private static function ledger_state(): string {
		$c = self::columns( self::ledger_table() );
		return null === $c ? 'failed' : ( array_diff( self::$led_cols, $c ) ? 'absent' : 'yes' );
	}

	/** Its rows of these estimates, id => row; [] without a ledger; null when it could not be read. It keeps whole-number ids only. */
	private static function ledger( array $ids ): ?array {
		$s   = self::ledger_state();
		$ids = array_filter( array_map( 'strval', $ids ), 'ctype_digit' );
		if ( 'yes' !== $s || ! $ids ) {
			return 'failed' === $s ? null : array();
		}
		$r = self::rows( 'SELECT ' . implode( ', ', array_unique( array_merge( self::$led_cols, array( 'synced_at' ) ) ) ) . ' FROM ' . self::ledger_table() . ' WHERE estimate_id IN ( ' . implode( ', ', array_map( 'intval', $ids ) ) . ' )' );
		return null === $r ? null : array_column( $r, null, 'estimate_id' );
	}

	private static function stage_led(): string {
		global $wpdb;
		$s = self::ledger_state();
		if ( 'yes' !== $s ) {
			return 'failed' === $s ? 'read' : '';
		}
		while ( true ) {
			if ( self::left() < self::$reserve ) {
				return 'time';
			}
			$list = self::rows( $wpdb->prepare( 'SELECT ' . implode( ', ', self::$led_cols ) . ' FROM ' . self::ledger_table() . ' WHERE estimate_id > %d ORDER BY estimate_id LIMIT %d', (int) self::$st['round']['cursor'], self::LED_LIST ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the ledger's fixed table and column names
			if ( null === $list ) {
				return 'read';
			}
			foreach ( array_chunk( $list, self::BATCH ) as $part ) {
				$w = self::led_group( $part );
				if ( '' !== $w ) {
					return $w;
				}
				self::at( (int) $part[ count( $part ) - 1 ]['estimate_id'] );
			}
			if ( count( $list ) < self::LED_LIST ) {
				return self::$st['walk']['done'] > 0 ? self::walk_if_many() : '';
			}
		}
	}

	private static function led_group( array $part ): string {
		$walked = self::$st['walk']['done'] > 0;
		$known  = self::known( 'e', array_column( $part, 'estimate_id' ) );
		if ( null === $known ) {
			return 'read';
		}
		$part = array_filter( $part, static function ( $x ) use ( $known ) {
			return in_array( $known[ (string) $x['estimate_id'] ]['want'] ?? 0, array( ZEST_History_Row::NOTHING, ZEST_History_Row::ASIDE ), true );   // one that waits is on its way
		} );
		if ( ! self::contacts( array_column( $part, 'customer_id' ) ) ) {
			return 'read';
		}
		$es    = array();
		$size  = 0;
		$marks = array();
		foreach ( $part as $x ) {
			$id    = (string) $x['estimate_id'];
			$r     = $known[ $id ] ?? null;
			$held  = null !== $r && $r['sent_at'] > 0;
			$grade = null === $r ? -1 : $r['grade'];
			$stamp = ZEST_History_Body::stamp( $x['fb_updated'] );
			$gone  = 1 === (int) $x['vis_state'];
			if ( $gone && ! $held && ! self::$st['more'] ) {
				continue;   // deleted in the billing system, and the store never had it
			}
			$fresh = '' !== $stamp && $stamp > ( null === $r ? '' : $r['item_stamp'] );   // this version has not been asked for yet
			if ( $held && $grade >= ZEST_History_Body::SENT ) {
				// newer there; or the store has only a change's own lines, and no page brought the document since; or it was changed here,
				// nothing shows how it is now, and nobody is told to look
				if ( ( $fresh && ( $stamp > $r['stamp'] || ( $walked && ZEST_History_Body::SENT === $grade ) ) ) || ( $walked && ZEST_History_Row::unseen( $r ) && ZEST_History_Row::NOTHING === $r['want'] ) ) {
					$marks[ $id ] = $stamp;
				}
				continue;
			}
			if ( $walked && ! $gone && $fresh ) {
				$marks[ $id ] = $stamp;   // the walk did not bring it: its lines are asked for by its id
				if ( $held ) {
					continue;
				}
			}
			if ( $held && ( ZEST_History_Body::ROW === $grade || ( -1 === $grade && 1 === $r['has_lines'] && ! $gone ) ) ) {
				continue;   // Estimates' own row, compared before; or a comparison of everything, and the walk brings it (not one deleted since)
			}
			$mark = self::mark_of( array( 'led', array_intersect_key( $x, array_flip( self::$led_cols ) ) ) );
			if ( null !== $r && $mark === $r['text_mark'] ) {
				continue;
			}
			$b = ZEST_History_Body::from_ledger( $x );
			$w = self::one_of_ours( $id, ! empty( $b['ok'] ) ? self::entry( $b['body'], 'ledger', $mark ) : $b, $r, $mark, $es, $size );
			if ( '' !== $w ) {
				return $w;
			}
		}
		$sent = (bool) $es;
		$w    = self::fill( $es, $size, null );
		if ( '' !== $w ) {
			return $w;
		}
		if ( $marks && $sent ) {
			// the store may have answered that it has them whole (this site's table was lost): nothing to ask for
			$now = self::known( 'e', array_keys( $marks ) );
			if ( null === $now ) {
				return 'read';
			}
			foreach ( $now as $id => $r ) {
				if ( $r['sent_at'] > 0 && $r['grade'] >= ZEST_History_Body::WHOLE && $r['stamp'] >= $marks[ $id ] ) {
					unset( $marks[ $id ] );
				}
			}
		}
		return self::mark( 'e', $marks, self::now() + self::ID_KNOWN_S ) ? '' : 'read';
	}
}
