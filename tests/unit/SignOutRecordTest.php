<?php
/**
 * A sign-out is in the activity log. WordPress signs the person out before it says so (the action wp_logout) and hands
 * their id over with it: by then nobody is signed in, so the id handed over is the one the row must carry.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/privacy-stubs.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-consent.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-admin-dashboard.php';
require_once __DIR__ . '/support/agreements-stubs.php';

final class SignOutRecordTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['wpdb']                = new ZDZ_Test_Vault_DB();
		$GLOBALS['zdz_test_user_roles'] = array( 7 => array( 'zdz_sales' ), 8 => array( 'zdz_sales' ) );
		$GLOBALS['zdz_test_options']    = array( 'zdz_audit_log_version' => ZDZ_Admin_Dashboard::DB_VERSION );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_current_user'] );
	}

	private static function rows(): array {
		return array_map( function ( $r ) { return array( (int) $r['user_id'], $r['action_type'] ); }, array_values( $GLOBALS['wpdb']->rows( 'zdz_audit_log' ) ) );
	}

	public function test_the_person_who_signed_out_is_recorded(): void {
		$GLOBALS['zdz_test_current_user'] = 0;   // already signed out, as WordPress leaves it
		ZDZ_Admin_Dashboard::track_logout( 7 );
		$this->assertSame( array( array( 7, 'logout' ) ), self::rows() );
		$GLOBALS['zdz_test_current_user'] = 8;   // an admin ended someone else's session: still the id handed over
		ZDZ_Admin_Dashboard::track_logout( '7' );
		$this->assertSame( array( array( 7, 'logout' ), array( 7, 'logout' ) ), self::rows() );
	}

	public function test_a_caller_that_hands_nothing_over_records_who_is_signed_in_and_nobody_is_not_recorded(): void {
		$GLOBALS['zdz_test_current_user'] = 8;
		ZDZ_Admin_Dashboard::track_logout();
		$this->assertSame( array( array( 8, 'logout' ) ), self::rows() );
		$GLOBALS['zdz_test_current_user'] = 0;
		ZDZ_Admin_Dashboard::track_logout();
		ZDZ_Admin_Dashboard::track_logout( 0 );
		$this->assertCount( 1, self::rows() );
	}
}
