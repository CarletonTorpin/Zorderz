<?php
/**
 * Date and time fields on an iPhone. Safari there sizes such a field its own way for as long as it draws it (the padding goes
 * outside the width, whatever the page says), and the field runs out of its sheet. No browser on a computer does that, so
 * nothing but this holds the one rule that prevents it: the front's stylesheet takes the look away from all of them, and no
 * app's stylesheet gives it back.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class DateFieldsTest extends TestCase {

	const KINDS = array( 'date', 'time', 'datetime-local', 'month', 'week' );

	private static function css( string $file ): string {
		return (string) preg_replace( '#/\*.*?\*/#s', '', (string) file_get_contents( $file ) );
	}

	public function test_the_front_takes_the_built_in_look_away_from_every_kind(): void {
		$css = self::css( dirname( __DIR__, 2 ) . '/zorderz/assets/css/app.css' );
		$this->assertSame( 1, preg_match( '/^input:where\(([^)]*)\)\{([^}]*)\}/m', $css, $m ) );
		foreach ( self::KINDS as $kind ) {
			$this->assertStringContainsString( '[type="' . $kind . '"]', $m[1] );
		}
		$this->assertStringContainsString( '-webkit-appearance:none;appearance:none;box-sizing:border-box', $m[2] );
	}

	public function test_no_stylesheet_gives_it_back(): void {
		$root  = dirname( __DIR__, 2 );
		$files = array_merge( glob( $root . '/zorderz/*.css' ), glob( $root . '/zorderz/assets/css/*.css' ), glob( $root . '/zorderz-apps/apps/*/assets/css/*.css' ), glob( $root . '/zorderz-apps/apps/*/assets/*.css' ) );
		$this->assertGreaterThan( 40, count( $files ) );
		foreach ( $files as $file ) {
			preg_match_all( '/([^{}]+)\{([^{}]*)\}/', self::css( $file ), $rules, PREG_SET_ORDER );
			foreach ( $rules as $r ) {
				if ( preg_match( '/type=["\']?(?:date|time|month|week)/', $r[1] ) ) {
					$this->assertDoesNotMatchRegularExpression( '/appearance\s*:(?!\s*none)|box-sizing\s*:\s*content-box/', $r[2], basename( $file ) . ': ' . trim( $r[1] ) );
				}
			}
		}
	}
}
