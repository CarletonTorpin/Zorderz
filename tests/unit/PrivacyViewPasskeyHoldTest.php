<?php
/**
 * An account in Privacy View whose sign-in waits for its passkey: what the gate opens, and what it says.
 *
 * The gate asks the passkey service by its class name, so tests/unit/test-privacy-view-passkey-hold.php stands in for it in
 * a process of its own; this runs that script.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class PrivacyViewPasskeyHoldTest extends TestCase {

	public function test_a_held_session_reaches_its_own_page_and_nothing_else(): void {
		if ( ! function_exists( 'exec' ) ) {
			$this->markTestSkipped( 'this machine cannot start a second PHP process' );
		}
		$out  = array();
		$code = 1;
		exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/test-privacy-view-passkey-hold.php' ) . ' 2>&1', $out, $code );
		$failed = array_values( array_filter( $out, function ( $l ) { return 0 !== strpos( $l, '  ok' ); } ) );
		$this->assertSame( 0, $code, implode( "\n", $failed ) );
		$this->assertMatchesRegularExpression( '/^All \d+ passkey-hold assertions passed\.$/', (string) end( $out ) );
	}
}
