<?php
/**
 * A tax stays on its line when a document of the billing system is changed here (ZEST_Line_Taxes): which line each line of a
 * change was, what is said when nobody can tell, and a few thousand made-up documents.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-freshbooks.php';

final class EstimateLineTaxesTest extends TestCase {

	/** A line in the billing system's shape: name, words, quantity, price, percent of its tax. */
	private static function line( string $name, string $words = '', string $qty = '1', string $price = '100.00', string $tax = '' ): array {
		return array( 'type' => 0, 'name' => $name, 'description' => $words, 'qty' => $qty, 'unit_cost' => array( 'amount' => $price, 'code' => 'USD' ) )
			+ ( '' !== $tax ? array( 'taxName1' => 'VAT', 'taxAmount1' => $tax, 'taxNumber1' => 'XX-1' ) : array() );
	}

	/** The same line as a change brings it: nothing of its tax. */
	private static function bare( array $l ): array {
		unset( $l['taxName1'], $l['taxAmount1'], $l['taxNumber1'] );
		return $l;
	}

	private static function taxes( array $lines ): array {
		return array_map( static function ( $l ) { return (string) ( $l['taxAmount1'] ?? '' ); }, array_values( $lines ) );
	}

	public static function changes(): array {
		$a   = self::line( 'Sign panel', 'front', '1', '100.00', '20' );
		$b   = self::line( 'Sign panel', 'rear' );
		$c   = self::line( 'Delivery', '', '1', '25.00' );
		$one = self::line( 'Sign panel', '', '1', '100.00' );
		$two = self::line( 'Sign panel', '', '2', '150.00', '20' );
		return array(
			// the document, the lines of the change, the tax each has after it, what is said
			'nothing changed'                          => array( array( $a, $b, $c ), array( $a, $b, $c ), array( '20', '', '' ), '' ),
			'in another order'                         => array( array( $a, $b, $c ), array( $c, $b, $a ), array( '', '', '20' ), '' ),
			'the first of two of one name taken off'   => array( array( $a, $b, $c ), array( $b, $c ), array( '', '' ), '' ),
			'the other one taken off'                  => array( array( $a, $b, $c ), array( $a, $c ), array( '20', '' ), '' ),
			'told apart by their prices'               => array( array( $one, $two, $c ), array( $two, $c ), array( '20', '' ), '' ),
			'one gone, the other reworded'             => array( array( $a, $b, $c ), array( array( 'description' => 'rear, right' ) + $b, $c ), array( '', '' ), 'gone' ),
			'one line, another price and quantity'     => array( array( $a, $c ), array( array( 'qty' => '2.5', 'unit_cost' => array( 'amount' => '80.00', 'code' => 'USD' ) ) + $a, $c ), array( '20', '' ), '' ),
			'one line reworded'                        => array( array( $a, $c ), array( array( 'name' => 'Sign panel, large' ) + $a, $c ), array( '20', '' ), 'check' ),
			'one more line'                            => array( array( $a, $c ), array( $a, $c, self::line( 'Shelf' ) ), array( '20', '', '' ), 'check' ),
			'both of one name reworded'                => array( array( $a, $b ), array( array( 'description' => 'front, left' ) + $a, array( 'description' => 'rear, right' ) + $b ), array( '20', '' ), 'unsure' ),
			'no tax anywhere'                          => array( array( $b, $c ), array( self::line( 'Shelf' ), $c ), array( '', '' ), '' ),
			'capitals, spaces, and entities'           => array( array( array( 'name' => 'Tom &amp; Son  frame' ) + $a, $b ), array( $b, array( 'name' => 'tom & son frame' ) + $a ), array( '', '20' ), '' ),
			'the lines without a name'                 => array( array( self::line( '', 'As agreed', '1', '50.00', '20' ), self::line( '', '', '1', '60.00' ), $c ), array( self::line( '', 'As agreed', '1', '50.00' ), self::line( '', '', '1', '60.00' ), $c ), array( '20', '', '' ), '' ),
		);
	}

	/** @dataProvider changes */
	public function test_each_line_keeps_its_own( array $there, array $lines, array $want, string $says ): void {
		list( $got, $how ) = ZEST_Line_Taxes::carry( array_map( array( __CLASS__, 'bare' ), $lines ), $there );
		$this->assertSame( array( $want, $says ), array( self::taxes( $got ), ZEST_Line_Taxes::after( $how, $there, $got ) ) );
		$this->assertSame( count( array_filter( $want, 'strlen' ) ), count( array_filter( array_column( $got, 'taxNumber1' ) ) ), 'with its number' );
		foreach ( $got as $k => $l ) {
			$this->assertEquals( self::bare( $lines[ $k ] ), self::bare( $l ), 'and nothing else of it is touched' );
		}
	}

	public function test_lines_that_bring_their_own_are_left_as_they_come(): void {
		$there             = array( self::line( 'Lamp', '', '1', '100.00', '20' ), self::line( 'Shelf' ) );
		$came              = array( array( 'taxName1' => 'VAT', 'taxAmount1' => '7' ) + self::bare( $there[0] ), self::bare( $there[1] ), self::line( 'Bookshelf' ) );
		list( $got, $how ) = ZEST_Line_Taxes::carry( $came, $there, true );
		$this->assertSame( array( array( '7', '', '' ), '' ), array( self::taxes( $got ), $how ) );
		$this->assertArrayNotHasKey( 'taxNumber1', $got[0], 'the number of another tax is not put on it' );
		$came[0]['taxAmount1'] = '20';
		$this->assertSame( 'XX-1', ZEST_Line_Taxes::carry( $came, $there, true )[0][0]['taxNumber1'], 'the number of the very same one is' );
		$this->assertSame( array( 'new', '' ), array( ZEST_Line_Taxes::added( $came, array( 2 ) ), ZEST_Line_Taxes::added( array( $came[1], $came[2] ), array( 1 ) ) ), 'a new line without one is said where the others have one' );
	}

	public function test_a_line_that_was_one_there_has_that_ones_tax_and_no_other(): void {
		$there = array( self::line( 'Lamp', '', '1', '100.00', '20' ), self::line( 'Shelf' ), self::line( 'Sign', 'to be measured', '1', '0.00' ) );
		$ours  = array( array( 'taxAmount1' => '5' ) + $there[0], array( 'taxName1' => 'VAT', 'taxAmount1' => '20' ) + $there[1], self::line( 'Sign', 'to be measured', '1', '50.00', '20' ), self::line( 'Hook', '', '1', '5.00', '20' ) );   // as this app's copy has them
		list( $got, , $new, $none ) = ZEST_Line_Taxes::carry( $ours, $there );
		$this->assertSame( array( '20', '', '20', '20' ), self::taxes( $got ), 'one that was taken off there stays off; a new one, and one with its first price, keep what they bring' );
		$this->assertSame( array( array( 3 ), array( 3, 2 ) ), array( $new, $none ) );
		list( , , $new, $none ) = ZEST_Line_Taxes::carry( array( self::bare( array( 'name' => 'Lamp, large' ) + $there[0] ), $there[1], $there[2] ), $there );
		$this->assertSame( array( array( 0 ), array() ), array( $new, $none ), 'a reworded line is not a new one' );
	}

	public function test_something_is_said_for_each_answer(): void {
		foreach ( array( 'check', 'unsure', 'gone', 'none' ) as $how ) {
			$this->assertStringContainsString( '#1001', ZEST_Line_Taxes::said( $how, '1001' ), $how );
		}
		$this->assertSame( '', ZEST_Line_Taxes::said( '', '1001' ) );
	}

	public function test_a_set_number_is_not_a_word_of_the_line(): void {
		$there = array( self::line( 'Sign panel', 'front (Set 1)', '1', '100.00', '20' ), self::line( 'Sign panel', 'rear (Set 2)' ) );
		$lines = array( self::line( 'Sign panel', 'rear' ), self::line( 'Sign panel', 'front' ) );
		$had   = $GLOBALS['zdz_test_options'] ?? array();
		try {
			foreach ( array( 'team_only' => array( array( '', '20' ), '' ), 'keep' => array( array( '20', '' ), 'unsure' ) ) as $on => $want ) {
				$GLOBALS['zdz_test_options'][ ZEST_Sizes::OPT ] = $on;
				list( $got, $how ) = ZEST_Line_Taxes::carry( $lines, $there );
				$this->assertSame( $want, array( self::taxes( $got ), $how ), 'team_only' === $on ? 'this app numbers lines of one name' : 'it does not: the words are somebody\'s' );
			}
		} finally {
			$GLOBALS['zdz_test_options'] = $had;
		}
	}

	/**
	 * Made-up documents, each changed in up to three ways. A document that is as it was is exact and says nothing. A tax is on
	 * the wrong line, or lost, without a word only between lines of one name, where one took another's place: nobody can see
	 * that from the lines alone. And that is rare.
	 */
	public function test_a_few_thousand_made_up_documents(): void {
		mt_srand( 20260 );
		$any  = static function ( array $a ) { return $a[ mt_rand( 0, count( $a ) - 1 ) ]; };
		$made = static function () use ( $any ): array {
			return self::line( $any( array( 'Sign panel', 'Sign panel', 'Widget', 'Shelf', 'Delivery', '', 'Lamp', 'Bookshelf', 'Panel' ) ), $any( array( '', '', 'front', 'rear', 'left side' ) ), $any( array( '1', '1', '2', '2.5', '0.5', '3' ) ), $any( array( '100.00', '100.00', '150.00', '33.33', '75.50', '0.00' ) ), $any( array( '', '', '20', '20', '7' ) ) );
		};
		$said  = 0;
		$quiet = 0;
		$right = 0;
		for ( $n = 0; $n < 4000; $n++ ) {
			$there = array();
			for ( $i = mt_rand( 1, 6 ); $i > 0; $i-- ) {
				$there[] = $made();
			}
			$now = array();   // each line with the place it had; -1: it is new
			foreach ( $there as $k => $l ) {
				$now[] = array( self::bare( $l ), $k );
			}
			$did = array();
			for ( $o = mt_rand( 0, 3 ); $o > 0 && $now; $o-- ) {
				$i     = mt_rand( 0, count( $now ) - 1 );
				$what  = $any( array( 'qty', 'price', 'words', 'name', 'remove', 'add', 'move' ) );
				$did[] = $what;
				if ( 'qty' === $what ) {
					$now[ $i ][0]['qty'] = $any( array( '4', '1', '2.5' ) );
				} elseif ( 'price' === $what ) {
					$now[ $i ][0]['unit_cost']['amount'] = $any( array( '110.00', '100.00', '80.00' ) );
				} elseif ( 'words' === $what ) {
					$now[ $i ][0]['description'] = $any( array( 'front, right', 'rear', 'new words' ) );
				} elseif ( 'name' === $what ) {
					$now[ $i ][0]['name'] = $any( array( 'Sign panel, large', 'Widget', 'Stand' ) );
				} elseif ( 'remove' === $what ) {
					array_splice( $now, $i, 1 );
				} elseif ( 'add' === $what ) {
					array_splice( $now, $i, 0, array( array( self::bare( $made() ), -1 ) ) );
				} else {
					$x         = $now[0];
					$now[0]    = $now[ $i ];
					$now[ $i ] = $x;
				}
			}
			$sent              = array_column( $now, 0 );
			list( $got, $how ) = ZEST_Line_Taxes::carry( $sent, $there );
			$wrong             = array();
			$this->assertCount( count( $sent ), $got );
			foreach ( $got as $k => $l ) {
				$want = $now[ $k ][1] < 0 ? '' : (string) ( $there[ $now[ $k ][1] ]['taxAmount1'] ?? '' );
				if ( 0.0 !== (float) $l['unit_cost']['amount'] && $want !== (string) ( $l['taxAmount1'] ?? '' ) ) {
					$wrong[] = $k;
				}
				$this->assertEquals( $sent[ $k ], self::bare( $l ), 'nothing else of a line is touched' );
			}
			$twins = count( array_unique( array_map( 'wp_json_encode', array_map( array( __CLASS__, 'bare' ), $there ) ) ) ) < count( $there );   // two lines that say the very same
			if ( ! $did || ( ! $twins && ! array_diff( $did, array( 'move' ) ) ) ) {
				$this->assertSame( array( array(), '' ), array( $wrong, $how ), 'as it was: exact, and nothing is said' );
			}
			foreach ( '' === $how ? $wrong : array() as $k ) {
				$name   = $sent[ $k ]['name'];
				$others = array_filter( $there, static function ( $l, $i ) use ( $name, $now, $k ) { return $i !== $now[ $k ][1] && $l['name'] === $name; }, ARRAY_FILTER_USE_BOTH );
				$this->assertNotEmpty( $others, (string) wp_json_encode( array( $did, $there, $sent, self::taxes( $got ) ) ) );
			}
			$quiet += $wrong && '' === $how ? 1 : 0;
			$said  += '' !== $how ? 1 : 0;
			$right += $wrong ? 0 : 1;
		}
		$this->assertLessThan( 12, $quiet, 'hardly ever wrong without a word' );
		$this->assertGreaterThan( 3800, $right, 'most are exact, whatever was done to them' );
		$this->assertLessThan( 1500, $said, 'and nobody is asked to look each time' );
	}
}
