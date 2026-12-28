<?php
/**
 * The page "Waiting for the passkey" and its two requests over real HTTP, as a browser meets them.
 *
 * The cases (support/passkey-cases.php) catch each reply before it is sent. Here nothing is caught: PHP's own web
 * server fills the cookies, the address and the body, and ZDZ_Passkey sends its headers, its reply, and ends the
 * request. A software authenticator answers, the session passes, and the app opens. Where the Privacy View gate has
 * the passkey hold, each request goes through the gate's three stages first, in WordPress's order, and through the
 * masking of everything the account is sent; where it has none, straight to ZDZ_Passkey.
 *
 * Skipped, with a line saying so, where a local server cannot be started.
 *
 * Run: php tests/unit/test-passkey-served.php
 */

require __DIR__ . '/support/passkey-env.php';

const PK_ACCOUNT = 3;
const PK_PERSON  = 11;

function zdz_test_pk_site( $state ) {
	ZDZ_Test_Passkey_Clock::$now = time();
	zdz_test_signin_reset();
	$GLOBALS['wpdb'] = new ZDZ_Test_Passkey_DB();
	zdz_test_signin_people();
	ZDZ_Passkey::boot();
	if ( null !== $state ) {
		$GLOBALS['zdz_test_user_meta'] = $state['meta'];
	}
}

/* ── the server's side: one request, answered as the site would ───────────────────────────────────────────────────── */

if ( 'cli-server' === PHP_SAPI ) {
	$file = $_SERVER['DOCUMENT_ROOT'] . '/state.json';
	if ( ! is_file( $file ) ) {
		echo 'not yet';
		return;
	}
	$path = (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
	$ajax = '/wp-admin/admin-ajax.php' === $path;
	if ( $ajax ) {
		define( 'DOING_AJAX', true );
		define( 'WP_ADMIN', true );
	}
	function status_header( $code ) { http_response_code( $code ); }
	function nocache_headers() { header( 'Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private' ); }
	function wp_send_json( $data, $status = 200 ) {
		status_header( $status );
		header( 'Content-Type: application/json; charset=UTF-8' );
		echo json_encode( $data );
		exit;
	}
	$in = $_SERVER;
	zdz_test_pk_site( json_decode( (string) file_get_contents( $file ), true ) );
	register_shutdown_function( function () use ( $file ) {
		file_put_contents( $file, json_encode( array( 'meta' => $GLOBALS['zdz_test_user_meta'] ) ) );
	} );
	// zdz_test_signin_reset() cleared the request PHP had filled: it is read back from what PHP was sent
	parse_str( (string) ( $in['QUERY_STRING'] ?? '' ), $_GET );
	parse_str( 'POST' === $in['REQUEST_METHOD'] ? (string) file_get_contents( 'php://input' ) : '', $_POST );
	$_SERVER                  = $in;
	$_SERVER['PHP_SELF']      = $ajax ? $path : '/index.php';
	$GLOBALS['pagenow']       = $ajax ? 'admin-ajax.php' : 'index.php';
	$login                    = ZDZ_Passkey::cookie_logins()[0] ?? '';
	$uid                      = ZDZ_Passkey::uid_of_login( $login );
	ZDZ_Test_Kpv_Request::set( 'coder', new ZDZ_Test_Kpv_Coder() );
	try {
		if ( ZDZ_Privacy_View::is_on( $uid ) && ZDZ_Passkey::gate_asks() ) {
			$GLOBALS['zdz_pv_gate_names'] = array( LOGGED_IN_COOKIE, AUTH_COOKIE, SECURE_AUTH_COOKIE );
			ZDZ_Privacy_View::early_gate( $login );      // the must-use file, before any plugin
			zdz_test_signin_as( $uid );
			ZDZ_Privacy_View::early_confirm();           // plugins_loaded, first of all
			ZDZ_Privacy_View::gate();                    // after_setup_theme, first of all
		} elseif ( ZDZ_Privacy_View::is_on( $uid ) && ZDZ_Passkey::held( $uid ) ) {
			zdz_test_signin_as( $uid );
			ZDZ_Passkey::serve( $uid, $ajax ? 'ajax' : 'front' );
		}
	} catch ( ZDZ_Test_Passkey_Stop $e ) {
		wp_send_json( array( 'success' => false, 'data' => $e->data['data'] ), $e->data['status'] );   // the gate's own refusal
	}
	header( 'Content-Type: text/html; charset=utf-8' );
	echo '<!DOCTYPE html><html><body><p>The app</p></body></html>';
	return;
}

/* ── the browser's side ───────────────────────────────────────────────────────────────────────────────────────────── */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}
require __DIR__ . '/support/privacy-view-served.php';

