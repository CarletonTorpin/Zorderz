<?php
/**
 * ZRP_Privacy_View -- the Route Planner for an account in Privacy View: test logs of its own, and nothing of the team's.
 *
 * An administrator may put an account in Privacy View (an assistant's account, a demonstration, an outside contractor). The
 * Route Planner stays closed to it until an administrator opens it (Zorderz, Route Planner: option zrp_privacy_view_mode,
 * off by default). Opened, the account logs made-up trailers and yard signs, picks them up and removes them, as a person
 * does with real ones, and never reads, changes or adds to a log of the team's:
 *
 *   tables of its own    wp_zrp_pv_placements and wp_zrp_pv_signs. ZRP_Mkt opens them only inside pv(), so no list, count,
 *                        map, history or other app of the team ever meets a test log, and the account never meets a real one.
 *   no place, no photo   Nothing here asks where the device is, takes a file or opens the camera. The account picks one of
 *                        the business's places from a list, and "Use a test photo" stands for a photo that counts.
 *   trailers of its own  The test trailers Team Roles keeps for it (zro_pv_vehicles); where Team Roles has none for it, one
 *                        made-up trailer. Never one of the company's.
 *   marked as tests      Everything it makes begins with the business's mark for a made-up record.
 *   ten requests         each by POST with exactly its fields (FIELDS). Every other request of this app, its settings page
 *                        and every REST route stay refused, here as well as at the platform's gate.
 *   limits               MAX_DAY started a day (removing one gives nothing back), MAX_KEPT kept, MAX_SIGNS signs in a drop.
 *
 * Its test logs are on its own lists in Projects and My next, and on those of the one administrator it may write to, who
 * reads them there and can do nothing with them. What it is sent holds no place, and words the team wrote (what the
 * business promotes) go through the platform's rule for prose. No reply holds a customer's words, so none of these requests
 * is registered for the platform's second reader.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRP_Privacy_View {

	/** The only requests of this app the account may make, each with the only fields it may carry besides action and nonce. */
	const FIELDS = array(
		'zrp_pv_boot'       => array(),
		'zrp_pv_list'       => array(),
		'zrp_pv_one'        => array( 'id' ),
		'zrp_pv_log'        => array( 'kind', 'trailer', 'city', 'promoting', 'client' ),
		'zrp_pv_test_photo' => array( 'id', 'role' ),
		'zrp_pv_pickup'     => array( 'id' ),
		'zrp_pv_sign'       => array( 'sid', 'act' ),
		'zrp_pv_change'     => array( 'id', 'trailer', 'promoting', 'city' ),
		'zrp_pv_undo'       => array( 'id' ),
		'zrp_pv_remove'     => array( 'id' ),
	);

	/** off | on: whether the Route Planner is open (as above) to accounts in Privacy View. */
	const MODE_OPTION = 'zrp_privacy_view_mode';

	const NONCE     = 'zrp_pv';
	const MAX_DAY   = 20;
	const MAX_KEPT  = 40;
	const MAX_SIGNS = 6;
	const MAX_TR    = 5;
	const PARTNER   = 'pvtest';   // a test log's key on its administrator's list, so it never meets one of the team's

	const META_TR   = 'zrp_pv_last_trailer';
	const META_PR   = 'zrp_pv_last_promote';
	const META_CITY = 'zrp_pv_city';
	const META_DAY  = 'zrp_pv_day';   // { day, n }: how many it started that day

	/** Never in a reply, at any depth, whatever built it. */
	const NEVER = array( 'pin', 'pins', 'lat', 'lng', 'acc', 'acc_m', 'home', 'homes_off', 'home_project', 'zones', 'history', 'thumb', 'see' );
	/** Words a person wrote, or that are made from them: through the platform's rule for prose. */
	const WORDS = array( 'promoting', 'promote', 'title', 'name', 'brand', 'line', 'why', 'label', 'customer', 'missing_what' );

	private static $booted = false;

	/** As the app's files load: the platform's gate asks for these lists before any app starts. */
	public static function boot() {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;
		add_filter( 'zdz_privacy_view_allowed_apps', array( __CLASS__, 'app_open' ) );
		add_filter( 'zdz_privacy_view_app_only', array( __CLASS__, 'app_open' ) );   // only inside the app: its verbs stay closed to the account
		add_filter( 'zdz_privacy_view_allowed_ajax', array( __CLASS__, 'allowed_ajax' ) );
		add_filter( 'zdz_privacy_view_ajax_keys', array( __CLASS__, 'ajax_keys' ) );
		add_filter( 'zdz_privacy_view_allowed_rest', array( __CLASS__, 'allowed_rest' ), PHP_INT_MAX );
		add_filter( 'zdz_privacy_view_app_phrases', array( __CLASS__, 'app_phrases' ) );
		add_filter( 'zdz_privacy_view_words', array( __CLASS__, 'place_words' ) );
		add_action( 'admin_init', array( __CLASS__, 'guard' ), 0, 0 );   // admin-ajax.php runs it before the request's own handler
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'rest_guard' ), 0, 3 );
		foreach ( array_keys( self::FIELDS ) as $action ) {
			add_action( 'wp_ajax_' . $action, array( __CLASS__, 'handle' ), 10, 0 );
		}
		add_filter( 'zdz_marketing_items_pv', array( __CLASS__, 'items_for_account' ), 10, 3 );
		add_filter( 'zrp_admin_posted', array( __CLASS__, 'admin_posted' ) );
		add_action( 'zrp_admin_form', array( __CLASS__, 'admin_form' ), 20, 0 );
	}

	/* ------------------------------------------------------------------ the switch, and what the platform is told */

	/** Has an administrator opened the Route Planner to accounts in Privacy View? Anything but exactly "on" is no. */
	public static function open() { return 'on' === get_option( self::MODE_OPTION, 'off' ); }

	public static function app_open( $apps ) {
		$apps = is_array( $apps ) ? $apps : array();
		if ( self::open() && ! in_array( ZRP_APP_ID, $apps, true ) ) {
			$apps[] = ZRP_APP_ID;
		}
		return $apps;
	}

	public static function allowed_ajax( $actions ) {
		$actions = is_array( $actions ) ? $actions : array();
		return self::open() ? array_values( array_unique( array_merge( $actions, array_keys( self::FIELDS ) ) ) ) : $actions;
	}

	public static function ajax_keys( $rows ) {
		$rows = is_array( $rows ) ? $rows : array();
		return self::open() ? array_merge( $rows, self::FIELDS ) : $rows;
	}

	/** No REST route of this app is open to the account, whatever was added. */
	public static function allowed_rest( $routes ) {
		return array_values( array_filter( is_array( $routes ) ? $routes : array(), function ( $r ) { return ! self::our_route( $r ); } ) );
	}

	/** This app's own fixed phrases in its replies, so an ordinary word in one is never taken for somebody's name. */
	public static function app_phrases( $phrases ) {
		$phrases = is_array( $phrases ) ? $phrases : array();
		return self::open() ? array_values( array_unique( array_merge( $phrases, array(
			self::words( 'refused' ),
			self::words( 'stale' ),
			self::words( 'failed' ),
			self::words( 'gone' ),
			self::words( 'too_late' ),
			self::words( 'note' ),
			self::words( 'hint' ),
			self::words( 'test_photo' ),
			__( 'Logged. Use a test photo to place it.', 'zorderz' ),
			__( 'Logged. One test photo for each sign.', 'zorderz' ),
			__( 'Use a test photo for where you leave it.', 'zorderz' ),
			__( 'No photo of the trailer where it stands yet.', 'zorderz' ),
			__( 'No sign photos yet.', 'zorderz' ),
			__( 'Take the photo', 'zorderz' ),
			__( 'Take the photo where you leave it', 'zorderz' ),
			__( 'Take the sign photos', 'zorderz' ),
			__( 'Pick up or move it', 'zorderz' ),
			__( 'Pick up the signs', 'zorderz' ),
			/* translators: %d: how many signs */
			__( 'Pick up %d signs', 'zorderz' ),
		) ) ) ) : $phrases;
	}

	/**
	 * The business's places, by name, for the platform's list of words that are no person's: only while one of this app's own
	 * ten requests is answered, whose replies hold no customer, so the account can read the list it picks a place from.
	 * Anywhere else a town of one word may be a customer's surname, and the platform's own list decides.
	 */
	public static function place_words( $vocabulary ) {
		$v      = is_array( $vocabulary ) ? $vocabulary : array();
		$action = isset( $_POST['action'] ) && is_string( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- which request this is, compared with a fixed list; nothing is done with it
		if ( ! isset( self::FIELDS[ $action ] ) || ! self::doing_ajax() || ! self::open() || ! self::is_account() ) {
			return $v;
		}
		foreach ( self::places() as $name ) {
			$parts = preg_split( '/[^\p{L}\p{N}\'’\-]+/u', $name, -1, PREG_SPLIT_NO_EMPTY ) ?: array();
			$whole = in_array( count( $parts ), array( 2, 3 ), true );   // the platform reads a phrase of two or three words; any other name goes word by word
			foreach ( $whole ? array( implode( ' ', $parts ) ) : $parts as $one ) {
				$v[ $whole ? 'phrases' : 'words' ][] = $one;
			}
		}
		return $v;
	}

	private static function doing_ajax() { return function_exists( 'wp_doing_ajax' ) ? wp_doing_ajax() : ( defined( 'DOING_AJAX' ) && DOING_AJAX ); }

	private static function words( $which ) {
		$w = array(
			'refused'    => __( 'Not available in Privacy View.', 'zorderz' ),
			'account'    => __( 'Only for an account in Privacy View.', 'zorderz' ),
			'stale'      => __( 'The page is out of date. Reload it.', 'zorderz' ),
			'failed'     => __( 'That did not go through. Try again.', 'zorderz' ),
			'gone'       => __( 'That test log is not there.', 'zorderz' ),
			'too_late'   => __( 'That can no longer be undone here.', 'zorderz' ),
			'note'       => __( 'Only you and your administrator see these test logs.', 'zorderz' ),
			'hint'       => __( 'To log a trailer, first add a test vehicle in Team Roles.', 'zorderz' ),
			'test_photo' => __( 'Use a test photo', 'zorderz' ),
		);
		return $w[ $which ];
	}

	/* ------------------------------------------------------------------ who, and the lock */

	/** Is this (the signed-in user by default) an account in Privacy View? Yes when the check itself fails. */
	public static function is_account( $uid = null ) { return ZRP_Mkt::privacy_view( null === $uid ? get_current_user_id() : (int) $uid ); }

	/**
	 * May the account open its card? An administrator opened the app and the platform lists it for the account; never the
	 * shared device. Only the card asks this: to the app itself the account is never a user (zrp_user_can_use()).
	 */
	public static function may_open( $uid ) {
		$uid = (int) $uid;
		if ( ! self::open() || ! self::is_account( $uid ) || zrp_is_kiosk( $uid ) || ! class_exists( 'ZDZ_Plugin_API' ) || ! method_exists( 'ZDZ_Plugin_API', 'user_can_access_app' ) ) {
			return false;
		}
		try {
			return (bool) ZDZ_Plugin_API::user_can_access_app( $uid, ZRP_APP_ID );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** The one administrator the account may write to; 0 for nobody. */
	private static function partner() {
		try {
			return class_exists( 'ZDZ_Privacy_View' ) && method_exists( 'ZDZ_Privacy_View', 'dm_partner' ) ? (int) ZDZ_Privacy_View::dm_partner() : 0;
		} catch ( \Throwable $e ) {
			return 0;
		}
	}

	/** Run $fn on the account's own tables, and put the switch back however it ends. */
	public static function pv( callable $fn ) {
		$was         = ZRP_Mkt::$pv;
		ZRP_Mkt::$pv = true;
		try {
			return $fn();
		} finally {
			ZRP_Mkt::$pv = $was;
		}
	}

	private static function our_route( $route ) {
		return 0 === stripos( ltrim( (string) $route, '/' ), trim( ZRP_REST::ns(), '/' ) . ZRP_REST::BASE );   // WordPress matches a route in any case
	}

	/**
	 * Why this request of the account is refused, or '' to let it by: only the ten, while the app is open to it, by POST, each
	 * with only its own fields and no file.
	 */
	public static function why_not( $action, $method, array $fields, $files = false ) {
		$action = (string) $action;
		if ( ! self::open() || ! isset( self::FIELDS[ $action ] ) ) {
			return 'action';
		}
		return 'POST' !== strtoupper( (string) $method ) || $files || array_diff( array_map( 'strval', $fields ), array( 'action', 'nonce' ), self::FIELDS[ $action ] ) ? 'field' : '';
	}

	/**
	 * admin_init, first of all: for the account, every request of this app but its ten ends here, and its settings page is
	 * closed. The platform's gate has refused them already; this holds if that list is ever widened.
	 */
	public static function guard() {
		if ( ! self::is_account() ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- read only to refuse the request, never to act on it
		if ( self::doing_ajax() ) {
			$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? strtolower( sanitize_text_field( wp_unslash( $_REQUEST['action'] ) ) ) : '';
			$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
			if ( 0 === strpos( $action, 'zrp' ) && '' !== self::why_not( $action, $method, array_merge( array_keys( $_GET ), array_keys( $_POST ) ), ! empty( $_FILES ) ) ) {
				wp_send_json_error( array( 'code' => 'zdz_privacy_view', 'message' => self::words( 'refused' ) ), 403 );
			}
			return;
		}
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? strtolower( sanitize_text_field( wp_unslash( $_GET['page'] ) ) ) : '';
		// phpcs:enable
		if ( 0 === strpos( $page, 'zrp' ) ) {
			wp_die( esc_html( self::words( 'refused' ) ), '', array( 'response' => 403 ) );
		}
	}

	/** rest_pre_dispatch: every REST route of this app is refused to the account, before its own check refuses it too. */
	public static function rest_guard( $result, $server = null, $request = null ) {
		$route = is_object( $request ) && method_exists( $request, 'get_route' ) ? (string) $request->get_route() : '';
		return self::our_route( $route ) && self::is_account() ? self::err( 'zdz_privacy_view', self::words( 'refused' ), 403 ) : $result;
	}

	/** The ten requests' one handler. */
	public static function handle() {
		$action = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- which of the ten this is; the nonce is checked before anything is read or done
		if ( ! self::open() || ! isset( self::FIELDS[ $action ] ) || ! self::is_account() ) {
			wp_send_json_error( array( 'code' => 'not_account', 'message' => self::words( 'account' ) ), 403 );
		}
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'code' => 'nonce', 'message' => self::words( 'stale' ) ), 403 );
		}
		nocache_headers();
		$in = array();
		foreach ( self::FIELDS[ $action ] as $f ) {
			if ( isset( $_POST[ $f ] ) && is_scalar( $_POST[ $f ] ) ) {
				$in[ $f ] = sanitize_text_field( wp_unslash( (string) $_POST[ $f ] ) );
			}
		}
		try {
			$r = self::answer( $action, $in, (int) get_current_user_id() );
		} catch ( \Throwable $e ) {
			$r = self::err( 'failed', self::words( 'failed' ), 500 );
		}
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( array( 'code' => $r->get_error_code(), 'message' => $r->get_error_message() ), (int) $r->get_error_data()['status'] );
		}
		wp_send_json_success( self::code_reply( $r ) );
	}

	/** One request answered, on the account's own tables, for an account the app is open to; anyone else: 403. */
	public static function answer( $action, array $in, $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 || ! self::open() || ! self::is_account( $uid ) ) {
			return self::err( 'not_account', self::words( 'account' ), 403 );
		}
		$do = array(
			'zrp_pv_boot'       => 'boot_for',
			'zrp_pv_list'       => 'listing',
			'zrp_pv_one'        => 'one',
			'zrp_pv_log'        => 'log',
			'zrp_pv_test_photo' => 'test_photo',
			'zrp_pv_pickup'     => 'pickup',
			'zrp_pv_sign'       => 'sign_act',
			'zrp_pv_change'     => 'change',
			'zrp_pv_undo'       => 'undo',
			'zrp_pv_remove'     => 'remove',
		)[ $action ] ?? '';
		if ( '' === $do ) {
			return self::err( 'zdz_privacy_view', self::words( 'refused' ), 403 );
		}
		return self::pv( function () use ( $do, $in, $uid ) { return self::$do( $uid, $in ); } );
	}

	private static function err( $code, $msg, $status = 409 ) { return new WP_Error( $code, $msg, array( 'status' => $status ) ); }

	/* ------------------------------------------------------------------ what it may choose */

	/** The business's mark for a made-up record (the platform's; Estimates' where the platform names none). */
	public static function mark() {
		$m = '';
		if ( class_exists( 'ZDZ_Privacy_View' ) && method_exists( 'ZDZ_Privacy_View', 'test_mark' ) ) {
			$m = (string) ZDZ_Privacy_View::test_mark();
		} elseif ( class_exists( 'ZEST_Terms_Note' ) && method_exists( 'ZEST_Terms_Note', 'test_mark' ) ) {
			$m = (string) ZEST_Terms_Note::test_mark();
		}
		$m = mb_substr( trim( sanitize_text_field( $m ) ), 0, 40 );
		return '' !== $m ? $m : 'Test Customer';
	}

	/** Something made up, named: always the mark first. */
	private static function test( $what ) { return self::mark() . ' ' . $what; }

	/**
	 * Its trailers, by a short key of their own (t1, t2 …; a key holding a word could come back from the platform's masking
	 * with that word coded): those Team Roles keeps for it that are in use, at most MAX_TR. One made-up trailer (t0) where
	 * Team Roles does not answer, or keeps none and is not open to the account to add one.
	 */
	public static function trailers( $uid ) {
		$list = null;
		try {
			$list = apply_filters( 'zro_pv_vehicles', null, (int) $uid );
			$adds = is_array( $list ) && class_exists( 'ZRO_Privacy_View' ) && method_exists( 'ZRO_Privacy_View', 'may_open' ) && ZRO_Privacy_View::may_open( (int) $uid );
		} catch ( \Throwable $e ) {
			$adds = false;
		}
		$out = array();
		foreach ( is_array( $list ) ? $list : array() as $v ) {
			if ( is_array( $v ) && 'trailer' === ( $v['kind'] ?? '' ) && ! empty( $v['on'] ) && preg_match( '/\Atest_(\d{1,6})\z/', (string) ( $v['key'] ?? '' ), $m ) && count( $out ) < self::MAX_TR ) {
				$name = trim( sanitize_text_field( (string) ( $v['name'] ?? '' ) ) );
				$out[ 't' . $m[1] ] = array( 'key' => 't' . $m[1], 'name' => mb_substr( 0 === mb_stripos( $name, self::mark() ) ? $name : self::test( $name ), 0, 80 ), 'brand' => '', 'color' => '', 'banner' => '' );
			}
		}
		return $out || $adds ? $out : array( 't0' => array( 'key' => 't0', 'name' => self::test( __( 'trailer', 'zorderz' ) ), 'brand' => '', 'color' => '', 'banner' => '' ) );
	}

	/** Which of its trailers: the one asked for, else its last, else its first; '' when it has none. */
	private static function trailer_for( $uid, $asked, array $tr ) {
		foreach ( array( (string) $asked, (string) get_user_meta( $uid, self::META_TR, true ), (string) ( array_keys( $tr )[0] ?? '' ) ) as $k ) {
			if ( isset( $tr[ $k ] ) ) {
				return $k;
			}
		}
		return '';
	}

	/** The business's own places, by their names: code => name. Empty until the business names one. */
	public static function places() {
		$out = array();
		foreach ( zrp_trailer_jurisdictions() as $code => $j ) {
			$out[ (string) $code ] = (string) $j['name'];
		}
		asort( $out );
		return $out;
	}

	/** Which place a new log is in: the one asked for, else its last, else the first; '' when the business names none. */
	private static function place_for( $uid, $asked ) {
		$all = self::places();
		foreach ( array( strtoupper( trim( (string) $asked ) ), (string) get_user_meta( $uid, self::META_CITY, true ), (string) ( array_keys( $all )[0] ?? '' ) ) as $c ) {
			if ( isset( $all[ $c ] ) ) {
				return $c;
			}
		}
		return '';
	}

	/** What a new log promotes: what was asked for, else its last, else the first of the list; '' for none. */
	private static function promote_for( $uid, $asked ) {
		$list = ZRP_Mkt::promote();
		foreach ( array( (string) $asked, (string) get_user_meta( $uid, self::META_PR, true ) ) as $p ) {
			if ( in_array( $p, $list, true ) ) {
				return $p;
			}
		}
		return (string) ( $list[0] ?? '' );
	}

	/* ------------------------------------------------------------------ reading */

	/** Test logs that are out, or were back within $days: one account's, or everyone's ($uid 0). Newest first, at most 100. */
	private static function rows( $uid, $days = ZRP_Mkt::DONE_DAYS ) {
		global $wpdb;
		$who  = $uid > 0 ? ' AND user_id = %d' : '';
		$args = array_merge( array( ZRP_Mkt::utc( ZRP_Mkt::now() - max( 1, min( 400, (int) $days ) ) * 86400 ) ), $uid > 0 ? array( (int) $uid ) : array() );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . ZRP_Mkt::t_place() . " WHERE state <> 'undone' AND ( state = 'out' OR end_at >= %s ){$who} ORDER BY id DESC LIMIT 100", $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from t_place(); $who is one of two fixed strings, its value is a placeholder
		return is_array( $rows ) ? $rows : array();
	}

	/** One of its own logs; "not there" in the same words whether it is another account's, undone, or never was. */
	private static function own( $uid, array $in ) {
		$p = ZRP_Mkt::get( (int) ( $in['id'] ?? 0 ) );
		return $p && (int) $p['user_id'] === $uid && 'undone' !== $p['state'] ? $p : self::err( 'not_found', self::words( 'gone' ), 404 );
	}

	/** A test log as a page draws it: the team's shape, made a test's: its own trailer's name, its own buttons, no place. */
	private static function item( array $p, $uid, $full = true ) {
		$it = ZRP_Mkt::shape( $p, (int) $uid, $full );
		if ( 'trailer' === $p['kind'] ) {
			$it['title']  = self::trailers( $uid )[ $p['trailer'] ]['name'] ?? self::test( __( 'trailer', 'zorderz' ) );
			$it['photos'] = ( empty( $p['start_ok'] ) ? 0 : 1 ) + ( empty( $p['end_ok'] ) ? 0 : 1 );
		} else {
			$it['title']  = self::test( __( 'yard signs', 'zorderz' ) );
			$it['photos'] = (int) ( $it['count']['total'] ?? 0 );
			foreach ( (array) ( $it['signs'] ?? array() ) as $i => $s ) {
				$it['signs'][ $i ]['at_home'] = false;
			}
		}
		$it = array_diff_key( $it, array_flip( self::NEVER ) ) + array( 'pin' => null );
		$it = array_merge( $it, array( 'color' => '', 'design_words' => '', 'test' => 1 ) );
		if ( $full ) {
			$mine      = (int) $p['user_id'] === (int) $uid;
			$it['can'] = array( 'act' => $mine, 'pickup' => $mine && 'out' === $p['state'], 'undo' => $mine && ZRP_Mkt::undoable( $p, $uid ), 'again' => false, 'remove' => $mine );
		}
		return $it;
	}

	private static function reply( $uid, $pid, $line = '' ) { return array( 'item' => self::item( ZRP_Mkt::get( (int) $pid ), $uid ), 'line' => $line ); }

	private static function one( $uid, array $in ) {
		$p = self::own( $uid, $in );
		return is_wp_error( $p ) ? $p : self::reply( $uid, $p['id'] );
	}

	private static function listing( $uid, array $in = array() ) {
		return array( 'items' => ZRP_Mkt::order( array_map( function ( $p ) use ( $uid ) { return self::item( $p, $uid ); }, self::rows( $uid ) ) ), 'everyone' => false, 'test' => 1 );
	}

	/** What its page starts from: its trailers, what the business promotes, the places, its logs. */
	private static function boot_for( $uid, array $in = array() ) {
		$tr     = self::trailers( $uid );
		$places = self::places();
		return array(
			'pv'        => 1,
			'may'       => array( 'log' => 1, 'tow' => $tr ? 1 : 0, 'admin' => 0 ),
			'trailers'  => array_values( $tr ),
			'trailer'   => self::trailer_for( $uid, '', $tr ),
			'promote'   => ZRP_Mkt::promote(),
			'promoting' => self::promote_for( $uid, '' ),
			'cities'    => array_map( function ( $code, $name ) { return array( 'code' => (string) $code, 'name' => $name ); }, array_keys( $places ), $places ),
			'city'      => self::place_for( $uid, '' ),
			'camera'    => 0,
			'check'     => 1,
			'days'      => array( 'home' => ZRP_Mkt::sign_days( 1 ), 'world' => ZRP_Mkt::sign_days( 0 ) ),
			'hint'      => $tr ? '' : self::words( 'hint' ),
			'note'      => self::words( 'note' ),
			'list'      => self::listing( $uid ),
		);
	}

	/* ------------------------------------------------------------------ writing, on its own tables only */

	private static function put( $table, $id, array $data ) {
		global $wpdb;
		return $wpdb->update( $table, $data + array( 'updated_at' => ZRP_Mkt::utc() ), array( 'id' => (int) $id ) );
	}

	/** How many logs of one account: those started since a moment, or all it keeps. */
	private static function counted( $uid, $since = '' ) {
		global $wpdb;
		if ( '' !== $since ) {
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . ZRP_Mkt::t_place() . ' WHERE user_id = %d AND created_at >= %s', $uid, $since ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_place(); every value is a placeholder
		}
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . ZRP_Mkt::t_place() . " WHERE user_id = %d AND state <> 'undone'", $uid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from t_place(); every value is a placeholder
	}


	private static function log( $uid, array $in ) {
		global $wpdb;
		$kind = sanitize_key( $in['kind'] ?? '' );
		if ( ! in_array( $kind, array( 'trailer', 'signs' ), true ) ) {
			return self::err( 'kind', __( 'A trailer or yard signs?', 'zorderz' ), 400 );
		}
		$dup = ZRP_Mkt::by_client( $uid, $in['client'] ?? '' );
		if ( $dup ) {
			return self::reply( $uid, $dup['id'] );   // the same tap sent twice: the first log stands
		}
		$now   = ZRP_Mkt::now();
		$today = ZRP_Mkt::local( $now, 'Y-m-d' );
		$day   = get_user_meta( $uid, self::META_DAY, true );
		$n     = is_array( $day ) && $today === ( $day['day'] ?? '' ) ? (int) ( $day['n'] ?? 0 ) : 0;
		if ( max( $n, self::counted( $uid, ZRP_Mkt::utc( $now - 86400 ) ) ) >= self::MAX_DAY ) {
			/* translators: %d: how many test logs */
			return self::err( 'enough', sprintf( __( 'In Privacy View, at most %d test logs a day. Try again tomorrow.', 'zorderz' ), self::MAX_DAY ), 429 );
		}
		if ( self::counted( $uid ) >= self::MAX_KEPT ) {
			/* translators: %d: how many test logs */
			return self::err( 'full', sprintf( __( 'You have %d test logs. Remove an older one first.', 'zorderz' ), self::MAX_KEPT ) );
		}
		$jur = self::place_for( $uid, $in['city'] ?? '' );
		$row = array(
			'kind'       => $kind,
			'user_id'    => $uid,
			'state'      => 'out',
			'jur'        => $jur,
			'city'       => self::places()[ $jur ] ?? '',
			'where_text' => 'trailer' === $kind ? self::test( __( 'spot', 'zorderz' ) ) : '',
			'promoting'  => self::promote_for( $uid, $in['promoting'] ?? '' ),
			'client_ref' => preg_match( '/\A[A-Za-z0-9]{8,36}\z/', (string) ( $in['client'] ?? '' ) ) ? $in['client'] : '',
			'created_at' => ZRP_Mkt::utc(),
			'updated_at' => ZRP_Mkt::utc(),
		);
		if ( 'trailer' === $kind ) {
			$row['trailer'] = self::trailer_for( $uid, $in['trailer'] ?? '', self::trailers( $uid ) );
			if ( '' === $row['trailer'] ) {
				return self::err( 'no_trailer', self::words( 'hint' ) );
			}
		}
		if ( ! $wpdb->insert( ZRP_Mkt::t_place(), $row ) ) {
			return self::err( 'db', self::words( 'failed' ), 500 );
		}
		$id = (int) $wpdb->insert_id;   // read before anything else writes
		update_user_meta( $uid, self::META_DAY, array( 'day' => $today, 'n' => $n + 1 ) );
		self::remember( $uid, $row );
		return self::reply( $uid, $id, 'trailer' === $kind ? __( 'Logged. Use a test photo to place it.', 'zorderz' ) : __( 'Logged. One test photo for each sign.', 'zorderz' ) );
	}

	/** The last trailer, place and words it used: what its next log starts from. */
	private static function remember( $uid, array $row ) {
		foreach ( array( 'trailer' => self::META_TR, 'jur' => self::META_CITY, 'promoting' => self::META_PR ) as $k => $meta ) {
			if ( isset( $row[ $k ] ) ) {
				update_user_meta( $uid, $meta, $row[ $k ] );
			}
		}
	}

	/** "Use a test photo": what a photo that counts would do, with no photo and no place. */
	private static function test_photo( $uid, array $in ) {
		$p = self::own( $uid, $in );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		$role = sanitize_key( $in['role'] ?? '' );
		if ( ! in_array( $role, 'trailer' === $p['kind'] ? array( 'start', 'end' ) : array( 'sign', 'sign_photo' ), true ) ) {
			return self::err( 'role', __( 'Which test photo?', 'zorderz' ), 400 );
		}
		if ( 'out' !== $p['state'] ) {
			return self::err( 'not_out', __( 'That is not out now.', 'zorderz' ) );
		}
		$e = 'start' === $role ? self::placed( $p ) : ( 'end' === $role ? self::left( $p, $uid ) : self::add_sign( $p, $uid ) );
		return $e ?? self::reply( $uid, $p['id'] );
	}

	/** The trailer placed, and due as the team's is: by the place's saved rule, which a test never has read. Null, or why not. */
	private static function placed( array $p ) {
		if ( empty( $p['start_ok'] ) ) {
			$now = ZRP_Mkt::now();
			list( $due, $why ) = ZRP_Mkt::trailer_due( $p, $now, false );
			self::put( ZRP_Mkt::t_place(), $p['id'], array( 'start_ok' => 1, 'start_why' => '', 'placed_at' => ZRP_Mkt::utc( $now ), 'due_at' => ZRP_Mkt::utc( $due ), 'due_why' => $why ) );
		}
		return null;
	}

	/** The trailer back. Null, or why not. */
	private static function left( array $p, $uid ) {
		if ( empty( $p['start_ok'] ) ) {
			return self::err( 'no_start', __( 'Add the test photo of where it stands first.', 'zorderz' ) );
		}
		$now = ZRP_Mkt::utc();
		self::put( ZRP_Mkt::t_place(), $p['id'], array( 'state' => 'back', 'end_ok' => 1, 'end_why' => '', 'end_by' => $uid, 'end_at' => $now, 'end_logged_at' => $p['end_logged_at'] ?: $now, 'moved_m' => 0 ) );
		return null;
	}

	/** One more sign in the drop. Null, or why not. */
	private static function add_sign( array $p, $uid ) {
		global $wpdb;
		$have = ZRP_Mkt::signs_of( (int) $p['id'], true );
		if ( count( $have ) >= self::MAX_SIGNS ) {
			/* translators: %d: how many signs */
			return self::err( 'too_many', sprintf( __( 'A test drop has at most %d signs. Log another drop.', 'zorderz' ), self::MAX_SIGNS ) );
		}
		$n   = 1 + max( array_merge( array( 0 ), array_map( 'intval', array_column( $have, 'n' ) ) ) );
		$now = ZRP_Mkt::utc();
		if ( ! $wpdb->insert( ZRP_Mkt::t_sign(), array(
			'placement_id' => (int) $p['id'],
			'n'            => $n,
			'user_id'      => $uid,
			'state'        => 'out',
			'placed_at'    => $now,
			'where_text'   => self::corner( $n ),
			'jur'          => (string) $p['jur'],
			'city'         => (string) $p['city'],
			'due_at'       => ZRP_Mkt::utc( ZRP_Mkt::now() + ZRP_Mkt::sign_days( 0 ) * 86400 ),
			'promoting'    => (string) $p['promoting'],
			'proof_ok'     => 1,
			'created_at'   => $now,
			'updated_at'   => $now,
		) ) ) {
			return self::err( 'db', self::words( 'failed' ), 500 );
		}
		ZRP_Mkt::settle( (int) $p['id'] );
		return null;
	}

	private static function corner( $n ) {
		/* translators: %d: a test sign's number */
		return self::test( sprintf( __( 'corner %d', 'zorderz' ), (int) $n ) );
	}

	private static function pickup( $uid, array $in ) {
		$p = self::own( $uid, $in );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		if ( 'out' !== $p['state'] ) {
			return self::err( 'not_out', __( 'That is not out now.', 'zorderz' ) );
		}
		if ( 'trailer' !== $p['kind'] ) {
			return self::reply( $uid, $p['id'] );
		}
		if ( empty( $p['start_ok'] ) ) {
			return self::err( 'no_start', __( 'Add the test photo of where it stands first.', 'zorderz' ) );
		}
		if ( empty( $p['end_logged_at'] ) ) {
			self::put( ZRP_Mkt::t_place(), $p['id'], array( 'end_logged_at' => ZRP_Mkt::utc(), 'end_by' => $uid ) );
		}
		return self::reply( $uid, $p['id'], __( 'Use a test photo for where you leave it.', 'zorderz' ) );
	}

	/** One test sign: Got it, Not there, back out, or taken off. */
	private static function sign_act( $uid, array $in ) {
		$s = ZRP_Mkt::sign( (int) ( $in['sid'] ?? 0 ) );
		$p = $s ? self::own( $uid, array( 'id' => $s['placement_id'] ) ) : null;
		if ( ! $p || is_wp_error( $p ) || 'undone' === $s['state'] ) {
			return self::err( 'not_found', self::words( 'gone' ), 404 );
		}
		$old  = function ( $at ) { return ZRP_Mkt::ts( $at ) < ZRP_Mkt::now() - ZRP_Mkt::UNDO_S; };
		$late = self::err( 'too_late', self::words( 'too_late' ) );
		switch ( sanitize_key( $in['act'] ?? '' ) ) {
			case 'got':
			case 'missing':
				if ( 'out' !== $s['state'] ) {
					return self::err( 'not_out', __( 'That sign is already ticked.', 'zorderz' ) );
				}
				$data = array( 'state' => 'got' === $in['act'] ? 'back' : 'missing', 'back_at' => ZRP_Mkt::utc(), 'back_by' => $uid );
				break;
			case 'out':
				if ( ! in_array( $s['state'], array( 'back', 'missing' ), true ) || $old( $s['back_at'] ) ) {
					return $late;
				}
				$data = array( 'state' => 'out', 'back_at' => null, 'back_by' => null );
				break;
			case 'undo':
				if ( 'out' !== $s['state'] || $old( $s['created_at'] ) ) {
					return $late;
				}
				$data = array( 'state' => 'undone' );
				break;
			default:
				return self::err( 'act', __( 'Got it, Not there, or Undo?', 'zorderz' ), 400 );
		}
		self::put( ZRP_Mkt::t_sign(), $s['id'], $data );
		ZRP_Mkt::settle( (int) $p['id'] );
		return self::reply( $uid, $p['id'] );
	}

	/** Which of its test trailers it was, what it promotes, or the place. */
	private static function change( $uid, array $in ) {
		$p = self::own( $uid, $in );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		$given = array_filter( array_intersect_key( $in, array( 'trailer' => 1, 'promoting' => 1, 'city' => 1 ) ), 'strlen' );
		$data  = array();
		if ( isset( $given['trailer'] ) ) {
			if ( 'trailer' !== $p['kind'] || ! isset( self::trailers( $uid )[ $given['trailer'] ] ) ) {
				return self::err( 'trailer', __( 'Which of your test trailers?', 'zorderz' ), 400 );
			}
			$data['trailer'] = $given['trailer'];
		}
		if ( isset( $given['promoting'] ) ) {
			if ( ! in_array( $given['promoting'], ZRP_Mkt::promote(), true ) ) {
				return self::err( 'promote', __( 'Pick one from What we promote.', 'zorderz' ), 400 );
			}
			$data['promoting'] = $given['promoting'];
		}
		if ( isset( $given['city'] ) ) {
			$code = strtoupper( trim( $given['city'] ) );
			$name = self::places()[ $code ] ?? '';
			if ( '' === $name ) {
				return self::err( 'city', __( 'Which place?', 'zorderz' ), 400 );
			}
			$data += array( 'jur' => $code, 'city' => $name );
		}
		if ( ! $data ) {
			return self::err( 'nothing', __( 'Nothing to change.', 'zorderz' ), 400 );
		}
		self::put( ZRP_Mkt::t_place(), $p['id'], $data );
		self::remember( $uid, $data );
		if ( 'signs' === $p['kind'] ) {
			foreach ( ZRP_Mkt::signs_of( (int) $p['id'] ) as $s ) {   // each sign carries its drop's place, and its words while it is out
				self::put( ZRP_Mkt::t_sign(), $s['id'], array_diff_key( $data, 'out' === $s['state'] ? array() : array( 'promoting' => 1 ) ) );
			}
			ZRP_Mkt::settle( (int) $p['id'] );
		} elseif ( ! empty( $p['start_ok'] ) && 'out' === $p['state'] ) {
			$q = ZRP_Mkt::get( (int) $p['id'] );
			list( $due, $why ) = ZRP_Mkt::trailer_due( $q, ZRP_Mkt::ts( $q['placed_at'] ), false );
			self::put( ZRP_Mkt::t_place(), $p['id'], array( 'due_at' => ZRP_Mkt::utc( $due ), 'due_why' => $why ) );
		}
		return self::reply( $uid, $p['id'] );
	}

	private static function undo( $uid, array $in ) {
		$p = self::own( $uid, $in );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		if ( ! ZRP_Mkt::undoable( $p, $uid ) ) {
			return self::err( 'too_late', __( 'That can no longer be undone. Remove it instead.', 'zorderz' ) );
		}
		self::put( ZRP_Mkt::t_place(), $p['id'], array( 'state' => 'undone', 'undone_at' => ZRP_Mkt::utc() ) );
		return array( 'ok' => true, 'id' => (int) $p['id'] );
	}

	/** A test log deleted, with its signs, in any state. */
	private static function remove( $uid, array $in ) {
		global $wpdb;
		$p = self::own( $uid, $in );
		if ( is_wp_error( $p ) ) {
			return $p;
		}
		$wpdb->delete( ZRP_Mkt::t_sign(), array( 'placement_id' => (int) $p['id'], 'user_id' => $uid ), array( '%d', '%d' ) );
		$wpdb->delete( ZRP_Mkt::t_place(), array( 'id' => (int) $p['id'], 'user_id' => $uid ), array( '%d', '%d' ) );
		return array( 'ok' => true, 'id' => (int) $p['id'] );
	}

	/* ------------------------------------------------------------------ what other apps ask */

	/** zdz_jobs_my_next_groups for the account: its own test logs' steps, each opening this app at that log, never the camera. */
	public static function my_next( $items, $uid ) {
		$items = is_array( $items ) ? $items : array();
		$uid   = (int) $uid;
		if ( $uid <= 0 || ! self::open() || ! self::is_account( $uid ) ) {
			return $items;
		}
		return array_merge( $items, self::pv( function () use ( $uid ) { return array_values( array_filter( array_map( function ( $p ) use ( $uid ) { return self::step( $p, $uid ); }, self::rows( $uid ) ) ) ); } ) );
	}

	/** The step one test log asks for today, as a row of My next; null for none. */
	private static function step( array $p, $uid ) {
		$it    = self::item( $p, $uid, false );
		$due   = ZRP_Mkt::ts( $p['due_at'] );
		$today = $due && ZRP_Mkt::local( $due, 'Y-m-d' ) <= ZRP_Mkt::local( ZRP_Mkt::now(), 'Y-m-d' );
		if ( 'back' === $p['state'] ) {
			return null;
		}
		$where = implode( ', ', array_filter( array( $it['where'], self::readable( $it['city'] ) ) ) );
		if ( $it['incomplete'] ) {
			/* translators: %s: a test log's name */
			$s = array( 'mkt_finish', sprintf( __( 'Finish logging %s', 'zorderz' ), $it['title'] ), $it['missing_what'], 'photo', self::words( 'test_photo' ), $p['created_at'] );
		} elseif ( 'trailer' === $it['kind'] && $due && ZRP_Mkt::now() >= $due ) {
			/* translators: %s: a day and time */
			$by = sprintf( __( 'due %s', 'zorderz' ), $it['due'] );
			/* translators: %s: a trailer's name */
			$s = array( 'trailer_move', sprintf( __( 'Move %s', 'zorderz' ), $it['title'] ), implode( ' · ', array_filter( array( $where, $by ) ) ), 'pickup', __( 'Pick up or move it', 'zorderz' ), $p['due_at'] );
		} elseif ( 'signs' === $it['kind'] && $today ) {
			/* translators: %s: a test log's name */
			$s = array( 'signs_pickup', sprintf( __( 'Pick up %s', 'zorderz' ), $it['title'] ), $where, 'pickup', __( 'Start', 'zorderz' ), $p['due_at'] );
		} else {
			return null;
		}
		list( $step, $label, $why, $do, $button, $when ) = $s;
		$when = ZRP_Mkt::ts( $when );
		return array(
			'key'     => 'mkt:' . (int) $p['id'],
			'step'    => $step,
			'kind'    => 'marketing',
			'label'   => ZRP_Mkt::cap( $label, 200 ),
			'why'     => ZRP_Mkt::cap( $why, 200 ),
			'when'    => $when ? ZRP_Mkt::utc( $when ) : '',
			'due_by'  => $when ? ZRP_Mkt::local( $when, 'Y-m-d' ) : '',
			'overdue' => (bool) $it['overdue'],
			'project' => array( 'id' => '', 'code' => ZRP_Mkt::cap( $it['title'], 120 ), 'customer' => '', 'city' => '' ),   // whatever stands under "customer" reaches the account as a customer's code; label and why say it all
			'cut_by'  => '',
			'start'   => array( 'app' => ZRP_Mkt::APP, 'options' => array( 'mkt' => (int) $p['id'], 'do' => $do ), 'label' => $button ),
		);
	}

	/** zdz_marketing_items_pv( $items, $account, { days } ): the account's own test logs for Projects' Marketing side. */
	public static function items_for_account( $items, $uid = 0, $opts = array() ) {
		$items = is_array( $items ) ? $items : array();
		$uid   = (int) $uid;
		if ( $uid <= 0 || ! self::open() || ! self::is_account( $uid ) ) {
			return $items;
		}
		$days = is_array( $opts ) && isset( $opts['days'] ) ? (int) $opts['days'] : ZRP_Mkt::DONE_DAYS;
		return array_merge( $items, self::pv( function () use ( $uid, $days ) {
			return array_map( function ( $p ) use ( $uid ) {
				$it = self::item( $p, $uid, false );
				return array( 'app' => ZRP_Mkt::APP, 'mine' => true, 'city' => self::readable( $it['city'] ) ) + array_diff_key( $it, array( 'color' => 1 ) );
			}, self::rows( $uid, $days ) );
		} ) );
	}

	/**
	 * On the list of the one administrator the account may write to, and nobody else's: every such account's test logs, under
	 * keys of their own and with nothing to press. A log whose account is no longer in Privacy View is nobody's to show.
	 */
	public static function partner_items( $items, $viewer, $days = ZRP_Mkt::DONE_DAYS ) {
		$items  = is_array( $items ) ? $items : array();
		$viewer = (int) $viewer;
		if ( $viewer <= 0 || ! self::open() || self::partner() !== $viewer || self::is_account( $viewer ) ) {
			return $items;
		}
		return array_merge( $items, self::pv( function () use ( $days ) {
			$rows = array_filter( self::rows( 0, $days ), function ( $p ) { return self::is_account( (int) $p['user_id'] ); } );
			return array_values( array_map( function ( $p ) {
				return array( 'key' => self::PARTNER . ':' . (int) $p['id'], 'app' => ZRP_Mkt::APP, 'open' => null, 'next' => null, 'mine' => false ) + array_diff_key( self::item( $p, (int) $p['user_id'], false ), array( 'color' => 1 ) );
			}, $rows ) );
		} ) );
	}

	/* ------------------------------------------------------------------ what it is sent */

	/**
	 * The last check on a reply: NEVER's keys left empty at any depth, WORDS' through the platform's rule for prose. The list of
	 * places stays as the business wrote it: they are its towns, and the account picks one by its name.
	 */
	public static function code_reply( $r, $key = '' ) {
		if ( in_array( $key, self::NEVER, true ) ) {
			return null;
		}
		if ( 'cities' === $key ) {
			return $r;
		}
		if ( ! is_array( $r ) ) {
			return is_string( $r ) && in_array( $key, self::WORDS, true ) ? self::prose( $r ) : $r;
		}
		$out = array();
		foreach ( $r as $k => $v ) {
			$out[ $k ] = self::code_reply( $v, is_string( $k ) ? $k : $key );   // a list's rows are what the list is
		}
		return $out;
	}

	/** A town in another app's list: as it is where the platform will leave it readable, else left out, never "[name]". */
	private static function readable( $town ) { return self::prose( (string) $town ) === (string) $town ? (string) $town : ''; }

	private static function prose( $s ) {
		if ( '' === trim( $s ) ) {
			return $s;
		}
		try {
			return (string) ZDZ_Privacy_View::mask_prose( $s );
		} catch ( \Throwable $e ) {
			return __( '[not shown in Privacy View]', 'zorderz' );
		}
	}

	/* ------------------------------------------------------------------ its page */

	/** The panel and the account's own script. Never the app's: no map, no survey, no routes, no REST address, no name. */
	public static function widget( $uid ) {
		static $done = false;
		if ( ! $done ) {
			$done = true;
			$kit  = wp_script_is( 'zdz-kit-js', 'registered' ) || wp_script_is( 'zdz-kit-js', 'enqueued' ) ? array( 'zdz-kit-js' ) : array();
			wp_enqueue_style( 'zrp-app', ZRP_URL . 'assets/app.css', array(), ZRP_VERSION );
			wp_enqueue_style( 'zrp-mkt', ZRP_URL . 'assets/marketing.css', array( 'zrp-app' ), ZRP_VERSION );
			wp_enqueue_script( 'zrp-mkt', ZRP_URL . 'assets/marketing.js', array(), ZRP_VERSION, true );
			wp_enqueue_script( 'zrp-pv', ZRP_URL . 'assets/pv.js', array_merge( $kit, array( 'zrp-mkt' ) ), ZRP_VERSION, true );
			wp_localize_script( 'zrp-pv', 'ZRP_PV', array( 'ajax' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( self::NONCE ), 'fields' => self::FIELDS ) );
		}
		return '<div class="zrp-app" id="zrp-app" data-zdz-ask="off">'
			. '<div class="zdz-loading" role="status"><span class="zdz-loading-spinner" aria-hidden="true"></span><span class="zdz-loading-label">' . esc_html__( 'Loading your test logs…', 'zorderz' ) . '</span></div>'
			. '<noscript>' . esc_html__( 'The Route Planner needs JavaScript.', 'zorderz' ) . '</noscript></div>';
	}

	/* ------------------------------------------------------------------ Zorderz -> Route Planner */

	/** The switch, saved with the settings form. */
	public static function admin_posted( $s ) {
		if ( isset( $_POST[ self::MODE_OPTION ] ) && current_user_can( 'manage_options' ) && check_admin_referer( 'zrp_save' ) ) {
			update_option( self::MODE_OPTION, 'on' === sanitize_key( wp_unslash( $_POST[ self::MODE_OPTION ] ) ) ? 'on' : 'off' );
		}
		return $s;
	}

	public static function admin_form() {
		$on = self::open();
		?>
		<h2><?php esc_html_e( 'Accounts in Privacy View', 'zorderz' ); ?></h2>
		<p><label for="zrp-pv-mode"><?php esc_html_e( 'The Route Planner is', 'zorderz' ); ?></label>
			<select id="zrp-pv-mode" name="<?php echo esc_attr( self::MODE_OPTION ); ?>">
				<option value="off"<?php echo $on ? '' : ' selected'; ?>><?php esc_html_e( 'closed to them', 'zorderz' ); ?></option>
				<option value="on"<?php echo $on ? ' selected' : ''; ?>><?php esc_html_e( 'open, for test logs only', 'zorderz' ); ?></option>
			</select></p>
		<p class="description"><?php esc_html_e( 'Open: such an account logs made-up trailers and yard signs, kept apart from the team\'s. It never sees or changes a real log, a route, a note or a gate code, and nothing is asked about where its device is. Only the account, and the administrator it may write to, see its test logs.', 'zorderz' ); ?></p>
		<?php
	}
}
