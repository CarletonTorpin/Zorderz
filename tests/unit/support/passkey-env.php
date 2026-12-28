<?php
/**
 * What the passkey cases (passkey-cases.php) run on, in a PHP process of their own.
 *
 * The passkey hold leans on parts of WordPress whose exact shape matters: the session store and its rows, the four
 * pieces of a sign-in cookie, how a nonce is made (the half-day tick, the action, the account, the session token), and
 * the sign-out address, which comes back already escaped. They are written here the way WordPress writes them. The rest
 * comes from the shared stand-ins (bootstrap-unit.php, signin-test-doubles.php), and every Zorderz class is the real one.
 *
 * ZDZ_Test_Passkey_Authenticator is a software authenticator: it makes keys and answers the way a computer does, so a
 * case can also answer wrongly in one exact way. Keys are made fresh on every run.
 *
 * @package Zorderz\Tests
 */

error_reporting( E_ALL & ~E_DEPRECATED );

define( 'LOGGED_IN_COOKIE', 'wordpress_logged_in_example' );
define( 'AUTH_COOKIE', 'wordpress_example' );
define( 'SECURE_AUTH_COOKIE', 'wordpress_sec_example' );
define( 'DB_NAME', 'example' );

/** The one clock: sessions, nonces, challenges and events all read it. */
final class ZDZ_Test_Passkey_Clock {
	const START = 1794550000;
	public static $now = self::START;
}

/* ── hooks that really run (the shared stand-ins' add_filter() keeps nothing) ─────────────────────────────────────── */

function add_filter( $hook, $fn, $priority = 10, $args = 1 ) {
	$GLOBALS['zdz_test_pk_hooks'][ $hook ][ (int) $priority ][] = array( $fn, (int) $args );
	return true;
}
function add_action( $hook, $fn, $priority = 10, $args = 1 ) {
	return add_filter( $hook, $fn, $priority, $args );
}
function apply_filters( $hook, $value = null, ...$more ) {
	$hooks = $GLOBALS['zdz_test_pk_hooks'][ $hook ] ?? array();
	ksort( $hooks );
	foreach ( $hooks as $row ) {
		foreach ( $row as $h ) {
			$value = call_user_func_array( $h[0], array_slice( array_merge( array( $value ), $more ), 0, $h[1] ) );
		}
	}
	if ( isset( $GLOBALS['zdz_test_filters'][ $hook ] ) ) {
		$value = call_user_func_array( $GLOBALS['zdz_test_filters'][ $hook ], array_merge( array( $value ), $more ) );
	}
	return $value;
}
function do_action( $hook, ...$args ) {
	$hooks = $GLOBALS['zdz_test_pk_hooks'][ $hook ] ?? array();
	ksort( $hooks );
	foreach ( $hooks as $row ) {
		foreach ( $row as $h ) {
			call_user_func_array( $h[0], array_slice( $args, 0, $h[1] ) );
		}
	}
}

/* ── accounts and sessions ────────────────────────────────────────────────────────────────────────────────────────── */

class WP_User {
	public $ID           = 0;
	public $roles        = array();
	public $user_email   = '';
	public $display_name = '';
	public $user_login   = '';

	/** WordPress's lookup that needs no plugin: a login is found in any letter case, as MySQL compares it. */
	public static function get_data_by( $field, $value ) {
		foreach ( (array) ( $GLOBALS['zdz_test_users'] ?? array() ) as $u ) {
			if ( ( 'id' === $field && (int) $u->ID === (int) $value ) || ( 'login' === $field && '' !== (string) $value && 0 === strcasecmp( (string) $u->user_login, (string) $value ) ) ) {
				return (object) array( 'ID' => (int) $u->ID, 'user_login' => (string) $u->user_login );
			}
		}
		return false;
	}
}

