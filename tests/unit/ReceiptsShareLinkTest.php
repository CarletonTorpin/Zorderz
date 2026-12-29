<?php
/**
 * Receipts: every receipt gets its own link made of words, and the pages load their own files.
 *
 *   - the word list the links are drawn from is found where it ships, and is large enough for the platform's
 *     entropy floor (a list that is too small mints nothing: a receipt is never published without its own link);
 *   - a minted link is four words of that list, and reads back as itself;
 *   - no class in includes/ builds an address or a file name from its own folder.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class ReceiptsShareLinkTest extends TestCase {

	private static function app( string $rel = '' ): string {
		return dirname( __DIR__, 2 ) . '/zorderz-apps/apps/receipts/' . $rel;
	}

	public static function setUpBeforeClass(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-share-link.php';
		require_once self::app( 'includes/class-zrcpt-sanitize.php' );
		if ( ! class_exists( 'ZRCPT_Receipt' ) ) {
			require_once self::app( 'includes/class-zrcpt-receipt.php' );
		}
	}

	public function test_the_word_list_is_found_and_large_enough(): void {
		$list = ZRCPT_Receipt::share_wordlist();
		$this->assertGreaterThanOrEqual( 1000, count( $list ), 'below this the platform mints no link' );
		$this->assertSame( count( $list ), count( array_unique( $list ) ) );
	}

	public function test_a_link_is_four_words_of_the_list(): void {
		$token = ZRCPT_Receipt::generate_share_token();
		$words = explode( '-', $token );
		$this->assertCount( 4, $words );
		$this->assertSame( array(), array_diff( $words, ZRCPT_Receipt::share_wordlist() ) );
		$this->assertSame( $token, ZRCPT_Receipt::normalize_share_token( strtoupper( str_replace( '-', ' ', $token ) ) ), 'read aloud and typed back' );
	}

	public function test_no_class_builds_a_path_from_the_includes_folder(): void {
		foreach ( glob( self::app( 'includes/*.php' ) ) as $f ) {
			$src = (string) file_get_contents( $f );
			$this->assertStringNotContainsString( 'plugin_dir_url( __FILE__ )', $src, basename( $f ) . ': the app\'s address is ZRCPT_URL' );
			$this->assertDoesNotMatchRegularExpression( '#(?<!dirname\( )__DIR__(?! \)) \. \'/(?:data|assets|templates)/#', $src, basename( $f ) );
		}
		$src = (string) file_get_contents( self::app( 'includes/class-zrcpt-receipt.php' ) );
		preg_match_all( "/ZRCPT_URL \. '([^']+)'/", $src, $m );
		$this->assertNotEmpty( $m[1] );
		foreach ( $m[1] as $rel ) {
			$this->assertFileExists( self::app( $rel ) );
		}
	}
}
