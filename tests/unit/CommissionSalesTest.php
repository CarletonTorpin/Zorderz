<?php
/**
 * "What was sold" (ZCC_Sales): the pieces and the money of every paid invoice, by item, kind, and brand, to the cent; whose
 * sale each was; its CSV; and who may see it. And the search for sales that nobody is named for.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-csv.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-postcode.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-sales.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-rest.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-admin.php';
defined( 'ZCC_APP_ID' ) || define( 'ZCC_APP_ID', 'commission-calculator' );

final class CommissionSalesTest extends TestCase {

	private $billing;

	protected function setUp(): void {
		$this->billing = ZCC_Test_World::set_up();
	}

	protected function tearDown(): void {
		ZCC_Test_World::tear_down();
	}

	private static function january(): array {
		return ZCC_Sales::report( '2026-01-01', '2026-01-31' );
	}

	private static function rest( string $what, array $params, int $uid ) {
		$GLOBALS['zdz_test_current_user'] = $uid;
		$got = call_user_func( array( 'ZCC_REST', $what ), new WP_REST_Request( $params ) );
		return $got instanceof WP_REST_Response ? $got->get_data() : $got;
	}

	/** Goods whose names read well with a number before them. */
	private static function lamps_and_shelves(): void {
		foreach ( array( 'lamp' => 'lamp', 'shelf' => 'shelf' ) as $id => $word ) {
			$GLOBALS['zcc_test_catalog'][ $id ] = array( 'id' => $id, 'display_name' => ucfirst( $id ), 'subtype' => 'home', 'aliases' => array( $word ), 'attributes' => array() );
		}
	}

	/**
	 * Worked out by hand from ZCC_Test_World::january(). Widget A: 1 + 2 + 4 + 1 pieces, 500 + 1800 + 800 + 1100. Widget B:
	 * 4 + 2 + 1, 1200 + 200 + 60. Beside them a discount of 50 and a part nobody knows for 80.
	 */
	public function test_a_month_to_the_cent(): void {
		ZCC_Test_World::january( $this->billing );
		$r = self::january();
		$this->assertSame( array( 'invoices' => 7, 'pieces' => 15, 'sum' => 5690.0 ), $r['total'] );
		$this->assertSame( array( '1013', '1010', '1009', '1008', '1002', '1001', '1003' ), array_column( $r['invoices'], 'number' ), 'the newest first' );
		$this->assertSame( array( array( 'key' => 'widget', 'label' => 'widget' ), array( 'key' => ZCC_Sales::OTHER, 'label' => 'Other' ) ), $r['kinds'] );
		$this->assertSame( array( 15, 5660.0, 7 ), array( $r['by_kind'][0]['pieces'], $r['by_kind'][0]['sum'], $r['by_kind'][0]['jobs'] ) );
		$this->assertSame( array( array( 'label' => 'Widget A', 'pieces' => 8, 'jobs' => 4, 'sum' => 4200.0 ), array( 'label' => 'Widget B', 'pieces' => 7, 'jobs' => 3, 'sum' => 1460.0 ) ), $r['by_kind'][0]['items'] );
		$this->assertSame( array( 0, 30.0, 2 ), array( $r['by_kind'][1]['pieces'], $r['by_kind'][1]['sum'], $r['by_kind'][1]['jobs'] ) );
		$nine = $r['invoices'][2];
		$this->assertSame( array( 'widget' => array( 1, 1100.0 ), ZCC_Sales::OTHER => array( 0, -50.0 ) ), $nine['kinds'] );
		$this->assertSame( array( 1, 1050.0, 'User 101 (AL), User 102 (JO)' ), array( $nine['pieces'], $nine['sum'], $nine['who'] ) );
		$this->assertSame( array( 'partial', '2026-01-12', 'paid' ), array( $r['invoices'][4]['status'], $r['invoices'][4]['date'], $r['invoices'][4]['date_is'] ) );
		$this->assertSame( array( '2026-01-25', 'issued' ), array( $r['invoices'][1]['date'], $r['invoices'][1]['date_is'] ) );
	}

	public function test_the_pieces_are_the_ones_every_other_count_has(): void {
		ZCC_Test_World::january( $this->billing );
		$sold = array_column( array_merge( ...array_column( self::january()['by_kind'], 'items' ) ), 'pieces', 'label' );
		$counts = ZCC_Installer_Pay::count_units( '', '2026-01-01', '2026-01-31', null, array( 'item_ids' => array( 'widget-a', 'widget-b' ) ) )['counts'];
		$this->assertSame( array( 8, 7 ), array( $sold['Widget A'], $sold['Widget B'] ) );
		$this->assertEquals( array( 'widget-a' => 8, 'widget-b' => 7 ), $counts );
	}

	public function test_sales_that_nobody_is_named_for(): void {
		ZCC_Test_World::january( $this->billing );
		$this->billing->put( ZCC_Test_Billing::invoice( 20, '2026-01-02', array( 'date_paid' => '2026-01-02', 'lines' => array( array( 'Widget A (QQ)', '', 1, 100 ) ) ) ) );
		$r = self::january();
		$this->assertSame( array( 'invoices' => 2, 'sum' => 900.0 ), $r['nobody'] );
		$this->assertSame( array( '1008' => '', '1020' => 'QQ' ), array_column( array_filter( $r['invoices'], static function ( $i ) { return $i['nobody']; } ), 'who', 'number' ), 'a code of nobody is said' );
		ZCC_Attribution::$override_lookup = static function ( $id ) { return 8 === $id ? 'AL' : ''; };
		$this->assertSame( array( 'invoices' => 1, 'sum' => 100.0 ), self::january()['nobody'], 'given by hand' );
	}

	/** One price for two and one: 100 is 66.67 and 33.33. Less 10 on the whole invoice. */
	public function test_a_list_of_items_shares_its_price_by_the_piece_and_a_discount_comes_off(): void {
		self::lamps_and_shelves();
		$GLOBALS['zcc_test_catalog']['shelf']['attributes']['brand'] = 'Example Brand';
		$this->billing->put( ZCC_Test_Billing::invoice( 1, '2026-01-05', array( 'date_paid' => '2026-01-10', 'discount_total' => array( 'amount' => '-10.00' ), 'lines' => array( array( '2 lamps and 1 shelf (AL)', '', 1, 100 ) ) ) ) );
		$r = self::january();
		$this->assertSame( array( array( 'Lamp', 2, 66.67 ), array( 'Shelf', 1, 33.33 ), array( 'Discount / credit', 0, -10.0 ) ), array_map( static function ( $x ) { return array( $x['label'], $x['pieces'], $x['sum'] ); }, $r['invoices'][0]['rows'] ) );
		$this->assertSame( 90.0, $r['total']['sum'] );
		$this->assertSame( array( array( 'No brand', 66.67 ), array( 'Example Brand', 33.33 ) ), array_map( static function ( $b ) { return array( $b['label'], $b['sum'] ); }, $r['by_brand'] ), 'what is no goods has no brand' );
	}

	public function test_lines_that_count_no_piece_are_listed(): void {
		self::lamps_and_shelves();
		$this->billing->put( ZCC_Test_Billing::invoice( 1, '2026-01-05', array( 'date_paid' => '2026-01-10', 'lines' => array(
			array( 'Widget A (AL)', '', 3, 900 ), array( 'Widget B', 'white', 1, 0 ), array( 'Widget B', 'see notes', 1, 0 ), array( 'Mystery', '', 1, 80 ), array( 'Repair 7 lamps', '', 1, 70 ), array( 'Gadget', 'larger', 0, 0 ),
		) ) ) );
		$look = self::january()['look'];
		$this->assertSame( array( 'Widget B white', 'Mystery', 'Repair 7 lamps' ), array_column( $look['lines'], 'text' ), 'a remark and an option nobody took are nothing to look at' );
		$this->assertSame( array( 3, '1001' ), array( $look['count'], $look['lines'][0]['number'] ) );
	}

	public function test_the_postcode_of_the_job(): void {
		$sale = static function ( array $lines, array $o = array() ) { return ZCC_FreshBooks::normalize_invoice( ZCC_Test_Billing::invoice( 1, '2026-01-05', array( 'lines' => $lines ) + $o ) )['postcode']; };
		$this->assertSame( '62704', $sale( array( array( 'Location', '12345 Example Rd, Springfield 62704', 1, 0 ) ), array( 'code' => '62701' ) ) );
		$this->assertSame( '62705', $sale( array( array( 'Widget A', 'part 54321', 1, 500 ), array( 'Appointment', "Tuesday, Springfield, IL 62705\nbring the ladder", 1, 0 ) ), array( 'code' => '62701' ) ) );
		$this->assertSame( '62701', $sale( array( array( 'Widget A', 'part 54321', 1, 500 ) ), array( 'code' => '62701-1234' ) ), 'the customer\'s own' );
		$this->assertSame( '', $sale( array( array( 'Widget A', '', 1, 500 ) ) ) );
	}

	/* ── who sees it, and what they get ── */

	public function test_only_who_may_see_everybodys_commission(): void {
		$may = static function ( int $uid ): bool { return ZCC_Visibility::may_see_sales( $uid ); };
		$this->assertSame( array( true, false, false, false, false ), array_map( $may, array( ZCC_Test_World::ADMIN, ZCC_Test_World::ALEX, ZCC_Test_World::SAM, ZCC_Test_World::SHARED, 0 ) ) );
		$GLOBALS['zdz_test_user_roles'][ ZCC_Test_World::SHARED ][] = 'administrator';
		$GLOBALS['zdz_test_user_caps'][ ZCC_Test_World::SHARED ]    = array( 'manage_options' );
		$this->assertFalse( $may( ZCC_Test_World::SHARED ), 'never the shared device' );
		$r = self::rest( 'sales', array( 'date_start' => '2026-01-01', 'date_end' => '2026-01-31' ), ZCC_Test_World::ALEX );
		$this->assertInstanceOf( WP_Error::class, $r );
		$this->assertSame( array(), $this->billing->asked, 'nothing is read for somebody who may not see it' );
		$this->assertSame( array( false, true ), array( ZCC_Invoice_View::audience( ZCC_Test_World::ALEX, '1001', 'sales' )['allowed'], ZCC_Invoice_View::audience( ZCC_Test_World::ADMIN, '1001', 'sales' )['allowed'] ) );
	}

	public function test_a_read_that_failed_is_said_and_days_that_are_none(): void {
		$this->billing->fail = 'down';
		$this->assertSame( 'zcc_unreadable', self::rest( 'sales', array( 'date_start' => '2026-01-01', 'date_end' => '2026-01-31' ), ZCC_Test_World::ADMIN )->get_error_code() );
		$this->assertSame( 'zcc_bad_dates', self::rest( 'sales', array( 'date_start' => '2026-01-31', 'date_end' => '2026-01-01' ), ZCC_Test_World::ADMIN )->get_error_code() );
	}

	public function test_no_cost_and_no_commission_is_in_it(): void {
		ZCC_Test_World::january( $this->billing );
		$this->assertDoesNotMatchRegularExpression( '/cost|cogs|commission|rate|net/i', (string) json_encode( array_map( static function ( $i ) { return array_keys( $i ); }, self::january()['invoices'] ) ) );
	}

	public function test_the_file(): void {
		ZCC_Test_World::january( $this->billing );
		$this->billing->docs[1]['fname'] = '=Example';
		$got  = self::rest( 'sales', array( 'date_start' => '2026-01-01', 'date_end' => '2026-01-31', 'format' => 'csv' ), ZCC_Test_World::ADMIN );
		$rows = array_map( static function ( $l ) { return str_getcsv( $l, ',', '"', '' ); }, explode( "\r\n", trim( substr( $got['csv'], 3 ) ) ) );
		$this->assertSame( 'sales-2026-01-01-2026-01-31.csv', $got['name'] );
		$this->assertCount( 11, $rows, 'the names, nine rows of goods, and the total' );
		$this->assertSame( array( 'Invoice', 'Customer', 'ZIP', 'Date', 'The date is', 'Status', 'Salesperson', 'Item', 'Kind', 'Brand', 'Pieces', 'Billed' ), $rows[0] );
		$this->assertSame( array( 'Total', '15', '5690.00' ), array( $rows[10][0], $rows[10][10], $rows[10][11] ) );
		$one = array_values( array_filter( $rows, static function ( $r ) { return '1001' === $r[0]; } ) )[0];
		$this->assertSame( array( "'=Example Customer", 'Paid', 'Widget A', '500.00' ), array( $one[1], $one[5], $one[7], $one[11] ) );
		$this->assertSame( 5690.0, round( array_sum( array_column( array_slice( $rows, 1, 9 ), 11 ) ), 2 ) );
	}

	/* ── sales without a salesperson ── */

	public function test_the_search_finds_what_nobody_is_paid_on(): void {
		ZCC_Test_World::january( $this->billing );
		$this->billing->put(
			ZCC_Test_Billing::invoice( 20, '2026-01-02', array( 'date_paid' => '2026-01-02', 'lines' => array( array( 'Widget A (QQ)', '', 1, 100 ) ) ) ),
			ZCC_Test_Billing::invoice( 21, '2026-02-02', array( 'date_paid' => '2026-02-02', 'lines' => array( array( 'Widget A', '', 1, 100 ) ) ) )
		);
		$r = self::rest( 'unassigned', array( 'date_start' => '2026-01-01', 'date_end' => '2026-01-31' ), ZCC_Test_World::ADMIN );
		$this->assertSame( array( 8, array( '1008', '1020' ) ), array( $r['read'], array_column( $r['invoices'], 'number' ) ) );
		$this->assertSame( array( 8, 800.0, '2026-01-20', '' ), array( $r['invoices'][0]['invoice_id'], $r['invoices'][0]['amount'], $r['invoices'][0]['date'], $r['invoices'][0]['code'] ) );
		$this->assertStringContainsString( '(QQ)', $r['invoices'][1]['why'] );
	}

	public function test_a_sale_given_from_the_search_waits_no_more(): void {
		$GLOBALS['zdz_test_options'][ ZCC_Review::OPTION ] = array( 'sale:8' => array( 'invoice_id' => 8, 'role' => 'sale' ), 'install:8' => array( 'invoice_id' => 8, 'role' => 'install' ) );
		$ready = new ReflectionMethod( 'ZCC_Rep_Overrides', 'table_ready' );
		$db    = new class extends ZDZ_Test_Empty_DB {
			public function get_var( $sql ) { return false !== strpos( $sql, 'SHOW TABLES' ) ? 'wp_zcc_rep_overrides' : null; }
			public function delete( $t, $w, $f = null ) { $this->written[] = array( 'delete', $t, $w ); return 1; }
		};
		$GLOBALS['wpdb'] = $db;
		$static          = $ready->getStaticVariables()['ready'] ?? null;
		if ( false === $static ) {
			$this->markTestSkipped( 'Another test already found the table missing in this process.' );
		}
		$done = self::rest( 'rep_override', array( 'invoice_id' => 8, 'rep_code' => 'al', 'note' => '1008' ), ZCC_Test_World::ADMIN );
		$this->assertTrue( $done['ok'] );
		$this->assertSame( array( 'install:8' ), array_keys( ZCC_Review::open() ) );
	}

	public function test_a_customer_is_named_by_their_company_or_else_by_their_own_name(): void {
		$name = static function ( array $raw ): string { return ZCC_FreshBooks::normalize_invoice( $raw )['customer_name']; };
		$this->assertSame( 'Example Co', $name( array( 'organization' => ' Example Co ', 'fname' => 'Alex', 'lname' => 'Example' ) ) );
		$this->assertSame( 'Alex Example', $name( array( 'organization' => '', 'fname' => 'Alex', 'lname' => 'Example' ) ), 'the billing system says an empty company for a person' );
		$this->assertSame( '', $name( array() ) );
	}
}
