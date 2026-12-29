<?php
/**
 * An account in Privacy View whose sign-in waits for its passkey: what the gate opens, and what it says.
 *
 * The gate asks the passkey service (ZDZ_Passkey; a stand-in here) whether this session is held, at each of its three
 * looks. While it is: the home address, its page's two requests and signing out, and nothing on the account's lists.
 * Once the session has passed, the two requests are closed and the lists hold as always. No answer, or an error, holds.
 *
 * The class of that name is the site's own, so this runs in a process of its own (PrivacyViewPasskeyHoldTest runs it).
 *
 * Run: php tests/unit/test-privacy-view-passkey-hold.php
 */
if ( 'cli' !== PHP_SAPI ) {
	exit;
}
require dirname( __DIR__ ) . '/bootstrap-unit.php';
error_reporting( E_ALL );
$raised = array();
set_error_handler( function ( $no, $msg, $file, $line ) use ( &$raised ) {
	$raised[] = basename( $file ) . ':' . $line . ' ' . $msg;
	return true;
} );
$log = tempnam( sys_get_temp_dir(), 'zdzpk' );
ini_set( 'error_log', $log );
$pass = 0;
$fail = 0;
function ok( $c, $w, $d = null ) {
	global $pass, $fail;
	if ( $c ) {
		$pass++;
		echo "  ok    $w\n";
	} else {
		$fail++;
		echo "  FAIL  $w" . ( null !== $d ? ' -- ' . substr( (string) json_encode( $d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), 0, 700 ) : '' ) . "\n";
	}
}
/** The end of a request: what was sent. */
final class ZDZ_Test_Pkh_End extends Exception { public $sent; public function __construct( $sent ) { parent::__construct( 'end' ); $this->sent = $sent; } }
function wp_die( $m = '', $t = '', $a = array() ) { throw new ZDZ_Test_Pkh_End( array( 'page', $m, $a['response'] ?? 0 ) ); }
function wp_send_json_error( $d = null, $s = 200 ) { throw new ZDZ_Test_Pkh_End( array( 'json', $d, $s ) ); }
function esc_html__( $s ) { return htmlspecialchars( $s, ENT_QUOTES ); }
/** The passkey service, saying what a check tells it to. */
final class ZDZ_Passkey {
	public static $held   = true;
	public static $early  = array( 9 );
	public static $asked  = array();
	public static $served = array();
	public static function held( $uid ) { self::$asked[] = $uid; if ( self::$held instanceof Throwable ) { throw self::$held; } return self::$held; }
	public static function early_uids( array $logins ) { self::$asked[] = $logins; return self::$early; }
	public static function serve( $uid, $kind ) { self::$served[] = array( $uid, $kind ); throw new ZDZ_Test_Pkh_End( array( 'served', $uid, $kind ) ); }
}
require __DIR__ . '/support/privacy-view-gate-doubles.php';

$fresh = function () {
	ZDZ_Test_Kpv_Request::reset();
	ZDZ_Test_Kpv_Request::people();
	ZDZ_Passkey::$held   = true;
	ZDZ_Passkey::$early  = array( 9 );
	ZDZ_Passkey::$asked  = array();
	ZDZ_Passkey::$served = array();
};
$hit  = function ( ...$a ) { return ZDZ_Test_Kpv_Request::hit( ...$a ); };
$post = function ( $action, array $extra = array() ) { return array( 'action' => $action, 'nonce' => 'n' ) + $extra; };
$five = array( 'pk_id' => 'a1', 'pk_client' => 'b2', 'pk_auth' => 'c3', 'pk_sig' => 'd4', 'pk_user' => 'e5' );
/** The gate itself: what ended the request, or null. */
$gate = function () { ob_start(); try { ZDZ_Privacy_View::gate(); return null; } catch ( ZDZ_Test_Pkh_End $e ) { return $e->sent; } finally { while ( ob_get_level() > 0 ) { ob_end_clean(); } } };

