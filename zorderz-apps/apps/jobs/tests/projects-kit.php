<?php
/**
 * The stage for the tests of what Projects shares with other apps (test-projects-*.php): photos-kit.php, and beside it the
 * real Schedule app with its own tables, so a visit in these tests is booked, moved and cancelled the way a person does it.
 *
 * @package Zorderz\Jobs
 */

require_once __DIR__ . '/photos-kit.php';

/* ── What the Schedule asks of WordPress beyond the kit ── */
defined( 'MINUTE_IN_SECONDS' ) || define( 'MINUTE_IN_SECONDS', 60 );
defined( 'ZDZ_REST_NS' ) || define( 'ZDZ_REST_NS', 'zorderz/v1' );
define( 'ZJOB_APP_ID', 'jobs' );
function register_activation_hook( ...$a ) { return true; }
function register_deactivation_hook( ...$a ) { return true; }
function plugin_dir_path( $f ) { return dirname( $f ) . '/'; }
function plugin_dir_url( $f ) { return 'https://app.example.com/wp-content/plugins/' . basename( dirname( $f ) ) . '/'; }
function is_admin() { return false; }
function is_user_logged_in() { return $GLOBALS['me'] > 0; }
function delete_transient( $k ) { unset( $GLOBALS['temp'][ $k ] ); return true; }
function sanitize_email( $s ) { return trim( (string) $s ); }
function is_email( $s ) { return false !== strpos( (string) $s, '@' ) ? $s : false; }
function wp_date( $f, $t = null, $tz = null ) { return ( new DateTimeImmutable( '@' . ( null === $t ? time() : (int) $t ) ) )->setTimezone( $tz ? $tz : wp_timezone() )->format( $f ); }
function wp_timezone_string() { return $GLOBALS['tz']; }
// the site's own day for a UTC time: without it a day here would be the UTC one, and the tests would fail for some hours of each day
function get_date_from_gmt( $at, $f = 'Y-m-d H:i:s' ) { return ( new DateTimeImmutable( $at, new DateTimeZone( 'UTC' ) ) )->setTimezone( wp_timezone() )->format( $f ); }
function wp_parse_args( $a, $d = array() ) { return array_merge( (array) $d, (array) $a ); }
function wp_list_pluck( $l, $f ) { return array_map( static function ( $r ) use ( $f ) { return is_object( $r ) ? $r->$f : $r[ $f ]; }, (array) $l ); }
function wp_parse_url( $u, $c = -1 ) { return parse_url( (string) $u, $c ); }
function rest_ensure_response( $r ) { return $r; }
function wp_rand( $a = 0, $b = 0 ) { return random_int( $a, max( $a, $b ) ); }
function esc_attr( $s ) { return esc_html( $s ); }
function esc_url( $s ) { return (string) $s; }
function absint( $n ) { return abs( (int) $n ); }
function wp_create_nonce( $a = -1 ) { return 'nonce:' . $a; }

/** The working people of the kit hold the Schedule. */
class ZDZ_User_Roles {
	const SHARED_DEVICE_ROLE = 'zdz_general';
	public static function is_shared_device( $u ) { return DEVICE === (int) $u; }
	public static function is_admin_role( $r ) { return in_array( $r, array( 'administrator', 'zdz_owner', 'zdz_admin' ), true ); }
	public static function __callStatic( $n, $a ) { return null; }
}

$zsch = dirname( __DIR__, 2 ) . '/scheduler/';
$GLOBALS['caps']   = array( 'zdz_access_app' ); // the whole team holds the apps
$GLOBALS['roster'] = array( MORGAN, ALEX, JORDAN, CASEY, RILEY, SAM, ROBIN, DEVICE );
require_once $zsch . 'app.php';
foreach ( array( 'settings', 'tzdata', 'duration', 'identity', 'rrule', 'recurrence', 'series', 'series-write', 'graph', 'sync', 'participants', 'availability',
	'appointments', 'suggest', 'intake', 'writeback', 'visits', 'pv-test', 'booking' ) as $f ) {
	require_once $zsch . 'includes/class-zsch-' . $f . '.php';
}
foreach ( array( 'class-zjob-scheduler', 'class-zjob-project-types', 'class-zjob-visits', 'class-zjob-schedule-context', 'class-zjob-board' ) as $f ) {
	require_once dirname( __DIR__ ) . '/includes/' . $f . '.php';
}

/* ── The Schedule's tables, from its own migrations ── */
foreach ( array( '1.0.0', '1.6.0', '1.9.0', '1.10.0', '1.11.0', '1.13.0' ) as $v ) {
	preg_match_all( '/CREATE TABLE \{\$p\}(\w+) (\(.*?\n\t\t\)) \{\$charset\};/s', (string) file_get_contents( $zsch . 'db/migrate-' . $v . '.php' ), $all, PREG_SET_ORDER );
	foreach ( $all as $m ) {
		$GLOBALS['zsch_tables'][ $m[1] ] = $m[2]; // a later version declares the whole table again
	}
}
foreach ( $GLOBALS['zsch_tables'] as $name => $body ) {
	$wpdb->make( 'CREATE TABLE wp_' . $name . ' ' . $body . ' ' );
}
Zjob_Schedule_Context::init();
Zjob_Install_Date::init();
ZJOB_Board::init();
