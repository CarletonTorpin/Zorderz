<?php
/**
 * Which line is which in two copies of one estimate (ZEST_Same_Lines): what goes with a line follows that line, or nobody.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-sizes.php';

final class EstimateSameLinesTest extends TestCase {

	/** A line of this app's: "Frame|white|2|80", and its size. */
	private static function ours( string $l, string $size = '' ): array {
		list( $name, $words, $qty, $price ) = explode( '|', $l );
		return array( 'description' => $name, 'sub_description' => $words, 'quantity' => (float) $qty, 'unit_price' => (float) $price ) + ( '' !== $size ? array( 'dimensions' => $size ) : array() );
	}

	/** The same as the billing system has it. */
	private static function there( string $l ): array {
		list( $name, $words, $qty, $price ) = explode( '|', $l );
		return array( 'name' => $name, 'description' => $words, 'qty' => $qty, 'unit_cost' => array( 'amount' => $price ) );
	}

	public static function copies(): array {
		return array(
			'the same lines'                             => array( array( 'Sign|red|1|100', 'Hook||2|5' ), array( 'Sign|red|1|100', 'Hook||2|5' ), array( 0 => 0, 1 => 1 ) ),
			'a line of the house above and between'      => array( array( 'Sign|red|1|100', 'Hook||2|5' ), array( 'Valid 30 days||1|0', 'Sign|red|1|100', 'Delivery||1|45', 'Hook||2|5' ), array( 0 => 1, 1 => 3 ) ),
			'in another order'                           => array( array( 'Sign|red|1|100', 'Hook||2|5', 'Lamp||1|50' ), array( 'Lamp||1|50', 'Sign|red|1|100', 'Hook||2|5' ), array( 0 => 1, 1 => 2, 2 => 0 ) ),
			'one of one name, all of it another'         => array( array( 'Sign|blue|3|90' ), array( 'Hook||2|5', 'Sign|red|1|100' ), array( 0 => 1 ) ),
			'told apart by their words'                  => array( array( 'Sign|blue|1|100' ), array( 'Sign|red|1|100', 'Sign|blue|1|100' ), array( 0 => 1 ) ),
			'told apart by their prices'                 => array( array( 'Sign|red|1|90' ), array( 'Sign|red|1|100', 'Sign|red|1|90' ), array( 0 => 1 ) ),
			'two that read alike, and one is gone'       => array( array( 'Sign|red|1|100' ), array( 'Sign|red|1|100', 'Sign|red|1|100' ), array() ),
			'one more of each: they are where they were' => array( array( 'Sign|red|2|100', 'Sign|red|3|100' ), array( 'Sign|red|1|100', 'Sign|red|2|100' ), array( 0 => 0, 1 => 1 ) ),
			'of one name, changed places'                => array( array( 'Sign|blue|1|90', 'Sign|red|1|100' ), array( 'Sign|red|1|100', 'Sign|blue|1|90' ), array( 0 => 1, 1 => 0 ) ),
			'reworded in its place'                      => array( array( 'Sign|red|1|100', 'Rail||2|5' ), array( 'Sign|red|1|100', 'Hook||2|5' ), array( 0 => 0, 1 => 1 ) ),
			'another name, beside a line that came'      => array( array( 'Sign|red|1|100', 'Rail|oak|2|5' ), array( 'Valid 30 days||1|0', 'Hook|oak|2|5', 'Sign|red|1|100' ), array( 0 => 2, 1 => 1 ) ),
			'two that could have got another name'       => array( array( 'Sign|red|1|100', 'Rail||2|5', 'Bar||2|5' ), array( 'Hook||2|5', 'Sign|red|1|100' ), array( 0 => 1 ) ),
			'one off, one on, at another price'          => array( array( 'Sign|red|1|100', 'Rail||2|5', 'Lamp||1|50' ), array( 'Hook||2|7', 'Sign|red|1|100' ), array( 0 => 1 ) ),
			'lines without a price are not taken for each other' => array( array( 'Sign|red|1|100', 'Upstairs||1|0' ), array( 'Valid 30 days||1|0', 'Delivery||1|45', 'Sign|red|1|100' ), array( 0 => 2 ) ),
			'spaces, capitals, and entities'             => array( array( 'Tom & Son  sign|Red|1|100' ), array( 'Hook||2|5', 'tom &amp; son sign|red|1.00|100.00' ), array( 0 => 1 ) ),
			'none'                                       => array( array(), array( 'Sign|red|1|100' ), array() ),
		);
	}

	/** @dataProvider copies */
	public function test_each_line_finds_itself( array $a, array $b, array $want ): void {
		$ours  = array_map( static function ( $l ) { return self::ours( $l ); }, $a );
		$there = array_map( array( __CLASS__, 'there' ), $b );
		$this->assertSame( $want, ZEST_Same_Lines::pairs( $ours, $there ) );
		$back = array_flip( $want );
		ksort( $back );
		$this->assertSame( $back, ZEST_Same_Lines::pairs( $there, $ours ), 'and the other way round' );
	}

	public function test_two_that_nobody_can_tell_apart_are_as_good_as_one_when_they_carry_the_same(): void {
		$one  = array( self::ours( 'Sign|red|1|100' ) );
		$size = array( 'ZEST_Sizes', 'of_team' );
		$this->assertSame( array( 0 => 0 ), ZEST_Same_Lines::pairs( $one, array( self::ours( 'Sign|red|1|100', '20 x 30' ), self::ours( 'Sign|red|1|100', '20 x 30' ) ), $size ) );
		$this->assertSame( array(), ZEST_Same_Lines::pairs( $one, array( self::ours( 'Sign|red|1|100', '20 x 30' ), self::ours( 'Sign|red|1|100', '21 x 30' ) ), $size ) );
	}

	/** Made-up estimates with lines of the house between: a line that nobody changed is always found, or, among twins, nobody's; never another one. */
	public function test_a_few_thousand_made_up_estimates(): void {
		mt_srand( 4107 );
		$any = static function ( array $a ) { return $a[ mt_rand( 0, count( $a ) - 1 ) ]; };
		for ( $n = 0; $n < 3000; $n++ ) {
			$a = array();
			for ( $i = mt_rand( 1, 6 ); $i > 0; $i-- ) {
				$a[] = $any( array( 'Sign', 'Sign', 'Hook', 'Lamp', 'Door' ) ) . '|' . $any( array( 'red', 'blue', '' ) ) . '|' . $any( array( '1', '2.5' ) ) . '|' . $any( array( '100', '90', '33.33' ) );
			}
			$b = $a;
			foreach ( array( 'Valid 30 days||1|0', 'Delivery||1|45' ) as $house ) {
				if ( mt_rand( 0, 1 ) ) {
					array_splice( $b, mt_rand( 0, count( $b ) ), 0, array( $house ) );
				}
			}
			$pairs = ZEST_Same_Lines::pairs( array_map( static function ( $l ) { return self::ours( $l ); }, $a ), array_map( array( __CLASS__, 'there' ), $b ) );
			$this->assertSame( array_keys( $a ), array_keys( $pairs ), implode( ', ', $b ) );
			$this->assertSame( $a, array_map( static function ( $k ) use ( $b ) { return $b[ $k ]; }, array_values( $pairs ) ) );
			$this->assertSame( array_values( $pairs ), array_values( array_unique( $pairs ) ), 'each is used once' );
		}
	}
}
