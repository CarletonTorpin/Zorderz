<?php
/**
 * The words of an opened Project and of the materials desk come from the server, in the person's language. The English beside each
 * key in the scripts only stands in when a word did not come: every key has its word on the server, the same one.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class JobsScreenWordsTest extends TestCase {

	private const JOBS = '/zorderz-apps/apps/jobs/';

	/** Key => the English beside it, of every word( 'key', 'plain' ) and t( 'key', 'plain' ) in a script. */
	private static function asked( string $script ): array {
		preg_match_all( "/\\b(?:word|t)\\('([A-Za-z]\\w*)', '((?:[^'\\\\]|\\\\.)*)'/", (string) file_get_contents( dirname( __DIR__, 2 ) . self::JOBS . 'assets/js/' . $script ), $m, PREG_SET_ORDER );
		return array_combine( array_column( $m, 1 ), array_map( 'stripslashes', str_replace( '\u2026', '…', array_column( $m, 2 ) ) ) );
	}

	/** Key => the word of every 'key' => __( 'word' ) in the app. */
	private static function sent(): array {
		$out = array();
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . self::JOBS . 'includes', FilesystemIterator::SKIP_DOTS ) ) as $f ) {
			preg_match_all( "/'([A-Za-z]\\w*)'\\s*=>\\s*__\\( '((?:[^'\\\\]|\\\\.)*)', 'zorderz' \\)/", 'php' === $f->getExtension() ? (string) file_get_contents( $f->getPathname() ) : '', $m, PREG_SET_ORDER );
			foreach ( $m as $x ) {
				$out[ $x[1] ][] = stripslashes( $x[2] );
			}
		}
		return $out;
	}

	public function test_every_word_of_the_desk_and_of_a_project_is_on_the_server(): void {
		$sent = self::sent();
		$n    = 0;
		foreach ( array( 'project-orders.js', 'projects.js' ) as $script ) {
			foreach ( self::asked( $script ) as $key => $plain ) {
				++$n;
				$this->assertArrayHasKey( $key, $sent, $script );
				$this->assertContains( $plain, $sent[ $key ], $script . ': ' . $key );
			}
		}
		$this->assertGreaterThan( 100, $n );
	}

	public function test_no_heading_is_written_in_the_scripts(): void {
		foreach ( array( 'project-orders.js', 'projects.js' ) as $script ) {
			$this->assertSame( 0, preg_match( '/<h[1-6][^>]*>[A-Za-z]/', (string) file_get_contents( dirname( __DIR__, 2 ) . self::JOBS . 'assets/js/' . $script ) ), $script );
		}
	}
}
