<?php
/**
 * The billing sign-in that begins on the app's own Settings, and the way back to it.
 *
 *   - Only an administrator gets the provider's address, only an https one, and only where an app offers the sign-in.
 *   - Whoever began there comes back there, once, with what came of it; whoever began in wp-admin does not.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/notify-media-stubs.php';
if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $k ) { return $GLOBALS['zdz_test_transients'][ $k ] ?? false; }
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['zdz_test_transients'][ $k ] = $v; return true; }
}
if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( $k ) { unset( $GLOBALS['zdz_test_transients'][ $k ] ); return true; }
}
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-core-credentials.php';

final class BillingSigninFromHomeTest extends TestCase {

	protected function setUp(): void {
		zdz_notify_test_reset();
		unset( $GLOBALS['zdz_test_transients'] );
		$GLOBALS['zdz_test_user_caps'] = array( 1 => array( 'manage_options', 'zdz_access_app' ), 2 => array( 'zdz_access_app' ) );
	}

	protected function tearDown(): void {
		$this->setUp();
		zdz_notify_test_reset();
	}

	private function offer( string $url ): void {
		$GLOBALS['zdz_test_filters']['zdz_billing_connect_url'] = static function () use ( $url ) { return $url; };
	}

	public function test_only_an_administrator_and_only_a_real_sign_in(): void {
		$this->assertSame( '', ZDZ_Core_Credentials::fb_connect_from_home( 1 ), 'no app offers one' );
		$this->offer( 'http://billing.example.com/authorize' );
		$this->assertSame( '', ZDZ_Core_Credentials::fb_connect_from_home( 1 ), 'not over a plain line' );
		$this->offer( 'https://billing.example.com/authorize?state=s1' );
		$this->assertSame( '', ZDZ_Core_Credentials::fb_connect_from_home( 2 ) );
		$this->assertSame( '', ZDZ_Core_Credentials::fb_connect_from_home( 0 ) );
		$this->assertSame( '', ZDZ_Core_Credentials::fb_way_home( 1 ), 'and nobody is noted for an address they did not get' );
		$this->assertSame( 'https://billing.example.com/authorize?state=s1', ZDZ_Core_Credentials::fb_connect_from_home( 1 ) );
	}

	public function test_back_to_where_it_began_once(): void {
		$this->offer( 'https://billing.example.com/authorize' );
		ZDZ_Core_Credentials::fb_connect_from_home( 1 );
		$this->assertSame( '', ZDZ_Core_Credentials::fb_way_home( 2 ), 'somebody else' );
		$this->assertStringEndsWith( '/?zdz_authorized=freshbooks', ZDZ_Core_Credentials::fb_way_home( 1 ) );
		$this->assertSame( '', ZDZ_Core_Credentials::fb_way_home( 1 ), 'the note counts once' );

		ZDZ_Core_Credentials::fb_connect_from_home( 1 );
		$back = ZDZ_Core_Credentials::fb_way_home( 1, 'It was <b>turned down</b> & closed.' );
		parse_str( (string) parse_url( $back, PHP_URL_QUERY ), $q );
		$this->assertSame( array( 'zdz_auth_error' => 'It was turned down & closed.' ), $q );
	}
}
