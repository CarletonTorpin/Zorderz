<?php
/**
 * Schedule in Privacy View: the requests themselves.
 *
 *   - every gate of the one handler, in order: a Privacy View account, its nonce, the switch, customer-facing mode,
 *     access to the Schedule, and the hourly limit booking shares with everyone else;
 *   - an answer goes out as the data of a successful reply, already coded, and a refusal is a 200 with its sentence;
 *   - any other request of the app is stopped for the account on admin-ajax.php, and for nobody else;
 *   - when the platform's coder is missing or refuses a text, the words are not sent;
 *   - the switch on the settings page shows what is stored, and "Off" for anything that is not a choice.
 *
 * Runs in its own process: the platform's Privacy View class is a small stand-in whose coder can be made to fail.
 * Run: php zorderz-apps/apps/scheduler/tests/test-privacy-view-requests.php
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;   // a test, not a page
}
error_reporting( E_ALL & ~E_DEPRECATED );
$root = dirname( __DIR__, 4 );
require $root . '/tests/bootstrap-unit.php';

defined( 'ZDZ_REST_NS' ) || define( 'ZDZ_REST_NS', 'zorderz/v1' );

final class Reply extends Exception {
	public $ok;
	public $data;
	public $status;
	public function __construct( bool $ok, $data, $status ) {
		parent::__construct( 'reply' );
		$this->ok     = $ok;
		$this->data   = $data;
		$this->status = (int) $status;
	}
}
function register_activation_hook( ...$a ) { return true; }
function register_deactivation_hook( ...$a ) { return true; }
function get_current_user_id() { return (int) ( $GLOBALS['zdz_test_current_user'] ?? 0 ); }
function get_transient( $k ) { return $GLOBALS['zdz_test_transients'][ $k ] ?? false; }
function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['zdz_test_transients'][ $k ] = $v; return true; }
function _n( $one, $many, $n, $d = null ) { return 1 === (int) $n ? $one : $many; }
function wp_doing_ajax() { return ! empty( $GLOBALS['doing_ajax'] ); }
function wp_send_json_success( $data = null, $status = 200 ) { throw new Reply( true, $data, $status ); }
function wp_send_json_error( $data = null, $status = 200 ) { throw new Reply( false, $data, $status ); }
function check_ajax_referer( $action = -1, $arg = false, $die = true ) { return ( $_REQUEST[ $arg ] ?? '' ) === 'nonce:' . $action ? 1 : false; }
function map_deep( $v, $cb ) { return is_array( $v ) ? array_map( static function ( $x ) use ( $cb ) { return map_deep( $x, $cb ); }, $v ) : $cb( $v ); }
function register_setting( $group, $name, $args = array() ) { $GLOBALS['registered'][ $name ] = array( $group, $args ); }
function selected( $a, $b = true, $echo = true ) { if ( $a === $b ) { echo ' selected'; } }
if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	function sanitize_textarea_field( $s ) { return is_string( $s ) ? trim( $s ) : ''; }
}
if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( $s, $d = null ) { echo htmlspecialchars( (string) $s, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
}

/** The platform's class, as far as the Schedule asks it. */
class ZDZ_Privacy_View {
	public static $coder = 'works';
	public static function is_on( $uid = null ) { return 7 === ( null === $uid ? get_current_user_id() : (int) $uid ); }
	public static function dm_partner() { return 8; }
	public static function staff( $uid ) {
		if ( 'fails' === self::$coder ) {
			throw new RuntimeException( 'no key' );
		}
		return 'Staff-x' . (int) $uid;
	}
	public static function mask_prose( $s ) {
		if ( 'fails' === self::$coder ) {
			throw new RuntimeException( 'no key' );
		}
		return 'coded';
	}
}
/** No appointments at all: the day list is then free. */
class ZSCH_Appointments {
	public static $asked = array();
	public static function busy_rows_for( ...$a ) { self::$asked = $a[0]; return array(); }
	public static function get_raw( $id ) { return null; }
}
/** Customer-facing mode. */
class ZSCH_Widget {
	public static $render = true;
	public static function should_render() { return self::$render; }
}
class ZSCH_Settings {
	public static function default_tz() { return 'America/New_York'; }
}

