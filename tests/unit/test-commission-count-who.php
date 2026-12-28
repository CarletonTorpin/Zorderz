<?php
/**
 * Who may ask, through the registry, how many of an item the whole company sold (the verb `commission.units`):
 * administrators, and staff an administrator lets see other people's data; never the shared device.
 *
 * Standalone (its own PHP process): it loads the real data permissions, which other tests of Commission leave out on purpose.
 * Run: php tests/unit/test-commission-count-who.php
 */

error_reporting( E_ALL & ~E_DEPRECATED );

require __DIR__ . '/../bootstrap-unit.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-data-permissions.php';
require_once __DIR__ . '/support/commission-doubles.php';

$pass = 0;
$fail = 0;
function ok( $yes, string $what ): void {
	global $pass, $fail;
	if ( $yes ) {
		$pass++;
	} else {
		$fail++;
		echo "FAILED: $what\n";
	}
}

ZCC_Test_World::january( ZCC_Test_World::set_up() );
$GLOBALS['zdz_test_filters']['zdz_register_capabilities'] = static function ( $caps ) {
	$caps['commission.units'] = array( 'callable' => array( 'ZCC_ZANA_Bridge', 'unit_counts_for_zana' ), 'descriptor' => ZCC_ZANA_Bridge::get_units_capability_descriptor() );
	return $caps;
};
ZDZ_Capabilities::flush();

/** Ask as this person, claiming to be an administrator. Returns the pieces counted, or 'denied'. */
function ask( int $uid ) {
	$GLOBALS['zdz_test_current_user'] = $uid;
	$cache = new ReflectionProperty( 'ZDZ_Data_Permissions', 'resolved_cache' );
	$cache->setAccessible( true );
	$cache->setValue( null, array() );
	$r = ZDZ_Capabilities::invoke( 'commission.units', array( 'period' => '2026-01', 'tier' => 'admin', 'user_id' => ZCC_Test_World::ADMIN, 'requesting_user_id' => ZCC_Test_World::ADMIN ) );
	return ! empty( $r['denied'] ) ? 'denied' : $r['units_total'];
}
$staff = ZCC_Test_World::STAFF;

ok( 15 === ask( ZCC_Test_World::ADMIN ), 'an administrator' );
ok( 'denied' === ask( $staff ), 'a salesperson, whatever tier they claim' );
$GLOBALS['zdz_test_user_meta'][ $staff ]['zdz_data_permissions'] = array( 'view_others_data' => 'allow' );
ok( 15 === ask( $staff ), 'a salesperson who may see other people\'s data' );
$GLOBALS['zdz_test_user_roles'][ $staff ] = array( 'zdz_operator' );
unset( $GLOBALS['zdz_test_user_meta'][ $staff ]['zdz_data_permissions'] );
ok( 15 === ask( $staff ), 'an operator, whose role may' );
$GLOBALS['zdz_test_user_meta'][ $staff ]['zdz_data_permissions'] = array( 'view_others_data' => 'deny' );
ok( 'denied' === ask( $staff ), 'unless an administrator took that away' );
$GLOBALS['zdz_test_user_meta'][ $staff ]['zdz_data_permissions'] = array( 'view_others_data' => 'allow' );
$GLOBALS['zdz_test_user_roles'][ $staff ] = array( 'zdz_tech' );
ok( 'denied' === ask( $staff ), 'below the staff tier the permission alone is not enough' );
$GLOBALS['zdz_test_user_roles'][ $staff ] = array( 'subscriber' );
ok( 'denied' === ask( $staff ), 'nor without a role of the app' );
$GLOBALS['zdz_test_user_meta'][ ZCC_Test_World::SHARED ]['zdz_data_permissions'] = array( 'view_others_data' => 'allow' );
ok( 'denied' === ask( ZCC_Test_World::SHARED ), 'never the shared device' );
ok( 'denied' === ask( 0 ), 'nor anyone signed out' );

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
