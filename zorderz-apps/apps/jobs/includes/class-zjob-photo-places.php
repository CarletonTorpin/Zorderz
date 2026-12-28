<?php
/**
 * ZJOB_Photo_Places — a work photo nobody filed, placed on its customer's Project when something bears it out.
 *
 * A photo with a point but no job, no Project, no estimate and no app to say whose it is, is "of no Project": it shows on
 * every Project near it. Customers can be direct neighbours, so being near is not enough to say whose it is. An hourly
 * pass looks at such photos, oldest first, once each is a week old (a house's Project is often made after its first
 * photos), and keeps one row for each in {prefix}zdz_photo_places:
 *
 *   lot     it stands well inside one property lot, and one only (ZJOB_Parcels), whose address is a Project's. The
 *           property line is what tells two neighbours apart. On a lot of several homes: only the one Project its taker
 *           worked on, when there is exactly one.
 *   near    otherwise: within NEAR_M of one Project's address, nearer to it than to any other by more than CLEAR_M, not
 *           standing inside somebody else's lot, and taken by someone who worked on that Project.
 *   none    nothing bears it out. It stays of no Project, and is asked about again after a day, MAX_TRIES times.
 *   linked  a person, an app, an estimate or a job already says whose it is: nothing to do.
 *
 * A placement only ever takes viewers away: on OTHER Projects the photo then shows only to someone tied to its own; on
 * its own Project it shows as before. The matcher never reads it, a person's word always wins over it (ZJOB_Photo_
 * Relevance::links()), and a lot, a Project or a table that could not be read leaves the photo for the next pass.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Photo_Places {

	const OPT_READY  = 'zjob_photo_places_ready';
	const OPT_MARK   = 'zjob_photo_places_mark'; // the highest photo decided, in order
	const OPT_SAID   = 'zjob_photo_places_said'; // [ what => day ]: each trouble is logged once a day
	const HOOK       = 'zjob_photo_places_sweep';
	const BATCH      = 200;
	const NEAR_M     = 30.0;
	const CLEAR_M    = 15.0;
	const RETRY_S    = 86400;
	const MAX_TRIES  = 5;
	const FETCH      = 6;        // boxes of lots one pass may read
	const LOT_NEAR_M = 150.0;    // a Project is at a lot when one of its points is this close to it
	const NEAR_LOT_M = 15.0;     // a Project naming no lot is a home on one when its point is this close to it
	const SETTLE_S   = 604800;   // a photo is placed once it is a week old
	const OLD_S      = 31536000; // a Project begun over a year before the photo: only with its taker's work on it

	/** @var int|null for tests: the time a photo's age is counted to */
	public static $now = null;

	/** @var bool|null */
	private static $ready = null;
	/** @var array<string,array> project => its points, this pass */
	private static $points = array();
	/** @var array<string,array> lot => projects_inside(), this pass */
	private static $inside = array();

	public static function init(): void {
		add_action( self::HOOK, array( __CLASS__, 'cron' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	/** Keep the hourly pass scheduled. */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 900, 'hourly', self::HOOK );
		}
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zdz_photo_places';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta( "CREATE TABLE {$t} (
			media_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			project_id VARCHAR(64) NOT NULL DEFAULT '',
			how VARCHAR(8) NOT NULL DEFAULT '',
			tries TINYINT(3) UNSIGNED NOT NULL DEFAULT 0,
			decided_at DATETIME NULL DEFAULT NULL,
			PRIMARY KEY  (media_id),
			KEY project_id (project_id),
			KEY how_when (how, decided_at)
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
		self::$points = array();
		self::$inside = array();
	}

	/** Rows of this class's own queries, or null when they could not be read. */
	private static function rows( string $sql, array $args = array() ): ?array {
		global $wpdb;
		$r = $wpdb->get_results( $args ? $wpdb->prepare( $sql, $args ) : $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed SQL over the app's own tables; every value is a placeholder or a whole number.
		return is_array( $r ) && '' === (string) $wpdb->last_error ? $r : null;
	}

	/** The Project each of these photos is placed on: [ photo => project id ], those with none left out. Null when unread. */
	public static function placed( array $ids ): ?array {
		$ids = array_filter( array_map( 'intval', $ids ), static function ( $i ) {
			return $i > 0;
		} );
		if ( ! $ids || ! self::ready() ) {
			return array();
		}
		$rows = self::rows( 'SELECT media_id, project_id FROM ' . self::table() . " WHERE project_id <> '' AND how IN ('lot','near') AND media_id IN (" . implode( ',', $ids ) . ')' );
		return null === $rows ? null : array_map( 'strval', array_column( $rows, 'project_id', 'media_id' ) );
	}

	/* ── The pass ────────────────────────────────────────────────────────────────────────────────────────── */

	/** The hourly pass, one at a time: older photos listed with their jobs first, then photos placed. */
	public static function cron(): void {
		$run = static function () {
			for ( $i = 0; $i < 5 && ZJOB_Media::backfill() > 0; $i++ ) {
				continue;
			}
			return self::sweep();
		};
		if ( class_exists( 'Zdz_Request_Guard' ) && method_exists( 'Zdz_Request_Guard', 'guarded' ) ) {
			Zdz_Request_Guard::guarded( 'zjob_photo_places', $run );
		} else {
			$run();
		}
	}

	/** Decide about the next photos. @return int how many were decided */
	public static function sweep( int $limit = self::BATCH ): int {
		global $wpdb;
		if ( ! self::ready() || ! ZJOB_Project_Locate::ready() ) {
			return 0;
		}
		ZJOB_Photo_Relevance::flush_memo(); // and this class's, and the lots'
		if ( ZJOB_Parcels::available() ) {
			ZJOB_Parcels::trim();
		}
		$um   = $wpdb->prefix . 'zdz_user_media';
		$t    = self::table();
		$lim  = max( 1, min( 1000, $limit ) );
		$mark = (int) get_option( self::OPT_MARK, 0 );
		$cols = 'm.id, m.user_id, m.captured_at, m.created_at, m.gps_lat, m.gps_lng, m.source_app, m.media_type, m.meta_json';
		$new  = self::rows( "SELECT {$cols}, 0 AS tries FROM {$um} m LEFT JOIN {$t} p ON p.media_id = m.id WHERE m.id > %d AND p.media_id IS NULL AND m.gps_lat IS NOT NULL AND m.gps_lng IS NOT NULL AND m.media_type = 'photo' ORDER BY m.id ASC LIMIT %d", array( $mark, $lim ) );
		$old  = self::rows( "SELECT {$cols}, p.tries FROM {$t} p JOIN {$um} m ON m.id = p.media_id WHERE p.how = 'none' AND p.tries < %d AND p.decided_at < %s ORDER BY p.media_id ASC LIMIT %d", array( self::MAX_TRIES, gmdate( 'Y-m-d H:i:s', time() - self::RETRY_S ), $lim ) );
		if ( null === $new || null === $old ) {
			return 0;
		}
		foreach ( $new as $k => $r ) { // photos come in the order they were saved: the first young one ends the batch
			$born = strtotime( (string) ( $r['created_at'] ?: $r['captured_at'] ) . ' UTC' );
			if ( ! $born || $born > ( self::$now ?? time() ) - self::SETTLE_S ) {
				$new = array_slice( $new, 0, $k );
				break;
			}
		}
		$rows = array_merge( $new, $old );
		$ids  = array_map( 'intval', array_column( $rows, 'id' ) );
		$jobs = $ids && ZJOB_Media::ready() ? self::rows( 'SELECT DISTINCT media_id FROM ' . ZJOB_Media::table() . ' WHERE detached_at IS NULL AND media_id IN (' . implode( ',', $ids ) . ')' ) : array();
		if ( ! $ids || null === $jobs ) {
			return 0;
		}
		$on    = array_flip( array_map( 'intval', array_column( $jobs, 'media_id' ) ) );
		$links = array();
		foreach ( array_chunk( $ids, ZJOB_Photo_Relevance::MAX_IDS ) as $part ) {
			$got = ZJOB_Photo_Relevance::links( $part, false );
			if ( null === $got ) {
				return 0;
			}
			$links += $got;
		}
		$was                  = ZJOB_Parcels::$budget;
		ZJOB_Parcels::$budget = self::FETCH;
		$n                    = 0;
		$stuck                = null; // the first new photo left undecided: the mark stays before it
		foreach ( $rows as $k => $r ) {
			$id   = (int) $r['id'];
			$l    = $links[ $id ];
			$said = isset( $on[ $id ] ) || $l['projects'] || null !== $l['home'] || $l['est_by'] || 'estimate-creator' === (string) $r['source_app']
				|| ZJOB_Photo_Relevance::from_planner( $r ) || ZJOB_Photo_Relevance::pickup( $r );
			$got  = $said ? array( '', 'linked' ) : self::decide( $r );
			if ( null === $got ) {
				$stuck = $k < count( $new ) && null === $stuck ? $id : $stuck;
				continue;
			}
			self::write( $id, $got[0], $got[1], (int) $r['tries'] + ( 'none' === $got[1] ? 1 : 0 ) );
			$n++;
		}
		ZJOB_Parcels::$budget = $was;
		if ( $new ) {
			update_option( self::OPT_MARK, null === $stuck ? (int) end( $new )['id'] : max( $mark, $stuck - 1 ), false );
		}
		self::report();
		return $n;
	}

	private static function write( int $id, string $pid, string $how, int $tries ): void {
		global $wpdb;
		$t   = self::table();
		$row = array( 'project_id' => $pid, 'how' => $how, 'tries' => min( 255, $tries ), 'decided_at' => gmdate( 'Y-m-d H:i:s' ) );
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT media_id FROM {$t} WHERE media_id = %d", $id ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the class's own table.
			$wpdb->update( $t, $row, array( 'media_id' => $id ) );
		} else {
			$wpdb->insert( $t, array( 'media_id' => $id ) + $row );
		}
	}

	/** What went wrong with the lots this hour, in the log, each trouble once a day. */
	private static function report(): void {
		$label = (string) ( ZJOB_Parcels::source()['label'] ?? '' );
		$label = '' !== $label ? $label : 'the property-lots layer';
		$tell  = array();
		if ( ZJOB_Parcels::$unread ) {
			$tell['unread'] = 'the hourly photo pass could not read the kept property lots; photos wait for it.';
		}
		if ( ZJOB_Parcels::$failed && ! ZJOB_Parcels::$answered ) {
			$tell['failed'] = $label . ' did not answer this hour; photos are judged without it.';
		}
		if ( ZJOB_Parcels::$empty || '' !== (string) get_option( ZJOB_Parcels::OPT_EMPTY, '' ) ) {
			$tell['empty'] = $label . ' answered with no lots for a place inside its configured extent; it is asked again in about a day.';
		}
		$day  = gmdate( 'Y-m-d' );
		$said = get_option( self::OPT_SAID, array() );
		$said = is_array( $said ) ? $said : array();
		foreach ( $tell as $k => $words ) {
			if ( ( $said[ $k ] ?? '' ) !== $day ) {
				$said[ $k ] = $day;
				update_option( self::OPT_SAID, $said, false );
				error_log( 'Zorderz Jobs: ' . $words );
			}
		}
		if ( isset( $tell['empty'] ) ) {
			update_option( ZJOB_Parcels::OPT_EMPTY, '', false );
		}
	}

	/* ── Deciding about one photo ────────────────────────────────────────────────────────────────────────── */

	/** Where one photo belongs: [ project id or '', 'lot' | 'near' | 'none' ]. Null when it could not be told just now. */
	public static function decide( array $r ): ?array {
		$none = array( '', 'none' );
		$lat  = (float) $r['gps_lat'];
		$lng  = (float) $r['gps_lng'];
		$uid  = (int) ( $r['user_id'] ?? 0 );
		$meta = json_decode( (string) ( $r['meta_json'] ?? '' ), true );
		$acc  = is_array( $meta ) && isset( $meta['gps_accuracy'] ) ? (float) $meta['gps_accuracy'] : null;
		$at   = (string) ( $r['captured_at'] ?: ( $r['created_at'] ?? '' ) );
		$lots = array();
		if ( ZJOB_Parcels::available() ) {
			$read = ZJOB_Parcels::ensure( $lat, $lng, 60, true );
			if ( null === $read ) {
				return null;
			}
			if ( false === $read ) {
				return $none;
			}
			$lots = ZJOB_Parcels::lots_near( $lat, $lng, 80 );
			if ( null === $lots ) {
				return null;
			}
			$loc = ZJOB_Parcels::locate( $lat, $lng, $acc, $lots );
			if ( $loc['sure'] ) {
				return self::on_lot( $lots[ $loc['in'][0] ], $lots, $uid, $at );
			}
			if ( ! $lots ) { // no lot near the photo: is that so, or are they only not known here?
				$wide = ZJOB_Parcels::lots_near( $lat, $lng, 400 );
				$once = $wide || null === $wide || ! ZJOB_Parcels::in_region( $lat, $lng ) ? false : ZJOB_Parcels::empty_once( $lat, $lng, 60 );
				if ( null === $wide || null === $once ) {
					return null;
				}
				if ( $wide || $once ) {
					return $none;
				}
			}
		}
		$near = ZJOB_Project_Locate::near( $lat, $lng, self::NEAR_M + self::CLEAR_M + 10 );
		if ( null === $near ) {
			return null;
		}
		$d = array();
		foreach ( $near as $p ) {
			$d[ $p['project_id'] ] = $p['distance_m'];
		}
		foreach ( $lots as $lot ) { // a Project's place is also its own lot
			$x = ZJOB_Parcels::distance_to( $lat, $lng, $lot );
			if ( $x > self::NEAR_M + self::CLEAR_M ) {
				continue;
			}
			$at_lot = self::projects_at_lot( $lot, $lots );
			if ( null === $at_lot ) {
				return null;
			}
			foreach ( array_keys( $at_lot ) as $pid ) {
				$d[ $pid ] = min( $d[ $pid ] ?? INF, $x );
			}
		}
		asort( $d );
		$pids = array_keys( $d );
		if ( ! $pids || $uid <= 0 || $d[ $pids[0] ] > self::NEAR_M || ( isset( $pids[1] ) && $d[ $pids[1] ] - $d[ $pids[0] ] <= self::CLEAR_M ) ) {
			return $none;
		}
		$first = (string) $pids[0];
		$loc   = $lots ? ZJOB_Parcels::locate( $lat, $lng, null, $lots ) : array( 'in' => array(), 'edge' => 0.0 );
		if ( $loc['in'] && $loc['edge'] >= ZJOB_Parcels::EDGE_MIN_M ) { // inside a lot: it must be this Project's own
			$ours = false;
			foreach ( $loc['in'] as $k ) {
				$here = self::projects_at_lot( $lots[ $k ], $lots );
				if ( null === $here ) {
					return null;
				}
				$ours = $ours || isset( $here[ $first ] );
			}
			if ( ! $ours ) {
				return $none;
			}
		}
		return ZJOB_Photo_Relevance::worked_on( $uid, $first ) ? array( $first, 'near' ) : $none;
	}

	/** A photo well inside one lot: whose Project is at it? */
	private static function on_lot( array $lot, array $lots, int $uid, string $at ): ?array {
		$none  = array( '', 'none' );
		$cands = self::projects_at_lot( $lot, $lots );
		$inner = self::projects_inside( $lot );
		$betw  = null === $cands || null === $inner ? null : self::projects_between( $lot, $lots );
		if ( null === $betw ) {
			return null;
		}
		// Several homes on the one lot: the layer says so, or an address does.
		$several = (int) ( $lot['units'] ?? 0 ) > 1;
		foreach ( $cands as $c ) {
			$hk      = ZJOB_Photo_Match::house_key( $c['address'] );
			$several = $several || $c['bare'] || false !== strpos( $hk, ' unit ' ) || false !== strpos( $hk, ' bldg ' ) || ZJOB_Parcels::extra_words( $c['address'], $lot );
		}
		foreach ( $inner as $pid => $c ) { // its point is in here, and its address says another lot
			$own = ZJOB_Parcels::lots_of_address( $c['address'], $lots );
			if ( $own && ! in_array( (string) $lot['lot'], $own, true ) ) {
				unset( $inner[ $pid ] );
			}
		}
		$inner += $betw;
		$only   = array_diff_key( $inner, $cands ); // known by its place or its number alone: never placed on, but it counts as another home
		if ( ! $cands ) {
			return $none;
		}
		$pick = self::pick( $cands + $inner, $uid, $at, $several || $only );
		return '' !== $pick && ! isset( $only[ $pick ] ) ? array( $pick, 'lot' ) : $none;
	}

	/** An index row as a candidate. */
	private static function cand( array $row, bool $bare = false ): array {
		return array( 'begun_at' => $row['begun_at'], 'address' => $row['address'], 'bare' => $bare );
	}

	/** The Projects whose address is this lot's: [ project id => candidate ]. Null when unread. */
	private static function projects_at_lot( array $lot, array $lots ): ?array {
		$out = array();
		if ( (int) $lot['num'] <= 0 || '' === (string) $lot['street'] ) {
			return $out;
		}
		$rows = ZJOB_Project_Locate::by_number( (int) $lot['num'] );
		$one  = array( $lot['lot'] => $lot );
		foreach ( (array) $rows as $row ) {
			$bare = ZJOB_Parcels::bare( $row['address'] );
			$full = (bool) ZJOB_Parcels::lots_of_address( $row['address'], $one );
			if ( ! $full && ( $bare === $row['address'] || ! ZJOB_Parcels::lots_of_address( $bare, $one ) || ZJOB_Parcels::lots_of_address( $row['address'], $lots ) ) ) {
				continue; // "40A" is one more home on 40's lot only when it has no lot of its own
			}
			$here = self::at_lot( $row, $lot );
			if ( null === $here ) {
				return null;
			}
			if ( $here ) {
				$out[ $row['project_id'] ] = self::cand( $row, ! $full );
			}
		}
		return null === $rows ? null : $out;
	}

	/** The Projects whose point is on this lot, whatever their address says. Null when unread. */
	private static function projects_inside( array $lot ): ?array {
		$k = (string) $lot['lot'];
		if ( ! isset( self::$inside[ $k ] ) ) {
			$b               = $lot['box'];
			list( $dy, $dx ) = ZJOB_Project_Locate::reach( ( $b[0] + $b[1] ) / 2, self::NEAR_LOT_M );
			$rows            = ZJOB_Project_Locate::in_box( $b[0] - $dy, $b[1] + $dy, $b[2] - $dx, $b[3] + $dx );
			if ( null === $rows ) {
				return null;
			}
			$out = array();
			foreach ( $rows as $row ) {
				$around = ZJOB_Parcels::lots_near( $row['lat'], $row['lng'], self::NEAR_LOT_M + 30 );
				if ( null === $around ) {
					return null;
				}
				if ( in_array( $k, ZJOB_Parcels::home_lots( $row['lat'], $row['lng'], $around, self::NEAR_LOT_M ), true ) ) {
					$out[ $row['project_id'] ] = self::cand( $row );
				}
			}
			self::$inside[ $k ] = $out;
		}
		return self::$inside[ $k ];
	}

	/** The Projects numbered between this lot's number and the next, that no lot has: they may be homes on it. Null when unread. */
	private static function projects_between( array $lot, array $lots ): ?array {
		$n   = (int) $lot['num'];
		$out = array();
		for ( $k = max( 1, $n - 4 ); $n > 0 && $k <= $n + 4; $k++ ) {
			$rows = $k === $n ? array() : ZJOB_Project_Locate::by_number( $k );
			if ( null === $rows ) {
				return null;
			}
			foreach ( $rows as $row ) {
				if ( ZJOB_Parcels::lots_of_address( $row['address'], $lots ) || ! ZJOB_Parcels::between( $row['address'], $lot, $lots ) ) {
					continue;
				}
				$here = self::at_lot( $row, $lot );
				$away = $here ? self::lives_elsewhere( $row, (string) $lot['lot'] ) : $here;
				if ( null === $here || null === $away ) {
					return null;
				}
				if ( $here && ! $away ) {
					$out[ $row['project_id'] ] = self::cand( $row );
				}
			}
		}
		return $out;
	}

	/** A Project's points, read once a pass. Null when unread. */
	private static function points( array $row ): ?array {
		$pid = $row['project_id'];
		if ( ! isset( self::$points[ $pid ] ) ) {
			$p = ZJOB_Project_Locate::points_of( $pid, $row['address'] );
			if ( null === $p ) {
				return null;
			}
			self::$points[ $pid ] = $p;
		}
		return self::$points[ $pid ];
	}

	/** Is this Project at this lot: one of its points close to it, or, with none, the same postcode? Null when unread. */
	private static function at_lot( array $row, array $lot ): ?bool {
		$pts = self::points( $row );
		if ( null === $pts ) {
			return null;
		}
		foreach ( $pts as $p ) {
			if ( ZJOB_Parcels::distance_to( $p['lat'], $p['lng'], $lot ) <= self::LOT_NEAR_M ) {
				return true;
			}
		}
		$a = $pts ? null : ZJOB_Parcels::addr( $row['address'] );
		return $a && '' !== $a['zip'] && $a['zip'] === (string) $lot['zip'];
	}

	/** Does one of its points say it is on another lot? Null when unread. */
	private static function lives_elsewhere( array $row, string $lot ): ?bool {
		foreach ( (array) self::points( $row ) as $p ) {
			$around = ZJOB_Parcels::lots_near( $p['lat'], $p['lng'], self::NEAR_LOT_M + 30 );
			if ( null === $around ) {
				return null;
			}
			if ( array_diff( ZJOB_Parcels::lots_of_address( $row['address'], $around ), array( $lot ) )
				|| ZJOB_Parcels::elsewhere( $row['address'], $p['lat'], $p['lng'], $around, array( $lot ), self::NEAR_LOT_M ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Which of a lot's Projects a photo is of. Several homes: only the one its taker worked on, when exactly one is. One
	 * home: a Project its taker began around that day; else the newest begun by then, or the newest of all; but one begun
	 * over a year before the photo only with its taker's work on it (a house may have been sold since). '' for none.
	 */
	private static function pick( array $cands, int $uid, string $at, bool $several ): string {
		$tied = array();
		foreach ( array_keys( $cands ) as $pid ) {
			if ( $uid > 0 && ZJOB_Photo_Relevance::worked_on( $uid, (string) $pid ) ) {
				$tied[] = (string) $pid;
			}
		}
		if ( $several ) {
			return 1 === count( $tied ) ? $tied[0] : '';
		}
		$ts   = static function ( string $d ): int {
			return '' !== $d ? (int) strtotime( $d . ' UTC' ) : 0;
		};
		$shot = $ts( $at );
		foreach ( $shot ? $cands : array() as $pid => $c ) {
			$b = $ts( $c['begun_at'] );
			if ( $b && $b >= $shot - 86400 && $b <= $shot + self::SETTLE_S && in_array( (string) $pid, $tied, true ) ) {
				return (string) $pid;
			}
		}
		uasort( $cands, static function ( $a, $b ) {
			return strcmp( $b['begun_at'], $a['begun_at'] );
		} );
		$pick = (string) array_key_first( $cands );
		foreach ( $shot ? $cands : array() as $pid => $c ) {
			if ( '' === $c['begun_at'] || $c['begun_at'] <= substr( $at, 0, 10 ) . ' 23:59:59' ) {
				$pick = (string) $pid;
				break;
			}
		}
		$begun = $ts( $cands[ $pick ]['begun_at'] );
		return $begun && $shot && $begun < $shot - self::OLD_S && ! in_array( $pick, $tied, true ) ? '' : $pick;
	}
}
