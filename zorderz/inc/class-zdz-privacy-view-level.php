<?php
/**
 * ZDZ_Privacy_View_Level -- the level "Aggregate figures" of an account in Privacy View, and the chat's switch in it.
 *
 * An account in Privacy View sees no figures of the business. An administrator may switch one level on for it. At that
 * level it may ask Charts for totals (groups of a few customers or more: never a name, a row or a list), and its chat
 * answers from those totals alone. The chat's switch, on by default, may be turned off for a while to try a chat
 * feature; turning the level on turns it on again. ZDZ_Privacy_View reads both (level(), chat_aggregate()). This class
 * is the only code that writes them:
 *
 *   set()       the level. Only an administrator signed in as themselves (never View As, a demo, the shared device or an
 *               account in Privacy View), and never for their own account. Turning it on needs Privacy View on.
 *   set_chat()  the chat's switch, by the same rule. Turning it off needs the level; turning it on, the narrow way,
 *               always works.
 *
 * A change is written, read back from the database, logged, and told to every administrator. What is said is what is
 * stored: a write that did not take is reported as not changed, and nobody is told otherwise.
 *
 * Both values live inside Privacy View. However Privacy View is switched for an account (its profile, another plugin,
 * the command line), a level left over goes with it and never comes back with it (follows()). WordPress's user meta
 * functions refuse every other write of either value (guard()): a stray write would widen what the account sees with no
 * line in a log. Removing a value is always allowed (deleting a user must work), and is told when it changed something
 * (dropped()).
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Privacy_View_Level {

	/** The bell notice administrators get when no passkey service is there to tell them. */
	const ALERT = 'privacy_view_level';

	/** The one write being made now: array( key, uid, value, write ), or null. guard() lets exactly this one by. */
	private static $write = null;
	/** Per account, how things stood just before a write of a watched value: array( pv, level, chat ). */
	private static $before = array();
	/** Accounts being deleted now: their values go with them, and nobody is told. */
	private static $leaving = array();
	/** Per account, the sentence for a change the profile screen asked for and did not get. */
	private static $said = array();

	public static function boot() {
		add_filter( 'add_user_metadata', array( __CLASS__, 'guard' ), PHP_INT_MAX, 4 );
		add_filter( 'update_user_metadata', array( __CLASS__, 'guard' ), PHP_INT_MAX, 4 );
		add_filter( 'update_user_metadata_by_mid', array( __CLASS__, 'guard_by_id' ), PHP_INT_MAX, 4 );
		add_action( 'add_user_meta', array( __CLASS__, 'before_add' ), 10, 2 );
		add_action( 'update_user_meta', array( __CLASS__, 'before' ), 10, 3 );
		add_action( 'delete_user_meta', array( __CLASS__, 'before' ), 10, 3 );
		add_action( 'added_user_meta', array( __CLASS__, 'follows' ), 10, 3 );
		add_action( 'updated_user_meta', array( __CLASS__, 'follows' ), 10, 3 );
		add_action( 'deleted_user_meta', array( __CLASS__, 'follows' ), 10, 3 );
		add_action( 'deleted_user_meta', array( __CLASS__, 'dropped' ), 10, 3 );
		add_action( 'delete_user', array( __CLASS__, 'account_goes' ), 10, 1 );
		add_action( 'wpmu_delete_user', array( __CLASS__, 'account_goes' ), 10, 1 );
		add_action( 'deleted_user', array( __CLASS__, 'account_gone' ), 10, 1 );
		add_action( 'user_profile_update_errors', array( __CLASS__, 'profile_errors' ), 10, 3 );
		add_action( 'zdz_register_alert_types', array( __CLASS__, 'alert_type' ) );
	}

	/** Forget what this request noted (tests). */
	public static function forget() {
		self::$write   = null;
		self::$before  = array();
		self::$leaving = array();
		self::$said    = array();
	}

	/* ================================================================== who may */

	/**
	 * May the signed-in person set an account's level or its chat's switch? An administrator, acting as themselves: not
	 * an account in Privacy View, the shared device, View As or Demo Mode.
	 */
	public static function may_set() {
		$actor = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $actor <= 0 || ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) || ZDZ_Privacy_View::is_on( $actor ) ) {
			return false;
		}
		if ( class_exists( 'ZDZ_Passkey' ) && method_exists( 'ZDZ_Passkey', 'may_manage' ) ) {
			return true === ZDZ_Passkey::may_manage( $actor );
		}
		if ( class_exists( 'ZDZ_Signin_Routes' ) && method_exists( 'ZDZ_Signin_Routes', 'acting_ok' ) ) {
			return true === ZDZ_Signin_Routes::acting_ok( $actor );
		}
		return ! ( class_exists( 'ZDZ_User_Roles' ) && method_exists( 'ZDZ_User_Roles', 'is_shared_device' ) && ZDZ_User_Roles::is_shared_device( $actor ) );
	}

	/**
	 * May the signed-in person take the level AWAY without being an administrator acting as themselves? Only where it
	 * means nothing any more (the account's Privacy View is off), and only someone who may switch Privacy View itself.
	 * So a level never outlives Privacy View, whoever unticks it.
	 */
	private static function may_drop( $user_id ) {
		$actor = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		return $actor > 0 && $user_id > 0 && ! ZDZ_Privacy_View::is_on( $user_id ) && function_exists( 'current_user_can' )
			&& current_user_can( 'edit_users' ) && ! ZDZ_Privacy_View::is_on( $actor );
	}

	/* ================================================================== the two writers */

	/**
	 * The level: '' (off) or 'aggregate' (on); anything else changes nothing. Returns one sentence for the
	 * administrator's notice, true to what is stored.
	 */
	public static function set( $user_id, $level ) {
		$user_id = (int) $user_id;
		$actor   = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $user_id <= 0 || $actor === $user_id || ! ( self::may_set() || ( '' === $level && self::may_drop( $user_id ) ) ) ) {
			return __( 'Not changed: only an administrator, signed in as themselves, can change the level, and never for their own account.', 'zorderz' );
		}
		if ( ! is_string( $level ) || ! in_array( $level, array( '', ZDZ_Privacy_View::LEVEL_AGG ), true ) ) {
			return __( 'Not changed: that is not a level.', 'zorderz' );
		}
		$on = ZDZ_Privacy_View::LEVEL_AGG === $level;
		if ( $on && ! ZDZ_Privacy_View::is_on( $user_id ) ) {
			return __( 'Not changed: Aggregate figures needs Privacy View on for the account.', 'zorderz' );
		}
		if ( $on === self::holds( $user_id, ZDZ_Privacy_View::LEVEL_META, ZDZ_Privacy_View::LEVEL_AGG ) ) {
			return __( 'Nothing to change.', 'zorderz' );
		}
		self::put( $user_id, ZDZ_Privacy_View::LEVEL_META, $on ? ZDZ_Privacy_View::LEVEL_AGG : null );
		if ( $on !== self::holds( $user_id, ZDZ_Privacy_View::LEVEL_META, ZDZ_Privacy_View::LEVEL_AGG ) ) {
			self::site_log( $user_id, 'its level could not be saved' );
			return $on
				? __( 'Not changed: the site could not save it. Aggregate figures is still off for this account. Try again.', 'zorderz' )
				: __( 'Not changed: the site could not save it. Aggregate figures is still on for this account. Try again.', 'zorderz' );
		}
		// the level always starts with the chat on totals only: a switch left off from an earlier time is cleared
		$left = $on && ! self::clear_chat( $user_id );
		if ( $left ) {
			self::site_log( $user_id, 'its chat switch was left off and could not be cleared' );
		}
		if ( $on ) {
			$advice = ( $left ? __( 'Its chat switch is still off (it could not be cleared), so its chat is not totals only: turn the switch on in Zorderz → Privacy View.', 'zorderz' ) . ' ' : '' )
				. __( 'If that was not you or someone you know of, open Zorderz → Privacy View now and turn Aggregate figures off.', 'zorderz' );
			self::tell( $user_id, $left ? 'aggregate figures on; the chat switch still off' : 'aggregate figures on', __( 'Aggregate figures was turned on', 'zorderz' ), $advice );
			return __( 'Aggregate figures is on for this account. Charts opens to it only while a passkey is required of it and its session has passed.', 'zorderz' )
				. ( $left ? ' ' . __( 'Its chat switch is still off (it could not be cleared), so its chat is not totals only. Turn the switch on below.', 'zorderz' ) : '' );
		}
		self::tell( $user_id, 'aggregate figures off', __( 'Aggregate figures was turned off', 'zorderz' ), '' );
		return __( 'Aggregate figures is off for this account.', 'zorderz' );
	}

	/**
	 * The chat's switch at that level: true or 'on' (totals only: nothing is stored), false or 'off' (the chat works as in
	 * Privacy View without Charts). Anything else changes nothing. Returns one sentence for the administrator's notice.
	 */
	public static function set_chat( $user_id, $on ) {
		$user_id = (int) $user_id;
		$actor   = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $user_id <= 0 || $actor === $user_id || ! self::may_set() ) {
			return __( 'Not changed: only an administrator, signed in as themselves, can change the chat switch, and never for their own account.', 'zorderz' );
		}
		$on = 'on' === $on ? true : ( 'off' === $on ? false : $on );
		if ( ! is_bool( $on ) ) {
			return __( 'Not changed: that is not a setting of the chat switch.', 'zorderz' );
		}
		if ( ! $on && ZDZ_Privacy_View::LEVEL_AGG !== ZDZ_Privacy_View::level( $user_id ) ) {
			return __( 'Not changed: the chat switch can be turned off only for an account at Aggregate figures.', 'zorderz' );
		}
		if ( ! $on === self::holds( $user_id, ZDZ_Privacy_View::CHAT_META, ZDZ_Privacy_View::CHAT_OFF ) ) {
			return __( 'Nothing to change.', 'zorderz' );
		}
		self::put( $user_id, ZDZ_Privacy_View::CHAT_META, $on ? null : ZDZ_Privacy_View::CHAT_OFF );
		if ( ! $on !== self::holds( $user_id, ZDZ_Privacy_View::CHAT_META, ZDZ_Privacy_View::CHAT_OFF ) ) {
			self::site_log( $user_id, 'its chat switch could not be saved' );
			return $on
				? __( 'Not changed: the site could not save it. The chat switch is still off for this account. Try again.', 'zorderz' )
				: __( 'Not changed: the site could not save it. The chat switch is still on for this account. Try again.', 'zorderz' );
		}
		if ( $on ) {
			self::tell( $user_id, 'chat totals only on', __( 'The chat switch "totals only" was turned on', 'zorderz' ), '' );
			return __( 'The chat is totals only for this account: it answers only with totals from Charts.', 'zorderz' );
		}
		self::tell( $user_id, 'chat totals only off', __( 'The chat switch "totals only" was turned off', 'zorderz' ),
			__( 'If that was not you or someone you know of, open Zorderz → Privacy View now and turn the chat switch back on.', 'zorderz' ) );
		return __( 'The chat is not totals only for this account now: it works as in Privacy View without Charts. Turn the switch back on when you have tried what you wanted to try.', 'zorderz' );
	}

	/** Turning the level on takes away whatever is stored as the chat's switch. True when nothing but an empty value is left. */
	private static function clear_chat( $user_id ) {
		$k = ZDZ_Privacy_View::CHAT_META;
		if ( ! self::anything_left( $user_id, $k ) ) {
			return true;
		}
		self::put( $user_id, $k, null );
		if ( self::anything_left( $user_id, $k ) ) {
			self::put( $user_id, $k, '' );
		}
		return ! self::anything_left( $user_id, $k );
	}

	/** Takes the level away; if it is still there, writes it empty once. True when nothing but an empty value is left. */
	private static function clear_level( $user_id ) {
		$k = ZDZ_Privacy_View::LEVEL_META;
		self::put( $user_id, $k, null );
		if ( self::anything_left( $user_id, $k ) ) {
			self::put( $user_id, $k, '' );
		}
		return ! self::anything_left( $user_id, $k );
	}

	/** One write of a guarded value, the only one guard() lets by: this account, this key, this value (null: remove it). */
	private static function put( $user_id, $key, $value ) {
		self::$write = array( 'key' => $key, 'uid' => (int) $user_id, 'value' => $value, 'write' => null !== $value );
		try {
			if ( null === $value ) {
				delete_user_meta( (int) $user_id, $key );
			} else {
				update_user_meta( (int) $user_id, $key, $value );
			}
		} finally {
			self::$write = null;
		}
	}

	/* ================================================================== what is stored */

	/** Read a person's meta as it is stored now, not this request's copy. */
	private static function fresh( $user_id ) {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( (int) $user_id, 'user_meta' );
		}
	}

	/** Is exactly $value stored under $key? The database's own first row decides where it can be asked (a cache may not forget). */
	private static function holds( $user_id, $key, $value ) {
		self::fresh( $user_id );
		$now = $value === get_user_meta( (int) $user_id, $key, true );
		$db  = self::rows( $user_id, $key );
		return null === $db ? $now : $value === ( $db[0] ?? null );
	}

	/** Is anything but an empty value stored under $key? */
	private static function anything_left( $user_id, $key ) {
		self::fresh( $user_id );
		$full = function ( $v ) { return '' !== $v && null !== $v && false !== $v && array() !== $v; };
		$left = array_filter( (array) get_user_meta( (int) $user_id, $key, false ), $full );
		if ( ! $left ) {
			return false;
		}
		$db = self::rows( $user_id, $key );
		return null === $db ? true : (bool) array_filter( $db, $full );
	}

	/** The rows stored under $key for an account, oldest first, straight from the database; null when it cannot be asked. */
	private static function rows( $user_id, $key ) {
		global $wpdb;
		if ( ! is_object( $wpdb ) || empty( $wpdb->usermeta ) || ! method_exists( $wpdb, 'get_col' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return null;
		}
		$wpdb->last_error = '';
		// the key is compared byte for byte (a collation may count another spelling as the same key)
		$col = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s AND meta_key = CAST(%s AS BINARY) ORDER BY umeta_id ASC", (int) $user_id, (string) $key, (string) $key ) );
		return is_array( $col ) && '' === (string) ( $wpdb->last_error ?? '' ) ? array_values( $col ) : null;
	}

	/** How Privacy View, the level and the chat's switch stand for an account now: a boolean each (exact values only). */
	private static function state( $user_id ) {
		self::fresh( $user_id );
		$pv = get_user_meta( (int) $user_id, ZDZ_Privacy_View::META, true );
		return array(
			'pv'    => is_scalar( $pv ) && '1' === (string) $pv,
			'level' => ZDZ_Privacy_View::LEVEL_AGG === get_user_meta( (int) $user_id, ZDZ_Privacy_View::LEVEL_META, true ),
			'chat'  => ZDZ_Privacy_View::CHAT_OFF === get_user_meta( (int) $user_id, ZDZ_Privacy_View::CHAT_META, true ),
		);
	}

	/** Every account whose $key holds exactly $value (ids). */
	private static function accounts( $key, $value ) {
		$out = array();
		foreach ( function_exists( 'get_users' ) ? (array) get_users( array( 'meta_key' => $key, 'meta_value' => $value, 'fields' => array( 'ID' ) ) ) : array() as $u ) {
			$id = (int) ( is_object( $u ) ? ( $u->ID ?? 0 ) : $u );
			if ( $id > 0 ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/** Is this key $want's, as the database compares keys (any case, spaces at its end)? */
	private static function key_is( $key, $want ) {
		return is_string( $key ) && 0 === strcasecmp( rtrim( $key, ' ' ), $want );
	}

	/**
	 * Before any plugin loads, when nobody can say yet who is signed in: is EVERY Privacy View account these logins name (the
	 * request's sign-in cookies) at the level? "Any" is not enough: a made-up second cookie could name an account that is.
	 * Two questions of the database, with nothing from the request in either; the logins are compared here. No answer, more
	 * accounts than one query reads, no Privacy View account named, or an error: no (this stage can only narrow; the
	 * request is judged again once WordPress says whose it is).
	 */
	public static function every_named( array $logins ) {
		global $wpdb;
		$want = array();
		foreach ( $logins as $l ) {
			$l = strtolower( trim( (string) $l ) );
			if ( '' !== $l ) {
				$want[ $l ] = true;
			}
		}
		if ( ! $want || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return false;
		}
		try {
			$users = $wpdb->users ?? ( ( $wpdb->prefix ?? 'wp_' ) . 'users' );
			$meta  = $wpdb->usermeta ?? ( ( $wpdb->prefix ?? 'wp_' ) . 'usermeta' );
			$named = array( array(), array() );   // the accounts named that are in Privacy View; those whose stored level is this one
			foreach ( array( array( ZDZ_Privacy_View::META, '1' ), array( ZDZ_Privacy_View::LEVEL_META, ZDZ_Privacy_View::LEVEL_AGG ) ) as $i => $q ) {
				$wpdb->last_error = '';
				// compared byte for byte as well (a collation may count another spelling as the same word)
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- WordPress's own two table names; the values are placeholders
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT u.ID AS id, u.user_login AS login FROM {$users} u INNER JOIN {$meta} m ON m.user_id = u.ID WHERE m.meta_key = %s AND m.meta_value = %s AND m.meta_key = CAST(%s AS BINARY) AND m.meta_value = CAST(%s AS BINARY) LIMIT 51", $q[0], $q[1], $q[0], $q[1] ), defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
				if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) || count( $rows ) > 50 ) {
					return false;
				}
				foreach ( $rows as $r ) {
					$id = (int) ( is_array( $r ) ? ( $r['id'] ?? 0 ) : ( $r->id ?? 0 ) );
					$lg = strtolower( trim( (string) ( is_array( $r ) ? ( $r['login'] ?? '' ) : ( $r->login ?? '' ) ) ) );
					if ( $id > 0 && isset( $want[ $lg ] ) ) {
						$named[ $i ][ $id ] = true;
					}
				}
			}
			foreach ( array_keys( $named[0] ) as $id ) {
				if ( ! isset( $named[1][ $id ] ) || ZDZ_Privacy_View::LEVEL_AGG !== ZDZ_Privacy_View::level( $id ) ) {
					return false;
				}
			}
			return array() !== $named[0];
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/* ================================================================== no other writer */

	private static function guarded_key( $key ) {
		return self::key_is( $key, ZDZ_Privacy_View::LEVEL_META ) || self::key_is( $key, ZDZ_Privacy_View::CHAT_META );
	}

	/** add_user_metadata and update_user_metadata, last of all: a write of either value is refused unless it is the one being made now. */
	public static function guard( $check, $object_id = 0, $meta_key = '', $meta_value = null ) {
		if ( ! self::guarded_key( $meta_key ) ) {
			return $check;
		}
		$w = self::$write;
		return is_array( $w ) && $w['write'] && (int) $object_id === $w['uid'] && $w['key'] === $meta_key && is_string( $meta_value ) && $meta_value === $w['value']
			? $check : false;
	}

	/** The same for a row written by its id, which may change the row's key: this class never writes that way. */
	public static function guard_by_id( $check, $meta_id = 0, $meta_value = null, $meta_key = false ) {
		$row = function_exists( 'get_metadata_by_mid' ) ? get_metadata_by_mid( 'user', (int) $meta_id ) : false;
		$old = is_object( $row ) && isset( $row->meta_key ) ? (string) $row->meta_key : '';
		return self::guarded_key( $old ) || self::guarded_key( $meta_key ) ? false : $check;
	}

	/* ================================================================== what follows a change made elsewhere */

	/** add_user_meta passes the account first. */
	public static function before_add( $object_id = 0, $meta_key = '' ) {
		self::before( null, $object_id, $meta_key );
	}

	/**
	 * Before a write or a delete of Privacy View's flag or of either value: how things stood. A delete of every
	 * account's row at once names no account, so every account that holds the value is noted.
	 */
	public static function before( $meta_ids = null, $object_id = 0, $meta_key = '' ) {
		$flag = self::key_is( $meta_key, ZDZ_Privacy_View::META );
		if ( null !== self::$write || ! ( $flag || self::guarded_key( $meta_key ) ) ) {
			return;   // (this class reads back its own writes)
		}
		try {
			if ( (int) $object_id > 0 ) {
				$ids = array( (int) $object_id );
			} else {
				$ids = array_merge( self::accounts( ZDZ_Privacy_View::LEVEL_META, ZDZ_Privacy_View::LEVEL_AGG ), self::accounts( ZDZ_Privacy_View::CHAT_META, ZDZ_Privacy_View::CHAT_OFF ) );
			}
			foreach ( array_unique( $ids ) as $id ) {
				self::$before[ $id ] = self::state( $id );
			}
		} catch ( \Throwable $e ) {
			unset( $e );   // nothing noted: follows() then takes the write as a switch
		}
	}

	/** The accounts a finished write was about, with what was noted for each (taken off the note). */
	private static function noted( $object_id ) {
		$out = array();
		foreach ( (int) $object_id > 0 ? array( (int) $object_id ) : array_keys( self::$before ) as $id ) {
			$id = (int) $id;
			$b  = self::$before[ $id ] ?? null;
			unset( self::$before[ $id ] );
			if ( $id > 0 && ! isset( self::$leaving[ $id ] ) ) {
				$out[ $id ] = $b;
			}
		}
		return $out;
	}

	/**
	 * Privacy View's flag was written. Where it really changed (on to off, or off to on), a level left for the account is
	 * taken away: off, it means nothing and must not be there when Privacy View comes back; on, one left from before
	 * never comes with it. A write that leaves the flag as it was changes nothing. Told only when the level was really
	 * on, and truly: "turned off", or, when it could not be removed, "still on".
	 */
	public static function follows( $meta_ids = null, $object_id = 0, $meta_key = '' ) {
		if ( ! self::key_is( $meta_key, ZDZ_Privacy_View::META ) || null !== self::$write ) {
			return;
		}
		foreach ( self::noted( $object_id ) as $id => $was ) {
			try {
				if ( is_array( $was ) && $was['pv'] === self::state( $id )['pv'] ) {
					continue;
				}
				if ( ! self::anything_left( $id, ZDZ_Privacy_View::LEVEL_META ) ) {
					continue;
				}
				$on   = is_array( $was ) ? $was['level'] : self::state( $id )['level'];
				$gone = self::clear_level( $id );
				if ( ! $gone ) {
					self::site_log( $id, 'a level left with its Privacy View could not be removed' );
				}
				if ( ! $on ) {
					continue;   // it was never on: removed (or tried) without a notice
				}
				if ( $gone ) {
					self::tell( $id, 'aggregate figures off (Privacy View was switched)', __( 'Aggregate figures was turned off, because Privacy View was switched', 'zorderz' ), '', true );
				} else {
					self::tell( $id, 'aggregate figures still on (Privacy View was switched)', __( 'Privacy View was switched, but Aggregate figures is still on', 'zorderz' ),
						__( 'It could not be turned off: open the account\'s profile and save it.', 'zorderz' ), true );
				}
			} catch ( \Throwable $e ) {
				self::site_log( $id, 'its level could not be removed with its Privacy View (' . get_class( $e ) . ')' );
			}
		}
	}

	/** Either value's own row was removed by other code. Allowed; told when it changed something. */
	public static function dropped( $meta_ids = null, $object_id = 0, $meta_key = '' ) {
		if ( null !== self::$write || ! self::guarded_key( $meta_key ) ) {
			return;
		}
		$level = self::key_is( $meta_key, ZDZ_Privacy_View::LEVEL_META );
		foreach ( self::noted( $object_id ) as $id => $was ) {
			if ( ! is_array( $was ) || ! $was[ $level ? 'level' : 'chat' ] ) {
				continue;
			}
			try {
				if ( $level && ! self::anything_left( $id, ZDZ_Privacy_View::LEVEL_META ) ) {
					self::tell( $id, 'aggregate figures off (removed by other code)', __( 'Aggregate figures was turned off: its setting was removed by other code', 'zorderz' ), '', true );
				} elseif ( ! $level && ! self::holds( $id, ZDZ_Privacy_View::CHAT_META, ZDZ_Privacy_View::CHAT_OFF ) ) {
					self::tell( $id, 'chat totals only on (removed by other code)', __( 'The chat switch "totals only" was turned on: its setting was removed by other code', 'zorderz' ), '', true );
				}
			} catch ( \Throwable $e ) {
				self::site_log( $id, 'a value was removed, and telling the administrators failed (' . get_class( $e ) . ')' );
			}
		}
	}

	/** WordPress is deleting this account. */
	public static function account_goes( $user_id = 0 ) {
		if ( (int) $user_id > 0 ) {
			self::$leaving[ (int) $user_id ] = true;
		}
	}

	public static function account_gone( $user_id = 0 ) {
		unset( self::$leaving[ (int) $user_id ] );
	}

	/* ================================================================== the log and the notices */

	private static function site_log( $user_id, $what ) {
		error_log( 'Zorderz Privacy View: account #' . (int) $user_id . ': ' . $what . '.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- fixed words and a number for the site's own log
	}

	/**
	 * Log a change and tell every administrator. $log: plain words for the logs; $event: the notice's sentence; $advice:
	 * its closing sentence ('' for none); $by_site: a change that may have been made with nobody signed in. The passkey
	 * service keeps the account's own event log and sends the notices (an e-mail no notice setting turns off among
	 * them); without it, the audit log and the bell.
	 */
	private static function tell( $user_id, $log, $event, $advice, $by_site = false ) {
		$actor = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		try {
			if ( class_exists( 'ZDZ_Admin_Dashboard' ) && method_exists( 'ZDZ_Admin_Dashboard', 'log_action' ) ) {
				ZDZ_Admin_Dashboard::log_action( $actor, 'privacy_view_level', 'Account #' . (int) $user_id . ': ' . $log );
			}
			if ( class_exists( 'ZDZ_Passkey' ) && method_exists( 'ZDZ_Passkey', 'changed' ) ) {
				ZDZ_Passkey::changed( (int) $user_id, $log, $event, $advice, $by_site );
				return;
			}
		} catch ( \Throwable $e ) {
			self::site_log( $user_id, 'changed (' . $log . '), and telling the administrators failed (' . get_class( $e ) . ')' );
			return;
		}
		if ( ! class_exists( 'ZDZ_Alert_Router' ) || ! method_exists( 'ZDZ_Alert_Router', 'send' ) || ! function_exists( 'get_users' ) ) {
			self::site_log( $user_id, $log . ' (no notice service to tell the administrators)' );
			return;
		}
		$who   = $actor > 0 && function_exists( 'get_userdata' ) ? get_userdata( $actor ) : null;
		$about = function_exists( 'get_userdata' ) ? get_userdata( (int) $user_id ) : null;
		$name  = $about && isset( $about->display_name ) ? (string) $about->display_name : __( 'An account in Privacy View', 'zorderz' );
		$by    = $who && isset( $who->display_name ) ? (string) $who->display_name : __( 'the site', 'zorderz' );
		/* translators: 1: what changed, 2: the account, 3: who changed it, 4: closing advice or nothing */
		$words = trim( sprintf( __( '%1$s for %2$s, by %3$s. %4$s', 'zorderz' ), $event, $name, $by, $advice ) );
		$url   = function_exists( 'admin_url' ) ? admin_url( 'admin.php?page=' . ZDZ_Privacy_View::PAGE ) : '';
		foreach ( (array) get_users( array( 'capability' => 'manage_options', 'fields' => array( 'ID' ) ) ) as $u ) {
			$id = (int) ( is_object( $u ) ? ( $u->ID ?? 0 ) : $u );
			if ( $id <= 0 || $id === (int) $user_id || ZDZ_Privacy_View::is_on( $id ) || ( function_exists( 'user_can' ) && ! user_can( $id, 'manage_options' ) ) ) {
				continue;
			}
			try {
				ZDZ_Alert_Router::send( self::ALERT, $id, $event, $words, array( 'plugin' => 'zorderz', 'source_id' => (int) $user_id, 'sender_id' => $actor, 'url' => $url ) );
			} catch ( \Throwable $e ) {
				self::site_log( $user_id, 'changed (' . $log . '), and one administrator could not be told (' . get_class( $e ) . ')' );
			}
		}
	}

	public static function alert_type( $router ) {
		if ( is_object( $router ) && method_exists( $router, 'register_type' ) ) {
			$router->register_type( self::ALERT, array(
				'label'            => __( 'A Privacy View level changed', 'zorderz' ),
				'description'      => __( 'Aggregate figures, or the chat switch inside it, was changed for an account in Privacy View. Every administrator gets it.', 'zorderz' ),
				'default_channels' => array( 'in_app', 'push' ),
				'source_plugin'    => 'zorderz',
				'category'         => 'system',
			) );
		}
	}

	/* ================================================================== the profile screen */

	/** The level's own tick box, under Privacy View's on an account's profile. */
	public static function profile_row( $user_id ) {
		echo '<p><label><input type="checkbox" name="' . esc_attr( ZDZ_Privacy_View::LEVEL_META ) . '" value="' . esc_attr( ZDZ_Privacy_View::LEVEL_AGG ) . '"'
			. ( ZDZ_Privacy_View::LEVEL_AGG === ZDZ_Privacy_View::level( (int) $user_id ) ? ' checked' : '' ) . '> ';
		echo esc_html__( 'Aggregate figures: this account may ask Charts for totals over groups of customers (counts, revenue, averages). Never a name, a row or a list. It needs Privacy View on, and a passkey required of the account (Zorderz → Privacy View).', 'zorderz' );
		echo '</label></p><p class="description">' . esc_html__( 'Only an administrator, signed in as themselves, can change the level. Unticking Privacy View turns it off too. Every administrator is told when it changes.', 'zorderz' ) . '</p>';
	}

	/** The profile screen was saved: $asked is what the level's box said, once Privacy View's own box has been saved. */
	public static function profile_saved( $user_id, $asked ) {
		$user_id = (int) $user_id;
		$want    = ZDZ_Privacy_View::is_on( $user_id ) && ZDZ_Privacy_View::LEVEL_AGG === $asked;
		$had     = self::holds( $user_id, ZDZ_Privacy_View::LEVEL_META, ZDZ_Privacy_View::LEVEL_AGG );
		$said    = self::set( $user_id, $want ? ZDZ_Privacy_View::LEVEL_AGG : '' );
		if ( $want !== $had && $want !== self::holds( $user_id, ZDZ_Privacy_View::LEVEL_META, ZDZ_Privacy_View::LEVEL_AGG ) ) {
			self::$said[ $user_id ] = $said;   // asked for, and not done: said on the screen (profile_errors())
		}
	}

	/** A change the screen asked for that was refused or could not be saved is one of the screen's own errors. */
	public static function profile_errors( $errors, $update = null, $user = null ) {
		$uid = is_object( $user ) && isset( $user->ID ) ? (int) $user->ID : 0;
		if ( isset( self::$said[ $uid ] ) && is_object( $errors ) && method_exists( $errors, 'add' ) ) {
			$errors->add( ZDZ_Privacy_View::LEVEL_META, esc_html( self::$said[ $uid ] ) );
		}
		unset( self::$said[ $uid ] );
	}

	/* ================================================================== Zorderz -> Privacy View */

	/** A button on the page was pressed: one POST, its own nonce for each account. Returns the sentence to show ('' for none). */
	private static function pressed() {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! function_exists( 'check_admin_referer' ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- only compared with the literal 'POST'
			return '';
		}
		$said = '';
		foreach ( array( 'level', 'chat' ) as $what ) {
			$k = 'zdz_pv_' . $what;
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the account's number picks which nonce is checked on the next line
			$uid = isset( $_POST[ $k . '_uid' ] ) && is_scalar( $_POST[ $k . '_uid' ] ) ? absint( $_POST[ $k . '_uid' ] ) : 0;
			if ( $uid <= 0 || ! isset( $_POST[ $k . '_to' ] ) ) {
				continue;
			}
			check_admin_referer( $k . '_' . $uid );
			$to   = is_string( $_POST[ $k . '_to' ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k . '_to' ] ) ) : '?';   // compared with the exact words the buttons send
			$said = 'level' === $what ? self::set( $uid, $to ) : self::set_chat( $uid, $to );
		}
		return $said;
	}

	private static function button( $what, $uid, $to, $label, $primary ) {
		echo '<form method="post" style="margin:0 0 1em">';
		wp_nonce_field( 'zdz_pv_' . $what . '_' . (int) $uid );
		echo '<input type="hidden" name="' . esc_attr( 'zdz_pv_' . $what . '_uid' ) . '" value="' . (int) $uid . '"><input type="hidden" name="' . esc_attr( 'zdz_pv_' . $what . '_to' ) . '" value="' . esc_attr( $to ) . '">'
			. '<button class="button' . ( $primary ? ' button-primary' : '' ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/** The section "Aggregate figures": what the level gives and never gives, then each account with its buttons. */
	public static function render() {
		$said = self::pressed();
		echo '<h2>' . esc_html__( 'Aggregate figures', 'zorderz' ) . '</h2>';
		echo '<p>' . esc_html__( 'A level inside Privacy View, off until an administrator turns it on for an account. With it on, the account may ask Charts for totals over groups of customers: counts, units, revenue and averages, by area, product or tag, by year or month. Never a name, an address, an invoice or a list, and a group too small to hide a customer is not shown. Everything else about Privacy View stays as it is. It needs a passkey required of the account: until then Charts stays closed to it.', 'zorderz' ) . '</p>';
		echo '<p>' . esc_html__( 'The chat: totals only. On (the default, each time the level is turned on), the chat answers the account only with totals from Charts. Off, the chat works as in Privacy View without Charts, to try a chat feature. Every administrator is told when either changes.', 'zorderz' ) . '</p>';
		if ( '' !== $said ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html( $said ) . '</p></div>';
		}
		$may = self::may_set();
		if ( ! $may ) {
			echo '<p>' . esc_html__( 'Only an administrator signed in as themselves (not View As or Demo Mode) can change it.', 'zorderz' ) . '</p>';
		}
		$shown = 0;
		foreach ( function_exists( 'get_users' ) ? (array) get_users( array( 'meta_key' => ZDZ_Privacy_View::META, 'meta_value' => '1', 'fields' => array( 'ID', 'display_name' ) ) ) : array() as $u ) {
			$uid = is_object( $u ) && isset( $u->ID ) ? (int) $u->ID : 0;
			if ( $uid <= 0 || ! ZDZ_Privacy_View::is_on( $uid ) ) {
				continue;
			}
			$shown++;
			$on  = ZDZ_Privacy_View::LEVEL_AGG === ZDZ_Privacy_View::level( $uid );
			$key = class_exists( 'ZDZ_Passkey' ) && method_exists( 'ZDZ_Passkey', 'required' ) && ZDZ_Passkey::required( $uid );
			echo '<h3>' . esc_html( (string) ( $u->display_name ?? '' ) ) . '</h3><p><strong>' . esc_html( $on ? __( 'Aggregate figures is on.', 'zorderz' ) : __( 'Aggregate figures is off.', 'zorderz' ) ) . '</strong> '
				. esc_html( $key ? __( 'A passkey is required of it.', 'zorderz' ) : __( 'No passkey is required of it, so Charts stays closed to it.', 'zorderz' ) ) . '</p>';
			if ( $may ) {
				self::button( 'level', $uid, $on ? '' : ZDZ_Privacy_View::LEVEL_AGG, $on ? __( 'Turn off Aggregate figures', 'zorderz' ) : __( 'Turn on Aggregate figures', 'zorderz' ), ! $on );
			}
			if ( $on ) {
				$chat = ZDZ_Privacy_View::chat_aggregate( $uid );
				echo '<p><strong>' . esc_html( $chat ? __( 'The chat: totals only.', 'zorderz' ) : __( 'The chat: not totals only.', 'zorderz' ) ) . '</strong> '
					. esc_html( $chat ? __( 'It answers this account only with totals from Charts.', 'zorderz' ) : __( 'It works for this account as in Privacy View without Charts. Turn it back on when you have tried what you wanted to try.', 'zorderz' ) ) . '</p>';
				if ( $may ) {
					self::button( 'chat', $uid, $chat ? 'off' : 'on', $chat ? __( 'Take the chat off totals only', 'zorderz' ) : __( 'Set the chat to totals only', 'zorderz' ), ! $chat );
				}
			}
		}
		if ( ! $shown ) {
			echo '<p>' . esc_html__( 'No account is in Privacy View.', 'zorderz' ) . '</p>';
		}
	}
}
