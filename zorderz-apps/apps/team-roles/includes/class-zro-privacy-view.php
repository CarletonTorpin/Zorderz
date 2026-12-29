<?php
/**
 * ZRO_Privacy_View — Team Roles for an account in Privacy View (the platform's ZDZ_Privacy_View): how many can do what,
 * read only, and nothing that leads to a person; plus vehicles of its own, for testing.
 *
 * An administrator may put an account in Privacy View (an assistant's account, a demonstration, an outside contractor).
 * Team Roles stays closed to it until an administrator opens it (Team Roles in wp-admin: option zro_privacy_view_mode, off
 * by default). Opened, the account has exactly three requests, each by POST with exactly its fields (FIELDS):
 *
 *   zro_pv_grid             the page. Its own row, as it is. Everyone else's marks as COLUMNS: for each ability, item role
 *                           and vehicle, the team's marks as counted this week, shuffled on their own among made-up rows
 *                           ("Person A" …) anew for every reply. Every count is true and no row is a person.
 *                           The vehicles in use, each assigned to "someone", to nobody or to itself, and what it may take.
 *                           Its own test vehicles.
 *   zro_pv_vehicle          add or change one of its own test vehicles ("vehicle": its key, none to add): kind, name, a
 *                           trailer's length, in use or not. No brand, nobody assigned; at most MAX.
 *   zro_pv_vehicle_remove   remove one of them.
 *
 * WHY COLUMNS. A row a person, even under a code that changes with each reply, can be followed by its pattern of marks.
 * A count is a column's total, and shuffling a column keeps its total and breaks every link between columns.
 *   level only     no date, no setter, not even that a note exists: marks set together share a day, and matching days
 *                  would put a person back together;
 *   week's counts  taken at the first look of each week and kept, one set for every such account, as numbers with nobody
 *                  in them: live counts would show, between two looks, exactly what one change was;
 *   MIN_OTHERS     with fewer other people than this, no count is given: it would say who;
 *   own answers    who may take which vehicle, for itself only: the reasons behind anyone else's answer (the admin tier,
 *                  an assignment, a mark) could be solved back to a person's marks;
 *   own keys       every key in a reply is the reply's own (k1, v1 …), because a real key is made from a name or a label.
 *
 * Its test vehicles live in their own option (zro_pv_vehicles, by account), never in the company's list, so no person,
 * page or app of the team ever meets one. Their names always start with the business's mark for a made-up record. The
 * Route Planner asks for them by the filter `zro_pv_vehicles`, for the account alone.
 *
 * Every REST route of the app, every other request of it, its settings page and the chat's roles.who_can stay refused,
 * here as well as at the platform's gate.
 *
 * @package Zorderz\TeamRoles
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRO_Privacy_View {

	/** The only requests of this app the account may make, each with the only fields it may carry besides action and nonce. */
	const FIELDS = array(
		'zro_pv_grid'           => array(),
		'zro_pv_vehicle'        => array( 'vehicle', 'kind', 'name', 'length_ft', 'on' ), // "vehicle", not "key": other code reads "key" as a request starts
		'zro_pv_vehicle_remove' => array( 'vehicle' ),
	);

	/** off | on: whether Team Roles is open (as above) to accounts in Privacy View. */
	const MODE_OPTION = 'zro_privacy_view_mode';

	const NONCE      = 'zro_pv';
	const OPTION     = 'zro_pv_vehicles';      // account => its test vehicles
	const NEXT       = 'zro_pv_vehicles_next'; // account => the last number given: a removed key is never given again
	const COUNTS     = 'zro_pv_counts';        // the week's counts per column, for every such account; nobody in them
	const MAX        = 5;
	const MAX_NAME   = 32;                     // of a test vehicle's name, after the mark
	const MIN_OTHERS = 5;
	const KEY        = 'test_';

	/** Never in a reply to the account, whatever built it: the last check behind the lists of fields below. */
	const NEVER = array( 'note', 'notes', 'email', 'user_email', 'login', 'user_login', 'assigned_to', 'assigned_name', 'display_name', 'updated_by', 'changed_by', 'from_note', 'to_note' );

	private static $booted = false;

	/** This reply's own keys: "k|<real key>" => k1 … (a column), "v|<real key>" => v1 … (a vehicle), "i|<real key>" => i1 … (an item). */
	private static $keys = array();

	/** Hooked as the app's files load, so the platform finds the app's part whenever it asks (its gate runs before any app boots). */
	public static function boot() {
		if ( self::$booted || ! function_exists( 'add_filter' ) ) {
			return;
		}
		self::$booted = true;
		add_filter( 'zdz_privacy_view_allowed_apps', array( __CLASS__, 'allowed_apps' ) );
		add_filter( 'zdz_privacy_view_allowed_ajax', array( __CLASS__, 'allowed_ajax' ) );
		add_filter( 'zdz_privacy_view_ajax_keys', array( __CLASS__, 'ajax_keys' ) );
		add_filter( 'zdz_privacy_view_allowed_rest', array( __CLASS__, 'allowed_rest' ), PHP_INT_MAX );
		add_filter( 'zdz_privacy_view_app_only', array( __CLASS__, 'app_only' ) );
		add_filter( 'zdz_privacy_view_app_phrases', array( __CLASS__, 'app_phrases' ) );
		add_filter( 'zro_pv_vehicles', array( __CLASS__, 'filter_vehicles' ), 10, 2 );
		// admin-ajax.php runs admin_init before it runs the request's own handler
		add_action( 'admin_init', array( __CLASS__, 'guard' ), 0 );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'rest_guard' ), 0, 3 );
		add_action( 'wp_ajax_zro_pv_grid', array( __CLASS__, 'handle' ) );
		add_action( 'wp_ajax_zro_pv_vehicle', array( __CLASS__, 'handle' ) );
		add_action( 'wp_ajax_zro_pv_vehicle_remove', array( __CLASS__, 'handle' ) );
	}

	/* ── the switch, and what the platform is told ────────────────────────────────────────────── */

	/** Has an administrator opened Team Roles to accounts in Privacy View? Anything but exactly "on" is no. */
	public static function open() {
		return function_exists( 'get_option' ) && 'on' === get_option( self::MODE_OPTION, 'off' );
	}

	/** The switch's stored value from the settings form. */
	public static function clean_mode( $v ) {
		return 'on' === $v ? 'on' : 'off';
	}

	public static function allowed_apps( $apps ) {
		$apps = is_array( $apps ) ? $apps : array();
		if ( self::open() && ! in_array( ZRO_APP_ID, $apps, true ) ) {
			$apps[] = ZRO_APP_ID;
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

	/** The account uses this app only inside the app: the chat's verbs that need it stay closed. */
	public static function app_only( $apps ) {
		$apps = is_array( $apps ) ? $apps : array();
		if ( self::open() && ! in_array( ZRO_APP_ID, $apps, true ) ) {
			$apps[] = ZRO_APP_ID;
		}
		return $apps;
	}

	/** The app's own fixed phrases in its replies, so an ordinary word in one is never taken for somebody's name. */
	public static function app_phrases( $phrases ) {
		$phrases = is_array( $phrases ) ? $phrases : array();
		if ( ! self::open() ) {
			return $phrases;
		}
		return array_values( array_unique( array_merge( $phrases, array(
			ZRO_Abilities::groups()['item'],
			ZRO_Abilities::groups()['work'],
			ZRO_Abilities::groups()['site'],
			ZRO_Vehicles::general_new_label(),
			__( 'Not marked for this vehicle.', 'zorderz' ),
			self::words( 'gone' ),
			self::words( 'stale' ),
			/* translators: %d: how many test vehicles an account may have */
			__( 'You have %d test vehicles. Remove one to add another.', 'zorderz' ),
		) ) ) );
	}

	private static function words( $which ) {
		$w = array(
			'refused' => __( 'Not available in Privacy View.', 'zorderz' ),
			'account' => __( 'Only for an account in Privacy View.', 'zorderz' ),
			'stale'   => __( 'The page is out of date. Reload it.', 'zorderz' ),
			'gone'    => __( 'That test vehicle is not there.', 'zorderz' ),
			'failed'  => __( 'That did not go through. Try again.', 'zorderz' ),
		);
		return $w[ $which ];
	}

	/* ── who, and the lock ────────────────────────────────────────────────────────────────────── */

	/** Is this (the signed-in user by default) an account in Privacy View? Yes when the check itself fails. */
	public static function is_account( $uid = null ) {
		return zro_is_privacy_view( null === $uid ? (int) get_current_user_id() : (int) $uid );
	}

	/**
	 * May the account open its card? An administrator opened Team Roles and the platform lists the app for it; never the
	 * shared device. Only the card asks this: to the app itself the account is never a user (zro_user_can_use()).
	 */
	public static function may_open( $uid ) {
		$uid = (int) $uid;
		if ( ! self::open() || ! self::is_account( $uid ) || zro_is_kiosk( $uid ) || ! class_exists( 'ZDZ_Plugin_API' ) || ! method_exists( 'ZDZ_Plugin_API', 'user_can_access_app' ) ) {
			return false;
		}
		try {
			return (bool) ZDZ_Plugin_API::user_can_access_app( $uid, ZRO_APP_ID );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	private static function our_route( $route ) {
		return 0 === stripos( ltrim( (string) $route, '/' ), trim( ZRO_REST::ns(), '/' ) . ZRO_REST::BASE ); // WordPress matches a route in any case
	}

	/**
	 * Why this request of the account is refused, or '' to let it by: only the three, while the app is open to it, by POST,
	 * each with only its own fields and no file.
	 *
	 * @param string   $action the request
	 * @param string   $method GET, POST …
	 * @param string[] $fields every field it carries, in the address and the body
	 * @param bool     $files  does it carry a file?
	 */
	public static function why_not( $action, $method, array $fields, $files = false ) {
		$action = (string) $action;
		if ( ! self::open() || ! isset( self::FIELDS[ $action ] ) ) {
			return 'action';
		}
		if ( 'POST' !== strtoupper( (string) $method ) || $files || array_diff( array_map( 'strval', $fields ), array( 'action', 'nonce' ), self::FIELDS[ $action ] ) ) {
			return 'field';
		}
		return '';
	}

	/**
	 * admin_init, first of all: for the account, every request of this app but its three ends here, and its settings page is
	 * closed. The platform's gate has refused them already; this holds if that list is ever widened.
	 */
	public static function guard() {
		if ( ! self::is_account() ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- read only to refuse the request, never to act on it
		if ( ( defined( 'DOING_AJAX' ) && DOING_AJAX ) || ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) ) {
			$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? strtolower( sanitize_text_field( wp_unslash( $_REQUEST['action'] ) ) ) : '';
			$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
			if ( 0 === strpos( $action, 'zro' ) && '' !== self::why_not( $action, $method, array_merge( array_keys( $_GET ), array_keys( $_POST ) ), ! empty( $_FILES ) ) ) {
				wp_send_json_error( array( 'code' => 'zdz_privacy_view', 'message' => self::words( 'refused' ) ), 403 );
			}
			return;
		}
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? strtolower( sanitize_text_field( wp_unslash( $_GET['page'] ) ) ) : '';
		// phpcs:enable
		if ( 0 === strpos( $page, 'zro' ) ) {
			wp_die( esc_html( self::words( 'refused' ) ), '', array( 'response' => 403 ) );
		}
	}

	/** rest_pre_dispatch: every REST route of this app is refused to the account. */
	public static function rest_guard( $result, $server = null, $request = null ) {
		$route = is_object( $request ) && method_exists( $request, 'get_route' ) ? (string) $request->get_route() : '';
		if ( self::our_route( $route ) && self::is_account() ) {
			return new WP_Error( 'zdz_privacy_view', self::words( 'refused' ), array( 'status' => 403 ) );
		}
		return $result;
	}

	/** The three requests' one handler. */
	public static function handle() {
		$action = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- which of the three this is; the nonce is checked before anything is read or done
		if ( ! self::open() || ! isset( self::FIELDS[ $action ] ) || ! self::is_account() ) {
			wp_send_json_error( array( 'code' => 'not_account', 'message' => self::words( 'account' ) ), 403 );
		}
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'code' => 'nonce', 'message' => self::words( 'stale' ) ), 403 );
		}
		if ( function_exists( 'nocache_headers' ) ) {
			nocache_headers();
		}
		$in = array();
		foreach ( self::FIELDS[ $action ] as $f ) {
			if ( isset( $_POST[ $f ] ) && is_scalar( $_POST[ $f ] ) ) {
				$in[ $f ] = sanitize_text_field( wp_unslash( (string) $_POST[ $f ] ) );
			}
		}
		try {
			$r = self::answer( $action, $in, (int) get_current_user_id() );
		} catch ( \Throwable $e ) {
			$r = new WP_Error( 'failed', self::words( 'failed' ), array( 'status' => 500 ) );
		}
		if ( is_wp_error( $r ) ) {
			$d = $r->get_error_data();
			wp_send_json_error( array( 'code' => $r->get_error_code(), 'message' => $r->get_error_message() ), is_array( $d ) && isset( $d['status'] ) ? (int) $d['status'] : 400 );
		}
		wp_send_json_success( self::code_reply( $r ) );
	}

	/** One request answered, for an account Team Roles is open to; anyone else: 403. */
	public static function answer( $action, array $in, $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 || ! self::open() || ! self::is_account( $uid ) ) {
			return new WP_Error( 'not_account', self::words( 'account' ), array( 'status' => 403 ) );
		}
		switch ( $action ) {
			case 'zro_pv_grid':
				return self::grid_for( $uid );
			case 'zro_pv_vehicle':
				return self::save_vehicle( $in, $uid );
			case 'zro_pv_vehicle_remove':
				return self::remove_vehicle( $in, $uid );
		}
		return new WP_Error( 'zdz_privacy_view', self::words( 'refused' ), array( 'status' => 403 ) );
	}

	/* ── coding ───────────────────────────────────────────────────────────────────────────────── */

	/** Text the team wrote (the name of an ability or a vehicle): the platform's rule for prose. Where that fails, nothing of it. */
	public static function prose( $s ) {
		$s = (string) $s;
		if ( '' === trim( $s ) ) {
			return $s;
		}
		try {
			return (string) ZDZ_Privacy_View::mask_prose( $s );
		} catch ( \Throwable $e ) {
			return __( '[not shown in Privacy View]', 'zorderz' );
		}
	}

	/** The last check: whatever built the reply, these keys leave empty at any depth (NEVER). */
	public static function code_reply( $r ) {
		if ( ! is_array( $r ) ) {
			return $r;
		}
		$out = array();
		foreach ( $r as $k => $v ) {
			if ( is_string( $k ) && in_array( $k, self::NEVER, true ) ) {
				$out[ $k ] = is_array( $v ) ? array() : '';
			} elseif ( is_object( $v ) ) {
				$out[ $k ] = (object) self::code_reply( (array) $v );
			} else {
				$out[ $k ] = self::code_reply( $v );
			}
		}
		return $out;
	}

	/** This reply's key for a real one, the same everywhere in the reply. $kind: k (a column), v (a vehicle), i (an item). */
	private static function ck( $real, $kind = 'k' ) {
		$id = $kind . '|' . (string) $real;
		if ( ! isset( self::$keys[ $id ] ) ) {
			$n = 1;
			foreach ( array_keys( self::$keys ) as $was ) {
				$n += 0 === strpos( $was, $kind . '|' ) ? 1 : 0;
			}
			self::$keys[ $id ] = $kind . $n;
		}
		return self::$keys[ $id ];
	}

	/** A fair shuffle for this reply alone (random_int: nothing to predict, nothing kept). */
	private static function shuffled( array $a ) {
		$a = array_values( $a );
		for ( $i = count( $a ) - 1; $i > 0; $i-- ) {
			$j       = random_int( 0, $i );
			$t       = $a[ $i ];
			$a[ $i ] = $a[ $j ];
			$a[ $j ] = $t;
		}
		return $a;
	}

	/** A made-up row's name: Person A, Person B … It stands for nobody, so it is never a team member's code. */
	private static function row_name( $i ) {
		/* translators: %s: a letter or a number */
		return sprintf( __( 'Person %s', 'zorderz' ), $i < 26 ? chr( 65 + $i ) : (string) ( $i + 1 ) );
	}

	/* ── the page, read only ──────────────────────────────────────────────────────────────────── */

	/**
	 * The week's counts: { week, as_of, n, cols: real key => { level => how many } }. Taken from $others' marks at the first
	 * look of each week (site time) and kept for every account in Privacy View. A change shows with the next week's.
	 */
	private static function counts( array $others, array $ans ) {
		$today = function_exists( 'current_time' ) ? (string) current_time( 'Y-m-d' ) : gmdate( 'Y-m-d' );
		$week  = gmdate( 'o-\WW', (int) strtotime( $today . ' 12:00:00 UTC' ) );
		$snap  = get_option( self::COUNTS, null );
		if ( is_array( $snap ) && ( $snap['week'] ?? '' ) === $week && isset( $snap['n'], $snap['as_of'], $snap['cols'] ) && is_array( $snap['cols'] ) ) {
			return $snap;
		}
		$cols = array();
		if ( count( $others ) >= self::MIN_OTHERS ) {
			foreach ( $others as $pid ) {
				foreach ( $ans[ $pid ] ?? array() as $k => $a ) {
					$lv                         = (string) $a['level'];
					$cols[ (string) $k ][ $lv ] = ( $cols[ (string) $k ][ $lv ] ?? 0 ) + 1;
				}
			}
		}
		$snap = array( 'week' => $week, 'as_of' => $today, 'n' => count( $others ), 'cols' => $cols );
		update_option( self::COUNTS, $snap, false );
		return $snap;
	}

	/** The page for the account: see the head of this file. */
	public static function grid_for( $uid ) {
		self::$keys = array();
		$uid        = (int) $uid;
		$me_on      = false;
		$others     = array();
		foreach ( zro_team() as $p ) {
			if ( (int) $p['id'] === $uid ) {
				$me_on = true;
			} elseif ( ! self::is_account( (int) $p['id'] ) ) { // another such account is not one of "the others"
				$others[] = (int) $p['id'];
			}
		}
		// The columns, in the page's order. The reply's keys follow it, never the order anyone's marks are read in.
		$columns   = array();
		$abilities = array();
		foreach ( ZRO_Abilities::export( false ) as $a ) {
			if ( ! empty( $a['merged'] ) ) {
				continue; // answered from the items now: no column of its own
			}
			$row = array(
				'label'       => self::prose( $a['label'] ),
				'group'       => $a['group'],
				'group_label' => $a['group_label'],
				'type_label'  => self::prose( $a['type_label'] ),
				'retired'     => false,
			);
			if ( 'item' === $a['group'] ) {
				$row['key']   = self::ck( $a['key'], 'i' );
				$row['addon'] = (bool) $a['addon'];
				$row['roles'] = array();
				foreach ( (array) ( $a['roles'] ?? array() ) as $r ) {
					$columns[ (string) $r['key'] ] = true;
					$row['roles'][]                = array( 'role' => $r['role'], 'label' => $r['label'], 'key' => self::ck( $r['key'] ) );
				}
			} else {
				$columns[ (string) $a['key'] ] = true;
				$row['key']                    = self::ck( $a['key'] );
			}
			$abilities[] = $row;
		}
		foreach ( array_keys( ZRO_Vehicles::all( true ) ) as $k ) {
			$cell             = ZRO_Vehicles::cell( $k );
			$columns[ $cell ] = true;
			self::ck( $cell );
		}
		$ans  = ZRO_DB::answers_for( array_merge( $me_on ? array( $uid ) : array(), $others ) );
		$rows = array();
		if ( $me_on ) {
			$cells = array();
			foreach ( array_keys( $columns ) as $k ) {
				$a = $ans[ $uid ][ $k ] ?? null;
				if ( ! $a ) {
					continue;
				}
				$by                      = (int) $a['updated_by'];
				$cells[ self::ck( $k ) ] = array(
					'level' => $a['level'],
					'since' => $a['since'],
					'note'  => '',                       // free text, its own row's too
					'held'  => '' !== trim( $a['note'] ),
					'by'    => $by <= 0 ? '' : ( $by === $uid ? __( 'You', 'zorderz' ) : __( 'the team', 'zorderz' ) ),
					'at'    => substr( $a['updated_at'], 0, 10 ),
				);
			}
			$rows[] = self::person_row( 1, __( 'You', 'zorderz' ), true, $cells );
		}
		$snap = self::counts( $others, $ans );
		$n    = max( 0, (int) $snap['n'] );
		$made = array_fill( 0, $n, array() );
		foreach ( array_keys( $columns ) as $k ) {
			$full = array();
			foreach ( is_array( $snap['cols'][ $k ] ?? null ) ? $snap['cols'][ $k ] : array() as $level => $c ) {
				for ( $i = 0; $i < (int) $c && count( $full ) < $n; $i++ ) {
					$full[] = (string) $level;
				}
			}
			if ( ! $full ) {
				continue;
			}
			foreach ( self::shuffled( array_pad( $full, $n, '' ) ) as $i => $level ) {
				if ( '' !== $level ) {
					$made[ $i ][ self::ck( $k ) ] = array( 'level' => $level, 'since' => '', 'note' => '', 'held' => false, 'by' => '', 'at' => '' );
				}
			}
		}
		$first = count( $rows ) + 1;
		foreach ( $made as $i => $cells ) {
			$rows[] = self::person_row( $first + $i, self::row_name( $i ), false, $cells );
		}
		return array(
			'pv'            => 1,
			'mixed'         => 1,
			'few'           => $n > 0 && $n < self::MIN_OTHERS,
			'as_of'         => (string) $snap['as_of'],
			'abilities'     => $abilities,
			'groups'        => array(),
			'types'         => array(),
			'roles'         => array(),
			'people'        => $rows,
			'canEdit'       => false,
			'scope'         => 'everyone',
			'migration'     => null,
			'vehicles'      => self::vehicles_for( $uid, $me_on ),
			'test_vehicles' => self::public_vehicles( $uid ),
			'test_max'      => self::MAX,
			'test_mark'     => self::mark(),
		);
	}

	/** A row under this reply's own number: no user id, no initials, no colour. */
	private static function person_row( $n, $name, $me, array $cells ) {
		return array( 'id' => $n, 'name' => $name, 'initials' => '', 'color' => '', 'ink' => '', 'me' => $me, 'cells' => (object) $cells );
	}

	/** The company's vehicles in use, read only, under this reply's keys, and what the account may take itself. */
	private static function vehicles_for( $uid, $me_on ) {
		$list = array();
		$real = array();
		foreach ( ZRO_Vehicles::all( true ) as $k => $v ) {
			$vk          = self::ck( $k, 'v' );
			$real[ $vk ] = (string) $k;
			$list[]      = array(
				'key'        => $vk,
				'cell'       => self::ck( ZRO_Vehicles::cell( $k ) ),
				'kind'       => $v['kind'],
				'kind_label' => ZRO_Vehicles::kind_label( $v['kind'] ),
				'name'       => self::prose( $v['name'] ),
				'brand'      => self::prose( $v['brand'] ),
				'length_ft'  => $v['length_ft'],
				'length'     => ZRO_Vehicles::length_words( $v['length_ft'] ),
				'on'         => true,
				'assigned'   => $v['assigned_to'] ? ( $v['assigned_to'] === (int) $uid ? 'yours' : 'someone' ) : '',
			);
		}
		$may = array();
		if ( $me_on ) {
			foreach ( $real as $vk => $k ) {
				$r             = ZRO_Vehicles::may_take( $uid, $k, $uid );
				$may[1][ $vk ] = array( 'can' => (bool) $r['can'], 'why' => self::prose( $r['why'] ) );
			}
		}
		return array(
			'list'    => $list,
			'kinds'   => ZRO_Vehicles::kinds(),
			'may'     => (object) $may,
			'general' => array( 'key' => '', 'label' => self::prose( ZRO_Vehicles::general_label() ), 'add' => '' ),
		);
	}

	/* ── its own test vehicles ────────────────────────────────────────────────────────────────── */

	/** The business's mark for a made-up record (the platform's; Estimates' where the platform names none). */
	public static function mark() {
		$m = '';
		if ( class_exists( 'ZDZ_Privacy_View' ) && method_exists( 'ZDZ_Privacy_View', 'test_mark' ) ) {
			$m = (string) ZDZ_Privacy_View::test_mark();
		} elseif ( class_exists( 'ZEST_Terms_Note' ) && method_exists( 'ZEST_Terms_Note', 'test_mark' ) ) {
			$m = (string) ZEST_Terms_Note::test_mark();
		}
		$m = ZRO_DB::plain( $m, 40 );
		return '' !== $m ? $m : 'Test Customer';
	}

	/** What the account typed for a name, without the mark (it is put in front again when the name is read). */
	private static function bare( $name ) {
		$words = array_map( function ( $w ) { return preg_quote( $w, '/' ); }, preg_split( '/\s+/u', self::mark(), -1, PREG_SPLIT_NO_EMPTY ) );
		$n     = ZRO_DB::plain( $name, 80 );
		$n     = (string) preg_replace( '/\A(?:' . implode( '\s*', $words ) . '(?![\p{L}\p{N}])\s*)+/iu', '', $n );
		return ZRO_DB::plain( $n, self::MAX_NAME );
	}

	/** A test vehicle's name as anyone reads it: always the whole mark first, whatever was typed. */
	private static function marked( $bare, $kind ) {
		return self::mark() . ' ' . ( '' !== $bare ? $bare : strtolower( ZRO_Vehicles::kind_label( $kind ) ) );
	}

	private static function store() {
		$raw = get_option( self::OPTION, array() );
		return is_array( $raw ) ? $raw : array();
	}

	private static function clean( array $r ) {
		$key = is_scalar( $r['key'] ?? null ) ? (string) $r['key'] : '';
		if ( ! preg_match( '/\A' . self::KEY . '\d{1,6}\z/', $key ) ) {
			return null;
		}
		$kind = is_scalar( $r['kind'] ?? null ) && isset( ZRO_Vehicles::kinds()[ (string) $r['kind'] ] ) ? (string) $r['kind'] : 'trailer';
		$bare = self::bare( is_scalar( $r['name'] ?? null ) ? (string) $r['name'] : '' );
		return array(
			'key'        => $key,
			'kind'       => $kind,
			'kind_label' => ZRO_Vehicles::kind_label( $kind ),
			'name'       => self::marked( $bare, $kind ),
			'length_ft'  => ZRO_Vehicles::length_of( $kind, $r['length_ft'] ?? 0 ),
			'on'         => ! array_key_exists( 'on', $r ) || ! empty( $r['on'] ),
			'test'       => true,
		);
	}

	/** One account's test vehicles, cleaned, never more than MAX. */
	public static function test_vehicles( $uid ) {
		$out = array();
		$all = self::store();
		foreach ( is_array( $all[ (int) $uid ] ?? null ) ? $all[ (int) $uid ] : array() as $r ) {
			$c = is_array( $r ) ? self::clean( $r ) : null;
			if ( $c && ! isset( $out[ $c['key'] ] ) && count( $out ) < self::MAX ) {
				$out[ $c['key'] ] = $c;
			}
		}
		return array_values( $out );
	}

	/** zro_pv_vehicles( null, $user_id ): the account's own test vehicles, for the Route Planner; for anyone else, none. */
	public static function filter_vehicles( $prior = null, $uid = 0 ) {
		$uid = is_numeric( $uid ) ? (int) $uid : 0;
		return self::open() && $uid > 0 && self::is_account( $uid ) ? self::test_vehicles( $uid ) : array();
	}

	/**
	 * As the account's page gets them: under "t" and the number. A key holding a word could come back from the platform's
	 * masking with that word coded, and a change or removal would then name a vehicle that is not there.
	 */
	private static function public_vehicles( $uid ) {
		return array_map( function ( $v ) {
			$v['key']    = 't' . substr( $v['key'], strlen( self::KEY ) );
			$v['bare']   = self::bare( $v['name'] );
			$v['length'] = ZRO_Vehicles::length_words( $v['length_ft'] );
			return $v;
		}, self::test_vehicles( $uid ) );
	}

	/** "t3" -> the stored key; anything else, even a line end after the number: ''. */
	private static function real_key( $k ) {
		return preg_match( '/\At(\d{1,6})\z/', (string) $k, $m ) ? self::KEY . $m[1] : '';
	}

	private static function gone() {
		return new WP_Error( 'not_found', self::words( 'gone' ), array( 'status' => 404 ) );
	}

	private static function keep( $uid, array $list ) {
		$all               = self::store();
		$all[ (int) $uid ] = array_map( function ( $v ) {
			return array( 'key' => $v['key'], 'kind' => $v['kind'], 'name' => self::bare( $v['name'] ), 'length_ft' => $v['length_ft'], 'on' => $v['on'] );
		}, array_values( $list ) );
		update_option( self::OPTION, $all, false );
	}

	/** Add one of its own test vehicles, or change it. */
	private static function save_vehicle( array $in, $uid ) {
		$list = self::test_vehicles( $uid );
		$sent = array_intersect_key( $in, array_flip( array( 'kind', 'name', 'length_ft' ) ) );
		if ( isset( $in['on'] ) ) {
			$sent['on'] = in_array( strtolower( trim( (string) $in['on'] ) ), array( '1', 'true', 'yes', 'on' ), true );
		}
		if ( '' === (string) ( $in['vehicle'] ?? '' ) ) {
			if ( count( $list ) >= self::MAX ) {
				/* translators: %d: how many test vehicles an account may have */
				return new WP_Error( 'full', sprintf( __( 'You have %d test vehicles. Remove one to add another.', 'zorderz' ), self::MAX ), array( 'status' => 409 ) );
			}
			$next         = get_option( self::NEXT, array() );
			$next         = is_array( $next ) ? $next : array();
			$n            = 1 + max( (int) ( $next[ $uid ] ?? 0 ), 0, ...array_map( function ( $v ) { return (int) substr( $v['key'], strlen( self::KEY ) ); }, $list ) );
			$next[ $uid ] = $n;
			update_option( self::NEXT, $next, false );
			$row = self::clean( array( 'key' => self::KEY . $n ) + $sent + array( 'kind' => 'trailer' ) );
			if ( ! $row ) {
				return new WP_Error( 'failed', self::words( 'failed' ), array( 'status' => 500 ) );
			}
			$list[] = $row;
			/* translators: %s: name of a vehicle */
			$msg = sprintf( __( 'Added "%s".', 'zorderz' ), $row['name'] );
		} else {
			$at = array_search( self::real_key( $in['vehicle'] ), array_column( $list, 'key' ), true );
			if ( false === $at ) {
				return self::gone();
			}
			$list[ $at ] = self::clean( array_merge( $list[ $at ], $sent ) );
			/* translators: %s: name of a vehicle */
			$msg = sprintf( __( 'Saved "%s".', 'zorderz' ), $list[ $at ]['name'] );
		}
		self::keep( $uid, $list );
		return array( 'test_vehicles' => self::public_vehicles( $uid ), 'message' => $msg );
	}

	/** Remove one of its own test vehicles. */
	private static function remove_vehicle( array $in, $uid ) {
		$key  = self::real_key( $in['vehicle'] ?? '' );
		$list = self::test_vehicles( $uid );
		$left = array_filter( $list, function ( $v ) use ( $key ) { return $v['key'] !== $key; } );
		if ( count( $left ) === count( $list ) ) {
			return self::gone();
		}
		self::keep( $uid, $left );
		return array( 'test_vehicles' => self::public_vehicles( $uid ), 'message' => __( 'Removed.', 'zorderz' ) );
	}
}
