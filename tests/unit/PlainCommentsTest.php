<?php
/**
 * Comments carry no version stamps: what each release changed is in the CHANGELOG.
 *
 * Read here: every PHP, JS, and CSS file that ships (vendor files left out).
 */

use PHPUnit\Framework\TestCase;

final class PlainCommentsTest extends TestCase {

	/** A version stamp in a comment. */
	private const STAMPS = array(
		'/^[\s\/*#<!\-─═]*v\d+\.\d+(?:\.\d+)?\b\s*(?:\([^)]*\))?\s*[:—–\-]/u',
		'/\((?:(?:added|new|since|as of)\s+(?:in\s+)?)?v\d+\.\d+\.\d+\)/i',
	);

	/** @return array<string,array<int,string>> file => [ line number => the comment on it ] */
	private static function comments(): array {
		$root = dirname( __DIR__, 2 );
		$out  = array();
		foreach ( array( 'zorderz', 'zorderz-apps' ) as $dir ) {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( "$root/$dir", FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				$p = str_replace( '\\', '/', $f->getPathname() );
				if ( ! preg_match( '/\.(php|js|css)$/', $p, $m ) || preg_match( '#/(?:vendor|tests|bundled|node_modules)/|\.min\.#', $p ) ) {
					continue;
				}
				$s = (string) file_get_contents( $p );
				$c = 'php' === $m[1] ? self::of_php( $s ) : self::of_blocks( $s );
				if ( $c ) {
					$out[ substr( $p, strlen( $root ) + 1 ) ] = $c;
				}
			}
		}
		return $out;
	}

	private static function of_php( string $s ): array {
		$out = array();
		foreach ( token_get_all( $s ) as $t ) {
			if ( is_array( $t ) && in_array( $t[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
				foreach ( explode( "\n", $t[1] ) as $i => $l ) {
					$out[ $t[2] + $i ] = $l;
				}
			}
		}
		return $out;
	}

	/** Lines that begin as a comment or stand inside a block comment (good enough for scripts and style sheets). */
	private static function of_blocks( string $s ): array {
		$out = array();
		$in  = false;
		foreach ( explode( "\n", $s ) as $i => $l ) {
			$t = ltrim( $l );
			if ( $in || 0 === strpos( $t, '//' ) || 0 === strpos( $t, '/*' ) ) {
				$out[ $i + 1 ] = $l;
			}
			if ( ! $in && 0 === strpos( $t, '/*' ) && false === strpos( $t, '*/' ) ) {
				$in = true;
			} elseif ( $in && false !== strpos( $t, '*/' ) ) {
				$in = false;
			}
		}
		return $out;
	}

	public function test_no_comment_carries_a_version_stamp(): void {
		$files = self::comments();
		$this->assertGreaterThan( 400, count( $files ), 'the shipped files were found' );
		$bad = array();
		foreach ( $files as $file => $lines ) {
			foreach ( $lines as $n => $l ) {
				if ( preg_match( '/^\W*(?:Version|Requires|Tested up to|Stable tag)\b/i', $l ) ) {
					continue; // a file header's own fields
				}
				foreach ( self::STAMPS as $rx ) {
					if ( preg_match( $rx, $l ) ) {
						$bad[] = "$file:$n " . trim( $l );
					}
				}
			}
		}
		$this->assertSame( array(), $bad );
	}
}
