<?php
/**
 * Estimates, typed without an Ai: how many of what, at which price. Sizes are not counts, fractions and thousands are read,
 * a typed price counts, something that is not in the price list goes on with its price, and money coming off is never a charge.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/estimate-stubs.php';

/**
 * In processes of their own: the classes loaded here are ones other tests look for.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class EstimateTypedLinesTest extends TestCase {

	/** id => [ name, the words it is known by, unit words, the price of one or null ]. */
	const ITEMS = array(
		'labor-hour'    => array( 'Labor, per hour', '/\b(?:labor|hours?)\b/i', 'hour', 'hours', 75 ),
		'tv-mount'      => array( 'TV mount', '/\btvs?\b/i', '', '', 150 ),
		'door-install'  => array( 'Interior door install', '/\bdoors?\b/i', 'door', 'doors', 265 ),
		'shelf-install' => array( 'Shelf install', '/\bshel(?:f|ves)\b/i', 'shelf', 'shelves', 75 ),
		'baseboard'     => array( 'Baseboard', '/\bbaseboard\b/i', 'foot', 'feet', 4 ),
		'gutter-guard'  => array( 'Gutter guard, per foot', '/\bgutter guard\b/i', '', '', 9 ),
		'gutter-clean'  => array( 'Gutter cleaning', '/\bgutter cleaning\b/i', '', '', null ),
		'valve'         => array( 'Shut-off valve', '/\bshut-off valve\b/i', '', '', 45 ),
	);

	protected function setUp(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/interface-zest-ai-provider.php';
		foreach ( array( 'catalog', 'engine', 'dashboard', 'doc-renderer' ) as $f ) {
			require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-' . $f . '.php';
		}
		$GLOBALS['zdz_test_options'] = array();
		$GLOBALS['zdz_test_filters'] = array();
		self::price_list( self::ITEMS );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'] );
	}

	private static function price_list( array $items ): void {
		$row = static function ( string $id ) use ( $items ): ?array {
			$i = $items[ $id ] ?? null;
			return $i ? array( 'id' => $id, 'display_name' => $i[0], 'unit_noun_singular' => $i[2], 'unit_noun_plural' => $i[3], 'pricing_scheme_id' => null === $i[4] ? '' : 'price-' . $id ) : null;
		};
		$find = static function ( string $text ) use ( $items ): string {
			foreach ( $items as $id => $i ) {
				if ( preg_match( $i[1], $text ) ) {
					return $id;
				}
			}
			return '';
		};
		$GLOBALS['zdz_test_filters']['zdz_item_match']      = static function ( $v, $text ) use ( $row, $find ) { return $row( $find( (string) $text ) ); };
		$GLOBALS['zdz_test_filters']['zdz_item_classify']   = static function ( $v, $text ) use ( $find ) { return $find( (string) $text ); };
		$GLOBALS['zdz_test_filters']['zdz_item_get']        = static function ( $v, $id ) use ( $row ) { return $row( (string) $id ); };
		$GLOBALS['zdz_test_filters']['zdz_pricing_resolve'] = static function ( $v, $scheme ) use ( $items ) { return array( 'amount' => (float) $items[ substr( (string) $scheme, 6 ) ][4] ); };
	}

	private static function parse( string $text, array $context = array() ): array {
		$ai = new class() implements ZEST_AI_Provider {
			public function is_configured(): bool { return false; }
			public function complete( array $messages, array $opts = array() ): array { throw new LogicException( 'no Ai here' ); }
			public function parse_json( string $text ): ?array { return null; }
		};
		return ( new ZEST_Estimate_Engine( $ai ) )->parse( $text, $context );
	}

	/** "2 x Shelf install @ 75" for every line. */
	private static function lines( string $text ): array {
		return array_map( static function ( $l ) { return $l['quantity'] . ' x ' . $l['description'] . ' @ ' . (float) $l['unit_price']; }, self::parse( $text )['estimate']['line_items'] ?? array() );
	}

	public function test_a_phone_number_or_an_email_before_the_lines_is_none_of_them(): void {
		foreach ( array( '701-555-0133. 2 lamps $41.30', '555-0133. 2 lamps $41.30', '701-555-0133 2 lamps $41.30', '(701) 555-0133: 2 lamps $41.30', '+1 701 555 0133. 2 lamps $41.30', 'Tel. 701-555-0133. 2 lamps $41.30' ) as $typed ) {
			$r = self::parse( $typed );
			$this->assertSame( array( '2 x Lamps @ 41.3' ), self::lines( $typed ), $typed );
			$this->assertStringContainsString( '0133', $r['estimate']['customer']['phone'], $typed );
			$this->assertStringNotContainsString( 'lamps', (string) json_encode( $r['estimate']['customer'] ), $typed );
		}
		$r = self::parse( 'Avery Example, avery@example.com, 701-555-0133. 2 lamps $41.30, 1 shelf' );
		$this->assertSame( array( 'Avery Example', 'avery@example.com', '701-555-0133' ), array( $r['estimate']['customer']['name'], $r['estimate']['customer']['email'], $r['estimate']['customer']['phone'] ) );
		$this->assertSame( array( '2 x Lamps @ 41.3', '1 x Shelf install @ 75' ), self::lines( 'Avery Example, avery@example.com, 701-555-0133. 2 lamps $41.30, 1 shelf' ) );
		$this->assertSame( array( '2 x Lamps @ 41.3' ), self::lines( 'avery@example.com. 2 lamps $41.30' ) );
		$r = self::parse( "Avery Example 701-555-0133 14 Example Lane, Fargo, ND 58102\n2 lamps \$41.30" );
		$this->assertSame( array( 'Avery Example', '14 Example Lane', 'Fargo', '58102' ), array( $r['estimate']['customer']['name'], $r['estimate']['customer']['street'], $r['estimate']['customer']['city'], $r['estimate']['customer']['zip'] ), 'an address after it is still the address' );
		$this->assertSame( array( '1 x Fix the stairs @ 120' ), self::lines( 'fix the stairs $120' ), 'and nothing else is another line' );
	}

	public function test_items_and_the_customer_on_one_line_make_an_estimate(): void {
		foreach ( array( self::ITEMS, array() ) as $list ) {
			self::price_list( $list );
			$r = self::parse( 'TV mount $150, 2 lamps $45, Avery Example, avery@example.com' );
			$this->assertTrue( $r['ok'] );
			$this->assertSame( array( '1 x TV mount @ 150', '2 x Lamps @ 45' ), array_map( static function ( $l ) { return $l['quantity'] . ' x ' . $l['description'] . ' @ ' . (float) $l['unit_price']; }, $r['estimate']['line_items'] ) );
			$this->assertSame( array( 'Avery Example', 'avery@example.com' ), array( $r['estimate']['customer_name'], $r['estimate']['customer_email'] ) );
			$this->assertSame( array(), $r['rejected'] );
			$this->assertStringNotContainsString( 'Read as the customer', implode( ' ', $r['warnings'] ), 'the email address says whose it is' );
		}
	}

	public function test_a_name_that_was_taken_for_the_customer_is_said(): void {
		$r = self::parse( '2 lamps $45, Avery Example' );
		$this->assertSame( array( 'Avery Example', array() ), array( $r['estimate']['customer_name'], $r['rejected'] ) );
		$this->assertStringContainsString( 'Read as the customer: Avery Example. If it is work, type a price after it.', implode( ' ', $r['warnings'] ) );
		$r = self::parse( '2 lamps $45, Living Room', array( 'measure' => true ) );
		$this->assertSame( array( '', array( 'Living Room' ) ), array( $r['estimate']['customer_name'], array_column( $r['rejected'], 'text' ) ), 'a room, where sizes are read' );
	}

	public function test_how_many_of_what(): void {
		foreach ( self::counts() as $c ) {
			$this->assertSame( array( $c[1] ), self::lines( $c[0] ), $c[0] );
		}
	}

	private static function counts(): array {
		$shelf = ' x Shelf install @ 75';
		$labor = ' x Labor, per hour @ 75';
		$tv    = ' x TV mount @ 150';
		$door  = ' x Interior door install @ 265';
		$out   = array();
		foreach ( array(
			'2 shelves' => 2 . $shelf, '3 x shelf' => 3 . $shelf, '3x shelf' => 3 . $shelf, 'shelf' => 1 . $shelf, 'shelf x 3' => 3 . $shelf, 'two shelves' => 2 . $shelf, 'a dozen shelves' => 12 . $shelf, '- 2 shelves' => 2 . $shelf,
			'1.5 hours of labor' => 1.5 . $labor, '1/2 hour of labor' => 0.5 . $labor, '1 1/2 hours of labor' => 1.5 . $labor, '1-1/2 hours labor' => 1.5 . $labor, "2\u{BD} hours labor" => 2.5 . $labor, '24/7 labor' => 1 . $labor,
			'65 inch TV mount' => 1 . $tv, '65" TV mount' => 1 . $tv, '65-inch tv' => 1 . $tv, '3 65 inch TV mounts' => 3 . $tv, '3 x 65-inch TV mount' => 3 . $tv, '3x 65 inch TV mount' => 3 . $tv,
			'24x36 door' => 1 . $door, '24 x 36 door' => 1 . $door, '24 x 36 inch door' => 1 . $door, '24"x36" door' => 1 . $door, 'door 24 x 36' => 1 . $door, '2 24x36 doors' => 2 . $door, '2 x 24x36 doors' => 2 . $door,
			'3 foot shelf' => 1 . $shelf, '5/8 interior door' => 1 . $door,
			'12 feet of baseboard' => '12 x Baseboard @ 4', '12 ft baseboard' => '12 x Baseboard @ 4', '1,200 feet of baseboard' => '1200 x Baseboard @ 4', '40 feet gutter guard' => '40 x Gutter guard, per foot @ 9',
		) as $typed => $line ) {
			$out[ $typed ] = array( (string) $typed, $line );
		}
		return $out;
	}

	public function test_a_typed_price_counts(): void {
		foreach ( array(
			'TV mount $200'                   => '1 x TV mount @ 200',
			'$200 TV mount'                   => '1 x TV mount @ 200',
			'TV mount $0'                     => '1 x TV mount @ 0',
			'fix the stairs $120'             => '1 x Fix the stairs @ 120',
			'Fix the stairs - $1,200.50'      => '1 x Fix the stairs @ 1200.5',
			'fix the stairs for $80'          => '1 x Fix the stairs @ 80',
			'materials: $85'                  => '1 x Materials @ 85',
			'$40 for materials'               => '1 x Materials @ 40',
			'3 hooks at $4 each'              => '3 x Hooks @ 4',
			'3 hooks @ 4'                     => '3 x Hooks @ 4',
			'2 shelves $90'                   => '2 x Shelf install @ 90',
			'2 shelves $90 total'             => '2 x Shelf install @ 45',
			'1/2 day $200'                    => '1 x 1/2 day @ 200',
			'30 feet of rope $45'             => '1 x 30 feet of rope @ 45',
			'30 feet of rope at $2 a foot'    => '30 x Rope @ 2',
			'fix the fence 3 hours at $45/hr' => '3 x Fix the fence @ 45',
			'2 x shut-off valve $50'          => '2 x Shut-off valve @ 50',   // sold here, though its name has "off" in it
		) as $typed => $line ) {
			$this->assertSame( array( $line ), self::lines( $typed ), $typed );
		}
	}

	public function test_what_was_read_as_a_size_or_as_the_price_of_one_is_said(): void {
		$say = static function ( string $t ): string { return implode( ' ', self::parse( $t )['warnings'] ); };
		$this->assertStringContainsString( 'Read as a size, so there is one of each: 65 inch TV mount. For more than one, start with how many.', $say( '65 inch TV mount' ) );
		$this->assertStringContainsString( 'The price is for each one, not for all of them: 2 shelves $90.', $say( '2 shelves $90' ) );
		foreach ( array( '2 shelves $90 each', 'shelf $90', '2 shelves $90 total', '3 65 inch TV mounts' ) as $clear ) {
			$this->assertDoesNotMatchRegularExpression( '/for each one|as a size/', $say( $clear ), $clear );
		}
		$this->assertSame( '65 inch TV mount', self::parse( '65 inch TV mount $200' )['estimate']['line_items'][0]['sub_description'], 'how large stands under the item\'s name' );
		$this->assertStringContainsString( 'No price in your price list: Gutter cleaning.', $say( "2 shelves\ngutter cleaning" ) );
	}

	public function test_what_the_item_is_sold_by_may_stand_behind_it(): void {
		foreach ( array(
			'labor 3 hours'         => '3 x Labor, per hour @ 75',
			'labor: 1 1/2 hrs'      => '1.5 x Labor, per hour @ 75',
			'baseboard 12 ft'       => '12 x Baseboard @ 4',
			'gutter guard 40 feet'  => '40 x Gutter guard, per foot @ 9',
			'shelf 3 ft'            => '1 x Shelf install @ 75',   // a size: shelves are not sold by the foot
		) as $typed => $line ) {
			$this->assertSame( array( $line ), self::lines( $typed ), $typed );
		}
	}

	public function test_a_number_or_a_second_thing_that_was_not_used_is_said(): void {
		$say = static function ( string $t ): string { return implode( ' ', self::parse( $t )['warnings'] ); };
		foreach ( array( 'TV mount 200', '2-3 shelves', '2 rooms 12 ft baseboard', '3 hours labor x 2', 'room 4 TV mount', 'hang 3 or 4 shelves' ) as $t ) {
			$this->assertStringContainsString( 'A number here was not used: ' . $t . '.', $say( $t ), $t );
		}
		$this->assertStringContainsString( 'Only one thing was taken from each of these: TV mount with a door.', $say( 'TV mount with a door' ) );
		foreach ( array( '3 shelves', 'shelf x 3', 'two shelves', '3 65 inch TV mounts', 'TV mount 65"', 'door 24 x 36', '2 2x4 shelves', 'door B12', '5/8 interior door', 'labor 3 hours', 'shelf and bracket', 'TV mount with one bracket', '2 shelves $90 for both', 'shelf (2) $45' ) as $t ) {
			$this->assertDoesNotMatchRegularExpression( '/number here|Only one thing/', $say( $t ), $t );
		}
	}

	/** Two things joined by a word are two items, and one price for two of them is not guessed. Never a wrong total that nobody is told of. */
	public function test_two_things_joined_by_a_word_are_two(): void {
		foreach ( array(
			'3 lamps $45 and a mirror $185'                 => array( '3 x Lamps @ 45', '1 x Mirror @ 185' ),
			'mirror $180, and 4 lamps $40'                  => array( '1 x Mirror @ 180', '4 x Lamps @ 40' ),
			'mirror $180 & 4 lamps $40'                     => array( '1 x Mirror @ 180', '4 x Lamps @ 40' ),
			'mirror $180+4 lamps $40'                       => array( '1 x Mirror @ 180', '4 x Lamps @ 40' ),
			'mirror $180 plus trip charge $40'              => array( '1 x Mirror @ 180', '1 x Trip charge @ 40' ),
			'mirror $180 with a frame $60'                  => array( '1 x Mirror @ 180', '1 x Frame @ 60' ),
			'2 mirrors $180 each and 4 lamps $40 each'      => array( '2 x Mirrors @ 180', '4 x Lamps @ 40' ),
			'2 lamps $20 and a mirror $30 and 3 hooks $4'   => array( '2 x Lamps @ 20', '1 x Mirror @ 30', '3 x Hooks @ 4' ),
			'2 shelves and 3 TV mounts'                     => array( '2 x Shelf install @ 75', '3 x TV mount @ 150' ),
			'mount 2 TVs & hang 3 shelves'                  => array( '2 x TV mount @ 150', '3 x Shelf install @ 75' ),
			'TV mount plus door'                            => array( '1 x TV mount @ 150', '1 x Interior door install @ 265' ),
			'2 shelves and 3 lamps $20 each'                => array( '2 x Shelf install @ 75', '3 x Lamps @ 20' ),
			'24x36 mirrors (5) $40 & 65 inch screens x 2 $700' => array( '5 x 24x36 mirrors @ 40', '2 x 65 inch screens @ 700' ),
			// one thing, although it has such a word
			'supply and hang the mirror $200'               => array( '1 x Supply and hang the mirror @ 200' ),
			'fix the gate $80 and the latch'                => array( '1 x Fix the gate and the latch @ 80' ),
			'2 lamps and shades $45'                        => array( '2 x Lamps and shades @ 45' ),
			'lamp with a shade $45'                         => array( '1 x Lamp with a shade @ 45' ),
			'shelf and bracket'                             => array( '1 x Shelf install @ 75' ),
			// one price that says it is for all of it
			'2 lamps and a mirror $650 total'               => array( '1 x 2 lamps and a mirror @ 650' ),
			'TV mount and 2 shelves $300 for everything'    => array( '1 x TV mount and 2 shelves @ 300' ),
		) as $typed => $lines ) {
			$this->assertSame( $lines, self::lines( $typed ), $typed );
		}
	}

	public function test_one_price_for_two_things_is_not_guessed(): void {
		foreach ( array( 'two lamps 24x36 and a mirror $650', '2 lamps and 1 mirror $185', 'TV mount and 2 shelves $300', 'a lamp and a mirror $90' ) as $typed ) {
			$r = self::parse( $typed );
			$this->assertFalse( $r['ok'], $typed );
			$this->assertSame( '"' . $typed . '": One price for more than one thing. Type a price after each, or "total" after the price when it is for all of it.', $r['error'] );
			$r = self::parse( 'fix the stairs $120, ' . $typed );
			$this->assertSame( array( 'Fix the stairs' ), array_column( $r['estimate']['line_items'], 'description' ) );
			$this->assertSame( array( $typed ), array_column( $r['rejected'], 'text' ), 'and beside something that is read it is named' );
		}
	}

	public function test_a_count_after_a_first_word_counts_and_is_said(): void {
		$say = static function ( string $t ): string { return implode( ' ', self::parse( $t )['warnings'] ); };
		foreach ( array(
			'hang 3 shelves'                 => '3 x Shelf install @ 75',
			'install two doors'              => '2 x Interior door install @ 265',
			'Hang 2 frames $45 each'         => '2 x Hang frames @ 45',
			'hang two frames at $45 each'    => '2 x Hang frames @ 45',
			'Put up 3 signs $20 apiece'      => '3 x Put up signs @ 20',
			'hang 2 24x36 frames $45 each'   => '2 x Hang 24x36 frames @ 45',
		) as $typed => $line ) {
			$this->assertSame( array( $line ), self::lines( $typed ), $typed );
			$this->assertStringContainsString( 'The number is read as how many: ' . $typed . '.', $say( $typed ), $typed );
		}
		foreach ( array( 'Hang 2 frames $90', 'paint the porch and 2 windows $300' ) as $t ) {
			$this->assertSame( 1, self::parse( $t )['estimate']['line_items'][0]['quantity'], $t );
			$this->assertStringContainsString( 'One price for all of it: ' . $t . '. If it is for each one, type "each" after the price.', $say( $t ) );
		}
		foreach ( array( '2 frames hung $45 each', 'Hang the 24x36 sign $45 each', 'Paint the porch $80', '2nd floor sink $90' ) as $t ) {
			$this->assertDoesNotMatchRegularExpression( '/was not used|read as how many|One price for all/', $say( $t ), $t );
		}
	}

	public function test_a_price_without_its_sign_is_asked_for(): void {
		self::price_list( array() );
		foreach ( array( 'mirror 180' => 'If 180 is the price, type it as $180.', '3 lamps 45 each' => 'If 45 is the price, type it as $45.', 'mirror 1,250.50' => 'If 1,250.50 is the price, type it as $1,250.50.' ) as $typed => $says ) {
			$this->assertSame( '"' . $typed . '": ' . $says, self::parse( $typed )['error'] );
		}
		$this->assertStringContainsString( 'type a price after each, like', self::parse( 'mirror' )['error'] );
	}

	public function test_without_a_price_list_nothing_says_that_there_is_one(): void {
		$this->assertSame( 'Read without Ai. Check the quantities and the prices.', self::parse( 'fix the stairs $120' )['warnings'][0] );
		$this->assertSame( 'Read from your price list, without Ai. Check the quantities and the prices.', self::parse( 'fix the stairs $120, 2 shelves' )['warnings'][0] );
	}

	public function test_a_typed_price_in_a_job_at_one_price_is_said_not_to_count(): void {
		foreach ( array( 'price-book', 'price-book-packages' ) as $f ) {
			require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-' . $f . '.php';
		}
		$GLOBALS['zdz_test_options'][ ZDZ_Price_Book_Packages::OPTION ] = array( array( 'id' => 'wall', 'name' => 'Wall unit, installed', 'parts' => array( array( 'id' => 'shelf', 'name' => 'Shelf', 'words' => array( 'shelf install' ), 'price' => 60 ), array( 'id' => 'gutter', 'name' => 'Gutter cleaning', 'price' => 20 ) ) ) );
		$is = self::parse( "3 shelves $90\ngutter cleaning\ndoor" );
		$this->assertSame( array( 'Wall unit, installed 200', 'Shelf install 0', 'Gutter cleaning 0', 'Interior door install 265' ), array_map( static function ( $l ) { return $l['description'] . ' ' . (float) $l['unit_price']; }, $is['estimate']['line_items'] ) );
		$said = implode( ' ', $is['warnings'] );
		$this->assertStringContainsString( 'The price you typed is not used for Shelf install: it is part of a job at one price', $said );
		$this->assertStringNotContainsString( 'No price in your price list', $said, 'the job\'s price has it' );
		$this->assertArrayNotHasKey( 'typed', $is['estimate']['line_items'][1] );
		$this->assertStringNotContainsString( 'The price you typed', implode( ' ', self::parse( '3 shelves $60' )['warnings'] ), 'the same price is no other' );
	}

	public function test_money_coming_off_is_never_a_charge(): void {
		foreach ( self::money_off() as $c ) {
			$this->money_off_is_no_charge( $c[0], $c[1] );
		}
	}

	private function money_off_is_no_charge( string $typed, ?float $put ): void {
		$r = self::parse( "2 shelves\n" . $typed );
		$this->assertSame( array( '2 x Shelf install @ 75' ), array_map( static function ( $l ) { return $l['quantity'] . ' x ' . $l['description'] . ' @ ' . $l['unit_price']; }, $r['estimate']['line_items'] ) );
		$this->assertSame( array( $typed ), array_column( $r['rejected'], 'text' ), 'it is named' );
		$this->assertStringContainsString( 'money coming off', $r['rejected'][0]['reason'] );
		$this->assertSame( $put, $r['rejected'][0]['unit_price'] ?? null, 'put on by the person it is below zero, or has no price' );
		$this->assertSame( null !== $put, ! empty( $r['rejected'][0]['is_discount'] ) );
	}

	private static function money_off(): array {
		return array( array( 'discount $50', -50.0 ), array( '$20 off', -20.0 ), array( 'spring special -$50', -50.0 ), array( 'less $10', -10.0 ), array( 'minus $10', -10.0 ), array( '-$1,250.50', -1250.5 ), array( 'coupon $5', -5.0 ), array( 'shelf $20 off', -20.0 ),
			array( 'gift credit $25', null ), array( 'deposit $100', null ), array( '10% off', null ), array( 'less 10', null ) );
	}

	public function test_what_is_left_out_is_named_with_the_reason(): void {
		$r = self::parse( "TV mount, swing hung, 3 x 7 ft door, materials $40-60, fix the stairs $120" );
		$this->assertSame( array( 'TV mount', 'Fix the stairs' ), array_column( $r['estimate']['line_items'], 'description' ) );
		$this->assertSame( array( 'swing hung' => 'Not in your price list.', '3 x 7 ft door' => 'It is not clear how many. Start with how many, like "3 shelves".', 'materials $40-60' => 'It is not clear what one costs. Type one price after it.' ), array_column( $r['rejected'], 'reason', 'text' ) );
	}

	public function test_a_price_is_enough_without_a_price_list(): void {
		self::price_list( array() );
		$this->assertSame( array( '1 x Fix the stairs @ 120', '1 x Materials @ 40' ), self::lines( "Avery Example, avery@example.com\nfix the stairs $120\nmaterials $40" ) );
		$this->assertSame( 'Avery Example', self::parse( "Avery Example, avery@example.com\nfix the stairs $120" )['estimate']['customer']['name'] );
		$this->assertSame( array( '1 x Materials @ 40' ), self::lines( 'materials $40' ), 'a price above the first item is no customer' );
		$none = self::parse( 'fix the stairs' );
		$this->assertFalse( $none['ok'] );
		$this->assertStringContainsString( 'type a price after each, like "fix the stairs $120"', $none['error'] );
	}

	public function test_the_currency_and_the_numbers_are_the_business_s(): void {
		$GLOBALS['zdz_test_filters'] = array();
		if ( ! function_exists( 'wp_parse_url' ) ) {
			require_once __DIR__ . '/support/url-parts.php';
		}
		if ( ! class_exists( 'ZDZ_Business_Profile', false ) ) {
			require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
		}
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'locale' => array( 'currency' => 'EUR', 'currency_sign' => "\u{20AC}", 'number_format' => '1.234,56' ) );
		ZDZ_Business_Profile::flush();
		foreach ( array( "Regal \u{20AC}1.200,50" => 1200.5, "Regal 40 \u{20AC}" => 40.0, "Regal 40,50\u{20AC}" => 40.5 ) as $typed => $price ) {
			$p = ZEST_Typed_Estimate::phrase( $typed );
			$this->assertSame( array( 'Regal', $price ), array( $p['words'], $p['price'] ), $typed );
		}
		ZDZ_Business_Profile::flush();
	}

	public function test_a_line_without_a_price_is_named_when_it_stops_the_save(): void {
		$r = ZEST_Dashboard::assess_zero_total( array( array( 'description' => 'Shelf install', 'unit_price' => 75 ), array( 'description' => 'Gutter cleaning', 'unit_price' => 0 ), array( 'description' => 'Money off', 'unit_price' => -5 ) ), 7 );
		$this->assertFalse( $r['allow'] );
		$this->assertStringStartsWith( 'No price yet: Gutter cleaning. ', $r['refuse_message'] );
		$this->assertSame( array( array( 'at' => 1, 'name' => 'Gutter cleaning' ) ), $r['lines'] );
	}

	public function test_an_hour_costs_its_rate(): void {
		require_once __DIR__ . '/support/catalog-by-the-hour.php';
		$this->assertSame( 75.0, ZEST_Catalog::resolve_price( 'tutoring', array( 'qty' => 1 ) )['amount'] );
		$this->assertSame( 150.0, ZEST_Catalog::resolve_price( 'tutoring', array( 'hours' => 2 ) )['amount'], 'hours that were given stay' );
		ZEST_Catalog::resolve_price( 'area', array( 'qty' => 1 ) );
		$this->assertArrayNotHasKey( 'hours', end( ZDZ_Item_Engine::$asked ) );
	}
}
