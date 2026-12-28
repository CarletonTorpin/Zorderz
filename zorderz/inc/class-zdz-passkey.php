<?php
/**
 * ZDZ_Passkey -- a passkey as the second step of a Privacy View account's sign-in.
 *
 * A sign-in link or code proves that someone can read a mailbox. An account in Privacy View (ZDZ_Privacy_View) may be
 * one that a program drives, an assistant's for example, and then whatever reads that mailbox could sign in as it. So
 * an administrator can require a passkey for such an account: after the link or code, each new sign-in is HELD on one
 * page until a passkey confirms it, and that takes a person at the computer (its fingerprint, face or password check).
 * Nothing is held until an administrator turns this on for an account, and no other account is ever asked for one.
 *
 *  1. THE HOLD. For an account in Privacy View with "Require a passkey" on (user meta zdz_pk_required), a sign-in
 *     session has passed only when ITS OWN row in WordPress's session store (WP_Session_Tokens, the row the sign-in
 *     cookie's token names) says "done", in the current round (EPOCH), with a passkey the account still has. Every
 *     other row is held: one made before the switch was turned on, every new sign-in by whatever route, a row that
 *     cannot be read. A held session may open one page (the home address, "Waiting for the passkey"), send its two
 *     requests (AJAX: ask for a challenge, send the answer) and use wp-login.php to sign out. ZDZ_Privacy_View asks
 *     held() at each stage of its gate and refuses everything else; it hands the page and the two requests to serve(),
 *     which answers them before any plugin's init. EVERY sign-in cookie on the request that names the account must
 *     belong to a session that passed: one held cookie holds the request.
 *  2. THE PASS. The page asks the browser for the passkey (navigator.credentials.get, user verification required). That
 *     prompt belongs to the computer's operating system, not to the page, so nothing driving the page can answer it.
 *     The answer passes only if: the challenge is the one this session was given, unused, under two minutes old; the
 *     origin is exactly https:// and this site's own host, not from inside another site's frame; the site id's hash is
 *     this site's; the passkey is one of this account's; the user handle, when sent, is this account's; "user verified"
 *     is set, not only "user present"; the signature checks against the stored public key; and the counter went up
 *     where the passkey keeps one (a passkey that syncs reports 0). Then this session's row says "done". Five failed
 *     answers within 15 minutes hold that one session until it signs in again. Nothing locks the account: a lock that a
 *     stranger can set off would keep its owner out.
 *  3. ADDING AND REMOVING. Only an administrator, signed in as themselves (never an account in Privacy View, the shared
 *     device, View As or Demo Mode), on Zorderz -> Privacy View, IN THEIR OWN BROWSER. The account's held page has no
 *     request that adds a passkey, because it asks for no attestation: the site cannot tell a key kept by the computer
 *     from one a script made, so whatever drives the page that adds a key could add its own. For the same reason the
 *     section asks for a browser that nothing else controls, and every administrator is told of every passkey added or
 *     removed, every switch and every new hold, by an email that no notice setting turns off (tell()). Removing a
 *     passkey, turning the switch on, or "Hold every sign-in again" starts a new round: every session must pass again.
 *  4. CHARTS. Charts asks whether a person's sign-in has a second factor (zdz_charts_user_has_2fa). For an account in
 *     Privacy View the answer is yes only when its passkey is required and the session asking has passed; in a request
 *     that carries no session of the account (a background turn), when it has a passed session now. For everyone else
 *     the answer is left as it was.
 *
 * Kept: a passkey's public key, id and counter, when it was added and last used, and who added it. None of that is
 * secret. The account's events (LOG) say who, what, when, and from which address and browser: never a key, a challenge,
 * a signature, a cookie or a page token. None of it travels in a Company Data export: a passkey works only at the
 * address it was made for.
 *
 * The answers are checked with lbuchs/WebAuthn (inc/vendor/webauthn/, see its README), each file held to its SHA-256
 * (LIB_SUMS) before it is loaded. If it cannot be trusted nothing passes, and the page says so.
 *
 * ZDZ_Privacy_View loads this file by itself when it judges a request before any plugin has loaded, so nothing here may
 * run at load time or lean on another Zorderz class without asking whether it is there.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Passkey {

	const VERSION = '1.0.0';

	const REQUIRED = 'zdz_pk_required';   // user meta '1': this account's sign-ins wait for a passkey
	const CREDS    = 'zdz_pk_creds';      // user meta: its passkeys, by fingerprint
	const EPOCH    = 'zdz_pk_epoch';      // user meta: the round; a session that passed in an earlier round is held again
	const HANDLE   = 'zdz_pk_handle';     // user meta: the random user handle its passkeys carry (never the user id)
	const LOG      = 'zdz_pk_log';        // user meta: the account's passkey events (who, what, when, from where)
	const S        = 'zdz_pk';            // the key in a session's row
	const ADMIN_S  = 'zdz_pk_admin';      // the key in an ADMINISTRATOR's session row: the challenge for adding a passkey

	/** A held session's two requests. ZDZ_Privacy_View::PK_AJAX lets the same two by, each with its own fields. */
	const AJAX  = array( 'zdz_pk_options', 'zdz_pk_verify' );
	const NONCE = 'zdz_pk';               // the held page's token is made for this action
	const ALERT = 'passkey_change';       // the notice type (alert_type())

	const CHALLENGE_TTL = 120;     // a challenge is good for two minutes, once
	const WAIT_MS       = 90000;   // the browser gives up before the challenge runs out
	const FAILS         = 5;       // failed answers ...
	const FAIL_SPAN     = 900;     // ... within 15 minutes hold the session until it signs in again
	const ASKS          = 30;      // challenges one session may ask for within FAIL_SPAN
	const MAX_CREDS     = 5;       // passkeys one account may have
	const LOG_KEEP      = 50;      // events kept: passes, adds, removes, the switch, holds
	const LOG_FAILS     = 10;      // failed answers, kept beside them so that they can never push the rest out
	const NOTE_WHAT     = 'failed: page out of date';   // the start of the note on a refused page token
	const NOTE_EVERY    = 60;      // seconds between two such notes for one account
	const NOTE_KEEP     = 3;       // notes, kept beside the failed answers and never instead of them
	const LOCK_STALE    = 10;      // seconds: an options-row lock older than this was left by a request that died
	const FORMATS       = array( 'none' );        // attestation is not asked for, so nothing else is read
	const ALGS          = array( -7, -257 );      // ES256, and RS256 for a computer that makes only RSA keys (key_ok())

	/** lbuchs/WebAuthn 2.2.0 (tag v2.2.0): each file's SHA-256, as inc/vendor/webauthn/SHA256SUMS has them. */
	const LIB_VERSION = '2.2.0';
	const LIB_SUMS    = array(
		'WebAuthnException.php'                   => '9564ae6ae79a0c201971b7c6f691c76e50a925076d1f4a5a7b0fcf5645bb442c',
		'Binary/ByteBuffer.php'                   => '89eef9e6faa852e360a92b6a6d306f089397995f0a504446abbee303f2f31a63',
		'CBOR/CborDecoder.php'                    => '3c4d302ce63b76c80350318cfa664db3d0b28fabff73a4560f009ec1ad6acb1f',
		'Attestation/Format/FormatBase.php'       => '426b68c571fbdbc880dc5eea85e61b37738293c6fd49aaa363ed0f1e0f495301',
		'Attestation/Format/None.php'             => 'c1db089954f2450f632b07f95491549ef50112f8cc822d21f72ee49ac1bc4771',
		'Attestation/Format/Packed.php'           => '42b8740014e9846de50801a476b66c7b65fae4b1844c7e714650ef32e204bb76',
		'Attestation/Format/AndroidKey.php'       => '36b7120a882994914738d7520e2a99d8881c28e5db7ff416395f6dff8d186348',
		'Attestation/Format/AndroidSafetyNet.php' => 'b469688d02a9af095dce47d22d6560fad583742e03cf7c3f639eed745ff51958',
		'Attestation/Format/Apple.php'            => '2a3e7a26bf057c0488cbcdf9fa2ae047042a44c0d06eeccd3ebd9eeb32cc44f5',
		'Attestation/Format/Tpm.php'              => '3cfeba175dc6c88e6891a33bfbe8bcb5b5e357f3337439c91a51630402245a4a',
		'Attestation/Format/U2f.php'              => '595aec3dd2e8985d6a01226a17cba8952881342ce52f99df486c96ac600a96a6',
		'Attestation/AuthenticatorData.php'       => '4539fc9eab08ec38835b332c0afbd09832985c57a421043d12d92bc42e66762d',
		'Attestation/AttestationObject.php'       => '1dd9541e45c5d07cdac8a118b5eed7aec6d3d1d2f4442beae9d8701d5556d1d6',
		'WebAuthn.php'                            => '6676f1bbdd8daf0b99a57ebd9855c92d36ddf99494106a4e35e5664e6ceb7c75',
	);
	const LIB_CLASS = 'lbuchs\\WebAuthn\\WebAuthn';

	/** Tests: the clock (a callable returning seconds), and the end of a reply (a callable; otherwise it is sent and the request ends). */
	public static $clock = null;
	public static $halt  = null;
	/** Tests: where the library lives (null: inc/vendor/webauthn/src beside this file). */
	public static $lib_dir = null;

	private static $memo      = array();   // held()'s answers for this request
	private static $lib       = null;      // true once this request has loaded the library's files, after checking them
	private static $lock_mode = array();   // how this request holds each account's lock: 'mysql' (GET_LOCK) or 'row'

	public static function boot() {
		add_filter( 'attach_session_information', array( __CLASS__, 'attach' ), 10, 2 );
		add_filter( 'zdz_charts_user_has_2fa', array( __CLASS__, 'charts_2fa' ), 99, 2 );
		add_action( 'wp_ajax_zdz_pk_admin_options', array( __CLASS__, 'admin_options' ) );     // an administrator adds a passkey ...
		add_action( 'wp_ajax_zdz_pk_admin_register', array( __CLASS__, 'admin_register' ) );   // ... from their own browser
		add_action( 'zdz_register_alert_types', array( __CLASS__, 'alert_type' ) );
		add_filter( 'zdz_export_secret_markers', array( __CLASS__, 'export_secret_markers' ) );
		add_filter( 'zdz_export_non_portable_option_patterns', array( __CLASS__, 'non_portable_options' ) );
	}

	/** Nothing kept here travels in a Company Data export or is taken from an import (ZDZ_Data_Portability reads these as secrets). */
	public static function export_secret_markers( $markers ) {
		$markers   = is_array( $markers ) ? $markers : array();
		$markers[] = 'zdz_pk_';
		return $markers;
	}

	/** The fallback lock's rows (row_lock()) are this install's state. */
	public static function non_portable_options( $patterns ) {
		$patterns   = is_array( $patterns ) ? $patterns : array();
		$patterns[] = '/^zdz_pk_lock_\d+$/';
		return $patterns;
	}

	private static function now() {
		return null !== self::$clock ? (int) call_user_func( self::$clock ) : time();
	}

	/** Forget what this request already worked out (after a write, and between tests). */
	public static function forget() {
		self::$memo = array();
	}

	/** Read a user's meta, and so their session rows, as stored now rather than from this request's copy. */
	private static function fresh( $uid ) {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( (int) $uid, 'user_meta' );
		}
	}

	private static function in_privacy_view( $uid ) {
		return class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( (int) $uid );
	}

	/* ================================================================== who must pass, and who has */

	/** Is "Require a passkey" on for this account? (It means something only for an account in Privacy View: must_pass().) */
	public static function required( $uid ) {
		$uid = (int) $uid;
		return $uid > 0 && '1' === (string) get_user_meta( $uid, self::REQUIRED, true );
	}

	/** An account in Privacy View whose sign-ins wait for a passkey. */
	public static function must_pass( $uid ) {
		$uid = (int) $uid;
		return $uid > 0 && self::in_privacy_view( $uid ) && self::required( $uid );
	}

	/** The account's round: a session that passed in an earlier one is held again. */
	public static function epoch( $uid ) {
		return max( 0, (int) get_user_meta( (int) $uid, self::EPOCH, true ) );
	}

	/** The account's passkeys: fingerprint => array( id (hex), pem, count, added, used, by, aaguid, n, synced[, suspect] ). */
	public static function creds( $uid ) {
		$c   = get_user_meta( (int) $uid, self::CREDS, true );
		$out = array();
		foreach ( is_array( $c ) ? $c : array() as $fp => $row ) {
			if ( is_string( $fp ) && preg_match( '/\A[0-9a-f]{32}\z/', $fp ) && is_array( $row ) && is_string( $row['pem'] ?? null ) && is_string( $row['id'] ?? null ) ) {
				$out[ $fp ] = $row;
			}
		}
		return $out;
	}

	/** A passkey's fingerprint: the first 32 hex digits of the SHA-256 of its id (its raw bytes). */
	public static function fp( $raw_id ) {
		return substr( hash( 'sha256', (string) $raw_id ), 0, 32 );
	}

	/** The account's login, by WordPress's own lookup, which is there before any plugin loads. */
	private static function login_of( $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) {
			return '';
		}
		if ( class_exists( 'WP_User' ) && method_exists( 'WP_User', 'get_data_by' ) ) {
			$d = WP_User::get_data_by( 'id', $uid );
			return $d ? (string) $d->user_login : '';
		}
		$u = function_exists( 'get_userdata' ) ? get_userdata( $uid ) : null;
		return $u && isset( $u->user_login ) ? (string) $u->user_login : '';
	}

	/** The id of the account a login names: 0 when none. */
	public static function uid_of_login( $login ) {
		$login = (string) $login;
		if ( '' === $login ) {
			return 0;
		}
		if ( class_exists( 'WP_User' ) && method_exists( 'WP_User', 'get_data_by' ) ) {
			$d = WP_User::get_data_by( 'login', $login );
			return $d ? (int) $d->ID : 0;
		}
		$u = function_exists( 'get_user_by' ) ? get_user_by( 'login', $login ) : false;
		return $u ? (int) $u->ID : 0;
	}

	/**
	 * Which of these logins belong to an account whose passkey is required? Their ids, or null when the database did not
	 * answer (the gate then holds the request: before the plugins it can only narrow).
	 *
	 * Asked before any plugin has loaded, when the gate knows the account only by the logins its cookies name. The
	 * database is asked one question with nothing of the request in it, and the logins are compared here: a planted
	 * cookie whose login is not valid UTF-8 would make a query that carried it fail, and the hold would be missed. Every
	 * login a cookie names is compared, not only the first one that is in Privacy View.
	 */
	public static function early_uids( array $logins ) {
		global $wpdb;
		$want = array();
		foreach ( $logins as $l ) {
			$l = strtolower( trim( (string) $l ) );
			if ( '' !== $l ) {
				$want[ $l ] = true;
			}
		}
		if ( ! $want ) {
			return array();
		}
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return array();   // no database object at all (never on a real site): judged at the next stage
		}
		$users            = $wpdb->users ?? ( ( $wpdb->prefix ?? 'wp_' ) . 'users' );
		$meta             = $wpdb->usermeta ?? ( ( $wpdb->prefix ?? 'wp_' ) . 'usermeta' );
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the two table names are WordPress's own; both values are fixed words passed as placeholders
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT u.ID AS id, u.user_login AS login FROM {$users} u INNER JOIN {$meta} m ON m.user_id = u.ID WHERE m.meta_key = %s AND m.meta_value = %s LIMIT 51", self::REQUIRED, '1' ), defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) || count( $rows ) > 50 ) {
			return null;   // no answer, or more accounts than one question reads: held at this stage
		}
		$ids = array();
		foreach ( $rows as $r ) {
			$id    = (int) ( is_array( $r ) ? ( $r['id'] ?? 0 ) : ( $r->id ?? 0 ) );
			$login = strtolower( trim( (string) ( is_array( $r ) ? ( $r['login'] ?? '' ) : ( $r->login ?? '' ) ) ) );
			if ( $id > 0 && isset( $want[ $login ] ) ) {
				$ids[ $id ] = $id;
			}
		}
		return array_values( $ids );
	}

	/**
	 * The names WordPress reads its sign-in cookies under, and the ones the early gate's file worked out before
	 * WordPress settled its own (the constants are defined after the must-use plugins load).
	 */
	private static function cookie_names() {
		$names = array();
		foreach ( array( 'LOGGED_IN_COOKIE', 'AUTH_COOKIE', 'SECURE_AUTH_COOKIE' ) as $c ) {
			if ( defined( $c ) ) {
				$names[] = (string) constant( $c );
			}
		}
		foreach ( isset( $GLOBALS['zdz_pv_gate_names'] ) && is_array( $GLOBALS['zdz_pv_gate_names'] ) ? $GLOBALS['zdz_pv_gate_names'] : array() as $n ) {
			$names[] = (string) $n;
		}
		return array_values( array_unique( $names ) );
	}

	/** One sign-in cookie's four pieces (login, expiry, token, check), or null when it is not there or not WordPress's shape. */
	private static function cookie_pieces( $name ) {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- split into the pieces WordPress itself reads; the login is only compared, the token only finds a session's row; nothing of it is stored, echoed or logged
		$v = $_COOKIE[ $name ] ?? null;
		return is_string( $v ) && 3 === substr_count( $v, '|' ) ? explode( '|', $v ) : null;
	}

	/** Every login that a sign-in cookie on this request names. */
	public static function cookie_logins() {
		$out = array();
		foreach ( self::cookie_names() as $name ) {
			$p = self::cookie_pieces( $name );
			$l = null !== $p ? trim( (string) $p[0] ) : '';
			if ( '' !== $l ) {
				$out[ $l ] = true;
			}
		}
		return array_map( 'strval', array_keys( $out ) );
	}

	/**
	 * The session tokens of every sign-in cookie on this request that names the account. The cookie's own check is not
	 * read here: a cookie that is not real names no session that passed, so it holds the request.
	 */
	public static function request_tokens( $uid ) {
		$login = strtolower( trim( self::login_of( $uid ) ) );
		if ( '' === $login ) {
			return array();
		}
		$tokens = array();
		foreach ( self::cookie_names() as $name ) {
			$p = self::cookie_pieces( $name );
			if ( null !== $p && strtolower( trim( (string) $p[0] ) ) === $login ) {
				$tokens[ (string) $p[2] ] = true;   // an empty token names no session: held
			}
		}
		return array_map( 'strval', array_keys( $tokens ) );
	}

	/** The one token this request's cookies carry for the account ('' when none, or when they name two sessions). */
	private static function one_token( $uid ) {
		$t = self::request_tokens( $uid );
		return 1 === count( $t ) && '' !== $t[0] ? $t[0] : '';
	}

	/** The session's row as WordPress keeps it (null: no such session, or it has ended). */
	private static function row( $uid, $token ) {
		if ( '' === (string) $token || ! class_exists( 'WP_Session_Tokens' ) ) {
			return null;
		}
		$s = WP_Session_Tokens::get_instance( (int) $uid )->get( (string) $token );
		return is_array( $s ) ? $s : null;
	}

	/** Did this row pass, in this round, with a passkey the account still has? */
	public static function row_passed( $uid, $row ) {
		$m = is_array( $row ) ? ( $row[ self::S ] ?? null ) : null;
		if ( ! is_array( $m ) || 'done' !== ( $m['state'] ?? '' ) || (int) ( $m['at'] ?? 0 ) <= 0 ) {
			return false;
		}
		$fp = (string) ( $m['cred'] ?? '' );
		return (int) ( $m['epoch'] ?? -1 ) === self::epoch( $uid ) && '' !== $fp && isset( self::creds( $uid )[ $fp ] );
	}

	/**
	 * Is this request held for the account's passkey? Never for an account whose passkey is not required. Otherwise yes
	 * when no cookie on it names the account, or when any one that does names a session that has not passed. Anything
	 * that cannot be read is held. (ZDZ_Privacy_View asks only for an account in Privacy View.)
	 */
	public static function held( $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) {
			return true;   // the gate could not say whose request it is
		}
		if ( ! self::required( $uid ) ) {
			return false;
		}
		$tokens = self::request_tokens( $uid );
		$key    = $uid . '|' . implode( ',', $tokens );
		if ( isset( self::$memo[ $key ] ) ) {
			return self::$memo[ $key ];
		}
		$held = ! $tokens;
		try {
			foreach ( $tokens as $t ) {
				if ( ! self::row_passed( $uid, self::row( $uid, $t ) ) ) {
					$held = true;
					break;
				}
			}
		} catch ( \Throwable $e ) {
			$held = true;
		}
		self::$memo[ $key ] = $held;
		return $held;
	}

	/** Does the account have a session that has passed, now (any of them)? */
	public static function has_passed_session( $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 || ! class_exists( 'WP_Session_Tokens' ) ) {
			return false;
		}
		foreach ( (array) WP_Session_Tokens::get_instance( $uid )->get_all() as $row ) {
			if ( self::row_passed( $uid, $row ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Charts' second-factor question (section 4). Everyone but an account in Privacy View: the answer as it was. An
	 * account in Privacy View: only with its passkey required, and only for a session that passed: the one asking, or,
	 * where no session of the account is on the request, one it has now. It can only say no where another answer said
	 * yes, so nothing else that calls itself a second factor opens Charts to such an account.
	 */
	public static function charts_2fa( $has, $uid = 0 ) {
		$uid = (int) $uid;
		if ( $uid <= 0 || ! self::in_privacy_view( $uid ) ) {
			return $has;
		}
		try {
			if ( ! $has || ! self::required( $uid ) ) {
				return false;
			}
			if ( self::request_tokens( $uid ) ) {
				return ! self::held( $uid );
			}
			return self::has_passed_session( $uid );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** A session WordPress makes for an account that must pass starts as waiting (attach_session_information). */
	public static function attach( $session, $uid = 0 ) {
		$session = is_array( $session ) ? $session : array();
		try {
			if ( self::must_pass( (int) $uid ) ) {
				$session[ self::S ] = array( 'state' => 'wait', 'since' => self::now() );
			}
		} catch ( \Throwable $e ) {
			unset( $e );   // a session with no mark is held all the same
		}
		return $session;
	}

	/* ================================================================== the held session's page and its two requests */

	/**
	 * Called by ZDZ_Privacy_View::gate() (after_setup_theme, first of all) for a held session's request that the gate let
	 * by: the page at the home address, or one of the two requests. Each is answered here and the request ends. For
	 * wp-login.php nothing is done: WordPress signs out.
	 */
	public static function serve( $uid, $kind ) {
		$uid = (int) $uid;
		if ( 'ajax' === $kind ) {
			self::ajax( $uid );
			return;
		}
		if ( 'front' === $kind ) {
			self::page( $uid );
		}
	}

	/** The sentence for each reason a refusal may give. Fixed words, never anything the request wrote. */
	public static function sentences() {
		return array(
			'nonce'      => __( 'This page is out of date. Reload it and try again.', 'zorderz' ),
			'session'    => __( 'This sign-in could not be read. Sign out, then sign in again.', 'zorderz' ),
			'stopped'    => __( 'Five tries did not pass within 15 minutes, so this sign-in stays held. Sign out, then sign in again.', 'zorderz' ),
			'slow'       => __( 'Too many tries in a short time. Wait a few minutes and try again.', 'zorderz' ),
			'busy'       => __( 'The site is busy. Try again in a moment.', 'zorderz' ),
			'step'       => __( 'That request was not understood. Reload the page.', 'zorderz' ),
			'no_passkey' => __( 'No passkey has been added for this account yet.', 'zorderz' ),
			'admin'      => __( 'Only an administrator, signed in as themselves, can add a passkey, and only for an account in Privacy View.', 'zorderz' ),
			'key'        => __( 'That passkey\'s key is not of a kind this site takes.', 'zorderz' ),
			'full'       => __( 'This account already has the most passkeys it may have. An administrator can remove one.', 'zorderz' ),
			'exists'     => __( 'This passkey is already on the account.', 'zorderz' ),
			'shape'      => __( 'The answer from the browser was not complete. Try again.', 'zorderz' ),
			'challenge'  => __( 'That answer was for an old or used request. Try again.', 'zorderz' ),
			'credential' => __( 'That passkey is not one of this account\'s.', 'zorderz' ),
			'user'       => __( 'That passkey is not one of this account\'s.', 'zorderz' ),
			'origin'     => __( 'That answer came from another address.', 'zorderz' ),
			'site'       => __( 'That answer was made for another site.', 'zorderz' ),
			'verified'   => __( 'The passkey must be confirmed with a fingerprint, a face or the computer\'s password.', 'zorderz' ),
			'signature'  => __( 'That answer did not check out.', 'zorderz' ),
			'counter'    => __( 'That passkey\'s counter did not go up, so it may have been copied. An administrator should look at it.', 'zorderz' ),
			'address'    => __( 'A passkey needs this site\'s address to start with https://, and it does not. Nothing else opens until it does. Tell an administrator.', 'zorderz' ),
			'library'    => __( 'The site cannot check a passkey right now. Nothing else opens until it can. Tell an administrator.', 'zorderz' ),
			'answer'     => __( 'That answer did not check out.', 'zorderz' ),
		);
	}

	/** Ends the request with a reply (tests take it through $halt). */
	private static function send( $kind, $status, $body ) {
		if ( null !== self::$halt ) {
			call_user_func( self::$halt, $kind, $status, $body );
			return;
		}
		if ( 'json' === $kind ) {
			if ( function_exists( 'nocache_headers' ) ) {
				nocache_headers();
			}
			wp_send_json( $body, $status );   // ends the request
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );   // the page holds this session's token
		}
		if ( ! headers_sent() ) {
			status_header( $status );
			if ( function_exists( 'nocache_headers' ) ) {
				nocache_headers();
			}
			header( 'Content-Type: text/html; charset=utf-8' );
			header( 'X-Frame-Options: DENY' );
			header( "Content-Security-Policy: frame-ancestors 'none'" );
			header( 'Referrer-Policy: same-origin' );
			header( 'X-Robots-Tag: noindex' );
		}
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the page built in page(): fixed text, and values escaped there with esc_html(), esc_attr() and esc_url()
		exit;
	}

	private static function json( $ok, array $data, $status = 200 ) {
		self::send( 'json', $status, array( 'success' => (bool) $ok, 'data' => $data ) );
	}

	private static function refuse_json( $why, $status = 403 ) {
		$say = self::sentences();
		$why = isset( $say[ $why ] ) ? $why : 'answer';
		self::json( false, array( 'step' => 'refused', 'why' => $why, 'message' => $say[ $why ] ), $status );
	}

	/** This site's own host, from its home address ('' when that is not https: a passkey does not work there). */
	public static function host() {
		$home = function_exists( 'home_url' ) ? (string) home_url( '/' ) : '';
		if ( 'https' !== strtolower( (string) parse_url( $home, PHP_URL_SCHEME ) ) ) {
			return '';
		}
		$h = strtolower( (string) parse_url( $home, PHP_URL_HOST ) );
		return preg_match( '/\A[a-z0-9.\-]+\z/', $h ) ? $h : '';
	}

	/** This site's own origin, exactly as a browser writes it in its answer ('' when host() is). */
	public static function origin() {
		$h = self::host();
		if ( '' === $h ) {
			return '';
		}
		$port = parse_url( (string) home_url( '/' ), PHP_URL_PORT );
		return 'https://' . $h . ( $port && 443 !== (int) $port ? ':' . (int) $port : '' );
	}

	/** Why no passkey can be checked on this site now: 'address' (host()), 'library' (lib_ok()), or '' when one can. */
	private static function unusable() {
		if ( '' === self::origin() ) {
			return 'address';
		}
		return self::lib_ok() ? '' : 'library';
	}

	/** What to call this site where a browser or an email names it. */
	private static function site_name() {
		$n = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::name() : ( function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : '' );
		return '' !== trim( $n ) ? trim( $n ) : 'Zorderz';
	}

	private static function script_url( $file ) {
		return ( function_exists( 'get_template_directory_uri' ) ? get_template_directory_uri() : '' ) . '/assets/js/' . $file;
	}

	private static function theme_version() {
		return defined( 'ZDZ_THEME_VER_FLOOR' ) ? (string) ZDZ_THEME_VER_FLOOR : self::VERSION;
	}

	/** Which page to show: confirm, none, stop, session, address, library. */
	private static function page_state( $uid, $row, $token ) {
		if ( '' === $token || null === $row ) {
			return 'session';
		}
		$m = $row[ self::S ] ?? array();
		if ( is_array( $m ) && 'stop' === ( $m['state'] ?? '' ) ) {
			return 'stop';
		}
		$why = self::unusable();
		if ( '' !== $why ) {
			return $why;
		}
		return self::creds( $uid ) ? 'confirm' : 'none';
	}

	/** What the held page's script says while it works. Its reply's own sentence is shown wherever there is one. */
	public static function page_words() {
		return array(
			'asking'      => __( 'Asking the computer for the passkey. Confirm there.', 'zorderz' ),
			'checking'    => __( 'Checking the answer.', 'zorderz' ),
			'confirmed'   => __( 'Confirmed. Opening the app.', 'zorderz' ),
			'not_started' => __( 'The site did not start the check. Reload the page.', 'zorderz' ),
			'not_passed'  => __( 'That answer did not check out. Try again.', 'zorderz' ),
			'cancelled'   => __( 'The computer did not confirm (cancelled, or it took too long). Try again.', 'zorderz' ),
			'wrong_place' => __( 'This browser would not use a passkey for this address.', 'zorderz' ),
			'trouble'     => __( 'The browser could not use the passkey. Try again.', 'zorderz' ),
			'unsupported' => __( 'This browser cannot use a passkey.', 'zorderz' ),
			'offline'     => __( 'The site could not be reached. Try again.', 'zorderz' ),
		);
	}

	/**
	 * "Waiting for the passkey": the only page a held session may open. Fixed words: no name, no customer, no figure. It
	 * says whose sign-in this is before anything else, because a person can reach it by mistake with the account's code
	 * typed into their own browser, and the way out comes before the button that confirms.
	 */
	private static function page( $uid ) {
		$token = self::one_token( $uid );
		$row   = '' !== $token ? self::row( $uid, $token ) : null;
		$state = self::page_state( $uid, $row, $token );
		$say   = self::sentences();
		$home  = function_exists( 'home_url' ) ? home_url( '/' ) : '/';
		$ajax  = function_exists( 'admin_url' ) ? admin_url( 'admin-ajax.php' ) : '/wp-admin/admin-ajax.php';
		// wp_logout_url() returns its address already escaped for HTML ("&amp;"). It is undone here and escaped once
		// below: escaped twice, the link would send keys wp-login.php does not have, and the gate would refuse it.
		$out   = function_exists( 'wp_logout_url' ) ? html_entity_decode( (string) wp_logout_url( $home ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '/wp-login.php?action=logout';
		$nonce = '' !== $token ? self::page_nonce( $uid, $token ) : '';
		$css   = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::css_variables() : '';   // the business's own colours, over the neutral ones below
		$body  = '';
		if ( 'confirm' === $state ) {
			$body .= '<p>' . esc_html__( 'Press the button, then confirm on the computer where the passkey was added, with its fingerprint, face or password check. A person at the computer has to do that: a browser cannot do it alone.', 'zorderz' ) . '</p>';
			$body .= '<p><button type="button" class="zdz-pk-go" data-pk="get">' . esc_html__( 'Confirm with the passkey', 'zorderz' ) . '</button></p>';
		} elseif ( 'none' === $state ) {
			$body .= '<p>' . esc_html__( 'This account has no passkey yet. An administrator adds one in their own browser: on Zorderz → Privacy View, press "Add a passkey". Then reload this page here.', 'zorderz' ) . '</p>';
		} else {
			$body .= '<p>' . esc_html( $say[ 'stop' === $state ? 'stopped' : $state ] ) . '</p>';
		}
		$html = '<!DOCTYPE html><html ' . ( function_exists( 'get_language_attributes' ) ? get_language_attributes() : 'lang="en"' ) . '><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
			. '<meta name="robots" content="noindex"><title>' . esc_html__( 'Waiting for the passkey', 'zorderz' ) . '</title><style>'
			// (the two "danger" colours are not this page's: Privacy View draws its line at the foot of every page with them)
			. ':root{color-scheme:light dark;--ref-brand-300:#B1BCFF;--ref-brand-600:#433FBD;--sys-danger:#b42318;--sys-on-danger:#fff}'
			. $css
			. 'body{margin:0;font:16px/1.5 system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;background:#f6f7f9;color:#1b1f24}'
			. '.zdz-pk{box-sizing:border-box;width:calc(100% - 2rem);max-width:34rem;margin:12vh auto 4rem;padding:1.5rem 1.75rem;background:#fff;border-radius:14px;box-shadow:0 1px 3px rgba(0,0,0,.12)}'
			. '.zdz-pk h1{font-size:1.35rem;margin:0 0 .75rem}.zdz-pk a{color:var(--ref-brand-600)}'
			. '.zdz-pk-go{font:inherit;font-weight:600;padding:.7rem 1.1rem;border-radius:10px;border:0;cursor:pointer;background:var(--ref-brand-600);color:#fff}'
			. '.zdz-pk-go:disabled{opacity:.55;cursor:default}.zdz-pk-status{min-height:1.5em;font-weight:600}'
			. '@media (prefers-color-scheme:dark){body{background:#0d1117;color:#e6edf3}.zdz-pk{background:#161b22;box-shadow:none}.zdz-pk a{color:var(--ref-brand-300)}}'
			. '</style></head><body>'
			. '<main id="zdz-pk" class="zdz-pk" data-state="' . esc_attr( $state ) . '" data-ajax="' . esc_attr( $ajax ) . '" data-home="' . esc_attr( $home ) . '" data-nonce="' . esc_attr( $nonce ) . '" data-words="' . esc_attr( (string) wp_json_encode( self::page_words() ) ) . '">'
			. '<h1>' . esc_html__( 'Waiting for the passkey', 'zorderz' ) . '</h1>'
			. '<p><strong>' . esc_html__( 'This browser is signed in to an account in Privacy View, not to a person\'s own account.', 'zorderz' ) . '</strong> '
			. esc_html__( 'That account signs in with its sign-in link or code and then a passkey on the computer. Until the passkey confirms this sign-in, nothing else opens.', 'zorderz' ) . '</p>'
			. '<p class="zdz-pk-out"><strong>' . esc_html__( 'Meant to sign in as yourself?', 'zorderz' ) . '</strong> '
			. sprintf(
				/* translators: %s: the link "Sign out" */
				esc_html__( 'Don\'t confirm. %s, then sign in with your own address.', 'zorderz' ),
				'<a href="' . esc_url( $out ) . '">' . esc_html__( 'Sign out', 'zorderz' ) . '</a>'
			) . '</p>'
			. $body
			. '<p class="zdz-pk-status" role="status" aria-live="polite"></p>'
			. '</main><script src="' . esc_url( self::script_url( 'passkey.js' ) . '?ver=' . rawurlencode( self::theme_version() ) ) . '"></script></body></html>'; // a page of its own, answered before the theme's header and WordPress's script queue exist
		self::send( 'page', 'confirm' === $state || 'none' === $state ? 200 : 403, $html );
	}

	/**
	 * The held page's token: made as wp_create_nonce() makes one (the half-day tick, the action, the account's id, a
	 * session token, wp_hash()'s 'nonce' key, ten characters), but with the HELD session's own token. WordPress reads
	 * the first signed-in cookie on the request, and a browser can send another account's cookie of the same name ahead
	 * of this one's on the request to wp-admin: the page would then be "out of date" however often it is reloaded. The
	 * tick is the same on the page and on the check whatever a page cache does (ZDZ_Form_Keys). '' when it cannot be made.
	 */
	private static function page_nonce( $uid, $token, $back = 0 ) {
		if ( '' === (string) $token || (int) $uid <= 0 || ! function_exists( 'wp_hash' ) || ! function_exists( 'wp_nonce_tick' ) ) {
			return '';
		}
		$i = (float) wp_nonce_tick( self::NONCE ) - (int) $back;
		return substr( (string) wp_hash( $i . '|' . self::NONCE . '|' . (int) $uid . '|' . (string) $token, 'nonce' ), -12, 10 );
	}

	/** Was $nonce made by page_nonce() for this session, in this half-day or the one before (as WordPress takes)? */
	private static function page_nonce_ok( $uid, $token, $nonce ) {
		if ( ! is_string( $nonce ) || 10 !== strlen( $nonce ) ) {
			return false;
		}
		foreach ( array( 0, 1 ) as $back ) {
			$want = self::page_nonce( $uid, $token, $back );
			if ( '' !== $want && hash_equals( $want, $nonce ) ) {
				return true;
			}
		}
		return false;
	}

	/** A posted field of hex, as bytes: null when it is not even-length hex of $min to $max bytes. */
	private static function unhex( $name, $min, $max ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- both callers have checked the request's token (ajax(), admin_target()); the value is refused unless it is only hex digits of the right length
		$v = $_POST[ $name ] ?? null;
		if ( ! is_string( $v ) || strlen( $v ) % 2 || strlen( $v ) > 2 * $max || strlen( $v ) < 2 * $min || ( '' !== $v && ! ctype_xdigit( $v ) ) ) {
			return null;
		}
		return '' === $v ? '' : (string) hex2bin( $v );
	}

	/** One of the two requests. The gate has read it whole: it is a POST with exactly its own fields. */
	private static function ajax( $uid ) {
		$action = isset( $_POST['action'] ) && is_string( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the name only says which of the two requests this is; the token is checked below before either runs
		if ( ! in_array( $action, self::AJAX, true ) ) {
			self::refuse_json( 'step', 400 );
			return;
		}
		// the session is the one every sign-in cookie naming the account agrees on: the page's token is checked against
		// it, and the answer is kept on its row. Two sessions of the account on one request are none.
		$token = self::one_token( $uid );
		if ( '' === $token ) {
			self::refuse_json( 'session' );
			return;
		}
		$nonce = $_POST['nonce'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- this is the token itself: compared whole with hash_equals() in page_nonce_ok()
		if ( ! self::page_nonce_ok( $uid, $token, $nonce ) ) {
			self::nonce_note( $uid, $nonce );
			self::refuse_json( 'nonce' );
			return;
		}
		try {
			if ( 'zdz_pk_options' === $action ) {
				self::options( $uid, $token );
			} else {
				self::verify( $uid, $token );
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz passkey: an answer could not be checked (' . get_class( $e ) . ')' ); // the kind of error only, nothing of the answer
			self::refuse_json( 'answer', 400 );
		}
	}

	/** The session's mark, with its two lists of times kept to the last FAIL_SPAN. */
	private static function mark( array $row ) {
		$m   = is_array( $row[ self::S ] ?? null ) ? $row[ self::S ] : array( 'state' => 'wait' );
		$now = self::now();
		foreach ( array( 'fails', 'asks' ) as $k ) {
			$m[ $k ] = array_values( array_filter( is_array( $m[ $k ] ?? null ) ? $m[ $k ] : array(), function ( $t ) use ( $now ) {
				return is_int( $t ) && $t > $now - self::FAIL_SPAN && $t <= $now;
			} ) );
		}
		if ( ! in_array( $m['state'] ?? '', array( 'wait', 'done', 'stop' ), true ) ) {
			$m['state'] = 'wait';
		}
		return $m;
	}

	private static function save( $uid, $token, array $row ) {
		WP_Session_Tokens::get_instance( (int) $uid )->update( (string) $token, $row );
		self::forget();
	}

	/** zdz_pk_options: a new challenge for this session, and the ids of the account's passkeys. */
	private static function options( $uid, $token ) {
		$c   = '';
		$why = self::locked( $uid, function () use ( $uid, $token, &$c ) {
			$row = self::row( $uid, $token );
			if ( null === $row ) {
				return 'session';
			}
			$m = self::mark( $row );
			if ( 'stop' === $m['state'] ) {
				return 'stopped';
			}
			if ( count( $m['asks'] ) >= self::ASKS ) {
				return 'slow';
			}
			$no = self::unusable();
			if ( '' !== $no ) {
				return $no;
			}
			if ( ! self::creds( $uid ) ) {
				return 'no_passkey';
			}
			$c              = bin2hex( random_bytes( 32 ) );
			$m['chal']      = array( 'c' => $c, 'for' => 'get', 'exp' => self::now() + self::CHALLENGE_TTL );
			$m['asks'][]    = self::now();
			$row[ self::S ] = $m;
			self::save( $uid, $token, $row );
			return '';
		}, 'busy' );
		if ( '' !== $why ) {
			self::refuse_json( $why );
			return;
		}
		self::json( true, array( 'step' => 'get', 'challenge_token' => $c, 'ids' => self::ids( $uid ), 'wait_ms' => self::WAIT_MS ) );
	}

	/** The ids (hex) of the account's passkeys. */
	private static function ids( $uid ) {
		return array_values( array_map( function ( $r ) {
			return (string) $r['id'];
		}, self::creds( $uid ) ) );
	}

	/** The random handle the account's passkeys carry as their user id: made once, when the first is added. */
	private static function handle( $uid ) {
		$h = self::stored_handle( $uid );
		if ( '' === $h ) {
			$h = bin2hex( random_bytes( 16 ) );
			update_user_meta( (int) $uid, self::HANDLE, $h );
		}
		return $h;
	}

	/** The handle as stored, never made here ('' when there is none: an answer that names one is then refused). */
	private static function stored_handle( $uid ) {
		$h = (string) get_user_meta( (int) $uid, self::HANDLE, true );
		return preg_match( '/\A[0-9a-f]{32}\z/', $h ) ? $h : '';
	}

	/** The bytes of a challenge that was given for $for and is still good ('' when it is not). */
	private static function challenge( $chal, $for ) {
		if ( ! is_array( $chal ) || ( $chal['for'] ?? '' ) !== $for || (int) ( $chal['exp'] ?? 0 ) < self::now()
			|| ! is_string( $chal['c'] ?? null ) || ! preg_match( '/\A[0-9a-f]{64}\z/', $chal['c'] ) ) {
			return '';
		}
		return (string) hex2bin( $chal['c'] );
	}

	/**
	 * The browser's client data: its type, our challenge byte for byte, and exactly our origin, not inside another site's
	 * frame. Checked here as well as by the library, which takes any host that ends in this site's.
	 */
	private static function client_ok( $json, $type, $challenge ) {
		$c = json_decode( (string) $json, true );
		if ( ! is_array( $c ) || ( $c['type'] ?? null ) !== $type ) {
			return 'answer';
		}
		$sent = is_string( $c['challenge'] ?? null ) ? base64_decode( strtr( $c['challenge'], '-_', '+/' ), true ) : false;
		if ( false === $sent || '' === $challenge || ! hash_equals( $challenge, (string) $sent ) ) {
			return 'challenge';
		}
		$origin = self::origin();
		if ( '' === $origin || ! is_string( $c['origin'] ?? null ) || ! hash_equals( $origin, $c['origin'] ) ) {
			return 'origin';
		}
		if ( ! empty( $c['crossOrigin'] ) || ( isset( $c['topOrigin'] ) && $c['topOrigin'] !== $origin ) ) {
			return 'origin';
		}
		return '';
	}

	/** Authenticator data: the site id's hash is ours, and both "user present" and "user verified" are set. */
	private static function auth_ok( $auth ) {
		if ( strlen( (string) $auth ) < 37 ) {
			return 'shape';
		}
		if ( ! hash_equals( hash( 'sha256', self::host(), true ), substr( $auth, 0, 32 ) ) ) {
			return 'site';
		}
		$flags = ord( $auth[32] );
		return ( $flags & 0x01 ) && ( $flags & 0x04 ) ? '' : 'verified';
	}

	/** The library's own reason for a refusal, as one of ours. */
	private static function lib_why( \Throwable $e ) {
		$cls = 'lbuchs\\WebAuthn\\WebAuthnException';
		if ( ! ( $e instanceof $cls ) ) {
			return 'answer';
		}
		$map = array(
			'INVALID_SIGNATURE'     => 'signature',
			'SIGNATURE_COUNTER'     => 'counter',
			'INVALID_CHALLENGE'     => 'challenge',
			'INVALID_ORIGIN'        => 'origin',
			'INVALID_RELYING_PARTY' => 'site',
			'USER_VERIFICATED'      => 'verified',
			'USER_PRESENT'          => 'verified',
			'INVALID_TYPE'          => 'answer',
			'INVALID_DATA'          => 'shape',
			'INVALID_PUBLIC_KEY'    => 'key',
		);
		foreach ( $map as $c => $why ) {
			if ( defined( $cls . '::' . $c ) && constant( $cls . '::' . $c ) === $e->getCode() ) {
				return $why;
			}
		}
		return 'answer';
	}

	/** zdz_pk_verify: the computer's answer. Passes this session, or counts one failed try. */
	private static function verify( $uid, $token ) {
		$id     = self::unhex( 'pk_id', 1, 1023 );
		$client = self::unhex( 'pk_client', 16, 4096 );
		$auth   = self::unhex( 'pk_auth', 37, 4096 );
		$sig    = self::unhex( 'pk_sig', 8, 1024 );
		$user   = self::unhex( 'pk_user', 0, 64 );
		$used   = '';
		$why    = self::locked( $uid, function () use ( $uid, $token, $id, $client, $auth, $sig, $user, &$used ) {
			$row = self::row( $uid, $token );
			if ( null === $row ) {
				return 'session';
			}
			$m = self::mark( $row );
			if ( 'stop' === $m['state'] ) {
				return 'stopped';
			}
			$chal = self::challenge( $m['chal'] ?? null, 'get' );
			unset( $m['chal'] );   // used once, whatever happens next
			$why = self::check_get( $uid, $chal, $id, $client, $auth, $sig, $user, $used );
			if ( '' === $why ) {
				$m = array( 'state' => 'done', 'epoch' => self::epoch( $uid ), 'cred' => $used, 'at' => self::now(), 'asks' => $m['asks'] );
			} else {
				$m['fails'][] = self::now();
				if ( count( $m['fails'] ) >= self::FAILS ) {
					$m['state'] = 'stop';
				}
			}
			$row[ self::S ] = $m;
			self::save( $uid, $token, $row );
			// a pass says where the session it passed is, so that a confirmation given for a sign-in somewhere else shows
			$what = '' === $why ? 'passed' : ( 'stop' === $m['state'] ? 'held: five failed tries' : 'failed: ' . $why );
			self::log( $uid, $what, 0, '' === $why ? $used : '', self::where( $row ) );
			return $why;
		}, 'busy' );
		if ( '' !== $why ) {
			self::refuse_json( $why );
			return;
		}
		self::audit( $uid, 'passkey_confirmed', $uid, 'a sign-in was confirmed' );
		self::json( true, array( 'step' => 'done', 'message' => __( 'Confirmed.', 'zorderz' ) ) );
	}

	/** Every check of section 2 on one answer ('' = it passed; $used = the passkey's fingerprint, its new counter kept). */
	private static function check_get( $uid, $chal, $id, $client, $auth, $sig, $user, &$used ) {
		if ( null === $id || null === $client || null === $auth || null === $sig || null === $user ) {
			return 'shape';
		}
		if ( '' === $chal ) {
			return 'challenge';
		}
		$fp    = self::fp( $id );
		$creds = self::creds( $uid );
		if ( ! isset( $creds[ $fp ] ) || ! hash_equals( (string) $creds[ $fp ]['id'], bin2hex( $id ) ) ) {
			return 'credential';
		}
		$handle = self::stored_handle( $uid );
		if ( '' !== $user && ( '' === $handle || ! hash_equals( $handle, bin2hex( $user ) ) ) ) {
			return 'user';
		}
		$why = self::client_ok( $client, 'webauthn.get', $chal );
		if ( '' === $why ) {
			$why = self::auth_ok( $auth );
		}
		if ( '' !== $why ) {
			return $why;
		}
		$wa = self::lib();
		if ( null === $wa ) {
			return 'library';
		}
		$prev = max( 0, (int) ( $creds[ $fp ]['count'] ?? 0 ) );
		$pem  = (string) $creds[ $fp ]['pem'];
		try {
			self::quietly( function () use ( $wa, $client, $auth, $sig, $pem, $chal, $prev ) {
				return $wa->processGet( $client, $auth, $sig, $pem, $chal, $prev, true, true );
			} );
		} catch ( \Throwable $e ) {
			$why = self::lib_why( $e );
			if ( 'counter' === $why ) {
				$creds[ $fp ]['suspect'] = self::now();   // shown beside the passkey for an administrator to look at
				update_user_meta( (int) $uid, self::CREDS, $creds );
			}
			return $why;
		}
		$count                 = (int) unpack( 'N', substr( $auth, 33, 4 ) )[1];
		$creds[ $fp ]['count'] = max( $prev, $count );
		$creds[ $fp ]['used']  = self::now();
		update_user_meta( (int) $uid, self::CREDS, $creds );
		$used = $fp;
		return '';
	}

	/** Where a session is: its address and browser, as WordPress recorded them at sign-in. For the events and notices. */
	private static function where( $row ) {
		if ( ! is_array( $row ) ) {
			return '';
		}
		$ip = preg_replace( '/[^0-9a-fA-F.:]/', '', (string) ( $row['ip'] ?? '' ) );
		$is = self::browser( (string) ( $row['ua'] ?? '' ) );
		return trim( substr( $ip, 0, 45 ) . ( '' !== $is ? ', ' . $is : '' ), ', ' );
	}

	/**
	 * A browser and its computer, from what it calls itself: "Chrome/120 Windows". Most name others too (Edge says
	 * Chrome, Android says Linux), so the ones that name others are looked for first. Only these words and a version's
	 * digits ever come out of it.
	 */
	private static function browser( $ua ) {
		$name = '';
		foreach ( array( 'Edge' => 'Edg(?:A|iOS)?', 'Opera' => 'OPR', 'HeadlessChrome' => 'HeadlessChrome', 'Chrome' => 'Chrome|CriOS', 'Firefox' => 'Firefox|FxiOS', 'Safari' => 'Version' ) as $is => $says ) {
			if ( preg_match( '/\b(?:' . $says . ')\/(\d{1,4})/', $ua, $m ) ) {
				$name = $is . '/' . $m[1];
				break;
			}
		}
		foreach ( array( 'iPhone', 'iPad', 'Android', 'CrOS', 'Windows', 'Mac OS X', 'Linux' ) as $os ) {
			if ( false !== strpos( $ua, $os ) ) {
				return trim( $name . ' ' . $os );
			}
		}
		return $name;
	}

	/**
	 * Is this a public key the site takes: one openssl reads that is P-256 (ES256), or RSA of 2048 bits with the exponent
	 * 65537 (RS256: many Windows computers make nothing else)? The library also builds a key it cannot use, for an
	 * algorithm it does not know or a point off the curve, and reads Ed25519, which the page never asks for. The exponent
	 * matters: an answer for an RSA key whose exponent is 1 can be written without any private key.
	 */
	private static function key_ok( $pem ) {
		if ( ! is_string( $pem ) || false === strpos( $pem, 'PUBLIC KEY' ) || ! function_exists( 'openssl_pkey_get_public' ) ) {
			return false;
		}
		$k = @openssl_pkey_get_public( $pem ); // a key that will not read is refused, not warned about
		$d = $k ? openssl_pkey_get_details( $k ) : false;
		if ( ! is_array( $d ) ) {
			return false;
		}
		if ( OPENSSL_KEYTYPE_EC === ( $d['type'] ?? null ) ) {
			return 'prime256v1' === ( $d['ec']['curve_name'] ?? '' );
		}
		return OPENSSL_KEYTYPE_RSA === ( $d['type'] ?? null ) && 2048 === (int) ( $d['bits'] ?? 0 ) && "\x01\x00\x01" === ltrim( (string) ( $d['rsa']['e'] ?? '' ), "\x00" );
	}

	/* ================================================================== adding a passkey: the administrator's own browser */

	/** The administrator's own session token and row (the challenge for adding a passkey is kept there), or '' and null. */
	private static function admin_row( $actor ) {
		$token = function_exists( 'wp_get_session_token' ) ? (string) wp_get_session_token() : '';
		return array( $token, '' !== $token ? self::row( $actor, $token ) : null );
	}

	/** The account an administrator's request names, if they may add a passkey for it: 0 when they may not, -1 when the request's token is not good. */
	private static function admin_target() {
		$uid   = isset( $_POST['zdz_pk_uid'] ) && is_scalar( $_POST['zdz_pk_uid'] ) ? (int) $_POST['zdz_pk_uid'] : 0; // whose token to check, just below; nothing is done before that
		$actor = (int) get_current_user_id();
		if ( $uid <= 0 || $uid === $actor || ! self::may_manage( $actor ) || ! self::in_privacy_view( $uid ) ) {
			return 0;
		}
		$nonce = isset( $_POST['nonce'] ) && is_string( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		return wp_verify_nonce( $nonce, 'zdz_pk_admin_' . $uid ) ? $uid : -1;
	}

	/**
	 * zdz_pk_admin_options (wp_ajax_; fields zdz_pk_uid, nonce): an administrator asks, in their own browser, to add a
	 * passkey for an account in Privacy View. A new challenge on the ADMINISTRATOR's session row (for that account, two
	 * minutes, once), the account's random handle and login (the passkey is the account's), and its passkeys' ids, so
	 * that the same computer does not make a second one.
	 */
	public static function admin_options() {
		$uid = self::admin_target();
		if ( $uid <= 0 ) {
			self::refuse_json( -1 === $uid ? 'nonce' : 'admin' );
			return;
		}
		$actor = (int) get_current_user_id();
		$c     = '';
		$h     = '';
		$why   = self::locked( $uid, function () use ( $uid, $actor, &$c, &$h ) {
			self::fresh( $actor );   // the administrator's own session row as stored now
			list( $token, $row ) = self::admin_row( $actor );
			if ( null === $row ) {
				return 'session';
			}
			$no = self::unusable();
			if ( '' !== $no ) {
				return $no;
			}
			if ( count( self::creds( $uid ) ) >= self::MAX_CREDS ) {
				return 'full';
			}
			$h                    = self::handle( $uid );   // made, if it must be, under the lock: two first adds at once must not make two
			$c                    = bin2hex( random_bytes( 32 ) );
			$row[ self::ADMIN_S ] = array( 'c' => $c, 'for' => 'create:' . $uid, 'exp' => self::now() + self::CHALLENGE_TTL );
			self::save( $actor, $token, $row );
			return '';
		}, 'busy' );
		if ( '' !== $why ) {
			self::refuse_json( $why );
			return;
		}
		self::json( true, array(
			'step'            => 'create',
			'challenge_token' => $c,
			'user_id'         => $h,
			'user_label'      => self::login_of( $uid ),
			'ids'             => self::ids( $uid ),
			'algs'            => self::ALGS,
			'wait_ms'         => self::WAIT_MS,
		) );
	}

	/**
	 * zdz_pk_admin_register (wp_ajax_; fields zdz_pk_uid, nonce, pk_client, pk_att): the new passkey the administrator's
	 * browser made for the account, checked against the challenge on the administrator's own session.
	 */
	public static function admin_register() {
		$uid = self::admin_target();
		if ( $uid <= 0 ) {
			self::refuse_json( -1 === $uid ? 'nonce' : 'admin' );
			return;
		}
		$actor  = (int) get_current_user_id();
		$client = self::unhex( 'pk_client', 16, 4096 );
		$att    = self::unhex( 'pk_att', 37, 16384 );
		$added  = '';
		$where  = '';
		try {
			$why = self::locked( $uid, function () use ( $uid, $actor, $client, $att, &$added, &$where ) {
				self::fresh( $actor );
				list( $token, $row ) = self::admin_row( $actor );
				if ( null === $row ) {
					return 'session';
				}
				$chal = self::challenge( $row[ self::ADMIN_S ] ?? null, 'create:' . $uid );
				unset( $row[ self::ADMIN_S ] );   // used once, whatever happens next
				self::save( $actor, $token, $row );
				$where = self::where( $row );
				$why   = self::check_create( $uid, $chal, $client, $att, $actor, $added, $where );
				if ( '' !== $why ) {
					self::log( $uid, 'not added: ' . $why, $actor );
				}
				return $why;
			}, 'busy' );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz passkey: a new passkey could not be checked (' . get_class( $e ) . ')' ); // the kind of error only, nothing of the answer
			$why = 'answer';
		}
		if ( '' !== $why ) {
			self::refuse_json( $why );
			return;
		}
		$n = (int) ( self::creds( $uid )[ $added ]['n'] ?? 0 );
		self::audit( $actor, 'passkey_added', $uid, 'added passkey ' . $n );
		/* translators: %d: the passkey's number on the account */
		self::tell( $uid, sprintf( __( 'Passkey %d was added', 'zorderz' ), $n ), $actor, $where );
		self::json( true, array( 'step' => 'added', 'message' => __( 'Added. The account can now confirm its sign-ins with it.', 'zorderz' ) ) );
	}

	/** Every check on a new passkey ('' = kept; $added = its fingerprint). $by: the administrator who made it. */
	private static function check_create( $uid, $chal, $client, $att, $by, &$added, $where = '' ) {
		if ( null === $client || null === $att ) {
			return 'shape';
		}
		$creds = self::creds( $uid );
		if ( count( $creds ) >= self::MAX_CREDS ) {
			return 'full';
		}
		if ( '' === $chal ) {
			return 'challenge';
		}
		$why = self::client_ok( $client, 'webauthn.create', $chal );
		if ( '' !== $why ) {
			return $why;
		}
		$wa = self::lib();
		if ( null === $wa ) {
			return 'library';
		}
		try {
			$d = self::quietly( function () use ( $wa, $client, $att, $chal ) {
				return $wa->processCreate( $client, $att, $chal, true, true, false, true );
			} );
		} catch ( \ErrorException $e ) {
			return 'key';   // the library warned while it built the key: an algorithm or a point it does not know
		} catch ( \Throwable $e ) {
			return self::lib_why( $e );
		}
		$raw = is_object( $d->credentialId ?? null ) && method_exists( $d->credentialId, 'getBinaryString' ) ? $d->credentialId->getBinaryString() : (string) ( $d->credentialId ?? '' );
		if ( '' === $raw || strlen( $raw ) > 1023 ) {
			return 'shape';
		}
		if ( true !== ( $d->userVerified ?? null ) ) {
			return 'verified';
		}
		if ( ! empty( $d->isBackedUp ) && empty( $d->isBackupEligible ) ) {
			return 'shape';   // "backed up" but not "may be backed up": no authenticator says that
		}
		if ( ! self::key_ok( $d->credentialPublicKey ?? null ) ) {
			return 'key';
		}
		$fp = self::fp( $raw );
		if ( isset( $creds[ $fp ] ) ) {
			return 'exists';
		}
		$n = 1;
		foreach ( $creds as $c ) {
			$n = max( $n, (int) ( $c['n'] ?? 0 ) + 1 );
		}
		$aag          = $d->AAGUID ?? '';   // the authenticator's model: 16 bytes, all zero when attestation is not asked for
		$aaguid       = is_object( $aag ) && method_exists( $aag, 'getHex' ) ? (string) $aag->getHex() : ( is_string( $aag ) && 16 === strlen( $aag ) ? bin2hex( $aag ) : '' );
		$creds[ $fp ] = array(
			'id'     => bin2hex( $raw ),
			'pem'    => (string) $d->credentialPublicKey,
			'count'  => max( 0, (int) ( $d->signatureCounter ?? 0 ) ),
			'added'  => self::now(),
			'used'   => 0,
			'by'     => (int) $by,
			'aaguid' => preg_match( '/\A[0-9a-f]{32}\z/', $aaguid ) ? $aaguid : '',
			'n'      => $n,
			'synced' => ! empty( $d->isBackupEligible ),   // one its keychain or password manager may copy to the same person's other devices
		);
		update_user_meta( (int) $uid, self::CREDS, $creds );
		self::log( $uid, 'added passkey ' . $n, (int) $by, $fp, $where );
		$added = $fp;
		return '';
	}

	/* ================================================================== the library */

	/**
	 * Runs the library with any PHP warning or notice it raises turned into a refusal: never ignored, and never in the log
	 * with its text. A deprecation is not a refusal, so that a newer PHP's opinion of the library's style cannot keep
	 * the account out.
	 */
	private static function quietly( callable $fn ) {
		set_error_handler( function ( $no, $str, $file = '', $line = 0 ) { // taken off again below, whatever $fn does
			if ( in_array( $no, array( E_DEPRECATED, E_USER_DEPRECATED ), true ) ) {
				return true;
			}
			error_log( 'Zorderz passkey: the library raised PHP error ' . (int) $no . ' at ' . basename( (string) $file ) . ':' . (int) $line ); // its number and place only, never the message
			throw new \ErrorException( 'the passkey library warned', 0, (int) $no );
		} );
		try {
			return $fn();
		} finally {
			restore_error_handler();
		}
	}

	private static function lib_dir() {
		return null !== self::$lib_dir ? rtrim( (string) self::$lib_dir, '/' ) : __DIR__ . '/vendor/webauthn/src';
	}

	/** Is a copy of the library loaded that this class did not check and load itself? */
	private static function lib_foreign() {
		return null === self::$lib && class_exists( self::LIB_CLASS, false );
	}

	/** Are the library's files there, exactly as pinned, with no other copy of it loaded? (Asked before it is loaded.) */
	public static function lib_ok() {
		static $ok = array();
		$dir = self::lib_dir();
		if ( isset( $ok[ $dir ] ) ) {
			return $ok[ $dir ];
		}
		$good = function_exists( 'openssl_verify' ) && ! self::lib_foreign();
		foreach ( self::LIB_SUMS as $f => $sum ) {
			$p = $dir . '/' . $f;
			if ( ! $good || ! is_file( $p ) || ! hash_equals( $sum, (string) hash_file( 'sha256', $p ) ) ) {
				$good = false;
				break;
			}
		}
		if ( ! $good ) {
			error_log( 'Zorderz passkey: the passkey library is missing or changed, or another copy is loaded: no passkey can be checked' ); // one fixed line for the site's log
		}
		$ok[ $dir ] = $good;
		return $good;
	}

	/**
	 * A new checker from the library, its files checked and loaded once (null: it cannot be used, and nothing passes). A
	 * new one for every answer: the library keeps the last counter it saw on the object, and a counter must never carry
	 * from one answer to another.
	 */
	private static function lib() {
		if ( '' === self::host() || ! self::lib_ok() ) {
			return null;
		}
		if ( null === self::$lib ) {
			$dir = self::lib_dir();
			foreach ( array_keys( self::LIB_SUMS ) as $f ) {
				require_once $dir . '/' . $f;
			}
			self::$lib = true;
		}
		$cls = self::LIB_CLASS;
		try {
			return new $cls( self::site_name(), self::host(), self::FORMATS, false );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz passkey: the passkey library would not start (' . get_class( $e ) . ')' ); // the kind of error only
			return null;
		}
	}

	/* ================================================================== one writer at a time */

	/**
	 * Runs $fn holding the account's lock, so that two requests at once cannot use one challenge or lose one failed try;
	 * $otherwise when the lock cannot be had within $wait seconds. MySQL's GET_LOCK: 1 is ours, 0 is another request's
	 * (never taken from it), and it is given up when the connection ends, so a request that dies leaves nothing behind.
	 * Any other answer means that this database has no such lock (SQLite, for one): the lock is then one options row per
	 * account (row_lock()). The account's meta is read again once the lock is held.
	 */
	private static function locked( $uid, callable $fn, $otherwise, $wait = 2 ) {
		global $wpdb;
		$uid = (int) $uid;
		if ( is_object( $wpdb ) && method_exists( $wpdb, 'get_var' ) && method_exists( $wpdb, 'prepare' ) ) {
			$got = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::lock_name( $uid ), max( 0, (int) $wait ) ) );
			if ( '1' === $got ) {
				self::$lock_mode[ $uid ] = 'mysql';
			} elseif ( '0' !== $got && self::row_lock( $uid, (int) $wait ) ) {
				self::$lock_mode[ $uid ] = 'row';
			} else {
				return $otherwise;
			}
		}
		self::fresh( $uid );
		try {
			return $fn();
		} finally {
			self::unlock( $uid );
		}
	}

	private static function unlock( $uid ) {
		global $wpdb;
		$mode = self::$lock_mode[ $uid ] ?? '';
		unset( self::$lock_mode[ $uid ] );
		if ( 'mysql' === $mode ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name( $uid ) ) );
		} elseif ( 'row' === $mode ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::lock_row( $uid ) ) );
		}
	}

	/**
	 * The fallback lock: option_name is unique, so of two requests only one can make the row. Tried at once, then every
	 * tenth of a second for $wait seconds. A row older than LOCK_STALE was left by a request that died: it is removed, and
	 * only if it is still that same row.
	 */
	private static function row_lock( $uid, $wait ) {
		global $wpdb;
		if ( ! method_exists( $wpdb, 'query' ) || empty( $wpdb->options ) ) {
			return false;
		}
		$row   = self::lock_row( $uid );
		$tries = 1 + 10 * max( 0, $wait );
		for ( $try = 0; $try < $tries; $try++ ) {
			if ( $try > 0 ) {
				usleep( 100000 );
			}
			$now  = self::now();
			$made = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $row, (string) $now ) );
			if ( 1 === (int) $made ) {
				return true;
			}
			$since = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $row ) );
			if ( null !== $since && $now - (int) $since > self::LOCK_STALE ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $row, (string) $since ) );
			}
		}
		return false;
	}

	private static function lock_row( $uid ) {
		return 'zdz_pk_lock_' . (int) $uid;
	}

	/**
	 * MySQL's named locks belong to the whole server, and user meta to the whole install: so the name carries the
	 * database and the install's base prefix (not one site's of a network), and the account. At most 64 characters.
	 */
	private static function lock_name( $uid ) {
		global $wpdb;
		$base = is_object( $wpdb ) ? (string) ( $wpdb->base_prefix ?? ( $wpdb->prefix ?? '' ) ) : '';
		return 'zdz_pk_' . substr( md5( ( defined( 'DB_NAME' ) ? (string) DB_NAME : '' ) . '|' . $base ), 0, 12 ) . '_' . (int) $uid;
	}

	/* ================================================================== why a page's token did not check out */

	/**
	 * When a held page's token is refused ("This page is out of date"), one line on the account's passkey events says
	 * which part differed, in fixed words, with the browser's address and kind: never a cookie, a token or the nonce. At
	 * most one a minute for an account. The refusal itself never waits for this and never changes because of it: when
	 * another request holds the account's lock, nothing is written.
	 */
	private static function nonce_note( $uid, $nonce ) {
		try {
			$uid = (int) $uid;
			if ( $uid <= 0 || self::noted_lately( get_user_meta( $uid, self::LOG, true ) ) ) {
				return;   // within the minute by this request's own copy: no work, and no lock
			}
			$why   = self::nonce_why( $uid, $nonce );
			$where = self::where( self::row( $uid, self::one_token( $uid ) ) );
			self::locked( $uid, function () use ( $uid, $why, $where ) {
				if ( ! self::noted_lately( get_user_meta( $uid, self::LOG, true ) ) ) {   // decided again from what is stored now
					self::log( $uid, self::NOTE_WHAT . ' (' . $why . ')', 0, '', $where );
				}
				return '';
			}, '', 0 );
		} catch ( \Throwable $e ) {
			unset( $e );   // the refusal stands whatever happens here
		}
	}

	/** Was the newest note written within NOTE_EVERY seconds? (One dated further ahead than that is a clock that jumped, and does not count.) */
	private static function noted_lately( $log ) {
		$now = self::now();
		foreach ( array_reverse( is_array( $log ) ? $log : array() ) as $l ) {
			if ( self::is_note( $l ) ) {
				$t = (int) ( $l['t'] ?? 0 );
				return $t > $now - self::NOTE_EVERY && $t <= $now + self::NOTE_EVERY;
			}
		}
		return false;
	}

	/**
	 * Why a held page's token did not check out, found by making the token again the way page_nonce() does: with each
	 * signed-in cookie the request carried (ZDZ_Privacy_View::signin_cookie_tokens(), in the request's own order), then
	 * with the wp-admin cookies' sessions, then signed out. Fixed words and counts, short enough for one event line;
	 * never a value. When two reasons apply, the first found is given.
	 */
	public static function nonce_why( $uid, $nonce ) {
		$uid = (int) $uid;
		if ( ! is_string( $nonce ) || ! preg_match( '/\A[0-9a-f]{10}\z/', $nonce ) ) {
			return 'not a page token';
		}
		if ( ! function_exists( 'wp_hash' ) || ! function_exists( 'wp_nonce_tick' ) ) {
			return 'cannot tell';
		}
		$in  = self::seen_cookies( 'LOGGED_IN_COOKIE' );
		$n   = count( $in );
		$at  = function ( $u, $tok ) use ( $nonce ) {   // which half-day made it: 0 and 1 are good, -1 is ahead, 2 and 3 are old
			$tick = (int) wp_nonce_tick( self::NONCE );
			foreach ( array( 0, 1, -1, 2, 3 ) as $d ) {
				if ( hash_equals( substr( (string) wp_hash( ( $tick - $d ) . '|' . self::NONCE . '|' . (int) $u . '|' . $tok, 'nonce' ), -12, 10 ), $nonce ) ) {
					return $d;
				}
			}
			return null;
		};
		$out = function_exists( 'apply_filters' ) ? (int) apply_filters( 'nonce_user_logged_out', 0, self::NONCE ) : 0;   // whoever WordPress makes a signed-out token for
		foreach ( $in as $k => $c ) {
			if ( '' === $c['token'] ) {
				continue;
			}
			$of = 'cookie ' . ( $k + 1 ) . ' of ' . $n;
			$d  = $at( $uid, $c['token'] );
			if ( 0 === $d || 1 === $d ) {
				return 'made with ' . $of . ', another sign-in';
			}
			if ( -1 === $d ) {
				return 'made a half-day ahead (a clock), ' . $of;
			}
			if ( null !== $d ) {
				return 'made over a day ago, ' . $of;
			}
			$other = self::uid_of_login( trim( $c['login'] ) );
			if ( $other > 0 && $other !== $uid && null !== $at( $other, $c['token'] ) ) {
				return 'made for another account, ' . $of;
			}
			if ( null !== $at( $out, $c['token'] ) ) {
				return 'made signed out, ' . $of;
			}
		}
		foreach ( array( 'SECURE_AUTH_COOKIE', 'AUTH_COOKIE' ) as $const ) {
			foreach ( self::seen_cookies( $const ) as $c ) {
				if ( '' !== $c['token'] && null !== $at( $uid, $c['token'] ) ) {
					return 'made with the wp-admin cookie\'s session';
				}
			}
		}
		$count = 0 === $n ? 'no logged-in cookie' : $n . ' logged-in';
		if ( null !== $at( $out, '' ) ) {
			return 'made signed out; ' . $count;
		}
		if ( 0 === $n ) {
			return 'no match; no logged-in cookie';
		}
		$first = self::uid_of_login( trim( $in[0]['login'] ) );
		$whose = '' === $in[0]['token'] ? 'unreadable' : ( $first === $uid ? 'this account\'s' : ( $first > 0 ? 'another account\'s' : 'no account\'s' ) );
		return 'no match; ' . $count . ', the first ' . $whose;
	}

	/**
	 * The sign-in cookies this request carried under the name a WordPress constant gives, in the request's order, each its
	 * login and session token: as ZDZ_Privacy_View wrote them down before it cut the request's cookies to one of a name,
	 * else the one PHP kept.
	 */
	private static function seen_cookies( $constant ) {
		if ( ! defined( $constant ) || '' === (string) constant( $constant ) ) {
			return array();
		}
		$name = (string) constant( $constant );
		$seen = class_exists( 'ZDZ_Privacy_View' ) && method_exists( 'ZDZ_Privacy_View', 'signin_cookie_tokens' ) ? ZDZ_Privacy_View::signin_cookie_tokens( $name ) : array();
		if ( ! $seen ) {
			$p    = self::cookie_pieces( $name );
			$seen = null !== $p ? array( array( 'login' => (string) $p[0], 'token' => (string) $p[2] ) ) : array();
		}
		$out = array();
		foreach ( (array) $seen as $c ) {
			$out[] = array( 'login' => is_array( $c ) ? (string) ( $c['login'] ?? '' ) : '', 'token' => is_array( $c ) ? (string) ( $c['token'] ?? '' ) : '' );
		}
		return $out;
	}

	/* ================================================================== the account's events, the audit log, the notices */

	/** A failed answer or a refused add: what a held session, or a script, can write as often as it likes. */
	public static function is_failure( $l ) {
		$w = is_array( $l ) ? (string) ( $l['what'] ?? '' ) : '';
		return 0 === strpos( $w, 'failed: ' ) || 0 === strpos( $w, 'not added: ' ) || 0 === strpos( $w, 'held: ' );
	}

	/** A note on a refused page token (nonce_note()): a failure too, kept in a list of its own. */
	public static function is_note( $l ) {
		return is_array( $l ) && 0 === strpos( (string) ( $l['what'] ?? '' ), self::NOTE_WHAT );
	}

	/**
	 * One event: when, what, by whom (an administrator's id, 0 for the account itself), which passkey (the start of its
	 * fingerprint) and where that session is. The three kinds are kept apart, so that failed tries can never push a pass,
	 * an add or a hold out, nor notes a failed try.
	 */
	private static function log( $uid, $what, $by = 0, $fp = '', $where = '' ) {
		$log   = get_user_meta( (int) $uid, self::LOG, true );
		$log   = is_array( $log ) ? array_values( $log ) : array();
		$log[] = array( 't' => self::now(), 'what' => substr( (string) $what, 0, 80 ), 'by' => (int) $by, 'key' => substr( (string) $fp, 0, 8 ), 'where' => substr( (string) $where, 0, 80 ) );
		$ok    = array();
		$bad   = array();
		$notes = array();
		foreach ( $log as $i => $l ) {
			if ( self::is_note( $l ) ) {
				$notes[] = $i;
			} elseif ( self::is_failure( $l ) ) {
				$bad[] = $i;
			} else {
				$ok[] = $i;
			}
		}
		$keep = array_merge( array_slice( $ok, -self::LOG_KEEP ), array_slice( $bad, -self::LOG_FAILS ), array_slice( $notes, -self::NOTE_KEEP ) );
		sort( $keep );
		update_user_meta( (int) $uid, self::LOG, array_values( array_intersect_key( $log, array_flip( $keep ) ) ) );
		error_log( 'Zorderz passkey: account #' . (int) $uid . ' ' . preg_replace( '/[^A-Za-z0-9 :;,()\'_\-]/', '?', substr( (string) $what, 0, 80 ) ) . ( $by ? ' (by #' . (int) $by . ')' : '' ) ); // fixed words and ids, never a key, a token or anything a request wrote
	}

	/** A row in the platform's audit log, for what an administrator did and for a confirmed sign-in. Never stops what it records. */
	private static function audit( $by, $type, $uid, $words ) {
		if ( ! class_exists( 'ZDZ_Admin_Dashboard' ) || ! method_exists( 'ZDZ_Admin_Dashboard', 'log_action' ) ) {
			return;
		}
		try {
			ZDZ_Admin_Dashboard::log_action( (int) $by, (string) $type, 'Privacy View account ' . (int) $uid . ': ' . $words, 'zdz-theme' );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/** The notice every administrator gets: a passkey added or removed, the switch, a new hold, or what the account may see (changed()). */
	public static function alert_type( $router ) {
		if ( is_object( $router ) && method_exists( $router, 'register_type' ) ) {
			$router->register_type( self::ALERT, array(
				'label'            => __( 'Privacy View account changed', 'zorderz' ),
				'description'      => __( 'A passkey was added to or removed from an account in Privacy View, its "Require a passkey" switch changed, its sign-ins were held again, or what it may see changed. Every administrator gets it, and an email that cannot be turned off.', 'zorderz' ),
				'default_channels' => array( 'in_app', 'push' ),   // the email goes directly (tell()), so that no setting turns it off
				'source_plugin'    => 'zorderz',
				'category'         => 'system',
			) );
		}
	}

	/** An account's display name ('' when there is no such account). */
	private static function name_of( $uid ) {
		$u = (int) $uid > 0 && function_exists( 'get_userdata' ) ? get_userdata( (int) $uid ) : null;
		return $u && isset( $u->display_name ) ? (string) $u->display_name : '';
	}

	/** A time as this site writes dates and times. */
	private static function when( $t ) {
		$t = (int) $t;
		if ( $t <= 0 ) {
			return __( 'never', 'zorderz' );
		}
		if ( ! function_exists( 'wp_date' ) ) {
			return gmdate( 'Y-m-d H:i', $t ) . ' UTC';
		}
		$date = (string) get_option( 'date_format', '' );
		$time = (string) get_option( 'time_format', '' );
		return (string) wp_date( ( '' !== $date ? $date : 'j M Y' ) . ', ' . ( '' !== $time ? $time : 'g:i a' ), $t );
	}

	private static function page_url() {
		$page = class_exists( 'ZDZ_Privacy_View' ) ? ZDZ_Privacy_View::PAGE : 'zdz-privacy-view';
		return function_exists( 'admin_url' ) ? admin_url( 'admin.php?page=' . $page ) : '/wp-admin/admin.php?page=' . $page;
	}

	/**
	 * Tells every administrator what changed on an account in Privacy View, by whom, when and from where. A passkey added
	 * by whatever drives an administrator's signed-in browser cannot be told from a real one, so an add must never go
	 * unseen: the bell and push go through the alert router, where a person can turn a notice off, and the email is sent
	 * directly to each administrator's own address, where nothing on the site turns it off. Never told: an account in
	 * Privacy View, and the account the change is about. Fixed words, the two names, and where the administrator's
	 * session is. Each administrator's email and bell stand alone, so that one failing never stops the rest. Returns how
	 * many administrators something reached.
	 *
	 * $what: a sentence without its full stop ("Passkey 1 was added"). $advice: the closing sentence in place of the
	 * passkey one ('' for none). $by: who made the change, in place of the actor's name.
	 */
	private static function tell( $uid, $what, $actor, $where, $advice = null, $by = null ) {
		$uid = (int) $uid;
		if ( ! function_exists( 'get_users' ) ) {
			error_log( 'Zorderz passkey: account #' . $uid . ' changed; no administrator could be found to tell' ); // a notice that could not be given belongs in the site's log
			return 0;
		}
		$acct = self::name_of( $uid );
		$acct = '' !== $acct ? $acct : __( 'An account in Privacy View', 'zorderz' );
		$who  = null !== $by ? (string) $by : self::name_of( $actor );
		$who  = '' !== $who ? $who : __( 'an administrator', 'zorderz' );
		$when = self::when( self::now() );
		if ( '' !== $where ) {
			/* translators: 1: what changed ("Passkey 1 was added"), 2: the account, 3: who did it, 4: a date and time, 5: an address and a browser */
			$msg = sprintf( __( '%1$s for %2$s by %3$s, %4$s, from %5$s.', 'zorderz' ), $what, $acct, $who, $when, $where );
		} else {
			/* translators: 1: what changed ("Passkey 1 was added"), 2: the account, 3: who did it, 4: a date and time */
			$msg = sprintf( __( '%1$s for %2$s by %3$s, %4$s.', 'zorderz' ), $what, $acct, $who, $when );
		}
		$close = null === $advice
			? __( 'If that was not you or someone you know of, open Zorderz → Privacy View now: remove any passkey you did not add, and press "Hold every sign-in again".', 'zorderz' )
			: trim( (string) $advice );
		$msg  .= '' !== $close ? ' ' . $close : '';
		/* translators: 1: the account, 2: what changed ("Passkey 1 was added") */
		$title = sprintf( __( '%1$s: %2$s', 'zorderz' ), $acct, $what );
		$url   = self::page_url();
		$told  = 0;
		foreach ( (array) get_users( array( 'capability' => 'manage_options', 'fields' => array( 'ID', 'display_name' ) ) ) as $u ) {
			$id = (int) ( is_object( $u ) ? $u->ID : $u );
			if ( $id <= 0 || $id === $uid || self::in_privacy_view( $id ) || ( function_exists( 'user_can' ) && ! user_can( $id, 'manage_options' ) ) ) {
				continue;
			}
			$reached = self::email_admin( $id, $title, $msg . "\n\n" . $url );
			if ( class_exists( 'ZDZ_Alert_Router' ) ) {
				try {
					/* translators: 1: what changed ("Passkey 1 was added"), 2: who did it */
					$push    = sprintf( __( '%1$s by %2$s.', 'zorderz' ), $what, $who );
					$used    = ZDZ_Alert_Router::send( self::ALERT, $id, $title, $msg, array( 'plugin' => 'zorderz', 'source_id' => $uid, 'sender_id' => (int) $actor, 'url' => $url, 'push_body' => $push ) );
					$reached = $reached || ! empty( $used );   // an empty answer reached nobody
				} catch ( \Throwable $e ) {
					error_log( 'Zorderz passkey: the notice about account #' . $uid . ' to administrator #' . $id . ' failed (' . get_class( $e ) . ')' ); // a notice that could not be given belongs in the site's log
				}
			}
			$told += $reached ? 1 : 0;
		}
		return $told;
	}

	/** The email to one administrator's own address. True when the site handed it to its mailer. */
	private static function email_admin( $id, $title, $text ) {
		try {
			$u  = function_exists( 'get_user_by' ) ? get_user_by( 'id', (int) $id ) : null;
			$to = $u && isset( $u->user_email ) ? (string) $u->user_email : '';
			if ( ! function_exists( 'wp_mail' ) || ! is_email( $to ) ) {
				return false;
			}
			if ( wp_mail( $to, sprintf( '[%s] %s', self::site_name(), $title ), $text, array( 'Content-Type: text/plain; charset=UTF-8' ) ) ) {
				return true;
			}
			error_log( 'Zorderz passkey: the email about a Privacy View account to administrator #' . (int) $id . ' was not sent' ); // a notice that could not be given belongs in the site's log
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz passkey: the email about a Privacy View account to administrator #' . (int) $id . ' failed (' . get_class( $e ) . ')' ); // as above
		}
		return false;
	}

	/**
	 * Another kind of change to an account in Privacy View (what it may see), kept and told as a passkey change is: one
	 * line in the account's events, with whoever is signed in and where their session is, and every administrator told.
	 * $log: the event's words. $event: the notice's ("Aggregate figures was turned on"). $advice: its closing sentence
	 * ('' for none). This decides nothing and checks nobody's rights, and writes no row in the audit log: its callers do.
	 * $site true: the change may have been made with nobody signed in (cron, WP-CLI), and is then kept and told as made
	 * by the site; otherwise nobody signed in means nothing is kept or sent. Returns how many administrators were told.
	 */
	public static function changed( $uid, $log, $event, $advice = '', $site = false ) {
		$uid   = (int) $uid;
		$actor = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $uid <= 0 || ( $actor <= 0 && true !== $site ) || '' === trim( (string) $log ) || '' === trim( (string) $event ) ) {
			return 0;
		}
		$where = $actor > 0 ? self::where( self::admin_row( $actor )[1] ) : '';
		self::log( $uid, (string) $log, $actor, '', $where );
		return self::tell( $uid, (string) $event, $actor, $where, (string) $advice, $actor > 0 ? null : __( 'the site', 'zorderz' ) );
	}

	/* ================================================================== Zorderz -> Privacy View: the passkey section */

	/**
	 * May this person manage passkeys? An administrator signed in as themselves: never an account in Privacy View, the
	 * shared device, View As or Demo Mode. On a WordPress network an account belongs to every site of it, so there only a
	 * network administrator may.
	 */
	public static function may_manage( $actor = null ) {
		$me    = (int) get_current_user_id();
		$actor = null === $actor ? $me : (int) $actor;
		if ( $actor <= 0 || $actor !== $me || ! current_user_can( 'manage_options' ) || self::in_privacy_view( $actor ) ) {
			return false;
		}
		if ( function_exists( 'is_multisite' ) && is_multisite() && ! ( function_exists( 'is_super_admin' ) && is_super_admin( $actor ) ) ) {
			return false;
		}
		if ( class_exists( 'ZDZ_Signin_Routes' ) && method_exists( 'ZDZ_Signin_Routes', 'acting_ok' ) ) {
			return ZDZ_Signin_Routes::acting_ok( $actor );
		}
		return true;
	}

	/** Does the Privacy View gate on this site ask held() and let the two requests by? The switch is never turned on where nothing would hold. */
	public static function gate_asks() {
		return defined( 'ZDZ_Privacy_View::PK_AJAX' ) && ! array_diff( self::AJAX, (array) constant( 'ZDZ_Privacy_View::PK_AJAX' ) );
	}

	/** The accounts in Privacy View: the only ones a passkey can be required of. */
	private static function accounts() {
		if ( ! class_exists( 'ZDZ_Privacy_View' ) || ! function_exists( 'get_users' ) ) {
			return array();
		}
		$users = get_users( array( 'meta_key' => ZDZ_Privacy_View::META, 'meta_value' => '1', 'fields' => array( 'ID', 'display_name' ) ) ); // a handful of accounts, on one administrator's screen
		return array_values( array_filter( (array) $users, function ( $u ) {
			return is_object( $u ) && self::in_privacy_view( (int) $u->ID );
		} ) );
	}

	/** Why no passkey can be added or required from this screen now, as a sentence for the administrator ('' when it can). */
	private static function cannot() {
		$why = self::unusable();
		if ( 'address' === $why ) {
			return __( 'A passkey works only on a site whose address starts with https://, and this one\'s does not (Settings → General → Site Address).', 'zorderz' );
		}
		if ( 'library' === $why && ! function_exists( 'openssl_verify' ) ) {
			return __( 'This server\'s PHP has no OpenSSL extension, so no passkey can be checked. Ask the host to turn it on.', 'zorderz' );
		}
		if ( 'library' === $why && self::lib_foreign() ) {
			return __( 'Another plugin has loaded its own copy of the passkey library, so this one cannot be trusted and no passkey can be checked.', 'zorderz' );
		}
		if ( 'library' === $why ) {
			return __( 'The passkey library that comes with the theme is missing or has been changed, so no passkey can be checked. Install the theme again.', 'zorderz' );
		}
		$admin = strtolower( (string) parse_url( function_exists( 'admin_url' ) ? admin_url( '/' ) : '', PHP_URL_HOST ) );
		if ( $admin !== self::host() ) {
			/* translators: 1: the host name wp-admin opens at, 2: the site's own host name */
			return sprintf( __( 'wp-admin opens at %1$s, and the site itself at %2$s. A passkey works only at the address it was added at, so none can be added from here.', 'zorderz' ), $admin, self::host() );
		}
		if ( ! self::gate_asks() ) {
			return __( 'The Privacy View on this site cannot hold a sign-in. Update the theme.', 'zorderz' );
		}
		return '';
	}

	/**
	 * A press of one of the section's buttons: require, hold, remove. Returns a sentence for the notice ('' when nothing
	 * was pressed). Adding a passkey is admin_options() and admin_register(), from the section's script.
	 */
	public static function admin_post() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method || ! isset( $_POST['zdz_pk_do'], $_POST['zdz_pk_uid'] ) ) {
			return '';
		}
		$uid = is_scalar( $_POST['zdz_pk_uid'] ) ? (int) $_POST['zdz_pk_uid'] : 0;
		check_admin_referer( 'zdz_pk_admin_' . $uid );
		$do    = sanitize_key( wp_unslash( $_POST['zdz_pk_do'] ) );
		$on    = ! empty( $_POST['zdz_pk_on'] );
		$fp    = isset( $_POST['zdz_pk_key'] ) ? sanitize_key( wp_unslash( $_POST['zdz_pk_key'] ) ) : '';
		$actor = (int) get_current_user_id();
		if ( ! self::may_manage( $actor ) || $uid <= 0 || $uid === $actor || ! self::in_privacy_view( $uid ) ) {
			return __( 'Not changed: only an administrator, signed in as themselves, can do that, and only for an account in Privacy View.', 'zorderz' );
		}
		$cannot = 'require' === $do && $on ? self::cannot() : '';
		if ( '' !== $cannot ) {
			/* translators: %s: why */
			return sprintf( __( 'Not changed: the account would be held with no way to confirm. %s', 'zorderz' ), $cannot );
		}
		$where = self::where( self::admin_row( $actor )[1] );
		$event = '';   // the notice's words; '' when nothing changed
		$type  = '';   // the audit log's kind and words
		$words = '';
		$said  = (string) self::locked( $uid, function () use ( $uid, $do, $on, $fp, $actor, $where, &$event, &$type, &$words ) {
			switch ( $do ) {
				case 'require':
					if ( $on === self::required( $uid ) ) {
						return __( 'Nothing to change.', 'zorderz' );
					}
					if ( $on ) {
						update_user_meta( $uid, self::REQUIRED, '1' );
						self::new_round( $uid );
						$words = 'passkey required';
						$type  = 'passkey_required';
						$event = __( 'A passkey was made required', 'zorderz' );
						self::log( $uid, $words, $actor, '', $where );
						return __( 'A passkey is now required. Every sign-in the account has is held until a passkey confirms it.', 'zorderz' );
					}
					delete_user_meta( $uid, self::REQUIRED );
					self::forget();
					$words = 'passkey not required';
					$type  = 'passkey_not_required';
					$event = __( 'A passkey is no longer required', 'zorderz' );
					self::log( $uid, $words, $actor, '', $where );
					return __( 'A passkey is no longer required for this account.', 'zorderz' );
				case 'hold':
					// a new round without turning the switch off and on, which would leave every session unheld in between
					self::new_round( $uid );
					$words = 'every sign-in held again';
					$type  = 'passkey_held';
					$event = __( 'Every sign-in was held again', 'zorderz' );
					self::log( $uid, $words, $actor, '', $where );
					return __( 'Every sign-in the account has is held again until a passkey confirms it.', 'zorderz' );
				case 'remove':
					$creds = self::creds( $uid );
					if ( ! isset( $creds[ $fp ] ) ) {
						return __( 'That passkey is not on the account (already removed?).', 'zorderz' );
					}
					$n = (int) ( $creds[ $fp ]['n'] ?? 0 );
					unset( $creds[ $fp ] );
					update_user_meta( $uid, self::CREDS, $creds );
					self::new_round( $uid );   // every session passes again, with a passkey the account still has
					$words = 'removed passkey ' . $n;
					$type  = 'passkey_removed';
					/* translators: %d: the passkey's number on the account */
					$event = sprintf( __( 'Passkey %d was removed', 'zorderz' ), $n );
					self::log( $uid, $words, $actor, $fp, $where );
					$say = self::required( $uid ) ? __( 'Removed. Every sign-in the account has is held until a passkey confirms it again.', 'zorderz' ) : __( 'Removed.', 'zorderz' );
					return $say . ( $creds ? '' : ' ' . __( 'The account has no passkey now: add one to let it in.', 'zorderz' ) );
			}
			return __( 'That button was not understood.', 'zorderz' );
		}, __( 'The site is busy. Try again in a moment.', 'zorderz' ) );
		if ( '' !== $event ) {
			self::audit( $actor, $type, $uid, $words );
			self::tell( $uid, $event, $actor, $where );
		}
		return $said;
	}

	/** Every session the account has must pass again. Written under the lock, in a row of its own that no other write touches. */
	private static function new_round( $uid ) {
		update_user_meta( (int) $uid, self::EPOCH, self::epoch( $uid ) + 1 );
		self::forget();
	}

	/** How an event reads in the section. Words that are not one of this class's own (changed()) are shown as they are. */
	private static function event_text( array $l ) {
		$what  = (string) ( $l['what'] ?? '' );
		$fixed = array(
			'passed'                   => __( 'a sign-in was confirmed', 'zorderz' ),
			'held: five failed tries'  => __( 'a sign-in was held after five failed tries', 'zorderz' ),
			'passkey required'         => __( 'a passkey was made required', 'zorderz' ),
			'passkey not required'     => __( 'a passkey is no longer required', 'zorderz' ),
			'every sign-in held again' => __( 'every sign-in was held again', 'zorderz' ),
		);
		if ( isset( $fixed[ $what ] ) ) {
			return $fixed[ $what ];
		}
		if ( preg_match( '/\A(added|removed) passkey (\d+)\z/', $what, $m ) ) {
			/* translators: %d: the passkey's number on the account */
			return sprintf( 'added' === $m[1] ? __( 'passkey %d was added', 'zorderz' ) : __( 'passkey %d was removed', 'zorderz' ), (int) $m[2] );
		}
		if ( self::is_note( $l ) ) {
			/* translators: %s: a few fixed technical words, in parentheses */
			return sprintf( __( 'the page was out of date %s', 'zorderz' ), trim( substr( $what, strlen( self::NOTE_WHAT ) ) ) );
		}
		if ( preg_match( '/\A(failed|not added): ([a-z_]+)\z/', $what, $m ) ) {
			$say = self::sentences();
			$why = $say[ $m[2] ] ?? $m[2];
			/* translators: %s: the reason, a sentence */
			return sprintf( 'failed' === $m[1] ? __( 'an answer was refused. %s', 'zorderz' ) : __( 'a passkey was not added. %s', 'zorderz' ), $why );
		}
		return $what;
	}

	private static function event_line( array $l ) {
		$by   = (int) ( $l['by'] ?? 0 );
		$who  = self::name_of( $by );
		$who  = '' !== $who ? $who : ( $by > 0 ? '#' . $by : __( 'the account', 'zorderz' ) );
		$out  = self::when( $l['t'] ?? 0 ) . ': ' . self::event_text( $l ) . ' (' . $who . ')';
		$out .= ! empty( $l['key'] ) ? ' · ' . (string) $l['key'] : '';
		/* translators: %s: an address and a browser */
		$out .= ! empty( $l['where'] ) ? ' · ' . sprintf( __( 'from %s', 'zorderz' ), (string) $l['where'] ) : '';
		return $out;
	}

	/** One button of the section, as its own small form. $more: one more hidden field, name => value. */
	private static function button( $uid, $do, $label, array $more = array(), $primary = false ) {
		echo '<form method="post" style="display:inline-block;margin:0 .5em .5em 0">';
		wp_nonce_field( 'zdz_pk_admin_' . (int) $uid );
		echo '<input type="hidden" name="zdz_pk_uid" value="' . (int) $uid . '"><input type="hidden" name="zdz_pk_do" value="' . esc_attr( $do ) . '">';
		foreach ( $more as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		echo '<button class="button' . ( $primary ? ' button-primary' : '' ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/** The section on Zorderz -> Privacy View (ZDZ_Privacy_View::render() draws it). */
	public static function render_admin() {
		if ( ! current_user_can( 'manage_options' ) || self::in_privacy_view( (int) get_current_user_id() ) ) {
			return;
		}
		$said = self::admin_post();
		echo '<h2>' . esc_html__( 'Passkey sign-in', 'zorderz' ) . '</h2>';
		echo '<p>' . esc_html__( 'With "Require a passkey" on, an account\'s sign-in link or code is not enough: each sign-in is held on one page until a passkey confirms it. A person at the computer has to confirm, with its fingerprint, face or password check; a browser cannot do it alone. Only an administrator adds or removes a passkey, here, in their own browser. There are no recovery codes: if the computer is lost, remove its passkey and add a new one.', 'zorderz' ) . '</p>';
		if ( '' !== $said ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html( $said ) . '</p></div>';
		}
		$may    = self::may_manage();
		$cannot = self::cannot();
		if ( ! $may ) {
			echo '<p>' . esc_html__( 'Only an administrator signed in as themselves (not View As or Demo Mode; on a WordPress network, a network administrator) can change these.', 'zorderz' ) . '</p>';
		}
		if ( '' !== $cannot ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $cannot ) . '</p></div>';
		}
		$accounts = self::accounts();
		if ( ! $accounts ) {
			echo '<p>' . esc_html__( 'No account is in Privacy View. Turn it on for an account on its user profile first.', 'zorderz' ) . '</p>';
			return;
		}
		foreach ( $accounts as $u ) {
			self::render_account( (int) $u->ID, (string) $u->display_name, $may, $cannot );
		}
		if ( $may && '' === $cannot ) {
			wp_enqueue_script( 'zdz-passkey-admin-js', self::script_url( 'passkey-admin.js' ), array(), self::theme_version(), true );
			wp_add_inline_script( 'zdz-passkey-admin-js', 'window.zdzPkAdmin = ' . wp_json_encode( array( 'ajax' => admin_url( 'admin-ajax.php' ), 'site' => self::site_name(), 'words' => self::admin_words() ) ) . ';', 'before' );
		}
	}

	/** What the section's script says while a passkey is added. Its reply's own sentence is shown wherever there is one. */
	public static function admin_words() {
		return array(
			'asking'      => __( 'Asking this computer to make the passkey. Confirm there.', 'zorderz' ),
			'saving'      => __( 'Saving the passkey.', 'zorderz' ),
			'added'       => __( 'Added.', 'zorderz' ),
			'not_started' => __( 'The site did not start adding a passkey. Reload the page.', 'zorderz' ),
			'not_added'   => __( 'The passkey was not added. Try again.', 'zorderz' ),
			'cancelled'   => __( 'The computer did not confirm (cancelled, or it took too long). Try again.', 'zorderz' ),
			'already'     => __( 'This computer already holds a passkey for this account.', 'zorderz' ),
			'no_kind'     => __( 'This computer cannot make a passkey of a kind this site takes.', 'zorderz' ),
			'wrong_place' => __( 'This browser would not make a passkey for this address.', 'zorderz' ),
			'trouble'     => __( 'The browser could not make the passkey. Try again.', 'zorderz' ),
			'unsupported' => __( 'This browser cannot make a passkey.', 'zorderz' ),
			'offline'     => __( 'The site could not be reached. Try again.', 'zorderz' ),
		);
	}

	/** One account in the section: where it stands, its buttons, its passkeys and its events. */
	private static function render_account( $uid, $name, $may, $cannot ) {
		$req   = self::required( $uid );
		$creds = self::creds( $uid );
		if ( $req ) {
			$then = $creds ? __( 'Its sign-ins are held until a passkey confirms them.', 'zorderz' ) : __( 'It has no passkey yet, so it cannot get past the passkey page until one is added.', 'zorderz' );
		} else {
			$then = $creds ? __( 'Its passkeys are kept for when one is required again.', 'zorderz' ) : __( 'Add its passkey first, then require it.', 'zorderz' );
		}
		echo '<h3>' . esc_html( $name ) . '</h3>';
		echo '<p><strong>' . esc_html( $req ? __( 'A passkey is required.', 'zorderz' ) : __( 'Not required: this account signs in with its link or code alone.', 'zorderz' ) ) . '</strong> ' . esc_html( $then ) . '</p>';
		if ( $may ) {
			if ( $req ) {
				self::button( $uid, 'require', __( 'Stop requiring a passkey', 'zorderz' ) );
				self::button( $uid, 'hold', __( 'Hold every sign-in again', 'zorderz' ) );
			} elseif ( '' === $cannot ) {
				self::button( $uid, 'require', __( 'Require a passkey', 'zorderz' ), array( 'zdz_pk_on' => '1' ), (bool) $creds );
			}
			if ( '' === $cannot && count( $creds ) < self::MAX_CREDS ) {
				echo '<div class="zdz-pk-admin" style="margin:.25em 0 .75em"><button type="button" class="button' . ( $creds ? '' : ' button-primary' ) . '" data-pk-admin="' . (int) $uid . '" data-nonce="' . esc_attr( wp_create_nonce( 'zdz_pk_admin_' . $uid ) ) . '">' . esc_html__( 'Add a passkey', 'zorderz' ) . '</button>'
					. ' <span class="zdz-pk-admin-status" role="status" aria-live="polite"></span>'
					. '<p class="description">' . esc_html__( 'Press this on the computer the account signs in from, in a browser that only you control: not the account\'s own window, and not a browser an Ai extension or a remote-control tool is connected to, because whatever drives this page could add a passkey of its own. The passkey has to be one the account\'s browser on that computer can use: one saved to the computer, or to a keychain or password manager that both browsers use. Every administrator is told of every change here.', 'zorderz' ) . '</p></div>';
			}
		}
		echo '<table class="widefat striped" style="max-width:56em;margin-top:.5em"><thead><tr><th>' . esc_html__( 'Passkey', 'zorderz' ) . '</th><th>' . esc_html__( 'Added', 'zorderz' ) . '</th><th>' . esc_html__( 'Last used', 'zorderz' ) . '</th><th></th></tr></thead><tbody>';
		if ( ! $creds ) {
			echo '<tr><td colspan="4">' . esc_html__( 'None.', 'zorderz' ) . '</td></tr>';
		}
		foreach ( $creds as $fp => $c ) {
			$by = self::name_of( (int) ( $c['by'] ?? 0 ) );
			/* translators: 1: the passkey's number on the account, 2: a short code that identifies it */
			echo '<tr><td>' . esc_html( sprintf( __( 'Passkey %1$d · %2$s', 'zorderz' ), (int) ( $c['n'] ?? 0 ), substr( (string) $fp, 0, 8 ) ) );
			if ( ! empty( $c['synced'] ) ) {
				echo ' ' . esc_html__( '(synced: its keychain can copy it to the same person\'s other devices)', 'zorderz' );
			}
			if ( ! empty( $c['suspect'] ) ) {
				/* translators: %s: a date and time */
				echo '<br><strong>' . esc_html( sprintf( __( 'On %s its counter did not go up, so it may have been copied: remove it unless you know why.', 'zorderz' ), self::when( $c['suspect'] ) ) ) . '</strong>';
			}
			/* translators: 1: a date and time, 2: a person's name */
			$added = '' !== $by ? sprintf( __( '%1$s (by %2$s)', 'zorderz' ), self::when( $c['added'] ?? 0 ), $by ) : self::when( $c['added'] ?? 0 );
			echo '</td><td>' . esc_html( $added ) . '</td><td>' . esc_html( self::when( $c['used'] ?? 0 ) ) . '</td><td>';
			if ( $may ) {
				self::button( $uid, 'remove', __( 'Remove', 'zorderz' ), array( 'zdz_pk_key' => (string) $fp ) );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		self::render_events( $uid );
	}

	/** The account's passkey events, newest first, with the failed tries apart from the rest. */
	private static function render_events( $uid ) {
		$log = get_user_meta( (int) $uid, self::LOG, true );
		$log = array_values( array_filter( is_array( $log ) ? $log : array(), 'is_array' ) );
		if ( ! $log ) {
			return;
		}
		$bad = array_values( array_filter( $log, array( __CLASS__, 'is_failure' ) ) );
		$ok  = array_values( array_filter( $log, function ( $l ) {
			return ! self::is_failure( $l );
		} ) );
		echo '<details style="margin:.75em 0 1.5em"><summary>' . esc_html__( 'Recent passkey events', 'zorderz' ) . '</summary><ul>';
		foreach ( array_reverse( array_slice( $ok, -20 ) ) as $l ) {
			echo '<li>' . esc_html( self::event_line( $l ) ) . '</li>';
		}
		echo '</ul>';
		if ( $bad ) {
			/* translators: %d: how many */
			echo '<p>' . esc_html( sprintf( __( 'Failed tries (the latest %d):', 'zorderz' ), count( $bad ) ) ) . '</p><ul>';
			foreach ( array_reverse( $bad ) as $l ) {
				echo '<li>' . esc_html( self::event_line( $l ) ) . '</li>';
			}
			echo '</ul>';
		}
		echo '</details>';
	}
}
