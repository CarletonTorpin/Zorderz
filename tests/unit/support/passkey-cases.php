<?php
/**
 * The passkey cases: an account in Privacy View confirms its sign-in with a passkey (ZDZ_Passkey), and what goes with
 * it (the code emails, the sign-in and sign-out rows of the audit log).
 *
 * Run by PasskeyTest.php, which shows each case as a test of its own. By hand:
 *   php tests/unit/support/passkey-cases.php            every case, a line each
 *   php tests/unit/support/passkey-cases.php <words>    the cases whose name holds these words
 *
 * They run in one PHP process of their own (passkey-env.php). A case that needs the Privacy View gate to hold a
 * session is skipped, and says so, where the gate has no such hold.
 *
 * @package Zorderz\Tests
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}
require __DIR__ . '/passkey-env.php';

const PK_ADMIN   = 1;    // Morgan Example, an administrator
const PK_ADMIN_2 = 2;    // Robin Sample, another
const PK_ACCOUNT = 3;    // Devin Example, an account in Privacy View
const PK_SECOND  = 4;    // Blake Sample, a second account in Privacy View
const PK_PERSON  = 11;   // Alex Example, neither

class ZDZ_Test_Passkey_Failed extends Exception {}
class ZDZ_Test_Passkey_Skipped extends Exception {}

$zdz_test_pk_cases = array();
function pk_case( $name, callable $fn ) {
	$GLOBALS['zdz_test_pk_cases'][ $name ] = $fn;
}
function pk_show( $v ) {
	return is_string( $v ) ? '"' . substr( $v, 0, 400 ) . '"' : substr( (string) json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR ), 0, 400 );
}
function pk_same( $want, $got, $what ) {
	if ( $want !== $got ) {
		throw new ZDZ_Test_Passkey_Failed( $what . ': expected ' . pk_show( $want ) . ', got ' . pk_show( $got ) );
	}
}
function pk_yes( $is, $what ) {
	if ( true !== (bool) $is ) {
		throw new ZDZ_Test_Passkey_Failed( $what );
	}
}
function pk_has( $needle, $text, $what ) {
	pk_yes( false !== strpos( (string) $text, (string) $needle ), $what . ' (wanted ' . pk_show( $needle ) . ' in ' . pk_show( $text ) . ')' );
}
function pk_lacks( $needle, $text, $what ) {
	pk_yes( false === strpos( (string) $text, (string) $needle ), $what . ' (found ' . pk_show( $needle ) . ')' );
}
function pk_needs_gate() {
	if ( ! ZDZ_Passkey::gate_asks() ) {
		throw new ZDZ_Test_Passkey_Skipped( 'the Privacy View gate here has no passkey hold' );
	}
}

/* ── the world of one case ────────────────────────────────────────────────────────────────────────────────────────── */

function pk_reset() {
	ZDZ_Test_Kpv_Request::reset();
	zdz_test_signin_reset();
	$GLOBALS['wpdb'] = new ZDZ_Test_Passkey_DB();
	zdz_test_signin_people();
	zdz_test_signin_user( PK_SECOND, 'blake@example.com', 'Blake Sample', array( 'zdz_owner' ) );
	$GLOBALS['zdz_test_user_meta'][ PK_SECOND ]['zdz_privacy_view'] = '1';
	$GLOBALS['zdz_test_options']['blogname']                        = 'Example Co';
	$GLOBALS['zdz_test_pk_scripts']                                 = array();
	unset( $GLOBALS['zdz_test_pk_network'], $GLOBALS['zdz_test_pk_admin'], $GLOBALS['zdz_test_home'], $GLOBALS['zdz_test_pk_ip'], $GLOBALS['zdz_test_pk_ua'], $GLOBALS['zdz_pv_gate_names'] );
	$_COOKIE  = array();
	$_REQUEST = array();
	ZDZ_Business_Profile::flush();
	ZDZ_Test_Passkey_Clock::$now = ZDZ_Test_Passkey_Clock::START;
	ZDZ_Passkey::$clock          = function () { return ZDZ_Test_Passkey_Clock::$now; };
	ZDZ_Passkey::$halt           = null;
	ZDZ_Passkey::$lib_dir        = null;
	ZDZ_Passkey::forget();
	ZDZ_Test_Kpv_Request::set( 'started', true );   // no output filter over this script's own output
	if ( property_exists( 'ZDZ_Privacy_View', 'signin_seen' ) ) {
		ZDZ_Test_Kpv_Request::set( 'signin_seen', null );
	}
}
function pk_later( $seconds ) {
	ZDZ_Test_Passkey_Clock::$now += $seconds;
	ZDZ_Passkey::forget();
}
function pk_meta( $uid, $key ) {
	return $GLOBALS['zdz_test_user_meta'][ $uid ][ $key ] ?? null;
}
function pk_private( $method, ...$args ) {
	$m = new ReflectionMethod( 'ZDZ_Passkey', $method );
	$m->setAccessible( true );
	return $m->invoke( null, ...$args );
}
/** "Require a passkey" on, as the section's button leaves it. */
function pk_require( $uid = PK_ACCOUNT ) {
	$GLOBALS['zdz_test_user_meta'][ $uid ]['zdz_pk_required'] = '1';
	ZDZ_Passkey::forget();
}
function pk_cookie( $token, $uid ) {
	return WP_User::get_data_by( 'id', $uid )->user_login . '|' . ( ZDZ_Test_Passkey_Clock::$now + 86400 ) . '|' . $token . '|' . str_repeat( 'a', 64 );
}
/** Puts a session's cookies on the request, and nobody else's. */
function pk_with( $token, $uid = PK_ACCOUNT, array $names = array( LOGGED_IN_COOKIE, SECURE_AUTH_COOKIE ) ) {
	$_COOKIE = array();
	foreach ( $names as $n ) {
		$_COOKIE[ $n ] = pk_cookie( $token, $uid );
	}
	zdz_test_signin_as( $uid );
	ZDZ_Passkey::forget();
	return $token;
}
/** A sign-in: a new session, its cookies on the request. Its token. */
function pk_sign_in( $uid = PK_ACCOUNT ) {
	return pk_with( WP_Session_Tokens::get_instance( $uid )->create( ZDZ_Test_Passkey_Clock::$now + 14 * 86400 ), $uid );
}
function pk_row( $token, $uid = PK_ACCOUNT ) {
	return WP_Session_Tokens::get_instance( $uid )->get( $token );
}
/** The one reply $fn ends the request with: [ kind, status, body ]. */
function pk_reply( callable $fn ) {
	$got               = array();
	ZDZ_Passkey::$halt = function ( $kind, $status, $body ) use ( &$got ) {
		$got[] = array( $kind, $status, $body );
	};
	try {
		$fn();
	} finally {
		ZDZ_Passkey::$halt = null;
	}
	pk_same( 1, count( $got ), 'the request ends with one reply' );
	return $got[0];
}
/** The held page: [ status, html ]. */
function pk_page( $uid = PK_ACCOUNT ) {
	$r = pk_reply( function () use ( $uid ) { ZDZ_Passkey::serve( $uid, 'front' ); } );
	pk_same( 'page', $r[0], 'the home address answers with a page' );
	return array( $r[1], $r[2] );
}
function pk_attr( $html, $name ) {
	return preg_match( '/<main\b[^>]*\b' . $name . '="([^"]*)"/', $html, $m ) ? html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' ) : null;
}
/** One of the held session's two requests, with the page's own token: the reply's data ('why' on a refusal), and 'ok', 'status'. */
function pk_send( $action, array $fields = array(), $nonce = null, $uid = PK_ACCOUNT ) {
	$_POST = array( 'action' => $action, 'nonce' => null === $nonce ? pk_attr( pk_page( $uid )[1], 'data-nonce' ) : $nonce ) + $fields;
	$r     = pk_reply( function () use ( $uid ) { ZDZ_Passkey::serve( $uid, 'ajax' ); } );
	$_POST = array();
	pk_same( 'json', $r[0], 'a request answers with JSON' );
	return $r[2]['data'] + array( 'ok' => $r[2]['success'], 'status' => $r[1] );
}
/** The page's button, pressed, and the computer's answer ($o: what is wrong with it). */
function pk_confirm( ZDZ_Test_Passkey_Authenticator $a, array $o = array(), array $fields = array() ) {
	$r = pk_send( 'zdz_pk_options' );
	pk_same( true, $r['ok'], 'a challenge is given: ' . pk_show( $r ) );
	return pk_send( 'zdz_pk_verify', $fields + $a->get( $r['challenge_token'], $o ) );
}
/** An administrator's request, in their own browser and session. */
function pk_admin_send( $action, array $fields = array(), $uid = PK_ACCOUNT, $nonce = null ) {
	$_POST = array( 'action' => $action, 'zdz_pk_uid' => (string) $uid, 'nonce' => null === $nonce ? wp_create_nonce( 'zdz_pk_admin_' . $uid ) : $nonce ) + $fields;
	$r     = pk_reply( function () use ( $action ) { do_action( 'wp_ajax_' . $action ); } );
	$_POST = array();
	return $r[2]['data'] + array( 'ok' => $r[2]['success'], 'status' => $r[1] );
}
/** An administrator adds $a's passkey for the account ($o: what is wrong with it); the browser is then as it was. */
function pk_add( ZDZ_Test_Passkey_Authenticator $a, array $o = array(), $uid = PK_ACCOUNT, $admin = PK_ADMIN ) {
	$was = array( $_COOKIE, get_current_user_id() );
	pk_sign_in( $admin );
	$r = pk_admin_send( 'zdz_pk_admin_options', array(), $uid );
	if ( $r['ok'] ) {
		$a->handle = $r['user_id'];
		$r         = pk_admin_send( 'zdz_pk_admin_register', $a->create( $r['challenge_token'], $o ), $uid );
	}
	list( $_COOKIE, $now ) = $was;
	zdz_test_signin_as( $now );
	ZDZ_Passkey::forget();
	return $r;
}
/** The usual start: the account has one passkey, a passkey is required, and it has just signed in. [ authenticator, token ] */
function pk_ready( $kind = 'es256', $count = 0 ) {
	$a = new ZDZ_Test_Passkey_Authenticator( $kind, $count );
	pk_same( true, pk_add( $a )['ok'], 'an administrator adds the passkey' );
	pk_require();
	return array( $a, pk_sign_in() );
}
function pk_events( $uid = PK_ACCOUNT ) {
	return array_column( (array) pk_meta( $uid, 'zdz_pk_log' ), 'what' );
}
/** The audit log's rows of these kinds: [ who, kind, words ]. */
function pk_audit( ...$kinds ) {
	$out = array();
	foreach ( $GLOBALS['wpdb']->written as $w ) {
		if ( 'insert' === $w[0] && 'zdz_audit_log' === substr( (string) $w[1], -13 ) && in_array( $w[2]['action_type'], $kinds, true ) ) {
			$out[] = array( (int) $w[2]['user_id'], $w[2]['action_type'], $w[2]['action_detail'] );
		}
	}
	return $out;
}
function pk_mails( $to = null ) {
	return array_values( array_filter( (array) ( $GLOBALS['zdz_test_signin_mail'] ?? array() ), function ( $m ) use ( $to ) { return null === $to || $m['to'] === $to; } ) );
}
/** The section of Zorderz -> Privacy View, as the signed-in person sees it. $post: a button's form. */
function pk_section( array $post = array() ) {
	$_POST                     = $post;
	$_REQUEST                  = $post;
	$_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
	ob_start();
	try {
		ZDZ_Passkey::render_admin();
	} finally {
		$html                      = (string) ob_get_clean();
		$_POST                     = array();
		$_REQUEST                  = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';
	}
	return $html;
}
function pk_press( $do, array $more = array(), $uid = PK_ACCOUNT ) {
	return pk_section( array( 'zdz_pk_do' => $do, 'zdz_pk_uid' => (string) $uid, '_wpnonce' => wp_create_nonce( 'zdz_pk_admin_' . $uid ) ) + $more );
}
function pk_notice( $html ) {
	return preg_match( '/<div class="notice notice-info inline"><p>(.*?)<\/p>/', $html, $m ) ? html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' ) : '';
}

ZDZ_Passkey::boot();
add_action( 'wp_login', array( 'ZDZ_Admin_Dashboard', 'track_login' ), 10, 2 );
add_action( 'wp_logout', array( 'ZDZ_Admin_Dashboard', 'track_logout' ) );

/* ══ the library ════════════════════════════════════════════════════════════════════════════════════════════════════ */

pk_case( 'the library is exactly the pinned one, with its licence', function () {
	$dir  = $GLOBALS['zdz_test_pk_root'] . '/zorderz/inc/vendor/webauthn';
	$sums = array();
	foreach ( file( $dir . '/SHA256SUMS', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
		pk_same( 1, preg_match( '#^([0-9a-f]{64})  \./(\S+)$#', $line, $m ), 'a line of SHA256SUMS' );
		$sums[ $m[2] ] = $m[1];
	}
	$pinned = ZDZ_Passkey::LIB_SUMS;
	ksort( $pinned );
	ksort( $sums );
	pk_same( $sums, $pinned, 'the class pins what SHA256SUMS lists' );
	$files = array();
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir . '/src', FilesystemIterator::SKIP_DOTS ) ) as $f ) {
		$files[ substr( str_replace( '\\', '/', $f->getPathname() ), strlen( $dir . '/src/' ) ) ] = hash_file( 'sha256', $f->getPathname() );
	}
	ksort( $files );
	pk_same( $pinned, $files, 'every file there is pinned, and matches' );
	pk_has( 'MIT License', file_get_contents( $dir . '/LICENSE' ), 'the licence is beside it' );
	pk_yes( ZDZ_Passkey::lib_ok(), 'and it can be used' );
} );

