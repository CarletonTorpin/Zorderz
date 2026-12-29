<?php
/**
 * ZDZ_Privacy_Asks: an account in Privacy View asks to see one photo; one administrator allows it for an hour, or denies it.
 *
 * Its rules live in its table's queries, so tests/unit/test-privacy-asks.php runs the real class and its migration over a
 * small database in a process of its own; this runs that script.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class PrivacyAsksTest extends TestCase {

	public function test_an_ask_its_answer_and_what_it_opens(): void {
		if ( ! function_exists( 'exec' ) ) {
			$this->markTestSkipped( 'this machine cannot start a second PHP process' );
		}
		$out  = array();
		$code = 1;
		exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/test-privacy-asks.php' ) . ' 2>&1', $out, $code );
		if ( isset( $out[0] ) && 0 === strpos( $out[0], 'SKIPPED' ) ) {
			$this->markTestSkipped( $out[0] );
		}
		$failed = array_values( array_filter( $out, function ( $l ) { return 0 !== strpos( $l, '  ok' ); } ) );
		$this->assertSame( 0, $code, implode( "\n", $failed ) );
		$this->assertMatchesRegularExpression( '/^All \d+ ask assertions passed\.$/', (string) end( $out ) );
	}
}