echo "\n== while it waits ==\n";
$fresh();
ok( '' === $hit( 'front', array( 'cb' => '1' ) ), 'its page at the home address opens' );
ok( '' === $hit( 'ajax', array(), $post( 'zdz_pk_options' ) ) && '' === $hit( 'ajax', array(), $post( 'zdz_pk_verify', $five ) ), 'and its two requests, each with exactly its fields' );
ok( '' !== $hit( 'ajax', array(), $post( 'zdz_pk_options', array( 'pk_id' => 'x' ) ) ) && '' !== $hit( 'ajax', array(), $post( 'zdz_pk_verify', $five + array( 'x' => '1' ) ) ), 'one field more: refused' );
ok( '' !== $hit( 'ajax', array( 'action' => 'zdz_pk_options', 'nonce' => 'n' ) ), 'never by GET' );
ok( '' === $hit( 'login', array( 'action' => 'logout' ) ), 'signing out' );
foreach ( array(
	'a chat read'          => array( 'ajax', array(), $post( 'zana_list_sessions' ) ),
	'the keep-alive'       => array( 'ajax', array(), $post( 'zdz_fresh_nonce' ) ),
	'an ask to see a photo' => array( 'ajax', array(), $post( 'zdz_pv_ask_state', array( 'media_id' => '1' ) ) ),
	'a REST read'          => array( 'rest' ),
	'a wp-admin screen'    => array( 'admin' ),
	'a photo'              => array( 'front', array( 'zdz_media' => '41', 't' => 'x' ) ),
	'the version beacon'   => array( 'front', array(), array(), array( 'uri' => '/zdz-version' ) ),
) as $what => $r ) {
	$why = $hit( ...$r );
	ok( 0 === strpos( $why, 'passkey:' ) && 'passkey' === ZDZ_Privacy_View::why_word( $why ), $what . ': refused, and the word for why is "passkey"', $why );
}
$r = ZDZ_Privacy_View::guard_rest( null, null, new class() { public function get_method() { return 'GET'; } public function get_route() { return '/zorderz/v1/consent'; } } );
while ( ob_get_level() > 0 ) {
	ob_end_clean();   // (it started the output filter)
}
ok( $r instanceof WP_Error, 'the second look at a REST read refuses it too' );

echo "\n== once it has passed ==\n";
$fresh();
ZDZ_Passkey::$held = false;
ok( '' === $hit( 'ajax', array(), $post( 'zana_list_sessions' ) ), 'the lists hold as always' );
ok( 'ajax:zdz_pk_options' === $hit( 'ajax', array(), $post( 'zdz_pk_options' ) ) && 'ajax:zdz_pk_verify' === $hit( 'ajax', array(), $post( 'zdz_pk_verify', $five ) ), 'and its two requests are closed' );
$GLOBALS['zdz_test_filters']['zdz_privacy_view_allowed_ajax'] = function ( $a ) { return array_merge( $a, array( 'zdz_pk_verify' ) ); };
ok( '' !== $hit( 'ajax', array(), $post( 'zdz_pk_verify', $five ) ), 'whatever an app adds to the list' );

echo "\n== no answer holds ==\n";
foreach ( array( 'an error' => new RuntimeException( 'x' ), 'nothing' => null, 'a word' => 'no' ) as $what => $says ) {
	$fresh();
	ZDZ_Passkey::$held = $says;
	ok( 0 === strpos( $hit( 'ajax', array(), $post( 'zana_list_sessions' ) ), 'passkey:' ), $what );
}

echo "\n== who is asked about, at each look ==\n";
$fresh();
$GLOBALS['zdz_pv_gate_names'] = array( 'wordpress_logged_in_example' );
$_COOKIE = array( 'wordpress_logged_in_example' => 'second|1|t|h' );
ZDZ_Test_Kpv_Request::set( 'early_login', 'viewer' );
ZDZ_Passkey::$held = false;
$why = ZDZ_Test_Kpv_Request::early( 'ajax', array(), $post( 'zana_list_sessions' ) );
ok( '' === $why && array( 'viewer', 'second' ) === ZDZ_Passkey::$asked[0] && 9 === ZDZ_Passkey::$asked[1], 'before the plugins: every login its cookies name', array( $why, ZDZ_Passkey::$asked ) );
ZDZ_Passkey::$early = null;
ok( 0 === strpos( ZDZ_Test_Kpv_Request::early( 'ajax', array(), $post( 'zana_list_sessions' ) ), 'passkey:' ), 'no answer from the database there: held' );
ZDZ_Passkey::$early = array();
ZDZ_Passkey::$held  = true;
ok( '' === ZDZ_Test_Kpv_Request::early( 'ajax', array(), $post( 'zana_list_sessions' ) ), 'none of them needs one: judged at the next look' );
ZDZ_Passkey::$asked = array();
ZDZ_Test_Kpv_Request::build( 'ajax', array(), $post( 'zana_list_sessions' ) );
$said = null;
ZDZ_Privacy_View::$halt = function ( $why, $json, $body ) use ( &$said ) { $said = array( $why, $json, $body ); };
ZDZ_Privacy_View::early_confirm();
ok( array( 9 ) === ZDZ_Passkey::$asked && 'passkey:ajax:zana_list_sessions' === $said[0], 'at plugins_loaded: the account WordPress\'s cookie check named', array( ZDZ_Passkey::$asked, $said ) );
$j = json_decode( $said[2], true );
ok( 'passkey' === $j['data']['why'] && 0 === strpos( $j['data']['message'], 'This account is waiting for its passkey' ), 'and the refusal says so', $j );
ZDZ_Test_Kpv_Request::build( 'front', array(), array(), array( 'uri' => '/example/' ) );
$GLOBALS['pagenow'] = 'index.php';
ZDZ_Privacy_View::early_confirm();
ok( false !== strpos( $said[2], '<a href="/wp-login.php?action=logout">Sign out</a>' ) && false !== strpos( $said[2], '<a href="/">Open the home page</a>' ) && strpos( $said[2], 'Sign out' ) < strpos( $said[2], 'Open the home page' ), 'as a page: the way out first, then the home page', $said[2] );
unset( $GLOBALS['zdz_pv_gate_names'] );