pk_case( 'a library file that was changed is never loaded: nothing passes, and the page says so', function () {
	list( $a, $token ) = pk_ready();
	$dir = sys_get_temp_dir() . '/zdz-pk-' . bin2hex( random_bytes( 4 ) );
	foreach ( array_keys( ZDZ_Passkey::LIB_SUMS ) as $f ) {
		@mkdir( dirname( "$dir/$f" ), 0700, true );
		copy( $GLOBALS['zdz_test_pk_root'] . '/zorderz/inc/vendor/webauthn/src/' . $f, "$dir/$f" );
	}
	$ask = pk_send( 'zdz_pk_options' );
	file_put_contents( "$dir/WebAuthn.php", "\n", FILE_APPEND );
	ZDZ_Passkey::$lib_dir = $dir;
	pk_same( false, ZDZ_Passkey::lib_ok(), 'one byte more is not the library' );
	pk_same( array( 403, 'library' ), array( pk_page()[0], pk_attr( pk_page()[1], 'data-state' ) ), 'the page' );
	pk_same( 'library', pk_send( 'zdz_pk_options' )['why'], 'no challenge' );
	pk_same( 'library', pk_send( 'zdz_pk_verify', $a->get( $ask['challenge_token'] ) )['why'], 'a right answer does not pass either' );
	pk_yes( ZDZ_Passkey::held( PK_ACCOUNT ), 'still held' );
	zdz_test_signin_as( PK_ADMIN );
	pk_has( 'missing or has been changed', pk_section(), 'the section says why' );
	foreach ( array_keys( ZDZ_Passkey::LIB_SUMS ) as $f ) {
		unlink( "$dir/$f" );
	}
	foreach ( array( 'Attestation/Format', 'Attestation', 'Binary', 'CBOR', '' ) as $d ) {
		rmdir( rtrim( "$dir/$d", '/' ) );
	}
} );

/* ══ the hold ═══════════════════════════════════════════════════════════════════════════════════════════════════════ */

pk_case( 'nothing is held until an administrator requires a passkey, with or without one added', function () {
	pk_sign_in();
	pk_same( false, ZDZ_Passkey::held( PK_ACCOUNT ), 'an account with no passkey signs in as always' );
	pk_add( new ZDZ_Test_Passkey_Authenticator() );
	pk_same( false, ZDZ_Passkey::held( PK_ACCOUNT ), 'and one with a passkey, while it is not required' );
	pk_same( false, ZDZ_Passkey::must_pass( PK_ACCOUNT ), 'it must not pass' );
	$row = pk_row( pk_sign_in() );
	pk_yes( ! isset( $row['zdz_pk'] ), 'its session carries no mark' );
} );

pk_case( 'once required, the session it already had and every new one are held', function () {
	$before = pk_sign_in();
	pk_require();
	pk_yes( ZDZ_Passkey::held( PK_ACCOUNT ), 'the one made before' );
	$row = pk_row( pk_sign_in() );
	pk_same( array( 'state' => 'wait', 'since' => ZDZ_Test_Passkey_Clock::$now ), $row['zdz_pk'] ?? null, 'a new one starts as waiting' );
	pk_yes( ZDZ_Passkey::held( PK_ACCOUNT ), 'and is held' );
	pk_with( $before );
	pk_yes( ZDZ_Passkey::held( PK_ACCOUNT ), 'going back to the first changes nothing' );
} );

pk_case( 'only an account in Privacy View is ever marked, whatever is left on another account', function () {
	pk_require( PK_PERSON );
	$row = pk_row( pk_sign_in( PK_PERSON ), PK_PERSON );
	pk_yes( ! isset( $row['zdz_pk'] ), 'a person\'s own session carries no mark' );
	pk_same( false, ZDZ_Passkey::must_pass( PK_PERSON ), 'and need not pass' );
} );

pk_case( 'the passkey passes the session that answered, and no other', function () {
	list( $a, $first ) = pk_ready();
	$second = pk_sign_in();
	pk_with( $first );
	$r = pk_confirm( $a );
	pk_same( array( true, 'done', 'Confirmed.' ), array( $r['ok'], $r['step'], $r['message'] ), 'the reply' );
	pk_same( false, ZDZ_Passkey::held( PK_ACCOUNT ), 'this session goes on' );
	pk_with( $second );
	pk_yes( ZDZ_Passkey::held( PK_ACCOUNT ), 'the other still waits' );
	pk_sign_in();
	pk_yes( ZDZ_Passkey::held( PK_ACCOUNT ), 'and so does the next sign-in' );
} );

pk_case( 'one held cookie holds the whole request', function () {
	list( $a, $passed ) = pk_ready();
	pk_confirm( $a );
	$held = WP_Session_Tokens::get_instance( PK_ACCOUNT )->create( ZDZ_Test_Passkey_Clock::$now + 86400 );
	pk_with( $passed );
	pk_same( false, ZDZ_Passkey::held( PK_ACCOUNT ), 'with its own cookies alone it goes on' );
	$_COOKIE[ SECURE_AUTH_COOKIE ] = pk_cookie( $held, PK_ACCOUNT );
	ZDZ_Passkey::forget();
	pk_yes( ZDZ_Passkey::held( PK_ACCOUNT ), 'with a held session\'s beside it, it does not' );
} );

pk_case( 'a cookie that names no live session is held', function () {
	list( $a, $token ) = pk_ready();
	pk_confirm( $a );
	foreach ( array( 'a made-up token' => 'made-up', 'an empty token' => '' ) as $what => $t ) {
		pk_with( $t );
		pk_yes( ZDZ_Passkey::held( PK_ACCOUNT ), $what );
	}
	$_COOKIE = array( LOGGED_IN_COOKIE => 'devin.example|1|2' );
	ZDZ_Passkey::forget();
	pk_yes( ZDZ_Passkey::held( PK_ACCOUNT ), 'a cookie of another shape' );
	$_COOKIE = array( LOGGED_IN_COOKIE => array( 'a', 'list' ) );
	ZDZ_Passkey::forget();
	pk_yes( ZDZ_Passkey::held( PK_ACCOUNT ), 'a cookie sent as a list' );
	$_COOKIE = array();
	ZDZ_Passkey::forget();
	pk_yes( ZDZ_Passkey::held( PK_ACCOUNT ), 'no cookie at all' );
	pk_with( $token );
	pk_later( 15 * 86400 );
	pk_yes( ZDZ_Passkey::held( PK_ACCOUNT ), 'a session that has ended' );
	pk_yes( ZDZ_Passkey::held( 0 ), 'and a request that names nobody' );
} );

pk_case( 'a session that says it passed is believed only in this round, with a passkey the account still has', function () {
	list( $a, $token ) = pk_ready();
	pk_confirm( $a );
	$good = pk_row( $token );
	foreach ( array(
		'an earlier round'              => array( 'epoch' => -1 ),
		'a later round'                 => array( 'epoch' => 9 ),
		'a passkey it does not have'    => array( 'cred' => str_repeat( '0', 32 ) ),
		'no passkey named'              => array( 'cred' => '' ),
		'no time'                       => array( 'at' => 0 ),
		'another state'                 => array( 'state' => 'wait' ),
	) as $what => $change ) {
		$row           = $good;
		$row['zdz_pk'] = $change + $row['zdz_pk'];
		pk_same( false, ZDZ_Passkey::row_passed( PK_ACCOUNT, $row ), $what );
	}
	pk_same( false, ZDZ_Passkey::row_passed( PK_ACCOUNT, array( 'zdz_pk' => 'done' ) ), 'a mark that is only a word' );
	pk_same( false, ZDZ_Passkey::row_passed( PK_ACCOUNT, null ), 'no row' );
	pk_same( true, ZDZ_Passkey::row_passed( PK_ACCOUNT, $good ), 'the real one is' );
} );

pk_case( 'before any plugin has loaded, the account is found from every login the cookies name', function () {
	pk_require();
	$db = $GLOBALS['wpdb'];
	pk_same( array( PK_ACCOUNT ), ZDZ_Passkey::early_uids( array( 'alex.example', ' DEVIN.example ' ) ), 'in any letter case, wherever it stands in the list' );
	pk_same( array(), ZDZ_Passkey::early_uids( array( 'alex.example', 'blake.sample' ) ), 'an account whose passkey is not required is not held here' );
	pk_same( array(), ZDZ_Passkey::early_uids( array( '', ' ' ) ), 'no login, no question' );
	pk_same( 2, count( $db->asked ), 'one question for each request that names a login' );
	pk_same( array( PK_ACCOUNT ), ZDZ_Passkey::early_uids( array( "bad\xC3\x28", 'devin.example' ) ), 'a login that is not text hides nobody' );
	pk_same( false, strpos( implode( '', $db->asked ), 'devin' ), 'nothing the request wrote is in the question' );
} );

pk_case( 'before any plugin has loaded, a database that does not answer holds the request', function () {
	pk_require();
	$GLOBALS['wpdb']->silent = true;
	pk_same( null, ZDZ_Passkey::early_uids( array( 'devin.example' ) ), 'no answer' );
	$GLOBALS['wpdb']->silent = false;
	$GLOBALS['wpdb']->many   = 51;
	pk_same( null, ZDZ_Passkey::early_uids( array( 'devin.example' ) ), 'more accounts than one question reads' );
} );

pk_case( 'the cookie names the early gate worked out count too', function () {
	pk_require();
	$GLOBALS['zdz_pv_gate_names']   = array( 'wordpress_logged_in_early' );
	$_COOKIE                        = array( 'wordpress_logged_in_early' => pk_cookie( 'made-up', PK_ACCOUNT ), 'other' => 'a|b|c|d' );
	pk_same( array( 'devin.example' ), ZDZ_Passkey::cookie_logins(), 'the login it names, and no other cookie\'s' );
	pk_same( array( 'made-up' ), ZDZ_Passkey::request_tokens( PK_ACCOUNT ), 'and its session' );
} );

/* ══ the held page ══════════════════════════════════════════════════════════════════════════════════════════════════ */

pk_case( 'the page asks for the passkey once the account has one, and says how to get one until then', function () {
	pk_require();
	pk_sign_in();
	list( $status, $html ) = pk_page();
	pk_same( array( 200, 'none' ), array( $status, pk_attr( $html, 'data-state' ) ), 'with none added' );
	pk_has( 'This account has no passkey yet.', $html, 'it says so' );
	pk_lacks( '<button', $html, 'with no button' );
	pk_same( 'no_passkey', pk_send( 'zdz_pk_options' )['why'], 'and gives no challenge' );
	pk_add( new ZDZ_Test_Passkey_Authenticator() );
	list( $status, $html ) = pk_page();
	pk_same( array( 200, 'confirm' ), array( $status, pk_attr( $html, 'data-state' ) ), 'with one added' );
	pk_has( '<button type="button" class="zdz-pk-go" data-pk="get">', $html, 'the button' );
} );

pk_case( 'the page says whose sign-in it is, and offers the way out before the button', function () {
	pk_ready();
	$html = pk_page()[1];
	$who  = strpos( $html, 'signed in to an account in Privacy View, not to a person&#039;s own account' );
	$out  = strpos( $html, 'Sign out</a>, then sign in with your own address.' );
	$go   = strpos( $html, 'data-pk="get"' );
	pk_yes( $who && $out && $go && $who < $out && $out < $go, 'whose it is, the way out, then the button' );
	pk_lacks( 'Devin', $html, 'it names no account' );
	pk_lacks( 'devin', $html, 'nor its login' );
	pk_lacks( 'example.com"', str_replace( 'app.example.com', '', $html ), 'nor an address' );
} );

pk_case( 'the Sign out link is the one WordPress would answer to', function () {
	pk_ready();
	pk_yes( 1 === preg_match( '/<p class="zdz-pk-out">.*?<a href="([^"]+)">/s', pk_page()[1], $m ), 'there is a link' );
	$url = html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' );
	pk_lacks( '&amp;', $url, 'escaped once, so its keys are WordPress\'s own' );
	parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q );
	pk_same( array( 'action', 'redirect_to', '_wpnonce' ), array_keys( $q ), 'its keys' );
	pk_same( array( 'logout', 'https://app.example.com/' ), array( $q['action'], $q['redirect_to'] ), 'what it asks' );
	pk_yes( wp_verify_nonce( $q['_wpnonce'], 'log-out' ), 'and its token is good' );
} );

pk_case( 'the page carries what its script needs, in the business\'s own colours', function () {
	pk_ready();
	$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'brand' => array( 'ramp' => array( '600' => '#14532D' ) ) );
	ZDZ_Business_Profile::flush();
	$html = pk_page()[1];
	pk_same( 'https://app.example.com/wp-admin/admin-ajax.php', pk_attr( $html, 'data-ajax' ), 'where to ask' );
	pk_same( 'https://app.example.com/', pk_attr( $html, 'data-home' ), 'where to go afterwards' );
	pk_same( ZDZ_Passkey::page_words(), json_decode( pk_attr( $html, 'data-words' ), true ), 'what to say' );
	pk_has( '/wp-content/themes/zorderz/assets/js/passkey.js?ver=', $html, 'the script' );
	$ours = strpos( $html, '--ref-brand-600:#14532D' );
	pk_yes( $ours && $ours > strpos( $html, '--ref-brand-600:#433FBD' ), 'the business\'s colour comes after the neutral one' );
	$bar = ZDZ_Privacy_View::mask_html( '<body></body>' );
	preg_match_all( '/var\((--[a-z\-]+)/', (string) preg_replace( '/<style.*/s', '', $bar ), $needs );
	foreach ( array_unique( $needs[1] ) as $name ) {
		pk_has( $name . ':', $html, 'the line Privacy View adds to every page can be read on this one' );
	}
	pk_lacks( '—', $html, 'no long dash on the page' );
} );

pk_case( 'the page says so when the request names two sessions, or none it can read', function () {
	list( , $token ) = pk_ready();
	$_COOKIE[ SECURE_AUTH_COOKIE ] = pk_cookie( 'another', PK_ACCOUNT );
	list( $status, $html ) = pk_page();
	pk_same( array( 403, 'session', '' ), array( $status, pk_attr( $html, 'data-state' ), pk_attr( $html, 'data-nonce' ) ), 'two' );
	pk_has( 'This sign-in could not be read. Sign out, then sign in again.', $html, 'what to do' );
	pk_same( 'session', pk_send( 'zdz_pk_options', array(), 'n0nce' )['why'], 'and its requests are refused' );
	pk_with( 'made-up' );
	pk_same( 'session', pk_attr( pk_page()[1], 'data-state' ), 'one that is not there' );
} );

