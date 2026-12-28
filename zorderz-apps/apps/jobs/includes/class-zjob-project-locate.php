<?php
/**
 * ZJOB_Project_Locate — where each Project is, so its photos, notes and visits can find it.
 *
 * A Project has no address of its own: its jobs and its estimate say where it is (Zjob_Project::customer_facts()), and
 * the platform's address cache (ZDZ_Geocoder) says where that address is on the map. This class puts the two together:
 *
 *   points_for()   the kept points of some addresses, in one read. Never a network call. agreed_points() gives only those
 *                  whose match agrees with the address as written, and says when it could not look.
 *   the index      {prefix}zjob_project_places, one row per Project: its address, house number, point, home and when it
 *                  began. It is worked out from the jobs and the estimate, never the truth itself, and serves only the
 *                  questions that start from a place ("which Projects are near this point?", "which have this house
 *                  number?", "which share this home?"). Wiping it loses nothing: the hourly pass fills it again. A search
 *                  by words reads the Projects without a row from themselves (ZJOB_Unlisted), so none is missed until then.
 *
 * TWO WAYS AN ADDRESS GETS ITS POINT, BOTH BOUNDED:
 *   1. The hourly pass. Every address's point is looked for in the cache first (free). One the geocoder failed on waits
 *      out the geocoder's own back-off, and one asked here waits a day, so a few bad addresses never use up every pass.
 *      At most MAX_CALLS lookups a pass, and STOP_AFTER misses in a row end it: the service itself may be down.
 *   2. "Find this address now" on a Project (ajax_locate()): a person asked, so one lookup is made while they wait. Only
 *      for someone who may see that Project, and limited per person and for the whole site.
 *
 * A point is for the server's own sums (a distance, a search). It leaves the server only as a map link to an address the
 * person can already read (ZJOB_Map_Point).
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zjob-unlisted.php';

class ZJOB_Project_Locate {

	const OPT_READY  = 'zjob_project_places_ready';
	const HOOK       = 'zjob_project_locate_sweep';
	const BATCH      = 200;   // Projects whose row is worked out again in one pass
	const SCAN       = 2000;  // Projects without a point looked up in the cache in one pass
	const MAX_CALLS  = 10;    // address lookups in one pass
	const STOP_AFTER = 3;     // misses in a row that end a pass
	const ASK_AGAIN  = 86400; // seconds before the pass asks about the same address again
	const MAX_NEAR   = 400;   // Projects near a point read at once
	const RATE_KEY   = 'zjob_locate_rl_';
	const RATE_GAP   = 10;    // seconds between one person's presses
	const RATE_HOUR  = 30;    // presses per person per hour
	const SITE_KEY   = 'zjob_locate_site';
	const SITE_MIN   = 20;    // presses per minute across the whole site

	/** @var bool|null */
	private static $ready = null;

	/** @var int misses in a row in this pass */
	private static $misses = 0;

	public static function init(): void {
		add_action( 'wp_ajax_zjob_project_locate', array( __CLASS__, 'ajax_locate' ) );
		// No _nopriv variant.
		add_action( 'zjob_handoff_created', array( __CLASS__, 'on_job_changed' ), 20, 1 );
		add_action( 'zjob_job_audited', array( __CLASS__, 'on_job_changed' ), 20, 1 );
		add_action( 'zest_estimate_saved', array( __CLASS__, 'on_estimate_saved' ), 20, 1 );
		add_action( self::HOOK, array( __CLASS__, 'sweep' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	/** Keep the hourly pass scheduled. */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 600, 'hourly', self::HOOK );
		}
	}

	/* ── The index's table ───────────────────────────────────────────────────────────────────────────────── */

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zjob_project_places';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta( "CREATE TABLE {$t} (
			project_id CHAR(26) NOT NULL DEFAULT '',
			address VARCHAR(255) NOT NULL DEFAULT '',
			house_num INT(10) UNSIGNED NOT NULL DEFAULT 0,
			lat DECIMAL(10,7) NULL DEFAULT NULL,
			lng DECIMAL(10,7) NULL DEFAULT NULL,
			precision_level VARCHAR(24) NOT NULL DEFAULT '',
			customer_name VARCHAR(191) NOT NULL DEFAULT '',
			home_key VARCHAR(40) NOT NULL DEFAULT '',
			is_test TINYINT(1) NOT NULL DEFAULT 0,
			begun_at DATETIME NULL DEFAULT NULL,
			asked_at DATETIME NULL DEFAULT NULL,
			seen_at DATETIME NULL DEFAULT NULL,
			PRIMARY KEY  (project_id),
			KEY at_point (lat, lng),
			KEY house_num (house_num),
			KEY home_key (home_key),
			KEY seen_at (seen_at)
		) " . $wpdb->get_charset_collate() . ';' );
		$ok = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t;
		update_option( self::OPT_READY, $ok ? 1 : 0, true );
		self::$ready = null;
	}

	public static function ready(): bool {
		if ( null === self::$ready ) {
			self::$ready = 1 === (int) get_option( self::OPT_READY, 0 );
		}
		return self::$ready;
	}

	public static function flush_memo(): void {
		self::$ready  = null;
		self::$misses = 0;
		ZJOB_Unlisted::flush_memo();
	}

	/* ── Points ──────────────────────────────────────────────────────────────────────────────────────────── */

	/** Can this site look an address up at all? */
	public static function available(): bool {
		return class_exists( 'ZDZ_Geocoder' ) && method_exists( 'ZDZ_Geocoder', 'lookup' ) && method_exists( 'ZDZ_Geocoder', 'resolve' );
	}

	/** Is this a point on the map (and not the 0, 0 an empty answer turns into)? PURE. */
	public static function is_point( $lat, $lng ): bool {
		return is_numeric( $lat ) && is_numeric( $lng ) && is_finite( (float) $lat ) && is_finite( (float) $lng )
			&& abs( (float) $lat ) <= 90 && abs( (float) $lng ) <= 180 && ! ( 0.0 === (float) $lat && 0.0 === (float) $lng );
	}

	/**
	 * The kept point of each address, in one read of the address cache: [ address => { lat, lng, precision, matched,
	 * provider } ]. An address with none is left out. Cache only, and no hit is counted.
	 *
	 * @param string[] $addresses
	 */
	public static function points_for( array $addresses ): array {
		global $wpdb;
		if ( ! class_exists( 'ZDZ_Geocoder' ) || ! method_exists( 'ZDZ_Geocoder', 'lookup' ) ) {
			return array();
		}
		$want = array();
		foreach ( $addresses as $a ) {
			$a = trim( (string) $a );
			if ( '' !== $a ) {
				$want[ $a ] = true;
			}
		}
		$want = array_keys( $want );
		$out  = array();
		if ( ! self::cache_table() ) {
			foreach ( array_slice( $want, 0, 25 ) as $a ) { // an older cache: asked one address at a time
				$p = ZDZ_Geocoder::lookup( (string) $a );
				if ( is_array( $p ) && self::is_point( $p['lat'] ?? null, $p['lng'] ?? null ) ) {
					$out[ $a ] = array( 'lat' => (float) $p['lat'], 'lng' => (float) $p['lng'], 'precision' => (string) ( $p['precision'] ?? '' ), 'matched' => (string) ( $p['matched'] ?? '' ), 'provider' => (string) ( $p['provider'] ?? '' ) );
				}
			}
			return $out;
		}
		$by_hash = array();
		foreach ( $want as $a ) {
			$by_hash[ ZDZ_Geocoder::hash( (string) $a ) ][] = (string) $a;
		}
		foreach ( array_chunk( array_keys( $by_hash ), 200 ) as $part ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the geocoder's own table; one %s per hash.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT addr_hash, lat, lng, precision_level, matched_address, provider FROM `' . ZDZ_Geocoder::table() . "` WHERE status = 'ok' AND lat IS NOT NULL AND lng IS NOT NULL AND addr_hash IN (" . implode( ',', array_fill( 0, count( $part ), '%s' ) ) . ')', array_map( 'strval', $part ) ), ARRAY_A );
			foreach ( (array) $rows as $r ) {
				if ( ! self::is_point( $r['lat'] ?? null, $r['lng'] ?? null ) ) {
					continue;
				}
				foreach ( $by_hash[ (string) $r['addr_hash'] ] ?? array() as $a ) {
					$out[ $a ] = array( 'lat' => (float) $r['lat'], 'lng' => (float) $r['lng'], 'precision' => (string) ( $r['precision_level'] ?? '' ), 'matched' => (string) ( $r['matched_address'] ?? '' ), 'provider' => (string) ( $r['provider'] ?? '' ) );
				}
			}
		}
		return $out;
	}

	/**
	 * The kept points of some addresses whose match agrees with the address as written (ZDZ_Orchestrator::point_agrees()),
	 * as points_for() gives them. Null when they could not be read, or when nothing here can check a match: "could not
	 * look" is never "nowhere". Kept points only, never a lookup.
	 *
	 * @param string[] $addresses
	 */
	public static function agreed_points( array $addresses ): ?array {
		global $wpdb;
		if ( ! self::available() || ! self::cache_table() || ! is_callable( array( 'ZDZ_Orchestrator', 'point_agrees' ) ) ) {
			return null;
		}
		$out  = array();
		$want = array_values( array_unique( array_filter( array_map( 'trim', array_map( 'strval', $addresses ) ), 'strlen' ) ) );
		foreach ( array_chunk( $want, 200 ) as $part ) { // one read each, so its error is still there to see
			$found = self::points_for( $part );
			if ( '' !== (string) ( $wpdb->last_error ?? '' ) ) {
				return null;
			}
			foreach ( $found as $a => $p ) {
				if ( ZDZ_Orchestrator::point_agrees( (string) $a, $p['matched'] ) ) {
					$out[ $a ] = $p;
				}
			}
		}
		return $out;
	}

	/** Is the geocoder's own table there (its migration stamped)? */
	private static function cache_table(): bool {
		return method_exists( 'ZDZ_Geocoder', 'hash' ) && method_exists( 'ZDZ_Geocoder', 'table' )
			&& defined( 'ZDZ_Geocoder::SCHEMA_OPTION' ) && defined( 'ZDZ_Geocoder::SCHEMA_VERSION' )
			&& (int) get_option( ZDZ_Geocoder::SCHEMA_OPTION, 0 ) >= (int) ZDZ_Geocoder::SCHEMA_VERSION;
	}

	/** The point of one job's own address: { lat, lng, precision }, or null when it has none kept. */
	public static function job_point( array $job ): ?array {
		$a   = trim( (string) ( $job['customer_address'] ?? '' ) );
		$all = '' === $a ? array() : self::points_for( array( $a ) );
		return isset( $all[ $a ] ) ? array( 'lat' => $all[ $a ]['lat'], 'lng' => $all[ $a ]['lng'], 'precision' => $all[ $a ]['precision'] ) : null;
	}

	/**
	 * Every kept point of a Project: its own address's and those of its jobs, each once. Null when its jobs could not be
	 * read (never "it has none").
	 *
	 * @return array<int,array{lat:float,lng:float}>|null
	 */
	public static function points_of( string $pid, string $address = '' ): ?array {
		global $wpdb;
		$addr = array( trim( $address ) );
		$wpdb->last_error = '';
		foreach ( Zjob_Project::jobs_for( $pid ) as $j ) {
			$addr[] = trim( (string) ( $j['customer_address'] ?? '' ) );
		}
		if ( '' !== (string) $wpdb->last_error ) {
			return null;
		}
		$out = array();
		foreach ( self::points_for( array_filter( $addr, 'strlen' ) ) as $p ) {
			$out[ $p['lat'] . ',' . $p['lng'] ] = array( 'lat' => $p['lat'], 'lng' => $p['lng'] );
		}
		return array_values( $out );
	}

	/** Metres between two points. */
	public static function dist_m( float $a_lat, float $a_lng, float $b_lat, float $b_lng ): float {
		if ( class_exists( 'ZDZ_Geocoder' ) && method_exists( 'ZDZ_Geocoder', 'distance_m' ) ) {
			return (float) ZDZ_Geocoder::distance_m( $a_lat, $a_lng, $b_lat, $b_lng );
		}
		$dp = deg2rad( $b_lat - $a_lat );
		$dl = deg2rad( $b_lng - $a_lng );
		$a  = sin( $dp / 2 ) ** 2 + cos( deg2rad( $a_lat ) ) * cos( deg2rad( $b_lat ) ) * sin( $dl / 2 ) ** 2;
		return 6371000.0 * 2 * atan2( sqrt( $a ), sqrt( 1 - $a ) );
	}

	/** Degrees of latitude and longitude that reach at least $metres from a point: [ dlat, dlng ]. PURE. */
	public static function reach( float $lat, float $metres ): array {
		$d = max( 0.0, $metres ) / 111320.0;
		return array( $d, $d / max( 0.01, cos( deg2rad( $lat ) ) ) );
	}

	/** The house number an address begins with, 0 for none. PURE. */
	public static function house_num( string $address ): int {
		return preg_match( '/^\s*(\d{1,9})(?!\d)/', $address, $m ) ? (int) $m[1] : 0;
	}

	/* ── The index ───────────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * Where one Project is: { address, house_num, lat, lng, precision, name, home_key, is_test, begun_at }, lat and lng
	 * null when its address has no point yet. Worked out from its jobs and estimate each time, and kept in the index.
	 */
	public static function place( string $pid ): array {
		$empty = array( 'address' => '', 'house_num' => 0, 'lat' => null, 'lng' => null, 'precision' => '', 'name' => '', 'home_key' => '', 'is_test' => false, 'begun_at' => '' );
		$row   = self::refresh( $pid );
		return $row ? $row : $empty;
	}

	/** Work a Project's row out again and keep it. Null when there is no such Project (its row is dropped). */
	public static function refresh( string $pid ): ?array {
		global $wpdb;
		ZJOB_Unlisted::forget( $pid );
		$item = class_exists( 'Zjob_Project' ) ? Zjob_Project::get_raw( $pid ) : null;
		if ( ! $item ) {
			if ( self::ready() && self::is_id( $pid ) && '' === (string) $wpdb->last_error ) {
				$wpdb->delete( self::table(), array( 'project_id' => $pid ), array( '%s' ) );
			}
			return null;
		}
		$jobs  = Zjob_Project::jobs_for( $pid );
		$facts = Zjob_Project::customer_facts( $pid );
		$pts   = self::points_for( array( $facts['address'] ) );
		$pt    = $pts[ $facts['address'] ] ?? null;
		$begun = array( (string) ( $item['created_at'] ?? '' ), Zjob_Project::estimate_date( $pid ) );
		foreach ( $jobs as $j ) {
			$begun[] = (string) ( $j['created_at'] ?? '' );
		}
		$begun = array_filter( $begun, static function ( $d ) {
			return strlen( $d ) >= 10 && 0 !== strpos( $d, '0000' );
		} );
		$home  = class_exists( 'ZJOB_Project_Homes' ) ? ZJOB_Project_Homes::home_key( ZJOB_Project_Homes::client_of( $pid, $jobs ), $facts['address'] ) : '';
		$out   = array(
			'address'   => $facts['address'],
			'house_num' => self::house_num( $facts['address'] ),
			'lat'       => $pt ? (float) $pt['lat'] : null,
			'lng'       => $pt ? (float) $pt['lng'] : null,
			'precision' => $pt ? (string) $pt['precision'] : '',
			'name'      => $facts['name'],
			'home_key'  => $home,
			'is_test'   => self::is_test( $pid, $facts['name'] ),
			'begun_at'  => $begun ? min( $begun ) : '',
		);
		if ( self::ready() ) {
			$row = array(
				'address'         => self::cut( $out['address'], 255 ),
				'house_num'       => min( 4294967295, $out['house_num'] ),
				'lat'             => $out['lat'],
				'lng'             => $out['lng'],
				'precision_level' => self::cut( $out['precision'], 24 ),
				'customer_name'   => self::cut( $out['name'], 191 ),
				'home_key'        => $home,
				'is_test'         => $out['is_test'] ? 1 : 0,
				'begun_at'        => '' !== $out['begun_at'] ? $out['begun_at'] : null,
				'seen_at'         => gmdate( 'Y-m-d H:i:s' ),
			);
			// An update first, so the time the address was last asked about stays; a row that is not there yet is added.
			$has = $wpdb->get_var( $wpdb->prepare( 'SELECT project_id FROM `' . self::table() . '` WHERE project_id = %s', $pid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the class's own table.
			if ( (string) $has === $pid ) {
				$wpdb->update( self::table(), $row, array( 'project_id' => $pid ) );
			} else {
				$wpdb->insert( self::table(), array( 'project_id' => $pid ) + $row );
			}
		}
		return $out;
	}

	/** Is this Project only a test (an account's in Privacy View, said to be one by an administrator, or named so)? Nothing outside it is ever matched to one. */
	public static function is_test( string $pid, string $name ): bool {
		if ( class_exists( 'Zjob_Project_PV_Test' ) && method_exists( 'Zjob_Project_PV_Test', 'of' ) ) {
			try {
				if ( Zjob_Project_PV_Test::of( $pid ) || ( method_exists( 'Zjob_Project_PV_Test', 'marked_for' ) && Zjob_Project_PV_Test::marked_for( $pid ) ) ) {
					return true;
				}
			} catch ( \Throwable $e ) {
				return true;
			}
		}
		$said = class_exists( 'ZJOB_Project_Marks' ) && method_exists( 'ZJOB_Project_Marks', 'test_mark' ) ? ZJOB_Project_Marks::test_mark( $pid ) : '';
		if ( '' !== $said ) {
			return 'test' === $said; // an administrator knows better than the name does
		}
		return '' !== $name && class_exists( 'ZJOB_Jobs' ) && method_exists( 'ZJOB_Jobs', 'is_test_name' ) && ZJOB_Jobs::is_test_name( $name );
	}

	private static function cut( string $s, int $n ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $n ) : substr( $s, 0, $n );
	}

	/** Does this look like a Project id (a 26-character text id)? PURE. */
	public static function is_id( string $pid ): bool {
		return 1 === preg_match( '/\A[A-Za-z0-9_-]{1,64}\z/', $pid );
	}

	/**
	 * The Projects at or near a point, nearest first, each with its `distance_m`; test Projects never. Null when the
	 * index could not be read. It says where they are, never who may open one: ask that of each.
	 *
	 * @return array<int,array>|null
	 */
	public static function near( float $lat, float $lng, float $radius_m, int $limit = self::MAX_NEAR ): ?array {
		global $wpdb;
		if ( ! self::is_point( $lat, $lng ) ) {
			return array();
		}
		list( $dy, $dx ) = self::reach( $lat, $radius_m );
		$rows = self::read( 'lat BETWEEN %f AND %f AND lng BETWEEN %f AND %f ORDER BY ABS( lat - %f ) + ABS( lng - %f ) * %f LIMIT %d',
			array( $lat - $dy, $lat + $dy, $lng - $dx, $lng + $dx, $lat, $lng, max( 0.01, cos( deg2rad( $lat ) ) ), max( 1, min( self::MAX_NEAR, $limit ) ) ) );
		if ( null === $rows ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $r ) {
			$r['distance_m'] = self::dist_m( $lat, $lng, (float) $r['lat'], (float) $r['lng'] );
			if ( $r['distance_m'] <= $radius_m ) {
				$out[] = $r;
			}
		}
		usort( $out, static function ( $a, $b ) {
			return $a['distance_m'] <=> $b['distance_m'];
		} );
		return $out;
	}

	/** The Projects whose point is in a box (south, north, west, east); test Projects never. Null when unread. */
	public static function in_box( float $south, float $north, float $west, float $east ): ?array {
		return self::read( 'lat BETWEEN %f AND %f AND lng BETWEEN %f AND %f ORDER BY project_id ASC LIMIT 1000', array( $south, $north, $west, $east ) );
	}

	/** The Projects whose address begins with this house number (test Projects never). Null when unread. */
	public static function by_number( int $house_num ): ?array {
		return $house_num > 0 ? self::read( 'house_num = %d ORDER BY project_id ASC LIMIT 1000', array( $house_num ) ) : array();
	}

	/** The Projects of one home (home_key), its own estimates' and no one else's. Null when unread. */
	public static function of_home( string $home_key, int $limit = 200 ): ?array {
		return '' !== $home_key ? self::read( 'home_key = %s ORDER BY project_id ASC LIMIT %d', array( $home_key, max( 1, min( 500, $limit ) ) ), true ) : array();
	}

	/**
	 * The Projects some typed words may mean: part of the customer's name or the address, or the Project's code, those
	 * without a row yet among them. The newest first. It says nothing about who may open one: ask that of each; and
	 * whether every Project was looked at: complete(). @return string[]
	 */
	public static function search( string $words, int $limit = 40 ): array {
		global $wpdb;
		if ( '' === trim( $words ) || ! self::ready() ) {
			return array();
		}
		$like = self::like_typed( $words );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own tables; every value is a placeholder.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT p.project_id, p.begun_at FROM `' . self::table() . '` p JOIN ' . Zdz_Flow_DB::work_items() . ' wi ON wi.id = p.project_id WHERE p.customer_name LIKE %s OR p.address LIKE %s OR wi.human_code LIKE %s ORDER BY p.begun_at DESC LIMIT %d', $like, $like, $like, max( 1, min( 200, $limit ) ) ), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			return array();
		}
		$at = array_column( $rows, 'begun_at', 'project_id' );
		$at = array_map( 'strval', $at + array_column( (array) self::unlisted( array( array( '( customer_name LIKE %s OR address LIKE %s OR human_code LIKE %s )', array( $like, $like, $like ) ) ), true ), 'begun_at', 'project_id' ) );
		arsort( $at );
		return array_map( 'strval', array_keys( array_slice( $at, 0, max( 1, min( 200, $limit ) ), true ) ) );
	}

	/**
	 * The LIKE for what a person typed. An apostrophe finds any other: a phone's keyboard writes the curly one, and O'Brien typed
	 * there found nobody.
	 */
	public static function like_typed( string $words ): string {
		global $wpdb;
		$like = $wpdb->esc_like( trim( $words ) );
		$any  = preg_replace( "/['`\x{00B4}\x{2018}\x{2019}\x{02BC}]/u", '_', $like );
		return '%' . ( is_string( $any ) ? $any : $like ) . '%';   // null: not UTF-8, so as typed
	}

	/**
	 * Does a search by words reach every Project: those with a row here, and those without, read from themselves? No while
	 * there are more without one than one look reads, or when they could not be read: then "none" was not found out.
	 */
	public static function complete(): bool {
		$new = ZJOB_Unlisted::in( self::table() );
		return null !== $new && $new['all'];
	}

	/**
	 * The Projects without a row yet for which one of some conditions holds: [ project id => row, as alike() gives it ].
	 * Null when they could not be read.
	 *
	 * @param array<int,array{0:string,1:string[]}> $any alike()'s: "<column> LIKE %s", or several of them with OR between
	 */
	private static function unlisted( array $any, bool $tests = false ): ?array {
		$new = ZJOB_Unlisted::in( self::table() );
		if ( null === $new ) {
			return null;
		}
		$like = array();
		foreach ( $any as $c ) {
			preg_match_all( '/(\w+) LIKE %s/', $c[0], $cols );
			foreach ( $cols[1] as $i => $col ) {
				$like[ $col ][] = self::as_pattern( $c[1][ $i ] );
			}
		}
		$out = array();
		foreach ( $new['rows'] as $id => $r ) {
			foreach ( $like as $col => $one_of ) {
				if ( preg_match( '/\A(?:' . implode( '|', $one_of ) . ')\z/su', self::plain( $r[ $col ] ) ) ) {
					if ( $tests || ! self::is_test( (string) $id, $r['customer_name'] ) ) {
						$out[ $id ] = array( 'project_id' => (string) $id, 'address' => $r['address'], 'house_num' => self::house_num( $r['address'] ), 'lat' => null, 'lng' => null, 'precision' => '', 'name' => $r['customer_name'], 'home_key' => '', 'is_test' => false, 'begun_at' => $r['begun_at'] );
					}
					break;
				}
			}
		}
		return $out;
	}

	/** A LIKE's words as a pattern over plain() text. PURE. */
	private static function as_pattern( string $like ): string {
		$out = '';
		foreach ( (array) preg_split( '/(\\\\.|[%_])/su', self::plain( $like ), -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY ) as $x ) {
			$out .= '%' === $x ? '.*' : ( '_' === $x ? '.' : preg_quote( '\\' === $x[0] && strlen( $x ) > 1 ? substr( $x, 1 ) : $x, '/' ) );
		}
		return $out;
	}

	/** Text as the database compares it: small letters without their accents. */
	private static function plain( string $s ): string {
		return mb_strtolower( function_exists( 'remove_accents' ) ? remove_accents( $s ) : $s, 'UTF-8' );
	}

	/**
	 * The Projects whose customer's name holds one of these words, tests left out; null when unread. A word of up to three
	 * letters has to begin or end one there ("Li" is no part of Oliver).
	 *
	 * @param string[] $words
	 */
	public static function with_names( array $words ): ?array {
		$like = array();
		foreach ( $words as $w ) {
			$like = array_merge( $like, self::likes( (string) $w ) );
		}
		return self::alike( array_map( static function ( $l ) { return array( 'customer_name LIKE %s', array( $l ) ); }, array_values( array_unique( $like ) ) ) );
	}

	/**
	 * The Projects whose customer's name (with a capital, address too) holds one of these words, or whose name or address holds two of them one behind the
	 * other, tests left out: the caller looks closer. Null when unread.
	 *
	 * @param array<int,string[]> $said each one or two words
	 */
	public static function with_words( array $said ): ?array {
		global $wpdb;
		$like = array();
		foreach ( $said as $w ) {
			if ( count( $w ) > 1 ) {
				$l      = '%' . $wpdb->esc_like( self::stem( $w[0] ) ) . '%' . $wpdb->esc_like( self::stem( $w[1] ) ) . '%';
				$like[] = array( '( customer_name LIKE %s OR address LIKE %s )', array( $l, $l ) );
				continue;
			}
			foreach ( self::likes( (string) $w[0] ) as $l ) {
				$like[] = array( 'customer_name LIKE %s', array( $l ) );
			}
			if ( preg_match( '/^\p{Lu}/u', (string) $w[0] ) ) {
				$like[] = array( 'address LIKE %s', array( '%' . $wpdb->esc_like( self::stem( (string) $w[0] ) ) . '%' ) );
			}
		}
		return self::alike( $like );
	}

	/** A word without its "'s" and what an apostrophe parts, as it is written more than one way: "Dell" of O'Dell's. */
	private static function stem( string $w ): string {
		$w = (string) preg_replace( "/(?:['\x{2019}]s?|(?<=\p{L}{3})s)$/u", '', $w );
		if ( preg_match( '/^[\x00-\x7F]*$/', $w ) && preg_match_all( '/[A-Za-z0-9]+/', $w, $runs ) > 1 ) {
			usort( $runs[0], static function ( $a, $b ) { return strlen( $b ) <=> strlen( $a ); } );
			return $runs[0][0];
		}
		return $w;
	}

	/** How a word of a name is looked for. @return string[] */
	private static function likes( string $w ): array {
		global $wpdb;
		$w   = self::stem( $w );
		$out = array();
		// Not every database knows the capitals of other alphabets.
		foreach ( preg_match( '/[^\x00-\x7F]/', $w ) ? array_unique( array( $w, mb_convert_case( $w, MB_CASE_TITLE, 'UTF-8' ), mb_strtoupper( $w, 'UTF-8' ) ) ) : array( $w ) as $v ) {
			$x = $wpdb->esc_like( $v );
			if ( '' !== $v ) {
				$out = array_merge( $out, mb_strlen( $v ) > 3 ? array( "%$x%" ) : array( "$x%", "%$x", "% $x%", "%$x %" ) );
			}
		}
		return $out;
	}

	/** The rows for which one of these conditions holds, of the Projects without one yet too, tests left out: [ project id => row ]. Null when unread. @param array<int,array{0:string,1:string[]}> $any */
	private static function alike( array $any ): ?array {
		$out = array();
		foreach ( array_chunk( $any, 60 ) as $part ) {
			$rows = self::read( '( ' . implode( ' OR ', array_column( $part, 0 ) ) . ' )', array_merge( ...array_column( $part, 1 ) ) );
			if ( null === $rows ) {
				return null;
			}
			foreach ( $rows as $r ) {
				$out[ $r['project_id'] ] = $r;
			}
		}
		$new = $any ? self::unlisted( $any ) : array();
		return null === $new ? null : $out + $new;
	}

	/** The kept rows of some Projects: [ project id => row ]. Null when unread. */
	public static function rows( array $pids ): ?array {
		$ids = array_values( array_unique( array_filter( array_map( 'strval', $pids ), array( __CLASS__, 'is_id' ) ) ) );
		$out = array();
		foreach ( array_chunk( $ids, 200 ) as $part ) {
			$rows = self::read( 'project_id IN (' . implode( ',', array_fill( 0, count( $part ), '%s' ) ) . ')', $part, true );
			if ( null === $rows ) {
				return null;
			}
			foreach ( $rows as $r ) {
				$out[ $r['project_id'] ] = $r;
			}
		}
		return $out;
	}

	/** Read index rows: $where is this class's own SQL with a placeholder for every value. */
	private static function read( string $where, array $args, bool $tests = false ): ?array {
		global $wpdb;
		if ( ! self::ready() ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the class's own table and fixed SQL; every value is a placeholder.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT project_id, address, house_num, lat, lng, precision_level, customer_name, home_key, is_test, begun_at FROM `' . self::table() . '` WHERE ' . ( $tests ? '' : 'is_test = 0 AND ' ) . $where, $args ), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			return null;
		}
		return array_map( static function ( $r ) {
			return array(
				'project_id' => (string) $r['project_id'],
				'address'    => (string) $r['address'],
				'house_num'  => (int) $r['house_num'],
				'lat'        => null === $r['lat'] ? null : (float) $r['lat'],
				'lng'        => null === $r['lng'] ? null : (float) $r['lng'],
				'precision'  => (string) $r['precision_level'],
				'name'       => (string) $r['customer_name'],
				'home_key'   => (string) $r['home_key'],
				'is_test'    => (int) $r['is_test'] > 0,
				'begun_at'   => (string) $r['begun_at'],
			);
		}, $rows );
	}

	/* ── Keeping it ──────────────────────────────────────────────────────────────────────────────────────── */

	/** A job was made or changed: its Project's row is worked out again. Never breaks the job. */
	public static function on_job_changed( $job_ref ): void {
		if ( is_array( $job_ref ) && isset( $job_ref['media_id'] ) ) {
			return; // a photo came or went: the job is where it was
		}
		try {
			$job_id = is_array( $job_ref ) ? (int) ( $job_ref['job_id'] ?? 0 ) : (int) $job_ref;
			$pid    = $job_id > 0 && self::ready() ? Zjob_Project::of_job( $job_id ) : '';
			if ( null !== $pid && '' !== $pid ) {
				self::refresh( $pid );
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs: a Project\'s place could not be kept (' . get_class( $e ) . ').' );
		}
	}

	/** An estimate was saved: its Project's row is worked out again. Never breaks the estimate. */
	public static function on_estimate_saved( $estimate_id ): void {
		try {
			$eid = is_array( $estimate_id ) ? (int) ( $estimate_id['id'] ?? $estimate_id['estimate_id'] ?? 0 ) : (int) $estimate_id;
			$pid = $eid > 0 && self::ready() ? Zjob_Project::find_by_origin( 'estimate', (string) $eid ) : '';
			if ( '' !== $pid ) {
				self::refresh( $pid );
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs: a Project\'s place could not be kept (' . get_class( $e ) . ').' );
		}
	}

	/** The hourly pass: rows worked out again, then addresses looked up. Each inside its own budget and lock. */
	public static function sweep(): void {
		if ( ! self::ready() || ! class_exists( 'Zdz_Sweep' ) ) {
			return;
		}
		self::fill_from_cache();
		Zdz_Sweep::run( 'zjob_project_places', array( __CLASS__, 'due' ), array( __CLASS__, 'refresh' ), array( 'service' => 'zjob_project_places', 'batch_limit' => self::BATCH ) );
		self::$misses = 0;
		Zdz_Sweep::run( 'zjob_project_locate', array( __CLASS__, 'to_ask' ), array( __CLASS__, 'ask' ), array( 'service' => 'zjob_project_locate', 'batch_limit' => self::MAX_CALLS ) );
	}

	/** The Projects whose row is due: those with none first, then the longest unread. @return string[] */
	public static function due( int $limit ): array {
		global $wpdb;
		$lim = max( 1, min( 1000, $limit ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own tables; every value is a placeholder.
		$ids = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT wi.id FROM ' . Zdz_Flow_DB::work_items() . ' wi LEFT JOIN `' . self::table() . '` p ON p.project_id = wi.id WHERE wi.work_type = %s AND p.project_id IS NULL ORDER BY wi.created_at DESC LIMIT %d', Zjob_Project::WORK_TYPE, $lim ) );
		if ( count( $ids ) < $lim ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the class's own table.
			$old = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT project_id FROM `' . self::table() . '` WHERE seen_at < %s ORDER BY seen_at ASC LIMIT %d', gmdate( 'Y-m-d H:i:s', time() - 86400 ), $lim - count( $ids ) ) );
			$ids = array_merge( $ids, $old );
		}
		return array_values( array_unique( array_map( 'strval', $ids ) ) );
	}

	/** Give every row without a point the one the cache has gained since. Free, so every such Project is reached. */
	public static function fill_from_cache( int $scan = self::SCAN ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the class's own table.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT project_id, address FROM `' . self::table() . "` WHERE lat IS NULL AND address <> '' ORDER BY begun_at DESC LIMIT %d", max( 1, min( self::SCAN, $scan ) ) ), ARRAY_A );
		$pts  = self::points_for( array_column( $rows, 'address' ) );
		$n    = 0;
		foreach ( $rows as $r ) {
			$p = $pts[ trim( (string) $r['address'] ) ] ?? null;
			if ( $p ) {
				$wpdb->update( self::table(), array( 'lat' => $p['lat'], 'lng' => $p['lng'], 'precision_level' => self::cut( $p['precision'], 24 ) ), array( 'project_id' => (string) $r['project_id'] ) );
				$n++;
			}
		}
		return $n;
	}

	/**
	 * The addresses this pass may look up, newest Project first: no point yet, not asked here in the last day, and not
	 * one the geocoder is waiting on or has given up.
	 *
	 * @return array<int,array{project_id:string,address:string}>
	 */
	public static function to_ask( int $limit ): array {
		global $wpdb;
		if ( ! self::available() ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the class's own table.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT project_id, address FROM `' . self::table() . "` WHERE lat IS NULL AND address <> '' AND is_test = 0 AND ( asked_at IS NULL OR asked_at < %s ) ORDER BY asked_at IS NOT NULL, begun_at DESC LIMIT 200", gmdate( 'Y-m-d H:i:s', time() - self::ASK_AGAIN ) ), ARRAY_A );
		$out  = array();
		$seen = array();
		foreach ( $rows as $r ) {
			$a = trim( (string) $r['address'] );
			if ( isset( $seen[ $a ] ) || ! self::askable( $a ) ) {
				continue;
			}
			$seen[ $a ] = true;
			$out[]      = array( 'project_id' => (string) $r['project_id'], 'address' => $a );
			if ( count( $out ) >= max( 1, min( self::MAX_CALLS, $limit ) ) ) {
				break;
			}
		}
		return $out;
	}

	/** Would the geocoder ask about this address now? Its own rule, read from its own row. */
	public static function askable( string $address, int $now = 0 ): bool {
		global $wpdb;
		if ( ! self::cache_table() || ! method_exists( 'ZDZ_Geocoder', 'retry_allowed' ) ) {
			return true;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the geocoder's own table.
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT status, attempts, last_attempt_at FROM `' . ZDZ_Geocoder::table() . '` WHERE addr_hash = %s', ZDZ_Geocoder::hash( $address ) ), ARRAY_A );
		if ( ! is_array( $r ) || 'ok' === (string) $r['status'] ) {
			return true;
		}
		return ZDZ_Geocoder::retry_allowed( (string) $r['status'], (int) $r['attempts'], (int) strtotime( (string) $r['last_attempt_at'] . ' UTC' ), $now > 0 ? $now : time() );
	}

	/** Look one address up for the pass, unless too many in a row have just failed. */
	public static function ask( array $row ): void {
		global $wpdb;
		if ( self::$misses >= self::STOP_AFTER ) {
			return;
		}
		$wpdb->update( self::table(), array( 'asked_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'project_id' => (string) $row['project_id'] ) );
		$p = null;
		try {
			$p = ZDZ_Geocoder::resolve( (string) $row['address'] );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs: an address lookup failed (' . get_class( $e ) . ').' );
		}
		if ( is_array( $p ) && self::is_point( $p['lat'] ?? null, $p['lng'] ?? null ) ) {
			self::$misses = 0;
			self::refresh( (string) $row['project_id'] );
		} else {
			self::$misses++;
		}
	}

	/* ── "Find this address now" ─────────────────────────────────────────────────────────────────────────── */

	/** At most SITE_MIN lookups a minute for the whole site. */
	public static function site_ok( int $now = 0 ): bool {
		$now  = $now > 0 ? $now : time();
		$slot = (int) floor( $now / 60 );
		$s    = get_transient( self::SITE_KEY );
		$s    = ( is_array( $s ) && (int) ( $s['slot'] ?? -1 ) === $slot ) ? $s : array( 'slot' => $slot, 'n' => 0 );
		if ( (int) $s['n'] >= self::SITE_MIN ) {
			return false;
		}
		$s['n'] = (int) $s['n'] + 1;
		set_transient( self::SITE_KEY, $s, 120 );
		return true;
	}

	/** One press every RATE_GAP seconds and RATE_HOUR an hour for one person. */
	public static function rate_ok( int $user_id, int $now = 0 ): bool {
		$now = $now > 0 ? $now : time();
		$k   = self::RATE_KEY . $user_id;
		$s   = get_transient( $k );
		$s   = is_array( $s ) ? $s : array( 'last' => 0, 'hour' => $now, 'n' => 0 );
		if ( $now - (int) $s['hour'] >= 3600 ) {
			$s['hour'] = $now;
			$s['n']    = 0;
		}
		if ( $now - (int) $s['last'] < self::RATE_GAP || (int) $s['n'] >= self::RATE_HOUR ) {
			return false;
		}
		$s['last'] = $now;
		$s['n']    = (int) $s['n'] + 1;
		set_transient( $k, $s, 3600 );
		return true;
	}

	/** POST zjob_project_locate { nonce, project_id } -> { located, message }. */
	public static function ajax_locate(): void {
		check_ajax_referer( ZJOB_NONCE, 'nonce' );
		$uid = (int) get_current_user_id();
		if ( $uid <= 0 ) {
			wp_send_json_error( array( 'message' => 'not_logged_in' ), 403 );
		}
		if ( ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $uid ) ) || ZJOB_Privacy_View::on() ) {
			wp_send_json_error( array( 'message' => __( 'This is not available on this account.', 'zorderz' ) ), 403 );
		}
		if ( class_exists( 'ZDZ_Plugin_API' ) && class_exists( 'ZJOB_Projects_App' ) && ! ZDZ_Plugin_API::user_can_access_app( $uid, ZJOB_Projects_App::APP_ID ) ) {
			wp_send_json_error( array( 'message' => 'not_permitted' ), 403 );
		}
		$pid = isset( $_POST['project_id'] ) ? sanitize_text_field( wp_unslash( $_POST['project_id'] ) ) : '';
		$p   = self::is_id( $pid ) ? Zjob_Project::get( $pid ) : null;
		if ( ! $p || ! Zjob_Project_Visibility::may_view_project( $uid, $p ) ) {
			wp_send_json_error( array( 'message' => __( 'That project is not available.', 'zorderz' ) ), 404 );
		}
		$address = (string) $p['customer_address'];
		if ( '' === $address ) {
			wp_send_json_success( array( 'located' => false, 'message' => __( 'This project has no address to look up.', 'zorderz' ) ) );
		}
		if ( ! self::available() ) {
			wp_send_json_success( array( 'located' => false, 'message' => __( 'Looking up addresses is not available on this site.', 'zorderz' ) ) );
		}
		if ( self::points_for( array( $address ) ) ) {
			self::refresh( $pid );
			wp_send_json_success( array( 'located' => true, 'message' => __( 'Found.', 'zorderz' ) ) );
		}
		if ( ! self::rate_ok( $uid ) || ! self::site_ok() ) {
			wp_send_json_success( array( 'located' => false, 'message' => __( 'Please wait a few seconds and try again.', 'zorderz' ) ) );
		}
		$pt = null;
		try {
			$pt = ZDZ_Geocoder::resolve( $address, true );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Jobs: an address lookup failed (' . get_class( $e ) . ').' );
		}
		if ( is_array( $pt ) && self::is_point( $pt['lat'] ?? null, $pt['lng'] ?? null ) ) {
			self::refresh( $pid );
			wp_send_json_success( array( 'located' => true, 'message' => __( 'Found.', 'zorderz' ) ) );
		}
		$code = method_exists( 'ZDZ_Business_Profile', 'postcode_word' ) ? (string) ZDZ_Business_Profile::postcode_word() : __( 'postcode', 'zorderz' );
		/* translators: %s: what the business calls a postal code ("ZIP") */
		wp_send_json_success( array( 'located' => false, 'message' => sprintf( __( 'This address could not be found on the map. Check the street, city and %s on the estimate.', 'zorderz' ), $code ) ) );
	}
}
