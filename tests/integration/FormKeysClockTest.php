<?php
/**
 * A key made on a page and checked on another kind of request, with a page cache between the two that lengthens the life of
 * keys on AJAX only: WordPress' own functions, and the page that waits for a passkey (zorderz/inc/class-zdz-form-keys.php).
 *
 * @package Zorderz\Tests
 */

final class FormKeysClockTest extends ZDZ_Database_Case {

	/** Is this request the kind on which the cache lengthens the life of keys? */
	private $ajax = false;

	public function set_up() {
		parent::set_up();
		$this->ajax = false;
		foreach ( array( 10, PHP_INT_MAX - 1 ) as $at ) {
			add_filter( 'nonce_life', function ( $life ) { return $this->ajax ? 7 * DAY_IN_SECONDS : $life; }, $at );
		}
	}

	private function made_on_a_page_checked_on_ajax( string $key ) {
		$this->ajax = false;
		$nonce      = wp_create_nonce( $key );
		$this->ajax = true;
		return wp_verify_nonce( $nonce, $key );
	}

	public function test_a_form_filled_in_before_signing_in_is_taken(): void {
		wp_set_current_user( 0 );
		$this->assertFalse( $this->made_on_a_page_checked_on_ajax( 'any_other_key' ), 'the cache does what it does' );
		$this->assertSame( 1, $this->made_on_a_page_checked_on_ajax( 'zdz_register_action' ) );
		$this->assertSame( 1, $this->made_on_a_page_checked_on_ajax( 'zdz_pk_admin_7' ) );
		$this->assertSame( 1, $this->made_on_a_page_checked_on_ajax( 'zest_access_0a1b2c' ), 'the page an administrator opens from an email about an estimate' );
		$this->assertFalse( wp_verify_nonce( wp_create_nonce( 'zdz_register_action' ), 'zdz_pk' ), 'a key still opens its own door only' );
	}

	public function test_the_page_that_waits_for_a_passkey_is_not_out_of_date(): void {
		$nonce      = self::call( 'ZDZ_Passkey', 'page_nonce', 7, 'a-session' );
		$this->ajax = true;
		$this->assertSame( 10, strlen( $nonce ) );
		$this->assertTrue( self::call( 'ZDZ_Passkey', 'page_nonce_ok', 7, 'a-session', $nonce ) );
		$this->assertFalse( self::call( 'ZDZ_Passkey', 'page_nonce_ok', 7, 'another-session', $nonce ) );
		$this->assertFalse( self::call( 'ZDZ_Passkey', 'page_nonce_ok', 8, 'a-session', $nonce ) );
	}

	public function test_registering_is_decided_by_the_setting_not_by_the_form(): void {
		$page = (string) file_get_contents( ZDZ_Test_Site::root() . '/zorderz/page-register.php' );
		$ask  = strpos( $page, "if ( ! get_option( 'users_can_register' ) || '' === \$zdz_register_role ) {" );
		$this->assertNotFalse( $ask );
		$this->assertLessThan( strpos( $page, 'wp_insert_user(' ), $ask, 'asked before an account is made' );
		$this->assertSame( 1, substr_count( $page, 'wp_insert_user(' ), 'and there is one road to an account' );
	}
}