$pass = 0;
$fail = 0;
function ok( $c, $w, $d = null ) {
	global $pass, $fail;
	$c ? $pass++ : $fail++;
	echo $c ? "  ok    $w\n" : "  FAIL  $w" . ( null !== $d ? ' -- ' . substr( (string) json_encode( $d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), 0, 700 ) : '' ) . "\n";
}

$dir = sys_get_temp_dir() . '/zdz-pk-' . bin2hex( random_bytes( 6 ) );
mkdir( $dir, 0700 );
$server = ZDZ_Test_Kpv_Server::start( __FILE__, array( 'variables_order' => 'EGPCS' ), $dir );
if ( ! $server ) {
	rmdir( $dir );
	echo "  skip  a local web server could not be started here\n\nAll 0 served passkey assertions passed.\n";
	exit( 0 );
}

// the site: the account has one passkey, it is required, and the account has just signed in; so has a person
zdz_test_pk_site( null );
$key         = new ZDZ_Test_Passkey_Authenticator();
$key->handle = bin2hex( random_bytes( 16 ) );
$ec          = openssl_pkey_get_details( $key->key );
$GLOBALS['zdz_test_user_meta'][ PK_ACCOUNT ] = array(
	'zdz_privacy_view' => '1',
	'zdz_pk_required'  => '1',
	'zdz_pk_handle'    => $key->handle,
	'zdz_pk_creds'     => array( ZDZ_Passkey::fp( $key->id ) => array( 'id' => bin2hex( $key->id ), 'pem' => $ec['key'], 'count' => 0, 'added' => time(), 'used' => 0, 'by' => 1, 'aaguid' => '', 'n' => 1, 'synced' => false ) ),
);
$cookies = array();
foreach ( array( PK_ACCOUNT, PK_PERSON ) as $uid ) {
	$token           = WP_Session_Tokens::get_instance( $uid )->create( time() + 86400 );
	$value           = rawurlencode( WP_User::get_data_by( 'id', $uid )->user_login . '|' . ( time() + 86400 ) . '|' . $token . '|' . str_repeat( 'a', 64 ) );
	$cookies[ $uid ] = array( 'Cookie' => LOGGED_IN_COOKIE . '=' . $value . '; ' . SECURE_AUTH_COOKIE . '=' . $value );
}
file_put_contents( $dir . '/state.json', json_encode( array( 'meta' => $GLOBALS['zdz_test_user_meta'] ) ) );

$get  = function ( $uid = PK_ACCOUNT, $uri = '/' ) use ( $server, $cookies ) {
	return $server->send( 'GET', $uri, null, $cookies[ $uid ] );
};
$post = function ( array $fields ) use ( $server, $cookies ) {
	return $server->send( 'POST', '/wp-admin/admin-ajax.php', http_build_query( $fields ), $cookies[ PK_ACCOUNT ] + array( 'Content-Type' => 'application/x-www-form-urlencoded; charset=UTF-8' ) );
};

