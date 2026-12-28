<?php
/**
 * One price for a whole job, its parts listed with a count and no price (ZDZ_Price_Book_Packages).
 *
 * Every price here is worked out by hand in the test's own words. Made-up data: "Outdoor lighting", with round prices.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-doc-conventions.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-price-book.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-price-book-packages.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-price-book-admin.php';

final class PriceBookPackagesTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['zdz_test_options'] = array( ZDZ_Price_Book_Packages::OPTION => array( self::lighting() ) );
		$GLOBALS['zdz_test_filters'] = array();
		ZDZ_Doc_Conventions::flush();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'] );
		ZDZ_Doc_Conventions::flush();
	}

	/** Path light 40, flood light 90, large flood light 140, round light by its size 50 / 60 / 200; a timer 25 with one large flood light. */
	private static function lighting(): array {
		return array(
			'name'         => 'Outdoor lighting, installed',
			'text'         => 'All fixtures, wiring, and set-up',
			'words'        => array( 'outdoor lighting' ),
			'parts'        => array(
				array( 'id' => 'path', 'name' => 'Path light', 'words' => array( 'walkway light' ), 'price' => 40 ),
				array( 'id' => 'flood', 'name' => 'Flood light', 'price' => 90 ),
				array( 'id' => 'flood-large', 'name' => 'Large flood light', 'words' => array( 'xl flood light' ), 'price' => 140 ),
				array( 'id' => 'round-s', 'name' => 'Small round light', 'price' => 50 ),
				array( 'id' => 'round', 'name' => 'Round light', 'price' => 60 ),
				array( 'id' => 'round-l', 'name' => 'Large round light', 'price' => 200 ),
			),
			'general'      => array( 'light fixture' ),
			'general_part' => 'path',
			'sizes'        => array(
				array( 'of' => 'flood', 'short' => 10, 'long' => 14, 'part' => 'flood' ),
				array( 'of' => 'flood', 'part' => 'flood-large' ),
				array( 'of' => 'round', 'long' => 6, 'part' => 'round-s' ),
				array( 'of' => 'round', 'long' => 19.99, 'part' => 'round' ),
				array( 'of' => 'round', 'part' => 'round-l' ),
				array( 'of' => '', 'short' => 6, 'part' => 'path' ),
				array( 'of' => '', 'area' => 200, 'part' => 'flood' ),
				array( 'of' => '', 'part' => 'flood-large' ),
			),
			'extras'       => array( array( 'id' => 'timer', 'name' => 'Timer', 'price' => 25, 'with' => 'flood-large', 'each' => 1, 'count_words' => array( 'large', 'xl' ) ) ),
			'leave_out'    => array( array( 'words' => array( 'ladder', 'roof access' ), 'note' => 'Ladder work needed.' ) ),
		);
	}

	private static function line( string $name, $qty = 1, $price = 0, string $sub = '', string $size = '' ): array {
		return array( 'description' => $name, 'sub_description' => $sub, 'quantity' => $qty, 'unit_price' => $price ) + ( '' !== $size ? array( 'dimensions' => $size ) : array() );
	}

	/** "name xqty @price" for each line. */
	private static function shown( array $items ): array {
		return array_map( static function ( $l ) { return $l['description'] . ' x' . ( $l['quantity'] + 0 ) . ' @' . ( $l['unit_price'] + 0 ); }, $items );
	}

	public function test_the_price_is_count_times_price_of_every_part(): void {
		// 12 x 40 = 480, 2 x 90 = 180: 660
		$r = ZDZ_Price_Book_Packages::apply( array( self::line( 'Location', 1, 0, 'Springfield' ), self::line( 'Path lights', 12 ), self::line( 'Flood light', 2 ) ) );
		$this->assertSame( array( 'Location x1 @0', 'Outdoor lighting, installed x1 @660', 'Path lights x12 @0', 'Flood light x2 @0' ), self::shown( $r['items'] ), 'the line with the price stands before its parts, below the location' );
		$this->assertSame( 'All fixtures, wiring, and set-up', $r['items'][1]['sub_description'] );
		$this->assertSame( array(), $r['flags'] );
		$this->assertSame( array( 'package', 660.0 ), array( $r['items'][1]['pb']['kind'], $r['items'][1]['pb']['total'] ) );
		$this->assertSame( array( array( 'Path light', 12.0, 40.0 ), array( 'Flood light', 2.0, 90.0 ) ), array_map( static function ( $x ) { return array( $x['name'], $x['qty'], $x['unit'] ); }, $r['items'][1]['pb']['parts'] ) );
	}

	public function test_the_prices_the_ai_wrote_are_not_believed(): void {
		// the Ai wrote its own sum (999) and a price on a part: 3 x 40 = 120, and it is said
		$r = ZDZ_Price_Book_Packages::apply( array( self::line( 'Outdoor lighting', 1, 999, 'Front and back' ), self::line( 'Path light', 3, 45 ) ) );
		$this->assertSame( array( 'Outdoor lighting x1 @120', 'Path light x3 @0' ), self::shown( $r['items'] ) );
		$this->assertSame( 'Front and back', $r['items'][0]['sub_description'], 'its own words stay' );
		$this->assertCount( 1, $r['flags'] );
		$this->assertStringContainsString( '120', $r['flags'][0] );
		$this->assertStringContainsString( '999', $r['flags'][0] );
	}

	public function test_said_twice_is_charged_once(): void {
		$r = ZDZ_Price_Book_Packages::apply( array( self::line( 'Outdoor lighting' ), self::line( 'Flood light', 1 ), self::line( 'Outdoor lighting, installed', 1, 90 ) ) );
		$this->assertSame( array( 'Outdoor lighting x1 @90', 'Flood light x1 @0', 'Outdoor lighting, installed x1 @0' ), self::shown( $r['items'] ) );
	}

	public function test_a_size_makes_a_part_another_one_and_the_line_says_so(): void {
		$price = static function ( string $name, string $size, string $sub = '' ): array {
			$r = ZDZ_Price_Book_Packages::apply( array( self::line( $name, 1, 0, $sub, $size ) ) );
			return array( $r['items'][0]['unit_price'], $r['items'][1]['description'] );
		};
		$this->assertSame( array( 90.0, 'Flood light' ), $price( 'Flood light', '10 x 14' ), 'the limit itself still fits' );
		$this->assertSame( array( 90.0, 'Flood light' ), $price( 'Flood light', '14 x 10' ), 'either way round' );
		$this->assertSame( array( 140.0, 'Large flood light' ), $price( 'Flood light', '10 x 14.5' ), 'the billing system keeps no size: the name says it' );
		$this->assertSame( array( 140.0, 'Large flood light' ), $price( 'Flood light', '', '12 x 13' ), 'a size in the words counts as well' );
		$this->assertSame( array( 140.0, 'XL flood light' ), $price( 'XL flood light', '8 x 8' ), 'words that say which are not argued with' );
		$this->assertSame( array( 60.0, 'Round light' ), $price( 'Round light', '' ), 'without a size, the part the words name' );
		$this->assertSame( array( 50.0, 'Small round light' ), $price( 'Round light', '6 x 6' ) );
		$this->assertSame( array( 60.0, 'Round light' ), $price( 'Round light', '19 x 19' ) );
		$this->assertSame( array( 200.0, 'Large round light' ), $price( 'Round light', '20 x 20' ) );
	}

	public function test_a_general_name_is_told_by_the_words_under_it_then_by_its_size(): void {
		$is = static function ( string $sub, string $size ): float {
			return ZDZ_Price_Book_Packages::apply( array( self::line( 'Light fixture', 1, 0, $sub, $size ) ) )['items'][0]['unit_price'];
		};
		$this->assertSame( 90.0, $is( 'flood light, white', '' ) );
		$this->assertSame( 40.0, $is( '', '4 x 22' ), 'short side up to 6: a path light' );
		$this->assertSame( 90.0, $is( '', '10 x 20' ), '200 square inches: a flood light' );
		$this->assertSame( 140.0, $is( '', '10 x 21' ), 'over it: a large one' );
		$this->assertSame( 40.0, $is( 'white', '' ), 'nothing says which: the part the business named' );
		$none = self::lighting();
		unset( $none['general_part'] );
		$GLOBALS['zdz_test_options'][ ZDZ_Price_Book_Packages::OPTION ] = array( $none );
		$r = ZDZ_Price_Book_Packages::apply( array( self::line( 'Path light', 2 ), self::line( 'Light fixture', 1, 0, 'white' ) ) );
		$this->assertSame( array( 'Path light x2 @0', 'Light fixture x1 @0' ), self::shown( $r['items'] ), 'and without one, no price that is too low' );
		$this->assertStringContainsString( 'Light fixture', $r['flags'][0] );
	}

	public function test_extras_add_their_own_price_and_their_pieces(): void {
		// a timer 25 + one large flood light 140 = 165 each; 2 of them 330, and 1 path light 40: 370
		$r = ZDZ_Price_Book_Packages::apply( array( self::line( 'Path light' ), self::line( 'Timer', 2 ) ) );
		$this->assertSame( array( 'Outdoor lighting, installed x1 @370', 'Path light x1 @0', 'Timer x2 @0' ), self::shown( $r['items'] ) );
		$this->assertSame( array( 'Timer (in the price): 2, with 2 of Large flood light' ), $r['items'][0]['pb']['team'] );
		// "3 large" with each: 25 + 3 x 140 = 445
		$this->assertSame( 445.0, ZDZ_Price_Book_Packages::apply( array( self::line( 'Timer', 1, 0, '(3 large)' ) ) )['items'][0]['unit_price'], 'an extra alone makes the job too' );
		$this->assertSame( 165.0, ZDZ_Price_Book_Packages::apply( array( self::line( 'Timer', 1, 0, '27 x 6 large' ) ) )['items'][0]['unit_price'], 'a size is no number of pieces' );
		$this->assertSame( 165.0, ZDZ_Price_Book_Packages::apply( array( self::line( 'Outdoor lighting - timer' ) ) )['items'][0]['unit_price'], 'after the job\'s own name' );
		$this->assertNull( ZDZ_Price_Book_Packages::apply( array( self::line( 'Service call, look at the timer', 1, 80 ) ) )['items'][0]['pb'] ?? null, 'a line that only mentions one is not one' );
	}

	public function test_what_is_never_charged_beside_it_comes_off_and_the_team_is_told(): void {
		$r = ZDZ_Price_Book_Packages::apply( array( self::line( 'Path light', 5 ), self::line( 'Ladder fee', 1, 75 ), self::line( 'Service call', 1, 60 ) ) );
		$this->assertSame( array( 'Outdoor lighting, installed x1 @200', 'Path light x5 @0', 'Service call x1 @60' ), self::shown( $r['items'] ) );
		$this->assertSame( array( 'Ladder work needed.' ), $r['items'][0]['pb']['team'] );
		$this->assertStringContainsString( 'Ladder fee', $r['flags'][0] );
		$alone = array( self::line( 'Ladder fee', 1, 75 ) );
		$this->assertSame( $alone, ZDZ_Price_Book_Packages::apply( $alone )['items'], 'on a job of another kind it is charged' );
	}

	public function test_a_price_nobody_knows_stops_the_sum(): void {
		$p = self::lighting();
		$p['parts'][0]['price'] = null;
		$GLOBALS['zdz_test_options'][ ZDZ_Price_Book_Packages::OPTION ] = array( $p );
		$r = ZDZ_Price_Book_Packages::apply( array( self::line( 'Path light', 5 ), self::line( 'Flood light' ) ) );
		$this->assertSame( array( 'Path light x5 @0', 'Flood light x1 @0' ), self::shown( $r['items'] ) );
		$this->assertStringContainsString( 'Path light', $r['flags'][0] );
		// with the line's own price (from the catalog, say): 5 x 30 + 90 = 240
		$this->assertSame( 240.0, ZDZ_Price_Book_Packages::apply( array( self::line( 'Path light', 5, 30 ), self::line( 'Flood light' ) ) )['items'][0]['unit_price'] );
	}

	public function test_a_change_works_it_out_again_only_when_the_job_changed(): void {
		$was = array( self::line( 'Outdoor lighting, installed', 1, 400 ), self::line( 'Path light', 10 ) );   // 10 x 40
		// one more: 11 x 40 = 440
		$now = array( self::line( 'Outdoor lighting, installed', 1, 400 ), self::line( 'Path light', 11 ) );
		$r   = ZDZ_Price_Book_Packages::apply( $now, $was );
		$this->assertSame( array( 'Outdoor lighting, installed x1 @440', 'Path light x11 @0' ), self::shown( $r['items'] ) );
		$this->assertSame( array(), $r['flags'], 'asked for, so nothing to look at' );

		// a price somebody agreed on stays while only a word changes; the parts stay at no price, whatever filled one in
		$was[0]['unit_price'] = $now[0]['unit_price'] = 350;
		$now[1] = self::line( 'Path light', 10, 40, 'white' );
		$r      = ZDZ_Price_Book_Packages::apply( $now, $was );
		$this->assertSame( array( 'Outdoor lighting, installed x1 @350', 'Path light x10 @0' ), self::shown( $r['items'] ) );
		$this->assertSame( array(), $r['flags'] );

		// and when the count changes too, it is worked out again and the person is told
		$now[1] = self::line( 'Path light', 9 );
		$r      = ZDZ_Price_Book_Packages::apply( $now, $was );
		$this->assertSame( 360.0, $r['items'][0]['unit_price'] );
		$this->assertCount( 1, $r['flags'] );

		// a job that gets parts for the first time
		$r = ZDZ_Price_Book_Packages::apply( array( self::line( 'Service call', 1, 60 ), self::line( 'Path light', 2 ) ), array( self::line( 'Service call', 1, 60 ) ) );
		$this->assertSame( array( 'Service call x1 @60', 'Outdoor lighting, installed x1 @80', 'Path light x2 @0' ), self::shown( $r['items'] ) );
	}

	public function test_a_size_learned_later_moves_no_price_when_it_was_to_stay(): void {
		$was = array( self::line( 'Outdoor lighting', 1, 90 ), self::line( 'Flood light' ) );
		$now = array( self::line( 'Outdoor lighting', 1, 90 ), self::line( 'Flood light', 1, 0, '', '20 x 30' ) );
		$this->assertSame( array( 'Outdoor lighting x1 @90', 'Flood light x1 @0' ), self::shown( ZDZ_Price_Book_Packages::apply( $now, $was, false )['items'] ) );
		$this->assertSame( array( 'Outdoor lighting x1 @140', 'Large flood light x1 @0' ), self::shown( ZDZ_Price_Book_Packages::apply( $now, $was )['items'] ) );
	}

	public function test_lines_of_other_work_discounts_and_the_location_are_never_touched(): void {
		$other = array( self::line( 'Location', 1, 0, 'path light side' ), self::line( 'Gate, painted', 2, 300, 'beside the path light' ), self::line( 'Path light discount', 1, -20 ), self::line( 'Outdoor lighting, installed', 1, 500 ) );
		$this->assertSame( array( 'items' => $other, 'flags' => array() ), ZDZ_Price_Book_Packages::apply( $other ), 'a job sold at one price without its parts keeps the price it was given' );
	}

	public function test_a_business_without_one_gets_the_same_lines_back(): void {
		$lines = array( self::line( 'Path light', 12, 41.5, 'x' ), self::line( 'Ladder fee', 1, 75 ) );
		foreach ( array( array(), array( ZDZ_Price_Book_Packages::OPTION => '' ), array( ZDZ_Price_Book_Packages::OPTION => array( 'nonsense' ) ) ) as $opt ) {
			$GLOBALS['zdz_test_options'] = $opt;
			$this->assertSame( array( 'items' => $lines, 'flags' => array() ), ZDZ_Price_Book_Packages::apply( $lines ) );
			$this->assertSame( array(), ZDZ_Price_Book_Packages::covered( $lines ) );
			$this->assertSame( '', ZDZ_Price_Book_Packages::prompt_block() );
		}
	}

	public function test_covered_says_whose_price_is_in_the_one_line(): void {
		$r = ZDZ_Price_Book_Packages::apply( array( self::line( 'Path light', 2 ), self::line( 'Timer' ), self::line( 'Rug', 1, 0 ) ) )['items'];
		$this->assertSame( array( 1, 2 ), ZDZ_Price_Book_Packages::covered( $r ), 'the parts, never the rug nobody priced' );
		$r[0]['unit_price'] = 0;
		$this->assertSame( array(), ZDZ_Price_Book_Packages::covered( $r ), 'nothing is in a price that is not there' );
	}

	public function test_a_count_changed_in_the_editor(): void {
		$doc = static function ( float $price, int $qty ): array {
			return array( array( 'name' => 'Outdoor lighting, installed', 'description' => '', 'qty' => 1, 'rate' => $price ), array( 'name' => 'Path light', 'description' => '', 'qty' => $qty, 'rate' => 0 ) );
		};
		$this->assertSame( array( 0 => 480.0 ), ZDZ_Price_Book_Packages::again( $doc( 400, 10 ), $doc( 400, 12 ) ) );
		$this->assertSame( array(), ZDZ_Price_Book_Packages::again( $doc( 400, 10 ), $doc( 450, 12 ) ), 'the person set the price in the same step' );
		$this->assertSame( array(), ZDZ_Price_Book_Packages::again( $doc( 400, 10 ), $doc( 400, 10 ) ) );
		$this->assertSame( array(), ZDZ_Price_Book_Packages::again( $doc( 0, 10 ), $doc( 0, 12 ) ), 'an estimate without prices stays one' );
	}

	public function test_what_is_kept_and_what_is_refused(): void {
		list( $ok, $bad ) = ZDZ_Price_Book_Packages::clean( array( self::lighting() ) );
		$this->assertSame( array(), $bad );
		$this->assertSame( array( $ok, array() ), ZDZ_Price_Book_Packages::clean( $ok ), 'what is kept reads the same again' );
		$this->assertSame( 'outdoor-lighting-installed', $ok[0]['id'] );
		$broken = array(
			'no name'      => array( 'parts' => array( array( 'name' => 'A' ) ) ),
			'no parts'     => array( 'name' => 'Job' ),
			'price'        => array( 'name' => 'Job', 'parts' => array( array( 'name' => 'A', 'price' => 'ten' ) ) ),
			'below zero'   => array( 'name' => 'Job', 'parts' => array( array( 'name' => 'A', 'price' => -1 ) ) ),
			'twice'        => array( 'name' => 'Job', 'parts' => array( array( 'name' => 'A' ), array( 'name' => 'A' ) ) ),
			'size'         => array( 'name' => 'Job', 'parts' => array( array( 'name' => 'A' ) ), 'sizes' => array( array( 'of' => 'a', 'part' => 'b' ) ) ),
			'extra'        => array( 'name' => 'Job', 'parts' => array( array( 'name' => 'A' ) ), 'extras' => array( array( 'name' => 'X', 'with' => 'b' ) ) ),
			'general part' => array( 'name' => 'Job', 'parts' => array( array( 'name' => 'A' ) ), 'general_part' => 'b' ),
		);
		foreach ( $broken as $why => $p ) {
			list( $ok, $bad ) = ZDZ_Price_Book_Packages::clean( array( $p ) );
			$this->assertSame( array( array(), 1 ), array( $ok, count( $bad ) ), $why );
		}
	}

	public function test_the_pack_brings_them_and_takes_nothing_that_is_broken(): void {
		$GLOBALS['zdz_test_options'] = array();
		$plan = ZDZ_Price_Book_Packages::pack_plan( array( 'price_book.packages' => array( self::lighting() ) ) );
		$this->assertSame( array(), $plan['refused'] );
		$this->assertSame( ZDZ_Price_Book_Packages::OPTION, $plan['writes'][0]['option'] );
		$this->assertCount( 6, $plan['writes'][0]['value'][0]['parts'] );
		$plan = ZDZ_Price_Book_Packages::pack_plan( array( 'price_book.packages' => array( self::lighting(), array( 'name' => 'Job' ) ) ) );
		$this->assertSame( array( array(), 1 ), array( $plan['writes'], count( $plan['refused'] ) ), 'one broken package refuses the list, so no half of it prices anything' );
		$this->assertNull( ZDZ_Price_Book::pack_book( array( 'pricing' => array( 'price_book' => array( 'packages' => array( self::lighting() ) ) ) ) ), 'a pack with packages alone is no price book' );
	}

	/* ---- the customer takes the parts and does the work alone ---- */

	/** Half the price for what the customer does; a flood light costs them 30, its materials only. */
	private static function with_alone( array $more = array() ): void {
		$p                      = self::lighting();
		$p['parts'][1]['alone'] = 30;
		$p['alone']             = $more + array( 'name' => 'Outdoor lighting for you to put up', 'text' => 'Cut to length, with instructions', 'words' => array( 'diy', 'do it themselves', 'by himself' ), 'share' => 50, 'rest' => 'Outdoor lighting, the part we install' );
		$GLOBALS['zdz_test_options'] = array( ZDZ_Price_Book_Packages::OPTION => array( $p ) );
	}

	public function test_a_customer_who_does_all_of_it_pays_the_share_or_the_materials(): void {
		self::with_alone();
		// 12 path lights at half of 40 = 240, 2 flood lights at their own price for it, 30 = 60: 300
		$r = ZDZ_Price_Book_Packages::apply( array( self::line( 'Location', 1, 0, 'Springfield' ), self::line( 'Outdoor lighting for you to put up' ), self::line( 'Path light', 12 ), self::line( 'Flood light', 2 ) ) );
		$this->assertSame( array( 'Location x1 @0', 'Outdoor lighting for you to put up x1 @300', 'Path light x12 @0', 'Flood light x2 @0' ), self::shown( $r['items'] ), 'one line, and none for work the team does' );
		$this->assertSame( 'Cut to length, with instructions', $r['items'][1]['sub_description'] );
		$this->assertSame( array(), $r['flags'] );
		$this->assertSame( array( 2, 3 ), ZDZ_Price_Book_Packages::covered( $r['items'] ), 'nobody is asked for the price of a part' );
		$this->assertSame( $r['items'], ZDZ_Price_Book_Packages::apply( $r['items'] )['items'], 'worked out twice it is the same' );
		// materials only: no share
		self::with_alone( array( 'share' => '' ) );
		$r = ZDZ_Price_Book_Packages::apply( array( self::line( 'Outdoor lighting for you to put up' ), self::line( 'Flood light', 3 ) ) );
		$this->assertSame( 90.0, $r['items'][0]['unit_price'] );
		$r = ZDZ_Price_Book_Packages::apply( array( self::line( 'Outdoor lighting for you to put up' ), self::line( 'Path light', 3 ) ) );
		$this->assertStringContainsString( 'no price is known for Path light', implode( ' ', $r['flags'] ), 'a part without a price for it is said, never sold at the full one' );
	}

	public function test_a_part_of_it_each_line_over_its_own_parts(): void {
		self::with_alone();
		// theirs: 8 x 20 = 160; ours: 4 x 40 + 1 x 90 + a timer (25 + 1 x 140) = 415
		$lines = array( self::line( 'Outdoor lighting for you to put up' ), self::line( 'Path light', 8 ), self::line( 'Outdoor lighting, the part we install' ), self::line( 'Path light', 4 ), self::line( 'Flood light', 1 ), self::line( 'Timer', 1 ), self::line( 'Ladder fee', 1, 75 ) );
		$r     = ZDZ_Price_Book_Packages::apply( $lines );
		$this->assertSame( array( 'Outdoor lighting for you to put up x1 @160', 'Path light x8 @0', 'Outdoor lighting, the part we install x1 @415', 'Path light x4 @0', 'Flood light x1 @0', 'Timer x1 @0' ), self::shown( $r['items'] ) );
		$this->assertContains( 'Ladder work needed.', $r['items'][2]['pb']['team'], 'the team still brings the ladder' );
		$this->assertSame( array( 1, 3, 4, 5 ), ZDZ_Price_Book_Packages::covered( $r['items'] ) );
		// a count changed in the editor moves its own line only
		$r['items'][3]['quantity'] = 6;
		$this->assertSame( array( 160.0, 495.0 ), array_map( static function ( $k ) use ( $r ) { return ZDZ_Price_Book_Packages::still_right( $r['items'] )[ $k ]['unit_price']; }, array( 0, 2 ) ) );
		// and still does when the house rounded the price since; one that somebody typed stays
		$GLOBALS['zdz_test_options']['zdz_document_conventions'] = array( 'rounding' => array( 'price' => array( 'increment' => 50, 'mode' => 'ceil' ) ) );
		ZDZ_Doc_Conventions::flush();
		$again = array();
		foreach ( array( 450.0, 455.0 ) as $price ) {
			$r['items'][2]['unit_price'] = $price;
			$again[]                     = ZDZ_Price_Book_Packages::still_right( $r['items'] )[2]['unit_price'];
		}
		unset( $GLOBALS['zdz_test_options']['zdz_document_conventions'] );
		ZDZ_Doc_Conventions::flush();
		$this->assertSame( array( 495.0, 455.0 ), $again );
		// without a line of its own the rest gets one, above its first part
		$r = ZDZ_Price_Book_Packages::apply( array( self::line( 'Path light', 4 ), self::line( 'Outdoor lighting for you to put up' ), self::line( 'Path light', 8 ) ) );
		$this->assertSame( array( 'Outdoor lighting, the part we install x1 @160', 'Path light x4 @0', 'Outdoor lighting for you to put up x1 @160', 'Path light x8 @0' ), self::shown( $r['items'] ) );
	}

	public function test_what_the_customer_always_does_goes_over_and_an_empty_line_for_the_rest_comes_off(): void {
		self::with_alone( array( 'always' => array( 'Small round light', 'path' ) ) );
		// path lights are always theirs: 2 x 20 + 1 x 30 = 70; ours: 1 x 60
		$r = ZDZ_Price_Book_Packages::apply( array( self::line( 'Outdoor lighting for you to put up' ), self::line( 'Flood light' ), self::line( 'Outdoor lighting, the part we install' ), self::line( 'Path light', 2 ), self::line( 'Round light' ) ) );
		$this->assertSame( array( 'Outdoor lighting for you to put up x1 @70', 'Flood light x1 @0', 'Path light x2 @0', 'Outdoor lighting, the part we install x1 @60', 'Round light x1 @0' ), self::shown( $r['items'] ) );
		// nothing is left: the line that carried the whole price goes, and so does the ladder
		$r = ZDZ_Price_Book_Packages::apply( array( self::line( 'Outdoor lighting for you to put up' ), self::line( 'Flood light', 2 ), self::line( 'Outdoor lighting, installed', 1, 260 ), self::line( 'Path light', 2 ), self::line( 'Ladder fee', 1, 75 ) ) );
		$this->assertSame( array( 'Outdoor lighting for you to put up x1 @100', 'Flood light x2 @0', 'Path light x2 @0' ), self::shown( $r['items'] ) );
		$this->assertStringContainsString( '"Outdoor lighting, installed" is taken off', implode( ' ', $r['flags'] ) );
	}

	public function test_an_estimate_changed_in_words_is_parted(): void {
		self::with_alone();
		$was  = array( self::line( 'Location', 1, 0, 'Springfield' ), self::line( 'Outdoor lighting, installed', 1, 660, 'Front and back' ), self::line( 'Path light', 12 ), self::line( 'Flood light', 2 ), self::line( 'Gate', 1, 300 ) );
		$part = static function ( string $words, ?array $now = null, ?array $before = null ) use ( $was ): array {
			$x = ZDZ_Price_Book_Packages::part_by_words( $now ?? $was, $words, $before ?? $was );
			$r = ZDZ_Price_Book_Packages::apply( $x['items'], $was );
			return array( self::shown( $r['items'] ), implode( ' ', array_merge( $x['flags'], $r['flags'] ) ) );
		};
		// 8 x 20 + 1 x 30 = 190; 4 x 40 + 1 x 90 = 250
		list( $lines, $said ) = $part( 'He does it by himself: 8 path lights and 1 flood light' );
		$this->assertSame( array( 'Location x1 @0', 'Outdoor lighting for you to put up x1 @190', 'Path light x8 @0', 'Flood light x1 @0', 'Outdoor lighting, the part we install x1 @250', 'Path light x4 @0', 'Flood light x1 @0', 'Gate x1 @300' ), $lines );
		$this->assertStringContainsString( '8 x Path light, 1 x Flood light', $said, 'and it says what it took for the customer\'s' );
		// no part is named: all of it. 12 x 20 + 2 x 30 = 300
		list( $lines ) = $part( 'They want to do it themselves' );
		$this->assertSame( array( 'Location x1 @0', 'Outdoor lighting for you to put up x1 @300', 'Path light x12 @0', 'Flood light x2 @0', 'Gate x1 @300' ), $lines );
		// more than there are
		list( , $said ) = $part( 'DIY, 15 walkway lights' );
		$this->assertStringContainsString( 'Path light: your words name 3 more than the estimate has.', $said );
		// words that do not call for it, and lines that say it already, or said it before
		$this->assertSame( self::shown( $was ), $part( 'Make it 12 path lights' )[0] );
		$parted = ZDZ_Price_Book_Packages::apply( ZDZ_Price_Book_Packages::part_by_words( $was, 'diy' )['items'], $was )['items'];
		$this->assertSame( $parted, ZDZ_Price_Book_Packages::part_by_words( $parted, 'diy' )['items'] );
		$this->assertSame( array( 'items' => $was, 'flags' => array() ), ZDZ_Price_Book_Packages::part_by_words( $was, 'take the diy part back', $parted ), 'the words may take it back' );
	}

	public function test_taken_back_it_is_one_job_again(): void {
		self::with_alone();
		$was = array( self::line( 'Outdoor lighting for you to put up', 1, 160 ), self::line( 'Path light', 8 ), self::line( 'Outdoor lighting, the part we install', 1, 160 ), self::line( 'Path light', 4 ) );
		$r   = ZDZ_Price_Book_Packages::apply( array( self::line( 'Outdoor lighting, the part we install', 1, 160 ), self::line( 'Path light', 12 ) ), $was );
		$this->assertSame( array( 'Outdoor lighting, installed x1 @480', 'Path light x12 @0' ), self::shown( $r['items'] ), 'under its own name, at the full price' );
	}

	public function test_a_price_somebody_set_on_either_line_stays_when_only_a_word_changed(): void {
		self::with_alone();
		$was       = array( self::line( 'Outdoor lighting for you to put up', 1, 150 ), self::line( 'Path light', 8 ), self::line( 'Outdoor lighting, the part we install', 1, 160 ), self::line( 'Path light', 4 ) );
		$now       = $was;
		$now[1]    = self::line( 'Path light', 8, 0, 'white' );
		$this->assertSame( array( 150, 160 ), array_map( 'intval', array_column( array_filter( ZDZ_Price_Book_Packages::apply( $now, $was )['items'], static function ( $l ) { return $l['unit_price'] > 0; } ), 'unit_price' ) ) );
	}

	public function test_a_share_of_the_price_the_line_has(): void {
		$p = array( 'name' => 'Fence, built', 'parts' => array( array( 'name' => 'Panel' ) ), 'alone' => array( 'name' => 'Fence for you to build', 'share' => 40, 'words' => array( 'diy' ) ) );
		$GLOBALS['zdz_test_options'] = array( ZDZ_Price_Book_Packages::OPTION => array( $p ) );
		// a panel is 50 in the catalog: 3 x 20 = 60
		$r = ZDZ_Price_Book_Packages::apply( array( self::line( 'Fence for you to build' ), self::line( 'Panel', 3, 50 ) ) );
		$this->assertSame( array( 'Fence for you to build x1 @60', 'Panel x3 @0' ), self::shown( $r['items'] ) );
		$this->assertSame( 60.0, ZDZ_Price_Book_Packages::apply( $r['items'] )['items'][0]['unit_price'], 'never a share of a share' );
		// taken back by the team: the full price is known still
		$back = $r['items'];
		$back[0] = self::line( 'Fence, built' );
		$this->assertSame( 150.0, ZDZ_Price_Book_Packages::apply( $back )['items'][0]['unit_price'] );
	}

	public function test_the_editor_works_out_both_lines(): void {
		self::with_alone();
		$doc = static function ( array $rows ): array { return array_map( static function ( $r ) { return array( 'name' => $r[0], 'description' => '', 'qty' => $r[1], 'rate' => $r[2] ); }, $rows ); };
		$was = $doc( array( array( 'Outdoor lighting for you to put up', 1, 160 ), array( 'Path light', 8, 0 ), array( 'Outdoor lighting, the part we install', 1, 160 ), array( 'Path light', 4, 0 ) ) );
		$now = $was;
		$now[1]['qty'] = 9;   // 9 x 20
		$now[3]['qty'] = 3;   // 3 x 40
		$this->assertEquals( array( 0 => 180.0, 2 => 120.0 ), ZDZ_Price_Book_Packages::again( $was, $now ) );
		$jobs = ZDZ_Price_Book_Packages::jobs( $was );
		$this->assertSame( array( array( 0, array( 1 => 20.0 ) ), array( 2, array( 3 => 40.0 ) ) ), array_map( static function ( $j ) { return array( $j['line'], $j['parts'] ); }, $jobs ) );
		// the line for it put on by hand, without a price: 2 x 20, and 2 x 40 stay with the team
		$was = $doc( array( array( 'Outdoor lighting, installed', 1, 160 ), array( 'Path light', 2, 0 ), array( 'Walkway light', 2, 0 ) ) );
		$now = $doc( array( array( 'Outdoor lighting, installed', 1, 160 ), array( 'Path light', 2, 0 ), array( 'Outdoor lighting for you to put up', 1, 0 ), array( 'Walkway light', 2, 0 ) ) );
		$this->assertEquals( array( 0 => 80.0, 2 => 40.0 ), ZDZ_Price_Book_Packages::again( $was, $now ) );
	}

	public function test_new_words_that_no_line_says_are_told_and_the_ai_is_told_how(): void {
		self::with_alone();
		$lines = array( self::line( 'Path light', 12 ) );
		$this->assertCount( 1, ZDZ_Price_Book_Packages::unsaid( $lines, 'Sam Example, DIY, 12 path lights' ) );
		$this->assertSame( array(), ZDZ_Price_Book_Packages::unsaid( $lines, 'Sam Example, 12 path lights' ) );
		$this->assertSame( array(), ZDZ_Price_Book_Packages::unsaid( array( self::line( 'Gate' ) ), 'diy' ), 'nothing of that job is on it' );
		$this->assertSame( array(), ZDZ_Price_Book_Packages::unsaid( array_merge( array( self::line( 'Outdoor lighting for you to put up' ) ), $lines ), 'diy' ) );
		$this->assertStringContainsString( 'write the line "Outdoor lighting for you to put up", quantity 1, unit_price 0.00', ZDZ_Price_Book_Packages::prompt_block() );
	}

	public function test_without_it_a_package_is_what_it_was(): void {
		$old = ZDZ_Price_Book_Packages::prompt_block();
		$this->assertArrayNotHasKey( 'alone', ZDZ_Price_Book_Packages::all()[0] );
		$this->assertStringNotContainsString( 'alone', $old );
		$lines = array( self::line( 'Outdoor lighting for you to put up', 1, 70 ), self::line( 'Path light', 2 ) );
		$this->assertSame( array( 'items' => $lines, 'flags' => array() ), ZDZ_Price_Book_Packages::part_by_words( $lines, 'diy, by himself' ) );
		$this->assertSame( 80.0, ZDZ_Price_Book_Packages::apply( $lines )['items'][0]['unit_price'], 'a line of its name is one more way to say the job' );
	}

	public function test_what_is_refused_of_it(): void {
		$with = static function ( $alone, array $part = array() ): array {
			$x = ZDZ_Price_Book_Packages::clean( array( array( 'name' => 'Job', 'parts' => array( array( 'name' => 'A', 'price' => 10 ) + $part ), 'alone' => $alone ) ) );
			return array( count( $x[0] ), count( $x[1] ) );
		};
		$this->assertSame( array( 1, 0 ), $with( array( 'name' => '', 'words' => '', 'share' => '', 'rest' => '', 'always' => '' ) ), 'the empty boxes of the page' );
		$this->assertSame( array( 1, 0 ), $with( array( 'name' => 'Job for you', 'share' => 0 ) ), 'a share of nothing: they pay nothing for the work or the parts' );
		$this->assertSame( array( 1, 0 ), $with( array( 'name' => 'Job for you' ), array( 'alone' => 4 ) ) );
		$this->assertSame( array( 0, 1 ), $with( array( 'name' => 'Job for you' ) ), 'neither a share nor a price' );
		$this->assertSame( array( 0, 1 ), $with( array( 'share' => 50 ) ), 'no name' );
		$this->assertSame( array( 0, 1 ), $with( null, array( 'alone' => 4 ) ), 'a price on a part, and no line to carry it' );
		$this->assertSame( array( 0, 1 ), $with( array( 'name' => 'Job for you', 'share' => 150 ) ) );
		$this->assertSame( array( 0, 1 ), $with( array( 'name' => 'Job for you', 'share' => 'half' ) ) );
		$this->assertSame( array( 0, 1 ), $with( array( 'name' => 'Job for you', 'share' => 50, 'rest' => 'job for you' ) ) );
		$this->assertSame( array( 0, 1 ), $with( array( 'name' => 'Job for you', 'share' => 50, 'always' => 'B' ) ) );
		self::with_alone( array( 'always' => 'Path light' ) );
		$kept = ZDZ_Price_Book_Packages::all();
		$this->assertSame( array( 'path' ), $kept[0]['alone']['always'] );
		$this->assertSame( array( $kept, array() ), ZDZ_Price_Book_Packages::clean( $kept ), 'what is kept reads the same again' );
	}

	public function test_the_form_of_the_page(): void {
		$form = array(
			array( 'id' => '', 'name' => 'Outdoor lighting', 'words' => 'garden lights, lights outside', 'parts' => array( array( 'id' => '', 'name' => 'Path light', 'words' => 'walkway light', 'price' => '1,040.50', 'alone' => '' ), array( 'name' => '', 'words' => '', 'price' => '', 'alone' => '' ) ), 'alone' => array( 'name' => 'Lights for you', 'text' => '', 'words' => 'diy, by himself', 'share' => '37.5', 'rest' => '', 'always' => 'path light' ), 'sizes' => array( array( 'of' => '', 'short' => '', 'part' => '' ) ), 'extras' => array( array( 'name' => '', 'each' => '' ) ), 'leave_out' => array( array( 'words' => 'ladder', 'note' => '' ) ) ),
			array( 'id' => 'old', 'name' => 'Old job', 'parts' => array( array( 'name' => 'A', 'price' => '1' ) ), 'remove' => '1' ),
			array( 'id' => '', 'name' => '', 'parts' => array( array( 'name' => '' ) ) ),
		);
		list( $ok, $bad ) = ZDZ_Price_Book_Packages::clean( ZDZ_Price_Book_Admin::typed_packages( $form ) );
		$this->assertSame( array(), $bad );
		$this->assertCount( 1, $ok, 'the empty one at the end and the one ticked for removal are gone' );
		$this->assertSame( array( 'garden lights', 'lights outside' ), $ok[0]['words'] );
		$this->assertSame( array( 1, 1040.5 ), array( count( $ok[0]['parts'] ), $ok[0]['parts']['path-light']['price'] ) );
		$this->assertSame( array( array( 'words' => array( 'ladder' ), 'note' => '' ) ), $ok[0]['leave_out'] );
		$this->assertSame( array( 'name' => 'Lights for you', 'text' => '', 'words' => array( 'diy', 'by himself' ), 'share' => 37.5, 'rest' => '', 'always' => array( 'path-light' ) ), $ok[0]['alone'] );
		$form[0]['parts'][0]['price'] = 'forty';
		$this->assertStringContainsString( 'the price of "Path light" is no amount', ZDZ_Price_Book_Packages::clean( ZDZ_Price_Book_Admin::typed_packages( $form ) )[1][0], 'a price that is no amount is said, never read as 0' );
	}
}
