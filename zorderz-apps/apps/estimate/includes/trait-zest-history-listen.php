<?php
/**
 * ZEST_History_Listen - a document made ready for the store, whatever door it came through, and the two listeners.
 *
 *   on_http()   after every HTTP request this site made: an estimate or invoice the billing system has just taken a change to
 *   on_items()  the ledger hands over a page it has read, after its own row is written and Commission has stored it
 *
 * The listeners run inside somebody's save, and inside the ledger's pass. They ask nothing of the network: what they hear is
 * sealed into the outbox, or marked to be read, and the job sends it.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_History_Listen {

	/* ─────────────────────────── a document made ready ─────────────────────────── */

	/** May something be locked now: the checked key, on the site it was checked for, and gate codes can be found? */
	private static function may_seal(): bool {
		$no = self::trouble();
		if ( '' !== $no ) {
			self::pause_itself( $no );   // (nothing when it is paused already)
			return false;
		}
		return class_exists( 'ZEST_Sealed' ) && ZEST_Sealed::on();
	}

	/** A body made ready: { ok, w: the item, p: the mark of what it says, c: its codes, m: its text's mark }, or { ok: false, why }. */
	private static function entry( array $body, string $source, string $mark ): array {
		$people = self::people();
		if ( null === $people ) {
			return ZEST_History_Body::no( 'people' );   // the list could not be read: never sent without the codes it has
		}
		$w = ZEST_History_Body::wire( $body, $source, self::$contacts[ $body['client_id'] ] ?? array(), $people, self::kid(), gmdate( 'Y-m-d\TH:i:s\Z', self::now() ) );
		return empty( $w['ok'] ) ? $w : array( 'ok' => true, 'w' => $w['item'], 'p' => $w['print'], 'c' => $w['codes'], 'm' => $mark );
	}

	/** The salesperson codes in use here (code => true): the only ones that go into a readable column; null when they could not be read. */
	private static function people(): ?array {
		if ( null === self::$people ) {
			$all = array_fill_keys( array_filter( array_map( static function ( $p ) {
				return strtoupper( (string) ( $p['initials'] ?? '' ) );
			}, ZEST_Desk::people_for() ) ), true );
			if ( ! $all && ZEST_Desk::uses_codes() ) {   // a business that gives nobody a code has none; one that does has a list that failed
				return null;
			}
			self::$people = $all;
		}
		return self::$people;
	}

	/** The client list's email and phones of these customers, read once; true also when there is no such list here; false when it could not be read. */
	private static function contacts( array $ids ): bool {
		$ask = array();
		foreach ( $ids as $id ) {
			$id = (string) $id;
			if ( '' !== $id && ctype_digit( $id ) && ! isset( self::$contacts[ $id ] ) ) {
				$ask[ $id ] = (int) $id;
			}
		}
		$c = $ask && class_exists( 'ZEST_Client_Index' ) ? self::columns( ZEST_Client_Index::table() ) : array();
		if ( ! $c ) {
			return null !== $c;
		}
		self::$contacts = count( self::$contacts ) > 2000 ? array() : self::$contacts;
		$r              = self::rows( 'SELECT client_id, email, mob_phone, home_phone, bus_phone FROM ' . ZEST_Client_Index::table() . ' WHERE client_id IN ( ' . implode( ', ', $ask ) . ' )' );
		if ( null === $r ) {
			return false;
		}
		self::$contacts += array_fill_keys( array_keys( $ask ), array() );
		foreach ( $r as $x ) {
			self::$contacts[ (string) $x['client_id'] ] = array( 'email' => (string) $x['email'], 'phone' => (string) $x['mob_phone'], 'phone_home' => (string) $x['home_phone'], 'phone_work' => (string) $x['bus_phone'] );
		}
		return true;
	}

	/**
	 * The billing system's own objects into the outbox: the walk's page, one read by its id, the ledger's page, the answer to a
	 * change. The same text or an older version: nothing. $source: walk | id | hook | http. $sent: the lines a change carried. $asked:
	 * the stamp it was read for. $till: nothing more is sealed after that time, nor past $most: what is newer then gets a mark.
	 * $left: when it left the billing system at the latest.
	 *
	 * @return array|null counts { queued, marked, same, partial, aside }; null when a statement failed
	 */
	private static function offer( string $k, array $docs, string $source, ?array $sent, string $asked = '', float $till = 0.0, int $most = PHP_INT_MAX, int $left = 0 ): ?array {
		$out  = array( 'queued' => 0, 'marked' => 0, 'same' => 0, 'partial' => 0, 'aside' => 0 );
		$src  = self::source();
		$kind = self::KINDS[ $k ];
		if ( null === $src ) {
			return $out;
		}
		// a page of a list left the billing system no longer ago than this; the answer to a change is as new as can be
		$left = 'http' === $source ? 0 : ( $left > 0 ? $left : self::now() - self::COPY_LATE_S );
		$by   = array();
		foreach ( $docs as $d ) {
			$id = is_array( $d ) ? $src->id_of( $kind, $d ) : '';
			if ( '' !== $id ) {
				$by[ $id ] = $d;   // a page that repeats an id: the later one
			}
		}
		$known = self::known( $k, array_keys( $by ) );
		if ( null === $known ) {
			return null;
		}
		$todo = array();
		foreach ( $by as $id => $d ) {
			$id = (string) $id;
			$r  = $known[ $id ] ?? null;
			if ( null !== $r && ZEST_History_Row::unseen( $r ) && in_array( $source, array( 'hook', 'walk' ), true ) && ! self::true_as_of( $k, $id, $left ) ) {
				return null;   // read well after the change heard here: it shows it as it is now
			}
			$stamp = $src->stamp_of( $d );
			$json  = (string) wp_json_encode( $d );
			$mark  = self::mark_of( $json );
			$held  = null !== $r && $r['sent_at'] > 0;
			$waits = null !== $r && ZEST_History_Row::SEND === $r['want'];
			$has   = null === $r ? '' : max( $held && $r['grade'] >= ZEST_History_Body::SENT ? $r['stamp'] : '', $waits ? $r['item_stamp'] : '' );
			if ( ( null !== $r && $mark === $r['text_mark'] ) || ( '' !== $stamp && $stamp < $has ) || ( $src->deleted( $d ) && ! $held && ! $waits ) ) {
				$out['same']++;   // (or deleted in the billing system, and the store never had it)
				continue;
			}
			$todo[ $id ] = array( $d, $stamp, $mark, '' === $has || $stamp > $has, $waits, 'hook' === $source && strlen( $json ) > self::BIG_JSON );
		}
		if ( ! $todo ) {
			return $out;
		}
		$can = self::may_seal();
		if ( $can && ! self::contacts( array_map( static function ( $t ) use ( $src ) {
			return $src->client_of( $t[0] );
		}, $todo ) ) ) {
			return null;
		}
		$marks = array();
		foreach ( $todo as $id => $t ) {
			$id = (string) $id;
			list( $d, $stamp, $mark, $newer, $waits, $big ) = $t;
			if ( $big || ! $can || $out['queued'] >= $most || ( $till > 0 && self::clock() >= $till ) || ( ! $waits && self::box() >= self::BOX_MAX ) ) {
				if ( $newer ) {
					$marks[ $id ] = $stamp;   // (the same version in other words is left to the next page: a ledger being filled anew never becomes thousands of reads)
				}
				continue;
			}
			$b = $src->read( $kind, $d, $sent );
			$e = ! empty( $b['ok'] ) ? self::entry( $b['body'], $source, $mark ) : $b;
			if ( empty( $e['ok'] ) ) {
				if ( 'partial' === $e['why'] ) {
					$out['partial']++;
					if ( $newer && 'id' !== $source ) {
						$marks[ $id ] = $stamp;
					}
				} elseif ( 'people' === $e['why'] && in_array( $source, array( 'walk', 'id' ), true ) ) {
					return null;   // the job's own reads: the run stops, and the same page is read again
				} elseif ( '' !== self::not_its_own( (string) $e['why'] ) ) {
					$marks[ $id ] = $stamp;
				} else {
					$out['aside']++;
					if ( ! self::aside( $k, $id, $mark, max( $stamp, $asked ), (string) $e['why'], isset( $known[ $id ] ) ? $known[ $id ]['rev'] : null ) ) {
						return null;
					}
				}
				continue;
			}
			if ( self::same( $e, $known[ $id ] ?? null ) ) {
				$out['same']++;
				if ( ! self::touch( $k, $id, $mark ) ) {
					return null;
				}
				continue;
			}
			$n = self::queue( $k, $e, $asked, $left );
			if ( null === $n ) {
				return null;
			}
			$out['queued'] += $n;
		}
		$out['marked'] = count( $marks );
		return self::mark( $k, $marks, self::now() + ( 'i' === $k ? 0 : self::ID_WAIT_S ) ) ? $out : null;
	}

	/* ─────────────────────────── the listeners ─────────────────────────── */

	/** WordPress' word after each request it made, from any app here. Nothing is returned, and $response is only read. */
	public static function on_http( $response, $context = '', $class = '', $args = array(), $url = '' ): void {
		if ( self::$deaf || ! is_string( $url ) || ! is_array( $args ) || ! in_array( strtoupper( (string) ( is_string( $args['method'] ?? null ) ? $args['method'] : 'GET' ) ), array( 'POST', 'PUT', 'PATCH' ), true ) || 0 === strpos( $url, ZEST_Docs_Gate::url() . '/' ) ) {
			return;
		}
		$src = self::source();
		if ( null === $src ) {
			return;
		}
		self::beside( static function () use ( $src, $response, $args, $url ) {
			$c = $src->change( $url, $args, $response, self::BIG_JSON );
			if ( null !== $c ) {
				self::heard( 'invoice' === $c['kind'] ? 'i' : 'e', (string) $c['id'], $c['doc'], $c['sent'] );
			}
		} );
	}

	/** The billing system took a change to this document. $doc: how it says it is now, or null when it did not say. */
	private static function heard( string $k, string $id, ?array $doc, ?array $sent ): void {
		$due = self::now() + self::OWN_READ_S;   // what is held is known to be behind, and nobody else may bring it
		$own = static function ( string $mark ) use ( $k, $id ): bool {
			$now = self::now();
			return null !== self::change( $k, array( $id ), static function ( array $r ) use ( $mark, $now ) {
				return ZEST_History_Row::changed_here( $r, $mark, $now );
			}, false );   // no row: nothing is held of it, and nothing has to be said
		};
		if ( '' === $id ) {
			return;
		}
		$own( '' );   // first: whatever fails from here on, what is held is not taken for the document as it is now
		if ( null === $doc || self::$sealed >= self::HEAR_SEALS ) {
			if ( ! self::mark( $k, array( $id => '' ), $due ) || ! $own( '' ) ) {
				throw new \RuntimeException( 'mark' );
			}
			return;
		}
		$whole = is_array( $doc['lines'] ?? null ) && $doc['lines'];
		$r     = self::offer( $k, array( $doc ), 'http', $whole ? null : $sent );
		if ( null === $r || ! $own( $whole ? self::mark_of( (string) wp_json_encode( $doc ) ) : '' ) ) {
			throw new \RuntimeException( 'offer' );
		}
		// Not its whole answer, or it could not be locked just now: how it is now is read by its id, after what waits of it. Whatever
		// its stamp says: that may not have moved
		if ( ( ! $whole || 0 === $r['queued'] + $r['same'] ) && 0 === $r['aside'] && ( ! self::mark( $k, array( $id => '' ), $due ) || ! $own( '' ) ) ) {
			throw new \RuntimeException( 'mark' );
		}
		self::$sealed += max( $r['queued'] + $r['same'], ! $whole && null !== $sent ? 1 : 0 );
	}

	/** The ledger hands over a page it has read from the billing system. */
	public static function on_items( $kind = '', $items = array() ): void {
		if ( self::$deaf || ! in_array( $kind, array( 'estimates', 'invoices' ), true ) || ! is_array( $items ) || ! $items ) {
			return;
		}
		self::beside( static function () use ( $kind, $items ) {
			$t0           = self::clock();
			$ok           = 'estimates' === $kind ? null !== self::offer( 'e', $items, 'hook', null, '', max( 0.001, $t0 + self::PAGE_SEAL_S - self::$spent ) ) : self::newer_invoices( $items );
			self::$spent += max( 0.0, self::clock() - $t0 );
			if ( ! self::$told ) {
				self::$told = true;   // the job may not run at all any more: the ledger's pass is another clock
				$from       = 'on' === self::mode() ? self::last_run( self::state(), self::key_opt() ) : 0;
				if ( $from > 0 && self::now() - $from > DAY_IN_SECONDS ) {
					self::tell( $from );
				}
			}
			if ( ! $ok ) {
				throw new \RuntimeException( 'page' );
			}
		} );
	}

	/**
	 * Invoices newer than what the store has, or was already asked for: a mark each. Commission stored them a moment before. Also one whose
	 * stamp says nothing new while Commission's copy of it has another text now: it was changed through this site, and nobody
	 * here heard it (the history was off, or it could not be noted).
	 */
	private static function newer_invoices( array $items ): bool {
		$src = self::source();
		$by  = array();
		foreach ( null === $src ? array() : $items as $d ) {
			$id = is_array( $d ) ? $src->id_of( 'invoice', $d ) : '';
			if ( '' !== $id ) {
				$by[ $id ] = $d;
			}
		}
		$known = self::known( 'i', array_keys( $by ) );
		if ( null === $known ) {
			return false;
		}
		$copy  = $known ? (array) self::copied( static function ( $c ) use ( $known ) {
			return is_callable( array( $c, 'marks' ) ) ? $c::marks( array_map( 'strval', array_keys( $known ) ) ) : null;
		} ) : array();
		$left  = self::now() - self::COPY_LATE_S;
		$marks = array();
		foreach ( $by as $id => $d ) {
			$r     = $known[ (string) $id ] ?? null;
			$other = null !== $r && ZEST_History_Row::NOTHING === $r['want'] && '' !== $r['text_mark'] && isset( $copy[ $id ] ) && self::mark_of( $copy[ $id ]['hash'] ) !== $r['text_mark'];
			$stamp = $src->stamp_of( $d );
			$held  = null !== $r && $r['sent_at'] > 0;
			$shows = null !== $r && ZEST_History_Row::unseen( $r ) && $r['own_at'] < $left;   // read well after the change made here: the copy shows it now
			if ( $shows && ! self::true_as_of( 'i', (string) $id, $left ) ) {
				return false;
			}
			if ( ( $held || ! $src->deleted( $d ) ) && ( null === $r || $shows || $other || $stamp > max( $r['stamp'], $r['item_stamp'] ) ) ) {
				$marks[ (string) $id ] = $stamp;
			}
		}
		return self::mark( 'i', $marks, self::now() );
	}

	/**
	 * A listener's work beside somebody else's: nothing for the request of an account in Privacy View; the database's own error
	 * printing off; what $wpdb last answered put back as it was, for a save may be about to read it; any failure caught here,
	 * logged once, and the listeners silent for the rest of the request.
	 */
	private static function beside( callable $f ): void {
		global $wpdb;
		$keep = array();
		$had  = null;
		try {
			if ( self::privacy_view() ) {
				return;
			}
			foreach ( array( 'last_error', 'last_query', 'last_result', 'insert_id', 'rows_affected', 'num_rows' ) as $p ) {
				if ( property_exists( $wpdb, $p ) ) {
					$keep[ $p ] = $wpdb->$p;
				}
			}
			$had              = $wpdb->suppress_errors( true );
			$wpdb->last_error = '';
			$f();
		} catch ( \Throwable $e ) {
			self::$deaf = true;
			self::log( 'listening stopped for this request (' . get_class( $e ) . ( $e instanceof \RuntimeException ? ', ' . preg_replace( '/[^a-z]/', '', $e->getMessage() ) : '' ) . ')' );
		} finally {
			if ( null !== $had ) {
				$wpdb->suppress_errors( $had );
			}
			foreach ( $keep as $p => $v ) {
				$wpdb->$p = $v;
			}
		}
	}
}