pk_case( 'on a site whose address is not https the page says why nothing can be confirmed', function () {
	pk_ready();
	$GLOBALS['zdz_test_home'] = 'http://app.example.com';
	pk_same( array( '', '' ), array( ZDZ_Passkey::host(), ZDZ_Passkey::origin() ), 'there is no address a passkey could be for' );
	list( $status, $html ) = pk_page();
	pk_same( array( 403, 'address' ), array( $status, pk_attr( $html, 'data-state' ) ), 'the page' );
	pk_has( 'to start with https://', $html, 'its sentence' );
	pk_same( 'address', pk_send( 'zdz_pk_options' )['why'], 'no challenge' );
} );

pk_case( 'the site\'s own origin is written as a browser writes it', function () {
	foreach ( array(
		'https://app.example.com'          => array( 'app.example.com', 'https://app.example.com' ),
		'https://App.Example.com/zorderz'  => array( 'app.example.com', 'https://app.example.com' ),
		'https://app.example.com:443'      => array( 'app.example.com', 'https://app.example.com' ),
		'https://app.example.com:8443'     => array( 'app.example.com', 'https://app.example.com:8443' ),
		'http://app.example.com'           => array( '', '' ),
		'https://under_score.example.com'  => array( '', '' ),
	) as $home => $want ) {
		$GLOBALS['zdz_test_home'] = $home;
		pk_same( $want, array( ZDZ_Passkey::host(), ZDZ_Passkey::origin() ), $home );
	}
} );

pk_case( 'the page and its replies come through the Privacy View masking with every word intact', function () {
	list( $a ) = pk_ready();
	ZDZ_Test_Kpv_Request::set( 'coder', new ZDZ_Test_Kpv_Coder() );
	$pages = array( 'confirm' => pk_page()[1] );
	$_COOKIE[ SECURE_AUTH_COOKIE ] = pk_cookie( 'another', PK_ACCOUNT );
	$pages['session'] = pk_page()[1];
	pk_sign_in();
	$GLOBALS['zdz_test_home'] = 'http://app.example.com';
	$pages['address'] = pk_page()[1];
	unset( $GLOBALS['zdz_test_home'] );
	$creds = pk_meta( PK_ACCOUNT, 'zdz_pk_creds' );
	$GLOBALS['zdz_test_user_meta'][ PK_ACCOUNT ]['zdz_pk_creds'] = array();
	$pages['none'] = pk_page()[1];
	$GLOBALS['zdz_test_user_meta'][ PK_ACCOUNT ]['zdz_pk_creds'] = $creds;
	$text = function ( $html ) {
		$html = preg_replace( '/<style\b.*?<\/style>/s', '', $html );
		return trim( preg_replace( '/\s+/', ' ', html_entity_decode( strip_tags( $html ), ENT_QUOTES, 'UTF-8' ) ) );
	};
	foreach ( $pages as $state => $html ) {
		$sent = ZDZ_Privacy_View::mask_response( $html, 'text/html; charset=utf-8' );
		pk_same( $text( $html ), str_replace( 'Privacy View: customer details are hidden', '', $text( $sent ) ), "the words of the page, but for the banner every page gets ($state)" );
		foreach ( array( 'data-state', 'data-ajax', 'data-home', 'data-nonce', 'data-words' ) as $name ) {
			pk_same( pk_attr( $html, $name ), pk_attr( $sent, $name ), "$name ($state)" );
		}
	}
	$replies = array( pk_send( 'zdz_pk_options' ) );
	foreach ( ZDZ_Passkey::sentences() as $why => $sentence ) {
		$replies[] = array( 'success' => false, 'data' => array( 'step' => 'refused', 'why' => $why, 'message' => $sentence ) );
	}
	$replies[] = array( 'success' => true, 'data' => array( 'step' => 'done', 'message' => 'Confirmed.' ) );
	foreach ( $replies as $r ) {
		pk_same( $r, json_decode( ZDZ_Privacy_View::mask_response( json_encode( $r ), 'application/json; charset=utf-8' ), true ), 'a reply' );
	}
} );

/* ══ the page's token ═══════════════════════════════════════════════════════════════════════════════════════════════ */

pk_case( 'the page\'s token is made for the held session, whichever cookie WordPress reads first', function () {
	list( $a, $token ) = pk_ready();
	$alex = WP_Session_Tokens::get_instance( PK_PERSON )->create( ZDZ_Test_Passkey_Clock::$now + 86400 );
	$_COOKIE = array( LOGGED_IN_COOKIE => pk_cookie( $alex, PK_PERSON ), SECURE_AUTH_COOKIE => pk_cookie( $token, PK_ACCOUNT ) );
	ZDZ_Passkey::forget();
	$nonce = pk_attr( pk_page()[1], 'data-nonce' );
	pk_yes( 10 === strlen( $nonce ), 'the page has a token' );
	pk_same( false, wp_verify_nonce( $nonce, 'zdz_pk' ), 'WordPress, reading the other cookie, would not take it' );
	$r = pk_confirm( $a );
	pk_same( true, $r['ok'], 'the page works all the same' );
} );

pk_case( 'a token from another sign-in, another account or another day is refused, and the event says which', function () {
	list( , $token ) = pk_ready();
	$make  = function ( $back, $uid, $tok ) {
		return substr( wp_hash( ( wp_nonce_tick() - $back ) . '|zdz_pk|' . $uid . '|' . $tok, 'nonce' ), -12, 10 );
	};
	$other = pk_sign_in();
	pk_with( $token );
	$n = 0;
	foreach ( array(
		array( $make( 0, PK_ACCOUNT, $other ), 'no match; 1 logged-in, the first this account\'s' ),
		array( $make( 2, PK_ACCOUNT, $token ), 'made over a day ago, cookie 1 of 1' ),
		array( $make( 3, PK_ACCOUNT, $token ), 'made over a day ago, cookie 1 of 1' ),
		array( $make( -1, PK_ACCOUNT, $token ), 'made a half-day ahead (a clock), cookie 1 of 1' ),
		array( $make( 0, 0, $token ), 'made signed out, cookie 1 of 1' ),
		array( $make( 0, 0, '' ), 'made signed out; 1 logged-in' ),
		array( 'abcdef0123', 'no match; 1 logged-in, the first this account\'s' ),
		array( 'not hex at all', 'not a page token' ),
		array( array( 'a', 'list' ), 'not a page token' ),
	) as $row ) {
		pk_later( 61 );
		$r = pk_send( 'zdz_pk_options', array(), $row[0] );
		pk_same( array( false, 403, 'nonce', 'This page is out of date. Reload it and try again.' ), array( $r['ok'], $r['status'], $r['why'], $r['message'] ), 'refused' );
		$events = pk_events();
		pk_same( 'failed: page out of date (' . $row[1] . ')', end( $events ), 'and why: ' . $row[1] );
		$n++;
	}
	pk_same( true, pk_send( 'zdz_pk_options', array(), $make( 0, PK_ACCOUNT, $token ) )['ok'], 'this half-day\'s is good' );
	pk_same( true, pk_send( 'zdz_pk_options', array(), $make( 1, PK_ACCOUNT, $token ) )['ok'], 'and the one before' );
} );

pk_case( 'the reasons cover another account\'s cookie, the wp-admin cookie, and none', function () {
	list( , $token ) = pk_ready();
	$make = function ( $uid, $tok ) {
		return substr( wp_hash( wp_nonce_tick() . '|zdz_pk|' . $uid . '|' . $tok, 'nonce' ), -12, 10 );
	};
	$say  = function ( $cookies, $nonce ) {
		$_COOKIE = $cookies;
		$why     = ZDZ_Passkey::nonce_why( PK_ACCOUNT, $nonce );
		pk_yes( strlen( $why ) <= 53, 'short enough for one line: ' . $why );
		return $why;
	};
	$alex = pk_cookie( 'alexs', PK_PERSON );
	pk_same( 'made for another account, cookie 1 of 1', $say( array( LOGGED_IN_COOKIE => $alex ), $make( PK_PERSON, 'alexs' ) ), 'made for Alex' );
	pk_same( 'made with cookie 1 of 1, another sign-in', $say( array( LOGGED_IN_COOKIE => pk_cookie( 'other', PK_ACCOUNT ) ), $make( PK_ACCOUNT, 'other' ) ), 'another of its own sign-ins' );
	pk_same( 'made with the wp-admin cookie\'s session', $say( array( LOGGED_IN_COOKIE => $alex, SECURE_AUTH_COOKIE => pk_cookie( $token, PK_ACCOUNT ) ), $make( PK_ACCOUNT, $token ) ), 'the wp-admin one' );
	pk_same( 'no match; 1 logged-in, the first another account\'s', $say( array( LOGGED_IN_COOKIE => $alex ), 'abcdef0123' ), 'another account\'s cookie' );
	pk_same( 'no match; 1 logged-in, the first no account\'s', $say( array( LOGGED_IN_COOKIE => 'nobody|1|t|h' ), 'abcdef0123' ), 'nobody\'s' );
	pk_same( 'no match; 1 logged-in, the first unreadable', $say( array( LOGGED_IN_COOKIE => 'devin.example|1||h' ), 'abcdef0123' ), 'with no session in it' );
	pk_same( 'no match; no logged-in cookie', $say( array(), 'abcdef0123' ), 'none' );
} );

pk_case( 'at most one such note a minute, kept apart from the failed tries, and never what was sent', function () {
	list( $a, $token ) = pk_ready();
	pk_confirm( $a, array( 'flags' => 0x01 ) );   // one failed try
	for ( $i = 0; $i < 4; $i++ ) {
		pk_send( 'zdz_pk_options', array(), 'abcdef012' . $i );
	}
	$notes = function () {
		return count( array_filter( pk_events(), function ( $w ) { return 0 === strpos( $w, 'failed: page out of date' ); } ) );
	};
	pk_same( 1, $notes(), 'four refusals within the minute, one note' );
	for ( $i = 0; $i < 6; $i++ ) {
		pk_later( 60 );
		pk_send( 'zdz_pk_options', array(), 'abcdef012' . $i );
	}
	pk_same( 3, $notes(), 'the newest three are kept' );
	pk_yes( in_array( 'failed: verified', pk_events(), true ), 'and the failed try is still there' );
	$kept = json_encode( pk_meta( PK_ACCOUNT, 'zdz_pk_log' ) );
	pk_lacks( $token, $kept, 'no session' );
	pk_lacks( 'abcdef012', $kept, 'no page token' );
	pk_has( '203.0.113.10, Chrome\/120 Windows', $kept, 'only where the browser is, and its kind' );
} );

pk_case( 'the note is never waited for: with the lock taken, the page is refused and nothing is written', function () {
	pk_ready();
	$db         = $GLOBALS['wpdb'];
	$db->waits  = array();
	$db->allow  = 0;
	$r          = pk_send( 'zdz_pk_options', array(), 'abcdef0123' );
	$db->allow  = -1;
	pk_same( 'nonce', $r['why'], 'the same answer' );
	pk_same( array( 0 ), $db->waits, 'the lock was asked for without waiting' );
	pk_same( array( 'added passkey 1' ), pk_events(), 'and no note' );
	pk_send( 'zdz_pk_options', array(), 'abcdef0123' );
	$db->waits = array();
	pk_send( 'zdz_pk_options', array(), 'abcdef0123' );
	pk_same( array(), $db->waits, 'within a minute of a note, the lock is not even asked for' );
} );

/* ══ the answer ═════════════════════════════════════════════════════════════════════════════════════════════════════ */

pk_case( 'a confirmed sign-in is recorded: when, with which passkey, and from where', function () {
	list( $a, $token ) = pk_ready();
	pk_later( 30 );
	pk_confirm( $a );
	$row = pk_row( $token );
	$fp  = ZDZ_Passkey::fp( $a->id );
	pk_same( array( 'done', 0, $fp, ZDZ_Test_Passkey_Clock::$now ), array( $row['zdz_pk']['state'], $row['zdz_pk']['epoch'], $row['zdz_pk']['cred'], $row['zdz_pk']['at'] ), 'the session\'s row' );
	pk_yes( ! isset( $row['zdz_pk']['chal'] ), 'its challenge is gone' );
	$log = pk_meta( PK_ACCOUNT, 'zdz_pk_log' );
	pk_same( array( 't' => ZDZ_Test_Passkey_Clock::$now, 'what' => 'passed', 'by' => 0, 'key' => substr( $fp, 0, 8 ), 'where' => '203.0.113.10, Chrome/120 Windows' ), end( $log ), 'the event' );
	pk_same( array( array( PK_ACCOUNT, 'passkey_confirmed', 'Privacy View account 3: a sign-in was confirmed' ) ), pk_audit( 'passkey_confirmed' ), 'and the audit log' );
	pk_same( ZDZ_Test_Passkey_Clock::$now, ZDZ_Passkey::creds( PK_ACCOUNT )[ $fp ]['used'], 'the passkey was used now' );
} );

