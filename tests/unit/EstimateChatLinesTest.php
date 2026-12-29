<?php
/**
 * An estimate's lines as the Ai writes them (ZEST_Chat_Lines): each price and quantity is read once, in the business's own way of
 * writing numbers, or asked about; other names of a field; what is left out; the house's rounding, which leaves a standing line alone.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/desk-pages-stubs.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-doc-conventions.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-item-engine.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-catalog.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-chat-lines.php';

final class EstimateChatLinesTest extends TestCase {

	protected function setUp(): void {
		zdz_test_deskpg_reset();
		$this->business( 'US', 'USD', '1,234.56' );
		$this->price_list( array() );
	}

	/** The items of the price list, as if they were read already. */
	private function price_list( array $items ): void {
		ZDZ_Item_Engine::flush();
		$cache = new ReflectionProperty( 'ZDZ_Item_Engine', 'items_cache' );
		$cache->setAccessible( true );
		$cache->setValue( null, $items );
	}

	protected function tearDown(): void {
		ZDZ_Item_Engine::flush();
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_transients'], $GLOBALS['zdz_test_filters'] );
		ZDZ_Doc_Conventions::flush();
		zdz_test_deskpg_forget();
	}

	private function business( string $country, string $currency, string $format, array $rounding = array() ): void {
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array(
			'contact' => array( 'address' => array( 'country' => $country ) ),
			'locale'  => array( 'currency' => $currency, 'number_format' => $format, 'currency_sign' => '' ),
		);
		$GLOBALS['zdz_test_options']['zdz_document_conventions'] = $rounding ? array( 'rounding' => array( 'price' => $rounding ) ) : array();
		ZDZ_Business_Profile::flush();
		ZDZ_Doc_Conventions::flush();
	}

	/** The lines, or the question. */
	private static function read( array $lines, ?array $was = null ) {
		$r = ZEST_Chat_Lines::read( $lines, $was );
		return '' !== $r['ask'] ? $r['ask'] : $r['items'];
	}

	public function test_a_price_is_read_one_way_or_not_at_all(): void {
		$in = array(
			'US 1,234.56' => array(
				'$1,250.00' => 1250.0, '1,250' => 1250.0, '1250.5' => 1250.5, '-$50.00' => -50.0, '$-50.00' => -50.0, "\u{2212}$50" => -50.0, '($50.00)' => -50.0, '.50' => 0.5, '$ 12.50 each' => 12.5,
				'1,250.00 USD' => 1250.0, 'USD 1,250.00' => 1250.0, '1250 dollars' => 1250.0, '$40/hour' => 40.0, '40 per hour' => 40.0, '+50' => 50.0,
				'12,50' => null, '1.250' => null, '1.250,50' => null, 'call' => null, 'a few' => null, '' => null, '10%' => null, '40 per dozen' => null, '1,2500' => null, '1e3' => null, '50-60' => null, "\u{20AC}50" => null, '--5' => null, '100 200' => null,
			),
			'DE 1.234,56' => array( '1.250,50' => 1250.5, "1.250,50 \u{20AC}" => 1250.5, "-\u{20AC}50,00" => -50.0, '12,50' => 12.5, '1.250' => 1250.0, '1250.5' => 1250.5, '1,250.00' => null, '1,250' => null, '12,5 EUR' => 12.5 ),
			'FR 1 234,56' => array( "1\u{00A0}250,50" => 1250.5, '1 250,50 euros' => 1250.5, '1,250.50' => null ),
			"CH 1'234.56" => array( "1'250.50" => 1250.5, "CHF 1\u{2019}250.50" => 1250.5, '1.250,50' => null ),
			'JP 1,234.56' => array( "\u{00A5}1,250" => 1250.0, '1250.50' => null ),
		);
		$money = array( 'US' => 'USD', 'DE' => 'EUR', 'FR' => 'EUR', 'CH' => 'CHF', 'JP' => 'JPY' );
		foreach ( $in as $where => $cases ) {
			$this->business( substr( $where, 0, 2 ), $money[ substr( $where, 0, 2 ) ], substr( $where, 3 ) );
			foreach ( $cases as $text => $want ) {
				$this->assertSame( $want, ZEST_Chat_Lines::price( (string) $text ), $where . ': ' . $text );
			}
		}
		$this->business( 'US', 'USD', '1,234.56' );
		foreach ( array( array( 355.2, 355.2 ), array( 1250, 1250.0 ), array( INF, null ), array( NAN, null ), array( true, null ), array( null, null ), array( array( 5 ), null ), array( str_repeat( '1', 80 ), null ), array( "5\xff", null ) ) as list( $v, $want ) ) {
			$this->assertSame( $want, ZEST_Chat_Lines::price( $v ) );
		}
	}

	public function test_a_quantity_too(): void {
		foreach ( array( '2 1/2' => 2.5, '1/2' => 0.5, '2-1/2' => 2.5, '2 and 1/2' => 2.5, "\u{00BD}" => 0.5, "2\u{00BD}" => 2.5, '2.5' => 2.5, '.5' => 0.5, '1,000' => 1000.0, '2.5 pcs' => 2.5, 'x3' => 3.0, "3 \u{00D7}" => 3.0, 'qty: 4' => 4.0, 'three' => 3.0,
			'2 lamps' => 2.0, 'two lamps' => 2.0, '4 sq ft' => 4.0, '1.25 hrs' => 1.25, '-1' => -1.0,
			"3 m\u{00B2}" => 3.0, "3m\u{00B2}" => 3.0, '2.5 h' => 2.5, '2 hr.' => 2.0, '1 set' => 1.0, '3 sets' => 3.0, "12 St\u{00FC}ck" => 12.0, '12 STK.' => 12.0, '1.5 Std.' => 1.5, '10 lfm' => 10.0, '4 rolls' => 4.0, "\u{215C}" => 0.375, "1 \u{215B}" => 1.125,
			'a set' => null, 'set' => null, '2 Paar' => null, '2 pairs' => null, '3 sets of 4' => null, '3 m x 2' => null,
			'a few' => null, '2,5' => null, '3/2' => null, '1/0' => null, '2 dozen' => null, '3 boxes' => null, '' => null, '12-14' => null, '10000000000' => null ) as $text => $want ) {
			$this->assertSame( $want, ZEST_Chat_Lines::quantity( (string) $text, 'Table lamp' ), (string) $text );
		}
		$this->assertNull( ZEST_Chat_Lines::quantity( '3 shelves', 'Oak board' ) );
		$this->price_list( array( 'oak' => array( 'id' => 'oak', 'type' => 'product', 'subtype' => '', 'display_name' => 'Oak board', 'aliases' => array(), 'negative_aliases' => array(), 'unit_noun_singular' => 'shelf', 'unit_noun_plural' => 'Shelves', 'match_priority' => 50, 'active' => true ) ) );
		$this->assertSame( array( 3.0, 1.0, null ), array( ZEST_Chat_Lines::quantity( '3 shelves', 'Oak board' ), ZEST_Chat_Lines::quantity( 'one shelf', 'Oak board' ), ZEST_Chat_Lines::quantity( '3 shelves', 'Table lamp' ) ), 'the word that the price list counts it in' );
		$this->business( 'DE', 'EUR', '1.234,56' );
		foreach ( array( '2,5' => 2.5, '2.5' => 2.5, '1000' => 1000.0, '1.000' => null, '1,000' => null, '2,5 Std.' => 2.5, "3,5 m\u{00B2}" => 3.5, "12 St\u{00FC}ck" => 12.0, "1.000 St\u{00FC}ck" => null ) as $text => $want ) {
			$this->assertSame( $want, ZEST_Chat_Lines::quantity( (string) $text ), 'with a decimal comma: ' . $text );
		}
	}

	public function test_other_names_of_a_field(): void {
		$want = array( array( 'description' => 'Bookshelf', 'sub_description' => 'oak', 'unit_price' => 1250.0, 'quantity' => 2 ) );
		foreach ( array(
			array( 'description' => 'Bookshelf', 'sub_description' => 'oak', 'unit_price' => '$1,250.00', 'quantity' => '2' ),
			array( 'name' => 'Bookshelf', 'description' => 'oak', 'price' => 1250, 'qty' => 2 ),
			array( 'item' => 'Bookshelf', 'description' => 'oak', 'unitPrice' => 1250.0, 'Quantity' => 2 ),
			array( 'Title' => 'Bookshelf', 'sub_description' => 'oak', 'unit_cost' => array( 'amount' => '1250.00', 'code' => 'USD' ), 'pcs' => 2, 'units' => 'each' ),
			array( 'item' => 1, 'description' => 'Bookshelf', 'sub_description' => 'oak', 'rate' => 1250, 'cost' => 700, 'quantity' => 2, 'total' => 2500 ),
			array( 'description' => 'Bookshelf', 'sub_description' => 'oak', 'unit_price' => 1250, 'price' => '1,250.00', 'quantity' => 2, 'amount' => 1250 ),
		) as $line ) {
			$got = self::read( array( $line ) );
			$this->assertIsArray( $got, json_encode( $line ) . ': ' . json_encode( $got ) );
			foreach ( $want[0] as $k => $v ) {
				$this->assertEquals( $v, $got[0][ $k ], $k . ' of ' . json_encode( $line ) );
			}
			$this->assertSame( array(), array_diff_key( $got[0], $want[0] ), 'and nothing the card does not say' );
		}
		$this->assertSame( 500.0, self::read( array( array( 'description' => 'Bookshelf', 'total' => 500 ) ) )[0]['unit_price'], 'one piece: what it comes to is its price' );
	}

	public function test_what_cannot_be_read_or_says_two_things_is_asked_about(): void {
		foreach ( array(
			'can\'t read the price on Bookshelf for sure ("12,50")'            => array( 'description' => 'Bookshelf', 'unit_price' => '12,50' ),
			'can\'t read the price on Bookshelf for sure ("100 / 200")'        => array( 'description' => 'Bookshelf', 'unit_price' => 100, 'price' => 200 ),
			'Is 500 the price of one Bookshelf, or of all of them?'            => array( 'description' => 'Bookshelf', 'quantity' => 2, 'total' => 500 ),
			'can\'t read the price on Bookshelf for sure ("100 / 350")'        => array( 'description' => 'Bookshelf', 'quantity' => 2, 'unit_price' => 100, 'line_total' => 350 ),
			'can\'t read the price on Bookshelf for sure ("discount 10")'      => array( 'description' => 'Bookshelf', 'unit_price' => 100, 'discount' => 10 ),
			'can\'t read the price on Bookshelf for sure ("discount percent 10%")' => array( 'description' => 'Bookshelf', 'unit_price' => 100, 'discount_percent' => '10%' ),
			'can\'t read the quantity on Bookshelf for sure ("a few")'         => array( 'description' => 'Bookshelf', 'unit_price' => 100, 'quantity' => 'a few' ),
			'can\'t read the quantity on Bookshelf for sure ("2 / 3")'         => array( 'description' => 'Bookshelf', 'unit_price' => 100, 'quantity' => 2, 'qty' => 3 ),
			'The quantity on Bookshelf would be 0, and it has to be above 0'   => array( 'description' => 'Bookshelf', 'unit_price' => 100, 'quantity' => 0 ),
			'The quantity on Bookshelf would be -2'                            => array( 'description' => 'Bookshelf', 'unit_price' => 100, 'quantity' => -2 ),
			'Line 1 has no name'                                          => array( 'unit_price' => 100 ),
		) as $say => $line ) {
			$got = self::read( array( $line ) );
			$this->assertIsString( $got, $say );
			$this->assertStringContainsString( $say, $got );
		}
		$this->assertStringContainsString( 'There is no price on Lamp.', self::read( array( array( 'description' => 'Bookshelf', 'unit_price' => 100 ), 'Lamp' ) ) );
		$this->assertStringContainsString( 'Type it like 1,234.50.', self::read( array( array( 'description' => 'Bookshelf', 'unit_price' => '12,50' ) ) ), 'and how the business writes one' );
		$this->business( 'DE', 'EUR', '1.234,56' );
		$this->assertStringContainsString( 'Type it like 1.234,50.', self::read( array( array( 'description' => 'Bookshelf', 'unit_price' => '1,250.00' ) ) ) );
	}

	public function test_an_estimate_without_any_price_is_one_and_money_off_is_below_zero(): void {
		$this->assertSame( array( 0.0, 0.0 ), array_column( self::read( array( array( 'description' => 'Bookshelf' ), array( 'description' => 'Lamp', 'quantity' => 2 ) ) ), 'unit_price' ) );
		$got = self::read( array( array( 'description' => 'Bookshelf', 'unit_price' => 500 ), array( 'description' => 'Discount', 'unit_price' => 50, 'is_discount' => true ), array( 'description' => 'Friends', 'price' => '$25', 'kind' => 'discount' ), array( 'description' => 'Again', 'price' => '-$25', 'is_discount' => 'yes' ), array( 'description' => 'Lamp', 'price' => 20, 'is_discount' => false ) ) );
		$this->assertSame( array( 500, -50.0, -25.0, -25.0, 20.0 ), array_column( $got, 'unit_price' ) );
		$this->assertSame( array(), self::read( array( array(), '', null ) ), 'lines that say nothing are none' );
	}

	public function test_what_is_left_out_is_as_it_stands(): void {
		$was = array( array( 'description' => 'Bookshelf', 'sub_description' => 'oak', 'quantity' => 2, 'unit_price' => 355.2 ), array( 'description' => 'Lamp', 'sub_description' => 'red', 'quantity' => 1.5, 'unit_price' => 40 ), array( 'description' => 'Lamp', 'sub_description' => 'blue', 'quantity' => 3, 'unit_price' => 45 ) );
		$got = self::read( array( array( 'description' => 'bookshelf', 'sub_description' => 'oak' ), array( 'description' => 'Lamp', 'sub_description' => 'blue', 'quantity' => '4' ), array( 'description' => 'Bookshelf', 'sub_description' => 'green', 'qty' => 1 ) ), $was );
		$this->assertSame( array( array( 2, 355.2 ), array( 4, 45.0 ), array( 1, 355.2 ) ), array_map( static function ( $l ) { return array( $l['quantity'], $l['unit_price'] ); }, $got ) );
		$this->assertStringContainsString( 'no price on Lamp', self::read( array( array( 'description' => 'Lamp', 'quantity' => 1 ) ), $was ), 'it stands there twice, at two prices' );
		$this->assertStringContainsString( 'how many Lamp', self::read( array( array( 'description' => 'Lamp', 'unit_price' => 40 ) ), $was ) );
		$this->assertSame( 0.0, self::read( array( array( 'description' => 'Sign panel' ) ), $was )[0]['unit_price'], 'a line that is put on without a price: the price list says it, or the person is asked before anything is saved' );
		$zero = array( array( 'description' => 'Bookshelf', 'quantity' => 0, 'unit_price' => 10 ) );
		$this->assertSame( 0, self::read( $zero, $zero )[0]['quantity'], 'one that stands there with none is left alone' );
	}

	public function test_the_house_rounds_what_is_new_or_changed_and_nothing_else(): void {
		$was = array( array( 'name' => 'Bookshelf', 'description' => 'oak', 'qty' => '2', 'unit_cost' => array( 'amount' => '355.20' ) ), array( 'description' => 'Lamp', 'quantity' => 1, 'unit_price' => 41.5 ) );
		$now = array( array( 'description' => 'bookshelf ', 'quantity' => 3, 'unit_price' => 355.2 ), array( 'description' => 'Lamp', 'quantity' => 1, 'unit_price' => 42.5 ), array( 'description' => 'Sign panel', 'quantity' => 1, 'unit_price' => 61 ), array( 'description' => 'Money off', 'quantity' => 1, 'unit_price' => -12.5 ) );
		$this->assertSame( array( 355.2, 42.5, 61.0, -12.5 ), array_map( 'floatval', array_column( ZEST_Chat_Lines::house_prices( $now, $was ), 'unit_price' ) ), 'a business that does not round' );
		$this->business( 'US', 'USD', '1,234.56', array( 'increment' => 10, 'mode' => 'ceil' ) );
		$got = ZEST_Chat_Lines::house_prices( $now, $was );
		$this->assertSame( array( 355.2, 50.0, 70.0, -12.5 ), array_map( 'floatval', array_column( $got, 'unit_price' ) ) );
		$this->assertSame( array( 355.2, 50.0, 70.0, -12.5 ), array_map( 'floatval', array_column( ZDZ_Doc_Conventions::apply_on_output( array( 'line_items' => $got ) )['line_items'], 'unit_price' ) ), 'and on the way out nothing moves again' );
	}

	public function test_a_line_that_is_only_reworded_keeps_its_price(): void {
		$this->business( 'US', 'USD', '1,234.56', array( 'increment' => 10, 'mode' => 'ceil' ) );
		$l   = static function ( string $name, float $price ): array { return array( 'description' => $name, 'quantity' => 1, 'unit_price' => $price ); };
		$was = array( $l( 'Bookshelf', 355.2 ), $l( 'Lamp', 41.5 ) );
		$is  = static function ( array $now ) use ( $was ): array { return array_map( 'floatval', array_column( ZEST_Chat_Lines::house_prices( $now, $was ), 'unit_price' ) ); };
		$this->assertSame( array( 355.2, 41.5 ), $is( array( $l( 'Tall bookshelf', 355.2 ), $l( 'Lamp', 41.5 ) ) ), 'another name, the same price' );
		$this->assertSame( array( 355.2, 41.5, 360.0 ), $is( array( $l( 'Bookshelf', 355.2 ), $l( 'Lamp', 41.5 ), $l( 'Sign panel', 355.2 ) ) ), 'a new line is rounded, also when its price stands on another one' );
		$this->assertSame( array( 355.2, 360.0 ), $is( array( $l( 'Tall bookshelf', 355.2 ), $l( 'Low bookshelf', 355.2 ) ) ), 'one line gives its price to one' );
		$this->assertSame( array( 355.2, 355.2 ), $is( array( $l( 'Bookshelf', 355.2 ), $l( 'bookshelf', 355.2 ) ) ), 'one more of the same is at the same price' );
	}

	public function test_one_of_two_lines_with_one_name_gets_another_name_and_keeps_its_price(): void {
		$this->business( 'US', 'USD', '1,234.56', array( 'increment' => 5, 'mode' => 'ceil' ) );
		$l   = static function ( string $name, string $words, float $price ): array { return array( 'description' => $name, 'sub_description' => $words, 'quantity' => 1, 'unit_price' => $price ); };
		$was = array( $l( 'Sign panel', 'hall', 75.5 ), $l( 'Sign panel', 'yard', 33.35 ), $l( 'Shelf', '', 12.4 ) );
		$is  = static function ( array $now ) use ( $was ): array { return array_map( 'floatval', array_column( ZEST_Chat_Lines::house_prices( $now, $was ), 'unit_price' ) ); };
		foreach ( array(
			'the second one'                       => array( array( 75.5, 33.35, 12.4 ), array( $was[0], $l( 'Yard sign', 'yard', 33.35 ), $was[2] ) ),
			'the second one, other words as well'  => array( array( 75.5, 33.35, 12.4 ), array( $was[0], $l( 'Yard sign', 'by the gate', 33.35 ), $was[2] ) ),
			'the first one'                        => array( array( 75.5, 33.35, 12.4 ), array( $l( 'Hall sign', 'hall', 75.5 ), $was[1], $was[2] ) ),
			'both of them'                         => array( array( 75.5, 33.35, 12.4 ), array( $l( 'Hall sign', 'hall', 75.5 ), $l( 'Yard sign', 'yard', 33.35 ), $was[2] ) ),
			'in another order'                     => array( array( 12.4, 33.35, 75.5 ), array( $was[2], $l( 'Yard sign', 'yard', 33.35 ), $was[0] ) ),
			'and the other one a new price'        => array( array( 85.0, 33.35, 12.4 ), array( $l( 'Sign panel', 'hall', 81.0 ), $l( 'Yard sign', 'yard', 33.35 ), $was[2] ) ),
			'no words tell them apart'             => array( array( 75.5, 40.0, 12.4 ), array( $l( 'Hall sign', '', 75.5 ), $l( 'Sign panel', '', 36.0 ), $was[2] ) ),
			'a new line at the price of one that stands' => array( array( 75.5, 33.35, 12.4, 35.0 ), array( $was[0], $was[1], $was[2], $l( 'Hook', '', 33.35 ) ) ),
			'a new price that is the price of the other one' => array( array( 35.0, 33.35, 12.4 ), array( $l( 'Sign panel', 'hall', 33.35 ), $was[1], $was[2] ) ),
			'a new line at the price that another line had' => array( array( 80.0, 33.35, 12.4, 80.0 ), array( $l( 'Sign panel', 'hall', 80.0 ), $was[1], $was[2], $l( 'Hook', '', 75.5 ) ) ),
		) as $what => list( $want, $now ) ) {
			$this->assertSame( $want, $is( $now ), $what );
		}
		$same = array( $l( 'Table lamp', '', 1250.0 ), $l( 'Table lamp', '', 12.95 ) );
		$this->assertSame( array( 15.0, 12.95 ), array_map( 'floatval', array_column( ZEST_Chat_Lines::house_prices( array( $l( 'Table lamp', '', 12.95 ), $same[1] ), $same ), 'unit_price' ) ), 'and the line nobody spoke of keeps its own' );
	}

	public function test_words_without_a_name_are_the_same_line_in_the_billing_systems_shape(): void {
		$this->business( 'US', 'USD', '1,234.56', array( 'increment' => 10, 'mode' => 'ceil' ) );
		$there = array( array( 'name' => '', 'description' => 'as agreed', 'qty' => '1', 'unit_cost' => array( 'amount' => '355.20' ) ), array( 'name' => 'Table lamp', 'description' => '', 'qty' => '1', 'unit_cost' => array( 'amount' => '61.00' ) ) );
		$here  = array( array( 'description' => 'as agreed', 'unit_price' => 355.2 ), array( 'description' => 'Table lamp', 'unit_price' => 61 ) );
		$now   = array( array( 'description' => '', 'quantity' => 1, 'unit_price' => 61 ) );
		$this->assertSame( ZEST_Chat_Lines::stands( $now, $here ), ZEST_Chat_Lines::stands( $now, $there ) );
		$this->assertTrue( ZEST_Chat_Lines::stands( array( array( 'description' => 'as agreed', 'unit_price' => 355.2 ) ), $there )[0]['price_stands'] );
	}

	public function test_first_prices_bring_the_businesss_priced_lines_and_a_later_change_does_not(): void {
		$l   = static function ( string $name, float $price ): array { return array( 'description' => $name, 'sub_description' => '', 'quantity' => 1, 'unit_price' => $price ); };
		$set = static function ( array $estimate ): void { $GLOBALS['zdz_test_options']['zdz_document_conventions'] = array( 'estimate' => $estimate ); ZDZ_Doc_Conventions::flush(); };
		$set( array( 'leading' => array( array( 'description' => 'Call-out', 'price' => 45.5 ) ), 'trailing' => array( array( 'text' => 'Delivery', 'price' => 45, 'only_if' => 'has_priced_line' ), array( 'text' => 'Thank you.' ) ) ) );
		$is   = static function ( array $now, ?array $was ): array { return array_map( 'floatval', array_column( ZDZ_Doc_Conventions::house_lines( $now, $was ), 'unit_price', 'description' ) ); };
		$bare = array( $l( 'Shelf', 0 ), $l( 'Thank you.', 0 ) );
		$sold = array( $l( 'Shelf', 60 ), $l( 'Thank you.', 0 ) );
		$this->assertSame( array( 'Call-out' => 45.5, 'Shelf' => 60.0, 'Delivery' => 45.0, 'Thank you.' => 0.0 ), $is( $sold, $bare ), 'above the line it ends with' );
		$this->assertSame( array( 'Shelf' => 60.0, 'Thank you.' => 0.0 ), $is( $sold, $sold ) );
		$this->assertSame( array( 'Shelf' => 0.0, 'Thank you.' => 0.0 ), $is( $bare, $bare ), 'still none' );
		$only = array( $l( 'Call-out', 45.5 ), $l( 'Shelf', 0 ) );
		$this->assertTrue( ZDZ_Doc_Conventions::never_priced( $only ), 'a line of the business alone is no price' );
		$this->assertSame( array( 'Call-out' => 45.5, 'Shelf' => 60.0, 'Delivery' => 45.0, 'Thank you.' => 0.0 ), $is( array( $only[0], $l( 'Shelf', 60 ) ), $only ) );
		$this->assertSame( array( 'Shelf' => 60.0, 'Delivery' => 45.0, 'Thank you.' => 0.0 ), $is( array( $l( 'Shelf', 60 ) ), $only ), 'one that this change takes off stays off' );
		$this->assertSame( $only, ZDZ_Doc_Conventions::house_lines( $only, $only ), 'the same lines' );
		$this->assertSame( array( 'First hour' => 45.5, 'Shelf' => 0.0 ), $is( array( $l( 'First hour', 45.5 ), $only[1] ), $only ), 'another name for a priced line is no first price' );
		$names = static function ( array $all ): array { return array_column( $all, 'description' ); };
		$this->assertSame( array( 'Shelf', 'Delivery' ), $names( ZDZ_Doc_Conventions::house_lines( array( $l( 'Shelf', 60 ) ), array( $l( 'Shelf', 0 ) ), null, true ) ), 'where it has had them, only what waited for a price comes: the call-out was taken off' );
		$this->assertSame( array( 'Call-out', 'Shelf', 'Delivery', 'Thank you.' ), $names( ZDZ_Doc_Conventions::house_lines( array( $l( 'Shelf', 60 ) ), array( $l( 'Shelf', 60 ) ), true ) ), 'every line that it has not, when that is asked for' );
		$this->assertSame( array( 'Shelf' ), $names( ZDZ_Doc_Conventions::house_lines( array( $l( 'Shelf', 60 ) ), array( $l( 'Shelf', 0 ) ), false ) ), 'and none' );
		$all = ZDZ_Doc_Conventions::house_lines( $sold, $bare );
		$this->assertSame( array( 'Shelf', 'Thank you.' ), array_column( ZDZ_Doc_Conventions::without_put_on( $all, $bare ), 'description' ), 'what is a person\'s of it' );
		$this->assertSame( $all, ZDZ_Doc_Conventions::without_put_on( $all, $sold ), 'on an estimate with prices nothing was put on: it is all theirs' );
		$this->assertTrue( ZDZ_Doc_Conventions::has_priced_lines() );
		$set( array( 'trailing' => array( array( 'text' => 'Prices hold for 14 days.' ), array( 'text' => 'Delivery', 'price' => 45 ) ) ) );
		$old = array( $l( 'Shelf', 60 ), $l( 'Prices hold for 30 days.', 0 ), $l( 'Prices of steel may change.', 0 ), $l( 'Delivery included', 0 ) );
		$this->assertSame( array( 'Shelf', 'Prices hold for 30 days.', 'Prices of steel may change.', 'Delivery included', 'Delivery' ), $names( ZDZ_Doc_Conventions::house_lines( $old, $old, true ) ), 'a sentence that was worded anew since is not put on beside the old one' );
		$this->assertSame( array( 'Shelf', 'Prices of steel may change.', 'Delivery included' ), $names( ZDZ_Doc_Conventions::without_house( $old ) ), 'and is still the business\'s; other words are not' );
		$this->assertSame( array( 'Sign', 'Prices hold for 30 days.' ), $names( ZDZ_Doc_Conventions::kept_along( array( $l( 'Sign', 80 ) ), $old, true ) ), 'other lines in place of these: it goes along' );
		$set( array( 'trailing' => array( array( 'text' => 'Thank you.' ) ) ) );
		$this->assertFalse( ZDZ_Doc_Conventions::has_priced_lines() );
		$this->assertFalse( ZDZ_Doc_Conventions::never_priced( $only ) );
	}

	public function test_a_price_never_rounds_to_nothing(): void {
		foreach ( array(
			array( array( 'increment' => 5, 'mode' => 'round' ), array( '2' => 2.0, '2.49' => 2.49, '2.5' => 5.0, '7' => 5.0, '0' => 0.0, '-2' => -2.0 ) ),
			array( array( 'increment' => 10, 'mode' => 'floor' ), array( '2' => 2.0, '9.99' => 9.99, '12' => 10.0, '-2' => -2.0 ) ),
			array( array( 'increment' => 5, 'mode' => 'round', 'applies_to' => 'all' ), array( '-2' => -2.0, '-7' => -5.0, '2' => 2.0 ) ),
			array( array( 'increment' => 5, 'mode' => 'ceil', 'applies_to' => 'all' ), array( '-2' => -2.0, '-7' => -5.0, '2' => 5.0 ) ),
		) as list( $rounding, $cases ) ) {
			$this->business( 'US', 'USD', '1,234.56', $rounding );
			foreach ( $cases as $price => $want ) {
				$this->assertSame( $want, ZDZ_Doc_Conventions::round_price( (float) $price ), $price . ' with ' . json_encode( $rounding ) );
				$this->assertSame( $want, (float) ZEST_Chat_Lines::house_prices( array( array( 'description' => 'Screw', 'unit_price' => (float) $price ) ) )[0]['unit_price'] );
			}
		}
	}

	public function test_a_business_that_gives_things_away_is_not_asked_for_every_price(): void {
		$lines = array( array( 'description' => 'Table lamp', 'unit_price' => 100 ), array( 'description' => 'Light bulb' ) );
		$this->assertStringContainsString( 'There is no price on Light bulb.', self::read( $lines ) );
		$GLOBALS['zdz_test_options']['zest_free_lines'] = 'on';
		$this->assertSame( array( 100, 0.0 ), array_column( self::read( $lines ), 'unit_price' ) );
	}

	public function test_a_price_that_is_a_step_already_stays(): void {
		foreach ( array( 0.01, 0.05, 0.1, 0.2, 0.25, 1, 5, 10 ) as $step ) {
			foreach ( array( 'ceil', 'floor', 'round' ) as $mode ) {
				$this->business( 'US', 'USD', '1,234.56', array( 'increment' => $step, 'mode' => $mode ) );
				$moved = array();
				for ( $n = 1; $n < 700; $n += 3 ) {
					$p = round( $n * $step, 2 );
					if ( abs( ZDZ_Doc_Conventions::round_price( $p ) - $p ) > 0.001 ) {
						$moved[] = $p;
					}
				}
				$this->assertSame( array(), $moved, "steps of $step, $mode" );
			}
		}
	}

	public function test_the_customer_is_the_one_who_is_shown(): void {
		$this->assertSame( array( 'name' => 'Morgan Example', 'org' => 'Example Co', 'email' => 'morgan@example.com', 'street' => '1 First Street', 'zip' => '10001' ),
			ZEST_Chat_Lines::customer( array( 'name' => ' Morgan  Example ', 'first_name' => 'Somebody', 'last_name' => 'Else', 'company' => 'Example Co', 'email' => 'morgan@example.com', 'address' => '1 First Street', 'postcode' => 10001, 'client_id' => 77, 'billing_cust_id' => 78, 'phone' => array( 'x' ) ) ) );
		$this->assertSame( array( 'first_name' => 'Mary Ann', 'last_name' => 'Example', 'name' => 'Mary Ann Example' ), ZEST_Chat_Lines::customer( array( 'first_name' => 'Mary Ann', 'last_name' => 'Example' ) ) );
		$this->assertSame( array( 'name' => 'Morgan Example' ), ZEST_Chat_Lines::customer( 'Morgan Example' ) );
	}

	public function test_the_numbers_an_action_names(): void {
		foreach ( array(
			array( array( '1042' ), array( 'estimate_number' => 1042 ) ),
			array( array( '1042', '1045' ), array( 'estimate_number' => '#1042 and #1045' ) ),
			array( array( 'INV-7', '2026/0014' ), array( 'number' => array( 'INV-7', '2026/0014', 'inv-7' ) ) ),
			array( array( '0014' ), array( 'estimateNumber' => '0014, 14' ) ),
			array( array(), array( 'estimate_number' => array( null, '' ) ) ),
		) as list( $want, $payload ) ) {
			$this->assertSame( $want, ZEST_Chat_Lines::numbers( $payload ), json_encode( $payload ) );
		}
		$this->assertSame( array( '1042', 'EST-7', '2026/0014' ), array_map( array( 'ZEST_Chat_Lines', 'without_words' ), array( 'Estimate 1042', 'the estimate no. EST-7', '2026/0014' ) ) );
	}
}
