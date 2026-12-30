<?php
/**
 * Runs the repository's standalone test scripts under PHPUnit, so CI executes them.
 *
 * Many tests are plain PHP scripts with their own small harness: they need their own stand-ins for WordPress, or a
 * request of their own. PHPUnit only discovers *Test.php classes, so this class finds the scripts by their names
 * (test-*.php here; test-*.php and harness-*.php in an app's own tests folder), runs each in a PHP process of its own
 * and shows its last lines when it fails. A script that a test of its own runs already is left to that test.
 *
 * A script passes when it exits 0 AND says what it checked. The second half matters: a class file that stops at
 * "if ( ! defined( 'ABSPATH' ) ) exit;" ends the whole script with 0 before anything was checked.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class StandaloneScriptsTest extends TestCase {

	private static function root(): string {
		return dirname( __DIR__, 2 );
	}

	/** Every script, by its path from the repository's root. */
	private static function found(): array {
		$out = array();
		foreach ( array( '/tests/unit/test-*.php', '/zorderz-apps/apps/*/tests/test-*.php', '/zorderz-apps/apps/*/tests/harness-*.php' ) as $where ) {
			foreach ( glob( self::root() . $where ) as $path ) {
				$out[ substr( $path, strlen( self::root() ) + 1 ) ] = $path;
			}
		}
		ksort( $out );
		return $out;
	}

	/** The scripts another test class starts itself: script => class. */
	private static function run_elsewhere(): array {
		$out = array();
		foreach ( glob( __DIR__ . '/*Test.php' ) as $class ) {
			if ( __FILE__ !== $class && preg_match_all( "~PHP_BINARY[^;\\n]*'/(test-[a-z0-9-]+\\.php)'~", (string) file_get_contents( $class ), $m ) ) {
				foreach ( $m[1] as $script ) {
					$out[ 'tests/unit/' . $script ] = basename( $class, '.php' );
				}
			}
		}
		return $out;
	}

	public function scripts(): array {
		return array_map( function ( $path ) { return array( $path ); }, array_diff_key( self::found(), self::run_elsewhere() ) );
	}

	/** Does the end of a script's output say what was checked ("12 passed, 0 failed", "All 40 checks passed.", "ALL GREEN")? */
	private static function says_what_it_checked( string $end ): bool {
		return 1 === preg_match( '/[1-9]\d*[^\d\n]{0,60}\b(?:pass|check|ok\b|assert|green)|\b(?:pass|check|ok\b|assert)[a-z]*[^\d\n]{0,20}[1-9]|all green/i', $end );
	}

	/** The lines above a script's last ones that say which check failed: without them a log names the script and no check. */
	private static function what_failed( array $lines ): array {
		return array_map( static function ( $l ) { return mb_strcut( $l, 0, 400 ); }, array_slice( array_values( preg_grep( '/^\s*(?:FAIL|not ok\b|✗|✘|PHP |Fatal|Warning:)/u', $lines ) ?: array() ), 0, 20 ) );
	}

	public function test_a_failing_script_names_its_check(): void {
		$this->assertSame( array( '  FAIL the second one   [""]', '  ✗ and this' ), self::what_failed( array( '  ok   the first one', '  FAIL the second one   [""]', '  ok   nothing failed here', '  ✗ and this', '3 passed, 2 failed' ) ) );
	}

	/**
	 * @dataProvider scripts
	 */
	public function test_script_passes( string $path ): void {
		$cmd = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $path ) . ' 2>&1';
		$out = array();
		$rc  = 0;
		exec( $cmd, $out, $rc ); // sentinel:allow every argument is escapeshellarg()'d; runs repo test scripts only
		$end = implode( "\n", array_slice( $out, -25 ) );
		$this->assertSame( 0, $rc, basename( $path ) . " failed:\n" . implode( "\n", self::what_failed( array_slice( $out, 0, -25 ) ) ) . "\n...\n" . $end );
		if ( preg_match( '/^(?:SKIPPED|Nothing to check)\b.*/m', $end, $m ) ) {
			$this->markTestSkipped( basename( $path ) . ': ' . $m[0] );
		}
		$this->assertTrue( self::says_what_it_checked( substr( $end, -400 ) ), basename( $path ) . " ended with 0 but does not say what it checked, so it may have stopped before its first check. Its last lines:\n" . $end );
	}

	public function test_every_place_has_scripts_and_none_is_left_out(): void {
		$found = self::found();
		$this->assertNotEmpty( preg_grep( '~^tests/unit/~', array_keys( $found ) ) );
		$this->assertNotEmpty( preg_grep( '~^zorderz-apps/~', array_keys( $found ) ) );
		foreach ( self::run_elsewhere() as $script => $class ) {
			$this->assertArrayHasKey( $script, $found, $class . ' runs a script that is not there' );
		}
	}

	public function test_a_script_that_stopped_early_is_noticed(): void {
		foreach ( array( '12 passed, 0 failed', 'RESULT: 68 passed, 0 failed', 'All 15 checks of a served chat passed.', '173 checks passed', '242 checks, 0 failed: lead groups', 'PASS=18  FAIL=0', '115 of 115 checks passed', '100 ok, 0 failed', "ok   the last one\n  ALL GREEN", 'All tests passed. (68 assertions)' ) as $said ) {
			$this->assertTrue( self::says_what_it_checked( $said ), $said );
		}
		foreach ( array( '', "\n", '0 passed, 0 failed', 'PHP Notice: something in file.php on line 12', 'checking the first page' ) as $said ) {
			$this->assertFalse( self::says_what_it_checked( $said ), $said );
		}
	}
}
