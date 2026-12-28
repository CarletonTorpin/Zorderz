<?php
/**
 * Leads: the CRM login and the Ai key come from the platform's credentials first, then from the ones kept for Leads alone.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/leads/includes/class-zl-oauth-state.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/leads/includes/class-zl-choices.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/leads/includes/class-zl-admin.php';

final class LeadsCredentialsTest extends TestCase {

	private const DIR = __DIR__ . '/../../zorderz-apps/apps/leads/';

	protected function setUp(): void {
		foreach ( array( 'zl_ns_email', 'zl_ns_api_key', 'zl_poe_api_key' ) as $k ) {
			unset( $GLOBALS['zdz_test_options'][ $k ] );
		}
	}

	protected function tearDown(): void {
		$this->setUp();
	}

	/** A key the way Leads keeps its own. */
	private function sealed( string $plain ): string {
		$key = wp_salt( 'auth' );
		return (string) openssl_encrypt( $plain, 'AES-256-CBC', $key, 0, substr( hash( 'sha256', $key ), 0, 16 ) );
	}

	public function test_the_platform_is_asked_first(): void {
		$src = (string) file_get_contents( self::DIR . 'includes/class-zl-admin.php' );
		foreach ( array( 'get_shared_option', 'decrypt_shared' ) as $fn ) {
			$start = strpos( $src, 'public static function ' . $fn . '(' );
			$body  = substr( $src, $start, strpos( $src, "\n    }\n", $start ) - $start );
			$this->assertLessThan( strpos( $body, 'get_option' ), strpos( $body, 'self::core_first(' ), $fn . ' asks Core first' );
		}
	}

	public function test_the_ones_kept_for_leads_answer_where_the_platform_has_none(): void {
		$GLOBALS['zdz_test_options']['zl_ns_email']   = 'crm@example.com';
		$GLOBALS['zdz_test_options']['zl_ns_api_key'] = $this->sealed( 'own-key-0123456789' );
		$this->assertSame( 'crm@example.com', ZL_Admin::get_shared_option( 'zl_ns_email' ) );
		$this->assertSame( 'own-key-0123456789', ZL_Admin::decrypt_shared( 'zl_ns_api_key' ) );

		$this->setUp();
		$this->assertSame( '', ZL_Admin::decrypt_shared( 'zl_poe_api_key' ), 'nothing anywhere: nothing' );
	}
}
