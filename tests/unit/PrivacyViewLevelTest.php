<?php
/**
 * ZDZ_Privacy_View_Level: the level "Aggregate figures" of an account in Privacy View, and the chat's switch in it.
 *
 * Its rules hold over WordPress's own order of writing user meta (filters, actions, the cache, the database), which this
 * suite's stand-ins do not have, so tests/unit/test-privacy-view-level.php runs them in a process of its own; this runs
 * that script.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class PrivacyViewLevelTest extends TestCase {

	public function test_the_level_and_the_chats_switch(): void {
		if ( ! function_exists( 'exec' ) ) {
			$this->markTestSkipped( 'this machine cannot start a second PHP process' );
		}
		$out  = array();
		$code = 1;
		exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/test-privacy-view-level.php' ) . ' 2>&1', $out, $code );
		$failed = array_values( array_filter( $out, function ( $l ) { return 0 !== strpos( $l, '  ok' ); } ) );
		$this->assertSame( 0, $code, implode( "\n", $failed ) );
		$this->assertMatchesRegularExpression( '/^All \d+ level assertions passed\.$/', (string) end( $out ) );
	}
}
