<?php
/**
 * The address of the sign-in page is the page's own (zdz_login_page_url() in functions.php).
 *
 * A server that cannot rewrite addresses gives its pages addresses with /index.php/ in them. "/login/" is no page there:
 * WordPress sent the browser from it to the sign-in address, which was "/login/" again.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

/**
 * In a process of its own: other files define these stand-ins differently.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class LoginAddressTest extends TestCase {

	/** The function as it stands in functions.php, which cannot be loaded whole. */
	private static function take( string $name ): string {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz/functions.php' );
		return preg_match( '/^function ' . $name . '\\(.*?^}/ms', $src, $m ) ? $m[0] : '';
	}

	public function test_the_pages_own_address(): void {
		$GLOBALS['zdz_page'] = null;
		$GLOBALS['zdz_link'] = '';
		if ( ! function_exists( 'get_page_by_path' ) ) {
			function get_page_by_path( $p ) { return 'login' === $p ? $GLOBALS['zdz_page'] : null; }
		}
		if ( ! function_exists( 'get_permalink' ) ) {
			function get_permalink( $p = null ) { return $GLOBALS['zdz_link']; }
		}
		if ( ! function_exists( 'home_url' ) ) {
			function home_url( $p = '' ) { return 'https://app.example.com' . $p; }
		}
		$code = self::take( 'zdz_login_page_url' );
		$this->assertNotSame( '', $code );
		eval( $code ); // sentinel:allow the function under test, out of this repository's own file
		$home = home_url( '/login/' );
		$this->assertSame( $home, zdz_login_page_url(), 'no such page: as before' );
		$GLOBALS['zdz_page'] = (object) array( 'ID' => 7, 'post_status' => 'publish' );
		foreach ( array( 'https://app.example.com/login/', 'https://app.example.com/index.php/login/', 'https://app.example.com/?page_id=7' ) as $own ) {
			$GLOBALS['zdz_link'] = $own;
			$this->assertSame( $own, zdz_login_page_url() );
			$this->assertSame( $own, zdz_login_page_url( $GLOBALS['zdz_page'] ) );
		}
		$GLOBALS['zdz_link'] = false;
		$this->assertSame( $home, zdz_login_page_url() );
	}

	/** Signing in and signing out go to the same page; the two addresses of the email link's own file are not this one's. */
	public function test_nothing_in_functions_php_writes_the_address_by_hand(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz/functions.php' );
		$this->assertSame( 1, substr_count( $src, "home_url( '/login/' )" ), 'only as the last resort' );
		$this->assertStringContainsString( 'wp_logout_url( zdz_login_page_url() )', $src );
		$this->assertStringContainsString( 'return zdz_login_page_url( $login_page );', $src );
	}
}
