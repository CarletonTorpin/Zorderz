<?php
/**
 * A passkey as the second step of a Privacy View account's sign-in (ZDZ_Passkey), and the code emails and audit rows
 * that go with it. Each case of support/passkey-cases.php is one test here.
 *
 * The cases need WordPress's session store, cookies and nonces exactly as WordPress makes them, so they run together in
 * one PHP process of their own, once, and each test reports its own case. By hand:
 *   php tests/unit/support/passkey-cases.php
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class PasskeyTest extends TestCase {

	/** What the run said: case => [ ok | failed | skipped, why ]. */
	private static $said = null;

	private static function file(): string {
		return __DIR__ . '/support/passkey-cases.php';
	}

	/** Every case the file holds, by name. */
	public static function cases(): array {
		preg_match_all( "/^pk_case\( '((?:[^'\\\\]|\\\\.)*)', /m", (string) file_get_contents( self::file() ), $m );
		$out = array();
		foreach ( $m[1] as $name ) {
			$name         = strtr( $name, array( "\\'" => "'", '\\\\' => '\\' ) );
			$out[ $name ] = array( $name );
		}
		return $out;
	}

	private static function said(): array {
		if ( null === self::$said ) {
			$out = array();
			$rc  = 0;
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( self::file() ) . ' --json 2>&1', $out, $rc ); // sentinel:allow both arguments are escapeshellarg()'d; runs this repository's own cases only
			$said       = json_decode( implode( "\n", $out ), true );
			self::$said = is_array( $said ) ? $said : array( '' => array( 'failed', implode( "\n", array_slice( $out, -20 ) ) ) );
		}
		return self::$said;
	}

	/**
	 * @dataProvider cases
	 */
	public function test_case( string $name ): void {
		$said = self::said();
		$this->assertArrayHasKey( $name, $said, 'the run stopped before this case: ' . ( $said[''][1] ?? '' ) );
		if ( 'skipped' === $said[ $name ][0] ) {
			$this->markTestSkipped( $said[ $name ][1] );
		}
		$this->assertSame( 'ok', $said[ $name ][0], $said[ $name ][1] );
	}

	public function test_every_case_is_a_test(): void {
		$this->assertGreaterThanOrEqual( 70, count( self::cases() ) );
		$this->assertSame( array_keys( self::cases() ), array_keys( self::said() ) );
	}
}
