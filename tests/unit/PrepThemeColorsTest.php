<?php
/**
 * Every named color, size, or space that Prep's screens ask for is one the theme (or Prep itself) gives. A name nobody
 * defines always shows its fallback, in every theme, and nobody sees why the color does not follow.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class PrepThemeColorsTest extends TestCase {

	/** What the files of a folder say, by path. */
	private static function files( string $dir ): array {
		$out = array();
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . $dir, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
			if ( in_array( $f->getExtension(), array( 'css', 'js', 'php' ), true ) && ! preg_match( '~/(?:vendor|tests)/~', $f->getPathname() ) ) {
				$out[ $f->getPathname() ] = (string) file_get_contents( $f->getPathname() );
			}
		}
		return $out;
	}

	public function test_no_name_is_asked_for_that_nothing_defines(): void {
		$prep  = self::files( '/zorderz-apps/apps/prep' );
		$given = array();
		foreach ( array_merge( self::files( '/zorderz' ), $prep ) as $src ) {
			preg_match_all( '/(--[a-z][\w-]*)[\'"]?\s*:|setProperty\(\s*[\'"](--[\w-]+)/', $src, $m );
			$given += array_flip( array_merge( $m[1], $m[2] ) );
		}
		$this->assertArrayHasKey( '--sys-surface', $given );
		$asked = 0;
		$bad   = array();
		foreach ( $prep as $path => $src ) {
			preg_match_all( '/var\(\s*(--[\w-]+)/', $src, $m );
			$asked += count( $m[1] );
			foreach ( array_diff( array_unique( $m[1] ), array_keys( $given ) ) as $name ) {
				$bad[] = basename( $path ) . ': ' . $name;
			}
		}
		$this->assertGreaterThan( 100, $asked );
		$this->assertSame( array(), $bad );
	}
}
