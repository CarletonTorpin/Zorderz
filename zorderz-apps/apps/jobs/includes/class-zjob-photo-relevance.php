<?php
/**
 * ZJOB_Photo_Relevance — a photo shows only where it is relevant to the person shown it.
 *
 * A panel asks this class about the rows it has ALREADY found under its own privacy rule (a Project's photos at its
 * address, its name-tagged photos, its documents, the photos added to it; a job's photos and suggestions; the photos
 * taken around a sign or a walk) and is told which of them this person is shown. It never adds a row, never writes, and
 * never decides who may open a Project: it is asked only after that is decided. Its one widening, widen(), is for a
 * yard-sign photo at this very home. may_add() also keeps a photo off a Project it does not belong on, whoever asks.
 *
 * WHOSE PHOTO IT IS (links()). What ties a photo to a Project, strongest first: a person put it on the Project
 * (ZJOB_Project_Media) or on one of its jobs (ZJOB_Media, confirmed); it was added to an estimate, so it is of the
 * Project made from that estimate; an app that owns photos says so through the filter `zjob_photo_projects`; the hourly
 * pass placed it on the house it was taken at (ZJOB_Photo_Places); and last, the matcher's own guess from the schedule
 * (GUESS), used only when nothing else says. A photo nothing ties is of no Project.
 *
 * TIED (tied()). A person is tied to a Project that is theirs: the admin tier; a personal tie (Zjob_Project_Visibility::
 * personal_tie(): made it, works a job on it, confirmed on a step, leads someone on it); or a tie of ZJOB_Project_Mine (a
 * photo they added, the visit they are on) when they may open it. Seeing it only through how far a permission reaches is
 * not a tie. The office (office()) is named once: for a yard-sign photo, on that home's own Project.
 *
 * THE RULES, for a person and a photo:
 *   - the admin tier is shown everything (never the shared device, never the Privacy View account);
 *   - whoever took it is shown it, except, on a Project's panel, their own pick-up photo or their yard-sign photo at
 *     somebody else's home: those stay in Media and in the Route Planner;
 *   - a trailer's pick-up photo is never on a Project's panel: where a trailer was left may be someone's home;
 *   - a yard-sign photo at a customer's home is shown on that home's own Project only (any estimate of the same home),
 *     to someone tied to it or the office;
 *   - any other private photo of the Route Planner's is its taker's own;
 *   - on a Project's panel, a photo of another Project is shown to someone tied to that one; a photo of this Project or
 *     of its home, or of none, as the panel's own rule decided. A place never outvotes a name: one whose tag or note says
 *     this customer's whole name is not another Project's only because it was taken there;
 *   - around a sign or a walk, another person's photo is shown only when it is of a Project this person is tied to.
 *
 * FAILS CLOSED, AND SAYS SO. When the ties cannot be read, only the person's own photos are shown and the panel says
 * why; when the Route Planner does not answer, only its photos are held back; a Project that cannot be read is not one
 * anybody is tied to; past MAX_PROJECTS and MAX_JUDGE the rest are held back and the panel says that too.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Photo_Relevance {

	const FILTER       = 'zjob_photo_projects';
	const PLANNER      = 'zdz-route-planner'; // the Route Planner's own uploads, and how it signs its answer
	const PLANNER_APP  = 'route-planner';     // its app id, as the camera keeps what a photo was taken for
	const MAX_IDS      = 300;                 // photos asked about at once
	const MAX_PROJECTS = 100;                 // different Projects one request checks a person against
	const MAX_HOME     = 200;                 // estimates of one home
	const MAX_JUDGE    = 3000;                // photos one list judges
	const GUESS        = 'schedule';          // the matcher's own confirmation

	/** @var array<string,bool> "person:project" => tied, this request */
	private static $tied = array();
	/** @var array<int,int> person => Projects checked, this request */
	private static $asked = array();
	/** @var array<string,string[]> project => the Projects of its home, itself first */
	private static $own = array();
	/** @var array<int,array> photo => what ties it */
	private static $links = array();
	/** @var array<string,array|null> project => Zjob_Project::brief() */
	private static $brief = array();
	/** @var array<string,bool> project => is it a logged repair */
	private static $repair = array();

	public static function flush_memo(): void {
		self::$tied   = array();
		self::$asked  = array();
		self::$own    = array();
		self::$links  = array();
		self::$brief  = array();
		self::$repair = array();
		if ( class_exists( 'ZJOB_Project_Mine' ) ) {
			ZJOB_Project_Mine::flush_memo();
		}
		if ( class_exists( 'ZJOB_Photo_Places' ) ) {
			ZJOB_Photo_Places::flush_memo();
		}
		if ( class_exists( 'ZJOB_Parcels' ) ) {
			ZJOB_Parcels::flush_memo();
		}
	}

	/* ── Who ─────────────────────────────────────────────────────────────────────────────────────────────── */

	private static function kiosk( int $uid ): bool {
		return class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $uid );
	}

	/** Is this a Privacy View account? An answer that throws counts as yes. */
	public static function privacy_view( int $uid ): bool {
		if ( $uid <= 0 || ! class_exists( 'ZDZ_Privacy_View' ) || ! method_exists( 'ZDZ_Privacy_View', 'is_on' ) ) {
			return false;
		}
		try {
			return (bool) ZDZ_Privacy_View::is_on( $uid );
		} catch ( \Throwable $e ) {
			return true;
		}
	}

	/** The admin tier: they run the business, so every photo is theirs to see. */
	public static function is_admin( int $uid ): bool {
		return $uid > 0 && class_exists( 'ZDZ_Hierarchy' ) && ! self::kiosk( $uid ) && ! self::privacy_view( $uid ) && ZDZ_Hierarchy::is_admin( $uid );
	}

	/** Does this person work in the office (they book and answer for every home)? The roles are the business's to change. */
	public static function office( int $uid ): bool {
		if ( $uid <= 0 || self::kiosk( $uid ) || self::privacy_view( $uid ) || ! function_exists( 'get_userdata' ) ) {
			return false;
		}
		$roles = function_exists( 'apply_filters' ) ? (array) apply_filters( 'zjob_office_roles', array( 'zdz_operator' ) ) : array( 'zdz_operator' );
		$u     = get_userdata( $uid );
		return $u && (bool) array_intersect( array_map( 'strval', $roles ), (array) $u->roles );
	}

	/** Is this Project this person's own? See the head of the file. False whenever it cannot be told. */
	public static function tied( int $uid, string $project_id ): bool {
		if ( $uid <= 0 || '' === $project_id ) {
			return false;
		}
		if ( self::is_admin( $uid ) ) {
			return true;
		}
		if ( self::kiosk( $uid ) || self::privacy_view( $uid ) ) {
			return false;
		}
		$k = $uid . ':' . $project_id;
		if ( isset( self::$tied[ $k ] ) ) {
			return self::$tied[ $k ];
		}
		if ( ( self::$asked[ $uid ] ?? 0 ) >= self::MAX_PROJECTS ) {
			return false;
		}
		self::$asked[ $uid ] = ( self::$asked[ $uid ] ?? 0 ) + 1;
		$yes                 = false;
		try {
			$p   = self::facts( $project_id, $uid );
			$yes = $p && Zjob_Project_Visibility::may_view_project( $uid, $p )
				&& ( '' !== Zjob_Project_Visibility::personal_tie( $uid, $p ) || '' !== ZJOB_Project_Mine::tie( $uid, $project_id ) );
		} catch ( \Throwable $e ) {
			$yes = false;
		}
		return self::$tied[ $k ] = $yes;
	}

	/** Is this person tied to any of these Projects? */
	public static function tied_any( int $uid, array $project_ids ): bool {
		foreach ( $project_ids as $x ) {
			if ( self::tied( $uid, (string) $x ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Did this person themselves work on this Project (made it, made or work one of its jobs, confirmed on a step, a photo
	 * they added, its visit)? Never by running the business or by leading someone on it.
	 */
	public static function worked_on( int $uid, string $project_id ): bool {
		if ( $uid <= 0 || '' === $project_id || self::kiosk( $uid ) || self::privacy_view( $uid ) ) {
			return false;
		}
		try {
			$p = self::facts( $project_id, $uid );
			return $p && ( in_array( Zjob_Project_Visibility::personal_tie( $uid, $p ), array( 'related', 'seller', 'step' ), true )
				|| '' !== ZJOB_Project_Mine::tie( $uid, $project_id ) );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** One Project's facts as the visibility rule takes them. Null when there is none or it cannot be read. */
	private static function facts( string $project_id, int $uid ): ?array {
		if ( ! array_key_exists( $project_id, self::$brief ) ) {
			self::prime( array( $project_id ) );
		}
		$p = self::$brief[ $project_id ] ?? null;
		// Its salesperson code is asked for only when the person has one to compare it with.
		if ( $p && ! isset( $p['sp_code'] ) ) {
			$p['sp_code'] = '' !== (string) apply_filters( 'zdz_project_viewer_sp_code', '', $uid ) ? (string) apply_filters( 'zdz_project_sp_code', '', $p ) : '';
		}
		return $p;
	}

	/** Read the facts of several Projects together, so judging a list does not read them one by one. */
	public static function prime( array $project_ids ): void {
		$ids = array();
		foreach ( $project_ids as $x ) {
			$x = (string) $x;
			if ( '' !== $x && ! array_key_exists( $x, self::$brief ) ) {
				$ids[ $x ] = $x;
			}
		}
		$got = $ids ? Zjob_Project::brief( array_slice( array_values( $ids ), 0, self::MAX_PROJECTS ) ) : array();
		foreach ( (array) $got as $pid => $p ) { // unread: nothing is kept, and a Project not known is nobody's
			self::$brief[ (string) $pid ] = $p;
		}
	}

	/** Is this Project a logged repair? Its people's photos are not shared. An answer that cannot be read counts as yes. */
	public static function is_repair( string $project_id ): bool {
		global $wpdb;
		if ( '' === $project_id || ! class_exists( 'ZJOB_Repair_Log' ) || ! ZJOB_Repair_Log::ready() ) {
			return false;
		}
		if ( ! isset( self::$repair[ $project_id ] ) ) {
			$n = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . ZJOB_Repair_Log::table() . ' WHERE project_id = %s', $project_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the owning class's table.
			if ( null === $n || '' !== (string) $wpdb->last_error ) {
				return true;
			}
			self::$repair[ $project_id ] = (int) $n > 0;
		}
		return self::$repair[ $project_id ];
	}

	/** A Project and the other estimates of its home (ZJOB_Project_Homes), itself first; only itself when unread. */
	public static function own_ids( array $project ): array {
		$pid = (string) ( $project['id'] ?? '' );
		if ( '' === $pid ) {
			return array();
		}
		if ( ! isset( self::$own[ $pid ] ) ) {
			$ids = array( $pid );
			try {
				if ( class_exists( 'ZJOB_Project_Homes' ) && ZJOB_Project_Homes::on() ) {
					$key = ZJOB_Project_Homes::home_key( ZJOB_Project_Homes::client_of( $pid, Zjob_Project::jobs_for( $pid ) ), (string) ( $project['customer_address'] ?? '' ) );
					foreach ( (array) ZJOB_Project_Locate::of_home( $key, self::MAX_HOME ) as $r ) {
						$ids[] = (string) $r['project_id'];
					}
				}
			} catch ( \Throwable $e ) {
				$ids = array( $pid );
			}
			self::$own[ $pid ] = array_values( array_unique( $ids ) );
		}
		return self::$own[ $pid ];
	}

	/* ── What a photo is ─────────────────────────────────────────────────────────────────────────────────── */

	private static function meta( array $r ): array {
		$m = json_decode( (string) ( $r['meta_json'] ?? '' ), true );
		return is_array( $m ) ? $m : array();
	}

	/** A trailer's pick-up photo, from the camera or uploaded in the Route Planner. Read as text too, in case its data is damaged. */
	public static function pickup( array $r ): bool {
		$m   = self::meta( $r );
		$raw = (string) ( $r['meta_json'] ?? '' );
		if ( 'trailer_end' === (string) ( $m['for']['kind'] ?? '' ) || false !== strpos( $raw, '"kind":"trailer_end"' ) ) {
			return true;
		}
		return self::PLANNER === (string) ( $r['source_app'] ?? '' )
			&& ( 'end' === (string) ( $m['mkt']['role'] ?? '' ) || false !== strpos( $raw, '"role":"end"' ) );
	}

	/** A photo of the Route Planner's: uploaded there, or taken for it with the camera. */
	public static function from_planner( array $r ): bool {
		return self::PLANNER === (string) ( $r['source_app'] ?? '' )
			|| self::PLANNER_APP === (string) ( self::meta( $r )['for']['app'] ?? '' )
			|| false !== strpos( (string) ( $r['meta_json'] ?? '' ), '"app":"' . self::PLANNER_APP . '"' );
	}

	/** An address's street line as one key, to compare two of them. PURE. */
	public static function street_key( string $address ): string {
		return (string) preg_replace( '/[^a-z0-9]+/', '', (string) ( preg_split( '/[,\r\n]+/', strtolower( $address ) )[0] ?? '' ) );
	}

	/** The document number an estimate's own upload carries in its reference, '' when it has none. PURE. */
	public static function est_num( string $source_ref ): string {
		if ( ! preg_match( '/\Aest-(.+)-(?:p[0-9a-f]{10}|transcript)\z/', $source_ref, $m ) || preg_match( '/\Ah[0-9a-f]{10}\z/', $m[1] ) ) {
			return ''; // not an estimate's, or one filed before it had a number
		}
		return $m[1];
	}

	/* ── What ties a photo to a Project ──────────────────────────────────────────────────────────────────── */

	/** Rows of a fixed query over whole-number ids, or null when it could not be read. */
	private static function read( string $sql ): ?array {
		global $wpdb;
		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed SQL over the app's own tables, whole numbers only (each caller).
		return is_array( $rows ) && '' === (string) $wpdb->last_error ? $rows : null;
	}

	/**
	 * The photos added to an estimate: rows [ photo, project, [ writers ], street ]. A photo whose estimate made no
	 * Project has project '' and says who wrote it ([ -1 ]: not known) and on which street. Null when unread.
	 */
	private static function estimate_links( array $ids ): ?array {
		global $wpdb;
		$rows = self::read( "SELECT id, source_ref FROM {$wpdb->prefix}zdz_user_media WHERE source_app = 'estimate-creator' AND id IN (" . implode( ',', array_map( 'intval', $ids ) ) . ')' );
		if ( null === $rows ) {
			return null;
		}
		$num = array();
		foreach ( $rows as $r ) {
			$n = self::est_num( (string) $r['source_ref'] );
			if ( '' !== $n ) {
				$num[ (int) $r['id'] ] = $n;
			}
		}
		if ( ! $num ) {
			return array();
		}
		if ( ! class_exists( 'ZEST_DB' ) || ! method_exists( 'ZEST_DB', 'estimates_table' ) ) {
			return array(); // no Estimates app: its old uploads are of no Project
		}
		$list = array_values( array_unique( $num ) );
		$ph   = implode( ',', array_fill( 0, count( $list ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the Estimates app's own table name; one %s per number.
		$est  = $wpdb->get_results( $wpdb->prepare( 'SELECT id, doc_number, billing_doc_num, created_by, customer_street FROM ' . ZEST_DB::estimates_table() . " WHERE doc_type <> 'invoice' AND ( doc_number IN ({$ph}) OR billing_doc_num IN ({$ph}) ) ORDER BY id ASC", array_merge( $list, $list ) ), ARRAY_A );
		if ( ! is_array( $est ) || '' !== (string) $wpdb->last_error ) {
			return null;
		}
		$of = Zjob_Project::ref_owners( 'estimate', array_column( $est, 'id' ) );
		if ( null === $of ) {
			return null;
		}
		// A number an ordinary estimate carries is that estimate's: a Privacy View account's test of the same number ties nothing.
		$tests = array();
		$real  = array();
		foreach ( class_exists( 'ZJOB_Project_PV_Test' ) ? $est : array() as $e ) {
			try {
				$tests[ (int) $e['id'] ] = ZJOB_Project_PV_Test::of_estimate( (int) $e['id'] ) > 0;
			} catch ( \Throwable $t ) {
				return null;
			}
			if ( ! $tests[ (int) $e['id'] ] ) {
				$real[ (string) $e['doc_number'] ] = $real[ (string) $e['billing_doc_num'] ] = true;
			}
		}
		$by = array(); // number => { projects, writers, street }
		foreach ( $est as $e ) {
			foreach ( array_unique( array( (string) $e['doc_number'], (string) $e['billing_doc_num'] ) ) as $n ) {
				if ( '' === $n || ( ! empty( $tests[ (int) $e['id'] ] ) && isset( $real[ $n ] ) ) ) {
					continue;
				}
				if ( isset( $of[ (int) $e['id'] ] ) ) {
					$by[ $n ]['projects'][ $of[ (int) $e['id'] ] ] = true;
				}
				if ( (int) $e['created_by'] > 0 ) {
					$by[ $n ]['writers'][ (int) $e['created_by'] ] = true;
				}
				$by[ $n ]['street'] = self::street_key( (string) $e['customer_street'] );
			}
		}
		$out = array();
		foreach ( $num as $mid => $n ) {
			$found = array_keys( $by[ $n ]['projects'] ?? array() );
			foreach ( $found as $pid ) {
				$out[] = array( $mid, (string) $pid, array(), '' );
			}
			if ( ! $found ) {
				$out[] = array( $mid, '', array_keys( $by[ $n ]['writers'] ?? array( -1 => true ) ), (string) ( $by[ $n ]['street'] ?? '' ) );
			}
		}
		return $out;
	}

	/**
	 * What ties each photo to a Project: [ photo id => { projects: string[], home, app_unread, guess, placed, est_by,
	 * est_street } ]. `home` is the Project of the home a yard sign stands at ('' when it is a home and nobody knows
	 * whose), null for any other photo. Null when it could not be read.
	 *
	 * @param int[] $ids
	 * @param bool  $placed false for the hourly pass itself: what it decided before is left out
	 */
	public static function links( array $ids, bool $placed = true ): ?array {
		$ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', $ids ), static function ( $i ) {
			return $i > 0;
		} ) ) ), 0, self::MAX_IDS );
		$out = array();
		$new = array();
		foreach ( $ids as $id ) {
			if ( $placed && isset( self::$links[ $id ] ) ) {
				$out[ $id ] = self::$links[ $id ];
				continue;
			}
			$new[]      = $id;
			$out[ $id ] = array( 'projects' => array(), 'home' => null, 'app_unread' => false, 'guess' => false, 'placed' => false, 'est_by' => array(), 'est_street' => '' );
		}
		if ( ! $new ) {
			return $out;
		}
		$in  = implode( ',', $new );
		$add = static function ( int $mid, string $pid ) use ( &$out ): void {
			if ( '' !== $pid && isset( $out[ $mid ] ) && ! in_array( $pid, $out[ $mid ]['projects'], true ) ) {
				$out[ $mid ]['projects'][] = $pid;
			}
		};
		// A person put it on a Project.
		if ( class_exists( 'ZJOB_Project_Media' ) && ZJOB_Project_Media::ready() ) {
			$rows = self::read( 'SELECT media_id, project_id FROM ' . ZJOB_Project_Media::table() . " WHERE removed_at IS NULL AND media_id IN ({$in})" );
			if ( null === $rows ) {
				return null;
			}
			foreach ( $rows as $r ) {
				$add( (int) $r['media_id'], (string) $r['project_id'] );
			}
		}
		// It is on a job of one.
		$guess = array();
		if ( class_exists( 'ZJOB_Media' ) && ZJOB_Media::ready() ) {
			$rows = self::read( 'SELECT media_id, job_id, match_method FROM ' . ZJOB_Media::table() . " WHERE detached_at IS NULL AND confidence = 'confirmed' AND media_id IN ({$in})" );
			$of   = null === $rows ? null : Zjob_Project::of_jobs( array_column( $rows, 'job_id' ) );
			if ( null === $of ) {
				return null;
			}
			foreach ( $rows as $r ) {
				$pid = (string) ( $of[ (int) $r['job_id'] ] ?? '' );
				if ( self::GUESS === (string) $r['match_method'] ) {
					$guess[] = array( (int) $r['media_id'], $pid );
				} else {
					$add( (int) $r['media_id'], $pid );
				}
			}
		}
		// It was added to an estimate.
		$est = self::estimate_links( $new );
		if ( null === $est ) {
			return null;
		}
		foreach ( $est as $e ) {
			if ( '' === $e[1] ) {
				$out[ $e[0] ]['est_by']     = array_map( 'intval', $e[2] );
				$out[ $e[0] ]['est_street'] = $e[3];
			} else {
				$add( $e[0], $e[1] );
			}
		}
		// An app that owns photos says whose they are.
		list( $said, $app_unread ) = self::ask_apps( $new );
		foreach ( $said as $mid => $a ) {
			if ( ! is_int( $mid ) || ! isset( $out[ $mid ] ) || ! is_array( $a ) || ! in_array( $mid, $new, true ) ) {
				continue;
			}
			$pid = is_scalar( $a['project'] ?? '' ) ? (string) ( $a['project'] ?? '' ) : '';
			$pid = ZJOB_Project_Locate::is_id( $pid ) && '0' !== $pid ? $pid : '';
			if ( 'home_sign' === (string) ( $a['kind'] ?? '' ) ) {
				$out[ $mid ]['home'] = $pid;
			} elseif ( 'project' === (string) ( $a['kind'] ?? '' ) ) {
				$add( $mid, $pid );
			}
		}
		$has = array();
		foreach ( $new as $id ) {
			$has[ $id ] = $out[ $id ]['projects'] || null !== $out[ $id ]['home'] || $out[ $id ]['est_by'];
		}
		// Nothing so far: the house the hourly pass found it at, unless the photo is on a job that settles it.
		if ( $placed && class_exists( 'ZJOB_Photo_Places' ) ) {
			$at = self::placed_on( array_keys( array_filter( $has, static function ( $h ) {
				return ! $h;
			} ) ) );
			if ( null === $at ) {
				return null;
			}
			foreach ( $at as $mid => $pid ) {
				$add( $mid, $pid );
				$out[ $mid ]['placed'] = true;
				$has[ $mid ]           = true;
			}
		}
		// Still nothing: the matcher's own guess.
		foreach ( $guess as $g ) {
			if ( empty( $has[ $g[0] ] ) && '' !== $g[1] ) {
				$add( $g[0], $g[1] );
				$out[ $g[0] ]['guess'] = true;
			}
		}
		foreach ( $new as $id ) {
			$out[ $id ]['app_unread'] = $app_unread;
			if ( $placed ) {
				self::$links[ $id ] = $out[ $id ];
			}
		}
		return $out;
	}

	/** The hourly pass's placements for these photos, less those a job's own photo link answers better. Null when unread. */
	private static function placed_on( array $ids ): ?array {
		$at = $ids ? ZJOB_Photo_Places::placed( $ids ) : array();
		if ( ! $at || ! class_exists( 'ZJOB_Media' ) || ! ZJOB_Media::ready() ) {
			return $at;
		}
		$on = self::read( 'SELECT media_id, job_id, confidence, match_method FROM ' . ZJOB_Media::table() . ' WHERE detached_at IS NULL AND media_id IN (' . implode( ',', array_map( 'intval', array_keys( $at ) ) ) . ')' );
		$of = null === $on ? null : Zjob_Project::of_jobs( array_column( $on, 'job_id' ) );
		if ( null === $of ) {
			return null;
		}
		foreach ( $on as $r ) {
			$mid = (int) $r['media_id'];
			if ( isset( $at[ $mid ] ) && ( 'confirmed' === (string) $r['confidence'] || 'geo' !== (string) $r['match_method'] || (string) ( $of[ (int) $r['job_id'] ] ?? '' ) === $at[ $mid ] ) ) {
				unset( $at[ $mid ] );
			}
		}
		return $at;
	}

	/**
	 * Ask the apps that own photos (FILTER): [ answers, unread ]. Unread when an app says it could not read, when one
	 * throws or answers something that is not a list, and when the Route Planner does not sign its answer.
	 */
	private static function ask_apps( array $ids ): array {
		if ( ! function_exists( 'apply_filters' ) ) {
			return array( array(), true );
		}
		try {
			$said = apply_filters( self::FILTER, array(), $ids );
		} catch ( \Throwable $e ) {
			return array( array(), true );
		}
		if ( ! is_array( $said ) ) {
			return array( array(), true );
		}
		$signed = array_map( 'strval', (array) ( $said['answered'] ?? array() ) );
		return array( $said, ! empty( $said['unread'] ) || ! in_array( self::PLANNER, $signed, true ) );
	}

	private static function prime_links( array $links, array $own = array() ): void {
		foreach ( $links as $l ) {
			$own = array_merge( $own, $l['projects'], null !== $l['home'] && '' !== $l['home'] ? array( $l['home'] ) : array() );
		}
		self::prime( $own );
	}

	/** May a Project's panel also read the Route Planner's private photos, to look for its own yard signs' among them? */
	public static function widen( array $project, int $viewer ): bool {
		if ( '' === (string) ( $project['id'] ?? '' ) || $viewer <= 0 || ZJOB_Project_Photos::sees_others( $viewer ) ) {
			return false; // someone who sees everyone's photos reads them already
		}
		if ( self::office( $viewer ) ) {
			return true;
		}
		$own = self::own_ids( $project );
		self::prime( $own );
		return self::tied_any( $viewer, $own );
	}

	/* ── Adding a photo ──────────────────────────────────────────────────────────────────────────────────── */

	/** May this photo be put on this Project at all, whoever asks? */
	public static function may_add( array $row, array $project ): bool {
		return '' === self::add_refusal( $row, $project );
	}

	/** Why not: 'no' (a pick-up photo, or a yard-sign photo at another home), 'unread' (it could not be checked) or ''. */
	public static function add_refusal( array $row, array $project ): string {
		$id = (int) ( $row['id'] ?? 0 );
		if ( $id <= 0 || self::pickup( $row ) ) {
			return 'no';
		}
		$l = self::links( array( $id ) );
		if ( null === $l || ! isset( $l[ $id ] ) ) {
			return 'unread';
		}
		if ( null === $l[ $id ]['home'] ) {
			return self::from_planner( $row ) && $l[ $id ]['app_unread'] ? 'unread' : '';
		}
		return '' !== $l[ $id ]['home'] && in_array( $l[ $id ]['home'], self::own_ids( $project ), true ) ? '' : 'no';
	}

	public static function refusal_words( string $why ): string {
		return 'unread' === $why ? __( 'That could not be checked just now. Try again in a minute.', 'zorderz' ) : __( 'That photo is not one you can add here.', 'zorderz' );
	}

	/* ── Judging rows ────────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * Which of these rows a Project's panel (or a job's list) shows this person: [ kept, unread, some, capped ].
	 *
	 * @param array $rows  media rows with id, photographer_id, privacy, source_app and meta_json
	 * @param array $mine  [ photo id => true ] the caller knows to be this one's own (a job's confirmed photos)
	 * @param array $named [ photo id => true ] whose own words name this one's customer: where such a photo was taken does
	 *                     not make it another Project's; only a person, an app, or an estimate does
	 */
	public static function for_project( array $rows, array $project, int $viewer, array $mine = array(), array $named = array() ): array {
		if ( self::is_admin( $viewer ) ) {
			return array( array_values( $rows ), false, false, false );
		}
		$first = array();
		$ask   = array();
		foreach ( $rows as $r ) {
			if ( (int) ( $r['photographer_id'] ?? 0 ) !== $viewer || self::from_planner( $r ) ) {
				if ( isset( $mine[ (int) $r['id'] ] ) ) {
					$first[] = (int) $r['id'];
				} else {
					$ask[] = (int) $r['id'];
				}
			}
		}
		$ask    = array_values( array_unique( array_merge( $first, $ask ) ) );
		$capped = count( $ask ) > self::MAX_JUDGE;
		$links  = array();
		foreach ( array_chunk( array_slice( $ask, 0, self::MAX_JUDGE ), self::MAX_IDS ) as $part ) {
			$got = self::links( $part );
			if ( null === $got ) {
				$links = null;
				break;
			}
			$links += $got;
		}
		$unread = null === $links;
		$own    = array();
		foreach ( (array) $links as $l ) {
			if ( null !== $l['home'] || $l['projects'] ) {
				$own = self::own_ids( $project );
				self::prime_links( $links, $own );
				break;
			}
		}
		$some = false;
		$kept = array();
		foreach ( $rows as $r ) {
			$id = (int) $r['id'];
			$l  = $unread ? null : ( $links[ $id ] ?? null );
			if ( (int) ( $r['photographer_id'] ?? 0 ) === $viewer ) {
				if ( self::keeps_own( $r, $l, $own, $some ) ) {
					$kept[] = $r;
				}
				continue;
			}
			if ( ! $l || self::pickup( $r ) ) {
				continue;
			}
			if ( null !== $l['home'] ) { // a yard sign at a home: on that home's own Project, for its people and the office
				if ( '' !== $l['home'] && in_array( $l['home'], $own, true ) && ( self::office( $viewer ) || self::tied_any( $viewer, $own ) ) ) {
					$kept[] = $r;
				}
				continue;
			}
			if ( self::from_planner( $r ) ) {
				if ( $l['app_unread'] ) {
					$some = true;
					continue;
				}
				if ( 'private' === (string) ( $r['privacy'] ?? '' ) ) {
					continue;
				}
			}
			if ( isset( $mine[ $id ] ) ) {
				$kept[] = $r;
			} elseif ( ! $l['projects'] && $l['est_by'] ) { // on an estimate that made no Project: its writer's, or this very street's
				if ( in_array( $viewer, $l['est_by'], true ) || ( '' !== $l['est_street'] && $l['est_street'] === self::street_key( (string) ( $project['customer_address'] ?? '' ) ) ) ) {
					$kept[] = $r;
				}
			} elseif ( ! $l['projects'] || ( $l['placed'] && isset( $named[ $id ] ) ) || array_intersect( $l['projects'], $own ) || self::tied_any( $viewer, $l['projects'] ) ) {
				$kept[] = $r;
			}
		}
		return array( $kept, $unread, $some, $capped );
	}

	/** Is a person's own photo shown to them on this Project? Yes, but for a pick-up photo and a sign at another home. */
	private static function keeps_own( array $r, ?array $l, array $own, bool &$some ): bool {
		if ( self::pickup( $r ) ) {
			return false;
		}
		if ( ! self::from_planner( $r ) && ! $l ) {
			return true;
		}
		if ( ! $l ) {
			return false; // the Route Planner's, and whose home it is at is not known
		}
		if ( null !== $l['home'] ) {
			return '' !== $l['home'] && in_array( $l['home'], $own, true );
		}
		if ( $l['app_unread'] && self::from_planner( $r ) ) {
			$some = true;
			return false;
		}
		return true;
	}

	/** Which photos taken around a sign or a walk this person is shown (its own proof is not judged here): [ kept, unread, some ]. */
	public static function for_strip( array $rows, int $viewer ): array {
		if ( self::is_admin( $viewer ) ) {
			return array( array_values( $rows ), false, false );
		}
		$ask = array();
		foreach ( $rows as $r ) {
			if ( (int) ( $r['photographer_id'] ?? 0 ) !== $viewer ) {
				$ask[] = (int) $r['id'];
			}
		}
		$links = $ask ? self::links( $ask ) : array();
		if ( $links ) {
			self::prime_links( $links );
		}
		$some = false;
		$kept = array();
		foreach ( $rows as $r ) {
			if ( (int) ( $r['photographer_id'] ?? 0 ) === $viewer ) {
				$kept[] = $r;
				continue;
			}
			$l = null === $links ? null : ( $links[ (int) $r['id'] ] ?? null );
			// A sign at a home and a photo only the hourly pass placed are nobody else's business here.
			if ( ! $l || self::pickup( $r ) || null !== $l['home'] || $l['placed'] ) {
				continue;
			}
			if ( self::from_planner( $r ) ) {
				if ( $l['app_unread'] ) {
					$some = true;
					continue;
				}
				if ( 'private' === (string) ( $r['privacy'] ?? '' ) ) {
					continue;
				}
			}
			if ( self::tied_any( $viewer, $l['projects'] ) ) {
				$kept[] = $r;
			}
		}
		return array( $kept, null === $links, $some );
	}

	/* ── Saying what could not be checked ────────────────────────────────────────────────────────────────── */

	/**
	 * What a panel says when some photos were held back because they could not be checked; '' when nothing was.
	 *
	 * @param string $what 'photo' | 'document' | 'added' | 'job' | 'record'
	 */
	public static function unchecked_reason( bool $unread, bool $some, string $what = 'photo', bool $strip = false, bool $capped = false ): string {
		if ( $unread ) {
			if ( $strip ) {
				return __( 'Which project each photo here belongs to could not be checked just now, so only its proof and your own are shown.', 'zorderz' );
			}
			if ( 'document' === $what ) {
				return __( 'Which project each document here belongs to could not be checked just now, so only your own are shown.', 'zorderz' );
			}
			$say = array(
				'added'  => __( 'The photos added here could not be checked just now, so only your own are shown.', 'zorderz' ),
				'job'    => __( 'The photos on this job could not be checked just now, so only your own are shown.', 'zorderz' ),
				'record' => __( 'The photos on this project\'s jobs could not be checked just now, so only your own are shown.', 'zorderz' ),
			);
			$s = $say[ $what ] ?? __( 'Which project each photo here belongs to could not be checked just now, so only your own are shown.', 'zorderz' );
			// Said only where someone has such photos.
			return function_exists( 'has_filter' ) && has_filter( self::FILTER ) ? $s . ' ' . __( 'Your sign and trailer photos are left out too.', 'zorderz' ) : $s;
		}
		if ( $capped ) {
			$say = array(
				'job'    => __( 'There are more photos on this job than can be checked at once, so some are not shown.', 'zorderz' ),
				'record' => __( 'There are more photos on this project\'s jobs than can be checked at once, so some are not shown.', 'zorderz' ),
			);
			return $say[ $what ] ?? __( 'There are more photos here than can be checked at once, so some are not shown.', 'zorderz' );
		}
		if ( $some ) {
			return 'document' === $what ? __( 'Some documents here could not be checked just now, so they are not shown.', 'zorderz' ) : __( 'Some photos here could not be checked just now, so they are not shown.', 'zorderz' );
		}
		return '';
	}

	/** What a list says when it could not be read at all. */
	public static function read_failed( string $what ): string {
		if ( 'counts' === $what ) {
			return __( 'The photos on this project\'s jobs could not all be counted just now.', 'zorderz' );
		}
		return 'record' === $what ? __( 'The photos on this project\'s jobs could not be read just now.', 'zorderz' ) : __( 'The photos on this job could not be read just now.', 'zorderz' );
	}
}
