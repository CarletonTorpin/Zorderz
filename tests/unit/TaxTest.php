<?php
/**
 * The tax on an estimate and an invoice: which tax a line carries, what each comes to (every figure here is worked out by
 * hand beside it), how it is rounded, what the paper and the payment schedule say, and what the billing system is sent. A
 * business that lists no tax has none anywhere.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/desk-pages-stubs.php';
foreach ( array( 'tax', 'doc-renderer', 'paper-settings', 'freshbooks', 'line-edits', 'salesperson', 'deposit-check' ) as $zdz_tax_f ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-' . $zdz_tax_f . '.php';
}
unset( $zdz_tax_f );

final class TaxTest extends TestCase {

	protected function setUp(): void {
		zdz_test_deskpg_reset();
		$GLOBALS['zdz_test_filters'] = array( 'zagr_agreement_pack' => static function () { return 'none'; } );
		self::catalog( array() );
		ZEST_Tax::flush();
	}

	protected function tearDown(): void {
		self::catalog( null );
		zdz_test_deskpg_forget();
		foreach ( array( 'options', 'transients', 'filters' ) as $k ) {
			unset( $GLOBALS[ 'zdz_test_' . $k ] );
		}
		ZEST_Tax::flush();
	}

	/** Items of the catalog: name => what their fact `tax` says. */
	private static function catalog( ?array $items ): void {
		$all = null;
		foreach ( (array) $items as $name => $tax ) {
			$id         = strtolower( str_replace( ' ', '-', $name ) );
			$all[ $id ] = array( 'id' => $id, 'type' => 'product', 'subtype' => '', 'display_name' => $name, 'aliases' => array( $name ), 'negative_aliases' => array(), 'attributes' => null === $tax ? array() : array( 'tax' => $tax ), 'active' => true, 'match_priority' => 50 );
		}
		$p = new ReflectionProperty( 'ZDZ_Item_Engine', 'items_cache' );
		$p->setAccessible( true );
		$p->setValue( null, null === $items ? null : ( $all ?? array() ) );
		$p = new ReflectionProperty( 'ZDZ_Item_Engine', 'alias_index' );
		$p->setAccessible( true );
		$p->setValue( null, null );
	}

	/** The business charges these: [ name, percent, usual ] ... */
	private static function charge( array $rates, bool $inside = false, array $locale = array() ): void {
		$rows = array();
		foreach ( $rates as $r ) {
			$rows[] = array( 'name' => $r[0], 'percent' => $r[1], 'usual' => $r[2] ?? false );
		}
		$GLOBALS['zdz_test_options'][ ZDZ_Business_Profile::OPTION ] = array( 'locale' => $locale, 'tax' => array( 'rates' => $rows, 'prices_include' => $inside ? 'yes' : '' ) );
		ZDZ_Business_Profile::flush();
		ZEST_Tax::flush();
	}

	private static function item( string $name, $qty, $price, string $sub = '' ): array {
		return array( 'description' => $name, 'sub_description' => $sub, 'quantity' => $qty, 'unit_price' => $price );
	}

	/** [ [ "VAT 19", net, tax ], ... ] and what comes on top, of these lines marked. */
	private static function comes_to( array $items, string $type = 'none', float $value = 0.0 ): array {
		$got = ZEST_Tax::rows( ZEST_Tax::stamp( $items ), $type, $value );
		$out = array();
		foreach ( $got['rows'] as $r ) {
			$out[] = array( $r['name'] . ' ' . ZDZ_Business_Profile_Paper::percent( $r['percent'] ), $r['net'], $r['tax'] );
		}
		return array( $out, $got['added'] );
	}

	/* ── what it comes to ─────────────────────────────────────────────── */

	public function test_one_tax_on_everything(): void {
		self::charge( array( array( 'VAT', 19, true ) ) );
		// 2 x 125.00 = 250.00; 1.5 x 19.99 = 29.985, billed as 29.99; 10.00 off. 269.99 x 19% = 51.2981
		$items = array( self::item( 'Widget', 2, 125 ), self::item( 'Gadget', 1.5, 19.99 ), self::item( 'Discount for the pair', 1, -10 ), self::item( 'Colour as agreed', 1, 0 ) );
		$this->assertSame( array( array( array( 'VAT 19', 26999, 5130 ) ), 5130 ), self::comes_to( $items ) );
		// 5% off the whole document: 269.99 x 0.95 x 0.19 = 48.733195; on 256.4905
		$this->assertSame( array( array( array( 'VAT 19', 25649, 4873 ) ), 4873 ), self::comes_to( $items, 'percent', 5.0 ) );
		// 70.00 off the whole document: 199.99 x 0.19 = 37.9981
		$this->assertSame( array( array( array( 'VAT 19', 19999, 3800 ) ), 3800 ), self::comes_to( $items, 'amount', 70.0 ) );
	}

	public function test_it_is_added_up_first_and_rounded_once(): void {
		self::charge( array( array( 'Sales tax', 5, true ) ) );
		$three = array_fill( 0, 3, self::item( 'Clip', 1, 0.10 ) );
		$this->assertSame( array( array( array( 'Sales tax 5', 30, 2 ) ), 2 ), self::comes_to( $three ), '0.30 x 5% = 0.015: 0.02. Each line for itself would be 0.005, and 0.03 in all' );
		$this->assertSame( 1, self::comes_to( array_slice( $three, 0, 1 ) )[1], '0.005 is half a cent: up' );
		$this->assertSame( -1, self::comes_to( array( self::item( 'Credit', 1, -0.10 ), self::item( 'Clip', 1, 0 ) ) )[1] ?: -1, 'money back alone has nothing to go by, and carries none' );
	}

	public function test_a_price_below_a_cent_is_not_rounded_before_its_tax(): void {
		self::charge( array( array( 'VAT', 19, true ) ) );
		$got = ZEST_Tax::rows( ZEST_Tax::stamp( array( self::item( 'Screw', 1000, 0.125 ), self::item( 'Shelf', 1.005, 100 ) ) ) );
		$this->assertSame( array( 12500 + 10050, 4285 ), array( $got['rows'][0]['net'], $got['added'] ) );
	}

	public function test_a_rate_for_each_item(): void {
		self::charge( array( array( 'VAT', 19, true ), array( 'VAT', 7 ) ) );
		self::catalog( array( 'Widget' => null, 'Handbook' => 'VAT 7', 'Stamp' => 'none' ) );
		// 100.00 x 19% = 19.00; 3 x 33.33 = 99.99 x 7% = 6.9993; stamps carry none
		$items = array( self::item( 'Widget', 1, 100 ), self::item( 'Handbook, second edition', 3, 33.33 ), self::item( 'Stamp', 10, 0.95 ) );
		$this->assertSame( array( array( array( 'VAT 19', 10000, 1900 ), array( 'VAT 7', 9999, 700 ) ), 2600 ), self::comes_to( $items ) );
		// 20.00 off has the tax of the largest part, the widget's: 80.00 x 19% = 15.20
		$items[] = self::item( 'Loyalty discount', 1, -20 );
		$this->assertSame( array( array( array( 'VAT 19', 8000, 1520 ), array( 'VAT 7', 9999, 700 ) ), 2220 ), self::comes_to( $items ) );
		$items[0]['quantity'] = 0.5;   // the handbooks are the largest part now: 50.00 x 19% = 9.50; 79.99 x 7% = 5.5993
		$this->assertSame( array( array( array( 'VAT 19', 5000, 950 ), array( 'VAT 7', 7999, 560 ) ), 1510 ), self::comes_to( $items ) );
	}

	public function test_two_taxes_on_a_line_and_three_decimals(): void {
		self::charge( array( array( 'GST', 5, true ), array( 'QST', 9.975, true ) ) );
		// 1,234.56 x 5% = 61.728; x 9.975% = 123.14736. Each on the price, neither on the other
		$this->assertSame( array( array( array( 'GST 5', 123456, 6173 ), array( 'QST 9.975', 123456, 12315 ) ), 18488 ), self::comes_to( array( self::item( 'Widget', 1, 1234.56 ) ) ) );
		self::charge( array( array( 'Sales tax', 8.875, true ) ) );
		$this->assertSame( 8875, self::comes_to( array( self::item( 'Widget', 1, 1000 ) ) )[1], '88.75, not the 88.80 that 8.88% would make' );
	}

	public function test_prices_with_the_tax_inside(): void {
		self::charge( array( array( 'VAT', 19, true ), array( 'VAT', 7 ) ), true );
		self::catalog( array( 'Handbook' => '7' ) );
		// 119.00 x 19/119 = 19.00; 107.00 x 7/107 = 7.00: nothing comes on top
		$items = array( self::item( 'Widget', 1, 119 ), self::item( 'Handbook', 1, 107 ) );
		$this->assertSame( array( array( array( 'VAT 19', 10000, 1900 ), array( 'VAT 7', 10000, 700 ) ), 0 ), self::comes_to( $items ) );
		// 10% off all: 107.10 x 19/119 = 17.10; 96.30 x 7/107 = 6.30
		$this->assertSame( array( array( array( 'VAT 19', 9000, 1710 ), array( 'VAT 7', 9000, 630 ) ), 0 ), self::comes_to( $items, 'percent', 10.0 ) );
		// 100.00 x 19/119 = 15.966; the net is 84.0336. 15.97 and 84.03 are the 100.00
		$this->assertSame( array( array( array( 'VAT 19', 8403, 1597 ) ), 0 ), self::comes_to( array( self::item( 'Widget', 1, 100 ) ) ) );
		self::charge( array( array( 'GST', 5, true ), array( 'PST', 7, true ) ), true );
		// 112.00 has 5 and 7 inside of 100.00
		$this->assertSame( array( array( array( 'GST 5', 10000, 500 ), array( 'PST 7', 10000, 700 ) ), 0 ), self::comes_to( array( self::item( 'Widget', 1, 112 ) ) ) );
	}

	public function test_a_currency_without_cents(): void {
		self::charge( array( array( 'Tax', 10, true ) ), false, array( 'country' => 'JP', 'currency' => 'JPY' ) );
		$this->assertSame( 12300, self::comes_to( array( self::item( 'Widget', 1, 1234 ) ) )[1], '123.4 is 123' );
		$this->assertSame( 12400, self::comes_to( array( self::item( 'Widget', 1, 1235 ) ) )[1], '123.5 is 124' );
		self::charge( array( array( 'Tax', 7.75, true ) ), false, array( 'country' => 'JP', 'currency' => 'JPY' ) );
		$this->assertSame( 15900, self::comes_to( array( self::item( 'Widget', 1, 2058 ) ) )[1], '159.495 is 159, rounded once' );
	}

	/* ── which tax a line carries ─────────────────────────────────────── */

	public function test_no_list_marks_nothing(): void {
		$items = array( self::item( 'Widget', 1, 100 ) );
		$this->assertFalse( ZEST_Tax::on() );
		$this->assertSame( $items, ZEST_Tax::stamp( $items ) );
		$this->assertSame( array( 'items_json' => 'x' ), ZEST_Tax::row( array( 'items_json' => 'x' ) ), 'a row is written as it always was' );
		$this->assertSame( array( 'x' => 1 ), ZEST_Tax::preview( array( 'x' => 1 ) ) );
		$this->assertSame( array( array( 'name' => 'a' ) ), ZEST_Tax::stamp( array( array( 'name' => 'a', 'tax' => array( array( 'Made up', 50 ) ) ) ) ), 'a mark a browser sent is taken off' );
		$this->assertSame( array( $items, false ), ZEST_Tax::wire_new( $items, array(), array( 0 ) ) );
	}

	public function test_lines_that_carry_none(): void {
		self::charge( array( array( 'VAT', 20, true ) ) );
		$paid = array( self::item( 'Widget', 1, 1000 ), self::item( 'Deposit received', 1, -200 ) );
		$this->assertSame( 20000, self::comes_to( $paid )[1], 'money already paid takes nothing off the tax' );
		$this->assertSame( 20000, self::comes_to( array( self::item( 'Widget', 1, 1000 ), self::item( 'Deposit', 1, 500 ) ) )[1], 'a deposit charged is a part of a price, not a thing sold' );
		foreach ( array( 'Sales tax', 'VAT 20%', 'vat', 'Tax (20%)' ) as $name ) {
			$typed = array( self::item( 'Widget', 1, 1000 ), self::item( $name, 1, 200 ) );
			$this->assertSame( array( array(), 0 ), self::comes_to( $typed ), $name . ': somebody typed it by hand, and it is not charged twice' );
			$this->assertTrue( ZEST_Tax::stamped( ZEST_Tax::stamp( $typed ) ) );
		}
		$this->assertSame( 24000, self::comes_to( array( self::item( 'Widget', 1, 1000 ), self::item( 'Tax advice', 1, 200 ) ) )[1], 'work that has the word in its name is work' );
		self::charge( array( array( 'VAT', 20 ) ) );
		$this->assertSame( 0, self::comes_to( array( self::item( 'Widget', 1, 1000 ) ) )[1], 'no usual one: only what an item names' );
	}

	public function test_what_an_item_may_say(): void {
		self::charge( array( array( 'VAT', 19, true ), array( 'VAT', 7.7 ), array( 'City levy', 2 ), array( 'VAT 5%', 5 ) ) );
		foreach ( array( array( 'VAT 19', array( 0 ) ), array( 'vat  7.7%', array( 1 ) ), array( 'VAT 7,7', array( 1 ) ), array( 7.7, array( 1 ) ), array( '7,7 %', array( 1 ) ), array( 'city levy', array( 2 ) ), array( 'VAT 19, City levy', array( 0, 2 ) ), array( array( 'VAT 7.7', 'City levy' ), array( 1, 2 ) ),
			array( 'VAT 5', array( 3 ) ), array( 'none', array() ), array( 'None', array() ), array( 0, array() ), array( false, array() ), array( 'VAT', null ), array( 'VAT 8', null ), array( 'VAT 19, VAT 8', null ), array( 'VAT 19, VAT 7.7, City levy', null ), array( '', null ), array( null, null ), array( true, null ), array( array(), null ) ) as $c ) {
			$this->assertSame( $c[1], ZEST_Tax::named( $c[0] ), json_encode( $c[0] ) );
		}
		self::catalog( array( 'Widget' => 'VAT 8', 'Handbook' => 'VAT 7.7', 'Plain thing' => null ) );
		ZEST_Tax::flush();
		$this->assertSame( array( 'Widget' ), ZEST_Tax::unknown(), 'a tax that is not in the list is said on the settings page' );
		$this->assertSame( 1900, self::comes_to( array( self::item( 'Widget', 1, 100 ) ) )[1], 'and the usual one stands until it is put right' );
		$this->assertSame( 1900, self::comes_to( array( self::item( 'Repair', 1, 100, 'of the Handbook brought in' ) ) )[1], 'a line is known by its name, not by its notes' );
	}

	/* ── a row ────────────────────────────────────────────────────────── */

	public function test_a_row_keeps_what_it_was_made_with(): void {
		self::charge( array( array( 'VAT', 19, true ) ) );
		$new = ZEST_Tax::row( array( 'items_json' => json_encode( array( self::item( 'Widget', 1, 100 ) ) ), 'notes' => 'n' ) );
		$this->assertSame( array( 19.0, 'n' ), array( (float) $new['tax_amount'], $new['notes'] ) );
		$this->assertSame( 119.0, ZEST_Doc_Renderer::row_total( $new ) );
		self::charge( array( array( 'VAT', 21, true ) ) );
		$this->assertSame( 119.0, ZEST_Doc_Renderer::row_total( $new ), 'the percent changed: this one did not' );
		$this->assertStringContainsString( 'VAT 19% on 100.00', ZEST_Doc_Renderer::render_html( ZEST_Doc_Renderer::from_estimate_row( $new ) ) );
		$changed = ZEST_Tax::row( array( 'items_json' => json_encode( array( self::item( 'Widget', 2, 100 ) ) ) ), $new );
		$this->assertSame( 242.0, ZEST_Doc_Renderer::row_total( $changed ), 'its lines are changed: the list of today' );
		$GLOBALS['zdz_test_options'] = array();
		ZDZ_Business_Profile::flush();
		ZEST_Tax::flush();
		$gone = ZEST_Tax::row( array( 'items_json' => json_encode( array( self::item( 'Widget', 2, 100 ) ) ) ), $new );
		$this->assertSame( array( 0, '[{"description":"Widget","sub_description":"","quantity":2,"unit_price":100}]' ), array( $gone['tax_amount'], $gone['items_json'] ), 'no tax any more: none, and never the old figure under new lines' );
	}

	public function test_a_figure_from_another_program_stays(): void {
		self::charge( array( array( 'VAT', 19, true ) ) );
		$was = array( 'items_json' => json_encode( array( self::item( 'Widget', 1, 100 ) ) ), 'tax_amount' => '8.25' );
		$now = array( 'items_json' => json_encode( array( self::item( 'Widget', 2, 100 ) ) ) );
		$this->assertSame( $now, ZEST_Tax::row( $now, $was ) );
		$html = ZEST_Doc_Renderer::render_html( ZEST_Doc_Renderer::from_estimate_row( $was ) );
		$this->assertStringContainsString( '<span class="l">Tax</span><span class="r">8.25</span>', $html );
		$this->assertStringNotContainsString( 'VAT', $html );
	}

	public function test_the_billing_systems_own_taxes_are_the_ones_on_a_copy_of_its_estimate(): void {
		self::charge( array( array( 'VAT', 19, true ) ) );
		$there = array( array( 'name' => 'Widget', 'taxName1' => 'VAT', 'taxAmount1' => '16' ), array( 'name' => 'Visit' ) );
		$row   = ZEST_Tax::row( array( 'items_json' => json_encode( array( self::item( 'Widget', 1, 100 ), self::item( 'Visit', 1, 50 ) ) ) ), array( 'items_json' => '[]' ), $there );
		$this->assertSame( 16.0, (float) $row['tax_amount'] );
	}

	/* ── the paper ────────────────────────────────────────────────────── */

	private static function totals( array $row ): array {
		preg_match_all( '#<div class="row(?: grand)?"><span class="l">(.*?)</span><span class="r">(.*?)</span></div>#', ZEST_Doc_Renderer::render_html( ZEST_Doc_Renderer::from_estimate_row( $row ) ), $m );
		return array_combine( $m[1], $m[2] );
	}

	public function test_a_line_for_each_tax_on_the_paper(): void {
		self::charge( array( array( 'VAT', 19, true ), array( 'VAT', 7 ) ) );
		self::catalog( array( 'Handbook' => 'VAT 7' ) );
		$row = array( 'discount_type' => 'percent', 'discount_value' => 10 );
		$row = ZEST_Tax::row( array( 'items_json' => json_encode( array( self::item( 'Widget', 1, 1000 ), self::item( 'Handbook', 2, 50 ) ) ) ), $row ) + $row;
		// 1,100.00 less 110.00; 900.00 x 19% = 171.00; 90.00 x 7% = 6.30; 1,167.30
		$this->assertSame( array( 'Subtotal' => '1,100.00', '10% Discount' => "\u{2212}110.00", 'VAT 19% on 900.00' => '171.00', 'VAT 7% on 90.00' => '6.30', 'Estimate Total (USD)' => '$1,167.30' ), self::totals( $row ) );
		self::charge( array( array( 'VAT', 19, true ) ), true );
		$row = ZEST_Tax::row( array( 'items_json' => json_encode( array( self::item( 'Widget', 1, 119 ) ) ) ) );
		$this->assertSame( array( 'Subtotal' => '119.00', 'Includes VAT 19% on 100.00' => '19.00', 'Estimate Total (USD)' => '$119.00' ), self::totals( $row ), 'inside: said, and never added' );
		$GLOBALS['zdz_test_options'][ ZEST_Paper_Words::OPTION ] = array( 'tax_inside' => 'Enthält', 'tax_on' => 'auf' );
		$this->assertArrayHasKey( 'Enthält VAT 19% auf 100.00', self::totals( $row ) );
	}

	public function test_a_percent_as_the_business_writes_numbers(): void {
		self::charge( array( array( 'MwSt.', 7.7, true ), array( 'Steuer 5%', 5, true ) ), false, array( 'number_format' => '1.234,56' ) );
		$row = ZEST_Tax::row( array( 'items_json' => json_encode( array( self::item( 'Widget', 1, 1000 ) ) ) ) );
		$this->assertSame( array( 'MwSt. 7,7% on 1.000,00' => '77,00', 'Steuer 5% on 1.000,00' => '50,00' ), array_slice( self::totals( $row ), 1, 2 ), 'a name that says its percent is not given it twice' );
	}

	/* ── the payment schedule and the deposit ─────────────────────────── */

	public function test_the_schedule_is_of_the_whole_price_and_the_deposit_of_the_price_before_tax(): void {
		self::charge( array( array( 'GST', 5, true ), array( 'QST', 9.975, true ) ) );
		ZEST_Payment_Plan::set_config( array( 'every' => true, 'deposit' => array( 'percent' => 10 ) ) );
		$row  = ZEST_Tax::row( array( 'items_json' => json_encode( array( self::item( 'Widget', 1, 1234.56 ), self::item( 'Discount', 1, -34.56 ) ) ), 'notes' => '', 'terms' => '' ) );
		// 1,200.00: GST 60.00, QST 119.70; 1,379.70; a deposit of 10% of 1,200.00
		$plan = ZEST_Payment_Plan::build( ZEST_Salesperson::doc_from_row( $row ) );
		$this->assertSame( array( true, 120000, 17970, 137970, 12000, 125970 ), array( $plan['ok'], $plan['pretax_cents'], $plan['tax_cents'], $plan['total_cents'], $plan['deposit_cents'], $plan['balance_cents'] ), implode( '; ', $plan['why'] ) );
		$this->assertSame( 1379.70, ZEST_Doc_Renderer::row_total( $row ), 'the same on the paper' );
		$desk = ZEST_Tax::stamp( array( array( 'name' => 'Widget', 'description' => '', 'qty' => '1', 'rate_cents' => 120000 ) ) );
		$this->assertSame( 137970, ZEST_Payment_Plan::build( ZEST_Desk_Paper::fb_doc( 'estimate', '', array( 'lines' => $desk ) ) )['total_cents'], 'and on the Document desk' );
		self::charge( array( array( 'VAT', 19, true ) ), true );
		$desk = ZEST_Tax::stamp( array( array( 'name' => 'Widget', 'description' => '', 'qty' => '1', 'rate_cents' => 11900 ) ) );
		$doc  = ZEST_Desk_Paper::fb_doc( 'estimate', '', array( 'lines' => $desk ) );
		$this->assertSame( array( 11900, 0, true ), array( ZEST_Payment_Plan::build( $doc )['total_cents'], ZEST_Payment_Plan::build( $doc )['tax_cents'], ZEST_Terms_Note::tax_included( $doc ) ) );
	}

	public function test_the_schedule_of_an_estimate_kept_here_comes_to_what_its_paper_says(): void {
		ZEST_Payment_Plan::set_config( array( 'every' => true, 'deposit' => array( 'percent' => 50 ) ) );
		$come = array(   // two at 500.00: the discount, the tax, and the shipping it came with; the price before tax, the total
			array( 'none', 0, 0, 0, 100000, 100000 ),
			array( 'percent', 10, 0, 0, 90000, 90000 ),
			array( 'amount', 125.5, 0, 0, 87450, 87450 ),
			array( 'none', 0, 80, 0, 100000, 108000 ),
			array( 'percent', 10, 72, 15, 91500, 98700 ),
		);
		foreach ( $come as $c ) {
			$row  = array( 'id' => 9, 'items_json' => json_encode( array( self::item( 'Widget', 2, 500 ) ) ), 'discount_type' => $c[0], 'discount_value' => $c[1], 'tax_amount' => $c[2], 'shipping_amount' => $c[3] );
			$plan = ZEST_Payment_Plan::build( ZEST_Deposit_Check::doc_for( $row, false )[0] );
			$this->assertSame( array( true, $c[4], $c[5] ), array( $plan['ok'], $plan['pretax_cents'], $plan['total_cents'] ), json_encode( $c ) );
			$this->assertSame( $c[5], (int) round( 100 * ZEST_Doc_Renderer::row_total( $row ) ), 'the same on the paper' );
		}
	}

	public function test_a_discount_line_takes_its_tax_off_the_schedule_after_the_business_dropped_its_taxes(): void {
		self::charge( array( array( 'VAT', 19, true ) ) );
		ZEST_Payment_Plan::set_config( array( 'every' => true, 'deposit' => array( 'percent' => 10 ) ) );
		$row  = ZEST_Tax::row( array( 'items_json' => json_encode( array( self::item( 'Widget', 1, 1000 ), self::item( 'Discount', 1, -100 ) ) ) ) );
		$desk = ZEST_Tax::stamp( array( array( 'name' => 'Widget', 'description' => '', 'qty' => '1', 'rate_cents' => 100000 ), array( 'name' => 'Discount', 'description' => '', 'qty' => '1', 'rate_cents' => -10000 ) ) );
		self::charge( array() );
		// 900.00 and 19% of it, 171.00
		$this->assertSame( 1071.0, ZEST_Doc_Renderer::row_total( $row ) );
		$this->assertSame( 107100, ZEST_Payment_Plan::build( ZEST_Deposit_Check::doc_for( $row, false )[0] )['total_cents'] );
		$this->assertSame( 107100, ZEST_Payment_Plan::build( ZEST_Desk_Paper::fb_doc( 'estimate', '', array( 'lines' => $desk ) ) )['total_cents'] );
	}

	/* ── the billing system ───────────────────────────────────────────── */

	public function test_what_the_billing_system_is_sent(): void {
		self::charge( array( array( 'GST', 5, true ), array( 'QST', 9.975, true ) ) );
		$l = ZEST_Tax::stamp( array( self::item( 'Widget', 1, 100 ), self::item( 'Note', 1, 0 ) ) );
		$this->assertSame( array( 'taxName1' => 'GST', 'taxAmount1' => '5', 'taxName2' => 'QST', 'taxAmount2' => '9.975' ), ZEST_Tax::wire( $l[0] ) );
		$this->assertSame( array(), ZEST_Tax::wire( $l[1] ) );
		self::charge( array( array( 'GST', 5, true ) ), true );
		$this->assertSame( array(), ZEST_Tax::wire( ZEST_Tax::stamp( array( self::item( 'Widget', 1, 105 ) ) )[0] ), 'a tax inside the price would be added once more' );
	}

	public function test_a_new_line_on_a_document_that_is_there(): void {
		self::charge( array( array( 'VAT', 19, true ), array( 'VAT', 7 ) ) );
		self::catalog( array( 'Handbook' => 'VAT 7', 'Stamp' => 'none' ) );
		$w     = static function ( string $n, string $amount, array $more = array() ) { return $more + array( 'type' => 0, 'name' => $n, 'description' => '', 'qty' => '1', 'unit_cost' => array( 'amount' => $amount ) ); };
		$there = array( $w( 'Widget', '100.00', array( 'taxName1' => 'VAT', 'taxAmount1' => '16' ) ) );
		list( $lines, $look ) = ZEST_Tax::wire_new( array( $there[0], $w( 'Handbook', '10.00' ), $w( 'Stamp', '1.00' ) ), $there, array( 1, 2 ) );
		$this->assertFalse( $look );
		$this->assertSame( array( '16', '7', null ), array( $lines[0]['taxAmount1'], $lines[1]['taxAmount1'], $lines[2]['taxAmount1'] ?? null ), 'the line that was there keeps its own; a new one has its item\'s' );
		$plain = array( $w( 'Widget', '100.00' ) );
		$this->assertSame( array( array( $plain[0], $w( 'Handbook', '10.00' ) ), true ), ZEST_Tax::wire_new( array( $plain[0], $w( 'Handbook', '10.00' ) ), $plain, array( 1 ) ), 'a document with prices and no tax gets none on one line of it; a person looks' );
		$this->assertFalse( ZEST_Tax::wire_new( array( $plain[0], $w( 'Stamp', '1.00' ) ), $plain, array( 1 ) )[1], 'nothing to look at' );
		$empty = array( $w( 'Location', '0.00' ) );
		$this->assertSame( '19', ZEST_Tax::wire_new( array( $empty[0], $w( 'Widget', '5.00' ) ), $empty, array( 1 ) )[0][1]['taxAmount1'], 'an estimate that had no price yet is as good as new' );
	}

	/* ── where it is set ──────────────────────────────────────────────── */

	public function test_what_may_be_typed(): void {
		$ok = ZDZ_Business_Profile_Paper::check_rates( array( array( 'name' => ' VAT ', 'percent' => '19 %', 'usual' => '1' ), array( 'name' => '', 'percent' => '' ), array( 'name' => 'VAT', 'percent' => '7' ) ), true );
		$this->assertSame( array( 'rows' => array( array( 'name' => 'VAT', 'percent' => 19.0, 'usual' => true ), array( 'name' => 'VAT', 'percent' => 7.0, 'usual' => false ) ), 'why' => '' ), $ok );
		foreach ( array( array( array( 'name' => 'VAT' ) ), array( array( 'percent' => 5 ) ), array( array( 'name' => 'VAT', 'percent' => 0 ) ), array( array( 'name' => 'VAT', 'percent' => 101 ) ), array( array( 'name' => 'VAT', 'percent' => '-5' ) ), array( array( 'name' => 'VAT', 'percent' => '5.1234' ) ), array( array( 'name' => 'VAT', 'percent' => 'x' ) ),
			array( array( 'name' => 'VAT', 'percent' => 5 ), array( 'name' => 'vat', 'percent' => '5.0' ) ), array( array( 'name' => 'A', 'percent' => 1, 'usual' => true ), array( 'name' => 'B', 'percent' => 1, 'usual' => true ), array( 'name' => 'C', 'percent' => 1, 'usual' => true ) ), 'VAT 5' ) as $i => $bad ) {
			$got = ZDZ_Business_Profile_Paper::check_rates( $bad );
			$this->assertNotSame( '', $got['why'], (string) $i );
			$this->assertSame( array(), $got['rows'], 'never a part of the list' );
		}
		$GLOBALS['zdz_test_options'][ ZDZ_Business_Profile::OPTION ] = array( 'locale' => array( 'number_format' => '1.234,56' ) );
		ZDZ_Business_Profile::flush();
		$this->assertSame( 8.875, ZDZ_Business_Profile_Paper::check_rates( array( array( 'name' => 'T', 'percent' => '8,875' ) ), true )['rows'][0]['percent'] );
	}

	public function test_the_form_and_the_pack(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile-admin.php';
		$_POST['zdz_bp'] = array( 'tax__rates' => array( array( 'name' => 'VAT', 'percent' => '20', 'usual' => '1' ), array( 'name' => '', 'percent' => '' ) ), 'tax__prices_include' => 'yes' );
		$m = new ReflectionMethod( 'ZDZ_Business_Profile_Admin', 'save_profile' );
		$m->setAccessible( true );
		$m->invoke( null );
		$_POST = array();
		$this->assertSame( array( array( array( 'name' => 'VAT', 'percent' => 20.0, 'usual' => true ) ), true ), array( ZDZ_Business_Profile_Paper::rates(), ZDZ_Business_Profile_Paper::prices_include() ) );

		$file = array( 'tax' => array( 'rates' => array( array( 'name' => 'VAT', 'percent' => 20, 'usual' => true ), array( 'name' => 'VAT', 'percent' => 5 ) ), 'prices_include' => true ) );
		$n    = ZDZ_Identity_Pack::normalize_profile( $file );
		$this->assertSame( array( array(), array() ), array( $n['refused'], $n['unconsumed'] ) );
		$p = ZDZ_Business_Profile_Paper::plan_tax( array( 'tax.rates' => $file['tax']['rates'], 'tax.prices_include' => true ) );
		$this->assertCount( 1, $p['writes'] );
		$this->assertSame( array( 'tax', 'yes', 2 ), array( $p['writes'][0]['key'], $p['writes'][0]['value']['prices_include'], count( $p['writes'][0]['value']['rates'] ) ) );
		$bad = ZDZ_Business_Profile_Paper::plan_tax( array( 'tax.rates' => array( array( 'name' => 'VAT' ) ), 'tax.prices_include' => true ) );
		$this->assertSame( array( array(), 1 ), array( $bad['writes'], count( $bad['refused'] ) ), 'half of it is not taken' );
		$this->assertNotSame( '', ZDZ_Business_Profile::refusal( 'tax.prices_include', 'sometimes' ) );
		$this->assertSame( '', ZDZ_Business_Profile::refusal( 'tax.prices_include', '' ) );
	}

	public function test_a_list_that_cannot_be_read_is_no_list(): void {
		$GLOBALS['zdz_test_options'][ ZDZ_Business_Profile::OPTION ] = array( 'tax' => array( 'rates' => array( array( 'name' => 'VAT', 'percent' => 19, 'usual' => true ), array( 'name' => 'VAT', 'percent' => 'seven' ) ), 'prices_include' => 'yes' ) );
		ZDZ_Business_Profile::flush();
		ZEST_Tax::flush();
		$this->assertSame( array( false, false ), array( ZEST_Tax::on(), ZEST_Tax::inside() ) );
	}
}
