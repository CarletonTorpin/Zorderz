<?php
/**
 * Schedule: who is handed which screen, and what the page is told.
 *
 *   - The booking sheet and the launch listener go to signed-in people who may write: never to the shared device, to
 *     somebody without the Schedule, or into wp-admin. An account in Privacy View gets them only while booking is open
 *     to it.
 *   - The page is told the words, the times offered, the clock and its own nonce. An account in Privacy View is told no
 *     REST address and no REST nonce, and gets a nonce for its own requests.
 *   - The shared file and its data are put on a page once, whoever asks for them.
 *   - The Schedule opens on the Week, with Month and Days off beside it; Team only where a site asks. In Privacy View it
 *     is the Week alone, without + New, Sync or connected calendars.
 *   - No word of the sheet or the board uses a long dash.
 *
 * Runs in its own process, with small stand-ins for the platform.
 * Run: php zorderz-apps/apps/scheduler/tests/test-screens.php
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;   // a test, not a page
}
error_reporting( E_ALL & ~E_DEPRECATED );
$root = dirname( __DIR__, 4 );
require $root . '/tests/bootstrap-unit.php';
defined( 'ZDZ_REST_NS' ) || define( 'ZDZ_REST_NS', 'zorderz/v1' );

function register_activation_hook( ...$a ) { return true; }
function register_deactivation_hook( ...$a ) { return true; }
function get_current_user_id() { return (int) $GLOBALS['zdz_test_current_user']; }
function is_user_logged_in() { return get_current_user_id() > 0; }
function is_admin() { return ! empty( $GLOBALS['in_admin'] ); }
function admin_url( $p = '' ) { return 'https://app.example.com/wp-admin/' . $p; }
function rest_url( $p = '' ) { return 'https://app.example.com/wp-json/' . $p; }
function esc_url_raw( $s ) { return (string) $s; }
function esc_url( $s ) { return (string) $s; }
function esc_js( $s ) { return (string) $s; }
function wp_create_nonce( $a = -1 ) { return 'nonce:' . $a; }
function wp_parse_args( $a, $d = array() ) { return array_merge( (array) $d, (array) $a ); }
function wp_timezone_string() { return 'America/New_York'; }
function wp_enqueue_style( $h, ...$a ) { $GLOBALS['styles'][] = $h; }
function wp_enqueue_script( $h, $src = '', $deps = array(), $ver = '', $foot = false ) { $GLOBALS['scripts'][] = $h; $GLOBALS['ver'][ $h ] = (string) $ver; }
function wp_script_is( $h, $what = 'enqueued' ) { return in_array( $h, $GLOBALS['scripts'], true ); }
function wp_localize_script( $h, $name, $data ) { $GLOBALS['page'][] = array( $h, $name, $data ); }
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $s, $d = null ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( $s, $d = null ) { echo htmlspecialchars( (string) $s, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_attr_e' ) ) {
	function esc_attr_e( $s, $d = null ) { echo htmlspecialchars( (string) $s, ENT_QUOTES ); }
}

/** The platform's Privacy View, as far as the Schedule asks it. */
class ZDZ_Privacy_View {
	public static function is_on( $uid = null ) { return 7 === ( null === $uid ? get_current_user_id() : (int) $uid ); }
}
/** A connected-calendars app that is ready, and an organization-wide sync that is on: what Privacy View must not get. */
class ZSCH_OAuth {
	public static function feature_enabled() { return true; }
	public static function providers_available() { return array( 'google' ); }
	public static function start_url( $p ) { return 'https://app.example.com/start/' . $p; }
}
class ZSCH_Graph {
	public static $box = 'sam@example.com';
	public static function is_available() { return true; }
	public static function mailbox_for_user( $uid ) { return self::$box; }
}

require $root . '/zorderz-apps/apps/scheduler/app.php';
foreach ( array( 'settings', 'rest', 'appointments', 'visits', 'booking', 'pv-test', 'privacy-view', 'book-assets', 'widget' ) as $f ) {
	require_once $root . '/zorderz-apps/apps/scheduler/includes/class-zsch-' . $f . '.php';
}

const ALEX   = 1;   // an administrator
const SAM    = 3;   // a field tech
const DEVICE = 5;   // the shared device
const CASEY  = 6;   // no access to the Schedule
const PV     = 7;   // an account in Privacy View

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
function as_user( int $uid, string $mode = 'off', array $filters = array() ): void {
	$GLOBALS['zdz_test_user_roles']   = array( ALEX => array( 'administrator' ), SAM => array( 'zdz_tech' ), DEVICE => array( 'zdz_general' ), CASEY => array( 'subscriber' ), PV => array( 'zdz_owner' ) );
	$GLOBALS['zdz_test_user_caps']    = array_fill_keys( array( SAM, DEVICE, PV ), array( 'zdz_access_app' ) );
	$GLOBALS['zdz_test_options']      = array( 'zsch_privacy_view_mode' => $mode );
	$GLOBALS['zdz_test_filters']      = $filters;
	$GLOBALS['zdz_test_current_user'] = $uid;
	$GLOBALS['in_admin']              = false;
	$GLOBALS['scripts']               = array();
	$GLOBALS['styles']                = array();
	$GLOBALS['page']                  = array();
	ZSCH_Privacy_View::flush();
}
function data( string $name ): array {
	foreach ( $GLOBALS['page'] as $p ) {
		if ( $name === $p[1] ) {
			return $p[2];
		}
	}
	return array();
}
function drawn( int $uid, string $mode = 'off', array $filters = array() ): string {
	as_user( $uid, $mode, $filters );
	return (string) ( new ZSCH_Widget() )->render_dashboard_widget( $uid );
}
function tabs( string $html ): array {
	preg_match_all( '/data-view="([a-z]+)" role="tab">([^<]*)</', $html, $m );
	return array_combine( $m[1], $m[2] );
}

