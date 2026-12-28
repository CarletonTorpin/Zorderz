<?php
/**
 * ZEST_Accept_Watch - a customer's acceptance noticed within minutes, not when someone happens to look.
 *
 * Every 5 minutes, in WP-Cron (never while a person waits):
 *
 *   candidates  this app's estimates with a billing id, not accepted, made in the last LOOKBACK_DAYS
 *   list read   one page of the billing system's recent estimates (no lines): every recent estimate's status in one
 *               call; only estimates whose id this app holds count, matched exactly
 *   single read what no list returned, oldest-read first, a few a pass (MAX_CALLS), each waiting at most CALL_S
 *   noted       what each comes to there, and whether it is still there, for the lists of open estimates (ZEST_Last_Word)
 *   stamp       stamp(): one atomic conditional update records it once and fires the event once, whichever path
 *               noticed it (the watch, the twice-daily sync, a person). A test estimate of a Privacy View account is
 *               recorded and nothing is fired, whichever path (ZEST_PV_Test::stamp())
 *
 * The status is read as a SIGNAL (ZEST_FreshBooks::reads_accepted: accepted, or already made into an invoice there).
 * The billing system's status does not say WHO
 * accepted (the customer, or staff marking it), so the event says who = 'unknown' unless a person recorded it here
 * (ZEST_Accept_Record), or the customer approved it on the Document desk's own page or signed the agreement on theirs.
 *
 *   do_action( 'zest_estimate_accepted', $row, $source, $detail )
 *     $source: billing (the billing system's status said so) | manual (a person recorded it here) | desk (the customer
 *     approved it on the desk's page; the billing system may not know yet) | agreement (the customer signed the agreement
 *     on their own page; the billing system is not told)
 *     $detail: via (watch | sync | manual | paper: a paper signing recorded here | desk | agreement), who (staff | customer |
 *     unknown), billing_state (accepted | invoiced | manual | waiting: not told yet), salesperson_uids,
 *     salesperson_initials (the people the estimate names, ZEST_Salesperson::for_row), duplicate (another row of the
 *     same billing estimate was accepted first). An estimate made before the watch's first day that was accepted already
 *     when the watch first looked is backlog (is_backlog()): the quiet zest_estimate_accepted_backlog fires instead
 *     (detail backlog and quiet true), so an old acceptance never wakes other apps. Telling the salesperson is the listeners' (the jobs app sends the notice).
 *
 * Off switch: option zest_accept_watch = 'off'. Nothing is logged but ids and counts.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Accept_Watch {

	const HOOK          = 'zest_accept_watch';
	const SCHEDULE      = 'zest_5min';
	const INTERVAL      = 300;
	const SINCE         = 'zest_accept_watch_since';
	const KNOWS         = 'zest_accept_watch_knows';
	const OPEN          = 'zest_accept_watch_open';
	const READS         = 'zest_accept_watch_reads';
	const SWITCH_OPT    = 'zest_accept_watch';
	const LOOKBACK_DAYS = 365;
	const HOT_DAYS      = 21;
	const MAX_CALLS     = 6;
	const CALL_S        = 8;
	const RECHECK_S     = 1800;
	const MAX_STAMPS    = 5;

	/** The paths on which the customer did it: Approve on the Document desk's page, or the agreement signed on theirs. */
	const BY_CUSTOMER = array( 'desk', 'agreement' );

	/** @var callable|null tests: ( method, path ) => decoded answer */
	public static $transport = null;

	public static function init(): void {
		add_filter( 'cron_schedules', array( __CLASS__, 'register_schedule' ) );
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( self::HOOK ) && 'off' !== get_option( self::SWITCH_OPT, 'on' ) ) {
			wp_schedule_event( time() + self::INTERVAL, self::SCHEDULE, self::HOOK );
		}
	}

	public static function register_schedule( $s ) {
		$s                   = is_array( $s ) ? $s : array();
		$s[ self::SCHEDULE ] = array( 'interval' => self::INTERVAL, 'display' => did_action( 'init' ) ? __( 'Every 5 minutes', 'zorderz' ) : 'Every 5 minutes' );   // translated only from init on (WordPress 6.7+)
		return $s;
	}

	public static function unschedule(): void {
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	/**
	 * The watch's first day (Y-m-d H:i:s, UTC): the day it could first tell an acceptance. A site that had no map of its own
	 * could tell none before the statuses had a meaning of their own, so its first day is the first pass after that.
	 */
	public static function since(): string {
		$s = (string) get_option( self::SINCE, '' );
		if ( '' === $s || '1' !== (string) get_option( self::KNOWS, '' ) ) {
			$s = '' === $s || ! ZEST_FreshBooks::status_map() ? gmdate( 'Y-m-d H:i:s' ) : $s;
			update_option( self::SINCE, $s, false );
			update_option( self::KNOWS, '1', false );
		}
		return $s;
	}

	/**
	 * Was this estimate accepted before anybody watched? Made before the first day, never seen open since, and the billing
	 * system does not say that it changed after that day. With nothing more known, an estimate from before the first day
	 * stays quiet.
	 */
	public static function is_backlog( array $row, array $est = array() ): bool {
		$since = self::since();
		$made  = (string) ( $row['created_at'] ?? '' );   // on the site's clock; the first day is in UTC
		$made  = '' !== $made && function_exists( 'get_gmt_from_date' ) ? (string) get_gmt_from_date( $made ) : $made;
		if ( '' === $made || $made >= $since ) {
			return false;
		}
		$open = get_option( self::OPEN, array() );
		if ( is_array( $open ) && isset( $open[ (int) ( $row['id'] ?? 0 ) ] ) ) {
			return false;
		}
		$said    = (string) ( $est['updated'] ?? ( $est['updated_at'] ?? '' ) );
		$changed = '' !== trim( $said ) ? strtotime( $said . ' UTC' ) : 0;
		$first   = strtotime( $since . ' UTC' );
		return ! ( $changed && $first && $changed > $first + 86400 );   // a day's margin: the billing system's clock has a zone of its own
	}

	/** Remember which rows were seen still open, so that a later acceptance of one is news however old the estimate is. */
	private static function keep_open( array $ids ): void {
		$open = get_option( self::OPEN, array() );
		$open = is_array( $open ) ? $open : array();
		$new  = array_diff_key( array_fill_keys( array_map( 'intval', $ids ), 1 ), $open );
		if ( $new ) {
			update_option( self::OPEN, array_slice( $open + $new, -4000, null, true ), false );
		}
	}

	private static function call( string $path ) {
		if ( is_callable( self::$transport ) ) {
			return call_user_func( self::$transport, 'GET', $path );
		}
		$c = class_exists( 'ZEST_FreshBooks' ) ? ZEST_FreshBooks::client() : null;
		if ( ! $c || ! method_exists( $c, 'api_request' ) ) {
			return null;
		}
		try {
			return $c->api_request( 'GET', $path );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	private static function account(): string {
		return class_exists( 'ZDZ_Core_Settings' ) && method_exists( 'ZDZ_Core_Settings', 'get_fb_account_id' ) ? preg_replace( '/[^A-Za-z0-9]/', '', (string) ZDZ_Core_Settings::get_fb_account_id() ) : '';
	}

	/** One pass. Returns { read, stamped } counts. */
	public static function run(): array {
		$out = array( 'read' => 0, 'stamped' => 0 );
		if ( 'off' === get_option( self::SWITCH_OPT, 'on' ) || ! class_exists( 'ZEST_DB' ) || ( ! is_callable( self::$transport ) && ! ZEST_FreshBooks::is_configured() ) ) {
			return $out;
		}
		$acct = self::account();
		if ( '' === $acct && ! is_callable( self::$transport ) ) {
			return $out;
		}
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . ZEST_DB::estimates_table() . " WHERE billing_doc_id <> '' AND status NOT IN ('accepted','converted','declined','void') AND doc_type = 'estimate' AND created_at >= %s ORDER BY id DESC LIMIT 1500", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table())
			gmdate( 'Y-m-d H:i:s', time() - self::LOOKBACK_DAYS * 86400 )
		), ARRAY_A );
		if ( ! $rows ) {
			return $out;
		}
		$by = array();
		foreach ( $rows as $r ) {
			$by[ (string) $r['billing_doc_id'] ][] = $r;
		}
		self::since();
		$began  = time();
		$seen   = array();
		$calls  = 0;
		$resp   = self::call( '/accounting/account/' . $acct . '/estimates/estimates?per_page=100&search[date_min]=' . gmdate( 'Y-m-d', time() - self::HOT_DAYS * 86400 ) );
		$calls++;
		foreach ( (array) ( is_array( $resp ) ? ( $resp['response']['result']['estimates'] ?? array() ) : array() ) as $est ) {
			$id = is_array( $est ) ? (string) ( $est['id'] ?? ( $est['estimateid'] ?? '' ) ) : '';
			if ( '' !== $id && isset( $by[ $id ] ) ) {
				$seen[ $id ] = $est;
			}
		}
		$reads = get_option( self::READS, array() );
		$reads = is_array( $reads ) ? $reads : array();
		$cold  = array_diff_key( $by, $seen );
		uksort( $cold, static function ( $a, $b ) use ( $reads ) { return (int) ( $reads[ $a ] ?? 0 ) <=> (int) ( $reads[ $b ] ?? 0 ); } );
		foreach ( array_keys( $cold ) as $id ) {
			if ( $calls >= self::MAX_CALLS ) {
				break;
			}
			if ( time() - (int) ( $reads[ $id ] ?? 0 ) < self::RECHECK_S ) {
				continue;
			}
			$one = self::call( '/accounting/account/' . $acct . '/estimates/estimates/' . rawurlencode( (string) $id ) );
			$calls++;
			$reads[ $id ] = time();
			$est = is_array( $one ) ? ( $one['response']['result']['estimate'] ?? null ) : null;
			if ( is_array( $est ) && (string) ( $est['id'] ?? ( $est['estimateid'] ?? '' ) ) === (string) $id ) {
				$seen[ (string) $id ] = $est;
			}
		}
		update_option( self::READS, array_slice( $reads, -2000, null, true ), false );
		$out['read'] = count( $seen );
		if ( class_exists( 'ZEST_Follow_Clock' ) ) {   // sent, opened, replied: what the follow-up line says, from what was read
			foreach ( $seen as $id => $est ) {
				ZEST_Follow_Clock::keep_status( $by[ $id ], $est );
			}
		}
		if ( class_exists( 'ZEST_Last_Word' ) ) {   // each one's total, and whether it is still there, for the lists: it was in the answer
			ZEST_Last_Word::heard( $seen, $began );
		}
		$open = array();
		foreach ( $seen as $id => $est ) {
			if ( ! ZEST_FreshBooks::reads_accepted( $est ) ) {
				if ( '' !== ZEST_FreshBooks::status_signal( $est ) ) {
					$open = array_merge( $open, array_column( $by[ $id ], 'id' ) );
				}
				continue;
			}
			if ( $out['stamped'] >= self::MAX_STAMPS ) {
				continue;
			}
			foreach ( $by[ $id ] as $row ) {
				if ( self::stamp( $row, 'watch', 0, self::is_backlog( $row, $est ), $est ) ) {
					$out['stamped']++;
				}
			}
		}
		self::keep_open( $open );
		return $out;
	}

	/** What the event says about the people and the path. */
	public static function detail( array $row, string $via, int $by, bool $backlog, bool $duplicate, array $est = array() ): array {
		$sp = class_exists( 'ZEST_Salesperson' ) ? ZEST_Salesperson::for_row( $row ) : array( 'salesperson_uids' => array(), 'salesperson_initials' => array() );
		$theirs = in_array( $via, self::BY_CUSTOMER, true );
		return ( $theirs ? array( 'billing_state' => 'waiting' ) : array() ) + array(   // the billing system is told later, or not at all
			'via'                  => $via,
			'who'                  => $by > 0 ? 'staff' : ( $theirs ? 'customer' : 'unknown' ),
			'billing_state'        => $by > 0 ? 'manual' : ( $est && 'invoiced' === ZEST_FreshBooks::status_signal( $est ) ? 'invoiced' : 'accepted' ),
			'salesperson_uids'     => $sp['salesperson_uids'],
			'salesperson_initials' => $sp['salesperson_initials'],
			'backlog'              => $backlog,
			'quiet'                => $backlog,
			'duplicate'            => $duplicate,
		);
	}

	/**
	 * Record one acceptance once and fire its event once (an atomic conditional update: two paths at once never both
	 * fire). $by: the person who recorded it here (0 for the billing system's status, and for a customer's own approval on
	 * their own page, $via one of BY_CUSTOMER). $est: the estimate as the billing system gave it, when that is what showed it.
	 * An estimate that is invoiced already stays invoiced; one an administrator took off the lists (void) is not recorded.
	 * true when this call recorded it.
	 */
	public static function stamp( array $row, string $via, int $by = 0, bool $backlog = false, array $est = array() ): bool {
		if ( class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::may_be_test( $row ) ) {
			return ZEST_PV_Test::stamp( $row, $via, $by );   // (its statement records only a test's: for a row whose mark cannot be read now, the next look does)
		}
		global $wpdb;
		$t  = ZEST_DB::estimates_table();
		$ok = $wpdb->query( $wpdb->prepare(
			"UPDATE {$t} SET status = IF( status = 'converted', status, 'accepted' ), accepted_at = %s, accepted_by = %d, accepted_source = %s WHERE id = %d AND status NOT IN ( 'accepted', 'void' ) AND NOT ( status = 'converted' AND accepted_at IS NOT NULL )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table())
			current_time( 'mysql', true ), $by, substr( $via, 0, 20 ), (int) $row['id']
		) );
		if ( 1 !== (int) $ok ) {
			return false;
		}
		if ( class_exists( 'ZEST_Follow_Clock' ) ) {
			ZEST_Follow_Clock::forget_due();   // an accepted estimate is no longer due
		}
		$dup    = '' !== (string) ( $row['billing_doc_id'] ?? '' ) && (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE billing_doc_id = %s AND status = 'accepted' AND id <> %d", (string) $row['billing_doc_id'], (int) $row['id'] ) ) > 0; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table())
		$backlog = $backlog && in_array( $via, array( 'watch', 'sync' ), true );   // a person's word, or a customer's own, is never old
		$detail  = self::detail( $row, $via, $by, $backlog, $dup, $est );
		$row['status']      = 'converted' === ( $row['status'] ?? '' ) ? 'converted' : 'accepted';
		$row['accepted_by'] = $by;
		$source             = $by <= 0 && in_array( $via, self::BY_CUSTOMER, true ) ? $via : ( $by > 0 ? 'manual' : 'billing' );
		try {
			do_action( $backlog ? 'zest_estimate_accepted_backlog' : 'zest_estimate_accepted', $row, $source, $detail );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Estimates: an acceptance listener failed for estimate id ' . (int) $row['id'] . '.' );
		}
		if ( $by > 0 && function_exists( 'zest_usage' ) ) {
			zest_usage( 'estimate_accepted', (int) $row['id'], array( 'uid' => $by ) );
		}
		return true;
	}
}
