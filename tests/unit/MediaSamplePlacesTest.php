<?php
/**
 * The place names Core ships for a photo's coordinate: the largest city of each US state and a few more. A spread with a
 * stated rule, no list of the places one business works in.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/notify-media-stubs.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-media-geocoder.php';

final class MediaSamplePlacesTest extends TestCase {

	/** @return array<int, array<int, string>> */
	private static function rows(): array {
		$rows = array();
		foreach ( file( dirname( __DIR__, 2 ) . '/zorderz/data/sample-places.tsv', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
			$rows[] = explode( "\t", $line );
		}
		return $rows;
	}

	public function test_every_state_has_a_place_and_every_row_its_columns(): void {
		$rows = self::rows();
		$this->assertCount( 51, array_unique( array_column( $rows, 4 ) ), 'fifty states and the capital' );
		foreach ( $rows as $r ) {
			$this->assertCount( 8, $r, $r[0] );
			$this->assertTrue( is_numeric( $r[1] ) && is_numeric( $r[2] ) && $r[2] < -60 && $r[1] > 15, $r[0] . ' lies in the United States' );
			$this->assertMatchesRegularExpression( '/^[A-Z]{2}\|US\|\d{5}$/', $r[4] . '|' . $r[5] . '|' . $r[6], $r[0] );
			$this->assertSame( 'PPLX' === $r[3], '' !== $r[7], $r[0] . ': a part of a city names its city, and nothing else does' );
		}
	}

	public function test_a_point_takes_the_nearest_place_and_far_from_all_of_them_none(): void {
		$at = static function ( float $lat, float $lng ) { return ZDZ_Media_Geocoder::resolve( $lat, $lng )['label'] ?? null; };
		$this->assertSame( 'Omaha, NE 68102', $at( 41.2586, -95.9378 ) );
		$this->assertSame( 'Omaha, NE', $at( 41.36, -95.94 ), 'a ZIP only near the middle' );
		$this->assertSame( 'Brooklyn, New York, NY 11201', $at( 40.6782, -73.9442 ) );
		$this->assertNull( $at( 42.8, -101.0 ) );
	}
}
