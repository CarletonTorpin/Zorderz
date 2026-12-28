<?php
/**
 * A person's own e-mail address is changed on their profile page, where WordPress has the new address confirmed, and not
 * by a REST request, which asks for nothing: the address says whose mailbox and calendar the site reads for them.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-admin-ui.php';

final class OwnEmailAddressTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['zdz_test_user_roles']  = array( 5 => array( 'zdz_sales' ), 6 => array( 'administrator' ) );
		$GLOBALS['zdz_test_user_emails'] = array( 5 => 'Casey@example.com' );
		$GLOBALS['zdz_test_user_caps']   = array( 6 => array( 'edit_users' ) );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_user_emails'], $GLOBALS['zdz_test_user_caps'], $GLOBALS['zdz_test_current_user'] );
	}

	public function test_a_changed_address_is_refused_everything_else_goes_through(): void {
		$GLOBALS['zdz_test_current_user'] = 5;
		$ask = static function ( array $u ) { return ZDZ_Admin_UI::own_address_is_confirmed( (object) $u ); };
		$r   = $ask( array( 'ID' => 5, 'user_email' => 'office@example.com' ) );
		$this->assertInstanceOf( 'WP_Error', $r );
		$this->assertSame( 'zdz_email_unconfirmed', $r->get_error_code() );
		$this->assertIsObject( $ask( array( 'ID' => 5, 'display_name' => 'Casey E.' ) ) );
		$this->assertNotInstanceOf( 'WP_Error', $ask( array( 'ID' => 5, 'display_name' => 'Casey E.' ) ), 'a new name' );
		$this->assertNotInstanceOf( 'WP_Error', $ask( array( 'ID' => 5, 'user_email' => 'casey@example.com' ) ), 'the address they have' );
		$GLOBALS['zdz_test_current_user'] = 6;
		$this->assertNotInstanceOf( 'WP_Error', $ask( array( 'ID' => 5, 'user_email' => 'office@example.com' ) ), 'an administrator may' );
		$was = new WP_Error( 'x', 'y' );
		$this->assertSame( $was, ZDZ_Admin_UI::own_address_is_confirmed( $was ), 'another refusal is passed on' );
	}

	public function test_it_is_asked(): void {
		$this->assertStringContainsString( "add_filter( 'rest_pre_insert_user', [ __CLASS__, 'own_address_is_confirmed' ], 10, 2 );", (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-admin-ui.php' ) );
	}
}