pk_case( 'the browser in an event is the one it was, not one it only mentions', function () {
	$like = 'Mozilla/5.0 (%s) AppleWebKit/537.36 (KHTML, like Gecko) %s';
	foreach ( array(
		'Edge/120 Windows'           => sprintf( $like, 'Windows NT 10.0; Win64; x64', 'Chrome/120.0.0.0 Safari/537.36 Edg/120.0.0.0' ),
		'Chrome/120 Mac OS X'        => sprintf( $like, 'Macintosh; Intel Mac OS X 10_15_7', 'Chrome/120.0.0.0 Safari/537.36' ),
		'Safari/17 Mac OS X'         => sprintf( $like, 'Macintosh; Intel Mac OS X 10_15_7', 'Version/17.1 Safari/605.1.15' ),
		'Chrome/120 iPhone'          => sprintf( $like, 'iPhone; CPU iPhone OS 17_1 like Mac OS X', 'CriOS/120.0.6099.50 Mobile/15E148 Safari/604.1' ),
		'Chrome/120 Android'         => sprintf( $like, 'Linux; Android 14', 'Version/4.0 Chrome/120.0.0.0 Mobile Safari/537.36' ),
		'HeadlessChrome/120 Linux'   => sprintf( $like, 'X11; Linux x86_64', 'HeadlessChrome/120.0.0.0 Safari/537.36' ),
		'Firefox/121 Windows'        => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:121.0) Gecko/20100101 Firefox/121.0',
		''                           => 'example <script>alert(1)</script>',
	) as $is => $ua ) {
		pk_same( trim( '192.0.2.7, ' . $is, ', ' ), pk_private( 'where', array( 'ip' => '192.0.2.7', 'ua' => $ua ) ), $is );
	}
	pk_same( '2001:db8::7', pk_private( 'where', array( 'ip' => "2001:db8::7'\"<" ) ), 'an address holds nothing but an address' );
	pk_same( '', pk_private( 'where', null ), 'no session, no words' );
} );

pk_case( 'a computer that makes only RSA keys can confirm too', function () {
	list( $a ) = pk_ready( 'rs256' );
	pk_same( true, pk_confirm( $a )['ok'], 'an RS256 answer passes' );
	pk_sign_in();
	$b = new ZDZ_Test_Passkey_Authenticator( 'rs256' );
	pk_same( 'signature', pk_confirm( $a, array( 'key' => $b->key ) )['why'], 'signed with another key it does not' );
} );

pk_case( 'the options name the account\'s passkeys and nothing else about it', function () {
	list( $a ) = pk_ready();
	$b = new ZDZ_Test_Passkey_Authenticator();
	pk_add( $b );
	$r = pk_send( 'zdz_pk_options' );
	pk_same( array( 'step', 'challenge_token', 'ids', 'wait_ms', 'ok', 'status' ), array_keys( $r ), 'its fields' );
	pk_same( array( bin2hex( $a->id ), bin2hex( $b->id ) ), $r['ids'], 'the passkeys' );
	pk_yes( 1 === preg_match( '/\A[0-9a-f]{64}\z/', $r['challenge_token'] ), 'a challenge of 32 bytes' );
	pk_yes( $r['wait_ms'] < 1000 * ZDZ_Passkey::CHALLENGE_TTL, 'the browser gives up before the challenge does' );
	pk_yes( $r['challenge_token'] !== pk_send( 'zdz_pk_options' )['challenge_token'], 'a new one every time' );
} );

pk_case( 'an answer that is wrong in any one way is refused, and the session stays held', function () {
	list( $a ) = pk_ready();
	$b = new ZDZ_Test_Passkey_Authenticator();
	foreach ( array(
		'made for adding, not for signing in'      => array( array( 'type' => 'webauthn.create' ), 'answer' ),
		'from another site'                        => array( array( 'origin' => 'https://app.example.net' ), 'origin' ),
		'from a site under this one'               => array( array( 'origin' => 'https://shop.app.example.com' ), 'origin' ),
		'from a site this one is under'            => array( array( 'origin' => 'https://example.com' ), 'origin' ),
		'without https'                            => array( array( 'origin' => 'http://app.example.com' ), 'origin' ),
		'from another port'                        => array( array( 'origin' => 'https://app.example.com:8443' ), 'origin' ),
		'from inside another site\'s frame'        => array( array( 'more' => array( 'crossOrigin' => true ) ), 'origin' ),
		'with another site at the top'             => array( array( 'more' => array( 'topOrigin' => 'https://app.example.net' ) ), 'origin' ),
		'signed for another site'                  => array( array( 'host' => 'app.example.net' ), 'site' ),
		'with somebody there but not checked'      => array( array( 'flags' => 0x01 ), 'verified' ),
		'checked with nobody there'                => array( array( 'flags' => 0x04 ), 'verified' ),
		'signed with another key'                  => array( array( 'key' => $b->key ), 'signature' ),
		'with a passkey the account does not have' => array( array( 'id' => $b->id ), 'credential' ),
		'for another person\'s handle'             => array( array( 'user' => bin2hex( random_bytes( 16 ) ) ), 'user' ),
	) as $what => $row ) {
		$token = pk_sign_in();
		$was   = pk_meta( PK_ACCOUNT, 'zdz_pk_creds' );
		$r     = pk_confirm( $a, $row[0] );
		pk_same( array( false, 403, $row[1] ), array( $r['ok'], $r['status'], $r['why'] ), $what );
		pk_same( ZDZ_Passkey::sentences()[ $row[1] ], $r['message'], $what . ': its sentence' );
		pk_yes( ZDZ_Passkey::held( PK_ACCOUNT ), $what . ': held' );
		pk_same( array( 'wait', 1 ), array( pk_row( $token )['zdz_pk']['state'], count( pk_row( $token )['zdz_pk']['fails'] ) ), $what . ': one failed try' );
		pk_same( $was, pk_meta( PK_ACCOUNT, 'zdz_pk_creds' ), $what . ': the passkeys are as they were' );
	}
	pk_same( array(), pk_audit( 'passkey_confirmed' ), 'none of them is in the audit log as a sign-in' );
} );

pk_case( 'each of the class\'s own checks stands alone, whatever the library would say', function () {
	$c      = random_bytes( 32 );
	$sent   = rtrim( strtr( base64_encode( $c ), '+/', '-_' ), '=' );
	$good   = array( 'type' => 'webauthn.get', 'challenge' => $sent, 'origin' => 'https://app.example.com', 'crossOrigin' => false );
	$client = function ( array $change ) use ( $good, $c ) {
		return pk_private( 'client_ok', json_encode( $change + $good ), 'webauthn.get', $c );
	};
	pk_same( '', $client( array() ), 'the browser\'s data as it should be' );
	pk_same( '', $client( array( 'topOrigin' => 'https://app.example.com' ) ), 'or with this site named as the top one' );
	foreach ( array(
		array( array( 'type' => 'webauthn.create' ), 'answer' ),
		array( array( 'challenge' => rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ) ), 'challenge' ),
		array( array( 'challenge' => '*not base64*' ), 'challenge' ),
		array( array( 'challenge' => null ), 'challenge' ),
		array( array( 'origin' => 'https://app.example.com/' ), 'origin' ),
		array( array( 'origin' => array( 'https://app.example.com' ) ), 'origin' ),
		array( array( 'crossOrigin' => true ), 'origin' ),
		array( array( 'topOrigin' => 'https://app.example.net' ), 'origin' ),
	) as $row ) {
		pk_same( $row[1], $client( $row[0] ), pk_show( $row[0] ) );
	}
	pk_same( 'answer', pk_private( 'client_ok', 'not JSON', 'webauthn.get', $c ), 'data that is not JSON' );
	pk_same( 'challenge', pk_private( 'client_ok', json_encode( array( 'challenge' => '' ) + $good ), 'webauthn.get', '' ), 'an empty challenge never matches an empty one' );
	$auth = function ( $host, $flags ) {
		return pk_private( 'auth_ok', hash( 'sha256', $host, true ) . chr( $flags ) . pack( 'N', 0 ) );
	};
	pk_same( array( '', '', 'verified', 'verified', 'verified' ), array_map( function ( $f ) use ( $auth ) { return $auth( 'app.example.com', $f ); }, array( 0x05, 0x1D, 0x01, 0x04, 0x00 ) ), 'somebody there, and checked' );
	pk_same( 'site', $auth( 'app.example.net', 0x05 ), 'signed for this site' );
	pk_same( 'shape', pk_private( 'auth_ok', str_repeat( 'x', 36 ) ), 'and whole' );
	$pem = function ( array $o ) {
		return openssl_pkey_get_details( openssl_pkey_new( $o ) )['key'];
	};
	$ec = array( 'private_key_type' => OPENSSL_KEYTYPE_EC );
	pk_same( true, pk_private( 'key_ok', $pem( $ec + array( 'curve_name' => 'prime256v1' ) ) ), 'a P-256 key' );
	foreach ( array( 'P-384' => $pem( $ec + array( 'curve_name' => 'secp384r1' ) ), 'another curve of the same size' => $pem( $ec + array( 'curve_name' => 'secp256k1' ) ), 'something else' => 'PUBLIC KEY', 'nothing' => null ) as $what => $k ) {
		pk_same( false, pk_private( 'key_ok', $k ), $what );
	}
} );

pk_case( 'a passkey is known by its whole id, not only by its short name', function () {
	list( $a ) = pk_ready();
	$fp = ZDZ_Passkey::fp( $a->id );
	$GLOBALS['zdz_test_user_meta'][ PK_ACCOUNT ]['zdz_pk_creds'][ $fp ]['id'] = bin2hex( random_bytes( 20 ) );
	pk_same( 'credential', pk_confirm( $a )['why'], 'the same short name, another id' );
} );

pk_case( 'an answer whose fields are not the browser\'s is refused before anything is read of them', function () {
	list( $a ) = pk_ready();
	foreach ( array(
		'a field missing'    => array( 'pk_sig' => null ),
		'not hex'            => array( 'pk_auth' => str_repeat( 'zz', 40 ) ),
		'half a byte'        => array( 'pk_id' => 'abc' ),
		'too short'          => array( 'pk_auth' => str_repeat( 'ab', 36 ) ),
		'too long'           => array( 'pk_sig' => str_repeat( 'ab', 1025 ) ),
		'a list'             => array( 'pk_client' => array( 'ab' ) ),
		'too long a handle'  => array( 'pk_user' => str_repeat( 'ab', 65 ) ),
	) as $what => $fields ) {
		pk_sign_in();
		pk_same( 'shape', pk_confirm( $a, array(), $fields )['why'], $what );
	}
	pk_sign_in();
	$_POST = array( 'action' => 'zdz_pk_register', 'nonce' => pk_attr( pk_page()[1], 'data-nonce' ) );
	$r     = pk_reply( function () { ZDZ_Passkey::serve( PK_ACCOUNT, 'ajax' ); } );
	pk_same( array( 400, 'step' ), array( $r[1], $r[2]['data']['why'] ), 'a request that is not one of the two' );
} );

pk_case( 'a challenge is good once, for two minutes, and only for the session it was given to', function () {
	list( $a, $first ) = pk_ready();
	$c = pk_send( 'zdz_pk_options' )['challenge_token'];
	pk_same( 'signature', pk_send( 'zdz_pk_verify', $a->get( $c, array( 'key' => ( new ZDZ_Test_Passkey_Authenticator() )->key ) ) )['why'], 'a wrong answer uses it up' );
	pk_same( 'challenge', pk_send( 'zdz_pk_verify', $a->get( $c ) )['why'], 'the right one is then too late' );
	$c = pk_send( 'zdz_pk_options' )['challenge_token'];
	$second = pk_sign_in();
	pk_send( 'zdz_pk_options' );
	pk_same( 'challenge', pk_send( 'zdz_pk_verify', $a->get( $c ) )['why'], 'another session\'s is not this one\'s' );
	pk_with( $first );
	$c = pk_send( 'zdz_pk_options' )['challenge_token'];
	pk_later( 121 );
	pk_same( 'challenge', pk_send( 'zdz_pk_verify', $a->get( $c ) )['why'], 'after two minutes it is gone' );
	$old = pk_send( 'zdz_pk_options' )['challenge_token'];
	pk_send( 'zdz_pk_options' );
	pk_same( 'challenge', pk_send( 'zdz_pk_verify', $a->get( $old ) )['why'], 'a newer one replaces it' );
	pk_sign_in();
	$c = pk_send( 'zdz_pk_options' )['challenge_token'];
	pk_later( 120 );
	pk_same( true, pk_send( 'zdz_pk_verify', $a->get( $c ) )['ok'], 'up to two minutes it is good' );
} );

pk_case( 'five wrong answers stop that sign-in, and only that one', function () {
	list( $a, $token ) = pk_ready();
	for ( $i = 1; $i <= 5; $i++ ) {
		pk_same( 'verified', pk_confirm( $a, array( 'flags' => 0x01 ) )['why'], "try $i" );
	}
	pk_same( 'stop', pk_row( $token )['zdz_pk']['state'], 'it is stopped' );
	list( $status, $html ) = pk_page();
	pk_same( array( 403, 'stop' ), array( $status, pk_attr( $html, 'data-state' ) ), 'its page' );
	pk_has( 'Sign out, then sign in again.', $html, 'says what to do' );
	pk_same( 'stopped', pk_send( 'zdz_pk_options' )['why'], 'no more challenges' );
	pk_same( 'stopped', pk_send( 'zdz_pk_verify', $a->get( str_repeat( 'ab', 32 ) ) )['why'], 'and no more answers' );
	pk_later( 3600 );
	pk_same( 'stopped', pk_send( 'zdz_pk_options' )['why'], 'an hour later too' );
	pk_yes( in_array( 'held: five failed tries', pk_events(), true ), 'the event' );
	pk_sign_in();
	pk_same( true, pk_confirm( $a )['ok'], 'a new sign-in is not locked out' );
} );

pk_case( 'wrong answers count for fifteen minutes', function () {
	list( $a, $token ) = pk_ready();
	for ( $i = 0; $i < 4; $i++ ) {
		pk_confirm( $a, array( 'flags' => 0x01 ) );
	}
	pk_later( 900 );
	pk_confirm( $a, array( 'flags' => 0x01 ) );
	pk_same( array( 'wait', 1 ), array( pk_row( $token )['zdz_pk']['state'], count( pk_row( $token )['zdz_pk']['fails'] ) ), 'four old ones and a new one make one' );
	pk_same( true, pk_confirm( $a )['ok'], 'and it can still pass' );
} );

pk_case( 'a session may ask for thirty challenges in fifteen minutes', function () {
	pk_ready();
	for ( $i = 0; $i < 30; $i++ ) {
		pk_yes( pk_send( 'zdz_pk_options' )['ok'], 'ask ' . ( $i + 1 ) );
	}
	pk_same( 'slow', pk_send( 'zdz_pk_options' )['why'], 'the next is refused' );
	pk_later( 900 );
	pk_yes( pk_send( 'zdz_pk_options' )['ok'], 'until later' );
} );

