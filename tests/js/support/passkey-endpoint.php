<?php
/**
 * The site's side of the passkey script tests (passkey.test.mjs, passkey-admin.test.mjs): one request, answered by the
 * real ZDZ_Passkey, on the stand-ins the PHP cases use (tests/unit/support/passkey-env.php).
 *
 * Reads one JSON object from standard input and writes one to standard output. What a site keeps between requests (the
 * accounts' meta, their sessions among it, and the emails sent) is kept in the file "state" names. "do":
 *   start    a fresh site: an administrator and an account in Privacy View, both signed in; a passkey is required
 *   page     the held page                       -> status, html
 *   send     one of its two requests ("post")    -> status, body
 *   section  Zorderz -> Privacy View, as the administrator sees it -> html, script (its settings)
 *   admin    one of the administrator's two requests ("post")      -> status, body
 *   look     how things stand                    -> held, keys, events, mails
 * The held page and its replies go through the Privacy View masking, as they do on a site.
 *
 * @package Zorderz\Tests
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}
require dirname( __DIR__, 2 ) . '/unit/support/passkey-env.php';

const PK_ADMIN   = 1;
const PK_ACCOUNT = 3;

$in = json_decode( (string) stream_get_contents( STDIN ), true );
zdz_test_signin_reset();
$GLOBALS['wpdb'] = new ZDZ_Test_Passkey_DB();
zdz_test_signin_people();
$GLOBALS['zdz_test_options']['blogname'] = 'Example Co';
ZDZ_Passkey::$clock = function () { return ZDZ_Test_Passkey_Clock::$now; };
ZDZ_Passkey::boot();
ZDZ_Test_Kpv_Request::set( 'started', true );
ZDZ_Test_Kpv_Request::set( 'coder', new ZDZ_Test_Kpv_Coder() );

$keep = is_file( $in['state'] ) ? json_decode( (string) file_get_contents( $in['state'] ), true ) : null;
if ( 'start' === $in['do'] || ! is_array( $keep ) ) {
	$GLOBALS['zdz_test_user_meta'][ PK_ACCOUNT ]['zdz_pk_required'] = '1';
	$keep = array( 'tokens' => array() );
	foreach ( array( PK_ADMIN, PK_ACCOUNT ) as $uid ) {
		$keep['tokens'][ $uid ] = WP_Session_Tokens::get_instance( $uid )->create( ZDZ_Test_Passkey_Clock::$now + 86400 );
	}
	$keep['meta'] = $GLOBALS['zdz_test_user_meta'];
}
$GLOBALS['zdz_test_user_meta']   = $keep['meta'];
$GLOBALS['zdz_test_signin_mail'] = $keep['mails'] ?? array();

$as = function ( $uid ) use ( $keep ) {
	$cookie  = WP_User::get_data_by( 'id', $uid )->user_login . '|' . ( ZDZ_Test_Passkey_Clock::$now + 86400 ) . '|' . $keep['tokens'][ $uid ] . '|' . str_repeat( 'a', 64 );
	$_COOKIE = array( LOGGED_IN_COOKIE => $cookie, SECURE_AUTH_COOKIE => $cookie );
	zdz_test_signin_as( $uid );
	ZDZ_Passkey::forget();
};
$out               = array();
ZDZ_Passkey::$halt = function ( $kind, $status, $body ) use ( &$out ) {
	$out = array( 'status' => $status, 'json' === $kind ? 'body' : 'html' => $body );
};
switch ( $in['do'] ) {
	case 'page':
		$as( PK_ACCOUNT );
		ZDZ_Passkey::serve( PK_ACCOUNT, 'front' );
		$out['html'] = ZDZ_Privacy_View::mask_response( $out['html'], 'text/html; charset=utf-8' );
		break;
	case 'send':
		$as( PK_ACCOUNT );
		$_POST = $in['post'];
		ZDZ_Passkey::serve( PK_ACCOUNT, 'ajax' );
		$out['body'] = json_decode( ZDZ_Privacy_View::mask_response( json_encode( $out['body'] ), 'application/json; charset=utf-8' ), true );
		break;
	case 'section':
		$as( PK_ADMIN );
		if ( ! ZDZ_Passkey::gate_asks() ) {
			$out['skip'] = 'the Privacy View gate here has no passkey hold';
			break;
		}
		ob_start();
		ZDZ_Passkey::render_admin();
		$out = array( 'html' => ob_get_clean(), 'script' => $GLOBALS['zdz_test_pk_scripts']['zdz-passkey-admin-js']['before'] ?? '' );
		break;
	case 'admin':
		$as( PK_ADMIN );
		$_POST = $in['post'];
		do_action( 'wp_ajax_' . sanitize_key( $in['post']['action'] ?? '' ) );
		break;
	case 'look':
		$as( PK_ACCOUNT );
		$out = array(
			'held'   => ZDZ_Passkey::held( PK_ACCOUNT ),
			'keys'   => count( ZDZ_Passkey::creds( PK_ACCOUNT ) ),
			'events' => array_column( (array) ( $GLOBALS['zdz_test_user_meta'][ PK_ACCOUNT ]['zdz_pk_log'] ?? array() ), 'what' ),
			'mails'  => array_column( $GLOBALS['zdz_test_signin_mail'], 'subject' ),
			'nonce'  => ( function () use ( $as ) { $as( PK_ADMIN ); return wp_create_nonce( 'zdz_pk_admin_' . PK_ACCOUNT ); } )(),
			'words'  => ZDZ_Passkey::admin_words(),
		);
		break;
}
$keep['meta']  = $GLOBALS['zdz_test_user_meta'];
$keep['mails'] = $GLOBALS['zdz_test_signin_mail'];
file_put_contents( $in['state'], json_encode( $keep ) );
echo json_encode( $out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
