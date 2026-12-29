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
