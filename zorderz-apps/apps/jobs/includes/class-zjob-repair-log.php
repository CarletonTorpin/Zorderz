<?php
/**
 * ZJOB_Repair_Log — "Log a repair": a repair somebody did in the field becomes a Project of their own.
 *
 * THE SWITCH. Off until the business turns it on (Settings → Zorderz Jobs, option zjob_log_repair = 1, or an Identity
 * Pack), then for everyone the tier ladder lets work in the app (viewer and up); the filter `zjob_log_repair_allowed` may
 * narrow it per person. Never the shared device or Privacy View. At most PER_DAY a day per person.
 *
 * TWO WAYS TO SAY IT (assets/js/part-repair.js)
 *   from photos   the person's own photos of today, in visits; the server reads where they were taken and offers the
 *                 houses near them the business has worked at, by their street and never by a name; else the street is typed.
 *   typed         whose house it is, its street, and what needs fixing.
 * A page sends the ids of photos and the key of a house; where a photo was taken, whose it is, and whether that house is
 * near it are read here again.
 *
 * WHAT IT MAKES. A Project created by the person (so it is theirs: the creator is a `related` tie), carrying their own
 * initials as its salesperson code, a `repair` reference (the Projects list shows it under the business's "service
 * and repairs" kind when one is named: ZJOB_Project_Types::repair_type), the street, the photos, the sharpest place they
 * were taken at, and the words of what was done, with every access code sealed.
 * What was repaired and what was done are the business's own lists (options zjob_repair_products, zjob_repair_work:
 * slug => label), on the same settings page; a business without them types it.
 *
 * JOINING THE ORIGINAL JOB. Automatic only when BOTH hold, checked on the server from the person's own photos:
 *   1. the confirmed street's key (addr_key) is that of a house the business has worked at, and
 *   2. a photo with a KNOWN accuracy no vaguer than the geocoder's usable accuracy is at that house (ZDZ_Geocoder::
 *      same_property 'match'). A photo with no accuracy never joins by itself.
 * And that house belongs to exactly one home. Then the repair keeps the Project it follows (`joined_to`, the home's newest
 * one that is no repair), and stands on that home's card. Otherwise it stays on its own card and says why to an
 * administrator (decide_join), who can join it by hand to a house with that street, or near its photos.
 *
 * Joining never widens what the person sees: their ties are on the repair Project only.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Repair_Log {

	const OPTION     = 'zjob_log_repair';
	const OPT_READY  = 'zjob_repairs_ready';
	const SCHEMA     = 2; // kept in OPT_READY
	const OPT_PRODUCTS = 'zjob_repair_products';
	const OPT_WORK     = 'zjob_repair_work';
	const PER_DAY    = 20;
	const MAX_NAME   = 120;
	const MAX_ADDR   = 200;
	const MAX_WHAT   = 600;
	const MAX_NOTE   = 200;
	const MAX_PHOTOS = 6;
	const MAX_HOUSES = 3;     // houses offered near the photos
	const DAY_PHOTOS = 200;   // photos of one day looked at
	const MAX_KINDS  = 40;    // entries of each of the business's lists
	const MAX_SLUG   = 24;    // letters of an entry's slug: every one of a list fits into the column `work`
	const VISIT_GAP  = 3600;  // photos more than an hour apart are two visits
	const VISIT_M    = 200.0; // ... or more than 200 m apart

	/** English street words, read the same way whichever is written (a key, never shown). */
	const SUFFIX = array(
		'street' => 'st', 'avenue' => 'ave', 'av' => 'ave', 'road' => 'rd', 'drive' => 'dr', 'lane' => 'ln', 'court' => 'ct',
		'place' => 'pl', 'boulevard' => 'blvd', 'circle' => 'cir', 'terrace' => 'ter', 'parkway' => 'pkwy', 'highway' => 'hwy',
		'way' => 'way', 'trail' => 'trl', 'north' => 'n', 'south' => 's', 'east' => 'e', 'west' => 'w',
	);

	public static function init(): void {
		add_action( 'wp_ajax_zjob_log_repair', array( __CLASS__, 'ajax' ) );
		add_action( 'wp_ajax_zjob_repair_photos', array( __CLASS__, 'ajax_photos' ) );
		add_action( 'wp_ajax_zjob_repair_houses', array( __CLASS__, 'ajax_houses' ) );
		add_action( 'wp_ajax_zjob_repair_join', array( __CLASS__, 'ajax_join' ) );
		add_filter( 'zdz_project_sp_code', array( __CLASS__, 'sp_code_for_project' ), 10, 2 );
		// No _nopriv variants.
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zjob_project_repairs';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta( "CREATE TABLE {$t} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			project_id VARCHAR(40) NOT NULL DEFAULT '',
			user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			sp_code VARCHAR(8) NOT NULL DEFAULT '',
			street VARCHAR(200) NOT NULL DEFAULT '',
			addr_key VARCHAR(180) NOT NULL DEFAULT '',
			product VARCHAR(40) NOT NULL DEFAULT '',
			work VARCHAR(1000) NOT NULL DEFAULT '',
			media_ids VARCHAR(255) NOT NULL DEFAULT '',
			fix_lat DECIMAL(10,7) NULL DEFAULT NULL,
			fix_lng DECIMAL(10,7) NULL DEFAULT NULL,
			fix_acc FLOAT NULL DEFAULT NULL,
			join_why VARCHAR(24) NOT NULL DEFAULT '',
			joined_to VARCHAR(40) NOT NULL DEFAULT '',
			joined_by VARCHAR(8) NOT NULL DEFAULT '',
			said TEXT NULL,
			created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY project_id (project_id),
			KEY addr_key (addr_key),
			KEY joined_to (joined_to)
		) " . $wpdb->get_charset_collate() . ';' );
		$cols = array_map( 'strval', (array) $wpdb->get_col( "DESCRIBE `{$t}`", 0 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the class's own table.
		if ( ! array_diff( array( 'joined_to', 'joined_by', 'said' ), $cols ) ) {
			update_option( self::OPT_READY, self::SCHEMA );
		} else {
			error_log( 'Zorderz Jobs: the table of logged repairs is not up to date yet.' );
		}
	}

	/** Is there a table of logged repairs? */
	public static function ready(): bool {
		return function_exists( 'get_option' ) && 1 <= (int) get_option( self::OPT_READY, 0 );
	}

	/** Has it every column of today? Only then is one logged, or a join read. */
	public static function current(): bool {
		return function_exists( 'get_option' ) && self::SCHEMA <= (int) get_option( self::OPT_READY, 0 );
	}

	/* ── Who ─────────────────────────────────────────────────────────────────────────────────────────────── */

	public static function on(): bool {
		return function_exists( 'get_option' ) && 1 === (int) get_option( self::OPTION, 0 );
	}

	/** May this person log a repair? The switch, never the shared device or Privacy View, viewer tier or above. */
	public static function can( int $uid ): bool {
		if ( $uid <= 0 || ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $uid ) )
			|| ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) ) ) {
			return false;
		}
		$ok = self::on();
		if ( $ok ) {
			$ok = class_exists( 'ZDZ_Capabilities' ) && in_array( (string) ZDZ_Capabilities::tier_of( $uid ), array( 'viewer', 'staff', 'admin' ), true );
		}
		return (bool) ( function_exists( 'apply_filters' ) ? apply_filters( 'zjob_log_repair_allowed', $ok, $uid ) : $ok ) && $ok;
	}

	/** The business's lists: slug => label (Core: none). */
	public static function products(): array {
		return self::list_option( self::OPT_PRODUCTS );
	}

	public static function work_kinds(): array {
		return self::list_option( self::OPT_WORK );
	}

	private static function list_option( string $name ): array {
		$raw = function_exists( 'get_option' ) ? get_option( $name, array() ) : array();
		return self::clean_list( function_exists( 'apply_filters' ) ? apply_filters( $name, $raw ) : $raw );
	}

	/**
	 * A list to choose from, as slug => label: from lines ("gate = Gate", or a label alone, its slug made from it), from
	 * slug => label, or from a list of { slug, label } or of labels. No slug stands for two labels. PURE.
	 */
	public static function clean_list( $raw ): array {
		$rows = array();
		if ( is_string( $raw ) ) {
			foreach ( (array) preg_split( '/\R/', $raw ) as $line ) {
				$parts  = explode( '=', (string) $line, 2 );
				$rows[] = isset( $parts[1] ) ? $parts : array( '', $parts[0] );
			}
		} else {
			$named = is_array( $raw ) && array_keys( $raw ) !== range( 0, count( $raw ) - 1 );
			foreach ( is_array( $raw ) ? $raw : array() as $k => $v ) {
				$rows[] = is_array( $v ) ? array( $v['slug'] ?? ( $named ? $k : '' ), $v['label'] ?? '' ) : array( $named ? $k : '', $v );
			}
		}
		$out = array();
		foreach ( $rows as $r ) {
			$label = is_scalar( $r[1] ) ? self::line( strip_tags( (string) $r[1] ), 80 ) : '';
			$given = is_scalar( $r[0] ) ? trim( (string) $r[0] ) : '';
			if ( '' === $label || count( $out ) >= self::MAX_KINDS ) {
				continue;
			}
			$slug = '' !== $given ? preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $given ) ) : trim( (string) preg_replace( '/[^a-z0-9]+/', '_', strtolower( $label ) ), '_' );
			$slug = trim( substr( (string) $slug, 0, self::MAX_SLUG ), '_' );
			if ( '' === $slug || ( '' === $given && isset( $out[ $slug ] ) ) ) {
				$slug = 'k' . substr( md5( $label ), 0, 10 ); // letters of another script, or two labels that begin alike
			}
			$out[ $slug ] = $label;
		}
		return $out;
	}

	/* ── Pure helpers ────────────────────────────────────────────────────────────────────────────────────── */

	/** One typed field: no control characters, one line, at most $max characters. PURE. */
	public static function line( string $v, int $max ): string {
		$v = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $v ) );
		$v = (string) preg_replace( '/\s{2,}/', ' ', $v );
		return function_exists( 'mb_substr' ) ? mb_substr( $v, 0, $max ) : substr( $v, 0, $max );
	}

	/**
	 * A street's key: the first part of the address that starts with a house number, lower case, without a unit,
	 * street words read one way, ending at the street type. '' when there is no house number. PURE; a business in
	 * another jurisdiction may refine it (`zjob_addr_key`).
	 */
	public static function addr_key( string $address ): string {
		$key = '';
		foreach ( preg_split( '/[,\r\n]+/', $address ) as $piece ) {
			$street = strtolower( trim( (string) $piece ) );
			$street = (string) preg_replace( '/\s*#\s*[\w-]+\s*$/u', '', $street );
			$street = (string) preg_replace( '/\s+(?:apt|unit|ste|suite|no)\.?\s*#?\s*(?:[\w-]*\d[\w-]*|[a-z])\s*$/u', '', $street );
			$street = (string) preg_replace( '/[^\p{L}\p{N}\s]+/u', ' ', $street );
			$words  = array_values( array_filter( (array) preg_split( '/\s+/', trim( $street ) ), 'strlen' ) );
			if ( count( $words ) < 2 || ! preg_match( '/^\d/u', $words[0] ) ) {
				continue;
			}
			$out  = array( $words[0] );
			$ends = array_merge( array_keys( self::SUFFIX ), array_values( self::SUFFIX ) );
			$dirs = array( 'n', 's', 'e', 'w', 'north', 'south', 'east', 'west' );
			$n    = count( $words );
			for ( $i = 1; $i < $n; $i++ ) {
				$w     = $words[ $i ];
				$out[] = self::SUFFIX[ $w ] ?? $w;
				if ( $i >= 2 && in_array( $w, $ends, true ) && ! in_array( $w, $dirs, true ) ) {
					if ( $i + 2 === $n && in_array( $words[ $i + 1 ], $dirs, true ) ) {
						$out[] = self::SUFFIX[ $words[ $i + 1 ] ] ?? $words[ $i + 1 ];
					}
					break; // the street type ends the street; what follows is the town
				}
			}
			$key = function_exists( 'mb_substr' ) ? mb_substr( implode( ' ', $out ), 0, 180 ) : substr( implode( ' ', $out ), 0, 180 );
			break;
		}
		return function_exists( 'apply_filters' ) ? (string) apply_filters( 'zjob_addr_key', $key, $address ) : $key;
	}

	/** Visits: photos (newest first) in runs no more than an hour and 200 m apart. PURE. */
	public static function visits( array $photos ): array {
		$out  = array();
		$cur  = null;
		$prev = null;
		foreach ( $photos as $p ) {
			$t   = strtotime( (string) $p['at'] . ' UTC' );
			$new = null === $prev
				|| abs( $prev['t'] - $t ) > self::VISIT_GAP
				|| ( null !== $prev['lat'] && null !== ( $p['lat'] ?? null )
					&& self::dist_m( (float) $prev['lat'], (float) $prev['lng'], (float) $p['lat'], (float) $p['lng'] ) > self::VISIT_M );
			if ( $new ) {
				if ( $cur ) {
					$out[] = $cur;
				}
				$cur = array( 'from' => (string) $p['at'], 'to' => (string) $p['at'], 'media_ids' => array() );
			}
			$cur['media_ids'][] = (int) $p['media_id'];
			$cur['from']        = (string) $p['at']; // newest first: the last one seen is the earliest
			$prev               = array( 't' => $t, 'lat' => $p['lat'] ?? null, 'lng' => $p['lng'] ?? null );
		}
		if ( $cur ) {
			$out[] = $cur;
		}
		return $out;
	}

	public static function dist_m( float $a_lat, float $a_lng, float $b_lat, float $b_lng ): float {
		if ( class_exists( 'ZDZ_Geocoder' ) && method_exists( 'ZDZ_Geocoder', 'distance_m' ) ) {
			return (float) ZDZ_Geocoder::distance_m( $a_lat, $a_lng, $b_lat, $b_lng );
		}
		$r  = 6371000.0;
		$p1 = deg2rad( $a_lat );
		$p2 = deg2rad( $b_lat );
		$dp = deg2rad( $b_lat - $a_lat );
		$dl = deg2rad( $b_lng - $a_lng );
		$h  = sin( $dp / 2 ) ** 2 + cos( $p1 ) * cos( $p2 ) * sin( $dl / 2 ) ** 2;
		return 2 * $r * asin( min( 1.0, sqrt( $h ) ) );
	}

	/** The geocoder's verdict for one photo point at one house point. */
	private static function verdict( array $p, array $hp ): string {
		if ( class_exists( 'ZDZ_Geocoder' ) && method_exists( 'ZDZ_Geocoder', 'same_property' ) ) {
			$v = ZDZ_Geocoder::same_property( (float) $p['lat'], (float) $p['lng'], (float) $hp[0], (float) $hp[1], null === $p['acc'] ? null : (float) $p['acc'] );
			return (string) $v['verdict'];
		}
		if ( null !== $p['acc'] && $p['acc'] > self::usable_acc() ) {
			return 'too_vague';
		}
		return self::dist_m( (float) $p['lat'], (float) $p['lng'], (float) $hp[0], (float) $hp[1] ) <= 120.0 ? 'match' : 'elsewhere';
	}

	public static function usable_acc(): float {
		return class_exists( 'ZDZ_Geocoder' ) && defined( 'ZDZ_Geocoder::USABLE_ACCURACY_M' ) ? (float) constant( 'ZDZ_Geocoder::USABLE_ACCURACY_M' ) : 75.0;
	}

	/**
	 * The joining rule, on the server's own reading of the photos. PURE over its inputs.
	 *
	 * @param array  $pts     the person's chosen photos' points: [ { lat, lng, acc|null } ]
	 * @param string $address the street the person confirmed
	 * @param array  $houses  addr_key => { points: [[lat, lng], …], homes: [ home => the Project to follow there ] }
	 * @return array{to:string,why:string,fix:?array} to: the Project it follows, '' when it stays on its own; why: ''
	 *         (joined) | no_fix | no_accuracy | vague | no_street | no_house | far | no_home | two_homes
	 */
	public static function decide_join( array $pts, string $address, array $houses ): array {
		$no    = static function ( string $why ): array {
			return array( 'to' => '', 'why' => $why, 'fix' => null );
		};
		$key   = self::addr_key( $address );
		$house = ( '' !== $key && isset( $houses[ $key ] ) && is_array( $houses[ $key ] ) ) ? $houses[ $key ] : null;
		if ( ! $pts ) {
			return $no( 'no_fix' );
		}
		$known = array_values( array_filter( $pts, static function ( $p ) {
			return null !== ( $p['acc'] ?? null );
		} ) );
		if ( ! $known ) {
			return $no( 'no_accuracy' );
		}
		$usable = self::usable_acc();
		$good   = array_values( array_filter( $known, static function ( $p ) use ( $usable ) {
			return (float) $p['acc'] <= $usable;
		} ) );
		if ( ! $good ) {
			return $no( 'vague' );
		}
		if ( '' === $key ) {
			return $no( 'no_street' );
		}
		if ( ! $house ) {
			return $no( 'no_house' );
		}
		$fix = null;
		foreach ( $good as $p ) {
			foreach ( (array) ( $house['points'] ?? array() ) as $hp ) {
				if ( 'match' === self::verdict( $p, (array) $hp ) && ( ! $fix || $p['acc'] < $fix['acc'] ) ) {
					$fix = $p;
				}
			}
		}
		if ( ! $fix ) {
			return $no( 'far' );
		}
		$homes = array_values( array_filter( array_map( 'strval', (array) ( $house['homes'] ?? array() ) ), 'strlen' ) );
		if ( ! $homes ) {
			return $no( 'no_home' );
		}
		if ( count( $homes ) > 1 ) {
			return $no( 'two_homes' );
		}
		return array( 'to' => $homes[0], 'why' => '', 'fix' => $fix );
	}

	/** Why a repair stayed on its own, in words. */
	public static function why_words( string $why ): string {
		$map = array(
			'typed'       => __( 'It was typed, without photos that say where.', 'zorderz' ),
			'no_fix'      => __( 'The photos have no location.', 'zorderz' ),
			'no_accuracy' => __( 'The photos\' location has no accuracy, so it cannot place the house by itself.', 'zorderz' ),
			'vague'       => __( 'The photos\' location is too rough to place the house.', 'zorderz' ),
			'no_street'   => __( 'The street has no house number.', 'zorderz' ),
			'no_house'    => __( 'No earlier work is known at that street.', 'zorderz' ),
			'far'         => __( 'The photos were not taken at that house.', 'zorderz' ),
			'no_home'     => __( 'That house has no customer record yet.', 'zorderz' ),
			'two_homes'   => __( 'More than one customer is recorded at that house.', 'zorderz' ),
		);
		return $map[ $why ] ?? '';
	}

	/** "Repair: <what> - <work>. <note>" from the business's lists, or the typed words. PURE but for the lists. */
	public static function note_text( string $product, array $work, string $note ): string {
		$p      = self::products();
		$w      = self::work_kinds();
		$labels = array();
		foreach ( $work as $k ) {
			if ( isset( $w[ $k ] ) ) {
				$labels[] = $w[ $k ];
			}
		}
		$what = $p[ $product ] ?? __( 'Repair', 'zorderz' );
		$s    = __( 'Repair:', 'zorderz' ) . ' ' . $what . ( $labels ? ' - ' . implode( ', ', $labels ) : '' ) . '.';
		return '' !== trim( $note ) ? $s . ' ' . trim( $note ) : $s;
	}

	/* ── Whose it is ─────────────────────────────────────────────────────────────────────────────────────── */

	/** The person's initials (their salesperson code), or ''. */
	public static function initials( int $uid ): string {
		$c = class_exists( 'ZJOB_Scope' ) ? ZJOB_Scope::sp_codes_for( $uid ) : array();
		return $c ? (string) $c[0] : '';
	}

	/** zdz_project_sp_code: a logged repair's Project carries its person's initials. */
	public static function sp_code_for_project( $code, $item ) {
		if ( '' !== (string) $code || ! self::ready() || ! is_array( $item ) ) {
			return $code;
		}
		global $wpdb;
		$c = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT sp_code FROM ' . self::table() . ' WHERE project_id = %s', (string) ( $item['id'] ?? '' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name; the id is a placeholder.
		return '' !== $c ? $c : $code;
	}

	/* ── The person's photos of today ───────────────────────────────────────────────────────────────────── */

	/** Today on the site's clock, as [ from, to ). */
	private static function today(): array {
		$d = substr( (string) current_time( 'mysql' ), 0, 10 );
		return array( $d . ' 00:00:00', gmdate( 'Y-m-d', (int) strtotime( $d . ' 12:00:00 UTC' ) + 86400 ) . ' 00:00:00' );
	}

	/**
	 * Today's photos of this person, their own and never a document, newest first: { photos, visits }. A photo is
	 * { media_id, thumb, at, fix: good | vague | unknown | none, on }: `on` is the code of the logged repair it is on already.
	 * Null when they could not be read.
	 */
	public static function photos_today( int $uid ): ?array {
		global $wpdb;
		list( $from, $to ) = self::today();
		$rows = $uid > 0 ? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}zdz_user_media WHERE user_id = %d AND media_type = 'photo' AND COALESCE( captured_at, created_at ) >= %s AND COALESCE( captured_at, created_at ) < %s ORDER BY COALESCE( captured_at, created_at ) DESC, id DESC LIMIT %d", $uid, $from, $to, self::DAY_PHOTOS ), ARRAY_A ) : array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a fixed table name.
		if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
			return null;
		}
		$rows = array_values( array_filter( $rows, static function ( $r ) {
			return ! ZJOB_Project_Photos::is_document( $r );
		} ) );
		$on = self::codes_of_photos( array_column( $rows, 'id' ) );
		if ( null === $on ) {
			return null;
		}
		$photos = array();
		foreach ( $rows as $r ) {
			$has      = ZJOB_Project_Locate::is_point( $r['gps_lat'], $r['gps_lng'] );
			$photos[] = array(
				'media_id' => (int) $r['id'],
				'thumb'    => ZJOB_Project_Photos::urls_for( $r, $uid )[1],
				'at'       => (string) ( $r['captured_at'] ? $r['captured_at'] : $r['created_at'] ),
				'fix'      => ZJOB_Installs::fix_word( $has ? array( 'acc' => ZJOB_Installs::accuracy_of( (string) $r['meta_json'] ) ) : null ),
				'on'       => (string) ( $on[ (int) $r['id'] ] ?? '' ),
				'lat'      => $has ? (float) $r['gps_lat'] : null,
				'lng'      => $has ? (float) $r['gps_lng'] : null,
			);
		}
		$visits = self::visits( $photos );
		return array(
			'visits' => $visits,
			'photos' => array_map( static function ( $p ) {
				return array_diff_key( $p, array( 'lat' => 1, 'lng' => 1 ) ); // the page is not told where
			}, $photos ),
		);
	}

	/** Which of these photos are on a logged repair already: photo id => the Project's code. Null when unread. */
	private static function codes_of_photos( array $ids ): ?array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids || ! ZJOB_Project_Media::ready() || ! self::ready() ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own tables; whole numbers only.
		$rows = $wpdb->get_results( 'SELECT l.media_id, wi.human_code FROM ' . ZJOB_Project_Media::table() . ' l JOIN ' . self::table() . ' r ON r.project_id = l.project_id JOIN ' . Zdz_Flow_DB::work_items() . ' wi ON wi.id = l.project_id WHERE l.removed_at IS NULL AND l.media_id IN (' . implode( ',', $ids ) . ')', ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
			return null;
		}
		return array_column( $rows, 'human_code', 'media_id' );
	}

	/* ── The house ──────────────────────────────────────────────────────────────────────────────────────── */

	/** A house's key for the page: made from its street, never the street itself. */
	public static function house_key( string $addr_key ): string {
		return '' === $addr_key ? '' : 'h' . substr( hash( 'sha256', 'zjob-house|' . $addr_key ), 0, 20 );
	}

	/**
	 * May this person be shown this house's street? An administrator; whoever may open a Project or a job there; or somebody
	 * whose own photo, with a known and usable accuracy, was taken at it.
	 */
	private static function may_be_told( array $house, array $verdict, int $uid ): bool {
		if ( self::is_admin( $uid ) || ( 'match' === $verdict['verdict'] && null !== $verdict['acc'] && $verdict['acc'] <= self::usable_acc() ) ) {
			return true;
		}
		foreach ( array_keys( (array) $house['projects'] ) as $pid ) {
			$p = Zjob_Project::get( (string) $pid );
			if ( $p && Zjob_Project_Visibility::may_view_project( $uid, $p ) ) {
				return true;
			}
		}
		foreach ( (array) $house['jobs'] as $job ) {
			if ( class_exists( 'ZJOB_Scope' ) && ZJOB_Scope::can_see( $uid, $job ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The houses near a person's own photos that the business has worked at, the likeliest first: { houses: [ { key, street,
	 * verdict, distance_m } ], more (near houses this person may not be told of), fix, fix_m }. Null when unread.
	 */
	public static function houses_for( int $uid, array $media_ids ): ?array {
		$pts = ZJOB_Installs::own_photo_points( $uid, $media_ids );
		if ( null === $pts ) {
			return null;
		}
		$fix = ZJOB_Installs::best_fix( $pts );
		$out = array( 'houses' => array(), 'more' => 0, 'fix' => ZJOB_Installs::fix_word( $fix ), 'fix_m' => $fix && null !== $fix['acc'] ? (int) round( $fix['acc'] ) : null );
		$all = $pts ? ZJOB_Installs::houses_worked_at( $pts ) : array();
		if ( null === $all ) {
			return null;
		}
		foreach ( $all as $h ) {
			$v = ZJOB_Installs::verdict_for( $h, $pts );
			if ( 'elsewhere' === $v['verdict'] ) {
				continue;
			}
			if ( ! self::may_be_told( $h, $v, $uid ) ) {
				$out['more']++;
				continue;
			}
			$out['houses'][] = array( 'key' => self::house_key( (string) $h['addr_key'] ), 'street' => ZJOB_Installs::street_line( (string) $h['address'] ), 'verdict' => $v['verdict'], 'distance_m' => (int) round( $v['distance_m'] ) );
		}
		$rank = array( 'match' => 0, 'nearby' => 1, 'too_vague' => 2 );
		usort( $out['houses'], static function ( $a, $b ) use ( $rank ) {
			return array( $rank[ $a['verdict'] ] ?? 3, $a['distance_m'] ) <=> array( $rank[ $b['verdict'] ] ?? 3, $b['distance_m'] );
		} );
		$out['houses'] = array_slice( $out['houses'], 0, self::MAX_HOUSES );
		return $out;
	}

	/**
	 * The homes at a street: [ home => the Project a repair there follows ], from the Projects at the house and every other
	 * one whose address has that key. A home is a homeowner's own Projects at that street; one whose homeowner nobody
	 * knows is a home by itself. Repairs and tests are no homes. Null when unread.
	 */
	public static function homes_at( string $addr_key, array $more = array() ): ?array {
		$rows = ZJOB_Project_Locate::by_number( ZJOB_Project_Locate::house_num( $addr_key ) );
		$near = ZJOB_Project_Locate::rows( array_map( 'strval', $more ) );
		if ( null === $rows || null === $near ) {
			return null;
		}
		$at = array();
		foreach ( array_merge( array_values( $rows ), array_values( $near ) ) as $r ) {
			if ( empty( $r['is_test'] ) && self::addr_key( (string) $r['address'] ) === $addr_key ) {
				$at[ (string) $r['project_id'] ] = $r;
			}
		}
		$at    = array_diff_key( $at, self::records( array_keys( $at ) ) );
		$homes = array();
		foreach ( $at as $pid => $r ) {
			$home = '' !== (string) $r['home_key'] ? (string) $r['home_key'] : 'p' . $pid;
			if ( ! isset( $homes[ $home ] ) || (string) $r['begun_at'] > (string) $at[ $homes[ $home ] ]['begun_at'] ) {
				$homes[ $home ] = (string) $pid;
			}
		}
		return $homes;
	}

	/* ── Saying it ──────────────────────────────────────────────────────────────────────────────────────── */

	/** May this person log one now? A WP_Error when not. */
	private static function may_log( int $uid ) {
		if ( ! self::can( $uid ) ) {
			return new WP_Error( 'zjob_repair_off', __( 'Logging a repair is not on for your account.', 'zorderz' ) );
		}
		if ( ! self::current() || ! class_exists( 'Zjob_Project' ) ) {
			return new WP_Error( 'zjob_repair_write', __( 'Repairs cannot be saved yet. Reload in a moment.', 'zorderz' ) );
		}
		if ( self::used( $uid ) >= self::PER_DAY ) {
			/* translators: %d: how many repairs a day */
			return new WP_Error( 'zjob_repair_many', sprintf( __( 'That is %d repairs logged today. Ask an administrator if more are needed.', 'zorderz' ), self::PER_DAY ) );
		}
		return true;
	}

	private static function used( int $uid, bool $one_more = false ): int {
		$key  = 'zjob_repairs_' . $uid . '_' . str_replace( '-', '', substr( (string) current_time( 'mysql' ), 0, 10 ) );
		$used = (int) get_transient( $key );
		if ( $one_more ) {
			set_transient( $key, $used + 1, 86400 );
		}
		return $used;
	}

	/** What was repaired and what was done, checked against the business's own lists: { product, work } or a WP_Error. */
	private static function what( array $in ) {
		$products = self::products();
		$kinds    = self::work_kinds();
		$product  = sanitize_key( (string) ( $in['product'] ?? '' ) );
		$work     = array_values( array_intersect( array_map( 'strval', array_keys( $kinds ) ), array_map( 'sanitize_key', (array) ( $in['work'] ?? array() ) ) ) );
		if ( $products && ! isset( $products[ $product ] ) ) {
			return new WP_Error( 'zjob_repair_missing', __( 'Tap what you repaired.', 'zorderz' ) );
		}
		if ( $kinds && ! $work ) {
			return new WP_Error( 'zjob_repair_missing', __( 'Tap what you did.', 'zorderz' ) );
		}
		return array( 'product' => isset( $products[ $product ] ) ? $product : '', 'work' => $work );
	}

	private static function too_long( string $what ) {
		if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $what, 'UTF-8' ) : strlen( $what ) ) <= self::MAX_WHAT ) {
			return null;
		}
		/* translators: %d: a number of characters */
		return new WP_Error( 'zjob_repair_long', sprintf( __( 'Keep what was repaired under %d characters.', 'zorderz' ), self::MAX_WHAT ) );
	}

	/** A repair's own origin id: the page's token makes the same press sent twice the same repair. */
	private static function origin( int $uid, string $token ): string {
		return 'r' . $uid . '-' . ( preg_match( '/^[a-z0-9]{8,32}$/', $token ) ? $token : gmdate( 'YmdHis' ) . '-' . wp_rand( 100, 999 ) );
	}

	/** The answer to a press that went through before (its reply was lost on the way), or null. */
	private static function done_before( int $uid, array $in ): ?array {
		$token = (string) ( $in['token'] ?? '' );
		$pid   = '' !== $token ? Zjob_Project::find_by_origin( 'repair', self::origin( $uid, $token ) ) : '';
		$rec   = '' !== $pid ? ( self::records( array( $pid ) )[ $pid ] ?? null ) : null;
		return $rec ? array( 'project_id' => $pid, 'joined' => '' !== (string) $rec['joined_to'], 'why' => self::why_words( (string) $rec['join_why'] ) ) : null;
	}

	/**
	 * Log a repair by typing it. $in: customer, street, what, token. Everything is checked here.
	 *
	 * @return array|WP_Error { project_id, joined, why }
	 */
	public static function log( int $uid, array $in ) {
		$may      = self::may_log( $uid );
		$customer = self::line( (string) ( $in['customer'] ?? '' ), self::MAX_NAME );
		$street   = self::line( (string) ( $in['street'] ?? '' ), self::MAX_ADDR );
		$what     = trim( (string) ( $in['what'] ?? '' ) );
		if ( true !== $may ) {
			return $may;
		}
		$done = self::done_before( $uid, $in );
		if ( $done ) {
			return $done;
		}
		if ( '' === $customer || '' === $street || '' === $what ) {
			return new WP_Error( 'zjob_repair_missing', __( 'Say whose house it is, its street address, and what needs fixing.', 'zorderz' ) );
		}
		$long = self::too_long( $what );
		return $long ? $long : self::make( $uid, $customer, $street, array( 'said' => $what, 'join_why' => 'typed', 'token' => (string) ( $in['token'] ?? '' ) ) );
	}

	/**
	 * Log a repair from the person's own photos of today. $in: media_ids[], house (a key of houses_for(), or ''), street,
	 * customer, product, work[], what (where the business has no lists), note, token. Everything is checked again here.
	 *
	 * @return array|WP_Error { project_id, joined, why }
	 */
	public static function log_photos( int $uid, array $in ) {
		$may = self::may_log( $uid );
		if ( true !== $may ) {
			return $may;
		}
		$done = self::done_before( $uid, $in );
		if ( $done ) {
			return $done;
		}
		$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) ( $in['media_ids'] ?? array() ) ), static function ( $i ) {
			return $i > 0;
		} ) ) );
		if ( ! $ids ) {
			return new WP_Error( 'zjob_repair_missing', __( 'Pick at least one of your photos.', 'zorderz' ) );
		}
		if ( count( $ids ) > self::MAX_PHOTOS ) {
			/* translators: %d: how many photos */
			return new WP_Error( 'zjob_repair_photos', sprintf( __( 'Pick at most %d photos.', 'zorderz' ), self::MAX_PHOTOS ) );
		}
		$unread = new WP_Error( 'zjob_repair_read', __( 'Your photos, or the houses near them, could not be read just now. Try again.', 'zorderz' ) );
		$day    = self::photos_today( $uid );
		$pts    = $day ? ZJOB_Installs::own_photo_points( $uid, $ids ) : null;
		$houses = $pts ? ZJOB_Installs::houses_worked_at( $pts ) : ( null === $pts ? null : array() );
		if ( null === $houses ) {
			return $unread;
		}
		$mine = array_column( $day['photos'], 'on', 'media_id' );
		foreach ( $ids as $id ) {
			if ( ! isset( $mine[ $id ] ) ) {
				return new WP_Error( 'zjob_repair_photo', __( 'Pick from your own photos of today.', 'zorderz' ) );
			}
			if ( '' !== $mine[ $id ] ) {
				/* translators: %s: a project's code */
				return new WP_Error( 'zjob_repair_photo', sprintf( __( 'A photo you picked is already on %s.', 'zorderz' ), $mine[ $id ] ) );
			}
		}
		$did  = self::what( $in );
		$typed = trim( (string) ( $in['what'] ?? '' ) );
		$bad  = is_wp_error( $did ) ? $did : self::too_long( $typed );
		if ( ! $bad && '' === $did['product'] && ! $did['work'] && '' === $typed ) {
			$bad = new WP_Error( 'zjob_repair_missing', __( 'Say what you repaired.', 'zorderz' ) );
		}
		if ( $bad ) {
			return $bad;
		}
		// The house: one that was offered, which must still be near the photos and one this person may be told of; or typed.
		$pick  = (string) ( $in['house'] ?? '' );
		$house = null;
		foreach ( '' === $pick ? array() : $houses as $h ) {
			$v = ZJOB_Installs::verdict_for( $h, $pts );
			if ( hash_equals( self::house_key( (string) $h['addr_key'] ), $pick ) && 'elsewhere' !== $v['verdict'] && self::may_be_told( $h, $v, $uid ) ) {
				$house = $h;
			}
		}
		if ( '' !== $pick && ! $house ) {
			return new WP_Error( 'zjob_repair_house', __( 'That house is not near these photos. Pick again, or type the street.', 'zorderz' ) );
		}
		$street   = self::line( $house ? (string) $house['address'] : (string) ( $in['street'] ?? '' ), self::MAX_ADDR );
		$customer = self::line( (string) ( $in['customer'] ?? '' ), self::MAX_NAME );
		if ( '' === $street || ( '' === $customer && ! $house ) ) {
			return new WP_Error( 'zjob_repair_missing', '' === $street ? __( 'Type the street, or pick a house.', 'zorderz' ) : __( 'Type the customer\'s name, as they give it to you.', 'zorderz' ) );
		}
		$key = self::addr_key( $street );
		if ( isset( $houses[ $key ] ) ) {
			$homes = self::homes_at( $key, array_keys( $houses[ $key ]['projects'] ) );
			if ( null === $homes ) {
				return $unread; // a home that could not be counted is never "the only one"
			}
			$houses[ $key ]['homes'] = $homes;
		}
		$join = self::decide_join( $pts, $street, $houses );
		$fix  = $join['fix'] ? $join['fix'] : ZJOB_Installs::best_fix( $pts );
		$note = self::line( (string) ( $in['note'] ?? '' ), self::MAX_NOTE );
		return self::make( $uid, $customer, $street, array(
			'product'   => $did['product'],
			'work'      => implode( ',', $did['work'] ),
			'said'      => '' !== $typed ? trim( $typed . ' ' . $note ) : $note,
			'media_ids' => $ids,
			'fix'       => $fix,
			'joined_to' => $join['to'],
			'joined_by' => '' !== $join['to'] ? 'match' : '',
			'join_why'  => $join['why'],
			'token'     => (string) ( $in['token'] ?? '' ),
		) );
	}

	/** Make the Project and its record. */
	private static function make( int $uid, string $customer, string $street, array $r ) {
		global $wpdb;
		$pid = Zjob_Project::ensure( array(
			'origin_system' => 'repair',
			'origin_id'     => self::origin( $uid, (string) ( $r['token'] ?? '' ) ),
			'created_by'    => $uid,
			'customer'      => array( 'name' => $customer, 'address' => $street ),
		) );
		if ( '' === $pid ) {
			return new WP_Error( 'zjob_repair_write', __( 'The repair could not be saved. Try again.', 'zorderz' ) );
		}
		self::used( $uid, true );
		$said = (string) ( $r['said'] ?? '' );
		if ( '' !== $said && class_exists( 'ZJOB_Sealed' ) ) {
			$said = (string) ZJOB_Sealed::seal( $said, array( 'job', 'p' . $pid ) );
		}
		$fix   = $r['fix'] ?? null;
		$media = (array) ( $r['media_ids'] ?? array() );
		$ok    = $wpdb->insert( self::table(), array(
			'project_id' => $pid,
			'user_id'    => $uid,
			'sp_code'    => self::initials( $uid ),
			'street'     => $street,
			'addr_key'   => self::addr_key( $street ),
			'product'    => (string) ( $r['product'] ?? '' ),
			'work'       => (string) ( $r['work'] ?? '' ),
			'media_ids'  => implode( ',', $media ),
			'fix_lat'    => $fix ? $fix['lat'] : null,
			'fix_lng'    => $fix ? $fix['lng'] : null,
			'fix_acc'    => $fix ? $fix['acc'] : null,
			'join_why'   => (string) ( $r['join_why'] ?? '' ),
			'joined_to'  => (string) ( $r['joined_to'] ?? '' ),
			'joined_by'  => (string) ( $r['joined_by'] ?? '' ),
			'said'       => $said,
			'created_at' => current_time( 'mysql', true ),
		) );
		if ( ! $ok ) {
			error_log( 'Zorderz Jobs: a logged repair was made (' . $pid . '), but its record could not be saved.' );
		}
		self::flush_memo();
		foreach ( $media as $id ) {
			ZJOB_Project_Media::link_own( $pid, (int) $id, $uid );
		}
		if ( class_exists( 'ZDZ_Usage' ) ) {
			ZDZ_Usage::record( 'jobs', 'repair_logged' );
		}
		if ( class_exists( 'ZJOB_Project_Locate' ) ) {
			ZJOB_Project_Locate::refresh( $pid ); // where it is, and with which home it stands
		}
		do_action( 'zjob_repair_logged', $pid, $uid, self::words_of( (string) ( $r['product'] ?? '' ), (string) ( $r['work'] ?? '' ), $said ) );
		return array( 'project_id' => $pid, 'joined' => '' !== (string) ( $r['joined_to'] ?? '' ), 'why' => self::why_words( (string) ( $r['join_why'] ?? '' ) ) );
	}

	/** The words of a repair in one line. */
	private static function words_of( string $product, string $work, string $said ): string {
		return '' === $product && '' === $work ? __( 'Repair logged:', 'zorderz' ) . ' ' . $said : self::note_text( $product, array_filter( explode( ',', $work ), 'strlen' ), $said );
	}

	/* ── Reading a logged repair ────────────────────────────────────────────────────────────────────────── */

	/** @var array|null this request's records of joined repairs: project id => the Project it follows */
	private static $joined = null;

	public static function flush_memo(): void {
		self::$joined = null;
	}

	/** The records of these Projects, for those that are logged repairs: project id => row. */
	public static function records( array $project_ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'strval', $project_ids ), 'strlen' ) ) );
		$out = array();
		foreach ( $ids && self::ready() ? array_chunk( $ids, 200 ) : array() as $part ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the class's own table; one %s per id.
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE project_id IN (' . implode( ',', array_fill( 0, count( $part ), '%s' ) ) . ')', $part ), ARRAY_A ) as $r ) {
				$out[ (string) $r['project_id'] ] = $r;
			}
		}
		return $out;
	}

	/**
	 * The kind of project a repair counts as beside "service and repairs": what was repaired, where the business gave that
	 * entry of its list the key of one of its kinds of project (ZJOB_Project_Types). '' for none.
	 */
	public static function kind_for( array $rec ): string {
		$k = (string) ( $rec['product'] ?? '' );
		return '' !== $k && class_exists( 'ZJOB_Project_Types' ) && isset( ZJOB_Project_Types::types()[ $k ] ) ? $k : '';
	}

	/** Every joined repair here: project id => the Project it follows. */
	public static function joined(): array {
		global $wpdb;
		if ( null === self::$joined ) {
			self::$joined = array();
			if ( self::current() ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the class's own table; no input in the query.
				self::$joined = array_column( (array) $wpdb->get_results( 'SELECT project_id, joined_to FROM ' . self::table() . " WHERE joined_to <> '' ORDER BY id DESC LIMIT 5000", ARRAY_A ), 'joined_to', 'project_id' );
			}
		}
		return self::$joined;
	}

	/** The admin tier, never the shared device. */
	public static function is_admin( int $uid ): bool {
		return class_exists( 'ZJOB_Photo_Relevance' ) && ZJOB_Photo_Relevance::is_admin( $uid );
	}

	/**
	 * For an administrator: the Projects this repair could follow: those of a house with its street, and of houses near its
	 * photos. [ { id, code, street, name, why } ].
	 */
	public static function join_options( string $pid, array $rec ): array {
		$found = array();
		$key   = (string) $rec['addr_key'];
		foreach ( '' !== $key ? (array) self::homes_at( $key ) : array() as $to ) {
			$found[ $to ] = __( 'Same street', 'zorderz' );
		}
		if ( null !== $rec['fix_lat'] && '' !== (string) $rec['fix_lat'] ) {
			$near = ZJOB_Installs::houses_worked_at( array( array( 'id' => 0, 'lat' => (float) $rec['fix_lat'], 'lng' => (float) $rec['fix_lng'], 'acc' => null ) ), ZJOB_Installs::same_m() );
			foreach ( (array) $near as $h ) {
				foreach ( (array) self::homes_at( (string) $h['addr_key'], array_keys( $h['projects'] ) ) as $to ) {
					$found += array( $to => __( 'Near the photos', 'zorderz' ) );
				}
			}
		}
		unset( $found[ $pid ] );
		$out = array();
		foreach ( array_slice( $found, 0, 6, true ) as $to => $why ) {
			$p = Zjob_Project::get( (string) $to );
			if ( $p ) {
				$out[] = array( 'id' => (string) $to, 'code' => (string) $p['human_code'], 'street' => ZJOB_Installs::street_line( (string) $p['customer_address'] ), 'name' => (string) $p['customer_name'], 'why' => $why );
			}
		}
		return $out;
	}

	/** An administrator joins a repair to the Project it follows. @return true|WP_Error */
	public static function join( string $pid, string $to, int $actor ) {
		global $wpdb;
		if ( ! self::is_admin( $actor ) ) {
			return new WP_Error( 'zjob_repair_admin', __( 'Only an administrator can join a repair to a home.', 'zorderz' ) );
		}
		$recs = self::records( array( $pid, $to ) );
		if ( ! isset( $recs[ $pid ] ) || ! Zjob_Project::get( $pid ) ) {
			return new WP_Error( 'zjob_repair_none', __( 'That is not a logged repair.', 'zorderz' ) );
		}
		if ( $pid === $to || isset( $recs[ $to ] ) || ! Zjob_Project::get( $to ) ) {
			return new WP_Error( 'zjob_repair_home', __( 'That project was not found.', 'zorderz' ) );
		}
		if ( false === $wpdb->update( self::table(), array( 'joined_to' => $to, 'joined_by' => 'admin', 'join_why' => '' ), array( 'project_id' => $pid ), array( '%s', '%s', '%s' ), array( '%s' ) ) ) {
			return new WP_Error( 'zjob_repair_write', __( 'That did not work. Try again.', 'zorderz' ) );
		}
		self::flush_memo();
		foreach ( array( $to, $pid ) as $one ) {
			ZJOB_Project_Locate::refresh( $one );
		}
		do_action( 'zjob_project_home_changed', $pid, $actor );
		do_action( 'zjob_project_home_changed', $to, $actor );
		return true;
	}

	/* ── Requests ───────────────────────────────────────────────────────────────────────────────────────── */

	/** Signed in, the nonce, never the shared device or Privacy View, the Projects app on the account. */
	private static function gate(): int {
		check_ajax_referer( ZJOB_NONCE, 'nonce' );
		$uid = (int) get_current_user_id();
		if ( $uid <= 0 ) {
			wp_send_json_error( array( 'message' => 'not_logged_in' ), 403 );
		}
		if ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $uid ) ) {
			wp_send_json_error( array( 'message' => __( 'This action is not available on the shared device.', 'zorderz' ) ), 403 );
		}
		if ( ( class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on() )
			|| ( class_exists( 'ZDZ_Plugin_API' ) && class_exists( 'ZJOB_Projects_App' ) && ! ZDZ_Plugin_API::user_can_access_app( $uid, ZJOB_Projects_App::APP_ID ) ) ) {
			wp_send_json_error( array( 'message' => 'not_permitted' ), 403 );
		}
		return $uid;
	}

	private static function answer( $res ): void {
		if ( is_wp_error( $res ) ) {
			$code = array( 'zjob_repair_off' => 403, 'zjob_repair_admin' => 403, 'zjob_repair_read' => 503 );
			wp_send_json_error( array( 'message' => $res->get_error_message() ), $code[ $res->get_error_code() ] ?? 400 );
		}
		wp_send_json_success( $res );
	}

	/** One text of the request, or ''. The caller cleans it. */
	private static function post( string $k ): string {
		return isset( $_POST[ $k ] ) && ! is_array( $_POST[ $k ] ) ? (string) wp_unslash( $_POST[ $k ] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the nonce is checked in gate(), before any call; every caller below sanitizes the result.
	}

	private static function post_ids(): array {
		return array_slice( array_map( 'intval', array_filter( explode( ',', sanitize_text_field( self::post( 'media_ids' ) ) ), 'strlen' ) ), 0, 50 );
	}

	/** POST zjob_log_repair { photos: 1, media_ids, house, street, customer, product, work, what, note, token } or { customer, street, what, token }. */
	public static function ajax(): void {
		$uid = self::gate();
		$in  = array(
			'customer' => sanitize_text_field( self::post( 'customer' ) ),
			'street'   => sanitize_text_field( self::post( 'street' ) ),
			'what'     => sanitize_textarea_field( self::post( 'what' ) ),
			'token'    => sanitize_key( self::post( 'token' ) ),
		);
		$ids = self::post_ids();
		if ( ! $ids && '' === self::post( 'photos' ) ) {
			self::answer( self::log( $uid, $in ) );
			return;
		}
		self::answer( self::log_photos( $uid, $in + array(
			'media_ids' => $ids,
			'house'     => sanitize_key( self::post( 'house' ) ),
			'product'   => sanitize_key( self::post( 'product' ) ),
			'work'      => array_filter( explode( ',', sanitize_text_field( self::post( 'work' ) ) ), 'strlen' ),
			'note'      => sanitize_text_field( self::post( 'note' ) ),
		) ) );
	}

	/** POST zjob_repair_photos {} -> { photos, visits, products, work, max }. */
	public static function ajax_photos(): void {
		$uid = self::gate();
		$may = self::may_log( $uid );
		$day = true === $may ? self::photos_today( $uid ) : array();
		if ( true !== $may || null === $day ) {
			self::answer( true !== $may ? $may : new WP_Error( 'zjob_repair_read', __( 'Your photos could not be read just now. Try again in a minute.', 'zorderz' ) ) );
			return;
		}
		$list = static function ( array $l ): array {
			return array_map( static function ( $k ) use ( $l ) {
				return array( 'slug' => (string) $k, 'label' => $l[ $k ] );
			}, array_keys( $l ) );
		};
		wp_send_json_success( $day + array( 'products' => $list( self::products() ), 'work' => $list( self::work_kinds() ), 'max' => self::MAX_PHOTOS ) );
	}

	/** POST zjob_repair_houses { media_ids } -> houses_for(). */
	public static function ajax_houses(): void {
		$uid = self::gate();
		$may = self::may_log( $uid );
		$got = true === $may ? self::houses_for( $uid, array_slice( self::post_ids(), 0, self::MAX_PHOTOS ) ) : null;
		self::answer( true !== $may ? $may : ( $got ?? new WP_Error( 'zjob_repair_read', __( 'The houses near here could not be read just now. Try again.', 'zorderz' ) ) ) );
	}

	/** POST zjob_repair_join { project_id, to } (administrators). */
	public static function ajax_join(): void {
		$uid = self::gate();
		$res = self::join( sanitize_text_field( self::post( 'project_id' ) ), sanitize_text_field( self::post( 'to' ) ), $uid );
		self::answer( true === $res ? array( 'joined' => true ) : $res );
	}
}
