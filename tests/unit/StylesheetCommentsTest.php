<?php
/**
 * Every stylesheet's comments end where they should. A star and a slash in the middle of a comment (as in a name like
 * "sys-star slash ref-star") end it early, and the browser then drops the rule after it without a word.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class StylesheetCommentsTest extends TestCase {

	private static function sheets(): array {
		$root = dirname( __DIR__, 2 );
		$out  = array();
		foreach ( array( '/zorderz', '/zorderz-apps' ) as $dir ) {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . $dir, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				if ( '.css' === substr( $f->getFilename(), -4 ) && false === strpos( $f->getPathname(), '/vendor/' ) ) {
					$out[] = $f->getPathname();
				}
			}
		}
		sort( $out );
		return $out;
	}

	/** @return string what is wrong with it, or '' */
	private static function fault( string $css ): string {
		$rest = (string) preg_replace( '~/\*.*?\*/~s', '', $css );
		if ( false !== strpos( $rest, '*/' ) || false !== strpos( $rest, '/*' ) ) {
			return 'a comment ends early, or never';
		}
		return substr_count( $rest, '{' ) === substr_count( $rest, '}' ) ? '' : 'a brace is missing';
	}

	public function test_no_comment_ends_early(): void {
		$sheets = self::sheets();
		$this->assertGreaterThan( 20, count( $sheets ) );
		$bad = array();
		foreach ( $sheets as $f ) {
			$why = self::fault( (string) file_get_contents( $f ) );
			if ( '' !== $why ) {
				$bad[] = substr( $f, strlen( dirname( __DIR__, 2 ) ) + 1 ) . ': ' . $why;
			}
		}
		$this->assertSame( array(), $bad );
	}

	public function test_the_check_sees_one(): void {
		$this->assertNotSame( '', self::fault( "/* the --sys-*/--ref-* names */\n.a { color: red; }" ) );
		$this->assertNotSame( '', self::fault( '.a { color: red;' ) );
		$this->assertSame( '', self::fault( "/* the --sys and --ref names */\n.a { color: red; }" ) );
	}
}