$page = $get();
$head = strtolower( (string) $page['head'] );
ok( 200 === $page['status'] && 1 === preg_match( '/data-state="confirm".*data-nonce="([0-9a-f]{10})"/s', $page['text'], $m ), 'the home address is the page "Waiting for the passkey", with its token', $page );
$nonce = $m[1] ?? '';
ok( false === strpos( $page['text'], 'The app' ) && '</html>' === substr( trim( $page['text'] ), -7 ), 'and nothing after it' );
foreach ( array( 'content-type: text/html; charset=utf-8', 'x-frame-options: deny', "content-security-policy: frame-ancestors 'none'", 'referrer-policy: same-origin', 'x-robots-tag: noindex', 'no-store' ) as $h ) {
	ok( false !== strpos( $head, $h ), "it is sent with $h", $head );
}
ok( 200 === $get( PK_PERSON )['status'] && false !== strpos( $get( PK_PERSON )['text'], 'The app' ), 'a person\'s own sign-in is not asked for anything' );

$bad = $post( array( 'action' => 'zdz_pk_options', 'nonce' => 'abcdef0123' ) );
ok( 403 === $bad['status'] && 'nonce' === ( $bad['json']['data']['why'] ?? '' ), 'a request without the page\'s token is refused', $bad );
$ask = $post( array( 'action' => 'zdz_pk_options', 'nonce' => $nonce ) );
ok( 200 === $ask['status'] && true === ( $ask['json']['success'] ?? null ) && false !== strpos( strtolower( $ask['head'] ), 'application/json' ) && false !== strpos( strtolower( $ask['head'] ), 'no-store' ), 'with it, a challenge comes back, never kept by a cache', $ask );
$challenge = (string) ( $ask['json']['data']['challenge_token'] ?? '' );
$no        = $post( array( 'action' => 'zdz_pk_verify', 'nonce' => $nonce ) + $key->get( $challenge, array( 'origin' => 'https://app.example.net' ) ) );
ok( 403 === $no['status'] && 'origin' === ( $no['json']['data']['why'] ?? '' ), 'an answer from another address does not pass', $no );
ok( false !== strpos( $get()['text'], 'data-state="confirm"' ), 'and the session still waits' );
$challenge = (string) ( $post( array( 'action' => 'zdz_pk_options', 'nonce' => $nonce ) )['json']['data']['challenge_token'] ?? '' );
$yes       = $post( array( 'action' => 'zdz_pk_verify', 'nonce' => $nonce ) + $key->get( $challenge ) );
ok( 200 === $yes['status'] && 'done' === ( $yes['json']['data']['step'] ?? '' ) && 'Confirmed.' === ( $yes['json']['data']['message'] ?? '' ), 'the computer\'s answer does', $yes );
ok( false !== strpos( $get()['text'], 'The app' ), 'and the app opens' );

if ( ZDZ_Passkey::gate_asks() ) {
	$state = json_decode( (string) file_get_contents( $dir . '/state.json' ), true );
	$state['meta'][ PK_ACCOUNT ]['zdz_pk_epoch'] = 1;   // "Hold every sign-in again"
	file_put_contents( $dir . '/state.json', json_encode( $state ) );
	foreach ( array( 'the app\'s own requests' => $post( array( 'action' => 'zdz_example', 'nonce' => $nonce ) ), 'a REST route' => $get( PK_ACCOUNT, '/wp-json/zorderz/v1/notifications/unread-count' ), 'another page' => $get( PK_ACCOUNT, '/jobs/' ) ) as $what => $r ) {
		ok( 403 === $r['status'] && false === strpos( $r['text'], 'The app' ) && false !== strpos( $r['text'], 'passkey' ), "while it waits, $what: refused, and told what it waits for", $r );
	}
	ok( false !== strpos( $get()['text'], 'data-state="confirm"' ), 'its own page is there' );
}
$log = is_file( $server->log ) ? (string) file_get_contents( $server->log ) : '';
ok( '' !== $nonce && false === strpos( $log, $nonce ) && ( '' === $challenge || false === strpos( $log, $challenge ) ) && false === strpos( $log, 'PHP Warning' ) && false === strpos( $log, 'PHP Fatal' ), 'the server\'s log holds no token, no challenge and no warning', substr( $log, -700 ) );

$server->stop();
@unlink( $dir . '/state.json' );
rmdir( $dir );
echo $fail ? "\n$pass passed, $fail failed\n" : "\nAll {$pass} served passkey assertions passed.\n";
exit( $fail ? 1 : 0 );