echo "Who gets the booking sheet\n";
as_user( SAM );
ZSCH_Book_Assets::enqueue();
ok( array( 'zsch-visits-js', 'zsch-book-js', 'zsch-schedule-button' ) === $GLOBALS['scripts'], 'somebody who may write, with the listener behind the launch buttons' );
ok( 1 === preg_match( '/^\d+\.\d+\.\d+\.\d+$/', $GLOBALS['ver']['zsch-book-js'] ), 'and a file\'s address changes with the file' );
foreach ( array( DEVICE => 'the shared device', CASEY => 'somebody without the Schedule', 0 => 'a visitor' ) as $uid => $who ) {
	as_user( $uid );
	ZSCH_Book_Assets::enqueue();
	ok( array() === $GLOBALS['scripts'] && array() === $GLOBALS['page'], "not $who" );
}
as_user( ALEX );
$GLOBALS['in_admin'] = true;
ok( ! ZSCH_Book_Assets::should_load(), 'and not a wp-admin page' );
foreach ( array( 'off' => false, 'look' => false, 'book' => true ) as $mode => $gets ) {
	as_user( PV, $mode );
	ok( $gets === ZSCH_Book_Assets::should_load(), "an account in Privacy View, opened to \"$mode\": " . ( $gets ? 'yes' : 'no' ) );
}

echo "What the page is told\n";
as_user( SAM );
$d = ZSCH_Book_Assets::page_data( SAM );
ok( 'https://app.example.com/wp-json/zorderz/v1/scheduler' === $d['restUrl'] && 'nonce:wp_rest' === $d['nonce'] && false === $d['pv'] && '' === $d['pvNonce'], 'where to ask, and its nonce' );
ok( array( 'first' => 360, 'last' => 1140, 'step' => 30, 'usual' => 480 ) === $d['times'] && 12 === $d['clock'] && false === $d['day_first'] && 'Book install' === $d['kinds']['install']['book'], 'the times offered, the clock and the business\'s words' );
as_user( PV, 'book' );
$d = ZSCH_Book_Assets::page_data( PV );
ok( '' === $d['restUrl'] && '' === $d['nonce'] && true === $d['pv'] && 'nonce:zsch_pv' === $d['pvNonce'], 'an account in Privacy View: no REST address, no REST nonce, its own nonce' );
$w = ZSCH_Book_Assets::words();
ok( count( $w ) > 60 && array() === array_filter( $w, static function ( $s ) { return '' === trim( $s ) || preg_match( '/[\x{2013}\x{2014}]/u', $s ); } ), 'every word is there, and none has a long dash' );
as_user( SAM );
ZSCH_Book_Assets::enqueue();
ZSCH_Book_Assets::enqueue_board();
ok( 1 === count( $GLOBALS['page'] ) && 1 === count( array_keys( $GLOBALS['scripts'], 'zsch-visits-js', true ) ), 'the shared file and its data go on a page once' );

echo "The Schedule\n";
$html = drawn( SAM );
ok( array( 'board' => 'Week', 'month' => 'Month', 'availability' => 'Days off' ) === tabs( $html ), 'Week, Month and Days off' );
ok( 1 === preg_match( '/id="zsch-pane-board"[^>]*aria-label="Week">/', $html ) && 1 === preg_match( '/id="zsch-pane-month"[^>]*hidden>/', $html ), 'open on the Week' );
ok( array_search( 'zsch-board-js', $GLOBALS['scripts'], true ) < array_search( 'zsch-widget-js', $GLOBALS['scripts'], true ), 'its board loads before the script that puts it up' );
ok( false !== strpos( $html, 'id="zsch-add"' ) && false !== strpos( $html, 'id="zsch-sync"' ) && false !== strpos( $html, 'id="zsch-conncal-btn"' ), 'with + New, Sync and connected calendars where they are on' );
ok( ! empty( tabs( drawn( SAM, 'off', array( 'zsch_team_tab' => static function () { return true; } ) ) )['team'] ), 'and Team where a site asks for it' );
$z = data( 'zschData' );
ok( true === $z['syncOn'], 'whose mailbox is confirmed is promised Outlook' );
ZSCH_Graph::$box = '';
drawn( SAM );
$z = data( 'zschData' );
ok( false === $z['syncOn'] && true === $z['syncCompany'], 'and nobody else, though the company\'s sync is on' );
ZSCH_Graph::$box = 'sam@example.com';
$html = drawn( DEVICE );
ok( false === strpos( $html, 'id="zsch-add"' ) && in_array( 'zsch-board-js', $GLOBALS['scripts'], true ) && ! in_array( 'zsch-book-js', $GLOBALS['scripts'], true ), 'the shared device reads the week and books nothing' );

$html = drawn( PV, 'look' );
ok( array( 'board' => 'Week' ) === tabs( $html ), 'an account in Privacy View has the Week alone' );
ok( false === strpos( $html, 'id="zsch-add"' ) && false === strpos( $html, 'id="zsch-sync"' ) && false === strpos( $html, 'conncal' ), 'without + New, Sync or connected calendars' );
$z = data( 'zschData' );
ok( true === $z['pv'] && false === $z['syncOn'] && array( 'enabled' => false ) === $z['conncal'] && ! in_array( 'zsch-connections-js', $GLOBALS['scripts'], true ), 'and its page is told of none of them' );
as_user( SAM, 'off', array( 'zdz_customer_facing_active' => static function () { return true; } ) );
ok( null === ( new ZSCH_Widget() )->render_dashboard_widget( SAM ), 'nothing is drawn while a customer is looking' );

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
