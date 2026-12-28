<?php
/**
 * A priced line read with care (ZCC_Goods): new goods or work on goods that are there already, how many, what else the line
 * holds, and from which month. The reading itself is in tests/unit/support/sold-rule.json, `goods`, which the Charts hub's
 * tests read too; here is what follows from it: costs, commission, pay per piece, what a person is told, and that nothing
 * moves before the month a business names.
 *
 * Widget A costs 100 a piece, pays the piece worker 15 a piece and the salesperson 10% of (billed less cost).
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-doubles.php';
foreach ( array( 'items-sold', 'sales', 'pieces-check', 'statement', 'goods-admin' ) as $zcc_goods_part ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-' . $zcc_goods_part . '.php';
}

final class CommissionGoodsTest extends TestCase {

	private $billing;

	protected function setUp(): void {
		$this->billing = ZCC_Test_World::set_up();
		ZCC_Test_World::pay_as_worked_out();   // the arithmetic is asked here, not what waits (CommissionHeldTest)
	}

	protected function tearDown(): void {
		ZCC_Goods::$force = array();
		ZCC_Test_World::tear_down();
	}

	private static function table(): array {
		return json_decode( (string) file_get_contents( __DIR__ . '/support/sold-rule.json' ), true );
	}

	/** The table's items as the catalog has them. */
	private static function catalog( array $rows ): void {
		usort( $rows, static function ( $a, $b ) { return strlen( $b['name'] ) - strlen( $a['name'] ); } );   // the longest name wins
		$GLOBALS['zcc_test_catalog'] = array();
		foreach ( $rows as $c ) {
			$GLOBALS['zcc_test_catalog'][ $c['id'] ] = array( 'id' => $c['id'], 'display_name' => $c['name'], 'type' => empty( $c['service'] ) ? 'product' : 'service', 'subtype' => '', 'aliases' => $c['words'], 'unit_noun_plural' => $c['unit'] ?? '',
				'attributes' => array_intersect_key( $c, array( 'sold_new' => 1, 'only_with' => 1, 'on_line' => 1 ) ) );
		}
		ZCC_Classifier::flush();
	}

	private static function lines( array $lines ): array {
		return ZCC_Goods::with_care( array_map( static function ( $l ) {
			return array( 'description' => trim( $l['name'] . ' ' . $l['text'] ), 'desc_head' => $l['name'], 'desc_sub' => $l['text'], 'item_name' => $l['name'], 'qty' => $l['qty'], 'amount' => (float) $l['amount'] );
		}, $lines ) );
	}

	/** The table the Charts hub's tests read too (hub/tests/test_goods.py): one invoice, one answer. */
	public function test_every_row_of_the_shared_table(): void {
		$t = self::table();
		$this->assertGreaterThan( 80, count( $t['goods'] ) );
		foreach ( $t['goods'] as $c ) {
			$GLOBALS['zdz_test_options'][ ZCC_Goods::OPTION ] = array( 'work_words' => $c['work_words'] ?? array(), 'pair_words' => $c['pair_words'] ?? array(), 'free_pieces' => false === ( $c['free'] ?? true ) ? 'skip' : 'count' );
			$GLOBALS['zdz_test_options']['zcc_work_again'] = $c['work_again'] ?? array();
			self::catalog( $t['goods_catalog'] );
			$lines = self::lines( $c['lines'] );
			$cls   = ZCC_Classifier::classify_lines( $lines );
			$u     = ZCC_Classifier::invoice_units( $lines );
			$units = $u['units'];
			ksort( $units );
			ksort( $c['units'] );
			$this->assertEquals( array( $c['units'], $c['look'] ?? 0, $c['says'] ?? array() ), array( $units, count( $u['unclear'] ), array_values( array_filter( array_column( $cls, 'look' ) ) ) ), $c['name'] );
		}
	}

	public function test_the_hub_has_the_same_words(): void {
		foreach ( self::table()['goods_words'] as $k => $v ) {
			$this->assertSame( $v, str_replace( '\\/', '/', constant( 'ZCC_Goods::' . $k ) ), $k );
		}
	}

	/** Without the mark the same lines are read as they always were: by the words alone. */
	public function test_a_line_without_care_is_read_as_before(): void {
		self::catalog( self::table()['goods_catalog'] );
		$plain = static function ( string $name, string $text, $qty, $amount ): array {
			return ZCC_Classifier::invoice_units( array( array( 'description' => trim( "$name $text" ), 'desc_head' => $name, 'desc_sub' => $text, 'item_name' => $name, 'qty' => $qty, 'amount' => (float) $amount ) ) )['units'];
		};
		$this->assertSame( array( array( 'cora' => 1 ), array( 'cora' => 1 ), array( 'alta' => 3 ) ), array( $plain( 'Cora', 're-wired', 1, 50 ), $plain( 'Cora dbl', '', 1, 190 ), $plain( 'Alta lamp', 'in gold, with dimmers', 3, 600 ) ) );
	}

	/** The same words in two months keep two answers, whichever is asked for first. */
	public function test_no_answer_is_kept_by_the_words_alone(): void {
		self::catalog( self::table()['goods_catalog'] );
		foreach ( array( array( 'Cora', 're-wired', 50, 'cora', '' ), array( 'Misc.', 'Tip for Alex', 20, '', 'gratuity' ) ) as list( $name, $text, $amount, $item, $kind ) ) {
			$line = array( 'description' => "$name $text", 'desc_head' => $name, 'desc_sub' => $text, 'item_name' => $name, 'qty' => 1, 'amount' => (float) $amount );
			for ( $i = 0; $i < 2; $i++ ) {
				$with = ZCC_Classifier::classify_line( array( 'careful' => true ) + $line );
				$bare = ZCC_Classifier::classify_line( $line );
				$this->assertSame( array( '', $kind, $item, '' ), array( $with['item_id'], $with['ledger_kind'], $bare['item_id'], $bare['ledger_kind'] ), $name );
			}
		}
	}

	/* ── months ──────────────────────────────────────────────────────────── */

	private function sale( int $id, string $paid, array $lines, array $o = array() ): void {
		$this->billing->put( ZCC_Test_Billing::invoice( $id, substr( $paid, 0, 8 ) . '01', $o + array( 'date_paid' => $paid, 'lines' => $lines ) ) );
		ZCC_FreshBooks::flush_memo();
	}

	private static function from( array $s ): void {
		$GLOBALS['zdz_test_options'][ ZCC_Goods::OPTION ] = $s;
		ZCC_Classifier::flush();
	}

	private static function commission( string $month ): array {
		return ZCC_Test_World::commission( ZCC_Test_World::ALEX, $month . '-01', $month . '-28' );
	}

	private static function pieces( string $month ): array {
		return ZCC_Installer_Pay::run_paycheck_for_party( ZCC_Test_World::SAM, $month . '-01', $month . '-28' )['counts'];
	}

	/** 250 for a repair: 250 less 100 is 150, a tenth is 15; with care nothing is taken off, and it is 25. */
	public function test_nothing_moves_before_the_month_and_nothing_locked_ever(): void {
		$line = array( array( 'Widget A (AL)', 'repair', 1, 250 ) );
		$this->sale( 1, '2026-01-10', $line );
		$this->sale( 2, '2026-02-10', $line );
		$sum = static function ( string $m ): float { return self::commission( $m )['summary']['total_commission']; };
		$this->assertSame( array( 15.0, 15.0, array( 'widget-a' => 1 ) ), array( $sum( '2026-01' ), $sum( '2026-02' ), self::pieces( '2026-02' ) ) );

		self::from( array( 'costs_from' => '2026-02' ) );
		$this->assertSame( array( 15.0, 25.0, array( 'widget-a' => 1 ) ), array( $sum( '2026-01' ), $sum( '2026-02' ), self::pieces( '2026-02' ) ), 'the pieces have a month of their own' );
		self::from( array( 'pieces_from' => '2026-02' ) );
		$this->assertSame( array( 15.0, 15.0, array( 'widget-a' => 1 ), array() ), array( $sum( '2026-01' ), $sum( '2026-02' ), self::pieces( '2026-01' ), self::pieces( '2026-02' ) ) );

		ZCC_Ledger::finalize_invoices( ZCC_Test_World::ALEX, array( 2 ), ZCC_Test_World::ADMIN );
		self::from( array( 'costs_from' => '2026-01' ) );
		$this->assertSame( array( 25.0, 15.0 ), array( $sum( '2026-01' ), $sum( '2026-02' ) ), 'February is locked' );
	}

	/** Every count of the site goes by the same reading: the pay, the home tile, what was sold, and the count verb. */
	public function test_the_counts_switch_together_each_by_its_own_day(): void {
		$this->billing->put( ZCC_Test_Billing::invoice( 1, '2026-01-20', array( 'date_paid' => '2026-02-03', 'lines' => array( array( 'Widget A (AL)', 'repair', 1, 250 ) ) ) ) );
		ZCC_FreshBooks::flush_memo();
		self::from( array( 'pieces_from' => '2026-02' ) );
		$list = ZCC_FreshBooks::get_invoices( '2026-02-01', '2026-02-28' );
		$this->assertSame( array(), self::pieces( '2026-02' ), 'paid in February' );
		$this->assertSame( 0, ZCC_Sales::build( $list )['total']['pieces'] );
		$this->assertSame( array( 'widget-a' => 1 ), ZCC_Items_Sold::counts_from( $list, '2026-01-01', '2026-01-31' ), 'sold in January' );
		$this->assertSame( array( 'widget-a' => 1 ), ZCC_Installer_Pay::count_units( 'ALL', '2026-01-01', '2026-01-31', null, array( 'date_basis' => 'issued' ) )['counts'] );
		$this->assertSame( array(), ZCC_Installer_Pay::count_units( 'ALL', '2026-02-01', '2026-02-28' )['counts'] );
	}

	/* ── costs ───────────────────────────────────────────────────────────── */

	/** A commission of one line, read with care: { cost taken off, commission, the reasons of what a person is told }. */
	private function one( string $name, string $text, $qty, $amount, array $o = array() ): array {
		self::from( array( 'costs_from' => '2026-01' ) );
		ZCC_Ledger::memory( true );
		$this->sale( 1, '2026-01-10', array( array( $name . ' (AL)', $text, $qty, $amount ) ), $o );
		$c = self::commission( '2026-01' );
		return array( $c['summary']['total_cogs'], $c['summary']['total_commission'], array_column( $c['flags'], 'reason' ) );
	}

	public function test_what_a_line_costs_by_what_it_sold(): void {
		$GLOBALS['zdz_test_options']['zcc_cost_book'] = array(
			'alta' => array( 'cost_type' => 'per_unit', 'cost' => 40 ), 'alta-brass' => array( 'cost_type' => 'per_unit', 'cost' => 55 ), 'dimmer' => array( 'cost_type' => 'per_unit', 'cost' => 12.5 ),
			'brio' => array( 'cost_type' => 'per_unit', 'cost' => 80 ), 'cora' => array( 'cost_type' => 'per_unit', 'cost' => 20 ), 'xl-shade' => array( 'cost_type' => 'per_unit', 'cost' => 30 ),
		);
		self::catalog( self::table()['goods_catalog'] );
		$this->assertSame( array( 0.0, 5.0, array() ), $this->one( 'Cora lamp', 're-wired', 1, 50 ) );
		$this->assertSame( array( 40.0, 15.0, array() ), $this->one( 'Cora lamp', 'dbl', 1, 190 ), 'two lamps cost 40, and 190 is billed once' );
		$this->assertSame( array( 40.0, 16.0, array() ), $this->one( 'Alta lamp', '', 1, 200 ) );
		$this->assertSame( array( 55.0, 14.5, array() ), $this->one( 'Alta lamp', 'in brass', 1, 200 ) );
		$this->assertSame( array( 157.5, 44.25, array() ), $this->one( 'Alta lamp', 'with dimmer', 3, 600 ), 'three lamps and three dimmers' );
		$this->assertSame( array( 82.5, 11.75, array() ), $this->one( 'Alta lamp', 'with dimmer and xl shade', 1, 200 ) );
		list( $cost, $sum, $said ) = $this->one( 'Alta lamp and Brio lamp', '', 1, 320 );
		$this->assertSame( array( 120.0, 20.0, 1 ), array( $cost, $sum, count( $said ) ) );
		$this->assertStringContainsString( 'several items (Alta lamp, Brio lamp)', $said[0] );
	}

	public function test_goods_without_a_cost_are_charged_nothing_and_said(): void {
		$GLOBALS['zdz_test_options']['zcc_cost_book'] = array( 'alta' => array( 'cost_type' => 'per_unit', 'cost' => 40 ) );
		self::catalog( self::table()['goods_catalog'] );
		list( $cost, $sum, $said ) = $this->one( 'Brio lamp', '', 1, 300 );
		$this->assertSame( array( 0.0, 30.0, 1 ), array( $cost, $sum, count( $said ) ) );
		$this->assertStringContainsString( 'No cost is known for Brio lamp', $said[0] );
		list( $cost, , $said ) = $this->one( 'Alta lamp', 'with dimmer', 1, 200 );
		$this->assertSame( 40.0, $cost, 'the lamp is charged all the same' );
		$this->assertStringContainsString( 'No cost is known for Wall dimmer', $said[0] );
		$this->assertSame( array(), $this->one( 'Brio lamp', 're-wired', 1, 100 )[2], 'work has no cost of goods to miss' );
		// A business that keeps no costs is told nothing.
		$GLOBALS['zdz_test_options']['zcc_cost_book'] = array();
		$this->assertSame( array(), $this->one( 'Brio lamp', '', 1, 300 )[2] );
	}

	/** What a line holds on top has no size and no price of its own: a cost that goes by one of them is 0, and a person hears of it. */
	public function test_what_is_on_top_at_no_cost_is_said(): void {
		self::catalog( self::table()['goods_catalog'] );
		foreach ( array(
			'switched off'      => array( 'cost_type' => 'per_unit', 'cost' => 12.5, 'off' => true ),
			'by its size'       => array( 'cost_type' => 'formula', 'cost_formula' => 'width_in * height_in * 0.01' ),
			'part of the price' => array( 'cost_type' => 'percent_of_billed', 'cost_percent' => 20 ),
		) as $why => $dimmer ) {
			$GLOBALS['zdz_test_options']['zcc_cost_book'] = array( 'alta' => array( 'cost_type' => 'per_unit', 'cost' => 40 ), 'dimmer' => $dimmer );
			list( $cost, , $said ) = $this->one( 'Alta lamp', 'with dimmer', 1, 200 );
			$this->assertSame( array( 40.0, 1 ), array( $cost, count( $said ) ), $why );
			$this->assertStringContainsString( 'Wall dimmer', $said[0], $why );
		}
		$GLOBALS['zdz_test_options']['zcc_cost_book']['dimmer'] = array( 'cost_type' => 'per_unit', 'cost' => 12.5 );
		$this->assertSame( array( 52.5, 14.75, array() ), $this->one( 'Alta lamp', 'with dimmer', 1, 200 ) );
	}

	public function test_the_line_says_how_it_was_worked_out(): void {
		$this->one( 'Widget A', 'repair', 1, 250 );
		$line = self::commission( '2026-01' )['invoices'][0]['lines'][0];
		$this->assertSame( array( 'service', '', 0.0, 250.0, true ), array( $line['category'], $line['item_id'], $line['cogs'], $line['net'], $line['commissionable'] ) );
		$this->assertStringContainsString( 'work on goods that are there already (Widget A)', $line['how']['steps'][0] );
	}

	/** A priced line nobody knows a word of is billed work: it counts, and a person is told. It is so with and without care. */
	public function test_a_priced_line_that_nobody_knows_counts_as_billed(): void {
		foreach ( array( '', '2026-01' ) as $from ) {
			ZCC_Ledger::memory( true );
			self::from( array( 'costs_from' => $from ) );
			$this->sale( 1, '2026-01-10', array( array( 'Appointment summary', 'Sampletown (AL)', 1, 650 ), array( 'Location', '12 Example Road (AL)', 1, 40 ) ) );
			$c = self::commission( '2026-01' );
			$this->assertSame( array( 690.0, 0.0, 69.0, 2 ), array( $c['summary']['gross_billed'], $c['summary']['total_cogs'], $c['summary']['total_commission'], count( $c['flags'] ) ), $from );
		}
	}

	/* ── what earns nothing ──────────────────────────────────────────────── */

	public function tips(): array {
		return array(
			array( 'Misc.', 'Tip for Alex', true ), array( '$20 tip', '', true ), array( 'Tip', '', true ), array( 'Cash tip', '', true ), array( 'Gratuity', 'for the crew', true ), array( 'Tip from customer', '', true ), array( 'Extra', 'tip, thank you', true ),
			array( 'Pole', 'with a brass tip', false ), array( 'Tip truck hire', '', false ), array( 'Labor', 'and tip', false ), array( 'Repair of the tip', '', false ),
		);
	}

	/** @dataProvider tips */
	public function test_a_line_that_is_only_a_tip_earns_nothing( string $name, string $text, bool $tip ): void {
		list( , $sum ) = $this->one( $name, $text, 1, 20 );
		$this->assertSame( $tip ? 0.0 : 2.0, $sum );
	}

	/** A line of work on an item that earns no commission earns none either, and so does each kind every time a month is opened. */
	public function test_what_earns_nothing_stays_so_however_often_a_month_is_opened(): void {
		$GLOBALS['zcc_test_catalog']['gadget']['attributes']['non_commissionable'] = true;
		self::from( array( 'costs_from' => '2026-01' ) );
		$this->sale( 1, '2026-01-10', array( array( 'Gadget (AL)', 'repair', 1, 900 ), array( 'Refund', '', 1, -48 ), array( 'Misc.', 'Tip for Alex', 1, 20 ), array( 'Credit card fee', '', 1, 9 ), array( 'Widget A', '', 1, 300 ) ) );
		for ( $i = 0; $i < 3; $i++ ) {
			$c = self::commission( '2026-01' );
			$this->assertSame( array( 300.0, 20.0 ), array( $c['summary']['gross_billed'], $c['summary']['total_commission'] ), "opened $i times before" );
			if ( 1 === $i ) {
				ZCC_Classifier::flush();
			}
		}
	}

	/* ── a discount on the whole invoice ─────────────────────────────────── */

	/** 400 with 30 off earns on 370, whichever sign the billing system gives it, in every month. */
	public function test_a_discount_comes_off_whatever_its_sign(): void {
		foreach ( array( '-30.00', '30.00' ) as $sign ) {
			foreach ( array( '', '2026-01' ) as $from ) {
				ZCC_Ledger::memory( true );
				self::from( array( 'costs_from' => $from ) );
				$this->sale( 1, '2026-01-10', array( array( 'Gadget (AL)', '', 1, 400 ) ), array( 'discount_total' => array( 'amount' => $sign ), 'amount' => array( 'amount' => '370.00', 'code' => 'USD' ) ) );
				$this->assertSame( 37.0, self::commission( '2026-01' )['summary']['total_commission'] );
			}
			$sheet = ZCC_Invoice_View::shape( $this->billing->docs[1], true )['totals'];
			$this->assertSame( array( 400.0, 30.0, 0.0, 370.0 ), array( $sheet['subtotal'], $sheet['discount'], $sheet['tax'], $sheet['total'] ) );
		}
	}

	/** Tax and discount stand apart on the sheet: 400 less 30, and 10 of tax. */
	public function test_the_sheet_tells_a_tax_from_a_discount(): void {
		$this->sale( 1, '2026-01-10', array( array( 'Gadget', '', 1, 400 ) ), array( 'discount_total' => array( 'amount' => '-30.00' ), 'amount' => array( 'amount' => '380.00', 'code' => 'USD' ) ) );
		$sheet = ZCC_Invoice_View::shape( $this->billing->docs[1], true )['totals'];
		$this->assertSame( array( 30.0, 10.0 ), array( $sheet['discount'], $sheet['tax'] ) );
	}

	/* ── a town that is an item too ──────────────────────────────────────── */

	public function test_a_place_with_an_items_name(): void {
		$GLOBALS['zdz_test_options']['zcc_places'] = array( 'Alta', 'Upper Alta' );
		self::catalog( self::table()['goods_catalog'] );
		ZCC_Places::flush();
		$units = static function ( string $name, string $text, float $amount ): array { return ZCC_Classifier::invoice_units( self::lines( array( array( 'name' => $name, 'text' => $text, 'qty' => 1, 'amount' => $amount ) ) ) )['units']; };
		$this->assertSame( array( 'alta' => 1 ), $units( 'Lamp', 'Alta, white', 200 ), 'the word beside it says that it is the lamp' );
		$this->assertSame( array(), $units( 'Lamp', 'for the house in Upper Alta', 200 ) );
		$this->assertSame( array(), $units( 'Wiring', 'Alta', 200 ) );
	}
}