/** WordPress's session store as it keeps it: rows in the account's own meta, keyed by the token's SHA-256. */
class WP_Session_Tokens {
	private $uid;
	private function __construct( $uid ) {
		$this->uid = (int) $uid;
	}
	public static function get_instance( $uid ) {
		return new self( $uid );
	}
	private static function key( $token ) {
		return hash( 'sha256', (string) $token );
	}
	private function live( $row ) {
		return is_array( $row ) && (int) ( $row['expiration'] ?? 0 ) >= ZDZ_Test_Passkey_Clock::$now;
	}
	public function get( $token ) {
		$row = $GLOBALS['zdz_test_user_meta'][ $this->uid ]['session_tokens'][ self::key( $token ) ] ?? null;
		return $this->live( $row ) ? $row : null;
	}
	public function update( $token, $row ) {
		$GLOBALS['zdz_test_user_meta'][ $this->uid ]['session_tokens'][ self::key( $token ) ] = $row;
	}
	public function get_all() {
		return array_values( array_filter( (array) ( $GLOBALS['zdz_test_user_meta'][ $this->uid ]['session_tokens'] ?? array() ), array( $this, 'live' ) ) );
	}
	/** What signing in does: a new row, handed through attach_session_information, and its token. */
	public function create( $expiration ) {
		$row               = apply_filters( 'attach_session_information', array(), $this->uid );
		$row['expiration'] = $expiration;
		$row['ip']         = $GLOBALS['zdz_test_pk_ip'] ?? '203.0.113.10';
		$row['ua']         = $GLOBALS['zdz_test_pk_ua'] ?? 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
		$row['login']      = ZDZ_Test_Passkey_Clock::$now;
		$token             = bin2hex( random_bytes( 21 ) ) . 'x';
		$this->update( $token, $row );
		return $token;
	}
}

function wp_get_session_token() {
	$c = $_COOKIE[ LOGGED_IN_COOKIE ] ?? '';
	$p = is_string( $c ) ? explode( '|', $c ) : array();
	return 4 === count( $p ) ? $p[2] : '';
}

/* ── nonces and addresses, as WordPress makes them ────────────────────────────────────────────────────────────────── */

function wp_hash( $data, $scheme = 'auth', $algo = 'md5' ) {
	return hash_hmac( $algo, (string) $data, 'zorderz-unit-test-' . $scheme . '-0123456789abcdef' );
}
function wp_nonce_tick( $action = -1 ) {
	return ceil( ZDZ_Test_Passkey_Clock::$now / ( 86400 / 2 ) );
}
function wp_create_nonce( $action = -1 ) {
	$uid = get_current_user_id();
	$uid = $uid ? $uid : apply_filters( 'nonce_user_logged_out', $uid, $action );
	return substr( wp_hash( wp_nonce_tick( $action ) . '|' . $action . '|' . $uid . '|' . wp_get_session_token(), 'nonce' ), -12, 10 );
}
function wp_verify_nonce( $nonce, $action = -1 ) {
	$uid = get_current_user_id();
	$uid = $uid ? $uid : apply_filters( 'nonce_user_logged_out', $uid, $action );
	foreach ( array( 1 => 0, 2 => 1 ) as $answer => $back ) {
		$want = substr( wp_hash( ( wp_nonce_tick( $action ) - $back ) . '|' . $action . '|' . $uid . '|' . wp_get_session_token(), 'nonce' ), -12, 10 );
		if ( '' !== (string) $nonce && hash_equals( $want, (string) $nonce ) ) {
			return $answer;
		}
	}
	return false;
}
function check_admin_referer( $action = -1, $arg = '_wpnonce' ) {
	if ( ! wp_verify_nonce( (string) ( $_REQUEST[ $arg ] ?? '' ), $action ) ) {
		throw new ZDZ_Test_Passkey_Stop( 'nonce' );   // WordPress ends the request here
	}
	return 1;
}
function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $echo = true ) {
	$h = '<input type="hidden" name="' . $name . '" value="' . wp_create_nonce( $action ) . '">';
	if ( $echo ) {
		echo $h;
	}
	return $h;
}
/** WordPress's own shape: the address comes back already escaped for HTML ("&amp;"). */
function wp_logout_url( $redirect = '' ) {
	$u = site_url( '/wp-login.php' ) . '?action=logout' . ( '' !== (string) $redirect ? '&redirect_to=' . urlencode( (string) $redirect ) : '' );
	return htmlspecialchars( $u . '&_wpnonce=' . wp_create_nonce( 'log-out' ), ENT_QUOTES );
}
function admin_url( $path = '' ) {
	return rtrim( (string) ( $GLOBALS['zdz_test_pk_admin'] ?? home_url() ), '/' ) . '/wp-admin/' . ltrim( (string) $path, '/' );
}
function get_template_directory_uri() {
	return home_url( '/wp-content/themes/zorderz' );
}
function esc_url( $url ) {
	return htmlspecialchars( preg_match( '#^(https?:)?/#i', (string) $url ) ? (string) $url : '', ENT_QUOTES );
}
function wp_date( $format, $t = null ) {
	return gmdate( $format, null === $t ? ZDZ_Test_Passkey_Clock::$now : (int) $t );
}

/* ── replies end the request: here they are caught ────────────────────────────────────────────────────────────────── */

