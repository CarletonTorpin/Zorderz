<?php
/**
 * ZEST_History_Send - what goes to the history's store and what it answers: one request of documents, the outbox, and the
 * documents that are marked to be read first.
 *
 * Nothing moves on before the store has answered for every document it was sent, in its own words; and what this site
 * remembers is the store's answer, never what was tried. A batch sent twice does no harm: the store answers "same", or "older"
 * for what it has a better version of.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_History_Send {

	/* ─────────────────────────── one request ─────────────────────────── */

	/**
	 * Sends these entries: { w: the item, p: the mark of what it says, c: its codes, m: its text's mark, k: e | i, from: box | mark |
	 * round, rev, a: the stamp it was read for }. '' when the store answered for every one of them; else why it stopped, and then nothing
	 * may move past them.
	 */
	private static function put( array $es ): string {
		if ( ! $es ) {
			return '';
		}
		if ( self::left() < self::$reserve ) {
			return 'time';
		}
		if ( 'on' !== self::mode_now() ) {
			return 'off';
		}
		$es = self::not_test( $es );
		if ( ! $es ) {
			return null === $es ? 'read' : '';
		}
		$day = gmdate( 'Y-m-d', self::now() );
		if ( $day !== self::$st['out']['day'] ) {
			self::$st['out'] = array( 'day' => $day, 'n' => 0 );
		}
		$rest = false;
		if ( ! self::$st['full'] ) {
			$room = max( 0, self::DAY_MAX - self::$st['out']['n'] );
			$rest = count( $es ) > $room;
			$es   = array_slice( $es, 0, $room );
			if ( ! $es ) {
				return 'brake';
			}
		}
		$r = ZEST_Docs_Gate::call( 'hist.put', array( 'items' => array_column( $es, 'w' ) ), self::PUT_S );
		if ( empty( $r['ok'] ) && in_array( (string) $r['error'], array( 'bad_request', 'too_large' ), true ) ) {
			// The store refused the whole request, which it should not: each half by itself, down to the one it will not take
			if ( 1 === count( $es ) ) {
				return self::set_down( $es[0], 'store_' . $r['error'] ) ? '' : 'read';
			}
			foreach ( array_chunk( $es, (int) ceil( count( $es ) / 2 ) ) as $half ) {
				$w = self::put( $half );
				if ( '' !== $w ) {
					return $w;
				}
			}
			return $rest ? 'brake' : '';
		}
		$a = ! empty( $r['ok'] ) ? self::put_answer( $r['result'], $es ) : null;
		if ( null === $a ) {
			return self::store_wait( empty( $r['ok'] ) ? (string) $r['error'] : 'bad_answer' );
		}
		self::$st['wait'] = array( 'why' => '', 'until' => 0, 'n' => 0 );
		$none             = ! array_filter( $a['results'], static function ( $x ) {
			return 'bad' !== $x['r'];
		} );
		// Its change number goes up with every request; only one whose documents were all refused leaves it where it was
		$back = '' !== self::$st['epoch'] && ( $a['epoch'] !== self::$st['epoch'] || ( $none ? $a['seq'] < self::$st['seq'] : $a['seq'] <= self::$st['seq'] ) );
		if ( $back ) {
			$w = self::put_back( $a['epoch'] );
			if ( 'restart' !== $w ) {
				return $w;
			}
		}
		self::$st['epoch']     = $a['epoch'];
		self::$st['seq']       = $a['seq'];
		self::$st['out']['n'] += self::$st['full'] ? 0 : count( $es );   // a whole comparison leaves the day's limit to what changes after it
		self::save();
		if ( ! self::settle( $es, $a['results'] ) ) {
			return 'read';
		}
		return $back ? 'restart' : ( $rest ? 'brake' : '' );
	}

	/** The store's answer, only when it answers for every document it was sent, in its own words; else null. */
	private static function put_answer( $r, array $es ): ?array {
		if ( ! is_array( $r ) || ! is_string( $r['epoch'] ?? null ) || '' === $r['epoch'] || ! is_int( $r['seq'] ?? null ) || ! is_array( $r['results'] ?? null ) || count( $r['results'] ) !== count( $es ) ) {
			return null;
		}
		foreach ( array_values( $r['results'] ) as $i => $x ) {
			$ok = is_array( $x ) && ( $x['i'] ?? null ) === $i && ( 'bad' === ( $x['r'] ?? '' )
				|| ( in_array( $x['r'] ?? '', array( 'new', 'changed', 'same', 'older' ), true ) && is_int( $x['grade'] ?? null ) && is_string( $x['fb_updated'] ?? null ) && strlen( $x['fb_updated'] ) <= 19 ) );
			if ( ! $ok ) {
				return null;
			}
		}
		return $r;
	}

	/** The store is another database, or this one at an earlier time: everything is sent again. restart | off (twice in a day) | read. */
	private static function put_back( string $epoch ): string {
		if ( self::$st['replaced'] > 0 && self::now() - self::$st['replaced'] < self::REPLACED_S ) {
			self::pause_itself( 'store' );
			return 'off';
		}
		// The same database put back still has these documents, as they were then: one deleted in the billing system since is told so
		if ( ! self::forget_marks( '' !== self::$st['epoch'] && $epoch !== self::$st['epoch'], false ) ) {
			return 'read';
		}
		self::start_over();
		self::$st['replaced'] = self::now();
		self::$st['redo']     = self::now();
		self::log( 'the store was replaced or put back: everything is sent again' );
		return 'restart';
	}

	/** Once at each round's beginning: is the store the one it was? '' or why the run stops. */
	private static function ask_store(): string {
		$r = ZEST_Docs_Gate::call( 'hist.stats', array(), self::PUT_S );
		$x = ! empty( $r['ok'] ) && is_array( $r['result'] ) ? $r['result'] : null;
		if ( null === $x || ! is_string( $x['epoch'] ?? null ) || '' === $x['epoch'] || ! is_int( $x['seq'] ?? null ) || ! is_int( $x['rows'] ?? null ) ) {
			return self::store_wait( null === $x ? (string) ( $r['error'] ?? 'error' ) : 'bad_answer' );
		}
		$n = self::rows( 'SELECT COUNT(*) AS c, SUM( CASE WHEN grade >= 0 THEN 1 ELSE 0 END ) AS n FROM ' . self::table() . ' WHERE sent_at > 0' );
		if ( null === $n ) {
			return 'read';
		}
		// More there than it ever confirmed to this site (its table was lost, or an answer): one deleted in the billing system
		// may be among them, so this round sends the deleted ones too, each once. The counts agree afterwards.
		self::$st['more'] = $x['rows'] > (int) $n[0]['c'];
		$w                = '';
		if ( self::other_store( $x, self::$st, (int) $n[0]['n'] ) ) {
			$w = self::put_back( $x['epoch'] );
			if ( 'restart' !== $w ) {
				return $w;
			}
		}
		self::$st['wait']  = array( 'why' => '', 'until' => 0, 'n' => 0 );
		self::$st['epoch'] = $x['epoch'];
		self::$st['seq']   = 'restart' === $w ? $x['seq'] : max( $x['seq'], self::$st['seq'] );
		self::save();
		return $w;
	}

	/** Is the store whose hist.stats this is another one than $st knew, one put back to an earlier time, or one with fewer documents than the $held it has confirmed? */
	private static function other_store( array $x, array $st, ?int $held ): bool {
		return ( '' !== $st['epoch'] && ( (string) ( $x['epoch'] ?? '' ) !== $st['epoch'] || (int) ( $x['seq'] ?? 0 ) < $st['seq'] ) ) || ( null !== $held && (int) ( $x['rows'] ?? 0 ) < $held );
	}

	/** What the store said of each document, into the site's table. */
	private static function settle( array $es, array $results ): bool {
		$now = self::now();
		foreach ( $es as $i => $e ) {
			$x = $results[ $i ];
			self::$did[ $x['r'] ]++;
			if ( 'bad' === $x['r'] ) {
				if ( ! self::set_down( $e, 'bad_' . preg_replace( '/[^a-z_]/', '', (string) ( $x['why'] ?? '' ) ) ) ) {
					return false;
				}
				continue;
			}
			$sent = array( 'grade' => (int) $e['w']['grade'], 'stamp' => (string) $e['w']['fb_updated'], 'has_lines' => (int) $e['w']['has_lines'], 'mark' => $e['m'], 'print' => $e['p'], 'codes' => $e['c'], 'from' => $e['from'], 'rev' => (int) $e['rev'], 'asked' => (string) $e['a'] );
			if ( null === self::change( $e['k'], array( $e['w']['fb_id'] ), static function ( array $r ) use ( $sent, $x, $e, $now ) {
				return ZEST_History_Row::settle( $r, $sent, $x, $now, $now + ( 'i' === $e['k'] ? 0 : self::ID_WAIT_S ) );
			} ) ) {
				return false;
			}
			if ( 'box' === $e['from'] && null !== self::$box ) {
				self::$box = max( 0, self::$box - 1 );
			}
		}
		return true;
	}

	/** One the store would not take: set aside, its item gone; the rest go on. */
	private static function set_down( array $e, string $why ): bool {
		if ( 'box' === $e['from'] ) {
			self::$box = null;
		}
		return self::aside( $e['k'], (string) $e['w']['fb_id'], $e['m'], (string) $e['w']['fb_updated'], $why, 'round' === $e['from'] ? null : (int) $e['rev'] );
	}

	/**
	 * Asked for each batch just before it goes, whatever door a document came through: a test estimate of an account in Privacy View,
	 * and an invoice made of one, is never copied. null when that could not be asked.
	 */
	private static function not_test( array $es ): ?array {
		global $wpdb;
		$t = ZEST_DB::estimates_table();
		$c = self::columns( $t );
		if ( null === $c || ! in_array( 'pv_test', $c, true ) ) {
			return null === $c ? null : $es;
		}
		$ask = array( 'billing_doc_id' => array(), 'billing_invoice_id' => array() );
		foreach ( $es as $e ) {
			$ask[ 'e' === $e['k'] ? 'billing_doc_id' : 'billing_invoice_id' ][] = (string) $e['w']['fb_id'];
			if ( '' !== $e['w']['estimate_fb_id'] ) {
				$ask['billing_doc_id'][] = (string) $e['w']['estimate_fb_id'];
			}
		}
		$no = array();
		foreach ( array_filter( $ask ) as $col => $ids ) {
			$r = self::rows( $wpdb->prepare( "SELECT DISTINCT {$col} AS x FROM {$t} WHERE {$col} IN ( " . self::places( $ids ) . ' ) AND pv_test > 0', $ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders -- the app's own table, one of two fixed column names, one %s per id
			if ( null === $r ) {
				return null;
			}
			foreach ( $r as $x ) {
				$no[ $col . ':' . $x['x'] ] = true;
			}
		}
		$out = array();
		foreach ( $es as $e ) {
			$own = ( 'e' === $e['k'] ? 'billing_doc_id:' : 'billing_invoice_id:' ) . $e['w']['fb_id'];
			if ( ! isset( $no[ $own ] ) && ( '' === $e['w']['estimate_fb_id'] || ! isset( $no[ 'billing_doc_id:' . $e['w']['estimate_fb_id'] ] ) ) ) {
				$out[] = $e;
				continue;
			}
			if ( null === self::change( $e['k'], array( $e['w']['fb_id'] ), static function ( array $r ) use ( $e ) {
				return ZEST_History_Row::test( $r, $e['m'] );
			} ) ) {
				return null;
			}
			self::$box = null;
		}
		return $out;
	}

	/** The store did not take the batch: when it is asked again. */
	private static function store_wait( string $err ): string {
		$setup = array( 'unknown_op' => 'gateway', 'history_not_configured' => 'nodb', 'unauthorized' => 'refused', 'not_configured' => 'refused' );
		$w     = self::$st['wait'];
		if ( isset( $setup[ $err ] ) ) {
			$w = array( 'why' => $setup[ $err ], 'until' => self::now() + self::SETUP_WAIT_S - 20, 'n' => 0 );
		} else {
			$n = 'store' === $w['why'] ? min( count( self::STORE_WAITS ) - 1, (int) $w['n'] ) : 0;
			$w = array( 'why' => 'store', 'until' => self::now() + self::STORE_WAITS[ $n ] - 20, 'n' => $n + 1 );   // 20 s less: the run five minutes on is not a moment too early
		}
		self::$st['wait'] = $w;
		self::save();
		return 'wait';
	}

	/* ─────────────────────────── 1. the outbox ─────────────────────────── */

	private static function send_box(): string {
		global $wpdb;
		while ( true ) {
			if ( self::left() < self::$reserve ) {
				return 'time';
			}
			$list = self::rows( 'SELECT kind, doc_id, rev, LENGTH( item ) AS size FROM ' . self::table() . ' WHERE want = 2 ORDER BY due_at, doc_id LIMIT ' . self::BATCH );
			if ( ! $list ) {
				return null === $list ? 'read' : '';
			}
			$es   = array();
			$size = 0;
			$kid  = self::kid();
			foreach ( $list as $x ) {
				$size += (int) $x['size'] + 2;
				if ( $es && $size > self::BATCH_BYTES ) {
					break;
				}
				$k   = 'i' === $x['kind'] ? 'i' : 'e';
				$id  = (string) $x['doc_id'];
				$rev = (int) $x['rev'];
				$r   = self::rows( $wpdb->prepare( 'SELECT item FROM ' . self::table() . ' WHERE kind = %s AND doc_id = %s AND want = 2 AND rev = %d', $k, $id, $rev ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table
				if ( null === $r ) {
					return 'read';
				}
				if ( ! $r ) {
					continue;   // a newer save replaced it this moment: the next look
				}
				$j = json_decode( (string) $r[0]['item'], true );
				if ( ! is_array( $j ) || ! is_array( $j['w'] ?? null ) || $id !== (string) ( $j['w']['fb_id'] ?? '' ) || $kid !== ( $j['w']['kid'] ?? '' ) ) {
					// damaged, or locked with another key: not to be sent, and read again instead
					$now = self::now();
					if ( null === self::change( $k, array( $id ), static function ( array $row ) use ( $k, $rev, $now ) {
						return ZEST_History_Row::SEND === $row['want'] && $rev === $row['rev']
							? array( 'want' => ZEST_History_Row::READ, 'item' => null, 'then_read' => '', 'text_mark' => '', 'true_at' => 'i' === $k ? 0 : $row['true_at'], 'why' => '', 'due_at' => $now, 'rev' => $rev + 1 ) : null;
					} ) ) {
						return 'read';
					}
					self::$box = null;
					continue;
				}
				$es[] = array( 'k' => $k, 'w' => $j['w'], 'p' => (string) $j['p'], 'c' => (string) $j['c'], 'm' => (string) $j['m'], 'a' => (string) ( $j['a'] ?? '' ), 'from' => 'box', 'rev' => $rev );
			}
			$w = self::put( $es );
			if ( '' !== $w ) {
				return $w;
			}
		}
	}

	/* ─────────────────────────── 2. the documents marked to be read ─────────────────────────── */

	/** Invoices from Commission's copy; then, once the walk is done, by their id: estimates, and invoices changed here that nothing shows as they are now. */
	private static function read_marked(): string {
		while ( true ) {
			if ( self::left() < self::$reserve ) {
				return 'time';
			}
			$r = self::rows( 'SELECT doc_id FROM ' . self::table() . " WHERE want = 1 AND kind = 'i' AND own_at <= true_at AND " . self::due() . ' ORDER BY due_at, doc_id LIMIT ' . self::BATCH );
			if ( null === $r ) {
				return 'read';
			}
			$copy = $r ? self::copy_state() : 'absent';
			if ( 'failed' === $copy ) {
				return 'read';
			}
			if ( 'absent' === $copy ) {
				break;   // nothing to read, or nowhere to read it: then the marks stay, and the panel says why
			}
			$w = self::invoices( array_column( $r, 'doc_id' ), 'mark', null );
			if ( '' !== $w ) {
				return $w;
			}
		}
		// never in a run that has read lists: three lists or five by id a run, 500 requests a day in all
		if ( 0 === self::$st['walk']['done'] || self::$did['asks'] > self::$did['ids'] || ! self::may_ask() ) {
			return '';
		}
		$day   = gmdate( 'Y-m-d', self::now() );
		$lists = $day === self::$st['walk']['day'] ? (int) self::$st['walk']['today'] : 0;
		if ( $day !== self::$st['ids']['day'] ) {
			self::$st['ids'] = array( 'day' => $day, 'n' => 0 );
		}
		while ( self::$did['ids'] < self::ID_ASKS && self::$st['ids']['n'] < min( self::ID_DAY, self::WALK_DAY - $lists ) && self::left() >= self::ASK_MIN_S && 'on' === self::mode_now() ) {
			$w = self::read_one();
			if ( 'end' === $w ) {
				break;
			}
			if ( '' !== $w ) {
				return $w;
			}
			self::$did['ids']++;
		}
		return self::$did['ids'] > 0 ? self::send_box() : '';   // what was read goes now, not five minutes on
	}

	/** The next marked document, asked for by its id. '' go on | end (nothing is due, or the billing system does not answer) | read. */
	private static function read_one(): string {
		$r = self::rows( 'SELECT kind, doc_id, rev, item_stamp FROM ' . self::table() . " WHERE want = 1 AND ( kind = 'e' OR own_at > true_at ) AND " . self::due() . ' ORDER BY due_at, doc_id LIMIT 1' );
		if ( ! $r ) {
			return null === $r ? 'read' : 'end';
		}
		$k     = 'i' === $r[0]['kind'] ? 'i' : 'e';
		$id    = (string) $r[0]['doc_id'];
		$rev   = (int) $r[0]['rev'];
		$asked = (string) $r[0]['item_stamp'];
		$src   = self::source();
		if ( null === $src ) {
			return 'end';
		}
		self::$st['ids']['n']++;
		self::save();   // counted before it is asked: a run cut short never asks more than the day's limit
		self::$did['asks']++;
		$t     = self::now();   // a change heard in this very second may be missing from the answer: it counts as later
		$later = static function () use ( $k, $id, $rev, $t ): string {
			$aside = false;
			$n     = self::change( $k, array( $id ), static function ( array $row ) use ( $rev, $t, &$aside ) {
				$set   = ZEST_History_Row::try_later( $row, $rev, self::TRIES, $t + ( $row['tries'] + 1 ) * self::ID_AGAIN_S );
				$aside = isset( $set['want'] );
				return $set;
			} );
			if ( $n && $aside ) {
				self::log( self::KINDS[ $k ] . ' ' . $id . ' set aside (it could not be read ' . self::TRIES . ' times)' );
			}
			return null === $n ? 'read' : '';
		};
		$doc = self::guarded( static function () use ( $src, $k, $id ) {
			return $src->one( self::KINDS[ $k ], $id, self::ASK_S );
		} );
		if ( is_array( $doc ) ) {
			self::$st['walk']['fails'] = 0;
			self::$st['walk']['why']   = '';
			$n = $id === $src->id_of( self::KINDS[ $k ], $doc ) ? self::offer( $k, array( $doc ), 'id', null, $asked, 0.0, PHP_INT_MAX, $t ) : array( 'partial' => 1 );
			if ( null === $n ) {
				return 'read';
			}
			if ( ! empty( $n['partial'] ) ) {
				return $later();
			}
			if ( 0 === $n['queued'] + $n['same'] + $n['aside'] ) {
				return 'end';   // changed here while it was on its way, or it could not be kept just now: the next run looks again
			}
			return self::true_as_of( $k, $id, $t - 1 ) && self::unmark( $k, $id, $rev ) ? '' : 'read';   // (a mark still there: what is queued is an item by now)
		}
		if ( $src->not_found() ) {
			// Its own "not found" (an estimate turned into an invoice can stop resolving): the store keeps what it had, nothing is called deleted
			$ok = 'i' === $k ? self::true_as_of( $k, $id, $t - 1 ) && self::unmark( $k, $id, $rev ) : self::aside( 'e', $id, '', $asked, 'not_found', $rev );
			return $ok ? '' : 'read';
		}
		$code = $src->status();
		$w    = '';   // the sign-in, or too many requests: that says nothing of this document
		if ( in_array( $code, array( 0, 403 ), true ) && self::$st['walk']['fails'] > 0 && ! self::answers_others() ) {
			// Nor does no answer, when nobody here has had one lately, this job or the ledger. But the others go first the next time
			$w = null === self::change( $k, array( $id ), static function ( array $row ) use ( $rev, $t ) {
				return ZEST_History_Row::READ === $row['want'] && $rev === $row['rev'] ? array( 'due_at' => $t ) : null;
			} ) ? 'read' : '';
		} elseif ( ! in_array( $code, array( 401, 429 ), true ) ) {
			$w = $later();   // (no answer, but others are answered: it may be this very document)
		}
		if ( $code >= 400 && $code < 500 && ! in_array( $code, array( 401, 403, 429 ), true ) ) {
			return $w;   // it answers, and will not give this one: the others are asked for all the same
		}
		self::rest( $code );
		self::save();
		return '' === $w ? 'end' : $w;
	}
}
