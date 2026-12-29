<?php
/**
 * WordPress puts a backslash before every quote and apostrophe that arrives. Knowledge and Leads take it off before they keep
 * what somebody typed: a document's title, a note about a lead, the words of a search. Else "Alex's terms" is kept as
 * "Alex\'s terms", and a search for it finds nothing.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class TypedWordsUnslashedTest extends TestCase {

	public function test_no_typed_words_are_kept_with_their_slashes(): void {
		$root = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/';
		foreach ( array_merge( glob( $root . '{knowledge,leads}/includes/*.php', GLOB_BRACE ), array( $root . 'knowledge/app.php', $root . 'leads/app.php' ) ) as $file ) {
			preg_match_all( '/sanitize_(?:text|textarea)_field\(\s*\$_POST\[\s*\'(\w+)\'/', (string) file_get_contents( $file ), $m );
			$this->assertSame( array(), array_values( array_diff( $m[1], array( 'nonce' ) ) ), basename( $file ) . ': wp_unslash() first' );
		}
	}
}
