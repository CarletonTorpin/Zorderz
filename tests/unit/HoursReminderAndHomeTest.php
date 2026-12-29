<?php
/**
 * Hours: whoever is still clocked in hears of it once the business has set a reminder time, whatever their role; and the
 * standard week can be the home screen's work hours.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'zhr_get_settings' ) ) {
	function zhr_get_settings() { return ZHR_Time::clean_settings( $GLOBALS['zdz_test_options']['zhr_settings'] ?? array(), ZHR_Time::default_settings() ); }
}
if ( ! function_exists( 'zhr_staff_roles' ) ) {
	function zhr_staff_roles() { return array( 'administrator', 'zdz_owner', 'zdz_admin', 'zdz_sales', 'zdz_operator', 'zdz_mfg', 'zdz_tech' ); }
}

$zhr = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/hours/includes/class-zhr-';
foreach ( array( 'rules', 'time', 'pack', 'forgot' ) as $f ) {
	require_once $zhr . $f . '.php';
}
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-alert-router.php';

final class HoursReminderAndHomeTest extends TestCase {

	protected function tearDown(): void { unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters']['zdz_alert_role_category_grants'] ); }

	public function test_a_reminder_time_opens_the_notice_to_the_crew(): void {
		$GLOBALS['zdz_test_options']['zhr_settings'] = array( 'remind_at' => '' );
		$this->assertSame( array(), ZHR_Forgot::grants( array() ), 'no reminder time: nothing is opened' );
		$GLOBALS['zdz_test_options']['zhr_settings'] = array( 'remind_at' => '18:30' );
		$GLOBALS['zdz_test_filters']['zdz_alert_role_category_grants'] = array( 'ZHR_Forgot', 'grants' );
		$g = ZDZ_Alert_Router::role_category_grants();
		$this->assertSame( array( array( 'in_app', 'push' ), array( 'in_app', 'push' ) ), array( $g['zdz_tech'][ ZHR_Forgot::CATEGORY ], $g['zdz_mfg'][ ZHR_Forgot::CATEGORY ] ) );
		$this->assertArrayNotHasKey( 'zdz_general', $g, 'never the shared device' );
		$own = ZHR_Forgot::grants( array( 'zdz_tech' => array( 'jobs' => array( 'push' ), ZHR_Forgot::CATEGORY => array( 'in_app' ) ) ) );
		$this->assertSame( array( 'jobs' => array( 'push' ), ZHR_Forgot::CATEGORY => array( 'in_app' ) ), $own['zdz_tech'], 'what the business granted itself stays' );
	}

	public function test_the_standard_week_as_the_home_screen_s_hours(): void {
		$days = array( 1 => array( 'on' => true, 'start' => '08:00', 'end' => '15:00' ), 3 => array( 'on' => true, 'start' => '07:30', 'end' => '16:00' ), 6 => array( 'on' => false, 'start' => '05:00', 'end' => '21:00' ) );
		$s    = ZHR_Time::clean_settings( array( 'days' => $days, 'home_hours' => '1' ) );
		$this->assertSame( array( 'days' => array( 1, 3 ), 'start' => '07:30', 'end' => '16:00' ), ZHR_Time::home_hours( $s ) );
		$this->assertNull( ZHR_Time::home_hours( ZHR_Time::clean_settings( array( 'days' => $days ) ) ), 'not ticked' );
		$this->assertNull( ZHR_Time::home_hours( ZHR_Time::clean_settings( array( 'home_hours' => true ) ) ), 'no standard hours' );
		$this->assertFalse( ZHR_Time::default_settings()['home_hours'] );
		$p = ZHR_Pack::plan( array( 'rules' => array( 'hours' => array( 'home_work_hours' => true ) ) ) );
		$this->assertTrue( $p['patch']['home_hours'] );
	}
}
