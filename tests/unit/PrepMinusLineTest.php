<?php
/**
 * A line of an invoice with a quantity below 0 (ZPREP_Minus), and what the job check makes of it (ZPREP_Match): a piece taken
 * off, only money given back, or a person is asked. Whatever the answer, no job is cut short without a question. Every name,
 * number and size here is made up.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/prep-match-doubles.php';

final class PrepMinusLineTest extends ZPrepMatch_Case {

	protected function setUp(): void {
		parent::setUp();
		$this->kinds();
		$this->check_on();
	}

	/** Lines from [ name, description, quantity ]. */
	private static function paper( array $rows ): array {
		return array_map( static function ( $r ) { return array( 'name' => $r[0], 'description' => $r[1], 'qty' => $r[2] ); }, $rows );
	}

	/** "Side panel" sold this often, and more kinds. */
	private static function sold( array $pieces ): array {
		$out = array();
		foreach ( $pieces as $name => $qty ) {
			$out[] = array( $name, 'Cut to fit', $qty );
		}
		return $out;
	}

	private static function doc( array $rows, array $over = array() ): array {
		return array_merge( array(
			'est' => null, 'inv' => ZPREP_Match::tally_lines( self::paper( $rows ) ), 'est_number' => '', 'inv_number' => '5001', 'read' => true, 'inv_unread' => false,
			'dates' => array( 'inv_created' => '2026-11-10', 'inv_updated' => '2026-11-10 17:00:00' ),
		), $over );
	}

	/** The check of an invoice that sells $pieces and has $minus lines, against these measurements. */
	private static function check( array $pieces, array $minus, array $measured, ?int $rows = null, array $over = array() ): array {
		return ZPREP_Match::compare( self::doc( array_merge( self::sold( $pieces ), $minus ), $over ), ZPREP_Match::lead_side( array( self::measured( $measured ) ) ), true, $rows, (int) strtotime( '2026-12-10T00:00:00Z' ) );
	}

	private static function says( string $name, string $description, float $qty = -1.0, array $pieces = array( 'Side panel' => 3 ) ): string {
		$read = ZPREP_Minus::read( self::paper( array_merge( self::sold( $pieces ), array( array( $name, $description, $qty ) ) ) ) );
		foreach ( array( 'off', 'money', 'either' ) as $k ) {
			if ( $read[ $k ] ) {
				return $k;
			}
		}
		return '';
	}

	/* ------------------------------------------------------------------ what a line says */

	public function test_a_line_that_says_no_more_than_that_it_is_gone_takes_a_piece_off(): void {
		foreach ( array(
			array( 'Side panel', '' ), array( 'Side panel', 'Cut to fit' ), array( 'Side panels', 'Cut to fit' ), array( 'Side panel', 'removed' ), array( 'Side panel', 'Not needed' ), array( 'Removed', 'Side panel' ),
			array( 'Side panel', "Customer didn\u{2019}t need this one" ), array( 'One side panel less', 'one less' ), array( 'Side panel', 'Cut to fit. Cancelled by the customer' ),
			array( 'Side panel', 'taken off the order' ), array( 'Side panel, custom size', 'no longer needed' ), array( "Side\u{2011}panel", 'dropped' ),
		) as $l ) {
			$this->assertSame( 'off', self::says( $l[0], $l[1] ), $l[0] . ' / ' . $l[1] );
		}
	}

	public function test_money_takes_no_piece_off(): void {
		foreach ( array(
			array( 'Credit', 'Side panel painted by the customer' ), array( 'Refund', 'side panel' ), array( 'Side panel', '10% off' ), array( 'Side panel', "\u{20AC}25 back" ), array( 'Side panel', '25 $ back' ),
			array( 'Side panel', 'billed before' ), array( 'Side panel', 'prebilled' ), array( 'Side panel', 'price adjustment' ), array( 'Side panel', 'courtesy' ), array( 'Side panel', 'free of charge' ), array( 'Side panel', 'NC' ), array( 'Side panel', 'half price' ), array( 'Side panel', 'voucher' ),
			array( 'Down payment', 'Side panel' ), array( 'Prepayment', 'side panels' ), array( 'Pre-payment', 'side panels' ), array( 'Retainer', 'side panel' ), array( 'Retainage', 'side panel' ), array( 'Progress payment 2 of 3', 'Side panel' ), array( 'Trade-in', 'old side panel' ), array( 'Trade in', 'side panel' ),
			array( 'Write-off', 'Side panel' ), array( 'Written off', 'Side panel' ), array( 'Warranty', 'Side panel' ), array( 'Side panel', 'on the house' ), array( 'Side panel', 'overpaid in May' ), array( 'Side panel', 'price reduction' ), array( 'Side panel', 'reduced price' ),
		) as $l ) {
			$this->assertSame( 'money', self::says( $l[0], $l[1] ), $l[0] . ' / ' . $l[1] );
		}
		$this->assertSame( 'money', self::says( 'Side panel', '', -0.5 ), 'half of one is half its price' );
		$this->assertSame( 'money', self::says( 'Side panel', '', -1.5 ) );
	}

	public function test_the_businesss_own_money_sign_may_be_letters(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
		$this->assertSame( 'either', self::says( 'Side panel', '200 kr' ), 'a word of its own, short as it is' );
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'locale' => array( 'currency_sign' => 'kr' ) );
		if ( method_exists( 'ZDZ_Business_Profile', 'flush' ) ) {
			ZDZ_Business_Profile::flush();
		}
		$this->assertSame( 'kr', ZDZ_Business_Profile::sign() );
		$this->assertSame( 'money', self::says( 'Side panel', '200 kr' ) );
		$this->assertSame( 'money', self::says( 'Side panel', 'kr200' ) );
		$this->assertSame( 'either', self::says( 'Side panel', 'krill 200' ) );
	}

	public function test_anything_else_can_be_read_either_way(): void {
		foreach ( array(
			array( 'Credit', 'for one side panel not needed' ), array( 'Side panel', 'price dropped' ), array( 'Side panel', 'charge removed' ), array( 'Side panel', 'no longer charged' ), array( 'Side panel', 'discount removed' ), array( 'Side panel', 'fee returned' ),
			array( 'Side panel', 'paint damage' ), array( 'Side panel', 'painted by the customer' ), array( 'Side panel', 'labor not needed' ), array( 'Side panel', 'trim not needed' ), array( 'Side panel', 'old panel removal by owner' ), array( 'Side panel', 'upcharge removed' ),
			array( 'Scope reduction', '1 Side panel' ), array( 'Side panel', 'reduced from 3 to 2' ), array( 'Reduction', 'Side panel' ), array( 'Side panel', 'warranty, removed' ),
			array( 'Side panel', 'returned for remake' ), array( 'Side panel', 'too small, returned' ), array( 'Side panel', 'dropped frame' ), array( 'Side panel', 'return order' ), array( 'Side panel', 'return trip' ), array( 'Side panel', 'returned customer' ),
			array( 'Side panel', 'removed before the installation' ), array( 'Side panel installation', 'not needed' ), array( 'Panel', 'one removed' ), array( 'Shelf', '' ), array( 'Side panel or table top', '' ), array( 'Side panel', 'removed, table top instead' ),
			array( 'Side panel', "\u{53D6}\u{6D88}" ), array( 'Side panel', "\u{574F}" ), array( 'Desk top', 'removed before the installation' ), array( 'Side panel', "Lack besch\u{00E4}digt" ),
		) as $l ) {
			$this->assertSame( 'either', self::says( $l[0], $l[1], -1.0, array( 'Side panel' => 3, 'Table top' => 2 ) ), $l[0] . ' / ' . $l[1] );
		}
		$this->assertSame( 'either', ZPREP_Minus::says( -1.0, "Side panel \xff", 'side' ), 'what cannot be read is not taken for a plain line' );
	}

	public function test_the_words_of_other_lines_and_of_a_part_of_the_piece_are_not_the_piece(): void {
		$with_trim = array( array( 'Side panel', 'With trim, cut to fit', 3 ), array( 'Labor', 'One day', 1 ) );
		$says      = static function ( array $minus ) use ( $with_trim ): string {
			$read = ZPREP_Minus::read( self::paper( array_merge( $with_trim, array( $minus ) ) ) );
			return $read['off'] ? 'off' : ( $read['either'] ? 'either' : 'money' );
		};
		$this->assertSame( 'either', $says( array( 'Side panel', 'Labor', -1 ) ), 'the labor has a line of its own: that is no word of the piece' );
		$this->assertSame( 'either', $says( array( 'Side panel', 'trim not needed', -1 ) ), 'only the trim' );
		$this->assertSame( 'off', $says( array( 'Side panel', 'With trim, cut to fit', -1 ) ) );
		$this->assertSame( 'off', $says( array( 'Side panel', 'With trim, cut to fit. Removed', -1 ) ), 'its whole description, and gone' );
	}

	public function test_words_of_money_or_of_taking_off_in_a_products_own_name_say_nothing(): void {
		$GLOBALS['zdz_test_options'][ ZPREP_Kinds::OPT ] = ZPREP_Kinds::clean_kinds( array( array( 'key' => 'free', 'label' => 'Free-standing panel' ), array( 'key' => 'leaf', 'label' => 'Drop leaf' ) ) );
		foreach ( array( array( 'Free-standing panel', 'off' ), array( 'Free-standing panel, removed', 'off' ), array( 'Credit, free-standing panel', 'money' ), array( 'Drop leaf', 'off' ), array( 'Drop leaf, paint damage', 'either' ) ) as $l ) {
			$this->assertSame( $l[1], self::says( $l[0], '', -1.0, array( 'Free-standing panel' => 3, 'Drop leaf' => 2 ) ), $l[0] );
		}
	}

	public function test_lines_that_speak_of_no_piece_are_passed_over(): void {
		foreach ( array( array( 'Discount', 'Autumn offer' ), array( 'Discount', '5% on every side panel' ), array( 'Side panel installation', 'Two people' ), array( 'Deposit', 'Paid by card' ), array( 'Labor', 'half a day less' ), array( 'Total of 2 panels', '' ) ) as $l ) {
			$this->assertSame( '', self::says( $l[0], $l[1] ), $l[0] );
		}
		$this->assertSame( array( 'total' => 3, 'types' => array( 'side' => 3 ), 'bundle' => false ), ZPREP_Match::tally_lines( self::paper( array( array( 'Side panel', '', 3 ), array( 'Discount', 'Autumn offer', -1 ) ) ) ), 'and nothing is noted of them' );
		$this->assertSame( '', ZPREP_Minus::says( 1.0, 'Side panel removed' ) );
		$this->assertSame( '', ZPREP_Minus::says( -0.4, 'Side panel removed' ) );
	}

	/** Lines with prices, [ name, description, quantity, price ], beside three side panels at 80.00: what the last one says. */
	private static function says_at( string $words, string $more, $qty, $price, array $sold = array( array( 3, 80 ) ), string $code = 'USD' ): string {
		$line  = static function ( string $n, string $d, $q, $p, string $c ): array { return array( 'name' => $n, 'description' => $d, 'qty' => (string) $q, 'unit_cost' => array( 'amount' => number_format( $p, 2, '.', '' ), 'code' => $c ) ); };
		$lines = array( $line( $words, $more, $qty, $price, $code ) );
		foreach ( $sold as $s ) {
			$lines[] = $line( 'Side panel', 'Cut to fit', $s[0], $s[1], 'USD' );
		}
		$read = ZPREP_Minus::read( $lines );
		return $read['off'] ? 'off ' . $read['off'][0]['qty'] : ( $read['money'] ? 'money' : ( $read['either'] ? 'either ' . $read['either'][0]['qty'] : '' ) );
	}

	public function test_a_price_that_is_not_the_piece_s_takes_no_piece_off(): void {
		$this->assertSame( 'money', self::says_at( 'Side panel', '', 3, -3 ), 'three off each' );
		$this->assertSame( 'money', self::says_at( 'Side panel', '', 1, -20 ) );
		$this->assertSame( 'money', self::says_at( 'Side panel', 'chip on the edge', 1, -20 ), 'words of its own, and its price is no piece\'s' );
		$this->assertSame( 'off 1', self::says_at( 'Side panel', '', 1, -80 ) );
		$this->assertSame( 'off 1', self::says_at( 'Side panel', '', 1, -79.99 ), 'to the cent' );
		$this->assertSame( 'money', self::says_at( 'Side panel', '', 1, -79.98 ) );
		$this->assertSame( 'off 3', self::says_at( 'Side panel', '', 3, -80 ) );
		$this->assertSame( 'off 1', self::says_at( 'Side panel', '', 1, -95, array( array( 3, 80 ), array( 2, 95 ) ) ), 'sold at two prices: either of them' );
		$this->assertSame( 'either 1', self::says_at( 'Side panel', 'removed', 1, -60 ), 'taken back, less a fee?' );
		$this->assertSame( 'either 2', self::says_at( 'Side panel', '', 1, -160 ), 'the price of two' );
		$this->assertSame( 'money', self::says_at( 'Side panel', '', 1, -190 ), 'more than two cost, and not three' );
		$this->assertSame( 'money', self::says_at( 'Side panel', '', 1, -320 ), 'of more than were sold' );
		$this->assertSame( 'money', self::says_at( 'Panel', '', 1, -20 ), 'the price of no piece on the invoice' );
		$this->assertSame( 'either 1', self::says_at( 'Panel', '', 1, -80 ), 'of one, and it does not say which' );
		$this->assertSame( 'money', self::says_at( 'Prepayment', 'Side panels', 1, -160 ), 'the words come first' );
		$this->assertSame( 'money', self::says_at( 'Side panel', '', 1, -20, array( array( 3, 0 ) ) ), 'its price stands on another line' );
	}

	public function test_a_line_that_only_says_its_amount_is_held_against_one_piece(): void {
		$line = static function ( $qty, string $amount ): array { return array( 'name' => 'Side panel', 'description' => '', 'qty' => $qty, 'amount' => array( 'amount' => $amount ) ); };
		foreach ( array( array( 1, '-80.00', 2 ), array( 3, '-9.00', 3 ), array( 2, '-160.00', 1 ), array( -1, '-80.00', 2 ) ) as $l ) {
			$this->assertSame( $l[2], ZPREP_Match::tally_lines( array( $line( 3, '240.00' ), $line( $l[0], $l[1] ) ) )['total'], $l[0] . ' for ' . $l[1] );
		}
	}

	public function test_two_products_of_no_known_kind_have_a_price_each(): void {
		$GLOBALS['zdz_test_options'][ ZPREP_Kinds::OPT ] = array();
		$line = static function ( string $n, string $d, $q, $p ): array { return array( 'name' => $n, 'description' => $d, 'qty' => $q, 'unit_cost' => array( 'amount' => (string) $p, 'code' => 'USD' ) ); };
		$sold = array( $line( 'Front board', '[12" x 24"]', 3, 48 ), $line( 'Back board', '[20" x 10"]', 2, 30 ) );
		$left = static function ( array $minus ) use ( $sold ): int { return ZPREP_Match::tally_lines( array_merge( $sold, array( $minus ) ) )['total']; };
		$this->assertSame( 5, $left( $line( 'Front board', '', 1, -30 ) ), 'a back board\'s price is no front board' );
		$this->assertSame( 4, $left( $line( 'Back board', '', 1, -30 ) ) );
	}

	public function test_a_quantity_below_nothing_at_another_price_contradicts_itself(): void {
		$this->assertSame( 'off 1', self::says_at( 'Side panel', '', -1, 80 ) );
		$this->assertSame( 'either 1', self::says_at( 'Side panel', '', -1, 20 ), 'the quantity says a piece, the price does not' );
		$this->assertSame( 'either 1', self::says_at( 'Side panel', 'removed', -1, 60 ) );
		$this->assertSame( 'money', self::says_at( 'Credit', 'Side panel', -1, 20 ) );
		$this->assertSame( 'off 1', self::says_at( 'Side panel', '', -1, 80, array( array( 3, 80 ) ), 'EUR' ), 'two currencies are not held against each other' );
		$this->assertSame( 'off 1', self::says_at( 'Side panel', '', -1, 20, array( array( 3, 20 ) ) ) );
	}

	public function test_a_reduction_is_of_pieces_or_of_the_price(): void {
		$this->assertSame( 'either 1', self::says_at( 'Scope reduction', '1 Side panel', -1, 80 ) );
		$this->assertSame( 'money', self::says_at( 'Reduced', 'Side panel', 3, -8 ) );
		$this->assertSame( 'money', self::says_at( 'Reduced, credit', 'Side panel', 3, -8 ) );
		$this->assertSame( 'money', self::says_at( 'Price reduction', 'Side panel', 3, -8 ) );
		$this->assertSame( 'either 1', self::says_at( 'Reduced, credit', 'Side panel', -1, 80 ) );
	}

	public function test_a_price_below_nothing_gives_as_much_back(): void {
		$line = static function ( string $words, array $price ): array { return array( 'name' => $words, 'description' => '', 'qty' => '1' ) + $price; };
		$sold = array( 'name' => 'Side panel', 'description' => '', 'qty' => '3', 'unit_cost' => array( 'amount' => '80.00', 'code' => 'USD' ), 'amount' => array( 'amount' => '240.00' ) );
		foreach ( array( array( 'unit_cost' => array( 'amount' => '-25.00' ) ), array( 'rate' => -25 ), array( 'amount' => array( 'amount' => '-25.00' ) ) ) as $price ) {
			$this->assertSame( array( 'side' => 3 ), ZPREP_Match::tally_lines( array( $sold, $line( 'Credit, side panel scratched', $price ) ) )['types'], 'a credit is not a fourth piece' );
			$this->assertSame( array( 'side' => 2 ), ZPREP_Match::tally_lines( array( $sold, $line( 'Side panel, removed', $price ) ) )['types'] );
		}
		$free = ZPREP_Match::tally_lines( array( $sold, $line( 'Side panel', array( 'unit_cost' => array( 'amount' => '0.00' ) ) ) ) );
		$this->assertSame( array( 'total' => 4, 'types' => array( 'side' => 4 ), 'bundle' => false ), $free, 'one that costs nothing is a piece' );
	}

	public function test_a_ready_made_unit_taken_off_is_no_piece_of_the_cut(): void {
		$this->catalog( array( 'ready' => array( 'panels', 'Ready frame', array( 'is_fabricated' => false ) ) ) );
		$this->assertSame( '', self::says( 'Ready frame', 'one unit removed' ) );
		$this->assertSame( 'either', self::says( 'One unit', 'removed' ), 'and one that does not say what may be a piece' );
	}

	public function test_a_shop_that_has_named_no_kinds_knows_a_piece_by_the_line_that_sold_it(): void {
		$GLOBALS['zdz_test_options'][ ZPREP_Kinds::OPT ] = array();
		$rows = array( array( 'Front board', '[12" x 24"]', 3 ), array( 'Back board', '[20" x 10"]', 2 ) );
		$left = static function ( array $minus ) use ( $rows ): array { return array_column( ZPREP_Match::cut_pieces_of_lines( self::paper( array_merge( $rows, array( $minus ) ) ) ), 'qty', 'index' ); };
		$this->assertSame( array( 0 => 2, 1 => 2 ), $left( array( 'Front board', '', -1 ) ), 'the one it names, not the last one' );
		$this->assertSame( array( 0 => 3, 1 => 1 ), $left( array( 'Back board', 'removed', -1 ) ) );
		$this->assertSame( array( 0 => 3, 1 => 2 ), $left( array( 'Credit', 'Back board', -1 ) ) );
	}

	public function test_a_line_that_does_not_say_which_piece_takes_none_off(): void {
		$rows = array( array( 'Side panel', '', 5 ), array( 'Front board', '[12" x 24"]', 3 ), array( 'Panel', 'one removed', -1 ) );
		$t    = ZPREP_Match::tally_lines( self::paper( $rows ) );
		$this->assertSame( array( array( 'other' => 3, 'side' => 5 ), true ), array( $t['types'], $t['minus']['ask'] ), 'not off the board, whose kind has no name either' );
		$rows[2] = array( 'Front board', 'removed', -1 );
		$this->assertSame( array( 'other' => 2, 'side' => 5 ), ZPREP_Match::tally_lines( self::paper( $rows ) )['types'] );
	}

	public function test_another_language_asks_and_may_answer_for_itself(): void {
		$GLOBALS['zdz_test_options'][ ZPREP_Kinds::OPT ] = ZPREP_Kinds::clean_kinds( array( array( 'key' => 'side', 'label' => 'Seitenteil', 'words' => array( 'Seitenteil' ) ) ) );
		$sold = array( 'Seitenteil' => 3 );
		$this->assertSame( 'off', self::says( 'Seitenteil', '', -1.0, $sold ) );
		$this->assertSame( 'either', self::says( 'Seitenteil', 'Gutschrift', -1.0, $sold ) );
		$GLOBALS['zdz_test_filters']['zprep_minus_says'] = static function ( $says, $text ) { return false !== stripos( $text, 'gutschrift' ) ? 'money' : ( false !== stripos( $text, 'unklar' ) ? 'no such answer' : $says ); };
		$this->assertSame( 'money', self::says( 'Seitenteil', 'Gutschrift', -1.0, $sold ) );
		$this->assertSame( 'either', self::says( 'Seitenteil', 'unklar', -1.0, $sold ), 'only one of the three' );
	}

	/* ------------------------------------------------------------------ which line it comes off */

	public function test_it_comes_off_the_row_of_its_color_and_size_first(): void {
		$GLOBALS['zdz_test_options'][ ZPREP_Colors::OPT ] = array( 'colors' => array( 'grey' => array( 'graphite' ), 'white' => array( 'white' ) ) );
		$rows = array( array( 'Side panel', 'Grey [12" x 24"]', 2 ), array( 'Side panel', 'White [12" x 24"]', 2 ), array( 'Side panel', 'Grey [30" x 40"]', 2 ), array( 'Side panel', 'White [30" x 40"]', 2 ) );
		$left = static function ( string $words, int $qty = -1 ) use ( $rows ): array { return array_column( ZPREP_Match::cut_pieces_of_lines( self::paper( array_merge( array( array( 'Side panel', $words, $qty ) ), $rows ) ) ), 'qty', 'index' ); };
		$this->assertSame( array( 1 => 1, 2 => 2, 3 => 2, 4 => 2 ), $left( 'graphite [12" x 24"]' ), 'color and size, whatever the color is called' );
		$this->assertSame( array( 1 => 2, 2 => 2, 3 => 1, 4 => 2 ), $left( 'grey' ), 'the last of its color' );
		$this->assertSame( array( 1 => 2, 2 => 1, 3 => 2, 4 => 2 ), $left( '[12" x 24"]' ), 'the last of its size' );
		$this->assertSame( array( 1 => 2, 2 => 2, 3 => 2, 4 => 1 ), $left( '' ), 'else the last' );
		$this->assertSame( array( 1 => 2, 2 => 1, 3 => 2 ), $left( 'white [30" x 40"]', -3 ), 'and what is more than that row has, from the next best' );
		$this->assertSame( array(), $left( '', -20 ), 'never below none' );
	}

	public function test_the_card_and_the_check_count_alike(): void {
		$paper = self::paper( array( array( 'Side panel', '[12" x 12"]', 4 ), array( 'Table top', '[36" x 24"]', 2 ), array( 'Side panel', 'removed', -1 ), array( 'Credit', 'Table top scratched', -1 ) ) );
		$this->assertSame( array( 'side' => 3, 'top' => 2 ), ZPREP_Match::tally_lines( $paper )['types'] );
		require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/prep/includes/class-zprep-queue.php';
		$this->assertSame( 5, ZPREP_Queue::sold_area( $paper )['pieces'] );
	}

	/* ------------------------------------------------------------------ the check of the job */

	public function test_a_piece_taken_off_and_measured_without_it_says_nothing(): void {
		foreach ( array(
			array( array( 'Side panel' => 3 ), array( 'Side panel' => 2 ) ),
			array( array( 'Base panel' => 4, 'Side panel' => 3 ), array( 'Base panel' => 4, 'Side panel' => 2 ) ),
		) as $case ) {
			$c = self::check( $case[0], array( array( 'Side panel', 'removed', -1 ) ), $case[1] );
			$this->assertSame( array( ZPREP_Match::MATCHED, array(), array(), array() ), array( $c['answer'], $c['codes'], $c['diffs'], $c['follows'] ) );
		}
	}

	public function test_a_count_is_never_followed_where_a_line_is_below_nothing(): void {
		$c = self::check( array( 'Side panel' => 3 ), array( array( 'Side panel', '', -1 ) ), array( 'Side panel' => 3 ) );
		$this->assertSame( array( ZPREP_Match::DIFFERS, array( 'count' ), array(), array(), 0, 3 ), array( $c['answer'], $c['codes'], $c['plan'], $c['add'], $c['sheet'], $c['want'] ) );
		$this->assertSame( array( 'The invoice has a line "Side panel" that gives something back. Was a piece taken off, or is it only money? If you release now, the job is made with 3 × Side panel.' ), $c['diffs'] );
		foreach ( array( 'newer', 'billing', 'office' ) as $decide ) {
			$this->check_on( array( 'decide' => $decide ) );
			$this->assertSame( array( 'count' ), self::check( array( 'Side panel' => 5 ), array( array( 'Side panel', '', -1 ) ), array( 'Side panel' => 2 ) )['codes'], $decide );
		}
	}

	public function test_money_given_back_leaves_the_count_and_hides_no_piece(): void {
		$credit = array( array( 'Credit', 'Side panel painted by the customer', -1 ) );
		$this->assertSame( ZPREP_Match::MATCHED, self::check( array( 'Side panel' => 3 ), $credit, array( 'Side panel' => 3 ) )['answer'] );
		$c = self::check( array( 'Side panel' => 3 ), $credit, array( 'Side panel' => 2 ) );
		$this->assertSame( array( array( 'count' ), array() ), array( $c['codes'], $c['plan'] ), 'a piece that nobody measured would be hidden behind the money' );
		$this->assertStringEndsWith( 'If you release now, the job is made with 2 × Side panel. For 3, correct the measurements.', $c['diffs'][0] );
	}

	public function test_a_line_that_can_be_read_either_way_asks_whatever_the_counts_are(): void {
		foreach ( array( 'Side panel, paint damage', 'Credit for one side panel not needed', 'Side panel, price dropped', 'Side panel, labor not needed', 'Panel, one removed', 'Side panel, removed before the installation' ) as $words ) {
			foreach ( array( 2, 3 ) as $measured ) {
				$c = self::check( array( 'Side panel' => 3 ), array( array( $words, '', -1 ) ), array( 'Side panel' => $measured ) );
				$this->assertSame( array( array( 'count' ), array() ), array( $c['codes'], $c['plan'] ), $words . ', ' . $measured );
				$this->assertStringContainsString( 'If you release now, the job is made with ' . $measured . ' × Side panel', $c['diffs'][0] );
			}
		}
	}

	public function test_what_is_short_of_another_kind_is_covered_while_a_person_is_asked(): void {
		$courtesy = array( array( 'Courtesy credit', 'Side panel', -1 ) );
		$c        = self::check( array( 'Side panel' => 5, 'Base panel' => 9 ), $courtesy, array( 'Side panel' => 5 ) );
		$this->assertSame( array( array( 'count' ), array( 'base' => 9 ), 14 ), array( $c['codes'], $c['add'], $c['want'] ) );
		$this->assertStringEndsWith( 'Billed and not in the measurements: 9 × Base panel. Added at the standard size, to be trimmed on site. If you release now, the job is made with 5 × Side panel.', $c['diffs'][0] );
		$c = self::check( array( 'Side panel' => 5, 'Base panel' => 9 ), $courtesy, array( 'Base panel' => 9 ) );
		$this->assertSame( array( 'side' => 5 ), $c['add'], 'money takes none off, so all five are added' );
		$c = self::check( array( 'Side panel' => 5, 'Base panel' => 9 ), array( array( 'Side panel', 'removed', -1 ) ), array( 'Base panel' => 9 ) );
		$this->assertSame( array( 'side' => 4 ), $c['add'], 'four are sure' );
		$this->assertStringContainsString( 'the job is made with 4 × Side panel. For 5, correct the measurements.', $c['diffs'][0] );
		$c = self::check( array( 'Side panel' => 5, 'Base panel' => 9 ), array( array( 'Panel', 'one removed', -1 ) ), array( 'Base panel' => 9 ) );
		$this->assertSame( array( 'side' => 5 ), $c['add'], 'one of which kind? Every kind is covered' );
		$this->check_on( array( 'decide' => 'office' ) );
		$this->assertSame( array(), self::check( array( 'Side panel' => 5, 'Base panel' => 9 ), $courtesy, array( 'Side panel' => 5 ) )['add'], 'nothing where the office settles every difference' );
		$this->check_on( array( 'cover' => false ) );
		$c = self::check( array( 'Side panel' => 5, 'Base panel' => 9 ), $courtesy, array( 'Side panel' => 5 ) );
		$this->assertSame( array( array(), 0, 5 ), array( $c['add'], $c['sheet'], $c['want'] ), 'nothing where the business does not want it' );
		$this->assertStringContainsString( 'the job is made with 5 × Side panel. For 9 × Base panel, correct the measurements.', $c['diffs'][0] );
	}

	public function test_a_kind_measured_in_one_size_gets_the_spare_sheet_and_never_another_count(): void {
		$minus = array( array( 'Side panel', 'removed', -1 ) );
		$c     = self::check( array( 'Side panel' => 5 ), $minus, array( 'Side panel' => 2 ) );
		$this->assertSame( array( array(), 0, 2 ), array( $c['plan'], $c['sheet'], $c['want'] ), 'no spare sheet is set up' );
		$this->assertStringContainsString( 'the job is made with 2 × Side panel. For 5, correct the measurements.', $c['diffs'][0] );
		$this->spare_sheet();
		$c = self::check( array( 'Side panel' => 5 ), $minus, array( 'Side panel' => 2 ) );
		$this->assertSame( array( array(), 2, 2 ), array( $c['plan'], $c['sheet'], $c['want'] ) );
		$this->assertStringContainsString( 'the job is made with 2 × Side panel, and the spare sheet goes with it. For 5, correct the measurements.', $c['diffs'][0] );
		foreach ( array( 4, 5 ) as $measured ) {
			$this->assertSame( 0, self::check( array( 'Side panel' => 5 ), array( array( 'Side panel', 'paint damage', -1 ) ), array( 'Side panel' => $measured ) )['sheet'], 'as many as are sure: no sheet for ' . $measured );
		}
	}

	public function test_a_kind_there_is_none_of_is_named(): void {
		$c = self::check( array( 'Shelf' => 3, 'Side panel' => 2 ), array( array( 'Shelf', 'paint damage', -1 ) ), array( 'Side panel' => 2 ) );
		$this->assertSame( array( array(), 0 ), array( $c['add'], $c['sheet'] ), 'a shelf has to be measured' );
		$this->assertStringContainsString( 'the job is made with no Shelf. For 3, correct the measurements.', $c['diffs'][0] );
		$c = self::check( array( 'Shelf' => 3, 'Side panel' => 2 ), array( array( 'Panel', 'one removed', -1 ) ), array( 'Side panel' => 2 ) );
		$this->assertStringEndsWith( 'the job is made with 2 × Side panel, no Shelf. For 3 × Shelf, correct the measurements.', $c['diffs'][0], 'where the line does not say which, every kind that is sold is in question' );
	}

	public function test_a_note_that_only_says_how_many_in_all(): void {
		$lead = ZPREP_Match::lead_side( array( "=== ZDZ Measurements - FULL MEASUREMENTS ===\nEstimate #: 1001\nTotal of 4 panels" ) );
		$this->assertTrue( $lead['tally']['bundle'] );
		$c = ZPREP_Match::compare( self::doc( array_merge( self::sold( array( 'Side panel' => 6 ) ), array( array( 'Side panel', 'removed', -1 ) ) ) ), $lead, true, null, time() );
		$this->assertStringContainsString( 'the job is made with 4 pieces. For 6 pieces, correct the measurements.', $c['diffs'][0], 'not "no Side panel"' );
		$this->spare_sheet();
		$this->assertSame( 1, ZPREP_Match::compare( self::doc( array_merge( self::sold( array( 'Side panel' => 6 ) ), array( array( 'Side panel', 'removed', -1 ) ) ) ), $lead, true, null, time() )['sheet'], 'five are sure' );
		$c = self::check( array( 'Panels, made to fit. Total of 6 panels' => 1 ), array( array( 'Side panel', '', -1 ) ), array( 'Side panel' => 5 ) );
		$this->assertSame( array( 'count' ), $c['codes'] );
		$this->assertStringEndsWith( 'the job is made with 5 × Side panel. For 6 pieces, correct the measurements.', $c['diffs'][0] );
	}

	public function test_what_prep_read_is_what_a_release_cuts(): void {
		$minus = array( array( 'Side panel', '', -1 ) );
		$three = self::check( array( 'Side panel' => 3 ), $minus, array( 'Side panel' => 3 ), 3 );
		$this->assertSame( array( 'count' ), $three['codes'] );
		$two = self::check( array( 'Side panel' => 3 ), $minus, array( 'Side panel' => 3 ), 2 );
		$this->assertSame( array( 'count', 'rows' ), $two['codes'], 'two is the invoice\'s count, and is not taken for the answer' );
		$this->assertStringContainsString( 'If you release now, the job is made with the 2 pieces that Prep read from the notes.', $two['diffs'][0] );
		$this->assertNotSame( $three['release_fp'], $two['release_fp'] );
	}

	public function test_newer_measurements_still_ask_and_nothing_is_added_to_them(): void {
		$this->spare_sheet();
		$old = array( 'dates' => array( 'inv_created' => '2026-11-01', 'inv_updated' => '2026-11-02 10:00:00' ) );
		$c   = self::check( array( 'Side panel' => 5 ), array( array( 'Side panel', 'removed', -1 ) ), array( 'Side panel' => 2 ), null, $old );
		$this->assertSame( array( array( 'count' ), array(), 0 ), array( $c['codes'], $c['add'], $c['sheet'] ) );
		$this->assertStringContainsString( 'The measurements are the newer record', $c['diffs'][0] );
		$this->assertStringContainsString( 'the job is made with 2 × Side panel. For 5, correct the measurements.', $c['diffs'][0] );
		$c = self::check( array( 'Side panel' => 5, 'Base panel' => 9 ), array( array( 'Side panel', 'removed', -1 ) ), array( 'Side panel' => 2 ), null, $old );
		$this->assertSame( array( array( 'base' => 9 ), 0 ), array( $c['add'], $c['sheet'] ), 'their count of a kind they list stands; what they leave out is covered' );
	}

	public function test_a_persons_note_is_the_reason_perhaps_so_nothing_is_added(): void {
		$lead = ZPREP_Match::lead_side( array( self::measured( array( 'Side panel' => 5 ) ), 'She has no room for the base.' ) );
		$c    = ZPREP_Match::compare( self::doc( array_merge( self::sold( array( 'Side panel' => 5, 'Base panel' => 9 ) ), array( array( 'Side panel', '', -1 ) ) ) ), $lead, true, null, time() );
		$this->assertSame( array( array( 'count', 'note' ), array(), 0 ), array( $c['codes'], $c['add'], $c['sheet'] ) );
		$this->assertStringEndsWith( 'the job is made with 5 × Side panel. For 9 × Base panel, correct the measurements.', $c['diffs'][0] );
	}

	public function test_everything_taken_off_is_not_an_invoice_without_pieces(): void {
		$c = self::check( array( 'Side panel' => 1 ), array( array( 'Side panel', 'cancelled', -1 ) ), array( 'Side panel' => 1 ) );
		$this->assertSame( array( ZPREP_Match::CANT, array( 'bill_no_pieces' ), array( 'The invoice has a line "Side panel, cancelled" that gives something back. So no piece is left on it to make. If you release now, the job is made with 1 × Side panel.' ) ), array( $c['answer'], $c['codes'], $c['diffs'] ) );
	}

	/* ------------------------------------------------------------------ the words of the question */

	/** An administrator, who may see what the business sells for. The tests that ask run on their own: others count on that class not being there. */
	private function with_money( bool $may = true ): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-data-permissions.php';
		require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
		ZDZ_Data_Permissions::flush_cache();
		$GLOBALS['zdz_test_user_meta'][ self::ALEX ]['zdz_data_permissions'] = array( 'view_company_revenue' => $may ? 'allow' : 'deny' );
		$GLOBALS['zdz_test_current_user'] = self::ALEX;
	}

	/** The question of an invoice with these lines, [ name, description, quantity, price ]. */
	private static function asked( array $rows, array $measured, string $code = 'USD', bool $estimate = false ): string {
		$tally = ZPREP_Match::tally_lines( array_map( static function ( $r ) use ( $code ) { return array( 'name' => $r[0], 'description' => $r[1], 'qty' => $r[2], 'unit_cost' => array( 'amount' => (string) $r[3], 'code' => $code ) ); }, $rows ) );
		$doc   = array_merge( self::doc( array() ), $estimate ? array( 'est' => $tally, 'inv' => null, 'est_number' => '1001' ) : array( 'inv' => $tally ) );
		$c     = ZPREP_Match::compare( $doc, ZPREP_Match::lead_side( array( self::measured( $measured ) ) ), true, null, (int) strtotime( '2026-12-10T00:00:00Z' ) );
		return implode( ' ', $c['diffs'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_question_says_the_line_first_and_then_what_a_release_does(): void {
		$this->with_money();
		$twelve = array( 'Side panel', 'Cut to fit', 12, 65 );
		$this->assertSame( 'The invoice has a line "Prepayment, side panels" for -$500.00. Was a piece taken off, or is it only money? If you release now, the job is made with 11 × Side panel. For 12, correct the measurements.', self::asked( array( $twelve, array( 'Prepayment', 'side panels', 1, -500 ) ), array( 'Side panel' => 11 ) ) );
		$this->assertSame( 'The invoice has a line "Side panel, paint damage" for -$65.00. Was a piece taken off, or is it only money? If you release now, the job is made with 12 × Side panel.', self::asked( array( $twelve, array( 'Side panel', 'paint damage', -1, 65 ) ), array( 'Side panel' => 12 ) ) );
		$this->assertSame( 'The invoice has a line "Side panel" for 12 × -$3.00. Was a piece at $65.00 taken off, or is it only money? If you release now, the job is made with 11 × Side panel. For 12, correct the measurements.', self::asked( array( $twelve, array( 'Side panel', '', 12, -3 ) ), array( 'Side panel' => 11 ) ), 'and why, where the price decided' );
		$this->assertStringStartsWith( 'The estimate has a line "Side panel" for -$20.00. Was a piece at $65.00 taken off, or', self::asked( array( $twelve, array( 'Side panel', '', -1, 20 ) ), array( 'Side panel' => 12 ), 'USD', true ) );
		$this->assertStringStartsWith( 'The invoice has the lines "Side panel, removed" for -$130.00 and "Credit, side panel" for -$20.00. 1 more line gives something back. Was', self::asked( array( $twelve, array( 'Side panel', 'removed', -2, 65 ), array( 'Credit', 'side panel', 1, -20 ), array( 'Refund', 'side panel', 1, -5 ) ), array( 'Side panel' => 11 ) ) );
		$this->assertStringStartsWith( 'The invoice has a line "Side panel, paint damage" for -$65.00. Was', self::asked( array( $twelve, array( 'Credit', 'side panel', 1, -20 ), array( 'Side panel', 'paint damage', -1, 65 ) ), array( 'Side panel' => 12 ) ), 'the line that leaves it open, not the one that is clear' );
		$this->assertStringContainsString( 'a piece at $65.00 / $70.00 taken', self::asked( array( $twelve, array( 'Side panel', 'Tall', 2, 70 ), array( 'Side panel', '', 1, -20 ) ), array( 'Side panel' => 11 ) ) );
		$this->assertStringContainsString( ' for -¥6,500. Was', self::asked( array( array( 'Side panel', '', 12, 6500 ), array( 'Side panel', 'paint damage', -1, 6500 ) ), array( 'Side panel' => 12 ), 'JPY' ), 'in the document\'s own currency' );
		$long = self::asked( array( $twelve, array( 'Side panel', str_repeat( 'paint damage on the way ', 9 ), -1, 65 ) ), array( 'Side panel' => 12 ) );
		$this->assertStringContainsString( '…" for', $long );
		$this->assertLessThan( 260, mb_strlen( $long ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_question_is_short(): void {
		$this->with_money();
		$sold = array( array( 'Side panel', 'Cut to fit', 12, 65 ), array( 'Base panel', 'Cut to fit', 3, 80 ) );
		foreach ( array( array( 'Side panel', '', 12, -3 ), array( 'Prepayment', 'side panels', 1, -500 ), array( 'Side panel', 'not needed', -1, 65 ), array( 'Side panel', '', -1, 20 ), array( 'Late delivery', 'side panels', 1, -50 ) ) as $line ) {
			foreach ( array( 1, 2 ) as $kinds ) {
				foreach ( array( 10, 12 ) as $measured ) {
					$said = self::asked( array_merge( array_slice( $sold, 0, $kinds ), array( $line ) ), array_slice( array( 'Side panel' => $measured, 'Base panel' => 3 ), 0, $kinds ) );
					$n    = count( array_filter( explode( ' ', $said ), static function ( $w ) { return '' !== $w && '×' !== $w; } ) );
					$this->assertLessThanOrEqual( 45, $n, $said );
					$this->assertStringNotContainsString( 'minus', $said );
					$this->assertStringNotContainsString( 'as it is', $said );
				}
			}
		}
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_price_is_for_somebody_who_may_see_one(): void {
		$rows = array( array( 'Side panel', '', 12, 65 ), array( 'Side panel', 'less $20 each, paint damage', 1, -20 ) );
		$this->with_money();
		$this->assertStringContainsString( '$20', self::asked( $rows, array( 'Side panel' => 11 ) ) );
		foreach ( array( false, null ) as $who ) {
			$this->with_money( false );
			$GLOBALS['zdz_test_current_user'] = null === $who ? 0 : self::ALEX;
			$said = self::asked( $rows, array( 'Side panel' => 11 ) );
			$this->assertStringContainsString( 'that gives something back. Was a piece taken off, or is it only money?', $said );
			$this->assertDoesNotMatchRegularExpression( '/\$|20|65/', $said );
		}
	}

	public function test_the_words_and_the_price_of_a_line_are_not_kept(): void {
		$doc  = self::doc( array( array( 'Side panel', '', 5 ), array( 'Side panel', 'paint damage by Casey', -1 ) ) );
		$this->assertStringContainsString( 'Casey', json_encode( $doc ) );
		$kept = ZPREP_Match::doc_kept( $doc );
		$this->assertStringNotContainsString( 'Casey', json_encode( $kept ) );
		$this->assertTrue( $kept['inv']['minus']['ask'], 'what is counted is' );
		$c = ZPREP_Match::compare( $kept, ZPREP_Match::lead_side( array( self::measured( array( 'Side panel' => 5 ) ) ) ), true, null, time() );
		$this->assertStringStartsWith( 'The invoice has a line that gives something back. Was a piece taken off', $c['diffs'][0] );
		$this->assertNull( ZPREP_Match::doc_kept( array() )['inv'] );
	}

	/* ------------------------------------------------------------------ a release, and other apps */

	public function test_a_release_stands_while_no_count_changes(): void {
		$this->check_on( array( 'decide' => 'office' ) );
		$release = static function ( array $minus, int $sold = 5 ): string { return self::check( array( 'Side panel' => $sold ), $minus, array( 'Side panel' => 2 ) )['release_fp']; };
		$was     = $release( array( array( 'Credit', 'Side panel scratched', -1 ) ) );
		$this->assertSame( $was, $release( array( array( 'Side panel', 'paint damage', -1 ) ) ), 'the line was worded anew' );
		$this->assertSame( $was, $release( array() ), 'the line is gone, and so is no piece' );
		$this->assertNotSame( $was, $release( array( array( 'Side panel', 'removed', -1 ) ) ), 'now it takes one off' );
		$this->assertNotSame( $was, $release( array( array( 'Credit', 'Side panel scratched', -1 ) ), 6 ) );
		$swap = static function ( array $minus ): array { return self::check( array( 'Side panel' => 3, 'Base panel' => 2 ), $minus, array( 'Side panel' => 2, 'Base panel' => 3 ) ); };
		$with = $swap( array( array( 'Credit', 'Side panel scratched', -1 ) ) );
		$this->assertSame( array( 'kinds' ), $with['codes'], 'as many in all, of other kinds: under the reason such a job always waits for' );
		$this->assertSame( $swap( array() )['release_fp'], $with['release_fp'] );
		$a = self::doc( array( array( 'Side panel', '', 5 ), array( 'Side panel', 'paint damage', -1 ) ) );
		$b = self::doc( array( array( 'Side panel', '', 5 ) ) );
		$this->assertTrue( ZPREP_Match::doc_same( $a, $b ) );
		$this->assertFalse( ZPREP_Match::doc_same( $a, self::doc( array( array( 'Side panel', '', 4 ) ) ) ) );
	}

	public function test_other_apps_get_the_count_and_nothing_more(): void {
		$t = ZPREP_Match::read_lines_tally( null, self::paper( array( array( 'Side panel', '', 5 ), array( 'Side panel', 'removed', -1 ), array( 'Credit', 'Side panel scratched', -1 ) ) ) );
		$this->assertSame( array( 'total' => 4, 'types' => array( 'side' => 4 ), 'bundle' => false ), $t );
	}
}
