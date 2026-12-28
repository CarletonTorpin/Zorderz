<?php
/**
 * ZJOB_Installs — the houses the business works at, asked from a place: whose house is this photo or this note at, and
 * who else had work close by on the same day?
 *
 *   houses_worked_at()   every house near some points that a Project or a job is at, grouped by street and number
 *   own_photo_points()   where a person's own photos were taken, read on the server from their ids: a page never sends
 *                        a place of its own, so nobody can sweep the map for past customers
 *   verdict_for()        is one of those points at this house (the platform's same-property rule)?
 *   rows_on()            the jobs scheduled for, or finished on, a day, near some points
 *
 * PUBLISHED. The read verb `jobs.installs_near` answers "which jobs had work on this day near these points?". A receipt
 * asks it before it files a photo, so two neighbours are never mixed up; it hears it also through the filter
 * `zrcpt_same_day_houses`. What it says depends on who asks: everyone allowed gets a key and a point, enough to say
 * "another house had work here"; the street only where the person may see that job in Jobs. Never a name, a phone
 * number, a note or an amount. When it cannot tell, it fails: "could not check" is never "nobody there".
 *
 * "On this day" is the day on the wall at the job: the time zone it was booked in, else the site's.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Installs {

	const VERB         = 'jobs.installs_near';
	const MAX_RADIUS_M = 2000.0;
	const DEF_RADIUS_M = 400.0;
	const MAX_POINTS   = 60;
	const MAX_ROWS     = 2000;  // jobs one question may read; more: no answer, rather than half of one
	const MAX_MEDIA    = 6;     // photos per question
	const HOUSE_NEAR_M = 360.0; // three times the same-property radius: "nearby"

	public static function init(): void {
		add_filter( 'zdz_register_capabilities', array( __CLASS__, 'register' ) );
		add_filter( 'zrcpt_same_day_houses', array( __CLASS__, 'same_day_houses' ), 10, 2 );
	}

	public static function register( $caps ) {
		$caps               = is_array( $caps ) ? $caps : array();
		$caps[ self::VERB ] = array(
			'callable'   => array( __CLASS__, 'from_capability' ),
			'descriptor' => array(
				'verb'          => self::VERB,
				'source'        => 'jobs',
				'app'           => 'jobs',
				'min_tier'      => 'viewer',
				'kiosk'         => false,
				'kiosk_bounded' => true, // the shared device gets keys and points: a check that sees nothing there would be worse
				'side_effect'   => false,
				'confirm'       => false,
				'needs_app'     => false, // someone without Jobs still needs to know a neighbour had work
				'summary'       => __( 'Jobs with work on a day (scheduled or finished) near given map points: keys and points for everyone allowed; the street only where the person may see the job.', 'zorderz' ),
			),
		);
		return $caps;
	}

	/** Points as [ [ lat, lng ], … ], from [ lat, lng ] or { lat, lng }; anything else is left out. PURE. */
	public static function points( $raw ): array {
		$out = array();
		foreach ( (array) $raw as $p ) {
			$lat = is_array( $p ) ? ( $p['lat'] ?? ( $p[0] ?? null ) ) : null;
			$lng = is_array( $p ) ? ( $p['lng'] ?? ( $p[1] ?? null ) ) : null;
			if ( ZJOB_Project_Locate::is_point( $lat, $lng ) ) {
				$out[] = array( (float) $lat, (float) $lng );
				if ( count( $out ) >= self::MAX_POINTS ) {
					break;
				}
			}
		}
		return $out;
	}

	private static function near_any( float $lat, float $lng, array $pts, float $radius_m ): bool {
		foreach ( $pts as $p ) {
			if ( ZJOB_Project_Locate::dist_m( $lat, $lng, $p[0], $p[1] ) <= $radius_m ) {
				return true;
			}
		}
		return false;
	}

	/* ── Work on a day ───────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * jobs.installs_near { date: Y-m-d, points: [ [ lat, lng ], … ], radius_m?, address? } -> { success, houses }.
	 * With `address`, a house at that very address says `is_address`. Who asks (user_id, tier, is_kiosk) is stamped by
	 * the registry, never taken from the caller.
	 */
	public static function from_capability( array $args ): array {
		$no = static function ( string $why ): array {
			return array( 'success' => false, 'error' => $why, 'verb' => self::VERB );
		};
		$date = (string) ( $args['date'] ?? '' );
		if ( ! preg_match( '/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $d ) || ! checkdate( (int) $d[2], (int) $d[3], (int) $d[1] ) ) {
			return $no( __( 'A date (Y-m-d) is required.', 'zorderz' ) );
		}
		$pts    = self::points( $args['points'] ?? array() );
		$radius = isset( $args['radius_m'] ) && is_numeric( $args['radius_m'] ) ? (float) $args['radius_m'] : self::DEF_RADIUS_M;
		$rows   = $pts ? self::rows_on( $date, $pts, max( 1.0, min( self::MAX_RADIUS_M, $radius ) ) ) : array();
		if ( null === $rows ) {
			return $no( __( 'The schedule could not be read just now.', 'zorderz' ) );
		}
		$uid    = (int) ( $args['user_id'] ?? 0 );
		$kiosk  = ! empty( $args['is_kiosk'] );
		$admin  = ! $kiosk && 'admin' === (string) ( $args['tier'] ?? '' );
		$own    = ZJOB_Photo_Match::house_key( substr( (string) ( $args['address'] ?? '' ), 0, 255 ) );
		$houses = array();
		foreach ( $rows as $r ) {
			if ( self::hidden( $uid, $r ) ) {
				continue;
			}
			$h = self::shaped( $r, ! $kiosk && ( $admin || ( $uid > 0 && ZJOB_Scope::can_see( $uid, $r ) ) ) );
			if ( '' !== $own ) {
				$h['is_address'] = ZJOB_Photo_Match::house_key( (string) $r['customer_address'] ) === $own;
			}
			$houses[] = $h;
		}
		return array( 'success' => true, 'date' => $date, 'houses' => $houses, 'count' => count( $houses ), 'verb' => self::VERB );
	}

	/** The same answer for a receipt being made by the signed-in person. Throws when it could not be read. */
	public static function same_day_houses( $houses, $q = array() ) {
		$houses = is_array( $houses ) ? $houses : array();
		$q      = is_array( $q ) ? $q : array();
		$pts    = self::points( array( array( $q['lat'] ?? null, $q['lng'] ?? null ) ) );
		if ( ! $pts || ! preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', (string) ( $q['date'] ?? '' ) ) ) {
			return $houses;
		}
		$rows = self::rows_on( (string) $q['date'], $pts, max( 1.0, min( self::MAX_RADIUS_M, (float) ( $q['radius_m'] ?? self::DEF_RADIUS_M ) ) ) );
		if ( null === $rows ) {
			throw new \RuntimeException( 'jobs near a photo could not be read' );
		}
		$uid = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		foreach ( $rows as $r ) {
			if ( ! self::hidden( $uid, $r ) ) {
				$houses[] = self::shaped( $r, $uid > 0 && ZJOB_Scope::can_see( $uid, $r ) );
			}
		}
		return $houses;
	}

	/** Is this job a test nobody else is to hear of? */
	private static function hidden( int $uid, array $job ): bool {
		return class_exists( 'Zjob_Project_PV_Test' ) && method_exists( 'Zjob_Project_PV_Test', 'hides_job' ) && Zjob_Project_PV_Test::hides_job( $uid, $job );
	}

	private static function shaped( array $r, bool $street ): array {
		$addr = $street ? trim( (string) ( $r['customer_address'] ?? '' ) ) : '';
		$line = self::street_line( $addr );
		return array(
			'key'       => 'job:' . (int) $r['id'],
			'lat'       => round( (float) $r['job_lat'], 7 ),
			'lng'       => round( (float) $r['job_lng'], 7 ),
			'precision' => '' !== (string) $r['precision'] ? (string) $r['precision'] : 'unknown',
			'source'    => 'jobs',
			'label'     => '' !== $line ? $line : __( 'Another job', 'zorderz' ),
			'address'   => $addr,
		);
	}

	/**
	 * The jobs with work on a day within $radius_m of a point, each with job_lat, job_lng and precision. Cancelled and
	 * cleared test jobs are left out, and a job whose address has no point yet cannot be placed. Null when it could not
	 * be read, or there are too many to answer completely.
	 */
	public static function rows_on( string $date, array $pts, float $radius_m = self::DEF_RADIUS_M ): ?array {
		global $wpdb;
		if ( ! $pts ) {
			return array();
		}
		$site = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
		$utc  = new DateTimeZone( 'UTC' );
		try {
			$d0 = ( new DateTimeImmutable( $date . ' 00:00:00', $site ) )->setTimezone( $utc );
		} catch ( \Throwable $e ) {
			return null;
		}
		$from = $d0->modify( '-36 hours' )->format( 'Y-m-d H:i:s' ); // wide enough for any time zone; the day itself is checked below
		$to   = $d0->modify( '+60 hours' )->format( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table; every value is a placeholder.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, status, created_by, assigned_user_id, sp_code, estimate_id, customer_name, customer_address, scheduled_start_utc, scheduled_tz, worker_done_at FROM ' . ZJOB_DB::table() . " WHERE status <> 'cancelled' AND ( scheduled_start_utc BETWEEN %s AND %s OR worker_done_at BETWEEN %s AND %s ) ORDER BY id DESC LIMIT %d", $from, $to, $from, $to, self::MAX_ROWS + 1 ), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error || count( $rows ) > self::MAX_ROWS ) {
			return null;
		}
		$gone = self::cleared();
		$rows = array_filter( $rows, static function ( $r ) use ( $gone, $date, $site ) {
			return ! isset( $gone[ (int) $r['id'] ] )
				&& ( self::local_day( (string) $r['scheduled_start_utc'], (string) $r['scheduled_tz'], $site ) === $date || self::local_day( (string) $r['worker_done_at'], '', $site ) === $date );
		} );
		$at   = ZJOB_Project_Locate::points_for( array_column( $rows, 'customer_address' ) );
		$out  = array();
		foreach ( $rows as $r ) {
			$p = $at[ trim( (string) $r['customer_address'] ) ] ?? null;
			if ( $p && self::near_any( $p['lat'], $p['lng'], $pts, $radius_m ) ) {
				$out[] = $r + array( 'job_lat' => $p['lat'], 'job_lng' => $p['lng'], 'precision' => $p['precision'] );
			}
		}
		return $out;
	}

	private static function cleared(): array {
		return class_exists( 'ZJOB_Handoff' ) ? array_flip( array_map( 'intval', (array) ZJOB_Handoff::cleared_ids() ) ) : array();
	}

	/** The day a moment fell on where it happened, '' for none. PURE. */
	public static function local_day( string $utc, string $tz, DateTimeZone $fallback ): string {
		if ( '' === $utc || 0 === strpos( $utc, '0000' ) ) {
			return '';
		}
		$zone = $fallback;
		try {
			$zone = '' !== $tz ? new DateTimeZone( $tz ) : $fallback;
		} catch ( \Throwable $e ) {
			$zone = $fallback;
		}
		try {
			return ( new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) ) )->setTimezone( $zone )->format( 'Y-m-d' );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/* ── Houses ──────────────────────────────────────────────────────────────────────────────────────────── */

	/** The first line of an address: "12 Oak St". PURE. */
	public static function street_line( string $address ): string {
		return trim( (string) ( preg_split( '/[,\n]/', trim( $address ) )[0] ?? '' ) );
	}

	public static function same_m(): float {
		return ZJOB_Project_Photos::radius_m();
	}

	/** The vaguest fix that still says where somebody stood, in metres. */
	public static function usable_acc(): float {
		return ZJOB_Repair_Log::usable_acc();
	}

	public static function dist_m( float $a_lat, float $a_lng, float $b_lat, float $b_lng ): float {
		return ZJOB_Project_Locate::dist_m( $a_lat, $a_lng, $b_lat, $b_lng );
	}

	/** The accuracy a photo's data states, in metres, or null. PURE. */
	public static function accuracy_of( string $meta_json ): ?float {
		$m = json_decode( $meta_json, true );
		$a = is_array( $m ) ? ( $m['gps_accuracy'] ?? null ) : null;
		return is_numeric( $a ) && (float) $a >= 0 ? (float) $a : null;
	}

	/**
	 * Where a person's OWN photos were taken: { id, lat, lng, acc }[], those with no point left out. Somebody else's id
	 * is simply not theirs. With $from and $to, only photos of that stretch (wall clock). Null when unread.
	 */
	public static function own_photo_points( int $uid, array $media_ids, string $from = '', string $to = '' ): ?array {
		global $wpdb;
		$ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', $media_ids ), static function ( $i ) {
			return $i > 0;
		} ) ) ), 0, self::MAX_MEDIA );
		if ( $uid <= 0 || ! $ids ) {
			return array();
		}
		$when = '' !== $from && '' !== $to ? $wpdb->prepare( ' AND COALESCE( captured_at, created_at ) >= %s AND COALESCE( captured_at, created_at ) < %s', $from, $to ) : '';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- a fixed table name, whole numbers, and a clause prepared above.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, gps_lat, gps_lng, meta_json, media_type, filename, file_url FROM {$wpdb->prefix}zdz_user_media WHERE id IN (" . implode( ',', $ids ) . ") AND media_type = 'photo' AND user_id = %d", $uid ) . $when, ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $r ) {
			if ( ZJOB_Project_Locate::is_point( $r['gps_lat'], $r['gps_lng'] ) && ! ZJOB_Project_Photos::is_document( $r ) ) {
				$out[] = array( 'id' => (int) $r['id'], 'lat' => (float) $r['gps_lat'], 'lng' => (float) $r['gps_lng'], 'acc' => self::accuracy_of( (string) $r['meta_json'] ) );
			}
		}
		return $out;
	}

	/** The sharpest of some points, or null when there is none. PURE. */
	public static function best_fix( array $pts ): ?array {
		$best = null;
		foreach ( $pts as $p ) {
			if ( null !== $p['acc'] && ( null === $best || $p['acc'] < $best['acc'] ) ) {
				$best = $p;
			}
		}
		return $best ?? ( $pts[0] ?? null );
	}

	/** How good a fix is: 'none', 'unknown', 'good' or 'vague'. */
	public static function fix_word( ?array $fix ): string {
		if ( ! $fix ) {
			return 'none';
		}
		return null === $fix['acc'] ? 'unknown' : ( $fix['acc'] <= self::usable_acc() ? 'good' : 'vague' );
	}

	/**
	 * Is one of these points at this house? The best answer any gives: { verdict: match | nearby | too_vague |
	 * elsewhere, distance_m, acc, id }. A point whose accuracy is known and usable comes before one whose is not.
	 */
	public static function verdict_for( array $house, array $pts ): array {
		$rank = array( 'match' => 0, 'nearby' => 1, 'too_vague' => 2, 'elsewhere' => 3 );
		$ok   = self::usable_acc();
		$sort = static function ( array $c ) use ( $rank, $ok ): array {
			return array( $rank[ $c['verdict'] ], null !== $c['acc'] && $c['acc'] <= $ok ? 0 : 1, $c['distance_m'] );
		};
		$best = null;
		foreach ( (array) ( $house['points'] ?? array() ) as $hp ) {
			foreach ( $pts as $p ) {
				$v = ZDZ_Geocoder::same_property( $p['lat'], $p['lng'], (float) $hp[0], (float) $hp[1], $p['acc'] );
				$c = array( 'verdict' => (string) $v['verdict'], 'distance_m' => (float) $v['distance_m'], 'acc' => $p['acc'], 'id' => (int) ( $p['id'] ?? 0 ) );
				if ( null === $best || $sort( $c ) < $sort( $best ) ) {
					$best = $c;
				}
			}
		}
		return $best ?? array( 'verdict' => 'elsewhere', 'distance_m' => 0.0, 'acc' => null, 'id' => 0 );
	}

	/**
	 * Every house near these points that a Project or a job is at: [ street key => { addr_key, address, points, projects:
	 * [ project id => index row ], jobs: [ job id => row ] } ]. For the server's own use: it says nothing about who may
	 * see any of them. Test Projects, cancelled and cleared jobs are left out. Null when it could not be read.
	 *
	 * @param array $pts { lat, lng }[] as own_photo_points() gives them
	 */
	public static function houses_worked_at( array $pts, float $radius_m = self::HOUSE_NEAR_M ): ?array {
		global $wpdb;
		$at = self::points( $pts );
		if ( ! $at ) {
			return array();
		}
		$lats            = array_column( $at, 0 );
		$lngs            = array_column( $at, 1 );
		$far             = max( abs( min( $lats ) ), abs( max( $lats ) ) );
		list( $dy, $dx ) = ZJOB_Project_Locate::reach( $far, $radius_m );
		$box             = array( min( $lats ) - $dy, max( $lats ) + $dy, min( $lngs ) - $dx, max( $lngs ) + $dx );
		$houses          = array();
		$add             = static function ( string $address, float $lat, float $lng, ?array $project, ?array $job ) use ( &$houses ): void {
			$key = ZJOB_Repair_Log::addr_key( $address );
			if ( '' === $key ) {
				return;
			}
			$houses[ $key ]             = $houses[ $key ] ?? array( 'addr_key' => $key, 'address' => $address, 'points' => array(), 'projects' => array(), 'jobs' => array() );
			$houses[ $key ]['points'][] = array( $lat, $lng );
			if ( $project ) {
				$houses[ $key ]['projects'][ $project['project_id'] ] = $project;
			}
			if ( $job ) {
				$houses[ $key ]['jobs'][ (int) $job['id'] ] = $job;
			}
		};
		$rows = ZJOB_Project_Locate::in_box( ...$box );
		if ( null === $rows ) {
			return null;
		}
		foreach ( $rows as $r ) {
			if ( self::near_any( $r['lat'], $r['lng'], $at, $radius_m ) ) {
				$add( $r['address'], $r['lat'], $r['lng'], $r, null );
			}
		}
		$jobs = self::jobs_in( $box );
		if ( null === $jobs ) {
			return null;
		}
		$gone = self::cleared();
		$jobs = array_filter( $jobs, static function ( $j ) use ( $gone, $at, $radius_m ) {
			return ! isset( $gone[ (int) $j['id'] ] ) && self::near_any( $j['job_lat'], $j['job_lng'], $at, $radius_m );
		} );
		$of   = Zjob_Project::of_jobs( array_column( $jobs, 'id' ) );
		$ps   = null === $of ? null : ZJOB_Project_Locate::rows( array_filter( $of, 'strlen' ) );
		if ( null === $ps ) {
			return null;
		}
		foreach ( $jobs as $j ) {
			$p = $ps[ $of[ (int) $j['id'] ] ?? '' ] ?? null;
			if ( $p ? $p['is_test'] : ZJOB_Project_Locate::is_test( (string) ( $of[ (int) $j['id'] ] ?? '' ), (string) $j['customer_name'] ) ) {
				continue;
			}
			$add( (string) $j['customer_address'], $j['job_lat'], $j['job_lng'], $p, $j );
		}
		return $houses;
	}

	/**
	 * The jobs whose address has a kept point in a box, each with job_lat and job_lng. A job keeps no point of its own, so
	 * the kept places in the box are read first, then the jobs with those house numbers, then the two are matched whole.
	 */
	private static function jobs_in( array $box ): ?array {
		global $wpdb;
		if ( ! class_exists( 'ZDZ_Geocoder' ) || ! method_exists( 'ZDZ_Geocoder', 'table' ) || (int) get_option( ZDZ_Geocoder::SCHEMA_OPTION, 0 ) < ZDZ_Geocoder::SCHEMA_VERSION ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the geocoder's own table; every value is a placeholder.
		$places = $wpdb->get_results( $wpdb->prepare( 'SELECT addr_hash, address_norm, lat, lng FROM `' . ZDZ_Geocoder::table() . "` WHERE status = 'ok' AND lat BETWEEN %f AND %f AND lng BETWEEN %f AND %f LIMIT %d", array_merge( $box, array( self::MAX_ROWS + 1 ) ) ), ARRAY_A );
		if ( ! is_array( $places ) || '' !== (string) $wpdb->last_error || count( $places ) > self::MAX_ROWS ) {
			return null;
		}
		$at   = array();
		$nums = array();
		foreach ( $places as $p ) {
			$n = ZJOB_Project_Locate::house_num( (string) $p['address_norm'] );
			if ( $n > 0 ) {
				$at[ (string) $p['addr_hash'] ] = array( (float) $p['lat'], (float) $p['lng'] );
				$nums[ $n ]                     = true;
			}
		}
		$out = array();
		foreach ( array_chunk( array_keys( $nums ), 40 ) as $part ) {
			$like = array_map( static function ( $n ) use ( $wpdb ) {
				return $wpdb->esc_like( (string) $n ) . '%';
			}, $part );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the app's own table; one %s per number.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, status, created_by, assigned_user_id, sp_code, estimate_id, customer_name, customer_address FROM ' . ZJOB_DB::table() . " WHERE status <> 'cancelled' AND ( " . implode( ' OR ', array_fill( 0, count( $like ), 'customer_address LIKE %s' ) ) . ' ) ORDER BY id DESC LIMIT %d', array_merge( $like, array( self::MAX_ROWS + 1 ) ) ), ARRAY_A );
			if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error || count( $rows ) > self::MAX_ROWS ) {
				return null;
			}
			foreach ( $rows as $r ) {
				$p = $at[ ZDZ_Geocoder::hash( trim( (string) $r['customer_address'] ) ) ] ?? null;
				if ( $p ) {
					$out[ (int) $r['id'] ] = $r + array( 'job_lat' => $p[0], 'job_lng' => $p[1] );
				}
			}
		}
		return array_values( $out );
	}
}