class ZDZ_Test_Passkey_Stop extends RuntimeException {
	public $data = array();
	public static function with( $what, array $data ) {
		$e       = new self( $what );
		$e->data = $data;
		return $e;
	}
}
function wp_send_json_error( $data = null, $status = 200 ) {
	throw ZDZ_Test_Passkey_Stop::with( 'json_error', array( 'status' => $status, 'data' => $data ) );
}
function wp_die( $message = '', $title = '', $args = array() ) {
	throw ZDZ_Test_Passkey_Stop::with( 'die', array( 'status' => $args['response'] ?? 500, 'data' => $message ) );
}

/* ── a WordPress network, a script queue ──────────────────────────────────────────────────────────────────────────── */

function is_multisite() {
	return isset( $GLOBALS['zdz_test_pk_network'] );
}
function is_super_admin( $uid = 0 ) {
	return in_array( (int) $uid, (array) ( $GLOBALS['zdz_test_pk_network'] ?? array() ), true );
}
function wp_enqueue_script( $handle, $src = '', $deps = array(), $ver = false, $footer = false ) {
	$GLOBALS['zdz_test_pk_scripts'][ $handle ]['src'] = $src;
}
function wp_add_inline_script( $handle, $js, $where = 'after' ) {
	$GLOBALS['zdz_test_pk_scripts'][ $handle ][ $where ] = $js;
}

$zdz_test_pk_root = dirname( __DIR__, 3 );
require $zdz_test_pk_root . '/tests/bootstrap-unit.php';
require $zdz_test_pk_root . '/tests/unit/signin-test-doubles.php';
require_once $zdz_test_pk_root . '/tests/unit/support/privacy-view-gate-doubles.php';
if ( ! class_exists( 'ZDZ_Business_Profile' ) ) {
	require_once $zdz_test_pk_root . '/zorderz/inc/class-zdz-business-profile.php';
}
require_once $zdz_test_pk_root . '/zorderz/inc/class-zdz-passkey.php';

/** The shared database, plus the one question the early gate asks (ZDZ_Passkey::early_uids()). */
final class ZDZ_Test_Passkey_DB extends ZDZ_Test_Signin_DB {
	public $users       = 'wp_users';
	public $silent      = false;       // the database does not answer
	public $asked       = array();     // each question, as sent
	public $lock_answer = null;        // what GET_LOCK answers, when it is neither 0 nor 1
	public $many        = 0;           // this many more accounts than there are

	public function get_var( $sql ) {
		if ( null !== $this->lock_answer && false !== strpos( (string) $sql, 'GET_LOCK(' ) ) {
			return $this->lock_answer;
		}
		return parent::get_var( $sql );
	}

	/** Like MySQL on WordPress's usual collation, a question holding bytes that are not UTF-8 is refused with an error. */
	public function get_results( $sql, $out = null ) {
		if ( false === strpos( (string) $sql, "'zdz_pk_required'" ) ) {
			return parent::get_results( $sql, $out );
		}
		$this->asked[] = (string) $sql;
		if ( $this->silent || ! mb_check_encoding( (string) $sql, 'UTF-8' ) ) {
			$this->last_error = 'no answer';
			return array();
		}
		$rows = array();
		foreach ( (array) ( $GLOBALS['zdz_test_user_meta'] ?? array() ) as $id => $meta ) {
			$u = WP_User::get_data_by( 'id', $id );
			if ( $u && '1' === (string) ( $meta['zdz_pk_required'] ?? '' ) ) {
				$rows[] = array( 'id' => (string) $id, 'login' => $u->user_login );
			}
		}
		for ( $i = 0; $i < $this->many; $i++ ) {
			$rows[] = array( 'id' => (string) ( 1000 + $i ), 'login' => 'example' . $i );
		}
		return $rows;
	}
}

/** Bytes, for the CBOR writer (a plain PHP string is text there). */
final class ZDZ_Test_Passkey_Bytes {
	public $b;
	public function __construct( $b ) {
		$this->b = (string) $b;
	}
}

final class ZDZ_Test_Passkey_Authenticator {
	const HOST   = 'app.example.com';
	const ORIGIN = 'https://app.example.com';

	public $key;
	public $id;
	public $count  = 0;
	public $handle = '';
	private $cose;

