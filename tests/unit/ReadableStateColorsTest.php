<?php
/**
 * The theme's plain red, green, and amber are for dots, edges, and buttons. As the color of words they are too pale on a light
 * page, and some on a dark one: words take the darker or lighter partner made for reading (--sys-tint-…-fg), which each theme sets.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class ReadableStateColorsTest extends TestCase {

	/** The plain colors, by their names in the theme. */
	private const NAMED = '/(?<![-a-z])color\s*[:=]\s*["\']?\s*var\(\s*--sys-(?:color-)?(?:error|danger|success|warning)\s*[,)]/i';

	/** The same written out, in what a script or a page draws. */
	private const WRITTEN = '/(?<![-a-z])color\s*[:=]\s*["\']?\s*#(?:10B981|059669|D97706|F59E0B|16A34A|EF4444|22C55E|0A0)\b/i';

	/** What an app or the theme ships of these kinds: [ short name => path ], without other people's libraries and the tests. */
	private function files( array $kinds ): array {
		$root = dirname( __DIR__, 2 );
		$out  = array();
		foreach ( array( '/zorderz', '/zorderz-apps/apps' ) as $dir ) {
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . $dir, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
				if ( in_array( $f->getExtension(), $kinds, true ) && ! preg_match( '~/(?:vendor|tests)/~', $f->getPathname() ) ) {
					$out[ substr( $f->getPathname(), strlen( $root ) + 1 ) ] = $f->getPathname();
				}
			}
		}
		return $out;
	}

	private function lines_with( string $rule, array $kinds ): array {
		$found = array();
		foreach ( $this->files( $kinds ) as $name => $path ) {
			foreach ( file( $path ) as $n => $line ) {
				if ( preg_match( $rule, $line ) ) {
					$found[] = $name . ':' . ( $n + 1 );
				}
			}
		}
		return $found;
	}

	public function test_it_sees_what_it_looks_for(): void {
		$this->assertGreaterThan( 60, count( $this->files( array( 'css' ) ) ) );
		foreach ( array( 'color: var(--sys-error, #DC2626);', '<p style="color:var(--sys-color-error)">', '.a{color:var(--sys-success)}' ) as $s ) {
			$this->assertSame( 1, preg_match( self::NAMED, $s ), $s );
		}
		$this->assertSame( 1, preg_match( self::WRITTEN, "el.style.color = '#10b981'" ) );
		foreach ( array( 'border-color: var(--sys-error);', 'color: var(--sys-tint-error-fg, #991B1B);', 'background-color:#10B981' ) as $s ) {
			$this->assertSame( 0, preg_match( self::NAMED, $s ) + preg_match( self::WRITTEN, $s ), $s );
		}
	}

	public function test_words_never_take_the_plain_state_colors(): void {
		$this->assertSame( array(), $this->lines_with( self::NAMED, array( 'css', 'js', 'php' ) ) );
	}

	public function test_nor_the_same_written_out_in_a_script_or_a_page(): void {
		$this->assertSame( array(), $this->lines_with( self::WRITTEN, array( 'js', 'php' ) ) );
	}
}
