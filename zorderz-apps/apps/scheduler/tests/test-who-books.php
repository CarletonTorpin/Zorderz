<?php
/**
 * Schedule: who may book visits for others, read from the platform's real permission class.
 *
 *   - an administrator, and anyone whose data permissions let them hand out jobs, book for anybody on the team;
 *   - an administrator's own yes or no for one person counts, whatever that person's role;
 *   - the shared device, a stranger and an account that may only read book nobody, whatever a permission says;
 *   - a site's own rule (`zsch_is_booker`, `zsch_may_book_for`) cannot pass those three either.
 *
 * Runs in its own process: it loads the real permission class, which the in-process unit tests expect to be absent.
 * Run: php zorderz-apps/apps/scheduler/tests/test-who-books.php
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;   // a test, not a page
}
error_reporting( E_ALL & ~E_DEPRECATED );
$root = dirname( __DIR__, 4 );
require $root . '/tests/bootstrap-unit.php';

defined( 'ZDZ_REST_NS' ) || define( 'ZDZ_REST_NS', 'zorderz/v1' );
if ( ! function_exists( 'register_activation_hook' ) ) {
	function register_activation_hook( ...$a ) { return true; }
}
if ( ! function_exists( 'register_deactivation_hook' ) ) {
	function register_deactivation_hook( ...$a ) { return true; }
}
if ( ! function_exists( 'get_user_meta' ) ) {
	function get_user_meta( $uid, $key, $single = false ) { return $GLOBALS['zdz_test_user_meta'][ (int) $uid ][ $key ] ?? ''; }
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() { return (int) ( $GLOBALS['zdz_test_current_user'] ?? 0 ); }
}

require $root . '/zorderz-apps/apps/scheduler/app.php';
require_once $root . '/zorderz/inc/class-zdz-user-roles.php';
require_once $root . '/zorderz/inc/class-zdz-hierarchy.php';
require_once $root . '/zorderz/inc/class-zdz-data-permissions.php';
foreach ( array( 'visits', 'pv-test', 'booking' ) as $f ) {
	require_once $root . '/zorderz-apps/apps/scheduler/includes/class-zsch-' . $f . '.php';
}

const ALEX   = 1;   // an administrator
const JORDAN = 2;   // sales
const SAM    = 3;   // a field tech
const RILEY  = 4;   // a field tech
const DEVICE = 5;   // the shared device
const CASEY  = 6;   // no access to the Schedule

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

/** The team, with these personal permission settings: [ user id => [ permission => allow|deny ] ]. */
function team( array $own = array(), array $filters = array() ): void {
	$GLOBALS['zdz_test_user_roles'] = array(
		ALEX   => array( 'administrator' ),
		JORDAN => array( 'zdz_sales' ),
		SAM    => array( 'zdz_tech' ),
		RILEY  => array( 'zdz_tech' ),
		DEVICE => array( ZDZ_User_Roles::SHARED_DEVICE_ROLE ),
		CASEY  => array( 'subscriber' ),
	);
	$GLOBALS['zdz_test_user_caps'] = array_fill_keys( array( JORDAN, SAM, RILEY, DEVICE ), array( 'zdz_access_app' ) );
	$GLOBALS['zdz_test_user_meta'] = array();
	foreach ( $own as $uid => $perms ) {
		$GLOBALS['zdz_test_user_meta'][ $uid ]['zdz_data_permissions'] = $perms;
	}
	$GLOBALS['zdz_test_filters'] = $filters;
	ZDZ_Data_Permissions::flush_cache();
}

echo "By role\n";
team();
ok( ZSCH_Booking::may_book_for( ALEX, SAM ), 'an administrator books for a field tech' );
ok( ZSCH_Booking::may_book_for( JORDAN, SAM ), 'sales may hand out jobs, so sales books for a field tech' );
ok( ! ZSCH_Booking::may_book_for( SAM, RILEY ), 'a field tech does not book for another' );
ok( ZSCH_Booking::may_book_for( SAM, SAM ), 'and books for themselves' );

echo "By person\n";
team( array( JORDAN => array( 'handoff_jobs' => 'deny' ), RILEY => array( 'handoff_jobs' => 'allow' ) ) );
ok( ! ZSCH_Booking::may_book_for( JORDAN, SAM ), 'somebody switched off books for themselves only' );
ok( ZSCH_Booking::may_book_for( JORDAN, JORDAN ), 'which they still may' );
ok( ZSCH_Booking::may_book_for( RILEY, SAM ), 'a field tech who was allowed books for others' );

echo "Nobody passes these\n";
team( array( DEVICE => array( 'handoff_jobs' => 'allow' ), CASEY => array( 'handoff_jobs' => 'allow' ) ) );
ok( ! ZSCH_Booking::is_booker( DEVICE ) && ! ZSCH_Booking::may_book_for( DEVICE, SAM ), 'the shared device books nobody, even when allowed by name' );
ok( ! ZSCH_Booking::is_booker( CASEY ), 'somebody without the Schedule does not book for others, even when allowed by name' );
ok( ! ZSCH_Booking::may_book_for( ALEX, DEVICE ), 'and the shared device is nobody to book' );
ok( ! ZSCH_Booking::may_book_for( ALEX, CASEY ), 'nor is somebody without the Schedule' );
ok( ! ZSCH_Booking::may_book_for( ALEX, 99 ), 'nor is an account that is not there' );
ok( ! ZSCH_Booking::may_book_for( 0, SAM ), 'and nobody signed in books nothing' );

$yes = static function () {
	return true;
};
team( array(), array( 'zsch_is_booker' => $yes, 'zsch_may_book_for' => $yes ) );
ok( ZSCH_Booking::may_book_for( SAM, RILEY ), 'a site may let a field tech book for others' );
ok( ! ZSCH_Booking::is_booker( DEVICE ) && ! ZSCH_Booking::may_book_for( DEVICE, SAM ), 'but not the shared device' );
ok( ! ZSCH_Booking::is_booker( CASEY ), 'nor somebody without the Schedule' );
ok( ! ZSCH_Booking::may_book_for( ALEX, DEVICE ), 'and never for the shared device' );

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
