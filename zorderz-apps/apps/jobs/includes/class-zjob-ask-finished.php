<?php
/**
 * ZJOB_Ask_Finished: "At 12 Sample Street. Service finished?", asked once, after Done in the camera.
 *
 * Someone who has just photographed their work at a customer's house has one thing left to do in the app: say that it is
 * finished. When they press Done, the page (assets/js/ask-finished.js) sends the ids of the photos of that session, and this
 * class answers one line or nothing. The line carries the business's own word for the work (the job's kind) and one button.
 * Pressing it finishes the job; leaving it changes nothing.
 *
 * OFF until an administrator turns it on (Settings, Zorderz Jobs; option zjob_ask_finished { on, minutes }; a business's pack
 * may set it: rules, jobs.ask_finished).
 *
 * IT NEVER GUESSES. The newest photo of the session decides, and a line is given only when every one of these holds:
 *   - it is the person's own, taken today, with a place known well enough to say where they stood;
 *   - it was taken at a house where exactly one customer's work is open, and no other house worked at is as near;
 *   - no open work on that street, or of theirs in that town, has an address the map does not know or puts far away: they
 *     may be standing there;
 *   - the open work is one job of theirs, or, where none is, one job they may close for somebody else;
 *   - none of the session's photos was taken for another job;
 *   - their own photos at that house go back the time the setting says (30 minutes by itself), so the photos taken before
 *     the work begins never bring it up;
 *   - it was not asked about this job today, and a street can be named. Never a customer's name.
 * Anything that could not be read is no line. Never on the shared device, for an account in Privacy View, or for a test.
 *
 * FINISHED is the app's own way to finish. Who did the work marks their part complete with the photos they took there
 * (ZJOB_Jobs::worker_complete(): the photos stay required, and somebody else still signs the job off). Who is not on the job
 * and may close it marks it done (ZJOB_Jobs::change_status()). The server goes by what it asked, not by what the page says,
 * and refuses when the job has moved on. It can be undone the same day. What tells others, the CRM's note and the message
 * that it is ready to be signed off, goes out two minutes later and only if it still stands, so a slip tells nobody.
 *
 * COUNTS, NUMBERS ONLY (option zjob_ask_finished_counts, by day, 60 days; Tools, "Finished?" question): how often a line was
 * given, and why not. No names, no addresses, no ids.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Ask_Finished {

	const OPTION = 'zjob_ask_finished';
	const COUNTS = 'zjob_ask_finished_counts';
	const HOOK   = 'zjob_ask_finished_tell';
	const PAGE   = 'zjob-ask-finished';

	const DEF_MINUTES = 30;
	const LIMITS      = array( 5, 240 );       // minutes a business may choose
	const PER_DAY     = 60;                    // Dones of one person looked up a day
	const ASKS_A_DAY  = 20;                    // of those, the ones that reach a job they may finish: few yes or no answers to learn from
	const DAY_PHOTOS  = 500;                   // a person's own photos of today; more: no line, rather than half an answer
	const MAX_ROWS    = 500;                   // open jobs one look at a street or a town may read; more: no line
	const MAX_KEPT    = 12;                    // photos a finish carries
	const TELL_AFTER  = 120;                   // seconds before anybody else hears of it
	const KEEP_DAYS   = 60;
	const NEAR_NUMBER = 100;                   // house numbers this close on one street: a block or so
	const NEAR_DOOR   = 10;                    // and this close: next door, or nearly

	/** Everything the counts tell apart. */
	const KEYS = array( 'asked', 'no_fix', 'none', 'several', 'nearer', 'unplaced', 'other_job', 'not_yours', 'too_early', 'seen_today', 'error', 'shown', 'finished', 'undone' );

	/** @var int|null this moment, for a test */
	public static $now = null;

	public static function init(): void {
		add_action( 'wp_ajax_zjob_ask_finished', array( __CLASS__, 'ajax_ask' ) );
		add_action( 'wp_ajax_zjob_ask_finished_yes', array( __CLASS__, 'ajax_yes' ) );
		add_action( 'wp_ajax_zjob_ask_finished_undo', array( __CLASS__, 'ajax_undo' ) );
		// No _nopriv variants.
		add_action( self::HOOK, array( __CLASS__, 'tell' ), 10, 3 );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_filter( 'zdz_export_non_portable_option_patterns', array( __CLASS__, 'stays_here' ) );
	}

	/** The counts are this site's own. */
	public static function stays_here( $patterns ) {
		$patterns   = is_array( $patterns ) ? $patterns : array();
		$patterns[] = '/^' . self::COUNTS . '$/';
		return $patterns;
	}

	/* ── The setting ─────────────────────────────────────────────────────────────────────────────────────── */

	/** What a setting may hold, or null when it holds nothing of it: { on: bool, minutes: int }. PURE. */
	public static function clean( $v ): ?array {
		if ( ! is_array( $v ) || ! array_intersect( array( 'on', 'minutes' ), array_keys( $v ) ) ) {
			return null;
		}
		$m = $v['minutes'] ?? self::DEF_MINUTES;
		$m = is_numeric( $m ) && (int) $m >= self::LIMITS[0] && (int) $m <= self::LIMITS[1] ? (int) $m : self::DEF_MINUTES;
		return array( 'on' => ! empty( $v['on'] ), 'minutes' => $m );
	}

	public static function settings(): array {
		return self::clean( function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array() ) ?? array( 'on' => false, 'minutes' => self::DEF_MINUTES );
	}

	/** May this person be asked at all? A person of the team, while it is on: never the shared device, nor Privacy View. */
	public static function may_ask( int $uid ): bool {
		if ( $uid <= 0 || ! self::settings()['on'] || ! class_exists( 'ZDZ_Hierarchy' ) || ZDZ_Hierarchy::is_kiosk( $uid ) ) {
			return false;
		}
		return ! class_exists( 'ZDZ_Privacy_View' ) || ( class_exists( 'ZJOB_Project_PV_Test' ) && false === ZJOB_Project_PV_Test::is_pv( $uid ) );
	}

	/** On the page the camera is on, for whoever may be asked. */
	public static function assets( int $uid ): void {
		if ( ! self::may_ask( $uid ) ) {
			return;
		}
		wp_enqueue_script( 'zjob-ask-finished', ZJOB_URL . 'assets/js/ask-finished.js', array( 'zdz-app-js' ), zjob_asset_ver( 'assets/js/ask-finished.js' ), true );
		wp_localize_script( 'zjob-ask-finished', 'zjobAskFinished', array(
			'nonce' => wp_create_nonce( ZJOB_NONCE ),
			'words' => array(
				'finished' => __( 'Finished', 'zorderz' ),
				'undo'     => __( 'Undo', 'zorderz' ),
				'undone'   => __( 'Undone. The job is as it was.', 'zorderz' ),
			),
		) );
	}

	/* ── The day ─────────────────────────────────────────────────────────────────────────────────────────── */

	private static function now(): int {
		return null !== self::$now ? (int) self::$now : time();
	}

	private static function here(): DateTimeImmutable {
		return ( new DateTimeImmutable( '@' . self::now() ) )->setTimezone( function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' ) );
	}

	private static function today(): string {
		return self::here()->format( 'Y-m-d' );
	}

	/* ── The question ────────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * Worked out for one person and the photo ids their page sent, in the order they were taken.
	 *
	 * @return array{outcome:string,line:?array} outcome: one of KEYS, or 'off' (not asked at all); line: { job_id, project_id, text }
	 */
	public static function decide( int $uid, array $media_ids ): array {
		$no = static function ( string $why ): array {
			return array( 'outcome' => $why, 'line' => null );
		};
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $media_ids ), static function ( $i ) {
			return $i > 0;
		} ) ) );
		if ( ! $ids || ! self::may_ask( $uid ) || ! self::spend( $uid, 'looks', self::PER_DAY ) ) {
			return $no( 'off' );
		}
		try {
			return self::work_out( $uid, array_slice( $ids, -ZJOB_Installs::MAX_MEDIA ), $no );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs: whether work is finished could not be asked (' . get_class( $e ) . ').' );
			return $no( 'error' );
		}
	}

	/** Take one of a person's looks or asks of the day; false when none is left. */
	private static function spend( int $uid, string $what, int $most ): bool {
		$key  = 'zjob_askfin_' . $what . '_' . $uid . '_' . str_replace( '-', '', self::today() );
		$used = (int) get_transient( $key );
		if ( $used >= $most ) {
			return false;
		}
		set_transient( $key, $used + 1, DAY_IN_SECONDS );
		return true;
	}

	/** A read that was not answered ends the question. */
	private static function read( ?array $x ): array {
		global $wpdb;
		if ( null === $x || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
			throw new RuntimeException( 'unread' );
		}
		return $x;
	}

	private static function work_out( int $uid, array $ids, callable $no ): array {
		$mine = self::read( self::own_photos( $uid ) ); // today's, with a place known well enough: [ id => { lat, lng, acc, at, for } ]
		$last = $mine[ (int) end( $ids ) ] ?? null;
		if ( ! $last ) {
			return $no( 'no_fix' ); // an older good one may be from the house they have just left
		}
		$pt     = array( array( 'id' => 0 ) + $last );
		$houses = self::read( ZJOB_Installs::houses_worked_at( $pt ) );
		$at     = array(); // the houses that photo was taken at => how far
		foreach ( $houses as $k => $h ) {
			$v = ZJOB_Installs::verdict_for( $h, $pt );
			if ( 'match' === $v['verdict'] ) {
				$at[ $k ] = (float) $v['distance_m'];
			}
		}
		if ( ! $at ) {
			return $no( 'none' );
		}

		// The open work there, by the Project it belongs to (a job in none stands by itself).
		list( $work, $sold ) = self::open_at( $houses, array_keys( $at ) );
		if ( ! $work ) {
			return $no( 'none' );
		}
		if ( count( $work ) + count( array_diff_key( $sold, $work ) ) > 1 ) {
			return $no( 'several' ); // two customers, or a sold one nobody has made a job of yet
		}
		$pid  = (string) key( $work );
		$jobs = reset( $work );
		$own  = array_filter( $jobs, static function ( $j ) use ( $uid ) {
			return (int) $j['assigned_user_id'] === $uid;
		} );
		$may  = $own ? $own : array_filter( $jobs, static function ( $j ) use ( $uid ) {
			return ZJOB_Jobs::actor_can_close( $uid, $j );
		} );
		if ( ! $may ) {
			return $no( 'not_yours' );
		}
		if ( ! self::spend( $uid, 'asks', self::ASKS_A_DAY ) ) {
			return $no( 'off' );
		}
		if ( count( $may ) > 1 ) {
			return $no( 'several' );
		}
		$job  = reset( $may );
		$id   = (int) $job['id'];
		$here = array(); // the houses of this work
		foreach ( $houses as $k => $h ) {
			if ( isset( $h['jobs'][ $id ] ) || isset( $h['projects'][ $pid ] ) ) {
				$here[ $k ] = $h;
			}
		}
		$near = array_intersect_key( $at, $here );
		if ( ! $near ) {
			return $no( 'none' );
		}

		// Their own word first: a photo taken for another job means they were at that one.
		foreach ( $ids as $mid ) {
			$for = self::taken_for( $mid, $uid );
			if ( null === $for ) {
				throw new RuntimeException( 'unread' );
			}
			if ( $for > 0 && $for !== $id ) {
				return $no( 'other_job' );
			}
		}
		foreach ( array_diff_key( $at, $here ) as $d ) {
			if ( $d <= min( $near ) ) {
				return $no( 'nearer' ); // another house worked at is as near to where they stood
			}
		}
		$address = (string) $houses[ array_search( min( $near ), $near, true ) ]['address'];
		if ( self::unplaced_near( $address, $id, $pid, $uid, $houses, $last ) ) {
			return $no( 'unplaced' );
		}

		// How long they have been there, by when their own photos of today at this house reached the server.
		$there = array_filter( $mine, static function ( $p ) use ( $here, $houses ) {
			$q = array( array( 'id' => 0 ) + $p );
			$d = self::nearest( $here, $q );
			return null !== $d && $d < ( self::nearest( array_diff_key( $houses, $here ), $q ) ?? INF );
		} );
		if ( ! $there || self::here()->getTimestamp() - min( array_column( $there, 'at' ) ) < 60 * self::settings()['minutes'] || count( $there ) < ( $own ? ZJOB_Jobs::min_finish_photos() : 0 ) ) {
			return $no( 'too_early' ); // it is not used up: the photos after the work get it
		}
		$street = self::street( $address );
		if ( '' === $street ) {
			return $no( 'none' );
		}
		$ask = array(
			'expect' => (string) $job['status'],
			'worker' => (bool) $own,
			'photos' => array_slice( array_keys( $there ), -self::MAX_KEPT ),
			'gps'    => array( 'lat' => $last['lat'], 'lng' => $last['lng'], 'accuracy' => $last['acc'] ),
			'at'     => self::now(),
		);
		if ( ! self::remember( $uid, $id, $ask, true ) ) {
			return $no( 'seen_today' );
		}
		return array(
			'outcome' => 'shown',
			'line'    => array(
				'job_id'     => $id,
				'project_id' => 0 === strpos( $pid, 'job:' ) ? '' : $pid,
				/* translators: 1: a street, such as "12 Sample Street"; 2: the business's word for the kind of work, such as "Service" */
				'text'       => sprintf( __( 'At %1$s. %2$s finished?', 'zorderz' ), $street, zjob_component_label( (string) ( ZJOB_Jobs::get( $id )['component'] ?? '' ) ) ),
			),
		);
	}

	/**
	 * A person's own photos of today that say where they were: [ id => { lat, lng, acc, at } ], in the order they came. `at` is
	 * when the server got it, never what a phone's clock says. Null when unread, or when there are more than can be read.
	 */
	private static function own_photos( int $uid ): ?array {
		global $wpdb;
		$from = self::here()->setTime( 0, 0 );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, gps_lat, gps_lng, meta_json, media_type, filename, file_url, created_at FROM {$wpdb->prefix}zdz_user_media WHERE user_id = %d AND media_type = 'photo' AND created_at >= %s AND created_at < %s AND COALESCE( captured_at, created_at ) >= %s AND gps_lat IS NOT NULL ORDER BY id ASC LIMIT %d",
			$uid, $from->format( 'Y-m-d H:i:s' ), $from->modify( '+1 day' )->format( 'Y-m-d H:i:s' ), $from->format( 'Y-m-d H:i:s' ), self::DAY_PHOTOS + 1
		), ARRAY_A );
		if ( ! is_array( $rows ) || count( $rows ) > self::DAY_PHOTOS ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $r ) {
			$acc = ZJOB_Installs::accuracy_of( (string) $r['meta_json'] );
			if ( null === $acc || $acc > ZJOB_Installs::usable_acc() || ! ZJOB_Project_Locate::is_point( $r['gps_lat'], $r['gps_lng'] ) || ZJOB_Project_Photos::is_document( $r ) ) {
				continue;
			}
			$out[ (int) $r['id'] ] = array( 'lat' => (float) $r['gps_lat'], 'lng' => (float) $r['gps_lng'], 'acc' => $acc,
				'at' => ( new DateTimeImmutable( (string) $r['created_at'], $from->getTimezone() ) )->getTimestamp() );
		}
		return $out;
	}

	/**
	 * The open work at these houses: [ [ Project (or 'job:' and the job's id) => its open jobs there ], [ sold Projects there
	 * that nobody has made a job of ] ]. A Project's jobs are all of its jobs, whichever way their address is written.
	 */
	private static function open_at( array $houses, array $keys ): array {
		$pids = array();
		$jobs = array();
		foreach ( $keys as $k ) {
			$pids += (array) $houses[ $k ]['projects'];
			$jobs += (array) $houses[ $k ]['jobs'];
		}
		$of   = self::read( Zjob_Project::of_jobs( array_keys( $jobs ) ) );
		$pids = array_values( array_unique( array_merge( array_map( 'strval', array_keys( $pids ) ), array_values( array_filter( $of, 'strlen' ) ) ) ) );
		$work = array();
		$sold = array();
		$over = $pids ? self::read( ZJOB_Project_Marks::rows( $pids ) ) : array();
		foreach ( $pids ? self::read( Zjob_Project::brief( $pids ) ) : array() as $pid => $p ) {
			if ( ! $p ) {
				throw new RuntimeException( 'unread' ); // it was there a moment ago
			}
			$all = $p['jobs'];
			foreach ( $all as $j ) {
				if ( self::is_open( $j ) ) {
					$work[ (string) $pid ][ (int) $j['id'] ] = $j;
				}
			}
			$live = array_filter( $all, static function ( $j ) {
				return 'cancelled' !== (string) $j['status'];
			} );
			if ( ! $live && ! in_array( $p['state'], array( 'completed', 'cancelled' ), true ) && ! ZJOB_Project_Marks::is_over( $over[ $pid ] ?? ZJOB_Project_Marks::NONE ) && in_array( Zjob_Project::quote_state( (string) $pid ), array( 'accepted', 'invoiced' ), true ) ) {
				$sold[ (string) $pid ] = true;
			}
		}
		foreach ( $jobs as $id => $j ) {
			if ( '' === (string) ( $of[ (int) $id ] ?? '' ) && self::is_open( $j ) ) {
				$work[ 'job:' . (int) $id ] = array( (int) $id => $j );
			}
		}
		return array( $work, $sold );
	}

	private static function is_open( array $job ): bool {
		return in_array( (string) $job['status'], array( 'open', 'in_progress' ), true );
	}

	/** The job this person says a photo was taken for (the camera opened from it, or added to it), 0 for none; null when unread. */
	private static function taken_for( int $mid, int $uid ): ?int {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT source_ref, meta_json FROM {$wpdb->prefix}zdz_user_media WHERE id = %d AND user_id = %d", $mid, $uid ), ARRAY_A );
		if ( '' !== (string) $wpdb->last_error ) {
			return null;
		}
		$m   = is_array( $r ) ? json_decode( (string) $r['meta_json'], true ) : null;
		$for = is_array( $m ) ? (int) ( $m['job_id'] ?? 0 ) : 0;
		return $for > 0 ? $for : ( is_array( $r ) && preg_match( '/\Ajobphoto:(\d+)\z/', (string) $r['source_ref'], $x ) ? (int) $x[1] : 0 );
	}

	/** How far these points are from the nearest of the houses they were taken at; null when they were taken at none. */
	private static function nearest( array $houses, array $pts ): ?float {
		$best = null;
		foreach ( $houses as $h ) {
			$v = ZJOB_Installs::verdict_for( $h, $pts );
			if ( 'match' === $v['verdict'] && ( null === $best || $v['distance_m'] < $best ) ) {
				$best = (float) $v['distance_m'];
			}
		}
		return $best;
	}

	/* ── A house the look-up may not have seen ───────────────────────────────────────────────────────────── */

	/**
	 * May they be standing at a house whose place is not known, or known wrong? The houses found ($houses) are the only proof
	 * that one was seen. Of the open jobs, and the sold Projects, that were not, one is a doubt when it is on this street, in
	 * a town that may be this one, and has no place, a place within reach of the photo that the look-up should have found, or
	 * a number a block or so from this one's; and so is a job of their own in the same town that has no place. A seen house a
	 * few doors along that stands further off than next door can be means that one of the two is misplaced: a doubt as well.
	 * Throws when it could not be read whole.
	 */
	private static function unplaced_near( string $address, int $job, string $pid, int $uid, array $houses, array $photo ): bool {
		global $wpdb;
		$me = self::parts( $address );
		if ( ! $me ) {
			return true; // work whose street cannot be told is never asked about
		}
		$seen = array();
		foreach ( $houses as $h ) {
			$seen += array_fill_keys( array_map( 'intval', array_keys( $h['jobs'] ) ), true );
			$p     = self::parts( (string) $h['address'] );
			if ( $p && $p['street'] === $me['street'] && $p['num'] !== $me['num'] && abs( $p['num'] - $me['num'] ) <= self::NEAR_DOOR && 'match' !== ZJOB_Installs::verdict_for( $h, array( array( 'id' => 0 ) + $photo ) )['verdict'] && self::same_town( $p, $me ) ) {
				return true;
			}
		}
		$cols = 'SELECT id, estimate_id, assigned_user_id, customer_name, customer_address FROM ' . ZJOB_DB::table() . " WHERE status IN ('open','in_progress') AND id <> %d AND ";
		$tail = ( class_exists( 'ZJOB_Project_PV_Test' ) ? ZJOB_Project_PV_Test::jobs_sql( 0 ) : '' ) . ' ORDER BY id ASC LIMIT ' . ( self::MAX_ROWS + 1 );
		$rows = array();
		foreach ( array(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table and fixed SQL; every value is a placeholder.
			$wpdb->get_results( $wpdb->prepare( $cols . 'customer_address LIKE %s' . $tail, $job, '%' . $wpdb->esc_like( $me['street'] ) . '%' ), ARRAY_A ),
			$wpdb->get_results( $wpdb->prepare( $cols . 'assigned_user_id = %d' . $tail, $job, $uid ), ARRAY_A ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- as above.
		) as $got ) {
			if ( count( self::read( $got ) ) > self::MAX_ROWS ) {
				throw new RuntimeException( 'more than can be read' );
			}
			foreach ( $got as $r ) {
				$rows[ (int) $r['id'] ] = $r;
			}
		}
		$rows = array_diff_key( $rows, $seen, array_flip( class_exists( 'ZJOB_Handoff' ) ? array_map( 'intval', ZJOB_Handoff::cleared_ids() ) : array() ) );
		$of   = self::read( Zjob_Project::of_jobs( array_keys( $rows ) ) );
		$look = array(); // address => is it a job of their own?
		foreach ( $rows as $id => $r ) {
			if ( (string) ( $of[ $id ] ?? '' ) === $pid || ZJOB_Project_Locate::is_test( (string) ( $of[ $id ] ?? '' ), (string) $r['customer_name'] ) ) {
				continue;
			}
			$look[ trim( (string) $r['customer_address'] ) ] = ! empty( $look[ trim( (string) $r['customer_address'] ) ] ) || (int) $r['assigned_user_id'] === $uid;
		}
		foreach ( self::unplaced_sold( $me['street'], $pid ) as $a ) {
			$look += array( $a => false );
		}
		if ( ! $look ) {
			return false;
		}
		$pts = ZJOB_Project_Locate::points_for( array_filter( array_map( 'strval', array_keys( $look ) ), 'strlen' ) );
		self::read( $pts );
		foreach ( $look as $a => $theirs ) {
			$a  = (string) $a;
			$at = $pts[ $a ] ?? null;
			$p  = self::parts( $a );
			$on = $p ? $p['street'] === $me['street'] : false !== stripos( $a, $me['street'] );
			if ( $on && ( ! $p || self::same_town( $p, $me ) ) ) {
				if ( ! $at || ! $p || abs( $p['num'] - $me['num'] ) <= self::NEAR_NUMBER || ZJOB_Project_Locate::dist_m( $photo['lat'], $photo['lng'], $at['lat'], $at['lng'] ) <= ZJOB_Installs::HOUSE_NEAR_M ) {
					return true;
				}
			} elseif ( $theirs && ! $at && ( ! $p || self::same_town( $p, $me ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** The addresses of sold Projects on a street that have no place on the map and no job. @return string[] */
	private static function unplaced_sold( string $street, string $but ): array {
		$ids  = ZJOB_Project_Locate::search( $street, 200 );
		$rows = array_filter( self::read( ZJOB_Project_Locate::rows( $ids ) ), static function ( $r ) use ( $but ) {
			return null === $r['lat'] && ! $r['is_test'] && $r['project_id'] !== $but && '' !== trim( $r['address'] );
		} );
		$out = array();
		foreach ( $rows ? self::read( Zjob_Project::brief( array_keys( $rows ) ) ) : array() as $pid => $p ) {
			if ( $p && ! in_array( $p['state'], array( 'completed', 'cancelled' ), true ) && in_array( Zjob_Project::quote_state( (string) $pid ), array( 'accepted', 'invoiced' ), true ) ) {
				$out[] = trim( $rows[ $pid ]['address'] );
			}
		}
		return $out;
	}

	/**
	 * An address taken apart to compare it: { num, street (its name alone: no direction before it, no type after it), zip, city
	 * }, or null when it does not begin with a house number and a name. PURE but for the region's own street types.
	 */
	public static function parts( string $address ): ?array {
		$a = ZJOB_Parcels::addr( ZJOB_Parcels::bare( $address ) );
		$w = $a ? $a['words'] : array();
		while ( count( $w ) > 1 && in_array( $w[0], ZJOB_Parcels::DIRS, true ) ) {
			array_shift( $w );
		}
		$name = array();
		foreach ( $w as $i => $x ) {
			if ( $i > 0 && ( ZJOB_Parcels::is_street_type( $x ) || in_array( $x, ZJOB_Parcels::DIRS, true ) || in_array( $x, ZJOB_Parcels::UNIT_WORDS, true ) || ctype_digit( $x[0] ) ) ) {
				break;
			}
			$name[] = $x;
		}
		return $name ? array( 'num' => $a['num'], 'street' => implode( ' ', $name ), 'zip' => $a['zip'], 'city' => strtolower( ZJOB_My_Next::city_of( $address ) ) ) : null;
	}

	/** May two addresses be in one town? Yes unless both say another one: a mistyped code is how an address loses its place. PURE. */
	private static function same_town( array $a, array $b ): bool {
		$zip  = '' !== $a['zip'] && '' !== $b['zip'] ? $a['zip'] === $b['zip'] : null;
		$city = '' !== $a['city'] && '' !== $b['city'] ? $a['city'] === $b['city'] : null;
		return true === $zip || true === $city || ( null === $zip && null === $city );
	}

	/* ── The street, as it is said ───────────────────────────────────────────────────────────────────────── */

	/**
	 * The house number and street, up to the word that ends a street's name, or '' when none does: what follows could be a
	 * unit or somebody's name, and neither is ever shown. The map's own form of the address goes first, for it holds no name;
	 * only there may the kind of street come before its name ("12 Rue Example").
	 */
	public static function street( string $address ): string {
		global $wpdb;
		$known = class_exists( 'ZDZ_Geocoder' ) && method_exists( 'ZDZ_Geocoder', 'hash' ) ? $wpdb->get_var( $wpdb->prepare( 'SELECT matched_address FROM `' . ZDZ_Geocoder::table() . "` WHERE addr_hash = %s AND status = 'ok'", ZDZ_Geocoder::hash( trim( $address ) ) ) ) : ''; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the geocoder's own table; the value is a placeholder.
		$said  = self::street_part( (string) $known, true );
		return '' !== $said ? ( preg_match( '/\p{Ll}/u', $said ) ? $said : mb_convert_case( $said, MB_CASE_TITLE, 'UTF-8' ) ) : self::street_part( $address, false );
	}

	/** PURE but for the region's own words. $from_map: the address is as the map's own service writes it. */
	public static function street_part( string $address, bool $from_map ): string {
		$line = trim( (string) preg_replace( '/[^\p{L}\p{N}\s\'-]+/u', ' ', ZJOB_Installs::street_line( $address ) ) );
		$w    = array_values( array_filter( (array) preg_split( '/\s+/u', $line ), 'strlen' ) );
		if ( count( $w ) < 3 || ! preg_match( '/^\d+\p{L}?$/u', $w[0] ) ) {
			return '';
		}
		$first = class_exists( 'ZDZ_Sealed' ) && method_exists( 'ZDZ_Sealed', 'street_first_words' ) ? ZDZ_Sealed::street_first_words() : array();
		if ( in_array( mb_strtolower( $w[1] ), $first, true ) ) {
			return $from_map && count( $w ) <= 6 && ! preg_match( '/\d/', implode( '', array_slice( $w, 1 ) ) ) ? implode( ' ', $w ) : '';
		}
		$n = min( count( $w ), 7 );
		for ( $i = 2; $i < $n; $i++ ) {
			if ( ZJOB_Parcels::is_street_type( $w[ $i ] ) ) {
				$i = $i + 2 === count( $w ) && in_array( strtolower( $w[ $i + 1 ] ), ZJOB_Parcels::DIRS, true ) ? $i + 1 : $i; // "12 Oak St N"
				return mb_substr( implode( ' ', array_slice( $w, 0, $i + 1 ) ), 0, 60 );
			}
		}
		return '';
	}

	/* ── What was asked today ────────────────────────────────────────────────────────────────────────────── */

	/** Kept for a day and no longer, and in no file of the company's data: it says where somebody was. */
	private static function asked_key( int $uid ): string {
		return 'zjob_askfin_asked_' . $uid . '_' . str_replace( '-', '', self::today() );
	}

	/** @return array<int,array> job id => what was asked about it today, and what became of it */
	private static function asked( int $uid ): array {
		$m = get_transient( self::asked_key( $uid ) );
		return is_array( $m ) ? $m : array();
	}

	/** Keep what was asked about a job; with $first, false when it was asked about today already. */
	private static function remember( int $uid, int $job, array $ask, bool $first = false ): bool {
		$jobs = self::asked( $uid );
		if ( $first && isset( $jobs[ $job ] ) ) {
			return false;
		}
		$jobs[ $job ] = $ask;
		return false !== set_transient( self::asked_key( $uid ), $jobs, DAY_IN_SECONDS );
	}

	/* ── Finished, and Undo ──────────────────────────────────────────────────────────────────────────────── */

	/**
	 * They say it is finished. Only a job this person was asked about today, as it was then.
	 *
	 * @return array{ok:bool,message:string,undo:bool}
	 */
	public static function finish( int $uid, int $job ): array {
		$no  = static function ( string $why ): array {
			return array( 'ok' => false, 'message' => $why, 'undo' => false );
		};
		$ask = self::may_ask( $uid ) ? ( self::asked( $uid )[ $job ] ?? null ) : null;
		$row = is_array( $ask ) && empty( $ask['done'] ) ? ZJOB_Jobs::get( $job ) : null;
		if ( ! $row ) {
			return $no( __( 'That job was not asked about today. Open it in Jobs.', 'zorderz' ) );
		}
		$moved = __( 'This job has changed since. Open it in Jobs.', 'zorderz' );
		if ( (string) $row['status'] !== $ask['expect'] || ( (int) $row['assigned_user_id'] === $uid ) !== $ask['worker'] ) {
			return $no( $moved );
		}
		if ( $ask['worker'] ) {
			foreach ( (array) $ask['photos'] as $mid ) {
				ZJOB_Media::attach( $job, (int) $mid, array( 'method' => 'asserted', 'confidence' => 'confirmed', 'actor_id' => $uid, 'quiet' => true ) );
			}
			$r = ZJOB_Jobs::worker_complete( $job, (array) $ask['photos'], (array) $ask['gps'], $uid );
			if ( empty( $r['ok'] ) ) {
				return $no( 'photos_required' === $r['error'] ? __( 'Its photos could not be found. Finish it in Jobs.', 'zorderz' ) : $moved );
			}
			$say = ZJOB_Jobs::closes_itself( $row, $uid ) ? __( 'Finished.', 'zorderz' ) : __( 'Marked complete. It can now be signed off.', 'zorderz' );   // it closes when Undo is over: tell()
		} else {
			$r = ZJOB_Jobs::change_status( $job, 'done', $uid, $ask['expect'] );
			if ( empty( $r['ok'] ) ) {
				return $no( $moved );
			}
			$say = __( 'Marked done.', 'zorderz' );
		}
		$now         = (array) ZJOB_Jobs::get( $job );
		$ask['done'] = array( 'status' => (string) ( $now['status'] ?? '' ), 'at' => (string) ( $ask['worker'] ? ( $now['worker_done_at'] ?? '' ) : ( $now['closed_at'] ?? '' ) ) );
		self::remember( $uid, $job, $ask );
		self::count( 'finished' );
		if ( $ask['worker'] ) {
			// Told in a moment, and only if it still stands. Where nothing can be put off, now.
			$args = array( $job, $uid, $ask['done']['at'] );
			if ( true !== wp_schedule_single_event( time() + self::TELL_AFTER, self::HOOK, $args ) ) {
				self::tell( ...$args );
			}
		}
		return array( 'ok' => true, 'message' => $say, 'undo' => true );
	}

	/** The slip taken back: the job as it was when it was asked about, if nobody has touched it since. */
	public static function undo( int $uid, int $job ): array {
		$ask = self::may_ask( $uid ) ? ( self::asked( $uid )[ $job ] ?? null ) : null;
		if ( ! is_array( $ask ) || empty( $ask['done'] ) || ! ZJOB_Jobs::undo_finish( $job, $uid, (string) $ask['expect'], $ask['done'] ) ) {
			return array( 'ok' => false, 'message' => __( 'This job has changed since. Open it in Jobs.', 'zorderz' ) );
		}
		unset( $ask['done'] );
		self::remember( $uid, $job, $ask );
		self::count( 'undone' );
		return array( 'ok' => true, 'message' => __( 'Undone. The job is as it was.', 'zorderz' ) );
	}

	/** Two minutes on: closed where nobody else has a word in it, the CRM's note, and the message that it can be signed off, as when it is finished in Jobs. */
	public static function tell( $job = 0, $uid = 0, $at = '' ): void {
		$row = ZJOB_Jobs::get( (int) $job );
		if ( ! $row || 'pending_close' !== (string) $row['status'] || (string) $row['worker_done_at'] !== (string) $at || (int) $row['assigned_user_id'] !== (int) $uid ) {
			return; // undone, or finished another way: whoever did that has told
		}
		$status = ZJOB_Jobs::close_own( (int) $job, (int) $uid );
		try {
			$photos = class_exists( 'ZJOB_Photos' ) ? ZJOB_Photos::links_for( array_map( 'intval', (array) json_decode( (string) $row['finish_media_ids'], true ) ) ) : array();
			ZJOB_CRM::provider()->post_completion_note( $row, $photos, 1 === (int) $row['finish_verified'], (int) $uid );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs: a finished job was not noted in the CRM (' . get_class( $e ) . ').' );
		}
		if ( 'done' !== $status ) {
			ZJOB_Notify::ready_to_close( $row, (int) $uid );
		}
	}

	/* ── The requests ────────────────────────────────────────────────────────────────────────────────────── */

	/** The signed-in person, or the end of the request. */
	private static function gate(): int {
		check_ajax_referer( ZJOB_NONCE, 'nonce' );
		$uid = (int) get_current_user_id(); // never one from the request
		if ( ! self::may_ask( $uid ) ) {
			wp_send_json_error( array( 'message' => __( 'Not available here.', 'zorderz' ) ), 403 );
		}
		return $uid;
	}

	/** POST zjob_ask_finished { nonce, media_ids: "1,2,3" } -> { line: null or { job_id, project_id, text } }. Nothing says why not. */
	public static function ajax_ask(): void {
		$uid = self::gate();
		$raw = isset( $_POST['media_ids'] ) && is_string( $_POST['media_ids'] ) ? substr( sanitize_text_field( wp_unslash( $_POST['media_ids'] ) ), 0, 2000 ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked in gate().
		$r   = self::decide( $uid, explode( ',', $raw ) );
		if ( 'off' !== $r['outcome'] ) {
			self::count( 'asked' );
			self::count( $r['outcome'] );
		}
		wp_send_json_success( array( 'line' => $r['line'] ) );
	}

	/** POST zjob_ask_finished_yes { nonce, job_id } -> { message, undo }. */
	public static function ajax_yes(): void {
		$uid = self::gate();
		$r   = self::finish( $uid, isset( $_POST['job_id'] ) ? (int) $_POST['job_id'] : 0 ); // phpcs:ignore WordPress.Security.NonceVerification -- checked in gate().
		$r['ok'] ? wp_send_json_success( array( 'message' => $r['message'], 'undo' => $r['undo'] ) ) : wp_send_json_error( array( 'message' => $r['message'] ), 409 );
	}

	/** POST zjob_ask_finished_undo { nonce, job_id } -> { message }. */
	public static function ajax_undo(): void {
		$uid = self::gate();
		$r   = self::undo( $uid, isset( $_POST['job_id'] ) ? (int) $_POST['job_id'] : 0 ); // phpcs:ignore WordPress.Security.NonceVerification -- checked in gate().
		$r['ok'] ? wp_send_json_success( array( 'message' => $r['message'] ) ) : wp_send_json_error( array( 'message' => $r['message'] ), 409 );
	}

	/* ── The counts ──────────────────────────────────────────────────────────────────────────────────────── */

	private static function count( string $key ): void {
		if ( ! in_array( $key, self::KEYS, true ) ) {
			return;
		}
		$all = get_option( self::COUNTS, array() );
		$all = is_array( $all ) ? $all : array();
		$d   = self::today();
		$all[ $d ][ $key ] = (int) ( $all[ $d ][ $key ] ?? 0 ) + 1;
		krsort( $all );
		update_option( self::COUNTS, array_slice( $all, 0, self::KEEP_DAYS, true ), false );
	}

	/** What each count means, for the page. @return array<string,string> */
	private static function meanings(): array {
		return array(
			'asked'      => __( 'Done was pressed with photos', 'zorderz' ),
			'shown'      => __( 'The question was shown', 'zorderz' ),
			'finished'   => __( 'Finished was pressed', 'zorderz' ),
			'undone'     => __( 'Undo was pressed', 'zorderz' ),
			'no_fix'     => __( 'The last photo did not say where it was taken', 'zorderz' ),
			'none'       => __( 'No open work at that house', 'zorderz' ),
			'several'    => __( 'More than one open job there', 'zorderz' ),
			'nearer'     => __( 'Another house was as near', 'zorderz' ),
			'unplaced'   => __( 'Open work close by has an address the map does not know', 'zorderz' ),
			'other_job'  => __( 'The photos were taken for another job', 'zorderz' ),
			'not_yours'  => __( 'Somebody else\'s job', 'zorderz' ),
			'too_early'  => __( 'Not there long enough yet', 'zorderz' ),
			'seen_today' => __( 'Asked about that job already today', 'zorderz' ),
			'error'      => __( 'Something could not be read', 'zorderz' ),
		);
	}

	public static function menu(): void {
		add_management_page( __( '"Finished?" question', 'zorderz' ), __( '"Finished?" question', 'zorderz' ), 'manage_options', self::PAGE, array( __CLASS__, 'page' ) );
	}

	public static function page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'zorderz' ) );
		}
		$all = get_option( self::COUNTS, array() );
		$sum = array( 7 => array(), self::KEEP_DAYS => array() );
		foreach ( is_array( $all ) ? $all : array() as $d => $row ) {
			foreach ( $sum as $days => $x ) {
				if ( (string) $d > self::here()->modify( '-' . $days . ' days' )->format( 'Y-m-d' ) ) {
					foreach ( (array) $row as $k => $n ) {
						$sum[ $days ][ $k ] = ( $sum[ $days ][ $k ] ?? 0 ) + (int) $n;
					}
				}
			}
		}
		echo '<div class="wrap"><h1>' . esc_html__( '"Finished?" question', 'zorderz' ) . '</h1><p>' . esc_html( self::settings()['on']
			? __( 'It is on. After Done in the camera, someone who has been at a customer\'s house for a while is asked once whether the work is finished. These are counts only: no names and no addresses are kept.', 'zorderz' )
			: __( 'It is off. Turn it on in Settings → Zorderz Jobs.', 'zorderz' ) ) . '</p>';
		echo '<table class="widefat striped" style="max-width:760px"><thead><tr><th></th><th>' . esc_html__( 'Last 7 days', 'zorderz' ) . '</th><th>' . esc_html__( 'Last 60 days', 'zorderz' ) . '</th></tr></thead><tbody>';
		foreach ( self::meanings() as $k => $label ) {
			echo '<tr><td>' . esc_html( $label ) . '</td><td>' . (int) ( $sum[7][ $k ] ?? 0 ) . '</td><td>' . (int) ( $sum[ self::KEEP_DAYS ][ $k ] ?? 0 ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}
}