echo "\n== the gate ==\n";
$fresh();
ZDZ_Test_Kpv_Request::build( 'front' );
ok( array( 'served', 9, 'front' ) === $gate(), 'its page is the service\'s to send, before any app\'s init' );
ZDZ_Test_Kpv_Request::build( 'ajax', array(), $post( 'zdz_pk_options' ) );
ok( array( 'served', 9, 'ajax' ) === $gate(), 'and so are its two requests' );
ZDZ_Test_Kpv_Request::build( 'ajax', array(), $post( 'zana_list_sessions' ) );
$s = $gate();
ok( 'json' === $s[0] && 403 === $s[2] && 'passkey' === $s[1]['why'], 'anything else: 403, and why', $s );
ZDZ_Test_Kpv_Request::build( 'admin' );
$s = $gate();
ok( 'page' === $s[0] && 403 === $s[2] && false !== strpos( $s[1], 'Sign out' ) && false !== strpos( $s[1], 'waiting for its passkey' ), 'as a page, with the way out', $s );
$fresh();
ZDZ_Passkey::$held = false;
ZDZ_Test_Kpv_Request::build( 'front' );
ok( null === $gate() && ! ZDZ_Passkey::$served, 'a session that has passed is the app\'s as always' );

echo "\n== the sign-in cookies a request carried ==\n";
$fresh();
$GLOBALS['zdz_pv_gate_names'] = array( 'wordpress_logged_in_example' );
$_COOKIE                = array( 'wordpress_logged_in_example' => 'viewer|9999999999|first|h', 'other' => 'x' );
$_SERVER['HTTP_COOKIE'] = 'other=x; wordpress_logged_in_example=viewer%7C9999999999%7Cfirst%7Ch; wordpress_logged_in_example=viewer%7C9999999999%7Csecond%7Ch; wordpress_logged_in_example=plain';
ZDZ_Privacy_View::keep_cookies();
$t = ZDZ_Privacy_View::signin_cookie_tokens( 'wordpress_logged_in_example' );
ok( array( 'first', 'second', '' ) === array_column( $t, 'token' ) && 'viewer' === $t[1]['login'], 'each is known, in the header\'s order', $t );
ok( 1 === substr_count( $_SERVER['HTTP_COOKIE'], 'wordpress_logged_in_example' ), 'and one of a name is left in the header' );
ZDZ_Privacy_View::keep_cookies();
ok( 3 === count( ZDZ_Privacy_View::signin_cookie_tokens( 'wordpress_logged_in_example' ) ) && array() === ZDZ_Privacy_View::signin_cookie_tokens( 'other' ), 'a later look at the cut header forgets nothing, and no other cookie is noted' );
$written = (string) file_get_contents( $log );
unlink( $log );
ok( '' !== $written && false === strpos( $written, 'second' ) && false === strpos( $written, 'viewer' ) && false === strpos( $written, '9999999999' ), 'no login or token is ever logged', substr( $written, 0, 300 ) );

ok( ! $raised, 'PHP raised nothing through all of it', $raised );
echo $fail ? "\n$pass passed, $fail failed\n" : "\nAll {$pass} passkey-hold assertions passed.\n";
exit( $fail ? 1 : 0 );