pk_case( 'a counter that did not go up may be a copy: refused, and marked for an administrator', function () {
	list( $a ) = pk_ready( 'es256', 5 );
	$fp = ZDZ_Passkey::fp( $a->id );
	pk_same( true, pk_confirm( $a, array( 'count' => 6 ) )['ok'], 'six after five' );
	pk_same( 6, ZDZ_Passkey::creds( PK_ACCOUNT )[ $fp ]['count'], 'is kept' );
	pk_sign_in();
	pk_same( 'counter', pk_confirm( $a, array( 'count' => 6 ) )['why'], 'six again' );
	pk_same( 'counter', pk_confirm( $a, array( 'count' => 0 ) )['why'], 'or none at all' );
	pk_same( ZDZ_Test_Passkey_Clock::$now, ZDZ_Passkey::creds( PK_ACCOUNT )[ $fp ]['suspect'], 'the passkey is marked' );
	zdz_test_signin_as( PK_ADMIN );
	pk_has( 'its counter did not go up, so it may have been copied', pk_section(), 'and the section says so' );
} );

pk_case( 'a passkey that keeps no counter passes every time', function () {
	list( $a ) = pk_ready();
	pk_yes( pk_confirm( $a )['ok'], 'once' );
	pk_sign_in();
	pk_yes( pk_confirm( $a )['ok'], 'and again' );
} );

pk_case( 'a handle is only ever compared, never made, when an answer comes', function () {
	list( $a ) = pk_ready();
	unset( $GLOBALS['zdz_test_user_meta'][ PK_ACCOUNT ]['zdz_pk_handle'] );
	pk_same( 'user', pk_confirm( $a )['why'], 'with none kept, an answer that names one is refused' );
	pk_same( null, pk_meta( PK_ACCOUNT, 'zdz_pk_handle' ), 'and none is made' );
	pk_same( true, pk_confirm( $a, array( 'user' => '' ) )['ok'], 'an answer need not name one' );
} );

/* ══ one writer at a time ═══════════════════════════════════════════════════════════════════════════════════════════ */

pk_case( 'two requests at once cannot both use the account: the second is asked to try again', function () {
	list( $a, $token ) = pk_ready();
	$db        = $GLOBALS['wpdb'];
	$fields    = $a->get( pk_send( 'zdz_pk_options' )['challenge_token'] );
	$was       = pk_row( $token );
	$nonce     = pk_attr( pk_page()[1], 'data-nonce' );
	$db->allow = 0;
	$db->waits = array();
	pk_same( 'busy', pk_send( 'zdz_pk_verify', $fields, $nonce )['why'], 'while another holds the lock' );
	pk_same( array( 2 ), $db->waits, 'two seconds were given' );
	pk_same( $was, pk_row( $token ), 'nothing is used up' );
	$db->allow = -1;
	pk_same( true, pk_send( 'zdz_pk_verify', $fields, $nonce )['ok'], 'the same answer then passes' );
} );

pk_case( 'the lock names the account and the install, and fits MySQL', function () {
	pk_ready();
	$db        = $GLOBALS['wpdb'];
	$db->taken = array();
	pk_send( 'zdz_pk_options' );
	pk_same( array( 'zdz_pk_' . substr( md5( 'example|wp_' ), 0, 12 ) . '_3' ), $db->taken, 'its name' );
	pk_yes( strlen( $db->taken[0] ) <= 64, 'its length' );
	pk_yes( in_array( 'user_meta:3', $GLOBALS['zdz_test_signin_cache_drops'], true ), 'the account is read again once it is held' );
} );

pk_case( 'on a database with no such lock, one options row does the same', function () {
	$db              = $GLOBALS['wpdb'];
	$db->no_get_lock = true;
	list( $a ) = pk_ready();
	pk_same( true, pk_confirm( $a )['ok'], 'it works where the lock is not known' );
	$db->no_get_lock = false;
	$db->lock_answer = '1=1';
	pk_sign_in();
	pk_same( true, pk_confirm( $a )['ok'], 'and where the database only pretends to have one' );
	pk_yes( $db->rows_taken >= 6 && array() === $db->rows, 'a row each time, and none left' );
	$db->rows['zdz_pk_lock_3'] = (string) ( ZDZ_Test_Passkey_Clock::$now - 11 );
	pk_sign_in();
	pk_same( true, pk_confirm( $a )['ok'], 'a row a dead request left is taken over' );
	$db->rows['zdz_pk_lock_3'] = (string) ( ZDZ_Test_Passkey_Clock::$now - 3 );
	pk_same( 'busy', pk_private( 'locked', PK_ACCOUNT, function () { return 'ran'; }, 'busy', 0 ), 'a live request\'s is not' );
	unset( $db->rows['zdz_pk_lock_3'] );
	$db->lock_answer = null;
	$db->allow       = 0;
	pk_same( 'busy', pk_private( 'locked', PK_ACCOUNT, function () { return 'ran'; }, 'busy', 0 ), 'a real lock another request holds is never taken by a row' );
} );

/* ══ adding a passkey ═══════════════════════════════════════════════════════════════════════════════════════════════ */

pk_case( 'an administrator adds a passkey from their own browser', function () {
	pk_sign_in( PK_ADMIN );
	$ask = pk_admin_send( 'zdz_pk_admin_options' );
	pk_same( array( 'step', 'challenge_token', 'user_id', 'user_label', 'ids', 'algs', 'wait_ms', 'ok', 'status' ), array_keys( $ask ), 'what the browser is given' );
	pk_same( array( 'create', 'devin.example', array(), array( -7, -257 ) ), array( $ask['step'], $ask['user_label'], $ask['ids'], $ask['algs'] ), 'the account\'s login, the kinds of key taken' );
	pk_yes( 1 === preg_match( '/\A[0-9a-f]{32}\z/', $ask['user_id'] ), 'a random handle, not the account\'s id' );
	$a = new ZDZ_Test_Passkey_Authenticator( 'es256', 7 );
	$r = pk_admin_send( 'zdz_pk_admin_register', $a->create( $ask['challenge_token'] ) );
	pk_same( array( true, 'added', 'Added. The account can now confirm its sign-ins with it.' ), array( $r['ok'], $r['step'], $r['message'] ), 'the reply' );
	$c = ZDZ_Passkey::creds( PK_ACCOUNT );
	pk_same( array( ZDZ_Passkey::fp( $a->id ) ), array_keys( $c ), 'one passkey is kept' );
	$c = reset( $c );
	pk_same( array( bin2hex( $a->id ), 7, ZDZ_Test_Passkey_Clock::$now, 0, PK_ADMIN, 1, false ), array( $c['id'], $c['count'], $c['added'], $c['used'], $c['by'], $c['n'], $c['synced'] ), 'what is kept of it' );
	pk_has( 'BEGIN PUBLIC KEY', $c['pem'], 'its public key' );
	pk_same( false, isset( pk_row( wp_get_session_token(), PK_ADMIN )['zdz_pk_admin'] ), 'the challenge is gone from the administrator\'s session' );
	pk_same( array( array( PK_ADMIN, 'passkey_added', 'Privacy View account 3: added passkey 1' ) ), pk_audit( 'passkey_added' ), 'the audit log' );
	$log = pk_meta( PK_ACCOUNT, 'zdz_pk_log' );
	pk_same( array( 'added passkey 1', PK_ADMIN ), array( $log[0]['what'], $log[0]['by'] ), 'the account\'s events' );
} );

pk_case( 'the account keeps one handle, and a second passkey is told apart', function () {
	$a = new ZDZ_Test_Passkey_Authenticator();
	$b = new ZDZ_Test_Passkey_Authenticator();
	pk_add( $a );
	pk_add( $b, array( 'flags' => 0x5D ), PK_ACCOUNT, PK_ADMIN_2 );
	pk_same( $a->handle, $b->handle, 'the same handle' );
	$c = array_values( ZDZ_Passkey::creds( PK_ACCOUNT ) );
	pk_same( array( 1, 2 ), array_column( $c, 'n' ), 'numbered in turn' );
	pk_same( array( false, true ), array_column( $c, 'synced' ), 'and whether it syncs' );
	pk_same( array( PK_ADMIN, PK_ADMIN_2 ), array_column( $c, 'by' ), 'and who added it' );
	pk_sign_in( PK_ADMIN );
	pk_same( array( bin2hex( $a->id ), bin2hex( $b->id ) ), pk_admin_send( 'zdz_pk_admin_options' )['ids'], 'the browser is told which there are, so it makes no second one' );
} );

pk_case( 'only an administrator, signed in as themselves, may add one, and only for an account in Privacy View', function () {
	$try = function ( $actor, $uid = PK_ACCOUNT, $nonce = null ) {
		pk_sign_in( $actor );
		if ( 'view-as' === $nonce ) {
			zdz_test_signin_view_as( 'zdz_sales' );
			$nonce = null;
		}
		$r = pk_admin_send( 'zdz_pk_admin_options', array(), $uid, $nonce );
		return $r['ok'] ? 'ok' : $r['why'];
	};
	pk_same( 'ok', $try( PK_ADMIN ), 'an administrator' );
	pk_same( 'ok', $try( PK_ADMIN_2 ), 'another' );
	pk_same( 'admin', $try( PK_PERSON ), 'not a person who is none' );
	pk_same( 'admin', $try( 9 ), 'not the shared device' );
	pk_same( 'admin', $try( PK_ACCOUNT, PK_SECOND ), 'not an account in Privacy View, for another' );
	pk_same( 'admin', $try( PK_ACCOUNT ), 'nor for itself' );
	pk_same( 'admin', $try( PK_ADMIN, PK_PERSON ), 'not for a person' );
	pk_same( 'admin', $try( PK_ADMIN, PK_ADMIN ), 'not for themselves' );
	pk_same( 'admin', $try( PK_ADMIN, 0 ), 'not for nobody' );
	pk_same( 'admin', $try( PK_ADMIN, PK_ACCOUNT, 'view-as' ), 'not while viewing as someone else' );
	pk_same( 'nonce', $try( PK_ADMIN, PK_ACCOUNT, 'abcdef0123' ), 'not without the page\'s token' );
	$_COOKIE = array();
	zdz_test_signin_as( 0 );
	pk_same( 'admin', pk_admin_send( 'zdz_pk_admin_options' )['why'], 'not signed out' );
	pk_same( 'admin', pk_admin_send( 'zdz_pk_admin_register' )['why'], 'the second request asks the same' );
	pk_same( array(), ZDZ_Passkey::creds( PK_ACCOUNT ), 'nothing was added' );
} );

pk_case( 'a held session has no request that adds a passkey', function () {
	pk_same( array( 'zdz_pk_options', 'zdz_pk_verify' ), ZDZ_Passkey::AJAX, 'its two requests' );
	pk_ready();
	foreach ( array( 'zdz_pk_admin_options', 'zdz_pk_admin_register' ) as $action ) {
		$_POST = array( 'action' => $action, 'nonce' => pk_attr( pk_page()[1], 'data-nonce' ), 'zdz_pk_uid' => (string) PK_ACCOUNT );
		$r     = pk_reply( function () { ZDZ_Passkey::serve( PK_ACCOUNT, 'ajax' ); } );
		pk_same( 'step', $r[2]['data']['why'], $action . ' through the held page' );
		pk_same( 'admin', pk_admin_send( $action )['why'], $action . ' on its own' );
	}
} );

pk_case( 'a new passkey is refused when anything about it is wrong', function () {
	$a = new ZDZ_Test_Passkey_Authenticator();
	foreach ( array(
		'made for signing in, not for adding' => array( array( 'type' => 'webauthn.get' ), 'answer' ),
		'from another site'                   => array( array( 'origin' => 'https://app.example.net' ), 'origin' ),
		'from a site under this one'          => array( array( 'origin' => 'https://shop.app.example.com' ), 'origin' ),
		'from inside another site\'s frame'   => array( array( 'more' => array( 'crossOrigin' => true ) ), 'origin' ),
		'made for another site'               => array( array( 'host' => 'app.example.net' ), 'site' ),
		'with nobody checked'                 => array( array( 'flags' => 0x41 ), 'verified' ),
		'copied, but not of a kind that is'   => array( array( 'flags' => 0x55 ), 'shape' ),
	) as $what => $row ) {
		$r = pk_add( $a, $row[0] );
		pk_same( array( false, 403, $row[1] ), array( $r['ok'], $r['status'], $r['why'] ), $what );
		$events = pk_events();
		pk_same( 'not added: ' . $row[1], end( $events ), $what . ': the event' );
	}
	pk_yes( ! pk_add( $a, array( 'fmt' => 'packed' ) )['ok'], 'with an attestation nobody asked for' );
	pk_same( array(), ZDZ_Passkey::creds( PK_ACCOUNT ), 'none was kept' );
	pk_same( array(), pk_mails(), 'and nobody was told of an add' );
} );

pk_case( 'only keys that need a private key to answer are taken: P-256, or RSA 2048 with the usual exponent', function () {
	$rsa = openssl_pkey_get_details( ( new ZDZ_Test_Passkey_Authenticator( 'rs256' ) )->key )['rsa'];
	$ec  = openssl_pkey_get_details( ( new ZDZ_Test_Passkey_Authenticator() )->key )['ec'];
	$big = openssl_pkey_get_details( openssl_pkey_new( array( 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 3072 ) ) )['rsa'];
	$k   = 'ZDZ_Test_Passkey_Authenticator';
	foreach ( array(
		'RSA with exponent 1, which anybody can answer for' => $k::rsa_cose( $rsa['n'], "\x00\x00\x01" ),
		'RSA with exponent 1, written short'                => $k::rsa_cose( $rsa['n'], "\x01" ),
		'RSA with exponent 3'                               => $k::rsa_cose( $rsa['n'], "\x00\x00\x03" ),
		'RSA of another size'                               => $k::rsa_cose( $big['n'], $big['e'] ),
		'a point that is not on the curve'                  => $k::ec_cose( str_repeat( "\x11", 32 ), str_repeat( "\x22", 32 ) ),
		'another curve'                                     => $k::ec_cose( $ec['x'], $ec['y'], 2 ),
		'an Edwards key'                                    => $k::cbor( array( 1 => 1, 3 => -8, -1 => 6, -2 => new ZDZ_Test_Passkey_Bytes( random_bytes( 32 ) ) ) ),
		'a kind nobody knows'                               => $k::cbor( array( 1 => 9, 3 => -7 ) ),
	) as $what => $cose ) {
		$r = pk_add( new ZDZ_Test_Passkey_Authenticator(), array( 'cose' => $cose ) );
		pk_same( array( false, 'key' ), array( $r['ok'], $r['why'] ), $what );
	}
	pk_same( array(), ZDZ_Passkey::creds( PK_ACCOUNT ), 'none was kept' );
	pk_same( true, pk_add( new ZDZ_Test_Passkey_Authenticator( 'rs256' ) )['ok'], 'an ordinary RSA key is' );
} );

