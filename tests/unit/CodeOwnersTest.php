<?php
/**
 * The files a reviewer is told to guard (docs/SECURITY-REVIEW.md, "Crown-jewel files") each have a line of their own in
 * .github/CODEOWNERS, and no line there names a file that is gone.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class CodeOwnersTest extends TestCase {

	/** @return string[] every tracked place a pattern names, as paths from the repository's root */
	private function named( string $pattern ): array {
		$root = dirname( __DIR__, 2 );
		$hits = glob( $root . '/' . rtrim( $pattern, '/' ) ) ?: array();
		return array_map( static function ( $p ) use ( $root ) { return substr( $p, strlen( $root ) + 1 ); }, $hits );
	}

	private function patterns(): array {
		$out = array();
		foreach ( file( dirname( __DIR__, 2 ) . '/.github/CODEOWNERS', FILE_IGNORE_NEW_LINES ) as $line ) {
			if ( preg_match( '/^([^#\s]\S*)\s+(@\S+)$/', trim( $line ), $m ) && '*' !== $m[1] ) {
				$out[ $m[1] ] = $m[2];
			}
		}
		return $out;
	}

	public function test_every_line_names_something_that_is_there(): void {
		$this->assertGreaterThan( 50, count( $this->patterns() ) );
		foreach ( array_keys( $this->patterns() ) as $p ) {
			$this->assertNotEmpty( $this->named( $p ), "$p is in CODEOWNERS and not in the repository" );
		}
	}

	public function test_every_guarded_file_has_a_line_of_its_own(): void {
		$doc = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/SECURITY-REVIEW.md' );
		$doc = substr( $doc, (int) strpos( $doc, '## Crown-jewel files' ) );
		$doc = substr( $doc, 0, (int) strpos( $doc, "\n## ", 5 ) );
		$own = array();
		foreach ( array_keys( $this->patterns() ) as $p ) {
			foreach ( $this->named( $p ) as $f ) {
				$own[ $f ] = true;
			}
		}
		$covered = static function ( string $f ) use ( $own ): bool {
			for ( $d = $f; '.' !== $d && '' !== $d; $d = dirname( $d ) ) {
				if ( isset( $own[ $d ] ) ) {
					return true;
				}
			}
			return false;
		};
		$seen = 0;
		preg_match_all( '/^\| (`[^|]+) \|/m', $doc, $rows );
		foreach ( $rows[1] as $cell ) {
			preg_match_all( '/`([^`]+\.(?:php|js|py|sh))`/', $cell, $names );
			foreach ( $names[1] as $n ) {
				$found = array();
				foreach ( array( '', 'zorderz/', 'zorderz/inc/', 'hub/zorderz_hub/', 'zorderz-apps/apps/*/includes/', 'zorderz-apps/apps/*/inc/' ) as $dir ) {
					$found = array_merge( $found, $this->named( $dir . $n ) );
				}
				$this->assertNotEmpty( $found, "$n is guarded in the guide and not in the repository" );
				foreach ( $found as $f ) {
					$seen++;
					$this->assertTrue( $covered( $f ), "$f is guarded in docs/SECURITY-REVIEW.md: give it a line in .github/CODEOWNERS" );
				}
			}
		}
		$this->assertGreaterThan( 25, $seen );
	}
}