	/** $kind: 'es256' (P-256), 'rs256' (RSA of $bits). */
	public function __construct( $kind = 'es256', $count = 0, $bits = 2048 ) {
		$this->id    = random_bytes( 20 );
		$this->count = (int) $count;
		if ( 'rs256' === $kind ) {
			$this->key  = openssl_pkey_new( array( 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => $bits ) );
			$d          = openssl_pkey_get_details( $this->key );
			$this->cose = self::rsa_cose( $d['rsa']['n'], $d['rsa']['e'] );
			return;
		}
		$this->key  = openssl_pkey_new( array( 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1' ) );
		$d          = openssl_pkey_get_details( $this->key );
		$this->cose = self::ec_cose( $d['ec']['x'], $d['ec']['y'] );
	}

	public static function ec_cose( $x, $y, $crv = 1, $alg = -7 ) {
		return self::cbor( array( 1 => 2, 3 => $alg, -1 => $crv, -2 => new ZDZ_Test_Passkey_Bytes( str_pad( $x, 32, "\0", STR_PAD_LEFT ) ), -3 => new ZDZ_Test_Passkey_Bytes( str_pad( $y, 32, "\0", STR_PAD_LEFT ) ) ) );
	}
	public static function rsa_cose( $n, $e ) {
		return self::cbor( array( 1 => 3, 3 => -257, -1 => new ZDZ_Test_Passkey_Bytes( $n ), -2 => new ZDZ_Test_Passkey_Bytes( $e ) ) );
	}

	private static function head( $major, $n ) {
		if ( $n < 24 ) {
			return chr( ( $major << 5 ) | $n );
		}
		if ( $n < 256 ) {
			return chr( ( $major << 5 ) | 24 ) . chr( $n );
		}
		return chr( ( $major << 5 ) | 25 ) . pack( 'n', $n );
	}
	public static function cbor( $v ) {
		if ( is_int( $v ) ) {
			return $v >= 0 ? self::head( 0, $v ) : self::head( 1, -1 - $v );
		}
		if ( $v instanceof ZDZ_Test_Passkey_Bytes ) {
			return self::head( 2, strlen( $v->b ) ) . $v->b;
		}
		if ( is_string( $v ) ) {
			return self::head( 3, strlen( $v ) ) . $v;
		}
		$out = self::head( 5, count( $v ) );
		foreach ( $v as $k => $x ) {
			$out .= self::cbor( $k ) . self::cbor( $x );
		}
		return $out;
	}

	private static function client( $type, $challenge, $origin, array $more ) {
		$b64 = rtrim( strtr( base64_encode( $challenge ), '+/', '-_' ), '=' );
		return json_encode( $more + array( 'type' => $type, 'challenge' => $b64, 'origin' => $origin, 'crossOrigin' => false ), JSON_UNESCAPED_SLASHES );
	}

	/** navigator.credentials.create(), as the two posted fields. $o changes one thing: flags, host, origin, type, cose, fmt, more (client data). */
	public function create( $challenge_hex, array $o = array() ) {
		$auth   = hash( 'sha256', $o['host'] ?? self::HOST, true ) . chr( $o['flags'] ?? 0x45 ) . pack( 'N', $this->count ) . str_repeat( "\0", 16 )
			. pack( 'n', strlen( $this->id ) ) . $this->id . ( $o['cose'] ?? $this->cose );
		$client = self::client( $o['type'] ?? 'webauthn.create', (string) hex2bin( $challenge_hex ), $o['origin'] ?? self::ORIGIN, $o['more'] ?? array() );
		return array(
			'pk_client' => bin2hex( $client ),
			'pk_att'    => bin2hex( self::cbor( array( 'fmt' => $o['fmt'] ?? 'none', 'attStmt' => array(), 'authData' => new ZDZ_Test_Passkey_Bytes( $auth ) ) ) ),
		);
	}

	/** navigator.credentials.get(), as the five posted fields. $o changes one thing: flags, host, origin, type, more, count, id, key, user. */
	public function get( $challenge_hex, array $o = array() ) {
		$auth   = hash( 'sha256', $o['host'] ?? self::HOST, true ) . chr( $o['flags'] ?? 0x05 ) . pack( 'N', $o['count'] ?? $this->count );
		$client = self::client( $o['type'] ?? 'webauthn.get', (string) hex2bin( $challenge_hex ), $o['origin'] ?? self::ORIGIN, $o['more'] ?? array() );
		openssl_sign( $auth . hash( 'sha256', $client, true ), $sig, $o['key'] ?? $this->key, OPENSSL_ALGO_SHA256 );
		return array(
			'pk_id'     => bin2hex( $o['id'] ?? $this->id ),
			'pk_client' => bin2hex( $client ),
			'pk_auth'   => bin2hex( $auth ),
			'pk_sig'    => bin2hex( $sig ),
			'pk_user'   => $o['user'] ?? $this->handle,
		);
	}
}