pk_case( 'the challenge for adding is one administrator\'s, for one account, once, for two minutes', function () {
	$a = new ZDZ_Test_Passkey_Authenticator();
	pk_sign_in( PK_ADMIN );
	$c = pk_admin_send( 'zdz_pk_admin_options' )['challenge_token'];
	pk_same( 'challenge', pk_admin_send( 'zdz_pk_admin_register', $a->create( $c ), PK_SECOND )['why'], 'not for another account' );
	pk_same( 'challenge', pk_admin_send( 'zdz_pk_admin_register', $a->create( $c ) )['why'], 'and that used it up' );
	$c = pk_admin_send( 'zdz_pk_admin_options' )['challenge_token'];
	pk_sign_in( PK_ADMIN_2 );
	pk_same( 'challenge', pk_admin_send( 'zdz_pk_admin_register', $a->create( $c ) )['why'], 'not from another administrator\'s session' );
	$c = pk_admin_send( 'zdz_pk_admin_options' )['challenge_token'];
	pk_later( 121 );
	pk_same( 'challenge', pk_admin_send( 'zdz_pk_admin_register', $a->create( $c ) )['why'], 'not after two minutes' );
	$c = pk_admin_send( 'zdz_pk_admin_options' )['challenge_token'];
	pk_same( true, pk_admin_send( 'zdz_pk_admin_register', $a->create( $c ) )['ok'], 'in time it is kept' );
	pk_same( 'challenge', pk_admin_send( 'zdz_pk_admin_register', $a->create( $c ) )['why'], 'and once only' );
	pk_same( 'exists', pk_add( $a )['why'], 'the same passkey is not kept twice' );
} );

pk_case( 'an account has at most five passkeys', function () {
	for ( $i = 0; $i < 5; $i++ ) {
		pk_yes( pk_add( new ZDZ_Test_Passkey_Authenticator() )['ok'], 'passkey ' . ( $i + 1 ) );
	}
	pk_same( 'full', pk_add( new ZDZ_Test_Passkey_Authenticator() )['why'], 'the sixth' );
	$creds = pk_meta( PK_ACCOUNT, 'zdz_pk_creds' );
	$GLOBALS['zdz_test_user_meta'][ PK_ACCOUNT ]['zdz_pk_creds'] = array_slice( $creds, 0, 4, true );
	pk_sign_in( PK_ADMIN );
	$a = new ZDZ_Test_Passkey_Authenticator();
	$c = pk_admin_send( 'zdz_pk_admin_options' )['challenge_token'];
	$GLOBALS['zdz_test_user_meta'][ PK_ACCOUNT ]['zdz_pk_creds'] = $creds;   // another administrator added the fifth meanwhile
	pk_same( 'full', pk_admin_send( 'zdz_pk_admin_register', $a->create( $c ) )['why'], 'or one that was asked for while there was room' );
	pk_sign_in( PK_ADMIN );
	pk_lacks( 'data-pk-admin="3"', pk_section(), 'and the button is gone' );
	if ( ZDZ_Passkey::gate_asks() ) {
		pk_has( 'data-pk-admin="4"', pk_section(), 'for that account only' );
	}
} );

/* ══ the section on Zorderz -> Privacy View ═════════════════════════════════════════════════════════════════════════ */

pk_case( 'the switch is not turned on where nothing would hold, or nobody could confirm', function () {
	pk_add( new ZDZ_Test_Passkey_Authenticator() );
	pk_sign_in( PK_ADMIN );
	$never = function ( $why ) {
		pk_has( 'Not changed: the account would be held with no way to confirm.', pk_notice( pk_press( 'require', array( 'zdz_pk_on' => '1' ) ) ), $why );
		pk_same( false, ZDZ_Passkey::required( PK_ACCOUNT ), $why . ': it is off' );
	};
	$GLOBALS['zdz_test_home'] = 'http://app.example.com';
	$never( 'a site without https' );
	pk_has( 'only on a site whose address starts with https://', pk_section(), 'the section says why' );
	unset( $GLOBALS['zdz_test_home'] );
	$GLOBALS['zdz_test_pk_admin'] = 'https://office.example.com';
	$never( 'wp-admin at another address' );
	pk_has( 'wp-admin opens at office.example.com, and the site itself at app.example.com', pk_section(), 'the section says which' );
	pk_lacks( 'data-pk-admin', pk_section(), 'and no passkey can be added from there' );
	unset( $GLOBALS['zdz_test_pk_admin'] );
	ZDZ_Passkey::$lib_dir = '/nowhere';
	$never( 'no library' );
	ZDZ_Passkey::$lib_dir = null;
	if ( ! ZDZ_Passkey::gate_asks() ) {
		$never( 'a gate that asks nobody' );
		pk_has( 'cannot hold a sign-in', pk_section(), 'the section says so' );
	}
	pk_require();
	$GLOBALS['zdz_test_home'] = 'http://app.example.com';
	pk_sign_in( PK_ADMIN );
	pk_same( 'A passkey is no longer required for this account.', pk_notice( pk_press( 'require' ) ), 'turning it off always works' );
	pk_same( false, ZDZ_Passkey::required( PK_ACCOUNT ), 'off' );
} );

pk_case( 'an administrator requires a passkey: every sign-in the account has is held', function () {
	pk_needs_gate();
	pk_add( new ZDZ_Test_Passkey_Authenticator() );
	$token = pk_sign_in();
	pk_sign_in( PK_ADMIN );
	$html = pk_press( 'require', array( 'zdz_pk_on' => '1' ) );
	pk_same( 'A passkey is now required. Every sign-in the account has is held until a passkey confirms it.', pk_notice( $html ), 'what the screen says' );
	pk_same( array( true, 1 ), array( ZDZ_Passkey::required( PK_ACCOUNT ), ZDZ_Passkey::epoch( PK_ACCOUNT ) ), 'it is on, in a new round' );
	pk_same( array( array( PK_ADMIN, 'passkey_required', 'Privacy View account 3: passkey required' ) ), pk_audit( 'passkey_required' ), 'the audit log' );
	pk_same( 'Nothing to change.', pk_notice( pk_press( 'require', array( 'zdz_pk_on' => '1' ) ) ), 'pressing it again changes nothing' );
	pk_with( $token );
	pk_yes( ZDZ_Passkey::held( PK_ACCOUNT ), 'the account is held' );
} );

pk_case( '"Hold every sign-in again" and removing a passkey start a new round', function () {
	list( $a, $token ) = pk_ready();
	$b = new ZDZ_Test_Passkey_Authenticator();
	pk_add( $b );
	pk_confirm( $a );
	pk_sign_in( PK_ADMIN );
	pk_same( 'Every sign-in the account has is held again until a passkey confirms it.', pk_notice( pk_press( 'hold' ) ), 'held again' );
	pk_with( $token );
	pk_yes( ZDZ_Passkey::held( PK_ACCOUNT ), 'the passed session waits again' );
	pk_same( true, pk_confirm( $a )['ok'], 'and can pass again' );
	pk_sign_in( PK_ADMIN );
	pk_same( 'Removed. Every sign-in the account has is held until a passkey confirms it again.', pk_notice( pk_press( 'remove', array( 'zdz_pk_key' => ZDZ_Passkey::fp( $b->id ) ) ) ), 'the other passkey removed' );
	pk_with( $token );
	pk_yes( ZDZ_Passkey::held( PK_ACCOUNT ), 'held again' );
	pk_same( 'credential', pk_confirm( $b )['why'], 'the removed one no longer confirms' );
	pk_same( true, pk_confirm( $a )['ok'], 'the one it still has does' );
	pk_sign_in( PK_ADMIN );
	pk_has( 'The account has no passkey now: add one to let it in.', pk_notice( pk_press( 'remove', array( 'zdz_pk_key' => ZDZ_Passkey::fp( $a->id ) ) ) ), 'the last one removed' );
	pk_has( 'That passkey is not on the account', pk_notice( pk_press( 'remove', array( 'zdz_pk_key' => ZDZ_Passkey::fp( $a->id ) ) ) ), 'twice is once' );
	pk_same( array( 'passkey_held', 'passkey_removed', 'passkey_removed' ), array_column( pk_audit( 'passkey_held', 'passkey_removed' ), 1 ), 'the audit log' );
	pk_with( $token );
	pk_same( 'none', pk_attr( pk_page()[1], 'data-state' ), 'and the account waits for a passkey to be added' );
} );

pk_case( 'the section\'s buttons ask who presses them', function () {
	list( $a ) = pk_ready();
	$form = array( 'zdz_pk_do' => 'require', 'zdz_pk_uid' => (string) PK_ACCOUNT );
	pk_sign_in( PK_ADMIN );
	try {
		pk_section( $form + array( '_wpnonce' => 'abcdef0123' ) );
		pk_yes( false, 'a form with no good token must go no further' );
	} catch ( ZDZ_Test_Passkey_Stop $e ) {
		pk_same( 'nonce', $e->getMessage(), 'stopped by WordPress\'s own check' );
	}
	foreach ( array( PK_PERSON, PK_SECOND ) as $who ) {
		pk_sign_in( $who );
		pk_same( '', pk_press( 'require' ), 'the section is not there for account ' . $who );
	}
	pk_sign_in( PK_ADMIN );
	zdz_test_signin_view_as( 'zdz_sales' );
	$html = pk_press( 'require' );
	pk_has( 'Not changed: only an administrator, signed in as themselves', pk_notice( $html ), 'not while viewing as someone else' );
	pk_lacks( '<button', $html, 'and there are no buttons then' );
	zdz_test_signin_as( PK_ADMIN );
	pk_has( 'Not changed', pk_notice( pk_press( 'require', array(), PK_PERSON ) ), 'not for an account that is not in Privacy View' );
	pk_same( 'That button was not understood.', pk_notice( pk_press( 'open-sesame' ) ), 'nor a button that is not there' );
	pk_same( true, ZDZ_Passkey::required( PK_ACCOUNT ), 'the passkey is still required' );
} );

pk_case( 'on a WordPress network only a network administrator may', function () {
	pk_sign_in( PK_ADMIN );
	pk_same( true, ZDZ_Passkey::may_manage(), 'on one site, an administrator' );
	$GLOBALS['zdz_test_pk_network'] = array( PK_ADMIN_2 );
	pk_same( false, ZDZ_Passkey::may_manage(), 'on a network, one site\'s administrator may not' );
	pk_sign_in( PK_ADMIN_2 );
	pk_same( true, ZDZ_Passkey::may_manage(), 'the network\'s may' );
	pk_same( false, ZDZ_Passkey::may_manage( PK_ADMIN ), 'and only for themselves' );
} );

pk_case( 'the section shows where each account stands', function () {
	$a = new ZDZ_Test_Passkey_Authenticator();
	zdz_test_signin_user( PK_SECOND, 'blake@example.com', 'Blake <b>Sample</b>', array( 'zdz_owner' ) );
	pk_add( $a, array( 'flags' => 0x5D ) );
	pk_require();
	pk_sign_in();
	pk_confirm( $a );
	pk_sign_in( PK_ADMIN );
	$html = pk_section();
	pk_has( '<h3>Devin Example</h3><p><strong>A passkey is required.</strong> Its sign-ins are held until a passkey confirms them.</p>', $html, 'one account' );
	pk_has( 'Blake &lt;b&gt;Sample&lt;/b&gt;', $html, 'the other, its name as text' );
	pk_has( 'Not required: this account signs in with its link or code alone.', $html, 'where it stands' );
	pk_has( 'Passkey 1 · ' . substr( ZDZ_Passkey::fp( $a->id ), 0, 8 ), $html, 'the passkey' );
	pk_has( '(synced: its keychain can copy it to the same person&#039;s other devices)', $html, 'that it syncs' );
	pk_has( '(by Morgan Example)', $html, 'who added it' );
	pk_has( 'a sign-in was confirmed (the account)', $html, 'the events, in words' );
	pk_has( 'passkey 1 was added (Morgan Example)', $html, 'who did what' );
	pk_lacks( 'BEGIN PUBLIC KEY', $html, 'no key' );
	pk_lacks( bin2hex( $a->id ), $html, 'no passkey id' );
	pk_lacks( '—', $html, 'no long dash' );
} );

pk_case( 'the section\'s script gets the site\'s own name and its words', function () {
	pk_needs_gate();
	pk_sign_in( PK_ADMIN );
	pk_has( 'data-pk-admin="3" data-nonce="' . wp_create_nonce( 'zdz_pk_admin_3' ) . '"', pk_section(), 'the button' );
	$s = $GLOBALS['zdz_test_pk_scripts']['zdz-passkey-admin-js'];
	pk_has( '/wp-content/themes/zorderz/assets/js/passkey-admin.js', $s['src'], 'the script' );
	pk_yes( 1 === preg_match( '/\Awindow\.zdzPkAdmin = (\{.*\});\z/s', $s['before'], $m ), 'its settings' );
	pk_same( array( 'ajax' => 'https://app.example.com/wp-admin/admin-ajax.php', 'site' => 'Example Co', 'words' => ZDZ_Passkey::admin_words() ), json_decode( $m[1], true ), 'what they say' );
} );

