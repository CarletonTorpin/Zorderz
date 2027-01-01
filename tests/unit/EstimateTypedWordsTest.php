<?php
/**
 * Estimates, typed without an Ai: whose it is, how many of what, and what is left out (ZEST_Typed_Estimate); money off stays
 * below zero; an estimate kept here fills its sale form; and it becomes one invoice, however often that is pressed.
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
final class EstimateTypedWordsTest extends TestCase {

	protected function setUp(): void {
		foreach ( array( 'catalog', 'engine', 'dashboard', 'doc-renderer' ) as $f ) {
			require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-' . $f . '.php';
		}
		$GLOBALS['zdz_test_options'] = array();
		$GLOBALS['zdz_test_filters'] = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'] );
	}

	private static function read( string $text ): array {
		return ZEST_Typed_Estimate::read( $text, static function ( string $w ): bool {
			return 1 === preg_match( '/lamp|shelf|rug|bench|answer sheet/i', $w );
		} );
	}

	/** "3 lamp" for each phrase; "? lamp" when the quantity could not be read. */
	private static function phrases( string $text ): array {
		return array_map( static function ( $p ) { return ( null === $p['qty'] ? '?' : $p['qty'] ) . ' ' . $p['words']; }, self::read( $text )['phrases'] );
	}

	public function test_the_customer_typed_above_the_items_is_kept(): void {
		$r = self::read( "Avery O'Example, avery@example.com, 555-555-0199, 14 Rug Street, Exampleton, ND, 58102\n3 lamps" );
		$this->assertSame( array( 'name' => "Avery O'Example", 'email' => 'avery@example.com', 'phone' => '555-555-0199', 'street' => '14 Rug Street', 'city' => 'Exampleton', 'state' => 'ND', 'zip' => '58102' ), $r['customer'], 'an item word in the address is no item' );
		$this->assertCount( 1, $r['phrases'] );
		$this->assertSame( array(), $r['left'] );

		$r = self::read( "Zoë Example\nzoe@example.com\n(555) 555-0199\n14 Rug Street, Exampleton, ND 58102\n3 lamps" );
		$this->assertSame( array( 'name' => 'Zoë Example', 'email' => 'zoe@example.com', 'phone' => '(555) 555-0199', 'street' => '14 Rug Street', 'city' => 'Exampleton', 'state' => 'ND', 'zip' => '58102' ), $r['customer'], 'one thing on a line' );

		$r = self::read( "Example School, attn A. Reed, 12 Hill Road, Unit 4, Exampleton, ND, 58102-1234\n1 lamp" );
		$this->assertSame( array( 'Example School, attn A. Reed', '12 Hill Road, Unit 4', 'Exampleton', 'ND', '58102-1234', '' ), array( $r['customer']['name'], $r['customer']['street'], $r['customer']['city'], $r['customer']['state'], $r['customer']['zip'], $r['customer']['phone'] ) );

		$this->assertSame( 'late@example.com', self::read( "2 lamps\nlate@example.com" )['customer']['email'], 'an address below the items counts too' );
		$this->assertSame( array_fill_keys( ZEST_Typed_Estimate::FIELDS, '' ), self::read( "10 lamps\n2 shelf" )['customer'], 'nobody is made up' );
	}

	/** What a text comes to: the items with their count and price, and the customer's fields that are filled. */
	private static function both( string $text, ?callable $is_item = null ): array {
		$r = ZEST_Typed_Estimate::read( $text, $is_item ?? static function (): bool { return false; } );
		return array(
			implode( ', ', array_map( static function ( $p ) { return $p['qty'] . ' ' . $p['words'] . ( null === $p['price'] ? '' : ' ' . $p['price'] ); }, $r['phrases'] ) ),
			implode( ' / ', array_filter( $r['customer'], 'strlen' ) ),
			$r['named'],
			$r['left'],
		);
	}

	public function test_the_items_and_the_customer_may_stand_on_one_line(): void {
		$two = '1 TV mount 150, 2 rugs 45';
		foreach ( array(
			'TV mount $150, 2 rugs $45, Avery Example, avery@example.com'          => 'Avery Example / avery@example.com',
			'Avery Example, avery@example.com, TV mount $150, 2 rugs $45'          => 'Avery Example / avery@example.com',
			'Avery Example, TV mount $150, 2 rugs $45, avery@example.com'          => 'Avery Example / avery@example.com',
			'TV mount $150, 2 rugs $45, avery example, avery@example.com'          => 'avery example / avery@example.com',
			'TV mount $150, 2 rugs $45 avery@example.com'                          => 'avery@example.com',
			'TV mount $150, 2 rugs $45, 701-555-0133'                              => '701-555-0133',
			'TV mount $150, 2 rugs $45 701-555-0133'                               => '701-555-0133',
			'Avery Example 701-555-0133 TV mount $150, 2 rugs $45'                 => 'Avery Example / 701-555-0133',
			'TV mount $150, 2 rugs $45, Dr. A. van Example, +44 20 7946 0958'      => 'Dr. A. van Example / +44 20 7946 0958',
			'TV mount $150, 2 rugs $45, Avery Example, 14 Rug Street, Fargo, ND 58102' => 'Avery Example / 14 Rug Street / Fargo / ND / 58102',
			'TV mount $150, 2 rugs $45, Avery Example, Fargo, ND 58102'            => 'Avery Example / Fargo / ND / 58102',
			'tv mount $150, 2 rugs $45, avery example, avery@example.com, 14 example lane, unit 4, fargo, nd 58102' => 'avery example / avery@example.com / 14 example lane, unit 4 / fargo / nd / 58102',
		) as $typed => $who ) {
			$is = self::both( $typed );
			$this->assertSame( array( strtolower( $two ), $who, '', array() ), array( strtolower( $is[0] ), $is[1], $is[2], $is[3] ), $typed );
			$this->assertSame( strtolower( $two ), strtolower( self::both( $typed, static function ( string $w ): bool { return 1 === preg_match( '/tv|rug/i', $w ); } )[0] ), $typed . ' (with a price list)' );
		}
	}

	public function test_on_one_line_a_count_or_the_price_list_says_what_an_item_is(): void {
		$list = static function ( string $w ): bool { return 1 === preg_match( '/tv|rug|bath|lamp/i', $w ); };
		foreach ( array(
			'TV mount, 2 rugs, Avery Example, avery@example.com'                   => array( '1 TV mount, 2 rugs', 'Avery Example / avery@example.com' ),
			'2 rugs, Avery Example, avery@example.com'                             => array( '2 rugs', 'Avery Example / avery@example.com' ),
			'Rug, Avery Example, avery@example.com'                                => array( '1 Rug', 'Avery Example / avery@example.com' ),
			'TV mount $150, 3 hooks, fix the gate, Avery Example, avery@example.com' => array( '1 TV mount 150, 3 hooks, 1 fix the gate', 'Avery Example / avery@example.com' ),
			'Avery Example, avery@example.com, 14 Rug Street, Bath, ME 04530'      => array( '', 'Avery Example / avery@example.com / 14 Rug Street / Bath / ME / 04530' ),
			"Lamp World, info@example.com\n2 rugs"                                => array( '2 rugs', 'Lamp World / info@example.com' ),
			'2 rugs $40, model 12345'                                              => array( '2 rugs 40, 1 model 12345', '' ),
			'2 rugs $40, 10% off, Avery Example, avery@example.com'                => array( '2 rugs 40, 1 10% off', 'Avery Example / avery@example.com' ),
		) as $typed => $is ) {
			$this->assertSame( $is, array_slice( self::both( $typed, $list ), 0, 2 ), $typed );
		}
	}

	public function test_a_name_alone_is_the_customer_only_where_it_is_the_one_name(): void {
		foreach ( array(
			'2 rugs $45, Avery Example'             => array( '2 rugs 45', 'Avery Example' ),
			'Avery Example, 2 rugs $45'             => array( '2 rugs 45', 'Avery Example' ),
			'Customer: Avery Example, 2 rugs $45'   => array( '2 rugs 45', 'Avery Example' ),
			'2 rugs $45 for Avery Example'          => array( '2 rugs 45', 'Avery Example' ),
			"2 rugs \$45\nAvery and Pat Example"  => array( '2 rugs 45', 'Avery and Pat Example' ),
			'2 rugs $45 Avery Example 701-555-0133' => array( '2 rugs 45', 'Avery Example' ),
		) as $typed => $is ) {
			$r = self::both( $typed );
			$this->assertSame( $is, array( $r[0], $r[2] ), $typed );
			$this->assertStringStartsWith( $is[1], $r[1], $typed );
		}
		foreach ( array(
			'2 rugs $45, Drywall Repair'               => '2 rugs 45, 1 Drywall Repair',
			'2 rugs $45, TV Mount'                     => '2 rugs 45, 1 TV Mount',
			'2 rugs $45, swing hung'                   => '2 rugs 45, 1 swing hung',
			'2 rugs $45, Avery'                        => '2 rugs 45, 1 Avery',
			'$40 for Example Paint'                    => '1 Example Paint 40',
			'Avery Example, 2 rugs $45, Pat Example'   => '1 Avery Example, 2 rugs 45, 1 Pat Example',
		) as $typed => $items ) {
			$this->assertSame( array( $items, '', '' ), array_slice( self::both( $typed ), 0, 3 ), $typed );
		}
		$this->assertSame( array( '2 rugs 45, 1 Pat Example', 'Avery Example / avery@example.com', '' ), array_slice( self::both( "Avery Example, avery@example.com\n2 rugs \$45, Pat Example" ), 0, 3 ), 'the customer is known: a second name is told, not taken' );
		$this->assertSame( '', ZEST_Typed_Estimate::read( '24x36, Living Room', static function (): bool { return false; }, null, false )['named'], 'measurements have rooms, not customers' );
	}

	public function test_a_quantity_is_what_was_typed_or_nothing_is_guessed(): void {
		$this->assertSame( array( '3 lamps', '2.5 rugs', '1200 answer sheets', '10 bench' ), self::phrases( "3 lamps\n2.5 rugs, 1,200 answer sheets; 10 x bench" ) );
		$this->assertSame( array( '3 lamps', '10 rug', '4 benches' ), self::phrases( '3x lamps, rug x 10, 4 of benches' ) );
		$this->assertSame( array( '1 8-foot bench', '1 24in shelf', '1 10x20 rug' ), self::phrases( '8-foot bench, 24in shelf, 10x20 rug' ), 'digits that belong to the name' );
		$this->assertSame( array( '? lamps', '? rugs' ), self::phrases( "1,5 lamps\n0 rugs" ), 'read in two ways, or none at all' );
		$this->assertSame( array( '3 widgets' ), self::read( "3 widgets\n4 lamps" )['left'], 'said, not dropped' );
	}

	public function test_money_off_is_a_price_and_never_an_items(): void {
		$ok = ZEST_Dashboard::assess_zero_total( array(
			array( 'description' => 'Lamp', 'unit_price' => 40 ),
			array( 'description' => 'Returning customer', 'unit_price' => -5, 'is_discount' => true ),
		), 7 );
		$this->assertSame( array( true, 'priced' ), array( $ok['allow'], $ok['kind'] ) );
		$this->assertFalse( ZEST_Dashboard::assess_zero_total( array( array( 'description' => 'Lamp', 'unit_price' => 40 ), array( 'description' => 'Rug', 'unit_price' => 0 ) ), 7 )['allow'], 'a forgotten price still stops it' );

		$GLOBALS['zdz_test_filters']['zdz_item_classify'] = static function () { return 'lamp'; };
		$GLOBALS['zdz_test_filters']['zdz_pricing_resolve'] = static function () { return array( 'amount' => 40.0 ); };
		$m = new ReflectionMethod( 'ZEST_Estimate_Engine', 'fill_prices' );
		$m->setAccessible( true );
		$got = $m->invoke( ( new ReflectionClass( 'ZEST_Estimate_Engine' ) )->newInstanceWithoutConstructor(), array(
			array( 'description' => '10% off the lamps', 'unit_price' => -4.0 ),
			array( 'description' => 'Lamp rebate', 'unit_price' => 3.0, 'is_discount' => true ),
		), array() );
		$this->assertSame( array( -4.0, -3.0 ), array_column( $got, 'unit_price' ) );
	}

	public function test_the_sale_form_takes_the_price_and_the_customer_of_an_estimate_kept_here(): void {
		$row = array( 'id' => 7, 'customer_name' => 'Avery Example', 'customer_org' => '', 'customer_street' => '14 Example Lane', 'customer_city' => 'Exampleton', 'customer_state' => 'ND', 'customer_zip' => '58102',
			'items_json' => '[{"description":"Lamp","quantity":3,"unit_price":23.99},{"description":"Repair visit","quantity":0.5,"unit_price":95}]', 'discount_type' => 'none', 'discount_value' => 0, 'tax_amount' => 0, 'shipping_amount' => 0 );
		$doc = ZEST_Sale_Form::own_doc( ZEST_Salesperson::doc_from_row( $row ), $row );
		$this->assertSame( '119.47', $doc['amount'] );
		$f = ZEST_Sale_Form::facts( $doc, array() );
		$this->assertSame( array( 'Avery Example', '14 Example Lane', '58102', '119.47', 0 ), array( $f['prepared'], $f['street'], $f['zip'], $f['contract'], $f['adjust_cents'] ) );
		$this->assertSame( array( 'Lamp', 'Repair visit' ), array_column( $f['items'], 'what' ) );

		$doc = ZEST_Sale_Form::own_doc( ZEST_Salesperson::doc_from_row( $row ), array_merge( $row, array( 'discount_type' => 'percent', 'discount_value' => 10 ) ) );
		$this->assertSame( array( '107.52', '-11.95' ), array( $doc['amount'], $doc['discount_total'] ) );
		$this->assertSame( 0, ZEST_Sale_Form::facts( $doc, array() )['adjust_cents'], 'it adds up' );
	}

	public function test_an_estimate_becomes_one_invoice(): void {
		$was             = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = new class() {
			public $prefix    = 'wp_';
			public $options   = 'wp_options';
			public $insert_id = 0;
			public $est       = array( 5 => array( 'id' => 5, 'customer_name' => 'Avery Example', 'items_json' => '[{"description":"Lamp","quantity":3,"unit_price":23.99}]', 'converted_invoice_id' => 0, 'status' => 'created' ) );
			public $inv       = array();
			public function prepare( $q, ...$a ) { return array( $q, $a ); }
			public function esc_like( $s ) { return addcslashes( (string) $s, '_%\\' ); }
			public function query( $q ) { return 1; }
			public function get_row( $q ) { return $this->est[ (int) $q[1][0] ] ?? null; }
			public function get_var( $q ) { return is_array( $q ) ? ( isset( $this->inv[ (int) $q[1][0] ] ) ? (string) $q[1][0] : null ) : (string) count( $this->inv ); }
			public function insert( $t, $d ) { $this->inv[ $this->insert_id = count( $this->inv ) + 1 ] = $d; return 1; }
			public function update( $t, $d, $w ) { $this->est[ (int) $w['id'] ] = $d + $this->est[ (int) $w['id'] ]; return 1; }
		};
		try {
			$first = ZEST_Doc_Renderer::convert_estimate_to_invoice( 5 );
			$this->assertGreaterThan( 0, $first );
			$this->assertSame( $first, ZEST_Doc_Renderer::convert_estimate_to_invoice( 5 ), 'another tab, another person: the invoice it has' );
			$this->assertCount( 1, $GLOBALS['wpdb']->inv );
			$this->assertSame( 71.97, $GLOBALS['wpdb']->inv[ $first ]['total_amount'] );
			unset( $GLOBALS['wpdb']->inv[ $first ] );
			$this->assertGreaterThan( 0, ZEST_Doc_Renderer::convert_estimate_to_invoice( 5 ), 'its invoice is gone: a new one' );
			$this->assertCount( 1, $GLOBALS['wpdb']->inv );
		} finally {
			$GLOBALS['wpdb'] = $was;
		}
	}
}
