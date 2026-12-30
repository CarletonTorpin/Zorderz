<?php
/**
 * PHP's JIT in its "function" mode gives wrong answers in this code (php-jit.php): it is known when it is there, it is off before
 * any other file of ours is read, and an administrator is told what to ask the host for.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/zorderz/inc/php-jit.php';
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
}
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-integration-tests.php';

final class PhpJitTest extends TestCase {

	public function test_the_theme_and_the_apps_hold_the_same_file_and_read_it_first(): void {
		$root = dirname( __DIR__, 2 );
		$this->assertFileEquals( $root . '/zorderz-apps/php-jit.php', $root . '/zorderz/inc/php-jit.php' );
		foreach ( array( '/zorderz/functions.php', '/zorderz-apps/zorderz-apps.php' ) as $f ) {
			$this->assertSame( 1, preg_match( '/^\s*(?:require|include)(?:_once)?\b[^\n]*/m', (string) file_get_contents( $root . $f ), $m ) );
			$this->assertStringContainsString( "php-jit.php'", $m[0], "$f reads another file first, and that one is compiled with the JIT on" );
		}
	}

	/** PHP's own words and numbers (its manual, "opcache.jit"), beside what 8.2 and 8.3 answered for each. */
	public function test_what_a_setting_means(): void {
		foreach ( array(
			'off'      => array( '', '0', 'off', 'Off', 'no', 'false', 'disable', '1200', '1250', 'nonsense', '-5', "1205\n1", '12345' ),
			'tracing'  => array( '1', 'on', 'yes', 'tracing', 'Tracing', ' tracing ', '1254', '1255', '254', '55' ),
			'function' => array( 'function', 'FUNCTION', '1205', '1235', '1215', '1225', '1245', '205', '5', '1201' ),
		) as $kind => $sets ) {
			foreach ( $sets as $set ) {
				$this->assertSame( $kind, ZDZ_PHP_Jit::kind( $set, '64M' ), "opcache.jit=$set" );
				$this->assertSame( 'off', ZDZ_PHP_Jit::kind( $set, '0' ), "opcache.jit=$set without a buffer, as PHP ships" );
			}
		}
	}

	/** A PHP of its own with a setting: what it is set to, and whether the JIT is on after the file was read. */
	private static function php( string $jit ): ?array {
		$code = 'define( "ABSPATH", "/" ); $s = static function () { return (bool) ( opcache_get_status( false )["jit"]["on"] ?? false ); }; $before = $s(); '
			. 'require ' . var_export( dirname( __DIR__, 2 ) . '/zorderz/inc/php-jit.php', true ) . '; echo json_encode( array( "before" => $before, "after" => $s() ) + ZDZ_PHP_Jit::state() );';
		foreach ( array( '', '-d zend_extension=opcache ' ) as $load ) {
			$out = shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . $load . '-d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.jit_buffer_size=16M -d opcache.jit=' . escapeshellarg( $jit ) . ' -r ' . escapeshellarg( $code ) . ' 2>/dev/null' );
			$got = json_decode( (string) $out, true );
			if ( is_array( $got ) ) {
				return $got;
			}
		}
		return null;
	}

	public function test_a_server_in_that_mode_has_it_off_for_us_and_any_other_is_left_alone(): void {
		$f = self::php( 'function' );
		if ( null === $f || ! $f['before'] ) {
			$this->markTestSkipped( 'this PHP has no JIT to switch' );
		}
		foreach ( array( 'function', '1205', '1235' ) as $jit ) {
			$this->assertSame( array( 'before' => true, 'after' => false, 'kind' => 'function', 'set' => $jit, 'quiet' => true ), self::php( $jit ), $jit );
		}
		foreach ( array( 'tracing', '1254' ) as $jit ) {
			$this->assertSame( array( 'before' => true, 'after' => true, 'kind' => 'tracing', 'set' => $jit, 'quiet' => false ), self::php( $jit ), $jit );
		}
		$this->assertSame( array( false, false, 'off' ), array_values( array_intersect_key( self::php( 'disable' ), array( 'before' => 1, 'after' => 1, 'kind' => 1 ) ) ) );
	}

	public function test_an_administrator_is_told(): void {
		$page = new ReflectionClass( 'ZDZ_Integration_Tests' );
		$h    = $page->newInstanceWithoutConstructor();
		$good = $h->site_health_result( array( 'kind' => 'off', 'set' => 'tracing', 'quiet' => false ) );
		$this->assertSame( array( 'good', '<p>Off, as PHP ships.</p>' ), array( $good['status'], $good['description'] ) );
		$this->assertSame( 'good', $h->site_health_result( array( 'kind' => 'tracing', 'set' => '1', 'quiet' => false ) )['status'] );
		$kept = $h->site_health_result( array( 'kind' => 'function', 'set' => '1235', 'quiet' => true ) );
		$this->assertSame( 'recommended', $kept['status'] );
		$this->assertStringContainsString( 'opcache.jit=1235', $kept['description'] );
		$this->assertStringContainsString( 'Zorderz switches it off for itself on every visit.', $kept['description'] );
		$this->assertStringContainsString( 'opcache.jit=tracing', $kept['description'] );
		$open = $h->site_health_result( array( 'kind' => 'function', 'set' => 'function', 'quiet' => false ) );
		$this->assertSame( 'critical', $open['status'] );
		$this->assertStringContainsString( 'this server does not allow that', $open['description'] );
		$this->assertArrayHasKey( 'zdz_php_jit', $h->site_health( array() )['direct'] );
		$this->assertNull( $h->site_health( null ), 'another plugin\'s mistake is not made worse' );
		$line = $page->getMethod( 'check_php_jit' );
		$line->setAccessible( true );
		$this->assertSame( array( 'name', 'pass', 'detail' ), array_keys( $line->invoke( $h ) ) );
	}
}