pk_case( 'with no account in Privacy View the section says where to start', function () {
	unset( $GLOBALS['zdz_test_user_meta'][ PK_ACCOUNT ], $GLOBALS['zdz_test_user_meta'][ PK_SECOND ] );
	pk_sign_in( PK_ADMIN );
	$html = pk_section();
	pk_has( 'No account is in Privacy View. Turn it on for an account on its user profile first.', $html, 'what to do' );
	pk_lacks( '<button', $html, 'no buttons' );
} );

/* ══ the notices ════════════════════════════════════════════════════════════════════════════════════════════════════ */

pk_case( 'every administrator is told of an add: in the bell, and by an email no setting turns off', function () {
	zdz_test_signin_user( PK_SECOND, 'blake@example.com', 'Blake Sample', array( 'administrator' ) );   // an administrator account in Privacy View
	$GLOBALS['zdz_test_user_meta'][ PK_ADMIN_2 ]['zdz_alert_prefs'] = array( 'passkey_change' => array() );
	pk_add( new ZDZ_Test_Passkey_Authenticator() );
	$when = gmdate( 'j M Y, g:i a', ZDZ_Test_Passkey_Clock::$now );
	pk_same( array( 'morgan@example.com', 'robin@example.com' ), array_column( pk_mails(), 'to' ), 'both administrators by email; no account in Privacy View' );
	$m = pk_mails()[0];
	pk_same( '[Example Co] Devin Example: Passkey 1 was added', $m['subject'], 'its subject, from the business' );
	pk_same( "Passkey 1 was added for Devin Example by Morgan Example, $when, from 203.0.113.10, Chrome/120 Windows. If that was not you or someone you know of, open Zorderz → Privacy View now: remove any passkey you did not add, and press \"Hold every sign-in again\".\n\nhttps://app.example.com/wp-admin/admin.php?page=zdz-privacy-view", $m['message'], 'its words' );
	$bell = $GLOBALS['wpdb']->notices();
	pk_same( array( array( PK_ADMIN, 'passkey_change', 'Devin Example: Passkey 1 was added' ) ), array_map( function ( $n ) { return array( $n['to'], $n['type'], $n['title'] ); }, $bell ), 'the bell, only for the one who keeps it on' );
} );

pk_case( 'one administrator\'s notice failing never stops the others', function () {
	$GLOBALS['zdz_test_filters']['zim_queue_notice'] = function () { throw new RuntimeException( 'no push' ); };
	pk_yes( pk_add( new ZDZ_Test_Passkey_Authenticator() )['ok'], 'the passkey is added all the same' );
	pk_same( array( 'morgan@example.com', 'robin@example.com' ), array_column( pk_mails(), 'to' ), 'and both have their email' );
	$GLOBALS['zdz_test_signin_mail_ok'] = false;
	unset( $GLOBALS['zdz_test_filters']['zim_queue_notice'] );
	$GLOBALS['zdz_test_user_meta'][ PK_ADMIN_2 ]['zdz_alert_prefs'] = array( 'passkey_change' => array() );
	zdz_test_signin_as( PK_ADMIN );
	pk_same( 1, ZDZ_Passkey::changed( PK_ACCOUNT, 'x', 'X was turned on', '' ), 'only those something reached are counted: here, by the bell alone' );
} );

pk_case( 'every button of the section is told too', function () {
	list( $a ) = pk_ready();
	$GLOBALS['zdz_test_signin_mail'] = array();
	pk_sign_in( PK_ADMIN );
	pk_press( 'hold' );
	pk_press( 'remove', array( 'zdz_pk_key' => ZDZ_Passkey::fp( $a->id ) ) );
	pk_press( 'require' );
	pk_press( 'require' );   // already off: nothing to tell
	pk_same( array( 'Every sign-in was held again', 'Passkey 1 was removed', 'A passkey is no longer required' ), array_map( function ( $m ) {
		return substr( $m['subject'], strlen( '[Example Co] Devin Example: ' ) );
	}, pk_mails( 'robin@example.com' ) ), 'one email each' );
} );

pk_case( 'another change to what the account may see is kept in its events and told the same way', function () {
	pk_sign_in( PK_ADMIN );
	pk_same( 2, ZDZ_Passkey::changed( PK_ACCOUNT, 'aggregate figures on', 'Aggregate figures was turned on', 'Turn it off there if you did not expect it.' ), 'how many were told' );
	$log = pk_meta( PK_ACCOUNT, 'zdz_pk_log' );
	pk_same( array( 'aggregate figures on', PK_ADMIN, '203.0.113.10, Chrome/120 Windows' ), array( $log[0]['what'], $log[0]['by'], $log[0]['where'] ), 'the event' );
	pk_same( 0, count( array_filter( $GLOBALS['wpdb']->written, function ( $w ) { return 'zdz_audit_log' === substr( (string) $w[1], -13 ) && 'alert_sent' !== $w[2]['action_type']; } ) ), 'no audit row: whoever made the change writes that' );
	pk_has( 'Turn it off there if you did not expect it.', pk_mails()[0]['message'], 'its own closing sentence' );
	pk_lacks( 'remove any passkey', pk_mails()[0]['message'], 'and not the passkey one' );
	pk_has( 'aggregate figures on (Morgan Example)', pk_section(), 'and the section shows it as it was given' );
	$_COOKIE = array();
	zdz_test_signin_as( 0 );
	pk_same( 0, ZDZ_Passkey::changed( PK_ACCOUNT, 'aggregate figures off', 'Aggregate figures was turned off' ), 'nobody signed in: nothing, unless the site may have done it' );
	pk_same( 1, count( pk_meta( PK_ACCOUNT, 'zdz_pk_log' ) ), 'nothing is recorded either' );
	pk_same( 2, ZDZ_Passkey::changed( PK_ACCOUNT, 'aggregate figures off', 'Aggregate figures was turned off', '', true ), 'then it is told' );
	$last = pk_mails( 'robin@example.com' );
	pk_has( 'Aggregate figures was turned off for Devin Example by the site, ', end( $last )['message'], 'as made by the site' );
	pk_same( 0, ZDZ_Passkey::changed( 0, 'x', 'X', '', true ), 'no account' );
	pk_same( 0, ZDZ_Passkey::changed( PK_ACCOUNT, ' ', 'X', '', true ), 'nothing to say' );
} );

pk_case( 'the notice is a type an administrator can see and set', function () {
	$types  = array();
	$router = new class( $types ) {
		public $types;
		public function __construct( &$types ) { $this->types = &$types; }
		public function register_type( $key, $config ) { $this->types[ $key ] = $config; }
	};
	do_action( 'zdz_register_alert_types', $router );
	pk_same( array( 'passkey_change' ), array_keys( $types ), 'its type' );
	pk_same( array( 'in_app', 'push' ), $types['passkey_change']['default_channels'], 'the bell and push: its email goes on its own' );
	do_action( 'zdz_register_alert_types', null );   // nothing to register with: nothing happens
} );

/* ══ the events ═════════════════════════════════════════════════════════════════════════════════════════════════════ */

pk_case( 'failed tries never push the other events out', function () {
	for ( $i = 1; $i <= 55; $i++ ) {
		pk_private( 'log', PK_ACCOUNT, 'added passkey ' . $i, PK_ADMIN );
	}
	for ( $i = 1; $i <= 15; $i++ ) {
		pk_private( 'log', PK_ACCOUNT, 'failed: signature' );
	}
	for ( $i = 1; $i <= 5; $i++ ) {
		pk_private( 'log', PK_ACCOUNT, 'failed: page out of date (no match; no logged-in cookie)' );
	}
	$n = array_count_values( array_map( function ( $l ) { return ZDZ_Passkey::is_note( $l ) ? 'note' : ( ZDZ_Passkey::is_failure( $l ) ? 'fail' : 'ok' ); }, pk_meta( PK_ACCOUNT, 'zdz_pk_log' ) ) );
	pk_same( array( 'ok' => 50, 'fail' => 10, 'note' => 3 ), $n, 'the newest of each kind' );
	pk_same( 'added passkey 6', pk_events()[0], 'in the order they came' );
	pk_yes( ZDZ_Passkey::is_failure( array( 'what' => 'not added: key' ) ) && ZDZ_Passkey::is_failure( array( 'what' => 'held: five failed tries' ) ) && ! ZDZ_Passkey::is_failure( array( 'what' => 'passed' ) ) && ! ZDZ_Passkey::is_failure( 'junk' ), 'which are failures' );
} );

pk_case( 'the section tells each event in words', function () {
	foreach ( array( 'failed: origin', 'not added: key', 'held: five failed tries', 'failed: page out of date (not a page token)', 'every sign-in held again', 'passkey required', 'passkey not required', 'removed passkey 2' ) as $what ) {
		pk_private( 'log', PK_ACCOUNT, $what, 0 );
	}
	pk_sign_in( PK_ADMIN );
	$html = html_entity_decode( pk_section(), ENT_QUOTES, 'UTF-8' );
	foreach ( array( 'an answer was refused. That answer came from another address.', 'a passkey was not added. That passkey\'s key is not of a kind this site takes.', 'a sign-in was held after five failed tries',
		'the page was out of date (not a page token)', 'every sign-in was held again', 'a passkey was made required', 'a passkey is no longer required', 'passkey 2 was removed', 'Failed tries (the latest 4):' ) as $words ) {
		pk_has( $words, $html, 'the event' );
	}
} );

/* ══ Charts, and Company Data ═══════════════════════════════════════════════════════════════════════════════════════ */

pk_case( 'Charts opens to an account in Privacy View only with its passkey', function () {
	$ask = function ( $has, $uid ) {
		ZDZ_Passkey::forget();
		return apply_filters( 'zdz_charts_user_has_2fa', $has, $uid );
	};
	pk_sign_in( PK_PERSON );
	pk_same( array( true, false ), array( $ask( true, PK_PERSON ), $ask( false, PK_PERSON ) ), 'everyone else: the answer as it was' );
	$a = new ZDZ_Test_Passkey_Authenticator();
	pk_add( $a );
	pk_sign_in();
	pk_same( false, $ask( true, PK_ACCOUNT ), 'not while no passkey is required' );
	pk_require();
	pk_same( false, $ask( true, PK_ACCOUNT ), 'not while this session waits' );
	$token = pk_sign_in();
	pk_confirm( $a );
	pk_same( true, $ask( true, PK_ACCOUNT ), 'once it has passed' );
	pk_same( false, $ask( false, PK_ACCOUNT ), 'and never where the answer was already no' );
	pk_sign_in();
	pk_same( false, $ask( true, PK_ACCOUNT ), 'another session of it still waits' );
	$_COOKIE = array();
	pk_same( true, $ask( true, PK_ACCOUNT ), 'with no session on the request (work in the background), one that passed is enough' );
	pk_private( 'new_round', PK_ACCOUNT );
	pk_same( false, $ask( true, PK_ACCOUNT ), 'and none is left in a new round' );
	pk_same( 1, count( $GLOBALS['zdz_test_pk_hooks']['zdz_charts_user_has_2fa'] ?? array() ), 'answered on the shared question' );
} );

pk_case( 'none of it travels in a Company Data export, or comes in with an import', function () {
	require_once $GLOBALS['zdz_test_pk_root'] . '/zorderz/inc/class-zdz-data-portability.php';
	$secret = new ReflectionMethod( 'ZDZ_Data_Portability', 'is_secret' );
	$secret->setAccessible( true );
	foreach ( array( ZDZ_Passkey::REQUIRED, ZDZ_Passkey::CREDS, ZDZ_Passkey::EPOCH, ZDZ_Passkey::HANDLE, ZDZ_Passkey::LOG ) as $key ) {
		pk_same( true, $secret->invoke( null, $key ), $key );
	}
	pk_same( true, ZDZ_Data_Portability::is_non_portable_option( 'zdz_pk_lock_3' ), 'nor the fallback lock\'s row' );
	pk_same( false, ZDZ_Data_Portability::is_non_portable_option( 'zdz_business_profile' ), 'other settings do as before' );
} );

/* ══ the code emails and the audit log ══════════════════════════════════════════════════════════════════════════════ */

pk_case( 'everyone\'s code email reads as it always did', function () {
	$bridge = ZDZ_Magic_Link_Bridge::get_instance();
	$bridge->handle_send_code( new WP_REST_Request( array( 'email' => 'alex@example.com' ) ) );
	$sent = pk_mails( 'alex@example.com' )[0];
	pk_yes( 1 === preg_match( '/\AExample Co · Your login code: (\d{3} \d{3})\z/u', $sent['subject'], $m ), 'the subject ends with the code' );
	$words = "Hi Alex Example,\n\nYour login code for Example Co is:\n\n    {$m[1]}\n\nEnter this code in the app to log in. The code expires in 5 minutes and can only be used once.\n\nIf you didn't request this code, you can safely ignore this email.\n\nThanks,\nExample Co";
	pk_same( $words, $sent['message'], 'the words' );
	$link = $bridge->inject_otp_into_magic_login_email( array( 'to' => 'alex@example.com', 'subject' => 'Log in', 'message' => 'https://app.example.com/?magic-login=1', 'headers' => array(), 'attachments' => array() ) );
	pk_yes( 1 === preg_match( '/\AExample Co · Your login code: (\d{3} \d{3})\z/u', $link['subject'], $m2 ), 'the same subject in place of a sign-in link' );
	pk_same( str_replace( $m[1], $m2[1], $words ), $link['message'], 'and the same words' );
} );

