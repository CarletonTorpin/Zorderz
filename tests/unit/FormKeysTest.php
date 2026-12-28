<?php
/**
 * A form somebody fills in before they are signed in works whatever a page cache does: zorderz/inc/class-zdz-form-keys.php.
 *
 * The cache here is the kind that lengthens a key's life on some requests only (AJAX, with its own cookie on the browser),
 * so a page and its check count half-days differently.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-form-keys.php';

final class FormKeysTest extends TestCase {

	const LONG = 7 * 86400;

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_filters']['zdz_steady_form_keys'] );
	}

	/** WordPress' own count of half-days for a key, on a request where the cache says a life of $life (or nothing). */
	private static function tick( $action, int $life, int $now ): float {
		return ceil( $now / ( ZDZ_Form_Keys::life( $life, $action ) / 2 ) );
	}

	/** Made on a page, checked on AJAX $later seconds on: does WordPress take it (this half-day's or the one before)? */
	private static function taken( $action, int $page_life, int $check_life, int $later ): bool {
		$now = 1798329600 + 100;   // the beginning of a half-day
		$d   = self::tick( $action, $check_life, $now + $later ) - self::tick( $action, $page_life, $now );
		return 0.0 === $d || 1.0 === $d;
	}

	public function test_the_named_keys_are_taken_whatever_the_cache_says(): void {
		foreach ( array( 'zdz_pk', 'zdz_pk_admin_7', 'zdz_register_action' ) as $key ) {
			foreach ( array( DAY_IN_SECONDS, self::LONG ) as $page ) {
				foreach ( array( DAY_IN_SECONDS, self::LONG ) as $check ) {
					$this->assertTrue( self::taken( $key, $page, $check, 60 ), "{$key}: a minute later" );
					$this->assertTrue( self::taken( $key, $page, $check, DAY_IN_SECONDS / 2 ), "{$key}: a half-day later" );
					$this->assertFalse( self::taken( $key, $page, $check, DAY_IN_SECONDS ), "{$key}: a day later it is old, also with the longer life" );
					$this->assertFalse( self::taken( $key, $page, $check, -DAY_IN_SECONDS / 2 ), "{$key}: from the future" );
				}
			}
		}
		$this->assertFalse( self::taken( 'some_other_key', DAY_IN_SECONDS, self::LONG, 60 ), 'the fault itself: any other key, made with one count and checked with another' );
	}

	public function test_every_other_key_goes_by_what_the_site_says(): void {
		foreach ( array( 'wp_rest', 'zdz_pkx', 'xzdz_pk', 'zdz_pk_admin', 'zdz_register_action2', 'log-out', '', -1, 7, null, array( 'zdz_pk' ) ) as $key ) {
			$this->assertSame( self::LONG, ZDZ_Form_Keys::life( self::LONG, $key ) );
			$this->assertSame( 3600, ZDZ_Form_Keys::life( 3600, $key ) );
		}
		$this->assertSame( self::LONG, ZDZ_Form_Keys::life( self::LONG ), 'asked without a name' );
	}

	public function test_an_app_names_its_own_and_can_take_none_away(): void {
		$say = static function ( $names ) {
			$GLOBALS['zdz_test_filters']['zdz_steady_form_keys'] = static function () use ( $names ) { return $names; };
		};
		$say( array( 'app_door_*', 'app_form', '*', 'ab*', '', 5, array( 'x' ) ) );
		$this->assertSame( array( true, true, true, true ), array_map( array( 'ZDZ_Form_Keys', 'is_steady' ), array( 'app_door_12', 'app_door_', 'app_form', 'zdz_pk' ) ) );
		$this->assertSame( array( false, false, false, false ), array_map( array( 'ZDZ_Form_Keys', 'is_steady' ), array( 'app_door', 'app_form_2', 'wp_rest', 'abc' ) ), 'and never every key there is' );
		$say( 'nothing' );
		$this->assertTrue( ZDZ_Form_Keys::is_steady( 'zdz_register_action' ), 'an answer that is no list' );
	}

	/** Every page of the theme with a key for somebody who is not signed in is named, and no cache keeps it. */
	public function test_the_pages_with_a_form_say_that_they_are_not_to_be_kept(): void {
		$root = dirname( __DIR__, 2 );
		foreach ( array( 'page-login.php', 'page-register.php' ) as $page ) {
			$src = (string) file_get_contents( "{$root}/zorderz/{$page}" );
			$at  = strpos( $src, 'ZDZ_Form_Keys::not_kept();' );
			$this->assertNotFalse( $at, $page );
			$this->assertLessThan( strpos( $src, '?>' ), $at, "{$page}: before anything is printed" );
			$this->assertLessThan( strpos( $src, "is_user_logged_in()" ), $at, $page );
			preg_match_all( "/wp_nonce_field\(\s*'([^']+)'/", $src, $m );
			foreach ( $m[1] as $key ) {
				$this->assertTrue( ZDZ_Form_Keys::is_steady( $key ), "{$page}: {$key}" );
			}
		}
		$this->assertStringContainsString( 'DONOTCACHEPAGE', (string) file_get_contents( "{$root}/zorderz/inc/class-zdz-share-link.php" ), 'nor a page behind a link of a customer\'s own' );
		$this->assertMatchesRegularExpression( '/const NONCE = \'zdz_pk\';/', (string) file_get_contents( "{$root}/zorderz/inc/class-zdz-passkey.php" ) );
		$functions = (string) file_get_contents( "{$root}/zorderz/functions.php" );
		$this->assertLessThan( strpos( $functions, '/inc/class-zdz-privacy-view.php' ), strpos( $functions, '/inc/class-zdz-form-keys.php' ), 'loaded before the page that waits for a passkey is served' );
	}

	/** The sign-in page asks again and again whether the link was opened: no cache keeps the answer. */
	public function test_the_platforms_own_answers_are_not_kept(): void {
		$had = $GLOBALS['wp'] ?? null;
		foreach ( array( '/zorderz/v1/magic-link-status' => true, '/ZORDERZ/v1/magic-link-status' => true, 'zorderz/v1/x' => true, '/zorderz-other/v1/x' => false, '/wp/v2/posts' => false, '' => false, '/' => false ) as $route => $want ) {
			$GLOBALS['wp'] = (object) array( 'query_vars' => array( 'rest_route' => $route ) );
			$this->assertSame( $want, ZDZ_Form_Keys::answers( false ), $route );
			$this->assertTrue( ZDZ_Form_Keys::answers( true ), 'what WordPress says already stands' );
		}
		$GLOBALS['wp'] = (object) array( 'query_vars' => array( 'rest_route' => array( '/zorderz/v1/x' ) ) );
		$this->assertFalse( ZDZ_Form_Keys::answers( false ) );
		unset( $GLOBALS['wp'] );
		$this->assertFalse( ZDZ_Form_Keys::answers( false ), 'no request' );
		if ( null !== $had ) {
			$GLOBALS['wp'] = $had;
		}
	}

	/** Nothing in the code counts half-days by another clock, or goes by a page cache's cookie. */
	public function test_nothing_else_touches_the_clock_of_keys(): void {
		$root  = dirname( __DIR__, 2 );
		$found = array();
		foreach ( array( 'zorderz', 'zorderz-apps' ) as $dir ) {
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( "{$root}/{$dir}", FilesystemIterator::SKIP_DOTS ) ) as $f ) {
				if ( 'php' !== $f->getExtension() || preg_match( '#/(vendor|bundled|tests)/#', $f->getPathname() ) ) {
					continue;
				}
				$src = (string) file_get_contents( $f->getPathname() );
				if ( preg_match( "/add_filter\(\s*'nonce_life'|\\\$_COOKIE\[\s*'[^']*(?:cache|nitro)/i", $src ) ) {
					$found[] = basename( $f->getPathname() );
				}
			}
		}
		$this->assertSame( array( 'class-zdz-form-keys.php' ), $found );
	}
}
