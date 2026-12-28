<?php
/**
 * ZCC_Copy_Check: does the invoice copy say what the billing system says?
 *
 * Two checks. Both run after the person has their answer, and neither can change it:
 *
 *   shadow    A count was read live. At the very end of that request, after the answer has been sent, the same count is
 *             made from the copy and compared.
 *   recheck   A count was answered from the copy. A minute later, in WP-Cron, the same count is made from the copy and
 *             from the billing system and compared: at most one for a verb every RECHECK_EVERY, never while the ledger's
 *             own pass is due or running, and never longer than RECHECK_BUDGET.
 *
 * compare() looks at the invoices behind the two counts and then at the two results, and answers one of:
 *   same               the same invoices, amounts and counts
 *   differs ids        a window held other invoices
 *   differs amounts    the same invoices, but an amount, a paid date, a status or a line differs
 *   differs counts     the same invoices and amounts, but a number in the result differs
 *   not trusted …      the copy was not trusted then (its code), so nothing was compared
 *
 * A check whose invoices or amounts differ also says WHY, one cause an invoice (causes()): whether the copy missed
 * something, which is a fault, or the invoice changed since the copy caught up, which is not. A re-check may ask the
 * billing system for a few single invoices to find that out (ASK_MAX, within its own budget).
 *
 * WHAT IS KEPT is that word, how many invoices had each cause and the minutes the longest missed change was there to be
 * read, whether the count itself came out the same, the window's dates, the basis, whether the order and the other fields
 * matched, how long it took and how long after the ledger's last catch-up it ran. Never a figure, a name or an invoice
 * number.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_Copy_Check {

	const ANSWERS_OPTION  = 'zcc_invoice_copy_answers';    // where each count came from (counts only), and which re-check is waiting
	const SHADOW_OPTION   = 'zcc_invoice_copy_shadow';     // the shadow checks: totals, skips and the last KEEP
	const RECHECK_OPTION  = 'zcc_invoice_copy_rechecks';   // the live re-checks, the same shape; written by WP-Cron only
	const RECHECK_HOOK    = 'zcc_invoice_copy_recheck';    // the WP-Cron single event: args ( verb, job )
	const VERBS           = array( 'commission.units' );
	const KEEP            = 50;
	const SHOWN           = 10;      // the settings screen lists the last ones of each kind

	const SHADOW_SKIP_S   = 45;      // the live count took longer than this: no shadow
	const MAX_ROWS        = 6000;    // more invoices than this in one read: no check
	const ROW_BYTES       = 65536;   // memory allowed for one decoded invoice
	const SHUTDOWN_LATE_S = 70;      // a request older than this ends without its shadow (a host ends one near 80 seconds)
	const SHUTDOWN_MEM    = 0.6;     // ... and so does one already using this share of its memory
	const RECHECK_EVERY   = 21600;   // 6 hours
	const RECHECK_DELAY   = 60;
	const RECHECK_LATE_S  = 20;      // a re-check starts only in a WP-Cron request at most this old, so it crowds out nothing
	const RECHECK_BUDGET  = 25;      // ... and reads the billing system for at most this long

	/** Why an invoice differs, worst first; a check is tallied under the worst it has. */
	const CAUSES       = array( 'missed', 'silent', 'status', 'list', 'unclear', 'overdue', 'newer', 'older' );
	const LAG_GRACE_S  = 120;        // a change this close before the catch-up began may not have been listed yet: newer, not missed
	const AHEAD_S      = 300;        // a change stamped further ahead of now than this: the clock or the zone is not what we think
	const ASK_MAX      = 3;          // a re-check asks for at most this many single invoices ...
	const HELD_MAX     = 60;         // ... and looks up at most this many of the copy's own rows by id
	/** The zone the billing system writes an invoice's `updated` time in (its own documentation says US Eastern). */
	const UPDATED_ZONE = 'America/New_York';

	/** Injected in tests: when this request began (unix), the memory share, and the re-check's budget in seconds. */
	public static $request_start = null;
	public static $shutdown_mem  = null;
	public static $budget        = null;

	/** The shadows waiting for the end of this request: verb => [ live, reads, run, about ]. */
	private static $queue  = array();
	private static $hooked = false;

	public static function init(): void {
		add_action( self::RECHECK_HOOK, array( __CLASS__, 'recheck_run' ), 10, 2 );
	}

	/** No re-check left waiting: neither its event nor the note that one waits. */
	public static function stop(): void {
		if ( function_exists( 'wp_unschedule_hook' ) ) {
			wp_unschedule_hook( self::RECHECK_HOOK );   // whatever its arguments
		}
		$a = self::answers();
		if ( $a['queued_at'] ) {
			$a['queued_at'] = array();
			update_option( self::ANSWERS_OPTION, $a, false );
		}
	}

	public static function forget(): void {
		foreach ( array( self::ANSWERS_OPTION, self::SHADOW_OPTION, self::RECHECK_OPTION ) as $o ) {
			delete_option( $o );
		}
	}

	/* ─────────────────────────── the shadow ─────────────────────────── */

	/**
	 * After a live count, while the person still waits: queue the shadow for the end of the request and return at once.
	 * What can already be refused is refused and counted here. At most one a verb a request. Never throws.
	 *
	 * @param string   $verb  one of VERBS
	 * @param array    $live  the verb's result
	 * @param array    $reads ZCC_FreshBooks::end_recording() of the live run
	 * @param float    $secs  how long the live run took
	 * @param callable $run   the same count again
	 * @param array    $about { basis, from, to } for the list
	 * @return string 'queued', or why not
	 */
	public static function shadow_later( string $verb, array $live, array $reads, float $secs, callable $run, array $about = array() ): string {
		try {
			if ( ZCC_Invoice_Copy::off() || ! in_array( $verb, self::VERBS, true ) ) {
				return 'off';
			}
			$no = isset( self::$queue[ $verb ] ) ? 'repeat' : self::refused( $live, $reads, $secs );
			if ( '' !== $no ) {
				return self::skip( self::SHADOW_OPTION, $no );
			}
			self::$queue[ $verb ] = array( $live, $reads, $run, $about );
			if ( ! self::$hooked ) {
				self::$hooked = true;
				add_action( 'shutdown', array( __CLASS__, 'run_queued' ), PHP_INT_MAX );
			}
			return 'queued';
		} catch ( \Throwable $e ) {
			return 'error';
		}
	}

	/**
	 * The end of the request ('shutdown', last): the queued shadows. The response is finished first, so nobody waits on
	 * them. Skipped, and counted, when the request is already old or its memory well used. Never throws.
	 *
	 * @return array verb => verdict, or why it was skipped
	 */
	public static function run_queued(): array {
		$queue       = self::$queue;
		self::$queue = array();
		$out         = array();
		try {
			$age  = self::request_age();
			$late = null !== $age && $age > self::SHUTDOWN_LATE_S;
			$full = ! ZCC_Invoice_Copy::memory_below( null !== self::$shutdown_mem ? (float) self::$shutdown_mem : self::SHUTDOWN_MEM, 0 );
			if ( $queue && ! $late && ! $full && 'cli' !== PHP_SAPI ) {
				if ( function_exists( 'fastcgi_finish_request' ) ) {
					fastcgi_finish_request();
				} elseif ( function_exists( 'litespeed_finish_request' ) ) {
					litespeed_finish_request();
				}
			}
			foreach ( $queue as $verb => $q ) {
				$out[ $verb ] = $late || $full ? self::skip( self::SHADOW_OPTION, $late ? 'late' : 'memory' ) : self::shadow( (string) $verb, $q[0], $q[1], $q[2], $q[3] );
			}
		} catch ( \Throwable $e ) {
			$out['error'] = 'error';
		}
		return $out;
	}

	/** One shadow: the same count from the copy, compared with the live one. Returns the verdict it kept. Never throws. */
	public static function shadow( string $verb, array $live, array $reads, callable $run, array $about = array() ): string {
		try {
			if ( ! self::memory_for( $reads ) ) {
				return self::skip( self::SHADOW_OPTION, 'memory' );
			}
			$t0     = microtime( true );
			$caught = ZCC_Invoice_Copy::caught_up_at();   // before the copy is read: a later catch-up says nothing about rows read before it
			$copy   = self::from_copy( $run );
			if ( is_string( $copy ) ) {
				self::record( self::SHADOW_OPTION, $verb, array( 'verdict' => $copy ), $t0, $about );
				return $copy;
			}
			$c  = self::compare( $reads, $copy['reads'], $live, $copy['result'], array( 'ZCC_Invoice_Copy', 'seal' ) );
			$c += self::why( $c['verdict'], $reads, $copy['reads'], $live, $copy['result'], $caught, true );
			self::record( self::SHADOW_OPTION, $verb, $c, $t0, $about );
			return $c['verdict'];
		} catch ( \Throwable $e ) {
			error_log( 'Commission invoice copy: a comparison stopped (' . get_class( $e ) . ').' );
			return 'error';
		}
	}

	/** The count from the copy with the reads behind it, or 'not trusted …' in words. */
	private static function from_copy( callable $run ) {
		if ( ! ZCC_Invoice_Copy::trusted() ) {
			return 'not trusted ' . ZCC_Invoice_Copy::why_code();
		}
		$prev = ZCC_FreshBooks::begin_recording();
		$res  = null;
		try {
			$res = ZCC_FreshBooks::with_source( 'copy', $run );
		} catch ( \Throwable $e ) {
			$res = null;
		} finally {
			$reads = ZCC_FreshBooks::end_recording( $prev );
		}
		return self::counted( $res ) ? array( 'result' => $res, 'reads' => $reads ) : 'not trusted read failed';
	}

	/** Did this run give a count (its paid part too, when it has one)? */
	private static function counted( $r ): bool {
		return is_array( $r ) && ! empty( $r['success'] ) && empty( $r['denied'] ) && '' === (string) ( $r['error'] ?? '' )
			&& ( ! isset( $r['paid_basis'] ) || ! empty( $r['paid_basis']['success'] ) );
	}

	/** What rules a comparison out before anything more is read, or ''. */
	private static function refused( array $live, array $reads, float $secs ): string {
		if ( ! self::counted( $live ) ) {
			return 'live_failed';
		}
		if ( ! $reads ) {
			return 'no_reads';
		}
		if ( $secs > self::SHADOW_SKIP_S ) {
			return 'slow';
		}
		return self::most( $reads ) > self::MAX_ROWS ? 'big' : '';
	}

	/* ─────────────────────────── the comparison ─────────────────────────── */

	/**
	 * The live run against the copy's. Pure, given a pure $seal. The copy's codes are sealed and the live invoices' are
	 * not: a live invoice that differs is sealed the same way and compared again, so a gate code alone is never a
	 * difference; how many invoices and lines differed only by one is counted.
	 *
	 * @return array { verdict, order: same|differs|'', whole: same|differs|'', sealed: int invoices, sealed_lines: int }
	 */
	public static function compare( array $live_reads, array $copy_reads, array $live, array $copy, ?callable $seal = null ): array {
		$l   = self::by_key( $live_reads );
		$c   = self::by_key( $copy_reads );
		$out = array( 'verdict' => 'same', 'order' => 'same', 'whole' => 'same', 'sealed' => 0, 'sealed_lines' => 0 );
		if ( array_diff_key( $l, $c ) || array_diff_key( $c, $l ) ) {
			return array( 'verdict' => 'differs ids', 'order' => '', 'whole' => '', 'sealed' => 0, 'sealed_lines' => 0 );
		}
		$ids_differ = false;
		$amt_differ = false;
		$sealed     = array();
		foreach ( $l as $key => $live_list ) {
			$li = array_map( array( __CLASS__, 'id_of' ), $live_list );
			$ci = array_map( array( __CLASS__, 'id_of' ), $c[ $key ] );
			if ( $li !== $ci ) {
				$out['order'] = 'differs';
			}
			sort( $li );
			sort( $ci );
			if ( $li !== $ci ) {
				$ids_differ = true;
				continue;
			}
			$live_by_id = array();
			foreach ( $live_list as $inv ) {
				$live_by_id[ self::id_of( $inv ) ] = $inv;
			}
			foreach ( $c[ $key ] as $copied ) {
				$id   = self::id_of( $copied );
				$inv  = $live_by_id[ $id ];
				$want = array( self::fingerprint( $copied ), json_encode( $copied ) );
				$have = array( self::fingerprint( $inv ), json_encode( $inv ) );
				if ( $have !== $want && null !== $seal ) {
					$first = ! isset( $sealed[ $id ] );
					if ( $first ) {
						$sealed[ $id ] = call_user_func( $seal, $inv );
					}
					$have = array( self::fingerprint( $sealed[ $id ] ), json_encode( $sealed[ $id ] ) );
					if ( $first && $have === $want ) {
						$out['sealed']++;
						foreach ( (array) ( $inv['lines'] ?? array() ) as $n => $line ) {
							$out['sealed_lines'] += ( $sealed[ $id ]['lines'][ $n ] ?? null ) !== $line ? 1 : 0;
						}
					}
				}
				$amt_differ   = $amt_differ || $have[0] !== $want[0];
				$out['whole'] = $have[1] !== $want[1] ? 'differs' : $out['whole'];
			}
		}
		if ( $ids_differ ) {
			$out['verdict'] = 'differs ids';
			$out['whole']   = 'differs';
		} elseif ( $amt_differ ) {
			$out['verdict'] = 'differs amounts';
		} elseif ( self::numbers_of( $live ) !== self::numbers_of( $copy ) ) {
			$out['verdict'] = 'differs counts';
		}
		return $out;
	}

	/** The first answer for each window read (a window asked for twice in a request was read once). */
	private static function by_key( array $reads ): array {
		$out = array();
		foreach ( $reads as $r ) {
			$out += array( (string) ( $r['key'] ?? '' ) => array_values( (array) ( $r['invoices'] ?? array() ) ) );
		}
		return $out;
	}

	private static function id_of( $inv ): string {
		return is_array( $inv ) ? (string) ( $inv['invoiceid'] ?? $inv['id'] ?? '' ) : '';
	}

	/** What a count or a pay figure reads off an invoice, besides its id. */
	private static function fingerprint( $inv ): string {
		$m = static function ( $v ) {
			return is_array( $v ) ? ( $v['amount'] ?? null ) : $v;
		};
		$lines = array();
		foreach ( (array) ( $inv['lines'] ?? array() ) as $line ) {
			$line    = (array) $line;
			$lines[] = array( $line['name'] ?? null, $line['description'] ?? null, $line['qty'] ?? null, $m( $line['amount'] ?? null ), $m( $line['unit_cost'] ?? null ) );
		}
		return (string) json_encode( array(
			$m( $inv['amount'] ?? null ), $m( $inv['outstanding'] ?? null ), $m( $inv['paid'] ?? null ), $m( $inv['discount_total'] ?? null ),
			$inv['date_paid'] ?? null, $inv['v3_status'] ?? null, $inv['status'] ?? null, $lines,
		) );
	}

	/** Every number and yes/no in a result by its path, and the length of every list in it. */
	private static function numbers_of( $v, string $path = '' ): array {
		$out = array();
		if ( is_array( $v ) ) {
			$out[ $path . '#' ] = count( $v );
			foreach ( $v as $k => $x ) {
				$out += self::numbers_of( $x, $path . '/' . $k );
			}
		} elseif ( is_int( $v ) || is_float( $v ) || is_bool( $v ) ) {
			$out[ $path ] = is_float( $v ) ? round( $v, 6 ) : $v;
		}
		ksort( $out );
		return $out;
	}

	/* ─────────────────────────── why they differ ─────────────────────────── */

	/**
	 * What a check that differs keeps about its reasons: `why` (cause => how many invoices), `answer` ('same' when every
	 * number of the count came out the same all the same, else 'differs') and, when something was missed, `missed_min`. Empty
	 * for any other verdict, and when it cannot be worked out: the verdict stands without a reason. Never throws.
	 *
	 * @param int|null $caught     When the ledger last caught up, as it stood before the copy was read.
	 * @param bool     $live_first The billing system was read before the copy (a shadow), not after it (a re-check).
	 */
	private static function why( string $verdict, array $live_reads, array $copy_reads, array $live, array $copy, ?int $caught, bool $live_first, ?callable $ask = null ): array {
		if ( ! in_array( $verdict, array( 'differs ids', 'differs amounts' ), true ) ) {
			return array();
		}
		try {
			$c   = self::causes( $live_reads, $copy_reads, array( 'ZCC_Invoice_Copy', 'seal' ), $caught, ZCC_Invoice_Copy::now(), $live_first, array( 'ZCC_Invoice_Copy', 'held_docs' ), $ask );
			$out = array( 'why' => $c['why'], 'answer' => self::numbers_of( $live ) === self::numbers_of( $copy ) ? 'same' : 'differs' );
			return null === $c['missed_min'] ? $out : $out + array( 'missed_min' => $c['missed_min'] );
		} catch ( \Throwable $e ) {
			return array();
		}
	}

	/**
	 * Why the live reads and the copy's reads differ: one cause for each invoice that differs, the worst of its windows'.
	 * Pure, given its callables.
	 *
	 *   missed    it was changed (or made) before the copy caught up, and the copy does not have that: the copy's fault
	 *   silent    it carries the same `updated` time on both sides, but an amount, a paid date or a line differs: the billing
	 *             system changed it and kept the time, so the hourly read, which asks for what was updated, may not hear of it
	 *   status    the same, but only its status differs
	 *   list      the same invoice, unchanged, on both sides: only one side's list for the window holds it (archived, say)
	 *   unclear   a time that cannot be read, or lies ahead of now; the hour an autumn night has twice; other windows read;
	 *             an invoice only the copy lists, and the billing system was not asked or did not say
	 *   overdue   the same `updated` time, and its status went to overdue: the calendar did that
	 *   newer     it was changed (or made) after the copy caught up: an hour's lag, no fault
	 *   older     the live answer was read first, and the copy got a newer version while the check ran
	 *
	 * An invoice that one side's window lacks is looked for in that side's other windows, then in the copy's own rows ($held)
	 * or by asking the billing system for it ($ask, once an invoice).
	 *
	 * @param callable      $seal function( array $invoice ): array  as the copy stores it
	 * @param callable|null $held function( string[] $ids ): array   id => the copy's stored invoice
	 * @param callable|null $ask  function( string $id ): ?array     the invoice as the billing system has it now
	 * @return array{why:array<string,int>,missed_min:?int} the causes that occur, worst first, and the longest a missed
	 *               change had been there before the copy caught up
	 */
	public static function causes( array $live_reads, array $copy_reads, callable $seal, ?int $caught, int $now, bool $live_first, ?callable $held = null, ?callable $ask = null ): array {
		$l = self::by_key( $live_reads );
		$c = self::by_key( $copy_reads );
		if ( array_diff_key( $l, $c ) || array_diff_key( $c, $l ) ) {
			return array( 'why' => array( 'unclear' => 1 ), 'missed_min' => null );   // other windows were read: nothing to set side by side
		}
		$sealed = array();
		$print  = static function ( array $inv, bool $live ) use ( &$sealed, $seal ): string {
			$f = self::fingerprint( $inv );
			if ( ! $live ) {
				return $f;
			}
			$sealed[ $f ] = $sealed[ $f ] ?? self::fingerprint( call_user_func( $seal, $inv ) );
			return $sealed[ $f ];
		};
		// The newest version of each invoice a side gave, and every window in which the two sides differ.
		$newest = static function ( array $have, array $rows ): array {
			foreach ( $rows as $inv ) {
				$id = self::id_of( $inv );
				if ( '' !== $id && ( ! isset( $have[ $id ] ) || (int) self::changed_at( $inv ) >= (int) self::changed_at( $have[ $id ] ) ) ) {
					$have[ $id ] = $inv;
				}
			}
			return $have;
		};
		$all_live = array();
		$all_copy = array();
		$pairs    = array();
		foreach ( $l as $key => $rows ) {
			$a        = $newest( array(), $rows );
			$b        = $newest( array(), $c[ $key ] );
			$all_live = $newest( $all_live, $rows );
			$all_copy = $newest( $all_copy, $c[ $key ] );
			foreach ( array_keys( $a + $b ) as $id ) {
				if ( ! isset( $a[ $id ], $b[ $id ] ) || ( self::fingerprint( $a[ $id ] ) !== self::fingerprint( $b[ $id ] ) && $print( $a[ $id ], true ) !== $print( $b[ $id ], false ) ) ) {
					$pairs[ (string) $id ][] = array( $a[ $id ] ?? null, $b[ $id ] ?? null );
				}
			}
		}
		$need  = array_map( 'strval', array_keys( array_diff_key( $pairs, $all_copy ) ) );
		$look  = null === $held ? array() : array_slice( $need, 0, self::HELD_MAX );
		$rows  = $look ? (array) call_user_func( $held, $look ) : array();
		$blind = array_flip( array_diff( $need, $look ) );   // nobody looked whether the copy holds these
		$why   = array();
		$miss  = null;
		foreach ( $pairs as $id => $list ) {
			$id    = (string) $id;
			$worst = '';
			$one   = null;   // the billing system's own answer about it
			$late  = 0;
			foreach ( $list as $pair ) {
				$live = $pair[0] ?? $all_live[ $id ] ?? null;
				$copy = $pair[1] ?? $all_copy[ $id ] ?? $rows[ $id ] ?? null;
				if ( null === $live && null !== $ask ) {
					if ( null === $one ) {
						try {
							$one = call_user_func( $ask, $id );
						} catch ( \Throwable $e ) {
							$one = null;
						}
						$one = is_array( $one ) && self::id_of( $one ) === $id ? $one : false;
					}
					$live = is_array( $one ) ? $one : null;
				}
				$x = isset( $blind[ $id ] ) || ! is_array( $live ) ? 'unclear' : self::cause_of( $live, $copy, $caught, $now, $live_first, $print );
				if ( '' === $worst || array_search( $x, self::CAUSES, true ) < array_search( $worst, self::CAUSES, true ) ) {
					$worst = $x;
				}
				if ( 'missed' === $x ) {
					$late = max( $late, (int) floor( ( (int) $caught - (int) self::changed_at( $live ) ) / 60 ) );
				}
			}
			$why[ $worst ] = ( $why[ $worst ] ?? 0 ) + 1;
			$miss          = 'missed' === $worst ? max( (int) $miss, $late ) : $miss;
		}
		if ( ! $pairs ) {
			$why['unclear'] = 1;   // the check says they differ, and nothing here shows where
		}
		return array( 'why' => array_intersect_key( array_replace( array_flip( self::CAUSES ), $why ), $why ), 'missed_min' => $miss );
	}

	/** One invoice's cause (see causes()): as the billing system gave it, and as the copy holds it (null: it has none). */
	private static function cause_of( array $live, ?array $copy, ?int $caught, int $now, bool $live_first, callable $print ): string {
		$lt = self::changed_at( $live );
		$ct = null === $copy ? null : self::changed_at( $copy );
		if ( null === $lt || $lt > $now + self::AHEAD_S || ( null !== $copy && null === $ct ) ) {
			return 'unclear';
		}
		$ll = self::changed_at( $live, true );
		if ( null !== $copy ) {
			if ( $lt === $ct && $print( $live, true ) === $print( $copy, false ) ) {
				return 'list';
			}
			$cl = self::changed_at( $copy, true );
			if ( ( $ll !== $lt || $cl !== $ct ) && $lt <= $cl && $ct <= $ll ) {
				return 'unclear';   // in the hour that comes twice nobody can say which of the two is the later
			}
			if ( $lt < $ct ) {
				return $live_first ? 'older' : 'unclear';
			}
			if ( $lt === $ct ) {
				$word = static function ( array $inv ): string {
					return strtolower( trim( is_scalar( $inv['v3_status'] ?? null ) ? (string) $inv['v3_status'] : '' ) );
				};
				$as = array( 'v3_status' => $copy['v3_status'] ?? null, 'status' => $copy['status'] ?? null ) + $live;
				if ( $print( $as, true ) !== $print( $copy, false ) ) {
					return 'silent';
				}
				return 'overdue' === $word( $live ) && 'overdue' !== $word( $copy ) ? 'overdue' : 'status';
			}
		}
		if ( null === $caught ) {
			return 'unclear';
		}
		if ( $lt >= $caught - self::LAG_GRACE_S ) {
			return 'newer';
		}
		return $ll >= $caught - self::LAG_GRACE_S ? 'unclear' : 'missed';
	}

	/**
	 * When the billing system says an invoice last changed (`updated`, 'Y-m-d H:i:s' in its own zone), as unix time, or
	 * null when that is no time. A time that an autumn night has twice reads as the first one, with $later as the second.
	 * The zone: UPDATED_ZONE, or what the filter `zcc_billing_updated_zone` says for a billing system with another.
	 */
	public static function changed_at( array $inv, bool $later = false ): ?int {
		$v = is_string( $inv['updated'] ?? null ) ? trim( $inv['updated'] ) : '';
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $v ) ) {
			return null;
		}
		try {
			$zone = new \DateTimeZone( (string) apply_filters( 'zcc_billing_updated_zone', self::UPDATED_ZONE ) );
			$d    = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $v, $zone );
		} catch ( \Throwable $e ) {
			return null;
		}
		if ( ! $d instanceof \DateTimeImmutable || $d->format( 'Y-m-d' ) !== substr( $v, 0, 10 ) ) {
			return null;
		}
		$t = $d->getTimestamp();
		return $later && ( new \DateTimeImmutable( '@' . ( $t + 3600 ) ) )->setTimezone( $zone )->format( 'Y-m-d H:i:s' ) === $v ? $t + 3600 : $t;
	}

	/** Causes as kept: only the known ones, each a number above 0, worst first. */
	private static function known_causes( $why ): array {
		$out = array();
		foreach ( self::CAUSES as $c ) {
			$n = is_array( $why ) && is_int( $why[ $c ] ?? null ) ? $why[ $c ] : 0;
			if ( $n > 0 ) {
				$out[ $c ] = $n;
			}
		}
		return $out;
	}

	/* ─────────────────────────── answers, and their live re-checks ─────────────────────────── */

	/**
	 * A count was answered: note where it came from, and for an answer from the copy queue one live re-check of it. One
	 * option write; nothing is read here. Never throws.
	 *
	 * @param string     $verb   one of VERBS
	 * @param string     $source 'copy' | 'live' | 'stale' (an old copy, because the billing system could not be read)
	 * @param string     $why    when live: 'shadow' | 'untrusted' | 'recent' | 'error'
	 * @param array|null $job    what counting the same thing again needs: dates, kinds, basis, the asker's id. No figure, no name
	 * @return string the re-check: 'queued' | 'sampled' (one ran within RECHECK_EVERY) | 'pending' (one waits) | 'none' | 'not queued' | 'error'
	 */
	public static function note_answer( string $verb, string $source, string $why = '', ?array $job = null ): string {
		try {
			if ( ZCC_Invoice_Copy::off() || ! in_array( $verb, self::VERBS, true ) ) {
				return 'none';   // switched off: nothing is kept, not even a tally
			}
			$a   = self::answers();
			$src = in_array( $source, array( 'copy', 'stale' ), true ) ? $source : 'live';
			$a[ $src ]++;
			if ( 'live' === $src ) {
				$a['why'][ $why ] = (int) ( $a['why'][ $why ] ?? 0 ) + 1;
			}
			$a['since'] = $a['since'] ?: ZCC_Invoice_Copy::now();
			$re = 'copy' === $src && null !== $job ? self::queue_recheck( $verb, $job, $a ) : 'none';
			update_option( self::ANSWERS_OPTION, $a, false );
			return $re;
		} catch ( \Throwable $e ) {
			return 'error';
		}
	}

	private static function answers(): array {
		$a = get_option( self::ANSWERS_OPTION, array() );
		return array_merge( array( 'copy' => 0, 'live' => 0, 'stale' => 0, 'why' => array(), 'since' => 0, 'queued_at' => array() ), is_array( $a ) ? $a : array() );
	}

	private static function queue_recheck( string $verb, array $job, array &$a ): string {
		$job = self::clean_job( $job );
		if ( '' === $job['date_start'] || '' === $job['date_end'] || ! function_exists( 'wp_schedule_single_event' ) ) {
			return 'not queued';
		}
		$now = ZCC_Invoice_Copy::now();
		$t   = self::tally( self::RECHECK_OPTION );
		$ran = (int) ( $t['ran_at'][ $verb ] ?? 0 );
		if ( $ran > 0 && abs( $now - $ran ) < self::RECHECK_EVERY ) {
			return 'sampled';
		}
		if ( self::waiting( $verb, $a, $t ) ) {
			return 'pending';   // never two, so nothing piles up where WP-Cron does not run
		}
		if ( true !== wp_schedule_single_event( time() + self::RECHECK_DELAY, self::RECHECK_HOOK, array( $verb, $job ) ) ) {
			return 'not queued';
		}
		$a['queued_at'][ $verb ] = $now;
		return 'queued';
	}

	/** Is a re-check of this verb waiting for WP-Cron? WordPress' own list says, else our note of the last one queued. */
	private static function waiting( string $verb, array $a, array $t ): bool {
		$crons = function_exists( '_get_cron_array' ) ? _get_cron_array() : null;
		if ( ! is_array( $crons ) ) {
			return (int) ( $a['queued_at'][ $verb ] ?? 0 ) > (int) ( $t['taken_at'][ $verb ] ?? 0 );
		}
		foreach ( $crons as $hooks ) {
			foreach ( is_array( $hooks ) ? (array) ( $hooks[ self::RECHECK_HOOK ] ?? array() ) : array() as $event ) {
				if ( is_array( $event ) && $verb === ( $event['args'][0] ?? null ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** A re-check's job with only its known keys, each in its own shape. */
	private static function clean_job( array $job ): array {
		$uid = $job['requesting_user_id'] ?? 0;
		return array(
			'date_start'         => ZCC_Invoice_Copy::day( $job['date_start'] ?? '' ),
			'date_end'           => ZCC_Invoice_Copy::day( $job['date_end'] ?? '' ),
			'date_basis'         => 'issued' === ( $job['date_basis'] ?? '' ) ? 'issued' : 'paid',
			'also_paid'          => ! empty( $job['also_paid'] ),
			'kinds'              => substr( (string) preg_replace( '/[^a-z0-9, _-]/', '', strtolower( is_scalar( $job['kinds'] ?? null ) ? (string) $job['kinds'] : '' ) ), 0, 400 ),
			'requesting_user_id' => is_scalar( $uid ) ? max( 0, (int) $uid ) : 0,
		);
	}

	/**
	 * The live re-check of a copy answer (WP-Cron). The same count twice: from the copy, as the person was answered, then
	 * from the billing system. Claimed before anything is read, so a run the host stops still uses up its 6 hours; a skip
	 * before that reads nothing and does not.
	 *
	 * @return string the verdict, or why it was skipped
	 */
	public static function recheck_run( $verb = '', $job = array() ): string {
		try {
			$verb = is_string( $verb ) ? $verb : '';
			$job  = self::clean_job( is_array( $job ) ? $job : array() );
			if ( ZCC_Invoice_Copy::off() || ! ZCC_Invoice_Copy::in_cron() ) {
				return 'not now';   // a person's request never pays for this
			}
			if ( ! in_array( $verb, self::VERBS, true ) || '' === $job['date_start'] || '' === $job['date_end'] ) {
				return self::skip( self::RECHECK_OPTION, 'bad_job' );
			}
			$now = ZCC_Invoice_Copy::now();
			$t   = self::tally( self::RECHECK_OPTION );
			$t['taken_at'][ $verb ] = $now;
			update_option( self::RECHECK_OPTION, $t, false );
			$ran = (int) ( $t['ran_at'][ $verb ] ?? 0 );
			if ( $ran > 0 && abs( $now - $ran ) < self::RECHECK_EVERY ) {
				return self::skip( self::RECHECK_OPTION, 'sampled' );
			}
			$age = self::request_age();
			if ( null !== $age && $age > self::RECHECK_LATE_S ) {
				return self::skip( self::RECHECK_OPTION, 'late' );
			}
			if ( ZCC_Invoice_Copy::zana_reading() ) {
				return self::skip( self::RECHECK_OPTION, 'ledger_running' );
			}
			$due = function_exists( 'wp_next_scheduled' ) ? wp_next_scheduled( ZCC_Invoice_Copy::ZANA_CRON_HOOK ) : false;
			if ( false !== $due && (int) $due <= time() ) {
				return self::skip( self::RECHECK_OPTION, 'ledger_due' );
			}
			$t = self::tally( self::RECHECK_OPTION );
			$t['ran_at'][ $verb ] = $now;
			update_option( self::RECHECK_OPTION, $t, false );

			$about = array( 'basis' => $job['date_basis'], 'from' => $job['date_start'], 'to' => $job['date_end'] );
			$run   = static function () use ( $verb, $job ) {
				return ZCC_ZANA_Bridge::recount( $verb, $job );
			};
			$t0     = microtime( true );
			$caught = ZCC_Invoice_Copy::caught_up_at();
			$copy   = self::from_copy( $run );
			if ( is_string( $copy ) ) {
				self::record( self::RECHECK_OPTION, $verb, array( 'verdict' => $copy ), $t0, $about );
				return $copy;
			}
			$stops  = ZCC_FreshBooks::deadline_stops();
			$budget = null !== self::$budget ? (float) self::$budget : (float) self::RECHECK_BUDGET;
			$t1     = microtime( true );
			$prev   = ZCC_FreshBooks::begin_recording();
			$live   = null;
			try {
				$live = ZCC_FreshBooks::with_deadline( $budget, static function () use ( $run ) {
					return ZCC_FreshBooks::with_source( 'live', $run );
				} );
			} catch ( \Throwable $e ) {
				$live = null;
			} finally {
				$reads = ZCC_FreshBooks::end_recording( $prev );
			}
			$no = self::refused( is_array( $live ) ? $live : array(), $reads, 0.0 );
			if ( 'live_failed' === $no && ( ZCC_FreshBooks::deadline_stops() > $stops || microtime( true ) - $t1 >= $budget ) ) {
				$no = 'slow';
			}
			if ( '' === $no && ! self::memory_for( $reads ) ) {
				$no = 'memory';
			}
			if ( '' !== $no ) {
				return self::skip( self::RECHECK_OPTION, $no );
			}
			$c     = self::compare( $reads, $copy['reads'], $live, $copy['result'], array( 'ZCC_Invoice_Copy', 'seal' ) );
			$asked = 0;
			$ask   = static function ( string $id ) use ( &$asked, $t1, $budget ): ?array {
				$left = $budget - ( microtime( true ) - $t1 );
				if ( $asked >= self::ASK_MAX || $left < ZCC_FreshBooks::DEADLINE_MIN_S + 1 || ! ctype_digit( $id ) ) {
					return null;
				}
				$asked++;
				return ZCC_FreshBooks::read_invoice_now( (int) $id, (int) floor( $left ) );
			};
			$c += self::why( $c['verdict'], $reads, $copy['reads'], $live, $copy['result'], $caught, false, $ask );
			self::record( self::RECHECK_OPTION, $verb, $c, $t0, $about );
			return $c['verdict'];
		} catch ( \Throwable $e ) {
			error_log( 'Commission invoice copy: a live re-check stopped (' . get_class( $e ) . ').' );
			return 'error';
		}
	}

	/* ─────────────────────────── what is kept ─────────────────────────── */

	/** The tally under one option: totals by verdict, checks by worst cause, skips by reason, the last KEEP checks, and when each verb ran. */
	private static function tally( string $option ): array {
		$t = get_option( $option, array() );
		$t = is_array( $t ) ? $t : array();
		foreach ( array( 'totals', 'why', 'skipped', 'last', 'ran_at', 'taken_at' ) as $k ) {
			$t[ $k ] = is_array( $t[ $k ] ?? null ) ? $t[ $k ] : array();
		}
		return $t;
	}

	private static function skip( string $option, string $why ): string {
		$t = self::tally( $option );
		$t['skipped'][ $why ] = (int) ( $t['skipped'][ $why ] ?? 0 ) + 1;
		update_option( $option, $t, false );
		return 'skipped ' . str_replace( '_', ' ', $why );
	}

	private static function record( string $option, string $verb, array $c, float $t0, array $about ): void {
		$t    = self::tally( $option );
		$kind = 0 === strpos( $c['verdict'], 'not trusted' ) ? 'not trusted' : $c['verdict'];
		$add  = array( 'runs' => 1, $kind => 1 );
		if ( ! empty( $c['whole'] ) && 'differs' === $c['whole'] && 'differs ids' !== $kind ) {
			$add['whole differs'] = 1;
		}
		if ( ! empty( $c['sealed'] ) ) {
			$add['sealed'] = (int) $c['sealed'];
		}
		foreach ( $add as $k => $n ) {
			$t['totals'][ $k ] = (int) ( $t['totals'][ $k ] ?? 0 ) + $n;
		}
		$why = self::known_causes( $c['why'] ?? null );
		if ( $why ) {
			$t['why'][ key( $why ) ] = (int) ( $t['why'][ key( $why ) ] ?? 0 ) + 1;   // the check, under its worst cause
		}
		$at = ZCC_Invoice_Copy::caught_up_at();
		array_unshift( $t['last'], array(
			'at'      => ZCC_Invoice_Copy::now(),
			'verb'    => $verb,
			'verdict' => $c['verdict'],
			'basis'   => 'issued' === ( $about['basis'] ?? '' ) ? 'issued' : 'paid',
			'from'    => ZCC_Invoice_Copy::day( $about['from'] ?? '' ),
			'to'      => ZCC_Invoice_Copy::day( $about['to'] ?? '' ),
			'order'   => (string) ( $c['order'] ?? '' ),
			'whole'   => (string) ( $c['whole'] ?? '' ),
			'lag_min' => null === $at ? null : (int) floor( ( ZCC_Invoice_Copy::now() - $at ) / 60 ),
			'ms'      => (int) round( ( microtime( true ) - $t0 ) * 1000 ),
		) + ( $why ? array( 'why' => $why ) + array_intersect_key( $c, array( 'answer' => 1, 'missed_min' => 1 ) ) : array() ) );
		$t['last'] = array_slice( $t['last'], 0, self::KEEP );
		update_option( $option, $t, false );
	}

	/** For the settings screen: where the counts came from, and each check's totals and skips. Counts and codes only. */
	public static function status(): array {
		$a = self::answers();
		$s = self::tally( self::SHADOW_OPTION );
		$r = self::tally( self::RECHECK_OPTION );
		return array(
			'copy'    => (int) $a['copy'],
			'live'    => (int) $a['live'],
			'stale'   => (int) $a['stale'],
			'why'     => $a['why'],
			'since'   => (int) $a['since'],
			'shadow'  => array( 'totals' => $s['totals'], 'why' => self::known_causes( $s['why'] ), 'skipped' => $s['skipped'] ),
			'recheck' => array( 'totals' => $r['totals'], 'why' => self::known_causes( $r['why'] ), 'skipped' => $r['skipped'] ),
		);
	}

	/**
	 * The last checks of one kind ('shadow' | 'recheck'), newest first, each value one of its known words, a date or a
	 * number of minutes; anything else in the store reads ''.
	 *
	 * @return array[] { at: int, basis, verdict, order, whole, from, to, lag_min: int|null }, and for a check that says why
	 *                 it differed: why (cause => how many invoices), answer 'same' | 'differs' | '', missed_min: int|null
	 */
	public static function rows( string $which, int $n = self::SHOWN ): array {
		$out = array();
		foreach ( array_slice( self::tally( 'recheck' === $which ? self::RECHECK_OPTION : self::SHADOW_OPTION )['last'], 0, max( 0, $n ) ) as $e ) {
			if ( ! is_array( $e ) ) {
				continue;
			}
			$word = static function ( string $k, string $re ) use ( $e ) {
				$v = is_scalar( $e[ $k ] ?? null ) ? (string) $e[ $k ] : '';
				return preg_match( $re, $v ) ? $v : '';
			};
			$why   = self::known_causes( $e['why'] ?? null );
			$out[] = array(
				'at'      => (int) ( $e['at'] ?? 0 ),
				'basis'   => $word( 'basis', '/^(paid|issued)$/D' ),
				'verdict' => $word( 'verdict', '/^(same|differs (ids|amounts|counts)|not trusted [a-z ]{1,30})$/D' ),
				'order'   => $word( 'order', '/^(same|differs)$/D' ),
				'whole'   => $word( 'whole', '/^(same|differs)$/D' ),
				'from'    => ZCC_Invoice_Copy::day( $e['from'] ?? '' ),
				'to'      => ZCC_Invoice_Copy::day( $e['to'] ?? '' ),
				'lag_min' => is_int( $e['lag_min'] ?? null ) ? $e['lag_min'] : null,
			) + ( $why ? array(
				'why'        => $why,
				'answer'     => $word( 'answer', '/^(same|differs)$/D' ),
				'missed_min' => is_int( $e['missed_min'] ?? null ) ? $e['missed_min'] : null,
			) : array() );
		}
		return $out;
	}

	/* ─────────────────────────── time and memory ─────────────────────────── */

	/** How long this request has run, in seconds, or null when that is not known. */
	private static function request_age(): ?float {
		$began = null !== self::$request_start ? (float) self::$request_start : (float) ( $_SERVER['REQUEST_TIME_FLOAT'] ?? 0 ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- PHP's own clock, cast to a number
		return $began > 0 ? microtime( true ) - $began : null;
	}

	private static function most( array $reads ): int {
		$n = 0;
		foreach ( $reads as $r ) {
			$n = max( $n, count( (array) ( $r['invoices'] ?? array() ) ) );
		}
		return $n;
	}

	private static function memory_for( array $reads ): bool {
		return ZCC_Invoice_Copy::memory_below( 0.75, self::most( $reads ) * self::ROW_BYTES );
	}
}