pk_case( 'a code for an account in Privacy View says so, in both emails', function () {
	$bridge = ZDZ_Magic_Link_Bridge::get_instance();
	$both   = function () use ( $bridge ) {
		$GLOBALS['zdz_test_signin_mail'] = array();
		$bridge->handle_send_code( new WP_REST_Request( array( 'email' => 'devin@example.com' ) ) );
		$link = $bridge->inject_otp_into_magic_login_email( array( 'to' => 'devin@example.com', 'subject' => 'Log in', 'message' => 'https://app.example.com/?magic-login=1', 'headers' => array(), 'attachments' => array() ) );
		return array( pk_mails()[0], $link );
	};
	foreach ( $both() as $mail ) {
		pk_yes( 1 === preg_match( '/\AExample Co · Code for an account in Privacy View, not your own: (\d{3} \d{3})\z/u', $mail['subject'], $m ), 'the subject says whose, and ends with the code' );
		pk_same( 0, strpos( $mail['message'], "This code signs in Devin Example, an account in Privacy View, not a person's own account.\nIf you were signing in as yourself, don't use it: ask for a code with your own address.\n\nThe code for Example Co is:\n\n    {$m[1]}\n\n" ), 'the first lines' );
		pk_lacks( 'passkey', $mail['message'], 'a passkey is not promised where none is required' );
	}
	pk_require();
	foreach ( $both() as $mail ) {
		pk_has( 'It expires in 5 minutes and can only be used once. After it, the account still waits for its passkey on the computer.', $mail['message'], 'it is where one is' );
	}
} );

pk_case( 'a sign-in with a code is one row in the audit log', function () {
	$bridge = ZDZ_Magic_Link_Bridge::get_instance();
	$bridge->handle_send_code( new WP_REST_Request( array( 'email' => 'alex@example.com' ) ) );
	preg_match( '/(\d{3}) (\d{3})\z/', pk_mails()[0]['subject'], $m );
	$r = $bridge->handle_code_claim( new WP_REST_Request( array( 'email' => 'alex@example.com', 'code' => $m[1] . $m[2] ) ) );
	pk_yes( $r instanceof WP_REST_Response, 'the code signs Alex in' );
	pk_same( array( PK_PERSON ), array_column( pk_audit( 'login' ), 0 ), 'one row' );
	set_transient( 'zdz_mlb_token_example', false );
	$prefix = ( new ReflectionClass( 'ZDZ_Magic_Link_Bridge' ) )->getConstant( 'TRANSIENT_PREFIX' );
	set_transient( $prefix . 'token_example', array( 'user_id' => 12 ) );
	$r = $bridge->handle_claim( new WP_REST_Request( array( 'bridge_token' => 'example' ) ) );
	pk_yes( $r instanceof WP_REST_Response, 'a link opened in the app signs Jordan in' );
	pk_same( array( PK_PERSON, 12 ), array_column( pk_audit( 'login' ), 0 ), 'one row more' );
} );

pk_case( 'signing out is recorded, with the id WordPress hands over', function () {
	zdz_test_signin_as( 0 );   // WordPress has already signed the person out when it says so
	do_action( 'wp_logout', PK_PERSON );
	pk_same( array( array( PK_PERSON, 'logout', 'User logged out' ) ), pk_audit( 'logout' ), 'who it was' );
	zdz_test_signin_as( 12 );
	ZDZ_Admin_Dashboard::track_logout();
	pk_same( array( PK_PERSON, 12 ), array_column( pk_audit( 'logout' ), 0 ), 'a caller that passes none: whoever is still signed in' );
	zdz_test_signin_as( 0 );
	ZDZ_Admin_Dashboard::track_logout( 0 );
	pk_same( 2, count( pk_audit( 'logout' ) ), 'nobody: nothing' );
} );

/* ══ through the Privacy View gate ══════════════════════════════════════════════════════════════════════════════════ */

/** The gate's own answer at its last stage: '' let by, else why not. */
function pk_gate( $kind, array $get = array(), array $post = array(), array $o = array() ) {
	ZDZ_Passkey::forget();
	return ZDZ_Test_Kpv_Request::hit( $kind, $get, $post, $o );
}
/** A request answered by the gate itself (gate(), then ZDZ_Passkey::serve()): [ kind, status, body ]. */
function pk_through_gate( $kind, array $post = array() ) {
	ZDZ_Passkey::forget();
	ZDZ_Test_Kpv_Request::build( $kind, array(), $post );
	try {
		return pk_reply( function () { ZDZ_Privacy_View::gate(); } );
	} catch ( ZDZ_Test_Passkey_Stop $e ) {
		return array( $e->getMessage(), $e->data['status'], $e->data['data'] );
	}
}

pk_case( 'the gate and this class name the same two requests', function () {
	pk_needs_gate();
	pk_same( ZDZ_Passkey::AJAX, array_values( ZDZ_Privacy_View::PK_AJAX ), 'the two' );
	pk_same( array( 'action', 'nonce' ), array_values( ZDZ_Privacy_View::ajax_keys( 'zdz_pk_options' ) ), 'the first carries nothing' );
	pk_same( array( 'action', 'nonce', 'pk_id', 'pk_client', 'pk_auth', 'pk_sig', 'pk_user' ), array_values( ZDZ_Privacy_View::ajax_keys( 'zdz_pk_verify' ) ), 'the second the answer\'s five fields' );
	pk_same( array(), array_intersect( ZDZ_Passkey::AJAX, ZDZ_Test_Kpv_Request::all() ), 'and neither is on the account\'s own lists' );
} );

pk_case( 'a held session is refused everything on the account\'s lists, at every stage of the gate', function () {
	pk_needs_gate();
	list( $a ) = pk_ready();
	$asks = array( array( 'rest', array(), array() ), array( 'admin', array(), array() ), array( 'front', array( 'zdz_media' => '5', 't' => 'a', 's' => 'thumb' ), array() ) );
	foreach ( ZDZ_Test_Kpv_Request::all() as $action ) {
		$asks[] = array( 'ajax', array(), ZDZ_Test_Kpv_Request::own( $action ) );
	}
	$open = 0;
	foreach ( $asks as $ask ) {
		$what = $ask[0] . ' ' . ( $ask[2]['action'] ?? '' );
		pk_has( 'passkey:', pk_gate( ...$ask ), $what . ' at the gate' );
		ZDZ_Test_Kpv_Request::set( 'early_login', 'devin.example' );
		ZDZ_Passkey::forget();
		pk_has( 'passkey:', ZDZ_Test_Kpv_Request::early( ...$ask ), $what . ' before the plugins' );
	}
	pk_confirm( $a );
	foreach ( $asks as $ask ) {
		$open += '' === pk_gate( ...$ask ) ? 1 : 0;
	}
	pk_yes( $open >= 10, 'once it has passed, the lists apply as they always did (' . $open . ' of ' . count( $asks ) . ' open here)' );
} );

pk_case( 'what a held session may open: its page, its two requests, and signing out', function () {
	pk_needs_gate();
	pk_ready();
	pk_same( '', pk_gate( 'front' ), 'the home address' );
	pk_same( '', pk_gate( 'front', array( 'cb' => '1' ) ), 'reloaded by the app' );
	pk_has( 'passkey:', pk_gate( 'front', array(), array(), array( 'uri' => '/jobs/' ) ), 'no other page' );
	pk_same( '', pk_gate( 'login', array( 'action' => 'logout', '_wpnonce' => 'abcdef0123' ) ), 'signing out' );
	pk_yes( '' !== pk_gate( 'login', array(), array( 'log' => 'x', 'pwd' => 'y' ) ), 'not signing in there' );
	pk_same( '', pk_gate( 'ajax', array(), ZDZ_Test_Kpv_Request::own( 'zdz_pk_options' ) ), 'asking for a challenge' );
	pk_same( '', pk_gate( 'ajax', array(), ZDZ_Test_Kpv_Request::own( 'zdz_pk_verify' ) ), 'answering it' );
	pk_yes( '' !== pk_gate( 'ajax', array(), ZDZ_Test_Kpv_Request::own( 'zdz_pk_options', array( 'user_id' => '1' ) ) ), 'not with a field that is not its own' );
	pk_yes( '' !== pk_gate( 'ajax', ZDZ_Test_Kpv_Request::own( 'zdz_pk_options' ) ), 'not by GET' );
	pk_yes( '' !== pk_gate( 'ajax', array(), ZDZ_Test_Kpv_Request::own( 'zdz_pk_admin_options' ) ), 'and nothing that adds a passkey' );
} );

pk_case( 'the gate serves the page and the two requests, and closes them once the session has passed', function () {
	pk_needs_gate();
	list( $a ) = pk_ready();
	$page = pk_through_gate( 'front' );
	pk_same( array( 'page', 200, 'confirm' ), array( $page[0], $page[1], pk_attr( $page[2], 'data-state' ) ), 'the page' );
	$nonce = pk_attr( $page[2], 'data-nonce' );
	$ask   = pk_through_gate( 'ajax', array( 'action' => 'zdz_pk_options', 'nonce' => $nonce ) );
	pk_same( array( 'json', 200, true ), array( $ask[0], $ask[1], $ask[2]['success'] ), 'a challenge' );
	$no = pk_through_gate( 'ajax', array( 'action' => 'zdz_heartbeat_example', 'nonce' => $nonce ) );
	pk_same( array( 'json_error', 403, 'passkey' ), array( $no[0], $no[1], $no[2]['why'] ), 'anything else is refused, and says what it waits for' );
	$ok = pk_through_gate( 'ajax', array( 'action' => 'zdz_pk_verify', 'nonce' => $nonce ) + $a->get( $ask[2]['data']['challenge_token'] ) );
	pk_same( array( 'json', true, 'done' ), array( $ok[0], $ok[2]['success'], $ok[2]['data']['step'] ), 'the answer passes' );
	ZDZ_Test_Kpv_Request::build( 'front' );
	ZDZ_Passkey::forget();
	ZDZ_Passkey::$halt = function () { throw new ZDZ_Test_Passkey_Failed( 'the held page was served to a session that has passed' ); };
	ZDZ_Privacy_View::gate();
	ZDZ_Passkey::$halt = null;
	pk_yes( '' !== pk_gate( 'ajax', array(), ZDZ_Test_Kpv_Request::own( 'zdz_pk_options' ) ), 'its two requests are closed again' );
} );

pk_case( 'before the plugins, a database that does not answer holds the request', function () {
	pk_needs_gate();
	list( $a ) = pk_ready();
	pk_confirm( $a );
	ZDZ_Test_Kpv_Request::set( 'early_login', 'devin.example' );
	pk_same( '', ZDZ_Test_Kpv_Request::early( 'front' ), 'the passed session goes on' );
	$GLOBALS['wpdb']->silent = true;
	pk_same( '', ZDZ_Test_Kpv_Request::early( 'front' ), 'the home address stays open: the page is there' );
	pk_has( 'passkey:', ZDZ_Test_Kpv_Request::early( 'rest' ), 'and nothing else' );
} );

pk_case( 'with two sign-in cookies of one name, the event says which one made the page', function () {
	pk_needs_gate();
	list( , $token ) = pk_ready();
	$nonce = pk_attr( pk_page()[1], 'data-nonce' );
	$first = pk_sign_in();   // another sign-in of the account, sent ahead of the page's own
	$names = function ( $t ) { return LOGGED_IN_COOKIE . '=' . rawurlencode( pk_cookie( $t, PK_ACCOUNT ) ); };
	pk_with( $first, PK_ACCOUNT, array( LOGGED_IN_COOKIE ) );   // PHP keeps the first of two
	$_SERVER['HTTP_COOKIE'] = $names( $first ) . '; ' . $names( $token );
	ZDZ_Privacy_View::keep_cookies();
	pk_same( array( $first, $token ), array_column( ZDZ_Privacy_View::signin_cookie_tokens( LOGGED_IN_COOKIE ), 'token' ), 'both are seen, in the order they came' );
	pk_same( 'nonce', pk_send( 'zdz_pk_options', array(), $nonce )['why'], 'the page is refused' );
	$events = pk_events();
	pk_same( 'failed: page out of date (made with cookie 2 of 2, another sign-in)', end( $events ), 'and the event says why' );
	unset( $_SERVER['HTTP_COOKIE'] );
} );

/* ══ run ════════════════════════════════════════════════════════════════════════════════════════════════════════════ */

$zdz_test_pk_json = in_array( '--json', $argv, true );
$zdz_test_pk_only = (string) ( array_values( array_diff( array_slice( $argv, 1 ), array( '--json' ) ) )[0] ?? '' );
$zdz_test_pk_bad  = 0;
$zdz_test_pk_out  = array();
foreach ( $zdz_test_pk_cases as $zdz_test_pk_name => $zdz_test_pk_fn ) {
	if ( '' !== $zdz_test_pk_only && false === stripos( $zdz_test_pk_name, $zdz_test_pk_only ) ) {
		continue;
	}
	$zdz_test_pk_is  = 'ok';
	$zdz_test_pk_why = '';
	$zdz_test_pk_ob  = ob_get_level();
	try {
		pk_reset();
		$zdz_test_pk_fn();
		pk_same( array(), $GLOBALS['wpdb']->open_locks(), 'every lock is given back' );
	} catch ( ZDZ_Test_Passkey_Skipped $e ) {
		$zdz_test_pk_is  = 'skipped';
		$zdz_test_pk_why = $e->getMessage();
	} catch ( Throwable $e ) {
		$zdz_test_pk_is  = 'failed';
		$zdz_test_pk_why = ( $e instanceof ZDZ_Test_Passkey_Failed ? '' : get_class( $e ) . ' at ' . basename( $e->getFile() ) . ':' . $e->getLine() . ': ' ) . $e->getMessage();
		$zdz_test_pk_bad++;
	}
	while ( ob_get_level() > $zdz_test_pk_ob ) {
		ob_end_clean();
	}
	$zdz_test_pk_out[ $zdz_test_pk_name ] = array( $zdz_test_pk_is, $zdz_test_pk_why );
	if ( ! $zdz_test_pk_json ) {
		echo '  ', str_pad( $zdz_test_pk_is, 8 ), $zdz_test_pk_name, '' !== $zdz_test_pk_why ? "\n           " . $zdz_test_pk_why : '', "\n";
	}
}
if ( $zdz_test_pk_json ) {
	echo json_encode( $zdz_test_pk_out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
} else {
	echo "\n", count( $zdz_test_pk_out ), ' cases, ', $zdz_test_pk_bad, " failed\n";
}
exit( $zdz_test_pk_bad ? 1 : 0 );
