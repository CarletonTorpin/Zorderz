<?php
/**
 * The apps' class files are read when a class is first used (zorderz-apps/class-loader.php): the list is right, every
 * app uses it, and nobody asks for a class in a way that a class not used yet would answer wrongly.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/bin/class-files.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/class-loader.php';

final class ClassFilesTest extends TestCase {

	/** "Has it been used?" is the question these ask: what was never used has nothing to forget and nothing to tell. */
	const ASKS_FOR_USED = array( 'ZRO_Vehicles', 'ZANA_Count_Route', 'ZEST_Desk_App' );

	private static function root(): string {
		return dirname( __DIR__, 2 );
	}

	/** Every PHP file of the theme and the apps, without tests and foreign code: path => its text. */
	private static function shipped(): array {
		$out = array();
		foreach ( array( 'zorderz', 'zorderz-apps' ) as $dir ) {
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( self::root() . '/' . $dir, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
				$path = substr( (string) $f, strlen( self::root() ) + 1 );
				if ( 'php' === $f->getExtension() && ! preg_match( '#/(tests|vendor)/|^zorderz/bundled/#', $path ) ) {
					$out[ $path ] = (string) file_get_contents( (string) $f );
				}
			}
		}
		return $out;
	}

	public function test_the_list_is_as_the_files_are(): void {
		$this->assertSame(
			zdz_class_files_php( zdz_class_files( self::root() . '/zorderz-apps/apps' ) ),
			(string) file_get_contents( self::root() . '/zorderz-apps/class-files.php' ),
			'run: php bin/class-files.php'
		);
	}

	public function test_nothing_happens_when_a_listed_file_is_read(): void {
		$made = static function ( string $php ) {
			return zdz_only_classes( token_get_all( "<?php\n" . $php ), __DIR__, array() );
		};
		$this->assertSame( array( 'A' ), $made( "if ( ! defined( 'ABSPATH' ) ) { exit; }\n/** words */ final class A extends B { const X = 1; function a() { return \"{\$this->b} \${c}\"; } }" ) );
		$this->assertSame( array( 'A', 'B' ), $made( "defined( 'ABSPATH' ) || exit; interface A {} trait B { public \$a = array( 1 ); }" ) );
		$this->assertSame( array( 'A' ), $made( "if ( ! class_exists( 'A' ) ) { class A {} }" ) );
		$this->assertSame( array( 'A' ), $made( "if ( ! class_exists( 'A', false ) ) : class A {} endif;" ) );
		foreach ( array( 'class A {} A::init();', 'class A {} new A();', "define( 'X', 1 ); class A {}", 'function a() {} class A {}', '$a = 1; class A {}', "const X = 1; class A {}", "class A {} add_action( 'init', 'a' );", "if ( ! class_exists( 'A' ) ) { class A {} A::init(); }", "if ( ! class_exists( 'B' ) ) { class A {} }", "if ( is_admin() ) { class A {} }", "require_once __DIR__ . '/not-there.php'; class A {}", "return array( 1 );" ) as $php ) {
			$this->assertNull( $made( $php ), $php );
		}
	}

	public function test_every_app_that_has_classes_loads_them_this_way(): void {
		$left = array();
		foreach ( glob( self::root() . '/zorderz-apps/apps/*/app.php' ) as $f ) {
			$php = (string) file_get_contents( $f );
			if ( preg_match( '/^\s*require_once[^;]*(?:class|trait|interface)-(?!loader)[^;]*;/m', $php, $m ) || ( false !== strpos( $php, 'zdz_app_file(' ) ) !== ( false !== strpos( $php, "require_once dirname( __DIR__, 2 ) . '/class-loader.php';" ) ) ) {
				$left[] = basename( dirname( $f ) ) . ': ' . trim( $m[0] ?? 'loader' );
			}
		}
		$this->assertSame( array(), $left );
	}

	public function test_a_class_that_waits_is_not_asked_for_as_loaded(): void {
		$list  = require self::root() . '/zorderz-apps/class-files.php';
		$names = array_flip( array_map( 'strtolower', array_merge( ...array_map( static function ( $c ) { return (array) $c; }, array_values( $list['classes'] ) ) ) ) );
		$wrong = array();
		foreach ( self::shipped() as $path => $php ) {
			preg_match_all( '/(?:class|interface|trait)_exists\(\s*\'\\\\?(\w+)\'\s*,\s*false\s*\)/', $php, $all, PREG_SET_ORDER );
			foreach ( $all as $m ) {
				$declares = preg_match( '/^\s*(?:final\s+|abstract\s+)*(?:class|interface|trait)\s+' . $m[1] . '\b/m', $php );
				if ( isset( $names[ strtolower( $m[1] ) ] ) && ! $declares && ! in_array( $m[1], self::ASKS_FOR_USED, true ) ) {
					$wrong[] = $path . ': ' . $m[1];
				}
			}
		}
		$this->assertSame( array(), $wrong, 'false says "not used yet" here: ask with class_exists( \'Class\' )' );
	}

	public function test_a_file_waits_until_its_class_is_used(): void {
		$app  = self::root() . '/zorderz-apps/apps/';
		$code = 'define( "ABSPATH", "/" ); require ' . var_export( self::root() . '/zorderz-apps/class-loader.php', true ) . ';'
			. '$read = static function () { return count( array_filter( get_included_files(), static function ( $f ) { return false !== strpos( $f, "/zorderz-apps/apps/" ); } ) ); };'
			. 'zdz_app_file( ' . var_export( $app . 'jobs/includes/class-zjob-job-stage.php', true ) . ' ); zdz_app_file( ' . var_export( $app . 'jobs/includes/class-zjob-pack.php', true ) . ' );'
			. 'echo $read(), class_exists( "ZJOB_Rules", false ) ? "y" : "n", class_exists( "ZJOB_Rules" ) ? "y" : "n", $read() > 0 ? "y" : "n", class_exists( "zjob_job_STAGE" ) ? "y" : "n", class_exists( "ZJOB_Nobody" ) ? "y" : "n";';
		$out  = array();
		exec( escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $code ) . ' 2>&1', $out ); // sentinel:allow — a small program of this test, in a process of its own
		$this->assertSame( '0nyyyn', implode( '', $out ), 'also a class that only another file asks for, and in any case of letters' );
	}
}
