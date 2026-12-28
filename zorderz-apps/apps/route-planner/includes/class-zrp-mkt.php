<?php
/**
 * ZRP_Mkt -- the business's trailers and yard signs: logged in two taps, proven by a photo.
 *
 * One tap makes the log and opens the camera; the shutter is the second. A trailer's photo is where it is parked, and
 * every yard-sign photo is one sign, pinned where it stands. A log counts only once a photo of it passes the photo check
 * and says where it was taken. Without one the log is kept, marked Incomplete, and stays at the top of its person's list,
 * saying what is missing and how to add it.
 *
 *   wp_zrp_placements  one trailer parking, or one drop of yard signs: who placed it, where (the proof photo's place, the
 *                      nearest crossing, the town), when, when it is due back, what it promotes, and whether the start and
 *                      pick-up photos counted. A pick-up keeps the time and how far the trailer was moved, NEVER the place
 *                      it was left, which may be someone's home: there is no column for it.
 *   wp_zrp_signs       one sign in a drop: its photo, its pin, at a customer's home or not, due, out / back / missing.
 *
 * HOW A PHOTO ARRIVES. Every way ends in link(), which is idempotent by media id:
 *   1. The camera, opened by this app with options.for = { app, kind, ref }, keeps that on the photo (it survives a
 *      reload or no signal) and, once the photo is saved, fires zcam_photo_for( $media_id, $for, $user_id, $verdict ).
 *   2. The page, when the camera closes, posts the session's capture ids; the photos are found by their source_ref
 *      ("photo:uid:<id>") whenever they land, on the next read. This covers a photo sent later in the background.
 *   3. Upload the photo: one taken earlier, through rest_photo(). One with no location is refused for logging.
 *   Whether a photo is proof is the photo check's answer (zdz_photo_as_proof). With no answer, no photo counts.
 *
 * WHO SEES WHAT. Each person their own; owners and administrators everyone's. Decided here on every read and write. Never
 * the shared device, never an account in Privacy View. Never a customer, a house number, or where a trailer was left.
 *
 * WHAT OTHER APPS ASK (each on its own filter; see the filter_*() methods)
 *   zdz_marketing_items         this app's items, for Projects' Marketing side
 *   zdz_marketing_where         where and when one parking or drop stood, for someone who may see it
 *   zdz_marketing_here          what stands at a point now; keys and metres only
 *   zdz_marketing_actions       the Log buttons this person may use
 *   zdz_jobs_my_next_groups     this person's next steps; zdz_jobs_my_next_group_steps lists the steps it may send
 *   zjob_photo_projects         which photos are of a yard sign at a customer's home, and whose Project that is
 *
 * WHAT IS THE BUSINESS'S TO SET: its trailers (Team Roles' vehicles, else this app's own list), its yard-sign designs
 * (ZRP_Signs), what it promotes, how long a sign stays, and the names of its places. Core ships none of the lists.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRP_Mkt {

	const APP        = 'route-planner';       // the app's id: in the camera's hand-off, in every item, in every launch
	const MEDIA_APP  = 'zdz-route-planner';   // what a photo uploaded here says made it
	const VERB_ROADS = 'doorhangers.area_roads';

	const DONE_DAYS   = 60;         // Done keeps this many days, then Older
	const UNDO_S      = 900;        // the page offers Undo for 10 s; the server allows 15 min for a slow line
	const MAX_SIGNS   = 40;         // signs in one drop
	const LATER_MAX   = 10;         // coming pick-ups sent to My next, soonest first
	const MAX_UIDS    = 40;         // capture ids waiting on one log
	const UID_DAYS    = 7;          // a capture id not seen in a week is forgotten
	const MAX_LOGS    = 60;         // logs a person may start in a day
	const MAX_BYTES   = 31457280;   // 30 MB, an uploaded photo
	const HERE_ROWS   = 500;        // rows read for one point, at most (a box around it first)
	const PICKUPS_MAX = 300;        // other trailers' pick-up photos named as never, for one item
	const CAM_S       = 7200;       // a camera opened for booked signs and not closed: photos may come for this long

	/* Starting distances in metres. Read them through metres(): a business may set its own. */
	const GOT_M           = 150;   // Got it farther than this from the sign asks first
	const NEW_SPOT_M      = 300;   // a trailer moved farther than this: "Parked it somewhere new?"
	const NEAR_ST_M       = 120;   // no road this close to a pin: no crossing named
	const WHERE_TRAILER_M = 75;    // a photo or a note this close to a parked trailer is "at" it
	const WHERE_SIGN_M    = 25;    // and this close to a yard sign

	const META_TR = 'zrp_mkt_last_trailer';
	const META_PR = 'zrp_mkt_last_promote';

	const ROLES = array( 'start', 'end', 'sign', 'sign_photo' );
	const KINDS = array( 'trailer_start' => 'start', 'trailer_end' => 'end', 'sign' => 'sign', 'sign_photo' => 'sign_photo' );

	/** This app's steps on My next. trailer_drop, zone_goal, signs_place and see_ask come from the app's other parts. */
	const STEPS = array( 'mkt_finish', 'trailer_move', 'signs_pickup', 'trailer_drop', 'zone_goal', 'signs_place', 'see_ask' );

	/** The clock, for tests. */
	public static $now = null;

	/**
	 * While true, the two tables are the Privacy View account's own copies. Only ZRP_Privacy_View sets it, around its own
	 * answers, and puts it back after (finally). Nothing the team reads or writes ever opens those tables, so the
	 * account's test logs can never reach a team member, and a team member's log can never reach the account.
	 */
	public static $pv = false;

	/* ------------------------------------------------------------------ tables */

	public static function t_place() { global $wpdb; return $wpdb->prefix . ( self::$pv ? 'zrp_pv_placements' : 'zrp_placements' ); }
	public static function t_sign() { global $wpdb; return $wpdb->prefix . ( self::$pv ? 'zrp_pv_signs' : 'zrp_signs' ); }

	/** The team's two tables, and the Privacy View account's two when the part of the app that uses them is there. */
	public static function create_tables() {
		$was = self::$pv;
		try {
			foreach ( class_exists( 'ZRP_Privacy_View' ) ? array( false, true ) : array( false ) as $pv ) {
				self::$pv = $pv;
				self::create_table_pair();
			}
		} finally {
			self::$pv = $was;
		}
	}

	/**
	 * plan_*, booked_* and cancelled_* belong to a booking (state "planned"); see* to a log made from a photo and not
	 * confirmed yet. A Project's id is text: '' for none.
	 */
	private static function create_table_pair() {
		global $wpdb;
		$c = $wpdb->get_charset_collate();
		if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		dbDelta( 'CREATE TABLE ' . self::t_place() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			kind varchar(8) NOT NULL DEFAULT 'trailer',
			trailer varchar(40) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			state varchar(10) NOT NULL DEFAULT 'out',
			placed_at datetime NULL,
			lat decimal(10,7) NULL,
			lng decimal(10,7) NULL,
			acc_m int(11) NULL,
			where_text varchar(160) NOT NULL DEFAULT '',
			jur varchar(16) NOT NULL DEFAULT '',
			city varchar(60) NOT NULL DEFAULT '',
			due_at datetime NULL,
			due_why varchar(60) NOT NULL DEFAULT '',
			promoting varchar(120) NOT NULL DEFAULT '',
			design varchar(20) NOT NULL DEFAULT '',
			start_media bigint(20) unsigned NULL,
			start_ok tinyint(1) NOT NULL DEFAULT 0,
			start_why varchar(240) NOT NULL DEFAULT '',
			end_logged_at datetime NULL,
			end_by bigint(20) unsigned NULL,
			end_media bigint(20) unsigned NULL,
			end_ok tinyint(1) NOT NULL DEFAULT 0,
			end_why varchar(240) NOT NULL DEFAULT '',
			end_at datetime NULL,
			moved_m int(11) NULL,
			expect text NULL,
			client_ref varchar(40) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			undone_at datetime NULL,
			plan_at datetime NULL,
			plan_due datetime NULL,
			plan_lat decimal(10,7) NULL,
			plan_lng decimal(10,7) NULL,
			plan_where varchar(160) NOT NULL DEFAULT '',
			plan_jur varchar(16) NOT NULL DEFAULT '',
			plan_city varchar(60) NOT NULL DEFAULT '',
			plan_hours smallint(6) NOT NULL DEFAULT 0,
			plan_near varchar(20) NOT NULL DEFAULT '',
			plan_from varchar(40) NOT NULL DEFAULT '',
			booked_by bigint(20) unsigned NULL,
			booked_at datetime NULL,
			cancelled_at datetime NULL,
			cancelled_by bigint(20) unsigned NULL,
			see_start tinyint(1) NOT NULL DEFAULT 0,
			see_end tinyint(1) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY user_state (user_id, state),
			KEY kind_state (kind, state),
			KEY trailer_state (trailer, state),
			KEY start_media (start_media),
			KEY end_media (end_media),
			KEY client_ref (user_id, client_ref)
		) $c;" );
		dbDelta( 'CREATE TABLE ' . self::t_sign() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			placement_id bigint(20) unsigned NOT NULL DEFAULT 0,
			n int(11) NOT NULL DEFAULT 0,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			state varchar(10) NOT NULL DEFAULT 'out',
			placed_at datetime NULL,
			lat decimal(10,7) NULL,
			lng decimal(10,7) NULL,
			acc_m int(11) NULL,
			where_text varchar(160) NOT NULL DEFAULT '',
			jur varchar(16) NOT NULL DEFAULT '',
			city varchar(60) NOT NULL DEFAULT '',
			at_home tinyint(1) NOT NULL DEFAULT 0,
			home_by varchar(6) NOT NULL DEFAULT 'auto',
			home_project varchar(64) NOT NULL DEFAULT '',
			due_at datetime NULL,
			promoting varchar(120) NOT NULL DEFAULT '',
			media_id bigint(20) unsigned NULL,
			proof_ok tinyint(1) NOT NULL DEFAULT 0,
			proof_why varchar(240) NOT NULL DEFAULT '',
			back_at datetime NULL,
			back_by bigint(20) unsigned NULL,
			back_m int(11) NULL,
			design varchar(20) NOT NULL DEFAULT '',
			replaced_at datetime NULL,
			replaced_by bigint(20) unsigned NULL,
			plan_lat decimal(10,7) NULL,
			plan_lng decimal(10,7) NULL,
			plan_where varchar(160) NOT NULL DEFAULT '',
			plan_jur varchar(16) NOT NULL DEFAULT '',
			plan_city varchar(60) NOT NULL DEFAULT '',
			plan_days smallint(6) NOT NULL DEFAULT 0,
			plan_kind varchar(6) NOT NULL DEFAULT '',
			plan_home varchar(24) NOT NULL DEFAULT '',
			plan_project varchar(64) NOT NULL DEFAULT '',
			plan_ok varchar(3) NOT NULL DEFAULT '',
			plan_ok_by bigint(20) unsigned NULL,
			plan_ok_at datetime NULL,
			see tinyint(1) NOT NULL DEFAULT 0,
			see_media bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY placement (placement_id),
			KEY design_state (design, state),
			UNIQUE KEY media (media_id)
		) $c;" );
	}

	public static function boot() {
		add_action( 'zrp_create_tables', array( __CLASS__, 'create_tables' ) );
		add_action( 'zrp_rest_routes', array( __CLASS__, 'routes' ), 10, 0 );
		add_filter( 'zrp_boot', array( __CLASS__, 'filter_boot' ), 10, 2 );
		add_filter( 'zrp_default_settings', array( __CLASS__, 'default_settings' ) );
		add_filter( 'zrp_clean_settings', array( __CLASS__, 'clean_settings' ) );
		add_filter( 'zdz_extra_allowed_apps', array( __CLASS__, 'filter_grant' ), 11, 2 );
		add_action( ZRP_Audio::HOOK, array( __CLASS__, 'retry_private' ) );   // the app's own five-minute run

		add_action( 'zcam_photo_for', array( __CLASS__, 'camera_saved' ), 10, 4 );
		add_filter( 'zdz_marketing_items', array( __CLASS__, 'filter_items' ), 10, 3 );
		add_filter( 'zdz_marketing_where', array( __CLASS__, 'filter_where' ), 10, 3 );
		add_filter( 'zdz_marketing_where', array( __CLASS__, 'filter_where_homes' ), 99, 3 );   // last: over every app's answer
		add_filter( 'zdz_marketing_here', array( __CLASS__, 'filter_here' ), 10, 3 );
		add_filter( 'zdz_marketing_actions', array( __CLASS__, 'filter_actions' ), 10, 2 );
		add_filter( 'zdz_jobs_my_next_groups', array( __CLASS__, 'filter_my_next' ), 10, 2 );
		add_filter( 'zdz_jobs_my_next_group_steps', array( __CLASS__, 'filter_group_steps' ) );
		add_filter( 'zjob_photo_projects', array( __CLASS__, 'filter_photo_projects' ), 10, 2 );
		if ( class_exists( 'ZRP_Privacy_View' ) && method_exists( 'ZRP_Privacy_View', 'boot' ) ) {
			ZRP_Privacy_View::boot();   // the account's own test logs, behind its own lock
		}
	}

	/* ------------------------------------------------------------------ time and distance */

	public static function now() { return null !== self::$now ? (int) self::$now : time(); }
	public static function utc( $ts = null ) { return gmdate( 'Y-m-d H:i:s', null === $ts ? self::now() : (int) $ts ); }
	public static function ts( $utc ) { return $utc ? (int) strtotime( $utc . ' UTC' ) : 0; }

	/** The site's time zone: photos keep the wall-clock time they were taken in it. */
	public static function tz() {
		return function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
	}

	/** A site wall-clock time ("2026-01-05 09:30:00", how a photo keeps its time) as a timestamp; 0 when it is not one. */
	public static function local_ts( $local ) {
		$local = trim( (string) $local );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $local ) ) {
			return 0;
		}
		try {
			return ( new DateTimeImmutable( str_replace( 'T', ' ', $local ), self::tz() ) )->getTimestamp();
		} catch ( Exception $e ) {
			return 0;
		}
	}

	/** A timestamp in the site's time zone, for a machine to read (never translated). */
	public static function local( $ts, $fmt ) { return ( new DateTimeImmutable( '@' . (int) $ts ) )->setTimezone( self::tz() )->format( $fmt ); }

	/** The same for a person: in the site's language. */
	private static function said( $ts, $fmt ) {
		$say = function_exists( 'wp_date' ) ? wp_date( $fmt, (int) $ts, self::tz() ) : false;
		return false !== $say ? (string) $say : self::local( $ts, $fmt );
	}

	/** A method of the Business Profile when it is there, else null. */
	private static function profile( $method, ...$args ) {
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', $method ) ? ZDZ_Business_Profile::$method( ...$args ) : null;
	}

	/** The time of day, the business's way; on the hour a twelve-hour clock leaves ":00" out ("9 am"). */
	public static function clock( $ts ) {
		$fmt = (string) ( self::profile( 'time_format' ) ?? 'g:i a' );
		if ( '00' === self::local( $ts, 'i' ) && false !== strpos( $fmt, 'g:i' ) && false !== stripos( $fmt, 'a' ) ) {
			$fmt = str_replace( 'g:i', 'g', $fmt );
		}
		return self::said( $ts, $fmt );
	}

	/** "Mon, Jan 5, 9 am", or "today 9:30 am". */
	public static function words( $ts ) {
		if ( ! $ts ) {
			return '';
		}
		if ( self::local( $ts, 'Y-m-d' ) === self::local( self::now(), 'Y-m-d' ) ) {
			/* translators: %s: a time of day */
			return sprintf( __( 'today %s', 'zorderz' ), self::clock( $ts ) );
		}
		return self::day_words( $ts ) . ', ' . self::clock( $ts );
	}

	/** "Mon, Jan 5", with day and month in the business's order. */
	public static function day_words( $ts ) { return $ts ? self::said( $ts, (string) ( self::profile( 'date_text', 'D, M j' ) ?? 'D, M j' ) ) : ''; }

	/** "1 d 4 h", "3 h", "25 min". */
	public static function span( $secs ) {
		$secs = max( 0, (int) $secs );
		$d    = intdiv( $secs, 86400 );
		$h    = intdiv( $secs % 86400, 3600 );
		if ( $d > 0 && $h > 0 ) {
			/* translators: 1: days, 2: hours */
			return sprintf( __( '%1$d d %2$d h', 'zorderz' ), $d, $h );
		}
		if ( $d > 0 ) {
			/* translators: %d: days */
			return sprintf( __( '%d d', 'zorderz' ), $d );
		}
		if ( $h > 0 ) {
			/* translators: %d: hours */
			return sprintf( __( '%d h', 'zorderz' ), $h );
		}
		/* translators: %d: minutes */
		return sprintf( __( '%d min', 'zorderz' ), max( 1, intdiv( $secs, 60 ) ) );
	}

	/** A distance in words, in the units the business uses: "300 m", "1.2 km", or "500 ft", "0.7 mi". */
	public static function far( $m ) {
		$m   = max( 0.0, (float) $m );
		$num = function ( $v, $places ) { return (string) ( self::profile( 'number', $v, $places ) ?? number_format( $v, $places ) ); };
		if ( self::profile( 'metric' ) ) {
			return $m >= 1000 ? $num( $m / 1000, 1 ) . ' km' : $num( round( $m ), 0 ) . ' m';
		}
		$mi = $m / 1609.34;
		return $mi >= 0.1 ? $num( $mi, 1 ) . ' mi' : $num( round( $m * 3.28084 ), 0 ) . ' ft';
	}

	/**
	 * A distance the app works with, in metres: got, new_spot, near_street, where_trailer, where_sign. A business sets its
	 * own with the filter zrp_mkt_metres; each is held between 5 and 5000.
	 */
	public static function metres( $what ) {
		$d = array( 'got' => self::GOT_M, 'new_spot' => self::NEW_SPOT_M, 'near_street' => self::NEAR_ST_M, 'where_trailer' => self::WHERE_TRAILER_M, 'where_sign' => self::WHERE_SIGN_M );
		$f = (array) apply_filters( 'zrp_mkt_metres', $d );
		$v = isset( $f[ $what ] ) && is_numeric( $f[ $what ] ) ? (float) $f[ $what ] : (float) ( $d[ $what ] ?? 0 );
		return (int) max( 5, min( 5000, round( $v ) ) );
	}

	/* ------------------------------------------------------------------ settings */

	/** What this part of the app keeps in zrp_settings. The days are starting values; the lists are empty until filled. */
	public static function default_settings( $d ) {
		return array_merge( is_array( $d ) ? $d : array(), array(
			'mkt_trailers'    => array(),   // per trailer key: colour and banner; and, without Team Roles, its name, the name on it, length, on
			'trailer_signs'   => '',        // What we promote, one per line: the trailers' banners and the yard signs pick from it
			'sign_home_days'  => 14,        // a yard sign at a customer's home is picked up after this many days
			'sign_world_days' => 28,        // and anywhere else after this many
		) );
	}

	/** The same settings, held to their limits. Pure. */
	public static function clean_settings( $s ) {
		$s    = is_array( $s ) ? $s : array();
		$rows = is_array( $s['mkt_trailers'] ?? null ) ? $s['mkt_trailers'] : array();
		$s['mkt_trailers'] = array();
		foreach ( $rows as $key => $r ) {
			$key = self::key_from_team( $key );
			if ( '' !== $key && is_array( $r ) && count( $s['mkt_trailers'] ) < 60 ) {
				$s['mkt_trailers'][ $key ] = $r;
			}
		}
		$s['trailer_signs']   = mb_substr( is_scalar( $s['trailer_signs'] ?? '' ) ? (string) ( $s['trailer_signs'] ?? '' ) : '', 0, 2000 );
		$s['sign_home_days']  = max( 1, min( 120, (int) ( $s['sign_home_days'] ?? 14 ) ) );
		$s['sign_world_days'] = max( 1, min( 180, (int) ( $s['sign_world_days'] ?? 28 ) ) );
		return $s;
	}

	private static function setting( $key, $default ) {
		$s = function_exists( 'zrp_get_settings' ) ? zrp_get_settings() : array();
		return $s[ $key ] ?? $default;
	}

	/** One trailer with every field checked: key, name, brand (the name on it), length_ft, color, banner, active, zro. Null without a name. Pure. */
	public static function clean_trailer( $key, array $r ) {
		$text = function ( $field, $max ) use ( $r ) { return is_scalar( $r[ $field ] ?? '' ) ? mb_substr( trim( (string) ( $r[ $field ] ?? '' ) ), 0, $max ) : ''; };
		$name = $text( 'name', 40 );
		if ( '' === $name ) {
			return null;
		}
		return array(
			'key'       => (string) $key,
			'name'      => $name,
			'brand'     => $text( 'brand', 40 ),
			'length_ft' => is_numeric( $r['length_ft'] ?? 0 ) ? max( 0.0, min( 80.0, round( (float) ( $r['length_ft'] ?? 0 ), 1 ) ) ) : 0.0,
			'color'     => preg_match( '/\A#[0-9a-fA-F]{6}\z/', $text( 'color', 7 ) ) ? $text( 'color', 7 ) : '',
			'banner'    => $text( 'banner', 120 ),
			'active'    => empty( $r['active'] ) ? 0 : 1,
			'zro'       => $text( 'zro', 40 ),
		);
	}

	/**
	 * The business's trailers: key => clean_trailer(). With Team Roles, its vehicles of that kind (names, lengths
	 * and which are on are kept there; Settings here keeps only each one's colour and banner). Without it, the list kept in
	 * this app's own Settings. Either way it is empty until the business adds one.
	 */
	public static function trailers( $active_only = false ) {
		$set  = self::setting( 'mkt_trailers', array() );
		$set  = is_array( $set ) ? $set : array();
		$team = self::team_trailers();
		$say  = self::promote();
		$out  = array();
		foreach ( null !== $team ? $team : $set as $key => $row ) {
			$key = (string) $key;
			$own = is_array( $set[ $key ] ?? null ) ? $set[ $key ] : array();
			$t   = self::clean_trailer( $key, null !== $team ? array_merge( array_intersect_key( $own, array( 'color' => 1, 'banner' => 1 ) ), $row ) : array( 'zro' => '' ) + $own );
			if ( ! $t || ( $active_only && ! $t['active'] ) ) {
				continue;
			}
			if ( '' === $t['banner'] && $say ) {
				$t['banner'] = $say[0];
			}
			$out[ $key ] = $t;
		}
		return $out;
	}

	/** Team Roles' trailers, by their own keys, or null when no app keeps a list of vehicles. */
	public static function team_trailers() {
		static $busy = false;
		if ( $busy || ! function_exists( 'apply_filters' ) ) {
			return null;
		}
		$busy = true;
		try {
			$list = apply_filters( 'zdz_company_vehicles', null, array( 'kind' => 'trailer', 'off' => true ) );
		} catch ( \Throwable $e ) {
			$list = null;
		}
		$busy = false;
		if ( ! is_array( $list ) ) {
			return null;
		}
		$out = array();
		foreach ( $list as $v ) {
			$key = is_array( $v ) ? self::key_from_team( $v['key'] ?? '' ) : '';
			if ( '' === $key || 'trailer' !== ( $v['kind'] ?? '' ) ) {
				continue;
			}
			$out[ $key ] = array( 'name' => (string) ( $v['name'] ?? '' ), 'brand' => (string) ( $v['brand'] ?? '' ), 'length_ft' => (float) ( $v['length_ft'] ?? 0 ), 'active' => empty( $v['on'] ) ? 0 : 1, 'zro' => $key );
		}
		return $out;
	}

	/** This app's key for a vehicle: the vehicle's own, unchanged. '' for one that is not a key. */
	public static function key_from_team( $key ) {
		$key = is_scalar( $key ) ? (string) $key : '';
		return preg_match( '/\A[a-z][a-z0-9_]{0,39}\z/', $key ) ? $key : '';
	}

	/** A trailer's name as the business wrote it; "Trailer" for one no longer on any list. */
	private static function trailer_name( $key, $all = null ) {
		$all = null === $all ? self::trailers() : $all;
		return (string) ( $all[ $key ]['name'] ?? __( 'Trailer', 'zorderz' ) );
	}

	/** The longest trailer that is on, in metres, for whoever looks for a place to park it; 0.0 when no length was entered. */
	public static function longest_m() {
		$m = 0.0;
		foreach ( self::trailers( true ) as $t ) {
			$m = max( $m, (float) $t['length_ft'] * 0.3048 );
		}
		return $m;
	}

	/**
	 * What we promote: one list for the trailers' banners and the yard signs. The one another app keeps for the business
	 * (zdz_marketing_promote_list, asked with null), else the one in Settings. Empty until the business writes one.
	 */
	public static function promote() {
		$lines = function ( $list ) {
			$out = array();
			foreach ( is_array( $list ) ? $list : array() as $v ) {
				$v = is_scalar( $v ) ? mb_substr( trim( (string) $v ), 0, 120 ) : '';
				if ( '' !== $v && ! in_array( $v, $out, true ) && count( $out ) < 40 ) {
					$out[] = $v;
				}
			}
			return $out;
		};
		$given = $lines( apply_filters( 'zdz_marketing_promote_list', null ) );
		return $given ? $given : $lines( preg_split( '/\r\n|\r|\n/', (string) self::setting( 'trailer_signs', '' ) ) );
	}

	/** How many days a yard sign stays, at a customer's home or anywhere else. */
	public static function sign_days( $at_home ) {
		return $at_home ? max( 1, min( 120, (int) self::setting( 'sign_home_days', 14 ) ) ) : max( 1, min( 180, (int) self::setting( 'sign_world_days', 28 ) ) );
	}

	/* ------------------------------------------------------------------ who */

	public static function is_admin( $uid ) { return function_exists( 'zrp_user_is_admin' ) && zrp_user_is_admin( (int) $uid ); }

	/** Logs marketing here: signed in and holds the Route Planner; never the shared device or an account in Privacy View. */
	public static function may_log( $uid ) {
		$uid = (int) $uid;
		return $uid > 0 && ! zrp_is_kiosk( $uid ) && ! self::privacy_view( $uid ) && zrp_user_can_use( $uid );
	}

	/**
	 * Is this account in Privacy View? It is given nothing of the team's logs, ever; its own test logs go through
	 * ZRP_Privacy_View alone, in tables of its own. Fails closed: a check that throws counts as yes.
	 */
	public static function privacy_view( $uid ) { return function_exists( 'zrp_is_privacy_view' ) && zrp_is_privacy_view( (int) $uid ); }

	/** One question to Team Roles: true only for a clear yes; null when nobody answers. */
	private static function person_can( $uid, $what ) {
		try {
			$a = apply_filters( 'zdz_person_can', null, (int) $uid, $what );
		} catch ( \Throwable $e ) {
			return false;
		}
		return is_array( $a ) ? ! empty( $a['can'] ) : null;
	}

	/**
	 * May this person take this trailer? The admin tier any. One from Team Roles: its answer for that vehicle (assigned to
	 * someone: only them; a person's own mark; else the business's driving ability), and no answer is no. One from this
	 * app's own list: whoever may log here. It does not look at whether the trailer is on: trailers_for() does.
	 */
	public static function may_take( $uid, array $t ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) {
			return false;
		}
		if ( self::is_admin( $uid ) ) {
			return true;
		}
		return '' !== (string) ( $t['zro'] ?? '' ) ? true === self::person_can( $uid, 'vehicle:' . $t['zro'] ) : self::tow_by_roles( $uid, true );
	}

	/** The trailers that are on and that this person may take. */
	public static function trailers_for( $uid ) {
		$uid = (int) $uid;
		return array_filter( self::trailers( true ), function ( $t ) use ( $uid ) { return self::may_take( $uid, $t ); } );
	}

	/** May log a trailer: may log here, and there is at least one trailer they may take. */
	public static function may_tow( $uid ) {
		return self::may_log( $uid ) && (bool) self::trailers_for( $uid );
	}

	/**
	 * Team Roles' general answer for driving, for a trailer that is on no list of vehicles. $absent is the answer where no
	 * app keeps vehicles at all.
	 */
	public static function tow_by_roles( $uid, $absent ) {
		static $busy = false;
		if ( $busy || ! function_exists( 'has_filter' ) || ! has_filter( 'zdz_company_vehicles' ) || ! has_filter( 'zdz_person_can' ) ) {
			return (bool) $absent;
		}
		$busy = true;
		$can  = self::person_can( $uid, 'drive_company_vehicle' );
		$busy = false;
		return null === $can ? (bool) $absent : $can;
	}

	/**
	 * For the app grant, asked on every app check: does Team Roles let this person take at least one trailer that is on?
	 * It asks Team Roles alone (nothing of this app's own, so it can never ask itself), and grants nothing where no app
	 * answers for vehicles or for driving.
	 */
	public static function tows_by_team_roles( $uid ) {
		static $busy = false;
		$uid = (int) $uid;
		if ( $busy || $uid <= 0 ) {
			return false;
		}
		$busy = true;
		$team = self::team_trailers();
		$ok   = null === $team && self::tow_by_roles( $uid, false );   // no list of vehicles: the general answer for driving
		foreach ( $team ?? array() as $t ) {
			if ( $t['active'] && true === self::person_can( $uid, 'vehicle:' . $t['zro'] ) ) {
				$ok = true;
				break;
			}
		}
		$busy = false;
		return $ok;
	}

	/** Whoever Team Roles lets take a trailer holds the app, so they can log it. Add-only: it never takes the app away. */
	public static function filter_grant( $apps, $user_id = 0 ) {
		$apps = is_array( $apps ) ? $apps : array();
		$uid  = (int) $user_id;
		if ( $uid > 0 && ! in_array( self::APP, $apps, true ) && ! zrp_is_kiosk( $uid ) && ! self::privacy_view( $uid ) && self::tows_by_team_roles( $uid ) ) {
			$apps[] = self::APP;
		}
		return $apps;
	}

	/** A person's initials: the ones the site gives them, else from their name. */
	public static function initials( $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) {
			return '';
		}
		if ( class_exists( 'ZDZ_Person_Color' ) && method_exists( 'ZDZ_Person_Color', 'for_user' ) ) {
			$c = ZDZ_Person_Color::for_user( $uid );
			if ( is_array( $c ) && ! empty( $c['initials'] ) ) {
				return (string) $c['initials'];
			}
		}
		$u     = get_userdata( $uid );
		$words = $u ? preg_split( '/\s+/u', trim( (string) $u->display_name ), -1, PREG_SPLIT_NO_EMPTY ) : array();
		return mb_strtoupper( implode( '', array_map( function ( $w ) { return mb_substr( $w, 0, 1 ); }, array_slice( $words ? $words : array(), 0, 2 ) ) ) );
	}

	/** May this person see the log? Who placed it, and the admin tier; a booking also whoever booked it, while it is one. */
	public static function sees( array $p, $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 || zrp_is_kiosk( $uid ) || 'undone' === $p['state'] || self::privacy_view( $uid ) ) {
			return false;
		}
		if ( 'planned' === $p['state'] && (int) ( $p['booked_by'] ?? 0 ) === $uid && self::may_log( $uid ) ) {
			return true;
		}
		return (int) $p['user_id'] === $uid || self::is_admin( $uid );
	}

	/** May this person act on it (add a photo, change, pick up, tick a sign)? Who placed it, and the admin tier. */
	public static function acts( array $p, $uid, $what = '' ) {
		$uid = (int) $uid;
		return self::may_log( $uid ) && 'undone' !== $p['state'] && ( (int) $p['user_id'] === $uid || self::is_admin( $uid ) );
	}

	/* ------------------------------------------------------------------ a drop of signs called off */

	/** A drop of signs a person called off (Call it off, Leave them off, Remove or Undo). */
	public static function called_off( array $p ) {
		return 'signs' === (string) ( $p['kind'] ?? '' ) && 'undone' === (string) ( $p['state'] ?? '' ) && ! empty( $p['cancelled_at'] );
	}

	/**
	 * Who sees a drop called off: its placer, whoever booked it, and the admin tier. It stays findable for the customers'
	 * homes left on it, because a homeowner's no is still saved there, so the home is never offered again.
	 */
	public static function sees_called_off( array $p, $uid ) {
		$uid = (int) $uid;
		if ( ! self::called_off( $p ) || $uid <= 0 || zrp_is_kiosk( $uid ) || self::privacy_view( $uid ) ) {
			return false;
		}
		return (int) $p['user_id'] === $uid || (int) ( $p['booked_by'] ?? 0 ) === $uid || self::is_admin( $uid );
	}

	/** The drops called off lately that still have a customer's home to answer, or that a homeowner's no called off. */
	public static function called_off_for( $uid ) {
		global $wpdb;
		$uid = (int) $uid;
		if ( $uid <= 0 || zrp_is_kiosk( $uid ) || self::privacy_view( $uid ) || ! class_exists( 'ZRP_Sign_Find' ) ) {
			return array();
		}
		$args = array( self::utc( self::now() - self::DONE_DAYS * 86400 ) );
		$own  = '';
		if ( ! self::is_admin( $uid ) ) {
			$own    = ' AND ( p.user_id = %d OR p.booked_by = %d )';
			$args[] = $uid;
			$args[] = $uid;
		}
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from t_place() and t_sign(); $own is one of two fixed strings, its values are placeholders
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT p.* FROM ' . self::t_place() . " p WHERE p.kind = 'signs' AND p.state = 'undone' AND p.cancelled_at IS NOT NULL AND p.cancelled_at >= %s{$own}
			AND EXISTS ( SELECT 1 FROM " . self::t_sign() . " s WHERE s.placement_id = p.id AND s.plan_kind = 'home' AND s.state = 'undone' AND ( s.plan_ok <> 'no' OR s.plan_ok_at = p.cancelled_at ) )
			ORDER BY p.id DESC LIMIT 50",
			$args
		), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The reply when a drop of signs is called off: its Called off card at once when it still has a customer's home to
	 * answer, and a line saying so; else no card and the line alone.
	 */
	public static function off_reply( $pid, $uid, $line ) {
		$q  = self::get( (int) $pid );
		$it = $q ? self::called_off_item( $q, $uid ) : null;
		if ( $it && $it['homes_off'] ) {
			$line .= ' ' . _n( 'Its customer\'s home stays in Done, where a homeowner\'s no can still be saved.', 'Its customers\' homes stay in Done, where a homeowner\'s no can still be saved.', count( $it['homes_off'] ), 'zorderz' );
		}
		return rest_ensure_response( array( 'ok' => true, 'id' => (int) $pid, 'item' => $it, 'line' => $line ) );
	}

	/** Words saying a homeowner's no called this drop off (the no's time is the drop's), with the street alone; '' otherwise. */
	public static function off_by_no( array $p ) {
		global $wpdb;
		if ( empty( $p['cancelled_at'] ) ) {
			return '';
		}
		$w = $wpdb->get_var( $wpdb->prepare( 'SELECT plan_where FROM ' . self::t_sign() . " WHERE placement_id = %d AND plan_kind = 'home' AND state = 'undone' AND plan_ok = 'no' AND plan_ok_at = %s ORDER BY n ASC, id ASC LIMIT 1", (int) $p['id'], (string) $p['cancelled_at'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_sign(); every value is a placeholder
		if ( null === $w ) {
			return '';
		}
		$w = trim( (string) $w );
		/* translators: %s: where the home is, its street only */
		return '' !== $w ? sprintf( __( 'the homeowner said no (%s)', 'zorderz' ), $w ) : __( 'the homeowner said no', 'zorderz' );
	}

	/** A called-off drop's card: Called off, and its homes still to answer. Null when there is nothing to answer or say. */
	public static function called_off_item( array $p, $uid, $no = false ) {
		if ( ! self::sees_called_off( $p, $uid ) || ! class_exists( 'ZRP_Sign_Find' ) ) {
			return null;
		}
		$homes = ZRP_Sign_Find::homes_off( (int) $p['id'], $no );
		$why   = self::off_by_no( $p );
		if ( ! $homes && '' === $why ) {
			return null;
		}
		$off = self::ts( $p['cancelled_at'] );
		return array(
			'id'         => (int) $p['id'],
			'key'        => 'signs:' . (int) $p['id'],
			'kind'       => 'signs',
			'title'      => __( 'Yard signs', 'zorderz' ),
			'trailer'    => '',
			'color'      => '',
			// a drop never placed has no place of its own: its booking's instead
			'where'      => trim( (string) $p['where_text'] ) ?: trim( (string) ( $p['plan_where'] ?? '' ) ),
			'city'       => trim( (string) $p['city'] ) ?: trim( (string) ( $p['plan_city'] ?? '' ) ),
			'who'        => self::initials( (int) $p['user_id'] ),
			'mine'       => (int) $p['user_id'] === (int) $uid,
			'status'     => 'called_off',
			'section'    => 'done',
			'overdue'    => false,
			'incomplete' => false,
			'promoting'  => '',
			/* translators: %s: day and time */
			'line'       => sprintf( __( 'Called off %s', 'zorderz' ), self::words( $off ) ) . ( '' !== $why ? ': ' . $why : '' ),
			'back'       => self::words( $off ),
			'back_at'    => self::local( $off, 'Y-m-d\TH:i' ),
			'count'      => array( 'total' => 0, 'out' => 0, 'back' => 0, 'missing' => 0, 'incomplete' => 0, 'live' => 0, 'planned' => 0, 'asking' => 0, 'due' => 0 ),
			'signs'      => array(),
			'pins'       => array(),
			'homes_off'  => $homes,
			'next'       => null,
			'can'        => array( 'act' => false, 'pickup' => false, 'undo' => false, 'leave' => false, 'again' => false ),
		);
	}

	/* ------------------------------------------------------------------ rows */

	public static function get( $id ) {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t_place() . ' WHERE id = %d', (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_place()
		return is_array( $r ) ? $r : null;
	}

	/** A log by the key the page made for it when it opened the camera in the same tap. */
	public static function by_client( $uid, $key ) {
		global $wpdb;
		if ( ! preg_match( '/\A[A-Za-z0-9]{8,36}\z/', (string) $key ) ) {
			return null;
		}
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t_place() . " WHERE user_id = %d AND client_ref = %s AND state <> 'undone' ORDER BY id DESC LIMIT 1", (int) $uid, (string) $key ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_place()
		return is_array( $r ) ? $r : null;
	}

	public static function sign( $sid ) {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t_sign() . ' WHERE id = %d', (int) $sid ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_sign()
		return is_array( $r ) ? $r : null;
	}

	/** A drop's signs that stand or stood. With $with_undone, its booked pins and the signs taken back too. */
	public static function signs_of( $pid, $with_undone = false ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t_sign() . ' WHERE placement_id = %d ORDER BY n ASC, id ASC', (int) $pid ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_sign()
		$rows = is_array( $rows ) ? $rows : array();
		return $with_undone ? $rows : array_values( array_filter( $rows, function ( $s ) { return ! in_array( $s['state'], array( 'undone', 'planned' ), true ); } ) );
	}

	private static function put( $id, array $data ) {
		global $wpdb;
		$data['updated_at'] = self::utc();
		return $wpdb->update( self::t_place(), $data, array( 'id' => (int) $id ) );
	}

	private static function put_sign( $sid, array $data ) {
		global $wpdb;
		$data['updated_at'] = self::utc();
		return $wpdb->update( self::t_sign(), $data, array( 'id' => (int) $sid ) );
	}

	/** Is this photo already on some log? A photo is the proof of one thing. */
	public static function media_used( $mid ) {
		global $wpdb;
		$mid = (int) $mid;
		if ( $mid <= 0 ) {
			return false;
		}
		$p = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::t_place() . ' WHERE start_media = %d OR end_media = %d', $mid, $mid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_place()
		$s = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::t_sign() . ' WHERE media_id = %d', $mid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_sign()
		return $p + $s > 0;
	}

	/* ------------------------------------------------------------------ places */

	/** Metres between two points, on a local flat projection (good to well under 1 % across a few kilometres). */
	public static function dist( $a_lat, $a_lng, $b_lat, $b_lng ) {
		$x = ( (float) $b_lng - (float) $a_lng ) * cos( deg2rad( ( (float) $a_lat + (float) $b_lat ) / 2 ) ) * 111320.0;
		$y = ( (float) $b_lat - (float) $a_lat ) * 110540.0;
		return sqrt( $x * $x + $y * $y );
	}

	/** Distance in metres from a point to a path, and which side of its direction the point lies on (+1 left, -1 right). */
	public static function to_path( array $p, array $path ) {
		$best = INF;
		$side = 0;
		$k    = cos( deg2rad( $p[0] ) );
		for ( $i = 1, $n = count( $path ); $i < $n; $i++ ) {
			$ax = ( $path[ $i - 1 ][1] - $p[1] ) * $k * 111320.0;
			$ay = ( $path[ $i - 1 ][0] - $p[0] ) * 110540.0;
			$dx = ( $path[ $i ][1] - $p[1] ) * $k * 111320.0 - $ax;
			$dy = ( $path[ $i ][0] - $p[0] ) * 110540.0 - $ay;
			$l2 = $dx * $dx + $dy * $dy;
			$t  = $l2 > 0 ? max( 0.0, min( 1.0, -( $ax * $dx + $ay * $dy ) / $l2 ) ) : 0.0;
			$cx = $ax + $t * $dx;
			$cy = $ay + $t * $dy;
			$d  = sqrt( $cx * $cx + $cy * $cy );
			if ( $d < $best ) {
				$best = $d;
				$side = ( $dy * $ax - $dx * $ay ) > 0 ? 1 : -1;   // the point is the origin: left when the cross product is positive
			}
		}
		return array( $best, $side );
	}

	/**
	 * The nearest crossing to a point, from road segments { id, name, path, fnode, tnode, major?, left_jurisdiction, right_jurisdiction }: the
	 * nearest named road within the app's distance, the road it crosses at its nearer end (a major road first, then by
	 * name), and the place code of the point's own side. A region that numbers no road ends meets them by their points.
	 * Pure.
	 *
	 * @return array{0:string,1:string} the words, the place code
	 */
	public static function crossing( array $segments, $lat, $lng, $max_m ) {
		$p     = array( (float) $lat, (float) $lng );
		$roads = array();
		$nodes = array();
		foreach ( $segments as $s ) {
			$name = is_array( $s ) ? trim( (string) ( $s['name'] ?? '' ) ) : '';
			$path = '' === $name ? array() : array_values( array_filter( (array) ( $s['path'] ?? array() ), function ( $q ) { return is_array( $q ) && count( $q ) >= 2 && is_numeric( $q[0] ) && is_numeric( $q[1] ); } ) );
			if ( count( $path ) < 2 ) {
				continue;
			}
			$path = array_map( function ( $q ) { return array( (float) $q[0], (float) $q[1] ); }, $path );
			$end  = function ( $field, $q ) use ( $s ) { return is_numeric( $s[ $field ] ?? null ) ? 'n' . (int) $s[ $field ] : round( $q[0], 5 ) . ',' . round( $q[1], 5 ); };
			$i    = count( $roads );
			$roads[ $i ] = array(
				'name'  => $name,
				'path'  => $path,
				'major' => ! empty( $s['major'] ) || ( class_exists( 'ZRP_Spots' ) && ZRP_Spots::is_major( $s ) ),
				'ends'  => array( $end( 'fnode', $path[0] ), $end( 'tnode', $path[ count( $path ) - 1 ] ) ),
				'left_jurisdiction'  => (string) ( $s['left_jurisdiction'] ?? '' ),
				'right_jurisdiction'  => (string) ( $s['right_jurisdiction'] ?? '' ),
			);
			$nodes[ $roads[ $i ]['ends'][0] ]['p']       = $path[0];
			$nodes[ $roads[ $i ]['ends'][1] ]['p']       = $path[ count( $path ) - 1 ];
			$nodes[ $roads[ $i ]['ends'][0] ]['roads'][] = $i;
			$nodes[ $roads[ $i ]['ends'][1] ]['roads'][] = $i;
		}
		$best = null;
		foreach ( $roads as $r ) {
			list( $d, $side ) = self::to_path( $p, $r['path'] );
			if ( $d <= $max_m && ( null === $best || $d < $best['d'] ) ) {
				$best = array( 'd' => $d, 'side' => $side, 'road' => $r );
			}
		}
		if ( ! $best ) {
			return array( '', '' );
		}
		$road  = $best['road'];
		$same  = function ( $a ) { return strtolower( preg_replace( '/\s+/', ' ', trim( $a ) ) ); };
		$cross = '';
		$near  = INF;
		foreach ( array_unique( $road['ends'] ) as $node ) {
			$others = array();
			foreach ( $nodes[ $node ]['roads'] as $i ) {
				if ( $same( $roads[ $i ]['name'] ) !== $same( $road['name'] ) ) {
					$others[] = ( $roads[ $i ]['major'] ? '0' : '1' ) . $roads[ $i ]['name'];
				}
			}
			$d = self::dist( $p[0], $p[1], $nodes[ $node ]['p'][0], $nodes[ $node ]['p'][1] );
			if ( $others && $d < $near ) {
				sort( $others, SORT_STRING );
				$cross = substr( $others[0], 1 );
				$near  = $d;
			}
		}
		$jur = strtoupper( trim( $best['side'] > 0 ? ( $road['left_jurisdiction'] ?: $road['right_jurisdiction'] ) : ( $road['right_jurisdiction'] ?: $road['left_jurisdiction'] ) ) );
		return array( mb_substr( '' !== $cross ? $road['name'] . ' & ' . $cross : $road['name'], 0, 160 ), preg_match( '/\A[A-Z0-9_-]{1,16}\z/', $jur ) ? $jur : '' );
	}

	/**
	 * Where a pin is, in words: the nearest crossing ("Example Pkwy & Model Rd"), the place code of its side of the road
	 * and the town. Never a house number. The roads are Doorhangers' (read as the person asking, kept 12 h per small box);
	 * without them, or with no name for the code, the town is the nearest one the site itself knows.
	 *
	 * @return array{where:string,jur:string,city:string,read:bool} read: the roads were read, so an empty where is an answer
	 */
	public static function where_at( $lat, $lng, $uid ) {
		$out = array( 'where' => '', 'jur' => '', 'city' => '', 'read' => false );
		if ( ! is_numeric( $lat ) || ! is_numeric( $lng ) ) {
			return $out;
		}
		$lat = (float) $lat;
		$lng = (float) $lng;
		$seg = self::roads_near( $lat, $lng, (int) $uid );
		if ( null !== $seg ) {
			list( $where, $jur ) = self::crossing( $seg, $lat, $lng, self::metres( 'near_street' ) );
			$names = zrp_trailer_jurisdictions();
			$out   = array( 'where' => $where, 'jur' => $jur, 'city' => (string) ( $names[ $jur ]['name'] ?? '' ), 'read' => true );
		}
		if ( '' === $out['city'] ) {
			$out['city'] = self::town_at( $lat, $lng );
		}
		return $out;
	}

	/** The road segments around a point, or null when this person may not read them or nothing answered. */
	private static function roads_near( $lat, $lng, $uid ) {
		if ( ! class_exists( 'ZDZ_Capabilities' ) || ! ZDZ_Capabilities::get( self::VERB_ROADS ) ) {
			return null;
		}
		// the box is centred on a grid about 200 m wide, so the signs of one drop share one reading of the roads
		$clat = round( $lat / 0.002 ) * 0.002;
		$clng = round( $lng / 0.002 ) * 0.002;
		$box  = array( 'xmin' => round( $clng - 0.0045, 4 ), 'ymin' => round( $clat - 0.0035, 4 ), 'xmax' => round( $clng + 0.0045, 4 ), 'ymax' => round( $clat + 0.0035, 4 ) );
		$key  = 'zrp_mkw_' . md5( (string) wp_json_encode( $box ) );
		$seg  = ZDZ_Capabilities::can( self::VERB_ROADS, $uid ) ? get_transient( $key ) : false;
		if ( is_array( $seg ) ) {
			return $seg;
		}
		$a = ZDZ_Capabilities::invoke( self::VERB_ROADS, array( 'envelope' => $box ) );
		if ( ! is_array( $a ) || empty( $a['success'] ) || ! empty( $a['denied'] ) ) {
			return null;
		}
		$keep = array_flip( array( 'id', 'name', 'path', 'fnode', 'tnode', 'kind', 'busy', 'major', 'left_jurisdiction', 'right_jurisdiction' ) );
		$seg  = array_values( array_map( function ( $s ) use ( $keep ) { return array_intersect_key( (array) $s, $keep ); }, (array) ( $a['segments'] ?? array() ) ) );
		set_transient( $key, $seg, 43200 );
		return $seg;
	}

	/** The town a point is in, from the site's own place names (looked up on the server); '' when it knows none near. */
	private static function town_at( $lat, $lng ) {
		if ( ! class_exists( 'ZDZ_Media_Geocoder' ) || ! method_exists( 'ZDZ_Media_Geocoder', 'resolve' ) ) {
			return '';
		}
		try {
			$r = ZDZ_Media_Geocoder::resolve( (float) $lat, (float) $lng );
		} catch ( \Throwable $e ) {
			return '';
		}
		return is_array( $r ) ? mb_substr( trim( (string) ( $r['city'] ?? '' ) ), 0, 60 ) : '';
	}

	/**
	 * Is a point at a customer's home, and whose? Asked of Jobs: the nearest house of a Project this person may open, sure
	 * only when it is close and nothing else is as close. The person corrects it with one press. The Project's id is text;
	 * it is kept for that Project's own page and never sent to this app's.
	 *
	 * @return array{0:int,1:string} 1 at a home, and the Project's id ('' when it is not known)
	 */
	public static function home_of( $lat, $lng, $acc, $uid ) {
		$none = array( 0, '' );
		if ( ! is_numeric( $lat ) || ! is_numeric( $lng ) || ! has_filter( 'zdz_notes_project_candidates' ) ) {
			return $none;
		}
		try {
			$list = apply_filters( 'zdz_notes_project_candidates', null, (int) $uid, array( 'lat' => (float) $lat, 'lng' => (float) $lng, 'acc' => is_numeric( $acc ) ? (float) $acc : 20.0 ) );
		} catch ( \Throwable $e ) {
			return $none;
		}
		foreach ( is_array( $list ) ? $list : array() as $x ) {
			$id = is_array( $x ) ? self::project_id( $x['id'] ?? '' ) : '';
			if ( '' !== $id && 'here' === ( $x['why'] ?? '' ) && ! empty( $x['sure'] ) ) {
				return array( 1, $id );
			}
		}
		return $none;
	}

	/** A Project's id as text, or '' for anything that is not one. It is never a number: a cast would name another Project. Pure. */
	public static function project_id( $id ) {
		$id = is_string( $id ) ? trim( $id ) : '';
		return preg_match( '/\A[A-Za-z0-9_-]{1,64}\z/', $id ) ? $id : '';
	}

	/* ------------------------------------------------------------------ when it is due */

	/**
	 * When a trailer is due back, from when it was placed: the place's saved parking rule, else as long as this person left
	 * this trailer last time, else 2 days; back by the evening where the place keeps trailers off its streets at night; and
	 * never past its own booking, or the next booking of the trailer. The rule is said, never used to refuse: a log is the
	 * record of where the trailer is. $read false never starts a reading of a place's rules.
	 *
	 * @return array{0:int,1:string,2:string,3:string} due, why ("rule", "last", "default", "evening"), the rule's line, the street verdict
	 */
	public static function trailer_due( array $p, $placed, $read = true ) {
		$placed = (int) $placed;
		$e      = self::place_rule( (string) $p['jur'], $read );
		if ( $e && ! empty( $e['stay_stated'] ) && (int) $e['max_hours'] > 0 ) {
			$h   = (int) $e['max_hours'];
			$why = 'rule';
		} else {
			$h   = self::last_stay_h( (int) $p['user_id'], (string) $p['trailer'], (int) $p['id'] );
			$why = $h > 0 ? 'last' : 'default';
			$h   = $h > 0 ? $h : 48;
		}
		$due = $placed + $h * 3600;
		if ( $e && 'not_allowed' === $e['overnight'] ) {
			$by = self::back_before_night( $placed, ZRP_Rules::ban( $e ), class_exists( 'ZRP_Trailer' ) ? (int) ( ZRP_Trailer::settings()['evening'] ?? 20 ) : 20 );
			if ( $by < $due ) {
				$due = $by;
				$why = 'evening';
			}
		}
		if ( class_exists( 'ZRP_Book' ) ) {
			list( $due, $why ) = ZRP_Book::cap_due( $p, $placed, $due, $why );
		}
		$street = $e ? (string) $e['street'] : '';
		$line   = $e ? (string) ZRP_Rules::line( $e ) : '';
		if ( 'not_allowed' === $street ) {
			$line .= ' ' . __( 'Logged anyway: it is the record of where the trailer is. Move it soon.', 'zorderz' );
		}
		return array( $due, $why, trim( $line ), $street );
	}

	/**
	 * Where no trailer may stand between two hours of the night: when one placed now must be back. The evening hour or the
	 * start of the banned hours, whichever comes first; parked inside the banned hours, at once.
	 */
	private static function back_before_night( $placed, array $ban, $evening ) {
		list( $from, $to ) = array_map( 'intval', $ban );
		$h  = (int) self::local( $placed, 'G' );
		$in = $from < $to ? ( $h >= $from && $h < $to ) : ( $from === $to || $h >= $from || $h < $to );
		if ( $in ) {
			return $placed;
		}
		$day   = self::local( $placed, 'Y-m-d' );
		$night = self::local_ts( $day . sprintf( ' %02d:00:00', $from ) );
		$night = $night > $placed ? $night : $night + 86400;
		$eve   = self::local_ts( $day . sprintf( ' %02d:00:00', $evening ) );
		return $eve > $placed ? min( $eve, $night ) : $night;
	}

	/** What a place's own code says about a parked trailer, or null when its rules are not kept here. */
	private static function place_rule( $jur, $read = false ) {
		if ( '' === $jur || ! class_exists( 'ZRP_Rules' ) || ! isset( zrp_trailer_jurisdictions()[ $jur ] ) ) {
			return null;
		}
		if ( $read ) {
			ZRP_Rules::early( array( $jur ) );   // read now if it never was
		}
		$e = ZRP_Rules::effective( $jur );
		return is_array( $e ) ? $e : null;
	}

	/** A place's rule as the person looking may read it: the account in Privacy View is never told which person set it. */
	private static function unnamed( array $e ) {
		if ( self::$pv && ! empty( $e['person'] ) ) {
			$e['by'] = 'confirmed' === ( $e['person']['how'] ?? '' ) ? __( 'confirmed by the team', 'zorderz' ) : __( 'set by the team', 'zorderz' );
		}
		return $e;
	}

	/** Hours this person left this trailer out last time (its own due), 0 when there is no last time. */
	public static function last_stay_h( $uid, $trailer, $not_id ) {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT placed_at, due_at FROM ' . self::t_place() . " WHERE user_id = %d AND kind = 'trailer' AND trailer = %s AND start_ok = 1 AND state <> 'undone' AND id <> %d ORDER BY id DESC LIMIT 1", (int) $uid, (string) $trailer, (int) $not_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_place()
		if ( ! is_array( $r ) || empty( $r['placed_at'] ) || empty( $r['due_at'] ) ) {
			return 0;
		}
		$h = (int) round( ( self::ts( $r['due_at'] ) - self::ts( $r['placed_at'] ) ) / 3600 );
		return $h > 0 && $h <= 24 * 30 ? $h : 0;
	}

	/* ------------------------------------------------------------------ a photo as proof */

	private static function no_loc() { return __( 'This photo does not say where it was taken. Take one where it stands, in the app\'s camera.', 'zorderz' ); }
	private static function no_check() { return __( 'The photo check is not on this site yet, so no photo can count as proof.', 'zorderz' ); }

	/** The stored photo's own notes (kept as JSON). */
	public static function media_meta( array $m ) {
		if ( isset( $m['meta'] ) && is_array( $m['meta'] ) ) {
			return $m['meta'];
		}
		$j = isset( $m['meta_json'] ) ? json_decode( (string) $m['meta_json'], true ) : null;
		return is_array( $j ) ? $j : array();
	}

	/**
	 * Does this photo prove the thing, and where and when was it taken? Read here from the stored photo, never from what a
	 * page says: whose it is, its place, its date and the photo check's verdict. No location, no proof.
	 *
	 * @return array{ok:bool,why:string,lat:?float,lng:?float,acc:?int,at:int,at_known:bool} at_known: its own time, not the time it landed
	 */
	public static function judge( array $m, $verdict, $uid ) {
		$meta = self::media_meta( $m );
		$out  = array( 'ok' => false, 'why' => '', 'lat' => null, 'lng' => null, 'acc' => null, 'at' => self::now(), 'at_known' => false );
		if ( (int) ( $m['user_id'] ?? 0 ) !== (int) $uid ) {
			$out['why'] = __( 'This photo is someone else\'s. Take your own.', 'zorderz' );
			return $out;
		}
		if ( is_numeric( $m['gps_lat'] ?? null ) && is_numeric( $m['gps_lng'] ?? null ) && ( 0.0 !== (float) $m['gps_lat'] || 0.0 !== (float) $m['gps_lng'] ) ) {
			$out['lat'] = round( (float) $m['gps_lat'], 7 );
			$out['lng'] = round( (float) $m['gps_lng'], 7 );
		}
		if ( is_numeric( $meta['gps_accuracy'] ?? null ) ) {
			$out['acc'] = (int) round( (float) $meta['gps_accuracy'] );
		}
		$at = self::local_ts( (string) ( $m['captured_at'] ?? '' ) );
		if ( $at > 0 && $at <= self::now() + 600 ) {
			$out['at']       = $at;
			$out['at_known'] = true;
		}
		if ( null === $out['lat'] ) {
			$out['why'] = self::no_loc();
			return $out;
		}
		if ( ! is_array( $verdict ) ) {
			$verdict = is_array( $meta['provenance'] ?? null ) ? $meta['provenance'] : array();
		}
		$p = apply_filters( 'zdz_photo_as_proof', null, $verdict );
		if ( ! is_array( $p ) ) {
			$out['why'] = self::no_check();
			return $out;
		}
		$out['ok']  = ! empty( $p['ok'] );
		$out['why'] = $out['ok'] ? '' : mb_substr( (string) ( $p['why'] ?? '' ) ?: __( 'This photo can\'t be used as proof.', 'zorderz' ), 0, 240 );
		return $out;
	}

	private static function already() { return array( 'linked' => false, 'already' => true ); }

	/**
	 * Attach a photo to a log: a trailer's start or pick-up, a new sign in a drop, or the photo of a sign logged without
	 * one. Idempotent by media id, because a photo is the proof of one thing. $again: the pick-up photo of the last parking,
	 * used once more as the start of a new one ("Log it here").
	 *
	 * @return array|WP_Error { linked, already?, ok, why, sign, item }
	 */
	public static function link( $pid, $role, $sid, $mid, $verdict, $uid, $again = false ) {
		$pid = (int) $pid;
		$sid = (int) $sid;
		$mid = (int) $mid;
		$uid = (int) $uid;
		$p   = self::get( $pid );
		if ( ! $p || 'undone' === $p['state'] ) {
			return self::err( 'gone', __( 'That log was removed.', 'zorderz' ), 410 );
		}
		if ( ! in_array( $role, self::ROLES, true ) ) {
			return self::err( 'role', __( 'Which photo is this?', 'zorderz' ), 400 );
		}
		if ( 'planned' === $p['state'] ) {
			return self::booked_err( $p );   // a booking is a plan; only dropping it off makes it something a photo can prove
		}
		if ( ! self::acts( $p, $uid, 'end' === $role ? 'pickup' : '' ) ) {
			return self::err( 'not_yours', __( 'Only the person who logged it (or an owner) can add its photo.', 'zorderz' ), 403 );
		}
		$m = class_exists( 'ZDZ_User_Media' ) ? ZDZ_User_Media::get_by_id( $mid ) : null;
		if ( is_array( $m ) && 'end' === $role && (int) ( $m['user_id'] ?? 0 ) === $uid ) {
			self::make_private( $m );   // a pick-up photo is its taker's own, even when it links to nothing
		}
		if ( ! $again && self::media_used( $mid ) ) {
			return self::already();
		}
		if ( ! is_array( $m ) ) {
			return self::err( 'no_photo', __( 'That photo could not be read.', 'zorderz' ), 404 );
		}
		$j = self::judge( $m, $verdict, $uid );
		switch ( $role ) {
			case 'start':
				$r = self::link_start( $p, $mid, $j, $uid );
				break;
			case 'end':
				$r = self::link_end( $p, $m, $j, $uid );
				break;
			case 'sign':
				$r = self::link_sign( $p, $mid, $j, $uid );
				break;
			default:
				$r = self::link_sign_photo( $p, $sid, $mid, $j, $uid );
		}
		if ( ! is_int( $r ) ) {
			return $r;
		}
		if ( $r > 0 ) {
			// a sign at a customer's home, or within a home's reach of a booked home pin: its photo is its taker's own, as a
			// pick-up photo is, because its place is the house's
			$s    = self::sign( $r );
			$near = null !== $j['lat'] && class_exists( 'ZRP_Sign_Find' ) && ZRP_Sign_Find::near_home_pin( $pid, $j['lat'], $j['lng'] );
			if ( $s && ( ! empty( $s['at_home'] ) || 'home' === (string) $s['plan_kind'] || $near ) ) {
				self::make_private( $m );
			}
		}
		self::settle( $pid );
		$after = self::get( $pid );
		return array( 'linked' => true, 'ok' => $j['ok'], 'why' => $j['why'], 'sign' => $r, 'item' => self::sees( $after, $uid ) ? self::shape( $after, $uid, true ) : null );
	}

	/** The photo of a trailer where it stands. 0 when linked, else the answer to give. */
	private static function link_start( array $p, $mid, array $j, $uid ) {
		global $wpdb;
		$pid = (int) $p['id'];
		if ( 'trailer' !== $p['kind'] ) {
			return self::err( 'role', __( 'That is not a trailer.', 'zorderz' ), 400 );
		}
		if ( ! empty( $p['start_ok'] ) ) {
			return self::already();   // proven already: the photo stays in the media library
		}
		// one photo wins, its verdict with it, in one statement: a photo that counts is never replaced, and one that does not
		// count never overwrites one that does
		$n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t_place() . ' SET start_media = %d, start_ok = %d, start_why = %s WHERE id = %d AND start_ok = 0', $mid, $j['ok'] ? 1 : 0, $j['why'], $pid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_place(); every value is a placeholder
		if ( ! $n ) {
			return self::already();
		}
		$cur  = self::get( $pid );
		$data = array();
		if ( null !== $j['lat'] && ( $j['ok'] || ( (int) $cur['start_media'] === $mid && empty( $cur['start_ok'] ) ) ) ) {
			$data = array( 'lat' => $j['lat'], 'lng' => $j['lng'], 'acc_m' => $j['acc'] );
			$w    = self::where_at( $j['lat'], $j['lng'], $uid );
			if ( $w['read'] || '' === $p['where_text'] ) {
				$data += array( 'where_text' => $w['where'], 'jur' => $w['jur'], 'city' => $w['city'] );
			}
		}
		if ( $j['ok'] ) {
			$data['placed_at']  = self::utc( $j['at'] );
			list( $due, $why )  = self::trailer_due( array_merge( $cur, $data ), $j['at'] );
			$data['due_at']     = self::utc( $due );
			$data['due_why']    = $why;
		}
		if ( $data ) {
			self::put( $pid, $data );
		}
		return 0;
	}

	/** The photo of a trailer where it was left. Its place is measured from, never kept. */
	private static function link_end( array $p, array $m, array $j, $uid ) {
		global $wpdb;
		$pid = (int) $p['id'];
		if ( 'trailer' !== $p['kind'] || 'out' !== $p['state'] ) {
			return self::err( 'not_out', __( 'That trailer is not out.', 'zorderz' ), 409 );
		}
		if ( empty( $p['start_ok'] ) ) {
			return self::no_start();   // a parking that never counted is not ended into Done: it stays Incomplete
		}
		self::make_private( $m );
		$n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t_place() . " SET end_media = %d, end_ok = %d, end_why = %s, end_by = %d WHERE id = %d AND state = 'out' AND end_ok = 0", (int) $m['id'], $j['ok'] ? 1 : 0, $j['why'], $uid, $pid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_place(); every value is a placeholder
		if ( ! $n ) {
			return self::already();
		}
		$data = array();
		if ( empty( $p['end_logged_at'] ) ) {
			$data['end_logged_at'] = self::utc();
		}
		if ( $j['ok'] ) {
			$data['state']   = 'back';
			$data['end_at']  = self::utc( max( $j['at'], self::ts( $p['placed_at'] ) ) );
			$data['moved_m'] = is_numeric( $p['lat'] ) ? (int) round( self::dist( $p['lat'], $p['lng'], $j['lat'], $j['lng'] ) ) : null;
		}
		if ( $data ) {
			self::put( $pid, $data );
		}
		return 0;
	}

	/** What a sign carries from its drop, and that it stands. */
	private static function sign_out( array $p, $mid ) {
		return array( 'state' => 'out', 'media_id' => $mid, 'promoting' => (string) $p['promoting'], 'design' => (string) $p['design'], 'updated_at' => self::utc() );
	}

	/**
	 * A photo of a sign: a booked pin close by is that sign; a photo taken at a home before its homeowner's no was saved, and
	 * landing after, is that pin's sign, due now; anything else is a sign where it stands. Answers the sign's id.
	 */
	private static function link_sign( array $p, $mid, array $j, $uid ) {
		global $wpdb;
		$pid = (int) $p['id'];
		if ( 'signs' !== $p['kind'] ) {
			return self::err( 'role', __( 'That is not a drop of yard signs.', 'zorderz' ), 400 );
		}
		$find = null !== $j['lat'] && class_exists( 'ZRP_Sign_Find' );
		$pin  = $find ? ZRP_Sign_Find::pin_for( $pid, $j['lat'], $j['lng'] ) : null;
		$from = 'planned';
		if ( ! $pin && $find ) {
			$pin  = ZRP_Sign_Find::no_pin_for( $pid, $j['lat'], $j['lng'], $j['at'], $j['at_known'] );
			$from = 'undone';
		}
		if ( $pin ) {
			$row   = self::sign_fields( $p, $j, $uid, $pin, (int) $pin['plan_days'] );
			$where = array( 'id' => (int) $pin['id'], 'state' => $from );
			if ( 'undone' === $from ) {
				$row['due_at']    = self::utc( min( self::ts( $row['due_at'] ) ?: self::now(), self::now() ) );
				$where['plan_ok'] = 'no';
			}
			$done = $wpdb->update( self::t_sign(), $row + self::sign_out( $p, $mid ), $where );
			if ( false === $done && self::media_used( $mid ) ) {
				return self::already();   // the unique media key: the photo got there another way first
			}
			if ( $done ) {
				return (int) $pin['id'];
			}
		}
		$have = self::signs_of( $pid, true );
		if ( count( $have ) >= self::MAX_SIGNS ) {
			/* translators: %d: how many signs one drop may hold */
			return self::err( 'too_many', sprintf( __( 'That drop has %d signs. Log the next ones as a new drop.', 'zorderz' ), self::MAX_SIGNS ), 409 );
		}
		$left = $find ? (int) ZRP_Sign_Find::left_days( $pid, $j['lat'], $j['lng'] ) : 0;   // a pin left off close by: its days still hold
		$row  = self::sign_fields( $p, $j, $uid, null, $left ) + self::sign_out( $p, $mid )
			+ array( 'placement_id' => $pid, 'n' => self::next_n( $have ), 'user_id' => (int) $p['user_id'], 'created_at' => self::utc(), 'plan_days' => $left );
		if ( ! $wpdb->insert( self::t_sign(), $row ) ) {
			return self::already();
		}
		return (int) $wpdb->insert_id;
	}

	/** The photo of a sign that has none that counts. Answers the sign's id. */
	private static function link_sign_photo( array $p, $sid, $mid, array $j, $uid ) {
		global $wpdb;
		$s = self::sign( $sid );
		if ( ! $s || (int) $s['placement_id'] !== (int) $p['id'] || 'undone' === $s['state'] ) {
			return self::err( 'no_sign', __( 'Which sign?', 'zorderz' ), 404 );
		}
		if ( 'planned' === $s['state'] ) {
			return self::err( 'not_placed', __( 'That pin has no sign yet: its photo at the pin places it.', 'zorderz' ), 409 );
		}
		if ( ! empty( $s['proof_ok'] ) ) {
			return self::already();
		}
		$was  = (int) $s['media_id'];
		$data = array( 'media_id' => $mid ) + self::sign_fields( $p, $j, $uid, $s );
		$n    = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t_sign() . ' SET media_id = %d WHERE id = %d AND proof_ok = 0', $mid, $sid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_sign(); every value is a placeholder
		if ( ! $n ) {
			return self::already();
		}
		self::put_sign( $sid, $data );
		if ( $was > 0 && $was !== $mid ) {
			// the photo it replaces is on no sign now, and may show a lawn not known to be a home yet: its taker's own
			self::make_private( ZDZ_User_Media::get_by_id( $was ) );
		}
		return $sid;
	}

	private static function next_n( array $signs ) {
		$n = 1;
		foreach ( $signs as $s ) {
			$n = max( $n, (int) $s['n'] + 1 );
		}
		return $n;
	}

	/** A booking is a plan: a photo proves it only after Drop it off (a trailer) or Start (signs). */
	private static function booked_err( array $p ) {
		return 'signs' === $p['kind']
			? self::err( 'not_dropped', __( 'These signs are booked, not placed yet. Press Start first.', 'zorderz' ), 409 )
			: self::err( 'not_dropped', __( 'This trailer is booked, not placed yet. Press Drop it off first.', 'zorderz' ), 409 );
	}

	private static function no_start() {
		return self::err( 'no_start', __( 'This parking has no photo of where it stood that counts yet. Add that first.', 'zorderz' ), 409 );
	}

	/**
	 * The photo made its taker's own in the media library, because it may show where someone lives. A write that fails puts
	 * the photo on a list that is tried again (retry_private) until it is written or the photo is gone.
	 */
	public static function make_private( $m ) {
		if ( ! is_array( $m ) || empty( $m['id'] ) || 'private' === (string) ( $m['privacy'] ?? '' ) || ! class_exists( 'ZDZ_User_Media' ) ) {
			return;
		}
		if ( ZDZ_User_Media::update( (int) $m['id'], array( 'privacy' => 'private' ) ) ) {
			return;
		}
		$ids   = self::to_private();
		$ids[] = (int) $m['id'];
		update_option( 'zrp_photos_to_private', array_slice( array_values( array_unique( $ids ) ), -200 ), false );
	}

	private static function to_private() {
		$ids = get_option( 'zrp_photos_to_private', array() );
		return is_array( $ids ) ? array_values( array_filter( array_map( 'intval', $ids ) ) ) : array();
	}

	/**
	 * The photos whose privacy could not be written, tried again. One written, private already or gone leaves the list; one
	 * the store could not read or write stays. The list is read again before it is saved, so one added meanwhile is kept.
	 */
	public static function retry_private() {
		global $wpdb;
		$ids = self::to_private();
		if ( ! $ids || ! class_exists( 'ZDZ_User_Media' ) ) {
			return;
		}
		$done = array();
		foreach ( $ids as $mid ) {
			$m = ZDZ_User_Media::get_by_id( $mid );
			if ( ! is_array( $m ) ) {
				if ( '' === (string) ( $wpdb->last_error ?? '' ) ) {
					$done[] = $mid;
				}
				continue;
			}
			if ( 'private' === (string) ( $m['privacy'] ?? '' ) || ZDZ_User_Media::update( $mid, array( 'privacy' => 'private' ) ) ) {
				$done[] = $mid;
			}
		}
		if ( $done ) {
			update_option( 'zrp_photos_to_private', array_values( array_diff( self::to_private(), $done ) ), false );
		}
	}

	/**
	 * A sign's fields from its photo: its pin and words, at a home or not, and when it is due (from the photo's own date when
	 * it counts). What a person said about a home, and a booked home pin, stand. $days_cap: a booked pin's days, at most.
	 */
	private static function sign_fields( array $p, array $j, $uid, $old = null, $days_cap = 0 ) {
		$f    = array( 'proof_ok' => $j['ok'] ? 1 : 0, 'proof_why' => $j['ok'] ? '' : $j['why'] );
		$home = $old ? (int) $old['at_home'] : 0;
		if ( null !== $j['lat'] ) {
			$w  = self::where_at( $j['lat'], $j['lng'], $uid );
			$f += array( 'lat' => $j['lat'], 'lng' => $j['lng'], 'acc_m' => $j['acc'], 'where_text' => $w['where'], 'jur' => $w['jur'], 'city' => $w['city'] );
			self::sign_rules_for( $w['jur'] );
			if ( ! $old || ! in_array( (string) $old['home_by'], array( 'person', 'pin' ), true ) ) {
				list( $home, $project ) = self::home_of( $j['lat'], $j['lng'], $j['acc'], $uid );
				$f += array( 'at_home' => $home, 'home_by' => 'auto', 'home_project' => $project );
			}
		}
		$placed = $j['ok'] ? $j['at'] : ( $old && $old['placed_at'] ? self::ts( $old['placed_at'] ) : self::now() );
		$due    = $placed + self::stay_days( $home, (int) ( $days_cap ?: ( $old['plan_days'] ?? 0 ) ) ) * 86400;
		if ( $old && 'no' === (string) $old['plan_ok'] && self::ts( $old['due_at'] ) ) {
			$due = min( $due, self::ts( $old['due_at'] ) );   // after a homeowner's no it stays due
		}
		return $f + array( 'placed_at' => self::utc( $placed ), 'due_at' => self::utc( $due ) );
	}

	/** How many days a sign stays: the app's for a home or anywhere else, never more than its booked pin's (when it has one). */
	private static function stay_days( $home, $cap ) {
		return $cap > 0 ? min( self::sign_days( $home ), $cap ) : self::sign_days( $home );
	}

	/** A sign stands in a place: that place's yard-sign rules are read if they never were. Never for a test sign. */
	private static function sign_rules_for( $jur ) {
		if ( ! self::$pv && '' !== (string) $jur && class_exists( 'ZRP_Sign_Rules' ) ) {
			ZRP_Sign_Rules::ensure( (string) $jur );
		}
	}

	/** After any change to a drop's signs: its due day (the first sign still out), its place (its first sign), and Back once every sign is. */
	public static function settle( $pid ) {
		$p = self::get( $pid );
		if ( ! $p || 'signs' !== $p['kind'] || 'undone' === $p['state'] ) {
			return;
		}
		$signs  = self::signs_of( $pid );
		$out    = 0;
		$due    = 0;
		$placed = 0;
		$last   = 0;
		foreach ( $signs as $s ) {
			if ( 'out' === $s['state'] ) {
				$out++;
				$t   = self::ts( $s['due_at'] );
				$due = $t && ( ! $due || $t < $due ) ? $t : $due;
			}
			$t      = $s['proof_ok'] ? self::ts( $s['placed_at'] ) : 0;
			$placed = $t && ( ! $placed || $t < $placed ) ? $t : $placed;
			$last   = max( $last, self::ts( $s['back_at'] ) );
		}
		$data = array( 'due_at' => $due ? self::utc( $due ) : null );
		if ( $signs ) {
			$first = $signs[0];
			$data += array( 'lat' => $first['lat'], 'lng' => $first['lng'], 'where_text' => $first['where_text'], 'jur' => $first['jur'], 'city' => $first['city'], 'placed_at' => $placed ? self::utc( $placed ) : null );
		}
		$pins = class_exists( 'ZRP_Sign_Find' ) ? count( ZRP_Sign_Find::planned( $pid ) ) : 0;   // a booked pin not placed yet keeps the drop out
		$back = $signs && ! $out && ! $pins;
		self::put( $pid, $data + array( 'state' => $back ? 'back' : 'out', 'end_at' => $back ? self::utc( $last ? $last : null ) : null ) );
	}

	/* ------------------------------------------------------------------ the camera and the capture ids */

	/** What the page hands the camera in options.for, so a photo knows which log it is for. */
	public static function cam( $kind, $ref ) { return array( 'app' => self::APP, 'kind' => $kind, 'ref' => $ref ); }

	/** Can the camera on this site carry that? Without it the page offers Upload the photo alone. */
	public static function camera_ready() { return function_exists( 'zcam_for_context' ); }

	/** The camera saved a photo taken for some app: ours is linked, as the person who took it, and its history kept. */
	public static function camera_saved( $mid, $for = null, $uid = 0, $verdict = null ) {
		$who = (int) $uid > 0 ? (int) $uid : get_current_user_id();
		ZRP_Events::run( function () use ( $mid, $for, $who, $verdict ) { self::on_camera( $mid, $for, $who, $verdict ); }, $who );
	}

	/** Link a photo saved with options.for from this app. Another app's, a bad reference or an unknown kind links nothing. */
	public static function on_camera( $mid, $for, $uid = 0, $verdict = null ) {
		if ( ! is_array( $for ) || self::APP !== (string) ( $for['app'] ?? '' ) ) {
			return;
		}
		$kind = (string) ( $for['kind'] ?? '' );
		if ( ! isset( self::KINDS[ $kind ] ) || ! preg_match( '/\A(?:([ps])(\d{1,12})|c([A-Za-z0-9]{8,36}))\z/', (string) ( $for['ref'] ?? '' ), $m ) ) {
			return;
		}
		$uid  = (int) $uid > 0 ? (int) $uid : get_current_user_id();
		$role = self::KINDS[ $kind ];
		if ( 'end' === $role && class_exists( 'ZDZ_User_Media' ) ) {
			$photo = ZDZ_User_Media::get_by_id( (int) $mid );
			if ( is_array( $photo ) && (int) $photo['user_id'] === $uid ) {
				self::make_private( $photo );   // before anything that might refuse it
			}
		}
		if ( ! empty( $m[3] ) ) {
			// the page opened the camera in the tap itself, before its log had an id: the log carries the page's key. Not
			// saved yet: the capture ids the page posts when the camera closes find the photo later
			$p = self::by_client( $uid, $m[3] );
			if ( $p ) {
				self::link( (int) $p['id'], 'sign_photo' === $role ? 'sign' : $role, 0, (int) $mid, $verdict, $uid );
			}
			return;
		}
		if ( 's' === $m[1] ) {
			$s = self::sign( (int) $m[2] );
			if ( $s ) {
				self::link( (int) $s['placement_id'], 'sign_photo', (int) $s['id'], (int) $mid, $verdict, $uid );
			}
			return;
		}
		self::link( (int) $m[2], 'sign_photo' === $role ? 'sign' : $role, 0, (int) $mid, $verdict, $uid );
	}

	/*
	 * A camera opened for a booked drop's signs and not closed since: its photos may come with no capture id posted (a page
	 * that reloaded), so such a drop is never called off or sent back to booked for CAM_S after. Lost with the object
	 * cache, it only shortens that.
	 */
	public static function cam_key( $pid ) { return 'zrp_cam_' . ( self::$pv ? 'pv' : '' ) . (int) $pid; }
	public static function cam_open( $pid ) { set_transient( self::cam_key( $pid ), self::now(), self::CAM_S ); }
	public static function cam_shut( $pid ) { delete_transient( self::cam_key( $pid ) ); }
	public static function cam_since( $pid ) {
		$t = (int) get_transient( self::cam_key( $pid ) );
		return $t > 0 && $t > self::now() - self::CAM_S ? $t : 0;
	}

	/** How many photos posted from the camera are still on their way (posted within $within seconds; 0: any). */
	public static function waiting( array $p, $within = 0 ) {
		return count( array_filter( self::expect_of( $p ), function ( $x ) use ( $within ) { return ! $within || (int) ( $x['t'] ?? 0 ) >= self::now() - (int) $within; } ) );
	}

	/** The capture ids waiting on a log: rows { u: id, r: role, s: sign, by: whose, t: when posted }. */
	private static function expect_of( array $p ) {
		$e = $p['expect'] ? json_decode( (string) $p['expect'], true ) : array();
		return is_array( $e ) ? array_values( array_filter( $e, 'is_array' ) ) : array();
	}

	/**
	 * Find the photos of ids posted earlier, as they land, and link them. Answers whether anything changed.
	 *
	 * A photo counts here only when it says it was for this log, or says nothing and was taken no earlier than ten minutes
	 * before the log was made (a phone's clock may be off); any other is another session's, and never this log's proof. What
	 * a photo logs is its taker's, whoever's request found it. The list is written back from a fresh read, less what was
	 * settled here, so ids posted meanwhile stay.
	 */
	public static function reconcile( array $p ) {
		$e = self::expect_of( $p );
		if ( ! $e || ! class_exists( 'ZDZ_User_Media' ) ) {
			return false;
		}
		$done  = array();
		$old   = self::now() - self::UID_DAYS * 86400;
		$since = self::ts( $p['created_at'] ) - 600;
		foreach ( $e as $x ) {
			$by = (int) ( $x['by'] ?? 0 );
			$u  = (string) ( $x['u'] ?? '' );
			if ( $by <= 0 || '' === $u || (int) ( $x['t'] ?? 0 ) < $old ) {
				$done[ $u ] = true;
				continue;
			}
			$m = ZDZ_User_Media::get_by_source_ref( $by, 'photo:uid:' . $u );
			if ( ! is_array( $m ) ) {
				continue;   // not landed yet: look again next time
			}
			$done[ $u ] = true;
			$meta = self::media_meta( $m );
			$for  = is_array( $meta['for'] ?? null ) ? $meta['for'] : null;
			$refs = array( 'p' . (int) $p['id'], 's' . (int) ( $x['s'] ?? 0 ) );
			if ( '' !== (string) $p['client_ref'] ) {
				$refs[] = 'c' . (string) $p['client_ref'];
			}
			$mine = ! $for || ( self::APP === ( $for['app'] ?? '' ) && in_array( (string) ( $for['ref'] ?? '' ), $refs, true ) );
			$at   = self::local_ts( (string) ( $m['captured_at'] ?? '' ) );
			if ( ! $mine || ( ! $for && $at > 0 && $at < $since ) ) {
				continue;
			}
			$r = ZRP_Events::as_person( $by, function () use ( $p, $x, $m, $by ) {
				return self::link( (int) $p['id'], (string) ( $x['r'] ?? '' ), (int) ( $x['s'] ?? 0 ), (int) $m['id'], null, $by );
			} );
			if ( is_wp_error( $r ) && 'no_photo' === $r->get_error_code() ) {
				unset( $done[ $u ] );
			}
		}
		if ( ! $done ) {
			return false;
		}
		$now  = self::get( (int) $p['id'] );
		$keep = array_values( array_filter( self::expect_of( $now ?: $p ), function ( $x ) use ( $done ) { return ! isset( $done[ (string) ( $x['u'] ?? '' ) ] ); } ) );
		self::put( (int) $p['id'], array( 'expect' => $keep ? wp_json_encode( $keep ) : null ) );
		return true;
	}

	/* ------------------------------------------------------------------ the shape a page, Projects and Jobs see */

	private static function pin( $lat, $lng ) {
		return is_numeric( $lat ) && is_numeric( $lng ) ? array( round( (float) $lat, 6 ), round( (float) $lng, 6 ) ) : null;
	}

	/** "2 d left", or "overdue 3 h". */
	private static function left_words( $due ) {
		$now = self::now();
		if ( ! $due ) {
			return '';
		}
		/* translators: %s: a length of time */
		return $now > $due ? sprintf( __( 'overdue %s', 'zorderz' ), self::span( $now - $due ) ) : sprintf( __( '%s left', 'zorderz' ), self::span( $due - $now ) );
	}

	/** overdue, due (today, or earlier) or out, for something that is out and proven. */
	private static function out_status( $due ) {
		$now = self::now();
		if ( ! $due ) {
			return 'out';
		}
		return $now > $due ? 'overdue' : ( self::local( $due, 'Y-m-d' ) <= self::local( $now, 'Y-m-d' ) ? 'due' : 'out' );
	}

	/** Mark an item as one that does not count yet: what is missing, and the step that adds it. */
	private static function incomplete( array $it, $what, $do, $label, $role ) {
		return array_merge( $it, array( 'status' => 'incomplete', 'incomplete' => true, 'missing_what' => $what, 'next' => array( 'do' => $do, 'label' => $label, 'role' => $role ) ) );
	}

	/**
	 * One log, shaped for this viewer. Call it only for a viewer who sees() it. $full: with each sign, the history and what
	 * may be done, for this app's own page. Null when there is nothing to show. What is missing is worked out on every
	 * read from the stored photos and verdicts, never kept as a flag, so a photo that lands late fixes it by itself.
	 */
	public static function shape( $p, $viewer, $full = false ) {
		if ( ! is_array( $p ) ) {
			return null;
		}
		$viewer = (int) $viewer;
		$is_t   = 'trailer' === $p['kind'];
		$all    = $is_t ? self::trailers() : array();
		$due    = self::ts( $p['due_at'] );
		$placed = self::ts( $p['placed_at'] );
		$back   = self::ts( $p['end_at'] );
		$stamp  = function ( $t ) { return $t ? self::local( $t, 'Y-m-d\TH:i' ) : ''; };
		$it     = array(
			'id'           => (int) $p['id'],
			'key'          => $p['kind'] . ':' . (int) $p['id'],
			'kind'         => $is_t ? 'trailer' : 'signs',
			'title'        => $is_t ? self::trailer_name( $p['trailer'], $all ) : __( 'Yard signs', 'zorderz' ),
			'trailer'      => (string) $p['trailer'],
			'color'        => (string) ( $all[ $p['trailer'] ]['color'] ?? '' ),
			'where'        => (string) $p['where_text'],
			'city'         => (string) $p['city'],
			'who'          => self::initials( (int) $p['user_id'] ),
			'mine'         => (int) $p['user_id'] === $viewer,
			'placed'       => self::words( $placed ),
			'placed_at'    => $stamp( $placed ),
			'due'          => self::words( $due ),
			'due_at'       => $stamp( $due ),
			'back'         => self::words( $back ),
			'back_at'      => $stamp( $back ),
			'promoting'    => (string) $p['promoting'],
			'status'       => 'out',
			'section'      => 'now',
			'overdue'      => false,
			'incomplete'   => false,
			'missing_what' => '',
			'line'         => '',
			'photos'       => 0,
			'count'        => null,
			'pin'          => self::pin( $p['lat'], $p['lng'] ),
			'open'         => array( 'app' => self::APP, 'options' => array( 'mkt' => (int) $p['id'] ) ),
			'next'         => null,
		);
		if ( 'planned' === $p['state'] ) {
			$it = class_exists( 'ZRP_Book' ) ? ZRP_Book::shape( $p, $it, $viewer, $full ) : null;   // a booking, in Coming up
			return $full ? self::with_history( $it, $viewer ) : $it;
		}
		$signs = null;
		if ( $is_t ) {
			$it = self::shape_trailer( $p, $it, $full );
		} else {
			$signs = self::signs_of( (int) $p['id'] );
			$it    = self::shape_signs( $p, $it, $signs, $full );
		}
		if ( 'back' === $it['status'] ) {
			$it['section'] = $back && $back < self::now() - self::DONE_DAYS * 86400 ? 'older' : 'done';
		}
		if ( $full ) {
			$it['can'] = array(
				'act'    => self::acts( $p, $viewer ),
				'pickup' => self::acts( $p, $viewer, 'pickup' ),
				'undo'   => self::undoable( $p, $viewer ),
				'leave'  => ! empty( $it['placing'] ) && ! empty( $it['left_off'] ) && self::acts( $p, $viewer ),
				'again'  => $is_t && self::may_again( $p, $viewer ),
			);
			$it['created'] = self::ts( $p['created_at'] );
		}
		$it = self::with_photos( $p, $it, $signs, $viewer, $full );
		return $full ? self::with_history( $it, $viewer ) : $it;
	}

	private static function shape_trailer( array $p, array $it, $full ) {
		$due    = self::ts( $p['due_at'] );
		$placed = self::ts( $p['placed_at'] );
		$back   = self::ts( $p['end_at'] );
		$it['photos'] = ( $p['start_media'] ? 1 : 0 ) + ( $p['end_media'] ? 1 : 0 );
		if ( 'back' === $p['state'] ) {
			$it['status']  = 'back';
			$it['out_for'] = $placed && $back ? self::span( $back - $placed ) : '';
			$it['moved_m'] = null === $p['moved_m'] ? null : (int) $p['moved_m'];
			return $it;
		}
		if ( empty( $p['start_ok'] ) ) {
			$why = $p['start_media'] ? ( $p['start_why'] ?: __( 'Its photo can\'t count as proof.', 'zorderz' ) ) : __( 'No photo of the trailer where it stands yet.', 'zorderz' );
			return self::incomplete( $it, $why, 'photo', __( 'Take the photo', 'zorderz' ), 'start' );
		}
		$it['out_for'] = self::span( self::now() - $placed );
		if ( $p['end_logged_at'] ) {
			$why = $p['end_media'] ? ( $p['end_why'] ?: __( 'The pick-up photo can\'t count as proof.', 'zorderz' ) ) : __( 'Picked up: no photo of where you left it yet.', 'zorderz' );
			$it  = self::incomplete( $it, $why, 'photo', __( 'Take the photo where you leave it', 'zorderz' ), 'end' );
		} else {
			$it['status'] = self::out_status( $due );
			$it['next']   = array( 'do' => 'pickup', 'label' => __( 'Pick up or move it', 'zorderz' ), 'role' => 'end' );
		}
		$it['overdue'] = $due && self::now() > $due;
		$it['left']    = self::left_words( $due );
		if ( ! $full ) {
			return $it;
		}
		$e = self::place_rule( (string) $p['jur'] );
		if ( $e ) {
			$it['line'] = trim( ZRP_Rules::line( self::unnamed( $e ) ) . ( 'not_allowed' === $e['street'] ? ' ' . __( 'Logged anyway: move it soon.', 'zorderz' ) : '' ) );
		}
		if ( ! self::$pv && class_exists( 'ZRP_Zones' ) && is_numeric( $p['lat'] ) && is_numeric( $p['lng'] ) ) {
			$it['zones'] = ZRP_Zones::lines_for( array( array( (float) $p['lat'], (float) $p['lng'] ) ), (int) $p['user_id'], (string) $p['promoting'] );
		}
		$off = class_exists( 'ZRP_Book' ) ? ZRP_Book::off_plan_m( $p ) : null;
		if ( null !== $off ) {
			$it['off_plan_m'] = $off;
			/* translators: %s: a distance */
			$it['line'] = trim( $it['line'] . ' ' . sprintf( __( 'Parked %s from the booked spot.', 'zorderz' ), self::far( $off ) ) );
		}
		return $it;
	}

	/** "5 of 7 back, 1 missing". */
	private static function back_words( array $c ) {
		/* translators: 1: signs back, 2: signs in the drop */
		$s = sprintf( __( '%1$d of %2$d back', 'zorderz' ), $c['back'], $c['total'] );
		/* translators: %d: signs missing */
		return $c['missing'] ? $s . ', ' . sprintf( __( '%d missing', 'zorderz' ), $c['missing'] ) : $s;
	}

	/** "3 out · 2 back · 1 missing". */
	private static function out_words( array $c, $always_out = true ) {
		$bits = array();
		if ( $always_out || $c['out'] ) {
			/* translators: %d: signs out */
			$bits[] = sprintf( __( '%d out', 'zorderz' ), $c['out'] );
		}
		if ( $c['back'] ) {
			/* translators: %d: signs back */
			$bits[] = sprintf( __( '%d back', 'zorderz' ), $c['back'] );
		}
		if ( $always_out && $c['missing'] ) {
			/* translators: %d: signs missing */
			$bits[] = sprintf( __( '%d missing', 'zorderz' ), $c['missing'] );
		}
		return implode( ' · ', $bits );
	}

	private static function no_proof_words( $n ) {
		/* translators: %d: how many signs */
		return 1 === $n ? __( 'One sign has no photo that counts yet.', 'zorderz' ) : sprintf( _n( '%d sign has no photo that counts yet.', '%d signs have no photo that counts yet.', $n, 'zorderz' ), $n );
	}

	private static function shape_signs( array $p, array $it, array $signs, $full ) {
		$now   = self::now();
		$due   = self::ts( $p['due_at'] );
		$find  = class_exists( 'ZRP_Sign_Find' );
		$pins  = $find ? ZRP_Sign_Find::planned( (int) $p['id'] ) : array();
		$today = self::local( $now, 'Y-m-d' );
		$c     = array( 'total' => count( $signs ), 'out' => 0, 'back' => 0, 'missing' => 0, 'incomplete' => 0, 'live' => 0, 'planned' => count( $pins ),
			'asking' => $find ? (int) ZRP_Sign_Find::asking( (int) $p['id'] ) : 0, 'due' => 0 );
		$first = null;
		$soon  = null;   // the first sign out and due by today
		$later = 0;
		foreach ( $signs as $s ) {
			$c[ in_array( $s['state'], array( 'out', 'back', 'missing' ), true ) ? $s['state'] : 'out' ]++;
			$c['incomplete'] += empty( $s['proof_ok'] ) ? 1 : 0;                                 // picked up or missing, one never proven still does not count
			$c['live']       += ! empty( $s['proof_ok'] ) && 'out' === $s['state'] ? 1 : 0;      // out and proven: what "signs out" counts
			$it['photos']    += $s['media_id'] ? 1 : 0;
			$first            = ! $first && '' !== $s['where_text'] ? $s : $first;
			$t                = 'out' === $s['state'] ? self::ts( $s['due_at'] ) : 0;
			if ( $t && self::local( $t, 'Y-m-d' ) <= $today ) {
				$c['due']++;
				$soon = $soon ? $soon : $s;
			} elseif ( $t && ( ! $later || $t < $later ) ) {
				$later = $t;
			}
		}
		/* translators: %d: how many more */
		$more             = function ( $n ) { return $n > 1 ? ' ' . sprintf( __( '+%d more', 'zorderz' ), $n - 1 ) : ''; };
		$at               = $soon ? ( (string) $soon['where_text'] ?: (string) $soon['plan_where'] ) : '';
		$it['due_where']  = '' !== $at ? $at . $more( $c['due'] ) : '';
		$it['rest_until'] = $soon && $later ? self::day_words( $later ) : '';   // the others stand until then
		$it['count']      = $c;
		$it['design']      = (string) $p['design'];
		$it['design_name'] = (string) ( ZRP_Signs::designs()[ $it['design'] ]['name'] ?? '' );
		if ( $first ) {
			$it['where'] = $first['where_text'] . $more( $c['total'] );
			$it['city']  = (string) $first['city'];
		} elseif ( '' === $it['where'] && ( $pins || ! empty( $p['booked_at'] ) ) ) {
			$it['where'] = (string) $p['plan_where'];   // a booked drop started, no sign placed yet
			$it['city']  = (string) $p['plan_city'];
		}
		$add = __( 'Add the photos', 'zorderz' );
		if ( 'back' === $p['state'] ) {
			$it['line'] = self::back_words( $c );
			$it         = $c['incomplete'] ? self::incomplete( $it, self::no_proof_words( $c['incomplete'] ), 'open', $add, 'sign_photo' ) : array_merge( $it, array( 'status' => 'back' ) );
		} else {
			$none = ! $c['total'] && ! $c['planned'];
			if ( $none && ! empty( $p['booked_at'] ) && $find && ZRP_Sign_Find::may_still_come( $p ) ) {
				// a booked drop left off with nothing placed, while a photo may still come: said, with no step to nag
				$n                 = self::waiting( $p );
				/* translators: %d: how many photos */
				$it['waiting_cam'] = $n ? sprintf( _n( 'Waiting for %d photo from the camera', 'Waiting for %d photos from the camera', $n, 'zorderz' ), $n ) : __( 'Waiting for photos from the camera', 'zorderz' );
			} elseif ( $none && ! empty( $p['booked_at'] ) ) {
				$no = $find && ZRP_Sign_Find::no_took( (int) $p['id'] );
				$it = self::incomplete( $it, $no ? __( 'The homeowner said no, so nothing is left to place: remove it.', 'zorderz' ) : __( 'Nothing was placed: remove it.', 'zorderz' ), 'remove', __( 'Remove', 'zorderz' ), '' );
			} elseif ( $none ) {
				$it = self::incomplete( $it, __( 'No sign photos yet.', 'zorderz' ), 'photo', __( 'Take the sign photos', 'zorderz' ), 'sign' );
			} elseif ( $c['incomplete'] ) {
				$it = self::incomplete( $it, self::no_proof_words( $c['incomplete'] ), 'open', $add, 'sign_photo' );
			}
			$it['overdue'] = $due && $now > $due;
			if ( ! $it['incomplete'] ) {
				$it['status'] = self::out_status( $due );
				$it['next']   = array( 'do' => 'pickup', 'role' => '', 'label' => $c['due'] && $c['due'] < $c['out']
					/* translators: %d: how many signs */
					? sprintf( _n( 'Pick up %d sign', 'Pick up %d signs', $c['due'], 'zorderz' ), $c['due'] ) : __( 'Pick up the signs', 'zorderz' ) );
			}
			$it['left'] = self::left_words( $due );
			$it['line'] = self::out_words( $c );
			if ( ! empty( $it['waiting_cam'] ) ) {
				$it['line'] = $it['waiting_cam'];
				$it['next'] = null;
			}
			if ( $c['planned'] ) {
				// a booked drop being placed, pin to pin. A flag beside the status, so a sign with no photo that counts, or one
				// come due, keeps its own status and next step; from the evening of the day it was started: place the rest or leave them off
				$it['placing']  = true;
				$it['left_off'] = ZRP_Sign_Find::evening_passed( $p );
				/* translators: 1: signs placed, 2: signs booked */
				$it['line']     = implode( ' · ', array_filter( array( sprintf( __( '%1$d of %2$d placed', 'zorderz' ), $c['total'], $c['total'] + $c['planned'] ), self::out_words( $c, false ) ) ) ) . ZRP_Sign_Find::ask_words( $c['asking'] );
				if ( ! $it['incomplete'] && 'out' === $it['status'] ) {
					$it['next'] = array( 'do' => 'place', 'label' => $c['total'] ? __( 'Place the rest', 'zorderz' ) : __( 'Place the signs', 'zorderz' ), 'role' => 'sign' );
				}
			}
		}
		return $full ? self::shape_signs_full( $p, $it, $signs, $pins ) : $it;
	}

	/** What this app's own page also needs of a drop: each sign, its design's stock, the rules where it stands, the zones. */
	private static function shape_signs_full( array $p, array $it, array $signs, array $pins ) {
		$now                = self::now();
		$it['design_words'] = '' !== $it['design'] ? ZRP_Signs::drop_words( $it['design'] ) : '';
		$it['rules']        = self::sign_rule_lines( $signs, $it['design'] );
		if ( ! self::$pv && class_exists( 'ZRP_Zones' ) ) {
			$pts = array();
			foreach ( $signs as $s ) {
				if ( 'out' === $s['state'] && ! empty( $s['proof_ok'] ) && is_numeric( $s['lat'] ) && is_numeric( $s['lng'] ) ) {
					$pts[] = array( (float) $s['lat'], (float) $s['lng'] );
				}
			}
			$it['zones'] = ZRP_Zones::lines_for( $pts, (int) $p['user_id'], (string) $p['promoting'], $it['design'] );
		}
		if ( $pins ) {
			$it['pins'] = ZRP_Sign_Find::pins_out( $pins );
		}
		$it['signs'] = array_map( function ( $s ) use ( $now ) {
			$due = self::ts( $s['due_at'] );
			$out = 'out' === $s['state'];
			$row = array(
				'id'           => (int) $s['id'],
				'n'            => (int) $s['n'],
				'where'        => (string) $s['where_text'],
				'city'         => (string) $s['city'],
				'state'        => (string) $s['state'],
				'proof'        => ! empty( $s['proof_ok'] ),
				'missing_what' => ! empty( $s['proof_ok'] ) ? '' : ( $s['media_id'] ? ( $s['proof_why'] ?: __( 'Its photo can\'t count as proof.', 'zorderz' ) ) : __( 'No photo of this sign yet.', 'zorderz' ) ),
				'at_home'      => ! empty( $s['at_home'] ),
				'due'          => self::day_words( $due ),
				'overdue'      => $out && $due && $now > $due,
				'due_now'      => $out && $due && self::local( $due, 'Y-m-d' ) <= self::local( $now, 'Y-m-d' ),
				'promoting'    => (string) $s['promoting'],
				'design'       => (string) $s['design'],
				'back'         => self::words( self::ts( $s['back_at'] ) ),
				'pin'          => self::pin( $s['lat'], $s['lng'] ),
			);
			if ( 'home' === $s['plan_kind'] ) {
				// a home offered from the business's own work: the person opens its Project to answer, so its id is theirs to have
				$row['home'] = array( 'project' => self::project_id( $s['plan_project'] ) ?: self::project_id( $s['home_project'] ), 'ok' => (string) $s['plan_ok'] );
			}
			return $row;
		}, $signs );
		if ( class_exists( 'ZRP_Sign_Find' ) && in_array( $p['state'], array( 'out', 'back' ), true ) ) {
			$it['homes_off'] = ZRP_Sign_Find::homes_off( (int) $p['id'] );
		}
		return $it;
	}

	/**
	 * What each place's own code says about the drop's signs that stand now, said and never used to refuse: per place, one
	 * line for signs at corners and one for signs at customers' homes, each with the size check for the signs' design. A
	 * place that allows no signs at corners adds that it was logged anyway.
	 */
	private static function sign_rule_lines( array $signs, $drop_design ) {
		if ( ! class_exists( 'ZRP_Sign_Rules' ) ) {
			return array();
		}
		$des    = ZRP_Signs::designs();
		$groups = array();
		foreach ( $signs as $s ) {
			if ( 'out' !== $s['state'] || '' === (string) $s['jur'] ) {
				continue;
			}
			$where = ! empty( $s['at_home'] ) ? 'home' : 'corner';
			$dk    = isset( $des[ $s['design'] ] ) ? $s['design'] : ( isset( $des[ $drop_design ] ) ? $drop_design : ZRP_Signs::default_key() );
			$k     = $s['jur'] . '|' . $where;
			$groups[ $k ]['jur']     = (string) $s['jur'];
			$groups[ $k ]['where']   = $where;
			$groups[ $k ]['designs'][ $dk ] = true;
		}
		$out = array();
		foreach ( $groups as $g ) {
			$e    = ZRP_Sign_Rules::effective( $g['jur'] );
			$home = 'home' === $g['where'];
			$line = $home ? $e['home_line'] : ( self::$pv && ! empty( $e['person'] ) ? ZRP_Sign_Rules::line( self::unnamed( $e ) ) : $e['line'] );
			if ( ! $home && 'not_allowed' === $e['corner'] ) {
				$line .= ' ' . __( 'Logged anyway: pick it up soon.', 'zorderz' );
			}
			$fit  = '';
			$fits = true;
			foreach ( array_keys( $g['designs'] ) as $dk ) {
				$area = isset( $des[ $dk ] ) && ! self::$pv ? ZRP_Signs::area_exact( $des[ $dk ] ) : 0.0;
				if ( $area <= 0 ) {
					continue;   // no size entered, or a test sign: nothing is said about it
				}
				list( $ok, $words ) = ZRP_Sign_Rules::fits( $e, $area, $g['where'], $des[ $dk ]['measured'] );
				if ( '' === $fit || ! $ok ) {
					$fit  = $words;
					$fits = $ok;
				}
				if ( ! $ok ) {
					break;
				}
			}
			$out[] = array( 'jur' => $g['jur'], 'where' => $g['where'], 'line' => $line, 'fit' => $fit, 'fits' => $fits, 'ok' => $home ? (bool) $e['home_ok'] : (bool) $e['corner_ok'] );
		}
		return $out;
	}

	/** The small photo of a card and of each sign, and a log made from a photo and not confirmed yet, when that part is there. */
	private static function with_photos( array $p, array $it, $signs, $viewer, $full ) {
		if ( self::$pv || ! class_exists( 'ZRP_See' ) ) {
			return $it;
		}
		$it['thumb'] = ZRP_See::thumb( ZRP_See::card_media( $p, $signs ), $viewer );
		$it['see']   = ZRP_See::pending( $p, $signs, $viewer );
		if ( ! $full ) {
			return $it;
		}
		$it['can']['seen'] = null !== $it['see'] && self::acts( $p, $viewer );
		$by                = array_column( (array) $signs, null, 'id' );
		foreach ( (array) ( $it['signs'] ?? array() ) as $k => $x ) {
			$s = $by[ $x['id'] ] ?? null;
			$it['signs'][ $k ]['see']   = $s ? (int) $s['see'] : 0;
			$it['signs'][ $k ]['thumb'] = $s && ! empty( $s['proof_ok'] ) ? ZRP_See::thumb( (int) $s['media_id'], $viewer ) : '';
		}
		return $it;
	}

	/** What was done to a log and by whom, on its card, for the admin tier alone. */
	private static function with_history( $it, $viewer ) {
		$h = is_array( $it ) && ! self::$pv ? ZRP_Events::lines( (int) $it['id'], (int) $viewer ) : array();
		if ( $h ) {
			$it['history'] = $h;
		}
		return $it;
	}

	/** "Parked it somewhere new? Log it here": the person who picked it up, once, when it was moved far and they may still take it. */
	private static function may_again( array $p, $viewer ) {
		if ( 'back' !== $p['state'] || (int) $p['end_by'] !== (int) $viewer || empty( $p['end_ok'] ) || (int) $p['moved_m'] <= self::metres( 'new_spot' ) || self::again_done( (int) $p['end_media'] ) ) {
			return false;
		}
		$t = self::trailers( true )[ $p['trailer'] ] ?? null;
		return $t && self::may_take( $viewer, $t );
	}

	private static function again_done( $mid ) {
		global $wpdb;
		return $mid > 0 && (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::t_place() . " WHERE start_media = %d AND state <> 'undone'", (int) $mid ) ) > 0; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_place()
	}

	/**
	 * May this person undo it? The person who logged it, within UNDO_S, or any time while nothing about it counts yet. A
	 * booking: whoever booked it or the person it is for, within UNDO_S. A booking that really happened is never undone:
	 * once a sign was placed or a photo may still come, or a trailer was placed with proof and picked up.
	 */
	public static function undoable( array $p, $uid ) {
		$uid   = (int) $uid;
		$fresh = function ( $at ) { return self::ts( $at ) >= self::now() - self::UNDO_S; };
		if ( 'planned' === $p['state'] ) {
			return $uid > 0 && in_array( $uid, array( (int) $p['user_id'], (int) ( $p['booked_by'] ?? 0 ) ), true ) && $fresh( $p['booked_at'] ?? $p['created_at'] );
		}
		if ( (int) $p['user_id'] !== $uid || 'undone' === $p['state'] ) {
			return false;
		}
		if ( 'trailer' === $p['kind'] ) {
			if ( ! empty( $p['booked_at'] ) && ! empty( $p['start_ok'] ) && ! empty( $p['end_logged_at'] ) ) {
				return false;
			}
			return 'out' === $p['state'] && ( empty( $p['start_ok'] ) || $fresh( $p['created_at'] ) );
		}
		if ( ! empty( $p['booked_at'] ) && 'out' === $p['state'] ) {
			return ! self::signs_of( (int) $p['id'] ) && ! ( class_exists( 'ZRP_Sign_Find' ) && ZRP_Sign_Find::may_still_come( $p ) );
		}
		if ( 'out' === $p['state'] && $fresh( $p['created_at'] ) ) {
			return true;
		}
		foreach ( self::signs_of( (int) $p['id'] ) as $s ) {
			if ( ! empty( $s['proof_ok'] ) ) {
				return false;
			}
		}
		return true;   // no sign of it ever counted, ticked or not
	}

	/* ------------------------------------------------------------------ the list */

	/** The logs this person may see: their own, or everyone's for the admin tier; what is open or booked, and Done of the last $days. */
	public static function rows_for( $viewer, $days = self::DONE_DAYS, $mine_only = false ) {
		global $wpdb;
		$viewer = (int) $viewer;
		if ( $viewer <= 0 || zrp_is_kiosk( $viewer ) || self::privacy_view( $viewer ) ) {
			return array();
		}
		$args = array( self::utc( self::now() - max( 1, (int) $days ) * 86400 ) );
		$own  = '';
		if ( $mine_only || ! self::is_admin( $viewer ) ) {
			$own    = " AND ( user_id = %d OR ( state = 'planned' AND booked_by = %d ) )";   // and what they booked for someone else
			$args[] = $viewer;
			$args[] = $viewer;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t_place() . " WHERE state <> 'undone' AND ( state IN ( 'out', 'planned' ) OR end_at >= %s ){$own} ORDER BY id DESC LIMIT 300", $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from t_place(); $own is one of two fixed strings, its values are placeholders
		return is_array( $rows ) ? $rows : array();
	}

	/** Incomplete and overdue first, then due, then the rest by due day; bookings soonest first; Done newest first. Pure. */
	public static function order( array $items ) {
		$rank = array( 'incomplete' => 0, 'overdue' => 1, 'due' => 2, 'out' => 3, 'planned' => 4 );
		usort( $items, function ( $a, $b ) use ( $rank ) {
			$x = $rank[ $a['status'] ] ?? 5;
			$y = $rank[ $b['status'] ] ?? 5;
			if ( $x !== $y ) {
				return $x <=> $y;
			}
			if ( 5 === $x ) {
				return strcmp( (string) $b['back_at'], (string) $a['back_at'] );
			}
			if ( 4 === $x ) {
				return strcmp( (string) $a['placed_at'], (string) $b['placed_at'] ) ?: $a['id'] <=> $b['id'];
			}
			return strcmp( (string) ( $a['due_at'] ?: '9999' ), (string) ( $b['due_at'] ?: '9999' ) ) ?: $b['id'] <=> $a['id'];
		} );
		return $items;
	}

	/**
	 * A pin logged by someone who may not read the roads is named once someone who may opens the list, a few at a time.
	 * Answers the row as it is now.
	 */
	private static function name_pins( array $p, $uid, &$left ) {
		$name = function ( $r ) use ( $uid, &$left ) {
			if ( $left <= 0 || '' !== $r['where_text'] || ! is_numeric( $r['lat'] ) ) {
				return null;
			}
			$left--;
			$w = self::where_at( $r['lat'], $r['lng'], $uid );
			return '' !== $w['where'] ? array( 'where_text' => $w['where'], 'jur' => $w['jur'], 'city' => $w['city'] ) : null;
		};
		if ( 'trailer' === $p['kind'] ) {
			$w = $name( $p );
			if ( $w ) {
				self::put( (int) $p['id'], $w );
				$p = array_merge( $p, $w );
			}
			return $p;
		}
		$any = false;
		foreach ( $left > 0 ? self::signs_of( (int) $p['id'] ) : array() as $s ) {
			$w = $name( $s );
			if ( $w ) {
				self::put_sign( (int) $s['id'], $w );
				$any = true;
			}
		}
		if ( $any ) {
			self::settle( (int) $p['id'] );
			$p = self::get( (int) $p['id'] );
		}
		return $p;
	}

	/** The list for this app's page: the items, the week's line, the designs and how many are free, and what waits on this person. */
	public static function listing( $uid ) {
		$uid  = (int) $uid;
		$rows = self::rows_for( $uid );
		self::retry_private();
		ZRP_Events::preload( array_column( $rows, 'id' ), $uid );
		$name = class_exists( 'ZDZ_Capabilities' ) && ZDZ_Capabilities::get( self::VERB_ROADS ) && ZDZ_Capabilities::can( self::VERB_ROADS, $uid ) ? 5 : 0;
		foreach ( $rows as $i => $p ) {
			if ( (int) $p['user_id'] === $uid && $p['expect'] && self::reconcile( $p ) ) {
				$p = self::get( (int) $p['id'] ) ?: $p;
			}
			$rows[ $i ] = $name > 0 && 'planned' !== $p['state'] ? self::name_pins( $p, $uid, $name ) : $p;
		}
		// every write above is done: the items are drawn with the stock counted once
		$items            = array();
		ZRP_Signs::$memo = array();
		try {
			foreach ( $rows as $p ) {
				$items[] = self::sees( $p, $uid ) ? self::shape( $p, $uid, true ) : null;
			}
			$offs = self::called_off_for( $uid );
			$no   = $offs ? ZRP_Sign_Find::refused() : null;   // read once for every card
			foreach ( $offs as $p ) {
				$items[] = self::called_off_item( $p, $uid, $no );
			}
			$designs = self::designs_for_page();
		} finally {
			ZRP_Signs::$memo = null;
		}
		$items = self::order( array_values( array_filter( $items ) ) );
		$week  = array( 'trailers_out' => 0, 'signs_out' => 0, 'to_finish' => 0, 'overdue' => 0 );
		foreach ( $items as $it ) {
			if ( 'coming' === $it['section'] || in_array( $it['status'], array( 'back', 'called_off' ), true ) ) {
				continue;
			}
			$week['to_finish']    += $it['incomplete'] ? 1 : 0;
			$week['overdue']      += $it['overdue'] ? 1 : 0;
			$week['trailers_out'] += 'trailer' === $it['kind'] && ! $it['incomplete'] ? 1 : 0;
			$week['signs_out']    += 'signs' === $it['kind'] ? (int) $it['count']['live'] : 0;
		}
		$undone = ZRP_Events::undone_list( $uid );
		return array(
			'items'       => $items,
			'week'        => $week,
			'everyone'    => self::is_admin( $uid ),
			'designs'     => $designs,
			'asks'        => class_exists( 'ZRP_See' ) ? ZRP_See::asks_for( $uid ) : array(),
			'undone'      => $undone['items'],
			'undone_more' => $undone['more'],
		);
	}

	/** What the panel needs before anything is pressed; null for someone who may not log. */
	public static function boot_for( $uid ) {
		$uid = (int) $uid;
		if ( ! self::may_log( $uid ) ) {
			return null;
		}
		$tr   = self::trailers_for( $uid );
		$last = (string) get_user_meta( $uid, self::META_TR, true );
		$pr   = self::promote();
		$lp   = (string) get_user_meta( $uid, self::META_PR, true );
		return array(
			'may'       => array( 'log' => 1, 'tow' => $tr ? 1 : 0, 'admin' => self::is_admin( $uid ) ? 1 : 0 ),
			'trailers'  => array_values( array_map( function ( $t ) { return array_intersect_key( $t, array_flip( array( 'key', 'name', 'brand', 'color', 'banner' ) ) ); }, $tr ) ),
			'trailer'   => isset( $tr[ $last ] ) ? $last : (string) ( array_keys( $tr )[0] ?? '' ),
			'promote'   => $pr,
			'promoting' => in_array( $lp, $pr, true ) ? $lp : (string) ( $pr[0] ?? '' ),
			'camera'    => self::camera_ready() ? 1 : 0,
			'check'     => has_filter( 'zdz_photo_as_proof' ) ? 1 : 0,
			'days'      => array( 'home' => self::sign_days( 1 ), 'world' => self::sign_days( 0 ) ),
			'book'      => class_exists( 'ZRP_Book' ) && ZRP_Book::ready() ? 1 : 0,
			'today'     => self::local( self::now(), 'Y-m-d' ),   // the site's day: a booking's day chips start from it, not from the phone's
			'designs'   => self::designs_for_page(),
			'design'    => ZRP_Signs::pick( $uid ),
			'see_mine'  => class_exists( 'ZRP_See' ) && ZRP_See::mine_ok( $uid ) ? 1 : 0,
			'front'     => self::in_use( $tr ) ? 1 : 0,
			'setup'     => self::setup_words( $uid ),
			'list'      => self::listing( $uid ),
		);
	}

	/** Has the business set any of this up, or logged anything? Until then the app opens where it always did. */
	private static function in_use( array $trailers ) {
		global $wpdb;
		return $trailers || ZRP_Signs::designs( true ) || self::promote() || (int) $wpdb->get_var( 'SELECT id FROM ' . self::t_place() . ' LIMIT 1' ) > 0; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_place(); no values
	}

	/** For the admin tier alone: what is not set up yet, and where. '' when everything is. */
	private static function setup_words( $uid ) {
		if ( ! self::is_admin( $uid ) ) {
			return '';
		}
		$need = array();
		if ( ! self::trailers( true ) ) {
			$need[] = null !== self::team_trailers() ? __( 'its trailers (Team Roles, Vehicles)', 'zorderz' ) : __( 'its trailers', 'zorderz' );
		}
		if ( ! ZRP_Signs::designs( true ) ) {
			$need[] = __( 'its yard signs', 'zorderz' );
		}
		if ( ! self::promote() ) {
			$need[] = __( 'what it promotes', 'zorderz' );
		}
		/* translators: %s: a list, for example "its trailers, its yard signs" */
		return $need ? sprintf( __( 'Not set up yet for this business: %s. An administrator does it under Zorderz → Route Planner.', 'zorderz' ), implode( ', ', $need ) ) : '';
	}

	/** The panel's part of the page's first answer, with its history kept as a route's is. */
	public static function filter_boot( $out, $uid = 0 ) {
		$out = is_array( $out ) ? $out : array();
		$uid = (int) $uid;
		$out['marketing'] = ZRP_Events::page( $uid, function () use ( $uid ) { return self::boot_for( $uid ); } );
		return $out;
	}

	/** The designs that are on, for the page: key, name, what it promotes, its size, free and owned (null: no limit). */
	public static function designs_for_page() {
		$on    = ZRP_Signs::designs( true );
		$stock = $on ? ZRP_Signs::stock() : array();
		$out   = array();
		foreach ( $on as $k => $d ) {
			$out[] = array( 'key' => (string) $k, 'name' => $d['name'], 'promotes' => $d['promotes'], 'size' => ZRP_Signs::size_words( $d ), 'free' => $stock[ $k ]['free'] ?? null, 'owned' => $stock[ $k ]['owned'] ?? null );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ the answers for Projects and Jobs */

	/** May this person's logs be shaped for another app at all? */
	private static function answers( $viewer ) {
		$viewer = (int) $viewer;
		return $viewer > 0 && ! zrp_is_kiosk( $viewer ) && ! self::privacy_view( $viewer ) && ( self::may_log( $viewer ) || self::is_admin( $viewer ) );
	}

	/** zdz_marketing_items( $items, $viewer, { days, mine } ): this app's items for Projects' Marketing side, shaped for the viewer. */
	public static function filter_items( $items, $viewer = 0, $opts = array() ) {
		$items  = is_array( $items ) ? $items : array();
		$viewer = (int) $viewer;
		if ( ! self::answers( $viewer ) ) {
			return $items;
		}
		$opts = is_array( $opts ) ? $opts : array();
		$days = isset( $opts['days'] ) ? max( 1, min( 400, (int) $opts['days'] ) ) : self::DONE_DAYS;
		$mine = ! empty( $opts['mine'] );
		foreach ( self::rows_for( $viewer, $days, $mine ) as $p ) {
			$it = self::sees( $p, $viewer ) ? self::shape( $p, $viewer, false ) : null;
			if ( $it ) {
				unset( $it['color'] );   // the page that draws it has its own colours
				$it['app'] = self::APP;
				$items[]   = $it;
			}
		}
		if ( ! $mine && class_exists( 'ZRP_Privacy_View' ) ) {
			$items = ZRP_Privacy_View::partner_items( $items, $viewer, $days );   // the account's administrator alone sees its test logs, read only
		}
		return $items;
	}

	/** zdz_marketing_actions( $acts, $uid ): the Log buttons this person may use, each opening this app with a launch it takes. */
	public static function filter_actions( $acts, $uid = 0 ) {
		$acts = is_array( $acts ) ? $acts : array();
		$uid  = (int) $uid;
		if ( self::$pv || ! self::may_log( $uid ) ) {
			return $acts;
		}
		if ( self::trailers_for( $uid ) ) {
			$acts[] = array( 'app' => self::APP, 'key' => 'trailer', 'label' => __( 'Log the trailer', 'zorderz' ), 'options' => array( 'log' => 'trailer' ) );
		}
		$acts[] = array( 'app' => self::APP, 'key' => 'signs', 'label' => __( 'Log yard signs', 'zorderz' ), 'options' => array( 'log' => 'signs' ) );
		return $acts;
	}

	/** zdz_jobs_my_next_group_steps( $steps ): Jobs draws only steps on its list. An answer that is not a list is left as it is (Jobs then allows none). */
	public static function filter_group_steps( $steps ) {
		return is_array( $steps ) ? array_values( array_unique( array_merge( $steps, self::STEPS ) ) ) : $steps;
	}

	/** Can this site's Jobs draw a step that is only coming? One that cannot would count it as one to do today. */
	public static function later_ok() { return defined( 'ZJOB_My_Next::LATER_MAX' ); }

	/** At most $n characters: Jobs drops an item whose text is longer than its limit. Pure. */
	public static function cap( $s, $n ) {
		$s = (string) $s;
		return mb_strlen( $s, 'UTF-8' ) > $n ? rtrim( mb_substr( $s, 0, $n - 1, 'UTF-8' ) ) . "\xE2\x80\xA6" : $s;
	}

	/** "Pick up 3 signs". */
	private static function pick_words( $n ) {
		/* translators: %d: how many signs */
		return sprintf( _n( 'Pick up %d sign', 'Pick up %d signs', $n, 'zorderz' ), $n );
	}

	/** "the other one stays until Mon, Jan 5", "the other 3 stay". */
	private static function others_words( $n, $until ) {
		/* translators: %d: how many signs */
		$s = 1 === $n ? __( 'the other one stays', 'zorderz' ) : sprintf( _n( 'the other %d stays', 'the other %d stay', $n, 'zorderz' ), $n );
		/* translators: 1: "the other 3 stay", 2: a day */
		return '' !== $until ? sprintf( __( '%1$s until %2$s', 'zorderz' ), $s, $until ) : $s;
	}

	private static function dots( ...$bits ) { return implode( ' · ', array_filter( array_map( 'strval', $bits ), 'strlen' ) ); }

	/** The step a log asks of its person today, or null. */
	private static function step_now( array $p, array $it, $where ) {
		$due  = self::ts( $p['due_at'] );
		$c    = $it['count'];
		$pick = 'signs' === $it['kind'] && $c['out'] > 0 && $due && self::local( $due, 'Y-m-d' ) <= self::local( self::now(), 'Y-m-d' );
		if ( ! empty( $it['placing'] ) ) {
			// a booked drop being placed: a sign come due is picked up first, with the pins left said; else the pins
			if ( ! $pick ) {
				return ZRP_Sign_Find::out_step( $p, $it );
			}
			/* translators: %d: how many booked pins */
			$pins = sprintf( _n( '%d pin not placed', '%d pins not placed', $c['planned'], 'zorderz' ), $c['planned'] );
			return array( 'step' => 'signs_pickup', 'label' => self::pick_words( max( 1, $c['due'] ) ), 'why' => self::dots( $it['due_where'] ?: $where, $pins ), 'do' => 'pickup', 'button' => __( 'Start', 'zorderz' ), 'when' => $p['due_at'] );
		}
		if ( $it['incomplete'] && 'remove' === ( $it['next']['do'] ?? '' ) ) {
			return array( 'step' => 'mkt_finish', 'label' => __( 'Remove the yard-sign drop', 'zorderz' ), 'why' => self::dots( $where, $it['missing_what'] ), 'do' => 'remove', 'button' => __( 'Remove', 'zorderz' ), 'when' => $p['created_at'] );
		}
		if ( $it['incomplete'] ) {
			/* translators: %s: a trailer's name */
			$label = 'trailer' === $it['kind'] ? sprintf( __( 'Finish logging %s', 'zorderz' ), $it['title'] ) : __( 'Finish logging the yard signs', 'zorderz' );
			return array( 'step' => 'mkt_finish', 'label' => $label, 'why' => $it['missing_what'], 'do' => 'photo', 'button' => __( 'Take or upload the photo', 'zorderz' ), 'when' => $p['created_at'] );
		}
		if ( 'trailer' === $it['kind'] ) {
			if ( ! $due || self::now() < $due ) {
				return null;
			}
			/* translators: %s: a length of time */
			$out = sprintf( __( 'out %s', 'zorderz' ), $it['out_for'] );
			/* translators: %s: a day and time */
			$by = sprintf( __( 'due %s', 'zorderz' ), $it['due'] );
			/* translators: %s: a trailer's name */
			return array( 'step' => 'trailer_move', 'label' => sprintf( __( 'Move %s', 'zorderz' ), $it['title'] ), 'why' => self::dots( $where, $out, $by ), 'do' => 'pickup', 'button' => __( 'Pick up or move it', 'zorderz' ), 'when' => $p['due_at'] );
		}
		if ( ! $pick ) {
			return null;
		}
		$n = $c['due'];
		if ( $n > 0 && $n < $c['out'] ) {
			$why = self::dots( $it['due_where'], self::others_words( $c['out'] - $n, $it['rest_until'] ) );   // a drop of mixed stays: only those due
		} else {
			$n   = $c['out'];
			/* translators: %s: a day and time */
			$why = self::dots( $where, $it['placed'] ? sprintf( __( 'placed %s', 'zorderz' ), $it['placed'] ) : '' );
		}
		return array( 'step' => 'signs_pickup', 'label' => self::pick_words( $n ), 'why' => $why, 'do' => 'pickup', 'button' => __( 'Start', 'zorderz' ), 'when' => $p['due_at'] );
	}

	/** A pick-up that is coming, dated, or null: the signs due first (how many, which, until when the others stay), or a trailer. */
	private static function step_later( array $p, array $it, $where ) {
		if ( ! self::later_ok() || $it['incomplete'] || ! empty( $it['placing'] ) || 'out' !== $p['state'] || ! self::ts( $p['due_at'] ) ) {
			return null;
		}
		$see  = class_exists( 'ZRP_See' ) ? ZRP_See::pending( $p ) : null;
		$tail = ! $see ? '' : ( 'start' === $see['what'] ? __( 'dropped off from your photo, not confirmed', 'zorderz' ) : __( 'from your photo, not confirmed', 'zorderz' ) );
		if ( 'trailer' === $it['kind'] ) {
			/* translators: %s: a trailer's name */
			return array( 'step' => 'trailer_move', 'label' => sprintf( __( 'Pick up %s', 'zorderz' ), $it['title'] ), 'why' => self::dots( $where, $it['due'], $tail ), 'do' => 'open', 'button' => __( 'Open', 'zorderz' ), 'when' => $p['due_at'] );
		}
		if ( ! $it['count']['live'] ) {
			return null;
		}
		$f = self::due_first( self::signs_of( (int) $p['id'] ) );
		if ( ! $f ) {
			return null;
		}
		$more  = $f['others'] > 0 ? self::others_words( $f['others'], $f['rest_until'] ? self::day_words( $f['rest_until'] ) : '' ) : '';
		$label = 1 === $f['n'] ? __( 'Pick up the yard sign', 'zorderz' ) : self::pick_words( $f['n'] );
		return array( 'step' => 'signs_pickup', 'label' => $label, 'why' => self::dots( $f['where'] ?: $where, self::day_words( $f['due'] ), $more, $tail ), 'do' => 'open', 'button' => __( 'Open', 'zorderz' ), 'when' => self::utc( $f['due'] ), 'media' => $f['media'] );
	}

	/**
	 * Of a drop's signs out and proven, those due on the first day any is: how many, where the first stands, its photo, that
	 * day, how many others stand, and until when. Null when none is. Pure.
	 */
	public static function due_first( array $signs ) {
		$live = array_values( array_filter( $signs, function ( $s ) { return 'out' === $s['state'] && ! empty( $s['proof_ok'] ) && self::ts( $s['due_at'] ); } ) );
		usort( $live, function ( $a, $b ) { return strcmp( $a['due_at'], $b['due_at'] ) ?: (int) $a['n'] <=> (int) $b['n']; } );
		if ( ! $live ) {
			return null;
		}
		$due  = self::ts( $live[0]['due_at'] );
		$day  = self::local( $due, 'Y-m-d' );
		$now  = array_values( array_filter( $live, function ( $s ) use ( $day ) { return self::local( self::ts( $s['due_at'] ), 'Y-m-d' ) === $day; } ) );
		$rest = array_slice( $live, count( $now ) );
		return array( 'n' => count( $now ), 'where' => (string) $now[0]['where_text'], 'media' => (int) $now[0]['media_id'], 'due' => $due, 'others' => count( $rest ), 'rest_until' => $rest ? self::ts( $rest[0]['due_at'] ) : 0 );
	}

	/**
	 * zdz_jobs_my_next_groups( $items, $uid ): this person's next marketing steps: finish a log that has no photo yet; move
	 * a trailer from its due time; pick up signs from their day; and, where Jobs can draw one that is only coming, the
	 * pick-ups to come. Only their own; never the shared device. Today's pick-ups first, then the other steps, then what is
	 * coming, soonest first and at most LATER_MAX. Every step opens this app at its log: options are flat, as Jobs takes them.
	 */
	public static function filter_my_next( $items, $uid = 0 ) {
		$items = is_array( $items ) ? $items : array();
		$uid   = (int) $uid;
		if ( $uid > 0 && self::privacy_view( $uid ) && class_exists( 'ZRP_Privacy_View' ) ) {
			return ZRP_Privacy_View::my_next( $items, $uid );   // the account's own test logs' steps, from its own tables
		}
		if ( ! self::may_log( $uid ) ) {
			return $items;
		}
		$top  = class_exists( 'ZRP_See' ) ? ZRP_See::my_next_asks( $uid ) : array();   // a question from the person's own photo comes first
		$rest = array();
		$soon = array();
		foreach ( self::rows_for( $uid, self::DONE_DAYS, true ) as $p ) {
			if ( 'planned' === $p['state'] ) {
				$d = class_exists( 'ZRP_Book' ) ? ZRP_Book::my_next( $p, $uid ) : null;   // a booking's drop-off, for the person placing it
				if ( $d ) {
					$items[] = $d;
				}
				continue;
			}
			$it = self::shape( $p, $uid, false );
			if ( ! $it || 'back' === $it['status'] ) {
				continue;
			}
			$where = trim( $it['where'] . ( '' !== $it['city'] ? ', ' . $it['city'] : '' ), ', ' );
			$step  = self::step_now( $p, $it, $where );
			$later = null === $step;
			$step  = $step ?? self::step_later( $p, $it, $where );
			if ( ! $step ) {
				continue;
			}
			$when = self::ts( $step['when'] );
			$row  = array(
				'key'     => 'mkt:' . (int) $p['id'],
				'step'    => $step['step'],
				'kind'    => 'marketing',
				'label'   => self::cap( $step['label'], 200 ),
				'why'     => self::cap( $step['why'], 200 ),
				'when'    => $when ? self::utc( $when ) : '',
				'due_by'  => $when ? self::local( $when, 'Y-m-d' ) : '',
				'overdue' => (bool) ( $step['overdue'] ?? $it['overdue'] ),
				'project' => array( 'id' => '', 'code' => self::cap( $it['title'], 120 ), 'customer' => self::cap( self::dots( $it['title'], $where ), 120 ), 'city' => self::cap( $it['city'], 120 ) ),
				'cut_by'  => '',
				'start'   => array( 'app' => self::APP, 'options' => array( 'mkt' => (int) $p['id'], 'do' => (string) $step['do'] ), 'label' => self::cap( $step['button'], 60 ) ),
			);
			$pickup = in_array( $step['step'], array( 'signs_pickup', 'trailer_move' ), true );
			$thumb  = $pickup && class_exists( 'ZRP_See' ) ? ZRP_See::thumb( (int) ( $step['media'] ?? ZRP_See::card_media( $p ) ), $uid ) : '';
			if ( '' !== $thumb ) {
				$row['thumb'] = $thumb;
			}
			if ( $later ) {
				$soon[] = $row + array( 'upcoming' => true );
			} elseif ( $pickup ) {
				$top[] = $row + array( 'top' => true );
			} else {
				$rest[] = $row;
			}
		}
		usort( $soon, function ( $a, $b ) { return strcmp( $a['when'], $b['when'] ) ?: strcmp( $a['key'], $b['key'] ); } );
		$goals = class_exists( 'ZRP_Zones' ) ? ZRP_Zones::goal_items( $uid ) : array();
		return array_merge( $items, $top, $rest, $goals, array_slice( $soon, 0, self::LATER_MAX ) );
	}

	/* ------------------------------------------------------------------ where and when it stood */

	/*
	 * Photos and notes taken at a trailer or a sign while it was out belong beside it. This app says where and when;
	 * Projects reads the photos and Notes keeps the notes. Neither reads these tables.
	 *
	 * ONLY A PLACE A PHOTO PROVED. A parking or a sign has a span only once its own photo counted: that photo's place is
	 * where it stood and its time is when. Before that the place may be a phone's rough reading, and a small circle around
	 * a guess would list someone else's photos. Only the team's tables: test logs have no place and are never answered.
	 */

	/** A span: a name, a circle and a from-to in the site's time. */
	private static function span_at( $name, $lat, $lng, $r, $from, $to ) {
		return array(
			'name' => (string) $name,
			'at'   => array( round( (float) $lat, 7 ), round( (float) $lng, 7 ), (int) $r ),
			'from' => self::local( (int) $from, 'Y-m-d H:i:s' ),
			'to'   => self::local( max( (int) $from, (int) $to ), 'Y-m-d H:i:s' ),
		);
	}

	/** When a parking stopped standing where it was: Pick up pressed or the photo where it was left, whichever came first; else now. */
	private static function trailer_left( array $p ) {
		$t = array_filter( array( self::ts( $p['end_logged_at'] ), self::ts( $p['end_at'] ) ) );
		return $t ? min( $t ) : self::now();
	}

	/** The first and last moment of some spans, a day wider at each end, in UTC; null when none has a time. */
	private static function window( array $spans ) {
		$from = 0;
		$to   = 0;
		foreach ( $spans as $sp ) {
			$f = is_array( $sp ) ? self::local_ts( $sp['from'] ?? '' ) : 0;
			if ( $f ) {
				$from = $from ? min( $from, $f ) : $f;
				$to   = max( $to, $f, self::local_ts( $sp['to'] ?? '' ) ?: self::now() );
			}
		}
		return $from ? array( self::utc( $from - 86400 ), self::utc( $to + 86400 ) ) : null;
	}

	/**
	 * Every trailer's pick-up photo taken while something stood, named as never to be listed on it. Where a trailer was
	 * left may be someone's home, so one taken near another parking or a sign must not show there either.
	 */
	private static function pickups_during( array $spans ) {
		global $wpdb;
		$w = self::window( $spans );
		if ( ! $w ) {
			return array();
		}
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from t_place(); every value is a placeholder
		$rows = $wpdb->get_col( $wpdb->prepare(
			'SELECT end_media FROM ' . self::t_place() . " WHERE kind = 'trailer' AND end_media > 0 AND ( ( end_logged_at >= %s AND end_logged_at <= %s ) OR ( end_at >= %s AND end_at <= %s ) ) ORDER BY id DESC LIMIT %d",
			$w[0], $w[1], $w[0], $w[1], self::PICKUPS_MAX
		) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_values( array_filter( array_map( 'intval', is_array( $rows ) ? $rows : array() ) ) );
	}

	/**
	 * zdz_marketing_where( null, $viewer, 'trailer:12' | 'signs:13' ): one parking or drop, for someone who may see it. Any
	 * other key, or a viewer who may not see it, gets what came in. never: photos that must not be listed on it.
	 */
	public static function filter_where( $prev, $viewer = 0, $key = '' ) {
		if ( null !== $prev || self::$pv || ! is_string( $key ) || ! preg_match( '/\A(trailer|signs):([1-9]\d{0,11})\z/', $key, $m ) ) {
			return $prev;
		}
		$p = self::get( (int) $m[2] );
		if ( ! $p || $m[1] !== (string) $p['kind'] || ! self::sees( $p, $viewer ) ) {
			return $prev;
		}
		$spans = array();
		$proof = array();
		$never = array();
		if ( 'trailer' === $p['kind'] ) {
			$name = self::trailer_name( $p['trailer'] );
			$from = ! empty( $p['start_ok'] ) ? self::ts( $p['placed_at'] ) : 0;
			if ( $from && is_numeric( $p['lat'] ) && is_numeric( $p['lng'] ) ) {
				$spans[] = self::span_at( __( 'the trailer', 'zorderz' ), $p['lat'], $p['lng'], self::metres( 'where_trailer' ), $from, self::trailer_left( $p ) );
			}
			if ( ! empty( $p['start_ok'] ) ) {
				$proof[] = (int) $p['start_media'];
			}
			$never[] = (int) $p['end_media'];
		} else {
			$name = __( 'Yard signs', 'zorderz' );
			foreach ( self::signs_of( (int) $p['id'] ) as $s ) {
				if ( empty( $s['proof_ok'] ) ) {
					continue;
				}
				$from = self::ts( $s['placed_at'] );
				if ( $from && is_numeric( $s['lat'] ) && is_numeric( $s['lng'] ) ) {
					$to      = 'out' === $s['state'] ? self::now() : ( self::ts( $s['back_at'] ) ?: self::now() );
					/* translators: %d: the sign's number in its drop */
					$spans[] = self::span_at( sprintf( __( 'sign %d', 'zorderz' ), $s['n'] ), $s['lat'], $s['lng'], self::metres( 'where_sign' ), $from, $to );
				}
				$proof[] = (int) $s['media_id'];
			}
		}
		$ids   = function ( array $list ) { return array_values( array_unique( array_filter( $list ) ) ); };
		$proof = $ids( $proof );
		// a parking started by "Log it here" proves itself with the photo that ended the last one: its own proof is never "never"
		$never = array_values( array_diff( $ids( array_merge( $never, self::pickups_during( $spans ) ) ), $proof ) );
		return array(
			'key'      => $p['kind'] . ':' . (int) $p['id'],
			'kind'     => (string) $p['kind'],
			'app'      => self::APP,
			'label'    => mb_substr( self::dots( $name, trim( (string) $p['where_text'] ) ?: trim( (string) $p['city'] ) ), 0, 160 ),
			'mine'     => (int) $p['user_id'] === (int) $viewer,
			'spans'    => $spans,
			'proof'    => $proof,
			'never'    => $never,
			'never_wp' => array(),
		);
	}

	/**
	 * zdz_marketing_where again, last of all: on ANY item's answer (a parking, a drop, a door-hanger walk, whichever app
	 * answered), the photos of our signs at customers' homes taken during its spans are never listed, unless they are its own
	 * proof. When they cannot be read, the answer stays (Notes needs its key and whose it is) with no spans and no proof, so
	 * nothing is matched to it, and says so.
	 */
	public static function filter_where_homes( $res, $viewer = 0, $key = '' ) {
		if ( ! is_array( $res ) || empty( $res['spans'] ) || ! is_array( $res['spans'] ) || self::$pv ) {
			return $res;
		}
		$homes = self::home_photos_during( $res['spans'] );
		if ( null === $homes ) {
			$res['spans']        = array();
			$res['proof']        = array();
			$res['never_unread'] = true;
			return $res;
		}
		$homes = array_diff( $homes, array_map( 'intval', (array) ( $res['proof'] ?? array() ) ) );
		if ( $homes ) {
			$res['never'] = array_values( array_unique( array_merge( array_map( 'intval', (array) ( $res['never'] ?? array() ) ), $homes ) ) );
		}
		return $res;
	}

	/**
	 * The photos on our signs at customers' homes (marked so, a booked home pin's, or within a home's reach of one of its
	 * drop's home pins) placed while the spans ran, newest first. Null when they could not be read.
	 */
	public static function home_photos_during( array $spans ) {
		global $wpdb;
		$w = self::window( $spans );
		if ( ! $w ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT placement_id, media_id, lat, lng, at_home, plan_kind FROM ' . self::t_sign() . ' WHERE media_id > 0 AND placed_at >= %s AND placed_at <= %s ORDER BY id DESC LIMIT %d', $w[0], $w[1], self::PICKUPS_MAX ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_sign(); every value is a placeholder
		if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
			return null;
		}
		$out  = array();
		$rest = array();
		foreach ( $rows as $r ) {
			if ( ! empty( $r['at_home'] ) || 'home' === (string) $r['plan_kind'] ) {
				$out[] = (int) $r['media_id'];
			} elseif ( is_numeric( $r['lat'] ) && is_numeric( $r['lng'] ) ) {
				$rest[ (int) $r['placement_id'] ][] = $r;
			}
		}
		if ( $rest && class_exists( 'ZRP_Sign_Find' ) ) {
			$ids  = array_keys( $rest );
			$pins = $wpdb->get_results( $wpdb->prepare( 'SELECT placement_id, plan_lat, plan_lng FROM ' . self::t_sign() . " WHERE plan_kind = 'home' AND plan_lat IS NOT NULL AND plan_lng IS NOT NULL AND placement_id IN ( " . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' )', $ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_sign(); the IN list is only "%d" placeholders
			if ( ! is_array( $pins ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
				return null;
			}
			foreach ( $pins as $h ) {
				foreach ( $rest[ (int) $h['placement_id'] ] ?? array() as $r ) {
					if ( self::dist( $r['lat'], $r['lng'], $h['plan_lat'], $h['plan_lng'] ) <= ZRP_Sign_Find::HOME_PIN_M ) {
						$out[] = (int) $r['media_id'];
					}
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * zjob_photo_projects( $out, $media_ids ): which of these photos are of a yard sign at a customer's home, and that home's
	 * Project, so Jobs shows such a photo on that Project alone. A sign in any state; a booked home pin's Project first, else
	 * the placed sign's, else '' (at a home, not known whose: shown on no Project). The team's table, whatever this
	 * request's view. An answer it could give lists this app under answered; one it could not says unread, and Jobs then
	 * holds this app's photos back. Only ids are read, and nothing is written.
	 */
	public static function filter_photo_projects( $out, $ids = array() ) {
		global $wpdb;
		$out = is_array( $out ) ? $out : array();
		$ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', (array) $ids ), function ( $i ) { return $i > 0; } ) ) ), 0, 300 );
		if ( $ids ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT media_id, home_project, plan_project FROM {$wpdb->prefix}zrp_signs WHERE ( at_home = 1 OR plan_kind = 'home' ) AND media_id IN ( " . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' )', $ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix; the IN list is only "%d" placeholders
			if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
				$out['unread'] = true;
				return $out;
			}
			foreach ( $rows as $r ) {
				$out[ (int) $r['media_id'] ] = array( 'project' => self::project_id( $r['plan_project'] ) ?: self::project_id( $r['home_project'] ), 'kind' => 'home_sign' );
			}
		}
		$out['answered'] = array_values( array_unique( array_merge( array_map( 'strval', (array) ( $out['answered'] ?? array() ) ), array( self::MEDIA_APP ) ) ) );
		return $out;
	}

	/** A box a little wider than $r metres around a point: min and max latitude, min and max longitude. */
	private static function box( $lat, $lng, $r ) {
		$dlat = $r / 111320.0 * 1.2;
		$dlng = $r / ( 111320.0 * max( 0.01, cos( deg2rad( $lat ) ) ) ) * 1.2;
		return array( $lat - $dlat, $lat + $dlat, $lng - $dlng, $lng + $dlng );
	}

	/**
	 * zdz_marketing_here( $found, { lat, lng }, $now_site ): every proven parking and sign of the team's standing at the
	 * point NOW, anyone's. Only its key, its kind and how far: never a name, a person or a place. A drop is listed once, by its
	 * nearest sign. $now_site is the caller's "now", not a way to ask about the past: something picked up since is not found.
	 */
	public static function filter_here( $found, $point = array(), $now_site = '' ) {
		global $wpdb;
		$found = is_array( $found ) ? $found : array();
		$lat   = is_array( $point ) && is_numeric( $point['lat'] ?? null ) ? (float) $point['lat'] : null;
		$lng   = is_array( $point ) && is_numeric( $point['lng'] ?? null ) ? (float) $point['lng'] : null;
		if ( self::$pv || null === $lat || null === $lng || abs( $lat ) > 90 || abs( $lng ) > 180 || ( 0.0 === $lat && 0.0 === $lng ) ) {
			return $found;
		}
		$now  = self::local_ts( $now_site ) ?: self::now();
		$r    = self::metres( 'where_trailer' );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from t_place(); every value is a placeholder
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT id, lat, lng, placed_at, end_logged_at, end_at FROM ' . self::t_place() . " WHERE kind = 'trailer' AND state = 'out' AND start_ok = 1 AND lat BETWEEN %f AND %f AND lng BETWEEN %f AND %f ORDER BY id DESC LIMIT %d",
			array_merge( self::box( $lat, $lng, $r ), array( self::HERE_ROWS ) )
		), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( is_array( $rows ) ? $rows : array() as $x ) {
			$from = self::ts( $x['placed_at'] );
			$left = array_filter( array( self::ts( $x['end_logged_at'] ), self::ts( $x['end_at'] ) ) );
			$d    = self::dist( $lat, $lng, $x['lat'], $x['lng'] );
			if ( $from && $now >= $from && ( ! $left || $now < min( $left ) ) && $d <= $r ) {
				$found[] = array( 'key' => 'trailer:' . (int) $x['id'], 'kind' => 'trailer', 'm' => round( $d, 1 ), 'area' => false );
			}
		}
		$r    = self::metres( 'where_sign' );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from t_sign() and t_place(); every value is a placeholder
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT s.placement_id, s.lat, s.lng, s.placed_at FROM ' . self::t_sign() . ' s JOIN ' . self::t_place() . " p ON p.id = s.placement_id WHERE s.state = 'out' AND s.proof_ok = 1 AND p.state <> 'undone' AND p.kind = 'signs' AND s.lat BETWEEN %f AND %f AND s.lng BETWEEN %f AND %f ORDER BY s.id DESC LIMIT %d",
			array_merge( self::box( $lat, $lng, $r ), array( self::HERE_ROWS ) )
		), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$best = array();
		foreach ( is_array( $rows ) ? $rows : array() as $x ) {
			$from = self::ts( $x['placed_at'] );
			$d    = self::dist( $lat, $lng, $x['lat'], $x['lng'] );
			$pid  = (int) $x['placement_id'];
			if ( $from && $now >= $from && $d <= $r && $d < ( $best[ $pid ] ?? INF ) ) {
				$best[ $pid ] = $d;
			}
		}
		foreach ( $best as $pid => $d ) {
			$found[] = array( 'key' => 'signs:' . $pid, 'kind' => 'signs', 'm' => round( $d, 1 ), 'area' => false );
		}
		return $found;
	}

	/* ------------------------------------------------------------------ REST */

	private static function err( $code, $msg, $status = 400 ) { return new WP_Error( $code, $msg, array( 'status' => $status ) ); }

	public static function may_rest() { return is_user_logged_in() && self::may_log( get_current_user_id() ); }

	public static function routes() {
		$add = function ( $path, $method, $cb ) {
			register_rest_route( ZRP_REST::ns(), ZRP_REST::BASE . $path, array( 'methods' => $method, 'callback' => ZRP_Events::wrap( array( __CLASS__, $cb ) ), 'permission_callback' => array( __CLASS__, 'may_rest' ) ) );
		};
		$add( '/mkt', 'GET', 'rest_list' );
		$add( '/mkt/log', 'POST', 'rest_log' );
		$add( '/mkt/(?P<id>\d+)', 'GET', 'rest_one' );
		$add( '/mkt/(?P<id>\d+)/photo', 'POST', 'rest_photo' );
		$add( '/mkt/(?P<id>\d+)/captures', 'POST', 'rest_captures' );
		$add( '/mkt/(?P<id>\d+)/pickup', 'POST', 'rest_pickup' );
		$add( '/mkt/(?P<id>\d+)/sign', 'POST', 'rest_sign_nophoto' );
		$add( '/mkt/(?P<id>\d+)/change', 'POST', 'rest_change' );
		$add( '/mkt/(?P<id>\d+)/undo', 'POST', 'rest_undo' );
		$add( '/mkt/(?P<id>\d+)/again', 'POST', 'rest_again' );
		$add( '/mkt/sign/(?P<sid>\d+)', 'POST', 'rest_sign_act' );
	}

	/** The log a request names, when this person may see it; else "not there", so an id says nothing about someone else's. */
	private static function mine( WP_REST_Request $req ) {
		$p = self::get( (int) $req->get_param( 'id' ) );
		return $p && self::sees( $p, get_current_user_id() ) ? $p : self::err( 'not_found', __( 'That log is not there.', 'zorderz' ), 404 );
	}

	/** A log as it is now, for the person asking; null once they may no longer see it. */
	private static function fresh( $pid ) {
		$p   = self::get( (int) $pid );
		$uid = get_current_user_id();
		return $p && self::sees( $p, $uid ) ? self::shape( $p, $uid, true ) : null;
	}

	/** A point sent by a phone, or null. */
	private static function point( WP_REST_Request $req ) {
		$lat = $req->get_param( 'lat' );
		$lng = $req->get_param( 'lng' );
		$acc = $req->get_param( 'acc' );
		if ( ! is_numeric( $lat ) || ! is_numeric( $lng ) || abs( (float) $lat ) > 90 || abs( (float) $lng ) > 180 ) {
			return null;
		}
		return array( round( (float) $lat, 7 ), round( (float) $lng, 7 ), is_numeric( $acc ) ? max( 0, (int) round( (float) $acc ) ) : null );
	}

	public static function rest_list( WP_REST_Request $req ) { return rest_ensure_response( self::listing( get_current_user_id() ) ); }

	public static function rest_one( WP_REST_Request $req ) {
		$p = self::mine( $req );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		if ( (int) $p['user_id'] === get_current_user_id() && $p['expect'] ) {
			self::reconcile( $p );
		}
		return rest_ensure_response( array( 'item' => self::fresh( $p['id'] ) ) );
	}

	/** Log the trailer, or Log yard signs: made at once, Incomplete until its photo; the page opens the camera on it. */
	public static function rest_log( WP_REST_Request $req ) {
		global $wpdb;
		$uid  = get_current_user_id();
		$kind = sanitize_key( (string) $req->get_param( 'kind' ) );
		if ( ! in_array( $kind, array( 'trailer', 'signs' ), true ) ) {
			return self::err( 'kind', __( 'A trailer or yard signs?', 'zorderz' ), 400 );
		}
		$day = 'zrp_mkt_n_' . $uid . '_' . gmdate( 'Ymd', self::now() );
		$n   = (int) get_transient( $day );
		if ( $n >= self::MAX_LOGS ) {
			return self::err( 'enough', __( 'That is a lot of logs for one day. Ask an owner if this is right.', 'zorderz' ), 429 );
		}
		$row = array( 'kind' => $kind, 'user_id' => $uid, 'state' => 'out', 'created_at' => self::utc(), 'updated_at' => self::utc() );
		$key = (string) $req->get_param( 'client' );
		if ( preg_match( '/\A[A-Za-z0-9]{8,36}\z/', $key ) ) {
			$dup = self::by_client( $uid, $key );
			if ( $dup ) {   // the same tap sent twice: the first log stands
				return self::logged( $dup, '' );
			}
			$row['client_ref'] = $key;
		}
		$more = 'trailer' === $kind ? self::log_trailer( $uid, $req ) : self::log_signs( $uid, $req );
		if ( is_wp_error( $more ) ) {
			return $more;
		}
		if ( ! $wpdb->insert( self::t_place(), $row + $more ) ) {
			return self::err( 'db', __( 'The log could not be saved. Try again.', 'zorderz' ), 500 );
		}
		$p = self::get( (int) $wpdb->insert_id );   // read before anything else writes
		set_transient( $day, $n + 1, DAY_IN_SECONDS );
		/* translators: %s: a trailer's name */
		return self::logged( $p, 'trailer' === $kind ? sprintf( __( '%s: take the photo where it stands.', 'zorderz' ), self::trailer_name( $p['trailer'] ) ) : __( 'Yard signs: one photo at each sign.', 'zorderz' ) );
	}

	private static function logged( array $p, $line ) {
		return rest_ensure_response( array( 'item' => self::fresh( $p['id'] ), 'camera' => self::cam( 'trailer' === $p['kind'] ? 'trailer_start' : 'sign', 'p' . (int) $p['id'] ), 'line' => $line ) );
	}

	/** Which trailer a new log is of: the one asked for, else this person's last, else the first they may take. */
	private static function log_trailer( $uid, WP_REST_Request $req ) {
		if ( ! self::trailers( true ) ) {
			return self::err( 'no_trailer', __( 'No trailer is on the list yet. An owner or an administrator adds it.', 'zorderz' ), 409 );
		}
		$may = self::trailers_for( $uid );
		if ( ! $may ) {
			return self::err( 'no_tow', __( 'You may not take a trailer. An owner or an administrator decides who may.', 'zorderz' ), 403 );
		}
		$key = sanitize_key( (string) $req->get_param( 'trailer' ) );
		if ( '' !== $key && ! isset( $may[ $key ] ) ) {
			$no = self::trailer_refused( $key );
			if ( $no ) {
				return $no;
			}
		}
		if ( ! isset( $may[ $key ] ) ) {
			$key = (string) get_user_meta( $uid, self::META_TR, true );
		}
		if ( ! isset( $may[ $key ] ) ) {
			$key = (string) array_keys( $may )[0];
		}
		update_user_meta( $uid, self::META_TR, $key );
		return array( 'trailer' => $key, 'promoting' => $may[ $key ]['banner'] );
	}

	/** Why a trailer on the list may not be used: someone else's to take, or off. Null for one that is on no list. */
	private static function trailer_refused( $key, $other = false ) {
		$all = self::trailers();
		if ( ! isset( $all[ $key ] ) ) {
			return null;
		}
		if ( ! $all[ $key ]['active'] ) {
			/* translators: %s: a trailer's name */
			return self::err( 'trailer_off', sprintf( __( '%s is off the list. Choose another.', 'zorderz' ), $all[ $key ]['name'] ), 409 );
		}
		/* translators: %s: a trailer's name */
		$say = $other ? __( 'The person it is booked for may not take %s.', 'zorderz' ) : __( 'You may not take %s.', 'zorderz' );
		return self::err( 'not_this_trailer', sprintf( $say, $all[ $key ]['name'] ), 403 );
	}

	/** The design of a new drop, and what it promotes: what its design does, unless the tap named something else on the list. */
	private static function log_signs( $uid, WP_REST_Request $req ) {
		$list = self::promote();
		$say  = (string) $req->get_param( 'promoting' );
		$dk   = ZRP_Signs::pick( $uid, (string) $req->get_param( 'design' ) );
		$row  = array( 'design' => $dk );
		if ( '' !== $dk ) {
			update_user_meta( $uid, ZRP_Signs::META_LAST, $dk );
			$of  = ZRP_Signs::designs()[ $dk ]['promotes'];
			$say = in_array( $say, $list, true ) ? $say : $of;
		}
		$say              = in_array( $say, $list, true ) ? $say : (string) get_user_meta( $uid, self::META_PR, true );
		$row['promoting'] = in_array( $say, $list, true ) ? $say : (string) ( $list[0] ?? '' );
		return $row;
	}

	/** The capture ids of the photos a camera session took for a log (the page posts them when the camera closes). */
	public static function rest_captures( WP_REST_Request $req ) {
		$p = self::mine( $req );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		$uid  = get_current_user_id();
		$role = sanitize_key( (string) $req->get_param( 'role' ) );
		if ( ! in_array( $role, self::ROLES, true ) || ! self::acts( $p, $uid ) ) {
			return self::err( 'role', __( 'Which photos are these?', 'zorderz' ), 400 );
		}
		if ( 'sign' === $role && 'signs' === $p['kind'] && ! empty( $p['booked_at'] ) ) {
			// the page says when it opens the camera for a booked drop's signs and when it closes; while open, a photo may
			// come with no id posted
			if ( ! empty( $req->get_param( 'opening' ) ) ) {
				if ( 'out' === $p['state'] ) {
					self::cam_open( (int) $p['id'] );
				}
				return rest_ensure_response( array( 'item' => self::fresh( $p['id'] ), 'waiting' => self::waiting( $p ) ) );
			}
			self::cam_shut( (int) $p['id'] );
		}
		$list = $req->get_param( 'uids' );
		$e    = self::expect_of( $p );
		$have = array_flip( array_map( 'strval', array_column( $e, 'u' ) ) );
		foreach ( array_slice( is_array( $list ) ? $list : array(), 0, self::MAX_UIDS ) as $u ) {
			$u = is_scalar( $u ) ? (string) $u : '';
			if ( preg_match( '/\A[A-Za-z0-9-]{8,64}\z/', $u ) && ! isset( $have[ $u ] ) ) {
				$e[]        = array( 'u' => $u, 'r' => $role, 's' => 'sign_photo' === $role ? (int) $req->get_param( 'sign' ) : 0, 'by' => $uid, 't' => self::now() );
				$have[ $u ] = true;
			}
		}
		$e = array_slice( $e, -self::MAX_UIDS );
		self::put( (int) $p['id'], array( 'expect' => $e ? wp_json_encode( $e ) : null ) );
		self::reconcile( self::get( (int) $p['id'] ) );
		return rest_ensure_response( array( 'item' => self::fresh( $p['id'] ), 'waiting' => self::waiting( self::get( (int) $p['id'] ) ) ) );
	}

	/** What link() would refuse for this role is refused before anything is stored. Null: go on. */
	private static function photo_refused( array $p, $role, $sid ) {
		if ( 'planned' === $p['state'] ) {
			return self::booked_err( $p );
		}
		if ( ( in_array( $role, array( 'start', 'end' ), true ) ? 'trailer' : 'signs' ) !== $p['kind'] ) {
			return self::err( 'role', __( 'That photo is not for this kind of log.', 'zorderz' ), 400 );
		}
		if ( 'sign_photo' === $role ) {
			$s = self::sign( $sid );
			if ( ! $s || (int) $s['placement_id'] !== (int) $p['id'] || 'undone' === $s['state'] ) {
				return self::err( 'no_sign', __( 'Which sign?', 'zorderz' ), 404 );
			}
		}
		if ( 'end' === $role && 'out' !== $p['state'] ) {
			return self::err( 'not_out', __( 'That trailer is not out.', 'zorderz' ), 409 );
		}
		if ( 'end' === $role && empty( $p['start_ok'] ) ) {
			return self::no_start();
		}
		if ( 'sign' === $role && count( self::signs_of( (int) $p['id'], true ) ) >= self::MAX_SIGNS ) {
			/* translators: %d: how many signs one drop may hold */
			return self::err( 'too_many', sprintf( __( 'That drop has %d signs. Log the next ones as a new drop.', 'zorderz' ), self::MAX_SIGNS ), 409 );
		}
		return null;
	}

	/**
	 * Upload the photo: one taken earlier, kept in the media library as the person's own. The photo check judges it as an
	 * upload; one it refuses, and one that does not say where it was taken, is deleted again.
	 */
	public static function rest_photo( WP_REST_Request $req ) {
		$uid  = get_current_user_id();
		$role = sanitize_key( (string) $req->get_param( 'role' ) );
		$sid  = (int) $req->get_param( 'sign' );
		$p    = self::mine( $req );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		if ( ! in_array( $role, self::ROLES, true ) || ! self::acts( $p, $uid ) ) {
			return self::err( 'role', __( 'Which photo is this?', 'zorderz' ), 400 );
		}
		$no = self::photo_refused( $p, $role, $sid );
		if ( $no ) {
			return $no;
		}
		if ( ! class_exists( 'ZDZ_User_Media' ) ) {
			return self::err( 'no_media', __( 'Photo storage is unavailable just now.', 'zorderz' ), 503 );
		}
		$f = $req->get_file_params()['photo'] ?? null;
		if ( ! is_array( $f ) || 0 !== (int) ( $f['error'] ?? 1 ) || (int) ( $f['size'] ?? 0 ) <= 0 ) {
			return self::err( 'no_file', __( 'No photo arrived. Try again.', 'zorderz' ), 400 );
		}
		if ( (int) $f['size'] > self::MAX_BYTES ) {
			return self::err( 'too_big', __( 'That file is over 30 MB.', 'zorderz' ), 413 );
		}
		$type = wp_check_filetype( (string) ( $f['name'] ?? '' ) );
		if ( empty( $type['type'] ) || 0 !== strpos( (string) $type['type'], 'image/' ) ) {
			return self::err( 'not_image', __( 'That file isn\'t a photo.', 'zorderz' ), 415 );
		}
		foreach ( array( 'file.php', 'media.php', 'image.php' ) as $inc ) {
			if ( file_exists( ABSPATH . 'wp-admin/includes/' . $inc ) ) {
				require_once ABSPATH . 'wp-admin/includes/' . $inc;
			}
		}
		$_FILES['photo'] = $f;
		$att             = media_handle_upload( 'photo', 0, zdz_team_file_post(), zdz_team_file_overrides() );
		if ( is_wp_error( $att ) || ! $att ) {
			return self::err( 'upload', __( 'The upload failed. Try again.', 'zorderz' ), 500 );
		}
		$att   = (int) $att;
		$place = self::photo_place( $req, function_exists( 'wp_get_original_image_path' ) ? (string) wp_get_original_image_path( $att ) : '' );
		$v     = apply_filters( 'zdz_photo_provenance', null, $att, array(
			'source'      => 'upload',
			'app'         => self::MEDIA_APP,
			'user_id'     => $uid,
			'mime'        => (string) $type['type'],
			'filename'    => (string) ( $f['name'] ?? '' ),
			'captured_at' => $place['at'],
			'time_source' => $place['time_source'],
			'gps_lat'     => $place['lat'],
			'gps_lng'     => $place['lng'],
			'geo_source'  => $place['geo_source'],
		) );
		$v     = is_array( $v ) ? $v : null;
		if ( $v && 'not_a_photo' === ( $v['verdict'] ?? '' ) && class_exists( 'ZML_Provenance' ) && ZML_Provenance::refuse_upload( $v ) ) {
			wp_delete_attachment( $att, true );
			return self::err( 'not_a_photo', (string) ZML_Provenance::refusal_words( $v ), 422 );
		}
		if ( null === $place['lat'] || ( 0.0 === (float) $place['lat'] && 0.0 === (float) $place['lng'] ) ) {
			wp_delete_attachment( $att, true );
			return self::err( 'no_location', self::no_loc(), 422 );
		}
		$url   = (string) wp_get_attachment_url( $att );
		/* translators: %s: a trailer's name */
		$title = 'trailer' !== $p['kind'] ? __( 'Yard sign', 'zorderz' ) : ( 'end' === $role ? sprintf( __( '%s, picked up', 'zorderz' ), self::trailer_name( $p['trailer'] ) ) : self::trailer_name( $p['trailer'] ) );
		$m     = ZDZ_User_Media::save( array(
			'user_id'          => $uid,
			'file_url'         => $url,
			'thumbnail_url'    => wp_get_attachment_image_url( $att, 'medium' ) ?: $url,
			'filename'         => (string) ( $f['name'] ?? 'photo.jpg' ),
			'media_type'       => 'photo',
			'source_app'       => self::MEDIA_APP,
			'source_ref'       => 'mkt:' . (int) $p['id'] . ':' . $role . ':' . $att,
			'title'            => $title . ', ' . self::day_words( self::now() ),
			'wp_attachment_id' => $att,
			'captured_at'      => $place['at'],
			'gps_lat'          => $place['lat'],
			'gps_lng'          => $place['lng'],
			'privacy'          => 'end' === $role ? 'private' : 'team',
			'meta'             => array_filter( array( 'geo_source' => $place['geo_source'], 'time_source' => $place['time_source'], 'mkt' => array( 'p' => (int) $p['id'], 'role' => $role ), 'provenance' => $v ) ),
		) );
		if ( ! is_array( $m ) || empty( $m['id'] ) ) {
			wp_delete_attachment( $att, true );
			return self::err( 'save', __( 'The photo could not be saved. Try again.', 'zorderz' ), 500 );
		}
		$r = self::link( (int) $p['id'], $role, $sid, (int) $m['id'], $v, $uid );
		if ( is_wp_error( $r ) || empty( $r['linked'] ) ) {
			ZDZ_User_Media::delete( (int) $m['id'], $uid, true );   // refused after all, because the log changed meanwhile: the photo stored for it goes too
			return is_wp_error( $r ) ? $r : self::err( 'already', __( 'That log already has its photo.', 'zorderz' ), 409 );
		}
		return rest_ensure_response( $r );
	}

	/**
	 * Where and when an uploaded photo was taken: the file's own data when PHP can read it. The page's reading is taken only
	 * for a file PHP cannot read (a HEIC or HEIF photo, or a site without the exif extension), and marked so: coordinates
	 * typed into a request must never stand in for a photo that has none.
	 */
	private static function photo_place( WP_REST_Request $req, $path ) {
		$out  = array( 'lat' => null, 'lng' => null, 'at' => '', 'time_source' => '', 'geo_source' => 'exif' );
		$x    = self::exif_point( $path );
		$page = self::is_heif( $path ) || ( ! $x && ! function_exists( 'exif_read_data' ) );
		if ( $x ) {
			list( $out['lat'], $out['lng'], $out['at'] ) = $x;
			$out['time_source'] = '' !== $out['at'] ? 'exif' : '';
		}
		if ( ! $page ) {
			return $out;
		}
		$lat = $req->get_param( 'gps_lat' );
		$lng = $req->get_param( 'gps_lng' );
		$at  = str_replace( 'T', ' ', (string) $req->get_param( 'captured_at' ) );
		if ( null === $out['lat'] && is_numeric( $lat ) && is_numeric( $lng ) && abs( (float) $lat ) <= 90 && abs( (float) $lng ) <= 180 ) {
			$out['lat']        = (float) $lat;
			$out['lng']        = (float) $lng;
			$out['geo_source'] = 'page_exif';
		}
		if ( '' === $out['at'] && 'exif' === (string) $req->get_param( 'time_source' ) && self::local_ts( $at ) ) {
			$out['at']          = $at;
			$out['time_source'] = 'exif';
		}
		return $out;
	}

	/** The first bytes of a file, '' when it cannot be read. */
	private static function head( $path, $n ) {
		$s = '' !== (string) $path && is_file( $path ) ? file_get_contents( $path, false, null, 0, $n ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the first bytes of an uploaded file already on this server's disk
		return is_string( $s ) ? $s : '';
	}

	/** Is this a HEIC or HEIF photo (a box file whose brand says so), which PHP cannot read for its place? */
	public static function is_heif( $path ) {
		$h = self::head( $path, 32 );
		return 'ftyp' === substr( $h, 4, 4 ) && (bool) preg_match( '/\A(?:he(?:ic|ix|vc|vx|im|is)|mif1|msf1|avif)\z/', substr( $h, 8, 4 ) );
	}

	/** Latitude, longitude and the date taken (the camera's own clock) from a JPEG's EXIF, or null when PHP cannot read it. */
	public static function exif_point( $path ) {
		if ( ! function_exists( 'exif_read_data' ) || "\xFF\xD8" !== self::head( $path, 2 ) ) {
			return null;
		}
		$e = @exif_read_data( $path, 'GPS,EXIF', true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a damaged EXIF block warns; the answer is then false
		if ( ! is_array( $e ) ) {
			return null;
		}
		$at = '';
		if ( preg_match( '/\A(\d{4}):(\d{2}):(\d{2}) (\d{2}:\d{2}:\d{2})\z/', (string) ( $e['EXIF']['DateTimeOriginal'] ?? '' ), $m ) ) {
			$at = $m[1] . '-' . $m[2] . '-' . $m[3] . ' ' . $m[4];
		}
		$deg = function ( $v ) {
			if ( ! is_array( $v ) || count( $v ) < 3 ) {
				return null;
			}
			$n = array_map( function ( $x ) {
				$q = explode( '/', (string) $x );
				return isset( $q[1] ) && (float) $q[1] > 0 ? (float) $q[0] / (float) $q[1] : (float) $q[0];
			}, array_slice( array_values( $v ), 0, 3 ) );
			return $n[0] + $n[1] / 60 + $n[2] / 3600;
		};
		$g  = $e['GPS'] ?? array();
		$la = $deg( $g['GPSLatitude'] ?? null );
		$lo = $deg( $g['GPSLongitude'] ?? null );
		if ( null === $la || null === $lo ) {
			return array( null, null, $at );
		}
		$la *= 'S' === strtoupper( (string) ( $g['GPSLatitudeRef'] ?? 'N' ) ) ? -1 : 1;
		$lo *= 'W' === strtoupper( (string) ( $g['GPSLongitudeRef'] ?? 'E' ) ) ? -1 : 1;
		return array( round( $la, 7 ), round( $lo, 7 ), $at );
	}

	/** Pick up: a trailer is marked picked up (Incomplete until its photo) and the camera opens; signs open their list. */
	public static function rest_pickup( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		$p   = self::mine( $req );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		if ( 'out' !== $p['state'] || ! self::acts( $p, $uid ) ) {
			return self::err( 'not_out', __( 'That is not out now.', 'zorderz' ), 409 );
		}
		if ( 'trailer' !== $p['kind'] ) {
			return rest_ensure_response( array( 'item' => self::fresh( $p['id'] ) ) );
		}
		if ( empty( $p['end_logged_at'] ) ) {
			self::put( (int) $p['id'], array( 'end_logged_at' => self::utc(), 'end_by' => $uid ) );
		}
		return rest_ensure_response( array( 'item' => self::fresh( $p['id'] ), 'camera' => self::cam( 'trailer_end', 'p' . (int) $p['id'] ), 'line' => __( 'Take the photo where you leave it.', 'zorderz' ) ) );
	}

	/** A sign logged at the phone's own reading, without a photo: kept, Incomplete until its photo. At a booked pin it is that pin's sign. */
	public static function rest_sign_nophoto( WP_REST_Request $req ) {
		global $wpdb;
		$uid = get_current_user_id();
		$p   = self::mine( $req );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		$pid = (int) $p['id'];
		if ( 'signs' !== $p['kind'] || ! in_array( $p['state'], array( 'out', 'back' ), true ) || ! self::acts( $p, $uid ) || (int) $p['user_id'] !== $uid ) {
			return self::err( 'role', __( 'Only the person who logged these signs adds one.', 'zorderz' ), 403 );
		}
		$at = self::point( $req );
		if ( ! $at ) {
			return self::err( 'no_fix', __( 'The phone didn\'t give a location. Take the sign\'s photo instead.', 'zorderz' ), 400 );
		}
		$have = self::signs_of( $pid, true );
		if ( count( $have ) >= self::MAX_SIGNS ) {
			return self::err( 'too_many', __( 'That drop is full.', 'zorderz' ), 409 );
		}
		list( $lat, $lng, $acc ) = $at;
		$find = class_exists( 'ZRP_Sign_Find' );
		$w    = self::where_at( $lat, $lng, $uid );
		$row  = array(
			'state'      => 'out',
			'placed_at'  => self::utc(),
			'lat'        => $lat,
			'lng'        => $lng,
			'acc_m'      => $acc,
			'where_text' => $w['where'],
			'jur'        => $w['jur'],
			'city'       => $w['city'],
			'promoting'  => (string) $p['promoting'],
			'design'     => (string) $p['design'],
			'proof_ok'   => 0,
			'proof_why'  => '',
			'updated_at' => self::utc(),
		);
		$stay = function ( $home, $cap ) { return array( 'at_home' => $home ? 1 : 0, 'home_by' => $home ? 'pin' : 'auto', 'due_at' => self::utc( self::now() + self::stay_days( $home ? 1 : 0, $cap ) * 86400 ) ); };
		$sid  = 0;
		$pin  = $find ? ZRP_Sign_Find::pin_for( $pid, $lat, $lng ) : null;
		if ( $pin && $wpdb->update( self::t_sign(), $row + $stay( 'home' === (string) $pin['plan_kind'], max( 1, (int) $pin['plan_days'] ) ), array( 'id' => (int) $pin['id'], 'state' => 'planned' ) ) ) {
			$sid = (int) $pin['id'];
		}
		if ( ! $sid ) {
			$left = $find ? (int) ZRP_Sign_Find::left_days( $pid, $lat, $lng ) : 0;   // a pin left off close by: its days still hold
			if ( ! $wpdb->insert( self::t_sign(), $row + $stay( false, $left ) + array( 'placement_id' => $pid, 'n' => self::next_n( $have ), 'user_id' => $uid, 'created_at' => self::utc(), 'plan_days' => $left ) ) ) {
				return self::err( 'db', __( 'The sign could not be saved. Try again.', 'zorderz' ), 500 );
			}
			$sid = (int) $wpdb->insert_id;   // read before anything else writes
		}
		self::sign_rules_for( $w['jur'] );
		self::settle( $pid );
		return rest_ensure_response( array( 'item' => self::fresh( $pid ), 'sign' => $sid, 'camera' => self::cam( 'sign_photo', 's' . $sid ) ) );
	}

	/**
	 * Change which trailer it was, which design the signs are, or what it promotes. A booking moved to another trailer holds
	 * the trailers' lock from its check to the check after its write, given back however this ends.
	 */
	public static function rest_change( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		$p   = self::mine( $req );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		if ( ! self::acts( $p, $uid ) ) {
			return self::err( 'not_yours', __( 'Only the person who logged it (or an owner) can change it.', 'zorderz' ), 403 );
		}
		$locked = false;
		try {
			$data = self::change_trailer( $p, $uid, sanitize_key( (string) $req->get_param( 'trailer' ) ), $locked );
			$say  = $req->get_param( 'promoting' );
			$dk   = $req->get_param( 'design' );
			if ( ! is_wp_error( $data ) && null !== $say ) {
				$say  = (string) $say;
				$data = in_array( $say, self::promote(), true ) ? array( 'promoting' => $say ) + $data : self::err( 'promote', __( 'Pick one from What we promote.', 'zorderz' ), 400 );
			}
			if ( ! is_wp_error( $data ) && null !== $dk ) {
				$more = self::change_design( $p, sanitize_key( (string) $dk ), null === $say );
				$data = is_wp_error( $more ) ? $more : $data + $more;
			}
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			if ( ! $data ) {
				return self::err( 'nothing', __( 'Nothing to change.', 'zorderz' ), 400 );
			}
			self::write_change( $p, $uid, $data, null !== $say );
			if ( isset( $data['trailer'] ) && 'planned' === $p['state'] && class_exists( 'ZRP_Book' ) ) {
				// two changes or bookings onto that trailer at once: the lower id stands, this one goes back
				$first = ZRP_Book::clash( $data['trailer'], self::ts( $p['plan_at'] ), self::ts( $p['plan_due'] ), (int) $p['id'], (int) $p['id'] );
				if ( $first ) {
					self::put( (int) $p['id'], array( 'trailer' => $p['trailer'], 'promoting' => $p['promoting'] ) );
					/* translators: %s: who has the trailer, and when */
					return self::err( 'booked', sprintf( __( 'Just booked: %s', 'zorderz' ), ZRP_Book::clash_words( $first, $data['trailer'], $uid ) ), 409 );
				}
			}
			if ( isset( $data['trailer'] ) && ! empty( $p['start_ok'] ) && 'out' === $p['state'] ) {
				$q = self::get( (int) $p['id'] );
				list( $due, $why ) = self::trailer_due( $q, self::ts( $q['placed_at'] ) );
				self::put( (int) $p['id'], array( 'due_at' => self::utc( $due ), 'due_why' => $why ) );
			}
			return rest_ensure_response( array( 'item' => self::fresh( $p['id'] ) ) );
		} finally {
			if ( $locked ) {
				ZRP_Book::unlock( 'trailers' );
			}
		}
	}

	private static function change_trailer( array $p, $uid, $key, &$locked ) {
		if ( '' === $key ) {
			return array();
		}
		$may = 'trailer' === $p['kind'] ? self::trailers_for( $uid ) : array();
		if ( ! isset( $may[ $key ] ) ) {
			return ( 'trailer' === $p['kind'] ? self::trailer_refused( $key ) : null ) ?? self::err( 'trailer', __( 'Which trailer?', 'zorderz' ), 400 );
		}
		if ( 'planned' === $p['state'] && $key !== (string) $p['trailer'] && class_exists( 'ZRP_Book' ) ) {
			// a booking: only a trailer the person placing it may take, and free for the whole stay
			if ( ! self::may_take( (int) $p['user_id'], $may[ $key ] ) ) {
				return self::trailer_refused( $key, true );
			}
			if ( ! ZRP_Book::lock( 'trailers' ) ) {
				return self::busy();
			}
			$locked = true;
			$c      = ZRP_Book::clash( $key, self::ts( $p['plan_at'] ), self::ts( $p['plan_due'] ), (int) $p['id'] );
			if ( $c ) {
				return self::err( 'booked', ZRP_Book::clash_words( $c, $key, $uid ), 409 );
			}
		}
		return array( 'trailer' => $key, 'promoting' => $may[ $key ]['banner'] );
	}

	private static function busy() { return self::err( 'busy', __( 'Someone is booking a trailer this moment. Try again.', 'zorderz' ), 409 ); }

	/** A drop is one design, and its signs follow. Booked pins were checked for their design, so it stays while any waits. */
	private static function change_design( array $p, $dk, $promote_too ) {
		$on = ZRP_Signs::designs( true );
		if ( 'signs' !== $p['kind'] || ! isset( $on[ $dk ] ) ) {
			return self::err( 'design', __( 'Pick one of the yard signs on the list.', 'zorderz' ), 400 );
		}
		if ( $dk !== (string) $p['design'] && ( 'planned' === $p['state'] || ( class_exists( 'ZRP_Sign_Find' ) && ZRP_Sign_Find::planned( (int) $p['id'] ) ) ) ) {
			/* translators: %s: a design's name */
			return self::err( 'booked_design', sprintf( __( 'These signs were booked as %s: the design stays while pins wait. Call it off and book again for another.', 'zorderz' ), $on[ $p['design'] ]['name'] ?? __( 'another design', 'zorderz' ) ), 409 );
		}
		$out = array( 'design' => $dk );
		if ( $promote_too && in_array( $on[ $dk ]['promotes'], self::promote(), true ) ) {
			$out['promoting'] = $on[ $dk ]['promotes'];
		}
		return $out;
	}

	/** The change, on the log, on its signs, and as this person's last choice when the log is theirs ($chose: they named what it promotes). */
	private static function write_change( array $p, $uid, array $data, $chose ) {
		global $wpdb;
		$pid = (int) $p['id'];
		if ( 'signs' === $p['kind'] && isset( $data['promoting'] ) ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t_sign() . " SET promoting = %s, updated_at = %s WHERE placement_id = %d AND state = 'out'", $data['promoting'], self::utc(), $pid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_sign(); every value is a placeholder
		}
		if ( isset( $data['design'] ) ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t_sign() . " SET design = %s, updated_at = %s WHERE placement_id = %d AND state <> 'undone'", $data['design'], self::utc(), $pid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_sign(); every value is a placeholder
		}
		self::put( $pid, $data );
		if ( (int) $p['user_id'] !== (int) $uid ) {
			return;
		}
		if ( isset( $data['trailer'] ) ) {
			update_user_meta( $uid, self::META_TR, $data['trailer'] );
		}
		if ( $chose && 'signs' === $p['kind'] ) {
			update_user_meta( $uid, self::META_PR, $data['promoting'] );
		}
		if ( isset( $data['design'] ) ) {
			update_user_meta( $uid, ZRP_Signs::META_LAST, $data['design'] );
		}
	}

	/** Undo. A booking started by mistake goes back to booked; anything else is taken off, and its history says so. */
	public static function rest_undo( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		$p   = self::mine( $req );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		$booked = 'out' === $p['state'] && ! empty( $p['booked_at'] );
		if ( $booked && 'signs' === $p['kind'] && (int) $p['user_id'] === $uid && class_exists( 'ZRP_Sign_Find' ) ) {
			return self::undo_started_signs( $p, $uid );
		}
		if ( ! self::undoable( $p, $uid ) ) {
			return self::err( 'too_late', __( 'That can no longer be undone here. Ask an owner.', 'zorderz' ), 409 );
		}
		if ( $booked && 'trailer' === $p['kind'] && empty( $p['end_logged_at'] ) && class_exists( 'ZRP_Book' ) ) {
			return self::undo_dropped_trailer( $p, $uid );
		}
		// a booking taken back reads as called off, so a homeowner's no that comes later can still be saved on its card
		$off = ! empty( $p['booked_at'] ) && ( 'out' === $p['state'] || ( 'planned' === $p['state'] && 'signs' === $p['kind'] ) );
		self::put( (int) $p['id'], array( 'state' => 'undone', 'undone_at' => self::utc(), 'expect' => null ) + ( $off ? array( 'cancelled_at' => self::utc(), 'cancelled_by' => $uid ) : array() ) );
		if ( 'signs' === $p['kind'] ) {
			global $wpdb;
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t_sign() . " SET state = 'undone', updated_at = %s WHERE placement_id = %d AND state = 'planned'", self::utc(), (int) $p['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_sign(); every value is a placeholder
			if ( $off ) {
				return self::off_reply( (int) $p['id'], $uid, __( 'Removed: the booking is undone.', 'zorderz' ) );
			}
		}
		return rest_ensure_response( array( 'ok' => true, 'id' => (int) $p['id'] ) );
	}

	private static function back_to_booked( $pid, $line ) {
		return rest_ensure_response( array( 'ok' => true, 'id' => (int) $pid, 'item' => self::fresh( $pid ), 'line' => $line ) );
	}

	/** A booked drop started by mistake: back to booked with its pins, but never once a sign was placed or while a photo may still come. */
	private static function undo_started_signs( array $p, $uid ) {
		global $wpdb;
		$pid = (int) $p['id'];
		self::reconcile( $p );
		$p = self::get( $pid ) ?: $p;
		if ( self::signs_of( $pid ) ) {
			return self::err( 'placed', __( 'A sign is placed already, so this drop stays. A sign put in by mistake: pick it up (Got it).', 'zorderz' ), 409 );
		}
		$n = self::waiting( $p );
		if ( $n ) {
			/* translators: %d: how many photos */
			return self::err( 'waiting', sprintf( _n( '%d photo is still on its way from the camera, so it stays started.', '%d photos are still on their way from the camera, so it stays started.', $n, 'zorderz' ), $n ), 409 );
		}
		if ( ZRP_Sign_Find::may_still_come( $p ) ) {
			return self::err( 'waiting', __( 'The camera was open for this drop in the last two hours, so a photo may still come. It stays started for now.', 'zorderz' ), 409 );
		}
		self::cam_shut( $pid );
		$now = self::utc();
		if ( ! ZRP_Sign_Find::planned( $pid ) ) {
			// no sign, no pin left and nothing coming: Remove takes the drop off, kept as called off with who
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t_place() . " SET state = 'undone', undone_at = %s, cancelled_at = %s, cancelled_by = %d, expect = NULL, updated_at = %s WHERE id = %d AND state = 'out'", $now, $now, $uid, $now, $pid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_place(); every value is a placeholder
			return self::off_reply( $pid, $uid, __( 'Removed: no sign was placed.', 'zorderz' ) );
		}
		$ok = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t_place() . " SET state = 'planned', created_at = %s, updated_at = %s, expect = NULL WHERE id = %d AND state = 'out'", $p['booked_at'], $now, $pid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_place(); every value is a placeholder
		if ( ! $ok || self::signs_of( $pid ) ) {
			if ( $ok ) {
				$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t_place() . " SET state = 'out', updated_at = %s WHERE id = %d AND state = 'planned'", $now, $pid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_place(); every value is a placeholder
			}
			return self::err( 'changed', __( 'A sign was just placed. Look again.', 'zorderz' ), 409 );
		}
		return self::back_to_booked( $pid, __( 'Back to booked. Press Start when you are there.', 'zorderz' ) );
	}

	/** A booked trailer dropped off by mistake: back to booked, only as it was read and only when its time is still free. */
	private static function undo_dropped_trailer( array $p, $uid ) {
		global $wpdb;
		$pid = (int) $p['id'];
		if ( ! ZRP_Book::lock( 'trailers' ) ) {
			return self::busy();
		}
		try {
			$c = ZRP_Book::clash( (string) $p['trailer'], self::ts( $p['plan_at'] ), self::ts( $p['plan_due'] ), $pid );
			if ( $c ) {
				/* translators: %s: who has the trailer, and when */
				return self::err( 'booked', sprintf( __( '%s So it stays dropped off.', 'zorderz' ), ZRP_Book::clash_words( $c, (string) $p['trailer'], $uid ) ), 409 );
			}
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from t_place(); every value is a placeholder
			$n = $wpdb->query( $wpdb->prepare(
				'UPDATE ' . self::t_place() . " SET state = 'planned', created_at = %s, updated_at = %s, expect = NULL, start_media = NULL, start_ok = 0, start_why = '', placed_at = NULL, due_at = NULL, due_why = '', lat = NULL, lng = NULL, acc_m = NULL, where_text = '', jur = '', city = '', end_logged_at = NULL, end_by = NULL, end_media = NULL, end_ok = 0, end_why = '', end_at = NULL, moved_m = NULL, see_start = 0
				WHERE id = %d AND state = 'out' AND end_logged_at IS NULL AND start_ok = %d AND COALESCE(start_media, 0) = %d",
				$p['booked_at'], self::utc(), $pid, empty( $p['start_ok'] ) ? 0 : 1, (int) $p['start_media']
			) );
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} finally {
			ZRP_Book::unlock( 'trailers' );
		}
		if ( false === $n ) {
			return self::err( 'db', __( 'That did not save. Try again.', 'zorderz' ), 500 );
		}
		if ( ! $n ) {
			return self::err( 'changed', __( 'It just changed (its photo, or Pick up). Look again.', 'zorderz' ), 409 );
		}
		if ( ! empty( $p['see_start'] ) && (int) $p['start_media'] > 0 ) {
			do_action( 'zdz_see_taken_back', (int) $p['start_media'], 'start' );   // a drop-off made from a photo: its reading is told
		}
		return self::back_to_booked( $pid, __( 'Back to booked. Drop it off when you are there.', 'zorderz' ) );
	}

	/** Parked it somewhere new? Log it here: the pick-up photo starts a new parking of the same trailer, once. */
	public static function rest_again( WP_REST_Request $req ) {
		global $wpdb;
		$uid = get_current_user_id();
		$p   = self::mine( $req );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		if ( 'trailer' === $p['kind'] && ! isset( self::trailers_for( $uid )[ $p['trailer'] ] ) ) {
			// given to someone else, not this person's to take any more, or turned off
			return self::trailer_refused( $p['trailer'] ) ?? self::err( 'trailer_off', __( 'That trailer is off the list.', 'zorderz' ), 409 );
		}
		if ( 'trailer' !== $p['kind'] || ! self::may_again( $p, $uid ) ) {
			return self::err( 'no', __( 'That pick-up can\'t start a new parking.', 'zorderz' ), 409 );
		}
		$ref = 'again' . (int) $p['id'];
		$wpdb->insert( self::t_place(), array( 'kind' => 'trailer', 'trailer' => $p['trailer'], 'user_id' => $uid, 'state' => 'out', 'promoting' => $p['promoting'], 'client_ref' => $ref, 'created_at' => self::utc(), 'updated_at' => self::utc() ) );
		$id = (int) $wpdb->insert_id;
		// two taps at once make two rows: the lower id stands, the other is taken back before it links anything
		$first = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(id) FROM ' . self::t_place() . " WHERE user_id = %d AND client_ref = %s AND state <> 'undone'", $uid, $ref ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_place(); every value is a placeholder
		$r     = $first && $first !== $id ? null : self::link( $id, 'start', 0, (int) $p['end_media'], null, $uid, true );
		if ( null === $r || is_wp_error( $r ) ) {
			self::put( $id, array( 'state' => 'undone', 'undone_at' => self::utc() ) );
			return $r ?? rest_ensure_response( array( 'item' => self::fresh( $first ) ) );
		}
		return rest_ensure_response( array( 'item' => self::fresh( $id ) ) );
	}

	/** One sign: Got it (with the phone's reading), Not there, back out (Undo), taken off, at a customer's home or not. */
	public static function rest_sign_act( WP_REST_Request $req ) {
		$uid = get_current_user_id();
		$s   = self::sign( (int) $req->get_param( 'sid' ) );
		$p   = $s ? self::get( (int) $s['placement_id'] ) : null;
		if ( ! $s || ! $p || 'undone' === $s['state'] || ! self::sees( $p, $uid ) ) {
			return self::err( 'not_found', __( 'That sign is not there.', 'zorderz' ), 404 );
		}
		if ( ! self::acts( $p, $uid ) ) {
			return self::err( 'not_yours', __( 'Only the person who placed these signs (or an owner) can do that.', 'zorderz' ), 403 );
		}
		if ( 'planned' === $s['state'] ) {
			return self::err( 'not_placed', __( 'That sign is not placed yet.', 'zorderz' ), 409 );
		}
		$act  = sanitize_key( (string) $req->get_param( 'act' ) );
		$late = self::err( 'too_late', __( 'That can no longer be undone here.', 'zorderz' ), 409 );
		if ( in_array( $act, array( 'got', 'missing' ), true ) && 'out' !== $s['state'] ) {
			return self::err( 'not_out', __( 'That sign is already ticked.', 'zorderz' ), 409 );
		}
		switch ( $act ) {
			case 'got':
				$at = self::point( $req );
				$d  = $at && is_numeric( $s['lat'] ) ? (int) round( self::dist( $s['lat'], $s['lng'], $at[0], $at[1] ) ) : null;
				if ( null !== $d && $d > self::metres( 'got' ) && empty( $req->get_param( 'sure' ) ) ) {
					/* translators: %s: a distance */
					return rest_ensure_response( array( 'ask' => true, 'distance_m' => $d, 'message' => sprintf( __( 'You\'re %s from this sign. Got it anyway?', 'zorderz' ), self::far( $d ) ) ) );
				}
				self::put_sign( (int) $s['id'], array( 'state' => 'back', 'back_at' => self::utc(), 'back_by' => $uid, 'back_m' => $d ) );
				break;
			case 'missing':   // missing again counts again, even when an earlier loss of this sign was marked replaced
				self::put_sign( (int) $s['id'], array( 'state' => 'missing', 'back_at' => self::utc(), 'back_by' => $uid, 'replaced_at' => null, 'replaced_by' => null ) );
				break;
			case 'out':
				if ( ! in_array( $s['state'], array( 'back', 'missing' ), true ) || self::ts( $s['back_at'] ) < self::now() - self::UNDO_S ) {
					return $late;
				}
				self::put_sign( (int) $s['id'], array( 'state' => 'out', 'back_at' => null, 'back_by' => null, 'back_m' => null, 'replaced_at' => null, 'replaced_by' => null ) );
				break;
			case 'undo':
				if ( (int) $p['user_id'] !== $uid || ( ! empty( $s['proof_ok'] ) && ( 'out' !== $s['state'] || self::ts( $s['created_at'] ) < self::now() - self::UNDO_S ) ) ) {
					return $late;
				}
				self::put_sign( (int) $s['id'], array( 'state' => 'undone' ) );
				break;
			case 'home':
			case 'world':
				self::set_home( $s, 'home' === $act );
				break;
			default:
				return self::err( 'act', __( 'Got it, Not there, or Undo?', 'zorderz' ), 400 );
		}
		self::settle( (int) $p['id'] );
		return rest_ensure_response( array( 'item' => self::fresh( $p['id'] ) ) );
	}

	/** At a customer's home, or not, as a person says: how long it stays follows, and a photo at a home becomes its taker's own. */
	private static function set_home( array $s, $home ) {
		$due = ( self::ts( $s['placed_at'] ) ?: self::now() ) + self::stay_days( $home ? 1 : 0, (int) $s['plan_days'] ) * 86400;
		if ( 'no' === (string) $s['plan_ok'] && self::ts( $s['due_at'] ) ) {
			$due = min( $due, self::ts( $s['due_at'] ) );   // after a homeowner's no it stays due
		}
		self::put_sign( (int) $s['id'], array( 'at_home' => $home ? 1 : 0, 'home_by' => 'person', 'due_at' => self::utc( $due ) ) );
		if ( $home && (int) $s['media_id'] > 0 && class_exists( 'ZDZ_User_Media' ) ) {
			self::make_private( ZDZ_User_Media::get_by_id( (int) $s['media_id'] ) );
		}
	}
}