require $root . '/zorderz-apps/apps/scheduler/app.php';
foreach ( array( 'rest', 'visits', 'pv-test', 'booking', 'privacy-view' ) as $f ) {
	require_once $root . '/zorderz-apps/apps/scheduler/includes/class-zsch-' . $f . '.php';
}

$pass = 0;
$fail = 0;
function ok( bool $c, string $m ): void {
	global $pass, $fail;
	if ( $c ) {
		$pass++;
		echo "  ok   $m\n";
	} else {
		$fail++;
		echo "  FAIL $m\n";
	}
}
function fresh( string $mode = 'book', int $uid = 7 ): void {
	$GLOBALS['zdz_test_options']      = array( 'zsch_privacy_view_mode' => $mode );
	$GLOBALS['zdz_test_transients']   = array();
	$GLOBALS['zdz_test_user_roles']   = array( 1 => array( 'administrator' ), 7 => array( 'zdz_sales' ), 8 => array( 'administrator' ) );
	$GLOBALS['zdz_test_user_caps']    = array( 7 => array( 'zdz_access_app' ) );
	$GLOBALS['zdz_test_current_user'] = $uid;
	ZSCH_Widget::$render              = true;
	ZDZ_Privacy_View::$coder          = 'works';
}
/** Send one request, and give the reply. */
function send( string $action, array $fields = array(), string $nonce = 'nonce:zsch_pv' ): Reply {
	$_POST    = array( 'action' => $action, 'nonce' => $nonce ) + $fields;
	$_REQUEST = $_POST;
	try {
		ZSCH_Privacy_View::handle();
	} catch ( Reply $r ) {
		return $r;
	}
	return new Reply( false, 'no reply', 0 );
}
/** Does the wall on admin-ajax.php stop this request? */
function stopped( string $action ): bool {
	$_REQUEST = array( 'action' => $action );
	try {
		ZSCH_Privacy_View::guard_ajax();
	} catch ( Reply $r ) {
		return ! $r->ok && 403 === $r->status;
	}
	return false;
}
function said( Reply $r ): string {
	return (string) ( is_array( $r->data ) ? ( $r->data['message'] ?? '' ) : '' );
}
$days = array( 'user_ids' => '7,8', 'from' => '2030-01-07', 'count' => '2' );

echo "Who may ask\n";
foreach ( array( 1 => 'an administrator', 0 => 'nobody signed in' ) as $uid => $who ) {
	fresh( 'book', $uid );
	$r = send( 'zsch_pv_days', $days );
	ok( ! $r->ok && 403 === $r->status, "$who is refused: the six requests are the account's alone" );
}
fresh();
$r = send( 'zsch_pv_days', $days, 'nonce:other' );
ok( ! $r->ok && 403 === $r->status && false !== strpos( said( $r ), 'Reload' ), 'a stale page is asked to reload' );
fresh( 'off' );
ok( 403 === send( 'zsch_pv_board' )->status, 'switched off: closed' );
fresh( 'look' );
ok( 403 === send( 'zsch_pv_days', $days )->status, 'opened to look: only the board' );
fresh();
ok( 403 === send( 'zsch_pv_everything' )->status, 'a name that is not one of the six is closed' );
ZSCH_Widget::$render = false;
ok( 404 === send( 'zsch_pv_days', $days )->status, 'customer-facing mode: not there' );
fresh();
$GLOBALS['zdz_test_user_caps'] = array();
ok( 403 === send( 'zsch_pv_days', $days )->status, 'without access to the Schedule: closed' );
fresh();
$GLOBALS['zdz_test_user_roles'][7] = array( 'zdz_general' );
ok( 403 === send( 'zsch_pv_days', $days )->status, 'an account that may only read asks for no sheet' );

echo "What goes out\n";
fresh();
$r = send( 'zsch_pv_days', $days );
ok( $r->ok && true === $r->data['success'] && array( '2030-01-07', '2030-01-08' ) === array_column( $r->data['days'], 'date' ), 'an answer is the data of a successful reply' );
$r = send( 'zsch_pv_days', array( 'user_ids' => array( '7', 'x' ), 'from' => array( 'x' ), 'count' => 'all' ) );
ok( $r->ok && 10 === count( $r->data['days'] ), 'a field that is not text counts as empty' );
$GLOBALS['zdz_test_user_caps'][3]  = array( 'zdz_access_app' );
$GLOBALS['zdz_test_user_roles'][3] = array( 'zdz_tech' );
send( 'zsch_pv_days', array( 'user_ids' => '3,8,7' ) + $days );
ok( array( 8, 7 ) === ZSCH_Appointments::$asked, 'free and busy is for itself and its admin, and nobody else\'s day' );
$r = send( 'zsch_pv_cancel', array( 'id' => '111' ) );
ok( $r->ok && false === $r->data['success'] && ZSCH_Privacy_View::not_test() === $r->data['error'], 'a refusal is a reply with one sentence, as the REST routes answer' );

echo "The hourly limit\n";
fresh();
for ( $i = 0; $i < ZSCH_Booking::WRITES_AN_HOUR; $i++ ) {
	ZSCH_Booking::wait_for( 7 );
}
$r = send( 'zsch_pv_cancel', array( 'id' => '111' ) );
ok( ! $r->ok && 429 === $r->status && false !== strpos( said( $r ), 'Try again in' ), 'the writes stop at the hour\'s limit' );
ok( send( 'zsch_pv_days', $days )->ok, 'reading does not count' );

echo "The wall on admin-ajax.php\n";
fresh( 'look' );
$GLOBALS['doing_ajax'] = true;
ok( stopped( 'zsch_connections_list' ) && stopped( 'zsch_pv_book' ) && stopped( 'zsch-anything' ), 'any other request of the app is stopped for the account' );
ok( ! stopped( 'zsch_pv_board' ), 'the board is open' );
ok( ! stopped( 'zdz_other' ), 'another app\'s request is not this app\'s to stop' );
fresh( 'look', 1 );
ok( ! stopped( 'zsch_connections_list' ), 'and nobody else is stopped' );
$GLOBALS['doing_ajax'] = false;
fresh();
ok( ! stopped( 'zsch_connections_list' ), 'nor is a page that is not such a request' );

echo "When the coder cannot answer\n";
$board = array(
	'success' => true,
	'people'  => array( array( 'user_id' => 7, 'name' => 'Robin Example', 'initials' => 'RE', 'color' => 'x' ), array( 'user_id' => 3, 'name' => 'Sam Example', 'initials' => 'SE', 'color' => 'x' ) ),
	'visits'  => array( array( 'id' => 1, 'title' => 'Casey Example, panels', 'project_id' => null, 'project_code' => null, 'can_move' => true, 'test' => false ) ),
);
fresh();
$b = ZSCH_Privacy_View::code_view( 'zsch_pv_board', $board, 7 );
ok( 'coded' === $b['visits'][0]['title'] && 'Staff-x3' === $b['people'][1]['name'] && 'You' === $b['people'][0]['name'], 'working: a title is coded and a colleague is a code' );
ZDZ_Privacy_View::$coder = 'fails';
$b = ZSCH_Privacy_View::code_view( 'zsch_pv_board', $board, 7 );
ok( 'Hidden in Privacy View' === $b['visits'][0]['title'] && 'Hidden in Privacy View' === $b['people'][1]['name'], 'failing: the words are not sent, and the rest of the week still is' );
ok( false === strpos( (string) json_encode( $b ), 'Casey' ) && false === strpos( (string) json_encode( $b ), 'Sam Example' ), 'none of them' );

echo "The switch on the settings page\n";
foreach ( array( 'look' => 'look', 'book' => 'book', 'all of it' => 'off' ) as $stored => $shown ) {
	fresh( $stored );
	ob_start();
	ZSCH_Privacy_View::settings_row();
	$html = (string) ob_get_clean();
	ok( 1 === substr_count( $html, ' selected' ) && false !== strpos( $html, 'value="' . $shown . '"  selected' ), "stored \"$stored\": \"$shown\" is chosen" );
}
ZSCH_Privacy_View::register_setting();
list( $group, $args ) = $GLOBALS['registered']['zsch_privacy_view_mode'];
ok( 'zdz_core_settings_group' === $group && 'off' === $args['default'] && 'off' === call_user_func( $args['sanitize_callback'], 'x' ), 'saved with the platform\'s own form, and checked' );

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
